-- Convert ork_participant_mundane and ork_bracket_officiant from MyISAM to InnoDB.
--
-- The tournament module saves an entrant (ork_participant, InnoDB) and their player link
-- (ork_participant_mundane) in one transaction. On a MyISAM link table a rollback or a
-- deadlock retry undid the entrant but kept the link, leaving a link to a participant that
-- does not exist; deleting a bracket or tournament had the same gap for its officiants.
--
-- !! MAINTENANCE WINDOW !! Each ALTER rebuilds its table and blocks writes while it runs.
-- Run it in the same window as 2026-07-22-tournament-innodb-conversion.sql.
--
-- Idempotent: an ENGINE change is a no-op when the table is already InnoDB (or absent), and
-- the cleanup finds nothing once it has run.

SET @eng := (SELECT ENGINE FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = 'ork_participant_mundane');
SET @sql := IF(@eng = 'MyISAM', 'ALTER TABLE ork_participant_mundane ENGINE=InnoDB',
               'SELECT ''ork_participant_mundane already InnoDB or absent'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @eng := (SELECT ENGINE FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = 'ork_bracket_officiant');
SET @sql := IF(@eng = 'MyISAM', 'ALTER TABLE ork_bracket_officiant ENGINE=InnoDB',
               'SELECT ''ork_bracket_officiant already InnoDB or absent'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Remove links whose participant row does not exist. Only that case: such a link names no
-- entrant, bracket result or seed, and every reader joins it through ork_participant, so it
-- is never shown. Legacy links are what tie old results to player profiles, so a link whose
-- participant exists is always kept, even when its tournament, bracket or player is missing.
DELETE pm FROM ork_participant_mundane pm
  LEFT JOIN ork_participant p ON p.participant_id = pm.participant_id
  WHERE p.participant_id IS NULL;
