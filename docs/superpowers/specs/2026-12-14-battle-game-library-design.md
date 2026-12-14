# Battle Game Library: design

Date: 2026-12-14
Branch: `claude/awesome-noether-ajaguk`
Status: design only, written from a one-line request. Nothing is built. The calls in §4 are
defaults for the owner to confirm; §11 lists the questions behind them.

## 1. Intent

Reeves, champions and autocrats write battlegames in Google Docs, Discord posts and their
heads. A good game written for one park rarely reaches another, and a game that worked last
reign is rewritten from memory next reign.

The goal: **any player can write up a battlegame once, in a consistent shape (objective,
player counts, equipment, setup, rules, variants), keep it in their own library, and share it
with their park, their kingdom, everyone, or by link. Anyone who can see a game can copy it
into their own library and adapt it.**

## 2. Goals, non-goals, anti-goals

**Goals**

1. **Write a game**: a structured form with a fixed set of sections and a few numeric facts
   (players, teams, duration) so games are comparable and filterable.
2. **My library**: the games I wrote, the games I copied, and (phase 3) the games I saved.
3. **Share**: four visibility levels (private, park, kingdom, public) plus an unguessable
   link that works at any level.
4. **Browse and search**: one library page with text search and filters for purpose, tags,
   player count, class rules and scope.
5. **Copy (fork)**: one click makes my own editable copy of a game I can see, with credit to
   the original.
6. **Moderation**: officers can pull a game shared to their park or kingdom back out of
   that shared space; ORK admins can remove any game.

**Non-goals** (v1; each is a default, see §11)

- Running a game: scoring, teams, timers, live state. The legacy `Game` class and
  `ork_game*` tables (§5) do a version of that and are not touched or reused.
- Co-authors or shared edit rights. One owner per game. Others copy.
- Comments, ratings, reviews. Counts of copies and saves are the only signal.
- Images and field diagrams. Text only in v1 (phase 5 sketches how they would be added).
- Version history of a game.
- Linking a library game to an event schedule item (category `Battlegame` in
  `EventPlanning::CATEGORIES`). Sketched as phase 5.
- A JSON-gateway (`orkservice/Json`) API for third-party apps. Phase 5.
- Import from Google Docs or the Amtgard wiki.

**Anti-goals**

- A free-text blob. If a game is one big text box, the library cannot be filtered and every
  entry reads differently.
- A copy that silently stays tied to the original. A copy is mine; later edits to the
  original never change it.
- A private game leaking through search, counts, the copy chain or a guessable id.
- A public page that lets a signed-out visitor trigger writes.

## 3. User stories

- As a **player**, I write up "Mothman Hunt" with setup and rules, keep it private while I
  draft, then share it with my park.
- As a **reeve**, I search the library for "warm-up, 8 to 15 players, militia" before park day.
- As a **champion**, I copy a public game, change the respawn rule, and share my version with
  my kingdom; the page credits the original and its author.
- As an **autocrat**, I send one link to my reeve team in Discord; they can read the game
  without it being listed anywhere, and without logging in.
- As a **park officer**, I take an inappropriate game out of my park's shared list; the
  author still has it, set to private, and sees why.
- As an **ORK admin**, I remove a public game that breaks the rules of conduct.
- As a **signed-out visitor**, I can read public games and games I have a link to. I am asked
  to log in to copy, save or write one.

## 4. Decisions made on the owner's behalf (my calls)

1. **Anyone logged in may create games**, not only officers. Suspended or penalty-boxed
   players (`ork_mundane.suspended`, `penalty_box`) may read but not create, edit, copy or
   share.
2. **The feature is named "Battle Game Library"**; code name `BattleGame`, table prefix
   `ork_battlegame`, CSS/JS prefix `bgl-`. `Game` is taken (§5).
3. **Park and kingdom visibility mean the author's home park and kingdom**
   (`ork_mundane.park_id`, `kingdom_id`), **snapshotted on the game** when the visibility is
   set. An author who transfers parks does not drag old games with them; re-saving the
   visibility re-snapshots. There is no picker for "some other park".
4. **Kingdom visibility includes the kingdom's principalities and the other way round**: a
   viewer matches when their kingdom, or its `parent_kingdom_id`, equals the game's
   kingdom, or the game's kingdom is a principality of the viewer's. Park visibility is the
   exact park only.
5. **Visibility is a ladder**: public ⊃ kingdom ⊃ park ⊃ private. A kingdom-visible game is
   visible to its park too.
6. **The share link is separate from visibility.** A game at any level, including private,
   can have a link switched on. The link shows the game to anyone, signed in or not. It does
   not list the game anywhere. Switching it off, or regenerating it, kills the old link.
7. **Anyone who can view a game can copy it**, including via link. There is no per-game
   "no copies" switch. The copy starts **private**, owned by the copier, titled as the
   original (no "Copy of" prefix; the credit line says it).
8. **A copy records its direct parent and the root original.** The credit line shows the
   parent only if the viewer can still see the parent; otherwise it reads "Adapted from
   another game" with no name, title or link.
