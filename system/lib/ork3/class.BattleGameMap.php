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
            $pts = array_map(static fn($p) => [2 * (int) $p[0], 2 * (int) $p[1]], $shape['points'] ?? []);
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
                    $out[] = array_values(array_filter($cells, static fn($c) => $c[0] >= 0 && $c[1] >= 0 && $c[0] < $w && $c[1] < $h));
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
        $p = array_map(static fn($q) => [(int) $q[0], (int) $q[1]], array_values($points));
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
                }
            }
            $cleanLayers[] = ['id' => $layerId, 'elements' => $out];
        }

        // 9 and 10. Labels.
        $cleanLabels = [];
        foreach ($lists['labels'] as $i => $lab) {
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
    private static function cleanElement(array $el, string $layer, string $path, int $w, int $h, object $v): ?array
    {
        $L     = BattleGameCatalog::LIMITS;
        $types = BattleGameCatalog::FIELD_ELEMENT_TYPES[$layer];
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
        return ['id' => null, 'type' => $type, 'shape' => $s, 'name' => $name, 'note' => $note];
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
