# Regalia Preferences: Design Spec

**Date:** 2026-12-02
**Status:** Approved by owner 2026-12-02
**Branch:** `feature/regalia-preferences` (from `upstream/master` at `8acca60ea`)

Items marked **(call)** were settled by the author of this spec, not discussed with the owner. Everything else the owner decided or approved.

## 1. Intent

Players keep a measurement and style profile that they can update at any time. Regalia makers draw on it to make pieces that are the right size and shape and that suit the recipient. Many pieces are surprises (a knight's sash), so a maker must be able to get the numbers without the recipient being told.

## 2. Goals, non-goals, anti-goals

**Goals**
- An interactive tool: pick a body silhouette, see each measurement drawn on it, type the number onto the drawing, read how to take it.
- Style choices, colour preferences and material concerns alongside the measurements.
- A permission gate: the player, officers, kingdom regalia coordinators, makers the player picks, and makers assigned to a specific piece.

**Non-goals (this version)**
- Reference photo uploads, order or payment tracking, a public directory of makers.
- Wheelchair or other seated silhouettes and seated-only measurements (removed by the owner).
- Youth handling. The owner's decision: the ORK does not distinguish adults from children and does not want to know. Treat every player as an adult. Adults overseeing children are responsible for policy compliance. Add no age field, flag or prompt.
- Kingdom-defined garments or fields.
- Any SOAP or JSON service exposure.

**Anti-goals (failure even if it works)**
- Measurements readable by anyone outside the access table in §6.
- A recipient learning of a surprise through this feature.
- The form inviting private health information.

## 3. Approaches

| | Approach | Trade-off |
|---|---|---|
| **A (picked by owner)** | Field catalog defined in code; database stores one row per player per value | Per-value "last updated" dates and no migration for a new field; changing a field needs a release |
| B | One wide table, as `ork_mundane_dietary` does | Familiar and easy to query; every field needs a migration and per-value dates double the columns |
| C | Catalog in the database, editable by kingdoms | Most flexible; much larger, and custom measurements would have no drawn lines |

## 4. Silhouettes, garments and fields

**Silhouettes:** four, named by shape only: **Tapered, Straight, Curved, Full**. The silhouette changes only the drawing (and how-to wording where needed). Switching never changes or erases values.

**Required notice**, shown prominently on the player's Regalia page, wording as given by the owner (one spelling error corrected):

> Amtgard acknowledges that regalia may fit differently on different body types, including limb differences, users of mobility devices, etc. Please enter the best approximation of measurements as necessary and specify any special handling in the notes. Please do not enter private health information into the ORK.

**Measurements** are each entered once and shared by every garment that uses them. All are optional. Each shows when it was last updated and has how-to text.

| Key | Label | Garments |
|---|---|---|
| `head_circumference` | Head circumference, where the piece sits | Head, Hood |
| `head_over_top` | Ear to ear over the top | Head (hats), Hood |
| `neck` | Neck | Hood, Surcoat/cloak |
| `head_to_shoulder` | Top of head to shoulder | Hood |
| `shoulder_width` | Shoulder width | Hood, Surcoat/cloak |
| `sash_loop` | Full loop, shoulder to opposite hip and back | Sash |
| `belt_circumference` | Around where the belt is worn, over usual garb | Belt |
| `belt_tail` | Preferred hanging tail length | Belt |
| `chest`, `waist`, `hip` | Chest, waist, hip | Surcoat/cloak |
| `hem_front`, `hem_back` | Shoulder to desired hem, front and back | Surcoat/cloak |

**Style fields per garment** (the field list beyond the sash is a **(call)**):

| Garment key | Fields |
|---|---|
| `head` (Hat / crown / coronet / circlet) | Type (hat, crown, coronet, circlet), notes |
| `hood` (Hood or cowl) | Depth (shallow, regular, deep), mantle length, notes |
| `sash` | Shoulder worn on (left, right), width, end shape, notes |
| `belt` | Worn at (waist, hip), width, buckle or closure, notes |
| `surcoat` (Surcoat / cloak) | Which (surcoat, cloak, both), closure, lining and sides, notes |

**Style for all pieces:** favourite colours, colours to avoid, preferred materials, materials to avoid, overall style, general notes **(call: general notes)**. "Materials to avoid" never asks why.

**(call)** Units: the player picks inches or centimetres for the whole profile. Values are stored in centimetres as `DECIMAL(10,5)` and converted for display. Inch input takes up to three decimals (so eighths work) and centimetre input up to two; a value must read back unchanged in the unit it was typed in. Free-text fields are capped at 500 characters and escaped on output.

## 5. Screens

**Player's Regalia page** (opened from a "Regalia" entry on the player profile). Layout "on the figure", chosen by the owner from mockups: garment tabs; the chosen garment's measurement lines drawn on the silhouette; the input sits in the label on each line, with how-to text below; no side inspector. The garment's style fields sit with it. Below: style for all pieces, then "Who can see this", which says in plain words that park and kingdom officers, the kingdom's regalia coordinators and assigned makers can see it, and lets the player add and remove their own makers.
**(call)** On narrow screens the line labels may move below the figure, keyed to numbered lines.

**Maker's "Regalia work" page:** a list of whom they are assigned to, which piece and when access ends, plus the players who picked them. Opening one shows a read-only, printable sheet. **(call)** Reached from the maker's own Regalia page and from the assignment notification.

**Officer or coordinator viewing a player:** the same profile entry opens the full profile read-only, plus the list of that player's assignments with add, renew and remove.

**Coordinator management:** kingdom officers add and remove coordinators from the kingdom's page in `revised-frontend`.

## 6. Access

| Who | Sees | How it ends |
|---|---|---|
| The player | Own profile, view and edit | Never |
| Officers over the player's park or kingdom | Everything, view only | When their authority ends |
| Regalia coordinators of the player's kingdom | Everything, view only | When removed |
| Makers the player picks (any player, any kingdom) | Everything, view only | When the player removes them |
| Assigned makers | Only the assigned garment's measurements and style, the style-for-all-pieces fields and the silhouette; only that player | See §7 |

Only the player can edit a player's measurements, style or picked makers.

- **(call)** "Officer" means `HasAuthority(uid, AUTH_PARK, park_id, AUTH_EDIT)` for the player's current park (which already walks up to the kingdom, a principality's parent and ORK admins), or the kingdom equivalent when the player has no park. That includes anyone granted edit authority there, not only titled officers.
- A kingdom's coordinators cover its parks and its principalities. A principality may also appoint its own, who cover only it.
- Kingdom officers (`AUTH_KINGDOM`, `AUTH_EDIT`) appoint and remove coordinators. **(call)** Coordinators must be players of that kingdom or its principalities.
- Access follows the player's **current** park and kingdom; it is evaluated on every read.
- **(call)** A suspended or penalty-boxed viewer gets no access through coordinator, picked-maker or assignment rows.
- **(call)** A Legend (In Memoriam) profile is shown to no one and takes no new assignments; open assignments end. Undoing Legend status makes the profile visible again but does not restore ended assignments.
- All reads go through **one** domain method that answers "what may viewer V see of player P" and returns only the permitted fields. No page or endpoint filters on its own.

