# Circle of Knights Manager — How to Use

The Circle of Knights Manager gives a kingdom's knights one place to see who the knights are, whether
they are eligible to take part in the Circle's business, and who is on the road to knighthood. It has
two halves: a **Roster** of current knights, and a **Candidates** pipeline that follows a player from
first mention to knighting.

Find it under **Reports > Awards > Circle of Knights** on your kingdom page. The link only appears if
you are allowed in.

---

## Who can do what

| Role | What they can do |
|---|---|
| **ORK admin** | Everything, in every kingdom, including naming a Guildmaster without that person holding a knighthood |
| **Guildmaster of Knights (GMoK)** | View everything, manage the pipeline, change settings, and add or remove deputies. The GMoK cannot name, replace or remove a Guildmaster, themselves included |
| **Deputy** | The same day-to-day powers as the GMoK on the pipeline and settings, but no appointments: a deputy cannot add or remove deputies or name a Guildmaster |
| **Kingdom officer with CREATE authority** (usually the Monarch and Prime Minister) | View the module, name or replace the GMoK, and add or remove deputies. Appointment is under **Admin > Knights > Circle of Knights: Guildmaster** on the kingdom page. Until a GMoK is named, the kingdom's Monarch and Prime Minister see a to-do on their My Amtgard tab that links there |
| **Kingdom officer with EDIT authority** | View the roster, and the pipeline too when the kingdom setting "officers see the pipeline" is on (the default) |
| **Resident knights** | View-only |
| **Everyone else** | No access |

Nobody sees or acts on their own candidacy, the GMoK, deputies and ORK admins included. Another Circle
officer handles it.

The GMoK must be a knight (an ORK admin may waive that), and the GMoK and deputies must be active,
non-Legend players who live in the kingdom or one of its principalities and are not suspended or banned. If that
stops being true, their access stops too; the officer list marks them **No access** with the reason, and
access returns if it is put right. Naming a new GMoK replaces the old one.
Deputies do not need to be knights. Players marked as Legends
are never listed as candidates or appointed; someone who becomes a Legend leaves the board. Every appointment and removal is recorded in the ORK's audit
log.

**Suspended and banned players** are left out of the Circle altogether while that lasts: they are not on the
Roster, the Candidates board or the suggestions, and cannot be added, moved or voted on. Their candidacies
stay on record and come back when the suspension or ban ends.

---

## The five orders

The Circle tracks the five knightly orders in the ORK: **Knight of the Flame, Crown, Serpent and Sword**,
and **Knight of Battle**. Knight of Battle is the fifth order. A player may hold more than one, and each
order is a separate candidacy.

---

## The Roster

The Roster lists every active knight whose home is in the kingdom (principalities included, by default),
plus knights from elsewhere who have signed in within the kingdom during the window. Non-residents are
marked as such.

* Filter by order with the pills across the top, and tick **Eligible only** or **Residents only**.
* Each row shows sign-ins in the window, dues status, waiver, months as a knight, and an
  Eligible flag. If someone is not eligible, the reasons are listed.
* **Export CSV**, at the end of the filter bar, downloads the list as currently filtered.
* The sentence above the table spells out the current rules, plus any caveat the GMoK wrote.

---

## Configuring eligibility (Settings tab)

The GMoK and deputies set the rules. Everyone else sees them read-only. Until a kingdom saves anything,
sensible defaults apply. The rules are grouped into three sections.

**Attendance**

| Setting | Meaning | Default |
|---|---|---|
| Minimum sign-ins | How many sign-ins a knight needs | 6 |
| Window (months) | How far back to look (1-24) | 6 |
| Count | Every sign-in, distinct days, or distinct weeks | Every sign-in |
| Where sign-ins count | In this kingdom, or anywhere | In this kingdom |
| Online sign-ins | As the kingdom counts them, count them, or do not count them | As the kingdom counts them |
| Include principalities | Treat principalities as part of the kingdom. This does not depend on the kingdom's statistics setting | On |

**Standing**

| Setting | Meaning | Default |
|---|---|---|
| Require paid dues | Dues must be paid | On |
| Where dues count | In this kingdom, or anywhere (only when dues are required) | In this kingdom |
| Require a signed waiver | A waiver on file | Off |
| Require living in this kingdom | Home kingdom is this one | On |
| Minimum months as a knight | Time since knighting (0-600) | 0 |
| Also apply the kingdom's voting rules | Also require whatever the kingdom's voting-eligibility rules require. A resident the voting report does not list, such as one whose park is not active, does not pass | Off |

**Candidates**

| Setting | Meaning | Default |
|---|---|---|
| Suggest players from ladder rank | Rank at which the suggested watchlist starts (1-12) | 9 |
| Kingdom officers can see Candidates | Let EDIT officers view the Candidates tab. The monarchy, resident knights and Circle officers always can | On |

**Note shown with the roster** (free text, up to 1000 characters, blank by default) appears above the roster.

