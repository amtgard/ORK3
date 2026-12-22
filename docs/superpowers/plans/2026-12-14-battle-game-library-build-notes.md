# Battle game library: build notes

Running log of deviations from the plan and README, and of facts found while building.
Where the plan and README disagree the README wins; where either disagrees with the real code, the real code wins and the difference is recorded here.

## Phase 1: write and keep

### Deviations from the plan or README

1. **DB helpers are depth-counted.** The README says the `Survey`-style helpers (`fetchAll`, `fetchRow`, `exec`, `abort`) do not count transaction depth. In `YapoMysql`, `BeginTrans`/`CommitTrans` are depth-counted. The README's rule was followed anyway (callees never begin or commit; only `create`/`update`/`delete` own the transaction), so the difference changes nothing observable.
2. **Validation error keys.** `BattleGameCatalog::validateCore` keys errors `core.<field>`; list rows are `<list>.<i>.<field>`, row-level `<list>.<i>`, list-level (row cap) `<list>`. The JS form resolves an error by trimming trailing segments until it finds a control.
3. **`team_count_*` of 0 are treated as unset** by `deriveTotals` (PHP and JS), so "0 teams" cannot zero a total.
4. **Kingdom-share officer rule follows README 5.7**, not the plan's matrix: a park officer does not see a kingdom-visible row; the kingdom share needs `officer_kingdom_ids`. The viewer test matrix reflects the README.
5. **Extra model delegates.** `Model_BattleGame` gained `persona()`, `limits()` and `csrf_current()` so controllers never reference domain classes directly (`orkui/` talks only to the model).
6. **Card `url`** is the literal `index.php?Route=BattleGame/game/{id}` built in the domain (no `UIR` in `system/lib`); the template prefixes nothing.
7. **Fixture facts are illustrative.** Some `research-examples.json` entries carry invented but plausible details (for example Elfland `secret_timing` text, an example.org rules URL for Phoenix Ball). They exercise the schema; they are not claims about those games.
8. **Empty-parameter objectives** are returned by the catalogue as an empty object (`(object)[]`) so they encode as `{}`; JSON read back from older rows may still arrive as `[]`, and the form treats an array as `{}`.
9. **`get()` returns rendered HTML for all eight Markdown fields**, and the source Markdown only when the caller can edit.
10. **Duplicate set rows.** A duplicate mode is a validation error; duplicate purposes and tags are silently deduplicated.
11. **Markdown links.** The Parsedown subclass keeps an anchor only for http, https and mailto (`rel="noopener nofollow ugc"`); other schemes become plain text, and images become their alt text.
12. **Seeding teams** (`seedTeams`) rekeys seeded rows against keys already in the document (`rekey` in `battlegame-edit.js`) so a seeded team can never share a key with another row.
13. **Nav kill switch** reads `BGL_ENABLED` with `!defined(...) ||`, so an install whose `config.php` predates the define keeps the feature on. Only `config.dist.php` was edited.
14. **Colours** for the team swatches in `battlegame.css` are copied from `BattleGameCatalog::TEAM_COLORS` (light and dark). Change one, change the other.

### Not verifiable in this environment

- Playwright specs cannot run here (they need the docker stack at 127.0.0.1:19080).
- The pages were rendered through a throwaway PHP script (controller plus template, output scanned for warnings) and the form was driven in headless Chrome against a stubbed endpoint (load, edit, save payload, server errors on a 390px viewport). The real site CSS tokens (`--ork-*`) were not loaded there, so colours and spacing need a look by eye, including the dark theme.
- The migration is applied to the local `ork_test` only. The docker `ork` and `ork_test` databases need it applied, and `ork3-php8-app` needs a restart, before the pages work there.

### Known gaps

- Class restrictions show as "Class" plus the (empty) subject on the read view; the class name is not resolved there. The form picks the class from a list.
- The view page has an empty `#bgl-layouts` container for phase 6.
- `layoutRefsCleared()` returns 0 until phase 6.

### Review fixes (phase 1 review, commit "Battle games: review fixes (phase 1)")

All eight minors and all six nits were fixed. Regression tests came first where the fix is behavioural.

- **M1** `inlineImage` no longer calls the guarded `inlineLink`; test `testRenderMarkdownImageWithBadTargetRaisesNoWarning` turns warnings into exceptions.
- **M2** `cleanField` (`md`) refuses text over 65,535 bytes with "This text is too long to store. Shorten it." Test in `BattleGameCatalogTest`.
- **M3** `showErrors` reports errors on hidden controls in the status line (with the field label) and un-hides the field's "kept" note. Pure part: `BglCore.partitionErrors`.
- **M4** `post()` no longer overwrites the token. A `csrf` response (`BglCore.saveOutcome`) shows a "Session expired" alert and reloads.
- **M5** `BglCore.editTracker` counts edits; a save only clears `dirty` when nothing changed while it was in flight ("Saved (you have newer changes)" otherwise).
- **M6** Chose the client-side option: after a successful create the form calls `get` and adopts the server's credits and (normalised) tags, unless the user has typed since. `update` is unchanged, so removing every credit on an existing game still works.
- **M7** `Controller_BattleGame::pageParam()` clamps `page` to 1..100000.
- **M8** Renamed the export to `root.BglCore` / `window.BglCore` (matches README 5.1, which needed no change). No plan file named the old global.
- **N1** `[hidden]` rule is now `.bgl-root [hidden]`.
- **N2** Deviation from the suggested fix: the status line toggles `bgl-status-err` (light and dark rules), not `bgl-err`, because `clearErrors()` empties and hides every `.bgl-err`, which would wipe the status line.
- **N3** Markdown link titles are dropped (README 5.9: no native tooltips).
- **N4** Undo keeps a field-to-value map across mode ticks and reverts only fields still holding the auto-filled value (`BglCore.undoableFields`).
- **N5** `Controller_BattleGame::idParam()` takes the leading segment (`12/34` is game 12).
- **N6** `validateDocument` answers `<list>: Bad list.` for a list posted as a non-array (a missing key still means "no change" by design).

Tests added: `tests/js/bgl-core.review.test.js` (5), plus cases in `BattleGamePureTest` and `BattleGameCatalogTest`. The form changes were also driven in headless Chrome against a stubbed endpoint (create, sync after create, a hidden-field error).

## Phase 2 (share and browse)

Commits: pure helpers, sharing, `visibleWhere`, ranking (`BattleGameSuggest`), search, model and Ajax endpoints, library page and share panel, guide and e2e.

### Deviations and decisions

- **`suggest_candidates`**: phase 8 owns that `LIMITS` key, so fit sort reads `LIMITS['suggest_candidates'] ?? 500`.
- **Ranking**: the arithmetic note ("odd number for two teams") beats the tier note. "Too few for even teams" applies only to `per_team` basis; the odd-number check applies to `two_team`, `multi_team` and `many_small_teams`. `players_min` is an extra input key of `rank`.
- **Fit sort** lists only great and fits rows; unknown and stretch rows are dropped (a game outside its range is never listed). Its `Total` is the SQL count of candidates, not the number listed.
- **`via_slug`** is true whenever the slug presented matches the game's current slug (owner included). The page then sets `no_index` and shows the "shared link" note.
- **Slug exposure**: the domain `get()` returns `share_slug` only when `can_edit`; the Ajax and controller layers turn it into `share_url` for the owner. A bare slug never reaches anyone else. `get` by slug is allowed signed out.
- **Hold**: `hold_by` already existed as a column, so `setVisibility` / `setShareLink` refuse a held game with `HOLD_MESSAGE`; the share panel is disabled and shows the message.
- **`update`** runs `profanityErrors` for games that are shared or linked (not for private drafts).
- **Fixture**: the trait gained `shareOrg()` and `completeGame()`.
- **Scope tabs**: All, My park (needs a home park), My kingdom (needs a home kingdom), Mine (signed in). An unavailable `scope` falls back to All. Signed-out users get All only.
- **Paging**: `normalizeFilters` uses `clampedInt`, so `per_page=500` clamps to 100 rather than falling to the default.
- **Ajax**: actions delegate to private `*Body()` methods so unit tests can call them. `CSRF_EXEMPT = ['get','preview_md','search','tags']` (pinned by test).
- **Constraints memory** is browser local storage (`bgl-constraints`), offered with a button, never applied automatically. "Forget them" clears it.
- **N-players input** is the `players` filter; "Best fit" is `sort=fit`.
- **Share panel problems** link to `BattleGame/edit/{id}#bgl-sec-<section>` via `BglCore.sectionOfField`.
- Tag suggestions in the editor reuse the `tags` action through a `<datalist>`.
- `docs/battle-game-library-guide.md` ends with the proposed What's New text; `whats_new_content.php` is untouched (D14).

### Runtime-only items not run here

- The Playwright spec (new phase 2 tests) needs the docker stack at 127.0.0.1:19080; it has been type-checked for syntax only.
- FULLTEXT behaviour on the docker server (stopwords and `innodb_ft_min_token_size`); the `q` tests passed against the local MariaDB.
- The migration is still only applied to the local `ork_test`; the docker databases need it.
- Dark theme and the 390px layout of the library and share panel were not looked at by eye (headless render only checks markup and warnings).
- Copy-to-clipboard and the themed confirm dialogs were not exercised in a browser.

### Known gaps

- Officer unshare is phase 4 (the guide says "coming").
- Tag autocomplete only matches prefixes of two characters or more.

### Review fixes (phase 2 review, commit "Battle games: review fixes (phase 2)")

Regression tests came first for every behavioural fix.

- **I1** `search()` with `sort=fit` now sets `Total` to the number of listed (great and fits) games and adds `Capped` (true when the candidate cap was reached) to the envelope; `Capped` is false for every other sort. The index page shows "Showing the best of the most recently changed games. Add filters to narrow it." when capped (the 500 is not named in the text). Test: a per-team stretch game that passes the SQL players filter, `Total` equals the listed count and every page `1..Total` is non-empty, with and without `include_unset`. The cap itself (500 rows) is not exercised by a test.
- **M1** `fitPage()` selects only the columns `rank()` reads (and `title` for the tie-break), then loads `g.*` for the page's ids only.
- **M2** `get()` now returns `hold` for an editor: `null`, or `['reason' => null]` while `hold_by` is set. Phase 4 replaces it with the full structure.
- **M3** `constraintsFromQuery` decodes through a guard (a bad `%` escape reads as an empty string).
- **M4** The debounced search sets `sessionStorage['bgl-refocus']` and the next load refocuses `#bgl-q` with the caret at the end. Browser behaviour not run here.
- **M5** Option (a): the tier note and the arithmetic note are both shown, joined by `"; "`. The phase 2 note above ("the arithmetic note beats the tier note") applies only when the arithmetic is "not ok".
- **N1, N2, N4, N5, N8** fixed (N2 labels are Park / Kingdom / Private; N8 adds `BglCore.fieldLabel` and prefixes error items, not share-check problems, which are already worded as sentences).
- **N3 skipped:** whether a per-team role such as a captain counts toward a fixed team size is a rules question, not clearly a bug (the captain may be one of the k players). Left for phase 8, which owns the ranking inputs.
- **N6 not changed:** `BglCore.filtersToQuery` stays exported and tested; the server builds every link on the index page, so it is unused at runtime.
- **N7 carried forward:** the odd-number penalty applies to `count_basis = total` games too. Phase 8's builder must keep this or change it together with `BattleGameSuggestTest`.

