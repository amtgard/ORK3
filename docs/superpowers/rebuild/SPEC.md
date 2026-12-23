# Regalia rebuild: specification

2026-12-22. Branch `feature/regalia-preferences`, PR #621, targeting `release/3.5.9-hydra-ii`.

This is the authority. Where it differs from `01-catalog.md`, `02-experience.md` or `03-architecture.md`, this wins. Those files stay as background: 01 for sources and range data, 02 for the design reasoning, 03 for line-by-line notes on existing code. `PLAN.md` splits the work into tasks.

Words used throughout:

| Word | Meaning |
|---|---|
| Measurement | One of 22 numbered body lengths. Belongs to the player, never to a piece. |
| Piece | One of 33 kinds of regalia, such as a hood |
| Line | One `ork_court_award` row |
| Item | One piece of regalia on a line. A line has 0 to 12. |
| Job | One `ork_regalia_assignment` row. It puts the piece on a maker's work list and lets them see the sizes it needs. A self job (section 5.4) only does the first. |

## 1. Decisions

### 1.1 Contradictions settled

| Topic | The documents said | Decision |
|---|---|---|
| Starter set | 01: four measurements. 02: three. | **Three**: 1, 3, 11. They cover circlet, hood and sash. 10 (belt line) is the first thing offered afterwards. |
| Readiness states | Three different sets of names | `ready`, `missing`, `fits_anyone` |
| "Any" options | 01 listed "Any". 02 used "No preference". | No stored "any". Unset is shown as "No preference". |
| Colors and materials | 01: free text. 02: chips plus "Other" boxes. | Chips from fixed lists, plus one notes box. No "Other" boxes. |
| Piece notes | 02: player notes. 03: item notes. | The officer's note is on the item or the manual job. The player has one general notes box. |
| Apprentice | 01: belt. 03: nothing. | Belt, by following the award group alone. Owner to check (section 14). |
| Old development data | 03 converted it | Pre-release jobs and ticked pieces are deleted. They exist only in development databases. Released Court Planner data is converted. |
| Bulk sending | 02: a whole court. 03: never a whole court. | One item at a time. Each send is a look at one maker and one recipient. |
| Maker to officer messages | 02: three kinds. 03: none. | Two: "Ask the officer" and "I cannot make this" |
| Undo after a save | 02: yes | Cut. Editing or clearing does the same job. |
| "Changed" flag against "Still right?" | One date in the old table | Two dates: `updated_at` when the value changes, `checked_at` when the player confirms it |

### 1.2 Problems found in 03 and fixed here

- Its backfill ended every open job for the piece key `surcoat`, on every run. `surcoat` is also a key in the new catalog, and the backfill runs again after the code is live, so it would have cut off real makers. The new migration never looks at piece names.
- Reading "nobody chose anything" as unfinished work would label nearly every ladder award. A bulk "Mark the rest not needed" is added (section 7.4).

### 1.3 Decisions taken for the owner

1. Naming a maker is a credit and a plan. **Send to maker** is what gives access.
2. A pre-selected piece is a form default. It never creates an item by itself.
3. Knights and associate titles still suggest a belt. The owner named only the other three groups.
4. Old regalia becomes an unnamed item shown as "Regalia". Nothing is guessed.
5. Marking a job done finishes that one job, not every job for the same piece.
6. Regalia coordinators can see items on planned courts, for recipients they look after, on the Regalia Desk. They cannot open the planner today, so otherwise they could not do the job. Their own awards are left out silently.
7. The public court report names the piece beside its maker.
8. Player merge now moves a merged player's court records. That gap is on master too, so it gets its own commit.
9. An officer or coordinator can make a piece themselves. The job goes on their work list and gives no access of its own (section 5.4).
10. The standalone "Master" award suggests a hood, although the drop-downs file it under Noble Titles.

## 2. Catalog

`RegaliaCatalog` holds everything in code. Start from the reference code in `01-catalog.md` section 10 and make the changes in 2.4. The amended class and the length parser were run under PHP 8.5 with a throwaway script. The counts in 2.3 come from a second run, after the garb sets changed.

### 2.1 Measurements

Full how-to text, helper flags, warning ranges and drawings: `01-catalog.md` section 2, unchanged. The `Short` name is new. Use it wherever an officer or maker reads, since "Around your head" is written to the player.

| # | Key | Short | # | Key | Short |
|---|---|---|---|---|---|
| 1 | `head` | Head | 12 | `shoulder_waist` | Shoulder to waist |
| 2 | `head_over` | Ear to ear over the head | 13 | `shoulder_knee` | Shoulder to knee |
| 3 | `hood_drape` | Shoulder to shoulder over the head | 14 | `shoulder_floor` | Shoulder to floor |
| 4 | `neck` | Base of neck | 15 | `upper_arm` | Upper arm |
| 5 | `shoulder_width` | Shoulder width | 16 | `sleeve` | Sleeve |
| 6 | `shoulder_round` | Around shoulders and arms | 17 | `forearm` | Forearm |
| 7 | `chest` | Chest | 18 | `forearm_length` | Wrist to elbow |
| 8 | `waist` | Waist | 19 | `wrist` | Wrist |
| 9 | `hip` | Hips | 20 | `hand_round` | Knuckles |
| 10 | `belt_line` | Belt line | 21 | `hand_length` | Hand length |
| 11 | `sash_loop` | Sash loop | 22 | `below_knee` | Below the knee |

### 2.2 Pieces and what unlocks them

`*` marks a common piece. "or" separates alternative sufficient sets, best first. `Name` is the short form used on chips, cards and lists. The drop-down shows the longer label from 01.

| Name | Key | Unlocked by | Improves the fit | Choices |
|---|---|---|---|---|
| Headband | `headband` | 1 | | `head_sits` |
| Circlet * | `circlet` | 1 | | `head_sits`, `metal` |
| Coronet | `coronet` | 1 | | `head_sits`, `metal` |
| Crown | `crown` | 1 | | `head_sits`, `metal` |
| Hat | `hat` | 1 | 2 | |
| Coif | `coif` | 1+2 | | |
| Hood * | `hood` | 1+3 | 4, 6 | `hood_front`, `hood_mantle` |
| Mantle | `mantle` | 4+6 | | `cloak_fasten` |
| Sash * | `sash` | 11 | | `sash_side`, `sash_width` |
| Waist sash | `waist_sash` | 10 or 8 | | |
| Belt * | `belt` | 10 or 8 | | `belt_sits`, `belt_width`, `belt_closure` |
| Baldric | `baldric` | 11 | | `sash_side` |
| Garter | `garter` | 22 | | |
| Favor * | `favor` | nothing needed | | |
| Medallion * | `medallion` | nothing needed | | `metal`, `chain_hangs` |
| Chain | `chain` | nothing needed | 4, 6 | `metal`, `chain_hangs` |
| Pin | `brooch` | nothing needed | | `metal` |
| Torc | `torc` | 4 | | `metal` |
| Arm ring | `arm_ring` | 15 | | `metal` |
| Bracelet | `bracelet` | 19 | | `metal` |
| Spurs | `spurs` | nothing needed | | `metal` |
| Pouch | `pouch` | nothing needed | | |
| Tabard | `tabard` | 7+13+1 or 5+13+1 | | `garb_hem` |
| Surcoat | `surcoat` | 7+9+13+1 | 5 | `garb_hem` |
| Tunic | `tunic` | 7+9+13+1+16+15 | 5, 8, 12, 20 | `garb_hem`, `sleeve_style` |
| Robe | `robe` | 7+9+14+1+16+15 | 5, 8, 12, 20 | `sleeve_style` |
| Stole | `stole` | 13 or 14 | 4 | |
| Cloak * | `cloak` | 4+14 | 6, 3 | `cloak_fasten`, `cloak_hood` |
| Cape | `cape` | 4+13 | 6 | `cloak_fasten` |
| Gloves | `gloves` | 20+21 | 19 | |
| Bracers | `bracers` | 19+17+18 | | |
| Banner | `banner` | nothing needed | | |
| Something else | `other` | nothing needed | | |

