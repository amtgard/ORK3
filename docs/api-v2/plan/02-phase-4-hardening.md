# Phase 4 — Hardening

Security tests generated from the route table, abuse controls tuned, usage dashboards, contract tests, UI review, and the go-live gate.

- Integration branch: `api-v2/phase-4` off merged Phase 3.
- 15 tasks, 2 waves. Tier per task.
- This is the first phase that runs the full Playwright suite.

## 1. Dependency graph

```
4A  H-01 H-02 H-03 H-04 H-05 H-06 H-07 H-08     (parallel)
4B  H-09 H-10 H-15  ->  H-11 H-12  ->  H-13  ->  H-14   (H-11 and H-12 after H-15; H-13 after the rest; H-14 last)
```

## 2. Tasks

### Wave 4A

**H-01 Authentication matrix suite** · **Opus** · ~350
- Goal: a data-driven test that walks every operation in `generated/routes.v2.php` and asserts the boundary behaviour without a per-route test being written by hand.
- Files: `tests/Integration/Api/Security/AuthMatrixTest.php`, `tests/Support/RouteSampler.php` (builds a syntactically valid request for each route from its compiled parameter and body schemas, using ids from fixtures).
- Cases per route: no key (401 unless `public`); malformed key; unknown prefix; right prefix wrong secret; revoked, suspended, expired key; publishable key from a disallowed origin; key lacking the route's scope (403 `insufficient_scope`); Bearer without key; malformed, unknown and expired token; token of a player with an effective suspension and of a `penalty_box` player (403 `account_restricted`), and of an inactive (`active = 0`) player (accepted); a token past the absolute session age (401 `token_expired`); a secret key sent with an `Origin` header (403); a publishable key presented for an `admin:*` route (403); credentials in the query string (400); ten bad keys from one IP then a good one (429 from `AuthFailGuard`, no key lookup). Key lifecycle cases once, not per route: an acting key requested by an admin is unusable (`401 invalid_key`) until its owner confirms with password re-entry, a wrong password does not activate it, the requesting admin never receives key material, and a declined or lapsed request can never activate; an active acting key whose owner becomes restricted is refused on the next request; an `acts_as_owner` request leaves no `ork_session` row behind and does not reduce the owner's own sessions; a revoked key (by the admin or by the owner) fails on the very next request; a Bearer token works when the stored session row holds its digest (F-31), and presenting a stored digest as a token fails.
- Accept: zero routes skipped (the test fails if the sampler cannot build a request for a route); adding a route with no declared policy cannot pass the build, and this suite proves the declared one is enforced.
- Verify: `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Integration/Api/Security/AuthMatrixTest.php`

**H-02 Authorization and object-reference suite** · **Opus** · ~400
- Files: `tests/Integration/Api/Security/AuthorizationMatrixTest.php`, `tests/Support/TwoKingdomFixture.php` (two kingdoms, a park in each, an officer of each level in each, a plain member in each, one ORK admin, one event, court, survey, qual set, unit and recommendation per kingdom).
- Cases: for every route whose policy is not `public` or `key`: the member of the other kingdom, the park officer of the other kingdom, and the kingdom officer of the other kingdom are refused (403 or 404 as the catalog says); the correct officer succeeds; child ids from the other kingdom under a valid parent path are 404, for every kind in `ApiFacts::child_scope`; for write routes, row counts are unchanged after a refusal; principality cases (parent-kingdom officer allowed downward, principality officer refused upward); a refused authenticated actor increments `authz.denied_burst`.
- Accept: the mapping from policy name to "who must be refused" lives in one table in the test so a new policy without an entry fails the suite; routes with policy `domain` and routes using fact references are listed individually by operation id, so a new one without an entry fails too.
- Starting refusal table (seeds from the Phase 2 gate, wave 2C review part 4.1). The matrix assumes "the other kingdom is refused"; these operations are deliberate exceptions (website parity, kept loose on purpose) or have a ruled status. List each by operation id with its stated behaviour, so the suite asserts the ruling instead of "fixing" it. Rows are numbered RT-1 to RT-19 (the review called them H-1 to H-19, which reads too close to the task ids). Phase 3 adds its write rows (carry-over CO-4); its pre-flight added RT-20 to RT-28 (the scan called them H-20 to H-28). The wave 3D review added RT-30 to RT-42 (deliberate behaviours of W-22 to W-26), the Phase 3 gate added RT-43, H-02's own findings added RT-44, and the H-14 go-live rulings added RT-45. H-02b asserts RT-30 to RT-45 by operation id; the rows that are a race or a limit rather than a refusal (RT-22, RT-31, the RT-36 link reuse, the rate limits of RT-35/37/38, the RT-41 caches, the RT-43 usage bucket) are recorded in the suite with the test that owns them.

