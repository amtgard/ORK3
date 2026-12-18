# Battle Game Library: plan index and shared conventions

Date: 2026-12-14. Branch: `feature/battle-game-library`.
Spec: `docs/superpowers/specs/2026-12-14-battle-game-library-design.md` (called "the spec").
Research: `docs/superpowers/research/2026-12-14-amtgard-battlegame-structure.md` (called "the research").

**This file is authoritative.** Where a phase plan and this README disagree, this README wins;
where this README and the spec disagree, this README wins and the difference is listed in
§8 "Spec deviations". Every phase plan (1 to 10) follows the conventions here. If a later
phase needs a convention changed, it changes it here first, in its own commit, and says so.

> **For agentic workers:** each phase plan is written for a builder with no other context.
> Read this README in full, then the phase plan, then the spec sections the plan names.
> Steps use checkbox (`- [ ]`) syntax.

---

## 1. Plan files and phase order

| Phase | Plan file | What ships | Depends on |
|---|---|---|---|
| 1 | `2026-12-14-battle-game-library-phase-1-write-and-keep.md` | migration, `BattleGameCatalog`, owner create / edit / view / delete, the form, read view, "Mine" list, nav entry | — |
| 2 | `2026-12-14-battle-game-library-phase-2-share-and-browse.md` | visibility, `visibleWhere`, share check, share link and `BattleGame/s/{slug}`, library tabs, search and filters, `BattleGameSuggest` (pure ranking), profanity, `noindex`, guide doc. **Release point.** | 1 |
| 3 | `2026-12-14-battle-game-library-phase-3-copy-and-save.md` | copy with lineage and credit, saves and the Saved tab, sort by copies and saves, park and kingdom links and scope routes, print stylesheet | 2 |
| 4 | `2026-12-14-battle-game-library-phase-4-moderation.md` | officer unshare and release, admin remove and restore, hold banner, activity history, admin "Removed" tab | 2 (3 recommended first) |
| 11 | `2026-12-14-battle-game-library-phase-11-org-owned-games.md` | games kept by a park or kingdom (owner picker, officer edit, transfer, "Our games"), vendored DOMPurify | 1 to 9 and the final pass (it edits files that phase 9 and the final pass create) |
| 5 to 10 | written by the second planner, same naming (`…-phase-N-<slug>.md`) | fields and map editor (5), layouts (6), use at my field (7), suggestions and play log (8), creative additions (9, 10) | 5 needs 4; 6 needs 5; 7 needs 6; 8 needs 2; 9 needs 1 to 8 as each addition says |

Phases run in order 1, 2, 3, 4. Each phase leaves the site working and its tests green. Do
not start a phase until the previous phase's acceptance criteria all hold.

## 2. Environment and commands (verified in this container on 2026-12-14)

The container has PHP 8.3.6 (`pdo_mysql`, `mbstring`, `intl`), Node 22, no Docker daemon and
no web server. The repo's `composer.lock` wants PHP 8.4 for some dev tools, and the PHPUnit
bootstrap (`tests/bootstrap.php` → `startup.php`) **opens a DB connection even for the unit
suite**, so without a database nothing in PHPUnit runs. The recipe below was run end to end
by the planner; `tests/Integration/SurveyTest.php` passed (25 tests) on the result.

### 2.1 One-time setup (skip any step that is already done; check with the commands shown)

```bash
cd /home/user/ORK3
# PHP deps (vendor/ is git-ignored). Check: ls vendor/bin/phpunit
composer install --no-interaction --ignore-platform-reqs

# Local MariaDB 10.11 on port 19307 (the port config.test.php expects). Check: mariadb -uroot -e 'SELECT 1'
sudo -n true 2>/dev/null; apt-get install -y mariadb-server     # only if `which mariadbd` prints nothing
mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld
(mariadbd --user=mysql --port=19307 --bind-address=127.0.0.1 > "$SCRATCH/mariadb.log" 2>&1 &)
sleep 4
mariadb -uroot -e "CREATE DATABASE IF NOT EXISTS ork_test CHARACTER SET utf8mb4;
  CREATE USER IF NOT EXISTS 'ork'@'127.0.0.1' IDENTIFIED BY 'secret';
  CREATE USER IF NOT EXISTS 'ork'@'localhost' IDENTIFIED BY 'secret';
  GRANT ALL ON ork_test.* TO 'ork'@'127.0.0.1'; GRANT ALL ON ork_test.* TO 'ork'@'localhost';"
```

`$SCRATCH` is your session's scratchpad directory. Never write these helper files into the repo.

**Schema for integration tests.** `bin/ork-db render` refuses to run here ("this host is
classified as production"): do **not** try to get around that tier check. Instead compose the
schema section only (the same order `tools/ork-db/Render.php::sectionSchema()` uses) with a
throwaway script in your scratchpad, `$SCRATCH/schema-only.php`:

```php
<?php
// php schema-only.php /home/user/ORK3 out.sql : writes a file, touches no database.
declare(strict_types=1);
[$_, $repo, $out] = $argv;
$tool = $repo . '/tools/ork-db';
require $tool . '/lib/ValidationException.php';
require $tool . '/lib/Json5.php';
require $tool . '/lib/MigrationClassifier.php';
$c = new OrkDb\MigrationClassifier($repo, $tool);
$l = ['SET FOREIGN_KEY_CHECKS=0;', 'DROP DATABASE IF EXISTS ork_test;', 'CREATE DATABASE ork_test;', 'USE ork_test;'];
$l[] = file_get_contents($repo . '/ork.sql');
$l[] = file_get_contents($tool . '/templates/schema/baseline-gaps.sql');
foreach ($c->renderSources() as $s) { $l[] = $c->sanitizeMigrationSql((string) file_get_contents($s['path'])); }
$l[] = file_get_contents($tool . '/templates/schema/post-schema-indexes.sql');
$l[] = file_get_contents($tool . '/templates/schema/supplements.sql');
file_put_contents($out, implode("\n", $l) . "\nSET FOREIGN_KEY_CHECKS=1;\n");
```

```bash
php "$SCRATCH/schema-only.php" /home/user/ORK3 "$SCRATCH/schema.sql"
mariadb -uroot --force < "$SCRATCH/schema.sql" 2> "$SCRATCH/schema.err" > /dev/null   # 4 known errors, see below
mariadb -uroot -e "GRANT ALL ON ork_test.* TO 'ork'@'127.0.0.1'; GRANT ALL ON ork_test.* TO 'ork'@'localhost';"
```

Four statements fail on this composed schema and are harmless for this feature (two
`information_schema.STATISTICS` guards, an ambiguous `park_id` in an online-attendance
backfill, one config seed). The schema has no seed data: integration tests must create every
row they use (the fixtures in this feature do).

Because the migration list is classified, a new migration only reaches this schema once it
has its entry in `tools/ork-db/manifests/migration-classification.json5`. During a phase,
apply the feature's own migration directly: `mariadb -uroot ork_test < db-migrations/<file>.sql`.

### 2.2 Commands

| What | Command (run from `/home/user/ORK3`) |
|---|---|
| One PHP test file | `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory="$SCRATCH/phpcache" tests/Unit/BattleGameCatalogTest.php` |
| PHP unit suite | `ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory="$SCRATCH/phpcache" --testsuite unit` |
| PHP integration suite | same with `--testsuite integration` (slow; prefer the feature's own files) |
| Filter by name | add `--filter BattleGame` (**pass a file path too**; a bare `--filter` with no path ran nothing here) |
| PHP lint | `php -l <file>` |
| JS unit tests | `npm run test:js` (`node --no-maglev --test "tests/js/**/*.test.js"`, no npm install needed) |
| Playwright | `npx playwright test tests/e2e/battle-game-library.spec.ts` (**cannot run in this container**: needs the docker stack at `127.0.0.1:19080` and the local mirror accounts; write the spec, run it where the stack exists, and say in the final report that it was not run) |
| Read-only SQL | `mariadb -uroot ork_test -e "<query>"` |

Pre-existing noise you can ignore: the PHPUnit warning "No code coverage driver available"
and the deprecation count. Do not run `bin/run-unit-tests.sh`, `bin/run-ork-db-checks.sh` or
`bin/ork-db deploy-sandbox` (they need Docker and the tier check).

## 3. Git rules (every phase)

- Work on `feature/battle-game-library` only. Never push anything except that branch
  (`git push origin feature/battle-game-library`), never open a pull request, never merge,
  never rebase shared history, never force-push.
- Stage explicit paths only (never `git add -A` or `git add .`). Run `git diff --cached --stat`
  before every commit. Never stage `system/lib/ork3/class.Authorization.php`.
- One commit per task (the plans say which). Subject starts `Battle games: `. End every
  message with the attribution lines your own session's system reminder gives you.
- The repo's pre-commit hook (`.githooks/pre-commit`, active only when
  `git config core.hooksPath` is `.githooks`) reformats staged PHP to PSR-12 and runs
  `npm run test:js` when `tests/js/` is staged. If it is active and reformats a file,
  re-run the tests before the next task. Do not activate or change hooks.
- Do not edit files outside the paths a plan lists, except to fix a test the plan's change
  broke (say so in the commit message).

## 4. Architecture and layering (verified in the codebase)

- **SQL only in `system/lib/ork3/`.** Controllers never touch the DB. `orkui/model/` is the only
  way from `orkui/` to the domain. Reference module: `class.Survey.php` →
  `orkui/model/model.Survey.php` → `controller.Survey.php` (pages) + `controller.SurveyAjax.php`
  (JSON) → `orkui/template/default/Survey_*.tpl`.
- **`startup.php` instantiates every `system/lib/ork3/class.X.php` with `new X()` at boot**
  (and requires the file to define class `X`). So every new domain class must have a public
  no-argument constructor that does no I/O beyond `global $DB` (see the note at the top of
  `class.SurveyTypes.php`). Pure catalogue classes are `final class` with static methods and
  the default constructor.
- **`Model::__construct` auto-creates `$this->BattleGame = new APIModel('BattleGame')`** because
  `class.BattleGame.php` exists, and `Model::__call` forwards unknown methods to it. Never rely on
  that: call only the explicit snake_case delegates you write in `Model_BattleGame`.
- **`Controller::__construct` auto-loads the model named after the controller**
  (`Controller_BattleGame` gets `$this->BattleGame`). `Controller_BattleGameAjax` must call
  `$this->load_model('BattleGame')` itself, as `Controller_SurveyAjax` does.
- **Never name a controller action `view`.** `Controller::view()` is the renderer that
  `orkui/index.php` calls after the action; overriding it breaks every page. The game page is
  `BattleGame/game/{id}` (see §8, D1). Also avoid `load_model`, `index` (except as the list
  page), `__call`, `controller_class`, `require_login`, `no_authorization`.
- Routes: `index.php?Route=Controller/action/rest` → `$C->action('rest')` (everything after the
  second slash is one string). Query parameters come from `$_GET`.
- The legacy `class.Game.php` and `ork_game*` tables are a different, old feature. Do not touch,
  extend or reuse them. Grep with care: `ork_battlegame_team` vs `ork_game_team`.
- None of the `BattleGame*` classes is ever added to the `JsonServer` list in
  `orkservice/Json/index.php` (their methods trust a `$uid` argument).

## 5. Shared conventions

### 5.1 Names

Phase 11: migration `2026-12-18-battle-game-org-owned-games.sql` (columns `owner_type`, `owner_id`, `updated_by`, an index, an idempotent backfill; run it again after the deploy). `owner_mundane_id` now means the AUTHOR (D90).

| Thing | Convention |
|---|---|
| Feature name in UI | "Battle Game Library"; nav label "Battle Games" |
| Domain classes | `BattleGame`, `BattleGameCatalog`, `BattleGameSuggest` (phases 1 to 4); later `BattleGameMap`, `BattleGameField`, `BattleGameLayout`, `BattleGameFit`, `BattleGameFeatures` |
| Tables | `ork_battlegame` and `ork_battlegame_<thing>` (always `DB_PREFIX . 'battlegame…'` in PHP) |
| Migrations | `db-migrations/2026-12-14-battle-game-library.sql` (phase 1 creates it with **all** phase 1 to 4 tables; phases 2 to 4 add no migration). Later files carry a letter so they sort after it: phase 5 `2026-12-14b-battle-game-fields.sql`, phase 6 `…14c-battle-game-layouts.sql`, phase 8 `…14d-battle-game-plays.sql`, phase 9 `…14e-…ca-plan`, `14f-…ca-collections`, `14g-…ca-feedback`, `14h-…ca-narrate`, `14i-…ca-kit`; phase 10 continues at `j`. A phase built on a later day renames its file to that day's date and keeps the order (date first, then letter; never reuse a date+letter already in `db-migrations/`). Each file gets a `migration-classification.json5` entry `{ "class": "S", "render": "full", "notes": "…" }` |
| Commit prefix | `Battle games: <what>` (all phases; phase 9/10 add the CA id, e.g. `Battle games: CA-01 game card`) |
| Model | `orkui/model/model.BattleGame.php`, `class Model_BattleGame extends Model`, snake_case one-line delegates |
| Controllers | `orkui/controller/controller.BattleGame.php` (pages), `controller.BattleGameAjax.php` (JSON) |
| Templates | `orkui/template/default/BattleGame_<action>.tpl` (`BattleGame_index.tpl`, `BattleGame_game.tpl`, `BattleGame_edit.tpl`) |
| CSS | `orkui/template/default/style/battlegame.css`; every class prefixed `bgl-`; map editor (phase 5) `bgm-` in `battlegame-map.css` |
| Page JS | `orkui/template/default/script/battlegame-index.js`, `battlegame-edit.js`, `battlegame-view.js`: one IIFE each, configured by `window.BglConfig` |
| Testable JS | `orkui/template/default/script/battlegame-core.js`, UMD, no DOM, `module.exports` in node and `window.BglCore` in the browser; tests `tests/js/bgl-core.<topic>.test.js` |
| PHP tests | `tests/Unit/BattleGame<Topic>Test.php`, `tests/Integration/BattleGame<Topic>Test.php`, fixture trait `tests/Support/BattleGameFixture.php` (required from `tests/bootstrap.php`) |
| JSON fixtures | `tests/fixtures/battlegames/*.json` (shared by PHP and JS tests) |
| e2e | `tests/e2e/battle-game-library.spec.ts`; `package.json` script `"test:e2e:battlegames"` |
| Session key | `battlegame_csrf` |
| Kill switch | `BGL_ENABLED` (§5.10) |

### 5.2 DB access (copy from `class.Survey.php`)

Copy these private helpers verbatim from the bottom of `class.Survey.php` into every DB class:
`fetchAll`, `fetchRow`, `exec` (with the `START TRANSACTION` / `COMMIT` / `ROLLBACK` switch onto
`BeginTrans` / `CommitTrans` / `RollbackTrans`), `execAll`, `abort`, `lastInsertId`, `ok`, `fail`,
`denied`, `esc`, and `nowSql()` (PHP clock, never SQL `NOW()`). Rules:

- `$this->db->Clear()` before every statement (the helpers do it). After any
  `HasAuthority` call the global DB handle carries ORM state: always go through the helpers.
- Writes through `exec()` (which uses `ExecuteChecked`) and check its bool. `Execute()` reports
  nothing.
- Every multi-statement write is one transaction: `exec('START TRANSACTION')` … `exec('COMMIT')`,
  and `return $this->abort('…')` on any failed statement.
- Integers are cast `(int)` and placed bare; strings go through `esc()` inside single quotes;
  catalogue keys are checked against the catalogue before use and then still pass through
  `esc()`; `LIKE` input also escapes `%`, `_` and `\` (`addcslashes($s, '%_\\')` before `esc`).
- Row-locking for stale checks: `SELECT … FOR UPDATE` after `START TRANSACTION`.
- Dates stored are PHP-clock `'Y-m-d H:i:s'` strings from `nowSql()`.

### 5.3 Domain envelope (PHP)

Every public domain method that can fail returns
`['Status' => 0, 'Error' => ''] + payload` (PascalCase payload keys), or `['Status' => 1,
'Error' => '…']` (bad request, validation, **and not found**), with `'Errors' => [key => message]`
for per-field validation, `'Stale' => true` for a stale save, `'Problems' => [..]` for a refused
share; or `['Status' => 3, 'Error' => '…']` (not authorized, used only where the row is already
known to be viewable by the caller, e.g. a park-mate trying to edit). A row the caller may not
view is always answered exactly as a missing row: `Status 1`, `Error 'Battle game not found.'`.

`$uid` is the session user, passed down by the controller; `0` means signed out.

### 5.4 Wire contract (JSON, `Controller_BattleGameAjax`)

- URL `index.php?Route=BattleGameAjax/<action>`, method POST, form-encoded fields, response
  `Content-Type: application/json` through a private `jsonOut()` that `exit`s.
- Bodies: `{status:0, …}` success; `{status:1, error, errors?, stale?, problems?}` bad request,
  validation or not found; `{status:3, error, csrf?:true}` not authorized or bad CSRF token;
  `{status:5, error:'Not logged in.'}` login required. Keys are lower snake_case.
- Structured bodies (`game`, later `doc`) are one form field holding a JSON string, length-capped
  **before** `json_decode` (copy `SurveyAjax::jsonField`): `game` ≤ `LIMITS['game_json_bytes']`.
- `CSRF_EXEMPT` (a `private const` list) holds exactly the read-only actions; every other action
  needs header `X-CSRF-Token` equal to the session token. A signed-out caller of a non-exempt
  action skips the CSRF check and gets `status:5` from `requireLogin()`. A unit test pins the list.
- Error-key format in `errors`: `core.<column>`, `<list>.<index>.<field>`,
  `<list>.<index>.params.<key>`, `<list>` (row cap), where `<index>` is the 0-based position in
  the posted array.

### 5.5 The game document (what `create` / `update` take and `get` returns)

Phase 11: `owner_type`, `owner_id`, `updated_by`, `owner_mundane_id` are protected columns: never in a document, never written by `update`.

```json
{
  "rev": 3,
  "core": { "title": "Capture the Flag", "summary": "…", "players_min": 4, "…": "every column in CORE_FIELDS" },
  "modes":        [ { "mode": "ditch", "fit": "designed", "rule_note": "", "respawn_seconds": 30 } ],
  "purposes":     [ "casual", "competitive" ],
  "tags":         [ "flag", "classic" ],
  "teams":        [ { "id": 301, "name": "Red", "color": "red", "side": "team", "size_mode": "even" },
                    { "key": "n1", "name": "Blue", "color": "blue" } ],
  "roles":        [ { "key": "n2", "name": "Captain", "team_id": "n1", "count_mode": "per_team", "count_value": 1 } ],
  "objectives":   [ { "id": 912, "type": "capture_flag", "role": "win", "team_id": null, "label": "",
                      "params": { "flags_per_team": 1, "captures_to_win": 3 } } ],
  "restrictions": [], "props": [], "variants": [], "credits": [], "objects": [], "zones": [], "staff": []
}
```

- Every child row carries either `id` (an existing row of **this** game) or `key` (a new row:
  `[a-z0-9_-]{1,12}`, unique within the document). A posted row with an `id` that is not a row of
  this game is a validation error, never an insert.
- A reference field (`team_id` on roles, objectives, restrictions, zones) is `null`, an existing
  team id of this game, or the `key` of a team in the same document.
- Row order in the array is the stored `sort` (0..n-1). `sort` is never posted.
- On save, rows with `id` are updated, rows with `key` inserted, existing rows missing from the
  document deleted, all in one transaction (spec §6.2). `modes`, `purposes` and `tags` are
  replaced wholesale.
- `update` responses carry `ids: {teams: {"n1": 302}, roles: {"n2": 77}, …}` (new keys to ids),
  the new `rev`, `updated_at`, and `layout_refs_cleared` (0 until phase 6).
- Derived and protected columns are never taken from the document: `total_min`, `total_max`,
  `anchored_props`, `visibility`, `scope_*`, `share_slug`, `owner_mundane_id`, `parent_id`,
  `root_id`, `*_count`, `status`, `hold_*`, `rev`, timestamps.
- **Stale check:** the client sends the `rev` it loaded; a save against a different `rev` is
  refused with `Stale => true` (§8, D4).

`get` returns the same document plus read-only extras (phase by phase):
`{id, rev, core, …lists, html: {flavor, description, setup, rules, win, reeve, safety, balance,
variants: {<variant_id>: html}}, summary_line, totals: {min, max}, owner: {id, persona},
visibility, scope_label, status, created_at, updated_at, can_edit, can_copy, can_save, saved,
can_moderate, share_url (only when can_edit), credit (phase 3), hold (phase 4)}`.
Markdown source (`*_md` in `core`, `description_md` in variants) is included only when
`can_edit`; everyone else gets `html` only.

### 5.6 The card (list and search rows)

Phase 11: a card's `owner` is `{id, persona, type, label}`; cards also carry `can_manage`; `is_mine` means personal owner.

`search` rows, the library page, and phase 8 suggestions all use one shape:

```json
{ "id": 17, "title": "Capture the Flag", "summary": "Capture the opposing flag",
  "summary_line": "8 to 20 players · 2 even teams · ditch / militia · …",
  "total_min": 8, "total_max": 20, "team_structure": "two_team",
  "modes": ["ditch", "militia"], "purposes": ["casual"], "tags": ["flag"],
  "duration_min": 20, "complexity": 2, "intensity": 3,
  "visibility": "park", "owner": { "id": 5, "persona": "Dex" },
  "updated_at": "2026-12-14 10:00:00", "copy_count": 0, "save_count": 0, "layout_count": 0,
  "is_mine": false, "url": "index.php?Route=BattleGame/game/17" }
```

Ranking adds `tier`, `score`, `why[]`, `note`. Phase 6 adds `site_rules[]` through
`BattleGame::decorateCards()` (a phase 2 method that returns its rows unchanged until then).
`summary_line` is computed in PHP by `BattleGameCatalog::summaryLine()` from the stored row and
its modes, teams and first win objective.

### 5.7 Authorization

Phase 11: the viewer carries `manage_park_ids`; rule 2 reads "the viewer manages the row" (`BattleGame::manages`); `canEdit` is manages, active, not read-only; `visibleWhere`'s default owner predicate is `ownerSql`; authority flows down only (D24).

- **ORK admin**: `Ork3::$Lib->authorization->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)`.
- **Officer of a park / kingdom**: `HasAuthority($uid, AUTH_PARK|AUTH_KINGDOM, $id, AUTH_CREATE)`
  (it walks park → kingdom and principality → parent, and refuses a penalty-boxed player).
  Constants are defined at the top of `system/lib/ork3/class.Authorization.php`.
- **Read-only player**: `ork_mundane.suspended = 1` or `penalty_box = 1`. They may read but not
  create, edit, copy, save, or share.
- **The viewer array.** `BattleGame::viewer(int $uid, ?string $slug = null): array`, computed once
  per instance and cached by `$uid`:

```php
[
  'uid'                 => 0,      // 0 = signed out
  'park_id'             => 0,      // ork_mundane.park_id
  'kingdom_id'          => 0,      // ork_mundane.kingdom_id
  'parent_kingdom_id'   => 0,      // ork_kingdom.parent_kingdom_id of kingdom_id
  'kingdom_match_ids'   => [],     // kingdom_id, parent_kingdom_id (if > 0), and every kingdom whose
                                   // parent_kingdom_id = kingdom_id (its principalities); ints > 0, unique
  'officer_park_ids'    => [],     // parks held directly with AUTH_CREATE (each confirmed by HasAuthority)
  'officer_kingdom_ids' => [],     // kingdoms held with AUTH_CREATE plus their principalities at any depth
                                   // (each confirmed by HasAuthority), built as Survey::manageableScopes does
  'officer_via_parent_kingdom_ids' => [], // the subset of the above reached only through a parent kingdom the
                                   // viewer holds (a strict descendant of a held kingdom); phase 4 review M3
  'is_admin'            => false,
  'read_only'           => false,  // suspended or penalty-boxed
  'via_slug'            => null,   // the slug presented on this request, or null
]
```

- **`canView(array $row, array $viewer): bool`** (pure, static) is
  `canViewRow($row, $viewer, $isOwner)` with `$isOwner = $viewer['uid'] > 0 &&
  (int) $row['owner_mundane_id'] === $viewer['uid']`. `canViewRow` applies, in order:
  1. `status !== 'active'` → `is_admin`.
  2. `$isOwner` → true.
  3. `via_slug` non-null, `share_slug` non-null and `hash_equals(share_slug, via_slug)` → true.
  4. `visibility === 'public'` → true.
  5. signed in, `visibility === 'kingdom'`, `scope_kingdom_id` in `kingdom_match_ids` → true.
  6. signed in, `visibility IN (park, kingdom)`, `scope_park_id > 0` and equal to `park_id` → true.
  7. signed in and `officerOfScope($row, $viewer)` → true.
  8. false.

  `officerOfScope`: `visibility === 'park'` → `scope_park_id` in `officer_park_ids` or
  `scope_kingdom_id` in `officer_kingdom_ids`; `visibility === 'kingdom'` → `scope_kingdom_id` in
  `officer_kingdom_ids`; otherwise false.
- **`visibleWhere(array $viewer, string $alias = 'g', bool $includeInactive = false, ?string $ownerSql = null): string`**
  (phase 2) is the same rules as one SQL boolean, rule for rule, with empty `IN` lists omitted.
  `$ownerSql` defaults to `"{$alias}.owner_mundane_id = {uid}"`; phase 5 passes its own owner
  predicate so field bases reuse the rule (spec §6.4). `$includeInactive` adds rule 1's admin
  branch; library lists pass false. An integration test asserts SQL and PHP agree for every
  fixture viewer and row.
- **`canEdit(row, viewer)`** (pure): owner, `status === 'active'`, not `read_only`.
- **`canModerate(uid, row)`** (phase 4): ORK admin, or `officerOfScope` for a park- or
  kingdom-visible row.
- Not-found and not-allowed look the same to anyone who cannot view the row (§5.3).

### 5.8 Escaping and rendering

- Every template echo: `htmlspecialchars((string) $x, ENT_QUOTES, 'UTF-8')`. Define once at the
  top of each template: `$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');`.
