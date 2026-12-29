# Phase 2 — Read fan-out

> Paths here are those of this phase. Several per-owner routes were merged on 2026-12-27; `01-resource-catalog.md` ("One path for each owner type") holds the current ones.

Every read endpoint in the catalog, built by applying one template per resource family. Starts after gate F-30.

- Integration branch: `api-v2/phase-2` off the merged Phase 1.
- 23 tasks (R-00 to R-22), 3 waves, Sonnet unless marked. One worktree per task. 54 sub-dispatches (section 2.1).
- After each wave: orchestrator merges, runs `php tools/api-spec/build.php`, commits the generated files once, runs the full API test directories, then an Opus review (section 4).
- The pre-flight scan of 2026-12-01 amended this file; the list of rulings and where each landed is at the end ("Pre-flight amendments"). Rulings are cited as P2-NN; the scan is `.superpowers/sdd/03-phase-2-read-fanout/preflight.md`.

## 1. Fan-out task template

This template is the brief for every R- and W- task. The task entry supplies only what differs: catalog rows, files, new queries, special rules.

### 1.1 Inputs the implementer reads first

1. `orkservice/Api/README.md` (how to add an endpoint).
2. The reference resource: `orkservice/Api/src/V2/Resources/PlayersResource.php`, its schemas, `class.ApiDataPlayers.php`, `tests/Integration/Api/V2/PlayersTest.php`.
3. The catalog rows named in the task (`01-resource-catalog.md`), and catalog section 0 for the operation id rule, the canonical path and query parameter names, and the action-response rule.
4. The source domain methods named in those rows: read the method body and note its real parameter keys, return shape (nested status, flat status or raw) and any side effect.
5. `02-phase-1-foundation.md` sections 1 and 3.

### 1.2 Files a family task owns

| File | Rule |
|---|---|
| `orkservice/Api/src/V2/Resources/<Family>Resource.php` | Handlers only. Split into `<Family><Part>Resource.php` when a file would pass 400 lines |
| `orkservice/Api/src/V2/Schemas/<Name>.php` | One class per schema, attributes only |
| `system/lib/ork3/class.ApiData<Family>.php` | Only when the row says "new query". snake_case public methods, bound parameters, no auth logic |
| `tests/Integration/Api/V2/<Family>Test.php` | Extends `ApiTestCase` |
| `tests/Support/<Family>ReadFixture.php` | Only when the task needs more than inserts. Seed through `ApiFactsFixture::insert($table, $values)` (generic, fills NOT NULL columns), `player()`, `ApiKeyFixture` and `ApiSessionFixture`; never edit an existing fixture; seed officer authority by inserting `ork_authorization` rows and clear the Authorization memo or cache in `tearDown` (as `ApiFactsFixture::cleanup` does); never use real accounts (P2-43) |

Schema names are prefixed with the family noun (`KingdomAward`, `CourtNote`) so that parallel tasks cannot create the same class name; the only unprefixed schemas are the shared ones R-00 creates under `src/V2/Schemas/Shared/`, which every family reuses and none edits.

A family task never edits: the kernel, policies, `ApiFacts`, `src/V2/OpenApi.php` (tags, shared path parameters, `Limit`, `Cursor` and problem responses are pre-declared by F-16), `src/V2/Schemas/Shared/`, another family's files, any legacy domain class, any generated file. If it needs one of those changed, it stops and reports (1.6). The kernel support Phase 2 needs (semaphore and result-cache accessors, `Context::authorize`, cap constants, the linter and harness fixes) is built once by R-00.2 (P2-01).

A task may reference only R-00's shared schemas or its own; it never references a schema another task in the same wave creates (P2-19).

**Query parameters are declared inline** on each operation, with bounds; only `Limit` and `Cursor` are shared components (P2-06). Use exactly these names: `from`, `to` (`format: date`); `lat` (−90..90), `lng` (−180..180), `distance_km`; `ids` (`style: form`, `explode: false`, `maxItems` per row); `q` (`maxLength` 100, `minLength` 2 where the row says so); `kingdom_id`, `park_id`, `event_id` (integers 1..4294967295); `scope_type` and `scope_id` for any `org(scope from query)` row; `include_inactive`, `include_revoked`, `include_dismissed` (booleans). A route with a smaller `limit` cap (`/players` ≤ 50) declares its own `limit` instead of `Limit`.

### 1.2a As built by R-00.2 (read before 1.3; overrides older wording in this file)

- **Cache:** handlers use only `$ctx->cached(array $params, int $ttl, callable $compute): array`. The op id comes from the route, the key carries a build-version hash, and the TTL is clamped to 1..86400. `$compute` must not use `$ctx->token()` or `$ctx->actorId()`; cached data is plain arrays and scalars. Wherever this plan says `ResultCache`, `get`/`set` or `resultCache()`, read `cached()`.
- **Order:** call `$ctx->authorize(...)` **before** `cached()`, so a viewer-gated form is never served from cache to a refused caller.
- **`$ctx->authorize(array $policy, bool $hidden = false)`:** an id that comes from the request is passed as a fact reference (`['fact'=>'park','id'=>'query.park_id','field'=>'kingdom_id']`), never a pre-resolved literal; otherwise pass `hidden: true` so every refusal answers 404 (this also turns a 401 into 404, so use it only where hiding existence matters).
- **Semaphore:** use only `$ctx->semaphore()->guard(...)`.
- **Optional actor on a public route:** the three-element security form `[[], ['orkKey'=>[]], ['orkKey'=>[],'bearer'=>[]]]` needs `x-ork-actor-adds: "<what a signed-in caller additionally sees>"` (required with that form, forbidden otherwise; OP-04). `calendar_item.view` routes with an empty requirement must be scope `public` (OP-07).

- **Keyset cursors (R-05 review, C1; wording J-3):** a cursor is built only from the last row actually **returned** to the caller, never from a raw query row the handler later drops, and its payload holds that row's id plus, at most, sort values the caller is allowed to see on that returned row (a hidden row's values never enter a cursor); when in doubt hold only the id and let the server re-read the sort key (`(sort_col, id) > (SELECT sort_col, id … WHERE id = :aid)`). Cursors are signed, not encrypted: anything in them is readable by the caller. A route that filters rows after the query over-fetches so pages fill with visible rows. Test with a hidden row that sorts mid-list at `limit=1`.
- **Draft visibility and G-17 (R-05 review):** seeing drafts is an officer-tier power; an ORK admin whose key lacks `admin:read` is capped at officer and still sees drafts, consistent with `EventCapPolicy`. Event list helpers are published-only (`EventVisibility` in `src/V2/Support/`); an `event.cap` refusal on a draft the caller may not see answers 404, like an unknown id.

- **Published-only predicate (wave 2A review, J-3):** every list or count that must exclude drafts uses `\ApiDataEvents::PUBLISHED` in SQL or `EventVisibility::publishedOnly()` in PHP; never a literal `status = 'published'`. Single-event checks go through `Ork\Api\Policy\EventDraftRule` (via `EventVisibility`).
- **Org officer lists (wave 2A review, J-2):** `/kingdoms/{id}/officers`, `/parks/{id}/officers` and R-11's officer directory present each officer with `Subject::<org>` (the kingdom or park the list is for), because the domain blanks names unless the caller has edit authority over that org; roles go through one allow-list of the five shared `Officer.role` values (unknown roles dropped); a domain status 4 counts as empty only when the payload is empty; the same cache stance on both (`x-ork-cache: 300`).
- **Tags (J-4):** an operation's tag is the root segment of its path (`/kingdoms/{id}/calendar` → `Kingdoms`, `/parks/{id}/weather` → `Parks`, `/events/{id}/…` → `Events`).
- **`x-ork-person-level` (J-4; corrected at the Phase 2 gate):** the annotation is **omitted** on every operation whose policy tree does not include `key`; it has effect only there (`Kernel/PersonLevel.php`), and `false` is not a neutral value elsewhere. On a `key` route it is required (OP-13): `true` when the response names a person, `false` otherwise. Lint rule OP-16 (`04-standards.md`) enforces the omission, together with a one-time sweep that removes the annotation from the 52 Phase 2 operations that carry it without a `key` policy (wave 2C review C-8, K-4 and SW-1). Until OP-16 lands, reviewers check it by hand; Phase 3 authors must not copy the annotation onto non-`key` routes.

- **Personal-field tiers (wave 2B review, J-5):** one rule per field, chosen by the item's Subject.
  - **Player Subject** (the default for any item that is a person): names `player.given_name`/`player.surname`; email `player.email`; waiver and dues fields `player.self_or_officer`; `suspended_until` `public` (website parity: profile and roster show it to everyone); `suspended_at` and suspension reason `player.self_or_officer`; usernames never.
  - **Org Subject, only on routes whose policy already restricts the caller to officers of that org** (`org(edit)` and equivalents: officer lists J-2, the dues-paid, authorizations, status-reconciliation and park-attendance officer reports): the same fields are tiered `officer` and judged against the org the route is for (`Subject::<org>`), so a park officer sees every row of their park's report even for players homed elsewhere. `admin` only where ruled (officer directory, P2-09).
  - Restricted players are never hidden; their names follow the rules above (the domain may blank them further, e.g. authorizations).
