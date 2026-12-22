-- Battle Game Library: a player named in a game's credits confirms the credit (review gatekeeper-18).
-- confirmed_at NULL = pending: the credited player's name is shown only to the game's keepers and to that
-- player until they confirm it (or remove it). A credit that names no player (free text, a group) needs no
-- confirming and ignores this column.
-- Backfill: a credit naming the game's own author (the default "Original author" credit) is confirmed, as the
-- code does for every new save. Every other existing player credit starts pending.
-- Idempotent: ADD COLUMN IF NOT EXISTS, and the backfill only touches pending rows naming the author (the code
-- confirms those itself, so re-running it changes nothing the code would not).
-- Apply to `ork` and `ork_test` BEFORE the code deploy, then: docker restart ork3-php8-app (APCu schema cache).

ALTER TABLE ork_battlegame_credit
  ADD COLUMN IF NOT EXISTS confirmed_at DATETIME NULL AFTER group_text;

UPDATE ork_battlegame_credit c
  JOIN ork_battlegame g ON g.battlegame_id = c.battlegame_id
   SET c.confirmed_at = g.created_at
 WHERE c.confirmed_at IS NULL AND c.mundane_id IS NOT NULL AND c.mundane_id = g.owner_mundane_id;

-- To remove (never part of a deploy):
-- ALTER TABLE ork_battlegame_credit DROP COLUMN IF EXISTS confirmed_at;
