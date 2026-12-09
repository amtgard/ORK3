-- ORK3 — IMP Marketing Planner
-- =============================================================================
-- Calendar-based marketing planning: social posts, print, press and other
-- efforts, grouped into campaigns, tied to ORK events, with attachments made in
-- Image Studio or Print Studio.
--
-- Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
-- principality = (k,0), park = (k,p).
--
-- ork_imp_plan_setting            per-scope settings (default post time,
--                                 needs-ok, onboarding)
-- ork_imp_plan_channel            the group's own accounts
-- ork_imp_plan_campaign           campaigns: goal, dates, color, result
-- ork_imp_plan_campaign_event     event occurrences linked to a campaign
-- ork_imp_plan_item               plan items (social, print, press, listing,
--                                 newsletter, in person, other)
-- ork_imp_plan_item_channel       per-channel posting state of an item
-- ork_imp_plan_asset              attachments: image, PDF, or a design reference
--                                 (kind = 'design' holds ref_id = imp_design_id)
-- ork_imp_plan_asset_photo        library photos an attachment was made from
-- ork_imp_plan_item_kit           Press Kit items linked to a plan item
--                                 (kit_item_id = ork_imp_press_item id)
-- ork_imp_plan_log                change log; rows outlive the item
-- ork_imp_plan_notice             reminder ledger, one row per notice ever sent
-- ork_imp_plan_series             recurring items
-- ork_imp_plan_series_occurrence  occurrences a series has made, so a deleted
--                                 one is not made again
-- ork_imp_plan_dismissal          a child scope declined a parent's ask to share
-- ork_imp_plan_feed               private calendar feed tokens
--
-- Idempotent: CREATE TABLE IF NOT EXISTS only. No seeds, no foreign keys, no
-- change to any existing table. Safe to re-run.

