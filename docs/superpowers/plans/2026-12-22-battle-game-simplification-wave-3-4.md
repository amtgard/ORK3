# Battle Game Simplification: Waves 3 and 4 (Tasks 9 to 12)

Read Global Constraints and Decisions in `2026-12-22-battle-game-simplification.md` first. Tasks 9 and 10 (wave 3) run in parallel, then Tasks 11 and 12 (wave 4). `T/` is `orkui/template/default/`.

---

### Task 9: Game page

**Files:**
- Modify: `T/BattleGame_game.tpl` (567 lines; anchors `:116`, `:162-184`, `:214-262`, `:278-558`), `T/script/battlegame-view.js:20-160,424`, `T/script/battlegame-layouts.js` (only if the new order breaks it)
- Modify: `T/style/battlegame.css`, `T/style/battlegame-print.css`
- Create: `tests/Integration/BattleGameGamePageTest.php`
- Test: `tests/Integration/BattleGameFeaturesPagesTest.php` (slot sites)

**Interfaces:**
- Consumes: slot `game_view_primary` (Task 1); link errors `Add these before making a link:` with `Problems` (Task 2).
- Produces for Task 12: `#bgl-share-jump` and `<details id="bgl-more-actions">` holding `#bgl-fit`, `#bgl-print`, `#bgl-unshare`, `#bgl-link-off-mod`, `#bgl-remove`, `#bgl-restore`, `#bgl-delete` and the `game_view_actions` slot. All present ids stay.

**Order of the page**

1. Shell. Header action: only `Edit` (keepers). Print moves to More.
2. Summary, removed notice, hold banner, link note.
3. Action card:

```php
<div class="bgl-actions">
<?php bgl_slot('game_view_primary', $bglCtx) ?>
	#bgl-save                 "Save" / "Saved" (count badge as now)
	#bgl-copy-owner, #bgl-copy    "Copy"; select as now when there is more than one place
	<a class="bgl-btn" id="bgl-share-jump" href="#bgl-share">Share</a>   (only when the share panel is on the page)
</div>
<details class="bgl-more-actions" id="bgl-more-actions"><summary class="bgl-btn">More</summary>
	<div class="bgl-actions">
		#bgl-fit, #bgl-print, #bgl-unshare, #bgl-link-off-mod, #bgl-remove, #bgl-restore,
<?php bgl_slot('game_view_actions', $bglCtx) ?>
		#bgl-delete (last)
	</div>
</details>
<div class="bgl-play" id="bgl-play" hidden></div>
```

   Conditions for each button are the present ones. `Release` stays in the hold banner.
4. My credits.
5. `.rp-body`: the main column (`.rp-table-area`) first in the DOM, then `.rp-sidebar`. Side by side at desktop widths with the side column on the right.
   Main column: `game_view_top` slot; text sections in the order setup, rules, win, safety, description, reeve, balance, flavor; the stat row; the summary line and facts; then teams, roles, objectives, restrictions, props, objects, zones, staff, variants, the notes slots, `#bgl-layouts`, history. Slots `game_view_stats`, `game_view_props` and `game_view_credit` stay beside the blocks they follow today.
   Side column: share, move, about.
6. The fact now labelled `Field` becomes `Space` (it is a size, not a site). Change both places (`:116`, `:164`).

- [ ] **Step 1: Write failing tests** in `BattleGameGamePageTest`, rendering as `BattleGameFeaturesPagesTest::core('game', …)` does:

```
testRulesComeBeforeStatsAndFacts          '>Rules</h2>' before 'rp-stats-row' and before the facts list; '>Setup</h2>' before '>Rules</h2>'
testTheShareColumnFollowsTheMainColumn    'class="rp-table-area' before 'id="bgl-share"' inside .rp-body
testAKeeperHasShareAndDeleteUnderMore     id="bgl-share-jump" before id="bgl-more-actions"; id="bgl-delete" after it
testAReaderHasNoShareAndNoDelete          neither id; Save and Copy present
testAVisitorSeesNoEmptyActionCard         signed out, additions off: no empty .bgl-actions; More holds Print
testUseAtMyFieldNeedsAMap                 id="bgl-fit" absent without a map, present with one
testHeldGameKeepsItsRelease               can_release: id="bgl-release" outside More
```

