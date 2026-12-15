# Battle game library, phase 7: review findings

Reviewer: Opus. Scope: commits `b692f34^..78487f1` on `feature/battle-game-library`: the phase 6 review-fix commit
(`b692f34`) and phase 7 (rigid placement `place` / `footprintBox`, `fitCheck` / `fitCheckSteps` / `runFitCheck`,
`BattleGameLayout::adopt`, `BattleGame::copy` options, the `BattleGame/fit` page, the editor "To place" tray, the guide),
plus the build notes and README D44 to D50. I read them against the phase 7 plan, the README (authoritative), the build
notes and the phase 6 review. I changed no source file. Probes ran from the session scratchpad
(`/tmp/claude-0/s/724270568015/scratchpad/rev7/`) against `ork_test`. Every probe cleaned up after itself (end state: 0
games, layouts, fields and field versions, no triggers).

## Verdict

No blockers. One important finding:

- **I1.** The fit search stops early on the as-drawn placement once every marker and structure cell is usable, without
  checking stage 2. Zones (and walls whose stage 1 cells look fine) can still fail there, so the report says "Fits with
  changes" while another turn or offset fits everything. An independent brute-force reference found this in about 0.9% of
  random cases (60 of 6,360), and in 57 of them the verdict changed. The plan says to stop only when the placement
  "passes stage 2 fully".

Everything else I probed holds (details under "How I verified"):

- `fitCheck` matches its own documented algorithm exactly (0 differences in 6,360 random cases, grids up to 120 wide,
  multi-word rows).
- `place` is an exact rigid motion in PHP and JS (0 differences in 7,939 placed docs against an independent
  continuous-geometry model, 0 PHP/JS differences in 12,000 cases).
- The adopt pipeline stores exactly the valid elements: 4,843 real adopts, 0 refusals, 0 mismatches.
- Permissions: all not-found answers are identical. Rollback works for both the copy and the layout insert.
- Concurrency: 0 deadlocks and 0 invariant violations under 8 parallel processes.
- The phase 6 fixes hold.

Counts: 0 blocker, 1 important, 8 minor, 9 nit.

## How I verified

- **Suites.**
  - `--filter BattleGame tests`: 1,020 tests, 5,921 assertions, OK (6 pre-existing deprecations).
  - `npm run test:js`: 616/616 pass.
  - `--testsuite unit`: 2,347 tests, 6 errors + 34 failures, none in a battle game class (the same set as the phase 6
    baseline: PlayerScrollRecipients, ServerHealthStats, SessionCap, ModelEventMergeSeam, AwardOptionGroups,
    AuthorizeClientLabel, AuthorizationWhoAmI, ModelPlayerCache, EventEmbed, AttendanceDates, AbbreviationUnique,
    SurveyResultsPairwiseTableCss, ScrolleryPrintDecision, ScrollExcludedAwards, QualTestScore,
    AdminDashboardTrendStats).
- **`place` parity and correctness.**
  - The generator (`rev7/gen7.js`) makes clean layouts on free grids with every shape kind. It favours lines on the grid
    edges (x = 0, x = w, y = 0, y = h), labels at the ±10 margin, leaders, rings at the edge cells and measures on the
    grid lines. It pairs each layout with a random target and a random `{rot, mirror, dx, dy}`.
  - PHP `BattleGameMap::place` against JS `BgmCore.place` (doc, dropped, box, footprint box): 15,000 cases, 0 differences
    (7,939 placed, the rest `null` because the box leaves the grid; 1,810 with dropped labels or annotations).
  - Independent model (`rev7/refplace.js`): each coordinate is mapped by a continuous motion about the footprint box
    centre (mirror, then clockwise turns, then translate). Cells map by centre, corners directly, and offsets as vectors.
    Over the 7,939 placed docs there were 0 differences on points, rect normalisation, cell runs, line and polygon
    corners, label `at`, `leader.to`, `offset`, `rot`, ring keep/drop, measure keep/drop and the dropped list. No corner
    left the grid.
