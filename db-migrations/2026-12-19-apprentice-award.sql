-- 2026-12-19: Apprentice becomes a standard associate peerage (Paragon -> Apprentice chain),
-- on par with Squire / Page / Man-At-Arms.
--   1. Promote the existing plain system award "Apprentice" (peerage 'None') to peerage
--      'Apprentice'; if no such row exists (fresh install), insert it.
--   2. Mark kingdom awards named exactly "Apprentice" as titles (class 15, same as Squire).
--      Custom-named mappings (e.g. "Apprentice Healer") keep their own flags.
--   3. Give every kingdom a standard "Apprentice" kingdom award, as for Squire.
-- The 'Apprentice' ENUM value already exists (2018-06-18-crown-points.sql). Idempotent.

UPDATE ork_award
SET peerage = 'Apprentice', is_title = 1, title_class = 15
WHERE name = 'Apprentice' AND peerage = 'None'
  AND NOT EXISTS (SELECT 1 FROM (SELECT award_id FROM ork_award WHERE peerage = 'Apprentice') x);

INSERT INTO ork_award (name, is_ladder, is_title, title_class, peerage, officer_role)
SELECT 'Apprentice', 0, 1, 15, 'Apprentice', 'none'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM (SELECT award_id FROM ork_award WHERE peerage = 'Apprentice') x);

UPDATE ork_kingdomaward ka
JOIN ork_award a ON a.award_id = ka.award_id AND a.peerage = 'Apprentice'
SET ka.is_title = 1, ka.title_class = 15
WHERE ka.name = 'Apprentice';

INSERT INTO ork_kingdomaward (kingdom_id, award_id, name, is_title, title_class)
SELECT k.kingdom_id, a.award_id, a.name, a.is_title, a.title_class
FROM ork_kingdom k
JOIN ork_award a ON a.peerage = 'Apprentice'
WHERE NOT EXISTS (
    SELECT 1 FROM ork_kingdomaward ka
    WHERE ka.kingdom_id = k.kingdom_id AND ka.award_id = a.award_id
      AND (ka.name = 'Apprentice' OR ka.is_title = 1)
);
