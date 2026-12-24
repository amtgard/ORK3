-- Email Designer (EmailDesign). The welcome and "we missed you" emails are built
-- in, and have a row only once someone edits them or turns them off.
CREATE TABLE IF NOT EXISTS ork_email_design (
    type          VARCHAR(40)  NOT NULL,             -- 'welcome', 'missed_you' or 'custom_...'; the type used in EmailPreference
    live          TINYINT(1)   NOT NULL DEFAULT 0,   -- 1 = being sent
    draft         MEDIUMTEXT   NOT NULL,             -- the design being edited, as JSON
    published     MEDIUMTEXT   NULL,                 -- the design being sent; NULL = never published, or a built-in as it came
    revision      INT UNSIGNED NOT NULL DEFAULT 1,   -- goes up on every save, so two editors cannot overwrite each other
    updated_by    INT UNSIGNED NOT NULL,
    updated_at    DATETIME     NOT NULL,
    published_at  DATETIME     NULL,
    PRIMARY KEY (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
