# Battle game library, phase 5: review findings

Reviewer: Opus. Scope: commits `013f840^..4a0aedb` on `feature/battle-game-library`. That is 13 commits: the
phase 3-4 review fixes (`013f840`), phase 5 (`4e33938` tables and catalogue, `0085f1f` validator and fixtures,
`64fb387` map core, `ee791ba` BattleGameField, `ddafc02` JSON actions and pages, `22c319d` renderer, `7afaf5d`
store, `46c500e` editor, `2e78152` export, `e25e941` list and pages, `86c7c93` editor polish) and the guide and
build notes (`4a0aedb`). I read them against the phase 5 plan, the README (authoritative, D21 to D36), the build
notes and the phase 3-4 review. I changed no source file. All probes ran from the session scratchpad against
`ork_test`; the fixtures' teardown removed their rows.

## Verdict

No blockers. One important finding:

- **I1.** The stale check in `saveDoc` can never fire in phase 5, so two managers editing the same field
  silently overwrite each other (lost update). Park and kingdom fields have several managers by design, so this
  is the normal case, not an edge case. It must be fixed before phase 6, because layouts will pin versions and
  the fix changes what `get` returns and what the store posts.

Everything else I probed holds:

- **Validator parity (PHP vs JS).** 0 differences on mostly-valid fuzz (15,000 docs, about 7,100 valid):
  errors, warnings, summary and clean doc all identical. Heavy-mutation fuzz (16,000 docs) differs only in which
  codes are reported when both sides reject, all traced to `{}` vs `[]` (m3 below). Geometry helpers
  (`isSimplePolygon`, `rasterizeArea`, `edgeSamples`) 0 differences on 4,000 random shapes.
- **Visibility and manage agreement.** 120 random field rows (owners, visibility, scope, status, slugs, holds)
  × 13 viewers: `listFor('all')` = `canViewField`, `listFor('mine')` = `administers`, `get()` =
  `canViewField || mayReadHeld`. 0 mismatches.
- **IDOR / hidden = missing.** 16 field actions × 5 non-admin viewers on a missing id, a private field and a
  deleted field: responses byte-identical (0 differences). Non-managers of a public field get Status 3 on every
  write; older versions are not found for them.
- **XSS.** Headless Chrome on the real controller and templates with payloads in every free-text field (name,
  notes, address, change note, rule notes and value text, nogo names and notes, element names and notes, labels,
  activity persona and detail, owner labels, refused-save error): `window.__x` stayed 0, no `<img>`, no `on*`
  attributes on the field page (manager and mate), editor, list, popups, legend, history, clone dialog, save
  state and panel inputs. The SVG download parses with 0 script, foreignObject, img or `on*` attributes; the PNG
  download is valid; the print sheet carries no markup.
- **Concurrency.** 2×40 `saveDoc`, 40 `setRules`, 2×20 `cloneField`, 40 `updateMeta` in parallel, three runs:
  0 failures, no deadlocks, no duplicate rule or version rows. `BattleGameConcurrencyTest` passed twice.
- **Phase 3-4 fixes.** I1, I2 and M1 to M5 verified (section below).

## How I verified

- `npm run test:js`: 502/502 pass.
- PHP unit suite (`--testsuite unit`): 2262 tests, 6 errors, 34 failures. The brief quoted a baseline of 23
  failures. None of the 34 is a battle game test (they are in Abbreviation, AdminDashboard,
  AuthorizationWhoAmI, AuthorizeClientLabel, AwardOptionGroups, EventEmbed, ModelEventMergeSeam,
  ModelPlayerCache, PlayerScrollRecipients, QualTestScore, ScrollExcluded, ScrolleryPrint, ServerHealthStats,
  SessionCap, SurveyResultsPairwiseTableCss). The battle game unit files alone: OK, 639 tests. I did not chase
  the 23 vs 34 gap; it is outside this scope and looks environmental (clock and cache dependent tests).
- All `BattleGame*Test` integration files: OK, 228 tests, 1,777 assertions. The first run had 7 FULLTEXT
  failures; `OPTIMIZE TABLE ork_battlegame; OPTIMIZE TABLE ork_battlegame_field;` fixed them, as the build
  notes say.
