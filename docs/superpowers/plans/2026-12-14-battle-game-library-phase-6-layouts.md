# Battle Game Library, Phase 6: Game Layouts on Field Bases: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A game's owner can add up to six layouts to a game, each on a pinned version of a field base or on a free grid, place team starts, spawns, objectives, walls, boundaries and zones from a palette built from the game's own teams, objectives and zones, be warned about spacing and site rules, and every viewer of the game sees the layouts read-only on the game page and the share-link page.

**Architecture:** `BattleGameLayout` owns all layout SQL: pinning, the stale check, reference clearing and remapping, site-rule snapshots, acknowledgements and the per-game roll-up. Pure rules live in `BattleGameMap::validateLayout` / `layoutWarnings` / `clearRefs` / `remapRefs` (PHP) and the same functions in `bgm-core.js`, kept in step by layout fixtures in the shared directory. Site conflicts are `BattleGameFit` (PHP, pure) mirrored in `bgm-core.js`. The phase 5 editor gains a layout mode; the phase 5 renderer draws the pinned base dimmed under the layout.

**Tech Stack:** as phase 5.

**Spec:** §4 calls 21-27, 29-37; §7.2, §7.3, §7.5, §7.6; §8.2 section 15 and §8.3 "Site guidance"; §9.2 `BattleGameLayout`, `BattleGameFit`; §10.2-10.6 (phase 6 rows); §11.2 (layout containment and references); §11.3; §12.3; §12.4; §15; §16 item 6.

**Prerequisites:** Phase 5 plan (`2026-12-14-battle-game-library-phase-5-field-bases.md`) fully built: `BattleGameMap`, `BattleGameField`, `bgm-core.js`, `bgm-render.js`, `bgm-store.js`, `bgm-tools.js`, `bgm-editor.js`, `bgm-export.js`, the fixture directory and `catalog-map.json`. Phases 1 to 4 built (team, objective and zone rows with stable ids; `BattleGame::update` replacing child rows by id in one transaction; `BattleGame::copy` in one transaction). The README is binding as in phase 5.

## Global Constraints

- Everything in the phase 5 Global Constraints applies unchanged.
- A layout has no visibility of its own: every read goes through the game's `canView` (slug honoured); every write requires the caller to be the **game's owner** (`canEdit`). A layout id is always resolved to its game first.
- A layout's pinned base version is read straight from `ork_battlegame_field_version`, whatever the field's status or visibility now (call 22). The base's **name, address and notes** are returned only when the viewer can view the field (`BattleGameField::canViewField`); the drawing always is (call 23).
- Nothing is moved, dropped, re-pinned or rescaled automatically. Reference clearing sets references to `null` and `needs_review = 1`; nothing else.
- Core never calls a creative addition (§17).

## Dev Runbook

As in phase 5; the migration file is `db-migrations/2026-12-14c-battle-game-layouts.sql`. Tests: `tests/Unit/BattleGameMapTest.php`, `tests/Unit/BattleGameFitTest.php`, `tests/Integration/BattleGameLayoutTest.php`, `npm run test:js`, `tests/e2e/battle-game-map.spec.ts`.

## Review Focus

1. **Deleting a team or objective in the game form** clears exactly the matching references in every layout of that game, sets `needs_review`, reports the count, and moves nothing. Pinned in Task 5.
2. **A layout on a base that is later made private or deleted** still renders its pinned drawing for every viewer of the game, and the base's name disappears for those who cannot view it. Pinned in Task 4.
3. **No layout element touches a no-go cell; markers and structures stay inside the playable area**, in PHP and JS alike. Pinned in Tasks 2 and 3.
4. **A hard site conflict blocks saving that layout until it is fixed or acknowledged**, the acknowledgement is shown on the layout, and it is cleared when the rule's value changes. Pinned in Tasks 4 and 6.
5. **Copying a game** gives the copy its own layouts with every team, objective and zone reference remapped to the copy's rows, the same pins, and nothing pointing back at the original. Pinned in Task 5.

---

## Shared definitions

### Catalogue additions (`BattleGameCatalog`)

```php
/** Layout document layers => type => [label, shapes, refs]. refs: subset of team|objective|zone|seq. */
public const LAYOUT_ELEMENT_TYPES = [
    'zones' => [
        'out_of_bounds' => ['Out of bounds', ['cells', 'rect', 'polygon'], ['zone']],
        'safe_zone'     => ['Safe zone',     ['cells', 'rect', 'polygon'], ['zone', 'team']],
        'dead_zone'     => ['Dead zone / Nirvana', ['cells', 'rect', 'polygon'], ['zone', 'team']],
        'game_zone'     => ['Game zone',     ['cells', 'rect', 'polygon'], ['zone', 'team']],
        'rough'         => ['Rough ground',  ['cells', 'rect', 'polygon'], ['zone']],
        'water'         => ['Water',         ['cells', 'rect', 'polygon'], ['zone']],
        'woods'         => ['Woods',         ['cells', 'rect', 'polygon'], ['zone']],
        'hill'          => ['Hill',          ['cells', 'rect', 'polygon'], ['zone']],
    ],
    'structures' => [
        'wall'      => ['Wall',      ['line'],            []],
        'boundary'  => ['Boundary',  ['line', 'polygon'], []],
        'gate'      => ['Gate',      ['point', 'line'],   []],
        'barricade' => ['Barricade', ['line'],            []],
    ],
    'markers' => [
        'team_start'    => ['Team start',    ['point'],         ['team', 'seq']],
        'spawn'         => ['Spawn',         ['point'],         ['team', 'seq']],
        'respawn'       => ['Respawn',       ['point'],         ['team', 'seq']],
        'base'          => ['Base',          ['point', 'rect'], ['team', 'zone', 'seq']],
        'flag'          => ['Flag',          ['point'],         ['objective', 'team', 'seq']],
        'capture_point' => ['Capture point', ['point', 'rect'], ['objective', 'team', 'seq']],
        'objective'     => ['Objective',     ['point', 'rect'], ['objective', 'team', 'seq']],
        'item'          => ['Item',          ['point'],         ['objective', 'seq']],
        'reeve'         => ['Reeve',         ['point'],         ['seq']],
        'monster_start' => ['Monster start', ['point'],         ['team', 'seq']],
    ],
];
/** Objective type => the marker the palette offers (§7.6). Missing types use 'objective'. */
public const OBJECTIVE_MARKER = ['capture_flag' => 'flag', 'control_points' => 'capture_point', 'timed_hold' => 'capture_point', 'strike_target' => 'objective'];
/** Zone row kind => layout zones-layer type the palette offers. */
public const ZONE_LAYOUT_TYPE = ['base' => 'base', 'nirvana' => 'dead_zone', 'jail' => 'dead_zone', 'holy_ground' => 'safe_zone', 'swamp' => 'rough', 'water' => 'water'];   // others: game_zone
```

