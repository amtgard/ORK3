# Regalia Preferences Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Players keep a measurement and style profile, drawn on a body silhouette, that officers, regalia coordinators, chosen makers and per-piece assigned makers can read.

**Architecture:** A field catalog in code (`RegaliaCatalog`) and one static domain class (`Regalia`) that owns all SQL and the single access gate. `Model_Regalia` forwards to it; `Controller_Regalia` (pages) and `Controller_RegaliaAjax` (POST writes) read the session. The Court Planner and kingdom admin call into the same domain methods.

**Tech Stack:** PHP 8 (plain-PHP `.tpl` templates, not Smarty), MariaDB, plain JavaScript, inline SVG, PHPUnit, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-02-regalia-preferences-design.md` (read it with this plan)

## Global Constraints

- Silhouettes are exactly `tapered`, `straight`, `curved`, `full`. No seated silhouettes, no age field or youth handling.
- Garment keys are exactly `head`, `hood`, `sash`, `belt`, `surcoat`.
- Notice, verbatim, prominent on the Regalia page: "Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK."
- Lengths stored in cm as `DECIMAL(10,5)`. Inch input: up to 3 decimals. cm input: up to 2.
- Free text: max 500 characters, `htmlspecialchars` on output. "Materials to avoid" never asks why.
- SQL only in `system/lib/ork3/`. `Model_Regalia` is the only membrane. Never add `Regalia` to `orkservice/Json/index.php` or any SOAP list; add no public method to `class.Player.php`.
- Interpolated SQL: `(int)` or the `''`-doubling escape in `class.Notification.php:13`. `mysql_real_escape_string()` is a no-op here. Call `$DB->Clear()` before every raw query. Failed reads must throw (see `Legend::rows()`), never read as empty; for a permission check a failed read means no access.
- Writes are POST, same-origin, logged in (`Controller_LegendAjax::requirePost()` pattern). JSON envelope: `status` 0 ok, 1 bad request, 3 refused, 5 not logged in.
- UI: pages in `revised-frontend`; dark mode via `html[data-theme="dark"]`; works at 360px; `data-tip` tooltips; no native `alert`/`confirm`; tables use DataTables; player search is the `kn-ac-results` dropdown with `&q=`. `orkui.css` styles bare `h1`–`h6` and controls: check computed styles.
- Run from the worktree root. Never log in or out of the user's own ORK session. Never stage `class.Authorization.php`; never `git add -A`. Run git commands one at a time.
- Tests: `ENVIRONMENT=TEST php ../../vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=/tmp/regalia-phpunit <file>`. Never run `phpunit.ork-db.xml.dist`, `bin/run-ork-db-checks.sh` or `deploy-sandbox` (they wipe the shared `ork_test`).
- Commit messages start `Enhancement:` and end with the session's attribution lines.
- Subagents: Sonnet for mechanical tasks, Opus for the gate and court tasks; never Fable.

## Review Focus

1. Saving after switching inches/cm: untouched fields keep their stored value and "updated" date exactly (Task 2).
2. `22,5`, `12 1/8`, `-3`, `0`, `abc`: refused naming the field; nothing in that save is written (Tasks 1, 2).
3. Emoji and non-Latin text in notes read back unchanged (Task 2).
4. Player moves kingdom: the old officer and coordinator lose access on the next read; open assignments continue (Task 3, 4).
5. A maker who is both picked and assigned sees everything; assigned two garments sees the union; removing one leaves the other (Task 4).

---

### Task 1: Migration and field catalog

**Files:**
- Create: `db-migrations/2026-12-02-regalia-preferences.sql`, `system/lib/ork3/class.RegaliaCatalog.php`, `tests/Unit/RegaliaCatalogTest.php`
- Modify: `tools/ork-db/manifests/migration-classification.json5` (add `{ "class": "S", "render": "full" }` entry with notes)

**Interfaces — Produces:**
- Tables (InnoDB, `CREATE TABLE IF NOT EXISTS`, utf8mb4):
  - `ork_regalia_profile(mundane_id PK, silhouette VARCHAR(16) NOT NULL DEFAULT 'straight', unit VARCHAR(2) NOT NULL DEFAULT 'in', updated_at DATETIME)`
  - `ork_regalia_value(mundane_id, field_key VARCHAR(40), length_cm DECIMAL(10,5) NULL, text_value VARCHAR(500) NULL, updated_at DATETIME, PK(mundane_id, field_key))`
  - `ork_regalia_maker(mundane_id, maker_id, created_at, PK both, KEY maker_id)`
  - `ork_regalia_coordinator(kingdom_id, mundane_id, appointed_by, created_at, PK(kingdom_id, mundane_id), KEY mundane_id)`
  - `ork_regalia_assignment(assignment_id AUTO_INCREMENT PK, mundane_id, maker_id, garment VARCHAR(16), court_award_id INT NOT NULL DEFAULT 0, created_by, created_at, expires_at DATETIME, ended_at DATETIME NULL, ended_by INT NOT NULL DEFAULT 0, end_reason VARCHAR(16) NOT NULL DEFAULT '', KEY mundane_id, KEY maker_id, KEY court_award_id)`
  - `ork_regalia_court_piece(court_award_id, garment VARCHAR(16), PK both)`
- `RegaliaCatalog::SILHOUETTES` (key => label), `::GARMENTS` (key => label: "Hat / crown / coronet / circlet", "Hood / cowl", "Sash", "Belt", "Surcoat / cloak")
- `RegaliaCatalog::fields(): array<string, array{kind:'length'|'text'|'choice', label:string, garments:list<string>, choices?:array<string,string>, howto?:string}>` — `garments: []` means style for all pieces
  - lengths: `head_circumference`[head,hood], `head_over_top`[head,hood], `neck`[hood,surcoat], `head_to_shoulder`[hood], `shoulder_width`[hood,surcoat], `sash_loop`[sash], `belt_circumference`[belt], `belt_tail`[belt], `chest`,`waist`,`hip`,`hem_front`,`hem_back`[surcoat]; each with how-to text
  - choices: `head_type`(hat,crown,coronet,circlet), `hood_depth`(shallow,regular,deep), `sash_shoulder`(left,right), `belt_worn`(waist,hip), `surcoat_type`(surcoat,cloak,both)
  - text: `head_notes`, `hood_mantle`, `hood_notes`, `sash_width`, `sash_ends`, `sash_notes`, `belt_width`, `belt_closure`, `belt_notes`, `surcoat_closure`, `surcoat_lining`, `surcoat_notes`; for all pieces: `fav_colors`, `avoid_colors`, `pref_materials`, `avoid_materials`, `overall_style`, `general_notes`
- `RegaliaCatalog::keysFor(array $garments): list<string>` — fields of those garments plus all-pieces fields
- `RegaliaCatalog::toCm(string $raw, string $unit): ?string` (5-decimal string; null if invalid) and `::fromCm(string $cm, string $unit): string` (in: ≤3 decimals; cm: ≤2; trailing zeros trimmed)

- [ ] **Step 1: Write `tests/Unit/RegaliaCatalogTest.php`**

```php
public function testInchEighthsRoundTrip(): void {
    $this->assertSame('30.79750', RegaliaCatalog::toCm('12.125', 'in'));
    $this->assertSame('12.125', RegaliaCatalog::fromCm('30.79750', 'in'));
    $this->assertSame('80.5', RegaliaCatalog::fromCm(RegaliaCatalog::toCm('80.50', 'cm'), 'cm'));
}
public function testRefusesBadLengths(): void {
    foreach (['22,5', '12 1/8', '-3', '0', 'abc', '1.2345', '1000', ''] as $bad) {
        $this->assertNull(RegaliaCatalog::toCm($bad, 'in'), $bad);
    }
    $this->assertNull(RegaliaCatalog::toCm('1.234', 'cm'));
    $this->assertNull(RegaliaCatalog::toCm('10', 'ft'));
}
public function testAssignedGarmentKeys(): void {
    $keys = RegaliaCatalog::keysFor(['belt']);
    foreach (['belt_circumference', 'belt_tail', 'belt_worn', 'fav_colors', 'avoid_materials'] as $k) $this->assertContains($k, $keys);
    foreach (['chest', 'head_circumference', 'sash_loop'] as $k) $this->assertNotContains($k, $keys);
}
```

- [ ] **Step 2:** Run it. Expected: FAIL, class not found.
- [ ] **Step 3:** Write the catalog (do the unit maths in integers: inch thousandths × 254 = cm in 0.00001 units; cm hundredths × 1000), the migration and the manifest entry.
- [ ] **Step 4:** Run it. Expected: PASS.
- [ ] **Step 5:** Apply the migration to both databases and confirm six tables in each:
`docker exec -i ork3-php8-db mariadb -u root -proot ork < db-migrations/2026-12-02-regalia-preferences.sql` and the same with `ork3-php8-test-db … ork_test`.
- [ ] **Step 6:** Commit `Enhancement: Regalia tables and field catalog`.

### Task 2: Profile storage (owner)

**Files:**
- Create: `system/lib/ork3/class.Regalia.php`, `tests/Support/RegaliaFixture.php`, `tests/Integration/RegaliaProfileTest.php`
- Modify: `tests/bootstrap.php` (require the fixture)

**Interfaces:**
- Consumes: Task 1.
- Produces (all static; failures return `['Status'=>1|3,'Error'=>string]`):
  - `Regalia::save(int $uid, int $playerId, array $input): array` — `$input = ['Silhouette'?:string, 'Unit'?:'in'|'cm', 'Fields'?:array<key,string>]`. Owner only (3 otherwise). Only keys present are touched; `''` deletes. Lengths parse in `Unit` (else stored unit). `updated_at` changes only when the stored value changes. All-or-nothing; an invalid value returns status 1 with `'Field'=>key`.
  - `Regalia::load(int $playerId): array{Silhouette:string, Unit:string, Values: array<key, array{Value:string, Cm:?string, UpdatedAt:string}>}` (private to callers outside tests/gate: document as unfiltered)
- `RegaliaFixture::create()`, wrapping `LegendFixture` (forward `addPlayer`, `addKingdomOfficer`, `addParkOfficer`, `addOrkAdmin`, `addAuthorization`, `addCourt`, `addCourtLine`, `pdo`, parks/kingdoms); `cleanup()` also deletes rows in the six tables for its players and court lines.

Free text must be written and read under utf8mb4: follow `Legend::asUtf8mb4()` (`class.Legend.php:863`). Transactions: follow `Legend::transaction()` (`$DB` is `YapoMysql`).

- [ ] **Step 1: Write the tests** (skip when `!ork3_test_db_available()`):
  - `testOwnerSavesAndReadsBack`: save `Unit=in, Silhouette=curved, Fields[sash_loop]=62.5, Fields[sash_ends]="Pointed 🐉 Ørn"`; load returns `'62.5'`, the exact string, `curved`.
  - `testOnlyOwnerWrites`: a park officer and an ORK admin calling `save` for the player get status 3, no rows.
  - `testInvalidFieldWritesNothing`: `Fields[chest]=40, Fields[waist]='22,5'` → status 1, `Field=waist`, no `chest` row.
  - `testUnitSwitchKeepsValuesAndDates`: save `sash_loop=12.125` in; backdate `updated_at` by SQL; save only `Unit=cm`; `length_cm` is `30.79750` and `updated_at` unchanged. Then re-save `Fields[sash_loop]='30.8'` in cm: value and date change.
  - `testBlankDeletes`, `testRejectsUnknownKeySilhouetteChoiceAndOverlongText` (501 chars → status 1).
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement. An unchanged value is one whose parsed cm or text equals the stored one.
- [ ] **Step 4:** Run. Expected: PASS.
- [ ] **Step 5:** Commit `Enhancement: Regalia profile storage`.

### Task 3: Access gate, picked makers, coordinators

**Files:** Modify `class.Regalia.php`; create `tests/Integration/RegaliaAccessTest.php`.

**Interfaces — Produces:**
- `Regalia::isOfficerFor(int $uid, int $playerId): bool` — `Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK, $parkId, AUTH_EDIT)`, or `AUTH_KINGDOM` on the kingdom when `park_id` is 0
- `Regalia::isCoordinatorFor(int $uid, int $playerId): bool` — coordinator row for the player's kingdom or its `parent_kingdom_id`
- `Regalia::access(int $viewer, int $playerId): array{Level:'owner'|'full'|'assigned'|'none', Via:string, Garments:list<string>, CanEdit:bool, CanAssign:bool}` — `CanAssign` = (officer or coordinator) and viewer ≠ player. Coordinator/picked/assigned rows count only if the viewer has `penalty_box=0` and `suspended=0`. A Legend player: `none` for everyone. (`assigned` is filled in by Task 4.)
- `Regalia::view(int $viewer, int $playerId): array` — status 3 when `none`; else `['Status'=>0,'Access'=>…,'Player'=>['MundaneId','Persona'],'Silhouette','Unit','Values'=>…]`, with `Values` limited to `RegaliaCatalog::keysFor(Garments)` for `assigned`. **The only read path any page or endpoint may use.**
- `addMaker(int $uid, int $makerId)`, `removeMaker(int $uid, int $makerId)`, `makers(int $uid): list<array{MundaneId,Persona}>` (own list; refuse self, Legends, unknown ids; idempotent)
- `canManageCoordinators(int $uid, int $kingdomId): bool` (`HasAuthority AUTH_KINGDOM, AUTH_EDIT`), `addCoordinator(int $uid, int $kingdomId, int $mundaneId)` (appointee's kingdom is `$kingdomId` or a principality of it, else status 1), `removeCoordinator(...)`, `coordinators(int $kingdomId): list<array{MundaneId,Persona}>`

- [ ] **Step 1: Write the tests**, one per access row including refusals:
  - owner → `owner`, `CanEdit`; stranger → `none`, `view` status 3
  - park officer, kingdom officer, parent-kingdom officer of a principality player, ORK admin → `full`, no `CanEdit`, `CanAssign`
  - officer of another kingdom → `none`; officer viewing self → `owner`, `CanAssign` false
  - kingdom coordinator → `full`; covers principality player; principality coordinator does not cover parent-kingdom player
  - picked maker from another kingdom → `full`, `CanAssign` false; after `removeMaker` → `none`
  - penalty-boxed and suspended coordinator and picked maker → `none`; Legend player → `none` even for ORK admin
  - after the player's `park_id`/`kingdom_id` change, old officer and coordinator → `none`
  - park officer cannot `addCoordinator` (status 3); outside-kingdom appointee → status 1
- [ ] **Step 2:** Run, FAIL. **Step 3:** Implement. **Step 4:** Run, PASS.
- [ ] **Step 5:** Commit `Enhancement: Regalia access gate, makers and coordinators`.

### Task 4: Assignments

**Files:** Modify `class.Regalia.php`; create `tests/Integration/RegaliaAssignmentTest.php`.

**Interfaces — Produces:**
- `assign(int $uid, int $playerId, int $makerId, string $garment, int $courtAwardId = 0): array{Status:int, AssignmentId?:int}` — requires `CanAssign`; maker ≠ player, not Legend; an existing open one for (player, maker, garment) is returned without extension; `expires_at = NOW() + INTERVAL 6 MONTH`. Notifies the maker only: `Notification->Add($makerId, 'regalia_assigned', "You have been assigned to make a {garment label} for {persona}.", UIR . 'Regalia/work')`
- `renew(int $uid, int $assignmentId)` (officer/coordinator over recipient; not-ended rows, expired included; new expiry six months from now), `remove(int $uid, int $assignmentId)` (same; reason `removed`), `markDone(int $uid, int $assignmentId)` (the maker only; reason `done`)
- `listForPlayer(int $uid, int $playerId): list<array{AssignmentId,MakerId,MakerPersona,Garment,ExpiresAt,Expired:bool}>` — empty unless `CanAssign`
- `workFor(int $uid): array{Assigned: list<array{AssignmentId,MundaneId,Persona,Garment,ExpiresAt}>, PickedBy: list<array{MundaneId,Persona}>}` — hides expired, ended, Legend recipients; empty for a suspended or penalty-boxed uid
- Open = `ended_at IS NULL AND expires_at > NOW()`. `access()` now returns `assigned` with the union of open garments.

- [ ] **Step 1: Write the tests:** assigned belt maker's `view` has `belt_circumference` and `avoid_materials`, not `chest`; two garments give the union and removing one leaves the other; picked + assigned → `full`; stranger and picked maker cannot `assign` (status 3); officer cannot assign on themselves; expiry set by backdating `expires_at` → `none`, hidden from `workFor`, shown `Expired` in `listForPlayer`, renewable by officer and not by maker (status 3); `markDone` by anyone but the maker → 3; ended rows keep `ended_by` and reason; exactly one notification for the maker and none for the recipient; player moved to another kingdom keeps the open assignment; suspended assigned maker → `none`.
- [ ] **Step 2:** Run, FAIL. **Step 3:** Implement. **Step 4:** Run all `tests/Integration/Regalia*`, PASS.
- [ ] **Step 5:** Commit `Enhancement: Regalia maker assignments`.

### Task 5: Court Planner

**Files:**
- Modify: `class.Regalia.php`; `system/lib/ork3/class.Court.php` (hooks; add `RegaliaGarments: list<string>` to the `getCourtAwards` rows built near `:2687`); `orkui/model/model.Court.php` if it reshapes rows; `orkui/controller/controller.CourtAjax.php` (`update_award` near `:539`, tracking near `:1219`); `orkui/template/default/Court_detail.tpl` (static row near `:1825`, JS row builder near `:4399`, save near `:3133`, live sync near `:5031-5081`)
- Create: `orkui/model/model.Regalia.php` (court methods now; Task 7 extends), `tests/Integration/RegaliaCourtTest.php`

**Interfaces — Produces:**
- `Regalia::courtState(int $courtAwardId): array{MakerId:int, RecipientId:int, Garments:list<string>}`
- `Regalia::applyCourtSave(int $uid, int $courtAwardId, int $previousMakerId, ?array $garments): array{Status:int, Access:'granted'|'unchanged'|'refused'|'done'}` — `null` garments means "not sent: keep stored". Call after `Court::updateAward` succeeds. Stores pieces; ends open court assignments whose maker or garment no longer matches; creates assignments only for `maker changed ? new set : newly ticked`. If something would be created: `refused` when `$uid` lacks `CanAssign` for the recipient (pieces still stored); `done` when `regalia_status = 2` (nothing created).
- `Regalia::syncCourtAward(int $courtAwardId): void` — ends open assignments when the line is gone (`court_removed`), cancelled (`court_cancelled`), maker differs (`maker_changed`) or `regalia_status = 2` (`done`). Never reopens. Call it from `updateAwardTrackingStatus`, `removeAward`, `skipAward`, `cancelUnresolved` (each affected id), `reconcileGrantForRecommendation` `'remove'`, the commit revert near `class.Court.php:1851`; `access()` also calls it for the player's open court assignments as a backstop.
- `markDone`: when no other open assignment remains for that court award, set its `regalia_status = 2`.
- `Regalia::suggestGarments(string $awardName): list<string>` — case-insensitive: contains "knight" → `['belt']`; "squire", "man-at-arms", "page" → `['belt']`; "paragon", "master" → `['sash']`; "crown"/"coronet" in a title → `['head']`; otherwise `[]`. Pre-tick only when the maker is first chosen on a line with no stored pieces.
- Request field: `RegaliaGarments` (comma-separated keys; unknown keys dropped); response adds `regalia_access`. `getCourtAwards` rows also carry `SuggestedGarments` from `suggestGarments` for the pre-tick.

- [ ] **Step 1: Write the tests:** officer of recipient saving maker + `['sash']` → `granted`, one assignment; court editor without authority over a visiting recipient → `refused`, maker credit saved, no assignment; save with same maker and garments after expiry / after `markDone` / after `remove` → `unchanged`, nothing recreated; `null` garments keeps pieces; changing maker ends old and creates new; unticking ends only that one; tracking cycled to 2 ends, cycled to 0 does not reopen; `removeAward`, `skipAward`, `cancelUnresolved` each end and the ended row survives; reviving a cancelled line restores nothing; finalizing to `given` leaves it open; `markDone` on the last open one sets `regalia_status = 2`, on one of two does not.
- [ ] **Step 2:** Run, FAIL. **Step 3:** Implement domain, hooks and controller.
- [ ] **Step 4:** Add garment checkboxes under the Regalia Maker field in both the static and JS rows; on `refused` show inline: "Maker credited, but no measurement access was given: only an officer or regalia coordinator over this player can grant it." Dark mode included.
- [ ] **Step 5:** Run `tests/Integration/Regalia*` and `tests/Integration/Court*`. Expected: PASS.
- [ ] **Step 6:** Commit `Enhancement: Court Planner grants regalia access per piece`.

### Task 6: Merge and Legend

**Files:** Modify `class.Regalia.php`, `class.Player.php` (inside `MergePlayer`, `:2440`, before the source `mundane` delete), `class.Legend.php` (inside the `convert` transaction near `:296`); create `tests/Integration/RegaliaLifecycleTest.php`.

**Interfaces — Produces:**
- `Regalia::mergePlayers(int $from, int $to): bool` — survivor keeps own values and profile row, gains keys it lacks; picks (both directions), coordinator rows and assignments (recipient, maker, created_by) re-pointed without duplicates or self-references. `false` stops the merge as the Legend re-home does.
- `Regalia::endAllForLegend(int $mundaneId, int $uid): void` — ends open assignments where recipient or maker; reason `legend`. Throws on failure so conversion rolls back.

- [ ] **Step 1: Tests:** merge cases above (seed both sides with an overlapping key, pick and coordinator row); `MergePlayer` end to end carries a value; `Legend::convert` ends assignments and hides the profile; `Legend::undo` restores visibility to officers, assignments stay ended.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** Run with `tests/Integration/Legend*` and `PlayerMergeReconciliationTest.php`: PASS.
- [ ] **Step 5:** Commit `Enhancement: Regalia data follows merges and Legend status`.

### Task 7: Endpoints

**Files:** Extend `orkui/model/model.Regalia.php`; create `orkui/controller/controller.Regalia.php`, `orkui/controller/controller.RegaliaAjax.php`, `tests/Integration/RegaliaAjaxTest.php` (follow `LegendAjaxOriginTest.php`).

**Interfaces — Produces:**
- Model methods: snake_case forwards of every domain method above, plus `can_open(int $uid, int $playerId): bool` (level ≠ none, or `CanAssign`)
- Pages: `Regalia/profile/{playerId}` → `../revised-frontend/Regalia_profile.tpl` with `$Regalia` (the `view` result), `$Makers` (owner), `$Assignments` (`listForPlayer`, never for the owner), `$Fields`, `$Garments`, `$Silhouettes`; `no_authorization()` on status 3. `Regalia/work` → `../revised-frontend/Regalia_work.tpl` with `$Work`. Both `require_login`, `no_index`.
- POST `RegaliaAjax/…`: `save/{playerId}` (`Silhouette`, `Unit`, `Fields[key]`), `addmaker` / `removemaker` (`MakerId`), `assign/{playerId}` (`MakerId`, `Garment`), `renew/{assignmentId}`, `remove/{assignmentId}`, `done/{assignmentId}`, `addcoordinator/{kingdomId}` / `removecoordinator/{kingdomId}` (`MundaneId`)

- [ ] **Step 1: Tests:** logged out → 5; GET on a write → refused; foreign `Origin` → 3; non-owner `save` → 3; `Fields` sent as a string → 1; each action reaches its domain method.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Commit `Enhancement: Regalia pages and endpoints`.

### Task 8: Player's Regalia page

**Files:** Create `orkui/template/revised-frontend/Regalia_profile.tpl`, `_regalia_figure.tpl`, `script/regalia.js`, `style/regalia.css`, `tests/e2e/regalia.spec.ts`. Modify `controller.Player.php` (`ShowRegalia = can_open`, near `:299`) and `Playernew_index.tpl` (a "Regalia" hero button near `:1351`).

Layout is "on the figure": garment tabs; the tab's measurement lines on the silhouette; input inside each line's label; how-to below; that garment's style fields beside it; then style for all pieces; then "Who can see this" with the maker list and add (global search: `KingdomAjax/playersearch/{kid}&scope=all&q=`) and remove. At ≤700px the inputs move below the figure, keyed to numbered lines. The notice sits above the tabs. Each value shows its updated month.

Silhouettes: original front-view SVG; half-widths (shoulder, chest, waist, hip) on a 120-wide figure: tapered 33,27,18,20; straight 27,22,20,22; curved 25,23,15,28; full 31,31,32,33. Smooth the outlines; one anchor line per length key (`hem_back` drawn dashed behind).

Saving sends only changed fields. Switching unit saves `Unit` first, then re-renders from the server. Read-only viewers (`CanEdit` false) get text, no inputs, and only their permitted tabs; a Print button with a print stylesheet. Officers and coordinators also see the assignments list (maker, piece, expiry; add with global maker search, renew, remove), with in-page confirmation for remove.

Who-can-see copy: "Your park and kingdom officers, your kingdom's regalia coordinators, and makers assigned to make something for you can see this."

- [ ] **Step 1: Write browser specs** using dedicated test accounts created by additive SQL (never the user's session): player picks Curved, enters sash loop 62.5, reloads and sees it; switching to cm shows 158.75; the notice text is present verbatim; no seated option exists; a stranger gets the refusal; an officer sees values with no inputs and can add an assignment; the recipient's own page lists no assignments.
- [ ] **Step 2:** Start the worktree proxy (see memory `reference_worktree_proxy`; `127.0.0.1:19081`) and run `ORK3_E2E_BASE_URL=http://127.0.0.1:19081/orkui/ npx --no-install playwright test tests/e2e/regalia.spec.ts --project=chromium`. Expected: FAIL.
- [ ] **Step 3:** Build the page. **Step 4:** Specs PASS.
- [ ] **Step 5:** Check in the browser at 1280px and 360px, light and dark: no horizontal scroll, no label overlap on any of the four silhouettes and five tabs.
- [ ] **Step 6:** Commit `Enhancement: Regalia profile page with silhouettes`.

