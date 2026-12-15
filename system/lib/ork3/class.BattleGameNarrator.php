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
        foreach ([self::teams($game), self::lives($core), self::respawn($core), self::refresh($core)] as $s) {
            if ($s !== '') {
                $out[] = $s;
            }
        }
        foreach (self::objectives($game) as $s) {
            $out[] = $s;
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
        $unit = static fn(int $n) => self::word($n) . ' minute' . ($n === 1 ? '' : 's');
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

    private static function lives(array $core): string
    {
        $n = ($core['lives_count'] ?? null) !== null ? (int) $core['lives_count'] : null;
        switch ((string) ($core['lives_mode'] ?? '')) {
            case 'unlimited':
                return 'Everyone has unlimited lives.';
            case 'single':
                return 'Everyone has one life.';
            case 'single_per_round':
                return 'Everyone has one life each round.';
            case 'fixed_per_player':
                return $n !== null ? 'Everyone has ' . self::word($n) . ' ' . ($n === 1 ? 'life' : 'lives') . '.' : '';
            case 'team_pool':
                return $n !== null ? 'Each team shares a pool of ' . self::word($n) . ' ' . ($n === 1 ? 'life' : 'lives') . '.' : '';
        }
        return '';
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
        if ($t === 'interval_minutes' && $v !== null) {
            return 'Refresh every ' . self::word($v) . ' minute' . ($v === 1 ? '' : 's') . '.';
        }
        if ($t === 'half_time') {
            return 'Everyone refreshes at half time.';
        }
        if ($t === 'per_point_scored') {
            return 'Everyone refreshes after each point.';
        }
        if ($t === 'every_n_points' && $v !== null) {
            return 'Refresh every ' . self::word($v) . ' point' . ($v === 1 ? '' : 's') . '.';
        }
        if ($t === 'none') {
            return 'There is no refresh.';
        }
        return '';
    }

    /** @return list<string> */
    private static function objectives(array $game): array
    {
        $out = [];
        foreach ((array) ($game['objectives'] ?? []) as $o) {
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
            $out[] = $tpl;
        }
        return array_values(array_unique($out));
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
                return trim((string) $r['subject']) . ' ' . ($r['rule'] === 'banned' ? 'is not allowed.' : 'is required.');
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
