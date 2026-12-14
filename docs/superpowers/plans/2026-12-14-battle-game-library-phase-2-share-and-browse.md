# Battle Game Library, Phase 2: Share and browse — Implementation Plan

> **For agentic workers:** read `docs/superpowers/plans/2026-12-14-battle-game-library-README.md`
> first (binding), then this plan, then the spec sections named. Steps use `- [ ]`. One commit per task.

**Goal:** Owners share a game with their park, their kingdom or everyone, or by an unguessable link.
Everyone browses the library they may see, with search, filters (including the "My constraints"
suitability filters) and a "For N players" ranking. This phase is the **release point**.

**Architecture:** The visibility rule already exists in PHP (`BattleGame::canView`, phase 1); this phase
adds its SQL twin `visibleWhere` and an agreement test that pins them together. `search()` builds one
SQL query from normalized filters. Ranking for N players is pure (`BattleGameSuggest`). The library page
is server-rendered from `$_GET` (README D15); `battlegame-index.js` only enhances it.

**Spec:** §4 calls 4, 6, 7, 8, 14; §6.4, §6.5; §8.2 (share column); §9.2, §9.3; §11.1, §11.4; §12.4
(library filters); §14.3 (tier and team arithmetic only); §15; §16 item 2.

## Prerequisites

- Phase 1 complete (its acceptance criteria hold; `BattleGame`, `BattleGameCatalog`, fixture, pages exist).
- README §2 environment ready; the migration applied to `ork_test`.

## Global constraints

README §3 to §6 apply. Also:
- `search`, `tags` and `get` are the only read actions added; `CSRF_EXEMPT` becomes exactly
  `['get', 'preview_md', 'search', 'tags']`.
- No change to the migration (every column used here exists).
- The share check and profanity check run in the domain class, never only in JS.

## Review focus

1. `visibleWhere` and `canView` agree for every fixture viewer and row (the agreement test is real, not
   a reimplementation).
2. No unescaped value in any SQL string: catalogue keys whitelisted, ints cast, strings `esc()`'d, `LIKE`
   escaped, FULLTEXT sanitized.
3. Hidden and missing look identical on `get`, `game`, `s/{slug}`.
4. Holds (set in phase 4) already block raising visibility and switching a link on.

---

## Task 1: Pure helpers: share check, tags, filters, FULLTEXT query

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php`
- Create: `tests/Unit/BattleGameSearchPureTest.php`; Modify: `tests/Unit/BattleGamePureTest.php`

```php
/** README §6 share list. $doc = the get() payload or a stored document (core + lists). Returns [{field, message}]. */
public static function shareProblems(array $doc): array;
/** Tag list from the request: string "a, b" or array; each through BattleGameCatalog::normalizeTag; unique; max 8. */
public static function normalizeTags($raw): array;
/** Whitelisted, typed filters (table below). Unknown keys dropped; bad values become defaults. */
public static function normalizeFilters(array $raw): array;
/** FULLTEXT boolean string, or null when nothing searchable remains (caller then uses the LIKE fallback). */
public static function fulltextQuery(string $q): ?string;
/** Profanity in shared short text (README §6 list). Returns [errorKey => ProfanityFilter::ERROR_MESSAGE]. */
public static function profanityErrors(array $doc): array;
private const FT_STOPWORDS = ['a','about','an','are','as','at','be','by','com','de','en','for','from','how','i','in','is','it',
    'la','of','on','or','that','the','this','to','und','was','what','when','where','who','will','with','www'];
