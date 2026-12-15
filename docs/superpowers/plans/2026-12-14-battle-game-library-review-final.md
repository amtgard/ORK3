# Battle game library: final review (whole feature)

Reviewer: Opus, 2026-12-15. Branch `feature/battle-game-library` at `4104e80`. I changed no source file. All probes, worktrees and
scratch databases lived in `/tmp/claude-0/s/724270568015/scratchpad/final/`. The three worktrees and the two scratch databases
(`bgl_fresh_empty`, `bgl_fresh_suite`) were removed afterwards. `ork_test` was used only for test runs.

## Verdict

No blocker. **2 important, 6 minor, 5 nit.** The final-pass fixes (B1, I1 to I4, M1 to M10) all hold under probes. The migrations
install cleanly on a fresh database, twice. The full battle game suite passes against that fresh database. The kill switch hides
everything. Every write needs a login and the token, every read-only action writes nothing, and a hidden game reads the same as a
missing one on every action.

The two important findings are not code-breaking:

- **I-A.** If the CDN copy of DOMPurify does not load, the core game page shows no rules text at all. The HANDOFF says this only
  affects the CA-02 pitch.
- **I-B.** The smoke harness never builds a real logged-in session (it sets no `token`). Because of that it never runs the
  logged-in theme, the nav entry, the token check every BGL controller goes through, or the logged-in Reports-tab links. I ran
  all of those by hand (below) and they work, but no test covers them.

| Severity | Count |
|---|---|
| Blocker | 0 |
| Important | 2 |
| Minor | 6 |
| Nit | 5 |

## 1. Final-pass commits (`dda4d2b^..HEAD`, 15 commits)

| Fix | How I checked | Result |
|---|---|---|
| B1 | Smoke class passes. A real-constructor driver run of `BattleGameXAjax/hints` answers status 0 with the additions on and "Not available." with them off. | Holds |
| I1 | Read `BattleGameX_card.tpl:39,55` and `BattleGameX_run.tpl:18`: each form has a hidden `Route` and an action with no query string. The smoke form test submits each form and lands on the same template. | Holds |
| I2 | Read `class.BattleGamePlan.php` `cleanFields`/`playsAt`/`profanity`. The plan tests cover an outsider sharing and a profane shared title. | Holds |
| I3 | Node probe (`runprobe.js`): play 1 min, pause, score at 6 min, undo. Result: `running=false`, played 60000 ms (no paused time counted), no alert fires again. | Holds |
| I4 | Node probe: restore with `phase:0.5`, `counts` that contain an object id and an object label, `winner:'zzz'`, `totalMs:'abc'`. Result: phase 0, the bad count dropped, label `''`, winner null, totalMs 0, and `clocks()` does not throw. | Holds |
| M1 to M3 | Read the diffs. Shared pitch/teach text, collection item notes (save, raising sharing, making a link) and kit notes are now checked. | Holds (a private pitch is still not re-checked when the game goes public; documented) |
| M4 | `class.BattleGameFeedback.php:197-200` counts only rows that have a tap. Tested. | Holds |
| M5 | `export` is in `ROUTES` (`controller.BattleGameX.php:30-32`). | Holds |
| M6 | The fetch wrap is gone. `battlegame-view.js:231` calls `BglSlots.render('play_logged', …)`. | Holds |
| M7 | No save on idle ticks. A `storage` listener and a `visibilitychange` save are present. | Holds |
| M8 | A random window is now used. **It creates a new bias, see m-1.** | Fixed, with a regression |
| M9 | Guide lines 208, 209 and 215 were corrected. | Holds |
| M10 | README 5.15 has a cut checklist. `cardLinks()` requires both the route and the flag. | Holds |

### The smoke harness: what it really exercises

`tests/Support/bgl_controller_driver.php` plus `tests/Integration/BattleGameFeaturesRealControllerSmokeTest.php`.