-- per-scope Planner settings (row created on first save; absent = defaults)
CREATE TABLE IF NOT EXISTS ork_imp_plan_setting (
  kingdom_id            INT NOT NULL,
  park_id               INT NOT NULL,
  default_post_time     TIME NOT NULL DEFAULT '18:00:00',
  needs_ok              TINYINT(1) NOT NULL DEFAULT 0,
  onboarding_dismissed  TINYINT(1) NOT NULL DEFAULT 0,
  updated_by            INT NOT NULL DEFAULT 0,
  updated_at            DATETIME NOT NULL,
  PRIMARY KEY (kingdom_id, park_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- the group's own accounts
CREATE TABLE IF NOT EXISTS ork_imp_plan_channel (
  imp_plan_channel_id INT NOT NULL AUTO_INCREMENT,
  kingdom_id          INT NOT NULL DEFAULT 0,
  park_id             INT NOT NULL DEFAULT 0,
  name                VARCHAR(80) NOT NULL,
  platform            VARCHAR(20) NOT NULL,           -- key of ImpPlanChannel::PLATFORMS
  link                VARCHAR(255) NOT NULL DEFAULT '',
  default_size        VARCHAR(24) NOT NULL DEFAULT '', -- Image Studio size key or ''
  cadence_per_week    TINYINT UNSIGNED NOT NULL DEFAULT 0,
  active              TINYINT(1) NOT NULL DEFAULT 1,
  sort_order          INT NOT NULL DEFAULT 0,
  created_by          INT NOT NULL,
  created_at          DATETIME NOT NULL,
  updated_at          DATETIME NOT NULL,
  PRIMARY KEY (imp_plan_channel_id),
  KEY idx_imp_plan_channel_scope (kingdom_id, park_id, active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_plan_campaign (
  imp_plan_campaign_id INT NOT NULL AUTO_INCREMENT,
  kingdom_id      INT NOT NULL DEFAULT 0,
  park_id         INT NOT NULL DEFAULT 0,
  name            VARCHAR(120) NOT NULL,
  goal            VARCHAR(200) NOT NULL DEFAULT '',
  target_value    INT NOT NULL DEFAULT 0,
  target_unit     VARCHAR(40) NOT NULL DEFAULT '',
  start_date      DATE NOT NULL,
  end_date        DATE NOT NULL,
  color           CHAR(7) NOT NULL DEFAULT '#14285a',
  hashtags        VARCHAR(255) NOT NULL DEFAULT '',   -- space-separated, no '#'
  owner_id        INT NOT NULL DEFAULT 0,
  retro_note      TEXT NOT NULL,
  result_value    INT NOT NULL DEFAULT 0,
  result_at       DATETIME NULL,                      -- NULL = no result entered yet
  copied_from_id  INT NOT NULL DEFAULT 0,
  version         INT NOT NULL DEFAULT 1,
  created_by      INT NOT NULL,
  created_at      DATETIME NOT NULL,
  updated_by      INT NOT NULL DEFAULT 0,
  updated_at      DATETIME NOT NULL,
  PRIMARY KEY (imp_plan_campaign_id),
  KEY idx_imp_plan_campaign_scope (kingdom_id, park_id, start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_plan_campaign_event (
  imp_plan_campaign_id    INT NOT NULL,
  event_calendardetail_id INT NOT NULL,
  event_id                INT NOT NULL,
  PRIMARY KEY (imp_plan_campaign_id, event_calendardetail_id),
  KEY idx_imp_plan_campaign_event_detail (event_calendardetail_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_plan_item (
  imp_plan_item_id        INT NOT NULL AUTO_INCREMENT,
  kingdom_id              INT NOT NULL DEFAULT 0,
  park_id                 INT NOT NULL DEFAULT 0,
  type                    ENUM('social','print','press','listing','newsletter','in_person','other') NOT NULL DEFAULT 'social',
  title                   VARCHAR(160) NOT NULL,
  status                  ENUM('draft','awaiting_ok','ready','scheduled','posted','todo','in_progress','done','skipped') NOT NULL DEFAULT 'draft',
  plan_date               DATE NOT NULL,
  has_time                TINYINT(1) NOT NULL DEFAULT 0,
  plan_time               TIME NOT NULL DEFAULT '00:00:00',
  tz                      VARCHAR(64) NOT NULL DEFAULT '',
  due_utc                 DATETIME NOT NULL,
  overdue_utc             DATETIME NOT NULL,
  caption                 TEXT NOT NULL,              -- social: the shared caption; other types: "what"
  notes                   TEXT NOT NULL,              -- internal, never exported
  details                 TEXT NOT NULL,              -- JSON object, keys per type (§4.3)
  image_elsewhere         TINYINT(1) NOT NULL DEFAULT 0,
  assignee_id             INT NOT NULL DEFAULT 0,
  imp_plan_campaign_id    INT NOT NULL DEFAULT 0,
  event_id                INT NOT NULL DEFAULT 0,
  event_calendardetail_id INT NOT NULL DEFAULT 0,
  anchor_date             DATE NOT NULL DEFAULT '1000-01-01',  -- the event's start date when linked / last shifted
  anchor_offset_days      INT NOT NULL DEFAULT 0,              -- plan_date - anchor_date
  anchor_name             VARCHAR(100) NOT NULL DEFAULT '',    -- event name snapshot (shown after a delete)
  anchor_published        TINYINT(1) NOT NULL DEFAULT 0,       -- 1 once the linked event has been seen published
  template_key            VARCHAR(32) NOT NULL DEFAULT '',     -- e.g. 'major.1'; '' = made by hand
  followup_date           DATE NOT NULL DEFAULT '1000-01-01',  -- press: follow-up
  followup_utc            DATETIME NOT NULL DEFAULT '1000-01-01 00:00:00',
  followup_done           TINYINT(1) NOT NULL DEFAULT 0,
  is_private              TINYINT(1) NOT NULL DEFAULT 0,
  ask_share               TINYINT(1) NOT NULL DEFAULT 0,
  ask_share_note          VARCHAR(200) NOT NULL DEFAULT '',
  source_item_id          INT NOT NULL DEFAULT 0,              -- the parent item this was adopted from
  imp_plan_series_id      INT NOT NULL DEFAULT 0,
  ok_requested_by         INT NOT NULL DEFAULT 0,
  approved_by             INT NOT NULL DEFAULT 0,
  approved_at             DATETIME NULL,
  sendback_note           VARCHAR(300) NOT NULL DEFAULT '',
  version                 INT NOT NULL DEFAULT 1,
  created_by              INT NOT NULL,
  created_at              DATETIME NOT NULL,
  updated_by              INT NOT NULL DEFAULT 0,
  updated_at              DATETIME NOT NULL,
  closed_at               DATETIME NULL,                       -- when it became posted/done/skipped
  PRIMARY KEY (imp_plan_item_id),
  KEY idx_imp_plan_item_scope_date (kingdom_id, park_id, plan_date),
  KEY idx_imp_plan_item_kingdom_date (kingdom_id, plan_date),
  KEY idx_imp_plan_item_assignee (assignee_id, due_utc),
  KEY idx_imp_plan_item_creator (created_by, due_utc),
  KEY idx_imp_plan_item_detail (event_calendardetail_id),
  KEY idx_imp_plan_item_campaign (imp_plan_campaign_id),
  KEY idx_imp_plan_item_source (source_item_id),
  KEY idx_imp_plan_item_ask (ask_share, plan_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_plan_item_channel (
  imp_plan_item_id    INT NOT NULL,
  imp_plan_channel_id INT NOT NULL,
  caption_override    TEXT NOT NULL,                  -- '' = use the item's caption
  state               ENUM('pending','posted','skipped') NOT NULL DEFAULT 'pending',
  posted_by           INT NOT NULL DEFAULT 0,
  posted_at           DATETIME NULL,
  post_url            VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (imp_plan_item_id, imp_plan_channel_id),
  KEY idx_imp_plan_item_channel_channel (imp_plan_channel_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_plan_asset (
  imp_plan_asset_id INT NOT NULL AUTO_INCREMENT,
  imp_plan_item_id  INT NOT NULL,
  kind              ENUM('image','pdf','design') NOT NULL,
  origin            ENUM('studio','print','upload','cascade') NOT NULL,
  size_key          VARCHAR(24) NOT NULL DEFAULT '',  -- studio size key or print format key
  file_key          CHAR(32) NOT NULL DEFAULT '',     -- '' for kind=design and for gone assets
  width             INT NOT NULL DEFAULT 0,
  height            INT NOT NULL DEFAULT 0,
  bytes             INT NOT NULL DEFAULT 0,
  alt_text          VARCHAR(1000) NOT NULL DEFAULT '',
  credit_line       TEXT NOT NULL DEFAULT '',         -- "Photo: {credit}", one per line; server-written, never cut
  ref_id            INT NOT NULL DEFAULT 0,           -- kind=design: the Print Studio design id
  ref_label         VARCHAR(160) NOT NULL DEFAULT '',
  attested_by       INT NOT NULL DEFAULT 0,           -- origin=upload: who ticked the two boxes
  attested_at       DATETIME NULL,
  gone              TINYINT(1) NOT NULL DEFAULT 0,    -- a source photo was removed for good; file deleted
  sort_order        INT NOT NULL DEFAULT 0,
  created_by        INT NOT NULL,
  created_at        DATETIME NOT NULL,
  PRIMARY KEY (imp_plan_asset_id),
  KEY idx_imp_plan_asset_item (imp_plan_item_id, sort_order),
  KEY idx_imp_plan_asset_ref (kind, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- which library photos an attachment was made from (takedowns follow this)
CREATE TABLE IF NOT EXISTS ork_imp_plan_asset_photo (
  imp_plan_asset_id INT NOT NULL,
  imp_photo_id      INT NOT NULL,
  PRIMARY KEY (imp_plan_asset_id, imp_photo_id),
  KEY idx_imp_plan_asset_photo_photo (imp_photo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- press-kit entries linked to an item (ids belong to the Press Kit module)
CREATE TABLE IF NOT EXISTS ork_imp_plan_item_kit (
  imp_plan_item_id INT NOT NULL,
  kit_item_id      INT NOT NULL,
  label            VARCHAR(160) NOT NULL DEFAULT '',  -- title snapshot
  added_by         INT NOT NULL,
  added_at         DATETIME NOT NULL,
  PRIMARY KEY (imp_plan_item_id, kit_item_id),
  KEY idx_imp_plan_item_kit_kit (kit_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- who did what (PL-M14, PL-S14); rows outlive the item
CREATE TABLE IF NOT EXISTS ork_imp_plan_log (
  imp_plan_log_id INT NOT NULL AUTO_INCREMENT,
  kingdom_id      INT NOT NULL DEFAULT 0,
  park_id         INT NOT NULL DEFAULT 0,
  entity          ENUM('item','campaign','channel','setting') NOT NULL,
  entity_id       INT NOT NULL,
  action          VARCHAR(40) NOT NULL,               -- §4.5
  actor_id        INT NOT NULL,
  logged_at       DATETIME NOT NULL,                  -- UTC
  detail          TEXT NOT NULL,                      -- JSON object
  PRIMARY KEY (imp_plan_log_id),
  KEY idx_imp_plan_log_entity (entity, entity_id, imp_plan_log_id),
  KEY idx_imp_plan_log_scope (kingdom_id, park_id, logged_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- reminder ledger: one row per (item, kind, ref, person) ever sent
CREATE TABLE IF NOT EXISTS ork_imp_plan_notice (
  imp_plan_notice_id INT NOT NULL AUTO_INCREMENT,
  imp_plan_item_id   INT NOT NULL DEFAULT 0,          -- 0 for a bundle
  kind               VARCHAR(32) NOT NULL,            -- §4.6
  ref                INT NOT NULL DEFAULT 0,          -- channel id, asset id or YYYYMMDD
  mundane_id         INT NOT NULL,
  claim              CHAR(16) NOT NULL,
  sent_at            DATETIME NOT NULL,               -- UTC
  PRIMARY KEY (imp_plan_notice_id),
  UNIQUE KEY uq_imp_plan_notice (imp_plan_item_id, kind, ref, mundane_id),
  KEY idx_imp_plan_notice_person (mundane_id, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- recurring items (PL-S3)
CREATE TABLE IF NOT EXISTS ork_imp_plan_series (
  imp_plan_series_id INT NOT NULL AUTO_INCREMENT,
  kingdom_id      INT NOT NULL DEFAULT 0,
  park_id         INT NOT NULL DEFAULT 0,
  rule            ENUM('weekly','every_n_weeks','monthly_weekday','monthly_day') NOT NULL,
  interval_weeks  TINYINT UNSIGNED NOT NULL DEFAULT 1,
  weekday         TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- ISO 1=Mon … 7=Sun
  week_of_month   TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- 1..4, 5 = last
  month_day       TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- rule=monthly_day only (park days that repeat by date)
  start_date      DATE NOT NULL,
  until_date      DATE NOT NULL,
  lead_days       INT NOT NULL DEFAULT 0,               -- item date = occurrence - lead_days
  parkday_id      INT NOT NULL DEFAULT 0,               -- >0: follows that ork_parkday row
  template        TEXT NOT NULL,                        -- JSON: the item fields each occurrence starts with
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_by      INT NOT NULL,
  created_at      DATETIME NOT NULL,
  PRIMARY KEY (imp_plan_series_id),
  KEY idx_imp_plan_series_scope (kingdom_id, park_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- one row per occurrence ever materialized, so a deleted occurrence is not made again
CREATE TABLE IF NOT EXISTS ork_imp_plan_series_occurrence (
  imp_plan_series_id INT NOT NULL,
  occurrence_date    DATE NOT NULL,
  imp_plan_item_id   INT NOT NULL,
  PRIMARY KEY (imp_plan_series_id, occurrence_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- a child scope said "no thanks" to a parent's ask-to-share (PL-S1)
CREATE TABLE IF NOT EXISTS ork_imp_plan_dismissal (
  kingdom_id     INT NOT NULL,
  park_id        INT NOT NULL,
  source_item_id INT NOT NULL,
  dismissed_by   INT NOT NULL,
  dismissed_at   DATETIME NOT NULL,
  PRIMARY KEY (kingdom_id, park_id, source_item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- private iCal feeds (PL-S6)
CREATE TABLE IF NOT EXISTS ork_imp_plan_feed (
  imp_plan_feed_id INT NOT NULL AUTO_INCREMENT,
  mundane_id   INT NOT NULL,
  kind         ENUM('mine','scope') NOT NULL,
  kingdom_id   INT NOT NULL DEFAULT 0,                -- 0,0 for kind=mine; kind=scope at 0,0 is Amtgard
  park_id      INT NOT NULL DEFAULT 0,
  token        CHAR(40) NOT NULL,
  created_at   DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  PRIMARY KEY (imp_plan_feed_id),
  UNIQUE KEY uq_imp_plan_feed_token (token),
  UNIQUE KEY uq_imp_plan_feed_owner (mundane_id, kind, kingdom_id, park_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
