# Amtgard Battlegame Structure: Research Reference

Date: 2026-12-14
Purpose: Understand how Amtgard battlegames are designed, written up and run, so a database/UI can capture their metadata.

## 0. Method and source caveats

- **Network:** direct page fetches were blocked by the session's network allowlist for `wiki.amtgard.com`, `www.amtgard.com` and `www.easygard.ca`, so no page could be read in full. (I stopped trying other hosts after those three failed the same way.) The findings below come from search-engine extracts of those pages and of the PDFs listed in section 10. Each fact is tagged with its source.
- **Tags:** `[AW]` AmtWiki, `[V9]` AmtWiki V9 playtest rules, `[V8]` Rules of Play V8.x (rulebook PDFs and Scribd copies), `[EG]` Easygard battlegame library, `[CH]` A Champion's Handbook (CA Amtgard), `[DZ]` dzucker.com Battlegames.pdf, `[EH]` Emerald Hills "Amtgard Essentials" champion doc, `[OLD]` Handbook on the Rules of Play 6.x, `[DAG]` Dagorhir/Belegarth sources, `[GK]` general Amtgard community knowledge that I did not confirm against a fetched source in this session. Check `[GK]` items before relying on them.
- **Rules versions:** V8 (8.6.x, "Sappy") is the current official Rules of Play. V9 is an open-alpha playtest (9A.6.240209, Feb 2024) published only as AmtWiki pages. A schema should store a `rules_version` field rather than hard-code either one.
- **Conflicts between sources:** these are common. For example, AmtWiki's Mutual Annihilation pages disagree on whether the life pool is individual or team-wide, and the two Champion's Handbook copies give different player ranges. The schema should allow variants rather than force a single "canonical" value.

---

## 1. Anatomy of a battlegame write-up

### 1.1 What the collections actually use

| Collection | Fields observed |
|---|---|
| AmtWiki per-game pages `[AW]` | Title, short description, **Teams**, **Lives**, **Respawn**, **Players** (e.g. "3+ per team"), **Refresh**, **Types Best Supported** (Ditch / Militia / Full-Class / All), **Objective**, **Scenario Rules**, variants or notes (e.g. "some parks ban weapons over four feet for ringing the bell"). |
| AmtWiki "Battlegame Components" `[AW]` | Says a battlegame is made of interchangeable components: **Lives, Respawn, Base, Game Type, Teams, Objectives, Refresh**, to be "mixed and matched". |
| Easygard library `[EG]` | **Objective, Teams, Lives, Respawn, Refresh, Players, Equipment** ("Any special items needed?" on the submission form), game-type notes, and an author/submitter. Games are indexed alphabetically (`/battlegamesby/<letter>`) with an "all" view. |
| A Champion's Handbook `[CH]` | Game Name, **Origin** (kingdom or person who devised it, or "Amtgard Traditional"), **Players** (range, e.g. 5-40, 15-45), **Type** (full-class / militia / ditch), **Reeves** (count), **Equipment** (e.g. "Ribbon or cones to mark two lines"), Rules, settings such as "Lives cycle/reset", timers (e.g. a 120-count). Sections are grouped by purpose (Practice Games, etc.). |
| Amtgard Essentials champion doc `[EH]` | Table of contents grouped by category ("Practice Games"), Game Type, Number of Players, **Setup Effort** (e.g. "Minimal"), Rules. |
| dzucker Battlegames.pdf `[DZ]` | Free-to-copy community compilation. Includes rules text, lives (e.g. 3), regeneration ("lives regenerate instantly"), and respawn counts (30 s for ditch/militia, 60 s for class). |

### 1.2 Consolidated anatomy

1. **Identity:** name, aliases (e.g. "Shatter" = "Shatter Battle"; "King of the Bell" is related to "Ring the Bell"), author/submitter, origin (kingdom, park, person, or "Traditional"), date, rules version.
2. **Summary:** a one-line pitch plus a long description or flavor (scenario and roleplay text for Scenario/Quest games).
3. **Game type / mode:** Ditch, Militia, Full-Class (with or without magic), Scenario, Quest, Other. See section 4.1.
4. **Teams:** the count and how teams are formed, plus asymmetric roles.
5. **Players:** minimum, maximum, ideal, and whether counts are per team or total.
6. **Objective(s) and win condition(s):** for example, first to 3 points, last team standing, or the most hold time within 30 minutes.
7. **Lives:** a count or pool type.
8. **Respawn:** where, when (count length or trigger), and any grouping (e.g. "in groups of 2+").
9. **Refresh:** when per-life/per-refresh abilities and lives reset (every N minutes, at half time, when a pool reaches half, when teams rotate, or not applicable).
10. **Base / spawn points / field layout:** bases, bells, flags, castles, boundaries, the Nirvana/dead zone.
11. **Setup:** placement of props, team formation, and the starting positions (e.g. "line up just out of melee range").
12. **Scenario rules / special rules:** custom abilities, NPCs, magic items, banned items.
13. **Rounds / timing:** whether play is one continuous game, round-based, or timed (e.g. 30 min); per-round reset rules.
14. **Equipment / props:** the full list of items needed.
15. **Staffing:** the number of reeves and their roles (field reeve, base reeve, timekeeper).
16. **Variants:** named or anonymous variants with the fields they change.
17. **Notes:** safety, balance tips, local rules.

