# API v2 spec tooling

Home of the OpenAPI 3.1 spec build for the v2 REST API (`orkservice/Api/`).

- `php tools/api-spec/build.php` builds `orkservice/Api/spec/openapi.v2.json` and the compiled tables in `orkservice/Api/generated/` (added by later tasks).
- `php tools/api-spec/build.php --check` lints, rebuilds into a temp dir (twice, to prove determinism) and exits 1 with a per-file diff summary when lint fails or any output differs from the file on disk (`--out=DIR` changes where it looks); exit 2 is a tool error. The plain build lints too and writes nothing when lint fails.
- `redocly.yaml` (repo root) configures `redocly lint` (`recommended-strict`, with `operation-4xx-response` and `no-invalid-media-type-examples` as errors; `info-license` and `no-unused-components` off).
- Lint: `node_modules/.bin/redocly lint orkservice/Api/spec/openapi.v2.json`.
- Codegen smoke (H-10, dev-only): `sh tools/api-spec/codegen-smoke.sh` generates TypeScript types from `openapi.v2.json` with the `openapi-typescript` version pinned in `package.json` devDependencies (it refuses a different installed version and any generator warning), then runs `tsc --noEmit --strict` over `tools/api-spec/codegen-smoke/client.ts`: a client that calls `getPlayer`, `listPlayerAttendance` (following `links.next`) and `createPlayerNote` (narrowing on `Problem.code`). It catches anonymous schemas, duplicated names and unusable envelopes that lint cannot. In a worktree: `ORK_API_TOOLS_ROOT=../api-v2-phase-1 sh tools/api-spec/codegen-smoke.sh`. PHPUnit runs it as `tests/Integration/Api/CodegenSmokeTest.php` (skipped when the tools are absent).
- Contract conformance (H-10): `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Integration/Api/ContractConformanceTest.php` checks the published document against the running server (`tests/Support/OpenApiResponseValidator.php`): every example, an error response per operation, a success response per reachable read operation, and every `x-ork-replaces` entry.

Tools come from `vendor/` (swagger-php, `composer install --ignore-platform-req=ext-redis`) and `node_modules/` (`@redocly/cli`, `openapi-typescript`, `rapidoc`; `npm ci`). In a worktree, set `ORK_API_TOOLS_ROOT` to the checkout that has them installed.

## Layout

- `build.php`: entry point; never loads `startup.php`; prints the PHP and swagger-php versions and the autoloader it used.
- `src/Scanner.php`: runs swagger-php (attributes only) and records each operation's handler from its source context.
- `src/SchemaCompiler.php`: compiles schemas to the plan 3.13 node shape (`generated/schemas.v2.php`, route `params`/`query`/`body`).
- `src/RouteCompiler.php`: compiles the plan 3.9 route table (`generated/routes.v2.php`) and `generated/v1-map.json`.
- `src/Linter.php`: the ORK lint rules of the standard (section 3): `Linter::lint($doc, $handlers, $resourcesDir)` returns `[rule, where, message]` rows. Rule data comes from the runtime (`PolicyRegistry::NAMES`, `Scopes::ALL`, `SchemaValidator`, `PatternSubset`, `RuleRegistry`, `Idempotency::NEVER_STORE`), never a copy.
- `src/SpecWriter.php`: writes `spec/openapi.v2.json` (OpenAPI 3.1.0, stable key order, trailing newline) and the PHP tables; synthesises every referenced `<Name>Envelope` / `<Name>ListEnvelope` from `OpenApi::envelopeSchema()` and the components they share (`ItemLinks`, `ItemMeta`, `ListLinks`, `ListMeta`) from `OpenApi::envelopeParts()`, fills the `Problem.code` enum and title list from `ErrorCodes::TITLES`, and appends the generated `Access: ...` line (scope, policy, cost, caching, idempotency, If-Match, body cap, deprecation) to every operation description.
- `src/NavManifest.php` and `nav/`: the docs navigation manifest (DOC-IA). `nav/index.php` lists the explorer's sections (`x-tagGroups`) in order, each naming its tag files; `nav/<slug>.php` holds one tag: `name`, `description` (a short workflow guide; `[text](op:operationId)` links become RapiDoc anchors, `<tag slug>--<operation slug>`) and the ordered `operations`. The build assigns every operation's tag from it, emits `tags` and `x-tagGroups` in its order, and orders `paths` by it (a path sits at its first operation's place). Gates NAV-01 to NAV-04 (standard section 3) run with the lint rules: every operation placed exactly once, no unknown ids, every tag complete and non-empty, and the manifest order equal to the order RapiDoc shows (one path's methods together, GET, PUT, POST, DELETE, PATCH). `build.php --nav=DIR` reads another manifest (tests).
- `orkservice/Api/src/V2/OpenApi.php`: info, servers, security schemes, shared parameters, shared problem responses and shared schemas. Complete on day one; fan-out tasks never edit it. No tags (OP-17).

Outputs are byte-for-byte deterministic. `orkservice/Api/generated/` is excluded from php-cs-fixer, so the pre-commit formatter never rewrites them.

Compiler conventions (beyond plan 3.9/3.13):

- `x-ork-max-body` (bytes) sets a route's `max_body`; default 65536.
- An operation without a request body compiles to `body => null`, `body_types => []`: any non-empty body is refused with 415.
- A multipart-only body compiles to `body => null` with `body_types => ['multipart/form-data']`.
- A 2xx response without content (204) compiles to `response => ['schema' => null, 'collection' => false]`.
- `x-ork-scope` and `x-ork-policy` are required by the compiler itself (fail closed). Either may be chosen by an entity type in the path (`{by: path.<parameter>, when: {<type>: <rule>}}`, one rule per `enum` value, lint OP-20); the Router resolves it (`Kernel\RouteCases`).
- These also fail the build: a `$ref` cycle, a composition keyword, a keyword the node shape cannot carry, and a response property without `x-ork-visibility`.

## Hooks, gates and CI (F-27)

- `sh tools/api-spec/gates.sh`: the five grep, syntax and SQL gates (04-standards section 3). `ORK_API_GATES_LINT=host` forces gate 4 onto the host PHP.
- `php tools/api-spec/sql-gate.php system/lib/ork3/class.Api*.php`: gate 5. It fails closed: every write to a variable that reaches SQL must be provable (by-reference arguments, array_push, destructuring, closure shadowing and later reassignment are violations). The only escape is `// sql-gate: ok - <reason of at least 10 characters>` on its own line directly above the statement or trailing it (docblocks do not count); gates.sh and the hook list every escape in force. Out of scope (deliberate obfuscation, caught in review): `extract()` and variable-variables (`$$name`).
- `sh tools/api-spec/check-rapidoc.sh`: RapiDoc integrity (template comment, integrity attribute, vendored file); passes with a notice until F-26 lands.
- `.githooks/pre-commit` step 1c runs the gates, the build and `redocly lint`, then stages the four generated files unless `ORK_API_SPEC_STAGE=0`. `.githooks/pre-push` runs `build.php --check` (lint only under `ORK_API_SPEC_STAGE=0`). Both warn loudly and let the commit or push through when php, swagger-php or redocly cannot be found; CI is the enforcing gate.
- `.github/workflows/api.yml`: jobs `spec`, `php81`, `unit`, `breaking` (pull requests only); no `paths:` filters, so required checks always report. Install with `npm ci --ignore-scripts` (the `postinstall` rewrites vendored FullCalendar files) and `composer install --ignore-platform-req=ext-redis`.

