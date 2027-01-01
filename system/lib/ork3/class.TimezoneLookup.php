<?php

/**
 * Which timezone is this place in? Answers from a bundled copy of the
 * timezone-boundary-builder polygons, so it needs no network and no quota.
 *
 * The borders are simplified: a point within a few hundred metres of one can
 * land on the wrong side. tools/timezone-boundaries/build.py makes the data file
 * and describes its format.
 */
class TimezoneLookup
{
    public const DATA_FILE = __DIR__ . '/data/timezone-boundaries.bin';

    /** @var array{scale: int, zones: list<string>, polygons: list<list<int>>, release: string}|null */
    private static ?array $index = null;
    private static string $body = '';
    /** @var array<int, list<list<int>>> decoded polygons: rings of x0, y0, x1, y1, ... */
    private static array $rings = array();

    /** The IANA timezone at a coordinate, or null at sea or for an invalid coordinate. */
    public static function at(float $lat, float $lng): ?string
    {
        if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            return null;
        }
        self::load();
        $x = $lng * self::$index['scale'];
        $y = $lat * self::$index['scale'];
        foreach (self::$index['polygons'] as $i => $p) {
            if ($x < $p[1] || $x > $p[3] || $y < $p[2] || $y > $p[4]) {
                continue;
            }
            if (self::contains($i, $x, $y)) {
                return self::$index['zones'][$p[0]];
            }
        }
        return null;
    }

    /** The timezone-boundary-builder release the data came from. */
    public static function release(): string
    {
        self::load();
        return self::$index['release'];
    }

    private static function load(): void
    {
        if (self::$index !== null) {
            return;
        }
        $raw = file_get_contents(self::DATA_FILE);
        $eol = $raw === false ? false : strpos($raw, "\n");
        if ($eol === false) {
            throw new RuntimeException('Cannot read ' . self::DATA_FILE);
        }
        self::$index = json_decode(substr($raw, 0, $eol), true, 512, JSON_THROW_ON_ERROR);
        self::$body  = substr($raw, $eol + 1);
    }

    /** Even-odd rule over every ring, so a point in a hole counts as outside. */
    private static function contains(int $polygon, float $x, float $y): bool
    {
        $inside = false;
        foreach (self::$rings[$polygon] ??= self::decode($polygon) as $ring) {
            $n  = count($ring);
            $xj = $ring[$n - 2];
            $yj = $ring[$n - 1];
            for ($i = 0; $i < $n; $i += 2) {
                $xi = $ring[$i];
                $yi = $ring[$i + 1];
                if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                    $inside = !$inside;
                }
                $xj = $xi;
                $yj = $yi;
            }
        }
        return $inside;
    }

    private static function decode(int $polygon): array
    {
        $pos  = self::$index['polygons'][$polygon][5];
        $next = static function () use (&$pos): int {
            $n = 0;
            $shift = 0;
            do {
                $byte = ord(self::$body[$pos++]);
                $n |= ($byte & 127) << $shift;
                $shift += 7;
            } while ($byte > 127);
            return $n;
        };
        $rings = array();
        for ($r = $next(); $r > 0; $r--) {
            $ring = array();
            $x = 0;
            $y = 0;
            for ($points = $next(); $points > 0; $points--) {
                $dx = $next();
                $dy = $next();
                $x += ($dx >> 1) ^ -($dx & 1);
                $y += ($dy >> 1) ^ -($dy & 1);
                $ring[] = $x;
                $ring[] = $y;
            }
            if ($ring) {
                $rings[] = $ring;
            }
        }
        return $rings;
    }
}