- MariaDB was down after the container restart. I started it per README §2 (`mariadbd --user=mysql
  --port=19307 --bind-address=127.0.0.1`); `ork_test` was intact.
- Probes (scratchpad only): parity fuzzers (two generators, seeded mulberry32), PHP and JS validator drivers and
  a comparer; geometry comparer; a permissions probe test (manage matrix, ex-officer, random agreement, IDOR,
  holds, versions); a concurrency worker; a phase 3-4 fix probe; a render test that writes the real pages with
  hostile data plus a Puppeteer driver.

## Findings

### Important

**I1. Lost update: the stale check never fires, so concurrent managers overwrite each other.**
`system/lib/ork3/class.BattleGameField.php:748-757`, `orkui/template/default/script/battlegame-map/bgm-store.js`
(posts `version`), `bgm-editor.js:100-104` (`send()`).

`saveDoc` locks the row and compares the posted `loadedVersion` with `current_version`. But in phase 5
`current_version` changes only when the current version is pinned (line 756), and `pinnedVersions()` always
returns `[]`. So every save overwrites version 1 in place, `current_version` stays 1, and every editor still
posts 1. Evidence:

- Two managers (park officer and kingdom officer of a park-owned field) both load version 1, both save
  different docs: both get Status 0, Version 1; the second doc wins with no warning.
- The concurrency worker: 80 parallel saves all posting `loadedVersion` 1: all 80 succeeded.
- `testConcurrentStaleCheckHoldsUnderTheRowLock` only passes because it sets `current_version = 5` by hand,
  which phase 5 never does.

The plan's rule ("stale if current_version != loadedVersion") was meant to catch this, but it can't while
saves overwrite in place.

Fix: add a revision counter.
1. Migration: `ALTER TABLE ork_battlegame_field ADD rev INT UNSIGNED NOT NULL DEFAULT 1` (fold it into the
   phase 5 migration if that is not deployed past local `ork_test`, else a new dated migration; update the
   schema dump the tests load).
2. `saveDoc(int $id, int $uid, string $rawDoc, int $loadedRev, string $note = '')`: select `rev` in the
   `FOR UPDATE` at line 748, refuse with `Stale => true` when `rev != $loadedRev`, and on success
   `UPDATE ... SET rev = rev + 1` in the same transaction. Return `Rev` alongside `Version`.
3. `get()` returns `Rev`; the field page and editor bootstrap pass it to `BgmStore`; the store posts `rev` and
   adopts the returned `Rev` after each save (keep posting it through the one-in-flight queue so a chained save
   carries the new value).
4. The AJAX `field_save` action reads `rev` instead of (or in addition to) `version`.
5. Tests: replace the hand-set `current_version = 5` test with two real loads then two saves (second gets
   `Stale`), and a concurrency test where N workers post the same rev and exactly one succeeds. Keep the
   `current_version` check too if you like, but `rev` is the one that matters.

Should `updateMeta` and `setRules` also bump `rev`? Not needed for correctness (they do not touch the doc), so
leave them.

### Minor

**m1. `release()` says "Field not found." to a manager who can see the row.**
`class.BattleGameField.php:1249-1272`. A park-owned field held at kingdom level: the park officer (a manager who
can read the field) calls release and gets "Field not found." The README envelope rule is Status 3 for a visible
row the caller may not act on. Fix: when `canViewRow || mayReadHeld` is true for the caller but `canRelease`
is false, return the Status 3 "Only a … officer can release this hold." message; keep not-found only for callers
who cannot see the row. Add a test.

**m2. Validator error list is unbounded (response amplification).**
`class.BattleGameMap.php` `docRefusal` / validator. A 160 KB doc with 80,000 bad layer entries produces a
refusal that lists 80,000 errors: a 2,068,923-byte response line. Fix: stop collecting after 50 errors (both
PHP and `bgm-core.js`, to keep parity) and append one `too_many_errors` entry; add a shared fixture.

