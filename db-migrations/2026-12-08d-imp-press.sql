-- ORK3 — IMP Press Kit & Downloads
-- =============================================================================
-- A repository of ready-to-download press materials per scope (fact sheets,
-- releases, statements, press photos, documents, graphics), each for the team,
-- players or the public.
--
-- Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
-- principality = (k,0), park = (k,p).
--
-- ork_imp_press_kit            one row per scope that has touched its kit:
--                              media contact (a role, not a person), quota,
--                              officer signature
-- ork_imp_press_item           kit items; text types keep their content as JSON
--                              in body (live) and draft_body (in progress)
-- ork_imp_press_version        file versions of document and graphic items
-- ork_imp_press_version_photo  library photos inside a derived file version
--                              (a Print Studio export)
-- ork_imp_press_hide           a child scope hiding an inherited item from its
--                              own public page
-- ork_imp_press_download       approximate download counts per item, version,
--                              day and viewer kind; no IP, user or agent
-- ork_imp_photo_press          Press Use consent per library photo (a table
--                              beside ork_imp_photo, not new columns on it)
--
-- show_until and review_by are DATE NULL on purpose: NULL means "not set"
-- (spec 6.1, Ruling R45). Every other column is NOT NULL except *_at stamps
-- that mean "has not happened".
--
-- Idempotent: CREATE TABLE IF NOT EXISTS only. No seeds, no foreign keys, no
-- change to any existing table. Safe to re-run.

