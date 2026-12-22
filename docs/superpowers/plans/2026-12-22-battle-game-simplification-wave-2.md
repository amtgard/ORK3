# Battle Game Simplification: Wave 2 (Tasks 5 to 8)

Read Global Constraints and Decisions in `2026-12-22-battle-game-simplification.md` first. Wave 1 is done. These four tasks run in parallel and share no file. `T/` is `orkui/template/default/`.

---

### Task 5: Library page, one row then results

**Files:**
- Modify: `T/BattleGame_index.tpl` (whole file, 447 lines), `T/script/battlegame-index.js`
- Create: `T/style/battlegame-library.css` (linked after `battlegame.css`, with the same `filemtime` pattern)
- Create: `tests/Integration/BattleGameLibraryPageTest.php`
- Test: `tests/Integration/BattleGameFeaturesPagesTest.php` (slot sites), `tests/Integration/BattleGameFeaturesRealControllerSmokeTest.php:593-612`, `tests/js/bgl-core.filters.test.js` (read only)

**Interfaces:**
- Consumes: slot `library_card_actions` (Task 1); `normalizeFilters` picks `fit` when players are set (Task 2).
- Produces for Task 12: ids `#bgl-q`, `#bgl-players`, `#bgl-go`, `#bgl-filters` (details), `#bgl-more` (nested details), `#bgl-also`; classes `bgl-group-h`, `bgl-card-actions`, `bgl-card-run`, `bgl-card-read`. Ids kept: `#bgl-filter-form`, `#bgl-sort`, `#bgl-match-field`, `#bgl-match-select`, `#bgl-match-note`, `#bgl-use-constraints` and its `-btn` and `-list`, `#bgl-forget-constraints`.
- Removed: `#bgl-constraints`, `#bgl-layout-filters`.

**Page, top to bottom**

1. Shell. Title, actions and sections as now (`section` is `library`, `mine`, `ours` or `saved`).
2. The credits box, when there is one.
3. The form `#bgl-filter-form`, class `bgl-find`, full width above the results, never in a side column:

```html
<h2 class="bgl-find-h" id="bgl-find-h">Game now</h2>            <!-- library section only; elsewhere class bgl-sr, text "Search" -->
<div class="bgl-find-row">
  <div class="bgl-field"><label for="bgl-players">Players</label><input type="number" inputmode="numeric" min="1" max="2000" id="bgl-players" name="players"></div>
  <div class="bgl-field bgl-find-q"><label for="bgl-q">Search</label><input type="search" id="bgl-q" name="q" maxlength="100"></div>
  <button type="submit" class="bgl-btn bgl-btn-primary" id="bgl-go">Go</button>
</div>
<div class="bgl-find-quick">
  <label class="bgl-check"><input type="checkbox" name="no_archery" value="1"> No archery</label>
  <label class="bgl-check"><input type="checkbox" name="youth" value="1"> Youth</label>
</div>
<!-- remembered-constraints offer, hidden until the script fills it -->
<details class="bgl-filters-more" id="bgl-filters"><summary>Filters <span class="bgl-nav-count">3</span></summary> … </details>
```

   At 390px the row is `grid-template-columns: 5.5em 1fr auto`, all three on one line, controls `--bgl-ctl-h` high. The context sentence under the title is hidden at 640px and below in the library section.
4. Inside **Filters**: `Nothing thrown at players (no spell balls either)`, `No siege weapons`, `No spellcasters`, `Suitable for newcomers`, `Up to how many minutes` (`max_minutes`), the `mode_group[]` checkboxes under `Classes and magic`; then `Sort by` (`#bgl-sort`, first option value `""` text `Automatic`), `Include games that don't say`, and `Kept by` where it shows today. Then a nested `<details id="bgl-more">` titled `More filters`: team_structure, lives_mode, win_metric, battle_category, complexity_max, intensity_max, reeves, class_id, tag, mode[], purpose[], objective[], wants_archery, nothing_staked, hide_modifiers, `Has a map` (`has_layout`), and "Match my field". Last: an `Apply` button and the `Clear` link.
   - The number on the summary counts filters set inside the drawer; hide it at 0. Both details are closed on load, except `#bgl-more`, which is open when one of its own filters is set.