Surcoat, tunic and robe are closed at the sides, so they need the hips (9) as well as the chest. Without it, a garment called ready might not go on. Knuckles (20) only help with the cuff opening. They cannot stand in for the upper arm. This differs from 01.

### 2.3 Readiness

`readiness(piece, keys on file)` is the only place sufficiency is decided. The player page, planner, desk and maker's sheet all use it.

1. For each sufficient set, list what is not on file.
2. Take the set with the fewest missing. A tie goes to the earlier set.
3. Nothing missing is `ready`. An empty set is `fits_anyone`. Otherwise `missing`, with that list.
4. If a later set made it ready, the first set's gaps join the nice-to-have list.

Following `nextMeasure()` from an empty profile makes this many pieces ready (the 8 that need nothing are extra):

| After | 1 | 3 | 11 | 10 | 4 | 14 | 13 | 7 | 9 | 15 | 16 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| Ready | 5 | 6 | 8 | 10 | 11 | 13 | 14 | 15 | 16 | 17 | 19 |

### 2.4 Changes to the reference code

1. `STARTER = ['head', 'hood_drape', 'sash_loop']`. Add `ASK_FIRST = ['head', 'hood_drape', 'sash_loop', 'belt_line']`, which `nextMeasure()` loops over in place of `STARTER`. Without `belt_line` there, it would ask for the waist first.
2. State `no_measurements` becomes `fits_anyone`.
3. Remove every `'any' => ...` option from `CHOICES`.
4. Remove `SMALLER_THAN`.
5. Add `short` to each measurement and `name` to each piece where it differs from the label.
6. Add `'caution' => ['waist' => 'Measured without garb. Allow extra.']` to `belt` and `waist_sash`. The maker's sheet prints it when that measurement is the one that made the piece ready.
7. Replace `STYLE` with the four fields in 2.5.
8. Keep `SILHOUETTES` from the current class.
9. Replace the sets of `surcoat`, `tunic` and `robe`, and their nice-to-have lists, with those in 2.2. Add `'tip' => 'Closed sides. Cut the body to the larger of chest and hips.'` to all three. The maker's sheet prints it with the piece.
10. `defaultsFor(string $awardGroup, int $catalogAwardId = 0)` looks first in `AWARD_EXCEPTIONS = [226 => 'Masterhoods']`, which gives the group to use instead (section 2.6).
11. Add these methods:

```php
RegaliaCatalog::fields(): array                    // every storable key => ['kind' => 'length'|'choice'|'multi'|'text', 'label' => ..., 'options' => ..., 'max' => ...]
RegaliaCatalog::fieldsFor(array $pieces): array    // measuresFor() + those pieces' choices + every style field; unknown pieces add nothing
RegaliaCatalog::pieceName(string $piece, string $label = ''): string
    // 'Hood'. For 'other': $label, or 'Regalia' when it is empty. An unknown key returns the key.
RegaliaCatalog::pieceOptions(): array              // [group label => [key => label]], for drop-downs
```

`readiness()` throws on an unknown key. Callers that may hold one (a retired piece) check `isset(PIECES[$piece])` first and leave readiness out.

Piece and measurement keys are permanent once released. Add new measurements at the end, so printed numbers keep their meaning.

### 2.5 Style

Saved as chosen, optional, and never part of readiness.

| Key | Kind | Options |
|---|---|---|
| `fav_colors`, `avoid_colors` | multi, up to 5 each | Black, Grey, White, Brown, Red, Orange, Yellow or gold, Green, Teal, Blue, Purple, Pink |
| `avoid_materials` | multi | Wool, Leather, Fur, Silk, Synthetics, Bare metal on skin |
| `general_notes` | text, 500 characters | Label: "Notes for makers" |
| 14 piece choices | choice | `01-catalog.md` section 4, without the "Any" entries |

- A multi is stored in `text_value` as its keys in catalog order, joined by commas.
- A color cannot be both liked and avoided. The list being saved wins, and the server removes the color from the other.
- `load()` ignores a stored key that is not in the catalog, and a stored option that is not in its list. Old development values therefore disappear without a migration.

### 2.6 What an award pre-selects

`defaultsFor()` takes the planner's `AwardGroup`, which comes from `Award::OptionGroupLabelFor()`, and the catalog award id (`ork_kingdomaward.award_id`). It never reads the award's name.

| Award group | Pre-selected | Also offered first | Basis |
|---|---|---|---|
| Paragons | Sash | Favor | Owner |
| Masterhoods | Hood | Favor | Owner |
| Noble Titles | Circlet | Coronet, medallion | Owner |
| Knighthoods | Belt | Chain, spurs | Kept |
| Associate Titles | Belt | Favor | Kept, and now includes Apprentice |
| Anything else | None | None | |

Awards the grouping treats in a surprising way:

| Award | Its group | Pre-selected |
|---|---|---|
| Defender, catalog Esquire | Noble Titles | Circlet |
| Master (award 226, including kingdom names for it) | Noble Titles | Hood, by the one exception |
| Weaponmaster (36), Dragonmaster (207) | Other | None |

Do not change `OptionGroupLabelFor()` itself. Every award drop-down uses it.

## 3. Lengths

New static class `RegaliaLength`, from `01-catalog.md` section 10, with whole-number maths in units of 0.00001 cm. Replaces `RegaliaCatalog::toCm()` and `fromCm()`.

- `parse(string $raw, string $unit): ?int`
- `format(int $units, string $unit): string`
- `toCm(int $units): string` and `fromCm(string $cm): int`, for the `DECIMAL(10,5)` column

Accepted, in halves to sixteenths: `22`, `22.5`, `22,5`, `22 1/2`, `22-1/2`, `22½`, `1/2`. A trailing `"`, `in` or `cm` overrides the page's unit. Feet are new: `5' 4"`, `5'4`, `5 ft 4 1/2`, `5'`. Insert before the unit check, and also map `’` and `′` to `'`:

```php
if (preg_match("/^(\d)\s*(?:'|ft\.?|feet|foot)\s*(.*)\z/s", $s, $f)) {
    $rest = trim($f[2]) === '' ? 0 : self::parse($f[2], 'in');
    if ($rest === null || $rest >= 12 * self::PER['in']) {
        return null;
    }
    $units = (int) $f[1] * 12 * self::PER['in'] + $rest;

    return $units > 0 ? $units : null;
}
```

Refused: `221/2`, `21/2`, `5' 13`, `0`, `0'`, `-3`, `abc`, `1000`.

Display: inches as a tape fraction when exact to 1/16, else up to three decimals. Centimetres to two decimals. The other unit always sits beside it.

**Second look.** `secondLook()` returns `unit` (ordinary in the other unit), `range` (outside the usual range) or null. It never refuses a value.

## 4. Schema

