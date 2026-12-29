# Regalia rebuild: implementation plan

2026-12-22. Six tasks, run in order. Each ends with a working branch and its own commits. `SPEC.md` is the authority on behavior, names and copy; section numbers below refer to it.

| # | Task | Model | Why |
|---|---|---|---|
| 1 | Schema, catalog and profile domain | sonnet | The catalog, parser and SQL are already written out |
| 2 | The player's page | opus | Six line drawings in code, and one editor serving three layouts |
| 3 | Court items and jobs: the backend | opus | Locks, access that must end on time, and released data |
| 4 | Court Planner screens and sheets | opus | A 9,146-line template with its own save queue, heartbeat and three print paths |
| 5 | Makers, and every other consumer | sonnet | Known patterns on a finished backend |
| 6 | Desk, entry points and end-to-end tests | sonnet | Known patterns. The desk can be dropped without harming the rest. |

## Rules for every task

**Where.** Work only in `/Users/averykrouse/GitHub/ORK-tobias/ORK3-tobias/.claude/worktrees/regalia-preferences`.

**Layers**
- SQL only in `system/lib/ork3/`. Controllers use `Model_Regalia` and `Model_Court`. No `$DB`, `Ork3::$Lib` or `new <DomainClass>` in `orkui/controller` or templates. The automatic layering check is not on this branch, so grep for these before committing.
- Never add a Regalia class to `orkservice/Json/index.php`.

**Database**
- `mysql_real_escape_string()` does nothing here. Cast to `(int)`, or use `Regalia::quote()`.
- Use the `rows()` and `write()` helpers, which throw. A failed read must never look like an empty one.
- Text columns are utf8mb4 and the connection is not. Read and write player and officer text inside `asUtf8mb4()`.

**Tests**
- Test first, and watch it fail. Run one file:
  `php ../../../vendor/bin/phpunit --bootstrap tests/bootstrap.php <file>`
- Test database: container `ork3-php8-test-db`, port 19307, user `ork`, password `secret`, database `ork_test`. Other sessions share it. Never run `phpunit.ork-db.xml.dist`, `bin/run-ork-db-checks.sh` or a sandbox deploy, which wipe it.
- Before the first change, all eleven regalia and court test files listed under Task 1 passed on this branch.

**Browser**
- The site on port 19080 serves the main checkout. Serve this worktree with:
  `python3 .superpowers/wtproxy.py ../.claude/worktrees/regalia-preferences 19083`
  then open `http://127.0.0.1:19083/orkui/`. Ports 19081 and 19082 belong to other worktrees. A login page request by that path returned 200.
- Use `127.0.0.1`, not `localhost`, so the owner's session is left alone. Sign in only as the `regalia_e2e_*` accounts (password `password`), which exist in the local database.

**Interface.** Section 13.3 applies to every screen.

**Never lose a working page.** At the end of Tasks 1 to 4, check in the browser that an officer, a coordinator, a picked maker and a job holder can each still open `Regalia/profile/{id}`, and that an officer can give and stop a manual job.

**Commits**
- `Enhancement:` or `Bugfix:` prefix, plus the attribution lines from the session. Stage named files only, never `git add -A`, never `class.Authorization.php`. Check `git diff --cached --stat` first. Do not push.
- New and heavily changed PHP goes through the project's formatter. Do not reformat whole legacy files.

**Record** any choice the spec does not settle in the task's report.

---

## Task 1: Schema, catalog and profile domain

**Model:** sonnet

**Goal.** The new catalog, lengths and tables are in place. The profile saves and reports readiness. Pre-release piece ticking is gone from the planner, which behaves as it does in the release: one regalia maker, no access.

