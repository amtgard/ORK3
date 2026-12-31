# Event Mode — Architecture

Date: 2026-12-18 · Status: architecture, pre-design · Base: `65e45f6`

Event Mode is a mobile-first "app within the app" for a player who is at an event: agenda,
feast, staff, who's here, venue and personal status, on one screen sized for a phone. A
site-wide prompt reads **"It's time for {event name} — enter Event Mode"** when the player
is signed in at an event that is still running, or it is a day of an event they RSVPd to.

This document says what data exists, what can be built from it, and how the pieces should
be laid out. It adds **no tables and no columns**. Everything it lists as in scope reads
data the ORK already stores.

Line numbers are as of the base commit and will drift; function names are the stable
reference.

---

## 1. Decisions that need an owner's answer

These are the calls I made that a reasonable person could make differently. Each has a
default so the design and plan can proceed.

| # | Decision | Default taken | Alternative |
|---|----------|---------------|-------------|
| D1 | Route | New controller: `EventMode/index/{event_id}/{detail_id}`; `Event/mode/{event_id}[/{detail_id}]` is a redirect alias | Action on `Controller_Event` (§5.1 says why not) |
| D2 | Page chrome | A dedicated `eventmode.theme` (own app bar and bottom tab bar, no site nav) | Render inside `default.theme` and hide the nav with CSS (§5.4) |
| D3 | Who may open Event Mode | Any logged-in player, for any published occurrence. The prompt is what is limited to attendees | Attendees only |
| D4 | Which RSVPs trigger the prompt | `going` and `interested` | `going` only |
| D5 | Who's Here audience | Logged-in players. Persona, home park/kingdom, class. No arrival times | Public, matching the Attendance tab today |
| D6 | RSVP'd-but-not-arrived names | Counts only for players; names stay staff-only as today | Show names to all attendees |
| D7 | Prompt placement | Above the site nav, after the DEV/STAGING strip; the survey banner is not rendered on a page that shows the prompt | Below the nav beside the dues banner |
| D8 | Offline | No service worker in v1; inline data plus a `localStorage` snapshot | Scoped service worker (§9) |
| D9 | Release note | Not written here; `whats_new_content.php` is a release decision (§12) | — |

---

## 2. What exists today

### 2.1 Layers and conventions

- **Router** — `orkui/index.php`. `?Route=Controller/method/rest/of/path`; everything
  after the method arrives as one string. A method with a required parameter and no path
  redirects home (`required_parameter_count`), so actions take `$p = null`.
  `UIR` is `index.php?Route=`, so extra query parameters on a `UIR` link use `&`, never `?`
  (see the comment in `Controller_Event::detail`, `reconcile` branch).
- **Base controller** — `system/lib/system/class.Controller.php`. The constructor resolves
  the viewer (`$this->session->user_id`, `$this->session->token`), validates the session
  against `ork_session` (`Authorization::ValidateSessionByToken`), and sets site-wide
  template data: `DuesNotice`, `SurveyBanner`, `ShowWhatsNew`. `require_login($route, $preview)`
  gates a page and can render a preview card for logged-out visitors and link crawlers.
- **View** — `system/lib/system/class.View.php`. Renders the template, wraps it in
  `Controller.tpl`, then in `orkui/template/default/{theme_template}.theme`.
  `theme_template` is a public property of the global `Settings`
  (`system/lib/system/class.Settings.php`, default `'default'`); the controller's
  `$this->settings` is that same object. No controller changes it today.
- **Model** — `orkui/model/model.{Name}.php`, class `Model_{Name}`. `Model::__construct`
  binds `$this->{Name}` to `new APIModel('{Name}')` when `system/lib/ork3/class.{Name}.php`
  exists. `APIModel` calls the domain class in-process.
- **Domain** — `system/lib/ork3/class.*.php`, all extending `Ork3`. `startup.php`
  requires every file in that directory and instantiates each class with no arguments
  into `Ork3::$Lib->{lowercase name}`. SQL lives here.
- **Templates** — new pages live in `orkui/template/revised-frontend/` and are selected
  with `$this->template = '../revised-frontend/X.tpl'`. Assets are versioned with
  `?v=filemtime(...)`. Partials are `_name.tpl`.
- **JSON gateway** — `orkservice/Json/index.php` dispatches public `($request)` methods of
  an allow-list of classes (`Event`, `Attendance`, `LiveService`, … — pinned by
  `tests/Unit/JsonServerExposureTest.php`). `EventPlanning` is not on it.

### 2.2 Event data model

An **event** (`ork_event`) has one or more **occurrences** (`ork_event_calendardetail`).
Everything an attendee cares about hangs off the occurrence id
(`event_calendardetail_id`, "detail id" below).

