# Battle Game Library, Phase 3: Copy and save — Implementation Plan

> **For agentic workers:** read `docs/superpowers/plans/2026-12-14-battle-game-library-README.md`
> first (binding), then this plan, then the spec sections named. Steps use `- [ ]`. One commit per task.

**Goal:** A player copies any game they can see into a private game of their own (with lineage and a
credit line that never leaks a hidden parent), bookmarks games in a Saved tab, sorts the library by copies
and saves, reaches a park's or kingdom's games from that park or kingdom page, and prints a game cleanly.

**Architecture:** `copy()` is one transaction in `BattleGame`, with id remapping for child rows and the
`copyLayouts` seam (README §5.12) for phase 6. Saves are rows in `ork_battlegame_save` (created in phase 1's
migration) with a denormalized `save_count`. The library gains `scope=saved` and two sorts. Scope routes are
the same library page with a fixed scope.

**Spec:** §4 call 8 (credit line), call 14 (limits); §9.2 (`copy`, `creditLine`, `save`, `unsave`); §9.3
(routes `index/Park/{id}`, `index/Kingdom/{id}`, actions `copy`, `save`, `unsave`); §11.1, §11.4 (IDOR,
leaks); §15; §16 item 3.

## Prerequisites

Phase 2 complete. README §2 environment ready.

## Global constraints

README §3 to §6. `CSRF_EXEMPT` does not change in this phase. No migration.

## Review focus

1. `copy` checks `canView` (with the presented slug) on the **source** before reading anything, and writes
   the copy private with no slug, new owner, fresh counts.
2. Child references (`team_id` on roles, objectives, restrictions, zones) point at the copy's own teams.
3. The credit line names a parent only when the current viewer may view it.
4. Counts stay correct under repeated save/unsave (recount, never `+1` blind).

---

## Task 1: `copy` and the credit line

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php`
- Create: `tests/Integration/BattleGameCopyTest.php`; Modify: `tests/Unit/BattleGamePureTest.php`

```php
/** Status, Id | Status 1 not found | Status 3 read-only | Status 1 limit messages. */
public function copy(int $gameId, int $uid, ?string $slug = null): array;
/** Seam, README §5.12. Runs inside the caller's transaction. */
public function copyLayouts(int $fromId, int $toId, array $maps): bool { return true; }
/**
 * Pure. null when the game has no parent. Otherwise ['text' => string, 'game_id' => ?int]:
 * visible parent → "Copied from “<title>” by <persona>" with game_id; hidden or gone → "Copied from another game" with game_id null.
 */
public static function creditLine(?array $parent, bool $parentVisible): ?array;
```

**`copy` rules:**
1. `enabled()`; `uid > 0` (else Status 5 at the controller); viewer not `read_only` → Status 3 "Your account
   can't copy battle games right now."
2. Source row: `getRow`; must exist and `canView($row, viewer($uid, $slug))`; else not found. Status must be
   `active` (implied by `canView` for non-admins; an admin copying a removed game is refused too:
   "Battle game not found.").
3. Limits exactly as `create` (active count and the 24-hour count include copies; same messages).
4. Transaction:
   - Insert the core row: every `CORE_FIELDS` column copied, plus `total_min`, `total_max`, `anchored_props`;
     `owner_mundane_id = uid`; `visibility 'private'`; `scope_* = 0`; `share_slug NULL`;
     `parent_id = source id`; `root_id = source.root_id ?? source.id`; counts 0; `status 'active'`; hold columns
     NULL; `rev 1`; `created_at = updated_at = now`; `published_at NULL`. Title unchanged.
   - Children: for each list in phase 1's write order, `SELECT` the source rows ordered by `sort`, insert copies
     with `battlegame_id = new id`, building `$maps['team'][old] = new`, `$maps['objective']`, `$maps['zone']`
     (and the other lists' maps, unused). Every `team_id` column in roles, objectives, restrictions, zones is
     remapped through `$maps['team']` (an unmapped id becomes NULL). Copy modes, purposes, tags. Credits are
     copied as they are (the original authors stay credited).
   - `copyLayouts($sourceId, $newId, $maps)`; false → abort.
   - Root count: `UPDATE ork_battlegame SET copy_count = (SELECT COUNT(*) FROM ork_battlegame c WHERE c.root_id = {root} AND c.status <> 'removed') WHERE battlegame_id = {root}` (MariaDB allows the subquery
     against the same table only through a derived table: write it as `… = (SELECT n FROM (SELECT COUNT(*) AS n
     FROM ork_battlegame WHERE root_id = {root} AND status <> 'removed') x)`; verify on the local DB).
   - Activity on the **new** game: `copy` with detail `"from #<source id>"`.
   - Commit. Response `Id`.
5. `get()` gains `credit`: when `parent_id` is set, load the parent row; `creditLine($parent, $parent && canView($parent, $viewer))`.
   Also `can_copy` (signed in, not read-only, viewable) and `can_save` (`can_copy` and not the owner), `saved`.
6. Cards: `copy_count` is the row's own column (non-zero only on roots).

- [ ] **Step 1: Failing tests** (`BattleGameCopyTest`, fixture):
  - copying a park-shared game as a park-mate → Status 0; the copy is private, owned by the copier, no slug,
    `parent_id`/`root_id` set, `rev 1`; every child list has the same number of rows and the same values
    (compare field by field, excluding ids); role, objective, restriction and zone `team_id`s point to the
    **copy's** team ids (no source team id appears in the copy); root `copy_count` = 1;
  - a copy of the copy: `root_id` = the original; original's `copy_count` = 2; the middle game's stays 0;
  - copying a private game of another player → not found; copying by slug as an outsider → Status 0; with a
    wrong slug → not found;
  - suspended copier → Status 3; daily limit reached → refused;
  - forced failure (rename `ork_battlegame_zone` as in phase 1's rollback test) → Status 1, no new game row,
    `copy_count` unchanged;
  - `get` on the copy as its owner: `credit.text` names the parent and persona; after the parent goes private,
    `credit.text` = "Copied from another game" and `game_id` null;
  - unit `testCreditLine` (null parent → null; visible; hidden).
- [ ] **Step 2–4:** run, implement, run.
- [ ] **Step 5: Commit** `Battle games: copy with lineage, id remapping and credit line`.

---

## Task 2: Saves, the Saved tab, sorts

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php`
- Create: `tests/Integration/BattleGameSaveTest.php`; Modify: `tests/Integration/BattleGameSearchTest.php`, `tests/Unit/BattleGameSearchPureTest.php`

