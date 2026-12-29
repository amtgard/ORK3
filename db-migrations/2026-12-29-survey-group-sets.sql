-- Survey crosstabs explorer: saved group sets.
-- Purpose:
--   * ork_survey_group_set — a player's own named splits for the crosstabs
--     explorer (Survey/crosstabs/{id}), e.g. "Battle ranks and knights",
--     reusable on any survey they manage. `splits` is a JSON list of one or
--     two SurveyPlayerSplit filters; it holds no survey data and no answers.
-- DDL only, no data. Idempotent; safe to re-run.

CREATE TABLE IF NOT EXISTS ork_survey_group_set (
  group_set_id INT NOT NULL AUTO_INCREMENT,
  mundane_id   INT NOT NULL,
  name         VARCHAR(80) NOT NULL,
  splits       TEXT NOT NULL,
  updated_at   DATETIME NOT NULL,
  PRIMARY KEY (group_set_id),
  UNIQUE KEY uq_mundane_name (mundane_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
