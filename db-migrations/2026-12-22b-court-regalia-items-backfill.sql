-- ORK3 — Court regalia, piece by piece: data backfill
-- =============================================================================
-- Released Court Planner regalia (ork_court_award.regalia_maker_id and
-- regalia_status) becomes one unnamed 'other' item per line. Nothing is
-- guessed about which piece it was. Piece names are never looked at, so a
-- re-run never touches an open job.
--
-- DEPLOY ORDER:
--   1. 2026-12-02-regalia-preferences.sql
--   2. 2026-12-22-court-regalia-items.sql
--   3. 2026-12-22b-court-regalia-items-backfill.sql   (this file)
--   4. The code
--   5. 2026-12-22b-court-regalia-items-backfill.sql again, to pick up edits
--      the old code made during the deploy
--
-- Idempotent: safe to re-run.

-- 1. A line that old code edited after an earlier run. With exactly one item,
--    new code keeps item and columns equal, so a difference is old code's edit.
UPDATE ork_court_regalia_item i
JOIN ork_court_award ca ON ca.court_award_id = i.court_award_id
JOIN (SELECT court_award_id FROM ork_court_regalia_item
      GROUP BY court_award_id HAVING COUNT(*) = 1) one ON one.court_award_id = i.court_award_id
SET i.maker_id = IFNULL(ca.regalia_maker_id, 0), i.status = ca.regalia_status
WHERE i.maker_id <> IFNULL(ca.regalia_maker_id, 0) OR i.status <> ca.regalia_status;

-- 2. Released lines that say anything about regalia become one unnamed item.
INSERT INTO ork_court_regalia_item (court_award_id, piece, maker_id, status, sort_order)
SELECT ca.court_award_id, 'other', IFNULL(ca.regalia_maker_id, 0), ca.regalia_status, 1
FROM ork_court_award ca
LEFT JOIN ork_court_regalia_item i ON i.court_award_id = ca.court_award_id
WHERE i.item_id IS NULL
  AND (IFNULL(ca.regalia_maker_id, 0) > 0 OR ca.regalia_status IN (1, 2, 4));
