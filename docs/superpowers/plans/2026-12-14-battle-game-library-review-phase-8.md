# Battle game library, phase 8: review findings

Reviewer: Opus. Scope: commits `7945bbd^..7218f5e` on `feature/battle-game-library`. That is the phase 7 review-fix commit
(`7945bbd`) and phase 8: the play log table, the ranking (recency and park boosts), `suggest` / `plays` / `play_parks` /
`play_log` / `play_undo`, the lazy panel on `Attendance_park.tpl`, `battlegame-suggest.js`, "We played this" on the game
page, the guide, and README D51 to D60. I read them against the phase 8 plan, the README (authoritative), the build notes
and the phase 7 review. I changed no source file. Probes ran from `/tmp/claude-0/s/724270568015/scratchpad/rev8/` against
`ork_test`, and every probe cleaned up after itself. End state: 0 games, 0 plays, 0 attendance rows, and the scratch
tables `rev8_*` dropped.

## Verdict

No blockers. Two important findings:

- **I1.** The 500-candidate cap keeps the 500 most recently edited games, not the best fits. With a large public
  library, a park's own great-fit game disappears from its own sign-in page (shown by a probe).
- **I2.** The client slot contract (`BglSlots`) differs from the phase 8 and phase 9 plans, and the plan's `addons` list
  is missing. As built, phase 9 additions cannot attach to the panel without a core change.

Everything else I probed holds:

- The headcount counts players correctly from messy rows.
- The headcount query uses the `(date, park_id, …)` index on both InnoDB and MyISAM.
- No player names or ids reach `suggest`.
- `plays` is for officers only.
- The ranking matches an independent reference over 60,000 random cases with 0 differences.
- `play_log` is idempotent and stays correct under 8 parallel processes.
- The panel is XSS-safe with hostile text in every server field.
- The panel costs nothing until it is opened.
- All phase 7 review fixes are verified.

Counts: 0 blocker, 2 important, 6 minor, 9 nit.

## How I verified

- **Suites.**
  - `--filter 'BattleGame|AttendanceParkLazy' tests`: 1,057 tests, 6,114 assertions, OK (6 deprecations).
  - `npm run test:js`: 627/627 pass.
  - `--testsuite unit`: 2,358 tests, 6 errors + 34 failures. This is the same set of non-battle-game classes as the
    phase 7 baseline (PlayerScrollRecipients, ServerHealthStats, SessionCap, ModelEventMergeSeam, AwardOptionGroups,
    AuthorizeClientLabel, AuthorizationWhoAmI, ModelPlayerCache, EventEmbed, AttendanceDates, AbbreviationUnique,
    SurveyResultsPairwiseTableCss, ScrolleryPrintDecision, ScrollExcludedAwards, QualTestScore, AdminDashboardTrendStats).
- **Ranking fuzz** (`rev8/refrank.php`).
  - An independent PHP reference of the plan's tier, team-arithmetic, reeve, time, recency (D56) and boost rules. It
    uses integer stretch margins and a quarter test scaled by 4 to stay integral.
  - 3 seeds × 20,000 cases, each with 1 to 6 random games (per_team / per_role / total, every team structure, roles of
    every mode and `filled_by`, fixed team sizes, uneven_ok, reeves, minutes, recency 0 to 60 days, park and kingdom
    scopes, on_park_field).
  - Result: 0 differences in tier membership, score, `why` chips, note or `unknown_count`; 0 order differences.
  - Tiers covered: about 9.9k great, 17.8k fits, 9.4k stretch, 28.7k hidden and 4.3k unknown per seed.
  - `ceil(15/100*b)` equals the integer margin for every b in 1..2000, so there is no float drift.
- **Candidate window SQL.**
  - The min side never subtracts from a SMALLINT UNSIGNED column (`total_min <= n + slack`), so there is no underflow.
  - Slack is `GREATEST(2, CEIL(x*15/100)) + 1`, at least the PHP margin.
  - With reeves in the count, the max side adds `COALESCE(reeves_min, 0)`, which matches `rank` using `n - reeves`.
  - So every row `rank` could place in a tier is inside the window.
- **Headcount** (`rev8/Sug8ProbeTest.php`).
  - Messy day: one player signed in as Wizard and as Warrior, a visitor whose row carries another kingdom, a player
    with `class_id = 0`, and a `mundane_id = 0` guest row.
  - Result: `signed_in = 3`, `casters = 1`, tallies `Warrior 2, Wizard 1`.
  - The builder's test covers online rows, event rows, other days and other parks.
