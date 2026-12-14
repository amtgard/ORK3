# Battle game library, phases 3 and 4: review findings

Reviewer: Opus. Scope: commits `5df52a5^..85385a1` on `feature/battle-game-library`. That is 8 commits: the
phase 2 review fixes (`5df52a5`), phase 3 (`5275afb`, `213f661`, `8057021`), phase 4 (`c497482`, `b8c3f66`,
`dc94eab`) and the build notes (`85385a1`), 29 files.
I read them against the phase 3 and phase 4 plans, the README (authoritative, including D21 and D22), the build
notes and the phase 1 and 2 reviews. I changed no source file.

## Verdict

No blockers. Two important findings, both about holds:

- **I1.** The owner can get around a hold in two clicks: copy the held game, then share the copy.
- **I2.** An admin-level hold can't be released from the UI, so the owner's game stays held for good.

Most of the security core checks out. I probed each part:

- **Hold read access (D21).** I built a matrix of 6 row kinds × 5 hold placers × 16 viewers (below). A held
  private game can be read only by:
  - its owner;
  - an officer who may release that hold through officer rights.

  No other park's or kingdom's officer can read it, and neither can a park-mate, a kingdom-mate or a principality
  member. An admin who holds no officer rights for the scope can't read it either. A parent-kingdom officer can
  read and release holds on its principalities' games. That matches `officerOfScope`, which already let them
  see those games.
- **Release by hold level.**
  - Only an admin can release an admin hold.
  - A park officer can't release a kingdom hold.
  - A kingdom officer can release a park hold.
  - Another park's officer gets "not found".
  - The owner can't release their own hold, unless they are also an officer.
  - After a release the owner can share again.
- **Holds block sharing.** While a hold is set, the owner's `setVisibility` to park, kingdom or public is
  refused (Status 3). So are link `on` and link `regenerate`. Going to `private` and link `off` still work.
  - `unshare` clears the slug.
  - A second unshare says "This game is already unshared." That holds for the placing officer, another officer,
    an admin and the owner. Outsiders get "not found".
  - `unshare`, `release` and `setVisibility` all decide again on the row they re-read `FOR UPDATE`.
- **Removed games look exactly like missing ones.** I compared 13 domain actions (`get`, `copy`, `save`,
  `unsave`, `update`, `delete`, `setVisibility`, `setShareLink`, `activity`, `unshare`, `release`, `remove`,
  `restore`) on a removed game and on id 99999999. Callers were the owner, a park-mate, an outsider, a park
  officer and a kingdom officer. The envelopes were byte-identical: **0 differences**.
  - The owner's Mine list and `listMine` drop the game, and the Saved tab drops it for whoever saved it.
  - `scope=removed` returns 0 rows for non-admins. For admins it lists the game.
  - Removing a copy recounts the root (3 → 2), and restoring it recounts back (→ 3). Removing the root leaves its
    count alone. Remove clears the slug, and restore leaves the link off.
- **Copy.**
  - **Chain and counts.** In a 4-deep chain A → B → C → D, every copy has `root_id` = A, A's `copy_count` = 3 and
    the middle games stay 0.
  - **Team references.** A role that pointed at another game's team becomes `team_id NULL`. A role that pointed
    at one of the source's own teams points at the copy's team.
  - **Refusals.** Copying a private, held, removed or deleted game as a non-owner is refused, and so is an admin
    copying a removed game. Each answer is exactly "Battle game not found.". A slug counts only for its own row.
  - **Rollback.** With `ork_battlegame_staff` renamed (the last list in `WRITE_ORDER`), the copy rolls back
    whole: the team, role, objective, zone, mode and activity counts are unchanged.
- **Credit line and lineage.**
  - Once the parent turns private, is removed or is deleted, the credit says "Copied from another game" with
    `game_id` null.
  - The activity `copy` entry hides "from #id" when the caller can't see the source.
  - `parent_id` and `root_id` never reach the payload.
- **Saves.**
  - Saving twice leaves 1 row. Two players make the count 2.
  - Saving your own game is refused, and a hidden game answers the same as a missing one.
  - `unsave` of a hidden game and of a missing id both answer `{Status 0, SaveCount 0}`, so there is no oracle.
  - A held game drops out of the Saved tab.
