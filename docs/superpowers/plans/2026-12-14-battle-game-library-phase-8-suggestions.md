# Battle Game Library, Phase 8: Attendance-Aware Suggestions and the Play Log: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On a park's sign-in page, a collapsed "Battle games for today (N signed in)" panel that, when opened, shows games the viewer may see ranked for today's headcount (great fit, fits, stretch, doesn't say), with honest reasons, optional filters, and a "We played this" log that down-ranks recently played games, without adding a single query or include to the sign-in path.

**Architecture:** The panel is lazy: the attendance template gains one static header and a few `data-*` attributes; opening it loads `battlegame-suggest.js`, which calls `BattleGameAjax/suggest`. The server counts today's players from `ork_attendance`, takes up to 500 candidates from SQL through `visibleWhere` and a headcount window, and ranks them in the pure `BattleGameSuggest`. Plays are rows in a new `ork_battlegame_play` table owned by `BattleGame` (or a small `BattleGamePlay` class, below); they never touch attendance and grant no credit.

**Tech Stack:** as phase 5. No map code is needed; site rules are used when phase 5 tables exist.

**Spec:** §4 calls 38-39; §11.1 "Plays and suggestions"; §11.4 "Attendance data", "CSRF"; §14 (all); §15 "Suggestions"; §16 item 8; §18 Q31-Q34, Q37.