```

**`shareProblems`** (messages exactly):
| field | condition | message |
|---|---|---|
| `core.title` | empty | "Add a title." |
| `core.summary` | empty | "Add the objective in one line." |
| `modes` | none | "Pick at least one mode." |
| `core.players_min` | null | "Say the minimum number of players." |
| `core.team_structure` | `unset` | "Say how the teams work." |
| `core.lives_mode` | `unset` | "Say how many lives players have." |
| `core.respawn_trigger` | `unset` | "Say how players come back (or that they don't)." |
| `objectives` | none | "Add at least one objective." |

**`profanityErrors`**: one `ProfanityFilter` instance; check (with error key in brackets): core `title`,
`aliases`, `summary`, `origin_text`, `tie_breaker`, `out_term`, `alive_call` (`core.<f>`); each tag
(`tags.<i>`); team/role/object/zone `name`, objective `label`, prop `label`, variant `title`, credit
`person_name`, `person_title`, `group_text` (`<list>.<i>.<field>`). `firstMatch()` non-null → error.

**`normalizeFilters`** — output keys and rules:

| key | input | clean |
|---|---|---|
| `q` | string | trimmed, ≤ `q_chars` (mb), control chars removed; default `''` |
| `scope` | `all`, `mine`, `park`, `kingdom`, `public` (phase 3 adds `saved`) | default `all` |
| `scope_park_id`, `scope_kingdom_id` | int (phase 3 routes fill them) | default 0 |
| `purpose` | list of `PURPOSES` keys | unique list |
| `tag` | list | via `normalizeTags` |
| `players` | int 1..`players_max` | int or null |
| `team_structure`, `lives_mode`, `win_metric`, `battle_category`, `audience`, `setup_effort` | catalogue key of the field's constant | string or null |
| `mode` | list of `MODES` keys | unique list |
| `mode_group` | list of `MODE_GROUPS` keys | unique list |
| `no_archery`, `nothing_thrown`, `no_siege`, `no_casters`, `wants_archery`, `nothing_staked`, `youth`, `newcomer`, `include_unset` | `'1'`/`1`/`true`/`'on'` | bool |
| `complexity_max`, `intensity_max` | 1..5 | int or null |
| `reeves` | 0..50 | int or null |
| `credit` | string ≤ 80 | string or `''` |
| `credit_id` | int > 0 | int or null |
| `objective` | list of `OBJECTIVE_TYPES` keys | unique list |
| `class_id` | int > 0 | int or null |
| `class_rule` | `RESTRICTION_RULES` key | string or null (null with `class_id` means "any rule") |
| `max_minutes` | 1..`minutes_max` | int or null |
| `sort` | `recent`, `title`, `fit` (phase 3 adds `copies`, `saves`) | default `recent`; `fit` without `players` → `recent` |
| `page` | int ≥ 1 | default 1 |
| `per_page` | 1..`page_size_max` | default `page_size` |

Lists accept an array or a comma-separated string. Each list is capped at 20 entries.

**`fulltextQuery($q)`**: lower-case (`mb_strtolower`); replace every character that is not a letter, digit,
space, apostrophe or hyphen with a space (this strips `+ - < > ( ) ~ * " @` and others: hyphen is then also
replaced by a space, so do the operator strip first and hyphens second); split on whitespace; drop words
with `mb_strlen < 3` and words in `FT_STOPWORDS`; drop leading/trailing apostrophes; at most 8 words; return
`implode(' ', array_map(fn($w) => '+' . $w . '*', $words))`, or null when no word remains. (README D13: verified
on MariaDB 10.11 that stopwords and short words with `+` break the query.)

- [ ] **Step 1: Failing tests** in `BattleGameSearchPureTest`: each `shareProblems` row (a complete doc → `[]`;
  remove one item at a time → exactly that problem); `normalizeTags` (`"Flag, flag , CLASSIC"` → `['flag','classic']`);
  `normalizeFilters` for every row (bad enum → null; `sort=fit` without players → `recent`; per_page 500 → 100;
  `mode=ditch,bogus` → `['ditch']`); `fulltextQuery`: `'capture'` → `'+capture*'`, `'Ring the Bell'` →
  `'+ring* +bell*'`, `'win by 2'` → `'+win*'`, `'+evil -"drop"'` → `'+evil* +drop*'`, `'a'` → null, `'the of'` →
  null, `'O\'Brien'` → `"+o'brien*"`; `profanityErrors` with a known word from the filter's list (read
  `class.ProfanityFilter.php` to see where the list comes from and pick a word from it in the test at runtime,
  e.g. the first entry, so the test does not hard-code a slur) in a team name → `teams.0.name`.
- [ ] **Step 2: Run** → fail. **Step 3: Implement.** **Step 4: Run** → pass.
- [ ] **Step 5: Commit** `Battle games: share check, filter normalization, search query sanitizer`.

---

