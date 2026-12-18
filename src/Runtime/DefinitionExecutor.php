<?php

namespace DreamFactory\Core\ApiBuilder\Runtime;

use DreamFactory\Core\ApiBuilder\Models\ApiServiceLink;
use DreamFactory\Core\ApiBuilder\Models\EndpointDefinition;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Enums\DataFormats;
use DreamFactory\Core\Enums\ServiceTypeGroups;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\RestException;
use ServiceManager;

class DefinitionExecutor
{
    /**
     * Service type groups a plan step may target. Restricted to data sources so
     * a plan can never dispatch to system/admin, scripted (RCE), auth, email,
     * or the API Builder itself.
     */
    protected const ALLOWED_STEP_GROUPS = [
        ServiceTypeGroups::DATABASE,
        ServiceTypeGroups::FILE,
        ServiceTypeGroups::REMOTE,
    ];

    /** Cap on steps per plan — each step dispatches a real backing request. */
    protected const MAX_STEPS = 25;

    /**
     * Lower-cased service names this endpoint's API workspace permits, or null
     * when the API has no workspace defined (then only the type allowlist below
     * applies — preserves behaviour for APIs created before workspaces existed).
     *
     * @var string[]|null
     */
    protected $workspaceServices = null;

    /** True when the endpoint policy lets callers supply whole query options. */
    protected bool $callerQueryParams = false;

    /** Per-step execution trace (key/type/target/status/preview/ms) for the test UI. */
    public array $trace = [];

    /** Database query options the database service reads as filter expressions. */
    protected const FILTER_PARAMS = ['filter', 'having'];

    /** Database query options that hold lists of field names, sort terms or record ids. */
    protected const NAME_LIST_PARAMS = ['order', 'group', 'fields', 'related', 'ids', 'id_field'];

    /** Context roots that hold caller input. */
    protected const CALLER_ROOTS = ['path', 'query', 'body'];

    /** HTTP verbs a service_request step is allowed to invoke. */
    protected const ALLOWED_METHODS = [
        Verbs::GET,
        Verbs::POST,
        Verbs::PUT,
        Verbs::PATCH,
        Verbs::DELETE,
    ];

    /**
     * @param bool $dryRun When true, steps are resolved and validated but no
     *                     backing service is dispatched (no live side effects).
     */
    public function execute(EndpointDefinition $endpoint, array $input = [], bool $dryRun = false)
    {
        $this->workspaceServices = $this->resolveWorkspace($endpoint);
        $this->trace = [];

        $plan = (array)$endpoint->execution_plan;
        $steps = (array)array_get($plan, 'steps', []);
        if (empty($steps)) {
            throw new BadRequestException('Endpoint execution_plan.steps must contain at least one step.');
        }
        if (count($steps) > static::MAX_STEPS) {
            throw new BadRequestException(
                'Endpoint execution_plan has too many steps (max '
                . static::MAX_STEPS . '). Each step dispatches a backing request.'
            );
        }

        $context = [
            'path'  => (array)array_get($input, 'path', []),
            'query' => (array)array_get($input, 'query', []),
            'body'  => (array)array_get($input, 'body', []),
            'steps' => [],
        ];

        // By default a built API enforces the caller's permissions on the
        // backing services it composes. An endpoint may opt into privileged
        // (gateway) dispatch via its policy: {"privileged": true}.
        $policy = (array)$endpoint->policy;
        $checkPermission = !(bool)array_get($policy, 'privileged', false);
        // A filter, having, order, group, fields or related option set to a whole
        // caller value ("{query.filter}") needs {"caller_query_params": true}.
        $this->callerQueryParams = (bool)array_get($policy, 'caller_query_params', false);

        $last = null;
        foreach ($steps as $index => $step) {
            $type = array_get($step, 'type', 'service_request');
            $key = array_get($step, 'output_key', array_get($step, 'id', 'step_' . $index));
            $entry = [
                'key'      => $key,
                'type'     => $type,
                'service'  => array_get($step, 'service'),
                'resource' => array_get($step, 'resource', ''),
                'method'   => strtoupper((string)array_get($step, 'method', Verbs::GET)),
            ];
            $started = microtime(true);
            try {
                switch ($type) {
                    case 'service_request':
                        $last = $this->executeServiceRequestStep($step, $context, $dryRun, $checkPermission);
                        break;
                    case 'transform':
                        // In-memory reshape of prior data — no backing request,
                        // so it runs in dry-run too (no live side effects).
                        $last = $this->executeTransformStep($step, $context);
                        break;
                    default:
                        throw new BadRequestException("Unsupported execution step type '{$type}'.");
                }
                $context['steps'][$key] = $last;
                $entry['ok'] = true;
                $entry['preview'] = $this->previewResult($last);
            } catch (\Throwable $ex) {
                $entry['ok'] = false;
                $entry['error'] = $ex->getMessage();
                $entry['ms'] = (int)round((microtime(true) - $started) * 1000);
                $this->trace[] = $entry;
                throw $ex;
            }
            $entry['ms'] = (int)round((microtime(true) - $started) * 1000);
            $this->trace[] = $entry;
        }

        $mapping = (array)$endpoint->response_mapping;
        if (!empty($mapping)) {
            return $this->resolveValue($mapping, $context);
        }

        return $last;
    }

