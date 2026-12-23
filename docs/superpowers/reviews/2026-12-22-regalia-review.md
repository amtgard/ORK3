# Regalia Preferences: product review

Branch `feature/regalia-preferences`, PR #621, reviewed 2026-12-22 against the running app.
Screenshots are in `/private/tmp/claude-501/s/892907875944/scratchpad/regalia-review/`. That folder is temporary, so copy anything worth keeping.

Tags: **[Defect]** I saw it go wrong. **[Gap]** something a user needs is absent. **[Opinion]** is design judgement.

## 1. Verdict

| Area | Verdict | Why |
|---|---|---|
| Access rules, storage, assignments, Court Planner sync | **Keep** | The permission model is careful and the refusals make sense. Fields live in code, so the taxonomy below needs no new value table. |
| Garment and measurement catalog | **Rebuild** | Pieces that need different numbers are merged, common pieces are missing, and one hem length serves both surcoat and cloak. |
| Player page | **Rebuild the flow, keep the parts** | It opens as a 36-field form with no starting point. The silhouettes, line drawing, save code and maker picker can be reused. |
| Maker's work list and sheet | **Revise heavily** | It shows numbers but not what is being made, for which award, by when, or whom to ask. |
| Court Planner regalia UI | **Revise lightly** | It works. It should say whether the measurements exist before promising them. |
| Discoverability | **Build it** | There is one button on the player profile and no announcement. |

The security plumbing is ahead of the product. The feature protects measurements well, but does little to get them entered or to turn them into a finished piece. I would not merge it with the current catalog: once real players have data, splitting a garment means migrating their values and assignments.

## 2. The owner's questions, answered

**Is it easy to use and start?** No. On a 390px phone the first measurement box is 1,389px down, below the notice, silhouettes, units, five tabs and the figure. Nothing says which numbers matter most or what they get you.

**How would a player find it?** By noticing a "Regalia" button on their own profile. The label does not say "measurements", and the 3.5.9 What's New list does not mention the feature.

**How would a maker find it?** From the assignment notification, or through their own Regalia page and "My regalia work". Nothing lets a player find makers. That is a stated non-goal, and I would leave it so for now.

**Does a maker get what they need?** For a sash, nearly. For a crown, a cloak or a tunic, no. See findings 1 to 4.

**Are the types divided properly?** No.
- Split: surcoat from cloak, and headband/circlet/crown from hat.
- Add: tunic, and a no-measurement piece for favors, medallions and chains.
- Merge: "ear to ear over the top" and "top of head to shoulder", for hoods.

**Is there a get-started minimum?** Not today. Three numbers would do it: head, over the head, and sash loop. See section 3.

**Rebuild?** Yes for the catalog and the player page. No for the domain layer underneath.

## 3. Getting started: the proposed tiers

Each number should visibly unlock something. No tier is required, and any piece can be opened directly.

| Tier | What the player gives | What it unlocks |
|---|---|---|
| **0. No tape needed** | Colors I like, colors to avoid, materials to avoid | Belt favor, medallion, chain and other pieces that fit anyone |
| **1. Starter set: three numbers** | 1. Around the head | Headband, circlet, crown or coronet |
| | 2. Shoulder to shoulder over the head | With number 1: a basic open hood |
| | 3. Sash loop | Sash |
| **2. Belt: one number** | Around where the belt sits, over garb | Belt, waist sash |
| **3a. Cloak: two numbers** | Neck; base of neck to cloak hem | Cloak |
| **3b. Tabard: three numbers** | Shoulder width; chest; shoulder to tabard hem (reuses head) | Tabard or open-sided surcoat |
| **4. Fitted clothing** | Tunic length, sleeve length, upper arm, around the hand, hip; waist only if fitted (reuses chest, shoulder, head) | Tunic or shirt, closed surcoat |

The three-number starter matches the headband, hood and sash you named. The belt comes next because the Court Planner already suggests one for every knight, squire, man-at-arms and page.