**m3. `{}` and `[]` are interchangeable in PHP but not in JS.**
`class.BattleGameMap.php:78-86` (`isList` / `isObj` both accept an empty array, because `json_decode(..., true)`
turns `{}` into `[]`). PHP accepts `labels: {}`, `nogo: {}` and a label `at: {"0":1,"1":2}`; JS rejects them with
`bad_value` and stops early. This is the only class of difference the mutation fuzz found. It is harmless in
direction (the server stores its own canonical clean doc), but the two twins are meant to agree. Fix: decode
with `json_decode($raw, false, ...)` (objects as `stdClass`) inside the validator, or pre-scan the raw string, so
`isList` rejects objects; add fixtures for the three cases.

**m4. A lone surrogate in text passes JS, fails PHP with a generic message.**
`bgm-core.js` `decode` / text checks vs `class.BattleGameMap.php:27-47`. A label `"\ud800"` is valid in the
editor; PHP's `json_decode` returns `bad_json`, so the save is refused with "That map could not be read." Fix:
in `bgm-core.js` text validation, reject strings matching `/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?:^|[^\uD800-\uDBFF])[\uDC00-\uDFFF]/`
with a `bad_text` error, so the editor refuses the edit before it reaches the server. Optionally map PHP's
`JSON_ERROR_UTF16` to the same `bad_text` code with a clearer message. Add a fixture.

**m5. Two editor commits bypass the `newProblems` guard.**
`bgm-editor.js:709-711` (canvas resize apply) and `bgm-editor.js:574` (`deleteSelection`). Every other commit
path (panel, paste, nudge, tools) runs `newProblems` first; these two commit straight to the store. A resize that
crops away all playable cells commits, the store saves, and the server refuses (the store keeps the doc, so
nothing is lost, but the user sees a refusal instead of "Not done: …"). Fix: route both through the same guard
as `pasteClip` (lines 592-609): compute the candidate doc, `flash('Not done: ' + problems[0])` and return if
`newProblems` is non-empty. `Core.resizeCanvas` (`bgm-core.js:849-903`) could also refuse a crop that empties
the playable area.

