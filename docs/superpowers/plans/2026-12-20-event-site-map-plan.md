# Event Site Map Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An organiser uploads a site map picture for an event occurrence, drops labelled markers on it (stored as X/Y percentages), and those labels become places that the schedule form offers, the schedule list links to, and the typed-schedule grammar recognises ("4pm Tournament at Main Fighting Field").

**Architecture:** A new domain class `EventSiteMap` (two new tables, all SQL) is reached only through `orkui/model/model.EventSiteMap.php` and four new `EventAjax` actions. The page reads the map through the existing `EventPlanning::GetOccurrencePageData` gate and gets it as a JSON block `#esm-data`. The client is plain DOM over an `<img>`, with markers placed by `left:x%; top:y%`. Pure geometry goes in `esm-core.js`; place matching and the grammar tiers go in the existing `evb-core.js`. One shared JSON fixture keeps the PHP and JS `placeKey` and place grouping in step.

**Tech Stack:** PHP 8 (Yapo2/MariaDB, GD, exif), plain-PHP `.tpl` templates, vanilla JS (UMD modules tested by `node --test`), Playwright, Font Awesome 7.0.1 Free.

**Spec:** `docs/superpowers/specs/2026-12-20-event-site-map-design.md`. Executors read both documents. Where this plan and the spec disagree, **this plan wins**: it carries the corrections below.

---

## Corrections to the design doc (verified against the code at `65e45f688`)

1. `tnPositionAcFixed` is at `revised.js` **213**, not 258.
2. `knConfirm(message, onConfirm, title)` (`revised.js` 7528) has **one** confirm action. The three-way "Keep markers / Remove all markers / Cancel" replace dialog cannot use it. Task 11 builds a small in-page dialog for it. Two-way confirms (delete marker, remove map) do use `knConfirm`. Its overlay `#kn-confirm-overlay` is on the event page (tpl 2860), so its native `confirm()` fallback never fires there.
3. **JSON gateway rule, exact form.** `JsonServer::IsExposed` (`class.JsonServer.php` 320-340) exposes any **public** method whose **first parameter is literally named `$request`**, static methods included. `validate_method` (459) then refuses names that start lower-case or contain `_`. A helper is safe when its name starts lower-case **and** its first parameter is not named `$request`. The rule "token-free helpers need `_`" is incomplete: a lower-case name is enough to refuse dispatch, and the parameter name is what `IsExposed` checks.
4. `Event::DeleteEvent` (1306) refuses outright when the event still has occurrences, so it never needs site-map file cleanup. Only `Event::DeleteEventDetail` (1069; deletes at 1110 via `$this->detail->delete()`) needs it.
5. `unlinkFilesForDetails` cannot read tokens after the rows have cascaded away. It **globs** `<dir>/<%06d detailId>-*` instead, which needs no row.
6. `rollbackCopiedEvent` (4154) needs **no change**. The site-map copy runs after the schedule step, beside the banner copy (2782-2793), which is after the last rollback call. Any rows would cascade with the detail anyway.
7. `controller.EventAjax::create_with_copy` (909) passes `Modules` JSON through untouched (923-961), so it needs **no change**. Only the domain, the two dialogs' tpl files and `revised.js` change.
8. **This worktree is `.claude/worktrees/event-site-map`, not `.worktrees/<name>`.** The canonical `wtproxy.py` hard-codes `/.worktrees/`. `HTTP_ASSETS` is `/assets/`, which the proxy passes through to the **main checkout's** `assets/`, so uploaded maps would 404. The recipe in "Local serving" patches both.
9. PHPUnit from this worktree is `../../../vendor/bin/phpunit` (three levels up), not `../../vendor`.
10. `core.hooksPath` points at the **main checkout's** `.githooks`. The pre-commit hook's JS step skips itself in a worktree (no `node_modules`), and a hook edit made here has no effect until merge. Every task runs its JS tests explicitly.
11. Host PHP has `intl`; the container does not. A test passing on the host does not prove `Normalizer` is unused. Never use `Normalizer`, `intl` or `transliterator_*`.
12. `parseOne` claims the location at `evb-core.js` **1638**, after times and tags. Design tier 1 ("runs before times") is a **new claim step** placed after the leads loop (ends ~1513) and before `relativeDays` / `claimSpan` (1518-1519). Tiers 3-6 stay at 1638.
13. `#2` is tokenised as kind `tag` (`TOKEN_KINDS` 448), and category tags are claimed at 1625. Tier 1 runs earlier, so it may consume a tag token only when `resolveCategoryTag(value)` is falsy.
14. `tokenize(text, staff)` is called at 1402 and 1495. Tier 2 (`@place`) needs a third argument. The 1402 call keeps two arguments.
15. What's New: `3.5.8 Dragon II` shipped with `WHATS_NEW_VERSION` `2026-12-03`. There is no open release entry, so Task 15 is gated on the owner (see Decisions).
16. All 33 FA classes in spec 6.6 exist in the 7.0.1 `all.min.css` the site loads (checked by fetching it), and `fa-triangle` does not. The spec is right.
17. `tests/Unit/DataSetClearLintTest.php` statically enforces a `Clear()`/`SetData()` before every `DataSet()` in `system/lib/ork3/`, so the new class must pass it.
18. `Version` (row `modified`) is a `'YYYY-MM-DD HH:MM:SS'` **string**, not a number. Every other numeric field is a number.
19. `tests/e2e/README-auth.md` suggests `admin`/`password`. That conflicts with the project rule never to sign in as the owner's accounts. E2E runs use a dedicated test account (see Task 14).
20. Local `ork` has `binlog_format=MIXED`; the spec's STATEMENT caution is a production release check only.

## Decisions for the owner (defaults applied; veto any)

