<?php

/** Part of Tournament (class.Tournament.php). Places: each bracket's table, the tournament leaderboard and its points, a player's history. */
trait TournamentStandings
{
    /**
     * GetStandings($request)
     * Aggregates wins/losses/byes/points per participant from ork_match.
     * Request: BracketId (required)
     */
    public function GetStandings($request)
    {
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required');
        }

        // Look up bracket type (method, participants) to branch standings logic.
        $bpRow = $this->q("SELECT participants, method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id LIMIT 1");
        $bpRow && $bpRow->next();
        $bracketParticipants = $bpRow ? (string)$bpRow->participants : 'individual';
        $bracketMethodGs     = $bpRow ? (string)$bpRow->method : '';
        // Places are final only once the bracket is complete or finalized; before that every
        // row carries Provisional=true and no one is champion yet.
        $provisional = !in_array($bpRow ? (string)$bpRow->status : '', ['complete', 'finalized'], true);

        if ($bracketMethodGs === 'points') {
            // Points rows carry Place (null for non-active); expose it as Rank, with
            // non-active participants numbered after the active ones, so standings
            // consumers (leaderboard place points) can rank points brackets too.
            $ps = $this->GetPointStandings(['BracketId' => $bracket_id]);
            if (($ps['Status'] ?? 1) == 0 && is_array($ps['Detail'] ?? null)) {
                // Identity fields match-standings rows carry (leaderboard keys people by
                // MundaneId; profile link / park column). Team brackets have no single mundane.
                $ident = [];
                $isTeamGs = ($bracketParticipants === 'team');
                $ir = $this->q("SELECT p.participant_id, p.park_id,
						" . ($isTeamGs ? "pk.name" : "COALESCE(pk.name, MIN(mpark.name))") . " AS park_name,
						" . ($isTeamGs ? "0" : "COALESCE(MIN(pm.mundane_id), 0)") . " AS mundane_id
					FROM " . DB_PREFIX . "participant p
						" . ($isTeamGs ? "" : "LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
						LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = pm.mundane_id
						LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = mn.park_id") . "
						LEFT JOIN " . DB_PREFIX . "park pk ON pk.park_id = p.park_id
					WHERE p.bracket_id = $bracket_id
					GROUP BY p.participant_id, p.park_id, pk.name");
                if ($ir) {
                    while ($ir->next()) {
                        $ident[(int)$ir->participant_id] = [(int)$ir->park_id, $ir->park_name, (int)$ir->mundane_id];
                    }
                }
                foreach ($ps['Detail'] as $i => &$row) {
                    $row['Rank'] = ($row['Place'] !== null) ? (int)$row['Place'] : $i + 1;
                    $row['Placed'] = ($row['Place'] !== null);
                    $row['Provisional'] = $provisional;
                    [$row['ParkId'], $row['ParkName'], $row['MundaneId']] = $ident[(int)$row['ParticipantId']] ?? [0, null, 0];
                    $row['IsTeam'] = $isTeamGs;
                    // Match-standings keys the placement list groups on (no W/L/T/B here).
                    $row['Points'] = (float)$row['Total'];
                    $row['Wins']   = 0;
                    $row['Losses'] = 0;
                    $row['Ties']   = 0;
                    $row['Byes']   = 0;
                }
                unset($row);
            }
            return $ps;
        }

        // Win/loss result codes come from the single shared mapping (directional
        // forfeit/DQ + legacy codes), identical to ResolveWinnerId.
        $p1Wins = TournamentReport::sqlP1Wins();
        $p2Wins = TournamentReport::sqlP2Wins();

        if ($bracketParticipants === 'team') {
            // Team brackets: group only by participant (not by mundane_id) so each team
            // yields exactly one standings row. No per-member award decoration.
            $sql = "SELECT
					p.participant_id,
					p.participant_number,
					p.alias,
					p.park_id,
					pk.name AS park_name,
					p.warrior_level,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id AND m.result IN ($p1Wins)) OR (m.participant_2_id = p.participant_id AND m.result IN ($p2Wins)) THEN 1 END) AS wins,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id AND m.result IN ($p2Wins)) OR (m.participant_2_id = p.participant_id AND m.result IN ($p1Wins)) THEN 1 END) AS losses,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id OR m.participant_2_id = p.participant_id) AND m.result = 'tie' THEN 1 END) AS ties,
					COUNT(CASE WHEN m.result IS NULL OR m.result = '' THEN NULL
					            WHEN m.participant_1_id = p.participant_id AND m.participant_2_id = 0 THEN 1
					            WHEN m.participant_2_id = p.participant_id AND m.participant_1_id = 0 THEN 1 END) AS byes,
					p.im_wins, p.im_current_streak, p.im_max_streak,
					p.status, p.withdraw_mode
				FROM " . DB_PREFIX . "participant p
					LEFT JOIN " . DB_PREFIX . "match m ON (m.participant_1_id = p.participant_id OR m.participant_2_id = p.participant_id) AND m.bracket_id = $bracket_id AND m.voided = 0
					LEFT JOIN " . DB_PREFIX . "park pk ON pk.park_id = p.park_id
				WHERE p.bracket_id = $bracket_id
				GROUP BY p.participant_id, p.participant_number, p.alias, p.park_id, p.warrior_level, pk.name, p.status, p.withdraw_mode
				ORDER BY wins DESC, losses ASC, p.participant_id ASC";

            $r = $this->q($sql);
            $standings = [];
            $roster = $this->teamRoster($bracket_id);
            if ($r !== false && $r->size() > 0) {
                while ($r->next()) {
                    $wins   = (int)$r->wins;
                    $losses = (int)$r->losses;
                    $ties   = (int)$r->ties;
                    $pid    = (int)$r->participant_id;
                    $standings[] = [
                        'ParticipantId'    => $pid,
                        'ParticipantNumber' => (int)$r->participant_number,
                        'Alias'            => $r->alias,
                        'ParkId'           => (int)$r->park_id,
                        'ParkName'         => $r->park_name,
                        'MundaneId'        => 0,
                        'IsTeam'           => true,
                        'TeamWarriorLevel' => (int)$r->warrior_level,
                        'Members'          => $roster[$pid] ?? [],
                        'Wins'             => $wins,
                        'Losses'           => $losses,
                        'Ties'             => $ties,
                        'Byes'             => (int)$r->byes,
                        'Points'           => ($wins * 3) + ($ties * 1),
                        'ImWins'           => (int)$r->im_wins,
                        'ImCurStreak'      => (int)$r->im_current_streak,
                        'ImMaxStreak'      => (int)$r->im_max_streak,
                        'Status'           => (string)$r->status,
                        'WithdrawMode'     => (string)$r->withdraw_mode,
                    ];
                }
            }
        } else {
            // Individual bracket path (unchanged)
            $sql = "SELECT
					p.participant_id,
					p.participant_number,
					p.alias,
					p.park_id,
					COALESCE(pk.name, mpark.name) AS park_name,
					pm.mundane_id,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id AND m.result IN ($p1Wins)) OR (m.participant_2_id = p.participant_id AND m.result IN ($p2Wins)) THEN 1 END) AS wins,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id AND m.result IN ($p2Wins)) OR (m.participant_2_id = p.participant_id AND m.result IN ($p1Wins)) THEN 1 END) AS losses,
					COUNT(CASE WHEN (m.participant_1_id = p.participant_id OR m.participant_2_id = p.participant_id) AND m.result = 'tie' THEN 1 END) AS ties,
					COUNT(CASE WHEN m.result IS NULL OR m.result = '' THEN NULL
					            WHEN m.participant_1_id = p.participant_id AND m.participant_2_id = 0 THEN 1
					            WHEN m.participant_2_id = p.participant_id AND m.participant_1_id = 0 THEN 1 END) AS byes,
					p.im_wins, p.im_current_streak, p.im_max_streak,
					p.status, p.withdraw_mode
				FROM " . DB_PREFIX . "participant p
					LEFT JOIN " . DB_PREFIX . "participant_mundane pm ON pm.participant_id = p.participant_id
						LEFT JOIN " . DB_PREFIX . "mundane mn ON mn.mundane_id = pm.mundane_id
							LEFT JOIN " . DB_PREFIX . "park mpark ON mpark.park_id = mn.park_id
					LEFT JOIN " . DB_PREFIX . "match m ON (m.participant_1_id = p.participant_id OR m.participant_2_id = p.participant_id) AND m.bracket_id = $bracket_id AND m.voided = 0
					LEFT JOIN " . DB_PREFIX . "park pk ON pk.park_id = p.park_id
				WHERE p.bracket_id = $bracket_id
				GROUP BY p.participant_id, p.participant_number, p.alias, p.park_id, pm.mundane_id, park_name, p.status, p.withdraw_mode
				ORDER BY wins DESC, losses ASC, p.participant_id ASC";

            $r = $this->q($sql);
            $standings = [];
            $std_mids = [];
            if ($r !== false && $r->size() > 0) {
                while ($r->next()) {
                    $wins   = (int)$r->wins;
                    $losses = (int)$r->losses;
                    $ties   = (int)$r->ties;
                    $mid = (int)$r->mundane_id;
                    if ($mid > 0) {
                        $std_mids[$mid] = true;
                    }
                    $standings[] = [
                        'ParticipantId' => (int)$r->participant_id,
                        'ParticipantNumber' => (int)$r->participant_number,
                        'Alias'         => $r->alias,
                        'ParkId'        => (int)$r->park_id,
                        'ParkName'      => $r->park_name,
                        'MundaneId'     => $mid,
                        'WarriorCount'  => 0,
                        'WarriorRank'   => 0,
                        'IsWarlord'     => false,
                        'IsKnightSword' => false,
                        'Wins'          => $wins,
                        'Losses'        => $losses,
                        'Ties'          => $ties,
                        'Byes'          => (int)$r->byes,
                        'Points'        => ($wins * 3) + ($ties * 1),
                        'ImWins'        => (int)$r->im_wins,
                        'ImCurStreak'   => (int)$r->im_current_streak,
                        'ImMaxStreak'   => (int)$r->im_max_streak,
                        'Status'        => (string)$r->status,
                        'WithdrawMode'  => (string)$r->withdraw_mode,
                    ];
                }
            }

            // Batched award decoration (replaces 4 correlated subqueries per row)
            if (!empty($std_mids)) {
                $awards_map = $this->fetchAwardsForMundanes(array_keys($std_mids));
                foreach ($standings as &$s) {
                    $mid = (int)$s['MundaneId'];
                    if ($mid > 0 && isset($awards_map[$mid])) {
                        $s['WarriorCount']  = $awards_map[$mid]['warrior_count'];
                        $s['WarriorRank']   = $awards_map[$mid]['warrior_rank'];
                        $s['IsWarlord']     = $awards_map[$mid]['is_warlord'];
                        $s['IsKnightSword'] = $awards_map[$mid]['is_knight_sword'];
                    }
                }
                unset($s);
            }
        }

        // Assign competition ranking: tied participants share a rank, next rank skips
        // Prefer the already-loaded $this->Bracket->method when it matches the requested
        // bracket_id (mirrors getRoundRobinTopTied) — falls back to a query otherwise.
        // Look up the bracket method by id. $this->Bracket may have no active record
        // in this call path (e.g. standings for a tournament with no participants),
        // and reading its fields would throw "no active record set".
        // Reuse the bracket method already loaded at the top of GetStandings
        // ($bracketMethodGs) instead of re-querying the same bracket row.
        $bracketMethod = $bracketMethodGs;

        if ($bracketMethod === 'ironman') {
            // Wins and streaks are denormalized onto ork_participant (maintained incrementally
            // by RecordIronmanWin) and are GLOBAL across rings. Defensively rebuild them from
            // ork_match here so standings self-heal from any drift left by the incremental
            // maintenance (whose transaction is a no-op on MyISAM). Only drifted rows are written.
            $imStats = $this->RecomputeIronmanStats($bracket_id);
            foreach ($standings as &$s) {
                $pid = (int)$s['ParticipantId'];
                $st  = $imStats[$pid] ?? ['wins' => (int)$s['ImWins'], 'current' => (int)$s['ImCurStreak'], 'max' => (int)$s['ImMaxStreak']];
                $s['Wins']          = $st['wins'];
                $s['Losses']        = 0; // losses are not tracked in an ironman (owner)
                $s['Ties']          = 0;
                $s['Byes']          = 0; // a fight recorded without its loser is not a bye
                $s['Points']        = $st['wins'] * 3;
                $s['MaxStreak']     = $st['max'];
                $s['CurrentStreak'] = $st['current'];
            }
            unset($s);
            // Re-sort and re-rank by the ironman rule (owner): total Wins, then best streak
            // (MaxStreak). Fighters level on both share the place.
            usort($standings, function ($a, $b) {
                if ($b['Wins'] !== $a['Wins']) {
                    return $b['Wins'] - $a['Wins'];
                }
                return ($b['MaxStreak'] ?? 0) - ($a['MaxStreak'] ?? 0);
            });
            $rank = 1;
            $count = count($standings);
            for ($i = 0; $i < $count;) {
                $j = $i;
                while ($j < $count
                    && $standings[$j]['Wins'] === $standings[$i]['Wins']
                    && ($standings[$j]['MaxStreak'] ?? 0) === ($standings[$i]['MaxStreak'] ?? 0)) {
                    $j++;
                }
                for ($k = $i; $k < $j; $k++) {
                    $standings[$k]['Rank'] = $rank;
                }
                $rank += ($j - $i);
                $i = $j;
            }
        } elseif ($bracketMethod === 'single' || $bracketMethod === 'double') {
            // Elimination placement is derived from BRACKET DEPTH (how far each competitor
            // advanced before being eliminated), not a raw win-count proxy: champion (never
            // eliminated) = 1st, the final's loser = 2nd, semifinal losers tie for 3rd, etc.
            // Byes count as advancement (they record a win, never an elimination). Win count
            // survives only as a display/secondary tiebreak inside a shared depth.
            $this->assignEliminationRanks($standings, $bracket_id, $bracketMethod);
        } elseif ($bracketMethod === 'round-robin' || $bracketMethod === 'swiss') {
            // Main record without tiebreaker matches, Swiss tiebreaks, shared ranks.
            $this->rankNonElim($standings, $bracketMethod, $this->recordTable($bracket_id));
        } else {
            // Order by points then fewest losses so the competition-ranking loop
            // below (which groups consecutive equal Points+Losses) sees the array
            // in the order it assumes. The SQL ORDER BY (wins DESC) diverges from
            // points order when ties exist, so re-sort here.
            usort($standings, function ($a, $b) {
                if ($b['Points'] !== $a['Points']) {
                    return $b['Points'] - $a['Points'];
                }
                return $a['Losses'] - $b['Losses'];
            });
            $rank = 1;
            $count = count($standings);
            for ($i = 0; $i < $count;) {
                $j = $i;
                while ($j < $count && $standings[$j]['Points'] === $standings[$i]['Points'] && $standings[$j]['Losses'] === $standings[$i]['Losses']) {
                    $j++;
                }
                for ($k = $i; $k < $j; $k++) {
                    $standings[$k]['Rank'] = $rank;
                }
                $rank += ($j - $i);
                $i = $j;
            }
        }

        // Who is placed. Withdrawal keeps the place earned (elimination: by how far they got,
        // their walkovers counting as losses; round-robin forfeit / Swiss / ironman: by the
        // record they hold). Unplaced, listed last with Placed=false: disqualified fighters,
        // round-robin annulled withdrawals, and in a drawn format (single, double, Swiss,
        // round-robin) anyone who is in no match at all (left out of the draw as a no-show).
        // Relative order inside each group is kept; ranks are renumbered so ties still share.
        $drawn = in_array($bracketMethod, ['single', 'double', 'swiss', 'round-robin'], true) ? $this->drawnParticipants($bracket_id) : [];
        $tiers = [[], []];
        foreach ($standings as $s) {
            $unplaced = self::isUnplacedRow($s, $drawn, $bracketMethod);
            $s['Placed'] = !$unplaced;
            $tiers[$unplaced ? 1 : 0][] = $s;
        }
        $standings = [];
        $pos = 0;
        foreach ($tiers as $group) {
            $prevOrig = null;
            $rank = 0;
            foreach ($group as $s) {
                $pos++;
                $orig = $s['Rank'] ?? null;
                if ($rank === 0 || $orig === null || $orig !== $prevOrig) {
                    $rank = $pos;
                }
                $prevOrig = $orig;
                $s['Rank'] = $rank;
                $s['Provisional'] = $provisional;
                $standings[] = $s;
            }
        }
        return Success($standings);
    }

    /**
     * assignEliminationRanks(&$standings, $bracket_id, $method)
     * Sorts and ranks single/double-elimination standings by bracket depth: the round in
     * which each competitor was finally eliminated. Deeper = better place; equal depth =
     * tied place (both semifinal losers share 3rd). Never-eliminated competitors (the
     * champion, or everyone still alive mid-bracket) rank first. For double-elim only a
     * losers-bracket or grand-final loss eliminates a competitor (a winners-bracket loss
     * just drops them to the losers bracket). A resolved 3rd place match between the two
     * semifinal losers splits them: its winner takes 3rd, its loser 4th — depths are scaled
     * ×2 so the winner can sit half a round above the shared semifinal depth without
     * colliding with the finals loser.
     * Withdrawal keeps the place earned: a walkover loss counts like any loss, and a fighter
     * whose last match was voided (two withdrawn fighters met, or a withdrawn fighter's bye)
     * is placed as a loser of that round. Mutates $standings, assigning each a 'Rank'.
     */
    private function assignEliminationRanks(array &$standings, $bracket_id, $method)
    {
        if (empty($standings)) {
            return;
        }
        $bracket_id = (int)$bracket_id;

        // Load resolved, non-voided matches; track the deepest losers-bracket round so the
        // grand final scores just below it (its loser is the runner-up).
        $rows = [];
        $voids = [];
        $maxLbRound = 0;
        $maxGfRound = 0;
        $maxWrRound = 0;
        $mr = $this->q("SELECT participant_1_id, participant_2_id, round, bracket_side, result, voided
			FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND ((result IS NOT NULL AND result != '' AND voided = 0) OR voided = 1 OR bracket_side IN ('winners','losers'))");
        if ($mr) {
            while ($mr->next()) {
                $side = (string)$mr->bracket_side;
                $rnd  = (int)$mr->round;
                if ($side === 'winners') {
                    $maxWrRound = max($maxWrRound, $rnd);
                }
                if ($method === 'double' && $side === 'losers') {
                    $maxLbRound = max($maxLbRound, $rnd);
                }
                if ((int)$mr->voided === 1) {
                    $voids[] = [(int)$mr->participant_1_id, (int)$mr->participant_2_id, $rnd, $side];
                    continue;
                }
                if ((string)$mr->result === '') {
                    continue;
                }
                if ($method === 'double' && $side === 'grand-final') {
                    $maxGfRound = max($maxGfRound, $rnd);
                }
                $rows[] = [(int)$mr->participant_1_id, (int)$mr->participant_2_id, $rnd, $side, (string)$mr->result];
            }
        }
        $gfDepth = ($maxLbRound + 1) * 2;

        // depth[participant_id] = round at which they were finally eliminated (deeper = further).
        $depth = [];
        $tbWinner = 0;
        $tbLoser  = 0;
        foreach ($rows as [$p1, $p2, $rnd, $side, $result]) {
            [$w, $l] = $this->resolveWinnerLoser($result, $p1, $p2);
            if ($l <= 0) {
                continue;
            } // tie or bye — no elimination
            if ($side === 'tiebreaker-3rd') {
                // The 3rd-place playoff is not an elimination — it only orders the two
                // semifinal losers (winner=3rd, loser=4th), applied after the loop.
                $tbWinner = $w;
                $tbLoser  = $l;
                continue;
            }
            if ($method === 'double') {
                if ($side === 'losers') {
                    $d = $rnd * 2;
                } elseif ($side === 'grand-final') {
                    // After a Grand-Final reset there are two grand-final rows (GF1 round 1,
                    // GF2 round 2). Only the highest-round resolved GF decides eliminations.
                    if ($rnd < $maxGfRound) {
                        continue;
                    }
                    $d = $gfDepth;
                } else {
                    continue;
                } // winners-bracket loss only drops to LB
            } else {
                $d = $rnd * 2; // single-elim: the round of the (only) loss
            }
            if (!isset($depth[$l]) || $d > $depth[$l]) {
                $depth[$l] = $d;
            }
        }

        // Void matches: a withdrawn fighter who never got a result there is placed as a loser
        // of that round (in double elimination a void winners match drops them to where the
        // losers bracket would have taken them, and they forfeit from there).
        foreach ($voids as [$p1, $p2, $rnd, $side]) {
            foreach ([$p1, $p2] as $pid) {
                if ($pid <= 0 || isset($depth[$pid])) {
                    continue;
                }
                if ($method === 'double') {
                    if ($side === 'losers') {
                        $d = $rnd * 2;
                    } elseif ($side === 'grand-final') {
                        $d = $gfDepth;
                    } else {
                        $d = (($rnd <= 1) ? 1 : ($rnd - 1) * 2) * 2;
                    }
                } else {
                    $d = $rnd * 2;
                }
                $depth[$pid] = $d;
            }
        }

        // The 3rd place match only orders the two semifinal losers; it never lifts anyone else
        // (a stale pairing after a corrected semifinal cannot outrank the final's winner).
        $semiDepth = max(0, $maxWrRound - 1) * 2;
        if ($tbWinner > 0 && $method === 'single'
            && ($depth[$tbWinner] ?? -1) === $semiDepth && ($depth[$tbLoser] ?? -1) === $semiDepth) {
            $depth[$tbWinner] = $semiDepth + 1;
        }

        $INF = PHP_INT_MAX; // never eliminated → champion / still alive
        foreach ($standings as &$s) {
            $s['_elimDepth'] = $depth[(int)$s['ParticipantId']] ?? $INF;
        }
        unset($s);

        // Deepest first; win count / fewest losses only orders WITHIN an equal depth (display).
        usort($standings, function ($a, $b) {
            if ($a['_elimDepth'] !== $b['_elimDepth']) {
                return $b['_elimDepth'] <=> $a['_elimDepth'];
            }
            if ($b['Points'] !== $a['Points']) {
                return $b['Points'] - $a['Points'];
            }
            return $a['Losses'] - $b['Losses'];
        });

        // Competition ranks group strictly by elimination depth so tied depths share a place.
        $rank = 1;
        $count = count($standings);
        for ($i = 0; $i < $count;) {
            $j = $i;
            while ($j < $count && $standings[$j]['_elimDepth'] === $standings[$i]['_elimDepth']) {
                $j++;
            }
            for ($k = $i; $k < $j; $k++) {
                $standings[$k]['Rank'] = $rank;
            }
            $rank += ($j - $i);
            $i = $j;
        }
        foreach ($standings as &$s) {
            unset($s['_elimDepth']);
        }
        unset($s);
    }

    /**
     * recordTable($bracket_id)
     * The main record of every fighter in a round-robin or Swiss bracket, read from its
     * non-void matches. Tiebreaker matches (bracket_side 'tiebreaker') never change the
     * record: they only order fighters still level after every other rule (TbPoints).
     *
     * Match points: win 3, draw 1, loss 0; a bye is a win (3), a round-robin bye (no result)
     * is not. Swiss tiebreaks (owner spec):
     *  - Buchholz: the match points of every opponent met (a rematch counts each time);
     *  - Sonneborn-Berger: match points of the opponents beaten plus half of those drawn;
     *  - a bye has no opponent, so it adds nothing to Buchholz or Sonneborn-Berger;
     *  - a walkover or forfeit is a meeting (the withdrawn opponent's points count);
     *  - FoughtWins: wins from a fought result (not a bye, walkover, forfeit or DQ).
     * Returns ['rows' => [pid => stats], 'h2h' => [a][b] => match points a took from b,
     *          'met' => [a][b] => meetings].
     */
    private function recordTable(int $bracket_id): array
    {
        $rows = [];
        $h2h  = [];
        $met  = [];
        $blank = ['wins' => 0, 'losses' => 0, 'ties' => 0, 'byes' => 0, 'points' => 0, 'opps' => [], 'beaten' => [], 'drawn' => [], 'fw' => 0, 'tb' => 0];
        $pr = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id");
        while ($pr && $pr->next()) {
            $rows[(int)$pr->participant_id] = $blank;
        }
        $mr = $this->q("SELECT participant_1_id AS a, participant_2_id AS b, result, bracket_side, auto_resolved
				FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0");
        while ($mr && $mr->next()) {
            $a = (int)$mr->a;
            $b = (int)$mr->b;
            $res = (string)$mr->result;
            if ($a <= 0 && $b <= 0) {
                continue;
            }
            if ($a <= 0 || $b <= 0) {
                $p = $a > 0 ? $a : $b;
                if (!isset($rows[$p])) {
                    continue;
                }
                $rows[$p]['byes']++;
                $pWins = ($a > 0) ? in_array($res, self::P1_WIN_CODES, true) : in_array($res, self::P2_WIN_CODES, true);
                if ($pWins && (string)$mr->bracket_side !== 'tiebreaker') {
                    $rows[$p]['wins']++;
                    $rows[$p]['points'] += 3;
                }
                continue;
            }
            $pts = self::matchPoints($res);
            if ($pts === null || !isset($rows[$a], $rows[$b])) {
                continue;
            }
            [$pa, $pb] = $pts;
            if ((string)$mr->bracket_side === 'tiebreaker') {
                $rows[$a]['tb'] += $pa;
                $rows[$b]['tb'] += $pb;
                continue;
            }
            $fought = (int)$mr->auto_resolved === 0 && in_array($res, ['1-wins', '2-wins'], true);
            foreach ([[$a, $b, $pa], [$b, $a, $pb]] as [$x, $y, $px]) {
                $rows[$x]['points'] += $px;
                $rows[$x]['opps'][] = $y;
                $h2h[$x][$y] = ($h2h[$x][$y] ?? 0) + $px;
                $met[$x][$y] = ($met[$x][$y] ?? 0) + 1;
                if ($px === 3) {
                    $rows[$x]['wins']++;
                    $rows[$x]['beaten'][] = $y;
                    if ($fought) {
                        $rows[$x]['fw']++;
                    }
                } elseif ($px === 1) {
                    $rows[$x]['ties']++;
                    $rows[$x]['drawn'][] = $y;
                } else {
                    $rows[$x]['losses']++;
                }
            }
        }
        foreach ($rows as $pid => $r) {
            $buch = 0;
            foreach ($r['opps'] as $o) {
                $buch += $rows[$o]['points'] ?? 0;
            }
            $sb = 0.0;
            foreach ($r['beaten'] as $o) {
                $sb += $rows[$o]['points'] ?? 0;
            }
            foreach ($r['drawn'] as $o) {
                $sb += ($rows[$o]['points'] ?? 0) / 2;
            }
            $rows[$pid]['buchholz'] = $buch;
            $rows[$pid]['sb'] = $sb;
        }
        return ['rows' => $rows, 'h2h' => $h2h, 'met' => $met];
    }

    /**
     * rankNonElim(&$standings, $method, $table)
     * Sorts and competition-ranks round-robin / Swiss standings rows (each with
     * ParticipantId) using recordTable(). Overwrites Wins/Losses/Ties/Byes/Points with the
     * main record (tiebreaker matches excluded) and adds TiebreakPoints; Swiss rows also get
     * Buchholz, SonnebornBerger, HeadToHead (null unless every fighter in the tied group met
     * every other) and FoughtWins.
     *  - Round robin: Points, then fewest Losses, then tiebreaker match points.
     *  - Swiss: Points, Buchholz, Sonneborn-Berger, head-to-head among the tied (only when all
     *    of them have met), FoughtWins, then tiebreaker match points.
     * Rows still level on every key share a Rank. Optional 'Seed' orders inside a shared rank.
     */
    private function rankNonElim(array &$standings, string $method, array $table): void
    {
        $swiss = ($method === 'swiss');
        foreach ($standings as &$s) {
            $t = $table['rows'][(int)$s['ParticipantId']] ?? null;
            if ($t === null) {
                $t = ['wins' => 0, 'losses' => 0, 'ties' => 0, 'byes' => 0, 'points' => 0, 'tb' => 0, 'buchholz' => 0, 'sb' => 0.0, 'fw' => 0];
            }
            $s['Wins']   = $t['wins'];
            $s['Losses'] = $t['losses'];
            $s['Ties']   = $t['ties'];
            $s['Byes']   = $t['byes'];
            $s['Points'] = $t['points'];
            $s['TiebreakPoints'] = $t['tb'];
            if ($swiss) {
                $s['Buchholz']        = $t['buchholz'];
                $s['SonnebornBerger'] = $t['sb'];
                $s['FoughtWins']      = $t['fw'];
                $s['HeadToHead']      = null;
            }
        }
        unset($s);

        if ($swiss) {
            $outer = fn ($a, $b) => [$b['Points'], $b['Buchholz'], $b['SonnebornBerger']] <=> [$a['Points'], $a['Buchholz'], $a['SonnebornBerger']];
            usort($standings, $outer);
            // Head-to-head inside each group level on points, Buchholz and SB, only when every
            // fighter in the group has met every other one.
            $n = count($standings);
            for ($i = 0; $i < $n;) {
                $j = $i + 1;
                while ($j < $n && $outer($standings[$i], $standings[$j]) === 0) {
                    $j++;
                }
                if ($j - $i >= 2) {
                    $ids = array_map(fn ($r) => (int)$r['ParticipantId'], array_slice($standings, $i, $j - $i));
                    $allMet = true;
                    foreach ($ids as $x) {
                        foreach ($ids as $y) {
                            if ($x !== $y && empty($table['met'][$x][$y])) {
                                $allMet = false;
                                break 2;
                            }
                        }
                    }
                    if ($allMet) {
                        for ($k = $i; $k < $j; $k++) {
                            $x = (int)$standings[$k]['ParticipantId'];
                            $h = 0;
                            foreach ($ids as $y) {
                                $h += ($x !== $y) ? ($table['h2h'][$x][$y] ?? 0) : 0;
                            }
                            $standings[$k]['HeadToHead'] = $h;
                        }
                    }
                }
                $i = $j;
            }
            $key = fn ($r) => [$r['Points'], $r['Buchholz'], $r['SonnebornBerger'], (int)($r['HeadToHead'] ?? 0), $r['FoughtWins'], $r['TiebreakPoints']];
        } else {
            $key = fn ($r) => [$r['Points'], -$r['Losses'], $r['TiebreakPoints']];
        }
        usort($standings, function ($a, $b) use ($key) {
            return ($key($b) <=> $key($a))
                ?: (((int)($a['Seed'] ?? 0) <= 0) <=> ((int)($b['Seed'] ?? 0) <= 0))
                ?: ((int)($a['Seed'] ?? 0) <=> (int)($b['Seed'] ?? 0))
                ?: ((int)$a['ParticipantId'] <=> (int)$b['ParticipantId']);
        });
        $rank = 1;
        $n = count($standings);
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j < $n && $key($standings[$j]) == $key($standings[$i])) {
                $j++;
            }
            for ($k = $i; $k < $j; $k++) {
                $standings[$k]['Rank'] = $rank;
            }
            $rank += ($j - $i);
            $i = $j;
        }
    }

    /**
     * GetPlayerHistory($request)
     * A player's tournament history (sourced from the Report lib) decorated with each
     * entry's Placement. Standings are resolved ONCE per distinct bracket (batched
     * via a memo) rather than once per row — keeping this placement orchestration in the
     * lib layer instead of the thin model. Request: MundaneId.
     * Placement is final only when the bracket is complete/finalized; for any other
     * bracket it is the current live rank and 'Provisional' is true.
     * Returns Success([...rows, each with an added integer|null 'Placement' and bool 'Provisional'...]).
     */
    public function GetPlayerHistory($request)
    {
        $mundane_id = (int)($request['MundaneId'] ?? 0);
        if (!valid_id($mundane_id)) {
            return Success([]);
        }

        $report = Ork3::$Lib->report->GetPlayerTournamentHistory(['MundaneId' => $mundane_id]);
        $rows = (isset($report['Detail']) && is_array($report['Detail'])) ? $report['Detail'] : [];
        if (empty($rows)) {
            return Success([]);
        }

        // Live bracket statuses, fetched fresh in one query (the Report history rows are
        // cached for up to 30 minutes, so a status carried there could be stale).
        $bracketIds = array_unique(array_map(function ($r) {
            return (int)$r['BracketId'];
        }, $rows));
        $bracketStatus = [];
        $bs = $this->q("SELECT bracket_id, status FROM " . DB_PREFIX . "bracket WHERE bracket_id IN (" . implode(',', $bracketIds) . ")");
        if ($bs !== false) {
            while ($bs->next()) {
                $bracketStatus[(int)$bs->bracket_id] = (string)$bs->status;
            }
        }

        // Memoize standings per BracketId so each bracket's standings are computed at most
        // once, then map each history row's participant to its competition Rank.
        $bracketStandings = [];
        foreach ($rows as &$row) {
            $bid = (int)$row['BracketId'];
            if (!array_key_exists($bid, $bracketStandings)) {
                $s = $this->GetStandings(['BracketId' => $bid]);
                $bracketStandings[$bid] = (isset($s['Detail']) && is_array($s['Detail'])) ? $s['Detail'] : [];
            }
            $row['Placement'] = null;
            $row['Provisional'] = !in_array($bracketStatus[$bid] ?? '', ['complete', 'finalized'], true);
            foreach ($bracketStandings[$bid] as $st) {
                if ((int)$st['ParticipantId'] === (int)$row['ParticipantId']) {
                    // The standings' own verdict: a row they leave unplaced (disqualified,
                    // annulled, never scored, left out of the draw) has no place here either.
                    if (($st['Placed'] ?? true) !== false && (int)($st['Rank'] ?? 0) > 0) {
                        $row['Placement'] = (int)$st['Rank'];
                    }
                    break;
                }
            }
        }
        unset($row);
        return Success($rows);
    }

    /**
     * SaveStandingsPoints($request)
     * Persists the standings-points scoring array on the tournament record.
     * Request: Token, TournamentId, Points (exactly 8 place scores, 1st to 8th, each 0 or more)
     */
    public function SaveStandingsPoints($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }

        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }

        // Exactly the 8 places GetStandingsPoints reads (1st to 8th): any other list would be
        // stored and then silently replaced by the defaults.
        $points = $request['Points'] ?? null;
        if (!is_array($points) || count($points) !== 8
            || array_filter($points, fn ($v) => !is_numeric($v) || (float)$v < 0)) {
            return InvalidParameter('Standings points need exactly 8 values (1st to 8th place), each a number of 0 or more.');
        }
        $points = array_values($points);
        // Round to the nearest half point; keep whole values as ints so the stored JSON stays clean.
        $points_clean = array_map(function ($v) {
            $n = max(0, round(((float)$v) * 2) / 2);
            return ($n == (int)$n) ? (int)$n : $n;
        }, $points);

        return $this->tnTransaction($tournament_id, function () use ($tournament_id, $points_clean, $request) {
            $this->q(
                "UPDATE " . DB_PREFIX . "tournament SET standings_points = :points WHERE tournament_id = :tid",
                [':points' => json_encode($points_clean), ':tid' => $tournament_id]
            );
            $this->tnSetupEvent($tournament_id, 0, 'standings_points', ['points' => $points_clean], $request);
            return Success($points_clean);
        });
    }

    /**
     * Match points of one result for [participant 1, participant 2]: a win 3, a tie 1, a loss
     * 0; null for an empty or unknown result. The one points rule of round robin and Swiss.
     */
    private static function matchPoints(string $res): ?array
    {
        if (in_array($res, self::P1_WIN_CODES, true)) {
            return [3, 0];
        }
        if (in_array($res, self::P2_WIN_CODES, true)) {
            return [0, 3];
        }
        return $res === 'tie' ? [1, 1] : null;
    }

    /** Participant ids that appear in any match of a bracket (were drawn), as a set. */
    private function drawnParticipants(int $bracket_id): array
    {
        $drawn = [];
        $dr = $this->q("SELECT participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
        while ($dr && $dr->next()) {
            $drawn[(int)$dr->a] = true;
            $drawn[(int)$dr->b] = true;
        }
        return $drawn;
    }

    /**
     * Whether a standings row (Status, WithdrawMode, ParticipantId) gets no place: a
     * disqualified fighter, a round-robin annulled withdrawal, and in a drawn format anyone
     * in no match at all (left out of the draw); with no draw yet, anyone not active (ironman
     * excepted). $drawn: drawnParticipants() ([] for formats without a draw).
     */
    private static function isUnplacedRow(array $s, array $drawn, string $method): bool
    {
        $st = (string)($s['Status'] ?? '');
        return $st === 'disqualified'
            || ($st === 'withdrawn' && ($s['WithdrawMode'] ?? '') === 'annul')
            || ($drawn !== [] && !isset($drawn[(int)$s['ParticipantId']]))
            || ($drawn === [] && $method !== 'ironman' && $st !== '' && $st !== 'active');
    }

    /**
     * Groups (sorted participant ids, two or more) of placed fighters sharing a Rank in
     * $rows, which rankNonElim (or GetStandings) has ranked: the ties a tiebreaker can break.
     * $rank > 0: only the group at that rank. Placed is the GetStandings rule (isUnplacedRow).
     */
    private function tiedGroups(array $rows, array $drawn, string $method, int $rank = 0): array
    {
        $by = [];
        foreach ($rows as $s) {
            if (isset($s['Placed']) ? $s['Placed'] === false : self::isUnplacedRow($s, $drawn, $method)) {
                continue;
            }
            $by[(int)$s['Rank']][] = (int)$s['ParticipantId'];
        }
        $out = [];
        foreach ($by as $r => $ids) {
            if (count($ids) >= 2 && ($rank <= 0 || $r === $rank)) {
                sort($ids);
                $out[] = $ids;
            }
        }
        return $out;
    }

    /**
     * GetStandingsPoints($tournament_id)
     * Returns the persisted standings-points array (8-long) or the default
     * [5,4,3,2,1,0,0,0] when none is set / invalid. Bypasses report cache.
     */
    public function GetStandingsPoints($tournament_id)
    {
        $tournament_id = (int)$tournament_id;
        $default = [5, 4, 3, 2, 1, 0, 0, 0];
        if (!valid_id($tournament_id)) {
            return Success($default);
        }

        $r = $this->q(
            "SELECT standings_points FROM " . DB_PREFIX . "tournament WHERE tournament_id = :tid",
            [':tid' => $tournament_id]
        );
        if ($r && $r->next() && !empty($r->standings_points)) {
            $parsed = json_decode($r->standings_points, true);
            if (is_array($parsed) && count($parsed) === 8) {
                return Success($parsed);
            }
        }
        return Success($default);
    }

    /**
     * GetTournamentStandings($request)
     * Standings for every bracket that has them, with what the Standings tab needs.
     * Request: TournamentId (required); WithCounts (optional) adds the distinct-people
     * counts; Brackets, Matches, Participants and Registrants (optional: tournament-wide
     * GetBrackets/GetMatches/GetParticipants/GetRegistrants rows already loaded).
     * Detail: Standings {BracketId => GetStandings rows}, Points (standings-points table),
     * Brackets (meta), Leaderboard (see GetLeaderboard; null if unavailable) and, with
     * WithCounts, ParticipantCount (registered people) and BracketAssignedCount
     * (distinct bracket entrants; a team counts as one).
     */
    public function GetTournamentStandings($request)
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        $brackets      = $request['Brackets'] ?? null;
        if (!is_array($brackets)) {
            $br = $this->GetBrackets(['TournamentId' => $tournament_id]);
            if ($br['Status'] != 0) {
                return $br;
            }
            $brackets = $br['Detail'];
        } elseif (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        $standings = $this->standingsByBracket($tournament_id, $brackets, $request['Matches'] ?? null);
        $lb        = $this->GetLeaderboard([
            'TournamentId' => $tournament_id,
            'Brackets'     => $brackets,
            'Standings'    => $standings,
        ]);
        $detail = [
            'Standings'   => $standings,
            'Points'      => $this->GetStandingsPoints($tournament_id)['Detail'],
            'Brackets'    => array_map(fn ($b) => [
                'BracketId' => (int)$b['BracketId'],
                'Style'     => $b['Style'] ?? '',
                'Method'    => $b['Method'] ?? '',
                'StyleNote' => $b['StyleNote'] ?? '',
                'Status'    => $b['Status'] ?? '',
            ], array_values($brackets)),
            'Leaderboard' => ($lb['Status'] == 0) ? $lb['Detail'] : null,
        ];

        if (!empty($request['WithCounts'])) {
            $participants = $request['Participants']
                ?? ($this->GetParticipants(['TournamentId' => $tournament_id])['Detail'] ?? []);
            $registrants = $request['Registrants']
                ?? ($this->GetRegistrants(['TournamentId' => $tournament_id])['Detail'] ?? []);
            // One person per player id, falling back to the alias for name-only entries.
            $personKey = fn (array $p) => ((int)($p['MundaneId'] ?? 0) > 0)
                ? 'mid:' . (int)$p['MundaneId']
                : 'alias:' . strtolower(trim($p['Alias'] ?? ''));
            $teamBracket = [];
            foreach ($brackets as $b) {
                $teamBracket[(int)$b['BracketId']] = (($b['Participants'] ?? 'individual') === 'team');
            }
            $assigned = [];
            foreach ($participants as $p) {
                $isTeam = $teamBracket[(int)$p['BracketId']] ?? null;
                if ($isTeam !== null) {
                    $assigned[$isTeam ? 'pid:' . (int)$p['ParticipantId'] : $personKey($p)] = true;
                }
            }
            $detail['ParticipantCount']     = count(array_unique(array_map($personKey, $registrants)));
            $detail['BracketAssignedCount'] = count($assigned);
        }

        return Success($detail);
    }

    /**
     * [BracketId => GetStandings rows] for the brackets that have standings: those with
     * matches, plus points brackets once underway (their scores live in point_score, so
     * they never have matches). $matches: tournament-wide GetMatches rows, or null to load.
     */
    private function standingsByBracket(int $tournament_id, array $brackets, ?array $matches = null): array
    {
        $matches ??= $this->GetMatches(['TournamentId' => $tournament_id])['Detail'] ?? [];
        $hasMatches = [];
        foreach ($matches as $m) {
            $hasMatches[(int)$m['BracketId']] = true;
        }
        $standings = [];
        foreach ($brackets as $b) {
            $bid          = (int)$b['BracketId'];
            $isLivePoints = ($b['Method'] ?? '') === 'points'
                && in_array($b['Status'] ?? '', ['active', 'complete', 'finalized'], true);
            if (!$isLivePoints && empty($hasMatches[$bid])) {
                continue;
            }
            $sr = $this->GetStandings(['BracketId' => $bid]);
            if ($sr['Status'] == 0) {
                $standings[$bid] = $sr['Detail'] ?? [];
            }
        }
        return $standings;
    }

    /**
     * GetLeaderboard($request)
     * Tournament-wide leaderboard from the standings-points table. Only complete or
     * finalized brackets earn points; unplaced rows earn none; individuals and teams
     * rank separately; tied points share a competition rank.
     * Request: TournamentId (required); Brackets and Standings (optional: GetBrackets
     * rows and [BracketId => GetStandings rows] the caller has already loaded).
     * Detail: Individuals, Teams, and Provisional {Entries, LiveBrackets, HasResults} — the
     * individual ranking if the running non-elimination brackets ended now. HasResults is
     * false until one of those brackets has a recorded result (everyone is still level).
     */
    public function GetLeaderboard($request)
    {
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($tournament_id)) {
            return InvalidParameter('TournamentId required');
        }
        $brackets = $request['Brackets'] ?? null;
        if (!is_array($brackets)) {
            $br = $this->GetBrackets(['TournamentId' => $tournament_id]);
            if ($br['Status'] != 0) {
                return $br;
            }
            $brackets = $br['Detail'];
        }
        $byId = [];
        foreach ($brackets as $b) {
            $byId[(int)$b['BracketId']] = $b;
        }
        $standings = $request['Standings'] ?? null;
        if (!is_array($standings)) {
            $standings = $this->standingsByBracket($tournament_id, $byId);
        }
        ksort($standings);

        $settled = [];
        $live    = [];
        foreach ($standings as $bid => $rows) {
            $b = $byId[(int)$bid] ?? [];
            if (in_array($b['Status'] ?? '', ['complete', 'finalized'], true)) {
                $settled[] = $bid;
            } elseif (!empty($rows)
                && !in_array($b['Method'] ?? '', ['single', 'double'], true)
                && ($b['Participants'] ?? '') !== 'team') {
                // Elimination brackets have no places until their final is decided.
                $live[] = $bid;
            }
        }

        $hasResults = false;
        foreach ($live as $bid) {
            foreach ($standings[$bid] as $row) {
                // Points rows are Placed once scored; other formats once a match was fought.
                $hasResults = $hasResults || ((($byId[(int)$bid]['Method'] ?? '') === 'points')
                    ? !empty($row['Placed'])
                    : ((int)($row['Wins'] ?? 0) + (int)($row['Losses'] ?? 0) + (int)($row['Ties'] ?? 0)) > 0);
            }
        }

        $points = $this->GetStandingsPoints($tournament_id)['Detail'];
        $rank = fn (array $bids, bool $teams) => $this->rankLeaderboard($bids, $standings, $byId, $points, $teams);

        return Success([
            'Individuals' => $rank($settled, false),
            'Teams'       => $rank($settled, true),
            'Provisional' => [
                'Entries'      => $live ? $rank(array_merge($settled, $live), false) : [],
                'LiveBrackets' => count($live),
                'HasResults'   => $hasResults,
            ],
        ]);
    }

    /** Sums place points over $bids into one ranked row per real identity. */
    private function rankLeaderboard(array $bids, array $standings, array $brackets, array $points, bool $teams): array
    {
        sort($bids);
        $entries = [];
        foreach ($bids as $bid) {
            if ((($brackets[(int)$bid]['Participants'] ?? '') === 'team') !== $teams) {
                continue;
            }
            foreach ((array)$standings[$bid] as $row) {
                if (!empty($row['IsTeam']) !== $teams) {
                    continue;
                }
                // Unplaced rows (disqualified, annulled, never scored) earn no place points.
                $place = (int)($row['Rank'] ?? 0);
                $placed = ($row['Placed'] ?? true) !== false && $place > 0;
                $pts = $placed ? (float)($points[$place - 1] ?? 0) : 0.0;
                $mid = $teams ? 0 : (int)($row['MundaneId'] ?? 0);
                // One row per identity: a player by player id; a team by its roster (two
                // teams sharing a name stay apart); a name-only entrant by player number.
                if ($mid > 0) {
                    $key = 'mid:' . $mid;
                } elseif ($teams) {
                    $roster = array_filter(array_map(fn ($m) => (int)($m['MundaneId'] ?? 0), $row['Members'] ?? []));
                    sort($roster);
                    $key = $roster ? 'roster:' . implode(',', $roster) : 'team:' . $bid . ':' . ($row['ParticipantId'] ?? 0);
                } else {
                    $pnum = (int)($row['ParticipantNumber'] ?? 0);
                    $key = $pnum ? 'pnum:' . $pnum : 'alias:' . mb_strtolower(trim((string)($row['Alias'] ?? '')));
                }
                if (!isset($entries[$key])) {
                    $entries[$key] = [
                        'Alias'        => (string)($row['Alias'] ?? ''),
                        'MundaneId'    => $mid,
                        'Persona'      => (string)($row['Persona'] ?? ''),
                        'ParkName'     => (string)($row['ParkName'] ?? ''),
                        'Points'       => 0.0,
                        'BracketCount' => 0,
                        'Members'      => $teams ? ($row['Members'] ?? []) : [],
                    ];
                }
                $entries[$key]['Points'] += $pts;
                $entries[$key]['BracketCount']++;
            }
        }
        $list = array_values($entries);
        usort($list, fn ($a, $b) => ($b['Points'] <=> $a['Points']) ?: strcasecmp($a['Alias'], $b['Alias']));
        $rank = 1;
        foreach ($list as $i => &$e) {
            if ($i > 0 && $list[$i - 1]['Points'] !== $e['Points']) {
                $rank = $i + 1;
            }
            $e['Rank'] = $rank;
        }
        unset($e);
        return $list;
    }
}
