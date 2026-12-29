# Regalia rebuild 03: data model and Court Planner integration

Scope: how a court award comes to hold many regalia items, how makers get measurement access, the migration, the endpoints, and every consumer that must change. The list of pieces and measurements, and the player page, belong to the other rebuild documents. Section 3 states what this part needs from them.

Line numbers are from the branch at `d74283d28`. "Line" means one `ork_court_award` row. "Item" means one piece of regalia on a line.

## 1. Summary

| Topic | Decision |
|---|---|
| Storage | New table `ork_court_regalia_item`, one row per piece on a line. |
| Old columns | `court_award.regalia_status` and `regalia_maker_id` stay, and one function keeps them as a mirror of the items. New code never reads the maker mirror. It reads the status mirror as the line's overall status. |
| Line status | The least advanced item: Pending, then Assigned, In Progress, Complete. No items means "Not chosen", or "Not Needed" if an officer said so. |
| Access | Naming a maker grants nothing. A separate **Send to maker** button does, and says what the maker will see. |
| Job and access | The same thing. Sending creates one `ork_regalia_assignment` row tied to the item. A medallion can be sent too; it just carries no measurements. |
| Concurrency | Item edits use the line's existing `row_version`. Items have no version of their own. |
| Existing data | Backfilled to an item called "Regalia" (piece `other`, no name). Nothing is guessed and nothing is dropped. |
| Regalia in `update_award` | Removed. The row autosave no longer touches regalia. |

### What is already released

I checked `upstream/master`. It has `regalia_maker_id`, `regalia_status`, Resource Planning, the prep sheet, court cards, the court report, the award details modal and the Recs Manager dot. Production may hold data in the two columns. All six `ork_regalia_*` tables exist only on this branch and in development databases.

One released behavior matters most: **every new line starts at `regalia_status = 0`, labelled "Pending - Needed, nobody has it yet".** So 0 has meant both "needed" and "nobody has looked at this". In the local copy of production data, 663 planned lines are in that state with no maker. The new model separates the two by whether the line has items.

## 2. Schema

### 2.1 `ork_court_regalia_item` (new)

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
```

- `piece`: a key from `RegaliaCatalog`. `other` means "Something else" and uses `label` as its name.
- `label`: used only when `piece = 'other'`. `other` with an empty label is shown as "Regalia". That is what old data becomes.
- `maker_id`: 0 for none.
- `status`: the existing values, never renumbered: 0 Pending, 1 Assigned, 4 In Progress, 2 Complete, 5 Not Needed.
- `notes`: instructions for the maker, such as "red silk, gold phoenix". The maker sees them once the item is sent. The recipient and public pages never do.
- `sort_order`: the next number when added. There is no reorder control.
- No unique key on (line, piece). Two medallions from two makers is a real case. The `row_version` check stops double-click duplicates (section 6).
- At most 12 items per line.

### 2.2 `ork_regalia_assignment` (changed)

| Column | Change |
|---|---|
| `garment` | Renamed to `piece`, `VARCHAR(32)` |
| `item_id` | New, `INT UNSIGNED NOT NULL DEFAULT 0`, indexed. 0 means assigned from the player's Regalia page rather than a court. |
| `court_award_id` | Kept. Ended rows outlive their item and line, so history still says which award it was for. |

New `end_reason` values: `piece_changed`, `item_removed`, `retired`. Existing values stay.

### 2.3 `ork_regalia_court_piece` (retired)

It gains `converted TINYINT NOT NULL DEFAULT 0`, so the backfill can run again without bringing back pieces an officer has since removed. New code does not read it. Drop it in a later release.

### 2.4 The mirror on `court_award`

`RegaliaCourt::syncLine($courtAwardId)` runs inside every transaction that writes an item, and is the only code that writes these two columns.

| Items on the line | `regalia_status` | `regalia_maker_id` |
|---|---|---|
| None | Left as is: 0 "Not chosen" or 5 "Not Needed" | `NULL` |
| All Not Needed | 5 | First named maker, or `NULL` |
| Otherwise | First present of 0, 1, 4, 2, ignoring Not Needed items | First named maker, or `NULL` |

When the last item is removed, `syncLine` sets the status to 0.

Reasons to keep the mirror:
- The Recs Manager dot, the utilization report and the planner's line chip already read `regalia_status`.
- If the release is rolled back, the old code still shows sensible data.
- It makes the backfill safe to repeat. A line emptied by new code has cleared columns, so it is not refilled.
- With exactly one item, mirror and item are equal. A mismatch therefore means old code wrote the line during the deploy, and the backfill can correct the item.

## 3. What this needs from the catalog

`RegaliaCatalog` stays in code. This part depends only on these methods:

```php
RegaliaCatalog::pieces(): array             // key => ['label' => 'Hood', 'group' => 'Head', 'sets' => [[...], [...]], 'optional' => [...]]
RegaliaCatalog::pieceName(string $piece, string $label = ''): string   // 'Hood'; label or 'Regalia' for 'other'; the key itself if unknown
RegaliaCatalog::fieldsFor(array $pieces): array   // every field a maker of these pieces may read
RegaliaCatalog::readiness(string $piece, array $filledKeys): array
    // ['State' => 'ready'|'missing'|'none_needed', 'Missing' => list<field key>]
