# Battle Game Library, Phase 9: Creative Additions, Wave A (CA-01 to CA-10): Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ten optional additions around the core library (game card, auto-written summary, surprise me, game runner, game-day plan, collections, after-game feedback, design hints, park prop kit, export), each behind its own config flag, in its own files and (where it stores anything) its own migration, so any one can be cut by deleting its files and dropping its tables without touching the core.

**Architecture:** Task 0 builds the shared frame once: `BattleGameFeatures` (flags and slots), the server slot helper `bgl_slot()`, the shared controllers `Controller_BattleGameX` (pages) and `Controller_BattleGameXAjax` (JSON), the shared model `Model_BattleGameX`, the client slot loader, and the "all flags off" test. Each CA task after it is **independently cuttable**: it adds one delimited method group to each shared controller and the model, its own class, template, script, stylesheet, migration and tests. Core code never calls an addition; additions call core through `Model_BattleGame` / the core domain classes.

**Tech Stack:** as phase 5.

**Spec:** §4 call 40, §17.1-17.3, §15 "Creative additions", §16 item 9, §18 Q36. Research reference §10 (the "why" of each addition).

**Prerequisites:** Phases 1 to 4 for every CA. Additionally: CA-03 needs phase 2 (and uses phase 8 when present); CA-05 needs phase 2; CA-07 and CA-09 need phase 8 (`ork_battlegame_play`, the suggestions panel and `BglSlots`); CA-01 draws a layout when phase 6 exists. A CA whose prerequisite phase is not built is skipped, not stubbed. README binding.

## Global Constraints

- Everything in the README's conventions and the phase 5 Global Constraints applies.
- **One flag per addition**: `BGL_CA_CARD`, `BGL_CA_NARRATE`, `BGL_CA_RANDOM`, `BGL_CA_RUNNER`, `BGL_CA_PLAN`, `BGL_CA_COLLECTIONS`, `BGL_CA_FEEDBACK`, `BGL_CA_HINTS`, `BGL_CA_KIT`, `BGL_CA_EXPORT`. `config.dist.php` defines each `false`; `config.dev.php` and `config.test.php` define each `true` unless the environment variable `BGL_CA_OFF=1` is set (so the test suite can run both ways). Only `BattleGameFeatures::on('<name>')` reads them.
- **Off means invisible**: `BattleGameX` routes render the standard not-found page; `BattleGameXAjax` actions answer `{status:1, error:'Not available.'}`; slots render nothing; the addition's scripts and stylesheets are not linked.
- **No core change for an addition's sake**: no `ALTER` of a core table, no new core column, constant or validation rule. Side tables keyed by `battlegame_id` (or `play_id`, `park_id`) only. Every migration ends with a commented `DROP TABLE` block.
- **One-way dependency**: grep check in Task 0's test: no file outside the addition's own files and the shared frame (`class.BattleGameFeatures.php`, `controller.BattleGameX*.php`, `model.BattleGameX.php`, `battlegame-x-*.js|css`, `BattleGameX_*.tpl`, `class.BattleGame<Addition>.php`) references `BattleGameX`, `BGL_CA_` or an addition class, except the slot calls `bgl_slot(...)` in core templates and the `BglSlots.render(...)` calls in core scripts.
- Each addition's tests live in their own files (`tests/Unit/BattleGameX<Name>Test.php`, `tests/Integration/BattleGameX<Name>Test.php`, `tests/js/battlegame-x-<name>.test.js`) and are deleted with it.
- Commit per CA task (prefix per README; e.g. `… CA-01 game card`).

## Dev Runbook