**Prerequisites:** Phase 2 built: `BattleGame::visibleWhere`, `viewer()`, `search`, the card shape, `total_min` / `total_max` derived on save, and the pure "For N players" part of `BattleGameSuggest` (`rank`, `tier`, `teamArithmetic` as phase 2 left them; this phase extends them, keeping phase 2's tests green). Phase 5 is optional: with it, park site rules feed the default filters; without it, they are skipped. The README is binding.

## Global Constraints

- Everything in the README's shared conventions applies, and the phase 5 Global Constraints on SQL, envelopes, CSRF and UI.
- **`Controller_Attendance::park()`, `AttendanceAjax`, `class.Attendance.php` and `Model_Attendance` are not modified.** `Attendance_park.tpl` gains only static markup, data attributes and one small inline loader; no PHP call to any model and no battle-game include runs while the page renders.
- `suggest` writes nothing and returns no names: a count, class tallies and game cards the caller may view.
- The headcount override lives in the browser (`localStorage`), never on the server.
- Logging a play needs `HasAuthority($uid, AUTH_PARK, $parkId, AUTH_EDIT)` (the bar `CanAddAttendance` uses in `controller.Attendance.php` line 201) and `canView` on the game. It never writes to `ork_attendance` and grants no credit.
- Core never calls a creative addition. The panel exposes **client-side slots** (`BglSlots`, Task 5) for additions to fill; with no addition registered they render nothing.

## Dev Runbook

As in phase 5; the migration file is `db-migrations/2026-12-14d-battle-game-plays.sql`. Tests: `tests/Unit/BattleGameSuggestTest.php`, `tests/Unit/AttendanceParkLazyPanelTest.php`, `tests/Integration/BattleGameSuggestTest.php`, `tests/Integration/BattleGamePlayTest.php`, `tests/js/battlegame-suggest.test.js`, `tests/e2e/battle-game-suggest.spec.ts`.

## Review Focus

1. **The sign-in page is untouched on the server**: no new query, no new include, the same response when the library is unavailable. Pinned in Task 4 (static test) and Task 6 (e2e with the panel closed issues no `BattleGameAjax` request).
2. **"6 signed in" never shows a 20-minimum game**; a 7-minimum game is a labelled stretch; per-team arithmetic, fixed team sizes and reeve-filled roles are counted right. Pinned in Task 2.
3. **The count** excludes online sign-ins, event sign-ins and duplicate rows for one player. Pinned in Task 3.
4. **Only viewable games** are ever returned, for each fixture viewer, including signed out. Pinned in Task 3.
5. **`play_log`** is refused without park authority, unique per game / park / day / logger, undoable only by its logger on the same day, and leaves `ork_attendance` untouched. Pinned in Task 3.

---

## Shared definitions

### Headcount (spec §14.2, Q31)

```sql
SELECT COUNT(DISTINCT a.mundane_id) AS n
FROM ork_attendance a
WHERE a.park_id = <park_id> AND a.date = '<Y-m-d>'
  AND a.event_id = 0 AND a.online = 0 AND a.mundane_id > 0
```

Class tallies: the same `WHERE`, `SELECT a.class_id, COUNT(DISTINCT a.mundane_id) AS n … GROUP BY a.class_id`, joined to `ork_class` for the name. `ork_attendance.online` comes from `db-migrations/2026-11-15-online-attendance.sql`; `date` is a `DATE`. Validate the date as `Y-m-d` with `DateTime::createFromFormat` and a round-trip check.

The class hint counts players whose class is in `BattleGameCatalog::CASTER_CLASS_NAMES = ['Bard', 'Druid', 'Healer', 'Wizard']` (matched case-insensitively against `ork_class.name`; the builder confirms the names with `SELECT class_id, name, active FROM ork_class` on the dev DB and adjusts the constant if the local names differ): "9 of 14 signed in as a class with spells".

### Ranking (`BattleGameSuggest`, pure; spec §14.3)

Inputs per game (card fields plus): `total_min, total_max, players_ideal_min, players_ideal_max, count_basis, team_structure, team_count_min, team_count_max, team_size_fixed, uneven_ok, reeves_min, duration_min, setup_minutes, visibility, scope_park_id, scope_kingdom_id`, `roles: [{count_mode, count_value, filled_by}]`, `last_played_days: ?int` (days since the latest play at this park), `on_park_field: bool` (a layout on one of this park's fields; phase 6+, else false).

`ideal` converted like totals: `per_team` ideal × team counts as `deriveTotals` does; `per_role` ideal is ignored (use the middle-half rule).

```php
final class BattleGameSuggest
{
    /** 'great'|'fits'|'stretch'|'hidden'|'unknown' for headcount $n. */
    public static function tier(array $g, int $n): string;
    /** ['ok'=>bool, 'penalty'=>int, 'note'=>?string] */
    public static function teamArithmetic(array $g, int $n): array;
    /** $ctx = ['park_id','kingdom_id','reeves_in_count'=>bool,'minutes'=>?int]. Returns
     *  ['great'=>[], 'fits'=>[], 'stretch'=>[], 'unknown_count'=>int]; each row = card + ['why'=>[], 'note'=>?string, 'last_played'=>?int, 'score'=>int]. */
    public static function rank(array $games, int $n, array $ctx): array;
    public static function stretchMargin(int $bound): int;   // max(2, (int) ceil(0.15 * $bound))
}
```

Tier rules (`n` = the headcount used; `min`/`max` = `total_min`/`total_max`; `null` means open):

- `unknown`: `min` and `max` both null.
- `great`: an ideal range is given and `ideal_min ≤ n ≤ ideal_max` (open ideal ends fit); or no ideal and both bounds set and `n` within the middle half (`min + (max − min)/4 ≤ n ≤ max − (max − min)/4`).
- `fits`: `(min === null || min ≤ n) && (max === null || n ≤ max)`.
- `stretch`: outside by at most `stretchMargin(bound)` of the violated bound; the row's `note` is "A stretch at n: needs min+" or "A stretch at n: plays best up to max".
- `hidden`: further outside. Not returned.

Adjustments (score starts at 100 for great, 60 fits, 20 stretch; ties by title):

- **Team arithmetic** (`two_team`, `multi_team`, `many_small_teams` with `count_basis = per_team`): roles with a fixed count (`count_mode = 'total'`, or `per_team` × team count) filled by players are subtracted from `n` first; roles with `filled_by` in `reeve`, `npc_volunteer`, `non_combatant` are not counted. There must be a `t` in `team_count_min..team_count_max` (defaults 2..2 for `two_team`) with `floor(n' / t) ≥ players_min`; else the game drops to `stretch` with "Too few for even teams". If `n' % t ≠ 0` for every valid `t` and `uneven_ok !== 1`: `−5` and "Odd number: one side will be short." `team_size_fixed = k`: `n' % k === 0`, else the note "teams of k: r players over" (`−5`). No penalty for `uneven_ok = 1`, `free_for_all`, `asymmetric_attack_defense`, `predator_prey`, `dynamic_switching`, `pve_roles`.
- **Reeves**: with `reeves_min` set, `why[]` gets "plus N reeves"; when `reeves_in_count` is true the game's tier and arithmetic use `n − reeves_min` (minimum 0).
- **Recently played here**: `last_played_days ≤ 14` → `−40` and the tag "Played here last week" (0 days: "Played here today"); `15..42` → `−10` and "Played here recently". Never hidden.
- **This park's own**: shared to this park (`visibility = 'park'` and `scope_park_id = park_id`) `+15` "Shared with this park"; kingdom-shared in this kingdom `+8` "Shared in your kingdom"; `on_park_field` `+5` "Has a map for this park's field". (The spec's "saved or featured sets" boost is **not** implemented in core: featured is CA-13, and core never reads an addition.)
- **Time**: with `minutes` set, `duration_min + setup_minutes > minutes` (nulls count as 0; both null → no check) moves the game to `stretch` with "Takes about X min; you have Y".

Constants live in `BattleGameCatalog::LIMITS`: `suggest_stretch_pct => 15, suggest_stretch_min => 2, suggest_recent_days => 14, suggest_recent_mild_days => 42, suggest_candidates => 500`.

### Candidate SQL (inside `BattleGame`)

`suggestCandidates(array $viewer, int $n, array $filters): array`: `visibleWhere($viewer, 'g')` and `g.status = 'active'`, plus the window `(g.total_min IS NULL OR g.total_min - GREATEST(2, CEIL(g.total_min * 0.15)) <= n') AND (g.total_max IS NULL OR g.total_max + GREATEST(2, CEIL(g.total_max * 0.15)) >= n')` with `n' = n` (and `n − reeves` is applied in PHP, so use the larger `n` for the window), excluding rows where both are NULL; the phase 2 filters for `modes[]` / mode groups, "My constraints" switches, `props[]` (games whose required props are all of the ticked kinds), `purpose[]`, youth (`audience IN ('all_ages','youth')`); `ORDER BY g.updated_at DESC LIMIT 500`. A second `COUNT(*)` with the same visibility and filters and `total_min IS NULL AND total_max IS NULL` gives `unknown_count`. Roles for the candidates in one query (`WHERE battlegame_id IN (…)`), last plays at this park in one query (`SELECT battlegame_id, DATEDIFF('<date>', MAX(played_on)) … WHERE park_id = ? AND played_on <= '<date>' GROUP BY battlegame_id`), and (phase 6+) `on_park_field` in one query over `ork_battlegame_layout` joined to `ork_battlegame_field` (`park_id = ? OR (owner_type = 'park' AND owner_id = ?)`).

### Park site-rule defaults

`BattleGame::parkSiteRules(int $parkId): array` returns `[{rule, on, source}]`: only when the phase 5 tables exist (`SHOW TABLES LIKE 'ork_battlegame_field'`, cached in a static) — else `[]`. Fields linked to the park: `status = 'active' AND (park_id = $parkId OR (owner_type = 'park' AND owner_id = $parkId))`. A hard-checkable rule is `on` when **every** such field has it; `source` is "all of this park's fields" or the field's name when there is exactly one. A rule present on some but not all fields is listed with `on = false` and the panel offers a field picker (`field_id`), which then turns on that field's hard rules. Rules map to filters as in the phase 6 "Match my field" list.

---

### Task 1: Migration and classification

**Files:** Create `db-migrations/2026-12-14d-battle-game-plays.sql`; modify `tools/ork-db/manifests/migration-classification.json5`.

- [ ] **Step 1: Write the migration:**

```sql
-- Battle Game Library, phase 8: the play log ("We played this").
-- Spec §14.4. Tied to attendance by (park_id, played_on), never by a foreign key; writes nothing to ork_attendance.
-- New table only; idempotent. After applying: docker restart ork3-php8-app.

CREATE TABLE IF NOT EXISTS ork_battlegame_play (
  play_id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id            INT UNSIGNED NOT NULL,
  park_id                  INT NOT NULL,
  played_on                DATE NOT NULL,
  event_calendardetail_id  INT NOT NULL DEFAULT 0,
  player_count             SMALLINT UNSIGNED NULL,
  layout_id                INT UNSIGNED NULL,
  logged_by                INT NOT NULL,
  created_at               DATETIME NOT NULL,
  PRIMARY KEY (play_id),
  UNIQUE KEY uq_once (battlegame_id, park_id, played_on, logged_by),
  KEY idx_park (park_id, played_on),
  KEY idx_game (battlegame_id, played_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- To remove phase 8 (remove CA-07 first; it reads this table):
-- DROP TABLE IF EXISTS ork_battlegame_play;
```

- [ ] **Step 2: Classify**: `"2026-12-14d-battle-game-plays.sql": { "class": "S", "render": "full", "notes": "Battle game play log; CREATE TABLE IF NOT EXISTS, DDL only, idempotent" }`. Apply per the runbook.
- [ ] **Step 3: Commit**: `… play log table`.

---

### Task 2: Ranking (pure)

**Files:** Modify `system/lib/ork3/class.BattleGameSuggest.php`, `system/lib/ork3/class.BattleGameCatalog.php` (`LIMITS` keys, `CASTER_CLASS_NAMES`); modify or create `tests/Unit/BattleGameSuggestTest.php`.

- [ ] **Step 1: Write failing tests** (a `g()` helper builds a game array with defaults):
  - `tier`: n = 6 with min 20 → hidden; min 7 → stretch with "needs 7+"; min 8 → stretch (margin 2); min 9 → hidden; max 10 at n = 12 → stretch, at n = 13 → hidden; both null → unknown; ideal 10..14 at 12 → great; no ideal, 8..20 at 14 → great (middle half 11..17), at 9 → fits;
  - team arithmetic: `two_team`, per team min 3, n = 5 → stretch "Too few for even teams"; n = 7 → fits with the odd-number note; with `uneven_ok = 1` no note; `many_small_teams` `team_size_fixed = 3`, n = 11 → note "teams of 3: 2 players over"; one Shark role (`total`, 1, player) subtracted; a Captain per team (`per_team`, 1) subtracted twice; a reeve-filled NPC role not counted;
  - reeves: `reeves_min = 2`, `reeves_in_count` true at n = 10 ranks as 8;
  - recently played: 3 days → `−40` and "Played here last week", 20 days → `−10`, 0 days → "Played here today"; none of them hidden;
  - this park's own: park-shared ranks above an otherwise equal public game;
  - time: `minutes = 20`, duration 15 + setup 10 → stretch with the reason;
  - `rank` returns tiers in score order and `unknown_count` passed through.
- [ ] **Step 2: Run**; expected failures (keep phase 2's tests green).
- [ ] **Step 3: Implement.** **Step 4: Run**; expected pass.
- [ ] **Step 5: Commit**: `… suggestion ranking`.

---

### Task 3: Server: `suggest`, plays

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php` (`suggestCandidates`, `parkSiteRules`, `headcount`, `classTallies`, `playCount`)
- Create: `system/lib/ork3/class.BattleGamePlay.php` (play log SQL; one class, no-arg constructor)
- Modify: `orkui/model/model.BattleGame.php`, `orkui/controller/controller.BattleGameAjax.php` (`CSRF_EXEMPT` gains `suggest`, `plays`, `play_parks`), the CSRF pin test
- Create: `tests/Integration/BattleGameSuggestTest.php`, `tests/Integration/BattleGamePlayTest.php` (with `tests/Support/AttendanceFixture.php` for parks, players and `insertParkAttendance`, and the README's `BattleGameFixture` for games)

```php
class BattleGamePlay
{
    public function __construct();
    public function log(int $uid, int $gameId, int $parkId, string $playedOn, ?int $playerCount, ?int $layoutId, ?string $slug): array; // PlayId
    public function undo(int $uid, int $playId): array;
    public function listForPark(int $uid, int $parkId, ?string $from, ?string $to): array;   // Plays (officers only)
    public function lastPlayedDays(int $parkId, array $gameIds, string $onDate): array;      // [id => days]
    public function countForGame(int $gameId): int;
    public function parksFor(int $uid): array;                                               // [{id, name}] parks the caller may log for
}
```

Rules:

- `log`: signed in, not suspended; `HasAuthority($uid, AUTH_PARK, $parkId, AUTH_EDIT)`; game viewable by the caller (slug honoured); `playedOn` a valid date, not in the future, at most 30 days ago; `playerCount` 1..2000 or null; `layoutId` a layout of that game or null; insert; a duplicate (`uq_once`) answers `{status:0, play_id: <existing>}` (idempotent). Then fire the server-side hook point `BattleGameFeatures::afterPlayLogged($playId)` **only if** the README defines such a hook for additions; otherwise the client slot `play_logged` (Task 5) is the only extension point.
- `undo`: the row's `logged_by` is the caller and `DATE(created_at) = CURDATE()`; hard delete.
- `listForPark`: `AUTH_EDIT` on the park; joins game titles; titles only for games the caller can view (others "A game you cannot see").
- `countForGame`: a bare number, shown on the game page as "Played N times" (add `play_count` to `BattleGame::get`'s payload).
- `parksFor`: home park plus parks from `ork_authorization` rows (`park_id > 0`), each confirmed with `HasAuthority(…, AUTH_EDIT)`.

Wire:

| Action | Login | CSRF | Request | Success |
|---|---|---|---|---|
| `suggest` | no | no | `park_id, date, n?, reeves_in_count?, minutes?, youth?, modes[]?, props[]?, field_id?, rules[]?, purpose[]?` | `{status:0, count{signed_in, used}, park_rules[{rule, on, source}], fields[{id, name}], class_hint{casters, total}|null, tiers{great[], fits[], stretch[], unknown_count}, csrf?, can_log}` |
| `play_log` | yes | yes | `game_id, park_id, played_on, player_count?, layout_id?, slug?` | `{status:0, play_id}` |
| `play_undo` | yes | yes | `play_id` | `{status:0}` |
| `plays` | yes | no | `park_id, from?, to?` | `{status:0, plays[{play_id, game{id, title}, played_on, player_count, mine}]}` |
| `play_parks` | yes | no | — | `{status:0, parks[{id, name}]}` |

`suggest`: `park_id` must be an existing park (else "Park not found."); `n` bounded to 1..2000, absent → the headcount (and when the headcount is 0 and `n` is absent: `count.used = 0`, tiers empty, a message "Nobody is signed in yet. Enter how many are playing."); `rules[]` and `modes[]` filtered to catalogue keys; `csrf` (the battle-game token) only for a signed-in caller; `can_log` = the caller has `AUTH_EDIT` on the park.

- [ ] **Step 1: Write failing integration tests**:
  - count: three players signed in for the date, one of them twice under different classes, one online row, one event row, one row on another date → `signed_in = 3`; the `n` override wins in `count.used`;
  - with games of minimum 4, 20 and 7 and n = 6: 20 absent, 7 in `stretch`; a private game of another player never appears; for a signed-out caller only public games appear; for a park-mate a park-shared game appears (compare with `canView` for each fixture viewer);
  - candidate cap: 520 matching games → at most 500 ranked;
  - park rules: two park fields both `no_projectiles` → `on = true`; one with and one without → `on = false` and both in `fields`; without phase 5 tables (skip this case when they exist) → `[]`;
  - recently played: a play 3 days ago ranks the game below an equal one and tags it;
  - `play_log` refused (`status 3`) for a player without park authority; allowed for a park officer; second identical call returns the same `play_id`; `play_undo` by another officer refused; by the logger the next day refused (update `created_at` to yesterday in the test); `ork_attendance` row count unchanged across all of it;
  - `plays` refused for non-officers; titles hidden for games the officer cannot view.
- [ ] **Step 2: Run**; expected failures. **Step 3: Implement.** **Step 4: Run**; expected pass.
- [ ] **Step 5: Commit**: `… suggestions and play log on the server`.

---

### Task 4: The lazy panel on the sign-in page

**Files:**
- Modify: `orkui/template/default/Attendance_park.tpl` (markup only)
- Create: `tests/Unit/AttendanceParkLazyPanelTest.php`

Markup, placed at the top of `<div class="rp-table-area">` (after the "Table area" comment, before the class chart), using the **route park id `$Id`**, not `$pid` (the template derives `$pid` from the first attendance row or the session, which can differ from the page's park):

```php
<details class="bgl-suggest" id="bgl-suggest"
         data-park="<?= (int) $Id ?>"
         data-date="<?= htmlspecialchars($AttendanceDate, ENT_QUOTES, 'UTF-8') ?>"
         data-count="<?= (int) $total ?>"
         data-uir="<?= htmlspecialchars(UIR, ENT_QUOTES, 'UTF-8') ?>"
         data-src="<?= HTTP_TEMPLATE ?>default/script/battlegame-suggest.js?v=<?= (int) @filemtime(__DIR__ . '/script/battlegame-suggest.js') ?>"
         data-css="<?= HTTP_TEMPLATE ?>default/style/battlegame.css?v=<?= (int) @filemtime(__DIR__ . '/style/battlegame.css') ?>">
	<summary class="bgl-suggest-head"><i class="fas fa-chess-knight"></i> Battle games for today (<span class="bgl-suggest-n"><?= (int) $total ?></span> signed in)</summary>
	<div class="bgl-suggest-body" aria-live="polite"></div>
</details>
<script>
(function () {
	var d = document.getElementById('bgl-suggest');
	if (!d) return;
	d.addEventListener('toggle', function () {
		if (!d.open || d.getAttribute('data-loaded')) return;
		d.setAttribute('data-loaded', '1');
		var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = d.getAttribute('data-css'); document.head.appendChild(l);
		var s = document.createElement('script'); s.src = d.getAttribute('data-src');
		s.onerror = function () { d.querySelector('.bgl-suggest-body').textContent = 'Battle game suggestions are not available right now.'; };
		document.head.appendChild(s);
	});
})();
</script>
```

`$total` is the count the template already computes for its stat card (all rows of the day, events included); the header shows it until the panel's own count replaces it (`count.signed_in`).

`AttendanceParkLazyPanelTest` (static, no DB): `controller.Attendance.php`, `controller.AttendanceAjax.php`, `class.Attendance.php` and `model.Attendance.php` contain no `BattleGame`; in `Attendance_park.tpl` the only PHP expressions inside the `bgl-suggest` block are `(int) $Id`, `htmlspecialchars($AttendanceDate…)`, `(int) $total`, `UIR`, `HTTP_TEMPLATE` and `filemtime(…)` (assert with a regex over the block's `<?= … ?>` tags); the block contains no `fetch(` or `$.ajax` outside the toggle handler.

- [ ] **Step 1: Write the failing static test.** **Step 2: Run**; expected failure. **Step 3: Add the markup.** **Step 4: Run**; expected pass.
- [ ] **Step 5: Commit**: `… lazy battle games panel on the sign-in page`.

---

### Task 5: `battlegame-suggest.js` (the panel)

**Files:**
- Create: `orkui/template/default/script/battlegame-suggest.js` (IIFE that also exports its pure helpers UMD-style for tests)
- Create: `tests/js/battlegame-suggest.test.js`
- Modify: `orkui/template/default/style/battlegame.css` (`bgl-suggest*`, both themes, 390 px)

Behaviour:

- On load: read `data-park`, `data-date`, `data-uir` from `#bgl-suggest`; restore the override `localStorage['bgl-suggest:<park>:<date>']` (JSON `{n, reeves_in_count, minutes, youth, modes, props, purpose, field_id, rules, rulesTouched}`); call `suggest` (POST form-encoded to `index.php?Route=BattleGameAjax/suggest`); render.
- **Count**: an editable number box "Playing: 14" (16 px input), a "Reeves come out of the headcount" tick, and "Reset to sign-in count". Changing the box saves the override and re-queries (debounced 400 ms).
- **Freshness**: the attendance page raises no event when someone is added: the side form posts and reloads the page, and the quick-add modal reloads on close when it added anyone (`Attendance_park.tpl` line 857). So the panel re-reads the count on `visibilitychange` (becoming visible) and on window `focus`, at most once per 10 s, and offers a small refresh button. Never a timer.
- **Filters**, all visible and switchable: site rules from `park_rules` (pre-ticked when `on`, with their `source`; a field picker when `fields.length > 1`), mode mix (off; shows `class_hint` as a hint "9 of 14 signed in as a class with spells" with a one-tap "Full magic" button), youth present (off), minutes left (empty), props we have (a tick list of prop kinds from the catalogue), purpose (any).
- **Results**: sections Great fit, Fits, "A stretch" (labelled, collapsed when the first two have at least 5 games), and "Doesn't say how many players (N)" as a link to the library filtered to those (no list). Each row: title (link to the game), summary line, why chips, note, last played tag, and (when `can_log`) "We played this" → `play_log` with `player_count = count.used`, then the row shows "Played here today" with Undo (`play_undo`) for the rest of the session. Empty state: "No games fit 6 players yet. Browse the library" (link with `players=6`).
- **CSRF**: the token comes from `suggest`'s `csrf` and is sent as `X-CSRF-Token` on `play_log` / `play_undo`.
- **Failure**: any error leaves sign-in untouched and shows "Battle game suggestions are not available right now."
- **Client slots** (`window.BglSlots`): `BglSlots.register(name, fn)` and `BglSlots.render(name, ctx, el)`; the panel calls `render('suggest_filters', {park_id, date, state}, filtersEl)`, `render('suggest_row_actions', {game, park_id, date, n}, rowActionsEl)`, `render('suggest_row_notes', {game, class_tallies}, rowNotesEl)` and, after a successful log, `render('play_logged', {play_id, game}, rowEl)`. With nothing registered, nothing is drawn. (Spec §17 slots are server-side `bgl_slot()` in templates; this panel is drawn by script, so it needs client slots. Phase 9 additions register into them from their own scripts, loaded only when their flag is on, through a server slot in `BattleGame` pages or a `data-bgl-addons` list the `suggest` response provides: `addons: [{name, src}]` from `BattleGameFeatures::slots()`; with every flag off the list is empty.)
- Pure helpers exported for tests: `storageKey(park, date)`, `mergeOverride(server, stored)`, `chipsFor(row)`, `shouldRefetch(lastAt, now)`.

- [ ] **Step 1: Write failing JS tests** for the four helpers (override wins over the server count; `rulesTouched` keeps the user's untick of a default-on rule across reloads; refetch throttled to 10 s).
- [ ] **Step 2–4: Run, implement, run** `npm run test:js`.
- [ ] **Step 5: Commit**: `… suggestions panel`.

---

### Task 6: Game page "We played this", library sort, guide, e2e

**Files:**
- Modify: `orkui/template/default/BattleGame_view.tpl`, `script/battlegame-view.js` ("We played this" with a park picker from `play_parks` and a date picker defaulting to today; "Played N times")
- Create: `tests/e2e/battle-game-suggest.spec.ts`; modify `package.json` (`"test:e2e:battlesuggest": "playwright test tests/e2e/battle-game-suggest.spec.ts"`)
- Modify: `docs/battle-game-library-guide.md` (section "Suggestions at sign-in")

- [ ] **Step 1: Write the failing e2e** (as `loulee`, park 277; set-up creates through the API a park-shared game for 2 to 10 players and one for 20+): open `Attendance/park/277` with the panel closed and assert no request to `BattleGameAjax` was made (`page.on('request')`); sign in two players through the side form; open the panel: "2 signed in", the 2-to-10 game is listed, the 20+ game is not; set Playing to 12: the 20+ game still absent, the 2-to-10 game moves to "A stretch"; "We played this" then the row shows "Played here today"; reload: the override 12 is remembered; Undo removes the play.
- [ ] **Step 2–4: Run, implement, run.**
- [ ] **Step 5: Commit**: `… played-this on the game page, suggestion e2e, guide`.

---

## Acceptance criteria

- With 6 people on the sheet, opening "Battle games for today" shows games for 6, never a 20-minimum game, with last week's game ranked down and tagged.
- The sign-in page renders and adds attendance exactly as before; the panel costs nothing until opened.
- Park officers can log and undo plays; others see only "Played N times".
- `BattleGameSuggestTest` (unit and integration), `BattleGamePlayTest`, the static panel test, JS tests and the e2e spec pass; integration ran against the sandbox.

## Risks

- **Class names** for the caster hint differ between ORK installs; the hint is only a hint, and the constant is verified on the dev DB.
- **`ork_attendance` is MyISAM** and large; the count query is covered by the `park_id` and `date` keys. Check `EXPLAIN` on the dev mirror for a busy park and add nothing if it uses `park_id` or `date`.
- **Kingdom officers** can sign people in at any park of their kingdom, but `play_parks` lists only parks from their own authorization rows and their home park; they can still log from the suggestions panel of any park page (the action checks authority on the park, not the list).

## Spec deviations (decided in this plan; the builder follows the plan)

1. **The attendance page raises no event when attendance is added** (§14.2 assumed one). The side form posts and reloads; the quick-add modal reloads on close when it added anyone (`Attendance_park.tpl` ~line 857). The panel re-reads its count on page load, on becoming visible / focused (throttled to 10 s) and from a refresh button; never on a timer.
2. **No "featured" or "park saved set" boost in core.** §14.3 ranks up "games in the park's saved or featured sets (phase 3, CA-13 when on)", but saves are per player (there is no park set), featured is CA-13, and §17.1 forbids core reading an addition.
3. **The "park() issues no battle-game query" regression test is static** (source checks on the attendance controller, model, class and template block) plus an e2e check that a closed panel makes no `BattleGameAjax` request; intercepting queries inside `park()` is not practical with the Yapo layer.
4. **The panel uses the route's `$Id`**, not the template's `$pid` (which comes from the first attendance row or the session).
5. **Caster classes for the "mode mix" hint** are a catalogue constant of class names (`Bard`, `Druid`, `Healer`, `Wizard`) to be checked against `ork_class`; the spec does not say how "a class with spells" is known.
6. **Plays get their own class `BattleGamePlay`** and two extra actions (`play_parks` for the game-page picker); `play_log` is idempotent on duplicates and limited to dates from 30 days ago to today.
7. **Client-side slots** (`BglSlots`) and an `addons` list in the `suggest` response let wave A additions reach a script-drawn panel; §17.1 only describes server template slots.
8. **Headcount counts `mundane_id > 0`** rows only, besides the spec's `event_id = 0` and not-online conditions.
9. **"Doesn't say" games are counted, not listed**, in the panel (a link opens them in the library), matching "last, collapsed".
