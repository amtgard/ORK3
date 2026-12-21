-- Minimal synthetic seed for cloud/CI sessions where the real catalog extracts (mirror) are unavailable.
-- Everything here is fictional: no real players, emails, or kingdoms. Loaded by ork-db-schema after the schema.
-- Catalog tables (class/award/parktitle/pronoun) are placeholders; replace with a real catalog export when available.
-- Login: admin / password  (credential row built with OrkDb\SeedTestCredentials::credentialKey, salt = md5('ork3-test-seed:admin:1')).
SET FOREIGN_KEY_CHECKS=0;
SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';

INSERT INTO ork_pronoun (pronoun_id, subject, object, possessive, possessivepronoun, reflexive) VALUES
  (1,'she','her','her','hers','herself'),(2,'he','him','his','his','himself'),(3,'they','them','their','theirs','themself');

INSERT INTO ork_class (class_id, name, active) VALUES
  (1,'Anti-Paladin',1),(2,'Archer',1),(3,'Assassin',1),(4,'Barbarian',1),(5,'Bard',1),(6,'Druid',1),(7,'Healer',1),
  (8,'Monk',1),(9,'Monster',1),(10,'Paladin',1),(11,'Peasant',1),(12,'Scout',1),(13,'Warrior',1),(14,'Wizard',1),
  (15,'Color',1),(16,'Reeve',1);

INSERT INTO ork_kingdom (kingdom_id, name, abbreviation, parent_kingdom_id) VALUES (1,'Kingdom of Test Hollow','KTH',0),(2,'Kingdom of Sample Fen','KSF',0);

INSERT INTO ork_park (park_id, kingdom_id, name, abbreviation, url, address, city, province, postal_code,
                      google_geocode, latitude, longitude, location, map_url, description, directions) VALUES
  (1,1,'Barrow Downs','BD','','1 Example Rd','Exampleton','TX','00000','',30.0,-97.0,'','','Synthetic park one.',''),
  (2,1,'Marsh End','ME','','2 Example Rd','Sampleville','TX','00001','',30.5,-97.5,'','','Synthetic park two.',''),
  (3,2,'Fen Gate','FG','','3 Example Rd','Fenton','OK','00002','',35.0,-97.0,'','','Synthetic park in the second kingdom.','');

INSERT INTO ork_parktitle (parktitle_id, kingdom_id, title, class, minimumattendance, minimumcutoff, period, period_length) VALUES
  (1,1,'Baron',0,5,1,'month',6),(2,1,'Viscount',0,8,1,'month',6),(3,1,'Count',0,12,1,'month',6),(4,1,'Duke',0,16,1,'month',6);

INSERT INTO ork_award (award_id, name, proposed_name, deprecate, is_ladder, is_title, title_class, peerage, crown_points, crown_limit, officer_role) VALUES
  (1,'Order of the Rose','',0,1,0,0,'None',0,0,'none'),
  (2,'Order of the Smith','',0,1,0,0,'None',0,0,'none'),
  (3,'Order of the Lion','',0,1,0,0,'None',0,0,'none'),
  (4,'Order of the Warrior','',0,1,0,0,'None',0,0,'none'),
  (5,'Order of the Garber','',0,1,0,0,'None',0,0,'none'),
  (6,'Order of the Owl','',0,1,0,0,'None',0,0,'none'),
  (7,'Order of the Dragon','',0,1,0,0,'None',0,0,'none'),
  (8,'Order of the Flame','',0,1,0,0,'None',0,0,'none'),
  (9,'Master Rose','',0,0,1,0,'Master',0,0,'none'),
  (10,'Knight of the Sword','',0,0,1,0,'Knight',0,0,'none'),
  (11,'Squire','',0,0,1,0,'Squire',0,0,'none'),
  (12,'Page','',0,0,1,0,'Page',0,0,'none'),
  (13,'Baron','',0,0,1,0,'None',0,0,'none'),
  (14,'Paragon Warrior','',0,0,1,4,'Paragon',0,0,'none'),
  (15,'Kingdom Champion','',0,0,0,0,'Kingdom-Level-Award',0,0,'none'),
  (16,'Prime Minister','',0,0,0,0,'None',0,0,'kingdom'),
  (17,'Park Monarch','',0,0,0,0,'None',0,0,'park'),
  (18,'Deprecated Test Award','',1,0,0,0,'None',0,0,'none');

INSERT INTO ork_mundane (mundane_id, given_name, surname, other_name, username, persona, email, park_id, kingdom_id, token,
                         waiver_ext, password_expires, password_salt, xtoken, reeve_qualified_until, active, pronoun_id) VALUES
  (1,'Ada','Admin','','admin','Admin Seed','admin@example.invalid',1,1,'','','2030-01-01 00:00:00','790e9f39210cba5d70da29675c0a4db7','','0000-00-00',1,3),
  (2,'Bryn','Barrow','','bryn_b','Bryn of Barrow','bryn@example.invalid',1,1,'','','2030-01-01 00:00:00','','','0000-00-00',1,1),
  (3,'Corin','Marsh','','corin_m','Corin Marsh','corin@example.invalid',2,1,'','','2030-01-01 00:00:00','','','0000-00-00',1,2),
  (4,'Dale','Downs','','dale_d','Dale Downs','dale@example.invalid',1,1,'','','2030-01-01 00:00:00','','','0000-00-00',1,3),
  (5,'Edda','End','','edda_e','Edda End','edda@example.invalid',2,1,'','','2030-01-01 00:00:00','','','0000-00-00',1,1),
  (6,'Fenn','Gate','','fenn_g','Fenn Gate','fenn@example.invalid',3,2,'','','2030-01-01 00:00:00','','','0000-00-00',1,3);

INSERT INTO ork_authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (1,0,1,0,0,'admin');

INSERT INTO ork_credential (`key`, expiration, resetrequest) VALUES
  ('QqC8nmZM7n9ELvW4bPo/D4x5OSjT2R4IpHwFS8lCyjqVFMi0N/HzWBbwp2Dvf4VPfeV1..','2030-01-01 00:00:00',0);

INSERT INTO ork_kingdomaward (kingdom_id, award_id, name, is_ladder, is_title, title_class)
  SELECT k.kingdom_id, a.award_id, a.name, a.is_ladder, a.is_title, a.title_class FROM ork_award a JOIN ork_kingdom k WHERE a.deprecate = 0;

INSERT INTO ork_event (event_id, kingdom_id, park_id, mundane_id, unit_id, name) VALUES (1,1,1,1,0,'Test Hollow Gathering');
INSERT INTO ork_event_calendardetail (event_calendardetail_id, event_id, price, event_start, event_end, description, url, url_name,
    address, province, postal_code, city, country, map_url, map_url_name, google_geocode, location, latitude, longitude) VALUES
  (1,1,0.00,DATE_ADD(CURDATE(), INTERVAL 30 DAY),DATE_ADD(CURDATE(), INTERVAL 32 DAY),'Synthetic seed event.','','',
   '1 Example Rd','TX','00000','Exampleton','USA','','','','',30.0,-97.0);

SET FOREIGN_KEY_CHECKS=1;
