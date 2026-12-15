# Battle game library, phase 6: review findings

Reviewer: Opus. Scope: commits `1f3ebb5^..27688fc` on `feature/battle-game-library`: the phase 5 review fixes
and phase 6 (game layouts on field bases: `battlegame_layout`, `battlegame_site_rule`, `BattleGameLayout`,
the layout actions and page, the layout editor mode, game page layouts, list badges and filters, exports and true
scale print), plus the build notes. I read them against the phase 6 plan, the README (authoritative, D37 to D43),
the build notes and the phase 5 review. I changed no source file. All probes ran from the session scratchpad
against `ork_test`; every probe cleaned up after itself (end state: 0 games, layouts, site rules and fields, no
triggers, no renamed tables).

## Verdict

No blockers. Two important findings:

- **I1.** A private or unviewable field's name, rule notes and "other" rule text leak to anyone who copies a
  public game that has a layout on that field (through the layout page's `BglConfig.site` and through the
  `Conflicts` messages of `layout_save` and `layout_create`). `listForGame` hides the name correctly; the other
  three paths do not.
- **I2.** `transform` (mirror / rotate) of a `cells` element mis-places cells that lie outside the playable box:
  they wrap onto another row, and in PHP negative indexes are written at the end of the string while JS drops them,
  so PHP and JS disagree. The mangled result passes validation. Phase 7 builds `place` on this function, so it
  must be fixed first.

Everything else I probed holds (details under "How I verified"): stale/base/mass-assignment checks in
`writeDoc`, the IDOR matrix, hook-in-transaction behaviour under parallel load (0 deadlocks, 0 invariant
violations), PHP/JS parity for the layout validator and site-conflict logic, containment semantics, XSS in the
page, renderer, SVG export and true-scale print, and the phase 5 fixes.

Counts: 0 blocker, 2 important, 5 minor, 9 nit.

## How I verified

- **Suites.** `vendor/bin/phpunit --filter BattleGame tests`: 992 tests, 5,677 assertions, OK (6 deprecations,
  pre-existing). `npm run test:js`: 596/596 pass. `BattleGameConcurrencyTest` run 2 extra times: pass.
  `--testsuite unit`: 2,342 tests, 6 errors + 34 failures, none in a battle game class (Abbreviation,
  AdminDashboard, AttendanceDates "No class row in seed data", AuthorizationWhoAmI, AuthorizeClientLabel,
  AwardOptionGroups, EventEmbed, ModelEventMergeSeam, ModelPlayerCache, PlayerScrollRecipients, QualTestScore,
  ScrollExcluded, ScrolleryPrint, ServerHealthStats, SessionCap, SurveyResultsPairwiseTableCss). These are
  seed-data / environment failures; the build notes' drift verdict holds.
- **Parity fuzz** (mulberry32 generator, same docs fed to PHP and JS, compared errors, clean doc, summary,
  warnings, transform output, clearRefs, remapRefs): mild mutation 3 × 4,000 docs (about 1,400 valid per run):
  0 differences. Wild mutation 13,000 docs: the only difference is I2 (first hit seed 22 case 2410,
  `field-warn-edge` base, rot180). Site-conflict fuzz 6,000 cases (`siteConflicts`, `validAcks`,
  `unackedConflicts`, `ruleSignature`): 0 differences.
- **Writes.** Probe test against `writeDoc`, `create`, `rename`, `ack`, `reorder`: extra doc keys (`acks`,
  `needs_review`, `site_rules`, `onclick`, `style`) are dropped, the `acks` column is untouched; name over 80
  refused; bad kind refused; another game's variant refused; base changes (other field, v2 without rebase, null,
  string version), free to based and free grid resize all refused; rebase to a missing version refused; rebase
  and ack on a free layout refused; duplicate ids in reorder refused; stale rev refused.
- **IDOR.** 10 layout actions × {missing id, private game, deleted game, removed game} × 7 non-owner viewers:
  responses identical, except that an admin can read layouts of deleted/removed games through `layout_list`,
  which matches the `canView` admin rule (by design). The owner of a deleted or removed game gets not-found
  everywhere. The page's hidden = missing behaviour is covered by an existing test.
- **CSRF.** `layout_list` and `layout_rebase_preview` are the only new exempt actions; both are read-only. The
  unit pin (`BattleGamePureTest`) lists them.