5. "Also filtered by" (`<p class="bgl-hint" id="bgl-also">`), when any of `class_rule`, `credit`, `credit_id`, `setup_effort`, `site_rule` is set: `Also filtered by: credited person "Dex", setup effort None.` followed by a link `Clear these` (same address without them). Labels: `class rule`, `credited person`, `setup effort`, `site`. Values come from the catalogue labels, `credit_id` alone reads `credited person`, and `site` reuses `$siteBadge`. Each is carried by a hidden input so Go keeps it (`site_rule[]` once per value).
6. Pills. Library section: the present scopes except Mine, Our games and Saved. My games sections: `Mine`, the Our games tab with its present label, `Saved`, from `$Tabs`, in that order, `aria-label="My games"`.
7. Results head, the `library_toolbar` slot, then cards.

**Results**

- `$grouped = $section === 'library' && $f['players'] !== null && $f['sort'] === 'fit' && $page === 1 && $rows`. When grouped, the first three rows are in one `ul.bgl-cards` under `<h2 class="bgl-group-h">Best for 14 players</h2>` (`1 player` for one), and the rest, if any, in a second under `<h2 class="bgl-group-h">More that fit</h2>`. Card titles are then `h3`, else `h2`; the class is the same. Draw a card in one closure used by both lists.
- Each card ends with an actions row:

```php
			<div class="bgl-card-actions">
<?php bgl_slot('library_card_actions', ['game' => ['id' => (int) $card['id'], 'is_modifier' => !empty($card['is_modifier'])]] + $bglCtx) ?>
				<a class="bgl-btn bgl-card-read" href="…BattleGame/game/ID">Read</a>
			</div>
```

- Site badge copy: `Has a map for a no-archery site` (and so on, from `$siteBadge`).
- Empty My games: keep the text and the New button. Copy that says "New battle game" stays.

**Address rules** (`$query`): drop `sort` when it equals the automatic value for the resulting filters (`fit` if players set, else `recent`); otherwise always include it, so an explicit "Recently changed" with a player count survives paging.

- [ ] **Step 1: Write failing page tests** in `BattleGameLibraryPageTest`. Render through the controller the way `BattleGameFeaturesPagesTest::core()` does, but with a `$_GET` argument. Create games with the fixture's `completeGame` (title prefix `BGLTEST`, visibility `public`) and always filter with `q=BGLTEST…` so other rows do not matter.

```
testTheRowComesFirstAndTheRestIsBehindFilters
  positions: id="bgl-players" < id="bgl-q" < id="bgl-go" < id="bgl-filters" < class="bgl-count"
  the text before id="bgl-filters" has exactly 2 checkboxes: no_archery, youth
  no name="class_rule", "credit", "setup_effort", "site_rule[]" anywhere without those in $_GET
testPlayersGroupsTheBestThree
  5 fitting games, players=14: 'Best for 14 players' once, 'More that fit' once, 3 cards before it and 2 after
testFewerThanFourResultsHaveNoSecondHeading                         (review focus 1)
  2 fitting games: 'Best for 14 players' yes, 'More that fit' no
testNoMatchKeepsTheClearLink                                        (review focus 1)
  0 fitting games: neither heading, 'No battle games match these filters.' and 'Clear the filters'
testAnExplicitSortIsNotGroupedAndSurvivesPaging
  players=14&sort=recent&per_page=1 with 2 games: no 'Best for', the Next link has sort=recent
testRemovedFiltersStillApplyAndAreNamed                             (review focus 3)
  setup_effort=none&credit=Dex&site_rule=no_projectiles: hidden inputs for all three, id="bgl-also" present,
  its 'Clear these' link has none of them, and a game with another setup_effort is not listed
testMyGamesHasItsTabs
  scope=saved as an officer: tabs Mine, the org tab, Saved in that order; Saved has aria-current="page"
testEveryCardHasRead
```

In `BattleGameFeaturesPagesTest::testTheCorePagesCarryEverySlotSiteOnce` add `library_card_actions` to `index`.

