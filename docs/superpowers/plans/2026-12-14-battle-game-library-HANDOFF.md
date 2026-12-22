# Battle Game Library: hand-off

For the owner, on return. Branch `feature/battlegame-library`. Nothing here is deployed, no PR is open, and no production config was touched.

> **LAUNCH WARNING: merging this branch turns the library ON in production.** `config.dist.php` defines `BGL_ENABLED` as `true`, and production's `config.php` has no `BGL_ENABLED` line, so an absent constant means on (`BattleGame::enabled()`). The nav entry, the Battle Games links in the park and kingdom Reports tabs (games of this park/kingdom and the library; the field templates link is in Admin Tasks, for officers) and the attendance panel appear and every endpoint answers as soon as the code is deployed, whether or not the tables exist. Safe options, pick one before merging:
>
> 1. Apply **all 11 migrations** (section 4) to the production database first, then merge. Migration 11 is required by the phase 11 code for every library query (list, search, game page, create), so it must be applied **before** the code is deployed, and **run again after the deploy** (its data backfill catches games written by a not-yet-updated server in between). Migrations 6 to 10 only add tables for the creative additions, which ship off, but apply them too so nothing is missed. Or
> 2. Add `define('BGL_ENABLED', false);` to production `config.php` before or with the merge (the library stays hidden until you flip it, with no restart-order risk), and apply **all 11 migrations before you flip it** (migration 11 first of all, and again after the deploy).
>
> I did **not** change the `BGL_ENABLED` default in `config.dist.php`: that is an owner decision (a default of `false` would also be reasonable). The creative additions (CA-01 to CA-10) are off in `config.dist.php` and need no action.

## Owner decisions (answered while you were offline; all built or recorded)

- `BGL_ENABLED` default stays ON (the launch warning above stands).
- First merge: the core library plus CA-01 card, CA-02 rules summary, CA-10 export, CA-04 runner and CA-05 game-day plan. All ten additions still ship off in `config.dist.php`; the first merge decides which you switch on.
- Thresholds (70% fit, stretch `max(2, 15%)`, 14 and 42 day windows, 50 ft spawn spacing) are kept; tune after real use.
- Phase 10 later ideas (CA-11 to CA-31) are left unbuilt. The AmtWiki research is left as it is. No pull request is open.
- Games may be kept by a player, a park or a kingdom (officer edit, transfer): **phase 11, built** (README D89 to D113).
- DOMPurify is **vendored** (3.5.1, `orkui/template/default/script/js/dompurify/`, verified against the npm hashes).

## 1. In one minute

- The library is built through phase 9 (wave A of the creative additions) plus phase 11 (games kept by a park or kingdom). Phase 10 is only an outline and was not built.
- The core library (phases 1 to 8) is on whenever `BGL_ENABLED` is on. The ten creative additions (CA-01 to CA-10) ship **off** in `config.dist.php`; switch each on by adding its `define('BGL_CA_X', true);` line to `config.php`.
- A late review found one blocker: every creative Ajax action fataled on a real server because a controller never loaded its model. It is fixed, and a new test now runs every battle game route and action through the real constructors in child processes, with a real `ork_session` token for signed-in viewers, authorization checks per action (signed out 5, no or wrong token 3, read-only actions write nothing) and a run with the library off (`BGL_LIB_OFF=1`). The whole-feature review (`...-review-final.md`) found no blocker; its two important findings are fixed.
- Verified on 2026-12-21 (commands run against the local docker stack):
  - **PHP 8.1.** The site at `:19080` is served by `php8.1-fpm` (PHP 8.1.2) in `ork3-php8-app`, so every page and Ajax action exercised locally already runs on 8.1. Inside that container `php -l` passes on all 55 battle game PHP and template files, and the library pages (`BattleGame`, `BattleGame/game/{id}`) answer 200 with no PHP error. PHPUnit itself needs PHP 8.2 or later, so the test suites run on the host interpreter, not on 8.1.
  - **Headcount query.** `EXPLAIN` of `BattleGame::headcountSql` on the local `ork` copy (a real production backup, 3,692,530 attendance rows) uses `idx_att_date_park_ym_mundane` (type ref, `const,const`, 1 row estimated) and joins `ork_class` on its primary key. Production indexes should match the backup, but confirm once with `SHOW INDEX FROM ork_attendance WHERE Key_name='idx_att_date_park_ym_mundane'`.
  - **Caster classes.** Local `ork_class` has Bard (5), Druid (7), Healer (8) and Wizard (17), an exact match for `CASTER_CLASS_NAMES`.
  - Migrations 1 to 11 are applied on local `ork` (29 tables; `owner_type`, `owner_id` and `rev` present), as reported by the review round.
