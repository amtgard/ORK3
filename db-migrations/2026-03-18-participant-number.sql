-- Add participant_number: auto-increments per tournament, same person across brackets keeps same number

-- FIRST APPLY ONLY: capture whether the column already existed BEFORE the ADD COLUMN.
-- The backfill below runs only when it did not (the legacy, never-migrated shape). On any
-- re-run the column exists and the backfill is skipped entirely. This matters because the
-- module's own team rows legitimately carry participant_number = 0, so a tournament holding
-- only team rows looks "never numbered"; numbering it would turn its teams into individual
-- registrants.
SET @had_pnum := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'ork_participant'
    AND column_name = 'participant_number'
);

ALTER TABLE ork_participant ADD COLUMN IF NOT EXISTS participant_number INT NOT NULL DEFAULT 0;

-- Backfill: each distinct person per tournament gets a sequential number ordered by first appearance
-- Person identity = mundane_id (if linked) else unique per participant_id
--
-- LEGACY SHAPES (pre-module data, which production has):
--   * The same player entered TWICE in ONE bracket (two ork_participant rows, often both with
--     matches). Giving both rows one number would put the same number twice in that bracket,
--     which 2026-07-14-tournament-unique-constraints.sql cannot accept and cannot safely merge.
--     So identity is (player, nth entry in that bracket): a player's first entry in every
--     bracket shares one number, a second entry in the same bracket gets its own number.
--   * Legacy team brackets (ork_bracket.participants = 'team') hang several players off one
--     ork_participant row. That row is a team, not a person, so it keeps participant_number = 0,
--     the module's convention for team rows (excluded from the entrant unique key, and skipped
--     by ensureRegistrant's "this player already has a number" lookup, so a member registering
--     later gets a fresh number instead of borrowing the team's).
--   * A participant row with several participant_mundane rows uses the lowest mundane_id,
--     so each row gets exactly one identity (the old LEFT JOIN could match it twice).
--
-- RE-RUN SAFETY: this is a ONE-TIME legacy backfill, gated on @had_pnum = 0 (first apply).
-- As a second guard it is also scoped to tournaments with no numbered row yet, so the
-- numbering (1..N per tournament) is internally consistent and cannot violate
-- uq_participant_reg_number / uq_participant_bracket_number.

CREATE TEMPORARY TABLE _pident AS
SELECT
    p.participant_id,
    p.tournament_id,
    p.bracket_id,
    CASE
        WHEN pmx.mid IS NULL THEN CONCAT('p', p.participant_id)
        ELSE CONCAT('m', pmx.mid)
    END AS ident
FROM ork_participant p
LEFT JOIN ork_bracket b ON b.bracket_id = p.bracket_id
LEFT JOIN (
    SELECT participant_id, MIN(NULLIF(mundane_id, 0)) AS mid
    FROM ork_participant_mundane
    GROUP BY participant_id
) pmx ON pmx.participant_id = p.participant_id
WHERE @had_pnum = 0
  AND NOT (b.participants <=> 'team')
  AND p.tournament_id NOT IN (
    SELECT tournament_id FROM ork_participant WHERE participant_number > 0
  );

-- person_key = identity + which entry of that identity in this bracket it is (1st, 2nd, ...).
CREATE TEMPORARY TABLE _pkey AS
SELECT
    participant_id,
    tournament_id,
    CONCAT(ident, '#', ROW_NUMBER() OVER (PARTITION BY tournament_id, bracket_id, ident
                                          ORDER BY participant_id)) AS person_key
FROM _pident;

CREATE TEMPORARY TABLE _pnum AS
SELECT
    tournament_id,
    person_key,
    ROW_NUMBER() OVER (PARTITION BY tournament_id ORDER BY MIN(participant_id)) AS num
FROM _pkey
GROUP BY tournament_id, person_key;

UPDATE ork_participant p
JOIN _pkey k ON k.participant_id = p.participant_id
JOIN _pnum m ON m.tournament_id = k.tournament_id AND m.person_key = k.person_key
SET p.participant_number = m.num
WHERE p.participant_number = 0;

DROP TEMPORARY TABLE IF EXISTS _pnum;
DROP TEMPORARY TABLE IF EXISTS _pkey;
DROP TEMPORARY TABLE IF EXISTS _pident;