## Phase 3 (copy and save)

Commits: copy with lineage and id remapping; saves and the Saved tab; copy and save UI with park and kingdom links and print.

### Deviations and decisions

- `BattleGame::copy` uses the shared `createLimitRefusal($uid)` (also used by `create`). Child rows are cloned with `INSERT ... SELECT` per `WRITE_ORDER` table, with `team_id` remapped through the team map (unmapped becomes NULL). `fetchAll` cannot tell a failed read from an empty one, so each list is COUNT-checked before and after and the transaction aborts on a mismatch.
- The source row is re-read `FOR UPDATE` inside the transaction and `canView` is rechecked. The copy is private, owned by the caller, slug NULL, scope 0, counts 0, rev 1, `parent_id` = source, `root_id` = source's root or the source. `recountCopies($root)` recounts the root's `copy_count`, excluding removed rows.
- **Seam shape for later phases:** `copyLayouts(int $fromId, int $toId, array $maps)` where `$maps = ['team'=>[old=>new], 'objective'=>[...], 'zone'=>[...]]`. `layoutRefsCleared` is still the seam for edits that drop referenced rows. Phase 6 and later must honor both.
- `get()` gained `credit` (from the pure `creditLine`), `can_copy`, `can_save`, `saved`, `save_count`, `copy_count`. Cards gained `saved` (README 5.6 extended, tests updated). `rules_url` now shows on the read view (an `a.bgl-ext` link, http and https only).
- `unsave` has no visibility check and reports `SaveCount` 0 when the game is no longer visible to the caller. `save` refuses the caller's own game. Saved scope uses EXISTS on the save table plus the normal visibility rule.
- Sorts `copies` and `saves` added. Kingdom scope with an explicit id now includes the kingdom's principalities.
- Scope routes `BattleGame/index/Park/{id}` and `/Kingdom/{id}`: login required, "Park not found." / "Kingdom not found." / "Page not found.", `no_index`, tabs hidden, `Heading` and `RoutePath` in the template data. The Park and Kingdom Reports tabs link to them (README D10).
- Print CSS hides the site chrome by id and class from `default.theme` (`#newmenu`, banners, `#wn-overlay`, `.ork-site-footer`). Not checked in a real print preview.
- Copy and save send the share slug back only when the page was opened by slug (`config.game.slug`).

### Runtime-only (not run here)

- Playwright (phase 3 describe block) needs the docker stack. Print preview, copy-button flow and the Reports-tab links were checked by headless render only.

### Known gaps

- Layout copying is a no-op until phase 6 supplies `copyLayouts`.

## Phase 4 (moderation)

Commits: domain methods; Ajax endpoints; UI.

### Rules as built

- `holdLevelFor` and `canRelease` are static and pure (matrix tests). Level: park officer of the game's park for park games, kingdom officer (kingdom or principality) for kingdom games, admin for anything active including private ones. Release by level: admin any; kingdom officer park and kingdom holds of their kingdom; park officer park holds of their park; admin holds admin only.
- `unshare` sets private, clears the slug, writes the four hold columns, logs `unshare` with the reason. It does not bump `updated_at`. Reason is 1 to 300 characters (`Errors['reason']`). A second unshare answers "This game is already unshared." Release leaves the game private. `remove`/`restore` are admin only; restore needs a removed game; remove of a copy recounts the root.
- `get()` carries `hold` ({level, reason, at, by_persona, scope_label}) for the owner and anyone who can release, plus `can_moderate`, `can_release`, `can_remove`, `can_restore`.
- `activity` is allowed for admins, and for owner or moderator of an active game; a `copy` entry's source id is hidden when the caller cannot see the source.
- Ajax: `unshare/release/remove/restore` need login and CSRF; `activity` is login plus CSRF-exempt (pinned list now `get, preview_md, search, tags, activity`). The `subject` param must be `game` or `field`; `field` answers "Not available." until phase 5. Responses carry `visibility` and `game_status`.
- Library: admins get a Removed tab (`scope=removed`, admin only, `0 = 1` for others); cards there are marked Removed.

### Decisions to review

- **D21:** a releasing officer can read a held private game (park or kingdom holds only) so the Release button has somewhere to live. An admin's authority never opens a private game for reading outside the removed or hold paths.
- Admin may unshare or remove any active game, private ones included.
- The viewer array is cached per `BattleGame` instance; tests that change authorization mid-test use a fresh instance.
- The unshare and remove dialog is a custom themed dialog (no prompt helper exists), built with `createElement` and `orkDialogTrap`.

### Runtime-only (not run here)

- Playwright (phase 4 describe block) not run. Never sign in as an admin in a browser. Dark theme, 390px width and the focus trap in the reason dialog were not looked at by eye.

## Review fixes (3-4)

Commit "Battle games: review fixes (phases 3-4)". Regression tests came first for every behavioural fix
(`BattleGameHoldReleaseAndCopyTest`, `BattleGameConcurrencyTest`, and edits to the pure and moderation tests).

- **I1** `copy()` refuses a held game (Status 3, checked on the first read and again on the locked row); a releasing officer who may read the held game gets the same answer as the owner; everyone who cannot see it still gets not found. `can_copy` and `can_save` are false while held. README D23.
- **I2** Decision (a), tightened. `scope=held` (admin-only Held tab, admin-held games only), `mayReadHeld` admits an admin for `hold_level = 'admin'` only, D21 reworded (also covers N1). **Deviation from the review's wording:** an admin can no longer unshare a *private* game (it looks missing to them, `holdLevelFor` returns null for admin on a private row). Without that, an admin could "hold" any private draft and then read it through the new admin-level reader, which would have broken the guarantee that admin authority alone never opens somebody's private game. Removing a private game (and then reading it as removed) and the history endpoint stay admin powers by design (D21). The earlier note "admin may unshare private ones" no longer holds.
- **M1** `get()` computes `can_copy` from `canView` (not `mayReadHeld`), adds `can_unshare` (active, not held, `holdLevelFor` non-null), `can_moderate = can_unshare || can_release`, and `can_release` only on active rows. Template and `BglConfig` use `can_unshare` for the Unshare button.
- **M2** Lock order is now the lineage root row, then the row itself, in `copy`, `remove`, `restore` (new `lockRootThenRow`), and the game row before the save row in `save` and `unsave`. Reproduced with two real PHP processes started on a shared barrier (`tests/Support/bgl-concurrency-worker.php`, `BattleGameConcurrencyTest`: 25 games saved by two players at once, an unsave/save race, and 12 + 12 copies of two siblings of one root). Before the fix all three tests failed on every one of three runs with "Could not save/copy the game."; after it they passed 5 of 5 runs. Still probabilistic by nature, but it reproduced every time before the fix.
- **M3** New hold level `parent` and viewer key `officer_via_parent_kingdom_ids` (README D24). The label on the banner is the parent kingdom's name. Edge: an officer who holds both a principality directly and its parent kingdom holds at `parent` (the stronger level). Existing `kingdom` holds on principality games keep working.
- **M4** Chose (a): refuse (D25). The Saved tab is unchanged.
- **M5** The user guide has sections for copy, save, park and kingdom pages, officer unshare and release, and admin remove, held and removed.
- **N1** folded into D21. **N3** history shows "Shared with park → kingdom" (labels map in `battlegame-view.js`). **N4** kept "Copied from", README D27. **N5** print CSS restores swatch colours. **N6** noted: `copy()` checks the daily limit before locking, so parallel copies can overshoot 30 a day by a few (acceptable, as in `create`).
- **N2 skipped:** the phase 4 plan explicitly says not found, and the review calls the change optional.
- **N7 skipped:** whether officers should be anonymous to owners is a product decision (the plan asks for the persona); left for the owner.

## Phase 5 (field bases and the map editor)

Commits (each "Battle games: ..."): field tables and map catalogue; field document validator and shared fixtures;
map core; field bases: storage, versions, sharing, clone, transfer; field JSON actions and pages; map renderer; map editor store; map
editor base mode; map export; field list and field pages; editor polish; guide and e2e script.

### Deviations (README D28 to D36 hold the table rows)

- Environment: README section 2 instead of the plan's Docker runbook. The migration was applied to the local `ork_test` only.
- The README section 11 corrections and the phase 3-4 review adaptations were applied: `viewer()` officer lists instead of `HasAuthority` loops, `holdLevelFor` / `canRelease` / `mayReadHeld` reused with the field's own `scope_*` and `hold_level` columns, `subject` on the moderation actions and on `activity`, a field clone refuses a held field (D23), admin holds only on non-private fields (D21).
- Test fixture: `BattleGameFieldFixture` uses `BattleGameFixture`; tests call `setUpBattleGameFieldFixture()` / `tearDownBattleGameFieldFixture()`.
- `canViewField` has three arguments (D29). `BattleGameField` is not `final`: phase 6 overrides `pinnedVersions()` and `onRulesChanged()` (protected stubs; the field tests override the first in an anonymous subclass).
- Added `bgm-dialog.js` (themed dialogs shared by the editor and the field page; `orkConfirm` is used when the page has it).
- The editor's blank start (D32), the field list rendered by PHP (D33), rules edited in the editor (D34), the attribute whitelist (D35), moving no-go zones (D36).
- JSON depth is `map_depth + 1` for PHP (D31). The fixtures include `field-err-too-deep`.
- The map catalogue gained `FIELD_SURFACES` and `FIELD_ENVIRONMENTS` (the plan had a "surface key" without a list) and `LIMITS['field_change_note']`. `forClient()` carries `map` (the `mapCatalog()`), and `tests/fixtures/battlegames/catalog.json` was regenerated.
- A cells element that ends up empty is removed with its attached labels; `paintCells` on a no-go zone that ends up empty removes the zone.
- Field actions answer `Field not found.`; the shared moderation actions with `subject=field` answer the same for a game id (each subject reads only its own table).
- `activity` rows for fields use `copy` (clone) and `transfer`.

