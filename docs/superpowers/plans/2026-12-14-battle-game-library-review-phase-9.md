# Battle game library, phase 9: review findings

Reviewer: Opus. Scope: commits `0f729a0^..c8162b6` on `feature/battle-game-library`. That is the phase 8 review-fix
commit and phase 9 wave A:

- the shared frame (`BattleGameFeatures`, `bgl_slot` / `bgl_addons`, `BglSlots`, `battlegame-x-slots.js`,
  `Controller_BattleGameX` / `Controller_BattleGameXAjax`, `Model_BattleGameX`);
- additions CA-01 to CA-10;
- migrations `2026-12-15d` to `h`;
- the guide's "Creative additions" section.

I changed no source file. Probes, page copies and worktrees lived only in `/tmp/claude-0/s/724270568015/scratchpad/rev9/`.
Every worktree was removed afterwards (`git worktree list` is clean). Dropped tables were recreated from their
migrations.

## Verdict

**One blocker.**

- **B1.** In production, every known `BattleGameXAjax` action ends in a fatal error. This is true with the flags on and
  with them off.
- The constructor never loads `Model_BattleGameX`, so `gate()` calls `->on()` on null.
- The tests never see it because they build the controller with `newInstanceWithoutConstructor()`.
- Every interactive part of wave A depends on this endpoint, so none of them works on a real server. That covers pitch
  saving, collections, plans, feedback taps, kit, hints and random.

**Four important findings.**

- **I1.** The "Played as" and "Layout" forms on the card and the "Mode" form on the runner drop `Route`, so submitting
  them goes to the home page.
- **I2.** A plan can be shared into any park. Plan titles are never profanity-checked. An outsider can put arbitrary text
  in front of another park's officers (shown by a probe).
- **I3.** Runner "Undo last" restores a whole old snapshot. Because of that:
  - alerts that have already fired fire again;
  - time spent paused is counted as played.
- **I4.** Runner restore does not check types. One corrupt field (`phase: 0.5`) throws on every render. The bad state is
  persisted, so the page stays broken on every reload until localStorage is cleared.

**Everything else I probed holds.**

- Phase 8 fix I1 (the cap keeps the best fits) and fix I2 (the shared `BglSlots` registry) are verified.
- Cutting CA-04, CA-07, CA-09 or CA-10 by hand leaves every suite green, both with the flags on and with them off.
- With the flags off, core pages are byte-identical to the pre-phase-9 tree.
- "Hidden equals missing" holds for every addition, for 6 viewers across 5 visibility states.
- CSRF, login and mass-assignment checks hold through the controller.
- XSS: 0 payload executions on 12 pages in headless Chrome with hostile data. Pitch HTML fails closed when DOMPurify is
  absent.
- Migrations d to h are idempotent and match the core engine and collation.

**Counts:** 1 blocker, 4 important, 11 minor, 7 nit.

## How I verified

- **Suites at HEAD.** Run separately per directory, because class names collide between them.
  - `tests/Unit`: 833 tests OK with the flags on, and OK with `BGL_CA_OFF=1`.
  - `tests/Integration`: 405 tests OK in both states.
  - `npm run test:js`: 687/687.
- **Phase 8 I1** (`rev9/probes/Rev9CapProbeTest.php`).
  - Setup: 510 newer wide public games, plus older great fits `ParkGreat` (park A, park scope), `PubGreat` (public) and
    `OtherParkGreat` (park B).
  - A park A member sees `ParkGreat` and `PubGreat` at "great" under the cap.
  - Signed-out users and outsiders see only `PubGreat`.
  - `OtherParkGreat` is never shown.
- **Phase 8 I2.** `battlegame-suggest.js` reuses an existing `root.BglSlots`, and its render contexts match D61. M1 (the
  `validDate` check in headcount) is visible in the code. I did not re-probe M2 to M6 beyond the passing suites.
- **Hand cuts.** Each cut was made in a detached worktree in the scratchpad, as the guide's cut procedure describes:
  1. delete the addition's files;
  2. delete its delimited blocks in the 4 shared files;
  3. for CA-07 and CA-09, drop its tables.

  | Cut | `php -l` on shared files | dangling refs (grep) | Unit on/off | Integration on/off | JS |
  |---|---|---|---|---|---|
  | CA-04 runner | clean | none | 829 OK | 399 OK | 665 OK |
  | CA-10 export | clean | none | 828 OK | 399 OK | 685 OK |
  | CA-07 feedback (table dropped) | clean | none | 826 OK | 398 OK | 682 OK |
  | CA-09 kit (table dropped) | clean | none | 823 OK | 400 OK | 683 OK |

