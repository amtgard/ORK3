-- db-migrations/2026-11-28-finder-search-tally.sql
-- Park finder demand tally (front door, blocks/park_finder.tpl).
--
-- One counter row per (day, how the visitor searched, map cell, how near the
-- closest park was). Each finder search fires a single upsert:
--   INSERT ... VALUES (..., 1) ON DUPLICATE KEY UPDATE searches = searches + 1
--
-- What this answers: is the finder being used, how often does it find a park
-- close by, and where are people searching from that has no park near them.
--
-- What is stored about the visitor: nothing but a map cell. The search point is
-- snapped to a half-degree grid (cells roughly 35 miles across) before it is
-- written, and rows are per-day counters: no account, no address, no time of
-- day, no precise coordinates, and nothing that ties two searches together.
--
-- nearest: the closest active park was within 25 / 50 / 100 miles, or 'none'
-- when there was none within 100 miles.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS. Safe to re-run. The finder works the
-- same with or without this table; without it nothing is counted.
CREATE TABLE IF NOT EXISTS ork_finder_search (
  id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `day`     DATE NOT NULL,
  method    ENUM('locate','typed') NOT NULL,
  cell_lat  DECIMAL(4,1) NOT NULL,
  cell_lng  DECIMAL(5,1) NOT NULL,
  nearest   ENUM('25','50','100','none') NOT NULL,
  searches  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_finder_search (`day`, method, cell_lat, cell_lng, nearest),
  KEY idx_finder_nearest_day (nearest, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
