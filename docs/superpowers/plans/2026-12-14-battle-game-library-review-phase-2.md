# Battle game library, phase 2: review findings

Reviewer: Opus. Scope: commits `4f94b18^..54a11ff` on `feature/battle-game-library`. That is 9 commits: the phase 1
review fixes (`4f94b18`) and the 8 phase 2 commits, 27 files.
Read against the phase 2 plan, the README (authoritative), the build notes and the phase 1 review.

## Verdict

No blockers. One important finding: the "Best fit" sort's count and pages disagree with the rows it lists.
The security-relevant core of the phase is sound, and I checked each part with a probe:

- **`visibleWhere` and `canView` agree.** I ran a 3,000-case randomized differential with 0 mismatches. It used 288 rows covering every visibility × scope park {0, A, B} × scope kingdom {0, K, P, X} × status {active, deleted, removed} × owner, some with slugs. Viewers were synthetic and random: uid 0 or real; park 0 or set; random subsets of `kingdom_match_ids`, `officer_park_ids` and `officer_kingdom_ids`, including empty lists, 0 and negative ids; admin on or off; `via_slug` set to null, '', a bad format, an uppercase copy of a real slug, a non-existent slug or real slugs. Each ran with `includeInactive` true and false. No empty `IN ()` was ever emitted.
- **SQL in `searchWhere` and `tagSuggest`.**
  - About 45 hostile inputs ran through `search()` with a non-deprecation error handler: quotes, backslashes, `%`, `_`, `') OR ('1'='1`, `\' OR 1=1 #`, NUL and control bytes, FULLTEXT operators `+ - ~ * @ "`, a 300-character word, unicode, and arrays where strings belong. The same went into every enum, list, int and credit field, plus `scope_park_id='1 OR 1=1'`, `sort='title; DROP'` and `page=10^20`.
  - Every call returned Status 0 with **zero SQL warnings**.
  - `LIKE` escaping is exact: credit `%`, `_` and `\` match only rows that contain them literally.
  - FULLTEXT handles `O'Brien` / `can't` / `élan` / `x-ray` correctly.
- **Hidden equals missing.** I compared signed out, outsider, owner and admin against private, deleted, removed, held, held-with-link, park-shared and missing rows, by id and by slug. That covered the Ajax `getBody`, `setVisibilityBody` and `shareLinkBody`, and the page controller `game()` / `s()` (`data` keys, `Error`, `page_title`, `no_index`). Every not-viewable case gives a byte-identical `{"status":1,"error":"Battle game not found."}`. Every page gives an identical data shape (`no_index, page_title, page_title_verbatim, Error`).
- **The slug reaches only the owner.** For non-owners (and for the admin) neither the Ajax `get` payload, the page `data` (JSON-encoded and searched), the rendered HTML nor `window.BglConfig` contains the slug or a `share_url`. The owner gets `share_url` only, never the bare slug, on the Ajax path. Cards and search rows carry no slug.
- **Holds.** A held game refuses `setVisibility` to park, kingdom and public, and refuses link `on` and `regenerate`. `off` and `private` are allowed. The check is repeated under `FOR UPDATE`. There is no `unshare` in phase 2, as planned.
- **Profanity on update** fires for park-shared and link-only games: title, aliases, tags and credit name come out keyed `core.title`, `tags.1`, `credits.0.person_name`. It also fires on the share and link paths for stored rows. It does not fire for private drafts.
- **`no_index`**: the index is indexable only with default filters (page 2 included). Game pages are indexable only when public, active and opened by id. Every `s/{slug}`, every error page and deleted or removed rows seen by an admin are noindexed.
- **Escaping.** I rendered the index (signed in with hostile `q`, `credit`, `tag`, `scope`, `page`, `per_page`, and signed out) and the game page (owner, park-mate via slug, signed out via slug). The inputs were a hostile title, summary, tag, owner persona and park name. No raw `<img`, `<script>`, `<svg` or `<b>` appeared. Filter echoes are `&quot;`-escaped, and link URLs are `http_build_query`'d and `$h`'d. Every client-side insert is `textContent` / `createElement` / `setAttribute`, apart from the DOMPurify'd Markdown.
- **CSRF.** `CSRF_EXEMPT = ['get','preview_md','search','tags']` is pinned by `BattleGamePureTest::testCsrfExemptList`, and `testDecideCsrf` covers `set_visibility` and `share_link`. The two new mutating actions are not exempt, and signed-out callers get status 5.
- **Phase 1 fixes M1 to M8 hold** (spot-checked, see "Evidence").

Counts: **blocker 0 · important 1 · minor 5 · nit 8**.

## Unit-suite baseline: the 144 errors and 25 failures are pre-existing, not caused by this branch

**Cause.** The 144 errors and 25 failures come from running PHPUnit on the **path** `tests/Unit` rather than `--testsuite unit`. The path form includes `tests/Unit/OrkDb`, which `phpunit.xml.dist` excludes from the `unit` suite. 140 of those tests error with `Class "OrkDb\Wiring" not found` (the ork-db tool classes are not autoloaded outside their own runner). The branch does not touch them.

The README §2.2 command (`--testsuite unit`) gives **6 errors and 23 failures (29 in total)** on both commits. The failing tests are exactly the same.

Commands (scratch worktree outside the repo, removed afterwards; `vendor/` symlinked in, since there is no composer autoload of app code):

```bash
S=/tmp/claude-0/s/724270568015/scratchpad/rev2
git worktree add --detach $S/base 33714e6 && ln -s /home/user/ORK3/vendor $S/base/vendor
# README command, HEAD (54a11ff), run twice
cd /home/user/ORK3 && ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory="$S/pc_head" --testsuite unit --log-junit $S/head.xml
# README command, base (33714e6)
cd $S/base && ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory="$S/pc_base" --testsuite unit --log-junit $S/base.xml
# the path form (what produced 144/25), HEAD then base
ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=... --log-junit $S/headdir.xml tests/Unit
ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory=... --log-junit $S/basedir.xml tests/Unit
# failing names: every <testcase> with <failure> or <error>, "Class::method kind", sorted; then diff
git worktree remove --force $S/base && git worktree prune
```

| Run | Tests | Errors | Failures |
|---|---|---|---|
| HEAD `--testsuite unit` (twice) | 2199 | 6 | 23 |
| base `--testsuite unit` | 1623 | 6 | 23 |
| HEAD `tests/Unit` | 2340 | 144 | 25 |
| base `tests/Unit` | 1764 | 144 | 25 |

Diffs:

- `diff base.fails head.fails`: empty (identical 29).
- `diff basedir.fails headdir.fails`: empty (identical 169).
- `comm -13 head.fails headdir.fails`: only `tests/Unit/OrkDb/*` classes (ValidateTest 20, DeploySandboxTest 15, WiringTest 12, DeploymentTierTest 11, ExtractTest 9, and others).

None of the 29 is a battle game test. The builder's own junit file `unit_now.xml` (22:02) has the same 29 names. Its `unit1.xml` (21:41) had 11 extra (AbbreviationUnique, AdminDashboardTrendStats, ModelPlayerCache, QualTestScore, ServerHealthStats). They do not reproduce now and are not battle game tests: DB-state noise from that earlier run.

**Instruction for builders:** quote the README command (`--testsuite unit`) in reports, never the bare `tests/Unit` path. No code fix is needed.

## Evidence gathered (commands run)

- Phase test files, all green:
  - Unit: `BattleGameCatalogTest` 170, `BattleGamePureTest` 342, `BattleGameSearchPureTest` 40, `BattleGameSuggestTest` 24.
  - Integration: `BattleGameAjaxTest` 10, `BattleGameSearchTest` 52, `BattleGameShareTest` 20, `BattleGameTest` 26, `BattleGameViewerTest` 7, `BattleGameVisibilityAgreementTest` 9.
  - `npm run test:js`: 385 pass, 0 fail.
- Throwaway probes (all in `$SCRATCH/rev2/probe/`, none in the repo): `RevFuzzTest` (agreement fuzz), `RevSearchTest` (hostile filters), `RevHiddenTest` (hidden = missing, slug exposure, holds), `RevProfTest` (profanity paths), `RevFitTest` (fit totals and the cap), `RevM12Test` (phase 1 fixes), `rank.php` (31 ranking cases), `render.php` (template XSS and `no_index`). I checked the DB afterwards: no rows left by the probes.
- Phase 1 fixes re-verified:
  - **M1**: 8 hostile image and link inputs give 0 warnings.
  - **M2**: 20,000 emoji gives `core.rules_md: This text is too long to store. Shorten it.`; 65,532 bytes saves.
  - **M3, M4, M5, M6**: code read (`showErrors` → `partitionErrors`; `post()` never writes `cfg.csrf`; `edits.mark()/settled(seq)`; `syncWithServer` after create). The JS tests are green.
  - **M7**: `pageParam('99999999999999999999999')` = 100000, `search(page=10^23)` returns Status 0, Page 100000.
  - **M8**: no `BattleGameCore` reference remains outside its negative test.
  - **N3**: the link title is dropped. **N5**: `idParam('12/34')` = 12. **N6**: `teams: 'x'` gives `teams: Bad list.`

---

## Important

### I1. "Best fit" sort: the count and the pages include games it never lists

- **Severity:** important
- **Where:**
  - `system/lib/ork3/class.BattleGame.php:1736` (`Total` = SQL count) and `:1744-1745`.
  - `fitPage()` `:1764-1792`, which keeps only `great` and `fits`.
  - `orkui/template/default/BattleGame_index.tpl:67-70` and `:269-277` (pager from `Total`).
- **Evidence:**
  - Four public games matched "bglfit" at `players=8`: one great, one fits, one per-team game that is "Too few for even teams" (dropped as stretch), and one with no player counts.
  - `sort=fit` gave `Total=3` but listed 2 rows. With `per_page=1`, page 3 returned **0 rows**.
  - With `include_unset=1`, `Total=4`, still 2 listed; pages 3 and 4 were empty.
  - On the page, the count says "3 games" and "Page 3 of 3" shows the empty state "No battle games match. Try fewer filters." Phase 2 is the release point, and this is the "For N players" feature (acceptance 6).
  - The plan said "`Total` is still the SQL count", but it also drops stretch rows. The two rules together make this bug. The build notes record the behaviour without fixing it.
- **Fix:**
  1. In `fitPage()`, return the ranked list length too: `return ['rows' => …, 'rank' => …, 'listed' => count($order), 'capped' => count($rows) >= $cap];`.
  2. In `search()`, when `$f['sort'] === 'fit'`, set `$total = $rows['listed']` after `fitPage()`, and add `'Capped' => $rows['capped']` to the envelope (`false` for other sorts). Compute `UnsetCount` before overwriting `$total`, as it is now.
  3. In `BattleGame_index.tpl`, when `!empty($Result['Capped'])`, add to the count line: "Showing the best of the 500 most recently changed games. Add filters to narrow it." Escape it through `$h`. The Ajax `search` body gets `capped` automatically through `wireFromDomain`.
  4. Add to `BattleGameSearchTest`: the four-game fixture above, asserting `Total === 2` for `sort=fit&players=8` and that every page `1..ceil(Total/per_page)` is non-empty.

---

## Minor

### M1. The fit sort reads 500 full rows, including the eight Markdown TEXT columns, and silently drops older great games

- **Severity:** minor
- **Where:** `class.BattleGame.php:1767` (`SELECT g.* … LIMIT $cap`).
- **Evidence:**
  - With 505 recent "fits" games plus one older "great" game, `sort=fit&players=8` gave `Total=509` and a first row of tier `fits`. The great game was not on page 1 (or anywhere), because it fell outside the 500 most recent.
  - `g.*` pulls `flavor_md … balance_md` (up to 20,000 characters each) for every candidate, only to rank them. Then `cards()` loads the page again.
  - The cap itself is planned (`suggest_candidates`), but the row width is not.
- **Fix:**
  1. Select only what `rank()` and `cards()` need: `g.battlegame_id, g.title, g.summary, g.owner_mundane_id, g.visibility, g.updated_at, g.total_min, g.total_max, g.players_min, g.players_ideal_min, g.players_ideal_max, g.count_basis, g.team_structure, g.team_count_min, g.team_count_max, g.team_size_fixed, g.uneven_ok, g.reeves_min, g.duration_min, g.setup_minutes, g.complexity, g.intensity, g.copy_count, g.save_count, g.layout_count`.
  2. Check `typedCore()` first: if `cards()` → `summaryLine()` needs more core columns, add them, or re-fetch `g.*` for the page's ids only (at most `per_page`) before `cards()`.
  3. The `Capped` flag from I1 covers the user-facing side of the truncation.

### M2. A held game's share panel is never disabled: `get()` has no `hold` key

- **Severity:** minor
- **Where:**
  - `orkui/controller/controller.BattleGame.php:223` (`'hold' => $game['hold'] ?? null`).
  - `class.BattleGame.php:833-856` (the payload has no `hold`).
  - `BattleGame_game.tpl` `$held` branch.
  - Build notes line 69 ("the share panel is disabled and shows the message").
- **Evidence:**
  - `grep hold` finds the key only in the controller and the template. `get()` never sets it, so `$sh['hold']` is always null.
  - The probe with `hold_by` set showed the owner's page with the panel enabled. The server still refuses: Save answers status 3 with `HOLD_MESSAGE`, which the panel prints. So nothing leaks, but the build note is wrong and phase 4 will inherit a dead branch.
- **Fix:**
  1. In `get()`, when `$canEdit`, add `'hold' => $row['hold_by'] === null ? null : ['reason' => null]` to `$game`. Phase 4 fills `reason` from its hold columns, and nobody but the owner learns about the hold.
  2. Add an assertion to `BattleGameShareTest`: a held game's `get` for the owner has a non-null `hold`; for others the game stays not found.
  3. Correct build notes line 69 if you choose instead to leave this to phase 4.

### M3. A malformed query string crashes `battlegame-index.js`

- **Severity:** minor
- **Where:** `orkui/template/default/script/battlegame-core.js:453-454` (`decodeURIComponent` unguarded), called from `battlegame-index.js:47`.
- **Evidence:**
  - `node -e` with `C.constraintsFromQuery('?q=100%&no_siege=1')` throws `URIError`, and so does `'?no_siege=1&q=%E0%A4%A'`.
  - PHP renders these URLs fine (a hand-edited or shared link). But the throw happens at the top level of the index script, so the "Use my constraints" offer and the tag suggestions are never wired.
- **Fix:**
  1. Wrap each decode: `function dec(s) { try { return decodeURIComponent(s.replace(/\+/g, ' ')); } catch (e) { return ''; } }`, and use it for `k` and `v`.
  2. Add a case to `tests/js/bgl-core.filters.test.js`: `constraintsFromQuery('?q=100%&no_siege=1')` deep-equals `{no_siege: true}`.

### M4. The 400 ms search debounce reloads the page mid-typing and drops focus

- **Severity:** minor
- **Where:** `battlegame-index.js:32` (debounced `submit()` does a full GET navigation); `BattleGame_index.tpl` (`#bgl-q` has no focus restore).
- **Evidence:**
  - Code read. After any 400 ms pause the form submits and the page reloads.
  - Nothing puts the caret back in `#bgl-q`, so letters typed after the pause go nowhere, or into the next page's body.
  - The plan asks for the debounce, but this makes the library's main box awkward to use (not run in a browser here).
- **Fix:**
  1. In `battlegame-index.js`, before a debounced submit from `q`, run `try { sessionStorage.setItem('bgl-refocus', '1'); } catch (e) {}`.
  2. On load, if that flag is set, remove it and refocus: `q.focus(); q.setSelectionRange(q.value.length, q.value.length);`.
  3. Only set the flag for the `q` input path, not for the `change` path.

### M5. Ranking notes are run together, and the build notes describe different behaviour

- **Severity:** minor
- **Where:** `system/lib/ork3/class.BattleGameSuggest.php:214-244` (`implode(' ', $notes)`); build notes line 65 ("the arithmetic note … beats the tier note").
- **Evidence (`rank.php`):**
  - A min-6 two-team game at n=5 gives the note `"A stretch at 5: needs 6+ Odd number: one side will be short."`.
  - A max-20 game at n=23 gives `"A stretch at 23: plays best up to 20 Odd number: one side will be short."`.
  - So both notes are shown, joined with no separator. The tier note is dropped only when the arithmetic is "not ok".
  - In phase 2 the fit list never shows stretch rows, so today this only reaches `rank()` callers. Phase 8 shows stretch rows.
- **Fix:** pick one:
  - (a) Join with `'; '`. Update the build note to "both notes are shown, joined by '; '", and add a `BattleGameSuggestTest` case asserting that exact string.
  - (b) Implement what the note says: when `$a['note'] !== null`, `unset($notes['tier'])`, and add a test.

  (a) is preferred: it keeps the reason for the stretch.

---

## Nits

- **N1.** `battlegame-view.js:117` reads `share.share_url_now`, which nothing sets. The rollback only works because of the `||` fallback. Replace the line with `showLink(turningOn ? '' : linkUrl.value);`.
- **N2.** `BattleGame_index.tpl:263` labels non-public cards with `VISIBILITIES` labels ("My park", "My kingdom"). A kingdom officer or a principality member reading someone else's park game sees "My park". Use neutral labels: add `$visLabel = ['park' => 'Park', 'kingdom' => 'Kingdom', 'private' => 'Private'];` in the template and echo `$h($visLabel[$card['visibility']] ?? '')`.
- **N3.** `BattleGameSuggest.php:140`: with `team_size_fixed`, `fixedPlayers($roles, 0)` ignores per-team roles. A captain per team is not subtracted ("fixed 3 at 10 + per_team captain" gave the same note as without the role). Compute `$t = max(1, intdiv($n, $k))` and use `fixedPlayers($roles, $t)`, with a test.
- **N4.** `class.BattleGame.php:1524-1554`: `regenerate` with no current link creates one and logs `link_regen`. Treat `regenerate` with `$current === null` as `on` (log `link_on`).
- **N5.** `docs/battle-game-library-guide.md:15` omits "at least one objective" from the share list. Line 25 omits that kingdom officers also see park-shared games of their kingdom's parks (`officerOfScope`). Fix both sentences.
- **N6.** `BglCore.filtersToQuery` (`battlegame-core.js`) is exported and tested but unused at runtime. Either use it for the "Include games that don't say" link in JS, or note in the build notes that the server builds every link.
- **N7.** The odd-number penalty applies to `count_basis = total` team games too. The phase 8 text scopes team arithmetic to "`… with count_basis = per_team`". This is recorded as a deviation in the build notes. Phase 8's builder must keep it, or change it together with `BattleGameSuggestTest`; flag it in the phase 8 handoff.
- **N8.** `battlegame-view.js:57-70`: profanity refusals list the long `ProfanityFilter::ERROR_MESSAGE` once per field, with no field name. Prefix each item with the field label: map `it.field` to a short label such as "Team 1 name" or "Tag 2" via `FORM_SECTIONS` / `LABELS`. Or show the message once and list only field names.

## Not verifiable here

- Browser behaviour: the debounce and refocus, `orkConfirm` / `orkAlert` dialogs, clipboard copy, fragment scrolling to `#bgl-sec-*` after the JS builds the form, dark theme, and the 390 px layout.
- The e2e spec (its selectors `#bgl-share-save`, `#bgl-share-problems a`, `.bgl-linknote`, `.bgl-count a`, `#bgl-more`, `.bgl-card` match the templates).
- FULLTEXT stopword and `innodb_ft_min_token_size` settings on the docker server.
