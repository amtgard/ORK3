# Battle Game Library, Phase 1: Write and keep — Implementation Plan

> **For agentic workers:** read `docs/superpowers/plans/2026-12-14-battle-game-library-README.md`
> in full first (it is binding and wins over this plan), then this plan, then the spec sections
> named in each task. Steps use checkbox (`- [ ]`) syntax. One commit per task.

**Goal:** An ORK player can write a battle game with the full structured form, save it as a
private draft, edit it with a stale check, read it on its own page with a summary line, list
their own games, and delete one. No sharing yet (phase 2).

**Architecture:** One migration creates every table phases 1 to 4 use. A pure catalogue class
(`BattleGameCatalog`) owns the vocabulary, validation of the game document, derived totals,
mode defaults and the summary line. `BattleGame` owns all SQL and authorization. `Model_BattleGame`
delegates; `Controller_BattleGame` renders three pages; `Controller_BattleGameAjax` answers JSON.
The form is drawn by `battlegame-edit.js` from the catalogue emitted into `window.BglConfig`; the
pure parts (field visibility, mode defaults, totals, summary line) live in a UMD
`battlegame-core.js` that node tests load, and that agrees with PHP on shared JSON fixtures.

**Tech stack:** PHP 8.3, MariaDB 10.11 (InnoDB, utf8mb4_uca1400_ai_ci), Parsedown 1.8.0, vanilla JS
(ES2017, no build), DOMPurify 3.1.6 from cdnjs, PHPUnit 11, `node --test`, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-14-battle-game-library-design.md` §4 (calls), §6.1 to
§6.3, §8, §9.1 to §9.3, §11.1, §11.4, §12.1, §15, §16 item 1. Research §9 (taxonomy), §8 (games for
the fixture).

## Prerequisites

- Branch `feature/battle-game-library` checked out, clean (`git status`).
- README §2.1 setup done: `vendor/bin/phpunit` exists; MariaDB on 127.0.0.1:19307 answers;
  `ork_test` has the composed schema (check: `mariadb -uroot ork_test -e "SHOW TABLES LIKE 'ork_mundane'"` prints one row).
- `npm run test:js` passes before you start (record the count).

## Global constraints (in addition to README §3 to §6)

- Files this phase may create or modify are exactly those named in the tasks. Nothing under
  `orkservice/`, nothing in `class.Game.php`, `class.Authorization.php`, `whats_new_content.php`.
- Every new PHP file starts `<?php` with a docblock naming its spec sections; no closing `?>`
  in class files. PSR-12, 4-space indent.
- `declare(strict_types=1)` is **not** used in `system/lib/ork3/` (the rest of the library does not
  use it, and `startup.php` includes these files).
- All game visibility in phase 1 is `private`; `canView` is nonetheless implemented in full
  (README §5.7) because phase 2 depends on it and its test matrix belongs here.

## Review focus (for the reviewer of this phase)

1. `update()` replaces child rows in one transaction and never trusts an `id` from the posted
   document that is not a row of this game.
2. Stale check by `rev` under `SELECT … FOR UPDATE`.
3. Every template echo escaped; Markdown only through `renderMarkdown()` then DOMPurify.
4. Hidden and missing ids answer identically (page and JSON).
5. PHP `deriveTotals` / `summaryLine` / `applyModeDefaults` and their JS mirrors agree on the
   shared fixtures.

---

## Task 1: Migration and its classification

**Files:**
- Create: `db-migrations/2026-12-14-battle-game-library.sql`
- Modify: `tools/ork-db/manifests/migration-classification.json5` (append one entry)

- [ ] **Step 1: Write the migration** exactly as below (it was applied twice to a MariaDB 10.11
  `ork_test` by the planner without error).

```sql
-- Battle Game Library schema, phases 1 to 4 (games, child rows, saves, activity).
-- Purpose: the tables behind BattleGame / BattleGameCatalog. See
-- docs/superpowers/specs/2026-12-14-battle-game-library-design.md §6 and
-- docs/superpowers/plans/2026-12-14-battle-game-library-README.md.
-- New tables only. Idempotent: every statement is CREATE TABLE IF NOT EXISTS.
-- Not the legacy live-scoring tables ork_game / ork_game_team / ork_game_objective.
-- Apply to `ork` and `ork_test`, then `docker restart ork3-php8-app` (APCu schema cache).

