-- Email preferences (EmailPreference). Every optional email starts ON: a row in
-- ork_email_optout means the player turned that type off. Essential mail
-- (password resets, sign-in codes) is never looked up here.
CREATE TABLE IF NOT EXISTS ork_email_optout (
    mundane_id  INT UNSIGNED NOT NULL,
    type        VARCHAR(40)  NOT NULL,            -- a key of EmailPreference::TYPES, or '*' = every optional type, future ones too
    source      VARCHAR(20)  NOT NULL,            -- 'profile' or 'unsubscribe'
    created_at  DATETIME     NOT NULL,
    PRIMARY KEY (mundane_id, type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The token in a player's unsubscribe links. It can only turn email off. Kept for
-- good, so a link in an old message still works; after a merge one player may have several.
CREATE TABLE IF NOT EXISTS ork_email_unsubscribe (
    token       CHAR(32)     NOT NULL,
    mundane_id  INT UNSIGNED NOT NULL,
    created_at  DATETIME     NOT NULL,
    PRIMARY KEY (token),
    KEY idx_mundane (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
