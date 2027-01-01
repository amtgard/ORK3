# Help video: So You've Become a Park Officer

**Status:** recorded. **Length:** 7:53. **Sound:** none; captions carry it.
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
| 2 | Add a new player | Search all of Amtgard before creating anyone, then create the record. |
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

## Demo data

Everything on screen is invented: the Kingdom of the Silver Reach, its park Willowmere, and its
players. No real player may appear. `seed-demo-park.php` builds it on a local dev site only.

## Script and storyboard

**Point** shows something without clicking it. Steps are in screen order.

### Opening (0:00)

Title card: "So You’ve Become a Park Officer", "What you can do for your park in the ORK". Then a list of the eight chapters.

### 1. Check your access (0:11)

Card: "Find your park and your officer tools". Screens: Player profile, then park page.

| Time | Action | Caption |
| --- | --- | --- |
| 0:14 | Click | Log in, then click your **park’s name** under your persona. |
| 0:19 | Point | This is your park’s page. These are your **officer buttons**. Regular players don’t see them. |
| 0:26 | Point | They come with your seat as **Monarch**, **Regent** or **Prime Minister**. Champion and GMR seats don’t include them. |
| 0:33 | Point | No buttons? Ask a current park officer to seat you with this **pencil**. A Kingdom officer can do it too. |

### 2. Add a new player (0:42)

Card: "Search first, then create". Screens: Park page, Enter Attendance dialog, Players tab, Create Player dialog.

| Time | Action | Caption |
| --- | --- | --- |
| 0:44 | Click | Someone new today? First, check that they aren’t already in the ORK. Click **Enter Attendance**. |
| 0:51 | Click | Click **Global** to search every park, not just yours. |
| 0:56 | Type | Type their persona. They may have played at another park, or years ago. |
| 1:02 | Point | Nobody comes up, so this player needs a record. A duplicate would split their credits and awards. |
| 1:09 | Click | Click **Done** to close the window. |
| 1:13 | Click | Open the **Players** tab. |
| 1:17 | Click | Click **Create Player**. |
| 1:20 | Type | Enter their **persona**, the name they use in the game. |
| 1:25 | Type | Give them a **username** of at least 4 characters. They will log in with it. |
| 1:32 | Point | Everything else is optional. If you hold their signed waiver, mark them **Waivered**. |
| 1:37 | Point | Do they have their phone with them? **Self Registration** shows a code, and they fill this in themselves. |
| 1:45 | Click | Click **Create Player**. Their record is ready. |

### 3. Take attendance (1:49)

Card: "Every park day, for every player". Screens: Enter Attendance dialog: Search, Recent Park Attendees and Sign-in Link tabs.

| Time | Action | Caption |
| --- | --- | --- |
| 1:52 | Click | Attendance earns players their class credits. Click **Enter Attendance**. |
| 1:57 | Click | Always **check the date** first. Entering it on a later day? Click the date to change it. |
| 2:05 | Click | Pick the day your park met. |
| 2:09 | Click | Start with your regulars. Click **Recent Park Attendees**. |
| 2:13 | Click | Each row remembers the class they played last. Click **+** for everyone who came. |
| 2:20 | Click | Keep going down the list. Each player is saved as you click. |
| 2:26 | Click | For anyone not on that list, click **Search**. |
| 2:30 | Type | Type at least two letters of their persona. |
| 2:35 | Click | Click their name in the list. |
| 2:39 | Click | Choose the **class** they played. |
| 2:42 | Click | Click **Add**. |
| 2:46 | Point | Everyone you’ve entered is listed here. The **pencil** fixes an entry, and the **X** removes it right away. |
| 2:53 | Click | Big turnout? Let players sign themselves in. Click **Sign-in Link**. |
| 2:59 | Click | For an in-person park day, turn **Online?** off. On this tab it starts switched on. |
| 3:06 | Click | Click **Generate**. |
| 3:09 | Click | Then click **QR** to show the code. |
| 3:13 | Point | Players scan it, log in, and pick their class. They show up in your attendance list. |

### 4. Record an award (3:20)

Card: "One award, saved right away". Screens: Add Award dialog.