- **Concurrency.** 7 parallel workers for 10 s, twice (field `setRules` toggling, game `update` toggling
  suitability and deleting teams, layout saves and acks, game copy, admin unshare/release/remove/restore, layout
  create/delete, field `saveDoc`): 0 deadlocks, 0 "Could not ..." errors; invariants (layout site-rule snapshot =
  current rules, `layout_count`, roll-up table) 0 violations. 120 games with 2 creators racing `setRules`, 3 runs:
  0 violations. Deterministic: a raw transaction holding the game lock then a layout lock against a real
  `setRules`: `setRules` waited, no deadlock, roll-up correct. Lock scope: with 600 games, `recomputeForField`
  locked only the matched game rows.
- **Failure rollback.** `setRules` with the roll-up table renamed away: "Could not save the site rules.", rules
  unchanged. Game `update` with a failing layout ref rewrite: "Could not save the game.", teams unchanged.
- **Containment** on an L-shaped base: wall on a playable|no-go edge OK; context|no-go and no-go|context edges
  `outside_playable`; a diagonal through no-go `in_nogo`; outer playable edge OK; boundary outline through no-go
  `in_nogo`; spawn in no-go `in_nogo`; spawn or gate on context `outside_playable`; base rect touching no-go
  `in_nogo`; zone over context OK; zone touching no-go `in_nogo`. Matches D40.
- **XSS.** Headless Chrome page loading the real renderer, game layouts script and export with hostile layout,
  team, objective, field, label and element names and a bad colour key: no script ran, no injected element, no
  `on*` attribute in the DOM; the exported SVG parses and has no `on*`, `script`, `foreignObject` or
  `javascript:`; true-scale tiles likewise. Under print media the true-scale tiles measure exactly
  7.5 in / 4.75 in × 8 in at 96 px/in; the PDF is 2 pages as expected.
- **Editor.** `setMode` is global but only the editor and tools read it; renderer and game page do not.
  Every commit path is gated by `newProblems`; mirror uses the layout-aware `cellRoles`; rebase reloads the page
  after success.

## Important

### I1. Private field name and rule texts leak through a copied game's layout

- `system/lib/ork3/class.BattleGameLayout.php:108-128` (`editorContext`): the site name comes from
  `field()->getRow()` with no `canViewField` check, and `rules` includes each rule's `note` and the "other"
  `value_text`. `orkui/controller/controller.BattleGame.php:498` puts this into `BglConfig.site`, and
  `bgm-editor.js` `renderSiteStrip` (827-840) shows the name and texts.
- `class.BattleGameLayout.php:815-818` (`siteOf`) puts the field name into the site passed to
  `BattleGameFit::siteConflicts`, whose messages contain it; used at 326 (`writeDoc`), 387, 667, 858, and
  `create` returns the conflicts at 236-239.
- Evidence (probe): Alice owns a private field "BGLTEST SecretName" with a rule note "gate code 4321" and an
  "other" rule "secret lot B"; she has a public game with a layout on it. Bob (outsider): `listForGame` hides the
  name (correct). Bob copies the game (layouts copy, D42). For Bob's copy, `editorContext` returns the name and
  the full rules with both texts; Bob's `layout_save` returns `Conflicts` messages including
  "BGLTEST SecretName does not allow projectiles" and "Other: secret lot B"; `layout_create`'s `Conflicts` the
  same. `layout_rebase_preview` correctly says "Field not found."
- Fix: add one helper, e.g. `siteVisibleTo(int $fieldId, int $uid): bool` = field active and
  `field()->canViewField($uid, $row)` (same test `listForGame` uses). In `editorContext` take a `$uid` (the
  controller passes the viewer), and when not visible return `name => null` and rules with `note` and
  `value_text` blanked (keep keys and values so conflicts still compute). In `siteOf` take the same flag and set
  `name => null` when not visible; make `siteConflicts` messages fall back to "This site" when the name is null
  and omit the free text of an "other" rule when it is blank. Thread `$uid` through `writeDoc`, `create`,
  `previewRebase` and `evaluate` callers that return conflicts to a user; `recomputeForField` (no user) can keep
  the full site because its output is not returned. Add a test: private-field layout, outsider copies, assert no
  field name or note text in `editorContext`, `layout_save` and `layout_create` responses and in the page HTML.

### I2. `transform` wraps or drops `cells` that lie outside the playable box (and PHP/JS disagree)

