# Dues and Treasury integration: design

Date: 2026-12-22. Branch: `feature/treasury-inventory-manager` (PR #520, Treasury unreleased).
Plan: `docs/superpowers/plans/2026-12-22-dues-treasury-integration.md`.

## 1. Outcome

- An officer records dues once, from the player profile or from Treasury. The player's dues and the money entry are saved together or not at all.
- Undoing either side asks what should happen to the other.
- Anything that still gets out of step is listed in one place in Treasury, with a fix beside it.
- Parks see what they owe the kingdom. The kingdom confirms what it received.
- An org without a Treasury opening balance keeps today's dues process.

`ork_dues` stays the only source for "is this player dues paid". `ork_treasury_entry` stays the only source for money. A small link table joins them. No dues report reads Treasury, and no balance reads `ork_dues`.

## 2. What the code does today (verified)

| Fact | Where |
|---|---|
| `Player::AddDues` is the only production code that inserts `ork_dues` rows. `Player::RevokeDues` is the only code that revokes them. A player merge changes `mundane_id`. | `class.Player.php:4455`, `:4585`, `:2822` |
| Dues entry points: the profile Add Dues modal and the older `Admin/player/{id}` page (both post `Admin/player/{id}/adddues`), `UpdatePlayer` with `DuesDate` (mORK), and `Player/AddDues` on the JSON gateway. Park and kingdom pages only link to dues reports. The import scripts set dues config, not dues rows. | `controller.Admin.php:1295`, `class.Player.php:3369` |
| The profile modal treats any HTTP 200 as saved, so a refused save looks like success. | `revised.js:2345` |
| `AddDues` returns `Success` with Detail `"0"` when the insert fails. In strict SQL mode this happens for a lifetime record sent without `Months` or `Terms`; the profile modal omits `Months` for lifetime dues. | reproduced against `ork_test` |
| `AddDues` stamps the row with the player's own park and requires EDIT on that park. Park Treasury requires EDIT on the same park. Kingdom EDIT covers its parks. | `HasAuthority` |
| `RevokeDues` checks the player's **current** park, which may not be the park that took the money. | `class.Player.php:4594` |
| `ork_dues` holds no amount or payment method. | `db-migrations/2021-04-14-add-dues-table` |
| `UpdatePlayer` with `DuesDate` also writes the legacy split ledger. `RemoveLastDuesPaid` and `DuesPaidToPark` never touch `ork_dues`. | `class.Treasury.php:1021`, `:1051` |
| The JSON gateway exposes only whitelisted classes, and in them only public methods whose first parameter is named `$request` (plus a short fixed list). Treasury's `$token`-first methods are not reachable. | `class.JsonServer.php:320` |
| `VerifiedWrites` keeps one "nested" flag per object. If a method opens a transaction and then calls a method **on the same object** that also opens one, the outer commit is skipped. Calls to a different object join correctly. | `verified_writes.php` |
| `AddDues` and `SaveEntry` run correctly inside one outer transaction, and a rollback removes the dues row, the entry and the audit row. | reproduced against `ork_test` |

## 3. Decisions

### 3.1 One ledger entry, in the ledger that took the money
- Default: one **Money in / Dues** entry for the full amount in the player's **park** ledger. That is what the cash box holds, so reconciling still works.
- If the actor also has kingdom authority and the kingdom uses Treasury, "Paid to" offers the kingdom ledger. The entry then goes there instead, never to both.
- Nothing is posted to the kingdom ledger when a park takes dues, because the kingdom has not received anything yet.

### 3.2 The kingdom share is a running amount owed, settled by payments the kingdom confirms
- Each park-ledger dues payment stores a snapshot of the kingdom share, `KingdomDuesTake x (months paid / DuesPeriod)`, capped at the amount paid. Later config changes don't rewrite it.
- **Owed = shares on live, unrefunded dues entries - live "Dues sent to kingdom" entries**, counted from the park's opening date. It can go negative, shown as "ahead by $X".
- The park records a payment as an ordinary Money out entry with the new category **Dues sent to kingdom**, prefilled with the amount owed. Any amount is allowed.
- Every such entry appears on the kingdom's Treasury as "Waiting for you to confirm". Confirming creates a **Dues from parks** entry in the kingdom ledger, with the amount actually received, and links the two.
- State is derived from the entries. If the kingdom voids its entry, the payment is waiting again.

Rejected: automatic paired transfer entries (each side would write the other's ledger, and the kingdom would show money it doesn't have), and settling dues row by row (partial payments, voids and late corrections make it fragile).

### 3.3 The link is its own table
`ork_dues_payment`, one row per dues record that has been dealt with: `dues_id` (unique), `entry_id` (unique, null when there was no entry), `refund_entry_id`, `no_entry_reason`, `kingdom_share`, `accepted`, `revoked_with_void`, `request_key` (unique). `ork_treasury_transfer` links a park payment to the kingdom's receipt.

Rejected: columns on `ork_dues` (a live table read by many reports, and `GetDues` is readable without a login), or an inventory-style id on the entry (dues need the share, refund and "no payment" facts too).

### 3.4 One orchestrator
A new class, `DuesPayment`, owns every two-sided action. It calls `Player::AddDues`, `Player::RevokeDues` and `Treasury::SaveEntry` with the officer's own token inside one transaction, so each side keeps its own checks and audit. It never writes on behalf of someone who lacks authority on that side. It is not on the gateway whitelist.

`AddDues` and `RevokeDues` keep their behaviour. mORK, the gateway and the older admin page keep working, and what they create appears under Needs attention (3.6).

### 3.5 What propagates

| Action | Result |
|---|---|
| Record dues, Treasury in use | Dues row + entry + link, in one transaction |
| Record dues, "No payment" | Dues row + link marked `free`; no entry |
| Payment dated before the opening balance | Dues row + link marked `counted`; no entry, and the officer is told |
| Revoke dues | Asks what happened to the money. **Recorded by mistake**: void the entry. **Refunded**: keep it and add a Money out / Dues refund entry. **Kept**: leave it |
| Void a dues entry | Asks: **also revoke the dues** (default), or void only |
| Restore a voided dues entry | Entry restored. Dues are un-revoked only if the same action revoked them and the actor may edit that player |
| Edit a dues entry | Amount, date, method, description and reference can change. Type, category and player can't |
| Change the dues period | Not possible today and not added: revoke and record again |
| Edit or void a payment the kingdom confirmed | Amount, date, type and category are locked, and voiding is refused until the kingdom voids its entry |
| Void refunded dues | Refused until the refund is voided |

### 3.6 Needs attention
A list on the new Dues tab. It is computed, never stored, and covers four cases:

| Kind | Meaning | Fixes |
|---|---|---|
| `dues_unbooked` | Active dues in this park with no money recorded | Add entry; link the matching entry; mark as free or already counted (works in bulk) |
| `entry_voided` | Entry voided, dues still active | Restore entry; revoke dues; keep as is |
| `dues_revoked` | Dues revoked, money still counted | Void entry; record refund; keep as is |
| `entry_no_dues` | A Dues entry for a named player with no dues record | Record the dues and link them; edit the entry |

`dues_unbooked` covers park ledgers only, and only rows whose `created_on` **and** `dues_from` are on or after the opening date. This list replaces a backfill, a sync job, and hidden coupling inside `AddDues`.

### 3.7 Opt-in: the opening balance
A ledger is "in use" when it has an opening balance. No new setting. Without one, the profile modal shows no payment fields and no link rows are written.

### 3.8 No backfill
Historical dues have no amount or method, `DuesAmount` may be a default nobody checked, and money from before the opening balance is already in that balance. Backfilled entries would be invented figures that break reconciliation.

### 3.9 Amounts
- Suggested amount is `DuesAmount x (months / DuesPeriod)`. The officer always sees it and can change it. If config is missing or zero, the field starts empty and "No payment" is preselected.
- Lifetime dues: no suggested amount and a kingdom share of $0. An agreed lifetime share is paid with an ordinary "Dues sent to kingdom" entry.
- $0 dues are "No payment", because the ledger refuses zero amounts.

### 3.10 Authority

| Situation | Result |
|---|---|
| Can record dues, no authority on the chosen ledger | The save is refused with the reason. For a park ledger this can't happen today, since both sides need the same authority. It matters for "Paid to: Kingdom" |
| Has Treasury authority, but the player belongs to another park | Can't create the dues. The form says so and suggests a plain Dues entry with the name typed in |
| Revoking dues for a player who moved, when the old park has the money | The dues are revoked and the old park's entry stays. The old park sees `dues_revoked` |
| Kingdom officer viewing park figures | Allowed: kingdom EDIT already covers the park's ledger |

### 3.11 Several players at once
One "Record dues" dialog handles one player or up to 50. Date, method and period are shared; each row has its player, amount and start date. The whole list saves in one transaction, so a park-day sheet is never half recorded. Errors name the row. Each player gets their own entry, so one can be undone alone.

### 3.12 Retries and double-booking
- Each open form has a request key. Sending it again returns the first result.
- Unique keys on `dues_id` and `entry_id` stop two officers booking the same dues.
- Before saving, the server looks for an unlinked Dues entry for that player in that ledger within 14 days, and for dues already recorded today with the same start date. If it finds either, it answers `NeedsConfirm`, and the officer links the existing entry or confirms a new one.
- Lump sums ("Dues, 12 players, $72") stay possible as plain entries. Mark the matching dues "already counted".

### 3.13 Privacy
- Entries use the persona, never the legal name. The generated description has no name in it ("Dues, 6 months through Jun 22, 2027").
- The printed statement is often shown to the populace, so its voided list shows "A player" for player-linked dues and refunds.
- The CSV keeps the counterparty. It is officer-only and matches the screen.
- Amounts never appear in `GetDues`, `PlayerAjax/all_dues`, reports, or anything a non-officer can load.

### 3.14 What the player sees
No change: dues dates and status as today. Officers with authority see the payment choices when adding or revoking.

### 3.15 Legacy split ledger
Left alone. Nothing copies from it. Dues that mORK records through `UpdatePlayer` still create an `ork_dues` row, so they reach Needs attention.

## 4. Screens

**Profile, Add Dues modal** (only when a ledger is in use): Payment received / No payment; amount; method; paid on; "Paid to" when there is a choice; a line such as "$1.00 of this is owed to the kingdom". Saving goes through a JSON endpoint and shows real errors.

**Profile, Revoke**: a dialog with the three money choices when there is a live entry, otherwise the plain confirmation.

**Treasury, Record dues**: in More, on the Dues tab, and offered inside Add entry when the category is Dues.

**Treasury, Dues tab** (third tab):
- Park: amount owed with "Record payment to kingdom", Needs attention, payments to the kingdom (Waiting / Received).
- Kingdom: payments waiting for confirmation, a table of parks (share, sent, owed), Needs attention for dues paid to the kingdom.

**Ledger**: linked rows show a small Dues badge; confirmed payments show "Received by kingdom".

All of it uses the `rp-toolpage.js` and `reports.css` layer, DataTables, `data-tip`, dark mode, and phone and foldable layouts.

## 5. Assumptions the user may want to flip

1. **Kingdom share is owed until paid**, not posted to the kingdom at once.
2. **Owed starts at $0 on the opening date.** Older debts are paid with an Other Expense entry.
3. **The kingdom's `KingdomDuesTake` is right.** It is seeded at kingdom creation, so some kingdoms may never have checked it. The screen says where the number comes from. Check production values before release (query in the plan).
4. **The opening balance is the only switch.** A park that uses Treasury but wants no dues link still sees the list.
5. **Voiding defaults to also revoking**, on the view that most voids are mistakes.
6. **Dues recorded outside the new screens are listed, not booked**, because they carry no amount.
7. **A batch is all or nothing.**
8. **The statement hides player names for voided dues.**
9. **A park pays its direct parent.** For a park in a principality, that is the principality.
10. **Refunds are for the full amount.**

## 6. Beyond v1
- Park-day sheet prefilled from today's sign-ins whose dues have lapsed or soon will.
- Receipt for the player, visible only to them and their officers.
- "Not received" reply on a waiting payment, and a notification to the kingdom.
- Partial refunds and instalments.
- Dues income beside dues-paid counts in the statement.
- Principality-to-kingdom payments, and dues a kingdom collects on a park's behalf.
- A warning when a change affects a period that was already reconciled (applies to all of Treasury).

## 7. Existing problems found, not fixed here
- `UpdatePlayer` with `DuesDate` ignores the result of `AddDues`, and returns an error if the legacy ledger write fails after the dues were saved. A retry then duplicates the dues.
- `GetDues` returns `kingdom_id` as `ParkId`.
- `AddDues` accepts an unparseable date and reports success on a failed insert. The new flow validates and verifies around it; older callers are unchanged.
