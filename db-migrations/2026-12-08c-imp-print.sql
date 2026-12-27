-- ORK3 — IMP Print Studio: saved designs
-- =============================================================================
-- Flyers and posters are saved as a JSON design document (never an image), so
-- they reopen, resize and reuse. The design table is suite-level: module is
-- 'print' now and 'image' is reserved for Image Studio.
--
-- Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
-- principality = (k,0), park = (k,p).
--
-- ork_imp_design        one row per saved design or template: scope, job,
--                       product, layout, linked event occurrence, the doc JSON,
--                       rev (+1 per save), active/deleted
-- ork_imp_design_photo  which library photos a design places (takedowns, the
--                       Press Kit and the Planner follow this)
--
-- Idempotent: CREATE TABLE IF NOT EXISTS only. No seeds, no foreign keys, no
-- change to any existing table. Safe to re-run.

CREATE TABLE IF NOT EXISTS ork_imp_design (
  imp_design_id           INT NOT NULL AUTO_INCREMENT,
  module                  VARCHAR(12) NOT NULL DEFAULT 'print',  -- 'print'; 'image' reserved for Image Studio
  kingdom_id              INT NOT NULL DEFAULT 0,                -- scope tuple; Amtgard = (0,0)
  park_id                 INT NOT NULL DEFAULT 0,
  name                    VARCHAR(120) NOT NULL,
  job                     VARCHAR(20) NOT NULL DEFAULT '',       -- ImpPrint::JOBS
  product                 VARCHAR(20) NOT NULL DEFAULT '',       -- ImpPrint::PRODUCTS (the size it was last saved at)
  layout                  VARCHAR(20) NOT NULL DEFAULT '',       -- ImpPrint::LAYOUTS
  event_id                INT NOT NULL DEFAULT 0,                -- linked ORK event, 0 = none
  event_calendardetail_id INT NOT NULL DEFAULT 0,                -- the occurrence it was filled from
  is_template             TINYINT(1) NOT NULL DEFAULT 0,
  template_source_id      INT NOT NULL DEFAULT 0,                -- the design this was copied from, 0 = none
  doc_version             SMALLINT NOT NULL DEFAULT 1,
  doc                     MEDIUMTEXT NOT NULL,                   -- the design as JSON (section 4); never an image
  rev                     INT NOT NULL DEFAULT 1,                -- +1 on every save
  status                  ENUM('active','deleted') NOT NULL DEFAULT 'active',
  created_by              INT NOT NULL,
  created_at              DATETIME NOT NULL,
  updated_by              INT NOT NULL,
  updated_at              DATETIME NOT NULL,
  PRIMARY KEY (imp_design_id),
  KEY idx_imp_design_scope (kingdom_id, park_id, module, status),
  KEY idx_imp_design_park (park_id, module, status),
  KEY idx_imp_design_template (is_template, kingdom_id, park_id),
  KEY idx_imp_design_event (event_id),
  KEY idx_imp_design_owner (updated_by, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- which library photos a design places (takedowns, Press Kit and Planner follow this)
CREATE TABLE IF NOT EXISTS ork_imp_design_photo (
  imp_design_id INT NOT NULL,
  imp_photo_id  INT NOT NULL,
  slot          VARCHAR(20) NOT NULL DEFAULT 'hero',
  PRIMARY KEY (imp_design_id, imp_photo_id, slot),
  KEY idx_imp_design_photo_photo (imp_photo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