---

## 2. Team structure

Values observed:

- **Free-for-all:** no teams (e.g. the Assassin game `[EG]`, Tavern Brawl `[AW]`; FFA king-of-the-hill practice games `[EH]`).
- **Two teams:** the default (Ditching, Ring the Bell, Very Heavy Object, Capture the Flag, Bridge Battle) `[AW][DZ]`.
- **Three or more teams:** Hold the Location ("3+ teams") `[AW]`; Castle Defense (3 teams in the AmtWiki version, "2+" teams taking turns at Attack/Defense in the Easygard version) `[AW][EG]`; Capture the Flag ("two or more teams") `[AW]`.
- **Asymmetric / role-based:**
  - Attacker vs. defender. In Castle Defense, attackers have unlimited lives and respawn in groups of 3+, while defenders draw on a life pool and respawn instantly `[AW]`.
  - VIP / captain / king. In Regicide, each captain has a 5-10 life pool while everyone else has unlimited lives `[EG]`. King of the Hill has each team choose a "king" `[EH][DZ]`.
  - Infection / conversion. In Sharks & Minnows, one Shark starts, minnows slain by the Shark become Sharks, and the last surviving minnow starts the next round as Shark `[AW]`.
  - Humans vs. monsters. An Easygard game suggests a player life pool of 4-5, or a team pool of 2-5 times the player count, for the Human side `[EG]`.
  - Pirates vs. villagers (Flying Dutchman, with variable lives and respawn by side) `[AW]`.
  - PCs vs. NPCs. In Adventure Quest, all PCs are on one team against reeve-run NPCs. A Scenario Battlegame might have an NPC troll that either team can bribe `[V9]`.
- **Dynamic teams:** in the Ditch Militia variant, "as soon as three dead players have arrived at Nirvana, they return to play as a newly formed team" `[EG]`. Teams rotate between rounds (Castle Defense) `[V8]`.
- **Team formation methods:** captains pick, count-off, the reeve balances (the reeve may "add newcomers and adjust the teams to balance a game" `[AW Reeve]`), or players form small squads that are then balanced into teams `[community guide, EH forum]`.
- **Player counts:** written either per team ("3+ per team", "5+ per team") `[AW]` or as a total ("5 to 40", "15-45", "4+") `[CH]`. A schema needs `count_basis = per_team | total`.

## 3. Objective types and life/respawn mechanics

### 3.1 Objectives (observed)

| Objective | Examples |
|---|---|
| Elimination / last team standing | Ditching (round-based, 1 life) `[AW]`; Mutual Annihilation / Shatter (a team whose players are all "Shattered" loses) `[AW]` |
| Last player standing (FFA) | Assassin game (1 life, 0 s respawn) `[EG]` |
| Score N points | Ring the Bell (first to 3) `[AW]`; Capture the Flag (first to 3) `[AW]`; Very Heavy Object (hold the object at the enemy base for 5 s to score; first to 3) `[AW]` |
| Capture flag / object to base | Capture the Flag, Very Heavy Object `[AW]`; flag capture with infinite lives and 60 s respawn `[EG]` |
| Strike a target ("bell") | Ring the Bell, Bell game `[AW][EG]` |
| Timed hold / king-of-the-hill | Hold the Location (must control for 10 s to get credit; the most total time in 30 min wins) `[AW]`; King of the Bell (a point per 10 s held, on a 120-count) `[CH]` |
| Defend / hold a structure, timed | Castle Defense (the team with the longest time in the castle wins; teams rotate) `[V8][AW]` |
| Assassinate a VIP | Regicide (eliminate the enemy captain) `[EG]`; Assassination/Spy (full-class) `[CH]` |
| Escort / carry | Very Heavy Object `[AW]`; escort and ball games such as Phoenix Ball (a structured league sport with a ball, rounds and half time) `[AW PhoenixLeague][EG]` |
| Bottleneck / line | Bridge Battle (die, exit the bridge, re-enter after a 20 count; or 3 lives) `[DZ]` |
| Territory / campaign map | Amtrisk (an Amtgard version of the Darkon map rules, with a meta-game over a map) `[AW]` |
| Storyline / quest goals | Team Quest, Adventure Quest `[V9]` |
| Novelty / brawl | Tavern Brawl (improvised items, unlimited lives, 60-count) `[AW]` |