## Task 2: Visibility, share link, slug reads, profanity on save

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php`
- Create: `tests/Integration/BattleGameShareTest.php`

```php
public function setVisibility(int $gameId, int $uid, string $visibility): array; // Status, Visibility, ScopeLabel | Problems | Errors
public function setShareLink(int $gameId, int $uid, string $mode): array;        // mode on|off|regenerate → Status, Slug (null when off)
public function getBySlug(string $slug): ?array;                                  // raw row; slug must match /^[a-z0-9]{16}$/
public function scopeLabel(array $row): string;                                   // "Only you", "Shared with <park name>", "Shared in <kingdom name>", "Everyone"
private function newSlug(): string;                                               // 16 × [a-z0-9] via random_int
private function documentFor(int $gameId): array;                                 // core + lists as validateDocument returns them (for shareProblems / profanityErrors)
```

**`setVisibility` rules**, in order:
1. Row viewable (`canView`) else not found. Owner + `canEdit` else Status 3 "Only the owner can change who sees this game."
2. `$visibility` in `VISIBILITIES` else Status 1 "Pick who can see this game."
3. Same as current → Status 0 (no write, no activity).
4. Target above private and `hold_by IS NOT NULL` → Status 3 "An officer has unshared this game. It can't be shared
   again until they release it." (phase 4 sets holds.)
5. Target `park` and viewer `park_id = 0` → Status 1 "You need a home park to share with your park."; `kingdom` and
   `kingdom_id = 0` → "You need a home kingdom to share with your kingdom."
6. Target above private: `shareProblems(documentFor(id))` non-empty → Status 1, Error "Add these before sharing:",
   `Problems`. `profanityErrors` non-empty → Status 1, `Errors`, Error `ProfanityFilter::ERROR_MESSAGE`.
7. One transaction: `visibility`; when the target is above private set `scope_park_id = viewer.park_id`,
   `scope_kingdom_id = viewer.kingdom_id` (snapshot at the moment of sharing; going private keeps the snapshot);
   `published_at` set only if null; `updated_at` unchanged (sharing is not a content edit); activity
   `visibility` with detail `"<old> -> <new>"`.
8. Response `Visibility`, `ScopeLabel` (park/kingdom names from `ork_park.name` / `ork_kingdom.name`).

**`setShareLink`**: owner + `canEdit`; `on`/`regenerate` blocked by a hold (same message as rule 4) and by the
share and profanity checks (rule 6); `on` when a slug exists → returns it, no write; `regenerate` → new slug;
`off` → `share_slug = NULL`. New slugs: loop up to 5 times: `newSlug()`, `SELECT 1 … WHERE share_slug = '…'`,
use the first unused; the unique key is the final guard (a failed `UPDATE` → abort). Activity `link_on`,
`link_off`, `link_regen` (nothing for a no-op).

**`get($id, $uid, $slug)`** (phase 1 method): the viewer is built with `$slug`; when the game was reached by a
slug and the viewer is not the owner, `share_url` is never included. Owner (`can_edit`) gets `share_slug` in
the payload and `visibility`, `scope_label`; the controller turns the slug into `share_url`. Add `via_slug: bool`.

**Profanity on update**: in `update()`, after validation, if the stored row has `visibility <> 'private'` or a
non-null `share_slug`, run `profanityErrors($cleanDoc)`; errors → rollback, Status 1, `Errors`.

**Tests** (`BattleGameShareTest`, fixture; kingdom K with principality P; parks A (in K) and B (in P);
owner O in A; players: A-mate, K-mate in another park of K, P-member in B, outsider in another kingdom, park
officer of A, kingdom officer of K, admin):
- [ ] **Step 1: Failing tests:**
  - incomplete draft → `setVisibility(park)` Status 1 with exactly the missing problems; complete it → Status 0,
    `scope_park_id = A`, `published_at` set, activity row `"private -> park"`.
  - the owner moves to park B afterwards (fixture `UPDATE ork_mundane`) → the row's `scope_park_id` still A;
    A-mate still sees it (`get` Status 0), a B player does not.
  - kingdom share: K-mate sees it; P-member sees it (principality); outsider does not; a principality-owned game
    shared to kingdom P is seen by a K player (parent) — README D18.
  - signed out (`uid` 0): park/kingdom → not found; public → Status 0.
  - officers: park officer of A sees a park-shared game of A; kingdom officer of K sees it too; neither sees it
    once it is private.
  - suspended owner → Status 3; another player → not found for private, Status 3 for a park game they can see.
  - hold: set `hold_by` by SQL → raising visibility refused; link `on` refused; `off` allowed.
  - link: `on` → 16-char slug; `get` with that slug for the outsider and for uid 0 → Status 0 and
    `via_slug` true, no `share_slug`/`share_url`; wrong slug → not found; `regenerate` → old slug stops working;
    `off` → slug null; three activity rows.
  - profanity: a shared game updated with a bad word in a role name → refused with `roles.0.name`; the same
    edit on a private game without a link → accepted.
  - home-less player (`park_id = 0`) → park share refused with the message.
- [ ] **Step 2–4:** run (fail), implement, run (pass).
- [ ] **Step 5: Commit** `Battle games: visibility, share link, slug access, profanity on shared games`.

---

## Task 3: `visibleWhere` and the agreement test

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php`
- Create: `tests/Integration/BattleGameVisibilityAgreementTest.php`

