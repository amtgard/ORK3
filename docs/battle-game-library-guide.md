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

## Proposed What's New entry (for the maintainer)

Not added to `orkui/whats_new_content.php` on purpose. Suggested text:

```php
['icon' => 'fas fa-book-open', 'title' => 'Battle Game Library', 'body' => 'Write down your battle games, keep them as private drafts, then share them with your park, your kingdom or everyone. Open Battle Games from your user menu.'],
['icon' => 'fas fa-filter', 'title' => 'Find a Game That Fits', 'body' => 'Search the library by words, mode, class, rules or tags, set "no archery" style constraints, or enter how many players you have and sort by the best fit.'],
['icon' => 'fas fa-link', 'title' => 'Share by Link', 'body' => 'Turn on a share link to send one game to anyone, signed in or not. Turn it off or make a new link and the old one stops working.'],
```
