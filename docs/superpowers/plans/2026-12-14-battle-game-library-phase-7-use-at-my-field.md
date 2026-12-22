# Battle Game Library, Phase 7: Use a Game at My Field (Fit Check, Adopt, Continue Without a Map): Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** From any game they can see, a signed-in player opens "Use at my field", sees the game's original map(s), picks one of their fields, gets an honest fit report (fits / fits with changes / does not fit, with what and why), and either adopts the layout onto their field (a copy of the game with one layout placed by the best rigid transform, misfits waiting in a "To place" tray), or continues without a map.

**Architecture:** The fit check is pure client code in `bgm-core.js` (`fitCheck` plus a sliced, cancellable runner), using row bitsets so a 120 × 120 field is searched in all 8 rigid orientations without freezing the page. Nothing is scaled. The server never trusts the client's verdict: `BattleGameAjax/layout_adopt` re-applies the chosen transform with `BattleGameMap::transform`, re-validates every element against the target field, stores only what passes, and returns the id maps so the tray can be re-pointed.

**Tech Stack:** as phase 5.

**Spec:** §4 calls 36-37, §13 (all), §9.3 route `BattleGame/fit/{id}`, §10.6 "Starter layouts", §15 "Fit check", §16 item 7, §18 Q28-Q30.

**Prerequisites:** Phases 5 and 6 built (fields, layouts, `validateLayout`, `layoutRoles`, `transform` with `mirror_x | mirror_y | rot180`, `siteConflicts`, `BattleGameLayout`). Phase 3 `BattleGame::copy`. README binding.

## Global Constraints

- Everything in the phase 5 and phase 6 Global Constraints applies.
- **Nothing is scaled.** 5 ft stays 5 ft. A field that is too small gets "does not fit" with the numbers.
- The fit check is advisory and writes nothing. The only write in this phase is `layout_adopt` (and the ordinary `copy` behind "Continue without a map").
- The fit page needs a signed-in viewer who can view the game (slug honoured) and the chosen field; otherwise the standard not-found page.
- The fit runner never blocks the main thread for more than ~16 ms at a time and can be cancelled when the user picks another field or layout.

## Dev Runbook

As in phase 5. No migration. Tests: `tests/js/bgm-core.fit.test.js`, `tests/Unit/BattleGameMapTest.php` (transform `place`), `tests/Integration/BattleGameAdoptTest.php`, `tests/e2e/battle-game-map.spec.ts`.

## Review Focus

1. **The fit check never places a cell in a no-go zone**, for any orientation or offset. Pinned in Task 2.
2. **Client and server agree on where every element lands** for the same transform (`bgm-core.transform` place vs `BattleGameMap::transform` place). Pinned in Tasks 1 and 3.
3. **Adopting someone else's game copies it; adopting my own adds a layout**; neither ever hangs a layout off a game the caller does not own. Pinned in Task 3.
4. **A worst-case 120 × 120 search finishes** within the time bound and keeps the page responsive. Pinned in Task 2.
5. **Leaks**: the fit page shows the original base's name only if the viewer can view that field; the field picker lists only fields the viewer can view. Pinned in Task 4.

---

## Shared definitions

### Rigid placement transform (normative; PHP and JS identical)

`t = {rot: 0|90|180|270, mirror: bool, dx: int, dy: int}` applied to a layout document whose **footprint box** is `(fx0, fy0, bw, bh)` in cells (the bounding box of every cell of every element in all three layers; lines contribute the cells of their edge samples):

1. Mirror (when `mirror`) about the box: cell `u = bw − 1 − u`; corner `u = bw − u`.
2. Rotate clockwise by `rot` about the box origin. Cells, with `u = x − fx0`, `v = y − fy0`: 90 → `(bh − 1 − v, u)`; 180 → `(bw − 1 − u, bh − 1 − v)`; 270 → `(v, bw − 1 − u)`. Corners (`u, v` in `0..bw`, `0..bh`): 90 → `(bh − v, u)`; 180 → `(bw − u, bh − v)`; 270 → `(v, bw − u)`. After 90 or 270 the box is `bh × bw`.
3. Translate: `x' = dx + u`, `y' = dy + v` (cells and corners alike).

Shapes: `point` as a cell; `cells` runs → cell set → transformed → canonical runs; `rect` → its two opposite corners transformed, re-normalised to `{x, y, w, h}`; `line` / `polygon` points as corners. Labels: `at`, `leader.to` as decimal corners (same formulas); `offset` rotated and mirrored as a vector (mirror negates `u`; 90 maps `(a, b) → (−b, a)`, and so on); `rot` unchanged. Annotations: `at`, `from`, `to` as cells. The output document gets `grid` = the target grid, `base = {field_id, version}` of the target, `playable = null`. Labels or annotations that leave the label margin are dropped and listed.