**Real:**
- `startup.php`, through `tests/bootstrap.php` with `ENVIRONMENT=TEST` and the Memcached stub;
- the real `Controller` base constructor, including the Legend, preferences, dues and survey lookups;
- the controller's own constructor, the action and `view()`, which renders the full theme;
- a child process for each request;
- every public method of `BattleGame`, `BattleGameAjax` and `BattleGameX`, and every entry of `BattleGameXAjax::ACTIONS`;
- five viewers: signed out, park mate, owner, park officer and admin;
- additions on and with `BGL_CA_OFF=1`;
- variants of each action with no parameters, with array values, with long strings, and without the token.

**Faked or not covered:**
- The session is a `Session` object with only `user_id` and `battlegame_csrf` set. There is no `token`, so:
  - the base `Controller`'s per-request `ValidateSessionByToken` (`system/lib/system/class.Controller.php:173-191`) never runs;
  - the theme's logged-in branch (`default.theme:603-640`: nav dropdown, `nav_persona`, the new "Battle Games" nav entry) never
    renders;
  - Park and Kingdom pages show their signed-out Reports links only.

  This is finding I-B.
- No outsider viewer is in the matrix. Other suites test hidden-equals-missing.
- Sub-routes not covered:
  - `BattleGame/index/Park/{id}` and `index/Kingdom/{id}`;
  - `fieldedit/new`;
  - `field/{id}?version=`;
  - `fields?scope=all&park_id=` (the Reports-tab link).
- `BGL_ENABLED=false` is not covered. The constant cannot be flipped inside the test process, and nothing else in the suites
  covers it (see m-4).
- The Ajax assertions are about sanity only: a sane envelope with status 0, 1, 3 or 5. They do not assert authorization. The
  owner-success floor is only "> 10 successes".

**Break test.** In a scratch worktree I added three actions to `Controller_BattleGameAjax`:

- `probe_fatal` always fatals. The smoke test **caught it** (8 of 614 requests reported).
- `probe_deep` fatals only when it gets a POST key the harness never sends. **Not caught.**
- `probe_anon_write` skips `requireLogin()` and returns status 0 to signed-out callers. **Not caught.** The smoke test accepts
  status 0 from a signed-out caller.

New page methods, and any `BattleGameXAjax` method missing from `ACTIONS`, fail the coverage assertions. `BattleGamePureTest`
pins the full public method list of `BattleGameAjax`, so a new action does force a test edit. But nothing in the harness checks
that the new action is gated (see m-3, and my probe in section 3, which does check this).

## 2. Fresh install

- **Empty database** (`bgl_fresh_empty`, utf8mb4_uca1400_ai_ci): the 10 migrations, applied in the HANDOFF order, ran with no
  error. A second pass also ran with no error. The result is 29 tables, all InnoDB and uca1400. `SHOW CREATE TABLE` of all 29 is
  byte-identical to `ork_test` once AUTO_INCREMENT is stripped, so `ork_test` has not drifted from the migrations.
- **Tables per migration:** 16, 3, 0 (adds column `rev`), 2, 1, 1, 2, 2, 1, 1. These match the HANDOFF.
  - There are no foreign keys to core tables. The single FK in the plays migration is a comment ("never by a foreign key").
  - Each file ends with a rollback block. In field-rev it is a `DROP COLUMN` comment.
- **Order:** the HANDOFF order equals PHP `sort(SORT_STRING)` order, which is the order `tools/ork-db/lib/MigrationClassifier.php:37`
  renders in. The 10 classification entries (`migration-classification.json5:134-143`) are all `S`/`full`.
- **Suite on the fresh database** (`bgl_fresh_suite`: non-BGL schema and data dumped from `ork_test`, then the 10 migrations,
  applied twice):

  | Run | Result |
  |---|---|
  | Unit, on | 833 OK |
  | Unit, off | 833 OK |
  | Integration, on and off | 421 tests |

  - In the first integration run, the 6 `BattleGameConcurrencyTest` tests failed. That was my harness, not the code: their
    workers are started with only `ENVIRONMENT` and `PATH`
    (`tests/Integration/BattleGameConcurrencyTest.php:39,156`), so they ignored my database override.
  - Re-run against the fresh database itself: 6 OK.