```php
public function visibleWhere(array $viewer, string $alias = 'g', bool $includeInactive = false, ?string $ownerSql = null): string;
```

`$alias` must match `/^[a-z][a-z0-9_]{0,15}$/` (else throw `InvalidArgumentException`). Build (with `a` = alias,
ints cast, empty lists omitted, each branch only when its precondition holds):

```
(
  ( a.status = 'active' AND (
        {ownerSql ?? "a.owner_mundane_id = {uid}"}                          -- only when uid > 0
     OR a.share_slug = '{esc(via_slug)}'                                    -- only when via_slug matches /^[a-z0-9]{16}$/
     OR a.visibility = 'public'
     OR (a.visibility = 'kingdom' AND a.scope_kingdom_id IN ({kingdom_match_ids}))            -- uid > 0
     OR (a.visibility IN ('park','kingdom') AND a.scope_park_id > 0 AND a.scope_park_id = {park_id})  -- uid > 0 and park_id > 0
     OR (a.visibility = 'park' AND (a.scope_park_id IN ({officer_park_ids}) OR a.scope_kingdom_id IN ({officer_kingdom_ids})))
     OR (a.visibility = 'kingdom' AND a.scope_kingdom_id IN ({officer_kingdom_ids}))
  ))
  OR ( a.status <> 'active' AND 1 = 1 )                                     -- only when includeInactive and is_admin
)
```

With every branch empty the inner part is `0 = 1`. Note rule 1 of `canViewRow` says an inactive row is visible
to an admin even when also the owner; the SQL above matches that only with `includeInactive`. Library lists
always pass `includeInactive = false`, so a deleted row never appears even for its owner — the same as
`canView` would say false for a deleted row to a non-admin owner.

- [ ] **Step 1: The agreement test.** Fixture: the Task 2 org setup; 14 games covering every visibility ×
  (scope park A / scope park B / scope kingdom K only / scope kingdom P only) × statuses `active`, `deleted`,
  `removed`, plus one with a slug. Viewers: every player from Task 2 plus uid 0, plus each with the slug, plus
  admin. For each viewer: `$sqlIds = SELECT g.battlegame_id FROM ork_battlegame g WHERE g.battlegame_id IN (<fixture ids>) AND <visibleWhere(viewer, 'g', true)>`;
  `$phpIds = ids where BattleGame::canView(getRow(id), viewer)`. Assert equal (sorted). Repeat with
  `includeInactive = false` against `canView` restricted to active rows. Run the query through the fixture's PDO
  (the string is plain SQL).
- [ ] **Step 2: Test the alias guard** (`visibleWhere($v, 'g; DROP')` throws).
- [ ] **Step 3–4:** implement, run → pass.
- [ ] **Step 5: Commit** `Battle games: SQL visibility rule with agreement test`.

---

## Task 4: `BattleGameSuggest` (pure ranking for N players)

**Files:**
- Create: `system/lib/ork3/class.BattleGameSuggest.php`
- Create: `tests/Unit/BattleGameSuggestTest.php`
- Modify: `system/lib/ork3/class.BattleGameCatalog.php` (append `'suggest_stretch_pct' => 15, 'suggest_stretch_min' => 2` to `LIMITS` if not yet present; they are listed in README §7)

```php
final class BattleGameSuggest
{
    /** 'great'|'fits'|'stretch'|'hidden'|'unknown' for headcount $n. */
    public static function tier(array $g, int $n): string;
    /** ['ok' => bool, 'penalty' => int, 'note' => ?string] */
    public static function teamArithmetic(array $g, int $n): array;
    /** max(LIMITS suggest_stretch_min, (int) ceil(suggest_stretch_pct / 100 * $bound)) */
    public static function stretchMargin(int $bound): int;
    /** $ctx: ['reeves_in_count' => bool, 'minutes' => ?int]. Returns ['great'=>[], 'fits'=>[], 'stretch'=>[], 'unknown_count'=>int];
     *  each row = the input row + ['tier', 'score' => int, 'why' => string[], 'note' => ?string]. */
    public static function rank(array $games, int $n, array $ctx = []): array;
}
```

