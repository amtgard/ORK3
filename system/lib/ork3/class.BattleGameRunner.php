<?php

/**
 * BattleGameRunner — CA-04: the page data of the game runner. Pure. `payload()` trims a BattleGame::get payload to the few fields the
 * runner script (battlegame-x-runner-core.js, configFrom) reads: nothing private, no markdown, no share slug, no owner. The runner writes
 * nothing to the server; this class holds no SQL. Cuttable with CA-04.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameRunner
{
    private const CORE = [
        'title', 'team_structure', 'lives_mode', 'lives_count', 'lives_formula', 'respawn_trigger', 'respawn_seconds', 'respawn_seconds_max',
        'refresh_trigger', 'refresh_value', 'win_metric', 'win_score_target', 'win_margin', 'round_structure', 'rounds_count',
        'round_minutes_min', 'round_minutes_max', 'time_limit', 'time_limit_max', 'secret_timing', 'timing_note', 'refresh_scope', 'role_rotation',
    ];

    /** The numeric objective params a win is counted in; the first one set on an objective is the runner's fall-back target. */
    private const WIN_PARAMS = ['captures_to_win', 'strikes_to_win', 'deliveries_to_win', 'target', 'points_to_win'];

    /** @return array{core: array, teams: list<array>, roles: list<array>, objectives: list<array>, modes: list<array>} */
    public static function payload(array $game): array
    {
        $core = (array) ($game['core'] ?? []);
        $out  = ['core' => [], 'teams' => [], 'roles' => [], 'objectives' => [], 'modes' => []];
        foreach (self::CORE as $k) {
            $v = $core[$k] ?? null;
            $out['core'][$k] = is_int($v) || is_string($v) ? $v : null;
        }
        $out['core']['title'] = (string) ($core['title'] ?? '');
        foreach ((array) ($game['teams'] ?? []) as $t) {
            $out['teams'][] = [
                'id' => (int) ($t['id'] ?? 0), 'name' => (string) ($t['name'] ?? ''), 'color' => (string) ($t['color'] ?? ''),
                'lives_mode' => is_string($t['lives_mode'] ?? null) && $t['lives_mode'] !== '' ? $t['lives_mode'] : null,
                'lives_count' => isset($t['lives_count']) && $t['lives_count'] !== '' ? (int) $t['lives_count'] : null,
                'lives_formula' => is_string($t['lives_formula'] ?? null) && $t['lives_formula'] !== '' ? $t['lives_formula'] : null,
                'respawn_trigger' => is_string($t['respawn_trigger'] ?? null) && $t['respawn_trigger'] !== '' ? $t['respawn_trigger'] : null,
                'respawn_seconds' => isset($t['respawn_seconds']) && $t['respawn_seconds'] !== '' ? (int) $t['respawn_seconds'] : null,
            ];
        }
        foreach ((array) ($game['roles'] ?? []) as $r) {
            $out['roles'][] = [
                'id' => (int) ($r['id'] ?? 0), 'name' => (string) ($r['name'] ?? ''), 'point_value' => isset($r['point_value']) ? (int) $r['point_value'] : null,
                'lives_count' => isset($r['lives_count']) ? (int) $r['lives_count'] : null, 'respawn_seconds' => isset($r['respawn_seconds']) ? (int) $r['respawn_seconds'] : null,
                'count_mode' => is_string($r['count_mode'] ?? null) && $r['count_mode'] !== '' ? $r['count_mode'] : null,
            ];
        }
        foreach ((array) ($game['objectives'] ?? []) as $o) {
            $out['objectives'][] = ['label' => (string) ($o['label'] ?? '') !== '' ? (string) $o['label'] : (string) (BattleGameCatalog::OBJECTIVE_TYPES[$o['type'] ?? '']['label'] ?? 'Objective'),
                'points' => isset($o['points']) ? (int) $o['points'] : null,
                'role' => is_string($o['role'] ?? null) && $o['role'] !== '' ? $o['role'] : 'win',
                'win_target' => self::winTarget((array) ($o['params'] ?? [])),
                'stage' => isset($o['stage']) && (int) $o['stage'] > 0 ? (int) $o['stage'] : null];
        }
        foreach ((array) ($game['modes'] ?? []) as $m) {
            $out['modes'][] = ['mode' => (string) ($m['mode'] ?? ''), 'respawn_seconds' => isset($m['respawn_seconds']) ? (int) $m['respawn_seconds'] : null];
        }
        return $out;
    }

    /** The first of WIN_PARAMS that is a positive whole number, else null. */
    private static function winTarget(array $params): ?int
    {
        foreach (self::WIN_PARAMS as $k) {
            $v = $params[$k] ?? null;
            if ((is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v > 0) {
                return (int) $v;
            }
        }
        return null;
    }

    /** mode key => label for the modes this game has. */
    public static function modeLabels(array $game): array
    {
        $out = [];
        foreach ((array) ($game['modes'] ?? []) as $m) {
            $k = (string) ($m['mode'] ?? '');
            if (isset(BattleGameCatalog::MODES[$k])) {
                $out[$k] = (string) BattleGameCatalog::MODES[$k];
            }
        }
        return $out;
    }
}
