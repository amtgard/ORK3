-- Newsletters and announcements sent to a chosen group of players (EmailMailing).
-- Who received one is in ork_mail_queue for 90 days, then only the totals stay.
CREATE TABLE IF NOT EXISTS ork_email_mailing (
    mailing_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    type            VARCHAR(40)  NOT NULL,              -- the design, in ork_email_design
    round           INT UNSIGNED NOT NULL,              -- an address gets a design once a round; sending to everyone again starts a new one
    design          MEDIUMTEXT   NOT NULL,              -- as it was when sent, as JSON
    audience        TEXT         NOT NULL,              -- the rules that choose who gets it, as JSON
    expected        INT UNSIGNED NOT NULL,              -- how many addresses that was at the start
    status          ENUM('sending','done','stopped') NOT NULL DEFAULT 'sending',
    note            VARCHAR(255) NOT NULL DEFAULT '',   -- why it stopped by itself
    last_mundane_id INT UNSIGNED NOT NULL DEFAULT 0,    -- players up to here have been queued
    all_queued      TINYINT(1)   NOT NULL DEFAULT 0,
    queued_at       DATETIME     NOT NULL,              -- when some were last queued
    sent            INT UNSIGNED NOT NULL DEFAULT 0,
    skipped         INT UNSIGNED NOT NULL DEFAULT 0,
    failed          INT UNSIGNED NOT NULL DEFAULT 0,
    started_by      INT UNSIGNED NOT NULL,
    started_at      DATETIME     NOT NULL,
    finished_at     DATETIME     NULL DEFAULT NULL,
    PRIMARY KEY (mailing_id),
    KEY idx_type (type),
    KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE ork_mail_queue
    ADD COLUMN IF NOT EXISTS mailing_id INT UNSIGNED NULL DEFAULT NULL AFTER type; -- set when it is part of a mailing
ALTER TABLE ork_mail_queue
    ADD INDEX IF NOT EXISTS idx_mailing (mailing_id, status);
