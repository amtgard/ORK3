# Event Mode — Build Plan

Date: 2026-12-18 · Status: ready for implementers · Base: `65e45f6`
Reads with: [`ARCHITECTURE.md`](ARCHITECTURE.md) (why) and [`DESIGN.md`](DESIGN.md)
(what it looks like; §0 there lists the deliberate changes to the architecture —
PascalCase payload, `#today` tab, `LastDate` in roster, `ork_markdown_safe`, etc.).

No new tables, no columns, no migrations. No `orkui/whats_new_content.php` change (D9).

---

## 0. How to use this plan

- Tasks are ordered. A task lists **Owns** (files only it may create or edit),
  **Reads** (files it may read but must not edit), **Depends on**, the work, tests and
  acceptance criteria.
- Two tasks in the same wave never own the same file. If you find you need to edit a
  file you do not own, stop and leave a note in your hand-off instead.
- Conventions (all verified at base):
  - Domain classes `system/lib/ork3/class.X.php` extend `Ork3`, no-arg constructor,
    SQL by string with `(int)` casts and PHP-computed date literals (never `CURDATE()`/
    `NOW()`), `$this->db->Clear()` before every `DataSet()` (lint:
    `tests/Unit/DataSetClearLintTest.php`). Table prefix via `DB_PREFIX`.
  - Controllers: actions take `$p = null`; JSON endpoints set
    `header('Content-Type: application/json')`, `echo json_encode(...)`, `exit;`
    (see `controller.DuesAjax.php`). `UIR` links add query params with `&`, never `?`.
  - A controller auto-loads only the model with **its own** name
    (`load_model($this->controller_class())`). `Controller_EventModeAjax` must call
    `$this->load_model('EventMode')` itself.
  - Templates in `orkui/template/revised-frontend/`, selected with
    `$this->template = '../revised-frontend/X.tpl'`; assets versioned
    `?v=<?= filemtime(...) ?>`.
  - Tests: `vendor/bin/phpunit --testsuite unit|integration`; integration tests call
    `ork3_test_db_available()` in `setUp` and `markTestSkipped` without a DB; fixtures in
    `tests/Support/`. JS: `npm run test:js` (`node --test`, files `tests/js/*.test.js`,
    `require` the UMD file directly). In unit tests Memcached is a stub that always
    misses (`tests/bootstrap.php`), so cache hits can't be observed there.
- Commit per task. Message prefix `Event Mode: `.

---

## 1. Waves and file ownership

```
Wave 0  T0 contract fixture ───────────────────────────────┐
Wave 1  T1 domain   │  T2 shell + CSS   │  T3 evm-core.js  │  (parallel)
Wave 2  T4 page (needs T1) │ T5 evm-app.js (needs T3) │ T6 prompt (needs T1)   (parallel)
Wave 3  T7 snapshot/dismiss (needs T4,T6) │ T8 entry points (needs T1,T6)       (parallel)
Wave 4  T9 e2e + visual check (needs all) │ T10 weather, optional (needs T4,T5)  (parallel)
```

| File | Owner |
|---|---|
| `tests/js/fixtures/evm-payload.json` | T0 |
| `system/lib/ork3/class.EventMode.php` | T1 |
| `system/lib/ork3/common.php` (add `ork_markdown_safe` only) | T1 |
| `tests/Support/EventPlanningFixture.php` (add methods only) | T1 |
| `tests/Unit/EventModeRunningTest.php`, `EventModePickPromptTest.php`, `EventModePromptMemoTest.php`, `EventModeMarkdownTest.php` | T1 |
| `tests/Integration/EventModeActiveOccurrencesTest.php`, `EventModeRosterTest.php`, `EventModeViewerStatusTest.php` | T1 |
| `orkui/template/default/eventmode.theme` | T2 |
| `orkui/template/revised-frontend/style/event-mode.css` | T2 |
| `tests/Unit/EventModeThemeTest.php` | T2 |
| `orkui/template/revised-frontend/script/event-mode/evm-core.js` | T3 |
| `tests/js/evm-core.*.test.js` | T3 |
| `orkui/model/model.EventMode.php` | T4 (T10 appends one method after T4 merges) |
| `orkui/controller/controller.EventMode.php` | T4 |
| `orkui/template/revised-frontend/EventMode_index.tpl` | T4 (T10 adds one block after T4 merges) |
| `tests/Integration/EventModePayloadTest.php`, `tests/Unit/EventModeRouteTest.php` | T4 |
| `orkui/template/revised-frontend/script/event-mode/evm-app.js` | T5 (T10 adds a renderer after T5 merges) |
| `tests/js/evm-app.dom.test.js` | T5 |
| `system/lib/system/class.Controller.php` | T6 |
| `orkui/template/revised-frontend/_event_mode_prompt.tpl` | T6 |
| `orkui/template/default/default.theme` | T6 |
| `orkui/controller/controller.EventRsvpAjax.php` | T6 |
| `tests/Unit/EventModePromptPartialTest.php` | T6 |
| `orkui/controller/controller.EventModeAjax.php` | T7 |
| `tests/Unit/EventModeAjaxRouteTest.php`, `tests/Integration/EventModeSnapshotTest.php` | T7 |
| `orkui/controller/controller.Event.php` (add `mode()` only) | T8 |
| `orkui/template/revised-frontend/Eventnew_index.tpl` (button only) | T8 |
| `orkui/controller/controller.SignIn.php` | T8 |
| `tests/Unit/EventModeEntryPointsTest.php` | T8 |
| `tests/e2e/event-mode.spec.ts`, `package.json` (add one script) | T9 |

---

## 2. The contract

### 2.1 Payload

The inline `<script type="application/json" id="evm-data">` and the full snapshot
response carry exactly this shape. PascalCase (DESIGN §0 C1). Times are naive venue-local
`Y-m-d H:i` strings. Every key is always present; absent values are `""`, `null`, `0`
or `[]` as shown.