Input rows carry: `total_min, total_max, players_ideal_min, players_ideal_max, count_basis, team_structure,
team_count_min, team_count_max, team_size_fixed, uneven_ok, reeves_min, duration_min, setup_minutes, title`,
`roles: [{count_mode, count_value, filled_by}]`. Implement the tier, team-arithmetic, reeves and time rules
**exactly as written in `2026-12-14-battle-game-library-phase-8-suggestions.md` §"Ranking"** (tier rules;
"Team arithmetic"; "Reeves"; "Time"), and **not** the recency and park-boost rules (phase 8 adds those). The
ideal range for `per_team` games is converted like the totals (`ideal × team counts`, using
`BattleGameCatalog::deriveTotals` with `players_min/max` replaced by the ideal values); for `per_role` the ideal
is ignored. Score: 100 great, 60 fits, 20 stretch, plus penalties; within a tier sort by score desc, then title
(`strcasecmp`). `hidden` rows are dropped; `unknown` rows are counted in `unknown_count` and dropped.

- [ ] **Step 1: Failing tests** (spec §15 "Suggestions" unit list, pure part): 6 players never returns a
  20-minimum game; a 7-minimum game at 6 is a labelled stretch ("A stretch at 6: needs 7+"); ideal range wins
  great; middle-half rule without an ideal; per-team arithmetic with 2..2 teams and `players_min` 4 at n = 7
  (`fits`, penalty −5, "Odd number: one side will be short."), the same with `uneven_ok = 1` (no penalty);
  `team_size_fixed = 3` at n = 10 ("teams of 3: 1 players over"); a reeve-filled role not counted; a per-team
  Captain role (count 1 × 2 teams) subtracted; `reeves_in_count` moves a game from fits to stretch; `minutes`
  too short moves to stretch with "Takes about X min; you have Y"; `stretchMargin(10) = 2`, `(20) = 3`; both
  bounds null → `unknown`.
- [ ] **Step 2–4:** run, implement, run.
- [ ] **Step 5: Commit** `Battle games: pure ranking for N players`.

---

## Task 5: `search`, `tagSuggest`, cards

**Files:**
- Modify: `system/lib/ork3/class.BattleGame.php`
- Create: `tests/Integration/BattleGameSearchTest.php`

```php
/** $filters raw or clean (normalizeFilters is applied again; idempotent). Returns Status, Rows (cards), Total, UnsetCount (int|null), Page, PerPage. */
public function search(array $viewer, array $filters, int $offset = 0, int $limit = 25): array;
public function tagSuggest(array $viewer, string $prefix): array;            // Status, Tags [{tag, count}]
/** Seam (README §5.12): returns $rows unchanged until phase 6. */
public function decorateCards(array $rows): array;
private function searchWhere(array $viewer, array $f, bool $includeUnset): string;
```

`search` ignores `$offset`/`$limit` when `$filters['page']`/`['per_page']` are given (the controller passes
`page`; other callers pass offset/limit). Build `WHERE` from `g.status = 'active' AND visibleWhere($viewer)`
plus:

