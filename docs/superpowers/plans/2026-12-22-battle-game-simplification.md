# Battle Game Simplification Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the unreleased Battle Game module quick to use on a phone at a park: find and run a game in two taps, write one down on a single screen, and meet only two map nouns (Field and Map).

**Architecture:** Nothing is removed from the data model, routes or endpoints. Core pages are re-ordered and trimmed; launch additions stay behind their flags and appear through two new template slots. One new page (quick add) fills existing fields through the existing `create` endpoint, and the starter-game importer learns to update.

**Tech Stack:** PHP 8.1 (plain-PHP `.tpl` templates), MariaDB through Yapo, vanilla ES5-style browser JS with UMD modules tested by `node --test`, PHPUnit, Playwright.

**Spec:** the "Spec" section below (this file is both spec and plan index).

**Files of this plan**

| File | Holds |
|---|---|
| `2026-12-22-battle-game-simplification.md` | Spec, decisions, constraints, review focus, starter values, waves and ownership, final verification (Task 13) |
| `2026-12-22-battle-game-simplification-wave-1.md` | Tasks 1 to 4 |
| `2026-12-22-battle-game-simplification-wave-2.md` | Tasks 5 to 8 |
| `2026-12-22-battle-game-simplification-wave-3-4.md` | Tasks 9 to 12 |

An implementer reads this file's Global Constraints and Decisions, then only their own task.

Paths are relative to `/Users/averykrouse/GitHub/ORK-tobias/ORK3-tobias`. `T/` means `orkui/template/default/`. Line numbers are as of 2026-12-22 before any task ran; if a line has moved, find the quoted text.

---

## Spec

1. **Starter games** carry archery, spell balls, siege, magic, youth, newcomer, duration, setup and ideal player counts. The importer applies them to games already imported, and a second run changes nothing. Five of them carry a simple map with no field.
2. **Launch additions:** Run, Game card and Surprise me are on. So are Plans (it is in the nav) and the prop kit (suggestions use it). Auto-summary, Collections, Feedback, Design hints and Export stay off. Run is the primary button on a game page and is on every library card.
3. **Wording and sharing:** form sections that sharing needs say "Needed to share". After a save the form offers "View and share". Maps can be added right after the first save, with no reload. Cancel goes back to the game being edited. A share link needs only a title, a summary and the rules text, plus the language check. Park, Kingdom and Public keep their requirements.
4. **Library:** one row (players, search, Go) with two quick switches, then results. Everything else is behind "Filters". A player count sorts by best fit. Filters no longer shown still work from a URL.
5. **Game page:** Run, Save, Copy, and Share for keepers. The rest, including Delete, is under "More". Rules come before stat cards and facts, and the share panel is one tap away on a phone.
6. **Navigation:** Find, My games, Fields, Plans. Saved and Our games are tabs inside My games. The prop kit is a park setting reached from the suggestions panel.
7. **Words:** a **Field** is a site, a **Map** is a game drawn on it (or on no field). No user-facing "layout", "field template", "field base" or "playfield".
8. **Quick add:** one screen, tap choices, and the result meets every sharing requirement. It finishes with "Save" or "Save and share with my park". "Add more detail" opens the full form. "Start from" offers Blank or a starter game.
9. **Map editor:** opens with a short palette and "More", Layers closed, and one button to place both teams' starts and respawns.
10. **Plans:** one player count, one Save, and a new plan starts at the home park.
11. **Guide** matches all of this.

**Keep unchanged:** title-only private drafts, device draft recovery, one-tap copy, the runner's big buttons, Hold, Lay on and undo, the sign-in suggestions panel, the field start dialog, autosave, no-go safety notes, the detailed data model.

**Out of scope:** the polygon cell-versus-smooth question, private-field drawing visibility, the `loadFields()` race.

## Decisions

