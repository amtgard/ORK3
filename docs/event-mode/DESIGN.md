# Event Mode — Design

Date: 2026-12-18 · Status: design, ready to build · Base: `65e45f6`
Reads with: [`ARCHITECTURE.md`](ARCHITECTURE.md) (data, routes, privacy) and
[`BUILD_PLAN.md`](BUILD_PLAN.md) (tasks).

This is the screen-by-screen spec. Where it narrows or adjusts the architecture, §0 lists
the change and the reason. Everything else in the architecture stands, including its
defaults D1–D9.

---

## 0. Changes to the architecture

Each one was checked against the code at the base commit.

| # | Architecture says | Design does | Why |
|---|---|---|---|
| C1 | Payload keys in camelCase (`event`, `schedule[].title`, …) | **PascalCase throughout** (`Event`, `Schedule[].Title`, `StartTime`, …) | `EvBoardCore.nowNext`, `span`, `segments` and `isOngoing` read `Title`, `Category`, `StartTime`, `EndTime` (`evb-core.js` `span()`, `nowNext()`). `EventPlanning::fetchScheduleList` already returns those keys. PascalCase means schedule rows pass through with no adapter, and it matches every other ORK PHP→JS payload |
| C2 | Tabs `#agenda #feast #people #info #me` | Tabs **`#today #agenda #feast #people #info`**; `#me` is an alias for `#today` | Every attendee app (Whova, Sched, Eventbrite) opens on a home/"Today" screen that answers "what's on now and what do I need to do". "Me" alone is too thin for a tab: its content (sign-in, RSVP, duties, pins) *is* the Today screen |
| C3 | Roster row has `Today` and `IsMe`; counts have `HereToday` | Roster row has **`LastDate`** (`Y-m-d`, no time); no `IsMe`; client derives "here today" and "you" | `Today` depends on whose clock (§2.5 of the architecture): the device clock is the one that matters at the venue. `IsMe` is personal and would break the shared 30s cache. A date carries no arrival time, so the privacy line holds |
| C4 | Move `ev_markdown()` into `common.php` | Add a **new** `ork_markdown_safe()` to `common.php`; leave `Eventnew_index.tpl` alone | A same-named function in both places is a fatal "cannot redeclare". A new name needs no edit to the 1,000-line event template; consolidating is a later cleanup |
| C5 | Snapshot key `evm:{detailId}` | `evm:snap:{detailId}` and `evm:pins:{detailId}` | Two keys per occurrence; a namespace keeps them apart |
| C6 | `EventModeAjax` stays off `$_skipTokenCheck` unless it checks the session itself | It **goes on** the list **and** checks the session itself with `ValidateSessionByToken` | Off the list, a replaced session makes the base constructor `Location:`-redirect the poll to the Login HTML. On the list with its own check, the poll gets `{"status":5}` and the UI says "Log in again" |
| C7 | Cached shared part served for published events | On a cache **hit**, re-read `ork_event.status` (one indexed row) before serving | An event unpublished inside the 30s window must not be served from cache past the draft gate |
| C8 | Dismissed key is a single session value | Session holds a **list** of dismissed keys (max 20, newest kept) | A player with two qualifying events dismissing one must not un-dismiss the other |

---

## 1. Principles

1. **One thumb, one glance.** Every primary action is reachable in the bottom half of a
   360×640 screen. The Today screen answers "what's on, what's next, am I signed in"
   without scrolling.
2. **Works on one bar.** First paint is server-rendered and complete. Tabs switch with
   no network. The refresh poll is the only request after load.
3. **Event-branded, ORK-familiar.** ORK tokens, fonts and dark mode; the event's
   banner/heraldry carries the identity. The event accent is teal, the colour the ORK
   already uses for events (`--ev-accent: #0891b2`, `--ork-teal-accent`).
4. **Respect the privacy line.** Persona only, no arrival times, no RSVP names, no other
   player's dietary data (architecture §7).
5. **Honest about the device.** Pins and the offline copy live on this phone; the UI
   says so.

---

## 2. Information architecture

```
Event Mode (eventmode.theme)
├── App bar ─ Exit · {Event name} · state pill · ⋯ menu
├── Status line ─ "Updated 2:32p" / "Offline · showing 2:32p" / "Log in again"
├── Sections (one visible at a time)
│   ├── Today    #today   home: hero, my status, now, next, duties, pinned, next meal, counts
│   ├── Agenda   #agenda  day chips, search, category chips, time-grouped list, item sheet
│   ├── Feast    #feast   meals by day, menu, dietary/allergen notes, my dietary profile
│   ├── People   #people  segmented: Who's Here | Staff
│   └── Info     #info    about, when, where, admission, links, host, actions
├── Item sheet ─ bottom sheet for one schedule item (from any list)
└── Bottom tab bar ─ Today · Agenda · Feast · People · Info
```

`⋯` menu items, in order: **Share event**, **Add event to calendar**, **Switch event**
(only when `Others` is non-empty), **Open full event page**, **Manage event** (only when
`Me.CanManage`), **Exit Event Mode**.

Tab order and labels never change. A tab with nothing in it (no meals, no staff) shows
an empty state rather than disappearing, so the bar is stable muscle memory.

Deep links: `EventMode/index/{event}/{detail}#agenda`, `…#feast`, etc. An item sheet is
`#agenda/item-{EventScheduleId}` (back button closes it). Unknown hash → `#today`.

---

## 3. Visual language

### 3.1 Tokens

Event Mode loads `default/style/tokens.css` and `default/style/orkui.css` (both are
already in every phone's cache from normal ORK browsing) and then
`revised-frontend/style/event-mode.css`. All Event Mode rules are scoped under
`body.evm-body` so `orkui.css` globals cannot leak in and Event Mode rules cannot leak
out.

Component tokens, defined on `body.evm-body`:

| Token | Light | Dark (`html[data-theme="dark"] body.evm-body`) | Source |
|---|---|---|---|
| `--evm-ground` | `var(--ork-bg)` `#e9edf2` | `var(--ork-bg)` `#1a202c` | orkui.css |
| `--evm-card` | `var(--ork-card-bg)` `#fff` | `#2d3748` | orkui.css |
| `--evm-inset` | `var(--ork-bg-inset)` | same token | orkui.css |
| `--evm-text` | `var(--ork-text)` `#2d3748` | `#e2e8f0` | orkui.css |
| `--evm-text-2` | `var(--ork-text-secondary)` | same token | orkui.css |
| `--evm-muted` | `var(--ork-text-muted)` `#718096` | `#a0aec0` | orkui.css |
| `--evm-border` | `var(--ork-border)` | same token | orkui.css |
| `--evm-divider` | `var(--ork-divider)` | same token | orkui.css |
| `--evm-link` | `var(--ork-link)` | same token | orkui.css |
| `--evm-accent` | `var(--ork-teal-accent)` `#0891b2` | `#4fd1c5` | tokens.css |
| `--evm-accent-solid` | `#0e7490` | `#0e7490` | new; white text on it is 5.4:1 in both modes |
| `--evm-accent-soft` | `#ecfeff` | `#083344` | new; selected chip / now-row fill |
| `--evm-bar-bg` | `var(--ork-bg-dark)` `#2d3748` | `#171c26` | tokens.css; app bar matches the ORK nav |
| `--evm-bar-text` | `var(--ork-text-light)` `#e2e8f0` | same | tokens.css |
| `--evm-now-bg` / `--evm-now-text` | `var(--ork-badge-green-bg)` / `-text` | dark badge pair | orkui.css |
| `--evm-warn-bg` / `-border` / `-text` | `var(--ork-alert-warning-*)` | dark alert set | orkui.css |
| `--evm-danger` | `var(--ork-red-danger)` | same | tokens.css |
| `--evm-radius` | `var(--ork-radius-xl)` 10px | | tokens.css |
| `--evm-radius-sm` | `var(--ork-radius-md)` 6px | | tokens.css |
| `--evm-shadow` | `var(--ork-shadow-card)` | dark value from tokens.css | tokens.css |
| `--evm-tap` | `44px` | | survey banner precedent |
| `--evm-appbar-h` | `56px` | | |
| `--evm-tabbar-h` | `60px` (+ `env(safe-area-inset-bottom)`) | | |
| `--evm-maxw` | `560px` | | architecture §8.4 |

Do not introduce new hex colours outside this table and the category colours.

### 3.2 Type

Body font is the site's (`Open Sans` via the Google Fonts link, falling back to
`--ork-font-body`); `body.ork-dyslexia-font` switches to Lexend exactly as on other
pages. The ORK desktop base of 13px is too small for a phone held at arm's length, so
Event Mode uses its own scale:

