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
| `src/V2/OpenApi.php` | Security schemes, shared path/query parameters and shared problem responses. Owned by W-00 in Phase 3; family tasks do not edit it. Tags live in the navigation manifest, `tools/api-spec/nav` (DOC-IA) |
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
   policies. Once you are told to proceed, add the row to the catalog in the same PR, directly under its neighbours
   (same table, same columns), and copy the neighbouring row's scope, policy and cache (a sub-route of a public
   org read such as `GET /kingdoms/{kingdom_id}` takes that row's choices). The catalog is hand-written: the build
   never touches it, so a new operation that is not in it leaves the catalog stale. Path parameter names are fixed by catalog section 0 (`{note_id}` under `/players`, `{court_note_id}`
   under `/courts`, ...).
2. **Pick the family file.** Add the method to the family's `<Family>Resource.php` (create the class if the family has
   none; `final class`, no constructor state). The attribute declares no tag (OP-17): add the `operationId` to the
   navigation manifest, `tools/api-spec/nav/<tag>.php`, at its place in the workflow (NAV-01 to NAV-04).
3. **Write the attributes first.** An `#[OA\Get|Post|Put|Patch|Delete(...)]` with `path` (`/v2/...`), `operationId`
   (camelCase verbNoun, unique, never renamed), `summary` (one line, 80 characters at most), `description` (40+
   characters: what it returns or changes, who may call it, side effects, limits), `security`, every
   parameter (shared ones by `new OA\Parameter(ref: '#/components/parameters/<Name>')`; query parameters with bounds:
   `minimum`/`maximum`, or `maxLength`/`enum`, `limit` capped at 200; arrays `style: form, explode: false` with
   `maxItems`), a request body for `POST`/`PUT`/`PATCH`, and the responses: the success body is
   `#/components/schemas/<Name>Envelope` or `<Name>ListEnvelope` (the build synthesises the envelope; never write one)
   plus each error by reference to `#/components/responses/Problem4xx` (401 and 403 for any non-public policy, 404 with
   a path parameter, 422 with a body, 429). Security: `[[], ['orkKey' => []]]` public, `[['orkKey' => []]]` key only,
   `[['orkKey' => [], 'bearer' => []]]` actor needed; a `key` policy that lets a session token widen the view lists
   both of the last two as alternatives (Players `getPlayer`). A **public** route (policy `public`) is the first form
   and declares only 200, 404 when it has a path parameter, 400/422 when it has input, and 429: lint requires 401 and
   403 only for a non-public policy. A **public route whose output widens with an actor** (a draft the caller manages,
   an officer-tier field) uses the three-element form `[[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]]` and
   declares `x: ['ork-actor-adds' => 'draft items the caller manages']` (required with that form, forbidden with any
   other; the build appends it to the description as "With a Bearer token: ..."); the two-element form stays the
   default. A `calendar_item.view` route (scope `public`, the policy decides per item) may use either form.

   **Shared helpers on `Context`** (handlers use only these; never a Semaphore, ResultCache or PolicyEngine directly):
   - `$ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, fn () => ...)`: concurrency slots, 503 `busy`.
   - `$ctx->cached(array $params, int $ttl, callable $compute): array`: the server-side result cache. The operation
     id comes from the route, the key carries a build version, the ttl is clamped to 1..86400. `$compute` gets no
     viewer and must not use `$ctx->token()` or `$ctx->actorId()`; the Presenter applies the tiers to the cached
     payload. Cached data must be plain arrays and scalars.
   - `$ctx->authorize(array $policy, bool $hidden = false)`: a policy check that depends on the data. A request-supplied
     id must be a fact reference (`['fact' => 'park', 'id' => 'query.park_id', 'field' => 'kingdom_id']`), never an id
     you resolved yourself; otherwise pass `hidden: true` so every refusal is 404.
   - The per-actor day caps are in `Limits` (`EXPLORER_PER_ACTOR_DAY`, `DISTANCE_MATRIX_PER_ACTOR_DAY`,
     `WEATHER_ARCHIVE_PER_ACTOR_DAY`), used with `$ctx->limiter()->hitDay(...)`.

   **Order matters: authorize first, then read the cache**, so a cache hit never answers a caller the policy refuses:

   ```php
   $ctx->authorize(['name' => 'kingdom', 'id' => ['fact' => 'park', 'id' => 'query.park_id', 'field' => 'kingdom_id'], 'role' => 'edit']);
   $rows = $ctx->cached(['park_id' => $parkId, 'from' => $from], 600, fn () => $this->reportRows($parkId, $from));
   ```
