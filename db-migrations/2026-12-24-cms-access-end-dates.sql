-- OGRE access can end on a date. NULL = no end date (everything granted before this).
-- Access is still honoured on the end date itself and stops the day after.
ALTER TABLE `ork_cms_grant`
  ADD COLUMN IF NOT EXISTS `ends_on` DATE NULL DEFAULT NULL AFTER `granted_by`;
