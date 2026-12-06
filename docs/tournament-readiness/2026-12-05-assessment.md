# Tournament module readiness assessment — 2026-12-05 (end-user verified)

**Under review:** branch `feature/tournament-module`, HEAD `108e5af044c54d9703abfb40f0fc00a1c50dceef`, plus the uncommitted working tree.

Dirty files (unchanged by this assessment): `controller.Event.php`, `controller.Reports.php`, `controller.Tournament.php`, `controller.TournamentAjax.php`, `model.Tournament.php`, `Reports_tournaments.tpl`, `default.theme`, `orkui.css`, `reports.css`, `Tournametnew_index.tpl`, `tournament-quickbracket.js`, `revised.css`, `class.Authorization.php` (login bypass, ignored), `class.Tournament.php`.

**Method:** seven format and director reviewers drove the real library and HTTP endpoints; the lead re-verified the score caps; then an end-user tester went through all 88 reported issues in the browser, keeping only what a person can trigger with on-screen controls. Baseline: tournament unit tests 9/9, integration tests 94/94. There are no tournament JS or Playwright tests.

**Verification tally:** 48 real, 4 real but needing a coincidence or bad connection, 9 false positives (removed), 13 not user-triggered (migration risks kept as a release checklist; one code-hygiene item dropped), 14 unverified (listed separately, not relied on).

Line numbers are `class.Tournament.php` unless noted; `tpl` is `Tournametnew_index.tpl`. Effort: S under half a day, M 1–2 days, L more.

## 1. Scorecard

Weights: math 35, workflow 25, edge cases 15, usability 15, tests 10.

| Type | Math | Workflow | Edge | Usability | Tests | Before cap | **Overall** | Verdict | Top blocker | After required fixes |
|---|---|---|---|---|---|---|---|---|---|---|
| Single elimination | 9 | 8 | 8 | 6 | 6 | 7.8 | **4.0** | Go with caveats | Profile shows a place for a disqualified fighter | 8.3 |
| Double elimination | 8 | 7 | 8 | 6 | 5 | 7.1 | **4.0** | Go with caveats | Same profile bug | 8.2 |
| Round robin | 6 | 6 | 7 | 5 | 6 | 6.0 | **4.0** | Go with caveats | Old tiebreaker results crown the wrong champion | 8.0 |
| Swiss | 8 | 5 | 8 | 5 | 6 | 6.6 | **4.0** | Go with caveats | Profile bug; then no way to end early | 8.0 |
| Ironman | 6 | 4 | 6 | 4 | 6 | 5.2 | **4.0** | **No-go** | After a lost reply, the king's next win is silently dropped | 8.0 |
| Points | 8 | 6 | 7 | 5 | 5 | 6.6 | **4.0** | Go with caveats | Profile bug; "withdrawn" fighters can still be scored and lead | 8.0 |
| *Shared layer* | 7 | 6 | 7 | 6 | 3 | 6.2 | **4.0** | Fix before an event | Withdrawn fighter promoted to playoff; team registrations can vanish | ~8 |

**Verdict rule:** No-go where a wrong champion or lost result can happen in ordinary event-day use without the organizer noticing. Go with caveats where brackets run correctly if known pitfalls are avoided.

**Changes from end-user verification:** double elimination usability 5 → 6 (the Grand Final button overflow is cosmetic) and weighted 7.0 → 7.1. Round robin edge stays 7: one edge finding was removed and another (a tie accepted against bouts showing a winner) turned out to be reachable. No cap was removed.

**Cap rulings**

- S1 (profile shows "4 of 4" for a disqualified fighter) is applied to all six types. It changes no champion and no other place. If treated as cosmetic, single elimination, double elimination and Swiss score 7.8, 7.1 and 6.6.
- Round robin is also capped by RR1 and RR2; Ironman by IM1, IM2 and TD2; Points by PT2 (timing-dependent, reproduced only with a forced ordering in the library).
- Team registration loss (L1) is not a cap: it loses an entrant, not a result. Do not rely on team events until it is fixed.

## 2. Per type

### Single elimination

**Verified correct by execution:** field sizes 0–64 (teams and best-of 3/5 included) against an independent bracket model; 900 seeded random runs with withdrawals, corrections and reopens; no engine disagreement.

**Verified issues** (plus shared S1)

