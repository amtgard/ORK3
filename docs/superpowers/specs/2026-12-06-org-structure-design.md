# Org Structure (Staff Listing + Org Chart) — Design

Date: 2026-12-06
Branch: `feature/front-door`
Status: draft, awaiting approval

## Intent

Amtgard International's staff pages (Board of Directors, Team Leads, the planned `/staff`)
are hand-typed `staff_roster` blocks: each person is free-text JSON inside
`ork_cms_block.fields_json`. There is no notion of a *position*, no reporting line, no term
history, and a person who appears on two pages is edited twice. An org chart cannot be
derived from that.

Goal: make **ORK the administrative CRM** for who sits in which seat and who reports to
whom, with a purpose-built ORK Admin tool to maintain it, and have **OGRE read that data**
to render both a staff listing page and an org chart. Because holders are real ORK players,
the same data can drive profile recognition (nameplate/pill).

## The organisation being modelled

Two parallel roots (a forest, not one tree):

```
Board of Directors                 AICOM (Amtgard International Circle of Monarchs)
   └─ Executive Director                └─ Executive Committee (reports to AICOM)
        └─ Associate Directors
             └─ volunteer teams
```

- **AICOM** members are currently drawn from ORK officer data: the **Monarch of each
  kingdom**. Principalities and Grand Duchies do not count. AICOM also has a *Senator*
  concept; that is deferred to the officer-expansion work on a separate branch and is out of
  scope here (the design must not preclude adding Senator seats later).
- **Executive Committee** is assigned by hand; it reports to AICOM.
- **Board of Directors** is assigned by hand; the Board and AICOM are parallel, neither
  reports to the other.
- **Executive Director** reports to the Board; Associate Directors report to the
  Executive Director; each has a volunteer team beneath them.

## Goals

1. One source of truth for seats, holders and reporting lines, stored in ORK core.
2. An ORK Admin tool to define the structure and assign players to seats.
3. OGRE blocks that render a staff listing and an org chart live from that data.
4. Delegated editing: a seat can carry an edit capability over its own subtree, so the
   Executive Director can maintain everything beneath her without being an ORK admin.
5. Holder history (start/end dates) so past holders are retained, not overwritten.
6. Seats whose holder is derived from ORK officer data (AICOM), so a monarch change in a
   kingdom updates the chart automatically.
7. Holders being real players enables profile recognition (a pill such as
   "Board of Directors · Treasurer").

## Non-goals

- Kingdom- and park-level org charts. Tables carry `scope_type`/`scope_id` so they can be
  added later, but v1 is `global` only.
- Senator seats and any officer-expansion (separate branch); principality/Grand Duchy
  monarchs in AICOM.
- Replacing ORK officers or touching `Authorization`/officer semantics. Derived seats
  *read* officer data; they never write it.
- Migrating existing `staff_roster` blocks. They keep working and remain the fallback.
- Rich-text bios or per-person layout overrides.

## Anti-goals (would be a failure even if it "works")

- Publishing a player's real (mundane) name or email against their explicit wishes.
  Persona is the default public name; `public_office` may default real-name display on,
  but never overrides an explicit "do not share" or turns on personal email.
- A second, divergent copy of officer data. Derived seats must resolve at read time.
- Delegated editors escaping their subtree (see Permissions).
- Anonymous JSON-service exposure of anything beyond the public projection: the JSON
  service exposes every public method of whitelisted classes, so non-public methods need
  an `_` in the name.

## Constraints (project rules this must honour)

- SQL only in `system/lib/ork3/`; `orkui/model` is the only membrane to controllers/templates.
- New migration under `db-migrations/`, classified in the migration classification file;
  APCu schema cache needs a php-fpm reload after ADD COLUMN.
- Admin UI follows the shared `.rp-*` tool-page shell, DataTables for tabular data,
  `data-tip` tooltips, dark mode, custom `kn-ac-results` player search (scoped, `&q=`),
  no native confirm/alert/prompt, human-readable dates.
- Player search for holders is a deliberate **global** search (seats are org-wide) — it joins
  the documented list of intentional unscoped searches.
- OGRE blocks follow the existing block pattern (`frontdoor/blocks/{type}.tpl` partials,
  `_blockCatalog()` / `_starterBlock()` / editor branch in `_block_editor.tpl`) and the
  CMS render cache conventions used by `kingdom_officers`.

## Approaches considered

- **A. ORK-core seat/holder tables + Admin tool + OGRE blocks (chosen).** Real hierarchy,
  history, derived AICOM seats, delegated permissions, and profile recognition from one
  source. Most work.
- **B. Add `reports_to` to `staff_roster` block JSON.** Smallest change, but no derivation
  from ORK, no sharing across pages, no history, no profile recognition. Rejected.
- **C. Extend the ORK officer tables with international roles.** Crosses into core
  authorization and the officer model; riskier and not CMS-shaped. Rejected.

The user chose A, with ORK as the CRM and OGRE as the display layer.

## Data model (ORK core; names indicative, builder finalises)

- **body** — a named group: AICOM, Executive Committee, Board of Directors, Executive
  Director's staff, and each team. Fields: id, name, slug, sort, optional parent body.
- **seat** — a position within a body: id, body_id, `parent_seat_id` (nullable; null = root,
  which gives the two roots), title, sort, `holder_mode` (`manual` | `officer`), for
  `officer` seats an officer-role selector (e.g. kingdom Monarch), `can_edit_subtree`
  (see Permissions), optional public `contact_email` (see Contact), and `public_office`
  (see Name visibility). Constraint: no cycles; one parent per seat.