### 3.2 Lives

- The V9 options are **a fixed number per player**, **a fixed number per team (a "Life Pool")**, and **unlimited** `[V9 Life Limits]`.
- V8 offers an individual pool, a team pool, unlimited, or "something else", and **the reeve announces how lives are handled before the game** `[V8]`.
- Historically, "normally you are allowed 4 lives", with deaths lasting 5 minutes in Nirvana as recorded by a reeve `[OLD 6.x]`.
- **Pools can differ by role** (Regicide captain 5-10; Castle Defense defender pool; Human-side pools) `[EG][AW]`.
- Terminology: a player who has used up all lives is **"Shattered"** `[AW Mutual Annihilation]`. One game with 5 lives "refreshes every 100 count, and players killed five times are out until the count resets" `[EG Shatter]`.

### 3.3 Respawn

- **Location:** the team base or respawn point, the team reeve, or the bridge end. In V9, a dead player whose respawn condition is met walks to their team's respawn point and calls **"Alive!"**. Some conditions require waiting first in the out-of-bounds **Dead Zone** `[V9]`. The older term for the dead area is **Nirvana** `[V8][OLD]`.
- **Timing:** instant at base (CTF, Hold the Location), a fixed count (15 s+ for a bell game, at least 60 s in class games; 45 s for Phoenix Ball; 60 s for Regicide and Tavern Brawl; 150 s for Mutual Annihilation; 30 s ditch/militia vs. 60 s class per `[DZ]`), or **start of the next round** (Ditching, Ring the Bell) `[AW][EG]`.
- **Grouped respawn:** "groups of two or more at base" (Very Heavy Object); attackers "in groups of three or more" (Castle Defense); or 3 dead players forming a new team (Ditch Militia) `[AW][EG]`. Wave or timed releases appear in other foam-combat systems too (Pennsic: resurrection boxes released every 3 minutes) `[DAG/SCA]`.
- **Design rule:** "dying should generally be the worst outcome on the field", so respawn timers should be long enough to matter. In Full-Class games, the respawn count should not be shorter than the longest negative field effect `[AW Battlegames]`.

### 3.4 Refresh (Amtgard-specific)

Refresh resets per-life and per-refresh class abilities, and sometimes lives. Observed values include every 30 min (Very Heavy Object), every 45 min (CTF), at half time (Phoenix Ball), per team when its pool hits half (Mutual Annihilation), each time teams rotate (Castle Defense), every 100 count (the Shatter variant), and "not applicable / no classes" (Ring the Bell) `[AW][EG][V8]`.

## 4. Amtgard-specific mechanics

### 4.1 Game types / modes

V8 / AmtWiki types `[AW][V8]`:
- **Ditch:** no classes, no armor, no projectiles, no siege; shields are unbreakable.
- **Militia:** no classes; armor and projectiles allowed; shields are breakable.
- **Full-Class No Magic:** classes without magic. **Full-Class:** classes with all abilities.
- **Quest:** reeve-run scenario (see the Quests page). **Other**.

V9 Game Modes `[V9]`: Duels & Tournaments, Ditch, Militia (core combat plus armor and projectiles, with some strike effects in the playtest wording), **Full-Class Battlegame** (the "flagship" mode; roleplay rarely expected), **Scenario Battlegame** (Full-Class plus roleplay), **Team Quest** (teams compete; PvP expected), **Adventure Quest** (all PCs on one team vs. NPCs; roleplay expected), **Sandbox Roleplay**.

Write-ups usually state the **types best supported** as a multi-select (e.g. "Militia, Full-Class" or "All") `[AW][EH]`.

### 4.2 Class, ability and equipment rules

