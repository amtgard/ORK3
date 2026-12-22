# Dues Share Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: superpowers:subagent-driven-development.

**Goal:** A kingdom setting that earmarks a percentage of each park dues payment, with a rate per park level.
**Architecture:** One settings row per kingdom, resolved to a rate from the park's `parktitle_id`; each payment stores the rate it was recorded at.
**Spec:** `docs/superpowers/specs/2026-12-22-dues-share-design.md`

## Global constraints
- All of the constraints in `2026-12-22-dues-treasury-integration.md` lines 9-20 (layers, `$DB->Clear()`, checked reads, transaction trap, token first, no native dialogs, dark mode, never `class.Authorization.php`, never ork-db suites).
- Share off is the default. Percent is 0-100 with at most 2 decimals. Share = `round(amount * percent / 100, 2)` per payment.
- A failed settings read refuses the save; it never records 0.
- Tests extend `tests/Support/DuesTreasuryFixture.php`; add the new migration to `DUES_MIGRATIONS` and give the seeded parks levels.

## Review Focus
- An amount corrected after recording (up or down): share follows the corrected amount at the stored rate.
- A level with an explicit 0 stays exempt and must not fall back to the default.
- A park with no level, or a level deleted from the kingdom, uses the default.
- A settings save naming another kingdom's park level is refused.
- Turning share off while money is owed: the amount stays visible and payable; new payments earmark nothing.

### Task 1: Settings, rate and share (library)
**Files:** create `db-migrations/2026-12-22c-dues-share.sql` (classify in `migration-classification.json5`); modify `system/lib/ork3/class.DuesPayment.php`, `class.TreasuryTransfer.php`; create `tests/Integration/DuesShareTest.php`.
**Produces:**
- Table `ork_dues_share(kingdom_id PK, enabled tinyint, percent decimal(5,2), level_percents text (JSON {parktitle_id: percent}), updated_by, updated_at)`, InnoDB; `ork_dues_payment.share_percent decimal(5,2) DEFAULT NULL`.
- `DuesPayment::GetShareSettings($token, $kingdom_id)` -> `{Enabled, Percent, Levels: [{ParkTitleId, Title, Percent|null}], Configured, SuggestedPercent|null, DuesAmount}`
- `DuesPayment::SaveShareSettings($token, $kingdom_id, $data)`; `$data`: `Enabled`, `Percent`, `Levels` (JSON string or array; blank = default). Kingdom EDIT only.
- Both `Get*Context` methods replace `KingdomTake` with `SharePercent` (the park's resolved rate; 0 when off or a kingdom ledger).
- `GetParkOwed` / `GetKingdomOwed` add `ShareEnabled`.
- A payment's share everywhere it is read: `share_percent` set -> `ROUND(amount * share_percent / 100, 2)`; NULL -> the old `LEAST(kingdom_share, amount)`.

- [ ] Failing tests: `testOffByDefaultEarmarksNothing`; `testQuarterOfTwelveIsThree` (also 36 -> 9.00); `testLevelRateOverridesDefault`; `testLevelZeroExempts`; `testNoLevelUsesDefault`; `testRateChangeAndLevelChangeKeepOldShares`; `testAmountCorrectionFollowsStoredRate`; `testLifetimeDuesShare`; `testParkOfficerCannotSaveSettings`; `testForeignParkTitleRefused`; `testPercentOutOfRangeRefused` (-1, 100.01, "abc"); `testFailedSettingsReadRefusesRecord`; `testSuggestedPercent` (Take 1, Amount 6 -> 16.67).
- [ ] Implement; `KingdomDuesTake` is read only for `SuggestedPercent`. Leave `class.Treasury.php` legacy code alone.
- [ ] All dues and Treasury tests pass; apply the migration to local `ork`; commit.

### Task 2: Endpoints and screens
**Files:** `orkui/controller/controller.DuesPaymentAjax.php`, `orkui/model/` dues model, `Kingdomnew_index.tpl` (admin section, beside `kn-admin-config`; principalities use the same page), `script/treasury-dues-form.js`, `script/treasury-dues-tab.js`, `script/revised.js` (Add Dues modal), `Treasury_index.tpl` as needed.
**Consumes:** Task 1.
- Routes `DuesPaymentAjax/handle/kingdom/{id}/share` (GET) and `/saveshare` (POST).
- Settings panel "Dues Share": on/off, default %, one row per park level (blank shows "uses N%"), helper "[$3] of [$12] = 25%" that fills the default rate, suggested percent when never configured. Kingdom officers only.
- Payment screens compute `round(amount * SharePercent / 100, 2)` and show "$X of this is owed to the kingdom" only above 0.
- Dues tab: hide the owed panels when `ShareEnabled` is false and nothing is owed, sent or waiting.
- [ ] Extend `DuesPaymentAjaxTest` for both routes (failing first); `php -l`, `node --check`; commit.

### Task 3: Review and live check
- [ ] Opus: money review of both tasks against the spec and Review Focus, then a browser pass (settings save, park of each level, dues tab with share off/on, 344px, dark). Fix and commit.