```

- `sets` holds the alternatives. A piece is ready when every key of any one set is filled in. `Missing` describes the set closest to complete.
- A piece with no sets (favor, medallion, chain, `other`) is `none_needed`.
- `fieldsFor` returns the measurements in all of a piece's sets, its optional ones, its own style fields and the general style fields. It returns no other measurement, so a cloak maker does not see a waist.
- Keys this document relies on: `sash`, `hood`, `belt`, `circlet`, `other`. The rest are the catalog's choice, up to 32 characters.
- Old pre-release keys `head` and `surcoat` must not be reused with a new meaning. Old rows still carry them.

Access is worked out from the current catalog each time. If a later release adds a measurement to a piece, open assignments for that piece include it.

## 4. Suggested pieces

Replace the name matching in `Regalia::suggestGarments` with the award's type. `Court::awardGroupFor` (3499) already works this out by the rule every award dropdown uses, so a kingdom's renamed awards are handled too.

| Award group | Suggested piece |
|---|---|
| Paragons | Sash |
| Masterhoods (includes Warlord, Battlemaster) | Hood |
| Noble Titles | Circlet |
| Knighthoods | Belt (kept from the current branch) |
| Squire, Man-at-Arms, Page, Lord's Page | Belt (kept from the current branch) |
| Everything else, including Apprentice and custom awards | None |

`RegaliaCourt::suggestPieces(string $awardGroup, string $peerage): list<string>`. Noble Titles includes Defender, Master and Esquire, because the dropdown groups them there.

**A suggestion is pre-selected, not saved.** Opening "Add regalia" on a Paragon line shows Sash already chosen, and the line offers a one-tap "+ Sash". Creating it silently would record a need nobody confirmed. For speed, Resource Planning gets **Add suggested pieces**, which does every "Not chosen" line at once.

`addAward` does not return `AwardGroup` or peerage today. Its lookup at 957 must also select `a.name`, `a.peerage` and `title_class`.

## 5. Access: sending an item to its maker

### 5.1 The rule

Naming a maker is a credit and a plan. It changes no access and sends nothing. The item then shows:

> **Send to Kess** · Kess will see: head circumference, over the head, colors and materials. Missing: over the head.

One press creates the assignment, notifies the maker and puts the job on their work list. For a medallion the text is "No measurements needed. Kess will see colors and materials."

- **Who may send:** an officer or regalia coordinator over the recipient (`Regalia::canAssign`), never the recipient. Other court editors can still name makers and see a short note about who can send.
- **Refused when:** the maker is the sender, is the recipient, is a Legend, or is suspended or penalty-boxed; the recipient is a Legend; the item is Complete or Not Needed; the line is cancelled; or the piece is still the unnamed "Regalia".
- **The request repeats the maker and piece the officer was looking at.** If either has changed, nothing is granted and the row reloads. Access can only go to the person named on the button.
- **Missing measurements do not block sending.** The officer is told, and so is the maker.

### 5.2 What ends access

| Event | Result | Reason stored |
|---|---|---|
| Maker changed or cleared | Old maker's row ends. New maker gets nothing until sent. | `maker_changed` |
| Piece changed | Ends; send again | `piece_changed` |
| Item removed | Ends | `item_removed` |
| Item set to Complete, by officer or maker | Ends | `done` |
| Item set to Not Needed | Ends | `not_needed` |
| Officer presses Stop sharing | Ends | `removed` |
| Line skipped or cancelled | All its items' rows end | `court_cancelled` |
| Line removed or passed to local | All end, and its items are deleted | `court_removed` |
| Line moved to another court | No change | |
| Line granted, court finalized | No change. Regalia is often finished after court. | |
| Notes, label or sort changed | No change | |
| Six months pass | Expired. Send again makes a new row. | |
| Recipient or maker becomes a Legend | Ends | `legend` |

Undoing any of these never restores access. The item shows "Send again".

An officer who changes the maker or piece of a sent item sees a toast: "Kess can no longer see these measurements. Send to Rowan when ready."

### 5.3 The safety net

`Regalia::access()` keeps ending stale rows on each read, in case a court hook failed. The test in `endStaleCourtAssignments` (1278) becomes, for `a.item_id > 0`: the line is missing or cancelled, or the item is missing, or its status is 2 or 5, or its maker or piece differs from the assignment. Rows with `court_award_id > 0` and `item_id = 0` do not occur after the backfill and are treated as stale.

### 5.4 Changes to earlier rulings

- **Mark done now finishes one job.** Today `markDone` (662) ends every assignment for the same player, maker and garment. With items, two sashes for two awards are two pieces. It now ends that one row and completes that one item. Another open job for the same piece keeps its own access.
- **The key for "already assigned"** becomes player, maker, piece and `item_id`.
- **New: the maker can say "Started".** It sets the item to In Progress from the work list, so Resource Planning is right without the officer asking.

### 5.5 Keeping surprises safe

- Item state for a line's own recipient omits the sent state, as `courtPieceAccess` does today (`ca.mundane_id <> viewer`).
- No item event notifies the recipient or appears on their Regalia page.
- The notice to the maker ends with "Please keep it a surprise."
- The "complete your sizes" reminder has no input from items, readiness or assignments. No code here may call it.

## 6. Writes and endpoints

### 6.1 Domain class

New `system/lib/ork3/class.RegaliaCourt.php`, `class RegaliaCourt extends Regalia`. `class.Regalia.php` is already 1,631 lines. Startup loads files in name order with no autoloader, and `class.Regalia.php` sorts first, so extending is safe. The private helpers it needs (`rows`, `write`, `quote`, `transaction`, `canAssign`, `makerRefusal`, `insertAssignment`, `mundaneRow`, `refuse`) become `protected`. Neither class may be added to `orkservice/Json/index.php`.

Every write runs through one private function:

1. Begin a transaction. Lock the recipient's row, then the line's row, in the order `lockCourtLine` uses today.
2. Compare `row_version` with the one sent. A mismatch returns status 9 and writes nothing.
3. If the line has no items but its columns still hold old data, insert the "Regalia" item first (`adoptLegacy`). This covers a line old code edited during the deploy.
4. Make the change and end any access it no longer justifies.
5. `syncLine`, and add 1 to `row_version`.
6. Commit, then send notifications.

**Maker rule, per item**, as today per line: naming a maker on a Pending item makes it Assigned; clearing the maker from an Assigned item makes it Pending. Other statuses do not move. An item added with a maker starts as Assigned.

A maker must be an existing player. A Legend can be named only on a court dated before today, matching the rule for who gave the award.

### 6.2 Endpoints (CourtAjax)

All are POST, need court authority through `requireCourtAuth` for the item's own court, and reuse the current envelope: 0 ok, 1 error, 9 stale. Every item endpoint also requires a same-site request, as `RegaliaAjax` does.

| Endpoint | Input | Notes |
|---|---|---|
| `regalia_item_add` | `CourtAwardId, Piece, Label?, MakerId?, Notes?, RowVersion` | |
| `regalia_item_update` | `ItemId, RowVersion`, and any of `Piece, Label, MakerId, Status, Notes` | Only keys sent are changed |
| `regalia_item_remove` | `ItemId, RowVersion` | |
| `regalia_item_send` | `ItemId, MakerId, Piece` | The last two must match what is stored. No `RowVersion`, and it does not add to it. |
| `regalia_item_unsend` | `ItemId` | Same |
| `regalia_add_suggested` | `CourtId` | Lines with no items, status 0, not skipped or given, and with a suggestion. Returns `Added`. |
| `regalia_piece_options` | `CourtAwardId` | Read only, for the dropdown: each piece with its label, group, `Suggested` and `Readiness`. Fetched when the dropdown opens. |
| `set_award_tracking_status`, `Type=regalia` | As today | For the whole line. No items: only 5 or 0. With items: sets every item. 1, 2 and 4 on an empty line answer "Choose which piece first." |

Every item write answers with the line's whole regalia state, so the browser replaces it and repeats no rules:

```json
{ "status": 0, "RowVersion": 14,
  "Regalia": { "Status": 1, "Items": [ {
      "ItemId": 31, "Piece": "hood", "Label": "", "Name": "Hood",
      "MakerId": 812, "MakerPersona": "Kess", "Status": 1, "Notes": "",
      "Sent": "open", "Readiness": { "State": "missing", "Missing": ["Over the head"] }
  } ] },
  "message": "Kess can now see 2 measurements." }
