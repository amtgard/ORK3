<?php

/** Part of Tournament (class.Tournament.php). Points brackets: scores, rounds and their table. */
trait TournamentPoints
{
    /**
     * Validate Points-bracket config. Returns null on success, an error string on failure.
     * @param array $r Request payload (PointRounds, PointMode, PointScale).
     * @param bool $allowScaleAndMode If false, callers (mid-run edits with scoring already
     *                                started) skip mode/scale validation since those fields
     *                                are locked.
     */
    private function validate_points_config($r, $allowScaleAndMode = true)
    {
        $rounds = (int)($r['PointRounds'] ?? 0);
        if ($rounds < 1 || $rounds > self::POINTS_MAX_ROUNDS) {
            return 'PointRounds must be 1-' . self::POINTS_MAX_ROUNDS . '.';
        }
        if ($allowScaleAndMode) {
            $mode = $r['PointMode'] ?? '';
            if ($mode !== 'fixed' && $mode !== 'open') {
                return 'PointMode must be fixed or open.';
            }
            if ($mode === 'fixed') {
                $raw = trim((string)($r['PointScale'] ?? ''));
                if ($raw === '') {
                    return 'PointScale CSV required for fixed mode.';
                }
                $parts = array_map('trim', explode(',', $raw));
                if (count($parts) > 16) {
                    return 'PointScale must have 1-16 values.';
                }
                $seen = [];
                foreach ($parts as $p) {
                    if (!preg_match('/^\\d+(\\.\\d{1,2})?$/', $p)) {
                        return "PointScale value \"$p\" invalid (non-neg decimal, <=2 dp).";
                    }
                    $f = (float)$p;
                    if ($f > 999.99) {
                        return "PointScale value \"$p\" out of range (0-999.99).";
                    }
                    $key = number_format($f, 2, '.', '');
                    if (isset($seen[$key])) {
                        return "PointScale has duplicate value \"$p\".";
                    }
                    $seen[$key] = true;
                }
            }
        }
        return null;
    }

    /**
     * Normalize a PointScale CSV for storage: comma-joined, trimmed, no spaces.
     */
    private function normalize_point_scale($raw)
    {
        $parts = array_map('trim', explode(',', (string)$raw));
        return implode(',', $parts);
    }

    /** A typed score as PHP reads it: decimal comma as a point, no spaces. */
    private static function cleanDecimal(string $typed): string
    {
        return str_replace([',', ' '], ['.', ''], trim($typed));
    }

    /**
     * Why a score cannot be saved now, or null. $roundRefusal is the caller's own message for
     * a round past the last one ('' = the round exists).
     */
    private function pointScoreRefusal(string $status, string $roundRefusal, int $bracket_id, int $participant_id): ?array
    {
        if ($status === 'finalized') {
            return InvalidParameter('Bracket is finalized.');
        }
        if (in_array($status, ['setup', ''], true)) {
            return InvalidParameter('Generate the bracket before scoring.');
        }
        if ($roundRefusal !== '') {
            return InvalidParameter($roundRefusal);
        }
        $r = $this->q("SELECT status FROM " . DB_PREFIX . "participant WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
        if (!$r || !$r->next()) {
            return InvalidParameter('Participant not in this bracket.');
        }
        if ((string)$r->status === 'disqualified') {
            return InvalidParameter('This fighter is disqualified, so their scores are locked. Set them back to Active to score them.');
        }
        if ((string)$r->status === 'withdrawn') {
            return InvalidParameter(self::WITHDRAWN_SCORES_LOCKED);
        }
        return null;
    }

    /**
     * Upsert a single grid cell for a Points bracket. $request['Points'] may be null to
     * clear. Returns Success({ Cell, Standings, Seq }) so the client can update Total +
     * standings ribbon in a single round trip. With 'Previous' (the value the screen showed)
     * a cell changed on another device since is refused, with both values in 'Conflict'.
     */
    public function SavePointScore($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id, true)) {
            return $refusal;
        }
        $participant_id = (int)($request['ParticipantId'] ?? 0);
        $round          = (int)($request['Round'] ?? 0);
        $rawPoints      = $request['Points'] ?? null;