- **EXPLAIN** on 800,000 synthetic attendance rows, run on an InnoDB copy and a MyISAM copy, with 12 class rows.
  - Both use `ref` on `idx_att_date_park_ym_mundane` (const, const): 67 rows examined, then `eq_ref` on the class
    primary key.
  - Production `ork_attendance` is InnoDB according to `db-migrations/2026-08-21-innodb-merge-tables.sql` (see N4).
    Either engine is served.
- **Privacy.**
  - The `suggest` keys are Status, Error, Park, Count, ParkRules, Fields, ClassHint, ClassTallies, Tiers, UnsetCount,
    Capped, CanLog and Message. No player id appears in the JSON.
  - A signed-out caller gets `CanLog false` and no `csrf`. The controller adds the token only when `uid > 0`.
  - nginx sends `Access-Control-Allow-Origin: *` without credentials, so a cross-site reader only gets the anonymous
    answer.
  - `unknown_count` respects visibility: 3 private no-count games count 0 for a signed-out caller and 3 for their owner.
  - `UnsetCount` and `totals` use the same `searchWhere`.
  - IDOR on park ids: `Attendance/park/<id>` is public and lists personas with a class chart for any park and date
    (`controller.Attendance.php:180-260`, `Attendance_park.tpl:648-650`). The anonymous headcount and class tallies show
    strictly less, so I judge this acceptable.
  - `plays`: a park-mate gets Status 3. Titles of games the officer cannot see are hidden (builder's test).
- **play_log / play_undo.**
  - The authority bar is `HasAuthority(AUTH_PARK, park, AUTH_EDIT)`. That is the same call as `CanAddAttendance`
    (through `AuthorizationGate::check`) and as `attendance_authority_h`.
  - A kingdom officer and an admin may log at a park in their scope. `parksFor` returns `[]` for the kingdom officer
    (D59).
  - Date window: -30 days → 0, -31 days → 1, +1 day → 1.
  - A layout of another game is refused (builder's test).
  - CSRF: `play_log` and `play_undo` are not exempt.
  - Mass assignment: the controller passes only typed scalars and the session uid.
- **Concurrency** (`rev8/Conc8ProbeTest.php`, `worker8.php`).
  - Setup: 8 processes (6 as one officer, 2 as an admin), each logging the same game, park and day 20 times, with an
    undo every fifth call.
  - Results: 0 duplicate rows, 0 PHP errors, 0 deadlocks; 133 answers `Existing`, 26 fresh inserts, 29 undos.
  - One answer was "Could not log this game." (see N8).
- **Panel in headless Chrome** (`rev8/h/h8.js`).
  - Setup: the real `<details>` block extracted from `Attendance_park.tpl` and the real `battlegame-suggest.js` and
    `battlegame.css`, with stubbed endpoints. Every server text field was `<img src=x onerror=…>`: titles, summary line,
    why chips, note, park rule label and source, field names, class tally names and the park name.
  - Closed panel: 0 requests.
  - On open: 1 `suggest` request, 0 `img` elements, and the hostile script never ran.
  - Links: the game links are the server's `index.php?Route=BattleGame/game/<id>`; "See the map" goes to
    `…BattleGame/fit/<id>&field=5`.
  - At 390 px there was no horizontal overflow.
  - "We played this" sent `X-CSRF-Token: tok123`; Undo restored the button.
  - Closing and reopening loaded the script and CSS once.
  - A typed 12 was stored as `{"n":12,"reeves":false}`.
  - 5 focus events within 10 s caused 0 refetches.
  - Screenshot: `rev8/h/shot390.png`.
  - Static check: the attendance template has no other `details` handlers. Its only reload is the quick-add modal
    (`Attendance_park.tpl:887`). The panel defines only the globals `BglSuggest` and `BglSlots`.
- **normalizeSuggest** (`rev8/norm.php`).
  - Arrays where scalars are expected, `"12abc"`, 2001, 0, `7.5`, trailing spaces, unknown rules, `max_players`,
    injection strings in `rules[]` and duplicate props all reduce to safe defaults or whitelisted keys.
  - `field_id` only takes effect when it is one of the park's fields the viewer can see (`parkSiteRules`, `$pick`).

## Phase 7 review fixes (commit `7945bbd`)

- **I1 (early stop): fixed.** I re-ran the phase 7 brute force (`rev7/reffit.js` logic, new driver
  `rev8/reffit8.js`) on f41, f42, f31 and f43 (6,000 cases).
  - The early stop applied in 1,054 cases and was wrong once (a cut case, f41).
  - `early1.json` now returns the brute-force best.
- **M1 (cut miss rate): mitigated as claimed.**
  - The verdict differs from the exhaustive search in 25 of 6,000 cases (0.42%; it was 1.9%).
  - The reported placement has fewer whole elements in 2.0% of cases.
  - D51 records this.
- **M2: fixed.** f41 gives 1,094 placed reports, all with `distances_preserved` true (278 of 1,500 were false before).
- **M3, M4, M5: fixed by code read** (`battlegame-fit.js` adopt / `storeTray` / `loadFields`, `bgm-editor.js` `disarmTray`
  and the pan pass-through). The builder drove them in Chrome. I did not re-drive them.
- **M6: fixed for private fields**, with a test. See N9 for park- and kingdom-visible fields.
- **M7: fixed.**
  - Re-running `rev7/NoteProbeTest.php`: the outsider receives `nogo[0].note = ""`, element notes are absent, and names
    and labels stay.
  - Every path goes through `listForGame`: `controller.BattleGame.php:468`, `:532` and Ajax `layout_list`.
  - `documentTexts` lists notes only on no-go zones and elements, so nothing else carries a note.
- **M8: fixed.** `shareRefusal` (used by `setVisibility` at `class.BattleGame.php:2261` and the share link at `:2323`)
  calls `BattleGameLayout::textsRefusal`. Test `testSharingAPrivateGameChecksItsLayoutText`.
- **D60 (layout belongs to game): fixed.**
  - The `on_park_field` query joins on `l.battlegame_id IN (candidates)` with the field visibility filter.
  - `play_log` requires `layout_id … AND battlegame_id = game` (`class.BattleGamePlay.php:95-100`).
  - Tests exist in both suites.

## Important

### I1. The candidate cap keeps the most recently edited games, not the best fits; a park's own great fit disappears

- `class.BattleGame.php` `suggestCandidates`: `ORDER BY g.updated_at DESC, g.battlegame_id DESC LIMIT 500`, and only
  these rows are ranked.
- The window keeps every game whose range plausibly includes n. Games with an open `total_max` ("8+") match almost
  every n, so on a production library the window easily exceeds 500. Every ORK kingdom shares one public pool.
- Evidence (`Sug8ProbeTest::testCapDropsOldGreatFitAndParkGame`):
  - Setup: one park-shared game for 6 to 10 players with ideal 8, last edited 2025-01-01, plus 510 newer public games
    for 2 to 100 (only "fits" at 8).
  - Result at n = 8 for a park-mate: `Capped: true`, totals `{great: 0, fits: 500}`, and the park's great-fit game is
    absent.
  - After removing the flood it is the only great fit.
  - The "this park's own" boosts (+15 / +8 / +5) never get a chance. Editing any old game reorders what is suggested.
- Fix (`suggestCandidates`): order by a SQL fitness key before recency, so the cap cuts the weakest rows.
  1. `ORDER BY` first on own-scope: `(g.visibility = 'park' AND g.scope_park_id = <park>) DESC`, then
     `(g.visibility = 'kingdom' AND g.scope_kingdom_id = <kingdom>) DESC`. Pass park and kingdom in. The signature
     gains `int $parkId, int $kingdomId`; update the call in `suggest()`.
  2. Then an in-bounds flag: `((g.total_min IS NULL OR g.total_min <= n) AND (g.total_max IS NULL OR g.total_max >= n)) DESC`.
  3. Then an ideal-contains-n flag for `count_basis = 'total'`:
     `(g.players_ideal_min IS NOT NULL OR g.players_ideal_max IS NOT NULL) AND COALESCE(g.players_ideal_min, 0) <= n AND COALESCE(g.players_ideal_max, 65535) >= n`.
  4. Then `g.updated_at DESC, g.battlegame_id DESC`.
  - Optionally add a second bounded query for games with a play at this park in the last 42 days, so they always reach
    the recency rule.
- Add an integration test that copies the probe: 510 newer wide public games plus one older park-shared game with
  ideal 8; at n = 8 the park game is in `great`.
- Change the "capped" hint in `battlegame-suggest.js:362` to "the best matches of many".

### I2. The slot contract differs from both plans, there is no `addons` list, and a pre-existing `window.BglSlots` is ignored

- Plan Task 5 (and phase 9 Task 0, lines 69, 94 and 96) define `BglSlots.render(name, ctx, el)` with these contexts:
  - `suggest_filters {park_id, date, state}`
  - `suggest_row_actions {game, park_id, date, n}`
  - `suggest_row_notes {game, class_tallies}`
  - `play_logged {play_id, game}`
- They also define an `addons: [{name, src}]` list in the `suggest` response, which the panel loads.
- Built (`battlegame-suggest.js:91-99`, 250, 273, 283, 306):
  - The signature is `render(name, host, ctx)`, and callbacks get `fn(host, ctx)`.
  - The contexts are `{state, data}`, `{row, tier, data}` and `{row, playId}`.
  - There is no `park_id`, `date` or `n` at the top level.
  - There is no `addons` key and no loader. A grep for `addons` / `BglAddons` finds nothing.
- The panel renders from its closure-local `BglSlots` and only assigns `window.BglSlots` when it is unset (line 99). If
  `battlegame-x-slots.js` (phase 9) or any add-on defines `window.BglSlots` first, registrations never reach the panel.
- None of this is in D53 to D60.
- Effect: CA-03 (Surprise me), CA-05 (Add to plan), CA-07 (feedback taps after a play) and CA-09 (kit pre-ticks) cannot
  attach to the panel without changing core, which phase 9's one-way rule forbids for an addition's sake.
- Fix (`battlegame-suggest.js`, `class.BattleGame.php::suggest`, controller):
  1. `var BglSlots = root.BglSlots || { … }; root.BglSlots = BglSlots;` so there is one shared registry.
  2. Pick one argument order and record it as a README D row. Keeping `render(name, host, ctx)` is fine if phase 9's
     Task 0 text is corrected in the same commit.
  3. Pass the planned context keys as well: `suggest_filters {park_id, date, n: count.used, state, data}`,
     `suggest_row_actions {game: row, park_id, date, n, tier, data}`, `suggest_row_notes {game: row, class_tallies, tier}`,
     `play_logged {play_id, game: row, park_id, date}`.
  4. Add `'Addons' => []` to `suggest()`'s payload now, as the seam phase 9 fills from `BattleGameFeatures::clientAddons('suggest')`.
     In `fetchNow`, load each `{src}` once with a `<script>` tag (deduplicated by src), then re-render.
  5. Extend `tests/js/battlegame-suggest.test.js`: a registration on a pre-existing `window.BglSlots` renders in the
     panel, and the context keys are present.

## Minor

### M1. `headcountSql`, `headcount` and `classTallies` are public and splice an unchecked date into SQL

- `class.BattleGame.php` `headcountSql()` concatenates `$date` raw. `headcount()` and `classTallies()` also take a raw
  `string $date`.
- Today's only caller validates first (`normalizeSuggest` → `BattleGamePlay::validDate`). But these are public and
  phase 9 additions (CA-03, CA-05 `plan_fill`) will call them.
- Probe: `headcountSql(1, "2026-01-01' OR '1'='1")` gives `… a.date = '2026-01-01' OR '1'='1' AND …`.
- Fix:
  - In all three methods, `$date = BattleGamePlay::validDate($date)`. On null, return `['signed_in' => 0, 'casters' => 0]`
    or `[]`. `headcountSql` throws `InvalidArgumentException`.
  - Add a unit test with the injection string.

### M2. The game page logs with the browser's date while the server judges with Chicago time; network errors leave the button disabled

- `battlegame-view.js` (phase 8 block) sets the date picker's value and `max` to the browser's local today.
- `BattleGamePlay::log` compares against `date('Y-m-d')` in `America/Chicago` (`config.*.php:3`).
- East of Chicago, between local midnight and Chicago midnight, the default date is refused: "A game can't be logged
  for a day that has not happened yet."
- `post('play_log')` has no `.catch`, so a failed fetch leaves "Log it" disabled.
- Fix:
  - Put the server's today in the game page config (`BglConfig.today = date('Y-m-d')` in `controller.BattleGame.php`
    for the game page). Use it for `value` and `max`, and set `min` to today minus 30 days.
  - Add `.catch(function () { go.disabled = false; msg.textContent = 'Could not log it. Try again.'; })`.

### M3. Plan items changed without a D row, and the e2e is weaker than the plan

Each of these differs from the plan and has no README row:

- The summary is "Battle games for today's turnout" with no count. The plan says "Battle games for today (N signed
  in)", and `data-listed` is emitted but never read.
