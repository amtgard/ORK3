<?php

/** Part of Tournament (class.Tournament.php). Ironman brackets: fights, undo and corrections, rings, and the shared clock. */
trait TournamentIronman
{
    /**
     * RecordIronmanWin($request)
     * Records a single ironman/king-of-the-hill fight directly.
     * No pre-generated matches; each fight is appended live.
     *
     * Request: Token, TournamentId, BracketId, WinnerId, [RingNumber], [LastFightNum, LastFightId], [ActionId]
     */
    public function RecordIronmanWin($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id, true)) {
            return $refusal;
        }
        $winner_id     = (int)($request['WinnerId']     ?? 0);
        // Losses are not tracked in an ironman (owner): no loser is stored, so participant_2_id
        // is always 0 and a LoserId sent by an older screen is ignored.
        // Do NOT clamp the ring here: clamping (min(8,…)) silently mis-attributes rings 9-20
        // to ring 8. Validate against the bracket's ACTUAL configured ring count below instead.
        $ring_number   = max(1, (int)($request['RingNumber']  ?? 1));
        // The ring as the scorer saw it: the number of its latest fight (0 = no fight yet).
        // Optional for older clients. A different latest fight means another scorer recorded
        // this ring meanwhile, so this tap is refused as stale instead of saved twice.
        $seenFight     = (isset($request['LastFightNum']) && $request['LastFightNum'] !== '' && $request['LastFightNum'] !== null)
            ? max(0, (int)$request['LastFightNum']) : null;
        // The same, by the latest fight's match id (0 = none): unlike a fight number it never
        // repeats, so a tap from a screen that missed an undo + re-record is still caught.
        $seenFightId   = (isset($request['LastFightId']) && $request['LastFightId'] !== '' && $request['LastFightId'] !== null)
            ? max(0, (int)$request['LastFightId']) : null;

        if (!valid_id($winner_id)) {
            return InvalidParameter('WinnerId required');
        }
        $action_id = $this->requestActionId($request);

        // One checked transaction per fight (tnTransaction): fights recorded at the same moment
        // on other rings queue on the tournament lock for a few milliseconds, so fight numbers
        // and the denormalized wins/streaks stay consistent and a lost save is reported (and
        // retried) instead of vanishing. Participant rows are updated in ascending id order.
        $seq = 0;
        $fight_num = 0;
        $win_total = 0;
        $win_streak = 0;
        $dethroned = 0;
        $prev_king = 0;
        $fight_id = 0;
        $out = $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id, $winner_id, $ring_number, $seenFight, $seenFightId, $action_id, &$seq, &$fight_num, &$fight_id, &$win_total, &$win_streak, &$dethroned, &$prev_king) {
            // Recording is only open while the bracket runs: never on a finished bracket (the
            // organizer reopens it first), and setup needs two fighters to fight.
            // A retried request (same ActionId, e.g. after a client timeout when the server had
            // in fact saved) returns the fight already recorded instead of a second win.
            if ($action_id !== null) {
                $dup = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id AND action_id = :aid AND type = 'ironman_win'", [':aid' => $action_id]);
                if ($dup && $dup->next()) {
                    $pl = json_decode((string)$dup->payload, true) ?: [];
                    $fight_num = (int)($pl['fight_num'] ?? 0);
                    $fight_id  = (int)($pl['match_id'] ?? 0);
                    // Saved, but since taken back with Undo last fight (on any device)?
                    $ex = $fight_id > 0
                        ? $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE match_id = $fight_id AND bracket_id = $bracket_id")
                        : $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND `order` = $fight_num
								AND ring_number = " . (int)($pl['ring'] ?? $ring_number) . " AND participant_1_id = " . (int)($pl['winner_id'] ?? $winner_id));
                    if (!($ex && $ex->next())) {
                        $st = $this->staleMatch('Fight #' . $fight_num . ' was saved, then undone (Undo last fight, perhaps on another device). Nothing was recorded again: check ring '
                            . (int)($pl['ring'] ?? $ring_number) . ', and record the fight again if it stands.');
                        $st['RingFightNum'] = $fight_num;
                        $st['Undone'] = true;
                        return $st;
                    }
                    $seq = -1;
                    return Success(true);
                }
            }
            // Everything below is read under the tournament lock: a finalize, a withdrawal or a
            // clock change may have landed since the scorer tapped.
            $bs = $this->q("SELECT method, status, rings, duration_minutes FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$bs || !$bs->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$bs->method !== 'ironman') {
                return InvalidParameter('Only an ironman bracket records fights this way.');
            }
            $bstatus = (string)$bs->status;
            $bdur = (int)$bs->duration_minutes;
            if ($ring_number > max(1, (int)$bs->rings)) {
                return InvalidParameter('RingNumber exceeds bracket ring count');
            }
            $vp = $this->q("SELECT status FROM " . DB_PREFIX . "participant WHERE participant_id = $winner_id AND bracket_id = $bracket_id");
            if (!$vp || !$vp->next()) {
                return InvalidParameter('WinnerId is not a participant in this bracket');
            }
            if (!in_array((string)$vp->status, ['active', ''], true)) {
                return InvalidParameter('This fighter is ' . (string)$vp->status . ' and cannot record wins. Set them back to Active first.');
            }
            if (in_array($bstatus, ['complete', 'finalized'], true)) {
                return InvalidParameter('This bracket is finalized. Reopen it to record more fights.');
            }
            $clock = $bdur > 0 ? ($this->ironmanTimerStates((int)$tournament_id, [$bracket_id])[$bracket_id] ?? []) : [];
            if (($clock['state'] ?? '') === 'paused') {
                return InvalidParameter('The timer is paused. Resume it to record fights.');
            }
            if (($clock['state'] ?? '') === 'running' && !empty($clock['since'])) {
                $ran = (int)($clock['elapsed'] ?? 0) + time() - (int)$clock['since'];
                if ($ran > (int)($clock['duration'] ?? 0) + self::IRONMAN_TIME_UP_GRACE) {
                    return InvalidParameter('Time is up, so this fight was not recorded. An organizer can add time to keep fighting.');
                }
            }
            $pc = $this->q("SELECT COUNT(*) AS n FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id AND status IN ('active','')");
            if (!($pc && $pc->next() && (int)$pc->n >= 2)) {
                return InvalidParameter('An ironman needs at least two active fighters.');
            }
            if ($seenFight !== null || $seenFightId !== null) {
                $lf = $this->q("SELECT `order` AS ord, match_id FROM " . DB_PREFIX . "match
						WHERE bracket_id = $bracket_id AND ring_number = $ring_number AND voided = 0 AND result IS NOT NULL AND result != ''
						ORDER BY `order` DESC, match_id DESC LIMIT 1");
                $latest = 0;
                $latestId = 0;
                if ($lf && $lf->next()) {
                    $latest = (int)$lf->ord;
                    $latestId = (int)$lf->match_id;
                }
                if (($seenFight !== null && $latest !== $seenFight) || ($seenFightId !== null && $latestId !== $seenFightId)) {
                    $st = $this->staleMatch($latest > 0
                        ? 'Another scorer just recorded ring ' . $ring_number . ' (fight #' . $latest . '). Check who holds it, then record again.'
                        : 'Another scorer just changed ring ' . $ring_number . ' (its fights were undone). Check who holds it, then record again.');
                    $st['RingFightNum'] = $latest;
                    $st['RingFightId'] = $latestId;
                    return $st;
                }
            }
            // A fighter holding one ring cannot win a fight in another at the same time.
            $kings = $this->ironmanRingKings($bracket_id);
            foreach ($kings as $kRing => $kPid) {
                if ($kPid === $winner_id && $kRing !== $ring_number) {
                    return InvalidParameter('This fighter is holding ring ' . $kRing . '. Record their fights there.');
                }
            }
            $cnt_r     = $this->q("SELECT COALESCE(MAX(`order`),0)+1 AS next_ord FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
            $fight_num = ($cnt_r && $cnt_r->next()) ? (int)$cnt_r->next_ord : 1;

            // Previous king of this ring = its holder (ironmanReplay: the last winner there,
            // unless they left it). A different winner now dethrones them, ending that
            // fighter's current streak (their best streak stays).
            $prev_king = $kings[$ring_number] ?? 0;
            $dethroned = ($prev_king > 0 && $prev_king !== $winner_id) ? $prev_king : 0;

            $this->q("INSERT INTO " . DB_PREFIX . "match
				(tournament_id, bracket_id, round, `match`, `order`, participant_1_id, participant_2_id, bracket_side, result, ring_number, resolution_order, created)
				VALUES ($tournament_id, $bracket_id, 1, $fight_num, $fight_num, $winner_id, 0, 'winners', '1-wins', $ring_number, $fight_num, NOW())");

            $winnerSql = "UPDATE " . DB_PREFIX . "participant
				SET im_wins = im_wins + 1, im_current_streak = im_current_streak + 1,
				    im_max_streak = GREATEST(im_max_streak, im_current_streak)
				WHERE participant_id = $winner_id";
            $dethroneSql = $dethroned > 0
                ? "UPDATE " . DB_PREFIX . "participant SET im_current_streak = 0 WHERE participant_id = $dethroned"
                : null;
            // Update in ascending participant_id order to avoid deadlocks.
            if ($dethroneSql !== null && $dethroned < $winner_id) {
                $this->q($dethroneSql);
                $this->q($winnerSql);
            } else {
                $this->q($winnerSql);
                if ($dethroneSql !== null) {
                    $this->q($dethroneSql);
                }
            }

            $fi = $this->q("SELECT match_id FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id AND `order` = $fight_num AND ring_number = $ring_number
					AND participant_1_id = $winner_id ORDER BY match_id DESC LIMIT 1");
            $fight_id = ($fi && $fi->next()) ? (int)$fi->match_id : 0;

            $ws = $this->q("SELECT im_wins, im_current_streak FROM " . DB_PREFIX . "participant WHERE participant_id = $winner_id");
            $win_total = 0;
            $win_streak = 0;
            if ($ws && $ws->next()) {
                $win_total = (int)$ws->im_wins;
                $win_streak = (int)$ws->im_current_streak;
            }

            // A fight has now been recorded, so the bracket is under way — flip it out of
            // setup. Guarded so a bracket already 'active'/'complete'/'paused' is untouched.
            $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $bracket_id AND status IN ('setup','')");

            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_win', [
                'winner_id' => $winner_id,
                'fight_num' => $fight_num,
                'ring'      => $ring_number,
                'match_id'  => $fight_id,
            ], $request);

            return Success(true);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        if ($seq === -1) {
            // Same ActionId seen before: that fight is already saved; nothing new was written.
            return Success(['FightNum' => $fight_num, 'FightId' => $fight_id, 'WinnerId' => $winner_id, 'RingNumber' => $ring_number, 'Duplicate' => 1, 'Seq' => 0]);
        }

        return Success([
            'FightNum'     => $fight_num,
            'FightId'      => $fight_id,
            'WinnerId'     => $winner_id,
            'WinnerWins'   => $win_total,
            'WinnerStreak' => $win_streak,
            'DethronedId'  => $dethroned,
            'KingChanged'  => ($prev_king !== $winner_id) ? 1 : 0,
            'RingNumber'   => $ring_number,
            'Seq'          => $seq,
        ]);
    }

    /**
     * RecomputeIronmanStats($bracket_id)
     * Authoritatively rebuilds the denormalized im_wins / im_current_streak / im_max_streak
     * columns for every participant in an Ironman bracket by replaying ork_match
     * (ironmanReplay: the same rules RecordIronmanWin applies one fight at a time). This is
     * the self-heal path, and the one undo, "change winner" and a vacated ring use.
     * Only rows whose stored values differ are written. Returns
     * [participant_id => ['wins'=>int, 'current'=>int, 'max'=>int]].
     */
    private function RecomputeIronmanStats($bracket_id)
    {
        $bracket_id = (int)$bracket_id;
        $stats = $this->ironmanReplay($bracket_id)['stats'];

        // Persist, self-healing only rows that drifted. Load current stored values first so we
        // touch the minimum number of rows (and never zero-out a participant with no fights unless
        // they actually carry stale non-zero stats).
        $cur = $this->q("SELECT participant_id, im_wins, im_current_streak, im_max_streak
			FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id");
        if ($cur) {
            while ($cur->next()) {
                $pid = (int)$cur->participant_id;
                $want = $stats[$pid] ?? ['wins' => 0, 'current' => 0, 'max' => 0];
                $stats[$pid] = $want; // ensure the returned map covers every participant
                if ((int)$cur->im_wins === $want['wins']
                    && (int)$cur->im_current_streak === $want['current']
                    && (int)$cur->im_max_streak === $want['max']) {
                    continue;
                }
                $this->q("UPDATE " . DB_PREFIX . "participant
					SET im_wins = " . (int)$want['wins'] . ", im_current_streak = " . (int)$want['current'] . ", im_max_streak = " . (int)$want['max'] . "
					WHERE participant_id = $pid");
            }
        }
        return $stats;
    }

    /**
     * Replays an ironman bracket's fights in recorded order (`order`, match_id). Rules (owner),
     * the same ones RecordIronmanWin applies one fight at a time:
     *  - each win adds to the winner's wins and current streak (best streak follows);
     *  - a current streak ends when another fighter beats the holder in that ring, and on
     *    withdrawal or disqualification; the best streak is never reduced. Losses are not
     *    tracked: a loser stored by an older version is ignored;
     *  - a fighter out before the log begins (first logged change is a return, or nothing logged
     *    and withdrawn / disqualified now: before the start or before the last Erase) is out
     *    from the first fight;
     *  - status changes are replayed where they happened in the log (ironmanStatusLog): a
     *    fighter withdrawn or disqualified leaves the ring they hold (nobody holds it until
     *    its next fight). Set Active again they join the line: no ring is given back;
     *  - a fight won by a fighter who was out at that point in the log (a Change winner that
     *    names them) counts for them, then they leave the ring as at a withdrawal;
     *  - a fighter who wins on another ring no longer holds the old one (old data only:
     *    recording refuses it).
     * $override [match_id => winner id] replays a proposed "change winner" without saving it.
     * Returns ['stats' => [pid => ['wins','current','max']], 'kings' => [ring => pid],
     *          'clashes' => [match_id => other ring the winner held at that moment]].
     */
    private function ironmanReplay(int $bracket_id, array $override = []): array
    {
        $log = $this->ironmanStatusLog($bracket_id); // [[after_id, pid, out], ...] in order
        $vi = 0;
        $stats = [];
        $kings = [];
        $clashes = [];
        $out = []; // pid => true while withdrawn / disqualified at this point of the log
        // Out from the start: a fighter whose first logged change is a return was out before it;
        // one with nothing logged (withdrawn before the start, or before the last Erase) is out
        // if their status says so now.
        $first = [];
        foreach ($log as [, $lp, $lo]) {
            $first[$lp] ??= $lo;
        }
        $sr = $this->q("SELECT participant_id, status FROM " . DB_PREFIX . "participant WHERE bracket_id = $bracket_id");
        while ($sr && $sr->next()) {
            $sp = (int)$sr->participant_id;
            if (isset($first[$sp]) ? $first[$sp] === 0 : in_array((string)$sr->status, ['withdrawn', 'disqualified'], true)) {
                $out[$sp] = true;
            }
        }
        $leave = function (int $pid) use (&$kings, &$stats) {
            $ring = array_search($pid, $kings, true);
            if ($ring !== false) {
                unset($kings[$ring]);
            }
            if (isset($stats[$pid])) {
                $stats[$pid]['current'] = 0;
            }
        };
        // Status changes apply in the order they happened, each once every fight recorded
        // before it is replayed: before the first fight with a higher match id (ids only grow,
        // and a fight recorded later always replays after every fight that existed then).
        $applyStatus = function (?int $beforeId) use (&$vi, $log, &$out, $leave) {
            while ($vi < count($log) && ($beforeId === null || $log[$vi][0] < $beforeId)) {
                [, $pid, $isOut] = $log[$vi++];
                if ($isOut) {
                    $out[$pid] = true;
                    $leave($pid);
                } else {
                    unset($out[$pid]);
                }
            }
        };
        $mr = $this->q("SELECT match_id, `order` AS ord, participant_1_id, ring_number FROM " . DB_PREFIX . "match
			WHERE bracket_id = $bracket_id AND bracket_side = 'winners' AND result = '1-wins' AND voided = 0
			ORDER BY `order` ASC, match_id ASC");
        while ($mr && $mr->next()) {
            $mid    = (int)$mr->match_id;
            $winner = (int)($override[$mid] ?? $mr->participant_1_id);
            $ring   = max(1, (int)$mr->ring_number);
            $applyStatus($mid);
            if ($winner <= 0) {
                continue;
            }
            $holder = $kings[$ring] ?? 0;
            foreach ($kings as $kRing => $kPid) {
                if ($kPid === $winner && $kRing !== $ring) {
                    $clashes[$mid] = $kRing;
                    unset($kings[$kRing]);
                }
            }
            if (!isset($stats[$winner])) {
                $stats[$winner] = ['wins' => 0, 'current' => 0, 'max' => 0];
            }
            $stats[$winner]['wins']++;
            $stats[$winner]['current']++;
            if ($stats[$winner]['current'] > $stats[$winner]['max']) {
                $stats[$winner]['max'] = $stats[$winner]['current'];
            }
            if ($holder > 0 && $holder !== $winner && isset($stats[$holder])) {
                $stats[$holder]['current'] = 0;
            }
            $kings[$ring] = $winner;
            if (isset($out[$winner])) {
                $leave($winner);
            }
        }
        $applyStatus(null);
        return ['stats' => $stats, 'kings' => $kings, 'clashes' => $clashes];
    }

    /**
     * Status changes of a running ironman, placed in the fight log, from the participant_status
     * change log: [[after_id, participant_id, out (1 = withdrawn/disqualified, 0 = active)]],
     * in the order they happened. after_id is the bracket's highest match id at the time (a
     * fight recorded later always has a higher id). Changes logged before this existed (no
     * after_id) and before the latest Erase (matches_cleared) are ignored.
     */
    private function ironmanStatusLog(int $bracket_id): array
    {
        $out = [];
        $r = $this->q("SELECT type, payload FROM " . DB_PREFIX . "tournament_event
			WHERE tournament_id = (SELECT tournament_id FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id)
			  AND bracket_id = $bracket_id AND type IN ('participant_status', 'matches_cleared')
			ORDER BY seq ASC, event_id ASC");
        while ($r && $r->next()) {
            if ((string)$r->type === 'matches_cleared') {
                $out = [];
                continue;
            }
            $pl = json_decode((string)$r->payload, true);
            if (!is_array($pl) || !isset($pl['im_after_id'])) {
                continue;
            }
            $out[] = [(int)$pl['im_after_id'], (int)($pl['participant_id'] ?? 0), ((string)($pl['status'] ?? '') === 'active') ? 0 : 1];
        }
        // Kept in the order they happened (not sorted): after an undo a later change can carry a
        // lower after_id, and every fight between the two ids was undone, so it waits harmlessly.
        return $out;
    }

    /**
     * Where a status change of a running ironman sits in its fight log (an extra field of the
     * participant_status event, inside the caller's transaction): the bracket's highest match
     * id now. The replay decides what it does (ironmanReplay).
     */
    private function ironmanStatusAnchor(int $bracket_id): array
    {
        $r = $this->q("SELECT MAX(match_id) AS mid FROM " . DB_PREFIX . "match WHERE bracket_id = $bracket_id");
        return ['im_after_id' => ($r && $r->next()) ? (int)$r->mid : 0];
    }

    /** Current holder of each ring of an ironman bracket: [ring_number => participant_id]. */
    private function ironmanRingKings(int $bracket_id): array
    {
        return $this->ironmanReplay($bracket_id)['kings'];
    }

    /** Status changes placed in the fight log, for the client's replay: [{AfterId, ParticipantId, Out}]. */
    private function ironmanStatusLogList(int $bracket_id): array
    {
        return array_map(fn ($o) => ['AfterId' => $o[0], 'ParticipantId' => $o[1], 'Out' => $o[2]], $this->ironmanStatusLog($bracket_id));
    }

    /**
     * Stored clock of each listed ironman bracket: [bracket_id => ['state' => idle|running|
     * paused|ended, 'duration' => seconds incl. added time, 'elapsed' => seconds run before
     * the current run, 'since' => unix start of the current run (running only)]]. Brackets
     * whose clock was never touched are absent.
     */
    private function ironmanTimerStates(int $tournament_id, array $bracket_ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $bracket_ids), fn ($b) => $b > 0));
        if (!$ids) {
            return [];
        }
        $out = [];
        $r = $this->q("SELECT bracket_id, payload FROM " . DB_PREFIX . "tournament_event
			WHERE tournament_id = " . (int)$tournament_id . " AND type = 'ironman_timer' AND bracket_id IN (" . implode(',', $ids) . ")
			ORDER BY seq ASC, event_id ASC");
        while ($r && $r->next()) {
            $p = json_decode((string)$r->payload, true);
            if (is_array($p) && isset($p['state'])) {
                $out[(int)$r->bracket_id] = $p;
            }
        }
        return $out;
    }

    /**
     * An ironman's time limit was edited (inside UpdateBracket's transaction). An idle clock
     * simply shows the new limit. Otherwise: no limit before or after = the clock goes back
     * to idle (a run from before the limit was turned off never comes back, already expired);
     * a new limit keeps the run and any added time, and is refused if the clock has already
     * run that long. An ended clock (a reopened bracket) with time left becomes paused.
     * Returns an error message or null.
     */
    private function ironmanClockForNewLimit(int $tournament_id, int $bracket_id, int $oldMin, int $newMin, $request): ?string
    {
        $st = $this->ironmanTimerStates($tournament_id, [$bracket_id])[$bracket_id] ?? null;
        if (!$st || ($st['state'] ?? 'idle') === 'idle') {
            return null;
        }
        if ($oldMin <= 0 || $newMin <= 0) {
            $new = ['state' => 'idle', 'duration' => $newMin * 60, 'elapsed' => 0, 'since' => null];
        } else {
            $el = (int)($st['elapsed'] ?? 0);
            if ($st['state'] === 'running' && !empty($st['since'])) {
                $el += max(0, time() - (int)$st['since']);
            }
            $added = max(0, (int)($st['duration'] ?? 0) - $oldMin * 60);
            $dur = $newMin * 60 + $added;
            if ($dur <= $el) {
                if ($st['state'] === 'ended') {
                    return null;
                }
                return 'The clock has already run ' . intdiv($el, 60) . ' min ' . ($el % 60) . ' s, past a limit of ' . $newMin
                    . ' min. Set a longer limit, or use End early to finish.';
            }
            $new = $st;
            $new['duration'] = $dur;
            if ($st['state'] === 'ended') {
                $new = ['state' => 'paused', 'duration' => $dur, 'elapsed' => $el, 'since' => null];
            }
        }
        $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_timer', $new + ['op' => 'limit'], $request, null);
        return null;
    }

    /**
     * Client view of an ironman clock. State idle|running|paused|ended; DurationSeconds
     * includes added time; ElapsedSeconds / RemainingSeconds are as of ServerNow (unix
     * seconds: clients offset their own clock by it); StartedAt = unix start of the current
     * run (running only); Expired = running with no time left (any device may then call
     * the 'expire' op, which finalizes). A paused clock never runs out.
     */
    private function ironmanTimerView(?array $st, int $durationMinutes): array
    {
        $now = time();
        $st = $st ?? ['state' => 'idle', 'duration' => $durationMinutes * 60, 'elapsed' => 0, 'since' => null];
        // An idle clock always shows the bracket's current time limit (it may have been edited).
        $dur = ($st['state'] === 'idle') ? $durationMinutes * 60 : (int)($st['duration'] ?? $durationMinutes * 60);
        $el  = (int)($st['elapsed'] ?? 0);
        if (($st['state'] ?? '') === 'running' && !empty($st['since'])) {
            $el += max(0, $now - (int)$st['since']);
        }
        $el = min($el, $dur);
        return [
            'State'            => (string)$st['state'],
            'DurationSeconds'  => $dur,
            'ElapsedSeconds'   => $el,
            'RemainingSeconds' => max(0, $dur - $el),
            'StartedAt'        => ($st['state'] === 'running') ? (int)$st['since'] : null,
            'ServerNow'        => $now,
            'Expired'          => ($st['state'] === 'running' && $el >= $dur),
        ];
    }

    /**
     * IronmanTimer($request)
     * Runs the shared clock of a timed ironman. Every device reads the same clock from
     * GetBrackets (Timer) and is told about changes by the 'ironman_timer' event.
     * Request: Token, TournamentId, BracketId, Op, [Seconds], [ActionId]. Ops:
     *  - start   idle -> running (bracket must be generated). Running already: no change.
     *  - pause   running -> paused (the clock stops; a paused clock never runs out).
     *  - resume  paused -> running.
     *  - expire  running with no time left -> ended, and the bracket is finalized. Refused
     *            while paused or with time left (the caller's clock was off: refetch).
     *  - addtime (organizer) Seconds 1-3600 (default 60). An ended clock on a reopened
     *            bracket becomes paused with that much time left.
     *  - reset   (organizer) back to idle with the configured duration; fights are kept.
     *  - end     (organizer) End early / Finish: ended, and the bracket is finalized. Also
     *            finishes an ironman without a time limit.
     * start/pause/resume/expire need bracket-runner rights; the rest organizer rights.
     * Returns Success(['Timer' => view, 'Finalized' => bool, 'Seq' => int]).
     */
    public function IronmanTimer($request)
    {
        $op = trim((string)($request['Op'] ?? ''));
        if (!in_array($op, ['start', 'pause', 'resume', 'expire', 'addtime', 'reset', 'end'], true)) {
            return InvalidParameter('Unknown timer action.');
        }
        $organizerOp = in_array($op, ['addtime', 'reset', 'end'], true);
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id, !$organizerOp)) {
            return $refusal;
        }
        $seconds   = (int)($request['Seconds'] ?? 60);
        $seq = 0;
        $view = null;
        $finalized = false;

        $out = $this->tnTransaction($tournament_id, function () use ($request, $op, $bracket_id, $tournament_id, $seconds, &$seq, &$view, &$finalized) {
            $b = $this->q("SELECT method, status, duration_minutes FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next()) {
                return InvalidParameter('Bracket not found');
            }
            if ((string)$b->method !== 'ironman') {
                return InvalidParameter('Only an ironman bracket has a clock.');
            }
            $bstatus = (string)$b->status;
            $durMin  = (int)$b->duration_minutes;
            $st = $this->ironmanTimerStates($tournament_id, [$bracket_id])[$bracket_id]
                ?? ['state' => 'idle', 'duration' => $durMin * 60, 'elapsed' => 0, 'since' => null];
            if ($st['state'] === 'idle') {
                $st['duration'] = $durMin * 60;
            }
            $now = time();
            $runNow = function (array $s) use ($now): int {
                $e = (int)$s['elapsed'] + (($s['state'] === 'running' && !empty($s['since'])) ? max(0, $now - (int)$s['since']) : 0);
                return min($e, (int)$s['duration']);
            };
            $finished = in_array($bstatus, ['complete', 'finalized'], true);
            if ($finished) {
                if ($op === 'expire' || $op === 'end') {
                    $view = $this->ironmanTimerView($st, $durMin);
                    $finalized = true;
                    return Success(true); // already over (another device got there first)
                }
                return InvalidParameter('This bracket is finalized. Reopen it to run the clock again.');
            }
            if (in_array($bstatus, ['setup', ''], true) && $op !== 'reset') {
                return InvalidParameter('Generate the bracket before starting the clock.');
            }
            if ($durMin <= 0 && $op !== 'end') {
                return InvalidParameter('This ironman has no time limit. Use Finish to end it.');
            }

            $new = $st;
            $changed = true;
            switch ($op) {
                case 'start':
                    if ($st['state'] === 'running') {
                        $changed = false;
                    } elseif ($st['state'] !== 'idle') {
                        return InvalidParameter($st['state'] === 'paused' ? 'The clock is paused. Resume it instead.' : 'The clock has ended. Add time or reset it first.');
                    } else {
                        $new = ['state' => 'running', 'duration' => (int)$st['duration'], 'elapsed' => 0, 'since' => $now];
                    }
                    break;
                case 'pause':
                    if ($st['state'] === 'paused') {
                        $changed = false;
                    } elseif ($st['state'] !== 'running') {
                        return InvalidParameter('The clock is not running.');
                    } else {
                        $new = ['state' => 'paused', 'duration' => (int)$st['duration'], 'elapsed' => $runNow($st), 'since' => null];
                    }
                    break;
                case 'resume':
                    if ($st['state'] === 'running') {
                        $changed = false;
                    } elseif ($st['state'] !== 'paused') {
                        return InvalidParameter('The clock is not paused.');
                    } else {
                        $new = ['state' => 'running', 'duration' => (int)$st['duration'], 'elapsed' => (int)$st['elapsed'], 'since' => $now];
                    }
                    break;
                case 'addtime':
                    if ($st['state'] === 'idle') {
                        return InvalidParameter('Start the clock first, or edit the time limit.');
                    }
                    if ($seconds < 1 || $seconds > 3600) {
                        return InvalidParameter('Add between 1 second and 60 minutes.');
                    }
                    $new = $st;
                    $new['duration'] = (int)$st['duration'] + $seconds;
                    if ($st['state'] === 'ended') {
                        $new = ['state' => 'paused', 'duration' => (int)$st['elapsed'] + $seconds, 'elapsed' => (int)$st['elapsed'], 'since' => null];
                    }
                    break;
                case 'reset':
                    $new = ['state' => 'idle', 'duration' => $durMin * 60, 'elapsed' => 0, 'since' => null];
                    break;
                case 'expire':
                    if ($st['state'] === 'paused') {
                        return InvalidParameter('The clock is paused, so time has not run out.');
                    }
                    if ($st['state'] !== 'running' || $runNow($st) < (int)$st['duration'] - 2) {
                        return InvalidParameter('Time is not up yet.');
                    }
                    $new = ['state' => 'ended', 'duration' => (int)$st['duration'], 'elapsed' => (int)$st['duration'], 'since' => null];
                    break;
                case 'end':
                    $new = ['state' => 'ended', 'duration' => (int)$st['duration'], 'elapsed' => $runNow($st), 'since' => null];
                    break;
            }
            $view = $this->ironmanTimerView($new, $durMin);
            if (!$changed) {
                return Success(true);
            }
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_timer', $new + ['op' => $op], $request);
            if ($op === 'expire' || $op === 'end') {
                $this->q("UPDATE " . DB_PREFIX . "bracket SET status = 'finalized' WHERE bracket_id = $bracket_id");
                $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'bracket_finalized', [
                    'bracket_id' => $bracket_id,
                    'waived'     => false,
                    'timer'      => $op,
                ], $request, 'final');
                $finalized = true;
            }
            return Success(true);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        return Success(['Timer' => $view, 'Finalized' => $finalized, 'Seq' => $seq]);
    }

    /**
     * UndoIronmanFight($request)
     * Takes back the latest fight of one ring (a mis-tap): the fight row is removed, wins and
     * streaks are replayed from the fights left, and the ring's holder is whoever won the
     * fight before it. Refused on a finished bracket (reopen it first).
     * Request: Token, TournamentId, BracketId, RingNumber, [FightNum] (the fight the reeve saw
     * as the latest on that ring: if another fight landed since, nothing is undone and the
     * response is Stale), [ActionId] (a retried undo never takes back a second fight).
     * Returns Success(['FightNum','RingNumber','WinnerId','KingId','Seq']).
     */
    public function UndoIronmanFight($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id, true)) {
            return $refusal;
        }
        $ring          = max(1, (int)($request['RingNumber'] ?? 1));
        $seen          = (isset($request['FightNum']) && $request['FightNum'] !== '') ? (int)$request['FightNum'] : null;
        $action_id = $this->requestActionId($request);
        $seq = 0;
        $res = [];
        $out = $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id, $ring, $seen, $action_id, &$seq, &$res) {
            if ($action_id !== null) {
                $dup = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id AND action_id = :aid AND type = 'ironman_undo'", [':aid' => $action_id]);
                if ($dup && $dup->next()) {
                    $pl = json_decode((string)$dup->payload, true) ?: [];
                    $res = ['FightNum' => (int)($pl['fight_num'] ?? 0), 'RingNumber' => $ring, 'WinnerId' => (int)($pl['winner_id'] ?? 0), 'KingId' => (int)($pl['king_id'] ?? 0), 'Duplicate' => 1];
                    return Success(true);
                }
            }
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next() || (string)$b->method !== 'ironman') {
                return InvalidParameter('Not an ironman bracket.');
            }
            if (in_array((string)$b->status, ['complete', 'finalized'], true)) {
                return InvalidParameter('This bracket is finalized. Reopen it to change its fights.');
            }
            $f = $this->q("SELECT match_id, `order` AS ord, participant_1_id FROM " . DB_PREFIX . "match
				WHERE bracket_id = $bracket_id AND ring_number = $ring AND voided = 0 AND result IS NOT NULL AND result != ''
				ORDER BY `order` DESC, match_id DESC LIMIT 1");
            $found = $f && $f->next();
            // The fight the reeve saw is gone and an undo of it is on record (a retry after a
            // lost reply, or another device undid it first): say exactly that.
            if ($seen !== null && $seen > ($found ? (int)$f->ord : 0) && $this->ironmanFightUndone($tournament_id, $bracket_id, $ring, $seen)) {
                return $this->staleMatch('Fight #' . $seen . ' on ring ' . $ring . ' was already undone. Nothing else was taken back.');
            }
            if (!$found) {
                return InvalidParameter('There is no fight on ring ' . $ring . ' to undo.');
            }
            $mid = (int)$f->match_id;
            $fightNum = (int)$f->ord;
            $winner = (int)$f->participant_1_id;
            if ($seen !== null && $seen !== $fightNum) {
                return $this->staleMatch('Another fight was recorded on ring ' . $ring . ' since. Check the fight history and try again.');
            }
            $this->q("DELETE FROM " . DB_PREFIX . "match WHERE match_id = $mid");
            $this->RecomputeIronmanStats($bracket_id);
            $king = $this->ironmanRingKings($bracket_id)[$ring] ?? 0;
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_undo', [
                'ring'      => $ring,
                'fight_num' => $fightNum,
                'winner_id' => $winner,
                'king_id'   => $king,
            ], $request);
            $res = ['FightNum' => $fightNum, 'RingNumber' => $ring, 'WinnerId' => $winner, 'KingId' => $king];
            return Success(true);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        return Success($res + ['Seq' => $seq]);
    }

    /** True when the change log holds an undo of this fight number on this ring. */
    private function ironmanFightUndone(int $tournament_id, int $bracket_id, int $ring, int $fight_num): bool
    {
        $r = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id AND bracket_id = $bracket_id AND type = 'ironman_undo'");
        while ($r && $r->next()) {
            $pl = json_decode((string)$r->payload, true) ?: [];
            if ((int)($pl['ring'] ?? 0) === $ring && (int)($pl['fight_num'] ?? 0) === $fight_num) {
                return true;
            }
        }
        return false;
    }

    /**
     * CorrectIronmanFight($request)
     * "Change winner": fixes who won a past fight where it stands in the log (its number and
     * place are kept), then replays every fighter's wins and streaks. Undo + re-record would
     * put the fight after everything recorded since on the other rings, so streaks would
     * replay in an order that never happened.
     * No loser is kept (losses are not tracked). A withdrawn fighter can be named (they won it
     * before leaving); the replay then leaves their ring open. Refused when the change would have a fighter win
     * on one ring while holding another, on a finished bracket (reopen it first), and as stale
     * when SeenWinnerId (the winner the screen showed) is no longer the recorded one.
     * Request: Token, TournamentId, BracketId, MatchId, WinnerId, [SeenWinnerId], [ActionId].
     * Returns Success(['MatchId','FightNum','RingNumber','WinnerId','OldWinnerId','Seq']).
     */
    public function CorrectIronmanFight($request)
    {
        if ($refusal = $this->refuseBracket($request, $tournament_id, $bracket_id, true)) {
            return $refusal;
        }
        $match_id      = (int)($request['MatchId'] ?? 0);
        $new_winner    = (int)($request['WinnerId'] ?? 0);
        $seen          = (isset($request['SeenWinnerId']) && $request['SeenWinnerId'] !== '' && $request['SeenWinnerId'] !== null)
            ? (int)$request['SeenWinnerId'] : null;
        if (!valid_id($match_id)) {
            return InvalidParameter('MatchId required');
        }
        if (!valid_id($new_winner)) {
            return InvalidParameter('Pick the fighter who won.');
        }
        $action_id = $this->requestActionId($request);
        $seq = 0;
        $res = [];
        $out = $this->tnTransaction($tournament_id, function () use ($request, $bracket_id, $tournament_id, $match_id, $new_winner, $seen, $action_id, &$seq, &$res) {
            if ($action_id !== null) {
                $dup = $this->q("SELECT payload FROM " . DB_PREFIX . "tournament_event WHERE tournament_id = $tournament_id AND action_id = :aid AND type = 'ironman_correct'", [':aid' => $action_id]);
                if ($dup && $dup->next()) {
                    $pl = json_decode((string)$dup->payload, true) ?: [];
                    // A retry only while the change it made still stands: if the fight was
                    // changed again since, this is a new change (the id was reused).
                    $cw = $this->q("SELECT participant_1_id FROM " . DB_PREFIX . "match WHERE match_id = " . (int)($pl['match_id'] ?? 0) . " AND bracket_id = $bracket_id");
                    $stillStands = ($cw && $cw->next() && (int)$cw->participant_1_id === (int)($pl['winner_id'] ?? -1));
                    if ($stillStands && (int)($pl['match_id'] ?? 0) === $match_id && (int)($pl['winner_id'] ?? 0) === $new_winner) {
                        $res = ['MatchId' => (int)($pl['match_id'] ?? 0), 'FightNum' => (int)($pl['fight_num'] ?? 0), 'RingNumber' => (int)($pl['ring'] ?? 0),
                            'WinnerId' => (int)($pl['winner_id'] ?? 0), 'OldWinnerId' => (int)($pl['old_winner_id'] ?? 0), 'Duplicate' => 1];
                        return Success(true);
                    }
                    $action_id = null; // the event log keeps one row per id
                }
            }
            $b = $this->q("SELECT method, status FROM " . DB_PREFIX . "bracket WHERE bracket_id = $bracket_id");
            if (!$b || !$b->next() || (string)$b->method !== 'ironman') {
                return InvalidParameter('Not an ironman bracket.');
            }
            if (in_array((string)$b->status, ['complete', 'finalized'], true)) {
                return InvalidParameter('This bracket is finalized. Reopen it to change its fights.');
            }
            $f = $this->q("SELECT match_id, `order` AS ord, ring_number, participant_1_id FROM " . DB_PREFIX . "match
				WHERE match_id = $match_id AND bracket_id = $bracket_id AND bracket_side = 'winners' AND result = '1-wins' AND voided = 0");
            if (!$f || !$f->next()) {
                return $this->staleMatch('That fight is no longer in the log (it was undone, perhaps on another device). Check the fight history.');
            }
            $order = (int)$f->ord;
            $ring  = max(1, (int)$f->ring_number);
            $old   = (int)$f->participant_1_id;
            if ($seen !== null && $seen !== $old) {
                $st = $this->staleMatch('That fight now shows ' . $this->participantName($old) . ' as the winner (changed on another device). Check it, then try again.');
                $st['WinnerId'] = $old;
                return $st;
            }
            if ($new_winner === $old) {
                return InvalidParameter($this->participantName($old) . ' is already the winner of that fight.');
            }
            $vp = $this->q("SELECT participant_id FROM " . DB_PREFIX . "participant WHERE participant_id = $new_winner AND bracket_id = $bracket_id");
            if (!$vp || !$vp->next()) {
                return InvalidParameter('That fighter is not in this bracket.');
            }
            $before = $this->ironmanReplay($bracket_id);
            $after  = $this->ironmanReplay($bracket_id, [$match_id => $new_winner]);
            $newClash = array_diff_key($after['clashes'], $before['clashes']);
            if ($newClash) {
                $cMid  = (int)array_key_first($newClash);
                $cRow  = $this->q("SELECT participant_1_id, ring_number FROM " . DB_PREFIX . "match WHERE match_id = $cMid");
                $cWho  = ($cRow && $cRow->next()) ? ($cMid === $match_id ? $new_winner : (int)$cRow->participant_1_id) : $new_winner;
                $cRing = ($cMid === $match_id) ? $ring : (int)($cRow->ring_number ?? 0);
                return InvalidParameter('That cannot be right: ' . $this->participantName($cWho) . ' would be holding ring ' . (int)$newClash[$cMid]
                    . ' while winning a fight on ring ' . $cRing . '. Check the fight history of both rings.');
            }
            // No loser is kept (losses are not tracked): one recorded by an older version goes too.
            $this->q("UPDATE " . DB_PREFIX . "match SET participant_1_id = $new_winner, participant_2_id = 0 WHERE match_id = $match_id");
            $this->RecomputeIronmanStats($bracket_id);
            $seq = $this->tnEmitEvent($tournament_id, $bracket_id, 'ironman_correct', [
                'match_id'      => $match_id,
                'fight_num'     => $order,
                'ring'          => $ring,
                'winner_id'     => $new_winner,
                'old_winner_id' => $old,
            ], $request);
            $res = ['MatchId' => $match_id, 'FightNum' => $order, 'RingNumber' => $ring, 'WinnerId' => $new_winner, 'OldWinnerId' => $old];
            return Success(true);
        });
        if ((int)($out['Status'] ?? 1) !== 0) {
            return $out;
        }
        return Success($res + ['Seq' => $seq]);
    }
}
