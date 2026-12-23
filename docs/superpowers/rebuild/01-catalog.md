# Regalia rebuild 01: catalog and measurement model

2026-12-22. Input for the rebuild plan. Replaces the catalog in `system/lib/ork3/class.RegaliaCatalog.php`.
Section 9 says what is sourced and what is judgement.

## 1. The model in brief

- There are **22 measurements**, numbered 1 to 22 from head to leg. A measurement belongs to the player, never to a piece.
- There are **33 pieces**, each a specific item an officer can pick from a drop-down. Eight need no measurement.
- A piece lists one or more **sufficient sets**. Any one complete set makes it ready. If none is complete, we show what the closest set still lacks.
- **Nice-to-have** measurements improve the fit and never block "ready".
- **Four starter measurements** (1, 3, 11, 10) make 10 pieces ready, including the pre-selected piece for every award group: circlet, hood, sash and belt.
- Lengths down the body are taken to the **knee** and to the **floor**, not to a hem. The hem is a style choice. One number then serves a tunic, tabard, surcoat, cape and stole, and it stays right when tastes change.

Readiness as measurements are added, from running the code in section 10:

| Added | Pieces ready | New |
|---|---|---|
| Nothing | 8 need nothing | Favor, medallion, chain, pin, spurs, pouch, banner, something else |
| 1 Head | +5 | Headband, circlet, coronet, crown, hat |
| 3 Over the head | +1 | Hood |
| 11 Sash loop | +2 | Sash, baldric |
| 10 Belt line | +2 | Belt, waist sash |
| 4 Neck, 14 Floor | +3 | Torc, then cloak and stole |
| 13 Knee, 7 Chest | +3 | Cape, then tabard and surcoat |
| 15 Upper arm, 16 Sleeve | +3 | Arm ring, then tunic and robe |

So 10 measurements cover everything except the coif, mantle, garter, bracelet, bracers and gloves.

## 2. The measurements

"Warn outside" never refuses a value. It asks "That looks unusual. Keep it?" (section 7).

| # | Key | Label | How to measure (screen text) | Helper | Warn outside, in (cm) | Drawing |
|---|---|---|---|---|---|---|
| 1 | `head` | Around your head | Wrap the tape level around your head where a headpiece would rest: across the forehead, just above the ears. Snug, not tight. | No | 19 to 26 (48 to 66) | `head_front` |
| 2 | `head_over` | Ear to ear, over the top | Start where the top of one ear meets your head, go straight up over the crown, and stop at the same spot on the other ear. | No | 10 to 17 (25 to 43) | `head_front` |
| 3 | `hood_drape` | Shoulder to shoulder, over your head | Hold the end of the tape on the point of one shoulder, take it up over the top of your head, and down to the point of the other shoulder. Look straight ahead. Let it touch your head without pulling. | Easier with one | 20 to 40 (51 to 102) | `head_front` |
| 4 | `neck` | Around the base of your neck | Wrap the tape around the bottom of your neck, where a necklace would sit. Leave room for one finger. | No | 10 to 25 (25 to 64) | `body_front` |
| 5 | `shoulder_width` | Across your shoulders | Across your back, from the bony point of one shoulder to the other. On your own, lay a shirt that fits you flat and measure between the shoulder seams. | Yes | 11 to 26 (28 to 66) | `body_back` |
| 6 | `shoulder_round` | Around your shoulders and arms | Stand with your arms at your sides. Wrap the tape level around your shoulders and arms together, at the widest place. | Yes | 32 to 80 (81 to 203) | `body_front` |
| 7 | `chest` | Around your chest | Wrap the tape level around the fullest part of your chest, under your arms. Wear a thin shirt and breathe normally. | Easier with one | 26 to 80 (66 to 203) | `body_front` |
| 8 | `waist` | Around your waist | Wrap the tape level around your middle, where you bend when you lean to the side. Wear a thin shirt and do not pull in. | No | 22 to 76 (56 to 193) | `body_front` |
| 9 | `hip` | Around your hips | Feet together. Wrap the tape level around the widest part of your hips and seat. | No | 27 to 80 (69 to 203) | `body_front` |
| 10 | `belt_line` | Where your belt sits, over garb | Put on the garb you usually wear and wrap the tape where you like your belt to sit. Or measure a belt that fits you, from the fold at the buckle to the hole you use. | No | 24 to 84 (61 to 213) | `body_front` |
| 11 | `sash_loop` | Sash loop | In your usual garb, start on top of one shoulder, go across your chest to the opposite hip, then up your back to where you started. Leave it as loose as you would wear it. | Easier with one | 45 to 95 (114 to 241) | `body_front` |
| 12 | `shoulder_waist` | Shoulder to waist | From the top of your shoulder, right beside your neck, straight down your front to your waist. | Easier with one | 12 to 26 (30 to 66) | `body_front` |
| 13 | `shoulder_knee` | Shoulder to knee | Stand straight. From the top of your shoulder, right beside your neck, down your front to the middle of your kneecap. Looking down changes the number, so have someone read it. | Yes | 27 to 54 (69 to 137) | `body_front` |
| 14 | `shoulder_floor` | Shoulder to floor | Stand straight in the shoes you wear with garb. From the top of your shoulder, right beside your neck, down to the floor. | Yes | 42 to 78 (107 to 198) | `body_front` |
| 15 | `upper_arm` | Around your upper arm | Wrap the tape around the thickest part of your upper arm, with the arm relaxed. | Easier with one | 8 to 30 (20 to 76) | `arm_bent` |
| 16 | `sleeve` | Shoulder to wrist, arm bent | Put your hand on your hip. From the bony point of your shoulder, over your elbow, to your wrist bone. | Yes | 15 to 30 (38 to 76) | `arm_bent` |
| 17 | `forearm` | Around your forearm | Wrap the tape around the thickest part of your forearm, a little below the elbow. | No | 7 to 20 (18 to 51) | `arm_bent` |
| 18 | `forearm_length` | Wrist to elbow crease | From the crease at your wrist to the crease inside your elbow, arm straight. | No | 6 to 14 (15 to 36) | `arm_bent` |
| 19 | `wrist` | Around your wrist | Wrap the tape around your wrist, just over the wrist bone. | No | 4.5 to 11 (11 to 28) | `hand` |
| 20 | `hand_round` | Around your knuckles | Hold your hand flat. Wrap the tape around your knuckles, leaving out the thumb. Use your bigger hand. | No | 5.5 to 12 (14 to 30) | `hand` |
| 21 | `hand_length` | Wrist to middle fingertip | Palm up. From the crease at your wrist to the tip of your middle finger. | No | 5 to 11 (13 to 28) | `hand` |
| 22 | `below_knee` | Around your leg, below the knee | Wrap the tape around your leg just below the kneecap, where a garter would stay up. | No | 9 to 26 (23 to 66) | `leg` |

