-- Award photos: up to four photos (a scroll, a token, a moment from court) on a
-- recommendation (added by its author) or on a granted award (added by the
-- recipient or by officers of the recipient's park). Exactly one of
-- recommendations_id / awards_id is non-zero. Files live in assets/award-photos/
-- (DIR_AWARD_PHOTO) under %06d-<token>.<ext> with 320 px (-s) and 640 px (-m)
-- renditions beside it. An award's rows go with it (AwardPhoto::deleteFor, called by
-- Player::RemoveAward); a dismissed recommendation keeps its rows.
-- Idempotent: CREATE TABLE IF NOT EXISTS; safe to re-run.
-- After applying, run `docker restart ork3-php8-app` to clear the APCu schema
-- cache, and refresh the PHPUnit sandbox with
-- `bin/ork-db deploy-sandbox --force-refresh --yes`.
CREATE TABLE IF NOT EXISTS ork_award_photo (
  award_photo_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  recommendations_id INT NOT NULL DEFAULT 0,
  awards_id          INT NOT NULL DEFAULT 0,
  ext                VARCHAR(4) NOT NULL,          -- 'jpg' | 'png'
  token              CHAR(16) NOT NULL,            -- random filename component
  width              SMALLINT UNSIGNED NOT NULL,
  height             SMALLINT UNSIGNED NOT NULL,
  caption            VARCHAR(140) NOT NULL DEFAULT '',
  created_by         INT NOT NULL,
  created_at         DATETIME NOT NULL,
  PRIMARY KEY (award_photo_id),
  KEY idx_rec (recommendations_id),
  KEY idx_award (awards_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
