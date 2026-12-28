-- Migration: merge overlapping RBAC permissions (94 -> 60)
-- Run via: docker exec -i ork3-php8-db mariadb -u root -proot ork < db-migrations/2026-12-27-rbac-merge-permissions.sql
--
-- Depends on: 2026-12-25c-rbac-survey-legend-scroll-recovery.sql
-- Run together with the code deploy: the new code asks for the merged keys.
-- Idempotent: once the old keys are gone, every step matches nothing.
--
-- BEFORE running it on real data, run bin/permission-merge-report.sql (read only). It lists
-- each role that holds only part of a merged permission and so will be able to do more.
--
-- A role holding any one of the old keys gets the merged one. Two defaults gain by it: GMR
-- gets event attendance entry and RSVPs, Event Coordinator gets brackets and deleting
-- tournaments. The kingdom.* and park.* halves of details, heraldry, calendar, bonus
-- credits, scrolls and surveys become one park.* key, asked at the kingdom or the park the
-- role is given at. Officers and access keep both halves.
--
-- kingdom.park.create and kingdom.park.claim go: nothing ever checked them, since only ORK
-- admins create parks or move them between kingdoms.

-- ============================================================
-- 1. MERGED PERMISSIONS (text matches PermissionRegistry)
-- ============================================================
INSERT INTO `ork_permission` (`key`, `display_name`, `description`, `scope_type`, `category`, `is_system`) VALUES
('event.attendance.manage', 'Manage Event Attendance', 'Record, edit, delete, and reconcile event attendance, and manage RSVPs for other players', 'event', 'event', 1),
('event.edit', 'Manage Event', 'Edit event details, dates, locations, fees and links, and publish, cancel, or delete the event', 'event', 'event', 1),
('event.heraldry.manage', 'Manage Event Heraldry & Banner', 'Upload and remove event heraldry and the event banner', 'event', 'heraldry', 1),
('kingdom.award.manage', 'Manage Kingdom Award List', 'Add, edit, and remove kingdom award definitions', 'kingdom', 'award', 1),
('kingdom.config.edit', 'Edit Kingdom Settings', 'Edit kingdom settings and the park title list', 'kingdom', 'config', 1),
('kingdom.officer.set', 'Set Kingdom Officers', 'Appoint kingdom officers and remove them from office', 'kingdom', 'officer', 1),
('kingdom.qualtest.config', 'Set Up and Open Qualification Tests', 'Set pass percent, question count, validity period, retakes and test managers, and publish draft question sets', 'kingdom', 'config', 1),
('park.bonus_credit.grant', 'Grant Bonus Credits', 'Give and remove bonus credits for players of the kingdom or park the role is given at', 'park', 'event', 1),
('park.calendar.manage', 'Manage Calendar Items', 'Create, edit, and delete calendar entries of the kingdom or park the role is given at', 'park', 'event', 1),
('park.details.edit', 'Edit Details', 'Edit the name, description, links and basic details of the kingdom or park the role is given at, and its park days', 'park', 'config', 1),
('park.heraldry.manage', 'Manage Heraldry & Banner', 'Upload and remove the heraldry and banner of the kingdom or park the role is given at', 'park', 'heraldry', 1),
('park.officer.set', 'Set Park Officers', 'Appoint park officers and remove them from office', 'park', 'officer', 1),
('park.scroll.issue', 'Issue Scrolls', 'Compose and print award scrolls in Scrollery for awards given by the kingdom or park the role is given at', 'park', 'award', 1),
('park.survey.manage', 'Manage Surveys', 'Build, open, close, and export surveys of the kingdom or park the role is given at, and read their responses, names included', 'park', 'survey', 1),
('park.survey.results.view', 'View Survey Results', 'See charts and totals for surveys of the kingdom or park the role is given at, without names, single responses, or exports', 'park', 'survey', 1),
('player.edit', 'Edit Other Player Details', 'Edit other players profile details and set them active or inactive', 'park', 'player', 1),
('player.recommendation.manage', 'Manage Courts & Recommendations', 'Plan courts and handle award recommendations', 'park', 'award', 1),
('tournament.manage', 'Manage Tournaments', 'Create, run, and delete tournaments and their brackets', 'event', 'event', 1),
('unit.auth.manage', 'Manage Who Runs a Unit', 'Add and remove unit managers, transfer ownership, and retire or restore the unit', 'unit', 'auth', 1),
('unit.edit', 'Manage Unit', 'Edit unit details, manage its members, and convert it between company and household', 'unit', 'config', 1),
('unit.heraldry.manage', 'Manage Unit Heraldry & Banner', 'Upload and remove unit heraldry and the unit banner', 'unit', 'heraldry', 1)
ON DUPLICATE KEY UPDATE `display_name` = VALUES(`display_name`), `description` = VALUES(`description`);