- **Tags (J-6):** path root (J-4), with one exception: the explorer routes (`/reports/population/*`, `/reports/awards/*` explorer queries and registries) are tagged `Explorers`. The unused `Player awards` and `Player records` tags are removed.
- **Canonical child-id names (J-10, Phase 2 gate):** a schema's bare id property for a resource that has a path parameter uses that parameter's canonical name from catalog section 0, so a client sends back the name it read: `survey_page_id`, `survey_question_id`, `survey_image_id`, `bonus_credit_category_id`, `unit_member_id`, `player_award_id`, `attendance_link_id` (never `page_id`, `question_id`, `image_id`, `category_id`, `member_id`, `awards_id`, `link_id`). Qualified ids keep their prefix and refer to that family's ids (`show_if_question_id`, `show_if_option_id`, `welcome_image_id`, `thanks_image_id`, `crosstab_question_id`, `recipient_id`, `supporter_id`). An id with no path parameter of its own (`option_id`) keeps its plain name. Phase 3 input schemas use the same names.
- **`/me` operation ids (J-9, Phase 2 gate):** every `/me/...` operation writes `My` where the mechanical rule would give `Me` (`listMySurveysAvailable`, `listMyNotifications`, `setMyEmail`); catalog section 0.
- **Shared helpers (J-7):** reports run through `ReportSupport::run` (with `legacyRows`/`uncached` so an ambiguous legacy empty result is never cached); every capped, non-keyset list declares `meta.truncated` via `ork-list-meta` and sets it; input normalisers and existence checks come from `src/V2/Support/Values` and `src/V2/Support/Exists` — never a new private copy of `id()/text()/date()`.

### 1.3 Steps

1. For each catalog row write the handler method with the full attribute set required by `04-standards.md` section 2 (summary, description, tag, operation id, parameters, request body, responses with examples, `x-ork-scope`, `x-ork-policy`, `x-ork-cost`, `x-ork-cache` when the row says cache, `x-ork-replaces` from the `←` list). `x-ork-person-level` (P2-44): `true` on `/players` search and every `/players/{id}/*` `key` route, rosters, `active-players`, the officer directory, park and occurrence attendance, recent attendees, and `/recommendations`; `false` on `voting-eligibility` (badge only) and the reference and org routes.
2. Write the response schema classes. Every property has a description, a type, an example and `x-ork-visibility`. Start from the tiers in the catalog row; anything not listed there is `public` only if the matching website page shows it to a logged-out visitor, otherwise the stricter tier. Dates and nullability (P2-31): every legacy date column is declared nullable unless the PR shows no row has a zero date (attendance, awards, member-since, last sign-in and dues are known to have them), because the Presenter nulls a zero `date`/`date-time` only on a nullable property and throws in DEV/TEST otherwise. The Presenter passes `local-date-time` and `time` through unchanged, so the handler maps `'Y-m-d H:i:s'` to `'Y-m-d\TH:i:s'`, `'HH:MM:SS'` to `'HH:MM'`, and a zero value to null. Ids legacy code stores as 0 map to null. Arrays are never nullable (empty list), and a nullable child object is only `ref: X, nullable: true`.
3. Handler body, in this order: read validated input from `$request->params` and `$request->input`; call the domain (`$ctx->domain(X::class)->Method([... 'Token' => $ctx->token()])`), never passing a request value as a viewer or caller id, and passing free text into a legacy (non-`Api*`) method only when the PR quotes the line that binds it (taint rule, overview 6.1; integers, enums and schema-validated dates are always fine); wrap with the correct `DomainResult` shape and `->orThrow()`; map the domain's PascalCase keys to the schema's snake_case in a private `map*()` method; return `Result::ok/collection` with the right `Subject`. Lists of people (rosters, members, officer directory, search hits, RSVP lists, explorer rows) return `Result::collection(..., subjectOf: fn($r) => Subject::player($r['player_id']))`, so tiers and the `player.*` named rules are evaluated per person; a person nested inside a non-player item uses plain tiers (`persona` public, names `officer`), because named rules see facts only on a player Subject (P2-16). Domain caches (P2-34): a handler may call a ghettocached domain method only when the cached value does not depend on the viewer, or the viewer filter runs after the cache read (say which in the PR); results that differ by tier are filtered by the Presenter, never by a cache; `ResultCache` (R-00.2) is for report and admin results that do not depend on the viewer: the domain call takes no viewer input and the Presenter applies tiers to the cached payload (this covers the signed-in reports of U-P2-1, whose server cache the user kept).
4. Unbounded collections: add a keyset method to the family's `ApiData` class: `x_page(<filters>, int $limit, ?array $after): array` returning `['items' => [...], 'next' => ?array]`, ordered by a unique, indexed key, fetching `limit + 1` rows. Run `EXPLAIN` and paste it in the PR description. A non-`pg` row over an uncapped domain list may instead use the notes precedent (`PlayersResource::MAX_NOTES`) when the PR shows the production maximum is far below the cap, the description states the cap, and `meta.count` is set; otherwise it gets a keyset query (P2-33).
5. Draft, hidden and restricted objects: apply the catalog's rule and return 404 through the policy or `Problem` (`not_found`), never a filtered 200 that reveals existence. A restricted player is never hidden: `given_name`, `surname` and `email` follow their named rules, and name search never matches a restricted player's real name unless the caller is an officer or admin (P2-03). Child ids on `public` and `key` routes (which cannot carry a fact reference) are verified by the handler through `$ctx->domain(\ApiFacts::class)->occurrence_scope(...)` or the family's `ApiData` lookup, throwing 404 on a mismatch; actor-policy routes use fact references with `parent` (P2-04).
6. Tests (1.4).
7. Run the verification commands (1.5) and fill in the PR description (1.7).

### 1.4 Required tests per route

