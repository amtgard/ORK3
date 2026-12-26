-- Outbound email waiting to be sent (MailQueue; bin/send-mail-queue.php).
-- The address is not stored: it is read from ork_mundane when the message goes
-- out. Never queue a password or a sign-in code: the body is kept in plain text.
CREATE TABLE IF NOT EXISTS ork_mail_queue (
    mail_id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mundane_id       INT UNSIGNED NOT NULL,            -- who receives it
    type             VARCHAR(40)  NOT NULL,            -- what kind of message, e.g. 'rec_granted'
    dedupe_key       VARCHAR(120) NULL DEFAULT NULL,   -- a second message with the same key is ignored
    subject          VARCHAR(255) NOT NULL,
    html             MEDIUMTEXT   NOT NULL,
    body_text        MEDIUMTEXT   NOT NULL,            -- '' = derived from html
    unsubscribe_url  VARCHAR(255) NOT NULL DEFAULT '', -- '' = essential mail, which has no way out
    status           ENUM('queued','sending','sent','skipped','failed') NOT NULL DEFAULT 'queued',
    attempts         TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at  DATETIME NOT NULL,
    last_error       VARCHAR(255) NULL DEFAULT NULL,
    created_at       DATETIME NOT NULL,
    finished_at      DATETIME NULL DEFAULT NULL,       -- when it was sent, skipped or given up on
    PRIMARY KEY (mail_id),
    UNIQUE KEY uq_dedupe_key (dedupe_key),
    KEY idx_due (status, next_attempt_at),
    KEY idx_mundane (mundane_id),
    KEY idx_finished (finished_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