- JSON in a page: `json_encode($x, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)`.
- `page_title` is echoed unescaped and `ucwords`-ed by `default.theme` (line 29): the page
  controller sets it only through `setPageTitle(string $t)` which stores
  `htmlspecialchars($t, ENT_QUOTES, 'UTF-8')` and sets `$this->data['page_title_verbatim'] = true`
  (so a game title is not re-cased).
- Client rendering: `textContent` and `createElement` only. The one exception is server-rendered
  Markdown HTML, which the client passes through `DOMPurify.sanitize()` before `innerHTML`.
- **Markdown**: `BattleGame::renderMarkdown(?string $md): string`, Parsedown (`system/lib/Parsedown.php`,
  1.8.0) subclass with `setSafeMode(true)`, `setBreaksEnabled(true)`, `$safeLinksWhitelist =
  ['http://', 'https://', 'mailto:']`, every image replaced by its escaped alt text (override
  `inlineImage` as `Survey::renderMarkdown` does, but never allowing any source), and
  `rel="noopener nofollow ugc"` added to every link (override `inlineLink`, `inlineUrl` and
  `inlineUrlTag`: call the parent, then set `['element']['attributes']['rel']`).
- `noindex`: `$this->data['no_index'] = true` on every page except the library index and the
  page of a game that is `public` and `active` and opened by id (not by slug).

### 5.9 UI rules

Phase 11: DOMPurify 3.5.1 is vendored in `orkui/template/default/script/js/dompurify/` with SRI (D96), replacing the cdnjs tag on the battle game pages.

- No native `alert`, `confirm` or `prompt`. Use `orkConfirm({title, body, confirmLabel, danger})`
  (returns a Promise<boolean>) and `orkAlert(…)` from `orkui.js` (loaded on every page).
- Tooltips use `data-tip="…"` (the site-wide `[data-tip]` rule), never `title`.
- Dark mode: every colour comes from `--ork-*` variables (`style/tokens.css`, `orkui.css`), or has
  an `html[data-theme="dark"] .bgl-…` counterpart.
- Dates shown human-readable ("14 Dec 2026"), never raw `Y-m-d H:i:s`.
- Lengths shown in feet. Player counts are never shown as "0".
- Include page CSS and JS with `?v=<?= filemtime(__DIR__ . '/style/battlegame.css') ?>` as
  `Survey_build.tpl` does. Third-party JS (DOMPurify) loads from cdnjs at the exact pinned version
  and SRI hash `Survey_build.tpl` already uses:
  `https://cdnjs.cloudflare.com/ajax/libs/dompurify/3.1.6/purify.min.js`
  (integrity `sha512-jB0TkTBeQC9ZSkBqDhdmfTv1qdfbWpGE72yJ/01Srq6hEzZIz2xkz1e57p9ai7IeHMwEG7HpzG6NdptChif5Pg==`).
- 390 px wide viewport without horizontal overflow; both themes checked.

### 5.10 Kill switch

Phase 11: `BGL_ORG_GAMES` (undefined = on) gates org creates, copies, transfers and their UI, never reading or managing (D97); tests use `BGL_ORG_OFF=1`.

`BattleGame::enabled(): bool` returns `!defined('BGL_ENABLED') || (bool) constant('BGL_ENABLED')`.
Undefined means on. When off, every `BattleGame` page shows "The battle game library is not
available." and every `BattleGameAjax` action answers `{status:1, error:'Not available.'}`, and
the nav entry is hidden. Phase 1 adds `define('BGL_ENABLED', true);` with a comment to
`config.dist.php` only. Creative additions (phase 9) have their own flags on top of this.

### 5.11 Activity log

Phase 11: games write `transfer` (`player #12 -> park #34`) and an org create writes `for park #N` (D100).

`ork_battlegame_activity` records sharing and moderation events only, never content edits.
`action` values: `create`, `copy`, `delete`, `visibility`, `link_on`, `link_off`, `link_regen`,
`unshare`, `release`, `remove`, `restore` (phase 5 writes the same actions with `subject_type =
'field'`, where `copy` means a clone, and adds `transfer`; `action` is `VARCHAR(16)`). `detail` is plain text ≤ 300 characters (`"private -> park"`, the moderator's
reason). Writing an activity row is part of the same transaction as the change it records.
Helper: `private function logActivity(string $subjectType, int $subjectId, int $uid, string $action, ?string $detail): bool`.

### 5.12 Seams later phases fill (phases 1 to 4 leave them in place, doing nothing)

Phase 11 signatures: `BattleGame::ownerRef`, `manages`, `isPersonalOwner`, `holdAllowedFor`, `visibilityOptions`, `orgGamesEnabled`; instance `ownerSql`, `personalOwnerSql`, `orgOwnerSql`, `ownersFor`, `shareOptions`, `transfer($id, $uid, $type, $ownerId)`; `create($uid, $doc, $ownerType = 'player', $ownerId = 0)`; `copy` takes `owner_type` / `owner_id` in its options.

| Seam | Defined in | Behaviour until filled | Filled by |
|---|---|---|---|
| `BattleGame::layoutRefsCleared(int $gameId, array $gone): int`, `$gone = ['team' => int[], 'objective' => int[], 'zone' => int[]]` (ids of child rows this save deleted) | phase 1, called inside `update()`'s transaction after child deletions; a negative return aborts the save | returns 0 | phase 6 makes it `return (new BattleGameLayout())->onGameRowsDeleted($gameId, $gone);` |
| `BattleGame::copyLayouts(int $fromId, int $toId, array $maps): bool`, `$maps = ['team' => [old => new], 'objective' => [...], 'zone' => [...]]` | phase 3, called inside `copy()`'s transaction; false rolls the copy back | returns true | phase 6 makes it call `BattleGameLayout::copyForGame($fromId, $toId, $maps)` |
| `BattleGame::decorateCards(array $rows): array` | phase 2, applied to every card list | returns `$rows` | phase 6 (site-rule badges) |
| `BattleGame::visibleWhere(…, ?string $ownerSql)` and `canViewRow(…, bool $isOwner)` | phases 1 and 2 | — | phase 5 reuses them for fields |
| `subject` parameter on `unshare` / `release` / `remove` / `restore` | phase 4 | `'field'` answers `{status:1, error:'Not available.'}` | phase 5 |
| `BattleGameSuggest` (`tier`, `teamArithmetic`, `stretchMargin`, `rank`) | phase 2, pure, used by the library's "For N players" sort | — | phase 8 extends `rank` (recency, park boosts, time), keeping phase 2's tests green |
| Template slots: `bgl_slot()` and `BattleGameFeatures` | **owned by phase 9** (its Task 0 creates the function, the class and every slot call in core templates). Phases 1 to 4 add no slot calls and no placeholder function | — | phase 9 |
| Client slots: `window.BglSlots` | **owned by phase 8** (the suggestions panel); phase 9 defines it only if phase 8 is not built | — | phases 8, 9 |
| Empty `<div class="bgl-layouts" id="bgl-layouts"></div>` on the game page, below variants | phase 1 | renders nothing | phase 6 |