- One class per game, with no switching classes or sides unless the reeve or scenario allows it `[AW Battlegame 7.2][V8]`.
- Designers may **change ability durations, modify ability effects, add or remove abilities, or add magic items** to suit a scenario `[AW Battlegames]`. Reeves should consider balance when allowing Magic Items `[V8]`.
- Class restrictions per game: e.g. an Easygard game where "players must play the Archer class" `[EG]`; Ditch Battle restricted to "Melee Only" `[CH]`.
- Weapon/equipment restrictions per game or park: e.g. weapons over 4 ft cannot ring the bell `[AW]`; Tavern Brawl uses improvised items `[AW]`; Ditch bans armor, projectiles and siege `[AW]`.
- V9 keyword interactions, e.g. Flying cannot be used to avoid death when you are the last player alive in Mutual Annihilation `[V9 Keywords]`.
- Typical restriction axes `[GK]`: allowed/banned classes, class level caps, magic on/off, enchantments, armor caps, shield rules, projectile/siege on/off, magic items, monsters (V8 has a monster list), and whether healing or resurrection is allowed (and by whom: healers, base, ankh/life-tree props).

### 4.3 Death / dead / out

- Dead players leave the field, go to Nirvana or the Dead Zone, and count their death. Voluntary death procedures and "Alive!" calls apply `[V8][V9]`.
- **Reeve authority:** the reeve referees, should be impartial and well versed in the rules, has the last say, and may remove players who break rules. No one may strike reeves or non-combatants `[AW Battlegame 7.2][V8]`. Kingdoms define reeve duties and hierarchy outside the RoP `[V9 Rules Authorities]`.
- **Staffing:** the Champion's Handbook lists a reeve count per game (e.g. "one reeve field"). Quest guides warn that "nothing makes a Quest more unmanageable than a lack of strong, qualified Reeves" `[CH][EH forum]`. Typical roles: head reeve, field reeve, base or Nirvana reeve, and timekeeper (the 120-count "called aloud or kept by reeves") `[CH]`.
- **The Champion role:** kingdom and park Champions (or Guildmasters of Reeves) traditionally organize battlegames. "A Champion's Handbook: How to organize chaos" is written for them `[CH]`.

### 4.4 Props / equipment seen

Bells (any strikeable marker), flags, cones and ribbons (lines and boundaries), base trees or markers, a "Very Heavy Object" (a carried object), balls (Phoenix Ball), castle/fort structures or marked zones, a bridge (marked lane), improvised items (Tavern Brawl), a timer or stopwatch, life-tracking tokens or tally, and team colour markers (sashes/tabards) `[AW][CH][EG][GK for the last two]`.

## 5. Logistics metadata

- **Duration:** a fixed game time (Hold the Location is normally 30 min `[AW]`), short repeatable rounds (Ditching, Ring the Bell), half-time structure (Phoenix Ball), or long quests. Dagorhir distinguishes **field battles** (5-15 min, no healing/resurrection) from **woods battles** (one long scenario with resurrection and healing, often capture-the-flag) `[DAG]`. Pennsic runs a 60-min unlimited-resurrection battle `[SCA]`.
- **Field/terrain:** open field, woods, bridge/pass, castle/structure, indoor (hall/gym) `[DAG][GK]`. Design caution: avoid layouts like a "hill that is really an entrenched bunker nearly impossible to take" `[EG]`.
- **Setup effort:** "Minimal", etc. `[EH]`.
- **Staffing:** see 4.3.
- **Audience / purpose categories observed:** Practice Games `[EH]`, newcomer-friendly ditch games, Full-Class flagship games, Quests (roleplay), Tournaments/Duels `[V9]`, league sport (Phoenix League) `[AW]`, campaign/war meta-games (Amtrisk) `[AW]`. Event context (weekly park day, interkingdom event, war) is implied `[GK]`.
- **Balance guidance:** "never put negative modifiers on a player; always give positive buffs to the weaker side" `[CH]`; "the fewer choices you have, the less likely you are to have good balance" `[EH forum]`.

## 6. Variants, lineage, tags, safety

- **Variants** are pervasive. Ring the Bell has a ditch-style variant where the ringer is traded after each close, and King of the Bell as a sibling. Mutual Annihilation can use individual or team pools. Castle Defense comes in 3-team (AmtWiki) and 2+ team turn-based (Easygard) versions. Bridge Battle can use a 20-count re-entry or 3 lives `[AW][CH][EG][DZ]`.
- **Lineage:** the "Origin" field ("Amtgard Traditional" or a named kingdom or person) `[CH]`. Amtrisk derives from Darkon map rules `[AW]`. Bridge and Pass battles originated in Dagorhir `[DAG]`.
- **Tags:** natural tags include game type, objective type, team shape, purpose (practice, newcomer), prop-light vs. prop-heavy, roleplay, and night/indoor `[derived]`.
- **Safety:** RoP safety rules always apply `[V9 Safety]`. Game-specific notes include weapon length limits for striking objects `[AW]`, no striking reeves or non-combatants `[V8]`, and bottleneck/bridge crowding. Improvised-item games need inspected items `[GK]`. Terrain hazards, heat and hydration, and youth or mixed-size participation are also common local concerns `[GK]`.