```php
public function save(int $gameId, int $uid, ?string $slug = null): array;    // Status, Saved true, SaveCount
public function unsave(int $gameId, int $uid): array;                        // Status, Saved false, SaveCount
```

- `save`: signed in; not read-only (Status 3 "Your account can't save battle games right now."); `canView`
  with slug else not found; owner → Status 1 "This is your own game; it's already in Mine." Transaction:
  `INSERT IGNORE INTO ork_battlegame_save (mundane_id, battlegame_id, saved_at)`; recount
  `save_count = (SELECT COUNT(*) FROM ork_battlegame_save WHERE battlegame_id = id)`; commit.
- `unsave`: signed in (read-only allowed); no visibility check (a player may always drop their own bookmark,
  even of a game that became private; answer Status 0 whether or not a row existed); recount in the same
  transaction when a row was deleted.
- `normalizeFilters`: `scope` accepts `saved`; `sort` accepts `copies` and `saves`.
- `search`: `scope=saved` → `EXISTS (SELECT 1 FROM ork_battlegame_save s WHERE s.battlegame_id = g.battlegame_id AND s.mundane_id = {uid})`
  **and** the usual `visibleWhere` (a saved game that is no longer visible drops out of the tab; the save row
  remains so it comes back if re-shared). `sort=copies` → `g.copy_count DESC, g.updated_at DESC`;
  `sort=saves` → `g.save_count DESC, g.updated_at DESC`. Cards gain `saved` (one query for the page's ids when
  signed in).

- [ ] **Step 1: Failing tests:** save twice → one row, `save_count` 1; two players → 2; unsave → 1; saving own
  game refused; saving a hidden game → not found; suspended → Status 3 for save, Status 0 for unsave; the Saved
  tab lists exactly the saved visible games; after the owner makes one private it disappears from the tab and
  `save_count` is unchanged; sort by saves and copies orders as expected; pure test: `scope=saved`, `sort=copies`
  accepted.
- [ ] **Step 2–4:** run, implement, run.
- [ ] **Step 5: Commit** `Battle games: saves, Saved tab, sort by copies and saves`.

---

## Task 3: Endpoints, scope routes, page links, print

**Files:**
- Modify: `orkui/model/model.BattleGame.php` (delegates `copy`, `save`, `unsave`, `park_name`, `kingdom_name`)
- Modify: `system/lib/ork3/class.BattleGame.php` (`parkName(int): ?string`, `kingdomName(int): ?string`, `principalitiesOf(int $kingdomId): int[]`)
- Modify: `orkui/controller/controller.BattleGameAjax.php`, `orkui/controller/controller.BattleGame.php`
- Modify: `BattleGame_index.tpl`, `BattleGame_game.tpl`, `script/battlegame-view.js`, `script/battlegame-index.js`, `style/battlegame.css`
- Modify: `orkui/template/revised-frontend/Parknew_index.tpl`, `orkui/template/revised-frontend/Kingdomnew_index.tpl`
- Modify: `tests/e2e/battle-game-library.spec.ts`

**Actions** (all login + CSRF): `copy {id, slug?}` → `{status:0, id, url}`; `save {id, slug?}` and
`unsave {id}` → `{status:0, saved, save_count}`.

**Scope routes** — `index($action)` parses `$action`:
- `null` / `''` → as phase 2.
- `Park/{id}` → signed in required (`require_login`); park must exist (`parkName`) else `data['Error']`
  "Park not found."; filters forced `scope=park`, `scope_park_id = id`; heading "Battle games of {park}"; tabs
  hidden; filter form keeps the route (`Route=BattleGame/index/Park/{id}` hidden input).