One tip belongs above the list, once: "No tape measure? Use string, mark it, then lay it on a ruler."

### What each one is for

| # | Measurement | Counts toward | Improves |
|---|---|---|---|
| 1 | Around your head | Headband, Circlet, Coronet, Crown, Hat, Coif or fitted cap, Hood or cowl, Tabard, Surcoat, Tunic or shirt, Robe or gown |  |
| 2 | Ear to ear, over the top | Coif or fitted cap | Hat |
| 3 | Shoulder to shoulder, over your head | Hood or cowl | Cloak |
| 4 | Around the base of your neck | Mantle or capelet, Torc, Cloak, Cape | Hood or cowl, Chain, Stole |
| 5 | Across your shoulders | Tabard | Surcoat, Tunic or shirt, Robe or gown |
| 6 | Around your shoulders and arms | Mantle or capelet | Hood or cowl, Chain, Cloak, Cape |
| 7 | Around your chest | Tabard, Surcoat, Tunic or shirt, Robe or gown |  |
| 8 | Around your waist | Waist sash, Belt | Tunic or shirt, Robe or gown |
| 9 | Around your hips | Nothing on its own | Surcoat, Tunic or shirt, Robe or gown |
| 10 | Where your belt sits, over garb | Waist sash, Belt |  |
| 11 | Sash loop | Sash, Baldric |  |
| 12 | Shoulder to waist | Nothing on its own | Tunic or shirt, Robe or gown |
| 13 | Shoulder to knee | Tabard, Surcoat, Tunic or shirt, Stole, Cape |  |
| 14 | Shoulder to floor | Robe or gown, Stole, Cloak |  |
| 15 | Around your upper arm | Arm ring, Tunic or shirt, Robe or gown |  |
| 16 | Shoulder to wrist, arm bent | Tunic or shirt, Robe or gown |  |
| 17 | Around your forearm | Bracers |  |
| 18 | Wrist to elbow crease | Bracers |  |
| 19 | Around your wrist | Bracelet, Bracers | Gloves |
| 20 | Around your knuckles | Tunic or shirt, Robe or gown, Gloves |  |
| 21 | Wrist to middle fingertip | Gloves |  |
| 22 | Around your leg, below the knee | Garter |  |

Every measurement is used by at least one piece. Numbers 9 and 12 only improve a fit, so the page should offer them last, under "For a closer fit".

### Drawings

Six drawings cover all 22 lines. Only the active line is drawn at full strength.

| Drawing | Lines | Note |
|---|---|---|
| `head_front` | 1, 2, 3 | Must include both shoulder points, for 3 |
| `body_front` | 4, 6, 7, 8, 9, 10, 11, 12, 13, 14 | The existing silhouettes. 11 needs a dashed back half, mirrored when `sash_side` is right |
| `body_back` | 5 | The same outline from behind |
| `arm_bent` | 15, 16, 17, 18 | Hand on hip. Draw 18 as a small straight-arm inset |
| `hand` | 19, 20, 21 | Palm up |
| `leg` | 22 | Knee to ankle |

## 3. The pieces

Numbers refer to section 2. Sets are in order of preference. An asterisk marks a common piece, listed first in the Court Planner drop-down.

| Piece | Key | Ready when we have | Nice to have | Choices |
|---|---|---|---|---|
| **Headwear** | | | | |
| Headband | `headband` | 1 |  | Where it sits |
| Circlet * | `circlet` | 1 |  | Where it sits, Metal color |
| Coronet | `coronet` | 1 |  | Where it sits, Metal color |
| Crown | `crown` | 1 |  | Where it sits, Metal color |
| Hat | `hat` | 1 | 2 |  |
| Coif or fitted cap | `coif` | 1 + 2 |  |  |
| **Hoods and mantles** | | | | |
| Hood or cowl * | `hood` | 1 + 3 | 4, 6 | Hood front, Hood shoulder length |
| Mantle or capelet | `mantle` | 4 + 6 |  | Fastening |
| **Sashes and belts** | | | | |
| Sash (over the shoulder) * | `sash` | 11 |  | Shoulder it sits on, Sash width |
| Waist sash | `waist_sash` | 10 **or** 8 |  |  |
| Belt * | `belt` | 10 **or** 8 |  | Belt sits at, Belt width, Belt closure |
| Baldric | `baldric` | 11 |  | Shoulder it sits on |
| Garter | `garter` | 22 |  |  |
| **Favors and jewelry** | | | | |
| Favor * | `favor` | Nothing needed |  |  |
| Medallion * | `medallion` | Nothing needed |  | Metal color, Chain hangs to |
| Chain | `chain` | Nothing needed | 4, 6 | Metal color, Chain hangs to |
| Pin or brooch | `brooch` | Nothing needed |  | Metal color |
| Torc | `torc` | 4 |  | Metal color |
| Arm ring | `arm_ring` | 15 |  | Metal color |
| Bracelet | `bracelet` | 19 |  | Metal color |
| Spurs | `spurs` | Nothing needed |  | Metal color |
| Pouch | `pouch` | Nothing needed |  |  |
| **Garb** | | | | |
| Tabard (open sides) | `tabard` | 7 + 13 + 1 **or** 5 + 13 + 1 |  | Hem falls at |
| Surcoat (closed sides) | `surcoat` | 7 + 13 + 1 | 5, 9 | Hem falls at |
| Tunic or shirt | `tunic` | 7 + 13 + 1 + 16 + 15 **or** 7 + 13 + 1 + 16 + 20 | 5, 9, 8, 12 | Hem falls at, Sleeves |
| Robe or gown | `robe` | 7 + 14 + 1 + 16 + 15 **or** 7 + 14 + 1 + 16 + 20 | 5, 9, 8, 12 | Sleeves |
| Stole | `stole` | 13 **or** 14 | 4 |  |
| **Cloaks** | | | | |
| Cloak (long) * | `cloak` | 4 + 14 | 6, 3 | Fastening, Hood on the cloak |
| Cape (knee or shorter) | `cape` | 4 + 13 | 6 | Fastening |
| **Hands and arms** | | | | |
| Gloves | `gloves` | 20 + 21 | 19 |  |
| Bracers | `bracers` | 19 + 17 + 18 |  |  |
| **Anything else** | | | | |
| Banner or pennon | `banner` | Nothing needed |  |  |
| Something else | `other` | Nothing needed |  |  |