| # | Question | Decision | Why |
|---|---|---|---|
| S1 | Which flags ship on | On: CARD, RANDOM, RUNNER, PLAN, KIT. Off: NARRATE, COLLECTIONS, FEEDBACK, HINTS, EXPORT | The approved nav lists Plans, and the kit is "used by suggestions", so both must be on. Each needs its migration first (`2026-12-15e` plan, `2026-12-15h` kit) |
| S2 | Local config | `config.dev.php` mirrors launch. `BGL_CA_HELD=1` in the environment turns the five held ones on there. `config.test.php` keeps all ten on | Tests still cover held additions |
| S3 | "Game now" and the one-row library both ask for a player count | They are one form. Its heading is "Game now", with "No archery" and "Youth" beside it. With a count set, the first three results are under "Best for N players" and the rest under "More that fit" | Two player boxes on one phone screen would be the clutter we are removing |
| S4 | Run and Read on cards | Every card has both, not only the top three. Modifiers have Read only | A modifier is not a game to run |
| S5 | Filters kept visible | No archery, Youth (top row); nothing thrown, no siege, no spellcasters, newcomers, minutes, mode group (drawer). Sort, "Include games that don't say" and "Kept by" sit in the drawer as list controls. The others go in a nested "More filters" | Eight filters, as approved, without losing the rest |
| S6 | Removed filters present in a URL | Still applied, carried by hidden inputs, and named in an "Also filtered by" line with a way to clear them | An invisible filter would make the list look wrong |
| S7 | Default sort | `fit` when a player count is set and no sort is given, else `recent`. An explicit sort always wins | Works for bookmarks and without JavaScript |
| S8 | Link-only check | New `linkProblems()` in PHP and JS. `shareProblems()` is untouched | Other levels keep their rules |
| S9 | Order on the game page | Same DOM order at every width: actions, rules text, stats and facts, the rest; the side column after the main column | One order to test; keyboard and screen readers match the eye |
| S10 | "More" on the game page | A `<details>` that opens in place | No overlay to position or trap focus in |
| S11 | Quick add route | `BattleGame/create` is quick add, `BattleGame/create/full` is the full form | Every existing "New game" link gets the quick screen |
| S12 | "Other" for teams | Shows a select of the seven remaining team structures | Storing a made-up structure would print a false fact on the page |
| S13 | "Other" for deaths | A short text (`lives_note`) plus a select "How do they come back?" of the eight triggers that need no number | Same reason |
| S14 | "Points" win | `win_metric` `points` plus a custom objective "Score more points than the other side." | There is no plain "points" objective |
| S15 | Importer change test | Run the UPDATE and read `ROW_COUNT()`; bump `rev` and log only when it is above 0 | Checked on the test DB: MariaDB reports 0 for an identical row, and it is exact on case |
| S16 | Importer and child rows | Teams, objectives, props and zones of an already imported game are never touched | Their ids are used by maps and copies |
| S17 | "Building" | The field element `structure` is relabelled "Building"; its key stays | Palette word in the proposal |
| S18 | "Place both starts" on tiny maps | Needs 10 open squares along the longer side, else a message | Below that the two sides' starts would cross |
| S19 | `BattleGame/fields` route, `layout` JSON keys, element ids, CSS classes, log action names | Unchanged | Internal |
| S20 | Prop kit entry | The suggestions panel shows "Tell us what props your park has" to officers of a park with no kit, and "See the kit" otherwise. The kit page stays | No longer a destination, still reachable |

## Global Constraints

