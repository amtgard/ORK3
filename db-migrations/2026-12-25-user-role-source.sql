-- ork_user_role.source: where a grant came from.
--
-- 'officer' rows are written and removed by the officer sync, as seats change hands.
-- 'manual' rows are written by GrantRole and outlive any office their holder leaves.
-- source joins the unique key, so one person can hold the same role both ways, each
-- with its own expiry.
--
-- Run after 2026-08-25-07-rbac-migrate-officers.sql, with the code deploy (the new code
-- writes the column). Idempotent: on a re-run, a manual grant that stands beside a
-- seat's own row is left alone by the UPDATE IGNORE.

ALTER TABLE `ork_user_role`
  ADD COLUMN IF NOT EXISTS `source` ENUM('manual','officer') NOT NULL DEFAULT 'manual' AFTER `granted_by`;

ALTER TABLE `ork_user_role`
  DROP INDEX IF EXISTS `uk_user_role_scope`,
  ADD UNIQUE KEY `uk_user_role_scope` (`mundane_id`, `role_id`, `kingdom_id`, `park_id`, `event_id`, `unit_id`, `source`);

-- Every grant that matches a seat its holder sits in belongs to that seat.
UPDATE IGNORE `ork_user_role` ur
JOIN `ork_officer` o
  ON o.mundane_id = ur.mundane_id AND o.kingdom_id = ur.kingdom_id AND o.park_id = ur.park_id
JOIN `ork_officer_position` p
  ON p.position_id = o.position_id AND p.rbac_role_id = ur.role_id
SET ur.source = 'officer', ur.expires_at = NULL
WHERE ur.source = 'manual' AND ur.event_id = 0 AND ur.unit_id = 0 AND ur.mundane_id > 0;
