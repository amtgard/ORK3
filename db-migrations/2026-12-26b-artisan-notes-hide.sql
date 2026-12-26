-- Contribution notes and hiding portfolio items. Extends
-- 2026-12-26-artisan-tag-approval.sql, which must be applied first.
--   * ork_award_photo_artisan.note: what that artisan did ("helmet"), '' when
--     nothing was said. The code caps it at 60 characters; the column is 240
--     wide because a latin1 connection (the app names no charset) counts each
--     UTF-8 byte as a character.
--   * ork_award_photo_artisan.hidden = 1: the artisan keeps this item out of
--     their own portfolio. Their credit on the photo is unchanged.
--   * ork_award_photo.caption is widened from 140 to 560 for the same reason: a
--     long caption in accented or non-Latin letters was cut mid-character. The
--     code still caps captions at 140 characters.
--   Existing tags get no note and stay shown (no backfill).
-- DEPLOY ORDER: apply this BEFORE shipping the code, which reads the new
-- columns. The old code ignores them, so applying early is safe.
-- Idempotent: ADD COLUMN IF NOT EXISTS and a fixed MODIFY; safe to re-run.
-- After applying, run `docker restart ork3-php8-app` to clear the APCu schema
-- cache, and refresh the PHPUnit sandbox with
-- `bin/ork-db deploy-sandbox --force-refresh --yes`.
ALTER TABLE ork_award_photo_artisan
  ADD COLUMN IF NOT EXISTS note VARCHAR(240) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' AFTER pending,
  ADD COLUMN IF NOT EXISTS hidden TINYINT NOT NULL DEFAULT 0 AFTER note;

ALTER TABLE ork_award_photo
  MODIFY COLUMN caption VARCHAR(560) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '';
