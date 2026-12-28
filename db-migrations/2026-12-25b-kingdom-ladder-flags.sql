-- Two kingdom ladders were only ever listed in code
-- (Award::pseudoLadderKingdomAwardIds()) and never flagged in the data, so the Ladder
-- Grid and the award pickers, which read ork_kingdomaward.is_ladder, treat them as plain
-- awards: 7513 Hunter (The Painted Skies), 7531 Order of the Marksman (13 Roads).
--
-- The name test keeps this off an unrelated award on a database with other ids. The
-- other 24 listed ids are already flagged. Idempotent.

UPDATE `ork_kingdomaward`
SET `is_ladder` = 1, `max_level` = IF(`max_level` = 0, 10, `max_level`)
WHERE (`kingdomaward_id` = 7513 AND `name` LIKE '%Hunter%')
   OR (`kingdomaward_id` = 7531 AND `name` LIKE '%Marksman%');