### What the player sees

```
 Your regalia sizes                                   in | cm
 Three measurements are enough for a headband, a hood or a sash.

 [ figure: only     ]   1 of 3   Around your head
 [ the current line ]   Level, across the forehead, above the ears.
 [ is drawn         ]   [ 22 ] [ 1/2 v ] in
                        No tape? Use string, then a ruler.
                        [ Skip ]              [ Save and next ]
 ------------------------------------------------------------
 READY      Headband   Circlet / crown
 1 MORE     Hood: shoulder to shoulder over the head
 1 MORE     Sash: sash loop
 1 MORE     Belt: around where it sits
 2 MORE     Cloak            3 MORE   Tabard
 ------------------------------------------------------------
 Colors and materials            Who can see this
```

- **First visit:** one measurement at a time, with its line and instructions beside the input. This keeps your preference for editing on the figure.
- **Later visits:** the piece list is the home view. Tapping a piece shows its lines, filled in or missing, then its few style choices.
- **Silhouette:** make it a small "change the drawing" link. It alters no numbers, so it should not be the first decision.
- **Notice:** keep the owner's wording, but show it once in full above the first measurement, then collapsed.
- **Old numbers:** after a year, ask "Still right?" with one button that refreshes the date.

## 4. Revised garments and measurements

### Garments

| Piece | Today | Needs | Optional | Style choices |
|---|---|---|---|---|
| Headband / circlet / crown | Merged with hat | Head circumference | None | Kind; where it sits |
| Hat | Merged with crown | Head circumference | Ear to ear over the top | Notes |
| Hood | Hood / cowl | Head circumference, over the head | Neck, shoulder width (fitted mantle) | Depth; mantle: none, shoulder, elbow |
| Sash | Sash | Sash loop, or belt line for a waist sash | None | Shoulder or waist; which shoulder; width; tails |
| Belt | Belt | Belt line | Tail length | Waist or hip; width; buckle or ring |
| Cloak | Merged with surcoat | Neck, cloak length | Shoulder width (shaped shoulders) | Clasp or tie; hood attached |
| Tabard / surcoat | Merged with cloak | Shoulder width, chest, tabard length, head circumference | Hip (closed sides) | Open or closed sides |
| Tunic / shirt | **Missing** | Chest, shoulder width, tunic length, sleeve, upper arm, hand, hip, head circumference | Waist (fitted) | Sleeve: short, long |
| Favor, medallion, chain | **Missing** | Nothing | None | Colors; notes |

### Measurements

| Measurement | Change | Reason |
|---|---|---|
| Head circumference | Keep, and use for tabard and tunic too | A closed neckline has to pass over the head |
| Ear to ear over the top | Hats only | A crown, circlet, headband or basic hood does not need it |
| Top of head to shoulder | Replace with shoulder to shoulder over the head | A published open-hood pattern uses that one directly, and a player can hold both ends down |
| Neck | Keep for cloak; optional for hood | Sets the neckline curve |
| Shoulder width | Keep; say "ask a helper, or measure a shirt that fits" | Hard to take on your own back |
| Sash loop | Keep; draw it on the chosen shoulder | See finding 7 |
| Belt line | Keep; add "or measure a belt that fits, from the buckle fold to the hole you use" | How belt makers commonly ask for it |
| Belt tail | Keep as optional | A preference, not a fit number |
| Chest | Keep; say what to wear while measuring | Over garb and over a T-shirt give different numbers |
| Waist, hip | Move to fitted or closed garments | Not needed for a cloak or open tabard |
| Hem front, hem back | Replace with one length each for cloak, tabard and tunic | See finding 2 |
| Sleeve, upper arm, around the hand | Add, tunic only | Required for sleeves |

Turn free-text sash width, mantle length and closures into short choices, with notes for anything unusual. In my test "4ish" was accepted as a sash width.

I would not add shoes, gloves, trousers or armor. They are rarely made as surprise gifts and need many more numbers.

## 5. Findings, by impact