| filter | SQL (alias `g`) |
|---|---|
| `scope=mine` | `g.owner_mundane_id = uid` (uid 0 → `0 = 1`) |
| `scope=park` | `g.scope_park_id = {scope_park_id ?: viewer.park_id} AND g.visibility <> 'private'` (no park → `0 = 1`) |
| `scope=kingdom` | `g.scope_kingdom_id IN ({scope_kingdom_id ?: kingdom_match_ids}) AND g.visibility <> 'private'` |
| `scope=public` | `g.visibility = 'public'` |
| `q` | `fulltextQuery` non-null → `MATCH(g.title, g.aliases, g.summary) AGAINST ('<esc>' IN BOOLEAN MODE)`; null and `q` non-empty → `g.title LIKE '<esc(addcslashes(q,'%_\\'))>%'` |
| `purpose[]` | `EXISTS (SELECT 1 FROM ork_battlegame_purpose p WHERE p.battlegame_id = g.battlegame_id AND p.purpose IN (…))` |
| `tag[]` | one `EXISTS … t.tag = '…'` per tag (all of) |
| `players` N | `(g.total_min IS NULL OR g.total_min <= N) AND (g.total_max IS NULL OR g.total_max >= N) AND NOT (g.total_min IS NULL AND g.total_max IS NULL)` unless `include_unset` (then the last clause is dropped) |
| single enums | `g.<col> = '<key>'` |
| `mode[]` | `EXISTS … ork_battlegame_mode m … m.mode IN (…)` |
| `mode_group[]` | same, with the union of the groups' modes |
| `no_archery` | `g.projectiles IN ('none','allowed')` |
| `nothing_thrown` | `g.projectiles IN ('none','allowed') AND g.spell_balls IN ('none','allowed')` |
| `no_siege` | `g.siege IN ('none','allowed')` |
| `no_casters` | `g.magic IN ('none','allowed')` |
| `wants_archery` | `g.projectiles IN ('required','allowed')` |
| `nothing_staked` | `g.anchored_props = 0` |
| `youth` | `g.audience IN ('all_ages','youth')` |
| `newcomer` | `g.audience IN ('all_ages','newcomer','teaching')` |
| `complexity_max`, `intensity_max` | `g.<col> IS NOT NULL AND g.<col> <= N` |
| `reeves` | `(g.reeves_min IS NULL OR g.reeves_min <= N)` (README D12) |
| `max_minutes` | `g.duration_min IS NOT NULL AND g.duration_min <= N` |
| `credit` | `EXISTS … ork_battlegame_credit c … c.person_name LIKE '%<escaped>%'` |
| `credit_id` | `EXISTS … c.mundane_id = N` |
| `objective[]` | `EXISTS … ork_battlegame_objective o … o.type IN (…)` |
| `class_id` (+ `class_rule`) | `EXISTS … ork_battlegame_restriction r … r.kind = 'class' AND r.class_id = N [AND r.rule = '…']` |

**"Include games that don't say"**: for each of the eight suitability switches (`no_archery` … `newcomer`),
with `include_unset` the predicate becomes `(<predicate> OR g.<col> = 'unset')` (for `nothing_staked`:
`OR g.anchored_props IS NULL`; for `youth`/`newcomer`: `OR g.audience = 'unset'`; for `nothing_thrown` each
column independently). When at least one switch is on and `include_unset` is false, `UnsetCount` =
`COUNT(*)` with `includeUnset = true` minus `Total`; otherwise `UnsetCount` = null.

Order: `recent` → `g.updated_at DESC, g.battlegame_id DESC`; `title` → `g.title ASC, g.battlegame_id ASC`;
`fit` → select up to `LIMITS['suggest_candidates']` rows ordered by recent, load roles for them in one query,
`BattleGameSuggest::rank($rows, players, [])`, concatenate `great` then `fits`, then slice the page in PHP;
`Total` is still the SQL count. Rows → `cards()` (phase 1) → `decorateCards()`. Each card gains `tier`,
`why`, `note` when sorted by fit.

`tagSuggest`: `normalizeTag($prefix)`; empty → `[]`; `SELECT t.tag, COUNT(*) AS n FROM ork_battlegame_tag t
JOIN ork_battlegame g ON g.battlegame_id = t.battlegame_id WHERE g.status = 'active' AND <visibleWhere> AND
t.tag LIKE '<prefix>%' GROUP BY t.tag ORDER BY n DESC, t.tag ASC LIMIT {tag_suggest}`.

- [ ] **Step 1: Failing tests** (`BattleGameSearchTest`, Task 2/3 fixture plus about 20 games with varied
  fields): for each fixture viewer, `search([], scope all)` ids = the agreement test's visible set (active only)
  and `Total` matches; each filter row above returns exactly the expected ids (one test per row, data provider);
  `include_unset` adds the unset rows and `UnsetCount` equals the number added; `q = 'bell'` finds "Ring the
  Bell"; `q = 'Ring the Bell'` finds it; `q = 'zz'` uses the LIKE fallback; a `q` of `'%'` matches nothing
  special (escaped); `sort=fit&players=8` puts the ideal-range game first; pagination (`per_page = 2`, page 2);
  `tagSuggest('fl')` returns only tags of visible games with counts; a private game's tag is not suggested to
  others.
- [ ] **Step 2–4:** run, implement, run.
- [ ] **Step 5: Commit** `Battle games: library search, filters and tag suggestions`.

---

## Task 6: JSON actions and model delegates

**Files:**
- Modify: `orkui/model/model.BattleGame.php`, `orkui/controller/controller.BattleGameAjax.php`
- Modify: `tests/Unit/BattleGamePureTest.php` (pinned list), `tests/Integration/BattleGameAjaxTest.php`