That a modifier has no Run button is already pinned in Task 1; core tests must not name an addition's route. Add `game_view_primary` to the `game` slot sites in `BattleGameFeaturesPagesTest`.

- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Re-order the template.** Move blocks whole; do not rewrite their insides.
- [ ] **Step 4: Script.** `#bgl-save` toggles `Save` / `Saved`. A click on `#bgl-share-jump`, or opening the page with `#bgl-share`, scrolls to the panel (smooth unless `prefers-reduced-motion`) and focuses its heading (`tabindex="-1"`). A failed link request shows its problems in `#bgl-share-problems` with the same links to form sections that a failed visibility change gets. Hint under "Share by link": `Anyone with the link can read this game, even if they are signed out. A link needs only a title, a summary and the rules text.`
- [ ] **Step 5: Styles.** `.bgl-more-actions[open] > .bgl-actions { margin-top: 8px; }`; the summary looks like a button and has no default marker. On phones Run takes a full row (`flex: 1 0 100%`). In print hide `.bgl-more-actions`; the rules still print first.
- [ ] **Step 6: Run** the two test files, `BattleGamePrintStylesheetTest.php`, `BattleGameFeaturesCutTest.php`, `BattleGameModerationTest.php`, `BattleGameXCardTest.php`, `BattleGameXRunnerTest.php`, the JS suite. Expected: pass.
- [ ] **Step 7: Look** at 390px and 1280px, both themes, as the keeper of the `_test` game (id 1) and signed out on a public game. Rules heading is reachable in the first two phone screens; Print from More opens the print view.

---

### Task 10: Quick add and "Start from"

**Files:**
- Modify: `orkui/controller/controller.BattleGame.php:177-206` (`create`) and the route list in its docblock
- Create: `T/BattleGame_new.tpl`, `T/script/battlegame-quick.js`, `T/style/battlegame-quick.css`
- Create: `tests/js/battlegame-quick.test.js`, `tests/fixtures/battlegames/quick-docs.json`, `tests/Unit/BattleGameQuickDocTest.php`, `tests/Integration/BattleGameQuickAddTest.php`
- Test: `tests/Integration/BattleGameFeaturesRealControllerSmokeTest.php:283,557,584,930`

**Interfaces:**
- Consumes: `BattleGameAjax/create` (`game` JSON, `owner_type`, `owner_id`; answers `id`, `rev`), `BattleGameAjax/set_visibility` (`id`, `visibility`), `BattleGameAjax/copy` (`id`, `owner_type`, `owner_id`; answers `url`); `BattleGame->starters()` (Task 7); `C.seedTeams`, `C.defaultParams`, `C.shareProblems`, `C.parseOwnerKey`, `C.csrfToken`, `C.draftRead` from battlegame-core.
- Produces `window.BglQuick` / `module.exports` with `toDoc(answers, C, catalog)`, `missing(answers)` and `start(window)`.

**Routes.** `BattleGame/create` is the quick page (`BattleGame_new.tpl`, title `New Battle Game`). `BattleGame/create/full` is the present form, unchanged. Both keep the login redirect (to their own address), the read-only refusal and the `owner=park:12` preset. The quick page's config is `formConfig($uid, null)` plus `preset_owner`, `starters` (from the model) and `home_park` (`{id, name}` or null, from `viewer($uid)['park_id']` and `park_name`).

**Page**, one column, inside the shell (`section` `mine`, crumbs `My games` then `New game`):

