-- Survey: shareable preview link.
-- Purpose:
--   * ork_survey.preview_token — 32 random hex characters, set while a manager
--     has the survey's preview link turned on. Whoever is logged in and has
--     the link (Survey/preview/{token}) may look through the survey, drafts
--     included, without being able to edit it, save anything or see results.
--     NULL (the default) means there is no preview link. Clones never copy it.
-- DDL only, no data. Idempotent: ADD COLUMN / ADD UNIQUE KEY IF NOT EXISTS;
-- safe to re-run. After applying, run `docker restart ork3-php8-app` to clear
-- the APCu schema cache.

ALTER TABLE ork_survey
  ADD COLUMN IF NOT EXISTS preview_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER slug,
  ADD UNIQUE KEY IF NOT EXISTS uq_preview_token (preview_token);
