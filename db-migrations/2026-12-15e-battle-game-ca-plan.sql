-- Battle Game Library, phase 9, CA-05: game-day plans (run sheets). Cuttable addition: nothing else reads these tables.
-- New tables only; idempotent. After applying: docker restart ork3-php8-app.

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

-- To remove CA-05:
-- DROP TABLE IF EXISTS ork_battlegame_plan_item;
-- DROP TABLE IF EXISTS ork_battlegame_plan;
