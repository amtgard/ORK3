-- Gate Mode: the event payment log, and self-registration links that belong to an event.
-- Deploy BEFORE the code that reads these. DDL only, idempotent.
--
-- One row per ticket. A row is never deleted: a mistake is voided, so the log always
-- adds up to what was taken. ticket_type is the admission type's text, not its id,
-- because saving an event's fees deletes and re-inserts them.
-- request_token + line is what makes a repeated request (double tap, retry on a poor
-- connection) record nothing the second time.
CREATE TABLE IF NOT EXISTS ork_event_payment (
    event_payment_id        INT NOT NULL AUTO_INCREMENT,
    event_calendardetail_id INT NOT NULL,
    mundane_id              INT NOT NULL,
    ticket_type             VARCHAR(100) NOT NULL,
    amount                  DECIMAL(8,2) NOT NULL DEFAULT 0.00,
    method                  ENUM('cash','card','online','other') NOT NULL DEFAULT 'cash',
    note                    VARCHAR(200) NOT NULL DEFAULT '',
    recorded_by             INT NOT NULL,
    recorded_at             DATETIME NOT NULL,
    voided_by               INT NULL DEFAULT NULL,
    voided_at               DATETIME NULL DEFAULT NULL,
    request_token           CHAR(32) NOT NULL,
    line                    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (event_payment_id),
    UNIQUE KEY uq_request_line (request_token, line),
    KEY idx_detail_mundane (event_calendardetail_id, mundane_id),
    KEY idx_mundane (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Set on a link made at an event's gate; NULL on a park's own link.
ALTER TABLE ork_selfreg_link
    ADD COLUMN IF NOT EXISTS event_calendardetail_id INT NULL DEFAULT NULL,
    ADD INDEX IF NOT EXISTS idx_event_detail (event_calendardetail_id);
