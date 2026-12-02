-- API v2 (Phase 3 W-21): open qualification test attempts.
-- An open attempt binds the questions served to a player (and each question's answer options as served) until the player
-- submits. One row per (player, kingdom, test type): opening a new attempt replaces the old row, and submitting deletes it.
-- The completed attempt is written to ork_qual_attempt by QualTest::recordAttempt, as on the website.
-- Deploy BEFORE the code that serves POST /api/v2/kingdoms/{kingdom_id}/qual-tests/{type}/attempts.
-- Additive only (CREATE TABLE IF NOT EXISTS, a new table); safe to apply repeatedly.

CREATE TABLE IF NOT EXISTS ork_qual_open_attempt (
  qual_open_attempt_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  player_id INT UNSIGNED NOT NULL,
  kingdom_id INT UNSIGNED NOT NULL,
  test_type ENUM('reeve','corpora') NOT NULL,
  question_ids TEXT NOT NULL,                 -- JSON array of the served qual_question_ids, in the order served
  served_answers TEXT NOT NULL,               -- JSON object: qual_question_id => {"mode": "single"|"multi", "answer_ids": [qual_answer_id, ...]} as served
  checks_used SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  PRIMARY KEY (qual_open_attempt_id),
  UNIQUE KEY uq_player_kingdom_type (player_id, kingdom_id, test_type),
  KEY ix_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
