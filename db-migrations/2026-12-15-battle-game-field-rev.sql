-- Battle Game Library, phase 5 review fix I1: a revision counter on field bases.
-- The stale check on a drawing save compares the posted rev with this column under SELECT ... FOR UPDATE;
-- every drawing save adds 1. (current_version only moves when a pinned version is replaced, so it cannot
-- detect two managers overwriting the same unpinned version.) Idempotent.
-- After applying: docker restart ork3-php8-app (APCu schema cache).

ALTER TABLE ork_battlegame_field ADD COLUMN IF NOT EXISTS rev INT UNSIGNED NOT NULL DEFAULT 1 AFTER current_version;

-- To remove: ALTER TABLE ork_battlegame_field DROP COLUMN IF EXISTS rev;
