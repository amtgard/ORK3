# Regalia rebuild, part 2: player and maker experience

Date: 2026-12-22. Branch: `feature/regalia-preferences`. Scope: the player page, maker work list and sheet, coordinator desk, entry points, copy and states.

**Boundaries with the other parts.** The catalog part owns the final list of measurements, pieces and sufficient sets. The Court Planner part owns the item editor, Resource Planning and court documents. Names and numbers in the wireframes here are examples. Section 13 lists what this part needs from the others.

**How this was decided.** No user was available, so the usual design interviews were skipped and every choice is recorded in section 14. There is no PRODUCT.md, so product context comes from the owner's decisions, the earlier review, the code and the screenshots. Anything marked **(assumption)** has not been tested with players or makers.

## 1. The idea in one screen

One flat, numbered list of measurements. One figure. One editor. One shelf of pieces that light up.

- A **measurement** has the same number everywhere: figure, list, paper card and maker sheet. A helper can call out "number 5".
- A **piece** is ready when any one of its sufficient sets is complete. Otherwise it names what is missing.
- The guided start and the later editing view use the **same editor**. The guide only decides which measurement comes next.
- "Ready" means a maker has enough numbers. It never means something is planned, and the page says so.

The first three measurements are around the head, shoulder to shoulder over the head, and the sash loop. They cover the owner's three pre-selected pieces: circlet, hood and sash.

## 2. Critique of today's screens

### Scores

Scored by one reviewer from the screenshots and code, 0 to 4 for each of Nielsen's heuristics. The running app was not opened for this part.

| Heuristic | Score | Main reason |
|---|---|---|
| Visibility of system status | 2 | Save state is clear; progress and sufficiency are absent |
| Match with the real world | 2 | Tape fractions refused; five merged garment names |
| User control | 3 | Discard and in-row confirmation work; no undo |
| Consistency | 3 | One visual system; numbers restart per garment |
| Error prevention | 1 | 230 inches ear to ear saves silently |
| Recognition over recall | 2 | On a phone, instructions and input are never visible together |
| Flexibility | 1 | One path for every player, no paper or helper route |
| Focused design | 2 | 36 fields with equal weight |
| Error recovery | 2 | Errors sit by the field but blame the format |
| Help | 3 | Good how-to text, badly placed on phones |
| **Total** | **21/40** | Acceptable, with a weak first visit |

### Cognitive load

It fails six of eight checks: single focus, chunking, hierarchy, one thing at a time, few choices, and progressive disclosure. Grouping is sound. Working memory also fails on phones.

### What to fix first

| Priority | Problem | Answer here |
|---|---|---|
| P1 | No starting point or reward | Guided start, section 4 |
| P1 | A maker cannot tell what to make, for when, or what is missing | Job cards and sheet, section 8 |
| P1 | Implausible numbers pass silently | Soft checks, section 5 |
| P1 | Phone figure, instructions and input are separated | One-card editor, section 6 |
| P2 | Five tabs hide the fact that one number serves many pieces | Flat list and piece shelf |
| P2 | Four body shapes are the first decision, though they change no numbers | "Change the drawing" link |
| P2 | Six free-text style boxes get "Not given" | Color and material choices, section 7 |

### Keep

The line drawing and its solid/dashed convention, tape-orange accent, silhouettes, both-unit display, in-row confirmation, neutral read-only view, and the server's access rules.

Drop the thick colored edge on every measurement card. It gives all cards equal emphasis. Only the active card gets the accent.

## 3. Approaches considered

| Approach | Good | Bad | Verdict |
|---|---|---|---|
| A. Wizard, then a form | Simple first visit | Two interfaces to build and learn | Rejected |
| B. Pick a piece first, then measure | Clear purpose | Repeats shared measurements; asks players to guess what they might be given | Kept as a side door |
| C. Flat list, figure and piece shelf, with a guide that walks the list | Matches the owner's model; one editor; overlap is visible | Needs a strong first screen to avoid looking like a form | **Chosen** |

## 4. Getting started: the first 60 seconds

**Goal:** the first piece lights up on the first saved number. With a tape in hand that should take about a minute **(assumption)**.

