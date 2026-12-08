-- ORK3 — IMP suite shell: hub acknowledgements
-- =============================================================================
-- The IMP suite frame (header, navigation, home page) remembers what a person
-- has already seen or dismissed, so the home page stops nudging them.
--
-- Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
-- principality = (k,0), park = (k,p).
--
-- ork_imp_user_mark    a person's own acknowledgements, not tied to a scope
--                      (reports_seen: takedown-report outcomes seen up to
--                      marked_at)
-- ork_imp_scope_mark   a person's marks on one scope (checklist_dismissed,
--                      team_reviewed with the stale-grant signature in detail);
--                      deleted for a park that moves kingdoms
--
-- mark is a VARCHAR checked against ImpSuite::USER_MARKS / SCOPE_MARKS, not an
-- ENUM, so a new nudge needs no ALTER.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS only. No seeds, no foreign keys, no
-- change to any existing table. Safe to re-run.

-- A person's own shell marks (not tied to a scope).
--   reports_seen   the person has seen their takedown-report outcomes up to marked_at
CREATE TABLE IF NOT EXISTS ork_imp_user_mark (
  mundane_id INT NOT NULL,
  mark       VARCHAR(24) NOT NULL,
  marked_at  DATETIME NOT NULL,
  PRIMARY KEY (mundane_id, mark)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A person's marks on one scope (kingdom_id, park_id as everywhere in IMP).
--   checklist_dismissed   this person closed the first-run checklist for the scope
--   team_reviewed         this manager confirmed the member list; detail = signature
--                         of the stale-grant set at that moment (see ImpSuite::teamReview)
CREATE TABLE IF NOT EXISTS ork_imp_scope_mark (
  kingdom_id INT NOT NULL,
  park_id    INT NOT NULL,
  mundane_id INT NOT NULL,
  mark       VARCHAR(24) NOT NULL,
  detail     VARCHAR(64) NOT NULL DEFAULT '',
  marked_at  DATETIME NOT NULL,
  PRIMARY KEY (kingdom_id, park_id, mundane_id, mark),
  KEY idx_imp_scope_mark_mark (kingdom_id, park_id, mark, marked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
