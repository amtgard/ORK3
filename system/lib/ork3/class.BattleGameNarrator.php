<?php

/**
 * BattleGameNarrator — CA-02, the automatic rules summary (phase 9). Pure: plain sentences built only from the structured fields of
 * a BattleGame::get payload, one sentence per fact, a fact left out when it is unset. Nothing is invented and no author-typed free text
 * is repeated except team names and zone effects, which the view escapes. Numbers up to ten are words. Cuttable with CA-02.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameNarrator
{
    private const WORDS = [0 => 'zero', 1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten'];

    /**
     * One template per winning objective type. {n} is the single validated numeric parameter named in NUMBER (a number word),
     * {t} the target noun from a text parameter. A type with no template says nothing rather than guess.
     */
    private const OBJECTIVE_TEMPLATES = [
        'elimination'          => 'Eliminate the other side to win.',
        'last_player_standing' => 'The last player standing wins.',
        'kill_count'           => 'The first to {n} kills wins.',
        'vip_assassination'    => 'Kill the other side\'s VIP to win.',
        'capture_flag'         => 'Carry the other side\'s flag home{n_captures} to win.',
        'plant_deliver'        => 'Deliver the object{n_times} to win.',
        'payload_distance'     => 'Move the payload to win.',
        'strike_target'        => 'Strike the target{n_times} to win.',
        'control_points'       => 'Take and hold the control points to win.',
        'timed_hold'           => 'Hold the zone longer than the other side to win.',
        'defend_structure'     => 'Defend the structure to win.',
        'collect_tokens'       => 'Collect the most tokens to win.',
        'capture_players_jail' => 'Capture the other side\'s players to win.',
        'ball_sport'           => 'Score the most points to win.',
        'escape_extraction'    => 'Get out safely to win.',
        'crossing_survival'    => 'Cross the field and survive to win.',
        'pve_rescue'           => 'Rescue the captives to win.',
        'infection_conversion' => 'Survive the infection to win.',
    ];
    /** type => the one integer parameter that completes its template */
    private const NUMBER = [
        'kill_count' => 'target', 'capture_flag' => 'captures_to_win', 'plant_deliver' => 'deliveries_to_win', 'strike_target' => 'strikes_to_win',
    ];

    public static function word(int $n): string
    {
        return self::WORDS[$n] ?? (string) $n;
    }

    private static function sentenceCase(string $s): string
    {
        return $s === '' ? '' : mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    /** Plain sentences from structured fields only; '' when too little is known. */
    public static function summary(array $game): string
    {
        $core = (array) ($game['core'] ?? []);
        $out  = [];
        foreach ([self::teams($game), self::lives($game), self::respawn($core), self::refresh($core)] as $s) {
            if ($s !== '') {
                $out[] = $s;
            }
        }
        foreach (self::objectives($game) as $s) {
            $out[] = $s;
        }
        $rounds = self::matchups($game);
        if ($rounds !== '') {
            $out[] = $rounds;
        }
        if (($core['time_limit'] ?? null) !== null) {
            $out[] = 'The game lasts ' . self::minutes((int) $core['time_limit'], $core['time_limit_max'] ?? null) . '.';
        }
        // Too little is known to be a summary: a lone team sentence says nothing about the game.
        return count($out) >= 2 ? implode(' ', $out) : '';
    }

    /**
     * "Say it in 60 seconds": the summary, how it is won and the one rule a newcomer must hear (the first banned or required
     * restriction, else the first zone effect). At most 120 words.
     */
    public static function pitch(array $game): string
    {
        $parts = [];
        $s = self::summary($game);
        if ($s !== '') {
            $parts[] = $s;
        }
        $win = self::objectives($game) ? '' : self::winLine((array) ($game['core'] ?? []));
        if ($win !== '') {
            $parts[] = $win;
        }
        $rule = self::mustHear($game);
        if ($rule !== '') {
            $parts[] = 'One rule to remember: ' . $rule;
        }
        $words = preg_split('/\s+/u', trim(implode(' ', $parts)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) > 120) {
            $words = array_slice($words, 0, 120);
            return rtrim(implode(' ', $words), ',;:') . '...';
        }
        return implode(' ', $words);
    }

    // -----------------------------------------------------------------------

    private static function minutes(int $min, $max): string
    {
        $unit = static fn (int $n) => self::word($n) . ' minute' . ($n === 1 ? '' : 's');
        return $max !== null && (int) $max > $min ? self::word($min) . ' to ' . $unit((int) $max) : $unit($min);
    }

    private static function teams(array $game): string
    {
        $core  = (array) ($game['core'] ?? []);
        $names = [];
        foreach ((array) ($game['teams'] ?? []) as $t) {
            $n = trim((string) ($t['name'] ?? ''));
            if ($n !== '') {
                $names[] = $n;
            }
        }
        $count = count((array) ($game['teams'] ?? []));
        switch ((string) ($core['team_structure'] ?? '')) {
            case 'free_for_all':
                return 'Everyone plays for themselves.';
            case 'cooperative':
                return 'Everyone plays together.';
            case 'pve_roles':
                return 'The players work together against the reeves\' monsters.';
            case 'asymmetric_attack_defense':
                if (count($names) === 2) {
                    return $names[0] . ' against ' . $names[1] . ': one side attacks and the other defends.';
                }
                return 'One side attacks and the other defends.';
            case 'vip':
                return 'Each side protects its VIP.';
            case 'predator_prey':
                return 'Predators hunt prey.';
        }
        if ($count < 2) {
            return '';
        }
        $label = self::sentenceCase(self::word($count)) . ' teams';
        if ($names && count($names) === $count) {
            $last = array_pop($names);
            return $label . ': ' . ($names ? implode(', ', $names) . ' and ' : '') . $last . '.';
        }
        return $label . '.';
    }

    /**
     * Who meets whom, for the round structures that pair teams (review game-wright-23; the runner names its rounds the same way):
     * round robin "Every team plays every other team: A v B, A v C and B v C."; winner stays "A v B first, then the winner plays C, then D."
     * Needs three or more named teams; with two there is only one match.
     */
    private static function matchups(array $game): string
    {
        $rs = (string) (((array) ($game['core'] ?? []))['round_structure'] ?? '');
        if ($rs !== 'round_robin' && $rs !== 'winner_stays') {
            return '';
        }
        $names = [];
        foreach ((array) ($game['teams'] ?? []) as $t) {
            $n = trim((string) ($t['name'] ?? ''));
            if ($n === '') {
                $names = [];
                break;
            }
            $names[] = $n;
        }
        if (count($names) < 3) {
            return $rs === 'winner_stays' ? 'The winner of each round stays on to meet the next team.' : 'Every team plays every other team once.';
        }
        $list = static function (array $items): string {
            $last = array_pop($items);
            return ($items ? implode(', ', $items) . ' and ' : '') . $last;
        };
        if ($rs === 'round_robin') {
            $pairs = [];
            for ($i = 0; $i < count($names); $i++) {
                for ($j = $i + 1; $j < count($names); $j++) {
                    $pairs[] = $names[$i] . ' v ' . $names[$j];
                }
            }
            return count($pairs) <= 6 ? 'Every team plays every other team: ' . $list($pairs) . '.' : 'Every team plays every other team once.';
        }
        $then = array_slice($names, 2);
        $out = $names[0] . ' v ' . $names[1] . ' first, then the winner plays ' . array_shift($then);
        foreach ($then as $n) {
            $out .= ', then ' . $n;
        }
        return $out . '.';
    }

    /**
     * [singular verb, plural verb, tail] for a lives mode, or null when the mode has no sentence of its own.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function livesPhrase(string $mode, ?int $n, string $formula = ''): ?array
    {
        $lives = static fn (int $k): string => self::word($k) . ' ' . ($k === 1 ? 'life' : 'lives');
        switch ($mode) {
            case 'unlimited':
                return ['has', 'have', 'unlimited lives'];
            case 'single':
                return ['has', 'have', 'one life'];
            case 'single_per_round':
                return ['has', 'have', 'one life each round'];
            case 'fixed_per_player':
                return $n !== null ? ['has', 'have', $lives($n)] : ($formula !== '' ? ['has', 'have', 'lives (' . $formula . ')'] : null);
            case 'team_pool':
                return $n !== null ? ['shares', 'share', 'a pool of ' . $lives($n)] : ($formula !== '' ? ['shares', 'share', 'a pool of lives (' . $formula . ')'] : null);
        }
        return null;
    }

    /** "Captain" -> "Captains", "Mercenary" -> "Mercenaries", "Guards" stays. */
    private static function plural(string $name): string
    {
        if (preg_match('/[^aeiou]y$/i', $name)) {
            return substr($name, 0, -1) . 'ies';
        }
        return preg_match('/s$/i', $name) ? $name : $name . 's';
    }

    /**
     * Lives for the whole game: the core sentence (about everyone the rows below do not name), then one clause for every team or role
     * whose own lives_mode or lives_count differs from the core. A core of "depends on role" has no sentence of its own; the rows say it.
     */
    private static function lives(array $game): string
    {
        $core = (array) ($game['core'] ?? []);
        $mode = (string) ($core['lives_mode'] ?? '');
        $n    = ($core['lives_count'] ?? null) !== null ? (int) $core['lives_count'] : null;
        // [subject, plural?, mode, count] for each team and role that differs.
        $over = [];
        foreach (['teams' => 'team', 'roles' => 'role'] as $list => $kind) {
            foreach ((array) ($game[$list] ?? []) as $row) {
                $name = trim((string) ($row['name'] ?? ''));
                $rm   = (string) ($row['lives_mode'] ?? '');
                $rn   = ($row['lives_count'] ?? null) !== null ? (int) $row['lives_count'] : null;
                if ($name === '' || ($rm === '' && $rn === null)) {
                    continue;
                }
                $em = $rm !== '' ? $rm : $mode;
                $en = $rn ?? $n;
                if ($rm === '' && $mode === 'role_specific' && $rn !== null) {
                    $em = 'fixed_per_player';   // a count on a role of a "depends on role" game is that role's own lives
                } elseif ($rm === '' && $rn !== null && !in_array($mode, ['fixed_per_player', 'team_pool'], true)) {
                    $em = 'fixed_per_player';   // a mode with no count of its own (unlimited, one life) cannot carry one: the count is the row's lives
                }
                if ($em === 'role_specific' || ($em === $mode && $en === $n && $mode !== 'role_specific')) {
                    continue;
                }
                $fm = trim((string) ($row['lives_formula'] ?? ''));
                if (self::livesPhrase($em, $en, $fm) === null) {
                    continue;
                }
                $over[] = [$kind === 'team' ? 'The ' . $name : self::plural($name), true, $em, $en, $kind, $row, $fm];
            }
        }
        $out = [];
        $core = self::livesPhrase($mode, $n);
        if ($core !== null) {
            if ($over) {
                $teamsLeft = [];
                $named = [];
                foreach ($over as $o) {
                    if ($o[4] === 'team') {
                        $named[$o[0]] = true;
                    }
                }
                foreach ((array) ($game['teams'] ?? []) as $t) {
                    if (empty($named['The ' . trim((string) ($t['name'] ?? ''))]) && trim((string) ($t['name'] ?? '')) !== '') {
                        $teamsLeft[] = trim((string) $t['name']);
                    }
                }
                $onlyTeams = count(array_filter($over, static fn ($o) => $o[4] === 'role')) === 0;
                if ($onlyTeams && count($teamsLeft) === 1) {
                    $out[] = 'The ' . $teamsLeft[0] . ' ' . $core[1] . ' ' . $core[2] . '.';
                } else {
                    $out[] = ($mode === 'team_pool' ? 'Each other team' : 'Every other player') . ' ' . ($mode === 'team_pool' ? 'shares' : 'has') . ' ' . $core[2] . '.';
                }
            } else {
                $out[] = $mode === 'team_pool' ? 'Each team shares ' . $core[2] . '.' : 'Everyone has ' . $core[2] . '.';
            }
        }
        foreach ($over as $o) {
            $p = self::livesPhrase($o[2], $o[3], $o[6]);
            $out[] = $o[0] . ' ' . $p[1] . ' ' . $p[2] . '.';
        }
        return implode(' ', array_values(array_unique($out)));   // two Captain roles, one a side, say it once
    }

    private static function respawn(array $core): string
    {
        $where = [
            'base' => 'at their base', 'respawn_zone' => 'at a respawn zone', 'where_died' => 'where they died', 'behind_goal' => 'behind their goal',
            'start_line' => 'at the start line',
        ][(string) ($core['respawn_location'] ?? '')] ?? '';
        $secs = ($core['respawn_seconds'] ?? null) !== null ? (int) $core['respawn_seconds'] : null;
        switch ((string) ($core['respawn_trigger'] ?? '')) {
            case 'instant':
                return 'A player who is out comes straight back' . ($where !== '' ? ' ' . $where : '') . '.';
            case 'count':
                if ($secs === null) {
                    return '';
                }
                $max = ($core['respawn_seconds_max'] ?? null) !== null && (int) $core['respawn_seconds_max'] > $secs ? ' to ' . (int) $core['respawn_seconds_max'] : '';
                return 'A player who is out comes back' . ($where !== '' ? ' ' . $where : '') . ' after a ' . $secs . $max . ' count.';
            case 'next_round':
                return 'A player who is out comes back next round.';
            case 'none':
                return 'A player who is out stays out.';
        }
        return '';
    }

    private static function refresh(array $core): string
    {
        $t = (string) ($core['refresh_trigger'] ?? '');
        $v = ($core['refresh_value'] ?? null) !== null ? (int) $core['refresh_value'] : null;
        // Who refreshes is the balance lever of a class battle, so the scope is read, not assumed.
        $who = [
            'scoring_team' => 'The side that scored', 'losing_team' => 'The losing side', 'per_team_threshold' => 'Each team',
        ][(string) ($core['refresh_scope'] ?? '')] ?? 'Everyone';
        if ($t === 'interval_minutes' && $v !== null) {
            return 'Refresh every ' . self::word($v) . ' minute' . ($v === 1 ? '' : 's') . '.';
        }
        if ($t === 'half_time') {
            return $who . ' refreshes at half time.';
        }
        if ($t === 'per_point_scored') {
            return $who . ' refreshes after each point.';
        }
        if ($t === 'every_n_points' && $v !== null) {
            return 'Refresh every ' . self::word($v) . ' point' . ($v === 1 ? '' : 's') . '.';
        }
        if ($t === 'catch_up_losing_team') {
            return 'The losing side refreshes to catch up.';
        }
        if ($t === 'count_interval' && $v !== null) {
            return 'Refresh every ' . self::word($v) . ' count.';
        }
        if ($t === 'standard_rules') {
            return 'Refresh as the rules of play say.';
        }
        if ($t === 'none') {
            return 'There is no refresh.';
        }
        return '';
    }

    /**
     * One sentence per winning objective. An objective that belongs to a team says so ("Attackers: strike the target to win."). When any
     * win objective carries a stage the sentences are ordered by stage and read "First, ... Then, ...".
     *
     * @return list<string>
     */
    private static function objectives(array $game): array
    {
        $teamName = [];
        foreach ((array) ($game['teams'] ?? []) as $t) {
            if (trim((string) ($t['name'] ?? '')) !== '') {
                if ((int) ($t['id'] ?? 0) > 0) {
                    $teamName[(int) $t['id']] = trim((string) $t['name']);
                }
            }
        }
        $rows = [];
        foreach ((array) ($game['objectives'] ?? []) as $i => $o) {
            if (($o['role'] ?? 'win') !== 'win') {
                continue;
            }
            $type = (string) ($o['type'] ?? '');
            $tpl  = self::OBJECTIVE_TEMPLATES[$type] ?? null;
            if ($tpl === null) {
                continue;
            }
            $p  = (array) ($o['params'] ?? []);
            $n  = null;
            if (isset(self::NUMBER[$type]) && isset($p[self::NUMBER[$type]]) && is_int($p[self::NUMBER[$type]]) && $p[self::NUMBER[$type]] > 0) {
                $n = $p[self::NUMBER[$type]];
            }
            if ($type === 'kill_count' && $n === null) {
                $tpl = 'Score the most kills to win.';
            }
            $times = $n !== null ? ' ' . self::word($n) . ' time' . ($n === 1 ? '' : 's') : '';
            $tpl = str_replace(['{n}', '{n_times}', '{n_captures}'], [$n !== null ? self::word($n) : '', $times, $n !== null ? ' ' . self::word($n) . ' time' . ($n === 1 ? '' : 's') : ''], $tpl);
            $team = (int) ($o['team_id'] ?? 0) > 0 ? ($teamName[(int) $o['team_id']] ?? '') : '';
            if ($team !== '') {
                // The template already speaks of "the other side" for a flag or a VIP, which is relative to this team.
                $tpl = $team . ': ' . self::lcFirst($tpl);
            }
            $stage = isset($o['stage']) && is_numeric($o['stage']) && (int) $o['stage'] > 0 ? (int) $o['stage'] : null;
            $rows[] = ['i' => $i, 'stage' => $stage, 'text' => $tpl, 'team' => $team !== ''];
        }
        $staged = array_filter($rows, static fn ($r) => $r['stage'] !== null);
        if ($staged) {
            usort($rows, static fn ($a, $b) => [$a['stage'] ?? PHP_INT_MAX, $a['i']] <=> [$b['stage'] ?? PHP_INT_MAX, $b['i']]);
            $seen = [];
            $first = true;
            foreach ($rows as &$r) {
                if ($r['stage'] === null) {
                    continue;
                }
                if (isset($seen[$r['stage']])) {
                    $r['text'] = 'At the same time, ' . ($r['team'] ? $r['text'] : self::lcFirst($r['text']));
                } else {
                    $r['text'] = ($first ? 'First, ' : 'Then, ') . ($r['team'] ? $r['text'] : self::lcFirst($r['text']));
                    $first = false;
                }
                $seen[$r['stage']] = true;
            }
            unset($r);
        }
        return array_values(array_unique(array_column($rows, 'text')));
    }

    private static function lcFirst(string $s): string
    {
        return $s === '' ? '' : mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    private static function winLine(array $core): string
    {
        $score = ($core['win_score_target'] ?? null) !== null ? (int) $core['win_score_target'] : null;
        $map = [
            'points'            => $score !== null ? 'The first side to ' . self::word($score) . ' point' . ($score === 1 ? '' : 's') . ' wins.' : 'The first side to the target score wins.',
            'points_time_limit' => 'Whoever has the most points when time is up wins.',
            'hold_time'         => 'The side that holds longest wins.',
            'defense_time'      => 'The side that defends longest wins.',
            'kills'             => 'The side with the most kills wins.',
            'survivors'         => 'The side with the most survivors wins.',
            'last_standing'     => 'The last one standing wins.',
            'none'              => 'There is no winner; it is for practice.',
        ];
        return $map[(string) ($core['win_metric'] ?? '')] ?? '';
    }

    private static function mustHear(array $game): string
    {
        foreach ((array) ($game['restrictions'] ?? []) as $r) {
            if (in_array($r['rule'] ?? '', ['banned', 'required'], true) && trim((string) ($r['subject'] ?? '')) !== '') {
                $who = '';
                $tid = (int) ($r['team_id'] ?? 0);
                if ($tid > 0) {
                    foreach ((array) ($game['teams'] ?? []) as $t) {
                        if ((int) ($t['id'] ?? 0) === $tid && trim((string) ($t['name'] ?? '')) !== '') {
                            $who = ' for the ' . trim((string) $t['name']);
                            break;
                        }
                    }
                }
                return trim((string) $r['subject']) . ' ' . ($r['rule'] === 'banned' ? 'is not allowed' : 'is required') . $who . '.';
            }
        }
        foreach ((array) ($game['zones'] ?? []) as $z) {
            if (trim((string) ($z['effect'] ?? '')) !== '') {
                return rtrim(trim((string) $z['effect']), '.') . '.';
            }
        }
        return '';
    }
}
