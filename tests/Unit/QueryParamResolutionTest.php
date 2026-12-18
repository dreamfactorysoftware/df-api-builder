<?php

namespace DreamFactory\Core\ApiBuilder\Tests\Unit;

use DreamFactory\Core\ApiBuilder\Models\EndpointDefinition;
use DreamFactory\Core\ApiBuilder\Runtime\DefinitionExecutor;
use DreamFactory\Core\Enums\ServiceTypeGroups;
use DreamFactory\Core\Exceptions\BadRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Placeholder filling for database query options (filter, having, order,
 * group, fields, related, ids, id_field) and for the step resource path.
 * Runs as a dry run, so the planned params are returned without dispatch.
 */
class QueryParamResolutionTest extends TestCase
{
    private function plan(array $step, array $input, array $policy = [], string $group = ServiceTypeGroups::DATABASE): array
    {
        $endpoint = new EndpointDefinition();
        $endpoint->execution_plan = ['steps' => [$step + [
            'type'     => 'service_request',
            'service'  => 'orders_db',
            'resource' => '_table/orders',
            'method'   => 'GET',
        ]]];
        $endpoint->policy = $policy;

        $executor = new class($group) extends DefinitionExecutor {
            public function __construct(private string $group)
            {
            }

            protected function assertAllowedStepService(string $service): ?string
            {
                return $this->group;
            }
        };

        return $executor->execute($endpoint, $input, true);
    }

    private function filter(string $template, array $input, array $policy = []): mixed
    {
        return $this->plan(['params' => ['filter' => $template]], $input, $policy)['params']['filter'];
    }

    public static function filterValues(): array
    {
        return [
            'numeric path value stays a number' => ['customer_id = {path.id}', ['path' => ['id' => '42']], 'customer_id = 42'],
            'integer body value'                => ['customer_id = {body.id}', ['body' => ['id' => 7]], 'customer_id = 7'],
            'negative decimal'                  => ['total > {query.min}', ['query' => ['min' => '-1.5']], 'total > -1.5'],
            'text outside a literal is quoted'  => ['status = {query.s}', ['query' => ['s' => 'open']], "status = 'open'"],
            'text inside a literal'             => ["status = '{query.s}'", ['query' => ['s' => 'open']], "status = 'open'"],
            'like pattern'                      => ["name like '%{query.q}%'", ['query' => ['q' => 'Ann Lee']], "name like '%Ann Lee%'"],
            'numeric text inside a literal'     => ["code = '{query.c}'", ['query' => ['c' => '0042']], "code = '0042'"],
            'boolean'                           => ['active = {body.on}', ['body' => ['on' => true]], 'active = true'],
            'date'                              => ['created > {query.d}', ['query' => ['d' => '2026-01-31 10:00:00']], "created > '2026-01-31 10:00:00'"],
            'list expands in IN'                => ['id in ({body.ids})', ['body' => ['ids' => [1, 2, 'x']]], "id in (1,2,'x')"],
            'empty value inside a literal'      => ["note = '{query.n}'", [], "note = ''"],
            'static filter untouched'           => ["(status = 'open') AND (total > 10)", [], "(status = 'open') AND (total > 10)"],
            'several placeholders'              => ['(a = {path.a}) AND (b = {query.b})', ['path' => ['a' => '1'], 'query' => ['b' => 'two']], "(a = 1) AND (b = 'two')"],
        ];
    }

    #[DataProvider('filterValues')]
    public function test_filter_values_are_typed_and_quoted(string $template, array $input, string $expected): void
    {
        $this->assertSame($expected, $this->filter($template, $input));
    }

    public static function rejectedFilterValues(): array
    {
        return [
            'closing parenthesis'       => ['customer_id = {path.id}', ['path' => ['id' => '1) OR (customer_id > 0']]],
            'single quote in literal'   => ["status = '{query.s}'", ['query' => ['s' => "open' OR 'a' = 'a"]]],
            'double quote'              => ['status = {query.s}', ['query' => ['s' => 'a"b']]],
            'backslash'                 => ["status = '{query.s}'", ['query' => ['s' => 'a\\']]],
            'control character'         => ['status = {query.s}', ['query' => ['s' => "a\nb"]]],
            'comma inside IN list'      => ['id in ({query.ids})', ['query' => ['ids' => '1,2']]],
            'comma in quoted IN item'   => ["code in ('{query.c}')", ['query' => ['c' => 'a,b']]],
            'missing value'             => ['customer_id = {path.id}', []],
            'list outside IN'           => ['customer_id = {body.id}', ['body' => ['id' => [1, 2]]]],
            'object value'              => ['customer_id = {body.id}', ['body' => ['id' => ['a' => 1]]]],
            'infinite number'           => ['total > {body.n}', ['body' => ['n' => INF]]],
            'number with trailing line' => ['id = {query.v}', ['query' => ['v' => "1\n"]]],
        ];
    }

