# Circle of Knights Manager — design

Status: approved 2026-11-28. Branch `feature/knight-management`.

## Intent

Give a kingdom's knights one place to see who the knights are and whether they are eligible, and to run
the pipeline from a first mention to knighthood. Kingdom-level module. User guide: `docs/knight-circle-guide.md`.

## Orders

`KnightCircle::ORDERS` mirrors `Award::GetKnightAwardMap()`: 17 Flame, 18 Crown, 19 Serpent, 20 Sword,
245 Battle. The fifth order is Knight of Battle; there is no "Chivalry" award in the repo. Holding a
knighthood is a live (non-revoked) award whose effective award id (alias first) is in that set, as in
`Report::PlayerAwards`. Ladder awards map to orders through `LADDER_ORDER` (mirrors the private
`Report::ladderKnightGroupMap`); master awards via `Award::GetLadderMasterMap()`. Ladder rank is
`GREATEST(MAX(rank), COUNT(awards))` per ladder, excluding revoked.

## Data model (`db-migrations/2026-11-28-knight-circle.sql`)

* `ork_knight_circle_config` — one row per kingdom: min sign-ins, window, sign-in mode and scope,
  online mode, dues/waiver/residence/principality/suspension rules, minimum knight months, use
  kingdom voting rules, watchlist minimum rank, officers-see-pipeline, caveat. No row means code defaults.
* `ork_knight_circle_admin` — GMoK and deputies, unique per kingdom and player.
* `ork_knight_candidate` — one row per (kingdom, player, order); stage, source, sort order.
* `ork_knight_candidate_history` and `ork_knight_candidate_note` cascade from the candidate.

Candidates are never hard-deleted. Dismissal is a stage, so reconcile does not re-add. The suggested
watchlist is computed, not stored. Migration is idempotent; restart the app container afterwards.

## Server

* `KnightCircle` (system/lib/ork3): permissions (`access`), config (pure `normalizeConfig`), officers
  (`setGmok`, `addDeputy`, `removeAdmin`), `roster` and pure `evaluateEligibility`. Roster = resident
  active non-Legend knights plus non-resident knights with in-scope sign-ins in the window. Attendance and
  dues scoping copy `Report::GetVotingEligible`. Cached 300s via ghettocache; saving config busts it.
* `KnightCandidate`: stages and `TRANSITIONS` (pure `canTransition`), `board`, `suggestions`, idempotent
  `reconcile`, `addCandidate`, `moveCandidate`, notes, and best-effort `onAwardGranted`, called from
  `Player::AddAward` inside try/catch.
* Candidate facts (`candidate()['Facts']`): `KnightCircle::playerFacts()` runs the roster's own fact SQL
  (shared `factScope` / `factColumnsSql` / `attendanceJoinSql`, so scoping and config cannot drift) for one
  player: SignIns, WindowMonths, SignInMode, SignInScope, MinSignIns, DuesPaid, DuesUntil, Waivered,
  Resident. `KnightCandidate::orderLadderFacts()` (pure) adds Ladders [{Name, Rank, Master}] for
  the ladders that lead to the candidacy's order. No eligibility verdict.
* Transitions: a person may move a card from any stage to any other (catch-up: Masterhood -> Knight-Elect),
  except into knighted, which the system alone enters; knighted->[]. Revised 2026-11-27 from an
  adjacent-only graph.
* Knighted lane (`knightedLane`): every live knighthood first granted in the past 6 months to a family
  resident or by the family, newest first; candidacy cards where they exist, else read-only cards
  (CandidateId 0). Older knighted rows stay on record but leave the lane. Knighting moves only that order's
  candidacy; candidacies for other orders stay. Go-live backfill `2026-11-29-knight-circle-recent-knights.sql`
  (PB) gives the past 6 months' knightings Knighted rows and adds source `knighted_auto`.
* Board layout: Holding folds to a 40px vertical tab at the far left (open 240px, per-viewer
  localStorage); the chevron path is the first row of the lanes grid, so each chevron is its column's header (no separate lane headers; only Holding keeps one) and both scroll together. Chevrons are drop targets.
* Suggestions carry `LastSignIn` (any park) and `Recent` (within a year); the drawer hides non-recent
  players behind "Show older candidates".
