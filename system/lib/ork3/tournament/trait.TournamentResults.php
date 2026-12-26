<?php

/** Part of Tournament (class.Tournament.php). Match results: the match list, recording, advancing the winner, taking a result back. */
trait TournamentResults
{
    public function GetMatches($request)
    {
        if (!valid_id($request['BracketId'] ?? 0) && !valid_id($request['TournamentId'] ?? 0)) {
            return InvalidParameter('BracketId or TournamentId required');
        }
        $where = $this->buildFilterWhere($request, 'm');

        // Participants linked to a player (a mundane) carry an empty participant.alias —
        // their real name lives in mundane.persona. COALESCE alias with the linked persona
        // so match tables never show blanks. The persona is looked up per side, not joined:
        // a team links several players to one participant and a join repeats the match.
        $persona = fn (string $column) => "(SELECT mnd.persona
						FROM " . DB_PREFIX . "participant_mundane pm
							JOIN " . DB_PREFIX . "mundane mnd ON mnd.mundane_id = pm.mundane_id
						WHERE pm.participant_id = m.$column
						ORDER BY pm.mundane_id LIMIT 1)";
        $sql = "SELECT m.*,
					COALESCE(NULLIF(p1.alias,''), " . $persona('participant_1_id') . ") AS participant1_alias,
					COALESCE(NULLIF(p2.alias,''), " . $persona('participant_2_id') . ") AS participant2_alias
				FROM " . DB_PREFIX . "match m
					LEFT JOIN " . DB_PREFIX . "participant p1 ON p1.participant_id = m.participant_1_id
					LEFT JOIN " . DB_PREFIX . "participant p2 ON p2.participant_id = m.participant_2_id
				WHERE 1 $where
				ORDER BY m.round + 0, m.`order`";
        $r = $this->q($sql);
        $matches = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $matches[] = [
                    'MatchId'           => (int)$r->match_id,
                    'TournamentId'      => (int)$r->tournament_id,
                    'BracketId'         => (int)$r->bracket_id,
                    'Round'             => $r->round,
                    'Match'             => $r->match,
                    'Order'             => (int)$r->order,
                    'Participant1Id'    => (int)$r->participant_1_id,
                    'Participant2Id'    => (int)$r->participant_2_id,
                    'Participant1Alias' => $r->participant1_alias,
                    'Participant2Alias' => $r->participant2_alias,
                    'Result'            => $r->result,
                    'Score'             => $r->score,
                    'Bouts'             => $r->bouts,
                    'BracketSide'       => $r->bracket_side,
                    'RingNumber'        => (int)$r->ring_number,
                    'Voided'            => (int)$r->voided,
                    'AutoResolved'      => (int)$r->auto_resolved,
                ];
            }
        }
        $this->decorateElimSlotStates($matches);
        $this->decorateMatchMeta($matches);
        return Success($matches);
    }

    /**
     * Adds to every row of $matches (needs whole brackets, as GetMatches by BracketId or
     * TournamentId returns them):
     *  - Counts (0|1): the row is a real match for "N matches" / "M of N played" counts. Byes,
     *    void rows, round-robin bye rows and the bye seat of an unpaired Swiss round are not;
     *    elimination matches still waiting for a fighter are; every ironman fight is.
     *  - ResetBlock (string): why Reset is refused for this result ('' = allowed). The same
     *    rules ResetMatch enforces (it checks this first), so the UI never re-derives them.
     *  - ResetAlso (string): what else a reset changes ("also removes the 3rd place match",
     *    "also redraws the round 3 pairings", ...), '' when nothing.
     */
    private function decorateMatchMeta(array &$matches): void
    {
        $byBracket = [];
        foreach ($matches as $i => $m) {
            $byBracket[$m['BracketId']][] = $i;
        }
        if (!$byBracket) {
            return;
        }
        $ids = implode(',', array_map('intval', array_keys($byBracket)));
        $meta = [];
        $br = $this->q("SELECT bracket_id, method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id IN ($ids)");
        while ($br && $br->next()) {
            $meta[(int)$br->bracket_id] = ['method' => (string)$br->method, 'status' => (string)$br->status];
        }
        $pstat = [];
        $active = [];
        $pr = $this->q("SELECT participant_id, bracket_id, status FROM " . DB_PREFIX . "participant WHERE bracket_id IN ($ids)");
        while ($pr && $pr->next()) {
            $s = ((string)$pr->status === '') ? 'active' : (string)$pr->status;
            $pstat[(int)$pr->participant_id] = $s;
            if ($s === 'active') {
                $active[(int)$pr->bracket_id] = ($active[(int)$pr->bracket_id] ?? 0) + 1;
            }
        }
        foreach ($byBracket as $bid => $idx) {
            $method  = $meta[$bid]['method'] ?? '';
            $bstatus = $meta[$bid]['status'] ?? '';
            $rows = [];
            foreach ($idx as $i) {
                $rows[$matches[$i]['MatchId']] = $matches[$i];
            }
            $counts = $this->matchCountFlags($rows, $method, (int)($active[$bid] ?? 0));
            $reset  = $this->resetInfoForBracket((int)$bid, $method, $bstatus, $rows, $pstat);
            foreach ($idx as $i) {
                $id = $matches[$i]['MatchId'];
                $matches[$i]['Counts']     = $counts[$id] ?? 0;
                $matches[$i]['ResetBlock'] = $reset[$id]['block'] ?? '';
                $matches[$i]['ResetAlso']  = $reset[$id]['also'] ?? '';
            }
        }
    }

    /** Counts flag per match id of one bracket (see decorateMatchMeta). */
    private function matchCountFlags(array $rows, string $method, int $activeCount): array
    {
        $out = [];
        $swissEmptyRound = [];
        if ($method === 'swiss') {
            foreach ($rows as $m) {
                if ($m['BracketSide'] !== 'winners') {
                    continue;
                }
                $r = (int)$m['Round'];
                $swissEmptyRound[$r] = ($swissEmptyRound[$r] ?? true) && $m['Participant1Id'] <= 0 && $m['Participant2Id'] <= 0;
            }
        }
        $taken = [];
        foreach ($rows as $id => $m) {
            $both = $m['Participant1Id'] > 0 && $m['Participant2Id'] > 0;
            $res  = (string)$m['Result'];
            $c = 0;
            if ($m['Voided'] === 1) {
                $c = 0;
            } elseif ($method === 'ironman') {
                $c = $res !== '' ? 1 : 0;
            } elseif ($method === 'single' || $method === 'double') {
                $c = (($m['Slot1State'] ?? '') === 'bye' || ($m['Slot2State'] ?? '') === 'bye' || substr($res, -7) === '-is-bye'
                    || ($res !== '' && !$both)) ? 0 : 1;
            } elseif ($method === 'swiss' && $m['BracketSide'] === 'winners' && !empty($swissEmptyRound[(int)$m['Round']])) {
                // A round still to be paired: its pairs, not the seat that will be the bye.
                $r = (int)$m['Round'];
                $taken[$r] = ($taken[$r] ?? 0) + 1;
                $c = $taken[$r] <= intdiv($activeCount, 2) ? 1 : 0;
            } else {
                $c = $both ? 1 : 0;
            }
            $out[$id] = $c;
        }
        return $out;
    }

    /**
     * Reset eligibility of every decided match of one bracket: [match_id => ['block' => reason
     * or '', 'also' => what else changes or '']]. $rows: GetMatches rows keyed by match id
     * (with Slot states); $pstat: participant id => status. Mirrors ResetMatch /
     * resetMatchInternal / undoAutoDependents / swissClearLaterRounds.
     */
    private function resetInfoForBracket(int $bracket_id, string $method, string $bstatus, array $rows, array $pstat): array
    {
        $finished = in_array($bstatus, ['complete', 'finalized'], true);
        $name = function (array $m, int $pid): string {
            if ($pid === (int)$m['Participant1Id']) {
                return trim((string)$m['Participant1Alias']) !== '' ? (string)$m['Participant1Alias'] : 'that fighter';
            }
            return trim((string)$m['Participant2Alias']) !== '' ? (string)$m['Participant2Alias'] : 'that fighter';
        };
        $out = [];
        $isElim = ($method === 'single' || $method === 'double');
        $L = null;
        $byKey = [];
        $maxWR = 0;
        if ($isElim) {
            $wr1 = 0;
            foreach ($rows as $id => $m) {
                $byKey[$m['BracketSide'] . '|' . (int)$m['Round'] . '|' . (int)$m['Match']] = $id;
                if ($m['BracketSide'] === 'winners') {
                    $maxWR = max($maxWR, (int)$m['Round']);
                    if ((int)$m['Round'] === 1) {
                        $wr1++;
                    }
                }
            }
            $wr1 = max(1, $wr1);
            $wrRounds = max(1, (int)round(log($wr1 * 2, 2)));
            $L = [
                'method' => $method, 'wr1' => $wr1, 'wr_rounds' => $wrRounds,
                'lb_total' => ($method === 'double') ? ($wrRounds - 1) * 2 : 0,
                'drop' => ($method === 'double') ? $this->bracketDropMap($bracket_id) : 1,
            ];
        }
        $deps = function (int $id) use (&$rows, $L, $byKey): array {
            $m = $rows[$id];
            $side = (string)$m['BracketSide'];
            if (!in_array($side, ['winners', 'losers'], true)) {
                return [];
            }
            $dests = [$this->elimWinnerDest($L, $side, (int)$m['Round'], (int)$m['Match'])];
            if ($side === 'winners') {
                $dests[] = $this->elimLoserDest($L, (int)$m['Round'], (int)$m['Match']);
            }
            $o = [];
            foreach ($dests as $d) {
                if ($d !== null && isset($byKey[$d[0] . '|' . $d[1] . '|' . $d[2]])) {
                    $o[] = $byKey[$d[0] . '|' . $d[1] . '|' . $d[2]];
                }
            }
            return $o;
        };
        $involves = fn (array $m, array $ids) => (in_array((int)$m['Participant1Id'], $ids, true) && (int)$m['Participant1Id'] > 0)
            || (in_array((int)$m['Participant2Id'], $ids, true) && (int)$m['Participant2Id'] > 0);
        $decided = fn (array $m) => (string)$m['Result'] !== '' && $m['Voided'] !== 1;
        $pairLabel = fn (array $m) => trim((string)$m['Participant1Alias']) . ' v ' . trim((string)$m['Participant2Alias']);

        // Elimination guards of one match, recursing through the automatic results downstream
        // that a reset undoes first. Returns [block, also-parts].
        $elimCheck = function (int $id, int $depth) use (&$elimCheck, &$rows, $deps, $method, $maxWR, $involves, $pairLabel): array {
            $m = $rows[$id];
            $side = (string)$m['BracketSide'];
            $r = (int)$m['Round'];
            $ids = array_values(array_filter([(int)$m['Participant1Id'], (int)$m['Participant2Id']]));
            $also = [];
            if ($depth > 64) {
                return ['Cannot reset: the bracket is too deeply linked.', []];
            }
            if ($method === 'single' && $side === 'winners' && $maxWR >= 2 && $r === $maxWR - 1) {
                foreach ($rows as $t) {
                    if ($t['BracketSide'] === 'tiebreaker-3rd') {
                        // An automatic result there (a semifinal loser withdrew) was never fought:
                        // it goes with the reset like an unplayed 3rd place match.
                        if ((string)$t['Result'] !== '' && (int)$t['AutoResolved'] !== 1) {
                            return ['Reset the 3rd place match first: it was fought between the semifinal losers.', []];
                        }
                        $also['3rd'] = 'removes the 3rd place match';
                    }
                }
            }
            if ($method === 'double' && $side !== 'grand-final') {
                foreach ($rows as $g) {
                    // An automatic Grand Final (a finalist withdrew) was never fought: it is undone
                    // with this reset, like any automatic result further on.
                    if ($g['BracketSide'] === 'grand-final' && (string)$g['Result'] !== '' && (int)$g['AutoResolved'] !== 1 && $involves($g, $ids)) {
                        $gfName = (int)$g['Round'] > 1 ? 'Grand Final rematch' : 'Grand Final';
                        return ["The $gfName (" . $pairLabel($g) . ") with this fighter has a result. Reset the $gfName first.", []];
                    }
                }
            }
            if ($method === 'double' && $side === 'grand-final' && $r === 1) {
                foreach ($rows as $g) {
                    if ($g['BracketSide'] === 'grand-final' && (int)$g['Round'] > 1) {
                        if ((string)$g['Result'] !== '' && (int)$g['AutoResolved'] !== 1) {
                            return ['Reset the Grand Final rematch (' . $pairLabel($g) . ') first.', []];
                        }
                        $also['gf2'] = 'removes the Grand Final rematch';
                    }
                }
            }
            foreach ($deps($id) as $d) {
                $dm = $rows[$d];
                if ($dm['Voided'] === 1) {
                    // A void match passes nobody on: only automatic results past it are undone
                    // (and can block through their own guards); fought ones stay as they are.
                    foreach ($deps($d) as $dd) {
                        if ((string)$rows[$dd]['Result'] !== '' && (int)$rows[$dd]['AutoResolved'] === 1) {
                            [$blk, $a] = $elimCheck($dd, $depth + 1);
                            if ($blk !== '') {
                                return [$blk, []];
                            }
                        }
                    }
                    continue;
                }
                if ((string)$dm['Result'] === '') {
                    continue;
                }
                if ((int)$dm['AutoResolved'] === 1 || $dm['Participant1Id'] <= 0 || $dm['Participant2Id'] <= 0) {
                    [$blk, $a] = $elimCheck($d, $depth + 1);
                    if ($blk !== '') {
                        return [$blk, []];
                    }
                    $also = $also + $a;
                    $also['auto'] = 'undoes the automatic result after it';
                    continue;
                }
                $dWhere = $dm['BracketSide'] === 'losers' ? 'losers round ' . (int)$dm['Round']
                    : ($dm['BracketSide'] === 'grand-final' ? ((int)$dm['Round'] > 1 ? 'Grand Final rematch' : 'Grand Final') : 'round ' . (int)$dm['Round']);
                return ['A later match (' . $pairLabel($dm) . ', ' . $dWhere . ') already has a result. Reset that match first (latest first).', []];
            }
            return ['', $also];
        };

        foreach ($rows as $id => $m) {
            if ((string)$m['Result'] === '') {
                continue;
            }
            $p1 = (int)$m['Participant1Id'];
            $p2 = (int)$m['Participant2Id'];
            $side = (string)$m['BracketSide'];
            $r = (int)$m['Round'];
            $block = '';
            $also = [];
            if ($method === 'ironman') {
                $block = 'An ironman fight is taken back with Undo last fight on its ring.';
            } elseif ($m['Voided'] === 1) {
                $block = 'This match does not count (it was voided), so there is nothing to reset.';
            } elseif ($p1 <= 0 || $p2 <= 0) {
                $block = 'A bye has nothing to reset.';
            } else {
                $out1 = ($pstat[$p1] ?? 'active') !== 'active';
                $out2 = ($pstat[$p2] ?? 'active') !== 'active';
                $reopen = $finished ? 'reopen the bracket (Reopen bracket in its menu), then ' : '';
                if ((int)$m['AutoResolved'] === 1) {
                    [, $loser] = $this->resolveWinnerLoser((string)$m['Result'], $p1, $p2);
                    $who = $loser > 0 && ($pstat[$loser] ?? 'active') !== 'active' ? $loser : ($out1 ? $p1 : ($out2 ? $p2 : 0));
                    if ($who > 0) {
                        $nm = $name($m, $who);
                        $how = ($pstat[$who] ?? '') === 'disqualified' ? 'was disqualified' : 'withdrew';
                        $block = "This result was automatic: $nm $how. To undo it, {$reopen}set $nm back to Active in this bracket's status menu.";
                    } else {
                        $block = "This result was automatic (a fighter withdrew or was disqualified). To undo it, {$reopen}set that fighter back to Active in this bracket's status menu.";
                    }
                } elseif ($out1 || $out2) {
                    $who = $out1 ? $p1 : $p2;
                    $nm  = $name($m, $who);
                    $st  = ($pstat[$who] ?? '') === 'disqualified' ? 'disqualified' : 'withdrawn';
                    $block = "$nm is $st, so this match cannot be fought again. To correct it, {$reopen}set $nm back to Active, reset and record this match, then set them " . ucfirst($st) . ' again.';
                } elseif ($isElim) {
                    [$block, $also] = $elimCheck($id, 0);
                } elseif ($method === 'round-robin' || $method === 'swiss') {
                    if ($side === 'tiebreaker') {
                        // Mirrors laterFoughtTiebreaker: any fought later tiebreaker round blocks;
                        // an unfought one is removed with this reset.
                        $laterPending = false;
                        foreach ($rows as $t) {
                            if ($t['BracketSide'] !== 'tiebreaker' || (int)$t['Round'] <= $r) {
                                continue;
                            }
                            if ($decided($t) && (int)$t['AutoResolved'] !== 1) {
                                $block = self::TN_LATER_TIEBREAKER;
                            } else {
                                $laterPending = true;
                            }
                        }
                        if ($block === '' && $laterPending) {
                            $also['tb'] = 'removes the unplayed later tiebreaker round';
                        }
                    } else {
                        $tbPlayed = false;
                        $tbPending = false;
                        foreach ($rows as $t) {
                            if ($t['BracketSide'] === 'tiebreaker' && $t['Voided'] !== 1) {
                                // An automatic tiebreaker result (a withdrawn fighter's forfeit) is
                                // not "played": the reset removes it with the rest of the tiebreaker.
                                if ((string)$t['Result'] !== '' && (int)$t['AutoResolved'] !== 1) {
                                    $tbPlayed = true;
                                } else {
                                    $tbPending = true;
                                }
                            }
                        }
                        if ($tbPlayed) {
                            $block = 'A tiebreaker match has been played. Reset the tiebreaker first.';
                        }
                        if ($block === '' && $method === 'swiss') {
                            $fought = 0;
                            $later = [];
                            foreach ($rows as $t) {
                                $tr = (int)$t['Round'];
                                if ($t['BracketSide'] !== 'winners' || $tr <= $r) {
                                    continue;
                                }
                                if ($decided($t) && (int)$t['AutoResolved'] !== 1 && $t['Participant1Id'] > 0 && $t['Participant2Id'] > 0) {
                                    $fought = max($fought, $tr);
                                }
                                if ($t['Participant1Id'] > 0 || $t['Participant2Id'] > 0) {
                                    $later[$tr] = $tr;
                                }
                            }
                            if ($fought > 0) {
                                $block = "Round $fought already has results. Reset the later rounds first (latest round first), then this match.";
                            } elseif ($later) {
                                ksort($later);
                                $lr = array_values($later);
                                $last = array_pop($lr);
                                $also['redraw'] = 'redraws the round ' . ($lr ? implode(', ', $lr) . ' and ' : '') . $last . ' pairings';
                            }
                        }
                        if ($block === '' && $tbPending) {
                            $also['tb'] = 'removes the pending tiebreaker';
                        }
                    }
                }
            }
            $out[$id] = [
                'block' => $block,
                'also'  => ($block === '' && $also) ? 'also ' . implode(' and ', array_values($also)) : '',
            ];
        }
        return $out;
    }

    /**
     * Adds Slot1State / Slot2State to every match of a single/double bracket in $matches:
     * 'filled', 'awaiting' (the feeding match is still open) or 'bye' (nobody will ever
     * arrive). Other formats get 'filled' / 'awaiting' from the slot alone. The server's
     * own feeder map, so the UI never re-derives the drop mapping. Needs every match of a
     * bracket in the list (GetMatches by BracketId or TournamentId).
     */
    private function decorateElimSlotStates(array &$matches): void
    {
        $byBracket = [];
        foreach ($matches as $i => $m) {
            $byBracket[$m['BracketId']][] = $i;
        }
        if (!$byBracket) {
            return;
        }
        $methods = [];
        $mr = $this->q("SELECT bracket_id, method FROM " . DB_PREFIX . "bracket WHERE bracket_id IN (" . implode(',', array_map('intval', array_keys($byBracket))) . ")");
        while ($mr && $mr->next()) {
            $methods[(int)$mr->bracket_id] = (string)$mr->method;
        }
        foreach ($byBracket as $bid => $idx) {
            $method = $methods[$bid] ?? '';
            $states = [];
            if ($method === 'single' || $method === 'double') {
                $rows = [];
                foreach ($idx as $i) {
                    $m = $matches[$i];
                    $rows[$m['MatchId']] = [
                        'id' => $m['MatchId'], 'side' => (string)$m['BracketSide'], 'round' => (int)$m['Round'],
                        'match' => (int)$m['Match'], 'p1' => $m['Participant1Id'], 'p2' => $m['Participant2Id'],
                        'result' => (string)$m['Result'], 'voided' => $m['Voided'] === 1,
                    ];
                }
                $states = $this->elimSlotStates($rows, $this->elimLayout((int)$bid, $method));
            }
            foreach ($idx as $i) {
                $id = $matches[$i]['MatchId'];
                $matches[$i]['Slot1State'] = $states[$id][1] ?? ($matches[$i]['Participant1Id'] > 0 ? 'filled' : 'awaiting');
                $matches[$i]['Slot2State'] = $states[$id][2] ?? ($matches[$i]['Participant2Id'] > 0 ? 'filled' : 'awaiting');
                $matches[$i]['Rematch'] = 0;
            }
            // Swiss: flag a pairing of two fighters who already met in an earlier round (only
            // when no other pairing was possible), so the organiser can be told.
            if ($method === 'swiss') {
                $ord = $idx;
                usort($ord, fn ($x, $y) => [(int)$matches[$x]['Round'], $matches[$x]['Order']] <=> [(int)$matches[$y]['Round'], $matches[$y]['Order']]);
                $seen = [];
                foreach ($ord as $i) {
                    $m = $matches[$i];
                    $a = min($m['Participant1Id'], $m['Participant2Id']);
                    $b = max($m['Participant1Id'], $m['Participant2Id']);
                    if ($a <= 0 || $m['Voided'] === 1 || $m['BracketSide'] !== 'winners') {
                        continue;
                    }
                    $k = $a . '-' . $b;
                    if (isset($seen[$k]) && $seen[$k] < (int)$m['Round']) {
                        $matches[$i]['Rematch'] = 1;
                    }
                    $seen[$k] = min($seen[$k] ?? PHP_INT_MAX, (int)$m['Round']);
                }
            }
        }
    }

    /**
     * PostMatchResult($request)
     * Records a match result, advances winner to next round slot, routes loser
     * in double-elim, marks participants eliminated, and checks bracket completion.
     *
     * Request: Token, TournamentId, MatchId, Score, and Result — one of:
     *   1-wins | 2-wins | tie | forfeit | disqualified |
     *   1-forfeits | 2-forfeits | 1-is-disqualified | 2-is-disqualified
     * (directional forfeit/DQ forms are resolved by resolveWinnerLoser).
     */
    public function PostMatchResult($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }

        $match_id      = (int)$request['MatchId'];
        $tournament_id = (int)$request['TournamentId'];
        $result        = trim($request['Result'] ?? '');
        $score         = substr(trim($request['Score']  ?? ''), 0, 64);
        // The two fighters the reeve was looking at (optional for older clients). A mismatch
        // means another device changed the match since this screen was drawn.
        $seen1 = isset($request['Participant1Id']) && $request['Participant1Id'] !== '' ? (int)$request['Participant1Id'] : null;
        $seen2 = isset($request['Participant2Id']) && $request['Participant2Id'] !== '' ? (int)$request['Participant2Id'] : null;

        if (!in_array($result, ['1-wins', '2-wins', 'tie', 'forfeit', 'disqualified', '1-forfeits', '2-forfeits', '1-is-disqualified', '2-is-disqualified'], true)) {
            return InvalidParameter('Invalid result value');
        }

        // Sanitize and store bout series
        $bouts_raw = trim($request['Bouts'] ?? '');
        $bouts_arr = json_decode($bouts_raw, true);
        if (!is_array($bouts_arr)) {
            $bouts_arr = [];
        }
        $bouts_count_pre = count($bouts_arr);
        $bouts_arr = array_values(array_filter(array_map(function ($b) {
            return ($b === '1' || $b === '2' || $b === 1 || $b === 2) ? (string)$b : null;
        }, $bouts_arr)));
        // Reject input that contained bout entries but none were valid '1'/'2' values.
        // An explicitly empty array ([]) is still accepted — it just records no bouts.
        if ($bouts_count_pre > 0 && count($bouts_arr) === 0) {
            return InvalidParameter('Bouts data contained no valid entries');
        }
        return $this->tnTransaction($tournament_id, function () use ($request, $match_id, $tournament_id, $result, $score, $bouts_arr, $seen1, $seen2) {
            $r = $this->q("SELECT * FROM " . DB_PREFIX . "match WHERE match_id = $match_id AND tournament_id = $tournament_id");
            if (!$r || !$r->next()) {
                return InvalidParameter('Match not found');
            }
            $bracket_id = (int)$r->bracket_id;
            $p1_id      = (int)$r->participant_1_id;
            $p2_id      = (int)$r->participant_2_id;

            $bstat = $this->q("SELECT status, method, best_of FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$bstat || !$bstat->next()) {
                return InvalidParameter('Bracket not found');
            }
            $bracket_method = (string)$bstat->method;
            // The bouts entered must agree with the result (a forfeit or DQ carries no bout rule).
            $boutsWrong = self::boutsContradiction($result, $bouts_arr, (int)$bstat->best_of);
            if ($boutsWrong !== '') {
                return InvalidParameter($boutsWrong);
            }
            if ((string)$bstat->status === 'finalized') {
                return InvalidParameter('Cannot record results on a finalized bracket');
            }
            if ((string)$bstat->status === 'complete') {
                return InvalidParameter('This bracket is complete. Reset a match to reopen it before recording.');
            }

            // A tie leaves no winner to advance, so it is only valid where advancement does not
            // depend on a winner (round-robin/swiss/points).
            if ($result === 'tie' && !in_array($bracket_method, ['round-robin', 'swiss', 'points'], true)) {
                return InvalidParameter('A tie cannot be recorded in an elimination bracket — it would leave no winner to advance.');
            }

            if ((string)$r->result !== '') {
                return InvalidParameter('Match result has already been recorded');
            }
            if ((int)$r->voided === 1) {
                return $this->staleMatch('This match was voided. Check the fighters and record again.');
            }
            // Both sides must hold a fighter, and the fighters the reeve saw must still be there.
            if ($p1_id <= 0 || $p2_id <= 0) {
                return $this->staleMatch('This match is still waiting for a fighter. Nothing was saved.');
            }
            if (($seen1 !== null && $seen1 !== $p1_id) || ($seen2 !== null && $seen2 !== $p2_id)) {
                return $this->staleMatch('This match changed. Check the fighters and record again.');
            }
            if ($p1_id === $p2_id) {
                return InvalidParameter('Invalid match: same participant on both sides');
            }

            // Verify neither participant is withdrawn or disqualified
            $status_r = $this->q("SELECT participant_id, status FROM " . DB_PREFIX . "participant WHERE participant_id IN ($p1_id, $p2_id) AND status NOT IN ('active', '')");
            $outIds = [];
            while ($status_r && $status_r->next()) {
                $outIds[(int)$status_r->participant_id] = (string)$status_r->status;
            }
            if ($outIds) {
                // A match left open against a withdrawn / disqualified fighter (an older
                // tiebreaker drawn with them in it, or any match the automatic pass missed):
                // settle it now, as the status change would have, instead of a dead end.
                if ($bracket_method === 'round-robin') {
                    $this->resolveRoundRobinWithdrawals($bracket_id, $tournament_id);
                } elseif (in_array($bracket_method, ['single', 'double', 'swiss'], true)) {
                    if ($bracket_method === 'swiss' && count($outIds) === 2) {
                        $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE match_id = $match_id AND (result IS NULL OR result = '')");
                        $this->swissAdvance($bracket_id, $tournament_id, (int)$r->round);
                    }
                    $wErr = $this->resolveEliminationWalkovers($bracket_id, $tournament_id);
                    if ($wErr !== null) {
                        return InvalidParameter($wErr);
                    }
                }
                $names = implode(' and ', array_map(fn ($pid) => $this->participantName($pid) . ' is ' . $outIds[$pid], array_keys($outIds)));
                $now = $this->q("SELECT result, voided FROM " . DB_PREFIX . "match WHERE match_id = $match_id");
                if ($now && $now->next() && ((string)$now->result !== '' || (int)$now->voided === 1)) {
                    if ((int)$now->voided === 1) {
                        $msg = "Not recorded: $names, so this match does not count (void).";
                    } else {
                        [$w] = $this->resolveWinnerLoser((string)$now->result, $p1_id, $p2_id);
                        $msg = "Not recorded as entered: $names, so " . ($w > 0 ? $this->participantName($w) . ' wins this match automatically.' : 'this match was settled automatically.');
                    }
                    $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'match_settled', [
                        'match_id' => $match_id,
                    ], $request);
                    return Success(['MatchId' => $match_id, 'Seq' => $seq, 'Settled' => $msg]);
                }
                return $this->staleMatch("Cannot record this match: $names. Set them back to Active first, or leave the match to be settled.");
            }

            $upd = $this->q(
                "UPDATE " . DB_PREFIX . "match SET result = :result, score = :score, bouts = :bouts, auto_resolved = 0 WHERE match_id = :match_id AND (result IS NULL OR result = '')",
                [':result' => $result, ':score' => $score, ':bouts' => json_encode($bouts_arr) ?: '[]', ':match_id' => $match_id]
            );
            if (!$upd || (int)$upd->size() === 0) {
                return InvalidParameter('Match result has already been recorded');
            }

            // Run the shared bracket-advancement engine for the recorded result.
            $advErr = $this->applyAdvancement($bracket_id, $tournament_id, $match_id);
            if ($advErr !== null) {
                return InvalidParameter($advErr);
            }

            // Elimination/Swiss: walkovers, byes and completion after the advancement.
            if (in_array($bracket_method, ['single', 'double', 'swiss'], true)) {
                $wErr = $this->resolveEliminationWalkovers($bracket_id, $tournament_id);
                if ($wErr !== null) {
                    return InvalidParameter($wErr);
                }
            }

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'match_result', [
                'match_id' => $match_id,
                'result'   => $result,
                'score'    => $score,
            ], $request);
            return Success(['MatchId' => $match_id, 'Seq' => $seq]);
        });
    }

    /**
     * Why the bouts entered contradict the result, or '' when they agree. A plain win needs
     * the winner ahead on bouts, and no more bout wins than the best-of takes to clinch
     * (best of 3: 2); a tie needs level bouts. No bouts at all is the reeve's call (Quick
     * Win), and a series still short of the clinch (time ran out at 1-0) stands. Forfeit and
     * disqualification results carry no bout rule. Mirrored in the Record Result sheet.
     */
    private static function boutsContradiction(string $result, array $bouts, int $bestOf): string
    {
        if (!$bouts) {
            return '';
        }
        $b1 = count(array_filter($bouts, fn ($b) => (string)$b === '1'));
        $b2 = count($bouts) - $b1;
        if ($result === 'tie') {
            return $b1 === $b2 ? ''
                : 'The bouts entered show a winner (' . max($b1, $b2) . '-' . min($b1, $b2) . '), not a tie. Pick the winner, or clear the bouts to record a tie.';
        }
        if ($result !== '1-wins' && $result !== '2-wins') {
            return '';
        }
        [$w, $l] = ($result === '1-wins') ? [$b1, $b2] : [$b2, $b1];
        if ($l > $w) {
            return 'The bouts entered show the other fighter winning ' . $l . '-' . $w . '. Clear the bouts or pick the other fighter.';
        }
        if ($l === $w) {
            return 'The bouts entered are level (' . $w . '-' . $l . '), so they do not show a winner. Add the deciding bout, or clear the bouts to record the winner without them.';
        }
        $need = intdiv(max(1, $bestOf), 2) + 1;
        if ($w > $need) {
            return 'Best of ' . max(1, $bestOf) . ' is won with ' . $need . ' bout' . ($need === 1 ? '' : 's') . ', but the bouts entered give the winner ' . $w . '. Check the bouts, or clear them.';
        }
        return '';
    }

    /**
     * Refusal for a result posted against a match that changed under the reeve (another
     * device reset or re-recorded it, or a slot is empty). 'Stale' tells the client to
     * close its result bar and redraw the bracket; nothing was saved.
     */
    private function staleMatch(string $message): array
    {
        $r = InvalidParameter($message);
        $r['Stale'] = true;
        return $r;
    }

    /**
     * Losers-bracket drop mapping a double-elimination draw was generated with. Draws made
     * before version 2 pair winners-round-1 losers as (1 v last, 2 v last-1, ...), which
     * makes losers round 2 replay winners round 1 (S4 v S5 again). Version 2 pairs adjacent
     * winners-round-1 matches (1 v 2, 3 v 4, ...), so the reversed round-2 drop never meets a
     * round-1 opponent again, but it reverses every later drop too, and two reversals cancel
     * out: from 17 fighters a winners-round-2 pairing can meet again in losers round 4.
     * Version 3 alternates the later drops (elimLoserDest). Recorded in the matches_generated
     * event so a draw already in play keeps the mapping it started with.
     */
    private function bracketDropMap(int $bracket_id): int
    {
        if (isset($this->dropMapMemo[$bracket_id])) {
            return $this->dropMapMemo[$bracket_id];
        }
        $r = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event
			WHERE bracket_id = $bracket_id AND type = 'matches_generated' ORDER BY seq DESC LIMIT 1");
        $p = ($r && $r->next()) ? json_decode((string)$r->payload, true) : null;
        $v = is_array($p) ? max(1, min(self::TN_DROP_MAP, (int)($p['drop_map'] ?? 1))) : 1;
        return $this->dropMapMemo[$bracket_id] = $v;
    }

    /** Shape of a single/double bracket: winners round-1 size, round counts, drop mapping. */
    private function elimLayout(int $bracket_id, string $method): array
    {
        $r   = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round = 1");
        $wr1 = max(1, ($r && $r->next()) ? (int)$r->cnt : 1);
        $wrRounds = max(1, (int)round(log($wr1 * 2, 2)));
        return [
            'method'    => $method,
            'wr1'       => $wr1,
            'wr_rounds' => $wrRounds,
            'lb_total'  => ($method === 'double') ? ($wrRounds - 1) * 2 : 0,
            'drop'      => ($method === 'double') ? $this->bracketDropMap($bracket_id) : 1,
        ];
    }

    /** Where the winner of (side, round, match) goes: [side, round, match, slot 1|2], or null. */
    private function elimWinnerDest(array $L, string $side, int $round, int $m): ?array
    {
        if ($side === 'winners') {
            if ($round < $L['wr_rounds']) {
                return ['winners', $round + 1, (int)ceil($m / 2), ($m % 2 === 1) ? 1 : 2];
            }
            return ($L['method'] === 'double') ? ['grand-final', 1, 1, 1] : null;
        }
        if ($side === 'losers' && $L['method'] === 'double') {
            if ($round < $L['lb_total']) {
                if ($round % 2 === 1) {
                    return ['losers', $round + 1, $m, 1];
                }
                return ['losers', $round + 1, (int)ceil($m / 2), ($m % 2 === 1) ? 1 : 2];
            }
            return ['grand-final', 1, 1, 2];
        }
        return null;
    }

    /** Where the loser of winners (round, match) drops in a double elimination: [side, round, match, slot]. */
    private function elimLoserDest(array $L, int $round, int $m): ?array
    {
        if ($L['method'] !== 'double') {
            return null;
        }
        if ($round === 1) {
            if ($L['drop'] >= 2) {
                return ['losers', 1, (int)ceil($m / 2), ($m % 2 === 1) ? 1 : 2];
            }
            $half = intdiv($L['wr1'], 2);
            return ($m <= $half) ? ['losers', 1, $m, 1] : ['losers', 1, $L['wr1'] - $m + 1, 2];
        }
        $lbRound = ($round - 1) * 2;
        $lbm     = max(1, intdiv($L['wr1'], 2 ** ($round - 1)));
        if ($L['drop'] >= 3 && $round >= 3 && $lbm >= 2) {
            // Version 3: winners round 2 drops reversed; later rounds alternate a half turn
            // (round 3, 5, ...) and a reversed half turn (round 4, 6, ...), so a fighter meets
            // the same part of the losers bracket as late as the draw allows.
            $h = intdiv($lbm, 2);
            $dm = ($round % 2 === 1) ? (($m - 1 + $h) % $lbm) + 1 : (($lbm - $m + $h) % $lbm) + 1;
            return ['losers', $lbRound, $dm, 2];
        }
        return ['losers', $lbRound, max(1, $lbm - $m + 1), 2];
    }

    /**
     * Rows of an elimination bracket keyed by match_id, each with the state of its two slots:
     * 'filled' (a participant sits there), 'awaiting' (the feeding match is still open) or
     * 'bye' (nobody will ever arrive: a seeding bye, a void feeder, or the loser of a bye).
     * 3rd-place and Grand Final reset matches sit outside the feeder tree: an empty slot there
     * reads 'awaiting'. $rows: [{id, side, round, match, p1, p2, result, voided}].
     */
    private function elimSlotStates(array $rows, array $L): array
    {
        foreach ($rows as $row) {
        }
        $feed = []; // "side|round|match" => [slot => feeder match id]
        foreach ($rows as $row) {
            if (!in_array($row['side'], ['winners', 'losers'], true)) {
                continue;
            }
            $w = $this->elimWinnerDest($L, $row['side'], $row['round'], $row['match']);
            if ($w !== null) {
                $feed[$w[0] . '|' . $w[1] . '|' . $w[2]][$w[3]] = $row['id'];
            }
            if ($row['side'] === 'winners') {
                $l = $this->elimLoserDest($L, $row['round'], $row['match']);
                if ($l !== null) {
                    $feed[$l[0] . '|' . $l[1] . '|' . $l[2]][$l[3]] = $row['id'];
                }
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $key     = $row['side'] . '|' . $row['round'] . '|' . $row['match'];
            $inTree  = in_array($row['side'], ['winners', 'losers'], true)
                || ($row['side'] === 'grand-final' && $row['round'] === 1);
            $states  = [];
            foreach ([1, 2] as $slot) {
                $pid = $slot === 1 ? $row['p1'] : $row['p2'];
                if ($pid > 0) {
                    $states[$slot] = 'filled';
                    continue;
                }
                if (!$inTree) {
                    $states[$slot] = 'awaiting';
                    continue;
                }
                $src = $feed[$key][$slot] ?? null;
                if ($src === null) {
                    // No feeder: a seeding bye in winners round 1 (or a malformed row).
                    $states[$slot] = 'bye';
                    continue;
                }
                $s = $rows[$src] ?? null;
                if ($s === null) {
                    $states[$slot] = 'awaiting';
                } elseif ($s['voided']) {
                    $states[$slot] = 'bye';
                } elseif ($s['result'] !== '') {
                    // The feeder is decided yet nobody sits here: it delivered no one
                    // (the loser of a bye). That slot stays empty for good.
                    $states[$slot] = 'bye';
                } else {
                    $states[$slot] = 'awaiting';
                }
            }
            $out[$row['id']] = $states;
        }
        return $out;
    }

    /** Matches of one bracket as rows for elimSlotStates, keyed by match_id, with participant statuses. */
    private function elimRows(int $bracket_id): array
    {
        $r = $this->q("SELECT m.match_id, m.bracket_side, m.round, m.`match`, m.`order`, m.participant_1_id, m.participant_2_id,
				m.result, m.voided, m.auto_resolved, p1.status AS s1, p2.status AS s2
			FROM " . DB_PREFIX . "match m
				LEFT JOIN " . DB_PREFIX . "participant p1 ON p1.participant_id = m.participant_1_id
				LEFT JOIN " . DB_PREFIX . "participant p2 ON p2.participant_id = m.participant_2_id
			WHERE m.bracket_id = $bracket_id
			ORDER BY m.`order`, m.match_id");
        $rows = [];
        if ($r) {
            while ($r->next()) {
                $id = (int)$r->match_id;
                $rows[$id] = [
                    'id'     => $id,
                    'side'   => (string)$r->bracket_side,
                    'round'  => (int)$r->round,
                    'match'  => (int)$r->match,
                    'p1'     => (int)$r->participant_1_id,
                    'p2'     => (int)$r->participant_2_id,
                    'result' => (string)$r->result,
                    'voided' => (int)$r->voided === 1,
                    'auto'   => (int)$r->auto_resolved === 1,
                    's1'     => (string)$r->s1,
                    's2'     => (string)$r->s2,
                ];
            }
        }
        return $rows;
    }

    /**
     * settleElimination($bracket_id, $tournament_id)
     * Brings a single/double-elimination bracket to its settled state after any change:
     *  - a fighter facing a withdrawn/disqualified opponent wins by walkover;
     *  - two withdrawn/disqualified fighters meeting: the match is void, and whoever would have
     *    met its winner advances unopposed;
     *  - a fighter whose other slot can never be filled (seeding bye, void feeder, the loser of a
     *    bye) advances as a bye; a withdrawn fighter in that position is voided instead;
     *  - a match with two dead slots is void.
     * Every match is considered (not only the lowest open one), so byes cascade as soon as their
     * feeders are known, in both brackets. Then the bracket's complete/active status is synced.
     * Runs inside the caller's transaction. Returns null, or an error string.
     */
    private function settleElimination(int $bracket_id, int $tournament_id): ?string
    {
        $bm     = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        $method = ($bm && $bm->next()) ? (string)$bm->method : '';
        if ($method !== 'single' && $method !== 'double') {
            return null;
        }
        $L = $this->elimLayout($bracket_id, $method);
        $inactive = fn (string $s) => !($s === 'active' || $s === '');
        for ($guard = 0; $guard < 2000; $guard++) {
            $rows   = $this->elimRows($bracket_id);
            $states = $this->elimSlotStates($rows, $L);
            $acted  = false;
            foreach ($rows as $id => $row) {
                if ($row['result'] !== '' || $row['voided']) {
                    continue;
                }
                [$a, $b] = [$states[$id][1], $states[$id][2]];
                $action = null;
                if ($a === 'filled' && $b === 'filled') {
                    $n1 = $inactive($row['s1']);
                    $n2 = $inactive($row['s2']);
                    if ($n1 && $n2) {
                        $action = 'void';
                    } elseif ($n1 || $n2) {
                        $action = $n1 ? '2-wins' : '1-wins';
                    }
                } elseif ($a === 'filled' && $b === 'bye') {
                    $action = $inactive($row['s1']) ? 'void' : '1-wins';
                } elseif ($a === 'bye' && $b === 'filled') {
                    $action = $inactive($row['s2']) ? 'void' : '2-wins';
                } elseif ($a === 'bye' && $b === 'bye') {
                    $action = 'void';
                }
                if ($action === null) {
                    continue;
                }
                if ($action === 'void') {
                    $this->q("UPDATE " . DB_PREFIX . "match SET voided = 1 WHERE match_id = $id AND (result IS NULL OR result = '')");
                } else {
                    $this->q("UPDATE " . DB_PREFIX . "match SET result = '$action', auto_resolved = 1
						WHERE match_id = $id AND (result IS NULL OR result = '')");
                    $err = $this->applyAdvancement($bracket_id, $tournament_id, $id);
                    if ($err !== null) {
                        return $err;
                    }
                }
                $acted = true;
                break; // the board changed: rescan from fresh rows
            }
            if (!$acted) {
                break;
            }
        }
        $this->syncElimCompletion($bracket_id);
        return null;
    }

    /**
     * An elimination bracket is complete exactly when no match that is not void is still
     * without a result; otherwise a 'complete' bracket goes back to 'active' (a reactivated
     * fighter or a reset reopened play). Finalized and setup brackets are left alone.
     */
    private function syncElimCompletion(int $bracket_id): void
    {
        $u = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '') AND voided = 0");
        $open = ($u && $u->next()) ? (int)$u->cnt : 0;
        if ($open === 0) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status = 'active'");
        } else {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
        }
    }

    /** Ids of the matches that take this match's winner or loser (elimination tree only). */
    private function elimDependents(array $rows, array $L, int $match_id): array
    {
        $m = $rows[$match_id] ?? null;
        if ($m === null || !in_array($m['side'], ['winners', 'losers'], true)) {
            return [];
        }
        $dests = [$this->elimWinnerDest($L, $m['side'], $m['round'], $m['match'])];
        if ($m['side'] === 'winners') {
            $dests[] = $this->elimLoserDest($L, $m['round'], $m['match']);
        }
        $out = [];
        foreach ($dests as $d) {
            if ($d === null) {
                continue;
            }
            foreach ($rows as $row) {
                if ($row['side'] === $d[0] && $row['round'] === $d[1] && $row['match'] === $d[2]) {
                    $out[] = $row['id'];
                }
            }
        }
        return $out;
    }

    /**
     * Undo the automatic results (byes, walkovers) and voids that sit downstream of a match,
     * deepest first, so the match itself can be reset. A real (fought) downstream result is
     * left alone: resetMatchInternal's downstream guard then refuses with its usual message.
     * settleElimination afterwards re-applies whatever still holds. Returns null or an error.
     */
    private function undoAutoDependents(int $bracket_id, int $tournament_id, array $L, int $match_id, array $request = [], int $depth = 0): ?string
    {
        if ($depth > 64) {
            return 'Cannot reset: the bracket is too deeply linked.';
        }
        $rows = $this->elimRows($bracket_id);
        foreach ($this->elimDependents($rows, $L, $match_id) as $dep) {
            $d = $rows[$dep];
            if ($d['voided']) {
                $err = $this->undoAutoDependents($bracket_id, $tournament_id, $L, $dep, $request, $depth + 1);
                if ($err !== null) {
                    return $err;
                }
                $this->q("UPDATE " . DB_PREFIX . "match SET voided = 0 WHERE match_id = $dep AND (result IS NULL OR result = '')");
                continue;
            }
            if ($d['result'] !== '' && $d['auto']) {
                $err = $this->undoAutoDependents($bracket_id, $tournament_id, $L, $dep, $request, $depth + 1);
                if ($err !== null) {
                    return $err;
                }
                $resp = $this->resetMatchInternal($dep, $tournament_id, $request);
                if (($resp['Status'] ?? 1) != 0) {
                    return (string)($resp['Detail'] ?? $resp['Error'] ?? 'Cannot reset a later automatic result.');
                }
            }
        }
        return null;
    }

    /**
     * applyAdvancement($bracket_id, $tournament_id, $match_id)
     * Runs winner advancement, loser routing/elimination, bracket completion, and
     * Swiss next-round population for a match that ALREADY has a result recorded.
     * Shared by PostMatchResult and resolveEliminationWalkovers so the bracket engine
     * lives in one place. Returns null on success, or an error-message string on a
     * double-elimination routing failure (caller should ROLLBACK and surface it).
     * Assumes it runs inside a transaction managed by the caller.
     */
    private function applyAdvancement($bracket_id, $tournament_id, $match_id)
    {
        $mr = $this->q("SELECT participant_1_id, participant_2_id, round, `match`, bracket_side, result
			FROM " . DB_PREFIX . "match WHERE match_id = $match_id LIMIT 1");
        if (!$mr || !$mr->next()) {
            return null;
        }
        $p1_id        = (int)$mr->participant_1_id;
        $p2_id        = (int)$mr->participant_2_id;
        $round        = (int)$mr->round;
        $match_num    = (int)$mr->match;
        $bracket_side = (string)$mr->bracket_side;
        $result       = (string)$mr->result;

        [$winner_id, $loser_id] = $this->resolveWinnerLoser($result, $p1_id, $p2_id);

        $bm     = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        $method = ($bm && $bm->next()) ? (string)$bm->method : '';
        $isElim = ($method === 'single' || $method === 'double');
        $layout = $isElim ? $this->elimLayout((int)$bracket_id, $method) : null;

        // -- Winner advancement (winners bracket, losers bracket, into the Grand Final) --
        if ($isElim && $winner_id > 0 && in_array($bracket_side, ['winners', 'losers'], true)) {
            $dest = $this->elimWinnerDest($layout, $bracket_side, $round, $match_num);
            if ($dest !== null) {
                [$dSide, $dRound, $dMatch, $dSlot] = $dest;
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_{$dSlot}_id = $winner_id
					WHERE bracket_id = $bracket_id AND bracket_side = '$dSide' AND round = $dRound AND `match` = $dMatch");
            }
        }

        // -- Winners-bracket loser drops into the losers bracket (double elimination) --
        if ($method === 'double' && $loser_id > 0 && $bracket_side === 'winners') {
            $dest = $this->elimLoserDest($layout, $round, $match_num);
            if ($dest !== null) {
                [$dSide, $dRound, $dMatch, $dSlot] = $dest;
                $slot_chk = $this->q("SELECT match_id, result FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND round = $dRound AND `match` = $dMatch AND bracket_side = 'losers'");
                if (!$slot_chk || !$slot_chk->next()) {
                    return "Double-elimination routing error: no losers bracket slot found for round $dRound match $dMatch";
                }
                // Never overwrite an already-resolved LB match: re-recording a reset winners
                // match would otherwise change a played LB match's entrant and dangle its prior
                // occupant. Block with an explicit routing-conflict error instead.
                if ($slot_chk->result !== null && $slot_chk->result !== '') {
                    return "Double-elimination routing conflict: losers bracket round $dRound match $dMatch already has a recorded result. Reset that match before re-recording this one.";
                }
                $this->q("UPDATE " . DB_PREFIX . "match SET participant_{$dSlot}_id = $loser_id
					WHERE bracket_id = $bracket_id AND round = $dRound AND `match` = $dMatch AND bracket_side = 'losers' AND (result IS NULL OR result = '')");
            }
        }

        // -- Grand Final: Second-Chance (LB champ) wins GF1 → mandatory bracket reset --
        // The Grand Final is stored as round 1 with participant_1 = winners-bracket champ,
        // participant_2 = losers-bracket champ. If the LB champ wins GF1 the WB champ has
        // only taken their FIRST loss, so the tournament is NOT over: auto-create the reset
        // match (GF2, round 2, same participants) and clear the WB champ's premature
        // elimination flag. Finalization happens only when GF2 (the true final) is decided.
        $gf_reset = false;
        if ($method === 'double' && $bracket_side === 'grand-final' && $round === 1
            && $loser_id > 0 && $loser_id === $p1_id) {
            $gf_reset = true;
            $exists = $this->q("SELECT match_id FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round = 2 LIMIT 1");
            if (!$exists || !$exists->next()) {
                $maxOrd = $this->q("SELECT MAX(`order`) AS m FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
                $next_order = ($maxOrd && $maxOrd->next() && $maxOrd->m !== null) ? (int)$maxOrd->m + 1 : 1;
                $this->insert_match($bracket_id, $tournament_id, 2, 1, $next_order, $p1_id, $p2_id, 'grand-final');
            }
            // WB champ is still alive for GF2 — undo any prior/premature elimination.
            $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 0 WHERE participant_id = $p1_id");
        }

        // -- Eliminations --
        $shouldEliminate = !$gf_reset && $loser_id > 0 && (
            $method === 'single' ||
            ($method === 'double' && in_array($bracket_side, ['losers', 'grand-final']))
        );
        if ($shouldEliminate) {
            $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 1 WHERE participant_id = $loser_id");
        }

        // Completion. Elimination: complete only when every match that is not void has a
        // result (byes and dead slots are settled to a result or void by settleElimination),
        // so an unplayed final or Grand Final always keeps the bracket open.
        if ($isElim) {
            $this->syncElimCompletion((int)$bracket_id);
        } else {
            $unresolved = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 AND voided = 0");
            if ($unresolved && $unresolved->next() && (int)$unresolved->cnt === 0) {
                $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status != 'finalized' AND method != 'swiss'");
            }
        }

        // Swiss: when all real matches in this round are done, populate the next round's pairings
        if ($method === 'swiss') {
            $this->swissAdvance((int)$bracket_id, (int)$tournament_id, $round);
        }

        return null;
    }

    /**
     * Swiss: once every real match of $round (and before) is decided, pair the next round,
     * and keep going while a freshly paired round holds nothing to fight; complete the
     * bracket when the last round is resolved, or when fewer than two fighters are left to
     * pair (populate_swiss_round then voids the rounds nobody can fight). Runs in the
     * caller's transaction.
     */
    private function swissAdvance(int $bracket_id, int $tournament_id, int $round): void
    {
        // Repair a bye whose win was cleared by an older reset (byes can no longer be reset).
        $this->q("UPDATE " . DB_PREFIX . "match SET result = '1-wins' WHERE bracket_id = $bracket_id AND bracket_side = 'winners'
				AND participant_1_id > 0 AND participant_2_id = 0 AND (result IS NULL OR result = '') AND voided = 0");
        $unresolved_cur = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND round = $round AND voided = 0
				  AND (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0");
        if ($unresolved_cur && $unresolved_cur->next() && (int)$unresolved_cur->cnt === 0) {
            // The last configured round is the highest generated round (generate_swiss
            // creates every round up front: rings, or ceil(log2 N) when rings <= 1).
            // Once it is fully resolved the swiss bracket is complete. Tiebreaker rows sit
            // above the last round and are not rounds to pair.
            $maxR = $this->q("SELECT MAX(round + 0) AS mr FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
            $lastRound = ($maxR && $maxR->next()) ? (int)$maxR->mr : 0;
            // A freshly paired round can hold no real match (withdrawals leave only the
            // bye's auto-win); no result entry would ever re-trigger this check, so keep
            // advancing until a round needs play or the last round is resolved.
            $cur = $round;
            while (true) {
                if ($cur >= $lastRound) {
                    // Complete only when no two-sided match is open in ANY round (an earlier
                    // match reset and not yet re-recorded keeps the bracket live).
                    $open = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
							WHERE bracket_id = $bracket_id AND voided = 0 AND (result IS NULL OR result = '')
							  AND participant_1_id > 0 AND participant_2_id > 0");
                    if ($open && $open->next() && (int)$open->cnt === 0) {
                        $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status != 'finalized'");
                    }
                    break;
                }
                // Pair the next round only once every earlier round is fully resolved.
                $openAny = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
						WHERE bracket_id = $bracket_id AND voided = 0 AND (result IS NULL OR result = '')
						  AND participant_1_id > 0 AND participant_2_id > 0 AND round + 0 <= $cur");
                if (!$openAny || !$openAny->next() || (int)$openAny->cnt > 0) {
                    break;
                }
                $cur++;
                $this->populate_swiss_round($bracket_id, $tournament_id, $cur);
                $nr = $this->q("SELECT
						SUM(CASE WHEN participant_1_id > 0 OR participant_2_id > 0 THEN 1 ELSE 0 END) AS filled,
						SUM(CASE WHEN (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS open
						FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND round = $cur");
                if (!($nr && $nr->next()) || (int)$nr->open > 0) {
                    break;
                }
                if ((int)$nr->filled === 0) {
                    // Nobody could be paired (fewer than two fighters left): the rounds left
                    // were voided, so the bracket is over once nothing else is open.
                    $open = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
							WHERE bracket_id = $bracket_id AND voided = 0 AND (result IS NULL OR result = '')
							  AND participant_1_id > 0 AND participant_2_id > 0");
                    if ($open && $open->next() && (int)$open->cnt === 0) {
                        $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status = 'active'");
                    }
                    break;
                }
            }
        }
    }

    private function bracketMethodOf(int $bracket_id): string
    {
        $r = $this->q("SELECT method FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        return ($r && $r->next()) ? (string)$r->method : '';
    }

    /**
     * swissClearLaterRounds($bracket_id, $round)
     * Swiss pairings after $round were drawn from the standings $round produced. When a
     * result in $round (or earlier) changes, every later round that holds no fought result
     * (only pairings, byes and automatic walkovers) goes back to "awaiting pairing", and is
     * redrawn once the corrected result is in. Unfought tiebreaker rows go too.
     * Returns the round numbers that held pairings (possibly []), or a refusal naming the
     * latest round with a fought result. Runs in the caller's transaction.
     */
    private function swissClearLaterRounds(int $bracket_id, int $round)
    {
        $f = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $round AND voided = 0
			  AND result IS NOT NULL AND result != '' AND auto_resolved = 0
			  AND participant_1_id > 0 AND participant_2_id > 0");
        $fought = ($f && $f->next()) ? (int)$f->r : 0;
        if ($fought > 0) {
            return "Round $fought already has results. Reset the later rounds first (latest round first), then this match.";
        }
        $cleared = [];
        $c = $this->q("SELECT DISTINCT round + 0 AS r FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $round
			  AND (participant_1_id > 0 OR participant_2_id > 0) ORDER BY r");
        while ($c && $c->next()) {
            $cleared[] = (int)$c->r;
        }
        $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = 0, participant_2_id = 0, result = NULL, score = NULL,
				bouts = '', auto_resolved = 0, voided = 0
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $round");
        $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND (result IS NULL OR result = '' OR auto_resolved = 1 OR voided = 1)");
        return $cleared;
    }

    /**
     * ResetMatch($request)
     * Clears a match result and reverses all downstream effects (winner advancement,
     * loser routing, elimination, bracket completion), in one checked transaction.
     * Elimination brackets: automatic results downstream (byes, walkovers) are undone with
     * it and re-applied afterwards; a fought result downstream blocks the reset. Resetting a
     * semifinal removes an unplayed 3rd place match (a played one must be reset first), and
     * resetting Grand Final 1 removes an unplayed reset match (Grand Final 2).
     * Refused for automatic results (a bye or a walkover: change the fighter's status) and
     * for a match with an empty side (a bye has nothing to undo).
     *
     * Request: Token, TournamentId, MatchId
     */
    public function ResetMatch($request)
    {
        if (!$this->can_run_brackets($request)) {
            return NoAuthorization();
        }

        $match_id      = (int)($request['MatchId']      ?? 0);
        $tournament_id = (int)($request['TournamentId'] ?? 0);
        if (!valid_id($match_id) || !valid_id($tournament_id)) {
            return InvalidParameter('MatchId and TournamentId required');
        }

        return $this->tnTransaction($tournament_id, function () use ($match_id, $tournament_id, $request) {
            $mr = $this->q("SELECT m.bracket_id, m.participant_1_id, m.participant_2_id, m.result, m.auto_resolved, m.voided, m.round, m.bracket_side, b.method
				FROM " . DB_PREFIX . "match m JOIN " . DB_PREFIX . "bracket b ON b.bracket_id = m.bracket_id
				WHERE m.match_id = $match_id AND m.tournament_id = $tournament_id");
            if (!$mr || !$mr->next()) {
                return InvalidParameter('Match not found');
            }
            $bracket_id = (int)$mr->bracket_id;
            $method     = (string)$mr->method;
            $mRound     = (int)$mr->round;
            $mSide      = (string)$mr->bracket_side;
            if ((string)$mr->result === '') {
                return InvalidParameter('Match has no result to reset');
            }
            // The same rules GetMatches publishes as ResetBlock, so a refusal never surprises.
            foreach (($this->GetMatches(['BracketId' => $bracket_id])['Detail'] ?? []) as $gm) {
                if ((int)$gm['MatchId'] === $match_id && (string)($gm['ResetBlock'] ?? '') !== '') {
                    return InvalidParameter((string)$gm['ResetBlock']);
                }
            }
            if ($method === 'ironman') {
                return InvalidParameter('An ironman fight is taken back with Undo last fight on its ring.');
            }
            if ((int)$mr->participant_1_id <= 0 || (int)$mr->participant_2_id <= 0) {
                return InvalidParameter('A bye has nothing to reset.');
            }
            if ((int)$mr->auto_resolved === 1) {
                return InvalidParameter('This result was automatic (a fighter withdrew or was disqualified). To undo it, set that fighter back to Active.');
            }

            if ($method === 'single' || $method === 'double') {
                $err = $this->undoAutoDependents($bracket_id, $tournament_id, $this->elimLayout($bracket_id, $method), $match_id, $request);
                if ($err !== null) {
                    return InvalidParameter($err);
                }
            }
            // Swiss: later rounds were paired from this result. Unfought ones are cleared and
            // redrawn once the corrected result is in; a fought later round must be reset first.
            $redrawn = [];
            if ($method === 'swiss' && $mSide === 'winners') {
                $cl = $this->swissClearLaterRounds($bracket_id, $mRound);
                if (is_string($cl)) {
                    return InvalidParameter($cl);
                }
                $redrawn = $cl;
            }

            $resp = $this->resetMatchInternal($match_id, $tournament_id, $request);
            if (!is_array($resp) || (int)($resp['Status'] ?? 1) !== 0) {
                return is_array($resp) ? $resp : InvalidParameter('Cannot reset this match');
            }

            if ($method === 'single' || $method === 'double') {
                $err = $this->settleElimination($bracket_id, $tournament_id);
                if ($err !== null) {
                    return InvalidParameter($err);
                }
            }

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'match_reset', [
                'match_id' => $match_id,
                'redrawn'  => $redrawn,
            ], $request);
            return Success(['MatchId' => $match_id, 'Seq' => $seq, 'RedrawnRounds' => $redrawn]);
        });
    }

    /**
     * TN_LATER_TIEBREAKER when a tiebreaker round after $round has a fought (not automatic,
     * not void) result, else ''. Mirrored by resetInfoForBracket.
     */
    private function laterFoughtTiebreaker(int $bracket_id, int $round): string
    {
        $r = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'
				AND round + 0 > $round AND result IS NOT NULL AND result != '' AND auto_resolved = 0 AND voided = 0");
        return ($r && $r->next() && (int)$r->n > 0) ? self::TN_LATER_TIEBREAKER : '';
    }

    /**
     * Core match-reset logic WITHOUT the can_run_brackets auth gate, run inside the caller's
     * transaction. Callable from ResetMatch (after auth) and from already-authorized internal
     * flows (reactivation, undoing automatic results downstream). The optional $request only
     * carries the Token used by the privileged finalized-bracket re-open path.
     */
    private function resetMatchInternal(int $match_id, int $tournament_id, array $request = [])
    {
        // Load match
        $sql = "SELECT * FROM " . DB_PREFIX . "match WHERE match_id = $match_id AND tournament_id = $tournament_id";
        $r = $this->q($sql);
        if (!$r || !$r->next()) {
            return InvalidParameter('Match not found');
        }

        $bracket_id   = (int)$r->bracket_id;
        $round        = (int)$r->round;
        $match_num    = (int)$r->match;
        $bracket_side = $r->bracket_side;
        $_allowed_sides = ['winners','losers','grand-final','tiebreaker','tiebreaker-3rd',''];
        if (!in_array($bracket_side, $_allowed_sides, true)) {
            $bracket_side = 'winners';
        }
        $result       = $r->result;
        $p1_id        = (int)$r->participant_1_id;
        $p2_id        = (int)$r->participant_2_id;

        if ($result === null || $result === '') {
            return InvalidParameter('Match has no result to reset');
        }

        // Determine winner/loser from current result
        [$winner_id, $loser_id] = $this->resolveWinnerLoser($result, $p1_id, $p2_id);
        // Ties produce [0,0] — reversal logic below is guarded by $winner_id > 0 / $loser_id > 0,
        // so no advancement or elimination is reversed for a tie result.

        $br = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
        if (!$br || !$br->next()) {
            return InvalidParameter('Bracket not found');
        }
        $method = (string)$br->method;
        $isElim = ($method === 'single' || $method === 'double');

        // A *finalized* bracket is only re-opened by a reset through the stronger
        // organizer-level gate (finalize is an explicit, privileged step). The
        // run-brackets gate at the top is not enough on its own — block the reset
        // unless the caller also holds edit authority, and audit the re-open below.
        $wasFinalized = ((string)$br->status === 'finalized');
        if ($wasFinalized && !$this->check_auth($request)) {
            return NoAuthorization();
        }

        // Check: no later-round match on the same bracket_side involving either participant
        // may already be resolved. Scoping to the same bracket_side ensures (e.g.) a WR2
        // reset isn't falsely blocked by an LB2 result — the LB-loser-slot clearing below
        // guards LB matches that the routed loser has not yet played.
        // Round robin: nothing depends on a regular result, so any of them can be corrected.
        // Swiss: ResetMatch has already cleared the unfought later rounds (swissClearLaterRounds).
        // Round robin / Swiss tiebreaker: a later tiebreaker round was drawn from this round's
        // outcome. A fought one must be reset first (latest first); an unfought one is removed
        // (with any automatic forfeits in it), so a stale round can never decide first place.
        $rrTiebreak = ($bracket_side === 'tiebreaker' && ($method === 'round-robin' || $method === 'swiss'));
        if ($rrTiebreak) {
            $later = $this->laterFoughtTiebreaker($bracket_id, $round);
            if ($later !== '') {
                return InvalidParameter($later);
            }
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND round + 0 > $round");
        } elseif (($p1_id > 0 || $p2_id > 0) && !($method === 'round-robin' && $bracket_side === 'winners')) {
            $ids = implode(',', array_filter([$p1_id, $p2_id]));
            $check = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND round > $round AND bracket_side = '$bracket_side'
				  AND (result IS NOT NULL AND result != '') AND voided = 0
				  AND NOT (bracket_side = 'grand-final' AND auto_resolved = 1)
				  AND (participant_1_id IN ($ids) OR participant_2_id IN ($ids))");
            if ($check && $check->next() && (int)$check->cnt > 0) {
                return InvalidParameter('Cannot reset: a downstream match has already been played');
            }
        }

        // Grand Final guard (double-elim): the same-bracket_side check above never sees the
        // cross-side Grand Final that a WR/LB participant was routed into. Resetting an early
        // WR/LB match after either participant already PLAYED the Grand Final would orphan a
        // GF slot. Block the reset unless the reset match IS the Grand Final (handled by the
        // same-side round>round check) so the organizer resets the Grand Final first.
        if ($method === 'double' && $bracket_side !== 'grand-final' && ($p1_id > 0 || $p2_id > 0)) {
            $gfIds = implode(',', array_filter([$p1_id, $p2_id]));
            $gf_chk = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final'
				  AND (result IS NOT NULL AND result != '') AND auto_resolved = 0
				  AND (participant_1_id IN ($gfIds) OR participant_2_id IN ($gfIds))");
            if ($gf_chk && $gf_chk->next() && (int)$gf_chk->cnt > 0) {
                return InvalidParameter('Cannot reset: the Grand Final involving this participant has already been played. Reset the Grand Final first.');
            }
        }

        // Double elimination: the loser of a winners match dropped into the losers bracket. If
        // that losers match has been fought, it must be reset first (automatic results there
        // were already undone by the caller), or re-recording would hit a routing conflict.
        if ($method === 'double' && $bracket_side === 'winners' && $loser_id > 0) {
            $ld = $this->elimLoserDest($this->elimLayout($bracket_id, $method), $round, $match_num);
            if ($ld !== null) {
                $lr = $this->q("SELECT result FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'losers'
					AND round = {$ld[1]} AND `match` = {$ld[2]} AND participant_{$ld[3]}_id = $loser_id");
                if ($lr && $lr->next() && (string)$lr->result !== '') {
                    return InvalidParameter("Cannot reset: the loser already fought in losers round {$ld[1]}. Reset that match first.");
                }
            }
        }

        // Block reset of a regular (winners) match once a tiebreaker round has been played —
        // the tiebreaker must be reset first or its results would be orphaned.
        if ($bracket_side === 'winners') {
            $tb_chk = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND (result IS NOT NULL AND result != '') AND auto_resolved = 0 AND voided = 0");
            if ($tb_chk && $tb_chk->next() && (int)$tb_chk->cnt > 0) {
                return InvalidParameter('Cannot reset — a tiebreaker round has already been played; reset the tiebreaker first.');
            }
            // A pending (unfought) tiebreaker was built on the old result: remove it. The tie
            // is evaluated again once the corrected result is in.
            if ($method === 'round-robin' || $method === 'swiss') {
                $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND (result IS NULL OR result = '' OR auto_resolved = 1 OR voided = 1)");
            }
        }
        // Any correction re-opens the question of joint winners: offer the tiebreaker again.
        if ($method === 'round-robin' || $method === 'swiss') {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET tiebreaker_declined = 0 WHERE bracket_id = $bracket_id");
        }

        // Single elimination: a semifinal decides who meets in the 3rd place match. Resetting
        // one removes an unplayed 3rd place match (it is offered again once both semifinals
        // have results); a played one must be reset first, or it would keep the old pairing.
        if ($method === 'single' && $bracket_side === 'winners') {
            $mx = $this->q("SELECT MAX(round + 0) AS r FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
            $maxRound = ($mx && $mx->next()) ? (int)$mx->r : 0;
            if ($maxRound >= 2 && $round === $maxRound - 1) {
                $t3 = $this->q("SELECT match_id, result, auto_resolved FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker-3rd'");
                $t3Ids = [];
                while ($t3 && $t3->next()) {
                    // An automatic 3rd place result (a semifinal loser withdrew) was never fought.
                    if ((string)$t3->result !== '' && (int)$t3->auto_resolved !== 1) {
                        return InvalidParameter('Reset the 3rd place match first: it was fought between the old semifinal losers.');
                    }
                    $t3Ids[] = (int)$t3->match_id;
                }
                if ($t3Ids) {
                    $this->q("DELETE FROM " . DB_PREFIX . "match WHERE match_id IN (" . implode(',', $t3Ids) . ") AND (result IS NULL OR result = '' OR auto_resolved = 1)");
                }
            }
        }

        // Double elimination: Grand Final 1 created the reset match (Grand Final 2) when the
        // losers-bracket champion won it. Correcting Grand Final 1 removes that reset match if it
        // has not been fought, or was settled automatically (a fought one is caught by the downstream guard above).
        if ($method === 'double' && $bracket_side === 'grand-final' && $round === 1) {
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round > 1 AND (result IS NULL OR result = '' OR auto_resolved = 1)");
        }

        // Clear match result; a re-fought result is never automatic.
        $this->q("UPDATE " . DB_PREFIX . "match SET result = NULL, score = NULL, bouts = '', auto_resolved = 0 WHERE match_id = $match_id");

        // ── Reverse winner advancement and loser routing (elimination tree) ──────
        if ($isElim && in_array($bracket_side, ['winners', 'losers'], true)) {
            $layout = $this->elimLayout($bracket_id, $method);
            if ($winner_id > 0) {
                $dest = $this->elimWinnerDest($layout, $bracket_side, $round, $match_num);
                if ($dest !== null) {
                    [$dSide, $dRound, $dMatch, $dSlot] = $dest;
                    $this->q("UPDATE " . DB_PREFIX . "match SET participant_{$dSlot}_id = 0
						WHERE bracket_id = $bracket_id AND bracket_side = '$dSide' AND round = $dRound AND `match` = $dMatch
						  AND participant_{$dSlot}_id = $winner_id AND (result IS NULL OR result = '')");
                }
            }
            if ($method === 'double' && $loser_id > 0 && $bracket_side === 'winners') {
                $dest = $this->elimLoserDest($layout, $round, $match_num);
                if ($dest !== null) {
                    [$dSide, $dRound, $dMatch, $dSlot] = $dest;
                    $this->q("UPDATE " . DB_PREFIX . "match SET participant_{$dSlot}_id = 0
						WHERE bracket_id = $bracket_id AND bracket_side = '$dSide' AND round = $dRound AND `match` = $dMatch
						  AND participant_{$dSlot}_id = $loser_id AND (result IS NULL OR result = '')");
                }
            }
        }

        // ── Reverse eliminations ─────────────────────────────────────────────────
        if ($method === 'double' && $loser_id > 0 && ($bracket_side === 'losers' || $bracket_side === 'grand-final')) {
            $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 0 WHERE participant_id = $loser_id");
        }

        if ($method === 'single' && $loser_id > 0 && $bracket_side === 'winners') {
            $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 0 WHERE participant_id = $loser_id");
        }

        // Reopen bracket if it was marked complete/finalized. A finalized re-open is a
        // privileged, audited action (auth already enforced above); a plain 'complete'
        // bracket reopens silently under the run-brackets gate. Same transaction as the reset.
        if ($wasFinalized) {
            // Derived id: ResetMatch emits match_reset with the request's own ActionId
            // right after this, and the (tournament_id, action_id) unique key would
            // otherwise drop that second row while its seq was already consumed. The
            // client treats '<id>:reopen' as its own action (tnIsOwnAction).
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'finalized'");
            $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_reopened', [
                'bracket_id' => $bracket_id,
                'match_id'   => $match_id,
            ], $request, 'reopen');
        } else {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
        }

        return Success($match_id);
    }
}