Two new files. Leave `2026-12-02-regalia-preferences.sql` as it is, because development databases have run it. It must still run first everywhere: it creates the tables that 4.1 alters. I checked `upstream/master`: it has `regalia_maker_id` and `regalia_status` on `ork_court_award`, and none of the `ork_regalia_*` tables.

### 4.1 `db-migrations/2026-12-22-court-regalia-items.sql` (structure)

```sql
CREATE TABLE IF NOT EXISTS ork_court_regalia_item (
  item_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  court_award_id INT UNSIGNED NOT NULL,
  piece          VARCHAR(32) NOT NULL,
  label          VARCHAR(60) NOT NULL DEFAULT '',
  maker_id       INT UNSIGNED NOT NULL DEFAULT 0,
  status         TINYINT NOT NULL DEFAULT 0,
  notes          VARCHAR(500) NOT NULL DEFAULT '',
  sort_order     INT NOT NULL DEFAULT 0,
  created_by     INT UNSIGNED NOT NULL DEFAULT 0,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (item_id),
  KEY idx_court_regalia_item_line (court_award_id, sort_order),
  KEY idx_court_regalia_item_maker (maker_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE ork_regalia_assignment
  DROP COLUMN IF EXISTS garment,
  ADD COLUMN IF NOT EXISTS piece    VARCHAR(32) NOT NULL DEFAULT '' AFTER maker_id,
  ADD COLUMN IF NOT EXISTS item_id  INT UNSIGNED NOT NULL DEFAULT 0 AFTER court_award_id,
  ADD COLUMN IF NOT EXISTS label    VARCHAR(60) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS note     VARCHAR(500) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS seen_at  DATETIME NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS asked_at DATETIME NULL DEFAULT NULL,
  ADD INDEX IF NOT EXISTS idx_regalia_assignment_item (item_id);
-- Only pre-release rows have no piece. New code never writes ''.
DELETE FROM ork_regalia_assignment WHERE piece = '';

ALTER TABLE ork_regalia_value
  ADD COLUMN IF NOT EXISTS confirmed  TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS checked_at DATETIME NULL DEFAULT NULL;

ALTER TABLE ork_regalia_profile
  ADD COLUMN IF NOT EXISTS no_reminders      TINYINT NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS card_hidden_until DATE NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS ork_regalia_reminder (
  reminder_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kingdom_id  INT UNSIGNED NOT NULL DEFAULT 0,
  park_id     INT UNSIGNED NOT NULL DEFAULT 0,
  sent_by     INT UNSIGNED NOT NULL,
  sent_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  recipients  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (reminder_id),
  KEY idx_regalia_reminder_org (kingdom_id, park_id, sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS ork_regalia_court_piece;
```

Column notes:

- `item.piece = 'other'` uses `label` as its name. With no label it reads "Regalia".
- `item.status` uses the released values: 0 Pending, 1 Assigned, 4 In Progress, 2 Complete, 5 Not Needed.
- `assignment.item_id = 0` means a manual job, given from the player's sheet. `label` and `note` are used only then. A court job reads both live from its item.
- `reminder.park_id = 0` means a kingdom reminder.
- No unique key on (line, piece). Two medallions from two makers is a real case.

### 4.2 `db-migrations/2026-12-22b-court-regalia-items-backfill.sql` (data)

```sql
-- 1. A line that old code edited after an earlier run. With exactly one item,
--    new code keeps item and columns equal, so a difference is old code's edit.
UPDATE ork_court_regalia_item i
JOIN ork_court_award ca ON ca.court_award_id = i.court_award_id
JOIN (SELECT court_award_id FROM ork_court_regalia_item
      GROUP BY court_award_id HAVING COUNT(*) = 1) one ON one.court_award_id = i.court_award_id
SET i.maker_id = IFNULL(ca.regalia_maker_id, 0), i.status = ca.regalia_status
WHERE i.maker_id <> IFNULL(ca.regalia_maker_id, 0) OR i.status <> ca.regalia_status;

-- 2. Released lines that say anything about regalia become one unnamed item.
INSERT INTO ork_court_regalia_item (court_award_id, piece, maker_id, status, sort_order)
SELECT ca.court_award_id, 'other', IFNULL(ca.regalia_maker_id, 0), ca.regalia_status, 1
FROM ork_court_award ca
LEFT JOIN ork_court_regalia_item i ON i.court_award_id = ca.court_award_id
WHERE i.item_id IS NULL
  AND (IFNULL(ca.regalia_maker_id, 0) > 0 OR ca.regalia_status IN (1, 2, 4));
```

I ran the column changes, the delete and both backfill statements twice each on temporary tables in the sandbox MariaDB 12.2. A released line with a maker or a working status got one item. A Pending or Not Needed line with no maker got none. An old-code edit was picked up on the second run, a line emptied by new code stayed empty, and a new `surcoat` job survived.

| Before | After |
|---|---|
| Pending, no maker | No items, "Not chosen", suggestion offered |
| Not Needed, no maker | No items, "Not Needed" |
| Any status with a maker | One "Regalia" item, same maker and status |
| Assigned, In Progress or Complete, no maker | One "Regalia" item, same status |

**Deploy order.** Put this in both file headers:

1. `2026-12-02-regalia-preferences.sql`
2. `2026-12-22-court-regalia-items.sql`
3. `2026-12-22b-court-regalia-items-backfill.sql`
4. The code
5. `2026-12-22b-court-regalia-items-backfill.sql` again

**Manifest** (`tools/ork-db/manifests/migration-classification.json5`): structure `S` / `full`, backfill `PB` / `skip`.

### 4.3 The mirror on `court_award`

`regalia_status` and `regalia_maker_id` stay. `RegaliaCourt::syncLine()` is the only code that writes them, inside each transaction that writes an item.

| Items on the line | `regalia_status` | `regalia_maker_id` |
|---|---|---|
| None | 0 "Not chosen", or 5 when an officer said Not Needed | NULL |
| All Not Needed | 5 | First named maker, or NULL |
| Otherwise | First present of 0, 1, 4, 2, ignoring Not Needed items | First named maker, or NULL |

Removing the last item sets 0. The Recs Manager, the utilization report and a rolled-back release can all keep reading these columns.

## 5. Domain layer

All SQL stays in `system/lib/ork3/`. Every class here is static with no constructor, and none may be added to `orkservice/Json/index.php`. Controllers reach them only through `Model_Regalia` and `Model_Court`.

| Class | Owns |
|---|---|
| `RegaliaCatalog` | Section 2. No database. |
| `RegaliaLength` | Section 3. No database. |
| `Regalia` | Profile, access, makers, coordinators, manual jobs, work list, merge and Legend hooks |
| `RegaliaCourt extends Regalia` (new) | Items, mirror, suggestions, sending, court credits |
| `RegaliaDesk extends Regalia` (new) | Desk list and group reminder |

Helpers the subclasses need in `Regalia` become `protected`. File names sort so that `class.Regalia.php` loads first.

### 5.1 `Regalia`: profile

```php
save(int $uid, int $playerId, array $input): array
  // input: Silhouette?, Unit?, NoReminders?, Fields?[key => string], Confirm?[list of keys]
  // 0: {Status, Values, Readiness, Next, Unlocked: [pieces], Lost: [pieces]}
  // 1: {Status, Error, Field?}     3: refused
  // 2: {Status, Field, Question: 'unit'|'range', Typed: '230 in', Suggest?: '57 cm'}; nothing written
recheck(int $uid): array      // sets checked_at on the caller's measurements not checked for 12 months
clearAll(int $uid): array     // deletes every ork_regalia_value row; picked makers and unit stay
view(int $viewer, int $playerId): array   // the only read path
starterCard(int $uid): ?array // {State: 'none'|'started'|'old', Done: 0..3, Last?: date}; null = no card
hideCard(int $uid): array     // 90 days
```