- Only `n` and `reeves` are stored in `localStorage`. The plan stores the filters and `rulesTouched`, so a user's
  untick of a default-on rule survives a reload. The plan's JS test for that was not written.
- The empty state has no "Browse the library" link with `players=n` (`battlegame-suggest.js:363`).
- The "Doesn't say (N)" link is `BattleGame/index&include_unset=1` (line 354). That is the plain library, not "those
  games".

`tests/e2e/battle-game-suggest.spec.ts` does not do the plan's scenario: a 2-to-10 game listed and a 20+ game absent at
2 signed in, then still absent at 12 with the 2-to-10 game moving to "A stretch". It has not been run (no docker stack).

Fix: either implement each item or add one D row per deviation. Show the count in the summary by filling a
`<span class="bgl-suggest-n">` from `data-listed`, updated to `count.signed_in` after the first answer. Add the plan's
tier assertions to the e2e spec. Run it where the stack exists before release.

### M4. The guide says only officers can read the play log, but recency chips reveal it to anyone

- `docs/battle-game-library-guide.md` ("We played this"): "Only those officers can read the log".
- But `suggest` (CSRF-exempt, no login) tags each visible game "Played here today", "Played here last week" and so on
  for any park, and the game page shows "Played N times at parks" to every viewer.
- That matches the plan's intent (chips are part of the ranking), so this is a wording and decision issue, not a leak
  of hidden games. `lastPlayedDays` only runs on candidates the viewer can see.