## 7. Comparison: other foam-combat systems

- **Dagorhir:** battles are classed as field (short, no rez) or woods (long, with rez and healing, CTF-style). Bridge and Pass "meat-grinder" battles were invented there `[DAG]`.
- **Belegarth:** the Book of War is short (about 7 pages) and puts scenarios in event documents rather than a library. Final battles are often bridge derivatives `[DAG/Belegarth event report]`.
- **SCA (Pennsic war points):** each scenario is a battle with a duration, resurrection mode (unlimited, with resurrection boxes released on a timer), point value and field `[SCA]`.
- **NERO:** this is a theatre/boffer LARP whose "battlegames" are module- or plot-driven, so it fits the Quest end of the spectrum. Not researched further because of the network limits `[GK]`.
- **Takeaway for the schema:** model *resurrection mode* and *battle category (field / woods / bridge / castle)* as first-class fields. They let a game be described in other systems' terms too.

## 8. Real example battlegames for schema validation

| Name | Teams | Players | Type(s) | Lives | Respawn | Refresh | Objective / Win | Props | Source |
|---|---|---|---|---|---|---|---|---|---|
| Ditching | 2 | 4+ total (CH "Ditch Battle", melee only) | Ditch, Militia | 1 | Start of next round at base | n/a | Eliminate the other team; teams start in lines just out of melee range | None or a line marker | AW, CH |
| Ring the Bell | 2 | 3+ per team | Ditch/Militia/Class (AW: no classes) | Unlimited | Start of round at base | n/a | Strike the enemy bell; first to 3 | 2 bells | AW, EH, EG (class respawn of 60 s+) |
| King of the Bell | FFA or teams | 5-40 | Full-class, Militia | Cycle/reset | Not given | Not given | Strike the bell and call your team; 1 point per 10 s held; 120-count timer | 1 bell, timer; 1 reeve | CH (origin: Amtgard Traditional) |
| Capture the Flag | 2+ | 5+ per team | All | Unlimited | Instant at base (EG: 60 s) | Every 45 min | Bring the enemy flag to your base; first to 3 | Flags, base markers | AW, EG |
| Very Heavy Object | 2 | 3+ per team | Not given | Unlimited | Groups of 2+ at base | Every 30 min | Hold the object at the enemy base for 5 s; first to 3 | 1 object, bases | AW |
| Hold the Location | 3+ | 5+ per team | Not given | Unlimited | Instant at base | Not given | Most hold time (10 s minimum to earn credit) over about 30 min | Location marker, timer | AW |
| Castle Defense | 3 (AW) / 2+ (EG) | Not given | Class | Attackers unlimited; defenders life pool | Attackers in groups of 3+; defenders instant | Each rotation | Longest time holding the castle; teams rotate | Castle/fort area | AW, EG, V8 |
| Mutual Annihilation (Shatter Battle) | 2 | Not given | Not given | Individual pool (alt: team pool) | 150 s count then base | Per team when its pool hits half | Shatter the entire enemy team; ends when a pool is exhausted | None | AW |
| Regicide | 2 | Not given | Class | Captain 5-10; others unlimited | 60 s | Not given | Kill the enemy captain | Captain marker | EG |
| Assassin game | FFA | Not given | Not given | 1 | 0 s | n/a | Last Assassin standing | None | EG |
| Shatter (EG variant) | Not given | Not given | Not given | 5 | Not given | Every 100 count | Kill the enemy; out once 5 lives are lost until the reset | Not given | EG |
| Phoenix Ball | 2 | League rosters | Class | Unlimited | 45 s from death; everyone respawns at a new round | At half time | Score with the ball (league sport) | Ball, goals, field | EG, AW PhoenixLeague |
| Sharks & Minnows | 1 shark vs. minnows (converting) | Not given | Not given | Unlimited | Converted to Shark | n/a | Last surviving minnow; that player starts the next round as Shark | Boundary lines | AW |
| Tavern Brawl | FFA / teams | Not given | Not given | Unlimited | 60 count | Not given | Brawl with improvised items | Improvised items | AW |
| Flying Dutchman | Pirates vs. villagers | Not given | Scenario | Variable by side | Variable | Not given | Scenario | Not given | AW |
| Bridge Battle | 2 | Not given | Not given | 3 (variant: unlimited, 20-count re-entry) | Exit the bridge, re-enter after 20 count | Instant regeneration variant | Push across or hold the bridge | Lane/bridge markers | DZ |
| Ditch Militia (Nirvana variant) | Dynamic | Not given | Ditch, Militia | Not given | Every 3 dead in Nirvana form a new team | n/a | Elimination | Nirvana marker | EG |
| King of the Hill | Teams, each with a king | 3+ | Practice | Not given | A killed king is not removed | Not given | Hold the hill | Hill/zone | EH, DZ |
| Assassination/Spy | 2 | Not given | Full-class | Not given | Not given | Not given | Assassinate; spy roles | Listed | CH |
| Amtrisk | Many (kingdom factions) | Large | Meta/campaign | Per battle | Per battle | n/a | Conquer map territories through battles | Map | AW |
| Phoenix/troll scenario (V9 example) | 6v6 plus NPC | 13 | Scenario Battlegame | Not given | Not given | Not given | Team fight; the troll can be bribed | NPC costume | V9 |