    /** Short human-readable summary of a step result for the test trace. */
    protected function previewResult($result): string
    {
        if (is_array($result)) {
            if (array_key_exists('dry_run', $result)) {
                return 'dry-run: ' . ($result['method'] ?? '') . ' ' . ($result['service'] ?? '') . '/' . ($result['resource'] ?? '');
            }
            $rows = $result['resource'] ?? null;
            if (is_array($rows) && array_is_list($rows)) {
                return count($rows) . ' row(s)';
            }
            $json = json_encode($result);
            return strlen($json) > 120 ? substr($json, 0, 120) . '…' : $json;
        }
        $s = is_scalar($result) ? (string)$result : gettype($result);
        return strlen($s) > 120 ? substr($s, 0, 120) . '…' : $s;
    }

    protected function executeServiceRequestStep(array $step, array $context, bool $dryRun = false, bool $checkPermission = true)
    {
        // The service and method are admin-authored and used exactly as written.
        // Placeholders in the resource are filled with single path segments, and
        // params/body resolve caller-derived data.
        $service = array_get($step, 'service');
        $method = strtoupper((string)array_get($step, 'method', Verbs::GET));

        if (empty($service)) {
            throw new BadRequestException('service_request step requires service.');
        }

        $group = $this->assertAllowedStepService($service);

        if (!in_array($method, static::ALLOWED_METHODS, true)) {
            throw new BadRequestException("Unsupported HTTP method '{$method}' in service_request step.");
        }

        $resource = $this->resolveResource((string)array_get($step, 'resource', ''), $context);
        $params = (array)array_get($step, 'params', []);
        $params = ($group === ServiceTypeGroups::DATABASE)
            ? $this->resolveQueryParams($params, $context)
            : (array)$this->resolveValue($params, $context);
        $body = $this->resolveValue(array_get($step, 'body'), $context);

        $sendsBody = !is_null($body) && !in_array($method, [Verbs::GET, Verbs::DELETE], true);

        if ($dryRun) {
            return [
                'dry_run'  => true,
                'service'  => $service,
                'resource' => $resource,
                'method'   => $method,
                'params'   => $params,
                'body'     => $sendsBody ? $body : null,
            ];
        }

        $request = new ApiBuilderServiceRequest($method, $params);
        if ($sendsBody) {
            $request->setContent($body, DataFormats::PHP_ARRAY);
        }

        $response = ServiceManager::handleServiceRequest($request, $service, $resource, $checkPermission);
        $status = $response->getStatusCode();
        $content = $this->normalizeResponseContent($response->getContent());

        // Enforce a response size limit to prevent memory exhaustion from large responses.
        $maxResponseSize = 10 * 1024 * 1024; // 10MB
        if (is_string($content) && strlen($content) > $maxResponseSize) {
            throw new BadRequestException(
                'Response exceeds maximum allowed size (' . ($maxResponseSize / 1024 / 1024) . 'MB).'
            );
        }

        $content = $this->filterSensitiveFields($content);

        if ($status < 200 || $status >= 300) {
            $message = "Service request step failed with status {$status}.";
            if (is_array($content) && isset($content['error']['message'])) {
                $message = $content['error']['message'];
            }
            throw new RestException($status, $message);
        }

        // Output rename: a flat {source_name: alias} map on the step renames the
        // matching keys on each returned row (fields AND relationship keys). This
        // is a single in-memory key-remap over rows already fetched — no extra
        // query — so its cost is O(rows × renamed-keys), negligible vs the query.
        $aliases = (array)array_get($step, 'aliases', []);
        if (!empty($aliases)) {
            $content = $this->applyAliases($content, $aliases);
        }

        return $content;
    }