- One bad value in a save and nothing is written, as now.
- Saving the same length again renews `checked_at` and leaves `updated_at`. A changed length sets both and clears `confirmed`.
- A value outside the usual range needs its key in `Confirm`. It is then stored with `confirmed = 1` and not asked about again until it changes.
- `view()` returns `Access` (`Level`, `Via`, `Pieces`, `CanEdit`, `CanAssign`), `Player`, `Silhouette`, `Unit`, `Values`, and `Readiness` for the visible pieces. The owner also gets `Next`, `NoReminders` and `Stale` (keys not checked for 12 months).
- Each length in `Values` has `Value`, `Other`, `Cm`, `UpdatedAt`, `CheckedAt` and `Confirmed`.

### 5.2 Who sees what

| Viewer | Sees |
|---|---|
| The player | Everything of their own. Never a job, an item or a hint of one. |
| Officer over the player, or coordinator of their kingdom or its parent | Everything, read only. May give and stop jobs. |
| A maker the player picked | Everything, read only |
| A maker with an open job someone else gave them | `fieldsFor()` that job's pieces, and nothing else |
| A court editor without authority over the recipient | Items, makers and statuses. No sent state and no readiness. |
| Anyone else, and everyone for a Legend | Nothing |

The current rules for standing, moved coordinators and failed reads stay exactly as they are.

**What a viewer may read and what they are making are separate questions.** `access()` still stops at the first rule that matches, so it says nothing about jobs held by an officer, a coordinator or a picked maker. `jobsFor()` (section 5.5) answers that for any viewer, and the sheet asks both.

### 5.3 `RegaliaCourt`: items

```php
itemsFor(int $viewer, array $courtAwardIds): array        // caid => list of items, one query set for a whole court
addItem(int $uid, int $caid, array $item, int $rowVersion): array      // Piece, Label?, MakerId?, Notes?
updateItem(int $uid, int $itemId, array $changes, int $rowVersion): array
removeItem(int $uid, int $itemId, int $rowVersion): array
setLineStatus(int $uid, int $caid, int $status, int $rowVersion): array
bulk(int $uid, int $courtId, string $action): array       // 'add_suggested' | 'rest_not_needed'; {Status, Changed}
send(int $uid, int $itemId, int $makerId, string $piece): array
stopSharing(int $uid, int $itemId): array
pieceOptions(int $viewer, int $caid): array
syncLines(array $courtAwardIds): void      // the court hook: ends stale jobs, deletes items of missing lines, renews the mirror
forgetItems(int $caid): void               // a skipped line revived as new
copyItems(int $fromCaid, int $toCaid): void
credits(array $courtAwardIds): array       // caid => [{Name, MakerId, Maker}], items with a maker
courtStamp(int $courtId): string           // for the heartbeat
courtIdOfItem(int $itemId): int
```

Every item write, in one transaction:

1. Lock the recipient's row, then the line's row, in the order `lockCourtLine()` uses today.
2. Compare `row_version`. A mismatch is status 9 and writes nothing.
3. If the line has no items but its columns hold old data, insert the "Regalia" item first. Otherwise the sync in step 5 would erase a maker that old code wrote during the deploy.
4. Write the change, and end any job it no longer justifies.
5. `syncLine()`, and add 1 to `row_version`.
6. Commit, then notify.

Rules:

- **Maker and status.** Naming a maker on a Pending item makes it Assigned. Clearing the maker from an Assigned item makes it Pending. Other statuses do not move.
- **Who can be named.** An existing player. A Legend only on a court dated before today.
- **Line status.** With no items, only 0 and 5 are allowed; 1, 2 and 4 answer "Choose which piece first." With items, the status is set on each one.
- **`add_suggested`** acts on lines with no items, status 0, not skipped or given, whose award has a suggestion. **`rest_not_needed`** acts on the same lines whose award has none.
- **`copyItems`** copies piece, label, maker, note and status. It never copies a job. Under the line lock, it does nothing unless the target has no items, no regalia maker and status 0. A maker who is now a Legend is left off, and Assigned becomes Pending.

### 5.4 Sending a job

`send()` needs authority over the recipient (`canAssign`), not over the court, so a coordinator can use it from the desk.

Refused, with the reason, when: the maker or piece sent does not match what is stored; the maker is the recipient, a Legend, suspended or in the penalty box; the recipient is a Legend; the item is Complete or Not Needed; the line is cancelled; or the item is an unnamed "Regalia". Missing sizes never block it.

It creates a job for six months and notifies the maker. If that item already has an open or expired job for the same maker and piece, it is extended and no notice is sent. It does not change `row_version`, so it cannot make someone's unsaved notes stale. The heartbeat sees it through `courtStamp()`.

**Making it yourself.** In a small park the officer is often the maker. `send()` to yourself makes a *self job*: a row whose `created_by` equals its `maker_id`. It puts the piece on your work list, with Started and Done.

- A self job never grants access. The assignment queries in `access()` add `created_by <> maker_id`. You see the sizes through your office alone, so leaving office ends your access as it does today.
- It sends no notice, and it is listed only while you still have authority over the recipient.
- If another officer later sends you the same item, that row's `created_by` becomes theirs. It then grants access like any other job, and you are notified.
- Sending to yourself never changes a job that someone else gave you.
- Manual jobs (`assign()`) still refuse yourself.

What ends a job:

| Event | `end_reason` |
|---|---|
| Item's maker changed or cleared | `maker_changed` |
| Item's piece changed | `piece_changed` |
| Item removed | `item_removed` |
| Item Complete, or the maker marks it done | `done` |
| Item Not Needed | `not_needed` |
| Officer presses Stop sharing | `removed` |
| Maker says they cannot make it | `declined` |
| Line skipped | `court_cancelled` |
| Line removed or passed to local | `court_removed` |
| Either person becomes a Legend | `legend` |
| Merge leaves a duplicate, or a player as their own maker | `merged` |

Moving a line to another court, granting it, finalizing the court, and editing a note or label change nothing. Reversing an event never restores access; the item shows "Send again".

`endStaleCourtAssignments()` stays as the safety net on every access check. For `item_id > 0` a job is stale when its line is missing or cancelled, or its item is missing, finished, or names another maker or piece. A row with `court_award_id > 0` and `item_id = 0` is stale.

### 5.5 `Regalia`: jobs

```php
assign(int $uid, int $playerId, int $makerId, string $piece, string $label = '', string $note = ''): array   // manual job
renew / remove                    // as now; remove on a court job is the same as Stop sharing
started(int $uid, int $jobId)     // maker only; item becomes In Progress
markDone(int $uid, int $jobId)    // maker only; ends this job and completes its one item
decline(int $uid, int $jobId)     // maker only; ends the job, clears the item's maker, item becomes Pending, tells the sender
askOfficer(int $uid, int $jobId)  // maker only; needs missing sizes; once per job; tells the sender
workFor(int $uid): array          // {Jobs, PickedBy}
jobsFor(int $viewer, int $playerId): array   // the viewer's own open jobs for this player, whatever their access level
markSeen(int $uid, int $playerId) // sets seen_at when the maker opens the sheet
```

