<?php

/** Part of Tournament (class.Tournament.php). Ending a bracket: Grand Final reset, tiebreakers, joint winners, Finish, Reopen, ending a Swiss early. */
trait TournamentFinish
{
    /**
     * CreateConfirmationMatch($request)
     * In double-elimination, when the Second Chance (LB) winner wins the Grand Final
     * (or the WB champion forfeits it), creates a second Grand Final match so the WB champion
     * has an opportunity to lose twice before being eliminated.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function CreateConfirmationMatch($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }

        return $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id) {
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$b->method !== 'double') {
                return InvalidParameter('Not a double-elimination bracket');
            }
            if ((string)$b->status === 'finalized') {
                return InvalidParameter('This bracket is finalized. Reset the Grand Final to reopen it.');
            }

            $existing = $this->q('SELECT COUNT(*) AS cnt FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'grand-final\' AND round > 1');
            if ($existing && $existing->next() && (int)$existing->cnt > 0) {
                return InvalidParameter('Confirmation match already exists');
            }

            $gfr = $this->q('SELECT * FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'grand-final\' AND round = 1 LIMIT 1');
            if (!$gfr || !$gfr->next()) {
                return InvalidParameter('Grand Final match not found');
            }
            $gf_p1 = (int)$gfr->participant_1_id;
            $gf_p2 = (int)$gfr->participant_2_id;
            [, $gf1Loser] = $this->resolveWinnerLoser((string)$gfr->result, $gf_p1, $gf_p2);
            if ($gf1Loser !== $gf_p1) {
                return InvalidParameter('A rematch needs the Second Chance champion to have won the Grand Final.');
            }
            if (!$gf_p1 || !$gf_p2) {
                return InvalidParameter('Grand Final participants are not fully resolved');
            }

            $this->insert_match($bracket_id, $tournament_id, 2, 1, $this->nextMatchOrder($bracket_id), $gf_p1, $gf_p2, 'grand-final');
            $nr = $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round = 2 LIMIT 1");
            $new_id = ($nr && $nr->next()) ? (int)$nr->match_id : 0;
            if (!valid_id($new_id)) {
                return InvalidParameter('Failed to create match record');
            }

            $this->q('UPDATE ' . DB_PREFIX . 'bracket SET status = \'active\' WHERE bracket_id = ' . $bracket_id);
            $err = $this->settleElimination($bracket_id, $tournament_id);
            if ($err !== null) {
                return InvalidParameter($err);
            }
            $this->tnEmitEvent($tournament_id, $bracket_id, 'tiebreaker_created', [
                'bracket_id' => $bracket_id,
                'match_id'   => $new_id,
                'kind'       => 'grand-final-reset',
            ], $request);
            return Success($new_id);
        });
    }

    /**
     * CreateTiebreakerMatch($request)
     * In single-elimination, when the bracket is complete, creates a 3rd-place
     * tiebreaker match between the two semifinal losers.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function CreateTiebreakerMatch($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }

        // Locked and re-checked inside one transaction: two reeves pressing the banner
        // together create one match; the second is told it already exists.
        return $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id) {
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$b->method !== 'single') {
                return InvalidParameter('Not a single-elimination bracket');
            }
            if ((string)$b->status === 'finalized') {
                return InvalidParameter('This bracket is finalized. Reopen it before adding a 3rd place match.');
            }

            $existing = $this->q('SELECT COUNT(*) AS cnt FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'tiebreaker-3rd\'');
            if ($existing && $existing->next() && (int)$existing->cnt > 0) {
                return InvalidParameter('The 3rd place match already exists.');
            }

            // Find the final round (max winners round)
            $maxRndR = $this->q('SELECT MAX(round + 0) AS r FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'winners\'');
            if (!$maxRndR || !$maxRndR->next()) {
                return InvalidParameter('No matches found');
            }
            $max_round = (int)$maxRndR->r;
            if ($max_round < 2) {
                return InvalidParameter('Not enough rounds for a 3rd place match');
            }
            $semi_round = $max_round - 1;

            // The two semifinals and their losers. A semifinal decided by a bye or left void
            // has no loser, so there is nobody to fight for 3rd.
            $sfR = $this->q(
                'SELECT participant_1_id, participant_2_id, result, voided FROM ' . DB_PREFIX . 'match
				WHERE bracket_id = ' . $bracket_id . ' AND bracket_side = \'winners\' AND round = ' . $semi_round . '
				ORDER BY `match` LIMIT 2'
            );
            $losers = [];
            while ($sfR && $sfR->next()) {
                $p1 = (int)$sfR->participant_1_id;
                $p2 = (int)$sfR->participant_2_id;
                if ((int)$sfR->voided === 1 || (((string)$sfR->result !== '') && (!$p1 || !$p2))) {
                    return InvalidParameter('No 3rd place match: a semifinal was a bye, so it has no loser.');
                }
                if ((string)$sfR->result === '' || !$p1 || !$p2) {
                    return InvalidParameter('Semifinal matches are not fully resolved');
                }
                [, $loser] = $this->resolveWinnerLoser((string)$sfR->result, $p1, $p2);
                if (!valid_id($loser)) {
                    return InvalidParameter('Could not determine a semifinal loser');
                }
                $losers[] = $loser;
            }
            if (count($losers) !== 2) {
                return InvalidParameter('Expected exactly two semifinal losers');
            }
            $in = $this->q('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'participant WHERE participant_id IN (' . implode(',', $losers) . ')
				AND (status IS NULL OR status NOT IN (\'withdrawn\', \'disqualified\'))');
            if ($in && $in->next() && (int)$in->n === 0) {
                return InvalidParameter('No 3rd place match: both semifinal losers are out of the bracket.');
            }

            $this->insert_match($bracket_id, $tournament_id, $max_round, 1, $this->nextMatchOrder($bracket_id), $losers[0], $losers[1], 'tiebreaker-3rd');
            $nr = $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker-3rd' ORDER BY match_id DESC LIMIT 1");
            $new_id = ($nr && $nr->next()) ? (int)$nr->match_id : 0;
            if (!valid_id($new_id)) {
                return InvalidParameter('Failed to create match record');
            }

            // Reopen the bracket for play; a withdrawn semifinal loser forfeits it at once.
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
            $err = $this->settleElimination($bracket_id, $tournament_id);
            if ($err !== null) {
                return InvalidParameter($err);
            }
            $this->tnEmitEvent($tournament_id, $bracket_id, 'tiebreaker_created', [
                'bracket_id' => $bracket_id,
                'match_id'   => $new_id,
                'kind'       => '3rd',
            ], $request);
            return Success($new_id);
        });
    }

    /**
     * CompleteBracket($request)
     * Marks a bracket as finalized — used when the organizer waives the confirmation
     * match and declares the tournament over.
     *
     * Request: Token, TournamentId, BracketId, [WaiveReset] (finish a double elimination with
     * its Grand Final rematch unplayed: Grand Final 1 decides)
     */
    public function CompleteBracket($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        $waive     = !empty($request['WaiveReset']);

        return $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id, $waive) {
            $b = $this->q("SELECT status, method, tiebreaker_declined FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            $bstatus = (string)$b->status;
            $method  = (string)$b->method;
            $jointWinnersAccepted = (int)$b->tiebreaker_declined === 1;
            if ($bstatus === 'finalized') {
                return Success($bracket_id);
            }
            if (in_array($bstatus, ['setup', ''], true)) {
                return InvalidParameter('Generate the bracket before finalizing it.');
            }

            // Elimination: every match that is not void must have a result (an open slot means
            // a fighter is still to come). Other formats: every match with two fighters.
            $isElim = in_array($method, ['single', 'double'], true);
            $openSql = $isElim
                ? "(result IS NULL OR result = '') AND voided = 0"
                : "(result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 AND voided = 0";
            $unresolved = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND $openSql");
            $unresolvedCnt = ($unresolved && $unresolved->next()) ? (int)$unresolved->cnt : 0;

            // When the LB champ wins Grand-Final 1, applyAdvancement auto-creates the reset match
            // (GF2, round 2, grand-final). Normally that must be played. But the organizer may WAIVE
            // the reset and declare the tournament over on the GF1 result. Delete the GF2 row and
            // re-mark the GF1 loser as eliminated so the GF1 result stands, then finalize.
            $didWaive = false;
            if ($waive && $unresolvedCnt > 0) {
                $nonReset = $this->q("SELECT COUNT(*) AS cnt FROM " . DB_PREFIX . "match
					WHERE bracket_id = $bracket_id AND $openSql AND NOT (bracket_side = 'grand-final' AND round = 2)");
                $didWaive = $nonReset && $nonReset->next() && (int)$nonReset->cnt === 0;
            }
            if ($unresolvedCnt > 0 && !$didWaive) {
                return InvalidParameter('Cannot finalize bracket with unresolved matches (' . $unresolvedCnt . ' remaining)');
            }

            // Round robin / Swiss tied for first, joint winners not accepted yet: finishing must
            // not skip that choice. The bracket becomes complete (not finalized) and the reply
            // carries the tie, so the screen shows "Run Tiebreaker / Joint Winners".
            if (($method === 'round-robin' || $method === 'swiss') && !$jointWinnersAccepted) {
                // Standings read the status: complete first, so the tie is the final one.
                $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id");
                $tied = $this->tiedAtRank($bracket_id);
                if (count($tied) >= 2) {
                    $names = array_map(fn ($pid) => $this->participantName($pid), $tied);
                    $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_completed', [
                        'bracket_id' => $bracket_id,
                        'tied'       => $tied,
                    ], $request);
                    return Success(['BracketId' => $bracket_id, 'Status' => 'complete', 'Tied' => $names,
                        'Note' => implode(', ', $names) . ' are tied for first. Choose: run a tiebreaker, or accept joint winners.']);
                }
            }

            if ($didWaive) {
                $gf1 = $this->q("SELECT participant_1_id, participant_2_id, result FROM " . DB_PREFIX . "match
					WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round = 1 AND result IS NOT NULL AND result != '' LIMIT 1");
                if ($gf1 && $gf1->next()) {
                    [, $gf1Loser] = $this->resolveWinnerLoser((string)$gf1->result, (int)$gf1->participant_1_id, (int)$gf1->participant_2_id);
                    if ($gf1Loser > 0) {
                        $this->q("UPDATE " . DB_PREFIX . "participant SET eliminated = 1 WHERE participant_id = $gf1Loser");
                    }
                }
                $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'grand-final' AND round = 2");
            }
            $this->q('UPDATE ' . DB_PREFIX . 'bracket SET status = \'finalized\' WHERE bracket_id = ' . $bracket_id);
            // Ironman finished this way: its shared clock stops too.
            if ($method === 'ironman') {
                $ts = $this->ironmanTimerStates($tournament_id, [$bracket_id])[$bracket_id] ?? null;
                if ($ts !== null && in_array($ts['state'] ?? '', ['running', 'paused'], true)) {
                    $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_timer', [
                        'state' => 'ended', 'duration' => (int)$ts['duration'], 'elapsed' => min(self::ironmanElapsed($ts, time()), (int)$ts['duration']), 'since' => null, 'op' => 'complete',
                    ], $request, 'timer');
                }
            }
            $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_finalized', [
                'bracket_id' => $bracket_id,
                'waived'     => $didWaive,
            ], $request);
            return Success($bracket_id);
        });
    }

    /**
     * ReopenBracket($request)
     * Organizer action: takes a complete or finalized bracket back to 'active' so its
     * results can be corrected (Points: scores and rounds; Ironman: more fights; others: a
     * status change). Keeps every recorded result. Emits 'bracket_reopened'.
     * Request: Token, TournamentId, BracketId, [ActionId]
     */
    public function ReopenBracket($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        return $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id) {
            $st = $this->bracketStatusNow($bracket_id);
            if (!in_array($st, ['complete', 'finalized'], true)) {
                return InvalidParameter('Only a complete or finalized bracket can be reopened.');
            }
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id");
            $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_reopened', [
                'bracket_id' => $bracket_id,
            ], $request);
            return Success($bracket_id);
        });
    }

    /**
     * EndSwissAfterRound($request)
     * Organizer action: a running Swiss stops after the round in play. The last round is the
     * latest paired round that has a fought result; a freshly paired round nobody has fought
     * yet (rounds pair as soon as the one before ends) is dropped, so the event ends after the
     * round just finished. Every later round is removed and the bracket's round count set to
     * the last round. With nothing left to fight it is complete (Finish then records it, or
     * asks about a tie for first); otherwise it completes when the last round is done.
     * Not undone by Reopen: the removed rounds are gone (Re-generate starts again).
     * Request: Token, TournamentId, BracketId, [ActionId]
     * Returns Success(['Round' => last round, 'Status' => bracket status, 'Note' => text]).
     */
    public function EndSwissAfterRound($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        return $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id) {
            $b = $this->q("SELECT method, status, rings FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$b->method !== 'swiss') {
                return InvalidParameter('Only a Swiss bracket can end after a round.');
            }
            $ringsBefore = (int)$b->rings;
            if ((string)$b->status !== 'active') {
                return InvalidParameter(in_array((string)$b->status, ['complete', 'finalized'], true)
                    ? 'Every round of this Swiss is already over.' : 'Generate the draw first.');
            }
            $t = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'");
            if ($t && $t->next() && (int)$t->n > 0) {
                return InvalidParameter('The rounds are already over: a tiebreaker is under way. Play it, then Finish the bracket.');
            }
            $paired = 0;
            $fought = [];
            $rr = $this->q("SELECT round + 0 AS r, participant_1_id AS a, participant_2_id AS b, result, auto_resolved, voided
					FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners'");
            while ($rr && $rr->next()) {
                $r = (int)$rr->r;
                if ((int)$rr->voided === 1) {
                    continue;
                }
                if ((int)$rr->a > 0 || (int)$rr->b > 0) {
                    $paired = max($paired, $r);
                }
                if ((string)$rr->result !== '' && (int)$rr->auto_resolved === 0 && (int)$rr->a > 0 && (int)$rr->b > 0) {
                    $fought[$r] = true;
                }
            }
            if ($paired === 0) {
                return InvalidParameter('No round is paired yet.');
            }
            $last = ($paired > 1 && empty($fought[$paired])) ? $paired - 1 : $paired;
            $removed = $this->q("SELECT COUNT(DISTINCT round + 0) AS n FROM " . DB_PREFIX . "match
					WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $last");
            $removedRounds = ($removed && $removed->next()) ? (int)$removed->n : 0;
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND round + 0 > $last");
            $this->q("UPDATE " . DB_PREFIX . "bracket SET rings = " . max(1, $last) . " WHERE bracket_id = $bracket_id");
            $this->swissSettleStatus($bracket_id);
            $status = $this->bracketStatusNow($bracket_id);
            // rings_before: the rounds the organizer set, restored when the draw is cleared
            // (Re-generate), so a new draw is not cut short by an early end.
            $this->tnEmitEvent($tournament_id, $bracket_id, 'swiss_ended', [
                'bracket_id'   => $bracket_id,
                'round'        => $last,
                'rings_before' => $ringsBefore,
            ], $request);
            $note = 'This Swiss ends after round ' . $last . ($removedRounds > 0 ? ' (' . $removedRounds . ' later round' . ($removedRounds === 1 ? '' : 's') . ' removed)' : '') . '. '
                . ($status === 'complete' ? 'Nothing is left to fight: Finish the bracket to record the final standings.' : 'Finish the matches left in round ' . $last . '; the bracket is then complete.');
            return Success(['Round' => $last, 'Status' => $status, 'Note' => $note]);
        });
    }

    /** Unfought, not void tiebreaker matches of a round robin / Swiss bracket. */
    private function pendingTiebreakers(int $bracket_id): int
    {
        $r = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'
				AND voided = 0 AND (result IS NULL OR result = '')");
        return ($r && $r->next()) ? (int)$r->n : 0;
    }

    /**
     * Participant ids of the placed fighters sharing place $rank in a round robin or Swiss
     * bracket (1 = the tie for first; higher = a tie at a Pools to Brackets cut), in standings
     * order. Every resolved match counts, tiebreaker rounds included. Returns [] when nobody
     * shares that place, or for any other method.
     */
    private function tiedAtRank(int $bracket_id, int $rank = 1): array
    {
        $method = $this->bracketMethodOf($bracket_id);
        if (!in_array($method, ['round-robin', 'swiss'], true)) {
            return [];
        }

        $resp = $this->GetStandings(['BracketId' => $bracket_id]);
        if ($resp['Status'] != 0) {
            return [];
        }
        // GetStandings ranks (shared ranks for fighters level on every key) and marks who is
        // placed; only placed fighters can share a place (the same rule the status-change
        // check applies). Rank 1 = the tie for first; a higher rank = a tie lower down.
        $groups = $this->tiedGroups($resp['Detail'], [], $method, max(1, $rank));
        if (!$groups) {
            return [];
        }
        // Standings order inside the group (seeding order).
        $in = array_flip($groups[0]);
        $tied = [];
        foreach ($resp['Detail'] as $s) {
            if (isset($in[(int)$s['ParticipantId']])) {
                $tied[] = (int)$s['ParticipantId'];
            }
        }
        return $tied;
    }

    /**
     * CreateRoundRobinTiebreaker($request)
     * For a Round Robin bracket where 2+ players are tied at rank 1, generates
     * a mini round-robin among the tied players. Each pair plays one match
     * inheriting the parent bracket's Best-of-N. Tiebreaker matches use
     * bracket_side='tiebreaker' and round = max(round)+1, so cascading
     * tiebreakers stack without any extra schema.
     *
     * Request: Token, TournamentId, BracketId, [ForRank]
     * ForRank (Pools to Brackets): break the tie among the fighters sharing that place, e.g.
     * at a cut line. Allowed on a complete or finalized bracket (it runs again until the
     * tiebreaker is fought) and after joint winners were accepted.
     */
    public function CreateRoundRobinTiebreaker($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }
        // ForRank given (Pools to Brackets): break the tie at that place, even the tie for
        // first after joint winners were accepted, and on a finished bracket.
        $cut       = array_key_exists('ForRank', $request) && (int)$request['ForRank'] >= 1;
        $forRank   = $cut ? (int)$request['ForRank'] : 1;

        // Locked and re-checked in one transaction: two reeves pressing "Yes, Run Tiebreaker"
        // together start one tiebreaker; the second sees the open matches and is refused.
        return $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id, $cut, $forRank) {
            $b = $this->q("SELECT method, status, tiebreaker_declined FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if (!in_array((string)$b->method, ['round-robin', 'swiss'], true)) {
                return InvalidParameter('A tiebreaker round is only for round robin and Swiss brackets.');
            }
            if (!$cut && (int)$b->tiebreaker_declined === 1) {
                return $this->staleMatch('Joint winners were already accepted for this bracket. Reset a match to reopen it first.');
            }
            // Two reeves pressing "Run Tiebreaker" together: the second one is told the truth.
            if ($this->pendingTiebreakers($bracket_id) > 0) {
                return $this->staleMatch('A tiebreaker was already started (perhaps on another device). Play it from Run Tournament.');
            }
            // A tie at a Pools to Brackets cut can be broken on a finished bracket too.
            if ((string)$b->status === 'finalized' && !$cut) {
                return InvalidParameter('This bracket is finalized. Reopen it before running a tiebreaker.');
            }
            if (!in_array((string)$b->status, $cut ? ['complete', 'finalized'] : ['complete'], true)) {
                return InvalidParameter('Finish every match first: a tiebreaker is only for a tie that remains at the end.');
            }

            // All matches must be resolved (no in-progress matches anywhere in the bracket)
            $unresolved = $this->openPairCount($bracket_id);
            if ($unresolved > 0) {
                return InvalidParameter('A tiebreaker is already under way, or ' . $unresolved . ' match(es) are still unresolved.');
            }

            $tied = $this->tiedAtRank($bracket_id, $forRank);
            if (count($tied) < 2) {
                return InvalidParameter(!$cut ? 'No first-place tie to break' : 'Nobody is tied for place ' . $forRank . ' now, so there is no tie to break.');
            }
            // Only active fighters can fight. A withdrawn fighter in the tie forfeits the
            // tiebreaker (their remaining matches count as losses): an automatic loss to each
            // active tied fighter, no row at all against another withdrawn one. With one
            // active fighter left in the tie, they win it outright.
            $act = [];
            $sr = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id AND status IN ('active','')");
            while ($sr && $sr->next()) {
                $act[(int)$sr->participant_id] = true;
            }
            $activeTied = array_values(array_filter($tied, fn ($pid) => isset($act[$pid])));
            if (!$activeTied) {
                return InvalidParameter('Every fighter tied for ' . ($forRank === 1 ? 'first' : 'place ' . $forRank) . ' (' . $this->participantNames($tied)
                    . ') has withdrawn, so no tiebreaker can be fought.' . (!$cut ? ' Accept them as joint winners (No, Joint Winners).' : ''));
            }

            $maxRR = $this->q("SELECT MAX(round + 0) AS r, MAX(`order`) AS o FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
            if (!$maxRR || !$maxRR->next()) {
                return InvalidParameter('No matches found in bracket');
            }
            $next_round = (int)$maxRR->r + 1;
            $next_order = (int)$maxRR->o + 1;

            // One match per pair of tied players; best-of applies at result-recording time.
            $match_num = 1;
            $count = count($tied);
            $playable = 0;
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $ai = isset($act[$tied[$i]]);
                    $aj = isset($act[$tied[$j]]);
                    if (!$ai && !$aj) {
                        continue;
                    }
                    $this->insert_match($bracket_id, $tournament_id, $next_round, $match_num, $next_order, $tied[$i], $tied[$j], 'tiebreaker');
                    if ($ai && $aj) {
                        $playable++;
                    } else {
                        $this->q("UPDATE " . DB_PREFIX . "match SET result = '" . ($ai ? '1-wins' : '2-wins') . "', auto_resolved = 1
								WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' AND round + 0 = $next_round AND `match` = $match_num");
                    }
                    $match_num++;
                    $next_order++;
                }
            }

            // Reopen the bracket so the tiebreaker can be fought; with nothing to fight (one
            // active fighter left in the tie) it is complete again at once.
            // A finalized bracket (a tie lower down) with nothing to fight stays finalized.
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = '" . ($playable > 0 ? 'active' : ((string)$b->status === 'finalized' ? 'finalized' : 'complete')) . "' WHERE bracket_id = $bracket_id");
            $outright = count($activeTied) === 1 ? $this->participantName($activeTied[0]) : '';
            $this->tnEmitEvent($tournament_id, $bracket_id, 'tiebreaker_created', [
                'bracket_id' => $bracket_id,
                'round'      => $next_round,
                'kind'       => 'round-robin',
                'rank'       => $forRank,
                'outright'   => $outright,
            ], $request);
            $withdrawn = array_values(array_filter($tied, fn ($pid) => !isset($act[$pid])));
            $note = '';
            if ($outright !== '') {
                $note = $outright . ' wins ' . ($forRank === 1 ? 'first place' : 'place ' . $forRank) . ' outright: '
                    . $this->participantNames($withdrawn) . ' withdrew, so there is no one left to fight.';
            } elseif ($withdrawn) {
                $note = $this->participantNames($withdrawn) . (count($withdrawn) === 1 ? ' is out and forfeits' : ' are out and forfeit') . ' the tiebreaker.';
            }
            return Success([
                'Round' => $next_round, 'TiedCount' => $count, 'MatchesCreated' => $playable,
                'Outright' => $outright,
                'Note' => $note,
            ]);
        });
    }

    /** Fighter names as a comma-separated list. */
    private function participantNames(array $ids): string
    {
        return implode(', ', array_map(fn ($pid) => $this->participantName($pid), $ids));
    }

    /**
     * DeclineRoundRobinTiebreaker($request)
     * Organizer accepts joint winners. Sets a sticky flag so the banner
     * doesn't re-surface on reload, and finalizes the bracket. The standings
     * function already produces shared rank-1 with next rank skipping, so
     * no rank rewrite is needed here.
     *
     * Request: Token, TournamentId, BracketId
     */
    public function DeclineRoundRobinTiebreaker($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id)) {
            return $refusal;
        }

        return $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id) {
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if (!in_array((string)$b->method, ['round-robin', 'swiss'], true)) {
                return InvalidParameter('Joint winners are only for round robin and Swiss brackets.');
            }
            if ($this->pendingTiebreakers($bracket_id) > 0) {
                return $this->staleMatch('A tiebreaker was already started (perhaps on another device), so joint winners cannot be accepted now. Play the tiebreaker, or reset a match to cancel it.');
            }
            if ((string)$b->status !== 'complete' && (string)$b->status !== 'finalized') {
                return InvalidParameter('Finish every match first: joint winners can only be accepted at the end.');
            }

            // All matches must be resolved before declining
            $unresolved = $this->openPairCount($bracket_id);
            if ($unresolved > 0) {
                return InvalidParameter('Cannot decline tiebreaker with unresolved matches (' . $unresolved . ' remaining)');
            }
            if (count($this->tiedAtRank($bracket_id)) < 2) {
                return InvalidParameter('Nobody is tied for first, so there are no joint winners to accept.');
            }

            $this->q("UPDATE " . DB_PREFIX . "bracket SET tiebreaker_declined = 1, status = 'finalized' WHERE bracket_id = $bracket_id");
            $this->tnEmitEvent($tournament_id, $bracket_id, 'tiebreaker_declined', [
                'bracket_id' => $bracket_id,
            ], $request);
            return Success($bracket_id);
        });
    }

    /**
     * Swiss: complete once nothing is left to fight (no open two-fighter match and no round
     * still waiting for its pairings), else active again. Runs in the caller's transaction.
     */
    private function swissSettleStatus(int $bracket_id): void
    {
        $r = $this->q("SELECT
				SUM(CASE WHEN (result IS NULL OR result = '') AND participant_1_id > 0 AND participant_2_id > 0 THEN 1 ELSE 0 END) AS open,
				SUM(CASE WHEN bracket_side = 'winners' AND participant_1_id = 0 AND participant_2_id = 0 AND (result IS NULL OR result = '') THEN 1 ELSE 0 END) AS unpaired
			FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND voided = 0");
        if (!$r || !$r->next()) {
            return;
        }
        if ((int)$r->open === 0 && (int)$r->unpaired === 0) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status = 'active'");
        } elseif ((int)$r->open > 0) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
        }
    }

    /**
     * After a status change in a running round robin / Swiss bracket (inside the caller's
     * transaction): every tiebreaker round must still be the tie it was drawn for. Replays the
     * tiebreaker rounds in order against the standings as they are now: a round holds while
     * its fighters are exactly one group of placed fighters level on every key (counting only
     * the earlier rounds that still hold): the tie for first, or a tie lower down broken for a
     * Pools to Brackets cut. A round that no longer matches a tied group is stale, and so is
     * every round after it.
     *  - A stale round with a fought result, or any fought tiebreaker while regular matches are
     *    open again (a late return, forfeits taken back): returns the refusal, so the caller's
     *    transaction rolls the status change back. Its points would decide a different tie.
     *  - Otherwise unfought stale rounds (and, with regular matches open, every unfought
     *    tiebreaker) are removed: the tie is put to the organizer again at the finish.
     * Returns null when the change can stand.
     */
    private function settleTiebreakersAfterStatusChange(int $bracket_id, string $method): ?string
    {
        $tr = $this->q("SELECT round + 0 AS rnd, participant_1_id AS a, participant_2_id AS b, result, auto_resolved, voided
				FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker' ORDER BY round + 0, `match`");
        $rounds = [];
        while ($tr && $tr->next()) {
            $rounds[(int)$tr->rnd][] = [(int)$tr->a, (int)$tr->b, (string)$tr->result, (int)$tr->auto_resolved, (int)$tr->voided];
        }
        if (!$rounds) {
            return null;
        }
        $fought = fn (array $m) => $m[2] !== '' && $m[3] === 0 && $m[4] === 0;
        $mainOpen = $this->openPairCount($bracket_id, "AND bracket_side = 'winners'") > 0;

        // The regular record, with no tiebreaker points; earlier valid rounds add theirs.
        $table = $this->recordTable($bracket_id);
        foreach ($table['rows'] as $pid => $row) {
            $table['rows'][$pid]['tb'] = 0;
        }
        $base = [];
        $pr = $this->q("SELECT participant_id, status, withdraw_mode, seed FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id");
        while ($pr && $pr->next()) {
            $base[] = ['ParticipantId' => (int)$pr->participant_id, 'Status' => (string)$pr->status,
                'WithdrawMode' => (string)$pr->withdraw_mode, 'Seed' => (int)$pr->seed];
        }
        $drawn = $this->drawnParticipants($bracket_id);

        $stale = false;
        $staleFought = [];
        $staleRounds = [];
        $anyFought = [];
        foreach ($rounds as $rnd => $ms) {
            $who = [];
            foreach ($ms as $m) {
                foreach ([$m[0], $m[1]] as $x) {
                    if ($x > 0) {
                        $who[$x] = $x;
                    }
                }
                if ($fought($m)) {
                    $anyFought[] = $m;
                }
            }
            sort($who);
            if (!$stale) {
                $rows = $base;
                $this->rankNonElim($rows, $method, $table);
                $stale = !in_array(array_values($who), $this->tiedGroups($rows, $drawn, $method), true);
            }
            if ($stale) {
                $staleRounds[] = $rnd;
                foreach ($ms as $m) {
                    if ($fought($m)) {
                        $staleFought[] = $m;
                    }
                }
                continue;
            }
            // Still the tie it was drawn for: its points count towards the next round's tie.
            foreach ($ms as $m) {
                [$a, $b, $res, , $void] = $m;
                $pts = self::matchPoints($res);
                if ($void || $pts === null || $a <= 0 || $b <= 0 || !isset($table['rows'][$a], $table['rows'][$b])) {
                    continue;
                }
                $table['rows'][$a]['tb'] += $pts[0];
                $table['rows'][$b]['tb'] += $pts[1];
            }
        }

        $blocking = $staleFought ?: ($mainOpen ? $anyFought : []);
        if ($blocking) {
            $pairs = [];
            foreach ($blocking as $m) {
                $pairs[] = $this->participantName($m[0]) . ' v ' . $this->participantName($m[1]);
            }
            $pairs = array_values(array_unique($pairs));
            $why = $staleFought
                ? 'it changes who is tied, so the tiebreaker already fought (' . implode(', ', $pairs) . ') would decide a different tie'
                : 'it reopens regular matches, so the places are not settled until they are fought, and the tiebreaker already fought (' . implode(', ', $pairs) . ') would no longer fit';
            return 'This status change cannot be made yet: ' . $why . '. Reset the tiebreaker results first (Run Tournament, Reset on each tiebreaker match, latest first), then change the status again. Any tie is offered again when the bracket is finished.';
        }
        if ($mainOpen) {
            $this->dropUnfoughtTiebreakers($bracket_id);
        } elseif ($staleRounds) {
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND bracket_side = 'tiebreaker'
					AND round + 0 IN (" . implode(',', array_map('intval', $staleRounds)) . ")");
        }
        return null;
    }

    /** Round robin: complete when no two-fighter match is left to fight, else active again. */
    private function rrSettleStatus(int $bracket_id): void
    {
        if ($this->openPairCount($bracket_id) === 0) {
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'complete' WHERE bracket_id = $bracket_id AND status NOT IN ('finalized','setup')");
        } else {
            // Re-activation may have re-opened matches -> bring a completed bracket back to active.
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status = 'complete'");
        }
    }
}
