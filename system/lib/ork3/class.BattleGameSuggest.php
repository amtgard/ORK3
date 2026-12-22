<?php

/**
 * BattleGameSuggest: the pure ranking behind "For N players" (spec 14.3, README 5.12).
 *
 * No DB and no globals: the library's search loads candidate rows and hands them here. Phase 2
 * implements the tier, team-arithmetic, reeve and time rules; phase 8 adds recency and park boosts
 * on top (the odd-number penalty still applies to count_basis = total games, a phase 2 deviation phase 8 keeps).
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3, so the constructor stays default.
 *
 * Input rows carry: title, total_min, total_max, players_min, players_ideal_min, players_ideal_max,
 * count_basis, team_structure, team_count_min, team_count_max, team_size_fixed, uneven_ok,
 * reeves_min, duration_min, setup_minutes and roles: [{count_mode, count_value, filled_by}].
 */
final class BattleGameSuggest
{
    /** Structures where players split into even teams. */
    private const SPLIT_STRUCTURES = ['two_team', 'multi_team', 'many_small_teams'];

    private const TIER_SCORE = ['great' => 100, 'fits' => 60, 'stretch' => 20];

    /** How far outside a bound a headcount may be and still count as a stretch. */
    public static function stretchMargin(int $bound): int
    {
        $l = BattleGameCatalog::LIMITS;
        return max((int) $l['suggest_stretch_min'], (int) ceil($l['suggest_stretch_pct'] / 100 * $bound));
    }

    private static function posInt($v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        $n = (int) $v;
        return $n > 0 ? $n : null;
    }

    /** The ideal range converted like the totals (per team by the team counts; ignored per role). [min, max] or null. */
    private static function idealRange(array $g): ?array
    {
        $basis = (string) ($g['count_basis'] ?? 'total');
        if ($basis === 'per_role') {
            return null;
        }
        $imin = self::posInt($g['players_ideal_min'] ?? null);
        $imax = self::posInt($g['players_ideal_max'] ?? null);
        if ($imin === null && $imax === null) {
            return null;
        }
        if ($basis === 'per_team') {
            [$imin, $imax] = BattleGameCatalog::deriveTotals([
                'players_min' => $imin, 'players_max' => $imax, 'count_basis' => 'per_team',
                'team_count_min' => $g['team_count_min'] ?? null, 'team_count_max' => $g['team_count_max'] ?? null,
                'team_structure' => $g['team_structure'] ?? BattleGameCatalog::UNSET,
            ], [], []);
            if ($imin === null && $imax === null) {
                return null;
            }
        }
        return [$imin, $imax];
    }

    /** ['tier' => great|fits|stretch|hidden|unknown, 'note' => ?string] by headcount alone. */
    private static function evaluate(array $g, int $n): array
    {
        $min = self::posInt($g['total_min'] ?? null);
        $max = self::posInt($g['total_max'] ?? null);
        if ($min === null && $max === null) {
            return ['tier' => 'unknown', 'note' => null];
        }
        if ($min !== null && $n < $min) {
            return $min - $n <= self::stretchMargin($min)
                ? ['tier' => 'stretch', 'note' => 'A stretch at ' . $n . ': needs ' . $min . '+']
                : ['tier' => 'hidden', 'note' => null];
        }
        if ($max !== null && $n > $max) {
            return $n - $max <= self::stretchMargin($max)
                ? ['tier' => 'stretch', 'note' => 'A stretch at ' . $n . ': plays best up to ' . $max]
                : ['tier' => 'hidden', 'note' => null];
        }
        $ideal = self::idealRange($g);
        if ($ideal !== null) {
            if (($ideal[0] === null || $n >= $ideal[0]) && ($ideal[1] === null || $n <= $ideal[1])) {
                return ['tier' => 'great', 'note' => null];
            }
        } elseif ($min !== null && $max !== null) {
            $q = ($max - $min) / 4;
            if ($n >= $min + $q && $n <= $max - $q) {
                return ['tier' => 'great', 'note' => null];
            }
        }
        return ['tier' => 'fits', 'note' => null];
    }

    /** 'great' | 'fits' | 'stretch' | 'hidden' | 'unknown' for headcount $n. */
    public static function tier(array $g, int $n): string
    {
        return self::evaluate($g, $n)['tier'];
    }