- A job in `workFor()` and `jobsFor()` is `{AssignmentId, MundaneId, Persona, Piece, Name, Note, AwardName, CourtName, CourtDate, Status, Readiness, SizesChanged, ExpiresAt, AskedAt, IsSelf}`. The court fields are empty for a manual job.
- `jobsFor()` ends stale jobs first, like `access()`. It returns nothing when the viewer is the player, and the controller never calls it for them.
- "Already assigned" is matched on player, maker, piece and `item_id`.
- `askOfficer` and `decline` are refused on a self job.
- `askOfficer` and `decline` write to the person who sent the job, if they still have authority over the player. If not, `askOfficer` answers "The officer who sent this no longer looks after this player. Ask your kingdom's officers." and `decline` goes ahead without a notice.
- `started`, `markDone` and `decline` on a court job add 1 to the line's `row_version`, so a planner showing the old status cannot save over it.
- After a player's save commits, each open job whose piece went from `missing` to `ready` sends its maker one notice. The player's response shows no sign of it, and a failed notice is only logged.

### 5.6 Merge and Legends

**Merge** (`Regalia::moveRows`): move item `maker_id` and `created_by`. Where the survivor becomes both recipient and maker, clear the maker on unfinished lines only and turn Assigned into Pending. Given lines keep the credit. Then sync each affected line and bump its `row_version`. Match duplicate jobs on `item_id`.

**Merge, court records.** `Player::MergePlayer` moves no court data today, so all of these are left pointing at a deleted player. Add the writes to its `$_rehome` list, which runs inside the merge transaction and before `Regalia::mergePlayers()`. Separate `Bugfix:` commit.

| Table | Columns |
|---|---|
| `court_award` | `mundane_id`, `given_by_mundane_id`, `grantor_mundane_id`, `scroll_maker_id` |
| `court` | `grantor_mundane_id`, `recorder_mundane_id`, `created_by`, `finalized_by` |
| `court_award_artisan` | `mundane_id` |
| `court_note_person` | `mundane_id`. Its key is (note, player), so use `UPDATE IGNORE`, then delete what is left. |
| `court_note` | `created_by` |

Add 1 to `row_version` on every award line and note that changes, including those reached through an artisan or a note person. If both players had the same award on one court, both lines stay for an officer to sort out. `court.giver_snapshot` is a record of the day and is left alone. The stop message becomes "memories and court records could not be moved."

**Legend:** `endAllForLegend()` stays. Add a `court_regalia_item` entry to `Legend::clearable()`, "Making regalia for Spring Crown Court (March 14, 2027)", for unfinished items on courts still to come (the existing `$toCome` test). `clearCourtRoles()` clears the maker, returns Assigned to Pending and syncs the line. Finished items and past courts keep the credit.

**The label never names the recipient or the piece, for any viewer.** The officer marking the Legend may be the recipient. The label is also stored in the log and shown again later by `cleared()` and `undo()`, perhaps to someone else. The planner still shows which item lost its maker.

The existing `court_given_by` and `court_line_grantor` labels name the recipient, which gives an award away in the same way. Change them to "Giving an award at ..." and "Grantor of an award at ...", in their own `Bugfix:` commit. Labels already in the log stay as they are.

## 6. Endpoints

All are POST, signed in and same-site. Add `protected function isSameOrigin(): bool` to the base `Controller`. The name must differ from the private `sameOrigin()` methods that `LegendAjax` and `RegaliaAjax` declare, or PHP fails to load them. `RegaliaAjax` then uses the shared one.

Status: 0 ok, 1 bad request, 2 needs a second look, 3 not allowed, 5 signed out, 9 changed by someone else.

### 6.1 `RegaliaAjax`

| Route | Input | Reply beyond `status` |
|---|---|---|
| `save/{me}` | `Fields[key]`, `Confirm[]`, `Unit`, `Silhouette`, `NoReminders`, each optional | `values`, `readiness`, `next`, `unlocked`, `lost`; or status 2 with `field`, `question`, `typed`, `suggest` |
| `recheck` | | `values` |
| `clearall` | | `values`, `readiness`, `next` |
| `hidecard` | | |
| `addmaker`, `removemaker` | `MakerId` | As now |
| `assign/{playerId}` | `MakerId`, `Piece`, `Label?`, `Note?` | `assignmentId` |
| `renew`, `remove`, `done`, `started`, `decline`, `ask` `/{jobId}` | | |
| `send/{itemId}` | `MakerId`, `Piece` | `message`, `Regalia` |
| `stopsharing/{itemId}` | | `Regalia` |
| `remind/{kingdom or park}/{id}` | `Preview` 0 or 1 | `recipients`, `message` |
| `addcoordinator`, `removecoordinator` `/{kingdomId}` | `MundaneId` | As now |

### 6.2 `CourtAjax`

These also need court authority through `requireCourtAuth()` for the item's own court.

| Route | Input |
|---|---|
| `regalia_item_add` | `CourtAwardId`, `Piece`, `Label?`, `MakerId?`, `Notes?`, `RowVersion` |
| `regalia_item_update` | `ItemId`, `RowVersion`, and any of `Piece`, `Label`, `MakerId`, `Status`, `Notes` |
| `regalia_item_remove` | `ItemId`, `RowVersion` |
| `regalia_bulk` | `CourtId`, `Action`. Reply: `Changed` |
| `regalia_piece_options` | `CourtAwardId`. Each piece with `Label`, `Group`, `Suggested` and, with authority over the recipient, `Readiness` |
| `set_award_tracking_status`, `Type=regalia` | As today. Calls `setLineStatus()` once the new planner screens are in (PLAN Task 4). Its reply also carries `Regalia`. |

Every item write answers with the line's whole regalia state:

```json
{ "status": 0, "RowVersion": 14, "message": "",
  "Regalia": { "Status": 1, "Items": [ {
      "ItemId": 31, "Piece": "hood", "Label": "", "Name": "Hood",
      "MakerId": 812, "MakerPersona": "Rowan", "Status": 1, "Notes": "red silk",
      "Sent": "open", "SentUntil": "2027-06-22", "Mine": false,
      "WillSee": ["Head", "Shoulder to shoulder over the head", "Base of neck", "Around shoulders and arms"],
      "Readiness": { "State": "missing", "Missing": ["Shoulder to shoulder over the head"] }
  } ] } }
```

- `Sent` is `none`, `open`, `expired`, `ended` or `self`. `self` is an open self job.
- `Mine` is true when the viewer may send for this recipient and is the item's maker.
- `Sent`, `SentUntil`, `Mine`, `WillSee` and `Readiness` are left out unless the viewer may send for that recipient. They are always left out of the recipient's own line.
- `WillSee` is `measuresFor([piece])`: every measurement the job opens, required or nice to have, on file or not. Names only, never values.

### 6.3 `update_award`

- Regalia leaves the row autosave. Delete `updateAwardWithRegalia()`, `saveCourtLine()`, `applyCourtSave()`, `courtState()` and `forgetCourtPieces()`. The save uses `updateAwardWithMakerRule()`, for scrolls only.
- A tab left open through the deploy still sends `RegaliaMakerId`. If it equals the mirror, ignore it. If it differs, save nothing and answer status 1: "This page is out of date. Reload it to change regalia." Status 9 would make the old page retry for ever.

## 7. Court Planner

### 7.1 The regalia list on a line

It replaces the Regalia Maker field in the expanded row, at full width under Scroll Maker. JavaScript draws it from the model. PHP prints an empty container, so there are no twin renderers to keep in step.

No items yet:

```
REGALIA            Not chosen
[+ Hood]   [Choose a piece v]   [Not needed]
```

With items:

```
REGALIA            2 pieces · Assigned
+------------------------------------------------------------------+
| [Hood v]      Maker [Rowan        x]   [Assigned v]     [Remove]  |
| Missing 1: shoulder to shoulder over the head                    |
| Note for the maker [red silk, gold phoenix                    ]  |
| [Send to Rowan]                                                  |
+------------------------------------------------------------------+
| [Circlet v]   Maker [Search by persona  ]  [Pending v]  [Remove]  |
| Sizes ready                                                      |
+------------------------------------------------------------------+
[+ Add regalia]
```

- The drop-down has a "Suggested" group first (pre-selected, then also offered), then common pieces, then the catalog groups. "+ Add regalia" opens it with the suggestion chosen, unless the line already has that piece.
- "Something else" shows a name box. It is required before sending.
- An unnamed old item shows "What is it?" beside the drop-down. On a finished court it reads "Regalia".
- Items save when changed, through `cpLineWrites[caid]`. `cpSaveAward` must join the same queue. A note saves when left.
- Changing the maker or piece of a sent item shows: "Rowan can no longer see these sizes. Send it to Kess when ready."
- Items that cannot be read show "Regalia could not be loaded just now." and no controls. Everything else still saves.
- Removing an item, or a line that has items with a maker or progress, asks in place and says what will be lost.

### 7.2 Send to maker

Pressing the button opens this in the item:

```
Rowan will see: head, shoulder to shoulder over the head, base of neck,
around shoulders and arms, colors, materials and notes, plus the award,
court date and your note.
Missing: shoulder to shoulder over the head. Rowan can still start.
Access lasts 6 months. The recipient is not told.
[Send job and share sizes]   [Cancel]
```

- A piece that fits anyone: "No sizes needed. Rowan will see colors, materials and notes." and [Send job].
- Afterwards: "Sent. Rowan can see these sizes until Jun 22, 2027. [Stop sharing]". Expired or ended: [Send again].
- When you are the maker: "You are making this. You can already see these sizes. [Add to my work list]". Afterwards: "On your work list. [Take it off]", which is `stopsharing`. There is no send panel.
- When the maker added it to their own list, other officers read "On Rowan's own work list" and can still press [Send to Rowan].
- An editor who cannot send reads: "An officer or regalia coordinator over this player can send this to the maker."

### 7.3 Chips and counts

- **Line chip:** "Not chosen", "Not Needed", "Hood · Assigned", or "2 pieces · Assigned". "Not chosen" gets a quiet new group, `undecided`.
- **Chip menu:** one item sets that item's status. No items offers the suggestion, "Choose a piece" and "Not needed". Several items opens the row at the list.
- **Status bar:** counts items, then "12 not chosen". It reads the model, not the chips.
- **Finished line:** its scroll is finished and its mirror status is 2 or 5.
- **Heartbeat:** replaces a line's `Regalia` and redraws it, except an item being edited.

### 7.4 Resource Planning

- A line shows its scroll once, then one sub-row per item: piece, status chip, maker, sizes, sent state. A "Not chosen" line shows the same three choices as 7.1.
- The regalia bar counts items. Its tooltip reads "Rowan · Hood · Kess" (recipient, piece, maker).
- "Needs an artisan" matches a line when its scroll or any item needs one. A `regalia:N` filter matches any item at N.
- A new filter, **Regalia not chosen**, has two buttons beside it: **Add suggested pieces** and **Mark the rest not needed**. Each says how many lines it will change and asks once in place.
- State keys for regalia are `item:<ItemId>`. Scrolls keep `scroll:<caid>`.
- On a phone, the scroll block is followed by one block per item.

### 7.5 Printed sheets

| Sheet | Shows |
|---|---|
| Order of Court | "Rowan (hood), Kess (circlet)". An unnamed item prints "(regalia)", as now. |
| Court cards | One Regalia row: "Hood by Rowan; circlet by Kess". One maker for several: "Hood and circlet by Rowan". Not Needed items are skipped. |
| Prep sheet | One row per item under its maker, with the piece and the officer's note. At the end, "Regalia not chosen yet" lists recipient and award. |
| Court Record | No regalia, as now |

No printed court sheet shows sizes, readiness or sent state.

### 7.6 Carrying work forward

"Prepopulate from last court" calls `copyItems()` for each line it creates, so a finished sash is not lost when the award slips to the next court. `add_award` can also hand back a line that was already there: skip the copy, and do not count it as added, when `AlreadyOnCourt` is true. The empty-target rule in 5.3 covers the rest, such as two presses at once. Jobs are not copied; the item says "Send again" if it had one.

## 8. The player's page

Route `Regalia/profile/{id}`. The owner gets the page below. Everyone else allowed in gets the sheet (section 9.2) at the same address, so existing links keep working.

Title "My Regalia Sizes". Layout, behavior and accessibility follow `02-experience.md` sections 4 to 7, with these rules and changes.

### 8.1 First visit

**Owner change, 2026-12-22.** The introduction is a modal, not an inline panel. It opens when the owner of the page has no measurements saved, and again on later visits until one is saved. It explains what the tool is and what it asks for, then shows this notice, word for word:

> By entering measurements into this tool, you grant officers in your park and kingdom permission to see this information. If your measurements are needed for creation of any regalia, you also grant those officers permission to share this information with relevant crafters.

Modal content, in order: title "My Regalia Sizes"; "Record your sizes once, and whoever makes your regalia can get the fit right. You will need a soft tape measure, or string and a ruler."; "Three sizes are enough for a circlet, a hood and a sash."; the notice; the inches / centimetres choice; **[Start measuring]**, "Show me the full list", and "Not now". "Not now", the close button and Escape close it and save nothing. It is an in-page dialog (never a native one), traps focus, fits a 390 px phone and works in dark mode.

A link with `#m=11` or `#piece=hood` skips the modal and opens that editor, with the notice in full above it until the first save. After the first save the notice folds to "Fit and privacy note", which opens in place and repeats the notice.

"Start measuring" opens the editor on number 1, then 3, then 11, then stops:

> **That is the starter set.** Ready: headband, circlet, coronet, crown, hat, hood, sash, baldric.
> 1 more unlocks a belt: where your belt sits. **[Add it]** [Choose colors] Finish for now

After the first save the notice folds to "Fit and privacy note", which opens in place. A link with `#m=11` or `#piece=hood` skips the panel and opens that editor, with the notice in full above it until the first save.

### 8.2 The page

1. **What a maker could make now.** One chip per piece: "Hood, ready", "Belt: 1 more". Common pieces first, then the rest behind "Show all 33 pieces". Below: "This is about sizes only. It does not mean anything is planned."
2. **Figure and list.** Desktop: figure with the editor card on it, and the numbered list beside it as an index. Phone, under 700 px: an accordion list, one row open, each editor holding its own cropped drawing.
3. **Style.** Color chips, materials, notes. Chips save when tapped and notes save when left.
4. **Who can see this.** Copy in 8.5.

Choosing a piece filters the list to its measurements, opens the first missing one and shows that piece's choices. A clear button returns to the full list. Alternatives read "1 more: belt line. Or: waist." A ready piece may add "Base of neck gives a closer fit."

Number 12 sits last, under "For a closer fit". It is the only one no piece needs.

### 8.3 The editor

One component, used by the guide, the figure and the phone list.

