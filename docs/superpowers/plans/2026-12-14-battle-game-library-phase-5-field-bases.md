# Battle Game Library, Phase 5: Field Bases and the Map Editor: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A player, park or kingdom can draw a playing site once on a 5 ft grid (playable cells of any shape, named no-go zones with safety notes, terrain, features and labels), save it as a versioned, shareable field base with site rules, view it read-only, clone it, and export it to SVG, PNG and print.

**Architecture:** The server never draws. A pure PHP validator (`BattleGameMap`) and a pure JS validator (`bgm-core.js`) agree on one JSON document format, kept in step by one shared fixture directory that both test suites run. `BattleGameField` owns all field SQL (versions, sharing, rules, clone, transfer). One client renderer (`bgm-render.js`) turns a document into a virtual SVG tree that is mounted for the viewer, the editor and the exports. The editor (`bgm-editor.js` + `bgm-tools.js` + `bgm-store.js`) is vanilla JS and Pointer Events.

**Tech Stack:** PHP 8.3, MariaDB (InnoDB, `utf8mb4_uca1400_ai_ci`), plain-PHP `.tpl`, vanilla JS UMD modules, SVG, PHPUnit (`tests/Unit`, `tests/Integration`), `node --test`, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-14-battle-game-library-design.md`: §4 calls 18-24 and 27-29, §7.1, §7.3, §7.4, §9.1-9.3 (field rows), §10, §11.1 (field bases table), §11.2, §11.3 (field warnings), §11.4, §12.2, §15 (phase 5 rows), §16 item 5. Read those sections before starting.

**Prerequisites:** Phases 1 to 4 are built and merged into `feature/battle-game-library` (`BattleGameCatalog`, `BattleGame` with `canView` / `visibleWhere` / `viewer()`, `Model_BattleGame` with its CSRF token, `Controller_BattleGame`, `Controller_BattleGameAjax`, `battlegame.css`, the activity table with `subject_type = 'field'`, the unshare/release/remove/restore actions taking `subject`). The master conventions file `docs/superpowers/plans/2026-12-14-battle-game-library-README.md` is binding; where this plan and the README disagree on a shared name (commit prefix, helper names, wire shape), **the README wins** and the builder notes the difference in the task's commit message.

## Global Constraints

- Everything in the README's shared conventions applies. In particular: SQL only in `system/lib/ork3/`; `orkui/model/model.BattleGame.php` is the only place under `orkui/` that instantiates the domain classes; controllers never touch the DB; templates are plain PHP.
- **Every `system/lib/ork3/class.*.php` file is required and instantiated with `new ClassName()` (no arguments) by `startup.php` on every request** (lines 84-104). So each new class file holds exactly one class named after the file, with no required constructor arguments and a constructor that does no I/O. Pure static classes (`BattleGameMap`) are plain `final class` with static methods; DB classes copy `Survey`'s constructor (`global $DB; $this->db = $DB;`).
- DB writes: `$this->db->Clear()` before every statement; `ExecuteChecked` for writes; transactions through the depth-counted `exec('START TRANSACTION' | 'COMMIT' | 'ROLLBACK')` helper copied from the bottom of `class.Survey.php` (`fetchAll`, `fetchRow`, `exec`, `execAll`, `abort`, `lastInsertId`, `ok`, `fail`, `denied`, `esc`). Ids cast `(int)`; strings through `esc()`; catalogue keys matched against constants, never interpolated raw.
- JSON documents: raw string capped at 262,144 bytes **before** `json_decode`; decoded with `json_decode($raw, true, 8)`; stored re-encoded from the cleaned array (`json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)`), never the raw post.
- One cell is 5 ft. `cell_ft` is the constant `5`. Every length shown to a person is in feet.
- Not-found and not-allowed answer the same (`{status:1, error:'Field not found.'}`), for a missing id, a hidden id and a deleted id.
- The SVG renderer builds nodes only through its vnode tree and `document.createElementNS`; text through `textContent`; class names and pattern ids only from catalogue keys. No document value is ever concatenated into markup, an attribute name, a `style` string, a URL or a CSS class.
- UI: no native `alert` / `confirm` / `prompt` (the browser's own `beforeunload` prompt is the one exception); tooltips via `data-tip`; dark mode via `html[data-theme="dark"]` or `--ork-*` variables; new CSS classes prefixed `bgm-` (map) or `bgl-` (library pages); tap targets at least 44 px; text inputs 16 px.
- Git: branch `feature/battle-game-library` only. Stage explicit paths; run `git diff --cached --stat` before every commit; never `git add -A`; never stage `system/lib/ork3/class.Authorization.php`; never push; never open a PR. Before editing an existing PHP file run `awk '/^\t/{c++}END{print c+0}' <file>`; if non-zero, run the repo's php-cs-fixer on it first and commit that separately (the pre-commit hook reformats staged PHP anyway).
- Commit messages use the README's prefix (if it gives none: `Battle games: <what>`) and end with the session's attribution trailer.

## Dev Runbook

From `/home/user/ORK3`:

- PHP dependencies (once): `composer install` (there is no `vendor/` in a fresh checkout).
- PHP unit tests: `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Unit/BattleGameMapTest.php`
- PHP integration tests need the docker sandbox DB (`ork3-php8-test-db` on 127.0.0.1:19307, `ork_test`). Without it `ork3_test_db_available()` is false and every integration test **skips**; a skip is not a pass. Report skips in the task summary. Run: `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Integration/BattleGameFieldTest.php`
- JS tests: `npm run test:js` (runs `node --no-maglev --test "tests/js/**/*.test.js"`).
- Apply a migration (when docker is up):
  ```bash
  docker exec -i ork3-php8-db mariadb -uroot -proot ork < db-migrations/2026-12-14b-battle-game-fields.sql
  docker exec -i ork3-php8-test-db mariadb -uroot -proot ork_test < db-migrations/2026-12-14b-battle-game-fields.sql
  docker restart ork3-php8-app
  ```
- Playwright: `ORK3_E2E_BASE_URL=http://127.0.0.1:19080/orkui/ npx --no-install playwright test tests/e2e/battle-game-map.spec.ts --project=chromium`. Local accounts as in `tests/e2e/survey-roles.spec.ts` (password `password`; `loulee` is a park 277 officer, `Emily_BH` and `Dex_FF` share kingdom 31, `Carter_EtH` is elsewhere). Never sign in or out as `admin` or `heraldsbridge` in a browser.
- Do not run `bin/run-ork-db-checks.sh`, `bin/run-unit-tests.sh` or `bin/ork-db deploy-sandbox` unless the README says so. No destructive SQL against `ork`.

## Review Focus

1. **PHP and JS reach the same verdict** for every fixture in `tests/fixtures/battlegame-maps/` (error codes and paths, warning codes, summary). Pinned in Tasks 2 and 3.
2. **Saving a pinned version creates a new version; saving an unpinned one overwrites it**; metadata edits never create a version; a stale `version` is refused. Pinned in Task 4.
3. **A private field never leaks** through `field_list`, its count, `field_get` by id, a guessed slug, or the clone of a clone. Pinned in Task 4.
4. **An officer of another park cannot create, edit or transfer into a park they do not officer**, and a former officer loses access. Pinned in Task 4.
5. **A label whose text is `<script>alert(1)</script>`** and a no-go name of `"><svg onload=…>` render as text in the viewer, the editor and the exported SVG. Pinned in Tasks 6 and 10.

---

## Shared definitions (used by every task)

### Map catalogue (PHP is the source; JS reads a copy)

Add to `BattleGameCatalog` (phase 1 may already declare `FIELD_ELEMENT_TYPES` and `SITE_RULES`; if so, make the keys match this table exactly and keep the phase 1 labels):

```php
public const CELL_FT = 5;

/** Shape kinds: 'cells' (row runs), 'rect', 'line', 'polygon', 'point'. AREA = cells|rect|polygon. */
public const MAP_SHAPES_AREA = ['cells', 'rect', 'polygon'];

/** Field document layers => type => [label, allowed shape kinds]. Fixed; no user-made layers. */
public const FIELD_ELEMENT_TYPES = [
    'terrain' => [
        'rough'    => ['Rough ground', ['cells', 'rect', 'polygon']],
        'water'    => ['Water',        ['cells', 'rect', 'polygon']],
        'woods'    => ['Woods',        ['cells', 'rect', 'polygon']],
        'hill'     => ['Hill',         ['cells', 'rect', 'polygon']],
        'mud'      => ['Mud',          ['cells', 'rect', 'polygon']],
        'sand'     => ['Sand',         ['cells', 'rect', 'polygon']],
        'pavement' => ['Pavement',     ['cells', 'rect', 'polygon']],
    ],
    'features' => [
        'tree'         => ['Tree',          ['point']],
        'wall'         => ['Wall',          ['line']],
        'fence'        => ['Fence',         ['line']],
        'structure'    => ['Structure',     ['cells', 'rect', 'polygon']],
        'path'         => ['Path',          ['line']],
        'road'         => ['Road',          ['line', 'cells', 'rect']],
        'hazard'       => ['Hazard',        ['point', 'cells', 'rect', 'polygon']],
        'bench'        => ['Bench',         ['point', 'line']],
        'gate'         => ['Gate',          ['point', 'line']],
        'context_area' => ['Context area',  ['cells', 'rect', 'polygon']],
        'other'        => ['Other',         ['point', 'line', 'cells', 'rect', 'polygon']],
    ],
];

/** Site rules (§12.2): key => [label, level: hard|soft|info, value: none|int|text]. */
public const SITE_RULES = [
    'no_projectiles'  => ['No projectiles',            'hard', 'none'],
    'no_thrown'       => ['Nothing thrown',            'hard', 'none'],
    'no_siege'        => ['No siege weapons',          'hard', 'none'],
    'no_stakes'       => ['Nothing staked in the ground', 'hard', 'none'],
    'no_structures'   => ['No structures',             'hard', 'none'],
    'max_players'     => ['Capacity',                  'hard', 'int'],
    'hard_surface'    => ['Hard surface',              'soft', 'none'],
    'shared_space'    => ['Shared public space',       'soft', 'none'],
    'no_fire'         => ['No fire or pyrotechnics',   'info', 'none'],
    'no_alcohol'      => ['No alcohol',                'info', 'none'],
    'quiet_hours'     => ['Quiet hours',               'info', 'text'],
    'time_window'     => ['Usable hours',              'info', 'text'],
    'permit_required' => ['Permit or booking needed',  'info', 'none'],
    'no_night_play'   => ['Closes at dusk',            'info', 'none'],
    'other'           => ['Other',                     'info', 'text'],
];
```