Why the alternatives exist:

- **Belt and waist sash.** The belt line over garb is best. A waist measurement will do, because buckles and rings adjust. The maker's sheet must then say "Measured without garb. Allow extra."
- **Tabard.** Half the chest gives the panel width. Shoulder width does the same job.
- **Tunic and robe.** Published beginner drafts shape the sleeve from the upper arm or from the hand. Either works.
- **Stole.** Its ends hang between knee and ankle, so either length lets a maker place them. The strip also passes behind the neck, hence 4 as a nice-to-have.

### Siblings

Siblings share a sufficient set, so an officer can switch between them without asking for anything new.

| Family | Pieces | Shared set |
|---|---|---|
| Around the head | Headband, circlet, coronet, crown, hat | 1 |
| Over the shoulder | Sash, baldric | 11 |
| Around the middle | Belt, waist sash | 10, or 8 |
| Over the body | Tabard, surcoat | 7 + 13 + 1 |
| Sleeved | Tunic, robe | Same but for 13 or 14 |
| From the neck | Cloak, cape | 4, plus 14 or 13 |
| No measurements | The favor, jewelry and banner pieces marked "Nothing needed" | None |

### Left out on purpose

- **Shoes, trousers, armor, corsets:** many more numbers, and rarely an award gift.
- **Rings:** need a jeweler's size. Use "Something else" with a note.
- **Face opening, belt tail and chain length numbers:** a maker can finish without them. The last two became choices.

## 4. Choices and style

A choice is shared the way a measurement is: answer "metal color" once and it applies to every metal piece.
All choices are optional and none affects readiness.

| Choice | Options | Used by |
|---|---|---|
| Where it sits (`head_sits`) | Low, across the forehead; Higher, at the hairline | Headband, Circlet, Coronet, Crown |
| Metal color (`metal`) | Gold; Silver; Copper or dark; Any | Circlet, Coronet, Crown, Medallion, Chain, Pin or brooch, Torc, Arm ring, Bracelet, Spurs |
| Hood front (`hood_front`) | Open; Closed, pulls on; Loose cowl; Any | Hood or cowl |
| Hood shoulder length (`hood_mantle`) | Neck only; Covers the shoulders; To the elbow; Any | Hood or cowl |
| Shoulder it sits on (`sash_side`) | Your left; Your right; Either | Sash, Baldric |
| Sash width (`sash_width`) | 2 to 3 inches; 4 to 5 inches; 6 inches or more; Any | Sash |
| Belt sits at (`belt_sits`) | Waist; Hips | Belt |
| Belt width (`belt_width`) | About 1.5 inches; About 2 inches; 3 inches or more; Any | Belt |
| Belt closure (`belt_closure`) | Buckle; Ring with a hanging tail; Any | Belt |
| Chain hangs to (`chain_hangs`) | Collarbone; Mid-chest; Below the chest; Any | Medallion, Chain |
| Hem falls at (`garb_hem`) | Mid-thigh; Knee; Mid-calf | Tabard, Surcoat, Tunic or shirt |
| Sleeves (`sleeve_style`) | Short; Long; Any | Tunic or shirt, Robe or gown |
| Fastening (`cloak_fasten`) | Clasp; Tie; Pin or brooch; Any | Mantle or capelet, Cloak, Cape |
| Hood on the cloak (`cloak_hood`) | Yes; No; Either | Cloak |

Four free-text fields apply to every piece: colors I like, colors to avoid, allergies and materials to avoid, and anything else a maker should know.
There are no notes per piece. A note about one commission belongs on that court item, where the officer writes it.

The old free-text sash width, mantle length, closures, end shape, lining and per-garment notes go. Sash width starts at 2 inches because the V7 rules required that much.

## 5. What each award pre-selects

Use the group the Court Planner already computes, `AwardGroup` (from `Award::OptionGroupLabelFor()`), not words in the award's name.

| Award group | Pre-selected | Quick adds | Basis |
|---|---|---|---|
| Paragons | Sash | Favor | Owner decision. Emerald Hills corpora: "a sash in the color of their class with silver trim" |
| Masterhoods | Hood | Favor | Owner decision. Emerald Hills budgets for "hoods" among high level awards |
| Noble Titles | Circlet | Coronet, medallion | Owner decision. AmtWiki lists circlets by rank |
| Knighthoods | Belt | Chain, spurs | Kept from today. AmtWiki: white belt, unadorned chain, spurs |
| Associate Titles | Belt | Favor | Kept from today. AmtWiki: red, yellow and black belts |
| Ladder awards, custom, other | Nothing | None | The officer picks |

Why the group and not the name:

- Warlord and Battlemaster are Masterhoods with no "Master" in the name. Today they suggest nothing.
- Kingdoms rename awards. "Protégé" is Apprentice in one kingdom, and "Esquire" is a renamed Squire in some. The group follows the catalog award beneath, so both get a belt.
- "Knight of the Crown" must give a belt, not a crown. "Order of the Crown" must give nothing.
- Kingdom-made titles with a title class of 30 or more land in Noble Titles without extra work.

Consequences worth knowing:

- The app groups Defender, the standalone "Master" title and catalog Esquire (award 209) under Noble Titles, so they pre-select a circlet.
- Weaponmaster and Dragonmaster are grouped as Other, so they pre-select nothing.
- Custom Titles pre-select nothing, because their rank is unknown.

A pre-selection is only a form default. It must not create an item, assign a maker or notify anyone until the officer marks regalia as needed and saves.

Circlet rank rules differ by kingdom. AmtWiki excerpts give a Baronet up to three points and a Duke five. The ORK should not enforce that. The award name on the maker's sheet is enough.

## 6. How it lives in code

| Class | Holds |
|---|---|
| `RegaliaCatalog` (rewrite) | Constants for measurements, pieces, choices, style and award defaults, plus `readiness()`, `measuresFor()`, `nextMeasure()`, `secondLook()`, `defaultsFor()` |
| `RegaliaLength` (new) | Parsing and formatting of lengths, whole numbers only |

Both are static with no constructor, because `startup.php` instantiates every class in that folder. Neither touches the database.

**Storage.** `ork_regalia_value` stays as it is: one row per player per key, centimetres to five decimals. One sixteenth of an inch is exactly 0.15875 cm, so tape fractions survive exactly. Piece keys fit the existing `VARCHAR(16)`.

**Old development data.** The feature has not shipped, so no value migration is needed. `hem_front` and `hem_back` have no equal in the new list and should be dropped, not guessed.