```json
{
  "Rev": "3f2c9a1e0b7d4c55",
  "Event": {
    "EventId": 812, "DetailId": 1934,
    "Name": "Crystal Groves Midreign",
    "EventType": "Coronation",
    "Status": "published",
    "Start": "2026-12-18 09:00", "End": "2026-12-20 16:00",
    "Price": 25.0,
    "DescriptionHtml": "<p>Welcome to Midreign…</p>",
    "HeraldryUrl": "https://ork.amtgard.com/assets/heraldry/event/00812.png?v=1734000000",
    "BannerUrl": "", "BannerOffsetX": 50, "BannerOffsetY": 50,
    "Url": "https://example.org/midreign", "UrlName": "Event website",
    "Kingdom": { "Id": 3, "Name": "Crystal Groves" },
    "Park": { "Id": 41, "Name": "Mystic Valley" },
    "DetailUrl": "https://ork.amtgard.com/orkui/index.php?Route=Event/detail/812/1934",
    "ModeUrl": "https://ork.amtgard.com/orkui/index.php?Route=EventMode/index/812/1934"
  },
  "Venue": {
    "AtParkName": "Mystic Valley",
    "Address": "123 Forest Rd", "City": "Springfield", "Province": "IL",
    "PostalCode": "62701", "Country": "US",
    "MapLink": "https://maps.google.com/maps?q=@39.78,-89.65",
    "MapUrl": "", "MapUrlName": ""
  },
  "Schedule": [
    {
      "EventScheduleId": 501, "Title": "Saturday Feast",
      "StartTime": "2026-12-19 18:00", "EndTime": "2026-12-19 20:00",
      "Location": "Great Hall", "Description": "Bring your own feast gear.",
      "Category": "Feast and Food", "SecondaryCategory": "",
      "Menu": "Roast boar\nBread", "Cost": 10.0,
      "Dietary": "Vegetarian plates on request", "Allergens": "Gluten, dairy",
      "Leads": [ { "MundaneId": 77, "Persona": "Cook Mary" } ]
    }
  ],
  "Categories": {
    "Feast and Food": { "Icon": "fa-utensils", "Color": "#e65100", "Bg": "#fff3e0",
                        "ColorDark": "#ffb74d", "BgDark": "#3a2410", "Bold": "#bf4d00" }
  },
  "Staff": [ { "MundaneId": 77, "Persona": "Cook Mary", "RoleName": "Feastocrat",
               "LeadCategories": ["Feast and Food"] } ],
  "Fees": [ { "AdmissionType": "Adult", "Cost": 25.0 } ],
  "Links": [ { "Title": "Event rules", "Url": "https://example.org/rules", "Icon": "fa-scroll" } ],
  "Counts": { "Going": 210, "Interested": 40, "Here": 142 },
  "Roster": [
    { "MundaneId": 9001, "Persona": "Aldric the Red", "ParkAbbr": "MV",
      "ParkName": "Mystic Valley", "KingdomAbbr": "CG", "ClassName": "Bard",
      "LastDate": "2026-12-19", "Online": false, "IsStaff": false }
  ],
  "Weather": null,
  "Me": {
    "MundaneId": 9001, "Persona": "Aldric the Red",
    "ParkAbbr": "MV", "KingdomAbbr": "CG",
    "Rsvp": "going",
    "SignedIn": true, "SignedInDates": ["2026-12-18", "2026-12-19"],
    "ClassName": "Bard", "Waivered": true,
    "IsStaff": false, "StaffRole": "", "CanManage": false,
    "Dietary": { "IsAnonymous": true, "NoRestrictions": false,
                 "Labels": ["Vegetarian", "Peanuts (severe)"] }
  },
  "Others": [ { "EventId": 815, "DetailId": 1940, "Name": "Mystic Valley Feast Day",
                "Start": "2026-12-19 12:00", "End": "2026-12-19 20:00", "Reason": "rsvp" } ]
}
```

Rules:

- **Shared part** = every key except `Me` and `Others`. `Rev` = first 16 hex chars of
  `sha1(json_encode($shared))` computed *before* `Rev` is added.
- `Me.SignedInToday` is **not** sent: the client compares `SignedInDates` against the
  device board day (DESIGN §0 C3). Same for "here today" (`Roster[].LastDate`).
- `Roster` row key set is **exactly**
  `MundaneId, Persona, ParkAbbr, ParkName, KingdomAbbr, ClassName, LastDate, Online, IsStaff`.
- `Staff` row key set is **exactly** `MundaneId, Persona, RoleName, LeadCategories`.
- `Schedule[].Leads[]` key set is **exactly** `MundaneId, Persona`.
- `Schedule` excludes `Modified`. Category map keys: `Icon, Color, Bg, ColorDark, BgDark, Bold`.
- `Links[].Url`, `Event.Url`, `Venue.MapUrl`: emitted only if they match
  `~^https?://~i`, else `""` (and the link row is dropped).
- `Me.Dietary.Labels` order: diets (`Vegetarian, Vegan, Halal, Kosher, Keto, Paleo`),
  then restrictions (`No dairy, No eggs, No fish, No honey, No poultry, No beef,
  No pork, No shellfish`), then allergens as `"{Name} (mild|severe)"` (1 = mild,
  2 = severe; names as on the profile: Milk, Eggs, Fish, Shellfish, Tree nuts, Peanuts,
  Wheat, Soy, Sesame, Garlic, Gluten, Onion, Mushroom, Corn, Coconut, Cocoa,
  Nightshades).
- `Weather` is `null` unless T10 ships.

### 2.2 Snapshot response (`GET EventModeAjax/snapshot/{event}/{detail}&rev={Rev}`)

```json
{ "status": 0, "Full": false, "Rev": "3f2c…", "Counts": {…}, "Me": {…}, "Others": […] }
{ "status": 0, "Full": true,  "Rev": "9ab0…", "Payload": { …full §2.1… } }
{ "status": 5, "error": "Not logged in" }
{ "status": 1, "error": "Invalid parameters" }
{ "status": 3, "error": "Not available" }        // draft refused / unknown occurrence
```

### 2.3 Prompt data (`$this->data['EventModePrompt']`)

`null` or:

```php
['EventId' => 812, 'DetailId' => 1934, 'Name' => 'Crystal Groves Midreign',
 'Reason' => 'signed_in'|'rsvp', 'RsvpStatus' => 'going'|'interested'|'',
 'Start' => '2026-12-18 09:00', 'End' => '2026-12-20 16:00',
 'Visible' => true, 'Key' => '1934:2026-12-18', 'More' => 0]
```

### 2.4 Session keys and constants (defined in `class.EventMode.php`, T1)

```php
public const PROMPT_CACHE_KEY     = 'event_mode_prompt_cache';
public const PROMPT_TTL           = 120;   // seconds
public const PROMPT_DISMISSED_KEY = 'event_mode_prompt_dismissed'; // list<string>, max 20
public const PROMPT_DISMISSED_MAX = 20;
public const SHARED_CACHE_TTL     = 30;    // seconds, Ghettocache
public const BOARD_DAY_START_MIN  = 300;   // 5:00am tail, matches evb-core BOARD_DAY_START
```

### 2.5 Browser storage keys

`localStorage['evm:snap:{DetailId}']` = `{"at": <ms epoch>, "payload": {…}}`;
`localStorage['evm:pins:{DetailId}']` = `[501, 502]`;
`sessionStorage['evm:filters:{DetailId}']` = `{"day":"2026-12-19","cats":["Court"],"pinned":false,"mine":false,"q":""}`.

---

## 3. Tasks

### T0 — Contract fixture (Wave 0, ~15 min)

