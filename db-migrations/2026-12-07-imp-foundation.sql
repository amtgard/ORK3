-- ORK3 — IMP (Integrated Marketing Platform) foundation: stock photo library
-- =============================================================================
-- A shared library of photos a kingdom, park or Amtgard as a whole can use in
-- posts. Every photo is under the Amtgard Media Release (release_version, e.g.
-- 'amr-1.0'); release_version and credit_required never change after upload.
-- Originals live on disk under assets/imp/ (named by file_key) and are served
-- only through Imp/file with access checks — nginx denies the folder outright.
--
-- Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
-- principality = (k,0), park = (k,p).
--
-- ork_imp_photo       one row per photo; owner scope, uploader, release terms,
--                     photographer credit, focal point, size, status
-- ork_imp_tag         the tag vocabulary (50 seeded below; admins add more)
-- ork_imp_photo_tag   photo <-> tag
-- ork_imp_share       a request to share a photo into another kingdom's library
--                     (target_kingdom_id 0 = Amtgard), pending/approved/rejected
-- ork_imp_takedown    takedown requests (and direct removals) with their outcome
-- ork_imp_member      who may use IMP in a scope beyond its managers; role is an
--                     ENUM left open so a future 'uploader' needs no new table
-- ork_imp_enabled     a row present means IMP is on for that kingdom (0 = Amtgard)
--
-- Idempotent: CREATE TABLE IF NOT EXISTS; ADD COLUMN IF NOT EXISTS; INSERT IGNORE seeds.
-- Safe to re-run.

