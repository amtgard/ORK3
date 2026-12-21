-- Minimal synthetic seed for cloud/CI sessions where the real catalog extracts (mirror) are unavailable.
-- Everything here is fictional: no real players, emails, or kingdoms. Loaded by ork-db-schema after the schema.
-- Catalogs: ork_award is the kingdom-award-admin 'System Standard Awards' list (names + title class); ids follow
-- Award::GetLadderMasterMap / GetClassParagonMap / GetKnightAwardMap where code pins them, 100+ otherwise.
-- Class ids follow Attendance::_create_system_classes. Peerage/officer_role/is_ladder on unpinned rows are best guesses.
-- Logins: admin / password and megiddo / test-db-player (the accounts tools/ork-db SeedTestCredentials and the unit tests use);
-- Credential rows are built with OrkDb\SeedTestCredentials::credentialKey, salt = md5('ork3-test-seed:<username>:<mundane_id>').
SET FOREIGN_KEY_CHECKS=0;
SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';

INSERT INTO ork_pronoun (pronoun_id, subject, object, possessive, possessivepronoun, reflexive) VALUES
  (1,'she','her','her','hers','herself'),(2,'he','him','his','his','himself'),(3,'they','them','their','theirs','themself');

INSERT INTO ork_class (class_id, name, active) VALUES
  (1,'Anti-Paladin',1),
  (2,'Archer',1),
  (3,'Assassin',1),
  (4,'Barbarian',1),
  (5,'Bard',1),
  (6,'Color',1),
  (7,'Druid',1),
  (8,'Healer',1),
  (9,'Monk',1),
  (10,'Monster',1),
  (11,'Paladin',1),
  (12,'Peasant',1),
  (13,'Reeve',1),
  (14,'Scout',1),
  (15,'Warrior',1),
  (16,'Wizard',1);

INSERT INTO ork_kingdom (kingdom_id, name, abbreviation, parent_kingdom_id) VALUES (10,'Kingdom of Test Hollow','KTH',0),(11,'Kingdom of Sample Fen','KSF',0);

INSERT INTO ork_park (park_id, kingdom_id, name, abbreviation, url, address, city, province, postal_code,
                      google_geocode, latitude, longitude, location, map_url, description, directions) VALUES
  (10,10,'Barrow Downs','BD','','1 Example Rd','Exampleton','TX','00000','',30.0,-97.0,'','','Synthetic park one.',''),
  (11,10,'Marsh End','ME','','2 Example Rd','Sampleville','TX','00001','',30.5,-97.5,'','','Synthetic park two.',''),
  (12,11,'Fen Gate','FG','','3 Example Rd','Fenton','OK','00002','',35.0,-97.0,'','','Synthetic park in the second kingdom.','');

INSERT INTO ork_parktitle (parktitle_id, kingdom_id, title, class, minimumattendance, minimumcutoff, period, period_length) VALUES
  (1,10,'Shire',0,5,1,'month',6),(2,10,'Barony',0,10,1,'month',6),(3,10,'Duchy',0,16,1,'month',6);