**Owns:** `tests/js/fixtures/evm-payload.json`.

Write a complete §2.1 payload for a three-day event `2026-11-20 09:00`–`2026-11-22 16:00`
(the dates `tests/js/evb-core.nownext.test.js` uses), with: 14 schedule items covering
every category at least once, one item crossing midnight (`23:00`–`02:00`), one ≥6h
ongoing item, three meals (one with `SecondaryCategory: "Feast and Food"` and a
non-feast primary), one item with two leads including `Me.MundaneId`; 3 staff (one with
empty `RoleName`); 2 fees (one `0`); 2 links; 8 roster rows (persona starting with a
digit, accented "Élise", one `Online: true`, `Me`'s own row, two staff); `Others` with
one entry.

**Acceptance:** `node -e "JSON.parse(require('fs').readFileSync('tests/js/fixtures/evm-payload.json'))"`
succeeds; every key in §2.1 is present.

---

### T1 — Domain class, pure rules, queries (Wave 1)

**Owns:** `system/lib/ork3/class.EventMode.php`; `common.php` (append one function);
`tests/Support/EventPlanningFixture.php` (append methods); the T1 test files in §1.
**Reads:** `class.Event.php`, `class.EventPlanning.php`, `class.Report.php`,
`tests/Support/AttendanceFixture.php`.

```php
class EventMode extends Ork3
{
    // constants from §2.4

    public function __construct() { parent::__construct(); }

    /** First day = DATE(start); last = DATE(end) if end >= start else first; running when
     *  first <= today <= last, or today == last+1 and time < 05:00. $now is 'Y-m-d H:i[:s]'. */
    public static function IsRunning(?string $start, ?string $end, string $now): bool;

    /** 'upcoming' | 'live' | 'ended' by the same day rule. */
    public static function State(?string $start, ?string $end, string $now): string;

    /** Keep running candidates; order signed_in first, then later Start, then higher DetailId.
     *  Returns null or ['Pick' => candidate, 'Others' => list<candidate>]. */
    public static function PickPrompt(array $candidates, string $now): ?array;

    /** Pure memo: returns ['hit' => bool, 'entry' => list<candidate>, 'cache' => array].
     *  Hit when is_array($cache), $cache['uid'] === $uid, isset($cache['list']),
     *  $now - $cache['at'] < PROMPT_TTL. On miss calls $compute() once. */
    public static function MemoPrompt($cache, int $uid, int $now, callable $compute): array;

    /** Prompt array of §2.3 from candidates (null when none), given server now and the
     *  dismissed-key list. Visible = IsRunning(server now) && Key not dismissed.
     *  A candidate not running on the server clock but within the window is returned with
     *  Visible=false (device clock may un-hide). Dismissed → null. */
    public static function BuildPrompt(array $candidates, string $now, array $dismissed): ?array;

    /** '^\d+:\d{4}-\d{2}-\d{2}$' */
    public static function IsValidPromptKey(string $key): bool;

    /** Append $key, de-duplicate, keep the newest PROMPT_DISMISSED_MAX. */
    public static function AddDismissedKey(array $list, string $key): array;

    /** Candidates for the prompt (architecture §6.2 SQL). $request: ['MundaneId'=>int,
     *  'Today'=>'Y-m-d' (optional; default date('Y-m-d'))].
     *  Returns list<['EventId','DetailId','Name','Start','End','SignedIn'=>bool,'Rsvp'=>bool,
     *  'RsvpStatus'=>string]>. Not on the JSON gateway. */
    public function GetActiveOccurrencesForPlayer(array $request): array;

    /** Roster rows (architecture §7 SQL, adds MAX(a.date) AS last_date). Returns raw rows:
     *  list<['MundaneId','Persona','ParkAbbr','ParkName','KingdomAbbr','ClassName',
     *  'LastDate','Online'(bool)]>. Excludes a.mundane_id <= 0. */
    public function GetRoster(array $request): array;   // ['EventCalendarDetailId'=>int]

    /** Viewer's own attendance + profile flags for the occurrence:
     *  ['SignedIn'=>bool,'SignedInDates'=>list<'Y-m-d'>,'ClassName'=>string,
     *   'Waivered'=>bool,'Persona'=>string,'ParkAbbr'=>string,'KingdomAbbr'=>string] */
    public function GetViewerStatus(array $request);   // ['MundaneId','EventCalendarDetailId']

    /** 'published' | other status | null when the event does not exist. One row. */
    public function GetEventStatus(int $eventId): ?string;
}
```

SQL for `GetActiveOccurrencesForPlayer`: the architecture §6.2 query verbatim, plus
`MAX(CASE WHEN src.rsvp = 1 THEN src.rsvp_status ELSE '' END) AS rsvp_status` (add
`'' AS rsvp_status` to the attendance branch and `status AS rsvp_status` to the RSVP
branch; RSVP branch filters `status IN ('going','interested')`). Window:
`:window_start = today-1`, `:window_end = today+1`, `:floor = today-62`, all
`date('Y-m-d', strtotime(...))` literals.

SQL for `GetViewerStatus`:

```sql
SELECT a.date, c.name AS class_name
FROM ork_attendance a LEFT JOIN ork_class c ON c.class_id = a.class_id
WHERE a.mundane_id = {uid} AND a.event_calendardetail_id = {detail}
ORDER BY a.date DESC;

SELECT m.persona, m.waivered, p.abbreviation AS park_abbr, k.abbreviation AS kingdom_abbr
FROM ork_mundane m
LEFT JOIN ork_park p ON p.park_id = m.park_id
LEFT JOIN ork_kingdom k ON k.kingdom_id = m.kingdom_id
WHERE m.mundane_id = {uid} LIMIT 1;
```

`common.php` — append:

```php
/** Organiser markdown to safe HTML: Parsedown safe mode, line breaks on, images
 *  stripped, every <a> gets target="_blank" rel="noopener noreferrer". Same output as
 *  Eventnew_index.tpl's ev_markdown(). */
function ork_markdown_safe(string $text): string
```
(`require_once(DIR_LIB . 'Parsedown.php')` inside the function.)

Fixture — append to `EventPlanningFixture`:

```php
public function insertEventAttendance(int $eventId, int $detailId, int $mundaneId, string $date,
                                      int $classId = 0, int $online = 0): int  // tracks the row
public function setPlayerWaivered(int $mundaneId, bool $waivered): void
public function setDetailStart(int $detailId, string $start): void
```

**Unit tests**

- `EventModeRunningTest` (data provider for `IsRunning` and `State`). T3 mirrors the
  same table in `tests/js/fixtures/evm-running-cases.json` (T3 owns that file); both
  are written from this table so PHP and JS must agree:

  | start | end | now | running | state |
  |---|---|---|---|---|
  | 2026-11-20 09:00 | 2026-11-22 16:00 | 2026-11-19 23:59 | false | upcoming |
  | same | same | 2026-11-20 00:00 | true | live |
  | same | same | 2026-11-21 12:00 | true | live |
  | same | same | 2026-11-22 23:59 | true | live |
  | same | same | 2026-11-23 04:59 | true | live |
  | same | same | 2026-11-23 05:00 | false | ended |
  | 2026-11-20 09:00 | 0000-00-00 00:00 | 2026-11-20 10:00 | true | live |
  | 2026-11-20 09:00 | 0000-00-00 00:00 | 2026-11-21 06:00 | false | ended |
  | 2026-11-20 09:00 | 2025-11-20 16:00 | 2026-11-20 10:00 | true | live |
  | 2026-11-20 09:00 | 2026-11-20 16:00 | 2026-11-21 04:00 | true | live |
  | null | null | 2026-11-20 10:00 | false | ended |

  Note: running starts at 00:00 of the first day (day test), while `nowNext` only
  returns data from 05:00; that is intended (prompt from midnight, now/next from 5am).
- `EventModePickPromptTest`: signed-in beats RSVP even if RSVP starts later; two
  RSVPs → later start first; ties → higher DetailId; non-running dropped; all
  non-running → null; `Others` order.
- `EventModePromptMemoTest`: miss calls compute once; hit inside TTL calls compute 0
  times; at TTL boundary (`now - at == 120`) recomputes; other uid recomputes;
  malformed cache (`'x'`, `[]`, missing `list`) recomputes. `BuildPrompt`: dismissed
  key → null; not running on server clock but in window → `Visible=false`;
  `More` = number of other running candidates; `Key` format; `RsvpStatus` carried.
  `AddDismissedKey`: dedupe, cap 20 keeps newest. `IsValidPromptKey`: accepts
  `1934:2026-12-18`, rejects `x`, `1934:2026-1-8`, `1934:2026-12-18;drop`.
- `EventModeMarkdownTest`: `<script>` escaped; `![x](y)` removed; link gets
  `target="_blank" rel="noopener noreferrer"`; `javascript:` link not an anchor;
  newline → `<br />`.

**Integration tests** (use `EventPlanningFixture`; dates via `date('Y-m-d')` ± n so they
are always relative to the test run):

- `EventModeActiveOccurrencesTest` — the architecture §10 list: RSVP going today →
  candidate with `Rsvp=true, RsvpStatus='going'`; `interested` → candidate; signed in
  (event attendance today) → `SignedIn=true`; signed in + RSVP → one row, both true;
  draft event → none; ended two days ago → none; starts tomorrow → returned (window)
  but `IsRunning` false; park-day attendance (`event_calendardetail_id = 0`) → none;
  another player's rows → none.
- `EventModeRosterTest` — player signed in on 3 days → 1 row, `LastDate` = latest,
  `ClassName` = latest day's class; `Online` true only when all rows online; ordered by
  persona; **exact key set** of a row (§2.1); another occurrence's attendance excluded.
- `EventModeViewerStatusTest` — not signed in → `SignedIn=false`, `[]`; two days →
  dates desc; `Waivered` reflects `ork_mundane.waivered`; park/kingdom abbreviations.

**Acceptance:** all above green; `DataSetClearLintTest`, `JsonServerExposureTest`
unchanged and green; `grep -n "CURDATE\|NOW()" system/lib/ork3/class.EventMode.php`
is empty; class not added to `orkservice/Json/index.php`.

---

### T2 — Shell and stylesheet (Wave 1)

**Owns:** `orkui/template/default/eventmode.theme`,
`orkui/template/revised-frontend/style/event-mode.css`, `tests/Unit/EventModeThemeTest.php`.
**Reads:** `default.theme` (copy policy blocks from it), `tokens.css`, `orkui.css`, DESIGN §3, §5, §14.

`eventmode.theme` structure (PHP template like `default.theme`, variables `$page_title`,
`$og`, `$CONTROLLER_CONTENTS`, `$ViewerDyslexiaFonts` are in scope the same way):

```
<!DOCTYPE html>
<html lang="en">
<head>
  [theme bootstrap script — byte-identical copy of default.theme lines 4–6]
  [GTM head snippet — identical]
  [$ork_env_label block — identical]
  <title>[env prefix]ORK 3: {page_title} — Event Mode</title>
  favicons ×3, manifest, <meta name="robots" content="noindex">,
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">,
  <meta name="theme-color" content="#2d3748">, og tags via ork_og_meta_tags($og)
  tokens.css, orkui.css (versioned), Open Sans link, Font Awesome 7.0.1 link (same SRI),
  Lexend link when $ViewerDyslexiaFonts, event-mode.css (versioned)
  gtag + Cloudflare analytics — identical
</head>
<body class="evm-body<?= dyslexia ? ' ork-dyslexia-font' : '' ?>">
  GTM noscript
  [env banner, if label]  (class evm-env, not fixed)
  <?= $CONTROLLER_CONTENTS ?>
</body></html>
```

Must **not** contain: `wn-dismiss`/What's New modal, `newmenu`, `ork-survey-banner`,
`ork-dues-banner`, `ork-offline-banner`, jQuery.

`event-mode.css`: all rules under `body.evm-body` (or `.evm-prompt` for nothing — the
prompt's CSS lives in T6's partial). Implement every class in DESIGN §14 except
`evm-prompt-*`, the token table of DESIGN §3.1 (light on `body.evm-body`, dark on
`html[data-theme="dark"] body.evm-body`), type scale §3.2, layout §3.5, motion and
`prefers-reduced-motion` §3.6, 44px minimums §13, avatar 12-colour set (white text
≥4.5:1 each; suggested: `#0e7490 #1d4ed8 #6d28d9 #be185d #b91c1c #c2410c #a16207
#15803d #047857 #4338ca #7e22ce #334155`), `.evm-sr` visually-hidden utility,
`[hidden]{display:none!important}` inside the scope. Category colours come from inline
CSS custom properties set by markup (`style="--cat:#e65100;--cat-bg:#fff3e0;--cat-dark:#ffb74d;--cat-bg-dark:#3a2410;--cat-bold:#bf4d00"`);
the CSS reads `var(--cat)` etc., switching to the dark pair under dark mode. No other
inline styles.

Build a static preview for yourself (not committed) from DESIGN wireframes to check
360px, 320px and 768px widths in both themes.

**Tests — `EventModeThemeTest`** (reads the theme as text):
contains the `ork_theme` bootstrap snippet identical to `default.theme`'s (extract both
with the same regex and `assertSame`); `GTM-5HZHGSLT` twice (head + noscript);
`G-PVQCKENY0M`; `cloudflareinsights`; `name="viewport"`; `rel="manifest"`;
`content="noindex"`; `tokens.css`; `orkui.css`; `event-mode.css`; `font-awesome/7.0.1`;
`ork-dyslexia-font`; `Lexend`; `$ork_env_label`; `lang="en"`; `$CONTROLLER_CONTENTS`.
Does not contain `wn-dismiss`, `newmenu`, `ork-survey-banner`, `jquery`.
Also: `event-mode.css` contains `html[data-theme="dark"] body.evm-body`,
`prefers-reduced-motion`, `safe-area-inset-bottom`, and no selector that is not scoped
(every rule block's selector list starts with `body.evm-body`, `html[data-theme="dark"] body.evm-body`
or is inside an `@media`/`@keyframes` — assert with a simple parser over `}`-split blocks).

