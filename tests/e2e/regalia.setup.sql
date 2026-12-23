-- Regalia browser-test data for tests/e2e/regalia.spec.ts, in the local `ork`
-- database only. The spec runs it before its first test, so it can be repeated,
-- and after a data reload it creates everything again. By hand:
--   docker exec -i ork3-php8-db mariadb -uork -psecret ork < tests/e2e/regalia.setup.sql
-- Accounts are regalia_e2e_* (password "password"). It adds what is missing and
-- resets only those accounts' own regalia rows, courts and notices.
SET sql_mode='';
INSERT INTO ork_mundane (given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token, waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until, active, park_member_since)
SELECT 'Regalia', 'E2E', '', 'regalia_e2e_owner', 'Regalia E2E Owner & <Co>', '', 7, 1, '', '', DATE_ADD(NOW(), INTERVAL 2 YEAR), 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', '', '0000-00-00', 1, CURDATE() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ork_mundane WHERE username = 'regalia_e2e_owner');
UPDATE ork_mundane SET persona = 'Regalia E2E Owner & <Co>', park_id = 7, kingdom_id = 1, password_salt = 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', password_expires = DATE_ADD(NOW(), INTERVAL 2 YEAR), active = 1, suspended = 0, penalty_box = 0, is_legend = 0 WHERE username = 'regalia_e2e_owner';
INSERT INTO ork_credential (`key`, expiration, resetrequest) SELECT 'a2hx8LpoaMnEoEKtnL0CP.AVr0IgxpgbZBy008ZcLm32pgXRbwzkwUk/BalpqitPqJzA01', DATE_ADD(NOW(), INTERVAL 2 YEAR), 0 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM ork_credential WHERE `key` = 'a2hx8LpoaMnEoEKtnL0CP.AVr0IgxpgbZBy008ZcLm32pgXRbwzkwUk/BalpqitPqJzA01');
UPDATE ork_credential SET expiration = DATE_ADD(NOW(), INTERVAL 2 YEAR) WHERE `key` = 'a2hx8LpoaMnEoEKtnL0CP.AVr0IgxpgbZBy008ZcLm32pgXRbwzkwUk/BalpqitPqJzA01';

INSERT INTO ork_mundane (given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token, waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until, active, park_member_since)
SELECT 'Regalia', 'E2E', '', 'regalia_e2e_officer', 'Regalia E2E Officer', '', 7, 1, '', '', DATE_ADD(NOW(), INTERVAL 2 YEAR), 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', '', '0000-00-00', 1, CURDATE() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ork_mundane WHERE username = 'regalia_e2e_officer');
UPDATE ork_mundane SET persona = 'Regalia E2E Officer', park_id = 7, kingdom_id = 1, password_salt = 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', password_expires = DATE_ADD(NOW(), INTERVAL 2 YEAR), active = 1, suspended = 0, penalty_box = 0, is_legend = 0 WHERE username = 'regalia_e2e_officer';
INSERT INTO ork_credential (`key`, expiration, resetrequest) SELECT 'ynyOYlZPcFjMB/J6kVPdfPy/FCRWmQOD9NrH4iWTfQtQuSKfGOydw2ldYonovORPEkx6A1', DATE_ADD(NOW(), INTERVAL 2 YEAR), 0 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM ork_credential WHERE `key` = 'ynyOYlZPcFjMB/J6kVPdfPy/FCRWmQOD9NrH4iWTfQtQuSKfGOydw2ldYonovORPEkx6A1');
UPDATE ork_credential SET expiration = DATE_ADD(NOW(), INTERVAL 2 YEAR) WHERE `key` = 'ynyOYlZPcFjMB/J6kVPdfPy/FCRWmQOD9NrH4iWTfQtQuSKfGOydw2ldYonovORPEkx6A1';

