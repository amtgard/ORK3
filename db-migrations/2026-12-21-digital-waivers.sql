-- Digital waivers: per-kingdom provider configuration, one row per signing
-- event (history kept), and the short-lived sign intents that tie a provider
-- waiver back to an ORK player. ork_mundane.waivered stays the flag every
-- report reads; Waiver::recompute() is its only writer.
CREATE TABLE IF NOT EXISTS ork_waiver_config (
    kingdom_id        INT NOT NULL,
    mode              ENUM('none','manual','link','smartwaiver') NOT NULL DEFAULT 'none',
    expire_days       SMALLINT UNSIGNED NULL DEFAULT 365,      -- NULL = never expires
    warn_days         SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    park_move_policy  ENUM('keep','clear') NOT NULL DEFAULT 'keep',
    instructions      VARCHAR(1000) NOT NULL DEFAULT '',
    settings_json     TEXT NULL,                               -- non-secret per-mode settings
    secrets_enc       TEXT NULL,                               -- SecretBox blob of the secret settings
    webhook_nonce     INT UNSIGNED NOT NULL DEFAULT 1,         -- bump to rotate the webhook URL
    legacy_dated_at   DATETIME NULL,                           -- when undated rows were dated from today (D2)
    last_sync_at      DATETIME NULL,
    last_error        VARCHAR(255) NULL,
    last_error_at     DATETIME NULL,
    updated_by        INT NOT NULL DEFAULT 0,
    created_at        DATETIME NOT NULL,
    updated_at        DATETIME NOT NULL,
    PRIMARY KEY (kingdom_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_waiver (
    waiver_id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    mundane_id          INT NOT NULL,
    kingdom_id          INT NOT NULL,                          -- the player's kingdom when recorded
    park_id             INT NOT NULL DEFAULT 0,
    source              ENUM('legacy','manual','link','smartwaiver') NOT NULL,
    status              ENUM('pending','active','superseded','expired','revoked','rejected') NOT NULL,
    confirm_method      ENUM('legacy','officer','upload','self_attest','provider') NOT NULL,
    provider_waiver_id  VARCHAR(64) NULL,
    reference           VARCHAR(128) NULL,                     -- e.g. SmartWaiver externalId ork_{mid}_{nonce}
    intent_id           INT UNSIGNED NULL,
    signed_at           DATETIME NULL,                         -- NULL for legacy rows
    expires_on          DATE NULL,                             -- NULL = never
    is_minor            TINYINT(1) NOT NULL DEFAULT 0,
    guardian_name       VARCHAR(100) NULL,
    verified_by         INT NULL,
    verified_at         DATETIME NULL,
    status_reason       VARCHAR(40) NULL,                      -- revoke/reject reason: officer|reset|park_move|minor_expired|...
    notified_stage      TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- WaiverNotice::stageFor() last notified
    created_by          INT NOT NULL DEFAULT 0,                -- 0 = system/provider/token
    created_at          DATETIME NOT NULL,
    updated_at          DATETIME NOT NULL,
    PRIMARY KEY (waiver_id),
    UNIQUE KEY uq_provider_waiver (source, provider_waiver_id),
    KEY idx_player (mundane_id, kingdom_id, status, expires_on),
    KEY idx_kingdom_status (kingdom_id, status, expires_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_waiver_intent (
    intent_id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nonce                CHAR(16) NOT NULL,                    -- bin2hex(random_bytes(8))
    mundane_id           INT NOT NULL,
    kingdom_id           INT NOT NULL,
    park_id              INT NOT NULL DEFAULT 0,
    provider             VARCHAR(20) NOT NULL,
    template_id          VARCHAR(64) NOT NULL DEFAULT '',
    redirect_url         VARCHAR(512) NULL,
    redirect_expires_at  DATETIME NULL,
    via                  ENUM('profile','selfreg','qr_player','qr_static') NOT NULL DEFAULT 'profile',
    completed_waiver_id  INT UNSIGNED NULL,
    created_at           DATETIME NOT NULL,
    PRIMARY KEY (intent_id),
    UNIQUE KEY uq_nonce (nonce),
    KEY idx_player_open (mundane_id, kingdom_id, completed_waiver_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