Add these keys to `BattleGameCatalog::LIMITS` (create the constant if phase 1 did not; never remove phase 1 keys):

```php
'map_doc_bytes' => 262144, 'map_depth' => 8, 'grid_min' => 4, 'grid_max' => 120,
'map_elements' => 400, 'map_labels' => 100, 'map_nogo' => 30, 'map_annotations' => 20,
'map_runs' => 4000, 'map_points' => 50, 'label_margin' => 10,
'text_name' => 40, 'text_note' => 120, 'text_label' => 80,
'fields_per_player' => 50, 'fields_per_org' => 100, 'field_rules' => 20,
'field_notes' => 1000, 'field_name' => 120, 'field_address' => 200,
'rule_value_text' => 120, 'rule_note' => 200, 'max_players_cap' => 2000,
```

Add `public static function mapCatalog(): array` returning exactly:
`['cell_ft' => 5, 'field_types' => FIELD_ELEMENT_TYPES as {layer: {type: {label, shapes}}}, 'site_rules' => {key: {label, level, value}}, 'limits' => the map_* / grid_* / text_* / label_margin subset]`, and include it in `forClient()` under the key `map`. Phase 6 extends `mapCatalog()` with `layout_types`.

`tests/fixtures/battlegame-maps/catalog-map.json` is a committed copy of `json_encode(BattleGameCatalog::mapCatalog(), JSON_PRETTY_PRINT)`. A unit test pins it (Task 2); regenerate it with `php tools/battlegame/dump-map-catalog.php > tests/fixtures/battlegame-maps/catalog-map.json` (a 6-line script: require `startup.php` under `ENVIRONMENT=TEST`, echo the JSON plus a newline).

### Field document, schema 1 (spec §7.4; this section is normative)

```json
{
  "schema": 1, "kind": "field", "cell_ft": 5,
  "grid": { "w": 48, "h": 32 },
  "north": 0,
  "playable": [[4, 6, 30], [5, 6, 30]],
  "nogo": [ { "id": "n1", "name": "Parking lot", "note": "Cars. Stay out.", "runs": [[0, 34, 47]] } ],
  "layers": [
    { "id": "terrain",  "elements": [ { "id": "e1", "type": "water", "shape": { "kind": "cells", "runs": [[20, 0, 47]] }, "name": "Creek", "note": "" } ] },
    { "id": "features", "elements": [ { "id": "e3", "type": "tree", "shape": { "kind": "point", "x": 12, "y": 9 } } ] }
  ],
  "labels": [
    { "id": "l1", "text": "Field 3", "at": [18.0, 2.5], "size": "l", "rot": 0 },
    { "id": "l2", "text": "Gate", "at": [-3.0, 10.0], "size": "s", "rot": 0, "leader": { "to": [6.0, 10.0], "arrow": true } },
    { "id": "l3", "text": "Slippery", "attach": "e1", "offset": [0.0, -1.0], "size": "s", "rot": 0 }
  ]
}
```

Rules (both validators implement them in this order; "error" = `{code, path}`; `path` is a JSON path with indices, e.g. `layers[1].elements[0].shape`):

1. **Envelope.** Raw size > `map_doc_bytes` → `too_large` (path `''`), stop. Not decodable / not an object → `bad_json`, stop. Depth > 8 → `too_deep`, stop. `schema !== 1` → `bad_schema`; `kind !== 'field'` → `bad_kind`; `cell_ft !== 5` → `bad_cell_ft`; any of these three stops validation.
2. **Grid.** `grid.w`, `grid.h` integers in 4..120, else `bad_grid` (stop).
3. **north**: integer 0..359, default 0 when absent; else `bad_north`.
4. **Counts** (checked before walking): elements across layers > 400 `too_many_elements`; labels > 100 `too_many_labels`; nogo > 30 `too_many_nogo`; total runs (playable + every nogo + every `cells` shape) > 4000 `too_many_runs`. Any count error stops validation.
5. **Ids.** Every nogo, element and label `id` matches `^[a-z][0-9]{1,5}$` (`bad_id`) and is unique across the whole document (`dup_id` on the second occurrence). Layer ids are not ids: `layers` must be exactly the two objects `terrain` then `features` (missing ones are added empty; any other id → `bad_layer`).
6. **Runs** (playable, nogo runs, `cells` shapes): each run is `[y, x0, x1]` integers with `0 <= y < h`, `0 <= x0 <= x1 < w` (`out_of_grid` otherwise); the list is sorted by `y` then `x0` and no two runs on one row overlap or touch (`x0 > prev.x1 + 1`), else `bad_runs`. Editors always emit canonical runs (`toRuns`).
7. **Cell roles.** `playable` non-empty (`playable_empty`); a cell in `playable` and in any nogo zone → `nogo_overlap` (path `nogo[i]`, reported once per zone); two nogo zones may overlap each other. A nogo zone needs a non-empty `name` (`nogo_name_required`) and non-empty runs (`bad_runs`).
8. **Elements.** `type` in `FIELD_ELEMENT_TYPES[layer]` (`bad_type`, skip the element); `shape.kind` in that type's list (`bad_shape_kind`, skip). Shapes: `point {x, y}` integers, a cell inside the grid; `rect {x, y, w, h}` integers, `w >= 1`, `h >= 1`, wholly inside the grid (`bad_rect` / `out_of_grid`); `line {points}` 2..50 corner points, each `0..w` × `0..h` (`too_few_points` / `too_many_points` / `out_of_grid`); `polygon {points, fill?}` 3..50 corner points, simple (`bad_polygon`), `fill` boolean default `true` for area types; `cells {runs}` per rule 6. The first shape error ends that element's checks.
9. **Text.** Strip `[\x00-\x1F\x7F]` silently, trim, then measure in code points (PHP `mb_strlen`, JS `Array.from(s).length`): element `name` ≤ 40, `note` ≤ 120; nogo `name` ≤ 40, `note` ≤ 120; label `text` 1..80. Over → `text_too_long` (path to the key). Empty label text → `label_empty`.
10. **Labels.** Exactly one of `at` or `attach`. `at` / `offset` / `leader.to` are numbers with at most one decimal place (`Math.abs(v * 10 - Math.round(v * 10)) < 1e-9`); `at` and `leader.to` within `[-10, w + 10] × [-10, h + 10]` (`bad_label_pos`); `offset` within `[-20, 20]`; `attach` and `leader.to_element` name an element id in this document (`bad_attach`); `size` in `s|m|l` default `m` (`bad_size`); `rot` integer multiple of 15 in 0..345 default 0 (`bad_rot`); `leader.arrow` boolean default false.
11. **Unknown keys** anywhere are dropped from the clean document, never an error.

Warnings (never block; `{code, path}`): `playable_disconnected` (playable cells form more than one 4-connected component; path `playable`); `playable_on_edge` (any playable cell has `x = 0`, `y = 0`, `x = w - 1` or `y = h - 1`; path `playable`).

Summary: `{grid_w, grid_h, playable_cells, nogo_cells, element_count, label_count}`. `nogo_cells` counts distinct cells covered by any nogo zone.

### Geometry (identical in PHP and JS; integer arithmetic only)

- **Rect → cells**: `x..x+w-1` × `y..y+h-1`.
- **Point → cell** `(x, y)`.
- **Line → edge samples.** For each segment `(x0, y0) → (x1, y1)` (corner coordinates) let `n = max(|dx|, |dy|)`; corner points `p_k = (x0 + floor((2·dx·k + n) / (2n)), y0 + floor((2·dy·k + n) / (2n)))` for `k = 0..n` (`n = 0`: no samples). For each consecutive pair `p_k, p_{k+1}`: if both coordinates change, the sample is the single cell `(min x, min y)`; if only `x` changes, the sample is the cell pair `(min x, y−1)` and `(min x, y)`; if only `y` changes, `(x−1, min y)` and `(x, min y)`. Cells outside the grid are dropped from a pair. A sample is **inside** a cell set when at least one of its cells is in it, and **hits** a set when all of its in-grid cells are in it (an empty pair never hits). PHP uses `floor((float)…)`; JS uses `Math.floor`; the values are exact.
- **Polygon outline** = its closed line (last point back to the first). **Filled polygon → cells**: cell `(x, y)` is in when the doubled centre `P = (2x+1, 2y+1)` is inside or on the boundary of the polygon with doubled vertices: on-edge test by integer cross product `== 0` within the edge's bounding box; otherwise even-odd ray casting `((yi > Py) !== (yj > Py)) && (Px·(yj−yi) < xi·(yj−yi) + (Py−yi)·(xj−xi))` evaluated with the sign of `(yj − yi)` handled by comparing `(Px − xi)·(yj − yi)` and `(Py − yi)·(xj − xi)` after normalising so `yj > yi`. `Py` is odd and every doubled vertex `y` is even, so no ray passes through a vertex. Only cells in the polygon's bounding box are tested.
- **Simple polygon**: no two non-adjacent edges intersect or touch (integer orientation tests, collinear overlap included); no zero-length edge; at least 3 distinct points.
- **Cell sets** in JS are `Uint8Array(w*h)`; in PHP a string of `w*h` bytes (`str_repeat("\0", $w*$h)`, set with `$s[$i] = "\1"`). Index `y*w + x`. Canonical runs come from scanning rows left to right.
- **Distance** between two cells: straight line between cell centres, `5 * sqrt(dx² + dy²)` feet, shown rounded to the nearest foot.