INSERT INTO ork_mundane (given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token, waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until, active, park_member_since)
SELECT 'Regalia', 'E2E', '', 'regalia_e2e_maker', 'Regalia E2E Maker', '', 31, 3, '', '', DATE_ADD(NOW(), INTERVAL 2 YEAR), 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', '', '0000-00-00', 1, CURDATE() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ork_mundane WHERE username = 'regalia_e2e_maker');
UPDATE ork_mundane SET persona = 'Regalia E2E Maker', park_id = 31, kingdom_id = 3, password_salt = 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', password_expires = DATE_ADD(NOW(), INTERVAL 2 YEAR), active = 1, suspended = 0, penalty_box = 0, is_legend = 0 WHERE username = 'regalia_e2e_maker';
INSERT INTO ork_credential (`key`, expiration, resetrequest) SELECT 'gDAWm8A2rEb2mHhiAcd5CgJpDwy9hejBvqP0zReIn6B/r.z9NKPld6Qtgi1Cbg.XMw1Hs.', DATE_ADD(NOW(), INTERVAL 2 YEAR), 0 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM ork_credential WHERE `key` = 'gDAWm8A2rEb2mHhiAcd5CgJpDwy9hejBvqP0zReIn6B/r.z9NKPld6Qtgi1Cbg.XMw1Hs.');
UPDATE ork_credential SET expiration = DATE_ADD(NOW(), INTERVAL 2 YEAR) WHERE `key` = 'gDAWm8A2rEb2mHhiAcd5CgJpDwy9hejBvqP0zReIn6B/r.z9NKPld6Qtgi1Cbg.XMw1Hs.';

INSERT INTO ork_mundane (given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token, waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until, active, park_member_since)
SELECT 'Regalia', 'E2E', '', 'regalia_e2e_stranger', 'Regalia E2E Stranger', '', 31, 3, '', '', DATE_ADD(NOW(), INTERVAL 2 YEAR), 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', '', '0000-00-00', 1, CURDATE() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ork_mundane WHERE username = 'regalia_e2e_stranger');
UPDATE ork_mundane SET persona = 'Regalia E2E Stranger', park_id = 31, kingdom_id = 3, password_salt = 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', password_expires = DATE_ADD(NOW(), INTERVAL 2 YEAR), active = 1, suspended = 0, penalty_box = 0, is_legend = 0 WHERE username = 'regalia_e2e_stranger';
INSERT INTO ork_credential (`key`, expiration, resetrequest) SELECT 'RQ5XEL5CiVTX02RH.z1FRQKPISQU67WkwJ.S8nde519nisemAc4Z.rfkntwjqIyQU7psR.', DATE_ADD(NOW(), INTERVAL 2 YEAR), 0 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM ork_credential WHERE `key` = 'RQ5XEL5CiVTX02RH.z1FRQKPISQU67WkwJ.S8nde519nisemAc4Z.rfkntwjqIyQU7psR.');
UPDATE ork_credential SET expiration = DATE_ADD(NOW(), INTERVAL 2 YEAR) WHERE `key` = 'RQ5XEL5CiVTX02RH.z1FRQKPISQU67WkwJ.S8nde519nisemAc4Z.rfkntwjqIyQU7psR.';

INSERT INTO ork_mundane (given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token, waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until, active, park_member_since)
SELECT 'Regalia', 'E2E', '', 'regalia_e2e_coord', 'Regalia E2E Coord <i>', '', 8, 1, '', '', DATE_ADD(NOW(), INTERVAL 2 YEAR), 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', '', '0000-00-00', 1, CURDATE() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ork_mundane WHERE username = 'regalia_e2e_coord');
UPDATE ork_mundane SET persona = 'Regalia E2E Coord <i>', park_id = 8, kingdom_id = 1, password_salt = 'e2e0e2e0e2e0e2e0e2e0e2e0e2e0e2e0', password_expires = DATE_ADD(NOW(), INTERVAL 2 YEAR), active = 1, suspended = 0, penalty_box = 0, is_legend = 0 WHERE username = 'regalia_e2e_coord';
INSERT INTO ork_credential (`key`, expiration, resetrequest) SELECT '1gDxQG3dN7e/XUjGQQQ4agJDDOJCPoPEzIDQlM/R/iR0tWgulfiVuOWjl1nwm217r1IWM.', DATE_ADD(NOW(), INTERVAL 2 YEAR), 0 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM ork_credential WHERE `key` = '1gDxQG3dN7e/XUjGQQQ4agJDDOJCPoPEzIDQlM/R/iR0tWgulfiVuOWjl1nwm217r1IWM.');
UPDATE ork_credential SET expiration = DATE_ADD(NOW(), INTERVAL 2 YEAR) WHERE `key` = '1gDxQG3dN7e/XUjGQQQ4agJDDOJCPoPEzIDQlM/R/iR0tWgulfiVuOWjl1nwm217r1IWM.';