| Moment | What happens |
|---|---|
| Arrive | Start panel. No form is visible. |
| Read | What it is for, the owner's notice in full, units |
| Tap Start | Figure zooms to the head with one line drawn |
| Type 22, tap 1/2 | Readback shows both units |
| Save and next | "Unlocked: headband, circlet, coronet, crown" and those pieces light up |

### Start panel

```
+--------------------------------------------------------------+
| Regalia sizes                                                |
| Give your regalia makers three numbers. That is enough for   |
| a circlet, a hood and a sash.                                |
|                                                              |
|   (1) Around your head     (3) Over your head     (11) Sash  |
|       [small drawing]          [small drawing]    [drawing]  |
|                                                              |
| You need a soft tape measure, or string and a ruler.         |
| A helper makes number 3 easier.                              |
|                                                              |
| +----------------------------------------------------------+ |
| | Amtgard acknowledges that regalia may fit differently    | |
| | ... (owner's wording, in full, unchanged)                | |
| +----------------------------------------------------------+ |
|                                                              |
| Measure in  (o) inches  ( ) centimetres                      |
|                                                              |
| [ Start measuring ]   Show me the full list                  |
| Who can see my sizes?                                        |
+--------------------------------------------------------------+
```

- Shown only while the player has no measurements and has not chosen "Show me the full list".
- "Start measuring" is the only filled button.
- The unit default is inches. The choice is saved with the first measurement.
- After the first save, the notice collapses to one line: "Fit and privacy note", which expands in place.
- A link to one measurement (`#m=11`) or one piece (`#piece=hood`) skips the panel. In that case the full notice appears above the editor until the first save.

### Guided order

1. Around the head
2. Shoulder to shoulder over the head
3. Sash loop
4. Then stop, and show the finish panel

The guide never chains into another set by itself. Three promised means three asked.

### Finish panel

```
| That is the starter set.                                     |
| READY  Headband  Circlet  Coronet  Crown  Hood  Sash         |
|                                                              |
| 1 more unlocks a belt: around where your belt sits.          |
| [ Add belt line ]   [ Choose colors ]   Finish for now       |
```

If any starter number was skipped, the title is "Saved. Come back any time." and the panel lists only what is actually ready.

## 5. The measurement editor

This is the core component. The guide, desktop figure, phone list and piece view all use it.

### Anatomy

```
+-----------------------------------------------+
| (1) Around your head              Not given   |
| Level across your forehead, above the ears.   |
| Snug, not tight.                              |
|                                               |
| [ 22 1/2          ] in                        |
| [1/8][1/4][3/8][1/2][5/8][3/4][7/8]           |
| 22 1/2 in  =  57.15 cm                        |
|                                               |
| [ Save and next ]   Skip                      |
| No tape? Cannot measure this?                 |
+-----------------------------------------------+
```

### Behavior

- **Saving is explicit.** Enter or the button saves one measurement. Leaving the card never saves a half-typed number.
- **Drafts are kept.** Opening another card keeps the typed value and marks the row "Not saved". Leaving the page with a draft uses the existing browser guard.
- **Skip** appears only while the box is empty. Once something is typed it becomes **Clear**.
- **Button wording** depends on context: "Save and next" in the guide, "Save" when editing one number.
- **After saving**, the row shows the value, "Saved", and Undo for that change until the next save. Undo restores the previous value and its original date.
- **Same number again** refreshes the date. The action is "Still right".
- **Clearing a saved number** asks in the card: "Remove this size? Hood will no longer be ready. [Remove] [Keep]".
- **No tape?** expands: "Wrap string, mark where it meets, then lay it on a ruler."
- **Cannot measure this?** expands: "Skip it, or tell your maker what works in the notes." It links to the notes box. A note never counts as a measurement.

### Fractions and units

Accept all of these in inch mode:

| Typed | Read as |
|---|---|
| `22.5`, `22 1/2`, `22-1/2`, `22½`, `22 1/2"` | 22 1/2 in |
| `22 5/16` | 22 5/16 in |
| `5' 4"` | 64 in |
| `57 cm` or `57,15 cm` | 57 or 57.15 cm, converted |
| `221/2` | Refused: "Put a space before the fraction, like 22 1/2." |

