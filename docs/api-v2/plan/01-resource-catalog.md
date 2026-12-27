# ORK API v2 — Resource Catalog

Base path `/api/v2`. Paths in the tables omit the version: the OpenAPI path is `/v2` + the table path (`/players/{player_id}` is `/v2/players/{player_id}` in the spec, with `servers[0].url` = `https://ork.amtgard.com/api`). This file is the contract the fan-out tasks implement. A task may not add, rename or re-scope an endpoint without the orchestrator updating this file first.

## 0. How to read the tables

- **Scope**: the key scope the route requires (`-` means `public`, no key needed).
- **Policy**: evaluated by `PolicyEngine` before the handler. Vocabulary (defined in `02-phase-1-foundation.md` section 3.6):

| Policy | Meaning |
|---|---|
| `public` | no credentials required |
| `key` | any valid app key; no actor needed (person-level public data). A restricted player is never hidden (the website hides only the names and email): the route answers 200, and `given_name`, `surname` and `email` follow their named rules (Phase 2 ruling P2-03). A publishable key is extractable, so treat `key` data as public in exposure terms |
| `authenticated` | a valid actor |
| `self(p)` | actor is player `p`; `p` may be a fact reference such as `fact attendance.player_id` (the owner of the row in the path, resolved through `ApiFacts`; Phase 1 section 3.6) |
| `self_or_officer(p)` | actor is `p`, or has edit authority over `p`'s home park or kingdom, or is ORK admin |
| `player.officer(p, edit\|create)` | park-level authority of that role over `p`'s home park (cascades to kingdom and admin) |
| `park(id, role)` / `kingdom(id, role)` / `event(id, role)` / `unit(id, role)` | `AuthorizationGate::check` on that scope; role is `edit`, `create` or `admin` |
| `org(type, id, role)` | the same, for routes where the scope type is a parameter |
| `unit.officer(id)` | `HasUnitOfficerAuthority` |
| `event.cap(event, occurrence, cap)` | `EventPlanning::CanManageEventDetail` with cap `manage`, `attendance`, `schedule`, `feast`, `create` or `edit` |
| `attendance.scope` | authority over the park, kingdom or event named in the validated body (same rule as `AttendanceAuthority`) |
| `court.manage(court)` | `Court::canManage` on the court's own kingdom and park; child ids (line, note, artisan) are resolved to their court first |
| `court.scope(kingdom, park)` | `Court::canManage` on a scope, for list and create |
| `calendar_item.manage(item)` / `calendar_item.view(item)` | create authority on the item's park or kingdom / `CalendarItem::CanSee` |
| `survey.manage(survey)` | `Survey::canManage` on the row's own scope; child ids resolved to their survey first |
| `survey.create(scope)` / `survey.results(survey)` | `Survey::canCreate` / `Survey::resultsAccess` |
| `qualtest.manage(kingdom)` | `QualTest::canManage`; question, set and attempt ids resolved to their kingdom first |
| `qualtest.attempt(attempt)` | attempt owner or `qualtest.manage` |
| `domain` | actor required; the domain method receives the actor id and enforces its own rule (BonusCredit family, recommendation moderation). The handler must pass the Principal's actor, never a request value. Each `domain` route needs its own entry in H-02's refusal table and a cross-tenant negative test, and its PR quotes the domain check it relies on |
| `link_token` | possession of the capability token in the path |
| `admin` | global ORK admin |

- **Vis** (response visibility tiers used by the schema): `P` public, `A` authenticated, `S` self, `O` officer, `AD` admin. "P; O: x, y" means the object is public and fields x and y are officer tier.
- **Source**: domain method(s) the handler calls. "new query" means a new bound-parameter method in the family's `ApiData*` class, either because none exists or because the legacy one builds SQL from strings, has side effects, or is unbounded.
- `←` lists the v1 methods the operation replaces (becomes `x-ork-replaces`). One v1 method may be replaced by several operations (for example `Player/UpdatePlayer` by the profile PATCH and the waiver PUT); `v1-map.json` then maps it to the list.
- Unbounded collections are cursor-paginated (`pg`). A collection without `pg` must have a hard cap enforced by its query (state it in the description); if the domain method returns an uncapped list, that is a stop condition, not a silent `pg`. Cacheable public reads are marked `cache N` (seconds).
- **Cost and cache notation (as shipped, J-8).** A row without a cost is `x-ork-cost: 1`; `cost N` is the route's `x-ork-cost`. `cache N` is the HTTP `x-ork-cache` (seconds; only on `public`/`key` GETs, OP-09). `server cache N` is the handler's `Context::cached()` TTL: invisible to clients, keyed without the viewer, and always behind `authorize` (plan 1.2a); it never changes what a caller is charged. Phase 2 values in this file are copied from the compiled route table (`orkservice/Api/generated/routes.v2.php` at `000714804`) and the handlers; a later change to a cost or cache updates the row here first.
- Draft events, hidden recommendations and hidden calendar items return `404` to callers who may not see them.

**Operation ids** are camelCase, unique, stable once published, and derived mechanically from method and path so that parallel tasks cannot collide: verb + the PascalCase nouns of every non-parameter segment, singular where the segment is followed by an id parameter.

| Method and shape | Verb | Example |
|---|---|---|
| GET collection | `list` | GET `/kingdoms/{kingdom_id}/officers` → `listKingdomOfficers` |
| GET item or singleton | `get` | GET `/players/{player_id}` → `getPlayer`; GET `/me` → `getMe` |
| POST to a collection (creates) | `create` | POST `/courts/{court_id}/lines` → `createCourtLine` |
| PATCH | `update` | PATCH `/parks/{park_id}` → `updatePark` |
| PUT on a state or singleton sub-resource | `set` | PUT `/players/{player_id}/active` → `setPlayerActive` |
| DELETE | `delete` | DELETE `/players/{player_id}/notes/{note_id}` → `deletePlayerNote` |
| POST action segment | the action | POST `/courts/{court_id}/finalize` → `finalizeCourt` |

A segment containing a dot becomes PascalCase without the dot (GET `/recommendations/export.csv` → `getRecommendationsExportCsv`, GET `/qual-sets/{set_id}/export.txt` → `getQualSetExportTxt`); file exports use verb `get`, and keeping `Export` in the id is what makes the sensitive-read audit tag them (P2-37).

**`/me` operation ids use `My` (ruling J-9, Phase 2 gate).** The mechanical rule would give `Me` as a noun; every `/me/...` operation instead writes `My` in its place: GET `/me/surveys/available` → `listMySurveysAvailable`, GET `/me/notifications` → `listMyNotifications`, DELETE `/me/sessions` → `deleteMySessions`, POST `/me/authorization-checks` → `createMyAuthorizationCheck`, PUT `/me/email` → `setMyEmail`. Only GET `/me` itself stays `getMe`, and the session routes keep their Phase 1 ids (`deleteCurrentSession`, `rotateCurrentSession`). Phase 3 `/me` writes (W-01, W-25) follow it.

When the derivation is awkward the task proposes an id in its PR; the orchestrator's wave build fails on duplicates (lint OP-01), never silently renames.

**Path parameter names.** Every path parameter is a `$ref` to one shared component parameter declared in `OpenApi.php` (task F-16), so a name means exactly one thing across the API. The tables below use some shorthand; the canonical names are:

| Shorthand in tables | Canonical parameter | Notes |
|---|---|---|
| `{player_id}`, `{kingdom_id}`, `{park_id}`, `{unit_id}`, `{event_id}`, `{court_id}`, `{line_id}`, `{artisan_id}`, `{milestone_id}`, `{dues_id}`, `{park_day_id}`, `{kingdom_award_id}`, `{award_id}`, `{notification_id}`, `{granter_id}`, `{second_id}`, `{staff_id}` | unchanged | integer ids |
| `{occ}` | `occurrence_id` | `event_calendardetail_id` |
| `{rec_id}` | `recommendation_id` | |
| `{player_award_id}` | `player_award_id` | a row of `ork_awards` |
| `{note_id}` under `/players` | `note_id` | under `/courts` it is `court_note_id` |
| `{item_id}` under `…/schedule` | `schedule_item_id` | under `/calendar-items` it is `calendar_item_id` |
| `{member_id}` under `/units` | `unit_member_id` | |
| `{id}` / `{authorization_id}` under any `…/authorizations` | `authorization_id` | `/admin/global-admins` has no item route (U-P3-1) |
| `{attendance_id}` | `attendance_id` | integer id of an attendance (sign-in) row, under `/attendance` and `/me/attendance` |
| `{link_id}` | `attendance_link_id` | |
| `{token}` | `link_token` | `token` is a denied parameter name (lint PA-03); capability tokens are not credentials |
| `{id}` under `/surveys`, `{pid}`, `{qid}` under `/survey-questions`, `{iid}` | `survey_id`, `survey_page_id`, `survey_question_id`, `survey_image_id` | |
| `{qid}` under `/qual-questions` and `…/library`, `{set_id}`, `{attempt_id}` | `qual_question_id`, `qual_set_id`, `qual_attempt_id` | |
| `{open_attempt_id}` under `/qual-open-attempts` | `qual_open_attempt_id` | an `ork_qual_open_attempt` row (W-21); never a `qual_attempt_id` (P3-44) |
| `{id}` under `/bonus-credit-categories`, `{category_id}`, `{id}` under `/bonus-credits` | `bonus_credit_category_id`, `bonus_credit_category_id`, `bonus_credit_id` | |
| `{role}`, `{type}`, `{kind}`, `{section}`, `{series}` | unchanged | string enums declared on the shared parameter. `{role}` is the officer role |
| `{role}` under `/survey-questions/{qid}/options` | `option_role` | enum `choice`, `row`, `column` (`OptionRole`, P3-41) |
| `{slug}`, `{username}`, `{key_prefix}`, `{week_start}`, `{date}` | unchanged | pattern-bound strings (`{week_start}` and `{date}` are `format: date`) |

**Id properties in schemas use the canonical path-parameter name (ruling J-10, Phase 2 gate).** A schema's bare id property for a resource that has a path parameter carries that parameter's canonical name from the table above, never a shortened form, so a client sends back exactly the name it read: `survey_page_id` (not `page_id`), `survey_question_id` (not `question_id`), `survey_image_id` (not `image_id`), `bonus_credit_category_id` (not `category_id` or `bonus_category_id`), `unit_member_id` (not `member_id`), `player_award_id` (not `awards_id`), `attendance_link_id` (not `link_id`). A *qualified* id, one whose name says which role the referenced row plays, keeps its prefix and refers to that family's ids: `show_if_question_id`, `show_if_option_id`, `welcome_image_id`, `thanks_image_id`, `crosstab_question_id`, `recipient_id`, `supporter_id`. An id with no path parameter of its own (`option_id`, since survey options are addressed by `{option_role}`) keeps its plain name. Phase 3 input schemas (bodies and paths) use the same names (carry-over CO-2).

**Query parameter names** are shared too (as names; each operation declares its query parameters inline with bounds, since only `limit` and `cursor` are shared components, P2-06): date windows are always `from` and `to` (`format: date`), distances `distance_km`, coordinates `lat`/`lng`, id lists `ids` (comma-separated, `style: form, explode: false`, `maxItems` declared).

