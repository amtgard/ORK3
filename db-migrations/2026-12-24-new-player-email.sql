-- Players who registered on the site, so automatic email about lapsing
-- (PlayerEmails) goes to new players only.
CREATE TABLE IF NOT EXISTS ork_new_player_email (
    mundane_id       INT UNSIGNED NOT NULL,
    registered_at    DATETIME     NOT NULL,
    self_registered  TINYINT(1)   NOT NULL DEFAULT 0,  -- 0 = an officer registered them
    PRIMARY KEY (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Email a player gets once ever, and has had. Kept for good, because ork_mail_queue
-- forgets a message after 90 days. Removed only when the message was skipped unsent.
CREATE TABLE IF NOT EXISTS ork_email_once (
    mundane_id  INT UNSIGNED NOT NULL,
    type        VARCHAR(40)  NOT NULL,
    queued_at   DATETIME     NOT NULL,
    PRIMARY KEY (mundane_id, type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
