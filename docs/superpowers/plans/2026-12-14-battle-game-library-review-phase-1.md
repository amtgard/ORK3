# Battle game library, phase 1: review findings

Reviewer: Opus. Scope: commits `10da2b2..5820e37` on `feature/battle-game-library` (8 commits, 32 files).
Read against the phase 1 plan, the README (authoritative) and the build notes.

## Verdict

No blockers and no important findings. The core of the phase is sound:

- **Transaction and stale check.** `update()` runs `START TRANSACTION`, then `SELECT rev, status … FOR UPDATE`, checks the rev, reads the existing child ids, validates, writes and commits. Every failed statement returns through `abort()` / `abortWith()` (ROLLBACK). `testUpdateRollsBackOnFailure` (zone table renamed during the save) passes.
- **Child ids.** A posted id that is not a row of this game, or appears twice in a list, is a validation error. Child `UPDATE`s also carry `AND battlegame_id = {game}`.
- **Mass assignment.** Only `CORE_FIELDS` and each list's `fields` reach SQL. Owner, visibility, scope, slug, rev and counts can't be posted.
- **SQL.** Every value is an `(int)` cast or `esc()`'d. Table and column names come only from constants.
- **Hidden equals missing.** `get`, `update` and `delete` give identical envelopes for another player's private row and for a missing id. I probed this; the results are under "Evidence gathered".
- **CSRF.** `CSRF_EXEMPT = ['get', 'preview_md']` and a unit test pins it. Signed-out callers fall through to status 5.
- **Escaping.** Every `<?=` in the three templates goes through `$h`, `json_encode` with the four `JSON_HEX_*` flags, `UIR`, `HTTP_TEMPLATE`, `(int)`, or is a literal or int. Markdown HTML reaches the DOM only through `DOMPurify.sanitize`.
- **Markdown.** Raw HTML, `javascript:` links (any case, reference-style, autolink), `data:`, protocol-relative links and every image all come out inert.
- **PHP and JS agree.** A 4,000-case differential fuzz of `deriveTotals`, `summaryLine` (stored-totals and derived paths) and `applyModeDefaults` gave 0 mismatches.
- **Schema.** No catalogue key or text cap is wider than its column. Every int range fits its column type. The migration re-applies cleanly. InnoDB and `utf8mb4_uca1400_ai_ci` match the 2026 migrations.

Counts: **blocker 0 · important 0 · minor 8 · nit 6**.

## Evidence gathered (commands run)

- Phase test files: `BattleGameCatalogTest` 168 OK, `BattleGamePureTest` 338 OK, `BattleGameTest` 26 OK, `BattleGameViewerTest` 7 OK, `BattleGameAjaxTest` 7 OK. `npm run test:js`: 372 pass.
- Unit suite: 29 failures or errors, all in non-feature tests (AttendanceDates, AuthorizationWhoAmI, SessionCap, AwardOptionGroups, SurveyResultsPairwiseTableCss, …). Five of those files fail the same way on a scratch worktree at `33714e6`, the commit before this phase. So they are pre-existing, not caused by this branch.
- Markdown probe (`renderMarkdown` on 19 hostile inputs): output safe in every case. It also exposed M1.
- Domain probe (scratch PHPUnit file using `BattleGameFixture`):
  - Update and delete of another player's private game and of id 999999999 give identical `{"Status":1,"Error":"Battle game not found."}`.
  - A team id posted twice in one list is refused as `teams.1: Duplicate row.`, and the rev stays put.
  - A failed validation leaves the rev unchanged.
  - A 20,000-emoji `rules_md` gives a generic error (M2).
- Column-width probe: every `CORE_FIELDS` / `CHILD_LISTS` / `SET_LISTS` spec checked against `information_schema`. The only NOT NULL vs nullable mismatches are `teams.color` and `variants.description_md`, and `NULL_AS_EMPTY` covers both.
- The e2e selectors match the templates and scripts: `#bgl-f-title`, `#bgl-objectives0-type`, `#bgl-o0-captures_to_win`, `[data-list=objectives] .bgl-add`, `#bgl-status`, `.bgl-error`, `.ork-dialog-ok`, `.nav-avatar-btn`, `.bgl-md[data-md=rules]`. The spec was not run (no docker stack here).

---

## Minor