- **Activity access.** The owner, officers of the scope and admins can read the history. Park-mates,
  kingdom-mates, principality members and outsiders get "not found". Signed-out callers get "not found" from the
  domain and `status:5` from the Ajax layer.
- **Scope routes.**
  - `index/Park/{id}` and `index/Kingdom/{id}` list only what the viewer may see. An outsider and an admin see
    only the public game; a park-mate sees the park, kingdom and public games, never the private one.
    `scope_park_id`, `scope_kingdom_id` and `scope=removed` in the query string are overridden by the route.
  - Signed out, the route redirects to the login page.
  - "Park not found.", "Page not found." (`Bogus/1`, `Park/1/2`) and every scope route set `no_index`.
- **CSRF.** `CSRF_EXEMPT` = `get, preview_md, search, tags, activity`, pinned by `BattleGamePureTest`.
  `testDecideCsrf` covers all seven new mutating actions. The uid always comes from the session, and no request
  field reaches a protected column.
- **XSS.** I rendered the game page with these hostile values:
  - a title `<script>`, a persona `<img onerror>` and a park name `<b>`;
  - a hold reason with `<script>`, `&` and `"`;
  - `rules_url` = `javascript:`.

  The hold banner, the credit line and link, the scope-route heading and the Removed tab are all escaped. The
  `javascript:` rules URL is not rendered. History rows and the reason dialog are built only with
  `textContent` / `createElement`.
- **Transactions.** The callees (`recountCopies`, `recountSaves`, `logActivity`, `copyLayouts`) never begin or
  commit. A forced failure (activity table renamed) rolls back `unshare` and `remove`, and the next call works,
  so no transaction leaks.
- **Phase 2 review fixes I1 and M1 to M5 all hold** (see "Regression").

Counts: **blocker 0 · important 2 · minor 5 · nit 7**.

## Evidence gathered (commands run)

- **Tests, all green.**
  - Integration: `BattleGameCopyTest` 11, `BattleGameSaveTest` 8, `BattleGameModerationTest` 22,
    `BattleGameAjaxTest` 13, `BattleGameSearchTest` 55, `BattleGameShareTest` 22, `BattleGameTest` 26,
    `BattleGameViewerTest` 7, `BattleGameVisibilityAgreementTest` 9.
  - Unit: `BattleGamePureTest` 346, `BattleGameSearchPureTest` 40, `BattleGameSuggestTest` 25,
    `BattleGameCatalogTest` 170.
  - `npm run test:js`: 387 pass, 0 fail.
- **Unit suite** (`--testsuite unit`): 2204 tests, **6 errors, 23 failures**, which is the known baseline. None of
  the 29 is a battle game test: AttendanceDates, AuthorizationWhoAmI, AuthorizeClientLabel, AwardOptionGroups,
  EventEmbed, ModelEventMergeSeam, PlayerScrollRecipients, ScrollExcludedAwards, ScrolleryPrintDecision,
  SessionCap, SurveyResultsPairwiseTableCss.
- **Throwaway probes**, all in `$SCRATCH/rev34/` and none in the repo:
  - `probe/RevHoldMatrixTest.php`: the D21 matrix, the release matrix, holds blocking sharing.
  - `probe/RevCopyModTest.php`: the hold bypass, the chain, removed = missing, activity access, saves, copy
    rollback.
  - `probe/RevP2FixTest.php`: fit totals and scope-route visibility.
  - `probe/RevSlugSaveTest.php`: saving through a share link.
  - `probe/RevRollbackTest.php`: unshare and remove rollback.
  - `render.php`: page renders, XSS and `no_index`.
  - `dl.sh`, `dl2.sh`: two-session deadlock reproductions.
- **DB hygiene.** My first two `render.php` runs stopped at the signed-out redirect before teardown. I deleted
  their rows by id range (mundane 88013 to 88030, parks 7861 to 7868, kingdoms 5739 to 5744, plus their
  authorization and session rows). Older `BGLTEST` org rows from earlier builder runs are still there (mundane
  72477 to 72481 and 81946 to 81954, parks 1135 to 1139 and 5341 to 5344); they harm nothing. No `BGLTEST` game
  rows remain.

