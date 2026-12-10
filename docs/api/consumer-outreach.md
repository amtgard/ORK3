# v1 consumer outreach kit

> **DRAFT. NOT SENT.** Nothing in this file has been sent to anyone. Agents send
> nothing. The project owner reviews this kit, fills in contacts and the
> announcement timing, and sends each message personally.

Phase 5, task V-11. Audience: the person who contacts v1 API consumers when v2
launches. v1 (the JSON bridge) is **deprecated, not retired**: decision U2 sets
no Sunset date, so no message in this kit may name a retirement date, a
cut-off, or a promise that v1 will stop. The honest framing is "v2 is the
supported API; v1 is frozen and will not gain features".

Volumes come from `ork_api_tally` in the dev database (aggregate call counts
only, window 2026-09-25 to 2026-12-03, about 10 weeks). The dev DB is a
production backup, so the shape is representative but not exact. Client labels
come from the self-declared `X-ORK-Client` header; labels such as "Chrome on
Windows" are browsers on the ORK website, not API consumers, and are left out.
Successor operations come from the final `orkservice/Api/generated/v1-map.json`
(after task W-27), with methods, paths, scopes and access resolved from
`orkservice/Api/spec/openapi.v2.json`. Paths are written relative to the v2
base (`/players/{id}` means `https://ork.amtgard.com/api/v2/players/{id}`).
Re-run the comparison only if the map is regenerated before sending.

## 1. Cross-cutting content

### 1.1 What every consumer needs to know

- v2 base: `https://ork.amtgard.com/api/v2`. One response envelope, real HTTP
  status codes, snake_case fields, pagination on attendance and awards, no
  credentials in URLs.
- Every call that is not aggregate or reference data needs an app key in
  `X-Ork-Key` (an `ork_pk_` publishable key for browser and mobile apps, an
  `ork_sk_` secret key for servers). Player-level actions also need the
  player's own Bearer token from `POST /sessions`.
- Visibility is tightened to website parity (U11): usernames, dues and waiver
  flags only for a logged-in officer or the player; real names and emails only
  for a logged-in viewer when the player opted in. The migration guide lists
  the field differences method by method.
- Keep sending `X-ORK-Client: <App>/<version>` so usage is attributed.

### 1.2 Pointers

- Migration guide: `index.php?Route=ApiDocs/migration` (login required; it is a
  placeholder until the V-09 guide merges, so confirm it is live before
  linking). Interactive reference: `index.php?Route=ApiDocs`. The legacy v1
  page is `ApiDocs/legacy`.
- Session contract: `docs/api/authorization.md`.
- **Token-rotation caveat.** v1 `Authorization/Authorize` with a `Token`
  rotates it: the old token stops working and the response carries the
  replacement, which must be persisted before anything else. `WhoAmI` never
  rotates. In v2, `POST /sessions` issues a token and `GET /me` never rotates;
  consumers that refresh by re-calling `Authorize` with a `Token` must be told
  to rework that loop (check the migration page for the v2 refresh behaviour
  before promising one).
- v1 keeps working. Presenting an in-app `ork_` key to v1 is now validated, so
  a revoked or suspended key gets 401 / `ClassCode 7` ("Invalid API key");
  legacy edge keys behave as before.

### 1.3 Message template (no date)

Subject: ORK API v2 is available; v1 is deprecated

> Hello <name>,
>
> You are receiving this because <app> has been calling the ORK v1 JSON API
> (`orkservice/Json`) as `<client label>`, mostly <top two methods>, about
> <volume> calls in the last ten weeks. Thank you for building on the ORK.
>
> ORK API v2 is now live at https://ork.amtgard.com/api/v2 with documentation
> at https://ork.amtgard.com/orkui/index.php?Route=ApiDocs. It is a normal REST
> API: real HTTP status codes, a single response envelope, snake_case fields,
> and per-app keys that we can attribute and rate-limit fairly.
>
> What this means for you:
> - v1 is now **deprecated**. Its responses carry a `Deprecation` header
>   pointing at the v2 documentation. v1 is frozen: it will keep working as it
>   does today but gains no new features or methods. We are not announcing a
>   retirement date and we will give plenty of notice before one is ever set.
> - v2 is where new work and fixes go. We would like you to move when it suits
>   you.
> - Your equivalent calls: <table of methods and v2 operations from section 3>.
> - To call v2 you need an app key. We suggest a <key type> key with scopes
>   <scopes>. Reply with a contact address and we will issue one.
> - A few field differences may affect you: <list from section 3>. The full
>   method-by-method list is in the migration guide.
> - If your app refreshes sessions by calling `Authorization/Authorize` with a
>   `Token`, note that v1 rotates the token on each call; the guide describes
>   the v2 session flow.
>
> Questions or blockers: reply here and we will help.
>
> <sender>

