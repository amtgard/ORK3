-- Backfill for #39: relabel tiebreaker matches that were silently stored with an
-- empty bracket_side before the enum carried the tiebreaker values.
--
-- Runs AFTER 2026-04-06-bracket-side-tiebreaker-enum.sql (adds 'tiebreaker-3rd') and
-- 2026-05-19-bracket-side-rr-tiebreaker-enum.sql (adds 'tiebreaker'), so both target
-- values are valid enum members here.
--
-- WHICH ROWS: only tiebreakers the tournament module wrote while the enum lacked the value.
-- Every module insert_match() call passes bracket_side explicitly and every non-tiebreaker
-- path passes a non-empty value ('winners' by default, or 'losers' / 'grand-final'). Those
-- buggy tiebreakers were the only module rows ever left at ''.
--
-- But '' is ALSO what every LEGACY match gets: ork_match.bracket_side did not exist before
-- 2026-03-18-tournament-module-additions.sql, which added it with DEFAULT ''. Production has
-- years of legacy elimination and round-robin matches, all ''. An unscoped
-- "bracket_side = '' -> tiebreaker" rewrite would relabel every one of them.
--
-- SIGNAL used to tell them apart (both conditions must hold):
--   1. the bracket contains at least one match with bracket_side IN
--      ('winners','losers','grand-final'), i.e. the module built that bracket's matches.
--      Legacy brackets never have one: the legacy code had no such column to write.
--   2. the '' match was created AFTER the bracket's first module match (higher match_id;
--      match_id is AUTO_INCREMENT). A tiebreaker is created after the matches it breaks the
--      tie of, while a legacy '' match predates any module match in the same bracket.
-- On production (the module never ran there) condition 1 matches no bracket, so this file
-- changes nothing. It only repairs dev/staging databases that ran the module before the
-- enum carried the tiebreaker values.
--
-- Which value: by the parent bracket's method (the only two tiebreaker kinds the module has):
--   single / double        -> 3rd-place tiebreaker ('tiebreaker-3rd')
--   round-robin / swiss    -> first-place tiebreaker ('tiebreaker'; the module's RR tiebreak
--                             path serves swiss too)
-- Idempotent: once relabeled there are no qualifying bracket_side='' rows left to match.
--
-- SELF-GUARD (#45): do NOT rely on filename lexical order to ensure the enum-MODIFY
-- migrations ran first. If a re-apply or partial replay runs these UPDATEs while the
-- target enum member is not yet valid, sql_mode-off would silently store '' back again.
-- Gate each UPDATE on its specific enum member actually being present in the column.
SET @has_tb3 := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'ork_match'
    AND column_name = 'bracket_side'
    AND COLUMN_TYPE LIKE "%'tiebreaker-3rd'%"
);
SET @has_tb := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'ork_match'
    AND column_name = 'bracket_side'
    AND COLUMN_TYPE LIKE "%'tiebreaker'%"
);

SET @sql := IF(@has_tb3 > 0,
  'UPDATE ork_match m
     JOIN ork_bracket b ON b.bracket_id = m.bracket_id
     JOIN (SELECT bracket_id, MIN(match_id) AS first_module_match
             FROM ork_match
            WHERE bracket_side IN (''winners'', ''losers'', ''grand-final'')
            GROUP BY bracket_id) mod_b ON mod_b.bracket_id = m.bracket_id
     SET m.bracket_side = ''tiebreaker-3rd''
     WHERE m.bracket_side = '''' AND m.match_id > mod_b.first_module_match
       AND b.method IN (''single'', ''double'')',
  'SELECT ''skip: tiebreaker-3rd enum member not present yet'' AS note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_tb > 0,
  'UPDATE ork_match m
     JOIN ork_bracket b ON b.bracket_id = m.bracket_id
     JOIN (SELECT bracket_id, MIN(match_id) AS first_module_match
             FROM ork_match
            WHERE bracket_side IN (''winners'', ''losers'', ''grand-final'')
            GROUP BY bracket_id) mod_b ON mod_b.bracket_id = m.bracket_id
     SET m.bracket_side = ''tiebreaker''
     WHERE m.bracket_side = '''' AND m.match_id > mod_b.first_module_match
       AND b.method IN (''round-robin'', ''swiss'')',
  'SELECT ''skip: tiebreaker enum member not present yet'' AS note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