- [ ] **Step 2: Run both files.** Expected: the new tests fail.
- [ ] **Step 3: Rewrite the template** as specified. Remove `rp-sidebar` and `rp-body` from this page; results use the full width.
- [ ] **Step 4: Styles** in `battlegame-library.css`, all selectors under `.bgl-root`. Every colour from variables. Cards keep `battlegame.css` rules; add `.bgl-card-actions { display: flex; gap: 8px; margin-top: 8px; }`.
- [ ] **Step 5: Script.** In `battlegame-index.js`:
  - `no_archery` and `youth` in the top row submit the form on change.
  - Keep the search debounce, focus restore, tag suggest, credit buttons, and "Apply (n changed)" on the drawer's Apply button only.
  - The remembered-constraints offer sits under the quick switches. It looks up `form.elements[name]` and skips names not on the page. Accepting it ticks the boxes and submits; it does not open the drawer.
  - "Match my field" keeps working with the same checkbox names; after a match it opens `#bgl-filters` so the person sees what was set.
  - Remove code for elements that are gone.
- [ ] **Step 6: Run** the two test files, the smoke test, `BattleGameSearchTest.php`, `BattleGameFeaturesCutTest.php`, `BattleGamePrintStylesheetTest.php` and the JS suite. Expected: pass.
- [ ] **Step 7: Look** at 390x844, 768 and 1280 in both themes, signed in and out. The first result's title is visible without scrolling at 390x844 when there is no credits box. No sideways scroll.

---

### Task 6: The full form

**Files:**
- Modify: `T/BattleGame_edit.tpl:48,60-79`, `T/script/battlegame-edit.js:983-1044,1277-1323`, `T/script/battlegame-edit-layouts.js` (all 234 lines), `T/script/battlegame-core.js` (new helper near `sectionOfField:681`)
- Test: `tests/js/bgl-core.checklist.test.js`, `tests/js/battlegame-edit.smoke.test.js`
- Create: `tests/js/battlegame-edit-maps.test.js`, `T/style/battlegame-form.css`

**Interfaces:**
- Consumes: `C.shareProblems`, `C.linkProblems` (Task 2); the `bgl:saved` event, whose `detail` is the save answer with `id`.
- Produces JS `sectionsNeeded(doc)`: unique section ids of `shareProblems(doc)` fields, in `FORM_SECTIONS` order.
- Produces: `#bgl-view-share`; section `#bgl-sec-layouts` and `.bgl-layout-add` keep their ids and classes, titled `Maps`.

- [ ] **Step 1: Write failing tests** for `sectionsNeeded`:

```js
assert.deepEqual(C.sectionsNeeded({}), ['basics', 'players', 'teams', 'lives', 'objectives']);
assert.deepEqual(C.sectionsNeeded(completeDoc), []);              // the complete document the file already uses
assert.deepEqual(C.sectionsNeeded({ core: { title: 'T', summary: 'S', is_modifier: 1 }, modes: [{ mode: 'ditch' }] }), []);
```

- [ ] **Step 2: Write failing smoke tests** with the file's `boot()`:

```
new game: status of players, teams, lives, objectives is 'Needed to share'; rounds is 'Optional'; basics is 'Needed to share'
fill players_min: players reads '1 filled in'
new game: #bgl-view-share is hidden; Cancel is 'Cancel' to BattleGame/index
after a first save answering id 9: #bgl-view-share shows, href ends 'BattleGame/game/9#bgl-share'; Cancel reads 'Close', href ends 'BattleGame/game/9'; #bgl-status is 'Saved'
editing game 5: #bgl-view-share shows at once; Close goes to BattleGame/game/5
```

- [ ] **Step 3: Write failing map-section tests** in `battlegame-edit-maps.test.js` (small fake DOM, as in the smoke test; stub `fetch`):

```
no game id: the section 'Maps' is drawn with 'Save the game first, then draw a map.', no .bgl-layout-add, no fetch
then dispatch bgl:saved with {id: 9}: one layout_list request with game_id 9, and .bgl-layout-add exists
a second bgl:saved: still one section and one .bgl-layout-add
with a game id at load: works at once, as today
```

