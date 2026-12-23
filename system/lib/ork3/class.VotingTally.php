<?php

/**
 * Voting: the counting rules, with no database.
 *
 * tally() takes one race and its counted ballots and returns the outcome.
 *
 * Race:   race_type, voting_mode, allow_none_of_above, nota_counts_as,
 *         majority_denominator, choices[id,label,withdrawn_at,...],
 *         eliminations[{tied:[ids],eliminated:id}] (officer decisions on real
 *         last-place ties), ballots_total, quorum_*, eligible_count.
 * Ballot: ['votes' => [[choice_id, rank, is_abstain, is_nota], ...]].
 *
 * Outcomes: win, pass, fail, tie, no_majority, none_of_above, no_votes,
 * no_candidates, tie_at_elimination, tie_at_final, no_quorum, error.
 */
class VotingTally
{
    /** Choices still in the running (not withdrawn). */
    public static function running(array $choices): array
    {
        return array_values(array_filter($choices, static fn ($c) => empty($c['withdrawn_at'])));
    }

    /**
     * Is this race a Yes/No question? The ONE rule the ballot, the cast check,
     * the count and the results all use: a proposal, or an office with exactly
     * one candidate still running.
     */
    public static function isConfidence(array $race): bool
    {
        if (($race['race_type'] ?? '') === 'yesno') {
            return true;
        }
        return ($race['race_type'] ?? '') === 'position' && count(self::running($race['choices'] ?? [])) === 1;
    }

    public static function isRanked(array $race): bool
    {
        return ($race['race_type'] ?? '') === 'position'
            && ($race['voting_mode'] ?? '') === 'irv'
            && !self::isConfidence($race);
    }

    /** 'confidence' | 'ranked' | 'single' — the shape of ballot this race needs. */
    public static function ballotKind(array $race): string
    {
        if (self::isConfidence($race)) {
            return 'confidence';
        }
        return self::isRanked($race) ? 'ranked' : 'single';
    }

    public static function tally(array $race, array $ballots): array
    {
        if (($race['race_type'] ?? '') !== 'yesno' && count(self::running($race['choices'] ?? [])) === 0) {
            $result = ['outcome' => 'no_candidates', 'winner_choice_id' => null, 'counts' => [], 'tie' => null,
                'abstain' => 0, 'nota' => 0];
        } elseif (self::isConfidence($race)) {
            $result = self::confidence($race, $ballots);
        } elseif ($race['race_type'] === 'multichoice') {
            $result = self::plurality($race, $ballots);
        } else {
            switch ($race['voting_mode']) {
                case 'plurality':
                    $result = self::plurality($race, $ballots);
                    break;
                case 'majority':
                    $result = self::majority($race, $ballots);
                    break;
                case 'irv':
                    $result = self::ranked($race, $ballots);
                    break;
                default:
                    return ['outcome' => 'error', 'error' => 'unknown voting mode'];
            }
        }
        $result['kind'] = self::ballotKind($race);
        // Ballots that left this race empty, so the figures add up to ballots cast.
        if (isset($race['ballots_total'])) {
            $result['blank'] = max(0, (int) $race['ballots_total'] - count($ballots));
        }
        return self::applyQuorum($race, $ballots, $result);
    }

    private static function applyQuorum(array $race, array $ballots, array $result): array
    {
        $count    = (int) ($race['quorum_count'] ?? 0);
        $fraction = (isset($race['quorum_fraction']) && $race['quorum_fraction'] !== null && $race['quorum_fraction'] !== '')
            ? (float) $race['quorum_fraction'] : null;
        if ($count <= 0 && ($fraction === null || $fraction <= 0)) {
            return $result;
        }
        // Turnout is everyone who cast a ballot, including those who left this race blank.
        $turnout  = isset($race['ballots_total']) ? (int) $race['ballots_total'] : count($ballots);
        $eligible = isset($race['eligible_count']) ? (int) $race['eligible_count'] : null;
        $required = max(0, $count);
        if ($fraction !== null && $fraction > 0) {
            if ($eligible === null) {
                $result['quorum'] = ['required' => null, 'turnout' => $turnout, 'evaluable' => false,
                    'met' => null, 'message' => 'quorum not evaluable — eligible roll not frozen'];
                return $result;
            }
            // round() first: 0.07 * 100 is 7.000000000000001 in floating point.
            $required = max($required, (int) ceil(round($fraction * $eligible, 6)));
        }
        $met = $turnout >= $required;
        $result['quorum'] = ['required' => $required, 'turnout' => $turnout, 'evaluable' => true, 'met' => $met];
        if (!$met) {
            $result['underlying_outcome'] = $result['outcome'];
            $result['outcome'] = 'no_quorum';
        }
        return $result;
    }

