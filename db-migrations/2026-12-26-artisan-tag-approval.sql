-- Approval of artisan tags. Extends 2026-12-25-artisan-portfolio.sql, which
-- must be applied first.
--   * ork_award_photo_artisan.pending = 1 marks a tag put on another player on
--     a direct portfolio upload that they have not approved yet. Until then only
--     the photo's managers and that player (for a Legend, whoever may manage
--     them) see it. Tags on award and recommendation photos are never pending,
--     and existing tags stay approved (DEFAULT 0, no backfill).
-- DEPLOY ORDER: apply this BEFORE shipping the code, which reads the new
-- column. The old code ignores it, so applying early is safe.
-- Idempotent: ADD COLUMN IF NOT EXISTS; safe to re-run.
-- After applying, run `docker restart ork3-php8-app` to clear the APCu schema
-- cache, and refresh the PHPUnit sandbox with
-- `bin/ork-db deploy-sandbox --force-refresh --yes`.
ALTER TABLE ork_award_photo_artisan
  ADD COLUMN IF NOT EXISTS pending TINYINT NOT NULL DEFAULT 0 AFTER declined_at;