| # | Operation | Deliberate behaviour | Source |
|---|---|---|---|
| RT-1 | `getBonusCreditCategoryAllowance` with no host page | Any park officer of the **defining** kingdom may read any player's holdings for that kingdom's category (`canGrantForDefiningKingdom` needs no tie to the player; controller line 246) | R-19 concern 1: accepted, parity |
| RT-2 | `listBonusCreditCategoryCredits`, `getBonusCreditCategoryAllowance` | Unknown category 404 before authority, existing-but-forbidden 403: category ids are enumerable by any key with an actor (names not leaked) | R-19 concern 2: accepted, parity |
| RT-3 | Bonus-credit wrappers (`read_category_credits`, `read_allowance`, `read_player_credits`) | A single-category granter reaches all categories where the website lets them | R-19: accepted, parity |
| RT-4 | `listBonusCreditCategoryAdoptions` | Policy `admin` with scope `credits:read`: an ORK admin passes without `admin:read` (G-17 not applied) | R-19: accepted, parity |
| RT-5 | Bonus `domain` routes (all 6 wrappers) | Existence checks run **after** the gate: a refused caller gets 403 for a missing kingdom, park or player; an admin gets 404. Exception: `getBonusCreditCategoryAllowance` **without** a host page (`scope_type`/`scope_id`) judges authority from the player's park, so a missing player is 403 for everyone, the admin and the defining kingdom's own officers included (stricter; H-02 finding 2, accepted) | R-19 report; H-02 |
| RT-6 | `listRecommendationsPeers` | Ungated on a private kingdom | R-15 ruling, R15-4 |
| RT-7 | `getRecommendationsCount` | On a private kingdom a non-officer gets their own count (`mine_only: true`), not 403 | R-15 report (parity) |
| RT-8 | `getReportsBeltline` | Any signed-in `reports:read` caller sees every kingdom's beltline, while `getPlayerBeltline` is `self_or_officer` | 2B M-6; ruling J-13 still open |
| RT-9 | Roster `officer_roles`, the officer lists and the directory | Role plus persona public or key, while `listPlayerOfficerRoles` is `self_or_officer` (the domain gates itself) | 2B M-6 |
| RT-10 | `listPlayerAwards` | Revoked rows with `mundane_id > 0` are listed (parity) | R-09 ruling |
| RT-11 | `/recap/*` | Draft event names in top and milestone events (`/Recap` is public) | 2B M-2, R14-2 |
| RT-12 | `queryReportsPopulation`, `getReportsPopulationRegistry` | Any signed-in caller, any existing kingdom or park (`AuthorizeScope` parity); only officer data is gated (422 `restricted`) | R-20 visibility table |
| RT-13 | `getEvent` and the other single-event draft checks | An admin whose key lacks `admin:read` still sees drafts (officer-tier power under G-17) | R-05 ruling, P2-28 |
| RT-14 | `event.cap` routes | A mismatched event and occurrence pair is 404 even for a refused caller (status channel accepted: pairs are public for published events). Writes too: every `event(...)` write policy and `attendance.scope` on an event answer 404, not 403, to a refused caller for a draft they may not see; so do the self RSVP routes and `POST /events` with a hidden `copy_from` | P2-04; Phase 3 P3-04 |
| RT-15 | `getSurveyCredit`, `?preview=true` on `getSurveyDefinition`, and every `survey.manage(path.survey_id)` route | A plain path reference: a refused caller gets **403** for an existing (also draft) survey and 404 for an unknown one. `qual_question`/`qual_set` use parentless facts and answer **404** on any refusal. The draft-survey status may change with S17-3 (Phase 3 W-18 records the decision) | G-05, wave 2C M-6, CO-4 |
| RT-16 | `listPlayerQualResults`, `listPlayerQualAttempts` | A non-manager with an unknown `kingdom_id` gets 403 or 404 depending on the `any[…]` branch (kingdom existence is public) | R-18 note |
| RT-17 | `listCourts` with no scope | 404 from the policy | R-16 ruling |
| RT-18 | `listAttendanceLinks` | `any[…]` gives 404 to a stranger for a real park (stricter); the policy is stricter than the domain on events | R-10 rulings |
| RT-19 | `getAdminDashboardStats` and all `admin` routes | `admin:read` is required, so an admin on a key without it gets 403 `insufficient_scope` | R-21 (G-17) |
| RT-20 | `POST /kingdoms`, `PUT /kingdoms/{kingdom_id}/parent`, `PUT /kingdoms/{kingdom_id}/active` | Admin-only routes keep the domain's wholesale memcached flush, which also resets the API's limiter buckets. No non-admin route reaches a flush: `PATCH /kingdoms/{kingdom_id}/configuration` writes through `ApiDataKingdoms::set_configuration` | Phase 3 P3-09 |
| RT-21 | `POST /players/{player_id}/bonus-credits` | A credit granted from a park host may go to any player of the credit's kingdom family (the domain's stated intent, `class.BonusCredit.php:1285-1327`) | P3-20 |
| RT-22 | `POST /players/{player_id}/bonus-credits` | A once-only category can be over-granted by two concurrent grants (no lock); not asserted as a refusal | P3-20 |
| RT-23 | `DELETE /recommendations/{recommendation_id}` | The recommendation's author or recipient may dismiss it (`DeleteAwardRecommendation` without `Granted`) | P3-20 |
| RT-24 | `PATCH /me/attendance/{attendance_id}` | A player may change the class on any of their own attendance rows (`UpdateSelfSigninClass`) | P3-20 |
| RT-25 | `PATCH`/`DELETE /bonus-credits/{bonus_credit_id}` | The giver of a credit may edit or revoke it indefinitely (`mayChange`) | P3-20 |
| RT-26 | `POST /players/{player_id}/moves` | The move resets `waivered` to 0 (website behaviour) | P3-20, P3-25e |
| RT-27 | `PUT /players/{player_id}/suspension`, `POST /players/{player_id}/moves`, `PUT /parks/{park_id}/active`, `POST /recommendations/cluster-resolutions` | The subject comes from a parentless fact on a public row, so a refused caller gets 404, not 403, for a player or park that visibly exists (G-05) | P3-21 |
| RT-29 | `POST /players/{player_id}/moves`, then `PUT /players/{player_id}/credentials` or an officer email change | A park officer may move an ordinary player into their own park from any kingdom (authority over either park), then set that player's password or email. Website parity, made cheap to repeat by the API; both route descriptions state it. Players holding grants or seats are protected by `authority_covered` | Wave 3A review I-3; user decision 2026-12-02 (accept and document) |
| RT-28 | Every non-GET route whose policy an ORK admin passes through the admin cascade | An allow that rests only on the global-admin grant needs `admin:write` among the key's scopes, so an admin with no scoped grant on a publishable key gets 403 `insufficient_scope`; an admin who also holds a real grant on that scope passes; reads unchanged | P3-22, user decision U-P3-2 |
| RT-30 | `createPlayerBonusCredit` | An officer or granter may grant a bonus credit to themself, within the category's allowance (website parity) | W-22 fix round, M-3 |
| RT-31 | `createPlayerBonusCredit`, `updateBonusCredit` | RT-22 is closed for API-vs-API (named lock), but a website grant racing an API grant can still over-grant a once-only category (`BonusCredit::grant`/`update` take no lock) | W-22 ruling 2 |
| RT-32 | `updateBonusCredit` | RT-25 extended: the giver may move a credit between classes indefinitely, which changes class levels and so award and voting eligibility | W-22 ruling 4 |
| RT-33 | `deleteKingdomBonusCreditGranter` | A masked admin (no `admin:write`) gets 403 `insufficient_scope` here and 403 `forbidden` on the ten bonus `domain` writes. On those `domain` routes category and credit ids are enumerable (404 unknown vs 403 existing), as RT-2, and a grant naming an unknown category is 422 `body.bonus_credit_category_id`; this route is parent-bound, so a refused caller gets 403 for any granter id | W-22 report; H-02b |
| RT-34 | Bonus write routes on survey-owned categories | 409 `conflict` (detail: the credit belongs to an automated source) on grant, PATCH, archive, restore, granter add, with no row changed; revoke and adoption stay open (adoption withdraw per CL-P3D: 409 only while the survey's credit is on in the kingdom or its parks) | W-22 fix round, review 2 |
| RT-35 | `createSelfRegistration` | Keyless write (no key at all); per-IP 5/h fail closed; a signed-in caller is 409; the email-taken 409 keeps the link alive, so a link holder can test whether an address has an account for 15 minutes (website parity) | W-23, W-23 review M-3 |
| RT-36 | `createParkSelfRegistrationLink` | May hand out another officer's live link (domain reuse; never fires while PHP and DB clocks differ); a retired park is 409 (stricter than the website). The difference is by design: PHP runs on America/Chicago (config) and the database on UTC, so a domain rule comparing a PHP `date()` string with `NOW()` is 5 to 6 hours off; `bin/api-maintenance.php --only=db-clock` checks only that the database is UTC and that the two hosts' clocks agree (Phase 3 gate F-5), not this split | W-23 deviations 3, concern 2; Phase 3 gate F-5 |
| RT-37 | `getUsernameAvailability` | Signed-in only (no actor: 401 `actor_required`); 5/h per IP and 30/h per actor, fail closed; your own name reads as available; `data` does not echo the name (only `links.self`, which is the request path, carries it) | W-23.1 |
| RT-38 | `getGeocode` | Charges the per-actor daily allowance on cache hits too; the site cap counts upstream misses only; the buckets fail open when memcached is down | W-23.1, concern 4 |
| RT-39 | `createIdpClaim`, `verifyIdpClaim` | Key only, no actor (Bearer or acting key 403); claim is 204 for every player outcome with a floor duration; every code refusal is one 422; proving the mailbox from a new IdP account moves the player's link | W-24 |
| RT-40 | `deleteMyNotifications` | Dismisses all of the caller's notifications without `?confirm=true` (soft, own rows) | W-25 |
| RT-41 | `createAward`, `updateAward`, `deleteAward` | `is_ladder`/`is_title` fixed after create; `peerage`/`officer_role` frozen once any kingdom, player or custom-title row uses the award; delete refused while referenced; the reserved names (`ApiDataAwardCatalog::RESERVED_NAMES`) cannot be taken and their holders keep name, peerage and office and are never deleted (409); `deprecated` is informational (a kingdom may still offer and grant a deprecated award); website option lists and the `GET /awards` HTTP cache may show the old catalogue for up to 20 minutes and 1 hour | W-26; W-26 fix round 2 (wave 3D review I-1, minor 1) |
| RT-42 | `bin/clear-expired-suspensions.php`, `bin/notify-unrecorded-courts.php` | Additive: the website read paths keep their side effects until Phase 6; an expired suspension stays set for API-only readers until the nightly sweep (wave 3D review minor 9) | W-25 |
| RT-43 | The 8 `x-ork-audit: respondent` operations (`surveys:respond`: eligibility, definition, available surveys, start, draft, submit, read and change own response) | Deliberate: respondent calls, reads included, are counted in the no-key, no-client usage bucket, so they do not count toward a key's daily quota; only the per-minute limiter bounds them. Nor do they update the key's `last_used_at` or `last_client` (Phase 3 gate F-4). Anonymity outranks quota accounting here | CL-P3D R2; Phase 3 gate review note (RT-43 candidate), F-4 |
| RT-44 | `updateRecommendation` | `PATCH /recommendations/{recommendation_id}` with an empty body writes nothing and answers 200 with the recommendation to any caller who may see it, a plain member of another kingdom included (policy `domain`; `requireVisible` runs, the edit-right check runs per field sent). The body is what GET shows the same caller, so nothing leaks; a field sent is judged as usual (the reason is the recommender's alone) | H-02 finding 1, accepted |
| RT-45 | `createPlayerAwardRevocations`, `setPlayerAwardRevocation`, `updatePlayerAward`, `deletePlayerAward` | An edit-level park officer can revoke every award of a Monarch homed in their park (`createPlayerAwardRevocations` needs edit; a park officer with create also revokes, changes and deletes single records): `ApiDataAwards` revoke, revoke-all, delete and update do not call `authority_covered`. Website parity, as W-03 ruled. The same officer is refused editing (`updatePlayer`) or deactivating (`setPlayerActive`) that player (403) | H-13 R-1; H-14 ruling (accepted as website parity) |

  Website flaws found along the way are outside v2 scope and are already reported to the maintainer: `controller.Kingdom.php:126-133` (kingdom recommendation panel includes private principality recommendations through the rollup), `controller.Recommendations.php:346-349` (`csvSafe` misses LF and full-width prefixes), and `DangerAudit::REDACTED_KEYS` as the write-side redaction list.

**H-03 Visibility suite** · Sonnet · ~350
- Files: `tests/Integration/Api/Security/VisibilityTest.php`.
- Cases: for each person-level schema (taken from `generated/schemas.v2.php`: any schema with a non-public property), call a route that returns it as anonymous key, stranger, self, home officer, foreign officer and admin; assert the property set equals the set the tier table predicts; assert canary strings planted in the fixture (username, email, given name, surname, note text, dues amount, dietary flags, suspension reason, session token, password salt) never appear in a body unless the tier allows that property; a restricted fixture player is never hidden (P2-03): person-level `key` routes answer 200 for them, and `given_name`, `surname` and `email` follow their named rules, so they are absent for an anonymous key and a signed-in stranger and present for self, home officer and admin; no body at any tier contains a waiver file URL; survey anonymity is consent-based (P2-26; the domain has no "anonymous survey" flag): on a fixture survey with the data gate off, and on `partial` and `anonymous` consent responses of a gated survey, no respondent identity (`player_id`, persona, identifying free text) appears at any tier, admin included, while a `full` consent response shows identity on `survey.manage` routes only and never in results.
- Accept: the suite enumerates schemas from the compiled file, so a new schema is covered automatically.

**H-04 Injection and validation fuzz suite** · Sonnet · ~300
- Files: `tests/Integration/Api/Security/InjectionTest.php`.
- Cases: for every string and date parameter of every route (path, query, body), send a fixed corpus (quote characters, comment markers, UNION fragments, backslashes, `%` and `_`, null bytes, 10 kB strings, invalid UTF-8, array-for-scalar, scalar-for-array); assert the status is 2xx, 400, 404 or 422 and never 5xx; assert no database error was recorded during the call (hook the query error collector in the test bootstrap); assert the response never contains `SQL`, `syntax` or a table prefix. Also: JSON nested past depth 32, duplicate keys, 65 KiB bodies, integers past 2^63 and path ids past 4294967295, negative and zero ids, Unicode look-alikes and combining characters in usernames and search text, `sort` values outside the enum; multipart uploads that are SVG, a polyglot (valid image header with appended script), a JPEG carrying GPS EXIF (stored copy has none), and a PDF without the `%PDF-` header.
- Accept: runs under five minutes; any 5xx is a failed build. Optional, recorded in the PR: one run of an OpenAPI-driven scanner (OWASP ZAP API scan, exact version at least 14 days old) against the local stack with a test key, findings triaged.

**H-05 Limits and lockout** · Sonnet · ~300
- Files: `tests/Integration/Api/Security/RateLimitTest.php`, `orkservice/Api/src/RateLimit/Limits.php` (tuning only).
- Cases: anonymous per-IP limit; per-key limit; per-IP sub-limit inside a publishable key; daily quota; cost classes (one cost-25 call consumes 25); login lockout and back-off per username and per IP, including that a correct password during lockout is still refused, that case, accent and trailing-space variants of a username share the bucket, and that addresses in one IPv6 /64 share the per-IP bucket; per-key and site-wide login-failure counters raise their alert; self-registration bucket; site-wide upstream caps and the report and explorer semaphores (`503 busy`); headers present; limiter store failure fails open and logs for ordinary buckets and fails closed (503) for login, self-registration and username availability; the failed-authentication bucket fails open (ruling I3).
- Accept: values match overview 6.4; a short table in the PR description records measured behaviour.

**H-06 Usage dashboards** · Sonnet · ~450
- Files: `orkui/template/revised-frontend/AdminApi_usage.tpl`, additions to `controller.AdminApi.php` (`usage`, `usageajax`) and `model.AdminApi.php`, link from `AdminApi_keys.tpl`.
- Must: overall view (calls, 4xx, 5xx, 429, latency buckets rendered as approximate p50/p95, v1 versus v2 split) for 24 hours, 7, 30 and 90 days; per-key view (same, plus top endpoints, last seen, last client label, daily quota use); per-endpoint table; all tables DataTables; charts follow the site's existing chart approach on admin pages and are legible in both themes; dates human-readable; no native dialogs; tooltips `data-tip`.
- Accept: dark-mode checklist walked; mobile width checked with the iframe harness; numbers reconcile with a direct `SELECT` on `ork_api_usage` for one key.

**H-07 Needs-attention panel** · Sonnet · ~250
- Files: section in `AdminApi_usage.tpl`, `ApiUsage::attention_items(): array` (new method, same class file; the only edit to `class.ApiUsage.php` in this phase).
- Rules: keys with a 5xx rate over 2% or a 4xx rate over 30% in 24 hours; keys within 10% of their daily quota; keys expiring within 14 days; keys unused for 90 days; keys with origin or IP denials; `acts_as_owner` keys whose owner lost authority or became restricted; acting-key requests still pending after 3 days (they lapse at 7); rotation grace periods ending within 48 hours; any `key.secret_in_browser` event (rotate that key); login-failure alerts per key and site-wide; actors with `authz.denied_burst` above 20 in an hour (possible id-walking or a compromised account); actors whose `request.read_sensitive` count in 24 hours is more than ten times their 30-day daily median; a paid upstream at 80% of its site-wide daily cap.
- Accept: each rule has a fixture-backed test.

**H-08 Performance pass** · **Opus** · ~300
- Do: measure kernel overhead (target under 10 ms beyond `startup.php`), route-table and schema-table load cost under opcache, the ten most-called operations at fixture scale and against the local mirror with `EXPLAIN` for every `ApiData*` query that orders or filters on an unindexed column; propose indexes as migrations only where a query scans more than 10,000 rows; confirm the route regex list stays under 2 ms for the last route.
- Output: findings and patches; any index migration is classified and noted for "deploy before code".

### Wave 4B

**H-09 Caching conformance** · Sonnet · ~250
- Files: `tests/Integration/Api/Security/CachingTest.php`.
- Cases: every route with `cache` set and policy `public` sends `public, max-age`, `ETag`, `Vary`; every route with `cache` and policy `key` sends `private, max-age` and never `public`; the same route with a Bearer token sends `private, no-store`; no route without `cache` is ever `public`; a tiered response is never served from a shared server-side cache entry (call as officer, then as anonymous, compare).

**H-10 Contract conformance** · Sonnet · ~300
- Files: `tests/Integration/Api/ContractConformanceTest.php`, `tests/Support/OpenApiResponseValidator.php` (validates a response body against the OpenAPI component schema, reusing the kernel validator in strict mode).
- Cases: every operation's success response and one error response validate against the published document; every documented example validates against its schema; every `x-ork-replaces` entry names a method that exists in the frozen v1 list (after V-06) or the current callable set.
- Codegen smoke (dev-only, no new runtime dependency; approved tooling, decision E4): `openapi-typescript` at the exact version pinned in `package.json` devDependencies by F-01 generates types from `openapi.v2.json` with no warnings, and `tsc --noEmit` compiles a ten-line client that calls `getPlayer`, `listPlayerAttendance` (following `links.next`) and `createPlayerNote`, and narrows on `Problem.code`. This catches what lint cannot: anonymous schemas, duplicated names, unusable envelopes. Record the command in `tools/api-spec/README.md`.

**H-15 Docs sweep and reader test** · **Opus** · ~300 · before H-11 and H-12 (user request 2026-12-02)
- With every route in place, re-walk the DOC-IA arrangement over the whole surface:
  - sections and tags still match the product;
  - no tag outside 5 to 25 operations without a reason;
  - the order inside each tag follows the workflow;
  - each tag description is an accurate workflow guide;
  - summaries and descriptions are consistent in voice and terms;
  - cross-links resolve;
  - the accepted-behaviour notes of the RT table appear in their routes' descriptions.
- Reader test: a fresh reviewer with no code access uses only the explorer to plan about ten real tasks and records where they got lost. Example tasks:
  - sign in and read your own profile;
  - record a park day's attendance;
  - grant an award from a recommendation;
  - plan an event with a schedule and staff;
  - publish a survey and read its results;
  - issue an acting key.
- Fix every friction point in the manifest or the descriptions.
- Accept: every reader-test task can be planned from the docs alone; the outline is shown to the user before merge.

**H-11 End-to-end browser tests** · Sonnet · ~350
- Files: `tests/e2e/api-admin-keys.spec.ts`, `tests/e2e/api-docs.spec.ts`.
- Files also: `tests/e2e/api-owner-keys.spec.ts`.
- Flows: admin issues a key, sees it once, edits scopes, rotates, suspends, revokes; a non-admin is redirected; admin requests an acting key for a test player and sees no key material, the player gets the notification, confirms on `Route=ApiKeyOwner` with their password, sees the key once, then revokes it; a wrong password leaves the request pending; explorer loads in light and dark for a logged-in player, lists the tags, Try-it on a public route succeeds, and the page and its spec redirect to login when logged out; the Resources dropdown shows the docs link logged in and not logged out; no third-party request on the key pages, the owner page and the explorer; legacy and migration pages render.
- Rules: run serially, dedicated test accounts only, through the worktree proxy on `127.0.0.1:19081` when run from a worktree.

**H-12 UI review** · Sonnet (three reviewers) · no code size target
- Run the `layers-review` and `mobile-review` skills and the dark-mode checklist over `AdminApi_keys.tpl`, `AdminApi_usage.tpl`, `ApiKeyOwner_index.tpl`, `ApiDocs_*.tpl` and the F-33 change to `default.theme`; fix every finding.

**H-13 Adversarial review** · **Opus** · after 4A and H-09 to H-12
- Run the `adversarial-review` skill against the merged API tier with the brief: bypass the boundary, read a field above your tier, act as another player, exhaust a cost endpoint, make a read write, find a route the matrix suites did not exercise. Fix all confirmed findings; add a regression test for each.

**H-14 Go-live gate** · **Opus** · serial, last
- Walk the final acceptance checklist below. Anything unchecked blocks general availability.

## 3. Final acceptance checklist

**Surface**
- [ ] Every catalog row exists in `routes.v2.php` with the catalogued scope and policy; no extra routes.
- [ ] `parity-report.md`: every v1 method with traffic has a successor or a "not ported" reason.
- [ ] Docs: every operation is placed by the navigation manifest (DOC-IA gate), and the H-15 reader test passed.

**Boundary**
- [ ] H-01, H-02, H-03, H-04, H-05, H-09, H-10 green.
- [ ] Every finding in `review-security.md` marked applied is present in the merged code, or re-opened with a reason.
- [ ] No handler reads identity or privilege from input (grep for the legacy field names in `orkservice/Api/src/V2`).
- [ ] No SQL under `orkservice/Api/`; no escape shim in `class.Api*.php`; every `Api*` public method has an underscore; whitelist unchanged (`BridgeIsolationTest`).
- [ ] All API files pass the PHP 8.1 syntax check.

**Keys and monitoring**
- [ ] Keys are hashed with the pepper; the full key appears nowhere in the database, logs or audit rows (search the test database after the e2e run).
- [ ] Rotation, suspension, revocation and expiry take effect within 60 seconds.
- [ ] Production pepper and cursor secret are set, at least 32 random bytes, and differ from every dev and staging value; the fail-closed check has been seen to refuse with a deliberately bad value on staging.
- [ ] Every active `acts_as_owner` key has `owner_confirmed_at` set, a non-empty IP list, an expiry within 365 days and no `admin:write`; no pending request is older than 7 days; no audit row, log line or admin-facing response contains acting-key material.
- [ ] Usage rows exist for 2xx, 4xx, 5xx and 429 responses; dashboards reconcile.

**Documentation**
- [ ] `build.php --check` clean; Redocly lint clean; CI workflow green on the integration branch, with GitHub Actions enabled and the `api.yml` jobs required on both `baltinerdist/ORK3-tobias` and `amtgard/ORK3` (U5).
- [ ] Explorer shows every tag; examples present; legacy and migration pages render (placeholders until Phase 5 are acceptable only if Phase 5 is scheduled before announcement).
- [ ] Explorer, `Route=ApiDocs/spec` and `GET /v2/openapi.json` refuse logged-out and token-less callers; both send `noindex` (U9). RapiDoc is the vendored 12.3.0 file and its SRI hash matches (U13).
- [ ] The shared-shell edits (F-33) are the only change under `template/default/`; the Resources link shows for logged-in players only; key pages, the owner confirmation page and the explorer load no third-party script.
- [ ] `agent-instructions/api-v2-standard.md` present; memory index line added.

**Operations**
- [ ] Migrations classified; drift check clean; "migration before code" noted for deploy.
- [ ] nginx location tested in a rebuilt image; edge runbook handed to the upstream `amtgard/ORK3` infrastructure maintainer (U12).
- [ ] **Origin ingress restricted to Cloudflare (or authenticated origin pulls on), confirmed in writing by the upstream `amtgard/ORK3` infrastructure maintainer.** Without it per-IP limits and login throttling can be bypassed; GA does not proceed.
- [ ] Incident runbook (F-25) delivered, including the development-dump scrub (decision E1) for whoever produces the dump.
- [ ] F-31 deployed to production in order (code, then migration); every `ork_session` row holds a 64-character digest; v1 login, `WhoAmI` and v2 Bearer authentication verified afterwards with a test account.
- [ ] Production constants documented: pepper, cursor secret, docs key, kill switch.
- [ ] Kill switch verified: `ORK_API_V2_ENABLED=0` returns 503 and v1 is unaffected.

**v1 unaffected**
- [ ] The existing unit and integration suites pass unchanged.
- [ ] Manual check of the five most-called v1 methods and the four JSONService endpoints against the mirror: byte-identical bodies before and after the branch (the Phase 5 characterization suite automates this later).

**Decisions recorded**
- [ ] Overview section 12 records U1 to U18 and E1 to E4 (2026-11-24), and N1 and N2 have been confirmed or changed by the maintainer.
- [ ] The v1 risk acceptance (U1) is on record in the overview header; it replaces the earlier publication gate and U1 block, so Phase 6 is not a GA condition.
- [ ] v1 deprecation configured for T0 (`ORK_API_V1_DEPRECATION_DATE`) with no `Sunset` header anywhere on v1 (U2).
