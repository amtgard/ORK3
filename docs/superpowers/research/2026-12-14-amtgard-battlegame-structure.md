# Amtgard Battlegame Structure: Research Reference

Date: 2026-12-14 (revision 2, full-text pass)
Purpose: Understand how Amtgard battlegames are designed, written up and run, so a database/UI can capture their metadata.

## 0. Method, verification status and caveats

### 0.1 What was read in full (revision 2)

- **Easygard (www.easygard.ca), read in full.** I downloaded all the V8 battlegame pages: the alphabetical indexes `/battlegamesby/a` through `/u` (v-z are empty), the `/battlegames/all` index, and the `/battlegames/` manual with its sections Balancing Battlegames, Balancing Large Teams, Other Balancing Options, Building Battlegames and Submitting a Battlegame. I also read `/reeves/`, `/combat/` (the Death section) and `/phoenixball/`. Every entry was parsed: **68 battlegames, each with full field values and description text.**
- **AmtWiki (wiki.amtgard.com), still not readable.** The host is now on the allowlist, but every request gets an HTTP 403 Cloudflare "Just a moment..." bot challenge (`cf-mitigated: challenge`), and the fetch tool still fails to resolve the host. I did not try to get around the challenge. **Everything attributed to AmtWiki is therefore still snippet-only** (search-engine extracts). This includes the component pages Lives, Respawn, Base, Game Type, Teams, Objectives and Refresh, the V9 pages, and the AmtWiki-only games. The Rules of Play could not be reached through wiki links for the same reason.
- **Still not attempted (not on the allowlist):** www.amtgard.com, caamtgard.com, amtgard-eh.com, dzucker.com, scribd.com, and the Dagorhir/Belegarth/SCA sites. Search snippets only.

### 0.2 Verification tags

Each fact carries one of these tags:
- `[EG-FT]` verified from the full text of Easygard.
- `[AW-S]` AmtWiki, snippet only.
- `[V9-S]` AmtWiki V9 playtest pages, snippet only.
- `[V8-S]` Rules of Play V8.x PDFs or Scribd copies, snippet only.
- `[CH-S]` A Champion's Handbook (CA Amtgard), snippet only.
- `[EH-S]` Emerald Hills Amtgard Essentials doc or forum, snippet only.
- `[DZ-S]` dzucker.com Battlegames.pdf, snippet only.
- `[OLD-S]` Handbook on the Rules of Play 6.x, snippet only.
- `[DAG-S]` Dagorhir, Belegarth or SCA sources, snippet only.
- `[GK]` general community knowledge, not verified.

### 0.3 Corrections from revision 1 (the full text contradicted the snippets)

1. **"Shatter game: 5 lives, refresh every 100 count, out after 5 deaths until the reset"** was wrongly attributed to a generic Shatter game. It is **Jugging**: 5 lives, refresh after every 100 count (counted in "stones"), and a respawn that depends on the hit (Stun 5, Limb 7, Death 15) `[EG-FT]`. The "Shatter (EG variant)" row has been removed.
2. **"Ditch Militia (Nirvana variant): every 3 dead in Nirvana form a new team"** is actually **Three Man Forever**: all players form teams of three, and as soon as three dead players reach Nirvana they return as a new team. Types are Class/Ditch/Militia, Teams "12+", Players "3 per team" `[EG-FT]`.
3. **"Human-side life pool 4-5 / team pool 2-5x players"** is **The Great Goblin Massacre** (Humans vs. Goblins) `[EG-FT]`.
4. **Assassin Game:** it is not simply "1 life, 0 s respawn". Only a kill by the player holding your name ("Mark") removes you; any other kill means a 60 s respawn where you died. Players 4+, types Class/Ditch/Militia `[EG-FT]`.
5. **Castle Defense (Easygard):** the defender pool is exactly **2 x the defending team's player count**. Attackers respawn at least 200 ft from the entrance, entrances are at least 7-8 ft wide, the round ends when the defenders are shattered, and the longest defense time wins. A 3-team rotation is a *variant*. Attackers may be asked to play Militia, Ditch or Monster classes `[EG-FT]`. Respawn is 60 s and Refresh is "None" `[EG-FT]`. This contradicts the V8-snippet note "refresh happens each time the teams rotate" `[V8-S]`.
6. **Ring the Bell (Easygard):** scoring "resets all players (not a Refresh)". The bell is "a medium sized shield or similar marker"; use a 15 s respawn for Ditch/Militia and at least 60 s for Class. Lives are Infinite, Players 2+ per team `[EG-FT]`.
7. **Capture the Flag (Easygard):** the respawn point (Nirvana) must be separate from the flag, and a team needs to possess its own flag to score. The game is played to a time or a points target. A Refresh for the losing team at match point is optional, and there is a "Capture and Hold" variant (the hold count should be longer than the death count, e.g. 120 s vs. 60 s) `[EG-FT]`. Respawn is 60 s, not "instant at base"; instant-at-base is the AmtWiki value `[AW-S]`.
8. **Regicide:** Lives "Unlimited, life pool"; the game ends when one Captain has no lives left. Types Class/Militia. There is a balance note about resurrection (make the Monarch Cursed), and variants with a Monster-class Monarch `[EG-FT]`.
9. **Bridge Battle (Easygard):** Lives "Life Pool, Infinite, as desired" and Respawn "Count, on Reset, as desired". Stepping off the bridge means knees-only movement, death, or another penalty. The "Pirate Battle (Nautical Nights)" variant uses bridges at least 5 ft x 20 ft, light non-metal armor, no bows, and no medium/large shields `[EG-FT]`.
10. **Phoenix Ball:** Easygard does not hold the rules. They are maintained by the Phoenix League team, updated yearly, and published at phoenixleague.net. Teams 2, Players 6, credited to Tyler Salvador `[EG-FT]`.

---

## 1. Anatomy of a battlegame write-up

### 1.1 Easygard's official submission template `[EG-FT]`

Easygard says "a Battlegame should have most of the following defined":

| Field | Easygard definition |
|---|---|
| Name | "A short descriptive name of the game" |
| Objective | "A short one liner of the objective of the game" |
| Teams | "Number of teams such as 2, or 2+ or Free-for-all" |
| Team Types | "One or more of class, militia or ditch" (shown as tags under the title) |
| Lives | "How many lives players get, Unlimited or Life pool or 1 in some cases" |
| Respawn | "How long or what type of respawn (60 seconds, None, etc.)" |
| Refresh | "Is there any Refresh options during the game?" |
| Players | "How many players (usually per team)" |
| Equipment | "Any special items needed? Flagging tape, foam ball, tokens" |
| Credited To | "Who you think originally came up with the game idea" |
| Description | "A full description of the rules, how the game works, mechanics, items, etc." |

How often each field is filled in, across all 68 parsed games `[EG-FT]`: Objective 68, Credited To 68, Refresh 66, Teams 65, Lives 65, Respawn 65, Players 65, Equipment 55. Type tags: Class 55, Ditch 49, Militia 47.

**Structure inside the free-text descriptions** `[EG-FT]`. Many descriptions contain informal sub-headings that a richer schema should capture: "Setup:", "Game Rules:", "Balancing:", "Notes:", "Rounds:", "Reeves:", "Game Support:", "Variation:" / "Variant:" and named variants (e.g. "Capture and Hold", "Greed is Good Variant (Credited to ...)", "Eye of the Storm (Ethryn / Ducryus, Northern Empire)", "Mini-EPIC (Felfrost, Northern Empire)", "Pirate Battle (Nautical Nights)", "Thunger-Dome-Games (Twilight Peak, Northern Empire)"), flavour or story intros (Boss Room Scramble), and artifact or magic-item stat blocks (Boss Room Scramble artifacts, The Three Brothers metamagic items).

**Field values are messy free text.** Examples: "30 ditch/militia, 60 class"; "See below"; "Lives: Attack team, unlimited; Defending team, players x 4 lifepool"; "Teams: 2 + A Reeve to be Grampa"; "Players: At least 2 for hydra, then 6-7 for teams"; "Refresh: No more than 1 per 2 points scored"; "Respawn: 15 seconds from last party member death". **Every structured field therefore needs a free-text override or note next to it.**

**Easygard is a V8 library.** It labels itself "V8 Battlegames" and "Building V8 Battlegames" `[EG-FT]`.

### 1.2 Other collections (snippet only)

| Collection | Fields observed |
|---|---|
| AmtWiki game pages `[AW-S]` | Teams, Lives, Respawn, Players, Refresh, **Types Best Supported** (Ditch / Militia / Full-Class / All), Objective, **Scenario Rules**, notes. The component page says games are built from Lives, Respawn, Base, Game Type, Teams, Objectives and Refresh, "mixed and matched". |
| A Champion's Handbook `[CH-S]` | Game Name, **Origin** (kingdom or person, or "Amtgard Traditional"), Players (range), Type, **Reeves** (count), Equipment, Rules; grouped by category. |
| Amtgard Essentials champion doc `[EH-S]` | Category grouping ("Practice Games"), Game Type, Number of Players, **Setup Effort** (e.g. "Minimal"), Rules. |
| dzucker Battlegames.pdf `[DZ-S]` | Rules text, lives, regeneration, respawn counts. |

### 1.3 Consolidated anatomy

1. **Identity:** name, aliases (e.g. "Line Ditch" aka "TWO LINES!"; "Healer's Mercy" aka "Ascli's Nightmare"; "Kill Count" aka "30 Minute Battle" / "Resurrection Game"; Lords and Ladies is called "Warlord" when played as Ditch), credit/origin, rules version.
2. **Objective one-liner**, plus the full description and flavour text.
3. **Game types supported:** Class / Militia / Ditch (Easygard) or the V9 modes.
4. **Teams** and **roles**.
5. **Players:** count, per team or total, plus role ratios.
6. **Lives**, **Respawn** and **Refresh**, each with per-role overrides.
7. **Win condition:** score target, time limit, last standing, or a margin ("score at least 3 and win by 2", Jugging).
8. **Round structure:** rounds and their length, halves, rotations, resets.
9. **Field / setup:** bases, respawn points, Nirvana, zones, distances, field dimensions.
10. **Equipment.**
11. **Staffing:** reeves and their roles, non-combatant helpers, timekeepers.
12. **Scenario rules:** custom states, abilities, artifacts, terrain.
13. **Balancing notes.**
14. **Variants**, each with its own credit.
15. **Safety notes.**

---

## 2. Team structure