Model delegates: `set_visibility`, `set_share_link`, `get_by_slug`, `search`, `tag_suggest`, `scope_label`.

Actions:

| action | login | CSRF | request | success |
|---|---|---|---|---|
| `get` | no | no | `id` **or** `slug` (slug → `get_by_slug` → id, then `get(id, uid, slug)`) | `{status:0, game}`; `game.share_url` = `HTTP_UI … 'BattleGame/s/' . slug` only when `can_edit` (use the same base the templates use for absolute links; check `Survey` for how it builds `share_url` and copy it) |
| `search` | no | no | filters (README names), `page`, `per_page` | `{status:0, total, page, per_page, unset_count, rows}` |
| `tags` | no | no | `prefix` | `{status:0, tags}` |
| `set_visibility` | yes | yes | `id, visibility` | `{status:0, visibility, scope_label}`; problems → `{status:1, error, problems}` |
| `share_link` | yes | yes | `id, mode` | `{status:0, share_url\|null}` |

`CSRF_EXEMPT = ['get', 'preview_md', 'search', 'tags']`; update the pinned test in the same commit.

- [ ] **Step 1:** Update the pinned test (fails). **Step 2:** implement. **Step 3:** run unit + Ajax integration.
- [ ] **Step 4: Commit** `Battle games: search, tags, visibility and link endpoints`.

---

## Task 7: Library page, share page, share panel

**Files:**
- Modify: `orkui/controller/controller.BattleGame.php`, `BattleGame_index.tpl`, `BattleGame_game.tpl`,
  `style/battlegame.css`, `script/battlegame-view.js`, `script/battlegame-core.js`
- Create: `orkui/template/default/script/battlegame-index.js`, `tests/js/bgl-core.filters.test.js`

**Controller:**
- `index($action)`: filters = `normalizeFilters($_GET)` (README D15); tabs **All** (default), **My park**
  (signed in with a home park), **My kingdom** (signed in with a home kingdom), **Mine** (signed in) → `scope`.
  `data['Result'] = search(viewer, filters)`, `data['Filters']`, `data['Tabs']`. `no_index` when any filter
  other than `page` is set, or `scope` ≠ `all`. Signed out: All only (public, plus nothing else, by the rule).
- `s($slug)`: `get_by_slug`; not a valid slug or no row → `data['Error']` 'Battle game not found.'; else the
  same as `game()` with the slug passed to `get`, `$this->template = 'BattleGame_game.tpl'`, `no_index = true`,
  and the page's own links (Edit, etc.) still governed by `can_edit`.
- `game($id)`: `no_index = true` unless the game is `public` and `active` and `via_slug` is false (README §5.8).

**Index template:** tabs (`<nav class="bgl-tabs">`); a GET `<form class="bgl-filters" method="get" action="index.php">`
with a hidden `Route=BattleGame/index`, `scope`, search box `q`, "I have [N] players" (`players`), sort select
(Recent, Title, Best fit for N), "My constraints" `<details>` group with the eight switches as checkboxes and a
note "Games that don't say are left out.", "More filters" `<details>` with purpose, modes and mode groups,
team structure, lives, win metric, battle category, audience, setup effort, complexity/intensity max, reeves,
max minutes, objective types, class + rule (class list from `active_classes()`), credit name, tags; Apply
button; "Clear". Results: count ("23 games"), when `UnsetCount > 0` a link "Include games that don't say
({n})" (same query + `include_unset=1`), card list (tier label and `why` chips when sorted by fit), empty state
"No battle games match. Try fewer filters." and pagination. All echoes through `$h`; every option list from
the catalogue.

**`battlegame-index.js`**: submits the filter form 400 ms after typing stops in `q` and on change of any
control (progressive enhancement: the form works without it); remembers the "My constraints" switches in
`localStorage['bgl-constraints']` (JSON of switch names) and, when the page loads with **no** constraint
params in the URL and a stored set exists, shows "Use my constraints" (a button that applies them) rather than
applying silently; tag box autocompletes from `BattleGameAjax/tags`. Pure helpers in `battlegame-core.js`:
`filtersToQuery(obj)` (stable order, drops empties), `constraintsFromQuery(search)`,
`storedConstraints(storage)` / `storeConstraints(storage, list)` (try/catch around storage).