| Id | Issue | How a user triggers it / what they see | Severity |
|---|---|---|---|
| SE-F1 | 3rd-place card blocks a semifinal reset | After the 3rd-place match settles automatically, the other semifinal's Reset is disabled, pointing at a card with no Reset. The disqualified fighter's own semifinal gives a route | Friction |
| SE-F2 / DE-F6 | Best-of series not required | Best-of-3 saves from Quick Win with no bouts, or with bouts 0–1 and the other winner | Bout data only |
| SE-F4 | "Leave empty for a bye" hint | Quick Bracket draft; the note above it explains what Start really does | Cosmetic |
| SE-F5 | Track Fights on phones | Pips 22 px and fighter names cut to one letter | Usability |
| SE minor | Reopen empties the leaderboard until Finish | Warned, with a "No, finish bracket" banner | Minor |
| SE minor | Random seeding shows no seed badges | After a random draw | Cosmetic |

**Ranked fixes** (cumulative score)

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1 | :5970-5975 | S | 7.8 |
| 2 | Standings tables scroll on phones | `.tn-tabs` | S | 8.0 |
| 3 | Unblock the semifinal reset after an automatic 3rd place | :3463-3470, :5141-5146 | S | 8.2 |
| 4 | Reword the bye hint | `tournament-quickbracket.js:343` | S | 8.3 |
| **Required to reach 9–10** | | | | |
| 5 | Enforce a complete best-of series | :3993 | S | 8.4 |
| 6 | Field-size sweep with a placement oracle | tests | M | 8.6 |
| 7 | Phone Track Fights layout; Playwright lifecycle test | `tpl:14609` | M | 9.0 |

**Untested or unverified:** permissions, two-reeve conflicts on one match, Warrior and rating seeding with real data, export, Quick Bracket sizes 24 and 32.

### Double elimination

**Verified correct by execution:** sizes 3–64 (2 is refused) with 2n−2 or 2n−1 fought matches and an independent placement oracle; 189 seeded runs with about 2,650 resets and 670 withdrawals; no dead ends.

**Verified issues** (plus shared S1)

| Id | Issue | How a user triggers it / what they see | Severity |
|---|---|---|---|
| DE-F1 | Avoidable early rematches at 17+ fighters | 17-fighter bracket: a winners round 2 pairing met again in losers round 4 | Fairness |
| DE-F3 | A late correction needs a long unwind | "Reset that match first (latest first)" | By design |
| DE-F4 | "Waive rematch" has no confirm | One tap finalized and named the champion; Reopen recovers | Minor |
| DE-F5 | Wrong empty-slot label | Second Chance round 2 says "Winner of Round 1" | Cosmetic |
| DE-F6 | Best-of not required | As single elimination | Bout data only |
| Phone | Grand Final buttons overflow | About 25 px past the banner with a long name; both stay tappable | Cosmetic |

**Ranked fixes** (cumulative score)

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1 | :5970-5975 | S | 7.1 |
| 2 | Standings scroll; wrap the Grand Final buttons | `.tn-tabs`, `tn-gf-confirm-btns` | S | 7.4 |
| 3 | Confirm "Waive rematch"; fix the slot label | `tpl:11072-11099`, `:11689` | S | 7.6 |
| 4 | New drop mapping for new brackets | :4220-4222 | M | 7.9 |
| 5 | Regression suite: size sweep, placements, rematch round | tests | M | 8.2 |
| **Required to reach 9–10** | | | | |
| 6 | Decide what Record Result "disqualified" means | `tpl:4212` | S–M | 8.4 |
| 7 | "Reset this and everything after it" | engine + UI | L | 8.8 |
| 8 | Best-of check; phone Playwright tests | engine, tests | M | 9.0 |

**Untested or unverified:** permissions, old drop-map brackets in play, non-manual seeding, two reeves at once, whether exports sort by the winners-first order column.

### Round robin

**Verified correct by execution:** schedules and standings at sizes 2–64 against an independent oracle; about 6,000 randomized steps with no arithmetic mismatch.

**Verified issues** (plus shared S1)