Variants: for third parties with very low volume, drop the volume sentence.
For first-party apps (mORK, jsork) use a direct conversation rather than this
text.

### 1.4 Checklist for issuing a consumer's key

1. Confirm the contact and that they are the owner of the app (not just a user).
2. Choose type: `ork_pk_` publishable if the key ships in a browser page or
   mobile binary; `ork_sk_` secret if it lives on a server.
3. Grant only the scopes in the consumer's section; `admin:*` and
   `idp:integration` can never be on a publishable key.
4. Set an owner player, contact email, rate (defaults: publishable 300/min,
   secret higher), optional expiry, allowed origins (publishable) or IP ranges
   (secret).
5. Re-enter the admin password (step-up) when issuing; copy the key once, it is
   shown only once; send it over a channel the owner chose, never in the
   announcement thread.
6. Record the key prefix next to the consumer in the admin console and the
   client label they will send.
7. After the first week, check `GET /admin/api-usage` for the key and the v1
   tally for the old label to see whether they have moved.

## 2. Consumers at a glance

| Consumer | Client label(s) in tally | Calls (about 10 weeks) | Contact | Key type |
|---|---|---|---|---|
| mORK | `mORK on iOS`, `mORK on Android`, `mORK` | 249,700 | first party (owner) | publishable, shipped in the app |
| jsork | `jsork` | 142,100 | first party (owner) | publishable (browser) |
| felfrost.ca | `felfrost.ca/1.0` | 7,360 | unknown (TBD) | secret if server-side, publishable if browser |
| CASIA | `CASIA/1.0` | 1,700 | unknown (TBD) | secret, plus player tokens |
| NineBlades.ca | `NineBlades.ca/1.0` | 1,640 | unknown (TBD) | secret or publishable |
| AmtgardIDP | `AmtgardIDP/1.0` | 1,620 | first party (owner) | secret, with `idp:integration` |
| Court of Blades and Banners | `Court of Blades and Banners/1.0` | 740 | unknown (TBD) | publishable |
| Listmancer | `Listmancer/1.0`, `Listmancer/1.0 (Web)` | 580 | unknown (TBD) | publishable (web) |
| AmtBot | `AmtBot/1.0` | 420 | unknown (TBD) | secret |
| Field Marshal | `Field Marshal/1.0` | 320 | unknown (TBD) | secret |
| GuardBuilder | `GuardBuilder/1.0` | 160 | unknown (TBD) | publishable or secret |
| BlackspireWaiver | `BlackspireWaiver/1.0 (+kbsw site)` | 50 | Kingdom of Blackspire (TBD) | secret |
| FORK | `FORK/1.0` | 29 | unknown (TBD) | secret |
| SkyPainter | `SkyPainter/1.0` | 22 | unknown (TBD) | secret |
| larpstats.com | `larpstats.com/1.0` | 1 | unknown (TBD) | public routes only; key optional |
| ORK-Signin-Bot | `ORK-Signin-Bot` | 1 | unknown (TBD) | secret |

Totals are rounded. Volumes below the low hundreds suggest a test or occasional
tool; consider a short personal note rather than the template.

## 3. Per consumer

Method names are `Class/Method`; counts are calls in the window. "v2" gives the
operationId from `v1-map.json` and the route from the v2 spec. Scopes follow
the operation's `x-ork-scope` in the spec ("public" means no key required;
"signed-in" means the spec's `security` needs a Bearer token as well as a key).

### 3.1 mORK (iOS and Android app)

First party; handle by direct conversation. Calls (iOS + Android + unlabelled):