`BattleGameMap::transform($doc, ['op' => 'place', 'rot' => …, 'mirror' => …, 'dx' => …, 'dy' => …, 'grid' => ['w' => …, 'h' => …], 'base' => [...]], $sourceRoles)` and `BgmCore.transform(doc, {op: 'place', …}, sourceRoles)` implement this. `footprintBox(doc, roles) -> {x, y, w, h}` is exported by both.

### Fit check (pure, `bgm-core.js`)

`fitCheck({layout, sourceBase, target, targetRules, sourceRules, game}) -> report`, plus `fitCheckSteps(input)` (a generator yielding progress `{done, total}` and returning the report) and the browser helper `runFitCheck(input, {onProgress, sliceMs = 12}) -> {promise, cancel()}` that drives the generator with `setTimeout(0)` slices.

1. **Footprint.** `roles = layoutRoles(layout, sourceBase)`. For every element `e` in `zones`, `structures`, `markers`, build its **requirements**: area shapes and points → one requirement per cell `{cells: [c], mode: 'cell'}`; lines and polygon outlines → one per edge sample `{cells: [c1, c2?], mode: 'edge'}`. `F_all` = every requirement cell; `F_ms` = the cells of `markers` and `structures` requirements. Box = `footprintBox`.
2. **Target mask.** `P`, `X` = target playable and no-go (`cellRoles(target)`); `Pbox` = bounding box of `P`. Rows of `P`, `X` and each orientation's footprint are bitsets: `Uint32Array` of `ceil(w / 32)` words per row (≤ 4 words at 120 cells).
3. **Orientations.** The 8 rigid ones: `rot ∈ {0, 90, 180, 270}` × `mirror ∈ {false, true}`, generated in that order (rot-major). For each, the oriented footprint rows (relative to the box origin) for `F_hard` (the single-cell requirements of all layers: these may never touch `X`) and `F_ms`. An orientation whose box is wider or taller than `Pbox` is skipped and noted.
4. **Placements, stage 1.** For each remaining orientation, every offset `(dx, dy)` with the oriented box inside `Pbox` (`Pbox.x ≤ dx ≤ Pbox.x + Pbox.w − bw'`, same for `y`). For each, over the box rows `r`: `s = shift(F_hard[r], dx)`; if `s & X[dy + r]` is non-zero, **reject** at once. Otherwise accumulate `cellsIn += popcount(shift(F_ms[r], dx) & P[dy + r])`. Keep the best 64 placements overall by `(cellsIn desc, distance from the footprint centroid to P's centroid asc, orientation index asc, dy asc, dx asc)`. Precompute `shift(row, dx)` for every `dx` per orientation, so a placement costs `bh'` × words AND / popcount operations. Stop early when a placement has `cellsIn = |F_ms|` and passes stage 2 fully.
5. **Stage 2 (exact).** For each kept placement, transform the document (`transform place`) and run the phase 6 per-element containment rules against the target (`in_nogo`, `outside_playable`; zones only `in_nogo` and grid). Score `(elementsInside desc, cellsIn desc, centroid distance asc, orientation asc, dy asc, dx asc)`. The best is the result.
6. **Verdict** (`LIMITS.fit_ok_pct = 70`):
   - `fits`: every element inside.
   - `fits_with_changes`: at least 70% of elements inside **and** every team that has a `team_start` in the source has at least one `team_start` inside.
   - `does_not_fit`: otherwise, or every orientation was skipped (then `needs: {w_ft, h_ft}` = the box in feet, smallest orientation first, and `have: {w_ft, h_ft}` = `Pbox` in feet: "Needs about 180 × 120 ft; your field is 150 × 100 ft").
7. **Report:** `{verdict, transform: {rot, mirror, dx, dy} | null, inside: n, total: n, misfits: [{id, type, team_id?, objective_id?, reason: 'in_nogo'|'outside_playable', zone?: nogoName}], terrain: [{id, terrain_type, terrain_name?}] (inside markers whose cell lies under a target `water`, `woods`, `rough`, `hill` or `mud` element), warnings: layoutWarnings(placed, targetRoles, game), conflicts: siteConflicts(game, targetRules, site), rule_diff: [{rule, source: bool, target: bool}] (hard rules present on one site and not the other), distances_preserved: true, skipped: [orientation labels], needs?, have?}`. Messages are composed in the page script from these codes and the game's team / objective names (never from document text other than as `textContent`).