- **Other fresh-install paths:**
  - `ork.sql` holds only the 39 legacy tables. It has none of the survey or court tables either, so the precedent is that feature
    tables live only in `db-migrations/`.
  - `bin/ork-db render` builds the sandbox from `ork.sql` plus the classified migrations, so the classification entries are the
    only other place a new table must be registered. That is done.
  - `dbsetup.php` is legacy.
  - I could not run `ork-db render` here (it refuses: "host is classified as production").
  - `phpunit.ork-db.xml.dist` fails the same 11 tests at HEAD and at base `33714e6` (no new failures).
  - **Nothing else needs changing.**
- **"Can run ahead of their switches" claim:** with the additions off and the 7 creative tables renamed away, 701 page and Ajax
  smoke requests were all sane. No request touched a missing table. The claim holds.

## 3. Security sweep

**Inventory:** 91 routes and actions in total.

| Controller | Count | Notes |
|---|---|---|
| `BattleGameAjax` | 45 actions | 13 CSRF-exempt |
| `BattleGameXAjax` | 26 actions | 11 CSRF-exempt |
| `BattleGame` pages | 11 | index, create, edit, game, s, fields, field, f, fieldedit, layout, fit |
| `BattleGameX` pages | 9 | card, run, plans, plan, collections, collection, c, kit, export |

`BattleGame` also has two `public static` helpers (`pageParam`, `idParam`) that the router can reach (n-1).

I wrote a probe class that uses the real driver and the smoke fixture (`BattleGameFeaturesFinalProbeTest`, scratch worktree only):

| Check | Requests | Result |
|---|---|---|
| Every CSRF-exempt action, as owner, park mate and signed out, sent with no token: `CHECKSUM TABLE` of all 29 BGL tables before and after | 72 | **No table changed.** |
| Every non-exempt action (47): signed out gets status 5, signed in without the token gets 3, signed in with a wrong token gets 3 | 141 | **All as expected** |
| Hidden equals missing: an outsider asks about the owner's private game and about id 999999999, on every non-destructive action | 70 pairs | Identical, except the three create actions (they ignore the id and return new ids) |
| Hidden equals missing on pages: game, edit, fit, card, run and export, private vs missing | 6 | Same template, HTTP status and body hash |
| `BGL_ENABLED=false` (creative flags still on), owner, admin and signed out | 258 | Every Ajax action answers exactly `{"status":1,"error":"Not available."}`. Every page is "not available" or the creative not-found, with no `BglConfig` and no BGL script. Attendance, Park and Kingdom profile and Player profile carry no `BattleGame/`, `bgl-suggest` or `battlegame` string. |
| Logged-in theme with a **real `ork_session` token** | 16 | No warnings. With the library on, the nav entry, the Park/Kingdom Reports links and the attendance panel are present. With it off, all are absent while the nav itself still renders. |

**Escaping.** A static scan of every `<?= ?>` in `BattleGame*.tpl` found only values passed through `$h()`, casts, `json_encode`
with the `HEX_*` flags, or constants and file paths. The three `innerHTML` sinks all go through DOMPurify. The XSS run in headless
Chrome from phase 9 was not repeated.

**Flags.** `config.dist.php:138-152`:

- `BGL_ENABLED=true`. Absent also means on (`class.BattleGame.php:36-39`).
- All ten `BGL_CA_*` are false. Absent means off (`class.BattleGameFeatures.php:39-46`, with strict `=== true`).
- `config.dev.php` and `config.test.php` turn them on unless `BGL_CA_OFF=1` is set.
- Creative gating also requires `BGL_ENABLED` (`controller.BattleGameX.php` `requireFeature`, `controller.BattleGameXAjax.php`
  `gate`).

**Actions with no test besides the smoke test** (grep heuristic over the BGL unit, integration, js and e2e tests): the page
`BattleGameX/plans` (the plan list), plus the two static helpers. Every other action name appears in at least one dedicated test.

## 4. Integration with existing ORK

These are the pre-existing files the feature modifies (vs `33714e6`; the same 11 files vs `origin/master`):

