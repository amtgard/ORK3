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
- **IdP** calls [IdpIntegration/BeginClaimOrkMail](#idpintegration-beginclaimorkmail), [IdpIntegration/ValidateClaimOrkCode](#idpintegration-validateclaimorkcode).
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
| [Report/GetPlayerRoster](#report-getplayerroster) | jsork | GET `/kingdoms/{id}/players` or `/parks/{id}/players` (paginated) |
| [Report/Guilds](#report-guilds), [Report/UnitSummary](#report-unitsummary), [Report/ClassMasters](#report-classmasters) | mORK, jsork | GET `/reports/guilds`, `/reports/unit-summary`, `/reports/class-masters` |
| [Kingdom/GetKingdoms](#kingdom-getkingdoms) | mORK, jsork, Listmancer | GET `/kingdoms` |
| [Kingdom/GetKingdomDetails](#kingdom-getkingdomdetails) | mORK, jsork | GET `/kingdoms/{id}` |
| [Kingdom/GetParks](#kingdom-getparks) | mORK, jsork, BlackspireWaiver | GET `/kingdoms/{id}/parks` |
| [Kingdom/GetOfficers](#kingdom-getofficers), [Park/GetOfficers](#park-getofficers) | BlackspireWaiver | GET `/kingdoms/{id}/officers`, `/parks/{id}/officers` |
| [Park/GetParkShortInfo](#park-getparkshortinfo), [Park/GetParkDetails](#park-getparkdetails) | mORK, Listmancer | GET `/parks/{id}` |
| [Park/GetParkDays](#park-getparkdays) | mORK, felfrost.ca | GET `/parks/{id}/days` |
| [Search/Kingdom](#search-kingdom), [Search/Park](#search-park), [Search/Unit](#search-unit), [Search/Location](#search-location), [SearchService/Kingdom](#searchservice-kingdom), [SearchService/Park](#searchservice-park), [SearchService/Unit](#searchservice-unit) | web UI | GET `/kingdoms?q=`, `/parks?q=`, `/units?q=`, `/search/locations` |
| [Map/Geocode](#map-geocode) | browser clients | GET `/geocode` (login required) |
| [Park/PlayAmtgard](#park-playamtgard) | browser clients | GET `/parks/nearby` |
| [Heraldry/GetHeraldryUrl](#heraldry-getheraldryurl) | browser clients | GET `/{entity}/{id}/heraldry` |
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

v1 returned `null` for both a real logout and a malformed token. v2 answers `204` when the session is ended and a problem document when it is not.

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
| `Detail` | removed | - | Replaced by the v2 envelope and HTTP status codes. |

New in v2: `scope_name`, `modified`.


### Player/GetPlayer

**v2:** `GET /players/{player_id}`.

**Access:** scope `players:read`; policy any valid application key, no signed-in user needed (player `path.player_id`); cost 1.

v1 returned the username, email and about fifty website presentation settings in one object. v2 returns the profile only. Real names and email follow the player's own opt-in and need a signed-in viewer; flags such as waiver, restriction and suspension detail are for the player, their officers and admins. A restricted player is still found: only their names and email are hidden.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Any application key | Renamed |
| `GivenName` | `given_name` | Signed-in viewer when the player opted in; always the player, their officers and admins | Renamed to snake_case |
| `Surname` | `surname` | Signed-in viewer when the player opted in; always the player, their officers and admins | Same name |
| `OtherName` | `other_name` | Signed-in viewer when the player opted in; always the player, their officers and admins | Renamed to snake_case |
| `UserName` | removed | - | v2 never returns a username. The player, or an officer with authority over them, can change it through the credentials route. |
| `PronounId`, `PronounCustom`, `PronounText`, `PronounCustomText` | removed | - | Folded into `pronouns` (free text). |
| `Persona` | `persona` | Any application key | Same name |
| `Suspended` | `suspended` | Any application key | Same name |
| `SuspendedAt` | `suspended_at` | The player, their officers and admins | Renamed to snake_case |
| `SuspendedUntil` | `suspended_until` | The player, their officers and admins | Renamed to snake_case |
| `Suspension`, `BasicFonts`, `DyslexiaFonts`, `Company` | removed | - | Not exposed in v2. |
| `Email` | `email` | Signed-in viewer when the player opted in; always the player, their officers and admins | Same name |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `Restricted` | `restricted` | The player, their officers and admins | Same name |
| `Waivered` | `waivered` | The player, their officers and admins | Same name |
| `Waiver`, `WaiverExt`, `DuesThrough`, `LastDuesThrough`, `DuesPaidList` | removed | - | Waiver files and dues are separate v2 resources; they need a signed-in officer or the player. |
| `ReeveQualified`, `ReeveQualifiedUntil`, `CorporaQualified`, `CorporaQualifiedUntil`, `PenaltyBox`, `IsNewPlayer` | removed | - | Derived or legacy flag; not carried into v2. |
| `HasHeraldry`, `Heraldry`, `HasImage`, `Image`, `HasBanner`, `BannerShowLogo`, `BannerVignette`, `BannerOffsetX`, `BannerOffsetY` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |
| `Active` | `active` | Any application key | Same name |
| `IsLegend` | `is_legend` | Any application key | Renamed to snake_case |
| `LegendYear` | `legend_year` | Any application key | Renamed to snake_case |
| `PasswordExpires` | removed | - | Credential detail is not returned in v2. |
| `ParkMemberSince` | `park_member_since` | Any application key | Renamed to snake_case |
| `AboutPersona` | `about_persona` | Any application key | Renamed to snake_case |
| `AboutStory` | `about_story` | Any application key | Renamed to snake_case |
| `ColorPrimary`, `ColorAccent`, `ColorSecondary`, `HeroGradient`, `HeroOverlay`, `NamePrefix`, `NameSuffix`, `SuffixComma`, `PhotoFocusX`, `PhotoFocusY`, `PhotoFocusSize`, `ShowBeltline`, `ShowFeastPrefs`, `PronunciationGuide`, `ShowMundaneFirst`, `ShowMundaneLast`, `ShowEmail`, `MilestoneConfig`, `NameFont`, `NameShadow`, `BeltDisplay` | removed | - | Website presentation setting; not part of the data API. |

New in v2: `pronouns`, `heraldry_url`, `image_url`, `suspension_reason`.


### Player/GetPlayerClasses

**v2:** `GET /players/{player_id}/classes`.

**Access:** scope `players:read`; policy any valid application key, no signed-in user needed (player `path.player_id`); cost 1; cached 60 s without a login (private cache only).

v1 returned an object keyed by class id with the credit data under each. v2 returns an array of rows, each carrying `class_id`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `1`, `2`, `3`, `4`, `5`, `6`, `7`, `8`, `9`, `10`, `11`, `12`, `14`, `15`, `16`, `17` | removed | - | Not exposed in v2. |

New in v2: `class_id`, `class_name`, `weeks`, `attendances`, `credits`, `bonus_credits`, `reconciled_credits`.


### Player/AttendanceForPlayer

**v2:** `GET /players/{player_id}/attendance`.

**Access:** scope `attendance:read`; policy any valid application key, no signed-in user needed (player `path.player_id`); cost 1.

v2 is paginated (`limit`, `cursor`, follow `links.next`). v1 returned every row in one response.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AttendanceId` | `attendance_id` | Any application key | Renamed to snake_case |
| `EnteredById` | `entered_by_id` | Any application key | Renamed to snake_case |
| `EnteredBy` | `entered_by` | Any application key | Renamed to snake_case |
| `EnteredAt`, `EventParkId`, `EventKingdomId`, `EventParkName`, `EventKingdomName` | removed | - | Not exposed in v2. |
| `EntryMethod` | `entry_method` | Any application key | Renamed to snake_case |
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
| `Online` | `online` | Any application key | Same name |

New in v2: `note`.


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
| `KingdomAwardName`, `CustomAwardName`, `IsPseudoLadder`, `AliasAwardId`, `AliasAwardName`, `AliasPeerage` | removed | - | Not exposed in v2. |
| `IsLadder` | `is_ladder` | Any application key | Renamed to snake_case |
| `IsTitle` | `is_title` | Any application key | Renamed to snake_case |
| `TitleClass` | `title_class` | Any application key | Renamed to snake_case |
| `OfficerRole` | `officer_role` | Any application key | Renamed to snake_case |
| `Peerage` | `peerage` | Any application key | Same name |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `EventName` | `event_name` | Any application key | Renamed to snake_case |
| `GivenBy` | `given_by` | Any application key | Renamed to snake_case |
| `EnteredById` | `entered_by_id` | Any application key | Renamed to snake_case |
| `EnteredBy` | `entered_by` | Any application key | Renamed to snake_case |


### Player/UpdatePlayer

**v2:** `PATCH /players/{player_id}`.

**Access:** scope `players:write`; policy the player themself, an officer with edit authority over the player's home park or kingdom, or an ORK admin (player `path.player_id`); cost 1; body at most 64 KiB.

v2 `PATCH /players/{player_id}` changes only the fields you send; the waiver has its own route (`PUT /players/{player_id}/waiver`). Writes need an `Idempotency-Key` header (retries replay the stored answer for 24 hours) and a key that acts for the player, or a key plus a Bearer token with authority. Changing another player's standing, username or password follows the officer-authority rules; a park officer cannot change a kingdom officer's account.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | path or query (see explorer) | - | Carried as a path or query parameter |
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |
| `OtherName` | `other_name` | - | Same field, snake_case |


### Player/CreatePlayer

**v2:** `POST /players`.

**Access:** scope `players:write`; policy create authority over the park (id `body.park_id`); cost 1; `Idempotency-Key` required; body at most 8 KiB.

v2 `POST /players` needs an `Idempotency-Key`. A duplicate username is `409` rather than a flat failure with text.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |
| `ParkId` | `park_id` | - | Same field, snake_case |
| `UserName` | `username` | - | Same field, snake_case |
| `Persona` | `persona` | - | Same field, snake_case |
| `GivenName` | `given_name` | - | Same field, snake_case |
| `Surname` | `surname` | - | Same field, snake_case |
| `Email` | `email` | - | Same field, snake_case |


### Player/SetImage

**v2:** `PUT /players/{player_id}/image`.

**Access:** scope `media:write`; policy any of: the player themself (player `path.player_id`); or officer with edit authority over the player's home park or its kingdom, or an ORK admin (player `path.player_id`); cost 1; body at most 1016384 bytes.

v2 `PUT /players/{player_id}/image` takes the image as the request body, not as a base64 request field.

Request fields seen in v1 calls:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | path or query (see explorer) | - | Carried as a path or query parameter |
| `Token` | `Authorization: Bearer` header | Signed-in player | The token moves to a header; never in the URL. |


### SearchService/Player

**v2:** `GET /players`.

**Access:** scope `players:read`; policy any valid application key, no signed-in user needed; cost 1.

v1 returned the username and real names in each result. v2 summaries never include a username, email or real name, and need a key. Suspended and retired players are left out unless you ask for them and are allowed to see them.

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
| `PenaltyBox` | removed | - | Derived or legacy flag; not carried into v2. |
| `Active` | `active` | Any application key | Same name |
| `Legend` | `is_legend` | Any application key | Renamed |
| `KAbbr`, `PAbbr` | removed | - | Use the park or kingdom resource for abbreviations. |
| `Suspended` | `suspended` | Any application key | Same name |

New in v2: `banned`.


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
| `PenaltyBox` | removed | - | Derived or legacy flag; not carried into v2. |
| `Active` | `active` | Any application key | Same name |
| `Legend` | `is_legend` | Any application key | Renamed |
| `KAbbr`, `PAbbr` | removed | - | Use the park or kingdom resource for abbreviations. |
| `Suspended` | `suspended` | Any application key | Same name |

New in v2: `banned`.


### SearchService/Event

**v2:** `GET /events`.

**Access:** no scope (public); policy public, no credentials needed; cost 1.

v2 `GET /events?q=` returns events with the next occurrence's id and dates as UTC instants or offset-free local times as described under Time.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `EventId` | `event_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkName` | `park_name` | Public (a key is recommended) | Renamed to snake_case |
| `Persona`, `UnitName`, `NextDate`, `NextDetailId`, `ShortDescription`, `RsvpGoing`, `RsvpInterested`, `RsvpTotal`, `EventType` | removed | - | Not exposed in v2. |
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
| `Persona`, `UnitName`, `NextDate`, `NextDetailId`, `ShortDescription`, `RsvpGoing`, `RsvpInterested`, `RsvpTotal`, `EventType` | removed | - | Not exposed in v2. |
| `HasHeraldry`, `HasBanner`, `BannerShowLogo`, `BannerVignette`, `BannerOffsetX`, `BannerOffsetY` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |


### Event/GetEventDetails

**v2:** `GET /events/{event_id}/occurrences`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 60 s without a login.

v1 returned every occurrence of an event in one response, with the start and end as server-local strings. v2 lists occurrences (`/events/{event_id}/occurrences`) with offset-free local start and end times.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `EventCalendarDetailId` | `occurrence_id` | Public (a key is recommended) | Renamed |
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
| `Geocode` | removed | - | Not exposed in v2. |
| `Location` | `location` | Public (a key is recommended) | Same name |
| `MapURL` | `map_url` | Public (a key is recommended) | Renamed to snake_case |
| `MapUrlName` | `map_url_name` | Public (a key is recommended) | Renamed to snake_case |
| `Modified` | `modified` | Public (a key is recommended) | Same name |

New in v2: `event_type`.


### Search/CalendarDetail

**v2:** `GET /occurrences/{occurrence_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1.

v1 returned `Description` percent-encoded (`%20`) on the bridge variant. v2 returns plain text.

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

v2 returns rows only, scoped to one park and one `date`, and is paginated.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AttendanceId` | `attendance_id` | Any application key | Renamed to snake_case |
| `MundaneId` | `player_id` | Any application key | Renamed |
| `ClassId` | `class_id` | Any application key | Renamed to snake_case |
| `Date` | `date` | Any application key | Same name |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `ParentKingdomId` | removed | - | Always null in v1 reports; not carried into v2. |
| `FromParkId` | `home_park_id` | Any application key | Renamed |
| `FromKingdomId` | `home_kingdom_id` | Any application key | Renamed |
| `FromParentKingdomId`, `EventStart`, `EventEnd`, `UnitName`, `EnteredAt` | removed | - | Not exposed in v2. |
| `EventId` | `event_id` | Any application key | Renamed to snake_case |
| `EventCalendarDetailId` | `occurrence_id` | Any application key | Renamed |
| `EventName` | `event_name` | Any application key | Renamed to snake_case |
| `Credits` | `credits` | Any application key | Same name |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `FromKingdomName` | `home_kingdom_name` | Any application key | Renamed |
| `FromParkName` | `home_park_name` | Any application key | Renamed |
| `EnteredBy` | `entered_by` | Any application key | Renamed to snake_case |
| `EnteredById` | `entered_by_id` | Any application key | Renamed to snake_case |
| `Persona` | `persona` | Any application key | Same name |
| `ClassName` | `class_name` | Any application key | Renamed to snake_case |
| `AttendancePersona` | `persona` | Any application key | Renamed |
| `Note` | `note` | Any application key | Same name |
| `Flavor` | `flavor` | Any application key | Same name |
| `Online` | `online` | Any application key | Same name |


### Report/AttendanceForEvent

**v2:** `GET /events/{event_id}/occurrences/{occurrence_id}/attendance`.

**Access:** scope `attendance:read`; policy any valid application key, no signed-in user needed; cost 1.

v2 requires the event and occurrence in the path.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AttendanceId` | `attendance_id` | Any application key | Renamed to snake_case |
| `EnteredAt`, `UnitName` | removed | - | Not exposed in v2. |
| `EnteredById` | `entered_by_id` | Any application key | Renamed to snake_case |
| `MundaneId` | `player_id` | Any application key | Renamed |
| `ClassId` | `class_id` | Any application key | Renamed to snake_case |
| `Date` | `date` | Any application key | Same name |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `ParentKingdomId` | removed | - | Always null in v1 reports; not carried into v2. |
| `EventId` | `event_id` | Any application key | Renamed to snake_case |
| `EventCalendarDetailId` | `occurrence_id` | Any application key | Renamed |
| `Credits` | `credits` | Any application key | Same name |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `KAbbr`, `PAbbr` | removed | - | Use the park or kingdom resource for abbreviations. |
| `Persona` | `persona` | Any application key | Same name |
| `ClassName` | `class_name` | Any application key | Renamed to snake_case |
| `Online` | `online` | Any application key | Same name |

New in v2: `flavor`, `home_park_id`, `home_park_name`, `home_kingdom_id`, `home_kingdom_name`, `event_name`, `note`, `entered_by`.


### Report/RecentParkAttendees

**v2:** `GET /parks/{park_id}/attendance/recent-attendees`.

**Access:** scope `attendance:read`; policy any valid application key, no signed-in user needed; cost 1.

v2 adds the last class each attendee played.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Any application key | Renamed |
| `Persona` | `persona` | Any application key | Same name |
| `ClassId`, `ClassName` | removed | - | Not exposed in v2. |
| `LastSignIn` | `last_sign_in` | Any application key | Renamed to snake_case |

New in v2: `last_class_id`, `last_class_name`.


### Report/GetPlayerRoster

**v2:** `GET /kingdoms/{kingdom_id}/players` or `GET /parks/{park_id}/players`.

**Access:** scope `reports:read`; policy any valid application key, no signed-in user needed; cost 1.

v2 splits the roster in two routes (`/kingdoms/{kingdom_id}/players` and `/parks/{park_id}/players`) and paginates. v2 has no `Type` parameter; the scope is in the path. Real names, `waivered`, `banned` and `officer_roles` need a signed-in officer.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Any application key | Renamed |
| `GivenName` | `given_name` | Signed-in viewer when the player opted in; always the player, their officers and admins | Renamed to snake_case |
| `Surname` | `surname` | Signed-in viewer when the player opted in; always the player, their officers and admins | Same name |
| `OtherName`, `SuspendedAt`, `Suspendator`, `SuspendatorId`, `Suspension`, `SuspensionPropagates`, `Restricted`, `DuesPaid`, `UnitMundaneId`, `UnitRole`, `UnitTitle`, `Displayable` | removed | - | Not exposed in v2. |
| `Persona` | `persona` | Any application key | Same name |
| `Suspended` | `suspended` | Any application key | Same name |
| `SuspendedUntil` | `suspended_until` | The player, their officers and admins | Renamed to snake_case |
| `ParkId` | `park_id` | Any application key | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Any application key | Renamed to snake_case |
| `ParentKingdomId` | removed | - | Always null in v1 reports; not carried into v2. |
| `ParkName` | `park_name` | Any application key | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Any application key | Renamed to snake_case |
| `Waivered` | `waivered` | The player, their officers and admins | Same name |
| `DuesThrough` | removed | - | Waiver files and dues are separate v2 resources; they need a signed-in officer or the player. |
| `PenaltyBox` | removed | - | Derived or legacy flag; not carried into v2. |
| `IsLegend` | `is_legend` | Any application key | Renamed to snake_case |
| `LastSignIn` | `last_sign_in` | Any application key | Renamed to snake_case |

New in v2: `active`, `officer_roles`, `banned`.


### Report/Guilds

**v2:** `GET /reports/guilds`.

**Access:** scope `reports:read`; policy any signed-in user; cost 5.

v2 states its scope explicitly instead of defaulting to everything.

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
| `ParentKingdomId` | removed | - | Always null in v1 reports; not carried into v2. |
| `KingdomName` | `kingdom_name` | Signed-in player | Renamed to snake_case |


### Report/UnitSummary

**v2:** `GET /reports/unit-summary`.

**Access:** no scope (public); policy public, no credentials needed; cost 5; cached 600 s without a login.

Same shape of change as `Report/Guilds`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `UnitId` | `unit_id` | Public (a key is recommended) | Renamed to snake_case |
| `Type` | `type` | Public (a key is recommended) | Same name |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `HasHeraldry` | `has_heraldry` | Public (a key is recommended) | Renamed to snake_case |
| `Persona`, `LastActivityDate`, `ActiveMemberCount`, `UnitMundaneId` | removed | - | Not exposed in v2. |
| `MemberCount` | `member_count` | Public (a key is recommended) | Renamed to snake_case |
| `TotalMemberCount` | `total_member_count` | Public (a key is recommended) | Renamed to snake_case |
| `LeaderNames` | `leader_names` | Public (a key is recommended) | Renamed to snake_case |
| `Url` | `url` | Public (a key is recommended) | Same name |
| `Active` | `active` | Public (a key is recommended) | Same name |


### Report/ClassMasters

**v2:** `GET /reports/class-masters`.

**Access:** scope `reports:read`; policy any signed-in user; cost 5.

Same shape of change as `Report/Guilds`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `MundaneId` | `player_id` | Signed-in player | Renamed |
| `Persona` | `persona` | Signed-in player | Same name |
| `Date` | `date` | Signed-in player | Same name |
| `ParkId` | `park_id` | Signed-in player | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Signed-in player | Renamed to snake_case |
| `ParentKingdomId` | removed | - | Always null in v1 reports; not carried into v2. |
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

v2 returns a plain list. v1's wrapper keys (`Ours`, `Shape`, `Details`) are gone. `ParentKingdomId` is now reported from the right column.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `name` | Public (a key is recommended) | Renamed |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `KingdomColor` | removed | - | Not exposed in v2. |
| `ParentKingdomId` | `parent_kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Active` | `active` | Public (a key is recommended) | Same name |


### Kingdom/GetKingdomDetails

**v2:** `GET /kingdoms/{kingdom_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

`KingdomName` is `name`. `configuration` carries the kingdom settings a client needs, and only for signed-in viewers allowed to see them.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `name` | Public (a key is recommended) | Renamed |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `Active` | `active` | Public (a key is recommended) | Same name |
| `IsPrincipality` | `is_principality` | Public (a key is recommended) | Renamed to snake_case |
| `ParentKingdomId` | `parent_kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Description` | `description` | Public (a key is recommended) | Same name |
| `Url` | `url` | Public (a key is recommended) | Same name |

New in v2: `heraldry_url`, `configuration`.


### Kingdom/GetParks

**v2:** `GET /kingdoms/{kingdom_id}/parks`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v2 reports the park's own kingdom. Park titles and class are on the park resource.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `Name` | `name` | Public (a key is recommended) | Same name |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `Location`, `Url`, `Directions`, `Description`, `ParkTitleId`, `Title`, `Class`, `City`, `Province` | removed | - | Not exposed in v2. |
| `Active` | `active` | Public (a key is recommended) | Same name |
| `HasHeraldry` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |

New in v2: `kingdom_name`.


### Kingdom/GetOfficers

**v2:** `GET /kingdoms/{kingdom_id}/officers`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v1 returned each officer's username and real names. v2 never returns a username or an email, and real names appear only for officers with edit authority over the kingdom, and for admins.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AuthorizationId`, `ParkId`, `KingdomId`, `EventId`, `UnitId`, `ParkName`, `KingdomName`, `EventName`, `UnitName`, `Restricted`, `OfficerId` | removed | - | Not exposed in v2. |
| `MundaneId` | `player_id` | Public (a key is recommended) | Renamed |
| `Role` | removed | - | v1 `Role` is the authorization role (for example `create`); v2 `role` is the office held (v1 `OfficerRole`). |
| `UserName` | removed | - | v2 never returns a username. The player, or an officer with authority over them, can change it through the credentials route. |
| `GivenName` | `given_name` | Signed-in viewer when the player opted in; always the player, their officers and admins | Renamed to snake_case |
| `Surname` | `surname` | Signed-in viewer when the player opted in; always the player, their officers and admins | Same name |
| `Persona` | `persona` | Public (a key is recommended) | Same name |
| `OfficerRole` | `role` | Public (a key is recommended) | Renamed |


### Park/GetOfficers

**v2:** `GET /parks/{park_id}/officers`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Same as `Kingdom/GetOfficers`. v2 requires a real park.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `AuthorizationId`, `ParkId`, `KingdomId`, `EventId`, `UnitId`, `ParkName`, `KingdomName`, `EventName`, `UnitName`, `Restricted`, `OfficerId` | removed | - | Not exposed in v2. |
| `MundaneId` | `player_id` | Public (a key is recommended) | Renamed |
| `Role` | removed | - | v1 `Role` is the authorization role (for example `create`); v2 `role` is the office held (v1 `OfficerRole`). |
| `UserName` | removed | - | v2 never returns a username. The player, or an officer with authority over them, can change it through the credentials route. |
| `GivenName` | `given_name` | Signed-in viewer when the player opted in; always the player, their officers and admins | Renamed to snake_case |
| `Surname` | `surname` | Signed-in viewer when the player opted in; always the player, their officers and admins | Same name |
| `Persona` | `persona` | Public (a key is recommended) | Same name |
| `OfficerRole` | `role` | Public (a key is recommended) | Renamed |


### Park/GetParkShortInfo

**v2:** `GET /parks/{park_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v1 `GetParkShortInfo` mostly returned kingdom data under a park id (an odd v1 shape). v2 `GET /parks/{park_id}` returns the park itself with its kingdom's id and name.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `HasHeraldry`, `HasBanner`, `BannerShowLogo`, `BannerVignette`, `BannerOffsetX`, `BannerOffsetY` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |
| `IsPrincipality`, `ParentKingdomId`, `Url` | removed | - | Not exposed in v2. |
| `Active` | `active` | Public (a key is recommended) | Same name |
| `Description` | `description` | Public (a key is recommended) | Same name |

New in v2: `park_id`, `name`, `park_title`, `heraldry_url`, `website_url`, `address`, `city`, `province`, `postal_code`, `map_url`, `latitude`, `longitude`, `directions`.


### Park/GetParkDetails

**v2:** `GET /parks/{park_id}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

`Location` and `GoogleGeocode` (JSON strings) are replaced by numeric `latitude` and `longitude`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkName` | `name` | Public (a key is recommended) | Renamed |
| `Abbreviation` | `abbreviation` | Public (a key is recommended) | Same name |
| `HasHeraldry`, `HasBanner`, `BannerShowLogo`, `BannerVignette`, `BannerOffsetX`, `BannerOffsetY` | removed | - | v2 returns `heraldry_url` or `image_url` (or null) instead of flags and offsets. |
| `ParkTitleId`, `GoogleGeocode`, `Location` | removed | - | Not exposed in v2. |
| `ParkTitle` | `park_title` | Public (a key is recommended) | Renamed to snake_case |
| `Active` | `active` | Public (a key is recommended) | Same name |
| `Address` | `address` | Public (a key is recommended) | Same name |
| `City` | `city` | Public (a key is recommended) | Same name |
| `Province` | `province` | Public (a key is recommended) | Same name |
| `PostalCode` | `postal_code` | Public (a key is recommended) | Renamed to snake_case |
| `Url` | `website_url` | Public (a key is recommended) | Renamed |
| `MapUrl` | `map_url` | Public (a key is recommended) | Renamed to snake_case |
| `Directions` | `directions` | Public (a key is recommended) | Same name |
| `Description` | `description` | Public (a key is recommended) | Same name |
| `Details` | removed | - | Replaced by the v2 envelope and HTTP status codes. |

New in v2: `kingdom_name`, `heraldry_url`, `latitude`, `longitude`.


### Park/GetParkDays

**v2:** `GET /parks/{park_id}/days`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v1 returned `Time` as a server-local string; v2 returns an offset-free local time of day in the park's own time zone. `Online` is `online`.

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
| `AlternateLocation` | `alternate_location` | Public (a key is recommended) | Renamed to snake_case |
| `Address` | `address` | Public (a key is recommended) | Same name |
| `City` | `city` | Public (a key is recommended) | Same name |
| `Province` | `province` | Public (a key is recommended) | Same name |
| `PostalCode` | `postal_code` | Public (a key is recommended) | Renamed to snake_case |
| `GoogleGeocode`, `Location` | removed | - | Not exposed in v2. |
| `MapUrl` | `map_url` | Public (a key is recommended) | Renamed to snake_case |
| `LocationUrl` | `location_url` | Public (a key is recommended) | Renamed to snake_case |
| `Online` | `online` | Public (a key is recommended) | Same name |

New in v2: `latitude`, `longitude`.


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

JSONService shape; v2 `GET /parks?q=`.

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

The web search service (`orkservice/Search/SearchService.php`) shape, same data as `Search/Park`; v2 `GET /parks?q=`.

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

v2 `GET /search/locations` is bounded.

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
| `LocationName`, `ShortName`, `Type` | removed | - | Not exposed in v2. |

New in v2: `kind`, `name`, `label`, `active`.


### Map/Geocode

**v2:** see the v2 explorer; this call has no operation in the current map yet.

v1 used only `address`. v2 `GET /geocode` needs a signed-in player.

Request fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `address` | query parameter `address` | Signed-in player | The only field v1 actually used. v2 `GET /geocode` is not in the generated map yet: its exact parameters and response are published in the explorer when the route ships. |

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `Geocode`, `Location` | the geocoded position in `data`, as numeric `latitude` and `longitude` | Signed-in player | v1 returned two JSON documents decoded from stored strings; v2 returns numbers. |


### Park/PlayAmtgard

**v2:** `GET /parks/nearby`.

**Access:** no scope (public); policy public, no credentials needed; cost 5; cached 300 s without a login.

v1 returned every park day with a distance; v2 `GET /parks/nearby` returns upcoming days with `distance_km` and the next `date`.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| `ParkdayId` | `park_day_id` | Public (a key is recommended) | Renamed |
| `KingdomId` | `kingdom_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkId` | `park_id` | Public (a key is recommended) | Renamed to snake_case |
| `ParkName` | `park_name` | Public (a key is recommended) | Renamed to snake_case |
| `KingdomName` | `kingdom_name` | Public (a key is recommended) | Renamed to snake_case |
| `Recurrence` | `recurrence` | Public (a key is recommended) | Same name |
| `WeekOfMonth`, `WeekDay`, `MonthDay`, `AlternateLocation`, `Address`, `City`, `Province`, `PostalCode`, `GoogleGeocode`, `Latitude`, `Longitude`, `Location`, `MapUrl`, `LocationUrl` | removed | - | Not exposed in v2. |
| `Time` | `time` | Public (a key is recommended) | Same name |
| `Purpose` | `purpose` | Public (a key is recommended) | Same name |
| `Description` | `description` | Public (a key is recommended) | Same name |
| `Distance` | `distance_km` | Public (a key is recommended) | Renamed |
| `NextDay` | `date` | Public (a key is recommended) | Renamed |

New in v2: `online`.


### Heraldry/GetHeraldryUrl

**v2:** `GET /events/{event_id}/heraldry` or `GET /kingdoms/{kingdom_id}/heraldry` or `GET /parks/{park_id}/heraldry` or `GET /players/{player_id}/heraldry` or `GET /units/{unit_id}/heraldry`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

v1 took an entity type and id as parameters. v2 has one route per entity (`/{entity}/{id}/heraldry`) and returns `has_heraldry` with `url` (null when there is none).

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

**v2:** `GET /era-phoenice/dates/{date}`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 86400 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### EraPhoenice/GetHolidays

**v2:** `GET /era-phoenice/holidays`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 86400 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### EraPhoenice/GetToday

**v2:** `GET /era-phoenice/today`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Live/GetRecent

**v2:** `GET /live/recent`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 10 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Live/GetStats

**v2:** `GET /live/stats`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 30 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Weather/GetArchiveForCoords

**v2:** `GET /weather/archive`.

**Access:** scope `attendance:read`; policy any signed-in user; cost 25.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Weather/GetArchiveForPark

**v2:** `GET /parks/{park_id}/weather/archive`.

**Access:** scope `attendance:read`; policy any signed-in user; cost 5.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Weather/GetDailySummary

**v2:** `GET /weather/summary`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Weather/GetForecastForPark

**v2:** `GET /parks/{park_id}/weather`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Weather/GetFreshnessPhrase

**v2:** `GET /weather/freshness`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Weather/GetPlayForDate

**v2:** `GET /weather/play`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Weather/GetStripSeverities

**v2:** `GET /weather/severities`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |


### Weather/GetUpcomingEventsWithForecast

**v2:** `GET /weather/upcoming-events`.

**Access:** no scope (public); policy public, no credentials needed; cost 1; cached 300 s without a login.

Response fields:

| v1 field | v2 property | Needed to see it | Notes |
|---|---|---|---|
| The JSONService action's bare payload keys | The same information in `data`, in the property names listed in the explorer | Public (a key is recommended) | v1 returned the payload with no envelope. Keys that were not lower case become snake_case. |
| `Error`, `Detail`, or `Success: false` documents | A problem document with the matching HTTP status | - | v1 answered HTTP 200 with the error text, and a missing parameter produced several JSON documents back to back before the payload. v2 returns exactly one response. |