**Transactions across classes.** The DB helpers are *not* depth-counted (Survey's are not
either), and a raw nested `START TRANSACTION` in MariaDB silently commits the outer one. Rule:
a method that is called inside another class's transaction (every seam above, phase 6's
`onGameRowsDeleted` / `copyForGame` / `onGameSuitabilityChanged` / `recomputeForField`) never
issues `START TRANSACTION`, `COMMIT` or `ROLLBACK`; it runs its statements through its own
`exec()` and reports failure by its return value (`false`, or `-1` for a count), and the caller
then does `return $this->abort(...)`. Each such method's docblock says "Runs inside the
caller's transaction."

**Signatures later phases call (settled here).**

```php
// BattleGame (phase 1 unless noted)
public function viewer(int $uid, ?string $slug = null): array;              // §5.7 shape; phases 5+ may read any subset
public static function canView(array $row, array $viewer): bool;            // §5.7; row needs owner_mundane_id, visibility,
                                                                            // scope_park_id, scope_kingdom_id, share_slug, status
public static function canViewRow(array $row, array $viewer, bool $isOwner): bool;
public static function officerOfScope(array $row, array $viewer): bool;
public static function canEdit(array $row, array $viewer): bool;
public function getRow(int $gameId): ?array;                                // raw ork_battlegame row or null, no visibility check
public function get(int $gameId, int $uid, ?string $slug = null): array;    // §5.5
public function visibleWhere(array $viewer, string $alias = 'g', bool $includeInactive = false, ?string $ownerSql = null): string; // phase 2
public function search(array $viewer, array $filters, int $offset = 0, int $limit = 25): array; // phase 2: Status, Rows (cards), Total, UnsetCount
public function canModerate(int $uid, array $row): bool;                    // phase 4
public static function enabled(): bool;                                     // §5.10
```

### 5.13 Shared test fixture

Phase 11: `orgGame`, `completeOrgGame` and `legacyGame` helpers; `game()` defaults `owner_type` / `owner_id` (D95).

`tests/Support/BattleGameFixture.php`, trait `BattleGameFixture` (phase 1 creates it; later
phases add methods, never change existing ones; `tests/bootstrap.php` gains its `require_once`).
It is self-contained (its own PDO, copied from `SurveyOrgFixture`), and every name it creates
contains `BGLTEST` so teardown can find strays.

```php
private function setUpBattleGameFixture(): void;     // PDO connect; markTestSkipped when ork3_test_db_available() is false
private function tearDownBattleGameFixture(): void;  // deletes every row it made: game child tables, activity, saves (phase 3),
                                                     // then games, then authorization, mundane, park, kingdom rows
private function kingdom(string $suffix, int $parentId = 0): int;
private function park(int $kingdomId, string $suffix): int;
private function player(string $suffix, int $parkId, int $kingdomId, array $set = []): int;   // $set e.g. ['suspended' => 1]
private function officer(int $mundaneId, string $type, int $scopeId, string $role = AUTH_CREATE): void; // type 'park'|'kingdom'|'admin'
private function game(int $ownerUid, array $core = [], array $sqlSet = []): int;  // inserts ork_battlegame directly: title 'BGLTEST <n>',
                                                     // visibility private, status active; $core = column => value; $sqlSet raw overrides
private function child(string $list, int $gameId, array $row): int;   // inserts one CHILD_LISTS row; returns its id
private function gameRow(int $gameId): array;        // SELECT * FROM ork_battlegame
private function scalar(string $sql);
private function trackGame(int $gameId): void;       // for games a test created through the domain class
```

A phase 5+ fixture (`BattleGameFieldFixture`) should `use BattleGameFixture` for org rows rather
than copy them. Only one trait in a test class may define `kingdom()`/`park()`/…: do not `use`
`SurveyOrgFixture` and `BattleGameFixture` together.

### 5.14 Pinned tests later phases extend

- `tests/Unit/BattleGamePureTest.php` (phase 1): pins `Controller_BattleGameAjax::CSRF_EXEMPT`
  through `ReflectionClass::getConstant` (as `SurveyPureTest` does). A phase that adds a
  read-only action adds it to the constant and to this test's expected list in the same commit.
- `tests/Unit/BattleGameCatalogTest.php` (phase 1): key widths, label presence, `CORE_FIELDS`
  enum references resolve. A phase that adds constants adds their width checks here.

### 5.15 Removing an addition (cut checklist)

Cutting a creative addition (CA-nn) is deleting files and delimited blocks, never editing logic. In order:

1. Delete the addition's own files: its `class.BattleGame<Name>.php` and `...Slots.php`, template, scripts, stylesheet and its tests
   (the list is `ADDITIONS[<name>]['files']` in `tests/Unit/BattleGameFeaturesCutTest.php`).
2. Delete its `// ---- CA-nn ... ---- end CA-nn ----` blocks in the four shared files (`class.BattleGameFeatures.php`,
   `controller.BattleGameX.php`, `controller.BattleGameXAjax.php`, `model.BattleGameX.php`): the `ROUTES` / `ACTIONS` / `CSRF_EXEMPT`
   lines, the methods and the model delegates, and (CA-07 only) its block in `BattleGameFeatures::hooks()`. The core's one seam to it is the guarded `play_undone` line in `class.BattleGamePlay.php`; it is harmless to leave (it calls nothing once the hook list is empty).
3. Delete its entry from `ADDITIONS` in `tests/Unit/BattleGameFeaturesCutTest.php` (the manifest), and its row from `FLAGS` in
   `BattleGameFeatures`. Keep or delete its `BGL_CA_*` line in `config.dist.php`, `config.dev.php` and `config.test.php` (an unread constant is harmless; delete it to keep config honest).
4. If it has a migration (CA-02, 05, 06, 07, 09): delete `db-migrations/2026-12-15<letter>-battle-game-ca-*.sql` and its line in
   `tools/ork-db/manifests/migration-classification.json5`. A database that already ran it keeps the (now unused) tables; drop them with the DROP block at the end of the migration file when the data is not wanted.
5. Run: `php -l` on the shared files, `phpunit --filter 'BattleGame' tests/Unit` and `tests/Integration` (also with `BGL_CA_OFF=1`), `npm run test:js`.
   `testAnAdditionCanBeCut` proves nothing outside the addition names it; `BattleGameFeaturesRealControllerSmokeTest` proves the rest still boots.
6. Dependencies between additions are one-way and by route presence only: the plan page links to the card only when `ROUTES['card']` exists and the card flag is on (`cardLinks()`), so cutting CA-01 leaves no dead link.

## 6. The game rules that every phase shares

- Draft = any saved game (only a title is required). Share = visibility above private or a link
  on. The share check (`BattleGame::shareProblems(array $doc): array`, phase 2) requires: title;
  summary (the objective line); at least one mode; `players_min`; `team_structure` not unset;
  `lives_mode` not unset; `respawn_trigger` not unset; at least one objective. Each problem is
  `{field: 'core.summary', message: 'Add the objective in one line.'}`.
- `ProfanityFilter` (`(new ProfanityFilter())->firstMatch($text)`, message
  `ProfanityFilter::ERROR_MESSAGE`) runs on shared short text: core `title`, `aliases`, `summary`,
  `origin_text`, `tie_breaker`, `out_term`, `alive_call`; every tag; team, role, object and zone
  names; objective labels; prop labels; variant titles; credit `person_name`, `person_title`,
  `group_text`. It runs when visibility is raised, when a link is switched on, and on every
  `update` of a game that is shared. Never on Markdown.
- Limits (`BattleGameCatalog::LIMITS`): 300 active games per owner; 30 creates plus copies per
  rolling 24 hours per owner (counted from `created_at`, any status); row caps per list in
  `CHILD_LISTS`; text caps per field in `CORE_FIELDS` / `CHILD_LISTS`; 20,000 characters per
  Markdown field, 5,000 per variant; the posted `game` JSON at most 512 KB.
- `total_min` / `total_max` are derived on every save by `BattleGameCatalog::deriveTotals()`
  (phase 1 plan, Task 2). `anchored_props` is derived from props (`1` if any prop is anchored,
  `0` if there are props and none is, `NULL` with no props).
- Soft delete: `status = 'deleted'`. Rows are never physically deleted by the app.

## 7. BattleGameCatalog: the shared vocabulary (copy verbatim)

File `system/lib/ork3/class.BattleGameCatalog.php`. Phase 1 creates it with **exactly these
constants** (plus the methods its plan specifies). Every key fits its column (a unit test
checks `strlen(key) <= COLUMN_WIDTHS[...]`). Labels are sentence case. Keys are never renamed
once phase 1 ships; later phases may only add keys (and must add a test). `'unset'` is not a
catalogue key: it is accepted, as "the write-up does not say", by every enum field whose
`CORE_FIELDS` entry says so.

**Who adds which constant.** A constant is added by exactly one phase; a later phase that
needs a different shape adds a new constant rather than redefining one (PHP fatals on a
duplicate constant). New `LIMITS` keys are appended to the one array; a key already present is
never repeated.

| Constant | Owner phase | Shape |
|---|---|---|
| everything in the block below, including `TEAM_COLORS` | 1 | as written |
| `LIMITS['suggest_stretch_pct']`, `['suggest_stretch_min']` | 2 (listed below) | int |
| `CELL_FT`, `MAP_SHAPES_AREA`, `FIELD_ELEMENT_TYPES`, `SITE_RULES`, `mapCatalog()`, map `LIMITS` keys (`map_doc_bytes`, `map_depth`, `grid_min`, …) | 5 | as the phase 5 plan writes them: `FIELD_ELEMENT_TYPES` = layer => type => `[label, shapes[]]`; `SITE_RULES` = key => `[label, level, value]` |
| `LAYOUT_ELEMENT_TYPES`, `OBJECTIVE_MARKER`, `ZONE_LAYOUT_TYPE`, layout `LIMITS` keys (`layouts_per_game`, `warn_*`, …) | 6 | as the phase 6 plan writes them (type => `[label, shapes[], refs[]]`, refs from `team|objective|zone|seq`) |
| `CASTER_CLASS_NAMES`, `LIMITS['suggest_recent_days']`, `['suggest_recent_mild_days']`, `['suggest_candidates']` | 8 | as the phase 8 plan writes them |

`TEAM_COLORS` is phase 1's (the team form needs it): key => `['label', 'light', 'dark', 'shape']`
with keys `red, blue, green, yellow, orange, sky, purple, black`. Map code reads
`TEAM_COLORS[$key]['light']` / `['dark']` / `['shape']`; it never redefines the constant.