| Case | Assertion |
|---|---|
| Happy path per tier that changes the output | Status, envelope, schema validity (the harness validates against the compiled schema), tiered fields present or absent |
| Generic boundary cases: no key (unless scope `public`), key without the scope, missing actor where the policy needs one, credentials in the query, unknown body key | One `assertBoundary(<operationId>, …)` call per route (F-28 harness; R-00.2 skips its no-key case on every scope-`public` route, P2-11); run `php tools/api-spec/build.php` first, because it reads the built spec; do not hand-write these |
| Cross-tenant actor | 403, or 404 where the catalog says hidden |
| Unknown id | 404 |
| Invalid parameter (type, range, unknown query key is ignored, unknown body key is 422) | 422 with `errors[].field` |
| Collections | second page via cursor; `limit` above 200 rejected; tampered cursor 400 |
| Cacheable routes | `Cache-Control: public` (policy `public`) or `private, max-age` (policy `key`) without an actor, `private, no-store` with one; `If-None-Match` → 304 in every case. A public route that widens with an actor (draft or O-tier fields) keeps `x-ork-cache` and adds "with a Bearer: `private, no-store`, and the draft or O-tier fields present" (P2-45) |
| Read purity | rows owned by the test's own fixtures in the tables the legacy method was known to touch are unchanged after the call (only where the catalog notes a side effect). Count with a `WHERE` on fixture ids, never whole-table counts: parallel worktrees share the sandbox database (P2-43) |
| Leak canary | the raw response does not contain the fixture player's username, email, real name or note text unless the tier allows it; covers both a per-person list and a person nested inside a non-player item (P2-16) |
| Child ids | a child id that exists but belongs to another parent: 404 for a caller the parent allows; 403 (the parent leaf's status) for a refused caller (P2-04) |
| Restricted player | restricted fixture: 200, with names and email absent for a signed-in stranger (P2-03) |
| Draft event | where the task touches events: a draft fixture (one draft event with one occurrence, schedule item and staff row, seeded by the task) is absent or 404 for a stranger and visible to its creator (P2-28) |

### 1.5 Verification commands (worktree)

```sh
export ORK_API_TOOLS_ROOT=/Users/averykrouse/GitHub/ORK-tobias/ORK3-tobias/.worktrees/api-v2-phase-1
php tools/api-spec/build.php                 # always before the family test: assertBoundary reads the built spec
ENVIRONMENT=TEST php "$ORK_API_TOOLS_ROOT"/vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=<scratch> tests/Integration/Api/V2/<Family>Test.php
ENVIRONMENT=TEST php "$ORK_API_TOOLS_ROOT"/vendor/bin/phpunit -c phpunit.api-unit.xml.dist --no-coverage --cache-directory=<scratch>
php tools/api-spec/build.php --check        # after the plain build, expect clean; also runs redocly
"$ORK_API_TOOLS_ROOT"/node_modules/.bin/redocly lint orkservice/Api/spec/openapi.v2.json
sh tools/api-spec/gates.sh                   # no SQL in orkservice/Api, no escape shim, 8.1 syntax
curl -s 'http://localhost:19080/.worktrees/<wt>/orkservice/Api/index.php?_path=/v2/<one public route>' | head -c 600
```

`../../vendor` and `../../node_modules` resolve to the main checkout, which has neither swagger-php nor redocly; the tools live in the Phase 1 worktree, hence `ORK_API_TOOLS_ROOT` (P2-02). Commit with `ORK_API_SPEC_STAGE=0`. Never run `phpunit.ork-db.xml.dist` or `bin/run-ork-db-checks.sh`: they wipe the shared `ork_test`.

### 1.6 Stop conditions (report to the orchestrator instead of improvising)

- A needed policy, fact resolver, scope or error code does not exist.
- The domain method's behaviour contradicts the catalog row (different auth, different shape, a write on a read path).
- A row cannot be implemented without editing a legacy domain class.
- The page-parity check suggests a field is more or less visible on the site than the catalog says.

### 1.7 PR description

Routes implemented (operation ids); new queries with `EXPLAIN`; visibility decisions with the page they were checked against; deviations from the catalog (must be none, or approved); test command output tail.

### 1.8 Definition of done

All catalog rows of the task respond; tests in 1.4 exist and pass; the gates in 1.5 are clean, run with `ORK_API_TOOLS_ROOT` set and after a plain build; no file outside 1.2 is modified; generated files are not committed (`ORK_API_SPEC_STAGE=0`).

### 1.9 Dispatch size

The sizes in the task entries are for the whole task and assume the `assertBoundary` helper. A route costs roughly 60 to 80 changed lines (attribute block, handler, mapping, tests) and a response schema 40 to 80, so most family tasks are larger than one implementer dispatch should be. The orchestrator therefore dispatches a task as sequential sub-tasks `<ID>.1`, `<ID>.2`, … of at most five catalog rows (or about 400 changed lines) each, in the task's one worktree and branch, each sub-task ending in its own commit and its own diff review. Sub-tasks share the task's file ownership, so they never run in parallel with each other; tasks still run in parallel with other tasks. Task ids, counts and the dependency graph are unchanged. Expected splits are noted in the task entries as `(n dispatches)` and listed in full in section 2.1; the orchestrator adjusts by row count.

---

## 2. Dependency graph

```
2A  R-00.1  ->  R-00.2  ->  R-01 … R-08    (R-00.1 and R-00.2 serial first; then independent)
2B  R-09 … R-16    (independent of each other)
2C  R-17 … R-22    (independent)
```

R-00.2 (kernel support, linter and harness) gets an Opus diff review before it merges, because it changes the linter and `Context` (P2-47). R-12, R-13, R-14 and R-20 depend on its semaphore and `ResultCache`; R-15, R-18 and R-19 on `Context::authorize`. All of them are in later waves.

The shared schemas (`PlayerSummary`, `ParkSummary`, `KingdomSummary`, `UnitSummary`, `EventSummary`, `OccurrenceSummary`, `Officer`, `AuthorizationGrant`) are created by R-00 before any other Phase 2 task starts, because tasks in the same wave return each other's summaries (a kingdom's parks are `ParkSummary`, park and kingdom officers share `Officer`). They are read-only for every later task. 2B and 2C wait for the previous wave only so its review findings are fixed before more code copies its patterns.

### 2.1 Sub-dispatch plan

"Rows" counts operations after the pre-flight rulings, with the five heraldry entities counted separately. Each dispatch is at most five rows or about 400 changed lines (1.9). Sub-dispatches of one task run sequentially in its one worktree; tasks run in parallel within a wave.

| Task | Model | Rows | Dispatches | Split |
|---|---|---|---|---|
| R-00 | Sonnet (+Opus review of .2) | 0 routes | 2 | .1 eight shared schemas + `SharedSchemasTest` (P2-15, P2-46) · .2 kernel support, linter and harness (P2-01, P2-05, P2-11) |
| R-01 | Sonnet | 9 | 2 | .1 attendance-classes, class-levels, pronouns (new query), pride-flags, schedule-categories · .2 voting-rules, `/kingdoms/{id}/voting-rules` (P2-19), survey-question-types (from `SurveyTypes` constants), `/awards` (new query) |
| R-02 | Sonnet | 9 | 2 | .1 `/kingdoms` (bound `kingdom_list`), `/kingdoms/{id}`, configuration (full), principalities, parks · .2 park-titles, officers, awards (new query), award-options |
| R-03 | Sonnet | 6 | 2 | .1 `/parks?q` (bound), `/parks/{id}`, days, officers · .2 `/parks/nearby` (new query + cache), `/map/parks` |
| R-04 | Sonnet | 4 | 1 | `/units` (keyset), activity, `/units/{id}`, members (new query) |
| R-05 | **Opus** | 17 | 4 | .1 EventVisibility + `/events`, `/events/{id}`, kingdom events, park events, event-templates · .2 `/events/{id}/occurrences`, `/occurrences/{occ}`, `/events/{id}/occurrences/{occ}`, rsvp-counts, `/events/nearby` · .3 schedule, schedule copy-sources, staff, embed, `/events/copy-sources` · .4 rsvps named list, dietary-summary (P2-18) |
| R-06 | Sonnet | 5 | 2 | .1 `/calendar` (range query), `/calendar-items/{id}`, kingdom calendar, park calendar · .2 `events.ics` (stream, ETag) |
| R-07 | Sonnet | 13 | 3 | .1 weather summary, play, upcoming-events, freshness, severities · .2 park weather (cached reader), park archive, coordinate archive (caps, P2-23) · .3 era today, date, holidays; live stats, recent |
| R-08 | Sonnet (+Opus diff review) | 3 | 2 | .1 `GET /players` (bound, tier-aware matching) · .2 `/search`, `/search/locations` (bound) |
| R-09 | Sonnet | 13 | 3 | .1 awards (keyset), awards/revoked, awards/reconciliation, classes, milestones · .2 ladder-progress, officer-roles, beltline, voting-eligibility, authorizations · .3 dues (new query), dues/standing, dietary-preferences |
| R-10 | Sonnet | 12 | 3 | .1 park attendance, dates, adjacent-dates, recent-attendees, field-count · .2 averages, day-type, occurrence attendance, `/me/attendance/last-class` · .3 `/attendance-links`, by-token, `sign-ins/me` |
| R-11 | **Opus** | 8 | 2 | .1 kingdom players, park players (roster keyset), officer-directory · .2 rosters/authorizations, rosters/dues-paid, voting-eligible, player-status-reconciliation (new query), ladder-grid |
| R-12 | Sonnet | 12 | 3 | .1 active-kingdoms, top-parks, park-averages, park-monthly-averages, extended-park-averages · .2 distinct-player-stats, monthly-chart, attendance-summary, event-attendance · .3 park-attendance, new-player-attendance, active-players |
| R-13 | Sonnet | 13 | 3 | .1 class-masters, crown-qualified, guilds, heraldry (enum Type), reeve-qualified · .2 corpora-qualified, closest-parks, unit-summary, player-awards (keyset), custom-awards · .3 beltline, tournaments, park-distance-matrix (cost 25, cap) |
| R-14 | Sonnet | 5 | 1 | weeks, week, week kingdoms, week kingdom, trends?series= |
| R-15 | **Opus** | 7 | 2 | .1 `/recommendations` (P2-13), count, deleted, peers · .2 `/{rec_id}`, `/{rec_id}/seconds`, export.csv (stream, formula-escape) |
| R-16 | Sonnet | 9 | 2 | .1 `/courts`, unrecorded, stalled, `/courts/{id}`, state (ETag) · .2 lines (`etag` in body), notes, court-reports, court-reports/{id} (authenticated, P2-08) |
| R-17 | **Opus** (P2-48) | 14 | 3 | .1 `/surveys`, `/surveys/{id}`, survey-scopes, event-options, activity (new reader) · .2 by-slug preview, definition (pure compose), eligibility, `/me/surveys/available`, credit · .3 results, results/kingdoms, responses (rows), export.csv |
| R-18 | Sonnet | 13 | 3 | .1 config, managers, questions (with key), `/qual-questions/{qid}`, library · .2 sets, set export.txt, preview, question reports · .3 `/qual-attempts/{id}` (strip rule), player qual-results, player qual-attempts, manager results |
| R-19 | Sonnet (+Opus diff review) | 7 | 2 | .1 `ApiDataBonusCredits` wrappers + categories, category credits, allowance · .2 adoptions, outside-setting, granters, player bonus-credits |
| R-20 | **Opus** | 7 | 2 | .1 population registry, population query, population exports (XLSX stream) · .2 awards registry, awards query, State of Amtgard bootstrap and `{section}` |
| R-21 | Sonnet | 13 | 3 | .1 api-usage, api-usage/keys/{key_prefix}, api-usage/v1, app-versions, api-audit · .2 audit-log, audit-log/methods, dashboard-stats, release-utilization · .3 the four admin reports |
| R-22 | Sonnet | 8 | 2 | .1 `/me/notifications` (keyset, `meta.unread`), `/me/rsvps`, `/me/dues-notice` · .2 five heraldry routes, one shared handler (404 for an unknown entity) |
| **Total** | 5 Opus, 18 Sonnet | **207** | **54** | |

