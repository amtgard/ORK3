<?php

/**
 * BattleGameRandom — CA-03, "Surprise me" (phase 9). `pick()` is pure: weighted choice among ranked rows with a caller-supplied
 * random source, so tests are deterministic. `draw()` gets the rows for a viewer (library search, or the suggestion ranking) and
 * picks one; it reads only through BattleGame::search / suggest, so a viewer is only ever handed a game they may see.
 * Cuttable with CA-03: nothing in the core refers to this class.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameRandom
{
    /** Tier weights; a row with no tier (a library search) weighs like "fits". */
    public const WEIGHTS = ['great' => 6, 'fits' => 3, 'stretch' => 1, '' => 3];
    /** A game played within this many days is a quarter as likely (never below one). */
    public const RECENT_DAYS = 14;
    /** Longest exclude list the action accepts. */
    public const EXCLUDE_MAX = 50;
    /** Rows read from the library to choose among: a window of this many, at a random place when the library has more. */
    public const POOL = 100;

    /** The weight of one row. */
    public static function weight(array $row): int
    {
        $w = self::WEIGHTS[(string) ($row['tier'] ?? '')] ?? self::WEIGHTS[''];
        $d = $row['last_played'] ?? null;
        if (is_int($d) || (is_string($d) && ctype_digit($d))) {
            if ((int) $d <= self::RECENT_DAYS) {
                $w = max(1, intdiv($w, 4));
            }
        }
        return $w;
    }

    /**
     * $rows: ranked rows (id, optional tier and last_played in days); $exclude: ids shown this session; $rand: fn(int $max): int giving
     * 0 <= n < $max. Returns one row or null when nothing is left.
     */
    public static function pick(array $rows, array $exclude, callable $rand): ?array
    {
        $skip = array_flip(array_map('intval', $exclude));
        $pool = [];
        $sum  = 0;
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            if ($id <= 0 || isset($skip[$id])) {
                continue;
            }
            $w = self::weight($r);
            $pool[] = [$r, $w];
            $sum += $w;
            $skip[$id] = true;   // a duplicate id is one entry
        }
        if ($sum <= 0) {
            return null;
        }
        $n = (int) $rand($sum);
        $n = max(0, min($sum - 1, $n));
        foreach ($pool as [$r, $w]) {
            if ($n < $w) {
                return $r;
            }
            $n -= $w;
        }
        return null;
    }

    /** The cleaned exclude list from a request: at most EXCLUDE_MAX positive integers. */
    public static function cleanExclude($raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $v) {
            if ((is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v > 0 && count($out) < self::EXCLUDE_MAX) {
                $out[(int) $v] = (int) $v;
            }
        }
        return array_values($out);
    }

    /**
     * @param string $mode  'library' ($input is the library filters) or 'suggest' ($input is the suggestion request)
     * @return array Status 0, Game (null|{id,title,summary_line,total_min,total_max,tier,why}), Remaining int | Status 1
     */
    public static function draw(array $viewer, string $mode, array $input, array $exclude, callable $rand, ?BattleGame $bg = null): array
    {
        $bg   = $bg ?? new BattleGame();
        $rows = [];
        if ($mode === 'suggest') {
            $req = BattleGame::normalizeSuggest($input);
            $r   = $bg->suggest($viewer, $req);
            if ((int) ($r['Status'] ?? 1) !== 0) {
                return ['Status' => 1, 'Error' => (string) ($r['Error'] ?? 'Not available.')];
            }
            foreach (['great', 'fits', 'stretch'] as $tier) {
                foreach ((array) ($r['Tiers'][$tier] ?? []) as $row) {
                    $rows[] = $row;
                }
            }
        } elseif ($mode === 'library') {
            unset($input['page'], $input['per_page']);
            $r = $bg->search($viewer, $input, 0, self::POOL);
            if ((int) ($r['Status'] ?? 1) !== 0) {
                return ['Status' => 1, 'Error' => (string) ($r['Error'] ?? 'Not available.')];
            }
            // A library bigger than the pool: read a random window of POOL rows across the whole result, so no game is out of reach (review M8).
            $total = (int) ($r['Total'] ?? 0);
            if ($total > self::POOL) {
                $offset = max(0, min($total - self::POOL, (int) $rand($total - self::POOL + 1)));
                if ($offset > 0) {
                    $r = $bg->search($viewer, $input, $offset, self::POOL);
                    if ((int) ($r['Status'] ?? 1) !== 0) {
                        return ['Status' => 1, 'Error' => (string) ($r['Error'] ?? 'Not available.')];
                    }
                }
            }
            $rows = (array) ($r['Rows'] ?? []);
        } else {
            return ['Status' => 1, 'Error' => 'Bad request.'];
        }
        $skip = array_flip($exclude);
        $left = count(array_filter($rows, static fn($x) => !isset($skip[(int) ($x['id'] ?? 0)])));
        $one  = self::pick($rows, $exclude, $rand);
        if ($one === null) {
            return ['Status' => 0, 'Error' => '', 'Game' => null, 'Remaining' => 0, 'Seen' => count($rows) > 0];
        }
        return ['Status' => 0, 'Error' => '', 'Remaining' => max(0, $left - 1), 'Seen' => true, 'Game' => [
            'id' => (int) $one['id'], 'title' => (string) ($one['title'] ?? ''), 'summary_line' => (string) ($one['summary_line'] ?? ''),
            'total_min' => $one['total_min'] ?? null, 'total_max' => $one['total_max'] ?? null,
            'tier' => (string) ($one['tier'] ?? ''), 'why' => array_values(array_map('strval', (array) ($one['why'] ?? []))),
        ]];
    }
}