    private static function basis(array $race): string
    {
        return ($race['majority_denominator'] ?? 'choice_votes') === 'ballots_cast' ? 'ballots_cast' : 'choice_votes';
    }

    private static function confidence(array $race, array $ballots): array
    {
        $yes_id = null;
        $no_id  = null;
        if ($race['race_type'] === 'yesno') {
            foreach ($race['choices'] as $c) {
                if (!empty($c['is_yes']) || strcasecmp((string) $c['label'], 'Yes') === 0) {
                    $yes_id = $c['id'];
                }
                if (!empty($c['is_no']) || strcasecmp((string) $c['label'], 'No') === 0) {
                    $no_id = $c['id'];
                }
            }
        } else {
            // One candidate left: a vote for them is Yes, and the ballot stores No as "none of the above".
            $yes_id = self::running($race['choices'])[0]['id'];
        }

        $yes = $no = $abstain = $nota = 0;
        foreach ($ballots as $b) {
            foreach ($b['votes'] as $v) {
                if (!empty($v['is_abstain'])) {
                    $abstain++;
                    break;
                }
                if (!empty($v['is_nota'])) {
                    $nota++;
                    break;
                }
                if ($v['choice_id'] !== null && $v['choice_id'] === $yes_id) {
                    $yes++;
                    break;
                }
                if ($v['choice_id'] !== null && $v['choice_id'] === $no_id) {
                    $no++;
                    break;
                }
            }
        }
        if ($no_id === null) {
            $no += $nota;
            $nota = 0;
        } elseif ($nota > 0 && !empty($race['nota_counts_as'])) {
            if ($race['nota_counts_as'] === 'no') {
                $no += $nota;
            } else {
                $abstain += $nota;
            }
            $nota = 0;
        }

        $basis       = self::basis($race);
        $denominator = $basis === 'ballots_cast' ? $yes + $no + $abstain + $nota : $yes + $no;
        if ($yes + $no === 0) {
            $outcome = 'no_votes';
        } elseif ($yes === $no && $yes * 2 === $denominator) {
            $outcome = 'tie';
        } elseif ($yes * 2 > $denominator) {
            $outcome = 'pass';
        } else {
            $outcome = 'fail';
        }
        return [
            'outcome' => $outcome,
            'yes' => $yes, 'no' => $no, 'abstain' => $abstain, 'nota' => $nota,
            'yes_choice_id' => $yes_id,
            'denominator' => $denominator,
            'denominator_basis' => $basis,
            'winner_share' => $denominator > 0 ? round((max($yes, $no) / $denominator) * 100, 1) : 0,
            'tie' => $outcome === 'tie' ? true : null,
        ];
    }

