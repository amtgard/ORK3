# Event Site Map: design

Date: 2026-12-20
Branch: `feature/event-site-map` (from `master` at `65e45f688`)
Status: written without the owner in the room. Every call is made; the ones the owner is most
likely to want a say in are listed in section 12 so they can be vetoed.

## 1. Intent

People arrive at an event and ask where things are: the fighting field, the feast hall, the
privies, where to park. Organisers already have a picture of the site (a camp map, a satellite
screenshot, a hand drawing). Today that picture can only go in the description as a link, and
the schedule says "Main Field" with nothing to show where that is.

The goal: **an organiser uploads the picture, drops labelled markers on it, and those labels
become the event's vocabulary of places**: shown on the map, offered as the location of a
schedule item, and recognised when a schedule line is typed ("4pm Tournament at Main Fighting
Field").

## 2. Goals, non-goals, anti-goals

**Goals**

1. Upload one site map image per event occurrence.
2. Mark points of interest (POIs) on it. A POI's position is stored as two percentages of the
   image (from the left, from the top), so a marker lands on the same spot at any screen size.
3. A marker is an icon with its label underneath. Icons come from three groups: the schedule
   category icons, a set of site icons (parking, restrooms, first aid and so on), and plain
   shapes (pin, circle, square, triangle and so on).
4. Labels never clip off the left, right or bottom of the image.
5. Labelled places are offered as the location of a schedule item, in the schedule form and in
   the board's typed entry.
6. The plain-text schedule grammar recognises those places.
7. Works on a phone, in dark mode, and with a keyboard.

**Non-goals**

- Site rules, the other half of the unmerged `feature/event-site-details` branch (section 3.7).
- More than one map per occurrence (an overview plus a battlefield detail), or a map per day.
- Regions, paths, drawn shapes, measured distances, GPS or any geo-referencing.
- A reusable map library per park or kingdom.
- Keeping two labels from overlapping each other when markers are packed together. Zoom is the
  answer for now.
- The map in the public embed widget (`orkui/template/embed/ork-schedule.js`), or a "share the
  map as an image" export with the markers drawn in.
- Undo and redo history in the map editor. Delete asks first; a move is fixed by moving again.
- A new staff permission. Whoever may manage the schedule may edit the map.
- A foreign key from a schedule item to a POI (section 5.1 says why).

**Anti-goals** (would make this a failure even if it works)

- A marker that drifts when the window is resized, the phone is rotated or the map is zoomed.
- A label cut off by the edge of the image.
- A schedule item losing its location because a marker was renamed or deleted.
- A failed upload that leaves the event with no map.
- A parser that takes words out of a title because they happen to match a place
  ("Hands on Archery" must stay a title).
- A map that is always live to stray clicks for organisers. Editing is a mode you enter, as on
  the schedule board.

## 3. Current state

Everything below was read on `feature/event-site-map`. Line numbers are as of `65e45f688`.

### 3.1 The schedule and its location field

- Table `ork_event_schedule` (`db-migrations/2026-03-16-add-event-schedule.sql`):
  `location VARCHAR(255) NOT NULL DEFAULT ''`, free text, one row per item, hung off
  `event_calendardetail_id` with `ON DELETE CASCADE`. Collation `utf8mb4_unicode_ci`.
- Domain class `system/lib/ork3/class.EventPlanning.php`:
  - categories and their icons: `SCHEDULE_CATEGORIES` 15-46, read through
    `ScheduleCategories()` 94. Each has `icon`, `bold` (solid fill behind white text) and `tag`.
  - permission: `CanManageEventDetail($mundaneId, $eventId, $detailId, $capability)` 195-242;
    the `'schedule'` case (234) is true for `AUTH_EVENT` edit authority, a staff row with
    `can_manage`, or one with `can_schedule` (`staffScheduleCaps` 3762-3781).
  - occurrence check: `AssertDetailBelongsToEvent($request)` 396-407.
  - page data: `GetOccurrencePageData` 410-490. It holds the draft-visibility gate (442-456)
    and returns `ScheduleList`, `StaffList` and the rest in one array (475-489).
  - reads: `fetchScheduleList` 964-1033 returns `Location` as text.
  - writes: `insertScheduleItem` 3051 (`location` at 3076, values bound by name at 3087-3095)
    and `updateScheduleItem` 3120 (3146-3148). The text limit is 255
    (`SCHEDULE_TEXT_LIMITS` 64-73).
  - versions: every write advances `modified` with `scheduleModifiedBump()` 3205;
    `bumpScheduleModified()` 3216 does it for rows changed outside a batch.
  - transactions: `lockScheduleDetail` 145, `beginReadCommittedTrans()` 2101, then
    `ExecuteChecked`, `CommitTrans`, `RollbackTrans`
    (`system/lib/Yapo2/class.YapoMysql.php` 185, 218, 230, 249).
  - copy: `CreateEventWithCopy` 2609-2803 takes modules `details, schedule, staff, feast,
    banner` (2621-2627); `copyScheduleModules` 3944 copies `location` as text;
    `ListScheduleCopySources` 2277 and `CopyScheduleInto` 2311 copy a schedule into an
    existing occurrence; `rollbackCopiedEvent` 4154-4198 unlinks banner files by hand.
- Model `orkui/model/model.Event.php`: `get_occurrence_page_data` 388-403.
  `orkui/model/model.EventPlanning.php`: `can_manage_event_detail` 158, `_planning()` 168,
  `emit_json` 173, `json_error` 189.
- Controller `orkui/controller/controller.Event.php`, `detail()` 180: capability flags 567-574
  (`CanManageSchedule` 571-572), page data into `$this->data` 576-617.
- AJAX `orkui/controller/controller.EventAjax.php`: `schedule_batch` 667-710 is the shape to
  follow (JSON header, login check with status 5, ids parsed from `$p`, model call,
  `json_error`). `heraldry` 802-878 is the upload-validation shape. The controller has no CSRF
  token on any action and checks no request header.
- Template `orkui/template/revised-frontend/Eventnew_index.tpl`:
  - `$hasMapTab` 894 (true when the event has an address); hero "Map" button 904-907.
  - tab nav 1058-1093; the existing **Map** tab entry 1083-1086 and its panel 1846-1880 (a
    Google Maps embed iframe and an "Open in Maps" button, nothing else).
  - schedule list, the Location cell: 1285.
  - schedule JSON for the board: `#evb-schedule-data` 2357. `EvConfig` 2359-2405.
  - the schedule form's Location input: 2761 (`#ev-sched-location`, plain text).
  - shared confirm modal markup 2861-2875; script includes 2877-2889; hash deep-link parser
    2891-2913; `evWriteHash` 2935-2941; board init 4094-4103.
  - the template already calls a domain static directly (`Event::DefaultAttendanceDate`, 240).
- Client, `orkui/template/revised-frontend/script/`:
  - `revised.js`: `knConfirm` 7528; `tnPositionAcFixed` 258; the schedule form resets, fills
    and posts Location at 10844, 10976 and 11034-11071.
  - `event-board/evb-core.js` (pure, also loaded by node): `squash` 339; `leadAt` 483-496;
    `tokenize` 528-572; `NOT_PLACES` 996; `claimLocation` 1001-1020; `knownLocation`
    1026-1060; `parseOne` 1479 (location claimed at 1638); `formatEntry` 1795 (writes
    ` at <Location>`); `parseLines` 2243 (passes `locations`); `conflicts` 2325.
  - `event-board/evb-edit.js`: the `X-Requested-With` header on every request 79;
    `locationsOf` 215-226, `boardFacts` 231-246, `entryContext` 255-280; the leave-page
    prompt 629.
  - `event-board/evb-entry.js`: chips `PARTS` 56-67; `suggestionAt` 149-156 (the ` at `
    suggestion); `locationOptions` 212-223; menu heading "Locations in this schedule" 518.
  - `event-board/evb-view.js`: location on a block 160, in the popover 239, in "now and next"
    301; the refresh that re-fetches the page and reads `#evb-schedule-data` 1029;
    `evRefreshScheduleGrid` 1222.
  - `event-board/evb-store.js`: `WIRE_FIELDS` 50.
- Styles: `style/event-board.css`. `--evb-ring` 11-12 is the focus ring. 421-423 show the
  specificity an input needs to beat the site's dark-theme input rule.

### 3.2 How the grammar reads a location today

`claimLocation(toks, ctx.locations)`:

1. The last free standalone `at`, unless a time follows (`at 6`, `at 5p`, `at 3-4`) or a word
   like `dusk` (`NOT_PLACES`). It takes **every** following free word, one to six of them, as
   the location. If that text equals a known location ignoring case and spacing, it takes the
   known spelling.
2. Otherwise `knownLocation`: a known location after `in` or `on` (with an optional `the`), or
   a known location of two or more words that ends the line.

"Known" means only "already used by another item of this schedule" (`locationsOf`). `@` is for
people: the owner's ruling in the schedule board design, call 4.

So `4pm Tournament at Main Fighting Field` already yields the location `Main Fighting Field`.
What is missing is a list of places that exists before any item uses it, matching that ignores
punctuation and a leading "the", names that stop where the place ends, other names for one
place, and any link from the text to a point on a map.

### 3.3 Image uploads in this codebase

- `nginx.ork3.config` sets no `client_max_body_size`, so the default of **1 MB** applies to a
  request body. The Dockerfiles leave PHP's `upload_max_filesize` at its default of 2M. The
  image pipeline design (`docs/superpowers/specs/2026-07-07-image-pipeline-masters-renditions-design.md`)
  that would raise both is not on master. The local container allows 10 MB, so a large upload
  that works locally can fail in production.
- Banner (`system/lib/ork3/class.Banner.php`): JPEG or PNG, 1 MB, bytes arrive base64 in
  `$request['Banner']`, magic bytes checked with `exif_imagetype`, stored untouched.
  The client shrinks to 1 MB first (`revised.js` 19126, 19483-19489).
- Survey (`system/lib/ork3/class.Survey.php`), the newest and the model to follow: constants
  23-33; `imageAdd` 2573-2689 (2 MB, JPEG or PNG by magic bytes, a 40-megapixel header check
  before GD decodes, re-encode through GD with the longest edge clamped, a row in
  `ork_survey_image` with `ext, token, width, height`); a smaller rendition written beside the
  master (`writeSmallRendition` 2934); an unguessable file name
  (`imageFileName` 3533: `%06d-<16 hex>.<ext>`) so a draft's images cannot be found by
  counting; `ensureImageDir` 3595. Controller: `controller.SurveyAjax.php` `image_upload`
  595-626.
- Directories are constants in `config.dist.php`, `config.dev.php` and `config.test.php`
  (which points at `survey-test/`; `tests/bootstrap.php` 83-90 refuses to run against the real
  folder). Production's `config.php` is not in the repository.
- Client helper `resizeImageToLimit(file, maxBytes, ok, err, preservePng)`,
  `orkui/template/default/script/orkui.js` 14026: scales by byte size only.
- GD only, no ImageMagick. `exif`, `gd` and `mbstring` are loaded in the container; `intl`
  (`Normalizer`) is not.
- nginx serves `assets/` as static files with a 300-second cache header.

### 3.4 What the JSON gateway exposes

`startup.php` 85-107 instantiates every `system/lib/ork3/class.*.php` into `Ork3::$Lib`, and
the JSON gateway treats all of them as callable classes. A method can be called by anyone,
with no session, when it is public, starts with a capital, has no underscore
(`system/lib/system/class.JsonServer.php`, `validate_method` 459) and its first parameter is
named `$request` (`IsExposed` 320). So every such method on the new class must check the token
and the permission itself, and helpers must be written so they are not callable: a lower-case
first letter and positional parameters.

### 3.5 Names already taken

- `class.Sitemap.php` is the XML sitemap for search engines. `class.Map.php` is geocoding.
  The new domain class is therefore `EventSiteMap`.
- The local `ork` database still holds `ork_event_site_map`, `ork_event_site_location`,
  `ork_event_site_rule` and a column `ork_event_schedule.site_location_id`, left over from the
  unmerged branch in 3.7 (checked on this machine; `ork_test` has none). A
  `CREATE TABLE IF NOT EXISTS ork_event_site_map` would silently keep the old shape. The new
  tables are therefore named `ork_event_sitemap` and `ork_event_sitemap_poi`.

### 3.6 Tests and tooling

- JS unit tests: `tests/js/*.test.js` on node's runner, `npm run test:js` (`package.json`).
  The pre-commit hook (`.githooks/pre-commit`, step 1b) runs them only when a staged path
  matches `orkui/template/revised-frontend/script/event-board/` or `tests/js/`.
- PHP: `tests/Unit` and `tests/Integration`; `tests/Integration/EventPlanningTest.php` with
  `tests/Support/EventPlanningFixture.php` (events, staff rows, schedule rows, a second
  connection for concurrent writes); `tests/Unit/JsonServerExposureTest.php`;
  `tests/Unit/ScrollGroundContrastTest.php` (a contrast check to copy).
- Shared fixtures live in `tests/fixtures/`.
- Browser: `tests/e2e/event-schedule-board.spec.ts` (`npm run test:e2e:board`).
- Migrations are classified in `tools/ork-db/manifests/migration-classification.json5` and
  applied to both `ork` and `ork_test`.
- Font Awesome 7.0.1 Free from cdnjs (`orkui/template/default/default.theme` 66).

### 3.7 The earlier attempt

`feature/event-site-details` (July 2026, 24 commits, never merged) built a Site tab with site
rules and a Leaflet map with category pins. Its spec, plan and a review of 39 findings are on
that branch under `docs/superpowers/`. It predates the schedule board and the layering rule
(its SQL is in the controller) and cannot be merged. This design replaces its map half and
takes these lessons from its review:

- a failed upload must never remove the existing map;
- re-encode uploads, so a phone photo's GPS data is not published;
- check the pixel count from the header before decoding;
- cap the number of markers;
- a marker's failed save snaps it back, and a late reply must not move it backwards;
- deleting an occurrence must delete its image file;
- give a text list of the places for people who cannot use the picture;
- ask what to do with the markers when a different picture replaces the map;
- a rename must not overwrite schedule text the organiser wrote on purpose.

## 4. Constraints

- SQL only in `system/lib/ork3/`. Controllers reach it through `orkui/model/`. Templates are
  plain PHP. Nothing new under `template/default/`.
- `Clear()` before every raw `DataSet` or `Execute`; `DataSet()` needs `->Next()`; `db->query`
  never returns false, so writes use `ExecuteChecked` and transactions.
  `mysql_real_escape_string()` does nothing here: ids are `(int)`, text goes in as bound
  parameters the way `insertScheduleItem` does.
- No native `alert`, `confirm` or `prompt`: `knConfirm` and in-page dialogs. Tooltips are
  `data-tip`, never `title`.
- Dark mode through `html[data-theme="dark"]`, checked in both themes with computed styles.
- Editing happens on the canvas (the map itself), not in a side inspector.
- New migrations are classified in `migration-classification.json5`.
- Never stage `system/lib/ork3/class.Authorization.php`. Never `git add -A`.
- An event is an occurrence: everything hangs off `event_calendardetail_id`.

## 5. Approaches considered

### 5.1 How a schedule item points at a place

| | Approach | For | Against |
|---|---|---|---|
| A | **The text is the link.** `ork_event_schedule.location` stays the only field. An item is "at" a place when its location text and the place's label (or one of its other names) reduce to the same key. Renaming a place rewrites the matching schedule text in the same transaction. | No change to the schedule table, the batch writer, the store, undo, copy as text, the embed or the image. Existing free text that already matches lights up with no backfill. Three markers all called "Restrooms" are one place with three markers, which is how people think of it. A schedule copied to next year re-links by itself wherever the labels match. | Identity is by name: two implementations of the key (PHP and JS) must agree, and a rename is a write to another table. |
| B | A nullable `site_poi_id` on the item with `ON DELETE SET NULL`, the label mirrored into `location`. | Identity survives anything. | Every writer and reader of a schedule item changes (`fetchScheduleList`, both writers, `WIRE_FIELDS`, the form, the copy, undo). The text must still be rewritten on rename so the list, embed and image read correctly, so it buys no simpler rename. A schedule copied to another occurrence needs its ids remapped. An item must pick one of three identical "Restrooms". The old branch took this road and needed review fixes for exactly the text and id disagreeing. |
| C | The id only, no text when linked. | One source of truth. | Breaks every existing reader of `Location` at once. |

**Recommendation: A.** It extends a rule the board already has (design call 13: a location
that matches one already used takes that spelling). If per-marker identity is ever needed, B
can be added later without undoing A.

### 5.2 Where markers are stored

| | Approach | For | Against |
|---|---|---|---|
| A | **One row per marker** in `ork_event_sitemap_poi`. | Two organisers can edit different markers at once; each row has its own version. | A second table. |
| B | A JSON column on the map row. | One table. | Every save rewrites every marker, so two editors overwrite each other. |

**Recommendation: A.**

### 5.3 How the map is drawn and edited

| | Approach | For | Against |
|---|---|---|---|
| A | **Plain page elements over an `<img>`**, each marker placed with `left: x%; top: y%`, the browser's own scrolling for pan, an edit mode on the same view. | The percent rule is the layout itself, so there is nothing to convert and nothing that can drift. Labels are real text. Markers are buttons, so keyboard and screen readers work. No library. | Zoom and pinch are ours to write (small: the stage's width changes, nothing else). |
| B | Leaflet with `CRS.Simple` (the old branch). | Pan, zoom and pinch for free. | A CDN dependency whose failure needed its own fallback in the old branch. Percent positions must be converted to map coordinates and back. Its tooltips do not keep labels inside the image, so the label rule would be written by hand anyway. Its controls need their own dark styling. |
| C | A canvas, as the board's picture is drawn. | Exports cleanly. | No text, no focus, hit-testing by hand. |