These examples together exercise per-team vs. total counts, role-specific lives, grouped and round-based respawn, multi-team and dynamic teams, the different refresh triggers, timed vs. score-to-N wins, and variant lineage.

---

## 9. Proposed consolidated attribute taxonomy

### 9.1 Core entity: `battlegame`

| Field | Type | Notes |
|---|---|---|
| id, slug | key | |
| name | text | |
| aliases | text[] | "Shatter Battle", "Bell" |
| summary | short text | One line |
| description | rich text | Flavor and overview |
| author_name / author_player_id | text / FK | Link to an ORK player where known |
| origin | enum + text | `traditional`, `kingdom`, `park`, `person`, `other_system`, `unknown`, plus a free-text attribution |
| origin_kingdom_id / origin_park_id | FK | Optional |
| parent_game_id | FK self | Lineage (this is a variant of X) |
| variant_label | text | e.g. "Ditch-style (trade ringer)" |
| rules_version | enum | `v6`, `v7`, `v8`, `v8.6`, `v9_playtest`, `system_agnostic` |
| game_types_supported | enum[] | `ditch`, `militia`, `full_class_no_magic`, `full_class`, `scenario`, `team_quest`, `adventure_quest`, `sandbox_roleplay`, `tournament_duel`, `other`, `all` |
| purpose_tags | enum[] | `practice`, `newcomer_friendly`, `youth_friendly`, `warm_up`, `competitive`, `casual`, `tournament`, `quest`, `war_event`, `league`, `campaign_meta`, `drill`, `novelty` |
| objective_types | enum[] | `elimination`, `last_player_standing`, `score_points`, `capture_flag`, `carry_object`, `strike_target`, `hold_zone_timed`, `king_of_hill`, `defend_structure`, `siege_assault`, `assassination_vip`, `escort`, `territory_campaign`, `storyline_quest`, `survival_timed`, `infection_conversion`, `sport_ball`, `brawl` |
| win_condition | rich text | Plus structured fields below |
| win_score_target | int | e.g. 3 |
| win_metric | enum | `points`, `hold_time`, `eliminations`, `survivors`, `objectives_completed`, `judged` |
| time_limit_minutes | int | Null if untimed |
| round_structure | enum | `single_continuous`, `rounds`, `halves`, `rotations`, `best_of_n`, `campaign` |
| rounds_count / best_of | int | |
| tie_breaker | text | |

### 9.2 Teams and roles

- `team_structure`: `free_for_all`, `two_team`, `multi_team`, `asymmetric`, `one_vs_many`, `infection_dynamic`, `pc_vs_npc`, `cooperative`
- `team_count_min` / `team_count_max`
- `team_formation`: `captains_pick`, `count_off`, `reeve_balanced`, `squads_balanced`, `by_kingdom_or_company`, `random`, `fixed_by_scenario`
- `team_rotation`: bool + text (Castle Defense)
- `players_min`, `players_max`, `players_ideal`, `player_count_basis` (`total` | `per_team`)
- Child table **`battlegame_role`**: name (e.g. Captain, King, Defender, Attacker, Shark, NPC Troll, Human, Monster), team_ref, count or ratio (e.g. "1 per team", "20%"), is_npc, lives_override, respawn_override, class_restrictions, special_rules.

### 9.3 Lives, death, respawn, refresh

