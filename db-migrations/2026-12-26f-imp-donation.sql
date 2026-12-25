-- IMP: photos donated by players, and players tagged in photos.
--
-- ork_imp_photo.status    gains 'pending': a donated photo nobody on the group's
--                         team has accepted yet. Only the donor and the group's
--                         managers can see it; no Marketing tool offers it.
-- ork_imp_donation        one row per donated photo: what the donor said about
--                         its event, and what the team decided. The donor is the
--                         photo's uploader_id. A declined or withdrawn photo is
--                         'removed' in ork_imp_photo and its files are deleted.
-- ork_imp_photo_player    players tagged in a photo. 'untagged' = the player
--                         took their own name off; the row stays, so nobody can
--                         put it back.
--
-- Person columns are named so ImpAccess::mergePlayer() moves them on a player merge.
--
-- Idempotent: MODIFY to the same definition, CREATE TABLE IF NOT EXISTS. DDL
-- only, no data. Safe to re-run. Run after 2026-12-07-imp-foundation.sql.

ALTER TABLE ork_imp_photo
  MODIFY COLUMN status ENUM('active','hidden','removed','pending') NOT NULL DEFAULT 'active';

CREATE TABLE IF NOT EXISTS ork_imp_donation (
  imp_photo_id            INT NOT NULL,
  status                  ENUM('pending','accepted','declined','withdrawn') NOT NULL DEFAULT 'pending',
  event_id                INT NOT NULL DEFAULT 0,
  event_calendardetail_id INT NOT NULL DEFAULT 0,
  submitted_at            DATETIME NOT NULL,
  decided_by              INT NOT NULL DEFAULT 0,
  decided_at              DATETIME NULL,
  reason                  VARCHAR(24) NOT NULL DEFAULT '',
  note                    VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (imp_photo_id),
  KEY idx_imp_donation_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_photo_player (
  imp_photo_id INT NOT NULL,
  mundane_id   INT NOT NULL,
  status       ENUM('tagged','untagged') NOT NULL DEFAULT 'tagged',
  tagged_by    INT NOT NULL,
  tagged_at    DATETIME NOT NULL,
  PRIMARY KEY (imp_photo_id, mundane_id),
  KEY idx_imp_photo_player_mundane (mundane_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
