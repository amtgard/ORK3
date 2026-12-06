-- Uniqueness backstops for the tournament registration / assignment races (#40, #99, #100).
--
-- Runs AFTER the tables + columns it constrains exist:
--   ork_point_score          (2026-05-28-add-points-bracket.sql)
--   ork_participant.participant_number (2026-03-18-participant-number.sql)
--   ork_participant_teams.team_number  (2026-06-01-team-registration.sql)
--
-- DATA MODEL: registration rows and per-bracket entrant rows share one table each,
-- distinguished by bracket_id (NULL = tournament-level registration, NOT NULL = bracket
-- entrant), and they intentionally SHARE the same participant_number / team_number across
-- brackets. A plain UNIQUE(tournament_id, participant_number) is therefore impossible on
-- the combined table. We enforce:
--   * registration-scoped uniqueness via a nullable generated column narrowed to the
--     bracket_id-IS-NULL rows (yapo never writes nullable/generated columns, so INSERT
--     paths are unaffected), and
--   * per-bracket entrant uniqueness via a composite index; the bracket_id-IS-NULL
--     registration rows carry a NULL in the key tuple and are excluded from enforcement.
-- ork_participant is MyISAM (its START TRANSACTION guard is a no-op), so these indexes are
-- the only real backstop for the number-allocation race. The lib layer is being updated
-- to catch the resulting duplicate-key errors and retry.
--
-- PRE-FLIGHT, THEN REFUSE OR APPLY (no deletes):
-- An earlier version of this file DELETEd "duplicate" rows before adding the indexes. That
-- could remove a real registrant (two different players who raced to the same number look
-- like duplicates), and it aborted half-way through on legacy data, after some deletes had
-- already run. This version deletes nothing. It first counts every row that would violate
-- one of the five unique keys below, using exactly the key each index enforces:
--   A  ork_point_score        (bracket_id, participant_id, round)                uq_cell
--   B  ork_participant        (tournament_id, bracket_id, participant_number)    entrant rows
--                             (bracket_id NOT NULL, participant_number > 0)
--   C  ork_participant        (tournament_id, participant_number)                registration rows
--                             (bracket_id IS NULL, participant_number > 0)
--   D  ork_participant_teams  (tournament_id, bracket_id, team_number)          bracket team rows
--                             (bracket_id NOT NULL; team_number 0 counts too: the index does)
--   E  ork_participant_teams  (tournament_id, team_number)                      registration teams
--                             (bracket_id IS NULL, team_number > 0)
-- If any exist it prints them (one row per offending row, with whether anything references
-- it) and stops with SIGNAL before changing ANYTHING. Fix those rows by hand (see
-- docs/tournament-readiness/release-runbook.md, "If the unique-constraints pre-flight
-- refuses"), then run the file again. If none exist, the ALTERs below cannot hit a
-- duplicate key, so the file cannot stop half-way.
--
-- Expected on production: zero. The module never ran there, so ork_point_score and
-- ork_participant_teams are new and empty, there are no registration rows (bracket_id IS
-- NULL is new), and 2026-03-18-participant-number.sql numbers a player's second entry in
-- the same legacy bracket separately.
--
-- Idempotent: once the indexes exist no duplicates can exist, the pre-flight passes and
-- every column/index add is IF NOT EXISTS.

-- =====================================================================================
-- PRE-FLIGHT (read-only)
-- =====================================================================================
DROP TEMPORARY TABLE IF EXISTS _uq_offenders;
CREATE TEMPORARY TABLE _uq_offenders (
  check_name  VARCHAR(40) NOT NULL,
  table_name  VARCHAR(40) NOT NULL,
  row_id      INT         NOT NULL,
  tournament_id INT       NULL,
  bracket_id  INT         NULL,
  dup_key     VARCHAR(80) NOT NULL,
  referenced  VARCHAR(60) NOT NULL
);

-- A: duplicate point-score cells
INSERT INTO _uq_offenders
SELECT 'A point_score cell', 'ork_point_score', ps.point_score_id, NULL, ps.bracket_id,
       CONCAT('participant ', ps.participant_id, ', round ', ps.round), '-'
FROM ork_point_score ps
JOIN (
  SELECT bracket_id, participant_id, round
  FROM ork_point_score
  GROUP BY bracket_id, participant_id, round
  HAVING COUNT(*) > 1
) d ON d.bracket_id = ps.bracket_id AND d.participant_id = ps.participant_id AND d.round = ps.round;

-- B: two bracket entrants with the same number in one bracket
INSERT INTO _uq_offenders
SELECT 'B bracket entrant number', 'ork_participant', p.participant_id, p.tournament_id, p.bracket_id,
       CONCAT('participant_number ', p.participant_number),
       IF(EXISTS (SELECT 1 FROM ork_match WHERE participant_1_id = p.participant_id OR participant_2_id = p.participant_id)
          OR EXISTS (SELECT 1 FROM ork_seed WHERE participant_id = p.participant_id)
          OR EXISTS (SELECT 1 FROM ork_point_score WHERE participant_id = p.participant_id),
          'yes (match/seed/score)', 'no')
FROM ork_participant p
JOIN (
  SELECT tournament_id, bracket_id, participant_number
  FROM ork_participant
  WHERE bracket_id IS NOT NULL AND participant_number > 0
  GROUP BY tournament_id, bracket_id, participant_number
  HAVING COUNT(*) > 1
) d ON d.tournament_id = p.tournament_id AND d.bracket_id = p.bracket_id
   AND d.participant_number = p.participant_number;

-- C: two tournament registrations with the same number
INSERT INTO _uq_offenders
SELECT 'C registration number', 'ork_participant', p.participant_id, p.tournament_id, NULL,
       CONCAT('participant_number ', p.participant_number),
       IF(EXISTS (SELECT 1 FROM ork_match WHERE participant_1_id = p.participant_id OR participant_2_id = p.participant_id)
          OR EXISTS (SELECT 1 FROM ork_seed WHERE participant_id = p.participant_id)
          OR EXISTS (SELECT 1 FROM ork_point_score WHERE participant_id = p.participant_id),
          'yes (match/seed/score)', 'no')
FROM ork_participant p
JOIN (
  SELECT tournament_id, participant_number
  FROM ork_participant
  WHERE bracket_id IS NULL AND participant_number > 0
  GROUP BY tournament_id, participant_number
  HAVING COUNT(*) > 1
) d ON d.tournament_id = p.tournament_id AND d.participant_number = p.participant_number
WHERE p.bracket_id IS NULL;

-- D: two teams with the same team_number in one bracket
INSERT INTO _uq_offenders
SELECT 'D bracket team number', 'ork_participant_teams', t.team_id, t.tournament_id, t.bracket_id,
       CONCAT('team_number ', t.team_number),
       IF(EXISTS (SELECT 1 FROM ork_participant_team_members WHERE team_id = t.team_id),
          'yes (roster members)', 'no')
FROM ork_participant_teams t
JOIN (
  SELECT tournament_id, bracket_id, team_number
  FROM ork_participant_teams
  WHERE bracket_id IS NOT NULL
  GROUP BY tournament_id, bracket_id, team_number
  HAVING COUNT(*) > 1
) d ON d.tournament_id = t.tournament_id AND d.bracket_id = t.bracket_id
   AND d.team_number = t.team_number;

-- E: two registration teams with the same team_number
INSERT INTO _uq_offenders
SELECT 'E registration team number', 'ork_participant_teams', t.team_id, t.tournament_id, NULL,
       CONCAT('team_number ', t.team_number),
       IF(EXISTS (SELECT 1 FROM ork_participant_team_members WHERE team_id = t.team_id),
          'yes (roster members)', 'no')
FROM ork_participant_teams t
JOIN (
  SELECT tournament_id, team_number
  FROM ork_participant_teams
  WHERE bracket_id IS NULL AND team_number > 0
  GROUP BY tournament_id, team_number
  HAVING COUNT(*) > 1
) d ON d.tournament_id = t.tournament_id AND d.team_number = t.team_number
WHERE t.bracket_id IS NULL;

SET @uq_offenders := (SELECT COUNT(*) FROM _uq_offenders);

-- Report (prints only when something is wrong).
SELECT check_name, table_name, row_id, tournament_id, bracket_id, dup_key, referenced
FROM _uq_offenders
ORDER BY check_name, tournament_id, bracket_id, dup_key, row_id;

SET @sql := IF(@uq_offenders > 0,
  -- Kept under 128 characters (MESSAGE_TEXT limit); the rows are in the report above.
  CONCAT('SIGNAL SQLSTATE ''45000'' SET MESSAGE_TEXT = ''REFUSED, NOTHING CHANGED: ', @uq_offenders,
         ' duplicate row(s) listed above. Fix them (release-runbook.md), then re-run.'''),
  'SELECT ''unique-constraints pre-flight OK: no duplicate rows, applying indexes'' AS note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

DROP TEMPORARY TABLE IF EXISTS _uq_offenders;

-- =====================================================================================
-- ork_point_score — one score cell per (bracket, participant, round)  [#40]
-- (The CREATE TABLE already declares uq_cell; this repairs any table created without it.)
-- =====================================================================================
ALTER TABLE ork_point_score
  ADD UNIQUE INDEX IF NOT EXISTS uq_cell (bracket_id, participant_id, round);

-- =====================================================================================
-- ork_participant — per-bracket entrant uniqueness [#100] + registration-scoped [#99]
-- =====================================================================================
-- Team brackets store one ork_participant identity row per team with participant_number = 0
-- (teams are uniqued via ork_participant_teams.team_number), so the entrant index must
-- exclude number = 0 rows as well as bracket_id-IS-NULL registration rows. A generated
-- column narrows enforcement to real individual entrants (bracket_id NOT NULL AND number > 0).
-- The registration-scoped generated column is NULL except on registration rows
-- (bracket_id IS NULL, number > 0), so its UNIQUE index enforces one registration per number
-- per tournament only.
-- Both generated columns and both unique indexes are added in a SINGLE ALTER so the large
-- ork_participant table is rewritten only ONCE. MariaDB applies the ADD COLUMNs before the
-- ADD INDEXes within one statement, so the indexes can reference the generated columns
-- created in the same ALTER. All adds are guarded with IF NOT EXISTS, so a re-run is a no-op.
ALTER TABLE ork_participant
  ADD COLUMN IF NOT EXISTS entrant_number_uk INT
    AS (IF(bracket_id IS NOT NULL AND participant_number > 0, participant_number, NULL)) PERSISTENT,
  ADD COLUMN IF NOT EXISTS reg_number_uk INT
    AS (IF(bracket_id IS NULL AND participant_number > 0, participant_number, NULL)) PERSISTENT,
  ADD UNIQUE INDEX IF NOT EXISTS uq_participant_bracket_number
    (tournament_id, bracket_id, entrant_number_uk),
  ADD UNIQUE INDEX IF NOT EXISTS uq_participant_reg_number (tournament_id, reg_number_uk);

-- =====================================================================================
-- ork_participant_teams — per-bracket entrant + registration-scoped uniqueness  [#99/#100]
-- =====================================================================================
-- Per-bracket index [#100] + registration-scoped column and index [#99] are added in a
-- SINGLE ALTER so ork_participant_teams is rewritten only ONCE. IF NOT EXISTS on every add
-- keeps a re-run a no-op.
ALTER TABLE ork_participant_teams
  ADD COLUMN IF NOT EXISTS reg_team_number_uk INT
    AS (IF(bracket_id IS NULL AND team_number > 0, team_number, NULL)) PERSISTENT,
  ADD UNIQUE INDEX IF NOT EXISTS uq_pteams_bracket_number
    (tournament_id, bracket_id, team_number),
  ADD UNIQUE INDEX IF NOT EXISTS uq_pteams_reg_number (tournament_id, reg_team_number_uk);