| Time | Action | Caption |
| --- | --- | --- |
| 3:23 | Click | Giving out a single award? Click **Enter Awards**. |
| 3:27 | Type | Type the player’s persona. |
| 3:31 | Click | Click their name. |
| 3:34 | Click | Open the **Award** list. |
| 3:37 | Type | This is your Kingdom’s list. Type part of the name to find an award. |
| 3:44 | Click | Click the award. |
| 3:47 | Point | Ranks they already hold are **green**. The next one is chosen for you. |
| 3:53 | Click | **Given By** is whoever gave the award. Click an officer, or search for someone else. |
| 4:00 | Type | Add a **note** saying what it was for. It shows on their profile. |
| 4:06 | Click | Click **Add + New Player** to save it and start another. |
| 4:12 | Point | Saved. It’s on Wren’s record now. |

### 5. Plan and run a court (4:15)

Card: "Many awards, recorded together". Screens: Recommendations tab, Admin Tasks tab, Court Planner page.

| Time | Action | Caption |
| --- | --- | --- |
| 4:18 | Click | Your players recommend each other for awards. Open **Recommendations** to read them. |
| 4:24 | Point | Each one says who, which award, and why. A **court** is where you hand them out. |
| 4:31 | Click | To plan one, open the **Admin Tasks** tab. |
| 4:37 | Click | Click **Court Planner** to open it. |
| 4:41 | Click | Click **Plan a Court**. |
| 4:45 | Type | Give the court a name. |
| 4:49 | Click | Set the date. |
| 4:52 | Click | Pick the day of your court. |
| 4:56 | Click | Click **Create Court**. |
| 5:00 | Click | Your court opens as a **Draft**. Click **Add from Recs** to fill it. |
| 5:06 | Click | Click each recommendation you want to honor. |
| 5:10 | Click | Then click **Add**. |
| 5:14 | Point | That’s your order of court. Drag the rows to rearrange them. |
| 5:19 | Point | **Print Court Docs** gives your herald something to read from. |
| 5:24 | Click | When the list is final, click **Publish**. |
| 5:29 | Click | Choose **Run at Court** to record awards live, from a phone or laptop. |
| 5:36 | Click | As the herald calls each award, click **Grant**. Click **Skip** if the player isn’t there. |
| 5:43 | Click | Check the details, then click **Grant** again. Do this for each award. |
| 5:49 | Click | All done? **Nothing is on anyone’s record yet.** Click **Complete Court** to record it all. |
| 5:56 | Click | Click **Finalize & Complete**. This can’t be undone, so check your list first. |
| 6:03 | Point | The court is **Complete**, and every award is on its player’s record. |

### 6. Ask with a survey (6:08)

Card: "Find out what your players think". Screens: Surveys page, survey editor.

| Time | Action | Caption |
| --- | --- | --- |
| 6:11 | Click | In **Admin Tasks**, click **Manage Surveys**. |
| 6:15 | Click | Click **New Survey**. |
| 6:18 | Type | Give it a title. |
| 6:22 | Click | Click **Create**. It starts as a **Draft** that players can’t see. |
| 6:27 | Click | Click **Add Element** to add a question. |
| 6:32 | Type | Type your question. |
| 6:35 | Type | Then fill in the answers. Everything saves as you go. |
| 6:40 | Click | Ready? Click **Open survey**. |
| 6:43 | Click | Confirm. Once it’s open you can’t add or remove questions. |
| 6:49 | Point | It now appears for your players by itself. **Copy link** lets you share it in chat as well. |

### 7. Keep your page current (6:56)

Card: "So new players can find you". Screens: Park Administration dialog, About and Reports tabs.

| Time | Action | Caption |
| --- | --- | --- |
| 6:59 | Click | New meeting spot? Click **Admin**. |
| 7:03 | Point | Update your address, map link, description and directions, then click **Save Details**. |
| 7:08 | Point | **Add Park Day** puts your regular meetings on the schedule. |
| 7:13 | Point | After an election, seat the new officers with this **pencil**. Don’t vacate your own seat until the new officer is in. |
| 7:22 | Click | And the **Reports** tab shows who’s active, who’s waivered, and how attendance is going. |
| 7:28 | Point | Look through these once a month to catch mistakes early. |

### 8. Get help any time (7:34)

Card: "The instructions are built in". Screens: Admin Tasks tab, ORK Documentation.

| Time | Action | Caption |
| --- | --- | --- |
| 7:37 | Click | See a small **book button**? Click it for help with that part of the page. |
| 7:44 | Point | It opens the matching article in the **ORK Documentation**. |

### Closing (7:48)

Card: "You’re ready", "Thank you for serving your park."

- Search before you create a player
- Check the date before you take attendance
- Check the list before you complete a court
- Click the book button when you’re stuck
