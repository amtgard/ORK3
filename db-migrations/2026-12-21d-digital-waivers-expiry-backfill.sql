-- waiver_expires from each waivered player's active row in their current kingdom
-- (NULL when that row never expires). Re-runnable: it recomputes the same value.
UPDATE ork_mundane m
   SET m.waiver_expires = (
         SELECT CASE WHEN SUM(w.expires_on IS NULL) > 0 THEN NULL ELSE MAX(w.expires_on) END
           FROM ork_waiver w
          WHERE w.mundane_id = m.mundane_id AND w.kingdom_id = m.kingdom_id AND w.status = 'active')
 WHERE m.waivered = 1 AND m.is_legend = 0
   AND EXISTS (SELECT 1 FROM ork_waiver w2
                WHERE w2.mundane_id = m.mundane_id AND w2.kingdom_id = m.kingdom_id AND w2.status = 'active');

-- Template id for provider rows recorded before round 2, from their intent.
UPDATE ork_waiver w
  JOIN ork_waiver_intent i ON i.intent_id = w.intent_id
   SET w.template_id = i.template_id
 WHERE w.template_id IS NULL AND i.template_id <> '';
