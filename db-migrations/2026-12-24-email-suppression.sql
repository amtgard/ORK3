-- Addresses the ORK has stopped mailing because Amazon SES reported a bounce or
-- a spam complaint (EmailFeedback). About the address, not the player: several
-- players may share one, and a new address starts clean. Times are UTC.
CREATE TABLE IF NOT EXISTS ork_email_suppression (
    address_hash  CHAR(64)     NOT NULL,            -- SHA-256 of the address in lower case; the address itself is not kept
    reason        ENUM('bounce','complaint') NOT NULL, -- 'bounce' stops queued mail, 'complaint' only optional mail
    detail        VARCHAR(60)  NOT NULL DEFAULT '', -- what SES called it, e.g. 'NoEmail'
    reported_at   DATETIME     NOT NULL,            -- the latest report
    lifted_at     DATETIME     NULL DEFAULT NULL,   -- when a player asked us to try again; NULL = in force
    PRIMARY KEY (address_hash, reason),
    KEY idx_reported (reported_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