Editing: an edit mode on the map itself (chosen), a separate builder page (a new entry point
that duplicates the viewer), or a dialog with a form beside the map (against the project's
canvas-editing rule).

**Recommendation: A, edited in place.**

### 5.4 How the grammar matches places

| | Approach | For | Against |
|---|---|---|---|
| A | **Known names, exact after reduction to a key, longest first, in tiers by how explicit the writer was** (`at` and `@`, then `in` and `on`, then the end of the line), with other names an organiser can give a place, and a guarded partial match after `at` only. | Predictable. A title only loses words to a place the event really has. | Someone who writes "the big field" for "Main Fighting Field" gets free text unless that name was added. |
| B | Fuzzy matching (edit distance, shared words) anywhere in the line. | Forgiving. | Takes words out of titles, and nobody can predict when. The board went through three review rounds over much smaller surprises than that. |
| C | Only `at` followed by an exact label. | Cannot be wrong. | "Battlegame Main Field" and "in the Feast Hall" already work today for used locations; this would be a step back and does not meet the request. |

**Recommendation: A.**

## 6. Design

### 6.1 Data

Migration `db-migrations/2026-12-20-event-site-map.sql`, idempotent, class `S`, `render: full`.
It creates two tables and alters none, so the APCu column cache does not need a reload. It
must be deployed before the code.

