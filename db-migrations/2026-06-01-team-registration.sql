-- Tournament-level team registration: an ork_participant_teams row with
-- bracket_id IS NULL is a team registered to the tournament but not yet assigned
-- to any bracket. Mirrors the individual registration model (ork_participant).
ALTER TABLE ork_participant_teams MODIFY bracket_id INT(11) NULL DEFAULT NULL;
-- Tournament-stable team identity, shared across every bracket the team is in.
ALTER TABLE ork_participant_teams ADD COLUMN IF NOT EXISTS team_number INT(11) NOT NULL DEFAULT 0;
ALTER TABLE ork_participant_teams ADD INDEX IF NOT EXISTS idx_pteams_tourn_number (tournament_id, team_number);

-- Backfill: team rows created before this column existed (2026-03-30-participant-teams.sql)
-- all land on the DEFAULT 0. The app numbers teams 1..N per tournament (MAX+1), so 0 means
-- "never numbered". Left at 0, two teams in one bracket share (tournament, bracket, 0) and
-- 2026-07-14-tournament-unique-constraints.sql cannot add uq_pteams_bracket_number.
-- Give each still-unnumbered team row its own number after the tournament's current highest.
-- (This is ork_participant_teams.team_number, not ork_participant.participant_number: the
-- team's ork_participant row keeps participant_number = 0. team_number cannot stay 0,
-- because uq_pteams_bracket_number covers (tournament, bracket, team_number) including 0.)
-- Each row gets a distinct number: there is no reliable way to tell that two old per-bracket
-- rows were the same team, and a wrong merge would be worse than two numbers.
-- Production has no ork_participant_teams rows before this release (the table is new), so
-- this only touches dev/staging data. Re-run safe: only team_number = 0 rows are touched,
-- numbering starts above the tournament's existing maximum, and it is a no-op once none are 0.
CREATE TEMPORARY TABLE _tnum AS
SELECT
    t.team_id,
    COALESCE(mx.max_num, 0)
      + ROW_NUMBER() OVER (PARTITION BY t.tournament_id ORDER BY t.team_id) AS new_num
FROM ork_participant_teams t
LEFT JOIN (
    SELECT tournament_id, MAX(team_number) AS max_num
    FROM ork_participant_teams
    GROUP BY tournament_id
) mx ON mx.tournament_id = t.tournament_id
WHERE t.team_number = 0;

UPDATE ork_participant_teams t
JOIN _tnum n ON n.team_id = t.team_id
SET t.team_number = n.new_num
WHERE t.team_number = 0;

DROP TEMPORARY TABLE IF EXISTS _tnum;
