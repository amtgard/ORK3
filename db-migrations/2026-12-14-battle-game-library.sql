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