| File | Change | Risk |
|---|---|---|
| `config.dist.php` | `BGL_ENABLED` and 10 `BGL_CA_*` defines | Low. Note: production `config.php` lacks them, so **merging launches the core library** (see checklist) |
| `config.dev.php`, `config.test.php` | `BGL_CA_*` on unless `BGL_CA_OFF=1` | None |
| `orkui/template/default/default.theme` | 3 lines: the "Battle Games" link in the logged-in avatar dropdown | Low. Verified with a real token |
| `orkui/template/default/Attendance_park.tpl` | A closed `<details>` and an inline script that loads CSS/JS only on toggle. Two `filemtime()` calls per render. No PHP query. The Attendance controller is untouched | Low. Every viewer with a park id sees the panel, signed-out ones included |
| `revised-frontend/Parknew_index.tpl`, `Kingdomnew_index.tpl` | A "Battle Games" Reports group: two logged-in links and the library link, ids cast to int | Low |
| `package.json` | 3 `test:e2e:battle*` scripts | None |
| `tests/bootstrap.php` | requires 3 BGL fixtures | None |
| `tools/ork-db/manifests/migration-classification.json5` | 10 entries | None |
| README plan doc | Feature docs | None |

`whats_new_content.php` and the Attendance and Park controllers are untouched.

**startup.php.** `startup.php:89-105` requires and **instantiates every class in `system/lib/ork3` on every request** (UI and
service). The feature adds 31 such classes.

- Their constructors only copy `$DB`; there is no query.
- Measured locally (CLI, no opcache, 5 runs each): startup time is about the same (75-90 ms at both commits). Included files go
  from 108 to 139, and peak memory from 13.64 to 16.55 MB per request.
- Production (`Dockerfile.prod`, Ubuntu php8.1-fpm) normally has opcache, which removes the parse cost but not the instantiation.
  See m-6.

**Hot pages.**
- Attendance: markup only, until a user opens the panel.
- Park and Kingdom profile: markup only.
- Nav: one `defined()` check.
- The headcount query runs only when the panel is opened. Locally, on an empty table, `EXPLAIN` picked the single-column `date`
  index, so I could not reproduce the HANDOFF's "locally it does" use `(date, park_id, …)`. A production EXPLAIN is still needed.

**PHP version.** `Dockerfile.prod` and `Dockerfile.nginx-php8` install **PHP 8.1**, but the tests ran on 8.3.6. A grep of the 53
non-test BGL PHP and template files for 8.2+/8.3-only constructs (readonly classes, typed class constants, `json_validate`,
`mb_str_pad`, `Random\Randomizer`, `#[\Override]`, standalone true/false/null types, dynamic class-constant fetch) found none.
Still, no 8.1 interpreter was available to lint with. See m-5.

## 5. Test numbers (this run, HEAD `4104e80`, `ork_test`)

| Run | Result |
|---|---|
| Unit, `--filter 'BattleGame\|AttendanceParkLazy'` | 833 OK on; 833 OK with `BGL_CA_OFF=1` |
| Integration, same filter | 421 OK on; 421 OK off |
| `npm run test:js` | 692 pass, 0 fail |
| `--testsuite unit` | HEAD: 2456 tests, **6 errors, 34 failures**, 14 skipped. Base `33714e6` (scratch worktree, same DB): 1623 tests, 6 errors, 34 failures |

The failing sets are **identical**: 40 names each, and none at HEAD that is not at base. None are battle game tests; the classes are
listed in the scratch file `fail-head.txt`. The extra 833 tests at HEAD are the BGL unit tests.

## 6. HANDOFF corrections

1. §2 line 14: "110 commits since (14 of them … `c77ad17..HEAD`)". Actual: `c43192f..HEAD` = **111**, `c77ad17..HEAD` = **15**.
   The count commit itself added one. The phase boundary commits all exist and match their subjects.
2. §9 and §10: "6 errors and 23 failures". This run shows **6 errors, 34 failures**, the same as base. §9 says the count moves with
   the database; state "identical to base" rather than a fixed number.
3. §6.5 and §1: DOMPurify is described as affecting only the CA-02 pitch. **The core game page's rules, setup, scoring and variants
   sections are inserted only through DOMPurify** (`battlegame-view.js:11-21`), so without it they are empty (I-A). The edit page
   also loads it (`BattleGame_edit.tpl:45`).
