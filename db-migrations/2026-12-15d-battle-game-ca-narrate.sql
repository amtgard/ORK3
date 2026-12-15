-- Battle Game Library, phase 9, CA-02: the author's own replacement for the automatic rules summary, and teaching tips.
-- Cuttable addition: nothing else reads this table. New table only; idempotent. After applying: docker restart ork3-php8-app.

CREATE TABLE IF NOT EXISTS ork_battlegame_pitch (
  battlegame_id  INT UNSIGNED NOT NULL,
  pitch_md       TEXT NULL,
  teach_md       TEXT NULL,
  updated_by     INT NOT NULL,
  updated_at     DATETIME NOT NULL,
  PRIMARY KEY (battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- To remove CA-02:
-- DROP TABLE IF EXISTS ork_battlegame_pitch;