| Control | Copy and rules |
|---|---|
| `#bglq-start` select | Label `Start from`. First option `Blank`, then `Like <title>` per starter. Hidden when there are none. Choosing one shows its summary and a button `#bglq-copy` `Make my copy` and hides the rest of the form |
| `#bglq-draft` note | Only when `C.draftRead(localStorage, null)` finds a draft: `You have an unsaved game on this device.` with link `Continue it` to `create/full` |
| `#bglq-title` | `Name`, max 120, required |
| `#bglq-summary` | `In one line`, hint `What do players try to do?`, max 300 |
| `#bglq-rules` textarea | `How do you play?`, 6 rows, max 20000 |
| `#bglq-players` number | `Fewest players`, 1 to 2000, `inputmode="numeric"` |
| `teams` radios | `Teams`: `Two teams`, `Everyone for themselves`, `Attack and defend`, `Other` (shows select `#bglq-teams-kind` with the seven other `TEAM_STRUCTURES` labels) |
| `deaths` radios | `When you die`: `One life`, `Count, then come back` (shows `#bglq-count`, `Count to`, starts at 30), `Other` (shows `#bglq-deaths-other`, `Say how`, max 120, and select `#bglq-back`, `How do they come back?`) |
| `win` radios | `How do you win?`: `Last standing`, `Capture the flag`, `Points`, `Hold a place`, `Other` (shows `#bglq-win-other`, `Say how`, max 300) |
| `mode` radios | `What do you play it as?`: the first four `MODES` (Ditch, Militia, Full class no magic, Full class) by catalogue label, then `Other` (shows select `#bglq-mode-kind` with the remaining modes) |
| `#bglq-owner` select | Only when there is more than one owner; `Who keeps this game?`, as on the full form |
| Buttons, sticky on phones | `Save and share with my park` (primary, `#bglq-share`), `Save` (`#bglq-save`), link-style button `Add more detail` (`#bglq-more`) |

Radios are drawn as tap targets: real `<input type="radio">` inside a label, in a `<fieldset>` with a `<legend>`, `min-height: var(--bgl-row-h)`, selected state from `:has(input:checked)` plus a visible radio dot, so it also works without `:has`. None is preselected.

`Save and share with my park` shows when the chosen owner is the player and they have a home park, or when the owner is a park (then it reads `Save and share with <park>`). It is hidden for a kingdom owner. With it hidden, Save is primary.

**`toDoc` mapping**

| Answer | Fields |
|---|---|
| always | `core.title`, `summary`, `rules_md` (trimmed), `players_min`, `count_basis: 'total'` |
| teams `two`, `ffa`, `attack` | `team_structure` `two_team`, `free_for_all`, `asymmetric_attack_defense` |
| teams `other` | `team_structure` = the select's key |
| teams, every case | `teams` = `C.seedTeams(structure).teams` (roles are not sent) |
| deaths `one` | `lives_mode: 'single'`, `respawn_trigger: 'none'` |
| deaths `count` | `lives_mode: 'unlimited'`, `respawn_trigger: 'count'`, `respawn_seconds: N`, `respawn_location: 'base'` |
| deaths `other` | `lives_mode: 'custom'`, `lives_note` = text, `respawn_trigger` = select: `instant`, `next_round`, `on_reset`, `killer_killed`, `leader_event`, `objective_event`, `prison_rescue`, `none` (catalogue labels) |
| win `last` | `win_metric: 'last_standing'`; objective `last_player_standing` when teams is `ffa`, else `elimination` |
| win `flag` | objective `capture_flag` |
| win `points` | `win_metric: 'points'`; objective `custom`, `description: 'Score more points than the other side.'` |
| win `hold` | `win_metric: 'hold_time'`; objective `timed_hold` |
| win `other` | objective `custom`, `description` = text |
| mode | `modes: [{mode, fit: 'designed'}]` |

Each objective row is `{key: 'n3', type, role: 'win', team_id: null, label: '', params: {...C.defaultParams(type, catalog), ...own}}`. Unanswered questions leave their fields out. While planning, 116 combinations of this mapping passed PHP validation, `shareProblems` and the consistency checks with nothing dropped.