4. §3.7: Playwright lists one spec. There are three (`battle-game-library`, `battle-game-map`, `battle-game-suggest`), with npm
   scripts `test:e2e:battlegames`, `:battlemap` and `:battlesuggest`.
5. §5: "To switch one on: change its line in `config.php`". An install whose `config.php` predates the feature has no such line;
   say "add `define('BGL_CA_X', true);`".
6. §6.3: "Locally it does [use `(date, park_id …)`]". It was not reproducible here (an empty local table picks `date`). Drop the
   claim or say "with seeded data".
7. §6.1: for `ork_test` on the docker stack, `bin/ork-db deploy-sandbox --force-refresh` renders the migrations automatically
   (classified `full`). A manual apply also works.
8. §5 and §1: add that **merging with production's current `config.php` turns the core library on**, because `BGL_ENABLED` is
   absent there. Apply migrations 1 to 5 before deploying, or add `define('BGL_ENABLED', false);` first.
9. §1: "a new test now runs every battle game route and action through the real constructors". True, but add: without a logged-in
   token, and with sanity-only assertions (I-B, m-3).

Everything else I checked is accurate:
- the migration list, order and per-file table counts;
- the flag defaults;
- `CASTER_CLASS_NAMES`;
- the `headcountSql` visibility;
- the `LIMITS` values (spawn 50, imbalance 20%, 100 sq ft, fit 70%, stretch 15%/2, recent 14/42 days, grid 120);
- the plan and collection limits (50/20/50/100, notes 200);
- pitch 5000 and feedback 3 plays;
- D1 to D84 present, README 5.15;
- the smoke class having 8 tests;
- the e2e accounts appearing in the specs.

## Findings

### Important

**I-A. Without DOMPurify the core game page shows no rules text.**
- **Where:** `orkui/template/default/script/battlegame-view.js:11-21` (`clean()` returns `''` when `window.DOMPurify` is missing),
  and `BattleGame_game.tpl:411-428` (empty `.bgl-md` containers) and `:447`.
- **Evidence:** read from the code. The script is a cdnjs tag with SRI; the same tag and hash are already used by
  `Survey_build.tpl:212`. An ad or privacy blocker, a CDN outage, a CSP change, or reading on a phone with JS blocked leaves a game
  page with a title, chips and no rules. It fails safe for XSS, but it is the main content of the feature.
- **Fix:** self-host `purify.min.js` under `orkui/template/default/script/` (removes the third-party dependency), or render the
  server's already-sanitised HTML into the containers and let DOMPurify re-sanitise it only when present. At least correct HANDOFF
  §6.5 and add this to the by-eye checklist.

**I-B. The smoke harness never runs a real logged-in session.**
- **Where:** `tests/Support/bgl_controller_driver.php:39-47` sets only `user_id` and `battlegame_csrf`.
- **Evidence:** `Controller::__construct` validates `$session->token` against `ork_session` only when it is set
  (`class.Controller.php:173`). `default.theme:603` renders the logged-in nav only when the token is set. A probe without a token
  showed no nav at all on Player, Park, Kingdom, Attendance or BGL pages. With a real `ork_session` row it rendered correctly with
  0 warnings. So the BGL nav entry, the logged-in Reports links and the token check that every BGL request goes through (BGL
  controllers are not in the `$_skipTokenCheck` list) are untested.
- **Fix:** in `setUp`, insert an `ork_session` row per signed-in viewer (32-character token, `expires` an hour ahead). Pass
  `session: {token, user_name}` from `runCases`, delete the rows in `tearDown`, and assert that the nav has `BattleGame/index` for a
  signed-in viewer.

### Minor

**m-1. Library "Surprise me" almost never draws the newest or oldest games (M8 regression).**
- **Where:** `system/lib/ork3/class.BattleGameRandom.php:108`.
- **Evidence:** the offset is uniform in `[0, total-100]`, so row *i* falls in the window with probability `min(i+1, total-i,
  100)/(total-99)`. A probe with a 300-game stub library and 30000 draws gave:
  - newest game (row 0, default sort `recent`): **1** draw;
  - oldest game: **0** draws;
  - middle game: 149 draws;
  - expected if uniform: 100.