### M1. A Markdown image with a non-allowed URL raises a PHP warning

- **Severity:** minor
- **Where:** `system/lib/ork3/class.BattleGame.php:299-314`, together with `guard()` at 279-297.
- **Evidence:**
  - `parent::inlineImage()` calls `$this->inlineLink()`, which is the overridden, guarded version.
  - For a non-http(s) or mailto target, `guard()` turns the anchor into a `span` with `attributes = []`.
  - Parsedown 1.8 `inlineImage` then reads `$Link['element']['attributes']['href']` and warns: `Undefined array key "href" @ Parsedown.php:1374`.
  - The probe hit this for `![a](/rel.png)`, `![x](javascript:alert(1))`, `![a](data:image/png;base64,AAA)` and `[![img](javascript:a)](https://e.org)`.
  - The output is still safe, and `orkui/index.php` masks `E_WARNING`. But it is a real warning on every game page or preview with a relative image, and it would fail any test run with warnings as errors.
- **Fix:**
  1. In `inlineImage`, stop calling `parent::inlineImage`. Parse it yourself and call the grandparent link parser directly, so the guard is bypassed:
     ```php
     protected function inlineImage($Excerpt)
     {
         if (!isset($Excerpt['text'][1]) || $Excerpt['text'][1] !== '[') {
             return null;
         }
         $Excerpt['text'] = substr($Excerpt['text'], 1);
         $Link = parent::inlineLink($Excerpt);   // Parsedown's own, not $this->inlineLink (no guard)
         if (!is_array($Link)) {
             return null;
         }
         return ['extent' => $Link['extent'] + 1,
                 'element' => ['text' => (string) ($Link['element']['handler']['argument'] ?? '')]];
     }
     ```
     `parent::` inside the anonymous subclass resolves to `Parsedown::inlineLink`.
  2. Add a case to `BattleGamePureTest::testRenderMarkdown`. Wrap the call in `set_error_handler(fn() => throw new ErrorException(...))` and assert that `![a](/x.png)` and `![a](javascript:x)` render to `<p>a</p>` with no error.

### M2. A full-length Markdown field can overflow its `TEXT` column

- **Severity:** minor
- **Where:**
  - `system/lib/ork3/class.BattleGameCatalog.php:672-686` (`md` cleaning counts characters only).
  - `db-migrations/2026-12-14-battle-game-library.sql`: `*_md TEXT`, maximum 65,535 bytes.
- **Evidence:**
  - `md_chars` = 20,000 characters. With 4-byte characters (emoji) that is 80,000 bytes.
  - Under the `STRICT_TRANS_TABLES` mode used here, the INSERT fails. The probe got `create` → `{"Status":1,"Error":"Could not save the game."}`, with no field error.
  - Variants are fine: 5,000 × 4 bytes is less than 65,535.
- **Fix:** in `cleanField` case `'md'`, after the `mb_strlen` check, add:
  `if (strlen($s) > 65535) return [$s, 'This text is too long to store. Shorten it.'];`
  Add a `BattleGameCatalogTest` case with `str_repeat("\u{1F600}", 20000)` on `rules_md` that expects `core.rules_md`.
  (The alternative is `MEDIUMTEXT` columns. The validation check is smaller and needs no re-migration.)

### M3. A validation error on a hidden field is invisible, and the save looks stuck

- **Severity:** minor
- **Where:**
  - `orkui/template/default/script/battlegame-edit.js:258-263` (`refreshVisibility` hides wraps).
  - `battlegame-edit.js:835-842` (`placeError`) and `844-860` (`showErrors`).
- **Evidence:**
  - Hidden fields keep their values (by design), and the server still checks `CORE_ORDERED_PAIRS` on them: `team_count_*`, `round_minutes_*`, `respawn_seconds*`.
  - Steps: set respawn trigger "count", count 30, "up to" 10. Switch the trigger to "instant". Save.
  - The server returns `core.respawn_seconds_max`. `placeError` writes it into the hidden wrap and returns true, so the message is not added to the status line. `focus()` on a hidden input does nothing.
  - The user sees only "Please fix the highlighted fields.", with nothing highlighted.
- **Fix:**
  1. In `showErrors`, when `t.el.closest('[hidden]')` is non-null, push `(LABELS[field] || field) + ': ' + msg` into `unplaced`.
  2. Show that field's `kept` note (`coreCtl[name].kept.hidden = false`).
  3. Pick `first` only among visible targets.

