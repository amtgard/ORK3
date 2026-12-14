# Battle Game Library: design

Date: 2026-12-14
Branch: `claude/awesome-noether-ajaguk`
Status: design only. Nothing is built. The calls in §4 are defaults for the owner to
confirm; §14 lists the questions behind them.

**Unverified input, read this first.** The game metadata in §6 (team modes, life and respawn
rules, objective types, class restrictions, props) was meant to be derived from a research
reference at `docs/superpowers/research/2026-12-14-amtgard-battlegame-structure.md`. That
file did not exist when this spec was finished (checked four times). §6.2 to §6.6 are
therefore written from general knowledge of the Amtgard Rules of Play, **not from the
reference**. Before phase 1 is built, the vocabularies in §6.3 must be reconciled against
that file's attribute taxonomy. The design keeps every vocabulary in one PHP catalogue and
stores keys as `VARCHAR`, so reconciling is a code change, not a schema change.

## 1. Intent

Reeves, champions and autocrats write battlegames in Google Docs, Discord posts and their
heads. A good game written for one park rarely reaches another, and a game that worked last
reign is rewritten from memory next reign.

The goal: **any player can write up a battlegame once, in the shape a battlegame really has
(who plays, in what teams, with how many lives, toward which objectives, with which classes
and props, on what field), keep it in their own library, and share it with their park, their
kingdom, everyone, or by link. Anyone who can see a game can copy it and adapt it.**

A second, later part: **draw the field.** Most groups play on one or two sites. A site is
drawn once as a reusable base (its shape, its trees, its parking lot), and each game lays
its starts, spawns and objectives on top.

## 2. Goals, non-goals, anti-goals

**Goals**

1. **Write a game** through a structured form: player counts, team structure, lives and
   respawn, typed objectives with their own parameters, class and equipment restrictions,
   props, variants, plus free text for setup and rules.
2. **My library**: games I wrote, copied, and (phase 3) saved.
3. **Share**: private, park, kingdom, public, plus an unguessable link at any level.
4. **Browse and search** with filters on the structured facts.
5. **Copy (fork)** a game I can see into my own editable copy, with credit.
6. **Moderation**: officers can pull a game out of their park's or kingdom's shared space;
   ORK admins can remove any game.
7. **Field bases** (phase 5): saved, reusable drawings of a playing site on a 5 ft grid, with
   an arbitrary playable shape, permanent features, no-go zones and off-field context.
   Owned by a player, a park or a kingdom; shared with the same visibility model.
8. **Game layouts** (phase 6): zero or more layouts per game, each optionally on top of a
   field base, placing team starts, spawns, objectives, walls, boundaries and terrain.
   Read-only rendering on the game page and export to SVG, PNG and print.

**Non-goals** (v1; each is a default, see §14)

- Running a game: scoring, timers, live state. The legacy `Game` class and `ork_game*`
  tables (§5) do a version of that and are not touched or reused.
- Co-authors on a game. One owner per game. Others copy. (Field bases can be org-owned.)
- Comments, ratings, reviews. Copy and save counts are the only signal.
- Content version history of a game's text. (Field bases are versioned, §7.3, because
  layouts depend on them.)
- Linking a library game to an event schedule item (`EventPlanning::CATEGORIES`
  `Battlegame`). Phase 7.
- A JSON-gateway (`orkservice/Json`) API for third-party apps. Phase 7.
- Import from Google Docs or the Amtgard wiki.
- GPS, satellite tiles or real-world map projection. The grid is a drawing, not a survey.
- Encoding the Rules of Play. The form records what a game says; it does not check that a
  class restriction is legal.

**Anti-goals**

- A free-text blob. If a game is one big text box the library cannot be filtered.
- A form so long nobody finishes it. Only a title is needed to save a draft; a short list
  is needed to share (§8.2); every structured block is skippable.
- A copy that silently stays tied to the original.
- A private game or field leaking through search, counts, the copy chain, a layout that
  sits on it, or a guessable id.
- A public page that lets a signed-out visitor trigger writes.
- A heavy front-end dependency for the map editor. Vanilla JS and SVG only.
- A layout that puts a spawn in the parking lot. No-go zones are enforced by the server.

## 3. User stories

- As a **player**, I write up "Mothman Hunt", keep it private while I draft, then share it
  with my park.
- As a **reeve**, I search for "warm-up, 12 people, militia, two teams, under 20 minutes".
- As a **game author**, I say the game is team-based with two even teams, three lives each,
  respawn at base on a 30 count, and add two objectives: "capture the flag, 3 captures to
  win" and "score 10 points". The form asks for exactly the numbers each one needs.
- As a **champion**, I copy a public game, change the respawn rule, and share my version
  with my kingdom; the page credits the original.
- As an **autocrat**, I send one link to my reeve team; they read the game without logging in.
- As a **park officer**, I draw "City Park, Field 3" once: an L-shaped playable area, the
  tree line, the creek, and the parking lot as a no-go zone marked "cars, stay out". It
  belongs to the park, so the next officer can edit it.
- As a **game author**, I drop my game onto Field 3: drag two team starts, mirror them to
  the other side, drop three numbered capture points, and see that spawns are 110 ft apart.
- As a **traveller**, I add a second layout of the same game on another park's field.
- As a **reeve on the day**, I open the game on a tablet, see the layout, and print it.
- As a **park officer**, I take an inappropriate game out of my park's shared list.
- As an **ORK admin**, I remove a public game that breaks the rules of conduct.
- As a **signed-out visitor**, I read public games and games I have a link to.

## 4. Decisions made on the owner's behalf (my calls)

Library:

1. **Anyone logged in may create games.** Suspended or penalty-boxed players
   (`ork_mundane.suspended`, `penalty_box`) may read but not create, edit, copy or share.
2. **Names.** Feature "Battle Game Library"; code name `BattleGame`; tables `ork_battlegame*`;
   CSS/JS prefix `bgl-`. `Game` is taken (§5).
3. **Park and kingdom visibility mean the owner's home park and kingdom**
   (`ork_mundane.park_id`, `kingdom_id`), **snapshotted** when visibility is set. A player
   who transfers does not drag old games along; re-saving visibility re-snapshots.