**Court lines that predate pieces.** Lines with a regalia maker or status but no piece need an "Item not chosen yet" state. Store an empty piece key and keep the maker and status. Show the award's pre-selection as a suggestion, but do not write it during the backfill. `readiness()` throws on an unknown key, so callers must handle the empty one first.

**Permanent keys.** Never delete or reuse a measurement or piece key once released. Add new measurements at the end, so printed numbers keep their meaning. To retire a piece, hide it from pickers and keep its label.

### The unlock algorithm

1. For each sufficient set, list what the player has not given.
2. Pick the set with the fewest missing. A tie goes to the earlier set.
3. Nothing missing means `ready`. An empty set means `no_measurements`. Otherwise it is `missing`, with that list.
4. When a later set made the piece ready, the preferred set's gaps join the nice-to-have list. A belt made ready by waist then says "belt line would help".

`nextMeasure()` picks what to ask for next: the starter four in order, then whichever finishes the most pieces, with common pieces counting double.

### Who sees what

- **Maker with one commission:** `measuresFor([piece])`, the choices for that piece, and the four style fields. A sash maker sees 11 and nothing else from the body.
- **Officer choosing a piece:** the readiness state and the names of missing measurements.
- **Player:** their own readiness for every piece, always the same list. Never mark a piece as wanted, commissioned or pre-selected, because that would give away an award.
- **Reminder to a player:** generic text only. It must not name the piece or the missing measurement, and no award may trigger it.

## 7. Input rules

**Fractions.** Accept `22`, `22.5`, `22,5`, `22 1/2`, `22-1/2`, `22½` and `1/2`, in halves, quarters, eighths or sixteenths. A trailing `"`, `in` or `cm` overrides the page's unit. Phones should also get a fraction picker beside a whole-number box, since a numeric keypad may lack a slash.

**Display.** Show inches as tape fractions when exact to a sixteenth, otherwise as decimals. Show the other unit beside it.

**Unusual values.** Ask, never block:

| Check | Example | Message |
|---|---|---|
| Ordinary in the other unit | 57 typed as inches for a head | "Did you mean 57 cm?" with a one-tap fix |
| Outside the range | A 2 inch neck | "That looks unusual. Keep it?" |
| Two values disagree | Knee length longer than floor length | "This is usually shorter than shoulder to floor." |

An unusual value still counts toward readiness, and the maker sees "Player confirmed" or "Worth checking" beside it. The ranges are for adults. A child's sizes may trigger the question, which is another reason not to block.

**Age.** After a year, ask "Still right?" with one button that renews the date. An old measurement still counts, and the maker sees its date.

**Maker's sheet.** Print this line: "Body measurements. No ease or seam allowance added."

## 8. Tests to write

- Every key in a set, nice list or choice list exists, and piece keys are 16 characters or fewer.
- No set contains another set of the same piece. No nice-to-have repeats a set member.
- Every measurement and choice is used by some piece.
- The starter four make circlet, hood, sash and belt ready.
- Readiness for each state, the tie rule, and the "preferred set would help" rule.
- Each award group gives its default, tested through `OptionGroupLabelFor()` with Warlord, Battlemaster, Knight of the Crown, Order of the Crown, a renamed Squire, Defender and a kingdom-made noble title.
- Every accepted length format, every refused one, and sixteenths reading back unchanged.

## 9. Sources and judgement

### Read directly