    /** A game the park plays by choice every week: the tag 'staple' (P7 also sends is_staple). Exempt from the played-recently penalty. */
    public static function isStaple(array $g): bool
    {
        if (!empty($g['is_staple'])) {
            return true;
        }
        foreach ((array) ($g['tags'] ?? []) as $t) {
            if (is_string($t) && strtolower(trim($t)) === 'staple') {
                return true;
            }
        }
        return false;
    }

    /** Players the game fixes in advance: roles filled by players with a set count, given $teams teams. */
    private static function fixedPlayers(array $roles, int $teams): int
    {
        $sum = 0;
        foreach ($roles as $r) {
            if (($r['filled_by'] ?? 'player') !== 'player') {
                continue;
            }
            $c = self::posInt($r['count_value'] ?? null);
            if ($c === null) {
                continue;
            }
            $mode = (string) ($r['count_mode'] ?? 'per_team');
            if ($mode === 'total') {
                $sum += $c;
            } elseif ($mode === 'per_team') {
                $sum += $c * $teams;
            }
        }
        return $sum;
    }

    /**
     * Can $n players split into this game's teams? ['ok' => bool, 'penalty' => int, 'note' => ?string].
     * Not ok: too few for even teams (per-team counts only). An uneven split costs 5 points and a note, only when the game says uneven_ok = 0.
     */
    public static function teamArithmetic(array $g, int $n): array
    {
        $none = ['ok' => true, 'penalty' => 0, 'note' => null];
        $struct = (string) ($g['team_structure'] ?? '');
        if (!in_array($struct, self::SPLIT_STRUCTURES, true)) {
            return $none;
        }
        $roles = is_array($g['roles'] ?? null) ? $g['roles'] : [];
        // Only a write-up that says uneven teams are NOT fine (uneven_ok = 0) earns the odd-number penalty; unset means "not said": no penalty, no note.
        $uneven = !(isset($g['uneven_ok']) && $g['uneven_ok'] !== '' && (int) $g['uneven_ok'] === 0);

        $k = self::posInt($g['team_size_fixed'] ?? null);
        if ($k !== null) {
            $rest = max(0, $n - self::fixedPlayers($roles, 0));
            $over = $rest % $k;
            if ($over === 0 || $uneven) {
                return $none;
            }
            return ['ok' => true, 'penalty' => -5, 'note' => 'teams of ' . $k . ': ' . $over . ' players over'];
        }

        $lo = self::posInt($g['team_count_min'] ?? null);
        $hi = self::posInt($g['team_count_max'] ?? null);
        if ($lo === null && $hi === null && $struct === 'two_team') {
            $lo = $hi = 2;
        }
        if ($lo === null && $hi === null) {
            return $none;
        }
        $lo = $lo ?? $hi;
        $hi = $hi ?? min(50, max($lo, $n));
        if ($hi < $lo) {
            $hi = $lo;
        }
        $perTeamMin = (string) ($g['count_basis'] ?? 'total') === 'per_team' ? self::posInt($g['players_min'] ?? null) : null;

        $valid = [];
        $even  = false;
        for ($t = $lo; $t <= $hi; $t++) {
            $rest = max(0, $n - self::fixedPlayers($roles, $t));
            if ($perTeamMin !== null && intdiv($rest, $t) < $perTeamMin) {
                continue;
            }
            $valid[] = $t;
            if ($rest % $t === 0) {
                $even = true;
            }
        }
        if (!$valid) {
            return ['ok' => false, 'penalty' => 0, 'note' => 'Too few for even teams'];
        }
        if (!$even && !$uneven) {
            return ['ok' => true, 'penalty' => -5, 'note' => 'Odd number: one side will be short.'];
        }
        return $none;
    }

