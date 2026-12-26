-- A&S competitions: members enter themselves, anonymous competitions can name their entrants once
-- the results are out, and a player can show their competition results on their profile.
--
-- self_entry   defaults to ON: a competition is open for entries, and officers can still add them.
-- reveal_names defaults to OFF: an anonymous competition stays anonymous unless an officer says so.
-- show_as_results defaults to OFF: a player chooses to put placements on their public profile.
-- Idempotent.
ALTER TABLE `ork_as_competition`
    ADD COLUMN IF NOT EXISTS `self_entry` TINYINT(1) NOT NULL DEFAULT 1 AFTER `anonymous_judging`,
    ADD COLUMN IF NOT EXISTS `reveal_names` TINYINT(1) NOT NULL DEFAULT 0 AFTER `self_entry`;

ALTER TABLE `ork_mundane_design`
    ADD COLUMN IF NOT EXISTS `show_as_results` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 AFTER `show_feast_prefs`;