- **holder** — assignment of a player to a seat: id, seat_id, mundane_id, start_date,
  nullable end_date, `contact_mode` (see Contact). **A seat can have several current
  holders** (Board Member, Volunteer, Executive Committee Member); seats are real positions
  (Treasurer, Associate Director – Technical Resources, Volunteer), not one per person.
  Current holders = rows with no past end_date. Derived (`officer`) seats have no manual
  holder rows; they resolve from officer data at read time. Real-name sharing is **not** on
  this row — see Name visibility.
- Every table carries `scope_type`/`scope_id` (`global`, 0) for later extension.

## Permissions (delegated editing)

- ORK super-admin (existing admin authority) can edit everything.
- A seat flagged `can_edit_subtree` grants its **current holder** edit rights over that seat's
  descendant seats and their holders: assign/vacate holders, rename and reorder descendant
  seats, add descendant seats beneath it. Scope is the downward chain from that seat only.
- A holder-row grant works for **any** current holder of a flagged seat (several may share it).
- Delegated editors **cannot** edit the seat itself, its ancestors or siblings, change its
  parent, change `can_edit_subtree` flags, or touch bodies outside their subtree. Granting or
  moving the flag is admin-only, to prevent privilege escalation.
- Effective rights are computed per request from current holders (no cached grants), so a
  seat changing hands moves the editing right with it.
- Every edit is gated server-side in the lib, not just hidden in the UI, and audited via
  the existing danger-audit mechanism.

## Name visibility (consent)

Players control whether their real name is shared; the persona is always the default public
name. Setting is player-owned, in ORK (a profile setting, with states: unset / share / do not
share), and applies everywhere the player appears, including derived AICOM seats.
To be ready for roles where publication is expected (e.g. a public Board of Directors), a
seat or body may be marked `public_office`: for a player in such a seat, **unset resolves to
shared**. An explicit "do not share" from the player always wins (author's call — confirm).
Roster/chart/profile output goes through one resolver so the rule lives in a single place.

## Contact information

Two kinds of public contact, both optional and shown only when set:
- **Seat contact** — a role address stored on the seat (e.g. `technicalad@amtgard.com`).
  Survives changes of holder; admin/delegate-editable like other seat fields.
- **Holder contact** — a holder's `contact_mode`: `none` | `seat` | `personal`. `personal`
  publishes the player's own ORK email and is allowed only when that player has opted in to
  sharing it (a profile setting, same pattern as name sharing; `public_office` does **not**
  default it on). Emails are never published for any other reason; the player record's email
  is read only server-side at render time for opted-in holders.
Contact output is obfuscated or form-linked per builder's choice to limit scraping.

## Admin tool (ORK Admin)

A new Admin page on the shared tool-page shell with three jobs: define bodies/seats and
parent links (admin only); assign/vacate holders with dates (admin, or delegated editor
within their subtree); mark a seat as derived from ORK officers. Delegated editors see only
the subtrees they may edit. Structure is shown as an editable tree with DataTables lists for
holders and history.

## OGRE rendering

- New blocks `org_roster` (staff listing, grouped by body, honouring the consent rule and
  reusing the roster card/modal look) and `org_chart` (tree drawn from seats and parents,
  both roots side by side). Both read via a model class, self-sourcing like
  `kingdom_officers`, with render-cache invalidation on any structure/holder change.
- The existing `staff_roster` block is untouched and remains available.
- Vacant seats render per a block option (hide, or show "Vacant").

## Profile recognition

A read method on the lib returns a player's current seats; the profile shows a pill such as
"Board of Directors · Treasurer". Exact placement relative to the nameplate and officer
badges is left to the builder after reading `Playernew_index.tpl`.

## Calls made by the author (not yet confirmed by the user)

- **One reporting hierarchy.** `seat.parent_seat_id` is the only reporting link. A body is a
  label/grouping for display and carries no parent. A seat's parent may sit in a different
  body (Executive Committee seats hang under AICOM). Cycle checks run on seats only.
- **Photos and bios belong to the holder row**, author-supplied from the CMS media library;
  player avatar is never auto-published. (Contact email is now covered by its own section.)
- **Delegated-editor boundary.** Within their subtree a delegate may add, rename, reorder,
  move (within the subtree) and delete seats, and assign/vacate holders. They may not change
  `holder_mode`, set or clear `can_edit_subtree`, or alter bodies. A derived (`officer`) seat
  cannot carry `can_edit_subtree`.
- **Derived seats in v1** have no holder history and no profile pill of their own (monarchs
  already show officer badges); they are excluded from Goals 5 and 7.

## Left to the builder

Table/column names and exact migration; chart rendering technique (CSS tree vs SVG);
vacant-seat default; pill placement and styling; seed data for the four groups; how derived
officer seats are mapped to roles; where the player-owned sharing settings are stored.

## Testing

Lib unit tests (tree integrity, cycle rejection, subtree-permission matrix including the
escalation cases, current-holder resolution, derived-seat resolution); curl tests for admin
AJAX as admin / delegated editor / outsider; render check of both blocks in light and dark;
consent tests (unset / share / do-not-share, with and without `public_office`; personal email only when opted in); JSON-service exposure check.
