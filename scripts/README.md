# Dev scripts

## simulate_tournament.php — generate a test tournament

Generates a realistic, fully-played-out tournament for a kingdom or park by driving the
real tournament library API (`CreateTournament` → `AddBracket` → `AddParticipant` →
`GenerateMatches` → `PostMatchResult`), so the simulated data is identical to what the
live app produces.

What it creates:
- 8–32 random participants drawn from members who have signed in within the past year
- 3–5 random individual brackets (always at least one single- and one double-elimination)
- One bracket each of Swiss, ironman, points, round robin with an annulled withdrawal, and
  single-elimination teams
- Every bracket is played to completion
- A tournament dated on a random day within the past 90 days, with standings

Run it (against the Docker app container):

```bash
docker exec -i ork3-php8-app php /var/www/ork.amtgard.com/scripts/simulate_tournament.php --kingdom=17
# or scope to a park:
docker exec -i ork3-php8-app php /var/www/ork.amtgard.com/scripts/simulate_tournament.php --park=<park_id>
```

It prints the new tournament id, per-bracket standings, and a link to view the result in
the Tournament Report (`Reports/tournaments&KingdomId=<id>`).

Notes:
- The script logs in through `Authorize()` as a player with edit rights over the kingdom or
  park, using a random password, so it needs the local login bypass in
  `class.Authorization.php`. On exit it ends that session and deletes the credential row the
  login stored.
- To remove a simulated tournament, use `Tournament::DeleteTournament` (cascades to its
  brackets/participants/matches).