9. **Purposes are a fixed list in code; tags are free text.** Purposes drive the main
   filter and must stay clean. Tags are lower-cased, at most 8 a game, 30 characters each,
   letters, digits, spaces and hyphens.
10. **Long sections are Markdown**, rendered with Parsedown safe mode. Images in Markdown
    render as their alt text (no remote images, same reasoning as `Survey::renderMarkdown`).
11. **Deleting is soft.** The owner's delete sets `status = 'deleted'`; the row stays so
    copies keep their chain. Deleted games are invisible to everyone but ORK admins.
12. **An officer "unshare" drops the game to private and records who and why.** The author
    can edit it but cannot raise it above private again until an officer of that scope or an
    ORK admin clears the hold. An ORK-admin "remove" sets `status = 'removed'`.
13. **Shared text is checked with `ProfanityFilter`** when visibility is above private or a
    link is on (title, summary, tags; not the long Markdown sections, where false positives
    are likely and officers can unshare).
14. **Limits**: 300 active games a player; 30 creates or copies a player a day; text limits
    in §6.1. Enforced in the domain class, loosely (a race may pass by one).
15. **Edits are last-write-wins**, with one guard: the edit form posts the `updated_at` it
    loaded and the save is refused if the row has changed since (two tabs). One owner makes
    anything heavier unnecessary.
16. **The library lists at most what the viewer may see, decided in SQL**, not filtered in
    PHP after the fact, so counts and paging never reveal hidden games.
17. **Public games are indexable; link-only games are not** (`<meta name="robots"
    content="noindex">` on any page reached by slug, and on non-public games).

## 5. Constraints (verified in the codebase)

- **Layers**: SQL only in `system/lib/ork3/`; `orkui/model/` is the only way through;
  controllers never touch the DB. Templates are plain PHP `.tpl`. Reference module:
  `class.Survey.php` → `orkui/model/model.Survey.php` → `controller.Survey.php` (pages) +
  `controller.SurveyAjax.php` (JSON) → `orkui/template/default/Survey_*.tpl`.
- **`Game` is taken.** `system/lib/ork3/class.Game.php` and tables `ork_game`,
  `ork_game_team`, `ork_game_objective` (MyISAM, in `ork.sql`) are an old live-scoring
  feature, and `Game` is on the `JsonServer` list in `orkservice/Json/index.php`. Do not
  extend, rename or reuse them.
- **The JSON gateway exposes whole classes.** `orkservice/Json/index.php` lists class names;
  every public method becomes callable with `request[...]`. The new domain class takes a
  trusted `$uid` argument (as `Survey` does), so it must **not** be added to that list.
- **DB access**: `$this->db->Clear()` before every statement; `DataSet()` then `->Next()`;
  writes through `ExecuteChecked`; transactions through `BeginTrans` / `CommitTrans` /
  `RollbackTrans` (`system/lib/Yapo2/class.YapoMysql.php`). `Execute()` reports nothing.
  Copy the private helpers at the bottom of `class.Survey.php` (`fetchAll`, `fetchRow`,
  `exec`, `execAll`, `abort`, `lastInsertId`, `esc`, `ok`, `fail`, `denied`).
- **Authorization**: `Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK|AUTH_KINGDOM,
  $id, AUTH_EDIT|AUTH_CREATE)` already walks park → kingdom and principality → parent.
  ORK admin is `HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)` (`Survey::isOrkAdmin`).
- **CSRF** exists only per module: `Model_Survey::csrf_token()` / `csrf_valid()` keep a
  64-hex token in the session and `SurveyAjax` requires it in `X-CSRF-Token`. The session
  cookie has no `SameSite` attribute, so the header check is the real defence.
- **`page_title` is echoed unescaped** by `default.theme`; controllers must escape it
  (`Controller_Survey::setPageTitle`).
- **Migrations** are hand-run SQL in `db-migrations/YYYY-MM-DD-name.sql`, idempotent, with
  an entry in `tools/ork-db/manifests/migration-classification.json5`, applied to both `ork`
  and `ork_test`, followed by `docker restart ork3-php8-app` (APCu schema cache).
- **UI rules**: no native `alert` / `confirm` / `prompt`; tooltips use `data-tip`; dark mode
  via `html[data-theme="dark"]`; dates shown human-readable.
- **Pre-commit hook** reformats staged PHP and unstages `class.Authorization.php`. Never
  stage that file; never `git add -A`.

## 6. Data model

Migration `db-migrations/2026-12-14-battle-game-library.sql`, idempotent
(`CREATE TABLE IF NOT EXISTS`), classified `{ "class": "S", "render": "full" }`. New tables
only; no existing table changes.

### 6.1 `ork_battlegame`