- PHP `system/lib/ork3/class.BattleGameMap.php:1508-1516`: `$out[$cy(intdiv($i, $w)) * $w + $cx($i % $w)]`
  with no bounds check. `$cx`/`$cy` mirror about the playable box, so a cell outside it maps to a negative or
  over-width x: the linear index lands on a neighbouring row, and a negative index writes past the end of the
  string. JS `orkui/template/default/script/battlegame-map/bgm-core.js:967-970` does the same arithmetic; a
  negative index is silently ignored by the typed set.
- Evidence: 10×10 grid, playable box x 0-4: mirror of a zone `cells` element at row 3 x 8-9 comes out at row 2
  x 5-6 in both languages. A cell at row 0 x 8 gives PHP runs `[[9,6,6]]` and JS nothing. The fuzz found it
  (seed 22 case 2410, `field-warn-edge`, rot180). The mangled doc validates (zones may cover context), so the
  user gets a silently wrong layout.
- Fix (both languages, identical): compute the target `(nx, ny)` first; if `nx < 0 || nx >= w || ny < 0 ||
  ny >= h` either skip the cell or (better) refuse the whole transform with a new problem code such as
  `transform_off_grid` the editor shows. Same check for `point`, `rect` and polyline points (verify they cannot go
  off-grid; if they can, same treatment). Add a shared fixture in `tests/fixtures/battlegame-maps/` with a cells
  zone outside the box for mirror-x and rot180, asserted by both the PHP and JS suites.

## Minor

### M1. A pinned base version can still be changed by a concurrent field save

- `class.BattleGameField.php:372-378` (`pinnedVersions`) is a plain non-locking read; `saveDoc` (778) uses it to
  decide whether to create a new version or overwrite the current one in place. `create` and the rebase path in
  `writeDoc` read and pin the version without locking the version row.
- Evidence (probe): a raw transaction mimicking `create` inserts a layout pinned to v1 and stays uncommitted; a
  real `saveDoc` on the field runs, is not blocked, returns `Created = false` and overwrites v1 in place. After
  both commit, the layout points at a v1 whose drawing differs from the one it was validated against. Same for
  rebase.
