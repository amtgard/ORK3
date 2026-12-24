-- Contact form: when a visitor's message was passed on, and nothing about what
-- it said. Used only to stop one person flooding the officers; rows are deleted
-- after two days. sender_hash is a keyed hash of the network address.
CREATE TABLE IF NOT EXISTS `ork_cms_contact_log` (
  `contact_id` INT NOT NULL AUTO_INCREMENT,
  `scope_type` ENUM('kingdom','park') NOT NULL,
  `scope_id` INT NOT NULL,
  `sender_hash` CHAR(64) NOT NULL,
  `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`contact_id`),
  KEY `sender` (`sender_hash`, `sent_at`),
  KEY `scope` (`scope_type`, `scope_id`, `sent_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The one-line notice across the top of a site. One per site; ends by itself.
CREATE TABLE IF NOT EXISTS `ork_cms_notice` (
  `scope_type` ENUM('global','kingdom','park') NOT NULL,
  `scope_id` INT NOT NULL,
  `body` VARCHAR(160) NOT NULL,
  `ends_at` DATETIME NULL DEFAULT NULL,
  `updated_by` INT NOT NULL DEFAULT 0,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`scope_type`, `scope_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