```sql
CREATE TABLE IF NOT EXISTS ork_event_sitemap (
  event_calendardetail_id INT NOT NULL,
  ext         VARCHAR(4) NOT NULL,                                   -- 'jpg' | 'png'
  token       CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, -- part of the file name
  width       SMALLINT UNSIGNED NOT NULL,                            -- stored master, pixels
  height      SMALLINT UNSIGNED NOT NULL,
  uploaded_by INT NOT NULL DEFAULT 0,
  created     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  modified    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_calendardetail_id),
  CONSTRAINT fk_esm_detail FOREIGN KEY (event_calendardetail_id)
    REFERENCES ork_event_calendardetail (event_calendardetail_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ork_event_sitemap_poi (
  event_sitemap_poi_id    INT NOT NULL AUTO_INCREMENT,
  event_calendardetail_id INT NOT NULL,
  label      VARCHAR(60)  NOT NULL,
  aliases    VARCHAR(255) NOT NULL DEFAULT '',   -- other names, joined with "|"
  icon       VARCHAR(40)  NOT NULL DEFAULT 'shape-pin',   -- a catalogue key, never a CSS class
  color      VARCHAR(16)  NOT NULL DEFAULT '',   -- a palette key; '' = the icon's own colour
  x_pct      DECIMAL(6,3) NOT NULL,              -- 0.000 to 100.000, from the image's left edge
  y_pct      DECIMAL(6,3) NOT NULL,              -- 0.000 to 100.000, from the image's top edge
  client_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,  -- makes a repeated add apply once
  created_by INT NOT NULL DEFAULT 0,
  modified   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_sitemap_poi_id),
  KEY idx_sitemap_poi_detail (event_calendardetail_id),
  UNIQUE KEY uq_sitemap_poi_client (event_calendardetail_id, client_key),
  CONSTRAINT fk_esm_poi_map FOREIGN KEY (event_calendardetail_id)
    REFERENCES ork_event_sitemap (event_calendardetail_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

- **One map per occurrence**, keyed by the occurrence id (`int(11)`, signed, as in `ork.sql`).
- **Markers belong to the map row**, so removing the map removes its markers. Markers with no
  picture would still feed the schedule's place list with places nobody can see. Replacing the
  picture updates the map row in place, so markers survive a replacement.
- **Percent precision, `DECIMAL(6,3)`.** The owner's example has two decimals. Two decimals is
  0.01% of the image; on the largest stored image (2400 px) at the largest zoom (4x, 9600 px)
  that is 0.96 px, close enough to one pixel that a marker could visibly step when dragged
  slowly. Three decimals is 0.1 px there, costs one more byte a value, and never shows. The
  page shows two decimals ("20.45% from left").
- **`modified` is the row's version.** It is a plain `DATETIME` advanced by every write with
  the same expression as `scheduleModifiedBump()` (so two writes in one second still differ).
- **No CHECK constraints.** The domain class is the only writer and clamps to 0-100.
- The collation matches `ork_event_schedule`, so comparing a label with a location never mixes
  collations.
- Nothing changes on `ork_event_schedule`. The leftover local column `site_location_id` is
  ignored.

Limits, as constants on the domain class: 150 markers a map; label 1 to 60 characters; up to 5
other names of up to 40 characters each (so the joined column always fits), none containing
`|`.

### 6.2 The key that makes two names the same place

`placeKey(text)`, written once in PHP (`EventSiteMap::placeKey`) and once in JS
(`EvBoardCore.placeKey`), tested against one shared list of examples
(`tests/fixtures/site-map/place-keys.json`). `intl` is not installed, so the key uses no
Unicode normalisation:

1. lower-case (`mb_strtolower` / `toLowerCase`);
2. `&` becomes ` and `;
3. apostrophes (`'`, `’`, `‘`) are removed;
4. every run of characters that are not letters or digits (`[^\p{L}\p{N}]+`, with the `u`
   flag in both languages) becomes one space; trim;
5. a leading `the ` is dropped.

| Text | Key |
|---|---|
| `Main Fighting Field` | `main fighting field` |
| `  the MAIN  fighting-field. ` | `main fighting field` |
| `Feast Hall #2` | `feast hall 2` |
| `A&S Pavilion` | `a and s pavilion` |
| `Troll's Bridge` | `trolls bridge` |
| `Privies (north)` | `privies north` |
| `!!!` | empty: never a place |

A **place** is a key. Its name is the label of the first marker (lowest id) with that key. Its
other names are the aliases of every marker with that key. Several markers may share a label.

### 6.3 Domain class

New file `system/lib/ork3/class.EventSiteMap.php`, `class EventSiteMap extends Ork3`. It is
picked up by `startup.php` automatically. All SQL for the two tables lives here.

Callable through the JSON gateway (first parameter `$request`), so each one checks the token,
that the occurrence belongs to the event (as `EventPlanning::AssertDetailBelongsToEvent`
does), and the `'schedule'` capability (`EventPlanning::CanManageEventDetail`):

| Method | Request | Does |
|---|---|---|
| `SetImage($request)` | `Token, EventId, EventCalendarDetailId, Image` (base64 bytes), `Markers` (`keep` or `clear`) | Section 6.5. Returns `Status`, `SiteMap`. |
| `RemoveMap($request)` | `Token, EventId, EventCalendarDetailId` | Deletes the map row (its markers cascade), then the files. Writes a `dangeraudit` row, as `Banner::RemoveBanner` does. |
| `SavePoi($request)` | `Token, EventId, EventCalendarDetailId`, then either `ClientKey` (add) or `Id` and `Seen` (update), and any of `Label, Aliases, Icon, Color, X, Y` | Section 6.4. Returns `Status`, `Poi`, and `Relabeled`, `Conflict` or `Gone` when they apply. |
| `RemovePoi($request)` | `Token, EventId, EventCalendarDetailId, Id` | Deletes one marker of this occurrence. Returns `InUse`: how many schedule items name that place. An id that is already gone is a success. |

Not callable through the gateway (lower-case, positional, no `$request`):

| Method | Does |
|---|---|
| `forOccurrence(int $detailId): array` | `['Map' => ?array, 'Pois' => list, 'Places' => list, 'PlaceKeys' => map]`. No permission check: its callers have already passed the page's gate. |
| `static placeKey(string $text): string` | Section 6.2. No SQL. |
| `static markerCatalogue(): array` | Section 6.6: the three icon groups and the colour palette. |
| `copyToOccurrence(int $srcDetailId, int $dstDetailId, int $actorId): bool` | Copies the image files under a new token, the map row and the markers (with `client_key` null). |
| `unlinkFilesForDetails(array $detailIds): void` | Removes image files after their rows are gone. |
| `protected imageDir(): string`, `imageBaseUrl(): string` | `DIR_EVENT_SITEMAP` and `HTTP_EVENT_SITEMAP` when defined, otherwise `DIR_ASSETS . 'event-sitemap/'` and `HTTP_ASSETS . 'event-sitemap/'`. Production's config file is not in the repository, so the class must work before anyone edits it. |

Shapes returned (all numbers are numbers, not strings):

```
Map:       { Url, SmallUrl|null, Width, Height, Version }
Poi:       { Id, Label, Aliases: [..], Icon, Color, X, Y, Version }
Place:     { Name, Key, Aliases: [..], Icon, Color, PoiIds: [..] }
PlaceKeys: { "<key of a label or other name>": "<place Name>", ... }
```

`PlaceKeys` is built by the rules of the index in 6.11 (labels first; an other name two places
both claim is left out).

Reads reach the page through the existing gate: `EventPlanning::GetOccurrencePageData` adds
`'SiteMap' => (new EventSiteMap())->forOccurrence($detailId)` to its return array (475-489),
after its draft check. There is no separate public read method, so there is no second copy of
the draft rule to keep in step.

One addition to `class.EventPlanning.php`, because it owns writes to the schedule table:

```php
/** Rewrites the location of this occurrence's items that name $fromLabel's place.
 *  Runs inside the caller's transaction. Returns the number changed, or null on failure. */
public function relabelScheduleLocation(int $detailId, string $fromLabel, string $toLabel): ?int
```

It reads `event_schedule_id, location` for the occurrence, keeps the rows where
`EventSiteMap::placeKey(location) === EventSiteMap::placeKey($fromLabel)`, sets their
`location` to `$toLabel` and advances `modified` (so an open board picks the change up at its
next refresh). Lower-case and positional, so the gateway cannot call it. A row whose text
names the place by one of its other names is left alone: it still links, and the organiser
wrote that word on purpose.

Config: add `DIR_EVENT_SITEMAP` and `HTTP_EVENT_SITEMAP` to `config.dist.php` and
`config.dev.php` (`event-sitemap/`) and to `config.test.php` (`event-sitemap-test/`, with the
same guard in `tests/bootstrap.php` that the survey folder has). Add `assets/event-sitemap/*`,
`!assets/event-sitemap/.gitkeep` and `assets/event-sitemap-test/` to `.gitignore`.

### 6.4 Saving a marker

`SavePoi` runs in one transaction opened the way `beginReadCommittedTrans` does.

- **Add** (no `Id`): requires `ClientKey` (`/^[A-Za-z0-9_-]{16,32}$/`), `Label`, `X`, `Y`. If a
  row with this occurrence and key exists, return it and change nothing (a lost reply resent).
  Otherwise lock the map row `FOR UPDATE` (as `lockScheduleDetail` does for the schedule),
  count the markers, refuse at 150 with "A site map can hold at most 150 markers.", insert,
  and read the row back by `(event_calendardetail_id, client_key)`, not by `lastInsertId()`.
  With no map row, the add is refused: "Upload a site map first."
- **Update** (`Id`): the row must belong to this occurrence; one that does not exist returns
  `Gone`. If `Seen` is sent and differs from the stored `modified`, nothing is written and the
  reply carries `Conflict: true` with the stored row: the first save wins and the second
  person is told, as on the board (its call 30). Only the fields present change.
- **Validation:** `Label` trimmed, 1 to 60 characters, with a key that is not empty. `Aliases`
  (a list): each trimmed, blanks and repeats dropped, none with the label's own key, none over
  40 characters, at most 5. `Icon` must be a catalogue key and `Color` a palette key or `''`;
  an unknown value is refused, not stored. `X` and `Y` must be numeric; they are clamped to
  0-100 and rounded to three decimals. A refusal names the field.
