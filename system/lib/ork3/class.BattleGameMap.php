<?php

/**
 * BattleGameMap: the pure validator and geometry of the field document, schema 1 (phase 5, spec 7.4).
 *
 * No DB, no globals: static methods only. The JS twin is orkui/template/default/script/battlegame-map/
 * bgm-core.js; the two agree on every file in tests/fixtures/battlegame-maps/ (error and warning codes
 * with paths, and the summary). Limits and element types are read from BattleGameCatalog, never
 * repeated here. All geometry is integer arithmetic.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3, so the constructor stays public and default.
 *
 * `{}` and `[]` stay different (review m3): decode() reads objects as stdClass first and tags every PHP array that
 * stands for a JSON object but would look like a list (empty, or keys 0..n-1) with OBJ_MARK, so isList() and
 * isObj() agree with the JS twin. The mark is an unknown key and never reaches a clean document.
 */
final class BattleGameMap
{
    /** Key added to an array that came from a JSON object but would otherwise read as a list. */
    private const OBJ_MARK = "\0obj";
    /** Objectives with no place on the field: a layout is never missing a marker for these. Mirrored in bgm-core.js (NON_SPATIAL_OBJECTIVES). */
    public const NON_SPATIAL_OBJECTIVES = ['elimination', 'last_player_standing', 'kill_count', 'vip_assassination', 'infection_conversion', 'no_winner_practice', 'skill_drill', 'brawl'];
    /** Marker types that may sit on context (non-playable) ground. */
    public const CONTEXT_MARKERS = ['reeve', 'monster_start'];
    /** Team structures where one side starting nearer an objective is the design. */
    public const ASYMMETRIC_STRUCTURES = ['asymmetric_attack_defense', 'pve_roles', 'vip'];
    /** Marker types that count as a team's start. */
    public const START_MARKERS = ['team_start', 'respawn', 'spawn', 'base', 'monster_start'];

    // -----------------------------------------------------------------------
    // Decoding
    // -----------------------------------------------------------------------

    /**
     * Decode with the size and depth caps. The size is checked on the raw string before json_decode.
     *
     * @return array{ok: bool, doc: ?array, errors: list<array{code: string, path: string}>}
     */
    public static function decode(string $raw): array
    {
        $L = BattleGameCatalog::LIMITS;
        if (strlen($raw) > (int) $L['map_doc_bytes']) {
            return ['ok' => false, 'doc' => null, 'errors' => [self::err('too_large', '')]];
        }
        // The document is an object: its first significant character must be '{'.
        if (!preg_match('/^[ \t\r\n]*\{/', $raw)) {
            return ['ok' => false, 'doc' => null, 'errors' => [self::err('bad_json', '')]];
        }
        // PHP counts the innermost scalar as a level too, so `map_depth` nested containers need map_depth + 1.
        $obj = json_decode($raw, false, (int) $L['map_depth'] + 1);
        if ($obj === null) {
            $why  = json_last_error();
            $code = $why === JSON_ERROR_DEPTH ? 'too_deep' : ($why === JSON_ERROR_UTF16 ? 'bad_text' : 'bad_json');
            return ['ok' => false, 'doc' => null, 'errors' => [self::err($code, '')]];
        }
        if (!($obj instanceof stdClass)) {
            return ['ok' => false, 'doc' => null, 'errors' => [self::err('bad_json', '')]];
        }
        return ['ok' => true, 'doc' => self::fromJson($obj), 'errors' => []];
    }

    /** stdClass tree to arrays; an object that would read as a list gets OBJ_MARK. */
    private static function fromJson($v)
    {
        if ($v instanceof stdClass) {
            $out = [];
            foreach ((array) $v as $k => $x) {
                $out[$k] = self::fromJson($x);
            }
            if ($out === [] || array_is_list($out)) {
                $out[self::OBJ_MARK] = true;
            }
            return $out;
        }
        if (is_array($v)) {
            return array_map([self::class, 'fromJson'], $v);
        }
        return $v;
    }

    private static function err(string $code, string $path): array
    {
        return ['code' => $code, 'path' => $path];
    }

    // -----------------------------------------------------------------------
    // Small helpers
    // -----------------------------------------------------------------------

    /** An integer: an int, or a float with an integral value (JSON `5.0`; JS cannot tell the two apart). */
    private static function isInt($v): bool
    {
        if (is_int($v)) {
            return true;
        }
        return is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= 9007199254740991.0;
    }