### The maker cannot tell what to make

**1. [Gap] An assignment does not say which piece was commissioned.** An officer can only assign "Hat / crown / coronet / circlet" or "Surcoat / cloak". The "Type" on the sheet is the player's general preference, not the order. The notification literally reads "make a Surcoat / cloak for ...". There is no note field. (`maker-home-notification-1280.png`)

**2. [Gap] One hem length covers both a surcoat and a cloak.** The type choice even offers "Both". A knee-length surcoat and an ankle-length cloak cannot both be recorded.

**3. [Gap] The work list omits the job.** It shows player, piece and access end date. It omits the award, court date, who assigned it and whether measurements exist, even when the assignment came from a court award. "Access ends Jun 23, 2027" is easily misread as the deadline. (`maker-work-1280-light.png`)

**4. [Gap] Missing numbers are a dead end.** A maker assigned to an empty profile gets a page of "Not given" and no next step. (`maker-sheet-empty-1280.png`)
- Show "Ready" or "Missing: neck, cloak length" to the assigner before they assign, and to the maker.
- Give the maker an "Ask the officer" action.
- Any reminder to the player must be generic ("Your regalia sizes are incomplete") and must not follow an assignment automatically, or it gives the surprise away.

**5. [Defect] The Court Planner promises measurements that do not exist.** I assigned a belt for a player with no belt measurement. It said "Measurement access given: the maker can now see the Belt measurements." (`court-line-maker-1280.png`)

### Numbers can be wrong without anyone noticing

**6. [Defect] Impossible values save silently.** 230 inches ear to ear and a 2 inch neck both saved and appeared on the maker's sheet. The only limit is above 0 and below 1000. Add a per-measurement "That looks unusual. Keep it?" check that never blocks. (`maker-sheet-filled-1280.png`)

**7. [Defect] The sash drawing ignores the chosen shoulder.** With "Right" selected, the figure still shows the wearer's left. (`sash-right-shoulder-chosen.png`)

**8. [Defect] Tape-measure fractions are refused.** "22 1/2" fails with a message about "up to three decimals". Tapes are marked in fractions, and a phone's decimal keypad may have no space or slash. Accept fractions and offer an eighths picker.

**9. [Gap] A player cannot confirm an old number.** Only changed fields are sent, so re-entering the same value leaves the old date. Makers cannot tell "still correct" from "forgotten". (From code.)

**10. [Gap] The sheet does not say what the numbers mean.** Add one line: "Body measurements. No ease or seam allowance added."

### Getting started and phones

**11. [Defect] Phone instructions are off screen while typing.** With Chest centered on a 390 x 664 screen, the figure had scrolled almost entirely away and the how-to began below the bottom edge. A real keyboard hides more. Desktop has a milder version: at 1280 x 900 the how-to starts at 1,182px on first load. Put the instruction inside the active box. (`phone-editing-chest-390.png`)

**12. [Gap] No starting point, progress or reward.** The page shows 36 different fields across five tabs, all equal. (`regalia-empty-full-390-light.png`)

**13. [Opinion] The first tab opens on the wrong number.** It highlights "Ear to ear over the top", which only a hat needs, ahead of head circumference.

### Finding it

**14. [Gap] One vague entry point.** I suggest:
- Rename the player's button to "My sizes" or "Regalia sizes".
- Add a My Amtgard card, "Could someone make you a sash?", until the starter set is done or dismissed.
- Add a What's New item.
- Show "Regalia work" in the account menu when someone has assignments or has been picked as a maker.

**15. [Gap] Coordinators have no home.** They are appointed to look after a whole kingdom, but must open players one at a time. Give them one page: open assignments, dates needed, and which recipients are missing sizes. Show readiness there, not the numbers.

### Privacy and wording

**16. [Gap] A cloak maker sees chest, waist and hip.** Access follows the garment, and cloak is merged with surcoat. Splitting them fixes this without touching the access code.