```sql
CREATE TABLE IF NOT EXISTS ork_battlegame (
  battlegame_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_mundane_id  INT NOT NULL,
  title             VARCHAR(120) NOT NULL,
  summary           VARCHAR(300) NOT NULL DEFAULT '',   -- plain text, shown on cards
  -- Comparable facts. NULL = not stated.
  players_min       SMALLINT UNSIGNED NULL,
  players_max       SMALLINT UNSIGNED NULL,             -- NULL with a min = "N or more"
  team_count        VARCHAR(40) NOT NULL DEFAULT '',    -- free: "2", "2-4", "free for all"
  duration_minutes  SMALLINT UNSIGNED NULL,             -- typical length of one run
  class_rules       ENUM('any','full_class','militia','limited') NOT NULL DEFAULT 'any',
  -- Long sections, Markdown source. Rendered server-side, never stored as HTML.
  objective_md      TEXT NULL,
  setup_md          TEXT NULL,
  equipment_md      TEXT NULL,
  rules_md          TEXT NULL,
  victory_md        TEXT NULL,
  variants_md       TEXT NULL,
  notes_md          TEXT NULL,                          -- reeve notes, safety, what went wrong
  -- Sharing.
  visibility        ENUM('private','park','kingdom','public') NOT NULL DEFAULT 'private',
  scope_park_id     INT NOT NULL DEFAULT 0,             -- snapshot, set when visibility >= park
  scope_kingdom_id  INT NOT NULL DEFAULT 0,             -- snapshot, set when visibility >= park
  share_slug        CHAR(16) NULL,                      -- NULL = link off; [a-z0-9]
  -- Lineage.
  parent_id         INT UNSIGNED NULL,                  -- the game this was copied from
  root_id           INT UNSIGNED NULL,                  -- the first original in the chain
  copy_count        INT UNSIGNED NOT NULL DEFAULT 0,    -- direct + indirect copies of this row as root
  save_count        INT UNSIGNED NOT NULL DEFAULT 0,    -- phase 3
  -- Lifecycle and moderation.
  status            ENUM('active','deleted','removed') NOT NULL DEFAULT 'active',
  hold_by           INT NULL,                           -- officer/admin who unshared or removed it
  hold_at           DATETIME NULL,
  hold_reason       VARCHAR(300) NULL,
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  published_at      DATETIME NULL,                      -- first time visibility left private
  PRIMARY KEY (battlegame_id),
  UNIQUE KEY uq_share_slug (share_slug),
  KEY idx_owner (owner_mundane_id, status, updated_at),
  KEY idx_public (status, visibility, updated_at),
  KEY idx_park (scope_park_id, status, visibility),
  KEY idx_kingdom (scope_kingdom_id, status, visibility),
  KEY idx_parent (parent_id),
  KEY idx_root (root_id),
  FULLTEXT KEY ft_title_summary (title, summary)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
```

Text limits enforced in the domain class: each `*_md` section 20,000 characters; the whole
game 60,000.

### 6.2 Purposes and tags

```sql
-- Fixed vocabulary: the key is one of BattleGame::PURPOSES. Up to 5 a game.
CREATE TABLE IF NOT EXISTS ork_battlegame_purpose (
  battlegame_id  INT UNSIGNED NOT NULL,
  purpose        VARCHAR(24) NOT NULL,
  PRIMARY KEY (battlegame_id, purpose),
  KEY idx_purpose (purpose, battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- Free tags, stored normalized (lower case, single spaces). Up to 8 a game.
CREATE TABLE IF NOT EXISTS ork_battlegame_tag (
  battlegame_id  INT UNSIGNED NOT NULL,
  tag            VARCHAR(30) NOT NULL,
  PRIMARY KEY (battlegame_id, tag),
  KEY idx_tag (tag, battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
```

`BattleGame::PURPOSES` (key → label), one constant, the single source for the form, the
filter and validation, in the way `EventPlanning::CATEGORIES` is for schedule categories:

| key | label |
|---|---|
| `warmup` | Warm-up |
| `ditch` | Ditch / line fighting |
| `park_day` | Park day battlegame |
| `event` | Large event battlegame |
| `quest` | Quest / roleplay |
| `training` | Training / drill |
| `newcomer` | Newcomer friendly |
| `youth` | Youth / family |
| `small_turnout` | Small turnout |
| `tournament` | Tournament / competitive |
| `siege` | Siege / objective |
| `other` | Other |

Purposes are a VARCHAR key, not an ENUM, so adding one is a code change with no migration.

### 6.3 Saves (phase 3) and activity (phase 4)

```sql
-- A player's bookmark of someone else's game. Phase 3.
CREATE TABLE IF NOT EXISTS ork_battlegame_save (
  mundane_id     INT NOT NULL,
  battlegame_id  INT UNSIGNED NOT NULL,
  saved_at       DATETIME NOT NULL,
  PRIMARY KEY (mundane_id, battlegame_id),
  KEY idx_game (battlegame_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- Who changed sharing or moderated what. Phase 4. Not a content history.
CREATE TABLE IF NOT EXISTS ork_battlegame_activity (
  activity_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  mundane_id     INT NOT NULL,
  action         ENUM('create','copy','visibility','link_on','link_off','delete',
                      'unshare','release','remove','restore') NOT NULL,
  detail         VARCHAR(300) NULL,
  created_at     DATETIME NOT NULL,
  PRIMARY KEY (activity_id),
  KEY idx_game (battlegame_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
```