The same tab holds the **Circle officers** card, which lists the GMoK and deputies. Kingdom officers with
CREATE authority (and ORK admins) can name the Guildmaster and add or remove deputies there; the GMoK can
add and remove deputies. Search for a player in your kingdom to appoint them.

---

## The Candidates pipeline

A **candidacy** is one player for one order. The same player can be a candidate for two orders at once.

### Stages

1. **Watchlist** — someone the Circle is keeping an eye on.
2. **Masterhood** — the player holds the master title of the matching ladder that leads to that order.
3. **Under Discussion** — the Circle is talking about them.
4. **Voting** — a vote is under way.
5. **Knight-Elect** — approved, awaiting the ceremony.
6. **Knighted** — the knighthood has been granted. Reached automatically.

Two more stages sit outside the path:

* **Holding** — parked for now. A candidate can be put on Hold from any stage and later moved back to any
  stage (or dismissed).
* **Dismissed** — removed from active consideration. Dismissal stops automatic re-adding. A dismissed
  candidate can be moved back to any stage, or re-added, which puts them on the Watchlist. Use **Show
  dismissed** to see them.

### Allowed moves

A card can move from any stage to any other, so a Circle catching up its records can drag a candidate
straight from Masterhood to Knight-Elect. Two exceptions: only the ORK moves a card **into Knighted**
(when the knighthood is recorded), and a **Knighted** card does not move again unless the knighthood is
revoked. Then it is marked **Knighthood revoked**, stays at the top of the Knighted column, and can be moved
to any other stage or dismissed.

**Holding** sits at the far left, folded to a narrow "HOLDING (n)" tab. Click it to open the column and use
**<** to fold it again; your choice is remembered on this device. You can drop a card on the folded tab.

The **Knighted** column lists everyone knighted in the past six months, newest first, including players
who never went through the pipeline (their card opens their profile). Older Knighted candidacies drop off
the column but stay on record.

The **Masterhood** column hides players with no sign-in in the past year. **Show inactive** brings them back.

Drag a card to a new column, or use the card's **Move to** menu. Leaving **Voting** opens a short form
asking for the outcome, the votes for, against and abstaining, and a comment. Leave the votes blank if no
count was taken. Comments can be read by everyone who sees Candidates; use a note for anything private. Every move is written to the
candidate's history.

**Already a knight.** A coloured belt beside a name, the same one profiles use, marks each knighthood the
player already holds. Hover over it for the order. Belts also show on suggested players and in the card's panel.

**One player, several orders.** When a player has more than one candidacy in a column, the cards stack. Drag
the stack, or use **Move all**, to move every order together. Click it to split it into separate cards, each
of which drags and moves on its own; **Stack** gathers them again. Closing a vote on a stack records one
outcome and a separate count for each order.

Click a card to open the candidate's side panel:

* **Facts** — the same standing facts the Roster shows for knights, counted under this kingdom's rules:
  sign-ins in the window (against the minimum), dues (and when they run to), waiver and
  residence, plus the player's rank in each ladder that leads to this order and whether they hold its
  Master. There is no eligible/not-eligible verdict, because a candidate is not yet a knight.
* **History** — every move, with who made it, any comment and any vote tally.
* **Notes** — private to the Circle's officers (GMoK, deputies and ORK admins), who add them. Other viewers
  are told so. A note can
  be deleted by its author or any Circle officer.

### Automatic transitions

The system keeps the pipeline honest and never moves anyone backwards:

* When a player is **granted the knighthood** for the order, that candidacy becomes **Knighted**, from any stage.
* Only the candidacy for the order they were knighted in moves. A new Knight of the Crown who is also a
  Master Rose stays in the columns tracking them toward the Flame.
* When a **Watchlist** player is granted the matching **master** title, they move to **Masterhood**. A Master
  an officer moves back to the Watchlist stays there.
* Residents who already hold a master title but not the matching knighthood and have no candidacy are
  added to **Masterhood** automatically.
* Automatic moves are recorded in history as "Automatic: ..." with no human actor. The **Refresh** button
  re-runs the check on demand.

Ladder awards map to orders automatically where the ORK knows the mapping.
If a ladder does not map to an order, the GMoK chooses the order when promoting.

### Suggested watchlist

Above the Watchlist is a **Suggested** drawer. It lists resident players at or above the **watchlist
minimum rank** in a knight-track ladder who do not hold the knighthood and are not already candidates.
The suggested rule is **rank 9 or 10**: set the minimum to 9 (the default) to start suggesting at rank 9, or
to 10 for a shorter list. Suggestions are computed each time; nothing is stored until you act.

Players with no sign-in anywhere in the past year are tucked away. **Show older candidates** brings them
back, each with the date they last signed in.

* **Promote** adds them to the Watchlist (you pick the order if it cannot be worked out).
* **Dismiss** removes the suggestion so it does not return. It is kept under **Show dismissed**.

---

## Tips

* Appoint the GMoK first; they then set the rules and add their own deputies.
* The roster is cached for five minutes. Saving settings clears the cache.
