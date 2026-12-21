-- One undated 'legacy' waiver row per player who is waivered today and has no
-- waiver row yet. Re-runnable: NOT EXISTS skips anyone already backfilled.
INSERT INTO ork_waiver (mundane_id, kingdom_id, park_id, source, status, confirm_method,
                        signed_at, expires_on, created_by, created_at, updated_at)
SELECT m.mundane_id, m.kingdom_id, m.park_id, 'legacy', 'active', 'legacy', NULL, NULL, 0, NOW(), NOW()
  FROM ork_mundane m
 WHERE m.waivered = 1
   AND NOT EXISTS (SELECT 1 FROM ork_waiver w WHERE w.mundane_id = m.mundane_id);