---

### Task 1: Migration, classification, catalogue additions

**Files:**
- Create: `db-migrations/2026-12-14b-battle-game-fields.sql`
- Modify: `tools/ork-db/manifests/migration-classification.json5` (one entry)
- Modify: `system/lib/ork3/class.BattleGameCatalog.php` (constants and `mapCatalog()` above)
- Create: `tools/battlegame/dump-map-catalog.php`
- Create: `tests/fixtures/battlegame-maps/catalog-map.json`
- Modify: `tests/Unit/BattleGameCatalogTest.php`

- [ ] **Step 1: Write the migration** (full text):

```sql
-- Battle Game Library, phase 5: field bases, their drawing versions and site rules.
-- Spec: docs/superpowers/specs/2026-12-14-battle-game-library-design.md §7.1, §7.3, §12.2.
-- New tables only; CREATE TABLE IF NOT EXISTS, so re-running is a no-op.
-- After applying: docker restart ork3-php8-app (APCu schema cache).

CREATE TABLE IF NOT EXISTS ork_battlegame_field (
  field_id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_type        ENUM('player','park','kingdom') NOT NULL DEFAULT 'player',
  owner_id          INT NOT NULL,
  created_by        INT NOT NULL,
  name              VARCHAR(120) NOT NULL,
  park_id           INT NOT NULL DEFAULT 0,
  address           VARCHAR(200) NOT NULL DEFAULT '',
  notes             VARCHAR(1000) NOT NULL DEFAULT '',
  surface           VARCHAR(12) NOT NULL DEFAULT 'unset',
  environment       ENUM('outdoor','indoor') NOT NULL DEFAULT 'outdoor',
  current_version   INT UNSIGNED NOT NULL DEFAULT 1,
  grid_w            SMALLINT UNSIGNED NOT NULL,
  grid_h            SMALLINT UNSIGNED NOT NULL,
  playable_cells    INT UNSIGNED NOT NULL DEFAULT 0,
  nogo_cells        INT UNSIGNED NOT NULL DEFAULT 0,
  visibility        ENUM('private','park','kingdom','public') NOT NULL DEFAULT 'private',
  scope_park_id     INT NOT NULL DEFAULT 0,
  scope_kingdom_id  INT NOT NULL DEFAULT 0,
  share_slug        CHAR(16) NULL,
  parent_id         INT UNSIGNED NULL,
  status            ENUM('active','deleted','removed') NOT NULL DEFAULT 'active',
  hold_by           INT NULL,
  hold_at           DATETIME NULL,
  hold_reason       VARCHAR(300) NULL,
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  PRIMARY KEY (field_id),
  UNIQUE KEY uq_share_slug (share_slug),
  KEY idx_owner (owner_type, owner_id, status),
  KEY idx_park (park_id, status),
  KEY idx_scope_park (scope_park_id, status, visibility),
  KEY idx_scope_kingdom (scope_kingdom_id, status, visibility),
  FULLTEXT KEY ft_name (name, address)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_field_version (
  field_id       INT UNSIGNED NOT NULL,
  version        INT UNSIGNED NOT NULL,
  doc            MEDIUMTEXT NOT NULL,
  doc_schema     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  change_note    VARCHAR(200) NOT NULL DEFAULT '',
  created_by     INT NOT NULL,
  created_at     DATETIME NOT NULL,
  PRIMARY KEY (field_id, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_field_rule (
  field_id    INT UNSIGNED NOT NULL,
  rule        VARCHAR(20) NOT NULL,
  value_int   INT NULL,
  value_text  VARCHAR(120) NOT NULL DEFAULT '',
  note        VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (field_id, rule)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- To remove phase 5 (only after phase 6+ is removed):
-- DROP TABLE IF EXISTS ork_battlegame_field_rule;
-- DROP TABLE IF EXISTS ork_battlegame_field_version;
-- DROP TABLE IF EXISTS ork_battlegame_field;
```

- [ ] **Step 2: Classify** (append inside the map, keep JSON5 commas valid):

```json5
    "2026-12-14b-battle-game-fields.sql": { "class": "S", "render": "full", "notes": "Battle game field bases: ork_battlegame_field, _field_version, _field_rule; CREATE TABLE IF NOT EXISTS, DDL only, idempotent" }
```

- [ ] **Step 3: Write the failing catalogue tests** in `tests/Unit/BattleGameCatalogTest.php`:
  - `testMapCatalogMatchesCommittedCopy`: `assertJsonStringEqualsJsonFile(ORK3_ROOT . '/tests/fixtures/battlegame-maps/catalog-map.json', json_encode(BattleGameCatalog::mapCatalog()))`, with the failure message `Regenerate with php tools/battlegame/dump-map-catalog.php`.
  - `testSiteRuleKeysFitColumn`: every `SITE_RULES` key has `strlen <= 20`; every level is `hard|soft|info`; every value kind is `none|int|text`.
  - `testFieldTypesKeysFitAndShapesKnown`: every type key `<= 20` chars; every shape in `['cells','rect','line','polygon','point']`.
  - `testForClientCarriesMap`: `BattleGameCatalog::forClient()['map']['cell_ft'] === 5`.
- [ ] **Step 4: Run** `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Unit/BattleGameCatalogTest.php`. Expected: the four new tests fail.
- [ ] **Step 5: Implement** the constants and `mapCatalog()`, write `tools/battlegame/dump-map-catalog.php`, generate the JSON copy.
- [ ] **Step 6: Run the tests.** Expected: pass. Apply the migration per the runbook if docker is up; confirm `SHOW TABLES LIKE 'ork_battlegame_field%'` returns 3 rows in both `ork` and `ork_test`.
- [ ] **Step 7: Commit** `db-migrations/2026-12-14b-battle-game-fields.sql tools/ork-db/manifests/migration-classification.json5 system/lib/ork3/class.BattleGameCatalog.php tools/battlegame/dump-map-catalog.php tests/fixtures/battlegame-maps/catalog-map.json tests/Unit/BattleGameCatalogTest.php`: `… field tables and map catalogue`.

---

### Task 2: Shared fixtures and the PHP validator (`BattleGameMap`)

**Files:**
- Create: `system/lib/ork3/class.BattleGameMap.php`
- Create: `tests/fixtures/battlegame-maps/*.json` (at least the 24 listed below)
- Create: `tests/Unit/BattleGameMapTest.php`

**Interfaces (produces):**

```php
final class BattleGameMap
{
    /** Decode with the size and depth caps. ['ok'=>bool, 'doc'=>?array, 'errors'=>list] */
    public static function decode(string $raw): array;
    /** [clean ?array, errors list<{code,path}>, warnings list<{code,path}>, summary array]. clean is null when errors is non-empty. */
    public static function validateField(array $doc): array;
    /** ['w'=>int,'h'=>int,'playable'=>string(bytes),'nogo'=>string(bytes)] */
    public static function cellRoles(array $fieldDoc): array;
    /** Canonical runs from a byte set. */
    public static function toRuns(string $set, int $w, int $h): array;
    public static function runsToSet(array $runs, int $w, int $h): string;
    /** Cells of an area shape as a byte set; [] for line/point use edgeSamples()/the point. */
    public static function rasterizeArea(array $shape, int $w, int $h): string;
    /** list<list<[x,y]>>: one entry per sample, 1 or 2 cells, in-grid only. */
    public static function edgeSamples(array $points, bool $closed, int $w, int $h): array;
    public static function isSimplePolygon(array $points): bool;
    public static function countComponents(string $set, int $w, int $h): int; // 4-connectivity
    public static function stripText(string $s): string;
}
```

Fixture file format (one document per file; the same files are read by Task 3):

```json
{
  "name": "L-shaped field with a parking lot no-go zone",
  "kind": "field",
  "raw": null,
  "doc": { "...": "the document, or omitted when raw is given" },
  "expect": {
    "errors":   ["nogo_overlap nogo[0]"],
    "warnings": [],
    "summary":  { "playable_cells": 1180, "nogo_cells": 28 }
  }
}
```

`raw` (a string) is used instead of `doc` for envelope cases (bad JSON, oversize: build the oversize string in the test from `raw: "@oversize"`, a marker both suites expand to `'{"schema":1,"pad":"' + 'x'.repeat(262200) + '"}'`). `errors` and `warnings` are `"<code> <path>"` strings compared as sorted lists; `summary` keys present are compared, others ignored (summary is only checked when `errors` is empty).