- **D1.** Task 15 (What's New item) is **skipped by default**: no release is open. If the owner opens 3.5.9, run Task 15 with the copy given there.
- **D2.** Tasks 12 (pinch zoom) and 13 (use a past event's map) are **optional**. Default: build both. Drop 12 if real-phone pinch is unreliable (spec 6.8).
- **D3.** E2E needs a **dedicated test account** with event-edit authority on a test event, and a running worktree proxy. Executors cannot create the account without the owner's go-ahead for additive SQL on the local `ork` DB. If no account is provided, Task 14's editor specs skip (the spec file reads env vars, as the board spec does).
- **D4.** The template calls `EventSiteMap::placeKey()` and `EventSiteMap::iconFor()` directly. Both are pure static functions with no SQL, and the template already does this with `Event::DefaultAttendanceDate` (tpl 240). Veto it to have the controller precompute instead.

---

## Rules for every task (each implementer must obey all of these)

**Layers and templates**
- SQL lives **only** in `system/lib/ork3/` classes. Controllers call `orkui/model/` only, and models call the domain. No SQL in controllers, models or templates.
- `.tpl` files are **plain PHP** (`<?= ?>`, `<?php if: ?>`). There is no Smarty: `{$var}` renders literally.
- CRM templates live in `orkui/template/revised-frontend/`. **Never** add or edit files under `orkui/template/default/`.
- Controller session: `$this->session->user_id`, `$this->session->token`.

**Database (Yapo2)**
- Call `$this->db->Clear()` before **every** raw `DataSet()` / `Execute()` / `ExecuteChecked()`. `DataSet()` returns a cursor: call `->Next()` before reading fields. (`DataSetClearLintTest` enforces this.)
- Writes use `ExecuteChecked()` (returns bool), never `Execute()`. Check reads with a `resultSucceeded()`-style test of `$r->__ERROR[0][1]` (`'00000'` or null = ok), because `db->query` never returns false.
- Bind text values by name: `$this->db->colname = $value;` then use `:colname` in the SQL (as `insertScheduleItem`, `class.EventPlanning.php` 3086-3095). Yapo **drops `null`** bindings, so assign `''` for NOT NULL text and write a literal `NULL` in the SQL for a nullable column you want null.
- `mysql_real_escape_string()` is a **no-op** here. Cast ids with `(int)`; validate keys and tokens with regexes. Never interpolate request text into SQL.
- Transactions are on the shared `$DB` (`YapoMysql`): `BeginTrans` / `CommitTrans` / `RollbackTrans` (`class.YapoMysql.php` 218/230/249), plus `InTrans()`. Every `Ork3` subclass shares one connection, so `EventPlanning` methods called inside an `EventSiteMap` transaction run in it.
- `lastInsertId()` is unreliable after a duplicate key. Read a row back by its unique key.
- New tables need no php-fpm reload, but **any `ALTER TABLE … ADD COLUMN`** does: Yapo caches column lists in APCu for 24 h. This plan adds no columns. If a fix ever does, ask the controller to restart the app container (`docker restart ork3-php8-app`); do not do it yourself.
- Never use `Normalizer` / `intl` (the container lacks it).

**JSON gateway**
- Every `public` method whose first parameter is named `$request` is callable anonymously through `orkservice/Json`. Such methods must check the token (`Ork3::$Lib->authorization->IsAuthorized($request['Token'])`) and the permission themselves.
- Helpers must start **lower-case** and must **not** name their first parameter `$request`.

**UI**
- Dark mode through `html[data-theme="dark"] …` rules. Check computed styles (`getComputedStyle`) in **both** themes. `orkui.css` global `h1–h6` / `input` / `button` rules beat plain class selectors. The site's dark input rule carries `#theme_container`, so match it (`event-board.css` 421-423).
- Tooltips: `data-tip="…"`, **never** `title=`. In Actions columns, anchor them to the right.
- **No** native `alert` / `confirm` / `prompt` (they freeze Chrome automation). Use `knConfirm(message, onConfirm, title)` or an in-page dialog. `beforeunload` is the one allowed browser prompt (the board does the same).
- Font Awesome **7.0.1** Free, solid style (`fas`). Use only the classes listed in Task 1.
- Tabular data uses DataTables. Nothing in this feature is a data table: the places list is a `<details>` list, not a table, so the rule does not apply. Do not add a `<table>`.
- Dates and times are human-readable, e.g. `Sat 4:00 PM`, as the schedule list prints them. No raw `YYYY-MM-DD HH:MM:SS` in the UI.
- Focus ring: `var(--evb-ring)`. Honour `prefers-reduced-motion`.

**Git** (several agents share one index)
- **Never stage `system/lib/ork3/class.Authorization.php`.** Never `git add -A` or `git add .`. Stage **explicit paths** only.
- Before committing, run `git diff --cached --stat`. If a file you do not own is staged, **wait** and retry; do not unstage it.
- `git add` with one missing path stages nothing. Never hide its stderr. Run `git status --short` after.
- Never `git stash`. Run git commands as single plain commands; no compound shell lines containing `git`.
- Every commit message ends with the line:
  `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`
- PHP formatting: before staging PHP, run
  `php tools/php-cs-fixer/php-cs-fixer.phar fix --config=.php-cs-fixer.dist.php --path-mode=intersection <your php files>`
  (PHP CS Fixer 3.95.4; the pre-commit hook runs the same command). Write new PHP with 4-space indents. In an existing tab-indented file, keep the file's own indentation.

**Testing commands** (run from the worktree root `/Users/averykrouse/GitHub/ORK-tobias/ORK3-tobias/.claude/worktrees/event-site-map`)
- PHP: `ENVIRONMENT=TEST php -d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=/tmp/esm-phpunit <file or --filter>`
- JS: `node --no-maglev --test tests/js/<file>.test.js`. Always pass `--no-maglev`: Node 26's V8 Maglev miscompiles hot numeric loops.
- During the build run only your task's tests plus `tests/js/evb-core.*.test.js` when you touch `evb-core.js`. The full suites run in Task 16.

**Owned files.** Each task lists the files it **owns**. Do not modify any other file. If you need a change elsewhere, stop and report it.

---

## File map

| File | Status | Owner task |
|---|---|---|
| `db-migrations/2026-12-20-event-site-map.sql` | new | 0 |
| `tools/ork-db/manifests/migration-classification.json5` | modify | 0 |
| `config.dist.php`, `config.dev.php`, `config.test.php` | modify | 0 |
| `.gitignore`, `assets/event-sitemap/.gitkeep` | modify / new | 0 |
| `tests/bootstrap.php` | modify | 0 |
| `.githooks/pre-commit` | modify (path regex) | 0 |
| `tests/fixtures/site-map/place-keys.json` | new | 0 |
| `system/lib/ork3/class.EventSiteMap.php` | new | 1 (create), then 4, 5, 8, 13 append |
| `tests/Unit/EventSiteMapPureTest.php` | new | 1 |
| `orkui/template/revised-frontend/script/event-site-map/esm-core.js` | new | 2 |
| `tests/js/esm-core.geometry.test.js`, `tests/js/esm-core.label.test.js` | new | 2 |
| `orkui/template/revised-frontend/script/event-board/evb-core.js` | modify | 3 |
| `tests/js/evb-core.places.test.js` (+ edits to existing `tests/js/evb-core.*.test.js` only for the two deliberate changes) | new | 3 |
| `tests/Integration/EventSiteMapTest.php` | new | 4, then 5, 8, 13 append |
| `tests/Support/EventSiteMapImages.php` | new | 4 |
| `system/lib/ork3/class.EventPlanning.php` | modify | 5 (relabel), 6 (page data), 8 (copy) |
| `orkui/model/model.EventSiteMap.php` | new | 6 (13 appends) |
| `orkui/controller/controller.EventAjax.php` | modify | 6 (13 appends) |
| `orkui/controller/controller.Event.php` | modify | 6 |
| `tests/Unit/EventSiteMapExposureTest.php` | new | 6 |
| `orkui/template/revised-frontend/Eventnew_index.tpl` | modify | 6, then 7, then 10 |
| `orkui/template/revised-frontend/script/event-site-map/esm-view.js` | new | 7 (12 appends) |
| `orkui/template/revised-frontend/style/event-site-map.css` | new | 7, then 9, then 11 |
| `system/lib/ork3/class.Event.php` | modify | 8 |
| `orkui/template/revised-frontend/Kingdomnew_index.tpl`, `Parknew_index.tpl` | modify | 8 |
| `orkui/template/revised-frontend/script/revised.js` | modify | 8 (copy dialogs), then 10 (schedule form) |
| `orkui/template/revised-frontend/script/event-site-map/esm-edit.js` | new | 9, then 11, then 13 |
| `orkui/template/revised-frontend/script/event-board/evb-edit.js`, `evb-entry.js`, `evb-view.js` | modify | 10 |
| `orkui/template/revised-frontend/style/event-board.css` | modify | 10 |
| `tests/e2e/event-site-map.spec.ts`, `package.json` | new / modify | 14 |
| `orkui/whats_new_content.php` | modify (gated) | 15 |

## Waves

| Wave | Tasks | Parallel-safe? |
|---|---|---|
| 0 | T0 Foundations | serial |
| 1 | T1 PHP pure core · T2 `esm-core.js` · T3 grammar in `evb-core.js` | **all three parallel** (disjoint files) |
| 2 | T4 image, remove map, `forOccurrence` | serial (needs T1) |
| 3 | T5 markers and rename | serial (needs T4, same class file) |
| 4 | T6 page plumbing (gate, model, AJAX, controller, `#esm-data`) | serial (needs T5) |
| 5 | T7 viewer · T8 copy and delete | **parallel** (disjoint files) |
| 6 | T9 editor core · T10 schedule integration | **parallel** (T9: `esm-edit.js`, css; T10: tpl, `revised.js`, `evb-*.js`, `event-board.css`) |
| 7 | T11 upload, replace, remove · T12 pinch (optional) | **parallel** (T11: `esm-edit.js`, css; T12: `esm-view.js`) |
| 8 | T13 past event's map (optional) · T14 Playwright spec | **parallel** (T13: class, AJAX, model, `esm-edit.js`, integration test; T14: `tests/e2e`, `package.json`) |
| 9 | T15 What's New (gated, D1) · T16 final verification · T17 code review | serial: 16, then 17 |

## Review Focus

Failure modes the spec implies that are most likely to bite, each pinned to a test in its owning task:

1. **A stale reply moves a marker backwards.** A slow reply to an older drag arrives after a newer one; the marker must stay at the newer position. Test: `esm-core.geometry.test.js › "stale replies are ignored"` (T2: `isStaleReply`) and the e2e check in T14.
2. **The grammar steals a title word.** "Hands on Archery", "Open Tavern" and "Court at 6" must keep their titles and get no location even when those places exist. Test: `evb-core.places.test.js › "titles keep their words"` (T3).
3. **An upload refusal leaves the event without a map.** A replace that fails at any step (type, size, pixel count, DB write) must leave the old row and files intact and leave no stray files. Test: `EventSiteMapTest::testFailedReplaceKeepsOldMapAndNoStrayFiles` (T4).
4. **A rename rewrites text it should not.** Rows that name the place by an alias, rows of another occurrence, and renames while a same-named marker remains must not change. Test: `EventSiteMapTest::testRenameLeavesAliasTextOtherOccurrencesAndSharedNamesAlone` (T5).
5. **A label passes the image edge at an extreme box size.** Labels wider than the box, a box shorter than icon plus label, points exactly at 0 and 100. Test: `esm-core.label.test.js › "grid sweep stays inside"` (T2), covering W in {60, 320, 1280} and H in {40, 200, 900}.

---

## Shared contracts (read by many tasks)

### Server shapes (PHP, from `EventSiteMap::forOccurrence`)

```
[
  'Map'       => null | ['Url' => string, 'SmallUrl' => ?string, 'Width' => int, 'Height' => int, 'Version' => string],
  'Pois'      => list<['Id' => int, 'Label' => string, 'Aliases' => list<string>, 'Icon' => string,
                       'Color' => string, 'X' => float, 'Y' => float, 'Version' => string]>,   // ORDER BY event_sitemap_poi_id
  'Places'    => list<['Name' => string, 'Key' => string, 'Aliases' => list<string>, 'Icon' => string,
                       'Color' => string, 'PoiIds' => list<int>]>,
  'PlaceKeys' => array<string key, string Name>,
]
```

### Client shape (`#esm-data`, also `EvConfig.siteMap`), built by `EventSiteMap::clientData($siteMap, $canEdit)`

```
{ canEdit: bool,
  map:   null | { url, smallUrl /* or null */, width, height, version },
  pois:  [ { id, label, aliases: [], icon, color, x, y, version } ],
  catalogue: { groups: [ { key, label, icons: [ { key, fa, style, anchor, color, suggest, name } ] } ],
               colors: [ { key, hex, name } ] },
  limits: { pois: 150, label: 60, aliases: 5, alias: 40, uploadBytes: 921600, maxEdge: 2400 } }
```

**Contract:** whoever changes markers **replaces** `EvConfig.siteMap.pois` with a new array (never mutates it in place), then fires `document.dispatchEvent(new CustomEvent('esm:changed', { detail: { pois } }))`.

### AJAX (POST only, header `X-Requested-With: XMLHttpRequest` required, `UIR + 'EventAjax/<action>/<eventId>/<detailId>'`)

| Action | Body | Reply |
|---|---|---|
| `sitemap_image` | multipart `Image` (file), `Markers` (`keep`\|`clear`) | `{status:0, siteMap:{map, pois}}` |
| `sitemap_remove` | none | `{status:0}` |
| `sitemap_poi_save` | `ClientKey` (add) or `Id` + optional `Seen` (update); any of `Label`, `Aliases` (JSON array string), `Icon`, `Color`, `X`, `Y` | `{status:0, poi, relabeled}` · `{status:0, conflict:true, poi}` · `{status:0, gone:true}` |
| `sitemap_poi_delete` | `Id` | `{status:0, inUse}` |

Status codes: 0 ok, 1 refused (`error` text), 3 not allowed, 5 not signed in. A missing or wrong `X-Requested-With` header gets `{status:1, error:'Bad request.'}`.

### Shared fixture `tests/fixtures/site-map/place-keys.json`

Written in Task 0 (full content there). Read by T1 (PHP) and T3 (JS).

---

### Task 0: Foundations (migration, config, fixture, hook path)

**Owns:** `db-migrations/2026-12-20-event-site-map.sql`, `tools/ork-db/manifests/migration-classification.json5`, `config.dist.php`, `config.dev.php`, `config.test.php`, `.gitignore`, `assets/event-sitemap/.gitkeep`, `tests/bootstrap.php`, `.githooks/pre-commit`, `tests/fixtures/site-map/place-keys.json`

**Interfaces — Produces:** tables `ork_event_sitemap`, `ork_event_sitemap_poi`; constants `DIR_EVENT_SITEMAP`, `HTTP_EVENT_SITEMAP`; the fixture.

- [ ] **Step 1: Write the migration** `db-migrations/2026-12-20-event-site-map.sql`, exactly the two `CREATE TABLE IF NOT EXISTS` statements in spec §6.1 (table names `ork_event_sitemap` and `ork_event_sitemap_poi`, constraint names `fk_esm_detail` and `fk_esm_poi_map`), preceded by this header comment:

```sql
-- Event site map: one picture per occurrence (ork_event_sitemap) and its labelled
-- markers (ork_event_sitemap_poi), positions as percentages of the image.
-- New names on purpose: a local DB may still hold ork_event_site_map from the
-- unmerged feature/event-site-details branch. DDL only, idempotent. Deploy before code.
```

- [ ] **Step 2: Apply it to both databases and verify**

```bash
docker exec -i ork3-php8-db mariadb -u root -proot ork < db-migrations/2026-12-20-event-site-map.sql
docker exec -i ork3-php8-test-db mariadb -u root -proot ork_test < db-migrations/2026-12-20-event-site-map.sql
docker exec ork3-php8-test-db mariadb -u root -proot ork_test -N -e "SHOW TABLES LIKE 'ork_event_sitemap%'"
```
Expected: `ork_event_sitemap` and `ork_event_sitemap_poi`. Run the same `SHOW TABLES` on `ork3-php8-db … ork` and expect the same two names (the old `ork_event_site_*` tables may also be listed; leave them alone).

- [ ] **Step 3: Classify the migration.** Append the entry after `2026-12-05-account-recovery.sql`, adding a comma to the previous line:

```json5
    "2026-12-20-event-site-map.sql": { "class": "S", "render": "full", "notes": "Event site map: ork_event_sitemap (one picture per occurrence: ext, token, width, height) and ork_event_sitemap_poi (label, aliases, icon, color, x_pct/y_pct DECIMAL(6,3), client_key); CREATE TABLE IF NOT EXISTS, DDL only, idempotent" }
```
Verify: `bin/ork-db drift-check` run **alone** (never `bin/run-ork-db-checks.sh` and never the `phpunit.ork-db.xml.dist` suite: both redeploy `ork_test`). Expected: no "unclassified" line naming `2026-12-20-event-site-map.sql`, and no JSON5 parse error. Record any other pre-existing drift lines in the commit body without acting on them.

- [ ] **Step 4: Config constants.** Next to the `SURVEY_IMAGE` lines in each file:
  - `config.dist.php`: `define('HTTP_EVENT_SITEMAP', HTTP_ASSETS . 'event-sitemap/');` and `define('DIR_EVENT_SITEMAP', DIR_ASSETS . "event-sitemap/");`
  - `config.dev.php`: the same two lines.
  - `config.test.php`: `define('HTTP_EVENT_SITEMAP', HTTP_ASSETS . 'event-sitemap-test/');` and `define('DIR_EVENT_SITEMAP', DIR_ASSETS . "event-sitemap-test/");`

- [ ] **Step 5: `.gitignore` and folder.** After the survey lines (75-78) add:

```
assets/event-sitemap/*
!assets/event-sitemap/.gitkeep
# PHPUnit's site map folder (config.test.php) — created by tests/bootstrap.php
assets/event-sitemap-test/
```
Create an empty `assets/event-sitemap/.gitkeep`.

- [ ] **Step 6: Bootstrap guard.** In `tests/bootstrap.php`, directly after the `DIR_SURVEY_IMAGE` block (ends ~line 90), add the same guard for `DIR_EVENT_SITEMAP`. It refuses (`fwrite(STDERR, "config.test.php points DIR_EVENT_SITEMAP at the dev assets/event-sitemap/ folder; use assets/event-sitemap-test/.\n"); exit(1);`) when `rtrim(DIR_EVENT_SITEMAP,'/') === rtrim(DIR_ASSETS,'/') . '/event-sitemap'`, and otherwise `mkdir(…, 0775, true)` when the folder is missing.

- [ ] **Step 7: Hook path.** In `.githooks/pre-commit` line 54, change the regex to
  `'^(orkui/template/revised-frontend/script/event-board/|orkui/template/revised-frontend/script/event-site-map/|tests/js/)'`, and update the comment at lines 7-8 to mention `script/event-site-map/`.

- [ ] **Step 8: Write the shared fixture** `tests/fixtures/site-map/place-keys.json` exactly:

```json
{
  "keys": [
    ["Main Fighting Field", "main fighting field"],
    ["  the MAIN  fighting-field. ", "main fighting field"],
    ["Feast Hall #2", "feast hall 2"],
    ["A&S Pavilion", "a and s pavilion"],
    ["Troll's Bridge", "trolls bridge"],
    ["Troll\u2019s Bridge", "trolls bridge"],
    ["Privies (north)", "privies north"],
    ["!!!", ""],
    ["", ""],
    ["The", "the"],
    ["the  the field", "the field"],
    ["Theatre Lawn", "theatre lawn"],
    ["Caf\u00e9 Tent", "caf\u00e9 tent"],
    ["9 Acres", "9 acres"],
    ["Hall\t#2\n", "hall 2"]
  ],
  "grouping": {
    "pois": [
      { "id": 1, "label": "Main Fighting Field", "aliases": ["Battlefield"], "icon": "cat-bg", "color": "" },
      { "id": 2, "label": "Restrooms", "aliases": [], "icon": "site-restroom", "color": "" },
      { "id": 3, "label": "restrooms", "aliases": ["Privies", "privies"], "icon": "site-restroom", "color": "blue" },
      { "id": 4, "label": "Troll", "aliases": ["Gate"], "icon": "site-gate", "color": "" },
      { "id": 5, "label": "Feast Hall", "aliases": ["Hall"], "icon": "cat-feast", "color": "" },
      { "id": 6, "label": "Court Field", "aliases": ["Hall"], "icon": "cat-court", "color": "" },
      { "id": 7, "label": "Gate", "aliases": [], "icon": "shape-flag", "color": "red" },
      { "id": 8, "label": "6", "aliases": [], "icon": "shape-pin", "color": "" }
    ],
    "places": [
      { "name": "Main Fighting Field", "key": "main fighting field", "aliases": ["Battlefield"], "icon": "cat-bg", "color": "", "poiIds": [1] },
      { "name": "Restrooms", "key": "restrooms", "aliases": ["Privies"], "icon": "site-restroom", "color": "", "poiIds": [2, 3] },
      { "name": "Troll", "key": "troll", "aliases": ["Gate"], "icon": "site-gate", "color": "", "poiIds": [4] },
      { "name": "Feast Hall", "key": "feast hall", "aliases": ["Hall"], "icon": "cat-feast", "color": "", "poiIds": [5] },
      { "name": "Court Field", "key": "court field", "aliases": ["Hall"], "icon": "cat-court", "color": "", "poiIds": [6] },
      { "name": "Gate", "key": "gate", "aliases": [], "icon": "shape-flag", "color": "red", "poiIds": [7] },
      { "name": "6", "key": "6", "aliases": [], "icon": "shape-pin", "color": "", "poiIds": [8] }
    ],
    "placeKeys": {
      "main fighting field": "Main Fighting Field",
      "battlefield": "Main Fighting Field",
      "restrooms": "Restrooms",
      "privies": "Restrooms",
      "troll": "Troll",
      "feast hall": "Feast Hall",
      "court field": "Court Field",
      "gate": "Gate"
    }
  }
}
```

The rules this fixture pins: a place is a key; its name, icon and colour come from its lowest-id marker. Its aliases are the union of its markers' aliases, de-duplicated by key, first spelling kept, own key excluded. `placeKeys` is labels first. An alias key claimed by two different places (`hall`) is dropped. An alias whose key is already a label (`gate`) keeps the label's place. A key made only of digits and spaces (`6`) is never in `placeKeys` but is still a place.

- [ ] **Step 9: Commit**

```bash
git add db-migrations/2026-12-20-event-site-map.sql tools/ork-db/manifests/migration-classification.json5 config.dist.php config.dev.php config.test.php .gitignore assets/event-sitemap/.gitkeep tests/bootstrap.php .githooks/pre-commit tests/fixtures/site-map/place-keys.json
git diff --cached --stat
git commit -m "Event site map: tables, config folders, shared place-key fixture" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```

---

### Task 1: `EventSiteMap` pure core (keys, catalogue, validation, grouping, client shape)

**Owns:** `system/lib/ork3/class.EventSiteMap.php` (create), `tests/Unit/EventSiteMapPureTest.php`

**Interfaces — Produces** (all on `class EventSiteMap extends Ork3`; names exact, later tasks rely on them):

```php
public const MAX_POIS = 150; public const LABEL_MAX = 60; public const ALIAS_MAX = 40; public const ALIASES_MAX = 5;
public const IMAGE_MAX_BYTES = 2097152; public const IMAGE_MAX_EDGE = 2400; public const IMAGE_SMALL_EDGE = 1200;
public const IMAGE_MAX_PIXELS = 24000000; public const UPLOAD_BUDGET_BYTES = 921600;
public static function placeKey(string $text): string
public static function markerCatalogue(): array            // ['groups' => [...], 'colors' => [...]] (client key names, lower-case)
public static function iconFor(string $key): array         // a catalogue icon entry; unknown key -> the 'shape-pin' entry
public static function isIconKey(string $key): bool
public static function isColorKey(string $key): bool       // '' is valid
public static function colorHex(string $key): string       // '' when $key is '' or unknown
public static function buildPlaces(array $pois): array     // ['Places' => list, 'PlaceKeys' => map]; $pois in server Poi shape
public static function normalizePoiFields(array $in, bool $isAdd): array   // [?string $error, array $fields]
public static function exifOps(int $orientation): array    // ['rotate' => int (GD CCW degrees), 'flip' => bool]
public static function limits(): array                     // client limits shape
public static function clientPoi(array $poi): array        // server Poi -> client poi
public static function clientData(array $siteMap, bool $canEdit): array    // forOccurrence() result -> #esm-data shape
```

All of these are `static` with a first parameter **not** named `$request` and a lower-case name, so the gateway never dispatches them.

- [ ] **Step 1: Write the failing test** `tests/Unit/EventSiteMapPureTest.php` (`final class EventSiteMapPureTest extends TestCase`, `declare(strict_types=1)`), loading the fixture via `json_decode(file_get_contents(__DIR__ . '/../fixtures/site-map/place-keys.json'), true)`. Tests:
  - `testPlaceKeyMatchesSharedFixture`: for each `[$in, $out]` in `keys`, `assertSame($out, EventSiteMap::placeKey($in))`.
  - `testBuildPlacesMatchesSharedFixture`: convert fixture pois to server shape (`Id`, `Label`, `Aliases`, `Icon`, `Color`, plus `X`/`Y` 0.0 and `Version` `''`). Then `assertEquals` the fixture `places` (converted to `Name`, `Key`, `Aliases`, `Icon`, `Color`, `PoiIds`) with `buildPlaces(...)['Places']`, and `placeKeys` with `['PlaceKeys']`.
  - `testCatalogueKeysUniqueAndScheduleGroupFollowsCategories`: every icon key is unique across groups; group keys are `['schedule','site','shapes']` in that order; the schedule group has exactly one `cat-<tag>` per `EventPlanning::ScheduleCategories()` entry, with `fa` = the category `icon` and `color` = its `bold`; the site group has the 15 keys of spec 6.6 in order; shapes has the 8 keys in order; `colors` has the 8 palette keys in order `red, orange, gold, green, blue, purple, pink, slate`.
  - `testEveryBadgeFillHoldsContrastWithWhite`: for every icon whose `style` is `badge`, and every palette hex, the WCAG contrast ratio against `#ffffff` is `>= 4.5`. Copy the luminance arithmetic from `tests/Unit/ScrollGroundContrastTest.php`.
  - `testUnknownIconRendersAsPin`: `iconFor('nope')['key'] === 'shape-pin'`; `isIconKey('nope') === false`; `isColorKey('') === true`; `isColorKey('teal') === false`.
  - `testNormalizePoiFields` (data provider). Adds require `Label`, `X`, `Y`. Refusal messages, exact:
    - `Label` empty or key-empty → `'Label: give the place a name.'`
    - `Label` over 60 chars (`mb_strlen`) → `'Label: at most 60 characters.'`
    - `Icon` not a key → `'Icon: unknown marker icon.'`
    - `Color` not a key and not `''` → `'Color: unknown colour.'`
    - `X` or `Y` not numeric → `'X: must be a number.'` / `'Y: must be a number.'`
    - an alias over 40 chars → `'Also called: each name at most 40 characters.'`
    - more than 5 aliases after clean-up → `'Also called: at most 5 names.'`
    - an alias containing `|` → `'Also called: names cannot contain "|".'`

    Accepted cases: `X` of `-3` → `0.0`; `100.0004` → `100.0`; `20.4567` → `20.457`. `Aliases` of `[' Battlefield ', '', 'battlefield', 'Main Fighting Field']` with `Label` `'Main Fighting Field'` → `['Battlefield']` (trimmed, blanks and repeats by key dropped, the label's own key dropped). `Label` is trimmed. Only keys present in `$in` appear in `$fields`. The `$fields` keys are `label`, `aliases` (array), `icon`, `color`, `x`, `y`.
  - `testExifOps`: the table `1=>[0,false], 2=>[0,true], 3=>[180,false], 4=>[180,true], 5=>[270,true], 6=>[270,false], 7=>[90,true], 8=>[90,false]`, and `0` or `9` → `[0,false]`. Rotation is applied first (GD `imagerotate` degrees, counter-clockwise), then the horizontal flip.
  - `testClientDataShape`: given a hand-built `forOccurrence` array with one map and one poi, `clientData($s, true)` has keys `canEdit, map, pois, catalogue, limits`. `map` = `{url, smallUrl, width, height, version}`. The poi has `id, label, aliases, icon, color, x, y, version`, with `x`/`y` floats and `id` an int. `limits` equals `['pois'=>150,'label'=>60,'aliases'=>5,'alias'=>40,'uploadBytes'=>921600,'maxEdge'=>2400]`. `clientData(['Map'=>null,'Pois'=>[],'Places'=>[],'PlaceKeys'=>[]], false)['map'] === null`.

- [ ] **Step 2: Run it to verify it fails**

Run: `ENVIRONMENT=TEST php -d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=/tmp/esm-phpunit tests/Unit/EventSiteMapPureTest.php`
Expected: errors such as `Class "EventSiteMap" not found`.

- [ ] **Step 3: Implement `system/lib/ork3/class.EventSiteMap.php`**

`class EventSiteMap extends Ork3`, with `public function __construct() { parent::__construct(); }`. Do not create Yapo table objects; this class uses raw SQL.

`placeKey`, in this order:
```php
$s = mb_strtolower($text, 'UTF-8');
$s = str_replace('&', ' and ', $s);
$s = str_replace(["'", "\u{2019}", "\u{2018}"], '', $s);
$s = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s));
if (str_starts_with($s, 'the ')) { $s = substr($s, 4); }
return $s;
```

Catalogue: private consts `SITE_ICONS`, `SHAPE_ICONS` and `PALETTE`, with the values in spec 6.6. Every entry has `key`, `fa` (a string of one or two classes, e.g. `'fa-play fa-rotate-270'`), `style` (`'badge'` for schedule and site, `'glyph'` for shapes), `anchor` (`'center'`, except `shape-pin` and `shape-pushpin`, which are `'bottom'`), `color` (hex; shapes `#c0392b`), `suggest` (site: the suggested label; others `''`) and `name` (site: the suggested label, except `site-gate`, whose `name` is `'Gate or Troll'`; shapes: `Pin, Push pin, Flag, Circle, Square, Triangle, Diamond, Star`; schedule: the category name). The schedule group is built at run time from `EventPlanning::ScheduleCategories()`: key `'cat-' . $cfg['tag']`, `fa` `$cfg['icon']`, `color` `$cfg['bold']`. Group labels: `Schedule`, `Site`, `Shapes`. Palette `name`s: `Red, Orange, Gold, Green, Blue, Purple, Pink, Slate`.

`buildPlaces`: walk the pois sorted by `Id` ascending and group them by `placeKey($poi['Label'])`, skipping empty keys. The first marker sets `Name`, `Icon` and `Color`. `Aliases` are merged as the fixture rules say. Then build `PlaceKeys`:
1. every place key → its `Name`;
2. collect alias keys → the set of place names claiming each. Add an alias key only when it is not already present, its set has exactly one place, and it is non-empty;
3. drop every key matching `/^[0-9]+( [0-9]+)*$/`.

- [ ] **Step 4: Run the test to verify it passes.** Same command. Expected: `OK (… tests, … assertions)`. Also run `tests/Unit/DataSetClearLintTest.php` and expect `OK`.

- [ ] **Step 5: Format and commit**

```bash
php tools/php-cs-fixer/php-cs-fixer.phar fix --config=.php-cs-fixer.dist.php --path-mode=intersection system/lib/ork3/class.EventSiteMap.php tests/Unit/EventSiteMapPureTest.php
git add system/lib/ork3/class.EventSiteMap.php tests/Unit/EventSiteMapPureTest.php
git diff --cached --stat
git commit -m "Event site map: place keys, marker catalogue, validation, place grouping" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```

---

### Task 2: `esm-core.js` (pure geometry, labels, zoom, queue rules)

**Owns:** `orkui/template/revised-frontend/script/event-site-map/esm-core.js`, `tests/js/esm-core.geometry.test.js`, `tests/js/esm-core.label.test.js`

**Interfaces — Produces** `window.EvSiteMapCore` / `module.exports`, using the UMD wrapper from `evb-core.js` lines 9-12 with `root.EvSiteMapCore`:

```js
clamp(v, lo, hi)                 // lo when hi < lo
round3(v)                        // Math.round(v * 1000) / 1000
percentFromPoint(clientX, clientY, rect)          // rect {left, top, width, height} -> {x, y}, clamped 0..100, round3
grabOffset(clientX, clientY, rect, x, y)          // -> {gx, gy}: clientX - (rect.left + x/100*rect.width), same for y
dragPercent(clientX, clientY, rect, grab)         // percentFromPoint(clientX - grab.gx, clientY - grab.gy, rect)
pointFromPercent(x, y, W, H)                      // -> {ax: x/100*W, ay: y/100*H}
stepPercent(v, delta)                             // round3(clamp(v + delta, 0, 100))
keyStep(key, shift)                               // ArrowLeft/Right/Up/Down -> {dx, dy} of ±1 (±0.1 with shift); other keys -> null
placeLabel(o)                                     // spec 6.8 algorithm -> {left, top, side}
ZOOM_STEPS                                        // [1, 1.5, 2, 3, 4]
nextZoom(z, dir)                                  // dir +1/-1 -> next step, clamped to [fit, 4]; fit itself is a float <= 1
fitZoom(vw, vh, iw, ih, pad)                      // pad default 16; min(1, ((vh - 2*pad) * iw / ih + 2*pad) / vw)
zoomScroll(scroll, f, z, z2, pad)                 // (scroll + f - pad) * z2 / z + pad - f
aspectDiffers(w1, h1, w2, h2, tol)                // tol default 0.02; |w1/h1 - w2/h2| / (w1/h1) > tol
fitEdge(w, h, maxEdge)                            // -> {w, h} rounded, never enlarged
tabOrder(pois)                                    // ids sorted by y then x then id
formatPosition(x, y)                              // '20.45% from left · 10.32% from top' (two decimals, U+00B7)
announcePosition(label, x, y)                     // 'Main Field, 20.5% from left, 10.3% from top' (one decimal)
mergeChange(pending, change)                      // shallow merge of field changes for one marker; returns a new object
isStaleReply(sentSeq, latestSeq)                  // true when sentSeq < latestSeq
newClientKey()                                    // 24 chars of [A-Za-z0-9_-]; crypto.getRandomValues when present, else Math.random
```

- [ ] **Step 1: Write the failing tests.**

`tests/js/esm-core.geometry.test.js` (style of `tests/js/evb-core.parse.test.js`: `node:test`, `assert/strict`, `require('../../orkui/template/revised-frontend/script/event-site-map/esm-core.js')`):
  - `percent from a point`: with rect `{left:100, top:50, width:800, height:400}`, the point `(500, 250)` → `{x:50, y:50}`; `(99, 49)` → `{x:0, y:0}`; `(1000, 1000)` → `{x:100, y:100}`; `(100 + 800*0.204567, 50)` → `x` `20.457`.
  - `same percent, same proportional point at 320, 768, 1920`: for each W, `pointFromPercent(20.45, 10.32, W, W*0.6)` divided by W equals `0.2045` within `1e-9`.
  - `zoom does not change percent`: a rect at 2x width with the same left gives the same percent for the proportionally scaled point.
  - `grab offset keeps the marker still`: `dragPercent(cx, cy, rect, grabOffset(cx, cy, rect, 30, 40))` returns `{x:30, y:40}` for an off-centre `cx, cy`.
  - `keyboard steps stop at the edges`: `stepPercent(99.5, 1) === 100`; `stepPercent(0.05, -0.1) === 0`; `keyStep('ArrowLeft', true)` deep-equals `{dx:-0.1, dy:0}`; `keyStep('a', false) === null`.
  - `zoom about a point keeps it still`: with `scroll=200, f=300, z=1, z2=2, pad=16`, the content point under the pointer before, `(scroll + f - pad) / z`, equals the one after, `(zoomScroll(...) + f - pad) / z2`.
  - `fitZoom`: a wide image (2000×1000) in a 1000×800 viewport → `1`; a tall image (1000×3000) in a 1000×700 viewport → `((700-32)*1000/3000+32)/1000`.
  - `aspect differs either side of 2%`: `aspectDiffers(1000,500,1000,509)` false (1.8%); `aspectDiffers(1000,500,1000,512)` true (2.3%).
  - `fitEdge`: `(4800, 2400, 2400)` → `{w:2400, h:1200}`; `(800, 600, 2400)` → `{w:800, h:600}`.
  - `tab order`, `formatPosition(20.4, 10.325)` → `'20.40% from left · 10.33% from top'`, `announcePosition`.
  - `stale replies are ignored`: `isStaleReply(3, 4) === true`, `isStaleReply(4, 4) === false`; `mergeChange({x:1}, {y:2, x:3})` deep-equals `{x:3, y:2}` and returns a new object.
  - `client keys`: 50 calls give 50 distinct strings matching `/^[A-Za-z0-9_-]{24}$/`.

`tests/js/esm-core.label.test.js`. Define a helper `inside(r, o)` asserting `r.left >= o.m - 1e-9`, `r.left + o.lw <= o.W - o.m + 1e-9`, `r.top >= o.m - 1e-9` and `r.top + o.lh <= o.H - o.m + 1e-9`. Base `o = {W:800, H:500, iw:28, ih:28, lw:90, lh:16, gap:3, m:2}`:
  - `middle`: `ax 400, ay 250, anchor center` → side `below`, `left === 355`, `top === 250 + 14 + 3`.
  - `near left`: `ax 10` → `left === 2`; `near right`: `ax 795` → `left === 800 - 2 - 90`.
  - `near bottom flips above`: `ay 490, anchor center` → side `above`, `top === 490 - 14 - 3 - 16`.
  - `bottom anchor`: `ay 300, anchor bottom` → `top === 300 + 3` (the icon's bottom is the point).
  - `too short for above or below goes beside`: `H 30, ay 15, ax 400` → side `right`, `left === 400 + 14 + 3`; with `ax 790` → side `left`, `left === 790 - 14 - 3 - 90`.
  - `wider than the box`: `W 60, lw 56` → `left === 2`, inside.
  - `grid sweep stays inside`: for W in [60, 320, 1280], H in [40, 200, 900], both anchors, and ax, ay stepping 0..W and 0..H in 20 steps each, with `lw = Math.min(90, W - 4)`, every result passes `inside`, except where `H < lh + 2*m`, which the test skips.

- [ ] **Step 2: Run them to verify they fail.** `node --no-maglev --test tests/js/esm-core.geometry.test.js tests/js/esm-core.label.test.js`. Expected: `Cannot find module …esm-core.js`.

- [ ] **Step 3: Implement `esm-core.js`.** `placeLabel` follows spec 6.8 "Label placement" exactly: steps 1-4, defaults `gap = 3`, `m = 2`, `clamp` returning `lo` when `hi < lo`. `nextZoom(z, dir)`: going up from `z` returns the first step `> z + 1e-9`, capped at 4; going down returns the last step `< z - 1e-9`, or `z` itself when none (the caller passes the fit value as the floor). No DOM access anywhere in the file.

- [ ] **Step 4: Run the tests to verify they pass.** Same command. Expected: all pass, `fail 0`.

- [ ] **Step 5: Commit**

```bash
git add orkui/template/revised-frontend/script/event-site-map/esm-core.js tests/js/esm-core.geometry.test.js tests/js/esm-core.label.test.js
git diff --cached --stat
git commit -m "Event site map: pure geometry, label placement and zoom arithmetic" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Places in the grammar (`evb-core.js`)

**Owns:** `orkui/template/revised-frontend/script/event-board/evb-core.js`, `tests/js/evb-core.places.test.js`. Existing `tests/js/evb-core.*.test.js` files may be edited **only** where a test asserts one of the two deliberate changes below. List each such edit in the commit message body.

**Interfaces — Produces** (added to the returned object at the end of `evb-core.js`):

```js
placeKey(text)                    // identical rules to EventSiteMap::placeKey (fixture-tested)
placesFromPois(pois)              // client pois [{id,label,aliases,icon,color}] -> [{name,key,aliases,icon,color,poiIds}]; same rules as PHP buildPlaces; memoised on array identity
placeIndex(places, locations)     // -> {map: {key: {name, onMap}}, places}; built per spec 6.11 "The index"
```
`parseEntry(text, ctx)` / `parseLines(text, ctx)` accept `ctx.places` (output of `placesFromPois`, or `[{name, aliases}]`). Results gain `place` (bool: location is a map place), `locationGuess` (bool: tier 3) and `locationChoices` (array of place names; `[]` by default).

- [ ] **Step 1: Write the failing test** `tests/js/evb-core.places.test.js`:
  - `placeKey matches the shared fixture`: every `keys` pair from `tests/fixtures/site-map/place-keys.json`.
  - `placesFromPois and placeIndex match the shared fixture`: `placesFromPois(grouping.pois)` deep-equals `grouping.places`. The `onMap` entries of `placeIndex(places, []).map`, reduced to `key → name`, deep-equal `grouping.placeKeys`. `placeIndex(places, ['Tavern', 'restrooms'])` adds `tavern → {name:'Tavern', onMap:false}` and leaves `restrooms` as the map place.
  - `the design table`: build `ctx` with `days`, `day` as in `evb-core.parse.test.js` and `places` = `placesFromPois` of these pois: Main Fighting Field (aliases Battlefield), Feast Hall, Troll (alias Gate), Tavern, Archery, Court Field, Archery Field, 9 Acres. Use `staff: [{MundaneId: 7, Persona: 'Luna Honeybadger'}]` and `locations: []`. Assert `[title, location, place, locationGuess]` for **every row** of spec 6.11's examples table. For the "Class at Field" row also assert `locationChoices` deep-equals `['Main Fighting Field', 'Court Field', 'Archery Field']` (place order). "Meet at the Gate 5p" with `places: []` gives location `'the Gate'`.
  - `titles keep their words`: with the same places, `Hands on Archery`, `Open Tavern` and `Court at 6` each give an empty location and keep the full title text (`Court at 6`: title `Court`, startMin 360 as today).
  - `deliberate change 1`: `locations: ['Main Field']`, `Court at Main Field bring chairs` → location `Main Field`, title `Court bring chairs`.
  - `deliberate change 2`: `locations: ['Pavilion']`, `Class in Pavilion` → location `''`; `Class in the Pavilion` → `Pavilion`; `Class at Pavilion` → `Pavilion`.
  - `no places, no change`: with `places` absent and `locations: []`, `Friday Battlegame 3:00-4:00 at Main Field` still gives location `Main Field`, and `9:30-10:15 bg: squatch ball at main field` gives `main field`.
  - `round trip`: for an item `{Location: 'Main Fighting Field', Title: 'Tournament', ...}`, `formatEntry` then `parseEntry` returns location `Main Fighting Field` and `place === true`.
  - `pasted list`: `parseLines('4pm Tournament at Battlefield\n5pm Feast in the Feast Hall', ctx)` gives the two places.
  - `conflicts compare by place key`: two overlapping items at `the main field` and `Main Field` are reported as a clash in the same place.
  - `ignore.location turns every tier off`: `parseEntry('Tournament at Main Fighting Field', ctx({..., ignore: {location: true}})).location === ''`.

- [ ] **Step 2: Run it to verify it fails.** `node --no-maglev --test tests/js/evb-core.places.test.js`. Expected: `C.placeKey is not a function`.

- [ ] **Step 3: Implement**, in this order:
  1. `placeKey`: mirror the PHP exactly. Use `/[^\p{L}\p{N}]+/gu` and `toLowerCase()`; replace `’` (U+2019) and `‘` (U+2018) as well as `'`.
  2. `placesFromPois(pois)` and `placeIndex(places, locations)`, following the fixture rules. `placeIndex` marks a key made only of digits and spaces as unmatched: it is left out of `map`. Memoise each on its input array identity with a `WeakMap`, or a one-entry cache when `WeakMap` is absent.
  3. `matchPlaceAt(toks, p, idx, mapOnly)`. For `k` from 8 down to 1, gather tokens `p…p+k-1`; each must be an unclaimed `word`, or an unclaimed `tag` whose `resolveCategoryTag(value)` is falsy (use `t.text` for tags, `t.value` for words). Return `{name, onMap, len: k}` for the first `k` whose `placeKey(joined)` is in `idx.map` (`onMap` required when `mapOnly`), else `null`.
  4. **Tier 2 in `tokenize(text, staff, idx)`.** When `ch === '@'` and `leadAt` returns null or a non-`lead` token, and `idx` is given, try a map-place match on the text after `@`: up to 8 whitespace-separated words, longest first, each word passed through `canonWord`. If one matches, push `{kind: 'place', text: <the @… span>, value: <place name>}`. Otherwise push what `leadAt` returned, as today. Only the `parseOne` call at 1495 passes `idx`.
  5. In `parseOne`, build `var idx = placeIndex(ctx.places || [], ctx.locations || [])` once. In the leads loop (1502-1513) treat `kind === 'place'` tokens as claimed and remember the first one's `value` as `atPlace`.
  6. **Tier 1, new step, directly after the leads loop and before `relativeDays` (1518).** Skip it when `ign.location`. Scan tokens from last to first. For each standalone `at` (`isAt`), call `matchPlaceAt(toks, i + 1, idx, false)`. The first hit claims the `at` and the matched tokens only, and sets `location = hit.name` and `place = hit.onMap`. Stop.
  7. At 1638, when tier 1 found nothing and not `ign.location`: tier 2 (`atPlace`), then `claimLocation(toks, idx)`, rewritten to run tiers 3, 4, 5, 6 in that order:
     - **Tier 3 (partial, map places only)**: for the last standalone `at` not followed by a time (`rangeAt`, `sideAt(...).side.strong`, `bareHourAt`) or `NOT_PLACES`, take its following free word tokens (1-6, stopping as today). Their `placeKey`s, in order, must be a subsequence of a map place's key words, and at least one must have 3 or more letters. Exactly one place fits → claim those tokens, `location = name`, `locationGuess = true`, `place = true`. More than one fits → set `locationChoices` to their names (place order) and fall through.
     - **Tier 4**: today's free-text rule, unchanged (`claimLocation` body 1004-1017). When its text has an index key, the indexed spelling wins.
     - **Tier 5**: today's `in`/`on` logic, driven by `idx` with `matchPlaceAt`. A 1-token match needs `the` before it.
     - **Tier 6**: today's end-of-line logic, driven by `idx`, names of 2 or more tokens only.
  8. Results: `place` = whether `placeKey(location)` is an `onMap` key; also return `locationGuess` and `locationChoices`.
  9. `parseLines`: pass `places: ctx.places` beside `locations` (2268).
  10. `conflicts`: build `loc` as `placeKey(it.Location || '')` (2333).

- [ ] **Step 4: Run all grammar tests.** `node --no-maglev --test tests/js/evb-core.places.test.js tests/js/evb-core.parse.test.js tests/js/evb-core.bulk.test.js tests/js/evb-core.time.test.js tests/js/evb-core.categories.test.js tests/js/evb-core.evening.test.js tests/js/evb-core.ongoing.test.js tests/js/evb-core.layout.test.js tests/js/evb-core.nownext.test.js tests/js/evb-core.bounds.test.js tests/js/evb-core.gesture.test.js`. Expected: `fail 0`. A failure in an existing test that is **not** one of the two deliberate changes is a bug in your change: fix the code, not the test.

- [ ] **Step 5: Commit**

```bash
git add orkui/template/revised-frontend/script/event-board/evb-core.js tests/js/evb-core.places.test.js
git diff --cached --stat
git commit -m "Schedule grammar: recognise site map places (at, @, in/on the, end of line, guarded partial)" -m "Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>"
```
(Add to `git add` any existing test file you changed for a deliberate change, and name it in a second `-m` paragraph.)

---

### Task 4: The image, removing the map, reading an occurrence's map

**Owns:** `system/lib/ork3/class.EventSiteMap.php` (append), `tests/Integration/EventSiteMapTest.php` (create), `tests/Support/EventSiteMapImages.php` (create; `require_once` it from the test file itself, not from `bootstrap.php`)

**Interfaces — Consumes:** T1 statics and constants. `EventPlanning::AssertDetailBelongsToEvent($request)` → `['Belongs' => bool]`; `EventPlanning::CanManageEventDetail(int, int, int, 'schedule')`.

**Produces:**

```php
public function SetImage($request): array        // Token, EventId, EventCalendarDetailId, Image (base64), Markers 'keep'|'clear' -> ['Status'=>Success(), 'SiteMap'=>forOccurrence()] or an error array
public function RemoveMap($request): array       // -> ['Status'=>Success()] or error
public function forOccurrence(int $detailId): array
public function unlinkFilesForDetails(array $detailIds): void   // glob DIR/<%06d>-* and unlink
protected function authorizeWrite(array $request): array        // [?array $error, int $uid, int $eventId, int $detailId]
protected function writeMapRow(int $detailId, string $ext, string $token, int $w, int $h, int $uid, bool $clearMarkers): bool   // test seam
protected function imageDir(): string            // DIR_EVENT_SITEMAP if defined, else DIR_ASSETS . 'event-sitemap/'
protected function imageBaseUrl(): string        // HTTP_EVENT_SITEMAP if defined, else HTTP_ASSETS . 'event-sitemap/'
private function beginTrans(): void              // copy of EventPlanning::beginReadCommittedTrans (2101-2108)
private function fileName(int $detailId, string $token, string $ext, bool $small): string   // sprintf('%06d-%s%s.%s', $detailId, $token, $small ? '-s' : '', $ext)
```

`authorizeWrite` order: `IsAuthorized(Token)` ≤ 0 → `BadToken()`; invalid ids → `InvalidParameter('Invalid event or detail id')`; not belonging → `InvalidParameter('Detail does not belong to event')`; `CanManageEventDetail(..., 'schedule')` false → `NoAuthorization()`.

`SetImage` follows spec 6.5 "On the server" steps 1-8 with these exact messages:
- no bytes → `'No image was sent.'`
- over 2 MB → `'That image is too large (max 2 MB).'`
- not JPEG or PNG → `'Only JPEG and PNG images are supported.'`
- over 24 MP, or more than the memory limit allows → `'That image has too many pixels (max 24 megapixels).'`
- GD failure → `'That image could not be read.'`

Decode the base64 into a `tempnam(sys_get_temp_dir(), 'esm')` file and unlink it in a `finally`. The token is `bin2hex(random_bytes(8))`. PNG masters keep alpha (`imagealphablending(false)`, `imagesavealpha(true)`, `imagepng(..., 6)`); JPEG uses `imagejpeg(..., 88)`; the `-s` rendition uses PNG 6 or JPEG 82. Apply `exifOps(exif_read_data(...)['Orientation'] ?? 1)` for JPEGs only (`@exif_read_data`). The `Markers` value must be `'keep'` or `'clear'` (default `'keep'`). After a successful commit, unlink the old token's files. On a failed `writeMapRow`, roll back, unlink the new files and return `ProcessingError('The site map could not be saved.')`.

`writeMapRow`: inside `beginTrans()`, run `INSERT … ON DUPLICATE KEY UPDATE ext=VALUES(ext), token=VALUES(token), width=…, height=…, uploaded_by=…, modified = GREATEST(NOW(), modified + INTERVAL 1 SECOND)` with bound `:ext` and `:token`. When `$clearMarkers`, also `DELETE FROM ork_event_sitemap_poi WHERE event_calendardetail_id = <int>`. Commit and return true, or roll back and return false. Read the old row (`ext, token`) **before** this call.

`RemoveMap`: read the row (none → `Success()`, idempotent); `DELETE FROM ork_event_sitemap WHERE event_calendardetail_id = …` (markers cascade); unlink the files; then `Ork3::$Lib->dangeraudit->audit('EventSiteMap::RemoveMap', ['EventCalendarDetailId' => $detailId], 'Event', $eventId, ['token' => …, 'markers' => <count before>], null)`.

`forOccurrence`: two `SELECT`s (map row; pois `ORDER BY event_sitemap_poi_id`), cast to the server shapes. `X`/`Y` are `(float)`. `Aliases` come from `explode('|', …)` with blanks filtered. `SmallUrl` is set only when `max(width,height) > IMAGE_SMALL_EDGE`. Places and `PlaceKeys` come from `buildPlaces`. With no map row the result is `['Map'=>null,'Pois'=>[],'Places'=>[],'PlaceKeys'=>[]]`.

- [ ] **Step 1: Write the image helpers** `tests/Support/EventSiteMapImages.php`: `final class EventSiteMapImages` with static methods:
  - `jpeg(int $w, int $h): string` and `png(int $w, int $h, bool $alpha = false): string` (GD to an output buffer);
  - `gif(): string`; `svg(): string` (`'<svg xmlns="http://www.w3.org/2000/svg"/>'`); `pdf(): string` (`"%PDF-1.4\n%…"`);
  - `pngHeaderOnly(int $w, int $h): string`: signature + IHDR (with a correct `crc32`) + IEND, no image data;
  - `withOrientation(string $jpeg, int $o): string`: inserts after the SOI marker this APP1 segment:
    ```php
    $p = "Exif\0\0" . "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $o) . "\x00\x00" . "\x00\x00\x00\x00";
    $seg = "\xFF\xE1" . pack('n', strlen($p) + 2) . $p;
    return substr($jpeg, 0, 2) . $seg . substr($jpeg, 2);
    ```

- [ ] **Step 2: Write the failing integration tests** `tests/Integration/EventSiteMapTest.php`. Set it up like `EventPlanningTest` (lines 15-37): skip when `!ork3_test_db_available()`, use `EventPlanningFixture::create()`, and `cleanup()` in `tearDown`. Also unlink every file under `DIR_EVENT_SITEMAP` whose name starts with a detail id the test created. Actors: `owner` = `createGrantorWithAuth(AUTH_EVENT, $event['event_id'], AUTH_EDIT, 'esm-edit')`, `sched` = a no-auth player given `insertStaff($detail, $id, 'Sched', false, false, true, false)`, `feastOnly` and `attOnly` staff the same way, and `stranger` = `createGrantorWithoutAuth`. Tests:
  - `testWriteMethodsRefuseWithoutTokenOrAuthority`: `SetImage` and `RemoveMap` with `Token ''` → status `ServiceErrorIds::SecureTokenFailure`; as stranger, feastOnly and attOnly → `ServiceErrorIds::NoAuthorization`; the detail of another event → `ServiceErrorIds::InvalidParameter`.
  - `testStoresJpegAndPngWithRendition`: owner, a 3000×1500 JPEG → `SiteMap.Map.Width === 2400`, `Height === 1200`, both files exist, `SmallUrl` not null; sched staff, an 800×600 PNG → stored as `.png`, 800×600, `SmallUrl === null`.
  - `testRefusesBadInput` (data provider): over 2 MB (`str_repeat('a', 2097153)`), GIF, SVG, PDF and `pngHeaderOnly(8000, 6000)` → `InvalidParameter`, each with its message; no row is written.
  - `testJpegOrientationSixComesOutUprightWithoutExif`: `withOrientation(jpeg(40, 20), 6)` → `Width 20`, `Height 40`; `@exif_read_data(<stored file>)` has no `Orientation` key (or returns false).
  - `testFailedReplaceKeepsOldMapAndNoStrayFiles`: upload A. Then, with an anonymous subclass `new class extends EventSiteMap { protected function writeMapRow(...): bool { return false; } }`, upload B → `ProcessingError`. The row still has A's token, A's files exist, and the directory has no other file with this detail's prefix.
  - `testReplaceKeepAndClear`: insert two pois directly with PDO, then replace with `Markers 'keep'` → 2 pois and the old files are gone; replace with `'clear'` → 0 pois.
  - `testRemoveMapRemovesRowMarkersAndFiles`: after `RemoveMap`, `forOccurrence` gives `Map === null` and `Pois === []`; the files are gone; a schedule row inserted with location `'Main Field'` keeps its text. Calling `RemoveMap` again → `Success`.
  - `testUnlinkFilesForDetailsGlobsByPrefix`: write files `000123-aaaa.jpg` and `1000123-bbbb.jpg` under the test dir; `unlinkFilesForDetails([123])` removes only the first.

- [ ] **Step 3: Run to verify failure.** `ENVIRONMENT=TEST php -d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=/tmp/esm-phpunit tests/Integration/EventSiteMapTest.php`. Expected: failures (`Call to undefined method EventSiteMap::SetImage()`).

- [ ] **Step 4: Implement the methods listed above.**

- [ ] **Step 5: Run to verify pass.** Same command, plus `tests/Unit/EventSiteMapPureTest.php` and `tests/Unit/DataSetClearLintTest.php`. Expected: `OK`.

- [ ] **Step 6: Format and commit** (`class.EventSiteMap.php`, `tests/Integration/EventSiteMapTest.php`, `tests/Support/EventSiteMapImages.php`), message `Event site map: upload, replace and remove the picture`.

---

### Task 5: Markers, and renaming a place rewrites the schedule

**Owns:** `system/lib/ork3/class.EventSiteMap.php` (append), `system/lib/ork3/class.EventPlanning.php` (add one method only), `tests/Integration/EventSiteMapTest.php` (append)

**Interfaces — Produces:**

```php
// EventSiteMap
public function SavePoi($request): array    // -> ['Status'=>Success(), 'Poi'=>Poi, 'Relabeled'=>int] | [... 'Conflict'=>true, 'Poi'=>stored] | ['Status'=>Success(), 'Gone'=>true] | error
public function RemovePoi($request): array  // -> ['Status'=>Success(), 'InUse'=>int]
protected function relabel(int $detailId, string $fromLabel, string $toLabel): ?int   // calls EventPlanning::relabelScheduleLocation; test seam
// EventPlanning (place it after bumpScheduleModified, ~3229)
public function relabelScheduleLocation(int $detailId, string $fromLabel, string $toLabel): ?int
```

`relabelScheduleLocation`: `SELECT event_schedule_id, location FROM ork_event_schedule WHERE event_calendardetail_id = <int>`. Keep the ids where `EventSiteMap::placeKey($location) === EventSiteMap::placeKey($fromLabel)` and `$location !== $toLabel`. For those, bind `:location = $toLabel` and run `UPDATE … SET location = :location, <scheduleModifiedBump()> WHERE event_schedule_id IN (<ints>) AND event_calendardetail_id = <int>`. Return the count, `0` when none, `null` on failure. It runs inside the caller's transaction and opens none.

`SavePoi` follows spec 6.4 inside one `beginTrans()`:
- **Add** (no `Id`): `ClientKey` must match `/^[A-Za-z0-9_-]{16,32}$/`, else `InvalidParameter('ClientKey: invalid.')`. If a row exists for `(detail, client_key)`, return it unchanged. Otherwise lock the map row (`SELECT … FROM ork_event_sitemap WHERE event_calendardetail_id = <int> FOR UPDATE`); no row → `InvalidParameter('Upload a site map first.')`. Count the markers; `>= MAX_POIS` → `InvalidParameter('A site map can hold at most 150 markers.')`. Insert with defaults (`icon 'shape-pin'`, `color ''`, `aliases ''`), then read back by `(detail, client_key)`. A duplicate-key insert failure is also answered by that read-back.
- **Update** (`Id`): `SELECT … FOR UPDATE WHERE event_sitemap_poi_id = <int> AND event_calendardetail_id = <int>`; none → `['Status'=>Success(), 'Gone'=>true]`. A `Seen` that differs from the stored `modified` → `Conflict` with the stored row and nothing written. Otherwise update only the present fields, plus `modified = GREATEST(NOW(), modified + INTERVAL 1 SECOND)`.
- **Rename**: when `label` changed (as a string), count the other markers of the occurrence whose `placeKey(label) === placeKey(old)`. When that is 0, call `relabel($detailId, $old, $new)`; `null` → roll back and return `ProcessingError('The place could not be renamed.')`. Otherwise `Relabeled = 0`.
- Validation is `EventSiteMap::normalizePoiFields($in, $isAdd)` with `$in` built from the request keys `Label`, `Aliases` (array), `Icon`, `Color`, `X`, `Y`. An error → `InvalidParameter($error)`.
- `aliases` are stored as `implode('|', $aliases)`; `x_pct`/`y_pct` as `number_format($v, 3, '.', '')` bound text.

`RemovePoi`: `Id` (int) required. `DELETE … WHERE event_sitemap_poi_id = <int> AND event_calendardetail_id = <int>`; already gone → `Success` with `InUse 0`. `InUse` = the number of schedule rows of the occurrence whose `placeKey(location)` is the deleted marker's label key, or one of its alias keys, counted only when no other marker still has that label key.

- [ ] **Step 1: Write the failing tests** (append to `EventSiteMapTest`). Each test first uploads a small JPEG as owner. Seed schedule rows with `EventPlanningFixture::insertSchedule`, then set `location` via PDO.
  - `testPoiMethodsRefuseWithoutAuthority`: `SavePoi` and `RemovePoi` as stranger and feastOnly → `NoAuthorization`; no token → `SecureTokenFailure`.
  - `testAddUpdateRemove`: add `{ClientKey: str_repeat('a', 20), Label: 'Main Field', X: 20.4567, Y: 10}` → `Poi.X === 20.457`, `Icon 'shape-pin'`. Update `{Id, Icon: 'site-gate', Seen: <Version>}` → icon changed and `Label` unchanged. Remove → `forOccurrence` has 0 pois.
  - `testAddWithoutMapRefused`: on a fresh detail → `'Upload a site map first.'`.
  - `testRepeatedClientKeyReturnsSameRow`: two adds with the same key → the same `Id`, and 1 row.
  - `testCapAt150`: insert 150 rows via PDO, then add → `'A site map can hold at most 150 markers.'`.
  - `testStaleSeenConflictsAndWritesNothing`: update with `Seen '2000-01-01 00:00:00'` → `Conflict === true`, `Poi.Label` is the stored one, and the DB row is unchanged.
  - `testForeignIdIsGone`: an `Id` belonging to another occurrence → `Gone === true`, and that row is unchanged.
  - `testRenameRewritesMatchingScheduleRows`: rows `'main field'`, `'The Main Field.'`, `'Feast Hall'`; rename marker `Main Field` → `Main Fighting Field` → `Relabeled === 2`. Both rows now read `Main Fighting Field` and their `modified` advanced (`EventPlanningFixture::fetchScheduleModified`); `Feast Hall` is untouched.
  - `testRenameLeavesAliasTextOtherOccurrencesAndSharedNamesAlone`: a row `'Battlefield'` (an alias) is untouched; a row `'Main Field'` on a second event's detail is untouched; with two markers labelled `Main Field`, renaming one → `Relabeled === 0` and no row changes.
  - `testRenameFailureRollsBackMarker`: with an anonymous subclass whose `relabel()` returns `null`, the rename → `ProcessingError`, and the marker still has the old label.
  - `testRemovePoiReportsInUse`: one marker `Main Field`, two rows `'main field'` → `InUse === 2`; the schedule text is unchanged.
  - `testRelabelIsNotExposed`: `JsonServer::IsExposed('EventPlanning', 'relabelScheduleLocation') === false`.

- [ ] **Step 2: Run to verify failure.** The command from Task 4. Expected: undefined method failures.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run to verify pass.** Same command, plus `tests/Integration/EventPlanningTest.php` (it must stay green: you added a method to `EventPlanning`). Expected: `OK`.
- [ ] **Step 5: Format and commit** (`class.EventSiteMap.php`, `class.EventPlanning.php`, `tests/Integration/EventSiteMapTest.php`), message `Event site map: markers, and renaming a place updates the schedule`.

---

### Task 6: Page plumbing (gate, model, AJAX, controller, `#esm-data`)

**Owns:** `system/lib/ork3/class.EventPlanning.php` (`GetOccurrencePageData` return array only), `orkui/model/model.EventSiteMap.php` (new), `orkui/controller/controller.EventAjax.php` (four new actions only), `orkui/controller/controller.Event.php` (`detail()` data only), `orkui/template/revised-frontend/Eventnew_index.tpl` (the `#esm-data` block and `EvConfig.siteMap` only), `tests/Unit/EventSiteMapExposureTest.php` (new), `tests/Integration/EventSiteMapTest.php` (append one test)

**Interfaces — Consumes:** T4 and T5 domain methods; T1 `clientData`, `clientPoi`.

**Produces:**
- `GetOccurrencePageData` gains `'SiteMap' => (new EventSiteMap())->forOccurrence($detailId)` after `'ScheduleList'` (line 482).
- `Model_EventSiteMap extends Model` (no constructor work beyond `parent::__construct()`), with methods `set_image(array $r): array`, `remove_map(array $r): array`, `save_poi(array $r): array`, `remove_poi(array $r): array`, `client_data(array $siteMap, bool $canEdit): array`, `client_poi(array $poi): array`, each a one-line call on `new EventSiteMap()` or its static. It also has `json_error(array $response): ?array`, which delegates to `(new Model_EventPlanning())->json_error($response)`. Do not copy that code.
- Controller data: `$this->data['SiteMap']` (the server array, default `['Map'=>null,'Pois'=>[],'Places'=>[],'PlaceKeys'=>[]]`), `$this->data['CanManageSiteMap'] = $this->data['CanManageSchedule']`, `$this->data['SiteMapClient'] = client_data(SiteMap, CanManageSiteMap)`.
- Template: right after the `#evb-schedule-data` script (2357):
  `<script type="application/json" id="esm-data"><?= json_encode($SiteMapClient ?? ['canEdit'=>false,'map'=>null,'pois'=>[]], JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>`.
  In `EvConfig`, after `schedule:` (2390):
  `siteMap: (function() { try { return JSON.parse(document.getElementById('esm-data').textContent); } catch (e) { return { canEdit: false, map: null, pois: [] }; } })(),`

AJAX actions, each a `public function sitemap_xxx($p = null)` written in `schedule_batch`'s shape (`controller.EventAjax.php` 667-710). Order: JSON header; `$_SERVER['REQUEST_METHOD'] !== 'POST'` or `($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest'` → `{status:1,error:'Bad request.'}`; login check → status 5; split `$p` into ids with `preg_replace('/[^0-9]/','',…)`; build `$request` with `Token`, `EventId`, `EventCalendarDetailId`; call the model; `json_error` → echo it; else echo the reply in the AJAX table's shape, converting `Poi` via `client_poi` and `SiteMap` via `client_data(...)` reduced to its `map` and `pois`.
- `sitemap_image`: check `$_FILES['Image']` like `SurveyAjax::image_upload` (`controller.SurveyAjax.php` 601-613): over the size limit → `'That picture is too large to upload.'`; other error → `'The upload failed. Try again.'`; not `is_uploaded_file` → `'No file was uploaded.'`. Pass `Image => base64_encode(file_get_contents(tmp))` and `Markers => ($_POST['Markers'] ?? '') === 'clear' ? 'clear' : 'keep'`.
- `sitemap_poi_save`: copy only the present `$_POST` keys among `ClientKey, Id, Seen, Label, Icon, Color, X, Y` as strings (`Id` as int). `Aliases` is `json_decode`d and must be a list of strings, else `{status:1, error:'Also called: invalid.'}`. The reply is `{status:0, poi, relabeled}`, `{status:0, conflict:true, poi}` or `{status:0, gone:true}`.
- `sitemap_poi_delete`: `Id` (int) → `{status:0, inUse}`.

- [ ] **Step 1: Write the failing tests.**
  `tests/Unit/EventSiteMapExposureTest.php`: `IsExposed('EventSiteMap', $m)` is **true** for `SetImage`, `RemoveMap`, `SavePoi` and `RemovePoi`. It is **false** for `forOccurrence`, `placeKey`, `markerCatalogue`, `iconFor`, `isIconKey`, `isColorKey`, `colorHex`, `buildPlaces`, `normalizePoiFields`, `exifOps`, `limits`, `clientPoi`, `clientData`, `unlinkFilesForDetails`, `authorizeWrite`, `writeMapRow`, `relabel` and `imageDir`.
  Append to `EventSiteMapTest`: `testPageDataCarriesSiteMapAndDraftGateWithholdsIt`. On a published event, `GetOccurrencePageData` as an anonymous viewer has `SiteMap.Map` set after an upload. On a `draft` event (`createPublishedEvent('esm-draft', 'draft')`), the same call as a stranger's token returns `NoAuthorization` and no `SiteMap` key.
- [ ] **Step 2: Run both.** Expected: the exposure test already **passes**: it guards T1-T5's names, and a failure means a helper there is misnamed, so fix the name. The page-data test **fails** with a missing `SiteMap` key.
- [ ] **Step 3: Implement** the items above.
- [ ] **Step 4: Run to verify pass.** Both files, plus `tests/Unit/JsonServerExposureTest.php` and `tests/Integration/EventPlanningTest.php`. Expected: `OK`. Then `php -l` on the controller, model and template. Expected: `No syntax errors detected`.
- [ ] **Step 5: Smoke the AJAX guard** through the proxy (see Local serving): `curl -s -X POST 'http://127.0.0.1:19081/orkui/index.php?Route=EventAjax/sitemap_remove/1/1'` → `{"status":1,"error":"Bad request."}`. With `-H 'X-Requested-With: XMLHttpRequest'` and no session → `{"status":5,…}`.
- [ ] **Step 6: Format and commit** (all owned files), message `Event site map: page data, model and EventAjax actions`.

---

### Task 7: The viewer (everyone)

**Owns:** `orkui/template/revised-frontend/script/event-site-map/esm-view.js` (new), `orkui/template/revised-frontend/style/event-site-map.css` (new), `orkui/template/revised-frontend/Eventnew_index.tpl` (Map tab region 894-1086 and 1846-1880, the CSS link at 253, the script includes at 2877-2889)

**Interfaces — Consumes:** `EvConfig.siteMap` (T6), `EvSiteMapCore` (T2), `EvBoardCore.placesFromPois`, `placeIndex` and `placeKey` (T3), `EventSiteMap::iconFor()` and `placeKey()` in PHP (T1), `$SiteMap`, `$CanManageSiteMap` (T6).

**Produces:** `window.EvSiteMapView`:

```js
render()                         // full render from EvConfig.siteMap
renderMarker(poi)                // create or update one <li>, then place its label
removeMarker(id)
placeLabels(ids)                 // ids omitted -> all; reads all sizes, then writes all transforms, in one rAF
markerEl(id) / imgEl() / viewportEl() / stageEl() / rootEl()
zoom() / zoomTo(z, fx, fy)       // fx, fy: viewport-relative px; omitted -> the view's centre
showPlace(name)                  // opens the Map tab, scrolls the first marker into view, rings every marker of the place for 2 s
placeFor(text)                   // {name, key, icon, color, poiIds} | null (map places only)
iconHtml(iconKey, colorKey)      // the marker's pin markup (used by T9 and T10 so icons look the same everywhere)
setMode(mode)                    // 'view' | 'edit': toggles .esm-editing on #esm-root; fires document 'esm:mode' {mode}
refresh()                        // fetch(location.href, X-Requested-With), read #esm-data, replace EvConfig.siteMap, render(), fire 'esm:changed'; returns a Promise
announce(text)                   // writes into #esm-live
```
DOM ids that other tasks rely on: `#esm-root`, `#esm-toolbar` (zoom buttons; T9 appends to it), `#esm-edit-btn` (rendered when `$CanManageSiteMap && Map`; bound by T9), `#esm-editbar` (empty; T9 fills it), `#esm-empty` (rendered when `$CanManageSiteMap && !Map`; filled by T11), `#esm-viewport`, `#esm-stage`, `img#esm-img`, `ul#esm-markers`, `details#esm-places`, `#esm-popover`, `#esm-live` (`aria-live="polite"`). Marker markup:

```html
<li class="esm-poi" data-id="12" style="left:20.457%;top:10%;z-index:100">
  <button type="button" class="esm-marker" data-anchor="center|bottom" aria-describedby="esm-poi-12-desc">
    <span class="esm-pin esm-pin--badge|esm-pin--glyph" style="--esm-fill:#1565c0"><i class="fas fa-restroom" aria-hidden="true"></i></span>
    <span class="esm-label">Restrooms</span>
  </button>
  <span id="esm-poi-12-desc" class="esm-sr">3 schedule items here</span>
</li>
```
`z-index` = `Math.round(y * 10)`. Fill = `colorHex(color)` when a palette colour is set, else the icon's own `color`.

Steps:
- [ ] **Step 1: Template.** Split `$hasMapTab` as spec 6.7 says: `$showMapTab = $hasMapTab || !empty($SiteMap['Map']) || !empty($CanManageSiteMap);`. The nav entry (1083) and the panel (1846) use `$showMapTab`. The hero button (904) and the Google block inside the panel use `$hasMapTab`. Move the Google `$mapQuery…` PHP block so it runs only when `$hasMapTab`. Inside `#ev-tab-map`, the site map section goes first:
  - `<section id="esm-root" class="esm" aria-labelledby="esm-h">`, containing `<h3 id="esm-h">Site map</h3>`;
  - the toolbar (`−`, `+` and `Fit` buttons, each with `aria-label` and `data-tip`);
  - the Edit button, when allowed;
  - `#esm-editbar` (`hidden`);
  - `#esm-empty`, when allowed and there is no map;
  - the viewport with the `<img>`, which has `width`/`height` attributes from the map, a `srcset` (`smallUrl 1200w, url <W>w`; `sizes="100vw"`) and `alt="Site map of <event name>"`;
  - the **server-rendered** markers list, so the picture and markers show without JS. Use `EventSiteMap::iconFor($poi['Icon'])` and `htmlspecialchars` for the label.
  - Then `<details id="esm-places" class="esm-places" open>` with `<summary>Places on this map (N)</summary>` and one row per `$SiteMap['Places']` entry: icon, name and the count of `$ScheduleList` items whose `EventSiteMap::placeKey($item['Location'])` maps (through `$SiteMap['PlaceKeys']`) to that place. Each row is a `<button type="button" class="esm-place-row" data-place="…">`.
  - `#esm-popover` (hidden) and `#esm-live`.

  Then the Google section under `<h3>Getting there</h3>` when `$hasMapTab`. Add the CSS link after line 253. After the `evb-core.js` include (2878), add `esm-core.js` and `esm-view.js`, with `filemtime` cache-busts like the neighbouring lines, and `<?php if (!empty($CanManageSiteMap)): ?>` around a third include of `esm-edit.js`. T9 creates that file; until then, guard the include with `file_exists(__DIR__ . '/script/event-site-map/esm-edit.js')`. **Do not** change `evWriteHash`.
- [ ] **Step 2: `esm-view.js`.** An IIFE guarded by `if (!window.EvConfig || !EvConfig.siteMap) return;`; this is a config flag, never `getElementById`. It implements spec 6.8:
  - `render` replaces the server markers with JS-built ones (same markup);
  - placement runs on image `load`, a `ResizeObserver` on `#esm-stage`, `document.fonts.ready`, and per marker on change;
  - zoom changes only `#esm-stage`'s `style.width` (`z * viewport.clientWidth` px; `Fit` uses `EvSiteMapCore.fitZoom`) and keeps the scroll with `zoomScroll`. Ctrl/Cmd + wheel zooms about the pointer (`preventDefault` only then). `dblclick` zooms in one step about the pointer in view mode;
  - clicking a marker opens `#esm-popover` beside it, showing the full label and "On the schedule here": up to six `EvConfig.schedule` items whose `placeKey(Location)` is one of the place's keys (label or alias via `EvBoardCore.placeIndex`), soonest first, then `and N more`. Each item is a button that runs `evShowTab(document.querySelector('[data-tab="ev-tab-schedule"]'),'ev-tab-schedule')` and scrolls `#ev-schedule-row-<id>` into view. Times use the schedule list's format (`Sat 4:00 PM`). Esc or an outside click closes the popover and returns focus;
  - places rows call `showPlace`;
  - the deep link: when `window.evHashParams.place` is set and the hash's tab is `ev-tab-map`, call `showPlace` after the first `render`;
  - delegated click on `.esm-place-link[data-place]` anywhere in the document → `showPlace`. T10 renders these;
  - `esm:changed` → `render()`.
  - `<details>` starts closed when `matchMedia('(max-width: 700px)').matches`.
- [ ] **Step 3: CSS** `event-site-map.css`, classes prefixed `esm-`, implementing spec 6.6 "Drawing", 6.8 structure, 6.12 phones and 6.13 dark mode:
  - `.esm-viewport { overflow:auto; max-height:75vh }` (70vh at ≤700 px), with `:focus-visible` using `--evb-ring`;
  - `.esm-stage { position:relative; padding:16px; box-sizing:border-box; width:100% }`; `.esm-img { display:block; width:100%; height:auto }`; `.esm-markers { position:absolute; inset:16px; margin:0; padding:0; list-style:none }`;
  - `.esm-poi { position:absolute; width:0; height:0 }`; the pin is shifted by `translate(-50%,-50%)` (centre) or `translate(-50%,-100%)` (bottom);
  - badge 28 px with a 14 px white glyph, a 2 px white ring and `box-shadow: 0 1px 3px rgba(0,0,0,.45)`; glyph 26 px with `paint-order` stroke or stacked white `text-shadow` (builder's choice);
  - `.esm-label`: a white plate with `#1a202c` text, 12 px, weight 600, `max-width:min(140px, calc(100% - 4px))`, two-line clamp, CSS default centred below the icon (11 px and 112 px at ≤700 px);
  - `.esm-poi.esm-ring` animation, off under `prefers-reduced-motion`; `.esm-sr` visually hidden;
  - toolbar, places, popover and frame themed with `var(--ork-*)` plus `html[data-theme="dark"]` overrides. **Markers and labels get no dark rules.**
  - `@media print`: toolbar hidden, viewport `overflow:visible; max-height:none`, stage width 100%, places open.
- [ ] **Step 4: Verify in the browser** (Local serving recipe). As a signed-out visitor on an event with a map seeded by a curl or SQL helper, check:
  1. markers sit on their points at 1280 px and at 390 px (use the iframe harness: a page in `/tmp` with an `<iframe width=390>` of the event URL; `resize_window` does not work);
  2. zoom +/−/Fit keeps the markers on their points;
  3. a marker at x = 0 / 100 / y = 100 has its label inside the picture;
  4. the popover opens and closes with Esc;
  5. `#ev-tab-map?place=<Name>` rings the marker;
  6. in dark theme, `getComputedStyle` on `.esm-places` and the popover background differs from light, while `.esm-label` background stays `rgb(255, 255, 255)`;
  7. no horizontal page scroll at 390 px (`document.documentElement.scrollWidth <= innerWidth`).

  Run `node --no-maglev --test tests/js/esm-core.*.test.js tests/js/evb-core.places.test.js` and expect `fail 0`.
- [ ] **Step 5: Commit** (the three owned files), message `Event site map: viewer in the Map tab`.

---

### Task 8: Copying and deleting events

**Owns:** `system/lib/ork3/class.EventSiteMap.php` (append `copyToOccurrence`), `system/lib/ork3/class.EventPlanning.php` (`CreateEventWithCopy` only), `system/lib/ork3/class.Event.php` (`DeleteEventDetail` only), `orkui/template/revised-frontend/Kingdomnew_index.tpl` and `Parknew_index.tpl` (one checkbox each), `orkui/template/revised-frontend/script/revised.js` (the two `modules` objects at 21946-21951 and 22208-22213 only), `tests/Integration/EventSiteMapTest.php` (append)

**Interfaces — Produces:** `public function copyToOccurrence(int $srcDetailId, int $dstDetailId, int $actorId): bool`. It returns true with nothing copied when the source has no map, and false when the destination already has one or on failure. It copies the master and rendition under a new token (`copy()`), inserts the map row (`uploaded_by = $actorId`), and copies the markers with `client_key` written as literal `NULL` in the SQL, all in one `beginTrans()`. On failure it unlinks the copied files.

- [ ] **Step 1: Write the failing tests** (append):
  - `testCreateEventWithCopyBringsSiteMapOnlyWhenTicked`: a source event with a map and 2 markers. `CreateEventWithCopy` with `Modules: {details:1, sitemap:1}` → the new detail has a map with a different token, its files exist, and it has 2 markers. Without `sitemap` → no map.
  - `testDeleteEventDetailUnlinksFiles`: `Event::DeleteEventDetail` as the event's creator authority → the rows are gone (cascade) and no file with the detail's prefix remains.
  - `testCopyToOccurrenceRefusesWhenDestinationHasMap` → false, and the destination is unchanged.
- [ ] **Step 2: Run to verify failure.**
- [ ] **Step 3: Implement.**
  - `CreateEventWithCopy`: add `'sitemap' => !empty($modules['sitemap'])` to `$mod` (2621-2627). After the banner block (2782-2793), when `$mod['sitemap']` and `!(new EventSiteMap())->copyToOccurrence($srcDetailId, $newDetailId, (int) $mundaneId)`, add `$warnings[] = 'Site map could not be copied.';`. Use the actor variable `CreateEventWithCopy` already holds.
  - `DeleteEventDetail`: capture `$_detail_id`, and directly after the successful `$this->detail->delete();` (1110) call `(new EventSiteMap())->unlinkFilesForDetails([$_detail_id]);`.
  - Templates: after the Banner checkbox label, add
    `<label class="kn-cfe-mod-row"><input type="checkbox" class="kn-cfe-mod" id="kn-cfe-mod-sitemap" onchange="knCfeSyncAll()"><span>Site map <span class="kn-cfe-mod-hint">picture + marked places</span></span></label>`
    and the `pk-` twin in `Parknew_index.tpl`.
  - `revised.js`: add `sitemap: (gid('kn-cfe-mod-sitemap') || {}).checked || false` and the `pk-` equivalent.
- [ ] **Step 4: Run to verify pass** (`EventSiteMapTest`, `EventPlanningTest`, `EventOccurrenceTest`). In the browser, open a kingdom's "copy from event" dialog: the checkbox shows and "select all" ticks it.
- [ ] **Step 5: Format and commit** (owned files), message `Event site map: copy with an event, clean up files on delete`.

---

### Task 9: The editor core

**Owns:** `orkui/template/revised-frontend/script/event-site-map/esm-edit.js` (new), `orkui/template/revised-frontend/style/event-site-map.css` (append an `/* ---- Edit mode ---- */` section only)

**Interfaces — Consumes:** `EvSiteMapView` (T7), `EvSiteMapCore` (T2), the AJAX contract (Shared contracts), `knConfirm`, `EvBoardCore.placesFromPois` and `placeKey`, and `window.evRefreshScheduleGrid` (`evb-view.js` 1222, may be absent).

**Produces:** `window.EvSiteMapEdit`:

```js
enter() / exit()                       // exit waits for the queue to drain
post(action, formData)                 // Promise<reply>; fetch with X-Requested-With, credentials same-origin; a non-JSON reply (413 etc.) rejects with {status:-1, error:'That picture is too large to upload.'} for sitemap_image, {status:-1, error:'network'} otherwise
queueState()                           // 'idle' | 'saving' | 'failed'
setBar(text, kind)                     // the status text in #esm-editbar
```
T11 and T13 use `post`, `setBar` and `enter`.

Implement spec 6.9, except "Starting", "Replace image" and "Remove map", which are T11:
- `#esm-edit-btn` → `enter()`: re-fetch through `EvSiteMapView.refresh()`, then `setMode('edit')`, and fill `#esm-editbar` with the status, the "Next marker" picker button, `+ Add marker`, `?` (a help popover listing the keys) and `Done`. Leave a placeholder `<span id="esm-editbar-file"></span>`, which T11 fills with Replace and Remove.
- Drop: on `pointerdown` over `#esm-img` in edit mode, remember the point; on `pointerup` with movement < 5 px, call `percentFromPoint`. A kind with `suggest` → save at once (add with `newClientKey()`) and open the editor with the text selected. Otherwise create a local unsaved marker and open the editor; the first label commit sends the add; Esc or an empty label removes it.
- Drag: `pointerdown` on `.esm-marker` → `setPointerCapture`, `grabOffset`; `pointermove` → `dragPercent` on a fresh rect, update `li.style.left/top`, `placeLabels([id])`, and auto-scroll the viewport near its edges; `pointerup` → save `{X, Y}`. In edit mode `.esm-marker { touch-action:none }`.
- Keyboard on a focused marker: `keyStep` → move, debounce the save 600 ms, `announce(announcePosition(...))`; Enter → editor; Delete/Backspace → delete flow; Esc closes the editor. Markers get `tabindex` in `tabOrder`. Set the DOM order to match, or use `tabindex` values.
- The marker editor (`#esm-poi-editor`, a panel beside the marker flipped to stay in the window; a bottom sheet at ≤700 px) has:
  - the label input (`maxlength=60`, Enter commits);
  - an icon button opening the picker (three headed groups from `catalogue.groups`, a grid of buttons each with `aria-label` and `data-tip` = `name`, arrow keys moving within the grid);
  - 8 swatches plus Default (each `aria-label` the colour name, `aria-pressed`);
  - "Also called" (comma separated; hint "Other names people use for this place, so the schedule recognises them");
  - the read-only position (`formatPosition`);
  - Delete and Done.

  Double-clicking a label edits it in place.
- Delete: `knConfirm("Delete 'Main Field'?" + (inUse && last ? " 6 schedule items use this location. They keep the words 'Main Field' but will no longer link to the map." : ''), fn, 'Delete marker')`. Count `inUse` on the client from `EvConfig.schedule` and the place's keys.
- The save queue: one request at a time, with pending changes per marker merged (`mergeChange`). Each marker has a `seq` counter; replies with `isStaleReply` are ignored. The status reads `Saving…`, `All changes saved` or `Couldn't save · Retry`. On status 1/3, revert the marker to its last saved state and show the server's `error`. On a network error or status 5, stop and keep the queue; Retry resends (an add reuses its `ClientKey`). On `conflict`, take `reply.poi` and show "Someone else changed 'X'. Showing their version." On `gone`, remove the marker with a notice. After each success, replace `EvConfig.siteMap.pois` (new array) and fire `esm:changed`. On `relabeled > 0`, show "Renamed. N schedule items now say 'Y'." and call `window.evRefreshScheduleGrid && evRefreshScheduleGrid()`. While the queue is not idle, `beforeunload` is set; it is removed when idle. Window `focus` with an idle queue → `EvSiteMapView.refresh()`.
- `Done` → `exit()` → `setMode('view')`.
- CSS: the edit bar, editor panel, picker and sheet, themed for both modes. Inputs in the editor use `html[data-theme="dark"] #theme_container .esm-poi-editor input` to beat the site rule. `.esm-editing .esm-img { cursor: crosshair }`.

- [ ] **Step 1: Implement** (no unit tests; the pure parts are T2's).
- [ ] **Step 2: Verify in the browser** as the dedicated editor account through the proxy:
  1. Edit is offered only with the permission (a feast-only staff account sees no button);
  2. clicking drops a marker; type a label, reload → it is there;
  3. drag, reload → it moved; arrows move a focused marker and the live region speaks;
  4. choosing Restrooms and clicking three times gives three Restrooms;
  5. delete asks through the in-page modal;
  6. block the network in devtools → `Couldn't save · Retry`; unblock and Retry → saved, with no duplicate;
  7. computed styles of the edit bar and editor in both themes.

  Run `node --no-maglev --test tests/js/esm-core.*.test.js` and expect `fail 0`.
- [ ] **Step 3: Commit** (owned files), message `Event site map: edit mode, markers, save queue`.

---

### Task 10: Places in the schedule (form, list, board popover, typed entry)

**Owns:** `orkui/template/revised-frontend/Eventnew_index.tpl` (the schedule list Location cell, 1285, and the schedule form Location field, 2761, only), `orkui/template/revised-frontend/script/revised.js` (schedule form open, fill and save at 10844, 10976 and 11034-11071, plus one new function block next to them), `orkui/template/revised-frontend/script/event-board/evb-edit.js`, `evb-entry.js`, `evb-view.js`, `orkui/template/revised-frontend/style/event-board.css`

**Interfaces — Consumes:** `EvBoardCore.placesFromPois`, `placeIndex`, `placeKey`, and the parse result fields `place`, `locationGuess`, `locationChoices` (T3); `EvSiteMapView.placeFor` and `iconHtml` (T7; `EvSiteMapView` may be absent on pages without the map script, so guard every call); `EventSiteMap::placeKey` and `iconFor` (PHP); `$SiteMap`.

Implement spec 6.10 items 1-4 and 6.11's UI items:
1. **List cell (1285):** when `$SiteMap['PlaceKeys'][EventSiteMap::placeKey($item['Location'])]` is set, render
   `<button type="button" class="esm-place-link" data-place="<Name>" data-tip="Show on the site map"><i class="fas <iconFor fa>" aria-hidden="true"></i> <Location text as typed></button>`.
   Otherwise render the plain text, as now. (T7's delegated handler does the rest.)
2. **Form (2761 and `revised.js`):** the input stays free text. Add `evSchedLocationAc()`, a `kn-ac-results` dropdown positioned with `tnPositionAcFixed(input, list)`. It opens on focus and filters as you type, with two groups: "On the site map" (icon, name, alias matches) and "Used in this schedule" (other `EvConfig.schedule` locations whose key is not a place). Up, Down, Enter and Esc work. Add an "on the map" mark (`.ev-sched-loc-mark` with the place icon) inside the field's wrapper when the text is a place. On save (11034), when `placeKey(text)` is a place label key or alias key, send the place's `name`. Bind it once, in the form's open path (10844, 10976). **Not** a native `datalist`, **not** jQuery UI.
3. **`evb-edit.js`:** add a `places()` helper. It returns `C.placesFromPois(((cfg().siteMap || {}).pois) || [])`. Because that call is memoised on array identity, it stays fresh when T9 replaces the array. `entryContext` adds `places: places()`, and any other `parseLines` / `parseEntry` context built in this file gets `places` too. Add an `esm:changed` listener that re-runs the open entry's parse when one is open (use the existing re-parse hook in this file).
4. **`evb-entry.js`:**
   - `locationOptions(query, locations, places)` returns map places first, each `{label, insert, exact, icon, place:true}` (matching the name or an alias by `placeKey` prefix or contains, `insert` = the name), then locations whose key is not a place. Its callers pass `ctx.places`.
   - The menu heading (518) is `'Places'` when the list contains a place, else `'Locations in this schedule'`.
   - The location chip shows `EvSiteMapView.iconHtml(...)` when `r.place`. When `r.locationGuess` it gets class `evb-chip-guess` and `data-tip="Matched to <name> on the site map"`.
   - While an `@` query is typed (`leadQueryAt`), a "Places" group sits above the people when the query's `placeKey` begins a map place's key. Choosing one replaces `@text` with `at <Name>`.
5. **`evb-view.js` popover (239):** when `EvSiteMapView && EvSiteMapView.placeFor(item.Location)` returns a place, the Location row value is the same `.esm-place-link` button markup as item 1, built in JS with `esc()`.
6. **`event-board.css`:** `.esm-place-link` (an inline text button with the place icon, focus ring `--evb-ring`, dark mode), `.evb-chip-guess` (a dashed border), the location dropdown rows and `.ev-sched-loc-mark`, each with `html[data-theme="dark"]` rules.

- [ ] **Step 1: Implement.**
- [ ] **Step 2: Run the JS tests:** `node --no-maglev --test "tests/js/**/*.test.js"`. Expected: `fail 0` (`evb-view.*` and `evb-store.*` must stay green).
- [ ] **Step 3: Verify in the browser** (editor account, event with markers Main Fighting Field (alias Battlefield) and Feast Hall):
  1. the schedule form's Location list shows "On the site map" with icons; picking one saves the place spelling;
  2. the quick line `4pm Tournament at Main Fighting Field` gives a location chip with the place's icon; `Quest at Main Field` gives a dashed guess chip with the tip; `@Main` offers the place under "Places" above the people;
  3. the list row's location is a button that opens the Map tab and rings the marker;
  4. the board popover shows the same link;
  5. both themes.
- [ ] **Step 4: Commit** (owned files), message `Schedule: site map places in the form, list, board and typed entry`.

---

### Task 11: Upload, replace, remove, empty state

**Owns:** `orkui/template/revised-frontend/script/event-site-map/esm-edit.js` (append), `orkui/template/revised-frontend/style/event-site-map.css` (append an `/* ---- Upload ---- */` section)

**Interfaces — Consumes:** `EvSiteMapEdit.post`, `setBar` and `enter` (T9); `EvSiteMapCore.fitEdge` and `aspectDiffers` (T2); `#esm-empty`, `#esm-editbar-file`, `EvSiteMapView.refresh` (T7).

**Produces:** `EvSiteMapEdit.prepareUpload(file) → Promise<{blob, width, height, type}>`. It rejects with `{message}` using the exact spec text "That file isn't a picture this page can read. Save your map as a JPEG or PNG and try again."

- [ ] **Step 1: Implement `prepareUpload`** per spec 6.5 "In the browser":
  - `accept="image/jpeg,image/png,image/webp"`;
  - a PNG ≤ 921,600 bytes whose longest edge is ≤ 2400 is sent untouched (read its size with `createImageBitmap`);
  - anything else is decoded with `createImageBitmap(file, {imageOrientation:'from-image'})`, falling back to an `Image` element and an object URL. It is drawn on a canvas filled white, sized by `fitEdge(w, h, 2400)`, and encoded with `canvas.toBlob('image/jpeg', q)`. Try `q` 0.86, 0.8, 0.72, then scale the size by 0.85 and repeat from 0.72, for at most 6 rounds, until the blob is ≤ 921,600 bytes;
  - a final blob over budget → reject with "That picture is too large to upload.";
  - send with `post('sitemap_image', fd)` using an `AbortController`. While it uploads, the bar shows "Uploading…" with a Cancel button that aborts.
- [ ] **Step 2: Empty state** in `#esm-empty`, when there is no map, with the exact spec 6.9 "Starting" copy, an **Upload image** button and its hint line. Success → `EvSiteMapView.refresh()`, then `EvSiteMapEdit.enter()`. T13 adds a second button here later.
- [ ] **Step 3: Replace and Remove** in `#esm-editbar-file`. Replace: when markers exist and `aspectDiffers(old, new)`, show an in-page dialog (`#esm-replace-dialog`, `role="dialog"`, focus trapped, Esc = Cancel) with the text "The new picture is a different shape, so your N markers may not line up." and the buttons **Keep markers**, **Remove all markers** and Cancel. They send `Markers=keep` / `clear`. With the same shape, send `keep` without asking, then `setBar('Markers kept. Check they still line up.')`. Remove: `knConfirm('Remove the site map and its N markers? Schedule items keep their location text.', …, 'Remove site map')` → `post('sitemap_remove')` → `refresh()` → `exit()`.
- [ ] **Step 4: Verify in the browser:**
  1. upload a 12 MB phone JPEG → it is stored at ≤2400 px, and the network panel shows the request body under 921,600 bytes;
  2. a sideways photo comes out upright;
  3. an SVG or PDF gets the message and nothing is sent;
  4. a small PNG drawing is sent byte-identical (compare the stored file's size with the original's);
  5. replace with a different shape asks; Keep keeps the markers;
  6. remove asks and returns to the empty state;
  7. the dialog in both themes.
- [ ] **Step 5: Commit** (owned files), message `Event site map: upload, replace and remove`.

---

### Task 12 (optional, D2): Pinch zoom

**Owns:** `orkui/template/revised-frontend/script/event-site-map/esm-view.js` (append only)

- [ ] **Step 1: Implement:** with two active touch pointers on `#esm-viewport` in **view** mode, track their distance; on move, call `zoomTo(clamp(z0 * d / d0, fit, 4), midX, midY)`; set `touch-action: pan-x pan-y` on the viewport so the browser does not page-zoom. In edit mode, one finger on a marker still drags (T9), and pinch works only on the picture.
- [ ] **Step 2: Verify** on a real iPhone and a real Android phone through the proxy (LAN address). If pinch is unreliable on either, **revert this task** and report it. The buttons and double tap remain.
- [ ] **Step 3: Commit**, message `Event site map: pinch to zoom`.

---

### Task 13 (optional, D2): Use a past event's map

**Owns:** `system/lib/ork3/class.EventSiteMap.php` (append), `orkui/model/model.EventSiteMap.php` (append), `orkui/controller/controller.EventAjax.php` (two new actions), `orkui/template/revised-frontend/script/event-site-map/esm-edit.js` (append), `tests/Integration/EventSiteMapTest.php` (append)

**Interfaces — Produces:**
- `public function ListMapCopySources($request): array`. It is authorised like `authorizeWrite`. It calls `(new EventPlanning())->ListScheduleCopySources($request)` (2277) and keeps the sources whose detail has an `ork_event_sitemap` row, returning `['Status'=>Success(), 'Sources'=>[…same item shape…]]`.
- `public function CopyMapFrom($request): array`. It takes `SourceDetailId` and is authorised on the destination; the source must be in `ListMapCopySources`, else `NoAuthorization()`. A destination that already has a map → `InvalidParameter('This event already has a site map.')`. It calls `copyToOccurrence` and returns `SiteMap`.
- Actions `sitemap_copy_sources` (GET is fine; keep the header check) and `sitemap_copy_from` (POST).

- [ ] **Step 1: Failing tests:** a source not in the list is refused; copying fills an empty destination; a destination with a map is refused.
- [ ] **Step 2: Run to fail. Step 3: Implement.** The empty state gets a second button, "Use a past event's map", which lists sources (name and date, human-readable) in a small in-page list. Choosing one → `post('sitemap_copy_from')` → `refresh()` → `enter()`.
- [ ] **Step 4: Run to pass, check in the browser, commit**, message `Event site map: start from a past event's map`.

---

### Task 14: Playwright spec

**Owns:** `tests/e2e/event-site-map.spec.ts` (new), `package.json` (add `"test:e2e:sitemap": "playwright test tests/e2e/event-site-map.spec.ts"`)

Follow `tests/e2e/event-schedule-board.spec.ts`'s env conventions: `ORK3_E2E_BASE_URL`, `ORK3_E2E_USERNAME`, `ORK3_E2E_PASSWORD`, plus `ORK3_E2E_SITEMAP_EVENT` (an `Event/detail/<eventId>/<detailId>` path with a map) and `ORK3_E2E_SITEMAP_EDIT_EVENT` (one the account can edit). Editor specs `test.skip` when those are missing, unless `ORK3_E2E_REQUIRE=1`. Seed and clean up markers through the AJAX endpoints with the signed-in page's `request` context (with the `X-Requested-With` header).

Specs (spec §8 "Browser"):
1. signed out: each marker's point is within 1 px of `x% × the image's drawn width` (+16 px frame) at 1280 and at 390 px viewports, and again after one `+` zoom;
2. markers seeded at the four corners and the four side midpoints: no `.esm-label` rect passes the `img` rect's left, right or bottom at either width;
3. the Edit button appears only for the editor;
4. click to drop, type a label, reload, present; drag, reload, moved; ArrowRight on a focused marker moves it `+1%`;
5. a stale reply: intercept `sitemap_poi_save` and delay the first reply by 1.5 s; drag twice; after both settle, the marker sits at the second position (Review Focus 1);
6. the schedule form's Location list offers the place; the quick line `4pm Tournament at Main Fighting Field` gives a chip with `.esm-pin`; the list row's `.esm-place-link` opens the Map tab and the marker gets `.esm-ring`;
7. renaming a place changes the schedule row's text after the refresh;
8. dark theme and 390 px: `scrollWidth <= innerWidth`.

- [ ] **Step 1: Write the spec. Step 2: Run** `ORK3_E2E_BASE_URL=http://127.0.0.1:19081/orkui/ npx --no-install playwright test tests/e2e/event-site-map.spec.ts`. Expected: all pass, or editor specs skipped with a message naming the missing env var.
- [ ] **Step 3: Commit** (both owned files), message `Event site map: browser tests`.

---

### Task 15 (gated, D1): What's New entry

**Owns:** `orkui/whats_new_content.php`. Run it **only** when the owner has opened a new release entry, or names one.

- [ ] Add to that release's `items`:
  `['icon' => 'fas fa-map-location-dot', 'title' => 'Event site maps', 'body' => 'Upload a picture of your event site and mark the places people need to find. Marked places can be picked as schedule locations, link from the schedule to the map, and are recognised when you type a schedule line like "4pm Tournament at Main Fighting Field".']`.
  First check that `fa-map-location-dot` exists in the 7.0.1 css (it does in FA 6+); if not, use `fa-map-marked-alt`. Do not bump `WHATS_NEW_VERSION` / `ORK_VERSION` unless told to. Commit message: `What's New: event site maps`.

---

### Task 16: Final verification (run by the controller or one Sonnet agent; report results, fix nothing silently)

**Local serving** (worktree is not served by :19080's `/orkui/`):

```bash
mkdir -p .superpowers
cp ../../../.superpowers/wtproxy.py .superpowers/wtproxy.py
# point it at this worktree's real path, and route the new upload folder to it too
python3 - <<'EOF'
p='.superpowers/wtproxy.py'; s=open(p).read()
s=s.replace('for prefix in ("/orkui/", "/orkservice/"):','for prefix in ("/orkui/", "/orkservice/", "/assets/event-sitemap/"):')
s=s.replace('path = "/.worktrees/" + NAME + path','path = "/.claude/worktrees/" + NAME + path')
open(p,'w').write(s)
EOF
python3 .superpowers/wtproxy.py event-site-map 19081   # run in the background
```
Use `http://127.0.0.1:19081/orkui/index.php?Route=…`, **never `localhost:19081`**: browser cookies would collide with the owner's session on :19080. Proof: `curl -s http://127.0.0.1:19081/orkui/template/revised-frontend/script/event-site-map/esm-core.js | md5` equals `md5 -q orkui/template/revised-frontend/script/event-site-map/esm-core.js`. The worktree has **no login bypass**: sign in with the dedicated test account (D3). Never sign in, out or replace the session as `heraldsbridge` / `admin`. `.superpowers/` is git-ignored; do not commit it.

- [ ] `node --no-maglev --test "tests/js/**/*.test.js"` → `fail 0`.
- [ ] `ENVIRONMENT=TEST php -d memory_limit=-1 ../../../vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=/tmp/esm-phpunit --testsuite unit` → `OK`.
- [ ] The same command with `--testsuite integration` → `OK` (record any pre-existing failures, and check them against `master` before blaming this branch).
- [ ] `ORK3_E2E_BASE_URL=http://127.0.0.1:19081/orkui/ npx --no-install playwright test tests/e2e/event-site-map.spec.ts tests/e2e/event-schedule-board.spec.ts` → pass.
- [ ] `git diff master...HEAD --stat` lists no `class.Authorization.php`, no `template/default/`, and no `.superpowers/`.
- [ ] `grep -rn "title=\"" orkui/template/revised-frontend/script/event-site-map/ orkui/template/revised-frontend/style/event-site-map.css` → nothing. `grep -rnE "\b(alert|confirm|prompt)\(" orkui/template/revised-frontend/script/event-site-map/` → nothing.
- [ ] `grep -rn "Normalizer\|intl_" system/lib/ork3/class.EventSiteMap.php` → nothing.
- [ ] Browser click-through (editor account, 1280 px, then a 390 px iframe, each in light **and** dark):
  1. an event with an address but no map: the Map tab shows Google under "Getting there";
  2. editor, no map: the empty state shows; upload works and goes into edit mode;
  3. drop Restrooms ×3, a Pin labelled "Main Fighting Field" with alias "Battlefield", and Feast Hall;
  4. markers at the edges have their labels inside the picture;
  5. zoom +, −, Fit; double click;
  6. a quick line `4pm Tournament at Battlefield` → location Main Fighting Field with its icon;
  7. the list row link → the Map tab rings the marker; `#ev-tab-map?place=Feast%20Hall` deep link;
  8. rename Main Fighting Field → Main Field → the bar says how many items changed and the list updates;
  9. delete Feast Hall → the confirm names the items that use it;
  10. replace with a different shape → asks;
  11. remove the map → the schedule text stays;
  12. signed out: the map and places list are visible, with no Edit;
  13. a draft event as a stranger: no map leaks;
  14. print preview: markers stay on their points.
- [ ] Record every result (pass/fail with output) in the final report. Do not change code in this task: failures go back to the owning task's implementer.

### Task 17: Code review

- [ ] Dispatch a reviewer (Opus, high effort; **not** Fable) on `git diff master...HEAD`, ignoring the uncommitted `class.Authorization.php`. Give it this plan, the spec, and the "Rules for every task" section as the checklist. Lenses:
  - layering (no SQL outside `system/lib/ork3/`);
  - gateway exposure (every public `$request` method checks token and permission);
  - SQL safety (ints cast, text bound);
  - transactions and rollback paths;
  - file cleanup on every failure path;
  - parser regressions;
  - dark mode, `data-tip`, no native dialogs;
  - accessibility (keyboard, focus return, live region).
- [ ] Triage findings with `superpowers:receiving-code-review`. Check each against `master` (about 60% of PR findings in this repo are pre-existing) and fix only those this branch introduced, each in the owning task's files, with tests. Re-run Task 16's automated checks after the fixes.

---

## Self-review

- **Spec coverage:**
  - §6.1 → T0; §6.2 → T0/T1/T3; §6.3 → T1/T4/T5/T6; §6.4 → T5; §6.5 → T4/T11; §6.6 → T1/T7.
  - §6.7 → T6/T7; §6.8 → T7 (+T12 pinch); §6.9 → T9/T11; §6.10 → T10; §6.11 → T3/T10.
  - §6.12/6.13/6.14 → T7/T9/T10/T11 CSS and the verification in T16; §6.15 → T8/T13; §6.16 → T4/T5 auth plus T6's page-data test.
  - §8 → the T1-T5 unit and integration tests, T2/T3 JS tests, and T14.
  - Original request: upload (T4/T11), X/Y percent (T0/T2), category icons + 15 site icons + shapes (T1), edge-aware labels (T2/T7), selectable locations (T10), parser (T3).
- **Names used across tasks:**
  - `placeKey`, `placesFromPois`, `placeIndex`, `buildPlaces`, `clientData`, `clientPoi`, `forOccurrence`, `copyToOccurrence`, `unlinkFilesForDetails`, `relabelScheduleLocation`;
  - `EvSiteMapView.{render, placeFor, iconHtml, showPlace, refresh, setMode, announce, placeLabels}`, `EvSiteMapEdit.{enter, exit, post, setBar, prepareUpload}`;
  - DOM ids `#esm-root`, `#esm-editbar`, `#esm-editbar-file`, `#esm-empty`, `#esm-edit-btn`, `#esm-live`, `.esm-place-link[data-place]`;
  - event `esm:changed`.

  Each is defined in exactly one task's Produces block and used with the same spelling elsewhere.
- **Placeholders:** none. The open choices (glyph outline technique, popover positioning code, auto-scroll speed, dropdown markup) are spec §10's "left to the builder".
