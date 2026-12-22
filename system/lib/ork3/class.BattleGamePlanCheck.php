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
    /** Minutes between two games (water, moving props, a short briefing) unless the organiser changes it. */
    public const DEFAULT_CHANGEOVER = 5;
    public const MAX_CHANGEOVER     = 60;

    /**
     * @param list<array{sort?: int, minutes: ?int, backup?: bool, players?: array{min: ?int, max: ?int}, game: ?array{title?: string, duration_min?: ?int,
     *        duration_max?: ?int, setup_minutes?: ?int, briefing_minutes?: ?int, reeves_min?: ?int, intensity?: ?int,
     *        newcomer_ok?: ?int, modes?: list<string>, objective_types?: list<string>, props?: list<array{kind: string, label: string}>}}> $items
     * @param array{headcount?: ?int, changeover?: ?int} $opts headcount: players the organiser expects; changeover: minutes between games (default 5)
     * @return array{total_minutes: int, total_minutes_max: int, changeover_minutes: int, reeves_needed: ?int, headcount: ?int, changeovers: list<array{after_sort: int, props_needed: list<string>}>,
     *         variety: list<array>, warnings: list<string>, item_notes: list<array{sort: int, note: string}>}
     */
    public static function analyze(array $items, array $opts = []): array
    {
        $items = array_values($items);
        $headcount = isset($opts['headcount']) && (int) $opts['headcount'] > 0 ? (int) $opts['headcount'] : null;
        $change = self::cleanChangeover($opts['changeover'] ?? null);
        $low = 0;
        $high = 0;
        $active = 0;
        $reeves = null;
        $variety = [];
        $backups = [];
        $notes = [];
        $warnings = [];
        foreach ($items as $i => $it) {
            $g = $it['game'] ?? null;
            $sort = (int) ($it['sort'] ?? $i);
            if (empty($it['backup'])) {
                [$lo, $hi] = self::minutesRange($it);
                $low += $lo;
                $high += $hi;
                $active++;
                $r = is_array($g) && isset($g['reeves_min']) && (int) $g['reeves_min'] > 0 ? (int) $g['reeves_min'] : null;
                if ($r !== null && ($reeves === null || $r > $reeves)) {
                    $reeves = $r;
                }
            }
            if ($headcount !== null && is_array($g) && is_array($it['players'] ?? null) && empty($it['backup'])) {
                $pmin = isset($it['players']['min']) ? (int) $it['players']['min'] : 0;
                $pmax = isset($it['players']['max']) ? (int) $it['players']['max'] : 0;
                $title = (string) ($g['title'] ?? 'A game');
                if ($pmin > 0 && $headcount < $pmin) {
                    $notes[] = ['sort' => $sort, 'note' => 'Needs ' . $pmin . ' or more; you expect ' . $headcount];
                    $warnings[] = $title . ' needs ' . $pmin . ' or more players; you expect ' . $headcount;
                } elseif ($pmax > 0 && $headcount > $pmax) {
                    $notes[] = ['sort' => $sort, 'note' => 'Holds ' . $pmax . ' at most; you expect ' . $headcount];
                    $warnings[] = $title . ' holds ' . $pmax . ' players at most; you expect ' . $headcount;
                }
            }
            $variety[] = [
                'sort' => $sort, 'intensity' => is_array($g) && isset($g['intensity']) ? (int) $g['intensity'] : null,
                'modes' => is_array($g) ? array_values((array) ($g['modes'] ?? [])) : [],
                'objective_types' => is_array($g) ? array_values((array) ($g['objective_types'] ?? [])) : [],
            ];
            $backups[] = !empty($it['backup']);
        }
        $changeMinutes = max(0, $active - 1) * $change;
        $low += $changeMinutes;
        $high += $changeMinutes;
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
        $run = 0;
        foreach ($variety as $vi => $v) {
            if ($backups[$vi]) {
                continue;
            }
            $run = $v['intensity'] !== null && $v['intensity'] >= self::HARD_INTENSITY ? $run + 1 : 0;
            if ($run >= 3) {
                $warnings[] = 'Three hard games in a row';
                break;
            }
        }
        $seen = array_filter($items, static fn ($it) => is_array($it['game'] ?? null) && empty($it['backup']));
        if ($seen) {
            $ok = false;
            foreach ($seen as $it) {
                // Only a game that says yes to "Suits newcomers" counts; not stated is not a newcomer game.
                $ok = $ok || (int) ($it['game']['newcomer_ok'] ?? 0) === 1;
            }
            if (!$ok) {
                $warnings[] = 'Nothing here for newcomers';
            }
        }
        if ($high > self::LONG_MINUTES) {
            $warnings[] = 'This plan runs over four hours';
        }
        return ['total_minutes' => $low, 'total_minutes_max' => $high, 'changeover_minutes' => $change, 'reeves_needed' => $reeves, 'headcount' => $headcount,
            'changeovers' => $changeovers, 'variety' => $variety, 'warnings' => $warnings, 'item_notes' => $notes];
    }

    /** Minutes between games: a whole number 0..MAX_CHANGEOVER, the default when not given or not a number. */
    public static function cleanChangeover($v): int
    {
        if ($v === null || $v === '' || !(is_int($v) || (is_string($v) && ctype_digit($v)))) {
            return self::DEFAULT_CHANGEOVER;
        }
        return max(0, min(self::MAX_CHANGEOVER, (int) $v));
    }

    /**
     * Low and high minutes of one item. Its own figure is both. Else the game: duration_min (high: duration_max, else duration_min), plus
     * setup and briefing; unknown parts count as zero.
     *
     * @return array{0: int, 1: int}
     */
    public static function minutesRange(array $item): array
    {
        if (($item['minutes'] ?? null) !== null) {
            $m = max(0, (int) $item['minutes']);
            return [$m, $m];
        }
        $g = $item['game'] ?? null;
        if (!is_array($g)) {
            return [0, 0];
        }
        $extra = max(0, (int) ($g['setup_minutes'] ?? 0)) + max(0, (int) ($g['briefing_minutes'] ?? 0));
        $lo = max(0, (int) ($g['duration_min'] ?? 0));
        $hi = isset($g['duration_max']) && (int) $g['duration_max'] > 0 ? max($lo, (int) $g['duration_max']) : $lo;
        return [$lo + $extra, $hi + $extra];
    }

    /** Minutes of one item (the low end): its own figure, else the game's duration plus setup and briefing; unknown parts count as zero. */
    public static function minutesOf(array $item): int
    {
        return self::minutesRange($item)[0];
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
