-- Battle Game Library: a park may play the same game several times in one day (review head-reeve-10).
-- The play log kept one row per (game, park, day, logger) through the unique key uq_once, so a second round of the
-- same game that day could not be logged. The unique key goes; a plain index on the same columns (logger first, for
-- the double-tap guard in BattleGamePlay::log) takes its place. Undo already removes one play by its id.
-- Idempotent: DROP INDEX IF EXISTS / ADD INDEX IF NOT EXISTS, DDL only.
-- After applying: docker restart ork3-php8-app (reload php-fpm).

ALTER TABLE ork_battlegame_play
  DROP INDEX IF EXISTS uq_once,
  ADD INDEX IF NOT EXISTS idx_logger_day (logged_by, battlegame_id, park_id, played_on);

-- To restore one play per day (only after removing duplicate rows):
-- ALTER TABLE ork_battlegame_play DROP INDEX IF EXISTS idx_logger_day,
--   ADD UNIQUE KEY uq_once (battlegame_id, park_id, played_on, logged_by);
