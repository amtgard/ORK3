-- Beltline self-service: write-in custom alias titles. A player may type their
-- own title (e.g. "Valkyrie-at-Arms") instead of picking one from the kingdom's
-- list. The request keeps the typed text (custom_name) and the base rank award
-- it counts as (alias_award_id: Squire, Man-at-Arms, Page or Apprentice); on
-- confirm the ork_awards row is written exactly like an officer's Custom Title
-- row (award_id = the shared Custom Title award, kingdomaward_id = the
-- associate kingdom's Custom Title, custom_name, alias_award_id).
-- Both columns are NULL-safe for existing rows: custom_name '' / alias NULL
-- means a normal kingdom title. Idempotent.
ALTER TABLE ork_beltline_request
    ADD COLUMN IF NOT EXISTS custom_name    VARCHAR(100) NOT NULL DEFAULT '' AFTER kingdomaward_id,
    ADD COLUMN IF NOT EXISTS alias_award_id INT NULL DEFAULT NULL AFTER custom_name;