**m6. `newProblems` compares errors by code only.**
`bgm-core.js:596-601`. If the doc already has one `nogo_overlap` error, a second, new `nogo_overlap` passes the
guard. The server still validates on save (`checkDoc` in `saveDoc`), so this cannot store a bad doc, but the
guard's promise ("no edit adds a problem") does not hold. Fix: key by `code + '|' + (e.path || '') + '|' +
(e.id || '')`, or compare counts per code.

**m7. Profanity check skips some shared text.**
`class.BattleGameField.php` `profanityRefusal` / `documentTexts`, `setVisibility` (893), `setShareLink` (981),
`setRules` (825). Sharing a field checks the doc texts but not address, notes, rule notes or rule value text;
`setRules` on an already shared field checks nothing. Games check all their shared text. Fix: include address,
notes and every rule `note` / `value_text` in the texts checked by `setVisibility` and `setShareLink` when the
target is not private, and run the same check in `setRules` and `updateMeta` when the field is not private.
Tests for each.

### Nits

**n1. JS `decode` throws on deep nesting.** `bgm-core.js:55-64, 278-288`. `depthOf` recurses before the depth
cap, so 130,000 levels throw an uncaught `RangeError`. PHP returns `too_deep`. The browser never calls `decode`
on untrusted input today (only on server-sent JSON), so it is a nit. Fix: make `depthOf` iterative or bail out
once depth exceeds the cap.

**n2. `moveElements` does not narrow `leader.to`.** `bgm-core.js:814-846` narrows only `at`. The guard blocks
the bad result, so the user sees "Not done" where a move could have succeeded. Fix: move `leader.to` points with
the element.

**n3. `pasteElements` keeps `leader.to_element` pointing outside the clip.** The pasted copy points at the
original element. Fix: drop the reference (or remap it) when the target is not in the clipboard.

**n4. No `lostpointercapture` / `pointercancel` cleanup in tools.** `bgm-tools.js:624-716`. If a pointer is lost
without `pointerup`, its entry stays in the pointer map and the next single touch is treated as a two-finger pan.
Fix: on `lostpointercapture` and `pointercancel`, delete the entry and end any gesture.

**n5. Field page offers "park" visibility for a kingdom-owned field.** `BattleGame_field.tpl` visibility select.
The domain refuses it with a clear message, so no harm. Fix: offer only the scopes the owner can use.

**n6. Retired parks drop out of kingdom-officer management.** `class.BattleGameField.php:261-283`
(`officerParkIds` uses only active parks). A retired park's fields can't be managed by its kingdom officers
(only admins). Fix: include retired parks, or document the choice in the README.

**n7. Manage check before the lock.** `updateMeta` (786) and `saveDoc` (728) check `canManage` before taking
`FOR UPDATE`; a concurrent `transfer` can change the owner in between. Fix: re-check manage rights on the locked
row (the `SELECT ... FOR UPDATE` at 748 can return the owner columns), and lock in `updateMeta`.

### Behaviour I checked and found as designed

- **Manage matrix.** Park officer manages its park's fields only; a kingdom officer manages its parks', its
  principalities' parks' and its principality's fields; a principality officer manages its own scope, not the
  parent's. A read-only officer gets the field but `can_manage` false and Status 3 on save. Park-mates, other
  parks' officers and admins without officer rights don't see private org fields. Ex-officers (auth rows
  removed) lose both reading and `mine`.
- **Holds.** Park officer unshare works; owner raise and link-on are refused (Status 3); owner and officer
  clone of a held field: Status 3 with the hold message; park-mate clone: not found. Kingdom officer unshare of a
  principality-scope field sets level `parent`; the principality officer can neither read nor release it; the
  kingdom officer releases it. Admin unshare of a private field: not found (the D21 deviation carries over). A
  manager may delete a held field (allowed).
- **Versions.** Older versions are readable by managers only; non-existent versions are not found. Clone copies
  the current version only (after a pinned v2, the clone has 1 version with the v2 doc), plus rules, as the build
  notes say.
- **JSON limits.** `docOrError` caps bytes before decode; PHP handled a 260 KB, 130,000-deep doc (`too_deep`),
  400 polygons × 50 points (valid), 80,000 bad layers and 3,900 runs with 30 nogo zones in 0.33 s total.
  Depth: 8 containers accepted, 9 refused, on both sides. BOM and trailing garbage: `bad_json` both. U+FEFF and
  U+0085 are not trimmed by either (consistent).
- **CSRF exempt list** adds only the read actions `field_list`, `field_get`, `field_owners`.

### Phase 3-4 fixes (games)

- **I1** (copy around a hold): owner and officer copy of a held game: Status 3; park-mate: not found. Verified.
- **I2** (admin hold release): the admin held scope lists admin-held games; a park officer can't release an admin
  hold (not found); the admin reads and releases. Verified.
- **M1**: while held, the owner's `can_copy`, `can_save`, `can_unshare` and `can_moderate` are all false; the
  officer has `can_release` true and `can_unshare` false. Verified.
- **M4**: save via a share link is refused with the planned message. Verified.
- **M5**: the guide has the Copy and save, Park and kingdom pages, For officers, For ORK admins and Fields
  sections. Verified.
- **Deviation** (admins can't hold private games): admin unshare of a private game returns not found; a non-admin
  held scope returns 0. Verified.
- `BattleGameConcurrencyTest`: OK (3 tests), twice.

## What phases 6 to 10 must adapt to

- Land **I1** (`rev`) first: layouts will pin versions, and the store and `get` contract change.
- `pinnedVersions()` and `onRulesChanged()` are protected stubs (the class is not final); `pinned_by` is always
  0 and `LayoutsAffected` is always 0 until phase 6 overrides them inside the caller's transaction.
- Clone copies only the current version plus rules; phase 6's `copyLayouts` / `layoutRefsCleared` seams are as
  the build notes describe.
- Activity uses `copy` and `transfer`; the moderation subject is `field`.
- If m2 adds `too_many_errors`, add it to the shared fixtures so phase 6's layout validator follows.

## Environment and stray files

- `git status`: clean. No stray files in the repo.
- Outside the repo the builder left `/commit.sh` (333 bytes, a commit helper), `/phpcache/test-results`
  (73,798 bytes) and an empty `/map` directory. I left them as they are.
- FULLTEXT tests need `OPTIMIZE TABLE ork_battlegame; OPTIMIZE TABLE ork_battlegame_field;` on a fresh
  `ork_test`.