Hold matrix: one viewer cell per hold. Flags: `R` = can read (`get` Status 0), `L` = `canRelease`,
`H` = `activity` allowed, `c`/`s`/`m`/`h` = `can_copy` / `can_save` / `can_moderate` / hold shown. Viewers with
`---` are left out.

```
park@A     placer=parkOfficer level=park    owner=R-Hch parkOfficer=RLHcsmh kingOfficer=RLHcsmh admin=-LH adminOff(admin+officer of A)=RLHcsmh
park@A     placer=kingOfficer level=kingdom owner=R-Hch kingOfficer=RLHcsmh admin=-LH adminOff=-LH
park@A     placer=admin       level=admin   owner=R-Hch admin=-LH adminOff=-LH
kingdom@K  placer=kingOfficer level=kingdom owner=R-Hch kingOfficer=RLHcsmh admin=-LH
park@B(P)  placer=bOfficer    level=park    pOwner=R-Hch bOfficer=RLHcsmh kingOfficer=RLHcsmh pOfficer=RLHcsmh admin=-LH
park@B(P)  placer=kingOfficer level=kingdom pOwner=R-Hch kingOfficer=RLHcsmh pOfficer=RLHcsmh admin=-LH
public / private  placer=admin level=admin  owner=R-Hch admin=-LH   (non-admin placers: 3 on public, not found on private)
```

In every row, all of these are `---`: aMate, kMate, pMember, outsider, a2Officer, xOfficer, xpOfficer and
homeless.

---

## Important

### I1. The owner can get around a hold: copy the held game, then share the copy

- **Severity:** important (defeats phase 4 acceptance criterion 2 and spec rule 12).
- **Where:**
  - `system/lib/ork3/class.BattleGame.php:1489-1503`: `copy()` checks `canView` only, never `hold_by`. Line 1512
    writes the new row with hold columns NULL.
  - `:867`: `can_copy` is true for the owner of a held game.
  - `BattleGame_game.tpl:195`: the "Copy to my games" button shows on the held game's page.
- **Evidence** (`RevCopyModTest::testHeldGameCopyBypass`):
  1. A park officer unshares the owner's park game.
  2. `copy($held, owner)` → Status 0 with a new id, and the new row has `hold_by NULL`.
  3. `setVisibility(copy, owner, 'public')` → Status 0, Everyone. `setVisibility(copy, owner, 'park')` →
     Status 0.
  4. A park-mate can now `get` the copy (Status 0).
- **Fix:**
  1. In `copy()`, after the `canView` check (line 1490), and again on `$locked` after line 1501: if
     `$src['hold_by'] !== null`, return
     `$this->denied("This game is on hold. It can't be copied until the hold is released.")` (Status 3; only the
     owner and releasers can see a held game, so Status 3 leaks nothing). On the locked path, use
     `abortWith(...)`.
  2. In `get()`, make `can_copy` false while `hold_by` is set: `$canCopy = $active && $row['hold_by'] === null && …`.
     `can_save` follows from it (see M1).
  3. Tests in `BattleGameModerationTest`:
     - the owner and a releasing officer both get Status 3 copying a held game;
     - after `release`, the owner's copy succeeds;
     - `get` on a held game has `can_copy === false`.
  4. Record this in the README §8 as a new D-row: "a held game can't be copied".
  5. Phase 7's "Adopt onto my field" (a normal copy) inherits the refusal. Say so in the phase 7 handoff.

### I2. An admin-level hold can't be released from the UI

- **Severity:** important (a held game stays private for good unless someone calls the endpoint by hand).
- **Where:**
  - `class.BattleGame.php:797-803`: `mayReadHeld` excludes `hold_level = 'admin'` and admins (D21).
  - `searchWhere()` `:2271-2275`: there is no list of held games.
  - `controller.BattleGame.php` `showGame()` answers "Battle game not found." to the admin.
  - The `#bgl-release` button lives only on the game page.
- **Evidence** (`RevHoldMatrixTest::testHeldReaderCopySaveButtons`):
  - The admin unshares a public game: Status 0, level `admin`.
  - The admin's `get` → Status 1 (not found). The admin's `search` (scope all) doesn't list it.
  - The owner's `get` shows the hold: `{level: admin, reason, by_persona: admin}`, so their banner reads "An ORK
    admin unshared this game … It stays private until they release it."
  - `canRelease` is true for the admin, but no page offers the button. The same goes for a private game an
    admin unshares, which the build notes allow ("Admin may unshare … private ones included").
