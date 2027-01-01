# Help video: So You've Become a Park Officer

**Status:** recorded. **Length:** 9:24. **Sound:** voiceover (Kokoro's "Heart"), with captions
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
| 3 | Mark their waiver | A player who signed up alone shows Needs Waiver. Once the signed form is in hand, set Waivered on their profile. |
| 4 | Take attendance | Check the date, use the recent list first, search for everyone else, and use a QR code for a crowd. |
| 5 | Record an award | Record one award with the right rank, giver and note. |
| 6 | Plan and run a court | Turn recommendations into an order of court, grant live, then complete it. Nothing is recorded until then, and it is final. |
| 7 | Ask with a survey | Write a question, open the survey, share it. |
| 8 | Keep your page current | Keep the address, schedule and officers right, and read the reports monthly. |
| 9 | Get help any time | The book button opens the matching article. |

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

## Branding

The ORK logo sits in the shield on the opening and closing cards. The ORK phoenix is the corner
mark on every screen, at the right of the caption band so that it never covers the page. Both
come from `assets/images/`.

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

Title card: "So You’ve Become a Park Officer", "What you can do for your park in the ORK". Then a list of the nine chapters.

Spoken: "So, you’ve become a park officer. Congratulations! And thank you for stepping up. Let’s take a look at what you can do for your park in the ORK. We’ll check your access, add a new player, mark their waiver, and take attendance. Then we’ll record an award, run a court, send a survey, and keep your park’s page up to date. And don’t worry about remembering it all. At the end, I’ll show you where to find help, any time."

### 1. Check your access (0:26)

Card: "Find your park and your officer tools". Screens: Player profile, then park page.

Spoken: "Let’s start by checking your access."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 0:28 | Click | Log in, then click your **park’s name** under your persona. | First, let’s find your park. Log in, then click your park’s name, right under your persona. |
| 0:35 | Point | This is your park’s page. These are your **officer buttons**. Regular players don’t see them. | Here’s your park’s page. See these buttons? They’re your officer tools, and regular players don’t see them. |
| 0:41 | Point | They come with your seat as **Monarch**, **Regent** or **Prime Minister**. Champion and GMR seats don’t include them. | They come with your seat as Monarch, Regent, or Prime Minister. Champion and GMR seats don’t include them. |
| 0:49 | Point | No buttons? Ask a current park officer to seat you with this **pencil**. A Kingdom officer can do it too. | If you don’t have them yet, don’t worry. Just ask a current park officer to seat you with this pencil. A Kingdom officer can do it, too. |

### 2. Add a new player (0:58)

Card: "Let them sign themselves up". Screens: Players tab, Create Player and Self Registration dialogs, the sign-up form on a phone, Enter Attendance dialog.

Spoken: "Next, adding a new player. The best way is to let them sign themselves up."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 1:03 | Click | Someone brand new today? They can sign themselves up. Open the **Players** tab. | Got someone brand new today? Wonderful! They can sign themselves up, and you just open the door. Start on the Players tab. |
| 1:11 | Click | Click **Create Player**. |  |
| 1:14 | Click | Don’t fill this in for them. Click **Self Registration**. | Now, you don’t need to fill this in for them. Instead, click Self Registration, down here at the bottom. |
| 1:21 | Point | Have them scan this **QR code** with their own phone. | Here’s their QR code. Have them scan it with their own phone, right there with you. |
| 1:27 | Point | Each code signs up **one player** and lasts **15 minutes**. Get a fresh one for the next person. | Each code signs up one player, and lasts fifteen minutes. So for the next person, just open a fresh one. |
| 1:34 | Point | This is what the player sees: a short form that takes about a minute. | And this is what your new player sees. It’s a short, friendly form, and it only takes about a minute. |
| 1:41 | Type | They enter a **persona**. No persona yet? Their first name is fine. | They enter their persona. And if they haven’t picked one yet, that’s okay! Their first name is just fine. |
| 1:48 | Point | They choose their own **username** and **password**, so you never handle either one. | They choose their own username and password, so you never have to handle either one. |
| 1:53 | Click | Then they tap **Create Account & Join**. | Then they tap Create Account and Join. |
| 1:56 | Point | Done! They’re logged in, on your park’s roster, and have their first credit. | And that’s it! They’re logged in, they’re on your park’s roster, and they already have their first credit. |
| 2:03 | Click | Have they **played before**, even years ago? Then search for them instead. Click **Enter Attendance**. | What if they’ve played before, even years ago? Welcome back! They may already have a record, so let’s look for it. Click Enter Attendance. |
| 2:11 | Click | Click **Global** to search every park, not just yours. | Click Global, to search every park, not just yours. |
| 2:16 | Type | Type their **persona**. | Then type their persona. |
| 2:18 | Point | There they are. Use this record. A second one would split their credits and awards. | There they are! So you’re all set. Just use this record, and please don’t make them a second one. That would split their credits and awards. |
| 2:27 | Click | **Last resort:** they’re new, and they can’t use a phone. Click **Create Player**. | Now, once in a while, someone’s new, and they can’t use a phone. As a last resort, click Create Player. |
| 2:34 | Point | Now you fill it in for them. Only **persona** and **username** are required. | This time, you fill it in for them. All you really need is a persona and a username. |
| 2:40 | Point | Click **Create Player** to save. This way doesn’t give a credit, so add them to attendance too. | Then click Create Player to save. This way doesn’t give them a credit, so remember to add them to attendance, too. |

### 3. Mark their waiver (2:47)

Card: "Once their signed form is in your hands". Screens: Players tab, the new player's profile, Update Account dialog.

Spoken: "Next, let’s mark their waiver."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 2:50 | Click | Players who sign themselves up still need a **waiver**. Open the **Players** tab. | When someone signs themselves up, they still need a waiver. So have them sign your park’s form, and once it’s in your hands, open the Players tab. |
| 2:59 | Click | Click the player to open their profile. | Then click your new player, to open their profile. |
| 3:03 | Point | This badge says **Needs Waiver**. Let’s fix that. | See this yellow badge? It says Needs Waiver. Let’s take care of that. |
| 3:08 | Click | Click the **pencil** beside Player Details. | Click the pencil, beside Player Details. |
| 3:11 | Click | Under **Administrative**, set Waiver to **Waivered**. | Scroll down to Administrative. And under Waiver, choose Waivered. |
| 3:16 | Click | Click **Save Changes**. | Then click Save Changes. |
| 3:19 | Point | Now it says **Waivered**. Keep the signed form the way your Kingdom asks. | And now it says Waivered. Just keep the signed form the way your Kingdom asks you to, and you’re done! |

### 4. Take attendance (3:26)

Card: "Every park day, for every player". Screens: Enter Attendance dialog: Search, Recent Park Attendees and Sign-in Link tabs.

Spoken: "Now, let’s take attendance."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 3:28 | Click | Attendance earns players their class credits. Click **Enter Attendance**. | Attendance is how your players earn their class credits, so it really matters to them. Click Enter Attendance. |
| 3:35 | Click | Always **check the date** first. Entering it on a later day? Click the date to change it. | Always check the date first. If you’re catching up on a later day, just click the date to change it. |
| 3:42 | Click | Pick the day your park met. | Then pick the day your park met. |
| 3:45 | Click | Start with your regulars. Click **Recent Park Attendees**. |  |
| 3:49 | Click | Each row remembers the class they played last. Click **+** for everyone who came. | This is a real time saver. Each row remembers the class they played last, so just click the plus button for everyone who came. |
| 3:58 | Click | Keep going down the list. Each player is saved as you click. | Keep going, right down the list. Each player is saved as you click. |
| 4:03 | Click | For anyone not on that list, click **Search**. | For anyone who’s not on that list, click Search. |
| 4:07 | Type | Type at least two letters of their persona. |  |
| 4:10 | Click | Click their name in the list. | Click their name when it comes up. |
| 4:13 | Click | Choose the **class** they played. |  |
| 4:16 | Click | Click **Add**. | And click Add. |
| 4:19 | Point | Everyone you’ve entered is listed here. The **pencil** fixes an entry, and the **X** removes it right away. | Everyone you’ve entered shows up here. Made a mistake? No problem. The pencil fixes an entry, and the X removes it right away. |
| 4:27 | Click | Big turnout? Let players sign themselves in. Click **Sign-in Link**. | Big turnout today? Let your players sign themselves in! Click Sign in Link. |
| 4:33 | Click | For an in-person park day, turn **Online?** off. On this tab it starts switched on. | For an in-person park day, turn Online off. On this tab, it starts switched on. |
| 4:39 | Click | Click **Generate**. | Then click Generate. |
| 4:42 | Click | Then click **QR** to show the code. | And click QR, to show the code. |
| 4:45 | Point | Players scan it, log in, and pick their class. They show up in your attendance list. | Your players scan it, log in, and pick their class. They’ll show up right in your attendance list. |

### 5. Record an award (4:51)

Card: "One award, saved right away". Screens: Add Award dialog.

Spoken: "Next up, recording an award."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 4:54 | Click | Giving out a single award? Click **Enter Awards**. | This is one of the best parts of the job. To give out a single award, click Enter Awards. |
| 5:00 | Type | Type the player’s persona. |  |
| 5:03 | Click | Click their name. | And click their name. |
| 5:06 | Click | Open the **Award** list. | Next, open the Award list. |
| 5:09 | Type | This is your Kingdom’s list. Type part of the name to find an award. | These are your Kingdom’s awards. Type part of the name to find the one you want. |
| 5:14 | Click | Click the award. | Then click the award. |
| 5:17 | Point | Ranks they already hold are **green**. The next one is chosen for you. | The ranks they already hold are green, and the next one is chosen for you. Nice and easy. |
| 5:23 | Click | **Given By** is whoever gave the award. Click an officer, or search for someone else. |  |
| 5:29 | Type | Add a **note** saying what it was for. It shows on their profile. | Add a note, saying what it was for. It shows on their profile, and they’ll treasure it. |
| 5:34 | Click | Click **Add + New Player** to save it and start another. | Click Add, New Player, to save it and start another. |
| 5:38 | Point | Saved. It’s on Wren’s record now. | Saved! It’s on Wren’s record now. |

### 6. Plan and run a court (5:41)

Card: "Many awards, recorded together". Screens: Recommendations tab, Admin Tasks tab, Court Planner page.

Spoken: "Now for the fun part. Planning and running a court!"

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 5:45 | Click | Your players recommend each other for awards. Open **Recommendations** to read them. | Your players can recommend each other for awards. Open Recommendations to read what they’ve said. |
| 5:52 | Point | Each one says who, which award, and why. A **court** is where you hand them out. | Each one tells you who, which award, and why. And court is where you get to hand them out. |
| 5:57 | Click | To plan one, open the **Admin Tasks** tab. |  |
| 6:01 | Click | Click **Court Planner** to open it. | Click Court Planner, to open it up. |
| 6:05 | Click | Click **Plan a Court**. | Then click Plan a Court. |
| 6:08 | Type | Give the court a name. | Give your court a name. |
| 6:11 | Click | Set the date. |  |
| 6:14 | Click | Pick the day of your court. |  |
| 6:17 | Click | Click **Create Court**. | And click Create Court. |
| 6:20 | Click | Your court opens as a **Draft**. Click **Add from Recs** to fill it. | Your court opens as a draft, so there’s no pressure. Click Add from Recs to fill it. |
| 6:26 | Click | Click each recommendation you want to honor. | Click each recommendation you’d like to honor. |
| 6:29 | Click | Then click **Add**. |  |
| 6:32 | Point | That’s your order of court. Drag the rows to rearrange them. | And there’s your order of court! You can drag the rows to rearrange them. |
| 6:37 | Point | **Print Court Docs** gives your herald something to read from. |  |
| 6:41 | Click | When the list is final, click **Publish**. | When you’re happy with the list, click Publish. |
| 6:44 | Click | Choose **Run at Court** to record awards live, from a phone or laptop. | Choose Run at Court, to record the awards live, from a phone or a laptop. |
| 6:50 | Click | As the herald calls each award, click **Grant**. Click **Skip** if the player isn’t there. | As your herald calls each award, click Grant. If the player isn’t there, click Skip. |
| 6:56 | Click | Check the details, then click **Grant** again. Do this for each award. | Check the details, then click Grant again. Do that for each award. |
| 7:01 | Click | All done? **Nothing is on anyone’s record yet.** Click **Complete Court** to record it all. | All done? Here’s the important part. Nothing is on anyone’s record yet! Click Complete Court, to record it all. |
| 7:09 | Click | Click **Finalize & Complete**. This can’t be undone, so check your list first. | This can’t be undone, so take a moment to check your list. Then click Finalize and Complete. |
| 7:16 | Point | The court is **Complete**, and every award is on its player’s record. | Your court is complete, and every award is on its player’s record. Well done! |

### 7. Ask with a survey (7:21)

Card: "Find out what your players think". Screens: Surveys page, survey editor.

Spoken: "Next, asking your players with a survey."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 7:24 | Click | In **Admin Tasks**, click **Manage Surveys**. | Want to know what your players think? Just ask them! In Admin Tasks, click Manage Surveys. |
| 7:31 | Click | Click **New Survey**. |  |
| 7:34 | Type | Give it a title. |  |
| 7:36 | Click | Click **Create**. It starts as a **Draft** that players can’t see. | And click Create. It starts as a draft that players can’t see, so take your time. |
| 7:42 | Click | Click **Add Element** to add a question. | Click Add Element, to add a question. |
| 7:45 | Type | Type your question. |  |
| 7:48 | Type | Then fill in the answers. Everything saves as you go. |  |
| 7:52 | Click | Ready? Click **Open survey**. |  |
| 7:55 | Click | Confirm. Once it’s open you can’t add or remove questions. | Once it’s open, you can’t add or remove questions. So if everything looks good, go ahead and confirm. |
| 8:03 | Point | It now appears for your players by itself. **Copy link** lets you share it in chat as well. | Your players will see it on their own now. And Copy link lets you share it in chat, too. |

### 8. Keep your page current (8:08)

Card: "So new players can find you". Screens: Park Administration dialog, About and Reports tabs.

Spoken: "Almost there! Let’s keep your page current."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 8:12 | Click | New meeting spot? Click **Admin**. | Your park’s page is how new players find you, so let’s keep it fresh. If you’ve got a new meeting spot, click Admin. |
| 8:19 | Point | Update your address, map link, description and directions, then click **Save Details**. | Update your address, map link, description, and directions. Then click Save Details. |
| 8:25 | Point | **Add Park Day** puts your regular meetings on the schedule. |  |
| 8:29 | Point | After an election, seat the new officers with this **pencil**. Don’t vacate your own seat until the new officer is in. | After an election, seat the new officers with this pencil. And don’t vacate your own seat until the new officer is in. |
| 8:37 | Click | And the **Reports** tab shows who’s active, who’s waivered, and how attendance is going. | And the Reports tab shows you who’s active, who’s waivered, and how attendance is going. |
| 8:43 | Point | Look through these once a month to catch mistakes early. | Take a look through these once a month. It’s a great way to catch mistakes early. |

### 9. Get help any time (8:49)

Card: "The instructions are built in". Screens: Admin Tasks tab, ORK Documentation.

Spoken: "One last thing. Getting help, any time you need it."

| Time | Action | Caption | Spoken, if different |
| --- | --- | --- | --- |
| 8:52 | Click | See a small **book button**? Click it for help with that part of the page. | And if you ever get stuck, look for this little book button. Click it, for help with that part of the page. |
| 8:59 | Point | It opens the matching article in the **ORK Documentation**. | It opens the matching article in the ORK Documentation. So you’re never on your own. |

### Closing (9:05)

Card: "You’re ready", "Thank you for serving your park."

- Let new players sign themselves up
- Search for anyone who has played before
- Mark their waiver once it’s signed
- Check the date before you take attendance
- Check the list before you complete a court
- Click the book button when you’re stuck

Spoken: "And you’re ready! Let new players sign themselves up. Search for anyone who’s played before. Mark their waiver once it’s signed. Check the date before you take attendance, and the list before you complete a court. And click the book button whenever you’re stuck. Thank you for serving your park. Have a great time out there!"