CREATE TABLE IF NOT EXISTS ork_imp_photo (
  imp_photo_id             INT NOT NULL AUTO_INCREMENT,
  owner_kingdom_id         INT NOT NULL DEFAULT 0,
  owner_park_id            INT NOT NULL DEFAULT 0,
  uploader_id              INT NOT NULL,
  title                    VARCHAR(120) NOT NULL,
  description              TEXT NOT NULL,
  release_version          VARCHAR(20) NOT NULL,
  credit_required          TINYINT(1) NOT NULL,
  photographer_is_uploader TINYINT(1) NOT NULL,
  photographer_credit      VARCHAR(120) NOT NULL,
  attested_at              DATETIME NOT NULL,
  focal_x                  DECIMAL(5,4) NOT NULL DEFAULT 0.5,
  focal_y                  DECIMAL(5,4) NOT NULL DEFAULT 0.5,
  width                    INT NOT NULL,
  height                   INT NOT NULL,
  file_key                 CHAR(32) NOT NULL,
  status                   ENUM('active','hidden','removed') NOT NULL DEFAULT 'active',
  created_at               DATETIME NOT NULL,
  updated_at               DATETIME NOT NULL,
  PRIMARY KEY (imp_photo_id),
  UNIQUE KEY uq_imp_photo_file_key (file_key),
  KEY idx_imp_photo_owner (owner_kingdom_id, owner_park_id, status),
  KEY idx_imp_photo_uploader (uploader_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_tag (
  imp_tag_id  INT NOT NULL AUTO_INCREMENT,
  name        VARCHAR(40) NOT NULL,
  created_by  INT NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (imp_tag_id),
  UNIQUE KEY uq_imp_tag_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_photo_tag (
  imp_photo_id INT NOT NULL,
  imp_tag_id   INT NOT NULL,
  PRIMARY KEY (imp_photo_id, imp_tag_id),
  KEY idx_imp_photo_tag_tag (imp_tag_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_share (
  imp_share_id      INT NOT NULL AUTO_INCREMENT,
  imp_photo_id      INT NOT NULL,
  target_kingdom_id INT NOT NULL,
  status            ENUM('pending','approved','rejected') NOT NULL,
  requested_by      INT NOT NULL,
  requested_at      DATETIME NOT NULL,
  decided_by        INT NOT NULL DEFAULT 0,
  decided_at        DATETIME NULL,
  reason            VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (imp_share_id),
  KEY idx_imp_share_target (target_kingdom_id, status),
  KEY idx_imp_share_photo (imp_photo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_takedown (
  imp_takedown_id INT NOT NULL AUTO_INCREMENT,
  imp_photo_id    INT NOT NULL,
  kind            ENUM('request','direct') NOT NULL,
  reason          ENUM('no_consent','photographer','minor','inappropriate','other') NOT NULL,
  details         VARCHAR(1000) NOT NULL DEFAULT '',
  filed_by        INT NOT NULL,
  filed_at        DATETIME NOT NULL,
  status          ENUM('open','reinstated','removed') NOT NULL,
  decided_by      INT NOT NULL DEFAULT 0,
  decided_at      DATETIME NULL,
  decision_note   VARCHAR(500) NOT NULL DEFAULT '',
  requester_name    VARCHAR(120) NOT NULL DEFAULT '',
  requester_contact VARCHAR(200) NOT NULL DEFAULT '',
  received_at       DATETIME NULL,
  PRIMARY KEY (imp_takedown_id),
  KEY idx_imp_takedown_photo (imp_photo_id),
  KEY idx_imp_takedown_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A direct takedown done for someone outside the ORK (a photographer, a person
-- shown, a parent) records who asked, how to reach them and when the request
-- arrived. Databases that ran an earlier copy of this file get the columns here.
ALTER TABLE ork_imp_takedown
  ADD COLUMN IF NOT EXISTS requester_name    VARCHAR(120) NOT NULL DEFAULT '' AFTER decision_note,
  ADD COLUMN IF NOT EXISTS requester_contact VARCHAR(200) NOT NULL DEFAULT '' AFTER requester_name,
  ADD COLUMN IF NOT EXISTS received_at       DATETIME NULL AFTER requester_contact;

CREATE TABLE IF NOT EXISTS ork_imp_member (
  imp_member_id INT NOT NULL AUTO_INCREMENT,
  kingdom_id    INT NOT NULL,
  park_id       INT NOT NULL,
  mundane_id    INT NOT NULL,
  role          ENUM('member') NOT NULL DEFAULT 'member',
  granted_by    INT NOT NULL,
  granted_at    DATETIME NOT NULL,
  PRIMARY KEY (imp_member_id),
  UNIQUE KEY uq_imp_member_scope (kingdom_id, park_id, mundane_id),
  KEY idx_imp_member_mundane (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_enabled (
  kingdom_id INT NOT NULL,
  enabled_by INT NOT NULL,
  enabled_at DATETIME NOT NULL,
  PRIMARY KEY (kingdom_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Starter tag vocabulary: game play, classes, crafts, ceremony, photo kinds.
INSERT IGNORE INTO ork_imp_tag (name, created_by, created_at) VALUES
  ('swordfighting', 0, NOW()), ('spellball', 0, NOW()), ('archery', 0, NOW()),
  ('shield', 0, NOW()), ('polearm', 0, NOW()), ('florentine', 0, NOW()),
  ('single-combat', 0, NOW()), ('melee', 0, NOW()), ('ditch-battle', 0, NOW()),
  ('battlegame', 0, NOW()), ('class-battle', 0, NOW()), ('quest', 0, NOW()),
  ('tournament', 0, NOW()), ('flag-capture', 0, NOW()), ('warrior', 0, NOW()),
  ('barbarian', 0, NOW()), ('monk', 0, NOW()), ('scout', 0, NOW()),
  ('assassin', 0, NOW()), ('paladin', 0, NOW()), ('anti-paladin', 0, NOW()),
  ('druid', 0, NOW()), ('healer', 0, NOW()), ('wizard', 0, NOW()),
  ('bard', 0, NOW()), ('monster', 0, NOW()), ('reeve', 0, NOW()),
  ('arts-and-sciences', 0, NOW()), ('garb', 0, NOW()), ('armor', 0, NOW()),
  ('weapon-making', 0, NOW()), ('sewing', 0, NOW()), ('leatherwork', 0, NOW()),
  ('crafting', 0, NOW()), ('performance', 0, NOW()), ('music', 0, NOW()),
  ('heraldry', 0, NOW()), ('court', 0, NOW()), ('awards', 0, NOW()),
  ('knighting', 0, NOW()), ('coronation', 0, NOW()), ('midreign', 0, NOW()),
  ('feast', 0, NOW()), ('park-day', 0, NOW()), ('camping', 0, NOW()),
  ('newcomers', 0, NOW()), ('demo', 0, NOW()), ('group-photo', 0, NOW()),
  ('action-shot', 0, NOW()), ('portrait', 0, NOW());