| Id | Issue | How a user triggers it / what they see | Severity |
|---|---|---|---|
| RR1 | **Wrong champion** from a stale tiebreaker round | Circular tie, circular first tiebreaker, Run Tiebreaker again; reset one first-round tiebreaker and re-record. The leader is now clear but the second round is still "NOW"; playing it gives another fighter the title | Cap |
| RR2 | **Wrong champion** from old tiebreaker points | Tiebreaker won, Reopen, Disqualify a fourth fighter with Annul: completes with a champion at 1–1 decided only by the old points; no tie banner | Cap |
| RR-F3 | Reset enabled, server refuses | Tiebreaker round 1 Reset shows "a downstream match has already been played" | Minor |
| RR-F5 / TD-F4 | No tiebreaker below 1st | Pools to Brackets refuses a tie at the cut and suggests a tiebreak fight that no tool provides; change Top X | Minor |
| RR-F6 | "Matches at once" ignored | 2 rings set; one NOW, no ring numbers | Minor |
| RR-F7a | No walk-ins after the draw | "Roster locked"; the start dialog warns | Disclosed limit |
| RR-F8 | Tiebreak order not shown | Standings caption explains points only | Minor |
| RR-F9 | Tie accepted against bouts showing a winner | Pips 1–0, then Other result "Tie" | Minor |
| RR-F10 | Phone bout list shows byes as "TBD" | 15 rows for 10 matches | Cosmetic |
| Phone | Champion card cramped; standings overflow | Run view | Cosmetic |

**Ranked fixes** (cumulative score)

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1; resetting a tiebreaker result removes later unplayed tiebreaker rounds | :5970; :5117-5128, :3563 | S | 4.0 (RR2 still caps) |
| 2 | Refuse a status change after a fought tiebreaker, or void its rows | :8397-8453, :8526 | S | 6.8 |
| 3 | Reset button agrees with the server | :3565 vs :5074-5083 | S | 6.9 |
| 4 | Standings scroll on phones | `.tn-tabs` | S | 7.1 |
| 5 | Head-to-head, tiebreakers at any rank, order shown (confirm intent) | :5899, :7935, :7976; `tpl:5795` | M | 7.5 |
| 6 | Pools to Brackets button for round-robin pools (after TD2) | `tpl:5763` | S | 7.6 |
| 7 | Tests for items 1–3 | tests | S | 7.8 |
| 8 | Honor or hide "Matches at once"; refuse a tie that contradicts bouts; fix bye rows | `tpl:19042`, `:14983`; :3994 | M | 8.0 |
| **Required to reach 9–10** | | | | |
| 9 | Ring assignment; tie and place-point policy; Playwright tests | engine, tests | L | 9.0 |

**Untested or unverified:** whether a late entrant's matches land back-to-back (unverified), two reeves at once, multi-member team rosters, over 64 entrants.

### Swiss

**Verified correct by execution:** sizes 2–64 (0 and 1 refused) against an independent oracle; 110 seeded runs, about 3,400 pairings, no avoidable rematch at realistic round counts; byes allocated correctly.

**Verified issues** (plus shared S1)

| Id | Issue | How a user triggers it / what they see | Severity |
|---|---|---|---|
| SW-F1 | No way to end early | No Finish in the menu; editing rounds does nothing | Workflow |
| SW-F2 | Correcting an early result means refighting later rounds | Reset disabled: "Round 3 already has results…" | By design, warned |
| SW-F3 | Withdrawal order changes the outcome | Same two withdrawals in opposite order gave walkover + bye vs a real match; confirm text overstates | Standings differ |
| SW-F4 | No late entrants | "Roster locked" | Disclosed limit |
| SW-F5 | Edit says saved, changes nothing | Rounds 4 → 3 saved; card still says 4 | Minor |
| SW-F7 | Phone standings clipped; tiebreak order not shown | Shared table clip (not re-measured on Swiss by the tester; measured by the lead) | Usability |

**Ranked fixes** (cumulative score)

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1 | :5970-5975 | S | 6.6 |
| 2 | "End after this round" | :7795-7842; `tpl:2820` | S | 6.9 |
| 3 | Re-pair an unfought next round on withdrawal; fix wording | :8443-8450; `tpl:14311` | S | 7.0 |
| 4 | Lock ignored settings on Edit; standings scroll | :781-803; `tpl:19011` | S | 7.3 |
| 5 | Correct a result in place | :4890-4912, :3586-3608 | M | 7.7 |
| 6 | Seeded oracle tests and an HTTP lifecycle test | tests | M | 7.9 |
| 7 | Late entrants | :1357-1361 | M | 8.0 |
| **Required to reach 9–10** | | | | |
| 8 | "Pair next round" control; areas; bye/Buchholz intent; browser tests | engine, UI | L | 9.0 |