- Fix: in `create` and in `writeDoc`'s rebase branch, after the game lock, `SELECT version FROM
  battlegame_field_version WHERE field_id = F AND version = V FOR SHARE` before validating against it. In
  `saveDoc`, lock the current version row `FOR UPDATE` before calling `pinnedVersions`, and make
  `pinnedVersions` a locking read (`... FOR SHARE`). Lock order (game, then version row) has no cycle with
  `saveDoc` (version row only). Add a concurrency test like the existing ones.

### M2. `onGameSuitabilityChanged` ignores a failed UPDATE

- `class.BattleGameLayout.php:594`: if the `UPDATE ... needs_review = 1` fails the layout is just skipped, and
  the game `update` commits.
- Evidence (probe with a BEFORE UPDATE trigger on `battlegame_layout` that signals): `update` returned Status 0,
  `siege = required` committed, `needs_review` stayed 0, `LayoutsNeedingReview` was `[]`.
- Fix: return `null` on any failed exec; in `BattleGame::update` treat `null` as failure and abort with
  "Could not save the game." Add a regression test with the trigger.

### M3. No profanity check on layout text

- `class.BattleGameLayout.php` `create`, `writeDoc`, `rename` (466): no profanity check, while game and field
  texts are checked when not private (phase 5 m7).
- Evidence (probe): on a public game, label "Fuck pit", a profane element name and note were saved, and rename
  to "Fuck layout" was accepted.
- Fix: when the game is not private, run the same profanity check the game `update` uses over the layout name,
  label texts, element names and notes; refuse with the same message style. Add tests for save and rename.

### M4. Two plan-required regression tests are missing

- The plan asks for tests that (a) a failing layout ref rewrite rolls back game `update` child rows and (b)
  `setRules` aborts when the roll-up fails. Both behaviours are correct (verified by probe above), but no test in
  `tests/Integration/BattleGameLayoutTest.php` or elsewhere covers them.
- Fix: add both, using a renamed table or a signalling trigger, restoring it in teardown.

### M5. Plan fixture `layout-err-wall-crosses-nogo` is missing

- `tests/fixtures/battlegame-maps/` has 34 `layout-*.json` fixtures; the wall-crosses-no-go case from the plan
  is not among them. Behaviour is right (probe: diagonal wall through no-go gives `in_nogo`).
- Fix: add the fixture (wall polyline crossing a no-go area on an L-shaped base, expect `in_nogo`), shared by
  both suites.

## Nits

- **N1.** `rename` (466) and `dismissRebase` (394) run without a transaction or game lock, unlike the other
  writes. Harmless now (single-row updates); wrap them for consistency.
- **N2.** `ack` (414-464) does not clear `needs_review` even when acking leaves no unacked conflict; the user
  still sees "needs review" until the next save. Clear it when `unacked` becomes empty.
- **N3.** `onGameSuitabilityChanged` skips layouts already flagged (`needs_review = 1`), so
  `LayoutsNeedingReview` returned to the user omits them. Return all layouts with unacked conflicts.
- **N4.** `writeDoc` calls `recomputeRollUp` only on rebase (348). Correct today (only rebase changes the base),
  but a comment saying why would stop a future change from missing it.
- **N5.** The game page (`battlegame-layouts.js:176`) offers only "1 in = 20 ft" true scale; the editor offers
  10/20/40. Offer the same three.
- **N6.** The list badge reads "Site capacity noted" where the plan says "Site capacity 16" (show the number).
- **N7.** An unknown rule key from the server renders as an "[object Object]" badge. Server-controlled, so not
  exploitable; skip unknown keys.
- **N8.** On tiny tables the optimizer scans `battlegame` in `recomputeForField`'s
  `... WHERE battlegame_id IN (SELECT ...) FOR UPDATE`, locking more game rows than needed. With realistic sizes
  (600 games) only matched rows were locked. Optional: select the ids first, then lock by list.
- **N9.** `listForGame` uses `canView` only, so the officer releasing a held game sees no layouts. Product
  question; note it for phase 8.

## Behaviour found as designed

- Base doc texts (labels, no-go notes) of a public field are visible to every viewer of a layout on it (call 23).
  This is by design but is worth a product check now that layouts copy across owners.
- Admin can read layouts of deleted/removed games via `layout_list` (matches `canView`).
- One ack for `no_thrown` covers both thrown switches (matches the plan's ack keys).

## Phase 5 fixes (commit in scope)

- m1 (release messages), m7 (profanity incl. address, notes, rule texts): covered by passing tests I read.
- m2 (cap at 50 errors with `too_many_errors`): probed, 51st error gives `too_many_errors` in PHP and JS.
- m3 (`{}` vs `[]`): fixtures pass in both suites; wild fuzz showed no such difference.
- m4 (`bad_text`): probed, both languages.
- m5: code verified, `deleteSelection` and resize go through `refuse`.
- m6 (second error of the same code refused): probed OK.
- I1 (stale check): the store is keyed on `rev`, `saveDoc` checks it, the concurrency test passes.
- n6 (retired parks in `officerParkIds`), n7 (manage re-check in `saveDoc`): code verified.
- Unit suite drift: verdict holds (see above).

## Known gaps triage (build notes)

- **Fix before ship:** game page tap-for-details (element notes are never visible to viewers today); rebase
  Review does not draw the new base or highlight what changed, so the user approves blind.
- **Borderline:** free-grid mask and size controls.
- **Acceptable for now:** red ghost, ring buttons, pinned measures, snap wiring, bell glyph, version pruning,
  partial checklist, pinning UI.

## What phases 7 to 10 must adapt to

- **Phase 7.** The plan writes `transform($doc, ['op' => 'place', ...], $roles)`; the built signature is
  `transform(array $doc, string $op, array $roles)`. Adapt the plan (or widen the signature in both languages).
  Fix I2 first. Adopt must inherit `copy`'s held-game refusal (Status 3) and call copy with
  `with_layouts => false`. `createWithDoc` should reuse `writeDoc`'s validation and the version-row locking from
  M1. Never use `editorContext` or rule texts of a source field the user cannot view; a rule diff must come
  from public `site_rule` data only (see I1).
- **Phase 8.** The `on_park_field` join and `play_log.layout_id` must check that the layout belongs to the game.
- **Phase 9.** The CA-10 export must use `listForGame` (name gated), not `editorContext`.

## Environment and stray files

- DB was already up on 19307; I ran `OPTIMIZE TABLE` on `ork_battlegame` and `ork_battlegame_field`.
- Repo `git status` clean apart from this file. `ork_test` left clean.
- Stray files outside the repo still exist (not deleted): `/commit.sh` (333 bytes), `/map` (empty directory),
  `/phpcache` (holds `test-results`, 208,595 bytes).