**Files**
- Create: `db-migrations/2026-12-22-court-regalia-items.sql`, `db-migrations/2026-12-22b-court-regalia-items-backfill.sql`, `system/lib/ork3/class.RegaliaLength.php`, `tests/Unit/RegaliaLengthTest.php`, `tests/Integration/CourtRegaliaBackfillTest.php`, `orkui/template/revised-frontend/Regalia_sheet.tpl` (minimal, see step 6)
- Rewrite: `system/lib/ork3/class.RegaliaCatalog.php`, `tests/Unit/RegaliaCatalogTest.php`, `orkui/template/revised-frontend/Regalia_profile.tpl` (the owner's page, temporary, see step 6)
- Change: `class.Regalia.php`, `class.Court.php`, `model.Regalia.php`, `model.Court.php`, `controller.Regalia.php`, `controller.RegaliaAjax.php`, `controller.Court.php`, `controller.CourtAjax.php`, base `class.Controller.php` (`isSameOrigin`), `Court_detail.tpl`, `Regalia_work.tpl`, `_regalia_figure.tpl` (rename garment only; no page uses it until Task 2), `regalia.js`, `migration-classification.json5`, `tests/Support/RegaliaFixture.php`, `tests/Support/court_update_award_driver.php`
- Tests to update: `RegaliaProfileTest`, `RegaliaAccessTest`, `RegaliaAssignmentTest`, `RegaliaLifecycleTest`, `RegaliaAjaxTest`. Must stay green: `CourtTrackingStatusTest`, `CourtGrantorTest`, `LegendConversionTest`, `ReleaseUtilizationCrownTest`.
- Delete: `RegaliaCourtTest.php`. Task 3 brings its cases back from git history.
- In the driver, remove the failing-read switch and its comments, which name code this task deletes. Only `RegaliaCourtTest` uses it. Task 4 adds a new switch.

**Provides**
- `RegaliaCatalog` (2.4), `RegaliaLength` (3), the profile methods in 5.1, and `assign()` with `$piece, $label, $note`
- `access()['Pieces']` in place of `Garments`; job rows with `piece`
- `RegaliaAjax/save` with statuses 0, 1 and 2, `recheck`, `clearall`, `hidecard`
- `Controller::isSameOrigin(): bool`

**Steps**
1. Write both migrations. Run each file twice on both databases:
   `docker exec -i ork3-php8-test-db mariadb -uork -psecret ork_test < <file>`
   `docker exec -i ork3-php8-db mariadb -uork -psecret ork < <file>`
   Record counts of lines with a maker or a status of 1, 2 or 4, and of items, before and after.
   Then prove the full order in SPEC 4.2 on a schema that never had the 12-02 file, as production is. In the test container, as root, create a scratch database with a name of its own, copy in only the structure of `ork_court_award`, add a few released lines, run 12-02, 12-22, 12-22b and 12-22b, and drop the scratch database.
2. Catalog and length tests, then the classes. Copy the reference code from `01-catalog.md` section 10 and apply 2.4 and section 3 exactly.
3. Profile tests, then `save()`, `view()`, `recheck()`, `clearAll()`, `starterCard()`, `hideCard()`.
4. Move access and manual jobs from garments to pieces.
5. Remove the planner's piece ticking: `updateAwardWithRegalia`, `saveCourtLine`, `applyCourtSave`, `courtState`, `courtPieces`, `courtPieceAccess`, `forgetCourtPieces`, `suggestGarments`, their model methods, and the markup, styles and script for pieces and access in `Court_detail.tpl`. Keep the Regalia Maker field, saved through `updateAwardWithMakerRule()`. Keep `syncCourtAwards()` ending court jobs, without the dropped table.
6. Split the page in two. The controller picks the template from `Access.Level`, from this task on:
   - `owner`: `Regalia_profile.tpl`, a plain working numbered list with value, input, Save per row, and readiness below. No figure or guide. Task 2 builds on this markup, and it is the accessible path.
   - Everyone else allowed in: `Regalia_sheet.tpl`. Build it from the current read-only markup and the existing assignment panel (shown when `$Assignments` is set), with garment changed to piece. No figure, "To make" or print work yet. Task 5 upgrades it.
   Adapt `regalia.js` so its work list and assignment panel still run on their new pages.

**Tests to write first**
- Catalog: every key in a set, nice or choice list exists; no set contains another of the same piece; no nice-to-have repeats a set member; every measurement and choice is used; piece keys fit 32 characters.
- Readiness: each state, the tie rule, a later set adding the first set's gap to Nice, unknown key throws.
- `nextMeasure()` order from empty: 1, 3, 11, 10, 4, 14, 13, 7, 9, 15, 16. The ready counts match the table in SPEC 2.3.
- Surcoat, tunic and robe are not ready without the hips, and knuckles never replace the upper arm. A tabard needs no hips.
- Defaults through `OptionGroupLabelFor()`: a paragon, Warlord, Battlemaster, a noble title, a kingdom-made title of class 30, Knight of the Crown gives belt, Order of the Crown gives nothing, a renamed Squire, Defender. Catalog award 226 (Master) gives a hood under any kingdom name. Weaponmaster and Dragonmaster give nothing.
- Lengths: every accepted and refused example in section 3. Sixteenths survive a round trip.
- Save: status 2 writes nothing; `Confirm` stores and is not asked again; same value renews `checked_at` only; one bad value blocks all; a color moves between lists; a stored unknown option is ignored; `Unlocked` and `Lost`.
- Backfill: each row of the "after" table; a second run changes nothing; an old-code edit between runs is picked up; a line emptied by new code stays empty; an open `surcoat` job survives.

**Accept when**
- All files above pass. `grep -rniE "garment|courtPieceAccess|regalia_court_piece" system orkui tests --include=*.php --include=*.tpl --include=*.js` finds nothing but unrelated uses.
- Signed in as the test player, saving `22 1/2` shows 22 1/2 in and five pieces ready. Saving 230 asks first.
- In the planner, a regalia maker can still be named and cleared, and no job is created.
- The page check under "Never lose a working page" passes, and the player's own page shows no assignment panel.

**Commits:** migrations; catalog and lengths; domain, endpoints and page.

---

## Task 2: The player's page

**Model:** opus. The drawings must read clearly at phone size in code-drawn SVG, and one editor has to serve the guide, the figure and the accordion without two copies of its state.

**Goal.** Section 8, complete.

**Files**
- Create: `orkui/template/revised-frontend/script/regalia-sizes.js`
- Rewrite: `Regalia_profile.tpl`, `_regalia_figure.tpl`. Leave `Regalia_sheet.tpl` working and otherwise alone.
- Change: `regalia.css`, `regalia.js` (keep only what pages share: posting, toasts, player search, in-row confirmation, coordinators, work list), `controller.Regalia.php`

**Uses** `view()`, `save`, `recheck`, `clearall`, `addmaker` and `removemaker` from Task 1.

**Provides**
- `window.Regalia` in `regalia.js`: `post(route, fields)`, `toast(msg, isError)`, `playerSearch(...)`, `confirmInRow(...)`
- `rg_figure(array $measureKeys, string $silhouette, array $choices): string` in `_regalia_figure.tpl`, which draws any set of lines. Task 5 uses it on the maker's sheet.
- Stable hooks for Task 6: `data-measure`, `data-piece`, `data-state`, `#rg-start`, `#rg-finish`, `#rg-status`

**Steps**
1. Six views and line geometry. Check every line on all four silhouettes, and the sash on both shoulders.
2. The editor, on the Task 1 list. Then the phone accordion, then the figure placement on desktop.
3. Start panel, guide, finish panel, nudge.
4. Piece shelf and filter. Style. Privacy panel. Year-old prompt. Reminder opt-out. Print.
5. Load the `impeccable:impeccable` skill, critique the result at 390 and 1280 px in both themes, and fix what it finds within the spec.

**Tests to write first**
- In `RegaliaAjaxTest`: the `save` reply shape for each status, and `recheck` and `clearall` refusing anyone but the player.
- In `RegaliaProfileTest`: the controller gives the page no job, item or assignment data for the owner.
- Browser behavior is covered in Task 6. For this task use a scratch Playwright script outside the repository.

**Accept when**
- From an empty profile, one tap reaches the first box. Saving a head size lights five pieces.
- At 390 x 664 the drawing, instruction, box, fractions and Save of one row fit in 340 px. If not, report the height reached.
- The guide stops after three. Skipping works. Drafts survive opening another row and are guarded on leaving.
- Keyboard alone completes the starter set, and the unlock is announced once.
- No sideways scroll at 320, 390 and 1280 px, in both themes. Print with no sizes gives a usable blank card.
- The page check under "Never lose a working page" passes.

---

## Task 3: Court items and jobs, the backend

**Model:** opus. It locks two rows across three write paths, decides who can read body measurements, and must not lose released data.

**Goal.** Sections 4.3, 5.2 to 5.6 and 6. The planner's screens do not change yet.

- Its old Regalia Maker field keeps working and `update_award` still accepts it. Until Task 4, that field and the items can differ. The final backfill run corrects single-item lines.
- Its status chip keeps the old path too. `Court::setAwardTrackingStatus('regalia')` accepts every status on a line with no items, as in the release. On a line that has items it calls `setLineStatus()`, so the items are updated and their jobs end. That needs the user's id: add it as an optional last argument to the domain and model methods, and pass it from the controller. Task 4 makes `setLineStatus()` the only path.

**Files**
- Create: `system/lib/ork3/class.RegaliaCourt.php`, `tests/Integration/CourtRegaliaItemTest.php`, `tests/Integration/RegaliaJobTest.php`
- Change: `class.Regalia.php`, `class.Court.php`, `class.Legend.php`, `class.Player.php` (`MergePlayer`), `model.Regalia.php`, `model.Court.php`, `controller.RegaliaAjax.php`, `controller.CourtAjax.php`, `controller.Regalia.php`, `Regalia_work.tpl`
- Tests to update: `RegaliaAssignmentTest`, `RegaliaLifecycleTest`, `RegaliaAccessTest`, `RegaliaAjaxTest`, `LegendConversionTest`, `PlayerMergeReconciliationTest`, `RegaliaFixture`, `CourtFixture`, `LegendFixture`

**Provides**
- Every method in 5.3 and 5.5, and every endpoint in 6.1 and 6.2 except `remind` and the change to `set_award_tracking_status`, which is Task 4's
- `Regalia` and `Suggested` in the `getCourtAwards()` and `addAward()` payloads, in the 6.2 shape. The old regalia keys stay until Task 4.
- Test helper `RegaliaFixture::addItem(int $caid, string $piece, array $overrides = []): int`

**Steps**
1. Items, the mirror, and the locked write path.
2. Sending, stopping, the end-of-access table and the stale check.
3. Court hooks: remove, skip, revive, pass to local, cancel unresolved, finalize, move. `courtStamp()` in the heartbeat.
4. Maker actions: started, done, decline, ask, seen, and the sizes-complete notice. `jobsFor()` and self jobs.
   `workFor()` now returns `Jobs` in place of `Assigned`, so make the smallest change to `Regalia_work.tpl` that lists them: person, piece, access end, Open sheet, Done. Task 5 rewrites the page.
5. Merge and Legend. Two separate `Bugfix:` commits, each with its own test: the court records a merge leaves behind, and the two existing Legend labels that name a recipient (SPEC 5.6).
6. `bulk()`, `copyItems()` in prepopulate, endpoints.

**Tests to write first**
- One case for each row of the mirror table, and for the last item being removed.
- Add, update, remove: a stale version is 9 and writes nothing; a repeated post is refused; 13th item refused; unknown piece refused.
- `adoptLegacy`: adding to a line whose columns hold a maker but has no item keeps that maker as an item.
- Naming a maker creates no job and no notice.
- Sending: each refusal in 5.4; a maker or piece that changed grants nothing; a second send extends and does not notify; `row_version` is unchanged and the heartbeat stamp is not.
- One case for each row of the end-of-access table, including two sashes for two awards where finishing one leaves the other.
- Moving, granting and finalizing leave jobs open.
- Every surprise rule in 13.1 except the desk, comparing whole replies with and without a job.
- A hood job shows only the hood's fields. A sash job never shows the chest.
- A picked maker with a job, and an officer who also holds a job: `access()` is unchanged and `jobsFor()` returns the job. The player asking about themselves gets nothing.
- Self jobs: created with no notice; `access()` gives a former officer nothing from one; it leaves the work list with the office; another officer's send turns it into a real job and notifies; ask and decline refused.
- Merge: maker, recipient and both; given lines keep credit. Also a merged player who is a recipient, giver, grantor, scroll maker, artisan, recorder and note person, including a note that already lists the survivor. Changed lines and notes get a new `row_version`.
- Legend: future items cleared, finished and past ones kept. When the officer doing it is the recipient, no label in `preview()`, `convert()`, `cleared()` or `undo()` names a person or a piece.
- `copyItems()`: a second Prepopulate, a line whose rank was edited, and a target that already has items or a Not Needed status all copy nothing. A Legend maker is left off.
- The old status path: every status still works on a bare line. On a line with items, Complete finishes them and ends their jobs.
- `bulk`: which lines each action touches, and that skipped and given lines are left alone.

**Accept when**
- All regalia, court, Legend and merge test files pass.
- With two connections, a second item write waits for the first and is then refused as stale. Show this in a test or a script and report it.
- The planner page still loads, saves and polls in the browser.
- A sent job appears on the maker's `Regalia/work`, and Done works there.
- The page check under "Never lose a working page" passes.

---

## Task 4: Court Planner screens and sheets

**Model:** opus. The template has PHP and JavaScript twins, a per-line write queue, a 15-second heartbeat and three printed sheets reading one model.

**Goal.** Section 7, complete, and the old regalia path gone.

**Files**
- Change: `Court_detail.tpl`, `court-planner.css`, `controller.Court.php`, `controller.CourtAjax.php`, `class.Court.php`, `model.Court.php`, `Court_record.tpl`, `CourtTrackingStatusTest`, `tests/Support/court_update_award_driver.php`
- Create: `tests/Integration/CourtUpdateAwardOldTabTest.php`

**Uses** the Task 3 endpoints and payloads. Section 8 of `03-architecture.md` lists the exact places by line number, as of commit `d74283d28`. Search by function name, since Task 1 moved them.

**Provides**
- Hooks for Task 6: `.cp-rg-item[data-item-id]`, `.cp-rg-add`, `.cp-rg-send`, `.cp-rg-state`

**Steps**
1. The item list on a line, drawn from the model. Remove the Regalia Maker field, its autosave and `RegaliaMakerId` handling, and add the old-tab rule in 6.3. `set_award_tracking_status` for regalia now always goes to `setLineStatus()`, which refuses 1, 2 and 4 on a line with no items.
2. One write queue: `cpSaveAward` joins `cpLineWrites[caid]`.
3. Chips, menu, status bar, finished test, heartbeat, skip and remove prompts.
4. Resource Planning: sub-rows, bars, filters, both bulk buttons, phone layout.
5. Printed sheets. About panel.
6. Remove the old regalia keys from the payloads. Run the backfill once more on both local databases.

**Tests to write first**
- Old tab: `RegaliaMakerId` equal to the mirror saves the other fields; different saves nothing and answers status 1; `RegaliaGarments` is ignored.
- Line status through the endpoint: 1, 2 and 4 refused with no items; 5 and 0 accepted; set on every item otherwise. This changes `CourtTrackingStatusTest::testSetsEachAllowedRegaliaStatus`, which today sets every status on a bare line: give its line an item, and add the bare-line refusals. Check the file's other regalia cases for the same assumption.
- A save of notes still works when items cannot be read. Add a switch to `court_update_award_driver.php` that makes every read of `court_regalia_item` throw.
- A move keeps items, makers, statuses and open jobs.

**Accept when**
- Those tests and every court test pass.
- In the browser, on a court with a Paragon, a Masterhood, a Noble Title and a ladder award: "+ Add regalia" offers sash, hood and circlet already chosen, and nothing for the ladder award. Nothing is saved until pressed.
- One award with two items, two makers and two statuses reads correctly on the chip, status bar, Resource Planning, Order of Court, court card and prep sheet.
- Editing a note while picking a maker on the same line loses neither.
- A second browser session sees an item added within one heartbeat, and does not lose the item it is editing.
- An officer who names themselves sees "You are making this", can add it to their work list, and is never offered a Send that fails.
- No console errors. Works at 390 px and in dark mode.
- The page check under "Never lose a working page" passes.

---

## Task 5: Makers, and every other consumer

**Model:** sonnet

**Goal.** Section 9, and the rest of section 12.

**Files**
- Rewrite: `Regalia_sheet.tpl` (from Task 1's minimal version), `Regalia_work.tpl`
- Change: `controller.Regalia.php`, `regalia.js`, `regalia.css`, `Reports_court.tpl`, `class.Court.php` (`getCourtReportDetail`, `getRecommendationCourtMap`), `class.AwardProvenance.php`, `award-info-modal.js`, `controller.Recommendations.php`, `class.Report.php`, `Court_record.tpl` comments, `agent-instructions/release-crown.md`
- Tests to update: `AwardProvenanceTest`, `ReleaseUtilizationCrownTest`, `RegaliaAccessTest`

**Uses** `workFor()`, `jobsFor()`, the maker actions, `RegaliaCourt::credits()`, and `rg_figure()` from Task 2.

**Steps**
1. Work list with its actions and phone cards.
2. The sheet: "To make" from `jobsFor()` for any viewer who has a job, sizes, cautions, figure, print. Set the no-store header. Officer job panel with "Give a maker a job".
3. Public report, award details, Recs Manager dot, utilization figures.

**Tests to write first**
- Work list order (undated last), "Changed" only when a size that piece uses changed after `seen_at`, and "Still right?" does not count as a change.
- The sheet for a two-piece maker lists shared sizes once and nothing from other pieces.
- A picked maker with a job, and an officer with a job, see "To make" and the surprise line. Without a job, neither does.
- A former job holder gets the "no longer shared" message. A stranger gets the plain refusal.
- Report credits name pieces, carry no notes or status, and an unnamed item still reads "Regalia".
- Utilization figures on a backfilled court equal the released ones.
- The Recs dot for no items, one item and three items.

**Accept when**
- Tests pass. A maker can open a job, press Started, ask the officer, and mark it done, and the planner shows each change.
- The sheet for three pieces prints on one page, Letter and A4, readable in black and white. At 390 px it does not scroll sideways.
- The public court report for a court from before this change reads as it did.

---

## Task 6: Desk, entry points and end-to-end tests

**Owner change (2026-12-22), do this first:** replace the first-visit panel built in Task 2 with the introductory modal in SPEC 8.1, including the notice word for word. Test: the modal renders for an owner with no saved measurements, not for one with any, and not for other viewers; the notice text matches exactly.

**Model:** sonnet

**Goal.** Sections 10 and 11, then the browser test suite for everything.

**Files**
- Create: `system/lib/ork3/class.RegaliaDesk.php`, `orkui/template/revised-frontend/Regalia_desk.tpl`, `tests/Integration/RegaliaDeskTest.php`
- Rewrite: `tests/e2e/regalia.spec.ts`
- Change: `controller.Regalia.php`, `controller.RegaliaAjax.php`, `model.Regalia.php`, `controller.Player.php`, `Playernew_index.tpl`, `Kingdomnew_index.tpl`, `Parknew_index.tpl`, `default.theme` (account menu link only), `whats_new_content.php`

**Provides**

```php
RegaliaDesk::canOpen(int $uid, string $scope, int $id): bool
RegaliaDesk::jobs(int $uid, string $scope, int $id): array
RegaliaDesk::reminder(int $uid, string $scope, int $id, bool $send): array   // {Status, Recipients, Message, LastSentAt?}
```

**Steps**
1. Desk list and permissions, then the page.
2. Reminder, with preview.
3. Profile button, menu link, My Amtgard card and job line, Admin Tasks links, page header links, What's New and release notes. Check whether the in-app guide covers the Court Planner's regalia, and update it if so.
4. Rebuild the end-to-end suite.

**Tests to write first**
- Desk: a coordinator with an item of their own sees neither it nor a changed count; an item the viewer is making is not counted as not sent; another kingdom's coordinator is refused; a moved or suspended coordinator is refused; park and kingdom scopes list the right courts.
- Reminder: skips opted-out, Legend, suspended, inactive and complete players; refused under five and within 60 days; a preview writes nothing.
- Card: none, started, old, complete, hidden, opted out, Legend.

**End-to-end, serial, in `regalia.spec.ts`.** Extend the account and court setup described at the top of the old file so the test court has a Paragon, a Masterhood and a Noble Title line for the owner. Put the set-up SQL in the spec's header or a script beside it, so it can be repeated after a data reload.
1. New player: start, three sizes with a fraction button and typed `22 1/2`, unlock messages, finish panel.
2. Unusual value kept. Unit slip fixed with one tap.
3. A piece with alternatives becomes ready by either route. Removing a shared size updates each piece.
4. Planner: suggested piece chosen, second item added, makers named. The maker's work list is still empty.
5. Send. The maker sees one job, only its sizes, and the note.
6. The player's own page and the replies to adding and removing that maker are identical with and without the job.
7. Maker: started, ask, done. The planner follows and access ends.
8. A changed maker loses access. The line moves court and the job stays.
9. Printed sheets name the pieces and show no sizes.
10. Desk leaves out the coordinator's own item. An item the viewer makes themselves is not counted as not sent.
11. Layout sweep: player page, sheet, work list, desk and planner row at 320, 390 and 1280 px, light and dark, no sideways scroll.

Run: `ORK3_E2E_BASE_URL=http://127.0.0.1:19083/orkui/ npx --no-install playwright test tests/e2e/regalia.spec.ts --project=chromium`

**Accept when**
- The end-to-end file passes twice in a row.
- Every `tests/Integration/Regalia*`, `Court*`, `Legend*` and `PlayerMerge*` file and the whole unit suite pass.
- No regalia query is added to pages for signed-out visitors, or to every page for signed-in ones.

**If time runs short,** drop steps 1 and 2 (desk and reminder) and their links. Keep the entry points and the end-to-end suite. Say so in the report.

---

## After Task 6

1. Layers review and code review against the release branch, as the owner asked. Fix confirmed findings.
2. Ask two or three working makers to read section 2.2 and use the sheet. Ask two players to try the guide unaided.
3. Deploy order for the release notes:
   1. `2026-12-02-regalia-preferences.sql`
   2. `2026-12-22-court-regalia-items.sql`
   3. `2026-12-22b-court-regalia-items-backfill.sql`
   4. The code
   5. `2026-12-22b-court-regalia-items-backfill.sql` again