As in phase 5. Each CA with tables has its own migration file `db-migrations/2026-12-14<letter>-battle-game-ca-<name>.sql` (letters continue after phase 8's `d`: plan `e`, collections `f`, feedback `g`, narrate `h`, kit `i`; rename to the build date if built later, keeping the suffix) and a classification entry `{ "class": "S", "render": "full", "notes": "Battle game creative addition CA-xx <name>: side tables; CREATE TABLE IF NOT EXISTS, idempotent; cuttable" }`.

Both-ways run (Task 0 and the end of every CA task):

```bash
ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --filter 'BattleGame'
BGL_CA_OFF=1 ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --filter 'BattleGame'
npm run test:js
```

## Review Focus

1. **With every flag off, the site is byte-for-byte the phases 1 to 8 site**: slots empty, routes not found, actions "Not available.", no addition asset linked. Pinned in Task 0.
2. **Every addition respects `canView`**: a card, export, runner, collection member, plan item or random pick never reveals a game the viewer cannot see. Pinned per task.
3. **Feedback notes stay private** and aggregates appear only from 3 plays up. Pinned in CA-07.
4. **No addition writes to a core table** (the runner and export write nothing at all). Pinned per task.
5. **Removing an addition** (delete its files, its method groups, drop its tables) leaves every other suite green. Spot-checked in Task 0 with CA-03 (Task 11).

---

### Task 0: The shared frame

**Files:**
- Create: `system/lib/ork3/class.BattleGameFeatures.php`
- Create: `orkui/controller/controller.BattleGameX.php`, `orkui/controller/controller.BattleGameXAjax.php`, `orkui/model/model.BattleGameX.php`
- Create: `orkui/template/default/script/battlegame-x-slots.js`
- Modify: `config.dist.php`, `config.dev.php`, `config.test.php`
- Modify (only if phases 1-8 did not already add them): the core templates and scripts with the slot calls listed below
- Create: `tests/Unit/BattleGameFeaturesTest.php`, `tests/Integration/BattleGameFeaturesTest.php`

**Interfaces (produces):**

```php
final class BattleGameFeatures
{
    /** name => constant */
    public const FLAGS = ['card' => 'BGL_CA_CARD', 'narrate' => 'BGL_CA_NARRATE', 'random' => 'BGL_CA_RANDOM',
        'runner' => 'BGL_CA_RUNNER', 'plan' => 'BGL_CA_PLAN', 'collections' => 'BGL_CA_COLLECTIONS',
        'feedback' => 'BGL_CA_FEEDBACK', 'hints' => 'BGL_CA_HINTS', 'kit' => 'BGL_CA_KIT', 'export' => 'BGL_CA_EXPORT'];
    /** Slot names the core exposes (server templates and client scripts). */
    public const SLOTS = ['game_view_top', 'game_view_actions', 'game_view_notes', 'game_view_stats', 'game_view_props',
        'game_view_credit', 'game_edit_extra', 'game_edit_side', 'library_toolbar', 'library_tabs', 'library_scope_top',
        'suggest_filters', 'suggest_row_actions', 'suggest_row_notes', 'play_logged'];
    private static ?array $override = null;                 // tests only
    public static function on(string $name): bool;          // override, else defined(const) && constant(const) === true
    public static function override(?array $map): void;    // ['card' => false, ...] or null to clear; tests only
    /** Enabled additions' server slot renderers: slot => list<callable(array $ctx): string>. */
    public static function slots(): array;
    /** Enabled additions' client scripts for a page: list<{name, src, css?}>. */
    public static function clientAddons(string $page): array;  // page: 'game_view'|'game_edit'|'library'|'suggest'
    public static function render(string $slot, array $ctx): string;  // concatenated output of slots()[$slot]
}

/** Template helper, defined in the same file after the class. Echoes nothing when the slot is empty. */
function bgl_slot(string $slot, array $ctx = []): void { echo BattleGameFeatures::render($slot, $ctx); }
```

`slots()` is a literal map built only from enabled flags, one delimited block per addition, e.g.:

```php
// ---- CA-01 card ----
if (self::on('card')) { $s['game_view_actions'][] = [BattleGameCardSlots::class, 'actions']; }
// ---- end CA-01 ----
```

Each renderer returns already-escaped HTML. `clientAddons()` likewise returns `{name, src}` for scripts under `orkui/template/default/script/battlegame-x-<name>.js` (cache-busted with `filemtime`).

Server slot sites (one `<?php bgl_slot('<name>', [...]) ?>` each; `$ctx` always carries `game` (the `get` payload) or `scope` and `uid`): `BattleGame_view.tpl`: `game_view_top` (above the facts), `game_view_actions` (in the action bar), `game_view_notes` (after reeve notes), `game_view_stats` (beside copy / save / play counts), `game_view_props` (under props), `game_view_credit` (under the credit line); `BattleGame_edit.tpl`: `game_edit_extra` (after section 14), `game_edit_side` (side column); `BattleGame_index.tpl`: `library_toolbar`, `library_tabs`, `library_scope_top`. Each core page also prints `<script>window.BglAddons = <?= json_encode(BattleGameFeatures::clientAddons('<page>'), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;</script>` and loads `battlegame-x-slots.js` **only when that list is non-empty**. The suggestions panel (phase 8) gets the same list from the `suggest` response (`addons`), filled from `clientAddons('suggest')`.

`battlegame-x-slots.js` defines `window.BglSlots` if phase 8 did not (`register(name, fn)`, `render(name, ctx, el)`), then loads each `BglAddons` entry with a `<script>` tag.

Controllers:

```php
class Controller_BattleGameX extends Controller
{
    /** route => feature */
    private const ROUTES = ['card' => 'card', 'run' => 'runner', 'plans' => 'plan', 'plan' => 'plan',
        'collections' => 'collections', 'collection' => 'collections', 'c' => 'collections',
        'kit' => 'kit', 'export' => 'export'];
    // __construct: load_model('BattleGame'), load_model('BattleGameX'); CSRF token as Controller_BattleGame does.
    // __call-free: each route is a public method; each starts with $this->requireFeature('<name>') which renders not-found when off.
}
class Controller_BattleGameXAjax extends Controller
{
    /** action => feature; an action not listed answers 'Not available.' */
    private const ACTIONS = [ /* filled per CA task */ ];
    private const CSRF_EXEMPT = [ /* filled per CA task: read-only actions */ ];
    // __construct: resolve the action's feature; off or unknown -> {status:1,error:'Not available.'}; then the CSRF check exactly as BattleGameAjax.
}
```

`Model_BattleGameX` holds one delimited delegate group per addition; it is the only place under `orkui/` that instantiates addition classes.

- [ ] **Step 1: Add the flags** to the three config files (dist: `define('BGL_CA_CARD', false);` …; dev and test: `$bglCaOn = getenv('BGL_CA_OFF') !== '1'; define('BGL_CA_CARD', $bglCaOn); …`), beside `SURVEY_EDIT_SECRET`, with a comment block naming spec §17.1.
- [ ] **Step 2: Write failing tests**: unit `BattleGameFeaturesTest`: `on()` false for an undefined constant (use `override(null)` and a name mapped to an undefined constant via a test-only subclass constant), override wins, `slots()` empty when every flag is overridden off, `render()` of an unknown slot is `''`, `SLOTS` contains every slot any CA registers (scan `slots()` with all on). Integration `BattleGameFeaturesTest`: with every flag overridden off, each `BattleGameXAjax` action in `ACTIONS` answers `{status:1,error:'Not available.'}` and each `BattleGameX` route renders not-found (drive the controllers as `EventRsvpAjaxTest` does); the one-way grep check from Global Constraints over `system/`, `orkui/` (excluding the frame and addition files).
- [ ] **Step 3: Implement** the frame and the slot sites.
- [ ] **Step 4: Run both ways** (runbook). Expected: pass; with `BGL_CA_OFF=1` the core pages' HTML contains no `BglAddons` script and no slot output (assert in the integration test by rendering `BattleGame/view` for a fixture game and comparing to the same render with `override(all off)`).
- [ ] **Step 5: Commit**: `… creative additions frame (flags, slots, shared controllers)`.

---

### Task 1: CA-01 Game card and briefing sheet (`BGL_CA_CARD`)

**Files:** Create `system/lib/ork3/class.BattleGameCard.php` (pure builder), `class.BattleGameCardSlots.php`, `orkui/template/default/BattleGameX_card.tpl`, `style/battlegame-x-card.css`, `tests/Unit/BattleGameXCardTest.php`, `tests/Integration/BattleGameXCardTest.php`. Method groups in `controller.BattleGameX.php` (`card`) and `model.BattleGameX.php`. No tables.

**Interfaces:**

```php
final class BattleGameCard
{
    /** $game = BattleGame::get payload; $mode = a mode key from ork_battlegame_mode or ''. Returns
     *  ['front' => ['title','objective','teams'=>[], 'lives'=>string, 'respawn'=>string, 'refresh'=>string, 'win'=>string, 'zones'=>[], 'chants'=>[]],
     *   'back' => ['setup'=>[], 'props'=>[], 'staff'=>[], 'score_grid'=>['columns'=>[], 'rows'=>int, 'time_column'=>bool], 'safety'=>[]],
     *   'long_briefing'=>bool, 'front_lines'=>int, 'mode'=>string] */
    public static function build(array $game, string $mode = ''): array;
    public static function scoreGrid(array $game): array;   // tally column per team (or per player for free_for_all, 8 blank rows); time column for hold_time / defense_time
}
```

Rules: built only from stored fields (no free text invented); `respawn` uses `ork_battlegame_mode.respawn_seconds` for the chosen mode when set ("60 count when played as Class"); `setup` = non-empty lines of `setup_md` rendered as plain text (Markdown stripped) with tick boxes; `long_briefing` when `front_lines > 12` (one line per front fact, team, zone and chant), shown on screen only ("This may take longer than five minutes to explain"); the layout (first layout, or `?layout=`) is drawn with `bgm-render` in `print` palette when phase 6 exists. **QR**: the spec's "existing `Controller_QR` code path" only serves attendance-link tokens (`Controller_QR::link` validates a 48-hex attendance token), so the card renders its own: when the page was opened through `card/s/{slug}` (the viewer holds the link) or the viewer can manage the game and a link is on, `require_once DIR_LIB . 'phpqrcode/phpqrcode.php'`, `QRcode::png($url, $tmp, QR_ECLEVEL_M, 4, 2)` to a `tempnam()` file, inline as a `data:image/png;base64,` `<img>`, unlink. Never for a game without a link.

Routes: `BattleGameX/card/{id}` (canView) and `BattleGameX/card/s/{slug}`; `?mode=`, `?layout=`; `noindex`; a "Print" button and print CSS (two pages: front and back, large type, `@page { margin: 12mm }`). Slot `game_view_actions`: a "Game card" link.

- [ ] **Step 1: Write failing tests**: unit: `build()` for Ring the Bell and Castle Defense from `tests/fixtures/battlegames/research-examples.json` (phase 1 fixture): teams, lives / respawn lines, score grid columns; mode `ditch` shows that mode's respawn value; 13 front lines → `long_briefing`; integration: a private game's card for another player renders not-found; a link holder's card shows a QR `<img src="data:image/png;base64,`; card output escapes a `<script>` title.
- [ ] **Step 2–4: Run, implement, run** both ways.
- [ ] **Step 5: Commit**: `… CA-01 game card`.

---

### Task 2: CA-02 Auto-written rules summary (`BGL_CA_NARRATE`)

**Files:** `db-migrations/2026-12-14h-battle-game-ca-narrate.sql`; `system/lib/ork3/class.BattleGameNarrator.php` (pure), `class.BattleGamePitch.php` (SQL), `class.BattleGameNarrateSlots.php`; script `battlegame-x-narrate.js`; tests `tests/Unit/BattleGameXNarrateTest.php`, `tests/Integration/BattleGameXNarrateTest.php`.

```sql
-- CA-02: author-written replacement for the auto summary, and teaching tips. Cuttable.
CREATE TABLE IF NOT EXISTS ork_battlegame_pitch (
  battlegame_id  INT UNSIGNED NOT NULL,
  pitch_md       TEXT NULL,
  teach_md       TEXT NULL,
  updated_by     INT NOT NULL,
  updated_at     DATETIME NOT NULL,
  PRIMARY KEY (battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
-- DROP TABLE IF EXISTS ork_battlegame_pitch;
```

```php
final class BattleGameNarrator
{
    /** Plain sentences from structured fields only; '' when too little is known. */
    public static function summary(array $game): string;
    /** "Say it in 60 seconds": summary + win condition + the one rule a newcomer must hear (first restriction or zone effect). ≤ 120 words. */
    public static function pitch(array $game): string;
}
```

Sentence rules (one per fact, skipped when unset): teams ("Two teams." / "Everyone for themselves." / "Attackers against defenders."); lives ("Everyone has unlimited lives" / "one life" / "N lives each" / "a shared pool of N lives per team"); respawn ("comes back at their base after a 60 count"); refresh ("Refresh every 15 minutes."); objectives from type + params ("First team to ring the other's bell three times wins." for `strike_target` with `strikes_to_win = 3`; one template per objective type in a constant map keyed by type, with `{param}` placeholders filled only from validated params); time limit. Numbers as words up to ten.

Actions (`ACTIONS` += `pitch_get` (exempt), `pitch_save`): `pitch_get {id, slug?}` → `{auto_summary, auto_pitch, pitch_md, teach_md, html{pitch, teach}}` (canView); `pitch_save {id, pitch_md, teach_md, reset?}` (owner only; ≤ 5,000 chars each; `reset` deletes the row). Slots: `game_view_top` ("In short": the author's pitch when set, else the automatic one, with "automatic" marked), `game_edit_extra` (editable box with "Reset to automatic"). The card (CA-01), when both are on, reads the pitch through `Model_BattleGameX` (addition to addition is allowed; both flags must be on).

- [ ] **Step 1: Failing tests**: `summary()` for 6 research examples matches pinned strings; nothing unset is mentioned; params never appear unvalidated (a param with `<b>` in `carrier_rule` is escaped by the view, and `summary` only uses numeric and enum params); integration: non-owner `pitch_save` refused; reset falls back to automatic.
- [ ] **Step 2–4: Run, implement, run** both ways (apply the migration first).
- [ ] **Step 5: Commit**: `… CA-02 auto-written summary`.

---

### Task 3: CA-03 Surprise me (`BGL_CA_RANDOM`)

**Files:** `system/lib/ork3/class.BattleGameRandom.php` (pure), `class.BattleGameRandomSlots.php`, `script/battlegame-x-random.js`, `tests/Unit/BattleGameXRandomTest.php`, `tests/Integration/BattleGameXRandomTest.php`. No tables.

```php
final class BattleGameRandom
{
    /** $rows: ranked rows with 'tier' and optional 'last_played'; $exclude: ids shown this session; $rand: fn(int $max): int.
     *  Weights: great 6, fits 3, stretch 1, no tier (library search) 3; last_played <= 14 days: weight / 4 (min 1). Returns one row or null. */
    public static function pick(array $rows, array $exclude, callable $rand): ?array;
}
```

Action `random` (exempt, read-only): library mode = the library's current filters → `BattleGame::search($viewer, $filters, 0, 100)`; suggestions mode (`park_id, date, n` present and phase 8 built) → the `suggest` ranking. `exclude[]` ≤ 50 ints. Returns `{game: card|null, tier?}`. Client: a "Surprise me" button via slots `library_toolbar` (server) and `suggest_filters` (client, `BglSlots`); "Another" re-rolls with the session's shown ids (`sessionStorage`).

- [ ] **Step 1: Failing tests**: `pick` with a seeded `rand` is deterministic; excluded ids never returned; all excluded → null; recently played weight reduced (statistical check over 10,000 picks with a seeded PRNG: within 10% of expected); integration: only viewable games returned for a signed-out caller.
- [ ] **Step 2–4.** **Step 5: Commit**: `… CA-03 surprise me`.

---

### Task 4: CA-04 Game runner (`BGL_CA_RUNNER`)

**Files:** `orkui/template/default/BattleGameX_run.tpl`, `script/battlegame-x-runner-core.js` (UMD, pure), `script/battlegame-x-runner.js` (UI), `style/battlegame-x-runner.css`, `class.BattleGameRunnerSlots.php`, `tests/js/battlegame-x-runner-core.test.js`. Route method `run` in `controller.BattleGameX.php` (`run/{id}`, `run/s/{slug}`; canView; `noindex`). No tables; **no server writes**.

Core API (`BglRunnerCore`):

- `configFrom(game, mode) -> config`: clocks (`time_limit`, `round_minutes_min`, `rounds_count`, halves when `round_structure = 'halves'` with a 3-minute break default, editable), count callers (`respawn_seconds`, per-mode value when `mode` set, per-role overrides), score buttons (one per objective with `points`, one per role with `point_value`, plus +1 / −1 per team), pools (per team when `lives_mode = 'team_pool'`: `lives_count`, or `lives_formula` "N x players" evaluated with an entered headcount; per role when a role has `lives_count`), refresh reminders (`refresh_trigger` `interval_minutes` / `every_n_points` / `half_time` with `refresh_value`), secret timing (parses `secret_timing` "every A to B min" with a regex; otherwise shows it as a note), win check (`win_score_target`, `win_margin`), vouchers (a counter per team).
- `initialState(config, now)`, `reduce(state, action, now) -> state` with actions `start`, `pause`, `resume`, `score{team, delta}`, `pool{team|role, delta}`, `count_start{id}`, `count_cancel{id}`, `voucher{team, delta}`, `round_next`, `finish`; `tick(state, now) -> {state, alerts[]}` (count done, refresh due, secret hold due (time drawn uniformly in [A, B] with an injected `rand`), half time, time up, a team reached the target with the margin).
- `serialize(state)`, `restore(json, config)` (versioned; unknown versions ignored).

UI: phone-first big buttons; state in `localStorage['bgl-run:<id>']` saved on every action; Screen Wake Lock (`navigator.wakeLock.request('screen')` when available, re-requested on `visibilitychange`); `navigator.vibrate` and a short Web Audio beep on alerts; secret-timing alerts shown only on this screen with "Hold!" text. "Finish" shows the result and, when phase 8 is built and the viewer can log for a park (`play_parks`), a "Log this play" button that calls the core `play_log` (an addition calling core). Slot `game_view_actions`: "Run this game".

- [ ] **Step 1: Failing JS tests** (fake `now` and `rand`): halves alert at 20:00 and resume after 3:00; a 60 count completes at +60 s and two counts run at once; Jugging-style target 3 with margin 2 does not end at 3–2, ends at 4–2; Island of Dread pool with a −4 wipe button; refresh every 15 min alerts at 15:00 and 30:00; secret holds fall inside [9, 11] minutes; restore of a serialized mid-game state continues the clocks from stored timestamps.
- [ ] **Step 2–4.** **Step 5: Commit**: `… CA-04 game runner`.

---

### Task 5: CA-05 Game-day plan (`BGL_CA_PLAN`)

**Files:** `db-migrations/2026-12-14e-battle-game-ca-plan.sql`; `class.BattleGamePlan.php` (SQL), `class.BattleGamePlanCheck.php` (pure), `class.BattleGamePlanSlots.php`; `BattleGameX_plans.tpl`, `BattleGameX_plan.tpl`, `script/battlegame-x-plan.js`, `style/battlegame-x-plan.css`; tests `tests/Unit/BattleGameXPlanTest.php`, `tests/Integration/BattleGameXPlanTest.php`.

```sql
-- CA-05: game-day plans (run sheets). Cuttable.
CREATE TABLE IF NOT EXISTS ork_battlegame_plan (
  plan_id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_mundane_id  INT NOT NULL,
  park_id           INT NOT NULL DEFAULT 0,
  plan_date         DATE NULL,
  title             VARCHAR(120) NOT NULL,
  shared_with_park  TINYINT(1) NOT NULL DEFAULT 0,
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  PRIMARY KEY (plan_id),
  KEY idx_owner (owner_mundane_id, plan_date),
  KEY idx_park (park_id, plan_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_plan_item (
  plan_item_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  plan_id        INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  battlegame_id  INT UNSIGNED NOT NULL,
  minutes        SMALLINT UNSIGNED NULL,
  note           VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (plan_item_id),
  KEY idx_plan (plan_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
-- DROP TABLE IF EXISTS ork_battlegame_plan_item;
-- DROP TABLE IF EXISTS ork_battlegame_plan;
```

Rules: owner reads and writes; with `shared_with_park = 1` officers of `park_id` (`HasAuthority(…, AUTH_PARK, park_id, AUTH_EDIT)`) read it (not write); a game is added only if the owner can view it; on read, an item the viewer cannot view shows as "A game you cannot see" with its minutes. Limits: 50 plans a player, 20 items a plan. `BattleGamePlanCheck::analyze(array $items) -> {total_minutes, changeovers[{after_sort, props_needed[]}], variety[{sort, intensity, modes[], objective_types[]}], warnings[]}` where minutes per item = `minutes` ?? `duration_min + setup_minutes` (nulls 0); warnings: three consecutive `intensity >= 4` ("Three hard games in a row"); no game with `audience` in `all_ages|newcomer|teaching` ("Nothing here for newcomers"); total over 4 hours. "Fill it for me" (`plan_fill {plan_id, n, park_id?, date?}`): from the suggestions ranking (phase 8) or the library "For N players" sort (phase 2): first great-or-fits game with purpose `warm_up`, then the highest-ranked game without `warm_up` / `filler`, then one with `filler`; returns proposals, adds nothing until confirmed. Print: run sheet, concatenating CA-01 cards when `card` is on.

Actions: `plan_list` (exempt), `plan_get` (exempt), `plan_create`, `plan_update`, `plan_delete`, `plan_items_save` (whole ordered list), `plan_fill` (exempt; read-only). Pages `plans`, `plan/{id}`. Slots `game_view_actions` ("Add to plan" picker) and `suggest_row_actions` (client).

- [ ] **Step 1: Failing tests**: analyzer cases (changeover lists props of the next game not used by the previous; three-hard warning; newcomer warning; minutes fallbacks); integration: another player cannot read a private plan; a park officer reads a shared plan and cannot edit it; a hidden game in a plan reads as "A game you cannot see"; 21st item refused.
- [ ] **Step 2–4.** **Step 5: Commit**: `… CA-05 game-day plan`.

---

### Task 6: CA-06 Collections (`BGL_CA_COLLECTIONS`)

**Files:** `db-migrations/2026-12-14f-battle-game-ca-collections.sql`; `class.BattleGameCollection.php`, `class.BattleGameCollectionSlots.php`; `BattleGameX_collections.tpl`, `BattleGameX_collection.tpl`, `script/battlegame-x-collections.js`; tests `tests/Unit/BattleGameXCollectionsTest.php`, `tests/Integration/BattleGameXCollectionsTest.php`.

```sql
-- CA-06: named, shareable sets of games. Cuttable.
CREATE TABLE IF NOT EXISTS ork_battlegame_collection (
  collection_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_mundane_id  INT NOT NULL,
  title             VARCHAR(120) NOT NULL,
  description       VARCHAR(1000) NOT NULL DEFAULT '',
  visibility        ENUM('private','park','kingdom','public') NOT NULL DEFAULT 'private',
  scope_park_id     INT NOT NULL DEFAULT 0,
  scope_kingdom_id  INT NOT NULL DEFAULT 0,
  share_slug        CHAR(16) NULL,
  status            ENUM('active','deleted','removed') NOT NULL DEFAULT 'active',
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  PRIMARY KEY (collection_id),
  UNIQUE KEY uq_share_slug (share_slug),
  KEY idx_owner (owner_mundane_id, status),
  KEY idx_public (status, visibility, updated_at),
  KEY idx_park (scope_park_id, status, visibility),
  KEY idx_kingdom (scope_kingdom_id, status, visibility)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_collection_item (
  collection_id  INT UNSIGNED NOT NULL,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  note           VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (collection_id, battlegame_id),
  KEY idx_game (battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
-- DROP TABLE IF EXISTS ork_battlegame_collection_item;
-- DROP TABLE IF EXISTS ork_battlegame_collection;
```

Rules: the collection row's visibility follows `BattleGame::canView` (call it on the collection row mapped to the game shape: `owner_mundane_id`, `visibility`, `scope_*`, `share_slug`, `status`; hold columns absent = no hold); setting visibility snapshots scope and runs the profanity check on title and description exactly as games do (call the core `setVisibility` helpers only if the README exposes them as reusable; otherwise replicate in this class, which is allowed: it is addition code). Members: listed through `BattleGame::visibleWhere($viewer, 'g')` joined to the items, so hidden members are neither shown nor counted ("+2 games you cannot see" is **not** shown; a count would leak). Officer moderation of collections is not built (CA-14 territory); ORK admins may set `status = 'removed'` through `collection_remove`. Limits: 50 collections a player, 100 items each. Starter collections are content (rows an ORK admin creates), no seeding code.

Actions: `collection_list` (exempt; tabs Mine, park, kingdom, public), `collection_get` (exempt; id or slug), `collection_create`, `collection_update`, `collection_visibility`, `collection_share_link`, `collection_items_save`, `collection_add` (one game, from the game page), `collection_delete`, `collection_remove` (admin). Pages `collections`, `collection/{id}`, `c/{slug}` (`noindex` unless public). Slots `library_tabs` (a "Collections" tab link), `game_view_actions` ("Add to collection").

- [ ] **Step 1: Failing tests**: visibility matrix sampled (owner, park-mate, outsider, signed out, slug) agreeing with `BattleGame::canView`; a public collection containing a private game shows the other members only and its member count excludes the private one; profanity blocks sharing; 101st item refused.
- [ ] **Step 2–4.** **Step 5: Commit**: `… CA-06 collections`.

---

### Task 7: CA-07 After-game feedback (`BGL_CA_FEEDBACK`)

**Files:** `db-migrations/2026-12-14g-battle-game-ca-feedback.sql`; `class.BattleGameFeedback.php`, `class.BattleGameFeedbackSlots.php`; `script/battlegame-x-feedback.js`; tests `tests/Unit/BattleGameXFeedbackTest.php`, `tests/Integration/BattleGameXFeedbackTest.php`. Needs phase 8.

```sql
-- CA-07: structured after-game feedback on a logged play. Reads ork_battlegame_play; never alters it. Cuttable.
CREATE TABLE IF NOT EXISTS ork_battlegame_play_feedback (
  play_id     INT UNSIGNED NOT NULL,
  verdict     ENUM('worked','fine','not_again') NULL,
  balanced    ENUM('yes','one_sided') NULL,
  minutes     SMALLINT UNSIGNED NULL,
  note        VARCHAR(200) NOT NULL DEFAULT '',
  created_at  DATETIME NOT NULL,
  updated_at  DATETIME NOT NULL,
  PRIMARY KEY (play_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
-- DROP TABLE IF EXISTS ork_battlegame_play_feedback;
```

```php
final class BattleGameFeedback
{
    public function save(int $uid, int $playId, array $f): array;     // only the play's logged_by; all fields optional; minutes 1..600; note <= 200
    public function mine(int $uid, int $playId): array;                // the logger's own entry, note included
    public function summary(int $gameId): array;                       // aggregates only; [] below 3 plays with feedback
    public static function aggregate(array $rows): array;              // pure: {plays, worked, fine, not_again, balanced_yes, one_sided, best_min, best_max, best_from, typical_minutes}
}
```

Aggregation (pure): from rows `{verdict, balanced, minutes, player_count}`; `best_min` / `best_max` = 25th and 75th percentile (nearest rank) of `player_count` over plays with `verdict = 'worked'` and a count (needs ≥ 3 such plays, else null); `typical_minutes` = median of `minutes` (≥ 3 values, else null). The game page shows "Played 12 times · worked well 9 · best with 12 to 18 players (from 12 plays) · usually 25 min". **Notes are never shown to anyone but their writer.**

Actions: `feedback_save`, `feedback_mine` (exempt), `feedback_summary` (exempt; canView on the game). Slots: `game_view_stats` (server; the summary line), `play_logged` (client; four optional taps right after "We played this" in the suggestions panel and on the game page).

- [ ] **Step 1: Failing tests**: `aggregate` percentiles and median on pinned inputs, nulls below 3; integration: another officer cannot save feedback on my play; `summary` contains no note text and is empty below 3; deleting the play (phase 8 `play_undo`) leaves an orphan feedback row that `summary` ignores (join on the play) — and `play_undo` is not modified.
- [ ] **Step 2–4.** **Step 5: Commit**: `… CA-07 after-game feedback`.

---

### Task 8: CA-08 Sit-out estimate and design hints (`BGL_CA_HINTS`)

**Files:** `class.BattleGameHints.php` (pure), `class.BattleGameHintsSlots.php`, `script/battlegame-x-hints.js`, `tests/Unit/BattleGameXHintsTest.php`. No tables.

`BattleGameHints::for(array $game): array` → `list<{code, text}>`, advisory only:

| code | when | text (example) |
|---|---|---|
| `sitout_per_death` | `respawn_trigger = count` and `respawn_seconds` | "Each death sits a player out about 60 seconds plus the walk back." |
| `one_life_long_wait` | `lives_mode in (single)` and `round_structure in (single_continuous, unset)` | "One life and no rounds: the first players out wait for the whole game." |
| `pool_vs_players` | `team_pool` with `lives_count` and `players_max`: pool per player < 1 | "A pool of 10 for up to 20 players is under one life each." |
| `footrace` | `running_heavy = 1` and an objective of `capture_flag`, `plant_deliver`, `payload_distance`, `collect_tokens` | "This is a footrace: the fastest runner may decide it." |
| `briefing_long` | estimated briefing (words in `rules_md` + `win_md` ÷ 150 wpm + 20 s per objective, restriction and zone) > `briefing_minutes` (or > 5 when unset) | "Explaining this takes about 7 minutes." |
| `count_mismatch` | a number followed by "count" in a zone `effect` or restriction `note` greater than `respawn_seconds` | "A zone says '100 count' but respawn is a 60 count." |

Action `hints` (exempt, login required, read-only): `game` (JSON, the form's current state, ≤ 512 KB) → `{hints[]}`; the read view computes them server-side for the slot. Slots `game_edit_side` (live panel, debounced 800 ms) and `game_view_notes` ("Design notes").

- [ ] **Step 1: Failing tests**: one fixture game per code plus a game that triggers none; never more than one entry per code.
- [ ] **Step 2–4.** **Step 5: Commit**: `… CA-08 design hints`.

---

### Task 9: CA-09 Park prop kit (`BGL_CA_KIT`)

**Files:** `db-migrations/2026-12-14i-battle-game-ca-kit.sql`; `class.BattleGameKit.php` (SQL + pure `canRun`), `class.BattleGameKitSlots.php`; `BattleGameX_kit.tpl`, `script/battlegame-x-kit.js`; tests `tests/Unit/BattleGameXKitTest.php`, `tests/Integration/BattleGameXKitTest.php`. Needs phase 8 for the panel filter.

```sql
-- CA-09: a park's shared prop inventory. Cuttable.
CREATE TABLE IF NOT EXISTS ork_battlegame_park_kit (
  kit_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  park_id     INT NOT NULL,
  kind        VARCHAR(16) NOT NULL,
  label       VARCHAR(60) NOT NULL,
  quantity    SMALLINT UNSIGNED NULL,
  note        VARCHAR(200) NOT NULL DEFAULT '',
  updated_by  INT NOT NULL,
  updated_at  DATETIME NOT NULL,
  PRIMARY KEY (kit_id),
  KEY idx_park (park_id, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
-- DROP TABLE IF EXISTS ork_battlegame_park_kit;
```

Rules: officers of the park (`AUTH_PARK` / `AUTH_EDIT`) edit (max 60 rows; `kind` from `BattleGameCatalog::PROP_KINDS`); anyone signed in reads their home park's kit and any park's kit they can open the attendance page for (the kit is not sensitive; signed-out: no). `BattleGameKit::canRun(array $props, array $kit, int $teams, int $players) -> {ok, missing[{kind, label, need, have, substitute}]}`: per required prop, need = `quantity` × (`game` 1 | `team` teams | `player` players) (quantity null = 1); have = sum of kit quantities of that kind (null quantity = "some" = satisfies); a missing prop with a non-empty `substitute` is listed with it and does **not** make `ok` false (spec "counting declared substitutes"); optional props never block.

Actions: `kit_get` (exempt; `park_id`), `kit_save` (whole list). Page `kit/{park_id}`. Slots: `suggest_filters` (client: pre-ticks "Props we have" from `kit_get` for the panel's park), `game_view_props` (server: "Your park can run this" or a bring list, using the viewer's home park, `teams = team_count_max ?? team_count_min ?? 2`, `players = players_max ?? players_min ?? 0`).

- [ ] **Step 1: Failing tests**: `canRun` per-team and per-player multiplication, null quantities, substitutes, optional props; integration: a non-officer `kit_save` refused; 61st row refused.
- [ ] **Step 2–4.** **Step 5: Commit**: `… CA-09 park prop kit`.

---

### Task 10: CA-10 Export (`BGL_CA_EXPORT`)

**Files:** `class.BattleGameExport.php` (pure), `class.BattleGameExportSlots.php`, `tests/Unit/BattleGameXExportTest.php`, `tests/Integration/BattleGameXExportTest.php`. Route method `export` in `controller.BattleGameX.php`. No tables.

```php
final class BattleGameExport
{
    public static function markdown(array $game, array $layouts = []): string;   // the read view as text; layouts listed by name
    /** {"format":"ork-battlegame","version":1,"exported_at":…,"game":{core fields, children…},"layouts":[{name, kind, doc, base:{grid, doc}|null}]} */
    public static function json(array $game, array $layouts = []): string;
    /** Easygard field set: Objective, Teams, Lives, Respawn, Refresh, Players, Types, Equipment, Credited To, then the rules text. */
    public static function easygard(array $game): string;
    public static function filename(string $title, string $ext): string;        // [a-z0-9-], max 60, fallback "battle-game"
}
```

Routes `BattleGameX/export/{id}/{md|json|easygard}` and `BattleGameX/export/s/{slug}/{format}`: canView; streams with `Content-Type` `text/markdown; charset=utf-8` / `application/json` / `text/plain; charset=utf-8` and `Content-Disposition: attachment; filename="…"`; writes nothing; `X-Robots-Tag: noindex`. The JSON omits `owner_mundane_id`, `share_slug`, scope ids, hold and moderation columns, counts, credit `mundane_id`s, Markdown is source text; layouts carry their pinned base drawing but never the base's name, address or notes unless the viewer can view the base (call 23). PDF is the browser's print of the CA-01 card (no code here). Slot `game_view_actions`: an "Export" menu.

- [ ] **Step 1: Failing tests**: Easygard text for Ring the Bell matches a pinned string; JSON round trip has `format` and `version` and none of the omitted keys; filename sanitising (`"<script>Hunt!"` → `script-hunt`); integration: a private game's export for another player is not found; a slug export works signed out.
- [ ] **Step 2–4.** **Step 5: Commit**: `… CA-10 export`.

---

### Task 11: Cut test and wave review

- [ ] **Step 1:** On a scratch branch **created locally from `feature/battle-game-library` and deleted afterwards** (never pushed), delete CA-03's files and method groups, run both-ways suites; expected all green. Delete the scratch branch. Record the result in the next commit message (this task commits nothing else).
- [ ] **Step 2:** With all flags on, run `npm run test:js`, the `BattleGame` PHP suites and the phase 2 and phase 8 e2e specs; with `BGL_CA_OFF=1` run the PHP suites again.
- [ ] **Step 3:** Add a "Creative additions" section to `docs/battle-game-library-guide.md` listing each addition, its flag and what it does; note that `config.dist.php` ships them off.
- [ ] **Step 4: Commit**: `… creative additions guide`.

## Acceptance criteria

- Each of CA-01 to CA-10 works with its flag on and is invisible with it off; with all off the core is unchanged; both-ways suites pass.
- Each addition's data lives only in its own tables; dropping them breaks nothing else.
- No addition reveals a game, field, note or park list the viewer could not otherwise see.

## Risks

- **Flags are constants**: one PHP process cannot switch them, hence `BGL_CA_OFF` in config and `BattleGameFeatures::override()` for in-process tests.
- **Slot output is HTML from addition code**: every renderer escapes its own output; review each renderer for `htmlspecialchars`.
- **CA-07 and CA-09 depend on phase 8**; CA-01's map and CA-10's layouts on phase 6. Build order matters; skip a CA whose prerequisites are not built.
- **Runner timing** on phones that sleep: clocks are computed from stored timestamps, never from interval counting, so a locked screen does not drift.

## Spec deviations (decided in this plan; the builder follows the plan)

1. **CA-01 QR codes**: `Controller_QR::link` only accepts 48-hex attendance-link tokens and builds a SignIn URL, so "the existing Controller_QR code path" cannot draw a share-link QR. The card calls the same library (`system/lib/phpqrcode`) directly and inlines a data URI.
2. **Flags in dev and test honour `BGL_CA_OFF=1`**, and `BattleGameFeatures::override()` exists for in-process tests: constants cannot be redefined, and §15 asks for the core suites to pass with every flag off and on.
3. **Small pure classes** (`BattleGameCard`, `BattleGameRandom`, `BattleGamePlanCheck`, one `…Slots` renderer class per addition) are added for testability; the spec listed some additions as "no tables, template only".
4. **`Model_BattleGameX`** is the additions' model (one delimited group each), so `Model_BattleGame` stays core-only and deleting an addition never edits a core file.
5. **CA-06 does not count hidden members** (a count of hidden games in a public collection would leak them).
6. **CA-07** verdict enum is `worked | fine | not_again`; "best with 12 to 18 players" is the 25th-75th percentile of player counts on plays marked "worked" (the spec gives the wording, not the maths).
7. **CA-09 substitutes**: a missing prop with a declared substitute is listed with it and does not make "can run" false (substitutes are free text and cannot be matched to the kit).
8. **Server slots and client addon scripts load only when an addition is on**, so with every flag off the page HTML is the phases 1-8 HTML.
9. **Migration file letters** (`e` to `i` on 2026-12-14) are placeholders; rename to the build date, keeping the `battle-game-ca-<name>` suffix.
