# Battle Game Library: design

Date: 2026-12-14
Branch: `claude/awesome-noether-ajaguk`
Status: design only. Nothing is built. The owner is away and has authorized autonomous
work, so every open question is resolved with a default and recorded as an assumption
(§4 and §18). None of them blocks the build.

**Where the game metadata comes from.** §6 follows the attribute taxonomy in
`docs/superpowers/research/2026-12-14-amtgard-battlegame-structure.md` (its §9), which was
built from AmtWiki per-game pages, the Easygard library, A Champion's Handbook, the
Emerald Hills champion document and the V8 / V9 Rules of Play, and validated against 21
real games (its §8). Two caveats carry over: that first pass read its sources through
search extracts, not full pages, and a full-text second pass was announced but had not
landed when this spec was finished (the file was re-read last at 322 lines). Phase 1 must
re-read the reference and reconcile `BattleGameCatalog` with it. Every vocabulary is a
`VARCHAR` key checked in one PHP catalogue, so reconciling is a code change, not a
migration.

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
9. **Suitability and site rules** (§12): a game says which modes it supports and whether
   it needs archery, magic and the rest; a field says what the site forbids; the designer
   is warned of conflicts and the library can be filtered by a viewer's own constraints.
10. **Use a game at my field** (phase 7, §13): see the original map, check whether it fits
    my own field, adopt it, or continue without a map.
11. **Suggestions at sign-in** (phase 8, §14): from the park day's headcount, with an
    optional play log.
12. **Cuttable creative additions** (§17), each flagged and removable.

**Non-goals** (each is a default, see §18)

- Server-side live game state. The legacy `Game` class and `ork_game*` tables (§5) do a
  version of that and are not touched or reused. (A phone-only runner is a cuttable
  addition, CA-04.)
- Co-authors on a game. One owner per game. Others copy. (Field bases can be org-owned.)
- Free-text comments and reviews. Copy, save and play counts are the signal in the core
  (structured after-game feedback is a cuttable addition, CA-07).
- Content version history of a game's text. (Field bases are versioned, §7.3, because
  layouts depend on them.)
- Linking a library game to an event schedule item (`EventPlanning::CATEGORIES`
  `Battlegame`). Its own spec.
- A JSON-gateway (`orkservice/Json`) API for third-party apps. Its own spec.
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
- As a **park officer**, I mark Field 3 "no projectiles (city ordinance)" and "capacity 40".
- As a **game author** laying out an archery game on Field 3, I am told at once, and either
  make archery optional or tick "I have permission".
- As a **reeve at a no-archery park**, I filter the library to games that work without
  archery, and see which ones were drawn for a site like mine.
- As a **champion** browsing, I open a game from another kingdom, look at its original
  field, check it against mine, see "fits if rotated; Blue's respawn lands in the creek",
  and adopt it; or continue without a map.
- As a **park monarch at sign-in**, with 6 people on the sheet, I open "Battle games for
  today" and see games for 6, not games for 20, with last week's game ranked down.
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
    A layout can only be created on a base its author can view, so this matters for the
    author's own private bases and for bases made private later.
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

Suitability, sites, reuse, suggestions (§12 to §14):

30. **A game's own flags are the source of truth for compatibility; a site's rules are the
    origin of defaults, warnings and badges.** A site rule never changes what a game says
    about itself.
31. **Tri-state switches** (`required` / `allowed` / `none`, plus `unset`) for magic,
    projectiles, spell balls, siege, monsters and magic items. "Works without archery"
    means `none` or `allowed`.
32. **A hard conflict with a site rule blocks that layout until it is fixed or explicitly
    acknowledged** ("I have permission for this at this site"), recorded per rule per
    layout and shown on the layout. Soft conflicts warn.
33. **Site rules are not versioned and apply as they stand today**; site-rule badges are
    denormalized and recomputed when a layout or a field's rules change (§12.4).
34. **Several layouts on differently restricted sites are listed per layout**; the game
    card says "has a layout for a no-archery site", never "is a no-archery game".
35. **Games that do not state a switch are left out of "works without" filters**, behind a
    visible toggle.
36. **Nothing is scaled when a layout moves to another field.** 5 ft stays 5 ft.
37. **Adopting someone else's layout copies the game**; layouts never hang off a game their
    author does not own.
38. **The suggestions panel is lazy, read-only and never on the sign-in path.** The
    headcount override is the browser's, not the server's.
39. **Logging a play needs the authority that signing people in needs** for that park, and
    grants no credit.
40. **Creative additions (§17) are flagged, file-separated and one-way dependent.** The
    core never calls them.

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

Migration `db-migrations/2026-12-14-battle-game-library.sql` (phases 1 to 4; later phases
and each creative addition have their own files, named in their sections), idempotent
(`CREATE TABLE IF NOT EXISTS`), classified `{ "class": "S", "render": "full" }`. New tables
only. Every table: `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci`
(omitted below for space).

### 6.1 `ork_battlegame`: one row per game, the filterable core

