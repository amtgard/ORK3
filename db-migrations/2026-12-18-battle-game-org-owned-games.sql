-- Battle Game Library, phase 11: games kept by a park or a kingdom (owner decision on spec Q3).
-- owner_type + owner_id are the owner, as on ork_battlegame_field. owner_mundane_id keeps its name and now
-- means the author (who entered or copied the game). updated_by is who saved the content last.
-- Idempotent: ADD COLUMN / ADD INDEX IF NOT EXISTS, and the backfill only touches rows not yet backfilled.
-- RUN IT AGAIN AFTER THE CODE DEPLOY: games created by the old code in between have owner_id = 0.
-- After applying: docker restart ork3-php8-app (APCu schema cache).

ALTER TABLE ork_battlegame
  ADD COLUMN IF NOT EXISTS owner_type ENUM('player','park','kingdom') NOT NULL DEFAULT 'player' AFTER owner_mundane_id,
  ADD COLUMN IF NOT EXISTS owner_id INT NOT NULL DEFAULT 0 AFTER owner_type,
  ADD COLUMN IF NOT EXISTS updated_by INT NULL AFTER updated_at;

ALTER TABLE ork_battlegame ADD INDEX IF NOT EXISTS idx_owner_org (owner_type, owner_id, status, updated_at);

UPDATE ork_battlegame SET owner_id = owner_mundane_id WHERE owner_type = 'player' AND owner_id = 0;

-- To remove (read "Migration and rollback" in the phase 11 plan first: code older than phase 11 treats the
-- author as the owner, so org-owned games would go to their authors):
-- ALTER TABLE ork_battlegame DROP INDEX IF EXISTS idx_owner_org, DROP COLUMN IF EXISTS updated_by,
--   DROP COLUMN IF EXISTS owner_id, DROP COLUMN IF EXISTS owner_type;