If phase 1 already defined `TEAM_COLORS`, keep it; otherwise add eight colour-blind-separable keys, each with a glyph so colour is never the only signal (Okabe-Ito):
`'vermillion' => ['#D55E00','circle'], 'blue' => ['#0072B2','square'], 'orange' => ['#E69F00','triangle'], 'green' => ['#009E73','diamond'], 'sky' => ['#56B4E9','hexagon'], 'purple' => ['#CC79A7','star'], 'yellow' => ['#F0E442','pentagon'], 'black' => ['#000000','cross']`.

`LIMITS` gains: `'layouts_per_game' => 6, 'warn_spawn_ft' => 50, 'warn_spawn_enemy_ft' => 20, 'warn_imbalance_pct' => 20, 'warn_density_sqft' => 100, 'ring_ft_max' => 300, 'seq_max' => 99, 'field_rule_batch' => 500`.

`mapCatalog()` gains `layout_types`, `objective_marker`, `zone_layout_type`, `team_colors`, the new limits, and `site_rule_checks` (below). Regenerate `tests/fixtures/battlegame-maps/catalog-map.json`.

### Layout document, schema 1 (spec §7.5; normative)

Envelope, ids, runs, text, labels and unknown keys exactly as the field document, with `kind: 'layout'` and these differences:

1. `base`: `null` or `{field_id: int, version: int}`. With a base: `grid` must equal the pinned version's grid (`grid_mismatch`) and `playable` must be `null` (`playable_not_allowed`). Without: `playable` is `null` (the whole grid) or canonical runs.
2. `layers` exactly `zones`, `structures`, `markers` (missing ones added empty).
3. `type` and `shape.kind` from `LAYOUT_ELEMENT_TYPES`; optional `team_id`, `objective_id`, `zone_id` (int or null) and `seq` (1..99) only where the type's refs allow (others dropped silently from the clean document); `name` ≤ 40, `note` ≤ 120.
4. **Containment** against the cell roles: with a base, `playable` and `nogo` are the pinned version's (`BattleGameMap::cellRoles`); without, `playable` is the layout's own mask (or the whole grid) and `nogo` is empty.
   - `zones` elements: all cells inside the grid; **no cell in no-go** (`in_nogo`). They may cover context.
   - `markers` and `structures`: area shapes → every cell playable (`outside_playable`) and none no-go (`in_nogo`); points → the cell; lines and polygon outlines → every edge sample **inside** playable and no sample **hits** no-go (phase 5 Geometry definitions).
   - Labels and annotations may sit anywhere within the label margin.
5. **References** (`$refs = ['team' => int[], 'objective' => int[], 'zone' => int[]]`): a non-null `team_id` not in `team` → `bad_team_ref`; likewise `bad_objective_ref`, `bad_zone_ref`.
6. **Annotations** (≤ 20, `too_many_annotations`): `{id, type: 'range_ring', at: [x, y] (cell, in grid), radius_ft: multiple of 5 in 5..300}` or `{id, type: 'measure', from: [x, y], to: [x, y]}`; else `bad_annotation`. Ids share the document's id space and prefix `a`.

Warnings (`layoutWarnings($doc, $roles, $game)`, never block; `$game = ['teams' => [{id, name}], 'objective_ids' => int[], 'players_max' => ?int]`):

| code | rule | path |
|---|---|---|
| `spawns_close` | spawn or respawn markers of two different teams closer than `warn_spawn_ft` | the later marker |
| `spawn_near_enemy_start` | a spawn / respawn within `warn_spawn_enemy_ft` of another team's `team_start` | the spawn |
| `start_imbalance` | for each objective-type marker with `team_id = null`, distances from each team's nearest `team_start`; `(max − min) / max · 100 > warn_imbalance_pct` | the objective marker |
| `team_missing_start` | a game team with no `team_start` and no `respawn` | `teams.<team_id>` |
| `objective_missing` | an objective id with no marker | `objectives.<objective_id>` |
| `marker_unassigned` | a marker whose type takes `team` or `objective` with that reference null | the marker |
| `markers_stacked` | two markers on the same cell (point cells; rect markers use their top-left) | the later marker |
| `density_low` | `players_max` set and `playable_cells · 25 / players_max < warn_density_sqft` | `playable` |

"Later" = later in document order (layers in order, elements in order). Distances are `distanceFt` between marker cells.

### Site conflicts (`BattleGameFit`, pure; spec §12.3)

```php
final class BattleGameFit
{
    /** $game: the core row (projectiles, spell_balls, siege, anchored_props, running_heavy, intensity,
     *  total_min, total_max, field_w_ft, field_h_ft, battle_category) + 'props' list (kind, required).
     *  $rules: [{rule, value_int, value_text, note}]. $site: ['name' => string|null, 'playable_box' => [wFt, hFt]|null, 'has_water' => bool].
     *  Returns list<{rule, level, field, message}>, level in conflict|adjust|fits|ask|warn|info, in SITE_RULES order. */
    public static function siteConflicts(array $game, array $rules, array $site = []): array;
    /** Sorted, comma-joined rule keys (fits in VARCHAR(200)). */
    public static function layoutSiteRules(array $rules): string;
    /** [rule => layouts] from a list of site_rules strings. */
    public static function rollUp(array $siteRuleStrings): array;
    /** Acks still valid for the current rules: drops an ack whose rule is gone or whose value changed. */
    public static function validAcks(array $acks, array $rules): array;
    /** Conflicts (level 'conflict') with no valid ack. */
    public static function unackedConflicts(array $conflicts, array $acks): array;
    /** The value signature an ack records: "<value_int>|<value_text>". */
    public static function ruleSignature(array $rule): string;
}
```

