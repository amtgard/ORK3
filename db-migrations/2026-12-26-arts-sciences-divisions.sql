-- A&S competitions: divisions (Novice, Dragonmaster, ...) replace the novice checkbox.
--
-- ork_as_division      a tier of a competition. caps is a JSON object of ladder award_id => the highest
--                      rank an artisan may hold on it, e.g. {"24":5,"25":5}; '{}' is open to everyone.
-- as_entry.division_id the division an entry is judged in; NULL = none.
--
-- The self-declared novice marks go. Awards that relied on them get ladder limits instead: Owl (24),
-- Dragon (25) and Garber (26) at 5 or under, which is ArtsSciences::NOVICE_CAPS. An award that shut
-- novices out has no counterpart and is open to everyone.
-- Idempotent.
CREATE TABLE IF NOT EXISTS `ork_as_division` (
    `division_id` INT NOT NULL AUTO_INCREMENT,
    `competition_id` INT NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `description` VARCHAR(500) NOT NULL DEFAULT '',
    `caps` VARCHAR(255) NOT NULL DEFAULT '{}',
    `sort_order` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`division_id`),
    UNIQUE KEY `uq_competition_name` (`competition_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `ork_as_entry`
    ADD COLUMN IF NOT EXISTS `division_id` INT NULL DEFAULT NULL;

-- Added back for a moment on a second run, so the statements below still parse.
ALTER TABLE `ork_as_award`
    ADD COLUMN IF NOT EXISTS `novice_only` TINYINT(1) NOT NULL DEFAULT 0;

UPDATE `ork_as_award`
SET `rules` = REPLACE(REPLACE(`rules`,
        '{"kind":"novice","value":"only"}', '{"kind":"ladder_caps","caps":{"24":5,"25":5,"26":5}}'),
        '{"kind":"novice","value":"exclude"}', '{"kind":"has_score"}')
WHERE `rules` LIKE '%"kind":"novice"%';

-- Awards older than the rules column keep the rule their type stood for (legacy_preset_to_rules).
-- best_novice needs nothing here: without rules it already means the limits above.
UPDATE `ork_as_award`
SET `rules` = CONCAT('{"preset":"', `award_type`, '","eligibility":[',
        CASE `award_type`
            WHEN 'best_in_field' THEN CONCAT('{"kind":"field","field_taxonomy_id":', COALESCE(`field_taxonomy_id`, 0), '}')
            WHEN 'best_in_category' THEN CONCAT('{"kind":"category","category_taxonomy_id":', COALESCE(`field_taxonomy_id`, 0), '}')
            ELSE '' END,
        '],"ranking":',
        CASE `award_type`
            WHEN 'best_documentation' THEN '{"mode":"criterion_only","criterion_id":"documentation"}'
            WHEN 'best_x_of_y' THEN CONCAT('{"mode":"top_n_per_participant","n":', GREATEST(1, COALESCE(`top_n`, 5)), '}')
            ELSE '{"mode":"single_best"}' END,
        IF(`award_type` = 'best_x_of_y', CONCAT(',"diversity":{"min_fields":', COALESCE(`min_distinct_fields`, 0),
            ',"min_categories":', COALESCE(`min_distinct_categories`, 0), '}'), ''),
        ',"tiebreakers":[],"winners":{"mode":"single"}}')
WHERE `novice_only` = 1 AND `rules` IS NULL AND `award_type` <> 'best_novice';

UPDATE `ork_as_award`
SET `rules` = JSON_ARRAY_APPEND(JSON_INSERT(`rules`, '$.eligibility', JSON_ARRAY()),
        '$.eligibility', JSON_COMPACT('{"kind":"ladder_caps","caps":{"24":5,"25":5,"26":5}}'))
WHERE `novice_only` = 1 AND `rules` IS NOT NULL AND `rules` NOT LIKE '%"ladder_caps"%';

UPDATE `ork_as_preset_award`
SET `payload_json` = REPLACE(REPLACE(`payload_json`,
        '{"kind":"novice","value":"only"}', '{"kind":"ladder_caps","caps":{"24":5,"25":5,"26":5}}'),
        '{"kind":"novice","value":"exclude"}', '{"kind":"has_score"}')
WHERE `payload_json` LIKE '%"kind":"novice"%';

ALTER TABLE `ork_as_award` DROP COLUMN IF EXISTS `novice_only`;
ALTER TABLE `ork_as_participant` DROP COLUMN IF EXISTS `is_novice`;
