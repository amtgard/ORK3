# Battle Game Simplification: Wave 1 (Tasks 1 to 4)

Read Global Constraints and Decisions in `2026-12-22-battle-game-simplification.md` first. These four tasks run in parallel and share no file. `T/` is `orkui/template/default/`.

---

### Task 1: Launch flags, two new slots, four-item navigation

**Files:**
- Modify: `config.dist.php:141-153`, `config.dev.php:203-213`
- Modify: `system/lib/ork3/class.BattleGameFeatures.php` (SLOTS from line 26, `slots()` from line 78, the CA-04 and CA-09 blocks)
- Modify: `system/lib/ork3/class.BattleGameRunnerSlots.php`, `class.BattleGameKitSlots.php`, `class.BattleGamePlanSlots.php`
- Modify: `T/BattleGame_shell.tpl:27-36` and its docblock, `T/script/battlegame-x-kit.js` (`panel()`)
- Test: `tests/Unit/BattleGameFeaturesTest.php:64-77`, `tests/Unit/BattleGameFeaturesShellNavTest.php`, `tests/Integration/BattleGameXRunnerTest.php:110-115`, `tests/Integration/BattleGameXCardTest.php:165` (only if it breaks), `tests/Integration/BattleGameXKitTest.php`, `tests/Unit/BattleGameXKitTest.php`, `tests/js/battlegame-x-kit.test.js`

**Interfaces:**
- Produces: slot `game_view_primary`, called with the game page's context `{game, uid, slug}`. Prints the primary Run link, `id="bgx-run-link"`, classes `bgl-btn bgl-btn-primary`, text `Run this game`. Used by Task 9.
- Produces: slot `library_card_actions`, called once per card with `{game: {id: int, is_modifier: bool}, uid, scope, filters, route}`. Prints `<a class="bgl-btn bgl-btn-primary bgl-card-run" href="…BattleGameX/run/{id}">` with text `Run`, or nothing for a modifier. Used by Task 5.
- Produces: `game_view_actions` no longer holds the runner; only Game card and Add to plan remain (when on).
- Produces: nav keys `library`, `mine`, `fields` plus whatever `library_nav` prints. The shell still accepts sections `ours` and `saved` and highlights My games for them.

- [ ] **Step 1: Write the failing flag test.** In `BattleGameFeaturesTest`, replace `testEveryFlagIsDefinedInTheConfigFilesAndOnlyThereTheyShipOff` with `testEveryFlagIsDefinedInTheConfigFilesWithItsLaunchValue`. Keep the old test's way of reading the files, and assert for each name in `BattleGameFeatures::FLAGS`:

```php
$launch = ['card', 'random', 'runner', 'plan', 'kit'];
// config.dist.php: define('BGL_CA_X', true) for $launch, false for the rest
// config.dev.php:  define('BGL_CA_X', $bglCaOn) for $launch, $bglCaHeld for the rest
// config.test.php: define('BGL_CA_X', $bglCaOn) for all ten
$this->assertStringContainsString("\$bglCaHeld = \$bglCaOn && getenv('BGL_CA_HELD') === '1';", $dev);
```

- [ ] **Step 2: Write the failing nav tests** in `BattleGameFeaturesShellNavTest`:

```php
// visitor
['*Find']
// signed in, section 'mine', and the same for sections 'ours' and 'saved', with 'ours' => true and false
['Find', '*My games', 'Fields']
// all additions on: the entries after the first three are exactly what library_nav prints, and 'Plans' is one of them
$added = array_slice($entries, 3);
$this->assertCount(count(BattleGameFeatures::slots()['library_nav'] ?? []), $added);
$this->assertContains('Plans', $added);
$this->assertNotContains('Prop kit', $added);
```

For sections `ours` and `saved` also assert `aria-current="true"` on My games; for `mine` with no crumbs it is `aria-current="page"`.

- [ ] **Step 3: Write the failing slot tests.** In `tests/Integration/BattleGameXRunnerTest.php` change the existing check to render `game_view_primary`, and add `testRunIsOnEveryCardButNotOnAModifier`:

```php
$card = fn(int $id, bool $mod) => /* render slot */ 'library_card_actions' /* with */ ['game' => ['id' => $id, 'is_modifier' => $mod], 'uid' => 0];
// game 7:     contains 'BattleGameX/run/7"' and '>Run<' once, class bgl-card-run
// modifier 7: ''
// id 0:       ''
// game_view_primary with game.core.is_modifier = 1: ''
// runner off: both slots print ''
```