| Table | Columns that matter here | Source |
|-------|--------------------------|--------|
| `ork_event` | `event_id`, `kingdom_id`, `park_id`, `mundane_id` (creator), `unit_id`, `name`, `has_heraldry`, `status` (`'published'` or draft), `has_banner`, `banner_show_logo`, `banner_vignette`, `banner_offset_x/y` | `ork.sql`; `2026-04-27-calendar-enhancements-r2.sql`; `2026-05-10-add-event-banner.sql` |
| `ork_event_calendardetail` | `event_calendardetail_id`, `event_id`, `at_park_id`, `current`, `price`, `event_start`, `event_end` (naive DATETIME), `description` (markdown), `url`, `url_name`, `address`, `city`, `province`, `postal_code`, `country`, `map_url`, `map_url_name`, `location` (geocode JSON), `event_type` | `ork.sql`; `2019-06-25-add-events-at-local-parks`; `2026-04-11-add-event-type.sql` |
| `ork_event_schedule` | `event_schedule_id`, detail id, `title`, `start_time`, `end_time` (naive), `location`, `description`, `category`, `secondary_category`, `menu`, `cost`, `dietary`, `allergens`, `modified` | `2026-03-16-add-event-schedule.sql` |
| `ork_event_schedule_lead` | `event_schedule_id`, `mundane_id`, `is_auto` | `2026-03-19-add-event-schedule-leads.sql`; `2026-11-15-event-staff-category-leads.sql` |
| `ork_event_staff` | `event_staff_id`, detail id, `mundane_id`, `role_name`, `can_manage`, `can_attendance`, `can_schedule`, `can_feast` | `2026-03-16-add-event-staff.sql` |
| `ork_event_staff_category` | `event_staff_id`, `category` (the categories a staff member leads) | `2026-11-15-event-staff-category-leads.sql` |
| `ork_event_fees` | detail id, `admission_type`, `cost`, `sort_order` | `2026-03-19-add-event-fees.sql` |
| `ork_event_links` | detail id, `title`, `url`, `icon`, `sort_order` | `2026-05-19-add-event-links-table.sql` |
| `ork_event_rsvp` | detail id, `mundane_id`, `status` (`going` / `interested`), unique per (detail, player) | `2026-02-28-add-event-rsvp.sql` |
| `ork_attendance` | `attendance_id`, `mundane_id`, `class_id`, `date`, `park_id`, `kingdom_id`, `event_id`, `event_calendardetail_id`, `credits`, `entered_at`, `by_whom_id`, `entry_method`, `online` | `ork.sql`; `2026-05-31-attendance-entry-method.sql`; `2026-11-15-online-attendance.sql` |
| `ork_attendance_link` | QR / share sign-in links: `token`, `event_id`, detail id, `expires_at`, `revoked_at`, `online` | `2026-04-03-add-attendance-link.sql` |
| `ork_mundane_dietary` | one row per player: `is_anonymous`, `no_restrictions`, diet / restriction / allergen flags | `2026-05-25-mundane-dietary-preferences.sql` |
| `ork_mundane` | `persona`, `park_id`, `kingdom_id`, `waivered`, `has_image`, `has_heraldry` | `ork.sql` |
| `ork_tournament` | has `event_calendardetail_id`, but the UI is switched off (`// [TOURNAMENTS HIDDEN]` in `Controller_Event::detail`) | `ork.sql` |

Schedule categories are a fixed list in `EventPlanning::SCHEDULE_CATEGORIES`
(`system/lib/ork3/class.EventPlanning.php`), read through
`EventPlanning::ScheduleCategories()`: Administrative, Tournament, Battlegame, Arts and
Sciences, Class, Feast and Food, Court, Meeting, Roleplay and Quests, Other. Each carries
an icon and light/dark colours. **Feast is not a separate table**: a meal is a schedule
item whose `category` or `secondary_category` is `Feast and Food`
(`EventPlanning::isFeastItem`; `Controller_Event::detail` builds `MealList` the same way).

### 2.3 Readers that already exist

