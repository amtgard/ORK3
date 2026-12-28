-- ORK3 — IMP Brand Guidelines
-- =============================================================================
-- Each scope's brand: colors, fill, fonts, words, voice, rules and the marks
-- (logos, wordmarks, icons, heraldry) it designates. Scopes inherit from their
-- ancestors; every other IMP module reads the resolved brand.
--
-- Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
-- principality = (k,0), park = (k,p).
--
-- ork_imp_brand            one row per scope: palette, fill, fonts, primary
--                          mark choice, taglines, hashtags, handles, website,
--                          About (one line, short, long), required text, voice,
--                          do/don't rules, public switch; rev bumps on every
--                          write; locks is reserved and always ''
-- ork_imp_brand_mark       uploaded marks, and the settings row for the linked
--                          ORK heraldry (source = 'ork', at most one per scope)
-- ork_imp_brand_mark_file  one stored file per mark version (full, dark, mono);
--                          files live under assets/imp/brand/{yyyymm}/
-- ork_imp_brand_log        change log: who, when, which element, before, after
--
-- TEXT NOT NULL columns have no default; ImpBrand::ensureRow() supplies '[]'.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS only. No seeds, no foreign keys, no
-- change to any existing table. Safe to re-run.

CREATE TABLE IF NOT EXISTS ork_imp_brand (
  imp_brand_id     INT NOT NULL AUTO_INCREMENT,
  kingdom_id       INT NOT NULL DEFAULT 0,
  park_id          INT NOT NULL DEFAULT 0,
  rev              INT NOT NULL DEFAULT 0,          -- +1 on every write to this scope (any brand table)
  short_name       VARCHAR(30)  NOT NULL DEFAULT '',
  palette_json     TEXT NOT NULL,                   -- [{"key":"c1","name":"Royal Purple","hex":"#5e2d79","role":"primary","print":"Pantone 268 C"}]
  fill_json        VARCHAR(255) NOT NULL DEFAULT '',-- '' = Primary, solid. Else {"mode":"solid|tone|custom","c1":"c2","c2":"c3","dir":"across|diagonal"} (palette keys)
  title_font       VARCHAR(40)  NOT NULL DEFAULT '',-- FONTS key; '' = inherit
  body_font        VARCHAR(40)  NOT NULL DEFAULT '',
  font_note        VARCHAR(200) NOT NULL DEFAULT '',
  primary_kind     ENUM('auto','ork','mark') NOT NULL DEFAULT 'auto',
  primary_mark_id  INT NOT NULL DEFAULT 0,          -- ork_imp_brand_mark id when primary_kind = 'mark'
  taglines_json    TEXT NOT NULL,                   -- ["text", ...]
  hashtags_json    TEXT NOT NULL,                   -- [{"tag":"AmbientForest","required":true,"below":true}]
  handles_json     TEXT NOT NULL,                   -- [{"platform":"instagram","handle":"ambientforest","url":"https://..."}]
  website          VARCHAR(255) NOT NULL DEFAULT '',
  about_one        VARCHAR(200)  NOT NULL DEFAULT '',-- one-line About (spec 6.2)
  about_short      VARCHAR(300)  NOT NULL DEFAULT '',
  about_long       VARCHAR(1200) NOT NULL DEFAULT '',
  required_json    TEXT NOT NULL,                   -- [{"text":"...","below":true}]
  voice_words_json TEXT NOT NULL,                   -- ["friendly", ...]
  voice_note       VARCHAR(600) NOT NULL DEFAULT '',
  voice_internal   TINYINT(1) NOT NULL DEFAULT 0,
  voice_below      TINYINT(1) NOT NULL DEFAULT 0,   -- applies to words and note together
  rules_json       TEXT NOT NULL,                   -- [{"kind":"do|dont","text":"...","below":true,"internal":false}]
  public_on        TINYINT(1) NOT NULL DEFAULT 0,
  public_listed    TINYINT(1) NOT NULL DEFAULT 0,   -- S6: link on the kingdom/park profile
  public_by        INT NOT NULL DEFAULT 0,
  public_at        DATETIME NULL,
  locks            VARCHAR(255) NOT NULL DEFAULT '',-- RESERVED (LATER: comma-separated element keys locked for scopes below). Always '' in v1.
  created_at       DATETIME NOT NULL,
  updated_at       DATETIME NOT NULL,
  updated_by       INT NOT NULL DEFAULT 0,
  PRIMARY KEY (imp_brand_id),
  UNIQUE KEY uq_imp_brand_scope (kingdom_id, park_id),
  KEY idx_imp_brand_park (park_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_brand_mark (
  imp_brand_mark_id INT NOT NULL AUTO_INCREMENT,
  kingdom_id        INT NOT NULL DEFAULT 0,
  park_id           INT NOT NULL DEFAULT 0,
  source            ENUM('upload','ork') NOT NULL DEFAULT 'upload', -- 'ork' = settings for the linked ORK heraldry (at most one per scope)
  name              VARCHAR(40) NOT NULL DEFAULT '',
  kind              ENUM('logo','wordmark','icon','heraldry') NOT NULL DEFAULT 'logo',
  clear_space       ENUM('none','small','medium','large') NOT NULL DEFAULT 'small',
  min_px            SMALLINT UNSIGNED NOT NULL DEFAULT 64,
  min_in            DECIMAL(4,2) NOT NULL DEFAULT 0.75,
  blazon            VARCHAR(500) NOT NULL DEFAULT '',
  internal          TINYINT(1) NOT NULL DEFAULT 0,
  status            ENUM('active','removed') NOT NULL DEFAULT 'active',
  sort_order        SMALLINT NOT NULL DEFAULT 0,
  created_by        INT NOT NULL,
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  PRIMARY KEY (imp_brand_mark_id),
  KEY idx_imp_brand_mark_scope (kingdom_id, park_id, status),
  KEY idx_imp_brand_mark_park (park_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_brand_mark_file (
  imp_brand_mark_file_id INT NOT NULL AUTO_INCREMENT,
  imp_brand_mark_id      INT NOT NULL,
  version                ENUM('full','dark','mono') NOT NULL,
  file_key               CHAR(32) NOT NULL,
  ext                    ENUM('png','jpg') NOT NULL,   -- the stored master's type
  width                  INT NOT NULL,
  height                 INT NOT NULL,
  transparent            TINYINT(1) NOT NULL DEFAULT 0,
  bytes                  INT NOT NULL DEFAULT 0,
  created_by             INT NOT NULL,
  created_at             DATETIME NOT NULL,
  PRIMARY KEY (imp_brand_mark_file_id),
  UNIQUE KEY uq_imp_brand_mark_file_version (imp_brand_mark_id, version),
  UNIQUE KEY uq_imp_brand_mark_file_key (file_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_brand_log (
  imp_brand_log_id INT NOT NULL AUTO_INCREMENT,
  kingdom_id       INT NOT NULL DEFAULT 0,
  park_id          INT NOT NULL DEFAULT 0,
  actor_id         INT NOT NULL,
  element          VARCHAR(30) NOT NULL,            -- an ELEMENTS key, or mark | mark_file | public
  summary          VARCHAR(255) NOT NULL DEFAULT '',-- plain words: "Changed the colors (3 colors)"
  before_json      TEXT NOT NULL,
  after_json       TEXT NOT NULL,
  created_at       DATETIME NOT NULL,
  PRIMARY KEY (imp_brand_log_id),
  KEY idx_imp_brand_log_scope (kingdom_id, park_id, imp_brand_log_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
