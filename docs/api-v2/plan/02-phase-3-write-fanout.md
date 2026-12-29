# Phase 3 — Write fan-out

> Paths here are those of this phase. Several per-owner routes were merged on 2026-12-27; `01-resource-catalog.md` ("One path for each owner type") holds the current ones.

Every mutation in the catalog. Uses the fan-out template in `02-phase-2-read-fanout.md` section 1, with the additions below.

- Integration branch: `api-v2/phase-3` off merged Phase 2.
- 29 tasks: **W-00** (write infrastructure, serial, merged before wave 3A; P3-01), then W-01 to W-27 in 4 waves, and **DOC-IA** (docs navigation, serial, after the wave 3A cleanup and before wave 3B; user request 2026-12-02). The model for each task is in its header and in section 2.1: 14 Opus, 14 Sonnet, three of the Sonnet tasks with an Opus diff review (P3-52). Opus review after each wave (section 4).
- Tasks are dispatched in sub-tasks of at most five routes each (Phase 2 template section 1.9): 69 sub-dispatches in total, listed in section 2.1.
- The test database is disposable: tests create and change real rows through the domain. They never send real email (leave the mail config empty in the test environment) and never run `DROP` or `TRUNCATE`.
- External calls and files in tests (P3-19). The Google geocoder is called by `SetParkDetails` (address changed), `AddParkDay`/`EditParkDay` (alternate location), `CreateEventDetails` (always), `SetEventDetails` (address present) and `ReconcilePastAttendance`, and `config.test.php` has empty keys: tests use address-free fixtures, and the one test per family that must cross a geocoding path asserts only that the write succeeded and the warning did not reach the response. Only `IdpIntegration::BeginClaimOrkMail` sends real mail (W-24 tests never reach it). Every test that uploads removes the files it created in the `DIR_*` asset directories in `tearDown`, by fixture id.
- The pre-flight scan of 2026-12-01 amended this file; the list of rulings and where each landed is at the end ("Pre-flight amendments"). Rulings are cited as P3-NN, the user's decisions as U-P3-N; the scan is `.superpowers/sdd/04-phase-3-write-fanout/preflight.md`.

## 1. Additions to the template for write routes

1. **Delegate, do not re-implement.** A write handler validates, enforces policy, then calls the existing domain method with `Token => $ctx->token()` and ids from the validated path and body. Business rules stay in the domain.
   - **Actor-argument domains (P3-10).** Where the domain takes an actor **int** instead of a token, pass `$ctx->actorId()`: `Survey::*` writers, `SurveyResponse::submit/draftSave`, `SurveyCredit::*`, `QualTest::*`, `BonusCredit::*`, `Court::*`, `Notification::*`, `SaveDietaryPreferences`, `KingdomProfile::SetAwardRecsPublic`, `Player::CheckUsernameAvailable`. For the families that check nothing (Survey structure, QualTest, Court, Notification, dietary, `SetAwardRecsPublic`) the route's static policy is the whole authorization: those routes never use policy `domain`, and each PR quotes the policy that stands in for the missing check.
   - **Explicit allow-list (P3-12).** Every handler or wrapper builds the domain request key by key from validated input; it never forwards the body. The fetch-by-URL keys (`HeraldryUrl`, `ImageUrl`, `WaiverUrl`) are always `''` (overview 6.3: unrestricted curl and `file_get_contents`). These inputs are fixed server-side and never taken from a body: `Event::SetEvent` `KingdomId`/`ParkId`/`MundaneId`/`UnitId`; `Event::CreateEvent` `MundaneId`/`UnitId`; `BonusCredit::createCategory` `SourceType`/`SourceId`; `AddAwardRecommendation` `FromProfile`; `DeleteAwardRecommendation` `Granted`; `SetRsvp` `CoerceInvalidStatus`/`AllowToggleOff`; `UpdatePlayer` `DuesDate`, `Restricted`, `Active`; `AddMember`/`SetMember` `Active`; `CreatePlayer` `HasImage`; `MovePlayer` `Waivered`; `SetEventDetails` `Current` and `Heraldry*`; `Park::SetOfficer` `KingdomId`.
