# Elections and Althings: design

User guide: `docs/elections-and-althings-guide.md`.

## Shape

| Piece | Owns |
|---|---|
| `Ballot` | One vote from draft to certified; items, candidates, roll, casting, counting, seating |
| `BallotRules` | Per-kingdom settings, schedule and candidate checks, how an item is decided. No SQL |
| `BallotStore` | Shared SQL and people helpers; `BallotRefusal` for anything a user can be told |
| `Corpora` | Versions, committee, proposals, writing passed changes into the next version |
| `CorporaOutline` | Pure text work: parse an outline, apply changes, renumber, compare, check |

An election and an Althing are the same object (`ork_ballot.kind`); they differ in their items and rules. Methods start lowercase so the JSON gateway cannot reach them; the UI goes through `Controller_BallotAjax`, which requires the CSRF token.

## Decisions

- **Secret by structure.** `ork_ballot_roll` says who voted, to the day. `ork_ballot_cast` holds choices with random ids and no player, time or shared key. Nothing is logged per vote. A database administrator reading server query logs could still correlate the two.
- **Status follows the clock on read.** `load()` opens and closes votes under a row lock, so no cron is needed. Undecided candidates or an empty manual roll hold voting shut.
- **Eligibility is not reimplemented.** The roll uses the same `VotingRules` as the report, rechecked when a vote is cast.
- **Results stay hidden, managers included, until voting closes,** and from everyone else until certified.
- **Rules warn; they do not forbid.** Timing outside the corpora needs a public reason. Only incoherent schedules are blocked.
- **Conflict rule is per ballot.** Anyone on the ballot loses management of the whole of it. The KCG corpora speaks per position; this is stricter.
- **Voting can be extended, never shortened.**
- **Paper counts come before ties.** Re-entering them clears tie decisions.
- **Proposals store operations, not text dumps** (`amend`, `strike`, `insert_after`, `insert_under`, each with the original wording), so a changed base document is noticed and passed changes can be applied mechanically.

## Kingdom settings

Crystal Groves is configured from its corpora v5.3, with citations. Other kingdoms get neutral defaults in `BallotRules::forKingdom()`.

## Not covered

The ORK has no officer seat for Senator, Guildmaster of Knights or class guildmasters. They can be elected here, but not seated.