- **Fix:** use page-aligned windows weighted by their size: `$pages = ceil($total/POOL); $offset = POOL * $rand($pages)`. Simplest
  is to pick a page with probability proportional to its row count (the last page may be short). Add a distribution test.

**m-2. Undoing a play leaves its feedback row orphaned, and the smoke test leaks those rows into `ork_test`.**
- **Where:** `class.BattleGamePlay.php:154` deletes only the play. The smoke `tearDown`
  (`BattleGameFeaturesRealControllerSmokeTest.php:60`) deletes feedback through a JOIN on the play, which has already been undone
  by the destructive `play_undo` wave.
- **Evidence:** `ork_test.ork_battlegame_play_feedback` held 11 rows (notes `BGLTEST n`/`BGLTEST note`) with no `ork_battlegame_play`
  rows. After this review's runs it held 15.
- **Fix:**
  - In `tearDown`, also delete `WHERE play_id NOT IN (SELECT play_id FROM …battlegame_play)` or by `note LIKE 'BGLTEST%'`.
  - In the product, delete the feedback row when a play is undone. Do it through a server-side slot or hook so CA-07 stays
    removable, or have `play_undo` clean the table when it exists.
  - Clean the 15 leaked rows from `ork_test`.

**m-3. Smoke Ajax assertions do not check authorization.** A new action that skips `requireLogin()`, or fatals only on its real
inputs, passes (break test above).
- **Fix:** move my two probes into the smoke class:
  - (a) for every action not in `CSRF_EXEMPT`, signed out must answer 5, and without the token or with a wrong token must
    answer 3;
  - (b) for every exempt action, `CHECKSUM TABLE` of the BGL tables must not change.

  Both are cheap (213 requests, about 10 s).

**m-4. No test runs with `BGL_ENABLED=false`.** Only `BattleGamePureTest:129` reads the constant, and the attendance template
string is pinned. My probe verified 258 off-state requests by hand.
- **Fix:** let `config.test.php` define `BGL_ENABLED` from an env var (for example `BGL_LIB_OFF=1`). Add a smoke test that runs the
  child processes with it and asserts "Not available." for every action, the not-available page for every route, and no
  `BattleGame/` or `bgl-suggest` on the Attendance, Park, Kingdom and Player pages. My probe code is a template for this.

**m-5. Production is PHP 8.1 and the code was only run on 8.3.** `Dockerfile.prod:6-7` installs `php8.1-fpm`, and `composer.json`
says `>=8.2` (dev tools). The grep found no 8.2+-only constructs.
- **Fix:** run `php8.1 -l` over the BGL files, and one smoke pass inside the `ork3-php8-app` container before merging.

**m-6. Every request now loads and instantiates 31 more classes.** This comes from `startup.php`'s eager loop (+2.9 MB peak per
request without opcache). It is not a correctness issue, but it is cost the whole site pays, signed-out crawlers included.
- **Fix (optional, later):** merge the small `*Slots` and pure static classes, or skip instantiating `final` classes that have no
  constructor. Confirm opcache is on in production.

### Nit

- **n-1.** `Controller_BattleGame::pageParam`/`idParam` are `public static`, so `BattleGame/pageParam/5` renders an empty themed
  page that is not marked `no_index`. Make them `private static` (tests can use reflection) or move them to `BattleGameCatalog`.
- **n-2.** `BattleGameConcurrencyTest.php:39,156` starts workers with a fixed env (`ENVIRONMENT`, `PATH`). Pass through
  `ORK3_TEST_DB_*` so the suite works when the DB host or port is overridden (as `config.test.php` supports).
- **n-3.** The smoke test's viewer matrix has no outsider (a player from another kingdom). Add one; hidden-equals-missing is the
  feature's core rule.
- **n-4.** The smoke test does not cover these sub-routes:
  - `BattleGame/index/Park/{id}` and `index/Kingdom/{id}`;
  - `fieldedit/new`;
  - `field/{id}?version=n`;
  - `fields?scope=all&park_id=` and `fields?scope=kingdom&scope_kingdom_id=` (the Reports-tab links).

  Add them to `pageCases()`.