- `Kingdom/{id}` → same with `scope=kingdom`, `scope_kingdom_id`; `search()` then uses
  `IN ({id}, principalitiesOf(id)…)` when `scope_kingdom_id` is set (update the `scope=kingdom` branch from
  phase 2: `scope_kingdom_id > 0` → `[id] + principalitiesOf(id)`).
- Anything else → `data['Error']` "Page not found."
- Always `no_index = true` on scope routes. Results still go through `visibleWhere` (a stranger to the park
  sees only its public games plus what the rule allows).

**Tabs:** add **Saved** (signed in) after Mine. Sort select gains "Most copied" and "Most saved".

**Game page actions:** "Copy to my games" (when `can_copy`; POST `copy`, then go to
`BattleGame/edit/{newId}`; while the request runs the button is disabled); "Save" / "Saved" toggle (when
`can_save`, shows `save_count`); the credit line under the title (`credit.text`, linked to
`BattleGame/game/{game_id}` when `game_id` non-null). On the slug page, copy and save send the slug.

**Park and kingdom pages (README D10):** in `Parknew_index.tpl` add a `kn-report-group` to the Reports tab
grid (`<div class="kn-reports-grid">`, about line 1259), after the last existing group:

```php
<?php if (!defined('BGL_ENABLED') || BGL_ENABLED): ?>
<div class="kn-report-group">
    <h5><i class="fas fa-chess-knight"></i> Battle Games</h5>
    <ul>
        <?php if ($IsLoggedIn): ?>
        <li><a href="<?= UIR ?>BattleGame/index/Park/<?= (int) $park_id ?>">Battle games of this park</a></li>
        <?php endif; ?>
        <li><a href="<?= UIR ?>BattleGame/index">Battle Game Library</a></li>
    </ul>
</div>
<?php endif; ?>
```
Same in `Kingdomnew_index.tpl` (grid about line 836) with `Kingdom/<?= (int) $kingdom_id ?>` and "Battle games
of this kingdom". Check `$IsLoggedIn` and `$kingdom_id` are the variable names in scope there (grep); use
whatever the surrounding groups use. Use the same icon as the nav entry.

**Print stylesheet** (in `battlegame.css`, `@media print`): hide the site chrome the theme prints (inspect
`default.theme` for the header/nav container ids and hide them), the action bar, share panel, hold banner
actions, and buttons; black text on white; no backgrounds; section headings avoid breaking from their content
(`break-after: avoid`); team and objective tables keep rows together (`break-inside: avoid`); links show their
URL only for `rules_url` (`a.bgl-ext::after { content: " (" attr(href) ")"; }`); Markdown blocks full width.
The Print button already calls `window.print()`.

- [ ] **Step 1:** Implement endpoints and model delegates; Ajax integration test cases for copy (`id` and
  `url` returned) and save/unsave bodies.
- [ ] **Step 2:** Pages, templates, scripts, CSS; `php -l`, `node --check`; scratchpad render check for
  `index/Park/{id}` and `index/Kingdom/{id}`.
- [ ] **Step 3:** e2e additions: `Emily_BH` copies a kingdom-shared game of `Dex_FF` → lands in edit, private,
  with "Copied from “…” by …"; saves another game and finds it in Saved; `Dex_FF` unshares it to private and the
  Saved tab no longer shows it to `Emily_BH`; the park page's Reports tab shows "Battle games of this park" and
  it opens the scoped list; print emulation (`page.emulateMedia({media:'print'})`) hides `.bgl-actions`.
- [ ] **Step 4:** Full checks (README §9). **Step 5: Commit** `Battle games: copy and save UI, park and kingdom links, print`.
- [ ] **Step 6: Push** `git push origin feature/battle-game-library`.

## Acceptance criteria

1. Copy lands private with full child copy, remapped references, lineage, root `copy_count`, and rolls back
   whole on failure.
2. Copy and save of a hidden game answer "not found"; a slug counts only when it is the row's own.
3. Credit line never names a hidden parent.
4. Save/unsave keep `save_count` exact; own games cannot be saved; the Saved tab respects visibility.
5. Sorting by copies and saves works; scope routes list only what the viewer may see.
6. Park and kingdom Reports tabs link to the library.
7. Print view shows only the game.
8. All PHP and JS tests pass; e2e written.

## Risks

- **Self-referencing `UPDATE … (SELECT … FROM same table)`** is refused by MariaDB (error 1093) unless wrapped
  in a derived table; test it locally.
- **Large copies**: up to ~170 child rows; still one transaction; fine.
- **Template variable names** on the park/kingdom pages differ between files; read them before editing.

## Spec deviations in this phase

README D10 (links in the Reports tab). Also: the copy keeps the source title unchanged (the spec does not say;
the credit line already says it is a copy), credits are copied as is, `copy_count` counts all descendants of
the root except removed ones, and `unsave` needs no visibility check.