Use the render helper the file already uses for `game_view_actions`.

- [ ] **Step 4: Run the three files.** Expected: the new assertions fail.

- [ ] **Step 5: Implement flags.** In `config.dist.php` set the five launch lines to `true` and replace "One switch each; they ship OFF." with "One switch each. Five ship on; the rest are held back. Plan and kit need their migrations (db-migrations/2026-12-15e and 2026-12-15h) first." In `config.dev.php` add, under `$bglCaOn`:

```php
// Held back at launch, off here too so the local site looks like the live one. BGL_CA_HELD=1 turns them on.
$bglCaHeld = $bglCaOn && getenv('BGL_CA_HELD') === '1';
```

and use it for NARRATE, COLLECTIONS, FEEDBACK, HINTS and EXPORT. Leave `config.test.php` alone.

- [ ] **Step 6: Implement slots.** Add `game_view_primary` and `library_card_actions` to `SLOTS`. In the CA-04 block of `slots()`, replace the runner's `game_view_actions` entry with `game_view_primary` => `[BattleGameRunnerSlots::class, 'primary']` and `library_card_actions` => `[BattleGameRunnerSlots::class, 'card']`. In `BattleGameRunnerSlots` rename `actions` to `primary` (same share-slug rule; return `''` when `game.core.is_modifier` is truthy) and add `public static function card(array $ctx): string`. Icon for both: `fas fa-stopwatch` with `aria-hidden="true"`. Update the class docblock.

- [ ] **Step 7: Implement nav.** In `BattleGame_shell.tpl` the items become:

```php
$items = ['library' => ['Find', /* unchanged address */]];
if ($uid > 0) {
	$items['mine']   = ['My games', UIR . 'BattleGame/index&scope=mine'];
	$items['fields'] = ['Fields', /* unchanged address */];
}
// Our games and Saved are tabs of My games: their pages highlight it.
$navKey = in_array($s['section'], ['ours', 'saved'], true) ? 'mine' : $s['section'];
```

Use `$navKey` for the highlight; `aria-current` is `page` only when `$exact` and `$navKey === $s['section']`, else `true`. Pass `$navKey` as `section` in `$ctx`. Change the crumb and page wording nowhere else. In `BattleGamePlanSlots::nav` the label becomes `Plans`. Delete `BattleGameKitSlots::nav` and its `library_nav` line in the CA-09 block.

- [ ] **Step 8: Kit entry in suggestions, test first.** In `tests/js/battlegame-x-kit.test.js` add tests for a new pure function exported beside `kindsOf`:

```js
// kitNote(kit, ticked) -> {text, link} | null
assert.deepEqual(K.kitNote({ items: [{ kind: 'flag' }], canEdit: false }, true), { text: "Props we have are ticked from your park's kit. ", link: 'See the kit' });
assert.deepEqual(K.kitNote({ items: [{ kind: 'flag' }], canEdit: false }, false), { text: 'Your park keeps a kit. ', link: 'See the kit' });
assert.deepEqual(K.kitNote({ items: [], canEdit: true }, false), { text: '', link: 'Tell us what props your park has' });
assert.equal(K.kitNote({ items: [], canEdit: false }, false), null);
```

Then implement it, store `canEdit: !!r.can_edit` in `kits[park]`, make `note(k)` draw from `kitNote`, and call `note` after loading in the empty-kit case too.

- [ ] **Step 9: Run** the six test files above plus `tests/Unit/BattleGameFeaturesCutTest.php` and `tests/Integration/BattleGameXCollectionsTest.php`. Expected: pass. Report, do not fix, any failure in a file you do not own.

**Accept when:** a fresh `config.dist.php` install shows Find, My games, Fields and Plans to a signed-in player, and Find to a visitor.

---