- **n-5.** A shared plan's update fails ("only a park you play at") once its owner moves home park, even for a title edit. That is
  acceptable, but worth a line in the guide.

## 7. Candid assessment for the owner

**Solid:**
- The data layer and migrations: clean, idempotent, no drift, no foreign keys into core tables.
- Authorization is centralised in the controller constructors. Every write needs a login and the token, every read writes nothing,
  and hidden reads as missing across all 91 actions and routes.
- The kill switch really removes everything.
- The additions are really off by default and really cuttable (phase 9 hand-cuts).
- Touches to existing ORK files are small, gated and query-free.
- The test volume is large: 1254 PHP tests and 692 JS tests, plus a real-constructor smoke test.

**Risky:**
- The size of the PR.
- Merging switches the library on site-wide immediately, because `BGL_ENABLED` is absent from production config.
- The game page depends on a CDN for its main content (I-A).
- PHP 8.1 in production vs 8.3 in tests.
- The per-request class cost.
- The map editor (about 3600 lines of JS) has only been tested headless and was never looked at by a person.

**Unverified (needs the docker stack, a browser or real data):**
- the Playwright specs;
- a real login session against nginx/fpm;
- the DOMPurify CDN load;
- dark mode and 390px by eye;
- Font Awesome icons;
- the production `EXPLAIN` of the headcount query;
- caster class names against `ork_class`;
- FULLTEXT behaviour with the production `innodb_ft_min_token_size` and stopwords;
- migrations on the docker databases;
- PHP 8.1.

**Owner decisions that matter most:**
1. **Q3**: games belong to a person (no hand-over). This is the hardest to change later.
2. **Q2**: anyone may create.
3. **Q23**: admins cannot read private games.
4. **Q5**: public and link games are readable signed out.
5. **Q36 and whether to ship the additions at all.**
6. **Q12**: officer means `AUTH_CREATE`.

The limit numbers (Q13, Q18, Q28, Q32) are easy to tune later.

**Pre-merge checklist (in order):**
1. Decide the launch mode. Either apply migrations 1 to 5 in production first, or add `define('BGL_ENABLED', false);` to production
   `config.php` before merging.
2. Fix I-A: self-host DOMPurify or add a fallback.
3. Run on the docker stack: migrations, then `docker restart ork3-php8-app`, then the three Playwright specs, then a browser session
   logged in as a real user (nav entry, attendance panel, a game, the map editor). This also covers PHP 8.1 (m-5).
4. Fold the probes into the smoke test: real token (I-B), the authorization checks (m-3), library off (m-4). Fix the feedback leak
   and clean `ork_test` (m-2).
5. Fix the m-1 random bias, or leave CA-03 off.
6. Run the production `EXPLAIN` and check `ork_class` names and the FULLTEXT settings.
7. Apply the HANDOFF corrections in section 6.

**Size and how to cut review burden.**
- vs `33714e6`: **310 files, +68,645/−5**.
- vs `origin/master`: 322 files, +77,135. This includes 8,492 lines of spec and research docs.
- Of the 68,645 lines:
  - tests: about 33,500, including 16,151 lines of JSON fixtures (`catalog.json` alone is 3,131);
  - docs: about 3,400;
  - product code: about 31,800 (PHP lib 14,083; templates, JS and CSS 14,228; controllers 2,173; models 603; migrations about 600).

What I would cut or split:
1. Ship phases 1 to 4 (the library) as PR 1. Phases 5 to 7 (fields, layouts, fit and the map editor, the riskiest UI) go in PR 2.
   Phase 8 (suggestions and play log) goes in PR 3.
2. Drop wave A (CA-01 to CA-10) from the first merge. It is off by default and adds 7 tables, about 30 files and about a quarter of
   the review surface. Bring it back addition by addition, starting with the card (CA-01) and export (CA-10), which have no tables.
3. Leave out the phase 10 outline and the research and spec docs (keep the guide and the README).
4. Do not hand-review the generated or snapshot JSON fixtures. Mark them as generated (`tools/battlegame/dump-map-catalog.php`
   produces the catalog).
