-- IMP: who took a photo, as a link rather than only as credit text.
--
-- ork_imp_photo.photographer_url   the photographer's own page ('' = not known).
--     photographer_credit is free text and the same person can be typed several
--     ways, so it can't gather one photographer's photos. This can. When the
--     uploader took the photo (photographer_is_uploader = 1) the photographer is
--     the player in uploader_id, and this stays ''.
--     Only the default photos set it so far (bin/imp-load-defaults.php).
--
-- Idempotent: ADD COLUMN / ADD INDEX IF NOT EXISTS. DDL only, no data. Safe to
-- re-run. Run after 2026-12-07-imp-foundation.sql.

ALTER TABLE ork_imp_photo
  ADD COLUMN IF NOT EXISTS photographer_url VARCHAR(190) NOT NULL DEFAULT '' AFTER photographer_credit,
  ADD INDEX IF NOT EXISTS idx_imp_photo_photographer (photographer_url);
