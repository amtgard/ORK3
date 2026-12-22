-- Battle Game Library: an optional stage (1 to 12) on each objective, so a multi-stage quest can be
-- written, narrated and run in order ("First free the prisoner, then fetch the relic").
-- Idempotent: ADD COLUMN IF NOT EXISTS. NULL means the objective has no stage.
-- RUN IT BEFORE THE CODE DEPLOY, then reload php-fpm / restart the app container (yapo caches column lists in APCu for 24 hours).

ALTER TABLE ork_battlegame_objective
  ADD COLUMN IF NOT EXISTS stage TINYINT UNSIGNED NULL AFTER points;

-- To remove: ALTER TABLE ork_battlegame_objective DROP COLUMN IF EXISTS stage;