- Denominators are 2, 4, 8 and 16. One sixteenth of an inch is 0.15875 cm, which fits the existing five-decimal column exactly.
- Fraction buttons put or replace the fraction after the whole number. Tapping the selected one removes it. They are needed because a phone's decimal keypad may have no slash or space.
- Fraction buttons are hidden in centimetre mode. A comma works as a decimal point.
- Show a fraction when the value is an exact sixteenth. Otherwise show a trimmed decimal.
- Changing units converts the display. It never rewrites a saved value. A draft is converted too.
- Error copy: "I could not read that. Try 22 1/2 or 22.5."

### Soft checks

Each length has a usual range in the catalog. Outside it, the first Save changes nothing and shows one question in the card:

> **230 in is unusual for this measurement.** Check the tape, or keep it if it is right.
> [ Change it ]  [ Keep 230 in ]

- **Unit slip:** 57 in for a head, when 57 cm is in range, offers "Did you mean 57 cm?" with a one-tap fix.
- Checks never block a valid length and never use the words "wrong", "too big" or "too small".
- A kept value is remembered as confirmed, so the player is not asked again. Makers see "Confirmed by the player".
- Ranges must be wide. They catch typing mistakes, not unusual bodies.

### Unlocking

The save response returns the new state of every piece. The page does not calculate sufficiency itself, so the player page, Court Planner and maker sheet cannot disagree.

1. The measurement line on the figure turns solid and its number is filled.
2. Newly ready pieces change from outline to filled, with a check and the word "Ready", over 200 ms.
3. A status line says "Unlocked: headband, circlet, coronet, crown."
4. One nudge follows: "1 more unlocks a hood: shoulder to shoulder over the head. [Add it]"

With reduced motion the change is immediate. There is no confetti, sound or point score. State is never shown by color alone.

**Choosing the nudge:** show one at a time.

1. An unfinished starter measurement
2. The measurement that completes the most pieces
3. The easier one to take alone
4. Catalog order

When every piece is ready: "Every piece is covered."

## 6. The page after the first visit

### Desktop, 1280 px

```
< Back to profile
Regalia sizes                        in | cm    [Copy] [Print] [Paper card]
Sizes and style for the people who make your regalia.

WHAT A MAKER COULD MAKE NOW                                      6 ready
[v Headband][v Circlet][v Coronet][v Crown][v Hood][v Sash]
[Belt: 1 more][Cloak: 2 more][Tabard: 3 more][Tunic: 7 more]
Fits anyone: favor, medallion, chain
This is about sizes only. It does not mean anything is planned.

+---------------------------------------+-------------------------------+
|                                       | MEASUREMENTS       3 given    |
|   +------------------+                | Head and neck                 |
|   | (9) Belt line    |----.  FIGURE   |  1 Around your head   22 1/2  |
|   | how-to text      |    |   __      |  2 Ear to ear over    --      |
|   | [      ] in      |    |  (  )     |  3 Over the head      31      |
|   | [1/8]...[7/8]    |    |  /||\     |  4 Neck               --      |
|   | [Save]           |    '-==9==     | Body                          |
|   +------------------+       ||       |  5 Shoulder width     --      |
|                              ||       |  6 Chest              --      |
|   solid: in front   dashed: behind    |  9 Belt line    < editing     |
|   Change the drawing                  | 11 Sash loop          64      |
+---------------------------------------+-------------------------------+

STYLE            colors, metals, materials, notes
WHO CAN SEE THIS
```

- **Editing stays on the figure.** The list on the right is an index. It shows values and moves the editor; it has no inputs.
- The figure shows the active line, plus faint numbered dots for given and missing measurements. It does not draw every line at once.
- Selecting a line, dot or list row activates the same measurement.
- The editor card sits on whichever side of the figure is clear, and never covers the active line. The figure zooms for head and neck.
- **Selecting a piece** filters the list to its measurements and opens the first missing one. A clear chip reads "Hood: 1 more x". Its few style choices appear under the figure.
- **Alternative sets:** show the shortest path first. Example: "1 more: over the head. Or: neck and shoulder width."
- **Ready, with optional extras:** "Ready. Neck gives a closer fit." Optional numbers never appear as missing.
- Below 1,000 px the list moves under the figure. Below 700 px the phone layout applies.