All four later tables go in the one migration file so phases 3 and 4 need no second
migration; unused tables cost nothing.

### 6.4 The visibility rule (one place)

`canView(row, viewer)` where `viewer = {uid, park_id, kingdom_id, parent_kingdom_id,
is_admin, via_slug}`:

1. `status = 'removed'` or `'deleted'` → ORK admin only.
2. Owner → yes.
3. `via_slug` matches `share_slug` → yes (signed in or not).
4. `visibility = 'public'` → yes (signed in or not).
5. Signed in and `visibility = 'kingdom'` and the kingdoms match per call 4 → yes.
6. Signed in and `visibility IN ('park','kingdom')` and `scope_park_id = viewer.park_id` → yes.
7. Officer of the game's scope (§8) for a game with `visibility IN ('park','kingdom')` → yes.
8. Otherwise no, answered as **not found**, never "forbidden" (do not confirm existence).

The same rule exists twice by necessity: a pure PHP function for single-row checks
(`BattleGame::canView`, static, unit-tested) and a SQL `WHERE` builder for lists
(`BattleGame::visibleWhere($viewer)`). An integration test asserts they agree over a matrix
of fixture rows (§10).

### 6.5 Search and filters

`BattleGame::search($viewer, $filters, $offset, $limit)`, server-paginated (25 a page, max
100), filters normalized by `normalizeFilters()`:

| filter | SQL |
|---|---|
| `q` (text) | `MATCH(title, summary) AGAINST (? IN BOOLEAN MODE)` with operators stripped and `*` appended per word; under 3 characters falls back to `title LIKE 'q%'` |
| `scope`: `all` / `mine` / `saved` / `park` / `kingdom` / `public` | narrows `visibleWhere` |
| `purpose[]` | `EXISTS` on `ork_battlegame_purpose` (any of) |
| `tag[]` | `EXISTS` on `ork_battlegame_tag` (all of) |
| `players` (I have N people) | `players_min <= N AND (players_max IS NULL OR players_max >= N)`; games with no min are included |
| `class_rules` | equality |
| `max_minutes` | `duration_minutes <= ?` (NULL excluded when set) |
| `sort`: `recent` (default) / `copies` / `saves` / `title` | whitelisted column map |

Returns `{total, rows[]}`; rows carry card fields only (no Markdown bodies).

## 7. How it is built

### 7.1 Files

| File | Role |
|---|---|
| `db-migrations/2026-12-14-battle-game-library.sql` | tables in §6 |
| `tools/ork-db/manifests/migration-classification.json5` | one new entry |
| `system/lib/ork3/class.BattleGame.php` | domain: all SQL, auth, validation, Markdown |
| `orkui/model/model.BattleGame.php` | thin snake_case delegates; CSRF token |
| `orkui/controller/controller.BattleGame.php` | pages |
| `orkui/controller/controller.BattleGameAjax.php` | JSON |
| `orkui/template/default/BattleGame_index.tpl` | library: search, filters, cards, tabs |
| `orkui/template/default/BattleGame_view.tpl` | one game, read view, print stylesheet |
| `orkui/template/default/BattleGame_edit.tpl` | create/edit form with live preview |
| `orkui/template/default/style/battlegame.css` | `bgl-*`, tokens from `--ork-*`, both themes |
| `orkui/template/default/script/battlegame-index.js`, `-edit.js`, `-view.js` | one IIFE each, configured by `window.BglConfig` |
| `tests/Unit/BattleGamePureTest.php`, `tests/Integration/BattleGameTest.php`, `tests/Support/BattleGameFixture.php`, `tests/e2e/battle-game-library.spec.ts` | §10 |
| `docs/battle-game-library-guide.md` | user guide, at release |

### 7.2 Domain class: `BattleGame extends Ork3`

Envelope as `Survey`: `['Status' => 0, 'Error' => ''] + payload`; `1` bad request or
validation (`Errors` map when per-field); `3` not authorized; not-found is `1`.
`$uid` is always the session user passed down by the controller; `0` means signed out.