**Untested or unverified:** pairing-search fallback at 15+ rounds with 32+ fighters (reproduced only in the library), manual round count of 1 and no n−1 cap, everyone-withdraws champion, two devices at once, exports, real rating seeding.

### Ironman

**Verified correct by execution:** wins, streaks, holders and ranks matched an independent replay over 55 runs (8,794 fights); 320 parallel fights saved without drift.

**Verified issues** (plus shared S1)

| Id | Issue | How a user triggers it / what they see | Severity |
|---|---|---|---|
| IM1 | **Wrong champion** after fixing a mis-tap | Mis-tap on ring 1, same fighter wins on ring 2, "Undo last fight" on ring 1 and re-tap: a streak that never happened decides a tie on wins | Cap |
| IM2 | **Lost result** after a lost reply | Reply dropped; the next real win by the same fighter on that ring says "already saved" and is discarded. Window: 10 minutes without reload. Needs only a bad connection | Cap |
| IM-F3 | Deck suggests the wrong challenger | A fighter who lost twice stayed suggested | Invites wrong taps |
| IM-F4a | Reactivated holder blocked on other rings | Withdraw, then Active | Minor |
| IM-F6 | Editing the time limit off and on ends the ironman | Duration 0, save, then 1: "Time is up" about 10 s later | Recoverable |
| IM-F9 | Card shows "🏆 undefined" | After a duplicate reply on the grid | Cosmetic |
| IM-F10 | Grid taps save without confirm; no tiebreak key on standings | Observed | By design / minor |
| IM minor | Placeholder king on an empty ring | "KING OF RING 2" before any fight | Cosmetic |

**Ranked fixes** (cumulative score)

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | Reuse a retry id only while the ring is unchanged (also stops the "undefined") | `tpl:18424-18432` | S | 4.0 (IM1, TD2, S1 still cap) |
| 2 | S1 and TD2 | :5970; :7541-7598 | S | 4.0 (IM1 still caps) |
| 3 | "Change winner" on a past fight, keeping its place | engine + UI | M | 5.9 |
| 4 | Record the loser; per-ring queue; pick the real challenger | `tpl:12074-12100`, `:15738-15777` | S–M | 6.5 |
| 5 | A withdrawn holder vacates the ring | :7132-7142 | S | 6.9 |
| 6 | A duration edit must not revive an old clock | :767-769 | S | 7.1 |
| 7 | Phone standings scroll and tiebreak key | `tpl` | S | 7.4 |
| 8 | Replay, correction-order and retry tests | tests | S–M | 7.7 |
| 9 | Fight-off for a tie at the top | engine + UI | M | 8.0 |
| **Required to reach 9–10** | | | | |
| 10 | Dethronings stat; draws if wanted; horn-fight rule; two-device tests | engine, tests | L | 9.0 |

**Untested or unverified:** server-side clock enforcement against a stale second device, withdrawn holder keeping a streak, fight-number mismatch in messages, double-tap guard, long-name truncation, lock screen, two accounts at once.

### Points

**Verified correct by execution:** 42,247 oracle checks across sizes 0–64 and both modes with no wrong total or rank; ties, corrections, finalize and reopen correct.

**Verified issues** (plus shared S1)

| Id | Issue | How a user triggers it / what they see | Severity |
|---|---|---|---|
| PT2 | A saved score hidden by a simultaneous round removal | Two reeve accounts, one removing the last round as the other scores it. Very narrow; not reproduced by clicks (reproduced with a forced order in the library) | Cap, timing |
| PT-F3 | No late entrants after Start Scoring | "Roster locked" | Disclosed limit |
| PT-F4 | A lone "." saves 0.00 | Open mode, "." and Enter: fighter now placed | Minor |
| PT-F5 | Withdrawn fighters can still be scored | Dialog says "Scoring stops for them"; scored 7.00 and led the standings | Medium |
| PT-F6 | Team rows labelled "#0" / "#" | Grid and card | Cosmetic |
| Phone | Score grid | 2 of 11 pips visible, no round headers; sideways swipe works | Usability |

**Ranked fixes** (cumulative score)