### Phone, 390 px

```
+--------------------------------------+
| Regalia sizes                in | cm |
| 6 ready         1 more: Belt     >   |
+--------------------------------------+
| HEAD AND NECK                        |
|  1 Around your head       22 1/2 in  |
|  2 Ear to ear over the top       Add |
| +----------------------------------+ |
| | (3) Over your head               | |
| | [figure   ]  Shoulder to         | |
| | [cropped  ]  shoulder, over the  | |
| | [to line  ]  top of your head.   | |
| | [ 31        ] in                 | |
| | [1/8][1/4][3/8][1/2][5/8][3/4].. | |
| | [ Save ]                         | |
| +----------------------------------+ |
|  4 Neck                          Add |
| BODY                                 |
|  5 Shoulder width                Add |
+--------------------------------------+
```

- The list is an accordion with one open row. The editor opens in the row that was tapped.
- Every editor contains its own cropped figure, so drawing, instruction and input stay together.
- **Height target:** drawing, how-to, input, fractions and Save fit in 340 px, leaving room for a keyboard on a 664 px screen **(assumption; check on real phones)**.
- Seven fraction buttons fit one row at 390 px with 44 px targets. At 320 px they wrap to two rows.
- In the guide, reuse the same input element between steps so the keyboard can stay open.
- Opening a row scrolls its top just below the site header.
- The piece shelf collapses to one summary row and opens in place.
- There is no fixed save bar. It currently hides fields and is no longer needed.
- Inputs use a 16 px font to stop iOS zooming.

### Accessibility

- The list is the accessible path. The figure is decorative to screen readers because the list holds the same content.
- Rows are buttons with `aria-expanded`. Fractions are a labelled group of toggle buttons.
- Saving, unlocking and errors use one polite status region. Unlocks are announced as one sentence.
- After "Save and next", focus moves to the next input. After "Save", it returns to the row.
- All text meets 4.5:1 contrast in both themes. Give the faint dots a 3:1 outline.

### Returning after a year

A measurement older than 12 months shows "Last checked Dec 2025". The top of the list offers:

> Some sizes are over a year old. Still right? [ Yes, all still right ] [ Check them ]

"Yes" refreshes only the listed old measurements. The prompt depends only on the player's own dates.

## 7. Style and notes

Use choices that a maker can act on. Each saves when tapped and shows "Saved" beside its heading. Text boxes save when left.

| Group | Control | How it is used |
|---|---|---|
| Colors I like | Up to 5 swatches, each named, plus "Other" text | Swatches at the top of the maker sheet |
| Colors to avoid | Up to 5 swatches, plus "Other" | "Avoid" box on the sheet |
| Metal | Silver tone, gold tone, either | Shown for circlets, crowns, medallions and chains |
| Materials to avoid | Wool, leather, fur, silk, synthetics, bare metal on skin, plus "Other" | "Avoid" box on the sheet |
| Look | Plain, some decoration, ornate | Shown on every job |
| Notes for makers | One 500-character box | Fit notes, symbols, anything else |

```
STYLE                                                       Saved
Colors I like (up to 5)
[# Black v][# Teal v][  Red  ][  Blue ][ Green ][ Purple ] ... [Other]
Colors to avoid (up to 5)
[ Orange v] ...
Metal            ( ) Silver tone   ( ) Gold tone   (o) Either is fine
Materials to avoid                       You do not need to say why.
[ Wool v ][ Leather ][ Fur ][ Silk ][ Synthetics ][ Bare metal ] [Other]
```

- A color cannot be both liked and avoided. Choosing it in one list removes it from the other, with a status message.
- Swatches carry names and a border. White must show in light mode and black in dark mode.
- Drop "preferred materials" and "overall style" as free text. Notes cover them.
- Piece choices, such as sash shoulder or hood depth, live with that piece and default to "No preference". The drawing follows them: choosing the right shoulder moves the sash line.
- Under the notes box: "Please leave out private health information."
- Do not add a color rule for belts or sashes. Rank colors are the officer's and maker's concern.