- **No git writes.** Never run `git add`, `commit`, `stash`, `checkout`, `restore`, `reset` or `clean`. Nothing is staged or committed. About 230 paths of earlier uncommitted work are in this tree and must survive: edit in place, never restore a file from git. Where a skill says "commit", skip that step.
- Never touch `system/lib/ork3/class.Authorization.php`.
- Never run `bin/run-ork-db-checks.sh`, `phpunit.ork-db.xml.dist` or anything under `tests/*/OrkDb`.
- Edit only the files your task lists under **Files**. If a test in a file you do not own breaks because of your change, name it in your report; do not edit it.
- SQL only in `system/lib/ork3/`. Controllers reach the domain through `orkui/model/model.BattleGame*.php`. Cast ints and use the class's own `esc()`; `mysql_real_escape_string` does nothing here. SQL naming `owner_mundane_id` needs the `// author` or `// legacy owner` comment that `BattleGameAuthorColumnScanTest` looks for.
- `.tpl` files are plain PHP, not Smarty. Escape output with the template's `$h()`. PHP must run on 8.1.
- Stored data stays readable: no key, enum value or column is renamed or removed. No migration in this plan.
- PHP and JS validation agree in rule and in message text.
- The map renderer never writes a `style` attribute.
- Dark mode through `html[data-theme="dark"]` and the existing `--ork-*`, `--rp-*`, `--bgl-*` variables. Never a bare hex colour in new CSS.
- Tooltips use `data-tip`, never `title`. No native `confirm`, `alert` or `prompt`; use `orkConfirm` and `orkAlert`.
- Pages keep the `.rp-*` shell (`BattleGame_shell.tpl`). No new global nav entries.
- Tap targets are at least 44px on phones: use `--bgl-ctl-h` and `--bgl-row-h`.
- **Add-on rule** (`tests/Unit/BattleGameFeaturesCutTest.php`): core files may mention additions only through whole-line `<?php bgl_slot('name', $ctx) ?>` and `<?php bgl_addons('page') ?>` tags. `BattleGameX`, `BGL_CA_`, `BattleGameFeatures`, `bgx-` and an addition's class names never appear in core templates, JS, CSS or controllers.
- User-facing words: **Field** and **Map** only. Plain, short copy. No em dashes in copy.
- BSD `sed -i` fails here; edit with the Edit tool or Python.
- After a catalogue change regenerate both fixtures:
  `php tools/battlegame/dump-map-catalog.php > tests/fixtures/battlegame-maps/catalog-map.json` and
  `php -r "require 'system/lib/ork3/class.BattleGameCatalog.php'; file_put_contents('tests/fixtures/battlegames/catalog.json', json_encode(BattleGameCatalog::forClient(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));"`
- Commands:
  - JS: `node --no-maglev --test tests/js/<file>` (all: `tests/js/*.test.js`)
  - PHP unit: `vendor/bin/phpunit -d memory_limit=-1 --no-coverage tests/Unit/<File>.php` (all: `--testsuite unit`)
  - Integration, one file at a time: `vendor/bin/phpunit -d memory_limit=-1 --no-coverage tests/Integration/<File>.php`
- **Integration tests share one database.** Agents running in parallel take a lock around each run:
  `L=/tmp/bgl-int.lock; until mkdir $L 2>/dev/null; do sleep 5; done; <command>; rmdir $L`
- **Browser checks:** http://localhost:19080/orkui/index.php?Route=BattleGame/index. Log in only as `_test` / `password`, never as `heraldsbridge` or `admin`. One login at a time across all agents: take `/tmp/bgl-login.lock` the same way. Two modals open on first load; click "Skip for now" and "Got it!". Headless Playwright is fine.
- Baselines before this plan, as handed over: JS 863 tests, 860 pass, 3 skipped. PHP unit 2688 with only `BattleGameAssetsTrackedTest` failing (new files are untracked, so it keeps failing until the user stages them). All 41 `tests/Integration/BattleGame*Test.php` pass.
- Implementers are Sonnet or Opus, never Fable. Report what you ran and its real output; say so if you skipped something.

## Review Focus

1. **A player count typed with a filter that leaves one or two games, or none.** "Best for N players" shows what there is, "More that fit" is absent, and an empty result keeps the "Clear the filters" link. Pinned in Task 5.
2. **A double tap on "Save and share with my park", or sharing that fails after the save worked.** One game is made, the person is told it was saved, and they land on it instead of being asked to type it again. Pinned in Task 10.
3. **An old bookmark with a removed filter** (`class_rule`, `credit`, `setup_effort`, `site_rule`). The filter still applies, is named on the page, survives Go, and can be cleared. Pinned in Task 5.
4. **A game with a live share link that misses the Park requirements.** The link keeps working, and choosing Park still lists what is missing. Pinned in Task 2.
5. **Re-importing after an admin removed or held a starter game, or after someone drew a map on it.** Removed stays removed, a hold is kept, and an existing map is never replaced or doubled. Pinned in Task 7.

## Starter-game values, for a human to check

Read from each game's rules text and mode list. "Allowed" shows as "Optional" on the page, and a game with "allowed" still passes the "No archery", "No siege" and "No spellcasters" filters. **Durations, setup times, ideal counts and the youth and newcomer answers are judgement calls: the rules text does not state them.** Ideal counts use each game's own basis (per team, or in total).