- [ ] **Step 1: Write failing JS tests** in `battlegame-quick.test.js`. Build the 60 combinations of teams (two, ffa, attack, other with `multi_team`) x deaths (one, count 30, other with `next_round`) x win (all five), and the 56 of teams other (seven kinds) x deaths other (eight triggers) with win last. For each: `C.shareProblems(doc)` is `[]`, `C.consistencyErrors(doc.core, doc.modes)` is `{}`, `C.consistencyWarnings(doc, cat)` is `[]`. Assert three documents exactly, and that the file `quick-docs.json` (`[{answers, doc}]`) equals `toDoc` for every entry. Also:

```
missing({title: ''}) -> ['title'];  missing(all answered) -> []
missing for sharing lists every unanswered question in page order: summary, rules, players, teams, deaths, win, mode, and the shown "Other" boxes
toDoc({title: 'Only a name'}) -> {core: {title: 'Only a name', count_basis: 'total'}, modes: [], objectives: [], teams: []}
```

- [ ] **Step 2: Write the failing PHP test** `BattleGameQuickDocTest`: for every entry of `quick-docs.json`, `BattleGameCatalog::validateDocument($doc, [])` has no errors, every posted core key survives unchanged, `BattleGame::shareProblems` is `[]`.
- [ ] **Step 3: Write failing page tests** in `BattleGameQuickAddTest`:

```
create: contains id="bglq-title", not id="bgl-form";  create('full'): the reverse
create with owner=park:A as its officer: preset kept; as someone else: ignored
starters: an imported starter game is an option 'Like …'; none imported: no id="bglq-start"
no home park: no id="bglq-share"
read-only account: the refusal text on both
a quick document saved through BattleGame::create, then setVisibility(id, uid, 'park'): both Status 0
```

- [ ] **Step 4: Run.** Expected: FAIL.
- [ ] **Step 5: Implement the controller and template.** Load `battlegame-core.js` then `battlegame-quick.js`; link `reports.css`, `battlegame.css`, `battlegame-print.css`, `battlegame-quick.css`.
- [ ] **Step 6: Implement the script.**
  - **Save** needs only a name. It creates and goes to `BattleGame/game/{id}`.
  - **Save and share** first checks `missing`; if something is, it shows `Answer these to share it:` with a list linking to each control, focuses the first, and offers `Or save it for now and share later.` Then `create`, then `set_visibility` `park`, then the game page.
  - **Add more detail**: with a name, save and go to `BattleGame/edit/{id}`; without one, go to `create/full` (keeping `owner=`).
  - **Make my copy** posts `copy` with the chosen owner and goes to `url`.
  - Buttons are disabled while a request runs. Warn before leaving with typed text.
  - Field errors from the server show beside their control when it has one, else in the status line. A csrf refusal retries once with the fresh token, as `battlegame-edit.js` does.
- [ ] **Step 7: Pin review focus 2** in `battlegame-quick.test.js`, with a stub `fetch` and a small fake DOM:

```
two clicks on Save and share before the first answer -> one create request
create ok, set_visibility fails -> no second create; status 'Saved, but not shared yet: <error>'; a link 'Open the game' to BattleGame/game/{id}; pressing Save and share again sends only set_visibility
create fails -> typed answers stay, buttons enabled again
```

- [ ] **Step 8: Smoke test file.** Add `BattleGame/create/full` beside `BattleGame/create` at the four anchors.
- [ ] **Step 9: Run** all of the above, `BattleGameFeaturesCutTest.php`, `BattleGameEnabledHelperTest.php`, `BattleGamePhp81CompatTest.php`, `BattleGamePrintStylesheetTest.php`, the JS suite. Expected: pass.
- [ ] **Step 10: Look** at 390px in both themes: the whole form with the keyboard closed is at most about two and a half screens, "Other" boxes appear under their question, the buttons do not cover the last field. Save one game and delete it afterwards.

---

### Task 11: Guide

**Files:** Modify `docs/battle-game-library-guide.md` (304 lines). Read the finished pages first; describe what is there.

- [ ] **Step 1: Correct each part.**

