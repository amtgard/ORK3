# API v2 spec tooling

Home of the OpenAPI 3.1 spec build for the v2 REST API (`orkservice/Api/`).

- `php tools/api-spec/build.php` builds `orkservice/Api/spec/openapi.v2.json` and the compiled tables in `orkservice/Api/generated/` (added by later tasks).
- `php tools/api-spec/build.php --check` lints, rebuilds into a temp dir (twice, to prove determinism) and exits 1 with a per-file diff summary when lint fails or any output differs from the file on disk (`--out=DIR` changes where it looks); exit 2 is a tool error. The plain build lints too and writes nothing when lint fails.
- `redocly.yaml` (repo root) configures `redocly lint` (`recommended-strict`, with `operation-4xx-response` and `no-invalid-media-type-examples` as errors; `info-license` and `no-unused-components` off).
- Lint: `node_modules/.bin/redocly lint orkservice/Api/spec/openapi.v2.json`.

Tools come from `vendor/` (swagger-php, `composer install --ignore-platform-req=ext-redis`) and `node_modules/` (`@redocly/cli`, `openapi-typescript`, `rapidoc`; `npm ci`). In a worktree, set `ORK_API_TOOLS_ROOT` to the checkout that has them installed.

## Layout

- `build.php`: entry point; never loads `startup.php`; prints the PHP and swagger-php versions and the autoloader it used.
- `src/Scanner.php`: runs swagger-php (attributes only) and records each operation's handler from its source context.
- `src/SchemaCompiler.php`: compiles schemas to the plan 3.13 node shape (`generated/schemas.v2.php`, route `params`/`query`/`body`).
- `src/RouteCompiler.php`: compiles the plan 3.9 route table (`generated/routes.v2.php`) and `generated/v1-map.json`.
- `src/Linter.php`: the ORK lint rules of the standard (section 3): `Linter::lint($doc, $handlers, $resourcesDir)` returns `[rule, where, message]` rows. Rule data comes from the runtime (`PolicyRegistry::NAMES`, `Scopes::ALL`, `SchemaValidator`, `PatternSubset`, `RuleRegistry`, `Idempotency::NEVER_STORE`), never a copy.
- `src/SpecWriter.php`: writes `spec/openapi.v2.json` (OpenAPI 3.1.0, stable key order, trailing newline) and the PHP tables; synthesises every referenced `<Name>Envelope` / `<Name>ListEnvelope` from `OpenApi::envelopeSchema()`, fills the `Problem.code` enum and title list from `ErrorCodes::TITLES`, and appends the generated `Access: ...` line (scope, policy, cost, caching, idempotency, If-Match, body cap, deprecation) to every operation description.
- `orkservice/Api/src/V2/OpenApi.php`: info, servers, tags, security schemes, shared parameters, shared problem responses and shared schemas. Complete on day one; fan-out tasks never edit it.

Outputs are byte-for-byte deterministic. `orkservice/Api/generated/` is excluded from php-cs-fixer, so the pre-commit formatter never rewrites them.

Compiler conventions (beyond plan 3.9/3.13):

- `x-ork-max-body` (bytes) sets a route's `max_body`; default 65536.
- An operation without a request body compiles to `body => null`, `body_types => []`: any non-empty body is refused with 415.
- A multipart-only body compiles to `body => null` with `body_types => ['multipart/form-data']`.
- A 2xx response without content (204) compiles to `response => ['schema' => null, 'collection' => false]`.
- `x-ork-scope` and `x-ork-policy` are required by the compiler itself (fail closed); a `$ref` cycle, a composition keyword, a keyword the node shape cannot carry, or a response property without `x-ork-visibility` fails the build.