Column groups follow the research taxonomy (its §9.1 to §9.7). Two principles from it are
built in. A value of `'unset'` or `NULL` always means "the write-up does not say"; nothing
is guessed. And **every quantitative field is sometimes free text** on real pages ("See
below", "as desired", "30 ditch/militia, 60 class"), so each group has a short `*_note`
shown beside the structured value, and type-specific values have their own rows (§6.2).

```sql
CREATE TABLE IF NOT EXISTS ork_battlegame (
  battlegame_id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  owner_mundane_id  INT NOT NULL,
  -- Identity.
  title             VARCHAR(120) NOT NULL,
  aliases           VARCHAR(200) NOT NULL DEFAULT '',   -- "Shatter Battle; Bell", searched
  summary           VARCHAR(300) NOT NULL DEFAULT '',   -- the objective in one line (Easygard's required "Objective")
  origin_kind       VARCHAR(20) NOT NULL DEFAULT 'unset', -- §6.3; people are rows in ork_battlegame_credit
  origin_text       VARCHAR(120) NOT NULL DEFAULT '',   -- "Dagorhir", a film, "the internet"
  rules_url         VARCHAR(300) NOT NULL DEFAULT '',   -- rules kept elsewhere and updated there (Phoenix Ball); http(s) only
  rules_maintainer  VARCHAR(80) NOT NULL DEFAULT '',
  rules_version     VARCHAR(16) NOT NULL DEFAULT 'unset', -- v6|v7|v8|v8_6|v9_playtest|system_agnostic|unset
  -- Players and staffing.
  players_min       SMALLINT UNSIGNED NULL,
  players_max       SMALLINT UNSIGNED NULL,             -- NULL with a min = "N or more"
  players_ideal_min SMALLINT UNSIGNED NULL,
  players_ideal_max SMALLINT UNSIGNED NULL,
  count_basis       VARCHAR(10) NOT NULL DEFAULT 'total', -- total|per_team|per_role: "10+" vs "3+ per team"
  alternates        TINYINT UNSIGNED NULL,              -- Jugging: 1
  players_note      VARCHAR(120) NOT NULL DEFAULT '',
  total_min         SMALLINT UNSIGNED NULL,             -- derived on save: whole-field headcount, for filters
  total_max         SMALLINT UNSIGNED NULL,
  reeves_min        TINYINT UNSIGNED NULL,
  reeves_ideal      TINYINT UNSIGNED NULL,
  -- Teams. Rows in ork_battlegame_team / _role.
  team_structure    VARCHAR(20) NOT NULL DEFAULT 'unset', -- §6.3
  team_count_min    TINYINT UNSIGNED NULL,
  team_count_max    TINYINT UNSIGNED NULL,
  team_size_fixed   TINYINT UNSIGNED NULL,              -- teams of exactly 2, 3, 5 (Three Man Forever)
  team_formation    VARCHAR(24) NOT NULL DEFAULT 'unset', -- the suggested method
  team_switching    VARCHAR(20) NOT NULL DEFAULT 'none',
  role_rotation     VARCHAR(18) NOT NULL DEFAULT 'none',  -- sides or roles swap (Castle Defense)
  teams_note        VARCHAR(120) NOT NULL DEFAULT '',
  uneven_ok         TINYINT(1) NULL,                    -- plays fine with odd numbers / uneven sides
  -- Winning and time.
  win_metric        VARCHAR(20) NOT NULL DEFAULT 'unset',
  win_score_target  SMALLINT UNSIGNED NULL,             -- "first to 3"; Quidditch 50
  win_margin        TINYINT UNSIGNED NULL,              -- Jugging: win by 2
  round_structure   VARCHAR(24) NOT NULL DEFAULT 'unset',
  rounds_count      TINYINT UNSIGNED NULL,
  round_minutes_min SMALLINT UNSIGNED NULL,
  round_minutes_max SMALLINT UNSIGNED NULL,
  round_reset       VARCHAR(24) NOT NULL DEFAULT 'unset', -- Ring the Bell: positions reset, "not a Refresh"
  time_limit        SMALLINT UNSIGNED NULL,             -- minutes, a hard clock
  time_limit_max    SMALLINT UNSIGNED NULL,             -- when given as a range (10 to 25)
  secret_timing     VARCHAR(120) NOT NULL DEFAULT '',   -- Elfland: Holds every 9 to 11 min, known only to reeves
  briefing_minutes  TINYINT UNSIGNED NULL,              -- Easygard's five-minute explanation rule
  timing_note       VARCHAR(120) NOT NULL DEFAULT '',
  duration_min      SMALLINT UNSIGNED NULL,             -- minutes, a typical run
  duration_max      SMALLINT UNSIGNED NULL,
  setup_minutes     SMALLINT UNSIGNED NULL,
  setup_effort      VARCHAR(10) NOT NULL DEFAULT 'unset', -- none|minimal|moderate|heavy
  tie_breaker       VARCHAR(200) NOT NULL DEFAULT '',   -- and what to do if the game stalls
  -- Lives, death, respawn, refresh: game-wide defaults; team and role rows may override.
  lives_mode        VARCHAR(20) NOT NULL DEFAULT 'unset',
  lives_count       SMALLINT UNSIGNED NULL,             -- per player, or the pool
  lives_formula     VARCHAR(60) NOT NULL DEFAULT '',    -- "2 x players"; pool losses ("a wipe costs 4")
  out_term          VARCHAR(30) NOT NULL DEFAULT '',    -- "Shattered"
  out_fallback      VARCHAR(120) NOT NULL DEFAULT '',   -- "returns as a Peasant with infinite lives"
  lives_note        VARCHAR(120) NOT NULL DEFAULT '',
  respawn_trigger   VARCHAR(24) NOT NULL DEFAULT 'unset',
  respawn_location  VARCHAR(20) NOT NULL DEFAULT 'unset',
  respawn_seconds   SMALLINT UNSIGNED NULL,             -- the count, as called
  respawn_seconds_max SMALLINT UNSIGNED NULL,           -- when a range
  respawn_start     VARCHAR(24) NOT NULL DEFAULT 'unset', -- at_death|on_arrival_at_nirvana|after_last_party_death
  respawn_group     TINYINT UNSIGNED NULL,              -- "in groups of 3+"
  dead_zone         VARCHAR(24) NOT NULL DEFAULT 'unset',
  respawn_note      VARCHAR(120) NOT NULL DEFAULT '',   -- "Stun 5, Limb 7, Death 15"
  refresh_trigger   VARCHAR(24) NOT NULL DEFAULT 'unset',
  refresh_value     SMALLINT UNSIGNED NULL,             -- minutes, count or points, per the trigger
  refresh_scope     VARCHAR(20) NOT NULL DEFAULT 'unset', -- all|scoring_team|losing_team|per_team_threshold
  refresh_note      VARCHAR(120) NOT NULL DEFAULT '',   -- caps: "no more than 1 per 2 points"
  healing           VARCHAR(20) NOT NULL DEFAULT 'unset',
  -- Suitability (§12): what the game needs and tolerates. Source of truth for compatibility.
  classes_mode      VARCHAR(16) NOT NULL DEFAULT 'unset', -- none|all|restricted|forced_single|per_role|monster_allowed
  magic             VARCHAR(10) NOT NULL DEFAULT 'unset', -- required|allowed|none|unset  (spellcasters)
  projectiles       VARCHAR(10) NOT NULL DEFAULT 'unset', -- required|allowed|none|unset  (bows, thrown weapons)
  spell_balls       VARCHAR(10) NOT NULL DEFAULT 'unset', -- required|allowed|none|unset  (thrown magic balls)
  siege             VARCHAR(10) NOT NULL DEFAULT 'unset', -- required|allowed|none|unset
  monsters          VARCHAR(10) NOT NULL DEFAULT 'unset',
  magic_items       VARCHAR(10) NOT NULL DEFAULT 'unset',
  armor             VARCHAR(10) NOT NULL DEFAULT 'unset', -- rules_default|none|capped|unset
  armor_cap         TINYINT UNSIGNED NULL,
  shields           VARCHAR(14) NOT NULL DEFAULT 'unset', -- rules_default|breakable|unbreakable|banned|unset
  weapon_rule       VARCHAR(20) NOT NULL DEFAULT 'unset', -- any|any_melee|single_short|short_only|fixed_loadout|positional_loadout|improvised
  weapon_note       VARCHAR(200) NOT NULL DEFAULT '',   -- "nothing over 4 ft may strike the bell"
  anchored_props    TINYINT(1) NULL,                    -- needs stakes or anything fixed in the ground
  -- Feel and audience.
  battle_category   VARCHAR(18) NOT NULL DEFAULT 'unset', -- open_field|woods|bridge_pass|castle_structure|water_feature|sport_pitch|indoor|mixed
  field_w_ft        SMALLINT UNSIGNED NULL,             -- stated dimensions: Jugging 100 x 50 ft
  field_h_ft        SMALLINT UNSIGNED NULL,
  field_needs       VARCHAR(200) NOT NULL DEFAULT '',   -- "trees you can hug", "water with an island"
  complexity        TINYINT UNSIGNED NULL,              -- 1..5
  intensity         TINYINT UNSIGNED NULL,              -- 1..5, physical
  running_heavy     TINYINT(1) NULL,                    -- the footrace warning
  roleplay          VARCHAR(10) NOT NULL DEFAULT 'unset', -- none|light|expected|heavy
  audience          VARCHAR(12) NOT NULL DEFAULT 'unset', -- newcomer|youth|all_ages|veteran|competitive|teaching
  -- Narrative, Markdown source. Rendered server-side, never stored as HTML.
  flavor_md         TEXT NULL,                          -- story intro (Boss Room Scramble)
  description_md    TEXT NULL,                          -- the full rules as written
  setup_md          TEXT NULL,
  rules_md          TEXT NULL,                          -- scenario rules, granted abilities, chants
  win_md            TEXT NULL,                          -- win condition in words
  reeve_md          TEXT NULL,                          -- reeve roles and notes
  safety_md         TEXT NULL,
  balance_md        TEXT NULL,                          -- balance notes and tuning knobs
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
  layout_count      TINYINT UNSIGNED NOT NULL DEFAULT 0,-- phase 6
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
  KEY idx_headcount (status, total_min, total_max),
  KEY idx_parent (parent_id),
  KEY idx_root (root_id),
  FULLTEXT KEY ft_text (title, aliases, summary)
);
```

- **`total_min` / `total_max`** are derived by the server on every save so that every
  headcount filter and the attendance suggestions (§14) compare one thing:
  `per_team` counts are multiplied by `team_count_min` (min) and `team_count_max` (max;
  `NULL` when either is open-ended); `per_role` counts are summed over the role rows;
  `total` counts are copied.
- A "status: draft / published" column from the taxonomy is not added: `visibility =
  'private'` is the draft state.
- Each `*_md` is capped at 20,000 characters; the whole posted game at 512 KB.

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
  side           VARCHAR(12) NOT NULL DEFAULT 'team', -- team|attackers|defenders|npc|neutral
  size_mode      VARCHAR(12) NOT NULL DEFAULT 'even', -- even|fixed|ratio|remainder
  size_min       SMALLINT UNSIGNED NULL,              -- fixed: players
  size_max       SMALLINT UNSIGNED NULL,
  size_ratio     TINYINT UNSIGNED NULL,               -- ratio: parts, e.g. 1 vs 3
  lives_mode     VARCHAR(20) NULL,                    -- NULL = the game's default
  lives_count    SMALLINT UNSIGNED NULL,
  lives_formula  VARCHAR(60) NOT NULL DEFAULT '',     -- defenders: "2 x players"
  respawn_trigger VARCHAR(24) NULL,
  respawn_seconds SMALLINT UNSIGNED NULL,
  respawn_group  TINYINT UNSIGNED NULL,               -- attackers "in groups of three or more"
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
  kind           VARCHAR(16) NOT NULL,                -- §6.3 restriction kinds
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
  kind           VARCHAR(16) NOT NULL,                -- §6.3 prop kinds
  anchored       TINYINT(1) NOT NULL DEFAULT 0,       -- staked or fixed in the ground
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

-- Fixed vocabulary (BattleGameCatalog::PURPOSES). Up to 6 a game.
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

```sql
-- Game types the game supports (research 4.1: "types best supported", a multi-select).
CREATE TABLE IF NOT EXISTS ork_battlegame_mode (
  battlegame_id  INT UNSIGNED NOT NULL,
  mode           VARCHAR(20) NOT NULL,                -- BattleGameCatalog::MODES
  fit            ENUM('designed','works') NOT NULL DEFAULT 'works',
  rule_note      VARCHAR(200) NOT NULL DEFAULT '',    -- type-specific rule: "played as Ditch it is called Warlord"
  respawn_seconds SMALLINT UNSIGNED NULL,             -- type-specific value: 30 ditch/militia, 60 class
  PRIMARY KEY (battlegame_id, mode),
  KEY idx_mode (mode, battlegame_id)
);

-- Named roles inside or across teams: Captain, King, Shark, NPC Troll. Max 12 a game.
CREATE TABLE IF NOT EXISTS ork_battlegame_role (
  role_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  team_id        INT UNSIGNED NULL,                   -- NULL = every team, or no team
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  name           VARCHAR(40) NOT NULL,
  filled_by      VARCHAR(16) NOT NULL DEFAULT 'player', -- player|reeve|npc_volunteer|non_combatant
  count_mode     VARCHAR(12) NOT NULL DEFAULT 'per_team', -- per_team|total|per_n_players
  count_value    SMALLINT UNSIGNED NULL,              -- "1 per team", "5 Victims", "1 per 5 players"
  count_note     VARCHAR(80) NOT NULL DEFAULT '',     -- "at least 1 Soldier per Healer"
  point_value    SMALLINT NULL,                       -- Captain 20, Orc 4
  class_rule     VARCHAR(80) NOT NULL DEFAULT '',
  weapon_rule    VARCHAR(80) NOT NULL DEFAULT '',
  lives_mode     VARCHAR(20) NULL,                    -- NULL = the game's default
  lives_count    SMALLINT UNSIGNED NULL,              -- Regicide captain: 5 to 10
  respawn_trigger VARCHAR(20) NULL,
  respawn_seconds SMALLINT UNSIGNED NULL,
  note           VARCHAR(300) NOT NULL DEFAULT '',    -- special rules for the role
  PRIMARY KEY (role_id),
  KEY idx_game (battlegame_id, sort)
);
```

```sql
-- Who made it. "Credited To" is on 68 of 68 Easygard entries, often several people. Max 10.
CREATE TABLE IF NOT EXISTS ork_battlegame_credit (
  credit_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  role           VARCHAR(16) NOT NULL,                -- original_author|adapter|modifier|variant_author|introduced_by|inspired_by|editor
  person_name    VARCHAR(80) NOT NULL DEFAULT '',     -- as written; a credit is not an ORK login
  mundane_id     INT NULL,                            -- optional link to an ORK player
  kingdom_id     INT NULL,
  park_id        INT NULL,
  group_text     VARCHAR(80) NOT NULL DEFAULT '',     -- a company, a league
  PRIMARY KEY (credit_id),
  KEY idx_game (battlegame_id, sort),
  KEY idx_player (mundane_id)
);

-- Things the game is played with that have rules of their own: flag, bomb, payload. Max 12.
CREATE TABLE IF NOT EXISTS ork_battlegame_object (
  object_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  name           VARCHAR(60) NOT NULL,
  quantity       SMALLINT UNSIGNED NULL,
  indestructible TINYINT(1) NULL,
  heavy          TINYINT(1) NULL,                     -- carrier is slowed
  who_can_touch  VARCHAR(80) NOT NULL DEFAULT '',
  drop_rule      VARCHAR(120) NOT NULL DEFAULT '',
  note           VARCHAR(200) NOT NULL DEFAULT '',    -- states it inflicts, chants ("I capture this point" x5)
  PRIMARY KEY (object_id),
  KEY idx_game (battlegame_id, sort)
);

-- Named areas with an effect: base, Nirvana, jail, castle, swamp, crease. Max 12.
-- A layout marker or area may point at a zone row, as it may at a team or objective.
CREATE TABLE IF NOT EXISTS ork_battlegame_zone (
  zone_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  sort           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  kind           VARCHAR(16) NOT NULL,                -- §6.3
  name           VARCHAR(60) NOT NULL,
  team_id        INT UNSIGNED NULL,
  effect         VARCHAR(200) NOT NULL DEFAULT '',    -- "kneel while in the swamp"
  size_note      VARCHAR(80) NOT NULL DEFAULT '',     -- "10 ft circle", "entrances 7 to 8 ft wide"
  PRIMARY KEY (zone_id),
  KEY idx_game (battlegame_id, sort)
);

-- Staff beyond a head count. Max 10.
CREATE TABLE IF NOT EXISTS ork_battlegame_staff (
  staff_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  role           VARCHAR(20) NOT NULL,                -- §6.3
  quantity       TINYINT UNSIGNED NOT NULL DEFAULT 1,
  note           VARCHAR(120) NOT NULL DEFAULT '',
  PRIMARY KEY (staff_id),
  KEY idx_game (battlegame_id)
);
```

The prop table gains `quantity_note` (formulas: "3 per side", "5 to 7") and `substitute`
("unused throwies work great"); the variant table gains `credit` (who the variant is by).
In-entry variants stay descriptions; a variant that changes structure is a copy (§9.2),
which is what the lineage columns are for. The source list from the taxonomy is one
`sources_md` field's worth of links inside `description_md`, not a table.

The restriction table also carries `max_level` (class level cap), and `holder` and `uses`
for kind `granted_ability`.

### 6.3 The catalogue (from the research taxonomy)

`system/lib/ork3/class.BattleGameCatalog.php`, pure, no DB, the single source for the
form, the filters, validation and the labels on the read view. Keys below are the
research reference's revised taxonomy (its §9) unless marked *added*. Parameter sets are
this spec's; the reference lists types, not parameters.

**Modes** (`ork_battlegame_mode`): `ditch` (no classes, armor, projectiles or siege) ·
`militia` (no classes; armor and projectiles allowed) · `full_class_no_magic` ·
`full_class` (the taxonomy's `class`) · `scenario` · `team_quest` · `adventure_quest` ·
`sandbox_roleplay` · `tournament_duel` · `sport_league` · `other`. The taxonomy's `all` is
not stored: the form's "All" button ticks the first four. Three filter groups are derived
from modes, never stored: **class-less** = `ditch` or `militia`; **classes, no casters** =
`full_class_no_magic`; **full magic** = `full_class`, `scenario`, `team_quest` or
`adventure_quest`.

**Purposes**: `practice` · `teaching_drill` · `warm_up` · `casual` · `competitive` ·
`league` · `tournament` · `quest` · `war_event` · `campaign_meta` · `novelty` · `filler`.
Newcomer and youth suitability are `audience` (§6.1), not purposes.

**Origin kind**: `amtgard_standard` · `person` · `park` · `kingdom` · `other_larp` ·
`media` · `internet_unknown` · `original` *(added: the author's own)*.

**Team structure**: `free_for_all` · `two_team` · `multi_team` · `many_small_teams` ·
`asymmetric_attack_defense` · `vip` · `predator_prey` · `pve_roles` · `dynamic_switching` ·
`cooperative`. **Team formation (suggested)**: `reeve_balanced` · `squads_balanced` ·
`quick_assignment` · `captains_traditional` · `captains_backwards` · `captains_to_and_fro` ·
`cup_of_unbalancing` · `zack_morris` · `fixed_by_scenario` · `by_company` · `random`.
**Team switching**: `none` · `on_death_to_killer` · `on_code_word` · `winner_first_dead` ·
`converted_on_death` · `winner_vip_swaps`. **Role rotation**: `none` · `per_round` ·
`per_timed_period` · `on_score`.

**Win metric**: `points` · `points_time_limit` · `hold_time` · `defense_time` · `kills` ·
`survivors` · `last_standing` · `distance` · `tokens` · `objectives_completed` · `none`.
**Round structure**: `single_continuous` · `rounds_until_elimination` · `timed_rounds` ·
`halves` · `role_rotation` · `best_of_n` · `repeat_as_necessary` · `campaign`.
**Round reset**: `none` · `positions_reset_only` · `positions_and_refresh` · `full_reset` ·
`hold_called`.

**Lives mode**: `unlimited` · `single` · `single_per_round` · `fixed_per_player` ·
`team_pool` · `role_specific` · `per_class_cycle` · `as_desired` · `custom`.
**Respawn trigger**: `instant` · `count` · `count_by_hit_severity` · `next_round` ·
`on_reset` · `group_size` · `timed_wave` · `killer_killed` · `leader_event` ·
`objective_event` · `prison_rescue` · `none`. **Respawn location**: `base` ·
`respawn_zone` · `where_died` · `behind_goal` · `on_vip` · `nirvana_then_base` · `jail` ·
`start_line`. **Dead zone**: `nirvana` · `dead_zone` · `in_place` · `jail` ·
`separate_area_in_base`. **Refresh trigger**: `none` · `optional` · `standard_rules` ·
`reeve_discretion` · `interval_minutes` · `half_time` · `per_point_scored` ·
`every_n_points` · `catch_up_losing_team` · `per_role_change` · `count_interval` ·
`on_special_event` · `vouchers`. **Healing**: `rules_default` · `none` ·
`ground_weapon_count` · `healer_corridor` · `class_only` · `custom`.

**Zone kinds**: `base` · `nirvana` · `jail` · `castle` · `holy_ground` · `swamp` · `water` ·
`bridge` · `crease` · `village` · `scoring_zone` · `control_point` · `other`.
**Staff roles**: `head_reeve` · `field_reeve` · `base_reeve` · `scoring_reeve` ·
`caller_reeve` · `control_point_reeve` · `timekeeper_counter` · `npc_reeve` ·
`quest_master` · `non_combatant_helper` · `game_support`.

**Objective types.** Each defines its parameters as `key: type(bounds) = default`.
`validateObjective($type, $params)` drops unknown keys, coerces and bounds known ones, and
returns field errors. The form's conditional fields (§8.3) are generated from this table.
The example column is the real game from research §8 that the parameters were checked
against.

| type | params | checked against |
|---|---|---|
| `elimination` | `scope: enum(team, all_others) = team` | Ditching, Mutual Annihilation |
| `last_player_standing` | — | free-for-alls |
| `kill_count` | `target: int(1..9999)?`, `points_by_role: bool = false` (uses role `point_value`) | Great Goblin Massacre |
| `vip_assassination` | `vip_role: text(60) = "Captain"`, `ends_when: enum(vip_out_of_lives, vip_killed_once) = vip_out_of_lives` | Regicide |
| `capture_flag` | `flags_per_team: int(1..10) = 1`, `captures_to_win: int(1..50)?`, `own_flag_home: bool = true`, `carrier_rule: text(120)` | Capture the Flag |
| `plant_deliver` | `object: text(60)`, `deliveries_to_win: int(1..50) = 1`, `hold_seconds: int(0..600)?` | Plant the Flag, Very Heavy Object |
| `payload_distance` | `object: text(60)`, `measure: enum(furthest, reach_line) = furthest` | payload games |
| `strike_target` | `target: text(60) = "bell"`, `strikes_to_win: int(1..50)?`, `striker_rule: text(120)` | Ring the Bell |
| `control_points` | `points: int(1..12)`, `capture_by: text(120)` (chant or count), `all_held_countdown_seconds: int(1..600)?`, `scoring: enum(hold_all, ticks, most_at_end) = ticks` | Domination, Ticker |
| `timed_hold` | `zones: int(1..12) = 1`, `credit_after_seconds: int(0..600)?`, `scoring: enum(most_total_time, points_per_interval, continuous_hold) = most_total_time`, `interval_seconds: int(1..600)?` | Hold the Clock, Capture and Hold |
| `defend_structure` | `scoring: enum(longest_defense, survive_clock) = longest_defense`, `minutes: int(1..600)?` | Castle Defense |
| `collect_tokens` | `token: text(60)`, `count: int(1..500)?` | Hoarder-style games |
| `capture_players_jail` | `rescue_rule: text(120)` | jail games |
| `ball_sport` | `score_by: text(120)`, `points_to_win: int(1..999)?`, `win_margin: int(1..10)?` | Jugging, Trollball, Almost Quidditch |
| `escape_extraction` | `who: text(60)`, `count: int(1..200)?` | — |
| `crossing_survival` | `crossings: int(1..50)?` | Sharks & Minnows, Don't Wake Grampa |
| `pve_rescue` | `rescue: text(60)`, `count: int(1..200)?` | Healer's Mercy (5 Victims) |
| `infection_conversion` | `starting_infected: int(1..50) = 1`, `ends_when: enum(one_left, all_converted, clock) = one_left` | Foxtrot |
| `skill_drill` | `skill: text(80)` | Barrage, Back to Back |
| `territory_campaign` | `description: text(300)` | Amtrisk |
| `storyline_quest` | `steps: text(500)` | Boss Room Scramble |
| `brawl` | `description: text(300)` | Tavern Brawl |
| `no_winner_practice` | — | practice games |
| `custom` *(added)* | `description: text(300)` | — |

Objective `role` is `win` · `secondary` · `bonus` · `end` (`end` ends the game without
deciding a winner: a clock, a reeve's call).

**Restriction kinds**: `class` (uses `ork_class`; rule `allowed` / `banned` / `required` /
`limited`, with `max_level` and a count per team), `ability`, `granted_ability` (given by
the scenario, with holder and uses: "Reinforcements!" twice a game), `equipment`,
`enchantment`, `monster`, `magic_item`. The coarse switches (magic, projectiles, siege, armor, shields)
are columns (§6.1), because they are what people filter on.

**Prop kinds**: `bell` · `flag` · `base_marker` · `boundary` (cones, ribbon, rope) ·
`carried_object` · `ball` · `goal` · `structure` (castle, bridge lane) · `team_marker`
(sashes, tabards) · `token` · `timer` · `costume` (NPC) · `map` · `improvised` · `other`.
A prop row has an `anchored` flag (staked or fixed in the ground); the game's
`anchored_props` is derived from it.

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
lists (`visibleWhere`). An integration test asserts they agree (§15).

### 6.5 Search and filters

`BattleGame::search($viewer, $filters, $offset, $limit)`, server-paginated (25 a page,
max 100), filters normalized by `normalizeFilters()`:

| filter | SQL |
|---|---|
| `q` | `MATCH(title, aliases, summary) AGAINST (? IN BOOLEAN MODE)`, operators stripped, `*` per word; under 3 characters `title LIKE 'q%'` |
| `scope`: `all` / `mine` / `saved` / `park` / `kingdom` / `public` | narrows `visibleWhere` |
| `purpose[]` (any of), `tag[]` (all of) | `EXISTS` on the child table |
| `players` ("I have N") | `(total_min IS NULL OR total_min <= N) AND (total_max IS NULL OR total_max >= N)`; with sort `fit`, ranked by §14.3 |
| `team_structure`, `lives_mode`, `win_metric`, `battle_category`, `audience`, `setup_effort` | equality against catalogue keys |
| `mode[]`, mode groups, and the "my constraints" switches | §12.4 |
| `complexity_max`, `intensity_max`, `reeves` ("we have N reeves") | `<=` (NULL excluded when set) |
| `credit` (a name, or an ORK player) | `EXISTS` on `ork_battlegame_credit` |
| `objective[]` (any of) | `EXISTS` on `ork_battlegame_objective.type` |
| `class_id` + `class_rule` ("no archers", "needs a healer") | `EXISTS` on `ork_battlegame_restriction` |
| `max_minutes` | `duration_min <= ?` (NULL excluded when set) |
| `has_layout` (phase 6) | `layout_count > 0` |
| `sort`: `recent` / `fit` / `copies` / `saves` / `title` | whitelisted column map; `fit` needs `players` |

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
  kind           ENUM('site','generic') NOT NULL DEFAULT 'site', -- generic: the default map to adapt (§13)
  variant_id     INT UNSIGNED NULL,                     -- optional: the variant this drawing is for
  base_field_id  INT UNSIGNED NULL,                     -- NULL = free grid, no base
  base_version   INT UNSIGNED NULL,                     -- the pinned version
  grid_w         SMALLINT UNSIGNED NOT NULL,            -- copied from the base, or chosen for a free grid
  grid_h         SMALLINT UNSIGNED NOT NULL,
  doc            MEDIUMTEXT NOT NULL,                   -- JSON overlay, §7.5; max 256 KB
  doc_schema     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  element_count  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  needs_review   TINYINT(1) NOT NULL DEFAULT 0,         -- a reference was cleared (call 26) or a site conflict appeared (§12.3)
  site_rules     VARCHAR(200) NOT NULL DEFAULT '',      -- snapshot of the base's rule keys (§12.4)
  acks           TEXT NULL,                             -- JSON: acknowledged site conflicts (§12.3)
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
  objective of this game; `zone_id` (on `zones` elements and on `base` markers) a zone row
  of this game (§6.2), which gives the area its name and effect. `team_start`, `spawn`, `respawn` and `base` take a team; `flag`,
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
  type's default map element (`capture_flag` → `flag`, `control_points` and `timed_hold` →
  `capture_point`, `strike_target` → `objective` drawn as a bell, others → `objective`),
  and one draggable area per zone row.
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
| 1 | Basics | Title · Objective in one line · Also known as · Modes supported (chips; "All") · Purposes | Title | Title, objective line, one mode |
| 2 | Players and staff | Minimum · Maximum ("or more" when blank) · Ideal range · counted in total / per team / per role · Alternates · Reeves (minimum, ideal) · staff role rows | — | Minimum |
| 3 | Teams and roles | Team structure · team count · fixed team size · suggested formation · switching · rotation · uneven numbers fine? · team rows · role rows | — | Team structure |
| 4 | Lives, respawn, refresh | Lives mode, count, formula, out term · Respawn trigger, location, count, group, dead zone · Refresh trigger, value, scope · Healing; per-mode respawn; per-team and per-role overrides | — | Lives mode, respawn trigger |
| 5 | Objectives and winning | Typed objective rows (type, role, team, label, points, parameters) · Win metric, target, margin · Tie-breaker | — | One objective |
| 6 | Rounds and time | Round structure, count, length, reset · Time limit · Typical length · Setup time and effort · Briefing minutes · Secret timing | — | — |
| 7 | Classes and equipment | Classes mode · the tri-state switches (§12.1) · armor, shields, weapons · restriction rows | — | — |
| 8 | Objects, zones and props | Game object rows · zone rows · prop rows (kind, label, quantity, formula, substitute, anchored, required) | — | — |
| 9 | Field | Battle category · stated dimensions · what the field must have | — | — |
| 10 | Rules text | Flavour · Full rules · Setup · Scenario rules · Win condition in words (Markdown, preview) | — | — |
| 11 | Notes and feel | Reeve notes · Safety · Balance and tuning · Complexity · Intensity · Running-heavy · Roleplay · Audience | — | — |
| 12 | Variants | Rows: title, by whom, player range, what changes | — | — |
| 13 | Credits and origin | Credit rows (role, name, optional ORK player, kingdom, park) · Origin kind and text · Rules version · Externally maintained rules link | — | — |
| 14 | Tags | Chip input with suggestions | — | — |
| 15 | Field layouts (phase 6) | List of layouts, "Add a layout", the generic map; opens the map editor | — | — |

The share list is the research reference's "minimum viable entry" (its §9.7), less the
items a real write-up often omits. Every structured group ends with its `*_note` box
("anything the fields above do not capture"), which is shown verbatim beside the values.
A new game's first credit row is pre-filled with the author as `original_author`; an
author entering someone else's game changes the role and name, and the read view then says
"Entered by" for the ORK owner and "Credited to" for the credits.

Sharing controls are **not** on the form. They live in a Share panel on the view page, so
saving content can never change who sees it.

### 8.3 Conditional fields

- **Modes** (section 1) pre-fill the switches in section 7 (§12.1) and decide which
  per-mode respawn boxes section 4 offers ("Ditch / Militia: 30", "Class: 60").
- **Team structure** drives section 3: `free_for_all` hides team rows and counts (roles
  remain, for a lone VIP or monster); `two_team` and `multi_team` show a count and seed
  rows named Team 1 and Team 2 with `size_mode = even`; `many_small_teams` shows fixed team
  size instead of rows; `asymmetric_attack_defense` seeds Attackers and Defenders with
  size mode per row (`fixed` → min/max, `ratio` → parts, `remainder` → "everyone else",
  one row only) and offers role rotation; `vip` seeds a Captain role per team;
  `predator_prey` and `dynamic_switching` seed the two roles and show team switching;
  `pve_roles` and `cooperative` seed Players and an NPC side filled by reeves.
- **Counted per team / per role** relabels the player boxes and shows the derived total
  ("3+ per team, 2 teams: 6 or more on the field").
- **Lives mode**: `fixed_per_player` shows a count; `team_pool` shows a count or a formula;
  `single` and `single_per_round` set the respawn trigger to `none` / `next_round` and
  hide the count; `role_specific` opens the role rows' overrides; `per_class_cycle` and
  `as_desired` show only the note.
- **Respawn trigger**: `count` shows seconds (and "to", for a range) and where the count
  starts; `count_by_hit_severity` shows the note box with a "Stun / Limb / Death" hint;
  `group_size` shows the group; `timed_wave` relabels seconds "wave every"; `prison_rescue`
  suggests adding a jail zone.
- **Refresh trigger**: `interval_minutes`, `count_interval`, `every_n_points` show a value;
  `catch_up_losing_team` sets scope to losing team; `none` hides scope.
- **Per-team and per-role overrides** are behind "Different for this team / role".
- **Objective type** swaps in that type's parameter fields from the catalogue (§6.3): a
  `capture_flag` row shows flags per team, captures to win, own-flag-home and carrier rule;
  `control_points` shows the number of points, how one is captured, the all-held countdown
  and scoring; `ball_sport` shows points to win and win margin; and so on. Changing type
  keeps values for parameters both types share and drops the rest after an inline "this
  clears N fields" notice. The team picker appears only when the game has team rows.
  `kill_count` with "points by role" shows each role's point value inline.
- **Win metric** shows target and margin only for `points`, `points_time_limit`, `kills`,
  `tokens`; `none` hides the tie-breaker.
- **Round structure**: `timed_rounds`, `halves` show round length; `best_of_n` shows the
  count; `role_rotation` ties to section 3's rotation.
- **Classes mode** `none` collapses restriction rows of kind `class`, `ability` and
  `enchantment` (kept, greyed, not deleted); `restricted` and `forced_single` open the
  list with one empty row; `per_role` points at the role rows' class rule.
- **Restriction rule** `limited` shows count and per. **Kind** `class` swaps the subject
  text box for a class select from `ork_class` (active rows).
- **Site guidance** (phase 6): beside each switch in section 7, a note when the game's
  layouts sit on sites that restrict it (§12.3).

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
| `system/lib/ork3/class.BattleGameFit.php`, `class.BattleGameSuggest.php` | pure: site conflicts and roll-ups; headcount ranking | 6; 2 and 8 |
| `orkui/template/default/script/battlegame-suggest.js` + one panel header in `Attendance_park.tpl` | suggestions panel (§14) | 8 |
| `db-migrations/…-battle-game-plays.sql` | play log | 8 |
| `system/lib/ork3/class.BattleGameFeatures.php`, `controller.BattleGameX.php`, `controller.BattleGameXAjax.php` | flags, slots and the shared home of the creative additions (§17) | 9 |
| `tests/…` | §15 | all |
| `docs/battle-game-library-guide.md` | user guide, at release | 2 |

### 9.2 Domain classes

Envelope as `Survey`: `['Status' => 0, 'Error' => ''] + payload`; `1` bad request or
validation (`Errors` map when per-field); `3` not authorized; not-found is `1`. `$uid` is
the session user passed down by the controller; `0` means signed out.

```php
// class.BattleGameCatalog.php — pure, static
const MODES, MODE_GROUPS, MODE_DEFAULTS, PURPOSES, ORIGIN_KINDS, TEAM_STRUCTURES, TEAM_FORMATIONS,
      TEAM_SWITCHING, WIN_METRICS, ROUND_STRUCTURES, LIVES_MODES, RESPAWN_TRIGGERS, RESPAWN_LOCATIONS,
      REFRESH_TRIGGERS, HEALING, TRISTATE, OBJECTIVE_TYPES, RESTRICTION_KINDS, PROP_KINDS, ZONE_KINDS,
      STAFF_ROLES, CREDIT_ROLES, SITE_RULES, TEAM_COLORS, FIELD_ELEMENT_TYPES, LAYOUT_ELEMENT_TYPES, LIMITS;
static function applyModeDefaults(array $game): array;                  // §12.1; never overwrites a set value
static function deriveTotals(array $game): array;                       // total_min / total_max
static function consistencyErrors(array $game): array;                  // §12.1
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

// class.BattleGameFit.php — pure, static (phase 6): siteConflicts(), layoutSiteRules(), rollUp()
// class.BattleGameSuggest.php — pure, static (phases 2 and 8): rank(), tier(), teamArithmetic()
// class.BattleGameFeatures.php — pure: on($name), slots()   (§17.1)

// class.BattleGameMap.php — pure, static (phase 5)
static function validateField(array $doc): array;                       // [clean, errors, warnings, summary]
static function validateLayout(array $doc, ?array $baseDoc, array $teamIds, array $objectiveIds): array;
static function cellRoles(array $fieldDoc): array;                      // packed playable / nogo sets
static function clearRefs(array $layoutDoc, array $teamIds, array $objectiveIds): array; // [doc, cleared]
static function transform(array $layoutDoc, array $t, array $targetGrid): array;       // rot / mirror / dx / dy (§13.3)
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
| `BattleGame/fit/{id}` (`?layout=`, `?field=`) | signed in, per `canView` | "Use at my field": original map, field picker, fit report, adopt or continue without a map. | 7 |
| `Attendance/park/{id}` (existing) | as today | gains one lazy panel, "Battle games for today" (§14). | 8 |
| `BattleGameX/…` | per addition | creative additions (§17), each behind its flag. | 9+ |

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
| `layout_ack` | yes | yes | `id, rule, ack: 0\|1` | `acks[]` (§12.3) |
| `field_rules` | yes | yes | `id, rules[{rule, value_int?, value_text?, note?}]` | `rules[], layouts_affected, new_conflicts` |
| `layout_adopt` | yes | yes | §13.3 | `game_id, layout_id` |
| `suggest`, `play_log`, `play_undo`, `plays` | §14.5 | | | |

`CSRF_EXEMPT` is exactly the rows marked "no"; none of them writes. `share_url` goes only
to someone who may manage the row. `layout_list` runs the game's `canView`; the base name
is included only when the viewer can view the base (call 23).

No `orkservice` surface (§5). Later, as its own spec: a `class.BattleGameService.php` whose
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
| Starter layouts (two-base CTF, three-point hold, attack and defend) | nice | Phase 7, by content: ORK-admin-owned public games with generic layouts (§13.1); no new mechanism. |
| Reachability check (objective walled off) | nice | Deferred. Needs a flood fill and a rule for what blocks movement; warnings only. |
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
| Set site rules (§12.2) | no | no | yes | yes | no |
| Transfer a personal field to an org | no | no | if also an officer of it | — | no |
| Clone | no | if can view¹ | yes | yes | yes |
| Use as a layout's base | no | if can view¹ | yes | yes | if can view |
| Unshare / release | no | no | no | officer of the scope | yes |
| Remove / restore | no | no | no | no | yes |

¹ Not while suspended or penalty-boxed. ² Not above private while a hold is set.

Plays and suggestions: anyone may open suggestions (they see only games they may view).
Logging or undoing a play for a park needs `AUTH_PARK` / `AUTH_EDIT` on that park, the bar
`Controller_Attendance::park()` sets for adding attendance; the park's play list is for
those officers; a game shows only its play count. Acknowledging a site conflict is the
layout owner's act alone.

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
- **CSRF**: `X-CSRF-Token` on every mutating action. Pages are GET and never write. The
  attendance page loads no battle-game CSRF token until the panel is opened; the panel
  fetches one with its first call (`suggest` returns it to a signed-in caller).
- **Attendance data**: `suggest` returns a count and class tallies for a park and date,
  which the attendance page already shows to the same audience; it returns no names.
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

## 12. Suitability and site rules

Two different things, kept apart on purpose:

- **Game suitability** says what a game needs and tolerates (§6.1 columns, §6.3 modes). It
  is written by the game's author and is **the source of truth for compatibility**.
- **Site rules** say what a place forbids or limits. They are written on a field base and
  are **the origin of a default and of a warning**, never of a game's compatibility.

### 12.1 Suitability on a game

| Fact | Storage | Values |
|---|---|---|
| Modes supported | `ork_battlegame_mode` (multi) | §6.3 modes, each `designed` or `works` |
| Spellcasting | `magic` | `required` / `allowed` / `none` / `unset` |
| Archery and thrown weapons | `projectiles` | same tri-state |
| Thrown magic balls | `spell_balls` | same |
| Siege weapons | `siege` | same |
| Monsters; magic items | `monsters`, `magic_items` | same |
| Armor; shields | `armor` (+ `armor_cap`), `shields` | §6.1 |
| Weapon limits | `weapon_rule`, `weapon_note` | §6.1 |
| Anything staked in the ground | `anchored_props` | derived from props |
| Audience; intensity; running; roleplay | `audience`, `intensity`, `running_heavy`, `roleplay` | §6.1 |

**Mode defaults.** Picking a mode pre-fills switches the mode implies, and the author may
change them: `ditch` sets `magic`, `projectiles`, `spell_balls`, `siege` to `none`, `armor`
to `none`, `shields` to `unbreakable`, `classes_mode` to `none`; `militia` sets `magic` and
`spell_balls` to `none`, `classes_mode` to `none`, `projectiles` to `allowed`;
`full_class_no_magic` sets `magic` and `spell_balls` to `none`; `full_class` sets them to
`allowed`. With several modes ticked the most permissive value wins and the form says
"allowed in some modes". A value the author sets by hand is never overwritten.

**Consistency checks** (errors on save): `magic = required` with only class-less modes;
`projectiles = required` with only `ditch`; `classes_mode != none` with only class-less
modes.

"Contact level" from the request is not a field: every Amtgard game is the same contact
rules. `intensity` (1 to 5) and `safety_md` carry what differs (crowding at a bridge,
running, heat).

### 12.2 Site rules on a field base

```sql
-- db-migrations/…-battle-game-fields.sql (phase 5). Max 20 a field.
CREATE TABLE IF NOT EXISTS ork_battlegame_field_rule (
  field_id    INT UNSIGNED NOT NULL,
  rule        VARCHAR(20) NOT NULL,                 -- BattleGameCatalog::SITE_RULES
  value_int   INT NULL,                             -- max_players: the cap
  value_text  VARCHAR(120) NOT NULL DEFAULT '',     -- quiet_hours: "after 9 pm"; time_window: "Sat 10 to 4"
  note        VARCHAR(200) NOT NULL DEFAULT '',     -- "city ordinance", who to call
  PRIMARY KEY (field_id, rule)
);
```

Site rules are **not versioned** with the drawing: they describe the site today, so the
current rules apply to every layout on the field whatever version it pins. The field's
free-text `notes` (§7.1) holds anything that does not fit a rule.

| rule | meaning | checked against a game |
|---|---|---|
| `no_projectiles` | no bows, arrows or thrown weapons | `projectiles` |
| `no_thrown` | nothing thrown at all, spell balls included | `spell_balls`, `projectiles` |
| `no_siege` | no siege engines | `siege` |
| `no_stakes` | nothing anchored in the ground | `anchored_props` |
| `no_structures` | no built or free-standing structures | props of kind `structure` |
| `max_players` (`value_int`) | capacity | `total_min`, `total_max` |
| *(the drawing itself)* | what the site has | `field_needs`, `field_w_ft` × `field_h_ft`, `battle_category` (soft: "needs water with an island; this field has no water", "wants 100 × 50 ft; playable area is 80 × 60 ft") |
| `hard_surface` | pavement or gym floor: no falls, no running games | `running_heavy`, `intensity` ≥ 4 (soft) |
| `shared_space` | the public walks through | `running_heavy`, `intensity` ≥ 4 (soft) |
| `no_fire` | no flame or pyrotechnic props | informational |
| `no_alcohol` | informational | — |
| `quiet_hours` (`value_text`) | noise limits | informational |
| `time_window` (`value_text`) | when the site may be used | informational |
| `permit_required` | a permit or booking is needed | informational |
| `no_night_play` | closes at dusk | informational |
| `other` (`value_text`) | anything else | informational |

A rule is **hard-checkable**, **soft** or **informational**, set in the catalogue.

### 12.3 Design-time guidance

`BattleGameFit::siteConflicts(array $game, array $siteRules): array` (pure, in
`class.BattleGameFit.php`, mirrored in `bgm-core.js`) returns
`[{rule, level, field, message}]`:

| Game says | Site says | Level | Message |
|---|---|---|---|
| `required` | forbidden | **conflict** | "This game needs archery. City Park, Field 3 does not allow projectiles." |
| `allowed` | forbidden | **adjust** | "Archery is optional in this game and not allowed here. This layout will be marked 'no archery at this site'." |
| `none` | forbidden | fits | (a positive note: "No archery needed. Fits this site's rule.") |
| `unset` | forbidden | **ask** | "Does this game use archery? This site does not allow it." with the three choices inline |
| `total_min` > cap | `max_players` | **conflict** | "Needs at least 20 players. This site holds 16." |
| `total_max` > cap or open | `max_players` | **adjust** | "Cap this layout at 16 players." |
| soft rule matched | — | **warn** | never blocks |

Where it shows:

- **Layout editor (phase 6)**: a "Site rules" strip above the canvas lists the base's rules
  from the moment a base is chosen; conflicts sit at the top of the Checks panel.
- **Creating a layout on a base, or re-basing**: a **conflict** blocks the save until the
  author either changes the game (a link back to the field in the form) or ticks **"I have
  permission for this at this site"**, which is recorded on the layout
  (`ork_battlegame_layout.acks`: JSON list of `{rule, by, at}`; the acknowledgement is per
  rule, per layout, and is cleared when that rule's value changes). An acknowledged
  conflict renders as a visible note on the layout ("Archery used here by permission"),
  never hidden.
- **Game form**: once a game has layouts on bases, section 7 (Classes and equipment) shows
  a side note per switch: "2 of your layouts are on no-archery sites." Setting
  `projectiles = required` then does not fail; the save succeeds, the affected layouts get
  `needs_review = 1`, and the response names them, so the conflict surfaces where it can be
  acknowledged or fixed.
- **Field editor (base mode)**: saving a new rule on a field reports how many layouts it
  now conflicts with; it never blocks the field's owner.

Nothing fails silently and nothing is changed on the author's behalf.

### 12.4 Propagation to the library

**Rules**

1. **Compatibility comes only from the game's own flags.** "Works without archery" is
   `projectiles IN ('none','allowed')`. A site rule never makes a game compatible or
   incompatible.
2. **Site rules become badges, per layout.** Each layout row carries a denormalized
   snapshot `site_rules` (a `VARCHAR(200)` list of rule keys, from its base's current
   rules). The read view shows them beside the layout's name: "Drawn for a no-archery
   site", "Site capacity 16".
3. **The game gets a roll-up for cards and filters**: `ork_battlegame_site_rule`
   (`battlegame_id`, `rule`, `layouts` = how many of its layouts carry the rule). A card
   badge reads "Has a layout for a no-archery site". It is phrased as *has a layout for*,
   not *is*, because of rule 1. With several layouts on sites with different rules, every
   rule that any layout carries is listed with its count; nothing is merged into a single
   "compatible with all" claim.
4. **What recomputes, and when** (all inside the transaction that caused it):

| Event | Recompute |
|---|---|
| Layout created, re-based, deleted, or game copied | that layout's `site_rules`; that game's roll-up |
| A field's rules are edited | `site_rules` of every layout on that field (`idx_base`), and those games' roll-ups; layouts with a new conflict get `needs_review = 1` |
| A field is deleted or removed | nothing: layouts keep their last snapshot, as they keep the pinned drawing (call 22) |
| The game's suitability changes | no site data changes; conflicts are re-evaluated and `needs_review` set (§12.3) |

   Stored, not computed at query time: the library filters and cards must not join through
   layouts and fields on every search, and a field edit is rare. A field with more than
   2,000 dependent layouts is recomputed in batches of 500 within the same request; that
   bound is far above anything expected.
5. **Privacy**: a rule badge reveals a property of a site, not which site. It is shown to
   anyone who can view the game, consistent with call 23.

```sql
-- db-migrations/…-battle-game-layouts.sql (phase 6)
CREATE TABLE IF NOT EXISTS ork_battlegame_site_rule (
  battlegame_id  INT UNSIGNED NOT NULL,
  rule           VARCHAR(20) NOT NULL,
  layouts        TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (battlegame_id, rule),
  KEY idx_rule (rule, battlegame_id)
);
-- and on ork_battlegame_layout:  site_rules VARCHAR(200) NOT NULL DEFAULT '',  acks TEXT NULL,
--                                kind ENUM('site','generic') NOT NULL DEFAULT 'site'   (§13)
```

**Library filters** ("My constraints", a collapsible group, remembered per browser):

| Filter | Predicate |
|---|---|
| Works without archery | `projectiles IN ('none','allowed')` |
| Nothing thrown | `projectiles IN ('none','allowed') AND spell_balls IN ('none','allowed')` |
| No siege | `siege IN ('none','allowed')` |
| No casters needed | `magic IN ('none','allowed')` |
| Mode: class-less / classes without casters / full magic | `EXISTS` on `ork_battlegame_mode` per the groups in §6.3 |
| Mode: any specific mode | `EXISTS` on `ork_battlegame_mode` |
| Uses archery (I want it) | `projectiles IN ('required','allowed')` |
| Nothing staked | `anchored_props = 0` |
| Youth friendly; newcomer friendly | `audience IN ('all_ages','youth')`; `audience IN ('all_ages','newcomer','teaching')` |
| Fits N players | `total_min`, `total_max` (§6.5) |
| Has a layout for a site like mine | `EXISTS` on `ork_battlegame_site_rule` (a convenience, labelled as such) |
| "Match my field" (phase 6) | picks one of my fields and switches on the filters its hard-checkable rules imply |

Games that do not state a switch (`unset`) are **left out** of a "works without" filter by
default, with a visible "Include games that don't say (N)" toggle, so a strict search never
quietly drops most of the library nor quietly includes an unsuitable game.

## 13. Using a game at your own field

Confirmed by the owner: some games ship a default map that you can edit for your own
field; browsing the library you can pick a game designed elsewhere, see the map from its
original location, and check whether it overlays cleanly onto your own location; if it
does not, you choose whether to continue without a map.

### 13.1 What a game carries

- **Site layouts** (`kind = 'site'`): drawn on a field base. The original location's map
  travels with the game as pinned geometry (call 22), visible to every viewer of the game.
- **A generic layout** (`kind = 'generic'`): drawn on a free grid with no base, meant as
  the default map anyone can adapt ("two bases 150 ft apart, bell in the middle"). At most
  one per game. It is the first candidate offered for a fit check.

### 13.2 The flow: "Use at my field"

On the game page, beside Copy (signed in; phase 7):

1. **See the original map(s)**: the layout switcher, as for any viewer.
2. **Pick one of my fields**: fields I manage or can view, my park's first.
3. **Fit check** (§13.3) runs in the browser against the chosen layout and shows a report:
   a verdict line, the list of what does not fit, and a preview with the layout ghosted
   over my field in the best orientation.
4. **Choose**:
   - **Adopt onto my field**: makes my own copy of the game (the normal copy, §9.2) with
     one layout on my base, elements placed by the best transform; elements that did not
     fit wait in a "To place" tray beside the canvas, and the layout opens in the editor.
     If the game is already mine, it adds a layout instead of copying.
   - **Adopt and adjust the game**: the same, after showing the site-rule conflicts from
     §12.3 with their choices.
   - **Continue without a map**: the normal copy with no layouts. Always offered; it is the
     default button when the verdict is "does not fit".
   - **Cancel**.

Nothing is scaled: a cell is 5 ft on both fields, so a 50 ft spell range stays 50 ft. A
field that is too small gets an honest "does not fit" with the numbers.

### 13.3 Fit check (sketch)

`BgmCore.fitCheck(layoutDoc, sourceBaseDoc|null, targetFieldDoc, game, targetRules)`; pure;
the server runs the ordinary layout validation (§11.2) on whatever is finally saved, so
the check itself is advisory.

1. **Footprint.** Rasterize every `markers` and `structures` element and every `zones`
   element to cells: set `F`, with bounding box `bw × bh`. Record each element's cells.
2. **Target mask.** `P` = target playable cells; `X` = target no-go cells.
3. **Orientations.** The 8 rigid ones: rotations of 0 / 90 / 180 / 270°, each plain and
   mirrored. Rotation by 90° is allowed here (unlike the editor) because the whole layout
   moves as one and the result lands on a different canvas.
4. **Placements.** For each orientation, slide the footprint's bounding box over `P`'s
   bounding box, one cell at a time. Reject at once any placement where a footprint cell
   lies in `X`. Score the rest by `(elements fully inside P, footprint cells inside P,
   −distance between the footprint's centroid and P's centroid)`, compared in that order.
   Rows are held as bitsets, so one placement costs `bh` bitwise operations; worst case
   8 × 120 × 120 placements × 120 rows ≈ 14 million word operations, run in slices so the
   page stays responsive, and stopped early on a perfect score.
5. **Verdict.**
   - **Fits**: every element inside `P`.
   - **Fits with changes**: at least 70% of elements and every team's start inside; the
     rest are listed ("Blue respawn falls in the creek", "Capture point 3 is outside the
     field") and go to the tray on adopt.
   - **Does not fit**: anything less, or the footprint's box exceeds the playable box in
     every orientation ("Needs about 180 × 120 ft; your field is 150 × 100 ft").
6. **Also reported**, after the best placement: elements landing on the target's terrain
   (a start in "water" or "woods": warning); the §11.3 warnings recomputed; **site-rule
   conflicts** between the game and the target field (§12.3); how the original site's
   rules differ from mine ("drawn for a site that allows archery; yours does not").
7. Distances between elements are unchanged by construction, so spawn spacing and range
   relationships survive the move; the report says so.

API: fit checking needs no endpoint (`field_get` and `layout_list` already return the
documents). Adoption is one action, `BattleGameAjax/layout_adopt` (login, CSRF):
`game_id, layout_id, slug?, field_id, transform{rot, mirror, dx, dy}, tray[]` →
`{game_id, layout_id}`. The server applies the transform itself with
`BattleGameMap::transform()`, validates, and drops into the stored document only elements
that pass; tray elements are returned to the editor and not stored until placed.

## 14. Attendance-aware suggestions

The moment a game is chosen is at the park, after sign-in. The library should be one tap
from there and already know how many people are on the field.

### 14.1 Where it attaches (verified)

- Sign-in page: `Attendance/park/{park_id}` → `Controller_Attendance::park()`
  (`orkui/controller/controller.Attendance.php`), template
  `orkui/template/default/Attendance_park.tpl`. Rows are added by
  `AttendanceAjax/park/{id}/add` → `Attendance::AddAttendance`
  (`system/lib/ork3/class.Attendance.php`), and by self sign-in links (`SignIn/index`,
  `Attendance::UseAttendanceLink`). The page's list is
  `Model_Attendance::get_attendance_for_date($park_id, $date)`.
- Who may sign people in: `has_authority($uid, AUTH_PARK, $park_id, AUTH_EDIT)`
  (`CanAddAttendance` in that controller).
- `ork_attendance` has `park_id`, `date`, `mundane_id`, `class_id`; one row per player per
  park day.

### 14.2 Design

- **Non-blocking.** `Attendance_park.tpl` gains one collapsed panel header, "Battle games
  for today (N signed in)". Nothing is fetched until it is opened; then
  `battlegame-suggest.js` is loaded and calls `BattleGameAjax/suggest`. `park()` and the
  add path are not touched: no extra query, no extra include. If the library is switched
  off or the call fails, the panel says so and sign-in is unaffected.
- **Count source.** Server-side: `COUNT(DISTINCT mundane_id)` from `ork_attendance` for
  that `park_id` and `date` with `event_id = 0`, excluding rows flagged online (the
  `Online` flag `AddAttendance` already takes). The panel shows it in an editable box
  ("Playing: 14") because sign-in is not the field: people leave, reeves sit out. The
  override lives in the browser for that park and date; it is never stored on the server.
  The panel re-reads the count when the page's own add or delete calls succeed (it listens
  for the event the page already raises, or re-polls on focus), never on a timer.
- **Read-only and permission-true.** `suggest` is a search: it returns only games the
  caller may view (`visibleWhere`), ranked. Anyone who can open the attendance page can
  open the panel; a signed-out viewer gets public games. It writes nothing.

### 14.3 Matching and ranking

`BattleGameSuggest::rank(array $games, int $n, array $ctx): array` (pure, in
`class.BattleGameSuggest.php`). For headcount `n`, per game, using `total_min` /
`total_max` and the ideal range converted the same way:

| Tier | Rule | Shown as |
|---|---|---|
| **Great fit** | `n` inside the ideal range; or no ideal given and `n` in the middle half of min..max | first |
| **Fits** | `total_min ≤ n ≤ total_max` (open ends count as fitting) | second |
| **Stretch** | outside by at most `max(2, 15% of the bound)` | a separate, labelled list: "A stretch at 6: needs 8+" |
| **Hidden** | further outside | not shown ("6 signed in" never shows a 20-minimum game) |
| **Unknown** | no player counts stated | last, collapsed: "Doesn't say how many players" |

Adjustments within a tier (a score, highest first):

- **Team arithmetic.** For `two_team` / `multi_team` / `many_small_teams` with `count_basis = per_team`, there
  must be a team count `t` in `team_count_min..max` with `n / t ≥ players_min`; otherwise
  the game drops to Stretch. If `n` is not divisible into even teams and `uneven_ok` is
  not 1, a small penalty and a note: "Odd number: one side will be short." `uneven_ok = 1`,
  `free_for_all`, `asymmetric_attack_defense`, `predator_prey`, `dynamic_switching` and
  `pve_roles` take no penalty; `team_size_fixed` must divide `n` (or leave a remainder the
  note names: "teams of 3: two players over"); roles with a fixed count are subtracted
  first (one Shark, two Captains), and roles filled by reeves are not counted at all.
- **Reeves.** `n` is players; if `reeves_min` is set the card says "plus 2 reeves" and, when
  the caller has ticked "reeves come out of the headcount", the game is ranked at
  `n − reeves_min`.
- **Recently played here.** A play logged at this park (§14.4) in the last 14 days: strong
  down-rank and a "Played here last week" tag; 15 to 42 days: mild. Never hidden.
- **This park's own.** Games shared to this park or kingdom, games in the park's saved or
  featured sets (phase 3, CA-13 when on), and games with a layout on one of this park's
  fields rank up, in that order, and say why.
- **Time.** With "minutes left" entered, games whose `duration_min + setup_minutes`
  exceeds it drop to Stretch with the reason.

Optional filters, carried from the park and all visible and switchable (none is silent):

| Filter | Default | Source |
|---|---|---|
| Site rules | **on** when every active field linked to this park (`ork_battlegame_field.park_id` or park-owned) shares a hard-checkable rule, e.g. no archery; a field picker when the park has several | §12.2 |
| Mode mix | off; a hint is offered: "9 of 14 signed in as a class with spells" from today's `class_id`s | `ork_attendance.class_id` |
| Youth present | off, manual | ORK has no reliable age data to derive it from |
| Minutes left | empty, manual | — |
| Props we have | off, manual tick list of prop kinds (the park inventory when CA-09 is on) | §6.2 props |
| Purpose | any | §6.3 |

### 14.4 Play log

```sql
-- db-migrations/…-battle-game-plays.sql (phase 8)
CREATE TABLE IF NOT EXISTS ork_battlegame_play (
  play_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  battlegame_id  INT UNSIGNED NOT NULL,
  park_id        INT NOT NULL,
  played_on      DATE NOT NULL,                  -- matches ork_attendance.date for that park day
  event_calendardetail_id INT NOT NULL DEFAULT 0,
  player_count   SMALLINT UNSIGNED NULL,         -- the panel's "Playing" number at the time
  layout_id      INT UNSIGNED NULL,
  logged_by      INT NOT NULL,
  created_at     DATETIME NOT NULL,
  PRIMARY KEY (play_id),
  UNIQUE KEY uq_once (battlegame_id, park_id, played_on, logged_by),
  KEY idx_park (park_id, played_on),
  KEY idx_game (battlegame_id, played_on)
);
```

- A **"We played this"** button on each suggestion and on the game page (with a park and
  date picker there). Logging needs the same authority as signing people in for that park
  (`AUTH_PARK` / `AUTH_EDIT`), and the game must be viewable by the logger. Undo for the
  same person the same day.
- The log is tied to attendance by `(park_id, played_on)`, not by a foreign key into
  `ork_attendance` (which is per player). It never writes to attendance and grants no
  credit.
- A play is visible to officers of that park and, as a bare count ("played 12 times"), to
  viewers of the game. Which parks played it is not shown to others (CA-16 opens that to
  the game's owner, in aggregate).
- It is optional throughout: suggestions work with an empty log.

### 14.5 API

| Action | Login | CSRF | Request | Success payload |
|---|---|---|---|---|
| `suggest` | no | no | `park_id, date, n?` (override), `reeves_in_count?, minutes?, youth?, modes[]?, props[]?, field_id?, rules[]?, purpose[]?` | `count{signed_in, used}, park_rules[{rule, on, source}], class_hint, tiers{great[], fits[], stretch[], unknown_count}`; each row is a card plus `why[]`, `note?`, `last_played?` |
| `play_log` | yes | yes | `game_id, park_id, played_on, player_count?, layout_id?` | `play_id` |
| `play_undo` | yes | yes | `play_id` | — |
| `plays` | yes | no | `park_id, from?, to?` | `plays[{play_id, game{id, title}, played_on, player_count}]` (park officers) |

`suggest` validates `date` and bounds `n` to 1..2000; when `n` is absent it uses the
attendance count; it caps the candidate set at 500 rows from SQL (headcount window plus
filters) before the PHP ranking. The standalone library gets the same ranking under a
"For N players" sort, so the panel is not the only way in.

## 15. Testing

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
- **Catalogue against the research** (`BattleGameCatalogTest`, phase 1): a fixture
  `tests/fixtures/battlegames/research-examples.json` holds at least 15 of the reference's
  §8 games entered through the real validators (Ring the Bell, Capture the Flag, Castle
  Defense with its 2 × players pool and grouped attacker respawn, Regicide's Captain pool,
  Jugging's hit-severity respawn and win by 2, Three Man Forever, Assassin Game, Domination,
  Trollball, Healer's Mercy, Sharks & Minnows, Elfland's secret Holds, Island of Dread,
  Phoenix Ball's external rules, Tavern Brawl). Each must save without using a `custom`
  key for anything the taxonomy names, and `deriveTotals` and `summaryLine` are asserted
  for each. This is the schema's acceptance test.
- **Suitability and site rules** (unit `BattleGameFitTest.php`; integration in the field
  and layout tests): mode defaults never overwrite a set value; consistency errors;
  `siteConflicts` for every row of the §12.3 table; a conflict blocks a layout save, an
  acknowledgement unblocks it and is cleared when the rule changes; editing a field's
  rules rewrites `site_rules` on its layouts and the games' roll-ups in the same
  transaction and sets `needs_review`; a deleted field leaves snapshots alone; each
  §12.4 filter, including the "doesn't say" toggle and its count; the JS mirror agrees on
  shared fixtures.
- **Fit check** (`tests/js/bgm-core.fit.test.js`, phase 7): fits as drawn; fits only
  rotated or mirrored; fits with two elements out (and which); too large with the reported
  dimensions; never places a cell in a no-go zone; distances preserved; a 120 × 120 worst
  case finishes within a time bound. Integration: `layout_adopt` applies the transform
  server-side, stores only valid elements, copies the game when it is not mine and adds a
  layout when it is; refused for a game or field the caller cannot view.
- **Suggestions** (unit `BattleGameSuggestTest.php`; integration
  `BattleGameSuggestTest` with `AttendanceFixture`): tier boundaries (6 signed in never
  returns a 20-minimum game; a 7-minimum game is a labelled stretch); per-team and per-role
  arithmetic; fixed team size remainders; odd numbers with and without `uneven_ok`;
  reeve-filled roles not counted; recently-played down-rank; the count excludes online and
  event rows and duplicates; override wins; only viewable games returned for each fixture
  viewer; park rule defaults on only when every linked field shares the rule; `play_log`
  refused without park authority, unique per day, undoable, and writes nothing to
  `ork_attendance`. A regression test asserts `Controller_Attendance::park()` issues no
  battle-game query (the panel is lazy). Playwright (`battle-game-suggest.spec.ts`): sign
  in two players on the attendance page, open the panel, see the count and a fitting game,
  change the override, log a play, see "Played here today".
- **Creative additions** (`tests/Unit/BattleGameX*Test.php`, `tests/Integration/…`, one
  file per addition, deleted with it): each addition's pure class; and one shared
  `BattleGameFeaturesTest` asserting that with every flag off, every `BattleGameX` route
  and action answers not-available and every slot renders empty, and that the core suites
  pass with all flags off and with all flags on.
- During the build run unit tests and the phase's own specs; full e2e near merge only.

## 16. Phases

Each phase ships on its own and leaves the site working. Core phases 1 to 8 depend on no
creative addition (§17).

1. **Write and keep.** Library migration; `BattleGameCatalog` reconciled with the research
   reference; domain read and write for the owner; model; the form (§8) with all
   structured sections, mode defaults and conditional fields; read view with the summary
   line; `index` (Mine only); soft delete; CSRF; unit and integration tests. Nav entry.
2. **Share and browse.** Visibility with snapshots; `canView` + `visibleWhere`; share check;
   library tabs, search and filters including the suitability filters (§12.4);
   "For N players" ranking (the pure part of §14.3); share link and `BattleGame/s/{slug}`;
   signed-out public view; profanity check; limits; `noindex`; the agreement test; e2e
   spec. **Release point**: What's New entry and `docs/battle-game-library-guide.md`.
3. **Copy and save.** Copy with lineage and credit; saves and the Saved tab; sort by copies
   and saves; park and kingdom profile links and scope routes; print stylesheet.
4. **Moderation.** Officer unshare and release, admin remove and restore, hold banner,
   activity log, a removed-games filter for ORK admins.
5. **Field bases and the editor.** Field tables including site rules (§12.2);
   `BattleGameMap` validation with the shared fixtures; `BattleGameField`; `bgm-core`,
   `bgm-render`, the editor in base mode with the "must" and phase-5 "should" rows of
   §10.6; field list and view pages; org ownership; sharing; clone; SVG / PNG / print.
   Useful alone: a park's field map with its rules.
6. **Layouts on top.** Layout table; `BattleGameLayout`; layout mode with the dimmed base;
   palette from the game's teams, objectives and zones; containment validation; reference
   clearing and remapping; pinning and rebase review; free-grid and generic layouts;
   mirror; warnings; site-rule guidance and acknowledgements (§12.3); badges, roll-up and
   "Match my field" (§12.4); layouts on the game and share pages; copy carries layouts.
7. **Use at my field.** Fit check, adopt, tray, continue without a map (§13).
8. **Attendance-aware suggestions and the play log** (§14). Needs only phase 2; it uses
   site rules when phase 5 exists and works without them. May ship any time after 2.
9. **Creative additions, wave A**: the "must" items of §17, each behind its flag, in the
   order listed there.
10. **Creative additions, wave B**: the "later" items of §17, each its own small build.

Not planned as phases: the read-only JSON-gateway service and `docs/api/battle-games.md`
(§9.3), the background image underlay and the reachability warning (§10.6), a sitemap
entry. Each is its own spec when wanted.

## 17. Creative additions (cuttable)

Ideas beyond the request, mined from the research reference's §10 (35 ideas, each tied to
a real game or to Easygard's design guidance) and from the shape of a game day: choose,
form teams, brief, run, score, log, adapt. **Everything here is optional and removable.**

### 17.1 Rules that make them cuttable

- **A flag each.** `define('BGL_CA_<NAME>', …);` in `config.dist.php` (shipped `false`),
  `config.dev.php` and `config.test.php` (`true`), the way those files already carry optional switches
  (`SURVEY_EDIT_SECRET`, `CACHE_ENABLED`). An undefined or false flag means off.
  `BattleGameFeatures::on('card')` (`system/lib/ork3/class.BattleGameFeatures.php`, pure:
  `defined()` + `constant()`) is the only way code asks. Off means: routes answer
  not-found, AJAX actions answer `{status:1, error:'Not available.'}`, and the core
  templates' extension slots render nothing.
- **Its own files.** One migration per addition that needs tables
  (`db-migrations/…-battle-game-ca-<name>.sql`, new tables only, never an `ALTER` of a core
  table); one domain class (`class.BattleGame<Name>.php`); one page controller
  `controller.BattleGameX.php` and one JSON controller `controller.BattleGameXAjax.php`
  **shared by all additions**, with one clearly delimited method group per addition;
  templates `BattleGameX_<name>.tpl`; scripts `battlegame-x-<name>.js`; tests
  `BattleGameX<Name>Test.php`. Deleting an addition is deleting its files and its method
  group, then dropping its tables.
- **One-way dependency.** Core code never calls an addition's class. Core templates expose
  named slots (`<?php bgl_slot('game_view_actions', $ctx) ?>`), and each enabled addition
  registers what it puts there in `BattleGameFeatures::slots()`. With every flag off the
  slots are empty and the core is byte-for-byte what phases 1 to 8 built.
- **No core column, constant or validation rule exists for an addition's sake.** Where an
  addition wants to store something on a game, it has a side table keyed by `battlegame_id`.
- **Data on removal.** Each migration file ends with a commented `DROP TABLE` block for the
  day the addition is cut.
- **Priority**: **must** = build in wave A; **later** = wave B, documented here in enough
  detail to build; **idea** = recorded, not designed.

### 17.2 Summary

| ID | Addition | Value | Effort | Priority | Needs |
|---|---|---|---|---|---|
| CA-01 | Game card and briefing sheet (print, QR) | high | low | must | phase 1 |
| CA-02 | Auto-written rules summary and "explain it in 60 seconds" | high | low | must | phase 1 |
| CA-03 | Surprise me | medium | low | must | phase 2 |
| CA-04 | Game runner: clock, score, pools, refresh, on a phone | high | medium | must | phase 1 |
| CA-05 | Game-day plan (run sheet) | high | medium | must | phase 2 |
| CA-06 | Collections | medium | low | must | phase 2 |
| CA-07 | After-game feedback: worked well, best headcount, balanced? | high | low | must | phase 8 |
| CA-08 | Sit-out estimate and design hints | medium | low | must | phase 1 |
| CA-09 | Park prop kit and "can we run this?" | medium | medium | must | phase 8 |
| CA-10 | Export (Markdown, JSON, Easygard field set) | medium | low | must | phase 1 |
| CA-11 | Team maker from the sign-in list | high | medium | later | phase 8 |
| CA-12 | Secret-assignment dealer | medium | medium | later | CA-11 |
| CA-13 | Featured shelf for a park or kingdom | medium | low | later | phase 4 |
| CA-14 | Report a game | medium | low | later | phase 4 |
| CA-15 | Lineage tree | low | low | later | phase 3 |
| CA-16 | Designer stats and "games designed by" on a profile | medium | low | later | phase 8 |
| CA-17 | Change history and revert | medium | medium | later | phase 1 |
| CA-18 | Follow a game: notify on update | low | low | later | phase 3 |
| CA-19 | Modifier games (EPIC, Spy) stacked on a base game | medium | medium | later | CA-01 |
| CA-20 | Glossary pop-ups | low | low | later | phase 1 |
| CA-21 | Import (JSON; paste a write-up and map its fields) | medium | medium | later | CA-10 |
| CA-22 | Class-mix warnings from today's sign-in | medium | medium | later | phase 8 |
| CA-23 | Rotation scheduler for role-rotation games | low | low | later | CA-04 |
| CA-24 | League and tournament mode | — | high | idea | — |
| CA-25 | Quest-night planner | — | high | idea | — |
| CA-26 | Progressive monthly campaign planner | — | medium | idea | CA-05 |
| CA-27 | Free-text reviews and comments | — | medium | idea | CA-14 |
| CA-28 | Kingdom review queue (draft / reviewed states) | — | medium | idea | — |
| CA-29 | Localized strings | — | medium | idea | — |
| CA-30 | Seasonal and event theme tags | — | — | idea | — |
| CA-31 | Live shared scoreboard (several phones, one game) | — | high | idea | CA-04 |

### 17.3 Wave A (must)

**CA-01 Game card and briefing sheet.** `BGL_CA_CARD`.
*Why*: Easygard's own rule is "if the game can't be explained clearly in the five minutes
before the game starts, it might be too complex", and its template leads with the
objective (research §10.3 idea 9). A reeve needs one page in hand, not a web page.
*What*: `BattleGameX/card/{id}` (and `/card/s/{slug}`): a one-page, large-type sheet built
only from stored fields. Front: title, objective line, teams, lives / respawn / refresh,
win condition, zones and chants, the layout if any. Back: setup checklist with tick boxes,
prop list with quantities and substitutes, staff roles, a blank score grid shaped by
`win_metric` (tally columns per team; a time column for `hold_time`), safety notes. A QR
code of the share link when one is on, drawn by the existing `Controller_QR` code path.
Type-aware (idea 10): choose "playing as Ditch / Class" and the card shows that mode's
respawn value from `ork_battlegame_mode`. Warns "long briefing" above 12 rule lines.
*Touches*: `BattleGameX_card.tpl`, `battlegame-x-card.css` (print), slot
`game_view_actions`. No tables.

**CA-02 Auto-written rules summary.** `BGL_CA_NARRATE`.
*Why*: most real write-ups are a field list plus a paragraph; authors who fill the fields
should not have to write the paragraph too, and a consistent "say it in 60 seconds" script
is what a newcomer hears (research §10.3, §10.7).
*What*: `BattleGameNarrator::summary($game)` and `::pitch($game)`, pure functions that turn
the structured fields into plain sentences ("Two teams. Everyone has unlimited lives and
comes back at their base after a 60 count. First team to ring the other's bell three times
wins."). Shown on the read view and the card under "In short"; the author may replace it
with their own text and reset to automatic at any time.
*Touches*: `class.BattleGameNarrator.php`; side table `ork_battlegame_pitch`
(`battlegame_id` PK, `pitch_md`, `teach_md` teaching tips); `BattleGameXAjax/pitch_get`,
`pitch_save`; slots `game_view_top`, `game_edit_extra`.

**CA-03 Surprise me.** `BGL_CA_RANDOM`.
*Why*: the hardest part of park day is deciding; "pick one for us" inside today's limits
ends the debate.
*What*: a button on the library and on the suggestions panel that returns one random game
from the current filter set, weighted toward the "great fit" tier and away from recently
played. "Another" re-rolls without repeating within the session.
*Touches*: `BattleGameXAjax/random` (reuses `BattleGame::search` and
`BattleGameSuggest::rank`); slot `library_toolbar`. No tables.

**CA-04 Game runner.** `BGL_CA_RUNNER`.
*Why*: reeves keep clocks, pools and scores in their heads and on paper while refereeing.
The research lists the real needs: halves with a break (Trollball), hidden random Holds
every 9 to 11 minutes known only to reeves (Elfland), refresh every N minutes or points, a
countdown when all points are held (Domination), pools with penalties (Island of Dread
wipe = −4), per-role point values (Captain 20, Orc 4), win by two (Jugging) (§10.4 ideas
12 to 15).
*What*: `BattleGameX/run/{id}`: a phone-first page configured from the game's fields.
Game and round clocks; a respawn "count caller" (tap to start a 60 count, several at
once); team score with buttons generated from objectives and role point values; life-pool
counters per team and per VIP role with a "Shattered" state; refresh reminders from
`refresh_trigger`; secret-timing alerts shown only on this screen; a refresh-voucher
tally; sound and vibration; Screen Wake Lock where the browser has it. **All state lives
in the browser (`localStorage`)**: no server writes, works with a weak signal, nothing to
moderate. "Finish" offers the result to the play log when phase 8 is on.
*Touches*: `BattleGameX_run.tpl`, `battlegame-x-runner.js` with a pure UMD core
`battlegame-x-runner-core.js` (clock maths, scoring, pool rules) tested under `tests/js`;
slot `game_view_actions`. No tables.

**CA-05 Game-day plan.** `BGL_CA_PLAN`.
*Why*: a park day is a sequence: warm-up, main game, filler. Easygard's pacing guidance is
about one refresh an hour and a mix of intensity (§10.9 idea 31).
*What*: an ordered list of games for a date and park, with per-item minutes. The plan page
totals time (duration plus setup), flags prop changeovers between consecutive games,
shows a variety strip (intensity, mode, objective type) and warns on three high-intensity
games in a row or a plan with no newcomer-suitable game. "Fill it for me" proposes a
warm-up, a main and a filler from the suggestions for a headcount. Prints as a run sheet
that concatenates game cards (CA-01 when on). Private to its owner, or shared with the
park's officers.
*Touches*: `…-battle-game-ca-plan.sql`: `ork_battlegame_plan` (`plan_id`,
`owner_mundane_id`, `park_id`, `plan_date`, `title`, `shared_with_park`, timestamps),
`ork_battlegame_plan_item` (`plan_id`, `sort`, `battlegame_id`, `minutes`, `note`);
`class.BattleGamePlan.php`; `BattleGameX/plans`, `/plan/{id}`; `BattleGameXAjax/plan_*`;
slots `game_view_actions` ("Add to plan"), `suggest_row_actions`.

**CA-06 Collections.** `BGL_CA_COLLECTIONS`.
*Why*: people already group games by occasion ("Practice Games" sections in both champion
handbooks; a newcomer "first day" set, research §10.7 idea 25).
*What*: named, ordered sets of games ("Newcomer day", "Rainy-day indoor", "Quest night")
with the same four visibility levels and share link as a game. A collection shows only the
members the viewer may see. Three starter collections are seeded as ordinary rows owned by
an ORK admin once the library has content; no special mechanism.
*Touches*: `…-battle-game-ca-collections.sql`: `ork_battlegame_collection` (same sharing
columns as a game), `ork_battlegame_collection_item`; `class.BattleGameCollection.php`
(reuses `BattleGame::canView` / `visibleWhere`); `BattleGameX/collections`,
`/collection/{id}`, `/c/{slug}`; slots `library_tabs`, `game_view_actions`.

**CA-07 After-game feedback.** `BGL_CA_FEEDBACK`.
*Why*: "take notes, and reflect on the choices you made after the game" (Easygard,
research §10.9 idea 35); and the question a browser most wants answered is "did it work,
and with how many?".
*What*: after "We played this" (§14.4), four taps, all optional: worked well / it was fine
/ would not run again; balanced? yes / one-sided; how long it really took; a 200-character
private note to self. The game page shows aggregates only: "Played 12 times · worked well
9 · best with 12 to 18 players (from 12 plays) · usually 25 min". No free text is shown to
others, so there is nothing to moderate. Aggregates appear from 3 plays up.
*Touches*: `…-battle-game-ca-feedback.sql`: `ork_battlegame_play_feedback` (`play_id` PK,
`verdict`, `balanced`, `minutes`, `note`); `class.BattleGameFeedback.php`;
`BattleGameXAjax/feedback_save`, `feedback_summary`; slots `game_view_stats`,
`play_logged`. Reads `ork_battlegame_play`; never alters it.

**CA-08 Sit-out estimate and design hints.** `BGL_CA_HINTS`.
*Why*: Easygard's "Keep People Active" principle, its warning that personal life pools
leave newer players "Shattered out of games early... as long as a half hour", and "dying
should generally be the worst outcome on the field" (research §10.8 idea 30, §3).
*What*: `BattleGameHints::for($game)`, pure, returns advisory lines for the form's side
panel and the read view's "Design notes": expected sit-out per death from the respawn
count; "one life and no rounds: first players out wait the whole game"; a respawn shorter
than the count named in a zone or ability note; a team pool formula against the stated
player range; "this is a footrace: the faster runner decides it" when `running_heavy` and
a grab-from-centre objective; a briefing-length estimate against `briefing_minutes`.
Never blocks, never edits.
*Touches*: `class.BattleGameHints.php`; `BattleGameXAjax/hints`; slots `game_edit_side`,
`game_view_notes`. No tables.

**CA-09 Park prop kit.** `BGL_CA_KIT`.
*Why*: an Equipment field is on 55 of 68 Easygard entries, with substitutes ("unused
throwies work great"; a medium shield as the bell) (§10.5 idea 18).
*What*: a park's officers keep a short inventory by prop kind with a quantity and a note
("cones 20, in the shed"). The suggestions panel gains "Props we have" from it
automatically; a game page shows "Your park can run this" or a bring list of what is
missing, counting declared substitutes.
*Touches*: `…-battle-game-ca-kit.sql`: `ork_battlegame_park_kit` (`park_id`, `kind`,
`label`, `quantity`, `note`); `class.BattleGameKit.php`; `BattleGameX/kit/{park_id}`
(officers: `AUTH_PARK` / `AUTH_EDIT`); slots `suggest_filters`, `game_view_props`.

**CA-10 Export.** `BGL_CA_EXPORT`.
*Why*: backup, and sharing outside the ORK. Easygard takes submissions as a fixed field
set by email (§10.6 idea 24).
*What*: for a game the viewer can see: Markdown (the read view as text), JSON (the full
game document, layouts included, schema-versioned), and an "Easygard fields" text block
(Objective, Teams, Lives, Respawn, Refresh, Players, Types, Equipment, Credited To, rules).
PDF is the browser's print of CA-01. Streams, writes nothing.
*Touches*: `class.BattleGameExport.php`; `BattleGameX/export/{id}/{format}`; slot
`game_view_actions`. No tables.

### 17.4 Wave B (later)

**CA-11 Team maker.** `BGL_CA_TEAMS`. *Why*: Easygard's balancing checklist (headcount,
class type, levels, keep companies apart) and its named methods: Quick Assignment,
Captains Traditional / Backwards / To-and-Fro, the Cup of Unbalancing, Zack Morris (§10.2
ideas 5 to 8). *What*: from today's sign-in list (names and classes already on the
attendance page), split into the game's team shape by a chosen method; drag to adjust;
"reeves sit out" picks; a squad mode above 40 players. Shown on a phone to read out.
Nothing is stored except, optionally, the method name on the play log. *Touches*:
`class.BattleGameTeams.php` (pure split functions), `BattleGameX_teams.tpl`,
`battlegame-x-teams.js`; reads attendance through the existing model; officers of the park
only. No tables.

**CA-12 Secret-assignment dealer.** `BGL_CA_DEAL`. *Why*: Assassin "Marks", Spy code
words in equal counts per team, Lords' Secret Agents: all dealt today by paper in a hat
(§10.4 idea 17). *What*: deal roles from `ork_battlegame_role` to the team maker's list
and show each on the reeve's phone one at a time ("hand the phone to Sir Dex"). No
accounts, no messages sent. *Touches*: `battlegame-x-deal.js`; client-only. Needs CA-11.

**CA-13 Featured shelf.** `BGL_CA_FEATURED`. *Why*: a park's champion wants "our games"
one tap away, and the suggestions ranking already has a slot for them (§14.3). *What*:
officers pin up to 20 viewable games to their park or kingdom, shown first on that scope's
library page. *Touches*: `…-ca-featured.sql`: `ork_battlegame_featured` (`scope_type`,
`scope_id`, `battlegame_id`, `sort`, `added_by`); slot `library_scope_top`.

**CA-14 Report a game.** `BGL_CA_REPORT`. *Why*: public games have no officer tier (§11.1);
admins need to hear about problems. *What*: signed-in "Report" with a reason pick and 200
characters; a queue for ORK admins and, for park / kingdom games, that scope's officers;
one report per player per game; resolves into the existing unshare / remove actions.
*Touches*: `…-ca-report.sql`: `ork_battlegame_report`; `BattleGameX/reports`.

**CA-15 Lineage tree.** `BGL_CA_LINEAGE`. *Why*: named variants are everywhere and are
credited as "Original, below is a modification" (§10.6 idea 20). *What*: on a game page, a
small tree of `root_id` relatives the viewer can see, with hidden ones counted but not
named; a "what changed" list comparing structured fields with the parent. *Touches*:
`BattleGame`-free reader `class.BattleGameLineage.php`; slot `game_view_credit`. No tables.

**CA-16 Designer stats.** `BGL_CA_STATS`. *Why*: credit is the reward for sharing
("Credited To" on every Easygard entry; §10.6 idea 23). *What*: the owner sees plays over
time, how many distinct parks and kingdoms (counts, never names), copies and saves; a
"Battle games designed" list on the player profile showing public games only. *Touches*:
`class.BattleGameStats.php`; `BattleGameX/stats/{id}`; one slot in
`orkui/template/revised-frontend/Playernew_index.tpl` guarded by the flag.

**CA-17 Change history and revert.** `BGL_CA_HISTORY`. *Why*: authors tune games after
each run; a bad edit should be undoable. *What*: on save, the previous full game document
is kept (last 20 per game); the owner can view a diff of structured fields and restore.
Hooks in through a `game_saved` slot callback, not a call from `BattleGame::update`.
*Touches*: `…-ca-history.sql`: `ork_battlegame_revision` (`battlegame_id`, `rev`, `doc`,
`by`, `at`).

**CA-18 Follow a game.** `BGL_CA_FOLLOW`. *Why*: a saved game that changes should say so.
*What*: saving a game can opt in to one notification per day when it is updated, through
the existing `Notification::Add` (`system/lib/ork3/class.Notification.php`). *Touches*:
`…-ca-follow.sql`: `ork_battlegame_follow`; `game_saved` slot callback.

**CA-19 Modifier games.** `BGL_CA_MODIFIER`. *Why*: EPIC and Assassination/Spy are rule
sets laid over a base game (taxonomy `is_modifier`, §10.6 idea 22). *What*: a side table
marks a game as a modifier and lists base games it suits; a game page offers "Play with a
modifier", and the card (CA-01) merges both rule lists. *Touches*: `…-ca-modifier.sql`:
`ork_battlegame_modifier` (`battlegame_id` PK), `ork_battlegame_modifier_base`.

**CA-20 Glossary pop-ups.** `BGL_CA_GLOSSARY`. *Why*: Nirvana, Shattered, Refresh, Lay-On,
Hold, "Alive!" are opaque to a newcomer (§10.7 idea 26). *What*: a fixed term list in
`BattleGameCatalog`-independent `class.BattleGameGlossary.php`; the read view wraps first
occurrences with a `data-tip`. No tables.

**CA-21 Import.** `BGL_CA_IMPORT`. *Why*: the existing corpus is text. *What*: (a) import
the JSON that CA-10 exports, as a new private game through the normal validators; (b) a
paste box that recognises "Label: value" lines (Objective, Teams, Lives, Respawn, Refresh,
Players, Equipment, Credited To) and pre-fills the form for review, never saving on its
own. The importer must set credits from the text and leave `origin_kind` for the user: an
imported write-up is someone else's game. *Touches*: `class.BattleGameImport.php`;
`BattleGameX/import`.

**CA-22 Class-mix warnings.** `BGL_CA_CLASSMIX`. *Why*: Regicide is "very unbalanced if one
team has the ability to repeatedly resurrect their King"; forced-class games need enough
players of that class (§10.1 ideas 2 and 3). *What*: in the suggestions panel, notes from
today's `class_id` counts against a game's class restrictions and `balance_md` keywords
("needs Archers: 2 of 14 signed in as Archer"). Advisory. *Touches*:
`class.BattleGameClassMix.php`; slot `suggest_row_notes`.

**CA-23 Rotation scheduler.** `BGL_CA_ROTATION`. *Why*: Castle Defense, Great Goblin
Massacre, The Kings Crown and Island of Dread rotate roles and compare times (§10.9 idea
32). *What*: a runner (CA-04) mode: timed turns per team, cumulative results. Client-only.

### 17.5 Ideas only

- **CA-24 League and tournament mode** (rosters, standings; Jugging 5 + 1 alternate).
  Large, and ORK has a `Tournament` module to reconcile with first.
- **CA-25 Quest-night planner** (NPC roster, artifacts, Quest Master). A different product.
- **CA-26 Progressive campaign planner**: "run simple games over a month to introduce a
  mechanic, then add another". A recurring view over CA-05.
- **CA-27 Free-text reviews and comments.** Deliberately not built: CA-07 gets the signal
  without the moderation load.
- **CA-28 Kingdom review queue** with reviewed / endorsed states.
- **CA-29 Localized strings.** `orkui/language/` exists; the catalogue's labels are already
  in one class, which is the hard part.
- **CA-30 Seasonal and event theme tags.** Free tags already cover it.
- **CA-31 Live shared scoreboard** across several phones. Needs server state and polling;
  CA-04 is single-device on purpose.

## 18. Open questions and assumptions

Each has a default applied above.

| # | Question | Default taken | Cost of changing |
|---|---|---|---|
| Q1 | Do the vocabularies in §6.3 match how Amtgard battlegames are really specified? | Taken from the research reference's revised taxonomy (82 games, 68 read in full from Easygard). AmtWiki stayed unreadable, so its facts are snippet-only; objective *parameters* are this spec's own. Re-check both in phase 1. | Small: keys and parameters are code. |
| Q2 | Who may create games: every player, or officers only? | Every logged-in, non-suspended player. | Small. |
| Q3 | Does a game belong to a person or to a park / kingdom? | A person. Fields may be org-owned (call 24). | Large for games: officer edit rights and a hand-over story. Decide before phase 2. |
| Q4 | Which park and kingdom does "share with my park" mean? | The owner's home ones, snapshotted. | Medium: a scope picker and a posting rule. |
| Q5 | Readable without logging in? | Public and link yes; park and kingdom need a login. | Small. |
| Q6 | Moderation of public games beyond ORK admins? | No; no report button in v1. | Medium. |
| Q7 | Can an author forbid copying? | No. | Small. |
| Q8 | Do copies stay linked for updates? | No. | Large; not recommended. |
| Q9 | Complexity and intensity: by whose judgement? | The author's, 1 to 5, optional; CA-07 feedback can later show what players found. | Trivial. |
| Q10 | Should class restrictions understand the rules (levels, abilities by name)? | No. Classes come from `ork_class`; everything else is free text with a rule. | Large: an abilities catalogue that follows rules revisions. |
| Q11 | Are variants descriptions or full alternative games? | Descriptions with an optional player range and credit; a layout may be tied to one. A variant that changes structure is a copy with lineage. The taxonomy's `changed_fields` JSON is not stored. | Medium. |
| Q12 | What "officer" level manages org fields and moderates? | `AUTH_CREATE` on the park or kingdom, as surveys use. | Trivial. |
| Q13 | Maximum field size. | 120 × 120 cells (600 × 600 ft). | Small; revisit if a real site is bigger. Rendering cost grows with area. |
| Q14 | When a base changes, what happens to layouts on it? | They stay on their pinned version until their owner reviews and moves them. | Medium to change to auto-follow; not recommended (silent breakage). |
| Q15 | A viewer of a shared game sees the geometry of a base they cannot view. Acceptable? | Yes: drawing only, no name, address or notes (call 23). | Medium: otherwise sharing a game requires its bases to be at least as visible. |
| Q16 | Are no-go safety notes shown to everyone who sees a layout? | Yes; that is their purpose. | Trivial. |
| Q17 | Should distances be straight-line or walking distance around walls? | Straight line between cell centres. | Medium (pathfinding). |
| Q18 | Warning thresholds (50 ft spawn spacing, 20% imbalance, 100 sq ft a player). | Guesses, in one constants block. | Trivial; needs a reeve's opinion. |
| Q19 | Is a satellite or photo underlay wanted, given storage and screenshot-licensing questions? | Deferred to its own spec. | Medium. |
| Q20 | Comments, ratings, "we ran this" reports? | A play log in the core (§14.4); structured feedback as CA-07; no free text shown to others. | Medium, plus moderation load, for free text. |
| Q21 | Tie-in to the event schedule's Battlegame items; third-party API? | Neither; classes stay off the `JsonServer` list. | Medium each. |
| Q22 | Does any of this touch the legacy `Game` class / `ork_game*` tables? | No. | — |
| Q23 | Should ORK admins read private games and fields? | No, not through the UI. | Trivial, but a privacy decision. |
| Q24 | Is `unset` on a suitability switch treated as "probably fine" or "unknown"? | Unknown: left out of "works without" filters, behind a toggle with a count (call 35). | Trivial. |
| Q25 | Should a site-rule conflict ever be a hard stop with no override? | No. Every hard conflict can be acknowledged ("I have permission"), visibly. | Trivial. |
| Q26 | Which site rules exist? | The 15 in §12.2; "no alcohol" and the time rules are informational only. "Contact level" is not modelled (one rule set for all Amtgard). | Trivial: a catalogue entry each. |
| Q27 | A game with layouts on sites with different rules: one claim or several? | Several, per layout, with a per-rule count on the card (call 34). | Small. |
| Q28 | Fit thresholds: 70% of elements and every team start for "fits with changes". | A guess, one constant. | Trivial. |
| Q29 | May the fit check rotate a layout by 90°? | Yes, in the fit check only (the editor does not). | Small. |
| Q30 | Whose fields can I fit a game onto? | Any field I can view; my park's listed first. | Trivial. |
| Q31 | What is "the headcount"? | Distinct players signed in at that park for that date, not online, not at an event; editable in the panel. Reeves are in it unless the box is ticked. | Trivial. |
| Q32 | Stretch margin: `max(2, 15%)`; recently played: 14 and 42 days. | Guesses, in `BattleGameCatalog::LIMITS`. | Trivial. |
| Q33 | Who sees that a park played a game? | That park's officers; everyone else sees a bare count on the game. | Small. |
| Q34 | Should "youth present" come from ORK data? | No: manual toggle. ORK has no dependable age field to derive it from. | Medium, and a privacy question. |
| Q35 | Are entries of other people's games (AmtWiki, Easygard write-ups) welcome? | Yes, with credit rows and `origin_kind`; the ORK owner is shown as "Entered by". Bulk import is CA-21 and must respect the source's terms; AmtWiki blocked automated reading and was not circumvented. | Policy, not code. |
| Q36 | Which creative additions get built? | Wave A (CA-01 to CA-10), each behind a flag set on in dev and test and **off in `config.dist.php` until the owner switches it on**. | None: that is the point of the flags. |
| Q37 | Should the suggestions panel also sit on the newer park profile page? | No, only `Attendance/park` in phase 8; the standalone library has the same ranking. | Small. |

## 19. Left to the builder

- Exact markup, class names, card layout, and the filter bar on phones.
- Whether the CSRF helper is copied into `Model_BattleGame` or lifted into a trait shared
  with `Model_Survey` (do not change `SurveyAjax` behaviour either way).
- How `viewer()` caches per-request park, kingdom and authority lookups.
- Icons and marker glyphs; the eight team colours and their patterns (check contrast in
  both themes and with a colour-blindness simulator).
- How merged cell outlines are computed, and whether the grid is an SVG `<pattern>`.
- Save-queue debounce and retry timings; how the rebase review lays out old and new.
- The print tiling's page maths.
- The boolean-mode sanitiser for `q`, as long as the tests in §15 hold.