| # | Fix | Where | Effort | Score after |
|---|---|---|---|---|
| **Required to reach 8** | | | | |
| 1 | S1 | :5970-5975 | S | 4.0 (PT2 still caps) |
| 2 | Re-check round count and status inside the lock | :9792-9870; :857-896 | S | 6.8 |
| 3 | Rework the phone score grid; standings scroll | `tn-points-grid-scroll` | M | 7.3 |
| 4 | Late entrants | :1359; `tpl:2801` | M | 7.6 |
| 5 | Refuse "."; lock withdrawn cells or change the dialog | :9815-9820; `tpl:14313` | S | 7.7 |
| 6 | Oracle, profile and race tests | tests | M | 8.0 |
| **Required to reach 9–10** | | | | |
| 7 | Countback or best-of-N if wanted; Playwright grid tests | engine, tests | L | 9.0 |

**Untested or unverified:** over-long point scale truncation, collab repaint, exports in the browser, over 64 entrants.

## 3. Shared-layer findings

**Verified correct:** permissions for 8 roles across 45 actions including cross-tournament ids; seeding and Quick Bracket placement at sizes 0–64; Pools to Brackets seeding order; two-scorer races on a match; leaderboard, report and export agreement.

| Id | Issue | How a user triggers it / what they see | Affects | Severity |
|---|---|---|---|---|
| S1 | Profile shows a place for an unplaced fighter (`:5970-5975`) | Disqualify a fighter, finish, open their profile's Tourneys tab: "4 of 4" while standings show "–" | all six | Cap (display) |
| TD2 | Withdrawn fighter still promoted (`:3112`, `:7541`, `:7598`) | Participants → Withdraw after an Ironman pool finishes → Pools to Brackets: seeded and active in the playoff, next fighter cut. The withdraw dialog says finished brackets are unchanged | Ironman | Cap |
| L1 | Team registrations report success but vanish (`:1405-1480`) | Needs two organizers adding teams within about 20 ms, even in different tournaments. Not reproduced by clicks (one login is serialized); 20/20 forced pairs through the web endpoint lost one team | team events | Rare, silent |
| TD3a | Copy bracket loses team records (`:549`) | Team bracket → Copy: only 1 of 3 teams keeps its roster | team events | Medium |
| Phone | Standings tables cannot be scrolled (`.tn-tabs` clip) | Swiping does nothing; "Desktop view" and landscape still clip; headers misalign | all | Usability |
| TD-F5 | "Performance Score" seeding is entry order | Offered in Add/Edit Bracket and Pools to Brackets; no ratings exist | single, double, RR, Swiss | Misleading |
| TD-F7 | Setup changes don't reach other devices | New bracket missing in a second tab; header and tab counts disagree | all | Minor |
| TD-F8 | Duplicate add gives a developer error | "check DB sql_mode and table constraints" | all | Cosmetic |
| TD-F9 | A full Quick draw takes no 9th fighter | Use the Participants tab | single, double | Minor |
| TD-F12 | No way to delete a tournament | Edit offers only Clear / Cancel / Save | all | Missing control |
| TD-F13 | Alias-only entrant can't be linked to a player | Menu offers Withdraw / Remove only | all | Gap |
| TD-F16 | Rename to an existing alias allowed | Two identical names; fighter count disagrees | all | Minor |
| TD-F20 | Heavy organizer page | 1.09 MB HTML (328 KB transferred) for 8 fighters | all | Performance |

**Seen by the tester, not previously reported (not independently re-verified):**
- Points brackets in setup or unscored say "No contest. Every fighter is disqualified, so nobody is placed."
- The Ironman podium "(3 wins)" text is hard to read on the yellow card.
- Logout returned a 504 while an unscoped tournament-list query ran for over 85 s on this database (about 5,000 mostly test tournaments).

**Unverified, not counted:** Quick Start reordering seats before a refusal; CSV export formula injection; a one-off empty team assignment under load.

## 4. Recommended fix order

