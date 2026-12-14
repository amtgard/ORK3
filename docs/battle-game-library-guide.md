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

## For officers

Officers of a park or kingdom can already open the games shared at their level. The ability to unshare a game
that breaks the rules is coming in a later phase.

## Proposed What's New entry (for the maintainer)

Not added to `orkui/whats_new_content.php` on purpose. Suggested text:

```php
['icon' => 'fas fa-book-open', 'title' => 'Battle Game Library', 'body' => 'Write down your battle games, keep them as private drafts, then share them with your park, your kingdom or everyone. Open Battle Games from your user menu.'],
['icon' => 'fas fa-filter', 'title' => 'Find a Game That Fits', 'body' => 'Search the library by words, mode, class, rules or tags, set "no archery" style constraints, or enter how many players you have and sort by the best fit.'],
['icon' => 'fas fa-link', 'title' => 'Share by Link', 'body' => 'Turn on a share link to send one game to anyone, signed in or not. Turn it off or make a new link and the old one stops working.'],
```