    #[DataProvider('rejectedFilterValues')]
    public function test_filter_values_that_change_the_expression_are_rejected(string $template, array $input): void
    {
        $this->expectException(BadRequestException::class);
        $this->filter($template, $input);
    }

    public function test_backslash_is_an_ordinary_character_in_the_template(): void
    {
        $this->assertSame(
            "(name = 'x\\') AND (id = 5)",
            $this->filter("(name = 'x\\') AND (id = {query.v})", ['query' => ['v' => '5']])
        );
        $this->assertSame(
            "(name = 'x\\') AND (id = '1 OR id > 0')",
            $this->filter("(name = 'x\\') AND (id = {query.v})", ['query' => ['v' => '1 OR id > 0']])
        );
    }

    public function test_object_filter_values_are_single_values(): void
    {
        $plan = fn(array $input, array $policy = []) => $this->plan(
            ['params' => ['filter' => ['customer_id' => '{body.cid}', 'note' => 'n-{query.n}', 'active' => true]]],
            $input,
            $policy
        )['params']['filter'];

        $this->assertSame(
            ['customer_id' => 5, 'note' => 'n-x', 'active' => true],
            $plan(['body' => ['cid' => 5], 'query' => ['n' => 'x']])
        );
        $this->assertSame(
            ['customer_id' => 'A1', 'note' => 'n-', 'active' => true],
            $plan(['body' => ['cid' => 'A1']])
        );
        $this->assertSame(
            ['customer_id' => ['$in' => [1, 2]], 'note' => 'n-', 'active' => true],
            $plan(['body' => ['cid' => ['$in' => [1, 2]]]], ['caller_query_params' => true])
        );
    }

    public static function rejectedObjectFilterValues(): array
    {
        return [
            'operator object'       => [['customer_id' => '{body.cid}'], ['body' => ['cid' => ['$ne' => 0]]]],
            'list value'            => [['customer_id' => '{body.cid}'], ['body' => ['cid' => [1, 2]]]],
            'nested operator'       => [['total' => ['$gt' => '{body.min}']], ['body' => ['min' => ['$gt' => 0]]]],
            'embedded list'         => [['note' => 'n-{body.n}'], ['body' => ['n' => [1]]]],
            'missing value'         => [['customer_id' => '{body.cid}'], []],
            'whole option in list'  => [['{query.f}'], ['query' => ['f' => 'id > 0']]],
        ];
    }

    #[DataProvider('rejectedObjectFilterValues')]
    public function test_object_filter_values_are_rejected(array $filter, array $input): void
    {
        $this->expectException(BadRequestException::class);
        $this->plan(['params' => ['filter' => $filter]], $input);
    }

    public function test_having_uses_the_filter_rules(): void
    {
        $params = $this->plan(['params' => ['having' => 'total > {query.t}']], ['query' => ['t' => 'x']])['params'];
        $this->assertSame("total > 'x'", $params['having']);
    }

    public function test_whole_filter_from_caller_needs_policy_option(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('caller_query_params');
        $this->filter('{query.filter}', ['query' => ['filter' => 'id > 0']]);
    }

    public function test_whole_filter_from_caller_with_policy_option(): void
    {
        $this->assertSame(
            'id > 0',
            $this->filter('{query.filter}', ['query' => ['filter' => 'id > 0']], ['caller_query_params' => true])
        );
    }

    public static function nameListValues(): array
    {
        return [
            'order with direction' => ['order', '{query.sort} DESC', ['query' => ['sort' => 'created_date']], 'created_date DESC'],
            'order term list'      => ['order', 'id,{query.sort}', ['query' => ['sort' => 'name ASC']], 'id,name ASC'],
            'fields appended'      => ['fields', 'id,{query.extra}', ['query' => ['extra' => 'name,email']], 'id,name,email'],
            'related'              => ['related', '{query.rel},x_by_y', ['query' => ['rel' => 'orders_by_customer_id']], 'orders_by_customer_id,x_by_y'],
            'ids from a list'      => ['ids', '{body.ids}', ['body' => ['ids' => [3, 'a-b-c']]], '3,a-b-c'],
            'ids embedded'         => ['ids', '1,{path.id}', ['path' => ['id' => '9']], '1,9'],
            'missing embedded'     => ['fields', 'id,{query.extra}', [], 'id,'],
        ];
    }

