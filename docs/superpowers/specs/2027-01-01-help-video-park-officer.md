# Help video: So You've Become a Park Officer

**Status:** recorded. **Length:** 8:42. **Sound:** voiceover (Kokoro's "Heart"), with captions
that also work on mute.
**Made with:** `tools/help-videos/` (see its README to record it again).

First of a series of help videos, one per role.

## Who it is for and what it must do

Someone who has just been seated as a park's Monarch, Regent or Prime Minister and has never
used the officer side of the ORK. By the end they know what they can do for their park, where
each tool is, and the mistakes that are hard to undo. It is an overview: the in-app
documentation has the detail, and the last chapter shows how to open it.

## What a new park officer should know how to do

| # | Chapter | What they should take away |
| --- | --- | --- |
| 1 | Check your access | Where the officer tools are, which offices carry them, and what to do when they are missing. |
| 2 | Add a new player | Let new players sign themselves up with the QR code. Search for anyone who has played before. Fill in the form for someone only as a last resort. |
| 3 | Take attendance | Check the date, use the recent list first, search for everyone else, and use a QR code for a crowd. |
| 4 | Record an award | Record one award with the right rank, giver and note. |
| 5 | Plan and run a court | Turn recommendations into an order of court, grant live, then complete it. Nothing is recorded until then, and it is final. |
| 6 | Ask with a survey | Write a question, open the survey, share it. |
| 7 | Keep your page current | Keep the address, schedule and officers right, and read the reports monthly. |
| 8 | Get help any time | The book button opens the matching article. |

Left out on purpose, because they come up rarely or belong in their own video: merging and
moving players, suspensions, bonus credits, events, scrolls in bulk, roles and permissions,
Smart Grid court planning, and survey settings such as audience and privacy.

## How clicks are shown

Every step highlights one thing, the same way each time:

- **Spotlight.** The rest of the screen dims.
- **Halo.** A pulsing orange ring goes around the target.
- **Arrow.** An orange arrow bounces beside it, on whichever side covers the least.
- **Pointer and ripple.** On a click, a large pointer travels to the target, presses, and a ring spreads out.
- **Zoom.** The picture moves in on the open dialog or on small buttons.
- **Caption.** One short instruction below the screen, never over it. The words to look for are in gold and match the button.

Large areas such as a whole table get the spotlight and halo but no arrow.

## Voice

Warm and friendly, like an experienced officer showing a new one around. The model cannot be
told to sound that way, so the writing does it: contractions, short sentences, encouragement,
and reassurance before anything that looks hard. The pace is slightly slower than normal. The
spoken line may be chattier than the caption but never gives a different instruction. Each step
lasts as long as its line, and the click lands just after the voice finishes.

## Demo data

Everything on screen is invented: the Kingdom of the Silver Reach, its park Willowmere, and its
players. No real player may appear. `seed-demo-park.php` builds it on a local dev site only.

## Script and storyboard

**Point** shows something without clicking it. Steps are in screen order.

### Opening (0:00)

Title card: "So You’ve Become a Park Officer", "What you can do for your park in the ORK". Then a list of the eight chapters.

Spoken: "So, you’ve become a park officer. Congratulations! And thank you for stepping up. Let’s take a look at what you can do for your park in the ORK. We’ll check your access, add a new player, and take attendance. Then we’ll record an award, run a court, send a survey, and keep your park’s page up to date. And don’t worry about remembering it all. At the end, I’ll show you where to find help, any time."

### 1. Check your access (0:25)

Card: "Find your park and your officer tools". Screens: Player profile, then park page.

Spoken: "Let’s start by checking your access."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 0:27 | Click | Log in, then click your **park’s name** under your persona. | First, let’s find your park. Log in, then click your park’s name, right under your persona. |
| 0:34 | Point | This is your park’s page. These are your **officer buttons**. Regular players don’t see them. | Here’s your park’s page. See these buttons? They’re your officer tools, and regular players don’t see them. |
| 0:40 | Point | They come with your seat as **Monarch**, **Regent** or **Prime Minister**. Champion and GMR seats don’t include them. | They come with your seat as Monarch, Regent, or Prime Minister. Champion and GMR seats don’t include them. |
| 0:48 | Point | No buttons? Ask a current park officer to seat you with this **pencil**. A Kingdom officer can do it too. | If you don’t have them yet, don’t worry. Just ask a current park officer to seat you with this pencil. A Kingdom officer can do it, too. |

### 2. Add a new player (0:57)

Card: "Let them sign themselves up". Screens: Players tab, Create Player and Self Registration dialogs, the sign-up form on a phone, Enter Attendance dialog.

Spoken: "Next, adding a new player. The best way is to let them sign themselves up."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 1:02 | Click | Someone brand new today? They can sign themselves up. Open the **Players** tab. | Got someone brand new today? Wonderful! They can sign themselves up, and you just open the door. Start on the Players tab. |
| 1:10 | Click | Click **Create Player**. |  |
| 1:13 | Click | Don’t fill this in for them. Click **Self Registration**. | Now, you don’t need to fill this in for them. Instead, click Self Registration, down here at the bottom. |
| 1:20 | Point | Have them scan this **QR code** with their own phone. | Here’s their QR code. Have them scan it with their own phone, right there with you. |
| 1:26 | Point | Each code signs up **one player** and lasts **15 minutes**. Get a fresh one for the next person. | Each code signs up one player, and lasts fifteen minutes. So for the next person, just open a fresh one. |
| 1:33 | Point | This is what the player sees: a short form that takes about a minute. | And this is what your new player sees. It’s a short, friendly form, and it only takes about a minute. |
| 1:40 | Type | They enter a **persona**. No persona yet? Their first name is fine. | They enter their persona. And if they haven’t picked one yet, that’s okay! Their first name is just fine. |
| 1:47 | Point | They choose their own **username** and **password**, so you never handle either one. | They choose their own username and password, so you never have to handle either one. |
| 1:52 | Click | Then they tap **Create Account & Join**. | Then they tap Create Account and Join. |
| 1:55 | Point | Done! They’re logged in, on your park’s roster, and have their first credit. | And that’s it! They’re logged in, they’re on your park’s roster, and they already have their first credit. |
| 2:02 | Click | Have they **played before**, even years ago? Then search for them instead. Click **Enter Attendance**. | What if they’ve played before, even years ago? Welcome back! They may already have a record, so let’s look for it. Click Enter Attendance. |
| 2:10 | Click | Click **Global** to search every park, not just yours. | Click Global, to search every park, not just yours. |
| 2:15 | Type | Type their **persona**. | Then type their persona. |
| 2:17 | Point | There they are. Use this record. A second one would split their credits and awards. | There they are! So you’re all set. Just use this record, and please don’t make them a second one. That would split their credits and awards. |
| 2:26 | Click | **Last resort:** they’re new, and they can’t use a phone. Click **Create Player**. | Now, once in a while, someone’s new, and they can’t use a phone. As a last resort, click Create Player. |
| 2:33 | Point | Now you fill it in for them. Only **persona** and **username** are required. | This time, you fill it in for them. All you really need is a persona and a username. |
| 2:39 | Point | Click **Create Player** to save. This way doesn’t give a credit, so add them to attendance too. | Then click Create Player to save. This way doesn’t give them a credit, so remember to add them to attendance, too. |

### 3. Take attendance (2:46)

Card: "Every park day, for every player". Screens: Enter Attendance dialog: Search, Recent Park Attendees and Sign-in Link tabs.

Spoken: "Now, let’s take attendance."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 2:49 | Click | Attendance earns players their class credits. Click **Enter Attendance**. | Attendance is how your players earn their class credits, so it really matters to them. Click Enter Attendance. |
| 2:56 | Click | Always **check the date** first. Entering it on a later day? Click the date to change it. | Always check the date first. If you’re catching up on a later day, just click the date to change it. |
| 3:02 | Click | Pick the day your park met. | Then pick the day your park met. |
| 3:05 | Click | Start with your regulars. Click **Recent Park Attendees**. |  |
| 3:10 | Click | Each row remembers the class they played last. Click **+** for everyone who came. | This is a real time saver. Each row remembers the class they played last, so just click the plus button for everyone who came. |
| 3:19 | Click | Keep going down the list. Each player is saved as you click. | Keep going, right down the list. Each player is saved as you click. |
| 3:24 | Click | For anyone not on that list, click **Search**. | For anyone who’s not on that list, click Search. |
| 3:27 | Type | Type at least two letters of their persona. |  |
| 3:30 | Click | Click their name in the list. | Click their name when it comes up. |
| 3:33 | Click | Choose the **class** they played. |  |
| 3:36 | Click | Click **Add**. | And click Add. |
| 3:39 | Point | Everyone you’ve entered is listed here. The **pencil** fixes an entry, and the **X** removes it right away. | Everyone you’ve entered shows up here. Made a mistake? No problem. The pencil fixes an entry, and the X removes it right away. |
| 3:48 | Click | Big turnout? Let players sign themselves in. Click **Sign-in Link**. | Big turnout today? Let your players sign themselves in! Click Sign in Link. |
| 3:53 | Click | For an in-person park day, turn **Online?** off. On this tab it starts switched on. | For an in-person park day, turn Online off. On this tab, it starts switched on. |
| 3:59 | Click | Click **Generate**. | Then click Generate. |
| 4:02 | Click | Then click **QR** to show the code. | And click QR, to show the code. |
| 4:05 | Point | Players scan it, log in, and pick their class. They show up in your attendance list. | Your players scan it, log in, and pick their class. They’ll show up right in your attendance list. |

### 4. Record an award (4:11)

Card: "One award, saved right away". Screens: Add Award dialog.

Spoken: "Next up, recording an award."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 4:14 | Click | Giving out a single award? Click **Enter Awards**. | This is one of the best parts of the job. To give out a single award, click Enter Awards. |
| 4:21 | Type | Type the player’s persona. |  |
| 4:23 | Click | Click their name. | And click their name. |
| 4:26 | Click | Open the **Award** list. | Next, open the Award list. |
| 4:29 | Type | This is your Kingdom’s list. Type part of the name to find an award. | These are your Kingdom’s awards. Type part of the name to find the one you want. |
| 4:34 | Click | Click the award. | Then click the award. |
| 4:37 | Point | Ranks they already hold are **green**. The next one is chosen for you. | The ranks they already hold are green, and the next one is chosen for you. Nice and easy. |
| 4:43 | Click | **Given By** is whoever gave the award. Click an officer, or search for someone else. |  |
| 4:49 | Type | Add a **note** saying what it was for. It shows on their profile. | Add a note, saying what it was for. It shows on their profile, and they’ll treasure it. |
| 4:55 | Click | Click **Add + New Player** to save it and start another. | Click Add, New Player, to save it and start another. |
| 4:58 | Point | Saved. It’s on Wren’s record now. | Saved! It’s on Wren’s record now. |

### 5. Plan and run a court (5:01)

Card: "Many awards, recorded together". Screens: Recommendations tab, Admin Tasks tab, Court Planner page.

Spoken: "Now for the fun part. Planning and running a court!"

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 5:05 | Click | Your players recommend each other for awards. Open **Recommendations** to read them. | Your players can recommend each other for awards. Open Recommendations to read what they’ve said. |
| 5:12 | Point | Each one says who, which award, and why. A **court** is where you hand them out. | Each one tells you who, which award, and why. And court is where you get to hand them out. |
| 5:18 | Click | To plan one, open the **Admin Tasks** tab. |  |
| 5:21 | Click | Click **Court Planner** to open it. | Click Court Planner, to open it up. |
| 5:25 | Click | Click **Plan a Court**. | Then click Plan a Court. |
| 5:29 | Type | Give the court a name. | Give your court a name. |
| 5:31 | Click | Set the date. |  |
| 5:34 | Click | Pick the day of your court. |  |
| 5:37 | Click | Click **Create Court**. | And click Create Court. |
| 5:40 | Click | Your court opens as a **Draft**. Click **Add from Recs** to fill it. | Your court opens as a draft, so there’s no pressure. Click Add from Recs to fill it. |
| 5:46 | Click | Click each recommendation you want to honor. | Click each recommendation you’d like to honor. |
| 5:50 | Click | Then click **Add**. |  |
| 5:53 | Point | That’s your order of court. Drag the rows to rearrange them. | And there’s your order of court! You can drag the rows to rearrange them. |
| 5:57 | Point | **Print Court Docs** gives your herald something to read from. |  |
| 6:01 | Click | When the list is final, click **Publish**. | When you’re happy with the list, click Publish. |
| 6:05 | Click | Choose **Run at Court** to record awards live, from a phone or laptop. | Choose Run at Court, to record the awards live, from a phone or a laptop. |
| 6:10 | Click | As the herald calls each award, click **Grant**. Click **Skip** if the player isn’t there. | As your herald calls each award, click Grant. If the player isn’t there, click Skip. |
| 6:16 | Click | Check the details, then click **Grant** again. Do this for each award. | Check the details, then click Grant again. Do that for each award. |
| 6:22 | Click | All done? **Nothing is on anyone’s record yet.** Click **Complete Court** to record it all. | All done? Here’s the important part. Nothing is on anyone’s record yet! Click Complete Court, to record it all. |
| 6:29 | Click | Click **Finalize & Complete**. This can’t be undone, so check your list first. | This can’t be undone, so take a moment to check your list. Then click Finalize and Complete. |
| 6:36 | Point | The court is **Complete**, and every award is on its player’s record. | Your court is complete, and every award is on its player’s record. Well done! |

### 6. Ask with a survey (6:41)

Card: "Find out what your players think". Screens: Surveys page, survey editor.

Spoken: "Next, asking your players with a survey."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 6:45 | Click | In **Admin Tasks**, click **Manage Surveys**. | Want to know what your players think? Just ask them! In Admin Tasks, click Manage Surveys. |
| 6:51 | Click | Click **New Survey**. |  |
| 6:54 | Type | Give it a title. |  |
| 6:57 | Click | Click **Create**. It starts as a **Draft** that players can’t see. | And click Create. It starts as a draft that players can’t see, so take your time. |
| 7:03 | Click | Click **Add Element** to add a question. | Click Add Element, to add a question. |
| 7:06 | Type | Type your question. |  |
| 7:09 | Type | Then fill in the answers. Everything saves as you go. |  |
| 7:13 | Click | Ready? Click **Open survey**. |  |
| 7:16 | Click | Confirm. Once it’s open you can’t add or remove questions. | Once it’s open, you can’t add or remove questions. So if everything looks good, go ahead and confirm. |
| 7:23 | Point | It now appears for your players by itself. **Copy link** lets you share it in chat as well. | Your players will see it on their own now. And Copy link lets you share it in chat, too. |

### 7. Keep your page current (7:29)

Card: "So new players can find you". Screens: Park Administration dialog, About and Reports tabs.

Spoken: "Almost there! Let’s keep your page current."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 7:32 | Click | New meeting spot? Click **Admin**. | Your park’s page is how new players find you, so let’s keep it fresh. If you’ve got a new meeting spot, click Admin. |
| 7:40 | Point | Update your address, map link, description and directions, then click **Save Details**. | Update your address, map link, description, and directions. Then click Save Details. |
| 7:46 | Point | **Add Park Day** puts your regular meetings on the schedule. |  |
| 7:50 | Point | After an election, seat the new officers with this **pencil**. Don’t vacate your own seat until the new officer is in. | After an election, seat the new officers with this pencil. And don’t vacate your own seat until the new officer is in. |
| 7:58 | Click | And the **Reports** tab shows who’s active, who’s waivered, and how attendance is going. | And the Reports tab shows you who’s active, who’s waivered, and how attendance is going. |
| 8:04 | Point | Look through these once a month to catch mistakes early. | Take a look through these once a month. It’s a great way to catch mistakes early. |

### 8. Get help any time (8:09)

Card: "The instructions are built in". Screens: Admin Tasks tab, ORK Documentation.

Spoken: "One last thing. Getting help, any time you need it."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 8:13 | Click | See a small **book button**? Click it for help with that part of the page. | And if you ever get stuck, look for this little book button. Click it, for help with that part of the page. |
| 8:20 | Point | It opens the matching article in the **ORK Documentation**. | It opens the matching article in the ORK Documentation. So you’re never on your own. |

### Closing (8:25)

Card: "You’re ready", "Thank you for serving your park."

- Let new players sign themselves up
- Search for anyone who has played before
- Check the date before you take attendance
- Check the list before you complete a court
- Click the book button when you’re stuck

Spoken: "And you’re ready! Let new players sign themselves up. Search for anyone who’s played before. Check the date before you take attendance, and the list before you complete a court. And click the book button whenever you’re stuck. Thank you for serving your park. Have a great time out there!"