    /**
     * In-memory reshape of a prior step's data — no backing request, so an
     * endpoint can shape its response without a script. `from` resolves a
     * context path (e.g. "{steps.customers.resource}"); `ops` run in order.
     */
    protected function executeTransformStep(array $step, array $context)
    {
        $data = $this->resolveValue(array_get($step, 'from'), $context);
        foreach ((array)array_get($step, 'ops', []) as $op) {
            $data = $this->applyTransformOp($data, (array)$op);
        }

        return $data;
    }

    protected function applyTransformOp($data, array $op)
    {
        $name = (string)array_get($op, 'op');
        switch ($name) {
            case 'pick':
                $keep = array_flip((array)array_get($op, 'fields', []));
                return $this->mapRows($data, fn($row) => is_array($row) ? array_intersect_key($row, $keep) : $row);
            case 'omit':
                $drop = array_flip((array)array_get($op, 'fields', []));
                return $this->mapRows($data, fn($row) => is_array($row) ? array_diff_key($row, $drop) : $row);
            case 'rename':
                $map = (array)array_get($op, 'map', []);
                return $this->mapRows($data, fn($row) => $this->renameKeys($row, $map));
            case 'defaults':
                $defs = (array)array_get($op, 'values', []);
                return $this->mapRows($data, fn($row) => is_array($row) ? $row + $defs : $row);
            case 'first':
                $list = $this->extractList($data);
                return $list[0] ?? null;
            case 'limit':
                $n = (int)array_get($op, 'count', 0);
                $list = $this->extractList($data);
                return $n > 0 ? array_slice($list, 0, $n) : $list;
            case 'count':
                return ['count' => count($this->extractList($data))];
            case 'filter':
                $field = (string)array_get($op, 'field');
                $cmp   = (string)array_get($op, 'cmp', 'eq');
                $val   = array_get($op, 'value');
                return $this->withList($data, fn($list) => array_values(array_filter(
                    $list,
                    fn($row) => $this->matchFilter($row, $field, $cmp, $val)
                )));
            case 'sort':
                $by  = (string)array_get($op, 'by');
                $dir = strtolower((string)array_get($op, 'dir', 'asc'));
                return $this->withList($data, function ($list) use ($by, $dir) {
                    usort($list, fn($a, $b) => (is_array($a) ? ($a[$by] ?? null) : null) <=> (is_array($b) ? ($b[$by] ?? null) : null));
                    return $dir === 'desc' ? array_reverse($list) : $list;
                });
            case 'wrap':
                return [(string)array_get($op, 'key', 'data') => $data];
            case 'unwrap':
                $key = (string)array_get($op, 'key', 'resource');
                return (is_array($data) && array_key_exists($key, $data)) ? $data[$key] : $data;
            default:
                throw new BadRequestException("Unsupported transform op '{$name}'.");
        }
    }

    /** Apply a callback over a resource-wrapped list, a bare list, or a single record. */
    protected function mapRows($data, callable $fn)
    {
        if (!is_array($data)) {
            return $data;
        }
        if (isset($data['resource']) && is_array($data['resource'])) {
            $data['resource'] = array_map($fn, $data['resource']);
            return $data;
        }
        if ($data === [] || array_keys($data) === range(0, count($data) - 1)) {
            return array_map($fn, $data);
        }
        return $fn($data);
    }

