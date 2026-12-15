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
        'round_minutes_min', 'round_minutes_max', 'time_limit', 'time_limit_max', 'secret_timing', 'timing_note',
    ];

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
            $out['teams'][] = ['id' => (int) ($t['id'] ?? 0), 'name' => (string) ($t['name'] ?? ''), 'color' => (string) ($t['color'] ?? '')];
        }
        foreach ((array) ($game['roles'] ?? []) as $r) {
            $out['roles'][] = [
                'id' => (int) ($r['id'] ?? 0), 'name' => (string) ($r['name'] ?? ''), 'point_value' => isset($r['point_value']) ? (int) $r['point_value'] : null,
                'lives_count' => isset($r['lives_count']) ? (int) $r['lives_count'] : null, 'respawn_seconds' => isset($r['respawn_seconds']) ? (int) $r['respawn_seconds'] : null,
            ];
        }
        foreach ((array) ($game['objectives'] ?? []) as $o) {
            $out['objectives'][] = ['label' => (string) ($o['label'] ?? '') !== '' ? (string) $o['label'] : (string) (BattleGameCatalog::OBJECTIVE_TYPES[$o['type'] ?? '']['label'] ?? 'Objective'),
                'points' => isset($o['points']) ? (int) $o['points'] : null];
        }
        foreach ((array) ($game['modes'] ?? []) as $m) {
            $out['modes'][] = ['mode' => (string) ($m['mode'] ?? ''), 'respawn_seconds' => isset($m['respawn_seconds']) ? (int) $m['respawn_seconds'] : null];
        }
        return $out;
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