- Not verified: the three Playwright specs (edited in the review round, not run locally because there is no working test login on this stack), dark theme and 390px by eye, toolbar icons with the real Font Awesome.

## 2. What is built, per phase

Base is `c43192f` (merge-base with `origin/master`); the branch has 142 commits since (`c43192f..HEAD`; 24 are the final pass and the last pass, `dda4d2b^..598f3c88^`, and 22 are phase 11 with its review and review fixes, `598f3c88^..HEAD`). Commit boundaries below are first to last commit of each phase (`git log <first>^..<last>`).

| Phase | What it gives you | Commits |
|---|---|---|
| 1 Write and keep | Create, edit, view, delete a battle game as a private draft: a structured form (core fields, teams, roles, objectives, props, restrictions, variants, credits, modes, purposes, tags), a read view, "My games", nav entry, kill switch `BGL_ENABLED`. | `10da2b2` to `4f94b18` |
| 2 Share and browse | Visibility (private, park, kingdom, public, share link), the library page with tabs, search and filters, "best fit for N players", profanity check, `noindex`, the guide. **First release point.** | `4f321c5` to `5df52a5` |
| 3 Copy and save | Copy with lineage and credit, saves and the Saved tab, sort by copies and saves, print. | `5275afb` to `8057021` |
| 4 Moderation | Officer unshare and release, admin remove and restore, hold banner, activity history. | `c497482` to `013f840` |
| 5 Field bases | Drawn field bases (a map editor on a grid: bounds, no-go areas, features), versions, sharing, clone, transfer, SVG/PNG/print export. | `4e33938` to `1f3ebb5` |
| 6 Layouts | A game's layout drawn on a field base, pinned to a base version, site rules and conflicts, true-scale print. | `c634e92` to `b692f34` |
| 7 Use at my field | Fit check of a game's layouts against one of your fields, and adopt a layout onto it. | `14c6e91` to `7945bbd` |
| 8 Suggestions | "Battle games for today" panel on the attendance page (headcount, class mix, recency), the play log ("We played this"). | `0693047` to `0f729a0` |
| 9 Creative wave A | The frame (flags, slots, shared controllers) and CA-01 card, CA-02 pitch, CA-03 surprise me, CA-04 runner, CA-05 game-day plan, CA-06 collections, CA-07 feedback, CA-08 design hints, CA-09 park prop kit, CA-10 export. | `9420ada` to `c8162b6` |
| Final pass and last pass | Review blocker B1, the real-constructor smoke harness, the fixes in section 8, and the whole-feature review's fixes (I-A, I-B, m-1 to m-5, nits; build-notes "Last pass"). | `dda4d2b^..598f3c88^` (24) |
| 11 Org-owned games | Games kept by a park or kingdom: owner picker, officer edit, transfer (including back to yourself), \"Our games\" with an owner filter, hold rules, vendored DOMPurify, migration 11. Reviewed twice (review 11 and its fixes). | `598f3c88^..HEAD` (22, with the review and its fixes) |

Per-phase review findings and what was done about them are in `...-review-phase-*.md` and `...-build-notes.md`. Every deviation from the spec has a row (D1 to D113) in the README.

## 3. Run it locally

1. MariaDB on `127.0.0.1:19307` (login `ork`/`secret`, test DB `ork_test`). If it is down: `mariadbd --user=mysql --port=19307 --bind-address=127.0.0.1 &`, then `OPTIMIZE TABLE ork_battlegame; OPTIMIZE TABLE ork_battlegame_field;`.
2. Apply the migrations (section 4) to `ork_test`.
3. Unit: `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --filter 'BattleGame|AttendanceParkLazy' tests/Unit`
4. Integration, additions on and off: the same command on `tests/Integration`, and again with `BGL_CA_OFF=1` in front. Run `tests/Unit` and `tests/Integration` in separate processes (some class names exist in both).
5. JS: `npm run test:js`.
6. The smoke test alone: `... --filter BattleGameFeaturesRealControllerSmokeTest tests/Integration` (about a minute; `BGL_SMOKE_DUMP=/some/file` writes one line per request).
7. Playwright (needs the docker stack at `127.0.0.1:19080` and the seeded local accounts): three specs, `npm run test:e2e:battlegames`, `test:e2e:battlemap` and `test:e2e:battlesuggest` (`tests/e2e/battle-game-library.spec.ts`, `battle-game-map.spec.ts`, `battle-game-suggest.spec.ts`). Not run: there is no working test login on the local stack yet.
8. Library off: `BGL_LIB_OFF=1` in front of any phpunit command (test and dev config only).