- [ ] **Step 4: Run.** Expected: FAIL.
- [ ] **Step 5: Implement.**
  - Section status, first that applies: `Needed to share` (class `is-needed`) when the section is in `sectionsNeeded`; `N filled in`; `Optional`; nothing for basics. Compute it from the document `refreshChecklist` already builds, so typing does not build it twice.
  - `.bgl-sec-status.is-needed` style: this task does not own `battlegame.css`, so put it in a new `T/style/battlegame-form.css` (create, link in the template) using `--rp-accent`.
  - Context copy at line 48: `Start with the basics. To share a game with your park, fill in the sections marked "Needed to share". The rest is optional.`
  - Save bar: `<a class="bgl-btn" id="bgl-view-share" hidden>View and share</a>` between Save and Cancel. The script sets both links from `state.id` on load and after each save. Leaving with unsaved changes keeps its present warning.
  - `BattleGame_edit.tpl` always loads `battlegame-edit-layouts.js`.
  - `battlegame-edit-layouts.js`: draw the section shell and nav link at once; mount the working part when an id is known (from `cfg.game.id` or the first `bgl:saved`).
- [ ] **Step 6: Copy in `battlegame-edit-layouts.js`:**

| Old | New |
|---|---|
| Field layouts (heading, nav) | Maps |
| Section hint | `Draw this game on one of your fields, or on no field as a suggestion anyone can follow. Walls, cones, teams and starts go here. Up to 6 maps, one of them with no field.` |
| Add a layout / Create layout | Add a map / Create map |
| Open in editor | Open in the map editor |
| Generic playfield (no field template) | No field, just a suggested map |
| One of our field templates | One of our fields |
| Layout N (default name) | Map N |
| Delete dialog | `Delete this map?` / `The game and your field stay as they are.` |
| "N of your layouts …" notes | "N of your maps …" |
| Every other "layout" message | same sentence with "map" |

- [ ] **Step 7: Run** the JS suite, `BattleGameFeaturesPagesTest.php`, `BattleGameFeaturesCutTest.php`, `BattleGameWordingTest.php` (its `PENDING` list skips your files; Task 13 empties it, so your strings must already pass its rule). Expected: pass.
- [ ] **Step 8: Look:** new game at `BattleGame/create`, save with only a title, press "Add a map" with no reload, at 390px and 1280px.

---

