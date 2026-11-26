# ORK API v2 (`orkservice/Api/`)

REST API at `/api/v2`. It is self-documenting: an endpoint is a PHP method with OpenAPI attributes, and the router
is compiled from those attributes. No attribute, no route. The binding rules are in
`agent-instructions/api-v2-standard.md`; the endpoint contract is `docs/api-v2/plan/01-resource-catalog.md`;
the design is under `docs/api-v2/plan/`. This file is the step-by-step.

## Layout

| Path | Holds |
|---|---|
| `src/V2/Resources/<Family>Resource.php` | Handlers: `public function name(Request $request, Context $ctx): Result`, each with its attributes. Input mapping, domain calls, output mapping. No SQL |
| `src/V2/Schemas/<Name>.php` | Schema classes: attributes only |
| `src/V2/OpenApi.php` | Tags, security schemes, shared path/query parameters and shared problem responses. Complete; you do not edit it |
| `src/Kernel`, `src/Policy`, `src/Auth`, ... | The runtime (request, middleware, policies, presenter). Do not change a public signature |
| `generated/`, `spec/` | Build output: `routes.v2.php`, `schemas.v2.php`, `v1-map.json`, `openapi.v2.json`. Never hand-edited |
| `system/lib/ork3/class.ApiData<Family>.php` | The only place new SQL for a family may live |
| `tests/Integration/Api/V2/<Family>Test.php` | Resource tests (extend `tests/Support/ApiTestCase.php`) |

## Add an endpoint in ten steps

The worked example is the **Players resource**: `src/V2/Resources/PlayersResource.php`,
`src/V2/Schemas/Player*.php`, `system/lib/ork3/class.ApiDataPlayers.php`, `tests/Integration/Api/V2/PlayersTest.php`.
Open it beside this list and copy its shape.

1. **Find the catalog row** in `docs/api-v2/plan/01-resource-catalog.md` (method and path, scope, policy, notes, the v1
   method it replaces after `←`). Your operation matches it. No row: stop and ask; do not invent endpoints, scopes or
   policies. Path parameter names are fixed by catalog section 0 (`{note_id}` under `/players`, `{court_note_id}`
   under `/courts`, ...).
2. **Pick the family file.** Add the method to the family's `<Family>Resource.php` (create the class if the family has
   none; `final class`, no constructor state). The tag is exactly one of those declared in `OpenApi.php`.
3. **Write the attributes first.** An `#[OA\Get|Post|Put|Patch|Delete(...)]` with `path` (`/v2/...`), `operationId`
   (camelCase verbNoun, unique, never renamed), `summary` (one line, 80 characters at most), `description` (40+
   characters: what it returns or changes, who may call it, side effects, limits), `tags`, `security`, every
   parameter (shared ones by `new OA\Parameter(ref: '#/components/parameters/<Name>')`; query parameters with bounds:
   `minimum`/`maximum`, or `maxLength`/`enum`, `limit` capped at 200; arrays `style: form, explode: false` with
   `maxItems`), a request body for `POST`/`PUT`/`PATCH`, and the responses: the success body is
   `#/components/schemas/<Name>Envelope` or `<Name>ListEnvelope` (the build synthesises the envelope; never write one)
   plus each error by reference to `#/components/responses/Problem4xx` (401 and 403 for any non-public policy, 404 with
   a path parameter, 422 with a body, 429). Security: `[[], ['orkKey' => []]]` public, `[['orkKey' => []]]` key only,
   `[['orkKey' => [], 'bearer' => []]]` actor needed; a `key` policy that lets a session token widen the view lists
   both of the last two as alternatives (Players `getPlayer`).
4. **Declare the extensions** in `x: [...]` (written without the `x-` prefix):
   `ork-scope` (one of `Ork\Api\Auth\Scopes::ALL`, or `public` with the `public` policy), `ork-policy` (a name from
   `PolicyRegistry::NAMES` with its arguments, e.g. `['name' => 'player.officer', 'player' => 'path.player_id',
   'role' => 'edit']`; arguments are literals, `path.<name>`, `query.<name>`, `body.<name>`, or a fact reference
   `['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id']` for a child id
   under a parent path; the argument table is plan section 3.6 in `docs/api-v2/plan/02-phase-1-foundation.md`),
   `ork-cost` (1, 5 or 25), `ork-person-level` (true or false, required whenever the policy includes `key`; true where
   the response shows named people's whereabouts, awards, rosters or profiles), `ork-replaces` (`['Class/Method']` of
   the v1 method), and where they apply `ork-cache` (seconds; `GET` only, public or `key` policy), `ork-idempotent`,
   `ork-if-match`, `ork-max-body`, `ork-stream`, `ork-sunset`.
5. **Write the schemas** in `src/V2/Schemas/<Name>.php` (`#[OA\Schema]` on an empty `final class`). Every response
   property declares `description`, `type` (nullable as `['T', 'null']`), `example` and `x: ['ork-visibility' => ...]`
   (`public`, `authenticated`, `self`, `officer`, `admin`, or a named rule). `public` properties are in `required`;
   a property above `public` is never in `required`. No `oneOf`/`anyOf`/`allOf`/`not` except the nullable reference
   the standard allows. Request schemas use `additionalProperties: false`, an example and only the keywords listed
   below, and never an identity or privilege field (the actor is `$ctx->actorId()`). Prefix the schema name with the
   family noun.
