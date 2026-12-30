# Elections and Althings: design

User guide: `docs/elections-and-althings-guide.md`.

## Shape

| Piece | Owns |
|---|---|
| `Ballot` | One vote from draft to certified; items, candidates, roll, casting, counting, seating |
| `BallotRules` | Per-kingdom settings, schedule and candidate checks, how an item is decided. No SQL |
| `BallotStore` | Shared SQL and people helpers; `BallotRefusal` for anything a user can be told |
| `Corpora` | Versions, drafts, committee, proposals, tracked changes and writing them in, typo fixes, the public record |
| `CorporaOutline` | Pure text work: parse, number, apply changes, compare, check, judge a fix |
| `script/corpora-outline.js` | The editor's structure edits, pure. `number()`, `table()` and `inline()` are twins of the PHP |
| `script/corpora-field.js` | Editable line and table grid, shared by the editor, proposals and typo fixes |
| `script/corpora-file.js` | Reads a Word file or PDF into the outline, in the browser |

An election and an Althing are the same object (`ork_ballot.kind`); they differ in their items and rules. Methods start lowercase so the JSON gateway cannot reach them; the UI goes through `Controller_BallotAjax`, which requires the CSRF token.

## Decisions

- **Secret by structure.** `ork_ballot_roll` says who voted, to the day. `ork_ballot_cast` holds choices with random ids and no player, time or shared key. Nothing is logged per vote. A database administrator reading server query logs could still correlate the two.
- **Status follows the clock on read.** `load()` opens and closes votes under a row lock, so no cron is needed. Undecided candidates or an empty manual roll hold voting shut.
- **Eligibility is not reimplemented.** The roll uses the same `VotingRules` as the report, rechecked when a vote is cast.
- **Only the officer running a vote sees totals while it is open,** so they can troubleshoot. Everyone else waits until it is certified.
- **Rules warn; they do not forbid.** Timing outside the corpora needs a public reason. Only incoherent schedules are blocked.
- **Conflict rule is per ballot.** Anyone on the ballot loses management of the whole of it. The KCG corpora speaks per position; this is stricter.
- **Voting can be extended, never shortened.**
- **Paper counts come before ties.** Re-entering them clears tie decisions.
- **Proposals store operations, not text dumps** (`amend`, `strike`, `insert_after`, `insert_under`, each with the original wording), so a changed base document is noticed and passed changes can be applied mechanically.

- **The corpora on file is optional.** Voting never needs it. A proposal with `document_id` 0 quotes its own wording and stays that way if a corpora is added later; an agenda item can carry its wording in `snapshot_json` with no proposal at all. Neither is ever offered for writing in.
- **The server owns numbering.** The editor sends kind, depth, style, words and any pinned number; `CorporaOutline::number()` numbers them again on every save.
- **A table is text.** It is stored as Markdown rows, so quoting, amending and striking need no special case. Only display and comparison look inside.
- **Drafts carry `was`,** the number a provision had before it moved, until references to it are updated. A draft with references waiting cannot be published.
- **Writing in is whole proposals only.** Members voted on each as one question. Existing references follow renumbering; a reference in newly voted wording is left as written and flagged, because its author may have meant either number.
- **Fixes without a vote** follow KCG IV.5.5 to IV.5.7: refused if a word that carries a rule changes, recorded publicly, reversible.

## Kingdom settings

Crystal Groves is configured from its corpora v5.3, with citations. Other kingdoms get neutral defaults in `BallotRules::forKingdom()`.

## Not covered

The ORK has no officer seat for Senator, Guildmaster of Knights or class guildmasters. They can be elected here, but not seated.
