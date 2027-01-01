-- ORK3 — Timezones, step 1: where each kingdom, park, park day and event date is
-- =============================================================================
-- timezone holds an IANA name ('America/Denver'). NULL = not known yet.
-- timezone_source says where it came from, so a later backfill can improve a
-- fallback without touching a person's choice:
--   seat     the kingdom's seat city (Corpora, kingdom boundaries)
--   site     the place's own coordinates
--   state    a park with no coordinates whose state has only one timezone
--   park     an event date with no usable coordinates: its park's timezone
--   kingdom  no better answer: the kingdom's timezone
--   manual   chosen by a person; the backfill never changes it
--
-- On ork_parkday both stay NULL for a day held at the park (it uses the park's).
--
-- Nothing reads these columns yet. Fill them with bin/backfill-timezones.php.
--
-- Idempotent: ADD COLUMN IF NOT EXISTS. Safe before or after the code deploy:
-- the columns are nullable and older code ignores them. Restart the app
-- container afterwards (Yapo caches table schemas for 24 hours).

ALTER TABLE ork_kingdom
  ADD COLUMN IF NOT EXISTS timezone        VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS timezone_source ENUM('seat','manual') NULL DEFAULT NULL;

ALTER TABLE ork_park
  ADD COLUMN IF NOT EXISTS timezone        VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS timezone_source ENUM('site','state','kingdom','manual') NULL DEFAULT NULL;

ALTER TABLE ork_parkday
  ADD COLUMN IF NOT EXISTS timezone        VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS timezone_source ENUM('site','manual') NULL DEFAULT NULL;

ALTER TABLE ork_event_calendardetail
  ADD COLUMN IF NOT EXISTS timezone        VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS timezone_source ENUM('site','park','kingdom','manual') NULL DEFAULT NULL;
