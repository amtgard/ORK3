-- Cancel or postpone one occurrence of an event without deleting it, so the page,
-- its RSVPs and its history stay, and everyone who follows the link sees why.
-- Kept on the occurrence (not on ork_event.status, which is draft | published for
-- the whole event): calling off this year's date must not touch next year's.
-- Deploy BEFORE the code that reads these columns. DDL only, idempotent.
ALTER TABLE ork_event_calendardetail
    ADD COLUMN IF NOT EXISTS occurrence_status ENUM('scheduled','cancelled','postponed') NOT NULL DEFAULT 'scheduled',
    ADD COLUMN IF NOT EXISTS status_note VARCHAR(500) NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS status_changed_at DATETIME NULL DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS status_changed_by INT NULL DEFAULT NULL;
