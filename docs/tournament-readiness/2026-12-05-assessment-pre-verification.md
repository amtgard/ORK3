> **Superseded.** Full reviewer evidence from before end-user verification. It still contains claims since removed as false positives. Use `2026-12-05-assessment.md`.

# Tournament module readiness assessment — 2026-12-05

**Under review:** branch `feature/tournament-module`, HEAD `108e5af044c54d9703abfb40f0fc00a1c50dceef`, plus the uncommitted working tree.

Dirty files (unchanged by this assessment): `controller.Event.php`, `controller.Reports.php`, `controller.Tournament.php`, `controller.TournamentAjax.php`, `model.Tournament.php`, `Reports_tournaments.tpl`, `default.theme`, `orkui.css`, `reports.css`, `Tournametnew_index.tpl`, `tournament-quickbracket.js`, `revised.css`, `class.Authorization.php` (login bypass, ignored), `class.Tournament.php`.

**Method:** seven independent Opus (high effort) reviewers, one per format plus a tournament director, drove the real library and HTTP endpoints against the dev `ork` database. The lead re-ran every score-capping finding with separate scripts, then did browser checks one at a time (375 px iframe emulation, dark theme, dedicated test account on `127.0.0.1` so the owner's `localhost` session was not touched). Baseline: tournament unit tests 9/9, integration tests 94/94 (1394 assertions). There are no tournament JS or Playwright tests.

## 1. Scorecard

Weights: math 35, workflow 25, edge cases 15, usability 15, tests 10.

| Type | Math | Workflow | Edge | Usability | Tests | Weighted | **Overall** | Verdict | Top blocker | After required fixes |
|---|---|---|---|---|---|---|---|---|---|---|
| Single elimination | 9 | 8 | 8 | 6 | 6 | 7.8 | **4.0** | Go with caveats | Profile shows a place for a disqualified fighter | 8.3 |
| Double elimination | 8 | 7 | 8 | 5 | 5 | 7.0 | **4.0** | Go with caveats | Same profile bug; then clipped Grand Final buttons on phones | 8.1 |
| Round robin | 6 | 6 | 7 | 5 | 6 | 6.0 | **4.0** | Go with caveats | Old tiebreaker results crown the wrong champion | 8.0 |
| Swiss | 8 | 5 | 8 | 5 | 6 | 6.6 | **4.0** | Go with caveats | Same profile bug; then no way to end early | 8.0 |
| Ironman | 6 | 4 | 6 | 4 | 6 | 5.2 | **4.0** | **No-go** | After a lost reply, the king's next win is silently dropped | 7.7 |
| Points | 8 | 6 | 7 | 5 | 5 | 6.6 | **4.0** | Go with caveats | Same profile bug; a save/remove-round race hides a score | 8.0 |
| *Shared layer* | 7 | 6 | 7 | 6 | 3 | 6.2 | **4.0** | Fix before an event | Team registrations vanish; withdrawn fighter promoted to playoff | ~8 |

**Verdict rule (applied equally):** No-go where a wrong champion or lost result can happen in ordinary event-day use without the organizer noticing. Go with caveats where brackets run correctly if known pitfalls are avoided.

**Team events (single, double, round robin, Swiss, points):** treat as unsafe until shared finding L1 is fixed. If you run one anyway, have one person add all teams and count the roster before generating.

### How the scores were normalized

- **Every type is capped at 4 by one shared defect (S1).** A disqualified (or, in Points, never-scored) fighter shows a numeric finishing place such as "4 of 4" in their profile's tournament history, while standings show them unplaced. The Points reviewer found it; the lead reproduced it for all six formats (round robin when the DQ mode is forfeit) and saw it on the profile page. It reads literally on your cap rule ("wrong placement reachable from the UI"), so it is applied to all six. It changes no champion and no other fighter's place, and the fix is a few lines. **If you consider it cosmetic,** single elimination, double elimination and Swiss are uncapped at their weighted scores (7.8 / 7.0 / 6.6); round robin, Ironman and Points stay capped by their own findings.
- **Usability was lowered after browser checks.** Every format's Standings tables are clipped on a phone (shared). Double elimination loses a further point for clipped Grand Final buttons, Points for its score grid. These scores are final for what was checked; light theme and real touch devices were not.
- **Math:** Points raised 7 → 8 (its totals matched the oracle everywhere; its defects are the shared profile bug and a concurrency race, counted elsewhere). **Tests:** double elimination raised 4 → 5, since it has main-path coverage plus named regressions, matching the "5–6" anchor.
- **Not counted as caps:** Swiss "correcting an early result forces later fights to be redone" and "withdrawal click order changes pairings" (deliberate, warned, or valid forfeit outcomes, the same bar as double elimination's long correction chain); single elimination's mutually-refusing 3rd-place messages (a five-step UI way out exists); team registration loss L1 (it loses an entrant, not a result; counting it as "lost results" would not change any overall, since all are already 4).
- No type is capped at 5 for a dead end (none confirmed), and none at 6 for unverified math (all six were verified by execution).

### Cap triggers, independently re-verified by the lead

| Id | Finding | Types capped | Lead reproduction (scratchpad `lead/`) | Result |
|---|---|---|---|---|
| S1 | Profile history prints a place for unplaced fighters. `class.Tournament.php:5970-5975` copies `Rank`, ignores `Placed`; shown at `Playernew_index.tpl:2933` | all six | `v_misc.php`, `v_td.php`, browser profile view | Confirmed |
| RR1 | A stale second tiebreaker round cannot be cancelled after correcting the first; playing it gives the title to the fighter who was no longer tied. `:5117-5128` | round robin | `v_rr.php` | Confirmed (A clearly first, then B champion) |
| RR2 | Points from an old tiebreaker decide a new tie after reopen + DQ/annul. `:8376-8462`, `:8587-8656` | round robin | `v_rr.php` | Confirmed (A champion over C, who beat A and never fought that tiebreaker) |
| IM1 | Fixing a mis-tap with Undo + re-tap appends the fight at the end of the log; streaks replay in the wrong order. `:6985-6996`, `:7081-7104` | Ironman | `v_im2.php` | Confirmed (champion flips from E to A) |
| IM2 | After a lost reply, the next win by the same fighter on the same ring reuses the old action id and is discarded as a duplicate. `Tournametnew_index.tpl:18415-18432` | Ironman | Browser, real UI with one reply dropped | Confirmed (3 fights tapped, 2 saved; toast says "already saved") |
| PT2 | A score saved while the last round is being removed is reported saved, hidden from totals, and reappears if a round is added. `:9792-9803` vs `:9870` | Points | `v_pt2.sh` (lock held to force the ordering) | Confirmed; narrow window |
| TD2 | A fighter withdrawn on the roster after their pool finished is still promoted by Pools to Brackets, as active. `:3112`, `:7541`, `:7598` | Ironman from the UI; round robin only through the library (the button is offered on Ironman standings only, `tpl:5763`) | `v_td.php` | Confirmed |

## 2. Per type

### Single elimination

Lead changes: usability 7 → 6 (browser). Cap 4 from shared S1, which this reviewer did not find. F6 (vanishing team entrant) is explained by shared L1.

**Lead browser check (375 px):** Run view usable with no page overflow; canvas bout pips 22 px and Reset buttons 68×22. Standings tab clipped (9 columns, 665 px in 365 px).

**Ranked fixes (lead-normalized):**

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1: no profile place when unplaced | :5970-5975 | S | 7.8 |
| 2 | Let Standings tables scroll on phones | `.tn-tabs` clip; `tn-standings-table` | S | 8.0 |
| 3 | Treat an automatic 3rd-place result as unplayed so a semifinal can be reset (today the two refusals point at each other) | :3463-3470, :5141-5146 | S | 8.2 |
| 4 | Reword the Quick Bracket "Leave empty for a bye" hint (Start closes gaps) | `tournament-quickbracket.js:343` | S | 8.3 |
| **Required to reach 9–10** | | | | |
| 5 | Enforce a complete best-of series on the server | :3993 | S | 8.4 |
| 6 | Field-size sweep with a placement oracle as integration tests | tests | M | 8.6 |
| 7 | Larger bout pips and Reset buttons on phones; Playwright lifecycle test; decide what DQ of the champion should do | `tpl:14609`; tests | M | 9.0 |

<details><summary>Reviewer evidence, findings and untested areas</summary>

#### 2. Rules from first principles, and where the code differs

These are the standard rules, written down before reading the code:
1. **Draw size.** A field of n (n ≥ 2) plays in a draw of P = 2^⌈log2 n⌉ slots over R = log2 P rounds. Fewer than 2 entrants cannot be drawn.
2. **Seed lines.** Seed s meets seed P+1−s in round 1. Recursively, the top 2^k seeds sit in different sections of size P/2^k, so seeds 1 and 2 can only meet in the final, seeds 1–4 no earlier than the semifinals, and seeds 1–8 no earlier than the quarterfinals.
3. **Byes.** The P−n byes go to seeds 1…P−n. A bye never meets a bye.
4. **Play-in.** A play-in round is the other legitimate convention: the lowest 2(n−P/2) seeds play for the bottom positions of a P/2 draw. Under standard seeding it gives exactly the same round-1 contests as byes (with n=9 only 8 v 9 plays). Only the presentation differs.
5. **Bout count.** There are exactly n−1 contested matches, one per elimination, plus 1 for a 3rd-place match when both semifinals have real losers.
6. **Advancement.** The winner of (r, m) goes to (r+1, ⌈m/2⌉), slot 1 if m is odd. Nobody is in two open matches, and nobody plays twice in a round.
7. **Best-of-k (k odd).** The first side to ⌈k/2⌉ bout wins takes the match, so it can clinch early. Forfeit and DQ results need no bouts. There are no ties in elimination.
8. **Withdrawal or DQ mid-bracket.** The fighter forfeits whatever is left. Each opponent gets a walkover, and two withdrawn fighters meeting makes the match void, so the next opponent advances unopposed. Fought results stand. Reactivation undoes only the walkovers the fighter lost, and only while no fought result depends on them.
9. **Corrections.** You may change a result only while no later fought result depends on it. A correction must carry through every automatic result downstream.
10. **Places** come only from results. Champion = final winner, runner-up = final loser, the semifinal losers share 3rd (or the 3rd-place match splits them 3/4), and losers in round r share place 2^(R−r)+1. A walkover loss counts in that round. A fighter left out of the draw is unplaced.

**Where the code differs:**
- **Best-of (rule 7) is enforced one way only.** A win that the bouts contradict is refused. A win the bouts do not support (1-1, one bout, none, or through the API more than k bouts) is accepted (F2). Best-of is limited to {1, 3, 5, 7, 9}, so an even best-of cannot be configured. A `tie` result is refused.
- **Play-in (rule 4) is presentation only.** `first_round_mode` hides the bye boxes and labels round 1 "Play-In" (tpl:11462–11520), while the engine always draws byes. Because the two conventions are equivalent under standard seeding, this is correct; I checked the bye structure for n = 5, 9, 17, 33.
- **A disqualified fighter is unplaced and the places below move up** (F3, an intent question).
- **A match-level result of "X disqualified" is only a loss.** It does not change the fighter's status (an intent question).

Everything else matches the rules above, verified by execution.

#### 3. Lifecycle state machine and dependencies

```
setup --Generate (>=2 active; withdrawn/DQ at draw time are left out)--> active
active --record--> active | complete (no undecided, non-void match left; includes 3rd place)
active|complete --Reset (no fought result downstream; both fighters active;
                  3rd place must have no result if the reset passes through a semifinal)--> active
active --withdraw/DQ--> walkovers, voids, byes cascade (settleElimination) --> active|complete
active --Active again--> undo only walkovers this fighter lost + voids they were in (latest first, with
          automatic results downstream; refused with a named match if a fought result depends on it)
semis decided --3rd place (banner)--> active (even from complete; places provisional again) --record--> complete
complete --Finish--> finalized ; complete|finalized --Reopen--> active (results kept)
finalized --Reset (organizer gate, audited bracket_reopened)--> active
any --Regenerate = Clear + Generate (confirm states how many results are deleted)--> fresh draw
```
What blocks what:
- A status change on a complete or finalized bracket is refused. The organizer has to Reopen first, and the message says so.
- Adding entrants is refused unless the bracket is in setup.
- A late entrant needs Regenerate, and the note says so.

#### 4. Execution evidence

##### Oracle

The oracle is `se/se_lib.php`, class `SE`, and it is independent of the engine. It holds a positional tree (r, m) with sticky fought, auto and void decisions, its own settle loop, its own reset, reactivation and 3rd-place rules, and depth-based places.

After every action it compares every match (occupants, winner, auto flag, void), the 3rd-place match and the bracket status, and checks these invariants:
- nobody appears twice in a round;
- nobody is in two open matches;
- there is no self-match.

At the end it also compares:
- standings Rank, Placed and Provisional;
- the rank-1 count;
- leaderboard points from the [5, 4, 3, 2, 1, 0, 0, 0] table;
- `TournamentReport::GetBracketPlacements`.

A mutation check (`se/sanity.php`) catches a deliberately wrong winner.

The draw checks pin standard seeding independently of implementation:
- round-1 seeds sum to P+1;
- the top 2^k seeds sit in distinct blocks at every level;
- byes go only to seeds ≤ P−n;
- there is no bye v bye;
- every drawn entrant appears exactly once in round 1 and left-out entrants not at all;
- there are P−1 winners rows.

##### Field sizes (`se/run_fields.php`, random winners and result types, RNG seed 1000+n)

| n | P | rounds | byes | contested (expected n−1 [+1 for 3rd]) | 3rd match | fails |
|---|---|---|---|---|---|---|
| 0 | – | – | – | refused "Need at least 2 active participant(s)" | – | 0 |
| 1 | – | – | – | refused (same) | – | 0 |
| 2 | 2 | 1 | 0 | 1 (1) | n | 0 |
| 3 | 4 | 2 | 1 | 2 (2) | n (a semifinal is a bye) | 0 |
| 4 | 4 | 2 | 0 | 3 (3) | n, joint 3rd | 0 |
| 5 | 8 | 3 | 3 | 5 (5) | y | 0 |
| 7 | 8 | 3 | 1 | 7 (7) | y | 0 |
| 8 | 8 | 3 | 0 | 7 (7) | n | 0 |
| 9 | 16 | 4 | 7 | 9 (9) | y | 0 |
| 16 | 16 | 4 | 0 | 16 (16) | y | 0 |
| 17 | 32 | 5 | 15 | 17 (17) | y | 0 |
| 33 | 64 | 6 | 31 | 32 (32) | n | 0 |
| 64 | 64 | 6 | 0 | 63 (63) | n | 0 |

The other sweeps:
- Teams (`--team --seed=2000`), n = 2, 3, 4, 5, 7, 8, 9, 16, 17, 33: 0 fails.
- Best of 3 (`--bo=3 --seed=3000`), n = 2, 3, 5, 8, 9, 17: 0 fails.
- Best of 5 with linked players (`--bo=5 --mundane --seed=4000`), n = 4, 7, 16, 33: 0 fails.

Every bracket was finalized. Leaderboard points and report placements matched the oracle.

##### Seeded random lifecycle (`se/run_random.php --seeds=A-B [--steps=N]`)

Each seed picks:
- n from {3, 4, 5, 6, 7, 8, 9, 12, 16, 17, 33} and best-of from {1, 1, 3, 5};
- a 25% chance of a no-show withdrawn before the draw;
- a 50% chance of a shuffled manual seed order;
- a 20% chance of a team bracket.

Each step then does one of:
- record a random open match. A random result type is used (win, directional forfeit, directional DQ, legacy `forfeit`) with bouts that clinch the best-of. Negative probes check that a tie and contradicting bouts are refused.
- withdraw or DQ a random active fighter (alive or already eliminated);
- set a random out fighter Active. Engine and oracle must agree on accept or refuse.
- reset a random fought match. Engine and oracle must agree.
- create the 3rd-place match;
- Reopen a complete bracket.

The bracket is then played out and the standings compared.

| run | runs | posts | resets ok / refused | withdraw / DQ | reactivate ok / refused | 3rd | reopen | negative probes | failing runs |
|---|---|---|---|---|---|---|---|---|---|
| seeds 1–400, 120 steps (`rand_1_400.txt`) | 400 | 5806 | 2230 / 6619 | 1445 / 622 | 846 / 297 | 394 | 1220 | 624 | 4* |
| seeds 401–900, 150 steps (`rand_401_900.txt`) | 500 | 7654 | 3164 / 10897 | 2020 / 901 | 1212 / 427 | 510 | 1952 | 774 | 1* |

\* None of these 5 failures is an engine single-elimination failure:
- **Seeds 150 and 216 were my oracle's bug.** It treated a *void* 3rd-place match as blocking a semifinal correction; the engine removes it, which is correct. Both re-ran clean after the oracle was fixed.
- **Seeds 4, 113 and 446 were environment problems.** An entrant was missing before the draw because `AddParticipant` returned a ghost success or "save failed" under the 7-reviewer parallel load (F6). The seed-expectation failures in those runs cascade from that missing entrant.

Every refusal the engine gave matched an oracle-predicted reason. No winner, walkover, void, placement or completion status ever diverged.

##### Scenarios (`se/scenarios.php`, output in `se/scenarios_out.txt`)

- **A:** F1.
- **B:** F3.
- **C:** F2.
- **D:** seeding methods.
  - manual: add order → stored seeds 1..n.
  - random: shuffled; seeds are not stored.
  - random-manual: shuffled when nothing was dragged.
  - glicko2: unrated, so entry order.
  - glicko2-manual: stored order.
  - warrior: all equal, so entry order.
  - manual reversed plus a late entrant: the late entrant gets seed 6; round 1 is S05 bye, S02 v S01, S04 bye, S03 v LATE. Correct.
- **E:** Quick Bracket. Draw 12, 9 placed at seats 1, 2, 3, 4, 6, 7, 9, 11, 12, plus a long-way add that fills seat 5. Start compacts the seeds to 1..10 and draws P=16 with byes to seeds 1–6. The contests are 8v9 and 7v10, which is correct. The bracket is best of 3. Seat 13 is refused.
- **H:**
  - A semifinal walkover settles sequentially.
  - The 3rd-place match goes to the active semifinal loser by walkover.
  - The withdrawn finalist keeps 2nd.
- **K:**
  - A 3rd-place match added after the final reopens the bracket, and the places become provisional again.
  - Finish is refused while it is pending.
  - After it is played, the 3rd/4th split is right.
  - Resetting a semifinal on a finalized bracket with a played 3rd-place match is refused.
  - Resetting the final on a finalized bracket works and reopens it.
  - Clear + Generate gives a fresh draw.
- **L:** a no-show set Active after the draw gets a clear note (Regenerate needed) and stays unplaced.
- **M:** a finalist withdraws, so the final is a walkover and the withdrawn finalist is 2nd. Undo goes Reopen → Active, and the final is open again.

##### HTTP layer (`se/http_walk.py`, output in `se/http_walk_out.txt`)

Logged in as `trassess_se` with my own cookie jar. These went through TournamentAjax:
- generate;
- `match/{mid}/{tid}` with Bouts and Participant ids, as the UI sends;
- a stale post, refused with `stale:1`;
- a directional-DQ result;
- reset, with ResetBlock/ResetAlso read first;
- re-record;
- `tiebreakerfor3rd`;
- `updateparticipantstatus` withdrawn, then active. The 3rd-place walkover was created, then undone.
- 3rd-place match and final;
- `completebracket`;
- `standings`.

Places: S01=1, S02=2, S03=3, S04=4, S05/S06=5. Leaderboard 5/4/3/2/1/1. All correct.

#### 5. Findings

**F1: Correcting through an automatically settled 3rd-place match: the refusal messages point at each other.** T2 (workflow; not a dead end), CONFIRMED.
- **Repro:** `se/scenarios.php A`. n=5, both semifinals played, 3rd place created, then semifinal loser S03 DQ'd, so the 3rd-place match is now an automatic walkover.
  - Semifinal ResetBlock: *"Reset the 3rd place match first: it was fought between the semifinal losers."*
  - 3rd-place ResetBlock: *"This result was automatic: S03 was disqualified. To undo it, set S03 back to Active…"*
- **Wider reach:** the same refusal hits any earlier match whose correction passes through an *automatic* semifinal. It was seen in random seeds 286, 287, 291, 353 and 389 during the first sweep, before the oracle mirrored the rule.
- **Code:** class.Tournament.php:3463–3470 (resetInfoForBracket) and 5141–5146 (resetMatchInternal). Both test `result !== ''`, so an automatic result counts as "fought".
- **Way out (it works):**
  1. Set S03 Active. This undoes the 3rd-place walkover and the semifinal walkover, and removes the 3rd-place match.
  2. Reset the match and record it correctly.
  3. DQ S03 again.
  4. Recreate the 3rd-place match.

  That is about 5 actions, and no message tells the organizer this route.
- **UI path:** Run view → tap the semifinal → Record Result sheet. Reset is hidden and the note shows the block (tpl:13984–13994).

**F2: Best-of is not enforced (a win the bouts do not support is accepted).** T2 in the UI / T3 through the API, CONFIRMED.
- **Repro:** `se/scenarios.php C`, on a best-of-3 bracket:
  - "1-wins" is ACCEPTED with bouts [1, 2], [], or [1].
  - [2, 2, 1, 1, 1, 1, 1] is ACCEPTED through the API.
  - Contradicting bouts ([2, 2] + 1-wins) and a tie are refused.
- **Code:** class.Tournament.php:3993–3998.
- **UI:** the Record Result sheet lets the organizer tap one pip a side and choose "X wins" (tpl:14036–14046). Track mode auto-commits only on a clinch (tpl:15419–15433), so it stays consistent.
- **Impact:** advancement always follows the reeve's chosen winner, so places are never wrong. Only the stored bout record can disagree with the format.

**F3: A DQ'd champion or finalist makes the places below move up, giving joint 2nd.** Intent question, CONFIRMED.
- **Repro:** `se/scenarios.php B`. n=4, Reopen, DQ the champion. Standings become S02=1, S03=2, S04=2, S01 unplaced. Report: 1:S02, 2:S03, 2:S04.
- **Code:** class.Tournament.php:5533–5559 renumbers the placed rows.
- Not scored as a bug.

**F4: Quick Bracket hint "Leave empty for a bye" contradicts what Start does.** T2 (usability), CONFIRMED (code plus run).
- quickbracket.js:343 shows the hint, but Start closes the gaps and gives byes to the top seeds (quick_seat_map class.Tournament.php:1501–1523; `scenarios.php E`).
- A run-note warns before Start (quickbracket.js:248–257), so this is friction, not a wrong result.

**F5: Track-mode bout pips are 22px on phones.** Usability, SUSPECTED (CSS read only).
- tpl:14609 `.tn-nu-track-pips .tn-bout-pip {22px}` is more specific than the 480px rule (32px, tpl:1239), and the `.tn-mobile` overrides (tpl:2197–2207) do not resize it.
- With best of 5 that is 10 pips 5px apart. A mis-tap that reaches a clinch auto-commits after 2.5s, with an undo toast.

**F6 (outside single elimination, flagged for the lead): entrants lost under concurrent load.** SUSPECTED, root cause not found.
- During the 7-reviewer parallel load:
  - **Ghost team entrants.** Team `AddParticipant` returned success, but the `ork_participant` row does not exist while its `ork_participant_teams` row does. Examples: tournament 3770 / bracket 10978 pid 158234, and tournament 3590 / bracket 10798. RR tournaments 3402 and 3591 show the same.
  - **"Save failed" refusals.** Individual `AddParticipant` occasionally returned "Participant save failed — check DB sql_mode…" (my seeds 306 and 446).
- **Effect:** an entrant silently goes missing from the draw.
- **Possible causes (unconfirmed):** the unscoped `DELETE … WHERE participant_id = $newPid` at class.Tournament.php:2711 (AssignTeamToBracket), or a partial rollback.
- **Query:** `SELECT pt.* FROM ork_participant_teams pt LEFT JOIN ork_participant p ON p.participant_id=pt.participant_id WHERE p.participant_id IS NULL`.
- Not counted in this score.

**Minor observations (no score impact):**
- **Reopen leaves the bracket `active`.** A Reopened elimination bracket with nothing to change stays active, with Provisional standings and no leaderboard points until someone presses Finish (tnFinishBracket tpl:18363). An organizer who reopens "to look" silently removes those points.
- **`random` seeding stores no seed numbers** (all 0), so the bracket cannot show seed badges after a random draw.
- **Misleading void-semifinal refusal.** The engine's 3rd-place refusal for a void semifinal says "a semifinal was a bye". It is effectively unreachable, because the banner needs two filled semifinals.

#### 6. UI path walk (template JS → TournamentAjax → model → library)

| Step | UI | Controller route | Library | Notes |
|---|---|---|---|---|
| Create | Add Bracket / wizard (tpl:6205, BestOf {1,3,5,7,9}, Seeding) | `tournament/{tid}/addbracket` | AddBracket | play-in choice in Edit Bracket only, when byes dominate (tpl:6341) |
| Quick Bracket | quickbracket.js → `quickbracket`, `bracket/{bid}/quickplace`, `quickstart` | create_quick_bracket / quick_place / start_quick_bracket | CreateQuickBracket, QuickPlace, StartQuickBracket (compact + ReorderSeeds + GenerateMatches) | verified (E) |
| Seed order | roster drag → `bracket/{bid}/reorderseeds` | reorder_seeds | ReorderSeeds | refused once active |
| Generate | tnGenerateMatches confirm with byes, rounds, left-out (tpl:10208–10251) | `tournament/{tid}/generate` | GenerateMatches → generate_single_elim → settleElimination | regenerate warns about the N results it deletes |
| Record | Record Result sheet tpl:13904; quick buttons tpl:14484; Track pips tpl:15419 | `match/{mid}/{tid}` | PostMatchResult → applyAdvancement → settleElimination | stale guard verified over HTTP |
| Correct | sheet Reset if no ResetBlock (tpl:13995), bracket menu (tpl:11976) | `match/{mid}/{tid}/reset` | ResetMatch | ResetBlock/ResetAlso come from the server, the same rules ResetMatch uses |
| Withdraw/DQ/Active | status menu → tnSetParticipantStatus (tpl:14376) | `bracket/{bid}/updateparticipantstatus` | applyParticipantStatus | refusals name the match to reset or the fighter to reactivate |
| 3rd place | banner once finals are set or the bracket is done (tpl:11180–11250) | `tournament/{tid}/tiebreakerfor3rd` | CreateTiebreakerMatch | "No, finish bracket" → completebracket |
| Finish/Reopen | banners, tnFinishBracket, tnReopenBracket (tpl:18334–18380) | completebracket / reopenbracket | CompleteBracket / ReopenBracket | |
| Standings | Standings tab → `tournament/{tid}/standings` | get_tournament_standings | GetStandings/assignEliminationRanks, GetLeaderboard | the report uses the same GetStandings (TournamentReport:43–67) |

Gaps between what the engine supports and what the UI reaches:
- Nothing the engine supports for single elimination is unreachable from the UI.
- The UI allows one thing the engine accepts without checking: a win the bouts do not support (F2).

#### 7. Intent questions

1. **DQ after the event.** Should the places below move up, with the semifinal losers becoming joint 2nd (current), or should the DQ'd place be vacated (F3)?
2. **Best-of.** Should an incomplete best-of be accepted as the reeve's call, for example when time expires (F2)?
3. **Match-level DQ.** A match result of "X disqualified" leaves X placed. Should it also set X's status?
4. **Performance Score seeding** rates individuals by their park, so park-mates tie and fall back to entry order. Is that intended?
5. **Withdrawn fighters keep the place they earned** (for example, a withdrawn finalist is 2nd). This is standard; please confirm for Amtgard.

#### 8. Ranked suggestions

Required to stay at or above 8:
1. **F1.** In resetInfoForBracket (class.Tournament.php:3463–3470) and resetMatchInternal (5141–5146), treat an `auto_resolved` 3rd-place result like an unplayed one: remove it and let settle recreate the walkover. Failing that, say "set <name> back to Active first". Effort S. → **8.2**
2. **F4.** Change the hint at quickbracket.js:343 to "Leave empty: Start gives byes to the top seeds". Effort S. → **8.3**

Required for 9–10:
3. **F2.** Client: confirm "Best of 3 not finished (1-1): save X as winner?" (tpl:14036). Server: refuse more than `best_of` bouts (class.Tournament.php:3993). Effort S. → **8.6**
4. **Single-elimination regression suite.** Turn `se_lib.php`, `run_fields.php` and `run_random.php` into PHPUnit tests:
   - seed-position properties for n=2..64;
   - n−1 contested bouts;
   - the placement tier formula;
   - 3rd/4th split;
   - leaderboard points;
   - a fixed-seed lifecycle compared to an oracle.

   Effort M. → **9.0**
5. **F5.** Make Track pips 36–44px under `.tn-mobile`, or wrap them onto their own line. Effort S. → **9.1** (pending the lead's phone check)
6. Store seeds for random, glicko2 and warrior draws so seed badges render. Effort S. Usability only.

#### 9. What I did NOT test

- No browser or Chrome checks (by rule). Usability is read from code only.
- Permissions: I used an admin-role account.
- Real two-reeve concurrency on one match. Only the stale-id guard was exercised, and the action-id dedupe not at all.
- Warrior and glicko2 seeding with real differing awards or ratings. Fixtures had none, so I checked only the tie fallback and read the sort code.
- Roster-level `UpdateRegistrationStatus` driving a single-elimination bracket. An existing test covers it.
- TournamentExport output.
- Quick Bracket sizes 24 and 32, and Quick Bracket double elimination.
- Collab replay (`GetChanges`) after resets.
- The root cause of F6.

</details>

### Double elimination

Lead changes: usability 6 → 5, tests 4 → 5. Cap 4 from shared S1.

**Lead browser check (375 px):** Grand Final reset banner buttons run off the right edge (confirmed). Canvas Reset buttons 68×22.

**Ranked fixes (lead-normalized):**

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1 | :5970-5975 | S | 7.0 |
| 2 | Wrap the Grand Final "Play reset / Waive rematch" buttons on phones; Standings scroll | `tn-gf-confirm-btns`; `.tn-tabs` | S | 7.3 |
| 3 | Confirm before "Waive rematch"; fix the empty-slot label in even losers rounds | `tpl:11072-11099`, `:11689`, `:11589` | S | 7.5 |
| 4 | New drop mapping (version 3, new brackets only): avoidable early rematches at 17+ fighters | :4220-4222 | M | 7.8 |
| 5 | Regression suite: size sweep, placement oracle, rematch-round assertion | tests | M | 8.1 |
| **Required to reach 9–10** | | | | |
| 6 | Decide what "disqualified" in Record Result means (today it is only a loss) | `tpl:4212` | S–M | 8.3 |
| 7 | "Reset this and everything after it", with a preview | engine + UI | L | 8.7 |
| 8 | Best-of check; fought-order `Order` column; phone Playwright tests | engine; tests | M | 9.0 |

<details><summary>Reviewer evidence, findings and untested areas</summary>

#### 2. Rules from first principles, and where the code differs
Written before reading the code:
1. **Winners bracket:** pad the field to a power of two with standard seeding; byes go to the top seeds and never meet each other.
2. **Losers bracket:** 2(k-1) rounds that alternate between minor rounds (losers-bracket survivors play each other) and drop-in rounds (they meet losers from the next winners round).
   - Round-1 losers pair among themselves.
   - Losers of winners round r drop into losers round 2(r-1).
3. **Drop mapping:** it should keep rematches away as long as possible:
   - pair round-1 losers from adjacent matches;
   - reverse the round-2 drop;
   - alternate reverse and half-swap after that.
4. **Grand Final:** the winners champion meets the losers champion. If the losers champion wins, a reset match decides it. Total fought matches: 2n-2, or 2n-1 with the reset.
5. **Invariant:** everyone except the champion is out after exactly two losses; the champion has 0 or 1.
6. **Placements:** 1st, 2nd, 3rd (losers-final loser), 4th, then shared 5-6, 7-8, 9-12 and so on. Byes reduce how many share a place.
7. **Bout order:** WR1, LR1, WR2, LR2, LR3, WR3, LR4 …, GF. Nobody is called twice at once and nobody waits on a bout whose fighters are unknown.
8. **Byes and walkovers:**
   - the loser of a bye delivers no one, so that slot is permanently empty;
   - a match with two dead slots is void, and voids propagate forward;
   - a withdrawn fighter forfeits what remains, and the walkover counts as their loss.
9. **Corrections:** a changed result invalidates everything downstream of both the winner's path and the loser's drop. Unwind latest-first and recompute the automatic results.

**Where the code agrees:** items 1, 2, 4, 5, 6, 7 (the UI's `tnBoutStage`, tpl:14944) and 8, all verified by running them.

**Where it differs:**
- **Item 3, partly.** The v2 mapping pairs round-1 losers from adjacent matches, which fixes the old round-2 rematch. But every later drop is reversed (4220-4222), which causes F1.
- **The `order` column:** it is winners-first (6486-6515); the UI uses stage order instead.
- **Waiving the reset:** allowed (7801-7854).
- **Minimum field:** 3 (3735).

#### 3. Lifecycle state machine and dependencies
- **Bracket status:**
  - setup → active by Generate (at least 3 active; non-active fighters left out with a note);
  - active → complete when the last non-void match is decided (`syncElimCompletion`);
  - complete → finalized by `CompleteBracket`;
  - complete or finalized → active by `ReopenBracket` (Finish re-completes when nothing is open), or by `ResetMatch` (organizer authorization needed when finalized);
  - active → setup by `ClearBracketMatches`.
- **Grand Final:**
  - GF1 won by the losers champion auto-creates GF2; finalize is refused unless WaiveReset=1, which deletes GF2;
  - resetting GF1 deletes an unplayed GF2; a played GF2 blocks the reset.
- **Reset blockers:** the reset is refused by any fought result downstream:
  - a later match on the same side;
  - the loser's losers-bracket match;
  - a Grand Final involving either fighter;
  - for GF1, a played GF2.
  Automatic results downstream are undone with the reset and settled again.
- **Participant status:**
  - Withdrawn or disqualified: forfeits what remains.
  - Active again: undoes only that fighter's forfeits. It is refused, with the route named, when a fought result depends on them or another withdrawn fighter's automatic result is in the way.
  - Finished brackets: status changes are locked until Reopen.

#### 4. Execution evidence
- **a. Field sizes.** Sizes 3-13, 15, 16, 17, 24, 31, 33 and 64, seeds 1-7, three Grand Final modes: 0 anomalies (sweep_s567.txt). Sizes 0, 1 and 2 are refused with clear messages. At generation, "Counts" equals 2n-2.
- **b. Randomized runs.**

  | Batch | Runs | Errors |
  |---|---|---|
  | 1 | 71 | 0 |
  | 2 | 38 | 0 |
  | 3 (15% withdrawals) | 80 | 0 |
  | first runs | 12 | 0 |

  Every step checked board consistency and concurrency. Batch 1 stopped early at seed 11 n=17 because the harness process hit the PHP memory limit, not because of the app; rerun alone, the case passes.
- **c. Rematches** (Python model, which agrees with the real library):

  | Fighters | Code: earliest rematch (per event) | Best found |
  |---|---|---|
  | 5-8 | losers round 3 | same (optimal) |
  | 9-16 | losers round 4 (0.9) | round 4 (0.77) |
  | 17-32 | losers round 4 (2.0-2.8) | round 5 (0.74) |
  | 33-64 | losers round 4 (4.2-6.4) | round 7 (0.67) |

  The old v1 mapping produced rematches as early as losers round 2.
- **d. Corrections:** see corr_out.txt. After each correction the board is consistent and the bracket re-completes.
- **e. Scenarios A-M** (scen_out.txt):

  | Scenario | Result |
  |---|---|
  | B: winners champion withdraws before the Grand Final | Both Grand Final matches become automatic wins; losers champion 1st, withdrawn champion 2nd. Reactivation works after Reopen and puts GF1 back in play. |
  | C: waive, reopen, confirmation match | Waive is refused unless explicitly requested. After waive and Reopen, the confirmation match is created and played correctly. |
  | D: reset order after finalize | Messages require GF2 before GF1, then the losers final; resetting GF2 reopens the bracket. |
  | E: match-level DQ | Counts as an ordinary loss (F2). Ties are refused. |
  | F: best-of | Incomplete series accepted (F6). |
  | G: stale and duplicate posts | Refused. |
  | H: withdrawal before the draw | Fighter left out, with a note. |
  | I: last fighter standing | Completes with the survivor as champion. |
  | J: final four withdraws | Completes with the remaining fighter as champion. |
  | K: withdraw then reactivate | Board restored exactly. |
  | L: teams | Placements match the oracle. |
  | M: clear and regenerate | Works. |

- **f. HTTP layer:** the full lifecycle passes.

#### 5. Findings
F1-F8 as listed in the summary.

#### 6. UI path walk
Every lifecycle step is reachable from the UI, and the controller and model pass requests straight through to the library:

| Step | UI entry point |
|---|---|
| Generate | tpl:10251 |
| Regenerate (two ActionIds) | 16226 |
| Call bouts (stage-sorted Next Up deck) | 14944-14987 |
| Record result (with stale guard) | 4192 |
| Reset (uses the server's block messages) | 11938 and 13992 |
| Withdraw / reactivate | 14392 |
| Grand Final banner (play or waive) | 11036 |
| Legacy confirmation match | 11100 |
| Finish | 18364 |
| Reopen | 18334 |

Nothing the engine supports is unreachable from the UI. The UI never sends a request the engine rejects or corrupts; only F6 needs a hand-made request.

#### 7. Intent questions
1. Should waiving the Grand Final reset be allowed?
2. Should a match-level DQ remove the fighter from the tournament?
3. Should a forfeit by the winners champion in GF1 go to the reset match, or end the event?
4. Is "place earned" on withdrawal intended? For example, a winners champion who withdraws before the Grand Final is placed 2nd.
5. Are shared places (5-6, 7-8 and so on) without a playoff the desired reporting?
6. Is a minimum of 3 fighters right for double elim?

#### 8. Ranked suggestions
**To reach 8:**
1. Alternate the drop mapping as a new `drop_map` version 3 in `elimLoserDest`; brackets already in play keep their current mapping. Effort M, overall about 7.4.
2. Add a confirmation to Waive. Effort S, about 7.5.
3. Fix the slot-2 label and remove the stale `slotIsBye` branch. Effort S, about 7.6.
4. Add a double-elim regression suite: a size sweep with the placement oracle, seeded withdrawal and correction runs, and a rematch-round assertion. Effort M, about 8.0.

**To reach 9-10:**
5. Settle what a match-level DQ means: remove the fighter or relabel the option. Effort S-M, about 8.2.
6. Add "reset this and everything after it", with a preview of the results it clears and an option to re-apply results whose fighters are unchanged. Effort L, about 8.7.
7. Check best-of completeness on the server. Effort S, about 8.8.
8. Write `order` in fought order, and add phone-viewport Playwright tests for the Grand Final banner, reset messages and Next Up deck. Effort M, about 9.0.

#### 9. Not tested
- Browser and phone rendering, and realtime between devices.
- Permission differences (admin account only).
- Old v1 brackets already in play (read only).
- Seeding methods other than manual.
- Simultaneous posts from two reeves.
- Whether export or print views sort by `Order`.
- How reports and the leaderboard render, beyond the standings data they share.

</details>

### Round robin

Lead changes: usability 6 → 5. Own caps RR1 and RR2 re-verified; S1 also applies (forfeit disqualification). The vanished team participants it noted are explained by shared L1.

**Lead browser check (375 px):** Run view usable; champion card cramped and the in-view standings table overflows. Standings tab clipped (10 columns, 724 px).

**Ranked fixes (lead-normalized):**

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1; resetting a tiebreaker result removes later unplayed tiebreaker rounds | :5970; :5117-5128, :3563 | S | 4.0 (RR2 still caps) |
| 2 | Refuse a status change once a tiebreaker has been fought, or void the tiebreaker rows; same for late returns | :8397-8453, :8526 | S | 6.8 |
| 3 | Reset button agrees with the server; skip unplaced rows when finding the tie for first | :3565 vs :5074-5083; :7955-7962 | S | 6.9 |
| 4 | Standings scroll on phones | `.tn-tabs` | S | 7.1 |
| 5 | Head-to-head applied to the still-tied subset, tiebreakers at any rank, order shown on screen (confirm intent first) | :5899, :7935, :7976; `tpl:5795` | M | 7.5 |
| 6 | Pools to Brackets button for round-robin and Swiss pools (needs TD2 fixed first) | `tpl:5763` | S | 7.6 |
| 7 | Tests for items 1–3 plus the tie banner over HTTP | tests | S | 7.8 |
| 8 | Hide or honor "Matches at once"; spread a late entrant's matches across rounds | `tpl:19042`, `:14983`; :8521 | M | 8.0 |
| **Required to reach 9–10** | | | | |
| 9 | Ring assignment; configurable tie and place-point policy; Playwright lifecycle tests | engine; tests | L | 9.0 |

<details><summary>Reviewer evidence, findings and untested areas</summary>

#### 2. Rules from first principles, and where the code differs

These are the standard league rules, written down before reading the code:
1. n entrants means n(n-1)/2 fixtures. The circle method gives n-1 rounds for even n, or n rounds with one bye each for odd n. A round-robin bye scores nothing.
2. No entrant twice in a round. With k rings, k concurrent matches share no entrant. Minimize back-to-back bouts.
3. Standings are recomputable from the match list: win 3, draw 1, loss 0. A forfeit or DQ result is a win for the opponent.
4. Tiebreakers in a declared order: points, then a head-to-head mini-table, which cleanly resolves a two-way tie. A circular 3-way tie needs another criterion or a playoff. Re-apply the criteria to whatever subset is still tied. A declared fallback covers genuinely unbreakable ties.
5. One declared withdrawal policy, applied to everyone: void all, forfeit the remainder, or keep played results. Reinstatement undoes exactly what the withdrawal did.
6. A late entrant meets everyone once without double-booking anyone.
7. Any correction invalidates whatever was built on the old standings (tiebreaker playoffs, seeded playoffs).
8. Tied places either split the place points or follow a declared rule.

Comparison with the code (`class.Tournament.php`):
- **Fixtures** (`generate_round_robin` 6597-6632): matches the rules. Odd fields get bye rows that never score.
- **Play order:** no ring assignment for round robin; every match gets ring 1. Concurrency conflicts appear when the ring count exceeds n/2 (F6).
- **Standings** (`recordTable` 5745-5826, `rankNonElim` 5840-5921): 3/1/0, and forfeit/DQ codes count as wins for the opponent. Matches the rules, and the oracle agreed everywhere.
- **Tiebreakers:** ranked by Points, then fewest Losses, then tiebreaker points (5900). No head-to-head. Only ties for 1st can be broken (`getRoundRobinTopTied` 7935-7964). The tiebreaker is a mini round robin among the tied entrants, its points accumulate across rounds, and repeat rounds involve only those still tied at the top. Differences: no head-to-head (S2); draws outrank wins and override head-to-head (S3); no breaking ties below 1st (S10); tiebreaker points are never invalidated when the tie changes (F1, F2).
- **Withdrawals** (`resolveRoundRobinWithdrawals` 8587-8656): rebuilt from status each time. Forfeit keeps played results and gives unplayed matches to the opponent. Annul voids all of the withdrawer's matches. A match between two non-active entrants is void. DQ defaults to forfeit but annul can be chosen, and DQ or annul leaves the entrant unplaced. Reactivation reverses it. Matches the rules, and the modal states the policy with a FIDE <50% default.
- **Late entrants** (`roundRobinAddLateFighter` 8481-8528): only for someone on the roster but left out of the draw. Odd field: they take the bye seats. Even field: one new single-match round per opponent. Correct pairing (S6), but the bouts are back-to-back (F7).
- **Corrections:** resetting a regular result drops a pending tiebreaker and refuses if one has been fought (5115-5128). Not applied to tiebreaker resets (F1) or status changes (F2).
- **Place points:** each tied entrant gets the full points of the shared place (9091-9146). Intent question.

#### 3. Lifecycle state machine

`setup → active → complete → finalized`, plus the joint-winners flag `tiebreaker_declined`.

- **Generate** (needs ≥2 active entrants; withdrawn/DQ entrants are left out of the draw): setup → active.
- **Last match decided**, or a status change that leaves nothing open: active → complete.
- **Finish** with no tie: complete → finalized. With a tie for 1st: stays complete, adds a Tied note, and the banner appears.
- **Run Tiebreaker:** complete → active. If only one active entrant is in the tie, they win it outright and the bracket goes straight back to complete.
- **Joint Winners:** complete → finalized, with declined = 1.
- **Reopen:** complete or finalized → active; the declined flag is kept.
- **Reset a match:** complete or finalized → active, and declined is cleared. Resetting on a finalized bracket needs organizer rights.
- **Clear / Re-generate:** back to setup, erasing all results.

Guards:
- Results can be recorded only while active.
- Status changes are refused on finished brackets ("Reopen first").
- Resetting a regular result is blocked once a tiebreaker has been fought, and deletes a pending one.
- Resetting a tiebreaker result doesn't delete later tiebreaker rounds (F1).
- Joint winners are blocked while a tiebreaker is pending. Finish is blocked while any match is open.
- Status changes ignore fought tiebreakers (F2).
- Pools to Brackets refuses to cut through a tie, and a tie below 1st can't be broken (S10).

#### 4. Execution evidence

- **Oracle:** `rr/lib.php` (`oracle_standings`). Inputs are only the results the harness posted, the statuses it set, and the match rows.
- **Field sizes** (`rr/fields.php`, seed base 1000, plus seeds 11–22 on sizes 2–7): table in the summary above. 0 standings mismatches in the middle, at the end and after tiebreakers. One champion every time. Ties of size 2 and 3 seen, with up to 4 repeat tiebreaker rounds (n=2, seed 15). The server's match count always equalled n(n-1)/2. Time for 64 entrants: 9.1s.
- **Concurrent rings** (`rr/window.php`): windows of k consecutive matches that put one fighter in two matches at once:

  | n | k=2 | k=3 | k=4 |
  |---|---|---|---|
  | 4 | 2/5 | 4/4 | 3/3 |
  | 5 | 2/9 | 8/8 | 7/7 |
  | 6 | 0/14 | 8/13 | 12/12 |
  | 7 | 0/20 | 8/19 | 18/18 |
  | 8 | 0/27 | 0/26 | 18/25 |
  | 9 | 0/35 | 0/34 | 18/33 |
  | 10 or more | 0 | 0 | 0 |

  `rr/rings.php`: Rings=3 is stored, but every match gets ring 1 in the same order as Rings=1.
- **Randomized** (`rr/rand.php`):

  | Run | Seeds | Steps | Standings mismatches | Status mismatches |
  |---|---|---|---|---|
  | Individuals | 1–10 | 629 | 0 | 0 |
  | Individuals | 0, 11–70 | 5,330 | 0 | 0 |
  | Teams | 0, 101–120 | 938 | 39 (all seed 113, shared-DB interference) | 0 |
  | Teams | 113–140 | 1,172 | 39 (all seed 133, same cause) | 0 |

  The individual runs covered 1,120 regular resets, 25 tiebreaker resets, 17 tiebreakers, 6 joint winners and 63 late joins. Seed 44 surfaced F3. These runs use the engine's own tiebreaker semantics, so they verify arithmetic and the withdrawal machinery, not the tiebreak policy.
- **Deterministic scenarios** (`rr/scen.php`, output in `rr/scen_out.txt`):
  - S1: circular 3-way tie; repeat tiebreaker rounds; joint winners blocked while a round is pending.
  - S2: A beat B, both 2-1; both rank 1 and a new match is needed.
  - S3: Y (0W-3T-1L) ranks above X (1W-0T-3L) although X beat Y.
  - S4 and S4b: F1.
  - S5: corrections around tiebreakers and reopen all work; 0 mismatches.
  - S6: late entrants; every pair once, no double-booking, back-to-back runs of 6 and 7.
  - S7: place points 5, 4, 4, 2, 1 with two tied for 2nd.
  - S8: DQ refused on a finished bracket, then works after reopen.
  - S9: F3.
  - S10: cut-line refusal with no way to break the tie; the same player is allowed in two pools.
  - S11: F2.
  - `rr/nocontest.php`: F4. `rr/bouts.php`: F9.
- **HTTP layer:** F1 and F2 reproduced over TournamentAjax with the trassess_rr account (tournaments 4270 and 4271; set-up in `rr/httpsetup.php` and `rr/showstd.php`). Responses were identical to the library calls.

#### 5. Findings

- **F1 (T1, confirmed): stale tiebreaker round overturns a corrected winner.**
  - Cause: 5117-5128 only clears pending tiebreakers when a regular match is reset; resetting a tiebreaker result leaves later rounds. 3563-3568 gives no warning either.
  - UI path: Reset button (tpl 11935-11960) or the result modal's Reset (13992).
  - Only escape: reset every first-round tiebreaker match, then reset and re-record a regular match.
- **F2 (T1, confirmed): old tiebreaker points decide a different tie.**
  - Cause: 8376-8462 and 8587-8656 rewrite the table without checking fought tiebreakers; Reset refuses the same kind of change at 5117-5122.
  - UI path: More → Reopen bracket → status menu → Disqualify or Withdraw → Annul (tpl 14268-14346) → Finish bracket (2820).
  - Also likely when a no-show returns after a tiebreaker (8526 removes only pending ones). Read only.
- **F3 (no wrong result, UI-reachable, confirmed):** Reset is enabled but the server refuses it. The button's check (3565) skips automatic results; the server's (5074-5083) counts them.
- **F4 (minor, confirmed):** a no-contest bracket's Finish names unplaced fighters as tied and never finalizes. `getRoundRobinTopTied` (7955-7962) doesn't skip unplaced rows. The existing test leaves one fighter active and misses this.
- **F5 (limitation):** only 1st-place ties can be broken. Pools to Brackets appears in the UI for ironman only (tpl 5758-5766).
- **F6 (usability, confirmed):** the "Matches at once" setting is ignored for round robin; the deck has no "fighter busy" check (tpl 14983-15135, 19042).
- **F7 (usability, confirmed):** a late entrant's matches all land back-to-back (8521-8523). Walk-ins need Re-generate (tpl 2802; `AddParticipant` 1359-1361).
- **F8 (intent):** no head-to-head, and draws outrank wins (5900). The round-robin standings screen never shows the tiebreak order (tpl 5795, 13178).
- **F9 (T3):** a tie is accepted against bout scores that show a winner (3994-3998). The UI works the result out from the bout pips.
- **F10 (suspected):** the mobile Bout List shows byes as not-ready "TBD" rows (tpl 15087-15129).

#### 6. UI path walk

Every lifecycle step goes from the template's JS through TournamentAjax and the thin model to the same library call:
- create bracket (addbracket)
- add entrants (addparticipant, setup only)
- no-show (updateparticipantstatus)
- generate
- score (`match/{mid}/{tid}`, with the stale-screen check)
- correct (`match/…/reset`)
- withdraw or DQ with forfeit/annul (updateparticipantstatus + Mode)
- reactivate
- tie banner (roundrobintiebreaker / roundrobindecline)
- Finish (completebracket)
- Reopen (reopenbracket)
- Re-generate (clearmatches)

The engine supports Pools to Brackets for round robin, but the UI doesn't offer it. The only thing the UI allows that the engine rejects is F3.

#### 7. Intent questions

1. Should head-to-head come before "fewest losses"?
2. Should ties below 1st be breakable, at least for pool cut lines?
3. Should tied places split place points or each take the full points (current)?
4. Should a complete bracket with an undecided tie for 1st award 1st-place points to every tied entrant (current)?
5. Are walk-ins after the draw meant to be impossible without re-generating?
6. Should the same person in two concurrent pools get a warning?

#### 8. Ranked suggestions

**Required to reach 8**

| # | Change | Where | Effort | Projected overall |
|---|---|---|---|---|
| 1 | Resetting a tiebreaker result also deletes later unplayed tiebreaker rounds, and says so | 5117-5128, 3563 | S | cap lifted (with #2) |
| 2 | Refuse status changes in a round robin with a fought tiebreaker ("Reset the tiebreaker first"), or void the tiebreaker rows; same for late returns | 8397-8453, 8526 | S | 6.8 |
| 3 | Make the Reset button's check agree with the server's | 3565 vs 5074-5083 | S | 6.8 |
| 4 | Skip unplaced rows when finding the tie for 1st | 7955-7962 | S | 6.9 |
| 5 | Head-to-head mini-table, applied recursively to whoever is still tied; tiebreakers at any rank; show the order on screen | 5899-5901, 7935, 7976; tpl 5795 | M | 7.4 |
| 6 | Pools to Brackets button for round-robin and Swiss pools | tpl 5763 | S | 7.5 |
| 7 | Tests for F1–F4 plus one HTTP-level test of the banner path | tests/Integration | S | 7.7 |
| 8 | Hide "Matches at once" for round robin or make the deck ring-aware; spread late entrants' matches into existing rounds | tpl 19042, 14983; 8521 | M | about 8.0 |

**Required to reach 9–10**

| # | Change | Effort |
|---|---|---|
| 9 | Ring assignment for round robin | M |
| 10 | Configurable tie policy per bracket, including splitting place points | M |
| 11 | Playwright lifecycle tests on desktop and phone widths | M–L |
| 12 | Bout List bye fix (F10) and server-side tie-vs-bouts check (F9) | S |

#### 9. Untested areas

- No browser checks at all.
- Two reeves acting at the same time.
- Team rosters with more than one member, and team withdrawal via registration status.
- Round-robin reports and exports, beyond confirming in code that they leave tiebreakers out.
- The playoff bracket built from a pool (the director reviewer covers it).
- Leaderboards across several brackets, and custom place-points tables.
- Effect of the different seeding modes on draw order.
- More than 64 entrants, and how a 2,016-match bracket loads in the browser.
- Real-time collaboration events for round-robin actions.

</details>

### Swiss

Lead changes: usability 6 → 5. Cap 4 from shared S1. F2 and F3 ruled not cap triggers.

**Lead browser check (375 px):** Standings tab clipped: 12 columns, 848 px in 365 px, only Rank, Participant, Park and Wins visible (F7 confirmed). F5 (edit says "updated") was not checked in the browser and stays Suspected.

**Ranked fixes (lead-normalized):**

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1 | :5970-5975 | S | 6.6 |
| 2 | "End after this round": void unfought rounds, then complete | :7795-7842; `tpl:2820` | S | 6.9 |
| 3 | Re-pair a wholly unfought next round on withdrawal; correct the confirm wording | :8443-8450; `tpl:14311` | S | 7.0 |
| 4 | Lock format, rounds and seeding on Edit while running; Standings scroll on phones | :781-803; `tpl:19011` | S | 7.3 |
| 5 | Correct a result in place without re-pairing fought rounds | :4890-4912, :3586-3608 | M | 7.7 |
| 6 | Seeded oracle tests plus an HTTP lifecycle test | tests | M | 7.9 |
| 7 | Don't accept a rematch just because the search budget ran out (15+ rounds, 32+ fighters) | :6236-6318, :6179 | M | 8.0 |
| **Required to reach 9–10** | | | | |
| 8 | Late entrants; "pair next round" control; area assignment; settle bye/Buchholz intent; browser tests | :1357-1361 and UI | L | 9.0 |

<details><summary>Reviewer evidence, findings and untested areas</summary>

#### 2. Rules from first principles vs the code

Written before reading the code:
1. **Rounds.** At least ceil(log2 n) rounds, so one undefeated fighter remains. No more than n-1 rounds (n for odd fields) without forced rematches.
2. **Round 1.** Seeded draws pair the top half against the bottom half. Random draws shuffle. In an odd field the lowest seed gets the bye.
3. **Later rounds.** Pair within score groups, with the fewest floats between groups and Dutch order inside a group.
4. **Rematches.** Never a rematch while a repeat-free pairing of the whole round exists.
5. **Byes.** One per fighter until everyone has had one. The bye goes to the lowest eligible score group, moving up only to avoid a rematch.
6. **Tiebreaks.** A defined treatment of byes, forfeits and withdrawn opponents.
7. **Withdrawals.** Withdrawn before pairing: not paired. Withdrawn after pairing: the opponent gets a forfeit win.
8. **Late entrants.** They join with 0 points.
9. **Corrections.** A wrong result is corrected in place. Pairings already played stand.
10. **Endings.** No dead ends, and the organizer can end the event after any round.
11. **Completion.** The bracket is done after the last round. A tie for first goes to tiebreaks or a playoff.

**Where the code matches:** rules 1–7, the pairing part of 10, and 11 are implemented.

**Where the code chooses differently (defined, not bugs):**
- A bye scores 3 points but adds 0 to Buchholz and Sonneborn-Berger.
- Tiebreak order is points, then Buchholz, then Sonneborn-Berger, then head-to-head (only when the whole tied group met), then fought wins, then tiebreaker-match points.
- There is no median-Buchholz and no cumulative score.

**Where the code differs:**
- **Rule 9:** a correction is refused once a later round has a fought result (F2).
- **Rule 10:** the event can't be ended after any round (F1).
- **Rule 8:** late entrants are not accepted (F4).
- **Rule 7:** the outcome depends on click order (F3).

#### 3. Lifecycle state machine

```
setup -> GenerateMatches -> active
active -> (last round resolved) -> complete
complete -> CompleteBracket -> finalized
complete -> (tie for first) -> stays complete, banner offers tiebreaker or joint winners
complete or finalized -> ReopenBracket -> active
any state -> ClearBracketMatches -> setup (erases everything)
```

**Generate** creates every round row up front; rounds 2 and later are empty placeholders.

**Pairing**
- Posting the last open result of round r runs `swissAdvance` (class.Tournament.php:4593). That pairs round r+1 immediately (`populate_swiss_round`, :6123).
- It keeps going through rounds with nothing to fight, and marks the bracket `complete` after the last round.
- Byes are recorded as wins when the round is paired (:6216).

**Reset of a round-r result**
- If later rounds are paired but unfought, it clears them (:4890). They are redrawn once the corrected result is posted.
- It is blocked if any later round has a fought result, or if a tiebreaker has been played.
- Byes and automatic walkovers can't be reset.

**Withdraw or disqualify** (:8376 and :4664)
- The fighter's open match becomes an automatic walkover for the opponent.
- Later rounds never pair them.
- If that walkover settles the round's last open match, the next round is paired at once.

**Reactivate**
- If nothing after the walkover has been fought, the walkover is undone and later rounds are cleared.
- Otherwise the fighter rejoins at the next round still to be paired (`swissRejoin`, :8536).

**Finish** (`CompleteBracket`) requires no open two-sided match.

**Tiebreaker**
- It is a mini round robin of the tied fighters, and it can repeat if they stay tied.
- A played tiebreaker blocks resetting regular matches.

**Bracket settings:** format, rounds and seeding are frozen after the draw. `UpdateBracket` ignores changes to them but still reports success (F5).

#### 4. Execution evidence

All runs used the real library in `ork3-php8-app`, with tournaments named `TRA-SW …`.
- Fighters were alias-only.
- I created fixture players `trassess_sw_1..10` (ids 194038–194047, empty email) for the team run.

**My oracle (`sw/lib.php`)** works from the raw match rows and checks:
- **Records and tiebreaks:** wins, draws, losses, Buchholz, Sonneborn-Berger, head-to-head and fought wins, with my own ranking.
- **Scheduling per round:**
  - Each fighter plays once.
  - Every active fighter is scheduled and no inactive one is.
  - A bye if and only if the field is odd.
- **Bye fairness:**
  - The fewest-byes rule.
  - The lowest score group, unless every lowest-score choice would force a rematch.
- **Rematches:** whether a repeat-free pairing existed, by exact search.
- **Small fields:** for 12 or fewer fighters, whether the engine's pairing is optimal, by exhaustive search.

**Field-size sweep** (random seeding, automatic round count, seeds 1–3; `sw/run.php`, output `sw/sweep_random.txt`):

| n | rounds | pairs checked | rematches | oracle failures | slowest pairing |
|---|---|---|---|---|---|
| 0 | refused, clear message | – | – | – | – |
| 1 | refused, clear message | – | – | – | – |
| 2 | 1 | 3 | 0 | 0 | 4 ms |
| 3 | 2 | 6 | 0 | 0 | 4 ms |
| 4 | 2 | 12 | 0 | 0 | 5 ms |
| 5 | 3 | 18 | 0 | 0 | 6 ms |
| 7 | 3 | 27 | 0 | 0 | 6 ms |
| 8 | 3 | 36 | 0 | 0 | 8 ms |
| 9 | 4 | 48 | 0 | 0 | 13 ms |
| 16 | 4 | 96 | 0 | 0 | 10 ms |
| 17 | 5 | 120 | 0 | 0 | 13 ms |
| 33 | 6 | 288 | 0 | 0 | 131 ms |
| 64 | 6 | 576 | 0 | 0 | 193 ms |

Every run finalized with exactly one first place.

**Seeding and round-count variants:**
- **Manual seeding** (order reversed via `ReorderSeeds`) at n = 2, 3, 4, 5, 8, 9, 16, 17: round 1 was exactly top half against bottom half, with the lowest seed on the bye.
- **Warrior, Performance Score and the two manual-adjust modes** at n = 9: clean.
- **Rounds = n-1 (n = 4, 6, 8, 10) and rounds = n (n = 5, 9):** complete schedules with no rematches.
- **n = 7 with 7 rounds:** two forced rematches. The oracle confirmed no repeat-free pairing existed.
- **More rounds than opponents:** rematches only when forced, and the engine picks the pair that met fewest times.

**Chaos runs** (`sw/chaos.sh`, output `sw/chaos.txt`): 110 runs with fixed seeds.
- **Field sizes:** n in 3, 5, 7, 8, 9, 12, 16, 17 with seeds 101–112; n in 33 and 64 with seeds 201–204; n = 10 with 7 rounds and seeds 301–306.
- **Events:** 149 in-round corrections, 83 withdrawals, 30 DQs and 14 reactivations, plus earlier-round corrections that triggered redraws.
- **Pairing results:** 3,432 pairings checked with 0 avoidable rematches and 5 forced ones.
- **Byes:** two byes moved up a score group, and in both cases the lower choices would have forced a rematch.
- **Completion:** all runs completed with oracle-exact standings.
- The one failure line (n = 9, seed 104) was a harness artifact, not an engine fault.

**Stress at large fields and many rounds:**
- **No avoidable rematches** at 64 fighters with 8–15 rounds, or 48/12, 33/10–12, 17/16, 16/15, 20/19.
- **Avoidable rematches did appear:**
  - 64/20, seed 401: rounds 18–20.
  - 33/20, seed 402: rounds 19–20.
  - 32/15, seed 417: round 15.
- Slowest result entry was 914 ms.
- **Direct pairing-search stress** (`sw/pairstress.php`): 2,610 rounds, with 10 avoidable rematches, all at 32 fighters and 18 rounds. Slowest call 2.1 s.

**Scenarios** (`sw/scen.php`, outputs `sw/scen_ABCD.txt` and `sw/scen_EFGH.txt`):
- **A:** the correction problem (F2).
- **B:** redrawing an unfought round works.
- **C:** heavy withdrawals never dead-end.
  - 7 of 8 fighters out: the bracket completes.
  - Down to 2 fighters who already met: forced rematches, then completes.
  - Everyone out: the last withdrawal is refused because the bracket already finished.
- **D:** late entrant (F4). The status workaround works and the fighter rejoins with a bye.
- **E:** teams work.
- **F:** results.
  - Best-of-3 bouts are validated.
  - Draws work, and a DQ result is a loss while the fighter stays active.
  - A status-DQ leaves the fighter unplaced and gives the next opponent a walkover.
- **G:** ties and reopening.
  - A 4-way tie gives a tiebreaker of 6 matches and cascades when still tied.
  - Reopening, resetting and re-recording a finalized bracket works.
- **G2b** (`sw/g2.php`): with 5 fighters and 3 rounds, two fighters finish 3–0 without meeting.
  - Buchholz picks the champion silently.
  - Rematch avoidance caused it, the same as standard Dutch pairing would.
- **H:** withdraw and rejoin, and undoing a mistaken withdrawal, both work.
- **HTTP layer** (`sw/http_drive.py`): add bracket, add participants, preview, generate, post, reset, stale post, withdraw, finish and standings all behaved correctly through `TournamentAjax`.

#### 5. Findings

**F1 — Can't end a Swiss early.** T1 workflow, confirmed.
- **Repro:** `sw/early.php`. Round 4 is paired and Finish refuses with "Cannot finalize bracket with unresolved matches (4 remaining)". `UpdateBracket` with 3 rounds returns success, but the round count stays 4.
- **Where:** class.Tournament.php:4625-4632 pairs instantly; :7795-7819 blocks Finish; :781-803 ignores the edit.
- **UI path:** More > Finish bracket (Tournametnew_index.tpl:2820 → `tnFinishBracket` :18364).
- **Organizer's only outs:** fake results, walkovers from withdrawing fighters (wrong standings), or Clear and Re-generate (erases everything).

**F2 — Correcting an early result after later fights means throwing those fights away.** T1 workflow, confirmed.
- **Repro:** `sw/scen.php A`. Resetting a round-1 result is refused with "Round 3 already has results. Reset the later rounds first…".
- **After following the instructions:** round 2 was redrawn as S2–S4, S3–S5, S1–S7, S6–S8, against the original S1–S3, S2–S4, S5–S7, S6–S8. So 4 round-2 fights and 1 round-3 fight have to be fought again.
- **Where:** class.Tournament.php:4892-4898 and :3586-3602; there is no edit-in-place (Tournametnew_index.tpl:13986-14014).
- **Standard practice** is to correct in place and keep played pairings.

**F3 — Withdrawals depend on click order.** T1, confirmed.
- **Repro:** `sw/ord.php`. Two fighters leave during round 2.
  - **Withdrawing in one order:** S8 collects two walkovers and S7 gets a free bye.
  - **Withdrawing in the other order:** S8 and S7 play a real match.
- **Where:** class.Tournament.php:8443-8450, :4664-4712 and :4579. Re-pairing an unfought round happens only on reactivation (:8556-8565), not on withdrawal.
- **UI path:** status menu (Tournametnew_index.tpl:14280-14320).
- **Confirm text:** the Swiss withdraw text "Their remaining matches count as losses" overstates it. Only the match already paired counts as a loss.

**F4 — No late entrants once the draw is made.** Confirmed.
- **Where:** class.Tournament.php:1357-1361; the bracket card shows "Roster locked" (Tournametnew_index.tpl:2802).
- **Hidden route:** a fighter who was withdrawn at the draw and is later set Active. The engine handles it well, but no organizer will find that route.

**F5 — Editing a running Swiss says "updated" but changes nothing.**
- **Engine part, confirmed:** class.Tournament.php:762-803 returns success while ignoring format, rounds and seeding.
- **UI part, suspected:** the Edit button is at Tournametnew_index.tpl:2804, the rounds field stays enabled (:19011), and the success message is at :6479.

**F6 — The pairing search gives up too early in very long events.** Confirmed.
- **What happens:** at 15+ rounds with 32+ fighters, the search's step limit (60,000 steps, class.Tournament.php:6276) runs out. It accepts a rematch even though a repeat-free pairing exists.
- **Second limit:** only 8 bye candidates are tried (:6179). Not hit in testing.
- **Reach:** the UI allows up to 20 rounds (controller.TournamentAjax.php:105). Typical 4–8 round events are unaffected.

**F7 — Swiss standings table on phones.** Suspected.
- **Layout:** 10 columns with no scroll wrapper (Tournametnew_index.tpl:13048-13053; CSS :979-994 and :1134-1160 only shrink padding).
- **Missing columns:** head-to-head and fought wins are never shown, so rows can look identical but rank differently.

**Minor:**
- Rounds can't be set to 1 by hand (1 means automatic). There's no cap at n-1, only a warning when rounds reach n.
- When everyone withdraws, the last fighter is locked in as champion.
- A one-off `AddParticipant` save failure appeared during concurrent runs. It isn't Swiss-specific and wasn't investigated.

**What works and should be said plainly:**
- Pairing quality, the bye rule and round-1 seeding.
- Tiebreak math, with a documented and consistent treatment of byes, forfeits and withdrawn or disqualified fighters.
- Completion, tiebreaker and joint winners, and reopening.
- In-round corrections and redrawing unfought rounds.
- Undoing mistaken withdrawals and rejoining after reactivation.
- Heavy withdrawals, teams, and protection against stale results.

#### 6. UI path walk

| Step | What the organizer touches | Where it ends up | Notes |
|---|---|---|---|
| Create bracket | Add Bracket form: rounds field relabelled "Swiss rounds", empty means automatic (Tournametnew_index.tpl:18990-19014); wizard stepper (:6789-6820) | addbracket (controller :343, rounds clamped 1–20 at :91-113) → `AddBracket` :479 | Clear wording |
| Add fighters | Bracket card buttons (:2795-2799) | addparticipant :693 → `AddParticipant` :1334 | Locked once running (F4) |
| Preview and generate | `tnDrawPlan` :10178 with rematch warning; `tnGenerateMatches` :10197 | generate :357 → `GenerateMatches` :3700 → `generate_swiss` :6528 | Fine |
| Record result | Result modal, draws allowed (:13884, :13964) | match :939 → `PostMatchResult` :3957 → advancement and pairing | Stale-result guard works |
| Reset or undo | Undo toast :16604; reset in the modal :13986-14014 with the server's reasons | reset :958 → `ResetMatch` :4927 | Clear reasons; limited by F2 |
| Withdraw, DQ, reactivate | Status menu :14280-14320 | updateparticipantstatus :863 → :8302 and :8376 | Notes are shown to the organizer; F3 |
| Standings | :13010-13180 | `GetStandings` :5224 | The UI never re-ranks; F7 |
| Finish | More menu :2820 → `tnFinishBracket` :18364 | completebracket :425 → `CompleteBracket` :7758 | F1 |
| Tie for first | Banner :13601-13690 | roundrobintiebreaker :403 and roundrobindecline :415 → :7976 and :8113 | Works and cascades |
| Reopen | :2817 and :10363 → :18351 | reopenbracket :438 → `ReopenBracket` :7887 | Keeps results |
| Re-generate | :16222-16238 | clearmatches :766 → `ClearBracketMatches` :6039 | Erases everything |
| Edit running bracket | Edit button :2804, rounds field :19011 | updatebracket → `UpdateBracket` :722 | Edits ignored, success reported (F5) |

I found nothing the UI allows that the engine corrupts.

#### 7. Intent questions

1. **Bye and tiebreaks.** A bye scores a full win and adds 0 to Buchholz, which pulls the bye recipient down in tiebreaks. FIDE uses a "virtual opponent" instead. Is that the intended Amtgard rule?
2. **Two undefeated fighters.** Should two fighters level on points who never met (G2b) get a playoff, instead of Buchholz deciding silently?
3. **Tiebreak order.** Head-to-head comes after Buchholz and Sonneborn-Berger, and there's no median-Buchholz or cumulative. Is that intended?
4. **Corrections.** Should a corrected result keep later fought pairings?
5. **Withdrawals after pairing.** Forfeit win for the opponent, or re-pair the round if nobody has fought yet?
6. **Automatic pairing.** There's no "pair next round" moment for the organizer to check results or handle withdrawals first. Is that intended?
7. **Rings.** For Swiss, "rings" means rounds, and there's no way to assign matches to fighting areas. Is that needed?
8. **Late entrants.** Should a running Swiss accept them?

#### 8. Ranked suggestions

| # | Change | Where | Effort | Effect | Projected overall |
|---|---|---|---|---|---|
| 1 | "End after this round": void the unfought rounds, then complete | class.Tournament.php:7795-7842; menu at tpl :2820 | S | workflow 5→6 | 7.00 |
| 2 | Re-pair an entirely unfought next round on withdrawal; fix the confirm wording | :8443-8450; tpl :14311 | S | math 8→8.5 | 7.18 |
| 3 | Lock format, rounds and seeding on Edit for a running bracket; add a phone scroll wrapper or hide columns | :781-803; tpl :19011, :979-994, :1134-1160 | S | usability 6→7 | 7.33 |
| 4 | Correct a result in place without re-pairing played rounds ("Change result") | :4890-4912, :4982-4988, :3586-3608; tpl :13986-14014 | M | workflow 6→7.5 | 7.70 |
| 5 | Turn the harness checks into seeded integration tests, plus a browser test of the Swiss lifecycle | tests/Integration/TournamentFormatsTest.php | M | coverage 6→8 | 7.90 |
| 6 | Check whether a repeat-free pairing exists before the search gives up, or scale the step limit with round count; lift the 8-candidate bye limit | :6236-6318, :6179 | M | math 8.5→9 | 8.08 |
| 7 | Accept late entrants into a running Swiss (reuse the rejoin path) | :1357-1361; tpl :2802 | M | workflow 7.5→8 | 8.20 |

**Required to reach 8:** suggestions 1–6, giving about 8.1.

**For 9–10:**
- Suggestion 7.
- Decide intent questions 1–3.
- A "pair next round" control and fighting-area assignment for Swiss.
- Phone layouts checked in a browser.
- Automated UI tests.

#### 9. Not tested

- Anything rendered in a browser; F5 and F7 are read from code only.
- Two devices recording at the same time; I read the locking code but didn't race it.
- Warrior and Performance Score seeding with real award data; all fixtures were unranked.
- Swiss reports, exports, leaderboard points and player history.
- Teams beyond a single 5-team run, and entrants linked to real player records.
- Dark mode.

</details>

### Ironman

Lead changes: no sub-score changes. Own caps IM1 and IM2 re-verified; TD2 and S1 also apply.

**Lead browser check (375 px):** Deck lays out well; long names truncate on the "won" button. F2 confirmed end to end in the real UI. F3 confirmed: the suggested challenger did not change after losing. Standings tab clipped.

**Ranked fixes (lead-normalized):**

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | Reuse a pending retry id only while the ring is unchanged | `tpl:18424-18432` | S | 4.0 (IM1, TD2, S1 still cap) |
| 2 | S1 and TD2 | :5970; :7541-7598 | S | 4.0 (IM1 still caps) |
| 3 | "Change winner" on a past fight, keeping its place in the log | new engine op + history UI | M | 5.9 |
| 4 | Record the loser; per-ring queue; let the scorer pick the real challenger on the deck | `tpl:12074-12100`, `:15738-15777` | S–M | 6.5 |
| 5 | A withdrawn holder vacates the ring | :7132-7142 | S | 6.9 |
| 6 | Enforce the clock on the server; a duration edit must not revive an old clock | :6952; :767-769 | S | 7.1 |
| 7 | One fight-numbering scheme, tiebreak key on Standings, phone Standings scroll, double-tap guard | `tpl` | S | 7.4 |
| 8 | Randomized replay test, correction-order test, JS retry test | tests | S–M | 7.7 |
| 9 | Fight-off for a tie at the top | engine + UI | M | 8.0 |
| **Required to reach 9–10** | | | | |
| 10 | Dethronings stat; draw/double-kill if wanted; horn-fight policy; two-device Playwright tests | engine; tests | L | 9.0 |

<details><summary>Reviewer evidence, findings and untested areas</summary>

#### 2. Rules from first principles, and where the code differs

Written before reading the engine.

1. **Rings and holders.**
   - Each ring has at most one holder.
   - A challenger from the line fights the holder. The winner holds the ring and the loser rejoins the line.
   - A ring with no holder starts with a fight between the first two in line.
   - One person cannot hold two rings or fight in two rings at once.
2. **Wins.** Every fight gives its winner one win. Draws and double-kills either replay or count for nobody (local rule).
3. **Streaks.**
   - The current streak is consecutive wins since the fighter's last loss or departure from a ring.
   - The best streak is the highest current streak ever reached.
   - Losing ends a streak, whether you held the ring or challenged it.
   - A holder who leaves (withdrawal, injury) ends their run.
4. **Dethronings.** A dethroning is a win by a challenger over a holder. It is a common ironman stat.
5. **Every stat is a pure function of the fight log in the order the fights really happened.** After any undo or correction, the stats must equal a replay of the corrected log in that real order.
6. **Time.**
   - One shared clock per ironman, the same on every device, and it survives reloads and locked screens.
   - At the horn, the fight in progress finishes and counts (common rule). After that, no more fights.
   - Pause stops the clock and stops recording.
   - Added time extends the event.
7. **Placement.**
   - Most wins first, then best streak. Some events add a third tiebreak; others hold a sudden-death fight-off or name joint winners.
   - Disqualified fighters are not placed.
   - Withdrawn fighters keep what they earned (local rule).
8. **Two scorers.** The same fight must never be saved twice, and a retry after a lost reply must never create a second fight or swallow a different one.

Where the code differs:

| Rule | Code | Verdict |
|---|---|---|
| 1 | Holder = last recorded winner on the ring (`class.Tournament.php:7132-7142`). There is no "seat a holder" step: the first fight's winner holds. The UI shows a fake display king (the Nth active seed) on empty rings (`tpl:12479-12482`, `15672-15675`). | Matches, apart from cosmetic issues |
| 1 | The server refuses a win by someone holding another ring (`6979-6984`). The UI blocks the same (`12631`, `12717`). | Matches |
| 2 | Winner only. The UI never sends a loser (`controller.TournamentAjax.php:774-790`). There are no draws (the tie is suppressed for ironman). | Intent question |
| 3 | The winner's streak goes up by 1. The previous holder of that ring is reset to 0. A losing challenger is untouched, which is equivalent because non-holders always have 0. A withdrawn holder keeps their streak until someone wins their ring. | Differs on withdrawal (F4, intent) |
| 4 | Dethronings are not tracked or shown anywhere. | Gap (intent / enhancement) |
| 5 | Stats are replayed in recorded order (`order`, `match_id`), not real order. Undo deletes; a re-record is appended. | **Differs: F1** |
| 6 | The clock is server-held and survives reloads. A client-side 10 s grace (`tpl:12291`, `12410-12417`) is followed by the `expire` op, which finalizes. The server does not check the clock beyond "paused" (`6952`). | Partly (F5) |
| 7 | Sort is Wins, then best streak, then current streak, then losses (always 0, since no loser is recorded) (`5454-5482`). DQ is unplaced, withdrawn is placed. A full tie gives joint champions; there is no fight-off. | Matches mostly; F7 intent |
| 8 | ActionId dedupe on the server, plus a stale-ring guard (`LastFightNum`/`LastFightId`). A client retry cache keyed on (bracket, ring, winner) for 10 minutes. | Server correct. **Client wrong: F2** |

#### 3. Lifecycle state machine and dependencies

```
Bracket: setup --Generate ("Start ironman", needs >=2 active)--> active --Finish/End early/expire--> finalized
         finalized --Reopen--> active   (fights kept)
         active (paused clock only in UI) --Erase N fights and restart (ClearBracketMatches)--> setup (fights deleted, clock idle)
Clock (timed only; latest 'ironman_timer' event): idle --start--> running --pause--> paused --resume--> running
         running --(remaining 0, client grace 10 s, any reeve device calls expire)--> ended + bracket finalized
         running/paused --end (organizer)--> ended + finalized
         paused/ended --reset--> idle (fights kept);  paused/running --addtime--> +N s;  ended --addtime--> paused with N s left
Fight:   record (active, not paused, >=2 active fighters, winner active, not holding another ring, ring <= Rings,
         seen ring state matches) ; undo = latest fight of one ring only (active bracket; refused when finalized)
Fighter: active <-> withdrawn / disqualified at any time while not finalized (status only, no cascade)
Rings:   can be raised to 8 at any time; can be lowered only down to the highest ring that has a fight; locked when finished
```

Dependencies and cascades:
- An undo replays every participant's stats (`RecomputeIronmanStats`).
- GetStandings also replays and self-heals on every read (`5440`).
- Finish stops the clock (`7856-7865`).
- Erase resets the clock to idle and zeroes the stats (`6080-6089`).
- Reopen leaves the clock "ended". The UI then needs +1m and then Resume before fights can be recorded again.
- Withdrawal does not vacate a ring on the server.

#### 4. Execution evidence

##### 4.1 Field-size matrix, mode A (corrections made at once)

Command: `run_matrix.sh` → `im/matrix_A.jsonl`, table in `im/table_A.md`. The simulation is `im/sim.php N RINGS SEED STEPS A [DUR]`. It is a physical model of the event:
- per-ring holders and one shared line;
- 8% of taps name the wrong fighter and are then undone and re-tapped;
- 5% of taps are accidental double-taps, then undone;
- 10% of fights also get a second scorer's tap from a stale screen (which must be refused);
- one retry with the same ActionId (must deduplicate);
- withdrawals (including current holders), reactivations and DQs;
- pauses on timed runs (a tap while paused must be refused);
- rings opened mid-run, up to 8;
- then Finish, a check that the bracket is locked, and Reopen.

The oracle is `im_oracle()` in `im/lib.php`. I wrote it independently from the rules in §2, with the "withdrawal does not end the run" policy so that it matches the engine.

| N | Result |
|---|---|
| 0 | Rings 1/2/4/8 and timed: Generate refused ("Need at least 2 active participant(s)"); bracket stays in setup |
| 1 | Same as N=0, plus a win is refused ("An ironman needs at least two active fighters.") |
| 2, 3, 4, 5, 7, 8, 9, 16, 17, 33, 64 | Rings 1, 2, 4, 8 plus timed 2-ring runs, seeds 1000+10N+R and 6000+: **0 mismatches** in wins, best streak, current streak, rank and ring holder. 0 drift in the stored stat columns before the self-heal. Exactly 1 oracle champion in every run. Finish → finalized and not provisional; tap and undo refused; Reopen → active |

Totals: 55 completed runs, 8,794 recorded fights, 698 wrong-name taps undone, 416 double-taps undone, 811 stale second-scorer taps refused, **0 mismatches**.

Three runs first failed in setup with "Participant save failed — check DB sql_mode and table constraints" from AddParticipant. This was intermittent while the other reviewers were loading the DB. Rerunning them with a retry passed. This is a registration-side observation, not an ironman one.

##### 4.2 Mode B: corrections made after 1 to 3 more fights on other rings

Command: `run_B.sh` → `im/matrix_B.jsonl`. 63 runs (N = 5, 8, 9, 16, 17, 33, 64; rings 2/4/8; 3 seeds each), 13,117 fights, 1,101 wrong taps.

In 6 runs (seeds 7821, 7822, 7841, 7882, 7921, 8683), re-tapping the corrected fight was refused with "This fighter is holding ring X". The fighter held another ring only because a second wrong tap was still waiting to be fixed. My scripted scorer gave up, so a result was lost. A human scorer who reads the message can fix the other ring first.

The random runs rarely show the silent streak damage, because in my line model the loser goes to the back of the line. The deterministic scenario in §4.3 (S1/S1b) shows it.

##### 4.3 Targeted scenarios

Script `im/targeted.php`, output `im/targeted.out`; plus `im/s1b.php` / `s1b.out` and `im/timer_real.php` / `timer_real.out`.

- **S1 / S1b, correction reorders the log:** wrong champion (F1).
- **S2:** the "holding ring" refusal during a pending correction is recoverable.
- **S3:** a reactivated former holder is refused on another ring (F4).
- **S4:** a withdrawn holder ranks above an active fighter on current streak (F4).
- **S5:** a tie for first is split by current streak. A full tie gives joint champions. `CreateTiebreakerMatch` refuses ironman (F7).
- **S6 and `timer_real`** (a real 1-minute clock, no manipulation):

  | Action | Result |
  |---|---|
  | `expire` at 30 s | refused |
  | win at 65 s, before any device called expire | accepted (F5) |
  | `expire` | finalized |
  | win after finalize | refused |
  | Reopen | clock "ended" |
  | win via the API on the reopened bracket while the clock is ended | accepted (F5; the UI blocks it) |
  | +1m | paused with 60 s left |
  | Resume | running |
  | End | finalized |
  | time limit set to 0 while running, then back to 1 at 65 s | old clock reappears already expired; first `expire` finalizes the bracket (F6) |
  | win on a timed bracket whose clock was never started | accepted (F5) |

- **S7:** after Erase (bracket back in setup, clock idle), a stale tap on a ring that never had fights is accepted and flips the bracket to active with the clock idle (F5).
- **S8:** ring rules hold. A ring with no fights can be closed, a ring with fights cannot, 9 rings is refused, and a tap on a closed ring is refused.
- **S9:** undo rules hold:
  - an undo naming an old FightNum is refused;
  - a retried undo with the same ActionId reports a duplicate and undoes nothing more;
  - a second device's undo is refused with "already undone";
  - undo on an empty ring is refused;
  - fight numbers are reused after an undo (harmless; the `LastFightId` guard covers it).

##### 4.4 Truly concurrent HTTP, through TournamentAjax and php-fpm

Scripts `im/conc.mjs`, `im/conc3.mjs`, `im/rawcheck.php`; output `im/conc.out`.

| Test | Result |
|---|---|
| 12 parallel taps, all from the same seen ring state | 1 saved, 11 refused as stale |
| 10 parallel retries with the same ActionId | 1 saved, 9 reported as duplicate |
| 8 rings × 40 taps in parallel | 320/320 saved; 320 distinct fight numbers; stored stat columns 0 drift from replay |
| 6 parallel undos of the same fight | 1 undone, 5 refused as stale |
| Undo racing a tap on the same ring | one wins, the other is refused as stale |
| 4 parallel Finish presses | one finalization (seq 203); the other three got "ok" with seq 0 and created no extra event |

The tournament row lock (`SELECT ... FOR UPDATE`, InnoDB) serializes recording correctly.

##### 4.5 Client JS run in node against the live server

The functions were copied word for word from the template.
- `im/jsretry.mjs` uses template lines 18392-18514 (in `send_fn.js`). Output: `jsretry.out` (F2).
- `im/jsqueue.mjs` uses lines 5007-5018 and 12026-12100 (in `queue_fn.js`). Output: `jsqueue.out` (F3).

#### 5. Findings

##### F1. T1 CONFIRMED: correcting a wrong tap with Undo and re-tap reorders the fight log and gives a wrong champion (multi-ring)

**Where:**
- `RecordIronmanWin` always appends (`class.Tournament.php:6985-6996`, `order = MAX+1`).
- `UndoIronmanFight` hard-deletes (`7426`).
- Stats replay in recorded order (`7081-7104`).
- No operation corrects a fight in place: PostMatchResult refuses ironman (`4963`).

**Reproduction:** `im/s1b.php` (output `s1b.out`), on 2 rings:
1. A wins #1 and #2 on ring 1.
2. On ring 1, C beats A, but the scorer taps D.
3. A goes to ring 2 and beats B.
4. The scorer notices and uses "Undo last fight" on ring 1, then taps C.

Because the corrected fight is now #6, after A's ring-2 win (#5), the replay gives A a streak of 3 that never happened (#1, #2, #5), and resets A's current streak while A is actually holding ring 2.

Final standings after both reach 4 wins:

| | Engine | Truth |
|---|---|---|
| A | best 3, **rank 1** | best 2, rank 2 |
| E | best 2, rank 2 | best 2, cur 2, **rank 1** |

The wrong champion carries into GetLeaderboard (`im/lb.php 4119`: F1 = A, 1st, 5 points).

The same mechanism is behind the "minute 12 / minute 47" problem. To fix an old mistake you must undo every later fight on that ring and re-tap them all. Every re-tapped fight lands after all the other rings' fights since minute 12. Any fighter who moved between rings in that window gets replayed in the wrong order.

In 6 of 63 random mode-B runs, re-tapping was also refused ("This fighter is holding ring X") because an undo briefly makes one fighter the holder of two rings (`targeted.out` S1: "kings now {1:A, 2:A}").

**UI path:** Run view → ring Fight History "Undo last fight" (`tpl:12174-12188`) or the deck's "Undo fight #N" (`tpl:15800-15821`) → in-page confirm → `tnIronmanUndo` (`18483`). Then tap the winner on the deck or grid.

##### F2. T1 CONFIRMED: after a lost reply, the king's next real win is silently dropped as a "duplicate" (lost result)

**Where:** `tnIronmanSend`, `tpl:18415-18432`, together with `18446-18451` and `18471-18474`. When the reply is lost, the action is cached under (bracket, ring, winner) for 10 minutes. The next tap of the **same winner on the same ring** reuses that ActionId and the old seen state, even when the refreshed data already shows the first fight saved. The server rightly answers "duplicate" (`6920-6940`), so the new fight is never written. The client treats the answer as success. The only sign is a toast, "That fight was already saved (#N): nothing was recorded twice.", which reads as reassurance. The deck path simply refreshes (`15762`).

**Reproduction:** `node --no-maglev im/jsretry.mjs <tid> <bid> <king> <chal>`, output `im/jsretry.out`:
1. Fight 1 is saved.
2. Fight 2 is saved, but its reply is lost.
3. The resync shows 2 fights.
4. The king wins fight 3 and the scorer taps the king. The reply is `status 0, Duplicate 1, FightNum 2`, and the server still has **2** fights.
5. Fight 4 is saved as #3. One real win is gone.

**UI path:** any recording surface on a phone with a flaky connection:
- the deck "King won" button (`15776`);
- a grid card (`12742`);
- quick entry (`12640`).

The error text tells the scorer the retry is safe ("it is never saved twice").

##### F3. T1 (induces wrong winners), CONFIRMED logic: the Next Up deck's suggested challenger is almost always wrong, and the same on every ring

**Where:**
- `computeIronmanQueue` (`tpl:12074-12100`) finds losers from `Participant2Id`, which is always 0 because the UI never sends a loser. So `lastLossIdx` is never set.
- "Appeared" only counts winners.
- The queue is global, not per ring.
- Result: the suggested challenger is the lowest-seed fighter who has never won, on every ring, forever.

**Reproduction:** `im/jsqueue.mjs` (output `jsqueue.out`): with 2 rings, after fights involving F1 to F6, both rings keep offering "Challenger F2". At the start, ring 1 shows F1 vs F2 and ring 2 shows F2 vs F1.

**UI path and impact:** the deck is the primary recording surface on both phone and desktop. The full grid is hidden behind "All fighters" (`tpl:19332-19356`). The deck has exactly two buttons: "<King> won" and "<suggested challenger> won" (`15776-15777`). When a different challenger wins, the scorer must open "All fighters" and find the right card in ring N's grid. A fast scorer tapping "challenger won" records the wrong person.

I did not apply the score cap for this one, because a human has to tap the wrong button. It is the biggest usability risk.

##### F4. T1-minor CONFIRMED: a ring holder who withdraws still holds that ring on the server

**Where:** `ironmanRingKings` ignores status (`7132-7142`), used by the cross-ring check (`6979`). The UI's `allKingRing` drops withdrawn holders only while they are withdrawn (`12475`).

- **(a) Reactivated holder is blocked.** A reactivated former holder cannot win on any other ring until someone wins their old ring. `targeted.out` S3: "A (back in line) wins on r2 → REFUSED: This fighter is holding ring 1". The UI shows them as King of Ring 1 again and blocks their card elsewhere. Workaround: someone else records a fight on the old ring. Recording A's win on ring 1 instead would give wrong stats.
- **(b) Withdrawn holder keeps a current streak.** That streak counts as the third tiebreak. S4: A (2 wins, best 2, withdrew while holding) ranks **1st** over an active B (2 wins, best 2, dethroned) only on current streak, 2 vs 0. It is listed under intent questions as well.

**UI path:** Brackets tab → fighter status → Withdrawn, then Active.

##### F5. T3 CONFIRMED: the server does not enforce the clock; only the UI gates recording

**Where:** `RecordIronmanWin` checks only "paused" (`6952`) and "finished" (`6949`). It accepts wins when:
- the clock was never started on a timed bracket (S6);
- the clock is running with no time left, before any device calls `expire` (`timer_real`: a win at 65 s of a 60 s clock was accepted);
- the clock is ended on a reopened bracket (`timer_real`);
- the bracket is back in **setup** after Erase. S7: a stale tap on a ring that never had fights was accepted, and the bracket flipped to active with the clock idle.

The UI gates all of these (`_timerUnlocked`, `tpl:12293`; `imTimerUnlocked`, `15593-15600`). The only UI route is a stale or sleeping second device in the short window before it repaints, or an empty ring after Erase.

There is also no server-side definition of "the fight in progress at the horn counts". The 10 s grace exists only in the client, and if no reeve device is open at the horn, nothing finalizes until one opens.

##### F6. T2 CONFIRMED: turning a running ironman's time limit off and back on finishes it immediately

**Where:**
- UpdateBracket lets `DurationMinutes` change on a running ironman (`767-769`).
- The stored "running" clock event is not reset.
- With the limit at 0, Timer is hidden.
- Setting the limit back revives the old run, already expired. The first reeve screen calls `expire` and the bracket is finalized.

**Reproduction:** `timer_real.out`, bracket B: "B set time limit back to 1 at 65s → running rem=0 expired=true; B expire → finalized".

**UI path:** bracket menu → Edit bracket → Duration. Recovery: Reopen, then Reset clock. This is not a dead end.

##### F7. Intent: ties for first

The sort is wins, best streak, current streak. Fighters equal on all three are joint champions (S5 sharing, and the "Joint Champions" banner at `tpl:12443`). There is no fight-off: `CreateTiebreakerMatch` answers "Not a single-elimination bracket". The only escape is "Pools to Brackets", a whole elimination playoff.

##### F8. Usability CONFIRMED by reading: fight numbers disagree between screens

- The ring cards, Fight History and Undo labels count fights **per ring** (`tpl:12178`, `12181`, `12203`, `15693`, `15810`).
- Server messages and toasts use the **global** fight number (`class:6932`, `6971`, `7415`, `7424`; toast `tpl:18451`).

Example: ring 2 shows "Fight #12" while the toast says "Another scorer just recorded ring 2 (fight #37)" or "already saved (#37)". At a field this makes "which fight?" hard to answer.

##### F9. Minor SUSPECTED (read only): desktop grid after a duplicate reply shows "🏆 undefined"

**Where:** on a `Duplicate` reply, `tnIronmanApplyWin` takes the fast path, because `KingChanged` is absent (`tpl:12121`). It then writes `d.WinnerWins`, which is undefined, into every card for that fighter (`12135`). It also bumps the "Fight #" badge (`12148`) although nothing new was saved. Corrected on the next full render.

##### F10. Minor: other UI gaps

- **No double-tap guard by time.** Two taps on the same winner within a second or two both save, because the second carries the new local fight. Undo is the remedy.
- **Grid card taps save at once with no confirm.** In a 64-fighter × 8-ring grid a scrolling thumb can record a win.
- **Dethronings are not tracked.** There is no screen or column that shows them.
- **No standings key for ironman.** The Standings tab has none (`tpl:5795` skips it), so organizers are not told the tiebreak order.

##### What works and should be said plainly

- The stats engine is correct for every recorded order, verified against my own replay on 8,794 random fights.
- The stored stat columns never drifted, including under 8-way parallel recording.
- The stale-ring guard (`LastFightNum` plus `LastFightId`) stops two scorers or a stale screen from saving one fight twice.
- ActionId retries deduplicate correctly on the server.
- Parallel undos and undo-versus-tap races are exact.
- Finish, Reopen and add time all work, and the clock survives reloads because it lives on the server.
- Rings can be opened mid-run, and closing a ring that has fights is refused.
- Fields of 0 and 1 are refused cleanly, and 2 to 64 fighters across 1 to 8 rings work.

#### 6. UI path walk

Template: `orkui/template/revised-frontend/Tournametnew_index.tpl`. Controller: `controller.TournamentAjax.php`. Model: `model.Tournament.php:197-207`.

| Step | UI | Endpoint → library | Notes |
|---|---|---|---|
| Create | Wizard: method "Ironman", Rings (max 8, `6803-6805`), Duration step (`6827-6916`); Team disabled (`6606-6620`) | AddBracket (`594-598`) | Gating consistent with the server |
| Add fighters | Brackets tab / Add participant | AddParticipant | Intermittent save failures under concurrent load (§4.1) |
| Start | Timer bar "Start ironman" (`12326`, canManage, at least 2 active) | GenerateMatches (`3906`, no matches written) | Then the clock: "Start" (`12339`) → `ironmantimer` start |
| Record | Deck "<King> won / <Challenger> won" (`15738-15777`); grid card tap (`12734-12750`); quick entry by number (`12598-12664`), both behind "All fighters" | `ironmanwin` (`774-796`) → RecordIronmanWin | F2, F3; the controller clamps RingNumber to 8 |
| Undo | History "Undo last fight" (`12174`) / deck undo (`15800`), in-page confirm | `ironmanundo` → UndoIronmanFight | Latest fight per ring only; F1, F8 |
| Pause / Resume / +1m / Reset clock / Erase and restart / End early | Timer bar (`12345-12394`); Erase only while paused | `ironmantimer`, `clearmatches` | Pause hidden during the grace; F6 |
| Expire | Automatic on reeve screens after a 10 s grace (`12397-12419`) | `ironmantimer` expire | F5 (no server enforcement) |
| Withdraw / reactivate | Brackets tab status ("They stop fighting and keep their wins", `14312`) | `updateparticipantstatus` → `applyParticipantStatus` (status only) | F4 |
| Rings mid-run | Edit bracket → Rings (`3596`, `19022-19032`) | UpdateBracket (`803-818`) | Works |
| Finish (untimed) | Timer bar Finish (`12336`) / bracket menu (`2812-2813`) | `ironmantimer` end | Works |
| Reopen | Timer bar "Reopen bracket" (`12330`) / menu (`2817`) | ReopenBracket | Then +1m and Resume for timed brackets |
| Results | Champion banner and podium (`12425-12453`), Standings tab (`5805-5869`), leaderboard | GetStandings / GetLeaderboard | F1 propagates; no key for the tiebreaks |
| Playoff | Standings → Pools to Brackets (`5763-5766`) | PoolsToBracket | Not tested |

Engine capability with no UI: `LoserId` (recording the loser). The client never sends it, and that is the root cause of F3 and of the losses tiebreak being meaningless.

The UI allows nothing that the engine then corrupts, except F1, where both layers allow the correction and the result is wrong.

#### 7. Intent questions

1. **Withdrawing while holding a ring.** Should it vacate the ring and end the run immediately (my first-principles rule), or keep the holder until someone else wins there (the engine)? This decides F4 (a) and (b).
2. **The fight in progress at the horn.** Is a fixed 10 s client grace the rule? Should the server accept a fight finished after time, and for how long?
3. **Ties for first.** Joint champions, or a sudden-death fight-off? Is current streak (who holds at the horn) an accepted second-to-last tiebreak?
4. **Draws and double-kills.** Should they be recordable (no winner, both back in line)?
5. **Should dethronings be a stat?**
6. **Withdrawn fighters.** Should they be placed (and able to win) on their record? Currently yes.

#### 8. Ranked suggestions

Ranked by score gained per effort, with cumulative projections.

##### Required to reach about 8

1. **F2 retry swallow (S).** In `tnIronmanSend` (`tpl:18424-18432`), reuse a pending ActionId only while the ring still looks exactly as it did when the request was sent (`tnIronmanRingLastFight(bid, ring)` still equals `[pend.last, pend.lastId]`). If the ring has moved on, drop the pending entry. If our fight landed, a fresh tap is a new fight; if someone else's landed, the server refuses it as stale.
   - Better: when the resync arrives, resolve the pending entry by ActionId, since the event feed carries `action_id` (`tnIsOwnAction`).
   - Also stop presenting a duplicate reply as success when the ring state differs.
   - Lifts one cap trigger; the other remains.
2. **F1 correction in place (M).** Add `CorrectIronmanFight(MatchId, WinnerId)`. It changes `participant_1_id` while keeping `order`, then replays, and checks the cross-ring holder rule against the replay rather than against the current holders. Expose it as "Change winner" on each Fight History row, so a minute-12 fix is one tap and keeps the real order.
   - At least, warn in the Undo confirm when other rings recorded fights since, involving the same fighters.
   - Lifts the cap: **about 5.9** (math 7, workflow 6).
3. **F3 deck challenger (S-M):**
   - Record the loser. When a challenger wins, send `LoserId` = the holder. When the holder wins, the challenger is the one the scorer tapped, or picked from the chips.
   - Make the queue per ring.
   - Turn the "On Deck" chips into tappable "this person won" buttons, and add a number field to the deck so a scorer never needs the grid.
   - **About 6.5** (usability 6).
4. **F4 vacate on withdraw (S).** In `ironmanRingKings` (`7132`), skip holders who were withdrawn or disqualified after their last win, or vacate on the status change. End their current streak per intent question 1. Keep the UI (`12475`) in step.
   - **About 6.9** (math 8, edge 7).
5. **F5 / F6 clock enforcement (S):**
   - In RecordIronmanWin (`6952`), refuse on a timed bracket when the clock is idle or ended, when the bracket is in setup, or when it is running past duration + grace (server-side grace constant).
   - In UpdateBracket (`767-769`), when a running ironman's `DurationMinutes` changes, emit a matching clock event (reset to idle, or rescale) so an old run cannot revive.
   - **About 7.1.**
6. **Tests (S-M).**
   - Port `im/sim.php` (both modes) to an integration test with fixed seeds.
   - Add a test for the F1 ordering case and for F4.
   - Add a JS unit test (node) for `tnIronmanSend` retry and `computeIronmanQueue`.
   - **About 7.4** (coverage 8).
7. **F8 one fight-numbering scheme (S).** Show the global # in history and undo, or send per-ring numbers in server messages. Add an ironman standings key. Fix the F9 undefined render. Add a 1.5 s same-winner/same-ring double-tap confirm.
   - **About 7.7** (usability 7, workflow 7).

##### For 9-10

8. An ironman fight-off for a tie at the top, using a single bout or the existing CreateTiebreakerMatch (M).
9. A dethronings stat and column (S).
10. Draw / double-kill recording if intent says so (S-M).
11. A server-side "fight in progress at the horn" policy with a configurable grace (S).
12. Playwright coverage of the deck, the timer bar and two-device stale taps (M-L).

#### 9. Not tested

- Any real browser or phone rendering, real touch, lock-screen behaviour, and real network loss. I simulated network loss in node against the live server.
- Realtime delta feed between devices (GetChanges / seq polling), and memcache seq publishing.
- Pools to Brackets from an ironman.
- TournamentExport (CSV/XLSX) for ironman, and the report pages beyond GetLeaderboard and GetTournamentStandings.
- Permissions: non-admin reeves and organizer-reeve splits.
- Legend status, and team mode (gated off for ironman, and the gate held).
- Clocks longer than 1 minute, and device clock-skew measurement.
- Undo when its reply is lost (code read only: the ActionId is cached per fight and ring, which looks right).

</details>

### Points

Lead changes: math 7 → 8, usability 7 → 5. Own cap PT2 re-verified; F1 became shared finding S1.

**Lead browser check (375 px):** Score grid: each round column 774 px inside a 329 px scroller (4183 px for 5 rounds), 2 of 11 pips visible. Standings tab clipped. Profile "4 of 4" for a disqualified fighter confirmed in the browser (all formats).

**Ranked fixes (lead-normalized):**

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1 | :5970-5975 | S | 4.0 (PT2 still caps) |
| 2 | Re-check round count and status inside the lock; move the shrink check into its transaction | :9792-9870; :857-896 | S | 6.8 |
| 3 | Rework the phone score grid (today one round is 774 px wide in a 329 px window, 2 of 11 pips visible); Standings scroll | `tn-points-grid-scroll` | M | 7.3 |
| 4 | Allow late entrants after Start Scoring | :1359; `tpl:2801` | M | 7.6 |
| 5 | Refuse a lone "."; make withdrawn cells match the dialog text | :9815-9820; `tpl:14313` | S | 7.7 |
| 6 | Port the oracle sweep, profile agreement and race tests | tests | M | 8.0 |
| **Required to reach 9–10** | | | | |
| 7 | Countback / best-of-N if wanted; finalize policy for unscored cells; Playwright grid tests | engine; tests | L | 9.0 |

<details><summary>Reviewer evidence, findings and untested areas</summary>

#### 2. Rules from first principles, and where the code differs

These are written before reading the code:
1. **Configuration.** There are N rounds, with one score per entrant per round. A fixed scale allows only the listed values; an open scale allows any non-negative number with bounded precision.
2. **Unscored differs from zero.**
3. **Aggregation.** Sum by default (some events use best-of-N, drop-low or average). Totals must be exact in decimal.
4. **Ranking.** Highest total first. Ties share a place and the next place skips. A countback tiebreak is optional.
5. **Corrections replace the stored value.** Clearing a cell makes it unscored again.
6. **Concurrent scorers** must not silently overwrite each other.
7. **Adding a round** must not disturb scores. **Removing a round** must never silently destroy scores.
8. **Withdrawal and disqualification.** A withdrawn entrant keeps what they earned; a disqualified entrant is unplaced; reinstatement restores scores.
9. **Late entrants** can join a scored format, since there is no draw.
10. **Completion** freezes one ranking that every screen, report, export and profile agrees with. Reopen, correct and refinalize must work.

**Differences:**
- Rule 9: the roster locks at Start Scoring (F3).
- Rule 3: only sum is supported (intent question).
- Rule 4: there is no countback tiebreak (intent question).
- Rule 2: empty and zero stay distinct, except a lone "." becomes 0 (F4).
- Rule 7: correct when requests run one after another; there is one concurrency hole (F2).
- Rule 10: every surface agrees except the profile history (F1).

#### 3. Lifecycle state machine and dependencies

**Transitions:**
- **setup → active:** "Start Scoring" (GenerateMatches). Needs at least 1 entrant. No match rows are written.
- **Within active:**
  - SavePointScore saves or replaces one cell; an empty value clears it. The Previous guard catches concurrent edits.
  - AddPointsRound adds one round (maximum 32).
  - RemovePointsRound removes the last round, only if it is empty, keeping at least one round.
  - UpdateBracket changes the round count. Mode and scale can change only while every cell is empty.
  - UpdateParticipantStatus changes status only; scores are kept.
- **active → finalized:** CompleteBracket. The only check is status; the UI warns about empty cells.
- **finalized → active:** ReopenBracket, with all scores kept.
- **While finalized:** saves, round changes, status changes and config edits are all refused.
- **API only:** ClearBracketMatches returns any points bracket to setup with its scores kept.
- **DeleteBracket:** a foreign-key cascade deletes the scores.

**Dependencies:**
- Mode and scale lock once any score is non-empty.
- The roster can only change in setup.
- The `complete` status is never used for points brackets.
- Placement is computed only from `ork_point_score` and participant status.

#### 4. Execution evidence

All runs were on the dev DB as `trassess_pt`. Fixtures are `trassess_pt_1..64` with empty emails (`pt/mk_fixtures.php`). Tournaments are prefixed "TRA-PT".

**The oracle (`pt/lib.php`, PtModel)** works in integer cents and reuses no library code:
- Placed = status active or withdrawn, and at least one non-empty cell.
- Place = 1 + (number of placed entrants with a strictly higher total).
- Leaderboard = sum of custom standings points [10, 7.5, 5, 3, 2, 1, 0.5, 0] over finalized brackets, keyed by player id, with competition ranking.

##### Field-size sweep

Script: `pt/run_sizes.php`, output `pt/out_sizes.txt`. Result: **CHECKS=42247, FAILS=0.**

Phases per bracket, with an oracle comparison at each checkpoint:
1. Fill about 80% of cells.
2. Correct about 30% and clear about 10%, sending the previous value as the UI does.
3. Add a round mid-way and fill about 70% of it.
4. Try to remove the scored round (refused). Add an empty round and remove it (accepted).
5. Try to save beyond the last round (refused).
6. Withdraw one entrant, disqualify one, try to score the disqualified one (refused), reactivate, disqualify again.
7. Try a late entrant (refused).
8. Finalize, then try every locked action (refused).
9. Check GetStandings, report placements, leaderboard, export Place/Total, and the export Summary champion.
10. Reopen, correct one cell, refinalize, and check again.

Results per size (both brackets passed every check):

| N | fixed: seed, scale | open: seed | Placed / ties (fixed) |
|---|---|---|---|
| 0 | Start Scoring refused; finalizing a setup bracket refused | same | – |
| 1 | 7001, 10..0 | 7501 | trivial |
| 2 | 7002, 2.5/1.25/0.5/0 | 7502 | places 1,1 |
| 3 | 7003, 0.1/0.2/0.3 | 7503 | |
| 4 | 7004, 999.99/0.01/0 | 7504 | |
| 5 | 7005, 5/3/1/0 | 7505 | 1,1,3,3 |
| 7 | 7007 | 7507 | 1,2,2,4,5,5 |
| 8 | 7008 | 7508 | 1,1,1,4,5,5,7 |
| 9 | 7009 | 7509 | |
| 16 | 7016 | 7516 | 8 tied rows |
| 17 | 7017 | 7517 | 12 tied rows |
| 33 | 7033 | 7533 | 29 tied rows |
| 64 | 7064 (155 saves, 50 corrections, 16 clears) | 7564 (198, 63, 27) | 61 tied rows |

##### Edge suite

Script: `pt/run_edges.php`, output `pt/out_edges.txt`. 761 checks.

- **Open-mode input.** The input/result table is in the output file. Notable results:
  - `8,5` saves 8.50; `.5`, `5.` and `007` are accepted.
  - Refused with clear messages: negative numbers (including the Unicode minus sign), `1e2`, thousands separators, more than 2 decimals, over 999.99, non-ASCII digits, `+5`.
  - `.` is accepted as 0.00 (F4).
  - The UI validator (`pt/validateOpen.js`, run in node) agrees with the server on every input.
- **Precision.** 32×999.99 = 31999.68, and 0.1+0.2 ties 0.3.
- **Fixed scale.** The scale is normalized (spaces trimmed), equivalent forms (`5.0`, `05`) are accepted, and off-scale values are refused.
- **Config validation.** Out-of-range round counts, empty scales, duplicates, more than 16 values, negatives, 3 decimals, values of 1000 and unknown modes are all refused. An over-long leading-zero scale is truncated (F7).
- **Changes after scoring.** Mode and scale are locked; shrinking past a scored round is refused; shrinking past empty rounds is accepted; a note-only edit keeps the rounds; clearing every score unlocks the mode.
- **Previous guard.** Stale writes get a conflict message naming both values. Re-saving the same value is allowed. Clearing a cell someone else filled is refused. Without a previous value (API only), the last write wins.
- **Team points brackets.** N = 2, 5, 17, 33 (seeds 9102, 9105, 9117, 9133). Standings, the members list and the team leaderboard match the oracle.
- **Withdrawn fighters** can still be scored (F5).
- **Partial vs zero vs unscored.** A scored zero is placed, and empty cells count as 0 in the total.
- **ClearBracketMatches on a finalized bracket (API only).** It goes back to setup with scores kept, and then the method can be changed to single (F8).

##### Concurrency

Script: `pt/race/race.sh`, output `pt/race/out_race.txt`. A separate connection holds the tournament lock for 2.5s so the two requests queue in a known order. The request shapes are exactly what the UI sends.

- **Two scorers, one empty cell:** the first wins and the second gets a conflict. Correct.
- **Remove-round, or shrink in either order, racing a save:** both requests report OK. The score is orphaned and hidden from the total, and it reappears after "Add round" (F2).

##### Profile history

Script: `pt/run_history.php`, output `pt/out_history.txt`. A disqualified fighter shows "3 of 4" and a never-scored fighter shows "4 of 4" (F1).

#### 5. Findings

- **F1 (T1, Confirmed).** The profile history shows a finishing place for unplaced points rows.
  - Code: `class.Tournament.php:5266` and `:5970-5975`; shown at `Playernew_index.tpl:2933`.
  - Repro: `pt/run_history.php`.
  - UI path: Player profile → Tournaments.
  - Fix (S): set Placement to null when `Placed === false`.
- **F2 (T1, Confirmed by forced interleaving; low likelihood).** A score saved during a round removal or shrink is reported as saved, hidden from totals, then resurrected when a round is added.
  - Code: `:9792-9803` (checks before the lock) vs `:9870`; `:10013-10031`; `:857-864` vs `:896`; `:10102`.
  - Repro: `pt/race/race.sh`.
  - UI path: one reeve taps a pip in the last empty round while another taps "Remove R#" (`tpl:10838`) or saves the Edit modal with fewer rounds.
  - Fix (S): re-check the round count and participant status inside the transaction, and move UpdateBracket's check inside its transaction.
- **F3 (workflow, Confirmed).** No late entrants once scoring starts.
  - Code: `:1359`; `tpl:2801-2803`, `:10347`; re-generate is hidden for points (`:2768`).
  - Repro: `pt/run_sizes.php`.
  - Fix (M): allow adding entrants to an active points bracket.
- **F4 (minor, Confirmed).** A lone "." saves 0.00.
  - Code: `:9815-9820`, `tpl:18079`.
  - Fix (S): refuse input with no digits.
- **F5 (minor, Confirmed).** "Scoring stops for them" is shown, but withdrawn fighters can still be scored.
  - Code: `tpl:14313` vs `:9801`, `tpl:10868`.
  - Fix (S): make withdrawn cells read-only, or change the dialog text.
- **F6 (cosmetic, Suspected).** Team rows are labelled "#0" / "# "; the Run view sorts them by a participant number that is 0 for every team.
  - Code: `tpl:3026`, `:10863`, `:10855`.
- **F7 (T3 cosmetic, Confirmed).** An over-long scale is truncated by `varchar(120)`. Validation allows leading zeros (`:695`). Normal scales fit (at most 111 characters).
- **F8 (T3, API only).** ClearBracketMatches un-finalizes a points bracket and keeps scores; the method can then be changed away from points (`:6063-6087`).

**Works:** exact aggregation; ties and skipped ranks; empty vs zero; replace-on-correct; the concurrency guard; config locks; disqualify/reactivate; reopen/correct/refinalize; agreement across all surfaces except the profile; team brackets; a well-designed offline retry and conflict dialog (read from code).

#### 6. UI path walk

Every lifecycle step was traced from the template JS through `controller.TournamentAjax.php` and `model.Tournament.php` to the library:

| Step | UI → endpoint → library |
|---|---|
| Create | Add-bracket modal (validator `tpl:6236-6314`) → `addbracket` (`ctrl:91-113`) → `AddBracket` / `validate_points_config` |
| Edit | Locks in the Edit modal (`tpl:6376-6392`) → `updatebracket` → `UpdateBracket:823-887` |
| Add entrants | Setup only → `AddParticipant` |
| Start Scoring | `tpl:2786`, `:10223` → `GenerateMatches` |
| Score fixed | Pip tap (`tpl:17992-18024`) → `savepointscore` (`ctrl:468-495`) → `SavePointScore` |
| Score open | Blur/Enter (`tpl:18070-18150`) → same |
| Conflict | Dialog queue (`tpl:17877-17916`) |
| Offline retry | `tpl:17825-17852` |
| Add / Remove round | `tpl:10837-10838`, `18168`, `18517` |
| Status changes | `tpl:14288-14313` → `applyParticipantStatus` (points: status only) |
| Finalize | Gate lists empty cells and unscored fighters (`tpl:18539-18564`) → `completebracket` |
| Reopen | `tpl:10800`, `2817`, `18334` |
| Standings tab | `tpl:5793-5865` → `GetTournamentStandings` → `GetStandings` → `GetPointStandings` |
| Leaderboard | Server-computed |
| Export | `TournamentExport::buildPointsRows` |
| Profile history | `GetPlayerHistory` (F1) |

- **Engine supports but the UI cannot reach:** ClearBracketMatches for points.
- **The UI allows against its own message:** scoring withdrawn fighters (F5).

#### 7. Intent questions

1. Only sum aggregation: no best-of-N, drop high/low judge, or average.
2. No countback tiebreak. Tied entrants share the place and both get the full leaderboard points for it.
3. A partial scorer's empty cells count as 0 (the Finalize dialog warns).
4. Never-scored active fighters are unplaced rather than tied for last.
5. A withdrawn fighter keeps a place on their partial total.
6. Should the roster really lock at Start Scoring?

#### 8. Ranked suggestions (cumulative projection)

| # | Change | Effort | Projected overall |
|---|---|---|---|
| 1 | Profile history respects "Placed" (F1) | S | 4.0 (F2 cap still applies) |
| 2 | In-lock round/status re-check in SavePointScore; UpdateBracket check inside its transaction (F2) | S | 6.8 |
| 3 | Late entrants on active points brackets (F3) | M | 7.2 |
| 4 | Refuse "."; withdrawn read-only or fix the copy (F4, F5) | S | 7.3 |
| 5 | Integration tests: port the oracle sweep, profile agreement, race regressions | M | 7.5 |

- **To reach 8:** items 1-5, plus a browser-confirmed phone pass and a Playwright UI-path test of the grid.
- **For 9-10:** resolve the intent items (countback, aggregation options, empty-vs-DNF policy at finalize) and full UI-path test coverage.

#### 9. Untested areas

- No browser was used. Only `validateOpen` was executed; the other JS handlers were read, not run.
- Collab polling and repaint, and real network-loss retries.
- Rendering of the Event, Kingdom and Park report pages. They share GetBracketPlacements, which was verified.
- Bracket-runner (non-organizer) permissions.
- Profile history for team brackets.
- 64 teams. Team sizes tested were 2, 5, 17 and 33.
- Performance beyond 64 entrants × 5 rounds.

</details>

## 3. Shared-layer findings

### Found or extended by the lead

**L1. Entrant registrations vanish while reporting success (T1, Confirmed).** Two team "Add" requests landing at the same instant, even in two different tournaments, deadlock on `ork_participant_team_members.uq_team_mundane`. `AddParticipant` uses a raw `START TRANSACTION` (`:1405-1480`) without the `@@in_transaction` check that `tnTransaction` has, so the rolled-back request still answers success with a participant id.

- Real web endpoint (`lead/httppair.py`): 20 of 20 simultaneous pairs lost exactly one team.
- Library (`lead/pair.sh`): 30 of 30 pairs lost one; in 1 case re-adding was refused with "already on another team" because orphan rows remained.
- Window: with 20 ms or 100 ms between the two requests, 0 of 30 were lost. So it needs near-exact coincidence. It is rare at human speed, but silent when it happens.
- Individual adds were not silently lost (0 in all runs) but under load are refused with the misleading "Participant save failed — check DB sql_mode". Two writers adding teams to the same bracket are refused honestly ("Team record could not be created").
- This explains the vanished team entrants the single-elimination and round-robin reviewers could not account for.
- Fix (S–M): run `AddParticipant` through `tnTransaction` (or apply the same check and retry); audit the other raw `START TRANSACTION` paths (`:516`, `:1614`, `:2283`, `:2368`, `:2673`, `:2848`); clean up orphan rows.
- Measured on the local MariaDB (`innodb_snapshot_isolation=ON`, REPEATABLE READ); check production's settings.

**Phone checks (375 px emulation):**

| Surface | Result |
|---|---|
| Standings tab, all formats | **Broken:** tables 519–848 px wide inside 365 px; `.tn-tabs` has `overflow-x: clip`, so right-hand columns cannot be scrolled to (Swiss shows 4 of 12 columns). A floating "Desktop view" button is the only way |
| Single elimination Run view | Usable; no page overflow. Canvas bout pips 22 px, canvas Reset 68×22 |
| Double elimination Grand Final banner | **Broken:** both buttons run past the screen edge; "declare … the winner" is cut off |
| Round robin Run view | Usable; champion card cramped, in-view standings table overflows |
| Points score grid | **Poor:** each round column 774 px in a 329 px scroller (4183 px for 5 rounds); player and total stay visible |
| Ironman deck | Lays out well; long names truncate on the "won" button. The suggested challenger stayed the same after losing (IM F3 confirmed) |

### From the tournament director (full report below)

Re-verified by the lead: TD2 (above), TD1 and TD3 below. The director's other findings are as that reviewer reported them.

| Id | Finding | Triage | Affects | Effort |
|---|---|---|---|---|
| TD1 | Match reset works over a plain GET, which skips the origin check (`controller.TournamentAjax.php:166-169`, `:958`). Lead: foreign-origin POST refused, GET with foreign referer cleared the result | T2 security; fix before an event | single, double, round robin, Swiss | S |
| TD3 | Copy bracket on a team bracket omits `team_number` (`:549`): copy reports success, only 1 of 3 team records survives. Team Pools to Brackets returns "Not saved, try again" (`:7615`), though no UI button reaches it for teams today | T1 for the copy | team brackets | S |

### Director report

Shared-layer score: math 7, workflow 6, edge 7, usability 6, tests 3 = 6.2, capped at 4 by TD2. Director finding F2 = TD2, F1 = TD1, F3 = TD3.

<details><summary>Rules, lifecycle, evidence, all findings, migration order and untested areas</summary>

#### 2. Rules from first principles, and where the code differs

1. **One registration per person.** Walk-ups get the next number, and the same person must never be in one bracket twice.
   - Code: enforced at both registration and bracket level. But the refusal message is developer-speak (F8), and there is no way to link an alias-only registrant to their ORK player later (F13).
2. **Standard seeding.** Seed s plays seed (slots+1−s); the top 2^k seeds land in different sections; byes go to the top seeds; a no-show is removed and everyone below moves up; a late entrant takes the next seed; rating ties are broken at random.
   - Code: all correct, except "Performance Score" seeding is really registration order (F5), and Warrior seeding breaks ties by registration order (F6, an intent question).
3. **Withdrawal.** Before the draw, a withdrawal is a no-show. During play, the fighter's remaining matches are walkovers. After a bracket finishes, the fighter keeps their place. Reactivation undoes exactly what the withdrawal did.
   - Code: all correct within a bracket.
4. **Pools to playoff.** The top X by standing advance, seeded by standing. A tie across the cut must be fought off. Withdrawn or disqualified fighters don't advance; the next in rank moves up.
   - Code: a fighter withdrawn from the roster still advances (F2). There is no fight-off tool for a tie below 1st place (F4). Team pools can't be promoted at all (F3).
5. **Officials.** The TD can do everything, ring reeves record results only, spectators see everything and change nothing, and no tournament can be reached from another.
   - Code: correct. Reeve roles are tournament-wide (F14, intent). There is one CSRF hole (F1).
6. **Live sync.** A bout can never be double-recorded, all devices converge within seconds, and a lost reply is reported honestly.
   - Code: true during play. Setup changes are not synced (F7).
7. **Results.** Place points are summed per real person; ties share points; the export matches the screen.
   - Code: correct.

#### 3. Lifecycle state machine and dependencies

**Tournament.**
- Create: needs kingdom or park authority (`authorize_create`, `class.Tournament.php:85`). Event authority alone is deliberately not enough.
- Edit: moving it to another scope needs authority over both the old and the new scope (`:159-181`).
- Delete: needs kingdom, park or event authority (organizer reeves can't). The cascade is clean, but there is **no UI caller** (F12).
- A tournament has no status of its own; status lives on each bracket.

**Registration row** (`bracket_id IS NULL`, number > 0).
- Register: returns AlreadyRegistered if the same person is already on the roster.
- Withdraw / Reactivate: fans out to every bracket the person is in:
  - setup brackets: status change only;
  - running brackets: walkovers (round robin uses forfeit or annul);
  - complete or finalized brackets: untouched, reported as "finished";
  - a disqualification is never lifted.
- Remove: only while all of the person's brackets are still in setup.

**Bracket.**
- `setup` → Generate → `active` → all matches decided → `complete` → Finish → `finalized`.
- A round robin or Swiss bracket with a tie for 1st stops at `complete` and offers "tiebreaker or joint winners".
- Reopen takes `complete` or `finalized` back to `active`. Resetting a match in a finalized bracket needs organizer rights. Clear takes `active` back to `setup` and deletes the results.
- Adding, removing and reordering entrants happen only in setup. A later result blocks resetting an earlier match.

**Quick Bracket.**
- A setup bracket with a draw size. QuickPlace fills seats 1..max(draw, entrants).
- Start = ReorderSeeds (close the gaps), then Generate. **These two steps are not atomic** (F18).

**Pools→Bracket.**
- The source pool must be complete or finalized. Bracket creation, filling and generation run in one transaction. It refuses to cut through a tie.
- Gap: in-bracket withdrawal on a finished pool is refused with "Reopen first", but a roster withdrawal skips the finished pool entirely. This is F2.

#### 4. Execution evidence (all CONFIRMED)

**4.1 Permission matrix, library** (`td/perm.php` → `perm_out.txt`). Each actor got fresh tournaments A and B and 45 operations, 20 of them using IDs from the other tournament.
- **anon, spect, other:** denied on everything except ReevePresence, which spect and other can call (F10).
- **br:** only PostMatchResult and ResetMatch succeed.
- **org:** everything except DeleteTournament, which is denied. It can add organizers (F15).
- **park, parkedit, king:** everything.
- **Cross-tournament:** every attempt was refused ("Match not found", "Bracket does not belong…", "Participant not found…").
- **Integrity:** a snapshot of tournament B was unchanged for all 8 actors.

**4.2 HTTP layer** (`td/http_probe.sh`, each fixture with its own cookie jar).
- br: addbracket returns 5; posting its own result returns 0; posting B's match via A's route returns "Match not found".
- spect posting a result returns 5.
- other: reeves returns 5; registrants returns 0 (public data).
- POSTs with an evil Origin, `Origin: null`, an evil Referer, or a lookalike host were all refused.
- **A GET reset with an evil Referer succeeded** (F1).
- The session cookie has no SameSite attribute.
- Page flags per role (`td/pages.sh`) are correct: br has canRecordResult only; org and admin have canManage; everyone else is a spectator. No PHP warnings.
- Event page "Add Tournament" (`td/evt.sh`) appears for park, parkedit and king, and not for other or spect.

**4.3 Seeding by field size** (`td/seed_qb.php`, seeds 7, 11 and 23 → `seed_qb_out.txt`). The oracle I wrote independently checks:
- each first-round pair's seeds sum to slots+1;
- a bye never sits opposite a real seed;
- the top 2^k seeds are in different sections;
- every fighter is drawn exactly once.

| Field size n | 0 | 1 | 2 | 3 | 4 | 5 | 7 | 8 | 9 | 16 | 17 | 33 | 64 |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Manual seeding (hand order + late entrant + seed-1 no-show) | refused | refused | ok | ok | ok | ok | ok | ok | ok | ok | ok | ok | ok |
| Quick Bracket, draws 4/8/12/16/24/32, random gapped seats, overflow added the long way | refused | refused | ok | ok | ok | ok | ok | ok | ok | ok | ok | ok | ok |

- Each Quick cell is 6 draws × 3 seeds = 18 runs.
- The draft seat the client shows matched what Start actually did in every case.
- On a full draw, placing into seat draw+1 is refused (F9).
- `td/glicko.php`: with Performance Score and Warrior seeding and 8 unrated fighters, round 1 is exactly registration order (F5).

**4.4 Pools→Bracket** (`td/p2b.php` → `p2b_out.txt`, 85/85 checks passed).
- Round robin with n = 2, 3, 4, 5, 7, 8, 9, 16, 17 and Top X = 2, 3, 4, n, n+1: seeds equal the standing order.
- Swiss with n = 2–16: a tie at the cut is always refused; otherwise seeds equal the standing order.
- A 3-way tie for 2nd: Top 2 and Top 3 are refused, Top 4 works. A tiebreaker is refused both before and after reopening (`td/tie.php`, F4).
- Withdrawing the pool winner in-bracket after the pool finished is refused ("Reopen first"), which is correct.
- Withdrawing P2 on the roster leaves the pool marked "finished". Pools→Bracket Top 2 then seeds P2 at 2 as active in playoff bracket 9787 (tournament 2688) (F2).
- Team pool: "Not saved, try again." (F3).

**4.5 Leaderboard, report and export** (`td/lb.php` → `lb_out.txt`, `export_lb.xlsx`).
- Setup: a 9-fighter single elimination and a 5-fighter double elimination, points table [10,6,4,2,1,0,0,0].
- Expected: Spect 20, Ann 12, Ben 8, Cat 6, Eli 2, Dov/Fox/Gil 1 each (tied at rank 6), Hal 0. **The leaderboard matched exactly.**
- Reopening the single bracket drops it from the leaderboard; finishing it restores it.
- The report's placements, the standings and the xlsx all agree (joint 3rd places shown).
- Deleting tournaments left 0 orphan rows.

**4.6 Registration and teams** (`td/reg.php` → `reg_out.txt`).
- Duplicate alias or player in one bracket: the second is refused (F8 message). "Carl" and "carl " are treated as AlreadyRegistered.
- Unlinked vs linked with the same name: refused with a clear message.
- An alias edit propagates to every bracket. Renaming to an existing unlinked alias is allowed (F16).
- Roster withdraw/reactivate on an active single bracket gives a walkover, then undoes it. On a setup round robin the fighter is left out, then joins via a bye seat.
- Removing or unassigning in a started bracket is refused.
- Teams: a player on two teams is refused; two teams with the same name are allowed; a roster edit while the bracket is active returns RosterLocked, and the UI says so.
- Team copy: only 1 of 3 teams kept a roster (`td/teamcopy.php`, F3).

**4.7 Realtime and concurrency** (`td/rt.php`, `td/race.sh`, `td/conc.sh`, `td/conc2.sh`).
- Seven setup mutations don't advance the change sequence (F7).
- 12 two-scorer races: exactly one result, one event, no double advancement.
- Retrying with the same ActionId is refused and writes no duplicate event.
- 6×40 parallel registrations across tournaments and 4×30 within one tournament: all assigned, numbers unique.

#### 5. Findings

**F1 — T2, CONFIRMED. Match reset works over GET, so the CSRF check is bypassed.**
- Code: `controller.TournamentAjax.php:166-169` (`csrfOk` only checks POST) and `:958-968` (reset reads no POST fields).
- Reproduce: a GET to `match/208394/{tid}/reset` with `Referer: evil` returned status 0 and the result was cleared. A sub-agent also reopened a completed final this way.
- Attack path: a link or `<img>` aimed at a logged-in reeve.
- Affects: single, double, round robin, Swiss. Security blocker; no score cap.

**F2 — T1, CONFIRMED. A fighter withdrawn on the roster still advances in Pools→Bracket, and the next-ranked fighter is shut out.**
- Code: `class.Tournament.php:3112-3115` (roster withdraw skips finished brackets), `:7541` (only the pool row's status is checked), `:7598` (the new row is inserted as active). The modal preview (`Tournametnew_index.tpl:6036-6042`) has the same blind spot.
- Reproduce: `td/p2b.php`, roster-withdraw block. The fighter shows withdrawn on the roster but active at seed 2 in bracket 9787.
- UI path: pool finished → Participants → ⋯ → Withdraw → Pools to Brackets → Create.
- Affects: round robin, Swiss and ironman used as pools, plus the single/double playoff. **Cap 4 on the shared layer.** I'd cap a pools→playoff workflow score, not the formats' own scores.

**F3 — CONFIRMED. Team Copy Bracket corrupts teams, and team Pools→Bracket always fails.**
- Code: `:549` and `:7615` insert `participant_teams` without `team_number`, which collides with the `uq_pteams_bracket_number` index. Copy runs outside a transaction and reports success. Pools→Bracket returns status 3.
- Reproduce: `td/teamcopy.php` (copy keeps 1 of 3 team rows; Pools→Bracket gives "Not saved, try again."). The migration replay reproduced the same collision.
- UI path: bracket ⋯ → Copy bracket; pool card → Pools to Brackets.
- Affects: team single, double, round robin, Swiss and points. Deploy blocker; no cap.

**F4 — CONFIRMED. There is no tiebreaker for a tie at the cut below 1st place.**
- Code: `getRoundRobinTopTied` (`:7935`) only handles rank 1, yet the refusal message at `:7554` says "record a tiebreak fight".
- Reproduce: `td/tie.php`.
- UI path: Pools modal → refusal message.
- Affects: round robin, Swiss and ironman pools. No cap.

**F5 — CONFIRMED. "Performance Score" seeding is really registration order.**
- Code: `seedByPerformanceScore` (`:6390`) reads `ork_glicko2`, which has 0 rows and is never written. Even if it were, ratings are per park.
- Reproduce: `td/glicko.php`.
- UI path: Add/Edit Bracket seeding options (`tpl:3438, 3609, 4027`).
- Affects: single, double, Swiss, round robin.

**F6 — Intent question, CONFIRMED.** Warrior seeding breaks ties by registration order (a stable sort, `:3773`). Affects single, double, Swiss.

**F7 — CONFIRMED. Setup changes emit no realtime event, so other devices and spectators go stale.**
- Silent: AddBracket, RegisterParticipant, AssignToBracket, AddParticipant, RegisterTeam/UpdateTeam/team assignment, SaveStandingsPoints, CreateQuickBracket.
- Reproduce: `td/rt.php` (sequence counter stays at 0).
- A bracket created by a peer gets no switcher pill until reload (`tpl:17130`). Affects all formats.

**F8 — CONFIRMED. A duplicate add to a bracket is refused with "Participant save failed — check DB sql_mode…".**
- Code: `:1420`. Reproduce: `td/reg.php`, lines 1–2.
- UI path: Add Participant modal (`tpl:7625`). Affects all formats.

**F9 — CONFIRMED. A full Quick draw can't take a 9th fighter from the draw itself.**
- Code: `:1640` limits seats to max(draw, entrants); the JS hides seats past that (`tournament-quickbracket.js:313`); the draw size can't be edited.
- Reproduce: `seed_qb_out.txt`, "seatN+1 refused".
- Workaround: add the fighter through the Participants tab. Affects quick single and double.

**F10 — T2/T3, CONFIRMED. Any logged-in user can join the reeve presence list and read the names of reeves present.**
- Code: `:9499-9510`. Names fall back to legal names (`:9472`).
- The UI only calls this for reeves (`tpl:17224`). Affects all formats.

**F11 — T3, CONFIRMED by sub-agent. Anonymous JSON service exposure.**
- GetChanges returns ActorId and ActorName.
- GetParticipants and GetMatches with no filter return every tournament's rows (`buildFilterWhere`, `:270`).
- AddParticipant with BracketId=0 writes orphan rows (needs a manager token).
- All 46 mutators were refused anonymously.

**F12 — CONFIRMED. No UI to delete a tournament.** `KingdomAjax deletetournament` (`:655`) has no caller anywhere in `orkui/`.

**F13 — CONFIRMED. An alias-only registrant can't be linked to their ORK player later.** The only fix is remove and re-register, and only while all their brackets are in setup.

**F14 / F15 — Intent questions, CONFIRMED.** The bracket-runner role is tournament-wide (`get_reeve_role`, `:417`). Organizer reeves can add and remove organizers.

**F16 — Low, CONFIRMED.** UpdateAlias can rename someone to an existing unlinked alias, leaving two indistinguishable entries (`td/reg.php` 6b). The people count merges them.

**F17 — T3, from reading.** SaveStandingsPoints accepts 1–16 values (`:8191`), but GetStandingsPoints ignores anything that isn't exactly 8 (`:8924`). The UI always sends 8.

**F18 — SUSPECTED.** StartQuickBracket reorders seats (`:1746`) before Generate can still refuse it, because the pre-check counts withdrawn fighters (`:1738`).

**F19 — T2, SUSPECTED by sub-agent; pre-existing and site-wide.** The DataTables CSV export doesn't neutralise leading `= + - @`. The xlsx export is safe. No XSS was confirmed anywhere.

**F20 — CONFIRMED, usability.** Organizer page weight: 1.15 MB raw / 334 KB gzipped for a small event; 3.47 MB / 479 KB and 1.76 s server time for 104 brackets.

**Unexplained observation (not a finding).** One AssignToBracket came back empty under shared-DB load, and I couldn't reproduce it in 360 parallel runs. AssignToBracket and RegisterTeam use plain `q()` outside the checked transaction, so a lock failure there would come back as Success (`:2366-2422`).

**Uncommitted changes (regression check).**
- `controller.Event.php` and `controller.Reports.php`: verified rendering.
- `default.theme`: comment only.
- `.ork-playtest-note` moved to `orkui.css` (loaded by `default.theme:61`). `reports.css` lost the old note's 13px text and padding, so it needs a visual check.
- `controller.Tournament.php` and `model.Tournament.php`: role flags verified.

#### 6. UI path walk

| Step | UI entry | Endpoint | Library | Issue |
|---|---|---|---|---|
| Create | Kingdom/Park/Event "Add Tournament" | KingdomAjax createtournament | CreateTournament | ok |
| Edit | Tournament ⋯ Edit | updatetournament | UpdateTournament | ok |
| Delete | none | (uncalled endpoint) | DeleteTournament | F12 |
| Register / walk-up | Participants → Register (Save & Add Another) | register, then assign | RegisterParticipant, AssignToBracket | F7, F13 |
| Bracket add | Add participant / quick-add | addparticipant | AddParticipant | F8 |
| Teams | Teams tab / Add Team | createteam, updateteam, assignteams, removeteam | RegisterTeam etc. | F3 (copy) |
| Seeding | Drag in manual / random-manual / glicko2-manual brackets | reorder | ReorderSeeds | F5, F6 |
| No-show / withdraw | Bracket status menu (`tpl:14392`); roster ⋯ (`tpl:8794`) | updateparticipantstatus, registrationstatus | applyParticipantStatus | F2 |
| Quick Bracket | Sheet → draft seats → Start | quickbracket, quickplace, reorder, quickstart | Create/QuickPlace/Start | F9, F18 |
| Pools→Bracket | Pool card modal | poolstobrackets | PoolsToBracket | F2, F3, F4 |
| Result / reset | Quick-result bar | match/{m}/{t} (POST); `…/reset` also works as GET | PostMatchResult, ResetMatch | F1 |
| Finish / reopen | Bracket ⋯ | completebracket, reopenbracket | Complete/ReopenBracket | ok |
| Points | Standings → Configure | savestandingspoints | SaveStandingsPoints | F7, F17 |
| Reeves | Reeves panel | reeves, addreeve, removereeve | Get/Add/RemoveReeve | F14, F15 |
| Live sync | Background | seq, changes, presence | GetSeq, GetChanges, ReevePresence | F7, F10 |
| Export | Export button | Tournament/export/{t} (login only) | BuildWorkbook | ok |

#### 7. Migrations, in deploy order (filename order is correct, confirmed by replay)

None of these files are on master; master has only `2026-03-16-utf8mb4-conversion`. All 35 have branch-only entries in `migration-classification.json5`.

**Replay.** Into the scratch database `tra_td_mig` on `ork3-php8-db`, which I left in place; see `td/mig/NOTES.txt` and the pass 1–3 logs there.
- Pass 1 (in order): only the unique-constraints file failed, on purposely dirty legacy data.
- Pass 2 (rerun of everything): clean.
- Pass 3: line 16 of `03-18-tournament-module-additions` blanked forfeit/disqualified results.
- The final schema equals `ork` apart from the order indexes are listed in.

In the table, "Idem." means safe to re-run, and file names are given without the `2026-` prefix.

| # | File | Depends on | Idem. | Data risk |
|---|---|---|---|---|
| 1 | 03-18-participant-number | base | yes | Same player twice in one bracket gets one number → trips #31 |
| 2 | 03-18-tournament-module-additions | base | **no** (line 16) | Re-run blanks 'forfeit'/'disqualified' |
| 3 | 03-23-match-bouts | base | yes | — |
| 4 | 03-23-warrior-seeding | base | yes | — |
| 5 | 03-24-fix-match-score-column | base | yes | Old scores become text ('2.5000') |
| 6 | 03-25-add-standings-points | base | yes | — |
| 7 | 03-30-participant-teams | base | yes | — |
| 8 | 03-30-tournament-live-ops | base | yes | — |
| 9 | 04-06-bracket-side-tiebreaker-enum | #2 | no | Re-run blanks 'tiebreaker' (#29 restores it) |
| 10 | 04-06-bracket-status-finalized-enum | #2 | yes | — |
| 11 | 04-14-bracket-best-of | #8 (AFTER) | yes | — |
| 12 | 05-06-rr-tiebreaker | earlier | yes | — |
| 13 | 05-19-bracket-side-rr-tiebreaker-enum | #9 | yes | — |
| 14 | 05-19-match-bracket-side-round-index | #2 | yes | — |
| 15 | 05-19-match-result-forfeit-disqualified-enum | #2 | yes | — |
| 16 | 05-20-ironman-denormalized-stats | base | yes | — |
| 17 | 05-20-match-bracket-order-index | base | yes | — |
| 18 | 05-22-participant-warrior-level | #4 | yes | — |
| 19 | 05-23-tournament-reeves | none | yes | — |
| 20 | 05-24-bracket-first-round-mode | #11 (AFTER) | yes | — |
| 21 | 05-28-add-points-bracket | #11 | yes | — |
| 22 | 05-28-dedup-score-into-points | #21 | yes | Narrows the method enum; 'score' → 'points' verified |
| 23 | 05-31-participant-registration-indexes | #1 | yes | — |
| 24 | 06-01-bracket-style-open-weapons | base | yes | Relabels every 'Other' bracket to 'Open Weapons' |
| 25 | 06-01-participant-griffon-level | #18 (AFTER) | yes | — |
| 26 | 06-01-team-registration | #7 | yes | team_number defaults to 0, no backfill |
| 27 | 06-01-tournament-withdrawal-resolution | base | yes | — |
| 28 | 06-05-tournament-realtime-events | base | yes | — |
| 29 | 07-14-backfill-tiebreaker-bracket-side | #9, #13 | yes | **Relabels every legacy match whose `bracket_side` is empty as a tiebreaker** (blocker: scope it to module rows) |
| 30 | 07-14-tournament-foreign-keys | #7, #26 | yes | Only the InnoDB↔InnoDB key `fk_ptm_team`; no FK on MyISAM |
| 31 | 07-14-tournament-unique-constraints | #1, #26 | yes | Silently deletes duplicates; **aborts** on a same-player-twice legacy bracket; ERROR 1834 on team_number 0 |
| 32 | 07-22-participant-status-enum | #8 | yes | Checks values before narrowing the enum |
| 33 | 07-22-tournament-indexes | earlier | yes | — |
| 34 | 07-22-tournament-innodb-conversion | #28 | yes | Locks tables (maintenance window); `participant_mundane` stays MyISAM |
| 35 | 10-02-bracket-draw-size | #20 (AFTER) | yes | — |

**Pre-checks to run on prod (read-only).**
- `SELECT VERSION()` — needs MariaDB 10.2 or later.
- The count of legacy matches whose `bracket_side` would be empty (the rows #29 relabels).
- The duplicate `participant_mundane` query (same `bracket_id` and `mundane_id`, `HAVING COUNT(DISTINCT participant_id) > 1`).

In this dev copy, 0 matches have an empty `bracket_side`.

**If code deploys before migrations.**
- Every checked-transaction write throws (the seq and event tables are missing).
- Reads of missing columns return empty pages.
- New enum values are stored as ''.
- Reeves get no rights (fails safe).

**Required order:** run the migrations → reload php-fpm (the APCu column cache lasts 24 h and silently drops best_of, points, first_round_mode and draw_size) → deploy the code.

#### 8. Intent questions

1. Should Warrior and rating seeding break ties at random?
2. Should a reeve be scopable to one bracket or ring? Should organizer reeves be able to appoint organizers?
3. Should place points extend past 8 places for 60-fighter fields?
4. Should a roster Withdraw mean "left the event", blocking advancement to later stages?
5. Should round robin break ties head-to-head before declaring a tie at the cut? (The format reviewer owns this.)
6. Is there to be a check-in state separate from "withdrawn before the draw"?
7. Is "no adds after an elimination draw" (Clear + regenerate is the only route) intended?

#### 9. Ranked suggestions (cumulative projected overall)

**Required to reach 8.**

| # | Change | Where | Effort | Projected |
|---|---|---|---|---|
| 1 | F2: in Pools→Bracket, exclude fighters withdrawn on the roster, and show it in the modal preview | `:7531-7547`, `tpl:6036` | S | 6.2 (cap lifted) |
| 2 | F1: require POST for reset, check Origin on every method, set SameSite=Lax | `TournamentAjax:166, 958` | S | 6.2 (release blocker) |
| 3 | F3: copy team_number in team copy and Pools→Bracket; put copy in a transaction | `:549`, `:7615` | S | 6.5 |
| 4 | Migrations: scope #29, make #31's pre-flight report-only with a cleanup runbook, fix #2 line 16, write the deploy runbook | `db-migrations/` | S | 6.5 (deploy blocker) |
| 5 | F5: hide or relabel "Performance Score" | tpl options, `:3777` | S | 6.7 |
| 6 | F4: tiebreaker for a tie at the cut at any rank | `:7935`, `:7976` | M | 7.0 |
| 7 | Shared-layer tests: port perm/seed_qb/p2b/lb/teamcopy into tests/Integration | tests | M | 7.5 |
| 8 | F7: emit roster, bracket and points events; refresh the client | library + `tpl:17076` | S–M | 7.7 |
| 9 | F8, F9, F12 (S each) and F13 (M) | various | S/M | **≈8.0** |

**For 9–10.**
- Move every registration and team write into the checked transaction (`tnTransaction`).
- Per-bracket reeve scope.
- Close F10/F11.
- An offline result queue keyed by ActionId.
- Smaller pages: externalise the inline JS/CSS, lazy-load finished brackets.
- Browser end-to-end flow tests.

#### 10. Not tested

- Anything in a browser: drag, the Quick editor, delta repaint, modals, phone layout, dark mode. JS was read only.
- Warrior seeding with real award data (no real players were linked).
- Event-linked create, and moving a tournament between scopes, over HTTP (library only).
- The SOAP service (dead, per the sub-agent).
- Ironman and points internals, and in-format tiebreak math (other reviewers).
- Real-network latency, and GetSeq behaviour after a memcache flush (read only).
- phpunit was not re-run (baseline 94/94 integration and 9/9 unit); coverage was inspected only.
- The unexplained empty assign.

Nothing in the repo was edited.

</details>

## 4. Recommended fix order across all types

| Step | Fix | Effort | Unblocks |
|---|---|---|---|
| 1 | S1 profile placement | S | lifts the only cap on single, double, Swiss |
| 2 | IM2 lost-reply retry | S | stops silently lost Ironman fights |
| 3 | RR1 + RR2 tiebreaker invalidation | S | lifts round robin's cap |
| 4 | L1 team registration transaction; TD3 team copy | S–M | team events |
| 5 | PT2 round-removal race | S | lifts Points' cap |
| 6 | TD2 pool promotion respects roster withdrawal; TD1 require POST | S | playoffs; security |
| 7 | IM1 change-winner in place | M | lifts Ironman's cap |
| 8 | Phone layout: Standings scroll, Grand Final buttons (S); Points grid (M) | S–M | usability for all |
| 9 | Swiss: end early, re-pair on withdrawal, lock edit fields; single: 3rd-place unblock | S | recovery from mistakes |
| 10 | Ironman deck, vacate-on-withdraw, clock enforcement | S–M | Ironman to ~7 |
| 11 | Before deploy: check production data against the migration risks in section 3, then migrate, reload php-fpm, deploy code | S | safe release |
| 12 | Per-format oracle sweeps as integration tests, then a Playwright lifecycle suite | M–L | coverage; holds the rest |
| 13 | Intent decisions, then Swiss correct-in-place, double-elim drop mapping, head-to-head, late entrants, fight-offs | M–L | path to 8–9 |

## Evidence, side effects and limits

- Reviewer and lead harnesses are in the session scratchpad `/private/tmp/claude-501/s/785670036589/scratchpad/` (folders `se de rr sw im pt td lead`). Paths such as `rr/scen.php` below are relative to it. That folder can be cleared by a reboot; copy it elsewhere if you want to keep the reproductions.
- Subagents could not write report files directly, so the collapsed reviewer sections were assembled from their returned text. Their own scores, projections and suggestion tables there are pre-normalization; the lead's scorecard, fix tables and fix order govern.
- Left in the local dev database: `TRA-*` tournaments; test accounts `trassess_{se,de,rr,sw,im,pt,td,lead}`, **which hold the global admin role**, with live 3-day tokens; extra `trassess_*` fixture players with empty email; orphan team rows from the L1 stress runs; a scratch database `tra_td_mig`. `ork_test` was used only by the baseline test run and its fixtures.
- Not covered anywhere: real phones and touch, light theme, lock-screen and real network loss, Warrior / Performance seeding with real award data, load beyond 64 entrants, production data.
