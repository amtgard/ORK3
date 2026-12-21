-- Digital waivers, round 2 (spec §15-§17): stored waiver expiry beside the legacy
-- flag (read through Waiver::activeSql, no job needed), the WaiverForever mode,
-- and what ORK records about each provider waiver (template, version, signer,
-- channel, provider state) plus provider-minted intent references.
ALTER TABLE ork_mundane
  ADD COLUMN IF NOT EXISTS waiver_expires DATE NULL DEFAULT NULL;

ALTER TABLE ork_waiver_config
  MODIFY COLUMN mode ENUM('none','manual','link','smartwaiver','waiverforever') NOT NULL DEFAULT 'none',
  ADD COLUMN IF NOT EXISTS provider_meta_json TEXT NULL;          -- non-secret provider bookkeeping (webhook subscriptions, last delivery)

ALTER TABLE ork_waiver
  MODIFY COLUMN source ENUM('legacy','manual','link','smartwaiver','waiverforever') NOT NULL,
  ADD COLUMN IF NOT EXISTS template_id         VARCHAR(64)  NULL,
  ADD COLUMN IF NOT EXISTS template_version    VARCHAR(64)  NULL,
  ADD COLUMN IF NOT EXISTS signer_name         VARCHAR(100) NULL, -- officers only (D28)
  ADD COLUMN IF NOT EXISTS ingest_via          ENUM('webhook','poll','sweep','sync') NULL,
  ADD COLUMN IF NOT EXISTS provider_status     VARCHAR(16)  NULL, -- accepted|pending|revoked|missing
  ADD COLUMN IF NOT EXISTS provider_checked_at DATETIME     NULL;

ALTER TABLE ork_waiver_intent
  ADD COLUMN IF NOT EXISTS provider_ref VARCHAR(128) NULL,        -- provider-minted key, e.g. WaiverForever tracking_id
  ADD KEY IF NOT EXISTS idx_provider_ref (provider, provider_ref);