| v1 method | Calls | v2 |
|---|---|---|
| Event/GetEventDetails | 77,000 | `listEventOccurrences`, GET `/events/{id}/occurrences` (public) |
| Player/AttendanceForPlayer | 18,200 | `listPlayerAttendance`, GET `/players/{id}/attendance` (`attendance:read`, paginated) |
| Player/GetPlayer | 15,000 | `getPlayer`, GET `/players/{id}` (`players:read`) |
| SearchService/Event | 15,000 | `listEvents`, GET `/events?q=` (public) |
| Park/GetParkDays | 14,900 | `listParkDays`, GET `/parks/{id}/days` (public) |
| Authorization/GetAuthorizations | 14,800 | `listMyAuthorizations`, GET `/me/authorizations` (`account`, signed-in) |
| Player/GetPlayerClasses | 14,800 | `listPlayerClasses`, GET `/players/{id}/classes` (`players:read`) |
| Player/AwardsForPlayer | 14,800 | `listPlayerAwards`, GET `/players/{id}/awards` (`players:read`, paginated) |
| Report/Guilds | 14,800 | `listReportsGuilds`, GET `/reports/guilds` (`reports:read`, signed-in) |
| Report/UnitSummary | 14,700 | `listReportsUnitSummary`, GET `/reports/unit-summary` (public) |
| SearchService/Player | 13,300 | `listPlayers`, GET `/players?q=` (`players:read`) |
| Authorization/Authorize | 12,000 | `createSession`, POST `/sessions` (`account`) |
| Attendance/AddAttendance | 3,900 | `createAttendance`, POST `/attendance`; or, for an event occurrence, `createEventOccurrenceAttendance`, POST `/events/{id}/occurrences/{occurrence_id}/attendance` (`attendance:write`, signed-in, idempotency key required) |
| Report/AttendanceForDate | 2,300 | `listParkAttendance`, GET `/parks/{id}/attendance?date=` (`attendance:read`) |
| Kingdom/GetKingdoms, GetKingdomDetails, GetParks | 2,200 | `listKingdoms` GET `/kingdoms`, `getKingdom` GET `/kingdoms/{id}`, `listKingdomParks` GET `/kingdoms/{id}/parks` (public) |
| Park/GetParkShortInfo, GetParkDetails | 350 | `getPark`, GET `/parks/{id}` (public) |
| Attendance/RemoveAttendance, SetAttendance | 80 | `deleteAttendance` DELETE `/attendance/{id}`, `updateAttendance` PATCH `/attendance/{id}` (`attendance:write`, signed-in) |
| Report/RecentParkAttendees, AttendanceForEvent | 70 | `listParkRecentAttendees` GET `/parks/{id}/attendance/recent-attendees`, `listEventOccurrenceAttendance` GET `/events/{id}/occurrences/{occurrence_id}/attendance` (`attendance:read`) |
| Player/SetImage, UpdatePlayer | 30 | `setPlayerImage` PUT `/players/{id}/image` (`media:write`, signed-in), `updatePlayer` PATCH `/players/{id}` (`players:write`, signed-in) |

Key: one publishable key per platform build, origin locks not applicable to
native apps, scopes `players:read attendance:read attendance:write
players:write media:write reports:read account`. Player-level calls use the
player's Bearer token (the guild report is signed-in only in v2).
Notes: attendance and awards are paginated in v2; the token-rotation caveat
applies to the sign-in loop (12,000 Authorize calls is the largest rotation
exposure). Plan a staged rollout through an app release, not a server change.

### 3.2 jsork

First party. About 138,000 of 142,100 calls are `Report/AttendanceForDate`
(one call per park per date); that is the one flow to migrate first.