```

- `Sent` is `none`, `open`, `expired` or `ended`.
- `Sent` and `Readiness` are left out unless the viewer may send for that recipient. Readiness gives names of measurements, never values.
- `Name` comes from the server. The browser never builds a piece name.

`RegaliaAjax/done/{assignmentId}` stays. Add `RegaliaAjax/started/{assignmentId}`. `RegaliaAjax/assign` takes `Piece` instead of `Garment`.

### 6.3 `update_award`

- Remove `RegaliaMakerId` and `RegaliaGarments`. Delete `updateAwardWithRegalia`, `Regalia::saveCourtLine`, `applyCourtSave`, `courtState` and `forgetCourtPieces`. `update_award` goes back to `updateAwardWithMakerRule`, for scrolls only.
- **Tabs left open through the deploy** still send `RegaliaMakerId` on every save. If it equals the mirror, ignore it. If it differs, save nothing and return status 1: "This page is out of date. Reload it to change regalia." Status 9 would be wrong here: the old page would refresh, still send the old field and loop.

### 6.4 Concurrency

- **One token per line.** An item edit adds 1 to the line's `row_version`, so the heartbeat, the stale check and the existing write queue all work as they are. The cost is that two officers editing two items on one line at once get "This row changed", as two maker edits do now.
- **Double clicks:** the second post carries a used `RowVersion` and is refused.
- **In the browser,** all item writes go through `cpLineWrites[caid]`. `cpSaveAward` must join the same queue. Today it uses its own `edit.saving` flag, so a chip pick during an autosave can collide.
- **Sending does not change `row_version`,** so it cannot make another officer's unsaved notes stale. `getCourtState` (3293) instead adds one total to its version stamp, as it does for artisans: `COUNT(*)`, `SUM(assignment_id)`, open count and `MAX(expires_at)` for the court's assignments. The query lives in `RegaliaCourt::courtStamp($courtId)`. If it fails, the stamp omits it.
- **Maker writes** (`started`, `done`) do change the item, so they add 1 to `row_version`. A planner showing the old status cannot save over them.

## 7. Migration

Two files, following the pattern of `2026-11-22-recommendation-resolution`. Do not edit `2026-12-02-regalia-preferences.sql`; development databases have already run it.

**`db-migrations/2026-12-22-court-regalia-items.sql`** (structure only)

The `CREATE TABLE` from section 2.1, then:

```sql
ALTER TABLE ork_regalia_assignment
  CHANGE COLUMN IF EXISTS garment piece VARCHAR(32) NOT NULL,
  ADD COLUMN IF NOT EXISTS item_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER court_award_id,
  ADD INDEX IF NOT EXISTS idx_regalia_assignment_item (item_id);