**Acceptance:** test green; no change to any other file.

---

### T3 — `evm-core.js`, pure logic (Wave 1)

**Owns:** `orkui/template/revised-frontend/script/event-mode/evm-core.js`,
`tests/js/evm-core.*.test.js`, `tests/js/fixtures/evm-running-cases.json`.
**Reads:** `evb-core.js` (dependency, unchanged), `tests/js/fixtures/evm-payload.json`.

UMD like `evb-core.js`; global `EvmCore`; in Node, `require('../event-board/evb-core.js')`
for `EvBoardCore`; in the browser read `root.EvBoardCore`. No DOM. No `Date` built from a
schedule time. `nowNaive(date)` is the only function that reads a `Date` (device wall
clock → `'Y-m-d H:i'`).

```js
EvmCore = {
  nowNaive(d /* Date */) -> 'YYYY-MM-DD HH:MM',
  isRunning(start, end, nowNaive) -> bool,            // twin of EventMode::IsRunning
  eventState(start, end, nowNaive) -> 'upcoming'|'live'|'ended',
  boardToday(nowNaive) -> 'YYYY-MM-DD',               // board day (5am rule)
  dayIndex(start, end, nowNaive) -> {n, of} | null,   // "Day 2 of 3"
  upcomingLabel(start, nowNaive) -> 'TODAY'|'TOMORROW'|'STARTS FRI'|'IN 9 DAYS',
  days(payload) -> ['YYYY-MM-DD', …],                 // EvBoardCore.eventDays
  agendaDay(schedule, day, opts) -> { allDay: [row], groups: [{min, label, rows:[row]}] },
      // row = { item, start:{day,min}, end:{day,min}, span: 'fmtSpan text', ongoing }
      // opts = { cats:[...], mine:bool, meId:int, pinned:bool, pins:[ids] }
  search(schedule, q) -> [row]                        // all days, accent/case-insensitive
  categoriesPresent(schedule, categoryOrder) -> [name]
  meals(schedule) -> [item]                            // Category or SecondaryCategory == 'Feast and Food'
  myDuties(schedule, meId) -> [item]
  pinned(schedule, pinIds) -> [item]
  nextMeal(schedule, nowNaive) -> item|null
  rosterFilter(roster, {q, mode:'all'|'today'|'park'|'staff', today, park:{ParkAbbr,KingdomAbbr}}) -> [row]
  letterOf(persona) -> 'A'..'Z'|'#'
  hereToday(roster, today) -> int
  initials(persona) -> 'AR'
  fold(s) -> string                                    // lowercase + strip diacritics (NFD)
  linkify(text) -> [{t:'text'|'link', v}]              // http(s) only, trailing .,;:!? excluded
  money(cost) -> '$10' | '$10.50' | 'Free' | ''
  buildIcs({prodId, items:[{uid,title,start,end,location,description,url}]}) -> string
  slug(name) -> 'crystal-groves-midreign'
  mergeSnapshot(payload, resp) -> payload               // Full ? resp.Payload : {...payload, Counts, Me, Others}
};
```

