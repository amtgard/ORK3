-- Add 'tiebreaker-3rd' to bracket_side enum on ork_match
-- Without this, CreateTiebreakerMatch silently stores empty string (sql_mode is off)
-- DEFAULT stays '' (not 'winners'): insert_match() always sets bracket_side explicitly,
-- so a 'winners' default would silently mislabel any future non-elimination insert that
-- forgot to pass it. '' is the safe "unset" sentinel matching the original schema.
--
-- RE-RUN SAFETY: 2026-05-19-bracket-side-rr-tiebreaker-enum.sql later adds 'tiebreaker'.
-- Re-applying this narrower MODIFY after that would silently turn every 'tiebreaker' row
-- into '' (sql_mode off). So the MODIFY only runs while 'tiebreaker-3rd' is not yet a
-- member; on any re-run it is a no-op.
SET @has_tb3 := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'ork_match'
    AND column_name = 'bracket_side'
    AND COLUMN_TYPE LIKE "%'tiebreaker-3rd'%"
);
SET @sql := IF(@has_tb3 = 0,
  'ALTER TABLE ork_match MODIFY COLUMN bracket_side ENUM(''winners'',''losers'',''grand-final'',''tiebreaker-3rd'','''') NOT NULL DEFAULT ''''',
  'SELECT ''bracket_side already carries tiebreaker-3rd; skipping'' AS note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Fix any existing tiebreaker matches that were silently stored with empty bracket_side.
-- They are identifiable as matches whose round = max winners round, but whose participant pair
-- matches two semifinal losers rather than the final's participants.
-- However, the safest generic fix: if a bracket has status = 'complete' AND a match at
-- max_round with empty bracket_side that is NOT the final (not match 1 at max_round in single-elim),
-- it's likely a tiebreaker. But that heuristic is fragile.
-- Instead, just note: after running this migration, if tiebreaker matches already exist with
-- wrong bracket_side, they need manual correction or re-creation.
-- (2026-07-14-backfill-tiebreaker-bracket-side.sql now does that correction, scoped to
-- brackets the tournament module built.)