2. **Result shape is explicit.** Choose `DomainResult::nested`, `::flat` or `::raw` per call after reading the domain method. `Player::AddAward` and everything built on `add_player_award` is `flat`.
   - **One status vocabulary (P3-06).** A handler calls `orThrow()` only on a standard-vocabulary result. Every call into the four non-standard families (`Survey`/`SurveyResponse`/`SurveyCredit`/`BonusCredit`, where 1 is bad request and 3 is **not authorized**; `QualTest` raw returns; `Court` raw bool or id; the event family's nested success with flat errors) and every method that returns `null`, `[]`, `void` or `true` on success (`SetPlayerSuspension`, `Kingdom`/`Park::SetOfficer`/`VacateOfficer`, `AddParkDay`, `Player::RemoveAward`, `Kingdom::CreateAward`, `Award::CreateAward`, `SetAwardRecsPublic`, `Notification::*`, `SaveDietaryPreferences`) goes through the task's `ApiData*` write wrapper. The wrapper returns the standard flat shape (0; -1 → 404; 3 → 409 state conflict; 4 → 422; 5 → 403) and reads back what the website reads back (the post-state or the new id). Misleading codes are remapped there: `RemoveAuthorization` 3 for an unknown row → 404; `RemoveParkDay` 403 for not-found → 404; `MergeUnits` status 1 stays 500. Each PR lists the per-call map it used.
   - **PATCH over a full-replace method (P3-11).** `Player::UpdateAward`, `ReconcileAward`, `Unit::SetUnit`, `Event::SetEventDetails`, `EventPlanning::UpdateEventSchedule`, `CalendarItem::UpdateCalendarItem`, `Banner::UpdateBannerConfig`, `Attendance::SetAttendance` and `Kingdom::SetKingdomParkTitles` overwrite or blank absent keys. Each such PATCH calls one `ApiData<Family>::update_*` method that reads the row through a bound query, overlays only the sent keys (`null` clears a nullable field), calls the domain once and returns the standard status. Without `If-Match` the read-modify-write race is accepted and stated in the description.
3. **Status codes.** Create → 201 with `Location` and the created resource (re-read it; do not echo the request). Noun-named actions that create no addressable record (merges, moves, transfers, copies, batches, reconciliations, imports, resets) → 200 with the outcome (catalog section 0). Update → 200 with the resource. Delete, state-setting `PUT` with nothing to return → 204. Domain refusal because of state (already finalized, locked structure, retake cap) → 409 `conflict` with the domain's message as `detail`.
4. **Idempotency (P3-15).** Routes the catalog marks "Idempotency required" set `x-ork-idempotent: required`, and so do `POST /parks`, `POST …/qual-tests/{type}/questions/imports` and `POST /qual-open-attempts/{qual_open_attempt_id}/answers`. `optional` goes on every other create the domain does not dedupe: `POST …/schedule`; `POST /units`, `/calendar-items`, `/surveys` (and clone, pages, questions); `POST /courts`, court lines (walk-ons), court notes; milestones; kingdom awards; qual questions and sets. Upload routes never declare it in v2.0: they replace a singleton, so a retry is naturally idempotent (P3-02). For the schedule batch and copy, the domain's `BatchToken`/`RequestToken` is **derived**, never the raw header (the domain requires `^[A-Za-z0-9_-]{16,64}$` and stores it per occurrence): `substr(hash('sha256', key_id . ':' . actor_id . ':' . operation_id . ':' . Idempotency-Key), 0, 64)`.
5. **Concurrency (P3-16).** Routes the catalog marks `If-Match` set `x-ork-if-match: true`. The handler compares with `WriteSupport::ifMatch` against the stripped value. Where the domain takes a version it is passed through: court lines `"rv-<n>"` via `WriteSupport::parseRv` (honoured by `updateAward`, `setAwardStatus`, `stageAward`, `unstageAward`, `skipAward`), schedule items' `Seen` via `parseQuotedTime`. The domain's "changed elsewhere" refusal (`SCHEDULE_CHANGED_ELSEWHERE`, or `false` from a versioned court call) maps to 412 `stale_resource` after a re-read confirms the version moved. Where the domain takes no version (court line DELETE, schedule item DELETE) the wrapper reads the current version immediately before the call and answers 412 on a mismatch; the residual race is documented. Every mutated line or item in a response carries its new `etag`, re-read after the write. Notes, artisans, reorder, tracking and pass-to-local stay without `If-Match` (catalog).
6. **Actor fields (P3-10).** Any "by whom" input of the legacy method is filled from the Principal: `AddNote` `GivenBy`; `SetPlayerSuspension` `SuspendedById` (through `Player::InferSuspendedById` with the actor; `SuspendedAt` is server time); `QualTest` `saveQuestion` `CreatedBy` and `reportQuestion` `$player_id`; `Court` `createCourt` and `addNote` `created_by`; also `GivenById` when it means the actor, `RequestedBy`. `given_by_id` on an award is a real attribute and stays an input.
7. **Scope of ids.** A child id in a path must belong to its parent (`note_id` to `player_id`, `occ` to `event_id`, `line_id` to `court_id`, `park_day_id` to `park_id`, `authorization_id` to the scope in the path): check with `ApiFacts` (`*_scope` or `child_scope`) through a fact reference in the route's policy, and answer 404 otherwise. If a needed kind is missing from `child_scope`, stop and report (1.6); never resolve ownership in the handler. This also covers domains that authorize on the row's real scope but never check the path parent, or authorize on one id and write another (P3-13: `EditParkDay`/`RemoveParkDay`, `SetMember`/`RetireMember`, `RemoveAuthorization`, every court child write, `RemoveEventStaff`, `CreateAttendanceLink`, `CreateCalendarItem`, `createCourt`, the `CreateEvent` park branch, `ResetWaivers`, `TransferPark`). Where a domain takes both a park and a kingdom, the wrapper derives the kingdom from the park (`Exists::park`) and sends only that pair; a body naming both is 422.
8. **Audit (P3-18).** The kernel writes `request.write`. Exactly three DangerAudit rows are replicated, in the `ApiData` wrapper, with the website's call name, parameter keys, entity and prior/post shape, and only on success: grant add (the `Model_Authorization::audit` shape, `controller.KingdomAjax.php:703`), event staff add/update (`EventStaff::Add`/`Update`), event staff remove (`EventStaff::Remove`, only when `PriorState` is non-null). `RemoveAuthorization` audits itself: never audit a remove twice. DangerAudit takes its actor from `$_SESSION['is_authorized_mundane_id']`, which `IsAuthorized` sets during `BearerAuth`; each wrapper test asserts the row names the token actor (an acting key names the owner). No other DangerAudit is added.
9. **Extra tests per write route** (in addition to template 1.4): unauthorized actor of another kingdom → 403 and no fixture-owned row changed (scope every count to fixture ids; parallel worktrees share the sandbox database); replay with the same idempotency key → one row; stale `If-Match` → 412 and no change; unknown body property → 422; oversize upload → 413; wrong MIME (sniffed) → 415.
10. **Cache busting.** If the domain method busts caches, nothing more is needed. A handler never flushes memcached wholesale. No write route reuses a read route's `cached()` key: the kernel derives keys from the route's operation id, so a write that changes cached report data relies on TTL expiry (catalog section 0, `server cache N`). **No route a non-admin can reach may call a domain path that flushes memcached (P3-09):** the limiter, semaphores and result cache share that store (`KernelFactory.php:139`), so a flush resets every login throttle and rate bucket (`Kingdom::SetKingdomDetails` with `KingdomConfiguration`, `CreateKingdom`, `SetKingdomParent`, `RetireKingdom`/`RestoreKingdom`). Admin-only routes keep the domain flush, stated in their descriptions (H-02 RT-20).
11. **Canonical ids in bodies and paths (carry-over CO-2; rule J-10, catalog section 0).** Input schemas and path parameters use the same id names the Phase 2 reads emit: `survey_page_id`, `survey_question_id`, `survey_image_id`, `unit_member_id`, `bonus_credit_category_id`, `player_award_id`, `attendance_link_id`. A qualified reference keeps its qualifier (`show_if_question_id`, `welcome_image_id`, `recipient_id`, `given_by_id`). Never shorten (`page_id`, `member_id`, `category_id`).
12. **Acting keys (carry-over CO-5).** An `acts_as_owner` key gets a per-request session token from `begin_actor_session` (`BearerAuthenticator.php:110-117`), so `Token => $ctx->token()` works for domain writes, which then run as the owner; a Bearer sent together with an acting key is 400. Every write task adds one acting-key write per family and asserts owner attribution: the domain's "by whom" column holds the owner, and the `request.write` audit row names the owner as actor. Text that says an acting key "needs a Bearer" is stale (wave 2A E-3, wave 2C M-9).
13. **Operation ids, tags and annotations.** `/me/...` operations use `My` (J-9: PUT `/me/email` → `setMyEmail`, notification writes → `…MyNotification…`). Tag and position in the docs come from the navigation manifest (DOC-IA, which replaces the path-root rule J-4 from wave 3B on): each task adds every operation it creates to `tools/api-spec/nav/<tag>.php` at its place in the workflow order, and the build fails on an operation that is not placed. `OpenApi.php` belongs to W-00 (P3-07), which declares every tag and tag rule Phase 3 needs; no family task edits it. `x-ork-person-level` only on `key`-policy routes (J-4, lint OP-16); a write route never carries it.
14. **Fact-derived subjects and the G-05 status (carry-over CO-4).** A policy whose subject comes from a **parentless fact** (the id is resolved to its owner and nothing in the path names that owner: `qual_question`, `qual_set`, `qual_attempt`, `qual_open_attempt`, an `attendance` row, a survey page, question or image) answers **404** on any refusal. A **plain path reference** to the owning row (`survey.manage(path.survey_id)`, `court.manage(path.court_id)`) answers **403** to a refused caller for an existing row and 404 for an unknown one. A child id under a valid parent path that belongs to another parent is 404 (item 7). Each task entry below that is affected states its family's statuses, and H-02 asserts them. The same 404 applies, and is accepted, where a write policy derives its subject through a parentless fact on a **public** row (P3-21): `PUT /players/{id}/suspension`, `POST /players/{id}/moves`, `PUT /parks/{id}/active`, `POST /recommendations/cluster-resolutions` (H-02 RT-27). Where a policy that resolves internally gives the same rule, prefer it (`player.officer` keeps 403).
15. **The draft rule on writes (P3-04, P2-28).** After W-00, `event(...)` policies and `attendance.scope` on an event answer 404, not 403, to a refused caller for a draft they may not see (`EventDraftRule`, the same rule as `EventCapPolicy`). Handler-level parts: the self RSVP routes check `EventVisibility::visibleOccurrence` and answer 404; `POST /events` with `copy_from` requires the source to be visible to the actor (404). Attendance at a draft occurrence stays allowed for staff, because the policy allows them.
16. **Read-back after a write (P3-14).** The 201 and 200 bodies reuse the Phase 2 mapper and are presented with the same `Subject` as the matching GET (J-5), so tiers are identical. Where that mapper is `private static` in a Phase 2 resource, the task that first needs it moves it **verbatim** into `API/V2/Support/<Family>Mapping.php` and makes the Phase 2 handler call it; the Phase 2 tests stay unchanged and green. That is the only edit allowed to a Phase 2 resource, and its owner is named in the task entry (section 1.1). Never copy a mapper (J-7). The read-back never goes through `Context::cached()` and never reads a GhettoCache'd domain getter the write did not bust: use a bound `ApiData` reader, or a domain method that busts first.
17. **Writes do not inherit read-side looseness (P3-20).** The write gate is the **stricter** of the policy and the domain. Where the policy is looser than the domain (for example `PUT …/active`, where `SetPlayerActiveStatus` needs park **create** or kingdom edit), the domain's 403 is acceptable and stated in the description; where the domain is looser, the policy rules. The deliberate write-side exceptions are H-02 rows RT-20 to RT-28, and no other looseness is copied from a read. On write routes, authority that rests **only** on the global-admin grant needs `admin:write` among the key's scopes (P3-22, U-P3-2; W-00, RT-28).

### 1.1 Files a write task owns (P3-50)

The Phase 2 ownership rules (Phase 2 section 1.2) hold, with these Phase 3 terms:

- **Resources.** A write task always creates new `…WriteResource.php` files (the task entries name them). It never adds a handler to a Phase 2 resource file. A file over 400 lines is split as `<Family><Part>WriteResource.php`.
- **Phase 2 files.** The only edit allowed is the mapper extraction of item 16, by its owner: W-01 `Player` (and `PlayerNote` if touched); W-03 `PlayerAward`; W-04 the dues entry; W-06 the kingdom detail and award; W-07 `ParkDay` and park detail; W-09 `UnitMember` and unit; W-13 `CalendarItem`; W-25 `Notification`, if any write returns one.
- **`ApiData` ownership.** Appended methods conflict on merge, so each file has one owner per wave:

  | Wave | Owners |
  |---|---|
  | 3A | W-01 `ApiDataPlayers` · W-02 `ApiDataPlayerModeration` (new) · W-03 `ApiDataAwards` (new) · W-04 `ApiDataDues` (new) · W-05 `ApiDataAttendance` (new) · W-06 `ApiDataKingdoms` · W-07 `ApiDataParks` |
  | 3B | W-08 `ApiDataGrants` (new) · W-09 `ApiDataUnits` · W-10 `ApiDataEvents` · W-11 `ApiDataEventSchedule` (new) · W-12 `ApiDataEvents`, **after W-10 merges** · W-13 `ApiDataCalendar` · W-14 `ApiDataMedia` (new) |
  | 3C | W-15 `ApiDataRecommendations` (new) · W-16 then W-17 `ApiDataCourts` (new) · W-18 then W-19 `ApiDataSurveys` · W-20 `ApiDataQualTests` (new) · W-21 `ApiDataQualAttempts` (new) |
  | 3D | W-22 `ApiDataBonusCredits` · W-23 `ApiDataAccount` + `ApiDataGeocode` (new) · W-25 `ApiDataJobs` (new) · W-26 `ApiDataAwardCatalog` (new) |

- **`Support/*Mapping.php`** (event, court, survey, qual-test and attendance mappers already live there): edited only by the first task of the family (`EventMapping` W-10, `CourtMapping` W-16, `SurveyMapping` W-18, `QualTestMapping` W-20, `AttendanceMapping` W-05) and read-only to the rest.
- **`tests/Support`:** one new `<Task>WriteFixture.php` per task, never an edit to an existing fixture (P2-43). Counts are scoped to fixture ids.
- **W-00 and the orchestrator.** W-00 owns the kernel, policies, `ApiFacts`, `OpenApi.php`, `UploadReader` and `WriteSupport`. The one exception is W-21's `qual_open_attempt` fact kind (P3-44). The orchestrator owns the catalog and this plan.
- **Write helpers (P3-08)** come from `API/V2/Support/WriteSupport.php` (W-00): `exactlyOne`, `requireConfirm`, `ifMatch`, `parseRv`, `parseQuotedTime`, `fieldTiers`. Never a private copy.

## 2. Dependency graph (P3-51)

```
W-00 (.1 → .2, Opus review)                 serial, before 3A
3A  W-01 … W-07                               parallel
DOC-IA (Opus)                                 serial, after the 3A cleanup, before 3B
3B  W-08, W-09, W-10, W-13, W-14 parallel; W-11 and W-12 start when W-10 merges
3C  W-15, W-16, W-18, W-20 parallel; W-17 after W-16; W-19 after W-18; W-21 after W-20
3D  W-22 … W-26 parallel; W-27 last, serial
```

Within a wave, "after" means the later task branches once the earlier one is merged into the wave branch. Each wave branches after the previous wave's Opus review and cleanup merge, as in Phase 2. W-08 owns every grant route, so no other task waits for it. W-02's waiver upload uses W-00's `UploadReader`, so it does not wait for W-14.

### 2.1 Sub-dispatch plan (P3-52)

"Rows" counts operations after the pre-flight rulings and the user's decisions, with the five media entities counted separately. Each dispatch is at most five rows or about 400 changed lines (Phase 2 section 1.9). Sub-dispatches of one task run sequentially in its one worktree; tasks run in parallel within a wave. Model rule: Opus for auth, credential, account, money and identity writes.

| Task | Model | Rows | Dispatches | Split |
|---|---|---|---|---|
| W-00 | **Opus** (+Opus diff review) | 0 | 2 | .1 `UploadReader`, `Request` form fields, multipart idempotency hash, upload caps (P3-02, P3-03) · .2 event draft rule in `ScopeAuthorityPolicy`/`AttendanceScopePolicy`, fact additions, tags and `QualOpenAttemptId`, `WriteSupport`, geocode constant, admin-only write gate (P3-04, P3-05, P3-07, P3-08, P3-22 with U-P3-2) |
| W-01 | **Opus** | 8 | 3 | .1 `POST /players`, `PATCH /players/{id}` (+ `Player` mapper extraction, field tiers) · .2 `PUT credentials`, `PUT /me/email`, `PUT dietary-preferences` · .3 milestones POST/PATCH/DELETE |
| W-02 | **Opus** | 10 | 3 | .1 active, restriction, suspension, ban · .2 waiver (multipart or JSON), reconciled-credits, kingdom and park waiver-resets · .3 merges, moves |
| W-03 | **Opus** | 7 | 3 | .1 `ApiDataAwards` + `POST awards` (`grant_with_reconciliation`) · .2 PATCH, DELETE, revocation PUT/DELETE · .3 revocations (all, confirm), reconciliation PUT |
| W-04 | **Opus** | 2 | 1 | dues POST, revocation PUT (+ dues mapper) |
| W-05 | Sonnet | 7 | 2 | .1 `POST`/`PATCH`/`DELETE /attendance`, `PATCH /me/attendance/{id}` · .2 attendance-links POST/DELETE, by-token sign-ins |
| W-06 | Sonnet (+Opus diff review) | 12 | 3 | .1 `POST /kingdoms`, PATCH, parent, active · .2 configuration PATCH (`set_configuration`), park-titles PUT, recommendation-visibility PUT · .3 officers PUT/DELETE, kingdom awards POST/PATCH/DELETE |
| W-07 | Sonnet (+Opus diff review) | 10 | 3 | .1 `POST /parks`, PATCH (field tiers), active · .2 merges, transfers · .3 days POST/PATCH/DELETE, officers PUT/DELETE |
| W-08 | **Opus** | 14 | 3 | .1 `ApiDataGrants` + kingdom and park authorizations GET/POST/DELETE (one shared handler) · .2 event and unit authorizations GET/POST/DELETE · .3 `GET /admin/global-admins`, `GET /admin/permissions` (no global-admin POST/DELETE, U-P3-1) |
| W-09 | Sonnet (+Opus diff review) | 11 | 3 | .1 `POST /units`, PATCH, retirement PUT/DELETE, type · .2 members POST/PATCH/DELETE · .3 claims, owner, merges |
| W-10 | Sonnet | 8 | 2 | .1 `POST /events`, PATCH, DELETE, status · .2 occurrences POST/PATCH (`update_occurrence`)/DELETE, current |
| W-11 | Sonnet | 7 | 2 | .1 schedule POST/PATCH/DELETE (`If-Match`) · .2 batches, copies (derived tokens), staff POST/DELETE (audit) |
| W-12 | Sonnet | 5 | 1 | rsvps/me PUT/DELETE, rsvps/{player_id} DELETE, occurrence attendance POST, reconciliations POST |
| W-13 | Sonnet | 3 | 1 | calendar-items POST/PATCH/DELETE (+ mapper) |
| W-14 | Sonnet | 32 | 4 | .1 heraldry PUT ×5, DELETE ×5 (two shared handlers) + `ApiDataMedia` · .2 banner PUT ×5, PATCH ×5 · .3 banner DELETE ×5, copies ×5 · .4 player image PUT/DELETE |
| W-15 | **Opus** | 13 | 4 | .1 `POST /recommendations`, PATCH, DELETE, restore · .2 snooze PUT/DELETE, visibility, pass-to-local · .3 seconds POST/PATCH/DELETE · .4 batches, cluster-resolutions |
| W-16 | Sonnet | 17 | 4 | .1 `POST /courts`, PATCH, status, mode, printed · .2 presence, lines POST/PATCH/DELETE, line status · .3 lines order, tracking, artisans POST/DELETE · .4 notes POST/PATCH/DELETE |
| W-17 | **Opus** | 7 | 3 | .1 stage POST/DELETE, skip, pass-to-local · .2 staging/bulk, prepopulations · .3 finalize (`finalize_court`) |
| W-18 | Sonnet | 20 | 4 | .1 `POST /surveys`, PATCH, DELETE, clone, status · .2 responses DELETE (confirm), pages POST, pages/order, survey-pages PATCH/DELETE · .3 questions POST, questions/order, survey-questions PATCH/DELETE, duplicate · .4 moves, options PUT (`option_role`), images POST, survey-images DELETE, markdown previews |
| W-19 | **Opus** | 8 | 2 | .1 starts, draft PUT, responses POST, responses/mine GET and PUT · .2 credit PUT/DELETE, credit reconciliations |
| W-20 | Sonnet | 19 | 4 | .1 config PUT, managers PUT/DELETE, questions POST, qual-questions PATCH · .2 duplicate, questions/status, imports, stats-resets, library copies · .3 sets POST, qual-sets PATCH/DELETE, set questions PUT/DELETE · .4 publish, reports DELETE, retakes DELETE ×2 |
| W-21 | **Opus** | 4 | 2 | .1 migration + `ApiDataQualAttempts` + `qual_open_attempt` fact + attempts POST · .2 open-attempt answers, checks, question reports POST |
| W-22 | **Opus** | 11 | 3 | .1 write wrappers + categories POST, archive, restore · .2 adoptions PUT/DELETE, outside-setting PUT, granters POST/DELETE · .3 player bonus-credits POST, `/bonus-credits/{id}` PATCH/DELETE |
| W-23 | **Opus** | 5 | 2 | .1 usernames availability, geocode (`ApiDataGeocode`) · .2 park self-registration-links POST, `GET /self-registration-links/{link_token}`, registrations POST (self-audit) |
| W-24 | **Opus** | 2 | 1 | `/idp/claims`, `/idp/claims/verify` |
| W-25 | Sonnet | 3 | 2 | .1 notifications read POST, DELETE one, DELETE all · .2 the two jobs + `ApiDataJobs` |
| W-26 | Sonnet | 3 | 1 | `/awards` POST/PATCH/DELETE (`ApiDataAwardCatalog`, reference check) |
| W-27 | **Opus** | 0 | 1 | parity sweep and `parity-report.md` |
| **Total** | 14 Opus, 14 Sonnet (3 with Opus diff review) | **248** | **69** | |

Per wave: W-00 2 dispatches; 3A (W-01 to W-07) 18 dispatches, 56 rows; 3B (W-08 to W-14) 16 dispatches, 80 rows; 3C (W-15 to W-21) 23 dispatches, 88 rows; 3D (W-22 to W-27) 10 dispatches, 24 rows. The 248 rows are 238 writes and 10 reads the write tasks own (W-08's four grant lists, `GET /admin/global-admins` and `GET /admin/permissions`; W-19's `responses/mine`; W-23's three GETs).

## 3. Tasks

### Before wave 3A

**W-00 Write infrastructure** · **Opus** · ~600 · serial, before 3A (P3-01)
- Rows: none. Two dispatches, each with its own commit; an Opus diff review before merge into `api-v2/phase-3`. No 3A task branches until it is merged.
- Files: `orkservice/Api/src/Kernel/Request.php`, `Kernel/Middleware/Idempotency.php`; `src/V2/Support/UploadReader.php` and `src/V2/Support/WriteSupport.php` (new); `src/Policy/PolicySupport.php`, `Policy/Policies/ScopeAuthorityPolicy.php`, `Policy/Policies/AttendanceScopePolicy.php`, `Policy/PolicyEngine.php` (`lookup`); `system/lib/ork3/class.ApiFacts.php`; `src/V2/OpenApi.php`; `src/RateLimit/Limits.php`; `agent-instructions/api-v2-standard.md` section 4 and the helper table in `orkservice/Api/README.md`. Tests under `tests/Unit/Api`, integration only where facts touch the database. This is the one Phase 3 task allowed to edit the kernel, policies, `ApiFacts` and `OpenApi.php` (Phase 2 section 1.2); a family task that needs more stops and reports (1.6).
- **W-00.1 Uploads and kernel (P3-02, P3-03).** PHP 8.1 fills `$_FILES`/`$_POST` only for POST, and every upload in catalog sections 3 and 12 is a PUT.
  - `UploadReader` reads exactly one file part named `file` and, optionally, declared scalar fields: from `$_FILES`/`$_POST` on POST; on PUT and PATCH, from a strict, bounded RFC 7578 parser over `rawBody` (boundary from `Content-Type`, at most 8 parts, header lines at most 1 KiB, no nested multipart; duplicate names and undeclared parts are refused).
  - It sniffs the type with `finfo` on the bytes: SVG and anything other than JPEG, PNG, GIF or WebP is 415, except that the waiver route also admits a PDF whose bytes start `%PDF-`. It decodes with GD and re-encodes (PNG stays PNG, everything else becomes JPEG), which strips EXIF and GPS and defeats polyglots. It returns `['bytes','mime','base64','fields']`. A **validate-only** mode returns the original upload path instead of re-encoded bytes, for the survey image route (P3-41).
  - Caps, enforced on the input **and** on the re-encoded output (the domain limits are in base64 characters, so these are the decoded equivalents): heraldry 348,000 bytes; waiver (image or PDF) 348,000; player image 1,000,000; banner 1,048,576 (output JPEG or PNG only); survey image 2,000,000. A re-encoded output over the limit is 413 `payload_too_large` with detail "too large after re-encoding" and never reaches the domain. A file part PHP rejected (`UPLOAD_ERR_INI_SIZE` and the like) is 413. A route's `x-ork-max-body` is its cap plus 16 KiB.
  - `Request` gains the form fields from `$_POST` through one new readonly constructor argument defaulting to `[]`.
  - `Idempotency::requestHash` for multipart hashes the sorted field names and values plus the sha256 of each file's bytes (today `rawBody` is `''` on POST multipart, so every file hashes the same).
  - Tests include malformed boundaries, oversize parts and polyglot fuzz cases.
- **W-00.2 Policy, facts, spec and support (P3-04, P3-05, P3-07, P3-08, P3-22).**
  - Draft rule (P3-04): `ScopeAuthorityPolicy` for type `Event` only, and `AttendanceScopePolicy::eventScope`, answer `Decision::notFound()` on a denial when `!EventDraftRule::isPublished(status) && !EventDraftRule::draftVisibleTo(...)`, exactly `EventCapPolicy`'s rule.
  - Facts (P3-05): `line_id` added to `court_child_scope('artisan')`; a new kind `bonus_granter` (`kingdom_id`, `player_id`) with its `PolicyEngine::lookup` entry. The `role` on the `grant` fact that P3-05 also proposed is **not** added: its only consumer was `DELETE /admin/global-admins/{authorization_id}`, removed by U-P3-1. W-21 adds its own `qual_open_attempt` kind (P3-44).
  - `OpenApi.php` (P3-07, CO-6): delete the `Media` and `Account` tags; add `Usernames`, `Self-registration links` and `Geocode`; add the shared path parameter `QualOpenAttemptId` (`qual_open_attempt_id`). Tag rules for the new roots, which the family tasks follow: `/attendance` and `/attendance-links` → `Attendance`; `/survey-pages`, `/survey-questions`, `/survey-images`, `/survey-markdown-previews` → `Surveys`; `/bonus-credits` → `Bonus credits`; `/qual-open-attempts` → `Qualification tests`; `/awards` writes → `Reference`, like `GET /awards` (J-4). The linter does not reject an unused tag, so the three new tags can be declared before W-23 uses them.
  - `WriteSupport` (P3-08; static, no SQL): `exactlyOne(array $body, array $keys)` (422 `required`/`conflict` on the field, the M-7 pair rule); `requireConfirm(Request)` (`?confirm=true`, else 422 on `confirm`); `ifMatch(Request, string $currentEtag)` (412 `stale_resource`); `parseRv(string): ?int` for `"rv-<n>"`; `parseQuotedTime(string): ?string` for schedule items; `fieldTiers(array $body, array $tierMap, callable $holds)` (403 naming the first field above the caller's tier, for `x-ork-writable`). Also `Limits::GEOCODE_PER_ACTOR_DAY = 20`, and the standard line "write helpers come from `WriteSupport`; never a private copy" in `api-v2-standard.md` section 4 and the README helper table.
  - Admin-only authority on writes (P3-22; the user chose the default, U-P3-2): on non-GET routes, an allow that rests **only** on the global-admin grant requires `admin:write` among the key's effective scopes, else 403 `insufficient_scope`. Implemented once in `PolicySupport::gate`, which takes the request method and principal and, when the method is not GET and the key lacks `admin:write`, re-checks without the admin cascade. That needs either a gate variant without the admin short-circuit or a check that the actor holds a scoped grant; the PR reports which it used. An admin who also holds a real grant on that scope passes as before; reads are unchanged (P2-28, RT-13). `admin:write` is never on a publishable or acting key, so admin writes on officer routes need a secret key (overview 5.2). Tests: an admin with no scoped grant on a publishable key is refused a park write; the same admin with a secret `admin:write` key passes; an admin holding a park grant passes on a publishable key; GETs unchanged.
- Accept: no routes added; the full Phase 2 API suites still pass; `build.php --check` clean.

### Wave 3A

**W-01 Players write I (create, profile, credentials, milestones, dietary)** · **Opus** · ~450 · 3 dispatches
- Rows: section 3 `POST /players`, `PATCH /players/{id}`, `PUT /players/{id}/credentials`, milestones writes, `PUT …/dietary-preferences`; section 2 `PUT /me/email`.
- Files: `PlayerWriteResource.php`; schemas `PlayerCreateInput`, `PlayerProfileInput`, `CredentialsInput`, `MilestoneInput`, `DietaryPreferencesInput`; `ApiDataPlayers` (owner in 3A); moves `PlayersResource::mapPlayer` (and the `PlayerNote` mapper if touched) to `Support/PlayerMapping.php` (P3-14).
- Special: `UpdatePlayer` is one large method; the handler builds its request from an explicit per-route allow-list of fields and never forwards unknown keys. Profile fields carry `x-ork-writable`; the handler rejects a field above the actor's tier with 403 naming the field. Passwords: min 10 chars, never logged, never echoed; self-change requires `current_password` verified with `ApiDataAccount::verify_password` (never `Authorize`, which would create a session and can evict the player's devices); the credentials route uses the login throttle bucket; after a successful username or password change, every other session of that player is destroyed (`DestroySessionsForUser` with `KeepCurrent`), and an officer changing another player's password destroys all of that player's sessions. Dietary save passes `$ctx->actorId()` as the player id after the `self` policy, through the wrapper (the domain always returns `true`, P3-06). `PUT /me/email` is `setMyEmail` (J-9).
- Pre-flight (P3-23):
  - (a) PATCH allow-list with `x-ork-writable` (`WriteSupport::fieldTiers`): `self` (an admin also passes): persona, pronouns, the about and design keys, name display, `show_*`, `milestone_config`, fonts. `officer`: given name, surname, other name, email, `active`, `park_member_since`, `reeve_qualified(_until)`, `corpora_qualified(_until)`. Excluded: username, password, restricted, waiver, image, heraldry, dues. An above-tier field is 403 naming it, never silently ignored (the domain ignores design keys for officers).
  - (b) `ApiDataPlayers::update_profile` answers 5 (403) when the target is a global admin and the actor is not, before the domain can `die()` (`class.Player.php:2974-2976`); it busts `bustPlayerProfileCaches` and `bustRosterCachesForPlayer`, as `model.Player.php:164-170` does.
  - (c) `PUT /credentials`: self sends `current_password`, verified with `verify_password` and counted in the `login_user` bucket of the target's username. A `username` change without `password` passes the verified current password (self) or requires `password` (officer, else 422), so the hash is always re-salted (otherwise the account locks out, `:3133-3142`). Afterwards `DestroySessionsForUser` with `KeepCurrent` for self, all sessions for an officer change.
  - (d) `POST /players`: `password` required, at least 10 characters; `email` is `format: email`; `waivered` and `active` allowed (policy `park(create)`); username minimum 4 with collision suffixing, and the response re-reads the final username (officer tier); no media in the body; `Restricted` and `HasImage` never forwarded (P3-12).
- `PUT /me/email` (P3-24; the user chose the default, U-P3-3): the body requires `current_password`, verified as in (c) and counted in the same throttle bucket; the wrapper busts the profile caches. Officer edits of another player's email stay on `PATCH` (a).

**W-02 Players write II (moderation)** · **Opus** · ~400 · 3 dispatches
- Waiver PDFs (W-00.1 review): the reader validates only the `%PDF-` header and a trailing `%%EOF`; the bytes are stored unchanged and may carry active content. So: never return a waiver URL; any download route sends `Content-Type: application/pdf`, `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: sandbox`, only after an authority check; never pass a stored waiver path to a file function a `phar://` wrapper could reach. Record the same in Phase 4 S-10.
- Rows: `PUT …/active`, `/restriction`, `/suspension`, `/ban`, `/waiver`; `POST …/merges`, `…/moves`; `PUT …/classes/reconciled-credits`; `POST /kingdoms/{id}/waiver-resets`, `/parks/{id}/waiver-resets`.
- Files: `PlayerModerationResource.php`; input schemas; `ApiDataPlayerModeration` (new).
- Special: merge and move require both sides' authority (two policy entries with `all`); merge is idempotency-required and returns 409 when the source no longer exists. The waiver route passes `WaiverUrl` as `''`, re-encodes images through `UploadReader` (W-00), accepts PDF only when the bytes start with `%PDF-`, and returns only the `waivered` flag, never a file URL (overview 6.2; storage issue in Phase 6 S-10).
- Cache lag (Phase 2 gate, for awareness; no action): activity, restriction and suspension changes reach the `/reports/*` aggregates only when their server cache expires (up to 600 s; recap up to 900 s; State of Amtgard up to 1800 s). Say so in the route descriptions rather than busting report caches from a write.
- Pre-flight (P3-25):
  - (a) Suspension: the wrapper sets the actor through `InferSuspendedById` with `$ctx->actorId()` and `SuspendedAt` to server time, and maps the domain's `null` success to a re-read. The policy is `kingdom` via a player fact, so a refusal is 404 (P3-21).
  - (b) `ResetWaivers`: exactly one scope id per route (P3-13; the domain checks authority on the park and writes the kingdom), plus `?confirm=true` (P3-17). No roster cache bust (as the website); the description states the up-to-20-minute lag.
  - (c) Waiver `PUT`: multipart with `file` (sets waivered with the image or PDF, cap 348,000 bytes, P3-03), or JSON `{waivered: bool}` with no file; `true` without a file is allowed (the website's officer checkbox). `WaiverUrl` always `''`; the response is only `{waivered}`.
  - (d) Merge: `MergePlayer` moves the source's `ork_authorization` rows to the survivor and checks only the destination's scope, so the route answers 409 (detail "the source player holds authorization grants") when the source holds any grant, unless the actor is a global admin. **Stricter than the website.** No transaction (a ~30-table rewrite): accepted and stated in the description.
  - (e) Move: `Waivered` is reset to 0 as on the website (RT-26); the wrapper does the model's roster busts on both sides. The source park comes from the player fact, so a refusal is 404 (P3-21).
  - (f) Reconciled credits: class ids validated against `GET /reference/attendance-classes`; quantity 0 to 9999.
  - (g) Active: the domain needs park **create** or kingdom edit, stricter than the policy; its 403 stands (P3-20).

**W-03 Player awards** · **Opus** · ~400 · 3 dispatches
- Rows: section 3 award writes.
- Files: `PlayerAwardsWriteResource.php`; schemas `AwardGrantInput`, `AwardUpdateInput`, `AwardRevocationInput`, `AwardReconciliationInput`; `ApiDataAwards` (new); moves `PlayerRecordsResource::mapAward` to `Support/` (P3-14).
- Special (why Opus): the flat-status trap and cross-path double grants. Grant uses `DomainResult::flat`; when `recommendation_id` is supplied the handler calls the same court reconciliation and cluster-resolution sequence the website's grant action performs, by way of a new domain method `ApiDataAwards::grant_with_reconciliation(array $grant, int $actor_id, string $token): array` in `class.ApiDataAwards.php` so the orchestration is not in the transport tier. `kingdom_award_id` must belong to the recipient's kingdom family.
- Ids (CO-2): the path parameter is `{player_award_id}`, the name `PlayerAward`, `PlayerRevokedAward` and `PlayerAwardReconciliationRow` emit (CL-REN); `given_by_id` is a qualified attribute and stays an input.
- Pre-flight (P3-26):
  - (a) `AddAward` checks neither that `KingdomAwardId` exists nor its family, and has no duplicate guard: `ApiDataAwards` checks family and existence first (422 on `kingdom_award_id`); the grant reads `$r['AwardId']` from the flat result; idempotency required.
  - (b) `grant_with_reconciliation` runs the **whole** website sequence server-side in one call: (1) the advisory duplicate probe → `duplicate_warning`; (2) the note gate (`publishable_award_note`); (3) the grant; (4) `Court::reconcile_grant_for_recommendation` with `court_action` `leave`|`remove`; (5) `ResolveRecommendationCluster` for the recommendation's (recipient, kingdom award, rank), which the website runs as a second client POST. Step 4 and 5 failures are reported (`court_warning`, `cluster_warning`), never swallowed.
  - (c) `UpdateAward` is full-replace, so it gets item 2's merge. Its unauthorized branch calls the undefined `InvalidParamter` (`:4009`); the policy makes that branch unreachable, and the wrapper catches `\Error` as 500.
  - (d) `RemoveAward` returns `null` on success (P3-06).
  - (e) `ReconcileAward` gets the family check, and item 2's merge (it never writes the date).
  - (f) `RevokeAllAwards`: `?confirm=true` (P3-17); a player with no awards answers 200 `{revoked: 0}`, not the domain's 422.

**W-04 Dues** · **Opus** · ~250 · 1 dispatch
- Rows: `POST /players/{id}/dues`, `PUT …/dues/{dues_id}/revocation`. Files: `PlayerDuesWriteResource.php`; schemas; `ApiDataDues` (new); moves the dues-entry mapper to `Support/` (P3-14). Uses `Player::AddDues` and `RevokeDues` only (the `ork_dues` path). Cache lag (Phase 2 gate, for awareness): report figures that include dues (the `active-players` dues flag) lag a write by up to their 600 s server cache; `/reports/rosters/dues-paid` has no server cache and is current. State it in the description; never bust report caches from a write.
- Pre-flight (P3-27; money): `dues_from` is `format: date`, at most 1 year in the future; `terms` 1 to 24 (or `months` 1 to 60); `dues_for_life` allowed (website parity: any park EDIT officer); a missing kingdom `DuesPeriod` configuration is 409; `RevokeDues` on an already-revoked row is 409, never a second success that overwrites `revoked_by`; idempotency required.

**W-05 Attendance write** · ~450 · 2 dispatches
- Rows: section 9 writes.
- Files: `AttendanceWriteResource.php`; schemas `AttendanceInput`, `AttendanceLinkInput`, `SignInInput`; `ApiDataAttendance` (new); first editor of `Support/AttendanceMapping.php`.
- Special: `attendance.scope` reads the scope from the validated body (exactly one of `park_id`, `kingdom_id`, `occurrence_id`); for PATCH and DELETE the scope comes from `ApiFacts::attendance_scope`. Link tokens are 48 hex characters by schema, named `link_token` in paths and in the create response (never `token`, lint PA-03 and SC-03). `POST /attendance` is idempotency-required because mobile clients retry.
- Ids (CO-2): `DELETE /attendance-links/{attendance_link_id}` and the link create response use `attendance_link_id`, as `AttendanceLink` emits (CL-REN). Attendance rows (`/attendance/{attendance_id}`) are parentless facts: a refused caller gets 404 (CO-4, item 14).
- Pre-flight (P3-36, P3-13):
  - `POST /attendance`: policy `attendance.scope` with `occurrence: body.occurrence_id, park: body.park_id, kingdom: body.kingdom_id` (the first present wins), then the handler rejects more than one with `exactlyOne`, so only the authorized scope reaches the domain. `class_id` must be in the reference list; `credits` greater than 0 and at most 99.99; the date not in the future; the attendee exists (`Exists::player` → 422 on the field) and is not a Legend; `note` at most 20 characters, `persona` at most 200; `ReactivateInactive=true` (website parity).
  - `PATCH /attendance/{id}` is item 2's merge; only `class_id`, `credits` and `date` are writable (the player cannot be reassigned).
  - `POST /attendance-links`: the event form needs `occurrence_id`, and the policy `event.cap(event, occurrence, attendance)` proves the pair (the domain leaves it unchecked). The response names `link_token` (48 hex) and `attendance_link_id`. Credits greater than 10 are 422, not silently capped.
  - `DELETE /attendance-links/{id}` is a revoke: 204, idempotent.
  - `PATCH /me/attendance/{id}` lets a player change the class on any of their own rows (RT-24).

**W-06 Kingdoms write** · Sonnet (+Opus diff review) · ~450 · 3 dispatches
- Rows: section 4 writes except authorizations and waiver-resets.
- Files: `KingdomsWriteResource.php`; schemas; `ApiDataKingdoms` (owner in 3A); moves the kingdom detail and award mappers (`KingdomsCatalogueResource::mapAwards`) to `Support/` (P3-14).
- Special: configuration PATCH accepts only documented key names (enum in the schema), each with its own value schema; values are stored in the existing JSON-quoted form; officer role is an enum; `PUT /active` maps to retire or restore.
- Naming trap (CO-8): the repo's `.gitignore` ignores `*config.php`, so a schema class named `…Config` silently never commits. Name schemas `…Configuration` or `…Switch` (`KingdomConfiguration`, R-17 `SurveyCreditSwitch`, R-18 `QualTestConfiguration`); `api-v2-standard.md` carries the warning.
- Pre-flight (P3-28, P3-09):
  - (a) Configuration PATCH writes through `ApiDataKingdoms::set_configuration(int $kingdom_id, array $key_values, int $actor)`: a per-key `Common::update_config` (or add) scoped by kingdom and key, the `Common::audit_config` row, and a bust of only that kingdom's keys; never the domain path that flushes memcached. Writable keys: `AveragePeriod` `{type: month|week, period: 1..52}`, `AttendanceWeeklyMinimum`/`DailyMinimum`/`CreditMinimum`, `MonthlyCreditMaximum`, `DuesPeriod`, `DuesAmount`, `KingdomDuesTake`, `AtlasColor` (`^[0-9a-fA-F]{6}$`), the `0`|`1` flags (`AwardRecsPublic`, `IncludePrincipalityInStatistics`, `CountOnlineAttendance`, `QualTestReeveEnabled`, `QualTestCorporaEnabled`) and `OrgUnitTerm` (only if the key exists at dispatch: no code on `bd3f095ac` reads it; otherwise drop it and report). `AccountPointers` (the treasury map) and any key outside the enum are never writable. Values stored JSON-quoted (`"1"`); rows addressed by key (the Phase 2 GET emits no `configuration_id`). `PATCH /kingdoms/{id}` never passes `KingdomConfiguration`.
  - (b) Officer seats: `SetOfficer` for Monarch, Regent or Prime Minister moves the seat's **create** grant to the new holder, so `PUT`/`DELETE /kingdoms/{id}/officers/{role}` use `kingdom(create)`. **Stricter than the website.** The `[]` success is normalised (P3-06).
  - (c) `PUT /recommendation-visibility` goes through a wrapper that busts only that kingdom's recommendation keys; `SetAwardRecsPublic` has no auth (the policy gates it, P3-10) and writes no audit.
  - (d) `DELETE /kingdoms/{id}/awards/{kingdom_award_id}` is 409 while any `ork_awards`, recommendation or `court_award` row references it (`Kingdom::RemoveAward` hard-deletes with no FK). **Stricter than the website.** `Kingdom::CreateAward` returns `null`, so the id is read back.
  - (e) `POST /kingdoms` replicates the controller's normalisation (`controller.Admin.php:2414-2445`): abbreviation `[A-Z0-9]` and unique; enums; defaults. `parent_kingdom_id` must exist and not itself be a principality. The admin-only routes (`POST /kingdoms`, `PUT …/parent`, `PUT …/active`) keep the domain's memcached flush, stated in their descriptions (RT-20).

**W-07 Parks write** · Sonnet (+Opus diff review) · ~400 · 3 dispatches
- Rows: section 5 writes except authorizations and waiver-resets. Files: `ParksWriteResource.php`; schemas; `ApiDataParks` (owner in 3A); moves the `ParkDay` and park detail mappers (`ParksResource::mapDay`) to `Support/` (P3-14). Merge and transfer are admin and idempotency-required.
- Pre-flight (P3-29, P3-13, P3-21):
  - (a) `POST /parks`: `CreatePark` is global-admin only, so the policy is `admin` with scope `admin:write`, like `POST /kingdoms`; idempotency required (P3-15). The kingdom exists, the title belongs to it, and the abbreviation is unique (`ParkProfile::abbreviation_taken`).
  - (b) `PATCH /parks/{id}`: name, abbreviation and title need kingdom edit, so `x-ork-writable: kingdom`; they answer 403 naming the field where the domain would ignore them silently. `KingdomId` is excluded; moves use `/transfers`. Address changes reach the geocoder (P3-19).
  - (c) `AddParkDay` returns `null`, so the new id is read back by a bound query on the inserted row's unique values. `EditParkDay`/`RemoveParkDay` use the `park_day` fact with a parent; `RemoveParkDay`'s 403-for-not-found is 404 (P3-06).
  - (d) `Park::SetOfficer` checks neither existence nor membership: the new officer must exist, must not be a Legend, and must have a home kingdom in the park's kingdom family (mildly stricter). The role is `park(create)` (as P3-28b); `KingdomId` is never forwarded.
  - (e) `TransferPark` ids are `(int)`; no transaction (accepted).
  - `PUT /parks/{id}/active` derives the kingdom from the park fact, so a refusal is 404 (P3-21).

### Before wave 3B

**DOC-IA Docs information architecture** · **Opus** · ~450 · serial, after the wave 3A cleanup, before wave 3B (user request 2026-12-02)
- Problem: tags follow the path root (J-4) and operations sort alphabetically by path inside a tag, so the explorer reads as rough groupings rather than product areas and workflows. `Players` alone will exceed 100 operations after Phase 3.
- Goal: the reference is arranged on purpose, by product section, then by workflow area, with operations in the order a client performs them. Every operation added later lands in its place.
- Mechanism (documentation stays generated from the code):
  - `tools/api-spec/nav/index.php` holds the ordered tag groups (product sections), each with its ordered tags. It is owned by the orchestrator.
  - `tools/api-spec/nav/<tag>.php` holds one tag: its name, a description written as a short workflow guide (the usual sequence of calls, with links to the operations), and the ordered list of its operation ids. It is owned by whichever task adds operations to that tag. One file per tag keeps parallel tasks out of each other's way.
  - `build.php` assigns each operation's tag from the manifest, emits `tags` in manifest order and `x-tagGroups` (RapiDoc 12.3 renders them), and emits `paths` in manifest order instead of alphabetically. Methods on one path appear in a fixed order, so the order is by path, then by method. The output stays deterministic.
  - Attribute-level `tags` are removed from the handlers in one mechanical sweep, and the linter rejects them from then on, so the manifest is the single source.
  - Gates: every operation is placed exactly once; the manifest names no unknown operation; every tag has a description and at least one operation; no tag is empty. A failure fails `build.php --check`.
  - `ApiDocs_index.tpl` keeps `sort-tags="false"` and sets `sort-endpoints-by="none"`, so the manifest order is what readers see.
- Arrangement rules:
  - Sections follow the product as people use it, for example: getting started (meta, sessions, your account, reference lookups); people; organisations (kingdoms, parks, units, officers and grants); events and calendar; attendance; awards and recognition (recommendations, courts, grants, bonus credits); surveys and qualification tests; reports and insights; administration; integrations.
  - Tags are workflow areas, not URL roots. Aim for 5 to 25 operations each, and split a large root such as players into profile, account, records, awards, and moderation.
  - Inside a tag, operations follow the workflow: find (list or search), read one, create, update, the lifecycle steps in their real order (for example suspend before lift), then delete. Sub-resources follow their parent, reads before writes.
  - Summaries are verb-first and consistent across tags.
- Deliverable before code: the proposed outline, meaning sections, tags with their operation counts, and the order inside the three largest tags. The orchestrator shows it to the user. It isn't a blocking question: the manifest can be revised cheaply at the Phase 4 sweep (H-15).
- Accept: every current operation is placed; the explorer shows the groups and the order in light and dark; `build.php --check` and the gates pass; the operation ids and paths are unchanged (only tags and order move), so the routing, contract and parity outputs are unchanged apart from tags.

### Wave 3B

**W-08 Authorization grants (shared)** · **Opus** · ~400 · 3 dispatches
- Rows: the `authorizations` routes of kingdoms, parks, events, units; `GET /admin/global-admins`; `GET /admin/permissions` (14 rows). Granting and revoking global admin is Admin UI only (U-P3-1): no `POST` or `DELETE /admin/global-admins` route exists (catalog section 20).
- Files: `AuthorizationGrantsResource.php` (one handler class registering routes for each scope type), schema `AuthorizationGrantInput` (reuses `AuthorizationGrant` from R-00); `class.ApiDataGrants.php` (`grant_list(string $type, int $id): array` with officer-tier fields only).
- Special (why Opus): privilege management. Role is an enum (`edit`, `create`) on every route; no API route accepts `admin` (P3-30a, U-P3-1). Adding uses `Authorization::AddAuthorization` with the session token so the domain's own check runs; removal goes through `RemoveAuthorization`. A caller can never grant a role above their own on that scope: test it.
- Pre-flight (P3-30, P3-18, P3-13):
  - (a) Without the role enum, a scoped create holder could mint a scoped `role=admin` row that no non-global-admin can remove. The grantee must exist and not be a Legend.
  - (b) DELETE uses the `grant` fact with the typed parent (`kingdom_id` under `/kingdoms/{kingdom_id}`, and so on). An officer-backed grant is 409 (the domain's "comes from an officer position"); `ProcessingError` for an unknown row is 404 (P3-06).
  - (c) Grant add writes the DangerAudit row in `ApiDataGrants` (item 8); `RemoveAuthorization` audits itself.
  - (d) Unit grants also add the grantee as a unit member, as `controller.Unit.php:139` does, inside `ApiDataGrants`.
  - (e) The GET lists use `ApiDataGrants::grant_list` only: never `Report::GetAuthorizations` (emits `UserName`, concatenates the id through the no-op escape) or `Park::GetParkAuthorizations` (broken: no `system` column).

**W-09 Units write** · Sonnet (+Opus diff review) · ~400 · 3 dispatches
- Rows: section 6 writes. Files: `UnitsWriteResource.php`; schemas; `ApiDataUnits` (owner in 3B); moves the `UnitMember` and unit mappers (`UnitsResource::mapMember`) to `Support/` (P3-14).
- Ids (CO-2): `PATCH/DELETE /units/{unit_id}/members/{unit_member_id}`; `UnitMember.unit_member_id` is the id clients read from `GET /units/{unit_id}/members` (renamed from `member_id` in the Phase 2 gate cleanup, U04-1). A member id of another unit under a valid unit path is 404.
- Special: `PUT /retirement` calls `RetireUnit` and `DELETE /retirement` calls `RestoreUnit`, nothing else. The unit award route is not ported: awards to a unit's members go through the player award route, which checks authority over the recipient.
- Pre-flight (P3-31):
  - (a) `POST /units` is policy `authenticated` (website parity: any signed-in player may create a household or company); the creator becomes manager; `Anonymous` is never forwarded; a Company creation that would displace the creator's existing company is 409. Idempotency optional (P3-15).
  - (b) Members: `POST` → `AddMember` with `Active` forced to `Active`; `PATCH` with `role`/`title` → `SetMember` with `Active` forced to the current value; `PATCH {active: false}` → `RetireMember` (strips the member's unit grant); `DELETE` → `RemoveMember` (hard delete). The `unit_member` fact with a parent covers the confused deputies (P3-13).
  - (c) `PUT /type` → `ConvertToHousehold`/`ConvertToCompany`, whose own auth uses the actor's kingdom; the policy `unit(create)` is the gate.
  - (d) `PUT /owner`: the target player must exist and not be a Legend (wrapper); the policy bypasses `TransferOwnership`'s confused-deputy branch; no transaction (accepted).
  - (e) `SetUnit` is full-replace (item 2's merge).
  - (f) A `MergeUnits` failure is status 1 → 500.

**W-10 Events write I** · ~450 · 2 dispatches
- Rows: `POST /events`, `PATCH`/`DELETE /events/{id}`, `PUT …/status`, occurrence create, patch, delete, `current`.
- Files: `EventsWriteResource.php`; schemas `EventInput`, `OccurrenceInput`, `FeeInput`, `LinkInput`; `ApiDataEvents` (owner in 3B until it merges; then W-12); first editor of `Support/EventMapping.php`.
- Special: owner scope is exactly one of `kingdom_id`, `park_id`, `unit_id`, or personal. Personal events set the owner to the actor; a body `owner_player_id` does not exist. Unit events need `unit(create)`. Link URLs: http, https or mailto by schema.
- **User decision 2026-12-02 (W-10 fix round 2):** individuals cannot create events. `POST /events` requires exactly one of `kingdom_id` or `park_id` (`kingdom(create)` or `park(create)`); personal and unit owners are removed (422), which also closes review I-2. A legacy event with neither owner answers 409 on `POST …/occurrences` and `POST …/attendance`; `copy_from` must be kingdom- or park-owned; `DELETE /events/{id}` also deletes the event's grants in one transaction.
- Pre-flight (P3-32, P3-04, P3-13):
  - (a) `POST /events`: a static policy cannot express the owner choice, so the policy is `authenticated` and the handler calls `Context::authorize` on the one chosen scope with a body reference: `kingdom(create)`, `park(create)` with the kingdom derived from the park, or `unit(create)`. Personal events set the owner to `$ctx->actorId()` (`CreateEvent`'s personal and unit branches have no auth). `copy_from` requires the source to be visible to the actor (404; `CreateEventWithCopy` never checks published).
  - (b) `PATCH /events/{id}` sends `Name` only to `SetEvent`.
  - (c) `DELETE /events/{id}`: the catalog's `event(create)` is stricter than the domain's edit, which is correct (website parity).
  - (d) Occurrence PATCH is `ApiDataEvents::update_occurrence`: item 2's merge; fees and links through `SetCalendarDetailFeesAndLinks` with `array_values()`, at most 20 each (the array keys are concatenated into SQL); type through `SetCalendarDetailEventType`; never `Current` and never `Heraldry*`.
  - (e) Occurrence `DELETE` is 409 while RSVPs exist (the domain would cascade-delete them).
  - (f) `PUT …/current` takes no body (the domain cannot unset `current`).
  - (g) URL fields are `format: uri` (http, https, mailto).
  - Drafts: the `event(...)` write policies answer 404 for a hidden draft (item 15). Occurrence create and address changes reach the geocoder (P3-19).

**W-11 Events write II (schedule, staff)** · ~450 · 2 dispatches · after W-10
- Rows: schedule item create, patch, delete, batches, copies; staff add and remove.
- Files: `EventScheduleWriteResource.php`, `EventStaffWriteResource.php`; schemas `ScheduleItemInput`, `ScheduleBatchInput`, `StaffInput`; `ApiDataEventSchedule` (new).
- Special: item PATCH and DELETE require `If-Match` (the item's modified time); batch size capped at the domain's `ScheduleBatchMaxOps`; meal items need the `feast` capability.
- Pre-flight (P3-33, P3-15, P3-16, P3-18):
  - Item PATCH is item 2's merge with `Seen` from `If-Match` (`parseQuotedTime`); item DELETE pre-reads the version (item 5).
  - `POST …/schedule` is idempotency `optional`; batch and copy tokens are derived (item 4); the batch cap is `EventPlanning::ScheduleBatchMaxOps()` (200) as `maxItems`.
  - Meal fields are silently dropped for schedule-only staff; the description says so.
  - Staff: DangerAudit add/update and remove (item 8). The `can_manage` flag can be granted by a `can_manage` staffer (website parity). An unknown or foreign `staff_id` is 404 through the `event_staff` fact (`RemoveEventStaff` answers Success for a foreign row).

**W-12 RSVPs, event attendance, reconciliation** · ~350 · 1 dispatch · after W-10
- Rows: `PUT`/`DELETE …/rsvps/me`, `DELETE …/rsvps/{player_id}`, `POST …/attendance`, `POST …/attendance/reconciliations`.
- Files: `EventRsvpWriteResource.php`; schemas; `ApiDataEvents` (after W-10 merges).
- Special: the self routes always act on the Principal; status is validated with `Event::IsAllowedRsvpStatus`.
- Pre-flight (P3-34, P3-04): self RSVP uses `EndDateGate: datetime`, status enum `going`|`interested` (no coercion, no toggle-off), and answers 404 for a draft the actor may not see (`EventVisibility::visibleOccurrence`). `POST …/attendance` replicates the controller and model through an `ApiData` method: the 24-hour "not yet open" window (`controller.EventAjax.php:167`), `ReactivateInactive=true`, `AtParkId` from the occurrence. `ReconcilePastAttendance` has no transaction and calls the geocoder (P3-19); accepted, idempotency required.

**W-13 Calendar items** · ~250 · 1 dispatch
- Rows: section 8 writes. Files: `CalendarItemsWriteResource.php`; schema `CalendarItemInput` (colour as `^#[0-9a-fA-F]{6}$`); `ApiDataCalendar`; moves the `CalendarItem` mapper from `CalendarResource` to `Support/` (P3-14).
- Pre-flight (P3-35, P3-13): `POST /calendar-items` uses policy `calendar_item.manage` with `park: body.park_id, kingdom: body.kingdom_id` (the same rule as `CalendarItem::canManage`), not `org`. Sending both is 422; the kingdom is derived from the park (the domain trusts the kingdom over the park). PATCH is item 2's merge. Idempotency optional.

**W-14 Media writes** · ~450 · 4 dispatches
- Rows: section 12 writes, as concrete per-entity routes (five per catalog row, one shared handler method per row). The `PUT /players/{id}/waiver` route is W-02's.
- Files: `MediaWriteResource.php`; schemas; `ApiDataMedia` (new). Uses `UploadReader` from W-00 (P3-02); does not edit it.
- Special: no URL input anywhere, and the legacy `*Url` request fields are always set to `''` when calling the domain; `UploadReader` re-encodes every image (EXIF and GPS stripped, polyglots defeated, SVG and non-image types 415) and enforces the caps (heraldry 348,000 bytes, banner 1,048,576, player image 1,000,000; P3-03); bytes are handed to the domain as the base64 field it expects.
- Tags (CO-6, ruling at the Phase 2 gate): tag by path root (J-4). Media writes live under the entity roots (`/players/{player_id}/heraldry`, `/parks/{park_id}/banner`, …), so they take the entity's tag (`Players`, `Parks`, `Kingdoms`, `Units`, `Events`), exactly as R-22's heraldry reads did. W-00 deletes the empty `Media` tag (P3-07).
- Pre-flight (P3-37):
  - (a) Player heraldry uses `Player::SetHeraldry`/`RemoveHeraldry`, which carry the media audit, not the bare `Heraldry::SetPlayerHeraldry`.
  - (b) The domain answers Success even when nothing was stored, so the wrapper re-reads `has_heraldry`.
  - (c) `ApiDataMedia::remove_player_heraldry_files(int $player_id): void` **and** `remove_player_image_files(int $player_id): void`, called after the domain remove: both legacy removers delete only `.jpg`.
  - (d) Banners: `SetBanner` stores raw bytes without re-encoding, so `UploadReader`'s re-encode is mandatory. PATCH is item 2's merge (`UpdateBannerConfig` turns a missing key into 0 or 50). The policy is the per-entity edit authority (catalog section 12), which matches `canEditBanner` for parks, kingdoms and units; for players it is `any[self, player.officer(edit)]` and for events `any[event(edit), event.cap(manage)]`. Copies: the policy is on the **target** (path), and `CopyBanner` checks the source itself.
  - (e) `SetImage` writes the audit even on failure: accepted.
  - Event heraldry and banner policies answer 404 for a hidden draft (item 15). Upload tests remove their files (P3-19).

### Wave 3C

**W-15 Recommendations write** · **Opus** · ~450 · 4 dispatches
- Rows: section 10 writes.
- Files: `RecommendationsWriteResource.php`; schemas `RecommendationInput`, `SecondInput`, `RecommendationBatchInput`, `ClusterResolutionInput`; `ApiDataRecommendations` (new).
- Special: the requested Monarchy Only level is capped by the domain; every per-id batch result reports `ok` or an error code; operations on a recommendation the actor cannot see return 404.
- Pre-flight (P3-38):
  - (a) Every `/{rec_id}` write first runs the same gate as `getRecommendation` (`RecommendationVisibility` plus the P2-13 private-kingdom gate) and answers 404; the domain's 4 for a hidden one would otherwise read as 422.
  - (b) Never `FromProfile`, never `Granted` (item 1). A recommendation's author or recipient may dismiss it (RT-23).
  - (c) `AddAwardRecommendation` returns no id, so the wrapper reads it back by (author, recipient, kingdom award, rank, live). The rank must not exceed the award's maximum, and the kingdom award must belong to the recipient's family (the domain checks neither).
  - (d) Cluster resolution: policy `any[kingdom({fact: player, id: body.player_id, field: kingdom_id}, create), park({fact: player, id: body.player_id, field: park_id}, create)]`, a 404 subject (item 14); `ResolveRecommendationCluster` checks no token itself.
  - (e) Batches: policy `court.scope` with the same scope pair as the route (controller parity); at most 1000 ids; per-id results.

**W-16 Courts write I (courts, lines, notes, artisans)** · ~450 · 4 dispatches
- Rows: section 11 writes except stage, unstage, skip, pass-to-local, bulk staging, prepopulation, finalize.
- Files: `CourtsWriteResource.php`, `CourtLinesWriteResource.php`; schemas; `class.ApiDataCourts.php` (new; `set_tracking_status(int $line_id, string $kind, int $status): bool`, `touch_presence(int $court_id, int $actor_id): array`); first editor of `Support/CourtMapping.php`.
- Special: line PATCH, DELETE and status require `If-Match: "rv-<n>"` (the value clients read from the line's `etag` property); notes, artisans, reorder and tracking do not (item 5); every line in a mutation response carries its new `etag`; `add` validates that the award belongs to the court's kingdom and that a referenced recommendation is usable (`canUseRecForLine`); citations drawn from hidden recommendations are rejected with 422 as the controller does today.
- Statuses (CO-4): writes on `/courts/{court_id}…` use the plain path reference `court.manage(path.court_id)`, so a refused caller gets **403** for an existing court and 404 for an unknown one; a line, note or artisan id that belongs to another court, under a valid court path, is **404**. Ids: `line_id`, `court_note_id`, `artisan_id` (catalog section 0).
- Pre-flight (P3-39, P3-10, P3-13, P3-16):
  - (a) One `ApiDataCourts` guard refuses with 409 every child write **and** status, mode and printed changes on a `complete` court (the domain lacks it on `updateAward`, `removeAward`, `setAwardStatus`, artisans, tracking, pass-to-local and prepopulation, and `updateCourtStatus` would reopen a completed court). `PUT /status` never accepts `complete`.
  - (b) `createCourt` derives the kingdom from the park and validates the occurrence against the kingdom; `created_by` is the actor. Idempotency optional for courts, lines (walk-ons) and notes.
  - (c) `PATCH` with a recorder: the recorder must be able to manage the court.
  - (d) Presence: `touch_presence` writes the same GhettoCache roster key the website uses (`CourtAjax.presence`, 45 s), so API and website managers see each other; it does not go through `orkui/model`.
  - (e) Tracking is set by value (`set_tracking_status`); the domain cycles `(n+1)%3`.
  - (f) The artisan fact carries `line_id` (W-00, P3-05), so an artisan of another line is 404.
  - (g) Line DELETE has no domain version: the wrapper pre-reads it (item 5).
  - `Court::*` checks no auth: `court.manage`/`court.scope` is the whole gate, quoted in the PR (item 1).

**W-17 Courts write II (staging and finalize)** · **Opus** · ~400 · 3 dispatches · after W-16
- Rows: stage, unstage, skip, pass-to-local, `staging/bulk`, `prepopulations`, `finalize`.
- Files: `CourtRunResource.php`; adds `finalize_court(int $court_id, int $actor_id, string $token, bool $skip_remaining): array` to `class.ApiDataCourts.php` (W-17 owns the file after W-16 merges).
- Special: finalize reproduces the controller's sequence (commit each staged line, resolve recommendation clusters, mark finalized) inside the domain class; it is idempotency-required and also safe to re-run without the key because each line is claimed atomically; the response lists every line with `ok`, `noop`, `duplicate` or `error`; `completed` is false when any line failed, and the HTTP status is still 200 because partial success is the documented outcome.
- Pre-flight (P3-40, P3-16):
  - (a) A line left `given` with no award id (a crash between `claimStagedForGrant` and `AddAward`; no transaction) is reported `error` with code `needs_review` on re-run, never re-granted automatically.
  - (b) `AddAward` authorizes on the recipient's **home park**, not the court: a recipient outside the actor's authority is a per-line `error` (website parity), stated in the description.
  - (c) Stage, unstage, skip, bulk and prepopulate require `published` and are 409 on `complete`.
  - (d) The cluster resolves after the loop and failures are reported (`cluster_warnings`).
  - Stage, unstage and skip pass `parseRv` to the domain (item 5).

**W-18 Surveys write I (definition)** · ~450 · 4 dispatches
- Rows: section 16 definition and structure writes, image upload, markdown preview.
- Files: `SurveysWriteResource.php`, `SurveyStructureWriteResource.php`; schemas; `ApiDataSurveys` (owner in 3C until it merges; then W-19); first editor of `Support/SurveyMapping.php`.
- Special: set the actor on the domain object (`setActor`) so activity rows are written; `survey.manage` resolves page, question and image ids to their survey; structure routes map the lock error to 409; status transitions map the domain's transition error to 409; `DELETE …/responses` requires `?confirm=true` unless `dry_run`.
- Ids (CO-2, J-10): paths `/survey-pages/{survey_page_id}`, `/survey-questions/{survey_question_id}`, `/survey-images/{survey_image_id}`; bodies use the same names (page order, question moves, `show_if` targets) and `bonus_credit_category_id` for the survey's credit category. Qualified references keep their prefix (`show_if_question_id`, `show_if_option_id`, `welcome_image_id`, `thanks_image_id`). Options are addressed by `{option_role}` (P3-41), so `option_id` has no path parameter. The reads were renamed to match in the Phase 2 gate cleanup (S17-1).
- Statuses (CO-4): routes on `/surveys/{survey_id}…` use the plain path reference `survey.manage(path.survey_id)`: a refused caller gets **403** for an existing survey, draft included, and 404 for an unknown id. Page, question and image ids resolve to their survey as parentless facts, so a write on another kingdom's page, question or image answers **404** on any refusal. Writes on a draft survey by a non-manager answer **403** (orchestrator ruling S17-3, 2026-12-01): a plain `path.survey_id` reference keeps 403 under G-05, matching `getSurveyCredit` and `?preview=true` today; only the id's existence is observable, never the title (recorded in H-02 row RT-15).
- Side effects (CO-8): `setActor` on every write, not only where activity rows are expected, because `SurveyReport::rows` and the export audit rows need the actor id (P2-37). `sweepEditKeys` keeps running on reads (accepted in Phase 2, P2-25).
- Pre-flight (P3-41):
  - (a) Structure writers check **no** authority: `survey.manage` through the page, question and image facts is the whole gate (item 1).
  - (b) `setActor($ctx->actorId())` before every call; `clearResults` and the credit methods call it themselves.
  - (c) Status 1 → 422 (with `Errors` mapped to `errors[]` on `validateDefinition`), 3 → 403; `LOCKED_ERROR` and transition errors → 409 (item 2).
  - (d) The option route's path parameter is `{option_role}` (`OptionRole`, enum `choice`|`row`|`column`); the catalog's `{role}` is the officer role.
  - (e) Cross-entity body references (the move's target `survey_page_id`, `show_if_question_id`, `show_if_option_id`, `welcome_image_id`, `thanks_image_id`, the order lists) are verified to belong to the same survey in `ApiDataSurveys` → 422 on the field (the domain skips unknown ids silently).
  - (f) Image upload: `imageAdd` requires `is_uploaded_file()` outside CLI, so the route is **POST** multipart and uses `UploadReader` in validate-only mode, passing the original `$_FILES` path; the domain sniffs and re-encodes. Cap 2,000,000 bytes (P3-03).
  - (g) Markdown preview: `authenticated`, body at most 64 KiB.
  - (h) A question retype commits before later field validation (`retypeQuestion`), so the wrapper validates every field before calling.
  - Idempotency optional on survey create, clone, pages and questions (item 4).

**W-19 Surveys write II (respondent, credit)** · **Opus** · ~400 · 2 dispatches · after W-18
- Rows: `POST …/starts`, `PUT …/draft`, `POST …/responses`, `GET …/responses/mine`, `PUT …/responses/mine`, credit routes.
- Files: `SurveyRespondResource.php`, `SurveyCreditResource.php`; schemas; `ApiDataSurveys` (after W-18 merges).
- Special: consent and anonymity are decided by the domain; the handler passes nothing identifying beyond the actor id; submit is idempotency-required; after a successful write call the model-equivalent cache bust the controller calls today (expose it through a domain method if it only exists in the UI model).
- `GET /surveys/{survey_id}/responses/mine` (carry-over CO-1, R-17 ruling): the respondent's own sent answers, for edit prefill, read through `SurveyResponse::editableResponse`; scope `surveys:respond`, policy `authenticated`, actor only (no player id input); operation id `getSurveyResponsesMine` or as the orchestrator confirms at dispatch. It exists because the Phase 2 definition GET is a pure read that never reads the edit-key column (`edit_answers_json`, P2-25) and therefore cannot prefill. Add the row to catalog section 16 (already listed there as W-19's).
- Ids (CO-2): answers are keyed by `survey_question_id` as the definition GET emits them; the credit routes take `bonus_credit_category_id`.
- Side effects (CO-8): submit is idempotency-required; `setActor` on every write; the credit GET is `surveys:read` (Phase 2 ruling) while credit writes stay `surveys:write`.
- Pre-flight (P3-42):
  - (a) `POST …/starts` has no domain method (the insert lives inside `definitionForRespondent`): add `ApiDataSurveys::record_start(int $survey_id, int $player_id)`, an `INSERT IGNORE` after the domain's `eligibility()`.
  - (b) Submit: `$uid` is the actor; `consent` is an enum mapped by the domain; `credit_notice_acknowledged: bool` (default false) is the website's client attestation, and the description states the domain grants credit only with full consent; `is_test` is not exposed; the duplicate guard is the domain's unique participation insert → 409.
  - (c) `PUT /responses/mine` is `submit()` on the edit path (`submitEdit`), 409 when not editable. `GET /responses/mine` is `editableResponse` (its sweep side effect is accepted, P2-25).
  - (d) Credit: the body pair `grantor_type`/`grantor_id`, both or neither (M-7); `reconcileAs` only, never the unbounded `reconcile()`.

**W-20 Qualification tests write I (manage)** · ~450 · 4 dispatches
- Rows: section 17 config, managers, questions, library copy, reports clear, stats reset, sets, retake resets.
- Files: `QualTestsManageResource.php`, `QualSetsResource.php`; schemas; `ApiDataQualTests` (new); first editor of `Support/QualTestMapping.php`.
- Special: kingdom for question, set and attempt ids comes from `ApiFacts::qual_scope`, never the request; library copy checks the source kingdom's sharing flag; import capped at 200.
- Statuses (CO-4): question, set and attempt ids are parentless facts, so every refusal on `/qual-questions/{qual_question_id}…`, `/qual-sets/{qual_set_id}…` and `/qual-attempts/{qual_attempt_id}…` is **404**; routes under `/kingdoms/{kingdom_id}/qual-tests/{type}/…` refuse with 403. Ids: `qual_question_id`, `qual_set_id`, `qual_attempt_id`.
- Naming (CO-8): the configuration input schema follows `QualTestConfiguration` (never `…Config`: `.gitignore` ignores `*config.php`).
- Pre-flight (P3-43):
  - (a) `QualTest` checks nothing: `qualtest.manage` through the question, set and attempt facts is the gate (it fixes the website's confused deputy on `getreports`/`clearreports`).
  - (b) Set membership: the question and the set must share kingdom **and** `test_type`, checked in `ApiDataQualTests` (the website checks only the kingdom).
  - (c) Library copy: the source kingdom shares; the question is `reeve`, `active` and in the source's **published** set (listing parity); `answer_mode` is preserved by a follow-up update (the copy methods drop it).
  - (d) Raw returns are mapped (item 2); `saveQuestion` 0 → 422 with the reason recomputed in the wrapper; `CreatedBy` is the actor.
  - (e) Import: at most 200, element types validated before the call (a non-string `AnswerText` raises a `TypeError`); idempotency required (P3-15).
  - (f) Retake reset for one player: the target's home kingdom must be in the test kingdom's family. Reset-all requires `?confirm=true` (P3-17).
  - Idempotency optional on question and set creates (item 4).

**W-21 Qualification tests write II (taking)** · **Opus** · ~400 · 2 dispatches · after W-20
- Rows (P3-44): `POST /kingdoms/{kingdom_id}/qual-tests/{type}/attempts`, `POST /qual-open-attempts/{qual_open_attempt_id}/answers`, `POST /qual-open-attempts/{qual_open_attempt_id}/checks`, `POST /qual-questions/{qid}/reports`.
- Files: `QualTakeResource.php`; `class.ApiDataQualAttempts.php` (new; `open_attempt(int $player_id, int $kingdom_id, string $type, array $question_ids): array`, `load_open_attempt(int $qual_open_attempt_id): ?array`, `close_attempt(...)`), plus a migration `…-api-v2-qual-open-attempts.sql` for a small `ork_qual_open_attempt` table (id, player, kingdom, type, question ids JSON, checks used, created, expires) with a manifest entry. Ownership exception: W-21 adds the `qual_open_attempt` fact kind (`player_id`, `kingdom_id`) to `ApiFacts` and `PolicyEngine::lookup`, because its table does not exist before this migration (P3-05, P3-44). W-00 declares the `QualOpenAttemptId` parameter.
- Special (why Opus): design-sensitive. An attempt binds the served question ids to the player; submit accepts answers only for those ids, consumes the retake atomically, scores, records, and syncs the qualification only when the player's home kingdom is in the test kingdom's family (closing the cross-kingdom flag issue); the check route works only inside an open attempt and within its budget.
- Statuses (CO-4): `/qual-open-attempts/{qual_open_attempt_id}/…` (policy `self({fact: qual_open_attempt, field: player_id})`) and `/qual-questions/{qual_question_id}/reports` are parentless facts: any refusal is 404.
- Pre-flight (P3-44): an open attempt is its own resource, because `GET /qual-attempts/{qual_attempt_id}` and the `qual_attempt` fact read `ork_qual_attempt`, written only at submit; one parameter must not name two id spaces.
  - `POST …/attempts` → 201 `QualOpenAttempt` `{qual_open_attempt_id, questions[], expires_at, checks_remaining}`, `Location: /qual-open-attempts/{id}`. `POST /qual-open-attempts/{id}/answers` → 201 with the completed `qual_attempt_id`, `Location: /qual-attempts/{id}`; idempotency required (P3-15).
  - One open attempt per (player, kingdom, type), enforced by a unique key; opening a new one expires the old. The kingdom's `QualTest*Enabled` flag is checked at open. Legends are refused.
  - Submit grades exactly the served ids and the full count (the website grades any non-empty subset).
  - The retake is consumed by a conditional upsert in `ApiDataQualAttempts` whose affected-row count decides (`tryConsumeRetake`'s `true` is unconditional).
  - The qualification sync happens only when the player's home kingdom is in the test kingdom's family.
  - Checks only when `ShowCorrectOnIncorrect` is on, within a budget equal to the question count.
  - `reportQuestion`'s player is the actor (item 6).
  - The migration is classified in `tools/ork-db/manifests/migration-classification.json5`, and the drift check runs alone.

### Wave 3D

**W-22 Bonus credits write** · **Opus** · ~400 · 3 dispatches
- Rows: section 18 writes. Files: `BonusCreditsWriteResource.php`; schemas; `ApiDataBonusCredits` write wrappers. Every call passes `$ctx->actorId()`; grant is idempotency-required.
- Wrappers (CO-7): the `ApiDataBonusCredits` read wrappers are the gates this task reuses. R19-1 and R19-2 landed before Phase 3 (commit `77a639f3c`), so this task is unblocked. Writes use the write predicates (`can_grant`, `can_appoint`, `can_define`), which are stricter; never a read predicate, so the read-side parity looseness (H-02 refusal-table rows RT-1 to RT-5) does not extend to writes.
- Ids (CO-2): `bonus_credit_category_id`, `bonus_credit_id`, `granter_id`. The granters GET is `credits:read`; POST and DELETE stay `credits:write` (catalog section 18).
- Pre-flight (P3-45):
  - (a) The wrappers call the domain with the actor (it checks `canDefine`, `canAppoint` and `canGrantFrom` itself) and normalise 1/3 (item 2).
  - (b) Never `SourceType`/`SourceId` (item 1).
  - (c) `createCategory` that restores an archived category of the same name answers **200** with `restored: true`; otherwise 201.
  - (d) Granter DELETE uses the `bonus_granter` fact (W-00) with `parent: path.kingdom_id`; the domain answers Status 0 for an unknown id.
  - (e) The host page is the pair `scope_type`/`scope_id`, both or neither (M-7); the R-19 `park_id`/`kingdom_id` form stays read-only.
  - (f) Grant idempotency required. Kept looseness: a grant from a park host to any player of the credit's kingdom family (RT-21), the once-only race (RT-22), and the giver editing or revoking indefinitely (RT-25).

**W-23 Account flows** · **Opus** · ~400 · 2 dispatches
- Rows: `GET /usernames/{username}/availability`, self-registration routes, `GET /geocode`. `POST /password-resets` is not built in v2.0 (decision U17, 2026-11-24: website only; a token-based reset is a future item): the legacy reset emails a short temporary password in a link and leaves sessions alive, and wrapping it would add a second way to trigger that flow.
- Files: `AccountFlowsResource.php`, `GeocodeResource.php`; schemas; `ApiDataAccount` (self-registration) and `ApiDataGeocode` (new).
- Keyless-write audit (CO-3): `POST /self-registration-links/{link_token}/registrations` has scope public and policy `link_token`, so it runs with no verified key and the kernel's `WriteAudit` (G-07: verified keys only) does not record it. The handler writes its own audit row (overview, `ork_api_audit`: "a future keyless write route must audit itself"): no body, no secrets, and the path token redacted the way `Request::redactedPath` does.
- Tags (CO-6, ruling at the Phase 2 gate): tag by path root (J-4), with no `Account` exception. `GET /usernames/{username}/availability`, `GET`/`POST /self-registration-links/{link_token}…` and `GET /geocode` each take the tag of their own root (`Usernames`, `Self-registration links`, `Geocode`), which W-00 declares in `OpenApi.php` (P3-07); `POST /parks/{park_id}/self-registration-links` is `Parks`. W-00 deletes the empty `Account` tag.
- Special: strict per-IP buckets (fail closed, overview 6.4); self-registration never returns a session and refuses a `client`-style label; geocode results cached by normalised address for 30 days in memcached, 20 per actor per day (`Limits::GEOCODE_PER_ACTOR_DAY`, W-00), and the site-wide `ORK_API_GEOCODE_DAILY_GLOBAL` cap counted on upstream calls only. When the future token-based reset is scheduled, it is a new task: 202 with the same body and a fixed minimum duration whatever happened, per-IP and per-account buckets, a single-use random token with a 30-minute expiry, and all sessions ended on completion.
- Pre-flight (P3-46):
  - (a) `SelfRegister` mints a live session and returns its token: `ApiDataAccount::self_register` calls it and immediately `DestroySession`s the minted token, so it never counts against the 6-session cap. The response is `{player_id, username, park_id, kingdom_id}`, with no token, so it is safe to store under idempotency.
  - (b) Persona and names at most 100 characters, with the profanity filter `UpdatePlayer` uses; password at least 10.
  - (c) Buckets: `registerGate` (5/hour per IP, fail closed) and `usernameAvailabilityGate`. Idempotency on this keyless route shares one anonymous namespace (key 0, actor 0): accepted, because the hash includes the path token and the body; the description says to use random keys.
  - (d) The self-audit row is written through `ApiAudit::write_event` with the redacted path, on every outcome after the policy.
  - (e) Geocode: `Map::Geocode` is broken and rate-limits per `REMOTE_ADDR`, so add `ApiDataGeocode::lookup(string $address)` over `Common::Geocode($address, '', '', '')`, cached by normalised address for 30 days. Order: per-actor `GEOCODE_PER_ACTOR_DAY` first, then `consumeUpstream('geocode')` on a cache miss only. The upstream is injectable for tests; no test calls Google.
  - (f) `POST /parks/{id}/self-registration-links` returns `link_token` (48 hex) and reuses another officer's live link, as the website does.

**W-24 IdP integration** · **Opus** · ~250 · 1 dispatch
- Rows: `/idp/claims`, `/idp/claims/verify`. Files: `IdpResource.php`; schemas. Requires a secret key with `idp:integration`; no actor.
- Tag (CO-6): the declared `IdP` tag matches the `/idp` root (J-4); keep it.
- Pre-flight (P3-47, P3-19): policy `key` with scope `idp:integration` (`PUBLISHABLE_FORBIDDEN` makes it secret-key only). `BeginClaimOrkMail` always answers **204** with an empty body for every player outcome, after a floor duration (no enumeration; W-24 deviation 1, ruled in `progress.md`: "claim answers 204"; this text said 202 before). `ValidateClaimOrkCode` takes `idp_user_id`, `player_id` and `code` from the IdP by design; the attempt cap is 8 per challenge. Tests never reach `Mail`: they cover refusals (bad nonce) and the `ValidateClaimOrkCode` path by seeding `ork_idp_mailbox_challenge` rows.

**W-25 Notifications writes and side-effect jobs** · ~350 · 2 dispatches
- Rows: section 2 notification writes.
- Files: `MeNotificationsWriteResource.php`; `bin/notify-unrecorded-courts.php` (runs the court reminder that used to fire on page load, once a day per scope), `bin/clear-expired-suspensions.php` (the sweep that used to run inside the roster read); `class.ApiDataJobs.php` for the job queries (new); moves `MeExtrasResource::mapNotification` to `Support/` only if a write returns a notification (P3-14).
- Special: the jobs are additive. The legacy read paths keep their side effects until Phase 6 or retirement, so behaviour for the website does not change.
- Operation ids (J-9): `/me/notifications…` writes use `My` (POST `/me/notifications/read` → `readMyNotifications` or as proposed in the PR; DELETE `/me/notifications/{notification_id}` → `deleteMyNotification`; DELETE `/me/notifications` → `deleteMyNotifications`).
- Pre-flight (P3-48): the `Notification` methods take the actor and return void: 204, with ownership through the `notification` fact. `bin/notify-unrecorded-courts.php` loops every kingdom with park 0 **and** every park (`Court::notifyUnrecordedCourts` covers one scope per call) and defines `UIR` in the CLI (the link is built from it). `bin/clear-expired-suspensions.php` calls `Player::_ClearSuspensions`. Each job has its own cron line in the F-25 runbook; the court reminder's line must set `HTTP_HOST=<public site host>` (e.g. `30 7 * * * www-data HTTP_HOST=ork.amtgard.com /usr/bin/php /var/www/ORK3/bin/notify-unrecorded-courts.php`), because the links it stores are built from it and the script refuses to run without it. Suspension sweep timing (wave 3D review minor 9, for the runbook beside the 00:10 line): v2 reads (W-24 `ApiDataIdp::standing`, any other fresh read of `suspended`) no longer sweep, so a suspension whose end date passed stays set for API-only readers until the next sweep; the sweep compares `suspended_until < CURDATE()` on the database clock (UTC) while cron runs on host time, so the window is under a day, and the website's roster load still sweeps sooner. Accepted; no code change (RT-42).

**W-26 Admin writes and award catalogue** · ~300 · 1 dispatch
- Rows: section 19 writes: `POST`/`PATCH`/`DELETE /awards[/{award_id}]`.
- Files: `AdminWriteResource.php`, `AwardCatalogWriteResource.php`; `class.ApiDataAwardCatalog.php` (new; `create_award`, `update_award`, `delete_award` with a reference check before delete).
- Special: `admin:write` is forbidden on acting keys (`ACTS_AS_OWNER_FORBIDDEN`), so no acting key can reach these routes; test that refusal instead of the acting-key write of item 12 (CO-5). It has no grant routes: `GET /admin/global-admins` is W-08's, and granting or revoking global admin is Admin UI only (U-P3-1, P3-49). Admin maintenance writes (table optimisation, log purge, weather cache refresh) are not in v2 (decision E2; catalog section 20), so this task has none.
- Pre-flight (P3-49): `Award::EditAward` fatals (`kingdomaward` never constructed) and `Award::RemoveAward` orphans every kingdom's rows, so `ApiDataAwardCatalog` does the writes; `delete_award` is 409 while any `kingdomaward` or `ork_awards` row references the award. `Award::CreateAward` returns `null`: read the id back (item 2). Tag `Reference` (P3-07).
- As built (W-26 and its two fix rounds): the delete guard also covers `court_award`, `recommendations` and custom titles (`awards.alias_award_id`); `createAward` is Idempotency required. Fix round 2 (wave 3D review): reserved names (`ApiDataAwardCatalog::RESERVED_NAMES`, the names the domain finds awards by) cannot be taken, and an award holding one keeps its name, peerage and office and cannot be deleted (409); `deprecated` is informational; `delete_award` and `ApiDataKingdoms::create_kingdom_award` share the `awardcatalog` named lock; lock contention is 503 `busy` with Retry-After (standard section 4).

**W-27 Mapping completeness and parity sweep** · **Opus** · serial, last
- Goal: every v1 method with traffic has a v2 successor or an explicit "not ported" entry.
- Do: query `ork_api_tally` for methods with any calls in the last 60 days; compare with `generated/v1-map.json` and catalog section 20; for each gap either add `x-ork-replaces` to the right operation, or add a row to section 20 with a reason, or raise a new endpoint proposal to the user.
- Output: `docs/api-v2/plan/parity-report.md` (counts only, no sensitive detail) and updated attributes.
- Accept: zero unexplained methods.

## 4. Opus wave review checklist (in addition to Phase 2 section 4)

1. No write route trusts an actor, viewer or privilege field from the body; actor-argument domains get `$ctx->actorId()` (P3-10); the PR lists the exact domain request keys it sends, and none is a fetch-by-URL key or a fixed flag of section 1 item 1 (P3-12).
2. Every route with a cross-tenant risk has the negative test and it asserts no row changed.
3. Flat versus nested status handling verified against the domain source for each call; `orThrow()` only on standard-vocabulary results, and the PR's per-call map matches the wrapper (P3-06).
4. Idempotency and `If-Match` markers match the catalog and section 1 items 4 and 5.
5. Destructive routes (merge, clear results, delete) are idempotency-required or confirm-gated and audited; the mass-destructive routes (waiver-resets, award revocations, retake reset-all, survey responses delete) require `?confirm=true` (P3-17).
6. Upload routes: size, MIME sniffing, no URL fetch; caps checked on the re-encoded output (P3-03).
7. No handler performs multi-step domain orchestration; such sequences live in an `ApiData*` method.
8. New migrations classified; drift check clean.
9. No route a non-admin can reach calls a domain path that flushes memcached (P3-09).
10. File ownership (section 1.1): no handler added to a Phase 2 resource, no copied mapper or private helper, no edit to W-00's files (P3-50).

## 5. Carry-overs from the Phase 2 gate (2026-12-01)

The wave 2C review (`.superpowers/sdd/03-phase-2-read-fanout/wave-2C-review.md`, part 4.2) listed eight carry-overs. Each is written into the template (section 1) or the task entries above:

| # | Carry-over | Where |
|---|---|---|
| CO-1 | `GET /surveys/{id}/responses/mine` for edit prefill (R-17 ruling; replaces the note that ended this file) | W-19 |
| CO-2 | Canonical ids in bodies and paths (J-10) | 1 item 11; W-03, W-05, W-09, W-18, W-19, W-22 |
| CO-3 | The keyless self-registration write audits itself | W-23 |
| CO-4 | G-05 status on fact-derived subjects (parentless fact 404, plain path reference 403) | 1 item 14; W-05, W-16, W-18, W-20, W-21; Phase 4 H-02 |
| CO-5 | Acting keys carry a session; one acting-key write per family; none reach `admin:write` | 1 item 12; W-26 |
| CO-6 | Tags: path root (J-4); `Media` and `Account` removed, `IdP` kept. **Superseded from wave 3B on by DOC-IA:** tag and order come from the navigation manifest, and the per-task tag notes below give way to it | W-00 (P3-07); W-14, W-23, W-24; DOC-IA |
| CO-7 | Bonus-credit read wrappers fixed and tested before W-22; writes use the write predicates | Done (`77a639f3c`); W-22 |
| CO-8 | Survey write side effects (`setActor`, idempotent submit) and the `*config.php` naming trap | W-06, W-18, W-19, W-20 |

## Pre-flight amendments (2026-12-01)

The pre-flight conflict scan (`.superpowers/sdd/04-phase-3-write-fanout/preflight.md`) proposed rulings P3-01 to P3-53 against the as-built Phase 2 (`bd3f095ac`); all were approved as proposed. The user decided its three open questions, each matching the default written into the rulings (U-P3-1 to U-P3-3). CAT is `01-resource-catalog.md`, OV `00-overview.md`, STD `04-standards.md` (W-00 copies the STD lines into `agent-instructions/api-v2-standard.md`), P4 `02-phase-4-hardening.md`. The scan numbered its new H-02 rows H-20 to H-28; they land as RT-20 to RT-28, the numbering P4 uses. Where each landed:

| Ruling | Applied in |
|---|---|
| P3-01 new task W-00 (write infrastructure), two dispatches and an Opus review, before 3A | header; 1.1; 2 graph and 2.1; new W-00 entry; W-14, W-23 lose their kernel and spec parts; OV 13 (counts) |
| P3-02 multipart on PUT, form fields, multipart idempotency hash, `UploadReader` moved from W-14 | W-00.1; 1 item 4; W-02, W-14, W-18 |
| P3-03 upload caps follow the domain's decoded limits | W-00.1; W-02, W-14, W-18; CAT 3 (waiver), 12 (heraldry 340 kB) |
| P3-04 draft rule on write policies | W-00.2; 1 item 15; W-10, W-12, W-14; P4 RT-14 (extended) |
| P3-05 fact additions (`line_id` on artisans, `bonus_granter`) | W-00.2; W-16, W-22. The `role` on the `grant` fact is not added: U-P3-1 removed its only consumer |
| P3-06 one status vocabulary at the handler boundary | 1 item 2; every task entry that names a wrapper; STD 4 |
| P3-07 `OpenApi.php` has one owner (W-00); tag rules for new roots | W-00.2; 1 item 13; W-14, W-23, W-26; 5 (CO-6 row) |
| P3-08 `WriteSupport` helpers, `GEOCODE_PER_ACTOR_DAY` | W-00.2; 1.1; W-23; STD 4 |
| P3-09 no memcached flush from a non-admin route | 1 item 10; W-06; 4 item 9; CAT 4 (configuration row); P4 RT-20 |
| P3-10 actor-argument domains; the policy as the only gate | 1 items 1 and 6; 4 item 1; W-16, W-18, W-20, W-25 |
| P3-11 PATCH over a full-replace method is read, merge, write in `ApiData*` | 1 item 2; W-03, W-05, W-09, W-10, W-11, W-13, W-14 |
| P3-12 explicit domain request allow-list | 1 item 1; 4 item 1; W-01, W-07, W-15, W-22 |
| P3-13 parent facts or server-derived scopes | 1 item 7; W-02, W-05, W-07, W-08, W-09, W-10, W-11, W-13, W-16 |
| P3-14 read-back reuses the Phase 2 mapper; owned extraction | 1 item 16; 1.1; W-01, W-03, W-04, W-06, W-07, W-09, W-13, W-25 |
| P3-15 idempotency per row; derived domain batch tokens | 1 item 4; W-07, W-09, W-11, W-13, W-16, W-18, W-20, W-21; CAT 5, 7, 17 |
| P3-16 `If-Match` mechanics | 1 item 5; W-11, W-16, W-17 |
| P3-17 `?confirm=true` on mass-destructive routes | W-02, W-03, W-20; 4 item 5; CAT 3, 4, 5, 17 |
| P3-18 the three DangerAudit rows | 1 item 8; W-08, W-11; CAT 4 (authorizations row) |
| P3-19 geocoder, email and asset files in tests | header; W-07, W-10, W-12, W-14, W-23, W-24 |
| P3-20 writes do not inherit read-side looseness | 1 item 17; W-02; P4 RT-20 to RT-28 |
| P3-21 404 on fact-derived subjects of public rows | 1 item 14; W-02, W-07, W-15; P4 RT-27 |
| P3-22 admin-only authority on writes needs `admin:write` | W-00.2; 1 item 17; OV 5.2; P4 RT-28 |
| P3-23 W-01 profile, create, credentials | W-01; CAT 3 (PATCH and POST rows) |
| P3-24 `PUT /me/email` requires `current_password` | W-01; CAT 2 |
| P3-25 W-02 moderation | W-02; CAT 3 (merge, waiver rows); P4 RT-26 |
| P3-26 W-03 awards | W-03; CAT 3 (revocations row) |
| P3-27 W-04 dues | W-04 |
| P3-28 W-06 kingdoms (configuration keys, seats `create`, award delete 409, create normalisation) | W-06; CAT 4 |
| P3-29 W-07 parks (`POST /parks` admin, field tiers, park days, seats) | W-07; CAT 5 |
| P3-30 W-08 grants (role enum, typed-parent DELETE, audit, unit membership, bound lists) | W-08; CAT 4 (authorizations row), 19 |
| P3-31 W-09 units (`POST /units` authenticated, member mapping) | W-09; CAT 6 |
| P3-32 W-10 events (`POST /events` policy, occurrence merge, RSVP 409) | W-10; CAT 7 |
| P3-33 W-11 schedule and staff | W-11; CAT 7 |
| P3-34 W-12 RSVPs and event attendance | W-12 |
| P3-35 W-13 calendar items policy `calendar_item.manage` | W-13; CAT 8 |
| P3-36 W-05 attendance | W-05; P4 RT-24 |
| P3-37 W-14 media (banner policy per entity, PNG removal) | W-14; CAT 12 |
| P3-38 W-15 recommendations | W-15; CAT 10 (cluster-resolutions row); P4 RT-23 |
| P3-39 W-16 courts | W-16 |
| P3-40 W-17 staging and finalize | W-17 |
| P3-41 W-18 survey definition and structure (`option_role`, validate-only image upload) | W-18; CAT 0, 16 |
| P3-42 W-19 respondent and credit | W-19 |
| P3-43 W-20 qual-test manage | W-20 |
| P3-44 W-21 open attempts as their own resource | W-21; W-00.2 (parameter); 1 item 14; 1.1 (fact exception); CAT 0, 17 |
| P3-45 W-22 bonus credits | W-22; P4 RT-21, RT-22, RT-25 |
| P3-46 W-23 account flows | W-23 |
| P3-47 W-24 IdP | W-24 |
| P3-48 W-25 notifications and jobs | W-25 |
| P3-49 W-26 admin writes; global-admin rows leave W-26 | W-26; CAT 19 |
| P3-50 file ownership | 1.1; 4 item 10; every task's Files line |
| P3-51 wave graph | 2 |
| P3-52 model tiers | header; 2.1; every task header |
| P3-53 catalog and plan edits before dispatch | CAT 0, 2, 3, 4, 5, 6, 7, 8, 10, 12, 16, 17, 19, 20; this file; 5 (OP-16 line deleted: the sweep shipped in CL-P2A, `bd3f095ac`); P4 H-02 |
| U-P3-1 (user decision) granting and revoking global admin is Admin UI only; the API keeps the read lists | W-08 (14 rows), W-26; 2.1 (248 rows); CAT 0 (parameter row), 19 (the remaining GET takes `admin:read`), 20; OV 5.2 |
| U-P3-2 (user decision) a write whose only authority is the global-admin grant needs a secret key with `admin:write` | W-00.2; 1 item 17; OV 5.2; P4 RT-28 |
| U-P3-3 (user decision) `PUT /me/email` requires `current_password` | W-01; CAT 2 |
| Ruled deviation (wave 3C review, Minor 12): W-19 fix round 1 changed the Phase 2 `SurveysRespondentResource::runner` beyond the verbatim mapper move that 1 item 16 and 4 item 10 allow: `runner.draft` is null unless the actor is a Bearer session, so an acting key never reads a respondent's edit draft. Correct and accepted | W-19 report (fix round 1, I-1) |
| Ruled deviation (wave 3D review, Minor 7): the W-25 review fix `b410725df` changed the domain method `Player::_ClearSuspensions` (`class.Player.php`) to take an optional id list so `ApiDataJobsTest` scopes its sweep. Safe: the `null` default keeps the website call unchanged, ids are `intval` and `> 0`, the underscore keeps it off the v1 bridge. Accepted | W-25 report (addendum) |
| Ruled change (CL-P3C item 1): the Phase 2 `getCourt` and `listCourtLines` read through `ApiDataCourts::court_agenda`, the read every court write ends with, so a line whose recommendation was dismissed or granted after it was added shows no reason or recommender, and no citation copied word for word from that reason while the line is not given | CL-P3C report |