- **`kingdom_ids` (accepted deviation, R-17 and R-20).** Where a kingdom list is one filter among others on the same operation, the list is named `kingdom_ids` (same `form`/`explode: false`/`maxItems` rules): `getSurveyResults`, `listSurveyResponses`, `getSurveyExportCsv` (at most 50) and `getReportsStateOfAmtgard`. `ids` stays the name when the list is the operation's subject (`/units/activity`, `/occurrences/rsvp-counts`).
- **Three scope pairs, three meanings** (each a `*_type` enum plus a `*_id`; give both or neither):
  - `scope_type`/`scope_id`: the org being listed or acted on, checked by an `org(...)` policy or the domain (11 operations: attendance links, copy sources, deleted recommendations, the roster reports, bonus-credit categories and allowance, explorer registry and queries, and others).
  - `context_type`/`context_id`: the survey-results lens (`survey.results` returns which lens the caller may apply).
  - `grantor_type`/`grantor_id`: the org granting survey credit (`getSurveyCredit`; who acts, not what is listed).

**Action responses.** A noun-named action segment that does not create a retrievable record (`/merges`, `/moves`, `/transfers`, `/copies`, `/reconciliations`, `/imports`, `/waiver-resets`, `/stats-resets`, `/batches`, `/revocations`) answers `200` with the outcome (or `202` where stated), not `201`. `201` + `Location` is only for a new addressable resource.

---