- **Byte identity** (`Rev9BytesProbeTest.php`).
  - Pages rendered with `BGL_CA_OFF=1`:
    - game page as owner, outsider and park mate;
    - edit page;
    - index page, signed in and signed out.
  - Compared the `0f729a0^` worktree with HEAD. The only differences are fixture ids and random suffixes.
  - `Attendance_park.tpl` is unchanged.
  - `Addons` is `[]` when the flags are off.
- **Authz** (`Rev9AuthzProbeTest.php`).
  - Viewers: owner, park mate, outsider, signed-out, park officer, admin.
  - Games: private, public, park, removed and held.
  - Calls: pitch, feedback summary, export and card. Hidden games read the same as missing ones.
  - Slugs: a foreign slug is not found. A game's own slug works.
  - Collection and plan add of a private, held, removed or missing game: "Battle game not found."
  - Another user's plan get or update: "Plan not found."
  - Officers reading a shared plan see a hidden item as `{game_id:null, hidden:true, title:"A game you cannot see"}`.
  - Feedback by a non-logger: "That play is not in your log."
  - Kit save:
    - park mate gets 3, officer gets OK, signed-out read gets 3, missing park gets 1;
    - 60 rows OK, 61 refused.
- **Controller** (`Rev9AjaxProbeTest.php` and `xajax_driver.php`, in a child process with 5 viewers).
  - The driver emulates the fixed constructor. With the real constructor (the `asis` flag) every known action exits 255,
    which is B1.
  - Every write without the CSRF header gets status 3 with `csrf`. Reads are exempt.
  - Signed-out users get status 5 on login-required actions.
  - `owner_mundane_id`, `visibility` and `status` sent in POST are ignored.
- **XSS** (`xss.js`; Playwright and Chrome against static copies served from `127.0.0.1:18999`).
  - Data: hostile JSON stubbed in every field. The DOMPurify CDN request was aborted.
  - Pages: game, game as mate, edit, index, card, run, collections, collection, collection as outsider, plans, plan, kit.
  - Result: 0 executions and 0 injected `<img>`.
  - Pitch HTML is not inserted without DOMPurify.
  - Feedback taps appeared through the fetch wrap.
  - No horizontal overflow at 390px.
  - Server-rendered text is escaped (`&lt;` or `<`).
