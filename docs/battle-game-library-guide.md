# Battle game library: guide

## What it is

The battle game library is a place to write down a battle game once, in a fixed shape, and find it again later.
Open it from the user menu (Battle Games). You can write games, keep them private, and share them with your
park, your kingdom, or everyone. Every game records its rules, players, teams, lives, objectives and credits
in the same way, so games can be filtered and compared.

## Writing a game

Any save is a draft. A title alone is enough to save, and drafts are private. Come back and fill in more at
any time; the editor warns you before you leave with unsaved changes.

To share above private, a game needs: a title, a summary, at least one mode, the smallest player count, the
team structure, how lives work, what brings a player back (or "none"), and at least one objective. If something is missing the share
panel on the game page lists it, and each line links straight to the part of the editor that needs it.
Shared games are also checked for language that does not belong in a public library.

## Who sees what

| Level | Who can open it |
|---|---|
| Private | Only you |
| Park | Players whose home park is yours, plus the park's officers and the officers of its kingdom |
| Kingdom | Players in your kingdom (including its parks and principalities), plus kingdom officers |
| Public | Anyone, signed in or not |
| Share link | Anyone who has the link, whatever the level. Turn it off, or make a new link, and the old one stops working |

The park and kingdom are the ones you were in when you shared. Moving parks later does not change who the
game was shared with. Someone who cannot see a game is told it was not found, never that it exists. Games
opened by a link, and all games that are not public, are kept out of search engines.

## Finding games

The library lists what you may see. Use the tabs (All, My park, My kingdom, Mine), search by words, and narrow
by player count, mode, class, rules, tags and more. Everything in the filter form also lives in the page
address, so you can bookmark or send a filtered view.

**My constraints.** Switches such as "No archery or thrown weapons" keep out games that do not fit. Games that
do not say either way are left out by default; the line under the count, "Include games that don't say (N)",
brings them back. The page offers to reuse the constraints you used last time and never applies them on its own.

**For N players.** Enter a player count and sort by "Best fit for my players". Games whose range includes your
number are listed, great fits first, then fits. Each card says why, including odd numbers for team games.

## Limits

Titles and text have length limits, a game has a size limit, you can keep up to 300 games, and you can make 30
new games a day. Searches are capped at 100 characters. The editor shows the limit next to each field.

## Copy and save

**Copy to my games** makes a private game of your own from any game you can open, including one opened by a
share link. Every field, team, role and objective comes across, and the copy carries a credit line. If you can
open the original, the line names it ("Copied from "Capture the Flag" by Dex"); if you cannot, it says "Copied
from another game". The original never learns who copied it, and its copy count goes up by one. A game that an
officer has unshared cannot be copied until the hold is released.

**Save** is a bookmark. Saved games appear in the **Saved** tab, and only the ones you can still open are listed:
if the owner makes a game private again, or an officer unshares it, it drops out of the tab until it is shared
again. You cannot save your own game (it is already in Mine), and a game you can only open through a share link
cannot be saved. Copy it to keep it.

## Park and kingdom pages

A park's or kingdom's Reports tab has a **Battle games** link. It lists the games shared with that park or
kingdom (and, for a kingdom, its principalities) that you are allowed to see.

## For officers

Officers of a park or kingdom can open the games shared at their level. An officer can **Unshare** a game that
breaks the rules. The game becomes private and its share link stops working, and the officer must give a reason,
which the owner reads on the game's page. While the hold stands the owner cannot share the game again or turn
the link on, and nobody can copy it. A park officer holds a game shared with their park; a kingdom officer holds
games shared with their kingdom or its parks; an officer of a parent kingdom holds games of its principalities.