INSERT INTO ork_award (award_id, name, proposed_name, deprecate, is_ladder, is_title, title_class, peerage, crown_points, crown_limit, officer_role) VALUES
  (100,'Archduchess','',0,0,1,100,'None',0,0,'none'),
  (66,'Archduke','',0,0,1,100,'None',0,0,'none'),
  (101,'Baron','',0,0,1,50,'None',0,0,'none'),
  (102,'Baroness','',0,0,1,50,'None',0,0,'none'),
  (54,'Baronet','',0,0,1,40,'None',0,0,'none'),
  (103,'Baronetess','',0,0,1,40,'None',0,0,'none'),
  (104,'Baronial Champion','',0,0,0,0,'None',0,0,'park'),
  (105,'Baronial Regent','',0,0,0,0,'None',0,0,'park'),
  (106,'Baronial Seneschal','',0,0,0,0,'None',0,0,'park'),
  (244,'Battlemaster','',0,0,1,10,'Master',0,0,'none'),
  (107,'Count','',0,0,1,70,'None',0,0,'none'),
  (61,'Countess','',0,0,1,70,'None',0,0,'none'),
  (246,'Custom Title','',0,0,0,0,'None',0,0,'none'),
  (108,'Defender','',0,0,1,10,'None',0,0,'none'),
  (109,'Director of the Board','',0,0,0,0,'None',0,0,'bod'),
  (110,'Dragonmaster','',0,0,1,0,'Master',0,0,'none'),
  (111,'Ducal Chancellor','',0,0,0,0,'None',0,0,'park'),
  (112,'Ducal Defender','',0,0,0,0,'None',0,0,'none'),
  (113,'Ducal Regent','',0,0,0,0,'None',0,0,'park'),
  (114,'Duchess','',0,0,1,90,'None',0,0,'none'),
  (115,'Duke','',0,0,1,90,'None',0,0,'none'),
  (116,'Grand Ducal Defender','',0,0,0,0,'None',0,0,'none'),
  (117,'Grand Ducal Regent','',0,0,0,0,'None',0,0,'park'),
  (118,'Grand Duchess','',0,0,1,110,'None',0,0,'none'),
  (119,'Grand Duke','',0,0,1,110,'None',0,0,'none'),
  (120,'Kingdom Champion','',0,0,0,0,'None',0,0,'kingdom'),
  (121,'Kingdom Monarch','',0,0,0,0,'None',0,0,'kingdom'),
  (122,'Kingdom Prime Minister','',0,0,0,0,'None',0,0,'kingdom'),
  (123,'Kingdom Regent','',0,0,0,0,'None',0,0,'kingdom'),
  (245,'Knight of Battle','',0,0,1,20,'Knight',0,0,'none'),
  (18,'Knight of the Crown','',0,0,1,20,'Knight',0,0,'none'),
  (17,'Knight of the Flame','',0,0,1,20,'Knight',0,0,'none'),
  (19,'Knight of the Serpent','',0,0,1,20,'Knight',0,0,'none'),
  (20,'Knight of the Sword','',0,0,1,20,'Knight',0,0,'none'),
  (53,'Lady','',0,0,1,30,'None',0,0,'none'),
  (52,'Lord','',0,0,1,30,'None',0,0,'none'),
  (124,'Lord''s Page','',0,0,1,5,'Lords-Page',0,0,'none'),
  (125,'Man-at-Arms','',0,0,1,5,'Man-At-Arms',0,0,'none'),
  (126,'Marquess','',0,0,1,80,'None',0,0,'none'),
  (127,'Marquis','',0,0,1,80,'None',0,0,'none'),
  (240,'Master Crown','',0,0,1,10,'Master',0,0,'none'),
  (5,'Master Dragon','',0,0,1,10,'Master',0,0,'none'),
  (6,'Master Garber','',0,0,1,10,'Master',0,0,'none'),
  (11,'Master Griffin','',0,0,1,10,'Master',0,0,'none'),
  (10,'Master Hydra','',0,0,1,10,'Master',0,0,'none'),
  (7,'Master Jovius','',0,0,1,10,'Master',0,0,'none'),
  (3,'Master Lion','',0,0,1,10,'Master',0,0,'none'),
  (9,'Master Mask','',0,0,1,10,'Master',0,0,'none'),
  (4,'Master Owl','',0,0,1,10,'Master',0,0,'none'),
  (1,'Master Rose','',0,0,1,10,'Master',0,0,'none'),
  (2,'Master Smith','',0,0,1,10,'Master',0,0,'none'),
  (8,'Master Zodiac','',0,0,1,10,'Master',0,0,'none'),
  (243,'Order of Battle','',0,1,0,0,'None',0,0,'none'),
  (239,'Order of the Crown','',0,1,0,0,'None',0,0,'none'),
  (25,'Order of the Dragon','',0,1,0,0,'None',0,0,'none'),
  (34,'Order of the Flame','',0,1,0,0,'None',0,0,'none'),
  (26,'Order of the Garber','',0,1,0,0,'None',0,0,'none'),
  (33,'Order of the Griffin','',0,1,0,0,'None',0,0,'none'),
  (32,'Order of the Hydra','',0,1,0,0,'None',0,0,'none'),
  (28,'Order of the Jovius','',0,1,0,0,'None',0,0,'none'),
  (23,'Order of the Lion','',0,1,0,0,'None',0,0,'none'),
  (29,'Order of the Mask','',0,1,0,0,'None',0,0,'none'),
  (24,'Order of the Owl','',0,1,0,0,'None',0,0,'none'),
  (21,'Order of the Rose','',0,1,0,0,'None',0,0,'none'),
  (22,'Order of the Smith','',0,1,0,0,'None',0,0,'none'),
  (31,'Order of the Walker in the Middle','',0,1,0,0,'None',0,0,'none'),
  (27,'Order of the Warrior','',0,1,0,0,'None',0,0,'none'),
  (30,'Order of the Zodiac','',0,1,0,0,'None',0,0,'none'),
  (128,'Page','',0,0,1,5,'Page',0,0,'none'),
  (37,'Paragon Anti-Paladin','',0,0,1,10,'Paragon',0,0,'none'),
  (38,'Paragon Archer','',0,0,1,10,'Paragon',0,0,'none'),
  (39,'Paragon Assassin','',0,0,1,10,'Paragon',0,0,'none'),
  (40,'Paragon Barbarian','',0,0,1,10,'Paragon',0,0,'none'),
  (41,'Paragon Bard','',0,0,1,10,'Paragon',0,0,'none'),
  (241,'Paragon Color','',0,0,1,10,'Paragon',0,0,'none'),
  (42,'Paragon Druid','',0,0,1,10,'Paragon',0,0,'none'),
  (43,'Paragon Healer','',0,0,1,10,'Paragon',0,0,'none'),
  (44,'Paragon Monk','',0,0,1,10,'Paragon',0,0,'none'),
  (45,'Paragon Monster','',0,0,1,10,'Paragon',0,0,'none'),
  (46,'Paragon Paladin','',0,0,1,10,'Paragon',0,0,'none'),
  (47,'Paragon Peasant','',0,0,1,10,'Paragon',0,0,'none'),
  (129,'Paragon Raider','',0,0,1,10,'Paragon',0,0,'none'),
  (130,'Paragon Reeve','',0,0,1,10,'Paragon',0,0,'none'),
  (242,'Paragon Scout','',0,0,1,10,'Paragon',0,0,'none'),
  (49,'Paragon Warrior','',0,0,1,10,'Paragon',0,0,'none'),
  (50,'Paragon Wizard','',0,0,1,10,'Paragon',0,0,'none'),
  (131,'Principality Champion','',0,0,0,0,'None',0,0,'principality'),
  (132,'Principality Monarch','',0,0,0,0,'None',0,0,'principality'),
  (133,'Principality Prime Minister','',0,0,0,0,'None',0,0,'principality'),
  (134,'Principality Regent','',0,0,0,0,'None',0,0,'principality'),
  (135,'Provincial Baron','',0,0,0,0,'None',0,0,'principality'),
  (136,'Provincial Baroness','',0,0,0,0,'None',0,0,'principality'),
  (137,'Provincial Champion','',0,0,0,0,'None',0,0,'principality'),
  (138,'Provincial Duchess','',0,0,0,0,'None',0,0,'principality'),
  (139,'Provincial Duke','',0,0,0,0,'None',0,0,'principality'),
  (140,'Provincial Grand Duchess','',0,0,0,0,'None',0,0,'principality'),
  (141,'Provincial Grand Duke','',0,0,0,0,'None',0,0,'principality'),
  (142,'Sheriff','',0,0,0,0,'None',0,0,'park'),
  (143,'Shire Clerk','',0,0,0,0,'None',0,0,'park'),
  (144,'Shire Regent','',0,0,0,0,'None',0,0,'park'),
  (145,'Squire','',0,0,1,15,'Squire',0,0,'none'),
  (146,'Viscount','',0,0,1,60,'None',0,0,'none'),
  (147,'Viscountess','',0,0,1,60,'None',0,0,'none'),
  (12,'Warlord','',0,0,1,10,'Master',0,0,'none'),
  (148,'Weaponmaster','',0,0,1,10,'Master',0,0,'none'),
  (94,'Custom Award','',0,0,0,0,'None',0,0,'none');