-- One row per scope that has touched its kit: media contact (a role, not a person), quota, officer signature.
CREATE TABLE IF NOT EXISTS ork_imp_press_kit (
  imp_press_kit_id     INT NOT NULL AUTO_INCREMENT,
  kingdom_id           INT NOT NULL DEFAULT 0,
  park_id              INT NOT NULL DEFAULT 0,
  contact_name         VARCHAR(120) NOT NULL DEFAULT '',
  contact_email        VARCHAR(200) NOT NULL DEFAULT '',
  contact_phone        VARCHAR(40)  NOT NULL DEFAULT '',
  contact_reply        VARCHAR(120) NOT NULL DEFAULT '',
  contact_confirmed_by INT NOT NULL DEFAULT 0,
  contact_confirmed_at DATETIME NULL,
  officer_sig          VARCHAR(64) NOT NULL DEFAULT '',
  officer_changed_at   DATETIME NULL,
  quota_bytes          BIGINT NOT NULL DEFAULT 262144000,
  created_at           DATETIME NOT NULL,
  updated_at           DATETIME NOT NULL,
  PRIMARY KEY (imp_press_kit_id),
  UNIQUE KEY uq_imp_press_kit_scope (kingdom_id, park_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per kit item. Text types keep their content as JSON in body (live) and draft_body (edit in progress).
CREATE TABLE IF NOT EXISTS ork_imp_press_item (
  imp_press_item_id       INT NOT NULL AUTO_INCREMENT,
  kingdom_id              INT NOT NULL DEFAULT 0,
  park_id                 INT NOT NULL DEFAULT 0,
  type                    ENUM('factsheet','release','statement','photo','document','graphic') NOT NULL,
  title                   VARCHAR(160) NOT NULL,
  summary                 VARCHAR(240) NOT NULL DEFAULT '',
  audience                ENUM('team','players','public') NOT NULL DEFAULT 'team',
  status                  ENUM('draft','live','archived','deleted') NOT NULL DEFAULT 'draft',
  body                    MEDIUMTEXT NOT NULL,
  draft_body              MEDIUMTEXT NOT NULL,
  public_requested        TINYINT(1) NOT NULL DEFAULT 0,
  requested_by            INT NOT NULL DEFAULT 0,
  requested_at            DATETIME NULL,
  publish_at              DATETIME NULL,
  show_until              DATE NULL,
  review_by               DATE NULL,
  reviewed_by             INT NOT NULL DEFAULT 0,
  reviewed_at             DATETIME NULL,
  names_officers          TINYINT(1) NOT NULL DEFAULT 0,
  show_below              TINYINT(1) NOT NULL DEFAULT 0,
  imp_photo_id            INT NOT NULL DEFAULT 0,
  current_version         INT NOT NULL DEFAULT 0,
  source_design_id        INT NOT NULL DEFAULT 0,
  event_calendardetail_id INT NOT NULL DEFAULT 0,
  created_by              INT NOT NULL,
  created_at              DATETIME NOT NULL,
  updated_by              INT NOT NULL DEFAULT 0,
  updated_at              DATETIME NOT NULL,
  published_by            INT NOT NULL DEFAULT 0,
  published_at            DATETIME NULL,
  PRIMARY KEY (imp_press_item_id),
  KEY idx_imp_press_item_scope (kingdom_id, park_id, status, type),
  KEY idx_imp_press_item_park (park_id, status),
  KEY idx_imp_press_item_photo (imp_photo_id),
  KEY idx_imp_press_item_design (source_design_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- File versions of document/graphic items. The newest non-deleted version_no is the item's current_version.
CREATE TABLE IF NOT EXISTS ork_imp_press_version (
  imp_press_version_id INT NOT NULL AUTO_INCREMENT,
  imp_press_item_id    INT NOT NULL,
  version_no           INT NOT NULL,
  file_key             CHAR(32) NOT NULL,
  ext                  VARCHAR(5) NOT NULL,
  mime                 VARCHAR(100) NOT NULL,
  bytes                INT NOT NULL,
  width                INT NOT NULL DEFAULT 0,
  height               INT NOT NULL DEFAULT 0,
  note                 VARCHAR(200) NOT NULL DEFAULT '',
  uploaded_by          INT NOT NULL,
  uploaded_at          DATETIME NOT NULL,
  deleted_by           INT NOT NULL DEFAULT 0,
  deleted_at           DATETIME NULL,
  PRIMARY KEY (imp_press_version_id),
  UNIQUE KEY uq_imp_press_version_key (file_key),
  UNIQUE KEY uq_imp_press_version_no (imp_press_item_id, version_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Library photos contained in a derived file version (Print Studio export). A non-active photo blocks the item.
CREATE TABLE IF NOT EXISTS ork_imp_press_version_photo (
  imp_press_version_id INT NOT NULL,
  imp_photo_id         INT NOT NULL,
  PRIMARY KEY (imp_press_version_id, imp_photo_id),
  KEY idx_imp_press_version_photo_photo (imp_photo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A scope hiding an inherited item (an ancestor's) from its own public page.
CREATE TABLE IF NOT EXISTS ork_imp_press_hide (
  kingdom_id        INT NOT NULL,
  park_id           INT NOT NULL,
  imp_press_item_id INT NOT NULL,
  hidden_by         INT NOT NULL,
  hidden_at         DATETIME NOT NULL,
  PRIMARY KEY (kingdom_id, park_id, imp_press_item_id),
  KEY idx_imp_press_hide_item (imp_press_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Approximate download counts: per item, version (0 for a press photo), day and viewer kind. No IP, user or agent.
CREATE TABLE IF NOT EXISTS ork_imp_press_download (
  imp_press_item_id INT NOT NULL,
  version_no        INT NOT NULL DEFAULT 0,
  day               DATE NOT NULL,
  viewer            ENUM('public','signed') NOT NULL,
  n                 INT NOT NULL DEFAULT 0,
  PRIMARY KEY (imp_press_item_id, version_no, day, viewer)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Press Use consent per library photo (uploader-given, versioned, withdrawable). No row = never given.
CREATE TABLE IF NOT EXISTS ork_imp_photo_press (
  imp_photo_id  INT NOT NULL,
  press_version VARCHAR(20) NOT NULL,
  granted       TINYINT(1) NOT NULL,
  changed_by    INT NOT NULL,
  changed_at    DATETIME NOT NULL,
  PRIMARY KEY (imp_photo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
