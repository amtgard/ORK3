# Battle Game Library, Phase 10: Creative Additions, Wave B (CA-11 to CA-23): Outline

> **Status: outline, not a build plan.** Each item below is its own small build. Before building one, expand its entry into a full task in the phase 9 format (files, interfaces, migration in full, failing tests first, both-ways runs, one commit). The frame from phase 9 Task 0 (`BattleGameFeatures`, `bgl_slot`, `BglSlots`, `Controller_BattleGameX` / `Controller_BattleGameXAjax`, `Model_BattleGameX`) is reused unchanged; every rule in the phase 9 Global Constraints applies (one flag, own files, own migration, no core change, one-way dependency, `canView` everywhere).

**Spec:** §17.2, §17.4 (and §17.5 for the ideas that stay ideas). Prerequisite: phase 9 Task 0.

**Migration naming:** `db-migrations/<build date>-battle-game-ca-<name>.sql`, each with a classification entry and a commented `DROP TABLE` block.

| ID | Flag | Needs | Tables | Main files | Core rule to respect |
|---|---|---|---|---|---|
| CA-11 Team maker | `BGL_CA_TEAMS` | phase 8 | none | `class.BattleGameTeams.php` (pure splits), `BattleGameX_teams.tpl`, `battlegame-x-teams.js` | Officers of the park only (`AUTH_PARK`/`AUTH_EDIT`); reads the day's sign-in list through `Model_Attendance::get_attendance_for_date` (names and classes are already visible to them on that page); stores nothing. |
| CA-12 Secret-assignment dealer | `BGL_CA_DEAL` | CA-11 | none | `battlegame-x-deal.js` | Client only; deals from the game's role rows to the team maker's list; nothing is sent or stored. |
| CA-13 Featured shelf | `BGL_CA_FEATURED` | phase 4 | `ork_battlegame_featured` | `class.BattleGameFeatured.php`, slot `library_scope_top` | Officers pin up to 20 games they can view; shown only to viewers who can view each game; suggestions ranking does **not** read it (core never calls additions; a later CA may add a ranking boost through its own client slot). |
| CA-14 Report a game | `BGL_CA_REPORT` | phase 4 | `ork_battlegame_report` | `class.BattleGameReport.php`, `BattleGameX/reports` | One report per player per game; queue for ORK admins and, for park / kingdom games, that scope's officers; resolves into the core unshare / remove actions. |
| CA-15 Lineage tree | `BGL_CA_LINEAGE` | phase 3 | none | `class.BattleGameLineage.php`, slot `game_view_credit` | Relatives by `root_id` visible to the viewer; hidden ones counted only when the count cannot identify a game (show "and others" without a number when fewer than 3 are hidden); "what changed" compares structured fields with the visible parent. |
| CA-16 Designer stats | `BGL_CA_STATS` | phase 8 | none | `class.BattleGameStats.php`, `BattleGameX/stats/{id}`, one flag-guarded slot in `Playernew_index.tpl` | Owner sees plays over time and distinct park / kingdom **counts**; the profile list shows public games only. |
| CA-17 Change history and revert | `BGL_CA_HISTORY` | phase 1 | `ork_battlegame_revision` | `class.BattleGameHistory.php` | Hooks in through a `game_saved` server slot callback fired by the core after commit; keeps the last 20 documents per game; restore goes through the core `update` (stale check included). Requires adding the `game_saved` hook point to `BattleGameFeatures` (a callback list, not a call from core to the addition class). |
| CA-18 Follow a game | `BGL_CA_FOLLOW` | phase 3 | `ork_battlegame_follow` | `class.BattleGameFollow.php` | Uses `Notification::Add($mundaneId, $type, $message, $link)` (`class.Notification.php` line 22), at most one per follower per game per day; follow only games the follower can view at send time. |
| CA-19 Modifier games | `BGL_CA_MODIFIER` | CA-01 | `ork_battlegame_modifier`, `ork_battlegame_modifier_base` | `class.BattleGameModifier.php` | A modifier lists base games it suits; the CA-01 card merges both rule lists; viewers see only base games they can view. |
| CA-20 Glossary pop-ups | `BGL_CA_GLOSSARY` | phase 1 | none | `class.BattleGameGlossary.php`, `battlegame-x-glossary.js` | Wraps first occurrences in rendered rules text **on the client** after DOMPurify, adding `data-tip` from a fixed term list; never alters stored Markdown. |
| CA-21 Import | `BGL_CA_IMPORT` | CA-10 | none | `class.BattleGameImport.php`, `BattleGameX/import` | (a) CA-10 JSON in as a new private game through the core validators; (b) a "Label: value" paste box that pre-fills the form, never saving by itself; credits from the text, `origin_kind` left to the user. |
| CA-22 Class-mix warnings | `BGL_CA_CLASSMIX` | phase 8 | none | `class.BattleGameClassMix.php`, client slot `suggest_row_notes` | Advisory notes from today's class tallies (already returned by `suggest`) against class restrictions; no names. |
| CA-23 Rotation scheduler | `BGL_CA_ROTATION` | CA-04 | none | `battlegame-x-rotation.js` (a runner mode) | Client only; timed turns per team and cumulative results in the runner's `localStorage` state. |

Ideas that stay ideas (spec §17.5; not designed): CA-24 league and tournament mode (reconcile with the `Tournament` module first), CA-25 quest-night planner, CA-26 progressive campaign planner (a view over CA-05), CA-27 free-text reviews (deliberately not built), CA-28 kingdom review queue, CA-29 localized strings, CA-30 seasonal theme tags (free tags cover it), CA-31 live shared scoreboard (needs server state).

## Order suggested

CA-13 and CA-14 (moderation and curation, low effort) → CA-11 then CA-12 → CA-15, CA-16 → CA-17, CA-18 → CA-20, CA-22, CA-23 → CA-19, CA-21.

## Notes for whoever expands an item

- CA-17 and CA-18 need a **server-side hook point** that phase 9 did not build (`game_saved`). Add it to `BattleGameFeatures` as `BattleGameFeatures::fire('game_saved', $ctx)` called by `BattleGame::update` **after** its commit; with no addition enabled the call is a no-op. This is the one core touch wave B needs; it is generic (not for one addition's sake) and goes in its own commit.
- CA-11 reads names: keep it officer-only and never return names from any public action.

## Spec deviations (decided in this outline)

1. **CA-13 featured games do not boost core suggestions** (phase 8 deviation 2). If wanted, CA-13 adds its own client slot block to the suggestion panel instead.
2. **Wave B uses the phase 9 frame unchanged** (`BattleGameFeatures`, `bgl_slot`, `BglSlots`, `Controller_BattleGameX`, `Model_BattleGameX`, `BGL_CA_OFF`); each item still gets its own flag and migration, and full task plans are written when it is picked up.
