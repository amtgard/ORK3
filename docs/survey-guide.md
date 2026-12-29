# Surveys — How to Use

The ORK can build and run surveys of its own players. Kingdom and park officers put a survey
together from a set of question types. Players find it on **My Amtgard**, on their kingdom and park
pages, in the site banner, or through a share link.
Results come back as charts, a table of responses and a downloadable spreadsheet, all without
leaving the ORK and without asking anyone to type their kingdom or how long they've played.

---

## Who can do what

| Job | Who can do it |
|---|---|
| **Create a survey** | An ORK admin (any scope, including ORK-wide), a kingdom officer with CREATE or ADMIN authority (for their kingdom and its principalities), a park officer with CREATE or ADMIN authority (for their park) |
| **Manage a survey** — build, open/close, see results, export | Anyone with CREATE or ADMIN authority over that survey's kingdom or park. That includes the kingdom's officers for a park or principality survey, ORK admins, and whoever holds those offices in future reigns |
| **Answer a survey** | Any logged-in player the survey's audience settings let in |

An officer with **edit-only** authority cannot create or manage surveys; only CREATE and ADMIN
authority reach the survey tool. There is no separate "survey manager" role.

---

## Building a survey

Open **Surveys** from your kingdom or park's Admin Tasks tab (or the Admin panel, for an ORK-wide
survey), then **+ New Survey**. The Surveys list has a search box
and status buttons, and each survey has **Build**, **Results** and **Settings**, with Preview, Copy
share link, Copy preview link, Bonus credit, Clone, Archive and Delete under **⋯**. A new survey
starts as a single-page **draft**, and players can't see it until you open it.

- **The canvas** shows your pages as a player will see them, from the welcome screen to the
  thank-you screen. Click a question to edit it in place: type the question, click an option to
  rename it, use **Add option** or **add "Other"**, and use the card's toolbar to change its type,
  make it required, duplicate or delete it. The **⋯** menu holds skip logic, shuffling and answer
  limits. **+ Add Element** adds a multiple-choice question at the end of
  that page, and **Choose a type** beside it adds any other kind.
- **The strip under the title** shows who the survey reaches, when it closes, whether the privacy
  question is on, and whether it has a bonus credit or a site banner. Press any of them to change it.
- **Settings** opens every setting in one window: Basics, Audience, Schedule, Privacy, Bonus credit,
  Promotion (site banner, share link and preview link) and Experience (progress bar, resume, changing answers,
  accent colour). The same window opens from **Settings** beside each survey on the Surveys list, so
  you can change a closing date without going into the builder. The site banner is **on** for every
  new survey; untick it in Promotion if you'd rather reach players only by share link.
- **More** holds the share link, the preview link and this guide, and on a phone Preview and Results too.