| Game | `projectiles` | `spell_balls` | `magic` | `siege` | `youth_ok` | `newcomer_ok` | `duration_min`-`max` | `setup_minutes` | `players_ideal_min`-`max` |
|---|---|---|---|---|---|---|---|---|---|
| Capture the Flag | allowed | allowed | allowed | none | true | true | 20-40 | 5 | 6-15 per team |
| Castle Defense | allowed | allowed | allowed | allowed | true | true | 30-60 | 15 | 8-20 per team |
| Regicide | allowed | allowed | allowed | none | true | true | 15-30 | 5 | 5-15 per team |
| Zombies | none | none | none | none | true | true | 10-20 | 2 | 10-30 total |
| Ditch (Last Team Standing) | allowed | none | none | none | true | true | 10-20 | 0 | 4-15 per team |
| Bridge Battle | allowed | allowed | allowed | none | true | true | 15-30 | 5 | 4-12 per team |
| Reeve's Choice | allowed | allowed | allowed | none | true | true | 20-40 | 5 | 5-20 per team |
| Ring the Bell | allowed | allowed | allowed | none | true | true | 15-30 | 5 | 5-12 per team |
| King of the Hill | allowed | allowed | allowed | none | true | true | 15-25 | 5 | 5-15 per team |
| Mutual Annihilation | allowed | allowed | allowed | none | true | true | 15-30 | 2 | 5-15 per team |

Reasons: "allowed" where the game lists Militia (archery) or Full class (spell balls, magic). Zombies says "short weapons only". Castle Defense is the only one about walls and doors. All ten validate with these values (checked while planning).

Maps come with Capture the Flag, Castle Defense, Bridge Battle, King of the Hill and Ring the Bell. All five validate with no errors and no warnings (checked while planning).

## Waves and file ownership

Tasks in a wave run in parallel and never share a file. A wave starts when every task of the one before is done and reviewed.

| Wave | Task | Owns (exclusive within the wave) | Needs |
|---|---|---|---|
| 1 | 1 Flags, slots, nav | `config.dist.php`, `config.dev.php`, `class.BattleGameFeatures.php`, `class.BattleGameRunnerSlots.php`, `class.BattleGameKitSlots.php`, `class.BattleGamePlanSlots.php`, `T/BattleGame_shell.tpl`, `T/script/battlegame-x-kit.js`, their tests | none |
| 1 | 2 Link sharing, default sort | `class.BattleGame.php`, `T/script/battlegame-core.js`, their tests | none |
| 1 | 3 Field and Map wording | field, layout, card, export and catalogue classes, `controller.BattleGame.php`, field, fields, map and fit templates and scripts, card template and script, `Parknew_index.tpl`, `Kingdomnew_index.tpl`, catalogue fixtures, their tests | none |
| 1 | 4 Map editor | `T/script/battlegame-map/bgm-core.js`, `bgm-editor.js`, `bgm-render.js`, `class.BattleGameFit.php`, `site-conflicts.json`, map editor CSS, their tests | none |
| 2 | 5 Library page | `T/BattleGame_index.tpl`, `T/script/battlegame-index.js`, new `T/style/battlegame-library.css`, `BattleGameFeaturesPagesTest.php`, `BattleGameFeaturesRealControllerSmokeTest.php` | 1, 2 |
| 2 | 6 Full form | `T/BattleGame_edit.tpl`, `battlegame-edit.js`, `battlegame-edit-layouts.js`, `battlegame-core.js`, new `T/style/battlegame-form.css`, their tests | 2, 3 |
| 2 | 7 Importer, data, maps, starters list | `class.BattleGame.php`, `class.BattleGameLayout.php`, `model.BattleGame.php`, `tools/battlegame/*`, their tests | 2, 3 |
| 2 | 8 Plans | `battlegame-x-plan.js` and `.css`, `BattleGameX_plan.tpl`, `BattleGameX_plans.tpl`, `controller.BattleGameX.php`, their tests | 1 |
| 3 | 9 Game page | `T/BattleGame_game.tpl`, `battlegame-view.js`, `battlegame-layouts.js`, `battlegame.css`, `battlegame-print.css`, `BattleGameFeaturesPagesTest.php` | 1, 2, 5 |
| 3 | 10 Quick add | `controller.BattleGame.php`, new `T/BattleGame_new.tpl`, `battlegame-quick.js`, `battlegame-quick.css`, new tests, `BattleGameFeaturesRealControllerSmokeTest.php` | 6, 7 |
| 4 | 11 Guide | `docs/battle-game-library-guide.md` | all above |
| 4 | 12 E2E specs | `tests/e2e/battle-game-*.spec.ts` | all above |
| 5 | 13 Final verification | small fixes only | all above |