    private static function plurality(array $race, array $ballots): array
    {
        $counts = [];
        foreach ($race['choices'] as $c) {
            $counts[$c['id']] = 0;
        }
        $abstain = $nota = 0;
        foreach ($ballots as $b) {
            foreach ($b['votes'] as $v) {
                if (!empty($v['is_abstain'])) {
                    $abstain++;
                    break;
                }
                if (!empty($v['is_nota'])) {
                    $nota++;
                    break;
                }
                if ($v['choice_id'] !== null && isset($counts[$v['choice_id']])) {
                    $counts[$v['choice_id']]++;
                    break;
                }
            }
        }
        // Top including withdrawn choices: shown for transparency, never the winner.
        $natural_max = $counts ? max($counts) : 0;
        $natural_top = $natural_max > 0 ? array_search($natural_max, $counts, true) : null;

        $eligible = [];
        foreach (self::running($race['choices']) as $c) {
            $eligible[$c['id']] = $counts[$c['id']];
        }
        $max = $eligible ? max($eligible) : 0;
        $top = $max > 0 ? array_keys($eligible, $max, true) : [];
        sort($top);

        $base = ['winner_choice_id' => null, 'counts' => $counts, 'abstain' => $abstain, 'nota' => $nota,
            'tie' => null, 'natural_top_choice_id' => $natural_top];

        // "None of the above counts as No" means it is a real contender: nobody is
        // chosen unless a candidate beats it.
        $nota_stands = ($race['nota_counts_as'] ?? null) === 'no' && $nota > 0;
        if ($nota_stands && $nota >= $max) {
            return ['outcome' => 'none_of_above'] + $base;
        }
        if ($max === 0) {
            return ['outcome' => 'no_votes'] + $base;
        }
        if (count($top) === 1) {
            return array_merge($base, ['outcome' => 'win', 'winner_choice_id' => $top[0]]);
        }
        return array_merge($base, ['outcome' => 'tie', 'tie' => $top]);
    }

    private static function majority(array $race, array $ballots): array
    {
        $plur = self::plurality($race, $ballots);
        if ($plur['outcome'] !== 'win' && $plur['outcome'] !== 'tie') {
            return $plur;
        }
        $basis        = self::basis($race);
        $choice_votes = array_sum($plur['counts']); // withdrawn candidates' votes are still votes cast
        $nota_against = ($race['nota_counts_as'] ?? null) === 'no' ? $plur['nota'] : 0;
        $denominator  = $basis === 'ballots_cast'
            ? $choice_votes + $plur['abstain'] + $plur['nota']
            : $choice_votes + $nota_against;
        $leader = $plur['outcome'] === 'win' ? $plur['winner_choice_id'] : $plur['tie'][0];
        $votes  = $plur['counts'][$leader];
        $plur['denominator']       = $denominator;
        $plur['denominator_basis'] = $basis;
        $plur['winner_share']      = $denominator > 0 ? round(($votes / $denominator) * 100, 1) : 0;
        // A tie is for breaking only when the tied candidates had every vote between
        // them. At 2-2-1 nobody is near half, which is a different question.
        $tied = $plur['outcome'] === 'tie' && $votes * count($plur['tie']) === $choice_votes;
        if ($tied || ($plur['outcome'] === 'win' && $votes * 2 > $denominator)) {
            return $plur;
        }
        return array_merge($plur, ['outcome' => 'no_majority', 'winner_choice_id' => null, 'leader_choice_id' => $leader]);
    }