Everything saves as you go. The pill in the header says **Saved**, **Saving…** or **Not saved**
(a field was left blank where it can't be, or the change was refused; fix the field and it saves). If
you ever see *"Your security token expired. Reload the page and try again."*, reload the page.
It means your login session changed, and it protects your survey from forged changes.

**Images.** Each image can be up to 2 MB (JPEG or PNG); large pictures are shrunk to 1600 pixels
on the longest side. A survey can hold up to 40 images and 40 MB in total. When you reach either
limit, the ORK first clears out images that no question, screen or text uses any more (anything
uploaded in the last hour is kept, in case you're still placing it). If the survey is still full,
the upload is refused and the message says which limit you hit.

### Previewing, and asking others for feedback

**Preview** runs the survey as a player will see it, without saving anything. Turn on **Show all
questions on one page** at the top to read it straight through instead: every page follows the last
with a marked page break, and a question or page that only shows after a certain answer is
included and says so.

To let someone else look, use **Copy preview link** (under **More** in the builder, or **⋯** on the
Surveys list) and send it to them. They need to be logged in to the ORK, but they don't need any
survey permissions or to be in the survey's audience, and it works while the survey is still a draft.
They can try every question. Nothing they enter is saved or sent, so ask them to tell you what they
think some other way, and they can't edit the survey or see its results.

Anyone logged in who gets the link can use it, so in **Settings → Promotion** you can **Replace link**
(the old one stops working) or **Turn off** the link altogether. This isn't the share link: that one is
for players answering the survey, and only works while it is open.

### Opening, closing and returning to draft

**Open survey** shows how many players it reaches, when it closes, the privacy question and the
banner, each with a **Change** link, before anything goes out. It won't open while a question or
option still has its starter text ("New question", "Option 1"): those are marked for you to fix.

Opening locks the questions, options and pages. You can still fix wording and change settings; a
settings change on an open survey that affects who can answer asks you to confirm it.

If you spot a mistake straight away, **Return to draft** unlocks everything, as long as nobody has
answered yet. After the first response, clone the survey instead. **Close survey** stops new
responses, and you can reopen it later.

### Letting players change their answers

In **Experience**, tick **Allow respondents to change their answers before the survey closes**
to let players come back and update what they sent. It's off by default, and you can turn it on
or off while the survey is open. It suits long surveys, such as a big pairwise question, where
players may want to do some matchups now and add more later.

While it's on:

- A player who has answered sees **Update my answers** on the survey's card, and the survey link
  opens their own answers for them to change. Their thank-you screen also gives them a link they
  can keep, for coming back later.
- An update replaces their earlier answers. It's still one response, so it isn't counted twice
  and never earns a second bonus credit.
- The privacy question isn't asked again. The choice a player made the first time stays.
- Once the survey closes, the answers are final, and the link says the survey has closed.

**Privacy.** To find a player's response again, the ORK keeps a private link from each response
to the player who sent it, for as long as the survey is open. Nobody can see it in the results,
the CSV or anywhere else in the ORK, and it's removed once the survey closes (or when you turn
this setting off). Anonymous and partial responses are only fully unlinkable from that point on.
If you share results while the survey is open, an edit can change the shared totals by one
person's answers, so someone comparing two looks at them could see what that one edit changed.

**Earlier responses.** Responses sent before you turned this on can't be changed, because no
link was kept for them. Those players see the usual "already completed" message.

### Question types

| Type | What it collects |
|---|---|
| Multiple choice, Dropdown, Yes / No | One pick from a list |
| Checkboxes | Several picks, with an optional minimum/maximum |
| Rating | A 1–5 (or custom range) star or number scale |
| NPS | The standard 0–10 "how likely are you to recommend…" scale |
| Matrix | A grid: several rows, each answered against the same set of columns |
| Ranking | Put a list of options in order. Shuffled for each player by default, so nobody is nudged toward the order you typed. A list the player never moved isn't counted as an answer; on a required ranking they can press **Keep this order** |
| Pairwise | Two options at a time: the player picks one or calls a tie. Results rank every option by how often it wins. See **Pairwise questions** below |
| Short text / Paragraph | Free text, one line or several |
| Number | A numeric answer, with optional min/max/step/unit |
| Date | A calendar date |
| Section | A heading with no question, to break up a long page |
| Image | A picture with an optional caption, and no question |

If you turn on **Shuffle the options for each respondent**, an "Other (please specify)" option
always stays at the bottom.

Any Multiple choice, Dropdown, Yes / No or Checkboxes question can drive **skip logic**: a later
question or page can be set to show only when a chosen option was picked. Skip logic is one level
deep, so a question that depends on another can't itself be a dependency.

### Pairwise questions

Pairwise asks "this or that?" over and over, instead of making anyone sort a long list at once. Type or
paste the options into the box, one per line. The (?) beside the box explains everything below with
your question's own numbers.

- **Scoring.** A win is 1 point, a tie is ½ to each option, a loss is 0. An option's **win %** is its
  points divided by the matchups it appeared in, and results rank options by win %.
- **Random for everyone.** Each player gets their own random order of matchups, with sides picked at
  random.
- **How many matchups.** N options make N × (N − 1) ÷ 2 matchups: 10 options is 45, 30 options is 435.
  Players aren't asked to do them all. A progress bar shows how far they've got and cheers them on at
  four marks:

| Matchups | Can continue | Even better | Awesome | Fantastic |
|---|---|---|---|---|
| 30 or fewer | every matchup, if required (a plain bar) | | | |
| 31–105 | 30% | 40% | 50% | 60% |
| 106–200 | 20% | 30% | 40% | 50% |
| 201–300 | 10% | 20% | 30% | 40% |
| 301–500 | 10% | 15% | 20% | 25% |
| 501–1,000 | 5% | 10% | 15% | 20% |
| 1,001–2,000 | 2% | 4% | 6% | 8% |
| 2,001–5,000 | 1% | 2% | 3% | 4% |
| 5,001–10,000 | 0.5% | 1% | 1.5% | 2% |
| 10,001 or more | 0.25% | 0.5% | 0.75% | 1% |

- **Required or optional.** A required pairwise question won't let the player move on until they reach
  "Can continue". An optional one can be skipped, and whatever matchups the player did still count.
- **Keep it short.** Over 30 options the builder warns you. It still works, but each player covers a
  small slice of the matchups, so you need more players for the ranking to settle.
- **Results** show the possible matchups, the average share of matchups each player did, and every
  option's win % as a chart and a sortable table. The CSV lists each player's matchups, winner first.

### Structure lock

Once a survey has been **opened**, its structure is frozen. You can no longer add, delete, retype
or reorder questions, options or pages, so every response answers the same survey. Wording stays
editable: prompts, help text, option labels, welcome and thank-you screens, audience, schedule and
the banner setting can all be changed after opening.

A survey can't be opened until it has at least one question that records an answer (a Section or
Image alone won't do) and every question's settings are valid.

**Clone** copies a survey's full definition, images included, into a new draft. The copy starts
with no open/close dates and no event audience, so set its schedule before opening it. Its banner
is on, like any new survey's. **Delete** (a row action on the survey list) only works on a draft that has never collected a
response. Once responses exist, close or archive the survey instead.

---

## Who can answer: audience and schedule

Set these in the **Audience** and **Schedule** sections:

- **Scope.** A park survey reaches players whose home park is that park. A kingdom survey
  reaches the kingdom and its principalities. An ORK-wide survey can be limited to a list of
  **Kingdoms**; select none to invite every kingdom. You can move a survey to another org you
  hold while it is still a draft; once it has opened the scope is fixed, because respondents
  agreed to its officers seeing their answers. Clone it to run it elsewhere.
- **Exclude retired accounts.** Leaves out accounts marked retired. It does *not* check whether
  someone still plays; use the next option for that.
- **Attended in the last … months.** Only players with a sign-in at your park (for a park
  survey), in your kingdom or its principalities (for a kingdom survey), or anywhere (for an
  ORK-wide survey) within that many months, up to 120. Leave it at 0 to turn it off.
- **Attended an event.** Pick one of your park's or kingdom's published events (the list shows
  events from the past 12 months and the next 6). Anyone signed in at that event can answer,
  **including visitors** from other parks and kingdoms. This replaces the home park or kingdom
  rule, so it suits Coronation or event feedback surveys. You can also set *Attended in the last
  … months*: the sign-in at the event itself counts as a recent sign-in in your kingdom (and
  usually your park), so visitors still qualify as long as the event falls inside that window.
  Make the window long enough to reach back to the event. On a park survey, a visitor whose
  event credit was recorded against their own park won't pass the months rule, so leave it at 0
  if you want every attendee.
- **Minimum months played.** Players who have been playing at least this many months, counted
  from their first sign-in or the "playing since" date on their profile.
- **Opens and Closes.** A future opening date does not open the survey by itself; you still
  press **Open**. A past closing date closes an open survey automatically. Players see the
  closing date on the survey's first screen.

A player the survey can't reach is told why when they open it, for example *"This survey is open
to players who attended the event it asks about."* or *"This survey is open to players who have
attended recently."* A player from outside your park or kingdom sees the survey's title and who
it is for, *"This survey is for members of Felfrost."* or *"This survey is for players of The
Kingdom of the Nine Blades."*, so a shared link never dead-ends on "not found". They see nothing
else: no description, welcome copy or questions.

A player can never answer the same survey twice. When they finish, the ORK keeps a note that
"this player finished this survey". That note has no date and no link to their answers.

---

## Surveys from other levels

The Surveys list is organized by level: **Amtgard**, your **Kingdom**, and your **Park** each get
their own table. A kingdom officer sees every Amtgard-wide survey that reaches the kingdom, every
survey the kingdom or its principalities run, and every survey any park in the kingdom runs. A
park officer sees Amtgard-wide surveys that reach them, kingdom surveys that reach their park, and
their own park's surveys.

Surveys you didn't create show up alongside your own, with fewer actions: no Build, Preview,
Clone, or Archive, since you don't own the structure. You can still **Take** an open one, and
you'll see **Results** on it when its owner has shared them with you (see the next section) or
**Credits** when it offers a bonus credit. A shared row's response count shows as **—**
unless the owner shared results with everyone, since you can't see counts you weren't given
access to.

---

## Sharing results with kingdoms and parks

An Amtgard-wide survey's owner, or a kingdom survey's owner, can share its results one level down
from the survey's own **Privacy** section: **Don't share**, **each kingdom (or park) sees only its
own players**, or **everyone sees everyone's results**. A park survey has no one to share with, so
this option doesn't appear for one. Sharing is one level only — a park never gets results shared
down from an Amtgard-wide survey.

You also choose **when** the shared levels see results:

- **Ongoing** — as results come in, while the survey is still open.
- **After close** (the default) — 24 hours after the survey ends. A survey ends when you close it
  or when its closing date passes, whichever comes first. If you reopen it, shared results are
  hidden again until it ends again.

Until then, a shared kingdom or park sees a clock where its Results button would be, saying when
results open. Your own results are always live.

Shared results always show charts and stats, never the responses table, the individual-response
view, or exported spreadsheets, and the include-test-responses option is turned off for a shared
viewer. Nobody's name ever appears to a shared viewer, no matter what a respondent chose.

What counts toward a kingdom's or park's own view depends on what a respondent chose:

- A **kingdom's** shared view counts respondents who chose **With my name** and are in that
  kingdom, plus respondents who chose **Kingdom and years played only** and named that
  kingdom. Anonymous responses can't be attributed to a kingdom, so they're left out.
- A **park's** shared view counts respondents who chose **With my name** and whose home park at the
  time was that park. Only With my name records a park, so that's the only choice a park's view
  can count.

The usual "fewer than 5 responses" protection still applies to a shared view — a chart, or a group
within it, that would show fewer than 5 people is withheld the same way it is for the survey's own
managers.

---

## Bonus credits

A survey can give everyone who answers it and links their answers to their profile a **bonus
credit**: one class credit toward their levels, dated the day they answered. It is not attendance.
It counts for class levels only — not toward park or kingdom attendance, not toward voting
eligibility — and it never creates an event.

**Who can turn it on.** The survey's own officers, and officers of any kingdom or park the survey
reaches — for an Amtgard-wide survey, any kingdom in its audience (a park may follow once its
kingdom has); for a kingdom survey, the kingdom, its principalities, or any park in them; for a park
survey, that park only. Each org switches its own credit on from the **Credits** action on the
survey list, or the survey's own officers from **Bonus credit** in the survey's Settings.

**The category.** The first time any org switches credit on, the ORK creates a bonus-credit
category for the survey, named **Survey Bonus – {survey title}**, worth 1 credit per player. A
kingdom or park survey's category belongs to the owning kingdom; an Amtgard-wide survey's is
Amtgard-wide, and a kingdom switching credit on adopts it. The category appears under **Bonus
Credits** on the Kingdom page like any other, grouped with other survey credits, so officers can
also grant or remove it by hand. It follows the survey's title if that changes, and is archived
when the survey is archived.

**Who is covered.** A park's switch covers its own members. A kingdom's switch covers the kingdom
and its principalities. The survey owner's switch covers everyone who answered, visitors included —
a visitor's own kingdom decides whether another kingdom's credit may reach them (**Bonus Credits →
Settings**, on by default).

**Only With my name earns a credit.** A respondent who chooses Kingdom and years played only or
Anonymous is never credited, because there's no profile to attach it to. The
consent screen always tells them before they choose: *"This survey gives a bonus credit…"* when a
credit covers them, or *"This survey may later give a bonus credit…"* when none does yet. A credit
is dated and visible on the profile, so only respondents who were shown one of those lines are ever
credited.

**One credit per player per survey.** If more than one org switches credit on for the same survey —
say, a kingdom and one of its parks — a player only ever gets one credit for it. Whichever org
switched on first covers that player. A credit an officer removes is not given again.

**It can be turned off.** Switching off stops credit for responses submitted after that moment.
Anyone who answered while it was on still gets theirs, even if it posts later. Credits already given
stay; an officer can remove them one at a time under Bonus Credits.

**Credits post automatically**, both for people who already answered when the switch goes on and
for everyone who answers afterward. The one exception: someone who chose With my name before the
consent screen said anything about credits never gets one, and the Credits panel tells you how
many that is before you switch on. A banned or suspended player's credit waits until the sanction
lifts.

---

## The privacy question: what players choose, and who sees what

Every survey ends with a **privacy question** unless you turn it off under Privacy. Its wording is fixed.
You can't edit it, so every player in every survey is promised the same thing.

On the first screen, players are told the choice is coming:

> At the end you'll choose whether your answers are linked to your profile, kept to your kingdom
> and years played, or fully anonymous.

On the last screen they choose:

> **Help us understand these results**
>
> Your answers are recorded either way. Choose what the ORK may attach to them:
> - **With my name** — Link my answers to my ORK profile. The *(every org that can manage the
>   survey: the park, its kingdom, and any parent kingdom)* officers and ORK administrators who run
>   this survey, now and in future reigns, will see my name beside my answers, including in
>   exported spreadsheets.
> - **Kingdom and years played only** — Record only my kingdom and a years-played
>   range, such as 3–5 years. No name, no profile link.
> - **Anonymous** — Record nothing about me.

When the survey allows **Update my answers**, the last option instead reads *"Record nothing about
me, apart from a private link kept only so I can change my answers; it is wiped when the survey
closes."* — the link (a key and a copy of the answers) exists on every response until close.

On a park survey that reads, for example, *"The Rivermoor officers, the Kingdom of the Wetlands
officers, and ORK administrators…"*: kingdom officers can manage every park survey in their kingdom,
and a parent kingdom's officers can manage its principality's surveys, so the copy names them too.

On an ORK-wide survey the first option says *"The ORK administrators who run this survey, now and
in future administrations, will see my name…"*.

The thank-you screen then says which choice was recorded, for example *"Your answers were recorded
anonymously."*

### What each choice stores

| | With my name | Kingdom and years played only | Anonymous |
|---|---|---|---|
| Name and profile link | Yes | No | No |
| Kingdom | Yes | Yes | No |
| How long they've played | Exact years | A range: Under 1 year, 1–2, 3–5, 6–10 or Over 10 years | No |
| When they submitted | Date and time | Date only | Date only |
| How long the survey took them | Yes | No | No |

**Who sees it:** the survey's managers (see *Who can do what* above), now and in future reigns;
for an ORK-wide survey, the ORK administrators. Nobody else, and never other players. The
kingdom and years-played range of a *Kingdom and years played only* response are
further protected by the small-group rule below. Answers linked with **With my name** show the player's name
in the results table, the individual-response view and the exported spreadsheet, so treat those
views as confidential.

If you turn the privacy question off, **every** response is stored as Anonymous; there is no
"always link" setting. The one exception: **Submit as test** (your own trial run from the builder)
is always stored linked, and test responses are left out of results unless you tick *Include test
responses*.

---

## Reading the results

**Results** shows, for each survey:

- **Headline numbers.** Responses, **response rate** (how many of the players your audience
  settings let in *today* have answered), **completion** (how many of the players who opened the
  survey finished it), the median time to finish (With my name responses only, since the other
  choices don't keep it), and the split between the three privacy choices.
- **One chart per question**, shaped to its type. **Jump to question** goes straight to one. If the
  charts can't load, the same numbers appear as tables. Each card says how many answered out of how
  many were shown the question ("n = 42 of 60"), which matters for optional and skip-logic
  questions. Percentages are of those who answered.
- **Filters:** kingdom (only kingdoms that actually appear in the responses, with counts; the
  filter is hidden when there's only one), **Privacy choice** (the one the player made), date range, test
  responses, and **Split results by** (below). Press **Apply** to use them. The filters you apply are kept in the page address, so a
  reload keeps them and you can send the link to a co-officer. They still need survey-manager
  access to open it.
- **Responses:** press **Responses** beside Charts for a table with one row per response, in a shuffled order rather than the order people
  answered, so nobody can work out who wrote what from where it sits. Responses that didn't choose
  With my name show the day they were submitted but not the time. Click a row to read that whole
  response as question-and-answer pairs, and step through with Prev/Next.
- **Export → CSV** downloads exactly the rows your filters show, with the same protections.
- **Export → Analysis CSV** and **Export → Codebook** are for statistics tools: the same rows, one coded column per answer (a 0/1 column per multi-select option, one per matrix row, ranking position, pairwise wins), `-99` where skip logic never showed the question and blank where it was skipped; the codebook explains every column code and option value.

### Splitting results into groups

**Split results by** breaks every choice, rating and NPS chart down by group. You can split by a
Multiple choice, Dropdown or Yes / No question in the survey, or by something the ORK already
knows about the people who answered:

| Split | Groups | Who is included |
|---|---|---|
| **Years played** | Under 1 year, 1–2, 3–5, 6–10, Over 10 | With my name, and Kingdom and years played only |
| **Kingdom** | Each kingdom, largest first. The charts draw eight; tick kingdoms in the Kingdom filter to compare particular ones | The same |
| **Knighthood** | All knights together, or each of the five knighthoods. *No knighthood* is always a group beside them | With my name only |
| **An award…** | ORK-wide surveys offer the ladder awards every kingdom gives, such as Order of the Rose or Order of Battle. Kingdom and park surveys offer every award, including your kingdom's own. An order with ranks is split at the ranks you type ("4, 8" gives 0–3, 4–7, 8 or more); anything else is split into *Has it* and *Does not have it*. Knights can be pulled out into their own group or groups | With my name only |

- Awards count as held **on the day the person answered**, so results don't shift as people earn
  more. Awards recorded with no date count as already held. Revoked awards never count.
- A rank is worked out as on the Ladder Award Grid: the higher of the best rank on record and the
  number of that award they hold. For a kingdom's own ladder, the number only counts when no rank
  was ever recorded.
- When each knighthood is its own group, someone with two knighthoods is in both.
- A note above the charts says how many responses fit in no group, and why.
- The generic "Custom Award" and "Custom Title" aren't offered, because each covers thousands of
  unrelated awards. Kingdom awards with a name of their own are.
- Only survey managers can split results. A survey with the privacy question off has only the question splits.

### Crosstabs: a table, and two splits at once

**Crosstabs** at the top of the results page opens one question as a table: its answers down the
side, your groups across the top. It opens on the filters and split you had applied. Only survey
managers can use it.

- **Groups across the top** takes any split from the table above. **Then split each group by** adds a
  second one, such as years played within each rank of an award. Each group keeps an *All* column
  beside its breakdown, and *Everyone* is always first.
- It works for every question except written answers: choices, ratings, NPS, matrix, ranking,
  pairwise, number and date. Ratings, matrix rows and numbers also show averages.
- Show **% of group**, **Count** or **Both**. Percentages are of the people in that column who
  answered the question. A darker cell is a higher percentage.
- The table redraws as you change things. The page address keeps up, so you can send a table to a
  co-officer. **Download CSV** gives you the table on screen, with its filters and notes.
- **Save these groups** keeps your groups under a name, to use on any survey you manage. Saved sets
  are yours alone. Splits by a question aren't saved, because the question belongs to one survey.
- A column marked *Hidden* has fewer than 5 answers, or would let someone work out a group that
  small. In a matrix or ranking, a single row can be hidden the same way when few people filled it in. Two splits make small groups quickly, so expect more of these on small surveys.
- Many groups in both splits can make a table too wide to show (the limit is 120 columns). Use fewer
  groups, or tick only the kingdoms you want to compare.

### Why a number shows "—"

Completion and response rate show **—** when they can't be measured honestly:

- **A kingdom, privacy choice or date filter is applied.** The ORK knows who *opened* a survey,
  but not their kingdom, choice or date, so there's nothing to divide a filtered count by. (Test
  responses and Split results by don't count as filters here.)
- **The survey collected responses before the ORK started counting openings.** Completion would
  come out over 100%.
- **Nobody has opened it yet**, or no one currently fits the audience.

### Why some results say "Too few responses to show"

A chart about three people isn't anonymous: anyone who knows who answered can work out what each
of them said. So the results page won't show a group smaller than **5**:

- If your filters leave **fewer than 5 responses**, every chart says *Too few responses to show*.
  Widen the date range or remove a filter.
- When you **split results by** anything, any group with 1–4 answers gets no bar, is marked "(fewer than 5)",
  and listed under *Too few responses to show* in the note below the chart. (A group nobody
  answered is marked "(no responses)" instead; that isn't hiding anything.) Because the
  question's overall chart sits right beside the groups, a hidden group could be worked out by
  subtracting the visible groups from it. So while the hidden groups add up to fewer than 5
  answers, the page **also hides the smallest remaining group**, and keeps going until they reach 5.
  A single small group therefore always takes at least one other group with it.
- For **Kingdom and years played only** responses, the kingdom and years-played range
  only appear when at least 5 such responses share them. Otherwise they're withheld ("Withheld
  (small group)" in the spreadsheet). Sometimes a larger group is withheld too, so a hidden one
  can't be worked out by elimination.
- Filtering by kingdom leaves out that kingdom's *Kingdom and years played only*
  responses when there are fewer than 5 of them, so the filter can't reveal them either.
- **Split results by** and **Crosstabs** are different: they count those responses in their real
  kingdom and years-played group. Only the size of the whole group matters there.

Filtering by kingdom always leaves out **Anonymous** responses, which carry no kingdom. The
page tells you how many were left out, so the numbers don't look like they've simply gone missing.

---

## Sharing results at court

Press **Summary for sharing** at the top of the results page, then **Print**:

- The page switches to a summary with the **charts only**. The responses table and the
  individual-response view are left off, and written comments are replaced by a count ("12
  written comments"; "3 “Other” answers written in"). Press the button again to go back.
- A caption at the top states the filters in use, the total number of responses, the privacy
  choice split and the date, so a filtered slice can't be passed off as the whole kingdom's view.
- The same *Too few responses to show* protection applies.
- The page address changes to include the summary, so you can send that link to a co-officer and
  it opens straight into the summary view.

Printing without Summary for sharing prints the charts, the written comments and the "Other"
answers, names included. The responses table never prints: it is far too wide for paper, so
the printout carries a note instead and the full table is in **Export → CSV** or **Export → Analysis CSV**.

Keep the responses table, the individual-response view and exported spreadsheets off shared
screens and out of group chats. They can carry players' names beside their answers, and
players were told only the officers of every level that manages the survey and ORK
administrators would see them. If you want
to quote a written comment, read it first and make sure nothing in it identifies the writer.

---

## Clearing results

Survey managers see a **Clear Results** button at the top of the results page. Officers who can
only see shared results don't get it. It permanently deletes **every** response, test and real,
along with their answers, the record of who has completed the survey, who has started it, and
any answers still in progress. Everyone can then take the survey again.

- A confirmation window says how many responses will be deleted. The **Clear results** button
  stays greyed out for a 5-second countdown before you can press it.
- This can't be undone. Export the spreadsheet first if you might need the answers later.
- **Bonus credits already given stay in place.** A player who retakes the survey doesn't earn a
  second credit.
- The questions stay locked if the survey has been opened before, and the survey keeps its open
  or closed status.
- The clear is recorded in the activity log with the number of responses deleted.

---

## What the ORK records about managing a survey

Each survey keeps an **activity log** of who did what: creating, editing (grouped, not one entry
per keystroke), opening and closing, cloning, deleting, changing the preview link, clearing results, viewing the responses table, and exporting
the spreadsheet, along with the filters used. The responses table loads when you press
**Responses**, so that is when a view is recorded; looking only at the charts is not.
Viewing only Anonymous responses isn't logged either, because that view carries no names.
The log is kept even if the survey is deleted. There's no screen for it yet; an ORK administrator
can read it for you.
