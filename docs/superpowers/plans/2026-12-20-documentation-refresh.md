# In-App Documentation Refresh (3.5.3 → 3.5.8 + post-release PRs)

**File:** `orkui/template/default/docs_modal.tpl` (`ORKDOC_DATA.sections[].articles[]`, bodies are PHP-safe JS string concatenations; `officer: true` marks officer articles).
**Baseline:** docs were last updated 2026-05-29 and cover through 3.5.2 Mask. Everything from 3.5.3 Rose (2026-07-01) through 3.5.8 Dragon II (2026-12-03), plus ~81 merged PRs through 2026-12-16, is undocumented.
**Sources of truth:** `orkui/whats_new_content.php` (release summaries), merged PRs/commits, `docs/` design specs, and the code itself. Docs must describe shipped behavior only — verify against code/templates, never invent UI labels.

## Gap inventory (keyword audit of the current docs found zero coverage for each "New")

| Release / PR | Feature | Docs status | Action |
|---|---|---|---|
| 3.5.8 #545 | Scrollery digital scroll builder; Print My Scrolls; officer single/bulk print (≤200); Court Planner scroll printing; credits | New | **New section "Scrolls"** (WP-A) |
| 3.5.6 | Court Planner (plan, publish, Run at Court, print packet, Record Court, Complete) | New | New article (WP-A) |
| 3.5.6 #551 | Smart Court / Ladder Award Grid, Awards Planned on Future Courts | New | New article (WP-A) |
| 3.5.6 | Recommendations Manager (Manage Recs: grant, add to court, pass down, snooze, dismiss); #605/#607/#609 fixes | New | New article; update `award-recommendations` (WP-A) |
| #596, #532 | Award internal notes; court planner notes | New | Update `giving-awards`, court article (WP-A) |
| #550 | Legend status (In Memoriam) | 1 mention | Update awards/profile articles (WP-A) |
| #533, #526/#527 | Kingdom ladder-award recognition; ladder grid parent-kingdom | Partial | Update `understanding-awards` (WP-A) |
| 3.5.7 #521/#581/#580/#599 | Surveys (build, open, answer from My Amtgard, identity choice, share link, update answers, utilization report) | New | **New section "Surveys"** (WP-B) |
| 3.5.7 #547/#548 | Bonus credits (survey reward, outside-kingdom credits) | New | New article (WP-B); link from `amtgard-classes` |
| 3.5.4 #487 | Qualification Tests (Reeve/Corpora): take, manage, question bank, shared library, SME managers | New | **New section "Qualification Tests"**; update `waivers-dues` Qualifications (WP-B) |
| 3.5.3 #434, #575, #583 | Event planning workspace: schedule, Event Staff + scoped permissions, admission tiers/tickets, feast menu/costs/allergens, Schedule Board | New | New/updated articles in Events (WP-C) |
| 3.5.3, #570 | Sign-In Link + QR, Self-Registration QR, Sign-In Link card | New | New article; update `rsvp-attendance`, `park-attendance` (WP-C) |
| 3.5.3 | Calendar upgrade: Calendar Items, officer-/locals-only, RSVPs, Map view, quick-look, every-X-weeks park days | New | Update `kingdom-events`, `park-schedule`, `events-overview` (WP-C) |
| #600, #515 | Event check-in date, My Amtgard RSVP through end date | New | Fold into WP-C articles |
| 3.5.4 | Weather safety badges, "feels like"; #595/#591/#606 refresh/dormant parks | Partial | Update `weather` (WP-C) |
| 3.5.3 | Custom hero banners (Player/Park/Kingdom/Unit), sizing template | 5 vague hits | Update `heraldry`, overview articles (WP-D) |
| 3.5.5 #491 | Multi-device sign-in (6), Log Out Everywhere | New | Update `logging-in` (WP-D) |
| #597, #529 | Account access help; Sign in with Amtgard "send claim ORK code" | Partial | Update `logging-in`, `forgot-password` (WP-D) |
| 3.5.5 | Unified DataTables toolbar (sort/search/page size/CSV) | New | New article "Working with Tables" (WP-D) |
| #519, #497 | Light-mode contrast, new logo | Minor | Update `dark-mode`, `welcome` (WP-D) |
| #568/#569 | Online attendance + online reports | 6 mentions | Verify/update attendance articles (WP-D) |
| #513 | Public pages & link cards | New | Mention in nav/search or relevant articles (WP-D) |
| #523, #534, #573, #574, #549, #588/#589/#587 | Population Explorer, Award Explorer, Park Activity report, dues-expiry notice, voting months (Painted Skies), slow-report confirm/guardrails | Mostly new | Update `reports-*`, `voting-eligibility`, `waivers-dues` (WP-E) |
| #508/#512 | Release Feature Utilization / recap trends | New (admin) | Admin article update (WP-E) |
| #582, #584, #603, #544 | Admin guide, dashboard cache, authorization list admin-only, session-cap report | Partial | Update `admin-dashboard`, `permissions`, `server-health` (WP-E) |
| #608, #525 | Principality members hold kingdom officer seats; MovePlayer create authority | Partial | Update `principalities`, `kingdom-admin` (WP-E) |
| 3.5.8 etc. | "What's New"/Release Notes pointers | None | `welcome`/`navigation` (WP-D) |

## Work packages (parallel; each agent edits only its own articles in `docs_modal.tpl` using exact-string `Edit`, never whole-file rewrites)

- **WP-A Awards, Courts & Scrolls** — Court Planner, Smart Court grid, Recs Manager, internal notes, Legend, ladder recognition, new **Scrolls** section placed directly after the `awards` section.
- **WP-B Surveys, Bonus Credits & Qualification Tests** — two new sections placed directly before the `reports` section.
- **WP-C Events, Calendar, Sign-In & Weather** — `events`, `live-weather` sections, `park-schedule`, `kingdom-events`.
- **WP-D Accounts, Navigation, Tables, Banners, Attendance** — `getting-started`, `viewer-preferences`, `player-profiles`, `attendance` sections.
- **WP-E Reports, Administration, Kingdom/Principality** — `reports`, `administration`, `kingdoms` principality/admin articles.

## Rules for every article
Plain, end-user voice matching existing articles (h2 title, h3 sections, `<blockquote><strong>Note:</strong>`); `officer: true` for officer-only articles; tooltips/labels exactly as in the UI; no entry-point invention; keep JS string quoting valid (`\'`, `&mdash;`); no emojis; both themes irrelevant (text only). After edits: `php -l`, extract and `node --check` the inline script, unique article ids.

## Verification
1. Syntax: `php -l` and node parse of `ORKDOC_DATA`; duplicate-id check.
2. Coverage: re-run the keyword audit — every "New" row above must have ≥1 hit.
3. Spot-render in the modal via the dev server (Chrome) — nav, search, officer crown icons.