ALTER TABLE ork_regalia_court_piece
  ADD COLUMN IF NOT EXISTS converted TINYINT NOT NULL DEFAULT 0;
```

**`db-migrations/2026-12-22b-court-regalia-items-backfill.sql`** (data)

```sql
-- 1. Lines the old code edited after an earlier run of this file.
UPDATE ork_court_regalia_item i
JOIN ork_court_award ca ON ca.court_award_id = i.court_award_id
JOIN (SELECT court_award_id FROM ork_court_regalia_item GROUP BY court_award_id HAVING COUNT(*) = 1) one
  ON one.court_award_id = i.court_award_id
SET i.maker_id = IFNULL(ca.regalia_maker_id, 0), i.status = ca.regalia_status
WHERE i.maker_id <> IFNULL(ca.regalia_maker_id, 0) OR i.status <> ca.regalia_status;

-- 2. Pre-release ticked pieces (development and staging databases only).
INSERT INTO ork_court_regalia_item (court_award_id, piece, maker_id, status, sort_order)
SELECT p.court_award_id,
       IF(p.garment IN ('sash', 'hood', 'belt'), p.garment, 'other'),
       IFNULL(ca.regalia_maker_id, 0), ca.regalia_status,
       FIELD(p.garment, 'head', 'hood', 'sash', 'belt', 'surcoat')
FROM ork_regalia_court_piece p
JOIN ork_court_award ca ON ca.court_award_id = p.court_award_id
WHERE p.converted = 0
  AND NOT EXISTS (SELECT 1 FROM ork_court_regalia_item i WHERE i.court_award_id = p.court_award_id);
UPDATE ork_regalia_court_piece SET converted = 1 WHERE converted = 0;

