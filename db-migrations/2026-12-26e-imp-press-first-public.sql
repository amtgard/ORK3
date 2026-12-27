-- ORK3 — IMP Press Kit: when an item first went public
-- =============================================================================
-- ork_imp_press_item.first_public_at (UTC) is stamped when a press item goes
-- live for the public, and set to the start time of a scheduled one. Once that
-- time has passed, the item's link says "withdrawn or has expired" after it
-- comes down. NULL, or a time still to come, means the public never saw it, so
-- its link stays a plain 404 that says nothing.
--
-- No backfill: a row published before this column existed keeps the 404 until
-- it is published again.
--
-- Idempotent: ADD COLUMN IF NOT EXISTS is a no-op on re-run. DDL only.
ALTER TABLE `ork_imp_press_item`
  ADD COLUMN IF NOT EXISTS `first_public_at` DATETIME NULL DEFAULT NULL AFTER `published_at`;
