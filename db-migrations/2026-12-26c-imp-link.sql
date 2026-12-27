-- ORK3 — IMP counted short links
-- =============================================================================
-- A printed code opens Route=Go/{code}, which counts the visit and redirects.
-- What the code opens is stored as a target the server checked (an event, a
-- group's ORK page, a park's website, a typed address), never taken from the
-- request, so the redirect can't be pointed anywhere else.
--
-- Scope tuple is (kingdom_id, park_id) as everywhere: Amtgard = (0,0), kingdom
-- or principality = (k,0), park = (k,p). It is where a visitor lands when the
-- target is gone.
--
-- ork_imp_link      one row per code: who made it and for what (source_kind
--                   'design' + the design's id; 0 = downloaded before it was
--                   saved), and the target
-- ork_imp_link_day  visits per link per day: a count and nothing else. No
--                   address, browser or referrer is stored, by design.
--
-- Rows are never deleted with their source: the paper is still on the wall.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS only. No seeds, no foreign keys, no
-- change to any existing table. Safe to re-run.

CREATE TABLE IF NOT EXISTS ork_imp_link (
  imp_link_id INT NOT NULL AUTO_INCREMENT,
  code        VARCHAR(12) NOT NULL,
  source_kind VARCHAR(12) NOT NULL DEFAULT 'design',  -- ImpLink::SOURCES
  source_id   INT NOT NULL DEFAULT 0,                 -- 0 = not saved yet
  target_kind VARCHAR(12) NOT NULL,                   -- ImpLink::TARGETS
  target_id   INT NOT NULL DEFAULT 0,                 -- the event, else 0
  target_url  VARCHAR(300) NOT NULL DEFAULT '',       -- the address when it was made
  kingdom_id  INT NOT NULL DEFAULT 0,
  park_id     INT NOT NULL DEFAULT 0,
  created_by  INT NOT NULL,
  created_at  DATETIME NOT NULL,
  PRIMARY KEY (imp_link_id),
  UNIQUE KEY uq_imp_link_code (code),
  KEY idx_imp_link_source (source_kind, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_link_day (
  imp_link_id INT NOT NULL,
  day         DATE NOT NULL,
  visits      INT NOT NULL DEFAULT 0,
  PRIMARY KEY (imp_link_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
