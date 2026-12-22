-- Battle Game Library, phase 9, CA-06: named, shareable collections of games. Cuttable addition: nothing else reads these tables.
-- New tables only; idempotent. After applying: docker restart ork3-php8-app.

CREATE TABLE IF NOT EXISTS ork_battlegame_collection (
  collection_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_mundane_id  INT NOT NULL,
  title             VARCHAR(120) NOT NULL,
  description       VARCHAR(1000) NOT NULL DEFAULT '',
  visibility        ENUM('private','park','kingdom','public') NOT NULL DEFAULT 'private',
  scope_park_id     INT NOT NULL DEFAULT 0,
  scope_kingdom_id  INT NOT NULL DEFAULT 0,
  share_slug        CHAR(16) NULL,
  status            ENUM('active','deleted','removed') NOT NULL DEFAULT 'active',
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  PRIMARY KEY (collection_id),
  UNIQUE KEY uq_share_slug (share_slug),
  KEY idx_owner (owner_mundane_id, status),
  KEY idx_public (status, visibility, updated_at),
  KEY idx_park (scope_park_id, status, visibility),
  KEY idx_kingdom (scope_kingdom_id, status, visibility)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_battlegame_collection_item (
  collection_id  INT UNSIGNED NOT NULL,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  note           VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (collection_id, battlegame_id),
  KEY idx_game (battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- To remove CA-06:
-- DROP TABLE IF EXISTS ork_battlegame_collection_item;
-- DROP TABLE IF EXISTS ork_battlegame_collection;