## 4. Migrations, in order

Migrations 1 to 10 are idempotent DDL (`CREATE TABLE IF NOT EXISTS` / `ADD COLUMN IF NOT EXISTS`). Migration 11 is idempotent DDL **plus an idempotent data backfill** (`UPDATE ... SET owner_id = owner_mundane_id`), so it is safe to run twice but is not DDL only. All are classified **S, render full** in `tools/ork-db/manifests/migration-classification.json5`. Each has a DROP block at the end for a rollback.

| # | File | Adds | Needed by |
|---|---|---|---|
| 1 | `2026-12-14-battle-game-library.sql` | 16 tables: games and child rows, saves, activity | Phases 1 to 4 (the library) |
| 2 | `2026-12-14b-battle-game-fields.sql` | field, field version, field rule tables | Phase 5 |
| 3 | `2026-12-15-battle-game-field-rev.sql` | `ork_battlegame_field.rev` | Phase 5 |
| 4 | `2026-12-15b-battle-game-layouts.sql` | layouts and the site-rule roll-up | Phase 6 |
| 5 | `2026-12-15c-battle-game-plays.sql` | play log | Phase 8 |
| 6 | `2026-12-15d-battle-game-ca-narrate.sql` | pitch table | CA-02 |
| 7 | `2026-12-15e-battle-game-ca-plan.sql` | plan and plan item | CA-05 |
| 8 | `2026-12-15f-battle-game-ca-collections.sql` | collection and collection item | CA-06 |
| 9 | `2026-12-15g-battle-game-ca-feedback.sql` | play feedback | CA-07 |
| 10 | `2026-12-15h-battle-game-ca-kit.sql` | park prop kit | CA-09 |
| 11 | `2026-12-18-battle-game-org-owned-games.sql` | `owner_type`, `owner_id`, `updated_by` on `ork_battlegame`, an index, and a backfill (`owner_id = owner_mundane_id` for player rows). **Run it again right after the deploy**: it is idempotent, and it catches any game a not-yet-updated server wrote between the first run and the switch. Until then the code treats a player row with `owner_id` 0 as its author's | Phase 11. **Required by the core library code** (every query reads `owner_type`) whenever phase 11 (PR 6) is merged: apply it before the deploy and again after it |

CA-01, 03, 04, 08 and 10 have no tables. Apply **all 11** before the deploy (1 to 5 and 11 are needed as soon as the library is on; 6 to 10 only back their additions, which ship off, but run them with the rest), then run 11 once more right after the deploy.

## 5. Config flags and what ships off

In `config.dist.php`:

- `BGL_ENABLED` is **true** (the whole library). An install whose `config.php` predates it has the feature on: see the launch warning at the top. Set it false to hide everything (the nav entry, pages and endpoints).
- `BGL_ORG_GAMES` is **true** in `config.dist.php` (undefined also means on). False hides org creating, copying, moving and the owner UI; reading and managing games an org already keeps is unaffected. Tests use `BGL_ORG_OFF=1`.
- `BGL_CA_CARD`, `_NARRATE`, `_RANDOM`, `_RUNNER`, `_PLAN`, `_COLLECTIONS`, `_FEEDBACK`, `_HINTS`, `_KIT`, `_EXPORT` are all **false**. They are on in `config.dev.php` and `config.test.php` (and `BGL_CA_OFF=1` turns them off there for the test runs). An addition that is off is invisible: pages "Not found.", endpoints "Not available.", no script loads. With all off the core pages are byte-identical to the pre-phase-9 tree.
- To switch one on: add `define('BGL_CA_X', true);` to `config.php` (an install whose `config.php` predates the feature has no such line to change), reload PHP (php-fpm, or `ork3-php8-app` locally), open the page it adds. To switch off, set false and reload.
- To remove one for good, follow README section 5.15.

## 6. Deployment checklist