| Claim | Source |
|---|---|
| Open hood needs only 1 and 3 | [Sidney Eileen](https://sidneyeileen.com/sewing-2/tuts-costume/costume-drafting/medieval-open-hood-pattern/) |
| A fitted hood also uses neck and shoulders | [14th-century hood notes](https://matsukazesewing.blogspot.com/2014/12/14th-century-womens-hood-documentation.html) |
| Tunic from length, chest, waist, sleeve, head, and around the hand | [Atlantia class handout](https://wiki.atlantia.sca.org/images/a/ac/Basic_Tunic_Class_23MAY24.pdf) |
| Tunic from hem length, bicep, sleeve, chest, waist depth and head opening | [St Ursula, Lochac](https://stursula.lochac.sca.org/?p=43) |
| Semicircle cloak from neck base to floor, with a fixed neck hole | [Bucknell](https://eg.bucknell.edu/~lwittie/sca/garb/cloak.html) |
| Paragon sash with silver trim; monarch's budget covers scrolls, hoods and paragon sashes | [Emerald Hills corpora, April 2025](https://www.amtgard-eh.com/corpora_eh_kingdom_2025_04_01.pdf) |
| A hood as the gift for a masterhood | [Making Masterhoods Matter](https://sites.google.com/view/alonatwotrees/awards/mastering-master-hoods), one person's proposal |
| Award names, peerages and title classes | The local `ork_award` and `ork_kingdomaward` tables |

### Read only as search summaries

- Headpieces are measured where they will sit: general hat guides. Nothing specific to circlets turned up.
- Baldric from hip over the opposite shoulder and back to the hip: two sword sellers. One lists sizes from 55 to 69 inches.
- Tabard width as half the chest: a Northshield guide whose page now returns "not found".
- Ring belts start from the waist, and the knot uses 12 to 15 inches of leather: Tandy and a retailer.
- Neck sets a cloak's neckline, which must be wider than the neck: [marquise.de](https://marquise.de/en/1700/howto/mantel.shtml).
- Stole from the back of the neck down the front: [Ecclesiastical Sewing](https://www.ecclesiasticalsewing.com/blogs/news/how-to-determine-the-correct-stole-length).
- Gloves around the knuckles without the thumb, and wrist to fingertip: Nike, Endura and Rab size guides.
- Bracers from wrist, forearm and wrist to elbow: several maker guides, which disagree on where to take the forearm.
- Belt colors, chain, spurs, circlet points and the V7 sash width: AmtWiki, which refused direct reading.

### Ranges

I computed body ranges from the public [ANSUR II data](https://www.openlab.psu.edu/ansur2/) (4,082 men and 1,986 women, US Army, 2012), then widened them, because soldiers are leaner than the public. A retail chart summary reaching 8XL (chest 76, waist 70, neck 24.5) set the upper ends for 4, 7 and 8.

| Measurement | Smallest to largest in the data, inches | Warn range |
|---|---|---|
| 1 Head | 19.7 to 25.0 | 19 to 26 |
| 4 Neck, at the base | 11.9 to 21.5 | 10 to 25 |
| 5 Shoulder width, bone to bone, and across the arms | 11.1 to 19.3, and 14.1 to 25.1 | 11 to 26 |
| 6 Around shoulders | 33.5 to 55.6 | 32 to 80 |
| 7 Chest | 27.4 to 57.8 | 26 to 80 |
| 8 Waist | 24.1 to 54.3 | 22 to 76 |
| 9 Hip | 29.0 to 52.8 | 27 to 80 |
| 12 Waist length, taken at the back | 13.6 to 23.5 | 12 to 26 |
| 13 Knee, height difference from shoulder or neck | 30.1 to 46.7 | 27 to 54 |
| 14 Floor, neck height | 46.6 to 68.4 | 42 to 78 |
| 15 Upper arm, flexed | 8.5 to 19.3 | 8 to 30 |
| 16 Sleeve | 16.1 to 27.9 | 15 to 30 |
| 17 Forearm, flexed | 7.9 to 15.8 | 7 to 20 |
| 18 Forearm length, bone to bone | 6.7 to 12.9 | 6 to 14 |
| 19 Wrist | 4.9 to 8.5 | 4.5 to 11 |
| 20 Knuckles | 6.0 to 9.8 | 5.5 to 12 |
| 21 Hand length | 5.7 to 9.4 | 5 to 11 |
| 22 Below knee, using the calf | 10.5 to 20.6 | 9 to 26 |

Numbers 5, 12, 13, 14, 18 and 22 use the nearest measurement in the data, not the same one. For 3, I estimated 25 to 36 inches from standing heights. Ranges for 2, 3, 10 and 11 are judgement.

### My judgement

- Requiring the neck for a cloak. The Bucknell pattern does without.
- Knee and floor lengths plus a hem choice, in place of a hem number.
- The sets for coif, mantle, cape, robe, garter, torc, arm ring, bracelet and surcoat; shoulder width as a tabard alternative; and "either" for the stole.
- Which pieces are common, the quick adds, every choice list, and who needs a helper.
- Shoulder width, waist and hip as nice-to-have for tunics. Both drafts I read take a waist figure, but a straight tunic can be cut without one.

Two or three working regalia makers should check section 3 before release. Changing a set later is a one-line edit with no data change. Changing what a measurement *means* is not, so section 2 deserves the closest look.

## 10. Reference code

I ran this under PHP in the app container with a throwaway script that checked the catalog rules, the unlock order and 22 length inputs. It is not installed, and it has not been through the project's formatter or test suite.

### `system/lib/ork3/class.RegaliaCatalog.php`

```php
<?php

class RegaliaCatalog
{
    /**
     * Every measurement, keyed by its permanent field key. The position in this
     * list is its number on screen and in print (numberOf()).
     * warn: [low, high] in inches. Outside it we ask "keep it?" and never refuse.
     */
    public const MEASURES = [
        'head'           => ['label' => 'Around your head', 'group' => 'head', 'view' => 'head_front', 'helper' => 'no', 'warn' => [19, 26],
            'how' => 'Wrap the tape level around your head where a headpiece would rest: across the forehead, just above the ears. Snug, not tight.'],
        'head_over'      => ['label' => 'Ear to ear, over the top', 'group' => 'head', 'view' => 'head_front', 'helper' => 'no', 'warn' => [10, 17],
            'how' => 'Start where the top of one ear meets your head, go straight up over the crown, and stop at the same spot on the other ear.'],
        'hood_drape'     => ['label' => 'Shoulder to shoulder, over your head', 'group' => 'head', 'view' => 'head_front', 'helper' => 'eases', 'warn' => [20, 40],
            'how' => 'Hold the end of the tape on the point of one shoulder, take it up over the top of your head, and down to the point of the other shoulder. Look straight ahead. Let it touch your head without pulling.'],
        'neck'           => ['label' => 'Around the base of your neck', 'group' => 'upper', 'view' => 'body_front', 'helper' => 'no', 'warn' => [10, 25],
            'how' => 'Wrap the tape around the bottom of your neck, where a necklace would sit. Leave room for one finger.'],
        'shoulder_width' => ['label' => 'Across your shoulders', 'group' => 'upper', 'view' => 'body_back', 'helper' => 'yes', 'warn' => [11, 26],
            'how' => 'Across your back, from the bony point of one shoulder to the other. On your own, lay a shirt that fits you flat and measure between the shoulder seams.'],
        'shoulder_round' => ['label' => 'Around your shoulders and arms', 'group' => 'upper', 'view' => 'body_front', 'helper' => 'yes', 'warn' => [32, 80],
            'how' => 'Stand with your arms at your sides. Wrap the tape level around your shoulders and arms together, at the widest place.'],
        'chest'          => ['label' => 'Around your chest', 'group' => 'body', 'view' => 'body_front', 'helper' => 'eases', 'warn' => [26, 80],
            'how' => 'Wrap the tape level around the fullest part of your chest, under your arms. Wear a thin shirt and breathe normally.'],
        'waist'          => ['label' => 'Around your waist', 'group' => 'body', 'view' => 'body_front', 'helper' => 'no', 'warn' => [22, 76],
            'how' => 'Wrap the tape level around your middle, where you bend when you lean to the side. Wear a thin shirt and do not pull in.'],
        'hip'            => ['label' => 'Around your hips', 'group' => 'body', 'view' => 'body_front', 'helper' => 'no', 'warn' => [27, 80],
            'how' => 'Feet together. Wrap the tape level around the widest part of your hips and seat.'],
        'belt_line'      => ['label' => 'Where your belt sits, over garb', 'group' => 'body', 'view' => 'body_front', 'helper' => 'no', 'warn' => [24, 84],
            'how' => 'Put on the garb you usually wear and wrap the tape where you like your belt to sit. Or measure a belt that fits you, from the fold at the buckle to the hole you use.'],
        'sash_loop'      => ['label' => 'Sash loop', 'group' => 'body', 'view' => 'body_front', 'helper' => 'eases', 'warn' => [45, 95],
            'how' => 'In your usual garb, start on top of one shoulder, go across your chest to the opposite hip, then up your back to where you started. Leave it as loose as you would wear it.'],
        'shoulder_waist' => ['label' => 'Shoulder to waist', 'group' => 'down', 'view' => 'body_front', 'helper' => 'eases', 'warn' => [12, 26],
            'how' => 'From the top of your shoulder, right beside your neck, straight down your front to your waist.'],
        'shoulder_knee'  => ['label' => 'Shoulder to knee', 'group' => 'down', 'view' => 'body_front', 'helper' => 'yes', 'warn' => [27, 54],
            'how' => 'Stand straight. From the top of your shoulder, right beside your neck, down your front to the middle of your kneecap. Looking down changes the number, so have someone read it.'],
        'shoulder_floor' => ['label' => 'Shoulder to floor', 'group' => 'down', 'view' => 'body_front', 'helper' => 'yes', 'warn' => [42, 78],
            'how' => 'Stand straight in the shoes you wear with garb. From the top of your shoulder, right beside your neck, down to the floor.'],
        'upper_arm'      => ['label' => 'Around your upper arm', 'group' => 'arm', 'view' => 'arm_bent', 'helper' => 'eases', 'warn' => [8, 30],
            'how' => 'Wrap the tape around the thickest part of your upper arm, with the arm relaxed.'],
        'sleeve'         => ['label' => 'Shoulder to wrist, arm bent', 'group' => 'arm', 'view' => 'arm_bent', 'helper' => 'yes', 'warn' => [15, 30],
            'how' => 'Put your hand on your hip. From the bony point of your shoulder, over your elbow, to your wrist bone.'],
        'forearm'        => ['label' => 'Around your forearm', 'group' => 'arm', 'view' => 'arm_bent', 'helper' => 'no', 'warn' => [7, 20],
            'how' => 'Wrap the tape around the thickest part of your forearm, a little below the elbow.'],
        'forearm_length' => ['label' => 'Wrist to elbow crease', 'group' => 'arm', 'view' => 'arm_bent', 'helper' => 'no', 'warn' => [6, 14],
            'how' => 'From the crease at your wrist to the crease inside your elbow, arm straight.'],
        'wrist'          => ['label' => 'Around your wrist', 'group' => 'arm', 'view' => 'hand', 'helper' => 'no', 'warn' => [4.5, 11],
            'how' => 'Wrap the tape around your wrist, just over the wrist bone.'],
        'hand_round'     => ['label' => 'Around your knuckles', 'group' => 'arm', 'view' => 'hand', 'helper' => 'no', 'warn' => [5.5, 12],
            'how' => 'Hold your hand flat. Wrap the tape around your knuckles, leaving out the thumb. Use your bigger hand.'],
        'hand_length'    => ['label' => 'Wrist to middle fingertip', 'group' => 'arm', 'view' => 'hand', 'helper' => 'no', 'warn' => [5, 11],
            'how' => 'Palm up. From the crease at your wrist to the tip of your middle finger.'],
        'below_knee'     => ['label' => 'Around your leg, below the knee', 'group' => 'leg', 'view' => 'leg', 'helper' => 'no', 'warn' => [9, 26],
            'how' => 'Wrap the tape around your leg just below the kneecap, where a garter would stay up.'],
    ];

    /** Pairs where the first should be smaller. A breach asks for a second look. */
    public const SMALLER_THAN = [
        ['head_over', 'head'], ['neck', 'shoulder_round'], ['shoulder_width', 'shoulder_round'],
        ['shoulder_waist', 'shoulder_knee'], ['shoulder_knee', 'shoulder_floor'], ['wrist', 'forearm'],
    ];

    /** The order we ask in at first: these four unlock the common pieces. */
    public const STARTER = ['head', 'hood_drape', 'sash_loop', 'belt_line'];

    public const PIECE_GROUPS = [
        'head' => 'Headwear', 'hoods' => 'Hoods and mantles', 'sashes' => 'Sashes and belts',
        'tokens' => 'Favors and jewelry', 'garb' => 'Garb', 'cloaks' => 'Cloaks',
        'arms' => 'Hands and arms', 'other' => 'Anything else',
    ];

    /**
     * Every piece. sets: alternative sufficient sets of measurements; any one
     * complete set means ready. The first set is the preferred one. [[]] means no measurement is needed.
     * nice: improves the fit, never blocks. common: listed first.
     */
    public const PIECES = [
        'headband'   => ['label' => 'Headband',                'group' => 'head',   'sets' => [['head']], 'choices' => ['head_sits']],
        'circlet'    => ['label' => 'Circlet',                 'group' => 'head',   'common' => true, 'sets' => [['head']], 'choices' => ['head_sits', 'metal']],
        'coronet'    => ['label' => 'Coronet',                 'group' => 'head',   'sets' => [['head']], 'choices' => ['head_sits', 'metal']],
        'crown'      => ['label' => 'Crown',                   'group' => 'head',   'sets' => [['head']], 'choices' => ['head_sits', 'metal']],
        'hat'        => ['label' => 'Hat',                     'group' => 'head',   'sets' => [['head']], 'nice' => ['head_over']],
        'coif'       => ['label' => 'Coif or fitted cap',      'group' => 'head',   'sets' => [['head', 'head_over']]],

        'hood'       => ['label' => 'Hood or cowl',            'group' => 'hoods',  'common' => true, 'sets' => [['head', 'hood_drape']], 'nice' => ['neck', 'shoulder_round'], 'choices' => ['hood_front', 'hood_mantle']],
        'mantle'     => ['label' => 'Mantle or capelet',       'group' => 'hoods',  'sets' => [['neck', 'shoulder_round']], 'choices' => ['cloak_fasten']],

        'sash'       => ['label' => 'Sash (over the shoulder)', 'group' => 'sashes', 'common' => true, 'sets' => [['sash_loop']], 'choices' => ['sash_side', 'sash_width']],
        'waist_sash' => ['label' => 'Waist sash',              'group' => 'sashes', 'sets' => [['belt_line'], ['waist']]],
        'belt'       => ['label' => 'Belt',                    'group' => 'sashes', 'common' => true, 'sets' => [['belt_line'], ['waist']], 'choices' => ['belt_sits', 'belt_width', 'belt_closure']],
        'baldric'    => ['label' => 'Baldric',                 'group' => 'sashes', 'sets' => [['sash_loop']], 'choices' => ['sash_side']],
        'garter'     => ['label' => 'Garter',                  'group' => 'sashes', 'sets' => [['below_knee']]],

        'favor'      => ['label' => 'Favor',                   'group' => 'tokens', 'common' => true, 'sets' => [[]]],
        'medallion'  => ['label' => 'Medallion',               'group' => 'tokens', 'common' => true, 'sets' => [[]], 'choices' => ['metal', 'chain_hangs']],
        'chain'      => ['label' => 'Chain',                   'group' => 'tokens', 'sets' => [[]], 'nice' => ['neck', 'shoulder_round'], 'choices' => ['metal', 'chain_hangs']],
        'brooch'     => ['label' => 'Pin or brooch',           'group' => 'tokens', 'sets' => [[]], 'choices' => ['metal']],
        'torc'       => ['label' => 'Torc',                    'group' => 'tokens', 'sets' => [['neck']], 'choices' => ['metal']],
        'arm_ring'   => ['label' => 'Arm ring',                'group' => 'tokens', 'sets' => [['upper_arm']], 'choices' => ['metal']],
        'bracelet'   => ['label' => 'Bracelet',                'group' => 'tokens', 'sets' => [['wrist']], 'choices' => ['metal']],
        'spurs'      => ['label' => 'Spurs',                   'group' => 'tokens', 'sets' => [[]], 'choices' => ['metal']],
        'pouch'      => ['label' => 'Pouch',                   'group' => 'tokens', 'sets' => [[]]],

        'tabard'     => ['label' => 'Tabard (open sides)',     'group' => 'garb',   'sets' => [['chest', 'shoulder_knee', 'head'], ['shoulder_width', 'shoulder_knee', 'head']], 'choices' => ['garb_hem']],
        'surcoat'    => ['label' => 'Surcoat (closed sides)',  'group' => 'garb',   'sets' => [['chest', 'shoulder_knee', 'head']], 'nice' => ['shoulder_width', 'hip'], 'choices' => ['garb_hem']],
        'tunic'      => ['label' => 'Tunic or shirt',          'group' => 'garb',   'sets' => [['chest', 'shoulder_knee', 'head', 'sleeve', 'upper_arm'], ['chest', 'shoulder_knee', 'head', 'sleeve', 'hand_round']], 'nice' => ['shoulder_width', 'hip', 'waist', 'shoulder_waist'], 'choices' => ['garb_hem', 'sleeve_style']],
        'robe'       => ['label' => 'Robe or gown',            'group' => 'garb',   'sets' => [['chest', 'shoulder_floor', 'head', 'sleeve', 'upper_arm'], ['chest', 'shoulder_floor', 'head', 'sleeve', 'hand_round']], 'nice' => ['shoulder_width', 'hip', 'waist', 'shoulder_waist'], 'choices' => ['sleeve_style']],
        'stole'      => ['label' => 'Stole',                   'group' => 'garb',   'sets' => [['shoulder_knee'], ['shoulder_floor']], 'nice' => ['neck']],

        'cloak'      => ['label' => 'Cloak (long)',            'group' => 'cloaks', 'common' => true, 'sets' => [['neck', 'shoulder_floor']], 'nice' => ['shoulder_round', 'hood_drape'], 'choices' => ['cloak_fasten', 'cloak_hood']],
        'cape'       => ['label' => 'Cape (knee or shorter)',  'group' => 'cloaks', 'sets' => [['neck', 'shoulder_knee']], 'nice' => ['shoulder_round'], 'choices' => ['cloak_fasten']],

        'gloves'     => ['label' => 'Gloves',                  'group' => 'arms',   'sets' => [['hand_round', 'hand_length']], 'nice' => ['wrist']],
        'bracers'    => ['label' => 'Bracers',                 'group' => 'arms',   'sets' => [['wrist', 'forearm', 'forearm_length']]],

        'banner'     => ['label' => 'Banner or pennon',        'group' => 'other',  'sets' => [[]]],
        'other'      => ['label' => 'Something else',          'group' => 'other',  'sets' => [[]]],
    ];

    /** Pick-one preferences, shared across pieces like measurements are. */
    public const CHOICES = [
        'head_sits'    => ['label' => 'Where it sits',     'options' => ['forehead' => 'Low, across the forehead', 'high' => 'Higher, at the hairline']],
        'metal'        => ['label' => 'Metal color',       'options' => ['gold' => 'Gold', 'silver' => 'Silver', 'other' => 'Copper or dark', 'any' => 'Any']],
        'hood_front'   => ['label' => 'Hood front',        'options' => ['open' => 'Open', 'closed' => 'Closed, pulls on', 'cowl' => 'Loose cowl', 'any' => 'Any']],
        'hood_mantle'  => ['label' => 'Hood shoulder length', 'options' => ['neck' => 'Neck only', 'shoulder' => 'Covers the shoulders', 'elbow' => 'To the elbow', 'any' => 'Any']],
        'sash_side'    => ['label' => 'Shoulder it sits on', 'options' => ['left' => 'Your left', 'right' => 'Your right', 'any' => 'Either']],
        'sash_width'   => ['label' => 'Sash width',        'options' => ['narrow' => '2 to 3 inches', 'medium' => '4 to 5 inches', 'wide' => '6 inches or more', 'any' => 'Any']],
        'belt_sits'    => ['label' => 'Belt sits at',      'options' => ['waist' => 'Waist', 'hip' => 'Hips']],
        'belt_width'   => ['label' => 'Belt width',        'options' => ['narrow' => 'About 1.5 inches', 'medium' => 'About 2 inches', 'wide' => '3 inches or more', 'any' => 'Any']],
        'belt_closure' => ['label' => 'Belt closure',      'options' => ['buckle' => 'Buckle', 'ring' => 'Ring with a hanging tail', 'any' => 'Any']],
        'chain_hangs'  => ['label' => 'Chain hangs to',    'options' => ['collar' => 'Collarbone', 'chest' => 'Mid-chest', 'low' => 'Below the chest', 'any' => 'Any']],
        'garb_hem'     => ['label' => 'Hem falls at',      'options' => ['thigh' => 'Mid-thigh', 'knee' => 'Knee', 'calf' => 'Mid-calf']],
        'sleeve_style' => ['label' => 'Sleeves',           'options' => ['short' => 'Short', 'long' => 'Long', 'any' => 'Any']],
        'cloak_fasten' => ['label' => 'Fastening',         'options' => ['clasp' => 'Clasp', 'tie' => 'Tie', 'brooch' => 'Pin or brooch', 'any' => 'Any']],
        'cloak_hood'   => ['label' => 'Hood on the cloak', 'options' => ['yes' => 'Yes', 'no' => 'No', 'any' => 'Either']],
    ];

    /** Style for every piece. */
    public const STYLE = [
        'fav_colors'      => 'Colors I like',
        'avoid_colors'    => 'Colors to avoid',
        'avoid_materials' => 'Allergies and materials to avoid',
        'general_notes'   => 'Anything else a maker should know',
    ];

    /** Award::OptionGroupLabelFor() group => [pre-selected pieces, quick adds]. */
    public const AWARD_DEFAULTS = [
        'Paragons'         => [['sash'],    ['favor']],
        'Masterhoods'      => [['hood'],    ['favor']],
        'Noble Titles'     => [['circlet'], ['coronet', 'medallion']],
        'Knighthoods'      => [['belt'],    ['chain', 'spurs']],
        'Associate Titles' => [['belt'],    ['favor']],
    ];

    public static function numberOf(string $measure): int
    {
        return (int) array_search($measure, array_keys(self::MEASURES), true) + 1;
    }

    /**
     * Is there enough to make $piece? $have lists the measurement keys on file.
     *
     * State: 'no_measurements' (fits anyone), 'ready' or 'missing'. Missing is
     * the shortest way to ready: what the closest set still lacks, the earlier
     * set winning a tie. Set is that set. Nice lists useful extras not on file,
     * including the preferred set's when a later one is what made it ready.
     *
     * @param list<string> $have
     * @return array{State: 'no_measurements'|'ready'|'missing', Set: list<string>, Missing: list<string>, Nice: list<string>}
     */
    public static function readiness(string $piece, array $have): array
    {
        $def = self::PIECES[$piece] ?? null;
        if ($def === null) {
            throw new InvalidArgumentException('Unknown regalia piece.');
        }
        $best = null;
        foreach ($def['sets'] as $set) {
            $missing = array_values(array_diff($set, $have));
            if ($best === null || count($missing) < count($best['Missing'])) {
                $best = ['Set' => $set, 'Missing' => $missing];
            }
        }
        $nice = array_merge($best['Missing'] ? [] : $def['sets'][0], $def['nice'] ?? []);
        $state = $best['Set'] === [] ? 'no_measurements' : ($best['Missing'] ? 'missing' : 'ready');

        return ['State' => $state] + $best + ['Nice' => array_values(array_diff($nice, $have))];
    }

    /** Every measurement a maker of these pieces may use, any set or nice. */
    public static function measuresFor(array $pieces): array
    {
        $keys = [];
        foreach ($pieces as $piece) {
            $def = self::PIECES[$piece] ?? ['sets' => []];
            $keys = array_merge($keys, $def['nice'] ?? [], ...$def['sets']);
        }

        return array_values(array_intersect(array_keys(self::MEASURES), $keys));
    }

    /**
     * The missing measurement worth taking next: the starter four in order, then
     * the one that finishes the most pieces (common pieces count double), then the one that brings most pieces closer, then list order.
     * Null when every piece is ready.
     */
    public static function nextMeasure(array $have): ?string
    {
        foreach (self::STARTER as $key) {
            if (!in_array($key, $have, true)) {
                return $key;
            }
        }
        $score = [];
        foreach (self::PIECES as $piece => $def) {
            $missing = array_map(static fn (array $set): array => array_values(array_diff($set, $have)), $def['sets']);
            if (in_array([], $missing, true)) {
                continue;
            }
            foreach (array_unique(array_merge(...$missing)) as $key) {
                $finishes = in_array([$key], $missing, true);
                $score[$key] = ($score[$key] ?? 0) + ($finishes ? 100 : 1) * (isset($def['common']) ? 2 : 1);
            }
        }
        $best = null;
        foreach (array_keys(self::MEASURES) as $key) {
            if (isset($score[$key]) && ($best === null || $score[$key] > $score[$best])) {
                $best = $key;
            }
        }

        return $best;
    }

    /**
     * Why a length deserves a second look, or null. Never a reason to refuse.
     * 'unit' when it would be ordinary in the other unit (57 typed as inches).
     */
    public static function secondLook(string $measure, int $units, string $unit): ?string
    {
        [$low, $high] = self::MEASURES[$measure]['warn'];
        $fits = static fn (float $inches): bool => $inches >= $low && $inches <= $high;
        $inches = $units / 254000;
        if ($fits($inches)) {
            return null;
        }

        return $fits($unit === 'in' ? $inches / 2.54 : $inches * 2.54) ? 'unit' : 'range';
    }

    /** @return array{Pieces: list<string>, Also: list<string>} for an award's group label */
    public static function defaultsFor(string $awardGroup): array
    {
        [$pieces, $also] = self::AWARD_DEFAULTS[$awardGroup] ?? [[], []];

        return ['Pieces' => $pieces, 'Also' => $also];
    }
}
```

### `system/lib/ork3/class.RegaliaLength.php`

```php
<?php

class RegaliaLength
{
    /** Units of 0.00001 cm. One inch is exactly 254000; 1/16 inch exactly 15875. */
    private const PER = ['in' => 254000, 'cm' => 100000];

    /**
     * A typed length as units, or null if it cannot be read. Accepts 22, 22.5,
     * 22,5, 22 1/2, 22-1/2, 22½, 1/2, and a trailing ", in, inches or cm that
     * overrides $unit. Fractions are halves to sixteenths.
     */
    public static function parse(string $raw, string $unit): ?int
    {
        $s = strtr(mb_strtolower(trim($raw), 'UTF-8'), [
            '½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '⅛' => ' 1/8', '⅜' => ' 3/8', '⅝' => ' 5/8', '⅞' => ' 7/8',
            '”' => '"', '″' => '"', "''" => '"', '⁄' => '/',
        ]);
        if (preg_match('/^(.*?)\s*("|in\.?|inch|inches|cm\.?)\z/s', $s, $m)) {
            [$s, $unit] = [$m[1], $m[2][0] === 'c' ? 'cm' : 'in'];
        }
        if (!isset(self::PER[$unit])) {
            return null;
        }
        $per = self::PER[$unit];
        if (preg_match('/^(\d{1,3})(?:[.,](\d{1,3}))?\z/', trim($s), $m)) {
            $units = intdiv((int) ($m[1] . str_pad($m[2] ?? '', 3, '0')) * $per, 1000);
        } elseif (preg_match('~^(?:(\d{1,3})(?:\s+|\s*-\s*))?(\d{1,2})/(2|4|8|16)\z~', trim($s), $m) && (int) $m[2] < (int) $m[3]) {
            $units = (int) $m[1] * $per + intdiv((int) $m[2] * $per, (int) $m[3]);
        } else {
            return null;
        }

        return $units > 0 && $units < 1000 * $per ? $units : null;
    }

    /** Units for display: inches as a tape fraction when exact to 1/16, else decimals. */
    public static function format(int $units, string $unit): string
    {
        if ($unit === 'in' && $units % 15875 === 0) {
            $n = intdiv($units, 15875);
            [$whole, $num, $den] = [intdiv($n, 16), $n % 16, 16];
            while ($num && $num % 2 === 0) {
                [$num, $den] = [$num / 2, $den / 2];
            }
            return trim(($whole || !$num ? $whole : '') . ($num ? " {$num}/{$den}" : ''));
        }

        return rtrim(rtrim(number_format($units / self::PER[$unit], $unit === 'in' ? 3 : 2, '.', ''), '0'), '.');
    }
}
```
