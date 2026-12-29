-- ORK3 — Circle of Knights: backfill recent knights (run once at go-live, after 2026-11-28-knight-circle.sql)
-- =============================================================================
-- The Knighted lane shows everyone knighted in the past 6 months. On go-live the
-- candidate tables are empty, so this gives each of those knightings a real
-- Knighted candidacy. Only the candidacy for the order they were knighted in
-- moves: a new Knight of the Crown who is also a Master Rose stays in the
-- columns tracking them toward the Flame.
--
-- "Recent knight" = a live (non-revoked) knighthood award whose FIRST grant of
-- that order is within 6 months of the run date. Kingdom = the Circle kingdom of
-- the player's home park: the parent kingdom for a principality resident,
-- otherwise their own kingdom (matching include_principalities, the default).
--
--   1. An existing candidacy for the order they were knighted in  -> Knighted.
--   2. No candidacy for it                                         -> new Knighted
--      row, source 'knighted_auto', stage date = the knighting date.
--
-- Every change writes ork_knight_candidate_history with actor 0 (the system).
-- Idempotent: a second run changes nothing.

ALTER TABLE ork_knight_candidate
  MODIFY source ENUM('manual','suggested','master_auto','knighted_auto') NOT NULL DEFAULT 'manual';

DROP TEMPORARY TABLE IF EXISTS tmp_kc_recent;
CREATE TEMPORARY TABLE tmp_kc_recent AS
SELECT COALESCE(NULLIF(k.parent_kingdom_id, 0), k.kingdom_id) AS circle_kingdom_id,
       ma.mundane_id,
       COALESCE(al.award_id, ka.award_id)                      AS order_id,
       MIN(ma.awards_id)                                       AS awards_id,
       MIN(ma.date)                                            AS knighted_on
FROM ork_awards ma
JOIN ork_kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
LEFT JOIN ork_award al   ON al.award_id = ma.alias_award_id
JOIN ork_mundane m       ON m.mundane_id = ma.mundane_id
JOIN ork_kingdom k       ON k.kingdom_id = m.kingdom_id
WHERE COALESCE(al.award_id, ka.award_id) IN (17, 18, 19, 20, 245)
  AND (ma.revoked = 0 OR ma.revoked IS NULL)
GROUP BY circle_kingdom_id, ma.mundane_id, order_id
HAVING MIN(ma.date) >= CURDATE() - INTERVAL 6 MONTH;

-- 1. Existing candidacy for the knighted order -> Knighted.
INSERT INTO ork_knight_candidate_history (candidate_id, from_stage, to_stage, actor_id, comment, created_at)
SELECT c.candidate_id, c.stage, 'knighted', 0, 'Automatic: knighthood recorded (go-live backfill).', NOW()
FROM ork_knight_candidate c
JOIN tmp_kc_recent r ON r.circle_kingdom_id = c.kingdom_id AND r.mundane_id = c.mundane_id AND r.order_id = c.award_id
WHERE c.stage <> 'knighted';

UPDATE ork_knight_candidate c
JOIN tmp_kc_recent r ON r.circle_kingdom_id = c.kingdom_id AND r.mundane_id = c.mundane_id AND r.order_id = c.award_id
SET c.stage = 'knighted', c.knighted_awards_id = r.awards_id, c.stage_changed_at = NOW(), c.stage_changed_by = 0
WHERE c.stage <> 'knighted';

-- 2. No candidacy for the knighted order -> a new Knighted row.
INSERT IGNORE INTO ork_knight_candidate
  (kingdom_id, mundane_id, award_id, stage, source, sort_order, stage_changed_at, stage_changed_by, knighted_awards_id, created_by, created_at)
SELECT r.circle_kingdom_id, r.mundane_id, r.order_id, 'knighted', 'knighted_auto', 0,
       TIMESTAMP(r.knighted_on), 0, r.awards_id, 0, NOW()
FROM tmp_kc_recent r;

INSERT INTO ork_knight_candidate_history (candidate_id, from_stage, to_stage, actor_id, comment, created_at)
SELECT c.candidate_id, NULL, 'knighted', 0, 'Automatic: knighted recently; added by the go-live backfill.', NOW()
FROM ork_knight_candidate c
WHERE c.source = 'knighted_auto'
  AND NOT EXISTS (SELECT 1 FROM ork_knight_candidate_history h WHERE h.candidate_id = c.candidate_id);

DROP TEMPORARY TABLE IF EXISTS tmp_kc_recent;

-- After applying: restart the app container (APCu schema cache), e.g.
--   docker restart ork3-php8-app