`buildIcs` details: CRLF line endings; `BEGIN:VCALENDAR`, `VERSION:2.0`,
`PRODID:-//Amtgard ORK//Event Mode//EN`, `CALSCALE:GREGORIAN`; per item `BEGIN:VEVENT`,
`UID:{uid}`, `DTSTAMP` = the item start in floating form (deterministic for tests),
`DTSTART:YYYYMMDDTHHMMSS` (floating, no `Z`, no `TZID`), `DTEND` (if end missing or ≤
start, start + 60 min), `SUMMARY`, `LOCATION`, `DESCRIPTION`, `URL`; escape `\` `;` `,`
and newline (`\n`); fold lines at 75 octets (UTF-8 aware) with CRLF + space.
UIDs: `evm-{DetailId}@amtgard.com` (event), `evm-{EventScheduleId}@amtgard.com` (item).

**Tests** (each its own file, `tests/js/evm-core.{topic}.test.js`):
`running` (table from T1 in `fixtures/evm-running-cases.json`, also `eventState`);
`agenda` (fixture payload: day grouping, ongoing to allDay, crossing-midnight item on
the previous board day, category filter matching secondary category, mine, pinned,
group labels); `search` (accents: "elise" finds "Élise"-led item; location; lead persona);
`feast` (`meals`, `nextMeal`, `money`); `roster` (`rosterFilter` modes, `letterOf` digit → `#`,
`initials`, `hereToday`); `ics` (floating times, escaping, folding of a 200-char title,
end fallback); `linkify` (trailing punctuation, `javascript:` not linked, `&` kept);
`snapshot` (`mergeSnapshot` Full true/false).

**Acceptance:** `npm run test:js` green including existing tests; `evb-core.js`
untouched; file loads in a browser with only `evb-core.js` before it.

---

### T4 — Page: model, controller, template (Wave 2; needs T1)

**Owns:** `orkui/model/model.EventMode.php`, `orkui/controller/controller.EventMode.php`,
`orkui/template/revised-frontend/EventMode_index.tpl`,
`tests/Integration/EventModePayloadTest.php`, `tests/Unit/EventModeRouteTest.php`.
**Reads:** `controller.Event.php` (`detail()` parsing, MapLink, banner/heraldry logic in
`Eventnew_index.tpl` lines ~70–90), `model.Event.php`, `model.Attendance.php`,
`model.Player.php`, `class.EventPlanning.php`, DESIGN §5–§10, §12.6–12.8, §14.

```php
class Model_EventMode extends Model
{
    /** ['Result' => 'ok'|'refused'|'not_found', 'Payload' => ?array (§2.1)] */
    public function get_payload(int $eventId, int $detailId, int $uid, string $token): array;

    /** Shared part with Rev, or ['Result'=>'refused'|'not_found']. Ghettocache
     *  ('EventMode.shared', key([$eventId, $detailId]), EventMode::SHARED_CACHE_TTL) for
     *  published events only. On a hit, GetEventStatus($eventId) must still be
     *  'published', else drop the hit and rebuild through the gate (DESIGN §0 C7). */
    public function get_shared(int $eventId, int $detailId, string $token): array;

    /** ['Me' => …, 'Others' => …]; uncached. $shared supplies Staff for IsStaff/StaffRole. */
    public function get_personal(int $eventId, int $detailId, int $uid, string $token, array $shared): array;

    /** Prompt candidates for the base controller (T6). Wraps GetActiveOccurrencesForPlayer. */
    public function prompt_candidates(int $uid): array;
}
```

