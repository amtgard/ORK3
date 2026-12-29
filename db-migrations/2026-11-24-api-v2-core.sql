-- API v2 core tables: API keys, daily usage rollup, audit log, idempotency records.
-- Additive only (CREATE TABLE IF NOT EXISTS); safe to apply repeatedly.

CREATE TABLE IF NOT EXISTS ork_api_key (
  api_key_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  key_prefix CHAR(12) NOT NULL,
  key_type ENUM('publishable','secret') NOT NULL,
  environment ENUM('live','test') NOT NULL DEFAULT 'live',
  secret_hash CHAR(64) NOT NULL DEFAULT '',   -- '' while an acts_as_owner request is pending (no secret exists yet)
  hash_version TINYINT UNSIGNED NOT NULL DEFAULT 1,  -- ORK_API_KEY_PEPPER_VERSION in force when secret_hash was written; ApiKey always sets it explicitly (never relies on the default)
  name VARCHAR(100) NOT NULL,
  description VARCHAR(500) NOT NULL DEFAULT '',
  owner_mundane_id INT UNSIGNED NOT NULL,
  contact_email VARCHAR(165) NOT NULL DEFAULT '',
  scopes TEXT NOT NULL,                       -- JSON array
  acts_as_owner TINYINT(1) NOT NULL DEFAULT 0,
  allowed_origins TEXT NOT NULL,              -- JSON array, '[]' = any
  allowed_ips TEXT NOT NULL,                  -- JSON array of CIDR, '[]' = any
  rate_per_minute INT UNSIGNED NOT NULL DEFAULT 0,   -- 0 = tier default
  quota_per_day INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('pending','active','suspended','revoked') NOT NULL DEFAULT 'active',  -- 'pending' = acts_as_owner request awaiting owner confirmation
  owner_confirmed_at DATETIME NULL,           -- set when the owner confirms an acts_as_owner key (F-32); NULL for every other key
  expires_at DATETIME NULL,
  rotated_from_id INT UNSIGNED NOT NULL DEFAULT 0,
  rotation_grace_days TINYINT UNSIGNED NOT NULL DEFAULT 0,  -- grace (0..30) to apply to the predecessor once an acting key's successor is confirmed (spec 5.5)
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL,
  revoked_by INT UNSIGNED NOT NULL DEFAULT 0,
  revoked_at DATETIME NULL,
  status_reason VARCHAR(255) NOT NULL DEFAULT '',
  last_used_at DATETIME NULL,
  last_client VARCHAR(40) NOT NULL DEFAULT '',
  PRIMARY KEY (api_key_id), UNIQUE KEY uq_prefix (key_prefix),
  KEY ix_owner (owner_mundane_id), KEY ix_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_api_usage (
  day DATE NOT NULL, api_version TINYINT UNSIGNED NOT NULL, api_key_id INT UNSIGNED NOT NULL DEFAULT 0,
  client VARCHAR(40) NOT NULL DEFAULT '', endpoint VARCHAR(96) NOT NULL,
  calls INT UNSIGNED NOT NULL DEFAULT 0, errors_4xx INT UNSIGNED NOT NULL DEFAULT 0,
  errors_5xx INT UNSIGNED NOT NULL DEFAULT 0, limited_429 INT UNSIGNED NOT NULL DEFAULT 0,
  ms_total BIGINT UNSIGNED NOT NULL DEFAULT 0, ms_max INT UNSIGNED NOT NULL DEFAULT 0,
  b_lt100 INT UNSIGNED NOT NULL DEFAULT 0, b_lt300 INT UNSIGNED NOT NULL DEFAULT 0,
  b_lt1000 INT UNSIGNED NOT NULL DEFAULT 0, b_lt3000 INT UNSIGNED NOT NULL DEFAULT 0, b_ge3000 INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (day, api_version, api_key_id, client, endpoint),
  KEY ix_key_day (api_key_id, day), KEY ix_day_version (day, api_version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_api_audit (
  api_audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, created_at DATETIME NOT NULL,
  event VARCHAR(40) NOT NULL, api_key_id INT UNSIGNED NOT NULL DEFAULT 0,
  actor_mundane_id INT UNSIGNED NOT NULL DEFAULT 0, operation VARCHAR(96) NOT NULL DEFAULT '',
  target VARCHAR(190) NOT NULL DEFAULT '', status SMALLINT NOT NULL DEFAULT 0,
  request_id CHAR(26) NOT NULL DEFAULT '', ip VARCHAR(45) NOT NULL DEFAULT '', detail TEXT NOT NULL,
  PRIMARY KEY (api_audit_id), KEY ix_created (created_at), KEY ix_key (api_key_id, created_at),
  KEY ix_actor (actor_mundane_id, created_at), KEY ix_event (event, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ork_api_idempotency (
  api_idempotency_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  api_key_id INT UNSIGNED NOT NULL, actor_mundane_id INT UNSIGNED NOT NULL DEFAULT 0,
  operation VARCHAR(96) NOT NULL, idem_key_hash CHAR(64) NOT NULL, request_hash CHAR(64) NOT NULL,
  state ENUM('in_progress','done') NOT NULL DEFAULT 'in_progress',
  response_status SMALLINT NOT NULL DEFAULT 0, response_body MEDIUMTEXT NOT NULL,
  response_headers TEXT NOT NULL,             -- JSON object of the stored Location and ETag headers ('{}' when none)
  created_at DATETIME NOT NULL,
  PRIMARY KEY (api_idempotency_id),
  UNIQUE KEY uq_request (api_key_id, actor_mundane_id, operation, idem_key_hash), KEY ix_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