### Task 2: Link-only sharing and best-fit default sort

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php:610-669` (beside `shareProblems`), `:799-803` (sort in `normalizeFilters`), `:3080-3093` (`shareRefusal`), `:3245` (`setShareLink`)
- Modify: `T/script/battlegame-core.js:318-343` and the module's export list
- Test: `tests/Unit/BattleGameShareTest.php`, `tests/Unit/BattleGameSearchPureTest.php:214-230`, `tests/Integration/BattleGameShareTest.php`, `tests/js/bgl-core.checklist.test.js`

**Interfaces:**
- Produces PHP `public static function linkProblems(array $doc): array`, same row shape as `shareProblems`: `[['field' => string, 'message' => string], …]`.
- Produces JS `linkProblems(doc)` returning `[{field, message}]`, exported from battlegame-core.
- Produces: `normalizeFilters(['players' => 14])['sort'] === 'fit'`. Task 5 relies on it.

- [ ] **Step 1: Write failing unit tests**, the same cases in PHP and JS:

```
linkProblems({})                                   -> fields core.title, core.summary, core.rules_md, in that order
messages: 'Add a title.' / 'Add the objective in one line.' / 'Write the rules text.'
linkProblems(title, summary, rules_md filled)      -> []
linkProblems(rules_md = "  \n ")                   -> [core.rules_md]
linkProblems(is_modifier = 1, title, summary)      -> [core.rules_md]
shareProblems(title, summary, rules_md only)       -> still lists modes, players_min, team_structure, lives_mode, respawn_trigger, objectives
```

- [ ] **Step 2: Write failing sort tests** in `BattleGameSearchPureTest`:

```php
$n = fn(array $raw) => BattleGame::normalizeFilters($raw)['sort'];
$this->assertSame('recent', $n([]));
$this->assertSame('fit', $n(['players' => '14']));
$this->assertSame('fit', $n(['players' => '14', 'sort' => '']));
$this->assertSame('recent', $n(['players' => '14', 'sort' => 'recent']));
$this->assertSame('title', $n(['players' => '14', 'sort' => 'title']));
$this->assertSame('recent', $n(['sort' => 'fit']));
$this->assertSame('fit', $n(['players' => '14', 'sort' => 'nonsense']));
$this->assertSame('recent', $n(['players' => '0']));
```

The existing idempotence test must still pass.

- [ ] **Step 3: Write failing integration tests** in `tests/Integration/BattleGameShareTest.php`:

```php
public function testALinkNeedsOnlyTitleSummaryAndRules(): void
{
    $id = $this->game($this->o['owner'], ['summary' => 'BGLTEST one line', 'rules_md' => 'BGLTEST rules']);
    $on = $this->bg()->setShareLink($id, $this->o['owner'], 'on');
    $this->assertSame(0, $on['Status']);
    $this->assertNotNull($this->bg()->getBySlug($on['Slug']));
    // Review focus 4: the other levels keep their rules, and the link outlives the refusal.
    $park = $this->bg()->setVisibility($id, $this->o['owner'], 'park');
    $this->assertSame(1, $park['Status']);
    $this->assertContains('modes', array_column($park['Problems'], 'field'));
    $this->assertNotNull($this->bg()->getBySlug($on['Slug']));
}

public function testALinkWithoutRulesIsRefusedAndSaysWhatIsMissing(): void
// Status 1, Error 'Add these before making a link:', Problems fields === ['core.rules_md']