`get_shared` sources: `Model_Event::get_occurrence_page_data($e, $d, 0, $atPark, 0, false, $token)`
(null → decide refused vs not_found with `GetEventStatus`: null → not_found, non-published
→ refused); `Model_Attendance::get_eventdetail_info($d)` for dates/venue/description
(`rawurldecode` the Description before `ork_markdown_safe`);
`Model_Attendance::get_event_info($e, true)` for name, kingdom, park, heraldry and banner
flags; `Model_Event::get_rsvp_count($d)`; `EventMode::GetRoster`;
`EventPlanning::ScheduleCategories()` (only categories present). Map link: same logic as
`Controller_Event::detail` (copy into a private method `map_link(?string $locationJson)`
with a comment pointing at the original). `IsStaff` on roster rows = `MundaneId` in
`StaffList`. Whitelist every row with an explicit key list (never `array_merge` a DB row).

`get_personal`: `EventMode::GetViewerStatus`, `Model_Event::get_rsvp($d, $uid)`,
`StaffCaps` from `get_occurrence_page_data` (call again with the viewer's id and token —
it is the documented source for caps; acceptable second call) → `CanManage`;
`Model_Player::get_dietary_preferences($uid)` → `Dietary` labels per §2.1;
`Others` = `prompt_candidates($uid)` minus this detail, running only (`EventMode::IsRunning`).

```php
class Controller_EventMode extends Controller
{
    public function index($p = null);
}
```

`index` steps: architecture §8.1 exactly. Parse with
`preg_replace('/[^0-9]/', '', …)` per segment. `require_login('EventMode/index/'.$e.'/'.$d, fn)`
with the preview of DESIGN §12.7 **before** setting `theme_template`. Bad/missing detail →
`get_default_occurrence_id`, redirect canonical. `refused`/`not_found` →
`Location: UIR.'Event/detail/'.$e.'/'.$d` (not_found with no event → `UIR`). Then
`$this->settings->theme_template = 'eventmode'`,
`$this->template = '../revised-frontend/EventMode_index.tpl'`, `$this->data['no_index'] = true`,
`$this->data['page_title'] = $name`, `$this->data['page_title_verbatim'] = true`,
`$this->data['EventMode'] = $payload`, `$this->data['EventModeWelcome'] = isset($_GET['welcome'])`.

`EventMode_index.tpl`: server renders DESIGN's app bar, status line (draft row when
`Event.Status !== 'published'`), all five `<section>`s in order, sheet container, toast
region, tab bar, then:

```html
<script type="application/json" id="evm-data"><?= json_encode($EventMode,
  JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src=".../event-board/evb-core.js?v=…"></script>
<script src=".../event-mode/evm-core.js?v=…"></script>
<script src=".../event-mode/evm-app.js?v=…" defer></script>
```

Server render uses the **server** clock only for the initial state pill and today's
default day; JS corrects with the device clock. No-JS Agenda: all days, flat, grouped
by day then start time. All organiser text through `htmlspecialchars`; description is
the pre-rendered `DescriptionHtml`. Category custom properties inline per T2 contract.
Every id/class from DESIGN §14.

**Tests**

- `EventModeRouteTest` (unit, `HttpRouteHardeningTest` pattern): `Controller_EventMode::index`
  exists with 0 required params; source of `controller.EventMode.php` contains
  `require_login(` before `theme_template`; does not contain `$_POST`.