- Fix: reword the guide ("the full log, with dates, counts and who logged, is for officers; anyone can see that a game
  was played here recently") and add a README D row. If the product owner wants the chips officer-only, gate
  `last_played_days` on `CanLog` in `suggest()` and keep ranking unaffected.

### M5. Opening the panel brings the library's print styles onto the attendance page

- `battlegame.css:193-205` (`@media print`) hides `#newmenu` and the site banners, forces `body` to black on white with
  `!important`, and removes underlines from every `a`.
- Once the panel has been opened, printing the sign-in sheet uses these rules. I read the CSS; I did not print.
- Fix: scope the print block to library pages. Prefix with `body.bgl-page` (add that class in the BattleGame templates),
  or move the print rules to a `battlegame-print.css` that only library templates load.

### M6. "See the map" opens the adopt tool, needs sign-in, and loses the field on the login redirect

- `battlegame-suggest.js:275-279` links `BattleGame/fit/<id>&field=<park field>`. That is the "Use at my field" adopt
  and check page, which calls `require_login('BattleGame/fit/' . $id …)` (`controller.BattleGame.php:522`) and drops
  `field`.
- The link is shown to signed-out viewers too.
- Fix:
  - Label it "Check it on our field".
  - Show it only when `data.csrf` is set (signed in).
  - Include `&field=` in the `require_login` return route at `controller.BattleGame.php:522`.

## Nits

- **N1.** `BattleGamePlay::undo` does not re-check `mayLogAt` or read-only. The probe showed an officer who lost
  authority (0), and a suspended officer (0), can still undo their own same-day play. Add `if (!empty($this->game()->viewer($uid)['read_only'])) return denied`.
- **N2.** A `multi_team` / `many_small_teams` game whose team count comes from its team rows (no `team_count_min` /
  `team_count_max`) gets no team arithmetic. Its per-team ideal is also ignored (`idealRange` calls `deriveTotals` with
  `[]` teams), so ranking falls back to the middle half. Select a team-row count for the candidates and pass it as
  `team_count_min` when both are null.
- **N3.** Class tallies count a player under each class they signed in as, so the sum can exceed `signed_in` (probe:
  Warrior 2 + Wizard 1 for 2 classed players). A player is a "caster" if any of their rows is a caster class. That is
  fine for a hint; say so in the `classTallies` docblock.
- **N4.** The build notes and plan risk say production `ork_attendance` is MyISAM. `db-migrations/2026-08-21-innodb-merge-tables.sql`
  says it was converted to InnoDB years ago (`ork.sql` is an old MyISAM dump). The EXPLAIN is a ref lookup on both.
  Correct the note.
- **N5.** Wording:
  - "Logged for today." shows even when the attendance page is on a past date (`battlegame-suggest.js:300`). Use "Logged
    for <date>".
  - "Shared in your kingdom" reads oddly for a visitor. Use "Shared in this kingdom".
  - The guide says the game page has "the same thing" as the panel, but it has no Undo.
- **N6.** `play_parks` runs on every game page view by a signed-in user (`battlegame-view.js`). That is one
  `HasAuthority` per authorization row. Defer it to a click on a "We played this…" button.
- **N7.** `AttendanceParkLazyPanelTest` checks the `<?= … ?>` tags inside the block only. A future PHP call outside the
  block (for example in the `if` that wraps it, `Attendance_park.tpl:583`) would not be caught. Assert that the wrapper
  line is exactly the `BGL_ENABLED` guard.
- **N8.** Under a concurrent `log` and `undo` by the same logger, `log` can answer "Could not log this game." The insert
  hits the unique key, the other process deletes the row, and the re-select finds nothing. This happened once in 160
  calls. Retry the insert once when the re-select is empty.
- **N9.** Phase 7 M6 covers `private` fields only. A layout adopted onto a `park`- or `kingdom`-visible field keeps the
  field's name, which becomes public if the game is public. Accept and record it, or extend the rule to any field less
  visible than the game.

## Known gaps triage (build notes)

- **Fix before ship:**
  - I1 and I2.
  - M1 (cheap hardening before phase 9 adds callers).
  - Running the three Playwright specs (phases 6 to 8) on the docker stack.
  - Checking `CASTER_CLASS_NAMES` against the real `ork_class` names.
  - Applying `2026-12-15c-battle-game-plays.sql` on the docker DBs (the `uca1400` collation needs MariaDB 10.10+; it
    matches the earlier battle game migrations).
- **Acceptable (defer):**
  - The favourites / recently-played library list: the plan does not require it; the log already feeds ranking and the
    play count.
  - The kingdom officer park picker on the game page (D59): the attendance page button works for them, as the probe
    confirms (`mayLogAt` true for the kingdom officer and the admin).
  - The panel is shown when the viewer can see no games: it is cheap and says there is nothing.
  - No UI reads `plays` yet: the endpoint exists for officers.
- **Headcount race:** covered by Refresh and the focus re-read.

## What phases 9 and 10 must adapt to

- **Slots (I2).** Use the slot API as fixed by I2 (or as recorded in its D row). Phase 9 Task 0's `battlegame-x-slots.js`
  must not create a second registry. Fill `Addons` in `suggest()` from `BattleGameFeatures::clientAddons('suggest')`
  rather than editing the panel again.
- **Wire names.** The core play-log wire is `play_log {id, park_id, date, count?, layout_id?, slug?}` and
  `play_undo {play_id}`. It is not the plan's `game_id` / `played_on` / `player_count`. This matters for CA-04 "Log this
  play" and CA-07.
- **CA-07 feedback.**
  - The game page fires no `play_logged` slot. Its "Log it" handler needs a client slot call (a core change to do in
    Task 0), or CA-07 attaches through the server slot `game_view_stats` only.
  - `play_undo` hard-deletes, so feedback rows become orphans as the plan expects. Join on `ork_battlegame_play` in
    `summary`.
  - `log` returns `Existing: true` on a repeat, so feedback taps should key on `play_id`.
- **CA-03 Surprise me and CA-05 `plan_fill`.**
  - Call `BattleGame::suggest($viewer, BattleGame::normalizeSuggest($req))`. It returns at most `page_size` (25) cards
    per tier, after the cap fixed in I1.
  - Weighted picks need `tier` and `last_played` on each row; both are present.
  - Do not call `headcountSql` with an unvalidated date (M1).
- **CA-09 kit.** The panel's prop filter is `props[]` in `buildRequest`. Pre-ticking from the kit should set
  `state.props` through the `suggest_filters` slot context (`state` is passed) and then call the panel's refresh, which
  `init` returns as `refresh`.
- **CA-01 / CA-10.** Use `listForGame`, which now strips notes when `can_view` is false (M7 fix verified). Never use
  `editorContext`.
- **Phase 10.** CA-15 (lineage) and CA-17 (history) are not affected by the play log. Any statistic built on plays
  (CA-07 aggregates, a future "most played") must respect M4's decision about who may see play dates.

## Environment and stray files

- The DB was up on 19307. I ran `OPTIMIZE TABLE` on `ork_battlegame` and `ork_battlegame_field`.
- Repo `git status` is clean apart from this file.
- `ork_test` was left clean: 0 games, 0 plays, 0 attendance rows, and the `rev8_*` scratch tables dropped.
- Stray files outside the repo still exist (not deleted): `/commit.sh`, `/map`, `/phpcache`.
- Probe files are in `/tmp/claude-0/s/724270568015/scratchpad/rev8/`: `refrank.php`, `reffit8.js`, `Sug8ProbeTest.php`,
  `Conc8ProbeTest.php`, `worker8.php`, `norm.php`, `hc.sql`, and `h/` (`h8.js`, `page.html`, `shot390.png`).
