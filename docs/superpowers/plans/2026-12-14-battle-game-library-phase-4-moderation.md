# Battle Game Library, Phase 4: Moderation — Implementation Plan

> **For agentic workers:** read `docs/superpowers/plans/2026-12-14-battle-game-library-README.md`
> first (binding), then this plan, then the spec sections named. Steps use `- [ ]`. One commit per task.

**Goal:** Officers of a game's scope can unshare it (with a reason) and release that hold later; ORK admins
can remove and restore games; owners see why their game was unshared; owners and moderators see the game's
sharing history; admins have a "Removed" tab.

**Architecture:** All rules live in `BattleGame` (`canModerate`, `unshare`, `release`, `remove`, `restore`,
`activity`). Holds use the `hold_*` columns created in phase 1 (`hold_level` per README D6). Phase 2 already
refuses sharing while a hold is set. The JSON actions take a `subject` parameter (`game` now; `field` answers
"Not available." until phase 5).

**Spec:** §4 (moderation calls), §9.2, §9.3 (actions table), §11.1 (permissions), §15, §16 item 4.

## Prerequisites

Phase 2 complete (phase 3 recommended first). README §2 environment ready.

## Global constraints

README §3 to §6. `CSRF_EXEMPT` becomes `['get', 'preview_md', 'search', 'tags', 'activity']`. No migration.
Admins and officers never edit content (no new write path touches content columns).

## Review focus

1. Who may act: officer of the **row's** scope (snapshot columns), never the owner's current home.
2. Release respects `hold_level` (README D6).
3. A held game cannot be re-shared or linked (phase 2 checks; re-test here).
4. Removed games are invisible to everyone but admins, including the owner (spec §6.4 rule 1).

---