    /**
     * Rank candidate games for headcount $n. $ctx: ['reeves_in_count' => bool, 'minutes' => ?int, 'park_id' => int, 'kingdom_id' => int]
     * (the last two switch on the park boosts; a library search passes neither). Per-game inputs read besides the phase 2 ones:
     * `last_played_days` (days since the latest play logged at this park, or null), `on_park_field` (a layout on one of this park's
     * fields), `visibility`, `scope_park_id`, `scope_kingdom_id`.
     * Returns ['great' => [], 'fits' => [], 'stretch' => [], 'unknown_count' => int]; each row is the
     * input row plus tier, score, why (chips), note and last_played. Hidden and unknown games are dropped (unknown counted).
     */
    public static function rank(array $games, int $n, array $ctx = []): array
    {
        $out     = ['great' => [], 'fits' => [], 'stretch' => [], 'unknown_count' => 0];
        $minutes = isset($ctx['minutes']) ? self::posInt($ctx['minutes']) : null;
        foreach ($games as $g) {
            $why     = [];
            $reeves  = self::posInt($g['reeves_min'] ?? null);
            $headcount = $n;
            if ($reeves !== null) {
                $why[] = 'plus ' . $reeves . ' reeves';
                if (!empty($ctx['reeves_in_count'])) {
                    $headcount = max(0, $n - $reeves);
                }
            }
            $e = self::evaluate($g, $headcount);
            if ($e['tier'] === 'unknown') {
                $out['unknown_count']++;
                continue;
            }
            if ($e['tier'] === 'hidden') {
                continue;
            }
            $tier  = $e['tier'];
            $notes = [];
            $score = 0;
            if ($e['note'] !== null) {
                $notes['tier'] = $e['note'];
            }
            $a = self::teamArithmetic($g, $headcount);
            if (!$a['ok']) {
                $tier = 'stretch';
                unset($notes['tier']);
            }
            $score += $a['penalty'];
            if ($a['note'] !== null) {
                $notes['teams'] = $a['note'];
            }
            if ($minutes !== null) {
                $d = self::posInt($g['duration_min'] ?? null);
                $s = (int) ($g['setup_minutes'] ?? 0);
                if ($d !== null || $s > 0) {
                    $need = (int) $d + max(0, $s);
                    if ($need > $minutes) {
                        $tier = 'stretch';
                        $notes['time'] = 'Takes about ' . $need . ' min; you have ' . $minutes;
                    }
                }
            }
            if ($tier === 'great') {
                $why[] = 'Ideal for ' . $headcount;
            }
            // Recently played at this park (a play log row): down-ranked, never hidden. Wording by the day count.
            $days = isset($g['last_played_days']) && $g['last_played_days'] !== '' ? max(0, (int) $g['last_played_days']) : null;
            if ($days !== null) {
                $staple = self::isStaple($g);   // a staple is played again by choice: the chip stays, the penalty does not
                if ($days <= (int) BattleGameCatalog::LIMITS['suggest_recent_days']) {
                    $score -= $staple ? 0 : 40;
                    $why[] = $days === 0 ? 'Played here today' : ($days === 1 ? 'Played here yesterday' : ($days <= 7 ? 'Played here this week' : 'Played here in the last two weeks'));
                } elseif ($days <= (int) BattleGameCatalog::LIMITS['suggest_recent_mild_days']) {
                    $score -= $staple ? 0 : 10;
                    $why[] = 'Played here recently';
                }
            }
            // This park's own games rank up, in this order: kept by the park or kingdom, shared with the park, shared in its kingdom, mapped for its field.
            $parkId = (int) ($ctx['park_id'] ?? 0);
            $kingId = (int) ($ctx['kingdom_id'] ?? 0);
            $vis    = (string) ($g['visibility'] ?? '');
            $ownerType = (string) ($g['owner_type'] ?? '');
            $ownerId   = (int) ($g['owner_id'] ?? 0);
            if ($parkId > 0 && $ownerType === 'park' && $ownerId === $parkId) {
                $score += 15;
                $why[] = "This park's own game";
            } elseif ($kingId > 0 && $ownerType === 'kingdom' && $ownerId === $kingId) {
                $score += 8;
                $why[] = "This kingdom's own game";
            } elseif ($parkId > 0 && $vis === 'park' && (int) ($g['scope_park_id'] ?? 0) === $parkId) {
                $score += 15;
                $why[] = 'Shared with this park';
            } elseif ($kingId > 0 && $vis === 'kingdom' && (int) ($g['scope_kingdom_id'] ?? 0) === $kingId) {
                $score += 8;
                $why[] = 'Shared in this kingdom';
            }
            if ($parkId > 0 && !empty($g['on_park_field'])) {
                $score += 5;
                $why[] = "Has a map for this park's field";
            }
            $row = $g + [];
            $row['tier']        = $tier;
            $row['score']       = self::TIER_SCORE[$tier] + $score;
            $row['why']         = $why;
            $row['note']        = $notes ? implode('; ', $notes) : null;
            $row['last_played'] = $days;
            $out[$tier][] = $row;
        }
        foreach (['great', 'fits', 'stretch'] as $t) {
            usort($out[$t], static function (array $x, array $y): int {
                return $y['score'] <=> $x['score'] ?: strcasecmp((string) ($x['title'] ?? ''), (string) ($y['title'] ?? ''));
            });
        }
        return $out;
    }
}