- Number, label, how-to, one text box (16 px font), fraction buttons 1/8 to 7/8 in inch mode, and both units read back as typed.
- Saving is explicit: Enter or the button. "Save and next" in the guide, "Save" elsewhere. A half-typed draft is kept when another opens and is marked "Not saved". The existing leave-page guard covers it.
- A saved value offers "Still right" and "Remove". Remove asks in the card and names what it affects: "Remove this size? Hood will no longer be ready."
- Unreadable: "I could not read that. Try 22 1/2 or 22.5." Two digits run together: "Put a space before the fraction, like 22 1/2."
- Status 2, `unit`: "Did you mean 57 cm?" [Use 57 cm] [Keep 57 in]. Status 2, `range`: "230 in is unusual for this measurement. Check the tape, or keep it if it is right." [Change it] [Keep 230 in]
- "No tape? Use string, mark where it meets, then lay it on a ruler."
- "Cannot measure this? Skip it, or say what works in the notes."

After a save the line on the figure turns solid, newly ready chips fill in, and one polite live region says "Unlocked: headband, circlet, coronet, crown, hat." Then one nudge: "1 more unlocks a hood: shoulder to shoulder over your head. [Add it]" The server decides all of it.

### 8.4 Drawings

Six views: `head_front`, `body_front`, `body_back`, `arm_bent`, `hand`, `leg`. The head and body views come from the current silhouettes. The other three are single simple outlines, not one per silhouette. Solid line in front, dashed behind. The sash line mirrors when `sash_side` is right. "Change the drawing" is a small link below the figure.

The figure is hidden from screen readers, because the list holds the same content.

### 8.5 Copy

**Who can see this**
> **Always:** officers of your park and kingdom, and your kingdom's regalia coordinators. They can see everything here.
> **For a job:** someone making a piece for you can see only the sizes that piece uses, plus your colors, materials and notes. It ends when the piece is done, or after six months. We do not list these people here, so a surprise can stay a surprise.
> **Makers you picked:** they can see everything here until you remove them.
> **Never:** other players, search engines or public pages.

- Adding a maker asks in place: "Let Rowan see all your sizes and style? [Let Rowan see them] [Cancel]". Removing says "Removed from your list."
- "Remove all my sizes" confirms: "This deletes every size, color and note here. Makers you picked stay on your list. [Remove them] [Keep them]"
- Sizes over a year old: "Some sizes are over a year old. Still right? [Yes, all still right] [Check them]"
- "Do not remind me about sizes" is a checkbox at the foot of the page. It stops the My Amtgard card and group reminders.
- Failure: "Not saved. Your number is still here. [Try again]". Signed out: "You are signed out. Sign in in another tab, then try again. Your number is still here."

**Print** gives the numbered list with how-tos and values, and a blank rule where a size is missing. With nothing entered it is a paper measuring card.

## 9. Makers

### 9.1 Work list, `Regalia/work`

A DataTable, shown as cards on a phone. Default order: court date (undated last), then sent date.

| Column | Content |
|---|---|
| Piece | "Hood" and the officer's note |
| For | Persona |
| Award | "Master Rose · Spring Crown Court". Manual jobs: "No court". |
| Needed by | Court date, "26 days", or "Court has passed" |
| Sizes | Ready / Missing 1: sash loop / No sizes needed. "Changed" when a size it uses changed after the sheet was last opened. |
| Status | Not started, In progress |
| Actions | Open sheet, Started, Done, Ask the officer (only when sizes are missing), I cannot make this. The last two are not shown on a self job. |

- "Access ends Jan 5" appears only inside the last 14 days.
- Done asks: "Finished? You will no longer see these sizes. [Mark done] [Not yet]"
- Leave out "You will no longer see these sizes" when the viewer can see them another way: a self job, a player who picked them, or their office.
- Cannot make: "Tell the officer and hand this back? You will no longer see these sizes. [Hand it back] [Cancel]"
- Players who picked this maker follow as a second table.
- Empty: "No jobs right now. When an officer sends you one, it appears here with its sizes and court date."

### 9.2 The sheet

One sheet per recipient at `Regalia/profile/{id}`, covering all of this viewer's open jobs for them.

1. Persona, heraldry if there is any, and, when the viewer has an open job here, "Keep this a surprise unless the officer says otherwise."
2. **To make:** from `jobsFor()`. Each piece with award, court date, readiness, the officer's note and the piece's tip.
3. **Avoid:** materials and colors, before the sizes.
4. **Sizes:** missing required sizes first. Then number, short name, inches, centimetres, used for, last checked. Heading: "Body measurements. No ease or seam allowance added." Cautions, "Confirmed by the player" and "Over 2 years old" where they apply. Missing extras in one quiet line.
5. The figure with only those lines, then colors liked, the piece's choices, and the player's notes.
6. Printed footer: "Printed Dec 22, 2026. Please destroy this sheet when you finish."

**Anyone with an open job for this player gets "To make" and the surprise line,** whatever lets them in. A player may pick Rowan, and an officer may then send Rowan the hood. Rowan then sees every size, and the job.

Officers, coordinators and picked makers see every measurement on file and all pieces' readiness. Without a job, they get no "To make". Officers and coordinators also get the job panel: open and expired jobs, renew, remove, and "Give a maker a job" (piece, maker, note).

Prints on Letter and A4 in black and white. On a phone the sizes are large and never scroll sideways. The page sends `Cache-Control: private, no-store` and is not indexed.

No longer allowed: "This job is no longer shared with you. Ask the officer who sent it if you still need it." Used only for someone who once had a job for that player. Everyone else gets the current refusal.

### 9.3 Notifications

All go to a maker or an officer, never to the recipient. Trim to 400 characters. Type and link in brackets.