```php
<?php

/**
 * BattleGameCatalog — the battle game library's single vocabulary (spec §6.3).
 *
 * Pure: no DB, no globals. The form, the filters, validation and the read view
 * all read these constants, so they cannot disagree. Keys follow the research
 * reference's revised taxonomy (§9); objective parameters are the spec's own.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3, so the
 * constructor must stay public/default even though every method is static.
 */
final class BattleGameCatalog
{
    /** "The write-up does not say." Never a catalogue key. */
    public const UNSET = 'unset';

    // ----- Modes (ork_battlegame_mode) -------------------------------------
    public const MODES = [
        'ditch'               => 'Ditch',
        'militia'             => 'Militia',
        'full_class_no_magic' => 'Full class, no magic',
        'full_class'          => 'Full class',
        'scenario'            => 'Scenario',
        'team_quest'          => 'Team quest',
        'adventure_quest'     => 'Adventure quest',
        'sandbox_roleplay'    => 'Sandbox roleplay',
        'tournament_duel'     => 'Duels and tournaments',
        'sport_league'        => 'Sport or league',
        'other'               => 'Other',
    ];
    /** What the form's "All" button ticks (the taxonomy's `all`, never stored). */
    public const MODE_ALL = ['ditch', 'militia', 'full_class_no_magic', 'full_class'];
    /** Filter groups derived from modes, never stored. */
    public const MODE_GROUPS = [
        'classless'          => ['label' => 'No classes (Ditch or Militia)', 'modes' => ['ditch', 'militia']],
        'classes_no_casters' => ['label' => 'Classes, no casters',           'modes' => ['full_class_no_magic']],
        'full_magic'         => ['label' => 'Full magic',                    'modes' => ['full_class', 'scenario', 'team_quest', 'adventure_quest']],
    ];
    public const MODE_FITS = ['designed' => 'Designed for', 'works' => 'Also works as'];
    /** Switches a mode implies (spec §12.1). See applyModeDefaults() for the merge rule. */
    public const MODE_DEFAULTS = [
        'ditch'               => ['magic' => 'none', 'projectiles' => 'none', 'spell_balls' => 'none', 'siege' => 'none',
                                  'armor' => 'none', 'shields' => 'unbreakable', 'classes_mode' => 'none'],
        'militia'             => ['magic' => 'none', 'spell_balls' => 'none', 'classes_mode' => 'none', 'projectiles' => 'allowed'],
        'full_class_no_magic' => ['magic' => 'none', 'spell_balls' => 'none'],
        'full_class'          => ['magic' => 'allowed', 'spell_balls' => 'allowed'],
    ];

    // ----- Identity ---------------------------------------------------------
    public const PURPOSES = [
        'practice' => 'Practice', 'teaching_drill' => 'Teaching drill', 'warm_up' => 'Warm-up',
        'casual' => 'Casual', 'competitive' => 'Competitive', 'league' => 'League',
        'tournament' => 'Tournament', 'quest' => 'Quest', 'war_event' => 'War or event',
        'campaign_meta' => 'Campaign', 'novelty' => 'Novelty', 'filler' => 'Filler',
    ];
    public const ORIGIN_KINDS = [
        'amtgard_standard' => 'Amtgard standard', 'person' => 'A person', 'park' => 'A park',
        'kingdom' => 'A kingdom', 'other_larp' => 'Another LARP', 'media' => 'A film, book or sport',
        'internet_unknown' => 'The internet', 'original' => 'My own design', 'unknown' => 'Unknown',
    ];
    public const RULES_VERSIONS = [
        'v6' => 'Rules of Play 6', 'v7' => 'Rules of Play 7', 'v8' => 'Rules of Play 8',
        'v8_6' => 'Rules of Play 8.6', 'v9_playtest' => 'V9 playtest', 'system_agnostic' => 'Any rules version',
    ];

    // ----- Players and teams -----------------------------------------------
    public const COUNT_BASIS = ['total' => 'In total', 'per_team' => 'Per team', 'per_role' => 'Per role'];
    public const TEAM_STRUCTURES = [
        'free_for_all' => 'Free for all', 'two_team' => 'Two teams', 'multi_team' => 'Three or more teams',
        'many_small_teams' => 'Many small teams', 'asymmetric_attack_defense' => 'Attack and defend',
        'vip' => 'Protect the VIP', 'predator_prey' => 'Predator and prey', 'pve_roles' => 'Players against NPCs',
        'dynamic_switching' => 'Switching sides', 'cooperative' => 'Cooperative',
    ];
    public const TEAM_FORMATIONS = [
        'reeve_balanced' => 'Reeve balances the teams', 'squads_balanced' => 'Balanced squads',
        'quick_assignment' => 'Quick assignment', 'captains_traditional' => 'Captains pick (traditional)',
        'captains_backwards' => 'Captains pick (backwards)', 'captains_to_and_fro' => 'Captains pick (to and fro)',
        'cup_of_unbalancing' => 'Cup of Unbalancing', 'zack_morris' => 'One splits, the other chooses',
        'fixed_by_scenario' => 'Set by the scenario', 'by_company' => 'By company or household', 'random' => 'Random',
    ];
    public const TEAM_SWITCHING = [
        'none' => 'No switching', 'on_death_to_killer' => "Join your killer's side",
        'on_code_word' => 'Switch on a code word', 'winner_first_dead' => "Winners' first dead switch sides",
        'converted_on_death' => 'Converted on death', 'winner_vip_swaps' => 'Winning VIP changes sides',
    ];
    public const ROLE_ROTATION = [
        'none' => 'No rotation', 'per_round' => 'Each round', 'per_timed_period' => 'Each timed period',
        'on_score' => 'When a side scores',
    ];
    public const TEAM_SIDES = ['team' => 'Team', 'attackers' => 'Attackers', 'defenders' => 'Defenders', 'npc' => 'NPCs', 'neutral' => 'Neutral'];
    public const TEAM_SIZE_MODES = ['even' => 'Even split', 'fixed' => 'Fixed size', 'ratio' => 'Ratio', 'remainder' => 'Everyone else'];
    public const ROLE_FILLED_BY = ['player' => 'A player', 'reeve' => 'A reeve', 'npc_volunteer' => 'An NPC volunteer', 'non_combatant' => 'A non-combatant'];
    public const ROLE_COUNT_MODES = ['per_team' => 'Per team', 'total' => 'In total', 'per_n_players' => 'One per N players'];
    /** Eight colour-blind-separable team colours (Okabe-Ito based), each with a shape so colour is never the only signal. */
    public const TEAM_COLORS = [
        'red'    => ['label' => 'Red',    'light' => '#D55E00', 'dark' => '#FF8A4C', 'shape' => 'circle'],
        'blue'   => ['label' => 'Blue',   'light' => '#0072B2', 'dark' => '#56A8E0', 'shape' => 'square'],
        'green'  => ['label' => 'Green',  'light' => '#009E73', 'dark' => '#3CCB9E', 'shape' => 'triangle'],
        'yellow' => ['label' => 'Yellow', 'light' => '#B89B00', 'dark' => '#F0E442', 'shape' => 'diamond'],
        'orange' => ['label' => 'Orange', 'light' => '#E69F00', 'dark' => '#FFBF40', 'shape' => 'pentagon'],
        'sky'    => ['label' => 'Sky',    'light' => '#3A9AD9', 'dark' => '#8CCBF2', 'shape' => 'hexagon'],
        'purple' => ['label' => 'Purple', 'light' => '#CC79A7', 'dark' => '#E6A8CC', 'shape' => 'star'],
        'black'  => ['label' => 'Black',  'light' => '#222222', 'dark' => '#DDDDDD', 'shape' => 'cross'],
    ];

    // ----- Winning and time -------------------------------------------------
    public const WIN_METRICS = [
        'points' => 'First to a score', 'points_time_limit' => 'Most points at the time limit',
        'hold_time' => 'Longest hold', 'defense_time' => 'Longest defense', 'kills' => 'Most kills',
        'survivors' => 'Most survivors', 'last_standing' => 'Last one standing', 'distance' => 'Farthest distance',
        'tokens' => 'Most tokens', 'objectives_completed' => 'Most objectives completed', 'none' => 'No winner',
    ];
    /** Metrics that show the target and margin fields (spec §8.3). */
    public const WIN_TARGET_METRICS = ['points', 'points_time_limit', 'kills', 'tokens'];
    public const ROUND_STRUCTURES = [
        'single_continuous' => 'One continuous game', 'rounds_until_elimination' => 'Rounds until a side is out',
        'timed_rounds' => 'Timed rounds', 'halves' => 'Halves', 'role_rotation' => 'Rounds that rotate roles',
        'best_of_n' => 'Best of N', 'repeat_as_necessary' => 'Repeat as needed', 'campaign' => 'Campaign',
    ];
    public const ROUND_RESETS = [
        'none' => 'No reset', 'positions_reset_only' => 'Positions reset (not a Refresh)',
        'positions_and_refresh' => 'Positions reset with a Refresh', 'full_reset' => 'Full reset',
        'hold_called' => 'A reeve calls a Hold',
    ];
    public const SETUP_EFFORT = ['none' => 'None', 'minimal' => 'Minimal', 'moderate' => 'Moderate', 'heavy' => 'Heavy'];

    // ----- Lives, respawn, refresh -----------------------------------------
    public const LIVES_MODES = [
        'unlimited' => 'Unlimited', 'single' => 'One life', 'single_per_round' => 'One life a round',
        'fixed_per_player' => 'A fixed number each', 'team_pool' => 'Team life pool', 'role_specific' => 'Depends on role',
        'per_class_cycle' => 'Lives per class (EPIC)', 'as_desired' => 'As desired', 'custom' => 'Custom',
    ];
    public const RESPAWN_TRIGGERS = [
        'instant' => 'Instant', 'count' => 'After a count', 'count_by_hit_severity' => 'Count depends on the hit',
        'next_round' => 'Next round', 'on_reset' => 'On a reset', 'group_size' => 'When enough dead gather',
        'timed_wave' => 'In timed waves', 'killer_killed' => 'When your killer dies', 'leader_event' => "On a leader's call",
        'objective_event' => 'On an objective', 'prison_rescue' => 'When rescued from jail', 'none' => 'No respawn',
    ];
    public const RESPAWN_LOCATIONS = [
        'base' => 'At base', 'respawn_zone' => 'At a respawn zone', 'where_died' => 'Where you died',
        'behind_goal' => 'Behind your goal', 'on_vip' => 'At the VIP', 'nirvana_then_base' => 'Nirvana, then base',
        'jail' => 'From jail', 'start_line' => 'At the start line',
    ];
    public const RESPAWN_STARTS = ['at_death' => 'At death', 'on_arrival_at_nirvana' => 'On reaching Nirvana', 'after_last_party_death' => "After the party's last death"];
    public const DEAD_ZONES = ['nirvana' => 'Nirvana', 'dead_zone' => 'A dead zone', 'in_place' => 'Stay where you fell', 'jail' => 'Jail', 'separate_area_in_base' => 'An area in base'];
    public const REFRESH_TRIGGERS = [
        'none' => 'No Refresh', 'optional' => 'Optional', 'standard_rules' => 'Standard Refresh rules',
        'reeve_discretion' => "The reeve's call", 'interval_minutes' => 'Every N minutes', 'half_time' => 'At half time',
        'per_point_scored' => 'After each point', 'every_n_points' => 'Every N points',
        'catch_up_losing_team' => 'The losing team catches up', 'per_role_change' => 'On each role change',
        'count_interval' => 'After every N count', 'on_special_event' => 'On a special event', 'vouchers' => 'Vouchers',
    ];
    /** Triggers that show refresh_value, and what the number means. */
    public const REFRESH_VALUE_UNITS = ['interval_minutes' => 'minutes', 'every_n_points' => 'points', 'count_interval' => 'count'];
    public const REFRESH_SCOPES = ['all' => 'Everyone', 'scoring_team' => 'The scoring team', 'losing_team' => 'The losing team', 'per_team_threshold' => 'Each team at its threshold'];
    public const HEALING = [
        'rules_default' => 'Rules default', 'none' => 'No healing', 'ground_weapon_count' => 'Ground your weapon for a count',
        'healer_corridor' => 'Healer corridor', 'class_only' => 'Class abilities only', 'custom' => 'Custom',
    ];

    // ----- Suitability (spec §12.1) ----------------------------------------
    public const CLASSES_MODES = [
        'none' => 'No classes', 'all' => 'All classes', 'restricted' => 'Some classes',
        'forced_single' => 'Everyone plays one class', 'per_role' => 'Depends on role', 'monster_allowed' => 'Monster classes allowed',
    ];
    public const TRISTATE = ['required' => 'Required', 'allowed' => 'Optional', 'none' => 'Not used'];
    /** Merge order for mode defaults: the most permissive value wins. */
    public const TRISTATE_ORDER = ['none' => 0, 'allowed' => 1, 'required' => 2];
    public const TRISTATE_FIELDS = [
        'magic' => 'Spellcasting', 'projectiles' => 'Archery and thrown weapons', 'spell_balls' => 'Thrown magic balls',
        'siege' => 'Siege weapons', 'monsters' => 'Monsters', 'magic_items' => 'Magic items',
    ];
    public const ARMOR = ['rules_default' => 'Rules default', 'none' => 'No armor', 'capped' => 'Capped'];
    public const SHIELDS = ['rules_default' => 'Rules default', 'breakable' => 'Breakable', 'unbreakable' => 'Unbreakable', 'banned' => 'No shields'];
    public const WEAPON_RULES = [
        'any' => 'Any', 'any_melee' => 'Any melee', 'single_short' => 'Single short', 'short_only' => 'Short weapons only',
        'fixed_loadout' => 'A fixed loadout', 'positional_loadout' => 'Loadout by position', 'improvised' => 'Improvised items',
    ];

    // ----- Feel and field ---------------------------------------------------
    public const BATTLE_CATEGORIES = [
        'open_field' => 'Open field', 'woods' => 'Woods', 'bridge_pass' => 'Bridge or pass',
        'castle_structure' => 'Castle or structure', 'water_feature' => 'Water feature', 'sport_pitch' => 'Sport pitch',
        'indoor' => 'Indoor', 'mixed' => 'Mixed',
    ];
    public const ROLEPLAY = ['none' => 'None', 'light' => 'Light', 'expected' => 'Expected', 'heavy' => 'Heavy'];
    public const AUDIENCES = [
        'newcomer' => 'Newcomers', 'youth' => 'Youth', 'all_ages' => 'All ages', 'veteran' => 'Veterans',
        'competitive' => 'Competitive players', 'teaching' => 'Teaching',
    ];

    // ----- Objectives -------------------------------------------------------
    public const OBJECTIVE_ROLES = ['win' => 'Wins the game', 'secondary' => 'Secondary', 'bonus' => 'Bonus', 'end' => 'Ends the game'];
    /**
     * type => [label, map (default layout marker, spec §7.6), summary [param, text, min] or null,
     *          params: key => [type int|bool|text|enum, label, min/max or max length or options, default]].
     * Parameter rules: see validateObjective().
     */
    public const OBJECTIVE_TYPES = [
        'elimination' => ['label' => 'Eliminate the other side', 'map' => 'objective', 'summary' => null, 'params' => [
            'scope' => ['type' => 'enum', 'label' => 'Who must be eliminated', 'options' => ['team' => 'The other team', 'all_others' => 'Everyone else'], 'default' => 'team'],
        ]],
        'last_player_standing' => ['label' => 'Last player standing', 'map' => 'objective', 'summary' => null, 'params' => []],
        'kill_count' => ['label' => 'Kill count', 'map' => 'objective', 'summary' => ['target', '({n} kills)', 1], 'params' => [
            'target'         => ['type' => 'int', 'label' => 'Kills to win', 'min' => 1, 'max' => 9999, 'default' => null],
            'points_by_role' => ['type' => 'bool', 'label' => "Score by each role's point value", 'default' => false],
        ]],
        'vip_assassination' => ['label' => 'Kill the VIP', 'map' => 'objective', 'summary' => null, 'params' => [
            'vip_role'  => ['type' => 'text', 'label' => 'The VIP role', 'max' => 60, 'default' => 'Captain'],
            'ends_when' => ['type' => 'enum', 'label' => 'The game ends when', 'options' => ['vip_out_of_lives' => 'The VIP runs out of lives', 'vip_killed_once' => 'The VIP is killed once'], 'default' => 'vip_out_of_lives'],
        ]],
        'capture_flag' => ['label' => 'Capture the flag', 'map' => 'flag', 'summary' => ['captures_to_win', '({n} to win)', 1], 'params' => [
            'flags_per_team'  => ['type' => 'int', 'label' => 'Flags per team', 'min' => 1, 'max' => 10, 'default' => 1],
            'captures_to_win' => ['type' => 'int', 'label' => 'Captures to win', 'min' => 1, 'max' => 50, 'default' => null],
            'own_flag_home'   => ['type' => 'bool', 'label' => 'Your own flag must be home to score', 'default' => true],
            'carrier_rule'    => ['type' => 'text', 'label' => 'Carrier rule', 'max' => 120, 'default' => ''],
        ]],
        'plant_deliver' => ['label' => 'Plant or deliver an object', 'map' => 'objective', 'summary' => ['deliveries_to_win', '({n} to win)', 2], 'params' => [
            'object'            => ['type' => 'text', 'label' => 'Object', 'max' => 60, 'default' => ''],
            'deliveries_to_win' => ['type' => 'int', 'label' => 'Deliveries to win', 'min' => 1, 'max' => 50, 'default' => 1],
            'hold_seconds'      => ['type' => 'int', 'label' => 'Hold for (seconds)', 'min' => 0, 'max' => 600, 'default' => null],
        ]],
        'payload_distance' => ['label' => 'Move the payload', 'map' => 'objective', 'summary' => null, 'params' => [
            'object'  => ['type' => 'text', 'label' => 'Payload', 'max' => 60, 'default' => ''],
            'measure' => ['type' => 'enum', 'label' => 'Won by', 'options' => ['furthest' => 'Moving it farthest', 'reach_line' => 'Reaching the line'], 'default' => 'furthest'],
        ]],
        'strike_target' => ['label' => 'Strike a target', 'map' => 'objective', 'summary' => ['strikes_to_win', '({n} to win)', 1], 'params' => [
            'target'         => ['type' => 'text', 'label' => 'Target', 'max' => 60, 'default' => 'bell'],
            'strikes_to_win' => ['type' => 'int', 'label' => 'Strikes to win', 'min' => 1, 'max' => 50, 'default' => null],
            'striker_rule'   => ['type' => 'text', 'label' => 'Who or what may strike it', 'max' => 120, 'default' => ''],
        ]],
        'control_points' => ['label' => 'Control points', 'map' => 'capture_point', 'summary' => ['points', '({n} points)', 1], 'params' => [
            'points'                     => ['type' => 'int', 'label' => 'Number of points', 'min' => 1, 'max' => 12, 'default' => null],
            'capture_by'                 => ['type' => 'text', 'label' => 'How a point is captured (chant or count)', 'max' => 120, 'default' => ''],
            'all_held_countdown_seconds' => ['type' => 'int', 'label' => 'Countdown when all are held (seconds)', 'min' => 1, 'max' => 600, 'default' => null],
            'scoring'                    => ['type' => 'enum', 'label' => 'Scoring', 'options' => ['hold_all' => 'Hold them all', 'ticks' => 'Points over time', 'most_at_end' => 'Most held at the end'], 'default' => 'ticks'],
        ]],
        'timed_hold' => ['label' => 'Hold a zone for time', 'map' => 'capture_point', 'summary' => ['zones', '({n} zones)', 2], 'params' => [
            'zones'                => ['type' => 'int', 'label' => 'Zones', 'min' => 1, 'max' => 12, 'default' => 1],
            'credit_after_seconds' => ['type' => 'int', 'label' => 'Credit after (seconds)', 'min' => 0, 'max' => 600, 'default' => null],
            'scoring'              => ['type' => 'enum', 'label' => 'Scoring', 'options' => ['most_total_time' => 'Most total time', 'points_per_interval' => 'Points per interval', 'continuous_hold' => 'One continuous hold'], 'default' => 'most_total_time'],
            'interval_seconds'     => ['type' => 'int', 'label' => 'Interval (seconds)', 'min' => 1, 'max' => 600, 'default' => null],
        ]],
        'defend_structure' => ['label' => 'Defend a structure', 'map' => 'objective', 'summary' => null, 'params' => [
            'scoring' => ['type' => 'enum', 'label' => 'Scoring', 'options' => ['longest_defense' => 'Longest defense wins', 'survive_clock' => 'Survive the clock'], 'default' => 'longest_defense'],
            'minutes' => ['type' => 'int', 'label' => 'Minutes', 'min' => 1, 'max' => 600, 'default' => null],
        ]],
        'collect_tokens' => ['label' => 'Collect tokens', 'map' => 'objective', 'summary' => null, 'params' => [
            'token' => ['type' => 'text', 'label' => 'Token', 'max' => 60, 'default' => ''],
            'count' => ['type' => 'int', 'label' => 'How many', 'min' => 1, 'max' => 500, 'default' => null],
        ]],
        'capture_players_jail' => ['label' => 'Capture players (jail)', 'map' => 'objective', 'summary' => null, 'params' => [
            'rescue_rule' => ['type' => 'text', 'label' => 'How prisoners are rescued', 'max' => 120, 'default' => ''],
        ]],
        'ball_sport' => ['label' => 'Ball sport', 'map' => 'objective', 'summary' => ['points_to_win', '(first to {n})', 1], 'params' => [
            'score_by'      => ['type' => 'text', 'label' => 'How you score', 'max' => 120, 'default' => ''],
            'points_to_win' => ['type' => 'int', 'label' => 'Points to win', 'min' => 1, 'max' => 999, 'default' => null],
            'win_margin'    => ['type' => 'int', 'label' => 'Win by', 'min' => 1, 'max' => 10, 'default' => null],
        ]],
        'escape_extraction' => ['label' => 'Escape or extract', 'map' => 'objective', 'summary' => null, 'params' => [
            'who'   => ['type' => 'text', 'label' => 'Who or what gets out', 'max' => 60, 'default' => ''],
            'count' => ['type' => 'int', 'label' => 'How many', 'min' => 1, 'max' => 200, 'default' => null],
        ]],
        'crossing_survival' => ['label' => 'Cross and survive', 'map' => 'objective', 'summary' => null, 'params' => [
            'crossings' => ['type' => 'int', 'label' => 'Crossings', 'min' => 1, 'max' => 50, 'default' => null],
        ]],
        'pve_rescue' => ['label' => 'Rescue (players against NPCs)', 'map' => 'objective', 'summary' => null, 'params' => [
            'rescue' => ['type' => 'text', 'label' => 'Who is rescued', 'max' => 60, 'default' => ''],
            'count'  => ['type' => 'int', 'label' => 'How many', 'min' => 1, 'max' => 200, 'default' => null],
        ]],
        'infection_conversion' => ['label' => 'Infection', 'map' => 'objective', 'summary' => null, 'params' => [
            'starting_infected' => ['type' => 'int', 'label' => 'Infected at the start', 'min' => 1, 'max' => 50, 'default' => 1],
            'ends_when'         => ['type' => 'enum', 'label' => 'The game ends when', 'options' => ['one_left' => 'One survivor is left', 'all_converted' => 'Everyone is converted', 'clock' => 'The clock runs out'], 'default' => 'one_left'],
        ]],
        'skill_drill' => ['label' => 'Skill drill', 'map' => 'objective', 'summary' => null, 'params' => [
            'skill' => ['type' => 'text', 'label' => 'Skill practised', 'max' => 80, 'default' => ''],
        ]],
        'territory_campaign' => ['label' => 'Territory campaign', 'map' => 'objective', 'summary' => null, 'params' => [
            'description' => ['type' => 'text', 'label' => 'How territory is won', 'max' => 300, 'default' => ''],
        ]],
        'storyline_quest' => ['label' => 'Storyline quest', 'map' => 'objective', 'summary' => null, 'params' => [
            'steps' => ['type' => 'text', 'label' => 'Steps', 'max' => 500, 'default' => ''],
        ]],
        'brawl' => ['label' => 'Brawl', 'map' => 'objective', 'summary' => null, 'params' => [
            'description' => ['type' => 'text', 'label' => 'How it works', 'max' => 300, 'default' => ''],
        ]],
        'no_winner_practice' => ['label' => 'Practice, no winner', 'map' => 'objective', 'summary' => null, 'params' => []],
        'custom' => ['label' => 'Custom', 'map' => 'objective', 'summary' => null, 'params' => [
            'description' => ['type' => 'text', 'label' => 'Describe the objective', 'max' => 300, 'default' => ''],
        ]],
    ];

    // ----- Restrictions, props, objects, zones, staff, credits -------------
    public const RESTRICTION_KINDS = [
        'class' => 'Class', 'ability' => 'Ability', 'granted_ability' => 'Ability the game grants',
        'equipment' => 'Equipment', 'enchantment' => 'Enchantment', 'monster' => 'Monster', 'magic_item' => 'Magic item',
    ];
    public const RESTRICTION_RULES = ['allowed' => 'Allowed', 'banned' => 'Banned', 'limited' => 'Limited', 'required' => 'Required'];
    public const PER = ['game' => 'a game', 'team' => 'a team', 'player' => 'a player'];
    public const PROP_KINDS = [
        'bell' => 'Bell', 'flag' => 'Flag', 'base_marker' => 'Base marker', 'boundary' => 'Boundary (cones, ribbon, rope)',
        'carried_object' => 'Carried object', 'ball' => 'Ball', 'goal' => 'Goal', 'structure' => 'Structure',
        'team_marker' => 'Team marker (sashes, tabards)', 'token' => 'Tokens', 'timer' => 'Timer', 'costume' => 'Costume',
        'map' => 'Map', 'improvised' => 'Improvised items', 'other' => 'Other',
    ];
    public const ZONE_KINDS = [
        'base' => 'Base', 'nirvana' => 'Nirvana', 'jail' => 'Jail', 'castle' => 'Castle', 'holy_ground' => 'Holy ground',
        'swamp' => 'Swamp', 'water' => 'Water', 'bridge' => 'Bridge', 'crease' => 'Crease', 'village' => 'Village',
        'scoring_zone' => 'Scoring zone', 'control_point' => 'Control point', 'other' => 'Other',
    ];
    public const STAFF_ROLES = [
        'head_reeve' => 'Head reeve', 'field_reeve' => 'Field reeve', 'base_reeve' => 'Base reeve',
        'scoring_reeve' => 'Scoring reeve', 'caller_reeve' => 'Caller reeve', 'control_point_reeve' => 'Control point reeve',
        'timekeeper_counter' => 'Timekeeper or counter', 'npc_reeve' => 'Reeve playing an NPC', 'quest_master' => 'Quest master',
        'non_combatant_helper' => 'Non-combatant helper', 'game_support' => 'Game support',
    ];
    public const CREDIT_ROLES = [
        'original_author' => 'Original author', 'adapter' => 'Adapted by', 'modifier' => 'Modified by',
        'variant_author' => 'Variant by', 'introduced_by' => 'Introduced by', 'inspired_by' => 'Inspired by', 'editor' => 'Edited by',
    ];

    // ----- Sharing ----------------------------------------------------------
    public const VISIBILITIES = ['private' => 'Only me', 'park' => 'My park', 'kingdom' => 'My kingdom', 'public' => 'Everyone'];
    public const VISIBILITY_RANK = ['private' => 0, 'park' => 1, 'kingdom' => 2, 'public' => 3];

    // ----- Limits and thresholds (one place; PHP and JS read the same numbers) --
    public const LIMITS = [
        'games_per_owner' => 300, 'creates_per_day' => 30,
        'md_chars' => 20000, 'variant_md_chars' => 5000, 'game_json_bytes' => 524288,
        'players_max' => 2000, 'minutes_max' => 1440, 'lives_max' => 999,
        'page_size' => 25, 'page_size_max' => 100, 'tag_suggest' => 10, 'tag_chars' => 30,
        'q_chars' => 100, 'reason_chars' => 300,
        // Phase 2 (BattleGameSuggest). Phase 8 adds its own keys; phases 5 and 6 add the map keys.
        'suggest_stretch_pct' => 15, 'suggest_stretch_min' => 2,
    ];

    /**
     * Writable ork_battlegame columns, in form order (spec §6.1, §8.2).
     * [type, ...]: text max | url max | md max | int min max | flag (0/1, NOT NULL) |
     * bool (NULL/0/1) | enum CONST allowsUnset. 'required' => true only on title.
     */
    public const CORE_FIELDS = [
        // 1 Basics, 13 Credits and origin
        'title'               => ['text', 120, 'required' => true],
        'summary'             => ['text', 300],
        'aliases'             => ['text', 200],
        'is_modifier'         => ['flag'],
        'origin_kind'         => ['enum', 'ORIGIN_KINDS', true],
        'origin_text'         => ['text', 120],
        'rules_version'       => ['enum', 'RULES_VERSIONS', true],
        'rules_url'           => ['url', 300],
        'rules_maintainer'    => ['text', 80],
        // 2 Players and staff
        'players_min'         => ['int', 1, 2000],
        'players_max'         => ['int', 1, 2000],
        'players_ideal_min'   => ['int', 1, 2000],
        'players_ideal_max'   => ['int', 1, 2000],
        'count_basis'         => ['enum', 'COUNT_BASIS', false],
        'alternates'          => ['int', 0, 50],
        'players_note'        => ['text', 120],
        'reeves_min'          => ['int', 0, 50],
        'reeves_ideal'        => ['int', 0, 50],
        // 3 Teams and roles
        'team_structure'      => ['enum', 'TEAM_STRUCTURES', true],
        'team_count_min'      => ['int', 0, 50],
        'team_count_max'      => ['int', 0, 50],
        'team_size_fixed'     => ['int', 1, 50],
        'team_formation'      => ['enum', 'TEAM_FORMATIONS', true],
        'team_switching'      => ['enum', 'TEAM_SWITCHING', false],
        'role_rotation'       => ['enum', 'ROLE_ROTATION', false],
        'uneven_ok'           => ['bool'],
        'teams_note'          => ['text', 120],
        // 4 Lives, respawn, refresh
        'lives_mode'          => ['enum', 'LIVES_MODES', true],
        'lives_count'         => ['int', 1, 999],
        'lives_formula'       => ['text', 60],
        'out_term'            => ['text', 30],
        'out_fallback'        => ['text', 120],
        'lives_note'          => ['text', 120],
        'respawn_trigger'     => ['enum', 'RESPAWN_TRIGGERS', true],
        'respawn_location'    => ['enum', 'RESPAWN_LOCATIONS', true],
        'respawn_seconds'     => ['int', 0, 3600],
        'respawn_seconds_max' => ['int', 0, 3600],
        'respawn_start'       => ['enum', 'RESPAWN_STARTS', true],
        'respawn_group'       => ['int', 1, 50],
        'respawn_delay_ok'    => ['bool'],
        'alive_call'          => ['text', 30],
        'dead_zone'           => ['enum', 'DEAD_ZONES', true],
        'respawn_note'        => ['text', 120],
        'refresh_trigger'     => ['enum', 'REFRESH_TRIGGERS', true],
        'refresh_value'       => ['int', 1, 999],
        'refresh_scope'       => ['enum', 'REFRESH_SCOPES', true],
        'refresh_note'        => ['text', 120],
        'healing'             => ['enum', 'HEALING', true],
        // 5 Objectives and winning
        'win_metric'          => ['enum', 'WIN_METRICS', true],
        'win_score_target'    => ['int', 1, 9999],
        'win_margin'          => ['int', 1, 50],
        'tie_breaker'         => ['text', 200],
        // 6 Rounds and time
        'round_structure'     => ['enum', 'ROUND_STRUCTURES', true],
        'rounds_count'        => ['int', 1, 99],
        'round_minutes_min'   => ['int', 1, 1440],
        'round_minutes_max'   => ['int', 1, 1440],
        'round_reset'         => ['enum', 'ROUND_RESETS', true],
        'time_limit'          => ['int', 1, 1440],
        'time_limit_max'      => ['int', 1, 1440],
        'duration_min'        => ['int', 1, 1440],
        'duration_max'        => ['int', 1, 1440],
        'setup_minutes'       => ['int', 0, 1440],
        'setup_effort'        => ['enum', 'SETUP_EFFORT', true],
        'briefing_minutes'    => ['int', 0, 60],
        'secret_timing'       => ['text', 120],
        'timing_note'         => ['text', 120],
        // 7 Classes and equipment
        'classes_mode'        => ['enum', 'CLASSES_MODES', true],
        'magic'               => ['enum', 'TRISTATE', true],
        'projectiles'         => ['enum', 'TRISTATE', true],
        'spell_balls'         => ['enum', 'TRISTATE', true],
        'siege'               => ['enum', 'TRISTATE', true],
        'monsters'            => ['enum', 'TRISTATE', true],
        'magic_items'         => ['enum', 'TRISTATE', true],
        'armor'               => ['enum', 'ARMOR', true],
        'armor_cap'           => ['int', 1, 12],
        'shields'             => ['enum', 'SHIELDS', true],
        'weapon_rule'         => ['enum', 'WEAPON_RULES', true],
        'weapon_note'         => ['text', 200],
        // 9 Field
        'battle_category'     => ['enum', 'BATTLE_CATEGORIES', true],
        'field_w_ft'          => ['int', 5, 3000],
        'field_h_ft'          => ['int', 5, 3000],
        'field_needs'         => ['text', 200],
        // 10 Rules text
        'flavor_md'           => ['md', 20000],
        'description_md'      => ['md', 20000],
        'setup_md'            => ['md', 20000],
        'rules_md'            => ['md', 20000],
        'win_md'              => ['md', 20000],
        // 11 Notes and feel
        'reeve_md'            => ['md', 20000],
        'safety_md'           => ['md', 20000],
        'balance_md'          => ['md', 20000],
        'complexity'          => ['int', 1, 5],
        'intensity'           => ['int', 1, 5],
        'running_heavy'       => ['bool'],
        'roleplay'            => ['enum', 'ROLEPLAY', true],
        'audience'            => ['enum', 'AUDIENCES', true],
    ];
    /** Pairs where the second must be >= the first when both are set. */
    public const CORE_ORDERED_PAIRS = [
        ['players_min', 'players_max'], ['players_ideal_min', 'players_ideal_max'], ['team_count_min', 'team_count_max'],
        ['reeves_min', 'reeves_ideal'], ['round_minutes_min', 'round_minutes_max'], ['time_limit', 'time_limit_max'],
        ['duration_min', 'duration_max'], ['respawn_seconds', 'respawn_seconds_max'],
    ];

    /**
     * Child lists of the game document (spec §6.2): list => [table, id column, max rows, fields].
     * Field types as CORE_FIELDS plus: ref (a team id or key), params (objective parameters, validated by type),
     * class (ork_class.class_id, checked by BattleGame against active rows), player/park/kingdom (an existing id).
     * Enum fields here are [enum, CONST, nullable]: nullable true means NULL (= the game's default) is allowed.
     */
    public const CHILD_LISTS = [
        'teams' => ['table' => 'battlegame_team', 'id' => 'team_id', 'max' => 12, 'fields' => [
            'name' => ['text', 40, 'required' => true], 'color' => ['enum', 'TEAM_COLORS', true],
            'side' => ['enum', 'TEAM_SIDES', false], 'size_mode' => ['enum', 'TEAM_SIZE_MODES', false],
            'size_min' => ['int', 1, 2000], 'size_max' => ['int', 1, 2000], 'size_ratio' => ['int', 1, 20],
            'lives_mode' => ['enum', 'LIVES_MODES', true], 'lives_count' => ['int', 1, 999], 'lives_formula' => ['text', 60],
            'respawn_trigger' => ['enum', 'RESPAWN_TRIGGERS', true], 'respawn_seconds' => ['int', 0, 3600],
            'respawn_group' => ['int', 1, 50], 'note' => ['text', 300],
        ]],
        'roles' => ['table' => 'battlegame_role', 'id' => 'role_id', 'max' => 12, 'fields' => [
            'name' => ['text', 40, 'required' => true], 'team_id' => ['ref'],
            'filled_by' => ['enum', 'ROLE_FILLED_BY', false], 'count_mode' => ['enum', 'ROLE_COUNT_MODES', false],
            'count_value' => ['int', 1, 2000], 'count_note' => ['text', 80], 'point_value' => ['int', -999, 9999],
            'class_rule' => ['text', 80], 'weapon_rule' => ['text', 80],
            'lives_mode' => ['enum', 'LIVES_MODES', true], 'lives_count' => ['int', 1, 999],
            'respawn_trigger' => ['enum', 'RESPAWN_TRIGGERS', true], 'respawn_seconds' => ['int', 0, 3600], 'note' => ['text', 300],
        ]],
        'objectives' => ['table' => 'battlegame_objective', 'id' => 'objective_id', 'max' => 12, 'fields' => [
            'type' => ['enum', 'OBJECTIVE_TYPES', false, 'required' => true], 'role' => ['enum', 'OBJECTIVE_ROLES', false],
            'team_id' => ['ref'], 'label' => ['text', 80], 'points' => ['int', 0, 9999], 'params' => ['params'], 'note' => ['text', 300],
        ]],
        'restrictions' => ['table' => 'battlegame_restriction', 'id' => 'restriction_id', 'max' => 40, 'fields' => [
            'team_id' => ['ref'], 'kind' => ['enum', 'RESTRICTION_KINDS', false, 'required' => true], 'class_id' => ['class'],
            'subject' => ['text', 60], 'rule' => ['enum', 'RESTRICTION_RULES', false, 'required' => true],
            'limit_count' => ['int', 1, 999], 'limit_per' => ['enum', 'PER', true], 'max_level' => ['int', 1, 6],
            'holder' => ['text', 60], 'uses' => ['int', 1, 99], 'note' => ['text', 200],
        ]],
        'props' => ['table' => 'battlegame_prop', 'id' => 'prop_id', 'max' => 30, 'fields' => [
            'kind' => ['enum', 'PROP_KINDS', false, 'required' => true], 'label' => ['text', 60, 'required' => true],
            'anchored' => ['flag'], 'quantity' => ['int', 1, 9999], 'quantity_per' => ['enum', 'PER', false],
            'quantity_note' => ['text', 60], 'substitute' => ['text', 120], 'required' => ['flag', 'default' => 1], 'note' => ['text', 200],
        ]],
        'variants' => ['table' => 'battlegame_variant', 'id' => 'variant_id', 'max' => 10, 'fields' => [
            'title' => ['text', 80, 'required' => true], 'credit' => ['text', 120],
            'players_min' => ['int', 1, 2000], 'players_max' => ['int', 1, 2000], 'description_md' => ['md', 5000],
        ]],
        'credits' => ['table' => 'battlegame_credit', 'id' => 'credit_id', 'max' => 10, 'fields' => [
            'role' => ['enum', 'CREDIT_ROLES', false, 'required' => true], 'person_name' => ['text', 80],
            'person_title' => ['text', 80], 'mundane_id' => ['player'], 'kingdom_id' => ['kingdom'], 'park_id' => ['park'],
            'group_text' => ['text', 80],
        ]],
        'objects' => ['table' => 'battlegame_object', 'id' => 'object_id', 'max' => 12, 'fields' => [
            'name' => ['text', 60, 'required' => true], 'quantity' => ['int', 1, 9999], 'indestructible' => ['bool'],
            'heavy' => ['bool'], 'who_can_touch' => ['text', 80], 'drop_rule' => ['text', 120], 'note' => ['text', 200],
        ]],
        'zones' => ['table' => 'battlegame_zone', 'id' => 'zone_id', 'max' => 12, 'fields' => [
            'kind' => ['enum', 'ZONE_KINDS', false, 'required' => true], 'name' => ['text', 60, 'required' => true],
            'team_id' => ['ref'], 'effect' => ['text', 200], 'size_note' => ['text', 80],
        ]],
        'staff' => ['table' => 'battlegame_staff', 'id' => 'staff_id', 'max' => 10, 'fields' => [
            'role' => ['enum', 'STAFF_ROLES', false, 'required' => true], 'quantity' => ['int', 1, 50, 'default' => 1],
            'note' => ['text', 120],
        ]],
    ];
    /** Set lists (no ids; replaced wholesale). */
    public const SET_LISTS = [
        'modes'    => ['table' => 'battlegame_mode',    'max' => 11, 'fields' => [
            'mode' => ['enum', 'MODES', false, 'required' => true], 'fit' => ['enum', 'MODE_FITS', false],
            'rule_note' => ['text', 200], 'respawn_seconds' => ['int', 0, 3600],
        ]],
        'purposes' => ['table' => 'battlegame_purpose', 'max' => 6],
        'tags'     => ['table' => 'battlegame_tag',     'max' => 8],
    ];
}
```

