-- ork_participant_mundane had no index on participant_id, so every tournament list
-- re-read the whole table once per tournament (the home page stalled for minutes).
-- Additive and safe to re-run.
ALTER TABLE ork_participant_mundane ADD INDEX IF NOT EXISTS idx_participant_mundane_participant (participant_id);