`LIMITS` gains `'fit_ok_pct' => 70, 'fit_keep' => 64` (and `mapCatalog()` exports them).

---

### Task 1: Placement transform in PHP and JS

**Files:**
- Modify: `system/lib/ork3/class.BattleGameMap.php` (`transform` op `place`, `footprintBox`)
- Modify: `orkui/template/default/script/battlegame-map/bgm-core.js`
- Create: `tests/fixtures/battlegame-maps/transforms.json` (cases `{name, layout, source_base, t, target_grid, target_base, expect_doc}`)
- Modify: `tests/Unit/BattleGameMapTest.php`; create `tests/js/bgm-core.transform.test.js`

- [ ] **Step 1: Write the cases**: identity (rot 0, no mirror, offset to a new grid); rot 90 of an asymmetric L footprint with a rect, a line and an attached label; mirror + rot 270; a label pushed beyond the margin (dropped and listed); rect normalisation after rot 90. Hand-compute `expect_doc`.
- [ ] **Step 2: Write failing tests** in both suites running `transforms.json` and asserting deep equality of the documents (PHP `assertSame` on decoded arrays, JS `deepStrictEqual`), plus: applying rot 90 four times equals the identity (on the footprint-relative document), mirror twice is the identity.
- [ ] **Step 3: Run**; expected failures. **Step 4: Implement.** **Step 5: Run**; expected pass.
- [ ] **Step 6: Commit**: `… rigid placement transform`.

---

### Task 2: `fitCheck` and the sliced runner

**Files:**
- Modify: `orkui/template/default/script/battlegame-map/bgm-core.js`
- Create: `tests/js/bgm-core.fit.test.js`
- Create: fit fixtures `tests/fixtures/battlegame-maps/fit-*.json` (`{layout, source_base, target, target_rules, source_rules, game, expect: {verdict, transform?, misfit_ids?, needs?}}`)

- [ ] **Step 1: Write fixtures**: `fit-as-drawn` (same field: fits with rot 0 at the original offset); `fit-only-rotated` (target is the source rotated 90°: verdict fits with `rot: 90`); `fit-only-mirrored`; `fit-two-out` (target slightly smaller: fits_with_changes, misfits exactly the two outer capture points); `fit-team-start-out` (a start cannot fit: does_not_fit even though 80% fit); `fit-too-large` (does_not_fit with `needs` and `have` in feet); `fit-nogo-blocks-centre` (a no-go zone in the middle of the target forces an off-centre placement).
- [ ] **Step 2: Write failing tests**: run each fixture; for every reported placement assert, by recomputing with `transform` + `cellRoles`, that **no `F_hard` cell lands in `X`**; distances between every pair of markers are equal before and after (`distances_preserved`); a property test over 200 random small layouts (seeded PRNG, 10 × 10 to 30 × 30) asserts no placement touches no-go; worst case: a 120 × 120 target with a 30 × 30 footprint of 400 point markers completes `fitCheck` synchronously in under 3,000 ms on the CI box (`assert.ok(ms < 3000)`; record the measured time in the commit message); the generator yields at least once per orientation; `runFitCheck` is not exercised in node (it needs timers only; test it with `mock.timers` that `cancel()` stops further slices).
- [ ] **Step 3: Run `npm run test:js`**; expected failures. **Step 4: Implement** per "Fit check". **Step 5: Run**; expected pass.
- [ ] **Step 6: Commit**: `… fit check`.

---

### Task 3: `layout_adopt` (server)

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php` (`copy` gains `array $opts = []` with `with_layouts` default `true`, and returns `Maps` = `['team' => [old => new], 'objective' => […], 'zone' => […]]` alongside `Id`)
- Modify: `system/lib/ork3/class.BattleGameLayout.php` (`adopt`)
- Modify: `orkui/model/model.BattleGame.php`, `orkui/controller/controller.BattleGameAjax.php`
- Create: `tests/Integration/BattleGameAdoptTest.php`

**Interface:**

```php
/** $t = ['rot'=>0|90|180|270,'mirror'=>bool,'dx'=>int,'dy'=>int]; $tray = element ids the user chose to place by hand.
 *  Returns ['Status'=>0,'GameId','LayoutId','Copied'=>bool,'Dropped'=>[ids],'Maps'=>[...]] */