Per wave: R-00.1 and R-00.2 serially first; 2A (R-01 to R-08) 20 dispatches; 2B (R-09 to R-16) 19; 2C (R-17 to R-22) 15.

## 3. Tasks

Sizes are changed lines including tests. Catalog references are to `01-resource-catalog.md`.

### Wave 2A

**R-00 Shared schemas and kernel support** · Sonnet · ~600 · serial, before R-01 to R-08 (2 dispatches: R-00.1, then R-00.2)

**R-00.1 Shared schemas** · Sonnet · ~300
- Files: `src/V2/Schemas/Shared/{PlayerSummary,ParkSummary,KingdomSummary,UnitSummary,EventSummary,OccurrenceSummary,Officer,AuthorizationGrant}.php` (namespace `Ork\Api\V2\Schemas\Shared`; the scanner recurses and the autoloader maps the path), `tests/Unit/Api/Spec/SharedSchemasTest.php`.
- Must: attributes only; every property with description, type, example and visibility. Every shared schema names its id `<noun>_id`; an absent parent id or name is nullable and maps 0 or '' to null (P2-15). `PlayerSummary`: `player_id`, `persona`, `park_id`, `park_name`, `kingdom_id`, `kingdom_name`, `active`, `suspended` and `is_legend`, all `public` (the website shows the suspended badge logged out); `banned` `officer`; no username. `Officer` (P2-09): `role` (shared enum), `player_id`, `persona` `public`; `given_name`, `surname` `officer`; no `email` property (`GetOfficers` returns none); `UserName` is never mapped. `AuthorizationGrant`: properties use the `player.self_or_officer` rule, not plain `officer`, so a self caller of `/players/{id}/authorizations` sees its grants (P2-15). People nested in a non-player item use plain tiers (P2-16). `EventSummary` and `OccurrenceSummary` carry no draft flag; times are `local-date-time` (04-standards, agent text section 3; P2-28).
- Accept: the build compiles them with zero lint errors; `SharedSchemasTest` reads the built `generated/schemas.v2.php` (so it runs after a build) and asserts each property set and tier against this list. No routes.

**R-00.2 Kernel support, linter and harness** · Sonnet, Opus diff review before merge · ~300 · serial, after R-00.1 and before wave 2A (P2-01)
- Files: `src/Kernel/Context.php`, `src/Kernel/KernelFactory.php`, `src/RateLimit/Limits.php`, new `src/Kernel/ResultCache.php`, `tests/Support/ApiTestCase.php`, `tools/api-spec/src/Linter.php` and its fixtures, `orkservice/Api/README.md`, `agent-instructions/api-v2-standard.md`, tests.
- Must:
  - (a) `Context::semaphore(): Semaphore`, built in `KernelFactory` on the same `Store` as the limiter.
  - (b) `ResultCache` with `get(string $opId, array $normalisedParams): ?array` and `set(string $opId, array $normalisedParams, array $data, int $ttl)`: JSON in the rate-limit `Store`, values over 900 KB skipped, fails open; reached through `Context::resultCache()`. Viewer-independent results only (P2-34, 1.3 step 3).
  - (c) `Context::authorize(array $policy): void`: runs `PolicyEngine::enforce` on a policy literal against `$this->request`, ARGS-checked, and throws `Problem` (401 `actor_required` with no actor, 403 otherwise).
  - (d) `Limits` constants, tunable defaults: `EXPLORER_PER_ACTOR_DAY = 300` (shared by query and export), `DISTANCE_MATRIX_PER_ACTOR_DAY = 50`, `WEATHER_ARCHIVE_PER_ACTOR_DAY = 50`.
  - (e) `assertBoundary` (P2-11): case 1 (no key → 401 `key_required`) is skipped whenever the route's scope is `public`; case 3 treats `calendar_item.view` as actor-optional; a new `ApiTestCaseBoundaryTest` with a synthetic `link_token` route.
  - (f) Linter (P2-05): `calendar_item.view` joins `link_token` as a self-deciding policy (scope `public` allowed, no bearer requirement forced, security `[[], ['orkKey'=>[]], ['orkKey'=>[],'bearer'=>[]]]` allowed); OP-04 also accepts exactly that three-element form on policy `public` routes whose description says what an actor adds, the two-element form staying the default. README step 3 and standard section 2 item 4 document the form (04-standards section 2 and the OP-04/OP-07 rows already do).
- Accept: unit tests for each accessor, `ResultCache` fail-open and size skip, `authorize` refusals, the linter fixtures for both forms, and `ApiTestCaseBoundaryTest`; the full API unit suite green.

**R-01 Reference data** · ~300
- Rows: section 1 reference routes, `GET /awards`, and `GET /kingdoms/{kingdom_id}/voting-rules` (moved from R-02 so `VotingRuleSet` has one owner; tag `Kingdoms`, `VotingRules::rulesForKingdom`; P2-19). (2 dispatches)
- Files: `ReferenceResource.php`; schemas `AttendanceClass`, `ClassLevel`, `Pronoun`, `PrideFlag`, `ScheduleCategory`, `VotingRuleSet`, `SurveyQuestionType`, `Award`; `class.ApiDataReference.php` (`pronoun_list(): array`, `award_catalog(?bool $is_ladder, ?bool $is_title): array`).
- Special: do not call `Award::GetAwardList` or `Pronoun::GetPronounList`; both are replaced by the new queries above. All routes `public`, cached.

**R-02 Kingdoms read** · ~400
- Rows: section 4 GET routes except players, events, calendar, events.ics, authorizations, voting-rules (R-01, P2-19), event-templates (R-05).
- Files: `KingdomsResource.php`; schemas `Kingdom`, `KingdomConfigurationPublic`, `KingdomConfiguration` (the full `kingdom(edit)` view), `KingdomParkTitle`, `KingdomAward`, `KingdomAwardOptionGroup` (reuses `KingdomSummary`, `ParkSummary`, `Officer` from R-00); `class.ApiDataKingdoms.php` (`kingdom_list(?string $q, ?bool $active): array`, bound, because `Kingdom::GetKingdoms` is active-only and cannot filter by `q`; `kingdom_award_list(int $kingdom_id, ?bool $is_ladder, ?bool $is_title): array`, `public_configuration(int $kingdom_id): array`).
- Special: the public configuration is an allow-list constant in the handler holding exactly `AveragePeriod`, `DuesPeriod`, `AtlasColor`, `CountOnlineAttendance`, `AwardRecsPublic`, `QualTestReeveEnabled` and `QualTestCorporaEnabled`; values are JSON-decoded and flags read as `(int)Value===1`; every other configuration row (dues money included) is omitted (P2-39). Officers follow `Officer` (no email; names officer tier, P2-09). `Kingdom::GetParks` returns status 4 for no rows: confirm the kingdom exists, then treat status 4 with an empty payload as an empty list, and list the method in the PR (P2-32). Never call `SearchService::*` (P2-12). (2 dispatches)

**R-03 Parks read** · ~400
- Rows: section 5 GET routes except players, events, calendar, authorizations.
- Files: `ParksResource.php`; schemas `Park`, `ParkDay`, `ParkNearbyDay`, `ParkMapLocation` (reuses `ParkSummary`, `Officer`); `class.ApiDataParks.php` (`park_search(...)`, a bound query for `/parks?q=` replacing `SearchService::Park`, P2-12; `nearby_park_days(float $lat, float $lng, float $distance_km, string $from, string $to, int $limit): array` using `DB_PREFIX`, bound parameters, result cached 300 s keyed by rounded inputs, replacing `Park::PlayAmtgard`, which concatenates every argument, P2-40).
- Special: `lat` −90..90, `lng` −180..180, `distance_km` ≤ 500, `from`..`to` ≤ 31 days, `limit` ≤ 100. Park day times are wall-clock (`format: time`), never converted. Officers follow `Officer` (P2-09). `Park::GetParkDays` returns status 4 for no rows: confirm the park exists, then treat status 4 with an empty payload as an empty list, and list the method in the PR (P2-32). `Map::GetParkLocations` is safe to call. (2 dispatches)

**R-04 Units read** · ~250
- Rows: section 6 GET routes except authorizations.
- Files: `UnitsResource.php`; schemas `Unit`, `UnitMember` (reuses `UnitSummary`, `PlayerSummary`); `class.ApiDataUnits.php` (`member_list(int $unit_id): array`, kept as a new query because there is no unit-member reader and `GetPlayerRoster(AUTH_UNIT)` can write; `unit_page(?string $q, ?int $kingdom_id, ?int $park_id, int $limit, ?array $after): array`, a bound keyset query for `/units`, P2-12, P2-40).
- Special: members are a per-person collection (`subjectOf` → `Subject::player`, P2-16). Never call `SearchService::*`. (1 dispatch)

