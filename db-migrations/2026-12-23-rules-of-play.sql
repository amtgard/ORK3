-- ============================================================================
-- Rules of Play reference data: classes, abilities, spell lists, Archetypes.
--
-- Eleven ork_rop_* tables. Reference data only: nothing here holds player
-- records, and no existing ORK table is changed.
--
-- One set of rows per rulebook edition, so a new edition can be loaded and
-- checked before is_current is moved to it. Within an edition
-- slug is the stable name of a row, and reloading the data keeps every id, so
-- other tables may point at rop_ability_id, rop_class_id and class_ability_id.
--
-- rop_class_id is NOT the class_id of ork_class. ork_class is the list of things a
-- player can sign in as, for all time; ork_rop_class is what one edition says
-- about a class. Its class_id column joins the two. There is no foreign key
-- because ork_class may still be MyISAM.
--
-- Additive and re-runnable: every statement is CREATE TABLE IF NOT EXISTS.
-- Afterwards, restart the app container to clear the APCu schema cache.
-- ============================================================================

CREATE TABLE IF NOT EXISTS ork_rop_edition (
  edition_id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  version                VARCHAR(10) NOT NULL,
  name                   VARCHAR(50) NOT NULL,
  release_date           DATE NOT NULL,
  is_current             TINYINT(1) NOT NULL DEFAULT 0,   -- set by an admin; the data load never moves it
  data_version           VARCHAR(20) NOT NULL,            -- schema_version of the source data set
  points_per_level       TINYINT UNSIGNED NOT NULL,       -- magic points a Magic User gets from each level
  points_roll_down       TINYINT(1) NOT NULL,             -- points may be spent at a lower level, never a higher one
  points_text            TEXT NOT NULL,
  charge_spreads_text    TEXT NOT NULL,                   -- martial classes: one Chargeable copy makes the others Chargeable
  copyright              VARCHAR(255) NOT NULL,
  PRIMARY KEY (edition_id),
  UNIQUE KEY uq_version (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_rop_class (
  rop_class_id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  edition_id             INT UNSIGNED NOT NULL,
  class_id               INT NULL,                        -- the ork_class row, matched by name when the data is loaded
  sort_order             SMALLINT UNSIGNED NOT NULL,      -- rulebook order
  slug                   VARCHAR(50) NOT NULL,
  name                   VARCHAR(50) NOT NULL,
  kind                   ENUM('martial','magic-user') NOT NULL,
  description            TEXT NOT NULL,
  examples               TEXT NOT NULL,
  garb_text              TEXT NOT NULL,
  sash_color             VARCHAR(50) NOT NULL,
  requirement_text       VARCHAR(255) NULL,
  requirement_min_level  TINYINT UNSIGNED NULL,           -- level needed in any class before playing this one
  armor_max_points       TINYINT UNSIGNED NOT NULL,       -- 0 = no armor
  shield_max_size        VARCHAR(20) NULL,                -- NULL = no shield
  ltp_text               TEXT NOT NULL,                   -- Look The Part, as printed
  ltp_magic_points       TINYINT UNSIGNED NULL,           -- extra points at the highest level
  ltp_choose             TINYINT UNSIGNED NULL,           -- pick this many of the look_the_part rows; NULL = gets them all
  printed_pages          VARCHAR(20) NOT NULL,
  source_file            VARCHAR(150) NOT NULL,
  PRIMARY KEY (rop_class_id),
  UNIQUE KEY uq_edition_slug (edition_id, slug),
  KEY idx_class (class_id),
  CONSTRAINT fk_rop_class_edition FOREIGN KEY (edition_id) REFERENCES ork_rop_edition (edition_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_rop_class_weapon (
  rop_class_id           INT UNSIGNED NOT NULL,
  weapon                 VARCHAR(30) NOT NULL,            -- 'all-melee' is kept as printed, not expanded
  sort_order             SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (rop_class_id, weapon),
  CONSTRAINT fk_rop_class_weapon_class FOREIGN KEY (rop_class_id) REFERENCES ork_rop_class (rop_class_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_rop_ability (
  rop_ability_id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  edition_id             INT UNSIGNED NOT NULL,
  ability_id             SMALLINT UNSIGNED NOT NULL,      -- the permanent Amtgard ID, the same in every edition
  slug                   VARCHAR(60) NOT NULL,
  name                   VARCHAR(60) NOT NULL,
  kind                   ENUM('ability','class-trait') NOT NULL,
  type                   VARCHAR(30) NOT NULL,            -- Verbal, Enchantment, Magic Ball, Specialty Arrow, Meta-Magic, Trait, Archetype
  school                 VARCHAR(30) NOT NULL,
  range_text             VARCHAR(60) NULL,                -- as printed, may cover several classes; prefer ork_rop_class_ability
  incantation_text       TEXT NULL,
  incantation_repeat     TINYINT UNSIGNED NULL,
  incantation_raw        TEXT NULL,                       -- as printed, with quotes and repeats
  material_text          VARCHAR(255) NULL,
  material_kind          VARCHAR(30) NULL,                -- strip, magic-ball, arrow-cover ...
  material_colors        TEXT NULL,                       -- JSON string array
  effect                 TEXT NOT NULL,
  limitations            TEXT NULL,
  note                   TEXT NULL,
  printed_page           SMALLINT UNSIGNED NULL,
  source_file            VARCHAR(150) NOT NULL,
  PRIMARY KEY (rop_ability_id),
  UNIQUE KEY uq_edition_ability (edition_id, ability_id),
  UNIQUE KEY uq_edition_slug (edition_id, slug),
  KEY idx_edition_type (edition_id, type),
  KEY idx_edition_school (edition_id, school),
  CONSTRAINT fk_rop_ability_edition FOREIGN KEY (edition_id) REFERENCES ork_rop_edition (edition_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Pick 2 of these" and the optional 6th level Archetype.
CREATE TABLE IF NOT EXISTS ork_rop_class_choice (
  class_choice_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  rop_class_id           INT UNSIGNED NOT NULL,
  slug                   VARCHAR(80) NOT NULL,
  sort_order             SMALLINT UNSIGNED NOT NULL,
  level                  TINYINT UNSIGNED NOT NULL,
  choose_count           TINYINT UNSIGNED NOT NULL,       -- how many to take, no duplicates
  is_optional            TINYINT(1) NOT NULL,             -- 1 = the player may take none
  PRIMARY KEY (class_choice_id),
  UNIQUE KEY uq_class_slug (rop_class_id, slug),
  CONSTRAINT fk_rop_class_choice_class FOREIGN KEY (rop_class_id) REFERENCES ork_rop_class (rop_class_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per line of a class page. An ability listed at 2nd and 5th level has
-- two rows, and a 5th level player has both.
CREATE TABLE IF NOT EXISTS ork_rop_class_ability (
  class_ability_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  rop_class_id           INT UNSIGNED NOT NULL,
  rop_ability_id             INT UNSIGNED NOT NULL,
  class_choice_id        INT UNSIGNED NULL,               -- NULL = always gained; else only if picked
  slug                   VARCHAR(80) NOT NULL,            -- class/level/ability, or class/ltp/ability
  source                 ENUM('class','look_the_part','purchase') NOT NULL,
  sort_order             SMALLINT UNSIGNED NOT NULL,
  level                  TINYINT UNSIGNED NOT NULL,
  cost                   TINYINT UNSIGNED NULL,           -- purchase rows: magic points for one
  max_purchases          TINYINT UNSIGNED NULL,           -- purchase rows: NULL = no limit
  category               ENUM('trait','extraordinary','magical','archetype') NOT NULL,
  freq_text              VARCHAR(60) NULL,                -- as printed; every freq_ column NULL = always on
  freq_per               ENUM('life','refresh','unlimited') NULL,
  freq_uses              TINYINT UNSIGNED NULL,           -- NULL when unlimited
  freq_charge            TINYINT UNSIGNED NULL,           -- the N in Charge xN; NULL = cannot be Charged
  carry_count            TINYINT UNSIGNED NULL,           -- balls or arrows brought to the field, NOT a number of uses
  carry_unit             ENUM('ball','arrow') NULL,
  range_text             VARCHAR(20) NULL,                -- range for this class
  is_ambulant            TINYINT(1) NOT NULL DEFAULT 0,   -- Meta-Magic printed on the line
  is_swift               TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (class_ability_id),
  UNIQUE KEY uq_class_slug (rop_class_id, slug),
  KEY idx_class_level (rop_class_id, level, sort_order),
  KEY idx_ability (rop_ability_id),
  KEY idx_choice (class_choice_id),
  CONSTRAINT fk_rop_class_ability_class FOREIGN KEY (rop_class_id) REFERENCES ork_rop_class (rop_class_id) ON DELETE CASCADE,
  CONSTRAINT fk_rop_class_ability_ability FOREIGN KEY (rop_ability_id) REFERENCES ork_rop_ability (rop_ability_id) ON DELETE CASCADE,
  CONSTRAINT fk_rop_class_ability_choice FOREIGN KEY (class_choice_id) REFERENCES ork_rop_class_choice (class_choice_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An Archetype, or Experienced: an ability that changes the player's other
-- rows. The ork_rop_modifier tables are emptied and refilled on every load, so do not
-- store their ids elsewhere. Point at the rop_ability_id instead.
CREATE TABLE IF NOT EXISTS ork_rop_modifier (
  modifier_id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  rop_ability_id             INT UNSIGNED NOT NULL,
  apply_order            TINYINT UNSIGNED NOT NULL,       -- lowest first
  PRIMARY KEY (modifier_id),
  UNIQUE KEY uq_ability (rop_ability_id),
  CONSTRAINT fk_rop_modifier_ability FOREIGN KEY (rop_ability_id) REFERENCES ork_rop_ability (rop_ability_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_rop_modifier_class (
  modifier_id            INT UNSIGNED NOT NULL,
  rop_class_id           INT UNSIGNED NOT NULL,
  PRIMARY KEY (modifier_id, rop_class_id),
  KEY idx_class (rop_class_id),
  CONSTRAINT fk_rop_modifier_class_modifier FOREIGN KEY (modifier_id) REFERENCES ork_rop_modifier (modifier_id) ON DELETE CASCADE,
  CONSTRAINT fk_rop_modifier_class_class FOREIGN KEY (rop_class_id) REFERENCES ork_rop_class (rop_class_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_rop_modifier_effect (
  modifier_effect_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  modifier_id            INT UNSIGNED NOT NULL,
  sort_order             SMALLINT UNSIGNED NOT NULL,      -- apply in this order
  op                     ENUM('lose','gain','look_the_part','replace','set','multiply','forbid_purchase','equipment') NOT NULL,
  rule_text              TEXT NOT NULL,                   -- the rule sentence behind this effect
  rop_ability_id             INT UNSIGNED NULL,               -- the ability gained, for gain, look_the_part and replace
  option_group           VARCHAR(40) NULL,                -- effects sharing a group are alternatives
  pick_rows              TINYINT UNSIGNED NULL,           -- affects only this many of its rows, named by the player
  settings               TEXT NOT NULL,                   -- JSON object, keys per op; see the README
  PRIMARY KEY (modifier_effect_id),
  UNIQUE KEY uq_modifier_order (modifier_id, sort_order),
  KEY idx_ability (rop_ability_id),
  CONSTRAINT fk_rop_modifier_effect_modifier FOREIGN KEY (modifier_id) REFERENCES ork_rop_modifier (modifier_id) ON DELETE CASCADE,
  CONSTRAINT fk_rop_modifier_effect_ability FOREIGN KEY (rop_ability_id) REFERENCES ork_rop_ability (rop_ability_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The class rows an effect applies to.
CREATE TABLE IF NOT EXISTS ork_rop_modifier_effect_row (
  modifier_effect_id     INT UNSIGNED NOT NULL,
  class_ability_id       INT UNSIGNED NOT NULL,
  PRIMARY KEY (modifier_effect_id, class_ability_id),
  KEY idx_class_ability (class_ability_id),
  CONSTRAINT fk_rop_effect_row_effect FOREIGN KEY (modifier_effect_id) REFERENCES ork_rop_modifier_effect (modifier_effect_id) ON DELETE CASCADE,
  CONSTRAINT fk_rop_effect_row_class_ability FOREIGN KEY (class_ability_id) REFERENCES ork_rop_class_ability (class_ability_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_rop_modifier_note (
  modifier_note_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  modifier_id            INT UNSIGNED NOT NULL,
  sort_order             SMALLINT UNSIGNED NOT NULL,
  type                   ENUM('play_rule','unclear') NOT NULL,  -- play_rule: show to the player. unclear: wording with two readings
  body                   TEXT NOT NULL,
  PRIMARY KEY (modifier_note_id),
  UNIQUE KEY uq_modifier_order (modifier_id, type, sort_order),
  CONSTRAINT fk_rop_modifier_note_modifier FOREIGN KEY (modifier_id) REFERENCES ork_rop_modifier (modifier_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