```php
// Pure (static, no DB) — unit tested
public const PURPOSES, CLASS_RULES, VISIBILITIES, SECTION_FIELDS, UPDATE_FIELDS, LIMITS;
public static function canView(array $row, array $viewer): bool;
public static function canEdit(array $row, array $viewer): bool;       // owner, active, not suspended
public static function maxVisibility(array $row): string;              // 'private' while a hold is set
public static function normalizeTags($raw): array;                     // lower, trim, dedupe, cap 8
public static function normalizePurposes($raw): array;                 // whitelist, cap 5
public static function normalizeFilters(array $raw): array;
public static function validateFields(array $fields): array;           // field => message
public static function creditLine(?array $parent, bool $parentVisible): ?array;

// Identity and auth
public function viewer(int $uid, ?string $slug = null): array;         // loads park/kingdom/parent/admin/suspended
public function isOrkAdmin(int $uid): bool;
public function canModerate(int $uid, array $row): bool;               // §8
public function visibleWhere(array $viewer, string $alias = 'g'): string;

// Read
public function getRow(int $id): ?array;
public function getBySlug(string $slug): ?array;
public function get(int $id, array $viewer): array;                    // row + purposes + tags + rendered HTML + credit + flags
public function search(array $viewer, array $filters, int $offset, int $limit): array;
public function tagSuggest(array $viewer, string $prefix): array;      // tags on games the viewer can see
public function renderMarkdown(?string $md): string;                   // Parsedown safe mode, images -> alt text

// Write (owner)
public function create(int $uid, array $fields): array;                // -> BattleGameId
public function update(int $id, int $uid, array $fields, string $loadedUpdatedAt): array;
public function setVisibility(int $id, int $uid, string $visibility): array;  // snapshots scope ids, profanity check
public function setShareLink(int $id, int $uid, string $mode): array;  // 'on' | 'off' | 'regenerate'
public function copy(int $id, int $uid, ?string $slug = null): array;  // one transaction; bumps root copy_count
public function delete(int $id, int $uid): array;                      // soft

// Phase 3
public function save(int $id, int $uid): array;  public function unsave(int $id, int $uid): array;

// Phase 4 (moderation)
public function unshare(int $id, int $uid, string $reason): array;     // officer of scope, or admin
public function release(int $id, int $uid): array;                     // clears the hold
public function remove(int $id, int $uid, string $reason): array;      // admin
public function restore(int $id, int $uid): array;                     // admin
```

Rules inside the class, not the controller:

- Every write re-loads the row and checks ownership or `canModerate` against **the row**,
  never a scope or owner id from the request.
- `update` writes only keys in `UPDATE_FIELDS`; `visibility`, `share_slug`, `owner`,
  lineage, counts, `status` and hold columns are **not** in it and have their own methods.
- `setVisibility` above private requires: owner not suspended; no hold; owner has a home
  park (for `park`) or kingdom (for `kingdom`); a non-empty title, objective and rules;
  profanity check passes. It sets `scope_*` from the owner's current home and
  `published_at` once.
- `copy` reads the source under `canView` (with the slug if one was presented), inserts the
  new row with `visibility = 'private'`, `share_slug = NULL`, `parent_id = source`,
  `root_id = source.root_id ?? source.battlegame_id`, copies purposes and tags, and
  increments `copy_count` on the root, all in one transaction. Hold and status never copy.
- Slugs: 16 characters of `[a-z0-9]` from `random_bytes`, retried on collision (pattern:
  `Survey::generateSlug`, doubled in length because the slug alone grants read).
- Multi-statement writes (create, update with tags/purposes, copy, delete with count
  adjust) run in a transaction and roll back on the first failed statement.

### 7.3 Model: `Model_BattleGame extends Model`

One-line snake_case delegates (`get`, `search`, `create`, `update`, `set_visibility`,
`set_share_link`, `copy`, `delete`, `can_moderate`, `viewer`, ...). The only place under
`orkui/` that instantiates `BattleGame`. Also `csrf_token()` / `csrf_valid($presented)`,
same shape as `Model_Survey` with its own session key `battlegame_csrf`.

### 7.4 Pages: `Controller_BattleGame`