## 8. Maker experience

### One job, clearly handed over

Naming a maker in the Court Planner records a credit. It does not open anyone's measurements. The officer then presses a separate **Send to maker** button:

```
Hood         Maker: Rowan       Sizes ready
[ Send to Rowan ]

  Rowan will see: head and over-the-head sizes, style choices,
  the award, the court date and your note.
  Access lasts 6 months. The recipient is not told.
  Note for Rowan (optional) [ Black wool blend, no fur trim ]
  [ Send job and share sizes ]   Cancel
```

- After sending: "Sent Dec 22. Rowan can see these sizes until Jun 22, 2027. [Stop sharing]".
- Changing the maker stops sharing with the old one and returns the item to "Not sent".
- If sizes are missing, sending is allowed: "Rowan can start, but is missing neck and cloak length."
- For a piece that needs no measurements, use "Send job and share style".
- "Send all unsent jobs" lists every item, maker and shared piece before one confirmation.
- One send produces one notification per maker, however many pieces it contains.

### Work list

Page title: **Regalia work**. It is a DataTable on desktop and becomes cards on phones. Default order is court date, then sent date.

```
Regalia work                          [Print selected]  [My regalia sizes]

[ To do 3 ]  [ Waiting on sizes 1 ]  [ Finished 8 ]

[ ] Piece    For            Award          Needed by        Sizes          Status
[ ] Hood     Alys of ...    Master Rose    Jan 17, 26 days  Ready          [In progress v]
[ ] Sash     Bram           Paragon Bard   Jan 17, 26 days  Missing 1:     [Not started v]
                                                            sash loop
[ ] Cloak    Corin          No court       No date set      Changed Jan 4  [Not started v]
                                                         [Open sheet] [More v]
```

- "Needed by" is the court date. Access expiry appears separately, only inside 14 days: "Access ends Jan 5".
- "Changed" means a relevant size or style choice changed after the job was sent or the sheet was last opened. It clears when the sheet is opened.
- Status choices are Not started, In progress and Done. They update the matching court item, not the whole award.
- **Done** confirms in the row: "Finished? You will no longer see these sizes. [Mark done] [Not yet]".
- **Finished** keeps piece, person, award and date, with no measurements. It is the maker's own record.
- **More** contains "Message the officer" and "I cannot make this".
- **Players who picked you** follows as a separate table. Its rows open the full sheet and show readiness, not a job status.

### Messages that replace dead ends

| Choice | Sent to the officer who sent the job |
|---|---|
| Sizes are missing | "Rowan needs neck and cloak length to make Alys's cloak." |
| I need more time | "Rowan's access for Alys's cloak ends Jan 5. They asked for more time." |
| I cannot make this | "Rowan cannot make Alys's cloak. It needs another maker." Ends access and returns the item to Pending. |

- An unread request for the same job is not sent twice. The maker sees "Asked Dec 22".
- If the officer no longer has authority, send it to the kingdom's regalia coordinators.
- When missing sizes become complete, the maker is told: "Alys's sizes for the hood are complete." The player's save response gives no sign of this.

### Maker sheet

Route: one sheet per recipient, covering all of that maker's open jobs for them. Shared measurements print once.

```
Regalia sheet                              Sent by Dame Mira, Dec 22, 2026
ALYS OF THE MARCH                                       [ heraldry image ]
Keep this a surprise unless the officer says otherwise.

TO MAKE
 Hood      Master Rose      Court Jan 17, 2027    Sizes ready
   Officer's note: Black wool blend, no fur trim
 Circlet   Baroness         Court Jan 17, 2027    Sizes ready

AVOID      Wool    Orange    Bare metal on skin
           Check: the officer's note mentions wool.

SIZES      Body measurements. No ease or seam allowance added.
  #  Measurement          Inches     cm       Used for         Checked
  1  Around the head      22 1/2     57.15    Hood, circlet    Dec 2026
  3  Over the head        31         78.74    Hood             Dec 2026
     Optional: neck       not given           Hood

[ figure with only these numbered lines ]

STYLE      Likes black, teal    Metal: silver tone    Look: plain
           Hood depth: no preference
PLAYER'S NOTES   ...
MY NOTES   ______________________________________________________
Printed Dec 22, 2026. Please destroy this sheet when you finish.
```