* Reconcile: candidates whose player now holds the order become knighted; watchlist rows with the master
  become masterhood; resident masters without the knighthood and no row are inserted as masterhood
  (`master_auto`). Never moves backwards.
* Model `Model_KnightCircle` is a thin pass-through; controllers `KnightCircle` (page) and
  `KnightCircleAjax` (GET roster/board/candidate; POST candidate_add/move, note_add/delete,
  config_save, gmok_set, deputy_add, admin_remove). Writes are POST only; audit via `dangeraudit`.

## Permissions

ORK admin: all. GMoK and deputies: view and manage. Kingdom AUTH_CREATE: view and appoint GMoK/deputies.
AUTH_EDIT officers: view (pipeline when `officers_see_pipeline`). Resident knights: view-only, own
candidacies hidden. Others: none. GMoK must be an active, non-Legend knight (ORK admin bypass).

Revised 2026-11-30 (user-approved): the kingdom's own GMoK (its `role = 'gmok'` row) may also add deputies
and remove deputy rows. The GMoK may not name, replace or remove a GMoK (its own row included); deputies
appoint no one. `access()` gains `CanDeputize` (CanAppoint or the kingdom's GMoK); `CanAppoint` keeps its
meaning (Kingdom CREATE or ORK admin). The Legend refusal, active-player check and danger audit apply to
GMoK appointments as before. The page's player picker (`KingdomAjax/playersearch/{kid}&scope=own`) needs
only a login, so a GMoK with no kingdom office can use it.

## UI

`KnightCircle_index.tpl` in the `.rp-*` shell with Roster / Candidates / Settings tabs. Candidates is a
chevron path Watchlist > Masterhood > Under Discussion > Voting > Knight-Elect > Knighted with Holding as a
side column, a Suggested drawer, drag and drop plus a Move-to menu, a leaving-Voting modal (outcome,
votes, comment), and a side panel for facts, history and notes. Assets `knightcircle.js` / `knightcircle.css`.

## Kingdom page integration

`Controller_Kingdom::profile()` sets `CanViewKnightCircle` from `Model_KnightCircle->access()['CanView']`
(logged-in only, wrapped so a failure never breaks the page). `Kingdomnew_index.tpl` adds a Circle of
Knights link in Reports > Awards when allowed, and a "Circle of Knights: Guildmaster" link
(`KnightCircle/index/{kid}&tab=settings`) in the Admin tab for CanManageKingdom. A What's New item is
added to the unreleased block; version constants are not bumped here.

## Deployment

1. Apply `db-migrations/2026-11-28-knight-circle.sql` (idempotent).
2. Apply the one-time go-live backfill `db-migrations/2026-11-29-knight-circle-recent-knights.sql`.
3. Restart the app container (or reload php-fpm): yapo holds the schema cache in APCu, so new tables and
   columns read empty in the web app until it does.

(Moved here from the user guide's Tips, 2026-11-30.)

## Revised 2026-12-26 (code and usability review)

* Suspended players are suppressed everywhere (`KnightCircle::notSuspendedSql()`: flag set and end date not
  passed). The `exclude_suspended` setting and column are gone.
* Nobody sees or acts on their own candidacy, Circle admins and ORK admins included.
* A GMoK or deputy row counts only while its player is active, not suspended, not a Legend and living in the
  kingdom family (`officeOf`). `admins()` rows carry `Lapsed`.
* `include_principalities` alone decides the family (`GetFamilyKingdomIds`), not the kingdom's statistics flag.
* With `use_kingdom_voting_rules`, a resident missing from the voting report fails.
* A revoked knighthood keeps its card at the top of the Knighted lane, flagged, movable per
  `REVOKED_TRANSITIONS`; adding the player again reinstates it.
* `dismissed` is an `ADD_STAGES` value (turning a suggestion down). An all-blank vote tally is stored as none.
* A player's cards in one column stack; the client moves a stack one card at a time.
* The What's New item waits in a comment in `orkui/whats_new_content.php` for the next release's version.

## Decisions on open questions

Fifth order is Battle (245). Roster includes residents plus signed-in non-residents. Own candidacies
are hidden from non-admin viewers. Officers see the pipeline by default. The GMoK must be a knight.
Deputies are supported. A knighthood revoked after Knighted stays `knighted`, with a flag, until an officer moves it.
