-- Supporting indexes for Arts & Sciences queries — 2026-06-20
--
-- DeleteCriterion runs `DELETE FROM ork_as_score WHERE criterion_id = ?`,
-- but ork_as_score only had indexes on entry_id and judge_id — never criterion_id.
-- That delete (fired whenever a competition's scoring criterion is removed) did a
-- full table scan of every score row. This index lets it seek directly.
--
-- Safe to run on live production: CREATE INDEX ... IF NOT EXISTS uses online DDL in
-- MariaDB 10.x+ and does not block reads or writes during build.

CREATE INDEX IF NOT EXISTS idx_as_score_criterion
    ON ork_as_score (criterion_id);