### Task 9: Maker's work page and coordinator panel

**Files:** Create `orkui/template/revised-frontend/Regalia_work.tpl`; modify `controller.Kingdom.php` (`CanManageRegalia`, `RegaliaCoordinators`) and `Kingdomnew_index.tpl` (a "Regalia Coordinators" `kn-admin-panel` near `:1956`), `regalia.js`, `tests/e2e/regalia.spec.ts`.

Work page: DataTable of assignments (player linking to `Regalia/profile/{id}`, piece, access ends, "Mark piece done" with in-page confirmation) and a list of players who picked me; `.rp-*` shell; empty states. Linked from the viewer's own Regalia page. Coordinator search is kingdom-scoped (`KingdomAjax/playersearch/{kingdomId}&q=`).

- [ ] **Step 1: Specs:** kingdom officer appoints a coordinator and the coordinator can open a kingdom player; maker sees an assignment, opens the sheet showing only that piece's tab, marks done, and loses access; a park officer sees no coordinator panel.
- [ ] **Step 2:** FAIL. **Step 3:** Build. **Step 4:** PASS; same 360px and dark-mode check.
- [ ] **Step 5:** Commit `Enhancement: Regalia work list and coordinators`.

### Task 10: Final verification

- [ ] Run all `tests/Unit/RegaliaCatalogTest.php`, `tests/Integration/Regalia*`, `Court*`, `Legend*`, `Player*`, and the regalia spec. Report failures that also occur on `upstream/master` separately.
- [ ] `grep -n "Regalia" orkservice/Json/index.php` → no output. `grep -rnE "\\\$DB|SELECT " orkui/controller/controller.Regalia*.php orkui/model/model.Regalia.php orkui/template/revised-frontend/*[Rr]egalia*` → no output.
- [ ] `php tools/ork-db/cli.php drift-check --strict` alone; note pre-existing failures.
- [ ] Review the whole diff (`upstream/master...HEAD`) against spec §6 and §7. Do not push.