- **Fix** (pick (a) unless the owner prefers otherwise; it keeps D21's "admin authority alone does not open a
  private game for reading" while giving the release a home):
  - **(a) A "Held" tab for admins.**
    1. `normalizeFilters` accepts `scope = 'held'`.
    2. In `searchWhere`, mirror the `removed` branch: for admins
       `['g.status = \'active\'', 'g.hold_by IS NOT NULL', 'g.hold_level = \'admin\'']` with no
       `visibleWhere`; for everyone else `['0 = 1']`.
    3. Cards there show "Held" and link to the game.
    4. In `mayReadHeld`, return true when `!empty($viewer['is_admin']) && $row['hold_level'] === 'admin'`. The
       admin placed that hold and needs the page to release it.
    5. Add the tab in `Controller_BattleGame::index` after Removed.
    6. Update README D21 to read: "…an admin may read a game held at admin level (to release it); otherwise an
       admin's authority alone never makes a private game readable."
  - **(b) Refuse admin holds on private games, and make admin holds readable by admins.** That is step 4 of (a)
    on its own, plus `holdLevelFor` returning null for `visibility = 'private'`. But public games then still
    have no list.
  - **Tests either way:**
    - an admin `get`s an admin-held public game (Status 0, `can_release` true) and releases it;
    - a non-admin's `scope=held` returns 0 rows;
    - the admin's `scope=held` lists the game.

---

## Minor

### M1. A releasing officer sees Copy, Save and Unshare on the held game, and each one fails

- **Where:** `class.BattleGame.php:867` (`can_copy`), `:902` (`can_save`), `:917` (`can_moderate`), and
  `BattleGame_game.tpl:192-200`.
- **Evidence:**
  - For the park officer reading their own held game (`mayReadHeld`), `get` gives `can_copy`, `can_save`,
    `can_moderate` and `can_release` all true.
  - The page renders `#bgl-copy`, `#bgl-save`, `#bgl-unshare` and `#bgl-release`.
  - `copy` → "Battle game not found.", `save` → "Battle game not found.", `unshare` → "This game is already
    unshared."
  - On a removed and held game, the admin's `can_moderate` is true because `canRelease` is, so the admin sees
    Unshare there too.
- **Fix:**
  1. In `get()`, compute `$viewable = self::canView($row, $viewer)`, and set
     `$canCopy = $viewable && $active && $row['hold_by'] === null && $viewer['uid'] > 0 && !$viewer['read_only']`.
  2. Add `'can_unshare' => $row['hold_by'] === null && self::holdLevelFor($row, $viewer) !== null`.
  3. In the template line 198, show `#bgl-unshare` on `can_unshare`, not `can_moderate`.
  4. In `showGame()`, pass `can_unshare` into `BglConfig`.
  5. Add `can_unshare` to the D22 key list, and update the pinned key-list tests.

### M2. Concurrent saves, or copies within one lineage, deadlock (one request fails)

- **Where:**
  - `class.BattleGame.php:1630-1631`: `save` runs INSERT then recount.
  - `:1655-1657`: `unsave` does the same.
  - `:1500` and `:1577`: `copy` locks the source, inserts, then recounts the root.
  - `:1855-1860` and `:1893-1898`: `remove` and `restore` lock the row, then recount the root.
- **Evidence:** two mariadb sessions ran the code's exact statement shapes.
  - `dl2.sh`: two players save the same game. Each runs `INSERT IGNORE` into the save table, then
    `UPDATE … save_count = (SELECT COUNT(*) …)`. The result is
    `ERROR 1213 (40001) Deadlock found` for one of them. The count stays right (1) because InnoDB rolls the loser
    back, and the domain then answers "Could not save the game.".
  - `dl.sh`: copies of two different children of one root give the same 1213. Each session runs
    `FOR UPDATE` on its source, `INSERT … SELECT` with `root_id = R`, then `recountCopies(R)`.
  - Cause: each recount's locking read on the `idx_game` / `idx_root` range waits on the other transaction's
    newly inserted row.
- **Fix** (take the parent row lock first, so the transactions queue up):
  1. In `save` and `unsave`, right after `START TRANSACTION`, run
     `SELECT battlegame_id FROM ork_battlegame WHERE battlegame_id = {id} FOR UPDATE` (`unsave` already locks the
     save row; lock the game row before it).
  2. In `copy`, `remove` and `restore`, after `START TRANSACTION`, lock the lineage root first
     (`… WHERE battlegame_id = {root} FOR UPDATE`, using the `root_id` from the unlocked read, or the row itself
     when it is a root). Then lock the row, and abort with the usual message if the locked row's `root_id`
     differs from the one used.
  3. Keep the order the same everywhere (root, then row) so remove/restore and copy can't invert it.
  4. Re-run `dl.sh` / `dl2.sh` by hand: the second session should wait, then succeed.
  5. A PHPUnit test isn't practical here. Note the manual check in the build notes.

### M3. A principality officer can release a parent-kingdom officer's kingdom hold (the D6 gap one level up)

- **Where:** `class.BattleGame.php:1719-1720` (`canRelease`, level `kingdom`: `scope_kingdom_id` in
  `officer_kingdom_ids`).
- **Evidence:**
  - Take a park game in principality P's park B.
  - The kingdom officer of the parent K unshares it. That sets level `kingdom`, because `officer_kingdom_ids` of
    K includes P.
  - `canRelease` is true for P's own officer (matrix row `park@B(P) placer=kingOfficer`: `pOfficer=RLH`). So the
    principality can lift the parent kingdom's hold.
  - D6 exists to stop exactly this for park and kingdom levels.
- **Fix** (no migration; `hold_level` is `VARCHAR(8)`):
  1. In `holdLevelFor`, when the viewer's kingdom authority over `scope_kingdom_id` comes only through a parent,
     return `'parent'`. Concretely: `scope_kingdom_id` is in `officer_kingdom_ids`, but the viewer has no direct
     `AUTH_CREATE` grant on it and holds the parent. To detect this, add `officer_direct_kingdom_ids` to
     `viewer()`: the kingdom ids taken from grant rows before the principality expansion in `officerScopes()`.
  2. In `canRelease`, `'parent'` requires `parent_kingdom_id(scope_kingdom_id)` in `officer_kingdom_ids`. Pass
     the parent id in the row (`get`/`release` load it with `kingdomName`'s query) or into a new pure argument.
  3. Teach `holdPayload` the label: the parent kingdom's name.
  4. Test both directions: P cannot release K's hold; K can release P's.
  5. If the owner prefers to accept the current behaviour instead, add a README §8 row saying a principality's
     officers may release holds placed by the parent kingdom's officers.

### M4. Saving a link-only game counts a save that never shows in the Saved tab

- **Where:** `class.BattleGame.php:1616-1623` (`save` with the slug viewer) and `:2281-2286` (`scope=saved` uses
  `visibleWhere` without a slug).
- **Evidence** (`RevSlugSaveTest`): for a private game with a link, an outsider calls `save(id, outsider, slug)`
  → Status 0, SaveCount 1. Their `scope=saved` gives `Total` 0. The bookmark is unreachable except through the
  link page, yet it inflates `save_count` and "Most saved".
- **Fix** (pick one, then record the choice in the build notes):
  - **(a)** Refuse it. In `save()`, after the slug `canView` passes, check `self::canView($row, $this->viewer($uid))`
    (no slug). If that is false, return
    `$this->fail("Games opened by a link can't be saved. Copy it to keep it.")`. In `get()`, set
    `can_save = false` when the game is viewable only by slug.
  - **(b)** Keep it, and in the Saved tab add a muted line: "N saved games aren't shown because they are no
    longer shared with you", from a count of save rows minus visible ones.

  (a) is simpler and matches the Saved tab's "visible games" rule. Add a test.

### M5. The user guide still says moderation is "coming in a later phase", and says nothing of copy and save

- **Where:** `docs/battle-game-library-guide.md:54-55`.
- **Evidence:** `grep` shows "The ability to unshare a game that breaks the rules is coming in a later phase."
  Phases 3 and 4 only touched lines 15 and 25 (the phase 2 nits).
- **Fix:** replace those lines with short sections on the following, in the guide's existing sentence-case style:
  - **Copy:** private, with a credit line; the original is named only if you can see it.
  - **Save:** the Saved tab, games you can still see.
  - **The park and kingdom pages' "Battle games of this park/kingdom".**
  - **Officer unshare:** the reason is shown to the owner; the game stays private until an officer of that level
    releases it; it can't be copied while held (after I1).
  - **Admin remove.**

---

## Nits

- **N1.** README D21 overstates. "An admin's authority alone never makes a private game readable" isn't true:
  - An admin can `remove` a private game, then `get` it (rule 1: non-active rows are admin-readable).
  - `activity()` (`class.BattleGame.php:1923`) answers any game for an admin, private ones included (probe:
    `priv/admin = 0`), which confirms the id exists and shows its sharing history.

  Both match the plan. Reword D21 to "…except through the removed path and the history endpoint, both admin
  powers by design". Alternatively, limit admin `activity` to rows the admin can read or release, plus removed
  rows.
- **N2.** `release()` answers "Battle game not found." to the owner, who can see the game
  (`class.BattleGame.php:1808`). README 5.3 reserves not-found for rows the caller can't view; Status 3 "Only an
  officer can release this hold." would fit it. The plan says "not found", so this is optional: fix it, or note
  it in the build notes.
- **N3.** History `visibility` lines show the raw detail ("Changed who can see it: private -> park",
  `battlegame-view.js:287-294`). The plan's example reads "Shared with park → kingdom". Map the two keys
  through labels (Private, Park, Kingdom, Everyone) and use "→".
- **N4.** The credit text is "Copied from another game" (`class.BattleGame.php:1448`); spec rule 8 says "Adapted
  from another game". Either change the string, or add it to README §8 (the phase 3 plan chose "Copied").
- **N5.** The print CSS sets `.bgl-root * { background: transparent !important }` (`battlegame.css:198`), so team
  colour swatches print as empty boxes. Add `.bgl-swatch { background: revert !important; print-color-adjust:
  exact; -webkit-print-color-adjust: exact; }` after that rule, or rely on the shape and drop the swatch in print.
- **N6.** `copy()` checks the per-owner limits before `START TRANSACTION` (`class.BattleGame.php:1493`), the same
  as `create`. Parallel copies can overshoot the 30-a-day limit by a few. Acceptable; note it in the build
  notes, or re-count after locking.
- **N7.** The hold payload and the activity rows give the owner the officer's persona (`by_persona`, `by`). The
  plan asks for this, and the banner doesn't show it, but the owner can see who unshared their game through
  `BattleGameAjax/get` and History. Confirm with the product owner that officers aren't meant to be anonymous.
  If they are, drop `by_persona` for non-releasers and blank `by` on `unshare` / `release` rows for the owner.

---

## Regression: phase 2 review fixes

| Item | Status | Evidence |
|---|---|---|
| I1 fit `Total` | fixed | `RevP2FixTest`: `sort=fit&players=8` gives `Total` 2 with and without `include_unset`. With `per_page=1`, pages 1 and 2 have one row each and page 3 is empty. `Capped` is false. `BattleGame_index.tpl:246` shows the capped note. |
| M1 fit row width | fixed | `fitPage()` selects the rank columns only (`class.BattleGame.php:2428-2433`) and loads `g.*` for the page's ids alone. |
| M2 `hold` in `get` | fixed (now full phase 4 payload) | The owner's `get` on a held game returns `{level, reason, at, by_persona, scope_label}`; the share fieldset renders `disabled`. |
| M3 malformed query | fixed | `constraintsFromQuery('?q=100%&no_siege=1')` and `'?no_siege=1&q=%E0%A4%A'` both give `{"no_siege":true}`, with no throw. |
| M4 refocus | fixed (code read) | `battlegame-index.js:32-47` sets the `bgl-refocus` flag only on the `q` input path and restores the caret on load. Browser not run. |
| M5 notes joined | fixed | `BattleGameSuggest.php:244` uses `implode('; ')`, pinned by `BattleGameSuggestTest:34,36`. |
| N1, N4 | fixed | No `share_url_now` remains; `regenerate` with no link is treated as `on`. |

## Conformance with the plans and README

- **Matches:**
  - Phase 3 copy rules 1 to 6 (title unchanged, credits as they are, `published_at` NULL, activity on the new game
    "from #id", root recount excluding removed rows).
  - Save and unsave rules, sorts, scope routes, and the Reports-tab links (`$IsLoggedIn`, `$park_id` and
    `$kingdom_id` are the real variable names).
  - Phase 4 `holdLevelFor` / `canRelease` / `unshare` / `release` / `remove` / `restore` / `activity` rules,
    `subject` handling (`field` → "Not available.", anything else → "Bad request."), `game_status`, and the
    Removed tab.
  - D21 and D22 as written (apart from N1).
- **Gaps:** I1 (the hold must block re-sharing; copy defeats it), I2 (admin holds have nowhere to be released),
  M3 (the D6 intent one level up), M5 (the guide).

## Things phases 5 to 10 must adapt to

1. **Phase 5 (fields).**
   - `unshare` / `release` / `remove` / `restore` return "Not available." for `subject !== 'game'`
     (`class.BattleGame.php:1751, 1803, 1834, 1876`). The plan's line 544 ("if phase 4 only implemented games,
     extend those actions here") applies: branch on `subject` into `BattleGameField` methods.
   - Reuse the pure `holdLevelFor` / `canRelease` on the field's `scope_*` columns. Do not use the plan's
     `HasAuthority` loop: README §11 item 7 says to use the viewer's officer lists.
   - `activity()` takes no `subject` and hard-codes `subject_type = 'game'`. Add a `subject` parameter to the
     `activity` action (default `game`), and add it to the pinned tests.
   - `mayReadHeld` is game-only and private. Fields need the same rule, together with whatever I2 decides for
     admin holds.
   - Field clone must refuse a held field, the same as I1.
2. **Phase 6 (layouts).**
   - `copyLayouts($fromId, $toId, $maps)` gets `$maps = ['team' => [old => new], 'objective' => [...], 'zone' => [...]]`,
     built inside `copy()`'s transaction after every child list. An unmapped team becomes NULL in the child rows;
     `remapRefs` should match that.
   - After M2's fix, copy holds the root lock as well as the source lock. `copyForGame` must not lock other
     `ork_battlegame` rows (lock order).
   - The phase 6 plan's line 435 ("depth-counted helpers") is superseded by README §11 item 5. The YapoMysql
     helpers are in fact depth-counted (build notes, phase 1, deviation 1), but callees still never begin or
     commit.
   - Set the copy's `layout_count` inside the transaction. `copy()` inserts it as 0 today.
3. **Phase 7.** "Adopt onto my field" uses `copy()`, so it inherits I1's held-game refusal and the limits. Copy
   sends the slug only when the page was opened by slug (`BglConfig.game.slug`); reuse that.
4. **Phase 8.** Suggestion lists must go through `visibleWhere` (held and removed games drop out for free).
   `save_count` and `copy_count` are exact recounts and safe to rank on; after M4 they mean "visible saves".
   There is no park saved set (phase 8 plan, line 307, already says so).
5. **Phase 9.** Slots: the game page now has an action bar with Save, Copy, Unshare, Remove, Restore and Print,
   a hold banner above the header, and History below layouts. Put `game_view_actions` inside `.bgl-actions`,
   after Print, which the print CSS hides.
6. **Phase 10 CA-14 (reports).**
   - Resolving into `unshare` must handle "This game is already unshared." (Status 1) and Status 3 for public
     games (only admins can hold those).
   - Resolving into `remove` needs an admin.
   - For admin-level outcomes, I2's Held tab is where the release lives.
7. **Phase 10 CA-17 (history).** `ork_battlegame_activity` stays sharing and moderation only (README 5.11).
   Content revisions go in its own table, not in `activity`.
8. **Everyone.**
   - `viewer()` is cached per instance; tests that change grants must use a fresh `BattleGame`.
   - The scope-route template contract is `Heading`, `RoutePath`, and empty `Tabs`.

## Not verifiable here

- Playwright (the phase 3 and 4 describe blocks): its selectors (`#bgl-copy`, `#bgl-save`, `.bgl-lineage`,
  `#bgl-unshare`, `#bgl-modal-reason`, `.bgl-hold`, `#bgl-release`) match the templates. I did not run it.
- Print preview, the focus trap in the reason dialog, the dark theme and the 390 px layout.
- MariaDB deadlock behaviour on the docker server (expected to be the same: InnoDB, REPEATABLE READ).
