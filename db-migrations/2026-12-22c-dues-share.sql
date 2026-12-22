-- Dues Share
-- 2026-12-22
-- ork_dues_share holds each kingdom's share settings. ork_dues_payment.share_percent is the rate a payment
-- was recorded at; NULL marks a payment from before this, which keeps its kingdom_share amount.

CREATE TABLE IF NOT EXISTS `ork_dues_share` (
  `kingdom_id`     int(11)      NOT NULL,
  `enabled`        tinyint(1)   NOT NULL DEFAULT 0,
  `percent`        decimal(5,2) NOT NULL DEFAULT 0.00,
  `level_percents` text         NOT NULL,
  `updated_by`     int(11)      NOT NULL,
  `updated_at`     datetime     NOT NULL,
  PRIMARY KEY (`kingdom_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `ork_dues_payment` ADD COLUMN IF NOT EXISTS `share_percent` decimal(5,2) DEFAULT NULL AFTER `kingdom_share`;
