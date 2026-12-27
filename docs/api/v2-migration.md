# Migrating from API v1 to API v2

This guide is for developers of apps and sites that call the ORK's v1 service (`orkservice/Json/index.php?call=Class/Method` and the `orkservice/Search`, `Live`, `Weather` and `EraPhoenice` endpoints). It lists every v1 call that consumers make today, the v2 route that replaces it, and, method by method, what changed in each field.

## Status of v1

v1 is **deprecated**. It keeps working, and responses to calls that worked before are unchanged. **No retirement date has been set.** If a date is ever chosen, it will be announced to the registered consumers in advance and on this page. When the site is configured with a deprecation date, every v1 response also carries a `Deprecation` header and a `Link` header pointing to this page (and, where the map has one, to the v2 route that replaces the method). No `Sunset` header is sent.

New work should use v2. The [v2 explorer](index.php?Route=ApiDocs) describes every route, its scope and its access rules. Paths in this guide are relative to `/api/v2`.

## Getting a key

Keys are **issued by an ORK administrator**; there is no self-service sign-up. A key has a type, scopes, a per-minute rate and a daily quota, and may be limited to origins or addresses. Ask the ORK administrators for the key you need and say which calls your app makes (the table below is a good list).

- Send the key in the `X-Ork-Key` header on every call that is not public. Never put a key or a session token in the URL: v2 answers `400 credentials_in_query`.
- Send `X-ORK-Client: <App>/<version> (<platform>)` so your usage can be told apart and a problem traced to a client version.
- A key that **acts as its owner** (so the app can act for one account without a login) needs the owner's confirmation before it works.
- A browser page cannot keep a secret. Use a publishable key restricted to your origin for public reads, and keep secret keys on a server.

## Signing in and reusing a token

v2 session tokens come from `POST /sessions` (username and password; the key needs the `account` scope). A token goes in `Authorization: Bearer <token>`, together with the key. A token an app already holds from v1 still works on v2.

**Do not rotate a token you also use on v2.** Calling v1 `Authorization/Authorize` with a `Token` (instead of a username and password) **rotates** that token: the one you sent stops working and a new one is returned. A client that migrates call by call and keeps calling v1 `Authorize` to "check" its token will break the same token on v2. To check a token, call `GET /me`: it never rotates the token. (v1 `Authorization/WhoAmI` is also read-only.)

Suspended players' tokens are refused on v1 and on v2 alike.

## Time

- **Instants** (when something happened or a session expires) are ISO 8601 in UTC with a `Z`, for example `2026-12-06T18:30:00Z`.
- **Event and park times** (an event's start, a park day's time of day) are **offset-free local times** in the place's own time zone, for example `2026-12-06T10:00:00`. v1 returned strings in the server's own time zone, which was neither.
- Dates are `YYYY-MM-DD`.

## The envelope and errors

A v2 success body is `{data, meta?, links}`. One resource is an object in `data`; a list is an array in `data`, with `meta.next_cursor` and `links.next`.

v1, for comparison, answered HTTP 200 for nearly everything and put the outcome inside the body, in one of several shapes (see the [v1 reference](index.php?Route=ApiDocs/legacy)).

| | v1 | v2 |
|---|---|---|
| Success | `{"Status":{"Status":0,"Error":"Success","Detail":null},"Player":{...}}` | `{"data":{...},"links":{"self":"/api/v2/players/12"}}` |
| Failure | HTTP 200 with `{"Status":{"Status":5,"Error":"Not authorized.","Detail":null}}` or a bridge error with `ErrorMessage` | HTTP 403 with `{"type":"https://ork.amtgard.com/api/v2/problems/forbidden","title":"Forbidden","status":403,"code":"forbidden","detail":"...","request_id":"..."}` |
| Missing record | HTTP 200 with an empty object or a status code in the body | HTTP 404, `code` `not_found` |

Errors are RFC 9457 `application/problem+json`. Branch on `code` (it is stable); `title` is fixed per code and `detail` describes this occurrence. Tolerate codes you have not seen.

## Status codes

| Status | Meaning |
|---|---|
| 200, 201, 204 | Success, created, success with no body |
| 304 | Not modified (`If-None-Match`) |
| 400, 422 | Bad request or a value that failed validation; `code` names the rule |
| 401 | No or invalid key or session |
| 403 | Authenticated but not allowed, or the key lacks the scope |
| 404 | No such record (or one you may not see) |
| 409, 412, 428 | Conflict, failed `If-Match`, or a precondition you must send |
| 429 | Rate limit or daily quota exceeded; wait `Retry-After` seconds |
| 5xx | Server error; retry reads with backoff |

## Names, pagination and naming

- Properties are `snake_case`; v1 used `PascalCase`. Ids are named `player_id`, `park_id`, `kingdom_id`, `event_id`, `occurrence_id` (v1: `MundaneId`, `ParkId`, `KingdomId`, `EventId`, `EventCalendarDetailId`).
- Lists are paginated: `?limit=&cursor=`, and you follow `links.next` until it is null. Attendance, awards, rosters and most lists are paginated; v1 returned everything in one response.
- Within v2, changes are additive: tolerate unknown properties and unknown enum values.

## Writes and idempotency

Retry-prone writes (creating a player, recording attendance and so on) require an `Idempotency-Key` header: a unique value (a UUID is ideal). A retry with the same key and body replays the stored answer with `Idempotent-Replayed: true`; the same key with a different body is `422 idempotency_key_reuse`. Records are kept for 24 hours. Updates use `PATCH` with only the fields you change.

## Rate limits

Every key has a per-minute rate and a daily quota, set when it was issued. Each operation has a cost (most reads cost 1; reports and sign-in cost more). Over the limit you get `429` with `Retry-After`. v1 callers with an `ork_`-prefixed key are counted against that key's limits too.

## Visibility: what changed for people data

v2 applies the same rules as the website, in every response:

- **Usernames** are never returned. A player, or an officer with authority over them, can change one through the credentials route.
- **Real names and email** are shown to a signed-in viewer only when the player has opted in, and always to the player, their officers and admins.
- **Waiver and restriction flags, suspension detail and dues** are for the player, their officers and admins (a signed-in officer for dues).
- Drafts are invisible to non-managers.

The tables below name the tier needed for every property.

## The docs explorer needs an ORK login

The [explorer](index.php?Route=ApiDocs) and this guide are available to any logged-in ORK player and are not indexed by search engines. The explorer sends try-it calls to the server it is served from, with a key you paste, and never carries your website session.

## Who calls what

The calls below come from the usage the service recorded for the named apps.