| v1 method | Calls | v2 |
|---|---|---|
| Report/AttendanceForDate | 138,000 | `listParkAttendance`, GET `/parks/{id}/attendance?date=` (`attendance:read`) |
| Player/AttendanceForPlayer | 1,900 | `listPlayerAttendance` (paginated) |
| Player/AwardsForPlayer | 970 | `listPlayerAwards` (paginated) |
| Player/GetPlayerClasses, GetPlayer | 510 | `listPlayerClasses`, `getPlayer` |
| Report/AttendanceSummary | 210 | `listReportsAttendanceSummary`, GET `/reports/attendance-summary` (public) |
| Kingdom/GetParks, GetKingdoms | 320 | `listKingdomParks`, `listKingdoms` |
| SearchService/Player, Event | 80 | `listPlayers`, `listEvents` |
| Report/GetPlayerRoster | 23 | `listKingdomPlayers`, `listParkPlayers` (`reports:read`, paginated) |
| Report/Guilds, UnitSummary, ClassMasters | 21 | `listReportsGuilds` GET `/reports/guilds` (`reports:read`, signed-in), `listReportsUnitSummary` GET `/reports/unit-summary` (public), `listReportsClassMasters` GET `/reports/class-masters` (`reports:read`, signed-in) |
| Event/GetEvents, GetEvent, GetEventDetails | 17 | `listEvents`, `getEvent`, `listEventOccurrences` |
| about 20 long-tail reads (reports, unit, heraldry, park, kingdom lookups) | under 60 combined | see `v1-map.json`; for example `Park/PlayAmtgard` -> `listParksNearby`, GET `/parks/nearby` (public) and `Event/PlayAmtgard` -> `listEventsNearby`, GET `/events/nearby` (`account`, signed-in) |

Key: publishable (browser), scopes `players:read attendance:read reports:read`
(add `account` if it keeps the nearby-events lookup); set the allowed origin
to the jsork host. The guild and class-master reports and nearby events need a
signed-in player's Bearer token in v2; without one, drop those calls. Note the very high volume on one
route: ask whether the per-park-per-date fan-out can be replaced by fewer calls
before sizing its rate limit (publishable keys default to 300/min and 100,000
per day, 5,000 per IP per day on person-level routes).

### 3.3 Listmancer (third party)

| v1 method | Calls | v2 |
|---|---|---|
| Authorization/Authorize | 160 | `createSession` |
| Park/GetParkShortInfo | 125 | `getPark` (public) |
| Player/GetPlayer | 125 | `getPlayer` (`players:read`) |
| Player/GetPlayerClasses | 117 | `listPlayerClasses` (`players:read`) |
| Authorization/WhoAmI | 26 | `getMe`, GET `/me` (never rotates, same as v1 WhoAmI) |
| Authorization/DestroySession | 9 | `deleteCurrentSession`, DELETE `/me/sessions/current` |
| SearchService/Player | 13 | `listPlayers` (`players:read`) |
| Kingdom/GetKingdoms | 3 | `listKingdoms` (public) |

Key: publishable (web app), scopes `players:read account`, allowed origin set
to the Listmancer site. It signs players in with their own credentials, so the
rotation caveat matters: they hold a player's token and call `WhoAmI` to verify
it. Point them at `docs/api/authorization.md` and the v2 `GET /me`.

### 3.4 BlackspireWaiver (Kingdom of Blackspire waiver tool)

Very low volume (about 50 calls, a single burst on 2026-10-11).

| v1 method | Calls | v2 |
|---|---|---|
| Authorization/Authorize | 19 | `createSession` |
| Player/GetPlayer | 16 | `getPlayer` |
| Authorization/GetAuthorizations | 10 | `listMyAuthorizations` (own), `listPlayerAuthorizations` (officer, `players:sensitive`) |
| Player/UpdatePlayer | 4 | `updatePlayer`, PATCH `/players/{id}`; the waiver flag moves to PUT `/players/{id}/waiver` |
| Player/CreatePlayer | 2 | `createPlayer`, POST `/players` (`players:write`; idempotency key required; password at least 10 characters) |
| Kingdom/GetParks, Kingdom/GetOfficers, Park/GetOfficers | 4 | `listKingdomParks`, `listKingdomOfficers`, `listParkOfficers` (public; no email) |

Key: secret key (server), scopes `players:read players:write players:sensitive
account`. Waiver flags are officer-tier in v2 (U11): only an officer's own
token can read or write them, which matches how the tool authenticates.
Confirm with the Blackspire contact how the tool signs in before promising
that nothing changes for them.

### 3.5 AmtgardIDP (idp.amtgard.com)

