-- Session tokens hashed at rest, step 1 of 3: widen the token columns.
--
-- ork_session.token and the vestigial ork_mundane.token mirror are about to
-- hold the SHA-256 digest of a session token (64 hex characters) instead of
-- the 32-character token itself (decision U8 / D23, task F-31). Both columns
-- are VARCHAR(35) today, too narrow for a digest.
--
-- DEPLOY ORDER (mandatory):
--   1. THIS migration, before the code. Safe for the current 32-character
--      tokens: nothing is rewritten, the old code keeps working unchanged.
--   2. The code (SessionTokenDigest + the class.Authorization changes).
--      With an empty sql_mode, deploying it against VARCHAR(35) columns
--      would silently truncate every digest it writes: logins would fail and
--      transitional sessions would be lost. So this file must run first.
--   3. 2026-11-25-session-token-digest.sql, after the code.
--
-- Every other attribute of each column is kept: NOT NULL, no default, its
-- position, its index (ork_session UNIQUE KEY token, ork_mundane KEY token),
-- and the table's default character set and collation, which is what both
-- columns use today (MODIFY without a CHARACTER SET clause takes the table
-- default). Check before running anywhere new:
--   SHOW CREATE TABLE ork_session; SHOW CREATE TABLE ork_mundane;
-- and confirm neither token column names its own CHARACTER SET or COLLATE.
--
-- Cost: ork_session (utf8mb3, 105 -> 192 bytes) stays under the 255-byte
-- length-prefix boundary and is altered in place. ork_mundane (utf8mb4,
-- 140 -> 256 bytes) crosses it, so MariaDB rebuilds that table (a COPY that
-- blocks writes to ork_mundane while it runs). Run it in a quiet window.
--
-- Idempotent: a second run states the same definition and changes nothing.

ALTER TABLE ork_session MODIFY token VARCHAR(64) NOT NULL;

ALTER TABLE ork_mundane MODIFY token VARCHAR(64) NOT NULL;