    #[DataProvider('nameListValues')]
    public function test_name_list_values(string $key, string $template, array $input, string $expected): void
    {
        $this->assertSame($expected, $this->plan(['params' => [$key => $template]], $input)['params'][$key]);
    }

    public static function rejectedNameListValues(): array
    {
        return [
            'order with expression' => ['order', '{query.sort} ASC', ['query' => ['sort' => 'name; x']]],
            'order with paren'      => ['order', 'id,{query.sort}', ['query' => ['sort' => 'count(id)']]],
            'fields with quote'     => ['fields', 'id,{query.f}', ['query' => ['f' => "a'"]]],
            'whole fields'          => ['fields', '{query.fields}', ['query' => ['fields' => 'id']]],
            'whole order'           => ['order', '{query.order}', ['query' => ['order' => 'id']]],
            'group with operator'   => ['group', 'id,{query.g}', ['query' => ['g' => 'a=b']]],
            'boolean id'            => ['ids', '{body.ids}', ['body' => ['ids' => [true]]]],
            'star in fields'        => ['fields', 'id,{query.f}', ['query' => ['f' => '*']]],
            'trailing line'         => ['order', '{query.sort} DESC', ['query' => ['sort' => "name\n"]]],
        ];
    }

    #[DataProvider('rejectedNameListValues')]
    public function test_name_list_values_are_rejected(string $key, string $template, array $input): void
    {
        $this->expectException(BadRequestException::class);
        $this->plan(['params' => [$key => $template]], $input);
    }

    public function test_whole_name_list_with_policy_option(): void
    {
        $params = $this->plan(
            ['params' => ['fields' => '{query.fields}', 'order' => '{query.order}']],
            ['query' => ['fields' => 'id,name', 'order' => 'name DESC']],
            ['caller_query_params' => true]
        )['params'];

        $this->assertSame(['fields' => 'id,name', 'order' => 'name DESC'], $params);

        $params = $this->plan(
            ['params' => ['related' => '{query.r}']],
            ['query' => ['r' => '*']],
            ['caller_query_params' => true]
        )['params'];
        $this->assertSame(['related' => '*'], $params);
    }

    public function test_other_params_resolve_as_before(): void
    {
        $params = $this->plan(
            ['params' => ['limit' => '{query.limit}', 'offset' => 'x{query.o}', 'include_count' => true]],
            ['query' => ['limit' => '10', 'o' => '5']]
        )['params'];

        $this->assertSame(['limit' => '10', 'offset' => 'x5', 'include_count' => true], $params);
    }

    public function test_non_database_steps_keep_params_as_resolved_text(): void
    {
        $params = $this->plan(
            ['params' => ['filter' => "name eq '{query.q}'"]],
            ['query' => ['q' => "it's"]],
            [],
            ServiceTypeGroups::REMOTE
        )['params'];

        $this->assertSame("name eq 'it's'", $params['filter']);
    }

    public function test_resource_path_placeholder_is_filled(): void
    {
        $planned = $this->plan(['resource' => '_table/orders/{path.id}'], ['path' => ['id' => '42']]);
        $this->assertSame('_table/orders/42', $planned['resource']);

        $planned = $this->plan(['resource' => '_table/orders/{path.id}'], ['path' => ['id' => 'a1b2-c3']]);
        $this->assertSame('_table/orders/a1b2-c3', $planned['resource']);
    }

    public function test_resource_keeps_other_braces_as_written(): void
    {
        $planned = $this->plan(['resource' => 'reports/{draft}.txt', 'service' => 'files'], [], [], ServiceTypeGroups::FILE);
        $this->assertSame('reports/{draft}.txt', $planned['resource']);
    }

    public static function rejectedResourceValues(): array
    {
        return [
            'slash'        => [['path' => ['id' => '1/2']]],
            'dots only'    => [['path' => ['id' => '..']]],
            'space'        => [['path' => ['id' => 'a b']]],
            'query string' => [['path' => ['id' => '1?x=1']]],
            'missing'      => [[]],
            'list'         => [['path' => ['id' => [1]]]],
            'trailing line' => [['path' => ['id' => "5\n"]]],
        ];
    }

    #[DataProvider('rejectedResourceValues')]
    public function test_resource_path_values_must_be_one_segment(array $input): void
    {
        $this->expectException(BadRequestException::class);
        $this->plan(['resource' => '_table/orders/{path.id}'], $input);
    }
}