-- 3. Released lines that say anything about regalia: one unnamed piece.
INSERT INTO ork_court_regalia_item (court_award_id, piece, maker_id, status, sort_order)
SELECT ca.court_award_id, 'other', IFNULL(ca.regalia_maker_id, 0), ca.regalia_status, 1
FROM ork_court_award ca
WHERE (IFNULL(ca.regalia_maker_id, 0) > 0 OR ca.regalia_status IN (1, 2, 4))
  AND NOT EXISTS (SELECT 1 FROM ork_court_regalia_item i WHERE i.court_award_id = ca.court_award_id);

-- 4. Pre-release court assignments: tie each to its item, end the rest.
UPDATE ork_regalia_assignment a
JOIN (SELECT court_award_id, piece, maker_id, MIN(item_id) AS item_id
      FROM ork_court_regalia_item GROUP BY court_award_id, piece, maker_id) i
  ON i.court_award_id = a.court_award_id AND i.piece = a.piece AND i.maker_id = a.maker_id
SET a.item_id = i.item_id
WHERE a.item_id = 0 AND a.court_award_id > 0;
UPDATE ork_regalia_assignment
SET ended_at = NOW(), ended_by = 0, end_reason = 'retired'
WHERE ended_at IS NULL
  AND (piece IN ('head', 'surcoat') OR (court_award_id > 0 AND item_id = 0));