Required fixtures (file names are the case names): `field-valid-rect`, `field-valid-l-shape` (two rects of playable as runs, a tree, a fence line, three labels including a leader and an attached label), `field-valid-polygon-terrain` (concave polygon woods), `field-warn-disconnected`, `field-warn-edge`, `field-err-playable-empty`, `field-err-nogo-overlap`, `field-err-nogo-name`, `field-err-runs-unsorted`, `field-err-runs-touching`, `field-err-out-of-grid`, `field-err-bad-grid` (w 3), `field-err-bad-type` (a `tree` in terrain), `field-err-bad-shape-kind` (a `tree` as a line), `field-err-polygon-self-intersect` (bow-tie), `field-err-line-too-few`, `field-err-dup-id`, `field-err-bad-id` (`E1`), `field-err-label-pos` (`at` x = w + 11), `field-err-label-decimals` (`at` 1.25), `field-err-label-attach` (attach to `e99`), `field-err-text-long` (41-char name), `field-err-oversize` (`raw: "@oversize"`), `field-err-bad-json` (`raw: "{"`), `field-clean-drops-unknown` (unknown keys at every level; expect no errors; the test also asserts the clean doc has none of them), `field-label-script-text` (label text `<script>alert(1)</script>`; valid).

- [ ] **Step 1: Write the fixtures** listed above with hand-computed expectations (count playable cells by hand for the valid ones).
- [ ] **Step 2: Write the failing tests** in `tests/Unit/BattleGameMapTest.php`:

```php
final class BattleGameMapTest extends \PHPUnit\Framework\TestCase
{
    public static function fixtures(): array
    {
        $out = [];
        foreach (glob(ORK3_ROOT . '/tests/fixtures/battlegame-maps/*.json') as $f) {
            if (basename($f) === 'catalog-map.json') continue;
            $fx = json_decode(file_get_contents($f), true);
            if (($fx['kind'] ?? '') !== 'field') continue;      // phase 6 adds layout fixtures
            $out[basename($f, '.json')] = [$fx];
        }
        return $out;
    }

    private static function raw(array $fx): string
    {
        if (($fx['raw'] ?? null) === '@oversize') return '{"schema":1,"pad":"' . str_repeat('x', 262200) . '"}';
        return $fx['raw'] ?? json_encode($fx['doc']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fixtures')]
    public function testFixture(array $fx): void
    {
        $d = BattleGameMap::decode(self::raw($fx));
        if (!$d['ok']) {
            $codes = array_map(fn($e) => trim($e['code'] . ' ' . $e['path']), $d['errors']);
            sort($codes);
            $this->assertSame($fx['expect']['errors'], $codes);
            return;
        }
        [$clean, $errors, $warnings, $summary] = BattleGameMap::validateField($d['doc']);
        $fmt = function (array $l) { $s = array_map(fn($e) => trim($e['code'] . ' ' . $e['path']), $l); sort($s); return $s; };
        $want = $fx['expect']['errors']; sort($want);
        $this->assertSame($want, $fmt($errors), $fx['name']);
        $wantW = $fx['expect']['warnings']; sort($wantW);
        $this->assertSame($wantW, $fmt($warnings), $fx['name']);
        if (!$errors) {
            foreach ($fx['expect']['summary'] ?? [] as $k => $v) $this->assertSame($v, $summary[$k], "$k in {$fx['name']}");
            $this->assertNotNull($clean);
        }
    }
}
```

  Plus targeted tests: `testCleanDropsUnknownKeys` (walk the clean doc of `field-clean-drops-unknown` recursively for the injected key names); `testRasterizeLShapePolygon` (polygon `[[0,0],[4,0],[4,2],[2,2],[2,4],[0,4]]` on 6×6 gives 12 cells); `testEdgeSamplesAxisAndDiagonal` (line `[[1,1],[3,1]]` → two samples each with cells `(x,0)` and `(x,1)`; line `[[0,0],[2,2]]` → samples `[(0,0)]`, `[(1,1)]`); `testSimplePolygon` (square true, bow-tie false, repeated point false); `testToRunsRoundTrip` (random 20×20 sets survive `runsToSet(toRuns())`); `testComponents`.
- [ ] **Step 3: Run** `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage tests/Unit/BattleGameMapTest.php`. Expected: fails (class missing).
- [ ] **Step 4: Implement** `BattleGameMap` exactly per "Field document" and "Geometry" above. Read limits and types from `BattleGameCatalog` (never duplicate numbers in this class).
- [ ] **Step 5: Run the tests.** Expected: pass.
- [ ] **Step 6: Commit** `system/lib/ork3/class.BattleGameMap.php tests/fixtures/battlegame-maps tests/Unit/BattleGameMapTest.php`: `… field document validator and shared fixtures`.

---

### Task 3: `bgm-core.js` (pure, UMD, no DOM)

**Files:**
- Create: `orkui/template/default/script/battlegame-map/bgm-core.js`
- Create: `tests/js/bgm-core.fixtures.test.js`, `tests/js/bgm-core.geometry.test.js`, `tests/js/bgm-core.edit.test.js`

**Module header** (copy the pattern of `evb-core.js`):

```js
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.BgmCore = factory();
})(this, function () { 'use strict'; /* … */ return { /* api */ }; });
```

**Interfaces (produces):**