- **Phase 6 I2 (transform off the grid).**
  - Layouts on free grids with a playable sub-box and zones outside it (`rev7/gen6z.js`): 21,006 transform cases
    (mirror_x, mirror_y, rot180). PHP and JS gave 0 differences, including 14,483 `null` refusals and the re-validation
    errors.
  - The phase 6 wild/mild fuzz harness: 20,000 more docs, 0 differences.
  - The editor flashes `transform_off_grid` on `null` (`bgm-editor.js:905-906`).
- **Fit check against a brute force** (`rev7/reffit.js`).
  - The reference is independent. It tries all 8 orientations and every offset with the turned box inside the target
    grid. It places shapes with its own continuous motion and checks containment on its own cell sets (the library
    `containmentProblem` only for structure lines and polygons, verified in phase 6). It ranks by (inside, cells,
    distance, orientation, dy, dx).
  - It also emulates the documented best-64 cut and the early stop, so every difference falls into one of three groups:
    "fitCheck deviates from its own algorithm" (bug), "documented cut", or "early stop".
  - Results over 6,360 random cases (1,500 × 4 seeds at ≤ 24 cells, 300 at ≤ 64, 60 at ≤ 110; 180 targets wider than
    32 and 22 wider than 64, so multi-word rows and the `wo + k >= tw` guard are exercised):
    - **0 bugs.** Bit-row shifting, `popcount32` on the signed AND, the offset range, ranking and tie breaks all match
      exactly.
    - Early stop: 60 divergences, 57 with a changed verdict (I1).
    - Cut: 266 divergences, 66 with a changed verdict (M1).
  - The nearest no-go lookup named a zone on all 550 `in_nogo` misfits checked.
  - I also confirmed that no accepted element touches no-go (the builder's property test passes too).
- **Performance (node, `rev7/bench.js`; synchronous totals and the longest single generator step).**

  | Case | Total | Longest step | Steps |
  |---|---|---|---|
  | 1 × 1 footprint on 120 × 120 (no early stop: only the last cell usable) | 32 ms | 3 ms | 113 |
  | 400 point markers (30 × 27) on a 120 × 120 no-go checkerboard | 369 ms | 15 ms | 97 |
  | 400 mixed elements (100 big zones, 100 walls, 200 rect markers; 100 × 100 footprint) | 318 ms | 18 ms | 73 |
  | 400 polygon zones | 62 ms | 35 ms (the final step) | 3 |

  - In headless Chrome (fit page, 400 markers, 120 × 120 target): 904 ms wall time, one 59 ms long task (the report and
    preview render, see N5). Cancel mid-run printed "Check cancelled".
- **Adopt pipeline fuzz** (`rev7/AdoptFuzzProbeTest.php`).
  - The owner adopts their own generic layout onto a field whose version doc is replaced per case with the random
    target, with a random transform and every third case a tray id: 4,843 successful adopts and 3,724 `null` placements.
    There were 0 refusals and 0 mismatches.
  - The stored element ids equal "`place`, minus tray, minus every element failing containment". `Dropped` equals the
    place drops plus the containment drops. The stored doc re-validates clean against the target, and no stored element
    fails containment.
- **Permissions and leaks** (`rev7/Perm7ProbeTest.php`).
  - These 11 cases all answer the byte-identical `{"Status":1,"Error":"Not found."}`: missing, private, deleted and
    removed game; a layout of another game; a missing layout; a missing field; another player's private field; my own
    deleted field; a private game with a malformed transform; a private game with a wrong slug. Nothing was copied.
  - Another player's public field is accepted (the plan's `canViewField` rule).
  - The share slug is honoured.
  - Signed out gets Status 3.
  - Forged inputs:
    - Refused with "That placement is not valid.": float `dx`, string `rot`, int `mirror`, rot 360, a missing `dy`.
    - Refused with "That placement does not fit on the field.": a huge or negative `dx`.
    - Ignored: extra `grid` / `base` keys in the transform (the stored base is the caller's field and current version),
      and non-string tray and ack entries.
  - The held game gives Status 3 (D23, the builder's test).
  - Acks are never carried (the builder's test).
- **Rollback.**
  - A `BEFORE INSERT` trigger on `battlegame_layout` fails the adopt after the copy. Afterwards the counts of games,
    teams, credits and activity rows, the source's `copy_count` and the layout count were all unchanged. The next adopt
    on the same connection succeeded, so no transaction was left open.
  - A trigger on `battlegame_team` fails the copy mid-way: no game is left.
- **Concurrency** (`rev7/Conc7ProbeTest.php`, `rev7/worker7.php`, 8 real PHP processes for 10 s, 2 runs):
  - Workers: 2 × owner adopting their own game onto a public L-shaped field (and deleting), 2 × outsiders adopting by
    copy onto the same field, one field `saveDoc` alternating two drawings with different no-go areas, one `setRules`
    toggler, one source `layout_save`, one game `update` toggling siege.
  - Results: 0 deadlocks, 0 "Could not ..." errors, 0 exceptions. About 170 adopts per owner worker and 25 per copier
    succeeded. 81 to 85 field versions were made, which shows pinned versions are kept. Every one of the 52 layouts
    pinned to the field re-validates against its pinned version (0 violations), so a field save never rewrote a pinned
    version under an adopt (phase 6 M1).
  - The plain 6-layout cap held under the race.
- **CSRF.** `layout_adopt` is not in `CSRF_EXEMPT` (`controller.BattleGameAjax.php:18`); the unit pin lists it. A
  missing token gets status 3 with `csrf: true`, and the page then shows the orkAlert "Session expired" with Reload
  (driven).
- **I1 (phase 6) leak re-run** (probe and the builder's test). An outsider copies a public game whose layout sits on a
  private field with a note "gate code 4321" and an "other" rule "secret lot B". None of the field name, note or rule
  text appears in `editorContext`, `layout_save`, both `layout_ack` answers, `layout_list`, `previewRebase`, `rename`,
  the game `update` answer after a suitability change, or an adopt of the copy's layout.
- **Fit page UI** (headless Chrome, real `bgm-core` / `bgm-render` / `battlegame-fit.js`, stubbed endpoints;
  `rev7/h7.js`, screenshots in `rev7/shots/`):
  - No fields: "You have no field bases to check against yet" with a "Draw a field" link to `BattleGame/fieldedit/new`
    (a real route).
  - A failed `field_get`: its error is shown and no Adopt button appears.
  - Stale runs: switching from a slow 120 × 120 run to a small field mid-run paints only the small field's report.
    Delaying field A's `field_get` by 1.5 s and picking B meanwhile paints only B.
  - Double-clicking Adopt sends one `layout_adopt` and navigates to `BattleGame/layout/88`.
  - A lost CSRF token re-enables the buttons and shows the Reload alert.
  - With a share slug, `slug` is posted and Cancel goes to `BattleGame/s/<slug>`.
  - With `sessionStorage` throwing, adopt still navigates.
  - Hostile names (`<img onerror>` in game, team, objective, zone, field, owner label, layout, no-go zone and terrain
    names): rendered as text, no `img` element, no script ran.
  - At 390 px, light and dark, nothing is wider than the viewport.
- **Editor tray** (the builder's editor harness with my script `rev7/tray1.js`): placing on a no-go spot is refused and
  the item stays. "Discard the rest" empties the tray and clears the armed state. Escape and palette choices do not
  disarm (M4).
- **Phase 6 UI fixes:**
  - Game page tap-for-details: the popover shows name, type, team and number, and a note with `<b>` as escaped text. A
    tap on empty map hides it.
  - Rebase Review: draws the new base (v3 with "New pond") by default, toggles to the current one, counts "8 squares are
    now no-go, 9 squares are no longer playable", and outlines the erroring element in red on the new version only.

## Important

### I1. The early stop ignores stage 2 and gives the wrong verdict

- `orkui/template/default/script/battlegame-map/bgm-core.js:1291`: `if (n === fmsCount && cand.dist === 0 && pl.oi ===
  0) { stop = true; break; }` stops stage 1 at the as-drawn placement as soon as every marker and structure cell is on
  usable ground.
- Stage 2 then only sees the candidates of orientation 0 scanned so far. Zones are not in `F_ms` (`bgm-core.js:1238`),
  so a zone over target no-go does not prevent the stop. A wall's containment (D40 edge rules) can also differ from its
  stage 1 cells.
- The plan (Task 2, "Fit check" step 4) says: "Stop early when a placement has `cellsIn = |F_ms|` **and passes stage 2
  fully**".
- Evidence: brute force over 6,360 random cases found 60 early-stop divergences, 57 of them with a different verdict
  (almost always "fits_with_changes" where "fits" exists). Reproducer `rev7/early1.json`:
  - A 15 × 15 target; a layout with a `game_zone` polygon `[[7,3],[14,7],[11,6]]` and 4 point markers.
  - `fitCheck` returns `fits_with_changes`, transform rot 0 at (0, 0), misfit z1 `in_nogo` ("NoGo1").
  - Rot 180 + mirror at (0, 0) places all 5 elements inside (`containmentProblem` null for each).
- Related: `fmsCount` (`bgm-core.js:1244`) counts requirement cells outside the footprint box (the outer side of a wall
  or boundary segment that lies on the box edge). `shiftedRows` input drops those cells (`bgm-core.js:1258`), so `n` can
  never reach `fmsCount` and the early stop silently never fires for such layouts. Harmless after the fix below, but the
  two counts should agree.
- Fix (JS only):
  1. When the stop condition holds, run the stage 2 evaluation (the body of the loop at `bgm-core.js:1305-1318`, moved
     into a helper `scoreCandidate(cd)`) on that candidate. Set `stop = true` only if `inside === total`; otherwise
     keep searching.
  2. Compute `fmsCount` as the number of cells pushed into `cells` for orientation 0 (the in-box cells), not
     `msCells.length`.
  3. Add a fixture `tests/fixtures/battlegame-maps/fit-early-stop-zone.json` built from `rev7/early1.json`, with
     `expect: {verdict: 'fits', inside: 5}`, run by the fixture loop. Update the `NAMES` list assertion in
     `tests/js/bgm-core.fit.test.js:33`.

## Minor

### M1. The best-64 cut misses better placements in about 4% of random cases

- `bgm-core.js:1265-1299`: stage 1 ranks by cells of markers and structures only and keeps 64.
- Evidence (same brute force): 266 of 6,360 cases have a placement with more whole elements inside than the reported
  one; in 66 the verdict changes. Misfits in those cases: markers outside playable (about 60%), structures (about 30%),
  zones in no-go (about 10%). 26 of the 266 have no zones at all, so rect markers and walls whose cells mostly land are
  the main cause.
- The plan accepts this risk, but the rate is higher than "rare". Two cheap mitigations, both inside the existing
  bitset pass:
  1. Keep the best `fit_keep / 8` per orientation as well as the best `fit_keep` overall, and score the union in stage
     2 (at most 128 exact placements).
  2. Add a second bitset per orientation for zone cells and subtract `popcount(zoneRow & X)` (no-go) from the stage 1
     score, so zones over no-go stop looking free.
- Re-run `rev7/reffit.js` (it prints the cut and early counts) on `rev7/f41.jsonl` and `rev7/f42.jsonl` before and
  after. Add one `fit-*` fixture from a cut case.

### M2. `distances_preserved` is false for layouts with rect markers, and terrain checks one cell

- `bgm-core.js:1368-1377` compares the squared distances between `shape.x, shape.y` of markers. For a `rect` marker
  (base, capture point, objective) that is the top-left corner, which moves differently under a turn or mirror.
  `bgm-core.js:1358` likewise checks terrain only under a rect marker's top-left cell.
- Evidence: in 1,500 random cases, 278 placed reports had `distances_preserved: false`. All 278 contain a rect marker.
  The page then silently drops "Distances between items are unchanged" (`battlegame-fit.js:355`).
- Fix: compare shape centres: `cx = x + (w || 1) / 2`, `cy = y + (h || 1) / 2` (multiply by 2 to stay integral). For
  terrain, rasterize the placed shape (`rasterizeArea` for rect, one cell for point) and report when any cell intersects
  the terrain set. Add a fit test with a rect capture point and rot 90 asserting `distances_preserved === true`.

### M3. What the server drops at adopt is lost silently

- `battlegame-fit.js:432-442`: the response `dropped` list is ignored. `storeTray` (`battlegame-fit.js:452-471`) puts
  only the client's misfits in the tray.
- When the server drops more (the field was saved between the check and Adopt, a known gap; or any PHP/JS containment
  difference), those elements are neither stored nor in the tray, and the user is not told. Labels and annotations that
  `place` dropped (`rep.dropped`) are never mentioned on the page either.
- Fix:
  - In `adopt()`, build the tray from `tray ∪ (r.dropped ∩ element ids of rep.doc)`.
  - When `r.dropped` contains ids that are not in the tray and not element ids (labels or annotations), add a line in
    the editor flash ("N labels did not fit and were left out"). Pass it through the tray payload as
    `{v: 1, items, notes: [...]}` and show it in `readTray`.
  - Add the count of `rep.dropped` to the report ("2 labels fall outside the map and are left out").

### M4. An armed tray item keeps swallowing map clicks

- `bgm-editor.js:544-551`: the capture-phase `pointerdown` places the armed tray item on every press on the map.
  Nothing disarms it except clicking the same tray item again or a successful placement. Escape (`bgm-editor.js:1261`)
  only cancels the tool.
- Evidence (Chrome):
  - I armed "Red team start" and clicked the no-go Parking lot: "Not placed ... Try another spot", still armed.
  - I pressed Escape: still armed.
  - I chose "Reeve" in the palette and clicked the map: the tray item was placed and the reeve was not.
- Fix: set `S.trayArmed = null; renderTray();` in the Escape branch at `bgm-editor.js:1261` (before the tool cancel), in
  the palette arm handler, and whenever a tool button is chosen. While armed, let the pan gesture through: return early
  from the capture handler when `S.spaceDown` or `e.button !== 0`.

### M5. The field picker misses "the rest" of the viewer's fields

- Plan Task 4 step 2 says: `field_list` with `scope = all`, the park's fields first, then mine, then the rest.
  `battlegame-fit.js:255-266` loads only `park` and `mine`.
- The `?field=` preselect (`battlegame-fit.js:271-275`) only matches those two lists. A link from elsewhere, such as the
  phase 8 panel of another park or a public club field, selects nothing and says nothing.
- Fix: add a third group `add('Other fields you can see', 'all')`. When `preselect.field_id` is not in any list,
  `post('field_get', {id})` and, on success, add it as a one-row group "Linked field" and select it. If the plan's order
  is dropped on purpose instead, record it as a README D row.

### M6. The automatic layout name leaks a private field's name once the game is shared

- `class.BattleGameLayout.php:388` names the adopted layout after the target field. `listForGame` returns layout names
  to every viewer, while `base.name` is hidden from those who cannot view the field (phase 6 I1).
- When the adopter later shares the copy, or adopted onto their own shared game, the private field's name (often a
  street or backyard) is public through the layout name. The same happens when a public field is made private later.
- Fix: name the layout "At my field" (or "Layout <n>") when the field's visibility is `private`, and the field name
  otherwise. Say in the guide that the layout can be renamed. Add an adopt test: private target field, own public game,
  and the layout name does not contain the field name.

### M7. The pinned base drawing of a field the viewer cannot see ships its notes

- `class.BattleGameLayout.php:76-84` (`listForGame`) returns the full version doc as `base.doc` whatever `can_view` is.
  It reaches `layout_list`, the game page and now the fit page `BglConfig.layouts[].base.doc`.
- Evidence (probe `rev7/NoteProbeTest.php`): an outsider, viewing a public game whose layout sits on a private field,
  receives `nogo[0].note = "Cars. Stay out."`, the no-go and feature names, and all label texts, with
  `can_view: false` and no `name`.
- Phase 6 chose "the pinned drawing renders for every viewer", so names and labels that are drawn are by design.
  `note` fields are never drawn, though, and the phase 9 CA-10 rule ("never the base's ... notes unless the viewer can
  view the base") assumes they are not sent.
- Fix: in `listForGame`, when `!$can`, strip `note` from every `nogo[]` entry and every element of every layer (keep
  ids, names, shapes and labels). Add a test next to `testACopiedLayoutOnAPrivateFieldHidesTheFieldNameAndRuleTexts`.
  If the product owner wants names and labels hidden too, that is a larger render change: record the decision as a D
  row either way.

### M8. Sharing a game does not run the profanity check over its layout text (phase 6 M3 gap)

- The build notes list it as a known gap: layout names, labels, element names and notes are checked on save, rename
  and adopt of a shared game. Raising a private game (with profane layout text) to shared bypasses the check. Adopted
  copies start private, so phase 7 makes this path more common.
- Fix before ship: in `BattleGame::setVisibility` (and wherever a share link is turned on), when the game goes from
  private to shared, run `BattleGameLayout::profanityRefusal` over each layout's name and stored doc. Expose a
  `textsRefusal(int $gameId): ?array` helper on `BattleGameLayout` and refuse the visibility change with the same
  message. Add a test.

## Nits

- **N1.** `needs` / `have` are grid sizes (D47), so a field with a 14 × 10 grid and a 12 × 8 playable area reads
  "your field is 70 x 50 ft" (driven). Say "your field's map is ..." or report the playable box. `needs` is the as-drawn
  box, not "smallest orientation first" as the plan says (`bgm-core.js:1328`, 1389).
- **N2.** The label margin is hard-coded `±10` in `place` (`class.BattleGameMap.php:1740,1749`, `bgm-core.js:1098`).
  Use `BattleGameCatalog::LIMITS['label_margin']` / `cat().limits.label_margin`.
- **N3.** `bgm-core.js:1289`: `kept.length < keep * 2` is always true after each trim, so `better(cand,
  kept[keep - 1])` never runs and every candidate is pushed and batch-sorted. It is correct and cheap (32 ms for a
  1 × 1 footprint on 120 × 120), but either guard on `kept.length < keep` with a sorted invariant or drop the dead
  clause.
- **N4.** `bgm-core.js:1388`: `report.skipped.length === orients.length` cannot be true once `best` exists. That branch
  is dead; the all-skipped case is handled at 1322-1330.
- **N5.** A single generator step can exceed the 12 ms slice: about 35 ms for the final step with 400 polygon zones in
  node. In Chrome the 400-marker run had one 59 ms long task, the report and preview render. Optionally split terrain
  and warnings into their own `yield`, and render the preview SVG in a `requestAnimationFrame` after the verdict line.
- **N6.** `battlegame-fit.js:239` uses `row.grid.w * 5`; use `Core.catalog().cell_ft`.
- **N7.** The build notes say adopt locks "game, then layout rows, then the version row". `adopt` locks no layout row:
  the source layout is read unlocked before the transaction (`class.BattleGameLayout.php:298`), which is fine. Fix the
  sentence.
- **N8.** `alertOr` (`battlegame-fit.js:36-38`) does nothing when `orkAlert` is missing. Real pages have it, but a
  `console.error` fallback would help debugging.
- **N9.** The rebase Review error list shows raw codes ("(outside_playable layers[2].elements[2].shape)"). Phase 6
  behaviour, still visible.

## Phase 6 fixes (commit `b692f34`)

- **I1:** verified by probe (all response paths, listed above) and by the builder's test. Fixed.
- **I2:** verified by 41,000 PHP/JS cases (0 differences, `null` on off-grid) and the shared fixture. Fixed.
- **M1:** verified by the 8-process race (52 pinned layouts all valid, 81 to 85 versions created) and the builder's
  deterministic test. Fixed.
- **M2:** `BattleGame::update` aborts on a `null` from `onGameSuitabilityChanged` (`class.BattleGame.php:1419-1421`); a
  trigger test exists and passes. Fixed.
- **M3:** save, rename and adopt are checked (test passes). The share path is still open (M8 above).
- **M4, M5:** the tests and the fixture exist and pass in both suites. Fixed.
- **N1 to N7:** code read; N5 and N6 seen on the game page. N8 and N9 skipped with reasons (acceptable).
- **Tap for details** and **rebase Review drawing the new base:** driven in Chrome (above). Fixed.

## Known gaps triage (build notes)

- **Fix before ship:**
  - I1 (it is not in the builder's list, but it is the one that changes verdicts).
  - M3's silent drops (covers "the field is saved again before Adopt").
  - M8 (profanity on share).
  - Running the Playwright specs added to `tests/e2e/battle-game-map.spec.ts` against the docker stack (never run).
- **Mitigate (M1):** "Stage 1 keeps the best 64" and "zones-only layouts tie in stage 1". The data say about 1% of
  verdicts change.
- **Acceptable:**
  - `adopt` accepts any valid transform. The server re-places and re-validates; the fuzz shows it stores only valid
    elements.
  - The tray holds items as placed (placement is refused until valid; verified).
  - The tray is session-only.
  - The dark primary button colour (existing style).

## What phases 8 to 10 must adapt to

- **Phase 8 (suggestions).**
  - A row action "Use at my field" should link `BattleGame/fit/<id>?field=<park field id>`. Today the preselect only
    works for fields in the viewer's own park list or "mine" (M5). Fix M5 first, or pass the field through `field_get`.
  - The `on_park_field` join and `play_log.layout_id` must check the layout belongs to the game (still open from phase
    6).
  - Adopted layouts are site layouts like any other. They count for `on_park_field` only through games the viewer can
    see (`visibleWhere`), and adopted copies start private.
  - Phase 6 N9 (an officer releasing a held game sees no layouts) is still open.
- **Phase 9 (wave A).**
  - Any addition that reads layouts (CA-01 card map, CA-10 export) must use `listForGame` (name-gated), never
    `editorContext`. `editorContext` is owner-only and now takes the viewer uid.
  - CA-10 must strip notes from `base.doc` when `can_view` is false, or rely on the M7 fix.
  - `BattleGame::copy($id, $uid, $slug, $opts)` now returns `Maps` and accepts `with_layouts` / `in_transaction`. Any
    addition calling copy must not assume the old shape. The Ajax `copy` strips `maps`.
  - `createWithDoc` is private, so an importer (CA-21 in phase 10) must go through `create` + `saveDoc`, or a new
    public wrapper with the same checks.
- **Phase 10.**
  - CA-17 (history) hooks `BattleGame::update`. Adopt creates layouts without `update`, so if layout history is wanted
    the hook point must also fire from `adopt` / `createWithDoc` after commit.
  - CA-15 (lineage) will see every adopt-by-copy as a copy (`parent_id` set, `copy_count` incremented), which is
    correct. "What changed" should not diff layouts, because the copy carries only the adopted one.

## Environment and stray files

- The DB was already up on 19307. I ran `OPTIMIZE TABLE` on `ork_battlegame` and `ork_battlegame_field`.
- Repo `git status` is clean apart from this file. `ork_test` was left clean (0 games, layouts, fields, versions,
  triggers).
- Stray files outside the repo still exist (not deleted): `/commit.sh` (333 bytes), `/map` (empty directory),
  `/phpcache`.
- Probe files are in `/tmp/claude-0/s/724270568015/scratchpad/rev7/`: `gen7.js`, `refplace.js`, `reffit.js`,
  `bench.js`, `h7.js`, `tray1.js`, `AdoptFuzzProbeTest.php`, `Perm7ProbeTest.php`, `Conc7ProbeTest.php`,
  `worker7.php`, `NoteProbeTest.php`, `early1.json`, and `shots/`.