-- ============================================================
-- 2. WHICH KEY BECOMES WHICH
-- ============================================================
CREATE TEMPORARY TABLE `tmp_permission_merge` (
  `old_key` varchar(80) NOT NULL PRIMARY KEY,
  `new_key` varchar(80) NOT NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO `tmp_permission_merge` (`old_key`, `new_key`) VALUES
('kingdom.award.create', 'kingdom.award.manage'),
('kingdom.award.edit', 'kingdom.award.manage'),
('kingdom.award.remove', 'kingdom.award.manage'),
('kingdom.officer.vacate', 'kingdom.officer.set'),
('park.officer.vacate', 'park.officer.set'),
('kingdom.heraldry.manage', 'park.heraldry.manage'),
('kingdom.banner.manage', 'park.heraldry.manage'),
('park.banner.manage', 'park.heraldry.manage'),
('event.banner.manage', 'event.heraldry.manage'),
('unit.banner.manage', 'unit.heraldry.manage'),
('event.detail.manage', 'event.edit'),
('event.delete', 'event.edit'),
('event.publish', 'event.edit'),
('event.fees.manage', 'event.edit'),
('event.rsvp.manage', 'event.attendance.manage'),
('event.reconcile', 'event.attendance.manage'),
('unit.convert', 'unit.edit'),
('unit.member.manage', 'unit.edit'),
('unit.lifecycle.manage', 'unit.auth.manage'),
('tournament.create', 'tournament.manage'),
('tournament.bracket.manage', 'tournament.manage'),
('tournament.delete', 'tournament.manage'),
('kingdom.parktitle.manage', 'kingdom.config.edit'),
('park.parkday.manage', 'park.details.edit'),
('kingdom.details.edit', 'park.details.edit'),
('player.active_status.set', 'player.edit'),
('kingdom.qualtest.publish', 'kingdom.qualtest.config'),
('kingdom.calendar.manage', 'park.calendar.manage'),
('kingdom.bonus_credit.grant', 'park.bonus_credit.grant'),
('kingdom.scroll.issue', 'park.scroll.issue'),
('kingdom.survey.manage', 'park.survey.manage'),
('kingdom.survey.results.view', 'park.survey.results.view'),
('kingdom.court.manage', 'player.recommendation.manage'),
('park.court.manage', 'player.recommendation.manage');

-- ============================================================
-- 3. EVERY ROLE KEEPS WHAT IT HAD
-- ============================================================
INSERT IGNORE INTO `ork_role_permission` (`role_id`, `permission_id`)
SELECT DISTINCT rp.role_id, n.permission_id
FROM `tmp_permission_merge` t
JOIN `ork_permission` o       ON o.`key` = t.old_key
JOIN `ork_role_permission` rp ON rp.permission_id = o.permission_id
JOIN `ork_permission` n       ON n.`key` = t.new_key;

-- ============================================================
-- 4. REMOVE THE OLD KEYS (their grants first: there is no foreign key)
-- ============================================================
DELETE rp FROM `ork_role_permission` rp
JOIN `ork_permission` p ON p.permission_id = rp.permission_id
LEFT JOIN `tmp_permission_merge` t ON t.old_key = p.`key`
WHERE t.old_key IS NOT NULL OR p.`key` IN ('kingdom.park.create', 'kingdom.park.claim');

DELETE p FROM `ork_permission` p
LEFT JOIN `tmp_permission_merge` t ON t.old_key = p.`key`
WHERE t.old_key IS NOT NULL OR p.`key` IN ('kingdom.park.create', 'kingdom.park.claim');

DROP TEMPORARY TABLE `tmp_permission_merge`;

-- ============================================================
-- 5. POST-CHECK (printed by a manual run; nothing is written)
-- ============================================================
-- Expect 60.
SELECT 'permissions' AS check_name, COUNT(*) AS found FROM `ork_permission`;
