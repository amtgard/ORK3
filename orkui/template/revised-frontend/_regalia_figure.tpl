<?php
/*
 * The measuring drawings. Include it once, then call:
 *
 *   rg_figure(array $measureKeys, string $silhouette, array $choices): string
 *
 * It returns one <svg class="rg-fig"> for each view the measurements need
 * (head_front, body_front, body_back, arm_bent, hand, leg), holding the body
 * and, for each measurement, its line in <g class="rg-line" data-line="{key}">
 * and its number in <g class="rg-dot" data-dot="{key}">. A solid line runs in front, a dashed one behind.
 * $choices is piece choice => option; sash_side 'right' mirrors the sash.
 *
 * Each line carries its close-up as data-crop, a viewBox; the drawing's whole
 * viewBox is data-full. Badges keep their size through --rg-k, the drawing
 * units in one badge unit, so whoever changes the viewBox sets --rg-k too.
 *
 * Head and body follow the silhouette and share one grid: 120 wide, centre
 * x 60, feet near y 252. The arm, hand and leg are one outline for everybody.
 * The drawings are hidden from screen readers: the list holds the same content.
 */
if (!function_exists('rg_figure')) {
    /** Half-widths at shoulder, chest, waist and hip, per silhouette. */
    function rg_fig_widths(string $shape): array
    {
        $t = [
            'tapered'  => [33, 27, 18, 20],
            'straight' => [27, 22, 20, 22],
            'curved'   => [25, 23, 15, 28],
            'full'     => [31, 31, 32, 33],
        ];
        [$s, $c, $w, $h] = $t[$shape] ?? $t['straight'];
        return ['S' => $s, 'C' => $c, 'W' => $w, 'H' => $h];
    }

    function rg_fig_n(float $v): string
    {
        $s = number_format($v, 2, '.', '');

        return rtrim(rtrim($s, '0'), '.');
    }

    /**
     * Turns one half outline into a closed, mirrored path in figure units.
     * $half: list of [cmd, ...points], starting after $start, right side only.
     */
    function rg_fig_mirror_path(array $start, array $half): string
    {
        $fmt = fn (array $p): string => rg_fig_n($p[0]) . ' ' . rg_fig_n($p[1]);
        $mir = fn (array $p): array => [120 - $p[0], $p[1]];
        $d = 'M' . $fmt($start);
        $pts = [$start];
        foreach ($half as $seg) {
            $cmd = array_shift($seg);
            $d .= ' ' . $cmd . implode(' ', array_map($fmt, $seg));
            $pts[] = end($seg);
        }
        // Walk back up the left side: each segment reversed and mirrored.
        for ($i = count($half) - 1; $i >= 0; $i--) {
            $seg = $half[$i];
            $cmd = array_shift($seg);
            $from = $pts[$i];
            $ctrl = array_reverse(array_slice($seg, 0, -1));
            $d .= ' ' . $cmd . implode(' ', array_map($fmt, array_map($mir, array_merge($ctrl, [$from]))));
        }
        return $d . ' Z';
    }

    /** Body (torso, legs, neck) and arm outlines, in figure units. */
    function rg_fig_body(string $shape): array
    {
        ['S' => $S, 'C' => $C, 'W' => $W, 'H' => $H] = rg_fig_widths($shape);
        $x = fn (float $o): float => 60 + $o;
        $K = 0.5 * $H + 5;          // outer knee
        $A = 9 + ($H - 20) * 0.15;  // outer ankle
        $torso = rg_fig_mirror_path([65.5, 32], [
            ['L', [65.5, 43]],
            ['C', [$x(5.5 + ($S - 5.5) * 0.38), 46.5], [$x($S - 4.5), 49.5], [$x($S), 56]],
            ['C', [$x($S + 1.2), 61], [$x($C + 0.8), 65], [$x($C), 72]],
            ['C', [$x($C), 88], [$x($W), 98], [$x($W), 112]],
            ['C', [$x($W), 124], [$x($H), 128], [$x($H), 140]],
            ['C', [$x($H), 160], [$x($K + 1.5), 178], [$x($K), 196]],
            ['C', [$x($K - 1), 214], [$x($A + 0.5), 232], [$x($A), 245]],
            ['Q', [$x($A + 0.4), 252.5], [$x(($A + 3) / 2), 252.5]],
            ['Q', [$x(3), 252.5], [$x(3), 246]],
            ['C', [$x(2.6), 222], [$x(3.2), 186], [$x(1.8), 158]],
            ['Q', [$x(1), 151.5], [60, 151.5]],
        ]);

        $eo = max($S + 1.5, $C + 8, $W + 12.5);   // elbow, outer
        $wo = max($S - 1, $H + 10, $C + 5);       // wrist, outer
        $ei = $eo - 9;
        $wi = $wo - 7;
        $arm = function (int $side) use ($S, $C, $eo, $wo, $ei, $wi): string {
            $p = fn (float $o, float $y): string => rg_fig_n(60 + $side * $o) . ' ' . rg_fig_n($y);
            return 'M' . $p($S - 7, 60)
                . ' C' . $p($S - 3, 53.5) . ' ' . $p($S + 2.5, 54.5) . ' ' . $p($S + 3.5, 63)
                . ' C' . $p($S + 4.2, 76) . ' ' . $p($eo, 92) . ' ' . $p($eo, 108)
                . ' C' . $p($eo, 124) . ' ' . $p($wo, 134) . ' ' . $p($wo, 148)
                . ' C' . $p($wo + 0.3, 155) . ' ' . $p($wo - 1.5, 158) . ' ' . $p($wo - 3.5, 158)
                . ' C' . $p($wi + 0.5, 158) . ' ' . $p($wi - 0.4, 154) . ' ' . $p($wi, 148)
                . ' C' . $p($wi, 136) . ' ' . $p($ei, 124) . ' ' . $p($ei, 110)
                . ' C' . $p($ei, 94) . ' ' . $p($C + 1, 82) . ' ' . $p($C - 0.5, 72) . ' Z';
        };

        return ['torso' => $torso, 'arms' => [$arm(1), $arm(-1)]];
    }

    /** Half-width of the torso at a height between waist (112) and hip (140). */
    function rg_fig_belt_hw(array $wd, float $y): float
    {
        $t = max(0, min(1, ($y - 112) / 28));
        $e = $t * $t * (3 - 2 * $t);
        return $wd['W'] + ($wd['H'] - $wd['W']) * $e;
    }

    /** A limb: the outline around two circles [x, y, radius]. */
    function rg_fig_limb(array $a, array $b): string
    {
        [$x1, $y1, $r1] = $a;
        [$x2, $y2, $r2] = $b;
        $along = atan2($y2 - $y1, $x2 - $x1);
        $lean = acos(($r1 - $r2) / hypot($x2 - $x1, $y2 - $y1));
        $at = static fn (float $x, float $y, float $r, float $angle): string => rg_fig_n($x + $r * cos($angle)) . ' ' . rg_fig_n($y + $r * sin($angle));

        return 'M' . $at($x1, $y1, $r1, $along + $lean) . ' L' . $at($x2, $y2, $r2, $along + $lean)
            . ' A' . rg_fig_n($r2) . ' ' . rg_fig_n($r2) . ' 0 0 0 ' . $at($x2, $y2, $r2, $along - $lean)
            . ' L' . $at($x1, $y1, $r1, $along - $lean)
            . ' A' . rg_fig_n($r1) . ' ' . rg_fig_n($r1) . ' 0 1 0 ' . $at($x1, $y1, $r1, $along + $lean) . ' Z';
    }

    /**
     * What is drawn under the lines in one view.
     *
     * @return array{full: string, fill: list<string>, detail: list<string>} viewBox, solid shapes, faint guide marks
     */
    function rg_fig_view(string $view, string $shape): array
    {
        if ($view === 'arm_bent') {
            // Hand on hip above; a straight arm, palm up, below.
            return ['full' => '0 0 140 200', 'fill' => [
                'M82 16 C98 6 118 3 144 3 L144 122 L108 122 C101 100 101 66 95 46 Z',
                rg_fig_limb([86, 28, 13], [26, 74, 8.5]),
                rg_fig_limb([26, 74, 8.5], [46, 84, 9.6]), rg_fig_limb([46, 84, 9.6], [88, 104, 5.6]),
                rg_fig_limb([88, 104, 5.6], [108, 109, 6.5]),
                rg_fig_limb([-6, 172, 10.5], [32, 172, 9]),
                rg_fig_limb([32, 172, 9], [54, 171, 9.8]), rg_fig_limb([54, 171, 9.8], [98, 172, 5.6]),
                rg_fig_limb([98, 172, 6], [114, 172, 7.5]), rg_fig_limb([114, 167.5, 2.6], [131, 166.5, 2]),
                rg_fig_limb([114, 172, 2.7], [134, 172, 2.1]), rg_fig_limb([114, 176.5, 2.6], [130, 177.5, 2]),
            ], 'detail' => []];
        }
        if ($view === 'hand') {
            return ['full' => '0 8 120 150', 'fill' => [
                rg_fig_limb([60, 172, 15.5], [60, 124, 12.2]), rg_fig_limb([60, 104, 19], [60, 86, 22]), rg_fig_limb([60, 124, 12.2], [60, 104, 19]),
                rg_fig_limb([43.5, 76, 5.7], [37, 38, 4.6]), rg_fig_limb([54.5, 72, 5.8], [52.5, 26, 4.8]),
                rg_fig_limb([66, 72, 5.7], [68.5, 31, 4.6]), rg_fig_limb([77, 78, 5], [85, 48, 4.1]),
                rg_fig_limb([46, 106, 9], [20, 80, 5.6]),
            ], 'detail' => ['M49 118.5 Q60 121.5 71 118.5', 'M48 112 C60 104 58 92 44 87', 'M78 91 C68 96 58 95 50 88']];
        }
        if ($view === 'leg') {
            return ['full' => '10 6 100 150', 'fill' => [
                rg_fig_limb([60, -14, 24], [60, 46, 15.2]), rg_fig_limb([60, 46, 15.2], [60, 78, 16.4]), rg_fig_limb([60, 78, 16.4], [61, 140, 8.4]),
                rg_fig_limb([61, 142, 8.6], [66, 158, 9.5]),
            ], 'detail' => ['M51 40 C51 33 69 33 69 40', 'M52 47 C53 53 67 53 68 47']];
        }

        $body = rg_fig_body($shape);
        ['S' => $S, 'H' => $H] = rg_fig_widths($shape);
        $head = 'M48 21 A12 14.5 0 1 1 72 21 A12 14.5 0 1 1 48 21 Z';
        $ear = static fn (int $side): string => 'M' . (60 + $side * 11) . ' 18.4 C' . (60 + $side * 14.6) . ' 16.8 ' . (60 + $side * 14.2) . ' 26 ' . (60 + $side * 11) . ' 25.8 Z';
        $fill = [...$body['arms'], $body['torso'], $ear(-1), $ear(1), $head];
        if ($view === 'body_back') {
            $blade = static fn (int $side): string => 'M' . rg_fig_n(60 + $side * 0.28 * $S) . ' 62 C' . rg_fig_n(60 + $side * 0.22 * $S) . ' 70 ' . rg_fig_n(60 + $side * 0.34 * $S) . ' 80 ' . rg_fig_n(60 + $side * 0.56 * $S) . ' 80';

            return ['full' => '6 -4 108 264', 'fill' => $fill, 'detail' => ['M60 50 L60 122', $blade(-1), $blade(1)]];
        }
        $knee = (0.5 * $H + 8) / 2;
        $cap = static fn (int $side): string => 'M' . rg_fig_n(60 + $side * $knee - 4) . ' 197 Q' . rg_fig_n(60 + $side * $knee) . ' 201.5 ' . rg_fig_n(60 + $side * $knee + 4) . ' 197';

        return [
            'full' => $view === 'head_front' ? '18 -6 84 74' : '6 -4 108 264',
            'fill' => $fill,
            'detail' => ['M53.6 21.5 Q55.3 20.3 57 21.5', 'M63 21.5 Q64.7 20.3 66.4 21.5', 'M60 22.5 L59.2 26.4 L60.6 26.6', 'M57.2 30.2 Q60 31.6 62.8 30.2', $cap(-1), $cap(1)],
        ];
    }

    /**
     * Every measurement line, in catalog order, so its position is its number.
     *
     * @return array<string, array{view: string, front: string, back: string, ticks: string, badge: array{0: float, 1: float}, crop: string}>
     */
    function rg_fig_lines(string $shape): array
    {
        $wd = rg_fig_widths($shape);
        ['S' => $S, 'C' => $C, 'W' => $W, 'H' => $H] = $wd;
        $n = 'rg_fig_n';
        $p = static fn (float $x, float $y): string => $n($x) . ' ' . $n($y);
        // A loop around a limb: the near half solid, the far half dashed. $badge is the end its number sits at.
        $loop = static function (string $view, string $crop, float $cx, float $cy, float $rx, float $ry, int $badge = 1, float $turn = 0) use ($n, $p): array {
            [$dx, $dy] = [$rx * cos(deg2rad($turn)), $rx * sin(deg2rad($turn))];
            [$l, $r] = [$p($cx - $dx, $cy - $dy), $p($cx + $dx, $cy + $dy)];
            $arc = 'A' . $n($rx) . ' ' . $n($ry) . ' ' . $n($turn) . ' 0 0 ';

            return ['view' => $view, 'front' => "M{$l} {$arc}{$r}", 'back' => "M{$r} {$arc}{$l}", 'ticks' => '', 'badge' => [$cx + $badge * $dx, $cy + $badge * $dy], 'crop' => $crop];
        };
        // A bar across a line's end, $half units each way along [$dx, $dy].
        $tick = static fn (float $x, float $y, float $dx, float $dy, float $half = 2.6): string => 'M' . $p($x - $half * $dx, $y - $half * $dy) . ' L' . $p($x + $half * $dx, $y + $half * $dy);
        $line = static fn (string $view, string $crop, string $front, string $ticks, array $badge): array => ['view' => $view, 'front' => $front, 'back' => '', 'ticks' => $ticks, 'badge' => $badge, 'crop' => $crop];
        // A cubic Bezier's point at $t.
        $bez = static fn (array $q, float $t): array => array_map(static fn (int $i): float => (1 - $t) ** 3 * $q[0][$i] + 3 * (1 - $t) ** 2 * $t * $q[1][$i] + 3 * (1 - $t) * $t ** 2 * $q[2][$i] + $t ** 3 * $q[3][$i], [0, 1]);

        // Beside the neck, on top of the shoulder: where the lengths down the front start.
        [$besideNeck, $top] = [7.6, 45];
        $knee = (0.5 * $H + 8) / 2;
        $sash = [[60 + 0.55 * $S, 49], [60 + 0.25 * $S, 78], [60 - 0.45 * $H, 112], [60 - $H + 1.5, 136]];

        return [
            'head' => $loop('head_front', '38 0 44 46', 60, 14.6, 11.8, 3.1),
            'head_over' => $line(
                'head_front',
                '38 -2 44 46',
                'M47.6 18.6 C46.4 -1 73.6 -1 72.4 18.6',
                $tick(47.6, 18.6, 1, 0) . ' ' . $tick(72.4, 18.6, 1, 0),
                [60, 4]
            ),
            'hood_drape' => $line(
                'head_front',
                '20 -5 80 70',
                'M' . $p(60 - $S, 55.5) . ' L46.4 17.5 C48.4 1.2 71.6 1.2 73.6 17.5 L' . $p(60 + $S, 55.5),
                $tick(60 - $S, 55.5, .94, .34) . ' ' . $tick(60 + $S, 55.5, -.94, .34),
                [73.6 + 0.4 * ($S - 13.6), 32.7]
            ),
            'neck' => $loop('body_front', '36 20 48 46', 60, 43.6, 7.4, 2.6),
            'shoulder_width' => $line(
                'body_back',
                '14 12 92 84',
                'M' . $p(60 - $S, 55) . ' Q60 51.5 ' . $p(60 + $S, 55),
                $tick(60 - $S, 55, 0, 1, 3.4) . ' ' . $tick(60 + $S, 55, 0, 1, 3.4),
                [60, 53.2]
            ),
            'shoulder_round' => $loop('body_front', '12 14 96 88', 60, 66, $S + 5.4, 4.6, -1),
            'chest' => $loop('body_front', '14 32 92 84', 60, 78, $C + 1, 3.6),
            'waist' => $loop('body_front', '14 68 92 84', 60, 112, $W + 1, 3.2, -1),
            'hip' => $loop('body_front', '14 98 92 84', 60, 140, $H + 1, 3.8, -1),
            'belt_line' => $loop('body_front', '14 82 92 84', 60, 125, rg_fig_belt_hw($wd, 125) + 2, 3.6),
            'sash_loop' => [
                'view' => 'body_front',
                'front' => 'M' . $p(...$sash[0]) . ' C' . $p(...$sash[1]) . ' ' . $p(...$sash[2]) . ' ' . $p(...$sash[3]),
                'back' => 'M' . $p(...$sash[3]) . ' C' . $p(60 - 0.15 * $H, 128) . ' ' . $p(60 + 0.62 * $S, 94) . ' ' . $p(60 + 0.55 * $S + 2.5, 49.5),
                'ticks' => '',
                'badge' => $bez($sash, .3),
                'crop' => '14 30 92 122',
            ],
            'shoulder_waist' => $line(
                'body_front',
                '18 32 84 92',
                'M' . $p(60 - $besideNeck, $top) . ' L' . $p(60 - $besideNeck + .6, 112),
                $tick(60 - $besideNeck, $top, 1, 0) . ' ' . $tick(60 - $besideNeck + .6, 112, 1, 0),
                [60 - $besideNeck + .5, 94]
            ),
            'shoulder_knee' => $line(
                'body_front',
                '10 34 100 176',
                'M' . $p(60 + $besideNeck, $top) . ' L' . $p(60 + $knee, 196),
                $tick(60 + $besideNeck, $top, 1, 0) . ' ' . $tick(60 + $knee, 196, 1, 0),
                [60 + ($besideNeck + 3 * $knee) / 4, 160]
            ),
            'shoulder_floor' => $line(
                'body_front',
                '4 34 112 228',
                'M' . $p(60 - $besideNeck - 3.4, $top + .5) . ' L' . $p(60 - $knee, 253),
                $tick(60 - $besideNeck - 3.4, $top + .5, 1, 0) . ' ' . $tick(60 - $knee, 253, 1, 0, 9),
                [60 - ($besideNeck + 3.4) * .15 - $knee * .85, 222]
            ),
            'upper_arm' => $loop('arm_bent', '14 4 96 88', 60, 47.9, 12.4, 3.8, 1, 52.5),
            'sleeve' => $line(
                'arm_bent',
                '2 4 120 118',
                'M77 17.2 L20 66.8 C11 74.5 14 80.5 24 84.6 L85.6 110.4',
                $tick(77, 17.2, .65, .76, 3.4) . ' ' . $tick(85.6, 110.4, -.42, .91, 3.4),
                [38.6, 50.6]
            ),
            'forearm' => $loop('arm_bent', '14 48 96 74', 49, 85.4, 10.8, 3.5, -1, 115.6),
            'forearm_length' => $line(
                'arm_bent',
                '4 148 134 48',
                'M32 172 L98 172',
                $tick(32, 172, 0, 1, 8) . ' ' . $tick(98, 172, 0, 1, 6),
                [65, 172]
            ),
            'wrist' => $loop('hand', '20 84 80 74', 60, 128, 13.6, 3.8),
            'hand_round' => $loop('hand', '8 26 104 100', 60, 82, 23.4, 4.8),
            'hand_length' => $line(
                'hand',
                '6 14 108 124',
                'M60 119 L52.4 21.4',
                $tick(60, 119, 1, 0, 6) . ' ' . $tick(52.4, 21.4, 1, 0, 5),
                [55.8, 64]
            ),
            'below_knee' => $loop('leg', '16 14 88 100', 60, 62, 17.2, 4.4),
        ];
    }

    /** Drawing units in one badge unit when a viewBox fills a box of about $size pixels, [width, height]. */
    function rg_fig_k(string $viewBox, array $size): string
    {
        $box = explode(' ', $viewBox);

        return number_format(max((float) $box[2] / $size[0], (float) $box[3] / $size[1]), 4, '.', '');
    }

    /** One view as an SVG: $viewBox shown, only the lines in $keys drawn. */
    function rg_fig_svg(string $view, string $shape, array $keys, array $choices, string $viewBox, array $size): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $drawing = rg_fig_view($view, $shape);
        $svg = '<svg class="rg-fig" data-view="' . $h($view) . '" data-silhouette="' . $h($shape) . '" data-full="' . $drawing['full'] . '" viewBox="' . $viewBox . '" style="--rg-k:' . rg_fig_k($viewBox, $size) . '" aria-hidden="true" focusable="false"><g class="rg-fig-body">';
        foreach ($drawing['fill'] as $d) {
            $svg .= '<path d="' . $d . '"/>';
        }
        $svg .= '</g><g class="rg-fig-detail">';
        foreach ($drawing['detail'] as $d) {
            $svg .= '<path d="' . $d . '"/>';
        }
        $svg .= '</g>';
        $all = rg_fig_lines($shape);
        $numbers = array_flip(array_keys($all));
        // Every number is drawn after every line, so no line crosses one.
        $dots = '';
        foreach ($keys as $key) {
            $line = $all[$key];
            $flip = $key === 'sash_loop' && ($choices['sash_side'] ?? '') === 'right';
            [$x, $y] = $line['badge'];
            $svg .= '<g class="rg-line" data-line="' . $h($key) . '" data-crop="' . $line['crop'] . '"><g class="rg-paths"' . ($flip ? ' transform="matrix(-1 0 0 1 120 0)"' : '') . '>';
            foreach (['back' => 'rg-behind', 'front' => 'rg-front', 'ticks' => 'rg-tick'] as $part => $class) {
                $svg .= $line[$part] === '' ? '' : '<path class="' . $class . '" d="' . $line[$part] . '"/>';
            }
            $svg .= '</g></g>';
            $dots .= '<g class="rg-dot" data-dot="' . $h($key) . '" transform="translate(' . rg_fig_n($flip ? 120 - $x : $x) . ' ' . rg_fig_n($y) . ')"><g class="rg-badge-k"><circle class="rg-badge" r="10"/><text class="rg-badge-n" y="4.2">' . ($numbers[$key] + 1) . '</text></g></g>';
        }

        return $svg . $dots . '</svg>';
    }

    /**
     * The drawings for these measurements, one whole view each. Unknown keys
     * draw nothing.
     *
     * @param list<string> $measureKeys
     * @param array<string, string> $choices piece choice => option
     */
    function rg_figure(array $measureKeys, string $silhouette, array $choices): string
    {
        $views = [];
        foreach (rg_fig_lines($silhouette) as $key => $line) {
            if (in_array($key, $measureKeys, true)) {
                $views[$line['view']][] = $key;
            }
        }
        $out = '';
        foreach ($views as $view => $keys) {
            $out .= rg_fig_svg($view, $silhouette, $keys, $choices, rg_fig_view($view, $silhouette)['full'], [240, 460]);
        }

        return $out;
    }

    /** One measurement, close up. */
    function rg_figure_closeup(string $measure, string $silhouette, array $choices): string
    {
        $line = rg_fig_lines($silhouette)[$measure];

        return rg_fig_svg($line['view'], $silhouette, [$measure], $choices, $line['crop'], [124, 136]);
    }
}
