-- ORK3 — Court regalia, piece by piece: structure
-- =============================================================================
-- Each Court Planner award line can list several pieces of regalia, each with
-- its own maker and status (ork_court_regalia_item). Maker access moves from
-- garments to pieces, and the profile gains confirm/check dates and reminder
-- settings.
--
--   ork_court_regalia_item  one piece on a court_award line. status uses
--                           ork_court_award.regalia_status' values; piece
--                           'other' with no label reads "Regalia".
--   ork_regalia_assignment  `garment` becomes `piece`; item_id 0 is a manual
--                           job given from the player's sheet.
--   ork_regalia_court_piece dropped: it existed only in development.
--
-- DEPLOY ORDER:
--   1. 2026-12-02-regalia-preferences.sql
--   2. 2026-12-22-court-regalia-items.sql            (this file)
--   3. 2026-12-22b-court-regalia-items-backfill.sql
--   4. The code
--   5. 2026-12-22b-court-regalia-items-backfill.sql again
--
-- Idempotent: safe to re-run.

CREATE TABLE IF NOT EXISTS ork_court_regalia_item (
  item_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  court_award_id INT UNSIGNED NOT NULL,
  piece          VARCHAR(32) NOT NULL,
  label          VARCHAR(60) NOT NULL DEFAULT '',
  maker_id       INT UNSIGNED NOT NULL DEFAULT 0,
  status         TINYINT NOT NULL DEFAULT 0,
  notes          VARCHAR(500) NOT NULL DEFAULT '',
  sort_order     INT NOT NULL DEFAULT 0,
  created_by     INT UNSIGNED NOT NULL DEFAULT 0,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (item_id),
  KEY idx_court_regalia_item_line (court_award_id, sort_order),
  KEY idx_court_regalia_item_maker (maker_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE ork_regalia_assignment
  DROP COLUMN IF EXISTS garment,
  ADD COLUMN IF NOT EXISTS piece    VARCHAR(32) NOT NULL DEFAULT '' AFTER maker_id,
  ADD COLUMN IF NOT EXISTS item_id  INT UNSIGNED NOT NULL DEFAULT 0 AFTER court_award_id,
  ADD COLUMN IF NOT EXISTS label    VARCHAR(60) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS note     VARCHAR(500) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS seen_at  DATETIME NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS asked_at DATETIME NULL DEFAULT NULL,
  ADD INDEX IF NOT EXISTS idx_regalia_assignment_item (item_id);
-- Only pre-release rows have no piece. New code never writes ''.
DELETE FROM ork_regalia_assignment WHERE piece = '';

ALTER TABLE ork_regalia_value
  ADD COLUMN IF NOT EXISTS confirmed  TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS checked_at DATETIME NULL DEFAULT NULL;

ALTER TABLE ork_regalia_profile
  ADD COLUMN IF NOT EXISTS no_reminders      TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS card_hidden_until DATE NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS ork_regalia_reminder (
  reminder_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kingdom_id  INT UNSIGNED NOT NULL DEFAULT 0,
  park_id     INT UNSIGNED NOT NULL DEFAULT 0,
  sent_by     INT UNSIGNED NOT NULL,
  sent_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  recipients  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (reminder_id),
  KEY idx_regalia_reminder_org (kingdom_id, park_id, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS ork_regalia_court_piece;