### Task 7: Importer updates, starter data, five maps, starters list

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php:4083-4182` (`importStandard`, `insertStandard`; new `starters()`)
- Modify: `system/lib/ork3/class.BattleGameLayout.php` (new `addStarterMap`, near `copyForGame:985`)
- Modify: `orkui/model/model.BattleGame.php` (wrapper `starters`)
- Modify: `tools/battlegame/starter-games.json`, `tools/battlegame/import-starter-games.php`
- Test: `tests/Unit/BattleGameStarterGamesTest.php`, `tests/Integration/BattleGameStarterImportTest.php`, `tests/Integration/BattleGameAjaxTest.php:299` (model method list)

**Interfaces:**
- Produces `BattleGame::importStandard(array $doc, int $actorUid = 0, ?array $map = null): array` answering `Status, Id, Skipped, Updated`. New: `Skipped=false, Updated=false`. Unchanged: `Skipped=true, Updated=false`. Changed: `Skipped=false, Updated=true`.
- Produces `BattleGame::starters(): array`, a list of `['id' => int, 'title' => string, 'summary' => string]` by title: active, public, not held, origin `amtgard_standard`, `owner_type 'player'`, `owner_id 0`, `owner_mundane_id 0`, not a modifier; `[]` when the library is off. Model wrapper `starters(): array`. Used by Task 10.
- Produces `BattleGameLayout::addStarterMap(int $gameId, array $map, array $doc): ?bool`: `true` added, `false` nothing to do, `null` failed. Runs inside the caller's transaction; only `importStandard` calls it.

- [ ] **Step 1: Data tests first.** In `BattleGameStarterGamesTest` add `testEveryGameSaysWhatTheFiltersAsk`: for each game `projectiles`, `spell_balls`, `magic`, `siege` are in `none|allowed|required`; `youth_ok` and `newcomer_ok` are bool; `duration_min <= duration_max`; `setup_minutes >= 0`; `players_min <= players_ideal_min <= players_ideal_max`; and spot values: Zombies `projectiles` `none`, Castle Defense `siege` `allowed`, all others `siege` `none`. Add `testFiveGamesCarryAValidMap`: exactly Capture the Flag, Castle Defense, Bridge Battle, King of the Hill and Ring the Bell have `map`; each passes `BattleGameMap::validateLayout` with no errors and `layoutWarnings` with none (give the teams ids 1 and 2, the objective 10, zones 21 and 22).
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Write the data.** Add the eleven core keys from the index file's table to each `doc.core`. Add `map` beside `name` and `doc`, with keys of the game's own children as references. The five maps:

```json
{"Capture the Flag":{"name":"Suggested map","grid":{"w":30,"h":16},"layers":[
 {"id":"zones","elements":[{"id":"z1","type":"game_zone","shape":{"kind":"rect","x":1,"y":5,"w":4,"h":6},"zone_id":"z1","team_id":"t1"},{"id":"z2","type":"game_zone","shape":{"kind":"rect","x":25,"y":5,"w":4,"h":6},"zone_id":"z2","team_id":"t2"}]},
 {"id":"structures","elements":[]},
 {"id":"markers","elements":[{"id":"m1","type":"flag","shape":{"kind":"point","x":3,"y":8},"objective_id":"o1","team_id":"t1"},{"id":"m2","type":"flag","shape":{"kind":"point","x":26,"y":8},"objective_id":"o1","team_id":"t2"},{"id":"m3","type":"team_start","shape":{"kind":"point","x":6,"y":8},"team_id":"t1"},{"id":"m4","type":"team_start","shape":{"kind":"point","x":23,"y":8},"team_id":"t2"},{"id":"m5","type":"respawn","shape":{"kind":"point","x":2,"y":6},"team_id":"t1"},{"id":"m6","type":"respawn","shape":{"kind":"point","x":27,"y":6},"team_id":"t2"}]}]},
"Castle Defense":{"name":"Suggested map","grid":{"w":30,"h":18},"layers":[
 {"id":"zones","elements":[{"id":"z1","type":"game_zone","shape":{"kind":"rect","x":19,"y":5,"w":8,"h":8},"zone_id":"z1","team_id":"t2"},{"id":"z2","type":"game_zone","shape":{"kind":"rect","x":1,"y":6,"w":4,"h":6},"zone_id":"z2","team_id":"t1"}]},
 {"id":"structures","elements":[{"id":"s1","type":"wall","shape":{"kind":"line","points":[[19,8],[19,5],[27,5],[27,13],[19,13],[19,10]]}},{"id":"s2","type":"gate","shape":{"kind":"line","points":[[19,8],[19,10]]}}]},
 {"id":"markers","elements":[{"id":"m1","type":"team_start","shape":{"kind":"point","x":6,"y":9},"team_id":"t1"},{"id":"m2","type":"respawn","shape":{"kind":"point","x":2,"y":9},"team_id":"t1"},{"id":"m3","type":"team_start","shape":{"kind":"point","x":23,"y":9},"team_id":"t2"},{"id":"m4","type":"objective","shape":{"kind":"point","x":25,"y":9},"objective_id":"o1","team_id":null}]}]},
"Bridge Battle":{"name":"Suggested map","grid":{"w":24,"h":8},"layers":[
 {"id":"zones","elements":[{"id":"z1","type":"game_zone","shape":{"kind":"rect","x":4,"y":3,"w":16,"h":2},"zone_id":"z1"}]},
 {"id":"structures","elements":[{"id":"s1","type":"boundary","shape":{"kind":"line","points":[[4,3],[20,3]]}},{"id":"s2","type":"boundary","shape":{"kind":"line","points":[[4,5],[20,5]]}}]},
 {"id":"markers","elements":[{"id":"m1","type":"team_start","shape":{"kind":"point","x":2,"y":4},"team_id":"t1"},{"id":"m2","type":"team_start","shape":{"kind":"point","x":21,"y":4},"team_id":"t2"}]}]},
"King of the Hill":{"name":"Suggested map","grid":{"w":25,"h":17},"layers":[
 {"id":"zones","elements":[{"id":"z1","type":"game_zone","shape":{"kind":"rect","x":10,"y":6,"w":5,"h":5},"zone_id":"z1"}]},
 {"id":"structures","elements":[]},
 {"id":"markers","elements":[{"id":"m1","type":"capture_point","shape":{"kind":"point","x":12,"y":8},"objective_id":"o1"},{"id":"m2","type":"team_start","shape":{"kind":"point","x":3,"y":8},"team_id":"t1"},{"id":"m3","type":"team_start","shape":{"kind":"point","x":21,"y":8},"team_id":"t2"},{"id":"m4","type":"respawn","shape":{"kind":"point","x":1,"y":8},"team_id":"t1"},{"id":"m5","type":"respawn","shape":{"kind":"point","x":23,"y":8},"team_id":"t2"}]}]},
"Ring the Bell":{"name":"Suggested map","grid":{"w":28,"h":14},"layers":[
 {"id":"zones","elements":[]},{"id":"structures","elements":[]},
 {"id":"markers","elements":[{"id":"m1","type":"objective","shape":{"kind":"point","x":2,"y":7},"objective_id":"o1","team_id":"t1"},{"id":"m2","type":"objective","shape":{"kind":"point","x":25,"y":7},"objective_id":"o1","team_id":"t2"},{"id":"m3","type":"team_start","shape":{"kind":"point","x":5,"y":7},"team_id":"t1"},{"id":"m4","type":"team_start","shape":{"kind":"point","x":22,"y":7},"team_id":"t2"},{"id":"m5","type":"respawn","shape":{"kind":"point","x":2,"y":4},"team_id":"t1"},{"id":"m6","type":"respawn","shape":{"kind":"point","x":25,"y":4},"team_id":"t2"}]}]}}