**Share panel** (game page, owner only, `can_edit`): "Who can see this game" radio group (Only me / My park
(park name) / My kingdom (kingdom name) / Everyone), Save → `set_visibility`; on `problems` show a list where
each item links to `BattleGame/edit/{id}#<section of the field>` (map field → section from
`FORM_SECTIONS`); profanity → show the server's message. "Share by link" switch → `share_link on/off`; when on
shows the URL in a read-only input with a Copy button (`navigator.clipboard.writeText`, fallback select) and
"Make a new link" (→ `regenerate` after `orkConfirm({title:'Make a new link?', body:'The old link will stop
working.', confirmLabel:'Make new link'})`). When `hold` is present (phase 4) the panel is disabled with the
hold text. Visitors via slug see a small "You're viewing this by a shared link" note.

**Edit form**: tags input now autocompletes (`tags` action).

- [ ] **Step 1:** JS tests for the three helpers (`bgl-core.filters.test.js`): round trip
  `filtersToQuery(constraintsFromQuery(q))`; storage failures return `[]`; unknown switch names dropped.
- [ ] **Step 2:** Implement page, templates, scripts. `php -l`, `node --check`.
- [ ] **Step 3:** The scratchpad render check from phase 1 Task 6 Step 2, for `index` (signed out and in) and
  `s/{slug}`.
- [ ] **Step 4: Commit** `Battle games: library tabs and filters, share page, share panel`.

---

## Task 8: Guide, e2e, release notes, wrap-up

**Files:**
- Create: `docs/battle-game-library-guide.md`
- Modify: `tests/e2e/battle-game-library.spec.ts`

- [ ] **Step 1: Guide** (plain, for players and officers, ≤ 2 pages): what the library is; writing a game
  (draft = any save; what sharing needs); who sees what (the four levels and links, in a table); filters and
  "games that don't say"; "For N players"; limits; what officers can do (phase 4: unshare) — mark it "coming".
  End with a section **"Proposed What's New entry (for the maintainer)"** containing a 3-line entry in the
  style of `orkui/whats_new_content.php` (read it) — do **not** edit that file (README D14).
- [ ] **Step 2: e2e additions** (spec §15 list): signed out, the library shows only public games (create one
  public and one park game first as `Dex_FF`); share refused until required items exist (problems listed);
  `loulee` (same park as `Dex_FF`, Felfrost) sees the park-shared game, `Carter_EtH` does not; `Emily_BH` sees
  a kingdom-shared game (Nine Blades); a link opens signed out and shows the "shared link" note; "Include games
  that don't say (N)" appears with the no-archery switch on; 390 px viewport on the library page. Clean up.
- [ ] **Step 3:** Full checks (README §9). **Step 4: Commit** `Battle games: guide, release notes proposal, browser spec`.
- [ ] **Step 5: Push** `git push origin feature/battle-game-library`.

## Acceptance criteria

1. Sharing above private needs the README §6 items, names what is missing, and runs the profanity check.
2. The scope snapshot survives the owner moving park. (`BattleGameShareTest`.)
3. Park, kingdom (with principalities both ways), officers, links and signed-out access behave as README §5.7.
4. `visibleWhere` ≡ `canView` for every fixture viewer and row. (Agreement test.)
5. Every filter of §6.5 and §12.4 works, including "include games that don't say" with its count.
6. "For N players" ranks great before fits, never lists a game outside its range.
7. Link on / off / regenerate work and are logged; a held game cannot be re-shared or linked.
8. Library page works without JS; with JS it debounces and offers remembered constraints.
9. `noindex` everywhere except the library index and public games opened by id.
10. Unit, integration (phase files), JS tests pass; e2e written; guide written; What's New text proposed.

## Risks

- **FULLTEXT quirks**: InnoDB stopwords and `innodb_ft_min_token_size` differ by server config; the sanitizer
  assumes the defaults (verified locally). On the docker stack run the `q` tests once.
- **`IN ()` with an empty list** is a SQL error: every list branch must be omitted when empty (tests cover a
  viewer with no officer roles and no kingdom).
- **Sort `fit` cost**: bounded by `suggest_candidates` (500) rows.
- **ORM state** after `HasAuthority` in `viewer()`: helpers `Clear()` first.

## Spec deviations in this phase

README D6/D7 (holds block sharing, prepared for phase 4), D12, D13, D14, D15, D17, D18. Also: changing
visibility does not touch `updated_at` (it is not a content change, so "Recent" ordering reflects edits).