- **mORK** calls [Authorization/Authorize](#authorization-authorize), [Authorization/GetAuthorizations](#authorization-getauthorizations), [Player/GetPlayer](#player-getplayer), [Player/GetPlayerClasses](#player-getplayerclasses), [Player/AttendanceForPlayer](#player-attendanceforplayer), [Player/AwardsForPlayer](#player-awardsforplayer), [Player/UpdatePlayer](#player-updateplayer), [Player/SetImage](#player-setimage), [SearchService/Player](#searchservice-player), [Search/Player](#search-player), [SearchService/Event](#searchservice-event), [Search/Event](#search-event), [Event/GetEventDetails](#event-geteventdetails), [Attendance/AddAttendance](#attendance-addattendance), [Attendance/RemoveAttendance](#attendance-removeattendance), [Report/AttendanceForDate](#report-attendancefordate), [Report/AttendanceForEvent](#report-attendanceforevent), [Report/RecentParkAttendees](#report-recentparkattendees), [Report/Guilds](#report-guilds), [Report/UnitSummary](#report-unitsummary), [Report/ClassMasters](#report-classmasters), [Kingdom/GetKingdoms](#kingdom-getkingdoms), [Kingdom/GetKingdomDetails](#kingdom-getkingdomdetails), [Kingdom/GetParks](#kingdom-getparks), [Park/GetParkShortInfo](#park-getparkshortinfo), [Park/GetParkDetails](#park-getparkdetails), [Park/GetParkDays](#park-getparkdays).
- **jsork** calls [Player/GetPlayer](#player-getplayer), [Player/GetPlayerClasses](#player-getplayerclasses), [Player/AttendanceForPlayer](#player-attendanceforplayer), [Player/AwardsForPlayer](#player-awardsforplayer), [SearchService/Player](#searchservice-player), [Search/Player](#search-player), [SearchService/Event](#searchservice-event), [Search/Event](#search-event), [Report/AttendanceForDate](#report-attendancefordate), [Report/GetPlayerRoster](#report-getplayerroster), [Report/Guilds](#report-guilds), [Report/UnitSummary](#report-unitsummary), [Report/ClassMasters](#report-classmasters), [Kingdom/GetKingdoms](#kingdom-getkingdoms), [Kingdom/GetKingdomDetails](#kingdom-getkingdomdetails), [Kingdom/GetParks](#kingdom-getparks).
- **Listmancer** calls [Authorization/Authorize](#authorization-authorize), [Authorization/WhoAmI](#authorization-whoami), [Authorization/DestroySession](#authorization-destroysession), [Player/GetPlayer](#player-getplayer), [Player/GetPlayerClasses](#player-getplayerclasses), [SearchService/Player](#searchservice-player), [Search/Player](#search-player), [Kingdom/GetKingdoms](#kingdom-getkingdoms), [Park/GetParkShortInfo](#park-getparkshortinfo), [Park/GetParkDetails](#park-getparkdetails).
- **BlackspireWaiver** calls [Authorization/Authorize](#authorization-authorize), [Authorization/GetAuthorizations](#authorization-getauthorizations), [Player/GetPlayer](#player-getplayer), [Player/UpdatePlayer](#player-updateplayer), [Player/CreatePlayer](#player-createplayer), [Kingdom/GetParks](#kingdom-getparks), [Kingdom/GetOfficers](#kingdom-getofficers), [Park/GetOfficers](#park-getofficers).
- **felfrost.ca** calls [SearchService/Event](#searchservice-event), [Search/Event](#search-event), [Event/GetEventDetails](#event-geteventdetails), [Park/GetParkDays](#park-getparkdays).
- **IdP** calls [IdpIntegration/BeginClaimOrkMail](#idpintegration-beginclaimorkmail), [IdpIntegration/ValidateClaimOrkCode](#idpintegration-validateclaimorkcode). Its sign-in handshake, `Authorization/AuthorizeIdp`, has no v2 successor: it stays on v1, which has no retirement date, until the IdP client migrates.
- **browser clients** calls [Map/Geocode](#map-geocode), [Park/PlayAmtgard](#park-playamtgard), [Heraldry/GetHeraldryUrl](#heraldry-getheraldryurl).
- **embeds** calls `Live/*`, `Weather/*`, `EraPhoenice/*`.

## Every v1 call consumers make

Each call links to its field-by-field comparison further down. Paths are relative to `/api/v2`; `{id}` is the id named in the section.

| v1 call | Used by | v2 replacement |
|---|---|---|
| [Authorization/Authorize](#authorization-authorize) | mORK, Listmancer, BlackspireWaiver | POST `/sessions` |
| [Authorization/WhoAmI](#authorization-whoami) | Listmancer | GET `/me` |
| [Authorization/DestroySession](#authorization-destroysession) | Listmancer | DELETE `/me/sessions/current` |
| [Authorization/GetAuthorizations](#authorization-getauthorizations) | mORK, BlackspireWaiver | GET `/me/authorizations` (own); GET `/players/{id}/authorizations` (officer) |
| [Player/GetPlayer](#player-getplayer) | mORK, jsork, Listmancer, BlackspireWaiver | GET `/players/{id}` |
| [Player/GetPlayerClasses](#player-getplayerclasses) | mORK, jsork, Listmancer | GET `/players/{id}/classes` |
| [Player/AttendanceForPlayer](#player-attendanceforplayer) | mORK, jsork | GET `/players/{id}/attendance` (paginated) |
| [Player/AwardsForPlayer](#player-awardsforplayer) | mORK, jsork | GET `/players/{id}/awards` (paginated) |
| [Player/UpdatePlayer](#player-updateplayer) | mORK, BlackspireWaiver | PATCH `/players/{id}`; PUT `/players/{id}/waiver` |
| [Player/CreatePlayer](#player-createplayer) | BlackspireWaiver | POST `/players` |
| [Player/SetImage](#player-setimage) | mORK | PUT `/players/{id}/image` |
| [SearchService/Player](#searchservice-player), [Search/Player](#search-player) | mORK, jsork, Listmancer, web UI | GET `/players?q=` |
| [SearchService/Event](#searchservice-event), [Search/Event](#search-event) | mORK, jsork, felfrost.ca | GET `/events?q=` |
| [Event/GetEventDetails](#event-geteventdetails) | mORK, felfrost.ca | GET `/events/{id}/occurrences` |
| [Search/CalendarDetail](#search-calendardetail) | web UI | GET `/occurrences/{occ}` |
| [Attendance/AddAttendance](#attendance-addattendance) | mORK | POST `/attendance` |
| [Attendance/RemoveAttendance](#attendance-removeattendance) | mORK | DELETE `/attendance/{id}` |
| [Report/AttendanceForDate](#report-attendancefordate) | jsork, mORK | GET `/parks/{id}/attendance?date=` |
| [Report/AttendanceForEvent](#report-attendanceforevent) | mORK | GET `/events/{id}/occurrences/{occ}/attendance` |
| [Report/RecentParkAttendees](#report-recentparkattendees) | mORK | GET `/parks/{id}/attendance/recent-attendees` |
| [Report/GetPlayerRoster](#report-getplayerroster) | jsork | GET `/rosters/{org_type}/{org_id}` (paginated) |
| [Report/Guilds](#report-guilds), [Report/UnitSummary](#report-unitsummary), [Report/ClassMasters](#report-classmasters) | mORK, jsork | GET `/reports/guilds`, `/reports/unit-summary`, `/reports/class-masters` |
| [Kingdom/GetKingdoms](#kingdom-getkingdoms) | mORK, jsork, Listmancer | GET `/kingdoms` |
| [Kingdom/GetKingdomDetails](#kingdom-getkingdomdetails) | mORK, jsork | GET `/kingdoms/{id}` |
| [Kingdom/GetParks](#kingdom-getparks) | mORK, jsork, BlackspireWaiver | GET `/parks?kingdom_id=` |
| [Kingdom/GetOfficers](#kingdom-getofficers), [Park/GetOfficers](#park-getofficers) | BlackspireWaiver | GET `/officers/{org_type}/{org_id}` |
| [Park/GetParkShortInfo](#park-getparkshortinfo), [Park/GetParkDetails](#park-getparkdetails) | mORK, Listmancer | GET `/parks/{id}` |
| [Park/GetParkDays](#park-getparkdays) | mORK, felfrost.ca | GET `/parks/{id}/days` |
| [Search/Kingdom](#search-kingdom), [Search/Park](#search-park), [Search/Unit](#search-unit), [Search/Location](#search-location), [SearchService/Kingdom](#searchservice-kingdom), [SearchService/Park](#searchservice-park), [SearchService/Unit](#searchservice-unit) | web UI | GET `/kingdoms?q=`, `/parks?q=`, `/units?q=`, `/search/locations` |
| [Map/Geocode](#map-geocode) | browser clients | GET `/geocode` (login required) |
| [Park/PlayAmtgard](#park-playamtgard) | browser clients | GET `/parks/nearby` |
| [Heraldry/GetHeraldryUrl](#heraldry-getheraldryurl) | browser clients | GET `/heraldry/{owner_type}/{owner_id}` |
| [IdpIntegration/BeginClaimOrkMail](#idpintegration-beginclaimorkmail), [IdpIntegration/ValidateClaimOrkCode](#idpintegration-validateclaimorkcode) | IdP | POST `/idp/claims`, `/idp/claims/verify` |
| [Live/GetRecent](#live-getrecent), [Live/GetStats](#live-getstats), [Weather/GetArchiveForCoords](#weather-getarchiveforcoords), [Weather/GetArchiveForPark](#weather-getarchiveforpark), [Weather/GetDailySummary](#weather-getdailysummary), [Weather/GetForecastForPark](#weather-getforecastforpark), [Weather/GetFreshnessPhrase](#weather-getfreshnessphrase), [Weather/GetPlayForDate](#weather-getplayfordate), [Weather/GetStripSeverities](#weather-getstripseverities), [Weather/GetUpcomingEventsWithForecast](#weather-getupcomingeventswithforecast), [EraPhoenice/GetDate](#eraphoenice-getdate), [EraPhoenice/GetHolidays](#eraphoenice-getholidays), [EraPhoenice/GetToday](#eraphoenice-gettoday) | embeds, web UI | `/live/*`, `/weather/*`, `/era-phoenice/*` |

The full list of v1 methods that have a v2 successor, taken from the generated map, is at the end of this page.

## Method-by-method differences

Each section names the v2 route, what a caller needs to use it, and a table of every v1 field with its v2 property or "removed", the tier needed to see it and the reason for any change. Fields marked "Same name" are lower-case in v2 and otherwise unchanged. A field listed under "New in v2" is an addition.

### Authorization/Authorize

**v2:** `POST /sessions`.

**Access:** scope `account`; policy any valid application key, no signed-in user needed; cost 5; body at most 4 KiB.

**Token rotation.** v1 `Authorize` with a `Token` (instead of a username and password) rotates that token. A client that calls it on a token it also uses on v2 breaks the v2 side. To check that a token still works, call `GET /v2/me`, which never rotates it. v2 sessions come from `POST /v2/sessions` (username and password) and need a key with the `account` scope. `Timeout` was a server-local time string; `expires_at` is a UTC instant.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `UserName` | `username` | - | Same field, snake_case |
| `Password` | `password` | - | Same field, snake_case |

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Token` | `token` | Any application key | Same name |
| `UserId` | `player_id` | Any application key | Renamed |
| `Timeout` | `expires_at` | Any application key | Renamed |
| `PasswordExpires` | removed | - | Credential detail is not returned in v2. |
| `Details` | removed | - | Replaced by the v2 envelope and HTTP status codes. |

New in v2: `absolute_expires_at`.


### Authorization/WhoAmI

**v2:** `GET /me`.

**Access:** scope `account`; policy any signed-in user; cost 1.

v1 returned the session's player id, expiry and client. `GET /v2/me` adds persona, home park and kingdom, the acting key's scopes and whether the key acts as its owner. It never rotates the token.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `UserId` | `player_id` | Signed-in player | Renamed |
| `Timeout` | `session_expires_at` | Signed-in player | Renamed |
| `Client` | `session_client` | Signed-in player | Renamed |
| `Details` | removed | - | Replaced by the v2 envelope and HTTP status codes. |

New in v2: `persona`, `park_id`, `park_name`, `kingdom_id`, `kingdom_name`, `acting_via`, `key_scopes`.


### Authorization/DestroySession

**v2:** `DELETE /me/sessions/current`.

**Access:** scope `account`; policy any signed-in user; cost 1.

v1 returned `null`. v2 answers `204` when the session is ended and a problem document when it is not.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |


### Authorization/GetAuthorizations

**v2:** `GET /me/authorizations` or `GET /players/{player_id}/authorizations`.

**Access:** scope `account`; policy any signed-in user; cost 1.

v2 `/me/authorizations` always means the caller; `/players/{player_id}/authorizations` needs an officer with authority over that player.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AuthorizationId` | `authorization_id` | Signed-in player | Renamed to snake_case |
| `Type` | `scope_type` | Signed-in player | Renamed |
| `Id` | `scope_id` | Signed-in player | Renamed |
| `Role` | `role` | Signed-in player | Same name |
| `Detail` | removed | - | Carried no data in v1. |

New in v2: `scope_name`, `modified`.


### Player/GetPlayer

**v2:** `GET /players/{player_id}`.

**Access:** scope `players:read`; policy any valid application key, no signed-in user needed (player `path.player_id`); cost 1.

v1 returned the username, email and about fifty website presentation settings in one object. v2 returns the profile only. Real names and email follow the player's own opt-in and need a signed-in viewer; `waivered`, `restricted`, `other_name`, the suspension start and the suspension reason are for the player, their officers and admins (the `suspended` flag and the suspension end date are public, as on the website). A restricted player is still found: only their names and email are hidden.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Any application key | Renamed |
| `GivenName` | `given_name` | Signed-in viewer when the player opted in; always the player, their officers and admins | Renamed to snake_case |
| `Surname` | `surname` | Signed-in viewer when the player opted in; always the player, their officers and admins | Same name |
| `OtherName` | `other_name` | The player, their officers and admins | Renamed to snake_case; no opt-in lets another viewer see it |
| `UserName` | removed | - | v2 never returns a username. The player, or an officer with authority over them, can change it through the credentials route. |
| `PronounId`, `PronounCustom`, `PronounText`, `PronounCustomText` | `pronouns` | Any application key | Combined into one display string (for example `he[him]`). |
| `Persona` | `persona` | Any application key | Same name |
| `Suspended` | `suspended` | Any application key | Same name; 0/1 in v1, a boolean in v2 |
| `SuspendedAt` | `suspended_at` | The player, their officers and admins | Renamed to snake_case |
| `SuspendedUntil` | `suspended_until` | Any application key | Renamed to snake_case; public, as the website shows the end date to everyone |
| `Suspension` | `suspension_reason` | The player, their officers and admins | Renamed; the free-text reason |
| `BasicFonts`, `DyslexiaFonts` | removed | - | Per-player font display settings. A player still sets them with `PATCH` (`basic_fonts`, `dyslexia_fonts`), but the profile read does not return them. |
| `Company` | removed | - | The player's units are not nested in the profile. List units with `GET /units` and members at `/units/{unit_id}/members`. |
| `Email` | `email` | Signed-in viewer when the player opted in, is not restricted and is not a Legend; always the player, their officers and admins | Same name |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `Restricted` | `restricted` | The player, their officers and admins | Same name; 0/1 in v1, a boolean in v2 |
| `Waivered` | `waivered` | The player, their officers and admins | Same name; 0/1 in v1, a boolean in v2 |
| `Waiver`, `WaiverExt` | removed | - | The waiver file (its address and extension) is never exposed. `waivered` says whether one is on file; the file is uploaded with `PUT /players/{player_id}/waiver`. |
| `DuesThrough`, `LastDuesThrough`, `DuesPaidList` | removed | - | Dues are separate resources, `GET /players/{player_id}/dues` and `/players/{player_id}/dues/standing`, for the player, their officers and admins. |
| `ReeveQualified`, `ReeveQualifiedUntil`, `CorporaQualified`, `CorporaQualifiedUntil` | removed | - | Not on the profile. `GET /reports/qualified-players?type=reeve` (or `type=corpora`) lists who is currently qualified and until when (signed-in viewer); officers set them with `PATCH /players/{player_id}`. |
| `PenaltyBox` | removed | - | The ban flag. It is not on the profile; v2 shows `banned` on player lists and rosters to officers and admins, and only an admin sets it (`PUT /players/{player_id}/ban`). |
| `IsNewPlayer` | removed | - | v1 computed it (joined within 14 days with under 4 credits). v2 does not; use `park_member_since` and the credits on `/players/{player_id}/classes`. |
| `HasHeraldry`, `Heraldry` | removed | - | Replaced by `heraldry_url` (a URL, or null when none was uploaded). |
| `HasImage`, `Image` | removed | - | Replaced by `image_url` (a URL, or null when none was uploaded). |
| `HasBanner`, `BannerShowLogo`, `BannerVignette`, `BannerOffsetX`, `BannerOffsetY` | removed | - | Banner settings are not on the profile read; they have their own routes (`/banners/player/{player_id}`). |
| `Active` | `active` | Any application key | Same name; 0/1 in v1, a boolean in v2 |
| `IsLegend` | `is_legend` | Any application key | Renamed to snake_case; 0/1 in v1, a boolean in v2 |
| `LegendYear` | `legend_year` | Any application key | Renamed to snake_case |
| `PasswordExpires` | removed | - | When the password expires. v2 never returns credential or password detail. |
| `ParkMemberSince` | `park_member_since` | Any application key | Renamed to snake_case |
| `AboutPersona` | `about_persona` | Any application key | Renamed to snake_case |
| `AboutStory` | `about_story` | Any application key | Renamed to snake_case |
| `ShowMundaneFirst`, `ShowMundaneLast`, `ShowEmail` | removed | - | The player's opt-ins that decide whether `given_name`, `surname` and `email` are shown to other viewers. v2 applies them for you, so the flags are not repeated. |
| `ShowBeltline`, `ShowFeastPrefs`, `MilestoneConfig` | removed | - | Profile visibility settings that the website applies to its own sections. The data they guard has its own routes (`/players/{player_id}/beltline`, `/dietary-preferences`, `/milestones`), which apply the setting. |
| `ColorPrimary`, `ColorAccent`, `ColorSecondary`, `HeroGradient`, `HeroOverlay`, `NamePrefix`, `NameSuffix`, `SuffixComma`, `PhotoFocusX`, `PhotoFocusY`, `PhotoFocusSize`, `PronunciationGuide`, `NameFont`, `NameShadow`, `BeltDisplay` | removed | - | Website presentation setting (colours, banner look, name styling, photo crop, belt look). A player still sets them with `PATCH /players/{player_id}`, but the read does not return them. |

New in v2: `heraldry_url`, `image_url`.


### Player/GetPlayerClasses

**v2:** `GET /players/{player_id}/classes`.

**Access:** scope `players:read`; policy any valid application key, no signed-in user needed (player `path.player_id`); cost 1; cached 60 s without a login (private cache only).

v1 returned an object keyed by class id (`Classes`), with the credit data under each. v2 returns an array of rows, each carrying `class_id`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Classes` keyed by class id (`1`, `2`, ...) | `data` array | Any application key | One row per class instead of one key per class. |
| `ClassId` | `class_id` | Any application key | Renamed to snake_case; was also the key of each entry |
| `ClassName` | `class_name` | Any application key | Renamed to snake_case |
| `Weeks` | `weeks` | Any application key | Same name |
| `Attendances` | `attendances` | Any application key | Same name |
| `Credits` | `credits` | Any application key | Same name; includes bonus credits, as in v1 |
| `BonusCredits` | `bonus_credits` | Any application key | Renamed to snake_case |
| `Reconciled` | `reconciled_credits` | Any application key | Renamed; null when none |
| `ClassReconciliationId` | removed | - | Internal id of the reconciliation row; v2 returns its value (`reconciled_credits`), not the row id. |


### Player/AttendanceForPlayer

**v2:** `GET /players/{player_id}/attendance`.

**Access:** scope `attendance:read`; policy any valid application key, no signed-in user needed (player `path.player_id`); cost 1.

v2 is paginated (`limit`, `cursor`, follow `links.next`), newest first. v1 returned every row in one response. The sign-in note, who entered it and how are shown only to officers over the player's home park or kingdom and to admins.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AttendanceId` | `attendance_id` | Any application key | Renamed to snake_case |
| `EnteredById` | `entered_by_id` | Officers over the player's home park or kingdom, and admins | Renamed to snake_case |
| `EnteredBy` | `entered_by` | Officers over the player's home park or kingdom, and admins | Renamed to snake_case |
| `EnteredAt` | removed | - | The moment the row was typed in; v2 returns the sign-in `date` only. |
| `EventParkId`, `EventKingdomId`, `EventParkName`, `EventKingdomName` | removed | - | The event's own park and kingdom. v2 folds them in: `park_id`, `kingdom_id` and their names fall back to the event's when the sign-in has none. |
| `EntryMethod` | `entry_method` | Officers over the player's home park or kingdom, and admins | Renamed to snake_case |
| `MundaneId` | removed | - | Implied by the path or the signed-in player; not repeated in each row. |
| `ClassId` | `class_id` | Any application key | Renamed to snake_case |
| `Date` | `date` | Any application key | Same name |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `EventId` | `event_id` | Any application key | Renamed to snake_case |
| `EventCalendarDetailId` | `occurrence_id` | Any application key | Renamed |
| `Credits` | `credits` | Any application key | Same name |
| `Flavor` | `flavor` | Any application key | Same name |
| `ClassName` | `class_name` | Any application key | Renamed to snake_case |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `EventName` | `event_name` | Any application key | Renamed to snake_case |
| `Online` | `online` | Any application key | Same name; 0/1 in v1, a boolean in v2 |

New in v2: `note` (officers over the player's home park or kingdom, and admins).


### Player/AwardsForPlayer

**v2:** `GET /players/{player_id}/awards`.

**Access:** scope `players:read`; policy any valid application key, no signed-in user needed (player `path.player_id`); cost 1.

v2 is paginated like attendance. v2 returns `404` for an unknown player.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AwardsId` | `player_award_id` | Any application key | Renamed |
| `AwardId` | `award_id` | Any application key | Renamed to snake_case |
| `KingdomAwardId` | `kingdom_award_id` | Any application key | Renamed to snake_case |
| `MundaneId` | removed | - | Implied by the path or the signed-in player; not repeated in each row. |
| `Rank` | `rank` | Any application key | Same name |
| `Date` | `date` | Any application key | Same name |
| `GivenById` | `given_by_id` | Any application key | Renamed to snake_case |
| `Note` | `note` | Any application key | Same name |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `EventId` | `event_id` | Any application key | Renamed to snake_case |
| `Name` | `name` | Any application key | Same name |
| `KingdomAwardName`, `CustomAwardName` | removed | - | Folded into `name`, which is the custom name when one was set, else the kingdom's name for the award, else the catalogue name. |
| `IsPseudoLadder` | removed | - | Folded into `is_ladder`, which is already true for a pseudo-ladder award. |
| `AliasAwardId`, `AliasAwardName`, `AliasPeerage` | removed | - | The alias is resolved for you: `is_ladder`, `is_title`, `title_class`, `officer_role` and `peerage` already carry the aliased award's values. |
| `IsLadder` | `is_ladder` | Any application key | Renamed to snake_case; 0/1 in v1, a boolean in v2 |
| `IsTitle` | `is_title` | Any application key | Renamed to snake_case; 0/1 in v1, a boolean in v2 |
| `TitleClass` | `title_class` | Any application key | Renamed to snake_case |
| `OfficerRole` | `officer_role` | Any application key | Renamed to snake_case |
| `Peerage` | `peerage` | Any application key | Same name |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `EventName` | `event_name` | Any application key | Renamed to snake_case |
| `GivenBy` | `given_by` | Any application key | Renamed to snake_case |
| `EnteredById` | `entered_by_id` | Any application key | Renamed to snake_case |
| `EnteredBy` | `entered_by` | Any application key | Renamed to snake_case |

The awards list is public, as on the website: the entered-by fields are shown to everyone.


### Player/UpdatePlayer

**v2:** `PATCH /players/{player_id}`.

**Access:** scope `players:write`; policy the player themself, an officer with edit authority over the player's home park or kingdom, or an ORK admin (player `path.player_id`); cost 1; body at most 64 KiB.

v2 `PATCH /players/{player_id}` changes only the fields you send and returns the profile as `GET /players/{player_id}` shows it to the caller. The player changes persona, pronouns, the about texts and the profile design and visibility settings; an officer with edit authority changes real names, email, the park membership date and the Reeve and Corpora qualifications. The waiver (`PUT /players/{player_id}/waiver`), image, suspension, retirement (`PUT /players/{player_id}/active`) and ban have their own routes, and a player's own email changes only through `PUT /me/email`. Writes need an `Idempotency-Key` header (retries replay the stored answer for 24 hours) and a key that acts for the player, or a key plus a Bearer token with authority. Changing another player's standing, username or password follows the officer-authority rules; a park officer cannot change a kingdom officer's account.

Request fields seen in v1 calls (the "Needed to see it" column is not used for requests):

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | path or query (see explorer) | - | Carried as a path or query parameter |
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |
| `OtherName` | `other_name` | - | Same field, snake_case; an officer (or admin) field, and an empty string clears it |


### Player/CreatePlayer

**v2:** `POST /players`.

**Access:** scope `players:write`; policy create authority over the park (id `body.park_id`); cost 1; `Idempotency-Key` required; body at most 8 KiB.

v2 `POST /players` needs an `Idempotency-Key`. As in v1, a taken username gets a short suffix; the `201` response carries the new player (with the final `username`) and a `Location` header, where v1 returned the new id in `Detail`. The initial password is required (at least 10 characters) and never echoed.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |
| `ParkId` | `park_id` | - | Same field, snake_case |
| `UserName` | `username` | - | Same field, snake_case; at least 4 characters |
| `Password` | `password` | - | Required in v2 (at least 10 characters); the recorded v1 call did not send one |
| `Persona` | `persona` | - | Same field, snake_case |
| `GivenName` | `given_name` | - | Same field, snake_case |
| `Surname` | `surname` | - | Same field, snake_case |
| `Email` | `email` | - | Same field, snake_case |


### Player/SetImage

**v2:** `PUT /players/{player_id}/image`.

**Access:** scope `media:write`; policy any of: the player themself (player `path.player_id`); or officer with edit authority over the player's home park or its kingdom, or an ORK admin (player `path.player_id`); cost 1; body at most 1016384 bytes.

v2 `PUT /players/{player_id}/image` takes the photo as a `multipart/form-data` upload with one part named `file` (JPEG, PNG, GIF or WebP, at most 1,000,000 bytes), not as a base64 request field with a MIME type. The server checks the real type and re-encodes the image. It refuses a Legend's record.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | path or query (see explorer) | - | Carried as a path or query parameter |
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |


### SearchService/Player

**v2:** `GET /players`.

**Access:** scope `players:read`; policy any valid application key, no signed-in user needed; cost 1.

v1 returned the username and real names in each result. v2 summaries never include a username, email or real name, and need a key. Retired players, suspended players and Legends are left out unless you ask for them (`include_inactive`, `include_suspended`, `include_legends`). The list is capped at 50 and has no cursor.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Any application key | Renamed |
| `GivenName`, `Surname`, `Restricted`, `Waivered`, `LegendYear`, `SuspendedAt`, `SuspendedUntil` | removed | - | Not exposed in v2. |
| `Mundane`, `HasEmail` | removed | - | Real-name and email presence is only exposed under the visibility rules for `given_name`, `surname` and `email`. |
| `UserName` | removed | - | v2 never returns a username. The player, or an officer with authority over them, can change it through the credentials route. |
| `Persona` | `persona` | Any application key | Same name |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `PenaltyBox` | `banned` | Officers over the player's home park or kingdom, and admins | Renamed; the ban flag, a boolean in v2 |
| `Active` | `active` | Any application key | Same name |
| `Legend` | `is_legend` | Any application key | Renamed |
| `KAbbr`, `PAbbr` | removed | - | Use the park or kingdom resource for abbreviations. |
| `Suspended` | `suspended` | Any application key | Same name |

New in v2: `banned` (officers and admins only).


### Search/Player

**v2:** `GET /players`.

**Access:** scope `players:read`; policy any valid application key, no signed-in user needed; cost 1.

Same as `SearchService/Player`, for the JSONService (`Search/Player?type=...&search=...`) shape. v1 returned `UserName`; v2 never does. The `type` parameter becomes separate query filters; see the explorer.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Any application key | Renamed |
| `GivenName`, `Surname`, `Restricted`, `Waivered`, `LegendYear`, `SuspendedAt`, `SuspendedUntil` | removed | - | Not exposed in v2. |
| `Mundane`, `HasEmail` | removed | - | Real-name and email presence is only exposed under the visibility rules for `given_name`, `surname` and `email`. |
| `UserName` | removed | - | v2 never returns a username. The player, or an officer with authority over them, can change it through the credentials route. |
| `Persona` | `persona` | Any application key | Same name |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `PenaltyBox` | `banned` | Officers over the player's home park or kingdom, and admins | Renamed; the ban flag, a boolean in v2 |
| `Active` | `active` | Any application key | Same name |
| `Legend` | `is_legend` | Any application key | Renamed |
| `KAbbr`, `PAbbr` | removed | - | Use the park or kingdom resource for abbreviations. |
| `Suspended` | `suspended` | Any application key | Same name |

New in v2: `banned` (officers and admins only).


### SearchService/Event

**v2:** `GET /events`.

**Access:** no scope (public); policy public, no credentials needed; cost 1.

v2 `GET /events?q=` returns a short summary of each published event (id, name, host kingdom and park) and is paginated. Dates are not in the summary: read them from `GET /events/{event_id}/occurrences`, as offset-free local times. Filter by date with `from` and `to`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `EventId` | `event_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkName` | `park_name` | Public (a key is recommended) | Renamed to snake_case |
| `NextDate`, `NextDetailId` | removed | - | Read the occurrences (`occurrence_id`, `start`) from `GET /events/{event_id}/occurrences`. |
| `EventType` | removed | - | On each occurrence as `event_type`. |
| `Persona`, `UnitName`, `ShortDescription`, `RsvpGoing`, `RsvpInterested`, `RsvpTotal` | removed | - | Not exposed in v2. |
| `HasHeraldry`, `HasBanner`, `BannerShowLogo`, `BannerVignette`, `BannerOffsetX`, `BannerOffsetY` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |


### Search/Event

**v2:** `GET /events`.

**Access:** no scope (public); policy public, no credentials needed; cost 1.

Same as `SearchService/Event`, for the JSONService shape. `RsvpGoing`, `RsvpInterested` and the banner offsets are website presentation data and are not in v2.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `EventId` | `event_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkName` | `park_name` | Public (a key is recommended) | Renamed to snake_case |
| `NextDate`, `NextDetailId` | removed | - | Read the occurrences (`occurrence_id`, `start`) from `GET /events/{event_id}/occurrences`. |
| `EventType` | removed | - | On each occurrence as `event_type`. |
| `Persona`, `UnitName`, `ShortDescription`, `RsvpGoing`, `RsvpInterested`, `RsvpTotal` | removed | - | Not exposed in v2. |
| `HasHeraldry`, `HasBanner`, `BannerShowLogo`, `BannerVignette`, `BannerOffsetX`, `BannerOffsetY` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |


### Event/GetEventDetails

**v2:** `GET /events/{event_id}/occurrences`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 60 s without a login.

v1 returned every occurrence of an event in one response, with the start and end as server-local strings. v2 lists occurrences (`/events/{event_id}/occurrences`, latest start first, at most 1000) with offset-free local start and end times. v1's `Current` request filter is the `current` property. A draft event answers `404` unless the caller manages it.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `EventCalendarDetailId` | `occurrence_id` | Public (a key is recommended) | Renamed |
| `EventId` | `event_id` | Public (a key is recommended) | Renamed to snake_case |
| `AtParkId` | `at_park_id` | Public (a key is recommended) | Renamed to snake_case |
| `Current` | `current` | Public (a key is recommended) | Same name; 0/1 in v1, a boolean in v2 |
| `Price` | `price` | Public (a key is recommended) | Same name |
| `EventStart` | `start` | Public (a key is recommended) | Renamed; local wall-clock time at the event |
| `EventEnd` | `end` | Public (a key is recommended) | Renamed; local wall-clock time at the event |
| `Description` | `description` | Public (a key is recommended) | Same name |
| `Url` | `url` | Public (a key is recommended) | Same name |
| `UrlName` | `url_name` | Public (a key is recommended) | Renamed to snake_case |
| `Address` | `address` | Public (a key is recommended) | Same name |
| `Province` | `province` | Public (a key is recommended) | Same name |
| `PostalCode` | `postal_code` | Public (a key is recommended) | Renamed to snake_case |
| `City` | `city` | Public (a key is recommended) | Same name |
| `Country` | `country` | Public (a key is recommended) | Same name |
| `Geocode` | removed | - | The raw Google geocode JSON for the address. v2 occurrences carry no coordinates; the address, `location` and `map_url` fields remain. |
| `Location` | `location` | Public (a key is recommended) | Same name |
| `MapURL` | `map_url` | Public (a key is recommended) | Renamed to snake_case |
| `MapUrlName` | `map_url_name` | Public (a key is recommended) | Renamed to snake_case |
| `Modified` | `modified` | Public (a key is recommended) | Same name; a UTC time, `...Z` |

New in v2: `event_type`.


### Search/CalendarDetail

**v2:** `GET /occurrences/{occurrence_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1.

v1 returned `Description` percent-encoded (`%20`). v2 returns it as entered.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `EventId` | `event_id` | Public (a key is recommended) | Renamed to snake_case |
| `AtParkId` | `at_park_id` | Public (a key is recommended) | Renamed to snake_case |
| `Current` | `current` | Public (a key is recommended) | Same name |
| `Price` | `price` | Public (a key is recommended) | Same name |
| `EventStart` | `start` | Public (a key is recommended) | Renamed |
| `EventEnd` | `end` | Public (a key is recommended) | Renamed |
| `Description` | `description` | Public (a key is recommended) | Same name |
| `Url` | `url` | Public (a key is recommended) | Same name |
| `UrlName` | `url_name` | Public (a key is recommended) | Renamed to snake_case |
| `Address` | `address` | Public (a key is recommended) | Same name |
| `Province` | `province` | Public (a key is recommended) | Same name |
| `PostalCode` | `postal_code` | Public (a key is recommended) | Renamed to snake_case |
| `City` | `city` | Public (a key is recommended) | Same name |
| `Country` | `country` | Public (a key is recommended) | Same name |
| `MapUrl` | `map_url` | Public (a key is recommended) | Renamed to snake_case |
| `MapUrlName` | `map_url_name` | Public (a key is recommended) | Renamed to snake_case |
| `Location` | `location` | Public (a key is recommended) | Same name |
| `EventType` | `event_type` | Public (a key is recommended) | Renamed to snake_case |

New in v2: `occurrence_id`, `modified`.


### Attendance/AddAttendance

**v2:** `POST /attendance` or `POST /events/{event_id}/occurrences/{occurrence_id}/attendance`.

**Access:** scope `attendance:write`; policy authority over the park, kingdom or event named in the body (occurrence `body.occurrence_id`, park `body.park_id`, kingdom `body.kingdom_id`); cost 1; `Idempotency-Key` required.

v2 has two routes: `POST /attendance` (a park day or any park) and `POST /events/{event_id}/occurrences/{occurrence_id}/attendance` for an event occurrence, instead of one method with optional `EventCalendarDetailId`. Both need an `Idempotency-Key`. v1 `Reactivated` is reported as a property of the created record.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |
| `MundaneId` | path or query (see explorer) | - | Carried as a path or query parameter |
| `ClassId` | `class_id` | - | Same field, snake_case |
| `Date` | `date` | - | Same field, snake_case |
| `Credits` | `credits` | - | Same field, snake_case |
| `ParkId` | `park_id` | - | Same field, snake_case |


### Attendance/RemoveAttendance

**v2:** `DELETE /attendance/{attendance_id}`.

**Access:** scope `attendance:write`; policy authority over the park, kingdom or event named in the body (occurrence attendance.occurrence_id of `path.attendance_id`, event attendance.event_id of `path.attendance_id`, park attendance.park_id of `path.attendance_id`, kingdom attendance.kingdom_id of `path.attendance_id`); cost 1.

v2 answers `404` for an unknown record.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |
| `AttendanceId` | path or query (see explorer) | - | Carried as a path or query parameter |


### Report/AttendanceForDate

**v2:** `GET /parks/{park_id}/attendance`.

**Access:** scope `attendance:read`; policy any valid application key, no signed-in user needed; cost 1.

v2 returns rows only, scoped to one park (`/parks/{park_id}/attendance`) and one `date`, ordered by kingdom, park and persona, at most 1000 rows with `meta.count` for the full number. v1's kingdom, unit and class filters have no counterpart on this route. The sign-in `note`, `entered_by` and `entered_by_id` are shown only to officers over the player's home park or kingdom and to admins.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AttendanceId` | `attendance_id` | Any application key | Renamed to snake_case |
| `MundaneId` | `player_id` | Any application key | Renamed |
| `ClassId` | `class_id` | Any application key | Renamed to snake_case |
| `Date` | `date` | Any application key | Same name |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `ParentKingdomId` | removed | - | Not carried into v2; a principality's parent is `parent_kingdom_id` on the kingdom resource. |
| `FromParkId` | `home_park_id` | Any application key | Renamed |
| `FromKingdomId` | `home_kingdom_id` | Any application key | Renamed |
| `FromParentKingdomId` | removed | - | Not carried into v2; the home kingdom's parent is `parent_kingdom_id` on the kingdom resource. |
| `EventStart`, `EventEnd` | removed | - | The occurrence's own times; read them from `GET /events/{event_id}/occurrences`. |
| `UnitName` | removed | - | Only filled when v1 was called with a unit filter, which v2 has no equivalent for. |
| `EnteredAt` | removed | - | The moment the row was typed in; v2 returns the sign-in `date` only. |
| `EventId` | `event_id` | Any application key | Renamed to snake_case |
| `EventCalendarDetailId` | `occurrence_id` | Any application key | Renamed |
| `EventName` | `event_name` | Any application key | Renamed to snake_case |
| `Credits` | `credits` | Any application key | Same name |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `FromKingdomName` | `home_kingdom_name` | Any application key | Renamed |
| `FromParkName` | `home_park_name` | Any application key | Renamed |
| `EnteredBy` | `entered_by` | Officers over the player's home park or kingdom, and admins | Renamed to snake_case |
| `EnteredById` | `entered_by_id` | Officers over the player's home park or kingdom, and admins | Renamed to snake_case |
| `Persona` | `persona` | Any application key | Same name |
| `ClassName` | `class_name` | Any application key | Renamed to snake_case |
| `AttendancePersona` | removed | - | The persona copied onto the attendance row; v2 `persona` is the player's own current persona. |
| `Note` | `note` | Officers over the player's home park or kingdom, and admins | Same name |
| `Flavor` | `flavor` | Any application key | Same name |
| `Online` | `online` | Any application key | Same name; 0/1 in v1, a boolean in v2 |


### Report/AttendanceForEvent

**v2:** `GET /events/{event_id}/occurrences/{occurrence_id}/attendance`.

**Access:** scope `attendance:read`; policy any valid application key, no signed-in user needed; cost 1.

v2 requires the event and occurrence in the path (v1 took `EventId` and `EventCalendarDetailId` as request fields). It lists at most 1000 sign-ins by persona, with `meta.count` for the full number. A draft event the caller may not manage, an unknown occurrence and an occurrence that is not the event's all answer `404`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AttendanceId` | `attendance_id` | Any application key | Renamed to snake_case |
| `EnteredAt` | removed | - | The moment the row was typed in; v2 returns the sign-in `date` only. |
| `UnitName` | removed | - | Only filled when v1 was called with a unit filter, which v2 has no equivalent for. |
| `EnteredById` | `entered_by_id` | Officers over the player's home park or kingdom, and admins | Renamed to snake_case |
| `MundaneId` | `player_id` | Any application key | Renamed |
| `ClassId` | `class_id` | Any application key | Renamed to snake_case |
| `Date` | `date` | Any application key | Same name |
| `ParkId`, `ParkName`, `KingdomName` | removed | - | Not carried on the occurrence list (`park_id`, `park_name` and `kingdom_name` are null here). |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `ParentKingdomId` | removed | - | Not carried into v2; a principality's parent is `parent_kingdom_id` on the kingdom resource. |
| `EventId` | `event_id` | Any application key | Renamed to snake_case |
| `EventCalendarDetailId` | `occurrence_id` | Any application key | Renamed |
| `Credits` | `credits` | Any application key | Same name |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `KAbbr`, `PAbbr` | removed | - | The kingdom and park abbreviations. Read them from `GET /kingdoms/{kingdom_id}` and `GET /parks/{park_id}`. |
| `Persona` | `persona` | Any application key | Same name |
| `ClassName` | `class_name` | Any application key | Renamed to snake_case |
| `Online` | `online` | Any application key | Same name; 0/1 in v1, a boolean in v2 |

New in v2: `flavor`, `home_park_id`, `home_park_name`, `home_kingdom_name`, `event_name`. The row shape also has `home_kingdom_id`, `note` and `entered_by`, but they are always null on this list.


### Report/RecentParkAttendees

**v2:** `GET /parks/{park_id}/attendance/recent-attendees`.

**Access:** scope `attendance:read`; policy any valid application key, no signed-in user needed; cost 1.

v2 lists the players who signed in at the park in the last 90 days (at most 1000, Legends left out, as in v1), each with the class and date of their latest sign-in there. v1 returned the same latest class as `ClassId` and `ClassName`; v2 renames them.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Any application key | Renamed |
| `Persona` | `persona` | Any application key | Same name |
| `ClassId` | `last_class_id` | Any application key | Renamed |
| `ClassName` | `last_class_name` | Any application key | Renamed |
| `LastSignIn` | `last_sign_in` | Any application key | Renamed to snake_case |


### Report/GetPlayerRoster

**v2:** `GET /rosters/{org_type}/{org_id}` (`kingdom` or `park`).

**Access:** scope `reports:read`; policy any valid application key, no signed-in user needed; cost 1.

v2 paginates the roster and takes its scope in the path: `org_type` (`kingdom` or `park`) replaces `Type`. Real names follow each player's own rules (an opt-in for a signed-in viewer; always for officers over the player's home park or kingdom and admins). `waivered` is for the player, those officers and admins (v1 showed it to everyone), and `banned` is for officers and admins only. `officer_roles` (the offices the player holds in the roster's own park or kingdom) is public. Unit and event rosters (v1 `Type` Unit or Event) are not here; unit members are at `/units/{unit_id}/members`. v1 returned names only to a caller with edit authority, and `Displayable` told you whether they were blanked; v2 returns `null` instead.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Any application key | Renamed |
| `GivenName` | `given_name` | Signed-in viewer when the player opted in; always the player, their officers and admins | Renamed to snake_case |
| `Surname` | `surname` | Signed-in viewer when the player opted in; always the player, their officers and admins | Same name |
| `OtherName` | removed | - | Alternate name; shown only on the profile, to the player, their officers and admins. |
| `SuspendedAt`, `Suspendator`, `SuspendatorId`, `Suspension`, `SuspensionPropagates` | removed | - | Suspension detail (when, by whom, the reason, whether it carries to other parks). The roster keeps only `suspended` and `suspended_until`; the start and reason are on the profile for the player, their officers and admins. |
| `Restricted` | removed | - | The privacy flag. v2 applies it itself (names follow the rules above) instead of reporting it; it is on the profile for the player, their officers and admins. |
| `DuesPaid` | removed | - | Dues are not on the roster. `GET /reports/rosters/dues-paid` lists paid players for officers over the park or kingdom. |
| `UnitMundaneId`, `UnitRole`, `UnitTitle` | removed | - | Only filled for a v1 unit roster; v2 has no unit roster here. |
| `Displayable` | removed | - | Told you whether names were blanked; v2 returns `null` names instead. |
| `Persona` | `persona` | Any application key | Same name |
| `Suspended` | `suspended` | Any application key | Same name; 0/1 in v1, a boolean in v2 |
| `SuspendedUntil` | `suspended_until` | Any application key | Renamed to snake_case |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `ParentKingdomId` | removed | - | The home kingdom's parent (0 for a kingdom). v2 does not repeat it; read it from `GET /kingdoms/{kingdom_id}`. |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `Waivered` | `waivered` | The player, their officers and admins | Same name; 0/1 in v1, a boolean in v2 |
| `DuesThrough` | removed | - | Dues are not on the roster (see `DuesPaid` above). |
| `PenaltyBox` | `banned` | Officers over the player's home park or kingdom, and admins | Renamed; this is the ban flag; 0/1 in v1, a boolean in v2 |
| `IsLegend` | `is_legend` | Any application key | Renamed to snake_case; 0/1 in v1, a boolean in v2 |
| `LastSignIn` | `last_sign_in` | Any application key | Renamed to snake_case |

New in v2: `active`, `officer_roles`.


### Report/Guilds

**v2:** `GET /reports/guilds`.

**Access:** scope `reports:read`; policy any signed-in user; cost 5.

v2 needs a signed-in user (the list names players) and a `kingdom_id` or `park_id`. `months` and `min_attendance` set the window and threshold; rows are cut at 2000 (`meta.truncated`). v1 also accepted a single player and week-based periods; v2 does not.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Signed-in player | Renamed |
| `Persona` | `persona` | Signed-in player | Same name |
| `ClassId` | `class_id` | Signed-in player | Renamed to snake_case |
| `ClassName` | `class_name` | Signed-in player | Renamed to snake_case |
| `AttendanceCount` | `attendance_count` | Signed-in player | Renamed to snake_case |
| `ParkId` | `park_id` | Signed-in player | Renamed to snake_case |
| `ParkName` | `park_name` | Signed-in player | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Signed-in player | Renamed to snake_case |
| `ParentKingdomId` | removed | - | Not carried into v2; a principality's parent is `parent_kingdom_id` on the kingdom resource. |
| `KingdomName` | `kingdom_name` | Signed-in player | Renamed to snake_case |


### Report/UnitSummary

**v2:** `GET /reports/unit-summary`.

**Access:** no scope (public); policy public, no credentials needed; cost 5; cached 600 s without a login.

v2 lists the largest units by roster size (at most `limit`, default 100), optionally for one kingdom or park and chosen kinds of unit; retired units are left out unless `include_retired`. It names no member other than the active captains and lords (`leader_names`).

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `UnitId` | `unit_id` | Public (a key is recommended) | Renamed to snake_case |
| `Type` | `type` | Public (a key is recommended) | Same name |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `HasHeraldry` | `has_heraldry` | Public (a key is recommended) | Renamed to snake_case; 0/1 in v1, a boolean in v2 |
| `Persona`, `UnitMundaneId` | removed | - | Only filled when v1 was asked for one player's units (`MundaneId`): that player's persona and membership row. v2 has no per-player filter here. |
| `LastActivityDate` | removed | - | Not returned. |
| `ActiveMemberCount` | removed | - | Not on this list; `GET /units/activity` carries `active_member_count` (members with a sign-in in the last twelve months). |
| `MemberCount` | `member_count` | Public (a key is recommended) | Renamed to snake_case |
| `TotalMemberCount` | `total_member_count` | Public (a key is recommended) | Renamed to snake_case |
| `LeaderNames` | `leader_names` | Public (a key is recommended) | Renamed to snake_case |
| `Url` | `url` | Public (a key is recommended) | Same name |
| `Active` | `active` | Public (a key is recommended) | Same name; was the string `Active` or `Retired`, now a boolean |


### Report/ClassMasters

**v2:** `GET /reports/class-masters`.

**Access:** scope `reports:read`; policy any signed-in user; cost 5.

v2 needs a signed-in user (the list names players). The scope (`kingdom_id` or `park_id`) is optional; with none it lists every kingdom, cut at 2000 rows (`meta.truncated`).

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Signed-in player | Renamed |
| `Persona` | `persona` | Signed-in player | Same name |
| `Date` | `date` | Signed-in player | Same name |
| `ParkId` | `park_id` | Signed-in player | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Signed-in player | Renamed to snake_case |
| `ParentKingdomId` | removed | - | Not carried into v2; a principality's parent is `parent_kingdom_id` on the kingdom resource. |
| `ParkName` | `park_name` | Signed-in player | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Signed-in player | Renamed to snake_case |
| `Rank` | `rank` | Signed-in player | Same name |
| `AwardName` | `award_name` | Signed-in player | Renamed to snake_case |
| `LastAttended` | `last_attended` | Signed-in player | Renamed to snake_case |
| `Suspended` | `suspended` | Signed-in player | Same name |
| `IsLegend` | `is_legend` | Signed-in player | Renamed to snake_case |


### Kingdom/GetKingdoms

**v2:** `GET /kingdoms`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v2 returns a plain list, ordered by name, of active kingdoms and principalities (`active=false` lists the retired ones; `q` filters by name or abbreviation). v1 returned a `Kingdoms` object keyed by kingdom id, active ones only.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `name` | Public (a key is recommended) | Renamed |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `KingdomColor` | removed | - | The kingdom's Atlas map colour (a configuration setting). It is in the public `configuration` of `GET /kingdoms/{kingdom_id}`. |
| `ParentKingdomId` | `parent_kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Active` | `active` | Public (a key is recommended) | Same name; was the string `Active`, now a boolean |


### Kingdom/GetKingdomDetails

**v2:** `GET /kingdoms/{kingdom_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v1 nested the kingdom under `KingdomInfo`; v2 returns it as `data`. `KingdomName` is `name`. `configuration` carries the kingdom's public settings (attendance and dues periods, Atlas colour and four feature flags) to every caller; dues amounts and every other setting are for officers with edit authority over the kingdom and admins, through `GET /kingdoms/{kingdom_id}/configuration`. v1 also returned the park titles and the award list inside this response; v2 serves them from `GET /kingdoms/{kingdom_id}/park-titles` and `GET /kingdoms/{kingdom_id}/awards`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `name` | Public (a key is recommended) | Renamed |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `Active` | `active` | Public (a key is recommended) | Same name; was the string `Active`, now a boolean |
| `IsPrincipality` | `is_principality` | Public (a key is recommended) | Renamed to snake_case; 0/1 in v1, a boolean in v2 |
| `ParentKingdomId` | `parent_kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Description` | `description` | Public (a key is recommended) | Same name |
| `Url` | `url` | Public (a key is recommended) | Same name |
| `KingdomConfiguration` | `configuration` | Public (a key is recommended) | The public settings only, as named properties; the full list is on `GET /kingdoms/{kingdom_id}/configuration` |
| `ParkTitles` | removed | - | Own route: `GET /kingdoms/{kingdom_id}/park-titles`. |
| `Awards` | removed | - | Own route: `GET /kingdoms/{kingdom_id}/awards`. |

New in v2: `heraldry_url`.


### Kingdom/GetParks

**v2:** `GET /parks?kingdom_id={kingdom_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v2 lists the kingdom's parks by name (`sort=title` puts the highest park title first), as a slim summary. Retired parks are left out unless `include_inactive=true` (v1 returned them with `Active`), and an empty kingdom is an empty list rather than a failure. Meeting-place and rank detail is on `GET /parks/{park_id}`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `Url`, `Directions`, `Description`, `City`, `Province` | removed | - | Park detail, not part of the summary. Read `website_url`, `directions` (plain text, where v1 sent HTML with line breaks), `description`, `city` and `province` from `GET /parks/{park_id}`. |
| `Location` | removed | - | The park's geocode JSON string; v2 gives numeric `latitude` and `longitude` on `GET /parks/{park_id}`. |
| `ParkTitleId`, `Title`, `Class` | removed | - | The park's rank title and its sort class. v2 orders the list by that rank itself and gives the title text as `park_title` on `GET /parks/{park_id}`; the kingdom's titles and their class are listed by `GET /kingdoms/{kingdom_id}/park-titles`. |
| `Active` | `active` | Public (a key is recommended) | Same name; was the string `Active`, now a boolean |
| `HasHeraldry` | removed | - | Not in the summary; `GET /parks/{park_id}` returns `heraldry_url` (or null). |

New in v2: `kingdom_name`.


### Kingdom/GetOfficers

**v2:** `GET /officers/kingdom/{kingdom_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v1 returned each officer's username and real names. v2 never returns a username or an email, and real names appear only for officers with edit authority over the kingdom, and for admins (an opt-in does not show them to other viewers).

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AuthorizationId`, `ParkId`, `KingdomId`, `EventId`, `UnitId`, `ParkName`, `KingdomName`, `EventName`, `UnitName` | removed | - | Columns of the officer's authorization grant (the permission record behind the office); mostly empty and never the office itself. v2 lists the office held. Grants are on `GET /authorizations/kingdom/{kingdom_id}` (officers only). |
| `Restricted` | removed | - | The player's privacy flag; v2 applies it to names instead of reporting it. |
| `OfficerId` | removed | - | Internal id of the officer row; a seat is addressed by role (`/officers/kingdom/{kingdom_id}/{role}`). |
| `MundaneId` | `player_id` | Public (a key is recommended) | Renamed |
| `Role` | removed | - | v1 `Role` is the authorization role (for example `create`); v2 `role` is the office held (v1 `OfficerRole`). |
| `UserName` | removed | - | v2 never returns a username. The player, or an officer with authority over them, can change it through the credentials route. |
| `GivenName` | `given_name` | Officers with edit authority over the kingdom, and admins | Renamed to snake_case |
| `Surname` | `surname` | Officers with edit authority over the kingdom, and admins | Same name |
| `Persona` | `persona` | Public (a key is recommended) | Same name |
| `OfficerRole` | `role` | Public (a key is recommended) | Renamed |


### Park/GetOfficers

**v2:** `GET /officers/park/{park_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Same as `Kingdom/GetOfficers`, for the park's offices (a vacant park is an empty list; an unknown park is `404`). Real names appear only for officers with edit authority over the park, and for admins.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AuthorizationId`, `ParkId`, `KingdomId`, `EventId`, `UnitId`, `ParkName`, `KingdomName`, `EventName`, `UnitName` | removed | - | Columns of the officer's authorization grant (the permission record behind the office); mostly empty and never the office itself. v2 lists the office held. Grants are on `GET /authorizations/park/{park_id}` (officers only). |
| `Restricted` | removed | - | The player's privacy flag; v2 applies it to names instead of reporting it. |
| `OfficerId` | removed | - | Internal id of the officer row; a seat is addressed by role (`/officers/park/{park_id}/{role}`). |
| `MundaneId` | `player_id` | Public (a key is recommended) | Renamed |
| `Role` | removed | - | v1 `Role` is the authorization role (for example `create`); v2 `role` is the office held (v1 `OfficerRole`). |
| `UserName` | removed | - | v2 never returns a username. The player, or an officer with authority over them, can change it through the credentials route. |
| `GivenName` | `given_name` | Officers with edit authority over the park, and admins | Renamed to snake_case |
| `Surname` | `surname` | Officers with edit authority over the park, and admins | Same name |
| `Persona` | `persona` | Public (a key is recommended) | Same name |
| `OfficerRole` | `role` | Public (a key is recommended) | Renamed |


### Park/GetParkShortInfo

**v2:** `GET /parks/{park_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v1 `GetParkShortInfo` returned two objects: `ParkInfo` (the park) and `KingdomInfo` (the park's kingdom, with its banner and parent data). v2 `GET /parks/{park_id}` returns the park itself with its kingdom's id and name; the rest of the kingdom is on `GET /kingdoms/{kingdom_id}`. v1's `Description` here was the kingdom's; the v2 `description` is the park's own.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkInfo.KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkInfo.ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkInfo.ParkName` | `name` | Public (a key is recommended) | Renamed |
| `ParkInfo.Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `ParkInfo.HasHeraldry` | removed | - | Replaced by `heraldry_url` (a URL, or null when none was uploaded). |
| `ParkInfo.Url` | `website_url` | Public (a key is recommended) | Renamed |
| `ParkInfo.Location` | `latitude`, `longitude` | Public (a key is recommended) | v1 returned the park's geocode as a JSON string; v2 returns numbers. |
| `ParkInfo.Active` | `active` | Public (a key is recommended) | Same name; was the string `Active`, now a boolean |
| `KingdomInfo.KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomInfo.KingdomId` | `kingdom_id` | Public (a key is recommended) | Same value as `ParkInfo.KingdomId` |
| `KingdomInfo.Abbreviation`, `KingdomInfo.IsPrincipality`, `KingdomInfo.ParentKingdomId`, `KingdomInfo.Active`, `KingdomInfo.Description`, `KingdomInfo.Url` | removed | - | These described the kingdom, not the park. Read them from `GET /kingdoms/{kingdom_id}`. |
| `KingdomInfo.HasHeraldry`, `KingdomInfo.HasBanner`, `KingdomInfo.BannerShowLogo`, `KingdomInfo.BannerVignette`, `KingdomInfo.BannerOffsetX`, `KingdomInfo.BannerOffsetY` | removed | - | The kingdom's heraldry and banner settings. The kingdom resource returns `heraldry_url`; banners have their own routes. |

New in v2: `park_title`, `heraldry_url`, `address`, `city`, `province`, `postal_code`, `map_url`, `directions`, `description`.


### Park/GetParkDetails

**v2:** `GET /parks/{park_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

`Location` and `GoogleGeocode` (JSON strings) are replaced by numeric `latitude` and `longitude`. `Directions` and `Description` were HTML with line breaks in v1; v2 returns plain text.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkName` | `name` | Public (a key is recommended) | Renamed |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `HasHeraldry` | removed | - | Replaced by `heraldry_url` (a URL, or null when none was uploaded). |
| `HasBanner`, `BannerShowLogo`, `BannerVignette`, `BannerOffsetX`, `BannerOffsetY` | removed | - | Banner settings are not on the park read; they have their own routes (`/banners/park/{park_id}`). |
| `ParkTitleId` | removed | - | Internal id of the rank title; v2 returns the title text as `park_title`. |
| `GoogleGeocode`, `Location` | `latitude`, `longitude` | Public (a key is recommended) | v1 returned stored geocode JSON strings; v2 returns numbers. |
| `ParkTitle` | `park_title` | Public (a key is recommended) | Renamed to snake_case |
| `Active` | `active` | Public (a key is recommended) | Same name; was the string `Active`, now a boolean |
| `Address` | `address` | Public (a key is recommended) | Same name |
| `City` | `city` | Public (a key is recommended) | Same name |
| `Province` | `province` | Public (a key is recommended) | Same name |
| `PostalCode` | `postal_code` | Public (a key is recommended) | Renamed to snake_case |
| `Url` | `website_url` | Public (a key is recommended) | Renamed |
| `MapUrl` | `map_url` | Public (a key is recommended) | Renamed to snake_case |
| `Directions` | `directions` | Public (a key is recommended) | Same name; v1 added `<br />` line breaks, v2 returns plain text. |
| `Description` | `description` | Public (a key is recommended) | Same name; v1 added `<br />` line breaks, v2 returns plain text. |
| `Details` | removed | - | Replaced by the v2 envelope and HTTP status codes. |

New in v2: `kingdom_name`, `heraldry_url`.


### Park/GetParkDays

**v2:** `GET /parks/{park_id}/days`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v2 returns `time` as 24-hour `HH:MM`, the wall-clock time at the park, never converted to another time zone. `alternate_location` and `online` are booleans.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkId` | path or query (see explorer) | - | Carried as a path or query parameter |

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkDayId` | `park_day_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `Recurrence` | `recurrence` | Public (a key is recommended) | Same name |
| `WeekOfMonth` | `week_of_month` | Public (a key is recommended) | Renamed to snake_case |
| `WeekDay` | `week_day` | Public (a key is recommended) | Renamed to snake_case |
| `MonthDay` | `month_day` | Public (a key is recommended) | Renamed to snake_case |
| `StartDate` | `start_date` | Public (a key is recommended) | Renamed to snake_case |
| `WeekInterval` | `week_interval` | Public (a key is recommended) | Renamed to snake_case |
| `Time` | `time` | Public (a key is recommended) | Same name |
| `Purpose` | `purpose` | Public (a key is recommended) | Same name |
| `Description` | `description` | Public (a key is recommended) | Same name |
| `AlternateLocation` | `alternate_location` | Public (a key is recommended) | Renamed to snake_case; a boolean (0/1 in v1) saying the address fields apply |
| `Address` | `address` | Public (a key is recommended) | Same name |
| `City` | `city` | Public (a key is recommended) | Same name |
| `Province` | `province` | Public (a key is recommended) | Same name |
| `PostalCode` | `postal_code` | Public (a key is recommended) | Renamed to snake_case |
| `GoogleGeocode`, `Location` | `latitude`, `longitude` | Public (a key is recommended) | Coordinates of the alternate location: v1 returned geocode JSON strings, v2 returns numbers (null when it has none). |
| `MapUrl` | `map_url` | Public (a key is recommended) | Renamed to snake_case |
| `LocationUrl` | `location_url` | Public (a key is recommended) | Renamed to snake_case |
| `Online` | `online` | Public (a key is recommended) | Same name; 0/1 in v1, a boolean in v2 |


### Search/Kingdom

**v2:** `GET /kingdoms`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

JSONService shape; v2 `GET /kingdoms?q=` shares the list resource.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |

New in v2: `abbreviation`, `parent_kingdom_id`, `active`.


### Search/Park

**v2:** `GET /parks`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

JSONService shape; v2 `GET /parks?q=`. Retired parks are left out unless `include_inactive=true` (v1 returned them with `Active`).

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `Active` | `active` | Public (a key is recommended) | Same name |

New in v2: `abbreviation`.


### Search/Unit

**v2:** `GET /units`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

JSONService shape; v2 `GET /units?q=`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `UnitId` | `unit_id` | Public (a key is recommended) | Renamed to snake_case |
| `Type` | `type` | Public (a key is recommended) | Same name |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `HasHeraldry` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |
| `Url` | removed | - | Not exposed in v2. |



### SearchService/Kingdom

**v2:** `GET /kingdoms`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

The web search service (`orkservice/Search/SearchService.php`) shape, same data as `Search/Kingdom`; v2 `GET /kingdoms?q=` shares the list resource.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |

New in v2: `abbreviation`, `parent_kingdom_id`, `active`.


### SearchService/Park

**v2:** `GET /parks`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

The web search service (`orkservice/Search/SearchService.php`) shape, same data as `Search/Park`; v2 `GET /parks?q=`. Retired parks are left out unless `include_inactive=true` (v1 returned them with `Active`).

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `Active` | `active` | Public (a key is recommended) | Same name |

New in v2: `abbreviation`.


### SearchService/Unit

**v2:** `GET /units`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

The web search service (`orkservice/Search/SearchService.php`) shape, same data as `Search/Unit`; v2 `GET /units?q=`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `UnitId` | `unit_id` | Public (a key is recommended) | Renamed to snake_case |
| `Type` | `type` | Public (a key is recommended) | Same name |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `HasHeraldry` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |
| `Url` | removed | - | Not exposed in v2. |

### Search/Location

**v2:** `GET /search/locations`.

**Access:** no scope (public); policy public, no credentials needed; cost 1.

v2 `GET /search/locations` returns at most 4 kingdoms, 4 parks and 4 events; events are those with an occurrence on `date` (today when omitted).

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkName` | `park_name` | Public (a key is recommended) | Renamed to snake_case |
| `EventId` | `event_id` | Public (a key is recommended) | Renamed to snake_case |
| `EventName` | `event_name` | Public (a key is recommended) | Renamed to snake_case |
| `EventCalendarDetailId` | `occurrence_id` | Public (a key is recommended) | Renamed |
| `LocationName` | `label` | Public (a key is recommended) | Renamed |
| `ShortName` | `name` | Public (a key is recommended) | Renamed |
| `Type` | `kind` | Public (a key is recommended) | Renamed; lower case (`kingdom`, `park`, `event`). |

New in v2: `active`.


### Map/Geocode

**v2:** `GET /geocode`.

**Access:** scope `account`; policy any signed-in user; cost 25.

v2 `GET /geocode` needs a signed-in player, and each player has a daily allowance of lookups. An address that matches nothing is `404`.

Request fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `address` | query parameter `address` | Signed-in player | Same name; 3 to 200 characters. |

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Address` | `address` | Signed-in player | Same name |
| `City` | `city` | Signed-in player | Same name |
| `Province` | `province` | Signed-in player | Same name |
| `PostalCode` | `postal_code` | Signed-in player | Renamed to snake_case |
| `Location` | `latitude`, `longitude`, `location_type` | Signed-in player | v1 returned the geocoder's geometry object; v2 returns numeric coordinates and how exact the match is. |
| `Geocode` | removed | - | The geocoder's full answer is not returned in v2. |


### Park/PlayAmtgard

**v2:** `GET /parks/nearby`.

**Access:** no scope (public); policy public, no credentials needed; cost 5; cached 300 s without a login.

v1 returned up to `limit` (default 12) park days of active parks within `distance` miles (default 25) of a point, between `start` and `end`, soonest first. v2 `GET /parks/nearby` takes `lat`, `lng`, `distance_km`, `from`, `to` and `limit`, and returns those days with the date of the meeting and `distance_km`, in kilometres (v1 `Distance` was in miles).

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkdayId` | `park_day_id` | Public (a key is recommended) | Renamed |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkName` | `park_name` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `Recurrence` | `recurrence` | Public (a key is recommended) | Same name |
| `WeekOfMonth`, `WeekDay`, `MonthDay` | removed | - | The recurrence rule. v2 returns the concrete `date` of the meeting; the rule is on `GET /parks/{park_id}/days`. |
| `AlternateLocation`, `Address`, `City`, `Province`, `PostalCode`, `GoogleGeocode`, `Latitude`, `Longitude`, `Location`, `MapUrl`, `LocationUrl` | removed | - | Where the day meets. This feed is a lightweight list (only the distance is returned); the meeting place is on `GET /parks/{park_id}/days` and `GET /parks/{park_id}`. |
| `Time` | `time` | Public (a key is recommended) | Same name |
| `Purpose` | `purpose` | Public (a key is recommended) | Same name |
| `Description` | `description` | Public (a key is recommended) | Same name |
| `Distance` | `distance_km` | Public (a key is recommended) | Renamed; kilometres, where v1 was miles |
| `NextDay` | `date` | Public (a key is recommended) | Renamed; the date of the meeting |

New in v2: `online`.


### Heraldry/GetHeraldryUrl

**v2:** `GET /heraldry/{owner_type}/{owner_id}` (`player`, `park`, `kingdom`, `unit` or `event`).

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v1 took an entity type and id as parameters. v2 takes them in the path (`/heraldry/{owner_type}/{owner_id}`) and returns `has_heraldry` with `url` (null when there is none).

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Url` | `url` | Public (a key is recommended) | Same name |

New in v2: `has_heraldry`.


### IdpIntegration/BeginClaimOrkMail

**v2:** `POST /idp/claims`.

**Access:** scope `idp:integration`; policy any valid application key, no signed-in user needed; cost 5; `Idempotency-Key` optional.

v2 `POST /idp/claims` is for the identity provider's own key only.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Status`, `Error`, `Detail`, `Code`, `Details` | removed | - | Replaced by the v2 envelope and HTTP status codes. A refused request is `403`, not `Status` 5 inside HTTP 200. |
| the identity provider's claim fields (`IdpUserId` and the signed challenge) | the same fields in snake_case in the request body | Key with the `idp:integration` scope | The route is for the identity provider's own key only. |


### IdpIntegration/ValidateClaimOrkCode

**v2:** `POST /idp/claims/verify`.

**Access:** scope `idp:integration`; policy any valid application key, no signed-in user needed; cost 1; `Idempotency-Key` optional.

v2 `POST /idp/claims/verify` is for the identity provider's own key only.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `IdpUserId` | `idp_user_id` | - | Same field, snake_case |
| `MundaneId` | path or query (see explorer) | - | Carried as a path or query parameter |
| `Code` | `code` | - | Same field, snake_case |


### EraPhoenice/GetDate

**v2:** `GET /era-phoenice?date={date}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### EraPhoenice/GetHolidays

**v2:** `GET /era-phoenice/holidays`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 86400 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### EraPhoenice/GetToday

**v2:** `GET /era-phoenice`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Live/GetRecent

**v2:** `GET /live/recent`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 10 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Live/GetStats

**v2:** `GET /live/stats`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 30 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Weather/GetArchiveForCoords

**v2:** `GET /weather/archive?lat={lat}&lng={lng}&date={date}`.

**Access:** scope `attendance:read`; policy any signed-in user; cost 5.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Weather/GetArchiveForPark

**v2:** `GET /weather/archive?park_id={park_id}&date={date}`.

**Access:** scope `attendance:read`; policy any signed-in user; cost 5.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Weather/GetDailySummary

**v2:** `GET /weather/summary`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Weather/GetForecastForPark

**v2:** `GET /parks/{park_id}/weather`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Weather/GetFreshnessPhrase

**v2:** `GET /weather/freshness`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Weather/GetPlayForDate

**v2:** `GET /weather/play`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Weather/GetStripSeverities

**v2:** `GET /weather/severities`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |


### Weather/GetUpcomingEventsWithForecast

**v2:** `GET /weather/upcoming-events`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text. |