## 7. Assignments

One assignment is (recipient, maker, garment), optionally tied to a court award.

- Created by an officer or coordinator with authority over the **recipient**, from the recipient's profile or through the Court Planner.
- The maker gets an ORK notification. The recipient gets nothing, and the recipient's own view never lists assignments, including when the recipient is an officer looking at their own profile.
- Expires six months after creation. An officer or coordinator can renew it for six months from today. The maker cannot.
- Ends when: the maker marks the piece done; an officer or coordinator removes it; it expires; or the court events below happen. Ended rows are kept with who and why.

**Court Planner.** The award editor's existing regalia maker field (`ork_court_award.regalia_maker_id`) gains garment checkboxes, pre-ticked where the award name makes the piece obvious (**(call)**: the mapping is the builder's). This edits an existing control in `orkui/template/default/Court_detail.tpl`; it adds no new entry point there.

- **(call)** The ticked garments are stored with the court award, separately from assignments, so the planner keeps showing what was wanted after access ends. The planner's live sync between editors carries them like the maker field.
- Assignments are created only when a save **changes** the maker or newly ticks a garment, with at least one garment ticked. No garment ticked means no access. The planner sends the maker on every award save, so an unrelated edit (notes, comment) must never recreate or extend an assignment that expired, was marked done or was removed.
- **The person saving must be an officer or coordinator over the recipient.** Otherwise the maker credit still saves, no access is created, and the planner says so. Without this, anyone able to edit a court could grant a friend access to any player.
- Changing or clearing the maker, unticking a garment, removing or cancelling the court award, or setting regalia tracking to Complete or Not Needed (`regalia_status` 2 or 5) ends the matching assignments.
- **(call)** Cycling tracking off "done" does **not** restore access, because anyone who can manage a court can click it. An officer or coordinator over the recipient restores it by re-ticking the garment or adding the assignment again. When a maker marks done and no other open assignment remains for that court award, its `regalia_status` becomes 2.
- **(call)** Existing regalia maker values are not backfilled. Copying or prepopulating courts creates no assignments. The separate court artisan list is untouched.
- Moving a line to another court keeps its pieces and its assignments exactly as they were: it is the same award for the same recipient and maker, and access rests on authority over the recipient, not over the court. A move neither ends nor renews access.
- A finalized ("given") award does not by itself end an assignment; pieces are often finished later.
- "Removed or cancelled" has several code paths in `class.Court.php`, each needing the end hook: `removeAward` (hard delete, also reached by pass-to-local), `skipAward`, `cancelUnresolved` (including whole-court cancel), `reconcileGrantForRecommendation` with `'remove'`, and the commit path that reverts a line to cancelled. Ended assignment rows must survive deletion of their court award. Reviving a cancelled line through `addAward` restores no access.

## 8. Build constraints

- New domain class(es) under `system/lib/ork3/` hold all SQL and the field catalog; `Model_Regalia` is the only membrane; controllers and templates never touch `$DB`.
- Not added to the JSON or SOAP service whitelists, and nothing is added to `class.Player.php`'s public surface (that class is service-exposed).
- Pages live in `revised-frontend`, plain PHP templates, plain JavaScript, inline hand-drawn SVG; no new libraries. Dark mode and phone widths are required. Tables use DataTables, tooltips `data-tip`, no native `alert`/`confirm`. Player search uses the existing custom dropdown pattern; the picked-maker and assign-maker searches are deliberately global **(call)**, coordinator search is kingdom-scoped.
- Writes require a logged-in session and POST, and re-check permission server-side.
- Tables (shape is the builder's): profile (silhouette, unit), values (player, field key, value, updated time), picked makers, coordinators, assignments.
- New migration in `db-migrations/`, classified in `tools/ork-db/manifests/migration-classification.json5`; it deploys before the code.
- **(call)** `Player::MergePlayer` must carry data over: the surviving player keeps their own values, takes any key they lack from the merged record, and picks, coordinator rows and assignments are re-pointed without duplicates.
- **(call)** A player removes data by clearing fields; there is no separate delete-profile button.
- Tests: unit tests for every row of §6 including refusals, the Court Planner authority rule, and expiry; browser specs for the player, maker and officer paths using test accounts.

## 9. Left to the builder

Class and route names, table definitions, silhouette artwork, how-to wording, print styling, award-name-to-garment mapping.