`site_rule_checks` (in `mapCatalog()` so JS reads the same table): `no_projectiles → ['projectiles']`, `no_thrown → ['spell_balls', 'projectiles']`, `no_siege → ['siege']`, `no_stakes → ['anchored_props']`, `no_structures → ['props.structure']`, `max_players → ['total_min', 'total_max']`, `hard_surface` and `shared_space → ['running_heavy', 'intensity']`.

Levels per checked switch (tri-state `required|allowed|none|unset`): `required` → `conflict`; `allowed` → `adjust`; `none` → `fits`; `unset` → `ask`. `anchored_props`: `1` → `conflict`, `0` → `fits`, `null` → `ask`. `props.structure`: any `required = 1` structure prop → `conflict`; only optional ones → `adjust`; none → `fits`. `max_players` with cap `c`: `total_min > c` → `conflict` ("Needs at least N players. This site holds c."); else `total_max === null || total_max > c` → `adjust` ("Cap this layout at c players."); else `fits`. Soft rules: `running_heavy = 1` or `intensity >= 4` → `warn`. Drawing checks (always, `rule = 'drawing'`, level `warn`): `field_w_ft`/`field_h_ft` set and neither orientation fits `playable_box`; `battle_category = 'water_feature'` and `!has_water`. Informational rules → `info` with the rule's label and value. A rule checking two switches (`no_thrown`) yields one entry per switch. Messages use the spec §12.3 wording, with the site's name when `$site['name']` is given, else "this site".

Acks are `{rule, sig, by, at}` in `ork_battlegame_layout.acks` (JSON list).

---

### Task 1: Migration, classification, catalogue

**Files:**
- Create: `db-migrations/2026-12-14c-battle-game-layouts.sql`
- Modify: `tools/ork-db/manifests/migration-classification.json5`, `system/lib/ork3/class.BattleGameCatalog.php`, `tests/fixtures/battlegame-maps/catalog-map.json`, `tests/Unit/BattleGameCatalogTest.php`

- [ ] **Step 1: Write the migration:**

```sql
-- Battle Game Library, phase 6: game layouts on field bases, and the per-game site-rule roll-up.
-- Spec §7.2, §7.3, §12.3, §12.4. New tables only; idempotent.
-- After applying: docker restart ork3-php8-app.

CREATE TABLE IF NOT EXISTS ork_battlegame_layout (
  layout_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id     INT UNSIGNED NOT NULL,
  sort              TINYINT UNSIGNED NOT NULL DEFAULT 0,
  name              VARCHAR(80) NOT NULL,
  kind              ENUM('site','generic') NOT NULL DEFAULT 'site',
  variant_id        INT UNSIGNED NULL,
  base_field_id     INT UNSIGNED NULL,
  base_version      INT UNSIGNED NULL,
  grid_w            SMALLINT UNSIGNED NOT NULL,
  grid_h            SMALLINT UNSIGNED NOT NULL,
  doc               MEDIUMTEXT NOT NULL,
  doc_schema        TINYINT UNSIGNED NOT NULL DEFAULT 1,
  element_count     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  needs_review      TINYINT(1) NOT NULL DEFAULT 0,
  site_rules        VARCHAR(200) NOT NULL DEFAULT '',
  acks              TEXT NULL,
  dismissed_version INT UNSIGNED NULL,
  rev               INT UNSIGNED NOT NULL DEFAULT 1,
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  PRIMARY KEY (layout_id),
  KEY idx_game (battlegame_id, sort),
  KEY idx_base (base_field_id, base_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_site_rule (
  battlegame_id  INT UNSIGNED NOT NULL,
  rule           VARCHAR(20) NOT NULL,
  layouts        TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (battlegame_id, rule),
  KEY idx_rule (rule, battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- To remove phase 6:
-- DROP TABLE IF EXISTS ork_battlegame_site_rule;
-- DROP TABLE IF EXISTS ork_battlegame_layout;
-- UPDATE ork_battlegame SET layout_count = 0;
```

- [ ] **Step 2: Classify**: `"2026-12-14c-battle-game-layouts.sql": { "class": "S", "render": "full", "notes": "Battle game layouts on field bases and the per-game site-rule roll-up; CREATE TABLE IF NOT EXISTS, DDL only, idempotent" }`.
- [ ] **Step 3: Write failing catalogue tests**: every layout type key ≤ 24 chars; every `OBJECTIVE_MARKER` key is an objective type and every value a marker type; every `ZONE_LAYOUT_TYPE` key is a zone kind and every value a layout type; every team colour has a known glyph; `site_rule_checks` keys are `SITE_RULES` keys; the catalogue copy test still passes after regeneration.
- [ ] **Step 4: Implement, regenerate `catalog-map.json`, run** `tests/Unit/BattleGameCatalogTest.php`. Apply the migration (runbook).
- [ ] **Step 5: Commit**: `… layout tables and layout catalogue`.

---

### Task 2: Layout validation, warnings and reference rewriting (PHP)

**Files:**
- Modify: `system/lib/ork3/class.BattleGameMap.php`
- Create: layout fixtures in `tests/fixtures/battlegame-maps/` (`"kind": "layout"`)
- Modify: `tests/Unit/BattleGameMapTest.php`

**Interfaces (produces):**