## Task 1: Domain rules

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php`
- Create: `tests/Integration/BattleGameModerationTest.php`; Modify: `tests/Unit/BattleGamePureTest.php`

```php
public function canModerate(int $uid, array $row): bool;               // README §5.7
/** Pure: the hold level this viewer would place on this row, or null when they may not unshare it. */
public static function holdLevelFor(array $row, array $viewer): ?string;
/** Pure: may this viewer release this row's hold? */
public static function canRelease(array $row, array $viewer): bool;
public function unshare(int $gameId, int $uid, string $reason, string $subject = 'game'): array;  // Status, Visibility 'private', Status 'active'
public function release(int $gameId, int $uid, string $subject = 'game'): array;
public function remove(int $gameId, int $uid, string $reason, string $subject = 'game'): array;
public function restore(int $gameId, int $uid, string $subject = 'game'): array;
/** Sharing and moderation history, newest first: [{action, detail, at, by: {id, persona}}]. Owner and moderators only. */
public function activity(int $gameId, int $uid): array;                // Status, Rows
```

**Rules:**

- `subject !== 'game'` → Status 1 "Not available." (phase 5 handles `field`).
- **`holdLevelFor($row, $viewer)`** (pure): row `status = 'active'`. For `visibility = 'park'`: `scope_park_id`
  in `officer_park_ids` → `'park'`; else `scope_kingdom_id` in `officer_kingdom_ids` → `'kingdom'`. For
  `visibility = 'kingdom'`: `scope_kingdom_id` in `officer_kingdom_ids` → `'kingdom'`. Otherwise (including
  `public` and `private`) `is_admin` → `'admin'`, else null. The owner gets null for their own game unless
  they are also an officer or admin as above (an officer may unshare their own game; it is harmless).
- **`canRelease($row, $viewer)`** (pure): `hold_by` non-null and: `is_admin`; or `hold_level = 'park'` and
  (`scope_park_id` in `officer_park_ids` or `scope_kingdom_id` in `officer_kingdom_ids`); or
  `hold_level = 'kingdom'` and `scope_kingdom_id` in `officer_kingdom_ids`. `'admin'` holds: admins only.
- **`canModerate($uid, $row)`**: `holdLevelFor($row, viewer($uid)) !== null || canRelease($row, viewer($uid))`.
- **`unshare`**: row exists; `canView` for the caller **or** the caller is admin; else not found. `holdLevelFor`
  null → Status 3 "You can't unshare this game." (only when the caller can view it; else not found). Reason:
  trimmed, 1..`reason_chars` (mb) → else Status 1 `Errors['reason']` "Say why, for the owner (up to 300
  characters)." Row already private with a hold → Status 1 "This game is already unshared." Transaction:
  `visibility = 'private'`, `share_slug = NULL` (README D7), `hold_by = uid`, `hold_at = now`,
  `hold_reason = reason`, `hold_level = level`; scope snapshot kept; activity `unshare` with detail = reason;
  commit.
- **`release`**: row exists and `hold_by` non-null; `canRelease` else not found (the row is private now, so
  others cannot see it; answer as missing). Transaction: clear the four hold columns; visibility stays private
  (the owner re-shares if they want); activity `release`.
- **`remove`**: admin only (else not found for hidden rows, Status 3 for rows the caller can view);
  `status = 'active'` required (a deleted game is the owner's own choice: Status 1 "Only active games can be
  removed."); reason as above; transaction: `status = 'removed'`, `share_slug = NULL`; activity `remove` with
  the reason. If the game is a lineage root, recount its `copy_count` is unaffected (it counts children);
  if it is a child, recount its root's `copy_count` (phase 3's statement, which excludes removed rows).
- **`restore`**: admin only; `status = 'removed'` required (Status 1 "Only removed games can be restored.");
  `status = 'active'`; activity `restore`; recount the root's `copy_count` as above.
- **`activity`**: row exists; caller is the owner, an admin, `canModerate`, or (for a held row) `canRelease`;
  else not found. Rows from `ork_battlegame_activity WHERE subject_type = 'game' AND subject_id = id ORDER BY
  created_at DESC, activity_id DESC LIMIT 100`, joined to `ork_mundane.persona`.
- **`get` additions**: `hold` = `null` or `{level, reason, at, by_persona, scope_label}` — shown to the owner
  and to anyone who `canRelease`; `can_moderate`; `can_release`; `can_remove` (admin, active);
  `can_restore` (admin, removed). An admin may `get` a removed or deleted game (rule 1); the payload then has
  `status`.
- **`search`**: `scope = 'removed'` (accept it in `normalizeFilters`) → for admins only:
  `g.status = 'removed'` and no `visibleWhere`; for anyone else `0 = 1`.

- [ ] **Step 1: Failing tests** (pure: `holdLevelFor` and `canRelease` matrices — park officer, kingdom officer of
  the row's kingdom, kingdom officer of another kingdom, principality officer for a row scoped to its parent
  kingdom (not an officer of it → null), admin, owner, plain player; for each of park, kingdom, public,
  private rows).
  Integration (`BattleGameModerationTest`, phase 2 org fixture): park officer unshares a park-shared game →
  private, slug cleared, hold set with level `park`, activity row with the reason; the owner `get`s it and
  sees `hold.reason`; the owner's `setVisibility(park)` and `setShareLink(on)` are refused; a different park's
  officer cannot unshare (not found) or release; a kingdom officer of K can release a `park` hold; a park
  officer cannot release a `kingdom` hold; only an admin can release an `admin` hold; after release the owner
  can share again; empty reason refused; 301-character reason refused; a plain player gets not found on every
  action; admin removes → owner `get` → not found; library search for the owner no longer lists it; admin
  `search(scope=removed)` lists it; restore → visible again; removing a deleted game refused; restoring an
  active game refused; `activity` visible to owner and moderator, not found for others; subject `field` →
  "Not available.".
- [ ] **Step 2–4:** run, implement, run.
- [ ] **Step 5: Commit** `Battle games: officer unshare and release, admin remove and restore, activity history`.

---

## Task 2: Endpoints and UI

**Files:**
- Modify: `orkui/model/model.BattleGame.php` (delegates `can_moderate`, `unshare`, `release`, `remove`, `restore`, `activity`)
- Modify: `orkui/controller/controller.BattleGameAjax.php`, `orkui/controller/controller.BattleGame.php`
- Modify: `BattleGame_game.tpl`, `BattleGame_index.tpl`, `script/battlegame-view.js`, `style/battlegame.css`
- Modify: `tests/Unit/BattleGamePureTest.php` (pinned list), `tests/e2e/battle-game-library.spec.ts`

**Actions:** `unshare {id, reason, subject}` / `release {id, subject}` / `remove {id, reason, subject}` /
`restore {id, subject}` (login + CSRF) → `{status:0, visibility, status}` (the game's status under the key
`game_status` to avoid clashing with the envelope: `{status:0, visibility:'private', game_status:'active'}`);
`activity {id}` (login, CSRF-exempt) → `{status:0, rows}`. `subject` defaults to `game`; any other value than
`game`/`field` → `{status:1, error:'Bad request.'}`.

**Game page:**
- **Hold banner** (owner, and anyone with `can_release`): `<div class="bgl-hold" role="status">`: "An officer
  of {scope_label} unshared this game on 14 Dec 2026." / for admin holds "An ORK admin unshared this game on …",
  then the reason (escaped text, not Markdown), then for the owner "It stays private until they release it."
  and for a releaser a **Release** button (`orkConfirm({title:'Release this game?', body:'The owner will be
  able to share it again.', confirmLabel:'Release'})`).
- **Moderation menu** (when `can_moderate` and not the owner-only view): **Unshare** opens a small themed dialog
  with a required reason `<textarea maxlength="300">` and Cancel / Unshare buttons, built with `createElement`
  and trapped with `orkDialogTrap` from `orkui.js` (read its docblock around the `orkConfirm` helpers; there is
  no prompt helper, and native `prompt()` is banned). Admins also get **Remove** (same dialog, danger
  styling) or **Restore** (orkConfirm) depending on status.
- **History** (`<details class="bgl-history">`, owner and moderators): loads `activity` on first open; lists
  "14 Dec 2026 · Dex · Shared with park → kingdom" style lines (map `action` to words: create "Created", copy
  "Copied from #id", delete "Deleted", visibility "Changed who can see it: …", link_on "Turned on the share
  link", link_off "Turned off the share link", link_regen "Made a new share link", unshare "Unshared: <reason>",
  release "Released the hold", remove "Removed: <reason>", restore "Restored"), all via `textContent`.
- Share panel disabled with the hold text when `hold` is set (phase 2 left the hook).
- Removed game seen by an admin: a "Removed" badge at the top.

**Library:** admins get a **Removed** tab (`scope=removed`). Cards there show "Removed" and link to the game.

- [ ] **Step 1:** Pinned list → `['get','preview_md','search','tags','activity']` (test first, fails).
- [ ] **Step 2:** Implement actions, delegates, page and scripts. `php -l`, `node --check`, the alert/confirm grep.
- [ ] **Step 3:** Ajax integration cases: unshare body, activity rows hidden from a plain player (not found),
  `subject=bogus` → bad request.
- [ ] **Step 4:** e2e additions: `loulee` (park officer of Felfrost) unshares `Dex_FF`'s park-shared game with
  a reason; `Dex_FF` sees the banner with the reason and the share panel disabled; `loulee` releases it; `Dex_FF`
  can share it again. (Admin remove/restore is covered by integration tests only; never sign in as `admin` in a
  browser.)
- [ ] **Step 5:** Full checks (README §9). **Step 6: Commit** `Battle games: moderation UI, hold banner, history, removed tab`.
- [ ] **Step 7: Push** `git push origin feature/battle-game-library`.

## Acceptance criteria

1. Park and kingdom officers of a game's scope can unshare it with a reason; nobody else can (not found).
2. The hold blocks re-sharing and links until released by someone allowed for its level.
3. Admins remove and restore; removed games vanish for everyone else, owner included.
4. Owners see the reason; owners and moderators see the history; others cannot fetch it.
5. `subject=field` answers "Not available." (phase 5 fills it).
6. All tests pass; e2e written.

## Risks

- **The row is private after unshare**, so `canView` fails for the officer who placed the hold: `release`
  and `activity` must use `canRelease` / `canModerate`, not `canView`.
- **Officer sets** come from `viewer()`; a stale per-request cache is fine (one request), but tests that change
  authorization mid-test must use a fresh `BattleGame` instance.
- **Admin detection** uses `HasAuthority(uid, AUTH_ADMIN, 0, AUTH_ADMIN)`; the e2e accounts must not be used to
  test it in a browser.

## Spec deviations in this phase

README D6 (hold level and who releases), D7 (unshare clears the link; held games cannot be linked), D20
(`link_regen`). Also: release leaves the game private (the owner decides whether to share again), `remove`
requires an active game and `restore` a removed one, and the action response carries the game status as
`game_status`.