### Tests

- PHP: `BattleGameMapTest` (48, runs every shared fixture), `BattleGameFieldPureTest`, `BattleGameFieldTest` (26), `BattleGameFieldAjaxTest`, `BattleGameFieldPagesTest` (renders the real controller and templates with hostile text), catalogue and CSRF pin updates.
- JS (`npm run test:js`): `bgm-core.fixtures` (the same fixture files as PHP, so a verdict drift fails one side), `bgm-core.geometry`, `bgm-core.edit`, `bgm-core.view`, `bgm-render` (vnode tree checked against the whitelist and for escaping), `bgm-store` (mocked timers), `bgm-tools` (every tool through a fake context plus the pointer plumbing), `bgm-export` (a strict reader of the SVG text).
- Headless Chrome with stubbed endpoints (not in the repo; the scripts lived in the scratchpad): the new-field dialog, painting a no-go zone, trees, polygon, line, labels with hostile text, undo and redo, saving, selecting, moving, marquee, layers, keyboard drawing, zoom, canvas resize with the drop list, site rules, modal focus, a refused save, a 390 px touch screen (tap, drag, two-finger pinch), the dark theme, SVG and PNG downloads, and the field view page (the PHP-rendered page with hostile text, tapping a zone, pan, the share panel, history, export, clone, a park-mate's view).

### Runtime-only (not run here)

- `tests/e2e/battle-game-map.spec.ts` (type-checks; needs the docker stack). `npm run test:e2e:battlemap`.
- The migration on the docker `ork` and `ork_test`, then a restart of `ork3-php8-app`.
- The real site theme and Font Awesome: the screenshots were taken with the repo's `tokens.css` and `orkui.css` only, so tool icons did not load (the buttons also carry text labels on wide screens and `aria-label`s everywhere). Check the toolbar icons by eye.
- Print preview (`window.print()` with the print sheet), the PNG download in other browsers, Safari touch behaviour, dark theme on the real pages.
- A real print of the map: fit to one page only (true-scale tiling is phase 6).

### Known gaps

- `pinnedVersions()` returns nothing and `onRulesChanged()` reports 0, so "Used by N layouts" is always 0 and a saved drawing always overwrites the current version until phase 6.
- A clone copies the current version only; version history is not copied.
- Legend of the editor's palette uses the page's own pattern definitions (it needs the map's `<defs>`, which always exist after the first draw).
- No server-side search by tag or size; the list filters are scope, name or address, and park.
- The measure tool's rings and distances are temporary (not saved), as the plan says.
- The editor does not rotate shapes, and does not snap labels to a leader target; label rotation is in 15 degree steps.
- After the local MariaDB was killed during the build, the FULLTEXT index of `ork_battlegame` had to be rebuilt (`OPTIMIZE TABLE`) before the search tests passed again. This is a local-environment effect, not a code issue.
- `class.Authorization.php` line 1024 raises "Undefined variable $sufficient" for admin rows (older code, untouched); the page tests ignore that one notice.

## Review fixes (5)

Commit "Battle games: review fixes (phase 5)". Regression tests came first for every behavioural fix.
Migration `db-migrations/2026-12-15-battle-game-field-rev.sql` (classified, applied to the local `ork_test`).

- **I1 (lost update)** `ork_battlegame_field.rev INT UNSIGNED NOT NULL DEFAULT 1`. `saveDoc($id, $uid, $rawDoc, $loadedRev, $note)` selects the row `FOR UPDATE`, refuses with `Stale` when `rev != $loadedRev`, and adds 1 on every successful drawing save (returned as `Rev`, beside `Version`). `get()` returns `Field.rev`; `field_save` reads `rev` (not `version`); `BgmStore` is now keyed on `rev` (`opts.rev`, `store.rev()`, `send(json, rev)`, adopts `res.rev` after each save, so a chained save in the one-in-flight queue carries the new value); the editor keeps `S.field.version` only for export file names. `updateMeta` and `setRules` do not bump `rev` (they do not touch the drawing). `current_version` is still maintained for pinning (phase 6 pins versions, `rev` is the concurrency token). Tests: two real loads then two saves (second is `Stale`, first survives), `rev` counts drawing saves only, the AJAX body, and a four-process race posting the same rev (`BattleGameConcurrencyTest`, `bgl-concurrency-worker.php` action `field_save`): exactly one wins. The old `current_version = 5` test is gone. README D37.
- **m1** `release()` of a field the caller can read but may not release answers Status 3 with a level-specific message (not held: Status 1 "This field is not on hold."); callers who cannot read it still get not found.
- **m2** `BattleGameMap::capErrors` / `BgmCore.capErrors`: validators report at most `LIMITS['map_errors_max']` (50) problems, then one `too_many_errors`. Fixture `field-err-too-many-errors`. The cap is applied on the way out (the walk is bounded by the document caps).
- **m3** `decode()` reads objects as `stdClass` and tags any array that stands for a JSON object but would look like a list (empty, or keys 0..n-1) with a private marker key, so `isList` / `isObj` agree with JS. Fixtures `field-err-labels-as-object`, `field-err-nogo-as-object`, `field-err-label-at-object` (all with a `raw` string, because a fixture's `doc` round-trips through PHP arrays and would lose `{}`). The marker is an unknown key and never reaches a clean document. Documents that do not come through `decode()` (tests calling `validateField` on a PHP array) keep the old reading: empty array is a list.
- **m4** JS `decode()` and `cleanText` reject lone surrogates with `bad_text`; PHP maps `JSON_ERROR_UTF16` to the same code (path ''). Fixture `field-err-lone-surrogate` (raw, with a `\ud800` escape); a direct-edit case is a JS test (PHP cannot hold such a string).
- **m5** `deleteSelection` and the canvas-resize Apply go through the same `refuse()` guard as every other commit ("Not done: ..."); `resizeCanvas` throws `RangeError('playable')` for a crop that leaves no playable cell.
- **m6** `newProblems` counts errors per code (a second error of a kind already present is new; a path shift from deleting an earlier item is not). Deviation from the review's suggested key (`code|path|id`): errors carry no id and a path-keyed set would block harmless deletes.
- **m7** Address, notes and every rule `note` / `value_text` are checked when sharing (visibility, link) and in `setRules` on a non-private field; `profanityRefusal` takes the row.
- **n1** `depthOf` is iterative and stops past the cap. **n2** `moveElements` narrows a label's `leader.to` too. **n3** a pasted label whose leader target was not copied loses the leader. **n4** `lostpointercapture` ends the gesture and drops the pointer. **n5** the field page offers no "Park" visibility for a kingdom-owned field. **n6** retired parks count for managing what they own (PHP and SQL), but are not offered as the owner of a new field. **n7** `saveDoc`, `updateMeta` and `setRules` re-check manage rights on the locked row (`lockManaged`). No deterministic regression test for n7: it needs a transfer interleaved between two statements of one request; the worker test covers the lock itself.
- Environment notes: `$SCRATCH` is not set in this container; scratch files live under the session scratchpad path.

### Unit suite drift (`--testsuite unit`, 6 errors + 34 failures vs the 6 + 23 baseline)

Not caused by this branch. Compared against base commit 33714e6 in a scratch git worktree (vendor symlinked, removed afterwards) on the same local `ork_test`: base 1,623 tests, 6 errors and 35 failures; this branch 2,267 tests, 6 errors and 34 failures. The failing test names on the branch are a subset of the base's (the one extra on base is `ScrollInkExtentsTest::testManifestIsNotOlderThanTheArt`, which compares two file mtimes that git checkout sets a second apart). The rest fail for lack of seed data in the schema-only local database (no class rows, no award catalogue, no login accounts, empty player rows), not because of code. The old "23" was most likely a different state of the local database. No battle game test is among them.

## Phase 6 (game layouts on field bases)

Commits (all prefixed "Battle games:"): layout tables and layout catalogue; layout validation, warnings, reference rewriting; layout rules in the client, site conflicts; layouts: storage, pinning, site rules; layouts follow game edits, copies and search; layout JSON actions and page; map editor, layout mode; layouts on the game page, true-scale print; layouts in the form and the library; tidy the phase 6 library e2e block; layout guide. Migration `db-migrations/2026-12-15b-battle-game-layouts.sql` (classified, applied to the local `ork_test`).

### What exists

- **Documents and rules.** `BattleGameMap::validateLayout($doc, $baseDoc, $refs)` (envelope, grid, `base` pin, `playable` only on a free grid, three fixed layers, per-type refs, containment, labels, annotations), `layoutRoles`, `layoutWarnings`, `clearRefs`, `remapRefs`, `transform` (mirror x / y, 180). `cleanLabels` and a type-table argument on `cleanElement` were extracted so fields and layouts share one code path (PHP and JS). JS twin in `bgm-core.js`; shared fixtures `layout-*.json` (34) and `site-conflicts.json`. Containment follows the phase 5 geometry definitions: a wall along the playable / no-go boundary is valid.
- **`BattleGameFit`** (pure, PHP and the JS twin): `siteConflicts` in `SITE_RULES` order with the spec 12.3 wording and the site's name when known, `layoutSiteRules`, `rollUp`, `validAcks`, `unackedConflicts`, `ruleSignature`. An ack records `{rule, sig, by, at}` and dies when the rule's value changes.
- **`BattleGameLayout`** (all layout SQL): `listForGame`, `create`, `saveDoc`, `rebase`, `previewRebase`, `dismissRebase`, `ack`, `rename`, `reorder`, `delete`, `editorContext`, `siteNotesForGame`, and the hooks run inside a caller's transaction: `onGameRowsDeleted`, `onGameSuitabilityChanged`, `copyForGame`, `recomputeForField`, `recomputeRollUp`, `recountLayouts`. Lock order is game row, then layout row; `recomputeForField` locks the affected game rows ascending first; `recomputeRollUp` upserts and deletes only the obsolete rules (no delete-all). Saves check `rev` under the lock like fields do. The field stubs are replaced: `pinnedVersions()` is the set of pinned `base_version`s, `onRulesChanged()` calls `recomputeForField`, and a failure (-1) aborts `setRules`. `get()`'s `pinned_by` is a real count.
- **Core seams filled** (no new call sites): `BattleGame::layoutRefsCleared` and `copyLayouts` delegate; `update` returns `LayoutRefsCleared` and `LayoutsNeedingReview` (names the layouts, only when a suitability column or the structure props changed); `copy` sets the copy's `layout_count`; `get` carries `layouts_summary` and (owner only) `site_notes`; cards carry `site_rules`; `has_layout` and `site_rule[]` filters.
- **Wire.** `layout_list` and `layout_rebase_preview` are CSRF-exempt, the other eight layout actions need the token. `field_rules` now reports real `layouts_affected` and `new_conflicts` (the latter counts layouts in unacknowledged conflict after the change). Page `BattleGame/layout/{layoutId}`: owner only, anyone else gets "Layout not found.".
- **Editor.** `BgmCore.setMode('layout')` switches the type table the shared editing functions read (`typesOf`), `newProblems` validates a layout against its pinned base and the game's refs (so every commit is gated by `validateLayout`), `hitTest` looks at markers, structures, zones. `BgmRender.render({layout, base, game})` draws the base dimmed (no ids, so it cannot be hit) with no-go zones at full strength, then the layout. Palette built from the game, ref pickers, Mirror for the other team, whole-layout mirror, Checks panel with conflicts and per-conflict "I have permission" tick (calls `layout_ack`), site-rules strip, density read-out, rebase notice with Review / Use the new version / Keep as is, export (SVG, PNG, print, true scale).
- **Pages.** Game page and share link: `battlegame-layouts.js` (lazy, read-only, pan / zoom, layer toggles, legend, site badges, "by permission" notes, owner notices and checklist, export). Edit form: section 15 and the section 7 notes in `battlegame-edit-layouts.js`, plus a `bgl:saved` event from `battlegame-edit.js` for "N map markers lost their team or objective". Library: card badges, "Has a layout", "Has a layout for ..." filters, "Match my field".
- **True-scale print.** `BgmExport.tiles(gridW, gridH, ftPerInch, page, overlapIn)` (pure, tested) and `printTrueScale`.

### Verification

- `ENVIRONMENT=TEST vendor/bin/phpunit --filter BattleGame tests`: 991 tests, 5666 assertions, OK (6 deprecations that were there before). `npm run test:js`: 596 pass. `BattleGameConcurrencyTest`: five tests, three runs in a row green (a new one races four saves of the same layout `rev`: exactly one wins).
- Driven in headless Chrome (`/usr/bin/google-chrome`, Playwright, stubbed endpoints; screenshots in the session scratchpad and looked at): the layout editor opening on a pinned L-shaped base, placing a Red spawn on playable ground, a drop in the no-go zone and one outside the playable area refused with a reason, a click on the base's tree selecting nothing, Mirror for the other team, undo and redo, the saves posting `rev`, a site conflict with the permission tick posting `layout_ack`, the rebase notice with Keep as is, the game page layouts section, form section 15 and the section 7 notes, and "Match my field" logic. `tests/e2e/*.spec.ts` additions exist but could not be run here (they need the docker stack).

### Deviations (README D38 to D43)

See the README rows. In short: the plan's tile count was wrong for its own page size; variant links are not copied; the layout filters are not in `FILTER_SWITCHES`; team colour pairs are theme pairs; a list of editor niceties was not built (below).

### Known gaps

- Editor: no red drop ghost (a refused drop says why instead); rings are added with a button on a selected marker, not shift-click; measures cannot be pinned; `snapToElements` is implemented and tested but not wired to the drag; free-grid layouts have no canvas-size or playable-mask controls (they are created at a size and keep it); strike targets have no bell glyph; the selection panel mirrors a selection only "for the other team", the whole-layout mirror is in the empty panel; the rebase Review lists findings from `layout_rebase_preview` but does not draw the new base.
- Pages: the layouts section of the game page has no tap-for-details popover; the soft checklist shows only the "team has no start / objective not on the map" items.
- Field versions that no layout pins any more are not deleted lazily (spec 7.3 says "may").
- `onGameSuitabilityChanged` also watches `field_w_ft`, `field_h_ft` and `battle_category` (the drawing checks read them), which goes a little beyond the plan's list.
- A copy by someone who cannot see a layout's base field keeps the pin and can render the pinned drawing (as the plan says) but not the field's name.
- No migration to remove unreferenced pinned field versions, and no UI for the field owner to see which layouts pin a version beyond the `pinned_by` count.

### For the Opus reviewer: scrutinise

1. `BattleGameLayout::writeDoc`: lock order (game then layout), the stale check, that `base` cannot change outside `rebase`, and that unacked conflicts refuse a save only for based layouts.
2. The hooks' transaction rule: `onGameRowsDeleted`, `onGameSuitabilityChanged`, `copyForGame`, `recomputeForField`, `recomputeRollUp` never start or end a transaction; failures return -1 / false and the caller aborts. `testACopyThatCannotCopyItsLayoutsRollsBack` forces one by renaming the roll-up table.
3. `recomputeForField` locks game rows ascending, then layout rows in batches; check for deadlocks against `BattleGame::update` (game row, then layouts `FOR UPDATE`).
4. PHP / JS parity: `validateLayoutAll` against `validateLayout` in `bgm-core.js`, `layoutWarnings`, `transform` (floats in label and annotation positions), and `siteConflicts` wording.
5. Containment rules (`containmentProblem`): zones refuse only no-go; markers and structures need playable; outline samples "inside" versus "hit".
6. Visibility: `listForGame` returns the pinned base drawing to every viewer of the game but the base's name only when `canViewField`; `acks` and `site_rules` are public to the game's viewers; `siteNotesForGame` and `editorContext` are owner-only.
7. The editor's `Core.setMode` is module-global state: fine for one editor per page, but check nothing else on a page that loads `bgm-core.js` assumes field mode (the game page loads the core but never calls `setMode`).
8. XSS: team names and objective labels reach the SVG only as text nodes; team colours only from the catalogue by key (`bgm-render.layout.test.js` covers a hostile name and colour).
9. `battlegame-layouts.js` sets `style` properties from legend swatch colours that come from the catalogue only.

## Review fixes (6)

Commit "Battle games: review fixes (phase 6)". Regression tests came first for every behavioural fix.

- **I1 (private field leak)** `BattleGameLayout::siteVisibleTo($fieldId, $uid)` (field active and `canViewField`, the test `listForGame` uses). `editorContext($layoutId, $uid)`, `writeDoc` and `create` conflicts go through it: a site the viewer cannot see has `name = null`, rules without `note` / `value_text` (keys and numbers stay so conflicts still compute; acks are judged on the real rules), and `siteConflicts` falls back to "this site". `previewRebase` already requires a viewable field. Test `testACopiedLayoutOnAPrivateFieldHidesTheFieldNameAndRuleTexts` (outsider copies a public game whose layout sits on a private field with notes; editor context, conflicts, `saveDoc` and the preview contain no name or note text). The controller passes the viewer; `BglConfig.site` is the redacted one.
- **I2 (transform off the grid)** PHP and JS refuse: `transform` returns `null` when any cell, rect, polyline corner or ring centre would leave the grid (nothing wraps or drops); `mirrorForTeam` returns `null`; the editor flashes "Mirroring would push something off the canvas". Shared fixture `tests/fixtures/battlegame-maps/transform-off-grid.json` (kind `transform`, ignored by the field and layout runners), asserted by `BattleGameMapTest` and `bgm-core.layout.test.js`. README D44.
- **M1 (pinned version overwritten)** Pin creators (`create`, `writeDoc` for any based layout, including rebase) read the pinned version row with `LOCK IN SHARE MODE` (`versionDoc($f, $v, true)`; MariaDB 10.11 here does not accept `FOR SHARE`) after the game lock. `BattleGameField::saveDoc` locks the current version row `FOR UPDATE` after the field row and `pinnedVersions` is a locking (share) read, so a pin in progress is waited for and then seen. Lock order game, layout, version (pin side) and field, version (save side) has no cycle. Test `testAFieldSaveWaitsForAPinInProgressAndThenKeepsThePinnedVersion` (a raw transaction holds the share lock and an uncommitted pin; a real worker process saving the field stays blocked, then makes version 2 and leaves version 1 as it was). Before the fix the worker did not make a new version. No separate rebase race test: it takes the same lock through the same helper.
- **M2** `onGameSuitabilityChanged` returns `null` on a failed UPDATE and `BattleGame::update` aborts ("Could not save the game."). Test with a signalling `BEFORE UPDATE` trigger (created and dropped inside the test, `ork_test` only).
- **M3** Layout name (create, rename), label texts, element names and notes are checked with the profanity filter when the game is shared (visibility above private, or a share link on); `BattleGameField::documentTexts` is reused. Not run when a private draft is later shared (the game's own share check does not look at layout text): a gap, see below.
- **M4** Both missing tests added: a failing layout ref rewrite rolls the game `update` back (trigger), and `setRules` aborts with the roll-up table renamed away.
- **M5** `layout-err-wall-crosses-nogo.json` (wall through the parking-lot no-go zone on the L-shaped base, `in_nogo`), run by both suites.
- **N1** `rename` and `dismissRebase` run in a transaction under the game lock. **N2** the last acknowledgement clears `needs_review` unless a marker is still unassigned. **N3** done with M2. **N4** comment added at the roll-up call. **N5** the game page offers true scale at 10 / 20 / 40 ft. **N6** the badge reads "Site capacity 16" (`base.capacity`, only when the field is viewable). **N7** unknown rule keys render no badge.
- **N8 skipped:** only matters on tiny tables, the review measured matched-row locking with 600 games. **N9 skipped:** a product question (officer releasing a held game sees no layouts), left for phase 8.
- **Known gap fixed: tap for details.** On the game page a tap (not a drag) on a marker, wall or zone shows its name, type, team, objective, zone and note in a popover under the map (text only). `setMode('layout')` is called there so `hitTest` reads the layout layers. Driven in headless Chrome (screenshot kept in the scratchpad); a note with `<b>` renders as text.
- **Known gap fixed: rebase Review.** `layout_rebase_preview` returns `new_base`; the Review dialog shows the layout drawn on the current base or the new one (toggle, new by default), a count of squares that became no-go / lost / gained, and outlines in red the elements the preview's errors point at. Driven in headless Chrome against stubbed endpoints.

### Known gaps after this round

- Raising a private game to shared does not run the profanity check over its layout text (only saves and renames of layouts on an already shared game do).
- The rebase red outline on a point marker is thin; the error list below it names the problem too.

## Phase 7 (use at my field)

Commits (prefix "Battle games:"): `rigid placement transform`, `fit check`, `adopt a layout onto my field`, `use a game at my field`, `fit and adopt guide`.

### What exists

- **Placement** `BattleGameMap::footprintBox` / `place` and the JS twins; shared `transforms.json` (hand-computed cases, `kind: transform`), identity round trips. README D45, D46.
- **Fit check** (`bgm-core.js`) `fitCheck`, `fitCheckSteps` (generator, yields `{done, total}` at least once per orientation) and `runFitCheck(input, {onProgress, sliceMs = 12})` returning `{promise, cancel()}` (a cancelled run resolves `{cancelled: true}`). Limits `fit_ok_pct` 70 and `fit_keep` 64 in `BattleGameCatalog::LIMITS` and the map catalogue (fixtures regenerated). Report: `{verdict, transform, inside, total, misfits[], terrain[], warnings, conflicts, rule_diff, distances_preserved, skipped, needs?, have?, doc, grid}`. README D47.
- **Adopt** `BattleGameLayout::adopt` (rules in its docblock), `BattleGame::copy($id, $uid, $slug, $opts)` (D48), model `layout_adopt`, Ajax `layout_adopt` (login and CSRF; `maps` cast to objects), Ajax `copy` accepts `no_layouts`.
- **Page** `BattleGame/fit/{id}?slug&layout&field`, `BattleGame_fit.tpl`, `battlegame-fit.js`; "Use at my field" on the game page; the editor "To place" tray (`readTray`, `placeFromTray`, `renderTray`, `wireTray` in `bgm-editor.js`).
- **Guide** "Using a game at your field" and the starter-games note for admins.

### Verification

- `--filter BattleGame tests`: 1020 tests, 5921 assertions, OK (6 pre-existing deprecations). `npm run test:js`: 616 pass, 0 fail.
- New: `BattleGameAdoptTest` (15: placed copy, refs remapped, own game, not-found cases, forged no-go and dx, 6-layout cap with no copy left, `with_layouts`, held game Status 3, acks never carried, own acks stored, tray, Ajax body, page config), `bgm-core.fit.test.js` (7 fixtures, a seeded property test over 200 random layouts, worst case, generator, `runFitCheck` with `mock.timers`), `bgm-core.transform.test.js`, `BattleGameMapTest` placement tests.
- **Worst case** (120 x 120 target with a 30 x 30 footprint of 400 markers, a grid of no-go blocks): 487 to 508 ms synchronously in node (bound 3000 ms). In the browser the search runs in 12 ms slices, a step yielding every 24 rows of offsets and per candidate in stage 2.
- Headless Chrome (stubbed endpoints, screenshots in the scratchpad `shots/`): the fit page for fits, fits with changes (a team start outside), does not fit and too large; the conflict list with the "I have permission" tick, the adopt request body and the stored tray (references re-pointed to the copy's ids); 390 px width and dark theme; the editor tray: a refused spot keeps the item, click-then-click and drag-and-drop place it, the tray key is removed on read. No native dialog opened; texts with `<b>` render as text.
- **Not run:** the Playwright specs added to `battle-game-map.spec.ts` (they need the docker stack; the file type-checks with `tsc`). Dark mode, the 390 px layout and the real site chrome were only checked in the harness, not on the real site.

### Deviations (README D45 to D50)

See the README rows. Smaller: the verdict `does_not_fit` still allows "Adopt anyway" (the misfits go to the tray); when every turn of the map is bigger than the grid the misfit list is not printed (the verdict line says it once).

### Known gaps

- A layout with only zones (no markers or structures) has no cell requirements in stage 1, so every offset ties and the placement is simply the one nearest the original position; stage 2 still reports what lands off the field.
- Stage 1 keeps the best 64 by cells; a placement with fewer cells but more whole elements outside those 64 is missed (the plan's accepted risk; `fit_keep` is the knob).
- `adopt` accepts any valid transform, not only the best one the client found (the server cannot re-run the search cheaply and a valid placement is all it needs).
- The fit runs against the field's current version when the page loads; if the field is saved again before Adopt, the server places the transform on the newer version and drops what no longer stands.
- The tray holds the misfits as placed by the search, so an item can start off the field; placing it is refused until the spot is valid.
- The primary button colour in dark mode (existing `.bgl-btn-primary`) is a pale blue with white text; not changed here.

### For the Opus reviewer: scrutinise

- **Fit correctness** (`fitCheckSteps`): the bit-row shifting (`shiftedRows`, the `wo + k >= tw` guard, `popcount32` on a signed `&`), the offset range (box inside the grid, not the playable box: D47), the ranking and tie breaks, the early stop, the verdict (70 percent and every team with a start keeps one), `misfit` reasons and the nearest-no-go zone lookup. Compare `place` in PHP and JS on every shape kind, especially lines on a grid edge and the corner formulas with rot 90 and 270 plus mirror.
- **Performance:** the 500 ms worst case is one orientation set on one fast machine; a 120 x 120 grid with a 1 x 1 footprint has about 115,000 offsets per orientation (not benchmarked; each offset is a handful of word operations).
- **Adopt permissions and leakage:** the not-found cases never say which of game, layout or field was missing; the held-game refusal comes from `copy`; the target field is judged with `canViewField` for the caller; the layout name is the field's name (visible to the caller); `base_rules` and field names reach the fit page only for viewable fields; `acks` are removed from the page config; no private rule text is in the report. Check `adopt` takes the locks in the documented order (game, then layout rows, then the version row share lock) and that a copy that fails after the first insert leaves nothing (the whole thing is one transaction; `copy` aborts the caller's transaction on its own failures).
- **Transform bugs:** `place` clipping of cells that leave the grid (`bad`), labels at the margin, rings at the grid edge, `remapRefs` after the placement, label and leader removal for tray ids (`stripElements`).
- **UI states:** no field, a failed `field_get`, cancel then change field mid-run (a stale run must not paint), double-clicking Adopt (`S.busy`), a lost CSRF token, a share-slug game, sessionStorage unavailable, an empty tray after discarding, the tray armed while a tool is active (the capture-phase `pointerdown` swallows the click).

## Review fixes (7)

Commit "Battle games: review fixes (phase 7)". Regression tests came first for every behavioural fix (the new fixtures and tests failed on the old code; checked by running the same test files against the old `bgm-core.js`).

- **I1 (early stop)** `fitCheckSteps` stops at the as-drawn placement only after running stage 2 on it (`scoreCandidate`, the loop body moved into a helper) and finding `inside === total`; otherwise it keeps searching. `fmsCount` is the number of requirement cells inside the orientation-0 footprint box (what the bitset pass can count), so the stop can fire for layouts whose walls lie on the box edge. Fixture `fit-early-stop-zone` (the reviewer's `early1.json`: a polygon zone over no-go; rot 180 + mirror fits all five). Brute force (the reviewer's `reffit.js` reference, f41, f42, f31 and f43, 6,000 cases): of the cases where the old early stop applied (67), 1 is still wrong (a cut case, see M1), the rest are right.
- **M1 (best-64 cut)** Both cheap mitigations: stage 1 also subtracts, per placement, the zone cells that land on no-go (second bitset per orientation); stage 2 scores the union of the best `fit_keep` overall and the best `fit_keep / 8` of every orientation (at most 128 exact placements). Measured against the exhaustive reference on the same 6,000 cases: placements with fewer whole elements than the best one 5.1 percent before, 2.1 percent after; verdict differs 1.9 percent before (111), 0.4 percent after (25). Per-orientation `fit_keep / 4` would give about 1.4 percent; kept at `/ 8` as the review said. Fixture `fit-cut-keeps-orientation-best`. Cost: the pathological "400 big polygon zones on a 120 x 120 chessboard of no-go" run takes 3.3 s synchronous (62 ms before, when the zones-only layout stopped at the first offset; the stop now correctly waits for stage 2 to pass). The longest single step is 52 ms, the rest is sliced as before. All other bench cases are within 25 percent of before (400 markers 461 ms, 400 mixed elements 542 ms).
- **M2** `distances_preserved` compares the centres of markers (doubled, so whole numbers) and terrain under a marker rasterizes the whole rect; tests with a rect capture point under rot 90 and a pond under a rect's far corner.
- **M3** The adopt answer's `dropped` is no longer ignored: element ids the server dropped that the page did not already send go to the tray, labels and annotations it dropped are counted in a note stored beside the tray (`{v: 1, items, notes}`) and shown in the tray panel ("Left out"); the report says how many labels or measurements fall off the map. Driven in headless Chrome against stubbed endpoints.
- **M4** `disarmTray()` runs on Escape, on a palette choice (`arm`) and on any tool change (`selectTool`); the armed capture handler lets pans through (space held, or not the primary button). Driven in Chrome: armed state read from the canvas class after each.
- **M5** The field picker has a third group "Other fields you can see" (`scope=all`); a `?field=` id found in no list is fetched with `field_get` and shown as "Linked field", selected. Driven in Chrome.
- **M6** `adopt` names the layout "At my field" when the target field is private; a shared field keeps its name. The guide says layouts can be renamed. Not handled: a public field that is made private *after* an adopt keeps its name on the layouts already made (rename is the remedy; a follow-up could blank layout names when a field goes private).
- **M7** `listForGame` blanks the `note` of no-go zones and removes it from elements of a base drawing the viewer cannot view. Names and labels stay (they are drawn); README D52.
- **M8** `BattleGameLayout::textsRefusal($gameId)` is part of `BattleGame::shareRefusal`, so raising visibility and switching a link on both refuse a game whose layouts carry profanity (same message, `Errors` keyed `layouts.<id>.<path>`).
- **Nits done:** N2 (`label_margin` from the catalogue in `place`, PHP and JS), N3 and N4 (the dead trimming clause is a proper bounded top-N list; the dead `skipped` branch is gone), N6 (`cell_ft`), N7 (below), N8 (`console.error` fallback), N1 (wording: "the map of your field is ..."). **Skipped:** N5 (long single step of about 35 ms with 400 polygon zones: only the pathological case, and the progress slices already keep the page usable); N9 (raw codes in the rebase Review list: phase 6 behaviour, a wording pass for all problem codes is its own task).
- N7 correction: `adopt` takes the game row lock, then the version row share lock; the source layout is read unlocked before the transaction (not a layout row lock as an earlier note said).
- **Open item "`on_park_field` and `play_log` layout-belongs-to-game"**: closed in phase 8 (below): the `on_park_field` query joins layouts on `l.battlegame_id = g.battlegame_id`, and `play_log` refuses a `layout_id` that is not a layout of the game (tests in `BattleGamePlayTest` and `BattleGameSuggestTest`).

## Phase 8: attendance-aware suggestions

### What exists
- `db-migrations/2026-12-15c-battle-game-plays.sql`: `ork_battlegame_play` (game, park, day, optional count and layout, who logged it, unique per game, park, day and logger). Classified in `tools/ork-db/manifests/migration-classification.json5`.
- `BattleGamePlay` (`class.BattleGamePlay.php`): `log` (signed in, not read-only, `HasAuthority(AUTH_PARK, AUTH_EDIT)` at the park, game viewable, date not in the future and within 30 days, count 1 to 2000, the layout must belong to the game, idempotent), `undo` (the logger, the same day), `listForPark` (officers only; unviewable game titles hidden), `lastPlayedDays`, `countForGame`, `parksFor`, `mayLogAt`.
- `BattleGame`: `headcountSql` (public static so a test can EXPLAIN exactly it), `headcount`, `classTallies`, `parkSiteRules`, `normalizeSuggest`, `suggestCandidates`, `suggest`; `get()` gains `play_count`.
- `BattleGameSuggest::rank`: recency and park boosts (D56).
- Ajax actions: `suggest`, `plays`, `play_parks` (read-only, CSRF-exempt, pinned in `BattleGamePureTest`), `play_log`, `play_undo` (CSRF). `suggest` hands a signed-in caller the CSRF token for the log button.
- `Attendance_park.tpl`: a closed `<details id="bgl-suggest">` plus a ten-line loader. The script and CSS are added on the first open only.
- `script/battlegame-suggest.js` (UMD; pure helpers tested with node), CSS `bgl-suggest*`, "We played this" on the game page (`BattleGame_game.tpl`, `battlegame-view.js`), guide section "Suggestions at sign-in".
- Slots: `BglSlots` with `suggest_filters`, `suggest_row_actions`, `suggest_row_notes`, `play_logged`.

### Verification
- `ENVIRONMENT=TEST vendor/bin/phpunit --filter BattleGame tests/Unit` and `tests/Integration` (counts in the final report); new tests: `BattleGameSuggestTest` (13), `BattleGamePlayTest` (10), `AttendanceParkLazyPanelTest` (3), recency and boost tests in the unit `BattleGameSuggestTest`, `normalizeSuggest` and CSRF pin in `BattleGamePureTest`.
- `npm run test:js` (`tests/js/battlegame-suggest.test.js`, 7 tests).
- The panel was driven in headless Chrome with stubbed endpoints on the real template block (`<details>` markup and loader copied out of `Attendance_park.tpl`): nothing fetched before open, one request on open, typed override sent as `n` and stored under `bgl-suggest:<park>:<date>`, revisit within 10 s does not refetch, We played this sends the CSRF header, Undo, rule toggle sends `rules_touched` with the remaining rules, titles containing markup render as text (no element, no script run). Screenshots read: light 1100 px, dark 390 px (no horizontal overflow); failure and nobody-signed-in states show their messages.
- The headcount query was EXPLAINed by a test: it must use an index on `ork_attendance` (the local test table is InnoDB with `idx_attendance_park_date_mundane`; production `ork_attendance` is InnoDB (`db-migrations/2026-08-21-innodb-merge-tables.sql`; `ork.sql` is an old MyISAM dump) and the same `(date, park_id, ...)` index serves it either way; run the EXPLAIN there before release).
- Static check of the Attendance controller, AttendanceAjax, `class.Attendance.php` and `model.Attendance.php`: none mentions battle games.
- Playwright specs of phases 6 to 8 type-check clean with `tsc --noEmit --strict` (mapping `@playwright/test` to the global `playwright/test`; there is no repo tsconfig). Every `#id` and `.class` selector in `battle-game-map.spec.ts`, `battle-game-library.spec.ts` and `battle-game-suggest.spec.ts` was matched against the templates and scripts: those not found literally are built at run time (`bgl-f-<name>`, `bgl-<list><i>-<name>`, `bgl-o<i>-<param>`, `bgf-verdict-<verdict>`) or live in layout files outside the battle game templates (`wn-overlay`, `nav-avatar-btn`, `pk-tab-reports`). Quoted texts were matched against the source too.

### Not verifiable here
- The three Playwright specs need the docker stack and seeded accounts (Dex_FF, Emily_BH, Loulee, an officer for the logging test); they were type-checked and read, not run.
- The play log migration on the docker databases; production MyISAM EXPLAIN; class names of casters (`BattleGameCatalog::CASTER_CLASS_NAMES = Bard, Druid, Healer, Wizard`) against the real `ork_class` rows (the local table is empty).

### Deviations
D53 to D60 in the README.

### Known gaps
- The panel is not shown to people who cannot see any game; it still opens and says there is nothing for this many players.
- The library's "recently played" favourites list was not built (the log feeds ranking and the game page count only).
- A kingdom officer cannot pick a park they do not belong to on the game page (D59); the attendance page button works for them.
- Headcount is read at request time; two people signing in at once can race the count, which the Refresh button and the focus re-read cover.

### For the Opus reviewer: scrutinise
1. `BattleGame::headcountSql`: distinct players, `event_id = 0 AND online = 0 AND mundane_id > 0`, the LEFT JOIN to `ork_class` for the caster tally (no row multiplication: one class per row), date as a validated literal.
2. Attendance privacy: the suggest response must hold counts and class names only; public viewers get the same response shape as officers except `can_log` and the CSRF token. Check `plays` for officers only and title hiding.
3. Ranking: `BattleGameSuggest::rank` windows and chips, and `suggestCandidates` window SQL (additions only, `GREATEST`/`CEIL`, one slack unit, the 500 cap ordering by most recent edit rather than by fit).
4. Sign-in performance: the only change on the attendance page is the closed details block and 15 lines of script; no PHP query was added. Confirm nothing else reads the battle game tables on that page.
5. XSS: the panel writes with `textContent` and `href` only; row `url` comes from the server (`index.php?Route=BattleGame/game/<id>`).
6. `play_log`: authority bar equals the sign-in page's, layout-belongs-to-game, idempotency under a double click, undo window.
7. `normalizeSuggest` whitelisting (`rules` limited to the four mapped keys; `field_id` only effective when it is one of the viewer-visible park fields).

## Review fixes (8)

Commit "Battle games: review fixes (phase 8)". Regression tests first for the behavioural fixes (`BattleGameHeadcountSqlTest` and `BattleGamePrintStylesheetTest` (unit, split from the old `BattleGameReview8Test`) and the integration `BattleGameReview8Test`, extra cases in `BattleGameSuggestAttendanceTest`, `tests/js/battlegame-suggest.test.js`).

- **I1** `suggestCandidates` orders by this park's own games, this kingdom's own, "range holds n", "ideal range holds n", then recency (README D65). The reviewer's probe (510 newer wide games, one older park game ideal for 8) is `testTheCapKeepsTheBestFitsNotTheNewestEdits`: the park's game is in "great"; a signed-out viewer correctly does not see it. The "capped" hint says "the best matches of many". The optional second query for recently played games was not added (recency chips only apply to candidates; the cap now keeps the park's own games first).
- **I2** One shared `BglSlots` registry with the planned `render(name, ctx, el)` and context keys, an `Addons` list in the `suggest` response and a loader (README D61). The build is corrected to the plan, so phase 9's `battlegame-x-slots.js` only has to create the registry when the panel has not (the panel does the same the other way round). Node tests drive `init()` with a fake DOM: a pre-existing registry receives the slots and the keys are present.
- **M1** `headcountSql` throws `InvalidArgumentException` for a date that is not a real `Y-m-d`; `headcount` and `classTallies` return empty answers for one.
- **M2** The game page config carries `today` (the server's date); the picker's value, `max` and `min` (30 days) use it. The `post()` helper already turned a failed fetch into a `{status: 1}` answer (so "Log it" was re-enabled); a `.catch` was added anyway.
- **M3** D62: the count in the summary, remembered filters (per park), the empty-state library link, the "Doesn't say" link with `players`, and the e2e scenario (listed, absent, stretch) added to `battle-game-suggest.spec.ts` (type-checks; not run here).
- **M4** Decision recorded as D63 (chips stay for every viewer; guide corrected).
- **M5** Print rules moved to `battlegame-print.css` (D64); `BattleGamePrintStylesheetTest` pins that the panel's CSS has none and every library page links the print file.
- **M6** D66, with the login return route carrying `field`, `layout` and `slug`. The same `?` bug existed in the game page's "Use at my field" link (phase 7) and is fixed.
- **Nits done:** N1 (undo refuses a read-only account), N3 (docblock), N4 (note corrected above), N5 (wording: "Logged for 15 Dec 2026", "Shared in this kingdom", guide says the game page has no Undo), N7 (the wrapper line of the panel is pinned), N8 (one retry of the insert).
- **Skipped, with reasons:** N2 (team-row counts for `multi_team` games change ranking semantics; needs its own fuzz against the reference); N6 (deferring `play_parks` to a click would show a useless button to every non-officer, and the cost is one `HasAuthority` per authorization row on a game page view); N9 (accepted: a layout adopted onto a park- or kingdom-visible field keeps the field's name, which is visible to anyone who can see the game, the same as the field name shown to the people the field is shared with; rename is the remedy).
- Not done: running the three Playwright specs and checking `CASTER_CLASS_NAMES` against real class names (need the docker stack).

## For later phases (5 to 10)

- The phase 5 to 10 plans still carry the README section 11 corrections that were not applied to them; re-read README section 11 before each phase.
- Honor: the `copyLayouts` map shape, the `layoutRefsCleared` seam, `recountCopies` / `recountSaves`, `holdLevelFor` / `canRelease`, the `subject` param convention, and scope-route `RoutePath`.


## Phase 9 part 1 (frame and CA-01 to CA-05)

Commits: `Battle games: creative additions frame` (9420ada), CA-01 card (d7ccd10), CA-02 narrate (cd6505a), CA-03 random (e621446), CA-04 runner (cb211ed), CA-05 plan (see git log). Each addition is one commit, with its own flag (`BGL_CA_*`, off in `config.dist.php`, on in dev and test unless `BGL_CA_OFF=1`), its own files, a cut-test manifest entry and, where it has tables, its own migration.

Deviations: README D67 to D74. In short: the frame seams, `BattleGameX_*` template names, QR via phpqrcode, card text from rendered html, migration letters d and e, narrate via fetch plus DOMPurify, random library mode with filters JSON, wall-clock runner counts, plan hidden-game rows.

Known gaps:
- The Playwright specs were not run (no docker stack); every page was driven in headless Chrome at 390px with a harness (static HTML, stubbed `fetch`, no real theme, so dark mode and the real `--ork-*` values are unchecked).
- DOMPurify from the CDN was not exercised in a real page (narrate, card).
- Runner: Web Audio, wake lock and vibration are unverified on real devices; run state lives in localStorage only.
- Plan editor: saving drops rows for games the owner can no longer see (they have no id on the client); the analysis updates after a save, not while editing.
- The two new migrations were applied only to the local test DB, not to the docker databases.
- `CASTER_CLASS_NAMES` against real class names and a production `EXPLAIN` for the suggest queries are still open (phase 8).

Opus reviewer: check removal cleanliness of each addition (cut test plus a hand cut of one), flag behaviour (off pages byte-identical), QR and print of the card, runner state bugs (double tap guard, restore, undo), XSS (every client write is `textContent`; markdown only through DOMPurify), and authz (owner-only writes, hidden games in plans, park-officer read of shared plans, private fields stripped from card and runner payloads).


## Phase 9 part 2 (CA-06 to CA-10, the cut test and the guide)

Commits: CA-06 collections (ab87f8b), CA-07 feedback (1852977), CA-08 hints (8c44141), CA-09 kit (6ec8035), CA-10 export (96bcf0f), then the guide and these notes. Migrations: `2026-12-15f` collections, `g` feedback, `h` kit (hints and export have no tables). Each has a classification entry and was applied to the local test DB only.

Deviations: README D75 to D79. In short: collections reuse `canView` and `visibleWhere` directly and an owner's save keeps members they can no longer see; feedback has no `play_logged` slot on the game page, so the page script wraps `window.fetch` and the panel uses the panel's own `play_logged` slot (wire names `play_log` and `play_undo`); hints cannot reach the edit form's state, so the script reads the form's controls and posts to a read-only action; the kit saves with `mayLogAt` and pre-ticks the panel through the shared suggest slot; export has one reading static method and the Markdown source comes from `getRow` after `canView`.

Verification (all with flags on and with `BGL_CA_OFF=1`):
- `ENVIRONMENT=TEST vendor/bin/phpunit --no-coverage --filter 'BattleGame|AttendanceParkLazy' tests/Unit`: 833 tests OK. `tests/Integration`: 405 tests OK. `npm run test:js`: 687 pass.
- Hand cut of each of the ten additions in a throwaway detached worktree under the scratchpad (its files deleted, its delimited blocks stripped from the three shared BattleGameX files and `class.BattleGameFeatures.php`, its manifest entries removed): `php -l` on the shared files clean, both PHP suites OK, `battlegame-*` JS tests OK, every time. Test counts fall by the cut addition's own tests only. The worktrees were removed; no branch was created.
- Every new UI was driven in headless Chrome at 390px and 1100px (stubbed endpoints, no overflow, server strings shown as text).

Known gaps:
- Playwright specs not run (no docker stack). DOMPurify from the CDN not exercised. The harness has no real theme, so dark mode is unchecked.
- Migrations applied only to the local test DB.
- Feedback on the game page depends on wrapping `fetch` (it needs the core play log to answer with a `play_id`); hints on the edit page depend on the form's control ids. A core change to either would need the addition updated.
- The kit check uses the viewer's home park only. Collections cap at 50 per player and 100 games each.
- Unit and integration test classes for one addition share a class name (as for CA-01 to CA-05); they only collide if both directories are run in one PHPUnit process.
- Phase 10 is an outline table with no must or should marks, so nothing from it was built.

Opus reviewer: removal cleanliness (cut test plus one hand cut), flag-off byte identity of the three core pages, hidden-equals-missing for collections members and for export, collections owner-save keeping unseen members, feedback privacy (notes only for the author, summary hidden below three plays, a taken-back play drops out), kit authorisation (`mayLogAt`, signed-in reads) and the 60-row limit, export stripping (owner, slug, counts, private base names) and headers (`attachment`, `noindex`, no-store), and XSS (all client strings via `textContent`, template JSON with the `JSON_HEX_*` flags).

## Final pass (after the phase 9 review)

Commits are prefixed `Battle games:`; see `git log c77ad17..HEAD`. README rows D80 to D84 and section 5.15 (cut checklist) record the deviations.

### What was found and fixed

- **B1 (blocker).** `Controller_BattleGameXAjax` never loaded `Model_BattleGameX`, so every action fataled on a real server. Fixed in the constructor.
- **The smoke harness.** `tests/Support/bgl_controller_driver.php` plus `tests/Integration/BattleGameFeaturesRealControllerSmokeTest.php` (the `Features` name keeps the cut scan treating it as frame-level). Child process per request, dispatched like `orkui/index.php` with the real constructor, the real action and the real `view()`. It runs every public page route and Ajax action of `BattleGame`, `BattleGameAjax`, `BattleGameX` and `BattleGameXAjax`, for signed-out, player, owner, officer and admin viewers, with the additions on and with `BGL_CA_OFF=1`, plus parameterless, array-valued, over-long and token-less variants. It checks exit code, fatals, uncaught throwables, PHP warnings and notices (any file), diagnostic text in output, a JSON envelope with status 0, 1, 3 or 5 (Ajax) or HTTP 200/302/404 (pages), that every `BattleGame*.tpl` rendered, and that the attendance page carries its panel. `BGL_SMOKE_DUMP=/path` writes one line per request. With the B1 fix reverted it reports 222 of 587 requests not sane, so it does detect the class of bug.
- **Result of the harness over phases 1 to 9: B1 was the only real-server fatal.** No other fatal, uncaught throwable or PHP warning from battle game code in any phase, with the additions on or off. (Earlier phases' tests did build `Controller_BattleGame` and `Controller_BattleGameAjax` through their constructors or reflection; the harness now covers all four the same way.) Not covered: a real web server and session cookie, `HEAD` requests, the real theme assets and anything that needs the browser.
- **I1.** The card "Played as" and "Layout" forms and the runner "Mode" form dropped `Route` (a GET submit replaces the query string). Each now has a hidden `Route` and an action without a query string. Verified by a test that reads each form from the real rendered page, builds what a browser would request and dispatches it (it lands on the same template); also submitted in headless Chrome against `php -S` (see "Headless Chrome check" below).
- **I2.** A plan is shared only with the owner's home park or a park they may log plays at; shared titles and every item note are profanity-checked (create, update raising sharing, items save).
- **I3.** Runner undo reverses counters only (`countersOf`, `undoTo`); only counter changes enter the history, so a pause or a phase change is not an undo step.
- **I4.** `restore` checks the type of every field; the UI forgets an unreadable stored run and starts fresh with a note.
- **M1 to M3.** Profanity checks on shared pitch and teach text, shared collection item notes (save, raising sharing, making a link) and kit notes.
- **M4.** The feedback threshold counts only entries with a tap.
- **M5.** `export` is in `ROUTES` inside a CA-10 block.
- **M6.** The game page calls the `play_logged` slot from `battlegame-view.js`; the `fetch` wrap and `isPlayLog` are gone (D80). The one core edit is a no-op without a registry.
- **M7.** The runner saves on actions, phase changes, alerts and when the page is hidden (not on idle ticks) and follows another tab through the `storage` event.
- **M8.** Library random reads a random window of 100 rows across the whole result when there are more than 100.
- **M9, M10.** Guide corrected (QR, teach text, pool hint, and the changed plan, runner and random behaviour); README 5.15 is the cut checklist (files, delimited blocks, the manifest in `BattleGameFeaturesCutTest`, the `FLAGS` row, the migration and its classification line, config flags); the plan's card link needs the `card` route as well as the flag.
- **Nits fixed:** N2 (feedback refused on a game the logger can no longer see), N4 (collection members are read with the viewer's own rules), N7 (export drops a credit's kingdom and park ids; team and objective ids stay because rows refer to them).

### Headless Chrome check (I1)

Fixture data was made in `ork_test`, the repo was served with `php -S 127.0.0.1:18777 -t .` (`ENVIRONMENT=TEST`, the Memcached stub preloaded), and Chrome (Playwright, 390px) selected the last option in each form and pressed the submit button: the card "Played as" form went to `index.php?Route=BattleGameX%2Fcard%2F<id>&mode=ditch&layout=<id>`, the card "Layout" form to `...&layout=<id>`, the runner "Mode" form to `index.php?Route=BattleGameX%2Frun%2F<id>&mode=ditch`; each page rendered again. Fixture rows and the server were removed afterwards.

### Verification at the end of the pass

- Unit `--filter 'BattleGame|AttendanceParkLazy'`: 833 OK on and off (`BGL_CA_OFF=1`). Integration, same filter: 421 OK on and off (the smoke class takes about a minute of that). `npm run test:js`: 692 pass. `--testsuite unit`: 2456 tests, 6 errors, 23 failures, none battle game (the baseline; see the handoff, section 9).
- A leak found on the way: a test whose `setUp` throws never runs `tearDown`, so the org rows of a failing fixture stayed in `ork_test`. The smoke class now cleans up before rethrowing; the 11 leaked sets from my own failed runs were removed by `BGLTEST` prefix.

### Nits skipped, with reasons

- **N1** (held games: pitch and card use `mayReadHeld`, feedback summary and export use `canView`): the only person affected is the holding officer, and widening the other two would widen what "hidden equals missing" means. Left as is; a deliberate rule is for the owner to pick.
- **N3** (`pitch_get` returns the raw pitch to every viewer): a test pins it, and the rendered text is already public to the same viewers, so nothing is disclosed.
- **N5** (plan check does not list the first game's props as setup): whether game 1 counts as a changeover is a product question, not a clear bug.
- **N6** (`safeSrc` accepts addon URLs only on the page origin): `HTTP_TEMPLATE` pointing at another host cannot be checked here; it would need the config value passed to the script.

### Spec 17.3 wave A gaps (deferred, not built)

- the card has no CA-02 "In short" pitch: a card that reads CA-02 would couple two additions and break the one-way rule (a card server slot would be the way);
- the runner has no "Shattered" pool state and no Domination "all points held" countdown;
- the plan run sheet lists links instead of concatenating the cards.

### Gaps that remain

- A private game's pitch text is checked when it is saved shared or linked, not when the game is later made public (the core `setVisibility` has no hook; the same holds for layout text, as before).
- Playwright specs, the real DOMPurify CDN load, production `EXPLAIN` of the headcount query, the migrations on the docker databases and the caster class names against real `ork_class` rows are still unverified (they need the docker stack or production).

## Last pass (after the whole-feature review)

Commits are prefixed `Battle games:`; the review is `...-review-final.md`. README rows D85 to D88 record the decisions.

### Fixed

- **I-A.** The game page's rules, setup, scoring and variants text no longer depends on DOMPurify. New `battlegame-safe.js` (`BglSafe`) sanitises through DOMPurify when it loaded, and otherwise rebuilds the server's HTML from an allowlist with `createElement` (D85). The edit preview shows the source text. The CA-02 pitch stays hidden without DOMPurify (it fails closed, as before). Every other DOMPurify use in the feature was checked (`battlegame-edit.js`, `battlegame-x-narrate.js`); the survey and player pages are not battle game code and were left alone. Test: `tests/js/battlegame-safe-chrome.test.js` runs the real scripts in headless Chrome against a hostile fixture, with no DOMPurify and with a failing CDN request, and checks the text is there and nothing ran (skipped when Chrome is not installed).
- **I-B.** The smoke harness now gives every signed-in viewer the token of a real `ork_session` row (inserted with the database clock: the test config sets PHP to America/Chicago, the database is UTC), so the base Controller's per-request check, the theme's logged-in menu, the "Battle Games" nav entry and the logged-in Reports links run. New tests: nav and Reports links for a real session on Attendance, Park, Kingdom, Player and library pages (and absent signed out); stale, expired, unknown and another user's token are redirected on pages and Ajax.
- **m-1.** Surprise me is uniform over the whole library (D86). A test draws 300 games x 30,000 times with a seeded source; the old code gave the newest game 1 hit (the test fails on it).
- **m-2.** Undoing a play deletes its feedback row (D87). The smoke test's tearDown also removes `BGLTEST` feedback and orphans; the 15 leaked rows were deleted from `ork_test`.
- **m-3.** The smoke test asserts authorization per action: signed out answers 5, no token or a wrong token answers 3 and writes nothing, and every CSRF-exempt action writes no battle game table for any viewer (CHECKSUM TABLE over all 29). **Break test:** in a scratch worktree (removed afterwards) I added `probe_anon_write` (no `requireLogin()`, answers 0) and `probe_exempt_write` (in the exempt list, writes a row); both tests failed. Nothing of that is in the repo.
- **m-4.** `BGL_LIB_OFF=1` (D88) runs every Ajax action (all viewers, plus the hostile variants) and every page route with the library off: every answer is "Not available.", no page loads a battle game script or `BglConfig`, and the Attendance, Park, Kingdom and Player pages carry no trace of the library (the avatar menu still renders, without the nav entry).
- **m-5.** `tests/Unit/BattleGamePhp81CompatTest.php` parses every battle game PHP and template file with php-parser and fails on PHP 8.2+ constructs and functions (list in the test). None found. No PHP 8.1 interpreter is installable here (`apt` has no `php8.1-cli`), so a real `php8.1 -l` and a smoke pass inside the `ork3-php8-app` container are still to do.
- **n-1** (`pageParam`/`idParam` private), **n-2** (concurrency workers inherit `ORK3_TEST_DB_*`), **n-3** (outsider viewer in the matrix), **n-4** (park and kingdom library tabs, `fieldedit/new`, `field/{id}?version=`, the two Reports-tab `fields` links), **n-5** (a guide line about a moved home park).

### Skipped, with reasons

- **m-6** (31 more classes instantiated per request by `startup.php`): optional and a site-wide change to `startup.php` or to class layout; needs a production opcache check first. Left for the owner.
- The review's "self-host `purify.min.js`" option: not done, because the fallback makes the page readable and a vendored copy of a third-party file is the owner's call.
- The `EXPLAIN`, `ork_class` names, FULLTEXT settings, Playwright specs and docker migrations: still need the docker stack or production (unchanged).

### Test numbers

See the hand-off, section 10.

## Phase 11: games kept by a park or kingdom

Built in eleven tasks, one commit each (subject prefix `Battle games: org-owned games - ...`), plus the DOMPurify commit and a small test fix.

- **What**: `owner_type` / `owner_id` / `updated_by` columns and an idempotent migration (backfill tested twice); `BattleGame::manages`, `ownerSql` and friends as the one rule (PHP and SQL, held equal by `BattleGameOwnershipAgreementTest`: a fixture matrix, 300 seeded random rows, hidden equals missing); create for an org, org limits, author and last edited; sharing and holds for org games; `transfer` (player to org, org to the acting officer, org to org); library `ours` scope, `owner=park:N` filter and org games in park and kingdom routes; suggestion order and +15 / +8 rank; layouts, adopt, pitch, card, export, runner, plans, collections follow the org owner; Ajax `transfer`, create and copy with an owner; owner picker, badges, share options, move block, copy-to select, "Our games" tab, "New game for X" links (`&owner=park:12`, D66).
- **Top risk, `owner_mundane_id` is now the AUTHOR**: `BattleGameAuthorColumnScanTest` (every use is marked `// author` or `// legacy owner`), the agreement fuzz, and smoke tests with the author as a viewer (they get "Battle game not found." for a private park game, identical to a missing id).
- **Counts**: unit filter 907 OK; integration filter 487 OK on, with `BGL_CA_OFF=1`, and with `BGL_ORG_OFF=1` (32 skipped there on purpose); `npm run test:js` 704 pass; `--testsuite unit` 6 errors and 34 failures, none battle game (as at base).
- **Driven in headless Chrome** (real controller HTML, stubbed Ajax, 390px and 1280px, light and dark): create with the owner preset, edit, game page for a park game, a personal game and a kingdom game, library "Our games" with and without results, transfer (confirm text, payload, error alert), copy-to select (payload carries `owner_type` and `owner_id`). No horizontal overflow at 390px. Screenshots were kept only in the session scratchpad.
- **Not run**: the Playwright e2e addition (written, no docker here); `BGL_LIB_OFF=1` as a whole-suite environment (it turns the library off, so only the smoke class's child processes use it); PHP 8.1 itself (the 8.2+ scan test passes).
- **Deviations**: README D103 to D108.
- **Other CDN DOMPurify references left alone on purpose**: `Survey_build.tpl:212`, `Survey_take.tpl:98` (cdnjs 3.1.6) and `revised-frontend/Playernew_index.tpl:4665` (jsdelivr `@3`).
- **DOMPurify**: vendored 3.5.1; tarball sha256, npm integrity, file sha256 and SRI all matched the pinned values.

## Review fixes (11)

After the phase 11 review (`...-review-phase-11.md`: 2 important, 5 minor, 4 nit). One commit each, prefix `Battle games: ...`, regression test first.

- **I-1, moving a game to "Me" failed from the page.** `transfer()` now treats `player` with `owner_id` 0 as the caller (D110). Tests: `BattleGameOrgOwnedTest::testTransferToMeWithIdZeroResolvesToTheCaller`; the smoke self-move asserts exactly status 0, and a new smoke step posts what `battlegame-view.js` sends (`owner_type=player&owner_id=0`) through the real controller. The e2e spec has a new step that picks "Me (a personal game)", clicks Move and confirms (type-checked only: Playwright is not installed here and there is no docker).
- **I-2, HANDOFF launch instructions.** The launch warning, the deploy checklist and section 4 now say all 11 migrations, migration 11 before the deploy and again after it, and "idempotent DDL" is corrected (migration 11 also backfills data).
- **m-1, holds on org-kept fields.** Decided to keep the behaviour (an officer of the owning park or kingdom cannot hold their own org's field, the same reasoning as D92) and to record it as D109, with `BattleGameFieldTest::testOrgFieldOfficersCannotHoldTheirOwnField`.
- **m-2, save racing a transfer.** D111. Tests: `BattleGameConcurrencyTest::testASaveWaitingOnTheRowLockSeesTheMoveToTheSaver` (deterministic: the save waits on the row lock while the game changes hands; failed before the fix) and `testASaveRacingAMoveToTheSaverLeavesNoBookmarkOfTheirOwnGame` (120 games, two real processes; it caught the bug in 1 of 3 runs before the fix, so the deterministic case is the guard). The worker gained a `transfer_self` action.
- **m-3, the smoke harness now pins who may write.** `testNonManagersAreRefusedEveryWriteThroughTheRealControllers` sends update, delete, set_visibility, share_link, layout_create, pitch_save and two moves as a park member, an outsider, the author and an admin, expects 3 for each and the row unchanged, with the park officer as the control. Checked against three mutations in a scratch worktree (removed afterwards): M1 (the `canEdit` gate and the locked `manages` re-check in `transfer` removed) fails on "aMate transfer to me", M2 (`canEdit` to `canView` in `BattleGameLayout::ownedGame` and `lockGame`) fails on "aMate layout_create", M4 (the gate in `BattleGamePitch::save` removed) fails on "aMate pitch_save". The base run passes.
- **m-4, HANDOFF counts.** Commits, files, lines, the PR split (PR 5 and PR 6 no longer overlap, PR 6 lands after PR 4 and PR 5), the decision range (D1 to D113), the DOMPurify status and the baseline wording are refreshed; README's phase 11 dependency row is now "1 to 9 and the final pass".
- **m-5, owner filter control.** D112. Test: `testOurGamesOffersAnOwnerSelectForSeveralOrgs` (two orgs: select, "All" option, preselection, no hidden duplicate; one org: none; the empty choice the select submits).
- **n-1** done (D113, a unit assertion). **n-2** (a retired kingdom is a create, copy or move target) skipped: filtering `ownersFor` also removes the kingdom from the officer's "Our games" tab, which is a retirement-policy decision for the owner; nothing writes to a retired kingdom's games unless an officer deliberately picks it. **n-3** (org caps checked outside the transaction) skipped as the review said: same pattern as the player cap, a few games over 500 is harmless. **n-4** (Ours tab before Mine, badge line instead of "Kept by ... Entered by ...") is intended and kept; it reads fine and the plan's order was a preference.
- **Test data hygiene.** A killed test run left `BGLTEST` fixture rows in `ork_test` once; they were removed with a scoped DELETE (collections, plans, sessions, players, parks, kingdoms named `BGLTEST`/`bgltest_`). Nothing outside `ork_test` was touched.
