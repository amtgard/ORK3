# ORK API v2 standard

Applies to everything under `orkservice/Api/` and every `system/lib/ork3/class.Api*.php` file.
An endpoint that does not meet this standard does not exist: the router is compiled from the
documentation attributes, and the build refuses incomplete ones.

## 1. Where things go

| What | Where | May contain |
|---|---|---|
| Handler | `orkservice/Api/src/V2/Resources/<Family>Resource.php` | Input mapping, one or more domain calls, output mapping. No SQL, no `$DB`, no business rules, no authorization logic beyond choosing a `Subject` |
| Schema | `orkservice/Api/src/V2/Schemas/<Name>.php` | Attributes only |
| New query or orchestration | `system/lib/ork3/class.ApiData<Family>.php` | SQL with bound parameters; public methods snake_case with an underscore |
| Tests | `tests/Integration/Api/V2/<Family>Test.php` | Extends `ApiTestCase` |

Never add a public method to a class listed in `orkservice/Json/index.php`. Never add a class to that list.
Never read identity or privilege from the request: the actor is `$ctx->actorId()`, the token is `$ctx->token()`.

## 2. Every operation declares

1. `path`, HTTP method attribute, `operationId` (camelCase verbNoun, unique, never renamed after release).
2. `summary` (one line, imperative) and `description` (what it returns or changes, who may call it, side effects, limits).
3. No `tags` (lint OP-17). Place the operation in the navigation manifest instead: add its `operationId` to `tools/api-spec/nav/<tag>.php` at its place in the workflow (find, create, read, update, lifecycle, remove; one path's methods together, in the order GET, PUT, POST, DELETE, PATCH). The build fails on an unplaced operation (NAV-01 to NAV-04).
4. `security`: explicit. `[[], ['orkKey' => []]]` for public (no credential needed; a key, when sent, raises the rate limit, so generated clients should send it if configured), `[['orkKey' => []]]` for key-only, `[['orkKey' => [], 'bearer' => []]]` when an actor is needed, and `[['orkKey' => []], ['orkKey' => [], 'bearer' => []]]` for a `key` policy where a session token adds what the viewer may see (lint OP-04, OP-07). A `public` route whose output widens with an actor (drafts, officer-tier fields) may use `[[], ['orkKey' => []], ['orkKey' => [], 'bearer' => []]]`, and then declares `x-ork-actor-adds: '<what a Bearer adds>'` (required with that form, forbidden otherwise; the build appends it to the description). A `calendar_item.view` route (scope `public`) may use either empty-requirement form; `calendar_item.view` joins `link_token` as a policy that decides for itself.
5. Every path, query and header parameter with `description`, `schema` and, for query parameters, bounds (`minimum`, `maximum`, `maxLength`, `enum`). Path parameters are `$ref`s to the shared parameters in `OpenApi.php` (names fixed in the catalog, section 0). Array query parameters declare `style: form, explode: false` (comma-separated) and `maxItems`.
6. A request body schema for `POST`, `PUT`, `PATCH`, with `additionalProperties: false`, descriptions and at least one example. `PATCH` bodies have no `required` list: an absent property is left unchanged, `null` clears a nullable property, and any other value replaces it (merge semantics on the top level only; nested objects are replaced whole).
7. Responses: the success response with a schema reference and an example; and each error it can return, by reference to the shared problem responses (401, 403, 404, 409, 412, 422, 428, 429 as applicable). JSON success bodies are always an envelope (`<Name>Envelope` or `<Name>ListEnvelope`, synthesized by the build from the data schema, with the shared `ItemLinks`, `ItemMeta`, `ListLinks` and `ListMeta`; never hand-written). A list that returns more than `next_cursor` and `count` in `meta` (for example `truncated`, `anonymous`, `no_preferences`, `unread`) declares each extra key with `x-ork-list-meta`, a map of key to property schema (`type`, `description` of at least 10 characters, `example`); the build merges it into that operation's list envelope (lint RS-01), and in DEV and TEST a list response whose `meta` carries any other key is a 500. Declare it with `x: ['ork-list-meta' => ['truncated' => ['type' => 'boolean', 'description' => 'True when the list was cut at the cap.', 'example' => false]]]`. A policy that decides for itself (`public`, `link_token`, `calendar_item.view`) declares no 401 or 403. Non-JSON responses (CSV, ICS, XLSX, plain-text exports, and `/openapi.json` itself) set `x-ork-stream: true` and declare their media type with `schema: {type: string}` (`format: binary` for XLSX).
8. Extensions:
   - `x-ork-scope`: one scope from `Ork\Api\Auth\Scopes::ALL`, or `public`.
   - `x-ork-policy`: a policy from the registry (`PolicyRegistry::NAMES`) with its arguments (argument names per policy are in plan section 3.6 of `docs/api-v2/plan/02-phase-1-foundation.md`), or `any`/`all` of several. An id taken from a child path segment uses a fact reference with `parent`, never a check in the handler.
   - One path that serves several entity types (`/v2/banners/{owner_type}/{owner_id}`) keeps each type's own rule: write `x-ork-policy`, and `x-ork-scope` when it differs too, as `['by' => 'path.owner_type', 'when' => ['player' => <rule>, 'park' => <rule>]]`, with one rule for each value of the parameter's `enum` (OP-20). The Router picks the rule before any check runs, and a type outside the `enum` is 404. Prefer this to one path per type when the handler, the request and the response are the same.
   - `x-ork-cost`: 1, 5 or 25.
   - `x-ork-person-level`: `true` or `false`, required on every operation whose `x-ork-policy` includes `key` (OP-13). `true` where the response exposes where and when named people play, their awards, rosters or profiles (attendance by park or occurrence, recent attendees, player profiles, award and dues lists); the compiler emits `person_level` and the kernel then charges such a route at least cost 5 while the caller has no actor (overview 6.4).
   - `x-ork-cache`: seconds, only on `GET` routes whose response is identical for every viewer without a token.
   - `x-ork-idempotent`: `required` or `optional`, on retry-prone writes.
   - `x-ork-if-match`: `true` where the resource carries a version.
   - `x-ork-replaces`: the v1 `Class/Method` names this operation supersedes, if any.
   - `x-ork-max-body`: the route's request body cap in bytes (default 65536); upload routes set it explicitly and never above 6 MiB (6291456, RB-03).
   - `x-ork-stream`: `true` on operations whose success body is not a JSON envelope.
   - `x-ork-sunset`: an RFC 3339 date, only together with `deprecated: true`; the kernel then sends `Deprecation`, `Sunset` and a `Link rel="successor-version"` header on that operation.
   - `x-ork-audit: respondent`: required on every `surveys:respond` operation and allowed nowhere else (OP-18). Such a route leaves no trail tied to the player: no audit row below 500 except 403 (and neither names the survey; a 5xx names nobody), an idempotency record with no key, player, survey or body (a refusal keeps its bare problem type), and usage rows with no key and no client.
   - `x-ork-redact`: a list of top-level request body property names whose values are one-time secrets no name rule recognises (the IdP claim's `code`, `send_nonce`); the idempotency request hash digests them as it does credential-named fields (OP-19).

## 3. Every response schema property declares

`description`, `type` (and `format` where relevant), `example`, nullability, and `x-ork-visibility`:
`public`, `authenticated`, `self`, `officer`, `admin`, or a named rule. A property is `public` only if the
website shows the same value to a logged-out visitor. When unsure, choose the stricter tier and say so in the PR.

`required` and nullability are separate decisions, and generated clients depend on both:
- A `public` property is listed in `required` (always present; `null` only if declared nullable as `type: [T, 'null']`).
- A property above `public` is never in `required`: it is omitted, not nulled, when the viewer's tier hides it.
- Enums are lower-case snake_case strings. Clients must tolerate unknown enum values and unknown properties (say so in
  the tag description; the build appends that sentence to every tag); adding either is an additive change.
- No `oneOf`, `anyOf`, `allOf` or `not` in v2.0 schemas, except the nullable reference `oneOf: [{$ref: X}, {type: 'null'}]` (SC-06). A mixed list (calendar entries, search hits) is one flat schema
  with a `kind` enum and kind-specific properties declared nullable.
- Times: instants (created, modified, expiry, last used) are `format: date-time`, emitted in UTC with `Z`, converted
  from the server time zone by the Presenter. That is the zone PHP's `date()` writes in; a column the database clock
  writes (`NOW()`, `CURRENT_TIMESTAMP`) is already UTC, so map it with `Values::utc`. Wall-clock times people entered for a place (event and occurrence start
  and end, schedule items, park days) are not instants: emit them as `format: local-date-time`
  (`YYYY-MM-DDTHH:MM:SS`, no offset) or, for a time of day, `type: string` with `pattern: '^([01][0-9]|2[0-3]):[0-5][0-9]$'` (`HH:MM`; not `format: time`, which Redocly validates as RFC 3339 with seconds and an offset), exactly as stored, and never convert them.
- Resources that take `If-Match` carry their current version in the body as `etag`, so list responses are usable.
- Schema names are PascalCase, unique, and prefixed with the family noun unless the schema is one of the shared ones
  in `src/V2/Schemas/Shared/` (`PlayerSummary`, `ParkSummary`, `Officer`, …): `CourtReport`, not `Report`.

Request schemas may use only the keywords the kernel validator supports (see `orkservice/Api/README.md`).

## 4. Behaviour rules

- `GET` never writes. A read that needs a side effect is two routes.
- Lists that can grow without bound are cursor-paginated through a keyset query.
- Objects the caller may not know exist answer 404.
- Domain results are unwrapped with the explicit `DomainResult::nested`, `::flat` or `::raw`.
- A write handler calls `orThrow()` only on a standard-vocabulary result. Non-standard families (`Survey*`, `BonusCredit`,
  `QualTest`, `Court`, the event family) and methods that return `null`, `[]`, `void` or `true` go through the task's
  `ApiData*` wrapper, which returns the standard flat status (Phase 3 P3-06).
- Write helpers (`exactlyOne`, `requireConfirm`, `ifMatch`, `parseRv`, `parseQuotedTime`, `fieldTiers`) come from
  `Support/WriteSupport`; never a private copy (Phase 3 P3-08).
- Any method but GET and HEAD is a write: authority resting only on the global-admin grant needs `admin:write`
  (U-P3-2). A POST that changes nothing is a read only when listed, with its reason, in
  `PolicySupport::READ_ONLY_OPERATIONS`; adding one is a deliberate, reviewed decision (see `orkservice/Api/README.md`).
  Only the actor's global grant is masked; an admin who also holds a real grant passes the policy but, on such a write,
  loses every domain-level admin extra (admin tier, admin-only fields such as another player's design keys).
- Errors are thrown as `Problem` with a code from `ErrorCodes`. Never echo, never `die`, never return an error inside a 200.
- Lock contention has one answer: when an `ApiNamedLock` (or any other lock or slot) is not granted in time, the
  wrapper returns a `Busy` flag and the handler answers **503 `busy` with `Retry-After`** (the wrapper's
  `BUSY_RETRY_AFTER`), declaring `Problem503`. Never 409 for a lock wait: 409 means the request conflicts with the
  data and retrying unchanged will fail again, while `busy` means retry the same request shortly (wave 3D review
  minor 4, ruled 2026-12-06). A 503 is never stored under an Idempotency-Key (a 409 is, and would replay), so the same
  request retried with the same key runs again.
- Detail text you write for a 409 or 422 must not contain "from <word>" (or "select", "insert", "update", "where"
  followed by a space): `DomainResult::sanitise` drops it as possible SQL and the client gets the generic text.
- No server-side fetch of a caller-supplied URL. No credentials in URLs.
- Input normalisers and existence checks come from `Support/Values` (`id`, `text`, `date`, `dateTime`) and
  `Support/Exists` (`kingdom`, `park`, `player`, `unit`, `publishedEvent`). Never add a new private copy of `id()`,
  `text()`, `date()` or `requirePark()`; see `orkservice/Api/README.md`.
- Build a one-field 422 with `Problem::field('body.name', 'code', 'message')` and the lock-wait 503 with
  `Problem::busy($detail, $seconds)`. In `class.Api*.php`, read a result set with `ApiDb::rows_of($rs, 'Class::method')` or check it
  with `ApiDb::assert_ok`: `DataSet()` never returns false, so an unchecked failure reads as "no rows".
- Changing a released operation: additive only (new optional parameter, new property). Anything else is a new
  operation; the old one gets `deprecated: true` and stays at least six months.

## 5. Before you commit

    php tools/api-spec/build.php            # regenerates the spec and the compiled tables
    php tools/api-spec/build.php --check    # must exit 0
    npx --no-install redocly lint orkservice/Api/spec/openapi.v2.json
    sh tools/api-spec/gates.sh              # includes the SQL gate; its only escape is `// sql-gate: ok - <reason>` (10+ characters), reviewed in the PR
    ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Unit/Api tests/Integration/Api/V2/<Family>Test.php

The pre-commit hook runs the build and stages the generated files when API sources are staged. CI runs the
check on every pull request. Do not edit anything under `orkservice/Api/generated/` or `orkservice/Api/spec/` by hand.
The in-app explorer reads the committed spec, so there is no separate documentation step.

## 6. Review checklist

- [ ] Catalog row exists (`docs/api-v2/plan/01-resource-catalog.md`) and matches scope and policy.
- [ ] No identity or privilege field in any request schema.
- [ ] Every property has a visibility tier; person-level data checked against the page.
- [ ] Tests: happy path per tier, missing key, missing scope, missing actor, cross-tenant, unknown id, invalid input.
- [ ] New SQL uses bound parameters and has an `EXPLAIN` in the PR.
- [ ] Free text passed into a legacy (non-`Api*`) method: the PR quotes the line that binds it.
- [ ] Child ids under a parent path are checked through a fact reference in the policy, not in the handler.
- [ ] Generated files regenerated, not hand-edited (on a task branch they are not committed at all: see section 7).

## 7. Adding an endpoint: copy the Players resource

The reference implementation is the Players family (`orkservice/Api/src/V2/Resources/PlayersResource.php`, its schemas in
`orkservice/Api/src/V2/Schemas/Player*.php`, `system/lib/ork3/class.ApiDataPlayers.php`, and
`tests/Integration/Api/V2/PlayersTest.php`). Copy its shape:

- [ ] Catalog row found; scope, policy and notes match it. No row: stop and ask; once told to proceed, add the row to the catalog in the same PR, beside its neighbours.
- [ ] A public route with a path id throws its own 404 in the handler (`PlayersResource::noteOf`); public org-data defaults (policy and scope `public`, cost 1, cache 300, `x-ork-person-level` false) are in `orkservice/Api/README.md` step 4.
- [ ] Schema per response: every property has `description`, `type`, `example` and `x-ork-visibility`; `public` properties are `required`, higher tiers are not; nullable as `type: [T, 'null']`.
- [ ] `x-ork-policy` with the argument names of plan section 3.6; a child id under a parent path uses a fact reference with `parent`.
- [ ] `x-ork-scope`, `x-ork-cost`, `x-ork-person-level` (on every `key`-policy route), `x-ork-replaces` where a v1 method exists, `x-ork-cache` only on public or `key` GETs.
- [ ] Domain results unwrapped explicitly: `DomainResult::nested`, `::flat` (flat `Status`, e.g. `AddAward`, `Player::AddNote`) or `::raw`; `->orThrow()`.
- [ ] New SQL only in `system/lib/ork3/class.ApiData<Family>.php` with bound parameters or `(int)` casts; snake_case method names with an underscore. A new family class is top-level (no namespace), extends `Ork3`, checks the SQLSTATE and reads rows with `->Next()` (README step 7).
- [ ] Test extends `ApiTestCase` (call `parent::tearDown()` if you override it); one test per viewer tier plus `assertBoundary` for the generic cases (`assertBoundary($op, $path, $body = null, $query = null)`; pass a valid `$query` when the route has a required query parameter). Seed with `ApiFactsFixture`; an out-of-range path id (0) is a 404 from the router, not 422; the per-policy matrix is README step 8. A test class that extends PHPUnit's `TestCase` directly and opens its own connections must `use ApiReleasesConnections;`.
- [ ] `php tools/api-spec/build.php`, `--check`, Redocly lint, `sh tools/api-spec/gates.sh`, the tests. Commit with `ORK_API_SPEC_STAGE=0` on a task branch so generated files stay out of it; the orchestrator regenerates once per wave.

## 8. Project rules that apply to API work

- SQL only in `system/lib/ork3/class.Api*.php`; never under `orkservice/Api/`. `mysql_real_escape_string()` is a no-op shim: bind parameters or `(int)`.
- Never edit, stage or commit `system/lib/ork3/class.Authorization.php`. Stage explicit paths; never `git add -A`; never `git stash`.
- Tooling installs: `composer install --ignore-platform-req=ext-redis` (the lockfile needs PHP 8.4; the runtime is 8.1) and `npm ci --ignore-scripts` (the `postinstall` rewrites vendored FullCalendar files).
- Tests never log in as or reuse the sessions of a real account; use `ApiSessionFixture` and `ApiKeyFixture`.
- UI (key pages, explorer): `orkui/template/revised-frontend/` only, plain-PHP `.tpl`, dark mode via `html[data-theme="dark"]` with the `--ork-*` tokens, no native `confirm`/`alert`/`prompt`, `data-tip` tooltips, DataTables for tables.

**File names:** `.gitignore` ignores `*config.php` (case-insensitive on macOS), so never name a schema or class file ending in `Config.php` — git silently refuses it. Use `…Configuration`, `…Settings` or `…Switch`.