- **Rename:** when an update changes the label's key and no other marker of the occurrence
  still has the old key, call `relabelScheduleLocation($detailId, $oldLabel, $newLabel)` and
  return its count as `Relabeled`. When another marker keeps the old name, the place still
  exists and nothing is rewritten. A change of spelling that keeps the key ("main field" to
  "Main Field") also rewrites matching items, so the schedule shows the place's spelling.
- A failure anywhere rolls the whole thing back.

`RemovePoi` deletes the row and changes no schedule text. Items that named the place keep
their words and stop being links.

### 6.5 The image

**Budget.** The request body must fit nginx's default of 1 MB, so nothing here waits on an
infrastructure change:

| | Value |
|---|---|
| Bytes the browser sends, at most | 900 KB (921,600) |
| Bytes the server accepts, at most | 2 MB (PHP's default and the survey module's cap) |
| Longest edge stored | 2400 px |
| Phone rendition, longest edge | 1200 px, written only when the master is larger |
| Pixels the server will decode | 40 million |
| Types the server accepts | JPEG and PNG, judged by magic bytes |

**In the browser** (`esm-edit.js`, `prepareUpload(file)`): the file input accepts
`image/jpeg, image/png, image/webp`. A PNG that is already within 900 KB and 2400 px is sent
untouched, so a drawn map keeps its crisp lines. Anything else is decoded
(`createImageBitmap` with `imageOrientation: 'from-image'`, falling back to an `Image`
element), drawn onto a white canvas with the longest edge at most 2400, and encoded as JPEG at
quality 0.86; while the result is over 900 KB, lower the quality (0.8, then 0.72), then scale
by 0.85, for at most six rounds. `resizeImageToLimit` is not reused: it has no edge limit.
Re-encoding in the browser applies the photo's rotation and drops its metadata. A file the
browser cannot decode gets a message before anything is sent: "That file isn't a picture this
page can read. Save your map as a JPEG or PNG and try again." This is the answer for SVG and
PDF: neither is accepted, and nothing on the server rasterises them.

**On the server** (`SetImage`), in this order, each refusal with its own message:

1. Bytes present and at most 2 MB.
2. `exif_imagetype` says JPEG or PNG. Anything else (SVG, PDF, GIF, WebP sent directly):
   "Only JPEG and PNG images are supported."
3. `getimagesize` reads the header; more than 40 million pixels is refused before GD decodes
   (a small file can declare an enormous picture).
4. Decode with GD. For a JPEG, read the EXIF orientation with `exif_read_data` and rotate or
   flip to match, since a file sent straight to the service has not been through the browser
   step.
5. Scale so the longest edge is at most 2400 (`imagescale`). Never enlarge.
6. Write the master under a new 16-hex token: `<detailId %06d>-<token>.<ext>`; PNG stays PNG
   (level 6, alpha kept), JPEG is written at quality 88. Write the `-s` rendition beside it
   when the master's longest edge is over 1200. Re-encoding removes any location data in the
   file.
7. In one transaction: insert or update the map row (`ext, token, width, height, uploaded_by,
   modified`); when `Markers` is `clear`, delete the occurrence's markers.
8. After the commit, unlink the previous token's files. If the transaction fails, unlink the
   new files and leave the old map exactly as it was.

The public address contains the token, so replacing a picture changes its address (no cache
to wait out) and a draft event's map cannot be found by guessing.

### 6.6 The marker catalogue

`EventSiteMap::markerCatalogue()` is the one source for the server's allow-list, the picker
and the renderer. Stored values are keys, not CSS classes; a key the code no longer knows
renders as `shape-pin` instead of disappearing. Keys are only ever added.

Every class below was checked against the Font Awesome 7.0.1 Free stylesheet the site loads.
All are solid style (`fas`). One caution for the builder: the check proves the class exists in
the stylesheet, so each icon should also be looked at once in the picker.

**Group 1, "Schedule"**: built from `EventPlanning::ScheduleCategories()` at run time, so a
new category appears by itself. Key `cat-<tag>`, colour the category's `bold`.

| Key | Category | Class |
|---|---|---|
| `cat-admin` | Administrative | `fa-clipboard-list` |
| `cat-tourney` | Tournament | `fa-trophy` |
| `cat-bg` | Battlegame | `fa-shield-alt` |
| `cat-as` | Arts and Sciences | `fa-palette` |
| `cat-class` | Class | `fa-graduation-cap` |
| `cat-feast` | Feast and Food | `fa-utensils` |
| `cat-court` | Court | `fa-crown` |
| `cat-meeting` | Meeting | `fa-users` |
| `cat-rp` | Roleplay and Quests | `fa-dragon` |
| `cat-other` | Other | `fa-star` |

**Group 2, "Site"**: fifteen new icons. "Suggested label" is what a new marker of that kind
is called until the organiser types something else.

| Key | Class | Suggested label | Fill |
|---|---|---|---|
| `site-parking` | `fa-square-parking` | Parking | `#1565c0` |
| `site-restroom` | `fa-restroom` | Restrooms | `#37474f` |
| `site-firstaid` | `fa-kit-medical` | First Aid | `#c62828` |
| `site-water` | `fa-faucet-drip` | Water | `#0277bd` |
| `site-showers` | `fa-shower` | Showers | `#00838f` |
| `site-camping` | `fa-campground` | Camping | `#2e7d32` |
| `site-cabins` | `fa-bed` | Cabins | `#5d4037` |
| `site-fire` | `fa-fire` | Fire Pit | `#bf360c` |
| `site-kitchen` | `fa-fire-burner` | Kitchen | `#bf4d00` |
| `site-trash` | `fa-dumpster` | Trash | `#455a64` |
| `site-gate` | `fa-door-open` | Gate | `#4e342e` |
| `site-info` | `fa-circle-info` | Information | `#1565c0` |
| `site-merchants` | `fa-store` | Merchants | `#6a1b9a` |
| `site-accessible` | `fa-wheelchair` | Accessible | `#1565c0` |
| `site-archery` | `fa-bullseye` | Archery Range | `#ad1457` |

First aid is the only red. The gate's tooltip in the picker reads "Gate or Troll"; that is the
whole of the Amtgard flavour here.

**Group 3, "Shapes"**: no suggested label; the default colour is red.

| Key | Class | Anchor |
|---|---|---|
| `shape-pin` | `fa-location-dot` | bottom tip |
| `shape-pushpin` | `fa-map-pin` | bottom tip |
| `shape-flag` | `fa-flag` | centre |
| `shape-circle` | `fa-circle` | centre |
| `shape-square` | `fa-square` | centre |
| `shape-triangle` | `fa-play fa-rotate-270` | centre |
| `shape-diamond` | `fa-diamond` | centre |
| `shape-star` | `fa-star` | centre |

Font Awesome Free has no plain triangle (`fa-triangle` is not in the stylesheet); `fa-play`
turned a quarter (`fa-rotate-270`, in the same stylesheet) is one. A catalogue entry therefore
carries `fa` (one or two classes), `style` (`badge` or `glyph`), `anchor` (`center` or
`bottom`), `color`, `suggest` and `name`.