| Route | Who | Page |
|---|---|---|
| `BattleGame` / `BattleGame/index` | anyone | Library. Tabs: All, My park, My kingdom, Mine, Saved (phase 3). Signed out sees public only and a log-in prompt in place of the other tabs. |
| `BattleGame/view/{id}` | per `canView` | Read view: facts strip, sections, tags, credit line, Copy, Save, Share, Edit (owner), Print. |
| `BattleGame/s/{slug}` | anyone with the link | Same template, resolved by slug, `noindex`. Copy passes the slug along. |
| `BattleGame/create` | signed in, not suspended | Empty form. |
| `BattleGame/edit/{id}` | owner | Form. |
| `BattleGame/index/Park/{id}`, `/Kingdom/{id}` | signed in | Library pre-filtered to that scope (still through `visibleWhere`; an outsider sees only that scope's public games). Phase 3. |

The constructor loads the model and sets `$this->data['BattleGameCsrf']`. A view that fails
`canView` renders the standard not-found page, the same for "does not exist" and "not
yours". Titles go through an escaping `setPageTitle`.

Navigation: a "Battle Games" entry in the user dropdown in
`orkui/template/default/default.theme` (beside "View Profile", around line 634) linking to
`BattleGame/index`; "Battle games" links in the park and kingdom profile link lists
(`orkui/template/revised-frontend/Parknew_index.tpl`, `Kingdomnew_index.tpl`, where
"Manage Surveys" sits) to the scope-filtered library (phase 3). A What's New entry in
`orkui/whats_new_content.php` at release.

### 7.5 JSON: `Controller_BattleGameAjax`

`index.php?Route=BattleGameAjax/<action>`, POST `FormData`, JSON out through `jsonOut()`.
Envelope: `{status:0, ...}`; `{status:1, error, errors?}`; `{status:3, error, csrf?}`;
`{status:5, error}` not logged in. Keys lower snake_case on the wire; the controller is the
seam from the domain's PascalCase envelope, as in `SurveyAjax`.

| Action | Login | CSRF | Request | Success payload |
|---|---|---|---|---|
| `search` | no | no | `q, scope, purpose[], tag[], players, class_rules, max_minutes, sort, page` | `total, page, rows[{id, title, summary, players_min, players_max, duration_minutes, class_rules, purposes[], tags[], visibility, owner{id, persona}, copy_count, save_count, updated_at, mine, saved}]` |
| `get` | no | no | `id` or `slug` | `game{...card fields, team_count, sections{objective_html,...}, credit, can_edit, can_copy, can_moderate, share_url?}`; Markdown source only when `can_edit` |
| `tags` | no | no | `prefix` | `tags[]` (max 10) |
| `preview_md` | yes | no | `md` | `html` |
| `create` | yes | yes | fields | `id` |
| `update` | yes | yes | `id, updated_at`, fields | `updated_at`; `{status:1, stale:true}` when the row moved |
| `set_visibility` | yes | yes | `id, visibility` | `visibility, scope_label` |
| `share_link` | yes | yes | `id, mode` | `share_url` or null |
| `copy` | yes | yes | `id`, `slug?` | `id` (the new game) |
| `delete` | yes | yes | `id` | — |
| `save` / `unsave` (phase 3) | yes | yes | `id`, `slug?` | `saved, save_count` |
| `unshare` / `release` / `remove` / `restore` (phase 4) | yes | yes | `id, reason?` | `visibility, status` |

`CSRF_EXEMPT = ['search', 'get', 'tags', 'preview_md']`, checked in the constructor exactly
as `SurveyAjax::requireCsrf` does. Exempt actions write nothing. `share_url` is only ever
returned to the owner.

No `orkservice` (SOAP/JSON gateway) surface in v1 (§5). Phase 5 sketch: a separate
`class.BattleGameService.php` whose methods take `Token` and resolve the user through
`Ork3::$Lib->authorization->IsAuthorized()`, read-only (`GetBattleGame`,
`SearchBattleGames`), added to the `JsonServer` list and documented in
`docs/api/battle-games.md` in the style of `docs/api/authorization.md`.

### 7.6 The form

One page, sections in reading order: Title, Summary, Purposes (chips), facts row (players
min/max, teams, minutes, class rules), then Objective, Setup, Equipment, Rules, Victory,
Variants, Notes as Markdown textareas with a preview toggle, then Tags (chip input with
suggestions from `tags`). Sharing is **not** on the form: it lives in a Share panel on the
view page (visibility radio with the snapshotted park and kingdom named, link on/off/
regenerate with a copy button), so saving content can never change who sees it. Empty
sections are omitted from the read view. Client preview uses the pinned `marked` +
DOMPurify pair the survey builder already loads; the stored render is always the server's.

## 8. Permissions matrix

"Officer" = `HasAuthority($uid, AUTH_PARK, scope_park_id, AUTH_EDIT)` for a park-visible
game, `HasAuthority($uid, AUTH_KINGDOM, scope_kingdom_id, AUTH_EDIT)` for a kingdom-visible
one (kingdom authority already covers its parks). Public games have no officer tier in v1:
ORK admin only (§11 Q6).

| Action | Signed out | Player (not owner) | Owner | Officer of scope | ORK admin |
|---|---|---|---|---|---|
| View public | yes | yes | yes | yes | yes |
| View park / kingdom game | no | if in scope | yes | yes | yes |
| View private | no | no | yes | no | no |
| View by link (any level) | yes | yes | yes | yes | yes |
| View deleted / removed | no | no | no | no | yes |
| Create | no | yes¹ | — | yes¹ | yes¹ |
| Edit content, tags | no | no | yes¹ | no | no |
| Change visibility, link | no | no | yes¹ ² | no | no |
| Copy | no | if can view¹ | yes¹ | if can view¹ | if can view¹ |
| Save (phase 3) | no | if can view | — | if can view | if can view |
| Delete | no | no | yes | no | no (uses remove) |
| Unshare to private / release hold | no | no | no | yes | yes |
| Remove / restore | no | no | no | no | yes |

¹ Not while suspended or penalty-boxed. ² Not above private while a hold is set.

Admins and officers never edit someone else's content, and admins do not read private
games through the UI; moderation acts on what was shared.

## 9. Validation and security

- **AuthZ**: every action resolves the row by id (or slug) and decides from the row and the
  session user. No owner, scope or visibility value from the request is trusted. Lists use
  `visibleWhere` in SQL. Not-found and not-allowed are indistinguishable to the caller.
- **IDOR on copy / save**: both run `canView` first; a slug is honoured only if it equals
  that row's `share_slug`.
- **Lineage leak**: `get` runs `canView` on the parent before naming it (call 8).
  `copy_count` is a number only; there is no "list of copies" endpoint.
- **CSRF**: `X-CSRF-Token` required on every mutating action (§7.5). Pages are GET and
  never write (no view counter, no "last seen").
- **XSS**: every template echo through `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`; JSON
  embedded in pages with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`;
  client rendering by `textContent`, except server-rendered section HTML, which is
  Parsedown safe mode output passed through DOMPurify before `innerHTML`. Markdown links
  limited to `http`, `https`, `mailto` and rendered `rel="noopener nofollow ugc"`; images
  rendered as alt text. `page_title` escaped. Tags restricted to `[a-z0-9 -]` at input.
- **SQL injection**: integers cast `(int)`; strings through the class `esc()`; enum-like
  inputs (`visibility`, `class_rules`, `purpose`, `sort`, `scope`) matched against
  constants and never interpolated raw; the FULLTEXT query has boolean operators stripped
  before quoting; `LIKE` input has `%` and `_` escaped.
- **Input limits**: lengths per §6.1 checked with `mb_strlen`; numbers bounded
  (players 1..2000, `players_max >= players_min`, minutes 1..1440); arrays capped before
  iteration; a raw POST body over 256 KB is refused before validation.
- **Abuse**: limits in call 14; `ProfanityFilter` on shared title, summary and tags (call
  13); suspended players read-only.
- **Enumeration**: ids are sequential, so the view route must answer identically for
  missing and hidden games (same page, same status, no timing-dependent extra query worth
  caring about). Slugs are 16 random characters (about 82 bits).
- **Privacy**: a game shows its author's persona and a profile link, nothing else about
  them. A private game shows nothing to anyone else.
- **Indexing**: `noindex` on slug pages and on every non-public game; public games are not
  added to `class.Sitemap.php` in v1.

## 10. Testing

Matches the existing setup: PHPUnit suites `unit` and `integration` (`phpunit.xml.dist`,
sandbox DB `ork_test`, `ork3_test_db_available()` skip guard), Playwright in `tests/e2e`.

- **Unit (`tests/Unit/BattleGamePureTest.php`, no DB)**: `canView` over the full matrix
  (four visibilities × owner / same park / same kingdom / principality-parent pair / other
  kingdom / signed out / admin × link or not × three statuses); `canEdit`; `maxVisibility`
  under a hold; `normalizeTags` (case, spacing, illegal characters, cap, dedupe);
  `normalizePurposes`; `normalizeFilters` (unknown sort and scope fall back; page clamps);
  `validateFields` (each limit, min > max, empty title); `creditLine` with a hidden parent;
  `CSRF_EXEMPT` and `UPDATE_FIELDS` pinned, as `SurveyPureTest` pins the survey lists;
  `renderMarkdown` drops raw HTML, `javascript:` links and images.
- **Integration (`tests/Integration/BattleGameTest.php` with
  `tests/Support/BattleGameFixture.php`, a trait modelled on `SurveyOrgFixture` that owns
  and deletes its rows)**: create → update → tags and purposes replaced, not appended;
  stale `updated_at` refused; visibility snapshots the owner's park and kingdom and
  survives the owner moving park; `search` returns exactly the rows `canView` allows for
  each fixture viewer (**the SQL rule and the PHP rule agree**), with correct `total`;
  each filter; link on / off / regenerate and that an old slug stops resolving; copy by a
  viewer, by a link holder, and refused for a non-viewer; copy is private, carries tags,
  sets `parent_id` / `root_id`, bumps the root's `copy_count`, and rolls back whole on a
  forced failure; soft delete hides the game and keeps the copy's credit anonymous;
  another player's `update` / `delete` / `set_visibility` / `share_link` are refused;
  suspended owner cannot publish; profanity in a shared title is refused but allowed while
  private; daily and total limits; (phase 4) officer unshare, hold blocks re-publish,
  release, admin remove / restore, officer of a different park refused.
- **Controller-level** (pattern of `tests/Integration/EventRsvpAjaxTest.php` /
  `LegendAjaxOriginTest.php`): a mutating action without `X-CSRF-Token` answers
  `{status:3, csrf:true}`; signed out answers `status:5`; `get` on a hidden id and on a
  missing id give byte-identical bodies.
- **Browser (`tests/e2e/battle-game-library.spec.ts`, serial, grown per phase)**, using the
  local accounts `survey-roles.spec.ts` uses (`Emily_BH` and `Dex_FF` share a kingdom,
  `Carter_EtH` is in another, `loulee` is a park officer, `admin`): signed-out library shows
  public only; create, reload, edit; share to park and see it as a park-mate but not as an
  outsider; link opens signed out; copy lands in Mine as private with a credit line; a
  `<script>` title and a Markdown `<img onerror>` render inert; dark theme and a 390px
  viewport without overflow. Add `"test:e2e:battlegames"` to `package.json`.
- No JS unit tests planned: the scripts are thin. If the tag chip input grows logic, it gets
  a `tests/js/*.test.js` file under the existing `npm run test:js`.
- During the build run unit tests and the phase's own specs; full e2e near merge only.

## 11. Phases

Each phase ships on its own and leaves the site working.

1. **Write and keep (private library).** Migration (all tables); domain class read/write
   for owner; model; `BattleGame/index` (Mine only), `create`, `edit`, `view`; Markdown
   render; purposes and tags; soft delete; CSRF; unit and integration tests for the above.
   Nav entry in the user dropdown. Useful alone: a personal battlegame notebook.
2. **Share and browse.** Visibility with snapshots; `canView` + `visibleWhere`; library
   tabs and search with filters and paging; share link and `BattleGame/s/{slug}`;
   signed-out public view; profanity check; limits; `noindex`; the agreement test; e2e spec.
3. **Copy and save.** Copy with lineage and credit line; `copy_count`; saves and the Saved
   tab; sort by copies / saves; park and kingdom profile links and scope-filtered routes;
   print stylesheet.
4. **Moderation.** Officer unshare / release, admin remove / restore, hold banner for the
   author, activity log, an "Removed games" filter for ORK admins.
5. **Later, each its own spec.** Field-diagram images (reuse the survey image pipeline:
   GD re-encode, per-game budget, own asset dir and a test dir in `config.test.php`);
   attach a library game to an event schedule item; read-only JSON-gateway service and
   `docs/api/battle-games.md`; "report this game"; kingdom "featured" shelf; sitemap.

At release (after phase 2 at the earliest): a What's New entry and
`docs/battle-game-library-guide.md`.

## 12. Open questions and assumptions

Each has a default already applied above; changing one is local unless noted.

| # | Question | Default taken | Cost of changing |
|---|---|---|---|
| Q1 | Who may create games: every player, or officers only? | Every logged-in, non-suspended player (call 1). | Small: one check in `create` / `copy`. |
| Q2 | "For a variety of purposes": is that the kind of game, or the kind of use? | A fixed multi-select purpose list (§6.2) plus free tags. The list itself needs the owner's eye. | Small: a constant. |
| Q3 | Does a game belong to a person or to a park / kingdom? | A person. Park and kingdom are audiences, not owners; a game does not pass to the next reeve. | Large: org ownership needs scope columns, officer edit rights and a hand-over story. Decide before phase 2. |
| Q4 | Which park and kingdom does "share with my park" mean? | The author's home ones, snapshotted (call 3). No sharing to a park you are not in. | Medium: a scope picker plus a rule for who may post into a park. |
| Q5 | Should shared games be readable without logging in? | Public and link games yes; park and kingdom games need a login. | Small. |
| Q6 | Is moderation of public games needed beyond ORK admins? | No. Officers moderate only their own scope; no report button in v1. | Medium: a report queue (phase 5). |
| Q7 | Can an author forbid copying? | No. Viewing implies copying (call 7); text can be copied by hand anyway. | Small: one column and one check. |
| Q8 | Should copies stay linked for updates ("the original changed")? | No. A copy is independent; only the credit line links them. | Large (diff / merge); not recommended. |
| Q9 | Structured equipment and class lists, or free text? | Free Markdown for equipment; one `class_rules` enum. | Medium: child tables and a filter. |
| Q10 | Images and field diagrams in v1? | No (phase 5). Text describes the field. | Medium: the survey image pipeline is the model. |
| Q11 | Comments, ratings, "we ran this" reports? | None. Copy and save counts only. | Medium to large, plus moderation load. |
| Q12 | Tie-in to the event schedule's Battlegame items? | None in v1 (phase 5). | Medium, touches `EventPlanning`. |
| Q13 | Third-party / mobile API? | None in v1; the class stays off the `JsonServer` list (§5). | Medium: Token-taking facade (phase 5). |
| Q14 | Principalities: does kingdom visibility cross the parent / principality line? | Yes, both ways (call 4). | Small: one predicate, in two places. |
| Q15 | Feature name and where it lives in the nav. | "Battle Game Library", user dropdown; park and kingdom links in phase 3. | Trivial. |
| Q16 | Should ORK admins be able to read private games? | No (not through the UI). | Trivial, but a privacy decision. |
| Q17 | Does any of this touch the legacy `Game` class / `ork_game*` tables? | No. Left exactly as they are. | — |

## 13. Left to the builder

- Exact markup, class names, card layout and the filter bar's behaviour on phones.
- Whether the CSRF helper is copied into `Model_BattleGame` or lifted into a shared trait
  used by it and `Model_Survey` (do not change `SurveyAjax` behaviour either way).
- How `viewer()` caches the per-request park / kingdom / admin lookups.
- Whether `tags` suggestions are cached in `GhettoCache`.
- The print stylesheet's details.
- The exact boolean-mode sanitiser for `q`, as long as the tests in §10 hold.
