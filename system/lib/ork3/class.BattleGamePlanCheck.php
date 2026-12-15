<?php

/**
 * BattleGamePlanCheck — CA-05: what a game-day plan adds up to. Pure. `analyze()` takes the plan's items with the facts of each game the
 * reader may see (a game they may not see is null and counts only its minutes) and returns the total time, what to carry between
 * games, a variety line per game and plain warnings. It invents nothing: every figure comes from a stored field. Cuttable with CA-05.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGamePlanCheck
{
    public const HARD_INTENSITY = 4;
    public const LONG_MINUTES   = 240;
    public const NEWCOMER_AUDIENCES = ['all_ages', 'newcomer', 'teaching'];

    /**
     * @param list<array{sort?: int, minutes: ?int, game: ?array{title?: string, duration_min?: ?int, setup_minutes?: ?int, intensity?: ?int,
     *        audience?: ?string, modes?: list<string>, objective_types?: list<string>, props?: list<array{kind: string, label: string}>}}> $items
     * @return array{total_minutes: int, changeovers: list<array{after_sort: int, props_needed: list<string>}>, variety: list<array>, warnings: list<string>}
     */
    public static function analyze(array $items): array
    {
        $items = array_values($items);
        $total = 0;
        $variety = [];
        foreach ($items as $i => $it) {
            $g = $it['game'] ?? null;
            $sort = (int) ($it['sort'] ?? $i);
            $total += self::minutesOf($it);
            $variety[] = [
                'sort' => $sort, 'intensity' => is_array($g) && isset($g['intensity']) ? (int) $g['intensity'] : null,
                'modes' => is_array($g) ? array_values((array) ($g['modes'] ?? [])) : [],
                'objective_types' => is_array($g) ? array_values((array) ($g['objective_types'] ?? [])) : [],
            ];
        }
        $changeovers = [];
        for ($i = 0; $i + 1 < count($items); $i++) {
            $prev = self::propSet($items[$i]['game'] ?? null);
            $need = [];
            foreach (self::propList($items[$i + 1]['game'] ?? null) as $label => $key) {
                if (!isset($prev[$key])) {
                    $need[] = $label;
                }
            }
            $changeovers[] = ['after_sort' => (int) ($items[$i]['sort'] ?? $i), 'props_needed' => $need];
        }
        $warnings = [];
        $run = 0;
        foreach ($variety as $v) {
            $run = $v['intensity'] !== null && $v['intensity'] >= self::HARD_INTENSITY ? $run + 1 : 0;
            if ($run >= 3) {
                $warnings[] = 'Three hard games in a row';
                break;
            }
        }
        $seen = array_filter($items, static fn($it) => is_array($it['game'] ?? null));
        if ($seen) {
            $ok = false;
            foreach ($seen as $it) {
                $ok = $ok || in_array($it['game']['audience'] ?? null, self::NEWCOMER_AUDIENCES, true);
            }
            if (!$ok) {
                $warnings[] = 'Nothing here for newcomers';
            }
        }
        if ($total > self::LONG_MINUTES) {
            $warnings[] = 'This plan runs over four hours';
        }
        return ['total_minutes' => $total, 'changeovers' => $changeovers, 'variety' => $variety, 'warnings' => $warnings];
    }

    /** Minutes of one item: its own figure, else the game's duration plus setup; unknown parts count as zero. */
    public static function minutesOf(array $item): int
    {
        if (($item['minutes'] ?? null) !== null) {
            return max(0, (int) $item['minutes']);
        }
        $g = $item['game'] ?? null;
        return is_array($g) ? max(0, (int) ($g['duration_min'] ?? 0)) + max(0, (int) ($g['setup_minutes'] ?? 0)) : 0;
    }

    /** @return array<string, true> lower-cased "kind|label" keys of the game's props */
    private static function propSet($g): array
    {
        return array_fill_keys(array_values(self::propList($g)), true);
    }

    /** @return array<string, string> label => key */
    private static function propList($g): array
    {
        $out = [];
        if (is_array($g)) {
            foreach ((array) ($g['props'] ?? []) as $p) {
                $label = trim((string) ($p['label'] ?? ''));
                if ($label !== '') {
                    $out[$label] = mb_strtolower((string) ($p['kind'] ?? '') . '|' . $label);
                }
            }
        }
        return $out;
    }
}