| Need | Call | Notes |
|------|------|-------|
| Occurrence bundle | `EventPlanning::GetOccurrencePageData($request)` via `Model_Event::get_occurrence_page_data(...)` | Returns `EventStatus`, `CreatorId`, `StaffCaps` (viewer's own), `StaffList`, `ScheduleList` (with `Leads`), `EventFees`, `ExternalLinks`, `AtPark`, `CalendarDetailCount`. **Enforces the draft gate** from the token. About ten queries |
| Occurrence row | `SearchService::CalendarDetail($detail_id)` via `Model_Attendance::get_eventdetail_info` | Dates, address, map, `Location` JSON, `EventType`, `AtParkId`. `Description` comes back `rawurlencode`d |
| Event row | `SearchService::Event(...)` via `Model_Attendance::get_event_info($event_id, true)` | Name, park, kingdom, heraldry and banner flags, `RsvpGoing` |
| My RSVP | `Model_Event::get_rsvp($detail_id, $uid)` | |
| RSVP counts | `Model_Event::get_rsvp_count($detail_id)`; `Event::GetRsvpCounts` | Public |
| RSVP names | `Event::GetRsvpList` | **Manage or attendance authority only** (`Event::_authorizeRsvpListViewer`) |
| Attendance list | `Report::AttendanceForEvent` via `Model_Attendance::get_attendance_for_event` | No auth. Returns far more than a roster needs (`a.*`) |
| My RSVPs still running | `Event::GetUpcomingRsvps` | Keeps an occurrence listed until its end **day**; no draft filter |
| Set / withdraw RSVP | `EventRsvpAjax/set`, `EventRsvpAjax/withdraw` (POST `EventCalendarDetailId`, `Status`) | Reusable as-is |
| Sign in by link | `SignIn/index/{token}` → `Attendance::UseAttendanceLink`; `Attendance::GetExistingSignin` | The only way a player signs themself in |
| Now / next | `EvBoardCore.nowNext(items, nowNaive, eventStart, eventEnd)` in `orkui/template/revised-frontend/script/event-board/evb-core.js` | Pure, DOM-free, covered by `tests/js/evb-core.nownext.test.js`. Reads the **device** clock; the board day runs 5:00am to 5:00am |
| Schedule as JSON | `EventEmbed/schedule/{event}/{detail}` | Public, published only, CORS `*`. No feast fields |
| Map link | `Controller_Event::detail` builds `MapLink` from the `Location` JSON | Logic is inline in the controller, not reusable yet |
| Forecast | `wx_coords_for_calendar_detail()`, `wx_forecast_for_coords()` in `system/lib/ork3/wx_safety_helpers.php` | Already used by the event page |
| Markdown | `ev_markdown()` at the top of `Eventnew_index.tpl` (Parsedown, safe mode) | Defined in the template, not shared |
| Own dietary profile | `Model_Player::get_dietary_preferences($mundane_id)` | |

### 2.4 Visibility rules in force today

These are the rules Event Mode has to respect. They are read off the code, not a policy
document.

- **Drafts.** An unpublished event is visible to the creator, ORK admins and occurrence
  staff only (`GetOccurrencePageData`; `EventPlanning::IsDraftBlockedForViewer`). Public
  listings filter `e.status IS NULL OR e.status = 'published'`.
- **Attendance roster.** Public. The Attendance tab of `Event/detail` renders persona,
  home park/kingdom and class for anyone, logged in or not.
- **RSVP names.** Staff only. Counts are public.
- **Staff list.** Public (persona and role). The capability flags are in the payload but
  only meaningful to managers.
- **Dietary.** Feast staff only, and a player's row is named only when
  `is_anonymous = 0` (`EventPlanning::fetchDietarySummary`).
- **Legal names, email, contact details.** Never shown on event surfaces. Persona only.
- **Arrival time.** `Live` deliberately strips `mundane_id` before sending recent
  sign-ins to the public dashboard (`controller.Live.php` header comment). The roster does
  not show `entered_at`.

### 2.5 Clocks

There is no time zone on an event, an occurrence or a park. `event_start`, `event_end`
and schedule times are **naive venue-local** datetimes.

- PHP runs `America/Chicago` (`date_default_timezone_set` in `config.*.php`).
- MySQL runs UTC. `CURDATE()` and `NOW()` are therefore wrong for "today" from 7pm
  Central. `Event::GetUpcomingRsvps` and `Live::stats` both carry a comment about this and
  pass a PHP-computed literal instead.
- "Is this occurrence over" is judged by end **day**, with a fallback to the start day
  when `event_end` is zero or earlier than the start (`Event::_isDetailEnded`,
  `Event::DefaultAttendanceDate`).
- The schedule board never builds a `Date` from a schedule time; it works in day strings
  and integer minutes and compares against the device's wall clock.

### 2.6 What is not there

- No service worker. `assets/site.webmanifest` has `"display": "browser"`. The session
  cookie is scoped to `/orkui/` (`Session::__construct`).
- No per-event announcements, notifications or messaging.
- No structured lodging, camping, vendor, merchant, parking or site-map data.
- No per-player saved agenda.
- No event-level waiver or rules document. `ork_mundane.waivered` is a per-player flag.
- A site-wide banner slot already exists three times over (DEV strip, survey, dues), each
  with its own dismiss path. There is also `#ork-offline-banner`, driven by
  `navigator.onLine`.
- "Banner" already names the event hero image (`EventAjax::banner`, `orkservice/Banner`,
  `tests/Integration/BannerTest.php`). This feature calls its strip the **Event Mode
  prompt** in code to keep the two apart.

---

## 3. Feature feasibility

**In scope — existing data only.**

| Feature | Data | Notes |
|---------|------|-------|
| Agenda by day | `ScheduleList` | Day chips, category filter, items grouped by time, multi-day items split per day as the event page does |
| Now and next | `ScheduleList` + device clock | `EvBoardCore.nowNext` unchanged |
| Item detail sheet | title, time, location, description, category, leads | |
| My duties | items whose `Leads` include the viewer; the viewer's `StaffList` row | "You're leading 3 things" |
| Feast | items where category or secondary category is `Feast and Food`: `Menu`, `Cost`, `Dietary`, `Allergens`, time, location | |
| My dietary profile | own `ork_mundane_dietary` row | Own data only, with a link to edit it on the profile |
| Staff directory | `StaffList`: persona, role, lead categories; link to profile | Capability flags are dropped |
| Who's here | `ork_attendance` for the occurrence | §7 |
| My status | signed in or not (own attendance row, class, credits); own RSVP; `waivered` | "Not signed in yet — scan the code at gate" |
| RSVP in place | `EventRsvpAjax/set`, `withdraw` | |
| Event info | name, dates, type, description (markdown), heraldry and hero banner | |
| Venue | address, at-park name, map link from `location`, `map_url` | Opens the device's maps app |
| Fees | `EventFees`, `price` | |
| Links | `ExternalLinks`, `url` / `url_name` | This is where organisers already put rules, waivers, site maps and Discord links |
| Counts | going, interested, signed in | |
| Weather | `wx_forecast_for_coords` for the event days | Second priority |
| Add to calendar | built on the device as an `.ics` file from the naive times | Whole event and single item. Floating time, no `TZID`, which is right for venue-local |
| Share | Web Share API with the `Event/detail` URL | |
| Pinned items | `localStorage` on the device | "My agenda" without a table. Does not follow the player to another device; say so in the UI |
| Switch occurrence / event | other candidates from the prompt query | When a player qualifies for more than one |

**Out of scope — needs data the ORK does not hold.**

| Feature | What is missing |
|---------|-----------------|
| Announcements, push notifications | An announcements table and a delivery channel |
| Lodging, camping, cabin assignments | No model. Lives in `description` or a link today |
| Vendors, merchants | No model |
| Site map image, parking | No upload slot beyond heraldry and hero banner |
| Tournament brackets and results | `ork_tournament` exists but is hidden and holds no brackets. Tournaments and battlegames appear as schedule categories |
| Court running order | `ork_court` links to an occurrence, but the planner is officer-only by design |
| Synced personal agenda, reminders | Needs a per-player table |
| Self check-in without a link | Deliberately not possible; sign-in goes through a staff-issued link |
| Attendee chat, photos, lost and found | No model |
| Event-specific waiver signing | Only the per-player `waivered` flag exists |

---

## 4. System shape

```
any ORK page (default.theme)
  └─ Event Mode prompt  ← Controller::__construct → Model_EventMode::prompt_for()
        │ tap                                         (session-memoised, §6)
        ▼
EventMode/index/{event}/{detail}        Controller_EventMode::index
  ├─ require_login (preview card when logged out)
  ├─ Model_EventMode::get_payload()  ── EventPlanning::GetOccurrencePageData  (draft gate)
  │                                  ── SearchService::CalendarDetail / Event
  │                                  ── EventMode::GetRoster / GetViewerStatus  (new SQL)
  └─ eventmode.theme + EventMode_index.tpl
        payload inlined as JSON → evm-core.js (pure) + evm-app.js (DOM)
              │ every 60s while visible
              ▼
EventModeAjax/snapshot/{event}/{detail}  → same payload shape, shared part cached 30s
EventModeAjax/dismiss                    → hides the prompt for this occurrence today
```

One document, all sections present in the DOM, tabs switched on the client. After first
paint nothing needs the network except the refresh poll.

---

## 5. Files

### 5.1 Why a new controller

`Controller_Event::__construct` runs `Model_Event::get_event_details()` — `GetEvent`,
`GetEventDetails` and a `Search_Event` — on every request and builds the breadcrumb menu
from the result. `detail()` then loads the same event again. Event Mode is the page most
likely to be opened on a weak connection in a field; it should not pay for that twice.
A new controller also keeps the model auto-binding simple (`Model_EventMode`) and leaves
`controller.Event.php` (770 lines) alone.

`Event/mode/{event_id}[/{detail_id}]` stays as a one-line redirect action on
`Controller_Event` so the URL in the brief works. It costs one constructor pass per
redirect; nothing links to it internally.

### 5.2 New files

| File | Contents |
|------|----------|
| `system/lib/ork3/class.EventMode.php` | `class EventMode extends Ork3`. All new SQL. No-argument constructor (required by `startup.php`). **Not** added to the JSON gateway allow-list and no `orkservice/EventMode/` directory |
| `orkui/model/model.EventMode.php` | `Model_EventMode`. Composes existing model calls with the domain class; shapes and whitelists the payload |
| `orkui/controller/controller.EventMode.php` | `Controller_EventMode::index($p = null)` |
| `orkui/controller/controller.EventModeAjax.php` | `Controller_EventModeAjax::snapshot($p = null)`, `dismiss()`. The `Ajax` suffix is what keeps the survey lookup and the prompt lookup off JSON responses |
| `orkui/template/default/eventmode.theme` | Minimal document shell (§5.4) |
| `orkui/template/revised-frontend/EventMode_index.tpl` | App bar, sections, bottom tab bar, inline payload |
| `orkui/template/revised-frontend/_event_mode_prompt.tpl` | The prompt strip, included by `default.theme` |
| `orkui/template/revised-frontend/style/event-mode.css` | Prefix `evm-`. Component tokens `--evm-*` on top of `tokens.css`; dark mode through `html[data-theme="dark"]` as elsewhere |
| `orkui/template/revised-frontend/script/event-mode/evm-core.js` | Pure logic, UMD like `evb-core.js` so `node --test` can load it |
| `orkui/template/revised-frontend/script/event-mode/evm-app.js` | DOM, tabs, polling, RSVP, pins, `.ics`. No jQuery |

### 5.3 Files changed

| File | Change |
|------|--------|
| `system/lib/system/class.Controller.php` | Set `$this->data['EventModePrompt']` beside `SurveyBanner`; add `event_mode_prompt()` and `bust_event_mode_prompt_cache()` in the shape of `survey_surfaces()` / `bust_survey_banner_cache()` |
| `orkui/template/default/default.theme` | Include `_event_mode_prompt.tpl`; skip the survey banner when the prompt renders (D7) |
| `orkui/controller/controller.Event.php` | `mode($p = null)` redirect. Optionally an "Enter Event Mode" button on the event page |
| `orkui/controller/controller.SignIn.php` | After a successful **event-scoped** sign-in, bust the prompt cache and redirect to Event Mode instead of the profile. Park sign-ins are unchanged |
| `orkui/controller/controller.EventRsvpAjax.php` | Bust the prompt cache in `set` and `withdraw` |
| `orkui/template/revised-frontend/Eventnew_index.tpl` | Only if the "Enter Event Mode" button is wanted there |

`evb-core.js` is loaded by Event Mode unchanged. It is 2,400 lines, most of it the entry
grammar; if weight matters, `nowNext` and its helpers can be split into their own file
later. Do not fork the logic.

### 5.4 The shell

`Controller_EventMode::index` sets `$this->settings->theme_template = 'eventmode'` and
the view wraps the page in `orkui/template/default/eventmode.theme` instead of
`default.theme`. The framework already supports this; nothing in `class.View.php` changes.

Reasons for a separate shell: Event Mode has its own top bar and a fixed bottom tab bar;
the site nav, breadcrumb menu, survey and dues banners, What's New modal and footer all
get in the way; and `default.theme` is 1,366 lines of inline script that a phone on one
bar of signal does not need.

The cost is that `eventmode.theme` must repeat the parts of `default.theme` that are
site policy. It must carry:

- the `ork_theme` / `data-theme` bootstrap script (first thing in `<head>`),
- `<meta name="viewport">`, favicons, the manifest link, `noindex`,
- `tokens.css` and `orkui.css` (or only `tokens.css` if the design avoids `orkui.css` classes),
- Font Awesome and the body font, the `ork-dyslexia-font` body class and Lexend when `ViewerDyslexiaFonts` is set,
- Google Tag Manager, gtag and Cloudflare analytics,
- the DEV / STAGING strip (`$ork_env_label` logic),
- an offline indicator.

It must not carry the What's New modal: a player entering Event Mode at gate should not
be met by release notes. `ShowWhatsNew` is untouched, so the modal appears on their next
ordinary page.

A unit test reads `eventmode.theme` as text and asserts each item on the list is present,
so the two shells cannot drift silently (§10).

Fallback if the owner prefers one shell (D2): render through `default.theme`, add a
`body.evm-active` class, and hide the nav and banners in CSS. Less to maintain, but the
page keeps the weight and the What's New modal has to be suppressed by a flag.

---

## 6. The prompt

### 6.1 When it shows

For the logged-in viewer, an occurrence is a candidate when the event is published and
either holds, on a day the occurrence is running:

1. **Signed in** — the viewer has an `ork_attendance` row with that
   `event_calendardetail_id`.
2. **RSVPd** — the viewer has an `ork_event_rsvp` row for it, `going` or `interested` (D4).

"Running" is a day test, the same one the rest of the code uses: first day =
`DATE(event_start)`; last day = `DATE(event_end)` when `event_end >= event_start`, else
the first day. The occurrence is running when `first day <= today <= last day`, and also
until 5:00am on the day after the last day, to match the schedule board's day and cover
the last night.

This is one pure static function, `EventMode::IsRunning(?string $start, ?string $end,
string $now): bool`, so it can be unit-tested with no database and so the prompt, the page
header state ("Upcoming / Live / Ended") and the tests agree.

Not a trigger: a sign-in at a **park** day. Not a trigger: an attendance row whose
occurrence has ended — "signed in" means signed in at something still going on.

### 6.2 Query

One query on a cache miss, in `EventMode::GetActiveOccurrencesForPlayer(['MundaneId' => …])`:

```sql
SELECT cd.event_calendardetail_id, cd.event_id, e.name, cd.event_start, cd.event_end,
       MAX(src.signed_in) AS signed_in, MAX(src.rsvp) AS rsvp
FROM (
    SELECT event_calendardetail_id, 1 AS signed_in, 0 AS rsvp
      FROM ork_attendance
     WHERE mundane_id = :uid AND event_calendardetail_id > 0 AND date >= :floor
    UNION ALL
    SELECT event_calendardetail_id, 0, 1
      FROM ork_event_rsvp
     WHERE mundane_id = :uid
) src
JOIN ork_event_calendardetail cd ON cd.event_calendardetail_id = src.event_calendardetail_id
JOIN ork_event e ON e.event_id = cd.event_id
WHERE (e.status IS NULL OR e.status = 'published')
  AND DATE(cd.event_start) <= :window_end
  AND DATE(CASE WHEN cd.event_end >= cd.event_start THEN cd.event_end ELSE cd.event_start END) >= :window_start
GROUP BY cd.event_calendardetail_id
```

- `:window_start`, `:window_end` and `:floor` are **PHP-computed literals**
  (`date('Y-m-d', …)`), never `CURDATE()` or `NOW()` (§2.5). The window is yesterday to
  tomorrow; `IsRunning` then makes the exact call in PHP. `:floor` is today minus 62 days,
  the longest board `evb-core.js` will draw (`MAX_DAYS`).
- Both branches are index lookups by player: `ork_attendance.mundane_id_2` and
  `ork_event_rsvp.mundane_id`. A player has at most a few thousand attendance rows and a
  handful of RSVPs. No new index.
- Values are cast with `(int)`; the handle is `Clear()`ed first
  (`tests/Unit/DataSetClearLintTest.php` enforces this for every `DataSet()` in the domain
  layer).

`EventMode::PickPrompt(array $candidates, string $now): ?array` (pure) keeps the running
ones and orders them: signed in before RSVP-only, then latest start. The first is the
prompt; the rest feed the in-app occurrence switcher.

### 6.3 Where it is computed, and how often

In `Controller::__construct`, next to the survey banner, under the same guard:
logged in, and the controller class does not end in `Ajax`. Also skipped for
`Controller_EventMode` itself.

Memoised in the session exactly like `survey_surfaces()`: key `event_mode_prompt_cache`,
holding `uid`, `at` and the candidate list, TTL **120 seconds**. So a logged-in player
costs at most one small query every two minutes, and nothing on a hit.

Busted by the viewer's own actions, so those are instant: `EventRsvpAjax::set` /
`withdraw`, and a successful `SignIn::index` POST. A sign-in entered **for** the player
by staff (`EventAjax::add_attendance`) happens in someone else's session; the TTL covers
it, so the prompt appears within two minutes of being signed in at gate. That delay is
acceptable and avoids a cross-session invalidation mechanism.

`$this->data['EventModePrompt']` is `null` or:

```php
['EventId' => int, 'DetailId' => int, 'Name' => string, 'Reason' => 'signed_in'|'rsvp',
 'Start' => 'Y-m-d H:i', 'End' => 'Y-m-d H:i', 'Visible' => bool, 'Key' => '{detail}:{Y-m-d}',
 'More' => int]
```

### 6.4 Venue time versus server time

The server's "today" is Central. For most Amtgard events the day test is right to within
an hour or two at midnight. For a venue many zones away it can be wrong for several
hours.

Rule: **either clock may turn the prompt on; neither turns it off.**

- The server renders the prompt visible when `IsRunning` is true on the server clock.
- For a candidate inside the yesterday-to-tomorrow window that is not running on the
  server clock, the server renders the strip with the `hidden` attribute and
  `data-start` / `data-end`. A few lines of inline script un-hide it when the **device's**
  local date says the occurrence is running (`EvmCore.isRunning`, the JavaScript twin of
  `EventMode::IsRunning`).

In the common case the strip is in the HTML and there is no layout shift. A player
standing at the event has a phone on venue time, which is the clock that matters.

Inside Event Mode, "now" and "next" always come from the device clock through
`EvBoardCore.nowNext`. The server never decides what is on now.

### 6.5 Dismissal

An `×` on the strip posts to `EventModeAjax/dismiss` with the `Key`. It is stored in the
session (`event_mode_prompt_dismissed`), the pattern `DuesAjax::dismiss` uses. Because the
key includes the date, the prompt returns the next day of a multi-day event, and a new
login shows it again. No table.

Event Mode is never entered automatically. "Exit" in the app bar goes to
`Event/detail/{event}/{detail}`.

### 6.6 Copy and markup

Text: `It's time for {event name} — enter Event Mode`. The event name is
`htmlspecialchars`-escaped; names are organiser-typed. The whole strip is one link with a
44px minimum touch target, following the sizes the survey banner already uses
(`#ork-survey-banner .svb-cta`), with a separate dismiss button. `role="status"`.

---

## 7. Who's Here and other privacy

**Roster source.** Attendance only: players with an `ork_attendance` row for the
occurrence. New method `EventMode::GetRoster(['EventCalendarDetailId' => …])`, because
`Report::AttendanceForEvent` selects `a.*` and returns entry metadata a roster should not
carry.

```sql
SELECT a.mundane_id, m.persona, m.has_image, m.has_heraldry,
       p.abbreviation AS park_abbr, p.name AS park_name, k.abbreviation AS kingdom_abbr,
       MAX(a.date) AS last_date, MIN(a.online) AS online_only,
       SUBSTRING_INDEX(GROUP_CONCAT(c.name ORDER BY a.date DESC), ',', 1) AS class_name
FROM ork_attendance a
JOIN ork_mundane m ON m.mundane_id = a.mundane_id
LEFT JOIN ork_park p ON p.park_id = m.park_id
LEFT JOIN ork_kingdom k ON k.kingdom_id = m.kingdom_id
LEFT JOIN ork_class c ON c.class_id = a.class_id
WHERE a.event_calendardetail_id = :detail
GROUP BY a.mundane_id
ORDER BY m.persona
```

One row per player however many days they signed in (the unique key on `ork_attendance`
includes `date`, so a three-day event can hold three rows per player).

**Fields sent to the browser**, and only these: `MundaneId` (for the profile link),
`Persona`, `ParkAbbr`, `ParkName`, `KingdomAbbr`, `ClassName`, `Today` (signed in on the
current day), `Online`, `IsStaff`, `IsMe`. `Model_EventMode` builds each row from an
explicit key list; an integration test asserts the key set, so adding a column to the
query cannot leak it.

**Not sent:** legal names, email, `entered_at`, `by_whom_id`, `entry_method`, credits,
dues, `waivered` (except the viewer's own), anything from `ork_mundane_dietary` (except
the viewer's own).

**Audience (D5).** Event Mode requires login, so the roster is seen by logged-in players
only — narrower than the public Attendance tab, never wider. No arrival times and no
"just arrived" feed with names: the count may tick up, the list stays alphabetical. This
follows the line `Live` drew when it stripped identity from recent sign-ins.

**RSVPs (D6).** Players see `going` and `interested` counts and their own status. The
name list stays behind `Event::_authorizeRsvpListViewer`. Event Mode does not call
`GetRsvpList`.

**Staff.** Persona, role name, lead categories. `CanManage`, `CanAttendance`,
`CanSchedule`, `CanFeast` and `EventStaffId` are removed in `Model_EventMode`. The
viewer's own capabilities (`StaffCaps`) are kept, server-side, only to decide whether to
show a "Manage this event" link back to `Event/detail`.

**Feast.** Menu, cost, dietary and allergen notes are what the organiser published on the
schedule item. `IncludeDietary` is always false in Event Mode's call to
`GetOccurrencePageData`; the per-player dietary summary stays on the staff page.

**Drafts.** Not re-implemented. `Model_EventMode` passes the session token to
`GetOccurrencePageData`, which returns `NoAuthorization` for a draft the viewer may not
see; the controller then redirects to `Event/detail/…`, which already renders the right
refusal. Drafts never produce a prompt (the query filters on `status`).

**Gateway.** `EventMode` is not registered with the JSON gateway, so
`GetActiveOccurrencesForPlayer` (which takes a `MundaneId`, not a token) cannot be called
from outside to learn where another player is. If it is ever exposed, it must take a
token and resolve the player from it.

---

## 8. Page, payload and refresh

### 8.1 `Controller_EventMode::index($p)`

1. Parse `{event_id}/{detail_id}` with the same digit-stripping as `Controller_Event::detail`.
2. `require_login('EventMode/index/…', $preview)` with a preview card (event name, dates,
   heraldry) so a shared link unfurls properly and a logged-out player lands back here
   after login.
3. Missing or foreign detail id → `Model_Event::get_default_occurrence_id` and redirect to
   the canonical URL, as `detail()` does. Unknown event → redirect to `UIR`.
4. `Model_EventMode::get_payload($event_id, $detail_id, $uid, $token)`. Draft refusal →
   redirect to `Event/detail/…`.
5. `theme_template = 'eventmode'`, `template = '../revised-frontend/EventMode_index.tpl'`,
   `no_index = true`, `page_title` = event name.

No POST handling. Writes go through the existing Ajax endpoints.

### 8.2 Payload

```
event     { id, detailId, name, type, start, end, descriptionHtml, heraldryUrl, bannerUrl,
            kingdom {id, name}, park {id, name}, detailUrl }
venue     { name, address, city, province, postalCode, mapLink, mapUrl, mapUrlName }
schedule  [ { id, title, start, end, location, description, category, secondaryCategory,
              menu, cost, dietary, allergens, leads: [ {id, persona} ] } ]
categories{ name: { icon, color, bg, colorDark, bgDark } }      // ScheduleCategories()
staff     [ { id, persona, role, leadCategories } ]
fees      [ { type, cost } ]
links     [ { title, url, icon } ]
counts    { going, interested, here, hereToday }
roster    [ … §7 … ]
me        { id, rsvp, signedIn, signedInToday, className, waivered, isStaff, canManage }
others    [ { eventId, detailId, name } ]                        // switcher
rev       string                                                 // changes when shared data changes
```

Times stay naive strings (`Y-m-d H:i`), as the board expects. The description is rendered
to HTML on the server with Parsedown in safe mode; `ev_markdown()` should move out of
`Eventnew_index.tpl` into `system/lib/ork3/common.php` so both pages share one
definition. Link URLs are emitted only when they start with `http://` or `https://`.

Inlined as `<script type="application/json" id="evm-data">` with `JSON_HEX_TAG |
JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE`, the flags
`Eventnew_index.tpl` uses for its inline data.

`meals` and `myDuties` are not separate keys: `evm-core.js` derives them from `schedule`,
so there is one source and the filter is tested in JavaScript.

### 8.3 Caching and refresh

The payload has a **shared** part (everything except `me` and the `IsMe` flag) and a
**personal** part.

- Shared part: `Ghettocache`, key from the detail id, TTL 30 seconds, the pattern
  `Live::stats` uses (`Ork3::$Lib->ghettocache->key/get/cache`). Published events only; a
  draft is never cached, so a cached copy can never be served past the draft gate. At a
  300-person event with everyone polling, the origin runs the dozen queries twice a
  minute, not three hundred times.
- Personal part: two indexed lookups per request (own RSVP, own attendance), not cached.
- `rev` is a hash of the shared part. `EventModeAjax/snapshot` returns only
  `{rev, counts, me}` when the client's `rev` still matches, and the full payload when it
  does not.

`EventModeAjax::snapshot` calls `session_write_close()` before doing any work (as
`SurveyAjax::results` does) so a slow poll never blocks the player's next tap. It returns
`{status: 5}` when the session has gone, and the client shows "Log in again" instead of
looping.

The client polls every 60 seconds while `document.visibilityState === 'visible'`, with
backoff after a failure, and refreshes once on `visibilitychange` and on `online`. No
WebSockets, no server-sent events.

Staff edits to the schedule reach attendees within about 90 seconds (30s cache + 60s
poll). That is fast enough for "court moved to 7pm" and needs no cache-busting hook in
`EventPlanning`.

### 8.4 Client structure

- `evm-core.js` — pure: `isRunning`, `groupByDay`, `meals`, `myDuties`, `filterRoster`,
  `buildIcs`, `eventState` (upcoming / live / ended), `mergeSnapshot`. Depends on
  `EvBoardCore` for time arithmetic and `nowNext`.
- `evm-app.js` — reads `#evm-data`, renders sections, owns tab state in the URL hash
  (`#agenda`, `#feast`, `#people`, `#info`, `#me`) so the back button and shared links
  work, runs the poll, the RSVP buttons, pins and the offline line.
- Sections are rendered on the server for first paint (works without JavaScript, readable
  in a weak-signal partial load); JavaScript enhances and re-renders on refresh.

Mobile rules for the designer, taken from what the codebase already does: 44px touch
targets; `env(safe-area-inset-bottom)` on the tab bar; no hover-only affordances
(`data-tip` tooltips do not exist on touch); dark mode by `html[data-theme="dark"]`;
honour `prefers-reduced-motion`; the layout is designed at 360px and capped at about
560px, centred, on larger screens.

---

## 9. Offline and PWA

Field events have bad signal. v1 handles that without a service worker:

1. **Everything in one document.** After load, every tab works with no network.
2. **Snapshot.** Each successful payload is written to `localStorage` under
   `evm:{detailId}`. When a poll fails, the app keeps the data it has and shows
   "Updated 2:32pm · offline", driven by `navigator.onLine` as `#ork-offline-banner` is.
3. **Pins** live in `localStorage` and need no network.
4. **Add to calendar** puts the agenda in the phone's own calendar, which is the real
   offline copy.

What v1 does not do: open Event Mode cold with no connection. That needs a service
worker, and one is deferred on purpose (D8):

- the session cookie is scoped to `/orkui/`, so a worker would have to be served from
  there and would sit in front of **every** ORK page, not only Event Mode;
- it would be caching authenticated HTML, which must be cleared on logout and on
  "session replaced";
- a stale worker is hard to recall, and the ORK ships no build step or versioned asset
  manifest to drive cache invalidation.

If it is taken on later: a worker registered only from `eventmode.theme`, that handles
only `Route=EventMode/` navigations and the `event-mode` assets, network-first with
fallback to cache, and unregisters itself on logout. `site.webmanifest` stays
`"display": "browser"` for now; an installable Event Mode is a separate decision.

---

## 10. Testing

Follow the existing split: PHPUnit unit and integration suites (`phpunit.xml.dist`,
bootstrap `tests/bootstrap.php`, integration tests skip when `ork3_test_db_available()` is
false), `node --test` for pure JavaScript (`npm run test:js`), Playwright for flows.

**Unit — `tests/Unit/`**

| Test | Pins |
|------|------|
| `EventModeRunningTest` | `EventMode::IsRunning`: first day, last day, the 5am tail, zero `event_end`, `event_end` before start, single-day, day before, day after |
| `EventModePickPromptTest` | `EventMode::PickPrompt`: signed-in beats RSVP, ordering, `More`, nothing running → null |
| `EventModeThemeTest` | `eventmode.theme` contains each item on the §5.4 list, and not the What's New modal |
| `EventModeRouteTest` | `Controller_EventMode::index`, `Controller_EventModeAjax::snapshot` / `dismiss` and `Controller_Event::mode` have no required parameters (the `HttpRouteHardeningTest` pattern) |
| existing `DataSetClearLintTest`, `JsonServerExposureTest`, `TokenGatedCallSiteTest` | Must stay green; the first applies to `class.EventMode.php` automatically |

**Integration — `tests/Integration/`**, using `EventPlanningFixture`
(`createPublishedEventOn`, `insertRsvp`, `insertStaff`, `insertScheduleAt`,
`setScheduleMeal`, `insertScheduleLead`, `insertFee`, `insertLink`, `setDetailEnd`,
`trackAttendance`) and `AttendanceFixture` (`createPublishedEventAt`, `insertEventLink`).
The fixture needs one small addition: insert an event attendance row for a given date.

| Test | Pins |
|------|------|
| `EventModeActiveOccurrencesTest` | RSVP today → candidate; `interested` counts; signed in → candidate; draft → none; ended yesterday → none; starts tomorrow → in window but not running; park-day sign-in → none; another player's rows → none |
| `EventModeRosterTest` | One row per player across several days; `Today`; `Online`; staff flag; **exact key set** of a roster row |
| `EventModePayloadTest` | Staff capability flags absent; meals carry menu fields; draft + stranger → refused; draft + creator → allowed; `rev` changes when a schedule item changes and not when `me` changes |
| `EventModePromptCacheTest` | Second call inside the TTL runs no query; bust makes the next call recompute; a different `uid` in the cache slot is ignored |

**JavaScript — `tests/js/evm-core.*.test.js`**: `isRunning` against the same table as
the PHP test (the two must agree), `groupByDay` across midnight, `meals`, `myDuties`,
`buildIcs` output (floating times, escaping of commas and newlines, line folding),
`mergeSnapshot`.

**End to end — `tests/e2e/event-mode.spec.ts`**, phone viewport: prompt appears for a
player with an RSVP today; tapping it opens Event Mode; each tab renders; RSVP toggles;
dismiss hides the prompt and it stays hidden on the next page; exit returns to the event
page; logged-out visit shows the preview card. `tests/e2e/README.md` notes that event
flows are blocked on a stable seeded event; this spec has the same dependency, so it
should create its event through the UI or a seeding script, not assume an id.

**Visual baselines.** `tools/fuzzy-validator` holds baselines for authenticated pages. The
`default.theme` change emits nothing when there is no prompt, so baselines should not
move; confirm with `npm run fuzz:validate` before merge.

---

## 11. Risks

| Risk | Why it matters | Mitigation |
|------|----------------|------------|
| A query on every page for every logged-in player | The base controller runs site-wide | Session memo, 120s TTL, one indexed query, skipped on Ajax. Same shape as the survey banner, which is heavier |
| Wrong "today" at venues far from Central | Prompt missing or lingering | Day-level test, ±1 day server window, device clock may turn it on (§6.4), 5am tail |
| Prompt lags a staff-entered sign-in by up to two minutes | First impression at gate | Self sign-in by link is instant (cache bust + redirect into Event Mode). Document the lag for the staff-entered path |
| Roster leaks a field | Privacy | Dedicated query, explicit key list in the model, key-set assertion in a test, class kept off the JSON gateway |
| Draft shown through cache | Privacy | Drafts never cached; gate reused from `GetOccurrencePageData`, not rewritten |
| `eventmode.theme` drifts from `default.theme` | Analytics, dark mode or accessibility fonts silently missing | `EventModeThemeTest`; the shell is small |
| Banner pile-up on phones | DEV strip + prompt + survey + dues is four strips | Survey banner yields to the prompt (D7); dues banner sits below the nav |
| Poll load at a large event | 300 phones × 1 request/min | 30s shared cache, `rev` short-circuit, visibility-gated polling, `session_write_close` |
| `evb-core.js` weight on mobile | ~2,400 lines to get `nowNext` | Accept for v1 (cached, versioned); split later without forking |
| Organiser markdown and links | XSS | Parsedown safe mode on the server; scheme check on URLs; `JSON_HEX_*` on inline data; `textContent` in client rendering |
| Stale session on a poll | Non-Ajax-listed controllers redirect to Login on a replaced session, and `fetch` would follow it to HTML | `snapshot` checks the session itself and returns `{status: 5}`; the client handles non-JSON as "log in again". Do **not** add the class to `$_skipTokenCheck` without that check |
| Player at two events at once (RSVPd to overlapping occurrences) | Which one is "the" event | Deterministic pick, `More` count, switcher in the app |
| Online attendance | A player signed in to an online event sees "enter Event Mode" | Correct behaviour; roster marks `Online`. No special case |
| Scope creep toward announcements and lodging | Both are the obvious next asks and both need tables | Listed as out of scope in §3; organisers use Links and Description today, and Event Mode surfaces both prominently |

---

## 12. Sequence and hand-off

A build order in which each step is shippable and testable on its own:

1. `class.EventMode.php` pure functions and queries, with unit and integration tests.
2. `Model_EventMode::get_payload` and `Controller_EventMode::index` with a plain
   server-rendered page inside `eventmode.theme`. Reachable by URL only.
3. `evm-core.js`, `evm-app.js`, `event-mode.css`: tabs, now/next, roster filter, pins,
   `.ics`.
4. `EventModeAjax/snapshot` and polling.
5. The prompt: base controller hook, `_event_mode_prompt.tpl`, `default.theme` include,
   dismiss, cache busts in `SignIn` and `EventRsvpAjax`.
6. `Event/mode` alias, "Enter Event Mode" button on the event page, sign-in redirect.
7. Playwright spec; fuzzy-validator check.

Step 5 is the only one that touches every page, so it goes after the page it links to is
solid.

For the design and plan stages, repo convention is a dated spec in
`docs/superpowers/specs/YYYY-MM-DD-<topic>-design.md` (Intent, Goals, Non-goals,
Anti-goals) and a dated plan in `docs/superpowers/plans/`. Release notes are added to
`orkui/whats_new_content.php` as items under a release entry, with `WHATS_NEW_VERSION`
and `ORK_VERSION` bumped together; that is a release decision and is not part of this
feature's code changes unless the owner says which release it ships in.
