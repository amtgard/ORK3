-- Event site map: one picture per occurrence (ork_event_sitemap) and its labelled
-- markers (ork_event_sitemap_poi), positions as percentages of the image.
-- New names on purpose: a local DB may still hold ork_event_site_map from the
-- unmerged feature/event-site-details branch. DDL only, idempotent. Deploy before code.
-- Constraint names fk_esm_detail / fk_esm_poi_map are unique in the schema (MySQL 8 refuses
-- duplicate FK names). A local DB that already ran this file with the earlier names
-- (fk_sitemap_detail, fk_sitemap_poi_map) keeps them: CREATE TABLE IF NOT EXISTS skips existing tables.

CREATE TABLE IF NOT EXISTS ork_event_sitemap (
  event_calendardetail_id INT NOT NULL,
  ext         VARCHAR(4) NOT NULL,                                   -- 'jpg' | 'png'
  token       CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- part of the file name
  width       SMALLINT UNSIGNED NOT NULL,                            -- stored master, pixels
  height      SMALLINT UNSIGNED NOT NULL,
  uploaded_by INT NOT NULL DEFAULT 0,
  created     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  modified    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_calendardetail_id),
  CONSTRAINT fk_esm_detail FOREIGN KEY (event_calendardetail_id)
    REFERENCES ork_event_calendardetail (event_calendardetail_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_event_sitemap_poi (
  event_sitemap_poi_id    INT NOT NULL AUTO_INCREMENT,
  event_calendardetail_id INT NOT NULL,
  label      VARCHAR(60)  NOT NULL,
  aliases    VARCHAR(255) NOT NULL DEFAULT '',   -- other names, joined with "|"
  icon       VARCHAR(40)  NOT NULL DEFAULT 'shape-pin',   -- a catalogue key, never a CSS class
  color      VARCHAR(16)  NOT NULL DEFAULT '',   -- a palette key; '' = the icon's own colour
  x_pct      DECIMAL(6,3) NOT NULL,              -- 0.000 to 100.000, from the image's left edge
  y_pct      DECIMAL(6,3) NOT NULL,              -- 0.000 to 100.000, from the image's top edge
  client_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,  -- makes a repeated add apply once
  created_by INT NOT NULL DEFAULT 0,
  modified   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_sitemap_poi_id),
  KEY idx_sitemap_poi_detail (event_calendardetail_id),
  UNIQUE KEY uq_sitemap_poi_client (event_calendardetail_id, client_key),
  CONSTRAINT fk_esm_poi_map FOREIGN KEY (event_calendardetail_id)
    REFERENCES ork_event_sitemap (event_calendardetail_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