Column widths for the width test (`COLUMN_WIDTHS`, kept in the test, not the class):
`origin_kind 20, rules_version 16, count_basis 10, team_structure 28, team_formation 24,
team_switching 20, role_rotation 18, win_metric 20, round_structure 24, round_reset 24,
setup_effort 10, lives_mode 20, respawn_trigger 24, respawn_location 20, respawn_start 24,
dead_zone 24, refresh_trigger 24, refresh_scope 20, healing 20, classes_mode 16, tristate 10,
armor 14, shields 14, weapon_rule 20, battle_category 18, roleplay 10, audience 12, team.color 12,
team.side 12, team.size_mode 12, role.filled_by 16, role.count_mode 16, objective.type 24,
objective.role 12, restriction.kind 16, restriction.rule 12, per 8, prop.kind 16, zone.kind 16,
staff.role 20, credit.role 16, mode 20, purpose 24, activity.action 16`.

## 8. Spec deviations (all phases 1 to 4)

| # | Spec says | Plans do | Why |
|---|---|---|---|
| D1 | Read view route `BattleGame/view/{id}` | `BattleGame/game/{id}`, template `BattleGame_game.tpl` | A controller method named `view` overrides `Controller::view()`, the page renderer; every page would break. |
| D2 | `team_structure VARCHAR(20)`, `armor VARCHAR(10)`, `ork_battlegame_role.count_mode VARCHAR(12)`, `ork_battlegame_role.respawn_trigger VARCHAR(20)` | `VARCHAR(28)`, `VARCHAR(14)`, `VARCHAR(16)`, `VARCHAR(24)` | Catalogue keys `asymmetric_attack_defense` (25), `rules_default` (13), `per_n_players` (13), `count_by_hit_severity` (21) do not fit. |
| D3 | §6.2 prose adds `quantity_note`, `substitute` (props), `credit` (variants), `max_level`, `holder`, `uses` (restrictions), but the SQL omits them | Columns are in the migration | Prose and SQL disagreed. |
| D4 | Stale check by posted `updated_at` | `rev INT UNSIGNED` on `ork_battlegame`, bumped on every content save, checked under `SELECT … FOR UPDATE` | `updated_at` has one-second resolution; two saves in a second would pass the check. Matches the layouts' `rev` (§7.2). |
| D5 | Research reconciliation "must happen in phase 1" | Done in this README: added `is_modifier`, `respawn_delay_ok`, `alive_call` (game), `person_title` (credit), origin kind `unknown`; `sort` on restrictions and staff | Research §9.1 to §9.4 name these facts; the spec's tables lacked them. Chants stay in object notes, zone effects and `rules_md`; sources stay in `description_md`; variant `changed_fields` is not stored (spec Q11). |
| D6 | Officer "unshare" with a hold; who releases is unspecified | `hold_level` column (`park` \| `kingdom` \| `admin`): the level the hold was placed at. Release needs an officer of that level's scope, or an admin; an `admin` hold only an admin | Otherwise a park officer could release a kingdom officer's hold. |
| D7 | Unshare drops visibility to private | Unshare also switches the share link off, and while a hold is set the owner cannot switch a link on | A link shows the game to anyone; a held game should not stay reachable. |
| D8 | `page_title` escaped | Also `page_title_verbatim = true` | `default.theme` `ucwords()`es titles otherwise. |
| D9 | "a failed canView renders the standard not-found page" | There is no standard not-found page: the page sets `$this->data['Error'] = 'Battle game not found.'` and the template renders it (Survey pattern) | Verified: no 404 template exists. |
| D10 | Links in Parknew / Kingdomnew "where Manage Surveys sits" | A "Battle Games" group in the **Reports** tab grid (visible to everyone), not the officer-only Admin tab | Manage Surveys sits in an officer-only block. |
| D11 | `onGameRowsDeleted(gameId, teamIds, objectiveIds)` | The seam passes zone ids too | Layout zones reference zone rows (§7.5). |
| D12 | Filter `reeves` excludes NULL | `reeves_min IS NULL OR reeves_min <= N` | Most write-ups do not state reeves; excluding them would empty the list. `complexity_max`, `intensity_max` and `max_minutes` still exclude NULL as the spec says. |
| D13 | Search `q` operators stripped, `*` per word | Also drops words shorter than 3 characters and InnoDB's default stopwords | Verified on MariaDB 10.11: `+the* +bell*` matched rows without "bell", `+win* +by*` matched nothing. |
| D14 | What's New entry "at release" (phase 2) | Phase 2 writes the guide and the proposed What's New text into the guide's front matter for the owner; it does not edit `orkui/whats_new_content.php` | Bumping `WHATS_NEW_VERSION` / `ORK_VERSION` is a release decision for the owner. |
| D15 | Library page fetches results by JSON | The library is server-rendered from `$_GET` filters (one SQL path, works without JS, indexable); JS only enhances (debounce, remembered constraints). The `search` action still exists for other callers | Simpler and testable; same `search()` method underneath. |
| D16 | No core flag | Kill switch `BGL_ENABLED`, undefined = on (§5.10) | Phase 8's "if the library is switched off" needs one; undefined-means-on keeps the spec's "no flag" default. |
| D17 | CSRF token minted for every page view | Only for signed-in visitors | Signed-out visitors cannot mutate; avoids a session per crawler. |
| D18 | `kingdom` visibility "or the reverse" | `kingdom_match_ids` (own kingdom, its parent, its direct principalities) used by both PHP and SQL | One list makes the two implementations agree trivially. |
| D19 | `preview_md` needs login, no CSRF | Same, and capped at `md_chars` | — |
| D20 | Activity actions `link_on`, `link_off` | Adds `link_regen` | Regenerating is a distinct, auditable event. |
| D21 | A hold's officer "cannot see" the private game afterwards (phase 4 plan) | An officer who can release a park, kingdom or parent hold may still read the held private game (`mayReadHeld`), and an ORK admin may read a game held at admin level, so the release button has a page. Apart from those and the admin-only removed path (rule 1) and history endpoint, an admin's authority alone never makes a private game readable. An admin cannot place a hold on a private game (it looks missing to them), so a hold is never a way in | The release button needs a page to live on; each reader only gets what their scope already gave them, or the hold they placed themselves. Review phase 3-4 I2, N1 |
| D22 | Card shape of README 5.6 | Cards gain `saved`; `get()` gains `credit`, `save_count`, `copy_count`, `can_copy`, `can_save`, `can_moderate`, `can_release`, `can_remove`, `can_restore`; unshare and moderation responses carry `game_status` | Phases 3 and 4 needed them; tests pin the key lists. |
| D23 | Phase 3 lets the owner copy any game they can view | A game with a hold (`hold_by` set) cannot be copied by anyone (Status 3, "This game is on hold. It can't be copied until the hold is released."); `can_copy` and `can_save` are false while held. Phase 7's "Adopt onto my field" and phase 5's field clone inherit this | Copy gave the owner a way round a hold: copy the held game, then share the copy. Review I1 |
| D24 | `hold_level` is `park`, `kingdom` or `admin` | Adds `parent`: an officer who reaches the game's kingdom only through a parent kingdom holds at `parent`, and only officers of a kingdom above the game's own (or an admin) release it. Viewer gains `officer_via_parent_kingdom_ids`; `get()` gains `can_unshare` (D22 list) | A principality's officers must not lift its parent kingdom's hold (D6, one level up). `can_moderate` is now `can_unshare or can_release`. Review M1, M3 |
| D25 | Saving a game opened by its link is allowed | Refused ("Games opened by a link can't be saved. Copy it to keep it."), and `can_save` is false then. The Saved tab lists what the player may see without a link | A bookmark that never shows in the Saved tab still counted toward `save_count`. Review M4 |
| D26 | Admin list of holds | The `held` library scope (an admin-only Held tab) lists games held at admin level | Review I2 |
| D27 | Credit line "Adapted from another game" (spec rule 8) | "Copied from ..." (the phase 3 plan's wording), kept | Review N4 |
| D28 | Phase 5 migration (`ork_battlegame_field`) has no hold level | Adds `hold_level VARCHAR(8) NULL` | Fields reuse `holdLevelFor` / `canRelease` / `mayReadHeld` (README 11.7, review phase 3-4), which read `hold_level` |
| D29 | Field visibility with a `LEFT JOIN ork_kingdom` and `HasAuthority` loops; `canViewField(row, viewer, manages, officerOfScope)` | `canViewField(row, viewer, manages)` is `BattleGame::canViewRow` with "manages" as the owner test; `BattleGameField::visibleWhere` is `BattleGame::visibleWhere(..., $ownerSql)` with a field owner predicate; officer lists come from the viewer (`officer_park_ids` plus every active park of an officer kingdom, `officer_kingdom_ids`) | README 11.7; one rule, one SQL, one agreement test |
| D30 | Moderation of fields "if phase 4 only implemented games, extend those actions" | `BattleGame::unshare / release / remove / restore / activity` take `subject` ('game' or 'field') and call `BattleGameField`. `activity` gains the `subject` argument and Ajax parameter. The D21 admin-hold rules apply to fields (an admin holds only non-private fields; `scope=held` and `scope=removed` for admins in the field list) | Review phase 3-4, phase 5 adaptations. A game id is never a field id: each subject reads only its own table |
| D31 | Posted drawings decoded with `json_decode($raw, true, 8)` | `json_decode($raw, true, map_depth + 1)`: PHP counts the innermost scalar as a level, so depth 8 would refuse a `cells` shape (eight containers deep). JS measures container nesting | Verified in PHP 8.3 |
| D32 | `newField(..., 'blank')` paints nothing; a drawing with no playable cell is saved by the editor | A blank start has a 2 x 2 starter, because the server refuses a drawing with no playable cells (`playable_empty`). A cells shape, a no-go zone and a cells element are never empty: erasing the last cell removes it | The first save of a blank field would otherwise fail |
| D33 | Field list loaded by `battlegame-fields.js` through `field_list` | Server-rendered from the query string like the library (D15); `field_list` still exists | One SQL path, works without JS |
| D34 | Site rules editor on the field page | The field page has a link to the editor's Site rules panel (`fieldedit/{id}#rules`); the page itself shows the rules as badges | One editor for the rules instead of two |
| D35 | Renderer `ATTRS` whitelist as listed | Adds `fill-rule`, `paint-order`, `stroke-linecap`, `stroke-linejoin`, `font-family`, `font-weight`, `aria-labelledby` and the marker attributes (`markerWidth`, `markerHeight`, `refX`, `refY`, `orient`, `markerUnits`) | Needed for outlines with holes, text halos, the arrow marker and the export font; still a closed list checked by tests |
| D36 | Moving a no-go zone is not described | Moving or painting a no-go zone removes the playable cells under it (the document may not have both) | Keeps every edit valid |
| D37 | Field drawing saves are stale-checked by the posted `current_version` (phase 5 plan) | `ork_battlegame_field.rev` (migration `2026-12-15-battle-game-field-rev.sql`): `saveDoc` takes the loaded `rev`, compares it under `FOR UPDATE` and adds 1; `get` returns `Field.rev`; `field_save` posts `rev`; layouts' own `rev` (phase 6) works the same way | `current_version` only moves when a pinned version is replaced, so two managers overwrote each other (phase 5 review I1) |
| D38 | Layout validation and warnings only in the plan's prose | `BattleGameMap::validateLayout` / `layoutWarnings` / `clearRefs` / `remapRefs` / `transform` (PHP) and the same names in `bgm-core.js`, held equal by 34 shared `layout-*.json` fixtures and two pinned `transform` cases; the error cap (50 + `too_many_errors`) applies to layouts too | Phase 6 Task 2 and 3 |
| D39 | Plan: `tiles(48, 32, 20)` gives 2 x 2 pages | It gives 2 x 1: a 7.5 x 10 in sheet at 1 in = 20 ft shows 30 x 40 cells, so 48 x 32 cells need two sheets across and one down (overlap 1 cell). The pinned test uses the arithmetic, not the plan's figure | The plan's 2 x 2 does not follow from its own page size |
| D40 | Plan: `copyForGame` copies the layouts' variant links | `variant_id` is not carried (the `$maps` seam holds only teams, objectives and zones); the copy is marked `needs_review` when a reference could not be remapped or when its site now conflicts with the copy (its acks start empty) | The seam shape is fixed by phase 3 |
| D41 | Plan: layout filters live in `FILTER_SWITCHES` | `has_layout` and `site_rule[]` are separate keys in `normalizeFilters` (not in `FILTER_SWITCHES`, which the "My constraints" memory and `BglCore.CONSTRAINT_SWITCHES` pin) | Keeps the saved-constraints feature unchanged |
| D42 | Plan: palette colours from the team colour pair | The catalogue's `light` / `dark` are the colours for a light / dark page, so a layout fills a marker with `light` and outlines it in ink (`#222222`) on the sheet | The pair is a theme pair, not a tone pair |
| D43 | Layout editor features in the plan | Not built: red drop ghost (the drop is refused with a reason instead), shift-click rings (a "20 ft ring" / "50 ft ring" button on a selected marker), pinned measures, snap-to-element wired to the drag (the pure `snapToElements` exists and is tested), canvas and mask controls for free-grid layouts, the bell glyph for strike targets, rebase review on a rendered new base (Review lists the server's findings; "Use the new version" posts the re-based document) | Time; see build-notes "Phase 6, known gaps" |
| D44 | `BattleGameMap::transform` / `BgmCore.transform` return the document | They return `null` (problem code `transform_off_grid`, shown by the editor) when a mirror or turn would put a cell, a corner or a ring centre off the grid; `mirrorForTeam` returns `null` likewise. `BattleGameLayout::editorContext` takes the viewer's uid, `onGameSuitabilityChanged` returns `?array` (null = a statement failed) and now names every layout in unacknowledged conflict, `previewRebase` returns `NewBase` | Phase 6 review I1, I2, M2, N3 |
| D45 | Plan: `BattleGameMap::transform($doc, ['op' => 'place', ...])` | `transform` keeps its string ops (mirror, turn); rigid placement is a separate `place($doc, $t, $grid, $base)` (PHP and JS) returning `['doc', 'dropped', 'box']` or `null`, plus `footprintBox`. Same maths in `placer()` shared by `place` and the fit search. Shared fixture `transforms.json` (kind `transform`) | Phase 7 |
| D46 | Plan: a measure's endpoints turn "as cells" | Measure endpoints, label `at` and `leader.to` use the corner formula (they are corner coordinates); a ring centre and markers use the cell formula; label `offset` turns as a vector; results are rounded to one decimal. Labels and measures that leave their margin are dropped and listed | Phase 7 |
| D47 | Plan: stage 1 only tries offsets with the footprint box inside the target's playable box; stage 1 rejects `F_hard` touching no-go | Offsets are every one that keeps the oriented box inside the target GRID (a layout wider than the playable area must still be able to hang over it, or "fits with changes" could never be reported). Stage 1 ranks by cells of markers and structures on usable (playable and not no-go) cells, nearest to the original position first (not the target's centroid), then orientation, dy, dx; it rejects nothing. Stage 2 (exact) finds what does not fit, and no accepted element touches a no-go cell (tests recompute it). An orientation bigger than the grid is skipped; `needs` and `have` are in feet against the grid. Early stop only for a perfect, as-drawn placement | Phase 7 |
| D48 | Plan: `BattleGame::copy` gains `with_layouts` | Also `in_transaction` (adopt wraps the copy and the layout insert in one transaction; copy then neither starts nor commits, and its failures roll the caller's transaction back) and the result carries `Maps`. The plain Ajax `copy` strips `maps` from its answer and accepts `no_layouts` (Continue without a map) | Phase 7 |
| D49 | Plan: `createWithDoc` public | Private to `BattleGameLayout`, runs in adopt's transaction and shares `validateLayout`, the profanity check, the layout cap and `siteConflicts` with `create` / `writeDoc` | Phase 7 |
| D50 | Plan: "opens the game form at section 7" | Opens `BattleGame/edit/<id>#bgl-sec-classes` (the section holding the archery, thrown and siege switches the site rules judge) | Phase 7 |
| D51 | Phase 7 plan: stage 1 ranks by marker and structure cells only and keeps the best `fit_keep`; early stop at the first perfect as-drawn placement | Stage 1 subtracts the zone cells that land on no-go from the cell score, keeps the best `fit_keep` overall plus the best `fit_keep / 8` of each orientation (union, at most 128 exact placements), and stops early only when the as-drawn placement passes stage 2 in full (`inside === total`). Terrain and `distances_preserved` use the whole rect of a rect marker (centres, not the top-left corner) | Phase 7 review I1, M1, M2. Measured on 6,000 random cases: the verdict differs from an exhaustive search in 0.4 percent (was 1.9 percent) |
| D52 | `BattleGameLayout::listForGame` returns the pinned base drawing to every viewer of the game | Unchanged for names and labels (they are drawn), but the free-text `note` of no-go zones and elements is removed when the viewer cannot view the field. The adopted layout is named "At my field" when the target field is private. Sharing a private game (visibility or link) runs the profanity check over its layouts' names, labels, element names and notes (`BattleGameLayout::textsRefusal`) | Phase 7 review M6, M7, M8 |
| D53 | Play log migration is `2026-12-15c-battle-game-plays.sql`, not `14d` | Named for the day it was built; the classification entry in `migration-classification.json5` matches | Phase 8 |
| D54 | Test fixture is the trait `BattleGameAttendanceFixture` (helpers `bga*`), not `AttendanceFixture` | `tests/Support/AttendanceFixture.php` is an existing final class with a different job; the new trait cannot clash with `BattleGameFixture` helpers | Phase 8 |
| D55 | Phase 8 assumes the phase 5 tables exist (no `SHOW TABLES` guard) | The rest of the library already requires them | Phase 8 |
| D56 | Recency chips say what is true: "Played here today", "Played here last week" (1 to 7 days), "Played here in the last two weeks" (8 to 14), "Played here recently" (15 to 42). 14 days is -40, 15 to 42 is -10 | Windows are `LIMITS['suggest_recent_days']` and `suggest_recent_mild_days`; a play never hides a game | Phase 8 |
| D57 | The phase 2 odd-number penalty for `count_basis = total` games stays | Pinned by a unit test; the phase 8 plan's "odd numbers" rule is the per-team arithmetic already in `BattleGameSuggest` | Phase 8 |
| D58 | A site `max_players` (Capacity) rule is not mapped to a suggestion filter | It is a number, not a yes/no switch, and a game that does not say how many people it needs cannot be checked against it; the rule is still shown on the field page | Phase 8 |
| D59 | `BattleGamePlay::parksFor` lists the home park and the parks of the caller's own authorization rows only | A kingdom officer can log from any park's attendance page; the game page picker does not enumerate the kingdom | Phase 8 |
| D60 | `suggest` writes nothing, names no player and returns only counts and class names; "on the park's field" joins layouts on `l.battlegame_id` (a layout of the candidate game itself), and `play_log` refuses a layout that is not the game's own | Closes the open item "on_park_field and play_log layout-belongs-to-game check" | Phase 8 |
| D61 | Phase 8 plan: `BglSlots.render(name, ctx, el)` with contexts `suggest_filters {park_id, date, state}`, `suggest_row_actions {game, park_id, date, n}`, `suggest_row_notes {game, class_tallies}`, `play_logged {play_id, game}`, and `suggest` returns `addons: [{name, src}]` the panel loads | As planned, and the build was corrected to it (phase 8 as built used `render(name, host, ctx)` and a private registry). One shared registry: the panel uses an existing `window.BglSlots` (anything with `register` and `render`) or publishes its own. Callbacks get `fn(ctx, el)`. Contexts: `suggest_filters {park_id, date, n, state, data, refresh}`, `suggest_row_actions {game, park_id, date, n, tier, data}`, `suggest_row_notes {game, class_tallies, tier}`, `play_logged {play_id, game, park_id, date}` (panel only; the game page fires no client slot, its extension point is the server slot `game_view_stats`). `suggest()` returns `Addons` (an empty list until phase 9's frame fills it); the panel loads each `{src, css?}` once (a path only, never a scheme or `//`), then re-renders | Phase 8 review I2. Phase 9 Task 0's `battlegame-x-slots.js` must not create a second registry |
| D62 | Phase 8 plan items not built as written | Summary reads "Battle games for today (N signed in)": N comes from the attendance table's row count (`data-listed`, no query added) until the panel's first answer, then the exact distinct count; filters and `rulesTouched` are remembered per park (`bgl-suggest-f:<park>`), the headcount override per park and day as before; the empty state links to the library with `players=n&sort=fit`; "Doesn't say (N)" links to the library with `include_unset=1&sort=fit&players=n` (the library has no "only the unsure" filter) | Review phase 8 M3 |
| D63 | "Played here" chips for any viewer; guide said only officers see the log | Kept: the chips and "Played N times at parks" come from the same data as the (public) attendance lists and never reveal a game the viewer cannot see. The guide now says the full log (dates, counts, who logged) is officers only. To make chips officer-only, gate `last_played_days` on `CanLog` in `suggest()` | Review phase 8 M4 |
| D64 | Print styles in `battlegame.css` | Moved to `battlegame-print.css`, linked with `media="print"` by the `BattleGame_*` pages only. The attendance page, which loads `battlegame.css` for the panel, keeps its own print styles | Review phase 8 M5 |
| D65 | `suggest` candidate cap orders by recency | Orders by this park's own games, this kingdom's own, range holds n, ideal range holds n, then recency, so the cap cuts the weakest rows. `suggestCandidates` takes `$parkId`, `$kingdomId` (default 0) | Review phase 8 I1 |
| D66 | "Use at my field" and the suggest panel link `BattleGame/fit/<id>?slug=` / `&field=` | The login redirect is `UIR . location`, so a `?` lands inside the Route value and drops the parameters. The fit page's return route and the game page link now use `&slug=`, `&layout=`, `&field=`; the panel's link is "Check it on our field" and is shown to signed-in viewers only | Review phase 8 M6 |
| D67 | Frame seams for the creative additions | `BglUid` is set by the core controller and `Controller_BattleGameX`; core templates only carry `bgl_slot(` / `bgl_addons(` lines (helpers beside the frame); `BattleGame::addonScripts` is the single seam line in `class.BattleGame.php`. `BattleGameFeatures` is not final (it has `flagConstant` so a test can override a flag). Flag constants (`BGL_CA_*`) stay in the FLAGS registry after a cut and are deliberately not cut-test symbols. Core tests never name `BattleGameFeatures`. |
| D68 | Page and template names | New pages are `BattleGameX_*.tpl` (`BattleGameX_notfound.tpl` for an off addition) and the core game page is `game.tpl`, not `view.tpl`. Routes live in `Controller_BattleGameX::ROUTES`, actions in `Controller_BattleGameXAjax::ACTIONS`, each as delimited `CA-nn` blocks. |
| D69 | CA-01 card: QR and text | The QR comes from phpqrcode directly into a data URI and is drawn only for a share-link holder or the owner who has a link. Setup and safety text come from the rendered html (the markdown source is not available to non-owners). Chants are found by a `/chant/` heuristic. Print is 2 Letter pages. |
| D70 | Migration names | CA-02 is `2026-12-15d-battle-game-ca-narrate.sql` and CA-05 `2026-12-15e-battle-game-ca-plan.sql` (the plan said 14h and 14e; those letters were taken). Both are in the migration classification manifest. The shared test fixture does not know the CA tables, so CA tests delete their own rows before the fixture teardown. |
| D71 | CA-02 narrate | The server draws the automatic summary (escaped); the author's pitch is fetched by the script and shown through DOMPurify. Pitch and tips are owner-only to write, at most 5000 characters, and a reset deletes the row. |
| D72 | CA-03 random | One read-only action `random` (modes `library`, `suggest`); the library mode sends the page's filters as JSON. Shown games are remembered in sessionStorage and excluded on the next draw. |
| D73 | CA-04 runner | Counts and clocks are wall-clock (a pause stops the game clock, not a running count). Run state is kept in localStorage `bgl-run:<id>`; the only server writes are the core `play_parks` / `play_log` calls from "We played this". Payload is trimmed by `BattleGameRunner`. Class names use `bgx-box`, not `bgx-card`. |
| D74 | CA-05 plans | Tables `ork_battlegame_plan` and `_plan_item`. Owner-only writes, 50 plans, 20 games, minutes 1 to 600, notes 200. Officers of the plan's park read plans marked shared, never write. A game the reader may no longer see is shown as "A game you cannot see" with its minutes, no id and no title; saving the plan from the editor drops such rows. "Fill it for me" only proposes. Run sheet prints from the page. |
| D75 | CA-06 collections | Tables `ork_battlegame_collection` and `_collection_item` (migration `2026-12-15f`). The collection row carries the same columns `BattleGame::canView` / `visibleWhere` read, so visibility is the games' rules. Members are listed through `visibleWhere` and never counted when hidden. A save by the owner keeps members the owner can no longer see (they are not named and not dropped; the plan editor of D74 drops them). Soft delete (`deleted`), admin `removed`; sharing and every edit of a shared collection run the library's profanity check on title and description. Owner-only writes; 50 collections, 100 games, notes 200. Pages `collections`, `collection/{id}`, `c/{slug}`; a public collection by id is indexable, by link never. |
| D76 | CA-07 feedback | Table `ork_battlegame_play_feedback` (migration `2026-12-15g`), one row per play, written only by the person who logged the play; a save replaces the whole entry and an empty entry deletes the row. Aggregates (`summary`) need 3 plays with feedback (counted through a join on the play, so a play taken back with `play_undo`, which is not modified, drops out); "best with" is the 25th to 75th percentile of player counts on "worked" plays with a count (needs 3), "usually N min" the median of minutes (needs 3; an even count averages the middle two, rounded half up). Notes are returned only by `feedback_mine` to their writer. The game page has no `play_logged` slot (D61), so the script watches the page's own `play_log` answer through a wrapped `fetch` and draws the taps under the "We played this" bar; the panel uses the real `play_logged` slot with the token it last saw in `suggest_filters` / `suggest_row_actions`. |
| D77 | CA-08 hints | Pure `BattleGameHints::for` (six codes, at most one entry each, fixed order). Two refinements of the plan table: `pool_vs_players` divides `players_max` by the team count when one is stated (a team pool is per team) and then says "... players a side"; a count in a zone effect or restriction note is read with `(\d+)\s*-?\s*count`. The game page prints "Design notes" for any viewer, from the fields they can see (the html text stands in for Markdown source they cannot read). The edit page's live panel cannot reach the form's private state (no seam in the core, none added), so the script reads the form's own controls (`bgl-f-<field>`, `bgl-<list><n>-<field>`) and posts a small document to the read-only `hints` action 800 ms after the last change. |
| D78 | CA-09 park prop kit | One table `ork_battlegame_park_kit` (a replace-the-whole-list save, max 60 rows). Any signed-in user reads a park's kit; saving needs `BattleGamePlay::mayLogAt` for that park (the same people who may sign players in), so a kingdom officer can edit too. `BattleGameKit::canRun` is pure: only required props count, need is quantity times 1, the team count or the player count, a blank kit quantity means "some" and covers any need, two props of one kind draw on the same stock, and a missing prop with a substitute is listed but does not make the answer "no". The game page checks against the viewer's home park only; the suggestion panel pre-ticks its props filter from the kit once per park, only when the panel has no props chosen, through the shared suggest slot (no core edit). |
| D79 | CA-10 export | The plan names `BattleGameExport` as pure; its text builders are, and one static method `build($id, $uid, $slug, $format)` reads (canView with the visit's slug, then `BattleGame::get` and `BattleGameLayout::listForGame`, so layouts and private bases follow the existing rules). The raw Markdown columns come from `getRow` after `canView` because `get` withholds them from non-editors; they are text the viewer can already read as HTML. Layouts export as `{name, kind, doc, base: {grid, doc}|null}`; the base's name, address, notes and field id are never written (the base drawing is already stripped of notes by `listForGame`). An unknown format, a hidden game and a missing game all answer the not-found page. The Export menu is a `<details>` of plain links; the small script only closes it. Downloads set `Cache-Control: private, no-store`. PDF is the browser's print of the CA-01 card, so there is no code for it. |
| D80 | CA-07 on the game page uses the `play_logged` slot | Supersedes the wrapped `fetch` in D76. `battlegame-view.js` (a core script) calls `BglSlots.render('play_logged', {play_id, game, park_id, date, uir, csrf}, playBox)` after `play_log` succeeds; it does nothing when no registry exists (no addition on), so the core page is flag-neutral. The feedback script registers for the slot and reads `ctx.uir` / `ctx.csrf` (the suggestion panel still passes neither and uses the token it last saw). | Final pass, review M6 |
| D81 | Real-constructor smoke harness | `tests/Support/bgl_controller_driver.php` dispatches one request in a child process exactly like `orkui/index.php` (real constructor, real action, real `$C->view()`), records PHP warnings, fatals and uncaught throwables; `BattleGameFeaturesRealControllerSmokeTest` (named so the cut scan treats it as frame-level) runs every public route and action of the four controllers for signed-out, player, owner, officer and admin viewers with the additions on and with `BGL_CA_OFF=1`, plus array-valued, oversized and parameterless hostile requests, and asserts every `BattleGame*.tpl` rendered. `Controller_BattleGameXAjax` now loads `BattleGameX` itself (blocker B1). Adding a route or action without a smoke argument fails the test. | Final pass, review B1 |
| D82 | Plan sharing and shared text checks | A plan is shared only with the owner's home park or a park they may log plays at (`mayLogAt`); an unshared plan may name any park. Shared plan titles and every item note, shared collection item notes (on save, raising visibility, making a link), shared pitch/teach text, and park kit notes run `BattleGame::profanityErrors`. A private game's pitch is checked when it is saved shared or linked, not when the game is later made public (no hook in the core `setVisibility`; recorded as a gap). | Final pass, review I2, M1-M3 |
| D83 | Runner undo, restore and saving | `BglRunnerCore.countersOf` / `undoTo`: "Undo last" restores scores, vouchers, pools, players, winner and countdowns only (a countdown that already fired is not revived); clocks, phase, running, finished and fired alerts stay. Only counter changes enter the history. `restore` checks the type of every field. The UI recovers from a failing first render by forgetting the stored run, saves on actions, phase changes, alerts and when hidden (not on idle ticks), and takes the run from another tab on a `storage` event. | Final pass, review I3, I4, M7 |
| D84 | Small corrections | Card and runner GET forms carry a hidden `Route`; `export` is in `ROUTES`; the plan's card link needs both the flag and the `card` route (so it disappears with a CA-01 cut); the feedback threshold counts only entries with a tap; feedback is refused on a game the logger can no longer see; library random draws from a random window of 100 rows across the whole result; collection members are listed with the viewer's own rules, not the collection slug; export JSON drops a credit's kingdom and park ids. | Final pass, review I1, M4, M5, M8, M10, N2, N4, N7 |
| D85 | Game page without DOMPurify (review I-A) | The rules, setup, scoring and variants containers stay empty in the template (D-rule 5.8: Markdown HTML is never echoed). `battlegame-safe.js` (`BglSafe.fill`) uses DOMPurify when loaded, otherwise parses the server's HTML inertly (`DOMParser`) and rebuilds it with `createElement`/`createTextNode` from an allowlist (text, lists, headings, tables, code, links with http, https or mailto only). The edit preview shows the source text. The CA-02 pitch still stays hidden without DOMPurify. |
| D86 | Random pick (review m-1) | A library bigger than the pool: one uniform row of the whole result is drawn and the 100-row page holding it is read, so every game is equally likely; a page emptied by the exclude list moves on to the next, wrapping. |
| D87 | Undo removes feedback (review m-2) | `BattleGamePlay::undo` fires `BattleGameFeatures::fire('play_undone')` through one guarded seam (named in the cut test). The CA-07 block of `BattleGameFeatures::hooks()` registers `BattleGameFeedback::onPlayUndone`, which deletes the entry whether or not the addition is on. Older orphans are still ignored by every read. |
| D88 | Test config switch for the library | `config.test.php` and `config.dev.php` define `BGL_ENABLED` from `BGL_LIB_OFF=1` (default on) so the kill switch can be tested in a child process. `config.dist.php` is unchanged: its default stays `true` (owner decision, see the hand-off launch warning). |
| D89 | Q3 and call 24: a game belongs to a person; only fields may be org-owned | Games may be kept by a player, a park or a kingdom (`owner_type` `player|park|kingdom`, the field ENUM; "person" in the brief is `player`) | Owner decision on return (Q3: "Let park/kingdom own games too", "Build it now") |
| D90 | Owner column `owner_mundane_id` | `owner_type` + `owner_id` are the owner; `owner_mundane_id` keeps its name and means the author; a `player` row with `owner_id = 0` belongs to its `owner_mundane_id` (legacy rule, PHP and SQL); rows without `owner_type` (collections) are their `owner_mundane_id`'s | No rename across 14 code sites and two other tables; the legacy rule makes the deploy window and direct inserts safe |
| D91 | §11.1 "View private: owner only" | Private on an org game means its managers (officers of the org and of the kingdoms above it), read-only ones included for reading; admins still read no private game (Q23) | One rule for games and fields (§6.4 "for an org-owned field, owner means an officer of that org") |
| D92 | Holds: any officer of the scope; fields allow transfer while held | No hold at or below the owning org's level (`holdAllowedFor`); a held game cannot be transferred | Its own officers would hold and release their own game; a transfer could otherwise move a held game out of its holder's reach |
| D93 | Field transfer: player to org only | Games: player → org, org → the acting officer, org → org within the actor's `ownersFor`; never player → player | Hand-over both ways without moving a game to someone who did not ask for it |
| D94 | Save: "not their own" | Only a player-owner is refused; officers may save their org's games | An org game is not "theirs" in the Saved/Mine sense |
| D95 | README §5.13: fixture methods never change | `game()` gains default `owner_type`/`owner_id` (overridable) | Every existing test implied them; new helpers `orgGame`, `completeOrgGame`, `legacyGame` |
| D96 | README §5.9: DOMPurify 3.1.6 from cdnjs with SRI | DOMPurify 3.5.1 vendored in `orkui/template/default/script/js/dompurify/` (not `script/vendor/`: `.gitignore` ignores every `vendor` directory), same-origin with SRI; survey and revised-frontend pages unchanged | Owner decision ("Vendor it into the repo"); newer release with security fixes |
| D97 | — | `BGL_ORG_GAMES` (undefined = on) gates org creates, copies, transfers and the UI, never the read or manage rules | Launch control without handing games to authors |
| D98 | `visibleWhere` default owner test `owner_mundane_id = uid` | Default is `ownerSql` (games); collections pass their own | The default must be the game rule; a forgotten caller fails loudly |
| D99 | Library scopes `all/mine/saved/park/kingdom/public` | Adds `ours` (games the viewer manages through an org) and an `owner=park:N` / `kingdom:N` filter; `park`/`kingdom` scopes and scope routes also list that org's own games (private ones only to its managers) | "My games" vs "Our park's games" |
| D100 | README §5.11: games never log `transfer` | Games log `transfer` (`player #12 -> park #34`); `activity()` adds `to_label`; an org create logs `for park #N` | Hand-over must be auditable |
| D101 | — | `updated_by` column; the page shows "Last edited by" | Several officers edit one game |
| D102 | D65 candidate order and phase 8 ranking | A park's (kingdom's) own games come first and rank +15 (+8) with "This park's own game" | The park's own library is the best first suggestion |
| D103 | Plan Task 2 and 4 order | The migration, `BGL_ORG_GAMES` constants and the `save()` / copy-limit split landed in Tasks 2, 4 and 6 (earlier than the plan's Task 1/7 slots) | The code under test needed them first; nothing was skipped |
| D104 | Plan 'Scan test is skipped until Task 7' | `BattleGameAuthorColumnScanTest` is live from Task 7: every non-comment line naming `owner_mundane_id` in `class.BattleGame.php` / `class.BattleGameLayout.php` carries `// author` or `// legacy owner` on the same line (a marker inside a multi-line SQL string would break the SQL, so those strings are split onto PHP lines) | The top risk of the phase is author-vs-owner confusion; the scan keeps it visible |
| D105 | Addition tests live in `BattleGameFeatures*Test` | The card, export, runner, collection, plan and pitch tests for org games are in `BattleGameFeaturesOrgOwnedTest` | `BattleGameFeaturesCutTest` fails any other file that names an addition's symbols |
| D106 | `BGL_ORG_OFF=1` test runs | `BattleGameOrgOwnedTest` skips itself except `testSwitchedOffRefusesOrgWritesButKeepsTheRules`; the Ajax and smoke classes skip the org write tests; `BGL_LIB_OFF=1` is not a whole-suite switch (it turns the whole library off, so only the smoke class's child processes use it) | An off switch is tested by what it refuses, not by running the on tests with it off |
| D107 | Pitch refusal text | `BattleGamePitch::save` says "Only the game's keepers can change this." for an org game, "owner" for a player's | Officers are not owners |
| D108 | Game page share panel | The radio list comes from `BattleGame::shareOptions` (the owner's own park and kingdom names for an org game, the caller's home for a player's) through `BattleGame::visibilityOptions` | One list for server and page |
| D109 | Holds on park- and kingdom-kept fields | `holdLevelFor` is shared by games and fields, so D92 applies to fields too: a park officer cannot hold their own park's field at `park`, a kingdom officer not their own kingdom's at `kingdom`; the kingdom above (or `parent`, `admin`) still can. Player-kept fields keep every level. Found in review 11 (m-1): phase 11 changed this by side effect; it is kept on purpose and pinned by `BattleGameFieldTest::testOrgFieldOfficersCannotHoldTheirOwnField` | Same reasoning as D92: its own officers would hold and release their own base, and they already manage who sees it |
| D110 | Transfer to "Me" | `transfer()` reads `player` with `owner_id` 0 as the caller, as create and copy already do (`resolveOwner`); any other player id is still refused | The page posts 0 for "Me (a personal game)"; requiring the uid made "take it back" fail from the page (review 11, I-1) |
| D111 | Save under the lock | `save()` reads the whole game row `FOR UPDATE` and re-checks `status`, `canView` and `isPersonalOwner` on it before the INSERT | A transfer to the saver could commit between the first read and the lock and leave the new keeper a bookmark of their own game (review 11, m-2) |
| D112 | Owner filter control | "Our games" draws a "Kept by" select (`name="owner"`, value `type:id`) when the viewer keeps games for more than one park or kingdom; with one org, or off the tab, only the hidden input of an already-set filter remains | Nothing on any page produced `owner=park:N` before (review 11, m-5; plan Task 9) |
| D113 | `ownerRef` and legacy rows | A player row is "legacy" (owner is the author) only when `owner_id` is exactly 0, as `personalOwnerSql` reads it | The PHP and SQL rules disagreed on a negative id (review 11, n-1) |

## 9. Definition of done (each phase)

A phase is done when all of these hold:

1. Every task's checklist is ticked and each task is its own commit on
   `feature/battle-game-library` (pushed only to that branch, no pull request).
2. `php -l` passes on every PHP file the phase touched.
3. The phase's own PHPUnit files pass, and the whole unit suite passes
   (`--testsuite unit`). The integration files the phase added pass against the local DB (§2).
   Any test the phase could not run is named in the final report with the reason.
4. `npm run test:js` passes.
5. The Playwright spec for the phase exists and type-checks (`npx tsc --noEmit -p .` is not
   configured; instead `node -e "require('fs').readFileSync('tests/e2e/battle-game-library.spec.ts')"`
   and a careful read). It was not run in this container; say so.
6. No `alert(`, `confirm(`, `prompt(` (without the `ork` prefix) or `title="` tooltip in new
   files: `grep -nE "(^|[^a-zA-Z])(alert|confirm|prompt)\(|title=\"" <new files>` finds nothing
   that is not `orkConfirm` / `orkAlert` / a `<title>`.
7. Every echo in new templates is escaped (`grep -n "<?=" <tpl>` reviewed line by line).
8. No new class is on the `JsonServer` list; `class.Authorization.php` is not staged.
9. The acceptance criteria in the phase plan all hold, each checked by a named test or a
   described manual check.
10. A final report lists: commits, tests run and their counts, tests not run and why, spec
    deviations added (with their D-number added to §8 of this README in the same branch), and
    anything to verify at runtime on the docker stack.

## 10. Things only the docker stack can verify (collect them in each final report)

- The migration applied to `ork` and `ork_test` via `docker exec` and `docker restart ork3-php8-app`.
- Pages render inside `default.theme` without PHP warnings (`curl … | grep -ci 'warning\|fatal'`).
- The Playwright specs, with the local mirror accounts (`Emily_BH`, `Dex_FF`, `Carter_EtH`,
  `loulee`, `admin`, password `password`, local only).
- Dark theme and 390 px layout by eye.

## 11. Corrections the phase 5 to 10 plans must apply (they were written before this README)

Builders of phases 5 to 10 apply these over their plan text (this README wins):

1. **Template and route name.** There is no `BattleGame_view.tpl` and no `BattleGame/view/{id}`
   (D1). Read every mention in phases 6, 7, 8 and 9 (`BattleGame_view.tpl`, "rendering
   `BattleGame/view`", slot sites `game_view_*`) as `BattleGame_game.tpl` / `BattleGame/game/{id}`.
   Slot *names* such as `game_view_top` stay as written.
2. **Not-found page.** There is no standard not-found page (D9). Phase 9's "render the standard
   not-found page" for a switched-off route means: set `$this->data['Error'] = 'Not found.'`
   and `no_index`, and render the controller's template, which shows the error.
3. **Catalogue constants.** Phase 1 does *not* define `CELL_FT`, `FIELD_ELEMENT_TYPES`,
   `SITE_RULES` or `LAYOUT_ELEMENT_TYPES`; phases 5 and 6 add them exactly as their plans say
   (§7 ownership table). Phase 1 *does* define `TEAM_COLORS` with a different shape and keys
   than phase 6's fallback: phase 6 keeps phase 1's (`red`, not `vermillion`) and reads
   `['light']`, `['dark']`, `['shape']`; its `mapCatalog()` `team_colors` entry is built from it.
4. **LIMITS keys.** Phase 5's and 6's keys are added by those phases (none exists before).
   Phase 8's `suggest_stretch_pct` and `suggest_stretch_min` already exist from phase 2 with the
   same values; phase 8 adds only `suggest_recent_days`, `suggest_recent_mild_days`,
   `suggest_candidates`.
5. **Nested transactions.** Phase 6 refers to "the shared depth-counted helpers". None exist;
   follow §5.12 "Transactions across classes" (callees never begin or commit).
6. **Seam names.** Phase 6 fills `BattleGame::layoutRefsCleared($gameId, $gone)` and
   `BattleGame::copyLayouts($fromId, $toId, $maps)` (§5.12) by delegating to its
   `onGameRowsDeleted` / `copyForGame`; it does not add new call sites in `update()` / `copy()`.
   `update()` already returns `layout_refs_cleared`; phase 6 adds `layouts_needing_review`.
7. **Viewer.** `BattleGame::viewer()` returns the full §5.7 array; phase 5's list
   (`uid, park_id, kingdom_id, parent_kingdom_id, is_admin, via_slug`) is a subset and correct.
   Use `officer_park_ids` / `officer_kingdom_ids` from it rather than new `HasAuthority` loops.
8. **`search` signature** is `search(array $viewer, array $filters, int $offset = 0, int $limit = 25)`
   (phase 9 CA-03 calls it so; `limit` is capped at `LIMITS['page_size_max']` = 100).
9. **`BattleGameSuggest::rank` return shape** from phase 2 is already phase 8's
   (`['great' => [], 'fits' => [], 'stretch' => [], 'unknown_count' => int]`, rows = card +
   `why`, `note`, `score`); phase 2's `ctx` keys are `reeves_in_count` and `minutes`; phase 8
   adds `park_id`, `kingdom_id` and the per-game `last_played_days` / `on_park_field` inputs.
10. **Fixtures.** `BattleGameFixture` is defined in §5.13. Phase 5's `BattleGameFieldFixture`
    uses it for org rows; phase 8's `AttendanceFixture` must not redefine `park()`/`player()` if a
    test class also uses `BattleGameFixture` (name its helpers `attendancePark()` etc., or reuse).
11. **Runbook.** Phase 5's runbook assumes the docker sandbox and plain `composer install`.
    In this container use §2 (`--ignore-platform-reqs`, local MariaDB on 19307, schema-only
    compose). Integration tests that *skip* are not passes.
12. **CSRF pin test** is `tests/Unit/BattleGamePureTest.php` (§5.14).
13. **Commit prefix** is `Battle games: ` (§5.1).
14. **Activity `subject_type`** is `ENUM('game','field')` from phase 1's migration, so phase 5
    needs no `ALTER` for it.
