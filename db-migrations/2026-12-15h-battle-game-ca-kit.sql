-- Battle Game Library, phase 9, CA-09: a park's shared prop inventory ("what we have at the park").
-- Cuttable addition: nothing else reads this table. New table only; idempotent. After applying: docker restart ork3-php8-app.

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

-- To remove CA-09:
-- DROP TABLE IF EXISTS ork_battlegame_park_kit;