## 1. Meta and reference — tasks F-24, R-01

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/` | - | public | API root: version, links to docs and spec. cache 300 |
| GET `/ping` | - | public | Liveness; no DB. `no-store` |
| GET `/openapi.json` | account | authenticated | The committed spec file, for any logged-in player (decision U9: a speed bump against drive-by scanning, not a security control; the spec is assumed public knowledge). ETag, never shared-cached, `X-Robots-Tag: noindex`. The explorer loads the same file through the session-gated `Route=ApiDocs/spec` |
| GET `/reference/attendance-classes` | - | public | `Attendance::GetClasses`. cache 3600. ← Attendance/GetClasses |
| GET `/reference/class-levels` | - | public | `ClassLevel` thresholds. cache 86400 |
| GET `/reference/pronouns` | - | public | new query (int-cast ids). cache 86400. ← Pronoun/GetPronounList |
| GET `/reference/pride-flags` | - | public | `pride_gradients.php`. cache 86400 |
| GET `/reference/schedule-categories` | - | public | `EventPlanning::ScheduleCategories`. cache 86400. ← EventPlanning/GetScheduleCategories |
| GET `/reference/voting-rules` | - | public | `VotingRules::allRules`. cache 3600. ← Report/GetVotingRules (the rule list) |
| GET `/reference/survey-question-types` | - | public | `SurveyTypes` catalogue. cache 3600 |
| GET `/awards` | - | public | Global award catalogue; new query (legacy list query is broken). cache 3600. ← Award/GetAwardList, Award/GetKnightAwardMap, Award/GetParagonAwardIds (filter on `peerage` `knight` / `paragon`; W-27) |

## 2. Sessions and the current player — tasks F-24, R-22, W-23, W-25

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| POST `/sessions` | account | key | cost 5. Body `username`, `password`, optional `client`. 201 `{token, expires_at, player_id}` with `Location: /api/v2/me/sessions/current` and `Cache-Control: no-store`. Generic failure. Login throttle. `Authorization::Authorize` credential branch. ← Authorization/Authorize |
| GET `/me` | account | authenticated | Player id, persona, home park and kingdom, session expiry, client label, key scopes. Never rotates. ← Authorization/WhoAmI |
| GET `/me/sessions` | account | authenticated | `ListSessionsForToken`. Vis S |
| POST `/me/sessions/current/rotate` | account | authenticated | `RotateSession`; returns the new token once |
| DELETE `/me/sessions/current` | account | authenticated | `DestroySession`. ← Authorization/DestroySession |
| DELETE `/me/sessions` | account | authenticated | `?except=current`; `DestroySessionsForUser` |
| GET `/me/authorizations` | account | authenticated | The actor's own grants. ← Authorization/GetAuthorizations (self use) |
| POST `/me/authorization-checks` | account | authenticated | Body `type`, `id`, `role`; actor from token only. ← AuthorizationGate/HasAuthority |
| PUT `/me/email` | account | authenticated | `Player::SaveOwnEmail`. Body requires `current_password`, verified with `ApiDataAccount::verify_password` and counted in the login throttle bucket, as the credentials route (P3-24, U-P3-3: the email is the password-reset target). Busts the profile caches |
| GET `/me/notifications` | account | authenticated | pg. `Notification::GetForUser`, `CountUnread` in `meta.unread`. Pure read |
| POST `/me/notifications/read` | account | authenticated | `MarkAllRead` (explicit, never on GET) |
| DELETE `/me/notifications/{notification_id}` | account | self over the `notification` fact (`player_id`); another player's notification is 404 | `Dismiss` (owner-filtered) |
| DELETE `/me/notifications` | account | authenticated | `DismissAll` |
| GET `/me/rsvps` | account | authenticated | `Event::GetUpcomingRsvps` for the actor. ← Event/GetUpcomingRsvps |
| GET `/me/attendance/last-class` | account | authenticated | `Attendance::GetPlayerLastClass` for the actor |
| GET `/me/dues-notice` | account | authenticated | `DuesNotice::classify` over `GetDuesStanding` |
| GET `/me/surveys/available` | surveys:respond | authenticated | `SurveyResponse::availableFor`. Operation id `listMySurveysAvailable` (J-9; shipped as `listMeSurveysAvailable` and renamed in the Phase 2 gate cleanup). Capped at 200, `meta.truncated` |
| ~~POST `/password-resets`~~ | - | - | **Not in v2.0** (decision U17, 2026-11-24; security review). The legacy reset is weak (short temporary password emailed inside a link, sessions left alive); clients send players to the website's reset page. A token-based reset can be added later as a new operation. Listed in section 20 |
| GET `/usernames/{username}/availability` | account | authenticated | `Player::CheckUsernameAvailable`. 30/hour per actor |
| POST `/idp/claims` | idp:integration | key (secret) | `IdpIntegration::BeginClaimOrkMail`. **204** with no body for every player outcome, after a fixed floor duration (no enumeration; W-24 deviation 1, ruled in `progress.md`) |
| POST `/idp/claims/verify` | idp:integration | key (secret) | `IdpIntegration::ValidateClaimOrkCode` |
| GET `/geocode` | account | authenticated | `?address=`. cost 25, 20/day per actor, cached. ← Map/Geocode |

## 3. Players — tasks F-28 (profile, attendance, notes), R-08, R-09, W-01 to W-04

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/players` | players:read | key | `?q=` (min 2 chars) `&scope=&kingdom_id=&park_id=&include_inactive=&include_legends=&include_suspended=`; limit ≤ 50, no cursor. `scope` is `global` (default), `kingdom_own|kingdom_exclude|kingdom_all` (needs `kingdom_id`; `kingdom_own` includes the principality family) or `park_own|park_exclude|park_all` (needs `park_id`). `include_legends` (any caller, default false) and `include_suspended` are separate from `include_inactive` (R-08 rulings). new query (`ApiDataSearch`, bound; `SearchService::ScopedPlayerSearch` matches names and usernames for anyone, P2-12). Persona-level output. Real-name and username matching only when the actor is officer or admin (an admin-wide match, outside any org the actor is officer of, needs the admin tier, so `admin:read` among the key's scopes; R-08 ruling); a restricted player never matches by real name otherwise. ← SearchService/Player, ScopedPlayerSearch, Search/Player |
| POST `/players` | players:write | park(body.park_id, create) | `Player::CreatePlayer`. Idempotency required. `password` required (≥ 10), `email` `format: email`, no media (P3-23d). ← Player/CreatePlayer |
| GET `/players/{player_id}` | players:read | key | `GetPlayer` + `GetPlayerProfileDetails`. Vis P: id, persona, home park and kingdom, active, the `suspended` flag (the website shows the badge logged out), `is_legend`, `legend_year`, pronouns, `park_member_since`, heraldry and image URLs, about fields. Rule `player.given_name` (given name) and `player.surname` (surname): officer, self or admin, or a logged-in viewer when the player opted in and is not restricted, each name on its own opt-in. Rule `player.email`: officer, self or admin, or a logged-in viewer when the player opted in to show their email and is neither restricted nor a Legend. Rule `player.self_or_officer`: other name, waiver flag, restricted, suspension start and reason. `suspended_until` is `public` (website parity: profile and roster show it to everyone; ruling J-5). Never: username to non-officers, password metadata, a waiver image URL (any tier). ← Player/GetPlayer |
| PATCH `/players/{player_id}` | players:write | self_or_officer | Profile fields. Each writable property declares `x-ork-writable: self\|officer\|admin`; a field above the actor's tier is 403. Not writable here: username, password, restricted, waiver, image, heraldry, dues (P3-23a). `UpdatePlayer` (profile path only) |
| PUT `/players/{player_id}/credentials` | players:write | self_or_officer | Username or password. Self must send `current_password`. Login throttle bucket |
| PUT `/players/{player_id}/active` | players:write | player.officer(edit) | `Report::SetPlayerActiveStatus` |
| PUT `/players/{player_id}/restriction` | players:write | player.officer(edit) | `SetRestriction` |
| PUT `/players/{player_id}/suspension` | players:write | kingdom(player's kingdom, edit) | `SetPlayerSuspension`; the suspending actor is the Principal |
| PUT `/players/{player_id}/ban` | admin:write | admin | `SetBan` |
| PUT `/players/{player_id}/waiver` | players:write | player.officer(edit) | `SetWaiver`. Multipart `file` (image or PDF, 340 kB) or JSON `{waivered: bool}` with no file; response `{waivered}` only (P3-25c) |
| POST `/players/{player_id}/merges` | players:write | admin, or officer of both players | Body `from_player_id`. Idempotency required. `MergePlayer`. 409 when the source holds authorization grants, unless the actor is a global admin (stricter than the website); no transaction (P3-25d) |
| POST `/players/{player_id}/moves` | players:write | park(source, create) **or** park(target, create) | Body `park_id`. `MovePlayer`. Either park is enough: user decision 2026-10-04 recorded in `MovePlayer` (the both-parks rule was dropped because almost no officers could use it); orchestrator ruling after W-02 |
| GET `/players/{player_id}/attendance` | attendance:read | key | pg. new query (keyset on date, id). Vis P: date, park, kingdom, event, class, credits, online. O: note, entered by, entry method. ← Player/AttendanceForPlayer, GetPlayerAttendanceList |
| GET `/players/{player_id}/awards` | players:read | key | pg. new query. Vis P incl. note (shown on the public profile). Revoked rows with a recipient (`mundane_id > 0`) are listed, as on the website (R-09 ruling); revocation detail is on `/awards/revoked`. Item id `player_award_id` (CL-REN). ← Player/AwardsForPlayer, Search/PlayerAward |
| GET `/players/{player_id}/awards/revoked` | players:sensitive | player.officer (website shows revocations only to park officers; orchestrator ruling after R-09 review) | `GetRevokedAwardsForPlayer` |
| POST `/players/{player_id}/awards` | awards:write | player.officer(create) | `AddAward`. Read the FLAT status. Idempotency required. ← Player/AddAward |
| PATCH `/players/{player_id}/awards/{player_award_id}` | awards:write | player.officer(create) | `UpdateAward` |
| DELETE `/players/{player_id}/awards/{player_award_id}` | awards:write | player.officer(create) | `RemoveAward` |
| PUT `/players/{player_id}/awards/{player_award_id}/revocation` | awards:write | player.officer(create) | `RevokeAward`; DELETE = `ReactivateAward` |
| POST `/players/{player_id}/awards/revocations` | awards:write | player.officer(edit) | `RevokeAllAwards`. Requires `?confirm=true` (P3-17); no awards → 200 `{revoked: 0}` |
| PUT `/players/{player_id}/awards/{player_award_id}/reconciliation` | awards:write | player.officer(edit) | `ReconcileAward` |
| GET `/players/{player_id}/awards/reconciliation` | awards:write | player.officer(edit) | `GetReconcilePageData` |
| GET `/players/{player_id}/classes` | players:read | key | `GetPlayerClasses`. cache 60 (keyless not allowed). ← Player/GetPlayerClasses |
| PUT `/players/{player_id}/classes/reconciled-credits` | players:write | player.officer(edit) | `SetPlayerReconciledCredits` |
| GET `/players/{player_id}/milestones` | players:read | key | `GetPlayerMilestones` + `GetCustomMilestones`. Honors the player's `milestone_config` hide settings for every viewer, self included (R-09 ruling). ← Player/GetPlayerMilestones |
| POST/PATCH/DELETE `/players/{player_id}/milestones[/{milestone_id}]` | players:write | self(player_id) | Custom milestones |
| GET `/players/{player_id}/ladder-progress` | players:read | key | `GetLadderProgress` |
| GET `/players/{player_id}/officer-roles` | players:sensitive | self_or_officer | `GetOfficerRoles` |
| GET `/players/{player_id}/beltline` | players:sensitive | self_or_officer | `GetBeltlineForPlayer` with `ViewerMundaneId` and `Token` from the Principal (website parity: self, park or kingdom officer, admin; P2-10) |
| GET `/players/{player_id}/voting-eligibility` | players:read | key | `?kingdom_id=`. `Report::GetVotingEligibleForPlayer` (badge fields only) |
| GET `/players/{player_id}/authorizations` | players:sensitive | self_or_officer | new query. ← Authorization/GetAuthorizations (other players) |
| GET `/players/{player_id}/notes` | players:sensitive | player.officer(edit) | Vis O. `Player::GetNotes` |
| POST `/players/{player_id}/notes` | players:sensitive | player.officer(edit) | `AddNote`. Idempotency optional (the F-28 reference for the header, 409 and replay) |
| PATCH/DELETE `/players/{player_id}/notes/{note_id}` | players:sensitive | player.officer(edit) | `EditNote` / `RemoveNote`; the note must belong to the player |
| DELETE `/players/{player_id}/notes` | players:sensitive | player.officer(edit) | `ClearNotes` |
| GET `/players/{player_id}/dues` | players:sensitive | self_or_officer | new query (bound). Vis S/O |
| GET `/players/{player_id}/dues/standing` | players:sensitive | self_or_officer | `GetDuesStanding` |
| POST `/players/{player_id}/dues` | dues:write | player.officer(edit) | `AddDues`. Idempotency required |
| PUT `/players/{player_id}/dues/{dues_id}/revocation` | dues:write | player.officer(edit) | `RevokeDues` |
| GET `/players/{player_id}/dietary-preferences` | players:sensitive | self(player_id) | `GetDietaryPreferences` |
| PUT `/players/{player_id}/dietary-preferences` | players:write | self(player_id) | `SaveDietaryPreferences` with the actor's id |
| POST `/parks/{park_id}/self-registration-links` | players:write | park(create) | `CreateSelfRegLink` |
| GET `/self-registration-links/{link_token}` | - | link_token | `ValidateSelfRegLink` |
| POST `/self-registration-links/{link_token}/registrations` | - | link_token | `SelfRegister`. 5/hour per IP. Idempotency required. Does not return a session; the client logs in |

## 4. Kingdoms and principalities — tasks R-02, W-06, W-08

A principality is a kingdom with `parent_kingdom_id`. There is no separate resource.

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/kingdoms` | - | public | `?q=&active=`. new query (`kingdom_list`, bound; `Kingdom::GetKingdoms` is active-only and has no `q`, P2-12, P2-39). cache 300. ← Kingdom/GetKingdoms, Search/Kingdom, SearchService/Kingdom, Kingdom/GetKingdomByAbbreviation (`q` matches the abbreviation; W-27) |
| POST `/kingdoms` | admin:write | admin | `CreateKingdom`; `parent_kingdom_id` makes a principality (parent set checked) |
| GET `/kingdoms/{kingdom_id}` | - | public | Short info + details. Configuration limited to an allow-list of public keys (`AveragePeriod`, `DuesPeriod`, `AtlasColor`, `CountOnlineAttendance`, `AwardRecsPublic`, `QualTestReeveEnabled`, `QualTestCorporaEnabled`; P2-39). cache 300. ← Kingdom/GetKingdomShortInfo, GetKingdomDetails |
| PATCH `/kingdoms/{kingdom_id}` | org:write | kingdom(edit) | `SetKingdomDetails` |
| PUT `/kingdoms/{kingdom_id}/parent` | admin:write | admin | `SetKingdomParent` |
| PUT `/kingdoms/{kingdom_id}/active` | admin:write | admin | Body `active: bool`. `RetireKingdom` / `RestoreKingdom` |
| GET `/kingdoms/{kingdom_id}/configuration` | org:write | kingdom(edit) | Full configuration (`KingdomConfiguration` schema, P2-39) |
| PATCH `/kingdoms/{kingdom_id}/configuration` | org:write | kingdom(edit) | Body keyed by configuration *key name* from a documented allow-list; no client-supplied row ids. Busts only that kingdom's cache keys, through `ApiDataKingdoms::set_configuration`, never the domain's memcached flush (P3-09). Writable keys: `AveragePeriod`, `AttendanceWeeklyMinimum`, `AttendanceDailyMinimum`, `AttendanceCreditMinimum`, `MonthlyCreditMaximum`, `DuesPeriod`, `DuesAmount`, `KingdomDuesTake`, `AtlasColor`, `AwardRecsPublic`, `IncludePrincipalityInStatistics`, `CountOnlineAttendance`, `QualTestReeveEnabled`, `QualTestCorporaEnabled`, `OrgUnitTerm` (only if the key exists at dispatch: no code on `bd3f095ac` reads it); never `AccountPointers` (P3-28a) |
| GET `/kingdoms/{kingdom_id}/principalities` | - | public | `GetPrincipalities`. cache 300. ← Kingdom/GetPrincipalities, Kingdom/GetFamilyKingdomIds (the family is the kingdom plus these ids; W-27) |
| GET `/kingdoms/{kingdom_id}/parks` | - | public | `GetParks`. `?include_inactive=` (default false: the website hides retired parks). cache 300. ← Kingdom/GetParks |
| GET/PUT `/kingdoms/{kingdom_id}/park-titles` | - / org:write | public / kingdom(edit) | `GetKingdomParkTitles` / `SetKingdomParkTitles`. GET cache 300 |
| GET `/kingdoms/{kingdom_id}/officers` | - | public | Vis P: role, player id, persona. O: given name, surname, judged on `Subject::kingdom` (J-2). No email (`GetOfficers` returns none; P2-09). Never username. Roles through the shared allow-list of five `Officer.role` values (unknown roles dropped; J-2). cache 300. ← Kingdom/GetOfficers |
| PUT/DELETE `/kingdoms/{kingdom_id}/officers/{role}` | org:write | kingdom(create) | `SetOfficer` / `VacateOfficer`; role from an enum. `create`, not `edit`: a seat moves the seat's create grant (stricter than the website, P3-28b) |
| GET `/kingdoms/{kingdom_id}/authorizations` | org:write | kingdom(create) | new query. Vis O. ← Kingdom/GetKingdomAuthorizations |
| POST/DELETE `/kingdoms/{kingdom_id}/authorizations[/{authorization_id}]` | org:write | kingdom(create) | Shared grants handler (W-08); role `edit` or `create` only; add writes the DangerAudit row in `ApiDataGrants`, remove is audited by the domain (P3-18, P3-30) |
| GET `/kingdoms/{kingdom_id}/awards` | - | public | Kingdom award catalogue; new query. cache 300. ← Kingdom/GetAwardList |
| POST/PATCH/DELETE `/kingdoms/{kingdom_id}/awards[/{kingdom_award_id}]` | org:write | kingdom(create) | `Kingdom::CreateAward/EditAward/RemoveAward`. DELETE is 409 while any `ork_awards`, recommendation or `court_award` row references it (stricter than the website, P3-28d) |
| GET `/kingdoms/{kingdom_id}/award-options` | - | public | `Award::GetAwardOptionGroups` (data, not HTML). cache 300 |
| GET `/kingdoms/{kingdom_id}/players` | reports:read | key | pg. Roster; new query, no write on read. `?include_inactive=&include_legends=&suspended=` (no waiver or dues filter: a filter on an officer-tier field is an oracle for it). Vis P: id, persona, park, last sign-in, officer roles, `suspended_until` (J-5). rules `player.given_name` and `player.surname` for names; waiver and dues `player.self_or_officer` (J-5; officer-only, stricter than the website, R-11 ruling). ← Report/GetPlayerRoster |
| GET `/kingdoms/{kingdom_id}/events` | - | public | pg by window. Published only unless the actor can manage |
| GET `/kingdoms/{kingdom_id}/calendar` | - | public | `?from=&to=`. Events + calendar items; item visibility from the actor. `GetKingdomCalendarFeed` with Principal-derived arguments |
| GET `/kingdoms/{kingdom_id}/events.ics` | - | public | `text/calendar`, published only (new query), ETag, cache 900 |
| GET `/kingdoms/{kingdom_id}/voting-rules` | - | public | `VotingRules::rulesForKingdom`. Built by R-01 with `VotingRuleSet` (P2-19). 404 for a kingdom with no stored rules. cache 3600. ← Report/GetVotingRules (the `KingdomRules` part) |
| GET `/kingdoms/{kingdom_id}/event-templates` | events:write | authenticated | pg. Keyset query `template_page` replaces `GetEventTemplatesForKingdom` (which returns every event of the kingdom, 8,145 rows for one kingdom in production; P2-33, R-05). Hidden drafts are dropped after the query, so a page may hold fewer than `limit` items; the cursor holds only the last returned id (1.2a) |
| PUT `/kingdoms/{kingdom_id}/recommendation-visibility` | org:write | kingdom(edit) | `SetAwardRecsPublic` |
| POST `/kingdoms/{kingdom_id}/waiver-resets` | players:write | kingdom(edit) | `Player::ResetWaivers` with the kingdom id only. Requires `?confirm=true` (P3-17) |

## 5. Parks and map — tasks R-03, W-07, W-08

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/parks` | - | public | `?q=&kingdom_id=&exclude_kingdom_id=`. new query (bound; `SearchService::Park` has prefix-colliding cache keys and no limit cap, P2-12). cache 300. ← Search/Park, SearchService/Park |
| GET `/parks/nearby` | - | public | `?lat=&lng=&distance_km=&from=&to=`. new query, server cache 300. cost 5, cache 300. ← Park/PlayAmtgard |
| GET `/map/parks` | - | public | `?kingdom_id=`. `Map::GetParkLocations`. cache 300 |
| POST `/parks` | admin:write | admin | `CreatePark` (global-admin only in the domain, P3-29a). Idempotency required |
| GET `/parks/{park_id}` | - | public | Short info + details (meeting place data is public on the site). cache 300. ← Park/GetParkShortInfo, GetParkDetails |
| PATCH `/parks/{park_id}` | org:write | park(edit) | `SetParkDetails` |
| PUT `/parks/{park_id}/active` | org:write | kingdom(park's kingdom, edit) | `RetirePark` / `RestorePark` |
| POST `/parks/{park_id}/merges` | admin:write | admin | `MergeParks`. Idempotency required |
| POST `/parks/{park_id}/transfers` | admin:write | admin | `TransferPark` |
| GET `/parks/{park_id}/days` | - | public | `GetParkDays`. cache 300. ← Park/GetParkDays |
| POST/PATCH/DELETE `/parks/{park_id}/days[/{park_day_id}]` | org:write | park(edit) | `AddParkDay/EditParkDay/RemoveParkDay` |
| GET `/parks/{park_id}/officers` | - | public | As kingdom officers (J-2: `Subject::park`, shared role allow-list). cache 300. ← Park/GetOfficers |
| PUT/DELETE `/parks/{park_id}/officers/{role}` | org:write | park(create) | `SetOfficer` / `VacateOfficer`. `create`, as kingdom seats (P3-28b, P3-29d) |
| GET/POST/DELETE `/parks/{park_id}/authorizations[/{id}]` | org:write | park(create) | Shared grants handler. ← Park/GetParkAuthorizations |
| GET `/parks/{park_id}/players` | reports:read | key | pg. Roster as kingdoms (same filters and tiers). ← Report/GetPlayerRoster |
| GET `/parks/{park_id}/events` | - | public | Published only unless manager |
| GET `/parks/{park_id}/calendar` | - | public | The park's kingdom feed (`GetKingdomCalendarFeed`) filtered to entries whose `park_id` is this park; there is no park feed (P2-29) |
| POST `/parks/{park_id}/waiver-resets` | players:write | park(edit) | `ResetWaivers` with the park id only. Requires `?confirm=true` (P3-17) |

## 6. Units — tasks R-04, W-09

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/units` | - | public | pg. `?q=&kingdom_id=&park_id=`. new query (bound keyset `unit_page`, P2-12, P2-40). Active units only (`Search/Unit` parity); the kingdom and park filters mean "has an active member living there". cache 300. ← Search/Unit, SearchService/Unit |
| GET `/units/activity` | - | public | `?ids=` (≤ 25). new bound query `ApiDataUnits::unit_activity_counts` (same figure as `GetUnitActivityCounts`, which is not called; R-04 deviation, accepted). Unknown ids omitted. cache 300, server cache 300 |
| POST `/units` | org:write | authenticated | `CreateUnit`. Any signed-in player (website parity); the creator becomes manager (P3-31a) |
| GET `/units/{unit_id}` | - | public | `GetUnit`. A retired unit is readable by id. cache 300. ← Unit/GetUnit |
| PATCH `/units/{unit_id}` | org:write | unit(create) | `SetUnit` |
| PUT `/units/{unit_id}/retirement` | org:write | unit(create) | No body. `RetireUnit`. (Split from a single `active` toggle so each operation has one static policy) |
| DELETE `/units/{unit_id}/retirement` | org:write | unit.officer | `RestoreUnit` |
| PUT `/units/{unit_id}/type` | org:write | unit(create) | `household` or `company` |
| GET `/units/{unit_id}/members` | - | public | Persona-level; active memberships only, capped at 1000 (`meta.count`); unknown unit 404. Each item's id is `unit_member_id`, the id the member writes take (J-10; shipped as `member_id` and renamed in the Phase 2 gate cleanup). cache 300 (`no-store` with an actor) |
| POST `/units/{unit_id}/members` | org:write | unit(create) | `AddMember` |
| PATCH/DELETE `/units/{unit_id}/members/{unit_member_id}` | org:write | unit(create) | PATCH with `role`/`title` → `SetMember`; PATCH `{active: false}` → `RetireMember`; DELETE → `RemoveMember` (P3-31b) |
| POST `/units/{unit_id}/claims` | org:write | authenticated | `ClaimUnit` (domain checks leader role) |
| PUT `/units/{unit_id}/owner` | org:write | unit(create) | `TransferOwnership` |
| POST `/units/{unit_id}/merges` | org:write | unit(create) on both | `MergeUnits`. Idempotency required |
| GET/POST/DELETE `/units/{unit_id}/authorizations[/{id}]` | org:write | unit(create) | Shared grants handler |

## 7. Events, occurrences, schedule, staff, RSVPs — tasks R-05, W-10, W-11, W-12

`{occ}` is the occurrence id (`event_calendardetail_id`). Every route under an event first checks the occurrence belongs to the event.

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/events` | - | public | pg. `?q=&kingdom_id=&park_id=&unit_id=&from=&to=`. new query. Drafts only for actors who can manage them; there is no draft flag. ← SearchService/Event, Search/Event, Event/GetEvents |
| GET `/events/nearby` | account | authenticated | `Event::PlayAmtgard`. cost 5. Scope `account` because lint OP-07 allows scope public only with policy `public` or `link_token` (P2-05). ← Event/PlayAmtgard |
| GET `/events/copy-sources` | events:write | org(scope from query, create) | `ListCopySourceEvents`, drafts filtered |
| POST `/events` | events:write | authenticated, then the handler authorizes the one chosen owner scope: kingdom(create) or park(create). **User decision 2026-12-02: events are for officers; exactly one of `kingdom_id` or `park_id` is required, so there are no personal or unit events (422)** | `CreateEvent`, or `CreateEventWithCopy` when `copy_from` is present (the source must be visible to the actor and kingdom- or park-owned). Idempotency required |
| GET `/events/{event_id}` | - | public | Draft → 404 unless manager. Seeing drafts is an officer-tier power: an ORK admin whose key lacks `admin:read` still sees them (R-05 ruling, P2-28). Creator id is O. ← Event/GetEvent |
| PATCH `/events/{event_id}` | events:write | event(edit) | `SetEvent` |
| DELETE `/events/{event_id}` | events:write | event(create) | `DeleteEvent`, then the event's `ork_authorization` grants, in one transaction (W-10 fix round 2). 409 while occurrences exist |
| PUT `/events/{event_id}/status` | events:write | event.cap(manage) | `draft` or `published`. `SetEventStatus` |
| GET `/events/{event_id}/occurrences` | - | public | `GetEventDetails` behind the draft rule. cache 60. ← Event/GetEventDetails |
| POST `/events/{event_id}/occurrences` | events:write | event(create) | `CreateEventDetails`. 409 for a legacy event with no kingdom or park owner (user decision 2026-12-02) |
| GET `/occurrences/{occ}` | - | public | Lookup by occurrence id. ← Event/GetEventDetail, Search/CalendarDetail |
| GET `/events/{event_id}/occurrences/{occ}` | - | public | Page bundle (`GetOccurrencePageData` with Principal-derived viewer). Staff list: role and persona P; capability flags O |
| PATCH `/events/{event_id}/occurrences/{occ}` | events:write | event.cap(manage) | `SetEventDetails`, fees, links, type |
| DELETE `/events/{event_id}/occurrences/{occ}` | events:write | event(create) | `DeleteEventDetail`. 409 while RSVPs exist (P3-32e) |
| PUT `/events/{event_id}/occurrences/{occ}/current` | events:write | event(create) | `SetCurrent` |
| GET `…/occurrences/{occ}/schedule` | - | public | Published events only; staff see the manage view. ETag per item |
| POST `…/schedule` | events:write | event.cap(schedule or feast) | `AddEventSchedule`. Idempotency optional (the domain takes no token, P3-15) |
| PATCH/DELETE `…/schedule/{item_id}` | events:write | event.cap(schedule or feast) | `If-Match` required (item modified time) |
| POST `…/schedule/batches` | events:write | event.cap(schedule) | `ApplyScheduleOps`. Idempotency required → batch token derived from the key (P3-15) |
| GET `…/schedule/copy-sources` | events:write | event.cap(schedule) | `ListScheduleCopySources` |
| POST `…/schedule/copies` | events:write | event.cap(schedule) | `CopyScheduleInto`. Idempotency required → request token derived from the key (P3-15) |
| GET `/events/{event_id}/embed` | - | public | `EventEmbed::GetPublishedScheduleEmbed`. `Access-Control-Allow-Origin: *`. cache 300 |
| GET `…/occurrences/{occ}/staff` | - | public | Role and persona P; flags O |
| POST `…/staff`, DELETE `…/staff/{staff_id}` | events:write | event.cap(create) | `AddEventStaff` / `RemoveEventStaff` |
| GET `/occurrences/rsvp-counts` | - | public | `?ids=` (≤ 100). `GetRsvpCountsBatch`. cache 60. ← Event/GetRsvpCounts |
| GET `…/occurrences/{occ}/rsvps` | events:write | event.cap(manage or attendance) | Named list incl. waiver flag. `GetRsvpList`. ← Event/GetRsvpList, Event/GetRsvpStatus (another player's status is officer-only in v2; W-27) |
| PUT/DELETE `…/occurrences/{occ}/rsvps/me` | rsvps:write | authenticated | `SetRsvp` / `WithdrawRsvp` for the actor. The response includes the actor's status and counts |
| DELETE `…/occurrences/{occ}/rsvps/{player_id}` | events:write | event.cap(manage or attendance) | `RemoveRsvp` |
| GET `…/occurrences/{occ}/dietary-summary` | events:write | event.cap(feast) | `GetDietarySummaryForOccurrence`, behind the website's `CanManageFeast` set (schedule-only staff are refused; R-05 ruling). Rows flagged anonymous are not listed: they are collapsed into a `meta` aggregate, so persona sort order cannot re-identify them. Allergens are `[{name, severity}]` with severity `none`, `mild` or `severe` (R-05 rulings). One row per person (P2-16) |
| GET `…/occurrences/{occ}/attendance` | attendance:read | key | `Report::AttendanceForEvent`. ← Report/AttendanceForEvent |
| POST `…/occurrences/{occ}/attendance` | attendance:write | event.cap(attendance) | Add attendance at the event. 409 for a legacy event with no kingdom or park owner (user decision 2026-12-02) |
| POST `…/occurrences/{occ}/attendance/reconciliations` | attendance:write | event(create) | `ReconcilePastAttendance`. Idempotency required |
| GET/POST/DELETE `/events/{event_id}/authorizations[/{id}]` | events:write | event(create) | Shared grants handler |

## 8. Calendar and calendar items — tasks R-06, W-13

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/calendar` | - | public | `?from=&to=` (max 366 days) `&kingdom_id=&park_id=`. new query, bound dates, published only. Recurring park days are not included (the feeds have them); more than 2000 entries sets `meta.truncated`. cache 300, server cache 300. ← Calendar/Next |
| GET `/calendar-items/{item_id}` | - | calendar_item.view | 404 when hidden. `calendar_item.view` decides for itself like `link_token`: scope public, security `[[], ['orkKey'=>[]], ['orkKey'=>[],'bearer'=>[]]]`, no bearer forced, `x-ork-actor-adds` describes what a signed-in caller adds (lint change in R-00.2, P2-05) |
| POST `/calendar-items` | events:write | calendar_item.manage(park: body.park_id, kingdom: body.kingdom_id) | `CreateCalendarItem`. Both ids is 422; the kingdom is derived from the park (P3-35) |
| PATCH/DELETE `/calendar-items/{item_id}` | events:write | calendar_item.manage | `UpdateCalendarItem` / `DeleteCalendarItem` |

## 9. Attendance — tasks R-10, W-05

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/parks/{park_id}/attendance` | attendance:read | key | `?date=`. `Report::AttendanceForDate`. O: note. ← Report/AttendanceForDate |
| GET `/parks/{park_id}/attendance/dates` | - | public | `Report::GetAttendanceDates`. Capped at 5000 dates (unverified against production). cache 300 |
| GET `/parks/{park_id}/attendance/adjacent-dates` | - | public | `?date=`. `GetAdjacentParkDates`. cache 300 |
| GET `/parks/{park_id}/attendance/recent-attendees` | attendance:read | key | `RecentParkAttendees`. ← Report/RecentParkAttendees |
| GET `/parks/{park_id}/attendance/field-count` | - | public | `GetParkFieldCountToday`. cache 60 |
| GET `/parks/{park_id}/attendance/averages` | - | public | `?type=`. cost 5, cache 600, server cache 600 |
| GET `/parks/{park_id}/day-type` | - | public | `?date=`. `GetParkDayTypeForDate`. cache 300 |
| POST `/attendance` | attendance:write | attendance.scope | `AddAttendance`. Idempotency required. ← Attendance/AddAttendance |
| PATCH `/attendance/{attendance_id}` | attendance:write | attendance.scope (of the row) | `SetAttendance` |
| DELETE `/attendance/{attendance_id}` | attendance:write | attendance.scope (of the row) | `RemoveAttendance`. ← Attendance/RemoveAttendance |
| GET `/attendance-links` | attendance:write | any[org(query.scope_type, query.scope_id, edit), event.cap(event: query.event_id, cap: attendance)] | `GetAttendanceLinks`. Exactly one of `event_id` (with `occurrence_id`, since the attendance capability is granted per occurrence) or `scope_type`+`scope_id`; both is 422. The link secret is emitted as `link_token` (`token` is SC-03-denied), tier `authenticated` because the route policy already restricts the caller (R-10 ruling: event staff holding only the attendance flag must see it), `no-store` (P2-38). Accepted: the `any` policy answers 404 to a stranger asking for a real park's links, and `event.cap(attendance)` is stricter than the domain (create, not edit, on events) |
| POST `/attendance-links` | attendance:write | org(body scope, edit) or event staff | `CreateAttendanceLink` |
| DELETE `/attendance-links/{link_id}` | attendance:write | as create, with the scope taken from the link row (`child_scope('attendance_link')`), never from the request | `DeleteAttendanceLink` |
| GET `/attendance-links/by-token/{token}` | - | link_token | `GetAttendanceLinkInfo` |
| POST `/attendance-links/by-token/{token}/sign-ins` | attendance:write | authenticated | `UseAttendanceLink` for the actor |
| GET `/attendance-links/by-token/{token}/sign-ins/me` | attendance:read | authenticated | `GetExistingSignin` for the actor only |
| PATCH `/me/attendance/{attendance_id}` | attendance:write | self(fact attendance.player_id) | `UpdateSelfSigninClass`; the ownership check is the policy's fact reference (404 when the row is not the actor's), not handler code |

## 10. Recommendations — tasks R-15, W-15

Viewer is always the Principal. `RecommendationVisibility` filters every list and lookup.

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/recommendations` | recommendations:read | authenticated | Public means public to signed-in players, as on the website (`RecommendationVisibility::listAccess`). pg. Exactly one of `?kingdom_id=\|park_id=\|player_id=` (422 otherwise) `&include_dismissed=`. When the scope kingdom's `AwardRecsPublic` is off, the handler requires `kingdom(create)` through `Context::authorize` (403 otherwise). `PlayerAwardRecommendationsPage` with `Token` and `RequestedBy` from the Principal, never `Search`; the cursor carries the domain offset (P2-13). `include_dismissed=true` needs `kingdom(create)`. A kingdom whose statistics rollup (`IncludePrincipalityInStatistics`) includes any private principality is officer-only (`kingdom(create)` on the parent) for its kingdom scope (R-15 ruling; stricter than the website). cost 5. ← Report/PlayerAwardRecommendations, Report/PlayerAwardRecommendationsPage |
| GET `/recommendations/count` | recommendations:read | authenticated | `PlayerAwardRecommendationsCount`. On a private kingdom a non-officer gets their own count (`mine_only: true`), as the website does |
| GET `/recommendations/deleted` | recommendations:read | org(scope, create) | `DeletedAwardRecommendations` |
| GET `/recommendations/peers` | recommendations:read | authenticated | `GetPeerAwardRecommendations`. Not gated by `AwardRecsPublic` (website parity, R-15 ruling; H-02 lists it) |
| GET `/recommendations/export.csv` | recommendations:read | court.scope | CSV stream; formula-prefix cells escaped. cost 25 |
| POST `/recommendations` | recommendations:write | authenticated | `AddAwardRecommendation`; level capped by the domain |
| GET `/recommendations/{rec_id}` | recommendations:read | authenticated | 404 when hidden. On a private kingdom also the P2-13 gate: only the author, an officer with `kingdom(create)` or an admin passes (R-15 ruling; stops reading a private kingdom one sequential id at a time) |
| PATCH `/recommendations/{rec_id}` | recommendations:write | domain | Reason; author only |
| DELETE `/recommendations/{rec_id}` | recommendations:write | domain | Soft delete |
| POST `/recommendations/{rec_id}/restore` | recommendations:write | domain | |
| PUT/DELETE `/recommendations/{rec_id}/snooze` | recommendations:write | domain | |
| PUT `/recommendations/{rec_id}/visibility` | recommendations:write | domain | `SetRecommendationMonarchyOnly` |
| POST `/recommendations/{rec_id}/pass-to-local` | recommendations:write | domain | |
| GET `/recommendations/{rec_id}/seconds` | recommendations:read | authenticated | Only when the actor can see the recommendation (same private-kingdom gate as the single lookup); 404 for a suspended recipient (R-15 ruling) |
| POST `/recommendations/{rec_id}/seconds` | recommendations:write | authenticated | |
| PATCH/DELETE `/recommendations/{rec_id}/seconds/{second_id}` | recommendations:write | domain | |
| POST `/recommendations/batches` | recommendations:write | court.scope | Per-id results |
| POST `/recommendations/cluster-resolutions` | recommendations:write | any[kingdom(fact player of body.player_id, kingdom_id, create), park(fact player of body.player_id, park_id, create)] | `ResolveRecommendationCluster`. A refusal is 404 (fact-derived subject, P3-21, P3-38d) |

## 11. Courts — tasks R-16, W-16, W-17

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/courts` | courts:read | court.scope | `?kingdom_id=&park_id=&include_park_courts=`. Pure read. Neither id given → 404 from the policy, which runs before the handler (R-16, accepted) |
| GET `/courts/unrecorded`, `/courts/stalled` | courts:read | court.scope | Pure reads; the reminder notifications move to a scheduled job |
| POST `/courts` | courts:write | court.scope | `createCourt` |
| GET `/courts/{court_id}` | courts:read | court.manage | Court + lines + notes; hidden recommendation text masked for the actor |
| PATCH `/courts/{court_id}` | courts:write | court.manage | `updateCourt` |
| PUT `/courts/{court_id}/status` | courts:write | court.manage | `draft` or `published`; `complete` only through finalize |
| PUT `/courts/{court_id}/mode` | courts:write | court.manage | `run` or `plan` |
| POST `/courts/{court_id}/printed` | courts:write | court.manage | |
| GET `/courts/{court_id}/state` | courts:read | court.manage | ETag = state hash; `If-None-Match` → 304. Pure read |
| PUT `/courts/{court_id}/presence` | courts:write | court.manage | Heartbeat for the multi-manager roster (was a side effect of the poll) |
| GET/POST `/courts/{court_id}/lines` | courts:read / courts:write | court.manage | Each line carries its version in the body as `etag` (`"rv-<n>"`, the exact value a client sends in `If-Match`); a single-line response also sends it as the `ETag` header |
| PATCH/DELETE `/courts/{court_id}/lines/{line_id}` | courts:write | court.manage | `If-Match` required → 412 when stale |
| PUT `…/lines/{line_id}/status` | courts:write | court.manage | `If-Match` required |
| PUT `/courts/{court_id}/lines/order` | courts:write | court.manage | |
| PUT `…/lines/{line_id}/tracking/{kind}` | courts:write | court.manage | `kind` = scroll or regalia; body `status` 0, 1 or 2 (explicit value; replaces the cycling toggle; new domain method) |
| POST `…/lines/{line_id}/stage`, DELETE `…/stage` | courts:write | court.manage | `If-Match` required |
| POST `…/lines/{line_id}/skip` | courts:write | court.manage | `If-Match` required |
| POST `…/lines/{line_id}/pass-to-local` | courts:write | court.manage | |
| POST/DELETE `…/lines/{line_id}/artisans[/{artisan_id}]` | courts:write | court.manage | |
| GET/POST/PATCH/DELETE `/courts/{court_id}/notes[/{note_id}]` | courts:write (GET: courts:read, orchestrator ruling — `GET /courts/{id}` already returns notes under read) | court.manage | |
| POST `/courts/{court_id}/staging/bulk` | courts:write | court.manage | |
| POST `/courts/{court_id}/prepopulations` | courts:write | court.manage | |
| POST `/courts/{court_id}/finalize` | courts:write | court.manage | Idempotency required. 200 with per-line `ok`, `noop`, `duplicate` or `error` and `completed`. Orchestration in the domain (`ApiDataCourts::finalize_court`) |
| GET `/court-reports` | courts:read | authenticated | Completed courts only; date window ≤ 366 days. `Court::getCourtReportList`. Login-only on the website (upstream decision 2026-10-13), so no `x-ork-cache` (P2-08). cost 5 |
| GET `/court-reports/{court_id}` | courts:read | authenticated | Given, non-revoked awards; hidden citations suppressed. `Court::getCourtReportDetail` (P2-08) |

## 12. Heraldry, banners, images — tasks R-22, W-14

`{entity}` is shorthand, not a path template. Each row below is published as five concrete paths, one per entity, with the entity's own id parameter and its own operation id (`/players/{player_id}/heraldry` → `getPlayerHeraldry`, `/parks/{park_id}/heraldry` → `getParkHeraldry`, and so on), all routed to one shared handler method per row. A templated first segment would collide with every other `/players/…` route in the router and gives code generators an untyped `entity` argument. The entity edit authority in the policy column is, per entity: players `any[self, player.officer(edit)]`, parks `park(edit)`, kingdoms `kingdom(edit)`, units `unit(create)`, events `event(edit)`.

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/{entity}/{id}/heraldry` | - | public | `{has_heraldry, url}`; `has_heraldry` is true only when the file exists. Event heraldry goes through the draft rule (404). cache 300. ← Heraldry/GetHeraldryUrl |
| PUT `/{entity}/{id}/heraldry` | media:write | entity edit authority (self for players) | multipart `file`, 340 kB cap (348,000 bytes, the domain's 465,000 base64 characters decoded; P3-03), MIME sniffed, re-encoded. No URL input |
| DELETE `/{entity}/{id}/heraldry` | media:write | as PUT | |
| PUT `/{entity}/{id}/banner` | media:write | entity edit authority; for events `any[event(edit), event.cap(manage)]` (P3-37) | multipart, 1 MiB, re-encoded to JPEG or PNG |
| PATCH `/{entity}/{id}/banner` | media:write | as PUT | offsets, logo, vignette |
| DELETE `/{entity}/{id}/banner` | media:write | as PUT | |
| POST `/{entity}/{id}/banner/copies` | media:write | entity edit authority on the target (path); `CopyBanner` checks the source | |
| PUT/DELETE `/players/{player_id}/image` | media:write | player.officer(edit) or self | ← Player/SetImage |

## 13. Reports, recap, explorers — tasks R-11 to R-14, R-20

Public aggregates (`-`, `public`, cached 600 unless noted). They name no individual player. Each maps to a `Report` method; where the name differs, the R-12 and R-13 handler tables map the route to the real method (`GetKingdomParkMonthlyAverages`, `GetKingdomExtendedParkAverages`, `AttendanceSummary`, `EventAttendanceReport`, `ParkAttendanceAllParks`/`ParkAttendanceSinglePark`, `GetClosestParks`), and only typed values are passed (P2-21).

`GET /reports/active-kingdoms` · `/reports/top-parks` · `/reports/kingdoms/{kingdom_id}/park-averages` · `/park-monthly-averages` · `/extended-park-averages` · `/reports/distinct-player-stats` · `/reports/monthly-chart` · `/reports/attendance-summary` · `/reports/event-attendance` · `/reports/park-attendance` (all parks; with `park_id` the single-park form names players and needs an actor, checked by the handler through `Context::authorize`, U-P2-1) · `/reports/new-player-attendance` (with `include_player_details=true` it names players and needs an actor, likewise) · `/reports/heraldry` (`Type` is an enum; `Type=player` lists player personas, members-only on the website, so that form needs an actor, checked by the handler through `Context::authorize`, U-P2-1) · `/reports/closest-parks` · `/reports/unit-summary`

Signed-in reports (`reports:read`, `authenticated`, no `x-ork-cache`; the server-side result cache is kept). These name individual players and are members-only on the website, so they need an actor (decision U-P2-1, 2026-12-01; website parity under U11 takes precedence over U14 for them):

`GET /reports/class-masters` · `/reports/crown-qualified` (`CrownQualed`) · `/reports/guilds` · `/reports/reeve-qualified` · `/reports/corpora-qualified` · `/reports/player-awards` (pg) · `/reports/custom-awards` · `/reports/beltline` · `/reports/tournaments`

Every route in the two lists above costs 5 and is always charged; the server cache avoids the database work, not the charge (P2-35). The routes in the table below state their own cost (a row without one is cost 1). Server cache 600 for both lists, with these exceptions: `/reports/park-attendance` and `/reports/new-player-attendance` are cache 300 and server cache 300 (they have actor-gated forms); `/reports/kingdoms/{kingdom_id}/extended-park-averages` is cache 600 and server cache 1200, keyed on the admin tier because its `previous_*` fields are admin tier (P2-34). Signed-in reports keep their server cache 600 but send no `x-ork-cache`. An ambiguous legacy empty result (empty versus failed) is answered but never cached (J-7, `ReportSupport::uncached`). `/reports/event-attendance` is capped at 1000 rows with `meta.truncated`.

← Report/Guilds, UnitSummary, GetKingdomParkAverages, GetActiveKingdomsSummary, GetTopParksByAttendance, ClassMasters and the rest by name.

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/reports/active-players` | reports:read | authenticated | Persona-level. O: dues and waiver flags. cost 5, server cache 600, no `x-ork-cache` (actor-dependent). Members-only on the website (U-P2-1). ← Report/GetActivePlayers |
| GET `/reports/park-distance-matrix` | reports:read | authenticated | cost 25; per-actor daily cap `DISTANCE_MATRIX_PER_ACTOR_DAY` = 50 **requests** a day, not cost units, counted on every call (cached ones included) before the cache (P2-01, R-13 ruling); 429 `rate_limited` with `Retry-After` past it. server cache 600 |
| GET `/reports/rosters/authorizations` | reports:read | org(scope, edit) | Never maps the username (P2-22) |
| GET `/reports/rosters/dues-paid` | reports:read | org(scope, edit) | `ork_dues` source (`GetDuesPaidList`); names officer tier |
| GET `/reports/officer-directory` | reports:read | key | Roles and personas P; given name, surname and email AD (the website shows them only to ORK admins; tier `admin` needs `admin:read` among the effective scopes, P2-09). Never `UserName`. Capped at 1000 in the query. cache 300 (J-2) |
| GET `/reports/voting-eligible` | reports:read | org(scope, edit) | cost 5. `GetVotingEligible` is RAW (P2-22) |
| GET `/reports/player-status-reconciliation` | reports:read | org(scope, edit) | pg (keyset) with a required `category` (`inactive_with_attendance` or `active_without_attendance`): the two legacy lists reach 4,763 rows for one kingdom (R-11 deviation, accepted). new query (the legacy method's cache key collides park and kingdom ids, P2-22). cost 5 |
| GET `/reports/ladder-grid` | reports:read | authenticated | Legacy `GetLadderAwardGrid` (its own viewer-independent cache; replacement logged for later). Exactly one of `kingdom_id` or `park_id`. Capped, with `meta.truncated` (R-11 review) |
| GET `/recap/weeks`, `/recap/{week_start}`, `/recap/{week_start}/kingdoms[/{kingdom_id}]`, `/recap/trends?series=` | - | public | Stored recap only; trends take `series` as a required query enum (path form collided with `/recap/{week_start}/kingdoms`, orchestrator ruling);  `GetWeeklyRecapForKingdom` (DB-only live compute on a cache miss, under the report semaphore) is accepted, `GetWeeklyRecap` is never called. `{series}`: `traffic`, `signins`, `weekly_active_players` (missing or unknown values 422). `/recap/weeks` capped at 260. Unknown or retired kingdom 404 (stops cache pollution by arbitrary ids). cost 5, cache 900, server cache 900. Writers are jobs, not endpoints (P2-36) |
| GET `/reports/population/registry` | explorers:run | authenticated | Restricted criteria only for scope officers (the registry omits them for others). server cache 300, keyed on scope and the caller's officer flag (computed outside the closure) |
| POST `/reports/population/query` | explorers:run | authenticated | cost 25; single-flight lock → 429; timeout → 503; per-actor daily cap `EXPLORER_PER_ACTOR_DAY` shared with exports (P2-01), charged on every validated run, including one then refused as busy or timed out (R-20, accepted). The domain's 10 s limit applies to each of its statements (a run issues up to three). Dues and waiver columns and criteria O (P2-14). **Accepted deviations (R-20):** an officer-only criterion or column asked for by a non-officer is 422 `restricted`, not 403 (the domain's own refusal); result rows are presented with `Subject::none()`, not as a per-person collection (P2-16): the cells are untiered strings, and the officer gate on criteria and columns is the refusal |
| POST `/reports/population/exports` | explorers:run | authenticated | `.xlsx` stream. cost 25, same limits as the query. Answers **200** with the stream, not 201: it creates no retrievable record (accepted deviation, R-20). Operation id `createReportsPopulationExport` keeps `Export` (P2-37) |
| GET `/reports/awards/registry` | explorers:run | authenticated | cost 1 (shipped; the registry runs no query of the caller's choosing). server cache 600; the award column labels the query uses are a separate server cache 3600 |
| POST `/reports/awards/query` | explorers:run | authenticated | cost 25; same limits as the population query (lock, timeout, shared daily cap) |
| GET `/reports/state-of-amtgard/bootstrap`, `/reports/state-of-amtgard/{section}` | reports:read | authenticated | 12-month range cap, in every environment. The kingdom filter is `kingdom_ids` (section 0). cost 5, server cache 1800 |

## 14. Search — task R-08

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/search` | - | public | `?q=&focus=&kingdom_id=&park_id=&include_inactive=&include_legends=&include_suspended=`. new query (`ApiDataSearch`, bound; replaces `UniversalSearch`, which matches usernames for anyone, P2-12). Persona match for every caller; real names and usernames only for officers or admins (admin-wide needs `admin:read`, as `/players`). `kingdom_id`/`park_id` rank results and name the org for officer matching; they do not filter. Persona-level. cost 5 (R-08; OP-08 allows only 1, 5 or 25) |
| GET `/search/locations` | - | public | `?q=&date=`. new query (bound; replaces `SearchService::Location`, P2-12). Includes retired orgs, with an `active` flag (R-08 ruling); events appear here, not in `/search` |

Entity search lives on the collections: `/players?q=`, `/parks?q=`, `/kingdoms?q=`, `/units?q=`, `/events?q=`.

## 15. Weather, Era Phoenice, Live — task R-07

| Method and path | Scope | Policy | Notes |
|---|---|---|---|
| GET `/weather/summary`, `/weather/play`, `/weather/upcoming-events`, `/weather/freshness`, `/weather/severities` | - | public | Cache-only reads. Upcoming events filtered to published (new query). Severities `dates` `maxItems: 31`. The summary's `event_count` is a bare domain count that includes drafts (accepted, R-07; documented in the schema). cache 300, server cache 300 |
| GET `/parks/{park_id}/weather` | - | public | `?date=`. Cache-only read of `ork_park_weather` through a new reader; never `Weather::for_park`, which refreshes inline (P2-23). cache 300, server cache 300 |
| GET `/parks/{park_id}/weather/archive` | attendance:read | authenticated | May fetch upstream: the handler peeks the cache first and counts the site-wide cap only on a miss. cost 5. Query validation runs before the policy, so a missing required parameter is 422 even without an actor (accepted, R-07; both archive routes) |
| GET `/weather/archive` | attendance:read | authenticated | `?lat=&lng=&date=`; coordinates rounded to 2 decimals for caching. cost 25, per-actor daily cap `WEATHER_ARCHIVE_PER_ACTOR_DAY` (P2-01, P2-23) |
| GET `/era-phoenice/today`, `/era-phoenice/dates/{date}`, `/era-phoenice/holidays` | - | public | cache 300 / 86400 |
| GET `/live/stats`, `/live/recent` | - | public | cache 30 / 10. Both null the event name of any unpublished event (P2-23; extended to `/live/stats` by the R-07 ruling). `/live/stats` is not cache-only: `Live::stats()` calls `Weather::for_parks`, which can refresh inline; accepted for website parity (60 s domain cache, upstream cooldowns), logged for Phase 4 hardening |

## 16. Surveys — tasks R-17, W-18, W-19

Paths as proposed in inventory section 07, with these fixed rules: every `{survey_id}`, page, question and image id is resolved to its survey and checked with `survey.manage`; respondent routes use `authenticated` and the domain's eligibility; results use `survey.results`, which returns the lens the report must apply.

As shipped in Phase 2 (R-17):
- `listSurveys` (GET `/surveys`) and `listSurveyScopes` (GET `/survey-scopes`) are policy `authenticated`, not "survey.create or survey.manage" (accepted deviation): when `/surveys` names a scope, the handler calls `Context::authorize(survey.create)` on it; without a scope the domain narrows the list to surveys the caller manages. Caps: surveys 1000, scopes 2000, `meta.truncated`.
- A draft survey answers 404 to non-managers on the link preview, definition and eligibility (stricter than the website's take page). Not yet aligned: `getSurveyCredit` and `?preview=true` answer 403 for an existing draft and 404 for an unknown id (S17-3, with Phase 3 carry-over CO-4).
- Child ids in every survey schema use the canonical names (section 0, J-10): `survey_page_id`, `survey_question_id`, `survey_image_id`, `bonus_credit_category_id`; qualified references (`show_if_question_id`, `show_if_option_id`, `welcome_image_id`, `thanks_image_id`, `crosstab_question_id`) keep their prefix.
- Respondent identity appears only for `consent = full` responses on `survey.manage` routes (P2-26).
- `GET /surveys/{id}/responses/mine` (the respondent's sent answers, for edit prefill through `SurveyResponse::editableResponse`) is **not** built in Phase 2: it moves to W-19 (R-17 ruling, carry-over CO-1). The definition GET never reads the edit-key column (P2-25).

| Group | Routes | Scope | Policy |
|---|---|---|---|
| Definition | GET/POST `/surveys`, GET/PATCH/DELETE `/surveys/{id}`, POST `/surveys/{id}/clone`, PUT `/surveys/{id}/status`, DELETE `/surveys/{id}/responses` (`?confirm=true`, or `?dry_run=`), GET `/survey-scopes`, GET `/surveys/{id}/event-options`, GET `/surveys/{id}/activity` | surveys:read / surveys:write | survey.create or survey.manage |
| Structure | POST `/surveys/{id}/pages`, PUT `/surveys/{id}/pages/order`, PATCH/DELETE `/survey-pages/{pid}`, POST `/survey-pages/{pid}/questions`, PUT `/survey-pages/{pid}/questions/order`, PATCH/DELETE `/survey-questions/{qid}`, POST `/survey-questions/{qid}/duplicate`, POST `/survey-questions/{qid}/moves`, PUT `/survey-questions/{qid}/options/{option_role}`, POST `/surveys/{id}/images` (multipart, 2 MB), DELETE `/survey-images/{iid}`, POST `/survey-markdown-previews` | surveys:write | survey.manage |
| Link preview | GET `/surveys/by-slug/{slug}/preview` | - | public (title, audience, credit, close date only while open). cache 300 |
| Respondent | GET `/surveys/{id}/definition` (pure read), POST `/surveys/{id}/starts` (records the start marker), GET `/surveys/{id}/eligibility`, PUT `/surveys/{id}/draft`, POST `/surveys/{id}/responses` (Idempotency required), GET `/surveys/{id}/responses/mine` (W-19, CO-1), PUT `/surveys/{id}/responses/mine` | surveys:respond | authenticated |
| Results | GET `/surveys/{id}/results` (cost 5; `?context_type=&context_id=&kingdom_ids=&consent=&from=&to=&crosstab_question_id=&include_test=`), GET `/surveys/{id}/results/kingdoms` | surveys:read | survey.results |
| Rows and export | GET `/surveys/{id}/responses` (pg, audited, cost 5; the cursor is an **offset**, accepted: the domain pages over a keyed privacy permutation and never orders by or exposes the response id, so a response submitted between pages can shift rows by one), GET `/surveys/{id}/export.csv` (`?format=raw\|analysis\|codebook`, audited, cost 25) | surveys:read | survey.manage |
| Credit | GET/PUT/DELETE `/surveys/{id}/credit`, POST `/surveys/{id}/credit/reconciliations` | surveys:write (GET: surveys:read, orchestrator ruling) | domain (`SurveyCredit` checks the grantor) |

## 17. Qualification tests — tasks R-18, W-20, W-21

`{type}` is `reeve` or `corpora`. Base `/kingdoms/{kingdom_id}/qual-tests/{type}`.

| Group | Routes | Scope | Policy |
|---|---|---|---|
| Config and managers | GET/PUT `…/config`, GET `…/managers`, PUT/DELETE `…/managers/{player_id}` | qualtests:manage | qualtest.manage |
| Questions | GET/POST `…/questions`, GET/PATCH `/qual-questions/{qid}`, POST `/qual-questions/{qid}/duplicate`, PATCH `…/questions/status` (bulk), POST `…/questions/imports` (≤ 200, Idempotency required), POST `/qual-questions/{qid}/stats-resets` | qualtests:manage | qualtest.manage |
| Library | GET `…/library`, POST `…/library/{qid}/copies` | qualtests:manage | qualtest.manage (destination) + source kingdom shares |
| Sets | GET/POST `…/sets`, PATCH/DELETE `/qual-sets/{set_id}`, PUT/DELETE `/qual-sets/{set_id}/questions/{qid}`, POST `/qual-sets/{set_id}/publish`, GET `/qual-sets/{set_id}/export.txt`, GET `…/preview` | qualtests:manage | qualtest.manage (kingdom from the set) |
| Reports on questions | POST `/qual-questions/{qid}/reports` (any player), GET/DELETE `/qual-questions/{qid}/reports` (manager) | qualtests:take / qualtests:manage | authenticated / qualtest.manage |
| Taking | POST `…/attempts` (201 `QualOpenAttempt`, bound to the served questions, `Location: /qual-open-attempts/{qual_open_attempt_id}`), POST `/qual-open-attempts/{qual_open_attempt_id}/answers` (submit once, Idempotency required; consumes a retake atomically; 201 with `Location: /qual-attempts/{qual_attempt_id}`), POST `/qual-open-attempts/{qual_open_attempt_id}/checks`, GET `/qual-attempts/{attempt_id}` | qualtests:take | authenticated for open; self(fact qual_open_attempt.player_id) for answers and checks (404 on any refusal); qualtest.attempt for reads |
| Results | GET `/players/{player_id}/qual-results`, GET `/players/{player_id}/qual-attempts` (both require `?kingdom_id=`, P2-27), GET `…/results` (manager report), DELETE `…/retakes[/{player_id}]` (all: `?confirm=true`) | qualtests:take / qualtests:manage | any[self(path.player_id), qualtest.manage(query.kingdom_id)] / qualtest.manage |
| Qualified lists | `/reports/reeve-qualified`, `/reports/corpora-qualified` (section 13) | reports:read | authenticated (U-P2-1) |

As shipped in Phase 2 (R-18): cost 5 on `…/questions`, `…/library`, `…/preview`, `…/results` and `/qual-sets/{set_id}/export.txt`; the others cost 1. `…/results` has server cache 60 (to move onto `ReportSupport::runObject`, R18-1). The `…/questions` list is key-free bank rows; the answer key is only on GET `/qual-questions/{qid}` and `…/preview`. A withheld `is_correct` on a non-manager's attempt is `null` (stricter than the website's `false`). `…/library` is reeve only (`corpora` 404). The configuration schema is `QualTestConfiguration` (the repo ignores `*config.php`).

The per-question answer check is not ported as an open oracle. `POST /qual-open-attempts/{qual_open_attempt_id}/checks` checks one question inside the actor's own open attempt, counts against a per-attempt budget equal to the question count, and is only available when the kingdom's config enables open-book feedback.

## 18. Bonus credits — tasks R-19, W-22

| Routes | Scope | Policy |
|---|---|---|
| GET `/bonus-credit-categories` (`?scope_type=&scope_id=&archived=`; `scope_type` is `kingdom` or `park`, as the controller's options), POST `/bonus-credit-categories`, POST `/bonus-credit-categories/{id}/archive`, `/restore` | credits:read / credits:write | domain |
| GET `/bonus-credit-categories/{id}/credits` (`?park_id=` or `?kingdom_id=`: the host page; a park wins when both are given, R19-3 open), `/allowance` (required `?player_id=` plus `?scope_type=&scope_id=` for the host page), `/adoptions` | credits:read | domain (`adoptions`: admin; an ORK admin passes without `admin:read`, website parity) |
| PUT/DELETE `/kingdoms/{kingdom_id}/bonus-credit-adoptions/{bonus_credit_category_id}` | credits:write | domain. Path parameter renamed from the planned `{category_id}` (W-22 deviation 2, ruling 13) |
| GET/PUT `/kingdoms/{kingdom_id}/bonus-credit-outside-setting` | credits:read / credits:write | domain |
| GET `/kingdoms/{kingdom_id}/bonus-credit-granters` | credits:read | domain. A caller the wrapper refuses gets 403 where the website sends an empty list (stricter, R-19) |
| POST `/kingdoms/{kingdom_id}/bonus-credit-granters` | credits:write | domain |
| DELETE `/kingdoms/{kingdom_id}/bonus-credit-granters/{granter_id}` | credits:write | kingdom(create) over the `bonus_granter` fact (parent `path.kingdom_id`), not `domain` (W-22 deviation 1, ruling 12; P3-45d). A masked admin without `admin:write` gets 403 `insufficient_scope` here and `forbidden` on the `domain` routes (RT-33) |
| GET `/players/{player_id}/bonus-credits` | credits:read | self_or_officer (P2-07); the wrapper then also requires that an officer caller may grant at the player's home park or kingdom (`canGrant`), so the two intersect and a non-officer granter whom the website allows is refused (stricter). `include_revoked` needs player.officer(edit), checked through `Context::authorize`; the player themself asking for it is 403 (the website ignores the flag). Capped at 500 |
| POST `/players/{player_id}/bonus-credits` | credits:write | domain. Idempotency required |
| PATCH/DELETE `/bonus-credits/{id}` | credits:write | domain |

Deliberate parity looseness kept from the website (accepted at the R-19 review; each is an allowed exception in H-02's refusal table): `/allowance` without a host page lets any park officer of the category's defining kingdom read any player's holdings for that category; an unknown category is 404 and an existing forbidden one 403, so category ids are enumerable (names are not); a single-category granter reaches every category the website lets them; existence checks run after the wrapper's gate (403 for a missing kingdom, park or player to a refused caller, 404 to an admin).

Source-category and source-grant methods stay internal and are never routed. The `BonusCredit` readers take no actor and check nothing, so every `domain` read here goes through an `ApiDataBonusCredits` wrapper that takes the actor and calls the same `can_*` predicates as `controller.BonusCreditAjax.php` (P2-07); W-22 reuses them. `SourceType` and `SourceId` are plain properties.

## 19. Admin — tasks R-21, W-08, W-26

All `admin` policy unless stated. Key lifecycle is deliberately absent (Admin UI only). So are the Admin maintenance and server-health operations (table optimisation, log purge, process list, database status, weather health and cache refresh): decision E2 of 2026-11-24 keeps them in the Admin UI only, listed in section 20.

| Method and path | Scope | Notes |
|---|---|---|
| GET `/admin/api-usage`, `/admin/api-usage/keys/{key_prefix}`, `/admin/api-usage/v1` | admin:read | `ApiUsage` readers. cost 5. ← Report/GetApiUsage |
| GET `/admin/app-versions` | admin:read | Capped at 200, `meta.truncated`. cost 5. ← Report/GetCommunityAppVersions |
| GET `/admin/api-audit` | admin:read | pg (keyset on the last id). cost 5 |
| GET `/admin/audit-log`, `/admin/audit-log/methods` | admin:read | pg (offset, bound to the filters and `limit`), `limit` ≤ 200; audit JSON redacted by name and value (`AdminSupport`). cost 5; `/methods` server cache 600 |
| GET `/admin/dashboard-stats`, `/admin/release-utilization` | admin:read | cost 25, server cache 3600 |
| GET `/admin/reports/inactive-kingdoms`, `/inactive-parks`, `/park-activity`, `/new-player-attendance-by-kingdom` | admin:read | cost 5, server cache 600. Operation ids shipped as `listAdminReport…`; renaming to the mechanical `listAdminReports…` (and `include_retired` to `include_inactive` on park-activity) is open before publishing (R21-1, R21-2) |
| GET `/admin/global-admins` | admin:read | Shared grants handler (W-08); `admin:read`, like the other admin reads, now that the row has no write (U-P3-1). ~~POST/DELETE `/admin/global-admins[/{authorization_id}]`~~: granting and revoking global admin is Admin UI only (U-P3-1, 2026-12-01; section 20) |
| GET `/admin/permissions` | admin:read | `?scope_type=&scope_id=`. Admin only; kingdom, park, event and unit officers use the scoped `…/authorizations` lists (one scope per operation) |
| POST/PATCH/DELETE `/awards[/{award_id}]` | admin:write | Global catalogue; own bound SQL in `ApiDataAwardCatalog` (the legacy edit never persists). POST: **Idempotency required** (`x-ork-idempotent: required`; a retry with a fresh key is a 409 anyway, the name being unique). The names the domain finds awards by (`ApiDataAwardCatalog::RESERVED_NAMES`: Custom Title, Custom Award, Defender, Master, Weaponmaster, Apprentice, Esquire) cannot be taken by a create or rename (409, case and spacing ignored), and an award holding one keeps its name, peerage and office and is never deleted (409; wave 3D review I-1). `deprecated` is informational only (nothing refuses a deprecated award). DELETE is 409 while any kingdom award, player award, custom title, court award or recommendation refers to it. The writes, and the kingdom-award create's existence check, run under one named lock; a lock wait that runs out is 503 `busy` |

## 20. Not ported

| v1 surface | Why |
|---|---|
| `Game/*`, `Tournament/*` writes, `DataSet` | Legacy or broken; deprecated module |
| Legacy `Tournament/*` reads (`GetBrackets`, `GetMatches`, `GetParticipants`) | The legacy tournament module is deprecated, reads included (W-27). A finished tournament's placings are on GET `/reports/tournaments` (← Report/TournamentReport). No production calls in the tally window |
| Methods that exist only on unmerged branches (the new tournament module's `Tournament/*`, `TournamentExport/*`, `TournamentReport/*`) | Not v1 surface on `master`; the tally rows come from local development servers that share the tally table (W-27). The new module gets its own v2 rows when it merges |
| `Treasury` ledger, accounts, last-dues removal | Unfinished; dues are `ork_dues` (section 3) |
| `Principality/*` | Folded into kingdoms |
| Application registration (`RegisterApplication` family), `XSiteAuthorize` | Replaced by admin-issued keys |
| The IdP's sign-in handshake (`Authorization/AuthorizeIdp`) | v1 is deprecated without a retirement date (U2), so the IdP's own sign-in handshake stays v1-only until the IdP client migrates; no v2 operation replaces it (H-14 ruling on V-12 F-9). The IdP's claim flow is served by the W-24 IdP routes (`createIdpClaim`, `verifyIdpClaim`; section 21) |
| Session and credential helper methods on the auth class | Never endpoints; sessions go through section 2 |
| Password reset (`Authorization/ResetPassword`) | Not in v2.0; website only until a token-based reset exists (decision U17; future item) |
| Admin maintenance and server health (table optimisation, log purge, the process list, database status, weather health and the weather cache refresh) | Admin UI only (decision E2, 2026-11-24): a leaked admin key must not reach maintenance, by the same reasoning as D17 for key lifecycle |
| Granting and revoking global admin (`POST`/`DELETE /admin/global-admins`) | Admin UI only (user decision U-P3-1, 2026-12-01): a leaked admin secret key could otherwise mint new global admins, a foothold that survives rotating the key. The read lists stay (section 19) |
| Static and helper methods exposed by accident (maps, id lists, text folding, SQL fragment builders, cache busters), among them `Award/GetMasterAwardIds` and `Award/GetClassParagonMap` | Not API. They return fixed game-rule constants. `Award/GetKnightAwardMap` and `Award/GetParagonAwardIds` have a data equivalent (`GET /awards`, `peerage`) and are mapped there; the master and class-to-paragon sets have none, because five master awards carry no `master` peerage and awards carry no class (W-27) |
| `GetAwardOptionListHtml`, HTML row and panel actions | Presentation; data equivalents exist |
| Face lookup and enrolment | Third-party biometric call; out of scope |
| Recap store and replace, analytics fetch | Job-only (`bin/compute-weekly-recap.php`) |
| Banner dismissals, What's New, viewer preferences, nav helpers | UI plumbing |
| Standalone park geocode | Happens on park update |
| Sitemap, QR image | Not API (QR is rendered client-side from the link URL) |

---

## 21. v1 to v2 mapping for methods consumers use

Derived from `ork_api_tally` (2026-09-25 onward) for the named consumers. After Phase 3 the same table is generated from `x-ork-replaces` and shown on the migration page; this copy is the planning baseline.

| v1 call | Used by | v2 |
|---|---|---|
| Authorization/Authorize | mORK, Listmancer, BlackspireWaiver | POST `/sessions` |
| Authorization/WhoAmI | Listmancer | GET `/me` |
| Authorization/DestroySession | Listmancer | DELETE `/me/sessions/current` |
| Authorization/GetAuthorizations | mORK, BlackspireWaiver | GET `/me/authorizations` (own); GET `/players/{id}/authorizations` (officer) |
| Player/GetPlayer | mORK, jsork, Listmancer, BlackspireWaiver | GET `/players/{id}` |
| Player/GetPlayerClasses | mORK, jsork, Listmancer | GET `/players/{id}/classes` |
| Player/AttendanceForPlayer | mORK, jsork | GET `/players/{id}/attendance` (paginated) |
| Player/AwardsForPlayer | mORK, jsork | GET `/players/{id}/awards` (paginated) |
| Player/UpdatePlayer | mORK, BlackspireWaiver | PATCH `/players/{id}`; PUT `/players/{id}/waiver` |
| Player/CreatePlayer | BlackspireWaiver | POST `/players` |
| Player/SetImage | mORK | PUT `/players/{id}/image` |
| SearchService/Player, Search/Player | mORK, jsork, Listmancer, web UI | GET `/players?q=` |
| SearchService/Event, Search/Event | mORK, jsork, felfrost.ca | GET `/events?q=` |
| Event/GetEventDetails | mORK, felfrost.ca | GET `/events/{id}/occurrences` |
| Search/CalendarDetail | web UI | GET `/occurrences/{occ}` |
| Attendance/AddAttendance | mORK | POST `/attendance` |
| Attendance/RemoveAttendance | mORK | DELETE `/attendance/{id}` |
| Report/AttendanceForDate | jsork, mORK | GET `/parks/{id}/attendance?date=` |
| Report/AttendanceForEvent | mORK | GET `/events/{id}/occurrences/{occ}/attendance` |
| Report/RecentParkAttendees | mORK | GET `/parks/{id}/attendance/recent-attendees` |
| Report/GetPlayerRoster | jsork | GET `/kingdoms/{id}/players` or `/parks/{id}/players` (paginated) |
| Report/Guilds, Report/UnitSummary, Report/ClassMasters | mORK, jsork | GET `/reports/guilds`, `/reports/unit-summary`, `/reports/class-masters` |
| Kingdom/GetKingdoms | mORK, jsork, Listmancer | GET `/kingdoms` |
| Kingdom/GetKingdomDetails | mORK, jsork | GET `/kingdoms/{id}` |
| Kingdom/GetParks | mORK, jsork, BlackspireWaiver | GET `/kingdoms/{id}/parks` |
| Kingdom/GetOfficers, Park/GetOfficers | BlackspireWaiver | GET `/kingdoms/{id}/officers`, `/parks/{id}/officers` |
| Park/GetParkShortInfo, Park/GetParkDetails | mORK, Listmancer | GET `/parks/{id}` |
| Park/GetParkDays | mORK, felfrost.ca | GET `/parks/{id}/days` |
| Search/Kingdom, Search/Park, Search/Unit, Search/Location (and SearchService/Kingdom, Park, Unit) | web UI | GET `/kingdoms?q=`, `/parks?q=`, `/units?q=`, `/search/locations` |
| Map/Geocode | browser clients | GET `/geocode` (login required) |
| Park/PlayAmtgard | browser clients | GET `/parks/nearby` |
| Heraldry/GetHeraldryUrl | browser clients | GET `/{entity}/{id}/heraldry` |
| IdpIntegration/BeginClaimOrkMail, ValidateClaimOrkCode | IdP | POST `/idp/claims`, `/idp/claims/verify` |
| Live/*, Weather/*, EraPhoenice/* | embeds, web UI | `/live/*`, `/weather/*`, `/era-phoenice/*` |

Behaviour differences a consumer will notice (also in the migration guide, which lists the field differences method by method, decision U11): real HTTP status codes; one envelope; snake_case; pagination on attendance and awards; a key on every call that is not aggregate or reference data; usernames, dues and waiver flags only for a logged-in officer or the player; real names and emails only for a logged-in viewer when the player opted in (website parity), and always for the player and their officers; drafts invisible to non-managers; no credentials in URLs.

Other self-identified clients present in the tally (to be contacted in Phase 5, task V-11): NineBlades.ca, SR Award Scribe, Field Marshal, AmtBot, FORK, Court of Blades and Banners, larpstats.com, ORK-Signin-Bot, SkyPainter, CASIA, AmtgardIDP.
