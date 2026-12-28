-- Migration: RBAC keys for Surveys, Legends, Scrollery and account recovery codes
-- Run via: docker exec -i ork3-php8-db mariadb -u root -proot ork < db-migrations/2026-12-25c-rbac-survey-legend-scroll-recovery.sql
--
-- Depends on: 2026-08-25-01-rbac-tables.sql, -02-rbac-seed.sql, 2026-11-03-rbac-bonus-credit-court-permissions.sql
-- Idempotent: INSERT IGNORE, one UPDATE to a fixed value, and the corrective cleanup re-run clean.
--
-- These features arrived after the permission list was last extended (2026-11-03) and asked
-- only the legacy ork_authorization rows. The keys put them on the one gate
-- (AuthorizationGate::checkPermissionOrAuthority), which is additive: every legacy holder
-- keeps access, and role holders are added.
--
--   global.survey.manage         Amtgard-wide surveys                  (was the all-zero admin row)
--   kingdom.survey.manage        run kingdom and park surveys          (was kingdom CREATE)
--   kingdom.survey.results.view  charts and totals only                (new, narrower)
--   park.survey.manage           run park surveys                      (was park CREATE)
--   park.survey.results.view     charts and totals only                (new, narrower)
--   kingdom.legend.manage        Legend status and the memory wall     (was kingdom EDIT)
--   kingdom.scroll.issue         Scrollery for kingdom awards          (was kingdom EDIT)
--   park.scroll.issue            Scrollery for park awards             (was park EDIT)
--   player.recovery.issue        account recovery QR codes             (was park EDIT)

-- ============================================================
-- 1. NEW PERMISSIONS
-- ============================================================
-- Text matches PermissionRegistry exactly, so bin/sync-permission-registry.php reports no drift.
INSERT IGNORE INTO `ork_permission` (`key`, `display_name`, `description`, `scope_type`, `category`, `is_system`) VALUES
('global.survey.manage', 'Manage Amtgard-wide Surveys', 'Build, open, close, and export Amtgard-wide surveys, and read their responses', 'global', 'survey', 1),
('kingdom.legend.manage', 'Manage Legends', 'Mark a player as a Legend or undo it, edit a Legend''s record, and moderate their memory wall', 'kingdom', 'player', 1),
('kingdom.scroll.issue', 'Issue Kingdom Scrolls', 'Compose and print award scrolls in Scrollery for awards given by the kingdom', 'kingdom', 'award', 1),
('kingdom.survey.manage', 'Manage Kingdom Surveys', 'Build, open, close, and export surveys of the kingdom and its parks, and read their responses, names included', 'kingdom', 'survey', 1),
('kingdom.survey.results.view', 'View Kingdom Survey Results', 'See charts and totals for surveys of the kingdom and its parks, without names, single responses, or exports', 'kingdom', 'survey', 1),
('park.scroll.issue', 'Issue Park Scrolls', 'Compose and print award scrolls in Scrollery for awards given at the park', 'park', 'award', 1),
('park.survey.manage', 'Manage Park Surveys', 'Build, open, close, and export the park''s surveys, and read their responses, names included', 'park', 'survey', 1),
('park.survey.results.view', 'View Park Survey Results', 'See charts and totals for the park''s surveys, without names, single responses, or exports', 'park', 'survey', 1),
('player.recovery.issue', 'Issue Account Recovery Codes', 'Show a locked-out player a QR code that lets them set a new password (offered in Update Account)', 'park', 'player', 1);

-- Suspension is checked at the player's kingdom, so a park-scope grant of this key does nothing.
UPDATE `ork_permission` SET `scope_type` = 'kingdom', `description` = 'Suspend or unsuspend player accounts anywhere in the kingdom' WHERE `key` = 'player.suspend';

-- ============================================================
-- 2. DEFAULT ROLE ASSIGNMENTS
-- ============================================================

-- Monarch / Regent / Prime Minister hold every scoped permission
-- (RbacRegistryParityTest::testCrownRolesHoldEveryScopedPermission pins this).
INSERT IGNORE INTO `ork_role_permission` (`role_id`, `permission_id`)
SELECT r.role_id, p.permission_id
FROM `ork_role` r
CROSS JOIN `ork_permission` p
WHERE LOWER(r.name) IN ('monarch', 'regent', 'prime_minister')
  AND r.kingdom_id = 0
  AND p.`scope_type` <> 'global';

-- The ORK Administrator role holds every global permission.
INSERT IGNORE INTO `ork_role_permission` (`role_id`, `permission_id`)
SELECT r.role_id, p.permission_id
FROM `ork_role` r
CROSS JOIN `ork_permission` p
WHERE LOWER(r.name) = 'ork_admin' AND r.kingdom_id = 0
  AND p.`scope_type` = 'global';

-- Award Manager grants awards and plans courts, so it also prints their scrolls. Both keys,
-- as with the court keys: the role is assignable at kingdom or park scope. Shared template
-- only (kingdom_id = 0): a kingdom's own role of the same name is left alone.
INSERT IGNORE INTO `ork_role_permission` (`role_id`, `permission_id`)
SELECT r.role_id, p.permission_id
FROM `ork_role` r
CROSS JOIN `ork_permission` p
WHERE LOWER(r.name) = 'award_manager'
  AND r.kingdom_id = 0
  AND p.`key` IN ('kingdom.scroll.issue', 'park.scroll.issue');

-- Deliberately NOT mapped to any other utility role:
--   * Surveys: managing one shows players' names beside their answers.
--   * Legends: marking one vacates their offices and removes their authorizations.
--   * Recovery codes: whoever holds the code sets that player's password.
-- A kingdom that wants to delegate one adds it to a custom role.

-- ============================================================
-- 3. CORRECTIVE: no non-admin role may hold a global permission
-- ============================================================
-- Same invariant and statement as 2026-11-03 section 3.
DELETE rp FROM `ork_role_permission` rp
JOIN `ork_permission` p ON p.permission_id = rp.permission_id
JOIN `ork_role` r       ON r.role_id = rp.role_id
WHERE p.`scope_type` = 'global'
  AND NOT (LOWER(r.name) = 'ork_admin' AND r.kingdom_id = 0);

-- ============================================================
-- 4. POST-CHECK (printed by a manual run; nothing is written)
-- ============================================================
-- Expect 3 for each scoped key, 4 for the two scroll keys, 1 for global.survey.manage.
SELECT 'new key held by' AS check_name, p.`key`, COUNT(rp.role_id) AS roles_holding
FROM `ork_permission` p
LEFT JOIN `ork_role_permission` rp ON rp.permission_id = p.permission_id
WHERE p.`key` IN ('global.survey.manage', 'kingdom.legend.manage', 'kingdom.scroll.issue', 'kingdom.survey.manage', 'kingdom.survey.results.view', 'park.scroll.issue', 'park.survey.manage', 'park.survey.results.view', 'player.recovery.issue')
GROUP BY p.`key`
ORDER BY p.`key`;
