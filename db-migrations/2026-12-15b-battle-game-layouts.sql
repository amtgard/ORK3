-- Battle Game Library, phase 6: game layouts on field bases, and the per-game site-rule roll-up.
-- Spec 7.2, 7.3, 12.3, 12.4. New tables only; idempotent.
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
