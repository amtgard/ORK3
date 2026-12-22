-- Dues and Treasury integration
-- 2026-12-22
-- ork_dues_payment links one dues record to the money entry (or says why there is none)

CREATE TABLE `ork_dues_payment` (
  `id`                int(11)       NOT NULL AUTO_INCREMENT,
  `dues_id`           int(11)       NOT NULL,
  `entry_id`          int(11)       DEFAULT NULL,
  `refund_entry_id`   int(11)       DEFAULT NULL,
  `no_entry_reason`   enum('','free','counted','other') NOT NULL DEFAULT '',
  `kingdom_share`     decimal(12,2) NOT NULL DEFAULT 0.00,
  `accepted`          enum('','dues_only','money_only') NOT NULL DEFAULT '',
  `revoked_with_void` tinyint(1)    NOT NULL DEFAULT 0,
  `request_key`       varchar(64)   DEFAULT NULL,
  `created_by`        int(11)       NOT NULL,
  `created_at`        datetime      NOT NULL,
  `updated_at`        datetime      DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_dues` (`dues_id`),
  UNIQUE KEY `ux_entry` (`entry_id`),
  UNIQUE KEY `ux_refund` (`refund_entry_id`),
  UNIQUE KEY `ux_request` (`request_key`),
  CONSTRAINT `ck_dues_payment_outcome` CHECK ((`entry_id` IS NULL) = (`no_entry_reason` <> ''))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ork_treasury_transfer links a park payment to the kingdom receipt that confirms it

CREATE TABLE `ork_treasury_transfer` (
  `id`               int(11)  NOT NULL AUTO_INCREMENT,
  `park_entry_id`    int(11)  NOT NULL,
  `kingdom_entry_id` int(11)  NOT NULL,
  `created_by`       int(11)  NOT NULL,
  `created_at`       datetime NOT NULL,
  `updated_at`       datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_park_entry` (`park_entry_id`),
  UNIQUE KEY `ux_kingdom_entry` (`kingdom_entry_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
