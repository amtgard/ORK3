-- Digital waivers: provider waiver ids are unique per owning kingdom, not globally.
-- Up to 23 kingdoms each have their own SmartWaiver / WaiverForever account, so two accounts can
-- legitimately issue the same id. Idempotent: the index is only rebuilt when it lacks kingdom_id.
SET @has_kid := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ork_waiver' AND INDEX_NAME = 'uq_provider_waiver' AND COLUMN_NAME = 'kingdom_id');
SET @ddl := IF(@has_kid = 0,
    'ALTER TABLE ork_waiver DROP INDEX uq_provider_waiver, ADD UNIQUE KEY uq_provider_waiver (source, kingdom_id, provider_waiver_id)',
    'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