| Role | Size / weight / line-height |
|---|---|
| App bar title | 17px / 700 / 1.2, one line, ellipsis |
| Section title (h2) | 20px / 700 / 1.25 |
| Card title (h3) | 16px / 700 / 1.3 |
| Body | 15px / 400 / 1.45 |
| Secondary / meta | 13px / 400 / 1.35, `--evm-muted` |
| Time-group header | 13px / 700 / uppercase, letter-spacing .04em |
| Tab label | 11px / 600 |
| Badge / pill | 12px / 700 |

All sizes in `rem` off a 16px root so browser text-size settings scale them.

### 3.3 Category colours

From `EventPlanning::ScheduleCategories()` via the payload's `Categories` map. Use:

- `Color` (light) / `ColorDark` (dark) for the **4px left bar** and the **icon** only —
  non-text, needs 3:1 against the card, which they meet.
- `Bold` (light) / `ColorDark` (dark) for **chip text**, on `Bg` / `BgDark`. Do not
  put `Color` as text on `Bg` (Tournament `#b8860b` on `#fffde7` is under 3:1).
- Category icon is `Icon` (Font Awesome 7 `fa-solid` name, e.g. `fa-utensils`).

### 3.4 Iconography

Font Awesome 7 (already on every page). Tab icons: Today `fa-house`, Agenda
`fa-calendar-days`, Feast `fa-utensils`, People `fa-users`, Info `fa-circle-info`.
Pin: `fa-regular fa-star` / `fa-solid fa-star`. Exit: `fa-xmark`. Menu:
`fa-ellipsis-vertical`. Map: `fa-map-location-dot`. Calendar: `fa-calendar-plus`.
Share: `fa-share-nodes`. Icons are `aria-hidden="true"`; the control has a text label
or `aria-label`.

### 3.5 Layout grid

- Designed at 360px wide; works from 320px; content capped at `--evm-maxw` (560px)
  and centred on wider screens, ground colour either side. App bar and tab bar span the
  full width; their contents are capped and centred too.
- Page padding 16px (`--ork-space-card`). Card padding 16px; card gap 12px.
- Cards: `--evm-card`, `--evm-radius`, `--evm-shadow`, 1px `--evm-border` in dark mode
  only (shadows vanish on dark).
- Content area: `padding-top: var(--evm-appbar-h)`;
  `padding-bottom: calc(var(--evm-tabbar-h) + env(safe-area-inset-bottom) + 16px)`.

### 3.6 Motion

- Tab switch: none (instant). Sheet: slide up 200ms ease-out; backdrop fade 150ms.
- "Live" dot pulses (2s, opacity only).
- `@media (prefers-reduced-motion: reduce)`: no pulse, sheet appears without slide,
  `scroll-behavior: auto` for "Jump to now".

---

## 4. The Event Mode prompt (site-wide strip)

### 4.1 When and where

Rendered by `_event_mode_prompt.tpl` from `$EventModePrompt` (architecture §6.3), in
`default.theme` immediately after the DEV/STAGING strip and before the survey banner
slot. When the prompt renders (visible or hidden-pending-device-clock), the survey
banner does not (D7). The dues banner is unaffected (it sits with the nav).