| Lines | Change |
|---|---|
| 12-18 | Start with quick add: the one screen, "Start from", "Add more detail". Then drafts. Sharing with a park, kingdom or everyone needs the present list; **a share link needs only a title, a summary and the rules text**. Sections marked "Needed to share"; "View and share" after saving |
| 43-61 | Links are Find, My games (tabs Mine, Our games, Saved), Fields, Plans. Game now: players, No archery, Youth, best three first. Filters and More filters. A player count sorts by best fit unless you choose a sort. Older links with a filter no longer shown still work and say so |
| 64-68 | "field templates" becomes "fields" |
| 71-82 | Buttons are now "Copy" and "Save"; Saved is a tab in My games |
| 84-90 | `Fields of this park` / `of this kingdom` |
| 138 | Running the import again **updates** starter games to match the file, adds a map to one that has none, and leaves removed ones removed. Five come with a simple map. "Use at my field" shows only on a game that has a map; for one without, copy it and draw one |
| 140-239 | Field and Map throughout; no "section 15"; the short palette and More; "Place both starts and respawns" |
| 254-292 | Five additions ship on (card, surprise me, run, plans, prop kit) and five are held back. Plans and kit need migrations `2026-12-15e` and `2026-12-15h` first. The table gets an "At launch" column. The kit is a park setting reached from the suggestions panel. Run is the main button on a game and on each card |
| 282-292 | What's New text: quick add, Game now, Run |
| 294-303 | "Our games" is a tab in My games; the question "Who keeps this game?" is on both new-game screens |

- [ ] **Step 2: Check.** `grep -nEi "field template|field base|playfield|layout|section 15|ship OFF|Mine tab" docs/battle-game-library-guide.md` returns only code identifiers. Every button, tab and link named in the guide exists in a template or script (grep each one).
- [ ] **Step 3: In-app docs.** `grep -rniE "battle ?game" orkui/whats_new_content.php orkui/template/default/*ocs*.tpl docs/*.md`. Nothing in-app described the module when this was planned; if something does now, correct it only if no other task owns it, and say so.

---

### Task 12: E2E specs

**Files:** Modify `tests/e2e/battle-game-library.spec.ts`, `battle-game-map.spec.ts`, `battle-game-suggest.spec.ts`. There are no specs for the additions.

- [ ] **Step 1: Update paths.**

| Old | New |
|---|---|
| `Route=BattleGame/create` where the test fills `#bgl-form` | `Route=BattleGame/create/full` |
| `#bgl-delete`, `#bgl-unshare`, `#bgl-remove`, `#bgl-restore`, `#bgl-fit`, `#bgl-print`, Game card, Add to plan | open `#bgl-more-actions > summary` first (a helper `openMore(page)`) |
| controls in `#bgl-constraints`, `#bgl-layout-filters` | open `#bgl-filters > summary`, then `#bgl-more > summary` for the nested ones |
| Apply for a search or a player count | `#bgl-go` |
| `.bgm-palitem` now in "More" (Reeve, woods, Other Object, spawn, base) | open the More group first |
| nav `Saved`, `Our games` | My games, then the tab |
| texts "Layout", "Field template", "Save for later" | "Map", "Field", "Save" |

- [ ] **Step 2: Add four tests** to `battle-game-library.spec.ts`: quick add saved and shared with the park; a starter-like copy through "Start from" (skip when none is imported); players 14 shows "Best for 14 players" with a link named Run on the first card (check it by its text; core specs must not name an addition's route); a new game saved in the full form gets a map without a reload. Each signs in as `_test` / `password` and deletes what it made.
- [ ] **Step 3: Check and run.** `npx playwright test --list` on the three files loads without errors. Then run only your four new tests (`-g`), serially, holding `/tmp/bgl-login.lock`. The older tests sign in as other local players, which this plan does not allow agents to do: check their selectors by hand against the templates, do not run them, and say in the report that they were not run. A product defect goes in the report with its file; do not bend the spec around it.
