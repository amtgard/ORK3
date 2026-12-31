-- Beltline self-service: pending association requests (Squire, Man-at-Arms,
-- Lord's Page, Page, Apprentice and their kingdom aliases). A player names
-- someone as their sponsor or associate; the other party confirms or declines
-- from My Amtgard. ork_awards only ever holds confirmed associations: confirm()
-- writes the award row and links it here (awards_id). pending_key is
-- 'sponsor:associate:award' while pending and NULL afterwards, so the unique
-- index allows one open request per pair and rank in either direction.
-- Existing ork_awards rows stand as confirmed; nothing is backfilled.
CREATE TABLE IF NOT EXISTS ork_beltline_request (
    beltline_request_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    sponsor_id          INT UNSIGNED NOT NULL,
    associate_id        INT UNSIGNED NOT NULL,
    requested_by_id     INT UNSIGNED NOT NULL,
    award_id            INT UNSIGNED NOT NULL,
    kingdomaward_id     INT UNSIGNED NOT NULL,
    start_date          DATE NOT NULL,
    note                VARCHAR(400) NOT NULL DEFAULT '',
    status              ENUM('pending','confirmed','declined','withdrawn','expired') NOT NULL DEFAULT 'pending',
    pending_key         VARCHAR(48) NULL DEFAULT NULL,
    notification_id     INT UNSIGNED NULL DEFAULT NULL,
    awards_id           INT NULL DEFAULT NULL,
    created_at          DATETIME NOT NULL,
    expires_at          DATETIME NOT NULL,
    resolved_at         DATETIME NULL DEFAULT NULL,
    resolved_by_id      INT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (beltline_request_id),
    UNIQUE KEY uq_pending (pending_key),
    KEY idx_sponsor_status (sponsor_id, status),
    KEY idx_associate_status (associate_id, status),
    KEY idx_status_expires (status, expires_at),
    KEY idx_requester_created (requested_by_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