- `EventModePayloadTest` (integration; call `Model_EventMode` directly with a real
  session token from the fixture's seeded session):
  1. Published event, stranger player → `ok`; top-level key set equals §2.1.
  2. `Staff[0]` key set exact (no `CanManage`, `EventStaffId`, …).
  3. `Roster[0]` key set exact; `Schedule[0]` has no `Modified`; `Leads[0]` key set exact.
  4. Meal item carries `Menu`, `Cost`, `Dietary`, `Allergens`.
  5. Draft + stranger → `refused`; draft + creator → `ok` with `Event.Status = 'draft'`.
  6. `Rev` stable across two calls; changes after `insertScheduleAt`; unchanged after a
     purely personal change (insert the viewer's dietary row). Note an RSVP *does* change
     `Rev`, because `Counts` is shared.
  7. `Links` with `javascript:alert(1)` URL is dropped.
  8. `DescriptionHtml` of `<script>x</script>` contains `&lt;script`.
  9. `Me.Dietary.Labels` for a row with vegan + peanuts=2 → `["Vegan","Peanuts (severe)"]`.
  10. `Others` excludes the current detail and non-running occurrences.

**Acceptance:** tests green; visiting `EventMode/index/{e}/{d}` while logged in renders
the shell with no site nav and every section populated from a seeded event; logged out
shows the preview card in the default theme; a draft as a stranger lands on
`Event/detail`; page has no PHP notices with an event that has no schedule, staff,
fees, links, venue or attendance (all empty states visible).

---

### T5 — `evm-app.js`, interaction layer (Wave 2; needs T3; parallel with T4)

**Owns:** `orkui/template/revised-frontend/script/event-mode/evm-app.js`,
`tests/js/evm-app.dom.test.js`.
**Reads:** DESIGN (all), §2 contract, `evm-core.js`, the T0 fixture. Build against the
DOM contract in DESIGN §14 and the server markup described in T4; coordinate only
through those ids/classes.

No jQuery, no framework. One IIFE; `document.addEventListener('DOMContentLoaded', init)`.
Exposes `window.EvmApp = { init, render, _state }` for tests.

Responsibilities, each a named function:

| Function | Does |
|---|---|
| `init()` | parse `#evm-data`; read pins/filters/snapshot; normalise hash; `render(all)`; start clock tick (60s) and poll; welcome toast; strip `&welcome=1` via `history.replaceState` |
| `route()` | hash → tab (`today/agenda/feast/people/info`, `#me`→today, `#agenda/item-{id}` opens sheet, `#people/staff`); `hidden` on sections; `aria-current`; focus `h2`; restore scroll |
| `renderToday/Agenda/Feast/People/Info()` | build DOM with `createElement`/`textContent` only (no `innerHTML` except `Event.DescriptionHtml`, which the server sanitised) |
| `openSheet(id)` / `closeSheet()` | DESIGN §7.5; focus trap; Esc; history entry |
| `togglePin(id)` | localStorage; `aria-pressed`; first-pin toast |
| `setRsvp(status)` | POST `EventRsvpAjax/set` or `/withdraw` with `FormData` (`EventCalendarDetailId`, `Status`), `credentials:'same-origin'`; optimistic + revert; status 5 → auth state |
| `poll()` | `fetch(UIR+'EventModeAjax/snapshot/'+e+'/'+d+'&rev='+rev)`; 60s live, 300s upcoming, none ended; only when `visibilityState==='visible'`; backoff 60→120→300s on failure; immediate on `visibilitychange`→visible and `online`; non-JSON or status 5 → stop + auth line; merge via `EvmCore.mergeSnapshot`; write `evm:snap:`; re-render preserving scroll/sheet/filters |
| `setStatus(kind, time)` | DESIGN §5.2 |
| `downloadIcs(items, name)` | `Blob`, `URL.createObjectURL`, temporary `<a download>` |
| `share()` | DESIGN §12.3 |
| `toast(msg)` | DESIGN §12.4 |
| `tick()` | recompute device `nowNaive`, state pill, now/next, now rule, past dimming, "Jump to now" |

`UIR` comes from a `data-uir` attribute on `#evm-main` (T4 renders it).

**Tests — `tests/js/evm-app.dom.test.js`:** Node has no DOM and the repo has no jsdom.
Keep this file to the pure helpers `evm-app.js` exposes on `EvmApp._pure` (hash parsing
`parseHash`, poll interval `pollDelay(state, failures)`, `shouldPoll(state, visible)`):
`#agenda/item-12` → `{tab:'agenda', item:12}`; `#me` → today; junk → today;
`pollDelay('live',0)=60000`, `('live',2)=300000`, `('ended',0)=null`.
DOM behaviour is covered by T9's Playwright spec.

**Acceptance:** with T4 merged, on a 360px viewport: every tab renders from the payload;
switching tabs needs no network (verify in devtools); pins survive reload; RSVP toggles
and counts update; airplane mode → Offline line, everything but RSVP still works; going
back online refreshes; `.ics` imports into iOS and Google Calendar with correct local
times; keyboard-only: every control reachable, sheet traps focus, Esc closes; no console errors.

---

### T6 — The prompt (Wave 2; needs T1; parallel with T4/T5)

**Owns:** `system/lib/system/class.Controller.php`,
`orkui/template/revised-frontend/_event_mode_prompt.tpl`,
`orkui/template/default/default.theme`, `orkui/controller/controller.EventRsvpAjax.php`,
`tests/Unit/EventModePromptPartialTest.php`.

`class.Controller.php`:

```php
/** Drop the memoised prompt so the next page load recomputes it. */
protected function bust_event_mode_prompt_cache(): void
{ unset($this->session->{EventMode::PROMPT_CACHE_KEY}); }

/** §2.3 array or null. Memoised via EventMode::MemoPrompt; on a miss loads
 *  Model_EventMode lazily and calls prompt_candidates($uid). */
protected function event_mode_prompt(int $uid): ?array
```

- In the constructor, right after the survey block, under
  `$_uid > 0 && substr(get_class($this), -4) !== 'Ajax' && !in_array(get_class($this), ['Controller_EventMode'], true)`:
  `$this->data['EventModePrompt'] = $this->event_mode_prompt($_uid);` (default `null`
  set before the `if`). Use `date('Y-m-d H:i')` as server now. Dismissed list from
  `$this->session->{EventMode::PROMPT_DISMISSED_KEY}` (non-array → `[]`).
- When the prompt is non-null, set `$this->data['SurveyBanner'] = null` (D7).
- Add `'Controller_EventModeAjax'` to `$_skipTokenCheck` with a comment: "checks the
  session itself and answers JSON status 5 (EventModeAjax::session_token_owner_ok)" (DESIGN §0 C6).
- Lazy model load: do **not** call `load_model('EventMode')` on a cache hit.

`_event_mode_prompt.tpl`: DESIGN §4.3 markup + §4.4 `<style>` + §4.5 inline script
(dismiss via `fetch(UIR+'EventModeAjax/dismiss', {method:'POST', body: FormData{Key}})`,
focus rescue, live region `#evm-prompt-status`, device-clock un-hide for `hidden`
strips with a ~15-line inline copy of the running rule, Day-n-of-m suffix). Rendered
only when `$EventModePrompt` is non-null and its `DetailId` differs from
`$EventModeSuppressDetailId ?? 0`.

`default.theme`: one PHP block immediately after the `#ork-env-banner` block:

```php
<?php
$EventModePrompt = $this->__data['EventModePrompt'] ?? null;   // theme reads data this way (see SurveyId use)
include DIR_TEMPLATE . 'revised-frontend/_event_mode_prompt.tpl';
?>
```

The partial reads **only** `$EventModePrompt` (and the `UIR` constant) — never
`$this` — so the unit test can include it outside a View. Put the same-occurrence
suppression in the partial as a check of an optional `$EventModeSuppressDetailId`
(int, default 0) that the theme block sets from `$this->__data['EventDetail']['EventCalendarDetailId'] ?? 0`
when `($this->__data['path'][0] ?? '') === 'Controller_Event'`. Also wrap the survey
banner's `if` with `&& empty($EventModePrompt)` (belt and braces with the controller
nulling it). No other change.

`controller.EventRsvpAjax.php`: call `$this->bust_event_mode_prompt_cache();` after a
successful `set` and `withdraw` (before the `echo`).

**Tests — `EventModePromptPartialTest`** (render the partial in-process with
`ob_start(); $EventModePrompt = [...]; include ...; ob_get_clean()`; define `UIR` if
not defined): name with `<b>&` is escaped; title text exact; `hidden` present when
`Visible=false`; `data-key` equals `Key`; close button `aria-label="Hide for today"`;
link `href` ends `EventMode/index/812/1934`; `null` prompt → empty output; `RsvpStatus`
interested → "You're interested". Plus a source assertion that `class.Controller.php`
contains `'Controller_EventModeAjax'` in the skip list and calls `event_mode_prompt(` only
inside the `!== 'Ajax'` guard.

**Acceptance:** with no qualifying event, every page's HTML is byte-identical to before
except nothing (run `npm run fuzz:validate` — baselines unchanged); with an RSVP for
today the strip appears on Home, Player, Kingdom pages, the survey banner does not;
second page load inside 2 minutes runs zero prompt queries (verify with the MySQL
general log or a temporary counter, then remove it); RSVP via `EventRsvpAjax` makes the
strip appear on the very next page.

---

### T7 — Snapshot and dismiss endpoints (Wave 3; needs T4, T6)

**Owns:** `orkui/controller/controller.EventModeAjax.php`,
`tests/Unit/EventModeAjaxRouteTest.php`, `tests/Integration/EventModeSnapshotTest.php`.

```php
class Controller_EventModeAjax extends Controller
{
    public function snapshot($p = null);   // GET, §2.2
    public function dismiss($p = null);    // POST Key
    private function session_token_owner_ok(): bool;   // user_id set && ValidateSessionByToken(token) === user_id
}
```

`snapshot`: JSON header; `session_token_owner_ok()` else `{status:5}`; **then**
`session_write_close()`; parse `{e}/{d}` digits; `load_model('EventMode')`;
`get_shared` (refused/not_found → `{status:3}`); `get_personal`; if
`$_GET['rev'] === $shared['Rev']` → short form else full. `Cache-Control: no-store`.
`exit`.

`dismiss`: JSON header; `session_token_owner_ok()` else status 5; `Key` from `$_POST['Key']`;
`EventMode::IsValidPromptKey` else status 1; `$this->session->{EventMode::PROMPT_DISMISSED_KEY} = EventMode::AddDismissedKey($list, $key)`;
`{status:0}`; `exit`. (Do not `session_write_close` before writing.) The cached prompt
entry holds candidates, not visibility, so no cache bust is needed — `BuildPrompt` reads
the dismissed list each request.

**Tests:** `EventModeAjaxRouteTest` — both actions 0 required params; source contains
`session_write_close()` after `session_token_owner_ok()` in `snapshot` and not in `dismiss`; source
contains `load_model('EventMode')`. `EventModeSnapshotTest` (integration, against
`Model_EventMode` + the pure helpers, since actions `exit`): matching rev → short form
keys `status, Full, Rev, Counts, Me, Others`; stale rev → full; draft as stranger → refused.

**Acceptance:** curl with a valid session cookie returns JSON in < 150ms on a warm cache;
with the session replaced on another device, returns `{"status":5,…}` (not a 302);
dismiss then reload a page → strip gone; next calendar day → strip back.

---

### T8 — Entry points (Wave 3; needs T1, T6)

**Owns:** `controller.Event.php` (new `mode()` only), `Eventnew_index.tpl` (button only),
`controller.SignIn.php`, `tests/Unit/EventModeEntryPointsTest.php`.

- `Controller_Event::mode($p = null)`: digits-only `{e}[/{d}]`; `Location: UIR.'EventMode/index/'.$e.($d ? '/'.$d : '')`; `exit`.
- `Eventnew_index.tpl`: in `.ev-hero-actions`, when logged in and
  `EventMode::IsRunning($cd['EventStart'], $cd['EventEnd'], date('Y-m-d H:i'))`, an
  `<a class="ev-btn ev-btn-white" href="…EventMode/index/{e}/{d}"><i class="fas fa-mobile-screen"></i> Enter Event Mode</a>`.
  Find the existing variables for event/detail id and dates in the template; do not add
  controller data.
- `SignIn::index` POST success: if `($link['ScopeType'] ?? '') === 'event'` and
  `valid_id($link['EventId'])` and `valid_id($link['EventCalendarDetailId'])`:
  `$this->bust_event_mode_prompt_cache();` then
  `Location: UIR.'EventMode/index/'.$e.'/'.$d.'&welcome=1#today'`. Park scope: unchanged
  (still `Player/profile/{uid}`). Bust the cache on park success too (harmless, keeps
  logic simple) — optional.

**Tests — `EventModeEntryPointsTest`** (source + reflection): `mode` exists, 0 required
params; `controller.SignIn.php` contains `EventMode/index/` inside a `ScopeType`
`'event'` branch and still contains `Player/profile/` for the other branch; the
template contains `Enter Event Mode` guarded by `EventMode::IsRunning`.

**Acceptance:** `Event/mode/812` lands on Event Mode for the default occurrence; a QR
event sign-in lands in Event Mode with the welcome toast; a park QR sign-in still lands
on the profile; the event page shows the button only while the event is running.

---

### T9 — End-to-end and visual check (Wave 4; needs T0–T8)

**Owns:** `tests/e2e/event-mode.spec.ts`; `package.json` (add
`"test:e2e:event-mode": "playwright test tests/e2e/event-mode.spec.ts"`).
**Reads:** `tests/e2e/README.md`, `rsvp.spec.ts`, `event-schedule-board.spec.ts`
(seeding and login helpers).

Phone viewport (`390×844`, `isMobile`, `hasTouch`). Create the event through the UI or
the existing seeding approach (README notes event flows need a seeded event; do not
assume an id). Cases: prompt appears after RSVP Going for an event today; tapping it opens
Event Mode; each tab renders and `aria-current` moves; agenda item sheet opens and Esc
closes; pin survives reload; RSVP toggle updates count; dismiss hides the prompt and it
stays hidden on the next page; Exit returns to `Event/detail`; logged-out visit shows the
preview card; offline (`context.setOffline(true)`) shows the Offline line and tabs still
switch; dark mode (`colorScheme: 'dark'`) screenshot of Today and Agenda for review.

Run `npm run fuzz:validate` and confirm no baseline moved.

**Acceptance:** spec green locally; fuzzy validator clean; attach the two dark-mode and
two light-mode screenshots to the PR.

---

### T10 — Weather (optional, Wave 4; needs T4, T5)

**Edits (by hand-off, after T4/T5 merged):** `model.EventMode.php` (add
`private function weather(array $cd): ?array` and set `Weather`),
`EventMode_index.tpl` (Info weather row), `evm-app.js` (`renderWeather`).
Use `wx_coords_for_calendar_detail()` and `wx_forecast_for_coords()` from
`wx_safety_helpers.php` the way `Eventnew_index.tpl` (~line 999) does. Shape:
`[{"Date":"2026-11-20","HighF":72,"LowF":55,"Summary":"Partly cloudy","Icon":"fa-cloud-sun"}]`.
Weather is part of the shared payload (changes `Rev` when the forecast changes, at most
hourly given the helper's own caching). Any failure → `null`, row hidden.

**Acceptance:** forecast row shows for an event with geocoded location within the
forecast horizon; absent otherwise; no added latency on cache hit.

---

## 4. Definition of done (whole feature)

- `vendor/bin/phpunit --testsuite unit` and `--testsuite integration` green;
  `npm run test:js` green; `npm run test:e2e:event-mode` green; fuzzy validator clean.
- No new table, column, index, gateway entry or service directory.
- Prompt costs ≤ 1 query per logged-in player per 120s; Event Mode first paint needs one
  HTML request plus cached CSS/JS; snapshot short form < 2 KB for a 300-person event.
- Privacy: roster/staff/leads key sets asserted by tests; no `entered_at`, `by_whom_id`,
  legal names, email, RSVP names or other players' dietary data in any Event Mode output.
- Accessibility checklist (DESIGN §13) walked on iOS VoiceOver or Android TalkBack once.
