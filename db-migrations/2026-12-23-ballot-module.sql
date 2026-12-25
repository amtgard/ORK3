-- Elections and Althings schema.
-- Purpose: officer elections, Althings with votable items, and the corpora
-- change proposals an Althing votes on. See
-- docs/superpowers/specs/2026-12-23-elections-and-althings-design.md.
-- Secrecy: ork_ballot_roll records WHO voted; ork_ballot_cast records WHAT was
-- voted. They share no key, no row order and no timestamp, and must never gain one.
-- Idempotent: every statement is CREATE TABLE IF NOT EXISTS; safe to re-run.

CREATE TABLE IF NOT EXISTS ork_ballot (
  ballot_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kind              ENUM('election','althing') NOT NULL,
  scope_type        ENUM('kingdom','park') NOT NULL,
  scope_id          INT NOT NULL,
  title             VARCHAR(160) NOT NULL,
  description_md    TEXT NULL,
  status            ENUM('draft','posted','open','closed','certified','cancelled') NOT NULL DEFAULT 'draft',
  declare_open_at   DATETIME NULL,             -- elections: declarations window
  declare_close_at  DATETIME NULL,
  meeting_at        DATETIME NULL,             -- althings: a meeting held as well as the online vote, if any
  meeting_place     VARCHAR(200) NULL,
  discussion_url    VARCHAR(300) NULL,
  vote_open_at      DATETIME NULL,
  vote_close_at     DATETIME NULL,
  emergency_basis   VARCHAR(32) NULL,          -- key into BallotRules emergency bases; NULL = standard
  override_note     VARCHAR(500) NULL,         -- why it was posted despite a timing warning
  posted_at         DATETIME NULL,
  opened_at         DATETIME NULL,             -- roll built and voting began
  certified_at      DATETIME NULL,
  created_by        INT NOT NULL,
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  PRIMARY KEY (ballot_id),
  KEY idx_scope (scope_type, scope_id, status),
  KEY idx_status (status, vote_open_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_ballot_item (
  item_id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ballot_id         INT UNSIGNED NOT NULL,
  sort_order        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  item_type         ENUM('office','corpora','motion','confidence','removal','poll','discussion') NOT NULL,
  title             VARCHAR(200) NOT NULL,
  body_md           TEXT NULL,
  office_key        VARCHAR(40) NULL,          -- key into BallotRules offices
  proposal_id       INT UNSIGNED NULL,         -- ork_corpora_proposal
  snapshot_json     MEDIUMTEXT NULL,           -- the proposal exactly as put to the vote
  subject_id        INT NOT NULL DEFAULT 0,    -- confidence/removal: the player it is about
  options_json      TEXT NULL,                 -- poll choices
  threshold         ENUM('majority','two_thirds','plurality') NOT NULL DEFAULT 'majority',
  outcome           ENUM('elected','passed','failed','tied','runoff','no_votes') NULL,
  winner_choice     VARCHAR(24) NULL,          -- the choice key that won
  tiebreak_by       INT NOT NULL DEFAULT 0,
  tiebreak_note     VARCHAR(300) NULL,
  counts_json       TEXT NULL,                 -- certified tally
  seated_at         DATETIME NULL,
  PRIMARY KEY (item_id),
  KEY idx_ballot (ballot_id, sort_order),
  KEY idx_proposal (proposal_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_ballot_candidate (
  candidate_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  item_id           INT UNSIGNED NOT NULL,
  mundane_id        INT NOT NULL,
  status            ENUM('declared','qualified','disqualified','withdrawn') NOT NULL DEFAULT 'declared',
  statement_md      TEXT NULL,
  attested          TINYINT(1) NOT NULL DEFAULT 0,  -- the candidate's word on age and term limits
  entered_by        INT NOT NULL,
  declared_at       DATETIME NOT NULL,
  decided_by        INT NOT NULL DEFAULT 0,
  decided_at        DATETIME NULL,
  decision_note     VARCHAR(300) NULL,
  PRIMARY KEY (candidate_id),
  UNIQUE KEY uq_item_player (item_id, mundane_id),
  KEY idx_player (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_ballot_roll (
  ballot_id         INT UNSIGNED NOT NULL,
  mundane_id        INT NOT NULL,
  park_id           INT NOT NULL DEFAULT 0,
  eligible          TINYINT(1) NOT NULL DEFAULT 1,  -- what the voting-eligibility report said
  override          ENUM('added','removed') NULL,   -- an officer's correction, which wins
  override_note     VARCHAR(300) NULL,
  override_by       INT NOT NULL DEFAULT 0,
  voted_method      ENUM('online','paper') NULL,    -- THAT they voted; never how
  voted_on          DATE NULL,                      -- a day, not a time
  PRIMARY KEY (ballot_id, mundane_id),
  KEY idx_player (mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_ballot_cast (
  cast_id           CHAR(32) NOT NULL,              -- random, so row order says nothing
  item_id           INT UNSIGNED NOT NULL,
  choice            VARCHAR(24) NOT NULL,           -- candidate id | yes | no | option index | abstain
  PRIMARY KEY (cast_id),
  KEY idx_item (item_id, choice)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_ballot_paper (
  item_id           INT UNSIGNED NOT NULL,
  choice            VARCHAR(24) NOT NULL,
  votes             INT UNSIGNED NOT NULL DEFAULT 0,
  entered_by        INT NOT NULL,
  PRIMARY KEY (item_id, choice)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_ballot_log (
  log_id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ballot_id         INT UNSIGNED NOT NULL,
  by_id             INT NOT NULL,                   -- 0 = the schedule
  action            VARCHAR(40) NOT NULL,
  detail            VARCHAR(500) NULL,
  created_at        DATETIME NOT NULL,
  PRIMARY KEY (log_id),
  KEY idx_ballot (ballot_id, log_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_corpora_document (
  document_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kingdom_id        INT NOT NULL,
  label             VARCHAR(80) NOT NULL,           -- 'v5.3'
  effective_on      DATE NULL,
  source_url        VARCHAR(300) NULL,
  status            ENUM('draft','current','retired') NOT NULL DEFAULT 'draft',
  based_on          INT UNSIGNED NULL,              -- the current version when it was begun; 0 = there was none
  nodes_json        MEDIUMTEXT NOT NULL,            -- CorporaOutline nodes
  created_by        INT NOT NULL,
  created_at        DATETIME NOT NULL,
  PRIMARY KEY (document_id),
  KEY idx_kingdom (kingdom_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- For a database that ran an earlier copy of this file.
ALTER TABLE ork_corpora_document ADD COLUMN IF NOT EXISTS based_on INT UNSIGNED NULL AFTER status;

CREATE TABLE IF NOT EXISTS ork_corpora_committee (
  kingdom_id        INT NOT NULL,
  mundane_id        INT NOT NULL,
  is_chair          TINYINT(1) NOT NULL DEFAULT 0,
  added_by          INT NOT NULL,
  added_at          DATETIME NOT NULL,
  PRIMARY KEY (kingdom_id, mundane_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_corpora_proposal (
  proposal_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kingdom_id        INT NOT NULL,
  document_id       INT UNSIGNED NOT NULL,          -- the version it was written against; 0 = none on file, wording quoted
  author_id         INT NOT NULL,
  title             VARCHAR(200) NOT NULL DEFAULT '',
  summary           TEXT NULL,
  rationale         TEXT NULL,
  impact            ENUM('low','medium','high') NULL,
  impact_note       VARCHAR(300) NULL,
  note              TEXT NULL,
  changes_json      MEDIUMTEXT NOT NULL,            -- CorporaOutline changes
  status            ENUM('draft','submitted','returned','finalized','scheduled','passed','failed','withdrawn') NOT NULL DEFAULT 'draft',
  incorporated_in   INT UNSIGNED NULL,              -- document it was written into
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  submitted_at      DATETIME NULL,
  PRIMARY KEY (proposal_id),
  KEY idx_kingdom (kingdom_id, status),
  KEY idx_author (author_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE IF NOT EXISTS ork_corpora_review (
  review_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  proposal_id       INT UNSIGNED NOT NULL,
  mundane_id        INT NOT NULL,
  verdict           ENUM('forward','against','comment','returned','finalized') NOT NULL,
  comment           TEXT NULL,
  live              TINYINT(1) NOT NULL DEFAULT 1,  -- 0 once the text it judged was revised
  created_at        DATETIME NOT NULL,
  PRIMARY KEY (review_id),
  KEY idx_proposal (proposal_id, review_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- The public account of changes to the corpora (KCG IV.5.6).
CREATE TABLE IF NOT EXISTS ork_corpora_change (
  change_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kingdom_id        INT NOT NULL,
  document_id       INT UNSIGNED NOT NULL,
  kind              ENUM('version','voted','settled','fix') NOT NULL,
  proposal_id       INT UNSIGNED NULL,
  cite              VARCHAR(90) NULL,               -- fix: the provision corrected without a vote
  before_text       TEXT NULL,
  after_text        TEXT NULL,
  note              VARCHAR(600) NULL,
  undone            TINYINT(1) NOT NULL DEFAULT 0,
  by_id             INT NOT NULL,
  created_at        DATETIME NOT NULL,
  PRIMARY KEY (change_id),
  KEY idx_kingdom (kingdom_id, change_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
