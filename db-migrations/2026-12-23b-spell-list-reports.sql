-- ============================================================================
-- Spell lists reported by third-party generators (SpellList/SubmitList), so that
-- Amtgard can see which spells people take and which nobody does.
--
-- ANONYMOUS, like ork_api_tally: no mundane_id, no IP, no token, no list name.
-- list_key_hash is the SHA-256 of a random id the app made for the list. It only
-- lets the app replace its own earlier report.
--
-- edition, class_slug and row_slug are text and not foreign keys on purpose:
-- reloading the rules deletes lines that errata removed, and that must neither
-- fail nor delete reports. Join on ork_rop_edition.version, ork_rop_class.slug
-- and ork_rop_class_ability.slug.
--
-- Needs 2026-12-23-rules-of-play.sql. Additive and re-runnable.
-- ============================================================================

CREATE TABLE IF NOT EXISTS ork_rop_list_report (
  list_report_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client                 VARCHAR(40) NOT NULL,            -- the app, without its version
  list_key_hash          CHAR(64) NOT NULL,
  edition                VARCHAR(10) NOT NULL,
  class_slug             VARCHAR(50) NOT NULL,
  level                  TINYINT UNSIGNED NOT NULL,
  look_the_part          TINYINT(1) NOT NULL,
  reported_on            DATE NOT NULL,                   -- the latest report; a day, not a time
  PRIMARY KEY (list_report_id),
  UNIQUE KEY uq_client_key (client, list_key_hash),
  KEY idx_edition_class_level (edition, class_slug, level),
  KEY idx_reported_on (reported_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_rop_list_report_row (
  list_report_id         INT UNSIGNED NOT NULL,
  row_slug               VARCHAR(80) NOT NULL,
  pick_count             TINYINT UNSIGNED NOT NULL,       -- times bought; 1 for a martial pick
  experienced_count      TINYINT UNSIGNED NOT NULL,       -- how many of those Experienced is used on
  PRIMARY KEY (list_report_id, row_slug),
  KEY idx_row (row_slug),
  CONSTRAINT fk_rop_list_report_row_report FOREIGN KEY (list_report_id) REFERENCES ork_rop_list_report (list_report_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