**R-05 Events read** · **Opus** · ~450
- Rows: section 7 GET routes for events, occurrences, schedule, embed, staff, rsvp-counts, copy-sources, and the occurrence `rsvps` and `dietary-summary` lists (P2-18); `GET /events/nearby`; `GET /kingdoms/{id}/events`, `/parks/{id}/events`, `/kingdoms/{id}/event-templates`.
- Files: `EventsResource.php`, `EventOccurrencesResource.php`; schemas `Event`, `EventOccurrence`, `EventOccurrenceDetail`, `EventScheduleItem` (with `etag`), `EventStaffMember`, `EventRsvpCounts`, `EventEmbed`, `EventRsvp`, `EventDietarySummary` (reuses `EventSummary`, `OccurrenceSummary`); `class.ApiDataEvents.php` (`event_page(array $filters, int $limit, ?array $after): array`, `copy_sources(...)`, a bound replacement for `ListCopySourceEvents`, which hand-escapes `Query`, P2-30).
- Special (why Opus): one draft rule used everywhere (P2-28). The website predicate is `EventPlanning::IsDraftBlockedForViewer` (admin, creator `ork_event.mundane_id`, `CanManageEvent`, or staff caps manage, attendance, schedule or feast). (a) Single-event checks call `EventVisibility::canView($event_id)`, a private helper in the resource namespace that reads `ApiFacts::event_scope` (status, owner) and, for a draft, the admin tier from `$ctx->tierFor(Subject::none())` (G-17) plus `\Ork3::$Lib->eventplanning->IsDraftBlockedForViewer(...)`; it never re-implements the rule. (b) List queries use the one predicate `COALESCE(e.status,'published') = 'published'` with no "manageable ids" parameter; managers see their drafts through the single-event routes. (c) Apply it to every route including schedule, occurrences and staff; event templates are filtered row by row; rsvp-counts omits hidden ids. No draft flag exists in any schema. Occurrence and schedule start and end are wall-clock `local-date-time` values.
- Special, sources (P2-30): `GetOccurrencePageData` takes `MundaneId => $ctx->actorId()` and `Token`, is FLAT on error and NESTED on success and refuses drafts itself; unwrap mixed shapes by checking `is_array($r['Status'])` (flat branch `DomainResult::flat`, success branch `DomainResult::nested`), documented in the handler. Always pass `Current => 0` to `GetEventDetails`. `PlayAmtgard` needs `Token`, and returns status 4 for no rows (confirm the parent, then an empty list; P2-32). Staff comes from `GetOccurrencePageData['StaffList']`, flags at officer tier (`Subject::event`). Child occurrence ids on these `public` routes are pair-checked in the handler (P2-04); `event.cap` already 404s a mismatched pair itself.
- Special, RSVPs (P2-18): `GetRsvpList` takes `Token` and gates `manage` or `attendance` itself; RSVP and dietary rows are per-person collections (P2-16); dietary rows whose anonymous flag is set drop `player_id` and `persona`.
- (4 dispatches: events and lists; occurrences; schedule, staff, embed, copy-sources; RSVPs and dietary summary)

**R-06 Calendar, ICS, calendar items** · ~350
- Rows: section 8 GET routes; `GET /kingdoms/{id}/calendar`, `/parks/{id}/calendar`, `/kingdoms/{id}/events.ics`.
- Files: `CalendarResource.php`; schemas `CalendarEntry`, `CalendarItem`; `class.ApiDataCalendar.php` (`range_entries(string $from, string $to, ?int $kingdom_id, ?int $park_id): array`, `published_events_for_ics(int $kingdom_id): array`).
- Special: dates validated by schema then bound; published events only (the P2-28 list predicate, in ranges and ICS); the ICS route returns `Result::stream('text/calendar', …)` with an ETag hashing `MAX(modified)` **and** `COUNT(*)` of the published set, so a deletion changes it, and escapes text per RFC 5545. Calendar feeds pass `mundaneId = $ctx->actorId()` and `isAdmin` from the admin tier (G-17) to `GetKingdomCalendarFeed`, with schema-validated dates; its narrower draft rule (own drafts, admin all) is accepted. There is no park calendar feed: `/parks/{id}/calendar` uses the park's kingdom feed filtered to entries whose `park_id` is that park, and says so in its description. `/calendar` uses `range_entries`, never `Calendar::Next` (P2-29). Nothing viewer-related comes from the request. (2 dispatches)

**R-07 Weather, Era Phoenice, Live** · ~300
- Rows: section 15.
- Files: `WeatherResource.php`, `EraResource.php`, `LiveResource.php`; schemas as needed; `class.ApiDataWeather.php` (`upcoming_published_events(int $days): array`, because `Weather::upcoming_events_with_forecast` has no draft filter; `park_forecast_cached(int $park_id, string $date): array`; `archive_cached(float $lat2, float $lng2, string $date): ?array`).
- Special (P2-23): `/parks/{id}/weather` reads `ork_park_weather` through `park_forecast_cached` and never calls `Weather::for_park` or `for_parks` (they refresh inline: an upstream call and an upsert). The two archive routes are `authenticated`, cost 5 and 25; coordinates rounded to 2 decimals before the cache lookup; the handler peeks the cache through `archive_cached`, which builds the same key as `Weather` (a second copy, pinned by a test that a `Weather` fetch makes the peek hit); only on a miss does it call `$ctx->limiter()->consumeUpstream('weather_archive')` (503 `unavailable` when the site-wide `ORK_API_WEATHER_ARCHIVE_DAILY_GLOBAL` is spent) and then `Weather::GetArchiveForCoords` or `GetArchiveForPark` (FLAT `Success([...])`, no token gate). The per-actor cap is `hitDay('weather_archive', actor, Limits::WEATHER_ARCHIVE_PER_ACTOR_DAY)` from R-00.2 (P2-01d); cache hits are free. `GetStripSeverities` dates take `maxItems: 31`. `/live/recent` replaces the event name with null for any event whose `ApiFacts::event_scope(...)['status']` is not published (≤ 50 rows, memoised; P2-28). (3 dispatches)

**R-08 Search and player search** · Sonnet, Opus diff review of the matching rule (P2-48) · ~450
- Rows: section 14; `GET /players` (section 3).
- Files: `SearchResource.php`; method `list` added to a new `PlayerSearchResource.php` (not the reference `PlayersResource.php`); schemas `SearchHit` (flat, `kind` enum), `SearchLocationHit` (reuses `PlayerSummary`); `class.ApiDataSearch.php` (bound queries for the player section of `/search` and for `/players`, and for the park, kingdom, unit, event and location sections of `/search` and `/search/locations`).
- Special (P2-12): v2 never calls `SearchService::*` or the legacy `Player` search: `ScopedPlayerSearch` always matches `given_name`, `surname` and `username` with no restricted or caller check, `UniversalSearch` always matches `username`, both concatenate the term, and the `SearchService` park, location, kingdom and unit methods have prefix-colliding cache keys. The new queries match persona for every caller; `given_name`, `surname` and `username` match only when `$ctx->tierFor(Subject::kingdom|park(scope))` includes officer or the caller holds the admin tier; a restricted player never matches by real name otherwise. Hits are a per-person collection (P2-16). Event hits apply the P2-28 list predicate. (2 dispatches)

### Wave 2B