1. Apply **all 11 migrations** (1 to 5 and 11 are needed by the library itself, 6 to 10 by the additions you will switch on; run them all) to the docker `ork` and `ork_test` databases (`docker exec ... mariadb ... < db-migrations/<file>.sql`; for `ork_test` on the docker stack `bin/ork-db deploy-sandbox --force-refresh` also renders them, they are classified `full`), then `docker restart ork3-php8-app` so PHP picks up new classes and config. Decide the launch mode first (warning at the top).
2. FULLTEXT: library search uses a FULLTEXT index on the game table. Check `innodb_ft_min_token_size` and the stopword list on the docker server (short words like "ring" may not match as expected). `OPTIMIZE TABLE ork_battlegame` after a bulk load rebuilds it.
3. **Headcount index.** The attendance headcount query (`BattleGame::headcountSql`, public so you can print it) was checked with `EXPLAIN` on realistic data: the local copy of production (3,692,530 attendance rows) uses `idx_att_date_park_ym_mundane`, a ref lookup on `(date, park_id)` with 1 row estimated. Confirm the index exists on production with `SHOW INDEX FROM ork_attendance WHERE Key_name='idx_att_date_park_ym_mundane'`.
4. **Caster class names.** The class-mix line counts `BattleGameCatalog::CASTER_CLASS_NAMES = Bard, Druid, Healer, Wizard` against `ork_class.name` (lower-cased). Checked against the local copy of production: `ork_class` has Bard (5), Druid (7), Healer (8) and Wizard (17), an exact match. Recheck only if production's class list changes.
5. **DOMPurify.** DOMPurify 3.5.1 is vendored in `orkui/template/default/script/js/dompurify/` (same origin, SRI, hashes in its README) and used by the game page, the edit preview and the CA-02 pitch. Without it the game page's rules, setup, scoring and variants are rebuilt from an allowlist by `battlegame-safe.js` (readable, nothing unsanitised runs). No CDN is involved for the battle game pages.
6. Run the Playwright specs against the docker stack with the seeded accounts (`Emily_BH`, `Dex_FF`, `Carter_EtH`, `loulee`, `admin`, password `password`, local only).
7. Look at the pages by eye: dark theme and 390px wide (library, game page, edit form, map editor, card, runner, plans, kit). Headless checks cover markup and overflow, not colour.
8. Check the toolbar icons render with the real Font Awesome (the map editor and several buttons use `fas fa-*` names I could not see drawn).
9. **Right after the deploy, run migration 11 again** (`2026-12-18-battle-game-org-owned-games.sql`): it backfills `owner_id` for any player game a not-yet-updated server wrote between the first run and the switch. Then smoke the live site with the harness idea in mind: load `BattleGame/index`, a game, `BattleGame/fields`, and, with additions on, `BattleGameX/card/<id>`, and `grep -ci 'warning\|fatal'` the output.
10. Optionally add the What's New entry proposed at the end of `docs/battle-game-library-guide.md` (not added on purpose).

### Production

The list above is the local docker runbook. On production, in this order:

