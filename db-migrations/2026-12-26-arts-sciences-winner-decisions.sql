-- A&S competitions: a person confirms every award before the results are published.
--
-- min_judges             how many judges must finish scoring an entry before it can be suggested for
--                        an award. Defaults to 1: every scored entry counts, as before.
-- ork_as_award_decision  the winners an officer confirmed for an award. winners is a JSON list of
--                        {"Key": "e12" (entry) or "p5" (participant), "Place": 1}; an empty list is
--                        "no winner". basis fingerprints the suggestion and scores it was made from,
--                        so a decision is asked for again when those change.
-- Idempotent.
ALTER TABLE `ork_as_competition`
    ADD COLUMN IF NOT EXISTS `min_judges` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `aggregation_method`;

CREATE TABLE IF NOT EXISTS `ork_as_award_decision` (
    `award_id` INT NOT NULL,
    `competition_id` INT NOT NULL,
    `winners` TEXT NOT NULL,
    `note` VARCHAR(500) NOT NULL DEFAULT '',
    `basis` CHAR(64) NOT NULL,
    `decided_by` INT NOT NULL DEFAULT 0,
    `decided_at` DATETIME NOT NULL,
    PRIMARY KEY (`award_id`),
    KEY `idx_competition` (`competition_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