    private static function isNum($v): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v);
    }

    /** At most one decimal place (v * 10 is an integer, give or take rounding noise). */
    private static function oneDecimal($v): bool
    {
        return abs($v * 10 - round($v * 10)) < 1e-9;
    }

    private static function isList($v): bool
    {
        return is_array($v) && array_is_list($v);
    }

    private static function isObj($v): bool
    {
        return is_array($v) && !array_is_list($v);
    }

    /** At most `map_errors_max` problems, then one `too_many_errors` (review m2: a refusal must stay small). */
    public static function capErrors(array $errors): array
    {
        $max = (int) BattleGameCatalog::LIMITS['map_errors_max'];
        if (count($errors) <= $max) {
            return $errors;
        }
        $out = array_slice($errors, 0, $max);
        $out[] = self::err('too_many_errors', '');
        return $out;
    }

    /** Strip control characters silently, then trim (Unicode separators included). */
    public static function stripText(string $s): string
    {
        $s = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $s);
        return (string) preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $s);
    }

    private static function floorDiv(int $a, int $b): int
    {
        $q = intdiv($a, $b);
        if ($a % $b !== 0 && (($a < 0) !== ($b < 0))) {
            $q--;
        }
        return $q;
    }

    // -----------------------------------------------------------------------
    // Cell sets: a string of w*h bytes ("\0" / "\1"), index y*w + x
    // -----------------------------------------------------------------------

    public static function runsToSet(array $runs, int $w, int $h): string
    {
        $set = str_repeat("\0", $w * $h);
        foreach ($runs as [$y, $x0, $x1]) {
            if ($y < 0 || $y >= $h) {
                continue;
            }
            $x0 = max(0, (int) $x0);
            $x1 = min($w - 1, (int) $x1);
            for ($x = $x0; $x <= $x1; $x++) {
                $set[(int) $y * $w + $x] = "\1";
            }
        }
        return $set;
    }

    /** Canonical runs [y, x0, x1], rows top to bottom, left to right within a row. */
    public static function toRuns(string $set, int $w, int $h): array
    {
        $runs = [];
        for ($y = 0; $y < $h; $y++) {
            $x = 0;
            while ($x < $w) {
                if ($set[$y * $w + $x] !== "\0") {
                    $x0 = $x;
                    while ($x + 1 < $w && $set[$y * $w + $x + 1] !== "\0") {
                        $x++;
                    }
                    $runs[] = [$y, $x0, $x];
                }
                $x++;
            }
        }
        return $runs;
    }

    public static function setCount(string $set): int
    {
        return strlen($set) - substr_count($set, "\0");
    }

    /** Number of 4-connected components of the set. */
    public static function countComponents(string $set, int $w, int $h): int
    {
        $seen  = str_repeat("\0", $w * $h);
        $count = 0;
        for ($i = 0, $n = $w * $h; $i < $n; $i++) {
            if ($set[$i] === "\0" || $seen[$i] !== "\0") {
                continue;
            }
            $count++;
            $seen[$i] = "\1";
            $stack    = [$i];
            while ($stack) {
                $c = array_pop($stack);
                $x = $c % $w;
                $y = intdiv($c, $w);
                foreach ([[$x - 1, $y], [$x + 1, $y], [$x, $y - 1], [$x, $y + 1]] as [$nx, $ny]) {
                    if ($nx < 0 || $ny < 0 || $nx >= $w || $ny >= $h) {
                        continue;
                    }
                    $j = $ny * $w + $nx;
                    if ($set[$j] !== "\0" && $seen[$j] === "\0") {
                        $seen[$j] = "\1";
                        $stack[]  = $j;
                    }
                }
            }
        }
        return $count;
    }

    // -----------------------------------------------------------------------
    // Geometry
    // -----------------------------------------------------------------------

    /** The cells an area shape covers (cells, rect or polygon), clipped to the grid, as a byte set. */
    public static function rasterizeArea(array $shape, int $w, int $h): string
    {
        $kind = $shape['kind'] ?? '';
        if ($kind === 'cells') {
            return self::runsToSet($shape['runs'] ?? [], $w, $h);
        }
        $set = str_repeat("\0", $w * $h);
        if ($kind === 'rect') {
            $x0 = (int) $shape['x'];
            $y0 = (int) $shape['y'];
            for ($y = max(0, $y0); $y < min($h, $y0 + (int) $shape['h']); $y++) {
                for ($x = max(0, $x0); $x < min($w, $x0 + (int) $shape['w']); $x++) {
                    $set[$y * $w + $x] = "\1";
                }
            }
        } elseif ($kind === 'polygon') {
            $pts = array_map(static fn ($p) => [2 * (int) $p[0], 2 * (int) $p[1]], $shape['points'] ?? []);
            $n   = count($pts);
            if ($n < 3) {
                return $set;
            }
            $minX = $maxX = $pts[0][0];
            $minY = $maxY = $pts[0][1];
            foreach ($pts as [$px, $py]) {
                $minX = min($minX, $px);
                $maxX = max($maxX, $px);
                $minY = min($minY, $py);
                $maxY = max($maxY, $py);
            }
            for ($y = max(0, intdiv($minY, 2)); $y < min($h, intdiv($maxY, 2) + 1); $y++) {
                for ($x = max(0, intdiv($minX, 2)); $x < min($w, intdiv($maxX, 2) + 1); $x++) {
                    if (self::pointInPolygon2(2 * $x + 1, 2 * $y + 1, $pts)) {
                        $set[$y * $w + $x] = "\1";
                    }
                }
            }
        }
        return $set;
    }

    /** Is the doubled point inside or on the boundary of the polygon with doubled vertices? */
    private static function pointInPolygon2(int $px, int $py, array $pts): bool
    {
        $n = count($pts);
        for ($i = 0; $i < $n; $i++) {
            [$xi, $yi] = $pts[$i];
            [$xj, $yj] = $pts[($i + 1) % $n];
            $cross = ($xj - $xi) * ($py - $yi) - ($yj - $yi) * ($px - $xi);
            if ($cross === 0 && $px >= min($xi, $xj) && $px <= max($xi, $xj) && $py >= min($yi, $yj) && $py <= max($yi, $yj)) {
                return true;
            }
        }
        $inside = false;
        for ($i = 0; $i < $n; $i++) {
            [$xi, $yi] = $pts[$i];
            [$xj, $yj] = $pts[($i + 1) % $n];
            if (($yi > $py) !== ($yj > $py)) {
                $dy  = $yj - $yi;
                $lhs = ($px - $xi) * $dy;
                $rhs = ($xj - $xi) * ($py - $yi);
                if ($dy > 0 ? $lhs < $rhs : $lhs > $rhs) {
                    $inside = !$inside;
                }
            }
        }
        return $inside;
    }

    /**
     * Edge samples of a line (or a closed outline): one entry per grid-line step, each 1 or 2 in-grid cells.
     * A sample on a grid line is the pair of cells either side of it; a diagonal step is the one cell it cuts.
     *
     * @return list<list<array{int, int}>>
     */
    public static function edgeSamples(array $points, bool $closed, int $w, int $h): array
    {
        $segments = [];
        $count    = count($points);
        for ($i = 0; $i + 1 < $count; $i++) {
            $segments[] = [$points[$i], $points[$i + 1]];
        }
        if ($closed && $count >= 2) {
            $segments[] = [$points[$count - 1], $points[0]];
        }
        $out = [];
        foreach ($segments as [[$x0, $y0], [$x1, $y1]]) {
            $x0 = (int) $x0;
            $y0 = (int) $y0;
            $dx = (int) $x1 - $x0;
            $dy = (int) $y1 - $y0;
            $n  = max(abs($dx), abs($dy));
            if ($n === 0) {
                continue;
            }
            $prev = null;
            for ($k = 0; $k <= $n; $k++) {
                $p = [$x0 + self::floorDiv(2 * $dx * $k + $n, 2 * $n), $y0 + self::floorDiv(2 * $dy * $k + $n, 2 * $n)];
                if ($prev !== null) {
                    $cells = [];
                    if ($p[0] !== $prev[0] && $p[1] !== $prev[1]) {
                        $cells[] = [min($p[0], $prev[0]), min($p[1], $prev[1])];
                    } elseif ($p[0] !== $prev[0]) {
                        $mx      = min($p[0], $prev[0]);
                        $cells[] = [$mx, $p[1] - 1];
                        $cells[] = [$mx, $p[1]];
                    } else {
                        $my      = min($p[1], $prev[1]);
                        $cells[] = [$p[0] - 1, $my];
                        $cells[] = [$p[0], $my];
                    }
                    $out[] = array_values(array_filter($cells, static fn ($c) => $c[0] >= 0 && $c[1] >= 0 && $c[0] < $w && $c[1] < $h));
                }
                $prev = $p;
            }
        }
        return $out;
    }

    private static function orient(array $a, array $b, array $c): int
    {
        $v = ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
        return $v <=> 0;
    }

    private static function onSegment(array $a, array $b, array $p): bool
    {
        return $p[0] >= min($a[0], $b[0]) && $p[0] <= max($a[0], $b[0]) && $p[1] >= min($a[1], $b[1]) && $p[1] <= max($a[1], $b[1]);
    }

    /** Do the closed segments ab and cd share any point? */
    private static function segmentsTouch(array $a, array $b, array $c, array $d): bool
    {
        $o1 = self::orient($a, $b, $c);
        $o2 = self::orient($a, $b, $d);
        $o3 = self::orient($c, $d, $a);
        $o4 = self::orient($c, $d, $b);
        if ($o1 !== $o2 && $o3 !== $o4) {
            return true;
        }
        return ($o1 === 0 && self::onSegment($a, $b, $c))
            || ($o2 === 0 && self::onSegment($a, $b, $d))
            || ($o3 === 0 && self::onSegment($c, $d, $a))
            || ($o4 === 0 && self::onSegment($c, $d, $b));
    }

    /** No zero-length edge, at least 3 distinct points, and no two edges meeting except neighbours at their shared corner. */
    public static function isSimplePolygon(array $points): bool
    {
        $n = count($points);
        if ($n < 3) {
            return false;
        }
        $p = array_map(static fn ($q) => [(int) $q[0], (int) $q[1]], array_values($points));
        for ($i = 0; $i < $n; $i++) {
            if ($p[$i] === $p[($i + 1) % $n]) {
                return false;
            }
        }
        for ($i = 0; $i < $n; $i++) {
            $a = $p[$i];
            $b = $p[($i + 1) % $n];
            $c = $p[($i + 2) % $n];
            // Neighbouring edges must not fold back over each other.
            if (self::orient($b, $a, $c) === 0 && (($a[0] - $b[0]) * ($c[0] - $b[0]) + ($a[1] - $b[1]) * ($c[1] - $b[1])) > 0) {
                return false;
            }
            for ($j = $i + 1; $j < $n; $j++) {
                if ($j === $i + 1 || ($i === 0 && $j === $n - 1)) {
                    continue;
                }
                if (self::segmentsTouch($p[$i], $p[($i + 1) % $n], $p[$j], $p[($j + 1) % $n])) {
                    return false;
                }
            }
        }
        return true;
    }

    // -----------------------------------------------------------------------
    // Validation
    // -----------------------------------------------------------------------

    /**
     * Validate a decoded field document. clean is null when errors is non-empty. Unknown keys are dropped.
     *
     * @return array{0: ?array, 1: list<array{code: string, path: string}>, 2: list<array{code: string, path: string}>, 3: array}
     */
    public static function validateField(array $doc): array
    {
        $r = self::validateFieldAll($doc);
        $r[1] = self::capErrors($r[1]);
        return $r;
    }

    private static function validateFieldAll(array $doc): array
    {
        $v = new class () {
            /** @var list<array{code: string, path: string}> */
            public array $errors = [];
            public function e(string $code, string $path): void
            {
                $this->errors[] = ['code' => $code, 'path' => $path];
            }
        };
        $L = BattleGameCatalog::LIMITS;

        // 1. Envelope.
        if (($doc['schema'] ?? null) !== 1 && !(self::isInt($doc['schema'] ?? null) && (int) $doc['schema'] === 1)) {
            $v->e('bad_schema', 'schema');
        }
        if (($doc['kind'] ?? null) !== 'field') {
            $v->e('bad_kind', 'kind');
        }
        if (!(self::isInt($doc['cell_ft'] ?? null) && (int) $doc['cell_ft'] === BattleGameCatalog::CELL_FT)) {
            $v->e('bad_cell_ft', 'cell_ft');
        }
        if ($v->errors) {
            return [null, $v->errors, [], []];
        }

        // 2. Grid.
        $g = $doc['grid'] ?? null;
        if (!self::isObj($g) || !self::isInt($g['w'] ?? null) || !self::isInt($g['h'] ?? null)
            || (int) $g['w'] < (int) $L['grid_min'] || (int) $g['w'] > (int) $L['grid_max']
            || (int) $g['h'] < (int) $L['grid_min'] || (int) $g['h'] > (int) $L['grid_max']) {
            return [null, [self::err('bad_grid', 'grid')], [], []];
        }
        $w = (int) $g['w'];
        $h = (int) $g['h'];

        // 3. North.
        $north = 0;
        if (array_key_exists('north', $doc)) {
            if (self::isInt($doc['north']) && (int) $doc['north'] >= 0 && (int) $doc['north'] <= 359) {
                $north = (int) $doc['north'];
            } else {
                $v->e('bad_north', 'north');
            }
        }

        // 4. Counts, before walking anything.
        $lists = [];
        foreach (['playable', 'nogo', 'layers', 'labels'] as $key) {
            $val = $doc[$key] ?? [];
            if (!self::isList($val)) {
                $v->e('bad_value', $key);
                $val = [];
            }
            $lists[$key] = $val;
        }
        if ($v->errors && in_array('bad_value', array_column($v->errors, 'code'), true)) {
            return [null, $v->errors, [], []];
        }
        $elementCount = 0;
        $runCount     = count($lists['playable']);
        foreach ($lists['layers'] as $layer) {
            $els = is_array($layer) ? ($layer['elements'] ?? []) : [];
            if (!self::isList($els)) {
                $els = [];
            }
            $elementCount += count($els);
            foreach ($els as $el) {
                if (is_array($el) && is_array($el['shape'] ?? null) && ($el['shape']['kind'] ?? '') === 'cells' && self::isList($el['shape']['runs'] ?? [])) {
                    $runCount += count($el['shape']['runs'] ?? []);
                }
            }
        }
        foreach ($lists['nogo'] as $z) {
            if (is_array($z) && self::isList($z['runs'] ?? [])) {
                $runCount += count($z['runs'] ?? []);
            }
        }
        if ($elementCount > (int) $L['map_elements']) {
            $v->e('too_many_elements', 'layers');
        }
        if (count($lists['labels']) > (int) $L['map_labels']) {
            $v->e('too_many_labels', 'labels');
        }
        if (count($lists['nogo']) > (int) $L['map_nogo']) {
            $v->e('too_many_nogo', 'nogo');
        }
        if ($runCount > (int) $L['map_runs']) {
            $v->e('too_many_runs', '');
        }
        if (array_intersect(array_column($v->errors, 'code'), ['too_many_elements', 'too_many_labels', 'too_many_nogo', 'too_many_runs'])) {
            return [null, $v->errors, [], []];
        }

        // Layers: terrain and features only, each at most once; missing ones are empty.
        $layerEls = ['terrain' => [], 'features' => []];
        $seenLayer = [];
        foreach ($lists['layers'] as $li => $layer) {
            $lid = is_array($layer) && is_string($layer['id'] ?? null) ? $layer['id'] : '';
            if (!isset($layerEls[$lid]) || isset($seenLayer[$lid])) {
                $v->e('bad_layer', 'layers[' . $li . ']');
                continue;
            }
            $seenLayer[$lid] = $li;
            $els = $layer['elements'] ?? [];
            if (!self::isList($els)) {
                $v->e('bad_value', 'layers[' . $li . '].elements');
                continue;
            }
            $layerEls[$lid] = ['index' => $li, 'elements' => $els];
        }

        // 5. Ids, unique across nogo zones, elements and labels.
        $ids   = [];
        $okId  = static function (string $path, $id) use ($v, &$ids): ?string {
            if (!is_string($id) || !preg_match('/^[a-z][0-9]{1,5}$/', $id)) {
                $v->e('bad_id', $path);
                return null;
            }
            if (isset($ids[$id])) {
                $v->e('dup_id', $path);
                return null;
            }
            $ids[$id] = true;
            return $id;
        };

        // 6 and 7. Playable and no-go cells.
        $cleanPlayable = self::cleanRuns($lists['playable'], 'playable', $w, $h, $v);
        $playableSet   = $cleanPlayable !== null ? self::runsToSet($cleanPlayable, $w, $h) : null;
        if ($cleanPlayable !== null && $cleanPlayable === []) {
            $v->e('playable_empty', 'playable');
        }
        $cleanNogo = [];
        $nogoSet   = str_repeat("\0", $w * $h);
        foreach ($lists['nogo'] as $i => $z) {
            $path = 'nogo[' . $i . ']';
            if (!self::isObj($z)) {
                $v->e('bad_value', $path);
                continue;
            }
            $id   = $okId($path . '.id', $z['id'] ?? null);
            $name = self::cleanText($z['name'] ?? '', (int) $L['text_name'], $path . '.name', $v);
            if ($name === '') {
                $v->e('nogo_name_required', $path . '.name');
            }
            $note = self::cleanText($z['note'] ?? '', (int) $L['text_note'], $path . '.note', $v);
            $runs = self::isList($z['runs'] ?? []) ? self::cleanRuns($z['runs'] ?? [], $path . '.runs', $w, $h, $v) : null;
            if (!self::isList($z['runs'] ?? [])) {
                $v->e('bad_value', $path . '.runs');
            } elseif ($runs === []) {
                $v->e('bad_runs', $path . '.runs');
            }
            if ($runs) {
                $zs = self::runsToSet($runs, $w, $h);
                if ($playableSet !== null && ($playableSet & $zs) !== str_repeat("\0", $w * $h)) {
                    $v->e('nogo_overlap', $path);
                }
                $nogoSet |= $zs;
            }
            $cleanNogo[] = ['id' => $id, 'name' => $name, 'note' => $note, 'runs' => $runs ?? []];
        }

        // 8. Elements. First pass: ids and the set of ids labels may attach to.
        $elementIds = [];
        $cleanLayers = [];
        $outPaths = ['terrain' => [], 'features' => []];
        foreach (['terrain', 'features'] as $layerId) {
            $out = [];
            $info = $layerEls[$layerId];
            foreach (($info['elements'] ?? []) as $ei => $el) {
                $path = 'layers[' . $info['index'] . '].elements[' . $ei . ']';
                if (!self::isObj($el)) {
                    $v->e('bad_value', $path);
                    continue;
                }
                $id = $okId($path . '.id', $el['id'] ?? null);
                if ($id !== null) {
                    $elementIds[$id] = true;
                }
                $c = self::cleanElement($el, $layerId, $path, $w, $h, $v);
                if ($c !== null) {
                    $c['id'] = $id;
                    $out[]   = $c;
                    $outPaths[$layerId][] = $path;
                }
            }
            $cleanLayers[] = ['id' => $layerId, 'elements' => $out];
        }

        // 9 and 10. Labels.
        $cleanLabels = self::cleanLabels($lists['labels'], $elementIds, $w, $h, $okId, $v);

        if ($v->errors) {
            return [null, $v->errors, [], []];
        }

        // Warnings (never block) and the summary.
        $warnings = [];
        if ($playableSet !== null) {
            if (self::countComponents($playableSet, $w, $h) > 1) {
                $warnings[] = self::err('playable_disconnected', 'playable');
            }
            foreach ($cleanPlayable as [$ry, $rx0, $rx1]) {
                if ($ry === 0 || $ry === $h - 1 || $rx0 === 0 || $rx1 === $w - 1) {
                    $warnings[] = self::err('playable_on_edge', 'playable');
                    break;
                }
            }
            // Playable ground running up to (or over) a road, a parking lot or water. No-go cells are not playable.
            $walk = $playableSet & ~$nogoSet;
            $n    = $w * $h;
            foreach ($cleanLayers as $cl) {
                foreach ($cl['elements'] as $k => $e) {
                    $traffic = ($cl['id'] === 'features' && $e['type'] === 'road') || ($cl['id'] === 'terrain' && $e['type'] === 'parking_lot');
                    $water   = $cl['id'] === 'terrain' && $e['type'] === 'water';
                    if (!$traffic && !$water) {
                        continue;
                    }
                    $cells = self::groundCells($e['shape'], $w, $h);
                    $hit   = false;
                    for ($i = 0; $i < $n && !$hit; $i++) {
                        if ($cells[$i] === "\0") {
                            continue;
                        }
                        $x = $i % $w;
                        $y = intdiv($i, $w);
                        $hit = $walk[$i] !== "\0"
                            || ($traffic && (($x > 0 && $walk[$i - 1] !== "\0") || ($x < $w - 1 && $walk[$i + 1] !== "\0")
                                || ($y > 0 && $walk[$i - $w] !== "\0") || ($y < $h - 1 && $walk[$i + $w] !== "\0")));
                    }
                    if ($hit) {
                        $warnings[] = self::err($traffic ? 'playable_near_traffic' : 'playable_over_water', $outPaths[$cl['id']][$k]);
                    }
                }
            }
        }
        // A hazard with neither a name nor a note says nothing about what it is.
        foreach ($cleanLayers as $cl) {
            foreach ($cl['elements'] as $k => $e) {
                if ($cl['id'] === 'features' && $e['type'] === 'hazard' && $e['name'] === '' && $e['note'] === '') {
                    $warnings[] = self::err('hazard_unnamed', $outPaths['features'][$k]);
                }
            }
        }
        $summary = [
            'grid_w' => $w, 'grid_h' => $h,
            'playable_cells' => self::setCount((string) $playableSet),
            'nogo_cells' => self::setCount($nogoSet),
            'element_count' => $elementCount,
            'label_count' => count($cleanLabels),
        ];
        $clean = [
            'schema' => 1, 'kind' => 'field', 'cell_ft' => BattleGameCatalog::CELL_FT,
            'grid' => ['w' => $w, 'h' => $h], 'north' => $north,
            'playable' => $cleanPlayable, 'nogo' => $cleanNogo, 'layers' => $cleanLayers, 'labels' => $cleanLabels,
        ];
        return [$clean, [], $warnings, $summary];
    }

    /**
     * Labels (field and layout documents alike): free (`at`) or attached to an element id, size, rotation and an
     * optional leader. Returns the clean list; problems go to $v.
     *
     * @param list<mixed> $labels
     * @param array<string, true> $elementIds ids a label may attach to
     */
    private static function cleanLabels(array $labels, array $elementIds, int $w, int $h, callable $okId, object $v): array
    {
        $L = BattleGameCatalog::LIMITS;
        $cleanLabels = [];
        foreach ($labels as $i => $lab) {
            $path = 'labels[' . $i . ']';
            if (!self::isObj($lab)) {
                $v->e('bad_value', $path);
                continue;
            }
            $id   = $okId($path . '.id', $lab['id'] ?? null);
            $text = self::cleanText($lab['text'] ?? '', (int) $L['text_label'], $path . '.text', $v);
            if ($text === '') {
                $v->e('label_empty', $path . '.text');
            }
            $c = ['id' => $id, 'text' => $text];
            $hasAt     = array_key_exists('at', $lab);
            $hasAttach = array_key_exists('attach', $lab);
            if ($hasAt === $hasAttach) {
                $v->e('bad_label_pos', $path);
            } elseif ($hasAt) {
                $at = self::cleanPos($lab['at'], -10, $w + 10, -10, $h + 10);
                if ($at === null) {
                    $v->e('bad_label_pos', $path . '.at');
                } else {
                    $c['at'] = $at;
                }
            } else {
                if (!is_string($lab['attach']) || !isset($elementIds[$lab['attach']])) {
                    $v->e('bad_attach', $path . '.attach');
                } else {
                    $c['attach'] = $lab['attach'];
                }
                if (array_key_exists('offset', $lab)) {
                    $off = self::cleanPos($lab['offset'], -20, 20, -20, 20);
                    if ($off === null) {
                        $v->e('bad_label_pos', $path . '.offset');
                    } else {
                        $c['offset'] = $off;
                    }
                }
            }
            $size = $lab['size'] ?? 'm';
            if (!is_string($size) || !in_array($size, ['s', 'm', 'l'], true)) {
                $v->e('bad_size', $path . '.size');
                $size = 'm';
            }
            $c['size'] = $size;
            $rot = $lab['rot'] ?? 0;
            if (!self::isInt($rot) || (int) $rot < 0 || (int) $rot > 345 || (int) $rot % 15 !== 0) {
                $v->e('bad_rot', $path . '.rot');
                $rot = 0;
            }
            $c['rot'] = (int) $rot;
            if (array_key_exists('leader', $lab)) {
                $ld = $lab['leader'];
                if (!self::isObj($ld)) {
                    $v->e('bad_value', $path . '.leader');
                } else {
                    $hasTo   = array_key_exists('to', $ld);
                    $hasToEl = array_key_exists('to_element', $ld);
                    $leader  = [];
                    if ($hasTo === $hasToEl) {
                        $v->e('bad_label_pos', $path . '.leader');
                    } elseif ($hasTo) {
                        $to = self::cleanPos($ld['to'], -10, $w + 10, -10, $h + 10);
                        if ($to === null) {
                            $v->e('bad_label_pos', $path . '.leader.to');
                        } else {
                            $leader['to'] = $to;
                        }
                    } elseif (!is_string($ld['to_element']) || !isset($elementIds[$ld['to_element']])) {
                        $v->e('bad_attach', $path . '.leader.to_element');
                    } else {
                        $leader['to_element'] = $ld['to_element'];
                    }
                    $arrow = $ld['arrow'] ?? false;
                    if (!is_bool($arrow)) {
                        $v->e('bad_value', $path . '.leader.arrow');
                        $arrow = false;
                    }
                    $leader['arrow'] = $arrow;
                    $c['leader']     = $leader;
                }
            }
            $cleanLabels[] = $c;
        }
        return $cleanLabels;
    }

    /** Strip, trim and measure a text value; over the cap is text_too_long at $path (the text is cut so callers stay safe). */
    private static function cleanText($raw, int $max, string $path, object $v): string
    {
        if (!is_string($raw)) {
            if ($raw !== null && $raw !== '') {
                $v->e('bad_value', $path);
            }
            return '';
        }
        $s = self::stripText($raw);
        if (mb_strlen($s) > $max) {
            $v->e('text_too_long', $path);
            return mb_substr($s, 0, $max);
        }
        return $s;
    }

    /** [x, y] with at most one decimal place each, inside the box; null when it is not. */
    private static function cleanPos($raw, int $minX, int $maxX, int $minY, int $maxY): ?array
    {
        if (!self::isList($raw) || count($raw) !== 2 || !self::isNum($raw[0]) || !self::isNum($raw[1])) {
            return null;
        }
        [$x, $y] = [(float) $raw[0], (float) $raw[1]];
        if (!self::oneDecimal($x) || !self::oneDecimal($y) || $x < $minX || $x > $maxX || $y < $minY || $y > $maxY) {
            return null;
        }
        return [$x, $y];
    }

    /**
     * Runs [y, x0, x1]: in the grid, sorted by row then start, no two on one row overlapping or touching.
     * Returns the cleaned list, or null when any error was reported.
     */
    private static function cleanRuns(array $runs, string $path, int $w, int $h, object $v): ?array
    {
        $ok    = true;
        $clean = [];
        foreach ($runs as $i => $r) {
            if (!self::isList($r) || count($r) !== 3 || !self::isInt($r[0]) || !self::isInt($r[1]) || !self::isInt($r[2])) {
                $v->e('bad_runs', $path . '[' . $i . ']');
                $ok = false;
                continue;
            }
            [$y, $x0, $x1] = [(int) $r[0], (int) $r[1], (int) $r[2]];
            if ($y < 0 || $y >= $h || $x0 < 0 || $x0 > $x1 || $x1 >= $w) {
                $v->e('out_of_grid', $path . '[' . $i . ']');
                $ok = false;
                continue;
            }
            $clean[] = [$y, $x0, $x1];
        }
        if (!$ok) {
            return null;
        }
        for ($i = 1, $n = count($clean); $i < $n; $i++) {
            [$py, $px0, $px1] = $clean[$i - 1];
            [$cy, $cx0]       = $clean[$i];
            if ($cy < $py || ($cy === $py && ($cx0 < $px0 || $cx0 <= $px1 + 1))) {
                $v->e('bad_runs', $path);
                return null;
            }
        }
        return $clean;
    }

    /** One element of a layer, or null (after reporting) when it has an error. The caller sets the id. */
    private static function cleanElement(array $el, string $layer, string $path, int $w, int $h, object $v, ?array $types = null): ?array
    {
        $L     = BattleGameCatalog::LIMITS;
        $types ??= BattleGameCatalog::FIELD_ELEMENT_TYPES[$layer];
        $type  = $el['type'] ?? null;
        if (!is_string($type) || !isset($types[$type])) {
            $v->e('bad_type', $path . '.type');
            return null;
        }
        $name = self::cleanText($el['name'] ?? '', (int) $L['text_name'], $path . '.name', $v);
        $note = self::cleanText($el['note'] ?? '', (int) $L['text_note'], $path . '.note', $v);
        $shape = $el['shape'] ?? null;
        $kind  = is_array($shape) ? ($shape['kind'] ?? null) : null;
        if (!self::isObj($shape) || !is_string($kind) || !in_array($kind, $types[$type][1], true)) {
            $v->e('bad_shape_kind', $path . '.shape.kind');
            return null;
        }
        $sp = $path . '.shape';
        $s  = ['kind' => $kind];
        switch ($kind) {
            case 'point':
                if (!self::isInt($shape['x'] ?? null) || !self::isInt($shape['y'] ?? null)) {
                    $v->e('bad_value', $sp);
                    return null;
                }
                [$x, $y] = [(int) $shape['x'], (int) $shape['y']];
                if ($x < 0 || $y < 0 || $x >= $w || $y >= $h) {
                    $v->e('out_of_grid', $sp);
                    return null;
                }
                $s += ['x' => $x, 'y' => $y];
                break;
            case 'rect':
                foreach (['x', 'y', 'w', 'h'] as $k) {
                    if (!self::isInt($shape[$k] ?? null)) {
                        $v->e('bad_rect', $sp);
                        return null;
                    }
                }
                [$x, $y, $rw, $rh] = [(int) $shape['x'], (int) $shape['y'], (int) $shape['w'], (int) $shape['h']];
                if ($rw < 1 || $rh < 1) {
                    $v->e('bad_rect', $sp);
                    return null;
                }
                if ($x < 0 || $y < 0 || $x + $rw > $w || $y + $rh > $h) {
                    $v->e('out_of_grid', $sp);
                    return null;
                }
                $s += ['x' => $x, 'y' => $y, 'w' => $rw, 'h' => $rh];
                break;
            case 'line':
            case 'polygon':
                $pts = self::cleanPoints($shape['points'] ?? null, $kind === 'line' ? 2 : 3, $sp . '.points', $w, $h, $v);
                if ($pts === null) {
                    return null;
                }
                if ($kind === 'polygon') {
                    if (!self::isSimplePolygon($pts)) {
                        $v->e('bad_polygon', $sp);
                        return null;
                    }
                    $fill = $shape['fill'] ?? true;
                    if (!is_bool($fill)) {
                        $v->e('bad_value', $sp . '.fill');
                        return null;
                    }
                    $s += ['points' => $pts, 'fill' => $fill];
                } else {
                    $s += ['points' => $pts];
                }
                break;
            case 'cells':
                if (!self::isList($shape['runs'] ?? null)) {
                    $v->e('bad_value', $sp . '.runs');
                    return null;
                }
                $runs = self::cleanRuns($shape['runs'], $sp . '.runs', $w, $h, $v);
                if ($runs === null) {
                    return null;
                }
                if ($runs === []) {
                    $v->e('bad_runs', $sp . '.runs');
                    return null;
                }
                $s += ['runs' => $runs];
                break;
        }
        $clean = ['id' => null, 'type' => $type, 'shape' => $s, 'name' => $name, 'note' => $note];
        // Terrain areas and hazards (areas and points) may ask the map to print their name (or type) on them; stored only when on.
        $showLabel = $el['show_label'] ?? null;
        if ($showLabel !== null && !is_bool($showLabel)) {
            $v->e('bad_value', $path . '.show_label');
            return null;
        }
        if ($showLabel === true && ($layer === 'terrain' || ($layer === 'features' && $type === 'hazard'))) {
            $clean['show_label'] = true;
        }
        // An Other Space shows its label unless switched off (stored only when off).
        if ($showLabel === false && $layer === 'features' && $type === 'context_area') {
            $clean['show_label'] = false;
        }
        // An Other Object (a point) can show one of the catalogue's icons.
        if ($layer === 'features' && $type === 'other') {
            $icon = $el['icon'] ?? null;
            if ($icon !== null && $icon !== '') {
                if (!is_string($icon) || !isset(BattleGameCatalog::MAP_ICONS[$icon])) {
                    $v->e('bad_value', $path . '.icon');
                    return null;
                }
                $clean['icon'] = $icon;
            }
        }
        // Walls and cones take one of the eleven palette colours; a cone also sits in the centre or a corner of its space.
        if (in_array($layer, ['features', 'structures'], true) && in_array($type, BattleGameCatalog::MAP_COLORED_TYPES, true)) {
            $color = $el['color'] ?? null;
            if ($color !== null && $color !== '') {
                if (!is_string($color) || !isset(BattleGameCatalog::MAP_COLORS[$color])) {
                    $v->e('bad_value', $path . '.color');
                    return null;
                }
                $clean['color'] = $color;
            }
            if ($type === 'cone') {
                $anchor = $el['anchor'] ?? null;
                if ($anchor !== null && $anchor !== '') {
                    if (!is_string($anchor) || !in_array($anchor, BattleGameCatalog::MAP_CONE_ANCHORS, true)) {
                        $v->e('bad_value', $path . '.anchor');
                        return null;
                    }
                    if ($anchor !== 'c') {
                        $clean['anchor'] = $anchor;
                    }
                }
            }
        }
        return $clean;
    }

    /** Corner points [x, y], 0..w by 0..h, between $min and map_points of them; null (after reporting) on any error. */
    private static function cleanPoints($raw, int $min, string $path, int $w, int $h, object $v): ?array
    {
        if (!self::isList($raw)) {
            $v->e('bad_value', $path);
            return null;
        }
        if (count($raw) < $min) {
            $v->e('too_few_points', $path);
            return null;
        }
        if (count($raw) > (int) BattleGameCatalog::LIMITS['map_points']) {
            $v->e('too_many_points', $path);
            return null;
        }
        $out = [];
        foreach ($raw as $i => $p) {
            if (!self::isList($p) || count($p) !== 2 || !self::isInt($p[0]) || !self::isInt($p[1])) {
                $v->e('bad_value', $path . '[' . $i . ']');
                return null;
            }
            [$x, $y] = [(int) $p[0], (int) $p[1]];
            if ($x < 0 || $y < 0 || $x > $w || $y > $h) {
                $v->e('out_of_grid', $path . '[' . $i . ']');
                return null;
            }
            $out[] = [$x, $y];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Layouts (phase 6, spec 7.5)
    // -----------------------------------------------------------------------

    /**
     * Validate a decoded layout document against the pinned base document (null for a free grid) and the
     * game's reference ids ($refs = ['team' => int[], 'objective' => int[], 'zone' => int[], 'objective_stage'? => [objective id => stage]]).
     * A marker linked to an objective with a stage and no seq of its own gets the stage as its seq.
     * Same shape as validateField: [clean ?array, errors, warnings (always empty: see layoutWarnings), summary].
     *
     * @return array{0: ?array, 1: list<array{code: string, path: string}>, 2: list<array{code: string, path: string}>, 3: array}
     */
    public static function validateLayout(array $doc, ?array $baseDoc, array $refs): array
    {
        $r = self::validateLayoutAll($doc, $baseDoc, $refs);
        $r[1] = self::capErrors($r[1]);
        return $r;
    }

    private static function newCollector(): object
    {
        return new class () {
            /** @var list<array{code: string, path: string}> */
            public array $errors = [];
            public function e(string $code, string $path): void
            {
                $this->errors[] = ['code' => $code, 'path' => $path];
            }
        };
    }

    private static function validateLayoutAll(array $doc, ?array $baseDoc, array $refs): array
    {
        $v = self::newCollector();
        $L = BattleGameCatalog::LIMITS;

        // 1. Envelope.
        if (!(self::isInt($doc['schema'] ?? null) && (int) $doc['schema'] === 1)) {
            $v->e('bad_schema', 'schema');
        }
        if (($doc['kind'] ?? null) !== 'layout') {
            $v->e('bad_kind', 'kind');
        }
        if (!(self::isInt($doc['cell_ft'] ?? null) && (int) $doc['cell_ft'] === BattleGameCatalog::CELL_FT)) {
            $v->e('bad_cell_ft', 'cell_ft');
        }
        if ($v->errors) {
            return [null, $v->errors, [], []];
        }

        // 2. Grid.
        $g = $doc['grid'] ?? null;
        if (!self::isObj($g) || !self::isInt($g['w'] ?? null) || !self::isInt($g['h'] ?? null)
            || (int) $g['w'] < (int) $L['grid_min'] || (int) $g['w'] > (int) $L['grid_max']
            || (int) $g['h'] < (int) $L['grid_min'] || (int) $g['h'] > (int) $L['grid_max']) {
            return [null, [self::err('bad_grid', 'grid')], [], []];
        }
        $w = (int) $g['w'];
        $h = (int) $g['h'];

        // 3. Base and playable.
        $base = null;
        if (array_key_exists('base', $doc) && $doc['base'] !== null) {
            $b = $doc['base'];
            if (!self::isObj($b) || !self::isInt($b['field_id'] ?? null) || (int) $b['field_id'] < 1 || !self::isInt($b['version'] ?? null) || (int) $b['version'] < 1 || $baseDoc === null) {
                return [null, [self::err('bad_base', 'base')], [], []];
            }
            $base = ['field_id' => (int) $b['field_id'], 'version' => (int) $b['version']];
            if ((int) ($baseDoc['grid']['w'] ?? 0) !== $w || (int) ($baseDoc['grid']['h'] ?? 0) !== $h) {
                return [null, [self::err('grid_mismatch', 'grid')], [], []];
            }
            if (array_key_exists('playable', $doc) && $doc['playable'] !== null) {
                $v->e('playable_not_allowed', 'playable');
            }
        }
        $cleanPlayable = null;
        $zero = str_repeat("\0", $w * $h);
        if ($base !== null) {
            $roles = self::cellRoles($baseDoc);
        } else {
            $playableSet = str_repeat("\1", $w * $h);
            if (array_key_exists('playable', $doc) && $doc['playable'] !== null) {
                if (!self::isList($doc['playable'])) {
                    $v->e('bad_value', 'playable');
                    $playableSet = null;
                } else {
                    $cleanPlayable = self::cleanRuns($doc['playable'], 'playable', $w, $h, $v);
                    $playableSet = $cleanPlayable !== null ? self::runsToSet($cleanPlayable, $w, $h) : null;
                    if ($cleanPlayable === []) {
                        $v->e('playable_empty', 'playable');
                    }
                }
            }
            $roles = ['w' => $w, 'h' => $h, 'playable' => $playableSet, 'nogo' => $zero];
        }

        // 4. Counts, before walking anything.
        $lists = [];
        foreach (['layers', 'labels', 'annotations'] as $key) {
            $val = $doc[$key] ?? [];
            if (!self::isList($val)) {
                $v->e('bad_value', $key);
                $val = [];
            }
            $lists[$key] = $val;
        }
        if (in_array('bad_value', array_column($v->errors, 'code'), true)) {
            return [null, $v->errors, [], []];
        }
        $elementCount = 0;
        $runCount     = $cleanPlayable !== null ? count($cleanPlayable) : 0;
        foreach ($lists['layers'] as $layer) {
            $els = is_array($layer) ? ($layer['elements'] ?? []) : [];
            if (!self::isList($els)) {
                $els = [];
            }
            $elementCount += count($els);
            foreach ($els as $el) {
                if (is_array($el) && is_array($el['shape'] ?? null) && ($el['shape']['kind'] ?? '') === 'cells' && self::isList($el['shape']['runs'] ?? [])) {
                    $runCount += count($el['shape']['runs'] ?? []);
                }
            }
        }
        if ($elementCount > (int) $L['map_elements']) {
            $v->e('too_many_elements', 'layers');
        }
        if (count($lists['labels']) > (int) $L['map_labels']) {
            $v->e('too_many_labels', 'labels');
        }
        if (count($lists['annotations']) > (int) $L['map_annotations']) {
            $v->e('too_many_annotations', 'annotations');
        }
        if ($runCount > (int) $L['map_runs']) {
            $v->e('too_many_runs', '');
        }
        if (array_intersect(array_column($v->errors, 'code'), ['too_many_elements', 'too_many_labels', 'too_many_annotations', 'too_many_runs'])) {
            return [null, $v->errors, [], []];
        }

        // Layers: zones, structures, markers, each at most once; missing ones are empty.
        $layerEls  = ['zones' => [], 'structures' => [], 'markers' => []];
        $seenLayer = [];
        foreach ($lists['layers'] as $li => $layer) {
            $lid = is_array($layer) && is_string($layer['id'] ?? null) ? $layer['id'] : '';
            if (!isset($layerEls[$lid]) || isset($seenLayer[$lid])) {
                $v->e('bad_layer', 'layers[' . $li . ']');
                continue;
            }
            $seenLayer[$lid] = $li;
            $els = $layer['elements'] ?? [];
            if (!self::isList($els)) {
                $v->e('bad_value', 'layers[' . $li . '].elements');
                continue;
            }
            $layerEls[$lid] = ['index' => $li, 'elements' => $els];
        }

        // 5. Ids, unique across elements, labels and annotations.
        $ids  = [];
        $okId = static function (string $path, $id) use ($v, &$ids): ?string {
            if (!is_string($id) || !preg_match('/^[a-z][0-9]{1,5}$/', $id)) {
                $v->e('bad_id', $path);
                return null;
            }
            if (isset($ids[$id])) {
                $v->e('dup_id', $path);
                return null;
            }
            $ids[$id] = true;
            return $id;
        };

        // 6. Elements.
        $elementIds  = [];
        $cleanLayers = [];
        foreach (['zones', 'structures', 'markers'] as $layerId) {
            $out   = [];
            $info  = $layerEls[$layerId];
            $types = BattleGameCatalog::LAYOUT_ELEMENT_TYPES[$layerId];
            foreach (($info['elements'] ?? []) as $ei => $el) {
                $path = 'layers[' . $info['index'] . '].elements[' . $ei . ']';
                if (!self::isObj($el)) {
                    $v->e('bad_value', $path);
                    continue;
                }
                $id = $okId($path . '.id', $el['id'] ?? null);
                if ($id !== null) {
                    $elementIds[$id] = true;
                }
                $c = self::cleanElement($el, $layerId, $path, $w, $h, $v, $types);
                if ($c === null) {
                    continue;
                }
                $c['id'] = $id;
                $refKinds = $types[$c['type']][2];
                foreach (['team' => 'team_id', 'objective' => 'objective_id', 'zone' => 'zone_id'] as $kind => $key) {
                    if (!in_array($kind, $refKinds, true) || !array_key_exists($key, $el) || $el[$key] === null) {
                        continue;
                    }
                    if (!self::isInt($el[$key])) {
                        $v->e('bad_value', $path . '.' . $key);
                    } elseif (!in_array((int) $el[$key], array_map('intval', $refs[$kind] ?? []), true)) {
                        $v->e('bad_' . $kind . '_ref', $path . '.' . $key);
                    } else {
                        $c[$key] = (int) $el[$key];
                    }
                }
                if (in_array('seq', $refKinds, true) && array_key_exists('seq', $el) && $el['seq'] !== null) {
                    if (!self::isInt($el['seq']) || (int) $el['seq'] < 1 || (int) $el['seq'] > (int) $L['seq_max']) {
                        $v->e('bad_seq', $path . '.seq');
                    } else {
                        $c['seq'] = (int) $el['seq'];
                    }
                } elseif (in_array('seq', $refKinds, true) && isset($c['objective_id'])) {
                    // Review game-wright-22: a marker linked to a staged objective takes the stage as its order when it has none of its own.
                    $st = ($refs['objective_stage'] ?? [])[$c['objective_id']] ?? null;
                    if (self::isInt($st) && (int) $st >= 1 && (int) $st <= (int) $L['seq_max']) {
                        $c['seq'] = (int) $st;
                    }
                }
                if ($roles['playable'] !== null && ($why = self::containmentProblem($c['shape'], $layerId, $w, $h, $roles['playable'], $roles['nogo'], $c['type'])) !== null) {
                    $v->e($why, $path . '.shape');
                }
                $out[] = $c;
            }
            $cleanLayers[] = ['id' => $layerId, 'elements' => $out];
        }

        // 7. Labels.
        $cleanLabels = self::cleanLabels($lists['labels'], $elementIds, $w, $h, $okId, $v);

        // 8. Annotations.
        $cleanAnn = [];
        foreach ($lists['annotations'] as $i => $a) {
            $path = 'annotations[' . $i . ']';
            if (!self::isObj($a)) {
                $v->e('bad_value', $path);
                continue;
            }
            $aid = $okId($path . '.id', $a['id'] ?? null);
            if ($aid !== null && $aid[0] !== 'a') {
                $v->e('bad_id', $path . '.id');
            }
            $type = $a['type'] ?? null;
            if ($type === 'range_ring') {
                $at = $a['at'] ?? null;
                $rf = $a['radius_ft'] ?? null;
                if (!self::isList($at) || count($at) !== 2 || !self::isInt($at[0]) || !self::isInt($at[1])
                    || (int) $at[0] < 0 || (int) $at[0] >= $w || (int) $at[1] < 0 || (int) $at[1] >= $h
                    || !self::isInt($rf) || (int) $rf < 5 || (int) $rf > (int) $L['ring_ft_max'] || (int) $rf % 5 !== 0) {
                    $v->e('bad_annotation', $path);
                } else {
                    $cleanAnn[] = ['id' => $aid, 'type' => 'range_ring', 'at' => [(int) $at[0], (int) $at[1]], 'radius_ft' => (int) $rf];
                }
            } elseif ($type === 'measure') {
                $from = self::cleanPos($a['from'] ?? null, 0, $w, 0, $h);
                $to   = self::cleanPos($a['to'] ?? null, 0, $w, 0, $h);
                if ($from === null || $to === null) {
                    $v->e('bad_annotation', $path);
                } else {
                    $cleanAnn[] = ['id' => $aid, 'type' => 'measure', 'from' => $from, 'to' => $to];
                }
            } else {
                $v->e('bad_annotation', $path);
            }
        }

        if ($v->errors) {
            return [null, $v->errors, [], []];
        }
        $summary = ['element_count' => $elementCount, 'label_count' => count($cleanLabels), 'annotation_count' => count($cleanAnn)];
        $clean = [
            'schema' => 1, 'kind' => 'layout', 'cell_ft' => BattleGameCatalog::CELL_FT, 'grid' => ['w' => $w, 'h' => $h],
            'base' => $base, 'playable' => $base === null ? $cleanPlayable : null,
            'layers' => $cleanLayers, 'labels' => $cleanLabels, 'annotations' => $cleanAnn,
        ];
        return [$clean, [], [], $summary];
    }

    /**
     * Why a clean element shape may not sit where it is: 'in_nogo' (any covered cell, or any edge sample lying wholly in a
     * no-go cell) wins over 'outside_playable' (a marker or structure cell, or an edge sample, outside the playable area).
     * Zones only refuse no-go; they may cover context. A reeve or a monster start ($type) may also stand on context, where
     * reeves stand and monsters wait, but is still refused in no-go. Null when the shape is fine.
     */
    public static function containmentProblem(array $shape, string $layer, int $w, int $h, string $playable, string $nogo, ?string $type = null): ?string
    {
        $zero = str_repeat("\0", $w * $h);
        $kind = $shape['kind'];
        $outline = $layer === 'structures' && ($kind === 'line' || $kind === 'polygon');
        if ($outline) {
            $samples = self::edgeSamples($shape['points'], $kind === 'polygon', $w, $h);
            $outside = false;
            foreach ($samples as $cells) {
                $inside = false;
                $hits   = $cells !== [];
                foreach ($cells as [$x, $y]) {
                    $i = $y * $w + $x;
                    if ($playable[$i] !== "\0") {
                        $inside = true;
                    }
                    if ($nogo[$i] === "\0") {
                        $hits = false;
                    }
                }
                if ($hits) {
                    return 'in_nogo';
                }
                if (!$inside) {
                    $outside = true;
                }
            }
            return $outside ? 'outside_playable' : null;
        }
        $set = $kind === 'point'
            ? (static function () use ($shape, $w, $h) {
                $s = str_repeat("\0", $w * $h);
                $s[(int) $shape['y'] * $w + (int) $shape['x']] = "\1";
                return $s;
            })()
            : self::rasterizeArea($shape, $w, $h);
        if (($set & $nogo) !== $zero) {
            return 'in_nogo';
        }
        $onContext = $layer === 'markers' && in_array($type, self::CONTEXT_MARKERS, true);
        if ($layer !== 'zones' && !$onContext && ($set & ~$playable) !== $zero) {
            return 'outside_playable';
        }
        return null;
    }

    /** The cell roles of a clean layout: the base's when it has one, else its own mask (or the whole grid). */
    public static function layoutRoles(array $layoutDoc, ?array $baseDoc): array
    {
        $w = (int) $layoutDoc['grid']['w'];
        $h = (int) $layoutDoc['grid']['h'];
        if (($layoutDoc['base'] ?? null) !== null && $baseDoc !== null) {
            return self::cellRoles($baseDoc);
        }
        $playable = ($layoutDoc['playable'] ?? null) === null ? str_repeat("\1", $w * $h) : self::runsToSet($layoutDoc['playable'], $w, $h);
        return ['w' => $w, 'h' => $h, 'playable' => $playable, 'nogo' => str_repeat("\0", $w * $h)];
    }

    /** The cell a marker stands on (a rect: its top-left cell). */
    private static function markerCell(array $shape): array
    {
        return [(int) $shape['x'], (int) $shape['y']];
    }

    /** Squared distance between two cells, in cells squared. Integer, so PHP and JS agree to the bit. */
    private static function d2(array $a, array $b): int
    {
        return ($a[0] - $b[0]) * ($a[0] - $b[0]) + ($a[1] - $b[1]) * ($a[1] - $b[1]);
    }

    /** Is the cell distance strictly less than $ft feet (a cell is 5 ft)? */
    private static function closerThanFt(array $a, array $b, int $ft): bool
    {
        $cf = BattleGameCatalog::CELL_FT;
        return self::d2($a, $b) * $cf * $cf < $ft * $ft;
    }

    /**
     * The cells an element of a clean base field covers, for ground checks: a point is one cell, a line the cells along it
     * (both sides of each step), an area its rasterised cells.
     */
    private static function groundCells(array $shape, int $w, int $h): string
    {
        $kind = $shape['kind'] ?? '';
        if ($kind === 'point') {
            $s = str_repeat("\0", $w * $h);
            $s[(int) $shape['y'] * $w + (int) $shape['x']] = "\1";
            return $s;
        }
        if ($kind === 'line') {
            $s = str_repeat("\0", $w * $h);
            foreach (self::edgeSamples($shape['points'], false, $w, $h) as $cells) {
                foreach ($cells as [$x, $y]) {
                    $s[$y * $w + $x] = "\1";
                }
            }
            return $s;
        }
        return self::rasterizeArea($shape, $w, $h);
    }

    /**
     * What the ground of a clean base field is made of, as cell sets: water and mud (terrain), structure, hazard and road (features).
     *
     * @return array<string, string>
     */
    private static function groundSets(array $base, int $w, int $h): array
    {
        $sets = [];
        foreach (['water', 'structure', 'hazard', 'road', 'mud'] as $g) {
            $sets[$g] = str_repeat("\0", $w * $h);
        }
        foreach ($base['layers'] ?? [] as $layer) {
            foreach ($layer['elements'] as $e) {
                $g = $layer['id'] === 'terrain' ? (in_array($e['type'], ['water', 'mud'], true) ? $e['type'] : null)
                    : ($layer['id'] === 'features' && in_array($e['type'], ['structure', 'hazard', 'road'], true) ? $e['type'] : null);
                if ($g !== null) {
                    $sets[$g] |= self::groundCells($e['shape'], $w, $h);
                }
            }
        }
        return $sets;
    }

    /** The ground a cell is on ('water', 'structure', 'hazard', 'road' or 'mud', in that order of precedence), or null. */
    private static function groundAt(array $sets, int $i): ?string
    {
        foreach (['water', 'structure', 'hazard', 'road', 'mud'] as $g) {
            if ($sets[$g][$i] !== "\0") {
                return $g;
            }
        }
        return null;
    }

    /** Measured distance between two cells in whole feet. */
    private static function ftBetween(array $a, array $b): int
    {
        return (int) round(sqrt((float) self::d2($a, $b)) * BattleGameCatalog::CELL_FT);
    }

    /**
     * Soft checks on a clean layout (never block).
     * $game = ['teams' => [{id, name, side?}], 'objective_ids' => int[], 'objective_types' => [id => type]?, 'team_structure' => ?string, 'players_max' => ?int].
     * $base is the clean pinned field document (or null for a generic playfield); with it the layout is checked against the ground.
     * Spacing and room warnings carry the measured number: ft and min_ft, or sqft (per player) and players.
     *
     * @return list<array<string, mixed>>
     */
    public static function layoutWarnings(array $doc, array $roles, array $game, ?array $base = null): array
    {
        $L   = BattleGameCatalog::LIMITS;
        $cf  = BattleGameCatalog::CELL_FT;
        $w   = (int) $doc['grid']['w'];
        $h   = (int) $doc['grid']['h'];
        $out = [];
        $markers = [];   // [path, type, team_id, objective_id, cell]
        $lines   = [];   // [path, shape] of structure-layer lines
        foreach ($doc['layers'] as $li => $layer) {
            if ($layer['id'] === 'structures') {
                foreach ($layer['elements'] as $ei => $e) {
                    if (($e['shape']['kind'] ?? '') === 'line') {
                        $lines[] = ['path' => 'layers[' . $li . '].elements[' . $ei . ']', 'shape' => $e['shape']];
                    }
                }
            }
            if ($layer['id'] !== 'markers') {
                continue;
            }
            foreach ($layer['elements'] as $ei => $e) {
                $markers[] = ['path' => 'layers[' . $li . '].elements[' . $ei . ']', 'type' => $e['type'], 'team' => $e['team_id'] ?? null,
                    'objective' => $e['objective_id'] ?? null, 'cell' => self::markerCell($e['shape'])];
            }
        }
        $spawnTypes = ['spawn', 'respawn'];
        // spawns_close: spawn or respawn markers of two different teams closer than warn_spawn_ft (the nearest pair is reported).
        foreach ($markers as $i => $m) {
            if (!in_array($m['type'], $spawnTypes, true) || $m['team'] === null) {
                continue;
            }
            $best = null;
            $with = null;
            for ($j = 0; $j < $i; $j++) {
                $o = $markers[$j];
                if (in_array($o['type'], $spawnTypes, true) && $o['team'] !== null && $o['team'] !== $m['team'] && self::closerThanFt($m['cell'], $o['cell'], (int) $L['warn_spawn_ft'])) {
                    $d = self::ftBetween($m['cell'], $o['cell']);
                    if ($best === null || $d < $best) {
                        $best = $d;
                        $with = $o['team'];
                    }
                }
            }
            if ($best !== null) {
                $out[] = self::err('spawns_close', $m['path']) + ['ft' => $best, 'min_ft' => (int) $L['warn_spawn_ft'], 'team' => $m['team'], 'other' => $with];
            }
        }
        // spawn_near_enemy_start.
        foreach ($markers as $m) {
            if (!in_array($m['type'], $spawnTypes, true) || $m['team'] === null) {
                continue;
            }
            $best = null;
            $with = null;
            foreach ($markers as $o) {
                if ($o['type'] === 'team_start' && $o['team'] !== null && $o['team'] !== $m['team'] && self::closerThanFt($m['cell'], $o['cell'], (int) $L['warn_spawn_enemy_ft'])) {
                    $d = self::ftBetween($m['cell'], $o['cell']);
                    if ($best === null || $d < $best) {
                        $best = $d;
                        $with = $o['team'];
                    }
                }
            }
            if ($best !== null) {
                $out[] = self::err('spawn_near_enemy_start', $m['path']) + ['ft' => $best, 'min_ft' => (int) $L['warn_spawn_enemy_ft'], 'team' => $m['team'], 'other' => $with];
            }
        }
        // Where one side starting nearer an objective is the design (attack and defend, players against NPCs, protect the VIP),
        // the two fairness checks below are skipped.
        $asym = in_array($game['team_structure'] ?? null, self::ASYMMETRIC_STRUCTURES, true);
        foreach ($game['teams'] ?? [] as $t) {
            if (in_array($t['side'] ?? null, ['attackers', 'defenders', 'npc'], true)) {
                $asym = true;
            }
        }
        // start_imbalance: an unowned objective marker much nearer one team's start than another's.
        $starts = [];
        foreach ($markers as $m) {
            if ($m['type'] === 'team_start' && $m['team'] !== null) {
                $starts[$m['team']][] = $m['cell'];
            }
        }
        $objTypes = ['flag', 'capture_point', 'objective'];
        if (count($starts) >= 2 && !$asym) {
            foreach ($markers as $m) {
                if (!in_array($m['type'], $objTypes, true) || $m['team'] !== null) {
                    continue;
                }
                $ds = [];
                foreach ($starts as $cells) {
                    $best = null;
                    foreach ($cells as $c) {
                        $d = sqrt((float) self::d2($m['cell'], $c)) * $cf;
                        $best = $best === null ? $d : min($best, $d);
                    }
                    $ds[] = $best;
                }
                $max = max($ds);
                $min = min($ds);
                if ($max > 0 && ($max - $min) * 100 > (int) $L['warn_imbalance_pct'] * $max) {
                    $out[] = self::err('start_imbalance', $m['path']);
                }
            }
            // owned_imbalance: an objective with markers owned by two or more teams; each marker's distance to the nearest enemy
            // start should be about the same. Reported once per objective, on its most exposed marker.
            $owned = [];
            $order = [];
            foreach ($markers as $m) {
                if (!in_array($m['type'], $objTypes, true) || $m['team'] === null || $m['objective'] === null) {
                    continue;
                }
                $best = null;
                foreach ($starts as $team => $cells) {
                    if ($team === $m['team']) {
                        continue;
                    }
                    foreach ($cells as $c) {
                        $d = sqrt((float) self::d2($m['cell'], $c)) * $cf;
                        $best = $best === null ? $d : min($best, $d);
                    }
                }
                if ($best === null) {
                    continue;
                }
                if (!isset($owned[$m['objective']])) {
                    $owned[$m['objective']] = [];
                    $order[] = $m['objective'];
                }
                $owned[$m['objective']][] = ['path' => $m['path'], 'team' => $m['team'], 'd' => $best];
            }
            foreach ($order as $oid) {
                $list  = $owned[$oid];
                $teams = array_unique(array_column($list, 'team'));
                if (count($teams) < 2) {
                    continue;
                }
                $ds  = array_column($list, 'd');
                $max = max($ds);
                $min = min($ds);
                if ($max > 0 && ($max - $min) * 100 > (int) $L['warn_imbalance_pct'] * $max) {
                    $at = array_search($min, $ds, true);
                    $out[] = self::err('owned_imbalance', $list[$at]['path']) + ['objective' => $oid, 'ft_min' => (int) round($min), 'ft_max' => (int) round($max)];
                }
            }
        }
        // team_missing_start: a team has a start, respawn, spawn, base or monster start.
        foreach ($game['teams'] ?? [] as $t) {
            $has = false;
            foreach ($markers as $m) {
                if (in_array($m['type'], self::START_MARKERS, true) && $m['team'] === (int) $t['id']) {
                    $has = true;
                    break;
                }
            }
            if (!$has) {
                $out[] = self::err('team_missing_start', 'teams.' . (int) $t['id']);
            }
        }
        // objective_missing: objectives with a place on the field (killing, brawling and the like have none).
        $objectiveTypes = is_array($game['objective_types'] ?? null) ? $game['objective_types'] : [];
        foreach ($game['objective_ids'] ?? [] as $oid) {
            $otype = $objectiveTypes[(int) $oid] ?? null;
            if ($otype !== null && in_array($otype, self::NON_SPATIAL_OBJECTIVES, true)) {
                continue;
            }
            $has = false;
            foreach ($markers as $m) {
                if ($m['objective'] === (int) $oid) {
                    $has = true;
                    break;
                }
            }
            if (!$has) {
                $out[] = self::err('objective_missing', 'objectives.' . (int) $oid);
            }
        }
        // marker_unassigned: a team marker with no team, an objective marker with no objective.
        foreach ($markers as $m) {
            $refs = BattleGameCatalog::LAYOUT_ELEMENT_TYPES['markers'][$m['type']][2];
            if (in_array('objective', $refs, true)) {
                $missing = $m['objective'] === null;
            } elseif (in_array('team', $refs, true)) {
                $missing = $m['team'] === null;
            } else {
                $missing = false;
            }
            if ($missing) {
                $out[] = self::err('marker_unassigned', $m['path']);
            }
        }
        // markers_stacked.
        $seen = [];
        foreach ($markers as $m) {
            $key = $m['cell'][0] . ',' . $m['cell'][1];
            if (isset($seen[$key])) {
                $out[] = self::err('markers_stacked', $m['path']);
            }
            $seen[$key] = true;
        }
        // Against the ground of the pinned field: marker_on_ground and spawn_near_nogo (the hazard half).
        $sets   = $base !== null ? self::groundSets($base, $w, $h) : null;
        $ground = [];
        if ($sets !== null) {
            foreach ($markers as $m) {
                $g = self::groundAt($sets, $m['cell'][1] * $w + $m['cell'][0]);
                if ($g !== null) {
                    $ground[$m['path']] = $g;
                    $out[] = self::err('marker_on_ground', $m['path']) + ['ground' => $g];
                }
            }
            // A wall, boundary or barricade run wholly through a structure or water is on the ground too.
            foreach ($lines as $ln) {
                $hit = null;
                foreach (['water', 'structure'] as $g) {
                    foreach (self::edgeSamples($ln['shape']['points'], false, $w, $h) as $cells) {
                        $all = $cells !== [];
                        foreach ($cells as [$x, $y]) {
                            if ($sets[$g][$y * $w + $x] === "\0") {
                                $all = false;
                            }
                        }
                        if ($all) {
                            $hit = $g;
                            break 2;
                        }
                    }
                }
                if ($hit !== null) {
                    $out[] = self::err('marker_on_ground', $ln['path']) + ['ground' => $hit];
                }
            }
        }
        // spawn_near_nogo: a start, spawn, respawn or base within warn_nogo_buffer_ft of a no-go cell (or a hazard, with a base).
        $buf = (int) ($L['warn_nogo_buffer_ft'] ?? 15);
        $rad = intdiv($buf + $cf - 1, $cf);
        foreach ($markers as $m) {
            if (!in_array($m['type'], ['team_start', 'spawn', 'respawn', 'base'], true)) {
                continue;
            }
            $useHaz = $sets !== null && ($ground[$m['path']] ?? null) !== 'hazard';
            $best   = null;
            $near   = null;
            for ($dy = -$rad; $dy <= $rad; $dy++) {
                for ($dx = -$rad; $dx <= $rad; $dx++) {
                    $x = $m['cell'][0] + $dx;
                    $y = $m['cell'][1] + $dy;
                    $d2 = $dx * $dx + $dy * $dy;
                    if ($x < 0 || $y < 0 || $x >= $w || $y >= $h || $d2 * $cf * $cf > $buf * $buf || ($best !== null && $d2 >= $best)) {
                        continue;
                    }
                    $i = $y * $w + $x;
                    if ($roles['nogo'][$i] !== "\0") {
                        $best = $d2;
                        $near = 'nogo';
                    } elseif ($useHaz && $sets['hazard'][$i] !== "\0") {
                        $best = $d2;
                        $near = 'hazard';
                    }
                }
            }
            if ($best !== null) {
                $out[] = self::err('spawn_near_nogo', $m['path']) + ['ft' => (int) round(sqrt((float) $best) * $cf), 'min_ft' => $buf, 'near' => $near];
            }
        }
        // density_low.
        $pm = $game['players_max'] ?? null;
        if ($pm !== null && (int) $pm > 0) {
            $sq = self::setCount((string) $roles['playable']) * $cf * $cf;
            if ($sq < (int) $L['warn_density_sqft'] * (int) $pm) {
                $out[] = self::err('density_low', 'playable') + ['sqft' => intdiv($sq, (int) $pm), 'players' => (int) $pm];
            }
        }
        return $out;
    }

    private const REF_KEYS = ['team' => 'team_id', 'objective' => 'objective_id', 'zone' => 'zone_id'];

    /**
     * Drop references to rows that no longer exist. $gone = ['team' => int[], 'objective' => int[], 'zone' => int[]].
     * The key is removed (the marker stays, unassigned). Returns [doc, how many references were cleared].
     *
     * @return array{0: array, 1: int}
     */
    public static function clearRefs(array $doc, array $gone): array
    {
        $n = 0;
        foreach ($doc['layers'] ?? [] as $li => $layer) {
            foreach ($layer['elements'] as $ei => $el) {
                foreach (self::REF_KEYS as $kind => $key) {
                    if (isset($el[$key]) && in_array((int) $el[$key], array_map('intval', $gone[$kind] ?? []), true)) {
                        unset($doc['layers'][$li]['elements'][$ei][$key]);
                        $n++;
                    }
                }
            }
        }
        return [$doc, $n];
    }

    /**
     * Rewrite references through old-id => new-id maps (a game copy). A reference with no mapping is removed and counted.
     * $maps = ['team' => [old => new], 'objective' => [...], 'zone' => [...]].
     *
     * @return array{0: array, 1: int}
     */
    public static function remapRefs(array $doc, array $maps): array
    {
        $dropped = 0;
        foreach ($doc['layers'] ?? [] as $li => $layer) {
            foreach ($layer['elements'] as $ei => $el) {
                foreach (self::REF_KEYS as $kind => $key) {
                    if (!array_key_exists($key, $el)) {
                        continue;
                    }
                    $map = $maps[$kind] ?? [];
                    $old = (int) $el[$key];
                    if (isset($map[$old])) {
                        $doc['layers'][$li]['elements'][$ei][$key] = (int) $map[$old];
                    } else {
                        unset($doc['layers'][$li]['elements'][$ei][$key]);
                        $dropped++;
                    }
                }
            }
        }
        return [$doc, $dropped];
    }

    /**
     * Mirror or turn a clean layout about the bounding box of its playable cells ('mirror_x', 'mirror_y', 'rot180'), so the
     * playable area maps onto itself as far as it is symmetric. Elements, labels and annotations move; ids and refs stay.
     * Returns the transformed document (callers re-validate it: a lopsided base can push things out of the area), or null
     * when the mirror would put a cell, a corner or a ring centre off the grid (problem code `transform_off_grid`): nothing
     * is wrapped onto another row and nothing is dropped. The JS twin is BgmCore.transform and returns null the same way.
     */
    public static function transform(array $doc, string $op, array $roles): ?array
    {
        $w = (int) $doc['grid']['w'];
        $h = (int) $doc['grid']['h'];
        $minX = $w;
        $maxX = -1;
        $minY = $h;
        $maxY = -1;
        for ($i = 0, $n = $w * $h; $i < $n; $i++) {
            if ($roles['playable'][$i] !== "\0") {
                $x = $i % $w;
                $y = intdiv($i, $w);
                $minX = min($minX, $x);
                $maxX = max($maxX, $x);
                $minY = min($minY, $y);
                $maxY = max($maxY, $y);
            }
        }
        if ($maxX < 0) {
            return $doc;
        }
        $fx = $op === 'mirror_x' || $op === 'rot180';
        $fy = $op === 'mirror_y' || $op === 'rot180';
        $sx = $minX + $maxX;
        $sy = $minY + $maxY;
        // Cell index flip, and corner (grid line) flip.
        $cx = static fn (int $x): int => $fx ? $sx - $x : $x;
        $cy = static fn (int $y): int => $fy ? $sy - $y : $y;
        $px = static fn ($x) => $fx ? $sx + 1 - $x : $x;
        $py = static fn ($y) => $fy ? $sy + 1 - $y : $y;
        $cellOk   = static fn (int $x, int $y): bool => $x >= 0 && $x < $w && $y >= 0 && $y < $h;
        $cornerOk = static fn ($x, $y): bool => $x >= 0 && $x <= $w && $y >= 0 && $y <= $h;
        foreach ($doc['layers'] as $li => $layer) {
            foreach ($layer['elements'] as $ei => $el) {
                $sh = $el['shape'];
                switch ($sh['kind']) {
                    case 'point':
                        $sh['x'] = $cx($sh['x']);
                        $sh['y'] = $cy($sh['y']);
                        if (!$cellOk($sh['x'], $sh['y'])) {
                            return null;
                        }
                        break;
                    case 'rect':
                        $sh['x'] = $fx ? $sx - ($sh['x'] + $sh['w'] - 1) : $sh['x'];
                        $sh['y'] = $fy ? $sy - ($sh['y'] + $sh['h'] - 1) : $sh['y'];
                        if (!$cellOk($sh['x'], $sh['y']) || !$cellOk($sh['x'] + $sh['w'] - 1, $sh['y'] + $sh['h'] - 1)) {
                            return null;
                        }
                        break;
                    case 'cells':
                        $set = self::runsToSet($sh['runs'], $w, $h);
                        $out = str_repeat("\0", $w * $h);
                        for ($i = 0, $n = $w * $h; $i < $n; $i++) {
                            if ($set[$i] !== "\0") {
                                $nx = $cx($i % $w);
                                $ny = $cy(intdiv($i, $w));
                                if (!$cellOk($nx, $ny)) {
                                    return null;
                                }
                                $out[$ny * $w + $nx] = "\1";
                            }
                        }
                        $sh['runs'] = self::toRuns($out, $w, $h);
                        break;
                    default:
                        $sh['points'] = array_map(static fn ($p) => [$px($p[0]), $py($p[1])], $sh['points']);
                        foreach ($sh['points'] as $p) {
                            if (!$cornerOk($p[0], $p[1])) {
                                return null;
                            }
                        }
                }
                $doc['layers'][$li]['elements'][$ei]['shape'] = $sh;
            }
        }
        $flipRot = static fn (int $r): int => $op === 'rot180' ? ($r + 180) % 360 : (360 - $r) % 360;
        foreach ($doc['labels'] as $i => $lab) {
            if (isset($lab['at'])) {
                $doc['labels'][$i]['at'] = [$px($lab['at'][0]), $py($lab['at'][1])];
            }
            if (isset($lab['offset'])) {
                $doc['labels'][$i]['offset'] = [$fx ? -$lab['offset'][0] : $lab['offset'][0], $fy ? -$lab['offset'][1] : $lab['offset'][1]];
            }
            if (isset($lab['leader']['to'])) {
                $doc['labels'][$i]['leader']['to'] = [$px($lab['leader']['to'][0]), $py($lab['leader']['to'][1])];
            }
            $doc['labels'][$i]['rot'] = $flipRot((int) ($lab['rot'] ?? 0));
        }
        foreach ($doc['annotations'] as $i => $a) {
            if ($a['type'] === 'range_ring') {
                $doc['annotations'][$i]['at'] = [$cx($a['at'][0]), $cy($a['at'][1])];
                if (!$cellOk((int) $doc['annotations'][$i]['at'][0], (int) $doc['annotations'][$i]['at'][1])) {
                    return null;
                }
            } else {
                $doc['annotations'][$i]['from'] = [$px($a['from'][0]), $py($a['from'][1])];
                $doc['annotations'][$i]['to']   = [$px($a['to'][0]), $py($a['to'][1])];
            }
        }
        return $doc;
    }

    // -----------------------------------------------------------------------
    // Rigid placement onto another field (phase 7). JS twin: BgmCore.footprintBox / BgmCore.place.
    // -----------------------------------------------------------------------

    /**
     * The footprint box of a clean layout: the bounding box, in cells, of everything its elements cover. Points, rects and
     * cell runs count their cells; a line or polygon counts the cells its corners span (per axis [min, max - 1], or the two
     * cells either side of a line that lies along one grid line), so every corner lies on the box's edge or inside it. Labels
     * and annotations do not count. Null when the layout has no element.
     *
     * @return array{x: int, y: int, w: int, h: int}|null
     */
    public static function footprintBox(array $doc): ?array
    {
        $w = (int) $doc['grid']['w'];
        $h = (int) $doc['grid']['h'];
        $x0 = PHP_INT_MAX;
        $y0 = PHP_INT_MAX;
        $x1 = -1;
        $y1 = -1;
        $add = static function (int $xa, int $ya, int $xb, int $yb) use (&$x0, &$y0, &$x1, &$y1, $w, $h): void {
            $xa = max(0, $xa);
            $ya = max(0, $ya);
            $xb = min($w - 1, $xb);
            $yb = min($h - 1, $yb);
            if ($xa > $xb || $ya > $yb) {
                return;
            }
            $x0 = min($x0, $xa);
            $y0 = min($y0, $ya);
            $x1 = max($x1, $xb);
            $y1 = max($y1, $yb);
        };
        foreach ($doc['layers'] ?? [] as $layer) {
            foreach ($layer['elements'] ?? [] as $el) {
                $sh = $el['shape'];
                switch ($sh['kind']) {
                    case 'point':
                        $add((int) $sh['x'], (int) $sh['y'], (int) $sh['x'], (int) $sh['y']);
                        break;
                    case 'rect':
                        $add((int) $sh['x'], (int) $sh['y'], (int) $sh['x'] + (int) $sh['w'] - 1, (int) $sh['y'] + (int) $sh['h'] - 1);
                        break;
                    case 'cells':
                        foreach ($sh['runs'] as [$ry, $rx0, $rx1]) {
                            $add((int) $rx0, (int) $ry, (int) $rx1, (int) $ry);
                        }
                        break;
                    default:
                        $xs = array_map(static fn ($p) => (int) $p[0], $sh['points']);
                        $ys = array_map(static fn ($p) => (int) $p[1], $sh['points']);
                        $ax = min($xs);
                        $bx = max($xs);
                        $ay = min($ys);
                        $by = max($ys);
                        $add($ax === $bx ? $ax - 1 : $ax, $ay === $by ? $ay - 1 : $ay, $ax === $bx ? $ax : $bx - 1, $ay === $by ? $ay : $by - 1);
                }
            }
        }
        return $x1 < 0 ? null : ['x' => $x0, 'y' => $y0, 'w' => $x1 - $x0 + 1, 'h' => $y1 - $y0 + 1];
    }

    /**
     * Rigidly move a clean layout onto another grid: mirror (about the footprint box), turn clockwise by 90 degrees
     * `rot` times, then slide so the turned box's top-left cell is `(dx, dy)`. Nothing is scaled. `$t` = ['rot' => 0|90|180|270,
     * 'mirror' => bool, 'dx' => int, 'dy' => int]. Labels keep their `rot` (text stays upright); an `offset` turns as a vector.
     * Labels and annotations that leave the label margin (or the grid, for rings and measures) are dropped and listed.
     * Returns null when the turned box does not lie inside the target grid. `base` becomes `$base`, `playable` null.
     *
     * @param array{w: int, h: int} $grid
     * @param ?array{field_id: int, version: int} $base
     * @return array{doc: array, dropped: list<string>, box: array{x: int, y: int, w: int, h: int}}|null
     */
    public static function place(array $doc, array $t, array $grid, ?array $base): ?array
    {
        $rot = (int) ($t['rot'] ?? 0);
        $mirror = !empty($t['mirror']);
        $dx = (int) ($t['dx'] ?? 0);
        $dy = (int) ($t['dy'] ?? 0);
        if (!in_array($rot, [0, 90, 180, 270], true)) {
            return null;
        }
        $gw = (int) $grid['w'];
        $lm = (int) BattleGameCatalog::LIMITS['label_margin'];
        $gh = (int) $grid['h'];
        $box = self::footprintBox($doc) ?? ['x' => 0, 'y' => 0, 'w' => 0, 'h' => 0];
        $bw = $box['w'];
        $bh = $box['h'];
        $nw = $rot === 90 || $rot === 270 ? $bh : $bw;
        $nh = $rot === 90 || $rot === 270 ? $bw : $bh;
        if ($dx < 0 || $dy < 0 || $dx + $nw > $gw || $dy + $nh > $gh) {
            return null;
        }
        // Cells (corner = false) and corners (corner = true) as [x, y]; floats pass through for labels and measures.
        $pt = static function ($x, $y, bool $corner) use ($rot, $mirror, $dx, $dy, $box, $bw, $bh) {
            $u = $x - $box['x'];
            $v = $y - $box['y'];
            if ($mirror) {
                $u = ($corner ? $bw : $bw - 1) - $u;
            }
            $k = $corner ? 0 : 1;
            switch ($rot) {
                case 90:
                    [$u, $v] = [$bh - $k - $v, $u];
                    break;
                case 180:
                    [$u, $v] = [$bw - $k - $u, $bh - $k - $v];
                    break;
                case 270:
                    [$u, $v] = [$v, $bw - $k - $u];
                    break;
            }
            return [$dx + $u, $dy + $v];
        };
        $vec = static function ($a, $b) use ($rot, $mirror) {
            if ($mirror) {
                $a = -$a;
            }
            switch ($rot) {
                case 90:
                    return [-$b, $a];
                case 180:
                    return [-$a, -$b];
                case 270:
                    return [$b, -$a];
            }
            return [$a, $b];
        };
        $r1 = static fn ($v) => (float) (round($v * 10) / 10) + 0.0;
        $out = $doc;
        $out['grid'] = ['w' => $gw, 'h' => $gh];
        $out['base'] = $base;
        $out['playable'] = null;
        foreach ($out['layers'] as $li => $layer) {
            foreach ($layer['elements'] as $ei => $el) {
                $sh = $el['shape'];
                switch ($sh['kind']) {
                    case 'point':
                        [$sh['x'], $sh['y']] = $pt((int) $sh['x'], (int) $sh['y'], false);
                        break;
                    case 'rect':
                        [$ax, $ay] = $pt((int) $sh['x'], (int) $sh['y'], true);
                        [$bx, $by] = $pt((int) $sh['x'] + (int) $sh['w'], (int) $sh['y'] + (int) $sh['h'], true);
                        $sh = ['kind' => 'rect', 'x' => min($ax, $bx), 'y' => min($ay, $by), 'w' => abs($bx - $ax), 'h' => abs($by - $ay)];
                        break;
                    case 'cells':
                        $set = self::runsToSet($sh['runs'], (int) $doc['grid']['w'], (int) $doc['grid']['h']);
                        $res = str_repeat("\0", $gw * $gh);
                        for ($i = 0, $n = strlen($set); $i < $n; $i++) {
                            if ($set[$i] !== "\0") {
                                [$cx, $cy] = $pt($i % (int) $doc['grid']['w'], intdiv($i, (int) $doc['grid']['w']), false);
                                if ($cx < 0 || $cy < 0 || $cx >= $gw || $cy >= $gh) {
                                    return null;
                                }
                                $res[$cy * $gw + $cx] = "\1";
                            }
                        }
                        $sh['runs'] = self::toRuns($res, $gw, $gh);
                        break;
                    default:
                        $sh['points'] = array_map(static fn ($p) => $pt((int) $p[0], (int) $p[1], true), $sh['points']);
                }
                $out['layers'][$li]['elements'][$ei]['shape'] = $sh;
            }
        }
        $dropped = [];
        $labels = [];
        foreach ($doc['labels'] as $lab) {
            $keep = true;
            if (isset($lab['at'])) {
                [$ax, $ay] = $pt($lab['at'][0], $lab['at'][1], true);
                $lab['at'] = [$r1($ax), $r1($ay)];
                $keep = $lab['at'][0] >= -$lm && $lab['at'][0] <= $gw + $lm && $lab['at'][1] >= -$lm && $lab['at'][1] <= $gh + $lm;
            }
            if (isset($lab['offset'])) {
                [$ox, $oy] = $vec($lab['offset'][0], $lab['offset'][1]);
                $lab['offset'] = [$r1($ox), $r1($oy)];
            }
            if (isset($lab['leader']['to'])) {
                [$lx, $ly] = $pt($lab['leader']['to'][0], $lab['leader']['to'][1], true);
                $lab['leader']['to'] = [$r1($lx), $r1($ly)];
                $keep = $keep && $lab['leader']['to'][0] >= -$lm && $lab['leader']['to'][0] <= $gw + $lm && $lab['leader']['to'][1] >= -$lm && $lab['leader']['to'][1] <= $gh + $lm;
            }
            if ($keep) {
                $labels[] = $lab;
            } else {
                $dropped[] = (string) $lab['id'];
            }
        }
        $out['labels'] = $labels;
        $anns = [];
        foreach ($doc['annotations'] as $a) {
            if ($a['type'] === 'range_ring') {
                [$rx, $ry] = $pt((int) $a['at'][0], (int) $a['at'][1], false);
                $a['at'] = [$rx, $ry];
                $keep = $rx >= 0 && $rx < $gw && $ry >= 0 && $ry < $gh;
            } else {
                [$fx, $fy] = $pt($a['from'][0], $a['from'][1], true);
                [$tx, $ty] = $pt($a['to'][0], $a['to'][1], true);
                $a['from'] = [$r1($fx), $r1($fy)];
                $a['to'] = [$r1($tx), $r1($ty)];
                $keep = true;
                foreach ([$a['from'], $a['to']] as [$mx, $my]) {
                    $keep = $keep && $mx >= 0 && $mx <= $gw && $my >= 0 && $my <= $gh;
                }
            }
            if ($keep) {
                $anns[] = $a;
            } else {
                $dropped[] = (string) $a['id'];
            }
        }
        $out['annotations'] = $anns;
        return ['doc' => $out, 'dropped' => $dropped, 'box' => ['x' => $dx, 'y' => $dy, 'w' => $nw, 'h' => $nh]];
    }

    // -----------------------------------------------------------------------
    // Cell roles of a validated document
    // -----------------------------------------------------------------------

    /** @return array{w: int, h: int, playable: string, nogo: string} byte sets of the validated (clean) document */
    public static function cellRoles(array $fieldDoc): array
    {
        $w = (int) $fieldDoc['grid']['w'];
        $h = (int) $fieldDoc['grid']['h'];
        $nogo = str_repeat("\0", $w * $h);
        foreach ($fieldDoc['nogo'] ?? [] as $z) {
            $nogo |= self::runsToSet($z['runs'] ?? [], $w, $h);
        }
        return ['w' => $w, 'h' => $h, 'playable' => self::runsToSet($fieldDoc['playable'] ?? [], $w, $h), 'nogo' => $nogo];
    }
}