INSERT INTO ork_mundane (mundane_id, given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token,
                         waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until, active, pronoun_id, token_expires) VALUES
  (1,'Ada','Admin','','admin','Admin Seed','admin@example.invalid',10,10,'','','2030-01-01 00:00:00','790e9f39210cba5d70da29675c0a4db7','','0000-00-00',1,3,'2030-01-01 00:00:00'),
  (2,'Bryn','Barrow','','bryn_b','Bryn of Barrow','bryn@example.invalid',10,10,'','','2030-01-01 00:00:00','','','0000-00-00',1,1,'2030-01-01 00:00:00'),
  (3,'Corin','Marsh','','corin_m','Corin Marsh','corin@example.invalid',11,10,'','','2030-01-01 00:00:00','','','0000-00-00',1,2,'2030-01-01 00:00:00'),
  (4,'Dale','Downs','','dale_d','Dale Downs','dale@example.invalid',10,10,'','','2030-01-01 00:00:00','','','0000-00-00',1,3,'2030-01-01 00:00:00'),
  (5,'Edda','End','','edda_e','Edda End','edda@example.invalid',11,10,'','','2030-01-01 00:00:00','','','0000-00-00',1,1,'2030-01-01 00:00:00'),
  (7,'Meg','Seed','','megiddo','Megiddo Seed','megiddo@example.invalid',10,10,'','','2030-01-01 00:00:00','2b358448ce0cd23bb545272257121647','','0000-00-00',1,3,'2030-01-01 00:00:00'),
  (6,'Fenn','Gate','','fenn_g','Fenn Gate','fenn@example.invalid',12,11,'','','2030-01-01 00:00:00','','','0000-00-00',1,3,'2030-01-01 00:00:00');