        if (!valid_id($participant_id) || $round < 1) {
            return InvalidParameter('BracketId, ParticipantId, Round required.');
        }
        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found.');
        }
        if ($this->Bracket->method !== 'points') {
            return InvalidParameter('Bracket is not a Points bracket.');
        }
        $maxRound = (int)$this->Bracket->point_rounds;
        $roundRefusal = $round > $maxRound ? "Round $round exceeds configured $maxRound." : '';
        if ($refusal = $this->pointScoreRefusal((string)$this->Bracket->status, $roundRefusal, $bracket_id, $participant_id)) {
            return $refusal;
        }

        // Typed by hand: allow a decimal comma ("8,5"), spaces, ".5" and "5.".
        if ($rawPoints !== null && !is_array($rawPoints)) {
            $rawPoints = self::cleanDecimal((string)$rawPoints);
            if (str_starts_with($rawPoints, '-') || str_starts_with($rawPoints, "\u{2212}")) {
                return InvalidParameter('Scores cannot be negative. Enter 0 or more.');
            }
            if (preg_match('/^[0-9.]+$/', $rawPoints) && substr_count($rawPoints, '.') > 1) {
                return InvalidParameter('Use one decimal point and no thousands separators, like 12.5.');
            }
            // A separator alone ("." or ",") is not a score.
            if ($rawPoints !== '' && !preg_match('/\d/', $rawPoints)) {
                return InvalidParameter('Enter a number of 0 or more, like 12.5.');
            }
            if ($rawPoints !== '' && $rawPoints[0] === '.') {
                $rawPoints = '0' . $rawPoints;
            }
            if (substr($rawPoints, -1) === '.') {
                $rawPoints = substr($rawPoints, 0, -1);
            }
        }
        $pointsValue = null;
        if ($rawPoints !== null && $rawPoints !== '') {
            if (preg_match('/^\d+\.\d{3,}$/', (string)$rawPoints)) {
                return InvalidParameter('Use at most 2 decimal places, like 12.25.');
            }
            if (!preg_match('/^\d+(\.\d{1,2})?$/', (string)$rawPoints)) {
                return InvalidParameter('Enter a number of 0 or more, like 12.5.');
            }
            $f = (float)$rawPoints;
            if ($f > 999.99) {
                return InvalidParameter('Scores go up to 999.99. Enter a smaller number.');
            }

            if ($this->Bracket->point_mode === 'fixed') {
                $scaleRaw = (string)$this->Bracket->point_scale;
                $scale = array_map('trim', explode(',', $scaleRaw));
                $allowedKeys = array_map(fn ($v) => number_format((float)$v, 2, '.', ''), $scale);
                $thisKey = number_format($f, 2, '.', '');
                if (!in_array($thisKey, $allowedKeys, true)) {
                    return InvalidParameter("Points value not in the bracket's fixed scale.");
                }
            }
            $pointsValue = number_format($f, 2, '.', '');
        }

        // Resolve the actor from the auth token — the lib layer has no session accessor.
        $scoredBy = $this->actorId($request);
        $scoredByClause = $scoredBy > 0 ? $scoredBy : 'NULL';
        $pointsClause = ($pointsValue === null) ? 'NULL' : "'$pointsValue'";

        // The value the scorer's screen showed in this cell before they typed (optional; ''
        // = empty). If another device changed the cell since, the save is refused with both
        // values so the scorer can choose; saving the value already stored is never refused.
        $previous = null;
        if (array_key_exists('Previous', $request) && $request['Previous'] !== null && !is_array($request['Previous'])) {
            $pv = self::cleanDecimal((string)$request['Previous']);
            $previous = ($pv === '' || !is_numeric($pv)) ? '' : number_format((float)$pv, 2, '.', '');
        }

        // Wrap the score write + its change-log emit in one transaction: tnEmitEvent's
        // increment-then-read of the seq cursor must be atomic with the mutation, or two
        // concurrent scorers can read the same seq (see PostMatchResult/RecordIronmanWin).
        $seq = 0;
        $txOut = $this->tnTransaction((int)$tournament_id, function () use ($tournament_id, $bracket_id, $participant_id, $round, $pointsClause, $pointsValue, $scoredByClause, $previous, $request, &$seq) {
            // Re-checked under the tournament lock: a finalize, a removed round or a
            // disqualification may have landed meanwhile (a score saved into a round that is
            // gone would be reported saved, then hidden from every total).
            $now = $this->q("SELECT status, point_rounds FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$now || !$now->next()) {
                return InvalidParameter('Bracket not found.');
            }
            $roundRefusal = $round > (int)$now->point_rounds
                ? 'Round ' . $round . ' was just removed on another device, so this score was not saved.' : '';
            if ($refusal = $this->pointScoreRefusal((string)$now->status, $roundRefusal, $bracket_id, $participant_id)) {
                return $refusal;
            }
            if ($previous !== null) {
                $cur = $this->q("SELECT ps.points, ps.scored_by FROM " . DB_PREFIX . "point_score ps
						WHERE ps.bracket_id = $bracket_id AND ps.participant_id = $participant_id AND ps.round = $round");
                $stored = '';
                $by = 0;
                if ($cur && $cur->next() && $cur->points !== null && (string)$cur->points !== '') {
                    $stored = number_format((float)$cur->points, 2, '.', '');
                    $by = (int)$cur->scored_by;
                }
                $mine = $pointsValue ?? '';
                if ($stored !== $previous && $stored !== $mine) {
                    $who = $by > 0 ? $this->tnActorName($by) : '';
                    $r = InvalidParameter('Another scorer changed this score to ' . ($stored === '' ? 'empty' : $stored)
                        . ($who !== '' ? ' (' . $who . ')' : '') . ' while you were typing ' . ($mine === '' ? 'a blank' : $mine)
                        . '. Keep theirs, or save yours again.');
                    $r['Conflict'] = ['Current' => $stored === '' ? null : $stored, 'Yours' => $pointsValue, 'ScoredBy' => $who];
                    return $r;
                }
            }
            $sql = "INSERT INTO " . DB_PREFIX . "point_score
					(bracket_id, participant_id, round, points, scored_at, scored_by)
					VALUES ($bracket_id, $participant_id, $round, $pointsClause, NOW(), $scoredByClause)
					ON DUPLICATE KEY UPDATE
					points = $pointsClause,
					scored_at = NOW(),
					scored_by = $scoredByClause";
            $this->q($sql);

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'point_score', [
                'participant_id' => $participant_id,
                'round'          => $round,
                'points'         => $pointsValue,
            ], $request);
            return Success(true);
        });
        if ((int)($txOut['Status'] ?? 1) !== 0) {
            return $txOut;
        }

        $standings = $this->GetPointStandings(['BracketId' => $bracket_id]);
        $detail = [
            'Cell' => [
                'ParticipantId' => $participant_id,
                'Round'         => $round,
                'Points'        => $pointsValue,
            ],
            'Standings' => $standings['Detail'] ?? [],
            'Seq'       => $seq,
        ];
        return Success($detail);
    }

    /**
     * Append a new round (increments point_rounds by 1). Capped at POINTS_MAX_ROUNDS.
     */
    public function AddPointsRound($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id, true)) {
            return $refusal;
        }
        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found.');
        }
        if ($this->Bracket->method !== 'points') {
            return InvalidParameter('Not a Points bracket.');
        }
        if ($this->Bracket->status === 'finalized') {
            return InvalidParameter('Bracket is finalized.');
        }

        if ((int)$this->Bracket->point_rounds >= self::POINTS_MAX_ROUNDS) {
            return InvalidParameter('Max ' . self::POINTS_MAX_ROUNDS . ' rounds.');
        }

        // Wrap the increment + emit in one transaction (tnEmitEvent needs the caller to
        // hold a tx). Increment atomically in SQL with the cap in the WHERE so concurrent
        // callers can't both read the same value, lose an increment, or blow past the cap.
        return $this->tnTransaction((int)$tournament_id, function () use ($request, $tournament_id, $bracket_id) {
            // Re-checked under the tournament lock: a finalize may have landed meanwhile.
            if ($this->bracketStatusNow($bracket_id) === 'finalized') {
                return InvalidParameter('Bracket is finalized.');
            }
            $this->q("UPDATE " . DB_PREFIX . "bracket SET point_rounds = point_rounds + 1 WHERE bracket_id = $bracket_id AND point_rounds < " . self::POINTS_MAX_ROUNDS);
            $rr = $this->q("SELECT point_rounds FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            $new = ($rr && $rr->next()) ? (int)$rr->point_rounds : 0;

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'points_round', [
                'point_rounds' => $new,
            ], $request);
            return Success(['PointRounds' => $new, 'Seq' => $seq]);
        });
    }

    /**
     * RemovePointsRound($request)
     * Takes the last round off a Points bracket (an "Add round" pressed by mistake). Only an
     * empty round can go, and a bracket keeps at least one round; a finalized bracket is
     * reopened first. Emits 'points_round'.
     * Request: Token, TournamentId, BracketId, [ActionId]. Returns Success(['PointRounds','Seq']).
     */
    public function RemovePointsRound($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id, true)) {
            return $refusal;
        }
        return $this->tnTransaction($tournament_id, function () use ($request, $tournament_id, $bracket_id) {
            $b = $this->q("SELECT method, status, point_rounds FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next() || (string)$b->method !== 'points') {
                return InvalidParameter('Not a Points bracket.');
            }
            if (in_array((string)$b->status, ['complete', 'finalized'], true)) {
                return InvalidParameter('This bracket is finalized. Reopen it to change its rounds.');
            }
            $cur = (int)$b->point_rounds;
            if ($cur <= 1) {
                return InvalidParameter('A Points bracket needs at least one round.');
            }
            $sc = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "point_score WHERE bracket_id = $bracket_id AND round = $cur AND points IS NOT NULL");
            if ($sc && $sc->next() && (int)$sc->n > 0) {
                return InvalidParameter('Round ' . $cur . ' has scores, so it cannot be removed. Clear its scores first.');
            }
            $this->q("DELETE FROM " . DB_PREFIX . "point_score WHERE bracket_id = $bracket_id AND round >= $cur AND points IS NULL");
            $this->q("UPDATE " . DB_PREFIX . "bracket SET point_rounds = " . ($cur - 1) . " WHERE bracket_id = $bracket_id");
            $new = $cur - 1;
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'points_round', [
                'point_rounds' => $new,
            ], $request);
            return Success(['PointRounds' => $new, 'Seq' => $seq]);
        });
    }

    /**
     * Standings for a Points bracket. Returns rows ordered by total DESC, alias ASC
     * (alias is for stable display only - not a placement tiebreaker; ties share a place).
     *
     * Detail row shape: {
     *   ParticipantId, Alias, ParticipantNumber, Status,
     *   RoundScores: [string|null, ...],
     *   Total: string (formatted "0.00"),
     *   Place: int|null (null = unplaced: disqualified, or never scored),
     *   Placed: bool, Scored: bool (at least one score entered),
     *   Tied: bool,
     *   Members: [...] (team brackets only)
     * }
     */
    public function GetPointStandings($request)
    {
        $bracket_id = (int)($request['BracketId'] ?? 0);
        if (!valid_id($bracket_id)) {
            return InvalidParameter('BracketId required.');
        }

        $this->Bracket->clear();
        $this->Bracket->bracket_id = $bracket_id;
        if (!$this->Bracket->find()) {
            return InvalidParameter('Bracket not found.');
        }
        $rounds = max(0, (int)$this->Bracket->point_rounds);

        $participants = [];
        $pr = $this->q("SELECT participant_id, alias, participant_number, status, seed
			FROM " . DB_PREFIX . "participant
			WHERE bracket_id = $bracket_id
			ORDER BY seed ASC, participant_id ASC");
        if ($pr) {
            while ($pr->next()) {
                $participants[(int)$pr->participant_id] = [
                    'ParticipantId'     => (int)$pr->participant_id,
                    'Alias'             => (string)$pr->alias,
                    'ParticipantNumber' => (int)$pr->participant_number,
                    'Status'            => (string)$pr->status,
                    'RoundScores'       => array_fill(0, $rounds, null),
                    'Total'             => 0.0,
                ];
            }
        }

        // Defensive dedupe: GROUP BY (participant_id, round) so a duplicate cell (should the
        // UNIQUE(bracket_id, participant_id, round) constraint be missing) can't double-count
        // into Total. MAX(points) prefers a scored value over a NULL placeholder.
        $sr = $this->q("SELECT participant_id, round, MAX(points) AS points
			FROM " . DB_PREFIX . "point_score
			WHERE bracket_id = $bracket_id
			GROUP BY participant_id, round");
        if ($sr) {
            while ($sr->next()) {
                $pid = (int)$sr->participant_id;
                $rnd = (int)$sr->round;
                if (!isset($participants[$pid]) || $rnd < 1 || $rnd > $rounds) {
                    continue;
                }
                $val = ($sr->points === null) ? null : (float)$sr->points;
                $participants[$pid]['RoundScores'][$rnd - 1] = ($val === null) ? null : number_format($val, 2, '.', '');
                if ($val !== null) {
                    $participants[$pid]['Total'] += $val;
                }
            }
        }

        // Placed: active and withdrawn fighters (a withdrawal keeps the score earned) with at
        // least one score entered. Unplaced (Place null, listed last): disqualified fighters
        // and anyone never scored.
        $active   = [];
        $inactive = [];
        $roster   = ((string)$this->Bracket->participants === 'team') ? $this->teamRoster($bracket_id) : null;
        foreach ($participants as $row) {
            $row['Scored'] = count(array_filter($row['RoundScores'], fn ($v) => $v !== null)) > 0;
            $row['Total'] = number_format($row['Total'], 2, '.', '');
            if ($roster !== null) {
                $row['Members'] = $roster[$row['ParticipantId']] ?? [];
            }
            $placed = in_array($row['Status'], ['active', '', 'withdrawn'], true) && $row['Scored'];
            $row['Placed'] = $placed;
            if ($placed) {
                $active[] = $row;
            } else {
                $inactive[] = $row;
            }
        }
        $byTotal = function ($a, $b) {
            $cmp = ((float)$b['Total']) <=> ((float)$a['Total']);
            return $cmp !== 0 ? $cmp : strcasecmp($a['Alias'], $b['Alias']);
        };
        usort($active, $byTotal);
        usort($inactive, $byTotal);

        $lastTotal = null;
        $lastPlace = 0;
        foreach ($active as $i => &$row) {
            $pos = $i + 1;
            if ($lastTotal !== null && (float)$row['Total'] === (float)$lastTotal) {
                $row['Place'] = $lastPlace;
                $row['Tied']  = true;
                $active[$i - 1]['Tied'] = true;
            } else {
                $row['Place'] = $pos;
                $row['Tied']  = false;
                $lastPlace = $pos;
            }
            $lastTotal = $row['Total'];
        }
        unset($row);

        foreach ($inactive as &$row) {
            $row['Place'] = null;
            $row['Tied'] = false;
        }
        unset($row);

        return Success(array_values(array_merge($active, $inactive)));
    }
}