- **Free-for-all:** Assassin Game, Barrage, Thunderdome, Ogre ("Teams: None"), Kill Your Killer (listed as "Teams: 3+", "Players: Free-for-all") `[EG-FT]`; Tavern Brawl `[AW-S]`.
- **Two teams:** the majority of games `[EG-FT]`.
- **Three or more teams:** The Battle for Elfland (3), Healer's Mercy (3 roles), Elemental Pyre (4), The Axe Game (4+ teams of 2), Knock Over The Cone (6+), Three Man Forever (12+ teams of 3), Lords and Ladies (3+ Lords) `[EG-FT]`; Hold the Location (3+) `[AW-S]`.
- **Fixed-size micro teams:** Back to Back (2 vs. 4, "Players: 2 or 4"), The Axe Game (2 per team), Three Man Forever (3 per team), Boss Room Scramble (3-4 per team), Jugging (5 + 1 alternate) `[EG-FT]`.
- **Asymmetric roles** `[EG-FT]`:
  - Attacker / defender: Castle Defense, Protect the Reliquary, Defend the Forge (Raiders / Guards), Island of Dread, Plant the Flag (Offensive / Defensive), The Purge (purging vs. cleansing team with a dedicated Purifier), The Kings Crown (sides switch after 15 min).
  - VIP: Regicide (Captain / King / Queen, 5-10 lives), Chess (King with 2 daggers plus Stoneskin, about 4 lives), My Life For The Swarm (Swarm Mother with 5 lives; teammates spawn only at her), Great Goblin Massacre (Human Captain worth 20 points).
  - Predator / prey (infection): Foxtrot / Kraken / Sharks and Minnows / Snakes and Rats (one Predator; killed Prey become Predators or Kraken tentacles); Don't Wake Grampa.
  - Monster / NPC roles: Feed the Trolls ("1 Troll per 5 players"), Hoard of the Hydra (at least 2 Hydra players), Bounty Hunt (monsters), Great Goblin Massacre (Goblins and Orcs, with an 80 s Orc respawn), Elemental Pyre (four elementals), Ogre (one Ogre with all the weapons), Merlin's Ball (Snitch).
  - Reeve-as-NPC: Don't Wake Grampa ("Teams: 2 + A Reeve to be Grampa").
  - PvE roles: Healer's Mercy (Healers with 1 life, Soldiers with unlimited lives on a 60-count where they died, plus 5 Victim NPC peasants; at least 1 Soldier per Healer).
  - Position-based sport roles: Jugging (Quick, plus positions armed with fixed weapons: daggers, sword-and-board, great weapons, flails/chains, short swords), Trollball (10 players plus 2 healers per team).
  - Dynamic team switching: Lords and Ladies (Peasants join the team of whoever killed them; one "Secret Agent" per Lord), Assassination / Spy (code words make players switch teams for a life), Line Ditch (the first dead player of the winning team switches sides each round) `[EG-FT]`.
- **Role rotation between rounds:** Castle Defense, Great Goblin Massacre, Island of Dread, The Kings Crown, The Purge, Chess (the winning King joins the losing team) `[EG-FT]`.
- **Team formation methods** `[EG-FT]` (Easygard "Other Balancing Options"): reeve-balanced (by headcount, skill, class and class "type" [Combat: Anti-Paladin, Barbarian, Paladin, Warrior; Skirmish: Archer, Assassin, Monk, Scout; Spellcasting: Bard, Druid, Healer, Wizard], level sums, "Stick" vs. "Spellcasting", equipment such as bows, armor, polearms, great weapons and shields, teamwork from companies or belted families, and hard/soft class counters), **Quick Assignment**, **Team Captains (Traditional, Backwards, To-and-Fro)**, **The Cup of Unbalancing** (random tokens), **Zack Morris balancing** (one captain splits, the other chooses). For large teams, balance squads instead: 2-3 person squads for teams up to about 30, 5+ for teams of about 50, and at least 10 squads per team.
- **Player counts** are mostly written "N+ per team"; others are totals ("8+", "10+", "Any"), exact numbers ("6", "5"), or "Special" / "See below" `[EG-FT]`.

## 3. Objectives, lives, respawn, refresh

### 3.1 Objective archetypes (all from the 68 Easygard games plus AmtWiki snippets)

| Archetype | Easygard examples `[EG-FT]` | Others |
|---|---|---|
| Elimination / shatter | Bridge Battle, Line Ditch, Back to Back, The Axe Game, Three Man Forever, The Three Brothers (a shatter battle with metamagic items), Don't Wake Grampa | Ditching, Mutual Annihilation `[AW-S]` |
| Last player standing | Assassin Game, Thunderdome, Ogre, Kill Your Killer, Lords and Ladies | Tavern Brawl `[AW-S]` |
| Kill count / body count | Kill Count (30 Minute Battle), Bounty Hunt, Great Goblin Massacre, Feed the Trolls (first to N troll kills) | |
| VIP / assassination | Regicide, Chess, My Life For The Swarm | |
| Capture the flag | Capture the Flag (and the Capture and Hold variant), CTF - Hoarder Variant | |
| Plant / deliver | Plant the Flag, Goblin Bomb, Defend the Forge, Carry The Crate, Treeball | Very Heavy Object `[AW-S]` |
| Push payload / distance | Caravan Battle (move as far as possible), Shove Payload, Protect the Reliquary, Tug-of-Warrior | |
| Strike a target | Ring the Bell, Knock Over The Cone, Treehugger (hug the enemy tree for a 100 count) | |
| Control points / domination | Domination (Eye of the Storm variant), Ticker (points over time), Tug-of-War (hold all 3 for 30 s), Faerie Circles, The Battle for Elfland (fortresses checked at secret "Holds" every 9-11 min), The Purge, Hold the Clock (chess clock) | Hold the Location `[AW-S]`; King of the Bell `[CH-S]` |
| Collect / hoard tokens | Coin Hunt, Hoarders, Hunger Rush, League of Legends, Seafood for Dinner, The Kings Crown, Hoard of the Hydra, Elemental Pyre, Feed the Trolls (bait), Line Ditch "Greed is Good" | |
| Jail / capture players | Capture the Capturer | |
| Ball sport | Phoenix Ball, Jugging, Trollball, Merlin's Ball, King Arthur's Quidditch, Almost Quidditch, Mooseball, Ultimate Chakram, Treeball | |
| Escape / extraction | Boss Room Scramble (teleport out with an artifact) | |
| Crossing / survival | Foxtrot/Sharks and Minnows, Don't Wake Grampa, Island of Dread, Healer's Mercy | |
| Skill drill / teaching | Barrage ("Quickly teach spell balls, incants and effects"), Heal-a-Thon, Back to Back ("learning to fight as a team") | Practice Games `[EH-S]` |
| Modifier / add-on | Assassination / Spy ("An add-on to any existing battlegame"), EPIC Battlegame ("Battlegame Modifier"; Mini-EPIC variant) | |
| Campaign / map | | Amtrisk `[AW-S]` |

**Win metrics observed** `[EG-FT]`: first to N points (Quidditch 50, Jugging at least 3 and win by 2, Feed the Trolls N troll kills), most points or tokens at the time limit, longest hold or defense time, most kills, last standing, distance moved (Caravan), and "who wins and who loses doesn't matter" (Back to Back).

### 3.2 Lives (values observed) `[EG-FT]`

Infinite/Unlimited (most games); 1 (Assassin, Barrage, Ogre, Thunderdome, Axe Game); 1 per round (Line Ditch, Foxtrot); 1 each (Back to Back); a fixed number per player (Don't Wake Grampa 5, Jugging 5, The Three Brothers 3-4); team life pools (Castle Defense defenders at 2 x players; Island of Dread defenders at players x 4, losing 4 lives per wipe); role-specific (Regicide Captain 5-10, Chess King about 4, Swarm Mother 5, Lords and Ladies 6 each, Healer's Mercy Healers 1); "as desired" (Bridge Battle); and per-class lives (EPIC: 4 lives with each of 10 classes, then Peasant with infinite lives).

Easygard design guidance `[EG-FT]`: "Personal Life Pool games should be discouraged unless they're quick games designed to be fast-paced or flavourful", because newer players who are shattered out early can wait up to half an hour.

V9 options are fixed per player, a team "Life Pool", or unlimited `[V9-S]`. Under V8 the reeve announces how lives are handled before the game `[V8-S]`. The old handbook default was 4 lives `[OLD-S]`.

### 3.3 Respawn (values observed) `[EG-FT]`

