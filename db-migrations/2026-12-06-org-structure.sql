-- Org structure: bodies (councils/committees), seats (a tree of positions per
-- body) and holders (who sits in a seat, with dates), plus per-player
-- visibility consent.
--
-- org_consent is separate from ork_mundane_design.show_* because those columns
-- are NOT NULL DEFAULT 0 and cannot represent "unset". An absent org_consent
-- row, or a NULL column, means unset.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS. InnoDB / utf8mb4. No destructive ops.

CREATE TABLE IF NOT EXISTS `ork_org_body` (
  `body_id`    int(11)      NOT NULL AUTO_INCREMENT,
  `scope_type` enum('global','kingdom','park') NOT NULL DEFAULT 'global',
  `scope_id`   int(11)      NOT NULL DEFAULT 0,
  `name`       varchar(160) NOT NULL,
  `slug`       varchar(160) NOT NULL,
  `sort`       int(11)      NOT NULL DEFAULT 0,
  PRIMARY KEY (`body_id`),
  UNIQUE KEY `uq_org_body_scope_slug` (`scope_type`,`scope_id`,`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_org_seat` (
  `seat_id`            int(11)      NOT NULL AUTO_INCREMENT,
  `body_id`            int(11)      NOT NULL,
  `parent_seat_id`     int(11)      DEFAULT NULL,
  `scope_type`         enum('global','kingdom','park') NOT NULL DEFAULT 'global',
  `scope_id`           int(11)      NOT NULL DEFAULT 0,
  `title`              varchar(160) NOT NULL,
  `sort`               int(11)      NOT NULL DEFAULT 0,
  `holder_mode`        enum('manual','officer') NOT NULL DEFAULT 'manual',
  `officer_role`       varchar(40)  DEFAULT NULL,
  `officer_kingdom_id` int(11)      DEFAULT NULL,
  `can_edit_subtree`   tinyint(1)   NOT NULL DEFAULT 0,
  `public_office`      tinyint(1)   NOT NULL DEFAULT 0,
  `contact_email`      varchar(190) DEFAULT NULL,
  PRIMARY KEY (`seat_id`),
  KEY `idx_org_seat_body` (`body_id`),
  KEY `idx_org_seat_parent` (`parent_seat_id`),
  CONSTRAINT `fk_org_seat_body` FOREIGN KEY (`body_id`) REFERENCES `ork_org_body` (`body_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_org_seat_parent` FOREIGN KEY (`parent_seat_id`) REFERENCES `ork_org_seat` (`seat_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_org_holder` (
  `holder_id`    int(11)      NOT NULL AUTO_INCREMENT,
  `seat_id`      int(11)      NOT NULL,
  `mundane_id`   int(11)      NOT NULL,
  `start_date`   date         NOT NULL,
  `end_date`     date         DEFAULT NULL,
  `contact_mode` enum('none','seat','personal') NOT NULL DEFAULT 'none',
  `photo_url`    varchar(255) NOT NULL DEFAULT '',
  `bio`          text         DEFAULT NULL,
  PRIMARY KEY (`holder_id`),
  KEY `idx_org_holder_seat_end` (`seat_id`,`end_date`),
  KEY `idx_org_holder_mundane` (`mundane_id`),
  CONSTRAINT `fk_org_holder_seat` FOREIGN KEY (`seat_id`) REFERENCES `ork_org_seat` (`seat_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_org_holder_mundane` FOREIGN KEY (`mundane_id`) REFERENCES `ork_mundane` (`mundane_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ork_org_consent` (
  `mundane_id`    int(11)    NOT NULL,
  `name_consent`  tinyint(1) DEFAULT NULL,
  `email_consent` tinyint(1) DEFAULT NULL,
  PRIMARY KEY (`mundane_id`),
  CONSTRAINT `fk_org_consent_mundane` FOREIGN KEY (`mundane_id`) REFERENCES `ork_mundane` (`mundane_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