SET @owner    = (SELECT mundane_id FROM ork_mundane WHERE username = 'regalia_e2e_owner');
SET @officer  = (SELECT mundane_id FROM ork_mundane WHERE username = 'regalia_e2e_officer');
SET @maker    = (SELECT mundane_id FROM ork_mundane WHERE username = 'regalia_e2e_maker');
SET @stranger = (SELECT mundane_id FROM ork_mundane WHERE username = 'regalia_e2e_stranger');
SET @coord    = (SELECT mundane_id FROM ork_mundane WHERE username = 'regalia_e2e_coord');

-- Park edit authority for the officer; the coordinator of kingdom 1.
INSERT INTO ork_authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role)
SELECT @officer, 7, 0, 0, 0, 'edit' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ork_authorization WHERE mundane_id = @officer AND park_id = 7);
INSERT IGNORE INTO ork_regalia_coordinator (kingdom_id, mundane_id, appointed_by) VALUES (1, @coord, @officer);

-- Two park courts, to move a line between.
INSERT INTO ork_court (kingdom_id, park_id, issued_by, name, court_date, status, mode, created_by)
SELECT 1, 7, 'local', 'Regalia E2E Court', DATE_ADD(CURDATE(), INTERVAL 60 DAY), 'draft', 'plan', @officer FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ork_court WHERE name = 'Regalia E2E Court');
INSERT INTO ork_court (kingdom_id, park_id, issued_by, name, court_date, status, mode, created_by)
SELECT 1, 7, 'local', 'Regalia E2E Later Court', DATE_ADD(CURDATE(), INTERVAL 90 DAY), 'draft', 'plan', @officer FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ork_court WHERE name = 'Regalia E2E Later Court');
SET @court = (SELECT MIN(court_id) FROM ork_court WHERE name = 'Regalia E2E Court');
SET @later = (SELECT MIN(court_id) FROM ork_court WHERE name = 'Regalia E2E Later Court');
UPDATE ork_court SET court_date = DATE_ADD(CURDATE(), INTERVAL 60 DAY), status = 'draft' WHERE court_id = @court;
UPDATE ork_court SET court_date = DATE_ADD(CURDATE(), INTERVAL 90 DAY), status = 'draft' WHERE court_id = @later;

-- Start over: these accounts' regalia, and the two courts' lines.
DELETE FROM ork_court_regalia_item WHERE court_award_id IN (SELECT court_award_id FROM ork_court_award WHERE court_id IN (@court, @later));
DELETE FROM ork_court_award WHERE court_id IN (@court, @later);
DELETE FROM ork_regalia_assignment WHERE mundane_id IN (@owner, @coord);
DELETE FROM ork_regalia_value WHERE mundane_id IN (@owner, @coord);
DELETE FROM ork_regalia_profile WHERE mundane_id IN (@owner, @coord);
DELETE FROM ork_regalia_maker WHERE mundane_id IN (@owner, @coord);
DELETE FROM ork_notification WHERE mundane_id IN (@owner, @officer, @maker, @stranger, @coord);

-- A Paragon, a Masterhood and a Noble Title for the owner, and a Knighthood for
-- the coordinator, whose desk must not show it.
INSERT INTO ork_court_award (court_id, mundane_id, kingdomaward_id, `rank`, sort_order, status) VALUES
    (@court, @owner, 40, 0, 1, 'planned'),
    (@court, @owner, 1, 0, 2, 'planned'),
    (@court, @owner, 52, 0, 3, 'planned'),
    (@court, @coord, 17, 0, 4, 'planned');
INSERT INTO ork_court_regalia_item (court_award_id, piece, sort_order, created_by)
SELECT court_award_id, 'belt', 1, @officer FROM ork_court_award WHERE court_id = @court AND mundane_id = @coord;