- Avoidances come before sizes. The wool line is a simple whole-word match and says "Check", never "Error".
- Inches show fractions. A one-sixteenth rounding is marked "about"; centimetres always show the stored value.
- Missing required sizes appear first with "Ask the officer". Optional sizes are listed quietly.
- Flag "Over 2 years old" and "Confirmed by the player" where they apply.
- The figure prints with only the lines in use. Solid, dashed and numbers must work in black and white.
- Target one page for up to three pieces, on Letter and A4. "Print selected" starts a new page per recipient.
- Heraldry is hidden if it is absent or fails to load.
- Workshop view on phones: figure hidden, sizes at 20 px, both units, no horizontal scroll.

## 9. Privacy, in plain language

### Player's panel

```
WHO CAN SEE THIS

Always      Officers of your park and kingdom, and your kingdom's
            regalia coordinators. They can see everything here.

For a job   Someone making a piece for you can see only the sizes that
            piece needs, plus your style choices. Access ends when the
            piece is done, or after six months. We do not list these
            people here, so a surprise can stay a surprise.

Makers you  They can see everything here until you remove them.
picked      Rowan Thistle     since Dec 22, 2026     [ Remove ]
            Add a maker: [ Search any player by name ]

Not shown   Other players, search engines and public pages.

You can remove any size at any time.   [ Remove all my sizes ]
```

- Adding a maker confirms in place: "Let Rowan see all your sizes and style choices? [Let Rowan see them] [Cancel]".
- Removing one says: "Removed from your list."
- "Remove all my sizes" needs an inline confirmation that names the result. It deletes measurements, style and notes, but not picked makers.
- The "For a job" paragraph is identical for every player, whether or not a job exists.

### Surprise safety

These are requirements, and each needs a test.

| Possible leak | Rule |
|---|---|
| Player adds a maker who already has a secret job | Reply is identical to any other addition |
| Player removes that maker | Copy does not claim that all access has ended, or hint at a job |
| Recipient is also an officer or coordinator | Their own rows are left out of the desk and all its counts, with no "hidden" message |
| Recipient saves a size that a maker needs | Response, wording and visible behavior do not change |
| Reminder follows an award | No reminder control appears on court screens or individual players |
| "Last viewed by" history | Do not build it; it would reveal activity |
| Shelf says a circlet is ready | "It does not mean anything is planned" stays visible |
| Maker's notification | Goes only to the maker, and says to keep it a surprise |
| Shared computer | Sheets are never cached publicly or indexed |

## 10. Regalia desk for officers and coordinators

One page for a park or kingdom, limited to people who can already see those profiles.

```
Regalia desk: Kingdom of the Wetlands
[ Jobs 12 ]  [ Player sizes ]  [ Coordinators ]

JOBS     Needs maker 3    Not sent 2    Waiting on sizes 1    In progress 6
Piece | For | Award | Court | Maker | Sizes | Status | Actions

PLAYER SIZES      Readiness only. Open a player to see numbers.
Player | Park | Starter set | Pieces ready | Last checked
Alys   | ...  | 3 of 3      | 9            | Dec 2026
Bram   | ...  | 1 of 3      | 4            | Mar 2025

[ Remind players to complete their sizes ]    [ Print paper cards ]
```

### Generic reminder

- Sent to **every** active player in the park or kingdom whose starter set is incomplete. It cannot target one person.
- At most once every 60 days for each organization.
- It is unavailable for fewer than five recipients: "Too few people to remind without singling someone out. Mention it at your next park day."
- The preview shows the exact message and recipient count before sending.
- Players can choose "Do not remind me about sizes".
- Message: "A few sizes are missing from your regalia profile. Three are enough to get started. Everyone here with missing sizes gets this message." It names no sender, piece or award.

### Paper measuring card

A blank printable with the numbered figure, short how-tos, and space for values. It supports a measuring table at a park day and players without a phone nearby. The footer says: "Keep this card and enter the numbers yourself. Do not hand it in."

## 11. Finding it

