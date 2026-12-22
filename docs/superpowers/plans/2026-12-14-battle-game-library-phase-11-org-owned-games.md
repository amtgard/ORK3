# Battle Game Library, Phase 11: Games Owned by a Park or Kingdom, and Vendored DOMPurify: Implementation Plan

> **For agentic workers:** this plan is written for a builder with no other context. Read
> `docs/superpowers/plans/2026-12-14-battle-game-library-README.md` (the README) in full first: it is
> authoritative and this plan follows its conventions (§2 environment, §3 git, §4 layering, §5 shared
> conventions, §8 deviations D1 to D88, §9 definition of done). Then read this plan, then the spec
> sections named below. Steps use checkbox (`- [ ]`) syntax. Every line reference below was checked
> against `feature/battlegame-library` at `b80b17d7`; if a line moved, find the named method.

**Goal:** A battle game can be kept by a person (as today), a **park** or a **kingdom**. Officers of the
owning org edit, share, delete and hand it over; a game can move person to org, org to the acting
officer, and org to org within the actor's authority. Every existing feature that assumed "the owner is one
person" is made to follow the new rule. Separately, DOMPurify is vendored into the repo and the battle game
pages stop loading it from a CDN.

**Architecture:** Two columns, `owner_type` and `owner_id`, become the owner of an `ork_battlegame` row,
exactly as on `ork_battlegame_field`. `owner_mundane_id` keeps its name and now means **the author** (who
entered or copied the game; never changes). One pure PHP predicate, `BattleGame::manages(row, viewer)`, and
its SQL twin, `BattleGame::ownerSql(viewer, alias)`, replace every "owner is me" test, and both read only the
viewer array (a new key `manage_park_ids` makes kingdom officers' park reach pure). `canView`,
`canEdit` and `visibleWhere` keep their signatures and README 5.7 rule order; only rule 2 ("owner") widens
from one player to "manages". The field code (`class.BattleGameField.php`) is the model: same owner types,
same "who may create for whom" list (`BattleGameField::ownersFor`), same scope snapshot
(`BattleGameField::scopeFor`).

**Tech Stack:** PHP 8.3 locally, 8.1 in production (no 8.2+ constructs: `BattleGamePhp81CompatTest` scans),
MariaDB 10.11, plain-PHP `.tpl`, vanilla JS (UMD for testable code), PHPUnit, `node --test`, headless
Chrome (present at `/usr/bin/google-chrome`), Playwright (written, not run here).

**Spec:** `docs/superpowers/specs/2026-12-14-battle-game-library-design.md`: §6.4 (visibility rule), §7.1
(field owners, scope "is the org itself"), §11.1 (permission tables and the paragraph "An org-owned field
has no single author ..."), §16 Q3, Q4, Q12, Q15, Q23. Q3 was answered by the owner on return: **"Let
park/kingdom own games too"**, and **"Build it now"**. DOMPurify: **"Vendor it into the repo"**.

**Prerequisites:** phases 1 to 9 and the final and last passes are on the branch (HEAD `b80b17d7` or later).
The local MariaDB on `127.0.0.1:19307` with `ork_test` (README §2.1). If it is down:
`mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld; (mariadbd --user=mysql --port=19307 --bind-address=127.0.0.1 > "$SCRATCH/mariadb.log" 2>&1 &); sleep 4`.
Then apply migrations 1 to 10 (HANDOFF §4) to `ork_test` if `SHOW TABLES LIKE 'ork_battlegame%'` is short.

---

## Global constraints

- Everything in README §3 to §5 applies: SQL only in `system/lib/ork3/`; the envelope of §5.3 (a row the
  caller may not view is answered exactly as a missing row, Status 1 "Battle game not found."); writes
  through `exec()` in one transaction; `nowSql()`; integers cast; `esc()`; no native `alert/confirm/prompt`;
  `data-tip`; `--ork-*` colours with dark counterparts; `bgl-` CSS prefix; escaped template echoes.
- **One owner vocabulary.** Owner types are `'player'`, `'park'`, `'kingdom'` (the field table's ENUM).
  The task brief's word "person" is `'player'` everywhere in code and SQL (D89).
- **Never name the author as the owner.** After this phase the only places that may read
  `owner_mundane_id` of a **game** row are: the author payload, the daily create limit, the legacy rule
  inside `ownerRef` / `personalOwnerSql`, inserts, the fixture teardown, and the collection-row fallback.
  Task 3 adds a scan test that pins this (each such PHP line carries the comment marker `// author` or
  `// legacy owner`).
- **Callees never begin or commit** (README §5.12 "Transactions across classes").
- Stage explicit paths; `git diff --cached --stat` before each commit; never stage
  `system/lib/ork3/class.Authorization.php`; never push except `feature/battlegame-library` if the owner
  asks; **do not open a PR**. Commit subjects start `Battle games: `; end each message with your session's
  attribution lines.
- Before editing an existing PHP file, run `awk '/^\t/{c++}END{print c+0}' <file>`; if non-zero the
  pre-commit hook (if active) will reformat it: commit nothing else in that commit and re-run tests.
- New `BattleGameAjax` actions are not CSRF-exempt (this phase adds no read-only action, so
  `Controller_BattleGameAjax::CSRF_EXEMPT` and its pin in `tests/Unit/BattleGamePureTest.php::testCsrfExemptPinned`
  stay unchanged).

## Dev runbook

README §2.2 has every command. The ones this phase uses most (run from `/home/user/ORK3`):

```bash
P='ENVIRONMENT=TEST php vendor/bin/phpunit -c phpunit.xml.dist --no-coverage --cache-directory='"$SCRATCH"'/phpcache'
eval $P tests/Unit/BattleGameOwnershipPureTest.php
eval $P --filter 'BattleGame|AttendanceParkLazy' tests/Unit            # whole unit filter
eval $P --filter 'BattleGame|AttendanceParkLazy' tests/Integration     # whole integration filter (slow: smoke ~2 min)
BGL_CA_OFF=1 eval $P --filter 'BattleGame' tests/Integration           # additions off
BGL_ORG_OFF=1 eval $P --filter 'BattleGame' tests/Integration          # org games off (this phase's flag)
npm run test:js
mariadb -uroot ork_test < db-migrations/2026-12-18-battle-game-org-owned-games.sql   # apply this phase's migration
```

Run `tests/Unit` and `tests/Integration` in separate processes (HANDOFF §3). Run the smoke test's on and
off passes one after the other (they share `ork_test`).

## Review focus (what a reviewer checks first)

1. **No author leak.** A game moved from a player to a park, then the player loses their officer role:
   `get`, `search` (every scope), `update`, `delete`, `set_visibility`, `share_link`, `transfer`, layout
   writes, pitch writes, card, export and runner all treat them as a stranger (private: not found). Pinned
   in Tasks 3, 4, 6, 8.
2. **PHP and SQL agree.** `canView` = `visibleWhere`, `manages` = `ownerSql`, for every fixture viewer and
   row, plus 300 seeded random rows (Task 3).
3. **Hidden equals missing.** A private park game answers a non-officer exactly like a non-existent id, on
   pages and Ajax, signed in or out (Tasks 3, 8).
4. **Holds cannot be laundered.** A held game cannot be transferred; managers cannot hold at or below their
   own org's level; a park officer cannot lift a kingdom hold on the park's game (Tasks 2, 6).
5. **Who may create for whom** matches `BattleGameField::ownersFor` exactly (Task 4).
6. **DOMPurify** is byte-identical to the npm 3.5.1 tarball, no battle game page names a CDN for it, and the
   fallback still works with the file blocked (Task 10).

---

## Shared definitions (normative; every task uses them)

### S1. Data model

Migration `db-migrations/2026-12-18-battle-game-org-owned-games.sql` (named for the build day per README
§5.1; if you build on another day, use that day's date and the next free letter, and say so in the commit).

| Column | Type | Meaning |
|---|---|---|
| `owner_type` | `ENUM('player','park','kingdom') NOT NULL DEFAULT 'player'`, after `owner_mundane_id` | who keeps the game |
| `owner_id` | `INT NOT NULL DEFAULT 0`, after `owner_type` | `mundane_id`, `park_id` or `kingdom_id` |
| `owner_mundane_id` | unchanged column | **the author**: who created the row (create) or made the copy (copy). Never changed by a transfer. Used for "Entered by", the daily create limit, credits defaulting and fixture cleanup |
| `updated_by` | `INT NULL`, after `updated_at` | who saved the content last (create, copy, update). NULL on rows older than this phase: show nothing |
| index `idx_owner_org` | `(owner_type, owner_id, status, updated_at)` | "Mine", "Our games", owner counts |

The existing `idx_owner (owner_mundane_id, status, updated_at)` and `idx_owner_created (owner_mundane_id, created_at)`
stay (the daily limit still reads the author).

**Backfill** `UPDATE ork_battlegame SET owner_id = owner_mundane_id WHERE owner_type = 'player' AND owner_id = 0;`
in the same file. It is idempotent and must be **run again after the code deploy** (rows created by old code
in between have `owner_id = 0`).

**Legacy rule (defence in depth, D90).** A `player` row whose `owner_id` is `0` belongs to its
`owner_mundane_id`. PHP (`ownerRef`) and SQL (`personalOwnerSql`) both implement it, so the deploy window
and any direct insert that omits `owner_id` never hide a game from its author-owner. New code never writes
`owner_id = 0` (create, copy and transfer assert it).

**Rows without `owner_type`.** Collection rows (`ork_battlegame_collection`) go through `BattleGame::canView`
too (`class.BattleGameCollection.php` lines 166, 414, 448). A row array with no `owner_type` key is a
player's, owned by `owner_mundane_id`. Every call that passes a **game** row must pass the full row
(`getRow`, `SELECT *`); Task 3 lists and checks each call site.

### S2. Catalogue additions (`class.BattleGameCatalog.php`)

```php
// ----- Ownership (phase 11) ---------------------------------------------
public const OWNER_TYPES = ['player' => 'A player', 'park' => 'A park', 'kingdom' => 'A kingdom'];
```

`LIMITS` gains (append; never repeat a key): `'games_per_org' => 500`. A player keeps
`games_per_owner` (300). `creates_per_day` (30) keeps counting by **author** (`owner_mundane_id`).
`tests/Unit/BattleGameCatalogTest.php` gains a test that `OWNER_TYPES` keys equal the ENUM values in the
migration (read the file, regex the ENUM) and that `LIMITS['games_per_org']` exists.

### S3. Viewer array addition (README §5.7)

`BattleGame::emptyViewer()` and `viewer()` gain one key:

```php
'manage_park_ids' => [],   // officer_park_ids plus every park (any status) whose kingdom_id is in officer_kingdom_ids
```

Computed in `viewer()` right after `officerScopes()` (line 184) by a new private
`managedParkIds(array $parkIds, array $kingdomIds): array` (one query:
`SELECT park_id FROM ork_park WHERE kingdom_id IN (...)`, skipped when the kingdom list is empty; ints > 0,
unique, sorted ascending). It is the same set `BattleGameField::officerParkIds($viewer)` (line 265) builds
for fields (retired parks included, because an officer keeps managing what a retired park already owns,
field review n6). Task 2 adds a test that the two agree through the public `BattleGameField::administers`.

A penalty-boxed officer has no officer rows (`HasAuthority` refuses them), so they manage nothing. A
suspended officer keeps their officer lists and `read_only = true`: they read what they manage but cannot
change it (as fields).

### S4. Pure rules (all `public static` on `BattleGame`, no DB)

```php
/**
 * [type, id] of the row's owner (README D90). A row with no owner_type key (a collection row, a test row) is a player's,
 * owned by owner_mundane_id. A player row whose owner_id is 0 (written before the phase 11 backfill) is its
 * owner_mundane_id's. An unknown type owns nothing: ['none', 0].
 */
public static function ownerRef(array $row): array
{
    if (!array_key_exists('owner_type', $row)) {
        return ['player', (int) ($row['owner_mundane_id'] ?? 0)];   // legacy owner
    }
    $type = (string) $row['owner_type'];
    $id   = (int) ($row['owner_id'] ?? 0);
    if ($type === 'player' && $id <= 0) {
        $id = (int) ($row['owner_mundane_id'] ?? 0);                // legacy owner
    }
    return isset(BattleGameCatalog::OWNER_TYPES[$type]) ? [$type, $id] : ['none', 0];
}

/** Does the viewer manage this row (README 5.7 rule 2)? Its player-owner, or an officer of the owning park (directly, or through
 *  the park's kingdom or a kingdom above it) or of the owning kingdom (or a kingdom above it). Ignores read_only: it decides what
 *  a viewer reads; canEdit adds read_only. */
public static function manages(array $row, array $viewer): bool
{
    $uid = (int) ($viewer['uid'] ?? 0);
    [$type, $id] = self::ownerRef($row);
    if ($uid <= 0 || $id <= 0) {
        return false;
    }
    $ints = static fn($l): array => array_map('intval', (array) $l);
    switch ($type) {
        case 'player':
            return $id === $uid;
        case 'park':
            return in_array($id, $ints($viewer['officer_park_ids'] ?? []), true) || in_array($id, $ints($viewer['manage_park_ids'] ?? []), true);
        case 'kingdom':
            return in_array($id, $ints($viewer['officer_kingdom_ids'] ?? []), true);
    }
    return false;
}

/** The viewer is this row's player-owner (not an officer of an owning org). "Mine", "Yours", the save refusal. */
public static function isPersonalOwner(array $row, array $viewer): bool
{
    [$type, $id] = self::ownerRef($row);
    return $type === 'player' && $id > 0 && $id === (int) ($viewer['uid'] ?? 0);
}

/** May a hold be placed on this row at this level? Not at or below the owning org's own level: its officers manage the game and
 *  would simply change who sees it (and could lift their own hold). Player rows: any level (unchanged). */
public static function holdAllowedFor(array $row, string $level): bool
{
    [$type] = self::ownerRef($row);
    if ($type === 'park') {
        return $level !== 'park';
    }
    if ($type === 'kingdom') {
        return $level === 'parent' || $level === 'admin';
    }
    return true;
}
```

Existing methods change as follows (signatures unchanged):

- `isOwnerOf(array $row, array $viewer)` (private, line 64) becomes `return self::manages($row, $viewer);`.
  So `canView` (line 71), `canEdit` (line 136) and every caller follow the new rule without edits.
- `holdLevelFor` (line 1806) collects candidate levels in today's order and returns the first allowed one:

```php
$levels = [];
if ($visibility === 'park' && $scopePark > 0 && in_array($scopePark, $parks, true)) {
    $levels[] = 'park';
}
if (($visibility === 'park' || $visibility === 'kingdom') && $scopeKingdom > 0 && in_array($scopeKingdom, $kingdoms, true)) {
    $levels[] = in_array($scopeKingdom, array_map('intval', $viewer['officer_via_parent_kingdom_ids'] ?? []), true) ? 'parent' : 'kingdom';
}
if (!empty($viewer['is_admin']) && $visibility !== 'private') {
    $levels[] = 'admin';
}
foreach ($levels as $level) {
    if (self::holdAllowedFor($row, $level)) {
        return $level;
    }
}
return null;
```

  For player rows this returns exactly what it returns today (first level), so `testHoldLevelForParkRows`
  and `testHoldLevelForKingdomPublicAndPrivateRows` stay green.
- `canRelease` (line 1834) and `mayReadHeld` (line 808): unchanged.

### S5. SQL twins (on `BattleGame`, public, instance methods because of `esc`)

```php
/** The player-owner test as SQL, with the legacy rule. '0 = 1' when $uid <= 0. */
public function personalOwnerSql(int $uid, string $alias = 'g'): string
// ($a.owner_type = 'player' AND ($a.owner_id = U OR ($a.owner_id = 0 AND $a.owner_mundane_id = U)))   // legacy owner

/** The org part of manages() as SQL, or null when the viewer manages no park and no kingdom. */
public function orgOwnerSql(array $viewer, string $alias = 'g'): ?string
// parks = officer_park_ids ∪ manage_park_ids, kingdoms = officer_kingdom_ids (ints > 0, unique; empty lists omitted)
// (($a.owner_type = 'park' AND $a.owner_id IN (...)) OR ($a.owner_type = 'kingdom' AND $a.owner_id IN (...)))

/** manages() as SQL: personal OR org. '0 = 1' when signed out. */
public function ownerSql(array $viewer, string $alias = 'g'): string
```

All three validate `$alias` with the same regex `visibleWhere` uses (line 363) and throw
`InvalidArgumentException` otherwise.

`visibleWhere` (line 361): line 379 becomes `$or[] = $ownerSql ?? $this->ownerSql($viewer, $a);` (the
default owner test is now the game rule, D98). Field rows already pass their own predicate
(`BattleGameField::visibleWhere`, line 368). **Collection rows** must now pass theirs:
`class.BattleGameCollection.php` line 121 becomes
`$this->game()->visibleWhere($viewer, 'c', false, 'c.owner_mundane_id = ' . (int) ($viewer['uid'] ?? 0))`
(a forgotten non-game caller now fails loudly: the default predicate names `c.owner_type`, which a
collection table does not have).

### S6. Permission matrix (games; README §5.7 and spec §11.1 extended)

Viewer columns for a game kept by **park A** of kingdom **K** (K may be a principality of **PK**):
**Out** signed out · **Mem** member of A, no office · **OA** officer of A (`AUTH_CREATE`) · **OK** officer of K ·
**OPK** officer of PK (K's parent) · **OB** officer of another park B of K · **Au** the author, not (or no
longer) an officer · **RO** officer of A who is suspended (read-only) · **Adm** ORK admin with no officer row.
For a game kept by **kingdom K**: managers are OK and OPK; park officers of K are not managers.
"Mgr" below = OA, OK, OPK for a park game; OK, OPK for a kingdom game; the player for a player game.

| Action | Who (park game) | Notes |
|---|---|---|
| View, private | Mgr and RO | never Out, Mem, OB, Au, Adm (Q23: an admin reads no private game; D91) |
| View, park / kingdom / public / link | as today (rules 3 to 7), plus Mgr and RO | |
| View deleted / removed | Adm only | unchanged rule 1 |
| Create for park A | OA, OK, OPK (A must be active) | = `BattleGameField::ownersFor($uid)` entries of type park; not RO; Adm only through their own officer rows (as fields are built) |
| Create for kingdom K | OK, OPK | a principality's officer may create for the principality and its parks, never for the parent (authority flows down only, D24) |
| Edit content, layouts (create, save, rebase, rename, reorder, delete, acks), CA-02 pitch | Mgr, not RO | `canEdit` |
| Delete (soft) | Mgr, not RO | logged; no undelete (Risks) |
| Change visibility, share link on / off / new | Mgr, not RO | not above private while held (D6, D7) |
| Transfer | Mgr, not RO, not while held | targets: S8 |
| Copy (to me) | anyone who can view, not RO, not while held (D23) | |
| Copy to an org | same, and the target is in the actor's `ownersFor` | |
| Save (bookmark) | anyone who can view without a link, except the **player**-owner | officers may save their org's games (D94) |
| Unshare (place a hold) | OK at `kingdom`, OPK at `parent`, Adm at `admin` (non-private only) | never OA (S4 `holdAllowedFor`); for a kingdom game only OPK and Adm |
| Release a hold | by level, unchanged (`canRelease`) | a park officer cannot lift a kingdom hold on the park's game |
| Remove / restore | Adm | unchanged |
| History (`activity`) | Mgr, moderators, releasers, Adm | `isOwnerOf` → manages |
| Log / undo a play | park officers with `AUTH_EDIT` on the park, as today | unchanged |
| Feedback (CA-07) | the play's logger, as today | refused when they cannot see the game (D84) |
| Add to a plan (CA-05) or collection (CA-06) | the plan / collection owner, for any game they can view | plans and collections stay personal (follow-up in Risks) |
| Card, export, runner, summary, random, suggestions | anyone who can view | card QR for a link holder, or for Mgr when a link is on |

### S7. Visibility and scope for an org owner (spec Q4 for orgs)

- **private** on an org game means "the org's managers" (S6). Label: `Only officers of <org name>`.
- **Sharing snapshots the org, not the actor.** `setVisibility` computes the scope with
  `BattleGameField::scopeFor($ownerType, $ownerId, $parkId, $kingdomId, $visibility)` (line 62, public
  static), where for a player owner `$parkId`/`$kingdomId` are the acting viewer's home (who is the owner:
  unchanged behaviour), for a park owner the park and the park's current kingdom, for a kingdom owner `0`
  and the kingdom. So a park game shared `park` or `kingdom` has `scope_park_id = A`,
  `scope_kingdom_id = K`; a kingdom game shared `kingdom` has `[0, K]`.
- A kingdom game cannot be shared `park`: Status 1 `"A kingdom's game can be shared with the kingdom or everyone."`
  (the field message, line 1011, with "game").
- A park whose row is gone (park deleted): Status 1 `"This park could not be found."` for `park` and
  `kingdom` levels.
- The snapshot stays until the next raise or a transfer (as fields). A park that later moves kingdom keeps
  its old kingdom scope until then.
- Share labels (the radio buttons) come from one pure function, Task 5:
  `BattleGame::visibilityOptions(string $ownerType, string $ownerLabel, string $parkName, string $kingdomName, bool $hasPark, bool $hasKingdom): array`
  returning `[['key' => 'private', 'label' => ..., 'enabled' => bool], ...]` in `VISIBILITIES` order:
  player: `Only me`, `My park (<park>)`, `My kingdom (<kingdom>)`, `Everyone` (today's labels, D-unchanged);
  park: `Officers of <park>`, `<park>`, `<kingdom of the park>`, `Everyone`;
  kingdom: `Officers of <kingdom>`, park option **omitted**, `<kingdom>`, `Everyone`.
- `scopeLabel(array $row)` (line 2171): only the `default` (private) branch changes: player rows keep
  `Only you` (pinned by `BattleGameShareTest` line 288), org rows return `Only officers of <org name>`. Field
  rows pass through the same method (field `get`, line 484): an org field's private label becomes
  "Only officers of ..." too, which is correct and not shown by the field page for private rows.

### S8. Transfer (`BattleGame::transfer`)

| From → to | Allowed when | Notes |
|---|---|---|
| player → park / kingdom | actor is the player-owner and the target is in their `ownersFor` | the hand-over story of Q3 |
| park / kingdom → player | actor manages the game; the target player is **the actor** | no hand-over to someone else without consent (D93); the author can ask an officer |
| park / kingdom → park / kingdom | actor manages the game and the target is in their `ownersFor` | e.g. a kingdom officer moves a park's game to the kingdom |
| player → player | never | spec: one owner, others copy |

Rules, in order (not found before not allowed, README §5.3):

1. `!enabled() || !orgGamesEnabled()` → Status 1 `Not available.`
2. Signed out, missing row, or `!canView` → not found.
3. `!canEdit` → Status 3 `You can't move this game.`
4. Held → Status 3 `This game is on hold. It can't change hands until the hold is released.` (D92; fields keep
   their own rule, which allows it.)
5. Bad type → Status 1 `Pick who should keep this game.`; player target that is not the actor → Status 3
   `You can only take a game over yourself.`; org target not in `ownersFor($uid)` → Status 3
   `You can't move games to that park.` / `... kingdom.`
6. Same owner → Status 1 `It already belongs there.`
7. Target over its cap (`games_per_owner` for a player, `games_per_org` for an org) → Status 1 with the
   create messages (S9).
8. New scope when the game is not private: `scopeFor` for the new owner (player target: the actor's
   home). Kingdom target with visibility `park` → visibility becomes `kingdom`. Player target without the
   home the visibility needs → Status 1 `You need a home park to keep this game shared with a park. Change who can see it first.`
   (or kingdom). Private games keep scope `[0, 0]` as today (unshare keeps a held game's scope; transfer of
   held games is refused, so a hold's scope is never rewritten).
9. One transaction: `SELECT * ... FOR UPDATE`; re-check active, `manages` on the locked row, not held, and
   that the owner is still the one read in step 6 (else abort, Status 1
   `This game changed. Reload and try again.`); `UPDATE owner_type, owner_id[, visibility][, scope_park_id, scope_kingdom_id]`;
   to a player: `DELETE` that player's own save row of the game and `recountSaves`; `logActivity('game', id, uid, 'transfer', "<type> #<id> -> <type> #<id>")`;
   a forced visibility change also logs `visibility` `park -> kingdom`; `COMMIT`.
10. `updated_at` is not touched (not a content edit), `share_slug` is kept, `published_at` is kept.

Effects elsewhere: **copies and lineage** are untouched (`parent_id`, `root_id`, `copy_count`); the credit
line names the parent's current owner label (`Copied from "T" by <Park name>`). **Credits** rows are
untouched. **Saves** of other people stay. **Collections and plans** that list the game keep it; readers
who can no longer see it get the existing "A game you cannot see" (D74) / member hiding (D75). **Play log**
and **feedback** rows are untouched. **Layouts** move with the game (they are part of it). **Activity**:
`activity()` adds `to_label` to `transfer` rows (the new owner's current label, resolved on read; `null`
when that owner no longer exists); the JS history says "Moved to <to_label>".

### S9. Create, copy and limits

- `create(int $uid, array $doc, string $ownerType = 'player', int $ownerId = 0)` (line 1292): `$ownerId = 0`
  with `player` means `$uid`. Order: enabled; signed in; read-only → 3; bad type → 1
  `Pick who should keep this game.`; org type while `!orgGamesEnabled()` → 1
  `Games for a park or kingdom are switched off.`; player with an id other than `$uid` → 3
  `You can't make games for someone else.`; org not in `ownersFor` → 3 `You can't make games for that park.`
  (or kingdom); limits; validation; insert with `owner_type`, `owner_id`, `owner_mundane_id = $uid`
  (`// author`), `updated_by = $uid`; activity `create` with detail `null` for a player and
  `for park #N` / `for kingdom #N` for an org.
- `withDefaultCredit($doc, $uid)` (line 1262) gains `string $ownerType, int $ownerId`: the default
  `original_author` credit stays the actor, and carries `park_id` (park owner) or `kingdom_id` (kingdom
  owner) so the credit reads "Original author: Dex (Rivermoor)".
- Limits split `createLimitRefusal` (line 1272) into
  `ownerLimitRefusal(string $type, int $id): ?array` (active games of that owner: player through
  `personalOwnerSql`, message unchanged `You have reached the limit of 300 battle games. Delete one to add another.`;
  org `That park has 500 battle games already. Delete one to add another.` / kingdom) and
  `dailyLimitRefusal(int $uid): ?array` (author count, message unchanged). Create and copy call both;
  transfer calls only the owner one.
- `copy(..., array $opts)` (line 1575) accepts `owner_type` and `owner_id` (default the caller), validated
  exactly as create, before the transaction. The insert at lines 1626 to 1628 adds `owner_type, owner_id,
  updated_by`; `owner_mundane_id` stays `$uid` (the copier is the copy's author). The activity detail
  stays exactly `from #<id>` (`activity()` line 2089 parses it).
- `update` (line 1354): `$set[] = 'updated_by = ' . (int) $uid;` and the locked read (line 1370) selects
  `owner_type, owner_id, owner_mundane_id` too and re-checks `self::manages($locked, $viewer)` (a transfer
  may have run between the first read and the lock; field review n7 is the same fix).

### S10. Payload and wire changes

- `get()` (line 853), `Game`:
  - `owner` → `{type, id, label, persona}`: player `{player, <uid>, <persona>, <persona>}`; org
    `{park, <park_id>, <park name>, <park name>}` (`persona` kept for old consumers, it is the label).
  - new `author` → `{id, persona}` from `owner_mundane_id`; new `last_edited` → `{id, persona, at}` from
    `updated_by` / `updated_at`, or `null` when `updated_by` is NULL.
  - new `is_personal_owner` (bool), `can_transfer` (`can_edit && orgGamesEnabled() && hold_by === null`).
  - `saved` / `can_save` use `isPersonalOwner` instead of `isOwnerOf` (lines 896 to 911).
  - The parent's label for `creditLine` (line 903) is `ownerLabel($parent)` (persona or org name).
- Cards (`cards()`, line 984): `owner` → `{id, persona, type, label}` (same rule), `is_mine` =
  `isPersonalOwner`, new `can_manage` = `manages`. Org labels are batch-loaded (one query for parks, one for
  kingdoms) like personas.
- New public `ownerLabel(array $row): string` and `ownerPayload(array $row): array` on `BattleGame`.
- Ajax (`controller.BattleGameAjax.php`):
  - `create` (line 419) passes `$this->ownerTypeField()` (line 486, default `player`) and
    `(int) ($_POST['owner_id'] ?? 0)`.
  - `copyBody` (line 277) passes `owner_type` / `owner_id` in `$opts` when posted.
  - new `transfer` (POST `id`, `owner_type`, `owner_id`; CSRF required) → `{status:0, owner:{...}}`.
  - No new read-only action; `CSRF_EXEMPT` unchanged.
- Model (`model.BattleGame.php`): `create(int $uid, array $doc, string $ownerType = 'player', int $ownerId = 0)`,
  new `transfer(int $id, int $uid, string $ownerType, int $ownerId)`, `owners_for(int $uid): array`,
  `org_games_enabled(): bool`, `visibility_options(...)`.

### S11. Flag

`BattleGame::orgGamesEnabled(): bool` returns `!defined('BGL_ORG_GAMES') || (bool) constant('BGL_ORG_GAMES')`
(undefined means on, like `BGL_ENABLED`, the owner's launch decision; D97). `config.dist.php` gains
`define('BGL_ORG_GAMES', true);   // games kept by a park or kingdom (phase 11)` after `BGL_ENABLED`;
`config.test.php` and `config.dev.php` gain `define('BGL_ORG_GAMES', getenv('BGL_ORG_OFF') !== '1');`.

When off: create and copy with an org owner refuse (S9 message), `transfer` answers `Not available.`, the
owner picker, the transfer section, the "copy to" picker and the "Our games" tab are not rendered,
`ownersFor` used by games returns only `Me`. **Read and manage rules are not switched off**: an org game
that exists keeps being managed by its org's officers (turning the flag off must never hand games to their
authors).

---

## Tasks

### Task 1: Migration, classification, catalogue

**Files:**
- Create: `db-migrations/2026-12-18-battle-game-org-owned-games.sql`
- Modify: `tools/ork-db/manifests/migration-classification.json5` (after the `2026-12-15h` line, 143)
- Modify: `system/lib/ork3/class.BattleGameCatalog.php` (`OWNER_TYPES`, `LIMITS['games_per_org']`)
- Modify: `tests/Unit/BattleGameCatalogTest.php`
- Create: `tests/Integration/BattleGameOrgMigrationTest.php`

- [ ] **Step 1: Write the migration** (full text; syntax verified on MariaDB 10.11.14, including a second run and the DROP block):

```sql
-- Battle Game Library, phase 11: games kept by a park or a kingdom (owner decision on spec Q3).
-- owner_type + owner_id are the owner, as on ork_battlegame_field. owner_mundane_id keeps its name and now
-- means the author (who entered or copied the game). updated_by is who saved the content last.
-- Idempotent: ADD COLUMN / ADD INDEX IF NOT EXISTS, and the backfill only touches rows not yet backfilled.
-- RUN IT AGAIN AFTER THE CODE DEPLOY: games created by the old code in between have owner_id = 0.
-- After applying: docker restart ork3-php8-app (APCu schema cache).

ALTER TABLE ork_battlegame
  ADD COLUMN IF NOT EXISTS owner_type ENUM('player','park','kingdom') NOT NULL DEFAULT 'player' AFTER owner_mundane_id,
  ADD COLUMN IF NOT EXISTS owner_id INT NOT NULL DEFAULT 0 AFTER owner_type,
  ADD COLUMN IF NOT EXISTS updated_by INT NULL AFTER updated_at;

ALTER TABLE ork_battlegame ADD INDEX IF NOT EXISTS idx_owner_org (owner_type, owner_id, status, updated_at);

UPDATE ork_battlegame SET owner_id = owner_mundane_id WHERE owner_type = 'player' AND owner_id = 0;

-- To remove (read "Migration and rollback" in the phase 11 plan first: code older than phase 11 treats the
-- author as the owner, so org-owned games would go to their authors):
-- ALTER TABLE ork_battlegame DROP INDEX IF EXISTS idx_owner_org, DROP COLUMN IF EXISTS updated_by,
--   DROP COLUMN IF EXISTS owner_id, DROP COLUMN IF EXISTS owner_type;
```

- [ ] **Step 2: Classification entry** (one line, same style as line 143):
  `"2026-12-18-battle-game-org-owned-games.sql": { "class": "S", "render": "full", "notes": "Battle game org ownership: owner_type, owner_id, updated_by and idx_owner_org on ork_battlegame; ADD COLUMN/INDEX IF NOT EXISTS plus an idempotent backfill of the feature's own new column (a no-op on an empty table); safe to re-run" }`.
  The classification doc (`docs/megiddo/test-database-tool/06-migration-classification.md` §3) sends
  "backfill with no WHERE" to PB; this one has a WHERE, touches only this feature's table and is a no-op on
  the test render, so it stays `S` (Risks R9).
- [ ] **Step 3: Failing tests.** `BattleGameCatalogTest::testOwnerTypesMatchTheMigrationEnum` (read the
  migration, `preg_match("/owner_type ENUM\(([^)]*)\)/")`, compare keys in order) and
  `testGamesPerOrgLimit`. `BattleGameOrgMigrationTest` (integration, `BattleGameFixture`):
  `testColumnsAndIndexExist` (`SHOW COLUMNS`, `SHOW INDEX ... WHERE Key_name = 'idx_owner_org'`),
  `testBackfillIsIdempotentAndOnlyTouchesUnfilledPlayerRows` (insert a legacy row with `owner_id = 0`, a
  park row; run the file's UPDATE statement twice through PDO; the legacy row gets its author, the park row
  is untouched), `testValidateCoreDropsOwnerColumns` (`BattleGameCatalog::validateCore` drops
  `owner_type`, `owner_id`, `updated_by` as it drops `owner_mundane_id`, cf. `BattleGameCatalogTest` line 232).
- [ ] **Step 4: Apply** the migration to `ork_test` (twice; the second run must report no error), add the
  constants, run the tests: pass.
- [ ] **Step 5: Commit** the five paths: `Battle games: org ownership columns, migration and catalogue`.

### Task 2: Viewer, pure rules, holds

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php` (`emptyViewer` line 46, `viewer` line 160, new
  `managedParkIds`, `ownerRef`, `manages`, `isPersonalOwner`, `holdAllowedFor`, `isOwnerOf` line 64,
  `holdLevelFor` line 1806, `orgGamesEnabled`)
- Create: `tests/Unit/BattleGameOwnershipPureTest.php`
- Modify: `tests/Integration/BattleGameViewerTest.php` (add tests only)

- [ ] **Step 1: Failing unit tests** in `BattleGameOwnershipPureTest` (pure arrays, no DB; data providers):
  - `testOwnerRef`: no `owner_type` key → player/owner_mundane_id; player with `owner_id 0` → author;
    player with owner_id → owner_id; park/kingdom → id; `'bogus'` → `['none', 0]`.
  - `testManagesMatrix`: rows player 5 / legacy player 5 / park 10 / park 11 (retired) / kingdom 20 /
    kingdom 21 (principality of 20); viewers: signed out, uid 5, uid 6, park-10 officer, viewer with
    `manage_park_ids [10, 11]` only, kingdom-20 officer (`officer_kingdom_ids [20, 21]`), kingdom-21
    officer, admin with empty lists. Expected table in the test (write it out; 48 cells).
  - `testCanViewPrivateOrgRows` / `testCanEditNeedsNotReadOnly`: a private park row is visible to its
    managers including a read-only one, never to `is_admin` alone; `canEdit` false for read-only.
  - `testCollectionRowsStillUseTheAuthorColumn`: a collection-shaped row (no `owner_type`) for uid 5 is
    viewable and editable by 5 only.
  - `testHoldAllowedFor` (all 3 types × 4 levels) and `testHoldLevelForOrgRows`: park game shared `park`:
    park officer → null, kingdom officer → `kingdom`, parent officer → `parent`, admin → `admin`; a viewer
    who is officer of the park and of its kingdom → `kingdom`; kingdom game shared `kingdom`: its own
    officer → null, parent officer → `parent`; private org game, admin → null.
  - `testIsPersonalOwner`; `testOrgGamesEnabled` (child process with `BGL_ORG_OFF=1`, as
    `BattleGamePureTest::testEnabled` does for `BGL_LIB_OFF`).
- [ ] **Step 2: Failing integration tests** in `BattleGameViewerTest`: `testManageParkIds` (a kingdom
  officer's list holds every park of the kingdom and of its principalities, retired ones too; a park
  officer's holds their park; a penalty-boxed officer's is empty; signed out is `[]`), and
  `testManageParkIdsAgreeWithFieldAdministers` (for each fixture viewer and each fixture park P,
  `in_array(P, manage_park_ids ∪ officer_park_ids)` equals
  `(new BattleGameField())->administers($viewer, ['owner_type' => 'park', 'owner_id' => P])`).
- [ ] **Step 3: Run** both files: fail.
- [ ] **Step 4: Implement** S3 and S4 exactly. Add `manage_park_ids` to `emptyViewer`. Update the class
  docblocks: `isOwnerOf` "the viewer manages the row (README 5.7 rule 2, phase 11)"; `canView` "the row needs
  owner_type, owner_id, owner_mundane_id ...".
- [ ] **Step 5: Run** the two files and `tests/Unit/BattleGamePureTest.php`: pass (the pure test's rows have
  no `owner_type`, so they take the legacy branch; nothing in it changes).
- [ ] **Step 6: Commit**: `Battle games: the manages rule, manage_park_ids and hold levels for org-owned games`.

### Task 3: SQL twin, visibleWhere, agreement and the author-leak scan

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php` (`personalOwnerSql`, `orgOwnerSql`, `ownerSql`, line 379)
- Modify: `system/lib/ork3/class.BattleGameCollection.php` (line 121 only)
- Modify: `tests/Support/BattleGameFixture.php` (game() default owner columns, new helpers)
- Create: `tests/Integration/BattleGameOwnershipAgreementTest.php`
- Create: `tests/Unit/BattleGameAuthorColumnScanTest.php`
- Modify: `tests/Integration/BattleGameVisibilityAgreementTest.php` (add rows only)

- [ ] **Step 1: Fixture.** In `game()` (line 170) put `'owner_type' => 'player', 'owner_id' => $ownerUid`
  into the default `$cols` before the merge (so `$sqlSet` can override them). This changes an existing
  fixture method (README §5.13 says "never"): it only adds defaults that every caller already implied, and
  is recorded as D95. Add:

```php
/** A game kept by a park or kingdom; the author is $authorUid (owner_mundane_id). */
private function orgGame(string $ownerType, int $orgId, int $authorUid, array $core = [], array $sqlSet = []): int
{
    return $this->game($authorUid, $core, ['owner_type' => $ownerType, 'owner_id' => $orgId] + $sqlSet);
}

/** completeGame() for an org owner (passes the share check). */
private function completeOrgGame(string $ownerType, int $orgId, int $authorUid, array $core = [], array $sqlSet = []): int
{
    return $this->completeGame($authorUid, $core, ['owner_type' => $ownerType, 'owner_id' => $orgId] + $sqlSet);
}

/** A row as written by pre-phase-11 code: owner_id 0. */
private function legacyGame(int $authorUid, array $core = [], array $sqlSet = []): int
{
    return $this->game($authorUid, $core, ['owner_id' => 0] + $sqlSet);
}
```

  Teardown needs no change: games a test makes through the domain class keep a fixture player as author
  (`owner_mundane_id`), which `tearDownBattleGameFixture` (line 89) already finds.
- [ ] **Step 2: Failing agreement test** `BattleGameOwnershipAgreementTest` (`use BattleGameFixture`). Org
  shape (build with `kingdom()`, `park()`, `player()`, `officer()`; reuse `shareOrg()` where it fits): K
  with principality P; parks A and A2 in K, B in P, R in K **retired** (`UPDATE ork_park SET active = 'Retired'`),
  X in another kingdom. Viewers: signed out, Mem (A), OA, OK, OP, OB (officer of B), OX, Au (author, no
  office), RO (OA suspended: `player(..., ['suspended' => 1])` + officer row), PB (penalty-boxed officer of
  A: no rights), Adm, Adm+OA, each also with a slug. Rows: for each owner in {player Au, legacy player Au,
  park A, park B, park R, kingdom K, kingdom P} × visibility {private, park, kingdom, public} (skip
  kingdom-owner `park`) × status {active, deleted} plus two linked rows; scopes set as `scopeFor` would.
  Assert, for every viewer and row:
  1. `canView(row, v)` === row in `SELECT ... WHERE visibleWhere(v, 'g', false)` (active) and with
     `includeInactive` true.
  2. `manages(row, v)` === row in `SELECT ... WHERE ownerSql(v, 'g')`.
  3. `canEdit(row, v)` === `manages && status active && !read_only`.
  4. scope `mine` rows === `isPersonalOwner`; scope `ours` rows (Task 7 adds it; mark this assertion with
     `markTestIncomplete` until Task 7, then remove the mark there) === `manages && !isPersonalOwner`, active.
  5. `testSeededRandomRowsAgree`: `mt_srand(1218)`; 300 rows with random owner type/id (from the shape plus
     two ids that exist nowhere), visibility, scope ids (from the shape, 0, or a foreign id), status, slug
     (null or one of three); every viewer; assertions 1 and 2.
  6. `testHiddenEqualsMissing`: for Mem, Au, OB, Adm and signed out, `get(privateParkGame)` equals
     `get(999999999)` exactly (`assertSame` on the whole envelope).
- [ ] **Step 3: Failing scan test** `BattleGameAuthorColumnScanTest` (unit, no DB): for
  `class.BattleGame.php` and `class.BattleGameLayout.php`, every line containing `owner_mundane_id` must
  contain `// author` or `// legacy owner` or be a docblock / comment line. The message lists the
  offending lines. (Plans and collections have their own `owner_mundane_id` columns and are not scanned.)
- [ ] **Step 4: Run**: fail.
- [ ] **Step 5: Implement** S5. Change `visibleWhere` line 379. Change `BattleGameCollection` line 121
  (S5 text). Mark each remaining game `owner_mundane_id` line with its marker after you change it in
  Tasks 4 to 7; for this task mark the lines you touch and leave the scan red-but-skipped:
  `markTestSkipped('until Task 7')` at the top of the scan test, removed in Task 7 Step 6.
- [ ] **Step 6: Add rows** to `BattleGameVisibilityAgreementTest::setUp` (after line 47): one private park
  game of park A authored by `owner` and one kingdom game of K shared `kingdom`, so the phase 2 matrix also
  covers org rows. Its `testCustomOwnerSql` (line 165) stays as is.
- [ ] **Step 7: Run** the three tests, `BattleGameXCollectionsTest` (unit and integration) and
  `BattleGameFieldTest`: pass (except the two marked items).
- [ ] **Step 8: Commit**: `Battle games: ownerSql, visibleWhere for org owners, agreement and fuzz tests`.

**Call sites that pass a row to `canView`/`canEdit`/`manages` (verify each passes a full `SELECT *` game
row, or a collection row; fix any partial select):** `BattleGame` `get` 860/894/906, `update` 1361/1364,
`delete` 1478/1481, `copy` 1591/1611, `save` 1737/1744, `unsave` 1791, `unshare` 1896, `activity` 2091,
`ownedForSharing` 2220/2223; `BattleGameLayout` 64, 317, 1021/1027; `BattleGamePitch` 72/75;
`BattleGamePlay` 78, 221; `BattleGameFeedback` 224, 249; `BattleGameExport` 49; `BattleGameCollection` 166,
414, 448 (collection rows).

### Task 4: Create for an org, limits, author and last-edited, payloads

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php` (`create` 1292, `withDefaultCredit` 1262,
  `createLimitRefusal` 1272 split, `update` 1354/1370/1404, `delete` 1471, `get` 853, `cards` 984,
  `listMine` 964/971, new `ownersFor`, `ownerAllowed`, `ownerLabel`, `ownerPayload`)
- Create: `tests/Integration/BattleGameOrgOwnedTest.php`
- Modify: `tests/Integration/BattleGameTest.php` (add tests only)

- [ ] **Step 1: Failing tests** (`BattleGameOrgOwnedTest`, `use BattleGameFixture`, org shape as Task 3):
  - `testOwnersForMatchesTheFieldList`: `BattleGame::ownersFor($u)` === `(new BattleGameField())->ownersFor($u)`
    for every fixture viewer (with the flag on); with `BGL_ORG_OFF=1` (child process, or a subclass
    overriding `orgGamesEnabled` the way `BattleGameFeatures::flagConstant` is overridden in tests, D67) only `Me`.
  - `testWhoMayCreateForWhom`: OA creates for A (Status 0, row `owner_type park`, `owner_id A`,
    `owner_mundane_id OA`, `updated_by OA`, activity `create` detail `for park #A`); OK creates for A, for
    B (principality park) and for P; OP creates for B and P but not for K (3); OB cannot create for A (3);
    Mem cannot (3); RO cannot (3); Adm without officer rows cannot create for A (3); a retired park is not a
    target (3); unknown type (1); player with another uid (3).
  - `testOrgCreateDefaultCreditNamesTheOrg`: credit row `original_author`, `mundane_id` actor, `park_id A`.
  - `testOrgLimitAndDailyLimit`: 500 active games of A (bulk insert as `testActiveLimit` does, line 348)
    → create for A refused with the org message; the actor's 30-a-day author limit still applies to org
    creates; a player's 300 limit counts legacy rows (`owner_id 0`) too.
  - `testOfficersEditAndDeleteTheParksGame`: OK updates a game OA created (Status 0, `updated_by OK`); OB
    and Au get 3 (Au: 1 when the game is private: hidden equals missing); RO gets 3.
  - `testUpdateRechecksTheOwner`: move the game to another park directly in the DB, then call `update`
    as an officer of the old park only: Status 1 not found (private game) or 3 (shared game). The
    in-transaction re-check itself is reviewed by reading the code (a race cannot be forced in PHPUnit).
  - `testGetPayload`: `owner {type, id, label, persona}`, `author`, `last_edited` (null on a fixture row
    with `updated_by` NULL), `is_personal_owner`, `can_transfer`, `can_save` true for an officer of an org
    game they did not author, false for the player-owner of a player game.
  - `testCardsCarryOwnerTypeAndLabel`: search as OK shows a park card with `owner.type park`, `label` the
    park name, `is_mine false`, `can_manage true`.
  - In `BattleGameTest`: `testLegacyRowsStillBelongToTheirAuthor` (a `legacyGame` is editable by its
    author, listed in `listMine` and counted by the 300 limit).
- [ ] **Step 2: Run**: fail.
- [ ] **Step 3: Implement** S9 and S10 (domain side): `ownersFor(int $uid): array` returns
  `(new BattleGameField())->ownersFor($uid)` when `orgGamesEnabled()`, else only the `player` entry;
  private `ownerAllowed(int $uid, string $type, int $id): bool` loops over it (copy of
  `BattleGameField::ownerAllowed`, line 330). `ownerLabel($row)`: persona, `parkName`, `kingdomName`
  (`''` when gone). `listMine` uses `personalOwnerSql($uid, 'battlegame')`... the table there has no alias:
  rewrite its two queries with alias `g` (`FROM ork_battlegame g WHERE <personalOwnerSql> AND g.status = 'active'`).
  `delete` re-checks `manages` inside its transaction (`SELECT owner_type, owner_id, owner_mundane_id, status
  ... FOR UPDATE`). Mark every `owner_mundane_id` line you touch (`// author` or `// legacy owner`).
- [ ] **Step 4: Run** the new file, `BattleGameTest`, `BattleGameShareTest`, `BattleGameCopyTest`,
  `BattleGameSaveTest`, `BattleGameSearchTest`: pass.
- [ ] **Step 5: Commit**: `Battle games: create for a park or kingdom, org limits, author and last edited`.

### Task 5: Sharing an org game (scope snapshot, labels, hold placement)

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php` (`setVisibility` 2235, `setShareLink` 2294,
  `ownedForSharing` 2216, `scopeLabel` 2171, new `visibilityOptions`, new private `parkKingdom(int $parkId): int`)
- Modify: `tests/Integration/BattleGameOrgOwnedTest.php`, `tests/Unit/BattleGameOwnershipPureTest.php`

- [ ] **Step 1: Failing tests:**
  - `testOrgShareSnapshotsTheOrgNotTheActor`: OK (home park in X) shares A's game `park` → scope `[A, K]`;
    `kingdom` → `[A, K]`; `public` → `[A, K]`; kingdom K's game `kingdom` → `[0, K]`, `park` refused with the
    S7 message; then Mem sees the park-shared game, a member of A2 sees it at `kingdom`, X's members do not.
  - `testPlayerShareUnchanged`: a player game still snapshots the owner's home (existing
    `BattleGameShareTest` covers it; run it).
  - `testHoldOnAnOrgGame`: A's game shared `park`: OA has `can_unshare` false and `unshare` → 3; OK unshares
    (`hold_level kingdom`); OA now cannot raise visibility (3, hold message) nor release (`release` answers Status 1
    not found when `!canRelease`, line 1951; keep that unchanged); OK releases. Kingdom K's game shared `kingdom`: OK cannot unshare (3),
    an officer of K's parent unshares at `parent`, OK cannot release.
  - `testSetVisibilityRechecksTheOwnerUnderTheLock` (as Task 4's update test, for `set_visibility`).
  - Pure: `testVisibilityOptions` (the three owner types, labels and enabled flags of S7);
    `testScopeLabelForOrgPrivate` (through an integration call: `scopeLabel` of a private park row is
    `Only officers of <park>`; a private player row stays `Only you`).
- [ ] **Step 2: Run**: fail.
- [ ] **Step 3: Implement** S7. In `setVisibility`: replace lines 2255 to 2260 and 2276 to 2277 with the
  `ownerRef` / `scopeFor` logic; the locked `SELECT` (line 2267) adds owner columns and re-checks
  `manages`; the same for `setShareLink` (line 2330). `ownedForSharing`'s message (line 2224) becomes
  `Only the game's keepers can change who sees it.` for org rows and stays unchanged for player rows (a
  test may pin it: `grep -rn "Only the owner can change who sees" tests/` and keep it for players).
- [ ] **Step 4: Run** the new tests, `BattleGameShareTest`, `BattleGameModerationTest`,
  `BattleGameHoldReleaseAndCopyTest`: pass.
- [ ] **Step 5: Commit**: `Battle games: sharing and holds for games kept by a park or kingdom`.

### Task 6: Transfer

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php` (new `transfer`, `activity` 2062 adds `to_label`, new
  `HOLD_TRANSFER_MESSAGE` next to line 2110)
- Modify: `tests/Integration/BattleGameOrgOwnedTest.php`

- [ ] **Step 1: Failing tests** (one per S8 rule; name them `testTransfer...`):
  player → park (Au is OA; afterwards Au still manages while officer; remove Au's officer row and a fresh
  `BattleGame` instance shows the private game as not found to Au); park → player (OK takes it: owner
  `player OK`; OK's save row of it is deleted and `save_count` recounted); park → kingdom (OK; a `park`
  visibility becomes `kingdom` and two activity rows are written); park A → park A2 (OK); OA tries park A
  → kingdom K (3, not a target); player → another player (3); held game (3, message); same owner (1);
  target over its cap (1); player target without a home park for a park-shared game (1, message);
  not viewable (1, not found) vs viewable non-manager (3); read-only manager (3); flag off (1 "Not available.").
  `testTransferKeepsLineageCreditsLinkAndCounts` (parent/root/copy_count/credits/share_slug/published_at/
  updated_at unchanged; a copy's credit line now names the park); `testTransferHistoryHasToLabel`.
  `testConcurrentTransferIsRefused` (change the owner directly between the first read and the call, as
  Task 4).
- [ ] **Step 2: Run**: fail.
- [ ] **Step 3: Implement** S8. Use `lockRootThenRow` only if you touch counts (you do not): a plain
  `SELECT * ... FOR UPDATE` of the row is enough. Write the transfer detail as
  `$curType . ' #' . $curId . ' -> ' . $ownerType . ' #' . $ownerId`. In `activity()` add, for `transfer`
  rows, `'to_label' => <ownerLabel of the parsed target>` (regex `/-> (player|park|kingdom) #(\d+)$/`).
- [ ] **Step 4: Run**: pass. Also `BattleGameConcurrencyTest`.
- [ ] **Step 5: Commit**: `Battle games: transfer a game between a player, a park and a kingdom`.

### Task 7: Every other place that assumed one person (inventory)

**Files:** as listed per row below, plus `tests/Integration/BattleGameOrgOwnedTest.php`,
`tests/Integration/BattleGameSuggestAttendanceTest.php`, `tests/Unit/BattleGameSuggestTest.php`,
`tests/Unit/BattleGameSearchPureTest.php`.

The inventory below is from `grep -n "owner_mundane_id\|isOwnerOf\|canEdit\|is_mine\|'owner'" system/lib/ork3/class.BattleGame*.php`
on `b80b17d7`. Re-run the grep before starting; anything new gets a row.

| Where | Today | Change |
|---|---|---|
| `BattleGame::searchWhere` `mine` (2450) | `g.owner_mundane_id = U` | `personalOwnerSql(U, 'g')` |
| `BattleGame::searchWhere` new `ours` | — | `orgOwnerSql($viewer, 'g') ?? '0 = 1'` |
| `searchWhere` `park` (2459) | scope only | `((g.scope_park_id = P AND g.visibility <> 'private') OR (g.owner_type = 'park' AND g.owner_id = P))` (still ANDed with `visibleWhere`, so a park's private games list only for its managers) |
| `searchWhere` `kingdom` (2463) | scope only | `(... existing ... OR (g.owner_type = 'kingdom' AND g.owner_id IN (ks)))` |
| `normalizeFilters` (556) | scopes list | add `ours`; new keys `owner_type` (`park` or `kingdom`, else null) and `owner_id` (int, 0) parsed from `owner=park:12`; applied as `g.owner_type = '...' AND g.owner_id = N`; not in `FILTER_SWITCHES` (D41) |
| `BattleGame::save` (1740) | refuses `isOwnerOf` | refuses `isPersonalOwner` (message unchanged) |
| `BattleGame::get` (896, 898, 909, 948) | `isOwnerOf` for saved/can_save/hold | `isPersonalOwner` for saved and can_save; hold display keeps `isOwnerOf` (= manages) |
| `BattleGame::copy` (1597, 1626) | owner = caller | S9 (owner opts, limits split, `updated_by`) |
| `BattleGame::creditLine` callers (903) | parent persona | `ownerLabel($parent)` |
| `BattleGame::suggestCandidates` (2834 to 2849) | boosts park/kingdom shares | prefix the order with `(g.owner_type = 'park' AND g.owner_id = P) DESC,` and `(g.owner_type = 'kingdom' AND g.owner_id = K) DESC,`; add `g.owner_type, g.owner_id` to the SELECT list |
| `BattleGameSuggest::rank` (255 to 262) | +15 shared with park, +8 shared in kingdom | first `owner park = P`: +15, why `This park's own game`; else `owner kingdom = K`: +8, why `This kingdom's own game`; else today's two branches (pure; add unit cases) |
| `BattleGameLayout::adopt` (316) | `$mine = owner_mundane_id === uid` | `$mine = BattleGame::canEdit($g, $viewer)` (an officer adopting onto their field adds the layout to the park's game instead of copying it) |
| `BattleGameLayout::lockGame` (1048 to 1055) | `owner_mundane_id !== uid` | `!BattleGame::canEdit($g, $this->game()->viewer($uid))` on the locked `SELECT *` row |
| `BattleGameLayout::ownedGame` (1017) | `canEdit` | nothing (follows) |
| `BattleGamePitch::save` (72 to 76) | `canEdit` | nothing; message `Only the game's keepers can change this.` |
| `BattleGameCard` (369) | QR for `can_edit` with a slug | nothing (managers) |
| `BattleGameExport::json` (125 to 145) | writes no owner | nothing; add a test that the JSON has no `owner`, `owner_type`, `owner_id`, `author`, `updated_by` key at any depth |
| `BattleGameRunner` | no owner | nothing; add a test that `forPage` of a private park game works for OA and is not found for Mem |
| `BattleGamePlan` (288, 428) | `visibleWhere(viewer, 'g')` | nothing (default predicate is now the game rule); test: OA adds A's private game to a plan shared with A; Mem reading the plan sees "A game you cannot see" |
| `BattleGameCollection` (140, 174, 332, 377) | `visibleWhere(…, 'g')` | nothing; line 121 changed in Task 3; test: a collection holding A's private game shows it to OK, hides it from Mem |
| `BattleGameFeedback` (224, 249), `BattleGamePlay` (78, 221) | `canView` | nothing; test: OA logs a play of A's private game at A and leaves feedback |
| `BattleGameRandom` | `search` | nothing (follows) |
| `BattleGame::tagSuggest` (2658) | `visibleWhere` | nothing (follows) |
| `BattleGame::activity` (2076) | `isOwnerOf` | nothing (= manages) |

- [ ] **Step 1: Failing tests** for every "test:" cell above, plus `testOursScope` (OK sees A's, B's, K's and
  P's org games, not player games; Mem gets none; signed out `0 = 1`), `testParkRouteListsTheParksPrivateGamesToItsOfficersOnly`,
  `testOwnerFilter`, suggestion ranking (`BattleGameSuggestTest`: a park-owned game outranks an equal
  park-shared one; `BattleGameSuggestAttendanceTest`: the candidate order puts A's own games first).
  Remove the `markTestIncomplete` of Task 3 assertion 4.
- [ ] **Step 2: Run**: fail.
- [ ] **Step 3: Implement** the table.
- [ ] **Step 4:** Mark every remaining game `owner_mundane_id` line (`// author` / `// legacy owner`).
- [ ] **Step 5: Run** the whole battle game unit and integration filters (additions on, then
  `BGL_CA_OFF=1`, then `BGL_ORG_OFF=1`): pass.
- [ ] **Step 6:** Remove the `markTestSkipped` from `BattleGameAuthorColumnScanTest`; run it: pass.
- [ ] **Step 7: Commit**: `Battle games: library scopes, suggestions, layouts and additions follow org owners`.

### Task 8: Wiring (model, Ajax, page controller) and the real-constructor smoke harness

**Files:**
- Modify: `orkui/model/model.BattleGame.php` (delegates of S10)
- Modify: `orkui/controller/controller.BattleGameAjax.php` (`create` 419, `copyBody` 277, new `transfer`)
- Modify: `orkui/controller/controller.BattleGame.php` (`index` tabs 112 to 126, `create` 164, `edit` 186,
  `showGame` 228 to 294, `formConfig` 592)
- Modify: `config.dist.php`, `config.test.php`, `config.dev.php` (S11)
- Modify: `tests/Integration/BattleGameAjaxTest.php`, `tests/Integration/BattleGameFeaturesRealControllerSmokeTest.php`

- [ ] **Step 1: Failing tests.**
  - `BattleGameAjaxTest`: `create` with `owner_type=park&owner_id=A` as OA → `status 0`; as Mem → `status 3`;
    `transfer` without token → 3 with `csrf: true`; signed out → 5; OK moves A's game to K → `owner.type kingdom`.
    `copy` with `owner_type=park` → the copy is A's.
  - Smoke harness (`BattleGameFeaturesRealControllerSmokeTest`): in `makeData()` (line 101) add
    `$d['parkGame'] = $this->completeOrgGame('park', $this->o['A'], $owner, [], ['visibility' => 'private'])`
    and `$d['kingdomGame'] = $this->completeOrgGame('kingdom', $this->o['K'], $owner, [], ['visibility' => 'kingdom', 'scope_kingdom_id' => $this->o['K']])`.
    Add `'transfer'` to `DESTRUCTIVE` (line 350). Add a test
    `testOrgOwnedGamesThroughTheRealControllers`: for viewers `parkOfficer` (manages A), `kingOfficer`
    (manages A and K), `aMate`, `owner` (author, not an officer), `admin`, signed out: page
    `BattleGame/game/<parkGame>` (officers see the title, everyone else sees exactly the not-found page of
    `BattleGame/game/999999999`, compared after stripping the CSRF token and timestamps), Ajax `get` (officers
    status 0; others byte-equal to the answer for 999999999), `BattleGame/edit/<parkGame>` (officers get the
    form; others "Battle game not found."), and with the additions on `BattleGameX/card/<parkGame>` and
    `BattleGameX/run/<parkGame>` (officers render; others "Not found."). Run the whole smoke class: the new
    `transfer` action must be covered by `postFor` (it is: `id`, `owner_type`, `owner_id` are already posted,
    line 361) and must answer sanely for every viewer.
- [ ] **Step 2: Run**: fail.
- [ ] **Step 3: Implement.**
  - Ajax `transfer`: `$uid = $this->requireLogin(); $this->jsonOut($this->wireFromDomain($this->BattleGame->transfer((int) ($_POST['id'] ?? 0), $uid, $this->ownerTypeField(), (int) ($_POST['owner_id'] ?? 0))));`
    (it is a public method, so the smoke test's `publicMethods` finds it).
  - `index`: when `$uid > 0 && org_games_enabled()` and `owners_for($uid)` has an entry that is not
    `player`, add tab `['scope' => 'ours', 'label' => $label]` after `mine`, where `$label` is
    `<org label>'s games` when exactly one org entry exists, else `Our games`. Pass
    `$this->data['OrgOwners']` (the org entries) for the owner filter and the "New game for ..." links.
  - `create` page: `formConfig` gains `'owners' => org_games_enabled() ? owners_for($uid) : []` (only when
    `$game === null`), and `'preset_owner'` from `$_GET['owner']` (`type:id`, kept only if it is in the
    owners list).
  - `edit` page: `formConfig` gains `'owner' => $game['owner']` (read-only line).
  - `showGame`: when `can_edit`, `config.share` gains `owner_type`, `options` (from `visibility_options`,
    with the owner org's names for org games: park name and the park's kingdom name, or the kingdom name;
    `has_park`/`has_kingdom` true when those exist), and `config.transfer = ['targets' => <owners_for($uid)
    minus the current owner; for an org game the player entry is the actor>, 'current' => $game['owner']]`
    when `can_transfer`; `config.copyOwners = owners_for($uid)` when `can_copy` and there is more than one entry.
  - Config files: S11.
- [ ] **Step 4: Run** the Ajax test, the smoke test (on, `BGL_CA_OFF=1`, `BGL_ORG_OFF=1`, `BGL_LIB_OFF=1`
  for the library-off test), `BattleGamePureTest` (CSRF pin unchanged): pass.
- [ ] **Step 5: Commit**: `Battle games: org owners through the model, Ajax and pages; smoke harness covers officers of the owning org`.

### Task 9: UI

**Files:**
- Modify: `orkui/template/default/script/battlegame-core.js` (pure helpers), create
  `tests/js/bgl-core.owner.test.js`
- Modify: `orkui/template/default/script/battlegame-edit.js` (owner picker, around `save()` line 909)
- Modify: `orkui/template/default/script/battlegame-view.js` (share options, transfer, copy-to, history
  word at `ACTION_WORDS` ~line 343)
- Modify: `orkui/template/default/BattleGame_edit.tpl`, `BattleGame_game.tpl` (share panel 222 to 262,
  byline 270), `BattleGame_index.tpl` (card line 311, tabs, owner filter)
- Modify: `orkui/template/default/style/battlegame.css`
- Modify: `tests/e2e/battle-game-library.spec.ts` (new test, not run here)

- [ ] **Step 1: Failing JS tests** `bgl-core.owner.test.js` for new `BglCore` functions:
  `ownerKey({type, id}) -> 'park:12'`; `parseOwnerKey('park:12') -> {type:'park', id:12}` (null for
  anything else, including `'park:0'`, `'x:1'`, `'park:1e3'`); `ownerBadge(owner) -> {text, kind}`
  (`kind` `park|kingdom|null`; text `Park: <label>` / `Kingdom: <label>`; null for players);
  `historyWords({action:'transfer', to_label:'Rivermoor'}) -> 'Moved to Rivermoor'` (move the existing
  `historyLine` word logic from `battlegame-view.js` into core as `historyWords` so it is testable; keep
  the view's output identical for the other actions and test three of them).
- [ ] **Step 2: Run** `npm run test:js`: fail.
- [ ] **Step 3: Implement** core helpers, then the UI:
  - **Create form:** when `cfg.owners.length > 1`, a `<label class="bgl-owner-pick">Who keeps this game
    <select id="bgl-owner">` above the Basics section with one option per owner (`Me (<persona>)`, park
    and kingdom labels), preselected from `cfg.preset_owner`; `save()` adds `owner_type` and `owner_id` to
    the posted data only when `isNew`. Hint below: "Officers of a park or kingdom can all edit, share and
    delete its games." **Edit form:** a read-only line "Kept by <label>" with a link to the game page's
    "Who keeps this game" section (`BattleGame/game/<id>#bgl-owner`).
  - **Game page header:** an owner badge (`<span class="bgl-owner-badge bgl-owner-park">Park: Rivermoor</span>`)
    next to the title for org games. **Byline** (line 270): org game `Kept by <label> · Entered by <author>`;
    player game `Entered by <author>` (as today); then `· Last edited by <persona> on 14 Dec 2026` when
    `last_edited` is set and its id differs from the author's.
  - **Share panel:** iterate `config.share.options` instead of the hard-coded `$visOptions` (lines 225 to
    230); the "Set your home park" hint shows only for player games. Below the link box, when
    `config.transfer` exists, a "Who keeps this game" block (`id="bgl-owner"`): current keeper, a
    `<select id="bgl-transfer-to">` of targets and a "Move" button; `orkConfirm` text by direction:
    to an org: "Officers of <X> will be able to edit, share and delete it. You keep access only while you
    are one of them."; to me: "It becomes your own game. Officers of <X> lose access unless it is shared
    with them."; org to org: "Officers of <Y> take over from the officers of <X>." On success reload the page.
  - **Copy:** when `config.copyOwners` has more than one entry, a select `#bgl-copy-owner` next to "Copy to
    my games" (button label becomes "Make a copy"); the post adds `owner_type`/`owner_id`.
  - **Delete confirm** for an org game: "Delete this game for <X>? It disappears for every officer of <X>."
  - **History:** `transfer` reads "Moved to <to_label>".
  - **Library:** the `ours` tab; inside it, when `OrgOwners` has more than one entry, an owner `<select
    name="owner">` (submits with the filter form; values from `ownerKey`); a "New game for <X>" link per org
    (`BattleGame/create&owner=park:12`, note `&`, not `?`, D66). Cards (line 311): org cards show the badge
    and `<label> ·` instead of `By <persona> ·`; `is_mine` keeps "Yours".
  - **CSS:** `.bgl-owner-badge`, `.bgl-owner-park`, `.bgl-owner-kingdom`, `.bgl-owner-pick`, the transfer
    block; colours from `--ork-*` tokens with `html[data-theme="dark"]` counterparts; 390 px without
    overflow; tap targets 44 px; select text 16 px.
- [ ] **Step 4: e2e (write, do not run):** in `tests/e2e/battle-game-library.spec.ts` add
  "a park officer makes a park game, a park-mate cannot see it, the officer shares it with the park" using
  `loulee` (park 277 officer, README §10) and `Dex_FF`.
- [ ] **Step 5: Checks:** `npm run test:js`; README §9 items 6 and 7 greps on every changed template and
  script; the smoke test again (templates render for every viewer).
- [ ] **Step 6: Commit**: `Battle games: owner picker, badges, Our games tab and the transfer dialog`.

### Task 10: Vendor DOMPurify

Independent of Tasks 1 to 9 (do it first if you like). **Version 3.5.1**, the latest release on the npm
registry on 2026-12-18 (published 2026-12-02); it replaces the CDN's 3.1.6, which is older than
several published DOMPurify security fixes in the 3.2.x line (the builder does not need to verify CVE ids;
the owner asked for the vendored copy, and the newest release is the sensible pin). The API the library uses
(`DOMPurify.sanitize(html)` and `sanitize(html, {USE_PROFILES: {html: true}})`) is unchanged.

**Location:** `orkui/template/default/script/js/dompurify/`. **Not** `script/vendor/`: `.gitignore` line 39
is a bare `vendor`, which ignores every directory of that name (verified:
`git check-ignore -v orkui/template/default/script/vendor/dompurify/purify.min.js` → `.gitignore:39:vendor`).
`script/js/` already holds third-party code (`SCEditor`, `fullcalendar`, jQuery). The pre-commit tab
normaliser skips `*.min.js` (`.githooks/pre-commit` line 147), so the file stays byte-identical.

**Expected values (verified by the planner from the registry on 2026-12-18):**

| What | Value |
|---|---|
| tarball | `https://registry.npmjs.org/dompurify/-/dompurify-3.5.1.tgz` |
| npm `dist.integrity` | `sha512-9fRTM0QJhaSDzR2y4Ym59AW3J3wvNIsQrFQmDilCsExEA/Daks2t5UXh75tE38PB7v8S2/3+JP1UT89Zo9YvEg==` |
| sha256 of the `.tgz` | `a13c474a366d6541480de303d81602ee7c5c2f1f4f343e8ccb0cc004a4e9e7ca` |
| sha256 of `package/dist/purify.min.js` | `a13be6d8a4a810f42894a3112b219d642e403146100afee22d923a0ae9476d64` |
| SRI (sha384) of `purify.min.js` | `sha384-0wW2WsM7JTc/TTsxe+kNSzU+dvZH64ADzDeTAofsegjyZ0zHFqR13c2PNlRYidAV` |
| size | 31,296 bytes; first line `/*! @license DOMPurify 3.5.1 | (c) Cure53 and other contributors | Released under the Apache license 2.0 and Mozilla Public License 2.0 | ...` |
| license | `(MPL-2.0 OR Apache-2.0)`; the package ships `LICENSE` and `LICENSE-MPL` |

If any value differs, **stop** and report it; do not pick another version on your own.

**Files:**
- Create: `orkui/template/default/script/js/dompurify/purify.min.js`, `LICENSE`, `LICENSE-MPL`, `README.md`
- Modify: `orkui/template/default/BattleGame_edit.tpl` (lines 44 to 46), `BattleGame_game.tpl` (447 to 449)
- Modify: `orkui/template/default/script/battlegame-safe.js` (comment at line 4 only)
- Create: `tests/js/battlegame-dompurify-vendored.test.js`
- Modify: `tests/js/battlegame-safe-chrome.test.js`

- [ ] **Step 1: Fetch into a fresh scratch directory** (README: downloaded files are untrusted; keep them
  out of the repo until checked):

```bash
D="$SCRATCH/dompurify-3.5.1"; rm -rf "$D"; mkdir -p "$D/x" && cd "$D"
npm pack dompurify@3.5.1                      # writes dompurify-3.5.1.tgz (registry.npmjs.org is reachable)
npm view dompurify@3.5.1 dist.integrity license
sha256sum dompurify-3.5.1.tgz
tar -xzf dompurify-3.5.1.tgz -C x
sha256sum x/package/dist/purify.min.js; head -c 120 x/package/dist/purify.min.js; echo
openssl dgst -sha384 -binary x/package/dist/purify.min.js | openssl base64 -A; echo
cd /home/user/ORK3
```

  Compare every printed value with the table.
- [ ] **Step 2: Copy** `x/package/dist/purify.min.js`, `x/package/LICENSE`, `x/package/LICENSE-MPL` into
  `orkui/template/default/script/js/dompurify/` with `cp`, then `cmp` each against its source (no output).
  Do not ship `purify.min.js.map`; the file's last line (`//# sourceMappingURL=purify.min.js.map`) stays
  (changing it would break the pinned hash). Its only effect is a 404 when developer tools are open.
- [ ] **Step 3: README.md** in that directory: what it is and why it is here (owner decision, phase 11),
  version, tarball URL, `dist.integrity`, both sha256 values, the SRI, the license line, the date fetched,
  which pages load it, and **how to update**: the same five commands with the new version, copy, update
  `README.md`, the SRI in the two templates and `EXPECTED` in the test, run `npm run test:js`, commit as one.
- [ ] **Step 4: Failing test** `tests/js/battlegame-dompurify-vendored.test.js` (node, no DOM):
  1. the file exists and its sha256 equals the constant `EXPECTED_SHA256` (the table value) and the value
     written in `README.md`;
  2. `require()` of the file returns a function whose `.version === '3.5.1'` (in node DOMPurify has no
     window and returns its factory; `isSupported` is false, which is fine);
  3. no file in `orkui/template/default/BattleGame*.tpl`, `orkui/template/default/BattleGameX*.tpl`,
     `orkui/template/default/script/battlegame-*.js`, `orkui/template/default/script/battlegame-map/*.js`
     matches `/(cdnjs\.cloudflare\.com|cdn\.jsdelivr\.net|unpkg\.com)[^"'\s]*purify/i`;
  4. `BattleGame_edit.tpl` and `BattleGame_game.tpl` each reference `script/js/dompurify/purify.min.js`
     exactly once, before `battlegame-safe.js`, and the `integrity` attribute there equals the sha384 SRI
     computed from the file in the test (`crypto.createHash('sha384')`);
  5. `LICENSE` and `LICENSE-MPL` exist next to it.
- [ ] **Step 5: Templates.** Replace the three-line CDN tag in both templates with:

```php
<script src="<?= HTTP_TEMPLATE ?>default/script/js/dompurify/purify.min.js?v=<?= filemtime(__DIR__ . '/script/js/dompurify/purify.min.js') ?>"
	integrity="sha384-0wW2WsM7JTc/TTsxe+kNSzU+dvZH64ADzDeTAofsegjyZ0zHFqR13c2PNlRYidAV"></script>
```

  Keep `battlegame-safe.js` right after it; its fallback (D85) stays as is (it now covers a blocked or
  missing local file). Update the comment at `battlegame-safe.js` line 4 ("loaded from a CDN" → "the
  vendored copy in script/js/dompurify").
- [ ] **Step 6: Chrome test.** In `battlegame-safe-chrome.test.js` add a third case to `page()`: the
  vendored file loaded by `file://` path before `battlegame-safe.js`. Assert: the safe formatting survives
  (`<strong>`, `<em>`, the list, the https link), every hostile marker is absent from the DOM, and
  `document.title` is still `fixture` after a 300 ms wait (no `pwned-*`). Skipped when Chrome is missing
  (it is present in this container).
- [ ] **Step 7: Run** `npm run test:js`: pass. Run the smoke test (templates render).
- [ ] **Step 8: Commit** the four vendored files, two templates, `battlegame-safe.js` and the two tests:
  `Battle games: vendor DOMPurify 3.5.1 and load it from the repo instead of a CDN`.

**Out of scope (left on the CDN on purpose, listed in the hand-off):** `Survey_build.tpl` line 212 and
`Survey_take.tpl` line 98 (cdnjs 3.1.6, the survey module) and `revised-frontend/Playernew_index.tpl` line
4665 (jsdelivr `@3`, unpinned). They are other modules; the owner's decision was about the battle game pages.
Switching them is a two-line follow-up that reuses this file.

### Task 11: Documents

**Files:** `docs/superpowers/plans/2026-12-14-battle-game-library-README.md`,
`docs/superpowers/plans/2026-12-14-battle-game-library-HANDOFF.md`,
`docs/superpowers/plans/2026-12-14-battle-game-library-build-notes.md`, `docs/battle-game-library-guide.md`.

- [ ] README: §1 table gains row 11 (this plan); §5.1 migration list gains `2026-12-18 ... org-owned-games`;
  §5.5 protected columns add `owner_type`, `owner_id`, `updated_by`; §5.6 card adds `owner.type`,
  `owner.label`, `can_manage`; §5.7 viewer adds `manage_park_ids`, rule 2 reads "the viewer manages the
  row (phase 11)", `canEdit` "manages, active, not read-only", `visibleWhere`'s default owner predicate is
  `ownerSql`; §5.9 replaces the cdnjs paragraph with the vendored path and SRI; §5.10 adds `BGL_ORG_GAMES`;
  §5.11 games now write `transfer`; §5.12 signatures add `ownerRef`, `manages`, `isPersonalOwner`,
  `holdAllowedFor`, `ownerSql`, `personalOwnerSql`, `orgOwnerSql`, `ownersFor`, `transfer`, `orgGamesEnabled`,
  `visibilityOptions`, and `create`'s new parameters; §5.13 fixture adds `orgGame`, `completeOrgGame`,
  `legacyGame`; §8 gains D89 to D102 (below).
- [ ] HANDOFF: §4 migration 11 and "run it again after the deploy"; §5 `BGL_ORG_GAMES`; §6.5 DOMPurify is
  vendored; §7 Q3 resolved; §8 the out-of-scope survey CDN tags; §10 new counts.
- [ ] build-notes: a "Phase 11" section (what was built, test counts, anything not run).
- [ ] Guide: a section "Games your park or kingdom keeps" (who can create, edit, share, move them; that
  private means "the officers"; how to hand a game over when you step down).
- [ ] Commit: `Battle games: phase 11 documents (README D89 to D102, hand-off, guide)`.

---

## Acceptance criteria

1. A park officer creates a game for their park; every officer of the park, of its kingdom and of the
   kingdom above can edit, share and delete it; nobody else can see it while it is private (Tasks 3, 4).
2. `canView` = `visibleWhere`, `manages` = `ownerSql`, for the fixture matrix and 300 random rows (Task 3).
3. A private org game answers every non-manager exactly like a missing id (Tasks 3, 8).
4. A game moves player → org, org → the acting officer, org → org, with history; a held game cannot move;
   lineage, credits, link and counts are unchanged; the new player-owner's bookmark is dropped (Task 6).
5. Managers cannot hold their own org's game; a kingdom hold on a park game is released only by kingdom
   officers or admins (Task 5).
6. Library tabs, scope routes, suggestions, layouts, adopt, pitch, card, export, runner, plans,
   collections, play log and feedback behave per S6 and the Task 7 table (Task 7).
7. No game line reads `owner_mundane_id` without a marker (Task 3 scan).
8. `BGL_ORG_OFF=1`: no org creates, copies or transfers, no picker or tab; existing org games still belong
   to their orgs (Tasks 4, 8).
9. DOMPurify 3.5.1 is in the repo byte-identical to the registry file, with its licences; no battle game
   page names a CDN for it; the fallback still works (Task 10).
10. The whole battle game filter passes, additions on and off, org flag on and off; `npm run test:js`
    passes; the unit-suite baseline is unchanged (HANDOFF §9).

## Migration and rollback

- **Deploy order:** apply the migration (adds columns, backfills), deploy the code, restart
  `ork3-php8-app`, **apply the migration again** (catches games created by the old code in between; the
  legacy rule already keeps them visible to their authors, so this is tidiness, not safety).
- **Turning the feature off** is `define('BGL_ORG_GAMES', false);`: no new org games or transfers; existing
  ones stay with their orgs.
- **Rolling the code back** to before phase 11 makes the author (`owner_mundane_id`) the owner of every org
  game again, including authors who are no longer officers. Before a rollback, list them:
  `SELECT battlegame_id, title, owner_type, owner_id, owner_mundane_id FROM ork_battlegame WHERE owner_type <> 'player' AND status = 'active';`
  and decide per row (make them private first if in doubt:
  `UPDATE ork_battlegame SET visibility = 'private', share_slug = NULL WHERE owner_type <> 'player';`).
  Drop the columns (the DROP block in the migration) only after that.

## Risks

- **R1 Author leak through a missed check** (highest). Old code everywhere said "owner = `owner_mundane_id`".
  Mitigations: one predicate pair (`manages` / `ownerSql`); `isOwnerOf` delegates, so every existing caller
  follows; the scan test; agreement and fuzz tests; the real-constructor smoke test with the author as a
  viewer of a private park game.
- **R2 Broad reach of kingdom officers.** Every officer of a kingdom (and of a parent kingdom) manages every
  park game in it, exactly as for fields. That is the spec's "officer" (Q12), but it is wide: a kingdom
  officer can delete a park's games. There is no undelete (status `deleted` is admin-visible only and
  `restore` handles `removed` only). Follow-up candidate: let admins restore `deleted` org games.
- **R3 Holds by managers.** Forbidding holds at or below the owning org's level is new logic in a pure
  function every page uses. Player rows keep today's behaviour exactly (pinned by the existing tests).
- **R4 `visibleWhere` default changed.** Any future non-game caller that forgets its owner predicate gets an
  SQL error (fails closed). Collections were the only one and are fixed.
- **R5 Viewer cost.** One more query per viewer (parks of officer kingdoms); cached per instance.
- **R6 Rollback hands games to authors** (see above).
- **R7 DOMPurify jump 3.1.6 → 3.5.1 and recency.** 3.5.1 is 16 days old on the fetch date. Sanitised
  output can differ in edge cases; the chrome test checks the library's real cases. Pinning a version keeps
  a later CDN or registry change from reaching the site.
- **R8 Fixture method change** (D95): every existing test now gets `owner_id` filled; tests that insert
  `ork_battlegame` rows directly (`BattleGameTest` line 351, `BattleGameSuggestAttendanceTest` lines 149 and
  174) take the legacy branch, which the agreement test covers.
- **R9 Classification.** The migration carries a data UPDATE inside an `S` file; it is a no-op on the test
  render and idempotent. If the ork-db tooling ever lints `S` files for UPDATE, split the backfill into
  `2026-12-18b-...-backfill.sql` classified `PB`/`skip`.
- **R10 Plans and collections stay personal.** An officer who leaves keeps their plans; a park's shared plan
  is not a park asset. Making plans and collections org-owned is a follow-up with the same pattern.

## Spec deviations (add to README §8 in Task 11)

| # | Spec says | This phase does | Why |
|---|---|---|---|
| D89 | Q3 and call 24: a game belongs to a person; only fields may be org-owned | Games may be kept by a player, a park or a kingdom (`owner_type` `player|park|kingdom`, the field ENUM; "person" in the brief is `player`) | Owner decision on return (Q3: "Let park/kingdom own games too", "Build it now") |
| D90 | Owner column `owner_mundane_id` | `owner_type` + `owner_id` are the owner; `owner_mundane_id` keeps its name and means the author; a `player` row with `owner_id = 0` belongs to its `owner_mundane_id` (legacy rule, PHP and SQL); rows without `owner_type` (collections) are their `owner_mundane_id`'s | No rename across 14 code sites and two other tables; the legacy rule makes the deploy window and direct inserts safe |
| D91 | §11.1 "View private: owner only" | Private on an org game means its managers (officers of the org and of the kingdoms above it), read-only ones included for reading; admins still read no private game (Q23) | One rule for games and fields (§6.4 "for an org-owned field, owner means an officer of that org") |
| D92 | Holds: any officer of the scope; fields allow transfer while held | No hold at or below the owning org's level (`holdAllowedFor`); a held game cannot be transferred | Its own officers would hold and release their own game; a transfer could otherwise move a held game out of its holder's reach |
| D93 | Field transfer: player to org only | Games: player → org, org → the acting officer, org → org within the actor's `ownersFor`; never player → player | Hand-over both ways without moving a game to someone who did not ask for it |
| D94 | Save: "not their own" | Only a player-owner is refused; officers may save their org's games | An org game is not "theirs" in the Saved/Mine sense |
| D95 | README §5.13: fixture methods never change | `game()` gains default `owner_type`/`owner_id` (overridable) | Every existing test implied them; new helpers `orgGame`, `completeOrgGame`, `legacyGame` |
| D96 | README §5.9: DOMPurify 3.1.6 from cdnjs with SRI | DOMPurify 3.5.1 vendored in `orkui/template/default/script/js/dompurify/` (not `script/vendor/`: `.gitignore` ignores every `vendor` directory), same-origin with SRI; survey and revised-frontend pages unchanged | Owner decision ("Vendor it into the repo"); newer release with security fixes |
| D97 | — | `BGL_ORG_GAMES` (undefined = on) gates org creates, copies, transfers and the UI, never the read or manage rules | Launch control without handing games to authors |
| D98 | `visibleWhere` default owner test `owner_mundane_id = uid` | Default is `ownerSql` (games); collections pass their own | The default must be the game rule; a forgotten caller fails loudly |
| D99 | Library scopes `all/mine/saved/park/kingdom/public` | Adds `ours` (games the viewer manages through an org) and an `owner=park:N` / `kingdom:N` filter; `park`/`kingdom` scopes and scope routes also list that org's own games (private ones only to its managers) | "My games" vs "Our park's games" |
| D100 | README §5.11: games never log `transfer` | Games log `transfer` (`player #12 -> park #34`); `activity()` adds `to_label`; an org create logs `for park #N` | Hand-over must be auditable |
| D101 | — | `updated_by` column; the page shows "Last edited by" | Several officers edit one game |
| D102 | D65 candidate order and phase 8 ranking | A park's (kingdom's) own games come first and rank +15 (+8) with "This park's own game" | The park's own library is the best first suggestion |