```

- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Write failing import tests** in `BattleGameStarterImportTest` (`docs()` also returns the `map`; keep the existing tests):

```
testAnOlderImportIsUpdatedOnce
  import a doc without the eleven keys and without map, then the full one:
  second: Updated true, Skipped false, same Id; row has siege, youth_ok, duration_min, players_ideal_max; rev is 2; total_min recomputed
  activity rows: create, then update with detail 'amtgard_standard import'
  third: Skipped true, Updated false, rev still 2, no new activity row
testChildRowsAreLeftAlone                 team, objective and zone ids are the same before and after the update
testANewGameGetsItsMap                    layout_count 1, one row kind 'generic', base_field_id NULL, its team_id/objective_id/zone_id are this game's ids; activity still only 'create'
testAnOlderImportGainsItsMapOnce          import without map, then with: Updated true, layout_count 1; again: Skipped, layout_count 1
testAnExistingMapIsKept                   (review focus 5) a game with any map row: not replaced, not doubled
testAHeldGameKeepsItsHold                 (review focus 5) hold_by and visibility unchanged after an update
testARemovedStarterGameIsNotImportedAgain (review focus 5) also with changed data and a map: Skipped, row unchanged
testACaseOnlyFixIsApplied                 'red' to 'Red' inside rules_md gives Updated true
testStartersListsThem                     starters() has each title with id and summary, by title; not the removed one, not a player's own copy
```

- [ ] **Step 6: Run.** Expected: FAIL.
- [ ] **Step 7: Implement the update.** The match query also reads `status`. Not `active`: skip. Otherwise in one transaction (keep the named lock):
  1. `UPDATE battlegame SET <coreAssignments($clean['core'])> WHERE battlegame_id = N`, then at once `SELECT ROW_COUNT() AS n` with `fetchRow`. MariaDB answers 0 when nothing changed.
  2. `addStarterMap` when `$map !== null`.
  3. If step 1 changed something: `total_min` and `total_max` from `deriveTotals`, `rev = rev + 1`, `updated_at`, `updated_by`.
  4. If step 1 or 2 changed something: `logActivity('game', $id, max(0, $actorUid), 'update', 'amtgard_standard import')`, COMMIT, `Updated => true`. Else ROLLBACK and `Skipped => true`.

  `insertStandard` takes the map too and calls `addStarterMap` after `writeChildren`; every answer carries both flags.
- [ ] **Step 8: Implement `addStarterMap`.** If the game has any map row return `false`. Read the game's teams, objectives and zones `ORDER BY sort, <id>` and pair them by position with the keys in `$doc`; if a count differs return `false`. Replace the keys in `team_id`, `objective_id` and `zone_id`; build the document `{schema: 1, kind: 'layout', cell_ft: 5, grid, base: null, playable: null, layers, labels: [], annotations: []}`; validate with `BattleGameMap::validateLayout($doc, null, $refs)` and return `null` on errors. Insert with the column list `copyForGame` uses (`kind 'generic'`, `base_field_id NULL`, `needs_review 0`, `site_rules` as `create()` writes it for a map with no field, `rev 1`, `sort 0`), then `recountLayouts` and `recomputeRollUp`.
- [ ] **Step 9: CLI.** Pass `$bglImportEntry['map'] ?? null`. Print `UPDATED  $name (#ID)` when `Updated`. `--dry-run` also validates the map with placeholder ids and reports `INVALID` on errors. Update the docblock: "a game already there is brought up to date with this file; one an admin removed is not brought back".
- [ ] **Step 10: Implement `starters()`** and its wrapper; add `starters` to the model method list in `BattleGameAjaxTest`.
- [ ] **Step 11: Run** the three test files, `BattleGameLayoutTest.php`, `BattleGameCopyTest.php`, `BattleGameAuthorColumnScanTest.php`, `BattleGameOrgLayoutTest.php`, then `php tools/battlegame/import-starter-games.php --dry-run` (ten `OK`) and `--test` twice (second: ten `SKIPPED`). Do not run it against the site database.

---

### Task 8: Plans clean-up

**Files:**
- Modify: `T/script/battlegame-x-plan.js` (`listPage`, `drawEdit`, `drawItems`, `drawFill`, `drawNumbers`), `T/style/battlegame-x-plan.css`, `T/BattleGameX_plans.tpl:8,16`, `T/BattleGameX_plan.tpl`, `orkui/controller/controller.BattleGameX.php:215-262` (inside the CA-05 block)
- Test: `tests/js/battlegame-x-plan-opts.test.js`, `tests/js/battlegame-x-plan.test.js`, `tests/Integration/BattleGameXPlanTest.php`

**Interfaces:**
- Consumes: `model.BattleGame::viewer($uid)['park_id']` (the home park), endpoints `plan_update`, `plan_items_save`, `plan_fill`, unchanged.
- Produces: `cfg.homePark` (int, 0 when the home park is not in `cfg.parks`) and `cfg.runner` (bool) in both pages' config.

- [ ] **Step 1: Write failing tests.**

```js
// exported pure functions
P.defaultPark([{ id: 3 }, { id: 9 }], 9) === 9;  P.defaultPark([{ id: 3 }], 9) === 0;  P.defaultPark([], 0) === 0;
// detailsChanged(plan, form): true when title, plan_date, park_id or shared_with_park differ; '' equals null for the date
// saveSteps({ details: true, items: true }) deepEqual ['plan_update', 'plan_items_save']
// saveSteps({ details: false, items: true }) deepEqual ['plan_items_save'];  both false -> []
```

PHP: the plans page config has `homePark` equal to the viewer's park when they may log there, and 0 otherwise; the plan page config has `runner` true while the runner flag is on.

- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Controller.** Add both keys. `cards` comes from `cardLinks()`; add a `runnerLinks(): bool` next to it written the same way: `return isset(self::ROUTES['run']) && $this->BattleGameX->on('runner');`. Page title and shell title `Plans`; a new plan's page keeps its own title.
- [ ] **Step 4: One player count.** `Players expected` moves from the numbers card to the top of the page, above the games list, and stays in local storage as now. "Fill it for me" loses its own input and uses that number; with none it says `Say how many players you expect first.` and focuses the box.
- [ ] **Step 5: One save.** Remove "Save details". `Save the plan` (one button, sticky at the bottom of the page on phones, class `bgl-btn bgl-btn-primary bgx-big`) runs `saveSteps`: details first, then games. If the first fails nothing else is sent and its error shows. If only the second fails, say `The name and day were saved, the list of games was not: <error>`. On success `Saved.` Changing any detail marks the plan unsaved, and redrawing the list keeps what was typed in the details (hold the form values in `st.form`, not only in the inputs). Delete stays in the details card.
- [ ] **Step 6: Home park.** The new-plan form starts with `defaultPark(cfg.parks, cfg.homePark)` selected. "No park" stays available, and the sharing box stays unticked.
- [ ] **Step 7: Copy.** Context on the list page: `Line up the games for a day at the park, see how long they take and what to bring, and print a run sheet.` (unchanged). Heading "Plans".
- [ ] **Step 8: Run** the plan tests, `tests/Unit/BattleGameXPlanTest.php`, `BattleGameFeaturesCutTest.php`, the JS suite. Expected: pass.
- [ ] **Step 9: Look** at 390px: change the name and the order, press Save once, reload, both kept. Print preview still shows the run sheet without inputs.
