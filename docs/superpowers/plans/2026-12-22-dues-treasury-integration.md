# Dues and Treasury integration: implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development. One task per agent.

**Goal:** Record, undo and check dues and their money together, from the profile or from Treasury.
**Spec:** `docs/superpowers/specs/2026-12-22-dues-treasury-integration-design.md`. Read it first; section numbers below refer to it.
**Worktree:** `/Users/averykrouse/GitHub/ORK-tobias/ORK3-tobias/.claude/worktrees/treasury-inventory`. All paths are relative to it.

## Global constraints
- Do not commit, stage, stash or switch branches unless the coordinator says so. Never touch `system/lib/ork3/class.Authorization.php`. Add no entry points under `orkui/template/default/`.
- SQL only in `system/lib/ork3/`. Controllers reach it only through `orkui/model/`.
- `.tpl` files are plain PHP. No native `alert/confirm/prompt`. Tooltips use `data-tip`. Never infer a player's pronouns in copy.
- `$DB->Clear()` before every raw `Execute`/`ExecuteChecked`/`DataSet`; `DataSet()` needs `->Next()`. Queries never return false: when an aggregate or a query that always yields a row has no row, treat it as a failure, not as "none".
- yapo drops `null` on save. Leave a nullable column out of `insertRow`, and clear one with `updateRow(..., ['col' => null])`.
- Cast ids with `(int)`; pass dates through `cleanDate`; compare enums with constants. `mysql_real_escape_string` does nothing.
- **Transaction trap:** `VerifiedWrites` has one nested flag per object. Inside your own `beginTx()`, never call a method *on `$this`* that also calls `beginTx()`. Calling another object (`Ork3::$Lib->treasury`) is fine: it joins. If a joined call returns a non-zero Status, roll back yourself and return its response.
- New library methods take `$token` first, never a parameter named `$request`, so the JSON gateway can't expose them.
- Write the listed tests first and watch them fail.

**Run tests** (from the worktree): `ENVIRONMENT=TEST ../../../vendor/bin/phpunit tests/Integration/<File>.php`. Warnings about missing `ork_test.ork_inventory_*`, `ork_dues_payment` or `ork_treasury_transfer` tables at startup are expected. Never run `phpunit.ork-db.xml.dist` or `bin/run-ork-db-checks.sh`.
**Lint:** `php -l <file>` on every PHP and `.tpl` file, `node --check <file>` on every `.js` file.

## Order and parallel work

| Wave | Tasks | Size |
|---|---|---|
| 1 | T1 migrations and fixture | S |
| 2 | T2 Treasury library · T9 player merge | M · S |
| 3 | T3 record dues · T6 kingdom transfers · T7 models and controllers | L · M · M |
| 4 | T4 undo (after T3) · T8 profile screens · T10 Treasury page hooks | M · M · M |
| 5 | T5 needs attention (after T4) · T11 Record dues dialog (after T10) · T12 Dues tab (after T10) | M · L · L |
| 6 | T13 end-to-end check | M |

Tasks in one wave share no files. T3, T4 and T5 all edit `class.DuesPayment.php` and must run in that order. T7, T8, T10, T11 and T12 code against the contracts below, so they don't wait for the library, but their live checks happen in T13.

## Contracts

### Library: `DuesPayment` (`Ork3::$Lib->duespayment`)
```php
GetPlayerContext($token, $mundane_id)
GetLedgerContext($token, $ledger_type, $ledger_id)
RecordDues($token, $data)
GetPayment($token, $dues_id)
RevokeDues($token, $data)
VoidEntry($token, $ledger_type, $ledger_id, $entry_id, $also_revoke)
RestoreEntry($token, $ledger_type, $ledger_id, $entry_id)
KeepAsIs($token, $ledger_type, $ledger_id, $dues_id)
GetAttention($token, $ledger_type, $ledger_id)
BookDues($token, $ledger_type, $ledger_id, $data)
SettleWithoutEntry($token, $ledger_type, $ledger_id, $dues_ids, $reason)
```
### Library: `TreasuryTransfer` (`Ork3::$Lib->treasurytransfer`)
```php
GetParkOwed($token, $park_id)
GetKingdomOwed($token, $kingdom_id)
ConfirmReceipt($token, $kingdom_id, $data)
```
All return `Success($detail)` or an error (`Status`, `Error`, `Detail`). `ledger_type` is `park` or `kingdom`.

### Endpoints (`Controller_DuesPaymentAjax`; JSON `{status, error, detail}`, same as `TreasuryAjax`)
| Route | Method | Calls |
|---|---|---|
| `DuesPaymentAjax/player/{mundaneId}/context` | GET | `GetPlayerContext` |
| `DuesPaymentAjax/player/{mundaneId}/record` | POST | `RecordDues`, one row, `MundaneId` taken from the route |
| `DuesPaymentAjax/player/{mundaneId}/payment` (`dues_id`) | GET | `GetPayment` |
| `DuesPaymentAjax/player/{mundaneId}/revoke` | POST | `RevokeDues` |
| `DuesPaymentAjax/handle/{type}/{id}/context` | GET | `GetLedgerContext` |
| `.../record` (`rows` = JSON string) | POST | `RecordDues` |
| `.../attention` | GET | `GetAttention` |
| `.../book`, `.../settle`, `.../keep`, `.../revoke` | POST | `BookDues`, `SettleWithoutEntry`, `KeepAsIs`, `RevokeDues` |
| `.../voidentry` (`id`, `also_revoke`), `.../restoreentry` (`id`) | POST | `VoidEntry`, `RestoreEntry` |
| `.../owed` | GET | `GetParkOwed` or `GetKingdomOwed`, by type |
| `.../confirmreceipt` | POST | `ConfirmReceipt` (kingdom only) |

`UIR` already contains `?Route=`, so append parameters with `&`.

---

### Task 1: Migrations, manifest, test fixture (S)
**Create:** `db-migrations/2026-12-22-dues-payment.sql`, `db-migrations/2026-12-22b-dues-park-index.sql`, `tests/Support/DuesTreasuryFixture.php`. **Modify:** `tools/ork-db/manifests/migration-classification.json5`.

