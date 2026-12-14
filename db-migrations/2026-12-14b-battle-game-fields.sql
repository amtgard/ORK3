-- Battle Game Library, phase 5: field bases, their drawing versions and site rules.
-- Spec: docs/superpowers/specs/2026-12-14-battle-game-library-design.md 7.1, 7.3, 12.2.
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
  hold_level        VARCHAR(8) NULL,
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
