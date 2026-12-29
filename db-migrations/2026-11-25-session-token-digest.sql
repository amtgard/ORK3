-- Session tokens hashed at rest, step 3 of 3: hash the stored tokens.
--
-- Replaces every 32-character token still stored in clear with its SHA-256
-- digest (lower-case hex, the same value PHP's SessionTokenDigest::digest_token
-- computes), in ork_session and in the vestigial ork_mundane.token mirror.
-- Clients notice nothing: the token they hold still validates, because the
-- code looks it up by its digest.
--
-- DEPLOY ORDER (mandatory):
--   1. 2026-11-24-session-token-widen.sql (columns to VARCHAR(64)).
--   2. The code. Until this file runs, the auth class also accepts a stored
--      32-character token equal to the presented one and rewrites that row to
--      its digest on the hit (the transitional dual read).
--   3. THIS migration, AFTER the code. Run before the code, the old code
--      would stop recognising every hashed session. Run before the widen,
--      an empty sql_mode would truncate each digest to 35 characters.
--
-- ork_mundane.token also holds random 32-character placeholders written at
-- player creation (not session tokens); hashing them is harmless.
--
-- Follow-up (not part of this change): 30 days after this runs (the sliding
-- session lifetime) no raw-form session can remain live, and the dual read in
-- class.Authorization (findLiveSession, DestroySession, DestroySessionsForUser)
-- can be removed.
--
-- Idempotent: digests are 64 characters and are never re-hashed; a second run
-- matches no rows.

UPDATE ork_session SET token = SHA2(token, 256) WHERE CHAR_LENGTH(token) = 32;

UPDATE ork_mundane SET token = SHA2(token, 256) WHERE CHAR_LENGTH(token) = 32;