`2026-12-22-dues-payment.sql`, CREATE statements only (tests turn these into temporary tables). Comments must be whole `--` lines with no semicolons:
```sql
CREATE TABLE `ork_dues_payment` (
  `id`                int(11)       NOT NULL AUTO_INCREMENT,
  `dues_id`           int(11)       NOT NULL,
  `entry_id`          int(11)       DEFAULT NULL,
  `refund_entry_id`   int(11)       DEFAULT NULL,
  `no_entry_reason`   enum('','free','counted','other') NOT NULL DEFAULT '',
  `kingdom_share`     decimal(12,2) NOT NULL DEFAULT 0.00,
  `accepted`          enum('','dues_only','money_only') NOT NULL DEFAULT '',
  `revoked_with_void` tinyint(1)    NOT NULL DEFAULT 0,
  `request_key`       varchar(64)   DEFAULT NULL,
  `created_by`        int(11)       NOT NULL,
  `created_at`        datetime      NOT NULL,
  `updated_at`        datetime      DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_dues` (`dues_id`),
  UNIQUE KEY `ux_entry` (`entry_id`),
  UNIQUE KEY `ux_refund` (`refund_entry_id`),
  UNIQUE KEY `ux_request` (`request_key`),
  CONSTRAINT `ck_dues_payment_outcome` CHECK ((`entry_id` IS NULL) = (`no_entry_reason` <> ''))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ork_treasury_transfer` (
  `id`               int(11)  NOT NULL AUTO_INCREMENT,
  `park_entry_id`    int(11)  NOT NULL,
  `kingdom_entry_id` int(11)  NOT NULL,
  `created_by`       int(11)  NOT NULL,
  `created_at`       datetime NOT NULL,
  `updated_at`       datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ux_park_entry` (`park_entry_id`),
  UNIQUE KEY `ux_kingdom_entry` (`kingdom_entry_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```
`2026-12-22b-dues-park-index.sql` is separate so that no test ever runs an ALTER on the real `ork_dues`:
```sql
ALTER TABLE `ork_dues` ADD INDEX IF NOT EXISTS `ix_park_created` (`park_id`, `created_on`);
```
Manifest: two entries, `{ "class": "S", "render": "full", "notes": "..." }`.

`DuesTreasuryFixture` is a trait for `TestCase` classes. How the tables must be shadowed (checked on the test server, MariaDB 12.2):
- `dues`, `park`, `kingdom`, `configuration`, `danger_audit`: `CREATE TEMPORARY TABLE tmp_shadow LIKE ork_X`, then `ALTER TABLE tmp_shadow RENAME TO ork_X`.
- `mundane` has a FULLTEXT index, which temporary tables refuse. Use `CREATE TEMPORARY TABLE tmp_shadow AS SELECT * FROM ork_mundane LIMIT 0`, `ALTER TABLE tmp_shadow ADD PRIMARY KEY (mundane_id)`, then rename.
- Treasury and link tables: load `2026-06-06-treasury`, `2026-06-07-treasury-counterparty-player` and `2026-12-22-dues-payment`, with the strip and replace code from `TreasuryLedgerTest::setUp`.
- Run every setup statement through `ExecuteChecked` and assert it, so a failed shadow can never let a test write to a real table.
- Insert seed rows under `SET SESSION sql_mode=''`, then set `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`.

Provide `setUpDues(): void`, `tearDownDues(): void` (drop every shadow, restore `$Lib` members), `sql(string): void`, `scalar(string): int` (reads column `n`), `row(string $table, string $pk, int $id): ?array`, `ok(array): array`, `refused(array): string`, `openLedger(string $type, int $id, string $date, float $amount): void`, `refuse(string $table, string $unless): void` (CHECK constraint, as in `TreasuryLedgerTest`).

Seed: kingdom 7 with `DuesPeriod` `{"Type":"month","Period":6}`, `DuesAmount` `"6"`, `KingdomDuesTake` `"1"` (configuration `type='Kingdom'`); parks 77 "Iron Keep" and 78 "Low Ford" in kingdom 7; park 88 in kingdom 8; players 501 Aldric, 502 Bera and 503 Cyn (park 77), 504 Dag (park 78), 505 Eir (park 88).
Authorization stub: token `park77` is user 1 with EDIT on park 77; `king7` is user 2 with EDIT on kingdom 7 and parks 77 and 78; `park78` is user 3; anything else is 0. After stubbing, replace `Ork3::$Lib->treasury` and `Ork3::$Lib->player` with new instances, and restore the originals on teardown. `Legend::isLegend` memoizes by player id, so use a fresh id for any Legend test.

- [ ] Write a throwaway test using the trait: seed counts are right and `AddDues` with `park77` writes one row. Run it, then delete it.
- [ ] Verify: `php -l`; `../../../vendor/bin/json5` or the manifest's existing reader parses the manifest.

### Task 2: Treasury library (M)
**Modify:** `system/lib/ork3/class.Treasury.php`, `orkui/controller/controller.Treasury.php`, `orkui/controller/controller.Inventory.php`, `tests/Integration/TreasuryLedgerTest.php`, `tests/Integration/InventoryRegisterTest.php`. **Create:** `tests/Integration/TreasuryDuesGuardTest.php`.

1. Categories: income `'park_dues' => 'Dues from parks'`; expense `'kingdom_dues' => 'Dues sent to kingdom'`, `'dues_refund' => 'Dues refund'`. Add:
```php
/** Categories that only make sense in one kind of ledger. */
private const OWNER_ONLY = array('park_dues' => 'kingdom', 'kingdom_dues' => 'park');
/** $CATEGORIES without the ones this kind of ledger can't use. */
public static function categoriesFor($owner_type): array
```
`SaveEntry` refuses an `OWNER_ONLY` category in the other ledger type: "That category isn't used in this ledger." `controller.Treasury.php` passes `Treasury::categoriesFor($owner_type)`. `controller.Inventory.php:40` passes `categoriesFor(...)['income']` for the page's owner type (see how that method names it).

2. Link lookup, `private function links($id): ?array` (null = the query failed; callers return `failTx()`):
```sql
SELECT COALESCE(p.dues_id, 0) AS dues_id, COALESCE(p.refund_entry_id = x.id, 0) AS is_refund,
  COALESCE(o.id, 0) AS live_original_id, COALESCE(r.id, 0) AS live_refund_id,
  COALESCE(t.kingdom_entry_id = x.id, 0) AS is_receipt,
  COALESCE(pe.id, 0) AS live_payment_id, COALESCE(ke.id, 0) AS live_receipt_id
FROM (SELECT {$id} AS id) x
LEFT JOIN ork_dues_payment p ON p.entry_id = x.id OR p.refund_entry_id = x.id
LEFT JOIN ork_treasury_entry o ON o.id = p.entry_id AND o.deleted_at IS NULL
LEFT JOIN ork_treasury_entry r ON r.id = p.refund_entry_id AND r.deleted_at IS NULL
LEFT JOIN ork_treasury_transfer t ON t.park_entry_id = x.id OR t.kingdom_entry_id = x.id
LEFT JOIN ork_treasury_entry pe ON pe.id = t.park_entry_id AND pe.deleted_at IS NULL
LEFT JOIN ork_treasury_entry ke ON ke.id = t.kingdom_entry_id AND ke.deleted_at IS NULL
LIMIT 1
```
(Use `DB_PREFIX`.) Cast every value to int.

3. Guards, inside the transaction, after the row is locked:

| Method | Condition | Refusal |
|---|---|---|
| `SaveEntry` edit, after the version check | `dues_id > 0` and direction, category or `counterparty_player_id` changes | "This entry is linked to a dues record, so its type, category and player can't change." |
| same | `is_receipt` and direction or category changes | "This entry is linked to a park's payment, so its type and category can't change." |
| same | not `is_receipt`, `live_receipt_id > 0`, and amount, date, direction or category changes | "The kingdom confirmed this payment, so only its description, method and reference can change." |
| `DeleteEntry` | not `is_receipt` and `live_receipt_id > 0` | "The kingdom confirmed this payment. It has to void its entry first." |
| `DeleteEntry` | not `is_refund` and `live_refund_id > 0` | "These dues were refunded. Void the refund first." |
| `RestoreEntry` | `is_refund` and `live_original_id == 0` | "The dues entry this refunded is voided. Restore that one first." |
| `RestoreEntry` | `is_receipt` and `live_payment_id == 0` | "The park voided this payment, so it can't be restored here." |

4. `GetLedger`: alias the entry table as `e`, prefix its columns and `WHERE`, and add
```sql
COALESCE(p.dues_id, 0) AS dues_id, COALESCE(d.revoked, 0) AS dues_revoked,
COALESCE(f.dues_id, 0) AS refund_of, COALESCE(r.id, 0) AS refund_id, COALESCE(ke.id, 0) AS receipt_id
...
LEFT JOIN ork_dues_payment p ON p.entry_id = e.id
LEFT JOIN ork_dues d ON d.dues_id = p.dues_id
LEFT JOIN ork_treasury_entry r ON r.id = p.refund_entry_id AND r.deleted_at IS NULL
LEFT JOIN ork_dues_payment f ON f.refund_entry_id = e.id
LEFT JOIN ork_treasury_transfer t ON t.park_entry_id = e.id
LEFT JOIN ork_treasury_entry ke ON ke.id = t.kingdom_entry_id AND ke.deleted_at IS NULL
```
Row keys: `DuesId`, `DuesRevoked` (bool), `RefundOf`, `Refunded` (bool), `Received` (bool).

5. `GetStatement`, voided list: also select `e.counterparty_player_id`. When the category is `dues` or `dues_refund` and that id is above 0, `Counterparty` is `'A player'`.

6. In both existing tests, load the new migration in `setUp` and add its two tables to `TABLES`. `TreasuryLedgerTest` reads the real, empty `ork_dues` through the join, which is fine.

- [ ] Tests first: every guard row above, allowed and refused; owner-only categories; unlinked entries behave as before; `GetLedger` flags; statement masking, with a typed-in counterparty left visible.
- [ ] Verify: `TreasuryDuesGuardTest`, `TreasuryLedgerTest`, `InventoryRegisterTest`.

### Task 3: `DuesPayment`: context and recording (L)
**Create:** `system/lib/ork3/class.DuesPayment.php`, `tests/Integration/DuesPaymentRecordTest.php`.

`class DuesPayment extends Ork3 { use VerifiedWrites; ... }`, with `require_once __DIR__ . '/verified_writes.php'` and a constructor creating `$this->link = new yapo($this->db, DB_PREFIX . 'dues_payment')`. Use `insertRow($this->link, 'dues_payment', ...)`, and `updateRow`/`readRowFrom` for link rows. They select by `id`, so read `ork_dues` with your own query on `dues_id`. `cleanDate` is private to Treasury; copy it.

Private helpers, reused by T4 and T5:
```php
private function actor($token): int                                   // 0 = not logged in
private function mayEdit($uid, $ledger_type, $ledger_id): bool        // AUTH_EDIT
private function opening($ledger_type, $ledger_id): ?string           // Y-m-d, null = not in use
private function duesConfig($kingdom_id): array                       // Type 'month'|'week', Period int, Amount ?float, Take float
private function duesRow($dues_id, $lock = false): ?array
private function linkFor($dues_id, $lock = false): ?array
private function entryRow($entry_id, $lock = false): ?array
private function share($ledger_type, $amount, $months, $life, $cfg): float
private function describe($life, $months, $type, $until): string      // 'Dues, 6 months through Jun 22, 2027' | 'Lifetime dues'
```
`duesConfig` uses `Common::get_configs`. Values may be numeric strings. Period missing or below 1 becomes 6; any Type except `week` becomes `month`; Amount missing, non-numeric or not above 0 becomes null; Take missing or negative becomes 0. `share` is 0 for a kingdom ledger or lifetime dues, otherwise `min($amount, round($take * $months / $period, 2))`.

**`GetPlayerContext`**: requires EDIT on the player's park. Detail: `Persona, ParkId, KingdomId, PeriodType, Period, DuesAmount, KingdomTake, DuesUntil, DuesForLife` (from `Player::GetDuesStanding`), and `Ledgers`: `[{Type, Id, Name, OpeningDate}]`, holding only ledgers the actor can edit that are in use, park first.

**`GetLedgerContext`**: requires EDIT on the ledger. Detail: `InUse, OpeningDate, KingdomId, PeriodType, Period, DuesAmount, KingdomTake`.

**`RecordDues($token, $data)`**
```
$data = [LedgerType ''|park|kingdom, LedgerId, RequestKey, Confirm, Rows => [
  [MundaneId, DuesFrom, Months, DuesForLife 0|1, Payment ''|received|none,
   Amount, PaidOn, Method, ReferenceNo, LinkEntryId]]]
```
1. Not logged in: `NoAuthorization()`. Rows: 1 to 50, no player twice. `RequestKey` must match `/^[A-Za-z0-9-]{8,48}$/`.
2. With a ledger: require `mayEdit` ("You can't record money in that treasury.") and an opening ("That treasury has no opening balance yet."). `LedgerType ''` ignores all payment fields and writes no link rows.
3. Repeat check: read links whose `request_key` is `"$RequestKey:$i"` for each row. All present: return the recorded result with `Repeated => true`. Some present: `InvalidParameter('This form was already used. Reload the page and try again.')`.
4. Validate every row and collect errors by index. Return `InvalidParameter(['Rows' => [i => message]], firstMessage)`.
   - Player exists, has a park, and is not a Legend (`Legend::REFUSED`); the actor has EDIT on that park.
   - Park ledger: the player's park is `LedgerId`. Kingdom ledger: the player's kingdom is `LedgerId`. Otherwise: "{Persona} belongs to another park, so their dues can't be recorded here."
   - `DuesFrom` is a clean date. `Months` is 1 to 520 unless lifetime.
   - `received`: `PaidOn` clean and not after today. If `PaidOn` is before the opening, the row becomes "no entry, reason `counted`" and skips the rest. Otherwise `Amount` numeric, above 0, at most 9999999999.99; `Method` in `Treasury::$METHODS`. With `LinkEntryId`, amount and method come from the entry.
5. Duplicate check, skipped for rows with `LinkEntryId` where it concerns entries. Collect:
   - `entry_exists`: a live, unlinked credit entry in this ledger, category `dues`, same `counterparty_player_id`, dated within 14 days of `PaidOn`, on or after the opening.
   - `dues_exist`: a non-revoked `ork_dues` row for the player with the same `dues_from` and `created_on` today. This applies without a ledger too.
   Build `ConfirmKey = sha1(json_encode($found))`. If anything was found and `Confirm` differs, return `InvalidParameter(['NeedsConfirm' => true, 'ConfirmKey' => ..., 'Items' => [{Row, Kind, MundaneId, Persona, EntryId, Amount, Date}]], 'Some of these may already be recorded.')`.
6. `beginTx()`. For each row:
   - `SELECT COALESCE(MAX(dues_id), 0) AS n FROM ork_dues`.
   - Call `Ork3::$Lib->player->AddDues(['Token','MundaneId','DuesFrom','Months','DuesPeriodType' => config type,'DuesForLife'])`. **Always send `Months`** (use Period for lifetime): without it, a lifetime insert fails in strict mode.
   - `AddDues` answers Success with Detail `"0"` when the insert failed. Accept only `(int)Detail > n` with a re-read row matching player, `dues_from`, `dues_for_life`, `created_by` and `revoked = 0`. Otherwise roll back: "The dues could not be saved. Nothing was recorded."
   - No ledger: next row. `none`: link with `no_entry_reason='free'`. Before the opening: `'counted'`.
   - `LinkEntryId`: lock the entry; it must be in this ledger, live, credit, `dues`, for this player, and unlinked. Otherwise "That entry can't be linked to these dues."
   - Otherwise `Ork3::$Lib->treasury->SaveEntry($token, [...])`: credit, `dues`, `entry_date => PaidOn`, `description => describe(...)`, `counterparty => Persona`, `counterparty_player_id`, `reference_no`.
   - Insert the link with share, `request_key`, `created_by`, `created_at`.
   - Any non-zero Status: `rollbackTx()` and return `InvalidParameter(['Rows' => [i => message]], message)`, or the original response if it is `NoAuthorization`.
7. `commitTx()`, else `failTx()`. Detail: `Recorded => [{DuesId, EntryId, MundaneId, Persona, DuesUntil, KingdomShare, Reason}]`, `Repeated => false`.

- [ ] Tests first: one row saves dues, entry and link with a share of 1.00 for 6 months and 2.00 for 12; share is capped by the amount; 0 for lifetime and for a kingdom ledger; lifetime saves in strict mode; free; before the opening; no ledger leaves the link table empty; the dues row equals one written by `AddDues` directly; repeat key adds nothing; both duplicate kinds ask, and the right `Confirm` passes; `LinkEntryId` happy path, wrong player and already linked; a player of another park; `park77` refused on the kingdom ledger; a bad third row saves nothing; with `refuse()` on `dues`, then on `dues_payment`, then on `treasury_entry`, nothing is left in any table.
- [ ] Verify: this file plus `tests/Unit/JsonServerExposureTest.php` and `tests/Unit/TokenGatedCallSiteTest.php`.

### Task 4: `DuesPayment`: undo (M, after T3)
**Modify:** `system/lib/ork3/class.DuesPayment.php`. **Create:** `tests/Integration/DuesPaymentUndoTest.php`.

**`GetPayment($token, $dues_id)`**: requires EDIT on the player's current park, or on the entry's ledger. Detail: `MundaneId, Linked, EntryId, Amount, EntryDate, Method, Voided, Refunded, LedgerType, LedgerId, LedgerName, CanEditLedger, DuesRevoked`. Without `CanEditLedger`, omit Amount, EntryDate and Method.

**`RevokeDues($token, $data)`** with `DuesId, Money ''|void|refund|keep, RefundDate, RefundMethod`. One transaction, `duesRow` and link locked:
1. If the dues are not revoked, call `Ork3::$Lib->player->RevokeDues(['Token','DuesId'])`, pass its error through, and re-read to confirm `revoked = 1`. If they already are (from Needs attention), do only the money step, and require ledger authority. If there is nothing to do, "These dues are already revoked."
2. If the link has a live entry and no live refund:
   - `void`: needs ledger authority. `Treasury->DeleteEntry`. Set `revoked_with_void = 1` only if step 1 revoked the dues in this call.
   - `refund`: needs ledger authority. `Treasury->SaveEntry` in the same ledger: debit, `dues_refund`, the entry's amount, counterparty and player, description "Dues refund", `RefundDate`, `RefundMethod`. Store `refund_entry_id`. If `refund_entry_id` is already set but voided: "An earlier refund was voided. Restore it in the ledger instead."
   - `keep`: with ledger authority set `accepted = 'money_only'`. Without it, change nothing, so the ledger's officers see it.
   - `''`: change nothing. It shows under Needs attention.
   Missing authority for `void` or `refund` refuses the whole call: "You can't change that treasury. Choose to leave the money as it is."
3. No live entry: ignore `Money`.
Detail: `DuesId, EntryId, RefundEntryId, Money`.

**`VoidEntry`**: the entry must belong to the ledger and be a dues link's `entry_id`; otherwise "This entry isn't linked to dues." Share a private `revokeInTx()` with `RevokeDues`; don't call the public method. `also_revoke` acts as `Money = void`. Otherwise `Treasury->DeleteEntry` and `accepted = 'dues_only'`.

**`RestoreEntry`**: `Treasury->RestoreEntry`; then, if the dues are revoked, `revoked_with_void = 1`, the actor has EDIT on the player's current park and `!Legend::blocksEdit($uid, $mundane_id)`:
```sql
UPDATE ork_dues SET revoked = 0, revoked_on = NULL, revoked_by = NULL WHERE dues_id = :id
```
Re-read to verify, and record it with `Ork3::$Lib->dangeraudit->audit('DuesPayment::RestoreEntry', [...], 'Player', $mundane_id, $before, $after)` (no token in the parameters). Always reset `accepted = ''` and `revoked_with_void = 0`. Detail: `DuesRestored` bool.

**`KeepAsIs`**: requires ledger EDIT. Sets `accepted` to `dues_only` (entry voided, dues active) or `money_only` (dues revoked, entry live). Otherwise "There is nothing to settle here."

- [ ] Tests first: each money choice, and its effect on both tables and the balance; refund leaves the original entry and nets to zero; a player moved to park 78: `park78` can revoke with `keep`, is refused `void`, and nothing changed after the refusal; `VoidEntry` both ways; restore undoes a paired revoke but not a separate one; restore by someone without player authority restores money only; entry void refused after a refund; every method refused for the wrong token; `refuse()` on `dues_payment` rolls both sides back.
- [ ] Verify: this file and `DuesPaymentRecordTest`.

### Task 5: `DuesPayment`: needs attention (M, after T4)
**Modify:** `system/lib/ork3/class.DuesPayment.php`. **Create:** `tests/Integration/DuesPaymentAttentionTest.php`.

**`GetAttention`**: requires ledger EDIT. Not in use: `InUse => false, Items => []`. `$O` is the opening date, `$W` is `e.owner_type='..' AND e.owner_id=..`.

`dues_unbooked`, park ledgers only:
```sql
SELECT d.dues_id, d.mundane_id, d.kingdom_id, d.created_on, d.dues_from, d.dues_until, d.dues_for_life, d.terms, m.persona,
 (SELECT MIN(e.id) FROM ork_treasury_entry e LEFT JOIN ork_dues_payment q ON q.entry_id = e.id
   WHERE $W AND e.deleted_at IS NULL AND e.direction = 'credit' AND e.category = 'dues'
   AND e.counterparty_player_id = d.mundane_id AND q.id IS NULL
   AND e.entry_date >= '$O' AND ABS(DATEDIFF(e.entry_date, d.created_on)) <= 14) AS match_entry_id
FROM ork_dues d JOIN ork_mundane m ON m.mundane_id = d.mundane_id
LEFT JOIN ork_dues_payment p ON p.dues_id = d.dues_id
WHERE d.park_id = {id} AND d.revoked = 0 AND d.created_on >= '$O' AND d.dues_from >= '$O' AND p.id IS NULL
ORDER BY d.created_on DESC, d.dues_id DESC LIMIT 500
```
`entry_voided` and `dues_revoked`:
```sql
SELECT p.dues_id, e.id AS entry_id, e.amount, e.entry_date, d.mundane_id, m.persona, d.dues_from, d.dues_until, d.dues_for_life,
 (e.deleted_at IS NOT NULL) AS voided
FROM ork_dues_payment p JOIN ork_treasury_entry e ON e.id = p.entry_id JOIN ork_dues d ON d.dues_id = p.dues_id
LEFT JOIN ork_mundane m ON m.mundane_id = d.mundane_id
LEFT JOIN ork_treasury_entry r ON r.id = p.refund_entry_id AND r.deleted_at IS NULL
WHERE $W AND e.entry_date >= '$O' AND (
 (e.deleted_at IS NOT NULL AND d.revoked = 0 AND p.accepted <> 'dues_only')
 OR (e.deleted_at IS NULL AND d.revoked = 1 AND r.id IS NULL AND p.accepted <> 'money_only'))
```
`entry_no_dues`:
```sql
SELECT e.id AS entry_id, e.amount, e.entry_date, e.counterparty_player_id AS mundane_id, m.persona
FROM ork_treasury_entry e LEFT JOIN ork_mundane m ON m.mundane_id = e.counterparty_player_id
LEFT JOIN ork_dues_payment p ON p.entry_id = e.id
WHERE $W AND e.entry_date >= '$O' AND e.deleted_at IS NULL AND e.direction = 'credit' AND e.category = 'dues'
AND e.counterparty_player_id > 0 AND p.id IS NULL
```
Drop an `entry_no_dues` item whose entry is some row's `match_entry_id`. If two dues rows match the same entry, keep the match on the first only. Item keys: `Kind, DuesId, EntryId, MatchEntryId, MundaneId, Persona, DuesFrom, DuesUntil, Lifetime, RecordedOn, Amount, EntryDate, SuggestedAmount`. `SuggestedAmount` is null for lifetime. For the rest, `terms` is ambiguous (months from the profile, periods from mORK), so work out months from `dues_from` to `dues_until`; with weekly periods use weeks. Detail: `InUse, Items, Count, Truncated` (true at 500).

**`BookDues`** with `DuesId, Amount, PaidOn, Method, ReferenceNo, LinkEntryId`: ledger EDIT; the dues row, locked, is this park's, not revoked and has no link; `PaidOn` is on or after the opening and not in the future. Extract T3's step 6 from `LinkEntryId` onward into a private `attachMoney()` and use it in both. Detail: `DuesId, EntryId`.

**`SettleWithoutEntry`**: 1 to 500 ids, reason `free|counted|other`; the same row checks; all in one transaction. Rows that already have a link are skipped. Detail: `Settled`, `Skipped`.

- [ ] Tests first: each kind appears and disappears after each of its fixes; dues created before the opening, or starting before it, are absent; a matched entry is not listed twice; dues made by a direct `AddDues` and revoked by a direct `RevokeDues` appear; booking the same dues twice is refused; bulk settle is atomic; a kingdom ledger never lists `dues_unbooked`; suggested amount from both `terms` styles.
- [ ] Verify: all three `DuesPayment*` files.

### Task 6: `TreasuryTransfer` (M, parallel with T3)
**Create:** `system/lib/ork3/class.TreasuryTransfer.php` (`use VerifiedWrites`), `tests/Integration/TreasuryTransferTest.php`. In tests, insert `ork_dues_payment` rows with SQL; don't depend on `DuesPayment`.

Owed, for one park (`k.park_id = N`) or a kingdom (`k.kingdom_id = N`). The inner join leaves out parks that don't use Treasury:
```sql
SELECT k.park_id, k.name,
 (SELECT COALESCE(SUM(p.kingdom_share), 0) FROM ork_dues_payment p
   JOIN ork_treasury_entry e ON e.id = p.entry_id
   LEFT JOIN ork_treasury_entry r ON r.id = p.refund_entry_id AND r.deleted_at IS NULL
   WHERE e.owner_type = 'park' AND e.owner_id = k.park_id AND e.deleted_at IS NULL AND r.id IS NULL
   AND e.entry_date >= o.as_of_date) AS share,
 (SELECT COALESCE(SUM(e.amount), 0) FROM ork_treasury_entry e
   WHERE e.owner_type = 'park' AND e.owner_id = k.park_id AND e.deleted_at IS NULL
   AND e.direction = 'debit' AND e.category = 'kingdom_dues' AND e.entry_date >= o.as_of_date) AS sent
FROM ork_park k JOIN ork_treasury_reconciliation o ON o.owner_type = 'park' AND o.owner_id = k.park_id
 AND o.is_opening = 1 AND o.deleted_at IS NULL
WHERE ... ORDER BY k.name
```
Payments:
```sql
SELECT e.id AS entry_id, e.owner_id AS park_id, k.name AS park_name, e.entry_date, e.amount, e.payment_method, e.reference_no,
 ke.id AS kingdom_entry_id, ke.amount AS received_amount, ke.entry_date AS received_on
FROM ork_treasury_entry e JOIN ork_park k ON k.park_id = e.owner_id
JOIN ork_treasury_reconciliation o ON o.owner_type = 'park' AND o.owner_id = e.owner_id AND o.is_opening = 1 AND o.deleted_at IS NULL
LEFT JOIN ork_treasury_transfer t ON t.park_entry_id = e.id
LEFT JOIN ork_treasury_entry ke ON ke.id = t.kingdom_entry_id AND ke.deleted_at IS NULL
WHERE e.owner_type = 'park' AND {scope} AND e.deleted_at IS NULL AND e.direction = 'debit'
AND e.category = 'kingdom_dues' AND e.entry_date >= o.as_of_date
ORDER BY e.entry_date DESC, e.id DESC
```
- **`GetParkOwed`** (park EDIT): `InUse, KingdomId, KingdomName, KingdomInUse, KingdomTake, Period, PeriodType, Share, Sent, Owed, Payments`. `Owed = round(Share - Sent, 2)`.
- **`GetKingdomOwed`** (kingdom EDIT): `InUse` (kingdom has an opening), `Parks: [{ParkId, Name, Share, Sent, Owed}]`, `Payments`.
- Payment keys: `EntryId, ParkId, ParkName, Date, Amount, Method, MethodLabel, ReferenceNo, State 'waiting'|'received', ReceivedAmount, ReceivedOn`.
- **`ConfirmReceipt`** with `EntryId, Amount, ReceivedOn, Method, ReferenceNo` (kingdom EDIT and an opening). In one transaction: lock the park entry (live, debit, `kingdom_dues`, its park in this kingdom, else "That payment was not found."); lock its transfer row.
  - Receipt live: "This payment was already confirmed."
  - No transfer row: `Treasury->SaveEntry` (kingdom, credit, `park_dues`, description "Dues from {park name}", counterparty the park name), then insert the transfer.
  - Receipt voided: if its `entry_date` is on or after the kingdom's opening, `Treasury->RestoreEntry`, `GetEntry` for `version`, then `SaveEntry` as an edit with the new values and `expected_version`. Otherwise it can never be restored, so save a new entry and update `kingdom_entry_id`.
  Detail: `EntryId` (kingdom's), `Difference` (received minus sent).

- [ ] Tests first: owed sums; partial, exact and over-payment; refunded and voided dues drop out; entries before the opening don't count; a hand-entered "Dues sent to kingdom" counts and is listed; confirm with a different amount; confirm twice; kingdom voids, state is waiting, confirm again reuses the entry and the balance counts it once; park can't void after confirmation; another kingdom's park refused; `park77` refused.
- [ ] Verify: this file and `TreasuryDuesGuardTest`.

### Task 7: Models and controller (M, parallel with T3 and T6)
**Create:** `orkui/model/model.DuesPayment.php`, `orkui/model/model.TreasuryTransfer.php`, `orkui/controller/controller.DuesPaymentAjax.php`.
- Models are thin wrappers over `new APIModel('DuesPayment')` and `new APIModel('TreasuryTransfer')`, with snake_case names, `$token` first, like `model.Treasury.php`.
- The controller has `player($p)` and `handle($p)`; split `$p` on `/` as `TreasuryAjax::handle` does. JSON header, "Not logged in" status 5, id checks, and an `out()` matching `TreasuryAjax::out`.
- Writes require `$_SERVER['REQUEST_METHOD'] === 'POST'`; otherwise status 4, "Use POST".
- `rows` is a JSON string: decode it, require a list of at most 50 arrays, and copy only the known keys, as scalars. Post fields are snake_case (`dues_from`, `paid_on`, `link_entry_id`, `request_key`, `confirm`, `ledger_type`, `ledger_id`); map them to the library keys here. `settle` takes `dues_ids` as a comma list.
- `player/.../revoke`: load the payment with `get_payment` first and refuse if its `MundaneId` is not the player in the route.
- [ ] Verify: `php -l`; `TokenGatedCallSiteTest`; no SQL and no `Ork3::$Lib` in these files.

### Task 8: Player profile (M)
**Modify:** `orkui/template/revised-frontend/Playernew_index.tpl` (dues modal, about lines 3264-3315, plus a new revoke overlay), `orkui/template/revised-frontend/script/revised.js` (Add Dues block at about line 2228, revoke block at about line 14538).

**Add Dues.** On open, fetch `player/{id}/context`. While it loads, keep Save disabled. If it fails, show the error and don't save.
- `Ledgers` empty: no payment fields; post without a ledger.
- Otherwise show "Payment": `Payment received` / `No payment (free dues)`; Amount (`inputmode="decimal"`), Method, Paid on (default today, max today), Reference #, and "Paid to" only with two ledgers (park first). Suggested amount is `DuesAmount * months / Period`; it follows the months field until the officer edits it. With no suggestion, preselect No payment. Lifetime clears the suggestion.
- Under Amount, for a park ledger: "$1.00 of this is owed to the kingdom ($1.00 for every 6 months, from the kingdom's settings)." Hidden when 0.
- Paid on before the ledger's `OpeningDate`: hide amount and method and say "This is before the treasury's opening balance on {date}, so it won't be added there."
- The "Date Paid" label becomes "Dues start" when payment fields show. If dues already run past today, offer a button: "Start from {date}".
- Post to `player/{id}/record` with a `request_key` made when the modal opens (`crypto.randomUUID`, with a random fallback). Reload only on status 0; otherwise show the error and re-enable Save. On `NeedsConfirm`, list the items in the modal with "Use that entry" (sets `link_entry_id`) and "Record anyway" (sends `confirm`).

**Revoke.** Fetch `payment` first. No live entry: `pnConfirm` as today. Live entry and `CanEditLedger`: the new overlay with radios "It was recorded by mistake: void the {amount} entry", "The money was refunded: add a refund" (then date and method) and "Keep the money as it is". Without `CanEditLedger`: `pnConfirm` with "The {ledger name} treasury keeps the payment. Its officers will see that these dues were revoked.", posting `keep`. Remove the native `alert` in this block. Clear `pnDuesCache` after a change.

The `pn-` overlays need dark styles for every new control, 44px touch targets, and no horizontal scroll at 320px.
- [ ] Verify: `php -l`, `node --check`.

### Task 9: Player merge keeps names on money (S, parallel with T2)
**Modify:** `system/lib/ork3/class.Player.php` (`MergePlayer`, beside the `dues` update at about line 2822). **Create:** `tests/Integration/PlayerMergeTreasuryTest.php`.
Add updates, with `(int)` ids, for `treasury_entry.counterparty_player_id` and `inventory_item.held_by_player_id`. `ork_test` lacks these tables, and a failed query here only logs a warning, so existing merge tests keep passing.
- [ ] Test: follow `PlayerMergeReconciliationTest`, with temporary copies of the two tables; both columns follow the survivor.
- [ ] Verify: this file and `PlayerMergeReconciliationTest`.

### Task 10: Treasury page hooks (M)
**Modify:** `orkui/template/revised-frontend/Treasury_index.tpl`. **Create** empty: `orkui/template/revised-frontend/Treasury_dues.tpl`, `orkui/template/revised-frontend/script/treasury-dues-form.js`, `orkui/template/revised-frontend/script/treasury-dues-tab.js` (T11 and T12 fill them).
1. A third tab, `tr-tab-dues` / `tr-panel-dues`, labelled "Dues" with a count badge `#tr-dues-count` (hidden at 0). Include the partial with `include __DIR__ . '/Treasury_dues.tpl'`. Load both scripts after the page script with `?v=filemtime`.
2. Extract the player search in the entry dialog into `bindPlayerSearch(input, results, {url: fn(term), onPick: fn({id, name}), onClear: fn})` with no behaviour change, and scope the `.kn-ac-*` styles to `.rp-modal-overlay` instead of `#tr-entry-overlay`.
3. Expose, at the end of the IIFE:
```js
window.TrPage = { cfg, $id, getJson, postForm, request, toast, refreshAll, showState, datePicker, setDate, formErrors,
  bindPlayerSearch, labelCells, DT_BASE, DT_LANG, openAdd /* (opener, prefill) */, openEdit,
  onRefresh: function (fn) {}, onTab: function (panelId, fn) {} };
document.dispatchEvent(new CustomEvent('tr:ready'));
```
   `refreshAll` runs the `onRefresh` callbacks. `cfg.duesAjax` is `UIR . 'DuesPaymentAjax/handle/' . $owner_type . '/' . $owner_id . '/'`. `openAdd` accepts a prefill in `fillForm`'s shape.
4. More menu: "Record dues", which dispatches `tr:record-dues` on `document` with `{opener, rows: []}`; disabled with a tip while no opening balance is set.
5. Add entry: when adding with category `dues`, show under the select "Recording a player's dues? Use Record dues so their dues are updated too." with a button that closes the dialog and dispatches the event.
6. Ledger rows: badge "Dues" (`DuesId`), "Refund" (`RefundOf`), "Refunded", "Received by kingdom" (`Received`).
7. Editing a linked row (`DuesId` or `RefundOf`): type, category and player are disabled, with a note giving the reason. Still submit their values.
8. Void with `DuesId` and dues not revoked: `RpModal.confirm` whose body has two radios, "Void it and revoke the dues" (checked) and "Void it, keep the dues". `RpModal.confirm` removes its DOM **before** `onConfirm`, so track the choice with a `change` listener. Post `voidentry` to `duesAjax`. Undo and Restore on a row with `DuesId` post `restoreentry` there; when `DuesRestored` is false and the dues are revoked, the toast adds "The dues are still revoked."
9. Help drawer: entries for Record dues, Needs attention, and Dues sent to kingdom.
- [ ] Verify: `php -l`; `TreasuryLedgerTest`.

### Task 11: Record dues dialog (L, after T10)
**Modify:** `orkui/template/revised-frontend/script/treasury-dues-form.js` only. Build the dialog's markup in JS and attach it with `RpModal.attach(..., {backdrop: false, guardDirty: true})`.
- Listens for `tr:record-dues`, with `detail {opener, rows: [{MundaneId, Persona, LinkEntryId, Amount, PaidOn, Method}]}`. Loads the ledger `context` on first open.
- Shared fields: Paid on (min opening date, max today), Payment (received / no payment), Method, period count labelled Months or Weeks, Lifetime.
- Player search. Park ledger: `ParkAjax/park/{id}/playersearch&scope=own&include_inactive=1&q=`. Kingdom ledger: `KingdomAjax/playersearch/{kingdomId}&scope=own&include_inactive=1&q=`. No results: "No players found here. For someone from another park, use Add entry and type their name."
- Picking a player adds a row: persona, current dues (from `DuesPaymentAjax/player/{id}/context`), start date (Paid on by default; "Start from {date}" when dues run later), amount (suggested until edited), remove. A player can't be added twice. Limit 50.
- A running total: "4 players, $24.00". For a park ledger: "$4.00 owed to the kingdom."
- Save posts `rows` JSON with one `request_key` per open dialog. Make a new key only after success or when a refused save is edited. Row errors show on their row, and the first one gets focus. `NeedsConfirm` items show on their row with "Use that entry" and "Record anyway"; send `confirm` once every item is answered.
- On success: close, toast "Recorded dues for 4 players.", `TrPage.refreshAll(true)`.
- Phones: rows become cards, fields use 16px text and 44px targets, and the footer stays reachable with the keyboard open. Follow the existing segment rules so nothing crosses a fold.
- [ ] Verify: `node --check`.

### Task 12: Dues tab (L, after T10, parallel with T11)
**Modify:** `orkui/template/revised-frontend/Treasury_dues.tpl`, `orkui/template/revised-frontend/script/treasury-dues-tab.js` only.
- Load `attention` at start for the tab count, and `owed` when the tab is first shown; reload both from `onRefresh`. Use `showState` for loading, empty and error states, with "Try again".
- No opening balance: one message, "Set an opening balance to track dues here."
- **Park:** "Owed to {kingdom}: $X", or "Ahead by $X", or "Nothing owed", with a note on the rate and where it comes from, and "Record payment to kingdom", which calls `openAdd` with `{direction:'debit', category:'kingdom_dues', amount: Owed > 0 ? Owed : '', entry_date: today, description:'Dues sent to kingdom', counterparty: KingdomName}`. Payments table: Date, Amount, Method, Status (Waiting, or Received with the amount when it differs). If `KingdomInUse` is false: "The kingdom doesn't use Treasury yet, so payments can't be confirmed."
- **Kingdom:** Waiting for confirmation: Park, Date, Amount, Method, and a Confirm button that opens a small dialog with amount, date received, method and reference prefilled. Parks table: Park, Kingdom share, Sent, Owed. Say that it covers only parks using Treasury.
- **Needs attention** (DataTable): Player, What's wrong, Dues, Amount, Actions, using the wording and fixes in spec 3.6. `dues_unbooked` rows have checkboxes and a bulk "Mark as" menu (Free dues, Already counted, Other). "Add entry" opens a small dialog (amount, paid on, method, reference) posting `book`; with `MatchEntryId`, the first action is "Link entry of {date}". `entry_no_dues`: "Record the dues" dispatches `tr:record-dues` with `LinkEntryId`.
- Tables use `rp-record-table rp-cards-m`, `DT_BASE` and bare class names in `columnDefs`. Every player or park name is escaped.
- [ ] Verify: `php -l`, `node --check`.

### Task 13: End-to-end check (M)
1. Run: `TreasuryLedgerTest TreasuryDuesGuardTest InventoryRegisterTest DuesPaymentRecordTest DuesPaymentUndoTest DuesPaymentAttentionTest TreasuryTransferTest PlayerMergeTreasuryTest PlayerMergeReconciliationTest LegendParticipationTest LegendEditAuthorityTest PlayerDuesStandingTest`, one file per command, then `tests/Unit`.
2. Apply both migrations to the local app database this worktree uses. This branch's code needs the tables before Treasury pages load. Confirm `ork_dues` is InnoDB there: `SHOW TABLE STATUS LIKE 'ork_dues'`. If it is MyISAM, transactions don't cover it: stop and report.
3. In the browser, with a dedicated test account (never the user's own session):
   - Profile: record paid, free and lifetime dues; before the opening; a refused save shows its error; revoke each way.
   - Treasury park: record three players at once; click Save twice quickly and see one set; void, undo, restore; link a hand-entered entry; clear every kind in Needs attention.
   - Payment to the kingdom: record, confirm with a different amount, void on the kingdom side, confirm again.
   - A park without an opening balance: the profile modal has no payment fields.
   - The Dues Paid report lists the same people before and after voiding with "keep the dues".
4. Light and dark, at 320, 390, 768 and 1280px and a two-segment fold; keyboard only; no console errors.
5. Confirm `JsonServer::IsExposed` is false for every public method of `DuesPayment` and `TreasuryTransfer`.
6. Report what was not checked.

## Release notes for the coordinator
- **Migrations go out before the code**: Treasury's ledger query joins the new tables. No columns are added to existing tables, so no php-fpm reload is needed.
- Before release, check the kingdom settings on production (read only):
```sql
SELECT k.name, c.`key`, c.value FROM ork_configuration c JOIN ork_kingdom k ON k.kingdom_id = c.id
WHERE c.type = 'Kingdom' AND c.`key` IN ('DuesAmount','KingdomDuesTake','DuesPeriod') AND k.active = 'Active' ORDER BY k.name, c.`key`;
```
- T1-T5 and T7-T11 deliver dues and money in one ledger. With them, T12 can ship its Needs attention part alone; T6 and T12's kingdom payment parts can follow later.