```php
/** [clean ?array, errors, warnings(empty: see layoutWarnings), summary{element_count, label_count, annotation_count}] */
public static function validateLayout(array $doc, ?array $baseDoc, array $refs): array;
public static function layoutRoles(array $layoutDoc, ?array $baseDoc): array;           // ['w','h','playable','nogo'] byte sets
public static function layoutWarnings(array $doc, array $roles, array $game): array;   // list<{code,path}>
/** Null every reference to a deleted id. $gone = ['team'=>int[], 'objective'=>int[], 'zone'=>int[]]. Returns [doc, clearedCount]. */
public static function clearRefs(array $layoutDoc, array $gone): array;
/** Map every reference through $maps = ['team'=>[old=>new], 'objective'=>[...], 'zone'=>[...]]; an unmapped id becomes null. Returns [doc, unmappedCount]. */
public static function remapRefs(array $layoutDoc, array $maps): array;
/** Mirror / rotate-180 about the playable box centre; $t = ['op' => 'mirror_x'|'mirror_y'|'rot180']. Phase 7 extends with rot90 and dx/dy. */
public static function transform(array $layoutDoc, array $t, array $roles): array;
```

The spec signature `validateLayout($doc, $baseDoc, $teamIds, $objectiveIds)` becomes `($doc, $baseDoc, $refs)` because zone references (§7.5) need checking too.

Transform maths (integers; `minX..maxX`, `minY..maxY` = the bounding box of playable cells): cells `x' = minX + maxX − x`; corners `x' = minX + maxX + 1 − x`; rect `x' = minX + maxX + 1 − (x + w)`; label `at` and `offset` mirror the same way on the decimal value (`at` as a corner coordinate; offsets negate). `mirror_y` is the same on `y`; `rot180` is both. Runs are re-canonicalised.

Fixture `expect` gains `"refs": {"team": [301, 302], "objective": [912, 913], "zone": []}`, `"base": "<fixture name of a field doc>"|null`, `"game": {...}` (for warnings) and `"warnings"` now lists `layoutWarnings` output.

- [ ] **Step 1: Write layout fixtures**: `layout-valid-ctf-on-base` (base `field-valid-l-shape`; two team starts, two respawns, two flags, a wall line along the playable edge, a polygon boundary), `layout-valid-free-grid` (no base, own playable mask), `layout-valid-free-grid-null-playable`, `layout-err-marker-in-nogo`, `layout-err-marker-outside-playable` (on context), `layout-ok-zone-on-context` (out_of_bounds over context: valid), `layout-err-zone-in-nogo`, `layout-err-wall-crosses-nogo` (diagonal through a no-go cell), `layout-ok-wall-along-nogo-edge` (axis line on the boundary between playable and no-go: valid), `layout-err-grid-mismatch`, `layout-err-playable-with-base`, `layout-err-bad-team-ref`, `layout-err-bad-zone-ref`, `layout-err-seq` (100), `layout-err-ring-radius` (52), `layout-drops-disallowed-ref` (a `wall` with `team_id`: valid, dropped), `layout-warn-spawns-close`, `layout-warn-imbalance`, `layout-warn-missing-start-and-objective`, `layout-warn-stacked`, `layout-warn-density`.
- [ ] **Step 2: Extend the data provider** to run layout fixtures (`validateLayout` with the named base fixture's document, then `layoutWarnings` with the fixture's `game`) and add targeted tests: `clearRefs` on `layout-valid-ctf-on-base` with team 301 gone clears exactly 3 references; `remapRefs` maps all and reports unmapped ones as nulls; `transform` `mirror_x` twice is the identity; `rot180` of a start at the box's top-left lands at its bottom-right.
- [ ] **Step 3: Run** the map test; expected failures. **Step 4: Implement.** **Step 5: Run**; expected pass.
- [ ] **Step 6: Commit**: `… layout validation, warnings, reference rewriting`.

---

### Task 3: Layout rules in `bgm-core.js`, and `BattleGameFit` with its mirror

**Files:**
- Modify: `orkui/template/default/script/battlegame-map/bgm-core.js`
- Create: `system/lib/ork3/class.BattleGameFit.php`, `tests/Unit/BattleGameFitTest.php`
- Create: `tests/fixtures/battlegame-maps/site-conflicts.json` (cases shared by PHP and JS)
- Create: `tests/js/bgm-core.layout.test.js`, `tests/js/bgm-core.fit-rules.test.js`
- Modify: `tests/js/bgm-core.fixtures.test.js` (layout fixtures)

**Interfaces (produces in JS):** `validateLayout(doc, baseDoc, refs)`, `layoutRoles(doc, baseDoc)`, `layoutWarnings(doc, roles, game)`, `clearRefs(doc, gone)`, `remapRefs(doc, maps)`, `transform(doc, t, roles)`, `siteConflicts(game, rules, site)`, `unackedConflicts(conflicts, acks)`, `validAcks(acks, rules)`, `ruleSignature(rule)`; editing helpers `mirrorForTeam(doc, ids, axis, fromTeamId, toTeamId, roles) -> {doc, ids}` (duplicate the selection, mirror the copies, re-point `team_id` equal to `fromTeamId` to `toTeamId`), `snapToElements(doc, movingIds, dx, dy) -> {dx, dy}` (adjusts a move by at most 1 cell so a moved element's edge or centre lines up with another element's edge or centre).

`site-conflicts.json` is a list of `{name, game, rules, site, expect: [{rule, level}]}` covering every row of the spec §12.3 table (required, allowed, none, unset for `no_projectiles`; `no_thrown` with each switch; `no_stakes` 1/0/null; `no_structures` required / optional / none; `max_players` below, inside and open-ended; soft rules; drawing too small; water missing; an informational rule), plus ack cases `{acks, rules, expectValid}` for a changed `max_players` value.

- [ ] **Step 1: Write failing tests**: PHP `BattleGameFitTest` runs `site-conflicts.json` (`[rule, level]` pairs in order), `layoutSiteRules` sorting, `rollUp` counting, `validAcks` dropping a stale ack; JS `bgm-core.fit-rules.test.js` runs the same file; `bgm-core.fixtures.test.js` runs the layout fixtures exactly as PHP; `bgm-core.layout.test.js` covers `mirrorForTeam` (two red starts become two blue starts mirrored; input unchanged), `snapToElements`, and that `transform` matches PHP on two pinned inputs.
- [ ] **Step 2: Run** `npm run test:js` and `tests/Unit/BattleGameFitTest.php`; expected failures. **Step 3: Implement.** **Step 4: Run**; expected pass.
- [ ] **Step 5: Commit**: `… layout rules in the client, site conflicts`.

