-- Dues and Treasury integration: index for listing a park's dues by the day they were recorded
-- 2026-12-22
ALTER TABLE `ork_dues` ADD INDEX IF NOT EXISTS `ix_park_created` (`park_id`, `created_on`);