| # | Fix | Types | Effort |
|---|---|---|---|
| 1 | Profile history shows no place for unplaced fighters | all | S |
| 2 | Ironman: reuse a retry id only if the ring hasn't changed | Ironman | S |
| 3 | Round robin: clear or lock tiebreaker results when their tie changes | Round robin | S |
| 4 | Team registration as a checked transaction; keep team records on copy | team events | S–M |
| 5 | Points: re-check the round count inside the lock | Points | S |
| 6 | Pools to Brackets skips roster-withdrawn fighters | Ironman, playoffs | S |
| 7 | Ironman: "change winner" without reordering the log | Ironman | M |
| 8 | Phones: scrollable Standings tables; wrap Grand Final buttons | all | S |
| 9 | Phones: rework the Points grid and Track Fights rows | Points, elimination | M |
| 10 | Points: make withdrawn behaviour match the dialog; reject "." | Points | S |
| 11 | Swiss: end early, re-pair on withdrawal, lock ignored settings | Swiss | S |
| 12 | Single elimination: unblock the semifinal reset; fix the bye hint | single | S |
| 13 | Ironman: real challenger on the deck, vacate withdrawn holder, duration-edit clock | Ironman | S–M |
| 14 | Double elimination: confirm Waive, fix slot label, better drop mapping | double | S–M |
| 15 | Round robin: Reset button, tie-vs-bouts check, bye rows, ties below 1st | Round robin | S–M |
| 16 | Late entrants (Points, Swiss) | Points, Swiss | M |
| 17 | Hide or relabel "Performance Score"; clearer duplicate error; sync setup changes | shared | S–M |
| 18 | Release checklist below, then migrate, reload php-fpm, deploy | release | S |
| 19 | Per-type math tests, shared-layer tests, Playwright lifecycle tests | all | M–L |

Fixes 1–7 remove every confirmed cap.

## 5. Release checklist: migrations (deploy matters, not user-triggered)

From the director reviewer, replayed into a scratch database; not re-verified by the end-user tester.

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

## 6. Removed as false positives

| Removed claim | Why |
|---|---|
| Match reset over GET bypasses the origin check (was TD1) | Needs a crafted link; no on-screen action causes it |
| Team Pools to Brackets always fails | The button exists only on Ironman standings; Ironman has no teams |
| Misleading void-semifinal refusal (single) | The 3rd-place banner requires two real semifinal losers |
| All-annulled round robin Finish names unplaced fighters | A completed bracket offers no Finish control |
| Clearing a Points bracket un-finalizes it | Points brackets never show Re-generate |
| Any user can join the reeve presence list | The heartbeat runs only for organizers and reeves |
| Anonymous JSON service exposure | API only |
| Standings points accept other than 8 values | The form has exactly 8 inputs |
| Playtest note lost its styling | Renders styled (dark theme checked) |

## Evidence, side effects and limits

- Scripts are in the session scratchpad `/private/tmp/claude-501/s/785670036589/scratchpad/` (`se de rr sw im pt td lead e2e`). The pre-verification report with full reviewer evidence is kept beside this file as `2026-12-05-assessment-pre-verification.md`; where the two differ, this file governs. A reboot can clear the scratchpad.
- Left in the local dev database: `TRA-*` tournaments; test accounts `trassess_{se,de,rr,sw,im,pt,td,lead}` **with the global admin role** and short-lived tokens; other `trassess_*` fixture players; orphan team rows from stress runs; scratch database `tra_td_mig`.
- Not covered: real phones and touch, light theme, two different accounts acting at once in the browser, exports and downloads, load beyond 64 entrants, production data.

## 7. Fix status (2026-12-06)

All verified issues in sections 2-4 were fixed except those listed below; each task was reviewed, then the whole change was reviewed.
Tests: 253 PHP (unit + integration), 321 JavaScript, 4 browser tests. Caps S1, RR1, RR2, IM1, IM2, PT2 and TD2 are fixed and pinned by tests.
Not re-scored: scores above are the pre-fix assessment.

Owner rulings applied: Ironman streak/ranking rules (ongoing streak ends when the holder is beaten or withdraws, best streak kept, ranking wins then best streak, no losses tracked); live Ironman screen is the original keypad; best-of rejects bouts that contradict the winner.

Left as is on purpose: head-to-head tiebreak, what Record Result "disqualified" means in double elimination, Ironman fight-off, correcting an early Swiss result in place, Swiss pre-round-1 withdrawn bye (B3), tiebreaker after accepted joint winners, late Swiss entrant waiting for round 2 in an even field, withdrawn fighters shown as greyed squares on the Ironman pad, match reset over a plain link (removed as non-user-triggered; still a security hole), deleting a tournament sends no live update.
Release: see release-runbook.md (rehearsal on a restored production backup is required).