- **Counts:** 0 s, 10 s (Predator), 15 s (Ring the Bell for Ditch/Militia, Ultimate Chakram), 20 s (Carry the Crate, Magic Armada, Goblins), 25 s, 30 s, 45 s (Phoenix Ball, Merlin's Ball), 50 s (Treehugger), 60 s (the Class default), and 80 s (Orcs). Also ranges: "30-45 seconds depending on number of players", "30-60 seconds (depending on player count)".
- **Rule by game type:** "30 ditch/militia, 60 class"; "in Class games, the Respawn count should be at least 60 seconds" (Ring the Bell). Easygard also says smaller games "should use longer counts" (CTF).
- **Where you respawn:** at base, at a spawn or respawn zone (colour-coded zones in Defend the Forge), "where they died" (Chess, Assassin, Healer's Mercy Soldiers), 10 ft behind your team's hoops (Quidditch), at the Swarm Mother (only while her enchantment is active), or in jail or prison (Capture the Capturer).
- **When the count starts:** "start counting at death, and come alive at Respawn Point" (Goblin Bomb), "begins immediately on death" (Phoenix Ball), or "15 seconds from last party member death" (Boss Room Scramble).
- **Event-based respawn:** at the end of the round or on reset (Don't Wake Grampa, Line Ditch, Bridge Battle); after you are avenged, because your killer has been killed (Kill Your Killer); when three dead have gathered (Three Man Forever); at a Lord's "Reinforcements!" call or when the Lord respawns (Lords and Ladies); "Instant at base or 2/3 man forever with large player counts" (Plant the Flag).
- **Hit-severity respawn:** Jugging uses Stun 5, Limb 7 and Death 15 "stones".
- **Delayed voluntary return:** Castle Defense defenders "may delay their return to the game ... to return to the field in force".
- **Healing in place:** in Chess, wounded players heal by grounding their weapons for a 30 count.
- **V9 terms:** the respawn point, the Dead Zone, calling "Alive!" `[V9-S]`. "Alive" is also used in Easygard's Kill Your Killer `[EG-FT]`.

### 3.4 Refresh (values observed) `[EG-FT]`

None (most games); Optional; "Normal Refresh Rules"; Up to the Reeve / At the Reeve's discretion / Reeve's choice; every 15 min (Hunger Rush); every 30 min (Shove Payload); at half time (Phoenix Ball); after a point is scored (Plant the Flag); every 3 points (Hydra, Ultimate Chakram in class play); "No more than 1 per 2 points scored" (Capture the Capturer, Hoarder CTF); "Every 3 points scored, the team with the least points gets a refresh" (Knock Over The Cone); per role change or switch (Island of Dread, The Purge); "after every 100 count" (Jugging); when the snitch scores, for the scoring team (King Arthur's Quidditch); "2+" (The Kings Crown, ambiguous). Note the explicit "reset, not a Refresh" in Ring the Bell and Domination: players return to start positions, but per-refresh abilities are not restored.

**Design rule** `[EG-FT]`: "grant Refreshes in a way to effectively gain one Refresh every hour". Options are a static hourly refresh, a side objective about once an hour, refresh "vouchers" (e.g. one per two players over a 2-hour game, spent by the captain), or a catch-up refresh for the losing team at match point. Refreshes favour spellcasters, who have many per-refresh abilities, over e.g. Barbarians, who have two.

AmtWiki snippet values (VHO every 30 min; CTF every 45 min; Mutual Annihilation per team at half pool) are `[AW-S]`.

## 4. Amtgard-specific mechanics

### 4.1 Game types / modes

- **Easygard (V8) type tags** `[EG-FT]`: **Class**, **Militia**, **Ditch**. A game can carry several.
- **AmtWiki V8 types** `[AW-S]`: Ditch (no classes, armor, projectiles or siege; shields unbreakable); Militia (armor and projectiles; shields breakable); Full-Class No Magic; Full-Class; Quest; Other.
- **V9 modes** `[V9-S]`: Duels & Tournaments, Ditch, Militia, Full-Class Battlegame, Scenario Battlegame, Team Quest, Adventure Quest, Sandbox Roleplay. V9 is an open alpha (9A.6.240209); V8.6.x remains official.

### 4.2 Class, equipment and ability restrictions seen in full text `[EG-FT]`

- **Forced class:** all players Archer (Almost Quidditch); all Assassin (Thunderdome variant); Healers only (Heal-a-Thon); one high-level caster per team (Three Brothers); "Soldiers are effectively Warriors with no class abilities" (Healer's Mercy); Orcs play the Orc Monster Class or a 1st-level class; Peasants (EPIC end-state).
- **Monster classes as roles:** Goblins, Orcs, Trolls, the Hydra, Elementals (normal, then "Greater Elementals" in round 2), the Ogre, and the Monarch as a monster (Regicide variant).
- **Weapon restrictions:** Short Swords only (Foxtrot); "Single Short restriction, or any Melee" (Kill Your Killer); one Short melee plus a single Light Thrown (Assassin); the King has 2 daggers (Chess); fixed positional weapons (Jugging); short swords (Trollball); "Any melee" (Ogre, Plant the Flag); bell strikes must be with a melee weapon (Ring the Bell); an itemised list of what can knock a cone over (Knock Over The Cone).
- **Armor and shield restrictions:** light non-metal armor, no bows or crossbows, no medium or large shields, and a free Blessing against Wounds for unarmored single-short fighters (Pirate Battle variant).
- **Granted enchantments, states and abilities:** a free Stoneskin for the King (white strip); unlimited Heart of the Swarm; Captains immune to Frozen, Insubstantial and Out of Game; a Cursed Monarch for balance; "Reinforcements!" twice per game; the Chakram inflicts Stopped for 10 s; the snitch is a Sphere of Annihilation; Suppression Bolts are the only thing that can affect the payload monster; artifacts with Cursed, Suppressed or Fragile drawbacks.
- **Game-object rules:** the flag is a "game object" that cannot be destroyed (Plant the Flag); Heavy Object, Slow (Carry the Crate); the Chakram cannot be touched while Out of Game, Insubstantial, Frozen, Stunned or Dead; a carried bomb is dropped harmlessly if the carrier is killed, frozen or stunned (Defend the Forge).
- **Terrain rules:** water you must walk in (Island of Dread); a swamp zone where you must kneel (Hold the Clock); walls that are infinitely high and block line of sight and line of effect (Castle Defense tape walls); a bridge with off-bridge death (Bridge Battle); lava or pits (Carry the Crate variant).
- **Chants and counts as mechanics:** "I capture this point" x5; "I believe in Faeries" x10; "Teleporting 1 ... 30" (audible to 50 ft, slowed); a 30 s destroy count; a 100-count tree hug.

### 4.3 Death, reeves, staffing

- **Death (V8)** `[EG-FT]`: any two Wounds, or a Wound to the torso, is a Death. Dead players put a hand or weapon on or above the head, may not speak to living players, may move to avoid danger, may retrieve their own gear (staying at least 10 ft from living enemies), and may only be affected by dead-specific mechanics (Resurrect, Raise Dead). Taking a death voluntarily (including "jumping into lava or off a bridge") means returning only by respawn, no on-death abilities, losing all enchantments, and no death prevention.
- **Reeves (V8)** `[EG-FT]`: identified by a black-and-white checkered or striped sash, a striped high-visibility tunic or tabard, or a striped Reeve Staff, announced before the game. They are tested by the Guildmaster of Reeves, their word is final during the game, and arguing can mean a penalty or ejection. They should enforce the spirit of the rules.
- **Reeve roles named inside game texts** `[EG-FT]`: Caller Reeve (Assassination/Spy, "only one Reeve should be calling"); Base Reeve recording deaths (Great Goblin Massacre); one reeve per control point (Domination, Ticker: "Reeves or players for control points"); 2 scoring reeves plus 1 field reeve ("You need at least three reeves", Hunger Rush); counter or timekeeper plus at least 2 reeves (Jugging); a reeve who follows the artifact (Boss Room Scramble); "Game Support: Focus on Reeve tasks and time tracking" (Carry the Crate); a reeve playing an NPC (Grampa); a QM who sets random troll abilities (Feed the Trolls); non-combatants holding hoops (Almost Quidditch); and reeves who call the secret Holds (Elfland).
- **Champions:** reeves and Champions build teams `[EG-FT]`. The Champion's Handbook is written for champions `[CH-S]`.

### 4.4 Equipment / props observed `[EG-FT]`

Flagging tape, pylons and cones (lanes, zones, circles, castles); flags and flag stands; bells (a medium shield); a Heavy Object or crate, payloads, the reliquary; foam bombs; balls (foam football, soccer ball, a 12-inch throwie, the dog skull, the troll's head, Treeball); hoops, hula-hoops, baskets, goals (Jugging goals 1 ft diameter, 8-10 in high); tokens (coins, tennis balls, blocks, stuffed animals, "unused throwies", fish tokens, Hydra eggs, troll bait); bins and buckets; a chess clock and 50 ft of rope; bungee cord; jail and Nirvana markers; spellballs (by colour), sashes matching spellball colours, lots of class sashes (EPIC); a white strip (Stoneskin); a yellow Velcro strap as a tail (Snitch); streamers; Hydra garb, elemental props; a hand item and a multicolored spell ball (Three Brothers); suppression bolts; one Axe; a park weapon, shield or staff as an artifact, plus teleport crystals; paper and a hat (Assassin marks); trees as bases or fortresses; an area of water with an island; a timer.

## 5. Logistics metadata

- **Duration and timing** `[EG-FT]`: whole-game time limits of 20 min (Almost Quidditch, Duelling Chargos, Heal-a-Thon, Coin Hunt, Thunderdome), 20-30 min (Tug-of-Warrior), 30 min (Bounty Hunt, Hunger Rush, Seafood, Kill Count, "typically 30 minutes, though longer is certainly possible"), and 10-25 min on the clock (Hold the Clock). Round lengths: 5 min (Hydra), 7 min (Elemental Pyre), 3 x 10 min (League of Legends), 10-15 min (Caravan, Reliquary, The Purge), 15 min (Carry the Crate, The Kings Crown side switch), and 15-30 min (Goblin Massacre). Halves: Trollball plays 20 min with a 3 min halftime side-switch. Some games use secret random intervals (Elfland Holds every 9-11 min). EPIC is "epically long and tiring" and "almost always" time-limited. The V8 snippet for Hold the Location says 30 min `[AW-S]`.
- **Field specs** `[EG-FT]`: Jugging uses a 100 x 50 ft field with a 10 ft circle; Trollball uses 90 x 50 ft with a 4 ft healer corridor; Castle Defense entrances are 7-8 ft wide with the attacker respawn at least 200 ft out; Reliquary attackers start at least 200 ft out and defenders 20 ft outside the Holy Ground; Quidditch has a 10 x 20 ft crease; Faerie Circles are 10 ft; Pirate bridges are at least 5 x 20 ft; Grampa wakes if you are within 20 ft. Terrain needs include trees you can hug (Treehugger), water with an island (Island of Dread), a "specific field setup" (League of Legends), and real walls or forts (Castle Defense).
- **Explanation time:** "If the game can't be explained clearly in the five minutes before the game starts, it might be too complex" `[EG-FT]`. A `briefing_minutes` or complexity field is supported by this.
- **Progressive complexity:** introduce mechanics month by month, building toward a complex game `[EG-FT]`. This supports a campaign or series link.
- **Audience and purpose signals** `[EG-FT]`: teaching (Barrage, Back to Back), competitive league (Phoenix Ball, "competitive, organized play"), sport (Jugging, Trollball), roleplay-heavy (Boss Room Scramble), and kid-friendly mechanics such as tag (Sharks and Minnows) `[GK]`.
- **Design principles** `[EG-FT]`: have a clear objective, keep it simple, don't design games that unbalance teams (use three teams for entrenched-advantage mechanics), remember people came to play Amtgard (avoid pure footraces; put scoring zones near the enemy), be judicious with refreshes, keep people active (avoid repeated lockouts and long sit-outs), and remember the game is going to be played (don't centre one persona's story).

## 6. Variants, lineage, credits, safety

- **Credits and lineage** `[EG-FT]`. "Credited To" values mix:
  - "Amtgard standard" (traditional games: Assassin, Bridge Battle, CTF, Caravan, Castle Defense, Foxtrot, Kill Your Killer, Line Ditch, Regicide, Ring the Bell, Three Man Forever).
  - Persons with titles ("Duke Sir Jabberwock", "Sir Michael Hammer of God", "Victor Bronze, Champion of Everspring Hollow").
  - Person plus kingdom or park ("Finola, Northern Empire"; "Korderellin, Iron Mountains"; "Darkcast (Neverwinter)"; "Gratus Anvil-Thrower ... Goldenvale").
  - Parks or groups ("Siar Geata (park)", "Celestial Kingdom", "Crimsonwood", "Twilight Peak, Northern Empire", "Dor un Avathar / By Night They Dance").
  - Other systems ("Dagorhir" for Ogre; "Rules adapted from Bicolline" for Trollball).
  - Media ("The movie 'Blood of Heroes'" for Jugging).
  - Vague attributions ("Inspired by a random game somewhere on the internet"; "Pungkow, who got it from the internet").
  - Modification chains ("Gratus Anvil-Thrower (Original, below is a modification)"; "Victor Bronze ... Inspired by Cub Brightflame").

  The schema needs **multiple credits with roles** (original author, adapter, variant author, introduced-by), with optional links to kingdoms and parks, plus an external-source field.
- **Variant patterns** `[EG-FT]`: named sub-variants inside one entry (Domination has Eye of the Storm; Line Ditch has Greed is Good; Thunderdome has Thunger-Dome-Games; EPIC has Mini-EPIC; Bridge Battle has Pirate Battle; CTF has Capture and Hold); separate entries that are variants (CTF - Hoarder Variant; Don't Wake Grampa "is a variation of Sharks Vs Minnows"); grouped aliases under one entry ("Foxtrot / Kraken / Sharks and Minnows / Snakes and Rats"); type-dependent variants (Lords and Ladies is called "Warlord" as Ditch); and difficulty tuning (the Healer's Mercy re-injury timer and Soldier ratio; Chess King lives as the round-length dial).
- **Modifiers:** EPIC Battlegame and Assassination/Spy layer onto other games `[EG-FT]`. The schema needs `is_modifier` plus a "compatible base games" relation.
- **Safety** `[EG-FT]`: dead players stay in place only "so long as it remains safe"; balls may be thrown or batted "in a safe manner"; cones can be knocked over with hands or feet only "if done in a safe manner"; goals must be "Amtgard safe"; no active shield bashing (combat rules); the swamp zone stops players clumping around the objective. The AmtWiki snippet notes some parks ban weapons over 4 ft for ringing the bell `[AW-S]`. Heat, terrain hazards and water (Island of Dread) are common local concerns `[GK]`.

## 7. Comparison: other foam-combat systems (snippet only)

- **Dagorhir:** battles are classed as field battles (5-15 min, no healing or resurrection) or woods battles (long, with resurrection and healing, often capture the flag). Bridge and Pass battles were invented there `[DAG-S]`. Ogre is credited to Dagorhir `[EG-FT]`.
- **Belegarth:** the Book of War is about 7 pages; scenarios live in event documents `[DAG-S]`.
- **Bicolline** (Quebec): the source of Trollball `[EG-FT]`.
- **SCA Pennsic war points:** each scenario has a duration, a resurrection mode (unlimited, with timed releases every 3 min) and a point value `[DAG-S]`.
- **NERO:** module-driven, so it fits the Quest end of the spectrum `[GK]`.

---

## 8. Real example battlegames for schema validation

### 8.1 All 68 Easygard battlegames (full text, `[EG-FT]`)

Values are as written on Easygard, shortened with "…" where long. "-" means the field is absent. The Types column is Easygard's tag set (Class / Ditch / Militia).

| # | Name | Types | Teams | Players | Lives | Respawn | Refresh | Objective | Equipment | Credited to |
|---|---|---|---|---|---|---|---|---|---|---|
| E1 | Almost Quidditch | Class/Militia | 2+ | 3+ | Infinite | 25 seconds | None | To fire arrows through opposing Team's hoops | Hoops, bow & arrows or other projectiles | Wunjo |
| E2 | Assassin Game | Class/Ditch/Militia | Free for all | 4+ | 1 | 0 seconds | None | To be the last Assassin standing | - | Amtgard standard |
| E3 | Assassination / Spy | Class/Ditch/Militia | - | - | - | - | - | An add-on to any existing battlegame | - | Sir Guy Kasama / Squire Niveus, Iron Mountains / Westmarch |
| E4 | Barrage | Ditch | Free-for-all | 3+ | 1 | None | None | Quickly teach spell balls, incants and effects | Large number/variety of spell balls | Jondal'ar Silvertongue and Aicean |
| E5 | Back to Back | Ditch/Militia | 2+ | 2 or 4 | 1 each | See below | None | Kill the other team, or survive against multiple waves | - | Finola, Northern Empire |
| E6 | Boss Room Scramble | Class/Ditch/Militia | 2+ | 3-4 per team | Infinite | 15 seconds from last party member death | None | Be the first team to teleport out of the dungeon with an artifact | A park weapon, shield, and/or staff (Recommend only one for park games, two for larger ga… | Ilkay |
| E7 | Bounty Hunt | Class | 2+ | 3+ per team | Infinite | 60 seconds | None | To slay as many monsters as possible | - | Dor un Avathar / By Night They Dance |
| E8 | Bridge Battle | Class/Ditch/Militia | 2 | 2+ per team | Life Pool, Infinite, as desired | Count, on Reset, as desired | None | To kill the other team or reach the other side | Flagging tape or pylons | Amtgard standard |
| E9 | Capture the Capturer | Class/Ditch/Militia | 2+ | 8+ | Infinite | 30 ditch/militia, 60 class | No more than 1 per 2 points scored | Put your opposing team(s) in jail | Something to mark nirvana per team, something to mark jail per team | Inspired by a random game somewhere on the internet |
| E10 | Capture the Flag | Class/Ditch/Militia | 2+ | 2+ per team | Infinite | 60 seconds | Optional (see below) | To capture the opponent's flag | Flags for the teams | Amtgard standard |
| E11 | Capture the Flag - Hoarder Variant | Class/Ditch/Militia | 2+ | 8+ | Infinite | 30 ditch/militia, 60 class | No more than 1 per 2 points scored | Capture the flag, and the resources | 2 flags, about a dozen tennis balls/blocks/other similar sized things to represent resour… | Dorcas |
| E12 | Caravan Battle | Class/Ditch/Militia | 2+ | 3+ per team | Infinite | 60 seconds | None | Move the Caravan as far as possible | Heavy Object | Amtgard standard |
| E13 | Carry The Crate | Class/Ditch/Militia | 2 | 4+ | Infinite | 20 seconds at spawn | None | Carry the Crate to the end point and defend it from the opposing team | Box or crate (Heavy Object, Slow) | Victor Bronze, Champion of Everspring Hollow. Inspired by Cub Brightf… |
| E14 | Castle Defense | Class/Ditch/Militia | 2+ | 3+ per team | Unlimited, Life Pool | 60 seconds | None | To defend the castle for as long as possible | Flag tape or real walls, build a castle | Amtgard standard |
| E15 | Chess | Ditch/Militia | 2 | 5+ per team | Infinite, 1 | 60 seconds where they died | None | To kill the opposing King | White strip for Stoneskin | Duke Sir Jabberwock, Iron Mountains |
| E16 | Coin Hunt | Class/Ditch/Militia | 2+ | 3+ per team | unlimited | 60 seconds | None | Retrieve more coin/treasure tokens than the opposing team | Bins at bases and bins or chests of tokens | Ausric, Northern Empire |
| E17 | Defend the Forge | Class/Ditch/Militia | 2 | 4+ per team | Infinite | 30 seconds. Raiders spawn in the red zone. Guards spawn in the blue z… | None | Raiders want to bomb the forge. Guards want to defend the forge. | A bin (the forge) and a small object (the bomb) | Ilkay |
| E18 | Domination | Class/Ditch/Militia | 2 | 3+ per team | Unlimited | 60 seconds | None | Turn all capture points to your colour, and hold for a predetermined time. | Colored cloth to indicate team captures | Elm the Bold / Ursus MacGroighar / Wunjo, Twilight Peak |
| E19 | Don't Wake Grampa | Class/Ditch/Militia | 2 + A Reeve to be Grampa | 4 minimum | 5 | Respawn at end of round | Up to Reeve | Shatter the enemy team and make it across the line | Cones to mark lines and side boundaries if you want to keep Grampa within an area | Darkcast (Neverwinter) |
| E20 | Duelling Chargos | Class/Ditch/Militia | - | - | - | - | None | To Charge scoring zones more than the opposing Team | Hula-hoops or something for zones | Wunjo |
| E21 | Elemental Pyre | Class/Ditch/Militia | 4 | 8+ | Infinite | 30 seconds from death | None | Steal fuel from competing teams to build your elemental pyre | Four elementals, one of each type, Buckets, Balls | Ilkay |
| E22 | EPIC Battlegame | Class | - | - | - | - | - | Battlegame Modifier | Lots of class sashes | Thalese, Northern Empire |
| E23 | Faerie Circles | Class/Ditch/Militia | 2+ | 3+ per team | Infinite | 60 seconds | None | To close all opposing Faerie Circles | Flagging tape for 10ft Circles | Gratus Anvil-Thrower (Original, below is a modification), Goldenvale |
| E24 | Feed the Trolls | Class | 2+ plus Trolls | 10+ and 1 Troll per 5 players | Unlimited | 60 | None | Kill the Trolls! | Troll Bait, Troll Cave | Wunjo |
| E25 | Foxtrot / Kraken / Sharks and Minnows / Snakes and Rats | Ditch | 4+ | One Predator, other Prey | One per round | See below | None | Predators: To convert all Prey; Prey: To survive as many rounds as possible | Cones, Flagging tape | Amtgard standard |
| E26 | Goblin Bomb | Class/Ditch/Militia | 2 | 3+ per team | Unlimited | 60 second death count, start counting at death, and come alive at Res… | None | To destroy the opposing team's base with one of the provided Bombs | Flagging Tape, foam "Bombs" | Korderellin, Iron Mountains |
| E27 | Heal-a-Thon | Class | 2 | 2+ per team | Infinite | 25 seconds | None | To heal as many stuffed animals as possible | Stuffed animals | Wunjo |
| E28 | Healer's Mercy (aka Ascli's Nightmare) | Class | 3 | See below | 1 or Unlimited, see below | See below | None | For the Healer to save their Charges, or for the Soldiers to stop the Healer | - | Finola, Northern Empire |
| E29 | Hoarders | Class/Ditch/Militia | 2+ | 3+ per team | Infinite | 60 seconds | None | To hoard the most tokens | Hula-hoops or equivalent, tokens (balls, coins, stuffed animals, etc.) | Wunjo |
| E30 | Hoard of the Hyrda | Class | 2 and neutral Hyrda | At least 2 for hydra, then 6-7 for teams | Infinite | 60 | Every 3 points | Collect the Hydra's eggs | Hydra garb, something to mark the Hydra's nest, something to mark each teams' incubators | Dorcas |
| E31 | Hold the Clock | Class/Ditch/Militia | 2 | 7+ | Infinite | 60 | At Reeves discretion | Hold the centre clock | A Chess clock, if possible in a box, 50’ of rope | DorcTristan Garnovichas |
| E32 | Hunger Rush | Class/Militia | 2+ | 4+ Per Team | Unlimited | 60 | 15 Minutes | Collect the most food in the time period | 4-5 objects to represent food (Unused throwies work great) | Darkcast - Neverwinter |
| E33 | Island of Dread | Class | 2 | Any | Attack team, unlimited; Defending team, players x 4 lifepool | Attack team, 60; Defending team, 30 | Per role change | Survival | Area of water with island inside | Pungkow, who got it from the internet |
| E34 | Jugging | Ditch | 2 teams of 5 players each. 1 counter, and at least 2 Reeves… | 5 | 5 lives, refresh after every 100 count | Stun (5), Limb (7), Death (15) | After every 100 count (counts are done in stones) | Score at least 3 points and win by 2 points | Rope or paint for field (100’ x 50’ with a 10’d circle in the middle). Foam dogskull (or … | The movie 'Blood of Heroes', introduced to Amtgard by Sir Rift Gorhan… |
| E35 | Kill Count (30 Minute Battle / Resurrection Game) | Class/Ditch/Militia | 2+ | 3+ per team | Infinite | 60 seconds | None | To kill as many players on the opposing Team as possible | - | Iron Mountains |
| E36 | Kill Your Killer | Ditch | 3+ | Free-for-all | Unlimited | See below | None | To be the last player standing | - | Amtgard standard |
| E37 | King Arthur’s Quidditch | Class/Ditch/Militia | 2 | 8+ | Unlimited | 30-45 seconds depending on number of players, 10 feet behind your tea… | When a player puts the "snitch" through an opposing team’s hoops that… | Be the first team to score 50 points by throwing a ball through opposing team’s hoops | Hoops (3 per side), 1 black spellball, 2 blue spellballs, red streamer, a ball (football,… | Steven Leblanc (Aeon Wulfsbane) |
| E38 | Knock Over The Cone | Class/Ditch/Militia | 6+ | Free-for-all | Unlimited | 30 seconds for ditch/militia, 60 for class | Every 3 points scored, the team with the least points gets a refresh | To knock over your opponents cones | Something to mark nirvana/starting point, 6+ cones (3+ for each team), things to mark ter… | Gymir (Eugene) for game idea, Balbanes for hula hoop varient |
| E39 | League of Legends | Class/Ditch/Militia | 2 | 5+ per team | Infinite | 60 seconds | None | To collect more tokens in the time allotted | Flagging tape, Scoring tokens | Eliah, Northern Empire |
| E40 | Line Ditch (aka "TWO LINES!") | Ditch | 2 | Split between two teams, which change each round | 1 per round | Beginning of each round | None | Suck less, have fun | - | Amtgard standard |
| E41 | Lords and Ladies | Class/Ditch/Militia | 3+ | Special | Unlimited, Special | 60 seconds or instant at base | None | For one Lord or Lady to be the last standing | - | Glen, Wetlands |
| E42 | Magic Armada | Class/Ditch/Militia | 2+ | 4+ per team | Unlimited | 20 Seconds at Death | Normal Refresh Rules | Destroy the enemy Armada! | Spellballs, Sashes matching spellball colours | Indanago and Grin of Evermore Hollow (GP) |
| E43 | Merlin's Ball | Class/Ditch/Militia | 2 | 7 per side plus 1 Snitch | Unlimited | 45 Seconds | None | Score the most points and catch the Snitch to earn an extra 50 points! | 6 Baskets, a foam football, a yellow strap with Velcro for a tail | Steven Leblanc |
| E44 | Mooseball | Class/Ditch/Militia | 2 | 3+ per team | Unlimited | 60 seconds | None | To bring both scoring balls into the opposing team's zone | Flagging tape, scoring items like stuffed animals, pylons, flags | Ausric, Northern Empire |
| E45 | My Life For The Swarm | Class | 2+ | 10+ | Unlimited, Swarm Mother: 5 | 60 | None | Protect your Swarm Mother | None | TJ |
| E46 | Ogre | Ditch | None | 3+ | 1 | None | None | Ditch rules game, be the last one standing | Any melee | Dagorhir |
| E47 | Phoenix Ball | Class | 2 | 6 | Unlimited | 45s death-count that begins immediately on death | At half time | Each team must work to secure the ball and place it into a goal basket on the opposing si… | See full rules | Tyler Salvador |
| E48 | Plant the Flag | Class | 2 | 3+ | Unlimited | Instant at base or 2/3 man forever with large player counts | After a point is scored | Offensive Team wins by planting a flag on a flag stand. Defensive team wins by killing th… | Any melee | Siar Geata (park) |
| E49 | Protect the Reliquary | Class/Ditch/Militia | 2+ | 3+ per team | Infinite | 60 seconds | None | To Defend or Attack the Reliquary | Flagging tape, a heavy object for the Reliquary | Celestial Codex |
| E50 | Regicide | Class/Militia | 2 | 3+ per team | Unlimited, life pool | 60 seconds | None | To kill the opposing team's Captain | - | Amtgard standard |
| E51 | Ring the Bell | Class/Ditch/Militia | 2 | 2+ per team | Infinite | 15+ seconds | None | To ring the opposing Team's bell | Marker for the bell such as a shield | Amtgard standard |
| E52 | Seafood for Dinner | Class/Ditch/Militia | 2 | 3+ per team | Unlimited | 60 seconds | None | To retrieve as much seafood as possible | Flagging tape, tokens for fish, bungee cord or rope | Korderellin, Iron Mountains |
| E53 | Shove Payload | Class | 2 | 3+ per team | Unlimited | 30-60 seconds (depending on player c | Every 30 minutes | Shove the payload into the opposing team's base | Suppression Bolts, Heavy Objects for Payloads | Sidney Phipps |
| E54 | The Axe Game | Ditch | 4+ | 2 players per team | 1 | None | None | Be the last team standing | One Axe | Celestial Kingdom |
| E55 | The Battle for Elfland | Class/Militia | 3 | 3+ per team | Infinite | 60 seconds | None | To capture fortresses | 7 or 8 trees or markers for fortresses | Sir Michael Hammer of God, Iron Mountains |
| E56 | The Great Goblin Massacre | Class/Militia | 2+ | 3+ per team | See below | 20 or 60 seconds | None | To kill as many Goblins as possible | - | Duke Sir Jabberwork, Iron Mountains |
| E57 | The Kings Crown | Class/Militia | 2 | 5+ | Unlimited | 30 seconds | 2+ | Get as much treasure as possible | Water markers, bridge markers, treasure | Valeria Ironscales |
| E58 | The Purge | Militia | 2 | 5+ per team | Infinite | 60 | 1/role switch | Destroy the Points | Tape helps to mark sites. 2 bases. | Dorcas |
| E59 | The Three Brothers | Class | 2 | 4-5 | 3-4 | 30 seconds from death, at base | Reeve's choice | 2 teams with metamagic items, shatter battle | 1 "hand" item, 1 multicolored spell ball | Jondal'ar Silvertongue |
| E60 | Three Man Forever | Class/Ditch/Militia | 12+ | 3 per team | Unlimited | See below | None | To kill all opponents | - | Amtgard standard |
| E61 | Thunderdome | Ditch | Free-for-all | Free for all (3+) | 1 | None | None | To be the last person standing | - | Twilight Peak, Northern Empire |
| E62 | Ticker | Class/Ditch/Militia | 2 | 3+ per team | Unlimited | 60 seconds | None | Capture Control Points which yield points | Reeves or players for control points | Ausric, Northern Empire |
| E63 | Treeball | Class/Ditch/Militia | 2 | 3+ per team | Unlimited | 60 seconds | None | To touch the Treeball to the opposing Team's tree | Foam or other ball to be a Treeball | Crimsonwood |
| E64 | Treehugger | Ditch/Militia | 2 | 3+ per team | Unlimited | 50 seconds | None | To hug the other team's tree to death | - | Akira "Tonbo" Kitsume / Olok Blackstar, Neverwinter |
| E65 | Trollball | Ditch | 2 | 10 players and 2 healer/team | Unlimited | See rules | None | Scoring points with a trolls head | Troll's Head, markers for field, short swords | Rules adapted from Bicolline, by AJJRO, edited for Amtgard by Odereus |
| E66 | Tug-of-War | Class/Ditch/Militia | 2 | 3+ per team | Unlimited | 60 seconds | None | Hold all three Control Points for 30 seconds | Flagging tape to create control points | Wunjo |
| E67 | Tug-of-Warrior | Class/Ditch/Militia | 2 | 2+ per team | Infinite | 60 | None | To move the Object to score points | Heavy object, Hula hoops or equivalent | Twilight Peak, Northern Empire |
| E68 | Ultimate Chakram | Class/Ditch/Militia | 2 | 5+ per team | Infinite | 15 | Every Three Points (If playing with Class rules) | To move the Object to score points | Timer or device to track time, One strike-legal throwie/spell ball 12" in diameter, >50' … | Niall Rook, Felfrost |

### 8.2 Games known only from non-Easygard sources (snippet only)

| Name | Teams | Players | Type(s) | Lives | Respawn | Refresh | Objective / Win | Props | Source |
|---|---|---|---|---|---|---|---|---|---|
| Ditching | 2 | 4+ (CH "Ditch Battle", melee only) | Ditch, Militia | 1 | Start of next round at base | n/a | Eliminate the other team; start in lines just out of melee range | Line marker | `[AW-S][CH-S]` (cf. Line Ditch E40) |
| Capture the Flag (AmtWiki version) | 2+ | 5+ per team | All | Unlimited | Instant at base | Every 45 min | First to 3 | Flags | `[AW-S]` (contrast E10) |
| Ring the Bell (AmtWiki version) | 2 | 3+ per team | No classes | Unlimited | Start of round at base | n/a | First to 3; some parks ban weapons over 4 ft for ringing | 2 bells | `[AW-S]` (contrast E51) |
| Very Heavy Object | 2 | 3+ per team | Not given | Unlimited | Groups of 2+ at base | Every 30 min | Hold the object at the enemy base for 5 s; first to 3 | Heavy object | `[AW-S]` |
| Hold the Location | 3+ | 5+ per team | Not given | Unlimited | Instant at base | Not given | Most hold time (10 s minimum to earn credit), about 30 min | Marker, timer | `[AW-S]` |
| Castle Defense (AmtWiki version) | 3 | Not given | Class | Attackers unlimited; defenders pool | Attackers in groups of 3+; defenders instant | Per rotation (V8 snippet) | Longest hold | Castle | `[AW-S][V8-S]` (contrast E14) |
| Mutual Annihilation / Shatter Battle | 2 | Not given | Not given | Individual pool (alt: team pool) | 150 s then base | Per team at half pool | Shatter the enemy team | None | `[AW-S]` |
| Sharks & Minnows (AmtWiki) | 1 vs. many | Not given | Not given | Unlimited | Converted to Shark | n/a | Last minnow; that player starts the next round as Shark | Lines | `[AW-S]` (cf. E25) |
| Tavern Brawl | FFA | Not given | Not given | Unlimited | 60 count | Not given | Brawl with improvised items | Improvised items | `[AW-S]` |
| Flying Dutchman | Pirates vs. villagers | Not given | Scenario | Variable by side | Variable | Not given | Scenario | Not given | `[AW-S]` |
| King of the Bell | Teams | 5-40 | Full-class, Militia | Cycle/reset | Not given | Not given | 1 point per 10 s holding the bell; 120-count | 1 bell; 1 reeve | `[CH-S]` (origin: Amtgard Traditional) |
| King of the Hill | Teams with a king | 3+ | Practice | Not given | A killed king is not removed | Not given | Hold the hill | Zone | `[EH-S][DZ-S]` |
| Amtrisk | Many factions | Large | Campaign meta | Per battle | Per battle | n/a | Conquer map territories | Map | `[AW-S]` |
| V9 troll scenario example | 6v6 plus NPC | 13 | Scenario Battlegame | Not given | Not given | Not given | The NPC troll can be bribed | Costume | `[V9-S]` |

That makes **82 distinct entries in total (68 full text plus 14 snippet-only)**. They exercise every taxonomy branch below.

---

## 9. Proposed consolidated attribute taxonomy (revised)

Design principle: Easygard shows that **every quantitative field is sometimes free text** ("See below", "as desired", "30 ditch/militia, 60 class"). Each structured field should therefore pair with `*_note` text, and an overall `display_override` allows verbatim display.

### 9.1 Core entity: `battlegame`

| Field | Type | Notes / enum values |
|---|---|---|
| id, slug | key | |
| name | text | |
| aliases | text[] | "TWO LINES!", "Ascli's Nightmare", "30 Minute Battle", "Warlord" |
| objective_summary | short text | The Easygard "Objective" one-liner (required) |
| description | rich text | The full rules |
| flavor_text | rich text | Story intro (Boss Room Scramble) |
| rules_version | enum | `v6`, `v7`, `v8`, `v8_6`, `v9_playtest`, `system_agnostic` |
| game_types_supported | enum[] | `ditch`, `militia`, `class` (= full_class), `full_class_no_magic`, `scenario`, `team_quest`, `adventure_quest`, `sandbox_roleplay`, `tournament_duel`, `sport_league`, `other`, `all` |
| type_specific_rules | child (type, rule text) | e.g. respawn "30 ditch/militia, 60 class"; Lords and Ladies "Warlord" as Ditch |
| is_modifier | bool | EPIC, Assassination/Spy |
| compatible_base_games | relation | For modifiers |
| objective_types | enum[] | `elimination`, `last_player_standing`, `kill_count`, `vip_assassination`, `capture_flag`, `plant_deliver`, `payload_distance`, `strike_target`, `control_points`, `timed_hold`, `defend_structure`, `collect_tokens`, `capture_players_jail`, `ball_sport`, `escape_extraction`, `crossing_survival`, `pve_rescue`, `infection_conversion`, `skill_drill`, `territory_campaign`, `storyline_quest`, `brawl`, `no_winner_practice` |
| win_condition | rich text | |
| win_metric | enum | `points`, `points_time_limit`, `hold_time`, `defense_time`, `kills`, `survivors`, `last_standing`, `distance`, `tokens`, `objectives_completed`, `none` |
| win_score_target / win_margin | int / int | e.g. Quidditch 50; Jugging 3 with margin 2 |
| time_limit_minutes / time_limit_range | int / range | e.g. 20; 10-25 |
| round_structure | enum | `single_continuous`, `rounds_until_elimination`, `timed_rounds`, `halves`, `role_rotation`, `best_of_n`, `repeat_as_necessary`, `campaign` |
| round_length_minutes (range) / rounds_count | | 5, 7, 10-15, 3 x 10 |
| round_reset_rule | enum | `none`, `positions_reset_only` (Ring the Bell: "not a Refresh"), `positions_and_refresh`, `full_reset`, `hold_called` |
| secret_timing | bool + text | Elfland's hidden 9-11 min Holds |
| tie_breaker / end_if_stalled | text | Kill Your Killer "set a time limit"; Island of Dread counts remaining pool |
| briefing_minutes | int | Easygard's 5-minute explanation rule |
| complexity | 1-5 | |

### 9.2 Credits and lineage

- child `battlegame_credit`: `person_name`, `person_title`, `player_id` (FK to ORK), `kingdom_id`, `park_id`, `group_text`, `role` ∈ {`original_author`, `adapter`, `modifier`, `variant_author`, `introduced_by`, `inspired_by`, `editor`}
- `origin_kind` ∈ {`amtgard_standard`, `person`, `park`, `kingdom`, `other_larp` (Dagorhir, Bicolline, Belegarth), `media` (film, books, sports), `internet_unknown`, `unknown`}
- `external_origin_text`
- `parent_game_id` (FK to self), `relationship` ∈ {`variant_of`, `inspired_by`, `alias_group`, `sport_adaptation`}
- child `battlegame_variant` (for in-entry variants): name, credit, changed_fields (json), text

### 9.3 Teams, roles, players

- `team_structure` ∈ {`free_for_all`, `two_team`, `multi_team`, `many_small_teams`, `asymmetric_attack_defense`, `vip`, `predator_prey`, `pve_roles`, `dynamic_switching`, `cooperative`}
- `team_count_min/max` (FFA = 0), `team_size_fixed` (2, 3, 5)
- `team_formation_suggested` ∈ {`reeve_balanced`, `squads_balanced`, `quick_assignment`, `captains_traditional`, `captains_backwards`, `captains_to_and_fro`, `cup_of_unbalancing`, `zack_morris`, `fixed_by_scenario`, `by_company`, `random`}
- `team_switching` ∈ {`none`, `on_death_to_killer` (Lords and Ladies), `on_code_word` (Spy), `winner_first_dead` (Line Ditch), `converted_on_death` (Foxtrot), `winner_vip_swaps` (Chess)}
- `role_rotation` ∈ {`none`, `per_round`, `per_timed_period`, `on_score`}
- `players_min`, `players_max`, `players_ideal`, `player_count_basis` ∈ {`total`, `per_team`, `per_role`}, `alternates_allowed` (Jugging: 1)
- child **`battlegame_role`**: name (Captain, King, Swarm Mother, Lord/Lady, Secret Agent, Peasant, Predator, Prey, Tentacle, Shark, Healer, Soldier, Victim, Troll, Hydra, Goblin, Orc, Ogre, Snitch, Quick, Purifier, Raider, Guard, Attacker, Defender, Grampa); `filled_by` ∈ {`player`, `reeve`, `npc_volunteer`, `non_combatant`}; `count` / `ratio` ("1 per 5 players", "at least 1 Soldier per Healer", "5 Victims"); `class_rule`, `weapon_rule`, `lives_override`, `respawn_override`, `point_value` (Captain 20, Orc 4), `granted_abilities`, `immunities`, `special_rules`

### 9.4 Lives, death, respawn, refresh

- `lives_mode` ∈ {`unlimited`, `single`, `single_per_round`, `fixed_per_player`, `team_pool`, `role_specific`, `per_class_cycle` (EPIC), `as_desired`, `custom`}
- `lives_count`, `team_pool_formula` ("2 x players", "players x 4", "2-5 x players"), `pool_loss_events` ("wipe = -4")
- `out_state_term` ("Shattered"), `shattered_fallback` ("returns as Peasant with infinite lives")
- `respawn_trigger` ∈ {`instant`, `count`, `count_by_hit_severity`, `next_round`, `on_reset`, `group_size`, `timed_wave`, `killer_killed`, `leader_event`, `objective_event`, `prison_rescue`, `none`}
- `respawn_count_seconds` (or by type, or a range), `respawn_count_start` ∈ {`at_death`, `on_arrival_at_nirvana`, `after_last_party_death`}
- `respawn_location` ∈ {`base`, `respawn_zone`, `where_died`, `behind_goal`, `on_vip`, `nirvana_then_base`, `jail`, `start_line`}
- `voluntary_delay_allowed` (bool, Castle Defense)
- `dead_zone` ∈ {`nirvana`, `dead_zone`, `in_place`, `jail`, `separate_area_in_base`}
- `alive_call` ("Alive!")
- `refresh_trigger` ∈ {`none`, `optional`, `standard_rules`, `reeve_discretion`, `interval_minutes`, `half_time`, `per_point_scored`, `every_n_points`, `catch_up_losing_team`, `per_role_change`, `count_interval`, `on_special_event`, `vouchers`}
- `refresh_value`, `refresh_scope` ∈ {`all`, `scoring_team`, `losing_team`, `per_team_threshold`}, `refresh_cap` ("no more than 1 per 2 points")
- `healing_rule` ∈ {`rules_default`, `none`, `ground_weapon_count` (Chess 30 count), `healer_corridor` (Trollball), `class_only`, `custom`}

### 9.5 Restrictions and scenario mechanics

- `classes_mode` ∈ {`none`, `all`, `restricted`, `forced_single`, `per_role`, `monster_allowed`}; child `class_rule` (class, allow/deny/require, level cap, per-team cap)
- `weapon_rule` (enum + text) ∈ {`any`, `any_melee`, `single_short`, `short_only`, `fixed_loadout`, `positional_loadout`, `improvised`}
- `armor_rule`, `shield_rule`, `projectiles_allowed`, `siege_allowed` (e.g. Pirate Battle: light non-metal armor, no medium/large shields, no bows)
- child `game_object`: name (flag, bomb, crate, Chakram, dog skull, artifact, reliquary, payload, snitch); `indestructible`; `heavy`/`slow`; `who_can_touch`; `states_inflicted`; `drop_rule`
- child `zone`: name (base, Nirvana, jail, castle, holy ground, swamp, water, bridge, crease, village, scoring zone, control point); `effect`; `dimensions`
- child `chant_or_count`: text, repetitions, effect ("I capture this point" x5)
- child `granted_ability` / `magic_item`: holder, effect, uses (e.g. "Reinforcements!" x2 per game)

### 9.6 Field and logistics

- `battle_category` ∈ {`open_field`, `woods`, `bridge_pass`, `castle_structure`, `water_feature`, `sport_pitch`, `indoor`, `mixed`}
- `field_dimensions` (e.g. 100 x 50 ft), `field_requirements` ("trees you can hug", "area of water with island"), `diagram`
- child `battlegame_prop`: name, quantity (or a formula like "3 per side", "1 per team", "5-7"), required/optional, substitutes ("unused throwies work great")
- `setup_effort` ∈ {`none`, `minimal`, `moderate`, `heavy`}, `setup_minutes`, `typical_duration_minutes`
- `reeves_min`, `reeves_recommended`; child `staff_role` ∈ {`head_reeve`, `field_reeve`, `base_reeve`, `scoring_reeve`, `caller_reeve`, `control_point_reeve`, `timekeeper_counter`, `npc_reeve`, `quest_master`, `non_combatant_helper`, `game_support`}
- `physical_intensity` 1-5, `running_heavy` (bool, the footrace warning), `roleplay_level`, `audience` ∈ {`newcomer`, `youth`, `all_ages`, `veteran`, `competitive`, `teaching`}
- `purpose_tags` ∈ {`practice`, `teaching_drill`, `warm_up`, `casual`, `competitive`, `league`, `tournament`, `quest`, `war_event`, `campaign_meta`, `novelty`, `filler`}

### 9.7 Safety, balance, meta

- `safety_notes`, `balance_notes` (e.g. the Regicide resurrection exploit; Mass Healing trivialising Healer's Mercy; equal player counts in Almost Quidditch variants), `difficulty_tuning_knobs` (the Healer's Mercy re-injury timer, the King's lives)
- `tags`, child `sources` (url, title, accessed date, verification ∈ {`full_text`, `snippet`, `oral`})
- `status`, timestamps
- optional child **`battlegame_run`**: date, park/event, attendance link, player count, reeves, teams formed via, outcome or score, duration, rating, notes

### 9.8 Fields seen on real pages that revision 1's taxonomy did not cover

These are now added above:
1. **Credited To with multiple people and roles**, plus non-person origins (film, other LARPs, "the internet").
2. **Type-specific values inside one field** (respawn by Ditch/Militia vs. Class).
3. **Role-specific lives, respawn and point values** (Captain 20 points, Orc 4, Orc respawn 80 s).
4. **Respawn by hit severity** (Jugging: Stun, Limb, Death).
5. **Respawn timing anchor** (at death, from the last party member's death).
6. **Event-triggered respawn** (killer killed, Lord "Reinforcements!", three dead gather).
7. **Refresh scope and caps** (scoring team only, losing team catch-up, max 1 per 2 points).
8. **Round reset that is not a refresh.**
9. **Team switching rules.**
10. **Role rotation.**
11. **Modifier games** and compatibility.
12. **Game objects** with state rules.
13. **Zones** with terrain effects.
14. **Chants and counts.**
15. **Secret or random timing** (Elfland Holds).
16. **Win margin** (win by 2).
17. **Alternates.**
18. **Staff roles** beyond the reeve count (caller, scoring, base, timekeeper, NPC reeve, QM, non-combatant helpers).
19. **Prop quantity formulas and substitutes.**
20. **Field dimensions and required terrain.**
21. **Difficulty tuning knobs.**
22. **Briefing time.**
23. **Per-class life cycles** (EPIC).
24. **External rules ownership** (Phoenix Ball's rules are maintained off-site and updated yearly; needs `external_rules_url` and `rules_maintainer`).

---

## 10. Feature opportunities from how battlegames are actually run and played

Each idea names the source or game that motivated it.

### 10.1 Choosing a game (headcount, class mix, site)

1. **"What can we play right now?" picker.** Inputs: today's sign-in count from ORK attendance, the number of reeves present, game types wanted (Ditch/Militia/Class), and site features (trees, water, a fort, open field). It filters on `players_min`/`player_count_basis`, `reeves_min`, `field_requirements` and `setup_effort`. *Motivation:* Easygard's "Players: 3+ per team" vs. "10+" vs. "Free for all" fields; Treehugger needs huggable trees, Island of Dread needs water, Castle Defense wants real walls; Hunger Rush needs at least 3 reeves `[EG-FT]`.
2. **Class-mix warnings.** Given the classes signed in, flag games that a class mix breaks. Examples: Regicide with one-sided resurrection ("very unbalanced if one team has the ability to repeatedly resurrect their King"), Healer's Mercy with a high-level Healer holding Mass Healing, and Almost Quidditch variants where one team has more potential scorers `[EG-FT]`.
3. **Forced-class games prompt.** When a game forces a class (all Archer, Healers only, all Assassin), show how many attendees can play it at what level, using ORK class levels `[EG-FT Almost Quidditch, Heal-a-Thon, Thunderdome variant]`.
4. **Big-headcount mode.** Above about 40 players, suggest squad-based balancing and games that scale (Plant the Flag switches to "2/3 man forever with large player counts"; Kill Your Killer "will almost inevitably not end" at size, so force a time limit) `[EG-FT]`.

### 10.2 Team balancing

5. **Team balancer that uses ORK data.** Balance by headcount, class "type" (Combat / Skirmish / Spellcasting as Easygard defines them), summed class levels, and optional reeve-entered skill and equipment tags (bows, polearms, 6-point armor, shields). It would also keep companies and belted families apart. This follows Easygard's balancing checklist line by line, including "Teamwork is OP" and its notes on hard and soft counters `[EG-FT Balancing Battlegames]`.
6. **Squad balancer** for large games, with a granularity meter ("at least 10 squads per team" rule of thumb; 2-3 person squads for teams up to 30, 5+ for 50) `[EG-FT Balancing Large Teams]`.
7. **Alternative team-formation methods**, run on screen: Quick Assignment, Captains (Traditional / Backwards / To-and-Fro with prompts), the Cup of Unbalancing (random tokens), and Zack Morris (one captain splits, the other picks). Each logs which method was used to the play record `[EG-FT Other Balancing Options]`.
8. **Rebalance between rounds.** Suggest rule-driven swaps (the Line Ditch winner's first dead player switches; Chess moves the winning King; Plant the Flag's winner loses its decisive player or the stand moves 3 ft) `[EG-FT]`.

### 10.3 Explaining rules fast

9. **"Five-minute briefing" card.** Auto-generate a large-type card from the structured fields: objective one-liner, lives, respawn, refresh, win condition, special zones and chants. Warn if the briefing has more than N rules. *Motivation:* "If the game can't be explained clearly in the five minutes before the game starts, it might be too complex" `[EG-FT Building]`; Easygard's objective-first template.
10. **Type-aware rendering.** Show the respawn or refresh value for the type being played (e.g. "60 s" when Class is selected for Capture the Capturer, "30 s" for Ditch) `[EG-FT "30 ditch/militia, 60 class"]`.
11. **Field-layout diagrams** with dimensions (Jugging 100 x 50 ft and a 10 ft circle; Trollball's healer corridor; Castle Defense's 200 ft attacker spawn and 7-8 ft entrances; Quidditch crease). These would be printable and shareable `[EG-FT]`.

### 10.4 Running the game (reeve and PM tooling)

12. **Game-day timer console.** Configurable per game: game clock, round clock, halves (Trollball 20 min with a 3 min break), hidden random events (Elfland Holds every 9-11 min, known only to reeves), refresh triggers (every 15 or 30 min, at half time, per N points), and Domination's countdown when all points are held (15 or 30 s). Audible alerts on a phone `[EG-FT]`.
13. **Life-pool and death tracker.** A tap counter per team pool and per role: the Castle Defense defender pool at 2 x players; the Island of Dread wipe penalty of -4; Regicide Captain lives; Swarm Mother lives; Goblin deaths recorded by the Base Reeve for scoring; EPIC's 4 lives per class across 10 classes `[EG-FT]`. It shows "Shattered" status.
14. **Scoreboard with game-specific scoring.** Points per event, so a Captain kill scores 20 and an Orc kill 4; a snitch catch is +50 (Merlin's Ball); Almost Quidditch has 1 point per arrow and 2 for a specialty arrow; Jugging plays to 3 with a margin of 2; Ticker accrues points over time; Hold the Clock uses accumulated time. It records who scored, so ORK can show stats `[EG-FT]`.
15. **Refresh-voucher ledger.** Track vouchers per team (e.g. one per two players in a 2-hour game), the "no more than 1 per 2 points" cap, and the losing-team catch-up refresh `[EG-FT Building, Capture the Capturer, Knock Over The Cone]`.
16. **Multi-reeve role assignment.** Assign reeves to roles named in the write-up (control-point reeves for Domination, 2 scoring reeves plus 1 field reeve for Hunger Rush, the Caller Reeve for Spy, a timekeeper for Jugging, the NPC reeve for Grampa), and credit reeving in ORK `[EG-FT]`.
17. **Secret-assignment helper.** Randomly and privately deal Assassin "Marks", Spy code words (in equal counts per team), and Lords' Secret Agents to phones. This removes the paper-in-hat step `[EG-FT Assassin Game, Assassination/Spy, Lords and Ladies]`.

### 10.5 Setup and props

18. **Prop checklist and park prop inventory.** Per-game prop list with quantities and substitutes ("unused throwies work great"; "a medium sized shield" as the bell), matched against the park's or kingdom's shared kit (cones, flagging tape, chess clock, hula-hoops, foam balls, stuffed animals). Show "can run with what we own" and generate a "bring list" `[EG-FT Equipment field, present in 55/68 entries]`.
19. **Setup-effort and time estimates**, with sorting for "low setup" games on short park days `[EH-S Setup Effort; EG-FT]`.

### 10.6 Adapting, varying, crediting

20. **Variant builder (fork a game).** Copy a game and change only the fields that differ (lives, respawn, types, weapons). Credit the original and the modifier as separate credits, and show a lineage tree. *Motivation:* named variants everywhere (Capture and Hold, Greed is Good, Eye of the Storm, Mini-EPIC, Pirate Battle, Hoarder CTF, Don't Wake Grampa as a Sharks and Minnows variant) and "Original, below is a modification" credits `[EG-FT]`.
21. **Difficulty knobs as sliders.** Expose a game's tuning parameters (Healer's Mercy re-injury time and Soldier ratio; Chess King lives as the round-length control; Castle Defense entrance count) `[EG-FT]`.
22. **Modifier stacking.** Apply EPIC or Assassination/Spy onto a base game; the briefing card merges their rules `[EG-FT]`.
23. **Credits linked to ORK player and park records**, with kingdom attribution and a "games designed by" list on a player's profile. *Motivation:* "Credited To" appears on 68/68 entries, often as name plus kingdom or park `[EG-FT]`.
24. **Easygard-compatible import and export.** Easygard asks for submissions by email in a fixed field set; ORK could export to that format and import the same fields `[EG-FT Submitting a Battlegame]`.

### 10.7 Newcomer onboarding

25. **Newcomer-friendly filter and a "first day" playlist.** Favour unlimited lives and short respawns; avoid Personal Life Pool games ("newer players... Shattered out of games early ... as long as a half hour", which is "boring and discouraging"). Include teaching games (Barrage for spellballs; Back to Back for teamwork) `[EG-FT]`.
26. **Glossary pop-ups** for Nirvana, Shattered, Refresh, Lay-On, Hold and "Alive!" inside the rules text `[EG-FT, V9-S]`.
27. **Progressive campaign planner.** Schedule a mechanic introduced each month, building to a complex game. *Motivation:* "Try running simple games over a month to introduce players at your field to a game mechanic, and then add another the next month" `[EG-FT Building]`.

### 10.8 Safety and accessibility

28. **Safety flags per game** (water, bridges, footraces, ball contact, hands-and-feet cone knocking), with required pre-game notes; also "remains where died only if safe" reminders `[EG-FT]`.
29. **Accessibility and physicality ratings** (running-heavy vs. stationary; kneel-in-swamp zones; walk-in-water) so PMs can pick games for mixed-mobility groups. *Motivation:* the Easygard warning that grab-from-centre games "devolve into simply who gets balanced the faster runner"; the Hold the Clock swamp kneeling rule `[EG-FT]`.
30. **"Keep people active" score.** Estimate the expected sit-out time from lives mode, respawn length and lockout mechanics, and warn designers. *Motivation:* the "Keep People Active" principle `[EG-FT]`.

### 10.9 Sequencing (game day, tournament, quest night)

31. **Game-day run sheet.** Order games by warm-up, then main, then filler. Respect the "about one refresh per hour" pacing guidance and mix physical intensity. Log each game played to `battlegame_run` with outcome, headcount and rating, then surface "most-played at this park" lists `[EG-FT Building]`.
32. **Rotation scheduler** for role-rotation games (Castle Defense, Great Goblin Massacre, The Kings Crown, Island of Dread) with timed turns and cumulative results per team `[EG-FT]`.
33. **League or tournament mode** for sport-style games (Phoenix Ball, Jugging, Trollball): rosters (Jugging has 5 + 1 alternate), match records, standings, and a link to externally maintained rulesets that are updated yearly `[EG-FT Phoenix Ball, Jugging, Trollball]`.
34. **Quest-night planner** for Scenario and Adventure Quest modes: NPC roles, magic items or artifacts (Boss Room Scramble stat blocks) and the Quest Master role. *Motivation:* V9 mode definitions `[V9-S]`; Boss Room Scramble and Feed the Trolls (QM) `[EG-FT]`.
35. **Post-game feedback and balance log.** Capture "was it balanced?" per run, which feeds the balancer. *Motivation:* "take notes, and reflect on the choices you made after the game" `[EG-FT Balancing]`.

---

## 11. Sources

### 11.1 Read in full (revision 2)

- Easygard V8 battlegame index: https://www.easygard.ca/battlegames/all
- Easygard alphabetical game pages (68 games): https://www.easygard.ca/battlegamesby/a … https://www.easygard.ca/battlegamesby/u (letters n, q, v-z are empty)
- Easygard battlegame manual (Balancing Battlegames, Balancing Large Teams, Other Balancing Options, Building Battlegames, Submitting a Battlegame): https://www.easygard.ca/battlegames/
- Easygard Reeves: https://www.easygard.ca/reeves/
- Easygard Combat (Death section): https://www.easygard.ca/combat/
- Easygard Phoenix Ball (points to phoenixleague.net; not fetched): https://www.easygard.ca/phoenixball/

### 11.2 Snippet only (allowlisted but blocked by a Cloudflare challenge)

- AmtWiki: Battlegames https://wiki.amtgard.com/Battlegames ; Battlegame Examples https://wiki.amtgard.com/Battlegame_Examples ; Battlegame Components https://wiki.apps.amtgard.com/Battlegame_Components ; Battlegame 7.2 https://wiki.amtgard.com/Battlegame_7.2 ; Battlegames 7.5 https://wiki.amtgard.com/index.php/Battlegames_7.5 ; Capture the Flag https://wiki.amtgard.com/Capture_the_Flag ; Ring the Bell https://wiki.amtgard.com/Ring_the_Bell ; Very Heavy Object https://wiki.amtgard.com/index.php/Very_Heavy_Object ; Mutual Annihilation https://wiki.amtgard.com/amtwiki/index.php/Mutual_Annihilation ; Sharks & Minnows https://wiki.amtgard.com/Sharks_&_Minnows ; Tavern Brawl https://wiki.amtgard.com/Tavern_Brawl ; Flying Dutchman https://wiki.amtgard.com/Flying_Dutchman ; Amtrisk https://wiki.amtgard.com/Amtrisk ; PhoenixLeague Rules https://wiki.amtgard.com/PhoenixLeague:Rules ; Sir Gorin's Book of War https://wiki.amtgard.com/Sir_Gorin's_Book_of_War ; Reeve https://wiki.amtgard.com/Reeve ; Playing in Battlegames Made Easy https://wiki.amtgard.com/Playing_in_Battlegames_Made_Easy ; V8 Made Easy https://wiki.amtgard.com/V8_Made_Easy
- AmtWiki V9: Game Modes https://wiki.amtgard.com/V9:_Game_Modes ; Combat Activities https://wiki.amtgard.com/V9:_Combat_Activities ; Life Limits https://wiki.amtgard.com/V9:_Life_Limits ; Death https://wiki.amtgard.com/V9:_Death ; Rules Authorities https://wiki.amtgard.com/V9:_Rules_Authorities ; Adventure Quest https://wiki.amtgard.com/index.php/V9:_Adventure_Quest ; Keywords https://wiki.amtgard.com/index.php/V9:_Keywords ; Safety https://wiki.amtgard.com/V9:_Safety ; Playtest Rules https://wiki.amtgard.com/V9_ROP

### 11.3 Snippet only (not on the allowlist)

- V9 development wiki: https://v9team.com/w/V9:Full_Ruleset
- A Champion's Handbook: https://caamtgard.com/docs/docs/champ_handbook_v1.pdf ; https://caamtgard.com/events/sites/default/files/champ_handbook_v1.pdf
- Amtgard Essentials champion doc: https://amtgard-eh.com/gallery/Archives/AmtgardEssentials/champion_doc.pdf ; EH forum: https://amtgard-eh.com/forums/viewtopic.php?f=17&t=699
- dzucker Battlegames.pdf: http://dzucker.com/amtgard/Battlegames.pdf
- Rules of Play V8.5.3: https://caamtgard.com/docs/docs/Amtgard%20Rules%20of%20Play%20V8.5.3%20(Saucy).pdf ; V8.6.2 (Scribd): https://www.scribd.com/document/789859064/Amtgard-Rules-of-Play-V8-6-2-Sappy-Two ; V8.5.3 (Scribd): https://www.scribd.com/document/754658707/Amtgard-Rules-of-Play-V8-5-3-Saucy ; 8.0 (Scribd): https://www.scribd.com/document/430150969/amtgard-rules-of-play-8-0-pdf ; Old Guard Battle Games: https://www.scribd.com/document/645118348/amtgard-Old-Guard-Battle-Games
- Official amtgard.com rules PDF: https://www.amtgard.com/_files/ugd/927b50_c6130585b385444b9a979ed3324799bb.pdf
- Older rulebooks: https://alonatwotrees.com/library/handbooks/amtgardrules.pdf ; https://amtgard-eh.com/gallery/Archives/AmtgardRulebooks/amt7_6_2010-08-24.pdf
- Baelnorn, Dusk Hollow Ditching: https://baelnorn.com/dusk-hollow-ditching
- Wikipedia, Amtgard: https://en.wikipedia.org/wiki/Amtgard
- Dagorhir: https://dagorhir.com/about/history/ ; https://www.dagorhir.org/rules/handbook.htm
- Belegarth: https://www.belegarth.com/belegarth-events/war-2023 ; http://cravengames.com/battle-reports/belegarths-battle-for-the-ring-vi-set-to-rule-them-all-january-17-20.html
- Pennsic 52 (SCA): https://www.pennsicwar.org/wp-content/uploads/2025/06/Pennsic-52-Martial-War-Points.pdf
- Phoenix League (named by Easygard, not fetched): www.phoenixleague.net

### 11.4 Reachability log

- **www.easygard.ca:** reachable over HTTPS through the proxy (curl) once allowlisted. The WebFetch tool still fails DNS for it.
- **wiki.amtgard.com:** allowlisted, but returns HTTP 403 with a Cloudflare managed challenge (`cf-mitigated: challenge`); WebFetch fails DNS. I did not try to get past the challenge. A human-exported copy, an AmtWiki API key, or a mirror would be needed.
- **Not on the allowlist:** www.amtgard.com, caamtgard.com, amtgard-eh.com, dzucker.com, scribd.com, phoenixleague.net and the Dagorhir/Belegarth sites.
