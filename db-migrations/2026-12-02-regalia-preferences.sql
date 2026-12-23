-- ORK3 — Regalia Preferences
-- =============================================================================
-- Players keep a measurement and style profile that regalia makers draw on.
-- The field catalog lives in code (system/lib/ork3/class.RegaliaCatalog.php).
--
-- ork_regalia_profile: one row per player.
--   silhouette  tapered, straight, curved or full; changes only the drawing
--   unit        'in' or 'cm', for the whole profile
-- ork_regalia_value: one row per (player, field key).
--   length_cm   measurements, in centimetres
--   text_value  text and choice fields
-- ork_regalia_maker: makers the player picked.
-- ork_regalia_coordinator: a kingdom's (or principality's) regalia coordinators.
-- ork_regalia_assignment: (recipient, maker, garment), optionally for a court
--   award. Ended rows are kept with who and why, and outlive their court award,
--   so there is no foreign key; court_award_id 0 means none.
-- ork_regalia_court_piece: the garments ticked on a court award, kept apart from
--   assignments so the planner still shows them after access ends.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS; safe to re-run.
--
-- DEPLOY ORDER: run this migration BEFORE deploying the code. Code without
-- these tables refuses to convert a player to a Legend and refuses player
-- merges (both move or end regalia rows and roll back when they cannot), and
-- the Regalia pages, the Court Planner's regalia pieces and its regalia maker
-- changes do not work until it runs.

CREATE TABLE IF NOT EXISTS ork_regalia_profile (
  mundane_id INT NOT NULL,
  silhouette VARCHAR(16) NOT NULL DEFAULT 'straight',
  unit       VARCHAR(2) NOT NULL DEFAULT 'in',
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_regalia_value (
  mundane_id INT NOT NULL,
  field_key  VARCHAR(40) NOT NULL,
  length_cm  DECIMAL(10,5) NULL DEFAULT NULL,
  text_value VARCHAR(500) NULL DEFAULT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (mundane_id, field_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_regalia_maker (
  mundane_id INT NOT NULL,
  maker_id   INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (mundane_id, maker_id),
  KEY idx_regalia_maker_maker (maker_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_regalia_coordinator (
  kingdom_id   INT NOT NULL,
  mundane_id   INT NOT NULL,
  appointed_by INT NOT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (kingdom_id, mundane_id),
  KEY idx_regalia_coordinator_mundane (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_regalia_assignment (
  assignment_id  INT NOT NULL AUTO_INCREMENT,
  mundane_id     INT NOT NULL,
  maker_id       INT NOT NULL,
  garment        VARCHAR(16) NOT NULL,
  court_award_id INT NOT NULL DEFAULT 0,
  created_by     INT NOT NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at     DATETIME NOT NULL,
  ended_at       DATETIME NULL DEFAULT NULL,
  ended_by       INT NOT NULL DEFAULT 0,
  end_reason     VARCHAR(16) NOT NULL DEFAULT '',
  PRIMARY KEY (assignment_id),
  KEY idx_regalia_assignment_mundane (mundane_id),
  KEY idx_regalia_assignment_maker (maker_id),
  KEY idx_regalia_assignment_court_award (court_award_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_regalia_court_piece (
  court_award_id INT NOT NULL,
  garment        VARCHAR(16) NOT NULL,
  PRIMARY KEY (court_award_id, garment)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