public function testALinkStillPassesTheLanguageCheck(): void
// rules_md containing self::badWord(): Status 1, Error === ProfanityFilter::ERROR_MESSAGE
```

- [ ] **Step 4: Run all four files.** Expected: the new tests fail.
- [ ] **Step 5: Implement `linkProblems` in both languages.**
- [ ] **Step 6: Implement the refusal.** `private function shareRefusal(int $gameId, bool $linkOnly = false): ?array`: with `$linkOnly` it uses `linkProblems` and the error `Add these before making a link:`. The language check and `BattleGameLayout::textsRefusal` run in both cases. `setShareLink` passes `true`.
- [ ] **Step 7: Implement the sort rule.** The automatic value is `$f['players'] !== null ? 'fit' : 'recent'`, used when `sort` is absent, empty or not in the list, or is `fit` without players.
- [ ] **Step 8: Check callers.** Run `grep -rn "'players'" system/lib/ork3/class.BattleGame*.php orkui/controller/controller.BattleGame*.php`. A caller that sets `players` without `sort` and relied on newest-first must now pass `'sort' => 'recent'`; name in your report any that lives in a file you do not own.
- [ ] **Step 9: Run** the four files and `tests/Integration/BattleGameSearchTest.php`, `BattleGameCopyTest.php`, `BattleGameAjaxTest.php`, `BattleGameLinkOffAndAdminReadTest.php`, `BattleGameLayoutFieldNameTest.php`. Expected: pass. An older test asserting that a link is refused for a missing mode or objective now describes the old rule: update it if it is in a file you own, else report it.

---

### Task 3: Two nouns, Field and Map

**Files:**
- Modify: `system/lib/ork3/class.BattleGameLayout.php`, `class.BattleGameField.php`, `class.BattleGameCard.php:636,651`, `class.BattleGameExport.php:71,227`, `class.BattleGameCatalog.php:383-408` (the `structure` label)
- Modify: `orkui/controller/controller.BattleGame.php:346,409,475,505,517,530,546,566-608`
- Modify: `T/BattleGame_field.tpl`, `T/BattleGame_fields.tpl`, `T/BattleGame_map.tpl`, `T/BattleGame_fit.tpl`, `T/BattleGameX_card.tpl`, `T/Parknew_index.tpl:1376`, `T/Kingdomnew_index.tpl:989`
- Modify: `T/script/battlegame-field-view.js:237`, `T/script/battlegame-fit.js:261,317,497`, `T/script/battlegame-layouts.js:53,56,170,178,180`, `T/script/battlegame-x-card.js:31`
- Regenerate: `tests/fixtures/battlegame-maps/catalog-map.json`, `tests/fixtures/battlegames/catalog.json`
- Create: `tests/Unit/BattleGameWordingTest.php`
- Test: `tests/Integration/BattleGameLayoutAjaxTest.php`, `BattleGameLayoutTest.php`, `BattleGameFieldTest.php`, `BattleGameFieldAjaxTest.php`, `BattleGameFieldPagesTest.php`, `BattleGameFeaturesRealControllerSmokeTest.php`, `tests/Integration/BattleGameXCardTest.php` is **Task 1's**: report breaks there

Not yours: `bgm-*.js` and `class.BattleGameFit.php` (Task 4), `BattleGame_shell.tpl` (Task 1), `BattleGame_index.tpl` (Task 5), `battlegame-edit-layouts.js` (Task 6).

**Interfaces:**
- Produces: message `Map not found.` (was `Layout not found.`), and the catalogue label `Building` for field element `structure`. Tasks 4 and 6 rely on them.
- Unchanged: every route, action name, JSON key, class, id, DB name, activity `action` value.

**Word rules**

| Old, as a user reads it | New |
|---|---|
| field template(s), field base | field(s) |
| layout(s) | map(s) |
| generic layout, generic playfield, playfield | a map with no field |
| Layout Editor | Map editor |
| Edit/New Field Template | Edit field / New field |
| Battle Game Field Templates | Fields |
| Field templates of this park (kingdom) | Fields of this park (kingdom) |

Fixed sentences, where the word swap alone reads badly:

| Where | New copy |
|---|---|
| Layout `create()`, name missing | `Give the map a name.` |
| Layout `create()`, generic with a field | `A map with no field can't be drawn on one.` |
| Layout, second generic | `This game already has a map with no field.` |
| Layout, seventh | `A game can have up to 6 maps.` (keep the number from `LIMITS`) |
| Field, version limit | `This field has too many versions; clone it to start fresh.` |
| Field, daily limit | keep the sentence, `field templates` becomes `fields` |
| `fit()` with no maps | `This game has no maps, so there is nothing to check against your field. You can copy the game from its page.` |
| Fields page context | `A field is your site as it always looks: the edges, trees, paths and no-go areas. Draw it once, then draw games on it.` |
| Fields page button | `New field` |
| Game page section heading (`battlegame-layouts.js`) | `Map` for one, `Maps` for more; tablist label `Maps` |

