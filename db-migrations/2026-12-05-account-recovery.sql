-- Account Helper: in-person account recovery codes. An officer who may edit a
-- player issues a 15-minute code from Update Account; the player scans it and
-- sets a new password, optionally a new username, and an email. Only the
-- SHA-256 of the 48-hex token is stored. Issuing a new code deletes the
-- player's open ones; used_at marks a redeemed code (single use).
CREATE TABLE IF NOT EXISTS ork_account_recovery (
    recovery_id  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mundane_id   INT UNSIGNED NOT NULL,
    token_hash   CHAR(64) NOT NULL,
    created_by   INT UNSIGNED NOT NULL,
    created_at   DATETIME NOT NULL,
    expires_at   DATETIME NOT NULL,
    used_at      DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (recovery_id),
    UNIQUE KEY uq_token_hash (token_hash),
    KEY idx_mundane_open (mundane_id, used_at, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