    /**
     * Ranked choice (instant runoff).
     *
     * Each round counts every ballot for its highest-ranked candidate still in.
     * More than half of the live ballots wins. Otherwise the last-placed
     * candidate goes. When last place is shared, everyone who cannot possibly
     * catch up goes together (their votes combined are fewer than the next
     * candidate's); only a tie that could change the result is put to an
     * officer, whose decision ('eliminations') removes one candidate and lets
     * the count carry on.
     */
    private static function ranked(array $race, array $ballots): array
    {
        $sequences = [];
        $abstain = $nota = 0;
        foreach ($ballots as $b) {
            $ranked = [];
            $is_nota = false;
            foreach ($b['votes'] as $v) {
                if (!empty($v['is_nota'])) {
                    $is_nota = true;
                }
                if (!empty($v['is_abstain']) || !empty($v['is_nota']) || $v['rank'] === null || $v['choice_id'] === null) {
                    continue;
                }
                $ranked[(int) $v['rank']] = $v['choice_id'];
            }
            if (!$ranked) {
                $is_nota ? $nota++ : $abstain++;
                continue;
            }
            ksort($ranked);
            $sequences[] = array_values($ranked);
        }

        $remaining = array_map(static fn ($c) => $c['id'], self::running($race['choices']));
        $decisions = is_array($race['eliminations'] ?? null) ? $race['eliminations'] : [];
        $rounds    = [];
        $total     = count($sequences);
        $common    = ['winner_choice_id' => null, 'tie' => null, 'abstained' => $abstain + $nota,
            'abstain' => $abstain, 'nota' => $nota, 'total_ballots' => $total];

        while (true) {
            $counts = array_fill_keys($remaining, 0);
            $exhausted = 0;
            foreach ($sequences as $seq) {
                foreach ($seq as $cid) {
                    if (isset($counts[$cid])) {
                        $counts[$cid]++;
                        continue 2;
                    }
                }
                $exhausted++;
            }
            $live  = $total - $exhausted;
            $round = ['round' => count($rounds) + 1, 'counts' => $counts, 'eliminated' => null,
                'eliminated_ids' => [], 'exhausted_this_round' => $exhausted];

            if ($live === 0) {
                $rounds[] = $round;
                return ['outcome' => 'no_votes', 'rounds' => $rounds] + $common;
            }

            arsort($counts);
            $leader = array_key_first($counts);
            if ($counts[$leader] * 2 > $live) {
                $rounds[] = ['winner' => $leader] + $round;
                return array_merge($common, [
                    'outcome' => 'win', 'winner_choice_id' => $leader, 'rounds' => $rounds,
                    'winner_votes' => $counts[$leader],
                    'winner_share_total' => round(($counts[$leader] / $total) * 100, 1),
                    'winner_is_overall_majority' => $counts[$leader] * 2 > $total,
                ]);
            }

            asort($counts);
            $lowest = array_keys($counts, min($counts), true);
            sort($lowest);
            // Two left and no majority can only be a dead heat.
            if (count($counts) === 2) {
                $rounds[] = ['tie' => $lowest] + $round;
                return array_merge($common, ['outcome' => 'tie_at_final', 'rounds' => $rounds, 'tie' => $lowest]);
            }

            $out = $lowest;
            if (count($lowest) > 1) {
                $out = self::hopeless($counts, count($lowest));
            }
            if (!$out) {
                foreach ($decisions as $d) {
                    $tied = array_map('intval', $d['tied'] ?? []);
                    sort($tied);
                    if ($tied === $lowest && in_array((int) ($d['eliminated'] ?? 0), $lowest, true)) {
                        $out = [(int) $d['eliminated']];
                        $round['tie'] = $lowest;
                        $round['decided_by_officer'] = true;
                        $round['decision_note'] = (string) ($d['note'] ?? '');
                        break;
                    }
                }
            }
            if (!$out) {
                $rounds[] = ['tie' => $lowest] + $round;
                return array_merge($common, ['outcome' => 'tie_at_elimination', 'rounds' => $rounds,
                    'tie' => $lowest, 'tie_round' => $round['round']]);
            }
            $round['eliminated']     = $out[0];
            $round['eliminated_ids'] = $out;
            $rounds[]  = $round;
            $remaining = array_values(array_diff($remaining, $out));
        }
    }

    /**
     * $counts sorted lowest first. The smallest group from the bottom, holding at
     * least the $at_least tied candidates, whose combined votes are still fewer
     * than the next candidate's: none of them can win, whatever the order they
     * are removed in. Empty when there is no such group.
     */
    private static function hopeless(array $counts, int $at_least): array
    {
        $ids  = array_keys($counts);
        $sum  = 0;
        foreach ($ids as $i => $id) {
            $sum += $counts[$id];
            $next = $ids[$i + 1] ?? null;
            if ($next === null) {
                return [];
            }
            if ($i + 1 >= $at_least && $sum < $counts[$next]) {
                $group = array_slice($ids, 0, $i + 1);
                sort($group);
                return $group;
            }
        }
        return [];
    }
}
