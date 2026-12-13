# API v2 parity report (W-27)

Every v1 method in the usage tally has a v2 successor or an explicit "not ported" entry. Built 2026-12-06 on `p3/w27` (base `api-v2/phase-3` with W-00 to W-26 merged).

This file holds call counts and method names only. It names no players, keys or individual clients.

## 1. Sources and method

- **Usage:** `ork_api_tally` in the development database (a nightly copy of production). It holds per-day call counts for each `Class/Method` the v1 JSON gateway (`orkservice/Json`, `JsonServer`) dispatches.
  - Production days run from 2026-09-25 to 2026-12-03.
  - Windows are computed on the database clock: 60 days means `day >= 2026-10-07`. The 90-day window starts before the first recorded day, so the 90-day count equals the all-time count.
- **v2 side:** `orkservice/Api/generated/v1-map.json`, built from the operations' `x-ork-replaces`, plus catalog section 20 ("Not ported").
- **Frozen v1 methods outside the tally:** `Authorization/AuthorizeIdp` has no tally rows (the website's IdP callback calls the domain directly), so it is not counted in section 2. V-12 F-9 found it had no successor and no section 20 row; the H-14 ruling added the row (section 3.5).
- **JSONService actions:** `Search/*`, `Live/*`, `Weather/*` and `EraPhoenice/*` (the `orkservice/<Service>/<Service>Service.php` doors) are not tallied. They are checked statically against every registered action instead (section 4).

## 2. Totals

| | Methods | 60 d calls | all-time calls |
|---|---:|---:|---:|
| Methods in the tally | 135 | 429,017 | 512,949 |
| Mapped before W-27 | 64 | 428,775 | 512,701 |
| Mapped by W-27 (new `x-ork-replaces`) | 14 | 150 | 156 |
| Not ported, explicit section 20 row | 9 | 43 | 43 |
| Not v1 surface on `master` (unmerged branch; section 20 row) | 48 | 49 | 49 |
| **Unexplained** | **0** | **0** | **0** |
| Frozen v1 methods outside the tally with a section 20 row (section 3.5) | 1 | 0 | 0 |

All 135 methods had calls in the last 60 days. Mapped methods carry 99.98% of all-time calls, and every method with production traffic is mapped or named in section 20.

**Local development rows.** 2026-12-05 comes after the last production day. Its 56 rows (62 calls) come from a single local client. Every `Tournament*` row (55 methods) appears only on that day. The development servers write to the same table, so the low-volume rows on other days may also include local traffic. That changes no classification here.

**Refused calls are counted.** `JsonServer::call_endpoint` tallies every call to an existing class and method, even when `run_call` then refuses it because the class is not on the gateway's whitelist. `Pronoun` and `EventPlanning` are not on that whitelist, so `Pronoun/GetPronounList` and `EventPlanning/GetScheduleCategories` were refused on the JSON door. They are still mapped:
- `Pronoun/GetPronounList` is a v1 SOAP method (`orkservice/Pronoun`).
- `EventPlanning/*` is already mapped elsewhere in `v1-map.json`.

## 3. Disposition by method

### 3.1 Mapped before W-27 (64)

| v1 method | 60 d | 90 d | all time | v2 successor |
|---|---:|---:|---:|---|
| Report/AttendanceForDate | 138261 | 161679 | 161679 | `listParkAttendance` |
| Event/GetEventDetails | 74511 | 92431 | 92431 | `listEventOccurrences` |
| Player/AwardsForPlayer | 35802 | 41360 | 41360 | `listPlayerAwards` |
| Player/AttendanceForPlayer | 18928 | 24701 | 24701 | `listPlayerAttendance` |
| Kingdom/GetParks | 16820 | 19906 | 19906 | `listKingdomParks` |
| Player/GetPlayer | 15021 | 18329 | 18329 | `getPlayer` |
| SearchService/Event | 14947 | 17822 | 17822 | `listEvents` |
| SearchService/Player | 14477 | 17145 | 17145 | `listPlayers` |
| Park/GetParkDays | 14422 | 17178 | 17178 | `listParkDays` |
| Player/GetPlayerClasses | 14275 | 16980 | 16980 | `listPlayerClasses` |
| Authorization/GetAuthorizations | 14190 | 16805 | 16805 | `listMyAuthorizations`, `listPlayerAuthorizations` |
| Report/Guilds | 13814 | 16428 | 16428 | `listReportsGuilds` |
| Report/UnitSummary | 13763 | 16366 | 16366 | `listReportsUnitSummary` |
| Authorization/Authorize | 11692 | 14070 | 14070 | `createSession` |
| Attendance/AddAttendance | 3635 | 4653 | 4653 | `createAttendance`, `createEventOccurrenceAttendance` |
| Park/PlayAmtgard | 2108 | 2700 | 2700 | `listParksNearby` |
| Map/Geocode | 2083 | 2600 | 2600 | `getGeocode` |
| Kingdom/GetKingdoms | 1942 | 2339 | 2339 | `listKingdoms` |
| Kingdom/GetKingdomDetails | 1274 | 1534 | 1534 | `getKingdom` |
| Report/GetActivePlayers | 1078 | 1242 | 1242 | `listReportsActivePlayers` |
| Kingdom/GetOfficers | 984 | 1184 | 1184 | `listKingdomOfficers` |
| Park/GetParkShortInfo | 798 | 920 | 920 | `getPark` |
| Heraldry/GetHeraldryUrl | 708 | 708 | 708 | `getEventHeraldry`, `getKingdomHeraldry`, `getParkHeraldry`, `getPlayerHeraldry`, `getUnitHeraldry` |
| Report/GetPlayerRoster | 562 | 672 | 672 | `listKingdomPlayers`, `listParkPlayers` |
| Park/GetOfficers | 546 | 684 | 684 | `listParkOfficers` |
| Authorization/WhoAmI | 359 | 359 | 359 | `getMe` |
| Park/GetParkDetails | 278 | 338 | 338 | `getPark` |
| Report/PlayerAwardRecommendations | 263 | 270 | 270 | `listRecommendations` |
| Report/AttendanceSummary | 236 | 236 | 236 | `listReportsAttendanceSummary` |
| Attendance/RemoveAttendance | 161 | 177 | 177 | `deleteAttendance` |
| Kingdom/GetAwardList | 131 | 131 | 131 | `listKingdomAwards` |
| Report/AttendanceForEvent | 111 | 124 | 124 | `listEventOccurrenceAttendance` |
| Event/GetEvents | 95 | 95 | 95 | `listEvents` |
| IdpIntegration/BeginClaimOrkMail | 83 | 83 | 83 | `createIdpClaim` |
| Report/RecentParkAttendees | 76 | 87 | 87 | `listParkRecentAttendees` |
| Player/SetImage | 64 | 66 | 66 | `setPlayerImage` |
| Authorization/DestroySession | 36 | 41 | 41 | `deleteCurrentSession` |
| Report/PlayerAwards | 36 | 47 | 47 | `listReportsPlayerAwards` |
| Kingdom/GetKingdomParkTitles | 30 | 30 | 30 | `listKingdomParkTitles` |
| Report/GetVotingEligible | 26 | 26 | 26 | `listReportsVotingEligible` |
| Attendance/SetAttendance | 22 | 22 | 22 | `updateAttendance` |
| IdpIntegration/ValidateClaimOrkCode | 19 | 19 | 19 | `verifyIdpClaim` |
| Player/UpdatePlayer | 16 | 18 | 18 | `updatePlayer` |
| Report/GetVotingEligibleForPlayer | 15 | 15 | 15 | `getPlayerVotingEligibility` |
| Award/GetAwardList | 11 | 11 | 11 | `listAwards` |
| Player/AddAwardRecommendation | 11 | 13 | 13 | `createRecommendation` |
| Report/ClassMasters | 7 | 9 | 9 | `listReportsClassMasters` |
| Report/GetLadderAwardGrid | 7 | 7 | 7 | `listReportsLadderGrid` |
| Unit/GetUnit | 7 | 7 | 7 | `getUnit` |
| Player/CreatePlayer | 6 | 6 | 6 | `createPlayer` |
| Report/GetReeveQualified | 6 | 6 | 6 | `listReportsReeveQualified` |
| Player/GetBeltlineForPlayer | 3 | 3 | 3 | `getPlayerBeltline` |
| Player/GetPeerAwardRecommendations | 3 | 3 | 3 | `listRecommendationsPeers` |
| Attendance/CreateAttendanceLink | 2 | 2 | 2 | `createAttendanceLink` |
| Event/CreateEvent | 2 | 2 | 2 | `createEvent` |
| Event/CreateEventDetails | 2 | 2 | 2 | `createEventOccurrence` |
| Event/GetEvent | 2 | 2 | 2 | `getEvent` |
| Report/GetKingdomParkAverages | 2 | 2 | 2 | `listReportsKingdomParkAverages` |
| Event/DeleteEvent | 1 | 1 | 1 | `deleteEvent` |
| Event/DeleteEventDetail | 1 | 1 | 1 | `deleteEventOccurrence` |
| Event/GetUpcomingRsvps | 1 | 1 | 1 | `listMyRsvps` |
| Kingdom/GetKingdomShortInfo | 1 | 1 | 1 | `getKingdom` |
| Kingdom/GetPrincipalities | 1 | 1 | 1 | `listKingdomPrincipalities` |
| Player/GetLadderProgress | 1 | 1 | 1 | `listPlayerLadderProgress` |

### 3.2 Mapped by W-27 (14)

These methods had no `x-ork-replaces`. Each now points at an existing operation whose data covers the method. The catalog `←` columns are updated to match.

| v1 method | 60 d | 90 d | all time | v2 successor |
|---|---:|---:|---:|---|
| Event/PlayAmtgard | 50 | 56 | 56 | `listEventsNearby` |
| Award/GetParagonAwardIds | 30 | 30 | 30 | `listAwards` |
| Award/GetKnightAwardMap | 29 | 29 | 29 | `listAwards` |
| Report/GetVotingRules | 15 | 15 | 15 | `getKingdomVotingRules`, `listVotingRules` |
| SearchService/Park | 7 | 7 | 7 | `listParks` |
| SearchService/Unit | 6 | 6 | 6 | `listUnits` |
| Pronoun/GetPronounList | 3 | 3 | 3 | `listPronouns` |
| SearchService/Kingdom | 3 | 3 | 3 | `listKingdoms` |
| Report/PlayerAwardRecommendationsPage | 2 | 2 | 2 | `listRecommendations` |
| Event/GetRsvpCounts | 1 | 1 | 1 | `listOccurrencesRsvpCounts` |
| Event/GetRsvpStatus | 1 | 1 | 1 | `listEventOccurrenceRsvps` |
| EventPlanning/GetScheduleCategories | 1 | 1 | 1 | `listScheduleCategories` |
| Kingdom/GetFamilyKingdomIds | 1 | 1 | 1 | `listKingdomPrincipalities` |
| Kingdom/GetKingdomByAbbreviation | 1 | 1 | 1 | `listKingdoms` |

Notes on the less obvious mappings:
- `Award/GetKnightAwardMap` and `Award/GetParagonAwardIds` are fixed id lists. `GET /awards` returns the same ids: filter on `peerage` = `knight` or `paragon`. Both sets match exactly (5 and 16 ids).
- `Kingdom/GetKingdomByAbbreviation`: `GET /kingdoms?q=` matches the abbreviation and returns it.
- `Kingdom/GetFamilyKingdomIds` returns the kingdom's id plus its principality ids. `GET /kingdoms/{id}/principalities` returns the principalities.
- `Report/GetVotingRules` returns the full rule list plus, optionally, one kingdom's rules. It maps to `listVotingRules` and `getKingdomVotingRules`.
- `Event/GetRsvpStatus` takes any player id without a token on v1. In v2, another player's status is officer-only (`listEventOccurrenceRsvps`). The caller's own status comes back from `PUT …/rsvps/me`. There is no read-only GET for it (see section 5).
- The `SearchService/Kingdom|Park|Unit` door names map to the same operations as their `Search/*` JSONService twins. `Search/Event` was also added to `listEvents`; it is a JSONService action that section 21 already listed.

### 3.3 Not ported: explicit section 20 rows (9)

| v1 method | 60 d | 90 d | all time | Section 20 row |
|---|---:|---:|---:|---|
| Award/GetMasterAwardIds | 29 | 29 | 29 | catalog 20: static helpers |
| Tournament/GetMatches | 3 | 3 | 3 | catalog 20: legacy Tournament reads |
| Award/GetClassParagonMap | 2 | 2 | 2 | catalog 20: static helpers |
| Tournament/AddBracket | 2 | 2 | 2 | catalog 20: Game/Tournament writes |
| Tournament/GetBrackets | 2 | 2 | 2 | catalog 20: legacy Tournament reads |
| Tournament/GetParticipants | 2 | 2 | 2 | catalog 20: legacy Tournament reads |
| Tournament/AddParticipant | 1 | 1 | 1 | catalog 20: Game/Tournament writes |
| Tournament/CreateTournament | 1 | 1 | 1 | catalog 20: Game/Tournament writes |
| Tournament/DeleteTournament | 1 | 1 | 1 | catalog 20: Game/Tournament writes |

- `Award/GetMasterAwardIds` has no exact data equivalent: five master awards carry no `master` peerage in `ork_award`.
- `Award/GetClassParagonMap` has none either: awards carry no class.
- Both are fixed game-rule constants and fall under the existing static-helpers row, which now names them.
- Legacy `Tournament/*` reads have a new section 20 row. The existing row covered writes only.

### 3.4 Not v1 surface on `master` (48)

These methods exist only on the unmerged `feature/tournament-module` branch (`class.Tournament.php`, `class.TournamentExport.php`, `class.TournamentReport.php`), and all their calls are local (2026-12-05). A new section 20 row records them. The new module gets its own v2 rows when it merges.

Tournament/ReevePresence, Tournament/AddPointsRound, Tournament/AddReeve, Tournament/AssignTeamToBracket, Tournament/AssignToBracket, Tournament/CheckAuth, Tournament/ClearBracketMatches, Tournament/CompleteBracket, Tournament/CreateConfirmationMatch, Tournament/CreateQuickBracket, Tournament/CreateRoundRobinTiebreaker, Tournament/CreateTiebreakerMatch, Tournament/DeclineRoundRobinTiebreaker, Tournament/DeleteBracket, Tournament/GenerateMatches, Tournament/GetChanges, Tournament/GetReeves, Tournament/GetRegistrants, Tournament/GetViewerAccess, Tournament/IronmanTimer, Tournament/PoolsToBracket, Tournament/PostMatchResult, Tournament/QuickPlace, Tournament/RecordIronmanWin, Tournament/RegisterParticipant, Tournament/RegisterTeam, Tournament/RemoveParticipant, Tournament/RemovePointsRound, Tournament/RemoveReeve, Tournament/RemoveRegisteredTeam, Tournament/RemoveRegistrant, Tournament/ReopenBracket, Tournament/ReorderSeeds, Tournament/ResetMatch, Tournament/SavePointScore, Tournament/SaveStandingsPoints, Tournament/StartQuickBracket, Tournament/UnassignFromBracket, Tournament/UnassignTeamFromBracket, Tournament/UndoIronmanFight, Tournament/UpdateAlias, Tournament/UpdateBracket, Tournament/UpdateParticipantStatus, Tournament/UpdateRegistrationStatus, Tournament/UpdateTeam, Tournament/UpdateTournament, TournamentExport/BuildWorkbook, TournamentReport/GetBracketPlacements

### 3.5 Not ported, outside the tally (1)

| v1 method | 60 d | 90 d | all time | Section 20 row |
|---|---:|---:|---:|---|
| Authorization/AuthorizeIdp | 0 | 0 | 0 | catalog 20: the IdP's sign-in handshake |

v1 is deprecated without a retirement date (U2), so the IdP's sign-in handshake stays v1-only until the IdP client migrates. The IdP's claim flow is served by the W-24 IdP routes (`createIdpClaim`, `verifyIdpClaim`). H-14 ruling on V-12 F-9.

## 4. JSONService actions (static check)

The four JSONService doors register 20 distinct actions (`Search/Unit` is registered twice). All 20 are in `v1-map.json`:

| Door | Actions | Mapped |
|---|---:|---:|
| `Search` (CalendarDetail, Event, Kingdom, Location, Park, Player, PlayerAward, Unit) | 8 | 8 |
| `Live` (GetStats, GetRecent) | 2 | 2 |
| `Weather` (GetDailySummary, GetPlayForDate, GetUpcomingEventsWithForecast, GetFreshnessPhrase, GetStripSeverities, GetForecastForPark, GetArchiveForPark) | 7 | 7 |
| `EraPhoenice` (GetToday, GetDate, GetHolidays) | 3 | 3 |

`Search/Event` was the one gap; W-27 closed it (on `listEvents`).

The same service classes are also on the `JsonServer` whitelist as `SearchService`, `LiveService`, `WeatherService` and `EraPhoeniceService`:
- The only tally traffic on that door is `SearchService/Event|Player|Kingdom|Park|Unit`, and all five are mapped.
- The remaining `SearchService` helpers (`magic_search`, `FoldPunctText`, `SqlFoldColumn`, `UniversalBudgets`) fall under the section 20 static-helpers row.
- `GetUnitActivityCounts` has the same figure as `GET /units/activity` (catalog section 6). It has no traffic, so it is left unmapped.

Every v1 method that catalog section 21 lists for named consumers is in `v1-map.json` (46 of 46 names checked).

## 5. Endpoint proposals for the user (not built; nothing blocks on them)

1. **The caller's own RSVP status for one occurrence:** `GET /events/{event_id}/occurrences/{occ}/rsvps/me`, or a `status` field on `GET /me/rsvps` items.
   - Successor gap for `Event/GetRsvpStatus` (1 call, local).
   - Today a client learns its own status only from the PUT response, or from whether the occurrence is in `/me/rsvps` (upcoming only, no status).
2. **Award relations on `GET /awards`:** ladder → master award ids, and class → paragon award id.
   - Would give `Award/GetMasterAwardIds` and `Award/GetClassParagonMap` (31 calls in 60 days, browser clients) a data successor.
   - Alternative: correct the `peerage` of the five master awards (data fix, not API).
3. Already raised in `review-api-engineering.md` (a date-window `GET /occurrences`, `GET /players/{id}/units`): no tally evidence. Neither occurrence semantics nor a unit-membership read appears in the tally beyond methods already mapped (`Event/GetEventDetails`, `Unit/GetUnit`). No change proposed.

## 6. Reproduce

```sql
SELECT endpoint,
       SUM(CASE WHEN day >= CURDATE() - INTERVAL 60 DAY THEN calls ELSE 0 END) AS c60,
       SUM(CASE WHEN day >= CURDATE() - INTERVAL 90 DAY THEN calls ELSE 0 END) AS c90,
       SUM(calls) AS c_all
FROM ork_api_tally GROUP BY endpoint ORDER BY endpoint;
```

Compare the endpoint list with the keys of `orkservice/Api/generated/v1-map.json` and with catalog section 20.
