-- Battle Game Library, phase 8: the play log ("We played this").
-- Spec 14.4. Tied to attendance by (park_id, played_on), never by a foreign key; writes nothing to ork_attendance.
-- New table only; idempotent. After applying: docker restart ork3-php8-app.

CREATE TABLE IF NOT EXISTS ork_battlegame_play (
  play_id                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id            INT UNSIGNED NOT NULL,
  park_id                  INT NOT NULL,
  played_on                DATE NOT NULL,
  event_calendardetail_id  INT NOT NULL DEFAULT 0,
  player_count             SMALLINT UNSIGNED NULL,
  layout_id                INT UNSIGNED NULL,
  logged_by                INT NOT NULL,
  created_at               DATETIME NOT NULL,
  PRIMARY KEY (play_id),
  UNIQUE KEY uq_once (battlegame_id, park_id, played_on, logged_by),
  KEY idx_park (park_id, played_on),
  KEY idx_game (battlegame_id, played_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- To remove phase 8 (remove CA-07 first; it reads this table):
-- DROP TABLE IF EXISTS ork_battlegame_play;