    /** Pull a flat list of rows out of a resource-wrapper, bare list, or single record. */
    protected function extractList($data): array
    {
        if (!is_array($data)) {
            return [];
        }
        if (isset($data['resource']) && is_array($data['resource'])) {
            return array_values($data['resource']);
        }
        if ($data === [] || array_keys($data) === range(0, count($data) - 1)) {
            return array_values($data);
        }
        return [$data];
    }

    /** Transform a list in place, preserving the resource-wrapper / bare-list shape. Non-lists pass through. */
    protected function withList($data, callable $fn)
    {
        if (is_array($data) && isset($data['resource']) && is_array($data['resource'])) {
            $data['resource'] = array_values($fn($data['resource']));
            return $data;
        }
        if (is_array($data) && ($data === [] || array_keys($data) === range(0, count($data) - 1))) {
            return array_values($fn($data));
        }
        return $data;
    }

    /** Compare a row's field against a value for the `filter` op. */
    protected function matchFilter($row, string $field, string $cmp, $val): bool
    {
        $actual = is_array($row) ? ($row[$field] ?? null) : null;
        switch ($cmp) {
            case 'ne':       return $actual != $val;
            case 'gt':       return $actual > $val;
            case 'gte':      return $actual >= $val;
            case 'lt':       return $actual < $val;
            case 'lte':      return $actual <= $val;
            case 'contains': return is_string($actual) && is_string($val) && str_contains($actual, $val);
            case 'in':       return is_array($val) && in_array($actual, $val, false);
            case 'eq':
            default:         return $actual == $val;
        }
    }

    protected function applyAliases($content, array $aliases)
    {
        if (!is_array($content)) {
            return $content;
        }

        // List wrapper: {"resource": [ ...rows... ]}
        if (isset($content['resource']) && is_array($content['resource'])) {
            $content['resource'] = array_map(
                fn($row) => $this->renameKeys($row, $aliases),
                $content['resource']
            );

            return $content;
        }

        // Bare list of rows.
        if ($content === [] || array_keys($content) === range(0, count($content) - 1)) {
            return array_map(fn($row) => $this->renameKeys($row, $aliases), $content);
        }

        // Single record.
        return $this->renameKeys($content, $aliases);
    }

    protected function renameKeys($row, array $aliases)
    {
        if (!is_array($row)) {
            return $row;
        }

        $out = [];
        foreach ($row as $key => $value) {
            $out[$aliases[$key] ?? $key] = $value;
        }

        return $out;
    }

    /**
     * Lower-cased names of the services in this endpoint's API workspace, or null
     * if the API has no workspace (unrestricted apart from the type allowlist).
     */
    protected function resolveWorkspace(EndpointDefinition $endpoint): ?array
    {
        $apiId = $endpoint->api_id;
        if (empty($apiId)) {
            return null;
        }

        $serviceIds = ApiServiceLink::where('api_id', $apiId)->pluck('service_id')->all();
        if (empty($serviceIds)) {
            return null;
        }

        return Service::whereIn('id', $serviceIds)
            ->pluck('name')
            ->map(function ($n) { return strtolower((string)$n); })
            ->all();
    }

    /** Checks the step target and returns its service type group. */
    protected function assertAllowedStepService(string $service): ?string
    {
        // When the API defines a workspace, a step may only target a service in
        // it — the composition boundary the designer declared. The type allowlist
        // below still applies as a floor (no system/script/auth even if added).
        if (
            is_array($this->workspaceServices)
            && !in_array(strtolower($service), $this->workspaceServices, true)
        ) {
            throw new ForbiddenException(
                "Execution step service '{$service}' is not in this API's workspace."
            );
        }

        $typeName = ServiceManager::getServiceTypeByName($service);
        $typeInfo = $typeName ? ServiceManager::getServiceType($typeName) : null;
        $group = $typeInfo ? $typeInfo->getGroup() : null;

        if (!in_array($group, static::ALLOWED_STEP_GROUPS, true)) {
            throw new ForbiddenException(
                "Execution step service '{$service}'"
                . ($typeName ? " (type '{$typeName}')" : '')
                . ' is not an allowed data source. API Builder steps may only '
                . 'target database, file, or remote API services.'
            );
        }

        return $group;
    }

