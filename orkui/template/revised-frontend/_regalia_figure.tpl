<?php
/*
 * Regalia figure: the front-view body silhouettes, the measurement lines drawn
 * on them, and where each line's label sits. Included by Regalia_profile.tpl.
 *
 * The first include defines the geometry helpers (rg_fig_*). Every include
 * with $rgFigShape set prints one <svg class="rg-figure"> for that silhouette,
 * holding the body and, per piece, its lines, number badges and leaders.
 * $rgFigLayout is rg_fig_layout()'s result, and $rgFigNumbers maps
 * piece => key => badge number.
 *
 * Coordinates: the body is drawn on a 120-wide, 256-tall grid (centre x 60).
 * The stage the labels sit on is 600 x 540; the body maps onto it at twice the
 * size, offset (180, 10). The SVG's viewBox is the figure's own 200-wide
 * column of the stage; leaders run outside it (overflow visible) to the labels.
 * A dashed line runs around or behind the body.
 */
if (!function_exists('rg_fig_layout')) {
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
     * How the body sits on the stage for a piece: [x offset, y offset, scale].
     * Head pieces zoom in (the body below is cropped and faded); the rest show
     * the whole figure at twice its grid size. Passing a piece sets the
     * mapping the point helpers below use; passing nothing reads it.
     */
    function rg_fig_map(?string $piece = null): array
    {
        static $map = [180, 10, 2];
        if ($piece !== null) {
            $k = ['head' => 4, 'hood' => 3][$piece] ?? 2;
            $map = [300 - 60 * $k, $k > 2 ? 12 : 10, $k];
        }
        return $map;
    }

    /** A figure point as "x y" on the stage. */
    function rg_fig_p(float $x, float $y): string
    {
        [$x, $y] = rg_fig_xy($x, $y);
        return rg_fig_n($x) . ' ' . rg_fig_n($y);
    }

    /** @return array{0: float, 1: float} a figure point on the stage */
    function rg_fig_xy(float $x, float $y): array
    {
        [$ox, $oy, $k] = rg_fig_map();
        return [$ox + $k * $x, $oy + $k * $y];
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

    /** A point on a cubic Bezier at t. */
    function rg_fig_bez(array $p0, array $p1, array $p2, array $p3, float $t): array
    {
        $u = 1 - $t;
        return [
            $u * $u * $u * $p0[0] + 3 * $u * $u * $t * $p1[0] + 3 * $u * $t * $t * $p2[0] + $t * $t * $t * $p3[0],
            $u * $u * $u * $p0[1] + 3 * $u * $u * $t * $p1[1] + 3 * $u * $t * $t * $p2[1] + $t * $t * $t * $p3[1],
        ];
    }

    /**
     * Every measurement line for a silhouette, in stage coordinates:
     * key => [front: path d (solid), back: path d (dashed) or '', ticks: path d, anchors: [L, R]].
     */
    function rg_fig_lines(string $shape): array
    {
        $wd = rg_fig_widths($shape);
        ['S' => $S, 'C' => $C, 'W' => $W, 'H' => $H] = $wd;
        $P = 'rg_fig_p';
        // A level loop: front (lower) half solid, back (upper) half dashed.
        $loop = function (float $cy, float $rx, float $ry) use ($P): array {
            $l = $P(60 - $rx, $cy);
            $r = $P(60 + $rx, $cy);
            $k = rg_fig_map()[2];
            $a = rg_fig_n($k * $rx) . ' ' . rg_fig_n($k * $ry);
            return [
                'front' => "M{$l} A{$a} 0 0 0 {$r}",
                'back' => "M{$r} A{$a} 0 0 0 {$l}",
                'ticks' => '',
                'anchors' => ['L' => rg_fig_xy(60 - $rx, $cy), 'R' => rg_fig_xy(60 + $rx, $cy)],
            ];
        };
        $one = fn (array $pt): array => ['L' => rg_fig_xy($pt[0], $pt[1]), 'R' => rg_fig_xy($pt[0], $pt[1])];
        $tick = function (float $x, float $y, float $dx, float $dy): string {
            // A short bar across the line end, 3 units each way along (dx, dy).
            return 'M' . rg_fig_p($x - 3 * $dx, $y - 3 * $dy) . ' L' . rg_fig_p($x + 3 * $dx, $y + 3 * $dy);
        };

        $lines = [];
        $lines['head_circumference'] = $loop(16, 13, 3.2);

        $top = rg_fig_bez([48, 24], [47.2, -1.8], [72.8, -1.8], [72, 24], 0.5);
        $lines['head_over_top'] = [
            'front' => 'M' . $P(48, 24) . ' C' . $P(47.2, -1.8) . ' ' . $P(72.8, -1.8) . ' ' . $P(72, 24),
            'back' => '',
            'ticks' => $tick(48, 24, 1, 0) . ' ' . $tick(72, 24, 1, 0),
            'anchors' => $one($top),
        ];

        $sx = 60 + 0.5 * $S + 3;
        $sy = 43.5 + (0.5 * $S - 2.5) / ($S - 5.5) * 12.5 - 1.2;
        $hs = [[60, 5], [75.5, 5.5], [76.5, 30], [$sx, $sy]];
        $lines['head_to_shoulder'] = [
            'front' => 'M' . $P(...$hs[0]) . ' C' . $P(...$hs[1]) . ' ' . $P(...$hs[2]) . ' ' . $P(...$hs[3]),
            'back' => '',
            'ticks' => $tick(60, 5, 0, 1) . ' ' . $tick($sx, $sy, 1, -0.45),
            'anchors' => $one(rg_fig_bez($hs[0], $hs[1], $hs[2], $hs[3], 0.5)),
        ];

        $lines['neck'] = $loop(40.5, 6.4, 1.8);

        $lines['shoulder_width'] = [
            'front' => '',
            'back' => 'M' . $P(60 - $S, 55) . ' L' . $P(60 + $S, 55),
            'ticks' => $tick(60 - $S, 55, 0, 1) . ' ' . $tick(60 + $S, 55, 0, 1),
            'anchors' => ['L' => rg_fig_xy(60 - $S, 55), 'R' => rg_fig_xy(60 + $S, 55)],
        ];

        $sa = [[60 + 0.55 * $S, 49], [60 + 0.25 * $S, 78], [60 - 0.45 * $H, 112], [60 - $H + 1.5, 136]];
        $lines['sash_loop'] = [
            'front' => 'M' . $P(...$sa[0]) . ' C' . $P(...$sa[1]) . ' ' . $P(...$sa[2]) . ' ' . $P(...$sa[3]),
            'back' => 'M' . $P(...$sa[3]) . ' C' . $P(60 - 0.15 * $H, 128) . ' ' . $P(60 + 0.62 * $S, 94) . ' ' . $P(60 + 0.55 * $S + 2.5, 49.5),
            'ticks' => '',
            'anchors' => $one(rg_fig_bez($sa[0], $sa[1], $sa[2], $sa[3], 0.45)),
        ];

        $lines['belt_circumference'] = $loop(125, rg_fig_belt_hw($wd, 125) + 1.2, 2.8);
        $lines['belt_tail'] = [
            'front' => 'M' . $P(57.5, 122) . ' L' . $P(69.5, 122) . ' L' . $P(69.5, 129) . ' L' . $P(57.5, 129) . ' Z'
                . ' M' . $P(63.5, 129) . ' L' . $P(63.5, 170),
            'back' => '',
            'ticks' => $tick(63.5, 170, 1, 0),
            'anchors' => $one([63.5, 152]),
        ];

        $lines['chest'] = $loop(78, $C + 1, 3);
        $lines['waist'] = $loop(112, $W + 1, 2.8);
        $lines['hip'] = $loop(140, $H + 1, 3.2);

        $lines['hem_front'] = [
            'front' => 'M' . $P(55.5, 45.5) . ' L' . $P(54.5, 226),
            'back' => '',
            'ticks' => $tick(55.5, 45.5, 1, 0) . ' ' . $tick(54.5, 226, 1, 0),
            'anchors' => $one([54.85, 180]),
        ];
        $lines['hem_back'] = [
            'front' => '',
            'back' => 'M' . $P(64.5, 45.5) . ' L' . $P(66, 236),
            'ticks' => $tick(64.5, 45.5, 1, 0) . ' ' . $tick(66, 236, 1, 0),
            'anchors' => $one([65.6, 205]),
        ];

        return $lines;
    }

    /** Which side each piece's labels sit on. */
    function rg_fig_sides(): array
    {
        return [
            'head'    => ['head_over_top' => 'L', 'head_circumference' => 'R'],
            'hood'    => ['head_over_top' => 'L', 'head_circumference' => 'L', 'shoulder_width' => 'L', 'head_to_shoulder' => 'R', 'neck' => 'R'],
            'sash'    => ['sash_loop' => 'R'],
            'belt'    => ['belt_circumference' => 'L', 'belt_tail' => 'R'],
            'surcoat' => ['shoulder_width' => 'L', 'waist' => 'L', 'hem_front' => 'L', 'neck' => 'R', 'chest' => 'R', 'hip' => 'R', 'hem_back' => 'R'],
        ];
    }

    /**
     * Label positions on the 600 x 540 stage, per piece, for the given
     * length keys. Labels keep to their side's column, start level with their
     * line and are pushed apart so none overlap. Order is reading order
     * (top to bottom, left before right), which is also the badge number.
     *
     * @param array<string, list<string>> $keysByPiece
     * @return array<string, list<array{key: string, side: string, x: float, y: float, n: int}>>
     */
    function rg_fig_layout(array $keysByPiece): array
    {
        $W = 600;
        $H = 540;
        $boxW = 188;
        $boxH = 106;
        $gap = 8;
        $sides = rg_fig_sides();
        $out = [];
        foreach ($keysByPiece as $piece => $keys) {
            rg_fig_map($piece);
            $ref = rg_fig_lines('straight');
            $cols = ['L' => [], 'R' => []];
            foreach ($keys as $key) {
                if (!isset($ref[$key])) {
                    continue;
                }
                $side = $sides[$piece][$key] ?? 'R';
                $cols[$side][] = ['key' => $key, 'side' => $side, 'ay' => $ref[$key]['anchors'][$side][1]];
            }
            $placed = [];
            foreach ($cols as $side => $items) {
                usort($items, fn ($a, $b) => $a['ay'] <=> $b['ay']);
                $n = count($items);
                $tops = [];
                for ($i = 0; $i < $n; $i++) {
                    $want = $items[$i]['ay'] - 26;
                    $tops[$i] = max($want, $i ? $tops[$i - 1] + $boxH + $gap : 0);
                }
                for ($i = $n - 1; $i >= 0; $i--) {
                    $tops[$i] = min($tops[$i], $i === $n - 1 ? $H - $boxH : $tops[$i + 1] - $boxH - $gap);
                }
                foreach ($items as $i => $it) {
                    $placed[] = [
                        'key' => $it['key'],
                        'side' => $side,
                        'x' => $side === 'L' ? 0 : $W - $boxW,
                        'y' => max(0, $tops[$i]),
                    ];
                }
            }
            usort($placed, fn ($a, $b) => [$a['y'], $a['side']] <=> [$b['y'], $b['side']]);
            foreach ($placed as $i => &$p) {
                $p['n'] = $i + 1;
            }
            unset($p);
            $out[$piece] = $placed;
        }
        rg_fig_map('');
        return $out;
    }
}

if (!empty($rgFigShape)) {
    $rgBody = rg_fig_body($rgFigShape);
    $rgMask = 'rg-fade-' . preg_replace('/[^a-z]/', '', $rgFigShape);
    ?>
<svg class="rg-figure<?= $rgFigShape === $rgFigCurrent ? ' is-current' : '' ?>" data-silhouette="<?= htmlspecialchars($rgFigShape, ENT_QUOTES) ?>" viewBox="200 0 200 540" role="img" aria-label="<?= htmlspecialchars(($rgFigLabel ?? '') . ' silhouette with measurement lines', ENT_QUOTES) ?>">
	<defs>
		<linearGradient id="<?= $rgMask ?>-g" x1="0" y1="0" x2="0" y2="540" gradientUnits="userSpaceOnUse">
			<stop offset="0.66" stop-color="#fff"/><stop offset="0.97" stop-color="#fff" stop-opacity="0"/>
		</linearGradient>
		<mask id="<?= $rgMask ?>" maskUnits="userSpaceOnUse" x="0" y="0" width="600" height="540"><rect x="0" y="0" width="600" height="540" fill="url(#<?= $rgMask ?>-g)"/></mask>
	</defs>
	<?php foreach ($rgFigLayout as $rgG => $rgItems):
        [$rgOx, $rgOy, $rgK] = rg_fig_map($rgG);
        $rgLines = rg_fig_lines($rgFigShape);
        ?>
	<g class="rg-gl<?= $rgG === $rgFigPiece ? ' is-active' : '' ?>" data-piece="<?= htmlspecialchars($rgG, ENT_QUOTES) ?>">
		<g class="rg-body"<?= $rgK > 2 ? ' mask="url(#' . $rgMask . ')"' : '' ?>><g transform="translate(<?= rg_fig_n($rgOx) ?> <?= rg_fig_n($rgOy) ?>) scale(<?= rg_fig_n($rgK) ?>)">
			<?php foreach ($rgBody['arms'] as $rgArm): ?><path d="<?= $rgArm ?>"/><?php endforeach; ?>
			<path d="<?= $rgBody['torso'] ?>"/>
			<ellipse cx="60" cy="21" rx="12" ry="14.5"/>
		</g></g>
		<?php foreach ($rgItems as $rgIt):
            $rgLn = $rgLines[$rgIt['key']];
            [$rgAx, $rgAy] = $rgLn['anchors'][$rgIt['side']];
            $rgLx = $rgIt['side'] === 'L' ? 190 : 410;
            $rgLy = $rgIt['y'] + 24;
            ?>
		<g class="rg-line" data-key="<?= htmlspecialchars($rgIt['key'], ENT_QUOTES) ?>">
			<path class="rg-leader" d="M<?= rg_fig_n($rgAx) ?> <?= rg_fig_n($rgAy) ?> L<?= rg_fig_n($rgLx + ($rgIt['side'] === 'L' ? 14 : -14)) ?> <?= rg_fig_n($rgLy) ?> H<?= rg_fig_n($rgLx) ?>"/>
			<?php if ($rgLn['back'] !== ''): ?><path class="rg-behind" d="<?= $rgLn['back'] ?>"/><?php endif; ?>
			<?php if ($rgLn['front'] !== ''): ?><path class="rg-front" d="<?= $rgLn['front'] ?>"/><?php endif; ?>
			<?php if ($rgLn['ticks'] !== ''): ?><path class="rg-tick" d="<?= $rgLn['ticks'] ?>"/><?php endif; ?>
			<circle class="rg-badge" cx="<?= rg_fig_n($rgAx) ?>" cy="<?= rg_fig_n($rgAy) ?>" r="8"/>
			<text class="rg-badge-n" x="<?= rg_fig_n($rgAx) ?>" y="<?= rg_fig_n($rgAy + 3.6) ?>"><?= (int) $rgIt['n'] ?></text>
		</g>
		<?php endforeach; ?>
	</g>
	<?php endforeach; rg_fig_map(''); ?>
</svg>
<?php
}