**R-09 Players read II** · ~450
- Rows: section 3 GET routes not built in F-28 or R-08: awards, awards/revoked, awards/reconciliation, classes, milestones, ladder-progress, officer-roles, beltline, voting-eligibility, authorizations, dues, dues/standing, dietary-preferences.
- Files: `PlayerRecordsResource.php`, `PlayerPrivateResource.php`; schemas `PlayerAward`, `PlayerClass`, `PlayerMilestone`, `PlayerLadderProgress`, `PlayerDuesEntry`, `PlayerDuesStanding`, `PlayerDietaryPreferences` (reuses `AuthorizationGrant` from R-00); extend nothing: new file `class.ApiDataPlayerRecords.php` (`awards_page(int $player_id, int $limit, ?array $after): array`, `dues_list(int $player_id, bool $include_revoked): array`, `authorization_list(int $player_id): array`).
- Special, beltline (P2-10): scope `players:sensitive`, policy `self_or_officer`; pass `ViewerMundaneId => $ctx->actorId()` and `Token` (the domain's viewer id is otherwise client-supplied).
- Special, source shapes (P2-41), listed so no handler reads the wrong one: `GetRevokedAwardsForPlayer` and `GetOfficerRoles` gate on `Token` themselves; `GetReconcilePageData` is FLAT and pure; `GetPlayerMilestones` and `GetLadderProgress` are FLAT with the list in `Detail` (read `->payload()['Detail']`); `GetPlayerClasses` is NESTED; `GetVotingEligibleForPlayer` is RAW and empty for inactive players; `GetDietaryPreferences` and `GetDuesStanding` are RAW. `awards_page` keeps the award `note` public (the profile shows it), emitted as plain text. The dietary `IsAnonymous` flag is self tier. (3 dispatches)

**R-10 Attendance reads** · ~350
- Rows: section 9 GET routes; `GET /events/{id}/occurrences/{occ}/attendance`; `GET /me/attendance/last-class`.
- Files: `AttendanceReadResource.php`; schemas `AttendanceEntry`, `AttendanceLink`, `AttendanceLinkInfo`, `ParkAverages`.
- Special: `note` is officer tier; the sign-in lookup takes the actor only: pass `$ctx->actorId()` to `GetExistingSignin`, which trusts its id (P2-38). `AttendanceForDate` puts its SQL in `Status.Detail` even on success: never surface its `Detail` or `Error` text (P2-21, P2-38), and treat its status 4 with an empty payload as an empty list after confirming the park exists (P2-32). `GetAttendanceLinks` returns each link's secret: emit it as `link_token` (`token` is on the SC-03 deny list), officer tier, route `no-store`; `GET /attendance-links` policy is `any[org(query.scope_type, query.scope_id, edit), event.cap(event: query.event_id, cap: attendance)]`. `…/occurrences/{occ}/attendance` answers 404 for a draft the caller cannot see (P2-28) and pair-checks the occurrence in the handler (P2-04). (3 dispatches)

**R-11 Rosters and officer reports** · **Opus** · ~450
- Rows: section 13 table rows for rosters, officer-directory, voting-eligible, player-status-reconciliation, ladder-grid; `GET /kingdoms/{id}/players`, `/parks/{id}/players`.
- Files: `RostersResource.php`; schemas `RosterPlayer`, `DuesPaidEntry`, `OfficerDirectoryEntry`, `VotingEligiblePlayer`; `class.ApiDataRosters.php` (`roster_page(string $scope_type, int $scope_id, array $filters, int $limit, ?array $after): array`, `officer_directory(?int $kingdom_id): array`).
- Special (why Opus): these are the densest PII surfaces. The roster is a new query with no write (`GetPlayerRoster` runs a global suspension sweep UPDATE; the sweep moves to a job in W-25). Names use the `player.given_name` / `player.surname` rules; emails use the `player.email` rule (self, officer or admin, or authenticated viewers when the player opted in and is not restricted); every list is a per-person collection (`subjectOf` → `Subject::player`, P2-16); responses for different tiers must never share a cache entry (do not use ghettocache here).
- Special, sources (P2-22): player-status-reconciliation is a new bound query in `ApiDataRosters` (`GetPlayerStatusReconciliation`'s ghettocache key collides park 5 with kingdom 5); `rosters/authorizations` never maps the username; `voting-eligible` uses `DomainResult::raw` (`GetVotingEligible` is RAW with no `Status` on success); dues-paid uses `GetDuesPaidList` (`ork_dues`) with names at officer tier. The officer directory's `given_name`, `surname` and `email` are tier `admin` (needs `admin:read` among the effective scopes, G-17), and `UserName` is never mapped (P2-09). (2 dispatches)

**R-12 Aggregate reports A** · ~400
- Rows: section 13 list from `active-kingdoms` through `new-player-attendance`, plus `active-players`.
- Files: `ReportsAttendanceResource.php`; one schema per report; `class.ApiDataReportsAttendance.php` for any bound replacement a report needs (P2-20, P2-21).
- Special: thin wrappers over the real `Report` methods, mapped per route in a handler table (P2-21): park-monthly-averages is `GetKingdomParkMonthlyAverages`, extended-park-averages `GetKingdomExtendedParkAverages`, attendance-summary `AttendanceSummary`, event-attendance `EventAttendanceReport`, park-attendance `ParkAttendanceAllParks` or `ParkAttendanceSinglePark`. Only typed values (ints, enums, schema dates) are passed; `IsAdmin` comes from `in_array(Tier::ADMIN, $ctx->tierFor(Subject::none()))` (G-17), never the request; unguarded keys are always passed with an explicit value. Domain `Detail` and `Error` text is never copied into a problem from these methods (`AttendanceSummary` returns `$sql . print_r($request,true)`, Token included): generic detail only, and `DomainResult`'s sanitiser is not trusted for `print_r`. Date ranges capped at 366 days by schema; `active-players` drops dues and waiver flags below officer tier; event-attendance applies the P2-28 list predicate.
- Special, cost and cache (P2-35): every report route (this task, R-13, R-14) declares `x-ork-cost: 5` and is always charged (the limiter charges before the handler runs). The handler does `$ctx->resultCache()->get(...)`; on a miss, `$ctx->semaphore()->guard('report', Limits::REPORT_CONCURRENCY, fn() => <domain call>)` (`503 busy` when no slot is free), then `ResultCache::set` with the route's cache seconds, keyed by the normalised validated parameters. `x-ork-cache` stays the HTTP cache, on keyless routes only.
- Special, signed-in reports (U-P2-1): `active-players` is scope `reports:read`, policy `authenticated` (no `x-ork-cache`; the server cache is kept, since the domain call takes no viewer and the Presenter applies tiers). `park-attendance` and `new-player-attendance` stay keyless for their aggregate forms; the form that names players (`park-attendance` with `park_id`; `new-player-attendance` with `include_player_details=true`) calls `$ctx->authorize(['name'=>'authenticated'])` (401 `actor_required` without an actor), and the route uses the three-element security form (P2-05c). (3 dispatches)

**R-13 Aggregate reports B** · ~400
- Rows: section 13 list from `class-masters` through `tournaments`, plus `park-distance-matrix`.
- Files: `ReportsAwardsResource.php`; schemas per report; `class.ApiDataReports.php` (`player_awards_page(...)`, and any bound replacement a report needs, P2-20).
- Special: the R-12 rules on real method names, typed inputs, generic error detail, cost and cache apply (P2-21, P2-35). crown-qualified is `CrownQualed($kid)`, closest-parks `GetClosestParks`. `HeraldryReport` turns a request `Type` into a table name, so `Type` is a schema enum of `player`, `park`, `kingdom`, `unit`, `event`, passed lower-cased. `TournamentReport` reads `MundaneId` raw: pass an explicit typed value. park-distance-matrix is cost 25 with the per-actor cap `hitDay(..., Limits::DISTANCE_MATRIX_PER_ACTOR_DAY)` from R-00.2 (P2-01d).
- Special, signed-in reports (U-P2-1): class-masters, crown-qualified, reeve-qualified, corpora-qualified, guilds, player-awards, custom-awards, beltline and tournaments name individual players and are members-only on the website, so they are scope `reports:read`, policy `authenticated`, with no `x-ork-cache`; the server cache is kept (the domain calls take no viewer; the Presenter applies tiers). heraldry, closest-parks and unit-summary stay keyless and cached. (3 dispatches)

**R-14 Recap** · ~250
- Rows: section 13 recap routes. Files: `RecapResource.php`; schemas `RecapWeek`, `RecapKingdom`, `TrendSeries`. Stored recap only (`ReadWeeklyRecap`, `GetWeeklyRecapForKingdom`, series readers); never `GetWeeklyRecap` (Cloudflare and GA fetch) or the writers.
- Special (P2-36): `GetWeeklyRecapForKingdom` live-computes DB aggregates on a cache miss (no third-party fetch) and is accepted, run through the report semaphore with the R-12 cost and cache rules (P2-35). The `series` query enum (required; missing or unknown is 422) is `traffic` (`GetRecapTrendSeries`), `signins` (`GetSigninTrendSeries`) and `weekly_active_players` (`GetWeeklyActivePlayersSeries`, a 2 s cold scan, under the semaphore); any other value is 422. `week_start` is a schema date, 404 when no stored row exists. `/recap/weeks` caps `ListRecapWeeks` at 260 (P2-33). (1 dispatch)

**R-15 Recommendations read** · **Opus** · ~400
- Rows: section 10 GET routes.
- Files: `RecommendationsReadResource.php`; schemas `Recommendation`, `RecommendationSecond`, `RecommendationGroup`.
- Special (why Opus): viewer identity. Pass `Token => $ctx->token()` and `RequestedBy => $ctx->actorId()`, never a `RequestedBy` from input, and never pass `Search` (it goes through `addslashes`); single lookups use `RecommendationVisibility::canSeeRecId($actor, $id)` and return 404; seconds are fetched only after the parent passes visibility, through the underscore reader `seconds_for_recommendations` (the JSON-exposed `GetSecondsForRecommendations` drops monarchy-only recs); the CSV export escapes cells starting with `=`, `+`, `-`, `@`, and its operation id is `getRecommendationsExportCsv` so the sensitive-read audit tags it (P2-37).
- Special, the list (P2-13): `/recommendations` is policy `key` with `x-ork-person-level: true`. Exactly one of `kingdom_id`, `park_id` or `player_id` is required (handler 422; the schema bounds each). The handler resolves the scope kingdom (a park's kingdom, or a player's home kingdom, through `ApiFacts`); when that kingdom's `AwardRecsPublic` (`ork_configuration`, type `Kingdom`, true when the row is missing) is off, it calls `$ctx->authorize(['name'=>'kingdom','id'=><kingdom>,'role'=>'create'])` (R-00.2): 401 `actor_required` without an actor, 403 otherwise, admins pass. The cursor carries the domain `Offset` (signed); instability under concurrent writes is accepted and documented. `/recommendations/count` stays `authenticated`. (2 dispatches)

**R-16 Courts read** · ~400
- Rows: section 11 GET routes.
- Files: `CourtsReadResource.php`, `CourtReportsResource.php`; schemas `Court`, `CourtLine`, `CourtNote`, `CourtArtisan`, `CourtState`, `CourtReport`.
- Special: `getCourtAwards($court_id, $ctx->actorId())` so masking applies; `GET /courts` does not call the notifier; each `CourtLine` carries `etag` = `"rv-<row_version>"` in the body; `/state` uses the state hash as ETag and writes nothing. Court reports are login-only on the website (upstream decision 2026-10-13): `/court-reports` and `/court-reports/{court_id}` are scope `courts:read`, policy `authenticated`, no `x-ork-cache`, date window capped at 366 days by schema; readers stay `Court::getCourtReportList` and `getCourtReportDetail` (read-only, complete courts only, citations masked) (P2-08). (2 dispatches)

### Wave 2C

**R-17 Surveys read** · **Opus** (P2-48: pure definition composition, consent-based identity, write-on-read sweeps) · ~450
- Rows: section 16 GET routes (definition group reads, link preview, respondent reads, results, rows, export, credit status, activity) and `GET /me/surveys/available`.
- Files: `SurveysReadResource.php`, `SurveyResultsResource.php`; schemas mirroring the domain rows in snake_case; `class.ApiDataSurveys.php` (page, question and option readers, the actor's draft reader, and a bound keyset reader for `/surveys/{id}/activity`, P2-25).
- Special (P2-25): `GET /surveys/{id}/definition` must not insert the start marker (that becomes `POST /surveys/{id}/starts` in W-19): `SurveyResponse::definitionForRespondent` runs `INSERT IGNORE INTO survey_start`, so it is never called; the definition is composed from `Survey::getRow`, `SurveyResponse::eligibility` (pure) and the `ApiDataSurveys` readers. `sweepEditKeys` (called by `resultsFor`, `csvStream` and `availableFor`) is accepted on read paths as lazy, idempotent expiry housekeeping; the PR states it, and the read-purity test excludes `edit_key` and `edit_answers_json`. `survey-scopes` uses `Survey::manageableScopes($actor)`. The by-slug preview answers 404 for a draft survey (`getBySlug` returns any status). Never select `edit_key` or `edit_answers_json`.
- Special, results and identity (P2-26): results go through `Survey::resultsAccess` then `SurveyReport::resultsFor` with the returned access object; rows and export set the actor so the audit row is written (`SurveyReport::rows` `logActivity`; stated in the PR, P2-37). There is no "anonymous survey" flag: anonymity is consent-based (`data_gate_enabled` plus each response's `consent` of `full`, `partial` or `anonymous`). Respondent identity (`player_id`, `persona`, and any free-text field the domain marks identifying) is emitted only for responses whose stored consent is `full`, and only on `survey.manage` routes; results never carry identity; partial rows follow `partialVisibility` (MIN_CELL 5). Tests per route use a gate-off survey (no identity even for admin) and a `partial` response. The export's operation id is `getSurveyExportCsv` (P2-37); CSV cells are formula-escaped as in R-15. (3 dispatches)

**R-18 Qualification tests read** · ~450
- Rows: section 17 GET routes.
- Files: `QualTestsReadResource.php`; schemas `QualConfig`, `QualQuestion`, `QualQuestionWithKey` (manager only), `QualSet`, `QualAttempt`, `QualAttemptDetail`, `QualResult`.
- Special: two distinct question schemas so the answer key cannot leak by tier mistake; attempt detail for non-managers strips correctness on missed questions unless the kingdom's config allows it (same rule as the controller today).
- Special, sources (P2-27): `/players/{id}/qual-results` and `/qual-attempts` require `?kingdom_id=` (`getPlayerResults` reads one kingdom) and use policy `any[self(path.player_id), qualtest.manage(query.kingdom_id)]`. Attempt detail runs under `qualtest.attempt` (`getAttemptDetail` checks nothing itself) and then applies the strip for non-managers, reading `qual_config.show_correct_on_incorrect`, not `ork_configuration`; the handler learns "is manager" through `$ctx->authorize` on the kingdom, catching the 403 (R-00.2). `export.txt` is a `Result::stream('text/plain')` composed in the handler from `getSetQuestions` (no SQL), under `qualtest.manage` with the kingdom from fact `qual_set.kingdom_id` (parentless, so 404 on a refusal); its operation id is `getQualSetExportTxt` (P2-37). (3 dispatches)

**R-19 Bonus credits read** · Sonnet, Opus diff review of the `ApiDataBonusCredits` predicates (P2-48) · ~300
- Rows: section 18 GET routes. Files: `BonusCreditsReadResource.php`; schemas `BonusCreditCategory`, `BonusCredit`, `BonusAllowance`, `BonusGranter`; `class.ApiDataBonusCredits.php` (read wrappers, P2-07).
- Special (P2-07): the `BonusCredit` readers (`categories`, `forPlayer`, `allowance`, `adoptions`, `granters`, `outsideCreditSetting`) take no actor and check nothing; the authorization lives in `controller.BonusCreditAjax.php`. Each read goes through an `ApiDataBonusCredits` wrapper that takes `int $actor` (`$ctx->actorId()`), calls the same `BonusCredit` `can_*` predicates the controller uses (`can_define`, `can_grant_in_kingdom`, `can_grant`, `can_grant_from`, `can_appoint`, `is_ork_admin`), returns a flat refusal (status 5) or the rows, and quotes the controller lines it mirrors; that is what makes policy `domain` true. The PR lists each wrapper for H-02's refusal table, each with a cross-tenant negative test. `GET /players/{player_id}/bonus-credits` is `self_or_officer`; `include_revoked` uses `$ctx->authorize(['name'=>'player.officer','player'=>'path.player_id','role'=>'edit'])` (R-00.2). `SourceType` and `SourceId` are mapped as plain properties. W-22 (Phase 3) reuses the wrappers. (2 dispatches)

**R-20 Explorers and State of Amtgard** · **Opus** · ~450
- Rows: section 13 explorer and State of Amtgard rows.
- Files: `ExplorersResource.php`, `StateOfAmtgardResource.php`; schemas `ExplorerRegistry`, `ExplorerQuery` (a flat `nodes` array, not a recursive schema: the compiler fails the build on a `$ref` cycle), `ExplorerResult`.
- Special (P2-24): `ExplorerQuery.criteria` is `nodes[]` of `{node_id, parent_id|null, kind: group|leaf, op, field, operator, values[]}` with `maxItems = MAX_LEAVES + group allowance`; the handler rebuilds the tree, checks `MAX_DEPTH=6` and `MAX_LEAVES=40`, and returns 422 with `errors[].field`. `ExplorerResult` is `columns[]` (`{key, label, type}`) plus `rows[]` of `cells[]` typed `['string','null']` (stringified by the handler), with `truncated`, `total` and `scope_total`; rows are per-person (P2-16). Keep the domain's limits (single-flight lock, 10 s timeout, 5,000 rows) and add the site-wide explorer semaphore through `$ctx->semaphore()` (R-00.2, 4 slots); map the single-flight `Busy` result → 429 with `Retry-After`, no free site-wide slot → 503 `busy`, domain timeout code 1969 → 503 `timeout`. Per-actor daily cap `Limits::EXPLORER_PER_ACTOR_DAY`, shared by query and export (P2-01d). The XLSX export streams the temp file from `BuildExport` (`SimpleXlsx`) and unlinks it in `finally`; AwardExplorer has no export.
- Special, restricted data (P2-14): restricted criteria only when `IsScopeOfficer`; the domain restricts only `suspended` and `banned`, so the handler also rejects `dues_paid`, `dues_through` and `waivered` as **criteria** as well as columns unless `IsScopeOfficer($token, $type, $id)` (a filter is an oracle), and the registry omits them for non-officers.
- Special, audit (P2-37): the explorer POSTs are audited as `request.write` (G-07); export operation ids keep `Export` in them. (2 dispatches)

**R-21 Admin reads** · ~400
- Rows: section 19 GET routes except `GET /admin/global-admins` and `GET /admin/permissions`, which W-08 owns through the shared grants handler (13 rows; P2-17).
- Files: `AdminReadResource.php`, `AdminUsageResource.php`; schemas per route.
- Special: `admin` policy on everything; audit-log `limit` ≤ 200, with offset paging carried inside the cursor (`DangerAudit` pages by offset, P2-33). The server-health reads (database status, process list, weather health) are not in v2 (decision E2; catalog section 20).
- Special, sources (P2-42): pass `Token` (`GetAdminDashboardStats` needs admin `AUTH_CREATE`). Release utilization and dashboard stats are cost 25 and go through `ResultCache` (R-00.2) for 3600 s. Dates are schema-validated (`GetNewPlayerAttendanceByKingdom` concatenates them). `api-audit` uses a cursor on `api_audit_id` (`ApiAudit::list_events` keyset, clamped to 500). `/admin/api-usage` reads `ApiUsage::*` on `api_usage`; `/admin/api-usage/v1` reads `Report::GetApiUsage` on `api_tally`. (3 dispatches)

**R-22 Me extras and media reads** · ~300
- Rows: section 2 notifications GET, `/me/rsvps`, `/me/dues-notice`; section 12 GET heraldry (five concrete routes, one per entity, sharing one handler method).
- Files: `MeExtrasResource.php`, `MediaReadResource.php`; schemas `Notification`, `UpcomingRsvp`, `DuesNotice`, `HeraldryInfo`; `class.ApiDataNotifications.php` (`notifications_page(...)`, a keyset query, because `Notification::GetForUser` has an uncapped `LIMIT` and no offset; P2-33).
- Special: reading notifications never marks them read (the query never calls `MarkAllRead`). `/me/rsvps` filters out drafts the actor cannot see (P2-28). The heraldry handler answers 404 for an unknown entity. (2 dispatches)

## 4. Opus wave review checklist

1. Catalog conformance: every row of the wave exists with the stated scope and policy (diff the compiled route table against the catalog).
2. No handler reads a viewer, caller or privilege value from input.
3. Every schema property has a visibility tier; spot-check five per family against the website page.
4. No call to a method the catalog marks as replaced by a new query.
5. New queries: bound parameters, indexed ordering, `EXPLAIN` attached, no `SELECT *`. Taint rule: every free-text value passed into a legacy method has the binding line quoted in the PR.
6. Draft and hidden objects answer 404 (drafts per the one P2-28 rule). A restricted player is never hidden: 200 with names and email absent for a stranger (P2-03).
7. Tests cover 1.4; the leak canary exists for person-level schemas.
8. Gates clean on the merged branch; generated files regenerated by the orchestrator only.
9. The draft fixture is absent or 404 for a stranger on every task's event-bearing routes (P2-28d).
10. No handler calls `SearchService::*`, `Weather::for_park(s)`, `definitionForRespondent`, `GetWeeklyRecap` or `GetPlayerRoster`.
11. No `Status.Detail` or `Error` text from the SQL-echo methods (`AttendanceSummary`, `AttendanceForDate`) reaches a response (P2-21, P2-38).

## Pre-flight amendments (2026-12-01)

The pre-flight conflict scan (`.superpowers/sdd/03-phase-2-read-fanout/preflight.md`) proposed rulings P2-01 to P2-48 against the as-built Phase 1 (`4698951a3`); all were approved as proposed, and the user decided its one open question (U-P2-1). CAT is `01-resource-catalog.md`, OV `00-overview.md`, STD `04-standards.md`. Where each landed:

| Ruling | Applied in |
|---|---|
| P2-01 kernel support task R-00.2 (semaphore and `ResultCache` accessors, `Context::authorize`, per-actor cap constants) | header; 1.2; 2 graph and 2.1; new R-00.2 entry; R-07, R-12, R-13, R-15, R-18, R-19, R-20, R-21; CAT 13, 15 (cap names) |
| P2-02 tool paths through `ORK_API_TOOLS_ROOT`; build before the family test; no sandbox-wiping suites | 1.5, 1.8 |
| P2-03 a restricted player is never hidden (fields, not existence) | 1.3 step 5; 1.4 restricted row; 4 item 6; CAT 0 `key` row; OV 6.2 |
| P2-04 child ids: parent-first status; handler pair check on `public`/`key` routes | 1.3 step 5; 1.4 child-ids row; R-05, R-10; STD 2 (section 6 checklist) |
| P2-05 `/events/nearby` scope `account`; `calendar_item.view` self-deciding; three-element security form | CAT 7, 8; STD 2 (item 4), STD 3 (OP-04, OP-07); R-00.2 (f) |
| P2-06 query parameters declared inline, canonical names and bounds | 1.2; CAT 0 (query names note) |
| P2-07 bonus-credit read wrappers; player bonus credits `self_or_officer` | R-19; CAT 18 |
| P2-08 court reports login-only | R-16; CAT 11 |
| P2-09 `Officer` without email; officer directory names and email admin tier | R-00.1, R-02, R-03, R-11; CAT 4, 13 |
| P2-10 beltline `players:sensitive`, `self_or_officer` | R-09; CAT 3 |
| P2-11 `assertBoundary` skips the no-key case on scope-`public` routes | 1.4 boundary row; R-00.2 (e) |
| P2-12 bound search queries; no `SearchService::*` | R-02, R-03, R-04, R-08; CAT 3, 4, 5, 6, 14; 4 item 10 |
| P2-13 recommendations list access model | R-15; CAT 10 |
| P2-14 explorer dues and waiver rejected as criteria and columns | R-20; CAT 13 |
| P2-15 `PlayerSummary` field set, `<noun>_id`, `AuthorizationGrant` rule | R-00.1 |
| P2-16 people lists are per-person collections | 1.3 step 3; 1.4 leak canary; R-00.1, R-04, R-05, R-08, R-11, R-20 |
| P2-17 R-21 excludes the two W-08 grant reads | R-21 |
| P2-18 occurrence `rsvps` and `dietary-summary` added to R-05 | R-05; 2.1 |
| P2-19 `/kingdoms/{id}/voting-rules` moved to R-01; own-or-shared schema rule | 1.2; R-01, R-02; CAT 4 |
| P2-20 report data-class ownership | R-12, R-13 |
| P2-21 real report method names, typed inputs, generic error detail | R-10, R-12, R-13; CAT 13 intro; 4 item 11 |
| P2-22 roster and officer-report sources | R-11; CAT 13 |
| P2-23 weather cache-only reads, archive peek, live draft names | R-07; CAT 15 |
| P2-24 explorer flat `nodes` query and string-cell results | R-20 |
| P2-25 pure survey definition; `sweepEditKeys` accepted | R-17 |
| P2-26 consent-based survey anonymity | R-17; OV 6.2 |
| P2-27 qual-test reads need `kingdom_id`; handler-side composition | R-18; CAT 17 |
| P2-28 one draft rule everywhere events appear | 1.4 draft row; R-05, R-06, R-07, R-08, R-10, R-12, R-22; 4 items 6 and 9 |
| P2-29 calendar sources; park calendar from the kingdom feed; ICS ETag | R-06; CAT 5 |
| P2-30 event-family source shapes; bound copy-sources | R-05 |
| P2-31 zero dates, wall-clock mapping, nullability | 1.3 step 2 |
| P2-32 "no rows" status 4 read as an empty list | R-02, R-03, R-05, R-10 |
| P2-33 handler caps versus keyset queries | 1.3 step 4; R-14, R-21, R-22 |
| P2-34 domain caches keyed without the viewer | 1.3 step 3 |
| P2-35 report cost always charged; server cache and semaphore | R-12, R-13, R-14; CAT 13; OV 6.4 |
| P2-36 recap sources and series enum | R-14; CAT 13 |
| P2-37 export operation ids keep `Export` for the audit | R-15, R-17, R-18, R-20; CAT 0 (operation ids) |
| P2-38 attendance-link secrets and SQL echo | R-10; CAT 9 |
| P2-39 kingdom configuration allow-list and list source | R-02; CAT 4 |
| P2-40 unit and park sources | R-03, R-04; CAT 6 |
| P2-41 player-record source shapes | R-09 |
| P2-42 admin readers | R-21 |
| P2-43 fixtures and the shared database | 1.2 fixture row; 1.4 read-purity row |
| P2-44 `x-ork-person-level` values | 1.3 step 1 |
| P2-45 cache headers on actor-dependent public routes | 1.4 cacheable row |
| P2-46 R-00.1 content as built | R-00.1 |
| P2-47 wave gating and review additions | 2 graph; R-00.2 header; 4 items 9 to 11 |
| P2-48 Opus tiers: R-17 upgraded; Opus diff reviews for R-08 and R-19 | R-08, R-17, R-19 headers; 2.1 |
| U-P2-1 (user decision) reports naming individual players need a signed-in caller; pure aggregates stay keyless and cached | CAT 13 (signed-in report list, `active-players`), CAT 17 (qualified lists); R-12, R-13; OV 12 (U14 row) |
| U-P2-1a (orchestrator) | `/reports/heraldry` with `Type=player` names players: that form needs an actor (handler `Context::authorize`), like the single-park `park-attendance` and `new-player-attendance` with details | catalog section 13 report list |
