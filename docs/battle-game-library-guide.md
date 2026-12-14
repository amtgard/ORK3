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

## Proposed What's New entry (for the maintainer)

Not added to `orkui/whats_new_content.php` on purpose. Suggested text:

```php
['icon' => 'fas fa-book-open', 'title' => 'Battle Game Library', 'body' => 'Write down your battle games, keep them as private drafts, then share them with your park, your kingdom or everyone. Open Battle Games from your user menu.'],
['icon' => 'fas fa-filter', 'title' => 'Find a Game That Fits', 'body' => 'Search the library by words, mode, class, rules or tags, set "no archery" style constraints, or enter how many players you have and sort by the best fit.'],
['icon' => 'fas fa-link', 'title' => 'Share by Link', 'body' => 'Turn on a share link to send one game to anyone, signed in or not. Turn it off or make a new link and the old one stops working.'],
```