-- Kingdom officers (park_id 0 = kingdom level). Roles match the officer directory columns; GMR left vacant on purpose.
INSERT INTO ork_officer (kingdom_id, park_id, mundane_id, role, system, authorization_id) VALUES
  (10,0,2,'Monarch',0,0),(10,0,3,'Regent',0,0),(10,0,4,'Prime Minister',0,0),(10,0,5,'Champion',0,0),
  (11,0,6,'Monarch',0,0);

INSERT INTO ork_authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (1,0,0,0,0,'admin');

INSERT INTO ork_credential (`key`, expiration, resetrequest) VALUES
  ('QqC8nmZM7n9ELvW4bPo/D4x5OSjT2R4IpHwFS8lCyjqVFMi0N/HzWBbwp2Dvf4VPfeV1..','2030-01-01 00:00:00',0),
  ('yxnC//D0IxfMKM83n.hDEX5qwYZC48f3JD/z.3hLwq5xChnG/3lV9p7LXKQLp3uS7HanU/','2030-01-01 00:00:00',0);

-- Start low: Award::pseudoLadderKingdomAwardIds() hardcodes production ids (6045, 6050, 6171, ...) that the grid treats specially.
ALTER TABLE ork_kingdomaward AUTO_INCREMENT = 1;
INSERT INTO ork_kingdomaward (kingdom_id, award_id, name, is_ladder, is_title, title_class)
  SELECT k.kingdom_id, a.award_id, a.name, a.is_ladder, a.is_title, a.title_class FROM ork_award a JOIN ork_kingdom k WHERE a.deprecate = 0;
INSERT INTO ork_kingdomaward (kingdom_id, award_id, name, is_ladder, is_title, title_class) VALUES
  (10,130,'Master Reeve',0,0,0),
  (10,37,'Paragon AntiPaladin',0,0,0),
  (10,125,'Woman-at-Arms',0,0,0),
  (10,0,'Baronial Guildmaster of Reeves',0,0,0),
  (10,0,'Baronial Prime Minister',0,0,0),
  (10,0,'Ducal Champion',0,0,0),
  (10,0,'Ducal Guildmaster of Reeves',0,0,0),
  (10,0,'Ducal Prime Minister',0,0,0),
  (10,0,'Esquire',0,0,0),
  (10,0,'Grand Ducal Champion',0,0,0),
  (10,0,'Grand Ducal Guildmaster of Reeves',0,0,0),
  (10,0,'Grand Ducal Prime Minister',0,0,0),
  (10,0,'Justicar',0,0,0),
  (10,0,'Kingdom Guildmaster of Reeves',0,0,0),
  (10,0,'Kingdom Senator',0,0,0),
  (10,0,'Kingdom Spotlight',0,0,0),
  (10,0,'Master',0,0,0),
  (10,0,'Principality Guildmaster of Reeves',0,0,0),
  (10,0,'Shire Champion',0,0,0),
  (10,0,'Shire Guildmaster of Reeves',0,0,0),
  (10,0,'Shire Prime Minister',0,0,0),
  (10,0,'Walker In The Middle',0,0,0);

-- Attendance history (fictional). Dates are relative to CURDATE() so the seed does not rot. Shape modelled on park
-- attendance reports: a few frequent attenders (about one sign-in a week) and a long tail of occasional ones.
-- Some older rows are online (online=1) so the online/in-person split has something to split. They are kept more
-- than 14 months old: the park-average reports look back 12 months and their tests assume no recent online attendance.
INSERT INTO ork_attendance (mundane_id, class_id, date, date_year, date_month, date_week3, date_week6, park_id, kingdom_id,
                            event_id, event_calendardetail_id, credits, persona, flavor, note, by_whom_id, entered_at, online)
WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < 119),
  p(mundane_id, cnt, step, park_id, kingdom_id, online_every, persona) AS (
    SELECT 2, 120, 9, 10, 10, 4, 'Bryn of Barrow'
    UNION ALL SELECT 3, 60, 17, 11, 10, 5, 'Corin Marsh'
    UNION ALL SELECT 4, 24, 40, 10, 10, 0, 'Dale Downs'
    UNION ALL SELECT 5, 12, 80, 11, 10, 0, 'Edda End'
    UNION ALL SELECT 6, 30, 30, 12, 11, 0, 'Fenn Gate'
    UNION ALL SELECT 1, 40, 25, 10, 10, 0, 'Admin Seed'),
  d AS (SELECT p.*, n.i, CURDATE() - INTERVAL (n.i * p.step + p.mundane_id) DAY AS dt FROM p JOIN n ON n.i < p.cnt)
SELECT mundane_id, CASE i % 3 WHEN 0 THEN 12 WHEN 1 THEN 6 ELSE 10 END, dt, YEAR(dt), MONTH(dt), WEEK(dt, 3), WEEK(dt, 6),
       park_id, kingdom_id, 0, 0, 1.00, persona, '', '', mundane_id, dt, IF(online_every > 0 AND i % online_every = 0 AND dt < CURDATE() - INTERVAL 14 MONTH, 1, 0)
FROM d;

-- Awards ledger (fictional). (player, award_id, rank, days ago, kingdom). Ladder ranks climb over time; one Master.
INSERT INTO ork_awards (kingdomaward_id, mundane_id, stripped_from, unit_id, park_id, kingdom_id, team_id, rank, date, given_by_id,
                        note, at_park_id, at_kingdom_id, at_event_id, custom_name, alias_award_id, award_id, by_whom_id, entered_at, revoked)
SELECT ka.kingdomaward_id, a.mundane_id, 0, 0, m.park_id, m.kingdom_id, 0, a.rnk, CURDATE() - INTERVAL a.days_ago DAY, 1,
       '', m.park_id, m.kingdom_id, 0, '', 0, a.award_id, 1, NOW(), 0
FROM (
  SELECT 2 AS mundane_id, 21 AS award_id, 1 AS rnk, 900 AS days_ago UNION ALL SELECT 2, 21, 2, 780 UNION ALL SELECT 2, 21, 3, 640
  UNION ALL SELECT 2, 21, 4, 500 UNION ALL SELECT 2, 21, 5, 330 UNION ALL SELECT 2, 21, 6, 150
  UNION ALL SELECT 2, 23, 1, 700 UNION ALL SELECT 2, 23, 2, 420 UNION ALL SELECT 2, 23, 3, 90
  UNION ALL SELECT 2, 22, 1, 600 UNION ALL SELECT 2, 22, 2, 200 UNION ALL SELECT 2, 1, 0, 60
  UNION ALL SELECT 3, 21, 1, 800 UNION ALL SELECT 3, 21, 2, 400 UNION ALL SELECT 3, 21, 3, 120
  UNION ALL SELECT 3, 27, 1, 500 UNION ALL SELECT 3, 27, 2, 140 UNION ALL SELECT 3, 26, 1, 260
  UNION ALL SELECT 4, 21, 1, 300 UNION ALL SELECT 4, 22, 1, 180
  UNION ALL SELECT 5, 25, 1, 450 UNION ALL SELECT 5, 25, 2, 110
  UNION ALL SELECT 6, 21, 1, 520 UNION ALL SELECT 6, 21, 2, 200
) a
JOIN ork_mundane m ON m.mundane_id = a.mundane_id
JOIN ork_kingdomaward ka ON ka.kingdom_id = m.kingdom_id AND ka.award_id = a.award_id AND ka.name = (SELECT name FROM ork_award WHERE award_id = a.award_id);

INSERT INTO ork_event (event_id, kingdom_id, park_id, mundane_id, unit_id, name) VALUES (1,10,10,1,0,'Test Hollow Gathering');
INSERT INTO ork_event_calendardetail (event_calendardetail_id, event_id, price, event_start, event_end, description, url, url_name,
    address, province, postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude) VALUES
  (1,1,0.00,DATE_ADD(CURDATE(), INTERVAL 30 DAY),DATE_ADD(CURDATE(), INTERVAL 32 DAY),'Synthetic seed event.','','',
   '1 Example Rd','TX','00000','Exampleton','USA','','','','',30.0,-97.0);

SET FOREIGN_KEY_CHECKS=1;
