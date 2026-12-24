-- Players who registered on the site, so the "we missed you" email
-- (MissedYouEmail) goes to new players only, and once ever. This is the lasting
-- record: ork_mail_queue forgets a message after 90 days.
CREATE TABLE IF NOT EXISTS ork_new_player_email (
    mundane_id     INT UNSIGNED NOT NULL,
    registered_at  DATETIME     NOT NULL,
    missed_you_at  DATETIME     NULL,             -- when it was queued; never cleared
    PRIMARY KEY (mundane_id),
    KEY idx_missed_you (missed_you_at, registered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
