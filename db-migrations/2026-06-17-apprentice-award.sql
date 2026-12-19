-- 2026-06-17: Seed the global "Apprentice" peerage award (Paragon → Apprentice chain).
-- The 'Apprentice' ENUM value already exists (added 2018-06-18-crown-points.sql);
-- this only inserts the single system award row. Idempotent: re-running is a no-op.
--
-- NOTE: production already carries a plain system award named "Apprentice"
-- (peerage 'None', is_title 0) that some kingdoms map kingdom awards onto. This
-- seed keys on peerage, not name, so it adds a second row rather than promoting
-- that one. Decide before deploying whether to promote the existing row instead.
INSERT INTO ork_award (name, is_ladder, is_title, title_class, peerage, officer_role)
SELECT 'Apprentice', 0, 1, 15, 'Apprentice', 'none'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM ork_award WHERE peerage = 'Apprentice'
);
