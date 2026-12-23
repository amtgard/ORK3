-- Voting module: elections and althings for kingdoms and parks.
--
-- One file, safe to re-run. It replaces the five migrations the feature branch
-- carried while it was being built; the ADD COLUMN IF NOT EXISTS block at the
-- end brings a database that ran any of those five up to date.
--
-- Every datetime here is written by the app in UTC (class.VotingClock.php),
-- never by the database clock. The current_timestamp() defaults are only a
-- safety net.
--
-- After applying, run `docker restart ork3-php8-app` to clear the APCu schema
-- cache, and refresh the PHPUnit sandbox with
-- `bin/ork-db deploy-sandbox --force-refresh --yes`.

CREATE TABLE IF NOT EXISTS `ork_voting_event` (
    `voting_event_id` int(11) NOT NULL AUTO_INCREMENT,
    `event_type` ENUM('election','althing') NOT NULL,
    `scope_type` ENUM('kingdom','park') NOT NULL,
    `scope_id` int(11) NOT NULL,
    `title` varchar(255) NOT NULL,
    `description` text DEFAULT NULL,
    `start_date` datetime NOT NULL,
    `end_date` datetime NOT NULL,
    `anonymous_to_runner` tinyint(1) NOT NULL DEFAULT 0,
    `hide_results_from_candidate_runners` tinyint(1) NOT NULL DEFAULT 1,
    `allow_provisional` tinyint(1) NOT NULL DEFAULT 1,
    `status` ENUM('draft','open','closed','published','unpublished','cancelled') NOT NULL DEFAULT 'draft',
    `published_at` datetime DEFAULT NULL,
    `published_by_mundane_id` int(11) DEFAULT NULL,
    `tally_snapshot` longtext DEFAULT NULL,
    `eligible_count` int(11) NOT NULL DEFAULT 0,
    `ballots_cast` int(11) NOT NULL DEFAULT 0,
    `created_by_mundane_id` int(11) NOT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `reopened_at` datetime DEFAULT NULL,
    `reopened_by_mundane_id` int(11) DEFAULT NULL,
    `quorum_count` int(11) NOT NULL DEFAULT 0,
    `quorum_fraction` decimal(5,4) DEFAULT NULL,
    `quorum_overridden_at` datetime DEFAULT NULL,
    `quorum_overridden_by_mundane_id` int(11) DEFAULT NULL,
    `quorum_override_note` text DEFAULT NULL,
    PRIMARY KEY (`voting_event_id`),
    KEY `scope_status_end` (`scope_type`, `scope_id`, `status`, `end_date`),
    KEY `created_by` (`created_by_mundane_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_voting_runner` (
    `voting_event_id` int(11) NOT NULL,
    `mundane_id` int(11) NOT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`voting_event_id`, `mundane_id`),
    KEY `mundane_id` (`mundane_id`),
    CONSTRAINT `fk_vt_runner_event` FOREIGN KEY (`voting_event_id`) REFERENCES `ork_voting_event` (`voting_event_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_voting_race` (
    `voting_race_id` int(11) NOT NULL AUTO_INCREMENT,
    `voting_event_id` int(11) NOT NULL,
    `race_type` ENUM('position','yesno','multichoice') NOT NULL,
    `voting_mode` ENUM('majority','plurality','irv') NOT NULL DEFAULT 'plurality',
    `title` varchar(255) NOT NULL,
    `rationale` text DEFAULT NULL,
    `position_id` int(11) DEFAULT NULL,
    `allow_abstain` tinyint(1) NOT NULL DEFAULT 1,
    `allow_none_of_above` tinyint(1) NOT NULL DEFAULT 0,
    `nota_counts_as` ENUM('no','abstain') DEFAULT NULL,
    `is_non_binding` tinyint(1) NOT NULL DEFAULT 0,
    `display_order` int(11) NOT NULL DEFAULT 0,
    `tie_resolved_winner_choice_id` int(11) DEFAULT NULL,
    `tie_resolution_note` text DEFAULT NULL,
    `tie_resolution_at` datetime DEFAULT NULL,
    `tie_resolved_by_mundane_id` int(11) DEFAULT NULL,
    `original_title` varchar(255) DEFAULT NULL,
    `original_rationale` text DEFAULT NULL,
    `majority_denominator` ENUM('choice_votes','ballots_cast') NOT NULL DEFAULT 'choice_votes',
    `no_majority_resolution` ENUM('override','runoff') DEFAULT NULL,
    `no_majority_winner_choice_id` int(11) DEFAULT NULL,
    `runoff_event_id` int(11) DEFAULT NULL,
    `no_majority_note` text DEFAULT NULL,
    `no_majority_resolved_at` datetime DEFAULT NULL,
    `no_majority_resolved_by_mundane_id` int(11) DEFAULT NULL,
    PRIMARY KEY (`voting_race_id`),
    KEY `event_order` (`voting_event_id`, `display_order`),
    CONSTRAINT `fk_vt_race_event` FOREIGN KEY (`voting_event_id`) REFERENCES `ork_voting_event` (`voting_event_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_voting_choice` (
    `voting_choice_id` int(11) NOT NULL AUTO_INCREMENT,
    `voting_race_id` int(11) NOT NULL,
    `candidate_mundane_id` int(11) DEFAULT NULL,
    `label` varchar(255) NOT NULL,
    `display_order` int(11) NOT NULL DEFAULT 0,
    `withdrawn_at` datetime DEFAULT NULL,
    `withdrawn_by_mundane_id` int(11) DEFAULT NULL,
    `original_label` varchar(255) DEFAULT NULL,
    PRIMARY KEY (`voting_choice_id`),
    KEY `race_order` (`voting_race_id`, `display_order`),
    KEY `candidate` (`candidate_mundane_id`),
    CONSTRAINT `fk_vt_choice_race` FOREIGN KEY (`voting_race_id`) REFERENCES `ork_voting_race` (`voting_race_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_voting_ballot` (
    `voting_ballot_id` int(11) NOT NULL AUTO_INCREMENT,
    `voting_event_id` int(11) NOT NULL,
    `voter_mundane_id` int(11) NOT NULL,
    `is_provisional` tinyint(1) NOT NULL DEFAULT 0,
    `provisional_released_at` datetime DEFAULT NULL,
    `provisional_released_by_mundane_id` int(11) DEFAULT NULL,
    `entered_by_runner_id` int(11) DEFAULT NULL,
    `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
    `superseded_by_ballot_id` int(11) DEFAULT NULL,
    `runner_notice_ack_at` datetime DEFAULT NULL,
    PRIMARY KEY (`voting_ballot_id`),
    KEY `event_voter_super` (`voting_event_id`, `voter_mundane_id`, `superseded_by_ballot_id`),
    KEY `event_provisional` (`voting_event_id`, `is_provisional`),
    CONSTRAINT `fk_vt_ballot_event` FOREIGN KEY (`voting_event_id`) REFERENCES `ork_voting_event` (`voting_event_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_voting_active_ballot` (
    `voting_event_id` int(11) NOT NULL,
    `voter_mundane_id` int(11) NOT NULL,
    `voting_ballot_id` int(11) NOT NULL,
    PRIMARY KEY (`voting_event_id`, `voter_mundane_id`),
    KEY `ballot` (`voting_ballot_id`),
    CONSTRAINT `fk_vt_active_event` FOREIGN KEY (`voting_event_id`) REFERENCES `ork_voting_event` (`voting_event_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_vt_active_ballot` FOREIGN KEY (`voting_ballot_id`) REFERENCES `ork_voting_ballot` (`voting_ballot_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_voting_vote` (
    `voting_vote_id` int(11) NOT NULL AUTO_INCREMENT,
    `voting_ballot_id` int(11) NOT NULL,
    `voting_race_id` int(11) NOT NULL,
    `voting_choice_id` int(11) DEFAULT NULL,
    `rank` int(11) DEFAULT NULL,
    `is_abstain` tinyint(1) NOT NULL DEFAULT 0,
    `is_none_of_above` tinyint(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`voting_vote_id`),
    KEY `race_ballot` (`voting_race_id`, `voting_ballot_id`),
    KEY `ballot_race` (`voting_ballot_id`, `voting_race_id`),
    CONSTRAINT `fk_vt_vote_ballot` FOREIGN KEY (`voting_ballot_id`) REFERENCES `ork_voting_ballot` (`voting_ballot_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_vt_vote_race` FOREIGN KEY (`voting_race_id`) REFERENCES `ork_voting_race` (`voting_race_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_voting_audit` (
    `voting_audit_id` int(11) NOT NULL AUTO_INCREMENT,
    `voting_event_id` int(11) NOT NULL,
    `actor_mundane_id` int(11) DEFAULT NULL,
    `action` varchar(64) NOT NULL,
    `detail` longtext DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`voting_audit_id`),
    KEY `event_created` (`voting_event_id`, `created_at`),
    KEY `actor` (`actor_mundane_id`),
    CONSTRAINT `fk_vt_audit_event` FOREIGN KEY (`voting_event_id`) REFERENCES `ork_voting_event` (`voting_event_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_voting_eligibility_snapshot` (
    `voting_event_id` int(11) NOT NULL,
    `mundane_id` int(11) NOT NULL,
    `eligible` tinyint(1) NOT NULL,
    `was_provisional` tinyint(1) NOT NULL DEFAULT 0,
    `source_rules` longtext DEFAULT NULL,
    `evaluated_at` datetime NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`voting_event_id`, `mundane_id`),
    KEY `mundane_id` (`mundane_id`),
    CONSTRAINT `fk_vt_snap_event` FOREIGN KEY (`voting_event_id`) REFERENCES `ork_voting_event` (`voting_event_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A race whose votes were discarded while voting was paused, per voter who had
-- voted in it: that voter needs to vote in the race again. The row goes when
-- they do. (A race a voter simply left blank is NOT listed here.)
CREATE TABLE IF NOT EXISTS `ork_voting_revote` (
    `voting_event_id` int(11) NOT NULL,
    `voter_mundane_id` int(11) NOT NULL,
    `voting_race_id` int(11) NOT NULL,
    `created_at` datetime NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`voting_event_id`, `voter_mundane_id`, `voting_race_id`),
    KEY `voter` (`voter_mundane_id`),
    KEY `race` (`voting_race_id`),
    CONSTRAINT `fk_vt_revote_event` FOREIGN KEY (`voting_event_id`) REFERENCES `ork_voting_event` (`voting_event_id`) ON DELETE CASCADE,
    CONSTRAINT `fk_vt_revote_race` FOREIGN KEY (`voting_race_id`) REFERENCES `ork_voting_race` (`voting_race_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Staged rollout: online voting is off for a kingdom (and its parks) until an
-- ORK administrator switches it on from that kingdom's Elections & Althings page.
CREATE TABLE IF NOT EXISTS `ork_voting_kingdom` (
    `kingdom_id` int(11) NOT NULL,
    `enabled` tinyint(1) NOT NULL DEFAULT 0,
    `changed_by_mundane_id` int(11) DEFAULT NULL,
    `changed_at` datetime DEFAULT NULL,
    PRIMARY KEY (`kingdom_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Bring an older feature-branch database up to date (no-ops on a new one) ──

ALTER TABLE `ork_voting_event`
    MODIFY COLUMN `status` ENUM('draft','open','closed','published','unpublished','cancelled') NOT NULL DEFAULT 'draft',
    ADD COLUMN IF NOT EXISTS `eligible_count` int(11) NOT NULL DEFAULT 0 AFTER `tally_snapshot`,
    ADD COLUMN IF NOT EXISTS `ballots_cast` int(11) NOT NULL DEFAULT 0 AFTER `eligible_count`,
    ADD COLUMN IF NOT EXISTS `reopened_at` datetime DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `reopened_by_mundane_id` int(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `quorum_count` int(11) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `quorum_fraction` decimal(5,4) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `quorum_overridden_at` datetime DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `quorum_overridden_by_mundane_id` int(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `quorum_override_note` text DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `paper_ballots` int(11) NOT NULL DEFAULT 0 AFTER `ballots_cast`,
    ADD COLUMN IF NOT EXISTS `ready_at` datetime DEFAULT NULL COMMENT 'officer marked the draft ready; only then may it open by itself',
    ADD COLUMN IF NOT EXISTS `ready_by_mundane_id` int(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `first_opened_at` datetime DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `closed_at` datetime DEFAULT NULL COMMENT 'when voting really ended',
    ADD COLUMN IF NOT EXISTS `electorate_frozen_at` datetime DEFAULT NULL COMMENT 'eligible_count and the snapshot rows were fixed',
    ADD COLUMN IF NOT EXISTS `provisional_reviewed_at` datetime DEFAULT NULL COMMENT 'every provisional ballot decided; results may be shown to managers',
    ADD COLUMN IF NOT EXISTS `cancelled_at` datetime DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `cancelled_by_mundane_id` int(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `cancel_reason` text DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `runoff_from_race_id` int(11) DEFAULT NULL,
    ADD INDEX IF NOT EXISTS `status_dates` (`status`, `start_date`, `end_date`);

ALTER TABLE `ork_voting_race`
    ADD COLUMN IF NOT EXISTS `original_title` varchar(255) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `original_rationale` text DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `majority_denominator` ENUM('choice_votes','ballots_cast') NOT NULL DEFAULT 'choice_votes',
    ADD COLUMN IF NOT EXISTS `no_majority_resolution` ENUM('override','runoff') DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `no_majority_winner_choice_id` int(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `runoff_event_id` int(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `no_majority_note` text DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `no_majority_resolved_at` datetime DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `no_majority_resolved_by_mundane_id` int(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `tie_resolved_outcome` ENUM('pass','fail') DEFAULT NULL COMMENT 'tied Yes/No question decided by an officer',
    ADD COLUMN IF NOT EXISTS `eliminations` longtext DEFAULT NULL COMMENT 'JSON: officer decisions on last-place ties in a ranked count',
    ADD COLUMN IF NOT EXISTS `ballot_kind` varchar(12) DEFAULT NULL COMMENT 'confidence|ranked|single as of the last opening';

ALTER TABLE `ork_voting_choice`
    ADD COLUMN IF NOT EXISTS `withdrawn_at` datetime DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `withdrawn_by_mundane_id` int(11) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `original_label` varchar(255) DEFAULT NULL;

-- voter_provisional and superseded_by back the profile banner, which runs on
-- every view of your own profile.
ALTER TABLE `ork_voting_ballot`
    ADD COLUMN IF NOT EXISTS `runner_notice_ack_at` datetime DEFAULT NULL AFTER `superseded_by_ballot_id`,
    ADD COLUMN IF NOT EXISTS `entry_reason` varchar(255) DEFAULT NULL COMMENT 'why a manager typed in this paper ballot',
    ADD COLUMN IF NOT EXISTS `provisional_rejected_at` datetime DEFAULT NULL COMMENT 'a manager decided not to count it',
    ADD INDEX IF NOT EXISTS `voter_provisional` (`voter_mundane_id`, `is_provisional`, `superseded_by_ballot_id`),
    ADD INDEX IF NOT EXISTS `superseded_by` (`superseded_by_ballot_id`);