A hold can be **released** by an officer of the level that placed it or above (a park hold by the park's or its
kingdom's officers, a kingdom hold by the kingdom's officers, and a hold placed by a parent kingdom only by
officers of a kingdom above the game's own). The owner cannot release their own hold. Releasing leaves the game
private; the owner shares it again if they want to. Each game has a **History** list of sharing and moderation
events, visible to the owner and to officers.

## For ORK admins

Admins can unshare a game that is shared with everyone (the hold is at admin level, and only an admin can
release it) and **remove** any game from the library. A removed game is hidden from everyone but admins and can
be restored. Two extra tabs in the library are for admins: **Removed** lists removed games, and **Held** lists
games held at admin level, so they can be opened and released. An admin's authority never opens somebody's
private game: only games the admin held themselves, and removed games, can be opened.

**Starter games.** The library can offer a few ready-made games that anyone can use at their own field. They are ordinary public games published from an admin account, each with one **generic** layout (a picture of the idea with no field behind it): "Two-base capture the flag", "Three-point hold" and "Attack and defend". Nothing special is installed: an admin writes the game, draws the generic layout on a free grid, and makes the game public. People find them like any other game and use **Use at my field** (below) on them.

## Fields: drawing a playing site once

A **field** is a playing site drawn once on a grid and kept. Open **Battle Game Fields** from the library
(or from a park's or kingdom's Reports tab) and choose **New field**. Every square on the grid is 5 ft, and every
length on the screen is in feet.

**Starting.** Give the field a name, pick who owns it (you, or a park or kingdom you are an officer of), its size
in feet, and a start: a rectangle, an L-shape, or blank (a small square you paint outward from). Everything after
that is drawing.

**Drawing.** Pick what to draw in the palette, then pick a tool.

- **Areas:** *Playable* is where the game is played. *No-go* marks cells nobody may enter (a parking lot, a pond).
  Painting a no-go zone over playable cells takes them out of play, and playable cells can never sit under a
  no-go zone. Every no-go zone needs a name and should have a safety note ("Cars. Stay out.").
- **Terrain and features:** rough ground, water, woods, hills, mud, sand and pavement; trees, walls, fences,
  paths, roads, benches, gates, structures, hazards and "context areas" (things next to the field that matter,
  such as a road). Each terrain has its own pattern, so a map still reads in black and white.
- **Tools:** Select (click, drag to move, drag a corner to reshape, a box to pick several), Paint and Erase (a
  brush of 5, 10 or 20 ft), Rectangle, Line (drag for a straight one, click points and double-click for a bent
  one), Polygon (click corners; Enter or the first corner closes it) and Label. Rectangle and Polygon can
  subtract as well as add, so an L-shape or any other outline is just a polygon. Measure shows the distance
  between two cells in feet, and a shift-click draws a 20 or 50 ft ring.
- **Labels** can sit anywhere, or be attached to a shape so they move with it. Names and notes on shapes are
  plain text.
- **Undo and redo** (Ctrl+Z and Ctrl+Shift+Z) step through whole gestures. **Copy, paste and duplicate** work on
  shapes. The editor saves by itself a moment after each change and shows "Saved".
- **On a phone or tablet** the palette and the side panel open as sheets, one finger draws, and two fingers pan and
  pinch to zoom. With a keyboard, Tab to the map, move a cursor with the arrow keys and press Space or Enter to
  draw; press the **?** key for the full list.

**Checks.** The side panel lists problems the field must fix before it can be saved (a no-go zone without a
name, a polygon crossing itself) and notes that are only worth a look (playable cells touching the edge of the
canvas, a playable area in two pieces).

**Site rules.** Mark what the site demands: no projectiles, nothing thrown, no siege, nothing staked in the
ground, no structures, a capacity, a hard surface, shared public space, quiet hours, usable hours, a permit,
and so on. Each rule can carry a note ("City ordinance"). The rules are shown on the field page as badges, and later
additions (layouts) will use them to warn about games that do not fit the site.

**Versions, sharing and copying.** Saving overwrites the current version until a layout uses it; after that a
save makes a new version, and the field page lists them. Share a field like a game: only you, your park, your
kingdom, or everyone, with a link you can turn on, off, or replace. A park's or kingdom's officers manage the
fields the park or kingdom owns. **Clone** copies a field you can see (a link counts) into a private field of
your own with its site rules, and names the original while you can see it. A player's field can be **moved** to a
park or kingdom they officer. Officers can unshare a field that breaks the rules and admins can remove one,
exactly as for games, with the same reasons, holds and release.

**Export.** From the field page or the editor you can download the map as **SVG** or **PNG**, or **print** it to
one page. The file carries the scale bar, the legend and the no-go zones with their safety notes, and is named
`field-<id>-v<version>`.

## Layouts: drawing a game on a field

A layout is a diagram of one game: where each team starts, where players respawn, where the flags and capture points are, where the walls and boundaries run. A game can have up to six. Open **Edit** on your game and use the **Field layouts** section at the bottom (section 15), then **Add a layout**.

**Where a layout sits.** Pick one of the fields you can see and the layout is drawn on top of it. The field is pinned: the layout keeps showing the version you chose even if the field's owner redraws it later. Or pick **a free grid** and give a size in feet; it has its own playable area (the whole grid unless you paint one). One layout per game may be **generic**, a picture of the idea with no field behind it.

**The editor.** The field appears dimmed and locked underneath, with its no-go zones at full strength. The palette on the left is built from your game: each team has a start, spawn, respawn and base marker in its colour with the first letter of its name; each objective has a marker; each zone you listed can be drawn as an area; below those are walls, boundaries, gates, barricades, items, reeve positions, out of bounds, safe, dead and terrain areas. Pick something and click to place it, drag a rectangle for an area, use the Line tool for a wall. Select a marker to set its team, objective, zone or number, add a 20 or 50 ft range ring, or **Mirror for the other team**: it copies the selection, mirrors it across the playable area and gives the copy the other team's colour. With nothing selected the panel can mirror or turn the whole layout.

**What is refused.** Markers and walls must stay inside the field's playable area and never in a no-go zone; a drop that breaks this does nothing and says why. A wall may run along the edge of a no-go zone. Areas may cover the ground around the field.

**Checks.** The Checks panel lists, in this order, site conflicts, problems, then gentle warnings: spawns of different teams within 50 ft, a spawn beside an enemy start, an objective much nearer one team than another, a team with no start, an objective not on the map, a marker with no team or objective chosen, two markers on one square, and very little room per player. Warnings never stop a save. Click one to select the thing it names.

**Site rules and "I have permission".** A field can list rules (no archery, nothing thrown, no siege weapons, nothing staked, no structures, a player limit, hard surface, shared space, and some information-only notes). When your game needs something the site forbids, for example archery on a no-archery site, the layout shows a **site conflict** and will not save until you either change the game or tick **I have permission for this at this site**. The tick is recorded with your name, shows on the layout ("Archery used here by permission") and is cleared if the field's rule changes. A game that only allows archery, or does not say, gets a softer note. Changing a game later so that it conflicts does not fail the save: the affected layouts are marked **Needs review** and the save tells you which.

**When the field changes.** If the field's owner saves a new version you see "This field has changed (v1 to v3)". **Review** shows what would no longer fit; **Use the new version** moves the layout once nothing is in the way, and **Keep as is** hides the notice until the field changes again. A new version with a different grid size cannot be adopted: draw the layout again on it.

**Teams, objectives and zones that go away.** If you delete a team, objective or zone from the game, markers that used it stay where they are but lose the link, and their layouts are marked for review.

**Copies.** Copying a game copies its layouts onto the same pinned fields with the links remapped to the copy's own teams and objectives. Permissions are not copied; the new owner ticks them again.

**Showing and sharing.** The game page and share link show the layouts read-only with pan and zoom, a legend, and badges such as "Drawn for a no-archery site". The field's name appears only to people who can see that field. The library shows "Has a layout for a no-archery site" on cards, filters by **Has a layout** and by site rule, and **Match my field** switches on the "My constraints" your chosen field's rules imply.

**Printing.** Export gives SVG, PNG or print. **Print true scale** cuts the map into pages at 1 inch = 10, 20 or 40 feet, with a quarter inch of overlap, corner marks and "Page 2, 1 of 2 x 1" on each sheet, so a large field can be taped together at real size.

## Using a game at your field

Open any game you can see that has a map and press **Use at my field**. You must be signed in.

1. **The original map.** Pick which of the game's maps to use. A generic map is listed first. A map drawn for a site you cannot see is shown without the site's name.
2. **Pick one of your fields.** Your park's fields come first, then yours, then any other field you can see. If you have none yet, the page offers to draw one. A link from another page can name a field you can see and it is picked for you.
3. **The report.** The map is turned and slid across your field to find the best spot. It tries the four quarter turns, each also mirrored, and it never scales anything, so distances between items stay exactly as the author drew them. The report says, in words:
   - **Fits**, **Fits with changes** (at least 70 percent of the items land on your field and every team still has a start), or **Does not fit** (with the size it needs against the size you have when the map is simply too big);
   - what does not fit and why ("Blue respawn falls in the no-go zone Parking lot", "Capture point (Hill) is outside the playable area of your field");
   - terrain notes ("Red start lands in water (Creek)"), the usual map warnings, and site-rule conflicts and differences ("This game needs archery. Mill Park does not allow projectiles");
   - a preview of your field with the map on it and the items that do not fit outlined in red.
   Labels or measurements that would fall off the map are left out and counted. Nothing is placed in a no-go zone. The check only reads the field and rules you can already see; the original site's name and rule text appear only if you could see that site.
4. **Choose.**
   - **Adopt onto my field** puts the map on your field and opens it in the layout editor. The layout is named after your field, or "At my field" when the field is private, so a private field's name never shows on a shared game; rename it any time. If the game is yours it gains one more layout (a game holds six). If it is someone else's, you get your own private copy of the game with just that one layout; their other maps and their permission ticks are not copied, and the original is untouched.
   - **Adopt and adjust the game** is the same, for when the report shows a site-rule conflict: tick **I have permission** for the ones you have cleared with the site, then the game form opens so you can change the game instead.
   - **Continue without a map** makes a copy of the game with no layouts (or, for your own game, takes you back to it). This is the default when the map does not fit.
   A site conflict never stops you adopting. The layout is marked **Needs review** until each conflict is fixed or ticked.
5. **The tray.** Items that did not fit are not lost. The editor opens with a **To place** panel listing them: click one, then click the map, or drag it onto the map; it is refused with a reason if the spot is in a no-go zone or off the field. Anything the server had to leave out after your check (for example because the field was saved again) lands in the tray too, and a note lists labels that were left out. Press **Escape**, pick something from the palette or choose a tool to put an armed tray item down. **Discard the rest** empties the tray. The tray lives only in your browser tab: if you leave the page it is gone, and the layout is still valid without it.

## Suggestions at sign-in

On a park's attendance page, above the sign-in list, a closed panel called "Battle games for today (N signed in)" ranks games for the people signed in that day. Nothing is loaded until you open it, so signing people in is exactly as fast as before.

- **The count.** It counts distinct players signed in at that park on that date. Event sign-ins, online sign-ins and rows without a player are left out. Type a number in "Playing" to override it (your override is remembered in this browser for that park and day); "Use the sign-in count" clears it. The panel re-reads the count when you come back to the tab, at most once every 10 seconds, and has a Refresh button. It never polls on a timer.
- **Great fit, Fits, A stretch.** A game that states how many players it needs is checked against the count, including teams and odd numbers. Stretches are listed apart and labelled with why. Games that do not state a count are not guessed at: a "Doesn't say" link opens the library for your headcount with games that don't say included.
- **Filters.** The park's saved field rules (for example "No projectiles") start switched on and can be switched off. Pick a field if the park has several. Also: class mix (the panel says how many signed in as a class with spells), youth are playing, minutes left, props you have, and what kind of game.
- **Remembered.** Your filter choices (including a rule you switched off) are remembered in this browser for that park.
- **Recently played.** Games logged at this park in the last 14 days rank lower (and say so); 15 to 42 days ranks slightly lower. Games shared with the park, then its kingdom, and games with a map for the park's field rank a little higher.
- **We played this.** People who can sign players in at the park (park and kingdom officers, admins) get a button on each game that logs it for that park and day, and an Undo on the same day. A game page has a park and day picker that logs the same way (it has no Undo; take it back from the sign-in page the same day). The log records the game, park, day, optional player count and the person who logged it. It never changes attendance. The full log, with dates, counts and who logged each play, is for those officers only, and a game they cannot see is listed as "A game you cannot see". Anyone who can see a game can see that it was played at a park recently ("Played here last week" in the suggestions, and "Played 3 times at parks" on the game page); the sign-in lists of a park are public already.

Suggestions only read: they show counts and class names, never who signed in.

## Creative additions

Ten optional additions sit on top of the library. Each has its own switch in `config.php`, its own files, and (where it keeps data) its own tables. They ship OFF in `config.dist.php`. An addition that is off is invisible: its pages answer "not found", its endpoints answer "Not available.", and none of its scripts load. Turn one off again and the library goes back to exactly what it was, with the addition's data left in its tables.

| Flag | Addition | What it does |
| --- | --- | --- |
| `BGL_CA_CARD` | Game card (CA-01) | A one-page card and briefing sheet for a game. The QR code to the game is drawn only when the game has a share link on, for people who opened it through that link and for its owner. Print it, or use the browser's "Save as PDF" for a PDF. |
| `BGL_CA_NARRATE` | Auto-written summary (CA-02) | A plain-English pitch written from the game's fields, shown to everyone. The author can edit and pin their own pitch, and can write a "how to teach it" text that only the author sees and edits. Shared pitch and teach text gets the same word check as the summary. |
| `BGL_CA_RANDOM` | Surprise me (CA-03) | A button on the library that draws a game that fits the filters you set. In a library of more than 100 matching games it draws from a random stretch of the whole list, so older games can come up too. |
| `BGL_CA_RUNNER` | Game runner (CA-04) | A phone-friendly helper for running a game: timers, respawn counts and alerts (sound and buzz). "Undo last" takes back the last score, life or count change only; it never rewinds the clock or repeats an alert. The run lives in the browser only (one run per game per browser; a second tab follows the first); "Log this play" at the end is the library's own play log. |
| `BGL_CA_PLAN` | Game-day plan (CA-05) | A run sheet: an ordered list of games for a day, with a check for props, players and time. Plans are private to the maker, with an optional share with the park's officers (read only). A plan can be shared only with a park you play at (your home park, or one you can sign players in at), and shared titles and notes get the word check. If you change your home park, a plan already shared with your old park can no longer be saved (even for a title edit) until you share it with a park you play at now or stop sharing it. |
| `BGL_CA_COLLECTIONS` | Collections (CA-06) | Named groups of games ("Kids' day", "Reeve training"), private, park, kingdom or public, with an optional link. People only ever see the members they could see anyway. |
| `BGL_CA_FEEDBACK` | After-game feedback (CA-07) | After logging a play, the logger can tap how long it ran, how it felt and whether to run it again. Everyone sees a summary line once three plays have feedback; notes stay with whoever wrote them. |
| `BGL_CA_HINTS` | Sit-out estimates and design hints (CA-08) | A "Design notes" box on the game page and a live panel on the edit page that flag long sit-outs, one-life games with a long wait, a team life pool smaller than one life per player, and similar. Hints never block a save. |
| `BGL_CA_KIT` | Park prop kit (CA-09) | A park keeps a list of the props it owns. Game pages say "Your park can run this" or what to bring, and the suggestion panel ticks the props filter from the kit. Officers who can sign players in edit the kit. |
| `BGL_CA_EXPORT` | Export (CA-10) | An Export menu on the game page: Markdown, JSON and plain text downloads. Private details (owner, share link, counts, a private field's name) are never written. |

### Turning one on in production

1. Apply the addition's migration if it has one (the ones with tables are CA-02, CA-05, CA-06, CA-07 and CA-09; the files are `db-migrations/2026-12-15d` to `h` and the letter says which). They only create new tables, so they can run ahead of the switch.
2. In `config.php`, change the line to `define('BGL_CA_KIT', true);` (use the flag name from the table). Leave the others as they are.
3. Restart the app container (`ork3-php8-app`) so PHP reads the new config.
4. Open the page the addition adds and check it. To turn it off, set the line back to `false` and restart; nothing needs to be dropped.

### Removing an addition for good

Turning one off is enough for most people. To delete one from the code (its files, its blocks in the four shared files, its entry in the cut test's manifest, its flag line, and its migration and classification line), follow the checklist in `docs/superpowers/plans/2026-12-14-battle-game-library-README.md`, section 5.15. The tests in `BattleGameFeaturesCutTest` fail if anything left behind still names the removed addition.

Order does not matter: each addition works on its own. Collections, the kit and export read what a signed-in or signed-out visitor could already see and add no new way to reach a hidden game.

## Proposed What's New entry (for the maintainer)

Not added to `orkui/whats_new_content.php` on purpose. Suggested text:

```php
['icon' => 'fas fa-book-open', 'title' => 'Battle Game Library', 'body' => 'Write down your battle games, keep them as private drafts, then share them with your park, your kingdom or everyone. Open Battle Games from your user menu.'],
['icon' => 'fas fa-filter', 'title' => 'Find a Game That Fits', 'body' => 'Search the library by words, mode, class, rules or tags, set "no archery" style constraints, or enter how many players you have and sort by the best fit.'],
['icon' => 'fas fa-link', 'title' => 'Share by Link', 'body' => 'Turn on a share link to send one game to anyone, signed in or not. Turn it off or make a new link and the old one stops working.'],
```

## Games your park or kingdom keeps

A game can belong to you, to your park or to your kingdom.

- **Who can make one.** If you are an officer of a park or kingdom, the new-game form asks "Who keeps this game?". Pick the park or kingdom, and it starts private to its officers. The "Our games" tab on the library lists everything your parks and kingdoms keep, with "New game for ..." buttons.
- **Who can edit.** Every officer of that park can edit and share it, and so can the officers of the kingdom above it. The person who first wrote it keeps credit ("Entered by") but no say once it is the park's.
- **Who sees it.** "Private" means the officers. You can also share it with the park, the kingdom or everyone. Members of the park do not see a private park game.
- **Moving a game.** On the game page, "Move this game" hands it to yourself or to another park or kingdom you are an officer of. A personal game can be given to your park. The history lists each move, and credits and copies stay with the game.
- **When you step down.** Games your park keeps stay with the park. Move one to yourself first if you want to keep it.
- **Copying.** "Copy" can put the copy in your own games or in a park or kingdom you keep games for.