| Event | Text |
|---|---|
| Job sent (`regalia_assigned`, work list) | "You've been asked to make regalia for Ada: Hood (Master Rose, Spring Crown Court, Mar 14). Please keep it a surprise." Manual job: no brackets. |
| Sizes complete (`regalia_sizes`, work list) | "Ada's sizes for the hood you are making are complete." |
| Maker asks (`regalia_ask`, planner or player's sheet) | "Rowan needs sizes to make Ada's hood: Head. Please do not tell Ada what it is for." |
| Maker declines (`regalia_declined`, same) | "Rowan cannot make Ada's hood. It needs another maker." |
| Group reminder (`regalia_reminder`, sizes page) | "A few sizes are missing from your regalia profile. Three are enough to get started. Everyone here with missing sizes gets this message." |

## 10. Regalia Desk

Route `Regalia/desk/{kingdom|park}/{id}`. Segments after the third arrive as one argument, so split it in the controller. The kingdom desk is for its officers and active coordinators. The park desk is for park officers and those above them.

**Jobs.** A DataTable of unfinished items on lines that are not skipped, for courts of that kingdom or park that are undated, upcoming or up to six months past. Columns: piece, for, award, court, maker, sizes, status, sent. Actions: Send, Stop sharing, and Open in Court Planner for people who can. Only recipients the viewer may send for are listed. Counts above it: needs a maker, not sent, waiting on sizes, in progress. An item the viewer is making (`Mine`), or one with `Sent` = `self`, is not counted as not sent.

**Sizes.** One sentence, no names: "38 of 212 active players have given the starter sizes." Below it, the reminder.

**Group reminder**
- Goes to every active player in the kingdom or park whose starter set is incomplete and who has not opted out. It cannot be aimed at anyone.
- Active means `active = 1`, not a Legend, not suspended, and attendance in the last six months.
- At most once every 60 days for each kingdom or park. Refused for fewer than five people: "Too few people to remind without singling someone out. Mention it at your next park day."
- The preview shows the exact message and the number of people.
- Nothing in the item, job or readiness code may call it.

**Coordinators.** The kingdom desk links to the existing coordinator panel for those who manage it.

## 11. Finding it

| Place | What | When |
|---|---|---|
| Own profile hero | "My Regalia Sizes" | Always |
| Another player's hero | "Regalia Sizes" | As now, when allowed |
| Account menu | "My Regalia Sizes" | Signed in. A plain link, no query. |
| My Amtgard | The card below | Until complete, dismissed or opted out |
| My Amtgard | "Regalia work: 3 open jobs" | The player has open jobs |
| Sizes page header | "Regalia work", "Regalia Desk" | The player has jobs, was picked, or coordinates |
| Kingdom and park Admin Tasks | "Regalia Desk" | Those who can open it |

| Card state | Copy |
|---|---|
| None | **Could someone make you a circlet?** Three sizes cover a circlet, a hood and a sash. [Add my sizes] [Not now] |
| Started | **2 of 3 starter sizes done.** 1 more unlocks a sash. [Finish] [Not now] |
| Old | **Are your regalia sizes still right?** Last checked Dec 2025. [Check them] [Not now] |

"Not now" hides the card for 90 days. A Legend never sees it.

**What's New** (3.5.9 block; leave the version date alone): "**Regalia That Fits** Add three sizes and your regalia makers have enough for a circlet, a hood and a sash. Choose colors you like and materials to avoid. Find My Regalia Sizes on your profile."
**Release notes only:** "**Regalia, Piece by Piece** Each award in the Court Planner can now list several pieces, each with its own maker and status. Send a job to its maker when you are ready, and they get the sizes, the award and the court date on one printable sheet."

## 12. Every other consumer

| Consumer | Change |
|---|---|
| `Court::addAward` | Return `Regalia`, `AwardGroup` and `Suggested`. The lookup at line 957 must also select `ka.award_id`, `a.name`, `a.peerage` and `title_class`. Drop `RegaliaGarments` and `SuggestedGarments`. |
| `addAward` reviving a skipped line | `forgetItems()` where pieces are forgotten now |
| `Court::endRegaliaAccess` | Calls `RegaliaCourt::syncLines()`. Still logs and never fails the court action. |
| `moveAward` | No SQL change. Items follow the line. Update the comment and add a test. |
| `getCourtAwards` | `Regalia` per line (null if unreadable), `Suggested`. Drop the regalia maker join and keys. |
| `getCourtState` | Add `courtStamp()` to the version |
| `getRecommendationCourtMap` | Drop `RegaliaMakerId`. Add `RegaliaItemCount`. |
| `getPlayerPlannedCourtLines` | No change. It must never expose regalia. |
| `getCourtReportDetail`, `Reports_court.tpl` | `RegaliaCredits`: "Hood: Rowan". Unnamed prints "Regalia: Rowan", as now. No notes or status. |
| `class.AwardProvenance.php`, `award-info-modal.js` | `Regalia` becomes a list; one row each |
| `controller.Recommendations.php` dot | No items and status 0: "Regalia: Not chosen", counted as pending. Several: "Regalia (3 pieces): Assigned". |
| `Court_record.tpl` | Walk-on rows start with empty regalia. Drop `RegaliaMaker*`. |
| `class.Report.php` 7310 to 7356 | Makers and artisans credited read items. Add pieces planned, and pieces sent to makers. Released figures must not change after the backfill. |
| Planner About panel, `agent-instructions/release-crown.md` | Describe pieces, "Not chosen" and Send to maker |
| Scrollery, Smart Planning Grid, `Orkremental` | No change |

## 13. Rules that need tests

### 13.1 Surprises

| Risk | Rule |
|---|---|
| Player adds or removes a maker who has a secret job | The reply is identical either way |
| Recipient is also an officer or coordinator | Their own items never appear on the desk or in its counts. On the planner their line has no sent state or readiness. |
| Player saves a size a maker was waiting for | The response is the same as with no job |
| A reminder follows an award | It has no input from awards, items or jobs, and cannot name one person |
| The shelf says a circlet is ready | It lists the same pieces for everyone and says nothing is planned |
| Job access is mentioned to the player | The paragraph is the same for every player |
| A recipient marks their own maker as a Legend, or reads the list later | No label names a recipient or a piece |
| A player opens their own page while jobs are open | `jobsFor()` is never called for them, and would return nothing |

### 13.2 Failure

- Items unreadable: the planner loads, regalia shows a plain message, everything else saves.
- An item write fails: only that write is lost.
- A notice fails: the action stands and the failure is logged.
- A public report or award details page that cannot read credits leaves them out.
- A failed read never grants access.

### 13.3 Interface

Works at 320, 390 and 1280 px in both themes with no sideways page scroll. Touch targets at least 44 px on phones. Text contrast at least 4.5:1. State is never shown by color alone. Keyboard reaches everything. Reduced motion is honored. `data-tip`, never `title`. No native dialogs. Player search is the scoped `kn-ac-results` dropdown on Regalia pages. The planner keeps its existing maker search. `orkui.css` styles bare headings and controls, so check computed styles in both themes.

## 14. Owner to check

None of these blocks the build. Each is a small change later.

1. **Belt for Apprentices.** The award group includes them. If your kingdoms do not give apprentices a belt, one exception fixes it.
2. **Coordinators see planned awards** that have regalia listed, for players they look after.
3. **Section 2.2.** Ask two or three working makers to read it before release. Changing a set is one line. Changing what a measurement means is not.
4. **Which "Masters" suggest a hood.** Every Masterhood does, and so does the standalone Master award (68 grants in the local copy). Weaponmaster (345) and Dragonmaster (295) suggest nothing, because the ORK files them under Other. Adding either is one entry in `AWARD_EXCEPTIONS`.
5. **Hips are required** for surcoats, tunics and robes. This is my judgement, so ask the makers in item 3.
6. **"Not chosen"** replaces "Pending" on every untouched line.

## 15. Cut

| Idea | Why |
|---|---|
| Warning when two sizes disagree | The range check catches most slips |
| Undo after a save | Edit or remove does the same |
| Copy sizes as text | Print covers it |
| "Look" (plain or ornate), "Other" text per chip group | Notes cover both |
| "I need more time" message | An expired job can be sent again in one press |
| Finished-jobs history for makers | Their credits already show on the awards |
| "Send all unsent jobs", one notice for several pieces | Each send should be a deliberate look. Several notices are acceptable. |
| Checking the officer's note against materials to avoid | Guesswork; the two sit side by side on the sheet |
| Per-player readiness list on the desk | Invites chasing one person, which can give a surprise away |
| Separate blank measuring card | Printing an empty page gives one |
| Live job count in the account menu | A query on every page for everyone |
| Naming makers or editing pieces from the desk | The planner does it |
| Public maker directory, photos, wish lists, officers entering sizes, pattern maths, email | `02-experience.md` section 15 |

## 16. Not verified

- None of the new PHP or JavaScript exists beyond the catalog and length code I ran as a script.
- The migration was run in part, on temporary tables with a few columns. Task 1 must run the whole files on both local databases, and the full deploy order on a schema without the 12-02 tables.
- The phone height target in 02 (drawing, instructions, box and Save above the keyboard) is untested on a real phone.
- Production row counts are unknown. The local copy has 33 lines with a regalia maker.