**17. [Opinion] Court Planner labels are shortened too far.** "Hat" stands for a coronet and "Surcoat" for a cloak. The full name is only in a tooltip, which phones do not show well. The new piece names solve this.

**18. [Opinion] Check the automatic sash for Masters and Paragons.** The planner pre-ticks a sash for both. AmtWiki search excerpts tie masterhoods to belt favors and the phoenix instead. You know the custom better than I do.

**19. [Opinion] Show the recipient's heraldry on the maker's sheet.** The ORK already holds it, and it is often what goes on the piece.

### What works well

- The recipient's own page never lists assignments, and officers are told the player is not informed.
- No sideways scrolling on the player page at 1280 or 390px, and dark mode is readable.
- Values show in both units, print drops the controls, and Save is always reachable.
- Marking a piece done, and the state chips in the Court Planner, are clear ideas worth keeping.

## 6. Suggested order of work

| Step | Work | Size |
|---|---|---|
| 1 | New catalog: garments, measurements, needed/optional flags, a `readiness` function. Update suggestions and tests. | Medium |
| 2 | Input fixes: fractions, unusual-value check, sash side, "Still right?" | Small |
| 3 | Rebuild the player page: starter flow, piece list, instruction beside the input | Large |
| 4 | Assignments: specific piece, note, award, court date, assigner, readiness. Work list and sheet. | Medium |
| 5 | Court Planner: new piece names and an honest readiness message | Small |
| 6 | Entry points: button name, My Amtgard card, What's New, account menu | Small |
| 7 | Coordinator page | Medium |

Steps 1 to 6 belong before release. Step 7 can follow. The regalia tables have not shipped, so step 4's extra columns can go into the existing migration. If you want something smaller, do 1, 2, 5 and 6, and put the starter card above the present page.

## 7. Decisions for the owner

1. Hold PR #621 for the new catalog? I recommend yes.
2. Is the starter set head, over the head, and sash loop, with belt next? I recommend yes.
3. Include tunics now? I recommend yes in the catalog, as the last tier.
4. Add favors, medallions and chains as a piece with no measurements? I recommend yes.
5. May officers send a generic "please complete your sizes" reminder? I recommend yes, never triggered by an assignment.
6. Do Masters and Paragons get a sash by default?

## 8. Basis and limits

**From sources**
- Open hood from shoulder-to-shoulder over the head plus head circumference: [Sidney Eileen](https://sidneyeileen.com/sewing-2/tuts-costume/costume-drafting/medieval-open-hood-pattern/).
- A more fitted hood also uses face, neck, shoulders and crown-to-shoulder: [14th-century hood notes](https://matsukazesewing.blogspot.com/2014/12/14th-century-womens-hood-documentation.html).
- A simple semicircle cloak from base of neck to floor alone: [Bucknell cloak pattern](https://eg.bucknell.edu/~lwittie/sca/garb/cloak.html). Neck setting the inner curve came from search summaries.
- Beginner tunic list with length, chest, waist, sleeve, head and hand: [Atlantia class handout](https://wiki.atlantia.sca.org/images/a/ac/Basic_Tunic_Class_23MAY24.pdf).
- Belt from buckle fold to most-used hole: search summaries of several belt makers, for example [Hebtro](https://hebtro.co/how-to-measure-for-a-custom-leather-belt/).
- Amtgard belt, favor and sash customs: search excerpts of AmtWiki only. The site refused direct reading.

**My judgement:** the tier boundaries, the tabard and hat lists, upper arm for tunics, difficulty of self-measuring, and which pieces are common gifts. Ask two or three working regalia makers to check section 4 before building it.

**Seen running:** player, officer, maker and kingdom-officer pages, and a Court Planner belt assignment. The player page was checked at 1280 and 390px in light and dark. The maker's pages were checked at desktop light and phone dark, and the kingdom panel at desktop light only.

**Not checked:** a real phone or its keyboard, Safari, screen readers, a signed-in coordinator, renewal, expiry, mark-done, and the existing automated tests.