1. **Back up the database** (full dump, or at least the `ork_battlegame*` tables and `ork_attendance` are untouched but `ork_battlegame` is altered by migration 11).
2. **Add `define('BGL_ENABLED', false);`** (and any `BGL_CA_*` lines you will use, all `false` for now) to production `config.php` before any code goes out, so the library stays hidden while it deploys.
3. **Apply migrations 1 to 11 in file order** (section 4), including any later `2026-12-20*` file (`2026-12-20-battle-game-objective-stage.sql` at the time of writing; check `ls db-migrations | grep battle-game`).
4. **Verify the schema:** `SHOW TABLES LIKE 'ork_battlegame%';` (29 tables expected), `SHOW COLUMNS FROM ork_battlegame LIKE 'owner_%';` (`owner_type`, `owner_id`) and `SHOW COLUMNS FROM ork_battlegame_field LIKE 'rev';`.
5. **Deploy the code and reload PHP** (php-fpm on production, the app container locally).
6. **Run migration 11 again**, then check `SELECT COUNT(*) FROM ork_battlegame WHERE owner_type='player' AND owner_id=0;` returns 0 (the code already reads a player row with `owner_id` 0 as its author's, so the re-run is a tidy-up, but the check tells you it worked).
7. **Flip `BGL_ENABLED` to `true`**, reload PHP, and run the smoke steps (item 9 above).
8. **Rollback:** set `BGL_ENABLED` to `false` and reload PHP. Never run the DROP blocks at the end of the migration files during an incident; they are for removing the feature for good.

**Not part of this branch:** `tests/Unit/SurveyResultsPairwiseTableCssTest.php` (it now filters several 600px blocks with `preg_match_all` because the survey stylesheet has more than one phone block) is a Survey fix. It ships separately as a small `Bugfix:` PR against master and stays out of every battle game commit.

## 7. Assumptions to confirm

The spec's open questions (Q1 to Q37) were answered with defaults so the build could proceed. The ones that matter most, and the default taken:

| Q | Default taken | Confirm |
|---|---|---|
| Q2 | Every logged-in, non-suspended player may create games. | Or officers only? |
| Q3 | **Resolved (phase 11): a game belongs to a player, a park or a kingdom.** Officers of the owning park (and of the kingdom above it) edit and share it; the author keeps no say once it is the park's; any manager can move it (to themselves, or to another org they keep games for). | Authority flows down only (D24). |
| Q4 | "Share with my park or kingdom" means the owner's home park and kingdom, snapshotted when shared. | |
| Q5 | Public and link games are readable signed out; park and kingdom games need a login. | |
| Q6, Q7, Q8 | No moderation beyond admins and officers' unshare; no report button; copies cannot be forbidden and are not kept in sync. | |
| Q12 | "Officer" means `AUTH_CREATE` on the park or kingdom (as surveys do). | |
| Q13 | Maximum field 120 x 120 cells (600 x 600 ft). | |
| Q18, Q28, Q32 | Thresholds are guesses in one constants block (`BattleGameCatalog::LIMITS`): 50 ft spawn spacing, 20% imbalance, 100 sq ft a player, 70% fit, stretch `max(2, 15%)`, recently played 14 and 42 days. A reeve should look at them. | |
| Q23 | ORK admins do **not** read private games or fields through the UI. | A privacy decision. |
| Q24 | An unset suitability switch counts as unknown, not "probably fine". | |
| Q31 | The headcount is distinct players signed in at that park that day (not online, not at an event); reeves counted unless unticked. | |
| Q33 | That park's officers see that it played a game; everyone else sees a bare count. | |
| Q34 | "Youth present" is a manual toggle (ORK has no dependable age field). | |
| Q36 | Wave A additions ship off until you switch them on. | |
| Q37 | The suggestions panel is on `Attendance/park` only, not the newer park profile page. | |

Other defaults chosen during the build (see the D rows): plan items and collection limits (50 plans, 20 games a plan, 50 collections, 100 games each, notes 200 characters), feedback shows only after 3 plays with a tap, runner state lives in the browser only, pitch text 5000 characters.

## 8. Known gaps and deferred work

**From the final pass (details in build-notes "Final pass"):**

- Spec 17.3 wave A items not built: the card's "In short" pitch (it would couple CA-01 to CA-02), the runner's "Shattered" pool state and Domination countdown, a plan run sheet that concatenates the cards (it links them).
- A private game's pitch text is word-checked when saved shared or linked, not when the game is later made public (the core publish path has no hook). The same is true of layout text (carried from phase 6).
- Held games read slightly differently for the holding officer across pitch/card (visible) and feedback/export (not found) (N1, left alone on purpose).
- Addon script URLs must be on the page's own origin (N6); this breaks only if `HTTP_TEMPLATE` points at another host.
- Plan changeover check treats game 1 as having no setup (N5).

**Phase 11 (org-owned games) gaps:** plans and collections stay personal (R10); the transfer dialog has no picker for a park the actor is not an officer of (by design); the e2e addition was written but not run (no docker here); other CDN DOMPurify tags are untouched on purpose: `Survey_build.tpl` line 212 and `Survey_take.tpl` line 98 (cdnjs 3.1.6) and `revised-frontend/Playernew_index.tpl` line 4665 (jsdelivr `@3`, unpinned). Switching them is a two-line follow-up that reuses the vendored file.

**Earlier deferrals still open:** phase 8 "recently played" list and kingdom-officer park pick (D59); map editor gaps (red drop ghost, `snapToElements`, canvas and mask controls on free-grid layouts, bell glyph, rebase not drawn); Phase 10 not built.

**Phase 10 (not built):** `...-phase-10-creative-wave-b.md` is an outline of CA-11 to CA-23, each its own small build behind its own flag: team maker (11), secret-assignment dealer (12), featured shelf (13), report a game (14), lineage tree (15), designer stats (16), change history and revert (17), follow a game (18), modifier games (19), glossary pop-ups (20), import (21), class-mix warnings (22), rotation scheduler (23). The outline suggests starting with 13 and 14, then 11 and 12. CA-17 and CA-18 need a server-side `game_saved` hook point that the frame does not have yet. Nothing in it is marked must or should, so none was built. Ideas that stay ideas are CA-24 to CA-31 (league mode, quest-night planner, campaign planner, free-text reviews, kingdom review queue, localised strings, seasonal tags, live scoreboard).

## 9. The unit-suite baseline

**Current (run 2026-12-21, `vendor/bin/phpunit -d memory_limit=-1 --no-coverage --testsuite unit`):** 2640 tests, 1 failure, 1 skipped. The one failure is `BattleGameAssetsTrackedTest::testEveryReferencedAssetIsTrackedByGit`, which reports `bgm-icons.js` as loaded but untracked; it passes once that file is staged with the change that uses it. The baseline below is out of date and kept for history. It used to be a **known baseline of 6 errors and 34 failures** (2530 tests, 14 skipped). It is the same after the review 11 fixes as before them, matches the base commit `33714e6` on the same database, and **none of the failures is a battle game test**. The failure count depends on the seed data of the local database (an earlier run on a differently seeded database showed 23 failures, and the build-notes recorded 35 at base); state it as "identical to base", not as a fixed number. The classes in the last run: (`AbbreviationUniqueTest`, `AdminDashboardTrendStatsTest`, `AttendanceDatesTest`, `AuthorizationWhoAmITest`, `AuthorizeClientLabelTest`, `AwardOptionGroupsTest`, `EventEmbedTest`, `ModelEventMergeSeamTest`, `ModelPlayerCacheTest`, `PlayerScrollRecipientsTest`, `QualTestScoreTest`, `ScrollExcludedAwardsTest`, `ScrolleryPrintDecisionTest`, `ServerHealthStatsTest`, `SessionCapTest`, `SurveyResultsPairwiseTableCssTest`). The build-notes ("Unit suite drift") compare the whole unit suite against the base commit `33714e6` in a scratch worktree on the same local database: the base had 6 errors and 35 failures and this branch's failing names were a subset of the base's. They fail for lack of seed data in the schema-only local database (no class rows, no award catalogue, no login accounts) and one file-mtime test, so the count moves with what the local database holds. The battle game filter (`--filter 'BattleGame|AttendanceParkLazy'`) is clean in both directories, with the additions on and off.

## 10. Test counts at hand-off

- Unit, `--filter 'BattleGame|AttendanceParkLazy'`: 907 tests, OK (the same with `BGL_CA_OFF=1` and `BGL_ORG_OFF=1`; the review 11 fixes added unit assertions to existing tests, not new tests).
- Integration, same filter: 494 tests as reported by review (493 when this section was written), OK with the additions on (1 skipped), with `BGL_CA_OFF=1` (1 skipped) and with `BGL_ORG_OFF=1` (36 skipped: the org write tests skip themselves there) (the smoke class has 18 tests and takes about two minutes per run; run the on and off passes one after the other, not at the same time, because they share `ork_test`).
- JS, `node --no-maglev --test tests/js/*.test.js` (run 2026-12-21 in the working tree): 849 tests, 846 pass, 0 fail, 3 skipped (the skipped ones drive headless Chrome with the CDN blocked and skip when Chrome is not installed).
- `--testsuite unit` (run 2026-12-21): 2640 tests, 1 failure (`BattleGameAssetsTrackedTest`, until `bgm-icons.js` is staged), 1 skipped. The older baseline of 2530 tests, 6 errors and 34 failures is history (section 9). Re-run and record at merge.
- Headless Chrome (Chrome with Playwright against `php -S` serving the repo with `ENVIRONMENT=TEST`): the card "Played as" and "Layout" forms and the runner "Mode" form were submitted and each landed back on its own page with the chosen option in the query string.
- Not run: the three Playwright specs (the review round added a cone, colour and Other Object icon step to the map spec and moved cleanup into `afterAll` hooks), because there is no working test login on the local stack; anything on the real network (Font Awesome); dark mode by eye. PHP 8.1 is covered by the local stack itself (section 1): it serves the site on `php8.1-fpm`, and `php -l` passes on all 55 files there. PHPUnit needs PHP 8.2 or later, so it cannot run inside that container.
- The smoke harness now renders the real theme with a real `ork_session` token, but only checks markup.

## 11. How to split this into reviewable PRs

The branch is one stack of 142 commits (342 files, +83,771 lines against the merge base, measured with `git diff --stat $(git merge-base master HEAD)..HEAD | tail -1`; the earlier figure was 330 files and about +75,300 lines against `33714e6`: about 36,400 are in `tests/`, 16,000 of those JSON fixtures; the rest is product code, templates, scripts and documents). Do not hand-review the generated JSON fixtures (`catalog.json` is produced by `tools/battlegame/dump-map-catalog.php`). The reviewer's suggestion, as stacked PRs, each branched from the previous one (ranges are `git log <first>^..<last>` and include the review-fix commits between them):

| PR | Contents | Commits |
|---|---|---|
| 0 (optional) | Research and design docs only | `c43192f..10da2b2^` (7) |
| 1 | Phases 1 to 4: the library (write, share, copy, moderation), its guide and migration 1 | `10da2b2^..013f840` (29) |
| 2 | Phases 5 to 7: field bases, layouts, fit, and the map editor (the riskiest UI), migrations 2 to 4 | `4e33938^..7945bbd` (36) |
| 3 | Phase 8: suggestions panel on attendance and the play log, migration 5 | `0693047^..0f729a0` (11) |
| 4 | Wave A (CA-01 to CA-10), all off by default, migrations 6 to 10. Bring it back addition by addition if you prefer: start with the card (CA-01) and export (CA-10), which have no tables | `9420ada^..c8162b6` (12) |
| 5 | Final pass and last pass: B1, the smoke harness, review fixes, hand-off. Fixes in it touch earlier phases, so either squash them into the PR they belong to, or land them with PR 4. **Depends on PR 4** (it fixes code PR 4 adds) | `dda4d2b^..598f3c88^` (24) |
| 6 | Phase 11: games kept by a park or kingdom (migration 11, transfer, "Our games"), vendored DOMPurify, documents, its review and review fixes. It edits files that PR 4 and PR 5 create (`BattleGameFeaturesRealControllerSmokeTest.php` from PR 5; `class.BattleGameCollection.php`, `class.BattleGamePitch.php` and the `BattleGameFeatures*` tests from PR 4), so it **lands after PR 4 and PR 5** (or squash it into the PRs it touches). It needs migration 11 before the deploy (section 4) | `598f3c88^..HEAD` (22) |
| 7 | The working-tree change set on top of HEAD (not yet committed when this was written): map additions (parking lots, cones, colours, icons, Other Space and Other Object in the catalog, map, render, editor and `bgm-icons.js`, fixtures and tests) and editor and nav polish (collapsible editor sections, library empty states, field template wording, the Field templates button in the library, nav labels), plus the review round's fixes. As counted now with `git diff --stat | tail -1`: 123 files changed, +9,029 and -1,525, and 33 untracked files. Commit it as its own PR 7, "Field templates: parking lots, cones, colours, icons; collapsible editor; nav", after PR 6, or in two (map additions first, then editor and nav polish). Note it changes PR 2's map schema (new element types and attributes the PHP validator accepts), so say so in the PR text. Leave `tests/Unit/SurveyResultsPairwiseTableCssTest.php` out of it. Untracked files it must include: `bgm-icons.js`, `tests/Unit/BattleGameAssetsTrackedTest.php`, and the suggestion-row add-ons `battlegame-x-card-row.js` and `battlegame-x-runner-row.js` with their tests. | not committed |

**First merge (owner decision):** PRs 1 to 3, then from PR 4 only CA-01 (card), CA-02 (rules summary), CA-10 (export), CA-04 (runner) and CA-05 (game-day plan), with PR 5 (the blocker fix and the smoke harness) and PR 6 (in that order: 4, 5, 6). Keep every addition off in `config.dist.php` until you switch it on. A few review-document commits sit between the ranges (for example `c77ad174`, between PR 4 and PR 5). PR 5 ends at `598f3c88^` and PR 6 starts after it, so the ranges do not overlap. The phase boundaries are the ones in section 2. Phase 10 is an outline only and can stay out. I have not split the branch; this is a suggestion.

**I did NOT change the `BGL_ENABLED` default.** `config.dist.php` still has `define('BGL_ENABLED', true);`; with production's `config.php` having no such line, merging PR 1 (or the whole branch) switches the library on. See the launch warning at the top and decide before merging anything.
