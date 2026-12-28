-- ORK3 — IMP photo albums
-- =============================================================================
-- ork_imp_album        a named set of photos in one scope's library, usually one
--                      event. event_id / event_calendardetail_id tie it to an ORK
--                      event and the one occurrence of it (0, 0 = no event).
--                      album_date is the occurrence's day ('1000-01-01' = none).
-- ork_imp_album_photo  photo -> album; a photo is in at most one album, and only
--                      in an album of the scope that owns the photo.
--
-- Scope tuple is (kingdom_id, park_id): Amtgard = (0,0), kingdom or principality
-- = (k,0), park = (k,p). A park move re-homes its albums with its photos
-- (ImpAccess::onParkTransferred).
--
-- Idempotent: CREATE TABLE IF NOT EXISTS. DDL only, no data. Safe to re-run.

CREATE TABLE IF NOT EXISTS ork_imp_album (
  imp_album_id            INT NOT NULL AUTO_INCREMENT,
  kingdom_id              INT NOT NULL DEFAULT 0,
  park_id                 INT NOT NULL DEFAULT 0,
  name                    VARCHAR(120) NOT NULL,
  event_id                INT NOT NULL DEFAULT 0,
  event_calendardetail_id INT NOT NULL DEFAULT 0,
  album_date              DATE NOT NULL DEFAULT '1000-01-01',
  created_by              INT NOT NULL,
  created_at              DATETIME NOT NULL,
  updated_at              DATETIME NOT NULL,
  PRIMARY KEY (imp_album_id),
  KEY idx_imp_album_scope (kingdom_id, park_id),
  KEY idx_imp_album_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_album_photo (
  imp_photo_id  INT NOT NULL,
  imp_album_id  INT NOT NULL,
  added_by      INT NOT NULL,
  added_at      DATETIME NOT NULL,
  PRIMARY KEY (imp_photo_id),
  KEY idx_imp_album_photo_album (imp_album_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
