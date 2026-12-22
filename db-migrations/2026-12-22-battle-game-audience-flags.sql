-- Battle Game Library: "Best for" becomes two yes/no questions (review game-wright-09).
-- The single audience choice could not say "good for newcomers AND youth". Two nullable flags replace it:
--   newcomer_ok  1 = suits newcomers, 0 = not for newcomers, NULL = not stated
--   youth_ok     1 = suits youth,     0 = not for youth,     NULL = not stated
-- The library's "Suitable for newcomers" and "Suitable for youth" switches read these flags.
-- Idempotent: ADD COLUMN IF NOT EXISTS, and the backfill only fills flags that are still NULL from the old audience
-- value (a no-op on an empty table). The old audience column stays in place (the code no longer reads or writes it).
-- RUN IT BEFORE THE CODE DEPLOY, then reload php-fpm / restart the app container (yapo caches column lists in APCu for 24 hours).

ALTER TABLE ork_battlegame
  ADD COLUMN IF NOT EXISTS newcomer_ok TINYINT(1) NULL AFTER audience,
  ADD COLUMN IF NOT EXISTS youth_ok TINYINT(1) NULL AFTER newcomer_ok;

-- Old value => flags: newcomer, all_ages, teaching suit newcomers; youth, all_ages suit youth;
-- veteran and competitive are not for newcomers. Everything else stays not stated.
UPDATE ork_battlegame
   SET newcomer_ok = CASE WHEN audience IN ('newcomer', 'all_ages', 'teaching') THEN 1 ELSE 0 END
 WHERE newcomer_ok IS NULL AND audience IN ('newcomer', 'all_ages', 'teaching', 'veteran', 'competitive');

UPDATE ork_battlegame
   SET youth_ok = 1
 WHERE youth_ok IS NULL AND audience IN ('youth', 'all_ages');

-- To remove: ALTER TABLE ork_battlegame DROP COLUMN IF EXISTS youth_ok, DROP COLUMN IF EXISTS newcomer_ok;
