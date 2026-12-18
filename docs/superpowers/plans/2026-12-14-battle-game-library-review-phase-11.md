# Battle game library: phase 11 review (org-owned games, vendored DOMPurify)

Reviewer: Opus, 2026-12-18. Branch `feature/battle-game-library` at `04bfdd7f`. Scope `598f3c88^..04bfdd7f` (12 commits). I changed no
source file. All probes, worktrees and scratch databases lived in `/tmp/claude-0/s/724270568015/scratchpad/p11/`. The two scratch
worktrees and the four scratch databases (`bgl11_fresh_empty`, `bgl11_fresh_suite`, `bgl11_backfill`, `bgl11_no11`) were removed
afterwards, and the `ork` grant on `bgl11_fresh_suite` was revoked. `ork_test` was used only for test runs and fixture-based probes
(every probe row was removed by the fixture teardown; I checked that no `BGLTEST` game, player, park or session row is left).

## Verdict

No blocker. **2 important, 5 minor, 4 nit.**

The authorization model is sound. An independent oracle that reads only role facts agrees with the real classes on all 4,800
viewer x game x action cells I ran (section 1). Hidden equals missing holds through the real controllers. Mass assignment of
owner fields is refused, hostile org names are escaped everywhere, and DOMPurify is byte-identical to npm 3.5.1. The migration is
idempotent and the suites pass against a fresh install of all 11 migrations.

The two important findings:

- **I-1. "Move this game" to yourself always fails in the UI.** The page posts `owner_id=0` for "Me", and `transfer()` requires
  `owner_id === uid`. Taking an org game back (D93, and the guide's "When you step down" advice) does not work from the page.
- **I-2. The HANDOFF launch warning and deployment checklist say to apply migrations 1 to 5 before merging.** The phase 11 code
  needs migration 11 for every library query. Following the HANDOFF as written breaks the library in production.

| Severity | Count |
|---|---|
| Blocker | 0 |
| Important | 2 |
| Minor | 5 |
| Nit | 4 |

## What I ran

| Run | Result |
|---|---|
| Unit, `--filter 'BattleGame\|AttendanceParkLazy' tests/Unit` | 907 tests, OK (5 deprecations, as before) |
| Integration, same filter, flags on | 487 tests, OK, 1 skipped |
| Integration, `BGL_CA_OFF=1` | 487 tests, OK, 1 skipped |
| Integration, `BGL_ORG_OFF=1` | 487 tests, OK, 33 skipped (32 org write tests plus the 1 skipped in every run) |
| `npm run test:js` | 704 pass, 0 fail |
| `--testsuite unit` | 2530 tests, 6 errors, 34 failures, 14 skipped. The 16 failing classes are exactly the HANDOFF §9 list. None is a battle game test |
| Unit and integration filters against a **fresh** database holding all 11 migrations (section 4) | 907 OK and 487 OK |

The counts match HANDOFF §10 and the build notes.

## 1. Authorization matrix (independent oracle)

`p11/oracle/BglOracleProbeTest.php` builds its own org shape:

- kingdom K with a principality P;
- parks A, A2, R (retired) in K, B in P, and XP in an unrelated kingdom X.

**Viewers (15):**

- signed out;
- `mem`, a member of A;
- `au`, the author, a member of A with no office;
- `oa`, officer of A;
- `oa2`, officer of A2;
- `ok`, officer of K;
- `op`, officer of the principality;
- `ob`, officer of B;
- `ox`, officer of X;
- `bmem`, a member of B;
- `adm`, an admin;
- `admoa`, an admin who is also officer of A;
- `ro`, a suspended officer of A;
- `pb`, a penalty-boxed officer of A;
- `former`, whose officer row was deleted.

**Games (28):**

- owners: player `au`, a legacy player row (`owner_id 0`), park A, park B, park R, kingdom K, kingdom P;
- each owner in private, park, kingdom and public (a kingdom owner has no park share);
- one deleted and one removed park A game.

Every game is authored by `au`. The oracle's rules are written from S6/S7/S8 and README 5.7. It reads only those role facts,
never a viewer array.

**Compared against the real classes:**

- `get`, compared field by field: status, `can_edit`, `can_transfer`, `can_unshare`, `is_personal_owner`, `can_save`, and whether
  `share_slug` is present. A hidden game was compared with the envelope for id 999999999 using `assertSame`.
- `BattleGameExport::build(json)`. I also checked that no `owner_type`, `owner_id`, `owner_mundane_id`, `updated_by`, `author` or
  `last_edited` appears in the body.
- `BattleGameCard::forPage`.
- `activity`.
- `search` with scope `all`, `mine`, `ours`, `park` (`scope_park_id`) and `kingdom`.

**Then, on a fresh game per cell:**

- `update`, `delete`, `setVisibility` (with the scope snapshot checked), `setShareLink`;
- `transfer`: every target in the viewer's own `ownersFor`, the row checked afterwards for type, id, forced visibility, scope and
  unchanged author;
- `transfer` of an admin-held game;
- `copy`, with the copy's owner and author checked;
- `save`;
- `unshare`, with the hold level checked;
- layout `create`;
- pitch `save`.

**Result: 4,800 cells and 0 real differences.** I removed three artifacts of my own harness and re-ran:

- the author hit their own 30-a-day and 300-game caps because the probe creates hundreds of games for them;
- an admin editing a deleted game gets 3, not 1, which is the pre-existing rule 1.

Points I looked at on purpose:

- **Authority flows down only.** `op` manages B and P games but not K's. `ok` manages A, B, R, K and P games. `ob` and `oa2`
  manage nothing outside their park. Holds follow S6:
  - `oa` cannot hold A's game;
  - `ok` holds it at `kingdom`;
  - `ok` holds P's kingdom game at `parent`;
  - `op` cannot hold P's own game;
  - an admin holds at `admin` (non-private only).
- **Author versus owner.**
  - `au` sees every private org game as missing, and is refused on every write.
  - `au` keeps the legacy row and the player row.
  - `au` loses `mine` for org games.
  - `owner_mundane_id` stays `au` after every transfer and copy.
- **Former officer, suspended and penalty-boxed.**
  - `former` is a stranger.
  - `ro` reads A's private game but gets 3 on every write.
  - `pb` manages nothing (`HasAuthority` drops their rows).
- **Admins read no private org game** (Q23). `admoa` reads A's private game only as A's officer.

**`owner_mundane_id` scan.** I grepped every use in `system/lib/ork3/class.BattleGame*.php`, `orkui/controller/*BattleGame*`,
the templates and the JS.

- In `class.BattleGame.php` and `class.BattleGameLayout.php`, every non-comment line carries `// author` or `// legacy owner`.
- The other hits are in `class.BattleGameCollection.php` and `class.BattleGamePlan.php`. All of them read the plan's or the
  collection's own column. I checked each line: none reads a game row.
- No controller, template or JS compares a game owner id with the viewer.
- The scan test `tests/Unit/BattleGameAuthorColumnScanTest.php` is meaningful for the two files it scans. Its self-test proves
  that it flags an unmarked line.

**Hidden equals missing through the real controllers** (`p11/oracle/BglDriverProbeTest.php`: child processes with real
`ork_session` tokens and the CSRF header). For the author and for a park member, these were byte-identical (after normalizing
tokens, timestamps and ids) to the same request for id 999999999:

- `BattleGame/game`, `BattleGame/edit`, `BattleGameX/card` and `BattleGameX/run` on a private park game;
- `BattleGameAjax/get` on the same game.

## 2. visibleWhere / ownerSql against canView

- **PHP and SQL agreement.** The oracle runs `search` (`visibleWhere` plus `ownerSql`/`orgOwnerSql`/`personalOwnerSql`) and `get`
  (`canView`/`manages`) on the same rows. They agree on every cell, and `BattleGameOwnershipAgreementTest` (fixture matrix plus
  300 seeded rows) passes.
- **Every `visibleWhere` caller.** I grepped them all:
  - games use alias `g` (search, tags, suggestions, plans 288/428, collections 140/174/332/377);
  - fields pass their own predicate (`BattleGameField.php:368`);
  - collection rows pass `c.owner_mundane_id` (`BattleGameCollection.php:121`).

  No caller uses the default with a table that lacks `owner_type`, so the default change cannot leak. A forgotten caller would
  fail loudly with "unknown column".
- **One gap**, on rows the app never writes: see n-1.

## 3. Transfer

**Checked by the oracle, read in code, or both:**

- A held game cannot move (3, `HOLD_TRANSFER_MESSAGE`).
- With a kingdom target, a `park` share becomes `kingdom`. The second activity row is written.
- A player target must be the actor. Player to player is refused.
- An org target must be in `ownersFor`. A retired park is not in it (`BattleGameField::ownersFor` uses `officerParkIds(..., true)`).
- Caps are checked.
- Not found comes before not allowed.
- Signed out gives 5, a missing or wrong token gives 3 (smoke test).
- Mass assignment:
  - `owner_type`, `owner_id`, `owner_mundane_id`, `updated_by`, `hold_by` and `visibility` inside the posted `game` JSON are
    ignored on create (the row came out `player/<caller>/<caller>`, private);
  - an array `owner_type` answers 1 "Pick who should keep this game." with no PHP warning;
  - a member creating or copying "for park A" gets 3.

**Concurrency** (`p11/conc/`, real parallel PHP processes, 20 rounds). Each round started 11 actions at the same instant on one
game:

- five transfers by two kingdom officers, to themselves, the kingdom and two parks;
- two saves;
- a copy of the game and a copy of its lineage root;
- a visibility change;
- an unshare.

Results:

- No deadlock and no "Could not move the game." in any round.
- At most one transfer won per round. The losers got "This game changed.", "Battle game not found." or 3.
- `save_count` always equalled the number of save rows.
- `copy_count` on the root was right.
- Lock order is consistent:
  - transfer locks only the game row, then the save rows of that game;
  - copy locks root then row;
  - save locks the row, then the save row.

  None waits on a lock another holds in reverse order.
- **One race found:** m-2.

Lineage, credits, saves, collections, plans, play logs and feedback after a transfer are covered by the existing tests:

- `testTransferKeepsLineageCreditsLinkAndCounts`;
- `BattleGameFeaturesOrgOwnedTest`.

I re-ran both, and the concurrency probe kept `copy_count` right.

## 4. Migration

- **Fresh empty database** (`utf8mb4_uca1400_ai_ci`). All 11 migrations ran in order, twice, with no error. That gives 29 tables.
  `SHOW CREATE TABLE` of each of the 29 is identical to `ork_test` once AUTO_INCREMENT is stripped. `idx_owner_org (owner_type,
  owner_id, status, updated_at)` exists, and `idx_owner` and `idx_owner_created` stay.
- **Backfill** (migrations 1 to 10, then legacy rows, then 11):
  - legacy rows get `owner_id = owner_mundane_id`, deleted ones included;
  - a row inserted the old way after the first run stays `owner_id 0` (the legacy rule covers it) and is fixed by the second run;
  - park rows are untouched;
  - the second run is idempotent.
- **Rollback.** The plan's list query, its "make private" UPDATE and the DROP block all work. Re-applying afterwards also works:
  org games become their authors' player games, as the plan warns.
- **Classification.** Line 144 of `migration-classification.json5` is `S`/`full`, in sorted order after `2026-12-15h`.
- **Suites on a fresh database** (`bgl11_fresh_suite`: non-BGL schema and data dumped from `ork_test`, then all 11 migrations twice,
  run from a scratch worktree whose `config.test.php` named that database): unit 907 OK, integration 487 OK. The concurrency
  workers ran inside the worktree, so they used it too. AUTO_INCREMENT moved on the fresh database and not on `ork_test`.

## 5. Regressions

- **Suggestions.** `BattleGameSuggest.php:254-270` gives +15 for "This park's own game", then +8 for "This kingdom's own game", then
  the two share boosts. `suggestCandidates` orders by own park and kingdom first and still goes through
  `searchWhere`/`visibleWhere`.
- **Park and kingdom scope routes.** Run through the real controllers (`BattleGame/index/Park/{A}`, `index/Kingdom/{K}`):
  - a private park game is listed on the park route for `oa` and `ok`, and absent for the member and the author;
  - on the kingdom route it is absent for everyone (by design, D99);
  - no warnings.
- **Layouts.** `adopt`, `lockGame` and `ownedGame` now gate on `canEdit` (oracle: layout `create` agrees on every cell).
- **Export JSON** has no owner fields (oracle check above).
- **Org switch off** (`BGL_ORG_OFF`): the suite passes. `ownersFor` returns only "Me", so the tab, the picker and the move block
  disappear.
- **Smoke harness.** It now signs in `parkOfficer` and `kingOfficer` with real tokens. `testOrgOwnedGamesThroughTheRealControllers`
  pins hidden equals missing for seven viewers.

  **Break test** (scratch worktree). I skipped owner checks in three places:
  - M1: the `canEdit` gate and the locked `manages` re-check in `transfer`;
  - M2: `canEdit` replaced by `canView` in `BattleGameLayout::ownedGame` and `lockGame`;
  - M4: the `canEdit` gate in `BattleGamePitch::save`.

  Six integration tests failed:
  - `BattleGameOrgOwnedTest::testTransferRefusals`;
  - `BattleGameOrgLayoutTest`, `BattleGameLayoutTest` and `BattleGameLayoutAjaxTest`;
  - `BattleGameFeaturesOrgOwnedTest` and `BattleGameXNarrateTest`.

  **None of them was a smoke test.** The smoke harness checks wiring and hidden equals missing, not who may write. The domain suites
  catch these mutations. The smoke `$self` assertion is too weak (m-3).

## 6. UI in headless Chrome

The pages were real controller HTML, captured through the driver with real sessions. Assets were served from the repo and Ajax was
stubbed with the server's real answer. The park was named `BGLTEST <img src=x onerror=alert(1)> "q" Park` and the kingdom
`BGLTEST </script><script>alert(2)</script> K`.

- **Hostile names.** They show as text everywhere: the badge, the share radio labels, the move select, the copy select, the owner
  picker, the "Our games" tab label and the "New game for" link. No raw markup is in any captured page, `orkConfirm` escapes, and
  the console has no errors.
- **Owner picker.** The create page as a kingdom officer offers Me, the park and the kingdom, with the `owner=park:N` preset
  selected. A member's foreign preset is dropped (`preset_owner: null`).
- **Byline.** It reads "Entered by `<author>` Last edited by `<oa>`". The badge reads "`<park>` (park) keeps this game."
- **390 px, light and dark** (game page, create page, Our games, a member's game page): `scrollWidth` 375 of 390, so no sideways
  scroll. Owner selects are 44 px tall with 16 px text. The badge colours change in dark.
- **Move block.** It confirms with escaped text, then posts `owner_type=player&owner_id=0` and shows "Could not move it. You can only
  take a game over yourself." This is I-1. The same request through the real controller answers the same.
- **DOMPurify present:** `DOMPurify.version` is `3.5.1` and the rules render with `<strong>`, `<em>`, the list and the link.
  **File blocked (404):** `window.DOMPurify` is absent and the fallback still renders the bold text and the list items, with no
  errors.

## 7. DOMPurify vendoring

- **Hashes.** I ran `npm pack dompurify@3.5.1` fresh from the registry; `latest` is 3.5.1, published 2026-12-02. The results:
  - tarball sha256 `a13c474a…e7ca` and `dist.integrity` `sha512-9fRTM0QJ…9YvEg==`, both equal to the README and the plan;
  - `cmp` of `dist/purify.min.js`, `LICENSE` and `LICENSE-MPL` against the repo copies is identical;
  - file sha256 `a13be6d8…6d64`, 31,296 bytes;
  - SRI sha384 `0wW2WsM7…idAV`, equal to both templates.
- **Templates.** `BattleGame_edit.tpl:45` and `BattleGame_game.tpl:489` load only the local file (same origin, `integrity`, no
  `crossorigin`, which is right for same origin). No BGL template or script names cdnjs, jsdelivr or unpkg. The survey and
  revised-frontend CDN tags are untouched on purpose, as documented.
- **`.gitignore`.** `git check-ignore` does not match the path, and all four files are tracked.

## 8. HANDOFF accuracy

The test counts, the migration table, the owner decisions and the flag text are accurate. Inaccuracies are listed in I-2 and m-4.

---

## Findings

### I-1 (important). "Move this game" to yourself always fails from the page

- **Where:**
  - `orkui/template/default/BattleGame_game.tpl:289` writes `player:0` as the option value for "Me (a personal game)";
  - `battlegame-core.js` `parseOwnerKey` maps it to `{type:'player', id:0}`;
  - `battlegame-view.js:412` posts `owner_id: 0`;
  - `system/lib/ork3/class.BattleGame.php:2862-2865` refuses `owner_id !== $uid` with 3 "You can only take a game over yourself."
- **Evidence:**
  - Real controller as a kingdom officer on a park game: `BattleGameAjax/transfer` with `owner_type=player&owner_id=0` answers
    `{"status":3,"error":"You can only take a game over yourself."}`. The same with `owner_id=<uid>` answers 0.
  - Headless Chrome: clicking Move, then "Move it", posts `owner_id=0` and shows the alert.
  - Create and copy accept `0` as "me" (`resolveOwner`, line 1578), so only transfer is broken.
  - No test drives the page's payload: the smoke self-transfer passes the uid and accepts any status (m-3), and the build notes'
    Chrome run stubbed the Ajax.
  - The guide (`docs/battle-game-library-guide.md`, "When you step down: Move one to yourself first") tells officers to do exactly
    this.
- **Fix:** in `BattleGame::transfer`, treat `player` with `owner_id 0` as the caller, the way `resolveOwner` does. Right after the
  type check:

  ```php
  if ($ownerType === 'player' && $ownerId === 0) { $ownerId = $uid; }
  ```

  Keep the refusal for any other id. Add these tests:
  - `BattleGameOrgOwnedTest::testTransferToMeWithIdZero` (`ok` moves a park game with `('player', 0)`: Status 0, owner `player/ok`);
  - an Ajax test in `BattleGameAjaxTest` posting `owner_id=0`.

### I-2 (important). The HANDOFF deploy instructions omit migration 11, which the phase 11 code requires

- **Where:**
  - `docs/superpowers/plans/2026-12-14-battle-game-library-HANDOFF.md:7`: launch warning option 1, "Apply migrations 1 to 5 … then
    merge";
  - `:90`: checklist step 1, "Apply migrations 1 to 5 (and 6 to 10 …)";
  - §4 row 11 says "apply with 1 to 5 if you merge the whole branch", which contradicts both.
- **Evidence:** on a scratch database with migrations 1 to 10 only, the SQL `visibleWhere` now builds for a signed-in viewer fails:

  ```
  SELECT COUNT(*) FROM ork_battlegame g WHERE (g.status = 'active' AND ((g.owner_type = 'player' AND …
  ERROR 1054 (42S22): Unknown column 'g.owner_type' in 'WHERE'
  ```

  `create` also inserts `owner_type`, `owner_id` and `updated_by`. Every library list, search, game page and create would fail
  after a merge that followed the HANDOFF.
- **Fix:** in the HANDOFF, change the launch warning option 1 and checklist step 1 to "Apply migrations 1 to 5 **and 11**". State
  in §4 that migration 11 is required by the core library code whenever phase 11 (PR 6) is merged, and that it must run again after
  the deploy. In option 2 ("define BGL_ENABLED false"), add that migration 11 must be applied before the flag is flipped.

### m-1 (minor). Phase 11 silently changed who may hold a park or kingdom **field**

- **Where:** `system/lib/ork3/class.BattleGame.php:2172-2176` (`holdLevelFor` now filters levels through `holdAllowedFor`, which reads
  `owner_type` from the row). `BattleGameField` calls `BattleGame::holdLevelFor` on field rows, which have `owner_type` too:
  - `class.BattleGameField.php:500` (`can_unshare`);
  - `:1301` and `:1315` (unshare);
  - `:1455` (activity).
- **Evidence:**
  - Probe (`p11/field/`): a park field shared `park` gives the park's officer `{"Status":3,"Error":"You can't unshare this field."}`.
  - A kingdom field shared `kingdom` gives the kingdom's officer the same.
  - Before phase 11 (`598f3c88^`), `holdLevelFor` returned `'park'` for the first case.
  - README D92 describes the rule for games only, and no field test covers the change.
- **Fix:** pick one of the two.
  - (a) Keep the new rule for fields too: add README row D109 ("holds on org fields follow D92"), and add
    `BattleGameFieldTest::testOrgFieldOfficersCannotHoldTheirOwnField`.
  - (b) Restore the old field behaviour: add a parameter `bool $ownerLevels = true` to `holdLevelFor`, skip the `holdAllowedFor`
    filter when it is false, and pass `false` from the three `BattleGameField` call sites. Then add a field test pinning the old
    `'park'` level.

  I recommend (a): it is the same reasoning as D92.

### m-2 (minor). A save that races a transfer leaves the new player-owner with a bookmark of their own game

- **Where:** `class.BattleGame.php:2080` checks `isPersonalOwner` on the unlocked first read. The lock at 2091 does not re-check.
- **Evidence:** the parallel probe (`p11/conc/conc.txt`), with `save` by `ok` racing `transfer` to `ok`: in 2 of 20 rounds,
  `ork_battlegame_save` held a row `(ok, game)` while the game's owner was `player/ok`, and `save_count` counted it. The transfer's
  "delete the new keeper's save row" ran before the save inserted.
- **Fix:** in `save()`, change the locked read to `SELECT * … FOR UPDATE`. On that row, re-check `canView` (not found) and
  `isPersonalOwner` (Status 1, the same message) before the INSERT. No test is needed beyond reading the code. Optionally,
  `BattleGameConcurrencyTest` can gain a race of 1 save against 1 transfer-to-self that asserts no self-save row afterwards.

### m-3 (minor). Test gaps around the transfer UI path

- **Where:** `tests/Integration/BattleGameFeaturesRealControllerSmokeTest.php:817-818` checks `assertContains($this->wire($self),
  [0, 1, 3])` for a kingdom officer moving a private kingdom game to themselves. The only right answer is 0. The e2e addition
  (`tests/e2e/battle-game-library.spec.ts`, phase 11 block) also never clicks Move. The plan's Task 9 Step 4 asked for "the officer
  shares it with the park", which is not written.
- **Evidence:** with the I-1 bug present, the whole suite is green.
- **Fix:**
  - Assert `0` at line 818.
  - Add a smoke case posting `owner_type=player&owner_id=0` (expect 0 after the I-1 fix).
  - In the e2e block, add a step that selects "Me (a personal game)", confirms, and expects the badge to disappear, plus the
    share-with-park step.

### m-4 (minor). HANDOFF and README stale counts and PR split

- **Where and evidence** (`git rev-list` / `git diff --shortstat`):
  - `HANDOFF.md:28` and `:157` say "118 commits". `c43192f..HEAD` is now **132**.
  - `:157` says "310 files, about +68,600 lines against `33714e6`". It is now **329 files, +74,597**.
  - `:30` and the PR-5 row say "22 are the final pass" / `dda4d2b^..HEAD (22)`. That range is now **36** and includes all of phase
    11, so it overlaps PR 6.
  - The PR-6 row says "land it after PR 1 and 2". Phase 11 modifies files that PR 4 and PR 5 create, so it cannot land before them:
    - `BattleGameFeaturesRealControllerSmokeTest.php` was added in `dda4d2bb` (PR 5);
    - `class.BattleGameCollection.php`, `class.BattleGamePitch.php` and the `BattleGameFeatures*` tests are wave A (PR 4).
  - `:45` says "(D1 to D84)". The README now goes to D108.
  - `:24` (§1) still lists "the DOMPurify CDN load" as not verified. It is vendored now.
  - `:63` (§4 intro) says "All are idempotent DDL". Migration 11 carries a DML backfill.
  - README `:26` (table §1) says phase 11 depends on "1 to 8". It also depends on phase 9 and the final pass.
- **Fix:**
  - Update the numbers above.
  - Make PR 5 `dda4d2b^..598f3c88^` (24 commits plus the docs commits in between).
  - Make PR 6 `598f3c88^..04bfdd7f` (12), and state that it lands after PR 4 and PR 5.
  - Replace "D1 to D84" with "D1 to D108".
  - Drop the CDN item from §1.
  - Reword §4 to "idempotent DDL; migration 11 also has an idempotent data backfill".
  - Set README row 11's dependency to "1 to 9 and the final pass".

### m-5 (minor). The library owner filter has no control in the UI

- **Where:** `orkui/template/default/BattleGame_index.tpl:128-140` (form at 133, hidden input at 139) renders only a hidden `owner` input and a "Show all" link when the
  filter is already set. Nothing on any page produces an `owner=park:N` link or select. Plan Task 9 asked for an owner `<select
  name="owner">` in the Ours tab when `OrgOwners` has more than one entry.
- **Evidence:** the captured "Our games" page for an officer has 0 `name="owner"` controls. The only `owner=` in it is the "New game
  for …" link to `BattleGame/create`.
- **Fix:** in the Ours tab, when `count($orgOwners) > 1`, render inside `#bgl-filter-form` a `<select name="owner">` with an empty
  "All my parks and kingdoms" option plus one option per org (value `type:id`, label `$h(label)`), preselected from `$f`. Remove the
  separate hidden input when the select is drawn. Escape as the rest of the template does.

### n-1 (nit). ownerRef and personalOwnerSql disagree on a negative player owner_id

- **Where:** `class.BattleGame.php:93` (`$type === 'player' && $id <= 0` falls back to the author) and `:536` (SQL only matches
  `owner_id = 0`).
- **Evidence:** read in code. The app never writes a negative id and the column is `INT` signed, so only a hand-made row could hit it.
- **Fix:** use `$id === 0` at line 93, or `owner_id <= 0` in the SQL. Add a row with `owner_id = -1` to the agreement fuzz.

### n-2 (nit). A retired kingdom can be a create, copy or transfer target

- **Where:** `class.BattleGameField.php:321-325` (`ownersFor` lists every kingdom in `officer_kingdom_ids` with no `active`
  filter). Parks are filtered (`officerParkIds(..., true)`). Games inherit this.
- **Evidence:** read in code. It is the same for fields.
- **Fix:** add `AND active = 'Active'` to the kingdom query in `ownersFor`, and add a test with a retired principality.

### n-3 (nit). Org caps are checked outside the transaction

- **Where:** `ownerLimitRefusal` is called before `START TRANSACTION` in `create` (1617), `copy` (1933) and `transfer` (2876).
- **Evidence:** read in code. Concurrent moves into one org could pass 500 by a few. This is the same pattern as the existing
  player cap.
- **Fix:** none needed now. If ever wanted, re-count under a `SELECT … FOR UPDATE` of the org's park or kingdom row inside the
  transaction.

### n-4 (nit). Tab order and wording versus the plan

- **Where:** `controller.BattleGame.php:119-125` puts the Ours tab before Mine (the plan said after Mine). The byline does not use
  the plan's "Kept by `<label>` · Entered by `<author>`". It renders a separate badge line, "`<park>` (park) keeps this game.",
  which reads fine.
- **Fix:** none required. Record it in build notes if the order is intended.

---

## Not verified

- PHP 8.1 itself (production). The 8.2+ scan test passes.
- The Playwright e2e on the docker stack.
- Real Font Awesome icons. Font Awesome loads from a CDN that was blocked here.
- Production-size `EXPLAIN` for the new `personalOwnerSql` (`owner_type = 'player' AND (owner_id = U OR (owner_id = 0 AND
  owner_mundane_id = U))`). On real data it should use `idx_owner_org`. Worth one `EXPLAIN` on the docker database.
- Whether the smoke harness catches a brand-new ungated Ajax action. I did not repeat that break test; the final review's m-3 stands.