public function adopt(int $gameId, int $layoutId, int $uid, int $fieldId, array $t, array $tray, ?string $slug, array $acks): array;
```

Rules:

- Resolve the game with `canView` (slug honoured) and the layout as one of its layouts; resolve the field with `canViewField` for the caller; caller signed in, not suspended, within the create/copy limits. Any failure → "Not found." (status 1).
- `t.rot` in `{0, 90, 180, 270}`, `mirror` boolean, `dx`, `dy` integers; the placed footprint box must lie inside the target grid; `tray` ids must be element ids of the source document (others ignored).
- **Mine or theirs**: if the caller owns the game, the target game is the same game (fewer than 6 layouts required, else "This game already has 6 layouts."). Otherwise `copy($gameId, $uid, $slug, ['with_layouts' => false])`: the adopted copy carries only the new layout (the original's site layouts stay on the original, which the copy credits); this keeps the copy within the 6-layout cap and avoids copying other people's acknowledgements.
- Build the document: `BattleGameMap::transform(source, place …)` onto the target's current version, `remapRefs` with the copy's `Maps` (same game: identity), remove the tray ids, then validate each remaining element alone against the target roles and drop those that fail (listed in `Dropped`). Store through a new `BattleGameLayout::createWithDoc($gameId, $uid, $name, 'site', $fieldId, $doc)` (same rules as `create`, plus the doc) with the name `"<field name>"` (the caller can view it), acks from `$acks` (only for rules that are current conflicts, `sig` from the current rule), `needs_review = 1` when conflicts remain unacknowledged or anything was dropped. Copy and layout in **one transaction**: a failure rolls the copy back.
- Site conflicts never block adoption; they block later saves until fixed or acknowledged (phase 6), which the editor shows first.

Wire: `layout_adopt` (login, CSRF): `game_id, layout_id, slug?, field_id, transform (JSON), tray (JSON list), acks (JSON list of rule keys)` → `{status:0, game_id, layout_id, copied, dropped[], maps{team, objective, zone}}`.

- [ ] **Step 1: Write failing tests**: adopting another player's public game onto my field creates a private copy with exactly one layout whose elements are placed per the transform (compare to `transform` output), references point at the copy's rows; adopting my own game adds a layout and copies nothing; a game I cannot view, a field I cannot view, and a layout of another game all answer "Not found."; a forged transform that puts a marker in the no-go zone stores the layout **without** that marker and lists it in `dropped`; a forged `dx` outside the grid is refused; a failure in layout creation (forced by a 6-layout own game) leaves no copy behind; `with_layouts => false` copies no layouts while a plain `copy` still copies them all.
- [ ] **Step 2–4: Run, implement, run.**
- [ ] **Step 5: Commit**: `… adopt a layout onto my field`.

---

### Task 4: The "Use at my field" page

**Files:**
- Modify: `orkui/controller/controller.BattleGame.php` (route `fit`)
- Create: `orkui/template/default/BattleGame_fit.tpl`, `orkui/template/default/script/battlegame-fit.js`
- Modify: `orkui/template/default/BattleGame_view.tpl` (button "Use at my field" beside Copy, signed in only), `style/battlegame.css`, `style/battlegame-map.css`
- Modify: `bgm-editor.js` (the "To place" tray)
- Modify: `tests/e2e/battle-game-map.spec.ts`

Route `BattleGame/fit/{id}` (`?slug=`, `?layout=`, `?field=`): signed in (else login redirect), game viewable, `noindex`. `BglConfig = {game: <get payload subset: id, title, teams, objectives, zones, suitability, props, can_edit>, slug, layouts: <layout_list>, preselect: {layout_id?, field_id?}, catalog, csrf, uir}`.

Page flow (spec §13.2):

1. **Original map(s)**: the layout switcher; the generic layout first when there is one, then site layouts in `sort` order. The original base's name only when `base.name` is present ("drawn for a site you cannot view" otherwise).
2. **Pick one of my fields**: `field_list` with `scope = all`, my park's fields first, then mine, then the rest; search box.
3. **Fit check** runs with `runFitCheck` as soon as both are chosen (progress bar; changing either cancels and restarts). The report: a verdict line ("Fits", "Fits with changes: 2 of 14 items need placing", "Does not fit: needs about 180 × 120 ft; your field is 150 × 100 ft"), the misfit list in words from team and objective names ("Blue respawn falls in the no-go zone Parking lot", "Capture point 3 is outside the field"), terrain notes ("Red start lands in water (Creek)"), §11.3 warnings, site-rule conflicts with their levels and choices, rule differences ("Drawn for a site that allows archery; yours does not"), and "Distances between items are unchanged." A preview renders the target field with the placed layout ghosted on top (`render` with `{field: target}` as base and the placed doc as layout, misfits outlined in red).
4. **Choose** (buttons): **Adopt onto my field** (default when the verdict is `fits` or `fits_with_changes`); **Adopt and adjust the game** (shown when there are site conflicts: lists them first with "I have permission" ticks that become `acks`, and after adoption opens the game form of the copy at section 7 instead of the editor); **Continue without a map** (the ordinary `copy`, or for my own game just a link back; default when `does_not_fit`); **Cancel**. Adopt calls `layout_adopt` with `tray` = the misfit ids, stores the tray elements (from the client's placed document, refs re-pointed with the response `maps`) in `sessionStorage['bgm-tray-<layout_id>']`, and navigates to `BattleGame/layout/<layout_id>`.
5. **Tray in the editor**: on load in layout mode, read and remove `bgm-tray-<layout id>`; show a "To place (N)" panel listing the items with their palette glyphs; dragging one onto the canvas adds it (same drop rules as the palette); "Discard the rest" empties it. The tray lives only in the browser.

- [ ] **Step 1: Write failing e2e tests**: as `Dex_FF`, open a public game by another player whose layout sits on a field the size of mine but rotated: the report says "Fits", Adopt lands in the layout editor of a new private copy with every marker placed; with a smaller field, "Fits with changes" lists two items, Adopt shows them in the tray, dragging one in places it; with a tiny field, "Does not fit" and "Continue without a map" is the default button and produces a copy with no layouts.
- [ ] **Step 2–4: Run, implement, run** (plus `npm run test:js`).
- [ ] **Step 5: Commit**: `… use a game at my field`.

---

### Task 5: Starter layouts (content, not code) and guide

- [ ] **Step 1:** Add "Using a game at your field" to `docs/battle-game-library-guide.md` (the report, adopt, the tray, continue without a map, "nothing is scaled").
- [ ] **Step 2:** Document in the same guide, under "For ORK admins", how starter games are published: an ORK admin account writes "Two-base capture the flag", "Three-point hold" and "Attack and defend" as ordinary public games with a generic layout each. No seed script ships; the e2e set-up creates its own games through the API.
- [ ] **Step 3: Commit**: `… fit and adopt guide`.

---

## Acceptance criteria

- From a public game drawn on another kingdom's field, a champion checks it against their own field and sees "fits if rotated; Blue's respawn lands in the creek"-style results in words, adopts it, and finishes placing the misfits from the tray; or continues without a map.
- The worst-case search meets the time bound; the page stays responsive throughout.
- The server stores only valid elements and only on a game the caller owns.
- Phases 5 and 6 test suites still pass; new unit, JS and integration tests pass; integration ran against the sandbox.

## Risks

- **Stage 1 ranks by cells, stage 2 by elements.** A placement with fewer covered cells but more whole elements could be missed if it falls outside the 64 kept. Acceptable for an advisory check; raise `fit_keep` if reports look wrong, and add the case as a fixture.
- **Rot 90 changes the box shape**; transforms are the most error-prone code here. The shared `transforms.json` is the guard.
- **`copy` signature change** (`$opts`, `Maps` in the result) touches a phase 3 method: run the phase 3 copy tests after Task 3.
- **sessionStorage tray** is lost if the user switches device; that is acceptable (the stored layout is valid without it) and the editor says the tray is temporary.

## Spec deviations (decided in this plan; the builder follows the plan)

1. **Adopting someone else's game copies it without its other layouts** (`copy(..., ['with_layouts' => false])`). The spec says "the normal copy … with one layout on my base"; the normal copy carries every layout (phase 6), which could exceed the 6-layout cap and would carry another author's acknowledgements. The original's maps stay on the original, which the copy credits.
2. **`BattleGame::copy` gains `$opts` and returns `Maps`** (old → new team, objective and zone ids) so adoption can re-point references and the tray.
3. **The search is two-stage** (bitset pass ranking by covered cells keeps the best 64; an exact pass scores by whole elements). The spec's single ordering by "elements fully inside" first would need per-element work at every one of up to ~115,000 placements; the bound in §13.3 assumed row bitsets only.
4. **Conflicts never block adoption**; the adopted layout is flagged for review and its later saves are blocked until conflicts are fixed or acknowledged (phase 6 rule). Acks can be given in the adopt request.
5. **The tray lives in `sessionStorage`** (spec: "not stored until placed" without saying where).
6. **Starter layouts are content only**; no seed script ships (spec §10.6 "no new mechanism").
7. **The server validates and drops failing elements one by one** and reports them (`dropped`), rather than refusing the whole adoption.