- [ ] **Step 1: Write the failing wording test.** `BattleGameWordingTest::testNoUserFacingOldNouns`, a data provider over `glob()` of `T/BattleGame*.tpl`, `T/script/battlegame*.js`, `T/script/battlegame-map/*.js`, `system/lib/ork3/class.BattleGame*.php` and `orkui/controller/controller.BattleGame*.php`, less a `PENDING` constant of files other tasks still own: `BattleGame_shell.tpl`, `BattleGame_index.tpl`, `BattleGame_edit.tpl`, `BattleGame_game.tpl`, `battlegame-index.js`, `battlegame-edit.js`, `battlegame-edit-layouts.js`, `battlegame-core.js`, `battlegame-view.js`, `bgm-*.js`, `class.BattleGameFit.php`, `class.BattleGame.php`. Do not write an addition's file name in this test (the cut test forbids it); the globs reach them. For PHP use `token_get_all` and look only at `T_CONSTANT_ENCAPSED_STRING`, `T_ENCAPSED_AND_WHITESPACE` and `T_INLINE_HTML` (with tags, attributes other than `aria-label`, `placeholder` and `data-tip`, and HTML comments removed). For JS strip comments and take quoted strings. A string is user-facing when it contains a space and a match of `/\b(field (template|base)s?|playfields?|layouts?)\b/i`, and is not SQL (`/\b(SELECT|INSERT|UPDATE|DELETE|FROM|WHERE)\b/`), not a bare class list (`/^[a-z0-9 _-]*(bgl|bgm|bgx|bgf)-/`), and not an activity key. Assert the list of offenders is empty; print `file:line: string`.
- [ ] **Step 2: Run it.** Expected: FAIL with a list close to the anchors above. `class.BattleGameLayout.php` alone has about 30 (lines 24, 237-325, 418, 472, 516, 543-682, 698, 761, 813, 836, 850, 878, 902, 909, 1298, 1401).
- [ ] **Step 3: Change the strings** by the two tables. Change copy only, never keys, SQL or comments about internals.
- [ ] **Step 4: Relabel** `structure` to `Building` in `FIELD_ELEMENT_TYPES` and regenerate both fixtures with the two commands in Global Constraints. `git diff --stat` on the fixtures shows one changed label each (plus any earlier uncommitted changes).
- [ ] **Step 5: Update assertions** in the integration files you own: `Layout not found.` becomes `Map not found.`, the version-limit message as above, page titles in the smoke test.
- [ ] **Step 6: Run** the new test, the integration files you own, `tests/Unit/BattleGameMapTest.php`, `BattleGameCatalogTest.php`, `BattleGameFieldPureTest.php`, `BattleGameXExportTest.php` and `node --no-maglev --test tests/js/*.test.js`. Expected: pass. Also run `BattleGameFeaturesCutTest.php`. Report failures in files you do not own.
- [ ] **Step 7: Look** at `BattleGame/fields` as `_test` (login lock), at 390px: headings and buttons read "Field", nothing wraps badly.

---

### Task 4: Map editor starts simple

**Files:**
- Modify: `T/script/battlegame-map/bgm-core.js` (new function near `addElement`; copy at `:1799`, `:1807`; exports)
- Modify: `T/script/battlegame-map/bgm-editor.js`: `:28-60`, `:91-100`, `:126`, `:185-235`, `:761-793`, `:828-850`, `:1094-1150`, `:1190-1202`, `:1230`, `:1356`, `:1411`, `:1438`
- Modify: `T/script/battlegame-map/bgm-render.js:914` (`Layout map, ` becomes `Game map, `)
- Modify: `system/lib/ork3/class.BattleGameFit.php:83,101` and `tests/fixtures/battlegame-maps/site-conflicts.json:1059`
- Modify: the map editor stylesheet that defines `.bgm-palgroup` (find it with `grep -rln "bgm-palgroup" orkui/template/default/style`)
- Create: `tests/js/bgm-core.starts.test.js`, `tests/js/bgm-editor.palette.test.js`
- Test: `tests/js/bgm-core.fit-rules.test.js`, `bgm-render*.test.js`, `tests/Unit/BattleGameFitTest.php`

**Interfaces:**
- Produces `Core.placeStarts(doc, teamIds, roles)`: returns a new document with four markers, or `null`. `teamIds` is two ids; `roles` is `Core.cellRoles(doc)`.
- Produces `Core.PALETTE_BASIC = { field: [...], layout: [...] }`, armed keys shown outside "More".
- Keeps every `data-armed` value, so existing selectors work once "More" is open.

- [ ] **Step 1: Write failing tests** for `placeStarts` in `bgm-core.starts.test.js`. Configure Core with the `catalog-map.json` fixture as `bgm-core.layout.test.js` does, and build empty map documents of a given size. Expected `[type, team, x, y]`:

```
30x16, no field -> [team_start,1,5,7] [team_start,2,24,7] [respawn,1,1,7] [respawn,2,28,7]
8x20            -> [team_start,1,3,4] [team_start,2,3,15] [respawn,1,3,1] [respawn,2,3,18]
on fixture field-valid-l-shape.json -> [6,7] [17,5] [3,7] [20,5] in the same order, and Core.newProblems(before, after) is []
30x16: layoutWarnings has no spawns_close
9x9, 4x4        -> null (fewer than 10 open squares along the longer side)
one team id, three team ids, no playable square -> null
a marker already on (5,7) -> team 1's start is on another square
the input document is unchanged (deepEqual with a copy taken before)
```

- [ ] **Step 2: Run.** Expected: FAIL, `placeStarts is not a function`.
- [ ] **Step 3: Implement `placeStarts`.** The algorithm:

```js
// open(x,y): inside the grid, roles.playable and not roles.nogo.
// Box = bounds of open squares; the long axis runs from lo to hi, mid is the centre of the other axis (not rounded).
// hi - lo + 1 < 10 -> null.
// step = max(2, round((hi - lo) * 0.15))
// targets in order: team_start A at lo+1+step, team_start B at hi-1-step, respawn A at lo+1, respawn B at hi-1; all at mid.
// Each goes on the open square nearest its target (squared distance, scanning y then x, first wins),
// skipping squares already used here or by any marker in the document.
// Add with addElement(d, 'markers', { type, shape: { kind: 'point', x, y }, team_id }).
```

- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Write failing palette tests** in `bgm-editor.palette.test.js`:

```js
assert.deepEqual(Core.PALETTE_BASIC.field, ['role:playable', 'role:nogo', 'type:features:tree', 'type:terrain:water', 'type:features:structure', 'type:features:path']);
assert.deepEqual(Core.PALETTE_BASIC.layout, ['type:markers:team_start', 'type:markers:respawn', 'type:structures:wall', 'type:structures:cone', 'type:zones:out_of_bounds']);
// every entry names a type that exists in the catalogue fixture
```

- [ ] **Step 6: Implement the palettes.**
  - `S.palClosed` starts as `{ More: true }`, so "More" is closed on first open and remembers a change like the other groups.
  - **Field editor** (`buildPaletteGroups`): a first group titled `Draw` with, in order: Playable, No-go, Trees (arms `type:features:tree`), Water, Building, Path, Label. Label is a `bgm-palitem` button with `data-armed="tool:label"` that selects the existing label tool. One group `More` holds everything else, with small subheadings `Ground` and `Features` (`<p class="bgm-palsub">`). The hint becomes `Walls and cones for a game go on its map.` and sits at the end of More.
  - **Game map editor** (`buildLayoutPalette`): per team, a group with only its start and respawn; then `Objectives`; then the game's own `Zones`; then `Boundaries` with Wall, Cone and Out of bounds. `More` holds spawn and base per team, zone markers, field edge, gate, barricade, item, reeve, monster start, safe zone, dead zone, rough, water, woods and hill. A team with neither start nor respawn types is still listed.
  - Layers: its panel section starts closed, on phones and desktop. Checks and Selection keep their present state.
- [ ] **Step 7: "Place both starts and respawns".** In the game map editor only, above the first palette group: a button `id="bgm-place-starts"`, class `bgl-btn`, text `Place both starts and respawns`. It shows when the game has exactly two teams and the document has no `team_start` and no `respawn` marker, and is rebuilt with the palette. On click: `Core.placeStarts(store.doc(), [teams[0].id, teams[1].id], Core.cellRoles(store.doc()))` with teams in `sort` order; commit as one step labelled `Place starts and respawns`; then say `Placed. Drag them where you want them.` through the editor's status line. On `null` say `This map is too small to place them for you. Place them by hand.` Hide it for a read-only viewer.
- [ ] **Step 8: Copy.** Apply Task 3's word rules to every user-facing string in the three `bgm-*` files. Fixed ones: `Mirror the map`, `Mirror the whole map…`, strip label `Field`, the start dialog says "field" where it said "field template". In step with PHP and the fixture: `This map will be marked 'no …` and `Cap this map at N players.`
- [ ] **Step 9: Run** `node --no-maglev --test tests/js/*.test.js` and `tests/Unit/BattleGameFitTest.php`, `BattleGameMapTest.php`, `BattleGameMapColorsCssTest.php`. Expected: pass.
- [ ] **Step 10: Look** (login lock): a new field and a new map on a two-team game, at 390px and 1280px, both themes. The basic palette needs no scrolling at 1280px; "Place both starts" adds four markers and one Undo removes all four.