    /**
     * Strip known sensitive field names from response data to prevent accidental
     * leakage of passwords, tokens, or PII from backing services.
     */
    protected function filterSensitiveFields($content)
    {
        if (!is_array($content)) {
            return $content;
        }

        // Fields that should never appear in API Builder responses.
        $sensitivePatterns = [
            '/password/i',
            '/secret/i',
            '/token/i',
            '/api_key/i',
            '/private_key/i',
            '/credential/i',
        ];

        return $this->filterArrayRecursive($content, $sensitivePatterns);
    }

    /** Recursively filter sensitive keys from nested arrays. */
    protected function filterArrayRecursive(array $data, array $sensitivePatterns): array
    {
        $filtered = [];
        foreach ($data as $key => $value) {
            $isSensitive = false;
            foreach ($sensitivePatterns as $pattern) {
                if (preg_match($pattern, (string)$key)) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $filtered[$key] = '[FILTERED]';
            } elseif (is_array($value)) {
                $filtered[$key] = $this->filterArrayRecursive($value, $sensitivePatterns);
            } else {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    protected function normalizeResponseContent($content)
    {
        if (!is_string($content)) {
            return $content;
        }

        $decoded = json_decode($content, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        return $content;
    }

    /**
     * Fills {path.*}, {query.*}, {body.*} and {steps.*} placeholders in a
     * resource path; other braces are kept as written. Each value must be a
     * single path segment: letters, digits and _ . - ~ : @ (not dots alone).
     */
    protected function resolveResource(string $resource, array $context): string
    {
        if (!str_contains($resource, '{')) {
            return $resource;
        }

        return preg_replace_callback('/\{([^}]+)\}/', function ($matches) use ($context) {
            $path = trim($matches[1]);
            $root = strtolower(explode('.', $path, 2)[0]);
            if (!in_array($root, [...static::CALLER_ROOTS, 'steps'], true)) {
                return $matches[0];
            }
            $value = data_get($context, $path);
            if (is_int($value) || (is_string($value) && $value !== '')) {
                $value = (string)$value;
                if (preg_match('/^[A-Za-z0-9_.\-~:@]+$/D', $value) && trim($value, '.') !== '') {
                    return $value;
                }
            }

            throw new BadRequestException(
                "Value for {{$path}} in the resource path must be a single non-empty segment "
                . '(letters, digits and _ . - ~ : @).'
            );
        }, $resource);
    }

    /**
     * Resolves the params of a step that targets a database service. Filter
     * options get typed, quoted values; name-list options accept only field
     * names, sort directions and ids. Every other param resolves as usual.
     */
    protected function resolveQueryParams(array $params, array $context): array
    {
        $resolved = [];
        foreach ($params as $key => $value) {
            $name = strtolower((string)$key);
            if (is_string($value) && in_array($name, static::FILTER_PARAMS, true)) {
                $resolved[$key] = $this->fillFilter($name, $value, $context);
            } elseif (is_array($value) && in_array($name, static::FILTER_PARAMS, true)) {
                $resolved[$key] = $this->fillFilterObject($name, $value, $context);
            } elseif (is_string($value) && in_array($name, static::NAME_LIST_PARAMS, true)) {
                $resolved[$key] = $this->fillNameList($name, $value, $context);
            } else {
                $resolved[$key] = $this->resolveValue($value, $context);
            }
        }

        return $resolved;
    }

    /**
     * Whole-value placeholder check for query options: a caller value may only
     * become the entire option when the endpoint policy allows it.
     */
    protected function assertWholeValueAllowed(string $name, string $path): void
    {
        $root = strtolower(explode('.', $path, 2)[0]);
        $fromCaller = in_array($root, static::CALLER_ROOTS, true);
        $isFilter = in_array($name, static::FILTER_PARAMS, true);
        if ($this->callerQueryParams || $name === 'ids' || (!$fromCaller && !$isFilter)) {
            return;
        }

        throw new BadRequestException(
            "The '{$name}' option of this endpoint is set entirely from {{$path}}. "
            . 'Place the placeholder inside the option text (for example "id = {path.id}"), '
            . 'or set "caller_query_params": true in the endpoint policy to accept the whole option from the request.'
        );
    }

    /**
     * Fills placeholders in a filter or having expression.
     *
     * The template is scanned left to right, tracking quoted literals and
     * IN (...) lists. A value inside a literal ('{query.s}', '%{query.q}%') is
     * written as is; outside one, numbers are written as numbers, booleans as
     * true/false, and text is wrapped in single quotes. Text may not contain
     * ( ) ' " \ or control characters, nor a comma inside an IN list. Inside an
     * IN list, a list value expands to its items. Invalid values are rejected.
     */
    protected function fillFilter(string $name, string $template, array $context)
    {
        if (preg_match('/^\{([^}]+)\}$/', $template, $exact)) {
            $path = trim($exact[1]);
            $this->assertWholeValueAllowed($name, $path);

            return data_get($context, $path);
        }

        $out = '';
        $quote = null;
        $lists = [];
        $len = strlen($template);
        for ($i = 0; $i < $len;) {
            $ch = $template[$i];
            if ($ch === '{' && preg_match('/\G\{([^}]+)\}/', $template, $m, 0, $i)) {
                $path = trim($m[1]);
                $inList = $lists !== [] && end($lists) === true;
                $out .= $this->filterValue($name, $path, data_get($context, $path), $quote !== null, $inList);
                $i += strlen($m[0]);
                continue;
            }
            if ($quote === null && ($ch === "'" || $ch === '"')) {
                $quote = $ch;
            } elseif ($quote !== null && $ch === $quote) {
                $quote = null;
            } elseif ($quote === null && $ch === '(') {
                $lists[] = (bool)preg_match('/\bin\s*$/i', substr($template, 0, $i));
            } elseif ($quote === null && $ch === ')') {
                array_pop($lists);
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /** One placeholder value written into a filter expression. */
    protected function filterValue(string $name, string $path, $value, bool $quoted, bool $inList): string
    {
        $where = "Value for {{$path}} in the '{$name}' option";
        if ($value === null || $value === '') {
            if ($quoted) {
                return '';
            }
            throw new BadRequestException("{$where} is required.");
        }
        if (is_array($value)) {
            if ($inList && !$quoted && $value !== [] && array_is_list($value)) {
                return implode(',', array_map(
                    fn($item) => $this->filterValue($name, $path, $item, false, true),
                    $value
                ));
            }
            throw new BadRequestException("{$where} must be a single value.");
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string)$value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new BadRequestException("{$where} must be a finite number.");
            }
            return (string)$value;
        }
        if (!is_string($value)) {
            throw new BadRequestException("{$where} must be text or a number.");
        }
        if (!$quoted && preg_match('/^-?\d+(\.\d+)?$/D', $value)) {
            return $value;
        }
        if (preg_match('/[()\'"\\\\\x00-\x1F\x7F]/', $value)) {
            throw new BadRequestException("{$where} must not contain ( ) ' \" \\ or control characters.");
        }
        if ($inList && str_contains($value, ',')) {
            throw new BadRequestException("{$where} is inside an IN (...) list and must not contain a comma.");
        }

        return $quoted ? $value : "'{$value}'";
    }

    /**
     * Fills placeholders in a filter or having option given in object form
     * (for example {"customer_id": "{body.cid}"}). Each placeholder value must
     * be a single text, number or boolean value; lists and objects are accepted
     * only when the endpoint policy sets caller_query_params. A list whose only
     * item is one placeholder counts as the whole option.
     */
    protected function fillFilterObject(string $name, array $filter, array $context): array
    {
        if (count($filter) === 1 && array_is_list($filter) && is_string($filter[0])
            && preg_match('/^\{([^}]+)\}$/', $filter[0], $exact)) {
            $this->assertWholeValueAllowed($name, trim($exact[1]));
        }

        return $this->fillFilterObjectItems($name, $filter, $context);
    }

    protected function fillFilterObjectItems(string $name, array $filter, array $context): array
    {
        $resolved = [];
        foreach ($filter as $key => $item) {
            if (is_array($item)) {
                $resolved[$key] = $this->fillFilterObjectItems($name, $item, $context);
            } elseif (!is_string($item)) {
                $resolved[$key] = $item;
            } elseif (preg_match('/^\{([^}]+)\}$/', $item, $exact)) {
                $path = trim($exact[1]);
                $resolved[$key] = $this->filterObjectValue($name, $path, data_get($context, $path), true);
            } else {
                $resolved[$key] = preg_replace_callback('/\{([^}]+)\}/', function ($matches) use ($name, $context) {
                    $path = trim($matches[1]);
                    $value = $this->filterObjectValue($name, $path, data_get($context, $path), false);

                    return $value === null ? '' : (string)$value;
                }, $item);
            }
        }

        return $resolved;
    }

    /** One placeholder value written into an object-form filter. */
    protected function filterObjectValue(string $name, string $path, $value, bool $whole)
    {
        $where = "Value for {{$path}} in the '{$name}' option";
        if ($value === null) {
            if ($whole && !$this->callerQueryParams) {
                throw new BadRequestException("{$where} is required.");
            }
            return null;
        }
        if (is_array($value) || is_object($value)) {
            if ($whole && $this->callerQueryParams) {
                return $value;
            }
            throw new BadRequestException("{$where} must be a single value.");
        }
        if (is_float($value) && !is_finite($value)) {
            throw new BadRequestException("{$where} must be a finite number.");
        }

        return $value;
    }

    /**
     * Fills placeholders in an order, group, fields, related, ids or id_field
     * option. Values must be lists of field names, numbers or sort directions
     * (letters, digits, _ . , and spaces; ids also allow - : @). A list value
     * is joined with commas. With caller_query_params, values may also use *.
     */
    protected function fillNameList(string $name, string $template, array $context)
    {
        if (preg_match('/^\{([^}]+)\}$/', $template, $exact)) {
            $path = trim($exact[1]);
            $this->assertWholeValueAllowed($name, $path);
            $value = data_get($context, $path);

            return $value === null ? null : $this->nameListValue($name, $path, $value);
        }

        return preg_replace_callback('/\{([^}]+)\}/', function ($matches) use ($name, $context) {
            $path = trim($matches[1]);
            $value = data_get($context, $path);

            return $value === null ? '' : $this->nameListValue($name, $path, $value);
        }, $template);
    }

    protected function nameListValue(string $name, string $path, $value): string
    {
        $items = is_array($value) && array_is_list($value) ? $value : [$value];
        if ($name === 'ids') {
            $pattern = '/^[A-Za-z0-9_.,:@\- ]*$/D';
        } else {
            $pattern = $this->callerQueryParams ? '/^[A-Za-z0-9_.,* ]*$/D' : '/^[A-Za-z0-9_., ]*$/D';
        }
        foreach ($items as $item) {
            if (is_bool($item) || !is_scalar($item) || !preg_match($pattern, (string)$item)) {
                throw new BadRequestException(
                    "Value for {{$path}} in the '{$name}' option may contain only field names, "
                    . 'numbers, sort directions, commas and spaces.'
                );
            }
        }

        return implode(',', array_map('strval', $items));
    }

    protected function resolveValue($value, array $context)
    {
        if (is_array($value)) {
            $resolved = [];
            foreach ($value as $key => $item) {
                $resolved[$key] = $this->resolveValue($item, $context);
            }

            return $resolved;
        }

        if (!is_string($value)) {
            return $value;
        }

        if (preg_match('/^\{([^}]+)\}$/', $value, $exactMatch)) {
            return data_get($context, trim($exactMatch[1]));
        }

        return preg_replace_callback('/\{([^}]+)\}/', function ($matches) use ($context, $value) {
            $path = trim($matches[1]);
            $resolved = data_get($context, $path);
            if ($resolved === null) {
                return '';
            }

            return is_scalar($resolved) ? (string)$resolved : json_encode($resolved);
        }, $value);
    }
}