- **Runner** (`runner.js`, a node script against `battlegame-x-runner-core.js` and the UI's undo logic). Results are in
  I3 and I4. The winner logic is correct.
- **Migrations d to h.**
  - Each applied twice to `ork_test` without error.
  - All tables are InnoDB with `utf8mb4_uca1400_ai_ci`, the same as the core tables.
  - Letters are unique. Classification entries exist (`tools/ork-db/manifests/migration-classification.json5:139-143`).
  - DROP blocks are present.
  - Indexes cover the queries.

## Blocker

### B1. `Controller_BattleGameXAjax` never loads `Model_BattleGameX`

- **Where.** `orkui/controller/controller.BattleGameXAjax.php:70-75` (constructor) and `:112` (`gate()`).
- **Evidence.**
  - `Controller::__construct` calls `load_model($this->controller_class())`, which looks for `model.BattleGameXAjax.php`.
    That file does not exist.
  - The constructor then loads only `BattleGame`.
  - `gate()` does `$this->BattleGameX->on($feature)` on null. That is a fatal error, before any envelope is written.
  - The child-process driver with the real constructor exits 255 for every known action, with the flags on and with
    them off.
  - `tests/Integration/BattleGameXHintsTest.php:77` and `BattleGameFeaturesPagesTest.php:123` build the controller with
    `newInstanceWithoutConstructor()` and set the models by hand, so the suites stay green.
- **Fix.**
  1. In the constructor, after `parent::__construct(...)`, add `$this->load_model('BattleGameX');` before calling
     `gate()`.
  2. Add an integration test that runs the real constructor in a child process, the way
     `tests/Support/smart_court_endpoint_driver.php` does. Assert:
     - a read action returns status 0 when on;
     - it returns "Not available." with `BGL_CA_OFF=1`;
     - a write without the CSRF header returns status 3.
  3. Check `Controller_BattleGameX` (the page controller) the same way. Its pages rendered in my probe, but add a
     real-constructor smoke test for one route.

## Important

### I1. The card and runner GET forms drop `Route`

- **Where.**
  - `orkui/template/default/BattleGameX_card.tpl:38` ("Played as") and `:53` ("Layout").
  - `orkui/template/default/BattleGameX_run.tpl:17` ("Mode").
- **Evidence.**
  - Each form is `<form method="get" action="">` with no hidden `Route` field.
  - `UIR` is `index.php?Route=`, and a GET submit replaces the whole query string. The browser therefore requests
    `index.php?mode=…`, which is the home page.
  - There are no rewrite rules that would keep the path. (Confirmed in code. I did not submit the form in a browser.)
- **Fix.**
  - Set `action="<?= UIR_BASE or 'index.php' ?>"` and add `<input type="hidden" name="Route" value="BattleGameX/card/<id>">`
    (or `run/<id>`). Copy the pattern `BattleGame_index.tpl` already uses for its filter form.
  - Keep the slug as a hidden `s` input when the page was opened by slug.
  - Add a pages test asserting that each `bgx-modeform` has a `Route` input.

### I2. Plans can be shared into any park, and plan text is not profanity-checked

- **Where.** `system/lib/ork3/class.BattleGamePlan.php:363-382` (`cleanFields`), used by create (`:205`) and update
  (`:224`).
- **Evidence.**
  - `cleanFields` checks only that the park exists. It does not check that the owner belongs to it or may log there.
  - The read side (`:356`, `:57`) shows shared plans to every officer of `park_id`.
  - A probe had an outsider create a plan titled "BGLTEST spam fuck", shared to park A. It appeared in park A's
    officers' plan list.
  - Collections run `profanityErrors` on shared text (`class.BattleGameCollection.php:232`). Plans do not.
- **Fix.**
  1. When `$shared` is true, require
     `(new BattleGamePlay())->mayLogAt($uid, $parkId) || $parkId === home park of $uid`.
     Otherwise fail with "You can only share a plan with a park you play at."
  2. Keep sharing off for any other park, and allow storing an unshared `park_id` freely (it only sets the planning
     context).
  3. When the plan is shared, run `BattleGame::profanityErrors(['core' => ['title' => $title]])` and run it over each
     item note. Do the same when an update raises `shared` from 0 to 1.
  4. Add tests: an outsider sharing gets refused, and a profane shared title gets refused.

### I3. Runner undo re-fires alerts and counts paused time as played

- **Where.**
  - `orkui/template/default/script/battlegame-x-runner.js:70-83`: `history.push(Core.serialize(state))`, and `undo()`
    restores the whole snapshot.
  - `battlegame-x-runner-core.js:385-400` (`restore`).
- **Evidence** (node probe):
  - Score, cross a refresh alert, then undo the score. The snapshot's `fired` set has no `refresh:1`, so the next tick
    fires `refresh:1` again. `refresh:2` and `secret:1` fire again the same way.
  - Play 1 minute, pause 5 minutes, then undo the pause. The old `running: true` and `lastAt` come back, so the clock
    shows 6 minutes played.
- **Fix.**
  - Undo should reverse counters only. Restore `scores`, `vouchers`, `pools`, `players`, `winner`, `counts` and
    `nextCount` from the snapshot, and keep the current `phase`, `phaseMs`, `lastAt`, `totalMs`, `running`,
    `started`, `finished`, `fired`, `refreshN`, `pointsFired`, `secretNext` and `secretN`.
  - Alternatively, keep `pause`, `resume`, `start` and `next_phase` out of the undo history, and on restore merge
    `fired` as a union of the old and current sets.
  - Add `runner-core` tests for both cases.

### I4. Runner restore trusts field types; one bad value bricks the page

- **Where.** `battlegame-x-runner-core.js:390-391`. The 14 copied keys are taken as they are.
- **Evidence.**
  - `{phase: 0.5}` passes the range check at `:398`, because 0.5 is ≥ 0 and < length.
  - `clocks()` then reads `config.phases[0.5].sec`, which throws "Cannot read properties of undefined (reading 'sec')".
  - `save()` has already written the state back, so every reload throws again.
  - A `label` object in `counts` renders as "[object Object]".
- **Fix.**
  - In `restore`:
    - `phase` must be an integer in range (`Number.isInteger`), else 0;
    - `phaseMs`, `totalMs` and `createdAt` must be finite and ≥ 0, else 0;
    - `lastAt` must be finite or null;
    - `started`, `running` and `finished` must be booleans;
    - `players` must be `posInt` or null;
    - `winner` must be one of the config team ids, or null;
    - in `counts`, coerce `id` and `label` to strings.
  - In the UI, wrap the first `render()` in try/catch. On failure, clear the key and start fresh with a "The saved run
    could not be read" note.

## Minor

**M1. Pitch text is not profanity-checked.**
- Where: `class.BattleGamePitch.php:61` (`save`).
- Evidence: `pitch_md` and `teach_md` appear at the top of the public game page, but `save()` runs no
  `profanityErrors`. Collections and kit labels do run it.
- Fix: run `BattleGame::profanityErrors(['core' => ['summary' => $pitchMd . "\n" . $teachMd]])` when the game is not
  private.

**M2. Collection item notes are not profanity-checked.**
- Where: `class.BattleGameCollection.php:459` (`profanity` takes only the title and description) and `itemsSave`.
- Evidence: a probe saved a profane item note on a public collection.
- Fix: include every item note in the check whenever the collection is shared, both on save and when raising
  visibility.

**M3. Kit notes are not profanity-checked.**
- Where: `class.BattleGameKit.php:184`, which checks labels only.
- Evidence: a probe saved a profane note. Every signed-in user can read every park's kit.
- Fix: add `note` to the array passed to `profanityErrors`.

**M4. Note-only feedback rows count toward the 3-play threshold.**
- Where: `class.BattleGameFeedback.php:195-205` (`summary`).
- Evidence: 3 rows that hold only a note produced "Feedback from 3 plays" with no verdict, balance or minutes.
- Fix: add `WHERE (f.verdict IS NOT NULL OR f.balanced IS NOT NULL OR f.minutes IS NOT NULL)`, or count only rows that
  have at least one tap, before comparing with `MIN_PLAYS`.

**M5. `export` is not in `Controller_BattleGameX::ROUTES`.**
- Where: `controller.BattleGameX.php:14-28` and `:299`.
- Evidence: `export()` does call `requireFeature('export')`, so it is safe today. But the off-route pin test iterates
  over `ROUTES` and so never checks export. Deleting that guard would go unnoticed.
- Fix: add `'export' => 'export'` to `ROUTES`, inside the CA-10 block.

**M6. Feedback on the game page is done by wrapping `window.fetch`.**
- Where: `battlegame-x-feedback.js:128-140`.
- Evidence: the plan asked for a `play_logged` slot on the game page. The build replaces the global `fetch` and matches
  the URL with a regex. It works (seen in the XSS run), but it couples to a URL string and patches a global for every
  script on the page.
- Fix: in `battlegame-view.js`, after `play_log` succeeds, call
  `BglSlots.render('play_logged', {play_id, game}, host)`. Then delete the wrap.

**M7. The runner has no multi-tab handling and writes on every tick.**
- Where: `battlegame-x-runner.js:59` and `:400`.
- Evidence:
  - `save()` runs every 250ms through `afterChange`/`step`.
  - There is no `storage` listener, so two open tabs overwrite each other's run.
- Fix: save only after actions and phase events, not on idle ticks. Add a `storage` listener that reloads the state, or
  shows "This run is open in another tab".

**M8. Random only picks from the top 100 search rows.**
- Where: `class.BattleGameRandom.php:20` (`POOL = 100`).
- Evidence: in library mode, the weights apply only within the first 100 rows by search order, so older games can
  never come up in a large library.
- Fix: choose random offsets across the whole visible count, or document the limit in the guide.

**M9. The guide's "Creative additions" section is inaccurate in three places.**
- Where: `docs/battle-game-library-guide.md:202-226`.
- Evidence and fixes:
  - CA-01 promises "a QR code" on every card. It is drawn only for link holders, and for owners when a share link
    exists. Say so.
  - CA-02 says "how to teach it" is written for you. Teach text is author-only. Fix the sentence.
  - CA-08 describes the pool hint as "pools larger than the player count". The code flags a pool smaller than one life
    each. Reword it to match `BattleGameHints`.

**M10. There are no cut instructions, and the card link survives a cut.**
- Evidence:
  - Neither the guide nor the README says that a cut must also remove the addition's entry in
    `tests/Unit/BattleGameFeaturesCutTest.php`, its classification line in `migration-classification.json5`, and its
    `BGL_CA_*` flag in `config.dist.php` and `config.test.php`.
  - `battlegame-x-plan.js` links to `BattleGameX/card/` when `cfg.cards` is set. After CA-01 is cut, the flag constant
    remains, so the link can dangle.
- Fix:
  - Add a "Removing an addition" checklist to the README frame section.
  - Make `cfg.cards` come from `BattleGameFeatures::on('card')`, not from the constant directly.

**M11. Spec §17.3 wave A gaps.** Not built, and not recorded as deferred:
- the card has no CA-02 "In short" pitch;
- the runner has no "Shattered" pool state;
- the runner has no Domination "all points held" countdown;
- the plan run sheet lists links instead of concatenating the cards.

Either build them or add them to the build notes as deferred.

## Nit

- **N1.** Held games behave inconsistently for the holding park officer.
  - Pitch and card use `get()` / `mayReadHeld` and show the game.
  - Feedback summary and export use `canView(getRow)` and say "not found".
  - Pick one rule (likely `mayReadHeld` for all four).
- **N2.** `BattleGameFeedback::playOf` checks only the logger and `read_only`. A logger can still save feedback on a
  game that has since gone private. Add a `canView` check.
- **N3.** `pitch_get` returns the raw `PitchMd` to every viewer, not only the editor. Return the raw text only when
  `canEdit`.
- **N4.** `BattleGameCollection::get` passes a viewer that carries the collection's slug into the games'
  `visibleWhere`. This is harmless today because slugs differ, but clear the slug for the member query.
- **N5.** `BattleGamePlanCheck` never lists the first game's props as setup. Treat game 1 as a changeover from an empty
  field.
- **N6.** `safeSrc` in `battlegame-x-slots.js` and `battlegame-suggest.js` accepts absolute addon URLs only on the same
  origin. If `HTTP_TEMPLATE` points at a CDN or another host, addons are silently skipped. Allow the
  `HTTP_TEMPLATE` origin explicitly.
- **N7.** Export credits still carry `kingdom_id` and `park_id`, and teams and objectives keep internal ids. These are
  not private, but they mean nothing outside this ORK. Drop them, or replace them with names.

## Conformance gaps, ranked

1. B1: the whole Ajax side is unreachable in production.
2. I1: the card and runner forms are broken.
3. I2: cross-park plan sharing and unfiltered text.
4. I3 and I4: runner state corruption.
5. M1 to M3: profanity coverage is uneven across the new user text.
6. M11: wave A spec items not built.
7. M6: the fetch wrap, where the plan specified a slot.
8. M9 and M10: guide and README accuracy, and the cut procedure.

**Carried, not verified here:**
- Playwright e2e specs are never run.
- `CASTER_CLASS_NAMES` is unchecked.
- Production EXPLAIN has not been run.
- Docker DB migrations have not been applied.
- The real DOMPurify CDN load has never been exercised.

**Earlier deferrals still open:**
- Phase 8: "recently played" list; kingdom officer park pick (D59).
- Phase 6 editor gaps:
  - no red drop ghost;
  - `snapToElements` not wired;
  - no canvas or mask controls on free-grid layouts;
  - no bell glyph;
  - rebase is not drawn.
- No profanity check over layout text when raising to shared.
- Phase 10 is not built.

## Recommended fix list, in order

1. B1: load `BattleGameX` in the Ajax constructor, and add a real-constructor child-process test.
2. I1: add the `Route` (and slug) hidden inputs to the 3 forms, and add a pages test.
3. I2: restrict plan sharing to parks the owner plays at, and profanity-check shared plan titles and notes.
4. I3: make undo reverse counters only, and keep clocks and fired alerts.
5. I4: validate types in `restore`, and recover from a render failure.
6. M1 to M3: add profanity checks to pitch, collection item notes and kit notes.
7. M4: only rows with taps count toward the feedback threshold.
8. M5: add `export` to `ROUTES`.
9. M6: replace the fetch wrap with a `play_logged` slot call in `battlegame-view.js`.
10. M7: save the runner on change only, and handle the `storage` event.
11. M9 and M10: correct the guide, add the cut checklist, and make the card link depend on the flag.
12. M11: build the spec gaps or record them as deferred, then the nits.
13. Docker-only checks: run the migrations on the docker DB, run EXPLAIN on production-sized data, run the Playwright
    e2e suite, and test a real DOMPurify load.