Between waves 1 and 3 the Run button is missing from the game page (its new slot is printed by Task 9). That is expected.

Suggested models: Opus for Tasks 4, 5, 7 and 10; Sonnet for the rest.

---

### Task 13: Final verification

**Files:** none planned. Fix only defects this plan caused, in the file that owns them, and list each fix.

- [ ] **Step 1: Suites.** Run and record the totals:
  - `node --no-maglev --test tests/js/*.test.js`: no failures, 3 skipped, at least 863 tests.
  - `vendor/bin/phpunit -d memory_limit=-1 --no-coverage --testsuite unit`: at least 2688 tests, only `BattleGameAssetsTrackedTest` failing.
  - Every `tests/Integration/BattleGame*Test.php`, one at a time: all pass.
- [ ] **Step 2: Additions off.** Run `BGL_CA_OFF=1 vendor/bin/phpunit -d memory_limit=-1 --no-coverage tests/Unit/BattleGameFeaturesTest.php`, then the same for `tests/Integration/BattleGameFeaturesPagesTest.php`. Expected: pass.
- [ ] **Step 3: Importer.** `php tools/battlegame/import-starter-games.php --dry-run` prints ten `OK` lines. `php tools/battlegame/import-starter-games.php --test` run twice: the second run prints ten `SKIPPED` lines. Do not run it without `--test` or `--dry-run`; writing the local site's database is left to the user.
- [ ] **Step 4: Old words.** Empty the `PENDING` list in `tests/Unit/BattleGameWordingTest.php` and run it: it passes. Then run `grep -rnEi "field template|field base|playfield|\blayouts?\b" orkui/template/default/BattleGame*.tpl orkui/template/default/script/battlegame*.js orkui/template/default/script/battlegame-map system/lib/ork3/class.BattleGame*.php orkui/controller/controller.BattleGame*.php docs/battle-game-library-guide.md`. Every remaining hit is a comment, identifier, CSS class, JSON key, SQL name or route. List any that a user could read, and fix them.
- [ ] **Step 5: Browser, as `_test`, at 390x844 and 1280x900, light and dark.** Check no sideways scroll (`document.documentElement.scrollWidth <= innerWidth`) and an empty console on each:
  1. Library: the row, the two switches and the first result title are in the first phone screen. Type 14, press Go: "Best for 14 players", at most three cards, each with Run and Read.
  2. `&credit=Dex&setup_effort=none`: "Also filtered by" shows, and Go keeps both.
  3. Quick add: fill it, press "Save and share with my park", land on the game, visibility reads as shared with the park. Delete that game afterwards from More.
  4. "Start from" a starter game: the copy opens in the full form.
  5. Game page: Run is the primary button; More opens in place; Share jumps to the panel; Rules come before the stat cards.
  6. Full form on a new game: "Needed to share" shows, first save reveals "View and share", and "Add a map" works without a reload.
  7. New map on a two-team game: short palette, Layers closed, "Place both starts and respawns" adds four markers, one Undo removes them.
  8. Plans: a new plan has the home park selected; one player count; one Save keeps a changed name and a changed game list.
  9. Nav reads Find, My games, Fields, Plans; Saved is a tab in My games. Signed out: Find only.
- [ ] **Step 6: Tree.** `git diff --cached --stat` is empty. `git diff --stat -- system/lib/ork3/class.Authorization.php` is unchanged from the start of the work. `git status --short` lists only paths this plan or the earlier work names.
- [ ] **Step 7: Report** the totals, the fixes made, new untracked files the user must stage, and the items under "Left for the user".

## Left for the user

1. Check the starter-game table above, above all the judgement columns.
2. On production, apply `db-migrations/2026-12-15e-battle-game-ca-plan.sql` and `db-migrations/2026-12-15h-battle-game-ca-kit.sql` before the new flags go live.
3. Copy the five `true` lines into the production `config.php` (it does not read `config.dist.php`).
4. Run `php tools/battlegame/import-starter-games.php` on the local site and on production.
5. Run the three `tests/e2e/battle-game-*.spec.ts` files in full. They sign in as several local players, so agents only ran the new `_test` ones.
6. Stage and commit; `BattleGameAssetsTrackedTest` passes once the new files are tracked.
