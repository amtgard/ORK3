# Elections & Althings — How to Use

Kingdoms and parks can hold officer elections and althing votes in the ORK. Officers build a
ballot, members vote from their phone or computer until the closing time, and the results are
published once every open question about them is settled.

---

## Turning it on

Online voting is **off for every kingdom** until an ORK administrator turns it on. Open
`Voting/index/Kingdom_<id>` (or **Elections & Althings** in the kingdom's Admin Tasks tab) and use
**Turn on** at the bottom. It covers the kingdom and its parks. Turning it off stops new
elections; voting that is already open carries on.

Start with one or two kingdoms, and hold a practice vote before a real election.

---

## Who can do what

| Job | Who can do it |
|---|---|
| **Create an election or althing** | Kingdom or park officers with edit authority there, and ORK admins |
| **Manage it** | The same people, plus any **election manager** they name for that one event |
| **Vote** | Members who meet the kingdom's voting rules, the same ones as the Voting Eligible report |
| **See results** | Anyone, once published |
| **Look up one member's ballot** | ORK admins only, with a reason that goes into the history |

A **candidate** can help build the ballot but can never close voting, cancel, enter paper ballots,
decide held ballots, break a tie or publish. If every officer is running, name an election
manager who is not.

---

## Holding a vote

1. **Create it.** Title, opening and closing times, and optional settings. Times are typed in
   Eastern Time. Voters see them in their own time zone.
2. **Build the ballot.** Add offices and their candidates, Yes or No questions, or pick-one
   questions. *How it is voted on and counted* chooses between:
   - **Most votes wins** — even with less than half.
   - **More than half** — if nobody gets there, you declare a winner with a reason, or hold a runoff.
   - **Ranked choice** — voters rank; the last-placed candidate is removed each round and their
     votes move to the next choice, until someone has more than half.

   An office with **one candidate** becomes a Yes or No vote, and Yes needs more than half.
3. **Review the ballot.** You see it as voters will. Mark it **ready** to open at the opening time, or
   open it now. A ballot that is not marked ready never opens. Editing it takes the mark off.
4. **While voting is open** you see turnout, never results. Copy the voting link to share it.
5. **Decide the held ballots** after it closes, before anyone sees a result.
6. **Settle anything undecided** — a tie, no majority, a missed quorum. What you write is published.
7. **Publish.** You can take results down again; the history records it.

### Held ballots

If only a member's dues are missing, their ballot is accepted and **held**. It counts by itself when
their dues are recorded. Whatever is still held at the close, a manager counts or leaves out, with
a reason. Results stay hidden until that is done, so no one can tell how a held ballot votes.

### Paper ballots

**Enter a paper ballot** types one in for a member. It needs a reason, warns before replacing an
online vote, and tells the member it happened. The number of paper ballots is published.

### Changing a ballot after voting starts

**Pause to edit the ballot** stops voting while you fix it. Before voting resumes you are shown each
race people have already voted in that your change affects, and choose to **keep** those votes or
**clear** them. Only the changed races are cleared, and those members are asked to vote there
again. When a race switches between one candidate and several, its votes have to be cleared,
because Yes and No mean nothing on the new ballot.

---

## Ties

A shared last place in ranked choice is settled by the count itself when it cannot matter: everyone
who could not catch up even with all their votes combined goes together. A tie that could change the
result stops the count, and a manager says who is removed and how that was decided.

---

## What is private

Managers never see who voted for whom, and nobody sees a result while voting is open. Votes are
stored with the voter's name, so ORK administrators can technically look one up; doing so needs a
reason and is recorded. Someone entering a paper ballot sees that ballot. The ballot page tells
voters all of this.

---

## For whoever runs the server

- **Database:** apply `db-migrations/2026-12-23-voting-module.sql`. It is safe to run twice.
- **Schedule (optional):** run `bin/voting-sweep.php` every minute from cron. Without it elections
  still open and close correctly, but only when someone next loads a voting page.
- **Time zone:** times are stored in UTC and shown in Eastern. To change that, define
  `VOTING_TIMEZONE` in the site config, for example
  `define('VOTING_TIMEZONE', 'America/Chicago');`. Stored elections keep their real times.
- **Voting rules** live in `system/lib/ork3/class.VotingRules.php`. A kingdom without an entry uses six
  sign-in weeks in six months, plus dues and a waiver, and its officers are told so on the page.
- **Code:** `class.Voting.php` (events and ballots), `class.VotingTally.php` (counting),
  `class.VotingEligibility.php` (who may vote and why not), `class.VotingClock.php` (time).
- **Tests:** `tests/Unit/VotingTallyTest.php`, `tests/Unit/VotingClockTest.php` and
  `tests/Integration/VotingTest.php`.