- `configure(mapCatalog)`: stores the catalogue (browser: `BglConfig.catalog.map`; tests: `require('../fixtures/battlegame-maps/catalog-map.json')`). Every function below reads limits and types from it.
- Sets: `makeSet(w, h) -> Uint8Array`, `runsToSet(runs, w, h)`, `toRuns(set, w, h)`, `setCount(set)`, `setUnion(a, b)`, `setSubtract(a, b)`, `components(set, w, h) -> int`.
- Geometry: `rasterizeArea(shape, w, h) -> Uint8Array`, `edgeSamples(points, closed, w, h) -> Array<Array<[x,y]>>`, `isSimplePolygon(points) -> bool`, `distanceFt(a, b) -> number` (cells `{x, y}`), `ringCells(cx, cy, radiusFt, w, h) -> Uint8Array` (cells whose centre is within the radius of the centre cell's centre).
- Validation: `decode(raw) -> {ok, doc, errors}`, `validateField(doc) -> {clean, errors, warnings, summary}` (same rules, codes and paths as PHP), `cellRoles(doc) -> {w, h, playable: Uint8Array, nogo: Uint8Array}`, `stripText(s)`.
- Editing (pure; each returns a **new** document, never mutates its input):
  - `newField(wFt, hFt, start)`: `start` in `'rect' | 'l' | 'blank'`; canvas = `ceil(wFt/5) + 12` × `ceil(hFt/5) + 12` cells (6-cell context margin all round, clamped to 4..120); `rect` paints the inner area playable; `l` paints the inner area minus its top-right quarter; `blank` paints nothing (the editor then shows "Paint the playable area"). Layers `terrain` and `features` empty.
  - `paintCells(doc, target, cells, mode)`: `target` is `'playable'`, `{nogo: id}` or `{element: id}` (a `cells` element); `mode` `'add' | 'erase'`. Painting playable removes nothing from no-go: cells under a no-go zone are skipped (the tool shows them red). Painting a no-go zone removes those cells from `playable`.
  - `addElement(doc, layer, el) -> {doc, id}` (assigns `nextId(doc, 'e')` when `el.id` is absent); `updateElement(doc, id, patch)`; `removeElements(doc, ids)` (also removes labels attached to them and clears `leader.to_element` pointing at them).
  - `addNogo(doc, name, note, cells) -> {doc, id}`; `updateNogo`; `removeNogo`.
  - `addLabel`, `updateLabel`, `removeLabels`.
  - `moveElements(doc, ids, dx, dy) -> {doc, clamped: bool}`: translates points, rects, runs and corner points; the whole group's offset is reduced so nothing leaves the grid (`clamped` true when reduced).
  - `resizeCanvas(doc, {top, right, bottom, left}) -> {doc, dropped: [ids]}`: positive adds cells on that side, negative trims; contents shift by `left` / `top`; runs are clipped; an element or label that no longer fits wholly is removed and listed; the result grid stays within 4..120 (else throws `RangeError('grid')`).
  - `nextId(doc, prefix)`: smallest unused `prefix + n`, `n >= 1`.
  - `copyElements(doc, ids) -> clip` (deep copy) and `pasteElements(doc, clip, dx, dy) -> {doc, ids}` (new ids; attached labels come along re-pointed).
- History: `createHistory(limitSteps = 100, limitBytes = 20e6)` with `push(beforeJson, afterJson, label)`, `undo() -> json|null`, `redo() -> json|null`, `canUndo()`, `canRedo()`, `clear()`. A push whose before equals after records nothing; oldest steps drop past either limit.

- [ ] **Step 1: Write the failing fixture-parity test** `tests/js/bgm-core.fixtures.test.js`: load every `tests/fixtures/battlegame-maps/*.json` with `kind: 'field'`, expand `@oversize` the same way as PHP, run `decode` then `validateField`, and assert sorted `"code path"` lists and the summary keys exactly as the PHP test does.
- [ ] **Step 2: Write the failing geometry tests** `tests/js/bgm-core.geometry.test.js`: the same five targeted cases as PHP (L polygon 12 cells, axis and diagonal edge samples, simple polygon, runs round trip, components), plus `distanceFt({x:0,y:0},{x:3,y:4}) === 25`, `ringCells(10,10,20,40,40)` has 49 cells (centre-to-centre distance ≤ 4 cells: count `dx²+dy² <= 16`), and a concave "U" polygon.
- [ ] **Step 3: Write the failing edit tests** `tests/js/bgm-core.edit.test.js`:
  - `newField(200, 150, 'rect')` → grid `52 × 42`, playable 40 × 30 = 1200 cells, `validateField` clean with no warnings.
  - painting playable over a no-go zone leaves those cells non-playable; painting a no-go zone over playable removes them from playable.
  - `moveElements` of a rect at the right edge by +5 clamps and reports `clamped`.
  - `resizeCanvas(doc, {left: 2, top: -1})` shifts a tree from `(5,5)` to `(7,4)` and drops an element on row 0.
  - `removeElements` removes an attached label and clears a `to_element` leader.
  - history: three pushes, undo twice, push a new step, `canRedo()` false; identical before/after records nothing; 101 pushes keep 100.
  - `pasteElements` assigns fresh ids and the input document is unchanged (deep-equal to a copy taken before).
- [ ] **Step 4: Run `npm run test:js`.** Expected: the three new files fail.
- [ ] **Step 5: Implement `bgm-core.js`.** Keep it free of `window`, `document` and `Date`.
- [ ] **Step 6: Run `npm run test:js` and the PHP map test.** Expected: all pass; PHP and JS agree on every fixture.
- [ ] **Step 7: Commit** `orkui/template/default/script/battlegame-map/bgm-core.js tests/js/bgm-core.fixtures.test.js tests/js/bgm-core.geometry.test.js tests/js/bgm-core.edit.test.js`: `… map core (geometry, validation, editing, history)`.

---

### Task 4: `BattleGameField` (all field SQL)

**Files:**
- Create: `system/lib/ork3/class.BattleGameField.php`
- Create: `tests/Support/BattleGameFieldFixture.php` (trait; copy `SurveyOrgFixture`'s `kingdom()`, `park()`, `player()`, `officer()` helpers and its PDO setup; it records every `field_id` it creates and deletes `ork_battlegame_field_rule`, `_field_version`, `ork_battlegame_activity` (`subject_type = 'field'`) and `ork_battlegame_field` rows in teardown, then the org rows). If the README's `tests/Support/BattleGameFixture.php` already provides org helpers, `use` it instead of copying.
- Create: `tests/Unit/BattleGameFieldPureTest.php`, `tests/Integration/BattleGameFieldTest.php`

**Interfaces (produces).** Envelope as the README (Survey-style `['Status' => 0, 'Error' => ''] + payload`; `1` bad request, validation **and not found**; `3` not authorized for a row the caller can see). `$viewer` is the array `BattleGame::viewer()` returns (`uid, park_id, kingdom_id, parent_kingdom_id, is_admin, via_slug`).

```php
class BattleGameField
{
    public function __construct();                                   // global $DB; no I/O
    // pure
    public static function canViewField(array $row, array $viewer, bool $manages, bool $officerOfScope): bool;
    public static function scopeFor(string $ownerType, int $ownerId, int $ownerParkId, int $ownerKingdomId, string $visibility): array; // [scope_park_id, scope_kingdom_id]
    public static function normalizeMeta(array $meta): array;        // [clean, errors] name 1..120, address 200, notes 1000, surface key, environment, park_id int
    public static function normalizeRules(array $rules): array;      // [clean list, errors]; ≤ 20, keys from SITE_RULES, value per kind
    // reads
    public function getRow(int $id): ?array;                         // joins ork_kingdom for scope_parent_kingdom_id
    public function getBySlug(string $slug): ?array;
    public function canManage(int $uid, array $row): bool;           // player owner, or HasAuthority(owner org, AUTH_CREATE); never while suspended/penalty-boxed
    public function ownersFor(int $uid): array;                      // [{type:'player',id:uid,label:'Me'}, {type:'park',id,label}, {type:'kingdom',id,label}]
    public function visibleWhere(array $viewer, string $alias = 'f'): string;
    public function get(int $id, array $viewer, ?int $version = null): array;   // Field{meta, doc, version, versions[], rules[], can_manage, pinned_by, owner_label, share_url?}
    public function listFor(array $viewer, array $filters, int $offset, int $limit): array; // {Total, Rows}
    // writes
    public function create(int $uid, string $ownerType, int $ownerId, array $meta, string $rawDoc): array;   // Id
    public function saveDoc(int $id, int $uid, string $rawDoc, int $loadedVersion, string $note): array;      // Version, Created(bool), Warnings | Stale
    public function updateMeta(int $id, int $uid, array $meta): array;
    public function setRules(int $id, int $uid, array $rules): array;   // Rules, LayoutsAffected (0 in phase 5), NewConflicts (0)
    public function setVisibility(int $id, int $uid, string $visibility): array;
    public function setShareLink(int $id, int $uid, string $mode): array;   // on|off|regenerate
    public function cloneField(int $id, int $uid, string $ownerType, int $ownerId, ?string $slug = null): array;
    public function transfer(int $id, int $uid, string $ownerType, int $ownerId): array;
    public function delete(int $id, int $uid): array;
    // phase 6 replaces the body; phase 5 returns []
    protected function pinnedVersions(int $fieldId): array;           // list<int> versions some layout pins
    protected function onRulesChanged(int $fieldId): array;          // ['layouts'=>0,'conflicts'=>0] in phase 5
}
```

Rules the code must follow:

- **canViewField** (spec §6.4, with "owner" = `$manages`): status `deleted` / `removed` → only `viewer.is_admin`; `$manages` → yes; `via_slug !== ''` and equals `share_slug` → yes; `public` → yes; signed in and `kingdom` and (`viewer.kingdom_id == scope_kingdom_id` or (`viewer.parent_kingdom_id > 0` and `== scope_kingdom_id`) or (`row.scope_parent_kingdom_id > 0` and `== viewer.kingdom_id`)) → yes; signed in, `park|kingdom` and `scope_park_id > 0` and `== viewer.park_id` → yes; `$officerOfScope` and `park|kingdom` → yes; else no. ORK admins get no private read (spec Q23 wins over the §11.1 table).
- **visibleWhere** produces the same predicate in SQL, with `$manages` expanded as `(f.owner_type='player' AND f.owner_id=<uid>) OR (f.owner_type='park' AND f.owner_id IN (<officer park ids>)) OR (f.owner_type='kingdom' AND f.owner_id IN (<officer kingdom ids>))` from `ownersFor()`, and the kingdom-parent rule through `LEFT JOIN ork_kingdom sk ON sk.kingdom_id = f.scope_kingdom_id`. Empty id lists render as `IN (0)`. Signed out: `f.status='active' AND (f.visibility='public')` only (slugs never list).
- **ownersFor**: candidates from `ork_authorization` rows with `role IN ('create','admin')` (the `Survey::manageableScopes` pattern, lines 405-480); each candidate confirmed with `HasAuthority($uid, AUTH_PARK|AUTH_KINGDOM, $id, AUTH_CREATE)`; a kingdom officer's list also includes every active park of that kingdom and its principalities (they may manage park-owned fields there). Cache per request in a private array.
- **create**: signed in, not suspended / penalty-boxed (`ork_mundane.suspended`, `penalty_box`); `ownerType` `player` requires `ownerId == uid`; `park` / `kingdom` requires an entry in `ownersFor()`; count limit (`fields_per_player` active fields owned by the player, `fields_per_org` for the org); meta valid; doc through `BattleGameMap::decode` + `validateField` (errors → `Status 1` with `Errors` list as `"code path"`). Insert the field (version 1, summary columns from the summary, `scope_*` 0, `visibility` private) and version row 1 in one transaction; activity `create`.
- **saveDoc** (spec §7.3): manage check; `SELECT … FOR UPDATE` the field; `current_version != loadedVersion` → `['Status'=>1,'Error'=>'This field was changed elsewhere. Reload to see it.','Stale'=>true]`; validate; a doc whose grid differs from the stored grid is allowed; if `current_version` is in `pinnedVersions()` insert `current_version + 1` and bump `current_version`, else `UPDATE` the current version row; update summary columns and `updated_at`; return `Version`, `Created`, `Warnings`. `note` ≤ 200, stored in `change_note`.
- **updateMeta**: never touches versions. **setRules**: replace all rows for the field in one transaction (delete + insert), then `onRulesChanged()`.
- **setVisibility**: manage check; not while `hold_by` is set (unless lowering to private); a player field needs the owner's home park (park level) or kingdom (kingdom level) from `ork_mundane`; scope per `scopeFor`: player → owner's home park and kingdom snapshotted now; park field → `scope_park_id = owner park`, `scope_kingdom_id =` that park's kingdom; kingdom field → `scope_park_id = 0`, `scope_kingdom_id = owner kingdom`. `ProfanityFilter::containsProfanity()` on `name`, every nogo name and note, element names and label texts when raising above private (`Status 1`, error names the first offending item). Activity `visibility`.
- **setShareLink**: 16 chars `[a-z0-9]` from `random_bytes`, retried on a duplicate-key failure up to 5 times; `off` sets `NULL`; activity `link_on` / `link_off`. `share_url` is `UIR . 'BattleGame/f/' . $slug`, returned only to managers.
- **cloneField**: source must pass `canViewField` (slug honoured); target owner checked as in create; copies meta (name prefixed with nothing; the page shows "Copied from"), the **current version only** as version 1, the rules, `parent_id = source`; private, no slug. One transaction.
- **transfer**: player field only; caller must be its owner **and** have the target org in `ownersFor()`; sets `owner_type`, `owner_id`; if visibility is above private, re-snapshot the scope for the new owner. Activity `visibility` with detail `transfer`.
- **delete**: manage check; `status = 'deleted'`; versions stay (phase 6 relies on it). Activity `delete`.
- **get**: resolves by id (or slug), runs `canViewField`; version defaults to current; a non-current version may be read only by a manager, or by phase 6 code through its own path; `pinned_by` = number of layouts pinning any version (0 in phase 5; phase 6 fills it); `share_url` only when `can_manage`.
- **listFor** filters: `scope` in `mine|park|kingdom|public|all`, `q` (FULLTEXT on `name, address`, operators stripped; under 3 chars `name LIKE 'q%'` with `%`/`_` escaped), `park_id` (fields linked to that park or owned by it); order `updated_at DESC`; 25 a page, max 100. `Rows` carry `field_id, name, owner_label, grid_w, grid_h, playable_sqft (= playable_cells × 25), visibility, current_version`.

- [ ] **Step 1: Write the failing pure tests** `tests/Unit/BattleGameFieldPureTest.php`: `canViewField` over the matrix 4 visibilities × {manager, same park, same kingdom, principality child viewing parent, parent viewing principality child, other kingdom, signed out, officer of scope, admin} × {slug match, no slug} × {active, deleted}; `scopeFor` for the three owner types; `normalizeMeta` bounds; `normalizeRules` (unknown key, 21 rules, `max_players` needs an int 1..2000, `quiet_hours` text ≤ 120, note ≤ 200).
- [ ] **Step 2: Write the failing integration tests** `tests/Integration/BattleGameFieldTest.php` (each test builds its own kingdom, park, players and officers with the fixture trait):
  - personal create → `field_get` by owner works, by another player is "Field not found." (same body as a missing id);
  - park officer creates a park field; an officer of **another** park is refused (`Status 3` on create for that park); a kingdom officer of the park's kingdom may edit it; removing the officer's authorization row makes `canManage` false;
  - `saveDoc` with no pins overwrites (version stays 1, one version row); override `pinnedVersions()` in an anonymous subclass returning `[1]` and save → version 2, two rows, `current_version = 2`; stale `loadedVersion` refused with `Stale`;
  - `updateMeta` never changes `current_version`;
  - visibility: park field at `park` visible to a player of that park, not to a player of another park; snapshot of a player field survives the owner moving park (update `ork_mundane.park_id` after sharing);
  - `listFor` for six fixture viewers returns exactly the rows `canViewField` allows, with the matching `Total` (**the SQL and PHP rules agree**);
  - share link on / off / regenerate: the old slug stops resolving; a private field resolves by its slug for a signed-out viewer;
  - clone copies only the current version as version 1 and the rules, `parent_id` set, private; clone of a hidden field refused as not found;
  - transfer to an org the player officers works; to one they do not is refused;
  - suspended player cannot create; limit of 50 (insert 50 rows by SQL, the 51st create fails);
  - profanity in a nogo name blocks raising visibility;
  - delete keeps version rows.
- [ ] **Step 3: Run** both test files. Expected: fail (class missing). Integration skips if the sandbox is down: start docker or report it.
- [ ] **Step 4: Implement `BattleGameField`.**
- [ ] **Step 5: Run the tests.** Expected: pass.
- [ ] **Step 6: Commit** `system/lib/ork3/class.BattleGameField.php tests/Support/BattleGameFieldFixture.php tests/Unit/BattleGameFieldPureTest.php tests/Integration/BattleGameFieldTest.php`: `… field bases: storage, versions, sharing, clone, transfer`.

---

### Task 5: Model delegates, JSON actions, page routes, navigation

**Files:**
- Modify: `orkui/model/model.BattleGame.php` (field delegates)
- Modify: `orkui/controller/controller.BattleGameAjax.php` (actions; `CSRF_EXEMPT` gains `field_list`, `field_get`, `field_owners`)
- Modify: `orkui/controller/controller.BattleGame.php` (routes `fields`, `field`, `f`, `fieldedit`)
- Modify: the README-designated pure test that pins `CSRF_EXEMPT` (spec §15 `BattleGamePureTest`)
- Modify: `orkui/template/revised-frontend/Parknew_index.tpl`, `Kingdomnew_index.tpl` ("Fields" link beside the phase 3 "Battle games" link)
- Create: `tests/Integration/BattleGameFieldAjaxTest.php` (controller-level, pattern of `tests/Integration/EventRsvpAjaxTest.php`)

**Interfaces (produces).** Model methods, one line each: `field_get_row`, `field_get_by_slug`, `field_can_manage`, `field_owners`, `field_get`, `field_list`, `field_create`, `field_save`, `field_meta`, `field_rules`, `field_visibility`, `field_share_link`, `field_clone`, `field_transfer`, `field_delete`.

Wire contract (lower snake_case; posted JSON documents arrive as one string field `doc`, size-checked with the controller's `jsonField`-style guard **before** decoding, then passed **raw** to the domain, which decodes it again under the same caps):

| Action | Login | CSRF | Request | Success |
|---|---|---|---|---|
| `field_list` | no | no | `q, scope, park_id, page` | `{status:0, total, page, rows[{id, name, owner_label, grid{w,h}, playable_sqft, visibility, version}]}` |
| `field_get` | no | no | `id` or `slug`, `version?` | `{status:0, field{id, meta{name, address, notes, surface, environment, park_id}, owner{type, id, label}, visibility, version, versions[{version, created_at, change_note}] (managers only), doc, rules[], can_manage, pinned_by, share_url?, parent?{id, name}|null}}` (`parent` only when the viewer can view it) |
| `field_owners` | yes | no | — | `{status:0, owners[{type, id, label}]}` |
| `field_create` | yes | yes | `owner_type, owner_id, meta (JSON), doc (JSON string)` | `{status:0, id}` |
| `field_save` | yes | yes | `id, version, doc, note` | `{status:0, version, created, warnings[]}`; `{status:1, stale:true, error}`; `{status:1, error, errors[]}` |
| `field_meta` | yes | yes | `id, meta (JSON)` | `{status:0}` |
| `field_rules` | yes | yes | `id, rules (JSON list of {rule, value_int?, value_text?, note?})` | `{status:0, rules[], layouts_affected, new_conflicts}` |
| `field_visibility` | yes | yes | `id, visibility` | `{status:0, visibility, scope_label}` |
| `field_share_link` | yes | yes | `id, mode` | `{status:0, share_url|null}` |
| `field_clone` | yes | yes | `id, slug?, owner_type, owner_id` | `{status:0, id}` |
| `field_transfer` | yes | yes | `id, owner_type, owner_id` | `{status:0}` |
| `field_delete` | yes | yes | `id` | `{status:0}` |

Unshare / release / remove / restore for fields go through the phase 4 actions with `subject: 'field'`; if phase 4 only implemented games, extend those actions here (officer of scope = `HasAuthority` on `scope_park_id` / `scope_kingdom_id` with `AUTH_CREATE`; admin remove sets `status='removed'`).

Pages (`Controller_BattleGame`; GET only; titles through the existing escaping `setPageTitle`; a hidden or missing field renders the standard not-found page):

| Route | Who | Template |
|---|---|---|
| `BattleGame/fields` | signed in (signed out: redirect to login) | `BattleGame_fields.tpl`: tabs Mine, My park's, My kingdom's, Public; search box; "New field" |
| `BattleGame/field/{id}` | per `canViewField` | `BattleGame_field.tpl` |
| `BattleGame/f/{slug}` | link holders | `BattleGame_field.tpl` with `noindex` |
| `BattleGame/fieldedit/{id}` and `BattleGame/fieldedit/new` | `canManage` (new: signed in, not suspended) | `BattleGame_map.tpl` (`$this->template = 'BattleGame_map.tpl'`), mode `base` |

Every non-public field page and every slug page sets `noindex` the way phase 2 does for games.

- [ ] **Step 1: Write the failing controller tests** in `tests/Integration/BattleGameFieldAjaxTest.php`: `field_create` without `X-CSRF-Token` → `{status:3, csrf:true}`; signed out → `status:5`; `field_get` for a hidden id and a missing id give byte-identical bodies; `field_save` with a `doc` over 262,144 bytes → `status:1` before any decode (assert the domain was not reached by checking `updated_at` is unchanged); `field_owners` for a park officer lists that park.
- [ ] **Step 2: Extend the CSRF pin test** with the three new exempt actions. Run; expected failures.
- [ ] **Step 3: Implement** the model delegates, the actions (one method each, `requireLogin()` first where marked, row resolved by id, `envelopeFail` mapping), the four routes and stub templates (`BattleGame_fields.tpl`, `BattleGame_field.tpl`, `BattleGame_map.tpl` render the page chrome and a `window.BglConfig` with `csrf`, `uir`, `catalog` (from `forClient()`), `field` (the `field_get` payload or `null`), `mode: 'base'`; JSON embedded with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`).
- [ ] **Step 4: Add the "Fields" links** in the park and kingdom link lists, visible to everyone signed in, pointing at `BattleGame/fields&scope=park&park_id=<id>` / `scope=kingdom`.
- [ ] **Step 5: Run** the controller tests and the unit suite. Expected: pass.
- [ ] **Step 6: Commit**: `… field JSON actions and pages`.

---

### Task 6: `bgm-render.js` (the only renderer)

**Files:**
- Create: `orkui/template/default/script/battlegame-map/bgm-render.js`
- Create: `orkui/template/default/style/battlegame-map.css`
- Create: `tests/js/bgm-render.test.js`

**Design.** The renderer is pure: `render(input, opts)` returns a vnode tree `{tag, attrs, children, text}` (no DOM), and `mount(vnode, doc)` turns it into real nodes with `doc.createElementNS('http://www.w3.org/2000/svg', tag)`, `setAttribute` for whitelisted attribute names, and `textContent` for `text`. Node tests check the tree; the browser calls `mount`. This is how the "no document value becomes markup" rule is tested without a DOM library.

**Interfaces (produces):**

- `render({field, layout?, base?, game?}, opts) -> vnode` where `opts = {mode: 'view'|'edit'|'export', layersHidden: Set, selection: Set, showGrid: bool, showLabels: bool, showRings: bool, palette: 'screen'|'print', dimBase: bool, ui: {hover?, ghost?}}`. Phase 5 uses `field` only; phases 6 and 7 pass `layout` / `base` / `game`.
- `mount(vnode, document) -> SVGSVGElement`; `patch(svgEl, vnode)` (replace children; simple, no diff).
- `legend(input) -> [{key, label, swatch, note?}]` built only from what is on the map: cell roles present, element types present, each no-go zone by name with its note.
- `outlinePath(set, w, h) -> string` (merged outline of a cell set: unit edges where the neighbour is outside, chained into closed loops, emitted as `M x y H x V y … Z` in cell units).
- `ATTRS` whitelist: `x y width height d points cx cy r x1 y1 x2 y2 transform class id viewBox preserveAspectRatio fill stroke stroke-width stroke-dasharray opacity patternUnits text-anchor dominant-baseline font-size marker-end vector-effect role aria-label tabindex data-id data-kind href` (`href` only for `<use>` pointing at `#bgm-…` ids the renderer itself defines).

Drawing (one SVG, `viewBox` in cell units: `-margin -margin (w + 2·margin) (h + 2·margin)` with `margin = label_margin`; strokes use `vector-effect="non-scaling-stroke"`):

1. `<defs>`: patterns `bgm-pat-<terrain type>`, `bgm-pat-nogo` (red diagonal hatch), `bgm-pat-oob` (grey cross-hatch, phase 6), marker `bgm-arrow`. Ids are constants.
2. Context background (whole canvas), playable fill + outline, grid lines every cell and a heavier line every 4 cells (20 ft), hidden when `showGrid` is false.
3. Terrain layer, then features layer, in document order. Area shapes: `outlinePath(rasterized cells)` filled with the type's pattern; rect and polygon kept as drawn when `mode === 'edit'` (so handles line up), rasterized for view and export. Lines as `<path>`; points as a `<use>` of the type's glyph (`bgm-g-tree`, …) centred on the cell.
4. No-go zones on top of terrain and features, hatched, heavy red border, with the zone's name as a `<text>` at the zone's bounding-box centre.
5. Labels: `<text>` with `font-size` from `s|m|l` (0.8 / 1.2 / 1.8 cells), `transform="rotate(r x y)"`, optional leader `<path>` with `marker-end`.
6. Scale bar (bottom-left, 20 ft and 50 ft ticks, text "20 ft" / "50 ft"), north arrow when `north` is non-zero or set, both inside the margin.
7. Every element node carries `class="bgm-el bgm-t-<type>"`, `data-id="<id>"` (ids are validated `^[a-z][0-9]{1,5}$`, so they are safe as attribute values), `role="img"`, and `aria-label` set to the element's name or type label (an attribute *value*, set with `setAttribute`, never parsed).
8. `palette: 'print'` writes explicit `fill` / `stroke` colours from a constant table (light theme) so exported SVG needs no stylesheet; `'screen'` uses CSS classes from `battlegame-map.css` with `--ork-*` variables and dark counterparts under `html[data-theme="dark"]`.

- [ ] **Step 1: Write the failing tests** `tests/js/bgm-render.test.js`:
  - rendering `field-valid-l-shape` yields exactly one `<path class="… bgm-playable">` whose `d` outline has 6 corners (an L);
  - `legend()` of the same fixture lists Playable, No-go "Parking lot" with its note, Tree, Fence, and nothing else;
  - rendering `field-label-script-text`: walk the tree, assert no node `tag` other than the whitelist (`svg g defs pattern path rect line circle polygon polyline text tspan use marker title desc`), no attribute name outside `ATTRS`, and that the string `<script>` occurs only in a `text` property;
  - a no-go name `"><svg onload=alert(1)>` appears only as `text`;
  - `outlinePath` of a 2×2 block is `M0 0H2V2H0Z` (or the documented equivalent; pin whichever canonical form is implemented);
  - grid off removes the grid group; `layersHidden` with `terrain` removes terrain nodes.
- [ ] **Step 2: Run `npm run test:js`.** Expected: fail.
- [ ] **Step 3: Implement** `bgm-render.js` and the stylesheet (both themes; colour is never the only signal: every terrain type has its own pattern).
- [ ] **Step 4: Run `npm run test:js`.** Expected: pass.
- [ ] **Step 5: Commit**: `… map renderer`.

---

### Task 7: `bgm-store.js` (document, undo, save queue)

**Files:**
- Create: `orkui/template/default/script/battlegame-map/bgm-store.js`
- Create: `tests/js/bgm-store.test.js`

**Interfaces (produces):** `BgmStore.create({doc, version, send, debounceMs = 800, core})` where `send(docJson, version) -> Promise<{status, version?, stale?, error?, errors?, warnings?}>`. Methods: `doc()`, `apply(nextDoc, label)` (pushes history, marks dirty, schedules a save), `undo()`, `redo()`, `status() -> {state: 'saved'|'dirty'|'saving'|'error'|'stale', message?, warnings[]}`, `flush() -> Promise`, `retry()`, `on(event, fn)` for `change` and `status`. Rules: only one request in flight; edits during a save are sent after it with the version that save returned; a refused save (`status:1` with `errors`) sets `error` with the server's first message, keeps the local document and does not retry by itself; `stale:true` sets `stale` and stops all saving until the page reloads; a network failure sets `error` with "Could not save. Retry?" and `retry()` resends the latest document. `hasUnsaved()` drives the `beforeunload` prompt.

- [ ] **Step 1: Write the failing tests** with a fake `send` and fake timers (`node:test` `mock.timers`): debounce coalesces three applies into one send; an apply during an in-flight save is sent next with the new version; refusal keeps the doc and reports the message; stale stops further sends; network error then `retry()` sends once; undo after save schedules a save of the undone doc.
- [ ] **Step 2: Run `npm run test:js`.** Expected: fail.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run `npm run test:js`.** Expected: pass.
- [ ] **Step 5: Commit**: `… map editor store and save queue`.

---

### Task 8: The editor in base mode (`bgm-editor.js`, `bgm-tools.js`)

**Files:**
- Create: `orkui/template/default/script/battlegame-map/bgm-editor.js`, `bgm-tools.js`
- Modify: `orkui/template/default/BattleGame_map.tpl`, `orkui/template/default/style/battlegame-map.css`

**Module structure.**

- `bgm-tools.js` (browser; no server calls): `BgmTools.create(ctx)` with `ctx = {svg, core, store, getMode, getArmed, setStatus, select, selection}`. Owns pointer handling with Pointer Events and `setPointerCapture` (mouse, pen **and** touch; a two-finger gesture pans and pinches instead of drawing). Exposes `cellAt(clientX, clientY) -> {x, y, cx, cy}` (cell and corner under the pointer from `svg.getScreenCTM().inverse()`), and one handler object per tool: `select`, `paint`, `erase`, `rect`, `line`, `polygon`, `label`, `measure`, each `{down(p), move(p), up(p), key(e), cancel()}`. A gesture builds a preview (`ui.ghost`) and commits exactly one `store.apply(next, label)` on release; Esc cancels; a gesture that changes nothing commits nothing. Paint brush 1, 2 or 4 cells. Polygon closes on the first point or Enter. For area types, rect and polygon commit as a `cells` shape when the armed type's catalogue shapes do not include them, else as drawn.
- `bgm-editor.js` (browser): `BgmEditor.mount(rootEl, BglConfig)`. Builds the screen of spec §10.3: toolbar (`Select Paint Erase Rect Line Polygon Label Measure | Undo Redo | Zoom − % + Fit | save state | Done`), palette (Areas: Playable, No-go; Terrain types; Features from `catalog.map.field_types`), canvas, side panel (Layers with show / hide / lock for Labels, Features, Terrain, No-go, Playable; Selection with name, note, and for a no-go zone its safety note; Checks listing `validateField` errors and warnings live; Site rules editor; Canvas size: add / trim rows and columns on each side via `resizeCanvas`, listing anything that would be dropped and asking through a themed dialog), and a status bar (playable square feet, cursor position in feet).
  - New field (`BglConfig.field === null`): a themed dialog asks name, owner (from `field_owners`), width and height in feet (default 200 × 150) and start shape (rectangle, L-shape, blank); calls `core.newField`, then `field_create` with the doc, then replaces the URL with `fieldedit/{id}`.
  - Keys (only when no text field has focus): `V B E R L P T M`, `Ctrl+Z`, `Ctrl+Shift+Z`, `Ctrl+C/V/D`, `Delete`, arrows (nudge 1 cell), `+` / `−`, `0` (fit), `?` (shortcut sheet). Every tool button is reachable by Tab with visible focus.
  - Zoom and pan: wheel and pinch zoom about the pointer; space-drag or two-finger drag pans; Fit frames the canvas. Zoom changes the `viewBox`, not the document.
  - Narrow screens (< 768 px): palette and side panel become bottom sheets; toolbar scrolls horizontally.
  - Leaving with `store.hasUnsaved()` shows the browser's `beforeunload` prompt; "Done" flushes then navigates to `BattleGame/field/{id}`.
  - Refusals: the server's error message shows in the save state with Retry; local state is kept.
  - Selection: click, shift-click, marquee; group move with snap; handles move rect corners and line / polygon vertices; the Selection panel edits name and note through `core.updateElement`.
  - Measure: click two cells → distance in feet; shift-click a feature → 20 ft or 50 ft ring (temporary in base mode; pinned rings are layout annotations, phase 6).
- `BattleGame_map.tpl`: page shell, `<div id="bgm-root">`, `<link>` to `battlegame-map.css`, scripts in order `bgm-core.js`, `bgm-render.js`, `bgm-store.js`, `bgm-tools.js`, `bgm-editor.js` (cache-busted with `filemtime` like `Survey_build.tpl`), then `BgmCore.configure(BglConfig.catalog.map); BgmEditor.mount(document.getElementById('bgm-root'), BglConfig);`.

- [ ] **Step 1: Write the failing browser tests** in `tests/e2e/battle-game-map.spec.ts` (serial; signed in as `Emily_BH`; helper `newField(page, name)` that walks the new-field dialog): draw an L-shaped field with the L start, paint a no-go zone named "Parking lot" with note "Cars", place a tree, wait for "Saved", reload, and assert the three are back (read `window.BgmEditor.store.doc()`); undo and redo of the tree; a 390 × 844 viewport with touch emulation can place a tree and drag it one cell.
- [ ] **Step 2: Run** the spec. Expected: fail.
- [ ] **Step 3: Implement** the tools, the editor and the shell.
- [ ] **Step 4: Run** the spec and `npm run test:js`. Expected: pass.
- [ ] **Step 5: Commit**: `… map editor, base mode`.

---

### Task 9: Field list and field view pages

**Files:**
- Modify: `orkui/template/default/BattleGame_fields.tpl`, `BattleGame_field.tpl`
- Create: `orkui/template/default/script/battlegame-fields.js`, `battlegame-field-view.js`
- Modify: `orkui/template/default/style/battlegame.css`

- **List**: tabs Mine (fields I manage, including my orgs'), My park's, My kingdom's, Public; search; server paging via `field_list`; each card shows name, owner label, size ("240 × 160 ft"), playable square feet, visibility, version; "New field".
- **View**: the read-only map (`bgm-render` in `view` mode, pan, zoom, Fit, tap an element for name and note, layer toggles), legend with no-go safety notes, details (address, notes, surface, environment, linked park), site rules as badges ("No projectiles · city ordinance"), versions list (managers), "Used by N layouts" (number only; 0 until phase 6), "Copied from" when `parent` is present; actions: Edit (managers), Clone (signed in, can view: owner picker from `field_owners`), Share panel (managers: visibility select, link on / off / regenerate with copy button), Transfer (player-owned, owner who officers an org), Delete (themed confirm), Export (Task 10), officer and admin moderation buttons from phase 4 with `subject: 'field'`.
- **Site rules editor** (managers, also reachable from the editor side panel): one row per catalogue rule with a tick, its value box when the rule has one (`max_players` number, `quiet_hours` / `time_window` / `other` text), and a note; saves through `field_rules` and shows "This rule affects N layouts" from the response (always 0 in phase 5).

- [ ] **Step 1: Extend the e2e spec**: a park officer (`loulee`) creates a park-owned field and shares it at park level; a player of that park sees it under "My park's"; `Carter_EtH` gets the not-found page for its id; the share link opens signed out; clone lands under Mine as a private copy with "Copied from".
- [ ] **Step 2: Run**; expected failures.
- [ ] **Step 3: Implement** the pages.
- [ ] **Step 4: Run** the spec. Expected: pass.
- [ ] **Step 5: Commit**: `… field list and field pages`.

---

### Task 10: Export (`bgm-export.js`)

**Files:**
- Create: `orkui/template/default/script/battlegame-map/bgm-export.js`
- Create: `tests/js/bgm-export.test.js`
- Modify: `orkui/template/default/style/battlegame-map.css` (print rules)

**Interfaces (produces):** `BgmExport.toSvgString(vnode) -> string` (pure: serializes a vnode tree, escaping `& < > " '` in text and attribute values, emitting only whitelisted tags and attributes, with the XML declaration and `xmlns`), `BgmExport.svgBlob(input)`, `BgmExport.pngBlob(input, scale = 2) -> Promise<Blob>` (draw the SVG string into an `Image` from a blob URL, then a canvas clamped with the `evb-image.js` limits `MAX_SIDE = 16384`, `MAX_AREA = 100000000`; `toBlob('image/png')`), `BgmExport.print(input)` (renders the map with legend and scale bar into a print-only container and calls `window.print()`; print CSS hides the page chrome and fits the map to one page; true-scale tiling is phase 6). Exports always render with `palette: 'print'`, legend and scale bar on, and the file name `field-<id>-v<version>.svg|png`.

- [ ] **Step 1: Write the failing tests**: `toSvgString` of the `field-label-script-text` render contains `&lt;script&gt;` and no `<script`, no `<foreignObject`, no ` on` attribute, no `href` outside `#bgm-`; the output parses with a tiny regex-free check (balanced tags counted by a stack walk) and starts with `<?xml`.
- [ ] **Step 2: Run `npm run test:js`.** Expected: fail.
- [ ] **Step 3: Implement** and wire Export buttons (SVG, PNG, Print) on the field view and in the editor's toolbar overflow menu.
- [ ] **Step 4: Extend the e2e spec**: SVG and PNG downloads happen (`page.waitForEvent('download')`), the SVG file contains the no-go zone's name.
- [ ] **Step 5: Run** both suites. Expected: pass.
- [ ] **Step 6: Commit**: `… map export (SVG, PNG, print)`.

---

### Task 11: Guide and package script

**Files:**
- Modify: `docs/battle-game-library-guide.md` (section "Fields": drawing a field, no-go zones, site rules, versions, sharing, export)
- Modify: `package.json` (add `"test:e2e:battlemap": "playwright test tests/e2e/battle-game-map.spec.ts"`)

- [ ] **Step 1: Write the section and add the script.**
- [ ] **Step 2: Run** `npm run test:js` and the PHP unit suite for `BattleGame*` (`ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --filter BattleGame`). Expected: pass.
- [ ] **Step 3: Commit**: `… field guide and e2e script`.

---

## Acceptance criteria

- A park officer can draw "City Park, Field 3" (L-shaped playable area, tree line, creek, parking lot no-go zone with a safety note), save it as a park-owned field, mark "No projectiles (city ordinance)" and "Capacity 40", share it with the park, and another officer of the same park can edit it.
- The field view shows the map with legend, scale bar and north arrow, its rules, and exports to SVG, PNG and print.
- PHP and JS validators agree on every fixture; `npm run test:js` and the `BattleGame*` PHP suites pass; integration tests ran against the sandbox (not skipped).
- No private field is visible to anyone but its managers through any page or action; hidden and missing ids answer identically.
- No new front-end dependency; no change to any core table from phases 1 to 4.

## Risks

- **Validator drift.** Two implementations of one rule set. Mitigation: one fixture directory, run by both suites; add a fixture for every bug found.
- **Line containment rules are new and subtle** (edge samples). They matter more in phase 6; phase 5 only checks lines stay in the grid. Pin them now with fixtures so phase 6 inherits them unchanged.
- **Large canvases on phones.** 120 × 120 cells with grid lines is 240 SVG lines plus merged outlines; keep the grid as two `<path>` elements (minor and major), not one line per cell.
- **Touch gestures** conflict with page scroll. Set `touch-action: none` on the canvas only, never on the page.
- **`FOR UPDATE`** needs InnoDB, which the new tables are; `ork_mundane` and `ork_authorization` are MyISAM and are only read.

## Spec deviations (decided in this plan; the builder follows the plan)

1. **Startup instantiates every `class.*.php`** with no arguments (`startup.php` 84-104). The spec does not say so; every new class here obeys it (one class per file, no-arg constructor, no I/O).
2. **ORK admins do not read private fields.** The §11.1 field table says "ORK admin: View yes", which contradicts §4 call/Q23 ("admins do not read private games and fields through the UI"). Q23 wins: admins see deleted / removed fields (moderation) and whatever any player could see.
3. **The renderer returns a vnode tree** (`render()`) that `mount()` turns into SVG nodes. Still one renderer for view, editor and export; it lets `node --test` check "no document value becomes markup" without adding a DOM library (no new dependency).
4. **Validator errors are `{code, path}`** with a fixed code list, so PHP and JS can be compared exactly by the shared fixtures. The spec names the rules but not the shape.
5. **Line and polygon-outline containment** is defined by edge samples (a sample on a grid line counts as inside when either neighbouring cell is playable, and hits no-go only when both are). The spec leaves this open; it lets a fence sit on a field edge or along a no-go border.
6. **Element type → allowed shapes** is fixed in `FIELD_ELEMENT_TYPES` here; the spec gives two examples only. `polygon.fill` defaults to `true` for area types.
7. **`pinnedVersions()` and `onRulesChanged()` are phase 5 stubs** (the layout table arrives in phase 6). `field_rules` answers `layouts_affected: 0, new_conflicts: 0` until then; `pinned_by` is 0.
8. **Older versions** of a field are readable only by its managers in phase 5; phase 6 reads pinned versions through its own path for layouts.
9. **Kingdom officers manage park-owned fields in their kingdom** (HasAuthority already walks park → kingdom); `ownersFor()` lists those parks so `visibleWhere` agrees with `canManage`.
10. **The map catalogue is duplicated into `tests/fixtures/battlegame-maps/catalog-map.json`**, pinned by a unit test, so JS tests read the same limits and types as PHP (spec: "the same in PHP and JS").
11. **True-scale tiled print is phase 6** (as in §10.6); phase 5 prints fit-to-page only.
12. **Clone copies the rules** as well as the current version (spec mentions only the version).
13. **The editor files live in `orkui/template/default/script/battlegame-map/`** as the spec says (the event board lives under `revised-frontend`; battle-game pages are in the default template set like the survey module).