```

**Tested.** I ran both files against a copy of the local court and assignment tables, in a scratch database on the sandbox MariaDB server, since dropped.
- 70 lines held regalia information, plus one with only a ticked piece. The result was 71 lines with 72 items.
- A second run changed nothing.
- A line edited as old code would was corrected on the next run, and a line emptied as new code would stayed empty.
- No single-item line differed from its mirror afterwards.

**Deploy order:** structure, backfill, code, then the backfill again. The structure must come before the code. The first backfill must too, or lines would look empty until it ran.

**Manifest** (`tools/ork-db/manifests/migration-classification.json5`): the structure file is `S` / `full`; the backfill is `PB` / `skip`. The Regalia Preferences tables' own field changes, if the catalog needs any, go in a separate file.

### What old data looks like afterwards

| Before | After |
|---|---|
| Pending, no maker | No items, "Not chosen", with the suggested piece on offer |
| Not Needed, no maker | No items, "Not Needed" |
| Any status with a maker | One item, "Regalia", same maker and status |
| Assigned, In Progress or Complete, no maker | One item, "Regalia", same status |

On an open court, the unnamed item says "What is it?" beside a dropdown. Choosing a piece names it and keeps its maker and status. On a finished court it stays "Regalia", so the public report reads exactly as it does today.

## 8. Every consumer and its change

### 8.1 `system/lib/ork3/class.Court.php`

| Place | Change |
|---|---|
| `addAward` (722-1026) | Return `RegaliaItems` (the line's items for a repeat add, else `[]`), `SuggestedPieces` and `AwardGroup`. Drop `RegaliaGarments` and `SuggestedGarments`. |
| `addAward`, reviving a skipped line (890-925) | Delete the line's items where `forgetRegaliaPieces` is called now, under the same "only if this update revived it" check. |
| `endRegaliaAccess` (1062) | Calls `RegaliaCourt::syncLines`. Same log-and-continue behavior. |
| `forgetRegaliaPieces`, `regaliaPiecesOrNull` (1072, 1082) | Remove. |
| `removeAward` (1107) | Items are deleted with the line, inside `syncLines` as pieces are today. |
| `moveAward` (1139) | No SQL change: items follow `court_award_id`. Update the comment. |
| `setAwardStatus`, `skipAward`, `revertAwardStatus`, `reconcileGrantForRecommendation`, `cancelUnresolved` | No change. They already call `endRegaliaAccess`. |
| `updateAward` (1326) | Remove `RegaliaMakerId` from the accepted keys. |
| `updateAwardWithRegalia` (1436) | Delete. |
| `updateAwardWithMakerRule`, `getCourtAwardMakers`, `applyMakerTrackingRule` (1502-1590) | Scroll only. |
| `getUngrantedFromLastCourt` (3223) and prepopulate | See 10, item 2. |
| `getCourtState` (3293) | Add `courtStamp`. Item edits already show through `row_version`. |
| `getCourtAwards` (3567) | Drop the regalia maker join and the `RegaliaMaker*` keys. Add `RegaliaItems` (`null` if unreadable, so the page shows no controls) and `SuggestedPieces`. Read items for the whole court in one query. |
| `getPlayerPlannedCourtLines` (3738) | No change. It exposes no regalia, and must not start to. |
| `getRecommendationCourtMap` (4232) | Drop `RegaliaMakerId`, which nothing reads. Add `RegaliaItemCount`. |
| `trackingStatusDefinitions` (4344) | Unchanged. It now describes item statuses. "Not chosen" is not a status; it is the absence of items. |
| `setAwardTrackingStatus` (4373) | `scroll` unchanged. `regalia` goes to `RegaliaCourt::setLineStatus`. |
| `completePrintedScrolls` | No change. |
| `getCourtReportDetail` (4663) | Replace the maker join with `RegaliaCredits`: `[{Name, MakerPersona}]` for items with a maker. No notes, no status. |

Grantor choice, staging and finalizing do not read regalia. A grantor change and an item change share `row_version`, so they cannot overwrite each other.

### 8.2 Court Planner page (`Court_detail.tpl`)

| Place | Change |
|---|---|
| `cp_regalia_pieces_html`, `cp_regalia_access_html` (179-230) and JS twins (4801-4940) | Replace with one JS renderer for the item list. PHP prints an empty container and the page draws it on load, so there are no twins to keep in step. |
| Line chip: PHP (156), JS `cpTrackChipHtml` (4126), `cpApplyTrackState` | Regalia label: no items "Not chosen" or "Not Needed"; one item "Sash · Assigned"; more "3 pieces · Pending". New data group `undecided`, styled quietly. |
| Chip menu (4481-4660) | One item: sets that item's status. No items: "Add Sash", "Choose a piece", "Not needed". Several: opens the row at the item list. |
| Maker field (2773-2785 and the added-row copy at 6627) | Becomes the item list: piece dropdown, maker search, status, note, Send, remove. Then "Add regalia". |
| Autosave (4943-5180) | Remove every regalia read, including the regalia half of `cpMakerPickPending`. Items save themselves when changed. |
| Maker search (6993) | Item inputs get their own handler and keep the scoped `kn-ac-results` search. |
| `cpNeedsArtisan`, `cpLineComplete`, `cpTrackMakerId` (4105-4116) | Add item versions. A line is complete when its scroll is finished and its regalia is finished. A "Not chosen" line is not complete, as now. |
| Status bar: PHP (2215-2245), JS `cpRefreshStatusBar` (4676) | Count items, not lines, then "12 not chosen". Read the model, not the chips. |
| Heartbeat (7960-8030, 8240-8275) | Replace `RegaliaItems` and redraw, except an item being edited. |
| Skip handler (5504) | Mark sent items as ended. |
| Remove (5766) and Send to Local (5285) prompts | Add a line when pieces are under way: "2 pieces of regalia are listed here, 1 already finished. This list is deleted with the award." |
| About panel (2343-2355) | Describe pieces, "Not chosen" and Send to maker. |
| Styles (318-333, 1415-1424) | Replace. Move out of the template into `court-planner.css`, with dark mode and phone rules. |

`Controller_Court::detail` (275) passes the piece list from `RegaliaCatalog::pieces()`, grouped for the dropdown.

### 8.3 Resource Planning (7265-7800)

- **Rows.** A line shows its scroll once and one sub-row per item: piece, status chip, maker, sent state. A "Not chosen" line shows "+ Hood", "Choose" and "Not needed" in place.
- **Bars and legend.** The regalia bar's slices are items. The tooltip reads "Kess - Paragon Bard · Sash · Rowan". The bar's total is the item count.
- **Filters.** "Needs an artisan" matches a line when its scroll or any item needs one. Add "Regalia not chosen", with **Add suggested pieces** beside it. A `regalia:N` filter shows lines with any item at N.
- **Keys.** `cpRpMakerPending`, `cpRpSetMaker`, `cpRpMakerHtml` and `cpRpFocusSel` use `item:<ItemId>` for regalia and stay `scroll:<caid>` for scrolls.
- **`cpRpRegaliaSaved`** goes. Naming a maker here grants nothing, so there is nothing to report.
- **Phones.** The three-line grid at 2075 becomes the scroll block followed by one block per item.

### 8.4 Printed sheets

| Sheet | Change |
|---|---|
| Order of Court, `cpScriptArtisans` (8598) | "Rowan (sash), Kess (hood)". An unnamed item prints "(regalia)", as now. |
| Court cards, `cpCardArtisans` (8875) | One row labelled Regalia: "Sash by Rowan; hood by Kess". Skip Not Needed items. One maker for several: "Sash and hood by Rowan". |
| Prep sheet, `cpSheetPrep` (8805) | One row per item under its maker, with a piece column and the officer's note. Skip Not Needed. Add a list at the end: "Regalia not chosen yet", with recipient and award. |
| Court Record sheet | No regalia on it. No change. |

Printed sheets never show measurements, readiness or sent state. Paper gets left on tables.

### 8.5 Other pages

| Consumer | Change |
|---|---|
| Record Court (`Court_record.tpl` 2112-2116) | A walk-on row starts with `RegaliaItems: []`. Drop `RegaliaMaker*`. Update the comments at 223 and 1442. |
| Public court report (`Reports_court.tpl` 108) | Loop over `RegaliaCredits`: "Sash: Rowan". An unnamed item prints "Regalia: Rowan", as now. |
| Award details (`class.AwardProvenance.php` 334-394) | `Regalia` becomes a list of `{Name, MakerId, Maker}`. Both ends change together. |
| Its modal (`award-info-modal.js` 88) | One row per entry. |
| Recs Manager dot (`controller.Recommendations.php` 30-60) | `RegaliaItemCount = 0` with status 0 reads "Regalia: Not chosen" and counts as pending. More than one item reads "Regalia (3 pieces): Assigned". |
| Maker's work list (`Regalia::workFor` 1104, `Regalia_work.tpl`) | Add piece name, officer's note, award, court name and date, who sent it and readiness. Buttons: Started, Done. Label the access date "You can see measurements until". |
| Officer's assignment list (`listForPlayer` 1074) | Add award and court for rows from a court. Removing one here is the same as Stop sharing. |
| Player page and picked makers | No change from this part. |
| `Model_Regalia`, `Model_Court` | Add thin pass-throughs for section 6. Remove `suggest_garments`, `court_pieces` and `update_award_with_regalia`. |
| What's New (`whats_new_content.php` 50, 52, 84) | Leave past entries. Add a 3.5.9 entry. |
| Scrollery, ScrollPrintLog, Smart Planning Grid | They read scroll or line data only. No change. |
| Orkremental | Unrelated use of the word. No change. |

### 8.6 Notifications

`regalia_assigned` is sent only by Send to maker, or by a manual assignment, and only to the maker. New text: "You've been asked to make a hood for Ada (Master Rose, Spring Crown Court, Mar 14). Please keep it a surprise." It links to `Regalia/work`. Without a court it names only the piece and player. Text is trimmed to the column's 400 characters.

The award name appears because the officer chose to involve this person. A recommendation's reason or its author never does.

### 8.7 Player merge (`Regalia::moveRows` 1174)

- Point `ork_court_regalia_item.maker_id` and `created_by` at the survivor.
- Where the survivor would now be both recipient and maker, clear the maker on unfinished lines only, and turn Assigned into Pending. On given lines, keep the credit: it is the record of who made it. Today's code clears those too.
- Run `syncLine` for each affected line and add 1 to `row_version`.
- Duplicate open assignments are matched on `item_id` instead of `court_award_id`.
- **Existing gap to fix here:** nothing in `MergePlayer` moves `court_award.mundane_id`. A merged player's court lines keep pointing at a deleted record, and an item on such a line could not be locked or sent. Move `mundane_id` and `scroll_maker_id` on `court_award`, and `mundane_id` on `court_award_artisan`, in the same transaction. The unique key on that table does not involve the player. This gap is on master too, so make it its own commit.

### 8.8 Legend conversion (`class.Legend.php`)

- `endAllForLegend` is unchanged and ends assignments both ways.
- Add a `court_regalia_item` entry to `clearable()` beside the grantor ones: "Making a hood for Ada at Spring Crown Court". It covers unfinished items on courts still to come. `clearCourtRoles()` clears the maker, returns Assigned to Pending and runs `syncLine`, so the planner shows that the piece needs someone.
- Complete items, and items on courts already held, keep the credit.
- A Legend can still receive regalia. Their measurements stay closed, so Send is refused, with that reason.

### 8.9 Release utilization (`class.Report.php` 7310-7356)

| Figure | Source |
|---|---|
| Awards with regalia tracking, done, Not Needed | Unchanged (`regalia_status` mirror) |
| Awards with a regalia maker credited | `COUNT(DISTINCT court_award_id)` from items with a maker |
| Artisans credited | The regalia part of the `UNION` reads items |
| New: regalia pieces planned | Item count, with the number complete |
| New: pieces sent to makers | Assignments with `item_id > 0` |

The backfill keeps the first three equal to today's figures. If the item query fails before the migration, those figures read as zero like any other failed figure.

### 8.10 Tests and tooling

| File | Change |
|---|---|
| `RegaliaCourtTest` (998 lines) | Rewrite around items. Keep the cases for refusal, backstop, skip, cancel, revive, move, finalize and concurrent maker change. |
| `RegaliaAssignmentTest`, `RegaliaLifecycleTest`, `RegaliaAccessTest`, `RegaliaAjaxTest` | `garment` to `piece`; `item_id`; new done rule; merge and Legend items |
| `CourtTrackingStatusTest` | Regalia status through items, and the line-level rules in 6.2 |
| `ReleaseUtilizationCrownTest`, `CourtFixture` | Create items, not `regalia_maker_id` |
| `court_update_award_driver.php` | Its failing read now matches `court_regalia_item`. Check that notes still save. |
| `RegaliaFixture`, `LegendFixture` | Clean up items |
| `tests/e2e/regalia.spec.ts` | New selectors and flows |
| New: `CourtRegaliaItemTest` | `syncLine` for each row of 2.4; add, update, remove; stale and double posts; old-tab rule; send with a changed maker; suggestions for each award group |
| New: `CourtRegaliaBackfillTest` | Each row of the "after" table; a second run; an old-code edit between runs |

`ork_test` needs both the 12-02 and 12-22 structure files.

## 9. Failure behavior

- **Items cannot be read:** the planner still loads. Regalia shows "Could not be loaded just now", with no controls, and everything else saves.
- **Public report or award details cannot read items:** the regalia credit is left out and the failure is logged.
- **An item write fails:** its transaction rolls back. It cannot take notes or citations with it, because those are now saved separately.
- **A notification fails:** the send stands and the failure is logged.
- **Unknown piece key** (a piece later removed from the catalog): shown by its key and still editable. It grants style fields only.

## 10. Improvements

Included above: Add suggested pieces, Started, readiness before sending, the note to the maker, warnings before deleting a line with work on it, and "Regalia not chosen" on the prep sheet.

Worth adding if time allows, in this order:

1. **Regalia due list for a maker,** sorted by court date, with a "court has passed" mark. Only a sort and a label on data the work list already has.
2. **Carry items to the next court.** "Prepopulate from last court" makes new lines and loses their regalia, so a finished sash disappears from the plan. Copy pieces, makers, notes and statuses to the new line. Do not copy access; send again. `getUngrantedFromLastCourt` already returns the source `CourtAwardId`.
3. **Send all ready pieces** on one line. Not for a whole court: each send should be a look at one maker and one recipient.

Left out on purpose: due dates separate from the court date, item photos, costs, and messages between maker and officer.

## 11. Build order

| Step | Work | Depends on |
|---|---|---|
| 1 | Two migrations, manifest entries, backfill test | Catalog keys agreed |
| 2 | `RegaliaCourt`: items, `syncLine`, suggestions; tests | 1 and the catalog methods in section 3 |
| 3 | Access: send, unsend, backstop, done, started; tests | 2 |
| 4 | `Court`, `CourtAjax`, models; remove the old path | 3 |
| 5 | Planner row, chip, autosave, heartbeat | 4 |
| 6 | Resource Planning | 5 (same file, so not in parallel) |
| 7 | Printed sheets | 5 (same file) |
| 8 | Report, award details, Recs dot, utilization, Record Court | 4, can run beside 5 to 7 |
| 9 | Merge and Legend | 3, can run beside 4 |
| 10 | Maker's work list | 3 and the player-page rebuild |

Steps 5, 6 and 7 all edit `Court_detail.tpl` and must run one after another.

## 12. Decisions made without the owner

1. Suggested pieces are pre-selected, not saved, with a one-press way to accept them all.
2. Knights, squires, men-at-arms and pages still suggest a belt. The owner named only the other three groups.
3. Old regalia becomes an unnamed "Regalia" item. Guessing a belt for an old knighthood would put an invented fact in the record.
4. "Not chosen" is separate from "Pending", so untouched lines stop counting as work nobody has taken.
5. The public court report names the piece beside the maker. The ceremony is over by then.
6. The public report credits every named maker, even on a Not Needed item, as it does today.
7. Marking done finishes one job, not every job for the same piece.
8. The merge fix for `court_award.mundane_id` is included, though the gap predates this branch.
9. Access still lasts six months from sending. It is not tied to the court date, since courts move and regalia runs late.

## 13. Not verified

- I read the code and tested the migration SQL. I did not run the test suite, the planner or any endpoint, and none of the new PHP or JavaScript exists yet.
- The local database is a copy of production of unknown age. Production's own counts may differ. Step 3 of the backfill does not depend on them.
- No local line had both Not Needed and a maker. I tested that case with an inserted row.
