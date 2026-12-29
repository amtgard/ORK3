-- Artisan tags and the Artisan Portfolio (Player/portfolio/{id}). Extends
-- 2026-12-14-award-photos.sql, which must be applied first.
--   * A photo now has a third kind of target: an artisan's own portfolio
--     (portfolio_mundane_id = that artisan, made_for_id = who the item was made
--     for, 0 = nobody named). Exactly one of recommendations_id / awards_id /
--     portfolio_mundane_id is non-zero.
--   * ork_award_photo_artisan tags who made the thing in the photo (max 6).
--     declined_at marks an artisan who removed their own tag: the row stays so
--     nobody else can tag them on that photo again. Existing photos stay
--     untagged (no backfill).
-- DEPLOY ORDER: apply this BEFORE shipping the code, which reads the new
-- columns and table. The old code ignores both, so applying early is safe.
-- Idempotent: ADD ... IF NOT EXISTS / CREATE TABLE IF NOT EXISTS; safe to re-run.
-- After applying, run `docker restart ork3-php8-app` to clear the APCu schema
-- cache, and refresh the PHPUnit sandbox with
-- `bin/ork-db deploy-sandbox --force-refresh --yes`.
ALTER TABLE ork_award_photo
  ADD COLUMN IF NOT EXISTS portfolio_mundane_id INT NOT NULL DEFAULT 0 AFTER awards_id,
  ADD COLUMN IF NOT EXISTS made_for_id INT NOT NULL DEFAULT 0 AFTER portfolio_mundane_id,
  ADD INDEX IF NOT EXISTS idx_portfolio (portfolio_mundane_id);

CREATE TABLE IF NOT EXISTS ork_award_photo_artisan (
  award_photo_id INT UNSIGNED NOT NULL,
  mundane_id     INT NOT NULL,
  tagged_by      INT NOT NULL,
  tagged_at      DATETIME NOT NULL,
  declined_at    DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (award_photo_id, mundane_id),
  KEY idx_mundane (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
