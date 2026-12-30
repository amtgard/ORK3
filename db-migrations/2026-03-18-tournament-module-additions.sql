-- Tournament module Phase 3 additions
-- Adds seed/eliminated/bracket_side to participants, bracket_side to matches,
-- and status to brackets and tournaments.

ALTER TABLE ork_participant ADD COLUMN IF NOT EXISTS seed        INT          NOT NULL DEFAULT 0   AFTER kingdom_id;
ALTER TABLE ork_participant ADD COLUMN IF NOT EXISTS eliminated  TINYINT      NOT NULL DEFAULT 0   AFTER seed;
ALTER TABLE ork_participant ADD COLUMN IF NOT EXISTS bracket_side ENUM('winners','losers','') NOT NULL DEFAULT '' AFTER eliminated;

ALTER TABLE ork_match       ADD COLUMN IF NOT EXISTS bracket_side ENUM('winners','losers','grand-final','') NOT NULL DEFAULT '' AFTER score;

ALTER TABLE ork_bracket     ADD COLUMN IF NOT EXISTS status ENUM('setup','active','complete') NOT NULL DEFAULT 'setup' AFTER seeding;

ALTER TABLE ork_tournament  ADD COLUMN IF NOT EXISTS status ENUM('setup','active','complete') NOT NULL DEFAULT 'setup' AFTER url;

-- Fix: result column must allow NULL so unplayed matches don't default to '1-wins'
--
-- RE-RUN SAFETY: 2026-05-19-match-result-forfeit-disqualified-enum.sql later widens this
-- same enum with 'forfeit' and 'disqualified'. Re-applying the narrower MODIFY below after
-- that would silently turn every 'forfeit' / 'disqualified' result into '' (sql_mode off).
-- The MODIFY's only job is to make the legacy NOT NULL column nullable, so it runs only
-- while the column is still NOT NULL (the master/legacy shape). Once nullable, it is a no-op.
SET @result_not_null := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'ork_match'
    AND column_name = 'result'
    AND IS_NULLABLE = 'NO'
);
SET @sql := IF(@result_not_null > 0,
  'ALTER TABLE ork_match MODIFY result ENUM(''1-wins'',''2-wins'',''tie'',''1-forfeits'',''2-forfeits'',''1-is-disqualified'',''2-is-disqualified'',''1-is-bye'',''2-is-bye'',''score'') NULL DEFAULT NULL',
  'SELECT ''ork_match.result already nullable; skipping the legacy MODIFY'' AS note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
