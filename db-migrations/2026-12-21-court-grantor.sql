-- The planned grantor of a court's awards: one for the whole court, and an optional
-- one per award line. Both NULL is the automatic answer: a line follows its court,
-- and a court follows its Monarch.
--
-- Planned, not captured: ork_court_award.given_by_mundane_id is still who actually
-- gave the award, written when the line is granted. grantor_scope and grantor_role
-- record the seat the person was picked from, for the pill; 'other' has no seat.
--
-- Idempotent.

ALTER TABLE `ork_court`
  ADD COLUMN IF NOT EXISTS `grantor_mundane_id` int(11) DEFAULT NULL AFTER `giver_snapshot`,
  ADD COLUMN IF NOT EXISTS `grantor_scope` enum('kingdom','park','other') DEFAULT NULL AFTER `grantor_mundane_id`,
  ADD COLUMN IF NOT EXISTS `grantor_role` varchar(40) DEFAULT NULL AFTER `grantor_scope`;

ALTER TABLE `ork_court_award`
  ADD COLUMN IF NOT EXISTS `grantor_mundane_id` int(11) DEFAULT NULL AFTER `given_by_mundane_id`,
  ADD COLUMN IF NOT EXISTS `grantor_scope` enum('kingdom','park','other') DEFAULT NULL AFTER `grantor_mundane_id`,
  ADD COLUMN IF NOT EXISTS `grantor_role` varchar(40) DEFAULT NULL AFTER `grantor_scope`;
