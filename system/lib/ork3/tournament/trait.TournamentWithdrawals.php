<?php

/** Part of Tournament (class.Tournament.php). A fighter withdraws, is disqualified or comes back, and what that does to a running bracket. */
trait TournamentWithdrawals
{
    /**
     * UpdateRegistrationStatus($request)
     * The roster's Withdraw / Reactivate. Sets the registration row, then applies the same
     * bracket logic as the bracket status menu (applyParticipantStatus) to every bracket the
     * person is in, in one transaction:
     *  - setup brackets: status only (Generate leaves them out);
     *  - running brackets: walkovers / forfeit (round-robin uses Mode, default 'forfeit');
     *  - complete/finalized brackets are left unchanged (their places stand);
     *  - Reactivate never lifts a bracket disqualification.
     * Request: Token, TournamentId, ParticipantNumber, Status (active|withdrawn), [Mode], [ActionId]
     * Returns Success(['ParticipantNumber','Status','Seq','Brackets' => [{BracketId, Outcome:
     *   'changed'|'unchanged'|'finished'|'disqualified'}]]).
     */
    public function UpdateRegistrationStatus($request)
    {
        if (!$this->check_auth($request)) {
            return NoAuthorization();
        }
        $tid    = (int)($request['TournamentId'] ?? 0);
        $num    = (int)($request['ParticipantNumber'] ?? 0);
        $status = $request['Status'] ?? '';
        if (!valid_id($tid) || $num <= 0) {
            return InvalidParameter('TournamentId and ParticipantNumber required');
        }
        if (!in_array($status, ['active', 'withdrawn'], true)) {
            return InvalidParameter('Invalid status');
        }
        // Legend status: withdrawing is always allowed; reactivating is new participation.
        if ($status === 'active') {
            $legendRefusal = $this->refuseLegendRows(
                "SELECT participant_id FROM " . DB_PREFIX . "participant WHERE tournament_id = $tid AND participant_number = $num"
            );
            if ($legendRefusal !== null) {
                return $legendRefusal;
            }
        }
        $mode = trim($request['Mode'] ?? '');
        if (!in_array($mode, ['forfeit', 'annul'], true)) {
            $mode = 'forfeit';
        }

        return $this->tnTransaction($tid, function () use ($tid, $num, $status, $mode, $request) {
            $this->q(
                "UPDATE " . DB_PREFIX . "participant SET status = :s WHERE tournament_id = :t AND participant_number = :n AND bracket_id IS NULL",
                [':s' => $status, ':t' => $tid, ':n' => $num]
            );
            $rows = $this->q("SELECT p.participant_id, p.bracket_id, p.status, b.status AS bstatus
				FROM " . DB_PREFIX . "participant p JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = p.bracket_id
				WHERE p.tournament_id = $tid AND p.participant_number = $num
				ORDER BY p.bracket_id");
            $entries = [];
            while ($rows && $rows->next()) {
                $entries[] = [(int)$rows->participant_id, (int)$rows->bracket_id, (string)$rows->status, (string)$rows->bstatus];
            }
            $brackets = [];
            $n = 0;
            foreach ($entries as [$pid, $bid, $pstatus, $bstatus]) {
                if (in_array($bstatus, ['complete', 'finalized'], true)) {
                    $brackets[] = ['BracketId' => $bid, 'Outcome' => 'finished'];
                    continue;
                }
                // A bracket disqualification is the bracket's own ruling: a roster Withdraw
                // must not turn it into a withdrawal (which keeps a place), and Reactivate
                // must not lift it. Both leave it alone.
                if ($pstatus === 'disqualified') {
                    $brackets[] = ['BracketId' => $bid, 'Outcome' => 'disqualified'];
                    continue;
                }
                // Each bracket event gets its own derived ActionId (the unique key is per tournament).
                $r = $this->applyParticipantStatus($bid, $tid, $pid, $status, $mode, $request, (string)(++$n));
                if ((int)($r['Status'] ?? 1) !== 0) {
                    return $r;
                }
                $entry = ['BracketId' => $bid, 'Outcome' => !empty($r['Detail']['Unchanged']) ? 'unchanged' : 'changed'];
                if ((string)($r['Detail']['Note'] ?? '') !== '') {
                    $entry['Note'] = (string)$r['Detail']['Note'];
                }
                $brackets[] = $entry;
            }
            $seq = $this->tnEmitEvent($tid, 0, 'registration_status', [
                'participant_number' => $num,
                'status'             => $status,
                'brackets'           => $brackets,
            ], $request);
            return Success(['ParticipantNumber' => $num, 'Status' => $status, 'Seq' => $seq, 'Brackets' => $brackets]);
        });
    }

    /**
     * resolveEliminationWalkovers($bracket_id, $tournament_id)
     * Single/double elimination: settleElimination (walkovers, void pairs, byes, completion).
     * Swiss: repeatedly finds a pending match where exactly one participant is non-active
     * (withdrawn/disqualified) and the other is active, and auto-resolves it as a forfeit win
     * for the active opponent (auto_resolved=1), running the shared advancement engine; the
     * loop re-scans after each wave so walkovers cascade into newly paired rounds.
     * Returns null on success or an error string. Runs inside the caller's transaction.
     */
    private function resolveEliminationWalkovers($bracket_id, $tournament_id)
    {
        $bm      = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = " . (int)$bracket_id);
        $method  = ($bm && $bm->next()) ? (string)$bm->method : '';
        if ($method === 'single' || $method === 'double') {
            return $this->settleElimination((int)$bracket_id, (int)$tournament_id);
        }
        $guard = 0;
        while ($guard++ < 500) {
            // Wave scan: collect EVERY currently-resolvable walkover (a pending match with
            // both participants known where exactly one is non-active) in a single pass, then
            // resolve + advance them all before rescanning.
            $r = $this->q("SELECT m.match_id, p1.status AS s1, p2.status AS s2
				FROM " . DB_PREFIX . "match m
				LEFT JOIN " . DB_PREFIX . "participant p1 ON p1.participant_id = m.participant_1_id
				LEFT JOIN " . DB_PREFIX . "participant p2 ON p2.participant_id = m.participant_2_id
				WHERE m.bracket_id = $bracket_id
				  AND (m.result IS NULL OR m.result = '')
				  AND m.voided = 0
				  AND m.participant_1_id > 0 AND m.participant_2_id > 0
				ORDER BY m.`order` ASC
				LIMIT 300");
            $targets = [];
            if ($r) {
                while ($r->next()) {
                    $s1 = (string)$r->s1;
                    $s2 = (string)$r->s2;
                    $w1 = !($s1 === 'active' || $s1 === '');
                    $w2 = !($s2 === 'active' || $s2 === '');
                    if ($w1 xor $w2) {
                        $targets[] = ['mid' => (int)$r->match_id, 'side' => $w1 ? 1 : 2];
                    }
                }
            }
            if (empty($targets)) {
                break;
            }
            foreach ($targets as $t) {
                // Opponent of the withdrawn participant wins by forfeit.
                $res = ($t['side'] === 1) ? '2-wins' : '1-wins';
                $this->q("UPDATE " . DB_PREFIX . "match SET result = '$res', auto_resolved = 1
					WHERE match_id = " . $t['mid'] . " AND (result IS NULL OR result = '')");
                $advErr = $this->applyAdvancement($bracket_id, $tournament_id, $t['mid']);
                if ($advErr !== null) {
                    return $advErr;
                }
            }
        }
        return null;
    }

    /**
     * reverseEliminationWithdrawal($bracket_id, $tournament_id, $participant_id, $request)
     * Undo for an elimination/Swiss reactivation. Only what this participant FORFEITED is
     * undone: automatic results they lost (walkovers) and void matches they were in. Byes and
     * walkovers they won stay. Matches are undone latest first, together with any automatic
     * results downstream of them; settleElimination (run by the caller) then re-applies what
     * still holds (another withdrawn fighter still forfeits). Returns null, or an error string
     * when a fought result downstream depends on a forfeited match (it must be reset first).
     * Runs in the caller's transaction.
     */
    private function reverseEliminationWithdrawal($bracket_id, $tournament_id, $participant_id, $request)
    {
        $bracket_id     = (int)$bracket_id;
        $participant_id = (int)$participant_id;
        $bm     = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        $method = ($bm && $bm->next()) ? (string)$bm->method : '';
        $isElim = ($method === 'single' || $method === 'double');
        $p1Loses = TournamentReport::sqlP2Wins();
        $p2Loses = TournamentReport::sqlP1Wins();
        $r = $this->q("SELECT match_id, voided, round + 0 AS rnd FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id
			  AND (
			        (auto_resolved = 1 AND voided = 0 AND (
			              (participant_1_id = $participant_id AND result IN ($p1Loses))
			           OR (participant_2_id = $participant_id AND result IN ($p2Loses))))
			     OR (" . ($isElim ? "1" : "0") . " = 1 AND voided = 1 AND (result IS NULL OR result = '')
			           AND (participant_1_id = $participant_id OR participant_2_id = $participant_id))
			  )
			ORDER BY `order` DESC, match_id DESC");
        $todo = [];
        if ($r) {
            while ($r->next()) {
                $todo[] = [(int)$r->match_id, (int)$r->voided === 1, (int)$r->rnd];
            }
        }
        $layout  = $isElim ? $this->elimLayout($bracket_id, $method) : null;
        $req     = ['Token' => $request['Token'] ?? '', 'TournamentId' => $tournament_id];
        $refusalFor = function (int $mid, string $why = '') use ($bracket_id, $layout, $isElim, $participant_id): string {
            return $this->reactivationRefusal($bracket_id, $layout, $isElim, $participant_id, $mid, $why);
        };
        foreach ($todo as [$mid, $isVoid, $rnd]) {
            // Swiss: a walkover can only reopen while the rounds after it are unfought (they
            // are redrawn with this fighter back in). Once a later round was fought, the
            // walkovers stand and the fighter rejoins at the next round still to be paired.
            if ($method === 'swiss' && is_string($this->swissClearLaterRounds($bracket_id, $rnd))) {
                break;
            }
            if ($isElim) {
                $err = $this->undoAutoDependents($bracket_id, (int)$tournament_id, $layout, $mid, $req);
                if ($err !== null) {
                    return $refusalFor($mid, $err);
                }
            }
            if ($isVoid) {
                $this->q("UPDATE " . DB_PREFIX . "match SET voided = 0 WHERE match_id = $mid AND (result IS NULL OR result = '')");
                continue;
            }
            // Clearing later Swiss rounds also drops automatic tiebreaker rows: nothing to undo.
            $still = $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE match_id = $mid AND result IS NOT NULL AND result != ''");
            if (!($still && $still->next())) {
                continue;
            }
            // Internal reset: the actor was authorized by the UpdateParticipantStatus caller.
            $resp = $this->resetMatchInternal($mid, (int)$tournament_id, $req);
            if (!is_array($resp) || ($resp['Status'] ?? 1) != 0) {
                return $refusalFor($mid, is_array($resp) ? (string)($resp['Detail'] ?? '') : '');
            }
        }
        return null;
    }

    /**
     * Why a fighter cannot be set back to Active yet, naming what to act on: the fought
     * matches downstream of the match they forfeited (reset those, latest first), and any
     * other withdrawn fighter whose walkover sits in the way.
     */
    private function reactivationRefusal(int $bracket_id, ?array $layout, bool $isElim, int $participant_id, int $mid, string $why): string
    {
        $who = $this->participantName($participant_id);
        $rows = $this->elimRows($bracket_id);
        $label = function (array $m): string {
            $a = $m['p1'] > 0 ? $this->participantName($m['p1']) : 'empty';
            $b = $m['p2'] > 0 ? $this->participantName($m['p2']) : 'empty';
            $where = $m['side'] === 'losers' ? 'losers round ' . $m['round'] : ($m['side'] === 'grand-final' ? ($m['round'] > 1 ? 'Grand Final rematch' : 'Grand Final') : 'round ' . $m['round']);
            return "$a v $b ($where)";
        };
        $fought = [];
        $others = [];
        $blockers = [];
        if ($isElim && $layout !== null) {
            $seen = [];
            $queue = [$mid];
            while ($queue) {
                $id = array_shift($queue);
                foreach ($this->elimDependents($rows, $layout, $id) as $d) {
                    if (isset($seen[$d])) {
                        continue;
                    }
                    $seen[$d] = true;
                    $dm = $rows[$d];
                    if ($dm['result'] !== '' && !$dm['auto'] && !$dm['voided']) {
                        $fought[$d] = $label($dm);
                        // A fought result whose fighter is out now cannot be reset until they are back.
                        foreach (['p1' => 's1', 'p2' => 's2'] as $pk => $sk) {
                            if ($dm[$pk] > 0 && $dm[$pk] !== $participant_id && !in_array($dm[$sk], ['active', ''], true)) {
                                $blockers[$dm[$pk]] = $this->participantName($dm[$pk]);
                            }
                        }
                        continue;
                    }
                    if ($dm['auto'] || $dm['voided'] || $dm['result'] !== '') {
                        foreach (['p1' => 's1', 'p2' => 's2'] as $pk => $sk) {
                            if ($dm[$pk] > 0 && $dm[$pk] !== $participant_id && !in_array($dm[$sk], ['active', ''], true)) {
                                $others[$dm[$pk]] = $this->participantName($dm[$pk]);
                            }
                        }
                        $queue[] = $d;
                    }
                }
            }
            if ($this->bracketMethodOf($bracket_id) === 'double') {
                // A fought Grand Final with any fighter of these matches must be reset first too.
                $involved = isset($rows[$mid]) ? array_filter([$rows[$mid]['p1'], $rows[$mid]['p2']]) : [];
                foreach (array_keys($fought) as $fid) {
                    $involved = array_merge($involved, array_filter([$rows[$fid]['p1'], $rows[$fid]['p2']]));
                }
                foreach ($rows as $g) {
                    if ($g['side'] === 'grand-final' && $g['id'] !== $mid && $g['result'] !== '' && !$g['auto'] && !$g['voided']
                        && array_intersect($involved, [$g['p1'], $g['p2']])) {
                        $fought[$g['id']] = $label($g);
                        foreach (['p1' => 's1', 'p2' => 's2'] as $pk => $sk) {
                            if ($g[$pk] > 0 && $g[$pk] !== $participant_id && !in_array($g[$sk], ['active', ''], true)) {
                                $blockers[$g[$pk]] = $this->participantName($g[$pk]);
                            }
                        }
                    }
                }
            }
        }
        if ($fought) {
            // Latest first: the order the resets must happen in.
            $pos = array_flip(array_keys($rows));
            uksort($fought, fn ($a, $b) => ($pos[$b] ?? 0) <=> ($pos[$a] ?? 0));
            $list = array_values($fought);
            $msg = "Cannot set $who back to Active yet: the match they forfeited fed " . (count($list) === 1 ? 'a match that has' : 'matches that have')
                . ' since been fought: ' . implode(', ', $list) . '. Reset ' . (count($list) === 1 ? 'it' : 'them, latest first') . ", then set $who back to Active.";
            if ($blockers) {
                $msg .= ' To reset ' . (count($list) === 1 ? 'it' : 'them') . ', first set ' . implode(', ', $blockers) . ' back to Active (they withdrew too).';
            } elseif ($others) {
                $msg .= ' (' . implode(', ', $others) . ' also withdrew; if a reset is refused, set them back to Active first.)';
            }
            return $msg;
        }
        if ($others) {
            return "Cannot set $who back to Active yet: " . implode(', ', $others) . ' also withdrew after them, and their automatic results depend on this one. Set '
                . implode(', ', $others) . " back to Active first (latest first), then $who.";
        }
        return "Cannot set $who back to Active yet: " . ($why !== '' ? rtrim($why, '.') . '.' : 'a later result depends on the match they forfeited. Reset the later matches first (latest first).');
    }

    /**
     * UpdateParticipantStatus($request)
     * Sets a participant's status (active/withdrawn/disqualified), validating that
     * the participant belongs to the supplied bracket.
     * Request: Token, TournamentId, BracketId, ParticipantId, Status
     */
    public function UpdateParticipantStatus($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        $participant_id = (int)($request['ParticipantId'] ?? 0);
        if (!valid_id($participant_id)) {
            return InvalidParameter('ParticipantId required');
        }

        $status  = trim($request['Status'] ?? '');
        $allowed = ['active', 'withdrawn', 'disqualified'];
        if (!in_array($status, $allowed, true)) {
            return InvalidParameter('Invalid status. Allowed: ' . implode(', ', $allowed));
        }
        // Legend status: withdrawing is always allowed; reactivating is new participation.
        if ($status === 'active' && $this->participantsWithLegend([$participant_id])) {
            return NoAuthorization(Legend::REFUSED);
        }

        // Withdrawal resolution mode (round-robin only): 'forfeit' | 'annul'.
        $mode = trim($request['Mode'] ?? '');
        if (!in_array($mode, ['forfeit', 'annul'], true)) {
            $mode = '';
        }

        return $this->tnTransaction($tournament_id, function () use ($bracket_id, $tournament_id, $participant_id, $status, $mode, $request) {
            return $this->applyParticipantStatus($bracket_id, $tournament_id, $participant_id, $status, $mode, $request);
        });
    }

    /**
     * applyParticipantStatus(...)
     * One bracket's status change, inside the caller's transaction (UpdateParticipantStatus,
     * UpdateRegistrationStatus). Rules:
     *  - same status (and same round-robin mode) again: nothing changes ('Unchanged' => true);
     *  - complete/finalized bracket: refused (TN_FINISHED_STATUS), nothing touched;
     *  - setup bracket: status only (Generate leaves non-active fighters out of the draw);
     *  - running elimination: withdrawn/disqualified forfeits what remains (walkovers, void
     *    pairs, byes); Active undoes only what this fighter forfeited, then settles again;
     *  - running Swiss: walkovers; round-robin: forfeit/annul resolution; ironman/points: status.
     * Returns Success(['ParticipantId','Status','Mode','Seq','Unchanged']) or an error.
     */
    private function applyParticipantStatus(int $bracket_id, int $tournament_id, int $participant_id, string $status, string $mode, array $request, string $part = ''): array
    {
        $pr = $this->q("SELECT status, withdraw_mode FROM " . DB_PREFIX . "participant WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
        if (!$pr || !$pr->next()) {
            return InvalidParameter('Participant not found in this bracket.');
        }
        $cur     = ((string)$pr->status === '') ? 'active' : (string)$pr->status;
        $curMode = (string)$pr->withdraw_mode;
        $br = $this->q("SELECT status, method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        if (!$br || !$br->next()) {
            return InvalidParameter('Bracket not found');
        }
        $bstatus = (string)$br->status;
        $method  = (string)$br->method;
        if ($method !== 'round-robin') {
            $mode = '';
        }

        if ($cur === $status && ($status === 'active' || $method !== 'round-robin' || $mode === '' || $mode === $curMode)) {
            return Success(['ParticipantId' => $participant_id, 'Status' => $status, 'Mode' => $curMode, 'Seq' => 0, 'Unchanged' => true]);
        }
        if (in_array($bstatus, ['complete', 'finalized'], true)) {
            return InvalidParameter(self::TN_FINISHED_STATUS);
        }

        $isElim   = in_array($method, ['single', 'double'], true);
        $running  = !in_array($bstatus, ['setup', ''], true);
        $mode_sql = ($method === 'round-robin' && $mode !== '') ? "'" . $mode . "'" : 'NULL';
        $note     = '';
        // Standings change with any status change: a joint-winners decision is open again.
        if ($running && ($method === 'round-robin' || $method === 'swiss')) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET tiebreaker_declined = 0 WHERE bracket_id = $bracket_id");
        }

        if ($status === 'active') {
            // Left out of the draw (withdrawn or disqualified when it was generated)?
            $inDraw = true;
            if ($running && in_array($method, ['single', 'double', 'swiss', 'round-robin'], true)) {
                $dr = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND (participant_1_id = $participant_id OR participant_2_id = $participant_id)");
                $inDraw = ($dr && $dr->next() && (int)$dr->n > 0);
            }
            $this->q("UPDATE " . DB_PREFIX . "participant SET status = 'active', withdraw_mode = NULL, eliminated = 0 WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
            if ($running && $method === 'round-robin') {
                if (!$inDraw) {
                    $note = $this->roundRobinAddLateFighter($bracket_id, $tournament_id, $participant_id);
                }
                $this->resolveRoundRobinWithdrawals($bracket_id, $tournament_id);
            } elseif ($running && ($isElim || $method === 'swiss')) {
                $revErr = $this->reverseEliminationWithdrawal($bracket_id, $tournament_id, $participant_id, $request);
                if ($revErr !== null) {
                    return InvalidParameter($revErr);
                }
                $wErr = $this->resolveEliminationWalkovers($bracket_id, $tournament_id);
                if ($wErr !== null) {
                    return InvalidParameter($wErr);
                }
                if ($method === 'swiss') {
                    $note = $this->swissRejoin($bracket_id, $tournament_id, $participant_id);
                } elseif (!$inDraw) {
                    $note = $this->participantName($participant_id) . ' was left out of the draw, so they have no matches in this bracket. An elimination draw cannot take a fighter late: to include them, Re-generate the draw (this erases its results).';
                }
            }
        } else {
            $this->q("UPDATE " . DB_PREFIX . "participant SET status = '" . $status . "', withdraw_mode = $mode_sql WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
            if ($running && $method === 'round-robin') {
                // Recompute match voiding/forfeits so the bracket can complete in place.
                $this->resolveRoundRobinWithdrawals($bracket_id, $tournament_id);
            } elseif ($running && ($isElim || $method === 'swiss')) {
                // The withdrawn player forfeits what remains: walkovers for their opponents,
                // void pairs when both are out, byes cascading forward.
                $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 1 WHERE participant_id = $participant_id AND bracket_id = $bracket_id");
                // Swiss: a later round nobody has fought yet is paired again without them, so
                // the order two withdrawals are entered in never changes the next round.
                if ($method === 'swiss') {
                    $note = $this->swissRepairWithout($bracket_id, $tournament_id, $participant_id);
                }
                $wErr = $this->resolveEliminationWalkovers($bracket_id, $tournament_id);
                if ($wErr !== null) {
                    return InvalidParameter($wErr);
                }
            }
            // Points / ironman: status only.
        }
        // A fought tiebreaker must still be about the tie it settled (refused otherwise, and
        // the caller's transaction rolls the whole change back); stale unfought ones go.
        if ($running && ($method === 'round-robin' || $method === 'swiss')) {
            $tbErr = $this->settleTiebreakersAfterStatusChange($bracket_id, $method);
            if ($tbErr !== null) {
                return InvalidParameter($tbErr);
            }
            if ($method === 'round-robin') {
                $this->rrSettleStatus($bracket_id);
            } else {
                $this->swissSettleStatus($bracket_id);
            }
        }

        // Ironman: the change is placed in the fight log. Out, a fighter leaves the ring they
        // hold and their current streak ends (best streak kept); back Active they join the
        // line and get no ring back (ironmanReplay).
        $imRing = ($running && $method === 'ironman') ? $this->ironmanStatusAnchor($bracket_id) : [];
        $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'participant_status', [
            'participant_id' => $participant_id,
            'status'         => $status,
            'mode'           => $mode,
            'note'           => $note,
        ] + $imRing, $request, $part);
        if ($imRing) {
            $this->RecomputeIronmanStats($bracket_id);
        }
        return Success(['ParticipantId' => $participant_id, 'Status' => $status, 'Mode' => $mode, 'Seq' => $seq, 'Unchanged' => false, 'Note' => $note]);
    }

    /**
     * A round-robin fighter set Active after the draw left them out gets their matches: in an
     * odd field they take the bye seat of every round (one match against each fighter); in an
     * even field one new round per opponent is added. An unfought pending tiebreaker is
     * dropped (the table changes). Runs in the caller's transaction. Returns the note.
     */
    private function roundRobinAddLateFighter(int $bracket_id, int $tournament_id, int $participant_id): string
    {
        $r = $this->q("SELECT match_id, round + 0 AS rnd, `order` AS ord, participant_1_id AS a, participant_2_id AS b, result, voided
				FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
        $opp = [];
        $byeRows = [];
        $maxRound = 0;
        $maxOrder = 0;
        while ($r && $r->next()) {
            $a = (int)$r->a;
            $b = (int)$r->b;
            $maxRound = max($maxRound, (int)$r->rnd);
            $maxOrder = max($maxOrder, (int)$r->ord);
            foreach ([$a, $b] as $x) {
                if ($x > 0 && $x !== $participant_id) {
                    $opp[$x] = true;
                }
            }
            if ((($a > 0) xor ($b > 0)) && (string)$r->result === '' && (int)$r->voided === 0) {
                $byeRows[(int)$r->match_id] = $a > 0 ? $a : $b;
            }
        }
        $o = $this->q("SELECT MAX(`order`) AS mo FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
        if ($o && $o->next()) {
            $maxOrder = max($maxOrder, (int)$o->mo);
        }
        $opp = array_keys($opp);
        sort($opp);
        if (!$opp) {
            return '';
        }
        $byeFighters = array_values($byeRows);
        sort($byeFighters);
        if ($byeFighters === $opp) {
            foreach ($byeRows as $mid => $holder) {
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = $holder, participant_2_id = $participant_id
						WHERE match_id = $mid AND (result IS NULL OR result = '')");
            }
            $how = 'take the bye seat in every round';
        } else {
            foreach ($opp as $k => $x) {
                $this->insert_match($bracket_id, $tournament_id, $maxRound + $k + 1, 1, $maxOrder + $k + 1, $x, $participant_id, 'winners');
            }
            $how = count($opp) === 1 ? 'get a new round ' . ($maxRound + 1) : 'get new rounds ' . ($maxRound + 1) . '-' . ($maxRound + count($opp));
        }
        $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND (result IS NULL OR result = '' OR auto_resolved = 1 OR voided = 1)");
        return $this->participantName($participant_id) . ' was left out of the draw and now joins it: they ' . $how . ', ' . count($opp) . ' match' . (count($opp) === 1 ? '' : 'es') . ' in all.';
    }

    /**
     * A reactivated Swiss fighter with nothing left to fight rejoins at the first round with
     * no fought result: unfought later pairings are redrawn with them in (once the round
     * before is finished). Returns a note saying where they rejoin, or why they cannot.
     * Runs in the caller's transaction, after the walkovers were undone.
     */
    private function swissRejoin(int $bracket_id, int $tournament_id, int $participant_id): string
    {
        $nm = $this->participantName($participant_id);
        $open = $this->q("SELECT MIN(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0
				AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0
				AND (participant_1_id = $participant_id OR participant_2_id = $participant_id)");
        $openRound = ($open && $open->next()) ? (int)$open->r : 0;
        if ($openRound > 0) {
            return "$nm is back in round $openRound.";
        }
        // The round under way (it has results, so it is not redrawn whole below) without them:
        // its unfought part (open pairings, the bye, walkovers) is paired again with them in;
        // fought results stand. When every match of it is fought they sit it out.
        $cr = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND voided = 0 AND (participant_1_id > 0 OR participant_2_id > 0)");
        $cur = ($cr && $cr->next()) ? (int)$cr->r : 0;
        if ($cur >= 2) {
            $q = $this->q("SELECT match_id, participant_1_id AS a, participant_2_id AS b, result, auto_resolved, voided
					FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 = $cur");
            $in = false;
            $foughtIds = [];
            $foughtPids = [];
            $rest = [];
            $restLive = 0; // unfought rows with a fighter in them: an open pairing, a bye, a walkover
            while ($q && $q->next()) {
                $a = (int)$q->a;
                $b = (int)$q->b;
                if ((int)$q->voided === 0 && ($a === $participant_id || $b === $participant_id)) {
                    $in = true;
                }
                if ((int)$q->voided === 0 && $a > 0 && $b > 0 && (string)$q->result !== '' && (int)$q->auto_resolved === 0) {
                    $foughtIds[] = (int)$q->match_id;
                    $foughtPids[] = $a;
                    $foughtPids[] = $b;
                } else {
                    $rest[] = (int)$q->match_id;
                    if ((int)$q->voided === 0 && ($a > 0 || $b > 0)) {
                        $restLive++;
                    }
                }
            }
            $earlier = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0
					AND round + 0 < $cur AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0");
            $earlierOpen = ($earlier && $earlier->next()) ? (int)$earlier->n : 0;
            if (!$in && $foughtIds && $earlierOpen === 0) {
                // Nothing of the round left to pair (only spare rows): they sit it out, with no
                // free bye in a round everyone else fought.
                if ($restLive === 0) {
                    $lr = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
                    $lastR = ($lr && $lr->next()) ? (int)$lr->r : $cur;
                    return "$nm is active again, but every match of round $cur has already been fought, so $nm sits out round $cur (no points for it)"
                        . ($cur >= $lastR ? ' and, as it is the last round, has no more matches in this bracket.' : ' and is paired again from round ' . ($cur + 1) . '.');
                }
                if ($rest) {
                    $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = 0, participant_2_id = 0, result = NULL, score = NULL,
							bouts = '', auto_resolved = 0, voided = 0 WHERE match_id IN (" . implode(',', $rest) . ")");
                }
                $this->populate_swiss_round($bracket_id, $tournament_id, $cur, $foughtPids);
                $this->swissAdvance($bracket_id, $tournament_id, $cur);
                $w = $this->q("SELECT participant_1_id AS a, participant_2_id AS b FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id
						AND bracket_side = 'winners' AND round + 0 = $cur AND voided = 0 AND (participant_1_id = $participant_id OR participant_2_id = $participant_id) LIMIT 1");
                if ($w && $w->next()) {
                    $opp = (int)$w->a === $participant_id ? (int)$w->b : (int)$w->a;
                    return "$nm is back in round $cur: " . ($opp > 0 ? 'the matches of that round not fought yet were paired again, and ' . $nm . ' meets ' . $this->participantName($opp) . '.' : $nm . ' has the bye (the matches not fought yet were paired again).')
                        . ' Results already recorded in round ' . $cur . ' stand.';
                }
                return "$nm is active again, but every match of round $cur has already been fought, so $nm sits out round $cur (no points for it) and is paired again from round " . ($cur + 1) . '.';
            }
        }
        $f = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND voided = 0 AND result IS NOT NULL AND result != '' AND auto_resolved = 0 AND participant_1_id > 0 AND participant_2_id > 0");
        $lastFought = ($f && $f->next()) ? (int)$f->r : 0;
        $l = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
        $lastRound = ($l && $l->next()) ? (int)$l->r : 0;
        if ($lastFought >= $lastRound) {
            return "$nm is active again, but every round already has results, so they have no more matches in this bracket.";
        }
        // Round 1 is the draw itself: never redrawn here (Re-generate does that).
        $from = max(1, $lastFought);
        $paired = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND round + 0 = " . ($from + 1) . " AND voided = 0 AND (participant_1_id = $participant_id OR participant_2_id = $participant_id)");
        $already = ($paired && $paired->next() && (int)$paired->n > 0);
        if (!$already) {
            $cl = $this->swissClearLaterRounds($bracket_id, $from);
            if (is_string($cl)) {
                return "$nm is active again. $cl";
            }
            $this->swissAdvance($bracket_id, $tournament_id, $from);
        }
        $in = $this->q("SELECT MIN(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND round + 0 > $from AND voided = 0 AND (participant_1_id = $participant_id OR participant_2_id = $participant_id)");
        $at = ($in && $in->next()) ? (int)$in->r : 0;
        if ($at > 0) {
            return "$nm rejoins in round $at.";
        }
        return "$nm rejoins from round " . ($from + 1) . ', paired once round ' . $from . ' is finished.';
    }

    /**
     * A Swiss fighter just withdrawn or disqualified (status already saved) who sits in the
     * latest paired round, when nobody in that round has fought yet: the round is cleared and
     * paired again from the standings without them, exactly as if they had left before it was
     * paired. Round 1 is the draw itself and keeps its walkover. Returns a note, or '' when
     * nothing was re-paired. Runs in the caller's transaction, before the walkovers.
     */
    private function swissRepairWithout(int $bracket_id, int $tournament_id, int $participant_id): string
    {
        $l = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND voided = 0 AND (participant_1_id > 0 OR participant_2_id > 0)");
        $cur = ($l && $l->next()) ? (int)$l->r : 0;
        if ($cur < 2) {
            return '';
        }
        $c = $this->q("SELECT
				SUM(CASE WHEN round + 0 = $cur AND (participant_1_id = $participant_id OR participant_2_id = $participant_id) THEN 1 ELSE 0 END) AS mine,
				SUM(CASE WHEN round + 0 = $cur AND result IS NOT NULL AND result != '' AND auto_resolved = 0
				          AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS fought,
				SUM(CASE WHEN round + 0 < $cur AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS earlier
			FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND voided = 0");
        if (!$c || !$c->next() || (int)$c->mine === 0 || (int)$c->fought > 0 || (int)$c->earlier > 0) {
            return '';
        }
        $cl = $this->swissClearLaterRounds($bracket_id, $cur - 1);
        if (is_string($cl)) {
            return '';
        }
        $this->swissAdvance($bracket_id, $tournament_id, $cur - 1);
        return 'Nobody in round ' . $cur . ' had fought yet, so it was paired again without ' . $this->participantName($participant_id) . '.';
    }

    /**
     * Recompute round-robin match resolution from the current withdrawn set.
     * Idempotent: derives every match's state from participant status/withdraw_mode,
     * so it is safe to call on each status change (multiple withdrawals, re-activation).
     *
     *  - annul-withdrawn participant: ALL their matches voided=1 (excluded everywhere).
     *  - forfeit-withdrawn participant: their UNPLAYED matches vs an ACTIVE opponent get
     *    the opponent-win result written (auto_resolved=1); already-played matches stay.
     *  - a match between two non-active participants is voided (no rightful winner).
     *  - re-activation: prior auto-written forfeits revert to unplayed; voids fall away
     *    because everything is recomputed from scratch each call.
     */
    private function resolveRoundRobinWithdrawals(int $bracket_id, int $tournament_id)
    {
        // 1) Reset derived state: clear all voids; revert ONLY auto-written results.
        $this->q("UPDATE " . DB_PREFIX . "match SET voided = 0 WHERE bracket_id = $bracket_id");
        $this->q("UPDATE " . DB_PREFIX . "match SET result = NULL, score = NULL, auto_resolved = 0 WHERE bracket_id = $bracket_id AND auto_resolved = 1");

        // 2) Current non-active participants by mode.
        $pr = $this->q("SELECT participant_id, status, withdraw_mode FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id AND status NOT IN ('active','')");
        $annul = [];
        $forfeit = [];
        if ($pr) {
            while ($pr->next()) {
                $pid = (int)$pr->participant_id;
                $wm  = (string)$pr->withdraw_mode;
                if ($wm === 'annul') {
                    $annul[] = $pid;
                } else {
                    $forfeit[] = $pid;
                } // default (incl. disqualified / no mode) = forfeit
            }
        }

        // 3) Annul: void every match touching an annulled participant (played + unplayed).
        if (!empty($annul)) {
            $list = implode(',', array_map('intval', $annul));
            $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1
				WHERE bracket_id = $bracket_id AND (participant_1_id IN ($list) OR participant_2_id IN ($list))");
        }

        // 4) Void UNPLAYED matches between two non-active participants (no rightful winner).
        //    MUST run before the forfeit-win pass so those matches are excluded from it.
        $nonActive = array_merge($annul, $forfeit);
        if (!empty($nonActive)) {
            $na = implode(',', array_map('intval', $nonActive));
            $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1
				WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '')
				  AND participant_1_id IN ($na) AND participant_2_id IN ($na)");
        }

        // 5) Forfeit: write opponent-win on each forfeited participant's UNPLAYED,
        //    non-voided matches (opponent is now guaranteed active).
        foreach ($forfeit as $pid) {
            $ms = $this->q("SELECT match_id, participant_1_id, participant_2_id FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND voided = 0 AND (result IS NULL OR result = '')
				  AND (participant_1_id = $pid OR participant_2_id = $pid)
				  AND participant_1_id > 0 AND participant_2_id > 0");
            $rows = [];
            if ($ms) {
                while ($ms->next()) {
                    $rows[] = [(int)$ms->match_id, (int)$ms->participant_1_id, (int)$ms->participant_2_id];
                }
            }
            foreach ($rows as $row) {
                [$mid, $p1] = $row;
                $res = ($p1 === $pid) ? '2-wins' : '1-wins'; // the OTHER side (opponent) wins
                $this->q("UPDATE " . DB_PREFIX . "match SET result = '$res', auto_resolved = 1
					WHERE match_id = $mid AND (result IS NULL OR result = '')");
            }
        }

        // 6) Completion / reopen based on remaining non-voided, unplayed real matches.
        $this->rrSettleStatus($bracket_id);
    }
}
