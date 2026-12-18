-- Dues pay helper utilization: one row each time a member opens the dues-payment
-- modal ('open') or presses its payment button ('cta'). Player-linked on purpose:
-- the conversion measure ("dues recorded within 7 days of a click") needs to match
-- a click to a later ork_dues row. park_id is the member's home park at click time,
-- set server-side. Park officers only ever see aggregates.
CREATE TABLE IF NOT EXISTS ork_dues_pay_click (
    click_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mundane_id  INT UNSIGNED NOT NULL,
    park_id     INT UNSIGNED NOT NULL,
    event       ENUM('open','cta') NOT NULL,
    source      ENUM('banner','profile') NOT NULL,
    cta_type    VARCHAR(20) NOT NULL DEFAULT '',
    clicked_at  DATETIME NOT NULL,
    PRIMARY KEY (click_id),
    KEY idx_park_time (park_id, clicked_at),
    KEY idx_mundane_time (mundane_id, clicked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
