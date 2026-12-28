-- ORK3 — IMP Marketing Planner: connected channels (Discord, Zapier / Make)
-- =============================================================================
-- A manager may connect a Planner channel to an outside service, so that Send on
-- a post delivers it there. Nothing is ever sent except when a person presses Send.
--
-- ork_imp_plan_connection   at most one connection per channel; it moves with the
--                           channel (scope is the channel's, never repeated here)
-- ork_imp_plan_send         one row per press of Send, written before the request
--                           goes out so that a crash can't hide a possible post
--
-- Run after 2026-12-08e-imp-planner.sql. Idempotent: CREATE TABLE IF NOT EXISTS
-- only. No seeds, no foreign keys, no change to any existing table.

CREATE TABLE IF NOT EXISTS ork_imp_plan_connection (
  imp_plan_channel_id INT NOT NULL,
  kind                ENUM('discord','webhook') NOT NULL,
  label               VARCHAR(120) NOT NULL DEFAULT '',  -- the Discord webhook's name, or the webhook's host; never the link
  secret              TEXT NOT NULL,                     -- ImpSecret::encrypt() of the JSON {url, guild | sign}
  created_by          INT NOT NULL,
  created_at          DATETIME NOT NULL,                 -- UTC
  PRIMARY KEY (imp_plan_channel_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_imp_plan_send (
  imp_plan_send_id    INT NOT NULL AUTO_INCREMENT,
  imp_plan_item_id    INT NOT NULL,
  imp_plan_channel_id INT NOT NULL,
  imp_plan_asset_id   INT NOT NULL DEFAULT 0,            -- the image that went with it; 0 = none
  kind                ENUM('discord','webhook') NOT NULL,
  state               ENUM('sending','sent','failed','unknown') NOT NULL DEFAULT 'sending',
  error               VARCHAR(255) NOT NULL DEFAULT '',
  sent_by             INT NOT NULL,
  sent_at             DATETIME NOT NULL,                 -- UTC, when Send was pressed
  PRIMARY KEY (imp_plan_send_id),
  KEY idx_imp_plan_send_item (imp_plan_item_id, imp_plan_channel_id, imp_plan_send_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
