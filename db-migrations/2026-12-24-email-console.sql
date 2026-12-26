-- Which emails are turned on or off (EmailSwitch). For the ORK no row means
-- on. For a kingdom, which chooses for its own players, no row means off and not yet reviewed.
CREATE TABLE IF NOT EXISTS ork_email_switch (
    kingdom_id  INT UNSIGNED NOT NULL,             -- 0 = the whole ORK
    type        VARCHAR(40)  NOT NULL,             -- as in EmailPreference, or '*' for all but password resets and codes
    enabled     TINYINT(1)   NOT NULL,
    changed_by  INT UNSIGNED NOT NULL,
    changed_at  DATETIME     NOT NULL,
    PRIMARY KEY (kingdom_id, type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- How each part of sending email last went (EmailStatus). One row per part.
CREATE TABLE IF NOT EXISTS ork_email_job (
    job        VARCHAR(40)  NOT NULL,              -- 'queue', 'daily', 'password_reset' or 'sign_in_code'
    ok_at      DATETIME     NULL DEFAULT NULL,
    failed_at  DATETIME     NULL DEFAULT NULL,
    error      VARCHAR(255) NOT NULL DEFAULT '',   -- of the last failure; never holds an address
    PRIMARY KEY (job)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