---

### Task 4: `BattleGameLayout` (all layout SQL) and the phase 5 hooks

**Files:**
- Create: `system/lib/ork3/class.BattleGameLayout.php`
- Modify: `system/lib/ork3/class.BattleGameField.php` (`pinnedVersions`, `onRulesChanged`, `get`'s `pinned_by`)
- Create: `tests/Integration/BattleGameLayoutTest.php` (uses the README's `BattleGameFixture` for games and the phase 5 `BattleGameFieldFixture` for fields; teardown also deletes `ork_battlegame_layout` and `ork_battlegame_site_rule` rows for its games)

**Interfaces (produces):**

```php
class BattleGameLayout
{
    public function __construct();
    public function getRow(int $layoutId): ?array;
    /** Every layout of a viewable game: [{id, name, kind, sort, variant_id, doc, rev, needs_review, site_rules[], acks[],
     *  base: null|{field_id, version, doc, grid, name?, current_version?, can_view}, base_newer: bool, dismissed}] */
    public function listForGame(int $gameId, array $viewer): array;
    public function create(int $gameId, int $uid, string $name, string $kind, ?int $baseFieldId, ?array $grid, ?int $variantId): array; // Id, Conflicts
    public function saveDoc(int $layoutId, int $uid, string $rawDoc, int $loadedRev): array;  // Rev, Warnings | Stale | Conflicts
    public function rename(int $layoutId, int $uid, string $name): array;
    public function reorder(int $gameId, int $uid, array $layoutIds): array;
    public function delete(int $layoutId, int $uid): array;
    public function previewRebase(int $layoutId, int $uid, int $toVersion): array;            // Errors, Warnings, Conflicts; writes nothing
    public function rebase(int $layoutId, int $uid, int $toVersion, string $rawDoc, int $loadedRev): array;
    public function dismissRebase(int $layoutId, int $uid): array;                             // dismissed_version = field's current_version
    public function ack(int $layoutId, int $uid, string $rule, bool $on): array;              // Acks
    // called by core classes inside their own transactions (no BEGIN/COMMIT here):
    public function onGameRowsDeleted(int $gameId, array $gone): int;                         // references cleared
    public function onGameSuitabilityChanged(int $gameId): array;                             // layout ids newly needing review
    public function copyForGame(int $fromGameId, int $toGameId, array $maps): bool;
    public function recomputeForField(int $fieldId): array;                                   // ['layouts'=>n, 'conflicts'=>n]
    public function recomputeRollUp(int $gameId): bool;
    public function siteNotesForGame(int $gameId): array;                                     // [switch => count of layouts on sites restricting it]
}
```

Rules the code must follow:

- **Reads**: `listForGame` first runs the game's `canView` (`BattleGame::get`'s rule, slug honoured) and returns "Game not found." otherwise. For a base, read the pinned row from `ork_battlegame_field_version` by `(base_field_id, base_version)` and the field row for `current_version`; `name` and `can_view = true` only when `BattleGameField::canViewField` passes for this viewer; `base_newer = current_version > base_version && can_view && dismissed_version < current_version`. `acks` and `site_rules` are shown to every viewer (badges and "by permission" notes are public to the game's viewers, §12.4 rule 5).
- **create**: caller owns the game (`canEdit`), not suspended; fewer than 6 layouts; `kind = 'generic'` requires no base and no other generic layout on the game (spec §13.1: at most one); with a base: `canViewField` for the caller **now**, pin `current_version`, copy the grid, `doc = {schema:1, kind:'layout', cell_ft:5, grid, base:{field_id, version}, playable:null, layers:[3 empty], labels:[], annotations:[]}`; without: grid from `$grid` (4..120 each). Snapshot `site_rules` from the field's rules. In one transaction: insert, bump `ork_battlegame.layout_count`, `recomputeRollUp`. Return the current `siteConflicts` so the editor can ask for acknowledgements.
- **saveDoc**: resolve layout → game → owner check; `SELECT … FOR UPDATE`; `rev != loadedRev` → `Stale`; decode with the caps; `base` in the posted doc must equal the stored pin (rebasing goes through `rebase`); validate with the pinned base doc and the game's current team / objective / zone ids; refuse with `Conflicts` when `BattleGameFit::unackedConflicts` is non-empty for a based layout; store the clean doc, `element_count`, `rev + 1`, `needs_review = 0` when there are no `marker_unassigned` warnings and no unacked conflicts, else 1.
- **rebase**: as saveDoc, but `toVersion` must exist for the field, the caller must be able to view the field now, the doc's `base.version` must equal `toVersion`, and the pinned grid must equal the new version's grid (a different grid means the owner re-draws; return `grid_mismatch`). Re-snapshot `site_rules`, validate acks, `recomputeRollUp`. `previewRebase` runs the same validation on the stored doc with `base.version` replaced and returns errors, warnings and conflicts, writing nothing.
- **ack**: owner only; `rule` must be a current conflict for the layout; on → append `{rule, sig: ruleSignature(current rule), by: uid, at: now}`; off → remove.
- **onGameRowsDeleted**: for each layout of the game, `BattleGameMap::clearRefs`; when the count is non-zero rewrite `doc`, set `needs_review = 1`, bump `rev`. Returns the total. Runs inside `BattleGame::update`'s transaction (uses the shared depth-counted helpers; never commits).
- **onGameSuitabilityChanged**: recompute conflicts for each based layout with the field's current rules; a layout with an unacked conflict gets `needs_review = 1`; return those ids (the update response names them, §12.3 "Game form").
- **copyForGame**: copies every layout row with the same pins and `site_rules`, acks emptied (they are the original author's), docs through `remapRefs`, `needs_review = 1` when anything was unmapped; then `recomputeRollUp($toGameId)` and set the copy's `layout_count`.
- **recomputeForField** (called by `BattleGameField::setRules` inside its transaction through `onRulesChanged`): for layouts on that field in batches of 500 (`idx_base`), re-snapshot `site_rules`, drop stale acks (`validAcks`), set `needs_review = 1` where an unacked conflict now exists, then `recomputeRollUp` for each affected game. Deleting or removing a field changes nothing (call 22).
- **recomputeRollUp**: delete and re-insert `ork_battlegame_site_rule` rows from `rollUp()` of the game's layouts' `site_rules`.
- **delete**: hard delete of the layout row (layouts have no history), `layout_count − 1`, `recomputeRollUp`, one transaction.
- **BattleGameField hooks**: `pinnedVersions($id)` = `SELECT DISTINCT base_version FROM ork_battlegame_layout WHERE base_field_id = $id`; `onRulesChanged($id)` = `(new BattleGameLayout())->recomputeForField($id)`; `get()`'s `pinned_by` = `COUNT(*)` of layouts on the field. Version rows that are neither current nor pinned may be deleted lazily at the end of `saveDoc` (spec §7.3).

- [ ] **Step 1: Write failing integration tests**:
  - create on a viewable base pins its current version; create on a hidden base refused as not found; a seventh layout refused; a second generic layout refused;
  - save with a marker in the no-go zone refused with `in_nogo`; stale `rev` refused;
  - saving the field after a layout pins v1 creates v2; the layout still renders v1 (`listForGame` doc grid and runs equal v1's); `base_newer` true for the owner; `dismissRebase` hides it; `previewRebase` writes nothing (`rev` and `updated_at` unchanged);
  - the field made private: a viewer of the game still gets `base.doc` but no `base.name`; the field deleted: same;
  - a field with `no_projectiles` and a game with `projectiles = required`: save refused with `Conflicts`; `ack` on → save succeeds; changing the field's rule note keeps the ack, changing `max_players` from 16 to 20 drops a `max_players` ack;
  - `setRules` on the field updates `site_rules` on its layouts and the game's `ork_battlegame_site_rule` rows in the same transaction, and sets `needs_review`;
  - deleting a layout updates `layout_count` and the roll-up.
- [ ] **Step 2: Run**; expected failures. **Step 3: Implement.** **Step 4: Run**; expected pass.
- [ ] **Step 5: Commit**: `… layouts: storage, pinning, site rules`.

---

### Task 5: Core integration (update, copy, get, search)

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php` (`update`, `copy`, `get`, `search` / `normalizeFilters`)
- Modify: `tests/Integration/BattleGameLayoutTest.php`, the phase 2 search tests

Changes:

- `update`: after the child rows are replaced, collect the ids of deleted team, objective and zone rows and call `onGameRowsDeleted($id, $gone)` **inside the same transaction**; return `layout_refs_cleared`. If any of `projectiles, spell_balls, siege, magic, monsters, magic_items, anchored_props, running_heavy, intensity, total_min, total_max` or the structure props changed, call `onGameSuitabilityChanged` and return `layouts_needing_review: [{id, name}]`. The wire response of `BattleGameAjax/update` gains these two keys.
- `copy`: after the child tables are copied (the copy already builds old → new id maps for teams, objectives and zones), call `copyForGame($from, $to, $maps)` inside the copy transaction; a false return rolls the whole copy back.
- `get`: adds `layouts_summary: [{id, name, kind, site_rules[]}]` and `site_notes` (`siteNotesForGame`) to the payload; full documents stay in `layout_list`.
- `search` / `normalizeFilters`: `has_layout` (`g.layout_count > 0`) and `site_rule[]` (`EXISTS (SELECT 1 FROM ork_battlegame_site_rule sr WHERE sr.battlegame_id = g.battlegame_id AND sr.rule IN (<catalogue keys only>))`). Cards gain `site_rules: [{rule, layouts}]` (one extra query for the page's ids, not a join).

- [ ] **Step 1: Write failing tests**: a game with two layouts referencing team 1 → update deleting team 1 returns `layout_refs_cleared = 3`, both layouts `needs_review = 1`, positions unchanged; renaming a team clears nothing; a failing child-row insert rolls back the reference rewrite too; copy remaps every reference (no id of the original's rows appears in the copy's docs), keeps pins, empties acks, and a forced `copyForGame` failure rolls the copy back; `search` with `has_layout = 1` and `site_rule[] = no_projectiles` returns exactly the expected games, and its `total` agrees.
- [ ] **Step 2: Run**; expected failures. **Step 3: Implement.** **Step 4: Run** the full `BattleGame*` PHP suites; expected pass.
- [ ] **Step 5: Commit**: `… layouts follow game edits, copies and search`.

---

### Task 6: JSON actions and the layout page route

**Files:**
- Modify: `orkui/model/model.BattleGame.php`, `orkui/controller/controller.BattleGameAjax.php` (`CSRF_EXEMPT` gains `layout_list`, `layout_rebase_preview`), `orkui/controller/controller.BattleGame.php`, the CSRF pin test
- Modify: `tests/Integration/BattleGameFieldAjaxTest.php` → also covers layouts (or create `BattleGameLayoutAjaxTest.php`)

| Action | Login | CSRF | Request | Success |
|---|---|---|---|---|
| `layout_list` | no | no | `game_id, slug?` | `{status:0, layouts[…listForGame shape…]}` |
| `layout_create` | yes | yes | `game_id, name, kind, base_field_id?, grid? (JSON {w,h}), variant_id?` | `{status:0, id, conflicts[]}` |
| `layout_save` | yes | yes | `id, rev, doc` | `{status:0, rev, warnings[]}`; `{status:1, stale:true}`; `{status:1, conflicts[]}`; `{status:1, errors[]}` |
| `layout_rebase_preview` | yes | no | `id, version` | `{status:0, errors[], warnings[], conflicts[]}` |
| `layout_rebase` | yes | yes | `id, version, rev, doc` | `{status:0, rev}` |
| `layout_dismiss_rebase` | yes | yes | `id` | `{status:0}` |
| `layout_rename` / `layout_reorder` / `layout_delete` | yes | yes | `id, name` / `game_id, ids (JSON)` / `id` | `{status:0}` |
| `layout_ack` | yes | yes | `id, rule, ack: 0|1` | `{status:0, acks[]}` |

`field_rules` now returns real `layouts_affected` and `new_conflicts`.

Page: `BattleGame/layout/{layoutId}` (game owner only, else not found) renders `BattleGame_map.tpl` with `BglConfig = {mode: 'layout', layout: <listForGame entry>, game: {id, title, teams[{id, name, color, sort}], objectives[{id, type, label, sort, team_id}], zones[{id, kind, name, team_id}], players_max, suitability{projectiles, spell_balls, siege, magic, anchored_props, running_heavy, intensity, total_min, total_max, field_w_ft, field_h_ft, battle_category}, props[{kind, required}]}, site: {name|null, rules[]}, conflicts[], catalog, csrf, uir}`.

- [ ] **Step 1: Write failing controller tests**: `layout_save` without CSRF → `{status:3, csrf:true}`; `layout_list` for a hidden game and a missing one identical; `layout_list` by slug works signed out; another player's `layout_save` on my layout → not found.
- [ ] **Step 2–4: Implement and run.**
- [ ] **Step 5: Commit**: `… layout JSON actions and page`.

---

### Task 7: The editor in layout mode

**Files:**
- Modify: `bgm-editor.js`, `bgm-tools.js`, `bgm-render.js`, `battlegame-map.css`
- Modify: `tests/e2e/battle-game-map.spec.ts`

Behaviour (spec §10.2, §7.6, §12.3):

- **Base dimmed and locked.** `render` gets `{layout, base}`; the base draws first at reduced contrast (`dimBase`), never selectable or hit-tested; its labels show beneath the layout's. No-go zones stay at full strength.
- **Palette from the game**: per team (sorted) a start, spawn, respawn and base marker in the team's colour, glyph and initial (the initial is the first character of the team name, set with `textContent`); per objective one marker of type `OBJECTIVE_MARKER[type] ?? 'objective'` labelled with its sort number and label, `strike_target` drawn with the bell glyph; per zone row one area of type `ZONE_LAYOUT_TYPE[kind] ?? 'game_zone'` (the `base` kind offers the `base` marker as a rect) carrying `zone_id`; then the generic items (walls, boundaries, gates, barricades, item, reeve, monster start, out of bounds, safe zone, dead zone, terrain overrides). Names and colours are always read from the game, never from the document.
- **Drop rules**: the ghost turns red where `validateLayout` would refuse (in a no-go cell; a marker or structure outside playable). Refused drops do nothing.
- **Selection panel** gains Team, Objective, Zone and Seq pickers (only those the type's refs allow), Mirror ↔ / ↕ / ⟳180 for the selection or the whole layout (`transform`), and "Mirror for the other team" (`mirrorForTeam` with a team picker).
- **Checks panel**: site conflicts first (with an "I have permission for this at this site" tick per conflict, calling `layout_ack`), then errors, then `layoutWarnings`, then the soft checklist ("Red has no start point", "Objective 2 is not on the map"). Clicking an entry selects the element.
- **Site rules strip** above the canvas lists the base's rules as soon as the layout has a base.
- **Density read-out** in the status bar: "Playable 14,500 sq ft · 20 players = 725 sq ft each" from `players_max`.
- **Annotations**: shift-click a marker drops a 20 ft ring, alt-shift-click a 50 ft ring; Measure can "Pin" a measurement; pinned rings and measures are saved in `annotations` and toggled with the Rings switch.
- **Snap to element** (toggle, default on) while moving: `snapToElements`.
- **Rebase review**: when `base_newer`, a notice "This field has changed (v3 → v5)" with Review (opens the editor on the new version through `layout_rebase_preview`, highlights violations, "Use the new version" calls `layout_rebase` once errors are fixed) and Keep as is (`layout_dismiss_rebase`).
- **Free grid** layouts: the canvas size controls from base mode are available (playable mask paint/erase too); on a base they are hidden.
- **Save queue**: `bgm-store` with `send = layout_save`; a `conflicts` refusal shows the conflicts in the Checks panel and keeps local state.

- [ ] **Step 1: Write failing e2e tests** (signed in as `Emily_BH`; set-up creates a game with teams Red and Blue and a `capture_flag` objective through the AJAX API, a field with a no-go zone): layout on the field; base elements are not selectable (clicking the field's tree selects nothing); drag Red start from the palette onto playable, reload, still there; a drop on the no-go zone leaves the document unchanged; "Mirror for the other team" creates a Blue start; undo / redo; a field rule `no_projectiles` with the game's `projectiles = required` shows a conflict, saving is refused until "I have permission" is ticked.
- [ ] **Step 2: Run**; expected failures. **Step 3: Implement.** **Step 4: Run** the spec and `npm run test:js`; expected pass.
- [ ] **Step 5: Commit**: `… map editor, layout mode`.

---

### Task 8: Layouts on the game page, the share page, the form and the library

**Files:**
- Modify: `orkui/template/default/BattleGame_view.tpl`, `script/battlegame-view.js`, `BattleGame_edit.tpl`, `script/battlegame-edit.js`, `BattleGame_index.tpl`, `script/battlegame-index.js`, `style/battlegame.css`
- Modify: `orkui/template/default/script/battlegame-map/bgm-export.js` (true-scale tiled print)
- Create: `tests/js/bgm-export.tiles.test.js`
- Modify: `tests/e2e/battle-game-map.spec.ts`, `tests/e2e/battle-game-library.spec.ts`

- **Game page and `BattleGame/s/{slug}`**: a Layouts section loaded with `layout_list` (lazy, on scroll into view): layout switcher, read-only map with pan / zoom / Fit, tap for name, note, team and objective, layer and ring toggles, legend, site-rule badges beside the layout name ("Drawn for a no-archery site", "Site capacity 16"), acknowledged conflicts as visible notes ("Archery used here by permission"), the soft checklist, Export (SVG / PNG / Print). For the owner: the "This field has changed" notice and "Edit layout". The base's name shows only when `base.name` is present.
- **Form section 15 "Field layouts"**: list (name, base name or "Free grid", generic badge, needs-review badge), Add a layout (dialog: name, kind site / generic, base picker from `field_list` scope `all` with my park's first, or a free grid size in feet), rename, reorder (drag or up / down buttons), delete (themed confirm), Open in editor. Shown only after the game exists.
- **Form section 7 site guidance**: beside each switch, a note from `site_notes` ("2 of your layouts are on no-archery sites"); after a save, `layouts_needing_review` lists the layouts to visit.
- **Form save response**: `layout_refs_cleared > 0` shows "N map markers lost their team or objective; their layouts are marked for review."
- **Library**: card badge "Has a layout for a no-archery site" per roll-up rule (phrased "has a layout for", never "is"); "Has a layout" filter; "Match my field": a picker of fields I can view; choosing one switches on the "My constraints" filters its hard rules imply (`no_projectiles` → Works without archery; `no_thrown` → Nothing thrown; `no_siege` → No siege; `no_stakes` → Nothing staked; `max_players` → Fits N players with N = cap) and shows which were switched on; nothing else changes.
- **True-scale print**: `BgmExport.tiles(gridW, gridH, ftPerInch, page = {w: 7.5, h: 10}, overlapIn = 0.25) -> [{col, row, x, y, w, h}]` in cell units (pure; tested), and `printTrueScale(input, ftPerInch)` rendering one page per tile with corner overlap marks and a "page c, r of …" caption. Print dialog offers "Fit to one page" and "True scale: 1 in = 10 / 20 / 40 ft".

- [ ] **Step 1: Write failing tests**: `tiles(48, 32, 20)` → 2 × 2 pages with the documented overlap (pin the numbers); e2e: a signed-out visitor opens the share link of a game with a layout on a private field and sees the map and legend but not the field's name; the form shows section 15 and Add a layout creates a free-grid layout; the library card shows the site badge after a layout on a `no_projectiles` field exists; "Match my field" switches on "Works without archery".
- [ ] **Step 2: Run**; expected failures. **Step 3: Implement.** **Step 4: Run** `npm run test:js`, both e2e specs. Expected: pass.
- [ ] **Step 5: Commit**: `… layouts on the game page, form and library`.

---

### Task 9: Guide

- [ ] Add "Layouts" to `docs/battle-game-library-guide.md` (adding a layout, the palette, mirror for the other team, warnings, site rules and "I have permission", field changes and Review, free-grid and generic layouts, printing at true scale). Commit: `… layout guide`.

---

## Acceptance criteria

- On "City Park, Field 3" an author drops two team starts, mirrors them to the other team, drops three numbered capture points, and sees spawn distances; a drop on the parking lot is refused by the editor and by the server.
- A second layout of the same game on another park's field works; a seventh is refused.
- Deleting a team in the form clears its markers' references, flags the layouts for review and reports it; nothing moves.
- The game page and the share page show the layouts read-only with legend, scale bar, site badges and acknowledged conflicts; exports and true-scale print work.
- The library shows "Has a layout for a no-archery site" badges and the "Match my field" filter.
- All `BattleGame*` PHP suites and `npm run test:js` pass; integration ran against the sandbox.

## Risks

- **Transactions across classes**: `onGameRowsDeleted` and `copyForGame` run inside `BattleGame`'s transaction. They must use the same depth-counted helpers and never `COMMIT`; a nested `START TRANSACTION` issued raw would silently commit the outer one in MariaDB (see `class.Survey.php` `exec()` docblock).
- **Grid change between base versions** cannot be rebased automatically (no scaling, call 36). Phase 6 refuses it with `grid_mismatch`; phase 7's transform could later offer an offset.
- **Large games with many layouts on one field**: the recompute is batched; it is still synchronous in the request that edits a field's rules.
- **Palette names come from the game**: the renderer must take `game.teams` at render time; a document never stores a team name or colour.

## Spec deviations (decided in this plan; the builder follows the plan)

1. **`validateLayout($doc, $baseDoc, $refs)`** takes team, objective **and zone** ids; the §9.2 signature omits zones although §7.5 lets elements reference zone rows.
2. **A `game_zone` layout type** and the `ZONE_LAYOUT_TYPE` map are added so every zone row kind has an area to drop (the §7.5 list has no neutral named-zone type).
3. **`dismissed_version`** column on `ork_battlegame_layout` stores "Keep as is" (§7.3 needs it to hide the notice "until the next version"; §7.2's table had nowhere to keep it). It is phase 6's own new table, so no core `ALTER`.
4. **Unacknowledged hard conflicts block every save of a based layout**, not just create and rebase; creating a layout is allowed and returns the conflicts so the editor asks first. `ask` (game switch unset) never blocks.
5. **Acknowledgements record a value signature** (`sig`) so "cleared when that rule's value changes" is checkable; a copy of a game gets its layouts with acks emptied (they are the original author's).
6. **A generic layout is always a free grid**, at most one per game (§13.1 implies it; §7.2 did not enforce it).
7. **Rebasing to a version with a different grid is refused** (`grid_mismatch`); nothing is ever scaled or shifted automatically (calls 21, 36).
8. **§12.4's SQL comment "and on ork_battlegame_layout: site_rules, acks, kind"** duplicates §7.2; there is one `CREATE TABLE` with all three.
9. **Layout delete is a hard delete** (layouts have no history, non-goal) with `layout_count` and roll-up updated in the same transaction.
10. **Extra action `layout_dismiss_rebase`** (not in the §9.3 table).
11. **`BattleGame::update` / `copy` / `get` / `search` are extended here** (phase 1-3 methods): reference clearing, copy remap, `site_notes`, `has_layout`, `site_rule[]`.