### M4. `post()` overwrites the CSRF token with `true` after a token failure

- **Severity:** minor
- **Where:** `battlegame-edit.js:795`.
- **Evidence:**
  - On a bad token the server answers `{status:3, csrf:true, error:…}` (`controller.BattleGameAjax.php:77`).
  - `if (j && j.csrf) cfg.csrf = j.csrf;` then sets `cfg.csrf = true`, and every later request sends `X-CSRF-Token: true`.
  - The server never sends a fresh token, so this line can only do harm.
- **Fix:**
  1. Delete the `.then(function (j) { if (j && j.csrf) … })` step.
  2. In `save()`, when `r.csrf` is true, show `orkAlert({title:'Session expired', body:r.error, confirmLabel:'Reload'})`, then set `state.dirty = false` and `location.reload()`, the same as the stale path.

### M5. Edits made while a save is in flight are marked as saved

- **Severity:** minor
- **Where:** `battlegame-edit.js:886-897`.
- **Evidence:**
  - The document is serialised at click time.
  - On success the handler sets `state.dirty = false` unconditionally.
  - Typing during the request is therefore not sent, yet `beforeunload` no longer warns, so the change is silently lost.
- **Fix:**
  1. Keep a counter: `state.editSeq++` in `dirty()` and in `control`'s `fire()`.
  2. Capture `var seq = state.editSeq` before `post`.
  3. On success set `state.dirty = state.editSeq !== seq`. If it is still dirty, show "Saved (you have newer changes)".

### M6. After create, the form does not pick up the server's copy of the game

- **Severity:** minor
- **Where:**
  - `class.BattleGame.php:833-840` (`withDefaultCredit`).
  - `battlegame-edit.js:888-897` (no reload after create).
- **Evidence:**
  - Suppose the author removes the pre-filled credit and saves a new game.
  - `create` inserts a default `original_author` credit. The client never learns of that row because `ids.credits` holds `c0`, which no client row carries.
  - The next save posts `credits: []`, and `update` deletes the credit.
  - So one save leaves one credit and two saves leave none. The same gap means server-normalised tags, which have punctuation stripped, stay un-normalised in the form until reload.
- **Fix:** after a successful `create` (and optionally after `update`), call `post('get', {id: state.id})`. On `status === 0`, rebuild from `r.game`: set `game = r.game`, clear `body`, reset `pathCtl` / `refSelects` / `coreCtl`, call `buildForm()`, and set `state.rev = r.game.rev`.
  The simpler alternative is to make `update` also apply `withDefaultCredit` when `credits` is empty, so the two paths agree. If you choose that, say so in the build notes.

### M7. A huge `page` parameter on the library page is a fatal error

- **Severity:** minor
- **Where:** `orkui/controller/controller.BattleGame.php:71-73`.
- **Evidence:**
  - `?page=9999999999999999999` makes `(int)` give `PHP_INT_MAX`.
  - `($page - 1) * $limit` then becomes a float, and passing it to `list_mine(int $offset, …)` throws a `TypeError`. I reproduced the TypeError with the same arithmetic in `php -r`.
- **Fix:** `$page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));`, or clamp the page to `ceil(Total / limit)` after a first count.

### M8. The JS core's browser global is `window.BattleGameCore`, not the README's `window.BglCore`

- **Severity:** minor (conformance)
- **Where:**
  - `orkui/template/default/script/battlegame-core.js:10`.
  - `battlegame-edit.js:9`.
  - README §5.1 "Testable JS" and phase 1 plan Task 7 both say `window.BglCore`.
- **Evidence:** the build notes do not record this deviation. Later phases written to the README will reference `BglCore` and get `undefined`.
- **Fix:** rename the export to `root.BglCore` and the use to `var C = window.BglCore;`. Node tests use `require`, so they are unaffected. Or keep the name, add a build-notes deviation, and change README §5.1 in its own commit, as the README's rule requires.

---

## Nits

### N1. `battlegame.css:130` styles every element on the page

- **Evidence:** `[hidden] { display: none !important; }` is a global, unprefixed selector, against the "`bgl-` classes only" rule in plan Task 6 and README §5.1. It applies to every element on the page, including the theme's own.
- **Fix:** change it to `.bgl-root [hidden] { display: none !important; }`.

