-- Issue 4: split the conflated 'Other' weapon style (displayed "Other / Open")
-- into two distinct buckets: 'Open Weapons' and a genuine 'Other'.
-- Append-only enum change (safe), then migrate the existing rows that were clearly open weapons.
--
-- RE-RUN SAFETY: the one-time 'Other' -> 'Open Weapons' relabel must ONLY run on the
-- first application. Capture whether the enum ALREADY carried 'Open Weapons' before this
-- migration's MODIFY: on a first apply it does not (so the relabel is the intended
-- migration); on a re-apply it does (so we skip and leave genuinely-new 'Other' brackets
-- untouched).
SET @had_open := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'ork_bracket'
    AND column_name = 'style'
    AND COLUMN_TYPE LIKE "%'Open Weapons'%"
);

ALTER TABLE ork_bracket
  MODIFY `style` enum(
    'Single Sword','Florentine','Sword and Shield','Great Weapon','Missile',
    'Other','Jugging','Battlegame','Quest','Open Weapons'
  ) NOT NULL;

-- WHICH ROWS: only 'Other' brackets whose note says they were open weapons.
-- The "Other / Open" label that made 'Other' mean open weapons only ever existed on this
-- branch. The legacy bracket form (production) offered a plain "Other" plus a free-text
-- style note, so a legacy 'Other' bracket can be anything (dagger, polearm, flag, ...).
-- Relabelling every 'Other' bracket would rewrite that history. So the relabel is limited
-- to 'Other' brackets whose style_note is exactly "open" / "open weapon(s)" (any case,
-- surrounding spaces ignored); every other 'Other' bracket stays 'Other', which the module
-- still offers. Cosmetic either way (style is a label; it drives no scoring).
-- Runs ONLY on first apply (see RE-RUN SAFETY above).
SET @sql := IF(@had_open = 0,
  'UPDATE ork_bracket SET `style` = ''Open Weapons''
     WHERE `style` = ''Other''
       AND LOWER(TRIM(style_note)) IN (''open'', ''opens'', ''open weapon'', ''open weapons'')',
  'SELECT ''Open Weapons enum already present; skipping one-time Other relabel'' AS note'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