4. **Kingdom visibility crosses the principality line both ways** (viewer's kingdom or its
   `parent_kingdom_id` equals the game's kingdom, or the reverse). Park is the exact park.
5. **Visibility is a ladder**: public ⊃ kingdom ⊃ park ⊃ private.
6. **The share link is separate from visibility.** Any game, even a private one, can have a
   link. It shows the game to anyone, signed in or not, and lists it nowhere. Switching it
   off or regenerating it kills the old link.
7. **Anyone who can view a game can copy it.** The copy starts private, with the same title.
8. **A copy records its parent and the root original.** The credit names the parent only if
   the viewer can see it; otherwise "Adapted from another game".
9. **Vocabularies live in one code catalogue** (`BattleGameCatalog`): purposes, team modes,
   life and respawn modes, objective types with their parameter definitions, restriction
   kinds, prop kinds, map element types. Tags are free text.
10. **Structured first, text second.** Facts that filter or compare are columns or typed
    child rows; narrative (setup, rules, reeve notes) is Markdown, rendered with Parsedown
    safe mode with images shown as alt text.
11. **Deleting is soft** (`status = 'deleted'`), so copies keep their chain.
12. **Officer "unshare" drops a game to private with a recorded reason and a hold**; the
    owner cannot raise it again until the hold is released. Admin "remove" sets
    `status = 'removed'`.
13. **`ProfanityFilter` runs on shared short text** (title, summary, tags, team, objective,
    prop and label names), not on long Markdown.
14. **Limits**: 300 active games a player; 30 creates or copies a day; per-game row caps in
    §6; text and JSON size caps in §6 and §7.
15. **Edits are last-write-wins with a stale check**: the form posts the `updated_at` it
    loaded; a save against a changed row is refused.
16. **Lists are filtered in SQL**, so counts and paging never reveal hidden rows.
17. **Public games are indexable; link pages and non-public games are `noindex`.**

Map:

18. **One cell is 5 ft, always.** It is a constant in the schema, not a setting. Every
    length shown to a person is in feet.
19. **The canvas is bigger than the field.** A base is a rectangle of cells (the canvas);
    each cell is exactly one of **playable**, **no-go**, or **context** (everything else).
    The playable area is a painted cell mask, so any shape is possible; rectangle, line and
    polygon tools are just ways of painting cells.
20. **No-go zones are first-class and belong to the base.** They are permanent, named, may
    carry a safety note, render red-hatched with a legend entry, and can never be playable.
    A game's own boundaries and out-of-bounds areas are a different, weaker thing that lives
    in the layout.
21. **A layout pins a base version.** Editing a base that layouts depend on creates a new
    version; existing layouts keep rendering the version they pinned. The layout's owner is
    told "this field has changed", sees their elements re-checked against the new version,
    and chooses to move to it. Nothing is ever moved or dropped automatically.
22. **A pinned base version outlives the base.** If the base is deleted, or made private,
    layouts on it still draw the pinned geometry. They cannot be moved to newer versions.
23. **Sharing a layout shares the base's drawing, not its details.** A viewer of the game
    sees the pinned shape, features and no-go zones (with their safety notes, which exist to
    be read). The base's name, address and notes show only if that viewer can view the base.
    The base's owner is told this when a base is first used by someone else's layout is not
    possible (others cannot see a private base), so in practice this covers the owner's own
    private bases and bases later made private.
24. **Field bases may be owned by a park or kingdom; games may not.** A site outlives the
    officer who drew it. A game is one person's design.
25. **Layouts have no visibility of their own.** They are part of their game.
26. **Layout elements point at the game's teams and objectives by id.** Deleting a team or
    objective does not delete map elements: the reference is cleared, the element stays and
    the layout is flagged for review.
27. **The server never draws.** It validates and stores JSON. All rendering (view, editor,
    export) is one client-side SVG renderer, so there is one picture of the truth.
28. **A background image underlay is deferred** (§10.6): it needs upload storage, a
    calibration step and a decision about hosting map screenshots.
29. **Validation has two levels.** Errors block saving (out of bounds, element in a no-go
    zone, oversize). Warnings never block (spawns too close, uneven distances).

## 5. Constraints (verified in the codebase)

- **Layers**: SQL only in `system/lib/ork3/`; `orkui/model/` is the only way through;
  controllers never touch the DB. Templates are plain PHP `.tpl`. Reference module:
  `class.Survey.php` → `orkui/model/model.Survey.php` → `controller.Survey.php` (pages) +
  `controller.SurveyAjax.php` (JSON) → `orkui/template/default/Survey_*.tpl`.
- **`Game` is taken.** `system/lib/ork3/class.Game.php` and tables `ork_game`,
  `ork_game_team`, `ork_game_objective` (MyISAM, in `ork.sql`) are an old live-scoring
  feature, and `Game` is on the `JsonServer` list in `orkservice/Json/index.php`. Do not
  extend, rename or reuse them. New child tables are `ork_battlegame_team` and
  `ork_battlegame_objective`; mind the near-collision when grepping.
- **The JSON gateway exposes whole classes.** `orkservice/Json/index.php` lists class
  names; every public method becomes callable with `request[...]`. The new domain classes
  take a trusted `$uid` (as `Survey` does), so they must **not** be added to that list.
- **DB access**: `$this->db->Clear()` before every statement; `DataSet()` then `->Next()`;
  writes through `ExecuteChecked`; transactions through `BeginTrans` / `CommitTrans` /
  `RollbackTrans` (`system/lib/Yapo2/class.YapoMysql.php`). `Execute()` reports nothing.
  Copy the private helpers at the bottom of `class.Survey.php` (`fetchAll`, `fetchRow`,
  `exec`, `execAll`, `abort`, `lastInsertId`, `esc`, `ok`, `fail`, `denied`).
- **Authorization**: `Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK|AUTH_KINGDOM,
  $id, AUTH_CREATE)` walks park → kingdom and principality → parent. This spec uses
  `AUTH_CREATE` as "officer of that scope", the bar `Survey::canCreate` set. ORK admin is
  `HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)`.
- **CSRF** exists only per module: `Model_Survey::csrf_token()` / `csrf_valid()` keep a
  64-hex token in the session and `SurveyAjax` requires it in `X-CSRF-Token`. The session
  cookie has no `SameSite` attribute, so the header check is the real defence.
- **A typed catalogue with per-type parameters already has a house pattern**:
  `class.SurveyTypes.php` (`CATALOG`, `defaultSettings`, `validateSettings`), pure and
  unit-tested. `BattleGameCatalog` follows it.
- **Front-end conventions**: no framework and no bundler for page scripts. Plain IIFEs
  configured by a `window.*Config` object. Logic that needs tests is a UMD module with no
  DOM access, loaded by `node --test` (`tests/js/evb-core.*.test.js` against
  `orkui/template/revised-frontend/script/event-board/evb-core.js`). PNG export already
  exists as a hand-drawn canvas (`event-board/evb-image.js`). SortableJS, `marked` and
  DOMPurify are loaded pinned from CDN by the survey builder.
- **`ork_class`** (`class_id`, `name`, `active`) is the list of Amtgard classes.
- **`page_title` is echoed unescaped** by `default.theme`; controllers must escape it.
- **Migrations** are hand-run SQL in `db-migrations/YYYY-MM-DD-name.sql`, idempotent, with
  an entry in `tools/ork-db/manifests/migration-classification.json5`, applied to `ork` and
  `ork_test`, followed by `docker restart ork3-php8-app` (APCu schema cache).
- **UI rules**: no native `alert` / `confirm` / `prompt`; tooltips use `data-tip`; dark mode
  via `html[data-theme="dark"]`; dates shown human-readable.
- **Pre-commit hook** reformats staged PHP and unstages `class.Authorization.php`. Never
  stage that file; never `git add -A`.

## 6. Data model: games

Migration `db-migrations/2026-12-14-battle-game-library.sql` (phases 1 to 4), idempotent
(`CREATE TABLE IF NOT EXISTS`), classified `{ "class": "S", "render": "full" }`. New tables
only. Every table: `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci`
(omitted below for space).

### 6.1 `ork_battlegame`: one row per game, the filterable core

```sql
CREATE TABLE IF NOT EXISTS ork_battlegame (
  battlegame_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_mundane_id  INT NOT NULL,
  title             VARCHAR(120) NOT NULL,
  summary           VARCHAR(300) NOT NULL DEFAULT '',   -- plain text, shown on cards
  difficulty        ENUM('unset','beginner','intermediate','advanced') NOT NULL DEFAULT 'unset',
  -- Players. NULL = not stated.
  players_min       SMALLINT UNSIGNED NULL,
  players_max       SMALLINT UNSIGNED NULL,             -- NULL with a min = "N or more"
  players_ideal     SMALLINT UNSIGNED NULL,
  reeves_min        TINYINT UNSIGNED NULL,
  -- Teams (keys: BattleGameCatalog::TEAM_MODES). Rows in ork_battlegame_team.
  team_mode         VARCHAR(16) NOT NULL DEFAULT 'unset', -- teams|free_for_all|asymmetric|cooperative|unset
  team_count_min    TINYINT UNSIGNED NULL,
  team_count_max    TINYINT UNSIGNED NULL,
  -- Time.
  duration_min      SMALLINT UNSIGNED NULL,             -- minutes, typical run
  duration_max      SMALLINT UNSIGNED NULL,
  time_limit        SMALLINT UNSIGNED NULL,             -- minutes, a hard clock; NULL = none
  rounds            TINYINT UNSIGNED NULL,
  -- Classes and lives: game-wide defaults; a team row may override.
  class_mode        VARCHAR(16) NOT NULL DEFAULT 'unset', -- full_class|militia|limited|unset
  life_mode         VARCHAR(16) NOT NULL DEFAULT 'unset', -- limited|unlimited|single|team_pool|unset
  life_count        SMALLINT UNSIGNED NULL,             -- per player, or the pool for team_pool
  respawn_mode      VARCHAR(16) NOT NULL DEFAULT 'unset', -- base|respawn_point|wave|in_place|none|unset
  death_count       SMALLINT UNSIGNED NULL,             -- the count a dead player waits, as called
  -- Narrative, Markdown source. Rendered server-side, never stored as HTML.
  setup_md          TEXT NULL,
  rules_md          TEXT NULL,                          -- special rules beyond the structured facts
  reeve_md          TEXT NULL,                          -- reeve notes, safety, what went wrong
  -- Sharing.
  visibility        ENUM('private','park','kingdom','public') NOT NULL DEFAULT 'private',
  scope_park_id     INT NOT NULL DEFAULT 0,             -- snapshot, set when visibility >= park
  scope_kingdom_id  INT NOT NULL DEFAULT 0,
  share_slug        CHAR(16) NULL,                      -- NULL = link off; [a-z0-9]
  -- Lineage.
  parent_id         INT UNSIGNED NULL,
  root_id           INT UNSIGNED NULL,
  copy_count        INT UNSIGNED NOT NULL DEFAULT 0,    -- kept on the root
  save_count        INT UNSIGNED NOT NULL DEFAULT 0,    -- phase 3
  layout_count      TINYINT UNSIGNED NOT NULL DEFAULT 0,-- phase 6; "has a field layout" filter
  -- Lifecycle and moderation.
  status            ENUM('active','deleted','removed') NOT NULL DEFAULT 'active',
  hold_by           INT NULL,
  hold_at           DATETIME NULL,
  hold_reason       VARCHAR(300) NULL,
  created_at        DATETIME NOT NULL,
  updated_at        DATETIME NOT NULL,
  published_at      DATETIME NULL,
  PRIMARY KEY (battlegame_id),
  UNIQUE KEY uq_share_slug (share_slug),
  KEY idx_owner (owner_mundane_id, status, updated_at),
  KEY idx_public (status, visibility, updated_at),
  KEY idx_park (scope_park_id, status, visibility),
  KEY idx_kingdom (scope_kingdom_id, status, visibility),
  KEY idx_players (status, players_min, players_max),
  KEY idx_parent (parent_id),
  KEY idx_root (root_id),
  FULLTEXT KEY ft_title_summary (title, summary)
);
```

Mode columns are `VARCHAR` keys checked against the catalogue, not `ENUM`s, so the
research reconciliation and later additions need no migration. `'unset'` is a real value
meaning "the author did not say"; it is never guessed. Each `*_md` is capped at 20,000
characters.

### 6.2 Child tables: typed rows

All child rows are owned by their game, capped per game, and replaced by id on save:
a row posted with an id is updated, without one is inserted, and an existing row missing
from the post is deleted, in one transaction. Ids are stable across saves because layouts
reference them (call 26).

```sql
-- Teams / sides / roles. Max 12 a game. Empty for free_for_all unless roles are needed.
CREATE TABLE IF NOT EXISTS ork_battlegame_team (
  team_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  name           VARCHAR(40) NOT NULL,                -- "Attackers", "Red", "Monsters"
  color          VARCHAR(12) NOT NULL DEFAULT '',     -- palette key (§10.5), not a hex value
  role           VARCHAR(16) NOT NULL DEFAULT 'team', -- team|attackers|defenders|monsters|neutral|solo_role
  size_mode      VARCHAR(12) NOT NULL DEFAULT 'even', -- even|fixed|ratio|remainder
  size_min       SMALLINT UNSIGNED NULL,              -- fixed: players
  size_max       SMALLINT UNSIGNED NULL,
  size_ratio     TINYINT UNSIGNED NULL,               -- ratio: parts, e.g. 1 vs 3
  life_mode      VARCHAR(16) NULL,                    -- NULL = the game's default
  life_count     SMALLINT UNSIGNED NULL,
  respawn_mode   VARCHAR(16) NULL,
  death_count    SMALLINT UNSIGNED NULL,
  note           VARCHAR(300) NOT NULL DEFAULT '',
  PRIMARY KEY (team_id),
  KEY idx_game (battlegame_id, sort)
);

-- Objectives and end conditions. Max 12 a game. Type keys and params: §6.3.
CREATE TABLE IF NOT EXISTS ork_battlegame_objective (
  objective_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  type           VARCHAR(24) NOT NULL,
  role           VARCHAR(12) NOT NULL DEFAULT 'win',  -- win|secondary|bonus|end
  team_id        INT UNSIGNED NULL,                   -- NULL = every team; else that team's goal
  label          VARCHAR(80) NOT NULL DEFAULT '',     -- "Capture the enemy banner"
  points         SMALLINT UNSIGNED NULL,              -- what completing it scores, if scored
  params         TEXT NOT NULL,                       -- JSON object, validated per type
  note           VARCHAR(300) NOT NULL DEFAULT '',
  PRIMARY KEY (objective_id),
  KEY idx_game (battlegame_id, sort),
  KEY idx_type (type, battlegame_id)
);

-- Class, ability, equipment and other restrictions. Max 40 a game.
CREATE TABLE IF NOT EXISTS ork_battlegame_restriction (
  restriction_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  team_id        INT UNSIGNED NULL,                   -- NULL = everyone
  kind           VARCHAR(16) NOT NULL,                -- class|ability|equipment|enchantment|level|monster|game_item
  class_id       INT NULL,                            -- ork_class.class_id when kind = class
  subject        VARCHAR(60) NOT NULL DEFAULT '',     -- free text for the other kinds: "Fireball", "Bows", "Relics"
  rule           VARCHAR(12) NOT NULL,                -- allowed|banned|limited|required
  limit_count    SMALLINT UNSIGNED NULL,              -- limited: how many
  limit_per      VARCHAR(8) NULL,                     -- game|team|player
  note           VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (restriction_id),
  KEY idx_game (battlegame_id),
  KEY idx_class (class_id, rule)
);

-- Props and equipment the game needs. Max 30 a game.
CREATE TABLE IF NOT EXISTS ork_battlegame_prop (
  prop_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  kind           VARCHAR(16) NOT NULL,                -- flag|base_marker|boundary|team_marker|token|game_item|timer|target|structure|other
  label          VARCHAR(60) NOT NULL,
  quantity       SMALLINT UNSIGNED NULL,
  quantity_per   VARCHAR(8) NOT NULL DEFAULT 'game',  -- game|team|player
  required       TINYINT(1) NOT NULL DEFAULT 1,
  note           VARCHAR(200) NOT NULL DEFAULT '',
  PRIMARY KEY (prop_id),
  KEY idx_game (battlegame_id, sort)
);

-- Named variants. Max 10 a game. A variant is described, not a second full game.
CREATE TABLE IF NOT EXISTS ork_battlegame_variant (
  variant_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  title          VARCHAR(80) NOT NULL,                -- "Small turnout", "Hard mode"
  players_min    SMALLINT UNSIGNED NULL,              -- optional: when this variant applies
  players_max    SMALLINT UNSIGNED NULL,
  description_md TEXT NOT NULL,                       -- what changes; max 5,000 characters
  PRIMARY KEY (variant_id),
  KEY idx_game (battlegame_id, sort)
);

-- Fixed vocabulary (BattleGameCatalog::PURPOSES). Up to 5 a game.
CREATE TABLE IF NOT EXISTS ork_battlegame_purpose (
  battlegame_id  INT UNSIGNED NOT NULL,
  purpose        VARCHAR(24) NOT NULL,
  PRIMARY KEY (battlegame_id, purpose),
  KEY idx_purpose (purpose, battlegame_id)
);

-- Free tags, normalized (lower case, single spaces, [a-z0-9 -]). Up to 8 a game.
CREATE TABLE IF NOT EXISTS ork_battlegame_tag (
  battlegame_id  INT UNSIGNED NOT NULL,
  tag            VARCHAR(30) NOT NULL,
  PRIMARY KEY (battlegame_id, tag),
  KEY idx_tag (tag, battlegame_id)
);

-- Phase 3: a player's bookmark of someone else's game.
CREATE TABLE IF NOT EXISTS ork_battlegame_save (
  mundane_id     INT NOT NULL,
  battlegame_id  INT UNSIGNED NOT NULL,
  saved_at       DATETIME NOT NULL,
  PRIMARY KEY (mundane_id, battlegame_id),
  KEY idx_game (battlegame_id)
);

-- Phase 4: sharing and moderation events for games and fields. Not a content history.
CREATE TABLE IF NOT EXISTS ork_battlegame_activity (
  activity_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  subject_type   ENUM('game','field') NOT NULL DEFAULT 'game',
  subject_id     INT UNSIGNED NOT NULL,
  mundane_id     INT NOT NULL,
  action         VARCHAR(16) NOT NULL,   -- create|copy|visibility|link_on|link_off|delete|unshare|release|remove|restore
  detail         VARCHAR(300) NULL,
  created_at     DATETIME NOT NULL,
  PRIMARY KEY (activity_id),
  KEY idx_subject (subject_type, subject_id, created_at)
);
```

### 6.3 The catalogue (provisional, see the note at the top)

`system/lib/ork3/class.BattleGameCatalog.php`, pure, no DB, the single source for the
form, the filters, validation and the labels on the read view.

**Purposes**: `warmup` Warm-up · `ditch` Ditch / line fighting · `park_day` Park day
battlegame · `event` Large event battlegame · `quest` Quest / roleplay · `training`
Training / drill · `newcomer` Newcomer friendly · `youth` Youth / family · `small_turnout`
Small turnout · `tournament` Tournament / competitive · `siege` Siege / objective · `other`.

**Team modes**: `teams` (two or more like sides) · `free_for_all` · `asymmetric` (sides
with different sizes, roles or rules, such as attackers and defenders) · `cooperative`
(players against reeve-run monsters or the scenario).

**Class modes**: `full_class` · `militia` (no classes or abilities) · `limited` (classes
with the restrictions listed).

**Life modes**: `limited` (N lives each) · `unlimited` · `single` (one life, no respawn) ·
`team_pool` (the team shares N lives). **Respawn modes**: `base` · `respawn_point` (a marked
point that is not the base) · `wave` (dead return together on a signal or timer) ·
`in_place` · `none`.

**Objective types.** Each defines its parameters as `key: type(bounds) = default`.
`validateObjective($type, $params)` drops unknown keys, coerces and bounds known ones, and
returns field errors. The form's conditional fields (§8.3) are generated from this table.

| type | meaning | params |
|---|---|---|
| `elimination` | Last side with living players wins | `scope: enum(team, player) = team` |
| `life_pool` | Drain the other side's shared lives | `pool: int(1..999)` |
| `capture_flag` | Take an item from its place to yours | `flags_per_team: int(1..10) = 1`, `captures_to_win: int(1..50) = 1`, `own_flag_home: bool = false` (must your own flag be home to score), `carrier_rule: text(120)` |
| `hold_point` | Control a point or area (king of the hill) | `point_count: int(1..12) = 1`, `hold_seconds: int(5..3600)`, `mode: enum(continuous, cumulative, most_at_end) = cumulative` |
| `score_points` | First to N, or most when time ends | `target: int(1..9999)?`, `scored_by: text(200)` |
| `deliver` | Carry or escort something or someone to a place | `item: text(60)`, `count: int(1..50) = 1` |
| `collect` | Gather items from the field | `item: text(60)`, `count: int(1..200)` |
| `kill_target` | Kill a named player or role (VIP, king, monster) | `target: text(60)`, `target_lives: int(1..50) = 1` |
| `defend` | Hold out until time ends or attackers fail | `minutes: int(1..600)` |
| `destroy` | Destroy or breach a structure or object | `target: text(60)`, `hits: int(1..200)?` |
| `reach` | Get players to a place | `players_needed: int(1..200) = 1` |
| `survive` | Still be alive when time ends | `minutes: int(1..600)` |
| `quest` | Scenario steps, puzzles, roleplay goals | `steps: text(500)` |
| `timed_end` | End condition only: the clock | `minutes: int(1..600)` |
| `custom` | Anything else | `description: text(300)` |

`role = 'end'` marks a row that ends the game without deciding a winner (a clock, a
reeve's call). A game shared above private needs at least one objective row (§8.2).

**Restriction kinds**: `class` (uses `ork_class`), `ability`, `equipment` (weapon, shield,
armour, bow), `enchantment`, `level`, `monster`, `game_item` (relics and scenario items).
**Rules**: `allowed`, `banned`, `limited` (with count and per), `required`.

**Prop kinds**: `flag`, `base_marker`, `boundary` (rope, cones), `team_marker` (headbands,
tabards), `token`, `game_item`, `timer`, `target`, `structure`, `other`.

### 6.4 The visibility rule (one place)

`canView(row, viewer)`, `viewer = {uid, park_id, kingdom_id, parent_kingdom_id, is_admin,
via_slug}`. The same rule serves games and field bases (§7.1); for an org-owned field,
"owner" means an officer of that org.

1. `status = 'removed'` or `'deleted'` → ORK admin only.
2. Owner → yes.
3. `via_slug` equals `share_slug` → yes (signed in or not).
4. `visibility = 'public'` → yes (signed in or not).
5. Signed in, `visibility = 'kingdom'`, kingdoms match per call 4 → yes.
6. Signed in, `visibility IN ('park','kingdom')`, `scope_park_id = viewer.park_id` → yes.
7. Officer of the row's scope, for a row with `visibility IN ('park','kingdom')` → yes.
8. Otherwise no, answered as **not found**, never "forbidden".

It exists twice by necessity: a pure PHP function for one row and a SQL `WHERE` builder for
lists (`visibleWhere`). An integration test asserts they agree (§12).

### 6.5 Search and filters

`BattleGame::search($viewer, $filters, $offset, $limit)`, server-paginated (25 a page,
max 100), filters normalized by `normalizeFilters()`:

| filter | SQL |
|---|---|
| `q` | `MATCH(title, summary) AGAINST (? IN BOOLEAN MODE)`, operators stripped, `*` per word; under 3 characters `title LIKE 'q%'` |
| `scope`: `all` / `mine` / `saved` / `park` / `kingdom` / `public` | narrows `visibleWhere` |
| `purpose[]` (any of), `tag[]` (all of) | `EXISTS` on the child table |
| `players` ("I have N") | `(players_min IS NULL OR players_min <= N) AND (players_max IS NULL OR players_max >= N)` |
| `team_mode`, `class_mode`, `life_mode`, `difficulty` | equality against catalogue keys |
| `objective[]` (any of) | `EXISTS` on `ork_battlegame_objective.type` |
| `class_id` + `class_rule` ("no archers", "needs a healer") | `EXISTS` on `ork_battlegame_restriction` |
| `max_minutes` | `duration_min <= ?` (NULL excluded when set) |
| `has_layout` (phase 6) | `layout_count > 0` |
| `sort`: `recent` / `copies` / `saves` / `title` | whitelisted column map |

Returns `{total, rows[]}`; rows carry card fields only.

## 7. Data model: field bases and layouts

Migrations `db-migrations/2026-12-14b-battle-game-fields.sql` (phase 5) and
`2026-12-14c-battle-game-layouts.sql` (phase 6), dated when written, same style.

### 7.1 `ork_battlegame_field`: a reusable site

```sql
CREATE TABLE IF NOT EXISTS ork_battlegame_field (
  field_id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_type        ENUM('player','park','kingdom') NOT NULL DEFAULT 'player',
  owner_id          INT NOT NULL,                       -- mundane_id, park_id or kingdom_id
  created_by        INT NOT NULL,
  name              VARCHAR(120) NOT NULL,              -- "City Park, Field 3"
  park_id           INT NOT NULL DEFAULT 0,             -- the park that plays here, if any (a link, not an owner)
  address           VARCHAR(200) NOT NULL DEFAULT '',
  notes             VARCHAR(1000) NOT NULL DEFAULT '',  -- plain text: parking, water, hazards
  surface           VARCHAR(12) NOT NULL DEFAULT 'unset', -- grass|dirt|sand|pavement|floor|mixed|other|unset
  environment       ENUM('outdoor','indoor') NOT NULL DEFAULT 'outdoor',
  -- Summary of the current version, derived by the server from the document.
  current_version   INT UNSIGNED NOT NULL DEFAULT 1,
  grid_w            SMALLINT UNSIGNED NOT NULL,         -- canvas, in cells
  grid_h            SMALLINT UNSIGNED NOT NULL,
  playable_cells    INT UNSIGNED NOT NULL DEFAULT 0,    -- x 25 = square feet
  nogo_cells        INT UNSIGNED NOT NULL DEFAULT 0,
  -- Sharing: identical meaning to ork_battlegame (§6.4).
  visibility        ENUM('private','park','kingdom','public') NOT NULL DEFAULT 'private',
  scope_park_id     INT NOT NULL DEFAULT 0,
  scope_kingdom_id  INT NOT NULL DEFAULT 0,
  share_slug        CHAR(16) NULL,
  parent_id         INT UNSIGNED NULL,                  -- cloned from
  status            ENUM('active','deleted','removed') NOT NULL DEFAULT 'active',
  hold_by INT NULL, hold_at DATETIME NULL, hold_reason VARCHAR(300) NULL,
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  PRIMARY KEY (field_id),
  UNIQUE KEY uq_share_slug (share_slug),
  KEY idx_owner (owner_type, owner_id, status),
  KEY idx_park (park_id, status),
  KEY idx_scope_park (scope_park_id, status, visibility),
  KEY idx_scope_kingdom (scope_kingdom_id, status, visibility),
  FULLTEXT KEY ft_name (name, address)
);

-- The drawing, one row per version. Rows are immutable once a layout pins them.
CREATE TABLE IF NOT EXISTS ork_battlegame_field_version (
  field_id       INT UNSIGNED NOT NULL,
  version        INT UNSIGNED NOT NULL,
  doc            MEDIUMTEXT NOT NULL,                   -- JSON, §7.4; max 256 KB
  doc_schema     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  change_note    VARCHAR(200) NOT NULL DEFAULT '',
  created_by     INT NOT NULL,
  created_at     DATETIME NOT NULL,
  PRIMARY KEY (field_id, version)
);
```

For an org-owned field the visibility scope is the org itself: a park field's
`scope_park_id` is that park; a kingdom field has `scope_park_id = 0`.

### 7.2 `ork_battlegame_layout`: a game on a field

```sql
CREATE TABLE IF NOT EXISTS ork_battlegame_layout (
  layout_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  name           VARCHAR(80) NOT NULL,                  -- "Field 3", "Small turnout"
  variant_id     INT UNSIGNED NULL,                     -- optional: the variant this drawing is for
  base_field_id  INT UNSIGNED NULL,                     -- NULL = free grid, no base
  base_version   INT UNSIGNED NULL,                     -- the pinned version
  grid_w         SMALLINT UNSIGNED NOT NULL,            -- copied from the base, or chosen for a free grid
  grid_h         SMALLINT UNSIGNED NOT NULL,
  doc            MEDIUMTEXT NOT NULL,                   -- JSON overlay, §7.5; max 256 KB
  doc_schema     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  element_count  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  needs_review   TINYINT(1) NOT NULL DEFAULT 0,         -- a team/objective ref was cleared (call 26)
  rev            INT UNSIGNED NOT NULL DEFAULT 1,       -- bumped on every save; stale-save check
  created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
  PRIMARY KEY (layout_id),
  KEY idx_game (battlegame_id, sort),
  KEY idx_base (base_field_id, base_version)
);
```

A game has 0 to 6 layouts. Several layouts may sit on different bases, or the same base.
`ork_battlegame.layout_count` is maintained in the layout's write transaction.

### 7.3 Versioning and pinning (call 21)

- Saving a base **overwrites** the current version row when no layout pins it, and
  **inserts version + 1** when one does. Metadata edits (name, address, notes, sharing)
  never create a version.
- A layout shows a "This field has changed (v3 → v5)" notice when
  `base_version < current_version` and its owner can still view the base. "Review" opens
  the layout on the new version with every element re-validated; violations are listed and
  highlighted; "Use the new version" saves the new pin (errors must be fixed first). "Keep
  as is" dismisses the notice until the next version.
- Version rows are deleted only when no layout pins them and they are not current. A
  deleted or removed field keeps the version rows that are pinned.
- Layout history is not kept (non-goal); the editor's undo covers one session.
- Copying a game copies its layouts with the same pins. Cloning a field copies the current
  version as version 1 of the clone.

### 7.4 Field document (JSON schema 1)

Coordinates: **areas are cells** (`x` 0..w-1, `y` 0..h-1, origin top-left); **lines and
polygon vertices are cell corners** (0..w, 0..h); **markers sit in a cell**. Integers only,
so everything snaps to the 5 ft grid. Areas are stored as row runs `[y, x0, x1]`
(inclusive), sorted, non-overlapping within one element. Label positions alone are decimal
(one place) and may fall outside the canvas by up to 10 cells.

```json
{
  "schema": 1,
  "kind": "field",
  "cell_ft": 5,
  "grid": { "w": 48, "h": 32 },
  "north": 0,
  "playable": [[4, 6, 30], [5, 6, 30], [6, 6, 18]],
  "nogo": [
    { "id": "n1", "name": "Parking lot", "note": "Cars. Stay out.", "runs": [[0, 34, 47], [1, 34, 47]] }
  ],
  "layers": [
    { "id": "terrain",  "name": "Terrain",  "elements": [
      { "id": "e1", "type": "woods", "shape": { "kind": "cells", "runs": [[4, 6, 9]] }, "name": "Tree line" },
      { "id": "e2", "type": "water", "shape": { "kind": "cells", "runs": [[20, 0, 47]] }, "name": "Creek" } ] },
    { "id": "features", "name": "Features", "elements": [
      { "id": "e3", "type": "tree",  "shape": { "kind": "point", "x": 12, "y": 9 } },
      { "id": "e4", "type": "wall",  "shape": { "kind": "line", "points": [[6, 4], [6, 12]] }, "name": "Fence" },
      { "id": "e5", "type": "context_area", "shape": { "kind": "rect", "x": 34, "y": 4, "w": 10, "h": 8 }, "name": "Playground" } ] }
  ],
  "labels": [
    { "id": "l1", "text": "Field 3", "at": [18.0, 2.5], "size": "l", "rot": 0 },
    { "id": "l2", "text": "Gate", "at": [-3.0, 10.0], "size": "s", "rot": 0, "leader": { "to": [6.0, 10.0], "arrow": true } },
    { "id": "l3", "text": "Slippery when wet", "attach": "e2", "offset": [0.0, -1.0], "size": "s" }
  ]
}
```

- **Cell roles.** `playable` and each `nogo[].runs` are cell sets; they must not overlap;
  every other cell is **context**. Context is the default, so the canvas always extends
  past the field. Context can be drawn on and labelled but is never playable.
- **Layers** are fixed for a field: `terrain` (area types `rough`, `water`, `woods`,
  `hill`, `mud`, `sand`, `pavement`) and `features` (`tree`, `wall`, `fence`, `structure`,
  `path`, `road`, `hazard`, `bench`, `gate`, `context_area`, `other`). Each type has an
  allowed set of shape kinds in the catalogue (a `tree` is a point; a `wall` is a line).
- **Shapes**: `cells` (runs), `rect`, `line` (2 to 50 points), `polygon` (3 to 50 points,
  simple, drawn as an outline or fill), `point`. Rect and polygon are kept as drawn so they
  stay editable; the validator rasterizes them when it needs cells.
- **Labels** are their own list, above all layers. A label is **free** (`at`) or
  **attached** (`attach` + `offset`, so it follows the element when it moves; deleting the
  element deletes the label). `size` is `s` / `m` / `l`; `rot` is 0..345 in steps of 15;
  `leader` draws a line, with an optional arrowhead, to a map position or to an element
  (`{"to_element": "e4"}`). Elements also have their own short `name` (40) and `note` (120),
  shown in the legend, tooltip and export key.
- **`north`** is the bearing of "up" in degrees (0..359), drawn as a compass arrow.
- A field element may sit on any cell role. No-go zones are not elements and cannot be
  covered by `playable`.

### 7.5 Layout document (JSON schema 1)

```json
{
  "schema": 1,
  "kind": "layout",
  "cell_ft": 5,
  "grid": { "w": 48, "h": 32 },
  "base": { "field_id": 17, "version": 3 },
  "playable": null,
  "layers": [
    { "id": "zones",   "name": "Zones and terrain", "elements": [
      { "id": "e1", "type": "out_of_bounds", "shape": { "kind": "cells", "runs": [[6, 6, 18]] } },
      { "id": "e2", "type": "safe_zone", "shape": { "kind": "rect", "x": 26, "y": 4, "w": 4, "h": 2 }, "name": "Nirvana" } ] },
    { "id": "structures", "name": "Walls and boundaries", "elements": [
      { "id": "e3", "type": "wall", "shape": { "kind": "line", "points": [[14, 4], [14, 8]] } },
      { "id": "e4", "type": "boundary", "shape": { "kind": "polygon", "points": [[6, 4], [31, 4], [31, 6], [6, 6]] } } ] },
    { "id": "markers", "name": "Starts, spawns and objectives", "elements": [
      { "id": "e5", "type": "team_start", "shape": { "kind": "point", "x": 8,  "y": 5 }, "team_id": 301 },
      { "id": "e6", "type": "respawn",    "shape": { "kind": "point", "x": 7,  "y": 5 }, "team_id": 301 },
      { "id": "e7", "type": "team_start", "shape": { "kind": "point", "x": 29, "y": 5 }, "team_id": 302 },
      { "id": "e8", "type": "flag",       "shape": { "kind": "point", "x": 9,  "y": 4 }, "team_id": 301, "objective_id": 912, "seq": 1 },
      { "id": "e9", "type": "capture_point", "shape": { "kind": "rect", "x": 17, "y": 4, "w": 2, "h": 2 }, "objective_id": 913, "seq": 2 } ] }
  ],
  "labels": [],
  "annotations": [ { "id": "a1", "type": "range_ring", "at": [8, 5], "radius_ft": 50 } ]
}
```

- **`base`** names the pinned field version, or is `null` for a free grid. With a base,
  `grid` must equal the base's and `playable` must be `null` (the base decides). With no
  base, `playable` is the layout's own cell mask (or `null`, meaning the whole grid).
- **Layers** are fixed for a layout: `zones` (`out_of_bounds`, `safe_zone`, `dead_zone`
  and terrain overrides `rough`, `water`, `woods`, `hill`), `structures` (`wall`,
  `boundary`, `gate`, `barricade`), `markers` (`team_start`, `spawn`, `respawn`, `base`,
  `flag`, `capture_point`, `objective`, `item`, `reeve`, `monster_start`).
- **References.** `team_id` must be a team of this layout's game; `objective_id` an
  objective of this game. `team_start`, `spawn`, `respawn` and `base` take a team; `flag`,
  `capture_point` and `objective` take an objective and optionally a team. Both are
  optional so a layout can be drawn before the game's structure is filled in. `seq` (1..99)
  numbers ordered markers ("objective 1, 2, 3").
- **`annotations`** are saved helpers: `range_ring` (20 or 50 ft, or any multiple of 5 up
  to 300) and `measure` (two points). They draw on screen and in exports when switched on.
- **Labels** work as in §7.4, in the layout's own list. The base's labels show beneath.
- A layout never contains or changes anything the base owns.

### 7.6 Keeping teams and objectives consistent (call 26)

- The layout editor's palette is built from the game: one draggable start, spawn and
  respawn per team, in the team's colour; one marker per objective, using the objective
  type's default map element (`capture_flag` → `flag`, `hold_point` → `capture_point`,
  others → `objective`).
- On layout save the server checks every `team_id` and `objective_id` against the game's
  rows.
- On game save, when a team or objective row is deleted, the same transaction rewrites the
  game's layout documents: matching references become `null`, `needs_review` is set, and
  the response says how many map elements were affected. Renames and colour changes need no
  rewrite: the renderer reads names and colours from the game, never from the document.
- Copying a game maps old team and objective ids to the new rows' ids inside the copied
  layout documents, in the copy transaction.
- The read view shows a soft checklist, never a block: "Red has no start point", "Objective
  2 is not on the map".

## 8. The entry form

### 8.1 Shape

One page, `BattleGame_edit.tpl`, in collapsible sections that also work as steps on a
phone (a sticky section list; "Next" moves on; nothing forces an order). A summary strip at
the top builds the one-line read-out as fields are filled: "8 to 20 players · 2 even teams
· full class · 3 lives, respawn at base on a 30 count · capture the flag (3 to win)".
Autosave is not used: one Save button, one transaction, with the stale check from call 15.

### 8.2 Sections, and what is required

"Draft" = saving at all. "Share" = raising visibility above private or switching a link on.
The share check runs in `setVisibility` / `setShareLink` and names what is missing.

| # | Section | Fields | Draft | Share |
|---|---|---|---|---|
| 1 | Basics | Title · Summary · Purposes (chips, up to 5) · Difficulty | Title | Title, one purpose |
| 2 | Players | Minimum · Maximum ("or more" when blank) · Ideal · Reeves needed | — | Minimum |
| 3 | Teams | Team mode · count min/max · team rows (name, colour, role, size) | — | Team mode |
| 4 | Lives and respawn | Life mode · lives · respawn mode · death count; per-team overrides | — | — |
| 5 | Objectives | Typed rows: type, role, team, label, points, type parameters, note | — | One objective |
| 6 | Time | Typical length min/max · hard time limit · rounds | — | — |
| 7 | Classes and restrictions | Class mode · restriction rows | — | — |
| 8 | Props and equipment | Rows: kind, label, quantity, per, required | — | — |
| 9 | Setup and rules | Setup · Special rules · Reeve notes (Markdown, preview toggle) | — | — |
| 10 | Variants | Rows: title, player range, what changes | — | — |
| 11 | Tags | Chip input with suggestions | — | — |
| 12 | Field layouts (phase 6) | List of layouts, "Add a layout"; opens the map editor | — | — |

Sharing controls are **not** on the form. They live in a Share panel on the view page, so
saving content can never change who sees it.

### 8.3 Conditional fields

- **Team mode** drives section 3: `free_for_all` hides team rows and counts (an "add a
  role" link remains, for a lone monster or VIP); `teams` shows a count and seeds two rows
  named Team 1 and Team 2 with `size_mode = even`; `asymmetric` seeds Attackers and
  Defenders and shows size mode per row (`fixed` → min/max, `ratio` → parts, `remainder` →
  "everyone else", allowed on one row only); `cooperative` seeds Players and Monsters.
- **Life mode**: `limited` and `team_pool` show a count (required once the mode is picked);
  `single` sets respawn to `none` and hides it; `unlimited` hides the count.
- **Respawn mode**: `base`, `respawn_point` and `wave` show the death count; `wave` relabels
  it "wave every".
- **Per-team overrides** are behind "Different for this team" on each team row.
- **Objective type** swaps in that type's parameter fields from the catalogue (§6.3): a
  `capture_flag` row shows flags per team, captures to win, own-flag-home and carrier rule;
  `hold_point` shows number of points, hold time and scoring mode; `score_points` shows the
  target and "scored by"; and so on. Changing type keeps values for parameters both types
  share and drops the rest after an inline "this clears N fields" notice. The team picker on
  an objective appears only when the game has team rows.
- **Class mode** `militia` collapses restriction rows of kind `class`, `ability` and
  `enchantment` (kept, greyed, not deleted, in case the author switches back); `limited`
  opens the restriction list with one empty row.
- **Restriction rule** `limited` shows count and per. **Kind** `class` swaps the subject
  text box for a class select from `ork_class` (active rows).
- **Variant** player range is optional; when both a variant range and the game range are
  given, the variant's must overlap nothing in particular (no check: a small-turnout
  variant may sit below the game's minimum on purpose).

The catalogue is emitted once into `window.BglConfig.catalog`; the form script renders
conditional fields from it, so adding an objective type touches PHP only.

## 9. How it is built

### 9.1 Files

| File | Role | Phase |
|---|---|---|
| `db-migrations/2026-12-14-battle-game-library.sql` + classification entry | §6 tables | 1 |
| `system/lib/ork3/class.BattleGameCatalog.php` | pure vocabularies, objective parameter definitions, validators | 1 |
| `system/lib/ork3/class.BattleGame.php` | games: all SQL, auth, validation, Markdown, search, copy, moderation | 1-4 |
| `orkui/model/model.BattleGame.php` | thin snake_case delegates; CSRF token | 1 |
| `orkui/controller/controller.BattleGame.php`, `controller.BattleGameAjax.php` | pages; JSON | 1 |
| `orkui/template/default/BattleGame_index.tpl`, `_view.tpl`, `_edit.tpl` | library, read view, form | 1-2 |
| `orkui/template/default/style/battlegame.css` | `bgl-*`, tokens from `--ork-*`, both themes | 1 |
| `orkui/template/default/script/battlegame-index.js`, `-edit.js`, `-view.js` | one IIFE each, `window.BglConfig` | 1-2 |
| `db-migrations/…-battle-game-fields.sql`, `…-battle-game-layouts.sql` | §7 tables | 5, 6 |
| `system/lib/ork3/class.BattleGameMap.php` | pure: validate and summarize field and layout documents | 5 |
| `system/lib/ork3/class.BattleGameField.php` | field bases and versions: SQL, auth, sharing, clone | 5 |
| `system/lib/ork3/class.BattleGameLayout.php` | layouts: SQL, pinning, reference rewrite | 6 |
| `orkui/template/default/BattleGame_fields.tpl`, `_field.tpl`, `_map.tpl` | field list, field view, editor shell (both modes) | 5, 6 |
| `orkui/template/default/script/battlegame-map/bgm-core.js` | UMD, no DOM: schema, validation, rasterize, geometry, transforms, undo stack | 5 |
| `…/bgm-render.js` | UMD: document(s) → SVG element tree; the only renderer | 5 |
| `…/bgm-editor.js`, `bgm-tools.js`, `bgm-store.js` | editor shell, tools, save queue | 5 |
| `…/bgm-export.js` | SVG, PNG and print | 5 |
| `orkui/template/default/style/battlegame-map.css` | editor and map styles, both themes | 5 |
| `tests/…` | §12 | all |
| `docs/battle-game-library-guide.md` | user guide, at release | 2 |

### 9.2 Domain classes

Envelope as `Survey`: `['Status' => 0, 'Error' => ''] + payload`; `1` bad request or
validation (`Errors` map when per-field); `3` not authorized; not-found is `1`. `$uid` is
the session user passed down by the controller; `0` means signed out.

```php
// class.BattleGameCatalog.php — pure, static
const PURPOSES, TEAM_MODES, CLASS_MODES, LIFE_MODES, RESPAWN_MODES, DIFFICULTIES,
      OBJECTIVE_TYPES, RESTRICTION_KINDS, RESTRICTION_RULES, PROP_KINDS, TEAM_COLORS,
      FIELD_ELEMENT_TYPES, LAYOUT_ELEMENT_TYPES, LIMITS;
static function validateObjective(string $type, array $params): array;  // [clean, errors]
static function validateTeam(array $row, string $teamMode): array;
static function validateRestriction(array $row): array;
static function validateProp(array $row): array;
static function forClient(): array;                                     // what BglConfig.catalog gets
static function summaryLine(array $game): string;                       // the one-line read-out

// class.BattleGame.php
static function canView(array $row, array $viewer): bool;               // pure
static function canEdit(array $row, array $viewer): bool;               // pure
static function shareProblems(array $game): array;                      // pure; §8.2 "Share" column
static function normalizeTags($raw): array;  static function normalizeFilters(array $raw): array;
static function validateCore(array $fields): array;                     // pure
static function creditLine(?array $parent, bool $parentVisible): ?array;
public function viewer(int $uid, ?string $slug = null): array;
public function isOrkAdmin(int $uid): bool;
public function canModerate(int $uid, array $row): bool;
public function visibleWhere(array $viewer, string $alias = 'g'): string;
public function getRow(int $id): ?array;   public function getBySlug(string $slug): ?array;
public function get(int $id, array $viewer): array;     // core + every child list + rendered HTML + credit + flags
public function search(array $viewer, array $filters, int $offset, int $limit): array;
public function tagSuggest(array $viewer, string $prefix): array;
public function renderMarkdown(?string $md): string;
public function create(int $uid, array $doc): array;
public function update(int $id, int $uid, array $doc, string $loadedUpdatedAt): array;
public function setVisibility(int $id, int $uid, string $visibility): array;
public function setShareLink(int $id, int $uid, string $mode): array;   // on | off | regenerate
public function copy(int $id, int $uid, ?string $slug = null): array;
public function delete(int $id, int $uid): array;
public function save(int $id, int $uid): array;  public function unsave(int $id, int $uid): array; // phase 3
public function unshare(int $id, int $uid, string $reason): array;      // phase 4
public function release(int $id, int $uid): array;  public function remove(...): array;  public function restore(...): array;

// class.BattleGameMap.php — pure, static (phase 5)
static function validateField(array $doc): array;                       // [clean, errors, warnings, summary]
static function validateLayout(array $doc, ?array $baseDoc, array $teamIds, array $objectiveIds): array;
static function cellRoles(array $fieldDoc): array;                      // packed playable / nogo sets
static function clearRefs(array $layoutDoc, array $teamIds, array $objectiveIds): array; // [doc, cleared]
static function remapRefs(array $layoutDoc, array $teamMap, array $objectiveMap): array;

// class.BattleGameField.php (phase 5)
public function canManage(int $uid, array $fieldRow): bool;             // owner, or officer of an owning org
public function ownersFor(int $uid): array;                             // me + parks/kingdoms I am an officer of
public function get(int $id, array $viewer, ?int $version = null): array;
public function listFor(array $viewer, array $filters, int $offset, int $limit): array;
public function create(int $uid, string $ownerType, int $ownerId, array $meta, array $doc): array;
public function saveDoc(int $id, int $uid, array $doc, int $loadedVersion, string $note): array; // §7.3
public function updateMeta(...);  public function setVisibility(...);  public function setShareLink(...);
public function cloneField(int $id, int $uid, string $ownerType, int $ownerId): array;
public function transfer(int $id, int $uid, string $ownerType, int $ownerId): array; // player -> an org they officer
public function delete(int $id, int $uid): array;

// class.BattleGameLayout.php (phase 6)
public function listForGame(int $gameId, array $viewer): array;         // docs + pinned base docs (geometry only)
public function create(int $gameId, int $uid, string $name, ?int $baseFieldId, ?array $grid): array;
public function saveDoc(int $layoutId, int $uid, array $doc, int $loadedRev): array;
public function rename(...);  public function reorder(...);  public function delete(...);
public function previewRebase(int $layoutId, int $uid, int $toVersion): array;  // validation result, writes nothing
public function rebase(int $layoutId, int $uid, int $toVersion, array $doc): array;
public function onGameRowsDeleted(int $gameId, array $teamIds, array $objectiveIds): int; // called inside BattleGame::update's transaction
```

Rules inside the classes, not the controllers:

- Every write re-loads the row and checks ownership or authority against **the row**.
- `update` takes the whole game document (core fields plus the child lists), validates it
  all through the catalogue, and writes it in one transaction. `visibility`, `share_slug`,
  owner, lineage, counts, status and hold columns are not writable through it.
- `setVisibility` above private requires: owner not suspended; no hold; a home park or
  kingdom as needed; `shareProblems()` empty; profanity check passes. It sets `scope_*`
  and `published_at` once.
- `copy` reads under `canView` (with the slug if presented), inserts the game private with
  no slug, copies every child table and (phase 6) the layouts with ids remapped, and bumps
  the root's `copy_count`, in one transaction.
- Slugs: 16 characters of `[a-z0-9]` from `random_bytes`, retried on collision.
- A layout may be created on a base only if its owner can view that base at that moment.

### 9.3 Model, pages, JSON

`Model_BattleGame extends Model`: one-line delegates to the four DB classes, the only place
under `orkui/` that instantiates them; `csrf_token()` / `csrf_valid()` shaped like
`Model_Survey`'s, with its own session key `battlegame_csrf`.

Pages (`Controller_BattleGame`; the constructor sets `$this->data['BattleGameCsrf']`; a
failed `canView` renders the standard not-found page; titles go through an escaping
`setPageTitle`):

| Route | Who | Page | Phase |
|---|---|---|---|
| `BattleGame/index` | anyone | Library. Tabs: All, My park, My kingdom, Mine, Saved. Signed out: public only. | 1-3 |
| `BattleGame/view/{id}` | per `canView` | Read view: summary line, facts, teams, objectives, restrictions, props, text, variants, layouts, credit; Copy, Save, Share, Edit, Print. | 1 |
| `BattleGame/s/{slug}` | link holders | Same template by slug, `noindex`. | 2 |
| `BattleGame/create`, `BattleGame/edit/{id}` | signed in / owner | The form (§8). | 1 |
| `BattleGame/index/Park/{id}`, `/Kingdom/{id}` | signed in | Library filtered to that scope, still through `visibleWhere`. | 3 |
| `BattleGame/fields` | signed in | Field bases: Mine, My park's, My kingdom's, Public. | 5 |
| `BattleGame/field/{id}`, `BattleGame/f/{slug}` | per `canView` | A field: drawing, details, sharing, versions, "used by N layouts". | 5 |
| `BattleGame/fieldedit/{id}` (`new` to create) | per `canManage` | Map editor, base mode. | 5 |
| `BattleGame/layout/{layoutId}` | game owner | Map editor, layout mode. | 6 |

Navigation: "Battle Games" in the user dropdown in `orkui/template/default/default.theme`
(beside "View Profile", around line 634); "Battle games" and (phase 5) "Fields" links in
the park and kingdom link lists in `orkui/template/revised-frontend/Parknew_index.tpl` and
`Kingdomnew_index.tpl` where "Manage Surveys" sits. A What's New entry at release.

JSON (`Controller_BattleGameAjax`, `index.php?Route=BattleGameAjax/<action>`, POST, JSON
through `jsonOut()`; `{status:0,…}`, `{status:1,error,errors?}`, `{status:3,error,csrf?}`,
`{status:5,error}`; lower snake_case on the wire). Structured bodies (`game`, `doc`) are
posted as one JSON string field, size-capped before `json_decode` (the
`SurveyAjax::jsonField` pattern).

| Action | Login | CSRF | Request | Success payload |
|---|---|---|---|---|
| `search` | no | no | filters in §6.5, `page` | `total, page, rows[card]` |
| `get` | no | no | `id` or `slug` | `game{core, teams[], objectives[], restrictions[], props[], variants[], purposes[], tags[], html{setup, rules, reeve}, summary_line, credit, can_edit, can_copy, can_moderate, share_url?}`; Markdown source only when `can_edit` |
| `tags` | no | no | `prefix` | `tags[]` (max 10) |
| `preview_md` | yes | no | `md` | `html` |
| `create` | yes | yes | `game` (JSON) | `id` |
| `update` | yes | yes | `id, updated_at, game` (JSON) | `updated_at, ids{teams, objectives,…}` (new rows' ids), `layout_refs_cleared`; `{status:1, stale:true}` when the row moved |
| `set_visibility` | yes | yes | `id, visibility` | `visibility, scope_label`; or `problems[]` |
| `share_link` | yes | yes | `id, mode` | `share_url` or null |
| `copy` | yes | yes | `id, slug?` | `id` |
| `delete` | yes | yes | `id` | — |
| `save` / `unsave` | yes | yes | `id, slug?` | `saved, save_count` |
| `unshare` / `release` / `remove` / `restore` | yes | yes | `id, reason?`, `subject: game\|field` | `visibility, status` |
| `field_list` | no | no | `q, scope, park_id, page` | `total, rows[{id, name, owner_label, grid, playable_sqft, visibility, version}]` |
| `field_get` | no | no | `id` or `slug`, `version?` | `field{meta, doc, version, can_manage, pinned_by}` |
| `field_owners` | yes | no | — | `owners[{type, id, label}]` |
| `field_create` | yes | yes | `owner_type, owner_id, meta, doc` | `id` |
| `field_save` | yes | yes | `id, version, doc, note` | `version` (new or same), `warnings[]`; `stale:true` if the version moved |
| `field_meta`, `field_visibility`, `field_share_link`, `field_clone`, `field_transfer`, `field_delete` | yes | yes | as named | as for games |
| `layout_list` | no | no | `game_id`, `slug?` | `layouts[{id, name, doc, base{field_id, version, doc, name?}, needs_review, base_newer?}]` |
| `layout_create` | yes | yes | `game_id, name, base_field_id?, grid?` | `id` |
| `layout_save` | yes | yes | `id, rev, doc` | `rev, warnings[]` |
| `layout_rebase_preview` | yes | no | `id, version` | `errors[], warnings[]` |
| `layout_rebase` | yes | yes | `id, version, rev, doc` | `rev` |
| `layout_rename`, `layout_reorder`, `layout_delete` | yes | yes | as named | — |

`CSRF_EXEMPT` is exactly the rows marked "no"; none of them writes. `share_url` goes only
to someone who may manage the row. `layout_list` runs the game's `canView`; the base name
is included only when the viewer can view the base (call 23).

No `orkservice` surface (§5). Phase 7 sketch: a `class.BattleGameService.php` whose
methods take `Token` and resolve the user through
`Ork3::$Lib->authorization->IsAuthorized()`, read-only, added to the `JsonServer` list and
documented in `docs/api/battle-games.md` in the style of `docs/api/authorization.md`.

## 10. The map editor

### 10.1 Technology

Vanilla JS and SVG, no new dependency. SVG rather than canvas because the grid is small
(at most 120 × 120 cells), elements are few (at most 400), hit-testing and focus come for
free, the same tree serves view, editor and print, and export is serialization. Pointer
Events cover mouse, pen and touch with one code path. `bgm-core.js` is a UMD module with no
DOM access so `node --test` can load it, as `evb-core.js` is. Areas are drawn as merged
outline paths per element, never one `<rect>` per cell.

### 10.2 Two modes, one editor

| | Base mode (`BattleGame/fieldedit/{id}`) | Layout mode (`BattleGame/layout/{id}`) |
|---|---|---|
| Edits | the field document | the layout document |
| Sees | context, playable, no-go, terrain, features, labels | the pinned base, **dimmed and locked**, with the layout on top |
| Area tools | Playable, No-go, terrain types | Out of bounds, safe zone, dead zone, terrain overrides |
| Palette | trees, walls, fences, structures, paths, context areas | per-team starts / spawns / respawns, per-objective markers, walls, boundaries, items |
| Canvas | resizable (add or trim rows and columns on any side; contents shift) | fixed to the base; resizable only on a free grid |
| Refuses | playable over no-go | anything in a no-go zone; markers and structures outside the playable area |

Base mode opens a new field with a size prompt in feet (default 200 × 150 ft = 40 × 30
cells, plus a 6-cell context margin all round) and three starting shapes: rectangle,
L-shape, blank (paint it yourself).

### 10.3 Layout of the screen

```
[Select][Paint][Erase][Rect][Line][Polygon][Label][Measure]   [Undo][Redo]  [Zoom − 100% +] [Fit]   [Saved ✓] [Done]
┌ Palette ─────────┐ ┌──────────────────────────────────────────────┐ ┌ Layers ──────────┐
│ Areas            │ │  N↑                                          │ │ 👁 🔒 Labels      │
│  ▧ Playable      │ │   ░░░░░░░░░░░░░░░░░░░░░░░ ▨▨▨▨▨ Parking     │ │ 👁 🔒 Markers     │
│  ▨ No-go         │ │   ░┌────────────────┐░░░░ ▨▨▨▨▨ (no-go)     │ │ 👁 🔒 Structures  │
│ Terrain          │ │   ░│ ●R        ⚑1   │░░░░                    │ │ 👁 🔒 Zones       │
│  woods water …   │ │   ░│      ┌─────┐   │░░░░                    │ │ 👁 🔒 Base (dim)  │
│ Markers (drag)   │ │   ░│      │ ⚑2  │ ●B│░░░░                    │ ├ Selection ───────┤
│  ● Red start     │ │   ░└──────┴─────┴───┘░░░░                    │ │ Name  Note       │
│  ● Blue start    │ │   ░░░░░░░░░░░░░░░░░░░░░░░   ├──┤ 20 ft       │ │ Team  Objective  │
│  ⚑ Obj 1 …       │ │                                              │ │ Mirror ↔ ↕ ⟳180  │
└──────────────────┘ └──────────────────────────────────────────────┘ ├ Checks (2) ──────┤
 Playable 14,500 sq ft · 20 players = 725 sq ft each · cursor 85 ft, 40 ft                │ ⚠ Spawns 15 ft apart │
```

On narrow screens the palette and side panel become bottom sheets and the toolbar scrolls.

### 10.4 Tools and gestures

- **Drag from the palette** onto the grid to place; the ghost snaps to a cell and turns red
  where the drop would be refused. Click-to-arm then click-to-place is the keyboard and
  touch equivalent.
- **Paint / Erase** cells for the armed area type; drag paints; brush 1, 2 or 4 cells.
- **Rect, Line, Polygon** for the armed type. Polygon closes on the first point or Enter.
  For area types the shape is rasterized to cells on commit ("L-shape" is two rectangles or
  one polygon); for walls and boundaries it stays a line or polygon.
- **Select**: click, shift-click, or drag a marquee; drag to move as a group; Delete;
  arrows nudge one cell; handles resize rects and move line and polygon vertices.
- **Clipboard and transforms**: copy, paste, duplicate; **mirror** left-right, top-bottom,
  or rotate 180° about the playable area's centre, applied to the selection or the whole
  layout. "Mirror for the other team" duplicates the selection, mirrors it and reassigns
  team references to a chosen team.
- **Label**: click to place free text anywhere, including context and beyond the canvas
  edge; drag its leader handle to point at something; an element's own name shows as an
  attached label when "show name" is on.
- **Measure**: click two points for a distance in feet (cell centres, straight line);
  shift-click a marker to drop a **20 ft or 50 ft range ring**; both can be pinned
  (`annotations`) or left temporary.
- **Snap**: always to the cell grid; optionally to element edges and centres when moving.
- **Zoom and pan**: wheel or pinch; space-drag or two-finger drag; Fit.
- **Undo / redo**: every committed gesture is one step, 100 deep, per session.
- **Keys**: `V` select, `B` paint, `E` erase, `R` rect, `L` line, `P` polygon, `T` label,
  `M` measure, `Ctrl+Z` / `Ctrl+Shift+Z`, `Ctrl+C/V/D`, `Delete`, arrows, `+` / `−`, `0`
  fit, `?` the shortcut list. Tools are also reachable by Tab with visible focus.
- **Saving**: an explicit queue as in the schedule board. Changes save a moment after the
  last gesture, the bar shows Saving / Saved / Retry, a refused save shows the server's
  reason and keeps the local state, and leaving with unsaved changes asks first (themed
  dialog). The stale check (`version` / `rev`) means a second tab is told, not overwritten.

### 10.5 Reading the map

- **Colour is never the only signal.** Teams use the catalogue's eight-colour palette
  chosen for colour-blind separation, and each team also gets a distinct marker shape and
  its initial inside the marker; terrain types use distinct fill patterns; no-go is red
  diagonal hatch with a heavy border; out-of-bounds is grey cross-hatch.
- **Legend** is generated from the element types, teams and objectives actually on the map,
  with no-go zones listed by name and safety note.
- **Always drawn**: a scale bar in feet, a north arrow when `north` is set, the grid at
  5 ft with a heavier line every 20 ft.
- **Read-only view** (game page, share-link page, field page): the same renderer without
  tools; pan, zoom and Fit; tap an element for its name, note, team and objective; a layer
  and range-ring toggle; a layout switcher when a game has several. The base's labels and
  features show at reduced contrast under the layout.
- **Export**: SVG (the rendered tree, serialized, with styles inlined and the legend and
  scale bar included); PNG (that SVG drawn to a canvas at 2× and `toBlob`, limits as in
  `evb-image.js`); Print (print stylesheet; "Fit to one page" or "True scale" at a chosen
  ratio such as 1 in = 20 ft, tiled across pages with overlap marks). PDF is the browser's
  "Save as PDF" from Print; no PDF library is added.

### 10.6 Features considered

| Feature | Priority | Outcome |
|---|---|---|
| Snap to cell | must | Phase 5. The grid is the data model. |
| Undo / redo | must | Phase 5 |
| Zoom, pan, fit | must | Phase 5 |
| Layers with show / hide / lock | must | Phase 5 (fixed layer set; no user-made layers) |
| Multi-select and group move | must | Phase 5 |
| Legend generated from used elements | must | Phase 5 |
| Scale bar; compass / north setting | must | Phase 5 |
| Free and attached labels, leader lines, rotation, size | must | Phase 5 |
| No-go zones with safety notes; context area | must | Phase 5 |
| Area and cell stats (playable square feet) | must | Phase 5 (server-derived `playable_cells`) |
| Touch and tablet support | must | Phase 5 (Pointer Events; the reeve's device on the day is a phone or tablet) |
| SVG / PNG export and print to fit | must | Phase 5 |
| Read-only view on the share link | must | Phase 6 (comes with the game page) |
| Team colour coding, colour-blind-safe, with shape redundancy | must | Phase 6 |
| Numbered markers | must | Phase 6 (`seq`) |
| Validation errors (bounds, no-go, outside playable) | must | Phase 5 / 6, server-enforced |
| Measuring tool, distance readout, 20 / 50 ft range rings | should | Phase 5 |
| Keyboard shortcuts | should | Phase 5 |
| Copy / paste / duplicate | should | Phase 5 |
| Mirror and rotate 180° (symmetric setups) | should | Phase 6 |
| Density read-out (square feet per player from the game's counts) | should | Phase 6 |
| Warnings (§11.3): spawn spacing, uneven distances, missing team start | should | Phase 6 |
| Snap to element | should | Phase 6 |
| True-scale tiled print | should | Phase 6 |
| Clone a field; clone a layout onto another base | should | Phase 5 / 6 |
| Starter layouts gallery (two-base CTF, three-point hold, attack and defend) | nice | Phase 7. Shipped as ORK-admin-owned public games with free-grid layouts; no new mechanism. |
| Reachability check (objective walled off) | nice | Phase 7. Needs a flood fill and a rule for what blocks movement; warnings only. |
| Sight-line check between spawns | nice | Deferred. Needs heights and opacity the model does not have; the distance check covers most of the value. |
| Background image underlay (upload, opacity, calibrate scale) | nice | Deferred, own spec. Needs storage and size limits on the survey image pipeline's model (GD re-encode, per-field budget, own asset dir and a test dir in `config.test.php`), a two-point calibration, and a decision that the image is a private trace aid never shown to viewers. |
| Layout version history | nice | Deferred. Bases are versioned because others depend on them; layouts are not. |
| Comments on a map | nice | Not planned. Labels and element notes cover the author's own; discussion is a non-goal. |
| Free rotation by 90° / arbitrary angle | nice | Deferred. 90° changes the canvas shape; 180° and mirrors cover symmetric setups. |
| User-defined element types or icons | nice | Not planned. The fixed catalogue keeps legends comparable. |

## 11. Permissions, validation and security

### 11.1 Permissions

"Officer of X" = `HasAuthority($uid, AUTH_PARK|AUTH_KINGDOM, X, AUTH_CREATE)`. For a game,
the scope is `scope_park_id` when park-visible and `scope_kingdom_id` when kingdom-visible
(kingdom authority already covers its parks). Public games have no officer tier.

Games:

| Action | Signed out | Player | Owner | Officer of scope | ORK admin |
|---|---|---|---|---|---|
| View public / by link | yes | yes | yes | yes | yes |
| View park / kingdom game | no | if in scope | yes | yes | yes |
| View private | no | no | yes | no | no |
| View deleted / removed | no | no | no | no | yes |
| Create | no | yes¹ | — | yes¹ | yes¹ |
| Edit content; add, edit, delete layouts | no | no | yes¹ | no | no |
| Change visibility, link | no | no | yes¹ ² | no | no |
| Copy / save | no | if can view¹ | yes¹ | if can view¹ | if can view¹ |
| Delete | no | no | yes | no | no (uses remove) |
| Unshare to private / release hold | no | no | no | yes | yes |
| Remove / restore | no | no | no | no | yes |

Field bases:

| Action | Signed out | Player | Player owner | Officer of owning org | ORK admin |
|---|---|---|---|---|---|
| View (same ladder as games) | public / link | per `canView` | yes | yes | yes |
| Create a personal field | no | yes¹ | — | yes¹ | yes¹ |
| Create a park / kingdom field | no | no | — | yes (their org) | yes |
| Edit drawing and details, share, delete | no | no | yes¹ ² | yes | no |
| Transfer a personal field to an org | no | no | if also an officer of it | — | no |
| Clone | no | if can view¹ | yes | yes | yes |
| Use as a layout's base | no | if can view¹ | yes | yes | if can view |
| Unshare / release | no | no | no | officer of the scope | yes |
| Remove / restore | no | no | no | no | yes |

¹ Not while suspended or penalty-boxed. ² Not above private while a hold is set.

An org-owned field has no single author: any current officer of that org manages it, and a
former officer loses access with their authority. Admins and officers never edit someone
else's game content, and admins do not read private games through the UI.

### 11.2 Document validation (errors: the save is refused)

`BattleGameMap::validateField` / `validateLayout`, mirrored in `bgm-core.js` for instant
feedback. The server's verdict is the one that counts; it re-derives every summary column.

- **Envelope**: the raw JSON is at most 256 KB before decoding; depth at most 8; `schema`
  is a known version; `kind` matches the endpoint; `cell_ft` is exactly 5. Unknown keys are
  dropped, never stored.
- **Grid**: `w` and `h` each 4 to 120 cells (20 to 600 ft). A layout on a base has the
  base's grid.
- **Counts**: at most 400 elements, 100 labels, 30 no-go zones, 20 annotations, 4,000 runs
  in total, 50 points a line or polygon.
- **Ids** unique within the document, `[a-z][0-9]{1,5}`.
- **Types and shapes**: `type` is in the catalogue for this document kind and layer;
  `shape.kind` is allowed for that type; all coordinates are integers inside the grid;
  runs are well formed (`x0 <= x1`, sorted, non-overlapping within an element); rects have
  positive size; polygons are simple.
- **Cell roles (field)**: `playable` and no-go zones do not overlap; `playable` is not
  empty; no-go zones need a name.
- **Containment (layout)**: no layout element of any kind touches a no-go cell;
  `markers` and `structures` elements lie wholly inside the playable area; `zones` elements
  lie inside the canvas and outside no-go (an out-of-bounds area may cover context). Labels
  and annotations may be anywhere within the label margin. On a free grid, "playable" is
  the layout's own mask or the whole grid.
- **References (layout)**: `team_id` and `objective_id` are null or rows of this game;
  `base` is null, or a field version the saver can view, or the layout's existing pin.
- **Text**: names 40, notes 120, label text 80, safety notes 120 characters; control
  characters stripped; stored as plain text; `ProfanityFilter` when the parent is shared.
- **Numbers**: `rot` a multiple of 15 in 0..345; `size` in `s|m|l`; `seq` 1..99;
  `radius_ft` a multiple of 5 in 5..300; `north` 0..359.

### 11.3 Warnings (never block; shown in the editor's Checks panel and on save)

- Two teams' spawn or respawn points closer than 50 ft; a spawn within 20 ft of an
  opposing start.
- Teams' starts differ by more than 20% in distance to a shared objective.
- A team in the game with no start or respawn on the map; an objective not on the map; a
  marker with no team or objective (`needs_review`).
- Two markers on the same cell.
- Playable area per player below 100 sq ft at the game's `players_max` (density).
- (Field) a playable region not connected to the rest; playable cells on the canvas edge
  with no context margin.

Thresholds live in `BattleGameCatalog::LIMITS` and are the same in PHP and JS.

### 11.4 Security

- **AuthZ**: every action resolves its row by id or slug and decides from the row and the
  session user. No owner, scope, visibility or `owner_type` from the request is trusted
  beyond being checked (`field_create` verifies officer status for the org named). Lists
  use `visibleWhere` in SQL. Not-found and not-allowed look the same.
- **IDOR**: `copy`, `save`, `layout_list` and `layout_create` (for the base) run `canView`
  first; a slug counts only if it equals that row's `share_slug`. A layout id is always
  resolved to its game and checked against the game's owner.
- **Leaks**: the credit line names a parent only if viewable (call 8); a layout exposes a
  base's geometry but not its name, address or notes (call 23); `copy_count` and "used by N
  layouts" are numbers with no list behind them.
- **CSRF**: `X-CSRF-Token` on every mutating action. Pages are GET and never write.
- **XSS**: every template echo through `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`; JSON
  embedded in pages with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`;
  client rendering by `textContent`. Markdown is Parsedown safe-mode output passed through
  DOMPurify before `innerHTML`, links limited to `http`, `https`, `mailto` with
  `rel="noopener nofollow ugc"`, images as alt text. **The SVG renderer builds nodes with
  `createElementNS` and sets text with `textContent`; no document value is ever
  concatenated into markup, an attribute name, a `style` string or a URL.** Colours come
  from palette keys, never from the document. Exported SVG contains no `<script>`,
  `<foreignObject>`, event attributes or external references.
- **SQL injection**: integers cast `(int)`; strings through the class `esc()`; every
  catalogue key matched against constants and never interpolated raw; the FULLTEXT query
  has operators stripped; `LIKE` input has `%` and `_` escaped; JSON documents are stored
  as escaped strings and never used to build SQL.
- **Input limits**: lengths with `mb_strlen`; numbers bounded (players 1..2000, max ≥ min,
  minutes 1..1440, lives 1..999); child row caps (§6.2); a game document over 512 KB or a
  map document over 256 KB is refused before decoding.
- **Abuse**: call 14 limits; 50 fields a player, 100 an org; 6 layouts a game; profanity
  check on shared short text; suspended players read-only.
- **Enumeration**: ids are sequential, so view routes answer identically for missing and
  hidden rows. Slugs are 16 random characters (about 82 bits).
- **Indexing**: `noindex` on slug pages and every non-public game or field; nothing is
  added to `class.Sitemap.php` in v1.

## 12. Testing

Matches the existing setup: PHPUnit suites `unit` and `integration` (`phpunit.xml.dist`,
sandbox DB `ork_test`, `ork3_test_db_available()` skip guard); JS unit tests under
`tests/js` run by `npm run test:js` (`node --test`); Playwright in `tests/e2e`
(`playwright.config.ts`, one worker, local docker).

- **Unit, PHP (`tests/Unit/`)**
  - `BattleGameCatalogTest.php`: every objective type's defaults, bounds, unknown-key drop
    and type coercion; team rows per team mode (one `remainder` only); restriction and prop
    rows; `summaryLine` for representative games; every catalogue key is ≤ its column width.
  - `BattleGamePureTest.php`: `canView` over the full matrix (four visibilities × owner /
    same park / same kingdom / principality pair / other kingdom / signed out / admin ×
    link or not × three statuses); `canEdit`; `shareProblems`; `normalizeTags`;
    `normalizeFilters`; `validateCore`; `creditLine` with a hidden parent; `CSRF_EXEMPT`
    pinned (as `SurveyPureTest` pins the survey lists); `renderMarkdown` drops raw HTML,
    `javascript:` links and images.
  - `BattleGameMapTest.php` (phase 5): runs every file in
    `tests/fixtures/battlegame-maps/` (valid and invalid field and layout documents, each
    with its expected errors and warnings); oversize, depth, counts; playable / no-go
    overlap; layout element in a no-go zone, outside playable, on a free grid; unknown keys
    dropped; `clearRefs` and `remapRefs`; derived `playable_cells`.
- **Unit, JS (`tests/js/bgm-core.*.test.js`, phase 5)**: **the same fixture directory**,
  asserting `bgm-core` reaches the same verdict as PHP for every file (this is what keeps
  the two validators from drifting); rasterizing rects, lines and polygons including L and
  concave shapes; run merging and subtraction; mirror, rotate 180°, group move with bounds;
  canvas resize shifting contents; distance in feet and range-ring cells; the warning
  rules; undo and redo; `bgm-render` output for a fixture contains no node or attribute
  built from document text other than text nodes (a label of `<script>` stays text).
- **Integration (`tests/Integration/BattleGameTest.php`, `BattleGameFieldTest.php`,
  `BattleGameLayoutTest.php`, with `tests/Support/BattleGameFixture.php`, a trait modelled
  on `SurveyOrgFixture` that owns and deletes its rows)**: create → update with every
  child list → ids stay stable, removed rows are deleted, a failing row rolls the whole
  save back; stale `updated_at` refused; share refused with the missing items named;
  visibility snapshots survive the owner moving park; `search` returns exactly the rows
  `canView` allows for each fixture viewer (**SQL and PHP rules agree**) with the right
  `total`; each filter, including objective type and class restriction; link on / off /
  regenerate; copy (private, full child copy, lineage, root count, whole rollback); soft
  delete; other players refused on every write; suspended owner; profanity; limits;
  moderation. Fields: personal and org create, officer of another park refused, a new
  version only when pinned, pinned versions survive deletion, clone, transfer. Layouts:
  create on a viewable base and refused on a hidden one; save refused in a no-go zone;
  deleting a team clears references and sets `needs_review`; copy remaps ids; rebase
  preview writes nothing; a viewer of the game gets base geometry without the base's name.
- **Controller-level** (pattern of `EventRsvpAjaxTest.php` / `LegendAjaxOriginTest.php`):
  a mutating action without `X-CSRF-Token` answers `{status:3, csrf:true}`; signed out
  answers `status:5`; `get` on a hidden id and a missing id give identical bodies.
- **Browser (Playwright, serial, grown per phase)**, with the local accounts
  `survey-roles.spec.ts` uses (`Emily_BH` and `Dex_FF` share a kingdom, `Carter_EtH` is in
  another, `loulee` is a park officer, `admin`):
  - `tests/e2e/battle-game-library.spec.ts`: signed-out library shows public only; the form
    saves a draft with a title alone; picking `capture_flag` shows its fields and they
    persist; share is refused until the required items exist; a park-mate sees a
    park-shared game and an outsider does not; a link opens signed out; copy lands private
    with a credit line; a `<script>` title and a Markdown `<img onerror>` render inert;
    dark theme and a 390px viewport without overflow.
  - `tests/e2e/battle-game-map.spec.ts` (phases 5 and 6): draw an L-shaped field, a no-go
    zone and a tree, reload, and see them; a park officer saves a park-owned field; in
    layout mode the base is not selectable; dragging a team start from the palette places
    it and it persists; a drop on the no-go zone is refused; mirror creates the other
    team's start; undo and redo; the read-only view shows the legend and scale bar; SVG and
    PNG exports download; a touch-emulated tablet viewport can place and move a marker.
  - `package.json`: `"test:e2e:battlegames"` and `"test:e2e:battlemap"`.
- During the build run unit tests and the phase's own specs; full e2e near merge only.

## 13. Phases

Each phase ships on its own and leaves the site working.

1. **Write and keep.** Library migration; `BattleGameCatalog` reconciled with the research
   reference; domain read and write for the owner; model; the form (§8) with all
   structured sections and conditional fields; read view with the summary line; `index`
   (Mine only); soft delete; CSRF; unit and integration tests. Nav entry.
2. **Share and browse.** Visibility with snapshots; `canView` + `visibleWhere`; share check;
   library tabs, search and filters; share link and `BattleGame/s/{slug}`; signed-out public
   view; profanity check; limits; `noindex`; the agreement test; e2e spec. **Release
   point**: What's New entry and `docs/battle-game-library-guide.md`.
3. **Copy and save.** Copy with lineage and credit; saves and the Saved tab; sort by copies
   and saves; park and kingdom profile links and scope routes; print stylesheet.
4. **Moderation.** Officer unshare and release, admin remove and restore, hold banner,
   activity log, a removed-games filter for ORK admins.
5. **Field bases and the editor.** Field tables; `BattleGameMap` validation with the shared
   fixtures; `BattleGameField`; `bgm-core`, `bgm-render`, editor in base mode with the
   "must" and phase-5 "should" rows of §10.6; field list and view pages; org ownership;
   sharing; clone; SVG / PNG / print. Useful alone: a park's field map.
6. **Layouts on top.** Layout table; `BattleGameLayout`; layout mode with the dimmed base;
   palette from the game's teams and objectives; containment validation; reference
   clearing and remapping; pinning and rebase review; free-grid layouts; mirror; warnings;
   layouts on the game and share pages; `has_layout` filter; copy carries layouts.
7. **Later, each its own spec.** Starter layouts gallery; reachability warning; background
   image underlay; attach a library game to an event schedule item; read-only JSON-gateway
   service and `docs/api/battle-games.md`; "report this game"; kingdom "featured" shelf;
   sitemap.

## 14. Open questions and assumptions

Each has a default applied above.

| # | Question | Default taken | Cost of changing |
|---|---|---|---|
| Q1 | **The research reference was not available.** Do the vocabularies in §6.3 match how Amtgard battlegames are really specified? | Written from general knowledge of the Rules of Play; flagged at the top. Reconcile in phase 1. | Small if only keys and parameters change (code). Medium if the reference shows a whole missing dimension (a new child table). |
| Q2 | Who may create games: every player, or officers only? | Every logged-in, non-suspended player. | Small. |
| Q3 | Does a game belong to a person or to a park / kingdom? | A person. Fields may be org-owned (call 24). | Large for games: officer edit rights and a hand-over story. Decide before phase 2. |
| Q4 | Which park and kingdom does "share with my park" mean? | The owner's home ones, snapshotted. | Medium: a scope picker and a posting rule. |
| Q5 | Readable without logging in? | Public and link yes; park and kingdom need a login. | Small. |
| Q6 | Moderation of public games beyond ORK admins? | No; no report button in v1. | Medium. |
| Q7 | Can an author forbid copying? | No. | Small. |
| Q8 | Do copies stay linked for updates? | No. | Large; not recommended. |
| Q9 | Is "difficulty" meaningful, and by whose judgement? | Author's own, three steps, optional. | Trivial. |
| Q10 | Should class restrictions understand the rules (levels, abilities by name)? | No. Classes come from `ork_class`; everything else is free text with a rule. | Large: an abilities catalogue that follows rules revisions. |
| Q11 | Are variants descriptions or full alternative games? | Descriptions with an optional player range; a layout may be tied to one. A truly different game is a copy. | Medium. |
| Q12 | What "officer" level manages org fields and moderates? | `AUTH_CREATE` on the park or kingdom, as surveys use. | Trivial. |
| Q13 | Maximum field size. | 120 × 120 cells (600 × 600 ft). | Small; revisit if a real site is bigger. Rendering cost grows with area. |
| Q14 | When a base changes, what happens to layouts on it? | They stay on their pinned version until their owner reviews and moves them. | Medium to change to auto-follow; not recommended (silent breakage). |
| Q15 | A viewer of a shared game sees the geometry of a base they cannot view. Acceptable? | Yes: drawing only, no name, address or notes (call 23). | Medium: otherwise sharing a game requires its bases to be at least as visible. |
| Q16 | Are no-go safety notes shown to everyone who sees a layout? | Yes; that is their purpose. | Trivial. |
| Q17 | Should distances be straight-line or walking distance around walls? | Straight line between cell centres. | Medium (pathfinding), with reachability in phase 7. |
| Q18 | Warning thresholds (50 ft spawn spacing, 20% imbalance, 100 sq ft a player). | Guesses, in one constants block. | Trivial; needs a reeve's opinion. |
| Q19 | Is a satellite or photo underlay wanted, given storage and screenshot-licensing questions? | Deferred to its own spec. | Medium. |
| Q20 | Comments, ratings, "we ran this" reports? | None. | Medium to large, plus moderation load. |
| Q21 | Tie-in to the event schedule's Battlegame items; third-party API? | Neither in v1 (phase 7); classes stay off the `JsonServer` list. | Medium each. |
| Q22 | Does any of this touch the legacy `Game` class / `ork_game*` tables? | No. | — |
| Q23 | Should ORK admins read private games and fields? | No, not through the UI. | Trivial, but a privacy decision. |

## 15. Left to the builder

- Exact markup, class names, card layout, and the filter bar on phones.
- Whether the CSRF helper is copied into `Model_BattleGame` or lifted into a trait shared
  with `Model_Survey` (do not change `SurveyAjax` behaviour either way).
- How `viewer()` caches per-request park, kingdom and authority lookups.
- Icons and marker glyphs; the eight team colours and their patterns (check contrast in
  both themes and with a colour-blindness simulator).
- How merged cell outlines are computed, and whether the grid is an SVG `<pattern>`.
- Save-queue debounce and retry timings; how the rebase review lays out old and new.
- The print tiling's page maths.
- The boolean-mode sanitiser for `q`, as long as the tests in §12 hold.