Not rendered: when `$EventModePrompt` is null; when `Visible` is false **and** the
candidate is not in the device-clock window; on Event Mode itself (its own shell has no
include); on `Event/detail` for the same occurrence (the page already has an "Enter
Event Mode" button, §11).

### 4.2 Wireframe

Phone (≤600px):

```
┌────────────────────────────────────────────┐
│ ● It's time for Crystal Groves Midreign    │ ×│
│   — enter Event Mode                    ›  │  │
│   You're signed in · Day 2 of 3            │  │
└────────────────────────────────────────────┘
```

Desktop (>600px), one line:

```
┌──────────────────────────────────────────────────────────────────────────────┐
│ ●  It's time for Crystal Groves Midreign — enter Event Mode   [Enter Event Mode ›]   × │
└──────────────────────────────────────────────────────────────────────────────┘
```

### 4.3 Anatomy and copy

```html
<div class="evm-prompt" id="evm-prompt" role="status"
     data-key="1234:2026-12-18" data-start="2026-12-18 09:00" data-end="2026-12-20 16:00"
     [hidden]>
  <a class="evm-prompt-link" href="{UIR}EventMode/index/{EventId}/{DetailId}">
    <span class="evm-prompt-dot" aria-hidden="true"></span>
    <span class="evm-prompt-text">
      <span class="evm-prompt-title">It's time for <strong>{Name}</strong> — enter Event Mode</span>
      <span class="evm-prompt-sub">{Sub}</span>
    </span>
    <span class="evm-prompt-cta" aria-hidden="true">Enter Event Mode <i class="fas fa-chevron-right"></i></span>
  </a>
  <button type="button" class="evm-prompt-close" aria-label="Hide for today">×</button>
</div>
```

- Title copy, exact: **`It's time for {Name} — enter Event Mode`** (em dash, `{Name}`
  `htmlspecialchars`-escaped, wrapped in `<strong>`). The `.evm-prompt-cta` is
  visual only (`aria-hidden`) because the whole link already reads as the title.
- `{Sub}` (one of, plus day count when the occurrence is multi-day):
  - `Reason = signed_in`: "You're signed in"
  - `Reason = rsvp`, status going: "You're going"
  - `Reason = rsvp`, status interested: "You're interested"
  - Multi-day suffix: " · Day 2 of 3" (computed client-side from the device date by the
    inline script; omitted if the script does not run).
  - `More > 0`: " · +1 more event" (switch inside Event Mode).
- The architecture's prompt array has no RSVP status; add `'RsvpStatus' => 'going'|'interested'|''`
  (BUILD_PLAN T1).

### 4.4 Style

| Part | Light | Dark |
|---|---|---|
| Strip | bg `--evm-accent-soft` `#ecfeff`, bottom border `#a5f3fc`, text `#155e75` | bg `#083344`, border `#155e75`, text `#a5f3fc` |
| CTA (desktop) | bg `--evm-accent-solid` `#0e7490`, white, radius 7px, `min-height:44px`, padding 9px 18px | same |
| Dot | 10px circle `#0891b2`, pulse | `#22d3ee` |
| Close | 44×44, `color: inherit`, opacity .75 → 1 on hover/focus | |

The teal is deliberately distinct from the survey banner (blue) and the dues banner
(amber), so three strips never read as one. Focus ring on link and close:
`outline: 2px solid #0891b2; outline-offset: 2px`. On ≤600px the CTA hides and a
chevron sits at the right of the text; the whole strip (minus the close) is the tap
target, never shorter than 56px.

The prompt partial carries its own `<style>` block (as the survey banner does in
`default.theme`), so `default.theme` gains only an include line.

### 4.5 Behaviour

- Tap anywhere on the link → Event Mode. Never automatic.
- `×` → strip removed at once; focus moves to `#theme_container` (the survey banner's
  focus-rescue pattern); polite live region says "Event Mode prompt hidden for today.";
  `POST EventModeAjax/dismiss` with `Key`. Fire-and-forget (no error UI; worst case it
  reappears on the next page).
- Dismissal lasts for that occurrence **for that day** in this session. Next day of a
  multi-day event, or next login, it returns.
- Device-clock un-hide (architecture §6.4): inline script runs `EvmCore.isRunning`'s
  logic (a copy of ~15 lines inline so the prompt does not pull in `evm-core.js` on
  every page) against `data-start`/`data-end` and the device's local date + 5am tail;
  removes `hidden` when running. Server-visible strips are never hidden by the script.
- No layout shift in the common case (server-visible). The device-clock un-hide shifts
  content down once; acceptable.

---

## 5. Shell: app bar, status line, tab bar

### 5.1 App bar (fixed top, 56px, `--evm-bar-bg`)

```
┌──────────────────────────────────────────────┐
│ ✕   Crystal Groves Midreign       ● LIVE   ⋮ │
│     Sat · Day 2 of 3                          │
└──────────────────────────────────────────────┘
```

- Left: Exit button, 44×44, `aria-label="Exit Event Mode"`, → `Event/detail/{event}/{detail}`.
- Title: event name (17px, ellipsis) over a 12px subline: state text.
- State pill (right of title): see §5.4. `LIVE` uses `--evm-now-*` with the pulsing dot.
- Right: `⋮` 44×44, `aria-haspopup="menu"`, `aria-expanded`; opens a menu sheet
  anchored top-right (on phones a bottom sheet with the same items is acceptable;
  pick the bottom sheet — reuse the item-sheet component).

### 5.2 Status line (below app bar, 28px, only when it has something to say)

| State | Text | Style |
|---|---|---|
| Fresh (< 2 min since update) | hidden | |
| Stale (≥ 2 min, online) | "Updated 2:32p" | muted, ground bg |
| Refreshing (user tapped) | "Updating…" | muted |
| Offline | "Offline · showing info from 2:32p" + `fa-wifi` slash | warn colours |
| Poll failed (online) | "Couldn't update · **Retry**" | warn colours; Retry is a 44px-tall button |
| Session gone (`status:5` or non-JSON) | "You've been logged out · **Log in**" | danger text; polling stops; link `Login/login` with return to this route |
| Draft event (staff viewer) | "Draft — only staff can see this event" | warn; always shown, above others |

`aria-live="polite"` on the line; only changes of state are announced (do not
re-announce "Updated …" every minute).

The site's `#ork-offline-banner` is **not** used in Event Mode; the status line replaces
it (one offline signal, not two).

### 5.3 Bottom tab bar (fixed bottom)

```
┌──────────────────────────────────────────────┐
│   ⌂        ▦         🍴        👥        ⓘ   │
│ Today   Agenda    Feast    People    Info    │
└──────────────────────────────────────────────┘
```

- `<nav class="evm-tabbar" aria-label="Event Mode sections">` containing five
  `<a class="evm-tab" href="#today">` links. The current one has
  `aria-current="page"` and the accent colour + a 3px top indicator. Links, not an ARIA
  tablist: they are hash navigation, they work without JavaScript (jump to the section
  anchor in the long server-rendered page), and the back button walks them.
- Each tab: full fifth of the width, min 60px tall, icon 20px over label 11px.
  Inactive `--evm-muted`; active `--evm-accent`.
- Badges: Agenda shows a small "now" dot when something is on now; People shows nothing
  (counts live inside). No numeric badges — they read as notifications, and there are none.
- `padding-bottom: env(safe-area-inset-bottom)`; background `--evm-card`, top border
  `--evm-divider`.
- Tap on the current tab scrolls that section to top.

On tab change: hide other sections (`hidden`), show target, `history.pushState` hash
(replace for the initial normalisation), move focus to the section's `h2`
(`tabindex="-1"`), restore that section's last scroll position.

### 5.4 Event state

From `EvmCore.eventState(start, end, nowDeviceNaive)` (pure, BUILD_PLAN T3):

| State | Condition (board days, device clock) | Pill | App bar subline |
|---|---|---|---|
| `upcoming` | before 5:00am of first day | `STARTS FRI` / `TOMORROW` / `IN 5 DAYS` (neutral badge) | "Starts Fri 20 Nov, 9a" |
| `live` | within board days | `● LIVE` (green, pulse) | "Sat · Day 2 of 3" (single-day: "Today until 4p") |
| `ended` | after 5:00am the day after the last day | `ENDED` (gray badge) | "Ended Sun 22 Nov" |

Polling runs only in `upcoming` (every 5 min) and `live` (every 60s). `ended` stops.

---

## 6. Today (`#today`)

The home screen. Order is fixed; cards with nothing to show are omitted (Today is the
one screen that compacts rather than showing empty states).

```
┌──────────────────────────────────────────────┐
│ [ banner image, 16:9 max 180px tall,         │
│   vignette; heraldry 56px bottom-left ]      │
│ Crystal Groves Midreign                      │
│ Fri 20 – Sun 22 Nov · Coronation             │
├──────────────────────────────────────────────┤
│ YOUR STATUS                                  │
│ ✓ Signed in as Warrior          (today ✓)    │
│ RSVP  [ Going ✓ ][ Interested ][  —  ]       │
│ ⚠ No waiver on file — ask at gate            │
├──────────────────────────────────────────────┤
│ HAPPENING NOW                    See agenda ›│
│ ▌ Ditch Battle         9:30–11a · Field A  ☆ │
│ ▌ A&S Judging          9–noon  · Hall      ☆ │
│ + 2 more                                     │
├──────────────────────────────────────────────┤
│ UP NEXT                                      │
│ ▌ Court               11:30a · Pavilion    ☆ │
│ ▌ Lunch               noon   · Kitchen     ☆ │
├──────────────────────────────────────────────┤
│ YOU'RE LEADING (2)                           │
│ ▌ Gate shift          2–4p · Gate            │
├──────────────────────────────────────────────┤
│ PINNED (3)                       Edit ›      │
│ ▌ Bardic circle       Sat 9p · Fire pit      │
│   Pins are saved on this phone only.         │
├──────────────────────────────────────────────┤
│ NEXT MEAL                                    │
│ 🍴 Saturday Feast  6p · Hall · $10           │
│    Roast, bread, …               Feast tab › │
├──────────────────────────────────────────────┤
│  142 here   ·   98 today   ·   210 going     │
│                                 People ›     │
└──────────────────────────────────────────────┘
```

### 6.1 Hero

- Banner image when `Event.BannerUrl` is set (`object-fit: cover`, honour the event's
  offset as `object-position: {X}% {Y}%`), else a flat `--evm-accent-solid` band.
- Heraldry 56px square, rounded 8px, white 2px border, bottom-left overlapping the
  band; omitted when `HeraldryUrl` is empty.
- Name (h2 20px), then meta line: date range (`Fri 20 – Sun 22 Nov`) · `EventType` if set.
- `loading="lazy"` is **not** used on the hero (above the fold); `decoding="async"` is.

### 6.2 Your status card

Rows, each shown only when it applies:

| Condition | Copy | Visual |
|---|---|---|
| `Me.SignedInToday` | "Signed in today as **{ClassName}**" | green check |
| `Me.SignedIn` && !today | "Signed in earlier ({LastDate weekday}) — not yet today" | neutral check; sub "Find a gate staffer to sign in for today." |
| !`Me.SignedIn`, state live | "Not signed in yet" | amber dot; sub "Scan the sign-in code at gate, or ask a staffer." |
| !`Me.SignedIn`, state upcoming | "Sign-in opens at the event" | muted |
| `Me.Waivered === false` | "No waiver on file — ask at gate" | warn row |
| `Me.IsStaff` | "You're staff: **{StaffRole}**" | accent badge |
| `Me.CanManage` | link "Manage this event ›" → `Event/detail/{e}/{d}` | |

RSVP control: segmented group, three 44px buttons — **Going**, **Interested**,
**Not going** (withdraw). `role="radiogroup" aria-label="Your RSVP"`, each
`role="radio" aria-checked`. Tap → optimistic select, POST
`EventRsvpAjax/set` (`EventCalendarDetailId`, `Status`) or `EventRsvpAjax/withdraw`;
on success update `Counts.Going/Interested` from `going_count`/`interested_count`; on
error revert and toast "Couldn't save your RSVP. Try again." Offline: buttons disabled
with sub "RSVP needs a connection." Hidden in `ended` state (show the final status as
text instead: "You were going").

### 6.3 Happening now / Up next

From `EvBoardCore.nowNext(Schedule, nowDeviceNaive, Event.Start, Event.End)`. Only in
`live` state. Up to 4 now (+ "+ N more" link → Agenda, scrolled to now) and 3 next.
Each row is an **agenda row** (§7.3) in compact form. If `now` and `next` are both
empty: one line "Nothing scheduled right now." with "See full agenda ›".

Re-evaluated every 60s by a timer (and on visibility change), independent of polling,
so "now" moves on even offline.

### 6.4 You're leading

Items whose `Leads[].MundaneId` includes `Me.MundaneId`, from today's board day onward
(live) or all (upcoming), sorted by start, max 5 + "See all in Agenda" (applies the
"Mine" filter). Title "You're leading ({n})".

### 6.5 Pinned

Pinned item ids from `localStorage['evm:pins:{DetailId}']`; show items that still exist
and end after now (live) or all (upcoming), max 5. Footer note, exact:
"Pins are saved on this phone only." Empty: card omitted on Today (empty state lives in
Agenda's Pinned filter).

### 6.6 Next meal

First meal (`EvmCore.meals`) whose end is after now; card with icon, title, time,
location, cost (`$10`; `Free` when 0; omitted when null), first two lines of `Menu`,
"Feast tab ›".

### 6.7 Counts strip

"**{Here}** here · **{HereToday}** today · **{Going}** going" (omit `today` on
single-day events — it equals `here`; omit zeros except `here`). Tap → People.

### 6.8 Before / after the event

- **Upcoming**: Hero, then a countdown card: "Starts **Friday at 9a**" (or "Starts
  **tomorrow at 9a**" / "Starts **today at 9a**" before 5am rule edge), then Your status
  (RSVP prominent), then "First up" (first 3 agenda items of day 1), then Info shortcuts
  (Where, Admission). No Now/Next.
- **Ended**: Hero, then a card "**This event has ended.** Thanks for coming!" with
  "See the event page ›" and, if signed in, "You were signed in as {ClassName}". Agenda
  and other tabs remain readable as a record. RSVP control hidden.

---

## 7. Agenda (`#agenda`)

### 7.1 Layout

```
┌──────────────────────────────────────────────┐
│ Agenda                              🔍  ☆    │
├──────────────────────────────────────────────┤
│ [Fri 20] [Sat 21●] [Sun 22]                  │  ← sticky day chips
│ [All] [Court] [Battlegame] [Feast] [Class] → │  ← h-scroll category chips
├──────────────────────────────────────────────┤
│ ALL DAY                                      │
│ ▌ Merchant row   all day · Lane        ☆     │
│ 9A                                           │
│ ▌ Gate open      9a–5p · Gate    👤Bob ☆     │
│ ▌ A&S Judging ●NOW 9–noon · Hall       ☆     │
│ 9:30A                                        │
│ ▌ Ditch Battle ●NOW 9:30–11a · Field A ☆     │
│ ─────────── now 10:42a ───────────           │
│ 11:30A                                       │
│ ▌ Court          11:30a–1p · Pavilion  ☆     │
│ …                                            │
│                         [ ↓ Jump to now ]    │  ← floating pill
└──────────────────────────────────────────────┘
```

### 7.2 Controls

- **Day chips**: one per board day from `EvBoardCore.eventDays(Event.Start, Event.End)`,
  label `Fri 20` (weekday short + day of month), sticky under the app bar. Default
  selection: today's board day when live, else day 1 (upcoming) or last day (ended).
  Single-day events: chip row hidden. `role="tablist"`-free: they are
  `aria-pressed` toggle buttons in a `role="group" aria-label="Day"`.
  Today's chip carries a dot.
- **Search** (`🔍`, 44px): toggles a search field under the chips;
  `<input type="search" placeholder="Search titles, places, people">` matches
  title, location, description, category and lead personas, case- and
  accent-insensitive, across **all days** (results show a day label in each row while a
  query is active). `Esc`/clear restores the day view.
- **Pinned only** (`☆` toggle, `aria-pressed`): shows only pinned items.
- **Category chips**: "All" + each category present in this occurrence's schedule (not
  all ten), in `ScheduleCategories` order, with the category icon. Multi-select; "All"
  clears. Plus a leading "Mine" chip when `Me` leads anything. Selected chip:
  category `Bg`/`BgDark` fill, `Bold` text, 2px category border. An item matches a
  category if its `Category` **or** `SecondaryCategory` matches.
- Filters persist per occurrence in `sessionStorage['evm:filters:{DetailId}']`
  (not across tabs of the browser; cheap and unsurprising).

### 7.3 Agenda row (component `evm-item`)

```
▌ [icon] Title text that may wrap to two      ☆
▌        lines and then ellipsis
▌        9:30–11a · Field A · 👤 Bob, Ann
```

- Left bar 4px category `Color`/`ColorDark`. Icon 16px in category colour.
- Title 15px/600, max 2 lines. Meta 13px muted: time span (`EvBoardCore.fmtSpan` — the
  board's own formatting, e.g. `9:30–11a`, `11p–sun 2a`), location, leads (first two
  personas, "+n").
- Badges after title: `NOW` (green) while on; `ONGOING` for `isOngoing` items is not
  shown — those go in the "All day" group.
- Past items (end ≤ now, today's board day only) are dimmed to 60% opacity and remain
  tappable. Items on now get `--evm-accent-soft` background.
- Pin button: 44×44 on the right, `aria-pressed`, `aria-label="Pin {Title}"`. Tap
  toggles, no network. A one-time toast on the first pin: "Pinned on this phone."
- Whole row (except the pin) is a `<button class="evm-item-open">` opening the item sheet.
- Min height 56px.

### 7.4 Grouping

- Day = **board day** (5am–5am, as the board). Items spanning days appear on each day
  they cover (`EvBoardCore.segments`), with "continues" / "from Fri" meta as the
  board's `fmtSpan`/`endDayWord` produce.
- "All day" group at top: items where `EvBoardCore.isOngoing(item)` (≥ 6h).
- Remaining items grouped by start minute; group header is the start time (`9A`,
  `9:30A`, `NOON` rule: use `fmtTime`, uppercase). Within a group, sort by title.
- A "now" rule (`— now 10:42a —`, accent line) is inserted between the last group that
  started at or before now and the next, on today's board day only.
- **Jump to now** pill: floating bottom-right above the tab bar when the now rule is
  out of view; scrolls it to 1/3 from the top.

### 7.5 Item sheet (component `evm-sheet`)

Bottom sheet, max 85vh, scrolls internally; drag handle (decorative), close button
44×44 top-right, `role="dialog" aria-modal="true" aria-labelledby="{title id}"`. Focus
goes to the title; `Esc`, backdrop tap and the back button close it; focus returns to
the row.

```
┌──────────────────────────────────────────────┐
│                  ───                      ✕  │
│ [Court] [Feast and Food]                     │  ← category chips
│ Saturday Court                               │  ← h2
│ 🕑 Sat 21 Nov · 7–9p                         │
│ 📍 Pavilion                                  │
│ 👤 Led by  Bob the Bold ›   Ann ›            │
│ ──────────────────────────────────────────── │
│ Description text, autolinked, line breaks    │
│ kept…                                        │
│ ── Feast (only for meals) ────────────────── │
│ Menu        Roast boar, bread, cider…        │
│ Cost        $10                              │
│ Dietary     Vegetarian option available      │
│ ⚠ Allergens  Contains gluten, nuts           │
│ ──────────────────────────────────────────── │
│ [☆ Pin]   [📅 Add to calendar]   [↗ Share]   │
└──────────────────────────────────────────────┘
```

- Description: plain text with `ev_autolink` semantics — escape, linkify bare
  `http(s)` URLs, keep newlines. Done client-side with `textContent` + a URL splitter
  (BUILD_PLAN T3 `linkify`), never `innerHTML` of organiser text.
- Leads link to `Player/profile/{MundaneId}`.
- Add to calendar → `.ics` of this item (§12.2). Share → Web Share API
  (`{title: "{Item} at {Event}", url: Event.DetailUrl}`), fallback copy-link with toast
  "Link copied".

### 7.6 States

| State | Copy |
|---|---|
| No schedule at all | Icon `fa-calendar-xmark`. "**The schedule hasn't been posted yet.**" / "Organisers add it on the event page. Check back soon." |
| Day with no items | "Nothing scheduled on {Saturday}." |
| Filters match nothing | "No {Court} items on {Saturday}." + "Clear filters" button |
| Search matches nothing | "No results for "{q}"." + "Clear search" |
| Pinned only, none pinned | "**No pins yet.** Tap ☆ on any item to add it to your agenda. Pins are saved on this phone only." |

---

## 8. Feast (`#feast`)

### 8.1 Layout

```
┌──────────────────────────────────────────────┐
│ Feast                                        │
├──────────────────────────────────────────────┤
│ SATURDAY 21 NOV                              │
│ ┌──────────────────────────────────────────┐ │
│ │ 🍴 Saturday Feast              ● NOW      │ │
│ │ 6–8p · Great Hall · $10                   │ │
│ │ MENU                                      │ │
│ │ Roast boar                                │ │
│ │ Fresh bread and butter                    │ │
│ │ Cider (non-alcoholic)                     │ │
│ │ DIETARY  Vegetarian plates on request     │ │
│ │ ⚠ ALLERGENS  Gluten, dairy, tree nuts     │ │
│ │ Feast staff: Cook Mary ›                  │ │
│ │ [☆ Pin] [📅 Calendar]                     │ │
│ └──────────────────────────────────────────┘ │
│ SUNDAY 22 NOV                                │
│ ┌ Breakfast … ┐                              │
├──────────────────────────────────────────────┤
│ YOUR DIETARY PROFILE                         │
│ Vegetarian · Nut allergy                     │
│ Feast staff see this when planning.          │
│ Edit on your profile ›                       │
├──────────────────────────────────────────────┤
│ Allergen notes come from the feast staff.    │
│ If in doubt, ask them before you eat.        │
└──────────────────────────────────────────────┘
```

### 8.2 Content rules

- Meals = `EvmCore.meals(Schedule)`: `Category` or `SecondaryCategory` is
  `Feast and Food` (mirrors `EventPlanning::isFeastItem`). Grouped by board day, sorted by start.
- Meal card shows: title, time span, location, cost (`$10.00` → `$10`; `0` → "Free";
  null → omitted), Menu (preserve line breaks; long menus collapse after 6 lines with
  "Show full menu"), Dietary, Allergens (warn row with `fa-triangle-exclamation`,
  `--evm-warn-*`), lead personas as "Feast staff: …" (item `Leads`; if none, staff whose
  `LeadCategories` contains `Feast and Food`).
- NOW badge while on; past meals collapsed to one line ("Breakfast · 8–9a · done")
  expandable, on live days.
- Description, if any, under the menu, autolinked.

### 8.3 Your dietary profile

Own row only (`Me.Dietary`, BUILD_PLAN payload). Display a short summary of the flags
that are set (e.g. "Vegetarian · Gluten-free · Allergies: peanuts"), or "No dietary
restrictions" when `NoRestrictions`, or "You haven't set dietary preferences." when no
row. Always: link "Edit on your profile ›" → `Player/profile/{Me.MundaneId}` (leaves
Event Mode). If `IsAnonymous`, add "Feast staff see your needs without your name."; else
"Feast staff see this when planning."

### 8.4 States

- No meals: icon `fa-utensils`, "**No meals posted for this event.**" / "If there's a
  feast, its details will appear here once feast staff add it." Dietary profile card still shown.
- Meal with no menu: "Menu not posted yet."

---

## 9. People (`#people`)

### 9.1 Segmented control

Top of section: `Who's here ({Here})` | `Staff ({Staff.length})`, a two-button
`role="group"` with `aria-pressed`, 44px tall, full width. Default Who's here. Hash
sub-state `#people/staff` so it survives refresh/back.

### 9.2 Who's here

```
┌──────────────────────────────────────────────┐
│ [ Who's here (142) ][ Staff (12) ]           │
│ 🔍 Search by persona or park                 │
│ [All] [Here today] [My park] [Staff]         │
│ 142 signed in · 98 today · 210 going         │
├──────────────────────────────────────────────┤
│ A                                            │
│ (AB) Abernathy         STAFF                 │
│      Crystal Groves · CG · Warrior           │
│ (AL) Aldric the Red    YOU                   │
│      Mystic Valley · CG · Bard               │
│ B                                            │
│ …                                            │
├──────────────────────────────────────────────┤
│ Only players signed in to this event are     │
│ listed. Visible to logged-in ORK players.    │
└──────────────────────────────────────────────┘
```

- Row (`evm-person`): 40px avatar disc with initials (first letters of the first two
  words of the persona), background hue from `MundaneId % 12` over a fixed accessible
  12-colour set (white text ≥ 4.5:1 for each, listed in the CSS); persona 15px/600;
  meta "{ParkName} · {KingdomAbbr} · {ClassName}" 13px muted (skip empty parts).
  Badges: `STAFF` (accent), `YOU` (neutral), `ONLINE` (purple badge tokens) for `Online`.
  No player photos (bandwidth, and `has_image` would add a request per row).
- Row is a link to `Player/profile/{MundaneId}`, min 56px.
- Alphabetical by persona (server order), sticky letter headers (`A`, `B`, … `#` for
  non-letters). For lists over 60 rows, a vertical A–Z index rail on the right edge
  (each letter ≥ 24px tall; whole rail is one `role="navigation" aria-label="Jump to letter"`).
- Search: persona, park name/abbr, kingdom abbr; accent-insensitive; filters live.
- Filter chips (single-select): **All**, **Here today** (`LastDate` == device board
  day), **My park** (roster rows whose `ParkAbbr`+`KingdomAbbr` match the viewer's own
  home park — `Me.ParkAbbr`/`Me.KingdomAbbr`), **Staff** (`IsStaff`). Hidden when they
  would equal "All" (e.g. Here today on day 1 only? no — show it; hide only "My park"
  when the viewer has no home park).
- Count line: "{Here} signed in · {HereToday} today · {Going} going" — RSVP figures are
  counts only (D6).
- No "recently arrived" ordering, no arrival times, ever (architecture §7).
- The viewer's own row gets `YOU`; derived client-side from `Me.MundaneId` (C3).

States:
- Nobody signed in yet: "**No one's signed in yet.**" / "Players appear here once
  they're signed in at gate. {Going} going · {Interested} interested."
- Search/filter empty: "No one matches "{q}"." + "Clear".
- Before event: "Sign-in opens at the event." with RSVP counts.

### 9.3 Staff

```
┌──────────────────────────────────────────────┐
│ AUTOCRAT                                     │
│ (BO) Bob the Bold                          › │
│      [Administrative]                        │
│ FEASTOCRAT                                   │
│ (MA) Cook Mary                             › │
│      Leads [🍴 Feast and Food]               │
│ GATE                                         │
│ (AN) Ann                                   › │
└──────────────────────────────────────────────┘
```

- Grouped by `RoleName` (server order is role, then persona). Empty role → "Staff".
- Row: avatar, persona, lead category chips (category styles, §3.3). Link to profile.
- "Find staff" hint at the bottom: "Need help? Look for staff at gate or ask any
  staffer listed here." (No contact details exist on event surfaces; do not add any.)
- Empty: "**No staff listed.**" / "The organisers haven't added staff for this event."

---

## 10. Info (`#info`)

```
┌──────────────────────────────────────────────┐
│ Info                                         │
├──────────────────────────────────────────────┤
│ ABOUT                                        │
│ Rendered markdown description, first ~8      │
│ lines…                         Read more ▾   │
├──────────────────────────────────────────────┤
│ WHEN                                         │
│ Fri 20 Nov 9a – Sun 22 Nov 4p · 3 days       │
│ [📅 Add event to calendar]                   │
├──────────────────────────────────────────────┤
│ WHERE                                        │
│ Mystic Valley Park (at-park name)            │
│ 123 Forest Rd, Springfield, IL 62701         │
│ [🗺 Open in Maps]   [Site map ↗] (map_url)   │
├──────────────────────────────────────────────┤
│ ADMISSION                                    │
│ Adult ....................... $25            │
│ Child (6–12) ................ $10            │
│ Under 6 ..................... Free           │
├──────────────────────────────────────────────┤
│ LINKS                                        │
│ 🔗 Event rules                            ↗  │
│ 💬 Discord                                ↗  │
│ 📄 Waiver                                 ↗  │
├──────────────────────────────────────────────┤
│ HOSTED BY                                    │
│ Crystal Groves (kingdom) · Mystic Valley (park)│
├──────────────────────────────────────────────┤
│ [↗ Share event]  [Open full event page]      │
└──────────────────────────────────────────────┘
```

- **About**: `Event.DescriptionHtml` (server-rendered with `ork_markdown_safe`: Parsedown
  safe mode, breaks on, images stripped, links `target=_blank rel=noopener noreferrer`).
  Collapsed to 8 lines with a gradient fade and a "Read more" toggle
  (`aria-expanded`) when longer. Empty → card omitted.
- **When**: `dayDateLabel` + `fmtTime` for start and end; day count. Button: Add event
  to calendar (§12.2).
- **Where**: `Venue.AtParkName` (bold, if set), address lines joined; "Open in Maps"
  (`Venue.MapLink`, else a `https://maps.google.com/maps?q=` URL-encoded address; hidden
  when neither); `MapUrl` as a second button labelled `MapUrlName` or "Site map".
  Both `target="_blank" rel="noopener"`. Empty venue → "Location not posted."
- **Admission**: `Fees` rows (type left, cost right, dot leaders via CSS); `0` → Free.
  No fees and `Event.Price > 0` → single row "Admission · ${Price}". None → card omitted.
- **Links**: `Links` rows (icon from `Icon` — FA name; default `fa-link`), and
  `Event.Url`/`UrlName` as the first row if set. All open externally with an
  `fa-arrow-up-right-from-square` affordance and `aria-label="{Title} (opens in a new tab)"`.
  The organiser's rules, waivers, site maps and Discord live here today, so this card
  sits high enough to find.
- **Hosted by**: kingdom and park names, linking to their profiles (leaves Event Mode).
- **Weather** (P2, only if BUILD_PLAN T12 ships): a row per event day, "Sat · 72°/55° ·
  partly cloudy", inserted after When. Hidden when the forecast is unavailable.

---

## 11. Entry points besides the prompt

- `Event/detail/{e}/{d}` (event page): a button **"Enter Event Mode"** (`fa-mobile-screen`)
  in the hero actions (`.ev-hero-actions`, `.ev-btn-white`) when the occurrence is
  running (`EventMode::IsRunning`) — for anyone logged in (D3), BUILD_PLAN T10.
- After an **event** self sign-in (`SignIn/index/{token}` POST success,
  `ScopeType === 'event'`): redirect to `EventMode/index/{EventId}/{DetailId}#today`
  with a one-time toast "You're signed in as {Class}. Welcome to {Event}!" (passed by
  `&welcome=1` on the URL; the app strips it with `history.replaceState`).
- `Event/mode/{e}[/{d}]`: redirect alias.

## 12. Cross-cutting behaviours

### 12.1 Switch event

Menu item when `Others` is non-empty → sheet listing each (name, dates, "signed in" /
"RSVP'd" tag) linking to its Event Mode URL.

### 12.2 Add to calendar

`EvmCore.buildIcs` makes a `VCALENDAR` with floating local times (no `TZID`, no `Z`).
Whole event: one `VEVENT` from `Event.Start`–`Event.End`, `LOCATION` = venue one-liner,
`URL` = `Event.DetailUrl`, `DESCRIPTION` = "Event Mode: {EventMode URL}". Single item:
title "{Item} — {Event}", item times, item location. Delivered as a `Blob`
(`text/calendar`) download named `{slug}.ics`; on iOS Safari this opens the Calendar
import sheet. Button label "Add to calendar"; after tap, toast "Calendar file
downloaded."

### 12.3 Share

`navigator.share` when available, else clipboard + "Link copied", else a read-only
field with the URL selected. Always shares `Event.DetailUrl` (the public page), not the
Event Mode URL (which needs login).

### 12.4 Toasts

One toast region `role="status" aria-live="polite"` above the tab bar, 3s, max one at a
time, tap to dismiss. Never the only signal for an error that blocks a task (the RSVP
control also reverts visibly).

### 12.5 Offline and refresh

- Every successful payload → `localStorage['evm:snap:{DetailId}']` with `{at, payload}`.
- On load, if the inline payload's `Rev` differs from the stored one, the inline one
  wins (it is newer by definition).
- Poll failure or `navigator.onLine === false` → status line Offline/Couldn't update
  (§5.2); all tabs keep working; RSVP disabled; pins, filters, sheets, `.ics` work.
- Pull-to-refresh is **not** implemented (fights the browser's own); the status line's
  Retry and the `⋯` menu "Refresh" item (add it above Exit) cover manual refresh.
- On refresh with changed data, re-render the visible section **without** losing scroll
  position, open sheet (if its item still exists; else close with toast "That item was
  removed."), filters or search text.

### 12.6 No JavaScript

Server renders every section in order (Today, Agenda as a full flat list grouped by day,
Feast, People, Info). The tab bar links jump to section anchors. The prompt dismiss
needs JS (acceptable). RSVP buttons render disabled with "Turn on JavaScript to change
your RSVP — or use the event page."

### 12.7 Logged out

`require_login` with the preview card (architecture §8.1) renders in the **default**
theme (`theme_template` is set only after login succeeds): kicker "Event Mode",
heading event name, lines = date range and venue city, image = heraldry, button
"Log in to enter Event Mode".

### 12.8 Draft

Staff/creator viewing a draft: everything renders, status line pins "Draft — only staff
can see this event". Everyone else: redirected to `Event/detail/…` (its refusal page).
No prompt is ever produced for a draft.

---

## 13. Accessibility checklist

- Touch targets ≥ 44×44 CSS px (tabs 60px tall; rows ≥ 56px; chips 36px tall **with**
  4px vertical margin inside a 44px row — the hit area is padded to 44px via
  `min-height:44px` on the chip button).
- Contrast: body text ≥ 4.5:1 on its surface in both modes; large text/icons/bars ≥ 3:1.
  Category text uses `Bold`/`ColorDark`, never `Color` on `Bg` (§3.3). The `NOW` and
  status badges use the ORK badge pairs, which are designed pairs.
- Landmarks: `<header class="evm-appbar">`, `<main id="evm-main">`, `<nav class="evm-tabbar">`.
  Each section is `<section aria-labelledby="evm-h-{tab}">` with a real `h2`.
- Focus: visible ring `2px solid var(--evm-accent)` offset 2px on every interactive
  element; focus moved to section heading on tab change; sheets trap focus and restore it.
- Screen reader text: time ranges are rendered with a visually-hidden long form
  ("from 9:30 AM to 11 AM") next to the compact `9:30–11a`
  (`aria-hidden` on the compact one).
- `NOW` badge text is real text; the pulsing dot is `aria-hidden`.
- `lang` from the site (`<html lang="en">` — add it; `default.theme` omits it, Event
  Mode should not).
- Zoom: no `maximum-scale`/`user-scalable=no`. Layout holds at 200% text.
- Dyslexia font class honoured; reduced motion honoured.
- Colour is never the only signal: categories have icon + name in chips and sheet; now
  has a text badge; past has the time.

---

## 14. Component and class inventory

Prefix `evm-` for Event Mode, `evm-prompt-` for the site-wide strip. Hyphenated, not
BEM, matching `ev-hero-content` etc. State via attributes where an attribute exists
(`aria-current`, `aria-pressed`, `aria-expanded`, `hidden`); otherwise a modifier class
`evm-is-{state}`.

| Class | Element |
|---|---|
| `evm-body` | `<body>` of `eventmode.theme` |
| `evm-appbar`, `evm-appbar-back` (labelled "‹ ORK", links to the ORK home), `evm-masthead` (event banner, or heraldry nameplate when no banner; scrolls away with the page), `evm-appbar-title`, `evm-appbar-name`, `evm-appbar-sub`, `evm-appbar-menu` | App bar |
| `evm-pill`, `evm-pill-live`, `evm-pill-upcoming`, `evm-pill-ended`, `evm-live-dot` | State pill |
| `evm-status` (+ `evm-is-offline`, `evm-is-error`, `evm-is-auth`, `evm-is-draft`) | Status line |
| `evm-main`, `evm-section`, `evm-section-title` | Content |
| `evm-tabbar`, `evm-tab`, `evm-tab-icon`, `evm-tab-label`, `evm-tab-dot` | Tab bar |
| `evm-card`, `evm-card-title`, `evm-card-more` | Card |
| `evm-hero`, `evm-hero-img`, `evm-hero-heraldry`, `evm-hero-name`, `evm-hero-meta` | Hero |
| `evm-status-card`, `evm-status-row`, `evm-rsvp`, `evm-rsvp-opt` | Your status |
| `evm-counts` | Counts strip |
| `evm-days`, `evm-day` | Day chips |
| `evm-chips`, `evm-chip` (+ `evm-chip-mine`) | Category/filter chips |
| `evm-search`, `evm-search-input` | Search |
| `evm-group`, `evm-group-time`, `evm-now-rule`, `evm-jump-now` | Agenda groups |
| `evm-item`, `evm-item-bar`, `evm-item-open`, `evm-item-title`, `evm-item-meta`, `evm-item-pin`, `evm-is-now`, `evm-is-past` | Agenda row |
| `evm-badge`, `evm-badge-now`, `evm-badge-staff`, `evm-badge-you`, `evm-badge-online` | Badges |
| `evm-sheet`, `evm-sheet-backdrop`, `evm-sheet-panel`, `evm-sheet-close`, `evm-sheet-actions` | Bottom sheet |
| `evm-meal`, `evm-meal-menu`, `evm-meal-row`, `evm-meal-allergens` | Feast |
| `evm-diet` | Dietary profile card |
| `evm-seg`, `evm-seg-opt` | Segmented control |
| `evm-person`, `evm-avatar`, `evm-person-name`, `evm-person-meta`, `evm-letter`, `evm-az` | People |
| `evm-staff-role` | Staff group header |
| `evm-info-*` (`about`, `when`, `where`, `fees`, `links`, `host`) | Info cards |
| `evm-btn`, `evm-btn-primary`, `evm-btn-ghost` | Buttons (44px min) |
| `evm-empty`, `evm-empty-icon`, `evm-empty-title`, `evm-empty-text` | Empty states |
| `evm-toast` | Toast |
| `evm-sr` | Visually hidden text |
| `evm-prompt`, `evm-prompt-link`, `evm-prompt-dot`, `evm-prompt-text`, `evm-prompt-title`, `evm-prompt-sub`, `evm-prompt-cta`, `evm-prompt-close` | Site-wide strip |

DOM ids the JS relies on: `evm-data` (inline JSON), `evm-main`, `evm-status`,
`evm-toast`, `evm-sheet`, `evm-sec-today|agenda|feast|people|info`,
`evm-h-today|agenda|feast|people|info`, `evm-prompt`.

---

## 15. Copy deck

| Key | Text |
|---|---|
| prompt.title | It's time for {Name} — enter Event Mode |
| prompt.sub.signed_in | You're signed in |
| prompt.sub.going | You're going |
| prompt.sub.interested | You're interested |
| prompt.close.aria | Hide for today |
| prompt.closed.sr | Event Mode prompt hidden for today. |
| appbar.exit.aria | Exit Event Mode |
| state.live | LIVE |
| state.upcoming | STARTS {FRI} / TOMORROW / TODAY / IN {N} DAYS |
| state.ended | ENDED |
| status.updated | Updated {time} |
| status.offline | Offline · showing info from {time} |
| status.error | Couldn't update · Retry |
| status.auth | You've been logged out · Log in |
| status.draft | Draft — only staff can see this event |
| today.now | Happening now |
| today.next | Up next |
| today.nothing | Nothing scheduled right now. |
| today.leading | You're leading ({n}) |
| today.pinned | Pinned ({n}) |
| pins.note | Pins are saved on this phone only. |
| pins.first | Pinned on this phone. |
| today.meal | Next meal |
| me.signed_today | Signed in today as {Class} |
| me.signed_earlier | Signed in earlier ({Weekday}) — not yet today |
| me.not_signed | Not signed in yet |
| me.not_signed.sub | Scan the sign-in code at gate, or ask a staffer. |
| me.waiver | No waiver on file — ask at gate |
| me.staff | You're staff: {Role} |
| rsvp.going / interested / none | Going / Interested / Not going |
| rsvp.error | Couldn't save your RSVP. Try again. |
| rsvp.offline | RSVP needs a connection. |
| ended.title | This event has ended. |
| ended.body | Thanks for coming! |
| agenda.empty | The schedule hasn't been posted yet. |
| agenda.empty.sub | Organisers add it on the event page. Check back soon. |
| agenda.day_empty | Nothing scheduled on {Day}. |
| agenda.search.placeholder | Search titles, places, people |
| feast.empty | No meals posted for this event. |
| feast.disclaimer | Allergen notes come from the feast staff. If in doubt, ask them before you eat. |
| diet.none_set | You haven't set dietary preferences. |
| diet.edit | Edit on your profile |
| people.here_empty | No one's signed in yet. |
| people.footnote | Only players signed in to this event are listed. Visible to logged-in ORK players. |
| staff.empty | No staff listed. |
| info.no_location | Location not posted. |
| cal.done | Calendar file downloaded. |
| share.copied | Link copied |
| sheet.removed | That item was removed. |
| welcome | You're signed in as {Class}. Welcome to {Event}! |

---

## 15. Wide screens and foldables

(Numbered 15 so the long-standing references to §13 Accessibility and §14 Inventory stay valid.)

**Trigger.** One query, `(min-width: 720px) and (min-height: 480px)` (`EvmCore.WIDE_MQ`; JS
`isWide()` listens for its change; hook `body.evm-is-wide`). Unfolded Fold inner screen
(~840x760), tablets in both orientations and desktop browsers match. Portrait phones, the
folded cover screen and landscape phones (915x412: too short for two panes) do not: every
wide rule lives inside that query, so the phone layout is untouched.

**Shell.** The bottom tab bar becomes a left navigation rail (`--evm-rail-w` 84px, same
`.evm-tabbar` markup): fixed under the app chrome, five 64px cells (icon over 12px label),
the sliding indicator is a pill behind the icon that moves vertically (`placeTabInk` →
`EvmCore.tabInkBox(true, …)`), translucency, the Agenda live dot and safe-area insets kept.
Content sits right of the rail, centred at `--evm-wide-max` (1120px) with `--evm-gutter`
24px; the app bar's contents align to the same width. No bottom bar, so nothing reserves
its height. Tab entrance slides vertically (from the rail's direction), 170ms.

**Per tab** (JS adds `.evm-two-col` and the column wrappers only while wide; DOM order is
the phone's reading order).

| Tab | Left column | Right column (`--evm-side-w`) |
|---|---|---|
| Today | masthead (spans both), Happening now, Up next | status card / quiet line, You're leading, Pinned, Next meal, counts |
| Agenda | master: sticky header + list (`--evm-master-w` 340–420px) | detail pane (sticky, own scroll) |
| Feast | meals by day | your dietary needs, "Feast run by" once, allergen note (sticky) |
| People | "Signed in (N)": search, filters, counts line (no repeated N), roster | "Staff (N)" |
| Info | About, When, Where | Admission, Links, Hosted by, help |

People has no Signed in | Staff switch in wide mode; `#people/staff` focuses the Staff pane.

**Agenda master–detail.** A row tap selects (no sheet); the pane shows `S.agSel`.
- Default (nothing selected, Agenda showing): `EvmCore.agendaDefaultSel`. On today's list:
  the item happening now (one you lead or pinned first, then the earliest-ending), else the
  next to start; otherwise the first row. On first entry, if its row is off-screen, it is
  centred in the band under the sticky header (only then, never on re-render).
- Kept across ticks, polls and filter changes (re-applied by id after the FLIP rebuild). A
  filtered-out selection stays in the pane, unhighlighted; a deleted one falls to the next
  row by time (`agendaSelResolve`) with the toast "That item was removed."
- Day switch: kept when the item is on the new day or a search is on, else re-defaulted for
  that day (`agendaKeepSelOnDay`) and centred if off-screen.
- URL `#agenda/item-N` via `replaceState` (Back leaves the tab); a deep link selects the item,
  shows its day and centres its row. Previous / Next in the pane bar and ArrowUp / ArrowDown
  on a focused row step through the shown list; focus stays where it was.
- Fold to phone: the selection is kept, no sheet opens; unfold with an item sheet open: the
  sheet closes and its item becomes the selection.

**Dialogs.** Menu, share, switch event and the item sheet opened outside Agenda are centred
dialogs (`--evm-dialog-w` 480px, all corners rounded, no grabber, no drag-to-dismiss); Esc,
backdrop and Close dismiss; focus trap, inert background and focus return unchanged. The
toast and the Now pill centre on the content area (the pill on the list column).

**Input.** Touch first; `(hover: hover)` adds hover washes to rail cells, rows, chips,
segment options, pane and dialog buttons (never required). Every control has a visible
`:focus-visible` ring (inset where a group clips). Tab order: app bar → rail → content
(left column, then right) → dialogs. Rail arrow keys are not needed.

**Foldables: viewport segments** (progressive enhancement, inside the wide query).
- Book posture, `(horizontal-viewport-segments: 2)`: segment 0 = rail + every left column;
  segment 1 = every right column, the state pill and menu button, the toast and the
  dialogs. Edges from `env(viewport-segment-right 0 0)` / `env(viewport-segment-left 1 0)` /
  `env(viewport-segment-width 1 0)` (fallback: a centre fold). Column gap = hinge width
  (`calc(seg1-left - seg0-right)`, 0 on a Fold) + `--evm-hinge-pad` (16px) each side, so no
  text or control straddles the fold. Sections drop the max-width; the Today masthead heads
  the left column; the Agenda header and chip scroller stop at the hinge; the status line and
  env banner centre their text in segment 0.
- Flex mode / tabletop, `(vertical-viewport-segments: 2)`: the wide layout stays (content
  scrolls across the fold as on any page). Dialogs centre in the top segment (scrolling
  inside it); the rail's destinations start under the hinge (the touch half); the Agenda
  pane's actions sit at the pane's foot. App bar, status line and sticky headers are at the
  top; toast and Now pill at the bottom.
- One segment (every normal window): no rule applies; the wide layout is pixel-identical.

**Verified vs not.** Postures were emulated in headless Chromium 151 with CDP
`Emulation.setDeviceMetricsOverride { displayFeature: { orientation, offset, maskLength } }`
(the media features, `env(viewport-segment-*)` and `window.viewport.segments` respond;
`Emulation.setDisplayFeaturesOverride` alone did not, and Playwright's `page.screenshot`
re-sends the metrics and clears the feature, so captures go through `Page.captureScreenshot`).
Not tested on a real Fold: touch gestures, Samsung Internet, real fold/unfold and posture
events, S Pen hover, TalkBack.
