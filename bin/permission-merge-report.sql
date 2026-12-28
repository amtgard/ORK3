-- Which roles gain something when db-migrations/2026-12-27-rbac-merge-permissions.sql runs? Read only.
-- Run it BEFORE that migration:
--   docker exec -i ork3-php8-db mariadb -u root -proot ork < bin/permission-merge-report.sql
--
-- One row per role and merged permission where the role holds some of the old permissions
-- but not all of them. kingdom_id 0 is a shared default role. people counts who has the
-- role now; at_kingdom and at_park say where it is given. A kingdom.* permission in a role
-- given at a park did nothing there before; the merged one works at that park.
SELECT r.kingdom_id, r.name AS role, m.new_key AS merged_permission,
       GROUP_CONCAT(IF(rp.role_id IS NULL, NULL, p.`key`) ORDER BY p.`key` SEPARATOR ', ') AS has_now,
       GROUP_CONCAT(IF(rp.role_id IS NULL, p.`key`, NULL) ORDER BY p.`key` SEPARATOR ', ') AS will_gain,
       (SELECT COUNT(DISTINCT u.mundane_id) FROM ork_user_role u WHERE u.role_id = r.role_id) AS people,
       (SELECT COUNT(*) FROM ork_user_role u WHERE u.role_id = r.role_id AND u.kingdom_id > 0 AND u.park_id = 0) AS at_kingdom,
       (SELECT COUNT(*) FROM ork_user_role u WHERE u.role_id = r.role_id AND u.park_id > 0) AS at_park
FROM (
  SELECT 'kingdom.award.create' AS old_key, 'kingdom.award.manage' AS new_key
  UNION ALL SELECT 'kingdom.award.edit', 'kingdom.award.manage'
  UNION ALL SELECT 'kingdom.award.remove', 'kingdom.award.manage'
  UNION ALL SELECT 'kingdom.officer.vacate', 'kingdom.officer.set'
  UNION ALL SELECT 'park.officer.vacate', 'park.officer.set'
  UNION ALL SELECT 'kingdom.heraldry.manage', 'park.heraldry.manage'
  UNION ALL SELECT 'kingdom.banner.manage', 'park.heraldry.manage'
  UNION ALL SELECT 'park.banner.manage', 'park.heraldry.manage'
  UNION ALL SELECT 'event.banner.manage', 'event.heraldry.manage'
  UNION ALL SELECT 'unit.banner.manage', 'unit.heraldry.manage'
  UNION ALL SELECT 'event.detail.manage', 'event.edit'
  UNION ALL SELECT 'event.delete', 'event.edit'
  UNION ALL SELECT 'event.publish', 'event.edit'
  UNION ALL SELECT 'event.fees.manage', 'event.edit'
  UNION ALL SELECT 'event.rsvp.manage', 'event.attendance.manage'
  UNION ALL SELECT 'event.reconcile', 'event.attendance.manage'
  UNION ALL SELECT 'unit.convert', 'unit.edit'
  UNION ALL SELECT 'unit.member.manage', 'unit.edit'
  UNION ALL SELECT 'unit.lifecycle.manage', 'unit.auth.manage'
  UNION ALL SELECT 'tournament.create', 'tournament.manage'
  UNION ALL SELECT 'tournament.bracket.manage', 'tournament.manage'
  UNION ALL SELECT 'tournament.delete', 'tournament.manage'
  UNION ALL SELECT 'kingdom.parktitle.manage', 'kingdom.config.edit'
  UNION ALL SELECT 'park.parkday.manage', 'park.details.edit'
  UNION ALL SELECT 'kingdom.details.edit', 'park.details.edit'
  UNION ALL SELECT 'player.active_status.set', 'player.edit'
  UNION ALL SELECT 'kingdom.qualtest.publish', 'kingdom.qualtest.config'
  UNION ALL SELECT 'kingdom.calendar.manage', 'park.calendar.manage'
  UNION ALL SELECT 'kingdom.bonus_credit.grant', 'park.bonus_credit.grant'
  UNION ALL SELECT 'kingdom.scroll.issue', 'park.scroll.issue'
  UNION ALL SELECT 'kingdom.survey.manage', 'park.survey.manage'
  UNION ALL SELECT 'kingdom.survey.results.view', 'park.survey.results.view'
  UNION ALL SELECT 'kingdom.court.manage', 'player.recommendation.manage'
  UNION ALL SELECT 'park.court.manage', 'player.recommendation.manage'
  UNION ALL SELECT 'event.attendance.manage', 'event.attendance.manage'
  UNION ALL SELECT 'event.edit', 'event.edit'
  UNION ALL SELECT 'event.heraldry.manage', 'event.heraldry.manage'
  UNION ALL SELECT 'kingdom.config.edit', 'kingdom.config.edit'
  UNION ALL SELECT 'kingdom.officer.set', 'kingdom.officer.set'
  UNION ALL SELECT 'kingdom.qualtest.config', 'kingdom.qualtest.config'
  UNION ALL SELECT 'park.bonus_credit.grant', 'park.bonus_credit.grant'
  UNION ALL SELECT 'park.calendar.manage', 'park.calendar.manage'
  UNION ALL SELECT 'park.details.edit', 'park.details.edit'
  UNION ALL SELECT 'park.heraldry.manage', 'park.heraldry.manage'
  UNION ALL SELECT 'park.officer.set', 'park.officer.set'
  UNION ALL SELECT 'park.scroll.issue', 'park.scroll.issue'
  UNION ALL SELECT 'park.survey.manage', 'park.survey.manage'
  UNION ALL SELECT 'park.survey.results.view', 'park.survey.results.view'
  UNION ALL SELECT 'player.edit', 'player.edit'
  UNION ALL SELECT 'player.recommendation.manage', 'player.recommendation.manage'
  UNION ALL SELECT 'unit.auth.manage', 'unit.auth.manage'
  UNION ALL SELECT 'unit.edit', 'unit.edit'
  UNION ALL SELECT 'unit.heraldry.manage', 'unit.heraldry.manage'
) m
JOIN ork_permission p ON CONVERT(p.`key` USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(m.old_key USING utf8mb4)
CROSS JOIN ork_role r
LEFT JOIN ork_role_permission rp ON rp.role_id = r.role_id AND rp.permission_id = p.permission_id
GROUP BY r.role_id, r.kingdom_id, r.name, m.new_key
HAVING has_now IS NOT NULL AND will_gain IS NOT NULL
ORDER BY r.kingdom_id, r.name, m.new_key;