### N2. The status line's error colour has no dark-mode counterpart

- **Where:** `battlegame-edit.js:105`.
- **Evidence:** `statusEl.style.color = isErr ? '#b42318' : ''` is an inline colour, against README §5.9 (dark mode).
- **Fix:** toggle a class instead: `statusEl.classList.toggle('bgl-err', !!isErr)`. The class already has a dark override at `battlegame.css:85`.

### N3. Markdown link titles become native `title` tooltips

- **Where:** `class.BattleGame.php:285-287`.
- **Evidence:** `[a](https://e.org "tip")` renders `title="tip"`, which goes against README §5.9 (`data-tip`, never `title`).
- **Fix:** in `guard()`, add `unset($inline['element']['attributes']['title']);` before returning a kept link.

### N4. The mode-defaults Undo also reverts fields the user has since changed

- **Where:** `battlegame-edit.js:391-400`.
- **Evidence:**
  - Undo sets every name in `undoModes` back to `'unset'`, including fields the user changed after the auto-fill.
  - Ticking a second mode replaces `undoModes`, so the first batch can no longer be undone.
- **Fix:** store `{field: value}` pairs, and on Undo revert only fields whose `core[f]` still equals the stored value.

### N5. Page ids are parsed by deleting every non-digit

- **Where:** `controller.BattleGame.php:117` and `:138`.
- **Evidence:** `preg_replace('/[^0-9]/', '', $p)` joins all the digits, so `BattleGame/game/12/34` opens game 1234.
- **Fix:** `$id = (int) strtok((string) $p, '/');`.

### N6. A list posted as a non-array silently deletes every row of that list

- **Where:** `class.BattleGameCatalog.php:867` (the `is_array($rows) ? … : []` in `validateList`).
- **Evidence:** a list posted as a non-array (for example `"teams": "x"`) is treated as `[]`, so `update` deletes every existing row of that list without any error. A missing key doing this is by design (README §5.5). A wrong type is more likely a client bug.
- **Fix:** in `validateDocument`, if `array_key_exists($list, $doc) && !is_array($doc[$list])`, add the error `$list => 'Bad list.'`.

---

## Checked and found correct (no action)

- **Stale and rollback:**
  - The rev is read under `FOR UPDATE` after `BEGIN`, and the stale response carries `Stale => true`.
  - Validation errors and a missing or inactive locked row roll back.
  - A negative `layoutRefsCleared` aborts.
  - `YapoMysql` transactions are depth-counted (build notes D1). Nothing here nests them.
- **Team references:**
  - Refs resolve against posted team ids that are still present, or posted keys.
  - A role or objective pointing at a removed team is `…team_id: Pick a team from this game.`
  - Teams are written first, and there are no FKs, so deleting a team before the roles that are being deleted is safe.
- **Authorization:**
  - Every mutating action calls `requireLogin()` and passes the session uid only.
  - The kill switch answers before the CSRF check.
  - A read-only owner gets Status 3 on create, update and delete (they can view their own row).
  - No BattleGame class is in `orkservice/`.
- **Pages:**
  - `setPageTitle` escapes and sets `page_title_verbatim`; `default.theme:29` honours it.
  - `no_index` is true on game, create and edit.
  - The edit page's "not found" and "can't edit" are split as README §5.3 says.
- **Client:**
  - Every node is built with `createElement` / `textContent`, plus attribute values through `setAttribute`.
  - The only `innerHTML` writes are sanitised Markdown (`battlegame-edit.js:145`, `battlegame-view.js:17,21`).
  - Double submit is guarded by `state.saving` and the disabled button.
  - `adoptIds` maps keys to ids and team-key refs to new team ids.
  - `dropDeadRefs` and `removeRow` null out references to removed teams.
  - Retype Undo restores both the type and the original params object.
- **Existing ORK behaviour:**
  - The nav link sits in the avatar dropdown after "View Profile", gated by `!defined('BGL_ENABLED') || BGL_ENABLED`.
  - `config.dist.php` is the only config touched.
  - The classification entry is `{class:S, render:full}`, and `MigrationClassifier::renderSources()` picks up the file.
  - `tests/bootstrap.php` gains one `require_once`.
  - The startup instantiation is fine (the suites boot).