**Palette** (eight keys; the values are the board's bold fills): `red #c0392b`,
`orange #bf4d00`, `gold #8a6500`, `green #276749`, `blue #1565c0`, `purple #7b1fa2`,
`pink #c2185b`, `slate #546e7a`. Any marker may take a palette colour; `''` means the icon's
own.

**Drawing.** Schedule and Site icons are badges: a 28 px disc in the fill colour with a white
14 px glyph, a 2 px white ring and a soft shadow. Shapes are bare glyphs at 26 px in the
colour, with a white outline and the same shadow, so a square looks like a square. The label
is a small white plate with dark text: 12 px, weight 600, at most 140 px wide and two lines
(longer text ends in an ellipsis and is shown in full when the marker is opened). **Markers
and labels look the same in both themes**, because what is under them is the organiser's
picture, which does not change with the theme. Everything around the picture follows the theme.

### 6.7 Where it lives on the page

The existing **Map** tab (`#ev-tab-map`) gets the site map as its first section, above the
Google map, which gains the heading "Getting there". The tab keeps its id, so the hero's Map
button and existing links still work.

`$hasMapTab` (894) is used for three things today: the hero button (904), the tab's nav entry
(1083) and the panel (1846). Split it: a new `$showMapTab` is true when the event has an
address, **or** it has a site map, **or** the viewer may edit one, and decides the nav entry
and the panel. `$hasMapTab` keeps its meaning (an address) and decides the hero button and the
Google section inside the panel.

Data for the page: the controller passes `$SiteMap` (from `GetOccurrencePageData`) and
`$CanManageSiteMap` (the same value as `CanManageSchedule`, 571-572). The template writes

```html
<script type="application/json" id="esm-data">{ … }</script>
```

and `EvConfig.siteMap` reads it, the way `EvConfig.schedule` reads `#evb-schedule-data` (2390),
so a refresh can re-fetch the page and read the same block (`evb-view.js` 1029 does this for
the schedule). Its shape, which the client code is written against:

```
{
  canEdit: true,
  map:   null | { url, smallUrl, width, height, version },
  pois:  [ { id, label, aliases: [], icon, color, x, y, version } ],
  catalogue: { groups: [ { key, label, icons: [ { key, fa, style, anchor, color, suggest, name } ] } ],
               colors: [ { key, hex, name } ] },
  limits: { pois: 150, label: 60, aliases: 5, alias: 40, uploadBytes: 921600, maxEdge: 2400 }
}
```

With JavaScript off, the picture and a server-rendered list of the place names still show.

New files, all under `orkui/template/revised-frontend/`:

| File | Responsibility | Tested by |
|---|---|---|
| `script/event-site-map/esm-core.js` | Pure geometry: percent from a pointer, clamping and rounding, keyboard steps, label placement, zoom arithmetic, the aspect-ratio test. No DOM. `window.EvSiteMapCore` in the browser, `module.exports` in node, the same wrapper as `evb-core.js` | `node --test` |
| `script/event-site-map/esm-view.js` | Draws the map, markers, labels, places list and marker popover; zoom; deep links; the cross-links from the schedule | Playwright |
| `script/event-site-map/esm-edit.js` | Edit mode: dropping, dragging, the marker editor, the icon picker, upload, replace and remove, the save queue | Playwright |
| `style/event-site-map.css` | All of it, classes prefixed `esm-` | |

Place matching (`placeKey`, the place index, the parser changes) goes in `evb-core.js`, which
already owns the grammar and is already loaded for every viewer of this page. The viewer and
editor scripts load after it, with the `?v=<?= filemtime(...) ?>` cache-bust; `esm-edit.js`
only for someone who can edit. The pre-commit hook's path test gains
`orkui/template/revised-frontend/script/event-site-map/`.

AJAX, in `controller.EventAjax.php`, each following `schedule_batch`'s shape, POST only, and
each requiring the `X-Requested-With: XMLHttpRequest` header the board's requests already
send (a cheap guard on four new write actions; it does not change the old ones):

| Route | Body | Reply |
|---|---|---|
| `EventAjax/sitemap_image/{eventId}/{detailId}` | multipart `Image`, `Markers` | `{status:0, siteMap:{map, pois}}` |
| `EventAjax/sitemap_remove/{eventId}/{detailId}` | | `{status:0}` |
| `EventAjax/sitemap_poi_save/{eventId}/{detailId}` | the fields of 6.4 | `{status:0, poi, relabeled}`, or with `conflict:true`, or `gone:true` |
| `EventAjax/sitemap_poi_delete/{eventId}/{detailId}` | `Id` | `{status:0, inUse}` |

Route segments past the third arrive as one argument; split `$p` on `/` as `schedule_batch`
does. Statuses as elsewhere in the controller: 0 done, 1 refused with `error`, 3 not allowed,
5 not signed in. `sitemap_image` checks `is_uploaded_file` and the PHP upload error code
(saying "too large" for `UPLOAD_ERR_INI_SIZE`, as `SurveyAjax::image_upload` does), then
passes the bytes base64 to `SetImage`, as the banner path does. A new
`orkui/model/model.EventSiteMap.php` holds four one-line methods that call
`new EventSiteMap()` directly, like `Model_EventPlanning::_planning()`.

### 6.8 The viewer (everyone)

```
 Site map                                             [−] [+] [Fit]      [Edit site map]
 ┌───────────────────────────────────────────────────────────────────────────────────┐
 │                                                                                     │
 │      (P)                        (crown)                                             │
 │    Parking                    Court Field                         (restroom)        │
 │                                                                  Restrooms          │
 │               (shield)                                                              │
 │          Main Fighting Field                                                        │
 └───────────────────────────────────────────────────────────────────────────────────┘
 ▸ Places on this map (6)
```

Structure:

```
.esm-viewport            overflow: auto; max-height: 75vh; focusable
  .esm-stage             position: relative; padding: 16px; width = zoom × the viewport's width
    img.esm-img          width: 100%; height: auto; srcset = small and master; alt "Site map of <event>"
    ul.esm-markers       position: absolute, exactly over the image's box
      li                 position: absolute; left: X%; top: Y%; width: 0; height: 0
        button.esm-marker
          span.esm-pin   the icon, moved so its anchor sits on the li's point
          span.esm-label the label, moved by placeLabel() below
```

- **Position.** The `li` is a point at `left: x%; top: y%` of the image's box. Nothing else
  decides where a marker is, and nothing recomputes it on resize. The icon is shifted by half
  its width, and by half its height (centre anchor) or its whole height (bottom anchor), so
  the anchor sits on the point.
- **The 16 px frame** around the image means an icon centred on the very edge is still whole.
- **The label is inside the button**, so it is the button's name for a screen reader, real
  text for anyone who zooms the page, and part of the touch target.
- **Zoom** changes only the stage's width. Markers keep their size and stay on their points
  because they are percentages. Steps: fit, 1.5x, 2x, 3x, 4x. "Fit" shows the whole picture: a
  tall picture is narrowed so its height fits the viewport. The buttons zoom about the centre
  of the view. Ctrl or Cmd with the wheel, and a double click or double tap, zoom about the
  pointer: with `fx` the pointer's distance from the viewport's left edge,
  `scrollLeft' = (scrollLeft + fx − 16) × z'/z + 16 − fx`, and the same for top.
- **Pan** is the viewport's own scrolling: wheel, trackpad, one finger, scrollbars, arrow keys
  when the viewport has focus.
- **Pinch** is in scope as the last viewer task and must not hold the rest up: it calls the
  same zoom function with the midpoint of the two fingers. If it cannot be made reliable on a
  real iPhone and a real Android phone, it is left out and the buttons and double tap remain.
- **Clicking a marker** opens a small popover: the full label, and "On the schedule here", the
  items whose location is this place (time and title, soonest first, at most six, then "and 4
  more"), each opening the Schedule tab at that item. Esc or a click elsewhere closes it.
- **Places list** under the map, a `<details>` that starts closed on a phone and open on a
  wide screen: one row per place with its icon, name and count of schedule items. Choosing a
  row scrolls its first marker into view and rings every marker of that place for two seconds
  (no movement when the device asks for reduced motion). This list is also the map's text
  alternative.
- **Links in.** `#ev-tab-map?place=<name>` opens the tab and does the same as choosing that
  row. The existing hash parser (2891-2913) already splits the parameters; `evWriteHash`
  (2935-2941) is left alone.
- **Print.** The toolbar hides, the viewport stops scrolling, the picture is as wide as the
  page and the markers stay on their points. The places list prints open.
- **No map yet:** nothing for a visitor; for an editor, the empty state of 6.9.

#### Label placement

`EvSiteMapCore.placeLabel` is a pure function. All values are pixels in the image's box.

```
placeLabel({ W, H,            // the image's box as drawn now
             ax, ay,          // the marker's point: x% × W, y% × H
             iw, ih, anchor,  // the icon's size; 'center' or 'bottom'
             lw, lh,          // the label's measured size
             gap = 3, m = 2 }) -> { left, top, side }

iconTop    = anchor == 'bottom' ? ay − ih : ay − ih/2
iconBottom = iconTop + ih
iconLeft   = ax − iw/2
iconRight  = ax + iw/2
iconMidY   = iconTop + ih/2

1. Below, centred, slid sideways to stay inside:
     left = clamp(ax − lw/2, m, W − m − lw)
     top  = iconBottom + gap
     if top + lh <= H − m            -> side 'below'
2. It would pass the bottom edge, so above:
     top = iconTop − gap − lh
     if top >= m                     -> side 'above'  (left as in step 1)
3. Neither fits (a very short picture), so beside, at the icon's height:
     top = clamp(iconMidY − lh/2, m, H − m − lh)
     if W − m − (iconRight + gap) >= lw  -> left = iconRight + gap,      side 'right'
     if (iconLeft − gap) − m >= lw       -> left = iconLeft − gap − lw,  side 'left'
4. Otherwise below, held inside the box both ways (it may cover part of the icon):
     left as in step 1, top = clamp(iconBottom + gap, m, H − m − lh), side 'below'
```

The icon never moves; only the label does. `clamp(v, lo, hi)` returns `lo` when `hi < lo`. The
label's width is capped in CSS at `min(140px, W − 2m)`, so step 1 always has room sideways.
The result is applied as `transform: translate(left − ax, top − ay)` on the label. Before the
script has measured anything, CSS alone puts the label centred below its icon.

Placement runs for every marker when the image loads, when the stage's size changes
(`ResizeObserver`, which covers window resize, rotation and zoom), when fonts finish loading,
and for one marker when it is added, moved or relabelled. It reads every size first and writes
every position after, in one frame.

### 6.9 The editor (people who can manage the schedule)

"Edit site map" turns the same view into Edit mode. A bar appears above the map:

```
 Editing site map · All changes saved    Next marker: [(pin) Pin ▾]  [+ Add marker]
                                          [Replace image] [Remove map] [?]        [Done]
```

**Starting.** With no map, an editor sees a dashed card: "Add a site map. Upload a picture of
the site, then mark the places people need to find. Marked places can be picked as locations
on the schedule." with **Upload image**, and under it one line: "A wide picture with north at
the top, and lettering large enough to read on a phone, works best." A successful upload goes
straight into Edit mode.

**Dropping a marker.** A click or tap on the picture that is not the end of a scroll or a
drag (the pointer moved less than 5 px) drops a marker of the "Next marker" kind at that
point:

```
rect = img.getBoundingClientRect()
x = round3(clamp((clientX − rect.left) / rect.width  × 100, 0, 100))
y = round3(clamp((clientY − rect.top)  / rect.height × 100, 0, 100))
round3(v) = Math.round(v × 1000) / 1000
```

The rectangle is the image as drawn, so the arithmetic is the same at every zoom and size.

- If the kind has a suggested label (the Site icons), the marker is saved at once with that
  label and its editor opens with the text selected: choose Restrooms, click three times, and
  there are three restrooms.
- Otherwise the editor opens with an empty label. The marker is sent to the server when the
  label is first committed. Esc, or leaving the label empty, removes it and sends nothing.
- "Next marker" opens the icon picker; it remembers the last kind and colour used.
- **Add marker** drops one at the centre of what is in view. It is the keyboard's way in.

**The marker's editor** is a small panel anchored beside the marker, flipped to stay in the
window; at 700 px and under it is a sheet at the bottom of the screen. It holds:

- the label (60 characters; Enter commits);
- the icon, a button that opens the picker: three headed groups (Schedule, Site, Shapes), a
  grid of buttons each with its name as a `data-tip` and an accessible name, arrow keys to
  move within the grid;
- the eight colour swatches and "Default";
- "Also called": other names, separated by commas, with the hint "Other names people use for
  this place, so the schedule recognises them";
- the position in the owner's words, "20.45% from left · 10.32% from top", read only;
- **Delete** and **Done**.

Double-clicking a marker's label edits it in place: Enter commits, Esc puts it back.

**Moving.** Press a marker and drag. On pointer down, capture the pointer and remember where
in the marker it was grabbed, so it does not jump:

```
grabX = clientX − (rect.left + x/100 × rect.width)
grabY = clientY − (rect.top  + y/100 × rect.height)
```

On each move, read the rectangle again (the view may have scrolled) and apply the drop formula
to `clientX − grabX`, `clientY − grabY`. The label re-places itself as the marker moves. Near
an edge of the viewport the view scrolls on its own. The position is saved on release. In
Edit mode markers have `touch-action: none`, so a finger on a marker drags it and a finger on
the picture still scrolls.

**Keyboard.** Tab reaches every marker, ordered top to bottom then left to right. On a focused
marker: arrow keys move it 1% of the picture, with Shift 0.1%; the save waits until 600 ms
after the last key. Enter opens its editor. Delete or Backspace asks to delete it. Esc closes
the editor. A polite live region says "Main Field, 20.5% from left, 10.3% from top" after a
move and "Saved" after a save.

**Deleting** always asks, through `knConfirm`: "Delete 'Main Field'?" and, when schedule items
name the place and this is its last marker, "6 schedule items use this location. They keep the
words 'Main Field' but will no longer link to the map."

**Renaming.** When the reply reports `relabeled > 0`, the bar says "Renamed. 6 schedule items
now say 'Main Fighting Field'." and the schedule on the page is refreshed
(`evRefreshScheduleGrid`).

**Saving.** Each change is its own request; there is no draft and no Publish. Requests go one
at a time; changes to one marker that are still waiting are merged. Each marker counts its
changes, and a reply to an older change is ignored. The bar shows "Saving…", "All changes
saved" or "Couldn't save · Retry".

- The server said no (status 1 or 3): the marker returns to its last saved state and the bar
  gives the server's reason.
- The server could not be reached, or the session ended: the queue stops, nothing typed is
  lost, and Retry resends. An add resends with the same `ClientKey`, so it cannot make two.
- `conflict`: the marker takes the other person's version and the bar says "Someone else
  changed 'Main Field'. Showing their version."
- `gone`: the marker disappears, with a notice.
- On entering Edit mode, and when the window regains focus with nothing waiting, the page is
  re-fetched and `#esm-data` read again.
- Leaving the page with a save waiting or failed asks first (the browser's own
  `beforeunload` prompt, as the board does at `evb-edit.js` 629).

**Replace image.** The same upload. If there are markers and the new picture's proportions
differ from the old by more than 2% (`|w1/h1 − w2/h2| / (w1/h1) > 0.02`, compared in the
browser before sending), a dialog asks: "The new picture is a different shape, so your 12
markers may not line up. **Keep markers**, **Remove all markers**, Cancel." With the same
proportions the markers are kept without asking and the bar says "Markers kept. Check they
still line up." Cancelling an upload in flight aborts the request.

**Remove map** asks: "Remove the site map and its 12 markers? Schedule items keep their
location text."

**Done** waits for the queue to empty and returns to the viewer.

### 6.10 Places in the schedule

`EvConfig.siteMap` gives the client the markers; `EvBoardCore.placeIndex(pois, usedLocations)`
turns them into the lookup that all of the following use.

1. **Schedule form** (`#ev-sched-location`, 2761). The input stays a free-text input and gains
   a suggestion list under it in the `kn-ac-results` style, positioned with
   `tnPositionAcFixed()` as dropdowns in dialogs are. It opens on focus and filters as you
   type: first "On the site map" (icon and name of each place), then "Used in this schedule"
   (other location text already in use). Up, Down, Enter and Esc work as in the lead search.
   Typing anything else is still allowed. When the field's text is a place, a small "on the
   map" mark with that place's icon shows at the end of the field. On save, text whose key is
   a place's label takes the place's spelling. Nothing new is posted: the Location field
   carries it.
2. **Typed entry** (quick line, on-board typing, pasted lines). `boardFacts()`
   (`evb-edit.js` 231-246) adds `places`, and `entryContext()` passes `places` beside
   `locations`. The ` at ` suggestion menu lists map places first, each with its icon, under
   the heading "Places" in place of "Locations in this schedule". The location chip shows the
   place's icon when the location is on the map. Section 6.11 has the matching rules.
3. **Schedule list** (the cell at 1285). When
   `EventSiteMap::placeKey($item['Location'])` is in `$SiteMap['PlaceKeys']`, the text is a
   button with the place's icon that opens the Map tab on that place. Otherwise it is plain
   text, as now.
4. **Board**: the location line on a block (`evb-view.js` 160) gains nothing, because a block
   is itself one click target. In the popover (239) the location becomes the same link as in
   the list.
5. **Map**: the marker popover's "On the schedule here" (6.8).

**Existing data.** Nothing is migrated. The local database has 590 schedule items, 341 with a
location. An item whose text already matches a place lights up the moment that place is
marked; everything else stays plain text.

### 6.11 The grammar

Changes to `evb-core.js`; everything else in the grammar is untouched. The parser takes a new
`ctx.places` (`[{ name, aliases }]`); `ctx.locations` keeps its meaning. With `ctx.places`
absent or empty and no known locations, every line parses exactly as it does today.

**The index.** One lookup from key to canonical name, built in this order, the first to claim
a key keeping it:

1. each map place's label;
2. each map place's other names (they resolve to that place's label). An other-name key that
   two different places both claim is dropped: an ambiguous name is never guessed;
3. each location already used in the schedule (resolves to its own spelling).

A key made only of digits is never matched ("6" stays a time).

**Matching at a position.** Starting at token `p`, for `k` from 8 down to 1, take the text of
tokens `p` to `p + k − 1` (words, and unclaimed `#` tokens such as the `#2` of "Hall #2"),
join with spaces and reduce to a key. The first `k` whose key is in the index wins: the
longest match. Because the key drops a leading "the", "the Main Field" matches "Main Field"
with no special case.

**Tiers**, tried in this order; the first to find a place sets the item's location:

| Tier | Trigger | What may match | Notes |
|---|---|---|---|
| 1 | a standalone `at` | any indexed name, exact key | Runs **before** times are read, so a place whose name begins with a number ("9 Acres") is a place after `at`, not a time. The last `at` in the line that is followed by a known name wins. Only `at` and the matched words are claimed; words after them stay in the title. |
| 2 | `@` at the start of a word | any map place name or other name | Only when no staff persona matches there: people keep `@`. Read in the tokenizer, beside `leadAt` (483-496), longest match first. It becomes the location only when tier 1 found none. An `@word` that is neither a person nor a place behaves as today. |
| 3 | a standalone `at` followed by words that are not a known name | a **partial**: the words after `at` (all of them, at most six) are, in order, some of the words of exactly one map place, and at least one has three letters or more | "at Main Field" finds "Main Fighting Field". The result is flagged as a guess. If two places fit, nothing is guessed. Map places only. Not when a time or a word like `dusk` follows, as in tier 4. |
| 4 | a standalone `at`, still nothing | free text | Exactly today's rule: one to six words, kept as typed; not when a time or a word like `dusk` follows. |
| 5 | `in` or `on`, with an optional `the` | an indexed name, exact key | A one-word name needs the `the`: "in the Tavern" is a place, "Hands on Archery" is a title. Names of two or more words do not need it. |
| 6 | the end of the line | an indexed name of two or more words, exact key, with at least one title word before it | Today's rule. "Battlegame Main Field" works; "Open Tavern" stays a title. |

- Dismissing the location chip (`ignore.location`) turns every tier off for that line, as now.
- The result gains `place` (true when the location is on the map), `locationGuess` (tier 3)
  and `locationChoices` (the candidates when tier 3 found more than one). `location` and
  `given.location` keep their meaning.
- A guessed location's chip is drawn as a guess, with the tip "Matched to Main Fighting Field
  on the site map"; its × works as on any chip.
- While an `@` is being typed, the entry's menu shows a "Places" group above the people when
  the text begins a map place's name; choosing one replaces the `@text` with `at <Label>`.
- `formatEntry` still writes ` at <Location>`, and tier 1 reads it back exactly, so copy as
  text and paste round-trip.
- `parseLines` passes `places` through with `locations`.
- `conflicts` (2325) compares locations by `placeKey`, so "the main field" and "Main Field"
  at the same hour are seen as the same place.

**Two deliberate changes to what happens today**, each with a test:

- After `at`, a known name ends the location. Today everything up to six words is taken, so
  "Court at Main Field bring chairs" has the location "Main Field bring chairs". It becomes
  location "Main Field", title "Court bring chairs".
- A one-word known location after `in` or `on` now needs `the`. Today "Class in Pavilion"
  matches when Pavilion is already in use; it will need "in the Pavilion" or "at Pavilion".

**Examples.** Places on the map: Main Fighting Field (also called "Battlefield"), Feast Hall,
Troll (also called "Gate"), Tavern, Archery, Court Field, Archery Field, 9 Acres. The staff
include Luna Honeybadger. No location is in use yet.

| Typed | Title | Location | Why |
|---|---|---|---|
| `4pm Tournament at Main Fighting Field` | Tournament | Main Fighting Field | tier 1 |
| `4pm tournament at the main fighting-field.` | tournament | Main Fighting Field | tier 1; case, "the", hyphen and full stop reduce away |
| `Tournament at Battlefield 4p` | Tournament | Main Fighting Field | tier 1, another name |
| `Court at Main Fighting Field bring chairs` | Court bring chairs | Main Fighting Field | tier 1 stops at the end of the name |
| `sat 9a Militia @Main Fighting Field` | Militia | Main Fighting Field | tier 2 |
| `sat 9a Militia @Luna Honeybadger at Troll` | Militia | Troll | the person takes the `@`; tier 1 takes the place |
| `Feast at 6 in the Feast Hall` | Feast | Feast Hall | "at 6" is the time; tier 5 |
| `Bardic in the Tavern` | Bardic | Tavern | tier 5 with "the" |
| `Open Tavern` | Open Tavern | none | one word, no preposition |
| `Hands on Archery` | Hands on Archery | none | tier 5: one word needs "the" |
| `Battlegame Court Field` | Battlegame | Court Field | tier 6 |
| `Quest at Main Field` | Quest | Main Fighting Field (a guess) | tier 3: only one place has those words |
| `Class at Field` | Class | Field | tier 3 finds three places, so tier 4; `locationChoices` lists the three |
| `Ditch at 9 Acres` | Ditch | 9 Acres | tier 1 runs before times |
| `Court at 6` | Court | none | a bare hour after `at` is a time (board call 19) |
| `Meet at the Gate 5p` | Meet | Troll | tier 1, another name. With no map this line still gives "the Gate", as the existing test expects |
| `Vigil at the old oak` | Vigil | the old oak | tier 4: not a place the event has, kept as typed |
| `Feast at dusk` | Feast at dusk | none | unchanged |

### 6.12 Phones

- 700 px and under: the bar's buttons are icons with accessible names and 40 px targets; the
  map is at most 70vh tall; the places list starts closed; the marker editor and the icon
  picker are sheets at the bottom; labels are 11 px and at most 112 px wide.
- One finger scrolls the map, double tap zooms, and pinch if it ships (6.8).
- Editing works by touch: tap to drop, drag a marker to move it.
- The Map tab is one of eight in the tab strip; its label stays "Map".
- Nothing here needs hover: every `data-tip` also has a visible label or an accessible name.
- No horizontal page scroll: only the map's own viewport scrolls sideways.

### 6.13 Dark mode

- Themed through the `--ork-*` variables, with explicit `html[data-theme="dark"]` rules where
  needed: the bar, buttons, the places list, the marker popover, the marker editor, the icon
  picker, dialogs, the empty-state card and the frame around the picture.
- Not themed, on purpose: the picture, the markers and their labels (6.6).
- Inputs in the editor need the specificity shown at `event-board.css` 421-423 to beat the
  site's dark input rule.
- The focus ring is `--evb-ring`.
- Check computed styles in both themes; `orkui.css`'s global heading and control rules win
  over plain class selectors.

### 6.14 Accessibility

- Every marker is a `<button>` in a list; its name is its label; "3 schedule items here" is
  attached with `aria-describedby`.
- Labels are text, at least 11 px, dark on a white plate.
- Badge fills hold 4.5:1 against the white glyph; a unit test computes this for every
  catalogue colour (the arithmetic is in `tests/Unit/ScrollGroundContrastTest.php`).
- Colour is never the only difference between two markers: each has an icon and a label.
- Everything a pointer can do in Edit mode has a keyboard way (6.9).
- The places list is the text alternative to the picture.
- The ring on a place and the smooth scroll to it are skipped under
  `prefers-reduced-motion`.
- Popovers and sheets take focus when they open, close on Esc, and return focus to the marker.

### 6.15 Copying and deleting events

- **Copy an event** (`CreateEventWithCopy`): a new module `sitemap`. The two "copy from event"
  dialogs gain a "Site map" checkbox beside Banner
  (`Kingdomnew_index.tpl` 1765, `Parknew_index.tpl` 2584; `revised.js` 21950 and 22212;
  `controller.EventAjax.php` `create_with_copy` 909-984).
  When ticked, `EventSiteMap::copyToOccurrence` runs after the schedule copy; a failure adds
  "Site map could not be copied." to `Warnings`, as the banner does (2782-2793).
- **Start a schedule from a past event** (`CopyScheduleInto`) copies no map. The copied items
  keep their location text, so they link by themselves once this event's map has those names.
- **Use a past event's map**: a second button on the empty state. It lists past published
  occurrences that have a map, whether or not they have schedule items (owner decision), newest
  first, capped at 50 after the map filter. Scope: a kingdom-level event sees every event of its
  kingdom (any park, or none); a park event sees that park's events plus its kingdom's
  kingdom-level events, never another park's. The destination's editor needs authority; the source
  needs none (a published event's map is public), but a draft or unpublished source is never
  offered. `CopyMapFrom` recomputes the same list server-side. It copies the chosen one here and
  only fills an occurrence that has no map.
- **Deleting an occurrence or an event**: the rows cascade. `Event::DeleteEventDetail`
  (`class.Event.php` 1069) and `Event::DeleteEvent` (1306) read the occurrence's map row
  before deleting and call `unlinkFilesForDetails` after. `rollbackCopiedEvent` (4154) does
  the same.

### 6.16 Who may do what

| | Who |
|---|---|
| See the map and the places | Anyone who can see the event page. A draft follows the page's own rule, because the data comes through `GetOccurrencePageData`. |
| Edit the map and markers | `CanManageEventDetail(…, 'schedule')`: event edit authority, staff with "Can manage", staff with "Can manage schedule". |
| Feast-only staff | Cannot edit the map. They pick places in the schedule form like anyone who can open it. |

The picture's address is public once known. It cannot be guessed (the token), which is the
same protection survey images have.

## 7. Edge cases and risks

| Case | What happens |
|---|---|
| A 12 MB, 48-megapixel phone photo | Shrunk in the browser to 2400 px and under 900 KB before sending. Sent straight to the service, it is refused at 2 MB or 24 megapixels (or more than the memory limit allows) before GD decodes it. |
| The 1 MB nginx limit | The browser's 900 KB budget stays under it. Should a request still be refused (413, not JSON), the editor says "That picture is too large to upload." instead of failing silently. |
| A sideways phone photo | The browser step applies the rotation; the server applies it too for files that skipped the browser. |
| SVG or PDF | Refused, with the message in 6.5. SVG can carry script, and nothing on the server rasterises PDF. |
| GPS data in a photo | Gone: every stored file has been re-encoded. |
| A PNG map with transparency | Kept as PNG when it fits untouched. When it must be shrunk, it is flattened onto white and stored as JPEG. |
| Replacing the picture | Markers keep their percentages. A different shape asks keep or remove (6.9). The old files are deleted after the new row commits. |
| The upload fails halfway | The old map is untouched; new files written before the failure are removed. |
| A marker at exactly 0% or 100% | The 16 px frame shows the whole icon; the label slides inside the picture. |
| A very short, wide picture | The label goes beside the icon (step 3 of placement). |
| Two labels on top of each other | Not solved (non-goal). Markers lower on the picture draw on top; hover or focus raises one; zoom separates them. |
| A long label | Two lines, then an ellipsis; the popover shows all of it. |
| Three markers called "Restrooms" | One place, three markers. The schedule offers it once; choosing it in the list rings all three. |
| A label that looks like a time ("9 Acres") | Tier 1 runs before times. A label of digits only can be saved but is never matched by the grammar. |
| A one-word label that is also a common title word (Tavern, Troll, Court) | Needs `at`, `@` or "in the" to be read as a place. |
| A place renamed | Schedule text follows, in the same transaction, and the editor says how many items changed. |
| A place renamed to an existing place's name | The two become one place with two markers. |
| One of two same-named markers renamed | The place still exists, so no schedule text changes. |
| A marker deleted, or the map removed | Schedule text stays; the links stop. |
| Two people editing | Different markers: both saves stand. The same marker: the first save wins and the second person sees the other version. One replaces the picture while the other edits: the next refresh shows the new picture. |
| A lost reply to an add | The resend carries the same `ClientKey` and returns the first row. |
| The session ends mid-edit | "Couldn't save · Retry"; signing in in another tab and pressing Retry continues. |
| Caching | A new picture has a new address. Page data is read live; nothing here is in the ghetto cache. |
| An event copied | With the "Site map" module: files, map row and markers. Without it: the schedule's text still names the places. |
| Cross-kingdom event sharing | Not on master (`feature/event-sharing-across-kingdoms` is unmerged). The map hangs off the occurrence, so a shared occurrence would show the same map to everyone and edit rights would stay with the event. Nothing to add there. |
| An occurrence deleted | Rows cascade and the files are unlinked (6.15). A leftover file, if an unlink fails, is unreachable and harmless. |
| The leftover local tables from the old branch | Avoided by the new table names (3.5). They can be dropped by hand whenever convenient; this work does not touch them. |
| The JSON gateway | The four write methods check token and permission; the helpers are not callable; a test asserts both. |
| Font Awesome | Class names were checked against the 7.0.1 Free stylesheet; a glyph that still fails to draw shows as an empty badge with its label, which is ugly but not broken. Look at the picker once. |
| `binlog_format=STATEMENT` in production | The same caution as the board's design (its section on READ COMMITTED writes): such writes would be refused. Already a release check for the board. |
| 500 schedule items and 150 markers | The index is a lookup by key; matching is one lookup per item. |
| The first paint before labels are placed | CSS centres each label under its icon; the script then moves the few near an edge. Reserve the image's box with its `width` and `height` attributes so nothing jumps when it loads. |

## 8. Testing

**JS unit** (`tests/js`, node's runner):

- `esm-core.geometry.test.js`: percent from a point at several box sizes and zooms; clamping at
  and beyond every edge; rounding to three decimals; the grab offset (a marker pressed off
  centre does not jump); keyboard steps stopping at 0 and 100; **the same percent gives the
  same proportional point at 320, 768 and 1920 px**; zoom about a point keeps that point
  still; the aspect-ratio test either side of 2%.
- `esm-core.label.test.js`: `placeLabel` in the middle; within half a label of the left edge
  and of the right; within a label's height of the bottom (flips above); a box too short for
  either (goes beside, each side); a label wider than the box; both anchors. Every case
  asserts the label's rectangle lies inside `[m, W − m] × [m, H − m]`, and a sweep over a grid
  of positions asserts the same.
- `evb-core.places.test.js`: `placeKey` against the shared fixture; the index's order and the
  dropped ambiguous name; every row of the table in 6.11; both deliberate changes; `ctx.places`
  absent leaves every existing test passing unchanged; `formatEntry` then `parseEntry` returns
  the same place; a pasted list with places.

**PHP unit** (`tests/Unit/EventSiteMapPureTest.php`): `placeKey` against the same fixture; the
catalogue's keys are unique, every Schedule key maps to a real category, every fill holds
4.5:1 with white; validation of label, other names, icon, colour and percentages; the EXIF
orientation table; `JsonServer::IsExposed` is false for `forOccurrence`, `placeKey`,
`markerCatalogue`, `copyToOccurrence`, `unlinkFilesForDetails` and
`EventPlanning::relabelScheduleLocation`.

**PHP integration** (`tests/Integration/EventSiteMapTest.php`, on `EventPlanningFixture`;
images are made with GD in the test and written under `event-sitemap-test/`):

- permissions: no token, no authority, staff with only attendance or only feast are refused
  on all four methods; schedule staff and an event editor are allowed; an occurrence of
  another event is refused;
- image: a good JPEG and PNG are stored with the right size and a rendition; over 2 MB, a GIF,
  an SVG and a PDF are refused; a 40-megapixel header is refused without decoding; a JPEG with
  orientation 6 comes out upright; the stored file has no EXIF; a failure after the files are
  written leaves the old map and no stray file;
- markers: add, update part of one, remove; the cap; a repeated `ClientKey` returns the same
  row; a stale `Seen` returns `Conflict` and writes nothing; an id from another occurrence is
  refused; an id already gone is `Gone`;
- rename: matching schedule rows change and their `modified` advances; rows with other text
  do not; a rename with a same-named marker left behind changes nothing; a failure rolls the
  marker back too;
- remove map: markers and files go, schedule text stays;
- replace: `keep` keeps the markers, `clear` removes them, the old files go;
- page data: `GetOccurrencePageData` carries `SiteMap`; a draft's is withheld from a stranger;
- copy and delete: `CreateEventWithCopy` with and without the module; deleting an occurrence
  removes its files.

**Browser** (one Playwright spec, `tests/e2e/event-site-map.spec.ts`, `npm run
test:e2e:sitemap`). These are the things only a browser can show:

- a signed-out visitor sees the map; each marker's point is within 1 px of `x% × the image's
  drawn width` at a 1280 px and at a 390 px viewport, and again at 2x zoom;
- no label's rectangle passes the picture's left, right or bottom edge, with markers seeded at
  the four corners and the middle of each side, at both widths;
- "Edit site map" is offered only with the permission;
- click to drop, type a label, reload: it is there; drag a marker, reload: it moved;
  the arrow keys move a focused marker;
- the schedule form's Location list offers the place; the quick line turns
  `4pm Tournament at Main Fighting Field` into a location chip with the place's icon; the list
  row links to the map and the map rings the marker;
- renaming a place changes the schedule row's text;
- dark theme and a 390 px viewport show no horizontal page scroll.

Upload through a real file input, pinch on a real phone, and Safari are checked by hand once.
During the build, run the unit tests and this spec only; the full suites run near merge.

## 9. Task breakdown

Each task ends with its tests passing and the page working.

| # | Task | After | Touches |
|---|---|---|---|
| 0 | Migration, its classification entry, config constants, `.gitignore`, the test image folder and bootstrap guard; apply to `ork` and `ork_test` | none | `db-migrations/`, `tools/ork-db/manifests/`, `config.*.php`, `tests/bootstrap.php` |
| 1 | `EventSiteMap`: `placeKey`, `markerCatalogue`, validation, the shared fixture, unit tests | 0 | `class.EventSiteMap.php`, `tests/Unit`, `tests/fixtures/site-map/` |
| 2 | `EventSiteMap`: `SetImage`, `RemoveMap`, `forOccurrence`, files; integration tests | 1 | same class, `tests/Integration` |
| 3 | `EventSiteMap`: `SavePoi`, `RemovePoi`; `EventPlanning::relabelScheduleLocation`; integration tests | 2 | both domain classes |
| 4 | Page plumbing: `GetOccurrencePageData` carries `SiteMap`; model; the four `EventAjax` actions; controller data; `#esm-data` and `EvConfig.siteMap` in the template | 3 | `model.EventSiteMap.php`, `controller.EventAjax.php`, `controller.Event.php`, `Eventnew_index.tpl` |
| 5 | `esm-core.js` with its tests; the pre-commit hook's path | none | `script/event-site-map/`, `tests/js`, `.githooks/pre-commit` |
| 6 | Grammar: `placeKey`, `placeIndex`, the tiers, `ctx.places`; tests | none (shares the fixture file's format with 1) | `evb-core.js`, `tests/js` |
| 7 | Viewer: the Map tab section, `esm-view.js`, CSS in both themes, places list, popover, zoom, deep link, print, phones | 4, 5 | `Eventnew_index.tpl`, `esm-view.js`, `event-site-map.css` |
| 8 | Editor: mode bar, drop, drag, keyboard, marker editor, icon picker, save queue, delete | 7 | `esm-edit.js`, CSS |
| 9 | Upload, replace and remove: `prepareUpload`, the dialogs, the empty state | 8 | `esm-edit.js`, `Eventnew_index.tpl` |
| 10 | Schedule integration: the form's suggestion list, list links, board popover link, entry menu and chips, `boardFacts` and `entryContext` | 4, 6, 7 | `Eventnew_index.tpl`, `revised.js`, `evb-edit.js`, `evb-entry.js`, `evb-view.js` |
| 11 | Copy and delete: the `sitemap` copy module and its two checkboxes, file cleanup on delete and on copy rollback; tests | 3 | `class.EventPlanning.php`, `class.Event.php`, `Kingdomnew_index.tpl`, `Parknew_index.tpl`, `revised.js`, `controller.EventAjax.php` |
| 12 | Use a past event's map (optional) | 9, 11 | `class.EventSiteMap.php`, `controller.EventAjax.php`, `esm-edit.js` |
| 13 | Pinch zoom (optional, droppable) | 7 | `esm-view.js` |
| 14 | Playwright spec; dark-mode and 390 px pass | 10 | `tests/e2e`, `package.json` |

What can run side by side:

- Tasks 1 to 4 are one server chain. Tasks 5 and 6 are pure client logic and need only this
  document, so both can run beside the chain from the start. Whoever lands first of 1 and 6
  writes `tests/fixtures/site-map/place-keys.json` from the table in 6.2; the other adds to it.
- Once 4 and 5 are in: 7. Then 8 and 10 beside each other (10 also needs 6). 11 can run beside
  all of the UI work once 3 is in.
- Tasks 7, 9 and 10 all edit `Eventnew_index.tpl`, and 8 and 9 both edit `esm-edit.js`. Give
  each its own region of the file and do not run two of them in the same region at once.
- Task 10 and task 11 both touch `revised.js`, in places thousands of lines apart.
- Task 4 needs the migration applied on the machine that serves the page, and (for a worktree)
  the worktree proxy on `127.0.0.1:19081`.

At release, not part of this build: a What's New entry and an in-app docs page.

## 10. Left to the builder

- Exact markup and class names, pixel sizes other than those given, the popover's and the
  sheet's positioning code, the auto-scroll speed while dragging.
- Whether the white outline on a shape is `paint-order` with a text stroke or stacked shadows.
- Whether `beginReadCommittedTrans` is copied into the new class or made shareable.
- The suggestion list's markup in the schedule form, as long as it is not a native `datalist`
  and not jQuery UI.

## 11. Not decided here, for release time

- Whether production's nginx and PHP limits have been raised since the image pipeline design
  was written. Nothing in this design depends on it; if they have, the 900 KB budget could be
  raised later.
- The leftover local tables from `feature/event-site-details` are the owner's to drop.

## 12. Calls made for the owner (veto any of these)

1. **The schedule links to a place by its text, not by an id.** No change to the schedule
   table. Renaming a place rewrites the matching schedule text automatically.
2. **Labels need not be unique.** Three "Restrooms" are one place with three markers.
3. **A marker must have a label.** Site icons come with one already filled in.
4. **The map lives in the existing Map tab**, above the Google map, and the tab appears when
   there is an address or a site map (or you may add one). No ninth tab.
5. **Whoever may manage the schedule may edit the map.** No new staff permission; feast-only
   staff cannot.
6. **One map per occurrence.** A recurring event's next occurrence starts empty unless the map
   is copied.
7. **Removing the map removes its markers.** Schedule text is never touched by a removal.
8. **Plain page elements, no Leaflet.** Zoom buttons, double tap and scrolling are certain;
   pinch ships only if it proves reliable on real phones.
9. **Positions are stored to three decimals** and shown to two.
10. **Fifteen site icons and eight shapes**, as listed in 6.6, plus the ten schedule icons.
    The triangle is a rotated play icon because the free set has no triangle.
11. **Eight marker colours**, taken from the schedule's palette. Any marker can use one; site
    icons have sensible colours of their own and first aid is the only red.
12. **Markers and labels look the same in light and dark themes**, because the picture under
    them does not change.
13. **JPEG and PNG only; SVG and PDF are refused.** Pictures are shrunk in the browser to
    2400 px and 900 KB so the upload works under today's server limits.
14. **`@` still means a person first.** `@Main Field` is read as a place only when no staff
    member's name matches.
15. **Two small changes to how typed lines are read today:** a known place after `at` ends
    the location (the words after it stay in the title), and a one-word place after `in` or
    `on` needs "the".
16. **A partial name after `at` is matched only when exactly one place fits**, and is shown as
    a guess. Nothing fuzzy anywhere else.
17. **Places can have other names** ("Also called"), so "Battlefield" finds "Main Fighting
    Field".
18. **No undo in the map editor.** Delete asks first.
19. **When two people change the same marker, the first save wins** and the second person is
    shown the other version, as on the schedule board.
20. **Copying an event can bring its site map** (a new "Site map" checkbox); "Use a past
    event's map" is planned as an optional last step.
21. **Site rules are not part of this.** The July branch's rules half is left where it is.