First party. Calls: SearchService/Player 1,334; IdpIntegration/BeginClaimOrkMail
83; Authorization/Authorize 81; Player/GetPlayer 59; Park/GetParkShortInfo 46;
IdpIntegration/ValidateClaimOrkCode 19; Attendance/CreateAttendanceLink 1.

| v1 method | v2 |
|---|---|
| IdpIntegration/BeginClaimOrkMail | `createIdpClaim`, POST `/idp/claims` (scope `idp:integration`) |
| IdpIntegration/ValidateClaimOrkCode | `verifyIdpClaim`, POST `/idp/claims/verify` (scope `idp:integration`) |
| Authorization/Authorize | `createSession` |
| SearchService/Player, Player/GetPlayer | `listPlayers`, `getPlayer` (`players:read`) |
| Park/GetParkShortInfo | `getPark` (public) |
| Attendance/CreateAttendanceLink | `createAttendanceLink`, POST `/attendance-links` (`attendance:write`, officer, signed-in) |

Key: **secret** key with `idp:integration` plus `players:read account` (that
scope can never be held by a publishable key), IP allow-list on the IdP host;
add `attendance:write` only if the IdP still creates attendance links (1 call
in the window). `Authorization/AuthorizeIdp` has **no successor** (H-14
ruling): the IdP's sign-in handshake stays on v1, which is deprecated without a
retirement date (U2), until the IdP client migrates; catalog section 20 records
it as not ported. The claim flow above moves to v2 now.

**IdP outreach note (V-11, include in the direct message).** The IdP's client
(`OrkService.php:388` in the IdP codebase) must decide a login or claim result
by keying on **HTTP 200 plus `player_id`** in the v2 response, not by matching
on an `Email` field. v2 applies website-parity visibility (U11), so the
`Email` and name fields are present only when the player opted in or the
caller is the player or an officer; a client that treats a missing `Email` as
failure, or uses it as the identity, will break or mis-match accounts. Ask
them to confirm that change is made and tested against v2 before they switch.

### 3.6 felfrost.ca

7,360 calls, read-only, public data, no sign-in.

| v1 method | Calls | v2 |
|---|---|---|
| Event/GetEventDetails | 6,110 | `listEventOccurrences`, GET `/events/{id}/occurrences` (public) |
| SearchService/Event | 645 | `listEvents`, GET `/events?q=` (public) |
| Park/GetParkDays | 609 | `listParkDays`, GET `/parks/{id}/days` (public) |

Key: all three are public routes, so no key is strictly required, but issue a
key for attribution and fair rate limits: secret if it runs on a server,
publishable with an origin lock if it runs in the browser. Scope: none beyond
public. The draft rule applies: unpublished events return 404 in v2.

### 3.7 Other self-identified clients

