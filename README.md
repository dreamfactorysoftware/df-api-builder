# DreamFactory API Builder

`df-api-builder` is a human-first custom API builder for DreamFactory.

The package stores custom API definitions, endpoint definitions, execution
plans, and response mappings. The first runtime slice supports testing a
service-backed endpoint with one or more `service_request` steps.

AI assistance should draft or refine these definitions later, but it is not
required to create, edit, publish, or run custom APIs.

## Initial Service Resources

```text
api-builder/apis
api-builder/endpoints
api-builder/test
```

## First Execution Shape

```json
{
  "endpoint_id": 1,
  "path_params": {
    "id": 42
  },
  "query": {},
  "body": {}
}
```

## Execution-plan step types

- **`service_request`** — dispatch to a backing DF service (database / file /
  remote) in the API's workspace. The service and method are used exactly as
  written; `resource`, `params` and `body` resolve placeholders (see below).
- **`transform`** — reshape a prior step's data in-memory (no backing request),
  so an endpoint can shape its response without a script. `from` resolves a
  context path; `ops` run in order.

```json
{
  "id": "shaped",
  "type": "transform",
  "from": "{steps.customers.resource}",
  "ops": [
    { "op": "pick", "fields": ["id", "name", "email"] },
    { "op": "rename", "map": { "name": "customer_name" } },
    { "op": "limit", "count": 25 }
  ]
}
```

Transform ops: `pick`, `omit`, `rename`, `defaults`, `filter`, `sort`, `first`,
`limit`, `count`, `wrap`, `unwrap`. Each handles a resource-wrapped list, a bare
list, or a single record.

- `filter` — `{ "op": "filter", "field": "status", "cmp": "eq", "value": "shipped" }`
  (cmp: `eq`, `ne`, `gt`, `gte`, `lt`, `lte`, `contains`, `in`).
- `sort` — `{ "op": "sort", "by": "total", "dir": "desc" }`.

## Placeholders in a service_request step

`{path.*}`, `{query.*}`, `{body.*}` and `{steps.<key>.*}` resolve request and
step data. A param whose whole value is one placeholder gets the value as is
(any type); a placeholder inside longer text is written into the text.

- **`resource`** — each value must be one path segment (letters, digits and
  `_ . - ~ : @`), so `_table/orders/{path.id}` reads one record.
- **Database query options** (steps that target a database service):
  - `filter`, `having` — values are written by type. Numbers stay numbers,
    booleans become `true`/`false`, and text is single-quoted unless the
    placeholder already sits inside a quoted literal (`name like '%{query.q}%'`).
    Text may not contain `( ) ' " \` or control characters, nor a comma inside
    an `IN (...)` list; a list value inside `IN ({body.ids})` expands to its
    items. A placeholder outside a literal needs a value. Placeholders are
    always written as values, so a field name chosen by the request needs the
    whole-option setting below.
  - `filter`, `having` in object form (for example
    `{"customer_id": "{body.cid}"}`) — each value must be a single text,
    number or boolean value.
  - `order`, `group`, `fields`, `related`, `id_field` — values may contain only
    field names, numbers, `ASC`/`DESC`, commas and spaces (`*` too when
    `caller_query_params` is set).
  - `ids` — record ids (letters, digits, `_ . - : @`), or a list of them.
  - A request value is used as the whole `filter`, `having`, `order`, `group`,
    `fields` or `related` option (for example `"filter": "{query.filter}"`)
    only when the endpoint policy sets `"caller_query_params": true`. The
    same setting accepts lists and objects as object-form filter values.
- Any other param, and every param of a file or remote service step, is
  filled as written.

A value that does not fit these rules returns 400 Bad Request with a message
naming the placeholder and option.

```json
{
  "type": "service_request",
  "service": "db",
  "resource": "_table/orders",
  "params": {
    "filter": "(customer_id = {path.id}) AND (status = {query.status})",
    "order": "{query.sort} DESC",
    "fields": "id,status,total"
  }
}
```

## Testing an endpoint (step-by-step trace)

`POST api-builder/test` with `"trace": true` returns an envelope with a
per-step trace — each step's target, status, output preview, and timing, and it
pinpoints the failing step:

```json
{
  "ok": true,
  "result": { "...": "mapped response" },
  "trace": [
    { "key": "customers", "type": "service_request", "service": "db",
      "resource": "_table/customers", "method": "GET", "ok": true,
      "preview": "25 row(s)", "ms": 11 }
  ]
}
```

Without `trace`, the raw result is returned (back-compatible). The admin UI's
**Preview** panel renders this trace.