- `lives_mode`: `fixed_per_player`, `team_pool`, `unlimited`, `per_round_single`, `role_specific`, `custom`
- `lives_count` (int), `team_pool_formula` (text, e.g. "2-5 x players")
- `out_state_term`: free text ("Shattered")
- `respawn_location`: `base`, `team_reeve`, `respawn_point`, `nirvana_then_base`, `field_edge`, `with_respawn_group`, `none`
- `respawn_trigger`: `instant`, `count`, `next_round`, `group_size`, `timed_wave`, `objective_event`, `healer_resurrection`, `none`
- `respawn_count_seconds` (int), `respawn_group_size` (int), `wave_interval_seconds` (int)
- `dead_zone`: `nirvana`, `dead_zone`, `in_place`, `none`, plus a description
- `alive_call`: text (default "Alive!")
- `refresh_trigger`: `none_or_na`, `interval_minutes`, `half_time`, `per_round`, `per_rotation`, `pool_threshold`, `count_interval`, `reeve_call`
- `refresh_interval` (int, plus a unit)
- `healing_allowed`: `rules_default`, `none`, `class_only`, `base_only`, `prop_based`, `custom`

### 9.4 Class / ability / equipment restrictions

- `classes_mode`: `none`, `all`, `restricted_list`, `required_list`, `single_forced`
- child `class_restriction`: class_id, allow / deny / require, max_level, max_count_per_team
- `magic_allowed` (bool), `abilities_modified` (rich text), `magic_items` (child list with name, effect and holder)
- `armor_allowed`: `none`, `rules_default`, `capped`, plus a cap value
- `shields`: `unbreakable`, `breakable`, `banned`, `rules_default`
- `projectiles_allowed`, `siege_allowed`, `monsters_allowed` (bool each)
- `weapon_restrictions`: text (e.g. "no weapons over 4 ft may strike the bell")
- `scenario_rules`: rich text

### 9.5 Field and logistics

- `battle_category`: `open_field`, `woods`, `bridge_pass`, `castle_structure`, `town_buildings`, `indoor`, `mixed`
- `environment`: `outdoor`, `indoor`, `either`
- `field_size`: enum `small`, `medium`, `large`, `park_wide`, plus optional dimensions
- `field_layout`: rich text plus an optional diagram upload
- child `battlegame_prop`: name, quantity, required/optional, notes (bell, flag, cone, ribbon, ball, VHO, castle, base marker, timer, team sash, NPC costume, map, improvised items)
- `setup_effort`: `none`, `minimal`, `moderate`, `heavy`
- `setup_minutes`, `typical_duration_minutes`
- `reeves_min`, `reeves_recommended`, child `reeve_role` (head, field, base/Nirvana, timekeeper, NPC)
- `complexity`: 1-5 (or `simple`, `moderate`, `complex`)
- `physical_intensity`: 1-5
- `roleplay_level`: `none`, `light`, `expected`, `heavy`
- `audience_age`: `all_ages`, `youth`, `adult`, `mixed`

### 9.6 Safety, meta, media

- `safety_notes` (rich text), `balance_notes` (rich text), `tags` (free text[])
- `sources` (child list with URL, title and accessed date), `attachments`, `diagram`
- `status`: `draft`, `published`, `archived`; `created_by`, `updated_at`
- Optional play-log table **`battlegame_run`**: date, park/event, player count, reeves, outcome, rating, notes. This connects ORK attendance to games played.

### 9.7 Minimum viable entry

Name, summary, game_types_supported, team_structure, players_min/ideal, objective_types plus win_condition, lives_mode/count, respawn_trigger/count, refresh_trigger, props, reeves_min, and rules text. This covers everything the AmtWiki and Easygard write-ups contain.

---

## 10. Sources