| Client | Calls | v1 methods (calls) | v2 successors | Suggested key and scopes |
|---|---|---|---|---|
| CASIA | 1,695 | SearchService/Player 358, GetAuthorizations 303, WhoAmI 291, Report/AttendanceForDate 149, Player/GetPlayer 137, Attendance/AddAttendance 90, GetPlayerClasses 60, Authorize 57, officers 86, Kingdom/GetAwardList 43, Event/GetEvents 30, parks 53, RemoveAttendance 9, plus a few event writes (CreateEvent, CreateEventDetails, DeleteEvent, DeleteEventDetail), CreatePlayer 4 | `listPlayers`, `listMyAuthorizations`/`listPlayerAuthorizations`, `getMe`, `listParkAttendance`, `getPlayer`, `createAttendance`, `listPlayerClasses`, `createSession`, `listKingdomOfficers`/`listParkOfficers`, `listKingdomAwards`, `listEvents`, `deleteAttendance`, `createEvent`, `createEventOccurrence`, `deleteEvent`, `deleteEventOccurrence`, `createPlayer` | Secret; `players:read players:write attendance:read attendance:write events:write account`. Writes (events, attendance, players) act with the officer's own token. The most feature-rich third-party client: contact first. |
| NineBlades.ca | 1,636 | Event/GetEventDetails 577, SearchService/Event 455, Park/GetOfficers 426, Kingdom/GetOfficers 178 | `listEventOccurrences`, `listEvents`, `listParkOfficers`, `listKingdomOfficers` | All public; key for attribution. Officer lists carry no email in v2 (as in v1). |
| Court of Blades and Banners | 740 | Heraldry/GetHeraldryUrl 696, Authorize 18, DestroySession 13, Player/GetPlayer 13 | `getKingdomHeraldry`, `getParkHeraldry`, `getPlayerHeraldry`, `getUnitHeraldry`, `getEventHeraldry` (GET `/{entity}/{id}/heraldry`), `createSession`, `deleteCurrentSession`, `getPlayer` | Publishable; `players:read account`. Heraldry URLs come back as `{has_heraldry, url}`; `has_heraldry` is true only if the file exists. |
| AmtBot | 418 | Player/GetPlayer 122, Kingdom/GetKingdomDetails 121, Park/GetParkDetails 121, SearchService/Player 31, GetPlayerClasses 19, GetKingdoms 4 | `getPlayer`, `getKingdom`, `getPark`, `listPlayers`, `listPlayerClasses`, `listKingdoms` | Secret; `players:read`. |
| Field Marshal | 324 | SearchService/Player 102, Report/GetActivePlayers 68, Player/AwardsForPlayer 51, Authorize 42, Kingdom/GetParks 34, DestroySession 16, Player/AddAwardRecommendation 11 | `listPlayers`, `listReportsActivePlayers`, `listPlayerAwards`, `createSession`, `listKingdomParks`, `deleteCurrentSession`, `createRecommendation` | Secret; `players:read reports:read recommendations:write account`. Active-players is members-only on the website (U-P2-1): v2 needs a player token and hides dues and waiver flags from non-officers. |
| GuardBuilder | 162 | Player/AwardsForPlayer 24, GetPlayer 24, GetPlayerClasses 24, Park/GetParkShortInfo 24, SearchService/Player 20, Report/UnitSummary 18, Report/GetVotingRules 14, Report/GetVotingEligibleForPlayer 14 | `listPlayerAwards`, `getPlayer`, `listPlayerClasses`, `getPark`, `listPlayers`, `listReportsUnitSummary`, `listVotingRules` GET `/reference/voting-rules` or `getKingdomVotingRules` GET `/kingdoms/{id}/voting-rules` (both public), `getPlayerVotingEligibility` GET `/players/{id}/voting-eligibility` (`players:read`) | Publishable or secret; `players:read`. |
| FORK | 29 | Park/GetParkShortInfo 7, Player/GetPlayer 7, Authorize 6, DestroySession 3, officers 6 | `getPark`, `getPlayer`, `createSession`, `deleteCurrentSession`, `listKingdomOfficers`/`listParkOfficers` | Secret; `players:read account`. |
| SkyPainter | 22 | Report/GetVotingEligible 22 | `listReportsVotingEligible`, GET `/reports/voting-eligible` (`reports:read`, officer scope check; officer-tier) | Secret; `reports:read`. Requires an officer's token for the chosen scope. |
| larpstats.com | 1 | Kingdom/GetKingdomByAbbreviation 1 | `listKingdoms`, GET `/kingdoms?q=` (public; `q` matches the kingdom name or abbreviation, so pick the exact abbreviation from the results) | Public; key optional. One call only: probably a one-off. |
| ORK-Signin-Bot | 1 | Authorization/Authorize 1 | `createSession` | Secret; `account attendance:write`. Likely a test. |

Not contacted: browser user agents (Chrome, Firefox, Safari, Edge, Opera, the
in-app browsers) and crawlers (DuckDuckBot, AdsBot-Google); these are the ORK
website itself and search engines, not API consumers.

## 4. Before sending

1. Fill in contacts (all marked TBD) and decide sender and channel.
2. The method comparison was re-run against the final `v1-map.json` (after
   W-27). `Authorization/AuthorizeIdp` has no v2 successor (section 3.5); the
   H-14 ruling keeps it on v1 until the IdP client migrates (catalog section 20).
3. Confirm `ApiDocs/migration` is live and the field-difference list (V-09)
   covers each method named here.
4. Re-check the final text for dates: there must be none (U2).
5. The user reviews and sends. Agents do not.