| Place | What appears | When |
|---|---|---|
| Own profile hero | "My Regalia Sizes", ruler icon | Always |
| Another player's hero | "Regalia Sizes" | Viewer may open it |
| Account menu | "My Regalia Sizes" | Logged in |
| Account menu | "Regalia Work (3)" | The person has open jobs or was picked as a maker |
| My Amtgard | Starter card | Until complete or dismissed |
| Kingdom and park Admin Tasks | "Regalia Desk" | Officers and coordinators |
| Regalia sizes page | "My regalia work" link | The person has jobs or picks |
| Court Planner item | "Sizes ready" or "Missing 1: sash loop" | Officer may see readiness |
| Notifications | Job, missing sizes, more time, cannot make | Maker or officer only |
| What's New modal | One item | Release |
| Release notes | Player, maker and officer items | Release |

A coordinator who is not an officer may not have an Admin Tasks tab, so also show "Regalia Desk" in their account menu. The account menu is shared site chrome in `default.theme`; this adds no page to the old theme.

### My Amtgard card

| State | Copy |
|---|---|
| None | **Could someone make you a circlet?** Three sizes cover a circlet, a hood and a sash. [Add my sizes] [Not now] |
| Started | **2 of 3 starter sizes done.** 1 more unlocks a sash. [Finish] [Not now] |
| Old | **Are your regalia sizes still right?** Last checked Dec 2025. [Check them] [Not now] |
| Complete and current | No card |

"Not now" hides it for 90 days on every device. "Do not remind me" is on the sizes page and also stops generic reminders.

### What's New

> **Regalia That Fits**
> Add three sizes and your regalia makers have enough for a circlet, a hood and a sash. Choose colors you like and materials to avoid. Find My Regalia Sizes on your profile.

Release notes add: makers get one work list and a printable sheet; officers name the exact pieces for each award and send each job to its maker.

## 12. Empty, loading and error states

| Where | State | Copy and action |
|---|---|---|
| Sizes page | No sizes | Start panel |
| Sizes page | Load failed | "Your sizes could not be loaded. Nothing has been lost. [Try again]" |
| Editor | Saving | Button reads "Saving"; input stays visible |
| Editor | Offline or failed | "Not saved. Your number is still here. [Try again]" |
| Editor | Signed out | "You are signed out. Sign in in another tab, then try again. Your number is still here." |
| Piece | Fits anyone | "No sizes needed. Your colors and materials help." |
| Officer view | No sizes | "Alys has not added sizes yet." No reminder button |
| Work list | No jobs | "No jobs right now. When an officer sends you one, it appears here with its sizes and court date." |
| Work list | No picks | Hide the section |
| Sheet | Job ended or access expired | "This job is no longer shared with you. Ask the officer who sent it if you still need it." No recipient details |
| Sheet | Nothing given | List the needed sizes, then "Ask the officer" |
| Desk | No jobs | "No regalia is waiting." |
| Any | No permission | "You do not have access to this regalia page." Same text for missing and forbidden pages |

**Migration note:** old values on this branch are test data only. No player-facing notice about changed fields is needed.

## 13. What this needs from the other parts

### Readiness result

All surfaces use one domain function. The page receives data shaped like this:

```
Measurements: [{ Key, Number, Label, HowTo, Region, Value, Fraction, Cm,
                 UpdatedAt, Confirmed, UsedBy: [piece keys] }]
Pieces:       [{ Key, Label, State: ready | partial | none | fits_anyone,
                 MissingCount, Missing: [keys], Alternatives: [[keys]],
                 OptionalMissing: [keys] }]
Next:         { MeasurementKey, Completes: [piece keys] }
```

A save returns the same data plus `Unlocked: [piece keys]`. `Missing` comes from the smallest incomplete set, with catalog order breaking ties. Viewers without number access can receive only `State` and `Missing`.

### Catalog

- A stable number for each measurement, never reused after release
- Region, how-to, usual range, "helper useful" flag and starter order
- One or more sufficient sets for each piece, plus optional measurements
- Line geometry, including how a style choice changes a line

### Data