Reached only through search-engine extracts (direct fetch blocked):
- AmtWiki, Battlegames: https://wiki.amtgard.com/Battlegames
- AmtWiki, Battlegame Examples: https://wiki.amtgard.com/Battlegame_Examples
- AmtWiki, Battlegame Components: https://wiki.apps.amtgard.com/Battlegame_Components
- AmtWiki, Battlegame 7.2: https://wiki.amtgard.com/Battlegame_7.2 ; Battlegames 7.5: https://wiki.amtgard.com/index.php/Battlegames_7.5
- AmtWiki, Capture the Flag: https://wiki.amtgard.com/Capture_the_Flag
- AmtWiki, Ring the Bell: https://wiki.amtgard.com/Ring_the_Bell
- AmtWiki, Very Heavy Object: https://wiki.amtgard.com/index.php/Very_Heavy_Object
- AmtWiki, Mutual Annihilation: https://wiki.amtgard.com/amtwiki/index.php/Mutual_Annihilation
- AmtWiki, Sharks & Minnows: https://wiki.amtgard.com/Sharks_&_Minnows
- AmtWiki, Tavern Brawl: https://wiki.amtgard.com/Tavern_Brawl
- AmtWiki, Flying Dutchman: https://wiki.amtgard.com/Flying_Dutchman
- AmtWiki, Amtrisk: https://wiki.amtgard.com/Amtrisk
- AmtWiki, PhoenixLeague Rules: https://wiki.amtgard.com/PhoenixLeague:Rules
- AmtWiki, Sir Gorin's Book of War: https://wiki.amtgard.com/Sir_Gorin's_Book_of_War (no content extracted)
- AmtWiki, Reeve: https://wiki.amtgard.com/Reeve
- AmtWiki, Playing in Battlegames Made Easy: https://wiki.amtgard.com/Playing_in_Battlegames_Made_Easy
- AmtWiki, V8 Made Easy: https://wiki.amtgard.com/V8_Made_Easy
- AmtWiki V9: Game Modes https://wiki.amtgard.com/V9:_Game_Modes ; Combat Activities https://wiki.amtgard.com/V9:_Combat_Activities ; Life Limits https://wiki.amtgard.com/V9:_Life_Limits ; Death https://wiki.amtgard.com/V9:_Death ; Rules Authorities https://wiki.amtgard.com/V9:_Rules_Authorities ; Adventure Quest https://wiki.amtgard.com/index.php/V9:_Adventure_Quest ; Keywords https://wiki.amtgard.com/index.php/V9:_Keywords ; Safety https://wiki.amtgard.com/V9:_Safety ; Playtest Rules https://wiki.amtgard.com/V9_ROP
- V9 development wiki: https://v9team.com/w/V9:Full_Ruleset
- Easygard battlegame library: https://www.easygard.ca/battlegames/all (and the /battlegamesby/a ... /u letter indexes); mirror: https://easygard.wizardofhats.com/battlegames/
- A Champion's Handbook (CA Amtgard): https://caamtgard.com/docs/docs/champ_handbook_v1.pdf ; alternate copy: https://caamtgard.com/events/sites/default/files/champ_handbook_v1.pdf
- Amtgard Essentials champion doc (Emerald Hills): https://amtgard-eh.com/gallery/Archives/AmtgardEssentials/champion_doc.pdf
- Emerald Hills forum, "Digest on How to RP": https://amtgard-eh.com/forums/viewtopic.php?f=17&t=699
- dzucker Battlegames.pdf: http://dzucker.com/amtgard/Battlegames.pdf
- Amtgard Rules of Play V8.5.3 (typo-fix edition): https://caamtgard.com/docs/docs/Amtgard%20Rules%20of%20Play%20V8.5.3%20(Saucy).pdf
- Rules of Play V8.6.2 (Scribd): https://www.scribd.com/document/789859064/Amtgard-Rules-of-Play-V8-6-2-Sappy-Two ; V8.5.3 (Scribd): https://www.scribd.com/document/754658707/Amtgard-Rules-of-Play-V8-5-3-Saucy ; 8.0 (Scribd): https://www.scribd.com/document/430150969/amtgard-rules-of-play-8-0-pdf ; Old Guard Battle Games (Scribd): https://www.scribd.com/document/645118348/amtgard-Old-Guard-Battle-Games
- Official amtgard.com rules PDF (fetch blocked): https://www.amtgard.com/_files/ugd/927b50_c6130585b385444b9a979ed3324799bb.pdf
- Older rulebooks: https://alonatwotrees.com/library/handbooks/amtgardrules.pdf ; https://amtgard-eh.com/gallery/Archives/AmtgardRulebooks/amt7_6_2010-08-24.pdf
- Baelnorn, Dusk Hollow Ditching: https://baelnorn.com/dusk-hollow-ditching
- Wikipedia, Amtgard: https://en.wikipedia.org/wiki/Amtgard
- Dagorhir history: https://dagorhir.com/about/history/ ; Aratari Handbook: https://www.dagorhir.org/rules/handbook.htm
- Belegarth War 2023: https://www.belegarth.com/belegarth-events/war-2023 ; Battle for the Ring report: http://cravengames.com/battle-reports/belegarths-battle-for-the-ring-vi-set-to-rule-them-all-january-17-20.html
- Pennsic 52 martial war points (SCA): https://www.pennsicwar.org/wp-content/uploads/2025/06/Pennsic-52-Martial-War-Points.pdf

Unreachable for direct fetch: wiki.amtgard.com, www.amtgard.com and www.easygard.ca all failed DNS under the session allowlist. I stopped trying other hosts after those three failures, so caamtgard.com, amtgard-eh.com, dzucker.com, scribd.com and the Dagorhir/Belegarth sites were reached only through search snippets. Facebook groups and NERO materials were not searched in depth.