CREATE TABLE IF NOT EXISTS ork_battlegame (
  battlegame_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_mundane_id    INT NOT NULL,
  -- Identity.
  title               VARCHAR(120) NOT NULL,
  aliases             VARCHAR(200) NOT NULL DEFAULT '',
  summary             VARCHAR(300) NOT NULL DEFAULT '',
  origin_kind         VARCHAR(20) NOT NULL DEFAULT 'unset',
  origin_text         VARCHAR(120) NOT NULL DEFAULT '',
  rules_url           VARCHAR(300) NOT NULL DEFAULT '',
  rules_maintainer    VARCHAR(80) NOT NULL DEFAULT '',
  rules_version       VARCHAR(16) NOT NULL DEFAULT 'unset',
  is_modifier         TINYINT(1) NOT NULL DEFAULT 0,
  -- Players and staffing.
  players_min         SMALLINT UNSIGNED NULL,
  players_max         SMALLINT UNSIGNED NULL,
  players_ideal_min   SMALLINT UNSIGNED NULL,
  players_ideal_max   SMALLINT UNSIGNED NULL,
  count_basis         VARCHAR(10) NOT NULL DEFAULT 'total',
  alternates          TINYINT UNSIGNED NULL,
  players_note        VARCHAR(120) NOT NULL DEFAULT '',
  total_min           SMALLINT UNSIGNED NULL,
  total_max           SMALLINT UNSIGNED NULL,
  reeves_min          TINYINT UNSIGNED NULL,
  reeves_ideal        TINYINT UNSIGNED NULL,
  -- Teams.
  team_structure      VARCHAR(28) NOT NULL DEFAULT 'unset',
  team_count_min      TINYINT UNSIGNED NULL,
  team_count_max      TINYINT UNSIGNED NULL,
  team_size_fixed     TINYINT UNSIGNED NULL,
  team_formation      VARCHAR(24) NOT NULL DEFAULT 'unset',
  team_switching      VARCHAR(20) NOT NULL DEFAULT 'none',
  role_rotation       VARCHAR(18) NOT NULL DEFAULT 'none',
  teams_note          VARCHAR(120) NOT NULL DEFAULT '',
  uneven_ok           TINYINT(1) NULL,
  -- Winning and time.
  win_metric          VARCHAR(20) NOT NULL DEFAULT 'unset',
  win_score_target    SMALLINT UNSIGNED NULL,
  win_margin          TINYINT UNSIGNED NULL,
  round_structure     VARCHAR(24) NOT NULL DEFAULT 'unset',
  rounds_count        TINYINT UNSIGNED NULL,
  round_minutes_min   SMALLINT UNSIGNED NULL,
  round_minutes_max   SMALLINT UNSIGNED NULL,
  round_reset         VARCHAR(24) NOT NULL DEFAULT 'unset',
  time_limit          SMALLINT UNSIGNED NULL,
  time_limit_max      SMALLINT UNSIGNED NULL,
  secret_timing       VARCHAR(120) NOT NULL DEFAULT '',
  briefing_minutes    TINYINT UNSIGNED NULL,
  timing_note         VARCHAR(120) NOT NULL DEFAULT '',
  duration_min        SMALLINT UNSIGNED NULL,
  duration_max        SMALLINT UNSIGNED NULL,
  setup_minutes       SMALLINT UNSIGNED NULL,
  setup_effort        VARCHAR(10) NOT NULL DEFAULT 'unset',
  tie_breaker         VARCHAR(200) NOT NULL DEFAULT '',
  -- Lives, death, respawn, refresh.
  lives_mode          VARCHAR(20) NOT NULL DEFAULT 'unset',
  lives_count         SMALLINT UNSIGNED NULL,
  lives_formula       VARCHAR(60) NOT NULL DEFAULT '',
  out_term            VARCHAR(30) NOT NULL DEFAULT '',
  out_fallback        VARCHAR(120) NOT NULL DEFAULT '',
  lives_note          VARCHAR(120) NOT NULL DEFAULT '',
  respawn_trigger     VARCHAR(24) NOT NULL DEFAULT 'unset',
  respawn_location    VARCHAR(20) NOT NULL DEFAULT 'unset',
  respawn_seconds     SMALLINT UNSIGNED NULL,
  respawn_seconds_max SMALLINT UNSIGNED NULL,
  respawn_start       VARCHAR(24) NOT NULL DEFAULT 'unset',
  respawn_group       TINYINT UNSIGNED NULL,
  respawn_delay_ok    TINYINT(1) NULL,
  alive_call          VARCHAR(30) NOT NULL DEFAULT '',
  dead_zone           VARCHAR(24) NOT NULL DEFAULT 'unset',
  respawn_note        VARCHAR(120) NOT NULL DEFAULT '',
  refresh_trigger     VARCHAR(24) NOT NULL DEFAULT 'unset',
  refresh_value       SMALLINT UNSIGNED NULL,
  refresh_scope       VARCHAR(20) NOT NULL DEFAULT 'unset',
  refresh_note        VARCHAR(120) NOT NULL DEFAULT '',
  healing             VARCHAR(20) NOT NULL DEFAULT 'unset',
  -- Suitability (source of truth for compatibility).
  classes_mode        VARCHAR(16) NOT NULL DEFAULT 'unset',
  magic               VARCHAR(10) NOT NULL DEFAULT 'unset',
  projectiles         VARCHAR(10) NOT NULL DEFAULT 'unset',
  spell_balls         VARCHAR(10) NOT NULL DEFAULT 'unset',
  siege               VARCHAR(10) NOT NULL DEFAULT 'unset',
  monsters            VARCHAR(10) NOT NULL DEFAULT 'unset',
  magic_items         VARCHAR(10) NOT NULL DEFAULT 'unset',
  armor               VARCHAR(14) NOT NULL DEFAULT 'unset',
  armor_cap           TINYINT UNSIGNED NULL,
  shields             VARCHAR(14) NOT NULL DEFAULT 'unset',
  weapon_rule         VARCHAR(20) NOT NULL DEFAULT 'unset',
  weapon_note         VARCHAR(200) NOT NULL DEFAULT '',
  anchored_props      TINYINT(1) NULL,
  -- Feel and audience.
  battle_category     VARCHAR(18) NOT NULL DEFAULT 'unset',
  field_w_ft          SMALLINT UNSIGNED NULL,
  field_h_ft          SMALLINT UNSIGNED NULL,
  field_needs         VARCHAR(200) NOT NULL DEFAULT '',
  complexity          TINYINT UNSIGNED NULL,
  intensity           TINYINT UNSIGNED NULL,
  running_heavy       TINYINT(1) NULL,
  roleplay            VARCHAR(10) NOT NULL DEFAULT 'unset',
  audience            VARCHAR(12) NOT NULL DEFAULT 'unset',
  -- Narrative, Markdown source (never stored as HTML).
  flavor_md           TEXT NULL,
  description_md      TEXT NULL,
  setup_md            TEXT NULL,
  rules_md            TEXT NULL,
  win_md              TEXT NULL,
  reeve_md            TEXT NULL,
  safety_md           TEXT NULL,
  balance_md          TEXT NULL,
  -- Sharing.
  visibility          ENUM('private','park','kingdom','public') NOT NULL DEFAULT 'private',
  scope_park_id       INT NOT NULL DEFAULT 0,
  scope_kingdom_id    INT NOT NULL DEFAULT 0,
  share_slug          CHAR(16) NULL,
  -- Lineage and counts.
  parent_id           INT UNSIGNED NULL,
  root_id             INT UNSIGNED NULL,
  copy_count          INT UNSIGNED NOT NULL DEFAULT 0,
  save_count          INT UNSIGNED NOT NULL DEFAULT 0,
  layout_count        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  -- Lifecycle and moderation.
  status              ENUM('active','deleted','removed') NOT NULL DEFAULT 'active',
  hold_by             INT NULL,
  hold_at             DATETIME NULL,
  hold_reason         VARCHAR(300) NULL,
  hold_level          VARCHAR(8) NULL,
  rev                 INT UNSIGNED NOT NULL DEFAULT 1,
  created_at          DATETIME NOT NULL,
  updated_at          DATETIME NOT NULL,
  published_at        DATETIME NULL,
  PRIMARY KEY (battlegame_id),
  UNIQUE KEY uq_share_slug (share_slug),
  KEY idx_owner (owner_mundane_id, status, updated_at),
  KEY idx_owner_created (owner_mundane_id, created_at),
  KEY idx_public (status, visibility, updated_at),
  KEY idx_park (scope_park_id, status, visibility),
  KEY idx_kingdom (scope_kingdom_id, status, visibility),
  KEY idx_headcount (status, total_min, total_max),
  KEY idx_parent (parent_id),
  KEY idx_root (root_id),
  FULLTEXT KEY ft_text (title, aliases, summary)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_team (
  team_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  name            VARCHAR(40) NOT NULL,
  color           VARCHAR(12) NOT NULL DEFAULT '',
  side            VARCHAR(12) NOT NULL DEFAULT 'team',
  size_mode       VARCHAR(12) NOT NULL DEFAULT 'even',
  size_min        SMALLINT UNSIGNED NULL,
  size_max        SMALLINT UNSIGNED NULL,
  size_ratio      TINYINT UNSIGNED NULL,
  lives_mode      VARCHAR(20) NULL,
  lives_count     SMALLINT UNSIGNED NULL,
  lives_formula   VARCHAR(60) NOT NULL DEFAULT '',
  respawn_trigger VARCHAR(24) NULL,
  respawn_seconds SMALLINT UNSIGNED NULL,
  respawn_group   TINYINT UNSIGNED NULL,
  note            VARCHAR(300) NOT NULL DEFAULT '',
  PRIMARY KEY (team_id),
  KEY idx_game (battlegame_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_role (
  role_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  team_id         INT UNSIGNED NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  name            VARCHAR(40) NOT NULL,
  filled_by       VARCHAR(16) NOT NULL DEFAULT 'player',
  count_mode      VARCHAR(16) NOT NULL DEFAULT 'per_team',
  count_value     SMALLINT UNSIGNED NULL,
  count_note      VARCHAR(80) NOT NULL DEFAULT '',
  point_value     SMALLINT NULL,
  class_rule      VARCHAR(80) NOT NULL DEFAULT '',
  weapon_rule     VARCHAR(80) NOT NULL DEFAULT '',
  lives_mode      VARCHAR(20) NULL,
  lives_count     SMALLINT UNSIGNED NULL,
  respawn_trigger VARCHAR(24) NULL,
  respawn_seconds SMALLINT UNSIGNED NULL,
  note            VARCHAR(300) NOT NULL DEFAULT '',
  PRIMARY KEY (role_id),
  KEY idx_game (battlegame_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_objective (
  objective_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  type            VARCHAR(24) NOT NULL,
  role            VARCHAR(12) NOT NULL DEFAULT 'win',
  team_id         INT UNSIGNED NULL,
  label           VARCHAR(80) NOT NULL DEFAULT '',
  points          SMALLINT UNSIGNED NULL,
  params          TEXT NOT NULL,
  note            VARCHAR(300) NOT NULL DEFAULT '',
  PRIMARY KEY (objective_id),
  KEY idx_game (battlegame_id, sort),
  KEY idx_type (type, battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_restriction (
  restriction_id  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  team_id         INT UNSIGNED NULL,
  kind            VARCHAR(16) NOT NULL,
  class_id        INT NULL,
  subject         VARCHAR(60) NOT NULL DEFAULT '',
  rule            VARCHAR(12) NOT NULL,
  limit_count     SMALLINT UNSIGNED NULL,
  limit_per       VARCHAR(8) NULL,
  max_level       TINYINT UNSIGNED NULL,
  holder          VARCHAR(60) NOT NULL DEFAULT '',
  uses            TINYINT UNSIGNED NULL,
  note            VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (restriction_id),
  KEY idx_game (battlegame_id, sort),
  KEY idx_class (class_id, rule)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_prop (
  prop_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  kind            VARCHAR(16) NOT NULL,
  anchored        TINYINT(1) NOT NULL DEFAULT 0,
  label           VARCHAR(60) NOT NULL,
  quantity        SMALLINT UNSIGNED NULL,
  quantity_per    VARCHAR(8) NOT NULL DEFAULT 'game',
  quantity_note   VARCHAR(60) NOT NULL DEFAULT '',
  substitute      VARCHAR(120) NOT NULL DEFAULT '',
  required        TINYINT(1) NOT NULL DEFAULT 1,
  note            VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (prop_id),
  KEY idx_game (battlegame_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_variant (
  variant_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  title           VARCHAR(80) NOT NULL,
  credit          VARCHAR(120) NOT NULL DEFAULT '',
  players_min     SMALLINT UNSIGNED NULL,
  players_max     SMALLINT UNSIGNED NULL,
  description_md  TEXT NOT NULL,
  PRIMARY KEY (variant_id),
  KEY idx_game (battlegame_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_credit (
  credit_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  role            VARCHAR(16) NOT NULL,
  person_name     VARCHAR(80) NOT NULL DEFAULT '',
  person_title    VARCHAR(80) NOT NULL DEFAULT '',
  mundane_id      INT NULL,
  kingdom_id      INT NULL,
  park_id         INT NULL,
  group_text      VARCHAR(80) NOT NULL DEFAULT '',
  PRIMARY KEY (credit_id),
  KEY idx_game (battlegame_id, sort),
  KEY idx_player (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_object (
  object_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  name            VARCHAR(60) NOT NULL,
  quantity        SMALLINT UNSIGNED NULL,
  indestructible  TINYINT(1) NULL,
  heavy           TINYINT(1) NULL,
  who_can_touch   VARCHAR(80) NOT NULL DEFAULT '',
  drop_rule       VARCHAR(120) NOT NULL DEFAULT '',
  note            VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (object_id),
  KEY idx_game (battlegame_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_zone (
  zone_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  kind            VARCHAR(16) NOT NULL,
  name            VARCHAR(60) NOT NULL,
  team_id         INT UNSIGNED NULL,
  effect          VARCHAR(200) NOT NULL DEFAULT '',
  size_note       VARCHAR(80) NOT NULL DEFAULT '',
  PRIMARY KEY (zone_id),
  KEY idx_game (battlegame_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_staff (
  staff_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id   INT UNSIGNED NOT NULL,
  sort            TINYINT UNSIGNED NOT NULL DEFAULT 0,
  role            VARCHAR(20) NOT NULL,
  quantity        TINYINT UNSIGNED NOT NULL DEFAULT 1,
  note            VARCHAR(120) NOT NULL DEFAULT '',
  PRIMARY KEY (staff_id),
  KEY idx_game (battlegame_id, sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_mode (
  battlegame_id   INT UNSIGNED NOT NULL,
  mode            VARCHAR(20) NOT NULL,
  fit             ENUM('designed','works') NOT NULL DEFAULT 'works',
  rule_note       VARCHAR(200) NOT NULL DEFAULT '',
  respawn_seconds SMALLINT UNSIGNED NULL,
  PRIMARY KEY (battlegame_id, mode),
  KEY idx_mode (mode, battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_purpose (
  battlegame_id   INT UNSIGNED NOT NULL,
  purpose         VARCHAR(24) NOT NULL,
  PRIMARY KEY (battlegame_id, purpose),
  KEY idx_purpose (purpose, battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_tag (
  battlegame_id   INT UNSIGNED NOT NULL,
  tag             VARCHAR(30) NOT NULL,
  PRIMARY KEY (battlegame_id, tag),
  KEY idx_tag (tag, battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- Phase 3: a player's bookmark of someone else's game.
CREATE TABLE IF NOT EXISTS ork_battlegame_save (
  mundane_id      INT NOT NULL,
  battlegame_id   INT UNSIGNED NOT NULL,
  saved_at        DATETIME NOT NULL,
  PRIMARY KEY (mundane_id, battlegame_id),
  KEY idx_game (battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- Sharing and moderation events for games (and, from phase 5, fields). Not a content history.
CREATE TABLE IF NOT EXISTS ork_battlegame_activity (
  activity_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  subject_type    ENUM('game','field') NOT NULL DEFAULT 'game',
  subject_id      INT UNSIGNED NOT NULL,
  mundane_id      INT NOT NULL,
  action          VARCHAR(16) NOT NULL,
  detail          VARCHAR(300) NULL,
  created_at      DATETIME NOT NULL,
  PRIMARY KEY (activity_id),
  KEY idx_subject (subject_type, subject_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- To remove the feature (never run as part of a deploy):
-- DROP TABLE IF EXISTS ork_battlegame_activity, ork_battlegame_save, ork_battlegame_tag,
--   ork_battlegame_purpose, ork_battlegame_mode, ork_battlegame_staff, ork_battlegame_zone,
--   ork_battlegame_object, ork_battlegame_credit, ork_battlegame_variant, ork_battlegame_prop,
--   ork_battlegame_restriction, ork_battlegame_objective, ork_battlegame_role,
--   ork_battlegame_team, ork_battlegame;
```

- [ ] **Step 2: Classify it.** In `migration-classification.json5`, the last entry currently has no
  trailing comma; add a comma after it and append:

```json5
  "2026-12-14-battle-game-library.sql": { "class": "S", "render": "full", "notes": "Battle game library: 16 new tables (games, child rows, saves, activity). CREATE TABLE IF NOT EXISTS; idempotent." }
```

  Check it parses: `php -r 'require "tools/ork-db/lib/ValidationException.php"; require "tools/ork-db/lib/Json5.php"; var_dump(count(OrkDb\Json5::decode(file_get_contents("tools/ork-db/manifests/migration-classification.json5"))) > 0);'`
  (if `Json5::decode` has another name, read `tools/ork-db/lib/Json5.php` and use its public entry point). Expected `bool(true)`.

- [ ] **Step 3: Apply twice and check.**

```bash
mariadb -uroot ork_test < db-migrations/2026-12-14-battle-game-library.sql
mariadb -uroot ork_test < db-migrations/2026-12-14-battle-game-library.sql
mariadb -uroot ork_test -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='ork_test' AND TABLE_NAME LIKE 'ork\_battlegame%'"
```
  Expected: no errors, count `16`.

- [ ] **Step 4: Commit** `Battle games: library migration (16 tables) and classification`.

---

## Task 2: `BattleGameCatalog` (pure) and its tests

**Files:**
- Create: `system/lib/ork3/class.BattleGameCatalog.php`
- Create: `tests/Unit/BattleGameCatalogTest.php`
- Create: `tests/fixtures/battlegames/summary-lines.json`
- Create: `tests/fixtures/battlegames/research-examples.json`

**Constants:** copy README §7's block verbatim (every constant, in that order). Do not add map
constants (README §7 ownership table).

**Methods (all `public static`, no I/O):**

```php
/** Keys of a catalogue constant ('MODES', 'TRISTATE', …). Unknown name → []. */
public static function keys(string $const): array;
/** True if $key is a key of $const, or $allowUnset and $key === 'unset'. */
public static function isKey(string $const, ?string $key, bool $allowUnset = false): bool;

/** Core fields. Returns [clean, errors]; clean has every CORE_FIELDS key. */
public static function validateCore(array $core): array;
/** One objective row's params. Returns [clean, errors] with errors keyed by param name. */
public static function validateObjective(string $type, $params): array;
/** One child list. $existingIds = int[] of rows of this game. Returns [cleanRows, errors] (errors keyed "<index>.<field>"). */
public static function validateList(string $list, $rows, array $existingIds): array;
/**
 * The whole document (README §5.5). $existingIds = ['teams' => int[], 'roles' => …] for this game ([] on create).
 * Returns ['doc' => clean doc, 'errors' => [key => message]] with README §5.4 error keys.
 * Resolves team refs: every ref must be null, an id in $existingIds['teams'] still present in the posted teams,
 * or the key of a posted team. Class/player/park/kingdom ids are only type-checked here (BattleGame checks they exist).
 */
public static function validateDocument(array $doc, array $existingIds): array;

/** [total_min, total_max] (README §6, rules below). */
public static function deriveTotals(array $core, array $teams, array $roles): array;
/** 1 if any prop anchored, 0 if props exist and none anchored, null with no props. */
public static function deriveAnchored(array $props): ?int;
/** Values the ticked modes imply for fields still 'unset' (rules below). Returns ['set' => [field => value], 'mixed' => [field, …]]. */
public static function applyModeDefaults(array $core, array $modes): array;
/** Save-blocking contradictions (spec §12.1). Returns [key => message], key 'core.<field>'. */
public static function consistencyErrors(array $core, array $modes): array;
/** The one-line read-out (rules below). */
public static function summaryLine(array $core, array $modes, array $teams, array $objectives): string;
/** What BglConfig.catalog gets: every constant above as plain arrays (labels kept), plus 'unset' => 'Not stated'. */
public static function forClient(): array;
```

### Validation rules (`validateCore`, `validateList`, `validateObjective`)

Field specs are `CORE_FIELDS` / `CHILD_LISTS[...]['fields']` / `SET_LISTS`:

| Spec | Accepts | Clean value | Error text |
|---|---|---|---|
| `['text', max]` | string or null; trimmed; control chars except `\n` removed; `mb_strlen <= max` | string (`''` for null) | "Keep this under {max} characters." |
| `['text', max, 'required' => true]` | as text, non-empty after trim | string | "This is required." |
| `['url', max]` | `''` or a string that `filter_var(FILTER_VALIDATE_URL)` accepts **and** starts `http://` or `https://` | string | "Use a web address starting with https://." |
| `['md', max]` | string or null, `\r\n`→`\n`, `mb_strlen <= max` | string or null (empty → null) | "Keep this under {max} characters." |
| `['int', min, max]` | null, `''` (→ null), int, or a digit string (optional leading `-` only when min < 0) | int or null | "Use a whole number from {min} to {max}." |
| `['flag']` | bool, 0/1, "0"/"1" | 0/1 (missing → 0, or the spec's `default`) | "Use yes or no." |
| `['bool']` | null, `''`, bool, 0/1 | null/0/1 | "Use yes, no or not stated." |
| `['enum', CONST, allowsUnset]` (core) | a key of CONST, or `'unset'` when allowsUnset; missing → `'unset'` if allowed else the column default (`count_basis`→`total`, `team_switching`/`role_rotation`→`none`) | string | "Pick one of the listed options." |
| `['enum', CONST, nullable]` (child) | a key, or null when nullable; missing → null if nullable, else the column default from the migration | string or null | same |
| `['ref']` | null, an int id, or a team key | resolved per `validateDocument` | "Pick a team from this game." |
| `['class']`/`['player']`/`['park']`/`['kingdom']` | null or positive int | int or null | "Pick from the list." |
| `['params']` | see `validateObjective` | array | per param |

- Unknown keys in core or rows are dropped silently.
- Ordered pairs (`CORE_ORDERED_PAIRS`): when both set and second < first, error on the second:
  "Must be at least the minimum." Same for team `size_min`/`size_max` and variant `players_min`/`players_max`.
- Rows beyond `max` → error key `<list>`: "At most {max} rows." (and the extra rows are not validated).
- Row identity: a row with `id` must have it in `$existingIds[$list]` ("This row is not part of this game.");
  a row with `key` must match `/^[a-z0-9_-]{1,12}$/` and be unique in its list ("Duplicate row key."); a row
  with neither gets error `<list>.<i>`: "Row has no id or key." Never both (`id` wins and `key` is ignored).
- `teams`: at most one row with `size_mode = remainder` ("Only one team can be everyone else."); `free_for_all`
  with team rows is **not** an error (rows kept; the form hides them).
- `restrictions`: `kind = class` requires `class_id` ("Pick a class."); other kinds require `subject`
  ("Say what is restricted."); `rule = limited` requires `limit_count` ("How many?").
- `props`: `label` required; `quantity_per` default `game`.
- `credits`: at least one of `person_name`, `mundane_id`, `group_text` ("Name someone or a group.").
- `modes`: unique `mode`; `fit` default `works`. `purposes` / `tags`: arrays of strings; purposes must be
  `PURPOSES` keys, unique; tags normalized by the rule in phase 2's `normalizeTags` already here:
  lower-case, trim, collapse spaces, strip everything but `[\p{L}\p{N} -]`, 1..`tag_chars` long, unique,
  at most 8 ("At most 8 tags."). Put tag normalization in `public static function normalizeTag(string $t): ?string`
  here; `BattleGame::normalizeTags` (phase 2) calls it.
- `validateObjective($type, $params)`: unknown type → `[[], ['type' => 'Pick an objective type.']]`.
  `$params` not an array → treated as `[]`. For each declared param: missing or `''` → its `default`;
  `int` within min..max else "Use a whole number from {min} to {max}." (null allowed when default is null);
  `bool` coerced (`true/false/0/1/"0"/"1"`) else "Use yes or no."; `text` trimmed ≤ max; `enum` must be one
  of `options` keys. Undeclared params are dropped. Stored as `json_encode($clean)` (always an object: use
  `(object) []` for empty, so the DB holds `{}`).
- `md` fields in core are capped by `LIMITS['md_chars']`, variant `description_md` by `variant_md_chars`.

### Derived values

`deriveTotals($core, $teams, $roles)` — `pm = players_min`, `px = players_max` (ints or null):

1. Team counts: `tmin = team_count_min ?? (count($teams) ?: (team_structure === 'two_team' ? 2 : null))`;
   `tmax = team_count_max ?? (team_count_min === null ? tmin : null)` (an explicit min with no max is open).
2. `count_basis = total`: `[pm, px]`.
3. `per_team`: `[pm && tmin ? pm*tmin : null, px && tmax ? px*tmax : null]`.
4. `per_role`: with no role rows, as `total`. Else for each role `c = count_value`;
   `count_mode total` → c; `per_team` → c × tmin (min) / c × tmax (max); `per_n_players` → contributes
   nothing to min and makes max null. A role with null `count_value` makes max null and adds 0 to min.
   Only roles with `filled_by = player` count. `[sum_min ?: null, sum_max]`.
5. Clamp each to `1..LIMITS['players_max']`; if both set and max < min, max = min.

`summaryLine($core, $modes, $teams, $objectives)` — parts joined with `' · '` (space, U+00B7, space),
empty parts skipped; uses `deriveTotals($core, $teams, [])` unless core already carries
`total_min`/`total_max` keys (use those). Labels lower-cased with `mb_strtolower` on the first
character only (`lcfirst` is not multibyte-safe; write a helper `lcfirstMb`).

1. Players: min & max, equal → "8 players"; both → "8 to 20 players"; min only → "8 or more players";
   max only → "up to 20 players"; none → skipped. (1 → "1 player".)
2. Teams: `two_team` → "2 teams", or "2 even teams" when there are no team rows or every team row has
   `size_mode = even`; `multi_team` → "{a} teams" or "{a} to {b} teams" from `team_count_min/max`, else from
   the row count, else "three or more teams"; `many_small_teams` with `team_size_fixed` k → "teams of {k}";
   `free_for_all` → "free for all"; other keys → lcfirst of the label; `unset` → skipped.
3. Modes: `designed` modes first then `works`, each in `MODES` order, lcfirst labels joined `' / '`; if the
   set equals `MODE_ALL` exactly → "any mode"; none → skipped.
4. Lives and respawn: lives part — `fixed_per_player` with count n → "{n} lives" ("1 life"); `single` → "one
   life"; `single_per_round` → "one life a round"; `unlimited` → "unlimited lives"; `team_pool` with count n →
   "team pool of {n} lives" else "team life pool"; others lcfirst label; `unset` → none. Respawn part —
   `count` with seconds s: "respawn {loc} on a {s} count" where `{loc}` is the lcfirst
   `RESPAWN_LOCATIONS` label (omitted with its space when `unset`); `instant` → "instant respawn";
   `none` → skipped; `unset` → skipped; others → "respawn: {lcfirst label}". Joined `', '` into one part.
5. Objective: the first objective with `role = win` (else the first row): `label` if non-empty else
   lcfirst of the type label; plus, when the type's `summary` is `[param, text, min]` and
   `params[param] >= min`, a space and `text` with `{n}` replaced.

Example (must be a fixture case): two_team, per_team 4..10, 2 even teams, modes full_class designed,
fixed_per_player 3, count 30 at base, capture_flag captures_to_win 3 →
`"8 to 20 players · 2 even teams · full class · 3 lives, respawn at base on a 30 count · capture the flag (3 to win)"`.

`applyModeDefaults($core, $modes)` (`$modes` = list of mode keys): for each field named in any ticked mode's
`MODE_DEFAULTS` entry: skip if **any** ticked mode in `MODE_DEFAULTS` lacks an opinion on that field, or if
any ticked mode is not in `MODE_DEFAULTS` at all (scenario, quests, … have no defaults, so mixing them in
suggests nothing); `TRISTATE` fields → the value with the highest `TRISTATE_ORDER`, and the field goes into
`mixed` when the ticked modes disagree; other fields → the value only if every ticked mode agrees, else skip.
Only fields whose current core value is `'unset'` go into `set`. Never touches a set value.

`consistencyErrors($core, $modes)` (spec §12.1), only when at least one mode is ticked; "class-less" =
every ticked mode in `['ditch', 'militia']`:
- `magic = required` and class-less → `core.magic`: "Spellcasting can't be required in Ditch or Militia only."
- `projectiles = required` and modes = `['ditch']` → `core.projectiles`: "Ditch has no archery or thrown weapons."
- `classes_mode` not in `['none', 'unset']` and class-less → `core.classes_mode`: "Ditch and Militia have no classes."

`validateDocument` adds `consistencyErrors` to `errors`.

### Fixtures

`tests/fixtures/battlegames/summary-lines.json` — array of at least 12 cases
`{"name": "…", "core": {…}, "modes": [{"mode": "…", "fit": "…"}], "teams": [...], "roles": [...],
"objectives": [{"type": "…", "role": "win", "label": "", "params": {…}}], "totals": [min|null, max|null],
"line": "…"}`. Cover: the example above; total basis min only; max only; equal; per_team with open
team_count_max; per_role with a per_n_players role; free for all; multi_team range; many_small_teams;
MODE_ALL → "any mode"; single life with `respawn_trigger = none`; instant respawn; objective with a custom
label; `plant_deliver` with `deliveries_to_win = 1` (below its summary min 2 → no suffix); every part unset →
`""`.

`tests/fixtures/battlegames/research-examples.json` — array of at least 15 game documents (README §5.5 shape,
rows with `key`s), from research §8: Ring the Bell, Capture the Flag, Castle Defense (attackers'
`team_pool` with `lives_formula` "2 × players", grouped respawn `respawn_group`), Regicide (Captain role with
its own `lives_count`), Jugging (`count_by_hit_severity`, `win_margin` 2, `ball_sport`), Three Man Forever,
Assassin Game, Domination (`control_points`), Trollball, Healer's Mercy, Sharks & Minnows, Elfland's Holds
(`secret_timing`), Island of Dread, Phoenix Ball (`rules_url`, `rules_maintainer`), Tavern Brawl. Each entry
is `{"name", "doc", "totals": [..], "line": "…"}`. Read the research section for each game's facts; no
`custom` objective or `other`/`custom` enum where the taxonomy has a key.

### Tests (`tests/Unit/BattleGameCatalogTest.php`, class `BattleGameCatalogTest extends TestCase`)

- [ ] **Step 1: Write the failing tests:**
  - `testEveryKeyFitsItsColumn` — data provider from the README's `COLUMN_WIDTHS` list (constant name, width;
    `tristate` → `TRISTATE`; `per` → `PER`; mode/purpose → `MODES`/`PURPOSES`; `activity.action` → the
    README §5.11 list), asserting `strlen($key) <= $width` for every key.
  - `testEveryEnumSpecResolves` — every `['enum', CONST, …]` in `CORE_FIELDS`, `CHILD_LISTS`, `SET_LISTS`
    names an existing constant (`defined(BattleGameCatalog::class . '::' . $c)`).
  - `testNoKeyIsUnset` — `'unset'` is not a key of any constant.
  - `testEveryLabelNonEmpty`.
  - `testObjectiveDefaultsApplied` (capture_flag `[]` → flags_per_team 1, own_flag_home true,
    captures_to_win null), `testObjectiveBounds` (captures_to_win 0 and 51 rejected; 50 accepted),
    `testObjectiveUnknownParamDropped`, `testObjectiveBoolCoercion` ("1" → true), `testObjectiveEnumRejected`,
    `testObjectiveUnknownType`, `testObjectiveParamsStoredAsObject` (`json_encode` of the clean value for
    `last_player_standing` is `{}`).
  - `testCoreTitleRequired`, `testCoreTextTooLong` (121 chars), `testCoreIntBounds` (players_min 0 and 2001),
    `testCoreOrderedPairs` (players_max < players_min → error on `core.players_max`), `testCoreUnsetAccepted`
    (team_structure `unset`), `testCoreUnsetRefusedWhereNotAllowed` (count_basis `unset` → error),
    `testCoreUrlScheme` (`javascript:alert(1)` and `ftp://x` rejected), `testCoreUnknownKeyDropped`.
  - `testListRowCap` (13 teams → `teams` error), `testListForeignIdRejected` (id 999 not in existing →
    `teams.0` error), `testListDuplicateKey`, `testOneRemainderTeam`, `testRestrictionClassNeedsClassId`,
    `testRestrictionLimitedNeedsCount`, `testCreditNeedsSomeone`, `testRefToPostedTeamKey` (role `team_id: "n1"`
    with a team `key: "n1"` → accepted), `testRefToUnknownTeam` (`"zz"` → `roles.0.team_id`),
    `testRefToRemovedExistingTeam` (existing team id 5 not in posted teams → rejected).
  - `testTagNormalization` (`"  Capture  The Flag!! "` → `"capture the flag"`; 31 chars → null; 9 tags → error).
  - `testModeDefaultsFillOnlyUnset` (ditch with `magic = allowed` already set → `magic` not in `set`, others are),
    `testModeDefaultsMostPermissive` (militia + full_class → projectiles not set because full_class has no
    opinion; magic → `allowed`, in `mixed`), `testModeDefaultsSkipModesWithoutDefaults` (ditch + scenario →
    `set` empty), `testModeDefaultsAgreeOnly` (ditch + militia → `classes_mode` `none` set; `armor` not set).
  - `testConsistencyErrors` (three cases from the rules plus a non-error case with `full_class` ticked).
  - `testSummaryLines` / `testTotals` — data provider over `summary-lines.json`.
  - `testResearchExamples` — data provider over `research-examples.json`: `validateDocument($doc, [])` has
    no errors; `deriveTotals` equals `totals`; `summaryLine` equals `line`; no objective has `type` `custom`.
  - `testForClientIsJsonSafe` — `json_encode(forClient(), JSON_THROW_ON_ERROR)` succeeds and contains `OBJECTIVE_TYPES`.
- [ ] **Step 2: Run** `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory="$SCRATCH/phpcache" tests/Unit/BattleGameCatalogTest.php`.
  Expected: errors (class missing).
- [ ] **Step 3: Implement** the class. Keep each method under ~60 lines by private helpers
  (`cleanText`, `cleanInt`, `cleanEnum`, `cleanField(spec, value, key)`).
- [ ] **Step 4: Run** again. Expected: all pass. Then `php -l` the class, and run the unit suite (README §2.2)
  to confirm `startup.php` still boots with the new class (it instantiates `new BattleGameCatalog()`).
- [ ] **Step 5: Commit** `Battle games: catalogue, document validation, totals and summary line`.

---

## Task 3: `BattleGame` pure rules, viewer, Markdown, fixture

**Files:**
- Create: `system/lib/ork3/class.BattleGame.php` (this task: constructor, helpers, pure methods, `viewer`, `renderMarkdown`)
- Create: `tests/Support/BattleGameFixture.php`; Modify: `tests/bootstrap.php` (one `require_once` beside the other Support fixtures)
- Create: `tests/Unit/BattleGamePureTest.php`, `tests/Integration/BattleGameViewerTest.php`

**Class skeleton:**

```php
class BattleGame
{
    private $db;
    private array $viewerCache = [];
    public function __construct() { global $DB; $this->db = $DB; }

    public static function enabled(): bool;                                     // README §5.10
    public static function canView(array $row, array $viewer): bool;           // README §5.7
    public static function canViewRow(array $row, array $viewer, bool $isOwner): bool;
    public static function officerOfScope(array $row, array $viewer): bool;
    public static function canEdit(array $row, array $viewer): bool;
    public static function emptyViewer(): array;                                // the README §5.7 array, all zero/empty/false/null
    public function viewer(int $uid, ?string $slug = null): array;
    public function isOrkAdmin(int $uid): bool;
    public function renderMarkdown(?string $md): string;
    // private helpers copied from class.Survey.php (README §5.2)
}
```

- `viewer($uid, $slug)`: `$uid <= 0` → `emptyViewer()` with `via_slug = $slug`. Else one query:
  `SELECT m.park_id, m.kingdom_id, m.suspended, m.penalty_box, k.parent_kingdom_id FROM ork_mundane m
  LEFT JOIN ork_kingdom k ON k.kingdom_id = m.kingdom_id WHERE m.mundane_id = {uid}` (no row → empty viewer
  with `uid` 0). `kingdom_match_ids`: kingdom_id, parent (if > 0), plus `SELECT kingdom_id FROM ork_kingdom
  WHERE parent_kingdom_id = {kingdom_id}` (when kingdom_id > 0). Officer sets: adapt
  `Survey::manageableScopes()` (class.Survey.php around lines 405 to 505): candidate rows from
  `ork_authorization` with `role IN ('create','admin')` for this mundane, principality expansion to depth 5,
  every id confirmed with `HasAuthority($uid, AUTH_PARK, $id, AUTH_CREATE)` /
  `HasAuthority($uid, AUTH_KINGDOM, $id, AUTH_CREATE)`. Read the Survey code first and mirror its column
  names exactly. `is_admin = isOrkAdmin($uid)`; `read_only = suspended || penalty_box`. Cache by
  `$uid . '|' . $slug`.
- `renderMarkdown`: README §5.8. Follow `Survey::renderMarkdown` (class.Survey.php ~line 3060):
  `require_once DIR_SYSTEM . 'lib/Parsedown.php';` then an **anonymous class** `new class () extends Parsedown { … }`
  overriding `inlineImage`, `inlineLink`, `inlineUrl`, `inlineUrlTag`, with
  `protected $safeLinksWhitelist = ['http://', 'https://', 'mailto:'];`. (Do not add a second named class to
  the file: `startup.php` instantiates the class named after the file, and a stray top-level class is
  avoidable clutter.) Empty or null input → `''`.

**Fixture** (`tests/Support/BattleGameFixture.php`): README §5.13, methods exactly as listed. Copy the PDO
setup, `kingdom`, `park`, `player`, `officer`, `scalar` bodies from `tests/Support/SurveyOrgFixture.php`
(read it; keep its column lists, including `reeve_qualified_until`, `penalty_box`, `active`, `suspended`)
and rename names to contain `BGLTEST`. `player(…, $set)` applies `$set` as extra columns. `game()` inserts a
row with `created_at = updated_at = date('Y-m-d H:i:s')`, `title = 'BGLTEST ' . $n`, merged `$core`. Teardown
deletes, for tracked game ids, from every `ork_battlegame_*` child table, `ork_battlegame_save`,
`ork_battlegame_activity WHERE subject_type='game'`, then the games, then the org rows in the reverse order
`SurveyOrgFixture` uses.

**Tests:**

- [ ] **Step 1: `tests/Unit/BattleGamePureTest.php`** (no DB rows needed; it still boots the DB):
  - `testCanViewMatrix` — data provider generating every combination of visibility (4) × viewer
    (owner, same park, same kingdom other park, principality of the row's kingdom, parent kingdom of the
    row's principality, other kingdom, signed out, ORK admin, park officer of the row's park, kingdom officer
    of the row's kingdom) × slug (none, right, wrong) × status (active, deleted, removed) with the expected
    boolean computed by a **table written out by hand in the test** for the active case (do not reimplement
    the rule): private → owner only (+ right slug); park → owner, same park, park officer, kingdom officer;
    kingdom → owner, same park, same kingdom, principality, parent, park officer of scope park, kingdom
    officer; public → everyone; right slug → true for every viewer; deleted/removed → admin only, regardless
    of slug. Row fixture: `scope_park_id 10, scope_kingdom_id 20`; kingdom 21 is a principality of 20; viewer
    arrays built literally.
  - `testCanEdit` — owner active → true; owner read-only → false; owner of deleted row → false; admin → false.
  - `testSlugComparedSafely` — `share_slug` null with `via_slug` '' → false.
  - `testEnabled` — `BGL_ENABLED` undefined → true (this test must run in a process where it is undefined:
    use `#[RunInSeparateProcess]` only if the bootstrap defines it; otherwise assert directly).
  - `testRenderMarkdown` — raw `<script>` escaped; `[x](javascript:alert(1))` produces no `href="javascript`;
    `![a](http://x/i.png)` produces `a` and no `<img`; `[x](https://e.org)` has
    `rel="noopener nofollow ugc"`; `<https://e.org>` autolink also has rel; `ftp://` and `data:` links are not
    linked; newline → `<br />`.
  - `testCsrfExemptPinned` — `ReflectionClass(Controller_BattleGameAjax::class)->getConstant('CSRF_EXEMPT')`
    equals `['get', 'preview_md']`. (Write it now; it fails until Task 5. Mark it with
    `$this->markTestIncomplete` **only** until Task 5 and remove the mark there.) The controller file must be
    `require_once`d in the test (`__DIR__ . '/../../orkui/controller/controller.BattleGameAjax.php'`), after
    `orkui/controller` base classes are loaded as `SurveyPureTest` does — read it and copy its loading lines.
- [ ] **Step 2: `tests/Integration/BattleGameViewerTest.php`** (`use BattleGameFixture`; skip when no DB):
  kingdom K, principality P (parent K), park A in K, park B in P; players: plain in A, officer of park A,
  officer of kingdom K, suspended player, penalty-boxed player. Assert: `kingdom_match_ids` for a player in K
  contains K and P; for a player in P contains P and K; `officer_park_ids` for the park officer is `[A]`;
  `officer_kingdom_ids` for the kingdom officer contains K and P; `read_only` true for both suspended and
  penalty-boxed; uid 0 → empty viewer; an unknown uid → uid 0.
- [ ] **Step 3: Run both files**; expected failures. **Step 4: Implement.** **Step 5: Run**; expected pass
  (except the incomplete CSRF test).
- [ ] **Step 6: Commit** `Battle games: visibility rule, viewer, Markdown renderer, test fixture`.

---

## Task 4: `BattleGame` reads and writes

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php`
- Create: `tests/Integration/BattleGameTest.php`

**Methods:**

```php
public function getRow(int $gameId): ?array;
/** README §5.5 get payload; not viewable or missing → Status 1 'Battle game not found.' */
public function get(int $gameId, int $uid, ?string $slug = null): array;          // Status, Game
public function create(int $uid, array $doc): array;                                // Status, Id, Rev, Ids | Errors
public function update(int $gameId, int $uid, array $doc, int $loadedRev): array;  // Status, Rev, UpdatedAt, Ids, LayoutRefsCleared | Errors | Stale
public function delete(int $gameId, int $uid): array;                               // Status
public function listMine(int $uid, int $offset = 0, int $limit = 25): array;       // Status, Rows (cards), Total
public function activeClasses(): array;                                             // [{id, name}] from ork_class WHERE active = 1 ORDER BY name
/** Seam, README §5.12. Runs inside the caller's transaction. */
public function layoutRefsCleared(int $gameId, array $gone): int { return 0; }
private function loadChildren(int $gameId): array;   // every list, sorted by sort, objectives' params decoded
private function cards(array $rows, int $uid): array; // README §5.6 (batch-load modes, purposes, tags, teams, first win objective)
private function writeChildren(int $gameId, array $doc, array $existing): ?array;   // returns ['ids' => …, 'gone' => …] or null on failure
private function checkReferences(array $doc): array; // errors for class_id not active, mundane/park/kingdom ids that do not exist
private function logActivity(string $subjectType, int $subjectId, int $uid, string $action, ?string $detail): bool;
```

**Rules:**

- `create`: `enabled()`; `$uid > 0`; viewer not `read_only` (Status 3 "Your account can't create battle games
  right now."); `COUNT(*) … WHERE owner_mundane_id = uid AND status = 'active'` < `games_per_owner` (Status 1
  "You have reached the limit of 300 battle games. Delete one to add another."); `COUNT(*) … WHERE
  owner_mundane_id = uid AND created_at >= '<now − 24h>'` < `creates_per_day` (Status 1 "You've added 30
  battle games today. Try again tomorrow."). `validateDocument($doc, [])` + `checkReferences` → Status 1 with
  `Errors` (Error "Please fix the highlighted fields."). If `credits` is empty, add
  `{role: original_author, mundane_id: uid, person_name: <persona>}` (the form already pre-fills it; this is
  the server's guarantee for API callers). Then one transaction: insert core (every `CORE_FIELDS` column,
  plus `owner_mundane_id`, `total_min/max` from `deriveTotals`, `anchored_props` from `deriveAnchored`,
  `visibility 'private'`, `rev 1`, timestamps), `writeChildren`, `logActivity('game', id, uid, 'create', null)`,
  commit. Response `Id`, `Rev` = 1, `Ids` (key → id map per list).
- `update`: row must exist and `canView` for this viewer, else not found; `canEdit` else Status 3 "You can't
  edit this game."; `START TRANSACTION`; `SELECT rev FROM ork_battlegame WHERE battlegame_id = id FOR UPDATE`;
  `rev !== $loadedRev` → rollback, Status 1, `Stale => true`, Error "This game was changed somewhere else.
  Reload to get the latest version, then make your change again." Load existing child ids per list (inside the
  transaction). Validate (`validateDocument($doc, $existingIds)` + `checkReferences`); errors → rollback,
  Status 1 with `Errors`. Update core columns, `total_*`, `anchored_props`, `rev = rev + 1`,
  `updated_at = now`. `writeChildren`: per child list, in this order (teams first so new team ids exist
  before refs resolve): teams, roles, objectives, restrictions, props, variants, credits, objects, zones,
  staff. For each list: rows with `id` → `UPDATE … WHERE <id col> = id AND battlegame_id = game`; rows with
  `key` → `INSERT`; existing ids missing from the doc → `DELETE … WHERE battlegame_id = game AND <id col> IN (…)`
  (collect deleted team, objective and zone ids into `$gone`). `sort` = array index. Resolve every `ref`:
  int id stays; key → the new team id. Then `modes`, `purposes`, `tags`: `DELETE` all for the game, insert the
  posted set. Then `$n = layoutRefsCleared($gameId, $gone)`; `$n < 0` → abort. Commit. Any failed statement →
  `abort('Could not save the game.')`. Activity is **not** logged for content edits.
- `get`: README §5.5. `html` renders each `*_md` and each variant `description_md` with `renderMarkdown`.
  `owner.persona` from `ork_mundane.persona`. `can_edit = canEdit`, `can_copy`/`can_save` false in phase 1,
  `can_moderate` false in phase 1, `saved` false. `share_url` omitted in phase 1. Markdown sources only when
  `can_edit`. `summary_line` from `summaryLine` over the stored core and children. `scope_label` ''.
- `delete`: owner (any status `active`), not read-only; `status = 'deleted'`, `updated_at = now`,
  `logActivity(…, 'delete', null)`, one transaction. Deleting twice → not found.
- `listMine`: `WHERE owner_mundane_id = uid AND status = 'active' ORDER BY updated_at DESC, battlegame_id DESC
  LIMIT offset, limit` (limit capped at `page_size_max`), `Total` by `COUNT(*)`, `Rows = cards(...)`.
- `checkReferences`: restriction `class_id` must be in `activeClasses()` ids (`restrictions.<i>.class_id`
  "Pick a class from the list."); credit `mundane_id` / `park_id` / `kingdom_id` must exist
  (`SELECT … IN (…)`, one query per kind) ("Pick from the list.").

**Tests (`tests/Integration/BattleGameTest.php`, `use BattleGameFixture`):**

- [ ] **Step 1: Write failing tests:**
  - `testCreateDraftWithTitleOnly` → Status 0, row private, `rev` 1, one credit row (original_author = uid),
    activity row `create`.
  - `testCreateRefusedWithoutTitle` → `Errors['core.title']`.
  - `testCreateEveryListAndGetRoundTrip` — a document with two teams (keys), a role referencing team key
    `n1`, an objective `capture_flag` with params, a restriction `class` (use an `ork_class` row the fixture
    creates with `active = 1`), a prop (anchored), a variant, a credit, an object, a zone referencing a team,
    a staff row, modes, purposes, tags → `get` returns the same values, refs resolved to real ids,
    `anchored_props = 1`, totals derived, `summary_line` non-empty, `html.rules` rendered.
  - `testUpdateKeepsIdsAndDeletesMissingRows` — update with team 1 kept (by id), team 2 omitted, a new team
    (key) → team 1 id unchanged, team 2 gone, new id in `Ids['teams']`, a role that pointed at team 2 must
    have been changed by the doc (else the validation error `roles.0.team_id`); `rev` 2.
  - `testUpdateRejectsForeignChildId` — a team id from another game → `Errors['teams.0']`, nothing changed.
  - `testUpdateStale` — two updates with the same loaded rev: the second gets `Stale` and changes nothing.
  - `testUpdateRollsBackOnFailure` — force a failing child insert (post a `color` key that passes catalogue
    validation is not possible, so instead call `update` with a doc whose second list causes a DB error by
    temporarily renaming `ork_battlegame_zone` in the test: `RENAME TABLE ork_battlegame_zone TO
    ork_battlegame_zone_x`, restored in `finally`) → Status 1, the core title unchanged, teams unchanged.
  - `testOthersCannotEdit` — another player: `update` → Status 1 not found (private row); `delete` → not found.
  - `testReadOnlyOwner` — suspended owner: `create` Status 3, `update` Status 3.
  - `testDailyLimit` and `testActiveLimit` — insert 30 rows via the fixture with `created_at` now (and 300
    rows for the active limit, by one multi-row `INSERT … SELECT` in the fixture's PDO) → next `create`
    refused with the messages above.
  - `testDeleteSoft` — status `deleted`, `get` → not found for the owner, activity `delete`.
  - `testGetHiddenAndMissingIdentical` — `get` on another player's private game and on id 999999999 return
    identical arrays.
  - `testCheckReferences` — inactive class id → `restrictions.0.class_id`; credit park 999999999 → error.
  - `testResearchExamplesSave` — three entries from `research-examples.json` (Castle Defense, Jugging,
    Phoenix Ball) save through `create` with no errors and their `total_min/max` columns equal the fixture.
  - `testListMine` — two games, one deleted → one row; card shape has every README §5.6 key.
- [ ] **Step 2: Run** `… tests/Integration/BattleGameTest.php`; expected failures.
- [ ] **Step 3: Implement.** **Step 4: Run**; expected pass. Also re-run `BattleGameCatalogTest`, `BattleGamePureTest`.
- [ ] **Step 5: Commit** `Battle games: create, update with stale check, get, delete, my games`.

---

## Task 5: Model and JSON controller

**Files:**
- Create: `orkui/model/model.BattleGame.php`
- Create: `orkui/controller/controller.BattleGameAjax.php`
- Modify: `tests/Unit/BattleGamePureTest.php` (remove the incomplete mark; add decision-helper tests)
- Create: `tests/Integration/BattleGameAjaxTest.php`

**Model** (`class Model_BattleGame extends Model`), copy `Model_Survey`'s structure: a private `game()`
factory returning one cached `new BattleGame()`; delegates, each one line:
`enabled()`, `viewer(int $uid, ?string $slug = null)`, `get(int $id, int $uid, ?string $slug = null)`,
`get_row(int $id)`, `create(int $uid, array $doc)`, `update(int $id, int $uid, array $doc, int $rev)`,
`delete(int $id, int $uid)`, `list_mine(int $uid, int $offset, int $limit)`, `render_markdown(?string $md)`,
`active_classes()`, `catalog()` (→ `BattleGameCatalog::forClient()`), `can_view(array $row, array $viewer)`,
`can_edit(array $row, array $viewer)`; and `csrf_token()` / `csrf_valid(?string $t)` copied from `Model_Survey`
with the session key `battlegame_csrf`.

**Controller** `Controller_BattleGameAjax extends Controller`, structured as `Controller_SurveyAjax` (read its
constructor, `jsonOut`, `requireLogin`, `requireCsrf`, `jsonField`, `envelopeFail` and copy them, renaming
the session/model names):

```php
private const CSRF_EXEMPT = ['get', 'preview_md'];
public function __construct($call = null, $id = null);   // parent; load_model('BattleGame'); !enabled() → jsonOut status 1 'Not available.'; requireCsrf($call)
public function get($p = null);         // POST id or slug (slug in phase 2) → {status:0, game:{…}} | not found
public function preview_md($p = null);  // requireLogin; POST md (cap md_chars) → {status:0, html}
public function create($p = null);      // requireLogin; game = jsonField('game', [], LIMITS['game_json_bytes']) → {status:0, id, rev, ids}
public function update($p = null);      // requireLogin; id, rev, game → {status:0, rev, updated_at, ids, layout_refs_cleared}
public function delete($p = null);      // requireLogin; id → {status:0}
private function toWire(array $r): array;   // PascalCase payload → snake_case (Errors → errors, Stale → stale, Ids → ids, …)
```

- Unknown actions fall through `Controller::__call`, which swallows them; add
  `public function __call($m, $a) { $this->jsonOut(['status' => 1, 'error' => 'Unknown action.']); }`
  only if `Controller_SurveyAjax` does the same (check; follow it).
- `jsonField` over the cap → `{status:1, error:'That game is too large to save.'}`; invalid JSON →
  `{status:1, error:'Bad request.'}`.
- Status mapping (`envelopeFail`): domain 1 → wire 1 with `error`, `errors` (object, keys as README §5.4),
  `stale`; 3 → 3. Never leak a PHP warning: no output before `jsonOut`.
- For testability, put every decision in private helpers that take plain values and return arrays:
  `decideCsrf(string $action, int $uid, ?string $header, string $token): ?array` (null = pass, array = the
  body to send), `wireFromDomain(array $r): array`. Test them through
  `ReflectionClass::newInstanceWithoutConstructor()` + `ReflectionMethod::setAccessible(true)` as
  `tests/Integration/LegendAjaxOriginTest.php` does (read it).

**Tests:**
- [ ] **Step 1:** In `BattleGamePureTest` remove the incomplete mark from `testCsrfExemptPinned`; add
  `testDecideCsrf` (exempt action → null; signed-out non-exempt → null (login check answers later); signed-in
  missing header → `{status:3, error:…, csrf:true}`; wrong header → same; right header → null) and
  `testWireFromDomain` (Stale, Errors, Ids mapped; status 3 kept).
- [ ] **Step 2:** `tests/Integration/BattleGameAjaxTest.php` (fixture) — drive the **model** methods the
  controller calls with real rows and assert the wire bodies `wireFromDomain` builds for: create OK, update
  stale, get hidden vs missing (identical JSON strings after `json_encode`).
- [ ] **Step 3: Run**, implement, run. Expected pass.
- [ ] **Step 4: Commit** `Battle games: model and JSON endpoints with CSRF`.

---

## Task 6: Pages, templates, navigation, kill switch

**Files:**
- Create: `orkui/controller/controller.BattleGame.php`
- Create: `orkui/template/default/BattleGame_index.tpl`, `BattleGame_game.tpl`, `BattleGame_edit.tpl`
- Create: `orkui/template/default/style/battlegame.css`
- Modify: `orkui/template/default/default.theme` (one nav link)
- Modify: `config.dist.php` (one `define`)

**Controller** `Controller_BattleGame extends Controller` (model auto-loaded as `$this->BattleGame`):

```php
public function __construct($call = null, $id = null);  // parent; if signed in: data['BattleGameCsrf'] = csrf_token(); data['BglEnabled'] = enabled()
public function index($action = null);   // phase 1: signed in → "Mine" list (page from $_GET['page']); signed out → sign-in prompt
public function create($p = null);       // require_login; read-only → data['Error'] "Your account can't create battle games right now."
public function edit($p = null);         // require_login; id = (int) $p; row viewable and canEdit, else data['Error'] 'Battle game not found.' (not viewable) or "You can't edit this game." (viewable)
public function game($p = null);         // id = (int) $p; get(); Status ≠ 0 → data['Error'] = 'Battle game not found.'
private function setPageTitle(string $t): void;   // README §5.8 (also page_title_verbatim)
private function uid(): int;
private function disabled(): bool;       // !enabled() → data['Error'] 'The battle game library is not available.'; returns true
```

- `require_login`: read `Controller::require_login` and call it as `Controller_Survey` does for its pages.
- `game`: `no_index = true` always in phase 1 (nothing is public yet). Set `$this->template = 'BattleGame_game.tpl'`
  explicitly (the router's guess would be `BattleGame_game.tpl` anyway; be explicit as `Survey::s` is).
- `create` and `edit` render `BattleGame_edit.tpl` (`$this->template`), with `data['BglConfig']` =
  `{uir: UIR, csrf, catalog: catalog(), game: null|get payload, classes: active_classes(), persona,
  uid, limits: LIMITS}`.
- `index` passes `data['Mine'] = list_mine(...)`, `data['Page']`.

**Templates** (each starts with the `$h` helper, README §5.8; Survey templates show the include style):

- `BattleGame_index.tpl`: heading "Battle Game Library"; a tab strip with only "Mine" in phase 1 (markup
  `<nav class="bgl-tabs">` with `<a class="bgl-tab is-active" aria-current="page">`); a "New battle game"
  button (signed in, not read-only); the card list (`<ul class="bgl-cards">`, one `<li class="bgl-card">`
  per row: title link to `BattleGame/game/{id}`, summary, summary line, "Updated 14 Dec 2026"); empty
  state "You haven't written any battle games yet." with the New button; pagination links when
  `Total > page_size`. Signed out: "Sign in to write and keep battle games." (phase 2 adds the public tab).
- `BattleGame_game.tpl`: `data['Error']` → `<div class="bgl-error">` and nothing else. Else: title (h1),
  aliases, summary, `summary_line` strip, "Entered by {persona}" and credits; action bar (Edit when
  `can_edit`; Delete with `orkConfirm` when `can_edit`; Print = `window.print()`); facts grid (players,
  ideal, reeves, teams structure/formation, lives, respawn, refresh, healing, win, rounds, time, setup,
  classes, the six tri-states, armor/shields/weapons, field, feel) rendering labels from the catalogue and
  **omitting** unset/null facts; sections for teams, roles, objectives (type label + params as
  "label: value" using the param labels), restrictions, props, objects, zones, staff, each only when it has
  rows; Markdown sections (`html.*`) in `<div class="bgl-md" data-md="rules">` containers left **empty** in
  the server HTML, with the HTML passed in `BglConfig.game.html` and inserted by `battlegame-view.js` after
  `DOMPurify.sanitize()`; variants (title, credit, players, description via the same path); the empty
  `<div class="bgl-layouts" id="bgl-layouts"></div>`; "Updated …" footer. All text through `$h`.
- `BattleGame_edit.tpl`: `data['Error']` handling as above; else `<form id="bgl-form" novalidate>` shell with
  a sticky section list (`<nav class="bgl-sections">` with 14 anchors, spec §8.2 sections 1 to 14), the
  summary strip `<div class="bgl-summary-strip" aria-live="polite">`, an empty
  `<div id="bgl-form-body">` the script fills, and a sticky footer with Save (primary), Cancel (link back),
  and a status line. `window.BglConfig` embedded with the README JSON flags. Scripts: DOMPurify (pinned, SRI,
  README §5.9), `battlegame-core.js`, `battlegame-edit.js`, each with `?v=filemtime`.
- `battlegame.css`: `bgl-` classes only; tokens `--ork-*`; dark overrides; sticky section list collapses to a
  horizontal scroller under 640 px; inputs 16 px font; tap targets ≥ 44 px; `@media print` is phase 3.

**Navigation**: in `default.theme`, after the "View Profile" anchor (line ~634), add, matching its markup:

```php
<?php if (!defined('BGL_ENABLED') || BGL_ENABLED): ?>
<a href='<?=UIR?>BattleGame/index'><i class='fas fa-chess-knight'></i> Battle Games</a>
<?php endif; ?>
```
(check the icon renders with the Font Awesome version the theme loads; if `fa-chess-knight` is missing, use `fa-flag`.)

**Config**: in `config.dist.php`, beside `SURVEY_EDIT_SECRET`, add
`// Battle game library kill switch (README §5.10). Undefined means on.` and `define('BGL_ENABLED', true);`.
Do not edit `config.php`, `config.dev.php` or `config.test.php`.

- [ ] **Step 1:** Write the controller and templates. `php -l` each `.php`/`.tpl` (`.tpl` files are PHP).
- [ ] **Step 2:** Render check without a web server — a throwaway script in your scratchpad that boots
  `startup.php` with `ENVIRONMENT=TEST`, fakes a session user (a fixture player you create by SQL and delete
  after), instantiates `Controller_BattleGame`, calls `game($id)` and `view()` with output buffering, and greps
  the output for `Warning`, `Notice`, `Fatal`. Read `orkui/index.php` for how a controller is constructed and
  rendered, and copy that sequence. If booting the UI layer outside a web request proves impossible
  (session/headers), record that in the final report and rely on `php -l` plus the e2e spec.
- [ ] **Step 3:** `grep -n "<?=" orkui/template/default/BattleGame_*.tpl` and confirm every echo uses `$h(`,
  `json_encode(` with the four flags, `UIR`, `HTTP_TEMPLATE`, or an `(int)` cast.
- [ ] **Step 4: Commit** `Battle games: pages (my games, game, form shell), nav entry, kill switch`.

---

## Task 7: Client scripts

**Files:**
- Create: `orkui/template/default/script/battlegame-core.js` (UMD, pure)
- Create: `orkui/template/default/script/battlegame-edit.js`, `battlegame-view.js`
- Create: `tests/js/bgl-core.summary.test.js`, `tests/js/bgl-core.form.test.js`

**`battlegame-core.js`** — UMD exactly like `orkui/template/revised-frontend/script/event-board/evb-core.js`
(read its first and last 20 lines and copy the wrapper). Exports:

```js
deriveTotals(core, teams, roles, catalog)              // mirror of PHP; returns [min|null, max|null]
summaryLine(core, modes, teams, objectives, catalog)   // mirror of PHP
applyModeDefaults(core, modeKeys, catalog)             // mirror; returns {set:{}, mixed:[]}
fieldVisible(field, core, catalog)                     // spec §8.3 core-field conditions (table below)
retypeParams(oldType, newType, params, catalog)        // keeps params both types declare with the same param type; returns {params, cleared: n}
seedTeams(teamStructure)                               // spec §8.3 seed rows: [{key,name,side,size_mode,color}], roles: [...]
newKey(existingKeys)                                   // 'n' + increasing int, unique, ≤ 12 chars
FORM_SECTIONS                                          // [{id:'basics', title:'Basics', fields:[...core field names…], lists:[...]}, … 14 entries per spec §8.2]
```

`fieldVisible` rules (everything not listed is always visible):

| Field | Visible when |
|---|---|
| `team_count_min`, `team_count_max` | `team_structure` in `two_team`, `multi_team`, `many_small_teams`, `asymmetric_attack_defense`, `vip` |
| `team_size_fixed` | `many_small_teams` |
| `team_switching` | `predator_prey`, `dynamic_switching`, or already not `none` |
| `role_rotation` | `asymmetric_attack_defense`, or `round_structure = role_rotation`, or already not `none` |
| `lives_count` | `lives_mode` in `fixed_per_player`, `team_pool` |
| `lives_formula` | `team_pool` |
| `respawn_seconds`, `respawn_seconds_max`, `respawn_start` | `respawn_trigger` in `count`, `timed_wave`, `count_by_hit_severity` |
| `respawn_group` | `group_size` |
| `refresh_value` | `refresh_trigger` in `REFRESH_VALUE_UNITS` keys (label suffix from the unit) |
| `refresh_scope` | `refresh_trigger` not `none` |
| `win_score_target`, `win_margin` | `win_metric` in `WIN_TARGET_METRICS` |
| `tie_breaker` | `win_metric` not `none` |
| `rounds_count` | `round_structure` in `best_of_n`, `rounds_until_elimination`, `timed_rounds`, `halves` |
| `round_minutes_min`, `round_minutes_max` | `timed_rounds`, `halves` |
| `armor_cap` | `armor = capped` |

Hidden fields keep their values (the server stores them); the form shows a small "Hidden by your choice
above; value kept" note only when a hidden field has a value. Lives-mode side effects from spec §8.3
(`single` → respawn trigger `none`; `single_per_round` → `next_round`; `catch_up_losing_team` → refresh scope
`losing_team`) are applied by the form **only when the target is `unset`**.

**`battlegame-edit.js`** (IIFE, browser only): reads `window.BglConfig`; builds each section from
`FORM_SECTIONS` and the catalogue field specs (`CORE_FIELDS`, `CHILD_LISTS`, `SET_LISTS`): text → `<input>`
with `maxlength`; md → `<textarea>` with a Preview toggle that POSTs `preview_md` and inserts
`DOMPurify.sanitize(html)`; int → `<input type="number" inputmode="numeric" min max>`; enum → `<select>` with
"Not stated" first when unset is allowed; bool → three radio buttons (Yes / No / Not stated); flag → checkbox.
Child lists render as row cards with Add / Remove / Move up / Move down buttons, "Different for this team"
toggles for override fields (per spec §8.3), the objective row's param fields from `OBJECTIVE_TYPES`, a class
`<select>` from `BglConfig.classes` when restriction kind is `class`, team pickers listing current teams by
key or id. Modes are chips with an "All" button (ticks `MODE_ALL`) and a designed/works toggle per chip;
ticking modes calls `applyModeDefaults` and sets the returned fields, showing "Set by your modes: …" with an
Undo link; `mixed` fields show "Allowed in some modes". Tags are a chip input (suggestions come in phase 2).
The first credit row on a new game is pre-filled `{role:'original_author', mundane_id: uid, person_name: persona}`.
Changing team structure on a game **with no team rows** seeds rows via `seedTeams`; with rows it asks via
`orkConfirm` before replacing. Changing objective type uses `retypeParams` and, when `cleared > 0`, shows
"This clears N fields" inline with Undo. The summary strip recomputes with `summaryLine` on every input
(debounced 150 ms). Save: build the document (README §5.5: rows keep `id` or `key`), POST `create` or
`update` with `X-CSRF-Token`; on success replace keys with ids from `ids`, store `rev`, show "Saved" (and for
create, `history.replaceState` to `BattleGame/edit/{id}`); on `errors` mark each field by its key
(`core.title` → the title input; `teams.1.name` → the second team row's name) with `aria-invalid` and a
message, open its section and focus the first; on `stale` show an orkAlert with the server's message and a
Reload button. `beforeunload` warns when there are unsaved changes (the one allowed native prompt). No
`innerHTML` except the sanitized Markdown preview.

**`battlegame-view.js`**: fills `[data-md]` containers from `BglConfig.game.html` through `DOMPurify.sanitize`;
wires Delete (POST `delete`, then go to `BattleGame/index`) behind
`orkConfirm({title:'Delete this game?', body:'It will be removed from your games.', confirmLabel:'Delete', danger:true})`.

**Tests:**
- [ ] **Step 1:** `tests/js/bgl-core.summary.test.js`: loads `battlegame-core.js` with `require`, a catalogue
  fixture produced from PHP (`tests/fixtures/battlegames/catalog.json`, generated in Step 2), and asserts
  `deriveTotals` and `summaryLine` equal each case in `summary-lines.json` and `research-examples.json`, and
  `applyModeDefaults` equals the PHP results for the four mode-default cases (write those as a small fixture
  `tests/fixtures/battlegames/mode-defaults.json` `{modes, core, expected}` that `BattleGameCatalogTest` also
  reads, so both languages test the same table).
  `tests/js/bgl-core.form.test.js`: every `fieldVisible` row above (both sides), `retypeParams`
  (capture_flag → control_points keeps nothing typed differently, counts cleared; kill_count → kill_count
  identity), `seedTeams('two_team')` gives Team 1 and Team 2 with `size_mode: 'even'` and colours red, blue,
  `seedTeams('vip')` adds a Captain role per team, `newKey` uniqueness, and `FORM_SECTIONS` covers every
  `CORE_FIELDS` key exactly once (load the field list from `catalog.json`).
- [ ] **Step 2:** Generate `tests/fixtures/battlegames/catalog.json` with
  `php -r 'require "system/lib/ork3/class.BattleGameCatalog.php"; echo json_encode(BattleGameCatalog::forClient(), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);' > tests/fixtures/battlegames/catalog.json`
  and add `BattleGameCatalogTest::testClientFixtureCurrent` asserting the file equals a fresh encode (so a
  catalogue change without regenerating fails a test).
- [ ] **Step 3: Run** `npm run test:js`; expected failures; implement `battlegame-core.js`; run; expected pass.
- [ ] **Step 4:** Implement `battlegame-edit.js` and `battlegame-view.js`. `node --check` each file.
  `grep -nE "(^|[^a-zA-Z.])(alert|confirm|prompt)\(" orkui/template/default/script/battlegame-*.js` → nothing.
- [ ] **Step 5: Commit** `Battle games: form, read view and shared JS core with agreement tests`.

---

## Task 8: Browser spec and phase wrap-up

**Files:**
- Create: `tests/e2e/battle-game-library.spec.ts`
- Modify: `package.json` (`"test:e2e:battlegames": "playwright test tests/e2e/battle-game-library.spec.ts"`)

- [ ] **Step 1:** Write the spec (serial; read `tests/e2e/survey-roles.spec.ts` for the login helper and copy
  it; never sign in as `admin` in a browser). Phase 1 cases: `Dex_FF` opens the library from the user menu;
  saves a draft with a title alone; reopens it and sees the title; picks `capture_flag` in an objective row,
  sees "Captures to win", sets 3, saves, reloads, sees 3; the summary strip shows "(3 to win)"; a title
  `<script>window.__x=1</script>` and a rules Markdown `<img src=x onerror="window.__y=1">` save and render
  inert (`window.__x`, `window.__y` undefined; no `img` inside `.bgl-md`); another player (`Emily_BH`) opening
  `BattleGame/game/{id}` sees "Battle game not found."; delete asks via the themed dialog and removes the game
  from Mine; 390 px viewport: `document.documentElement.scrollWidth <= 390` on the form and game pages; dark
  theme toggled: the page renders (screenshot attached, no assertion on colours). Each test deletes what it
  creates.
- [ ] **Step 2:** It cannot run here (README §2.2). Check syntax by reading it once more; run
  `npx tsc --noEmit tests/e2e/battle-game-library.spec.ts --target es2020 --moduleResolution node --skipLibCheck`
  if `typescript` is installed (`ls node_modules/.bin/tsc`); otherwise skip and say so.
- [ ] **Step 3: Full checks** (README §9): unit suite, all `BattleGame*` integration files, `npm run test:js`,
  the grep checks, `git status` shows only intended files.
- [ ] **Step 4: Commit** `Battle games: phase 1 browser spec`.
- [ ] **Step 5: Push** `git push origin feature/battle-game-library` (that branch only; no pull request).

## Acceptance criteria

1. Migration applies twice cleanly; 16 tables exist. (Task 1 Step 3.)
2. A signed-in, non-suspended player creates a draft with a title alone, edits it with every section, and
   reloads to the same values. (`testCreateEveryListAndGetRoundTrip`, e2e.)
3. Objective rows show the parameters of their type, validate them, and survive a reload.
   (`testObjective*`, e2e.)
4. Mode chips pre-fill only unset switches, and say so. (`testModeDefaults*`, JS mode-defaults fixture.)
5. Two saves from the same loaded `rev` → the second is refused as stale and changes nothing. (`testUpdateStale`.)
6. Another player cannot read or change a private game, and hidden ≡ missing. (`testGetHiddenAndMissingIdentical`, e2e.)
7. Suspended or penalty-boxed owners cannot create or edit. (`testReadOnlyOwner`.)
8. 300 active / 30 per day limits enforced. (`testDailyLimit`, `testActiveLimit`.)
9. Summary line and totals agree between PHP and JS on every fixture, including at least 15 research games.
10. Every template echo is escaped; Markdown cannot inject script, images or `javascript:` links.
11. The nav shows "Battle Games"; `BGL_ENABLED = false` hides it and the pages say "not available".
12. Unit suite, phase integration files and `npm run test:js` all pass; e2e written, not run here.

## Risks

- **`startup.php` instantiation**: a constructor with required arguments or I/O breaks every page. Keep
  `__construct()` argument-free.
- **`Controller::view()`**: never name an action `view` (README D1).
- **ORM state after `HasAuthority`**: always `Clear()` (the helpers do).
- **Schema cache**: the running app caches schema in APCu; on the docker stack restart `ork3-php8-app` after
  applying the migration, or column lists go stale.
- **FULLTEXT on an empty table**: harmless now; phase 2 relies on `ft_text`.
- **Large form**: keep `battlegame-edit.js` organised by section builders; it will grow in phases 2, 5 and 6.
- **Fixture drift**: `catalog.json` is generated; `testClientFixtureCurrent` catches staleness.

## Spec deviations in this phase

README D1 (route `game`), D2 (widths), D3 (prose columns), D4 (`rev`), D5 (research additions), D8
(verbatim title), D9 (no 404 page), D16 (kill switch), D17 (CSRF only when signed in), D19 (preview cap).
Also: `get` returns HTML for all eight Markdown fields and variants (the spec's table lists setup, rules and
reeve only).