6. **Write the handler body.** Read `$request->params` (path, already cast) and `$request->input['query'|'body']`
   (validated); call the domain with `$ctx->domain(\Class::class)->Method([...])`, passing `$ctx->token()` where the
   domain wants a token; unwrap with the explicit `DomainResult::nested` (`['Status' => ['Status' => ...], ...]`),
   `::flat` (`['Status' => int, 'Error', 'Detail']`, as `Player::AddNote` and `AddAward`; reading a flat status as
   nested once caused double grants) or `::raw`, then `->orThrow()`; map domain keys to schema properties; return
   `Result::ok|collection|created|noContent(...)` with a `Subject` where the schema has tiered properties. Errors
   are `throw new Problem(...)` with an `ErrorCodes` constant; never `die`, never an error inside a 200.
7. **New queries** go in `system/lib/ork3/class.ApiData<Family>.php` (extends `Ork3`; public methods snake_case
   with an underscore; array results). Bound parameters (`$this->db->Clear(); $this->db->pid = $id; ... DataSet('... :pid')`)
   or `(int)` casts; never the legacy string-escape shim (a no-op; gate 2 greps for its name, so do not spell it even in docs under this directory). Never add a public method to a class listed in
   `orkservice/Json/index.php` and never add a class to that list. Gate 5 (`tools/api-spec/sql-gate.php`) fails
   closed; its one escape is a `// sql-gate: ok - <reason of 10+ characters>` comment, justified in the PR.
8. **Write the tests** in `tests/Integration/Api/V2/<Family>Test.php`, extending `ApiTestCase` (one DB connection,
   keys from `ApiKeyFixture`, sessions from `ApiSessionFixture`, seeded data removed in `tearDown`; an override of
   `tearDown()` calls `parent::tearDown()`). Cover per route: the generic cases via `assertBoundary`, a happy path per
   viewer tier, missing key, missing scope, missing actor, cross-tenant, unknown id, invalid input. A test class that
   extends PHPUnit's `TestCase` directly and opens its own PDO or fixture connections must `use ApiReleasesConnections;`.
   Tests never log in as a real account.
9. **Build, lint, check, gate, test**, in this order, and read the output:

       php tools/api-spec/build.php                 # lints, then writes the four generated files
       php tools/api-spec/build.php --check         # must exit 0
       node_modules/.bin/redocly lint orkservice/Api/spec/openapi.v2.json
       sh tools/api-spec/gates.sh
       ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.api-unit.xml.dist --no-coverage
       ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Integration/Api/V2/<Family>Test.php

   In a git worktree there is no `vendor/` or `node_modules/`: set `ORK_API_TOOLS_ROOT` to a checkout that has them
   (build.php, gates.sh and the hook resolve through it) and call `"$ORK_API_TOOLS_ROOT"/vendor/bin/phpunit` and
   `"$ORK_API_TOOLS_ROOT"/node_modules/.bin/redocly`. A lint failure prints the rule id (`OP-05`, `SC-02`, ...); the
   rules are in `docs/api-v2/plan/04-standards.md` section 3 and `tools/api-spec/src/Linter.php`.
10. **Commit.** Stage explicit paths (never `git add -A`; never `system/lib/ork3/class.Authorization.php`). On a task
    branch commit with `ORK_API_SPEC_STAGE=0` so the generated files stay out of it (the orchestrator regenerates
    once per wave); on the integration branch the hook regenerates and stages them. There is no separate documentation
    step: the in-app explorer (`Route=ApiDocs`, F-26) reads the committed spec, so the endpoint appears there with its
    attributes, its example and the generated `Access:` line.

## Tooling installs

- `composer install --ignore-platform-req=ext-redis` (the lockfile needs PHP 8.4; the runtime is 8.1, so everything
  under `orkservice/Api/` stays 8.1-compatible: no readonly classes, DNF types or trait constants).
- `npm ci --ignore-scripts` (the `postinstall` rewrites vendored FullCalendar files, which the API tooling does not need).
- Test environment: `ENVIRONMENT=TEST`. The DB-free unit suite is `phpunit.api-unit.xml.dist`.

## Request keywords the validator supports

Request schemas (query, path and body) may use only these (`SchemaValidator::SUPPORTED_KEYWORDS`, lint RB-02):
`type`, `enum`, `const`, `format`, `pattern`, `minimum`, `maximum`, `minLength`, `maxLength`, `minItems`, `maxItems`,
`uniqueItems`, `items`, `properties`, `required`, `additionalProperties` (false), `default`. Formats: `date`,
`date-time`, `local-date-time`, `time`, `email`, `uri` (http, https, mailto), `int32`, `int64`. A `pattern` must stay
inside the subset PCRE and ECMA-262 agree on (no lookbehind, no possessive quantifiers, no `\A` or `\z`).

## Pages that reveal or accept a key (shell and vendored assets)

The web pages beside the API (admin keys, owner confirmation, the explorer) load no third-party **script**: a
controller sets `$this->data['suppress_third_party_scripts'] = true` and the shared shell
(`orkui/template/default/default.theme`) then omits the tag-manager, gtag and analytics-beacon scripts. For
DataTables and Flatpickr on such a page, include `orkui/template/revised-frontend/_key_page_vendor_assets.tpl`
(`<?php include __DIR__ . '/_key_page_vendor_assets.tpl'; ?>`: pinned local copies with SRI) instead of the CDN tags
other house pages use. UI work stays in `orkui/template/revised-frontend/` (never add entry points under
`template/default/`), `.tpl` files are plain PHP, dark mode through `html[data-theme="dark"]` with the `--ork-*`
tokens, no native `confirm`/`alert`/`prompt`.
