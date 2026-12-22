-- Battle Game Library, phase 9, CA-07: structured after-game feedback on a logged play. Reads ork_battlegame_play; never alters it.
-- Cuttable addition: nothing else reads this table. New table only; idempotent. After applying: docker restart ork3-php8-app.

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

-- To remove CA-07:
-- DROP TABLE IF EXISTS ork_battlegame_play_feedback;