4. **Declare the extensions** in `x: [...]` (written without the `x-` prefix):
   `ork-scope` (one of `Ork\Api\Auth\Scopes::ALL`, or `public` with the `public` policy), `ork-policy` (a name from
   `PolicyRegistry::NAMES` with its arguments, e.g. `['name' => 'player.officer', 'player' => 'path.player_id',
   'role' => 'edit']`; arguments are literals, `path.<name>`, `query.<name>`, `body.<name>`, or a fact reference
   `['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id']` for a child id
   under a parent path; the argument table is plan section 3.6 in `docs/api-v2/plan/02-phase-1-foundation.md`; on a path that serves
   several entity types, either one may be chosen by the type, see below),
   `ork-cost` (1, 5 or 25), `ork-person-level` (true or false, required whenever the policy includes `key`; true where
   the response shows named people's whereabouts, awards, rosters or profiles), `ork-replaces` (`['Class/Method']` of
   the v1 method), and where they apply `ork-cache` (seconds; `GET` only, public or `key` policy), `ork-idempotent`,
   `ork-if-match`, `ork-max-body`, `ork-stream`, `ork-sunset`.
   **One path, several owner types.** When the handler, request and response are the same for each kind of owner, use
   one path (`/v2/banners/{owner_type}/{owner_id}`) and not one per type. Where the rule differs by type, write
   `ork-policy`, and `ork-scope` if it differs too, as `['by' => 'path.owner_type', 'when' => ['player' => <rule>,
   'park' => <rule>, ...]]` with one rule for every value of the parameter's `enum` (OP-20). The Router picks the rule
   before any check runs. The shared path parameters are `OwnerType`/`OwnerId` (player, park, kingdom, unit, event),
   `OrgType`/`OrgId` (park, kingdom) and `ScopeType`/`ScopeId` (kingdom, park, event, unit). Tests name one type of
   such an operation as `<operationId>@<type>`. A list that only filters by a parent takes a query parameter
   (`/v2/events?park_id=`) and answers 404 for an unknown parent.
   **Idempotent writes and credentials (CL-IDEM).** The stored request hash is keyed (`ORK_API_IDEMPOTENCY_SECRET`)
   and body fields named like a credential (`Kernel\SensitiveName::matches`: password, token, secret, ...) enter it only
   as a keyed digest, so a write that takes a password may be `ork-idempotent`. Its response must never echo a
   credential: one that does (`SensitiveName::isCredential`, non-empty string) is stored without its body, and a
   replay returns only the status, `Location` and `ETag`. An operation whose response is meant to carry a secret
   belongs in `Idempotency::NEVER_STORE` instead.
   **Replay before the policy (CL-P3B).** A retry of a COMPLETED write (same key, actor, operation, Idempotency-Key and
   body) is replayed by `IdempotencyReplay` before `PolicyCheck`, so a write that deletes the resource its path names
   (a merge, a delete) still replays. A new key, one in progress and a mismatched body stay after the policy.
   **Extra list meta.** A list's `meta` is `next_cursor` and `count` only. Any other key the handler puts in
   `Result::collection(..., $meta)` is declared per operation with `ork-list-meta`, a map of meta key to property
   schema, each with `type` (nullable as `['T', 'null']`), a `description` of at least 10 characters and an `example`:
   ```php
   x: [..., 'ork-list-meta' => [
       'truncated' => ['type' => 'boolean', 'description' => 'True when the list was cut at the cap.', 'example' => false],
       'anonymous' => ['type' => 'object', 'description' => 'Counts of attendees who are not named.', 'example' => ['count' => 2],
           'properties' => ['count' => ['type' => 'integer', 'description' => 'Number of anonymous attendees.', 'example' => 2]]],
   ]]
   ```
   The build publishes the operation's 200 as `allOf: [<Name>ListEnvelope, {meta: {truncated, anonymous}}]` and the
   route table carries `response.meta`; lint RS-01 checks the declaration (snake_case key, not `next_cursor` or `count`,
   a hand-written `allOf` is an error). In DEV and TEST a list response whose `meta` has an undeclared key is a 500.
   A route whose policy decides for itself (`public`, `link_token`, `calendar_item.view`) declares no 401 or 403 (RS-02).
   **Defaults for a public org-data read** (a `GET` on kingdom, park, event or unit data the website shows a
   logged-out visitor; copy the neighbouring catalog row when it says otherwise):

   | Extension | Value |
   |---|---|
   | `security` | `[[], ['orkKey' => []]]` |
   | `ork-policy` | `['name' => 'public']` |
   | `ork-scope` | `public` (policy `public` and scope `public` go together, lint OP-07) |
   | `ork-cost` | 1 |
   | `ork-cache` | 300 (seconds; the catalog row's value wins, e.g. 3600 or 86400 for reference lists) |
   | `ork-person-level` | `false` (optional on a public route: lint OP-13 requires it only when the policy includes `key`, and any declared value must be a boolean) |
   | `ork-replaces` | the v1 `Class/Method` only when a v1 equivalent exists (the catalog row's `←`); omit it otherwise |

   **A public route with a path id answers its own 404.** A public policy has no fact reference, so the handler
   checks that the row exists and throws `new Problem(404, ErrorCodes::NOT_FOUND, 'Kingdom not found')`
   (see `PlayersResource::noteOf`). A `key` policy with a `player` argument gives that 404 itself, before the handler.
5. **Write the schemas** in `src/V2/Schemas/<Name>.php` (`#[OA\Schema]` on an empty `final class`). Every response
   property declares `description`, `type` (nullable as `['T', 'null']`), `example` and `x: ['ork-visibility' => ...]`
   (`public`, `authenticated`, `self`, `officer`, `admin`, or a named rule). `public` properties are in `required`;
   a property above `public` is never in `required`. No `oneOf`/`anyOf`/`allOf`/`not` except the nullable reference
   the standard allows. Request schemas use `additionalProperties: false`, an example and only the keywords listed
   below, and never an identity or privilege field (the actor is `$ctx->actorId()`). Prefix the schema name with the
   family noun, noun first (`KingdomSummary`, `PlayerNote`). `required` is written once on the `#[OA\Schema]` itself
   (as `Player` does), listing every `public` property; the per-property attribute holds only the visibility. Where
   the legacy value for "none" is 0 or an empty string (a parent id of 0, a zero date), declare the property
   `['T', 'null']` and map it to `null` in the handler (`PlayersResource::id()` and `::text()` do this); never emit 0
   for "no value".
6. **Write the handler body.** Read `$request->params` (path, already cast) and `$request->input['query'|'body']`
   (validated); call the domain with `$ctx->domain(\Class::class)->Method([...])`, passing `$ctx->token()` where the
   domain wants a token; unwrap with the explicit `DomainResult::nested` (`['Status' => ['Status' => ...], ...]`),
   `::flat` (`['Status' => int, 'Error', 'Detail']`, as `Player::AddNote` and `AddAward`; reading a flat status as
   nested once caused double grants) or `::raw`, then `->orThrow()`; map domain keys to schema properties; return
   `Result::ok|collection|created|noContent(...)` with a `Subject` where the schema has tiered properties. Errors
   are `throw new Problem(...)` with an `ErrorCodes` constant; never `die`, never an error inside a 200.
7. **New queries** go in `system/lib/ork3/class.ApiData<Family>.php`. Never add a public method to a class
   listed in `orkservice/Json/index.php` and never add a class to that list. Recipe for a new family class (copy
   `class.ApiDataPlayers.php`):
   - A top-level class with no namespace and no `use` (`$ctx->domain()` rejects any name containing a backslash),
     `class ApiData<Family> extends Ork3`, a constructor that only calls `parent::__construct()`.
   - Public methods are snake_case with an underscore (`kingdom_summary`, never `KingdomSummary`), returning arrays.
   - Bound parameters: `$this->db->Clear();` first, then `$this->db->kid = $kingdomId;` and `... DataSet('SELECT ... WHERE kingdom_id = :kid')`
     (with `DB_PREFIX` on table names), or `(int)` casts. Never the legacy string-escape shim, never concatenated
     input. Gate 5 (`tools/api-spec/sql-gate.php`) fails closed on anything it cannot prove; its one escape is a
     `// sql-gate: ok - <reason of 10+ characters>` comment on the line above or trailing the statement, justified in the PR.
   - Check for failure: `db->query()`-style calls never return false, so read the result's SQLSTATE
     (`$rs->__ERROR[0][1]`, anything but `00000` is an error) and throw a `\RuntimeException`, else a broken query reads as "no rows".
   - Read rows with `while ($rs && $rs->Next()) { $rows[] = $rs->CurrentFieldSet(); }`; `DataSet()` returns nothing until `->Next()` is called.
8. **Write the tests** in `tests/Integration/Api/V2/<Family>Test.php`: a global class (no namespace, no `use`
   lines) extending `ApiTestCase` (one DB connection, keys from `ApiKeyFixture`, sessions from `ApiSessionFixture`,
   so `call('GET', $path, ['key' => [...], 'actor' => $playerId])`; an override of `tearDown()` calls
   `parent::tearDown()`). Seed rows through `new ApiFactsFixture($this->pdo)` in `setUp` (`$fx->insert('kingdom',
   ['name' => ..., 'abbreviation' => ..., 'parent_kingdom_id' => 0, 'active' => 'Active'])`, `insert('park', ...)`,
   `$fx->player([...])`; `active` is the string `Active` or `Retired`) and call `$fx->cleanup()` in `tearDown`. Tests
   never log in as a real account. `assertBoundary($operationId, $pathParams[, $body[, $query]])` (pass a valid `$query` when the route has a required query parameter; it is merged into every case) reads the **built** spec and
   the compiled routes, so run `php tools/api-spec/build.php` before the tests. Test matrix per policy class (`assertBoundary` skips the cases that do not apply):

   | Policy | Cases |
   |---|---|
   | `public` | `assertBoundary` (credentials in query; body cases if any), happy path with and without a key, an existing-but-hidden row if the route has one, unknown id 404 (a valid id that does not exist, e.g. 2147000000), `0` or beyond the id's maximum 404 (the router rejects an out-of-range path id with 404 `not_found`, never 422), invalid query/body 422 |
   | `key` | the above plus no key 401 `key_required`, a key without the scope 403 `insufficient_scope`, and one test per viewer tier the schema distinguishes (anonymous key, signed-in stranger, self, home-park officer, other-kingdom officer, admin) asserting the exact property set each sees |
   | actor-requiring (`authenticated`, `self`, `player.officer`, `park`, ...) | all of the above plus a key with scope but no actor 401 `actor_required`, an actor without authority 403 (or 404 where the policy hides existence), cross-tenant (an officer of another kingdom), a child id under the wrong parent 404 |
   | writes | additionally 422 for each invalid field, the audit row, and the domain's own refusal mapped through `DomainResult::...->orThrow()` |

   A test class that extends PHPUnit's `TestCase` directly and opens its own PDO or fixture connections must
   `use ApiReleasesConnections;`. The integration tests need the Docker test database: without it every test is
   skipped (`ork3_test_db_available()`), and a skipped run is not a pass, so read the "Skipped" count in the output.
9. **Build, lint, check, gate, test**, in this order, and read the output:

       php tools/api-spec/build.php                 # lints, then writes the four generated files
       php tools/api-spec/build.php --check         # must exit 0
       node_modules/.bin/redocly lint orkservice/Api/spec/openapi.v2.json
       sh tools/api-spec/gates.sh
       ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.api-unit.xml.dist --no-coverage
       ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Integration/Api/V2/<Family>Test.php

   The first four need no database. The fifth is the DB-free unit suite CI runs (`tests/Unit/Api`, no `startup.php`);
   the sixth runs your family test (the standard's section 5 also names `tests/Unit/Api` under `phpunit.xml.dist`,
   which works too but loads the full bootstrap). Gate 4 is `php -l`: it uses the PHP 8.1 container
   (`ork3-php8-app`) when it is running and serves this checkout, otherwise it falls back to the host PHP and prints a
   notice (CI always uses 8.1), so Docker is recommended, not required for the gate. In a git worktree there is no
   `vendor/` or `node_modules/`: either run `composer install --ignore-platform-req=ext-redis` and `npm ci --ignore-scripts` inside the
   worktree, or set `ORK_API_TOOLS_ROOT` to a checkout that has them (build.php, gates.sh and the hook resolve through
   it) and call `"$ORK_API_TOOLS_ROOT"/vendor/bin/phpunit` and `"$ORK_API_TOOLS_ROOT"/node_modules/.bin/redocly`. A lint
   failure prints the rule id (`OP-05`, `SC-02`, ...); the rules are in `docs/api-v2/plan/04-standards.md` section 3 and
   `tools/api-spec/src/Linter.php`.
10. **Commit.** Stage explicit paths (never `git add -A`; never `system/lib/ork3/class.Authorization.php`). On a task
    branch commit with `ORK_API_SPEC_STAGE=0` so the generated files stay out of it (the orchestrator regenerates
    once per wave); on the integration branch the hook regenerates and stages them. `ork-replaces` feeds `generated/v1-map.json` by itself (no v1 method, no entry; nothing to edit). There is no separate documentation
    step: the in-app explorer (`Route=ApiDocs`, F-26) reads the committed spec, so the endpoint appears there with its
    attributes, its example and the generated `Access:` line.

## Shared value and existence helpers (`src/V2/Support/Values.php`, `Exists.php`)

Never write a private `id()`, `text()`, `date()` or `requirePark()` in a resource or mapper (ruling J-7); call these.
Both are static and pure of side effects other than the 404.

`Values` (input normalisers; legacy "none" becomes null):

| Method | Returns | Rule |
|---|---|---|
| `Values::id(mixed): ?int` | positive int | numeric strings count; zero, negative, junk (`3abc`), arrays and bools are null |
| `Values::text(mixed): ?string` | trimmed string | `''`, whitespace, null, arrays and bools are null. Trimmed, unlike nine older copies (R16-2) |
| `Values::date(mixed): ?string` | `Y-m-d` | a real calendar date (`checkdate`); a datetime's date part is taken; zero, impossible and non-string values are null |
| `Values::dateTime(mixed): ?string` | `Y-m-d\TH:i:s` | from the space or `T` form, valid clock time, no offset (event-local); zero and malformed are null |

`Exists` (404 `not_found` when the row is missing; an id below 1 is a miss without a query). Each returns the row's
`ApiFacts` scope, so use it instead of a second lookup. The optional last argument replaces the 404 title.

| Method | Row | Scope returned |
|---|---|---|
| `Exists::kingdom($ctx, $id, $title?)` | kingdom or principality | `parent_kingdom_id`, `active` |
| `Exists::park($ctx, $id, $title?)` | park | `kingdom_id`, `active` |
| `Exists::player($ctx, $id, $title?)` | player (memoised per request) | `Context::playerScope` row |
| `Exists::unit($ctx, $id, $title?)` | unit | `type`, `active` |
| `Exists::publishedEvent($ctx, $id, $title?)` | event, published only (via `EventDraftRule::isPublished`) | `kingdom_id`, `park_id`, `unit_id`, `owner_player_id`, `status` |

For a `/{org_type}/{org_id}` path, `ParkOrKingdom::of($request, $ctx)` does the same for either type: it returns
`[type, id]` or answers 404, and `ParkOrKingdom::subject($type, $id)` is the matching `Subject`.

`Exists` answers existence, not visibility. A route whose object can be hidden from the caller (a draft event for a
single-event read) uses `EventVisibility::visibleEvent` and the policy layer. `publishedEvent` is the viewer-independent
form for aggregate and cached reports: a draft is 404 for every caller.

## Write helpers (`src/V2/Support/WriteSupport.php`) and write-route rules (Phase 3)

Every write route uses these; never a private copy (standard section 4, P3-08). All are static, take the validated
body or the `Request`, and either return or throw the `Problem` shown. Field names in `errors` are `body.<name>` /
`query.<name>`.

| Method | Returns | Refusal |
|---|---|---|
| `WriteSupport::exactlyOne(array $body, array $keys): string` | the one key sent (non-null) | none sent: 422 `required` on the first key; several: 422 `conflict` on the second sent key, in `$keys` order |
| `WriteSupport::bothOrNeither(array $body, array $keys): bool` | true when the whole pair was sent, false when none (M-7 pairs: `grantor_type`/`grantor_id`, `scope_type`/`scope_id`) | half a pair: 422 `required` on the missing key |
| `WriteSupport::requireConfirm(Request $r): void` | | the validated query lacks `confirm=true`: 422 `required` on `query.confirm`. Declare the shared parameter `#/components/parameters/Confirm` (P3-17) |
| `WriteSupport::ifMatch(Request $r, string $currentEtag): void` | | missing `If-Match`: 428; stale or weak: 412 `stale_resource`. Strong comparison; `$currentEtag` quoted or bare; `*` matches a row that has a tag. Call it with the tag read immediately before the write (P3-16) |
| `WriteSupport::parseRv(string $tag): ?int` | n of `"rv-<n>"` (quotes optional) | null for anything else, a weak tag or a list |
| `WriteSupport::parseQuotedTime(string $tag): ?string` | `Y-m-d H:i:s` of a schedule item tag (`T` form accepted) | null unless a real date and time |
| `WriteSupport::fieldTiers(array $body, array $tierMap, callable $holds): void` | | `x-ork-writable`: every body key must be in `$tierMap` (else `LogicException`, a handler bug); a tier of `null` means the route policy is enough; `$holds(string $tier): bool` is asked once per tier and only `true` holds it; the first field in `$tierMap` order above the caller is 403 `forbidden` naming it. A `null` value counts as sent |

Rules the policy layer applies to every write (W-00.2); a handler does nothing to get them:

- **Admin-only authority on writes (P3-22, U-P3-2).** On any method but GET and HEAD (except the read-only POSTs
  below), authority that rests only on the global-admin grant needs `admin:write` among the key's effective scopes, so it needs a secret key whose owner is an
  ORK admin (a publishable or acting key never holds it). Otherwise the answer is 403 `insufficient_scope`. An admin
  who also holds a real grant on the scope passes as before; reads are unchanged; non-admins are unaffected.
  `PolicyEngine::enforce` calls `PolicySupport::beginRequest` first: for such a request the global-admin grant is
  masked for the rest of the request, in `PolicySupport::gate`/`isAdmin` (answered by `ApiFacts::scoped_authority`,
  HasAuthority without the admin short-circuit) **and** in `\Ork3::$Lib->authorization`, `->authorizationgate` and what
  `$ctx->domain(\Authorization::class)` / `(\AuthorizationGate::class)` return, so the handler's domain call sees the
  same thing. Never build your own `new \Authorization()` in `src/V2` (`AdminMaskGuardTest` fails). On a `domain`
  route the refusal therefore comes from the domain (its own 403). Only the **actor's** global grant is masked:
  every check about another player (a target admin in "Only an Admin may update an Admin", `Legend::holdsRoleBeyond`)
  sees the real grants. An admin who also holds a real grant passes the policy, but on a write without `admin:write`
  they also lose the domain-level admin extras for the whole request: the admin tier (`Context::tierFor` caps them at
  officer where they hold a grant), the design keys an admin may set on another player, draft visibility as an admin,
  and any domain branch that asks `HasAuthority(actor, 'admin', …)`. They act exactly as the officer their grants make
  them. Note `Player::UpdatePlayer` `die()`s when a non-admin updates an admin; W-01 must refuse that case before the
  call. Test with an
  admin who holds no grant over the fixture: a publishable key is 403 `insufficient_scope`, a secret key owned by an
  admin with `admin:write` passes (`tests/Integration/Api/AdminWriteGateTest.php` shows the key shapes).
- **Read-only POSTs are reads.** `PolicySupport::READ_ONLY_OPERATIONS` lists, by operation id with the reason, the
  operations that use POST only to carry a large body and change nothing: `createMyAuthorizationCheck`,
  `queryReportsPopulation`, `createReportsPopulationExport`, `queryReportsAwards`. They are never masked, so an admin
  reads through them exactly as through a GET. Every other non-GET operation is a write, including one you add. A new
  read-only POST goes on the list only by deliberate decision, in the same PR, with its reason; it must be a POST with
  no idempotency and policy `authenticated` (`AdminMaskGuardTest` fails otherwise). Never list an operation that
  writes a row, even "only" a session or a cache entry.
- **Draft events (P3-04).** `event` and `org` with type `event`, `event.cap` and `attendance.scope` on an event or
  occurrence answer 404 to a refused caller of a draft they may not see (`EventDraftRule`). Handler-level parts stay in
  the handler: the self RSVP routes call `EventVisibility::visibleOccurrence` (404); `POST /events` with `copy_from`
  calls `EventVisibility::visibleEvent` on the source (404).
- **Fact kinds added (P3-05).** `bonus_granter` (`kingdom_id`, `player_id`; `DELETE …/bonus-credit-granters/{granter_id}`
  with `parent: path.kingdom_id`), and `court_artisan` now also carries `line_id`. A nested reference proves a
  grandchild: `['fact' => 'court_line', 'id' => ['fact' => 'court_artisan', 'id' => 'path.artisan_id', 'field' =>
  'line_id', 'parent' => 'path.line_id'], 'field' => 'court_id', 'parent' => 'path.court_id']` is 404 for an artisan
  of another line or a line of another court, read only after the policy allows.
- **One status vocabulary (P3-06).** `orThrow()` only on a standard result; the four non-standard families and every
  method that answers `null`, `[]`, `void` or `true` go through the task's `ApiData*` wrapper (0; -1 → 404; 3 → 409;
  4 → 422; 5 → 403), which reads back what the website reads back.
- **No memcached flush from a route a non-admin can reach (P3-09).** The limiter, semaphores and result cache share the
  store, so a flush resets every login throttle. Kingdom configuration writes go through
  `ApiDataKingdoms::set_configuration` (per key, that kingdom's keys only); admin-only routes keep the domain flush and
  say so in their description.
- **Shared spec pieces (P3-07).** Path parameter `QualOpenAttemptId` (`qual_open_attempt_id`), query parameter
  `Confirm` are in `OpenApi.php`. Tags and their order come from the navigation manifest (`tools/api-spec/nav`, DOC-IA),
  which replaced the path-root tag rules from wave 3B on. `Limits::GEOCODE_PER_ACTOR_DAY` (20) is W-23's per-actor cap.

## Tooling installs

- `composer install --ignore-platform-req=ext-redis` (the lockfile needs PHP 8.4; the runtime is 8.1, so everything
  under `orkservice/Api/` stays 8.1-compatible: no readonly classes, DNF types or trait constants).
- `npm ci --ignore-scripts` (the `postinstall` rewrites vendored FullCalendar files, which the API tooling does not need).
- Test environment: `ENVIRONMENT=TEST`. The DB-free unit suite is `phpunit.api-unit.xml.dist`.

## Request keywords the validator supports

Request schemas (query, path and body) may use only these (`SchemaValidator::SUPPORTED_KEYWORDS`, lint RB-02):
`type`, `enum`, `const`, `format`, `pattern`, `minimum`, `maximum`, `minLength`, `maxLength`, `minItems`, `maxItems`,
`uniqueItems`, `items`, `properties`, `required`, `additionalProperties` (false), `default`. Formats: `date`,
`date-time`, `local-date-time`, `time` (not used for wall-clock `HH:MM`: use a string with the `HH:MM` pattern, see the standard), `email`, `uri` (http, https, mailto), `int32`, `int64`. A `pattern` must stay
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

**File names:** `.gitignore` ignores `*config.php` (case-insensitive on macOS), so never name a schema or class file ending in `Config.php` — git silently refuses it. Use `…Configuration`, `…Settings` or `…Switch`.