- Profile: reminder opt-out, card dismissed-until date
- Value: confirmed flag and last-checked date
- Assignment: court item link, sent by, sent date, officer note, last-opened date, pending message
- Reminder log: organization, sender, date, recipient count

### Court Planner

- Credit and access are separate actions, as in section 8
- Each item has its own maker, status and sent state
- Readiness is shown before sending, without numbers
- Moving an award updates the date shown on the maker's job

## 14. Decisions

| # | Decision | Reason |
|---|---|---|
| 1 | One page, one editor; the guide only chooses the order | Avoids a wizard and a form that drift apart |
| 2 | Start with head, over the head and sash loop | Covers circlet, hood and sash, the three pre-selected pieces |
| 3 | Stable numbers across every surface | Matches the owner's numbered-list model and helps a helper |
| 4 | The server works out unlocking | One answer for players, makers and officers |
| 5 | Measurements save by button; choices save on tap | A half-typed number is costly; a chip is easy to reverse |
| 6 | Editing stays on the figure on desktop and in the row on phones | Follows the inline preference and fixes the phone gap |
| 7 | Soft range checks, never blocks | Catches typing errors without judging bodies |
| 8 | Fractions to sixteenths | Matches tapes and stores exactly |
| 9 | Naming a maker does not share sizes; "Send to maker" does | Makes access deliberate and visible |
| 10 | The maker sees the award and court date | They need both to make the right piece on time |
| 11 | Reminders go to groups only, with a five-person minimum | Protects surprises |
| 12 | Tell players about job access in general, never list it | Honest without giving a gift away |
| 13 | The desk ships in this rebuild, after the player and maker pages | Coordinators otherwise have no home |
| 14 | Players remain the only people who can enter their sizes | Officers can put workarounds in the job note |

## 15. Build now, or later

### Build now, in order

| Step | Work | Size |
|---|---|---|
| 1 | Length parser, fractions, soft checks, "Still right" | Medium |
| 2 | Editor, figure, list, shelf and guided start | Large |
| 3 | Style choices and privacy panel | Medium |
| 4 | Work list, maker messages and multi-piece sheet | Large |
| 5 | Profile, account menu, My Amtgard card and What's New | Small |
| 6 | Desk, group reminder and paper card | Medium |

Small additions included above:

- **Copy sizes:** plain text for the player to paste to a maker. The button says "Copies all your sizes".
- **Print my sizes** for a maker outside the ORK
- "Changed since you opened it" and "sizes are now complete" for makers
- Multi-recipient sheet printing

If time runs short, cut step 6 first. Keep steps 1 to 5 together.

### Deferred on purpose

| Idea | Why not now |
|---|---|
| Public maker directory | Needs consent, moderation and upkeep |
| Reference or progress photos | Storage, moderation and surprise risks |
| Wish list | Creates expectations about awards |
| "I already own one" | Useful, but unproven; notes cover it |
| Officers entering a player's sizes | Changes who controls body data |
| Yardage and pattern calculations | Makers use different patterns; a wrong answer wastes cloth |
| Email or Discord delivery | More ways to leak a surprise |
| Kingdom-defined pieces | No line drawings or readiness rules |

## 16. Acceptance checks

1. A new player reaches the first input with one tap, and one saved head measurement lights every piece that needs only that number.
2. At 390 x 664, the active drawing, how-to, input, fractions and Save are visible together above a real phone keyboard. Test iOS Safari and Android Chrome.
3. `22 1/2`, `22.5` and the 1/2 button save the same value and read back as 22 1/2.
4. An unusual value needs one extra confirmation and can always be kept.
5. Completing any sufficient set marks a piece ready. Clearing one number updates every piece that shares it.
6. Player page, planner and maker sheet name the same missing measurements for the same person.
7. Naming a maker gives no access. Sending gives access only to the chosen pieces.
8. A maker with three pieces for one person gets one notification and one sheet.
9. Every row in the surprise-safety table has an automated test, including a recipient who is also a coordinator.
10. Pages work by keyboard and at 320 px without sideways scrolling, in both themes.
11. The sheet prints legibly in black and white on Letter and A4.

Before release, ask two or three working makers to use the sheet and two players to try the guide without help. That is the only way to test the starter order, usual ranges and height target marked as assumptions here.
