/*
 * BgmCore (window.BgmCore): the map editor's pure logic. No DOM, no clock, no network.
 *
 * Geometry and validation mirror BattleGameMap (PHP) and are held to the same fixtures
 * (tests/fixtures/battlegame-maps/*.json): change one, change the other. Editing functions return a
 * NEW document and never mutate their input. Everything is integer arithmetic on a grid of 5 ft cells.
 *
 * A document is the schema-1 field document (see docs/superpowers/plans/..-phase-5-field-bases.md):
 * { schema, kind: 'field', cell_ft, grid: {w, h}, north, playable: runs, nogo: [...], layers: [...], labels: [...] }
 * where runs are [y, x0, x1] rows of cells and shapes are cells | rect | line | polygon | point.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.BgmCore = factory();
})(this, function () {
    'use strict';

    var CAT = null;

    /** Store the catalogue (BglConfig.catalog.map in the browser, catalog-map.json in tests). */
    function configure(mapCatalog) { CAT = mapCatalog; }
    function cat() {
        if (!CAT) throw new Error('BgmCore.configure(mapCatalog) has not been called');
        return CAT;
    }
    function lim(k) { return cat().limits[k]; }

    // Layout mode (phase 6): the editor works on a layout document; the same editing functions read the type table
    // for the current mode, and `newProblems` judges a layout against its pinned base and the game's references.
    var MODE = 'field', LAYOUT_CTX = { base: null, refs: { team: [], objective: [], zone: [] } };
    function setMode(m) { MODE = m === 'layout' ? 'layout' : 'field'; }
    function setLayoutContext(base, refs) { LAYOUT_CTX = { base: base || null, refs: refs || { team: [], objective: [], zone: [] } }; }
    function layoutContext() { return LAYOUT_CTX; }
    /** type => {label, shapes, ...} of a layer in the current mode. */
    function typesOf(layer) { return MODE === 'layout' ? cat().layout_types[layer] : cat().field_types[layer]; }

    // ------------------------------------------------------------------ small helpers

    function isInt(v) { return typeof v === 'number' && Number.isSafeInteger(v); }
    function isNum(v) { return typeof v === 'number' && isFinite(v); }
    function isObj(v) { return v !== null && typeof v === 'object' && !Array.isArray(v); }
    function has(o, k) { return o !== null && o !== undefined && Object.prototype.hasOwnProperty.call(o, k); }
    function oneDecimal(v) { return Math.abs(v * 10 - Math.round(v * 10)) < 1e-9; }
    function clone(v) { return JSON.parse(JSON.stringify(v)); }
    function floorDiv(a, b) { return Math.floor(a / b); }
    /** PHP's `$v ?? $d`: the default for null and undefined. */
    function dflt(v, d) { return v === null || v === undefined ? d : v; }

    function stripText(s) {
        return String(s).replace(/[\x00-\x1F\x7F]/g, '').replace(/^\p{Z}+|\p{Z}+$/gu, '');
    }
    function cpLen(s) { return Array.from(s).length; }
    function utf8Len(s) {
        var n = 0;
        for (var i = 0; i < s.length; i++) {
            var c = s.charCodeAt(i);
            if (c < 0x80) n += 1;
            else if (c < 0x800) n += 2;
            else if (c >= 0xD800 && c <= 0xDBFF) { n += 4; i++; }
            else n += 3;
        }
        return n;
    }
    /** Nesting depth of containers, counted iteratively and abandoned past `cap` (review n1: no stack overflow on hostile input). */
    function depthOf(v, cap) {
        if (v === null || typeof v !== 'object') return 0;
        var max = 0, stack = [[v, 1]];
        while (stack.length) {
            var top = stack.pop(), node = top[0], d = top[1];
            if (d > max) max = d;
            if (cap !== undefined && max > cap) return max;
            var kids = Array.isArray(node) ? node : Object.keys(node).map(function (k) { return node[k]; });
            for (var i = 0; i < kids.length; i++) {
                if (kids[i] !== null && typeof kids[i] === 'object') stack.push([kids[i], d + 1]);
            }
        }
        return max;
    }
    var LONE_SURROGATE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?:^|[^\uD800-\uDBFF])[\uDC00-\uDFFF]/;
    /** True when any string or key in the tree holds a half of a surrogate pair (PHP's json_decode refuses those: review m4). */
    function hasLoneSurrogate(v) {
        var stack = [v];
        while (stack.length) {
            var x = stack.pop();
            if (typeof x === 'string') { if (LONE_SURROGATE.test(x)) return true; continue; }
            if (x === null || typeof x !== 'object') continue;
            if (Array.isArray(x)) { for (var i = 0; i < x.length; i++) stack.push(x[i]); continue; }
            var keys = Object.keys(x);
            for (var j = 0; j < keys.length; j++) { if (LONE_SURROGATE.test(keys[j])) return true; stack.push(x[keys[j]]); }
        }
        return false;
    }

    // ------------------------------------------------------------------ cell sets (Uint8Array, index y*w + x)

    function makeSet(w, h) { return new Uint8Array(w * h); }

    function runsToSet(runs, w, h) {
        var set = makeSet(w, h);
        for (var i = 0; i < runs.length; i++) {
            var y = runs[i][0];
            if (y < 0 || y >= h) continue;
            var x0 = Math.max(0, runs[i][1]);
            var x1 = Math.min(w - 1, runs[i][2]);
            for (var x = x0; x <= x1; x++) set[y * w + x] = 1;
        }
        return set;
    }

    function toRuns(set, w, h) {
        var runs = [];
        for (var y = 0; y < h; y++) {
            var x = 0;
            while (x < w) {
                if (set[y * w + x]) {
                    var x0 = x;
                    while (x + 1 < w && set[y * w + x + 1]) x++;
                    runs.push([y, x0, x]);
                }
                x++;
            }
        }
        return runs;
    }

    function setCount(set) {
        var n = 0;
        for (var i = 0; i < set.length; i++) if (set[i]) n++;
        return n;
    }
    function setUnion(a, b) {
        var o = new Uint8Array(a.length);
        for (var i = 0; i < a.length; i++) o[i] = a[i] || b[i] ? 1 : 0;
        return o;
    }
    function setSubtract(a, b) {
        var o = new Uint8Array(a.length);
        for (var i = 0; i < a.length; i++) o[i] = a[i] && !b[i] ? 1 : 0;
        return o;
    }
    function setIntersects(a, b) {
        for (var i = 0; i < a.length; i++) if (a[i] && b[i]) return true;
        return false;
    }

    /** Number of 4-connected components. */
    function components(set, w, h) {
        var seen = new Uint8Array(w * h);
        var count = 0;
        for (var i = 0; i < set.length; i++) {
            if (!set[i] || seen[i]) continue;
            count++;
            seen[i] = 1;
            var stack = [i];
            while (stack.length) {
                var c = stack.pop();
                var x = c % w, y = (c - x) / w;
                var nb = [[x - 1, y], [x + 1, y], [x, y - 1], [x, y + 1]];
                for (var k = 0; k < 4; k++) {
                    var nx = nb[k][0], ny = nb[k][1];
                    if (nx < 0 || ny < 0 || nx >= w || ny >= h) continue;
                    var j = ny * w + nx;
                    if (set[j] && !seen[j]) { seen[j] = 1; stack.push(j); }
                }
            }
        }
        return count;
    }

    // ------------------------------------------------------------------ geometry

    function pointInPolygon2(px, py, pts) {
        var n = pts.length, i, xi, yi, xj, yj;
        for (i = 0; i < n; i++) {
            xi = pts[i][0]; yi = pts[i][1];
            xj = pts[(i + 1) % n][0]; yj = pts[(i + 1) % n][1];
            var cross = (xj - xi) * (py - yi) - (yj - yi) * (px - xi);
            if (cross === 0 && px >= Math.min(xi, xj) && px <= Math.max(xi, xj) && py >= Math.min(yi, yj) && py <= Math.max(yi, yj)) return true;
        }
        var inside = false;
        for (i = 0; i < n; i++) {
            xi = pts[i][0]; yi = pts[i][1];
            xj = pts[(i + 1) % n][0]; yj = pts[(i + 1) % n][1];
            if ((yi > py) !== (yj > py)) {
                var dy = yj - yi;
                var lhs = (px - xi) * dy;
                var rhs = (xj - xi) * (py - yi);
                if (dy > 0 ? lhs < rhs : lhs > rhs) inside = !inside;
            }
        }
        return inside;
    }

    /** The cells a cells / rect / polygon shape covers, clipped to the grid. */
    function rasterizeArea(shape, w, h) {
        if (shape.kind === 'cells') return runsToSet(shape.runs || [], w, h);
        var set = makeSet(w, h), x, y;
        if (shape.kind === 'rect') {
            for (y = Math.max(0, shape.y); y < Math.min(h, shape.y + shape.h); y++) {
                for (x = Math.max(0, shape.x); x < Math.min(w, shape.x + shape.w); x++) set[y * w + x] = 1;
            }
        } else if (shape.kind === 'polygon') {
            var pts = (shape.points || []).map(function (p) { return [2 * p[0], 2 * p[1]]; });
            if (pts.length < 3) return set;
            var minX = pts[0][0], maxX = minX, minY = pts[0][1], maxY = minY;
            pts.forEach(function (p) {
                minX = Math.min(minX, p[0]); maxX = Math.max(maxX, p[0]);
                minY = Math.min(minY, p[1]); maxY = Math.max(maxY, p[1]);
            });
            for (y = Math.max(0, minY / 2); y < Math.min(h, maxY / 2 + 1); y++) {
                for (x = Math.max(0, minX / 2); x < Math.min(w, maxX / 2 + 1); x++) {
                    if (pointInPolygon2(2 * x + 1, 2 * y + 1, pts)) set[y * w + x] = 1;
                }
            }
        }
        return set;
    }

    /** One entry per grid-line step: 1 or 2 in-grid cells [x, y]. See BattleGameMap::edgeSamples. */
    function edgeSamples(points, closed, w, h) {
        var segments = [], i, n = points.length;
        for (i = 0; i + 1 < n; i++) segments.push([points[i], points[i + 1]]);
        if (closed && n >= 2) segments.push([points[n - 1], points[0]]);
        var out = [];
        segments.forEach(function (seg) {
            var x0 = seg[0][0], y0 = seg[0][1];
            var dx = seg[1][0] - x0, dy = seg[1][1] - y0;
            var steps = Math.max(Math.abs(dx), Math.abs(dy));
            if (steps === 0) return;
            var prev = null;
            for (var k = 0; k <= steps; k++) {
                var p = [x0 + floorDiv(2 * dx * k + steps, 2 * steps), y0 + floorDiv(2 * dy * k + steps, 2 * steps)];
                if (prev) {
                    var cells = [];
                    if (p[0] !== prev[0] && p[1] !== prev[1]) {
                        cells.push([Math.min(p[0], prev[0]), Math.min(p[1], prev[1])]);
                    } else if (p[0] !== prev[0]) {
                        var mx = Math.min(p[0], prev[0]);
                        cells.push([mx, p[1] - 1], [mx, p[1]]);
                    } else {
                        var my = Math.min(p[1], prev[1]);
                        cells.push([p[0] - 1, my], [p[0], my]);
                    }
                    out.push(cells.filter(function (c) { return c[0] >= 0 && c[1] >= 0 && c[0] < w && c[1] < h; }));
                }
                prev = p;
            }
        });
        return out;
    }

    function orient(a, b, c) {
        var v = (b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]);
        return v > 0 ? 1 : (v < 0 ? -1 : 0);
    }
    function onSegment(a, b, p) {
        return p[0] >= Math.min(a[0], b[0]) && p[0] <= Math.max(a[0], b[0]) && p[1] >= Math.min(a[1], b[1]) && p[1] <= Math.max(a[1], b[1]);
    }
    function segmentsTouch(a, b, c, d) {
        var o1 = orient(a, b, c), o2 = orient(a, b, d), o3 = orient(c, d, a), o4 = orient(c, d, b);
        if (o1 !== o2 && o3 !== o4) return true;
        return (o1 === 0 && onSegment(a, b, c)) || (o2 === 0 && onSegment(a, b, d)) || (o3 === 0 && onSegment(c, d, a)) || (o4 === 0 && onSegment(c, d, b));
    }

    function isSimplePolygon(points) {
        var n = points.length, i, j;
        if (n < 3) return false;
        for (i = 0; i < n; i++) {
            var q = points[(i + 1) % n];
            if (points[i][0] === q[0] && points[i][1] === q[1]) return false;
        }
        for (i = 0; i < n; i++) {
            var a = points[i], b = points[(i + 1) % n], c = points[(i + 2) % n];
            if (orient(b, a, c) === 0 && ((a[0] - b[0]) * (c[0] - b[0]) + (a[1] - b[1]) * (c[1] - b[1])) > 0) return false;
            for (j = i + 1; j < n; j++) {
                if (j === i + 1 || (i === 0 && j === n - 1)) continue;
                if (segmentsTouch(points[i], points[(i + 1) % n], points[j], points[(j + 1) % n])) return false;
            }
        }
        return true;
    }

    /** Straight-line feet between two cells {x, y} (centre to centre). Not rounded: show it with Math.round. */
    function distanceFt(a, b) {
        var dx = a.x - b.x, dy = a.y - b.y;
        return cat().cell_ft * Math.sqrt(dx * dx + dy * dy);
    }

    /** Cells whose centre is within radiusFt of the centre of cell (cx, cy). */
    function ringCells(cx, cy, radiusFt, w, h) {
        var set = makeSet(w, h);
        var r = radiusFt / cat().cell_ft, r2 = r * r;
        var reach = Math.ceil(r);
        for (var y = Math.max(0, cy - reach); y <= Math.min(h - 1, cy + reach); y++) {
            for (var x = Math.max(0, cx - reach); x <= Math.min(w - 1, cx + reach); x++) {
                var dx = x - cx, dy = y - cy;
                if (dx * dx + dy * dy <= r2 + 1e-9) set[y * w + x] = 1;
            }
        }
        return set;
    }

    // ------------------------------------------------------------------ validation (mirrors BattleGameMap)

    /** Decode with the same caps as PHP. Returns {ok, doc, errors:[{code, path}]}. */
    function decode(raw) {
        var fail = function (code) { return { ok: false, doc: null, errors: [{ code: code, path: '' }] }; };
        if (typeof raw !== 'string') return fail('bad_json');
        if (utf8Len(raw) > lim('map_doc_bytes')) return fail('too_large');
        if (!/^[ \t\r\n]*\{/.test(raw)) return fail('bad_json');
        var doc;
        try { doc = JSON.parse(raw); } catch (e) { return fail('bad_json'); }
        if (!isObj(doc)) return fail('bad_json');
        if (depthOf(doc, lim('map_depth')) > lim('map_depth')) return fail('too_deep');
        if (hasLoneSurrogate(doc)) return fail('bad_text');
        return { ok: true, doc: doc, errors: [] };
    }

    function cleanText(raw, max, path, errs) {
        if (typeof raw !== 'string') {
            if (raw !== null && raw !== undefined && raw !== '') errs.push({ code: 'bad_value', path: path });
            return '';
        }
        var s = stripText(raw);
        if (LONE_SURROGATE.test(s)) {
            errs.push({ code: 'bad_text', path: path });
            return s.replace(/[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/g, '\uFFFD').slice(0, max);   // keeps one error, not a second "empty"

        }
        if (cpLen(s) > max) {
            errs.push({ code: 'text_too_long', path: path });
            return Array.from(s).slice(0, max).join('');
        }
        return s;
    }

    function cleanPos(raw, minX, maxX, minY, maxY) {
        if (!Array.isArray(raw) || raw.length !== 2 || !isNum(raw[0]) || !isNum(raw[1])) return null;
        var x = raw[0], y = raw[1];
        if (!oneDecimal(x) || !oneDecimal(y) || x < minX || x > maxX || y < minY || y > maxY) return null;
        return [x, y];
    }

    /** Clean runs, or null when an error was reported. */
    function cleanRuns(runs, path, w, h, errs) {
        var ok = true, clean = [], i;
        for (i = 0; i < runs.length; i++) {
            var r = runs[i];
            if (!Array.isArray(r) || r.length !== 3 || !isInt(r[0]) || !isInt(r[1]) || !isInt(r[2])) {
                errs.push({ code: 'bad_runs', path: path + '[' + i + ']' }); ok = false; continue;
            }
            if (r[0] < 0 || r[0] >= h || r[1] < 0 || r[1] > r[2] || r[2] >= w) {
                errs.push({ code: 'out_of_grid', path: path + '[' + i + ']' }); ok = false; continue;
            }
            clean.push([r[0], r[1], r[2]]);
        }
        if (!ok) return null;
        for (i = 1; i < clean.length; i++) {
            var p = clean[i - 1], c = clean[i];
            if (c[0] < p[0] || (c[0] === p[0] && (c[1] < p[1] || c[1] <= p[2] + 1))) {
                errs.push({ code: 'bad_runs', path: path });
                return null;
            }
        }
        return clean;
    }

    function cleanPoints(raw, min, path, w, h, errs) {
        if (!Array.isArray(raw)) { errs.push({ code: 'bad_value', path: path }); return null; }
        if (raw.length < min) { errs.push({ code: 'too_few_points', path: path }); return null; }
        if (raw.length > lim('map_points')) { errs.push({ code: 'too_many_points', path: path }); return null; }
        var out = [];
        for (var i = 0; i < raw.length; i++) {
            var p = raw[i];
            if (!Array.isArray(p) || p.length !== 2 || !isInt(p[0]) || !isInt(p[1])) {
                errs.push({ code: 'bad_value', path: path + '[' + i + ']' }); return null;
            }
            if (p[0] < 0 || p[1] < 0 || p[0] > w || p[1] > h) {
                errs.push({ code: 'out_of_grid', path: path + '[' + i + ']' }); return null;
            }
            out.push([p[0], p[1]]);
        }
        return out;
    }

    /** The cells an element of a clean field covers, for ground checks: a point one cell, a line the cells along it (both sides of each step), an area its rasterised cells. */
    function groundCells(shape, w, h) {
        var set;
        if (shape.kind === 'point') { set = makeSet(w, h); set[shape.y * w + shape.x] = 1; return set; }
        if (shape.kind === 'line') {
            set = makeSet(w, h);
            edgeSamples(shape.points, false, w, h).forEach(function (cells) { cells.forEach(function (c) { set[c[1] * w + c[0]] = 1; }); });
            return set;
        }
        return rasterizeArea(shape, w, h);
    }

    /** The types that take a colour: the catalogue's colored_types (BattleGameCatalog::MAP_COLORED_TYPES), else the list as of writing. */
    function coloredTypes() { return cat().colored_types || ['wall', 'cone', 'context_area', 'other']; }

    // Mirrored in BattleGameMap (NON_SPATIAL_OBJECTIVES, CONTEXT_MARKERS, ASYMMETRIC_STRUCTURES, START_MARKERS).
    var NON_SPATIAL_OBJECTIVES = ['elimination', 'last_player_standing', 'kill_count', 'vip_assassination', 'infection_conversion', 'no_winner_practice', 'skill_drill', 'brawl'];
    var CONTEXT_MARKERS = ['reeve', 'monster_start'];
    var ASYMMETRIC_STRUCTURES = ['asymmetric_attack_defense', 'pve_roles', 'vip'];
    var START_MARKERS = ['team_start', 'respawn', 'spawn', 'base', 'monster_start'];

    function cleanElement(el, layer, path, w, h, errs, typeTable) {
        var types = typeTable || typesOf(layer);
        var type = el.type;
        if (typeof type !== 'string' || !has(types, type)) { errs.push({ code: 'bad_type', path: path + '.type' }); return null; }
        var name = cleanText(el.name, lim('text_name'), path + '.name', errs);
        var note = cleanText(el.note, lim('text_note'), path + '.note', errs);
        var shape = el.shape;
        var kind = isObj(shape) ? shape.kind : null;
        if (!isObj(shape) || typeof kind !== 'string' || types[type].shapes.indexOf(kind) < 0) {
            errs.push({ code: 'bad_shape_kind', path: path + '.shape.kind' }); return null;
        }
        var sp = path + '.shape', s = { kind: kind }, x, y;
        if (kind === 'point') {
            if (!isInt(shape.x) || !isInt(shape.y)) { errs.push({ code: 'bad_value', path: sp }); return null; }
            x = shape.x; y = shape.y;
            if (x < 0 || y < 0 || x >= w || y >= h) { errs.push({ code: 'out_of_grid', path: sp }); return null; }
            s.x = x; s.y = y;
        } else if (kind === 'rect') {
            var ks = ['x', 'y', 'w', 'h'];
            for (var i = 0; i < 4; i++) if (!isInt(shape[ks[i]])) { errs.push({ code: 'bad_rect', path: sp }); return null; }
            if (shape.w < 1 || shape.h < 1) { errs.push({ code: 'bad_rect', path: sp }); return null; }
            if (shape.x < 0 || shape.y < 0 || shape.x + shape.w > w || shape.y + shape.h > h) { errs.push({ code: 'out_of_grid', path: sp }); return null; }
            s.x = shape.x; s.y = shape.y; s.w = shape.w; s.h = shape.h;
        } else if (kind === 'line' || kind === 'polygon') {
            var pts = cleanPoints(shape.points, kind === 'line' ? 2 : 3, sp + '.points', w, h, errs);
            if (pts === null) return null;
            s.points = pts;
            if (kind === 'polygon') {
                if (!isSimplePolygon(pts)) { errs.push({ code: 'bad_polygon', path: sp }); return null; }
                var fill = dflt(shape.fill, true);
                if (typeof fill !== 'boolean') { errs.push({ code: 'bad_value', path: sp + '.fill' }); return null; }
                s.fill = fill;
            }
        } else if (kind === 'cells') {
            if (!Array.isArray(shape.runs)) { errs.push({ code: 'bad_value', path: sp + '.runs' }); return null; }
            var runs = cleanRuns(shape.runs, sp + '.runs', w, h, errs);
            if (runs === null) return null;
            if (runs.length === 0) { errs.push({ code: 'bad_runs', path: sp + '.runs' }); return null; }
            s.runs = runs;
        }
        var out = { id: null, type: type, shape: s, name: name, note: note };
        // Terrain areas and hazards (areas and points) may ask the map to print their name (or type) on them; stored only when on.
        var showLabel = dflt(el.show_label, null);
        if (showLabel !== null && typeof showLabel !== 'boolean') { errs.push({ code: 'bad_value', path: path + '.show_label' }); return null; }
        if (showLabel === true && (layer === 'terrain' || (layer === 'features' && type === 'hazard'))) out.show_label = true;
        // An Other Space shows its label unless switched off (stored only when off).
        if (showLabel === false && layer === 'features' && type === 'context_area') out.show_label = false;
        // An Other Object can show one of the catalogue's icons.
        if (layer === 'features' && type === 'other') {
            var icon = dflt(el.icon, null);
            if (icon !== null && icon !== '') {
                if (typeof icon !== 'string' || !has(cat().map_icons || {}, icon)) { errs.push({ code: 'bad_value', path: path + '.icon' }); return null; }
                out.icon = icon;
            }
        }
        // Walls and cones take one of the eleven palette colours; a cone also sits in the centre or a corner of its space.
        if ((layer === 'features' || layer === 'structures') && coloredTypes().indexOf(type) >= 0) {
            var color = dflt(el.color, null);
            if (color !== null && color !== '') {
                if (typeof color !== 'string' || !has(cat().map_colors || {}, color)) { errs.push({ code: 'bad_value', path: path + '.color' }); return null; }
                out.color = color;
            }
            if (type === 'cone') {
                var anchor = dflt(el.anchor, null);
                if (anchor !== null && anchor !== '') {
                    if (typeof anchor !== 'string' || (cat().cone_anchors || []).indexOf(anchor) < 0) { errs.push({ code: 'bad_value', path: path + '.anchor' }); return null; }
                    if (anchor !== 'c') out.anchor = anchor;
                }
            }
        }
        return out;
    }

    /** The labels of a document (field or layout): same rules, same error codes as BattleGameMap::cleanLabels. */
    function cleanLabels(labels, elementIds, w, h, okId, errs) {
        var cleanLabels = [];
        labels.forEach(function (lab, i2) {
            var path = 'labels[' + i2 + ']';
            if (!isObj(lab)) { errs.push({ code: 'bad_value', path: path }); return; }
            var id = okId(path + '.id', lab.id);
            var text = cleanText(lab.text, lim('text_label'), path + '.text', errs);
            if (text === '') errs.push({ code: 'label_empty', path: path + '.text' });
            var c = { id: id, text: text };
            var hasAt = has(lab, 'at'), hasAttach = has(lab, 'attach');
            if (hasAt === hasAttach) {
                errs.push({ code: 'bad_label_pos', path: path });
            } else if (hasAt) {
                var at = cleanPos(lab.at, -lim('label_margin'), w + lim('label_margin'), -lim('label_margin'), h + lim('label_margin'));
                if (at === null) errs.push({ code: 'bad_label_pos', path: path + '.at' }); else c.at = at;
            } else {
                if (typeof lab.attach !== 'string' || !has(elementIds, lab.attach)) errs.push({ code: 'bad_attach', path: path + '.attach' });
                else c.attach = lab.attach;
                if (has(lab, 'offset')) {
                    var off = cleanPos(lab.offset, -20, 20, -20, 20);
                    if (off === null) errs.push({ code: 'bad_label_pos', path: path + '.offset' }); else c.offset = off;
                }
            }
            var size = dflt(lab.size, 'm');
            if (typeof size !== 'string' || ['s', 'm', 'l'].indexOf(size) < 0) { errs.push({ code: 'bad_size', path: path + '.size' }); size = 'm'; }
            c.size = size;
            var rot = dflt(lab.rot, 0);
            if (!isInt(rot) || rot < 0 || rot > 345 || rot % 15 !== 0) { errs.push({ code: 'bad_rot', path: path + '.rot' }); rot = 0; }
            c.rot = rot;
            if (has(lab, 'leader')) {
                var ld = lab.leader;
                if (!isObj(ld)) {
                    errs.push({ code: 'bad_value', path: path + '.leader' });
                } else {
                    var hasTo = has(ld, 'to'), hasToEl = has(ld, 'to_element'), leader = {};
                    if (hasTo === hasToEl) {
                        errs.push({ code: 'bad_label_pos', path: path + '.leader' });
                    } else if (hasTo) {
                        var to = cleanPos(ld.to, -lim('label_margin'), w + lim('label_margin'), -lim('label_margin'), h + lim('label_margin'));
                        if (to === null) errs.push({ code: 'bad_label_pos', path: path + '.leader.to' }); else leader.to = to;
                    } else if (typeof ld.to_element !== 'string' || !has(elementIds, ld.to_element)) {
                        errs.push({ code: 'bad_attach', path: path + '.leader.to_element' });
                    } else {
                        leader.to_element = ld.to_element;
                    }
                    var arrow = dflt(ld.arrow, false);
                    if (typeof arrow !== 'boolean') { errs.push({ code: 'bad_value', path: path + '.leader.arrow' }); arrow = false; }
                    leader.arrow = arrow;
                    c.leader = leader;
                }
            }
            cleanLabels.push(c);
        });
        return cleanLabels;
    }

    /** At most `map_errors_max` problems, then one `too_many_errors` (review m2), exactly as BattleGameMap::capErrors. */
    function capErrors(errs) {
        var max = lim('map_errors_max');
        if (errs.length <= max) return errs;
        return errs.slice(0, max).concat([{ code: 'too_many_errors', path: '' }]);
    }

    /** Same verdict as BattleGameMap::validateField: {clean, errors, warnings, summary}. */
    function validateField(doc) {
        var r = validateFieldAll(doc);
        r.errors = capErrors(r.errors);
        return r;
    }

    function validateFieldAll(doc) {
        var errs = [];
        var fin = function (c, w, s) { return { clean: errs.length ? null : c, errors: errs, warnings: errs.length ? [] : w, summary: errs.length ? {} : s }; };
        if (!isObj(doc)) return { clean: null, errors: [{ code: 'bad_json', path: '' }], warnings: [], summary: {} };
        var i, k;

        // 1. Envelope
        if (!(isInt(doc.schema) && doc.schema === 1)) errs.push({ code: 'bad_schema', path: 'schema' });
        if (doc.kind !== 'field') errs.push({ code: 'bad_kind', path: 'kind' });
        if (!(isInt(doc.cell_ft) && doc.cell_ft === cat().cell_ft)) errs.push({ code: 'bad_cell_ft', path: 'cell_ft' });
        if (errs.length) return fin(null, [], {});

        // 2. Grid
        var g = doc.grid;
        if (!isObj(g) || !isInt(g.w) || !isInt(g.h) || g.w < lim('grid_min') || g.w > lim('grid_max') || g.h < lim('grid_min') || g.h > lim('grid_max')) {
            errs.push({ code: 'bad_grid', path: 'grid' });
            return fin(null, [], {});
        }
        var w = g.w, h = g.h;

        // 3. North
        var north = 0;
        if (has(doc, 'north')) {
            if (isInt(doc.north) && doc.north >= 0 && doc.north <= 359) north = doc.north;
            else errs.push({ code: 'bad_north', path: 'north' });
        }

        // 4. Counts
        var lists = {}, badValue = false;
        ['playable', 'nogo', 'layers', 'labels'].forEach(function (key) {
            var val = dflt(doc[key], []);
            if (!Array.isArray(val)) { errs.push({ code: 'bad_value', path: key }); badValue = true; val = []; }
            lists[key] = val;
        });
        if (badValue) return fin(null, [], {});
        var elementCount = 0, runCount = lists.playable.length;
        var isAny = function (v) { return v !== null && typeof v === 'object'; };
        lists.layers.forEach(function (layer) {
            var els = isAny(layer) ? dflt(layer.elements, []) : [];
            if (!Array.isArray(els)) els = [];
            elementCount += els.length;
            els.forEach(function (el) {
                if (isAny(el) && isAny(el.shape) && el.shape.kind === 'cells' && Array.isArray(el.shape.runs)) runCount += el.shape.runs.length;
            });
        });
        lists.nogo.forEach(function (z) {
            if (isAny(z) && Array.isArray(z.runs)) runCount += z.runs.length;
        });
        if (elementCount > lim('map_elements')) errs.push({ code: 'too_many_elements', path: 'layers' });
        if (lists.labels.length > lim('map_labels')) errs.push({ code: 'too_many_labels', path: 'labels' });
        if (lists.nogo.length > lim('map_nogo')) errs.push({ code: 'too_many_nogo', path: 'nogo' });
        if (runCount > lim('map_runs')) errs.push({ code: 'too_many_runs', path: '' });
        if (errs.some(function (e) { return /^too_many_/.test(e.code); })) return fin(null, [], {});

        // Layers
        var layerEls = { terrain: null, features: null }, seenLayer = {};
        lists.layers.forEach(function (layer, li) {
            var lid = isObj(layer) && typeof layer.id === 'string' ? layer.id : '';
            if (!has(layerEls, lid) || has(seenLayer, lid)) { errs.push({ code: 'bad_layer', path: 'layers[' + li + ']' }); return; }
            seenLayer[lid] = li;
            var els = dflt(layer.elements, []);
            if (!Array.isArray(els)) { errs.push({ code: 'bad_value', path: 'layers[' + li + '].elements' }); return; }
            layerEls[lid] = { index: li, elements: els };
        });

        // 5. Ids
        var ids = {};
        var okId = function (path, id) {
            if (typeof id !== 'string' || !/^[a-z][0-9]{1,5}$/.test(id)) { errs.push({ code: 'bad_id', path: path }); return null; }
            if (has(ids, id)) { errs.push({ code: 'dup_id', path: path }); return null; }
            ids[id] = true;
            return id;
        };

        // 6 and 7. Playable and no-go
        var cleanPlayable = cleanRuns(lists.playable, 'playable', w, h, errs);
        var playableSet = cleanPlayable !== null ? runsToSet(cleanPlayable, w, h) : null;
        if (cleanPlayable !== null && cleanPlayable.length === 0) errs.push({ code: 'playable_empty', path: 'playable' });
        var cleanNogo = [], nogoSet = makeSet(w, h);
        lists.nogo.forEach(function (z, zi) {
            var path = 'nogo[' + zi + ']';
            if (!isObj(z)) { errs.push({ code: 'bad_value', path: path }); return; }
            var id = okId(path + '.id', z.id);
            var name = cleanText(z.name, lim('text_name'), path + '.name', errs);
            if (name === '') errs.push({ code: 'nogo_name_required', path: path + '.name' });
            var note = cleanText(z.note, lim('text_note'), path + '.note', errs);
            var runsIn = dflt(z.runs, []);
            var runs = null;
            if (Array.isArray(runsIn)) {
                runs = cleanRuns(runsIn, path + '.runs', w, h, errs);
                if (runs !== null && runs.length === 0) errs.push({ code: 'bad_runs', path: path + '.runs' });
            } else {
                errs.push({ code: 'bad_value', path: path + '.runs' });
            }
            if (runs && runs.length) {
                var zs = runsToSet(runs, w, h);
                if (playableSet !== null && setIntersects(playableSet, zs)) errs.push({ code: 'nogo_overlap', path: path });
                nogoSet = setUnion(nogoSet, zs);
            }
            cleanNogo.push({ id: id, name: name, note: note, runs: runs || [] });
        });

        // 8. Elements
        var elementIds = {}, cleanLayers = [], outPaths = { terrain: [], features: [] };
        ['terrain', 'features'].forEach(function (layerId) {
            var out = [], info = layerEls[layerId];
            ((info && info.elements) || []).forEach(function (el, ei) {
                var path = 'layers[' + info.index + '].elements[' + ei + ']';
                if (!isObj(el)) { errs.push({ code: 'bad_value', path: path }); return; }
                var id = okId(path + '.id', el.id);
                if (id !== null) elementIds[id] = true;
                var c = cleanElement(el, layerId, path, w, h, errs);
                if (c !== null) { c.id = id; out.push(c); outPaths[layerId].push(path); }
            });
            cleanLayers.push({ id: layerId, elements: out });
        });

        // 9 and 10. Labels
        var cleanLabelList = cleanLabels(lists.labels, elementIds, w, h, okId, errs);

        if (errs.length) return fin(null, [], {});

        var warnings = [];
        if (playableSet !== null) {
            if (components(playableSet, w, h) > 1) warnings.push({ code: 'playable_disconnected', path: 'playable' });
            for (k = 0; k < cleanPlayable.length; k++) {
                var r = cleanPlayable[k];
                if (r[0] === 0 || r[0] === h - 1 || r[1] === 0 || r[2] === w - 1) { warnings.push({ code: 'playable_on_edge', path: 'playable' }); break; }
            }
            // Playable ground running up to (or over) a road, a parking lot or water. No-go cells are not playable.
            var walk = makeSet(w, h), nn = w * h;
            for (k = 0; k < nn; k++) walk[k] = playableSet[k] && !nogoSet[k] ? 1 : 0;
            cleanLayers.forEach(function (cl) {
                cl.elements.forEach(function (e, ek) {
                    var traffic = (cl.id === 'features' && e.type === 'road') || (cl.id === 'terrain' && e.type === 'parking_lot');
                    var water = cl.id === 'terrain' && e.type === 'water';
                    if (!traffic && !water) return;
                    var cells = groundCells(e.shape, w, h), hit = false;
                    for (var i = 0; i < nn && !hit; i++) {
                        if (!cells[i]) continue;
                        var x = i % w, y = Math.floor(i / w);
                        hit = !!walk[i] || (traffic && ((x > 0 && walk[i - 1]) || (x < w - 1 && walk[i + 1]) || (y > 0 && walk[i - w]) || (y < h - 1 && walk[i + w])));
                    }
                    if (hit) warnings.push({ code: traffic ? 'playable_near_traffic' : 'playable_over_water', path: outPaths[cl.id][ek] });
                });
            });
        }
        // A hazard with neither a name nor a note says nothing about what it is.
        cleanLayers.forEach(function (cl) {
            cl.elements.forEach(function (e, ek) {
                if (cl.id === 'features' && e.type === 'hazard' && e.name === '' && e.note === '') warnings.push({ code: 'hazard_unnamed', path: outPaths.features[ek] });
            });
        });
        var summary = {
            grid_w: w, grid_h: h, playable_cells: setCount(playableSet), nogo_cells: setCount(nogoSet),
            element_count: elementCount, label_count: cleanLabelList.length
        };
        var clean = {
            schema: 1, kind: 'field', cell_ft: cat().cell_ft, grid: { w: w, h: h }, north: north,
            playable: cleanPlayable, nogo: cleanNogo, layers: cleanLayers, labels: cleanLabelList
        };
        return fin(clean, warnings, summary);
    }

    // ------------------------------------------------------------------ layouts (mirror BattleGameMap::validateLayout and friends)

    /** Same verdict as BattleGameMap::validateLayout: {clean, errors, warnings: [], summary}. baseDoc is a clean field document or null. */
    function validateLayout(doc, baseDoc, refs) {
        var r = validateLayoutAll(doc, baseDoc, refs || {});
        r.errors = capErrors(r.errors);
        return r;
    }

    function containmentProblem(shape, layer, w, h, playable, nogo, type) {
        var kind = shape.kind, i;
        if (layer === 'structures' && (kind === 'line' || kind === 'polygon')) {
            var samples = edgeSamples(shape.points, kind === 'polygon', w, h), outside = false;
            for (i = 0; i < samples.length; i++) {
                var cells = samples[i], inside = false, hits = cells.length > 0;
                for (var j = 0; j < cells.length; j++) {
                    var k = cells[j][1] * w + cells[j][0];
                    if (playable[k]) inside = true;
                    if (!nogo[k]) hits = false;
                }
                if (hits) return 'in_nogo';
                if (!inside) outside = true;
            }
            return outside ? 'outside_playable' : null;
        }
        var set;
        if (kind === 'point') { set = makeSet(w, h); set[shape.y * w + shape.x] = 1; } else set = rasterizeArea(shape, w, h);
        var n = w * h, hitNogo = false, offPlay = false;
        for (i = 0; i < n; i++) {
            if (!set[i]) continue;
            if (nogo[i]) hitNogo = true;
            if (!playable[i]) offPlay = true;
        }
        if (hitNogo) return 'in_nogo';
        if (layer !== 'zones' && offPlay && !(layer === 'markers' && CONTEXT_MARKERS.indexOf(type) >= 0)) return 'outside_playable';
        return null;
    }

    function validateLayoutAll(doc, baseDoc, refs) {
        var errs = [], L = cat().limits;
        var fin = function (c, s) { return { clean: errs.length ? null : c, errors: errs, warnings: [], summary: errs.length ? {} : s }; };
        if (!isObj(doc)) return { clean: null, errors: [{ code: 'bad_json', path: '' }], warnings: [], summary: {} };
        var i, key;

        if (!(isInt(doc.schema) && doc.schema === 1)) errs.push({ code: 'bad_schema', path: 'schema' });
        if (doc.kind !== 'layout') errs.push({ code: 'bad_kind', path: 'kind' });
        if (!(isInt(doc.cell_ft) && doc.cell_ft === cat().cell_ft)) errs.push({ code: 'bad_cell_ft', path: 'cell_ft' });
        if (errs.length) return fin(null, {});

        var g = doc.grid;
        if (!isObj(g) || !isInt(g.w) || !isInt(g.h) || g.w < L.grid_min || g.w > L.grid_max || g.h < L.grid_min || g.h > L.grid_max) {
            errs.push({ code: 'bad_grid', path: 'grid' });
            return fin(null, {});
        }
        var w = g.w, h = g.h, base = null, cleanPlayable = null, roles;

        if (has(doc, 'base') && doc.base !== null) {
            var b = doc.base;
            if (!isObj(b) || !isInt(b.field_id) || b.field_id < 1 || !isInt(b.version) || b.version < 1 || !baseDoc) {
                errs.push({ code: 'bad_base', path: 'base' });
                return fin(null, {});
            }
            base = { field_id: b.field_id, version: b.version };
            if (baseDoc.grid.w !== w || baseDoc.grid.h !== h) { errs.push({ code: 'grid_mismatch', path: 'grid' }); return fin(null, {}); }
            if (has(doc, 'playable') && doc.playable !== null) errs.push({ code: 'playable_not_allowed', path: 'playable' });
            roles = cellRoles(baseDoc);
        } else {
            var playableSet = makeSet(w, h);
            playableSet.fill(1);
            if (has(doc, 'playable') && doc.playable !== null) {
                if (!Array.isArray(doc.playable)) {
                    errs.push({ code: 'bad_value', path: 'playable' });
                    playableSet = null;
                } else {
                    cleanPlayable = cleanRuns(doc.playable, 'playable', w, h, errs);
                    playableSet = cleanPlayable !== null ? runsToSet(cleanPlayable, w, h) : null;
                    if (cleanPlayable !== null && cleanPlayable.length === 0) errs.push({ code: 'playable_empty', path: 'playable' });
                }
            }
            roles = { w: w, h: h, playable: playableSet, nogo: makeSet(w, h) };
        }

        var lists = {};
        ['layers', 'labels', 'annotations'].forEach(function (k) {
            var val = dflt(doc[k], []);
            if (!Array.isArray(val)) { errs.push({ code: 'bad_value', path: k }); val = []; }
            lists[k] = val;
        });
        if (errs.some(function (e) { return e.code === 'bad_value'; })) return fin(null, {});
        var elementCount = 0, runCount = cleanPlayable ? cleanPlayable.length : 0;
        var isAny = function (v) { return v !== null && typeof v === 'object'; };
        lists.layers.forEach(function (layer) {
            var els = isAny(layer) ? dflt(layer.elements, []) : [];
            if (!Array.isArray(els)) els = [];
            elementCount += els.length;
            els.forEach(function (el) {
                if (isAny(el) && isAny(el.shape) && el.shape.kind === 'cells' && Array.isArray(el.shape.runs)) runCount += el.shape.runs.length;
            });
        });
        if (elementCount > L.map_elements) errs.push({ code: 'too_many_elements', path: 'layers' });
        if (lists.labels.length > L.map_labels) errs.push({ code: 'too_many_labels', path: 'labels' });
        if (lists.annotations.length > L.map_annotations) errs.push({ code: 'too_many_annotations', path: 'annotations' });
        if (runCount > L.map_runs) errs.push({ code: 'too_many_runs', path: '' });
        if (errs.some(function (e) { return /^too_many_/.test(e.code); })) return fin(null, {});

        var layerEls = { zones: null, structures: null, markers: null }, seenLayer = {};
        lists.layers.forEach(function (layer, li) {
            var lid = isObj(layer) && typeof layer.id === 'string' ? layer.id : '';
            if (!has(layerEls, lid) || has(seenLayer, lid)) { errs.push({ code: 'bad_layer', path: 'layers[' + li + ']' }); return; }
            seenLayer[lid] = li;
            var els = dflt(layer.elements, []);
            if (!Array.isArray(els)) { errs.push({ code: 'bad_value', path: 'layers[' + li + '].elements' }); return; }
            layerEls[lid] = { index: li, elements: els };
        });

        var ids = {};
        var okId = function (path, id) {
            if (typeof id !== 'string' || !/^[a-z][0-9]{1,5}$/.test(id)) { errs.push({ code: 'bad_id', path: path }); return null; }
            if (has(ids, id)) { errs.push({ code: 'dup_id', path: path }); return null; }
            ids[id] = true;
            return id;
        };

        var REFK = [['team', 'team_id'], ['objective', 'objective_id'], ['zone', 'zone_id']];
        var elementIds = {}, cleanLayers = [];
        ['zones', 'structures', 'markers'].forEach(function (layerId) {
            var out = [], info = layerEls[layerId], types = cat().layout_types[layerId];
            ((info && info.elements) || []).forEach(function (el, ei) {
                var path = 'layers[' + info.index + '].elements[' + ei + ']';
                if (!isObj(el)) { errs.push({ code: 'bad_value', path: path }); return; }
                var id = okId(path + '.id', el.id);
                if (id !== null) elementIds[id] = true;
                var c = cleanElement(el, layerId, path, w, h, errs, types);
                if (c === null) return;
                c.id = id;
                var refKinds = types[c.type].refs;
                REFK.forEach(function (kk) {
                    var kind = kk[0], k = kk[1];
                    if (refKinds.indexOf(kind) < 0 || !has(el, k) || el[k] === null) return;
                    if (!isInt(el[k])) errs.push({ code: 'bad_value', path: path + '.' + k });
                    else if ((refs[kind] || []).map(Number).indexOf(el[k]) < 0) errs.push({ code: 'bad_' + kind + '_ref', path: path + '.' + k });
                    else c[k] = el[k];
                });
                if (refKinds.indexOf('seq') >= 0 && has(el, 'seq') && el.seq !== null) {
                    if (!isInt(el.seq) || el.seq < 1 || el.seq > L.seq_max) errs.push({ code: 'bad_seq', path: path + '.seq' });
                    else c.seq = el.seq;
                } else if (refKinds.indexOf('seq') >= 0 && c.objective_id !== undefined) {
                    // Review game-wright-22: a marker linked to a staged objective takes the stage as its order when it has none of its own.
                    var st = (refs.objective_stage || {})[c.objective_id];
                    if (isInt(st) && st >= 1 && st <= L.seq_max) c.seq = st;
                }
                if (roles.playable !== null) {
                    var why = containmentProblem(c.shape, layerId, w, h, roles.playable, roles.nogo, c.type);
                    if (why !== null) errs.push({ code: why, path: path + '.shape' });
                }
                out.push(c);
            });
            cleanLayers.push({ id: layerId, elements: out });
        });

        var cleanLabelList = cleanLabels(lists.labels, elementIds, w, h, okId, errs);

        var cleanAnn = [];
        lists.annotations.forEach(function (a, ai) {
            var path = 'annotations[' + ai + ']';
            if (!isObj(a)) { errs.push({ code: 'bad_value', path: path }); return; }
            var aid = okId(path + '.id', a.id);
            if (aid !== null && aid.charAt(0) !== 'a') errs.push({ code: 'bad_id', path: path + '.id' });
            if (a.type === 'range_ring') {
                var at = a.at, rf = a.radius_ft;
                if (!Array.isArray(at) || at.length !== 2 || !isInt(at[0]) || !isInt(at[1]) || at[0] < 0 || at[0] >= w || at[1] < 0 || at[1] >= h ||
                    !isInt(rf) || rf < 5 || rf > L.ring_ft_max || rf % 5 !== 0) errs.push({ code: 'bad_annotation', path: path });
                else cleanAnn.push({ id: aid, type: 'range_ring', at: [at[0], at[1]], radius_ft: rf });
            } else if (a.type === 'measure') {
                var from = cleanPos(a.from, 0, w, 0, h), to = cleanPos(a.to, 0, w, 0, h);
                if (from === null || to === null) errs.push({ code: 'bad_annotation', path: path });
                else cleanAnn.push({ id: aid, type: 'measure', from: from, to: to });
            } else {
                errs.push({ code: 'bad_annotation', path: path });
            }
        });

        if (errs.length) return fin(null, {});
        var clean = {
            schema: 1, kind: 'layout', cell_ft: cat().cell_ft, grid: { w: w, h: h },
            base: base, playable: base === null ? cleanPlayable : null,
            layers: cleanLayers, labels: cleanLabelList, annotations: cleanAnn
        };
        return fin(clean, { element_count: elementCount, label_count: cleanLabelList.length, annotation_count: cleanAnn.length });
    }

    /** The cell roles of a clean layout: the base's, or its own mask (whole grid when null). */
    function layoutRoles(doc, baseDoc) {
        var w = doc.grid.w, h = doc.grid.h;
        if (doc.base && baseDoc) return cellRoles(baseDoc);
        var p;
        if (doc.playable === null || doc.playable === undefined) { p = makeSet(w, h); p.fill(1); } else p = runsToSet(doc.playable, w, h);
        return { w: w, h: h, playable: p, nogo: makeSet(w, h) };
    }

    function closerThanFt(a, b, ft) {
        var dx = a[0] - b[0], dy = a[1] - b[1], cf = cat().cell_ft;
        return (dx * dx + dy * dy) * cf * cf < ft * ft;
    }

    /** The ground of a clean base field as cell sets: water and mud (terrain), structure, hazard and road (features). */
    function groundSets(base, w, h) {
        var sets = { water: makeSet(w, h), structure: makeSet(w, h), hazard: makeSet(w, h), road: makeSet(w, h), mud: makeSet(w, h) };
        (base.layers || []).forEach(function (layer) {
            layer.elements.forEach(function (e) {
                var g = null;
                if (layer.id === 'terrain') g = e.type === 'water' || e.type === 'mud' ? e.type : null;
                else if (layer.id === 'features') g = e.type === 'structure' || e.type === 'hazard' || e.type === 'road' ? e.type : null;
                if (g === null) return;
                var cells = groundCells(e.shape, w, h);
                for (var i = 0; i < cells.length; i++) if (cells[i]) sets[g][i] = 1;
            });
        });
        return sets;
    }

    var GROUND_ORDER = ['water', 'structure', 'hazard', 'road', 'mud'];
    function groundAt(sets, i) {
        for (var g = 0; g < GROUND_ORDER.length; g++) if (sets[GROUND_ORDER[g]][i]) return GROUND_ORDER[g];
        return null;
    }

    /** Measured distance between two cells in whole feet. */
    function ftBetween(a, b) {
        var dx = a[0] - b[0], dy = a[1] - b[1];
        return Math.round(Math.sqrt(dx * dx + dy * dy) * cat().cell_ft);
    }

    /**
     * Soft checks, same list and order as BattleGameMap::layoutWarnings. game: {teams: [{id, side?}], objective_ids, objective_types?: {id: type},
     * team_structure?, players_max}. base: the clean pinned field document, or null for a generic playfield.
     * Spacing and room warnings carry the measured number (ft and min_ft, or sqft per player and players).
     */
    function layoutWarnings(doc, roles, game, base) {
        var L = cat().limits, out = [], markers = [], lines = [], cf = cat().cell_ft, w = doc.grid.w, h = doc.grid.h;
        var mtypes = cat().layout_types.markers;
        doc.layers.forEach(function (layer, li) {
            if (layer.id === 'structures') {
                layer.elements.forEach(function (e, ei) {
                    if (e.shape.kind === 'line') lines.push({ path: 'layers[' + li + '].elements[' + ei + ']', shape: e.shape });
                });
            }
            if (layer.id !== 'markers') return;
            layer.elements.forEach(function (e, ei) {
                markers.push({
                    path: 'layers[' + li + '].elements[' + ei + ']', type: e.type, team: has(e, 'team_id') ? e.team_id : null,
                    objective: has(e, 'objective_id') ? e.objective_id : null, cell: [e.shape.x, e.shape.y]
                });
            });
        });
        var isSpawn = function (m) { return m.type === 'spawn' || m.type === 'respawn'; };
        markers.forEach(function (m, i) {
            if (!isSpawn(m) || m.team === null) return;
            var best = null, withTeam = null;
            for (var j = 0; j < i; j++) {
                var o = markers[j];
                if (isSpawn(o) && o.team !== null && o.team !== m.team && closerThanFt(m.cell, o.cell, L.warn_spawn_ft)) {
                    var d = ftBetween(m.cell, o.cell);
                    if (best === null || d < best) { best = d; withTeam = o.team; }
                }
            }
            if (best !== null) out.push({ code: 'spawns_close', path: m.path, ft: best, min_ft: L.warn_spawn_ft, team: m.team, other: withTeam });
        });
        markers.forEach(function (m) {
            if (!isSpawn(m) || m.team === null) return;
            var best = null, withTeam = null;
            for (var j = 0; j < markers.length; j++) {
                var o = markers[j];
                if (o.type === 'team_start' && o.team !== null && o.team !== m.team && closerThanFt(m.cell, o.cell, L.warn_spawn_enemy_ft)) {
                    var d = ftBetween(m.cell, o.cell);
                    if (best === null || d < best) { best = d; withTeam = o.team; }
                }
            }
            if (best !== null) out.push({ code: 'spawn_near_enemy_start', path: m.path, ft: best, min_ft: L.warn_spawn_enemy_ft, team: m.team, other: withTeam });
        });
        // Where one side starting nearer an objective is the design (attack and defend, players against NPCs, protect the VIP), the two fairness checks are skipped.
        var asym = ASYMMETRIC_STRUCTURES.indexOf(game.team_structure) >= 0;
        (game.teams || []).forEach(function (t) { if (['attackers', 'defenders', 'npc'].indexOf(t.side) >= 0) asym = true; });
        var starts = {}, startTeams = 0, objTypes = ['flag', 'capture_point', 'objective'];
        markers.forEach(function (m) {
            if (m.type === 'team_start' && m.team !== null) {
                if (!starts[m.team]) { starts[m.team] = []; startTeams++; }
                starts[m.team].push(m.cell);
            }
        });
        var nearestFt = function (cell, cells, best) {
            cells.forEach(function (c) {
                var dx = cell[0] - c[0], dy = cell[1] - c[1], d = Math.sqrt(dx * dx + dy * dy) * cf;
                best = best === null ? d : Math.min(best, d);
            });
            return best;
        };
        if (startTeams >= 2 && !asym) {
            markers.forEach(function (m) {
                if (objTypes.indexOf(m.type) < 0 || m.team !== null) return;
                var ds = [];
                Object.keys(starts).forEach(function (t) { ds.push(nearestFt(m.cell, starts[t], null)); });
                var mx = Math.max.apply(null, ds), mn = Math.min.apply(null, ds);
                if (mx > 0 && (mx - mn) * 100 > L.warn_imbalance_pct * mx) out.push({ code: 'start_imbalance', path: m.path });
            });
            // owned_imbalance: an objective with markers owned by two or more teams; each marker's distance to the nearest enemy start
            // should be about the same. Reported once per objective, on its most exposed marker.
            var owned = {}, order = [];
            markers.forEach(function (m) {
                if (objTypes.indexOf(m.type) < 0 || m.team === null || m.objective === null) return;
                var best = null;
                Object.keys(starts).forEach(function (t) { if (Number(t) !== m.team) best = nearestFt(m.cell, starts[t], best); });
                if (best === null) return;
                if (!has(owned, m.objective)) { owned[m.objective] = []; order.push(m.objective); }
                owned[m.objective].push({ path: m.path, team: m.team, d: best });
            });
            order.forEach(function (oid) {
                var list = owned[oid], teams = {}, nt = 0;
                list.forEach(function (e) { if (!teams[e.team]) { teams[e.team] = 1; nt++; } });
                if (nt < 2) return;
                var ds = list.map(function (e) { return e.d; }), mx = Math.max.apply(null, ds), mn = Math.min.apply(null, ds);
                if (mx > 0 && (mx - mn) * 100 > L.warn_imbalance_pct * mx) {
                    out.push({ code: 'owned_imbalance', path: list[ds.indexOf(mn)].path, objective: oid, ft_min: Math.round(mn), ft_max: Math.round(mx) });
                }
            });
        }
        (game.teams || []).forEach(function (t) {
            var ok = markers.some(function (m) { return START_MARKERS.indexOf(m.type) >= 0 && m.team === t.id; });
            if (!ok) out.push({ code: 'team_missing_start', path: 'teams.' + t.id });
        });
        var otypes = game.objective_types || {};
        (game.objective_ids || []).forEach(function (oid) {
            var otype = has(otypes, oid) ? otypes[oid] : null;
            if (otype !== null && NON_SPATIAL_OBJECTIVES.indexOf(otype) >= 0) return;
            if (!markers.some(function (m) { return m.objective === oid; })) out.push({ code: 'objective_missing', path: 'objectives.' + oid });
        });
        markers.forEach(function (m) {
            var refs = mtypes[m.type].refs, missing = false;
            if (refs.indexOf('objective') >= 0) missing = m.objective === null;
            else if (refs.indexOf('team') >= 0) missing = m.team === null;
            if (missing) out.push({ code: 'marker_unassigned', path: m.path });
        });
        var seen = {};
        markers.forEach(function (m) {
            var k = m.cell[0] + ',' + m.cell[1];
            if (seen[k]) out.push({ code: 'markers_stacked', path: m.path });
            seen[k] = true;
        });
        // Against the ground of the pinned field: marker_on_ground and spawn_near_nogo (the hazard half).
        var sets = base ? groundSets(base, w, h) : null, ground = {};
        if (sets) {
            markers.forEach(function (m) {
                var g = groundAt(sets, m.cell[1] * w + m.cell[0]);
                if (g !== null) { ground[m.path] = g; out.push({ code: 'marker_on_ground', path: m.path, ground: g }); }
            });
            // A wall, boundary or barricade run wholly through a structure or water is on the ground too.
            lines.forEach(function (ln) {
                var hit = null, samples = edgeSamples(ln.shape.points, false, w, h);
                ['water', 'structure'].forEach(function (g) {
                    if (hit !== null) return;
                    for (var si = 0; si < samples.length; si++) {
                        var cells = samples[si], all = cells.length > 0;
                        for (var ci = 0; ci < cells.length; ci++) if (!sets[g][cells[ci][1] * w + cells[ci][0]]) all = false;
                        if (all) { hit = g; return; }
                    }
                });
                if (hit !== null) out.push({ code: 'marker_on_ground', path: ln.path, ground: hit });
            });
        }
        // spawn_near_nogo: a start, spawn, respawn or base within warn_nogo_buffer_ft of a no-go cell (or a hazard, with a base).
        var buf = L.warn_nogo_buffer_ft || 15, rad = Math.floor((buf + cf - 1) / cf);
        markers.forEach(function (m) {
            if (['team_start', 'spawn', 'respawn', 'base'].indexOf(m.type) < 0) return;
            var useHaz = !!sets && ground[m.path] !== 'hazard', best = null, near = null;
            for (var dy = -rad; dy <= rad; dy++) {
                for (var dx = -rad; dx <= rad; dx++) {
                    var x = m.cell[0] + dx, y = m.cell[1] + dy, d2 = dx * dx + dy * dy;
                    if (x < 0 || y < 0 || x >= w || y >= h || d2 * cf * cf > buf * buf || (best !== null && d2 >= best)) continue;
                    var i = y * w + x;
                    if (roles.nogo[i]) { best = d2; near = 'nogo'; }
                    else if (useHaz && sets.hazard[i]) { best = d2; near = 'hazard'; }
                }
            }
            if (best !== null) out.push({ code: 'spawn_near_nogo', path: m.path, ft: Math.round(Math.sqrt(best) * cf), min_ft: buf, near: near });
        });
        var pm = game.players_max;
        if (pm !== null && pm !== undefined && pm > 0) {
            var sq = setCount(roles.playable) * cf * cf;
            if (sq < L.warn_density_sqft * pm) out.push({ code: 'density_low', path: 'playable', sqft: Math.floor(sq / pm), players: pm });
        }
        return out;
    }

    var REF_KEYS = [['team', 'team_id'], ['objective', 'objective_id'], ['zone', 'zone_id']];

    /** Drop references to deleted rows. gone = {team: [], objective: [], zone: []}. Returns {doc, cleared}. */
    function clearRefs(doc, gone) {
        var d = clone(doc), n = 0;
        d.layers.forEach(function (layer) {
            layer.elements.forEach(function (el) {
                REF_KEYS.forEach(function (kk) {
                    if (el[kk[1]] !== undefined && el[kk[1]] !== null && (gone[kk[0]] || []).map(Number).indexOf(el[kk[1]]) >= 0) { delete el[kk[1]]; n++; }
                });
            });
        });
        return { doc: d, cleared: n };
    }

    /** Rewrite refs through old => new maps; unmapped refs are removed and counted. Returns {doc, dropped}. */
    function remapRefs(doc, maps) {
        var d = clone(doc), dropped = 0;
        d.layers.forEach(function (layer) {
            layer.elements.forEach(function (el) {
                REF_KEYS.forEach(function (kk) {
                    if (!has(el, kk[1])) return;
                    var map = maps[kk[0]] || {}, old = el[kk[1]];
                    if (has(map, old)) el[kk[1]] = map[old]; else { delete el[kk[1]]; dropped++; }
                });
            });
        });
        return { doc: d, dropped: dropped };
    }

    /**
     * Mirror or turn about the bounding box of the playable cells ('mirror_x', 'mirror_y', 'rot180'). Same result as
     * BattleGameMap::transform: null when a cell, a corner or a ring centre would land off the grid (problem code
     * `transform_off_grid`), never a wrapped or dropped cell.
     */
    function transform(doc, op, roles) {
        var d = clone(doc), w = d.grid.w, h = d.grid.h;
        var minX = w, maxX = -1, minY = h, maxY = -1, i;
        for (i = 0; i < w * h; i++) {
            if (roles.playable[i]) {
                var x = i % w, y = Math.floor(i / w);
                minX = Math.min(minX, x); maxX = Math.max(maxX, x); minY = Math.min(minY, y); maxY = Math.max(maxY, y);
            }
        }
        if (maxX < 0) return d;
        var fx = op === 'mirror_x' || op === 'rot180', fy = op === 'mirror_y' || op === 'rot180';
        var sx = minX + maxX, sy = minY + maxY;
        var cx = function (v) { return fx ? sx - v : v; }, cy = function (v) { return fy ? sy - v : v; };
        var px = function (v) { return fx ? sx + 1 - v : v; }, py = function (v) { return fy ? sy + 1 - v : v; };
        var cellOk = function (a, b) { return a >= 0 && a < w && b >= 0 && b < h; };
        var cornerOk = function (a, b) { return a >= 0 && a <= w && b >= 0 && b <= h; };
        var off = false;
        d.layers.forEach(function (layer) {
            layer.elements.forEach(function (el) {
                var sh = el.shape;
                if (sh.kind === 'point') { sh.x = cx(sh.x); sh.y = cy(sh.y); if (!cellOk(sh.x, sh.y)) off = true; }
                else if (sh.kind === 'rect') {
                    if (fx) sh.x = sx - (sh.x + sh.w - 1);
                    if (fy) sh.y = sy - (sh.y + sh.h - 1);
                    if (!cellOk(sh.x, sh.y) || !cellOk(sh.x + sh.w - 1, sh.y + sh.h - 1)) off = true;
                } else if (sh.kind === 'cells') {
                    var set = runsToSet(sh.runs, w, h), out = makeSet(w, h);
                    for (var k = 0; k < w * h; k++) {
                        if (!set[k]) continue;
                        var nx = cx(k % w), ny = cy(Math.floor(k / w));
                        if (!cellOk(nx, ny)) { off = true; continue; }
                        out[ny * w + nx] = 1;
                    }
                    sh.runs = toRuns(out, w, h);
                } else {
                    sh.points = sh.points.map(function (p) { return [px(p[0]), py(p[1])]; });
                    sh.points.forEach(function (p) { if (!cornerOk(p[0], p[1])) off = true; });
                }
            });
        });
        d.labels.forEach(function (lab) {
            if (lab.at) lab.at = [px(lab.at[0]), py(lab.at[1])];
            if (lab.offset) lab.offset = [fx ? -lab.offset[0] : lab.offset[0], fy ? -lab.offset[1] : lab.offset[1]];
            if (lab.leader && lab.leader.to) lab.leader.to = [px(lab.leader.to[0]), py(lab.leader.to[1])];
            var r = lab.rot || 0;
            lab.rot = op === 'rot180' ? (r + 180) % 360 : (360 - r) % 360;
        });
        d.annotations.forEach(function (a) {
            if (a.type === 'range_ring') { a.at = [cx(a.at[0]), cy(a.at[1])]; if (!cellOk(Math.trunc(a.at[0]), Math.trunc(a.at[1]))) off = true; }
            else { a.from = [px(a.from[0]), py(a.from[1])]; a.to = [px(a.to[0]), py(a.to[1])]; }
        });
        return off ? null : d;
    }

    // ------------------------------------------------------------------ rigid placement onto another field (phase 7)

    /**
     * The footprint box of a clean layout (same as BattleGameMap::footprintBox): the bounding box, in cells, of everything its
     * elements cover. A line or polygon counts the cells its corners span, so every corner lies on the box's edge or inside it.
     * Labels and annotations do not count. null when the layout has no element.
     */
    function footprintBox(doc) {
        var w = doc.grid.w, h = doc.grid.h, x0 = Infinity, y0 = Infinity, x1 = -1, y1 = -1;
        function add(xa, ya, xb, yb) {
            xa = Math.max(0, xa); ya = Math.max(0, ya); xb = Math.min(w - 1, xb); yb = Math.min(h - 1, yb);
            if (xa > xb || ya > yb) return;
            x0 = Math.min(x0, xa); y0 = Math.min(y0, ya); x1 = Math.max(x1, xb); y1 = Math.max(y1, yb);
        }
        doc.layers.forEach(function (layer) {
            layer.elements.forEach(function (el) {
                var sh = el.shape;
                if (sh.kind === 'point') add(sh.x, sh.y, sh.x, sh.y);
                else if (sh.kind === 'rect') add(sh.x, sh.y, sh.x + sh.w - 1, sh.y + sh.h - 1);
                else if (sh.kind === 'cells') sh.runs.forEach(function (r) { add(r[1], r[0], r[2], r[0]); });
                else {
                    var xs = sh.points.map(function (p) { return p[0]; }), ys = sh.points.map(function (p) { return p[1]; });
                    var ax = Math.min.apply(null, xs), bx = Math.max.apply(null, xs), ay = Math.min.apply(null, ys), by = Math.max.apply(null, ys);
                    add(ax === bx ? ax - 1 : ax, ay === by ? ay - 1 : ay, ax === bx ? ax : bx - 1, ay === by ? ay : by - 1);
                }
            });
        });
        return x1 < 0 ? null : { x: x0, y: y0, w: x1 - x0 + 1, h: y1 - y0 + 1 };
    }

    /** The placement maths shared by place() and the fit search: returns a function (x, y, corner) => [x', y'] and the turned box size. */
    function placer(box, t) {
        var bw = box.w, bh = box.h, rot = t.rot, mirror = !!t.mirror;
        var turned = rot === 90 || rot === 270;
        return {
            w: turned ? bh : bw, h: turned ? bw : bh,
            pt: function (x, y, corner) {
                var u = x - box.x, v = y - box.y, k = corner ? 0 : 1, a;
                if (mirror) u = (corner ? bw : bw - 1) - u;
                if (rot === 90) { a = bh - k - v; v = u; u = a; }
                else if (rot === 180) { u = bw - k - u; v = bh - k - v; }
                else if (rot === 270) { a = v; v = bw - k - u; u = a; }
                return [t.dx + u, t.dy + v];
            },
            vec: function (a, b) {
                if (mirror) a = -a;
                if (rot === 90) return [-b, a];
                if (rot === 180) return [-a, -b];
                if (rot === 270) return [b, -a];
                return [a, b];
            }
        };
    }

    /**
     * Rigidly move a clean layout onto another grid (same as BattleGameMap::place): mirror about the footprint box, turn clockwise
     * `rot` degrees, slide so the turned box's top-left cell is (dx, dy). Nothing is scaled. Labels keep their `rot`; an offset turns
     * as a vector; labels and annotations that leave the margin are dropped and listed. null when the turned box is not inside the
     * target grid. Returns {doc, dropped, box}.
     */
    function place(doc, t, grid, base) {
        var rot = t.rot, dx = t.dx, dy = t.dy;
        if ([0, 90, 180, 270].indexOf(rot) < 0) return null;
        var box = footprintBox(doc) || { x: 0, y: 0, w: 0, h: 0 };
        var P = placer(box, { rot: rot, mirror: !!t.mirror, dx: dx, dy: dy });
        if (dx < 0 || dy < 0 || dx + P.w > grid.w || dy + P.h > grid.h) return null;
        var out = clone(doc), gw = grid.w, gh = grid.h, sw = doc.grid.w, sh0 = doc.grid.h;
        var r1 = function (v) { return Math.round(v * 10) / 10 + 0; };
        out.grid = { w: gw, h: gh };
        out.base = base || null;
        out.playable = null;
        var bad = false;
        out.layers.forEach(function (layer) {
            layer.elements.forEach(function (el) {
                var sh = el.shape, a, b;
                if (sh.kind === 'point') { a = P.pt(sh.x, sh.y, false); sh.x = a[0]; sh.y = a[1]; }
                else if (sh.kind === 'rect') {
                    a = P.pt(sh.x, sh.y, true); b = P.pt(sh.x + sh.w, sh.y + sh.h, true);
                    el.shape = { kind: 'rect', x: Math.min(a[0], b[0]), y: Math.min(a[1], b[1]), w: Math.abs(b[0] - a[0]), h: Math.abs(b[1] - a[1]) };
                } else if (sh.kind === 'cells') {
                    var set = runsToSet(sh.runs, sw, sh0), res = makeSet(gw, gh);
                    for (var i = 0; i < set.length; i++) {
                        if (!set[i]) continue;
                        var c = P.pt(i % sw, Math.floor(i / sw), false);
                        if (c[0] < 0 || c[1] < 0 || c[0] >= gw || c[1] >= gh) { bad = true; continue; }
                        res[c[1] * gw + c[0]] = 1;
                    }
                    sh.runs = toRuns(res, gw, gh);
                } else sh.points = sh.points.map(function (p) { return P.pt(p[0], p[1], true); });
            });
        });
        if (bad) return null;
        var dropped = [], lm = lim('label_margin'), inMargin = function (p) { return p[0] >= -lm && p[0] <= gw + lm && p[1] >= -lm && p[1] <= gh + lm; };
        out.labels = out.labels.filter(function (lab) {
            var keep = true, q;
            if (lab.at) { q = P.pt(lab.at[0], lab.at[1], true); lab.at = [r1(q[0]), r1(q[1])]; keep = inMargin(lab.at); }
            if (lab.offset) { q = P.vec(lab.offset[0], lab.offset[1]); lab.offset = [r1(q[0]), r1(q[1])]; }
            if (lab.leader && lab.leader.to) { q = P.pt(lab.leader.to[0], lab.leader.to[1], true); lab.leader.to = [r1(q[0]), r1(q[1])]; keep = keep && inMargin(lab.leader.to); }
            if (!keep) dropped.push(String(lab.id));
            return keep;
        });
        out.annotations = out.annotations.filter(function (an) {
            var keep, q, q2;
            if (an.type === 'range_ring') {
                q = P.pt(an.at[0], an.at[1], false); an.at = [q[0], q[1]];
                keep = q[0] >= 0 && q[0] < gw && q[1] >= 0 && q[1] < gh;
            } else {
                q = P.pt(an.from[0], an.from[1], true); q2 = P.pt(an.to[0], an.to[1], true);
                an.from = [r1(q[0]), r1(q[1])]; an.to = [r1(q2[0]), r1(q2[1])];
                keep = [an.from, an.to].every(function (p) { return p[0] >= 0 && p[0] <= gw && p[1] >= 0 && p[1] <= gh; });
            }
            if (!keep) dropped.push(String(an.id));
            return keep;
        });
        return { doc: out, dropped: dropped, box: { x: dx, y: dy, w: P.w, h: P.h } };
    }

    // ------------------------------------------------------------------ fit check (phase 7)

    function popcount32(v) {
        v = v - ((v >>> 1) & 0x55555555);
        v = (v & 0x33333333) + ((v >>> 2) & 0x33333333);
        return (((v + (v >>> 4)) & 0x0F0F0F0F) * 0x01010101) >>> 24;
    }

    function fitLimit(key, dflt) {
        var l = cat().limits;
        return l && has(l, key) ? l[key] : dflt;
    }

    /** Row bitsets (Uint32Array, h * ceil(w/32) words) of a byte set. */
    function bitRows(set, w, h) {
        var W = (w + 31) >> 5, out = new Uint32Array(h * W);
        for (var y = 0; y < h; y++) {
            for (var x = 0; x < w; x++) if (set[y * w + x]) out[y * W + (x >> 5)] |= (1 << (x & 31));
        }
        return out;
    }

    /** The cells (as a byte set) a layout element must have to be drawn faithfully: its area, or the cells its line passes. */
    function requirementCells(el, layerId, w, h) {
        var sh = el.shape, set, i;
        if (sh.kind === 'point') { set = makeSet(w, h); set[sh.y * w + sh.x] = 1; return set; }
        if (layerId === 'structures' && (sh.kind === 'line' || sh.kind === 'polygon')) {
            set = makeSet(w, h);
            edgeSamples(sh.points, sh.kind === 'polygon', w, h).forEach(function (cells) {
                for (i = 0; i < cells.length; i++) set[cells[i][1] * w + cells[i][0]] = 1;
            });
            return set;
        }
        return rasterizeArea(sh, w, h);
    }

    /** The oriented footprint's rows for every sub-word shift: [{v, shifts: [Uint32Array x 32]}]. */
    function shiftedRows(cells, pw) {
        var nw = ((pw + 31) >> 5) + 1, byRow = {};
        cells.forEach(function (c) { (byRow[c[1]] = byRow[c[1]] || []).push(c[0]); });
        return Object.keys(byRow).map(Number).sort(function (a, b) { return a - b; }).map(function (v) {
            var shifts = [];
            for (var s = 0; s < 32; s++) {
                var words = new Uint32Array(nw);
                byRow[v].forEach(function (u) { var b = u + s; words[b >> 5] |= (1 << (b & 31)); });
                shifts.push(words);
            }
            return { v: v, shifts: shifts };
        });
    }

    function listElements(doc) {
        var out = [];
        doc.layers.forEach(function (layer) {
            layer.elements.forEach(function (el) { out.push({ el: el, layer: layer.id }); });
        });
        return out;
    }

    /** Which (id, name) of the target's no-go zones the element's cells touch, or null. */
    function nogoZoneOf(item, sets, w, h) {
        var cells = requirementCells(item.el, item.layer, w, h);
        for (var z = 0; z < sets.length; z++) {
            for (var i = 0; i < cells.length; i++) if (cells[i] && sets[z].set[i]) return { id: sets[z].id, name: sets[z].name };
        }
        return null;
    }

    function ruleDiff(sourceRules, targetRules) {
        if (!Array.isArray(sourceRules) || !Array.isArray(targetRules)) return [];
        var s = {}, t = {}, out = [];
        sourceRules.forEach(function (r) { s[r.rule] = r; });
        targetRules.forEach(function (r) { t[r.rule] = r; });
        Object.keys(cat().site_rules || {}).forEach(function (key) {
            var a = has(s, key) ? s[key] : null, b = has(t, key) ? t[key] : null;
            if (!a && !b) return;
            var kind;
            if (a && !b) kind = 'only_source';
            else if (!a && b) kind = 'only_target';
            else if (ruleSignature(a) !== ruleSignature(b)) kind = 'differs';
            else return;
            out.push({ rule: key, kind: kind, source: a ? { value_int: a.value_int === undefined ? null : a.value_int, value_text: a.value_text || '' } : null,
                target: b ? { value_int: b.value_int === undefined ? null : b.value_int, value_text: b.value_text || '' } : null });
        });
        return out;
    }

    /**
     * The fit search as a generator: yields {done, total} progress, and returns the report. input:
     *   layout (clean layout doc), source_base (clean field doc or null), target (clean field doc), target_site ({name, has_water, playable_box}),
     *   target_rules, source_rules (rule rows, or null when the source site is not visible), game ({teams, objective_ids, players_max, ...siteConflicts game}).
     * Eight orientations, sliding placement, no scaling. Stage 1 ranks every placement whose oriented footprint box lies inside the target grid (parts may hang over unplayable cells; those become misfits) by
     * bitset cell count and keeps the best fit_keep; stage 2 places the layout exactly for each and scores whole elements.
     * See the report shape in the phase 7 plan. Pure; no DOM.
     */
    function* fitCheckSteps(input) {
        var layout = input.layout, tgt = input.target, gw = tgt.grid.w, gh = tgt.grid.h;
        var keep = fitLimit('fit_keep', 64), okPct = fitLimit('fit_ok_pct', 70), cf = cat().cell_ft;
        var items = listElements(layout), total = items.length;
        var roles = cellRoles(tgt);
        var usable = makeSet(gw, gh);
        for (var q = 0; q < usable.length; q++) usable[q] = roles.playable[q] && !roles.nogo[q] ? 1 : 0;
        var base = { field_id: input.target_field_id !== undefined ? input.target_field_id : (layout.base ? layout.base.field_id : 0),
            version: input.target_version !== undefined ? input.target_version : (layout.base ? layout.base.version : 1) };
        var box = footprintBox(layout);
        var report = {
            verdict: 'fits', transform: { rot: 0, mirror: false, dx: 0, dy: 0 }, inside: 0, total: total, misfits: [], terrain: [], warnings: [],
            conflicts: [], rule_diff: ruleDiff(input.source_rules, input.target_rules), distances_preserved: true, skipped: [], grid: { w: gw, h: gh }, doc: null
        };
        report.conflicts = siteConflicts(input.game || {}, input.target_rules || [], input.target_site || {});
        if (!box) { report.doc = place(layout, report.transform, { w: gw, h: gh }, base).doc; return report; }

        // Requirements, in source cell coordinates.
        var sw = layout.grid.w, sh0 = layout.grid.h, fms = makeSet(sw, sh0);
        items.forEach(function (it) {
            if (it.layer === 'zones') return;
            if (it.layer === 'markers' && CONTEXT_MARKERS.indexOf(it.el.type) >= 0) return; // a reeve or monster start may stand off the playable ground
            var s = requirementCells(it.el, it.layer, sw, sh0);
            for (var i = 0; i < s.length; i++) if (s[i]) fms[i] = 1;
        });
        var msCells = [];
        for (var c = 0; c < fms.length; c++) if (fms[c]) msCells.push([c % sw, Math.floor(c / sw)]);
        // Zone cells: a zone may lie on unplayable ground but never on no-go, so stage 1 subtracts the zone cells that land on no-go.
        var zset = makeSet(sw, sh0);
        items.forEach(function (it) {
            if (it.layer !== 'zones') return;
            var s = requirementCells(it.el, it.layer, sw, sh0);
            for (var i = 0; i < s.length; i++) if (s[i]) zset[i] = 1;
        });
        var zCells = [];
        for (var zc = 0; zc < zset.length; zc++) if (zset[zc]) zCells.push([zc % sw, Math.floor(zc / sw)]);
        var nogoAll = makeSet(gw, gh);
        for (var ng = 0; ng < nogoAll.length; ng++) nogoAll[ng] = roles.nogo[ng] ? 1 : 0;
        var fmsCount = 0; // cells of the as-drawn (orientation 0) footprint that lie inside its box: what stage 1 can count

        var tw = (gw + 31) >> 5, U = bitRows(usable, gw, gh), NG = bitRows(nogoAll, gw, gh);
        var origin2 = [2 * box.x + box.w, 2 * box.y + box.h];

        var orients = [];
        [0, 90, 180, 270].forEach(function (rot) { [false, true].forEach(function (mirror) { orients.push({ rot: rot, mirror: mirror }); }); });
        var plans = [], estimate = 0;
        orients.forEach(function (o, oi) {
            var P = placer(box, { rot: o.rot, mirror: o.mirror, dx: 0, dy: 0 });
            if (P.w > gw || P.h > gh) { report.skipped.push({ rot: o.rot, mirror: o.mirror }); return; }
            var cells = [], zcells = [];
            msCells.forEach(function (cell) {
                var p = P.pt(cell[0], cell[1], false);
                if (p[0] >= 0 && p[1] >= 0 && p[0] < P.w && p[1] < P.h) cells.push(p);
            });
            zCells.forEach(function (cell) {
                var p = P.pt(cell[0], cell[1], false);
                if (p[0] >= 0 && p[1] >= 0 && p[0] < P.w && p[1] < P.h) zcells.push(p);
            });
            if (oi === 0) fmsCount = cells.length;
            plans.push({ o: o, oi: oi, pw: P.w, ph: P.h, rows: shiftedRows(cells, P.w), zrows: shiftedRows(zcells, P.w) });
            estimate += (gw - P.w + 1) * (gh - P.h + 1);
        });
        var perOrient = Math.max(1, Math.ceil(keep / 8));
        var stageTotal = estimate + keep + plans.length * perOrient;
        var done = 0;
        var better = function (a, b) { // true when a ranks before b (stage 1)
            if (a.cells !== b.cells) return a.cells > b.cells;
            if (a.dist !== b.dist) return a.dist < b.dist;
            if (a.oi !== b.oi) return a.oi < b.oi;
            if (a.dy !== b.dy) return a.dy < b.dy;
            return a.dx < b.dx;
        };
        // A bounded "best N" list: candidates are batched and trimmed to the best `cap` when the batch reaches 2 * cap; once trimmed, anything not better than the cut is skipped.
        function topList(cap) { return { cap: cap, items: [], cut: null }; }
        function topAdd(list, cand) {
            if (list.cut && !better(cand, list.cut)) return;
            list.items.push(cand);
            if (list.items.length >= list.cap * 2) topTrim(list);
        }
        function topTrim(list) {
            list.items.sort(function (a, b) { return a === b ? 0 : (better(a, b) ? -1 : 1); });
            if (list.items.length > list.cap) list.items.length = list.cap;
            list.cut = list.items.length >= list.cap ? list.items[list.cap - 1] : null;
        }
        var keptAll = topList(keep), keptOri = plans.map(function () { return topList(perOrient); });

        // Stage 2 for one candidate: place exactly and count the whole elements that are inside.
        var nogoSets = (tgt.nogo || []).map(function (z) { return { id: z.id, name: z.name || '', set: runsToSet(z.runs || [], gw, gh) }; });
        function scoreCandidate(cd) {
            var t = { rot: cd.o.rot, mirror: cd.o.mirror, dx: cd.dx, dy: cd.dy };
            var placed = place(layout, t, { w: gw, h: gh }, base);
            if (!placed) return null;
            var pitems = listElements(placed.doc), bad = [], inside = 0;
            pitems.forEach(function (it, idx) {
                var prob = containmentProblem(it.el.shape, it.layer, gw, gh, roles.playable, roles.nogo, it.el.type);
                if (prob) bad.push({ idx: idx, problem: prob }); else inside++;
            });
            return { cd: cd, t: t, placed: placed, pitems: pitems, bad: bad, inside: inside };
        }
        var betterRes = function (res, cur) { // stage 2 order: more whole elements, then the stage 1 order
            if (!cur) return true;
            if (res.inside !== cur.inside) return res.inside > cur.inside;
            return better(res.cd, cur.cd);
        };

        var stop = false, stopRes = null, pi, rows, zrows, x, y;
        for (pi = 0; pi < plans.length && !stop; pi++) {
            var pl = plans[pi]; rows = pl.rows; zrows = pl.zrows;
            var x0 = 0, x1 = gw - pl.pw, y0 = 0, y1 = gh - pl.ph, sinceYield = 0;
            for (y = y0; y <= y1 && !stop; y++) {
                for (x = x0; x <= x1; x++) {
                    var wo = x >> 5, s = x & 31, n = 0, zbad = 0, r, words, bi, k;
                    for (r = 0; r < rows.length; r++) {
                        words = rows[r].shifts[s]; bi = (y + rows[r].v) * tw + wo;
                        for (k = 0; k < words.length; k++) {
                            if (wo + k >= tw) break;
                            if (words[k]) n += popcount32((words[k] & U[bi + k]) >>> 0);
                        }
                    }
                    for (r = 0; r < zrows.length; r++) {
                        words = zrows[r].shifts[s]; bi = (y + zrows[r].v) * tw + wo;
                        for (k = 0; k < words.length; k++) {
                            if (wo + k >= tw) break;
                            if (words[k]) zbad += popcount32((words[k] & NG[bi + k]) >>> 0);
                        }
                    }
                    var ddx = 2 * x + pl.pw - origin2[0], ddy = 2 * y + pl.ph - origin2[1];
                    var cand = { cells: n - zbad, dist: ddx * ddx + ddy * ddy, oi: pl.oi, dx: x, dy: y, o: pl.o };
                    topAdd(keptAll, cand);
                    topAdd(keptOri[pi], cand);
                    // Stop only when the as-drawn placement passes stage 2 in full (zones and walls can still fail there).
                    if (n === fmsCount && zbad === 0 && cand.dist === 0 && pl.oi === 0) {
                        var sres = scoreCandidate(cand);
                        if (sres && sres.inside === total) { stop = true; stopRes = sres; break; }
                    }
                }
                done += x1 - x0 + 1;
                if (++sinceYield >= 24) { sinceYield = 0; yield { done: Math.min(done, stageTotal), total: stageTotal }; }
            }
            yield { done: Math.min(done, stageTotal), total: stageTotal };
        }
        topTrim(keptAll);
        // The union of the best overall and the best of every orientation (a placement with few cells in an orientation can still hold more whole elements).
        var seen = {}, kept = [];
        keptAll.items.concat.apply(keptAll.items, keptOri.map(function (l) { topTrim(l); return l.items; })).forEach(function (cd) {
            var key = cd.oi + ',' + cd.dx + ',' + cd.dy;
            if (!seen[key]) { seen[key] = 1; kept.push(cd); }
        });
        kept.sort(function (a, b) { return a === b ? 0 : (better(a, b) ? -1 : 1); });
        done = estimate;

        // Stage 2: exact scoring.
        var best = stopRes;
        if (!best) {
            for (var ci = 0; ci < kept.length; ci++) {
                var res = scoreCandidate(kept[ci]);
                if (res && betterRes(res, best)) best = res;
                done++;
                yield { done: Math.min(estimate + ci + 1, stageTotal), total: stageTotal };
            }
        }
        if (!best) {
            // Nothing larger than the playable area fits at all.
            report.verdict = 'does_not_fit';
            report.transform = null;
            report.inside = 0;
            report.misfits = items.map(function (it) { return misfitRow(it, 'too_large', null); });
            report.needs = { w_ft: box.w * cf, h_ft: box.h * cf };
            report.have = { w_ft: gw * cf, h_ft: gh * cf };
            return report;
        }
        function misfitRow(it, reason, zone) {
            var row = { id: String(it.el.id), type: it.el.type, layer: it.layer, reason: reason };
            if (has(it.el, 'team_id') && it.el.team_id !== null) row.team_id = it.el.team_id;
            if (has(it.el, 'objective_id') && it.el.objective_id !== null) row.objective_id = it.el.objective_id;
            if (zone) row.zone = zone;
            return row;
        }
        report.transform = best.t;
        report.inside = best.inside;
        report.doc = best.placed.doc;
        report.dropped = best.placed.dropped;
        var badIdx = {};
        best.bad.forEach(function (b) {
            var it = best.pitems[b.idx];
            badIdx[b.idx] = true;
            report.misfits.push(misfitRow(it, b.problem, b.problem === 'in_nogo' ? nogoZoneOf(it, nogoSets, gw, gh) : null));
        });
        // Ground under placed markers: terrain drawn on the target (water, woods and the like), and its structures and hazards.
        var tset = [];
        (tgt.layers || []).forEach(function (layer) {
            layer.elements.forEach(function (te) {
                if (layer.id === 'terrain' || (layer.id === 'features' && (te.type === 'structure' || te.type === 'hazard'))) {
                    tset.push({ id: te.id, type: te.type, name: te.name || '', set: groundCells(te.shape, gw, gh) });
                }
            });
        });
        best.pitems.forEach(function (it, idx) {
            if (badIdx[idx] || it.layer !== 'markers') return;
            var msh = it.el.shape, mset = msh.kind === 'point' ? null : rasterizeArea(msh, gw, gh);
            tset.forEach(function (ts) {
                var hit = false;
                if (!mset) hit = !!ts.set[msh.y * gw + msh.x];
                else for (var mi = 0; mi < mset.length && !hit; mi++) if (mset[mi] && ts.set[mi]) hit = true;
                if (hit) {
                    var row = { id: String(it.el.id), type: it.el.type, terrain: { id: ts.id, type: ts.type, name: ts.name } };
                    if (has(it.el, 'team_id') && it.el.team_id !== null) row.team_id = it.el.team_id;
                    if (has(it.el, 'objective_id') && it.el.objective_id !== null) row.objective_id = it.el.objective_id;
                    report.terrain.push(row);
                }
            });
        });
        report.warnings = layoutWarnings(report.doc, roles, input.game || { teams: [], objective_ids: [], players_max: null }, tgt);
        function centre2(sh) { return [2 * sh.x + (sh.w || 1), 2 * sh.y + (sh.h || 1)]; }
        // Rigid placement keeps distances; verify on the markers anyway (the report states it).
        var srcPts = items.filter(function (it) { return it.layer === 'markers'; }).slice(0, 60);
        var dstPts = best.pitems.filter(function (it) { return it.layer === 'markers'; }).slice(0, 60);
        for (var a = 0; a < srcPts.length && report.distances_preserved; a++) {
            for (var b2 = a + 1; b2 < srcPts.length; b2++) {
                // Compare centres (doubled, to stay whole numbers): a rect marker's x, y is its top-left corner, which a turn moves differently.
                var s1 = centre2(srcPts[a].el.shape), s2 = centre2(srcPts[b2].el.shape), d1 = centre2(dstPts[a].el.shape), d2 = centre2(dstPts[b2].el.shape);
                if ((s1[0] - s2[0]) * (s1[0] - s2[0]) + (s1[1] - s2[1]) * (s1[1] - s2[1]) !== (d1[0] - d2[0]) * (d1[0] - d2[0]) + (d1[1] - d2[1]) * (d1[1] - d2[1])) {
                    report.distances_preserved = false; break;
                }
            }
        }
        // Verdict.
        var startTeams = {}, startsIn = {};
        items.forEach(function (it) { if (it.el.type === 'team_start' && it.el.team_id !== null && it.el.team_id !== undefined) startTeams[it.el.team_id] = true; });
        best.pitems.forEach(function (it, idx) {
            if (it.el.type === 'team_start' && !badIdx[idx] && it.el.team_id !== null && it.el.team_id !== undefined) startsIn[it.el.team_id] = true;
        });
        var startsOk = Object.keys(startTeams).every(function (tid) { return startsIn[tid]; });
        // Every marker that stands for an objective (a flag, a capture point) must be placed too, however many cones come with it.
        var lostObjectives = [];
        best.pitems.forEach(function (it, idx) {
            if (!badIdx[idx] || it.layer !== 'markers' || it.el.objective_id === null || it.el.objective_id === undefined) return;
            if (lostObjectives.indexOf(it.el.objective_id) < 0) lostObjectives.push(it.el.objective_id);
        });
        report.unplaced_objectives = lostObjectives;
        if (best.inside === total) report.verdict = 'fits';
        else if (best.inside * 100 >= okPct * total && startsOk && !lostObjectives.length) report.verdict = 'fits_with_changes';
        else report.verdict = 'does_not_fit';
        return report;
    }

    /** The whole search at once (tests, small inputs). */
    function fitCheck(input) {
        var g = fitCheckSteps(input), r = g.next();
        while (!r.done) r = g.next();
        return r.value;
    }

    /**
     * Run the search in time slices so the page stays responsive. Returns {promise, cancel()}; the promise resolves with the report,
     * or with {cancelled: true} after cancel().
     */
    function runFitCheck(input, opts) {
        opts = opts || {};
        var sliceMs = opts.sliceMs === undefined ? 12 : opts.sliceMs, gen = fitCheckSteps(input), cancelled = false, timer = null, finish;
        var promise = new Promise(function (resolve) { finish = resolve; });
        function slice() {
            timer = null;
            if (cancelled) { finish({ cancelled: true }); return; }
            var start = Date.now(), r;
            do {
                r = gen.next();
                if (r.done) { finish(r.value); return; }
                if (opts.onProgress) opts.onProgress(r.value);
            } while (!cancelled && Date.now() - start < sliceMs);
            if (cancelled) { finish({ cancelled: true }); return; }
            timer = setTimeout(slice, 0);
        }
        timer = setTimeout(slice, 0);
        return {
            promise: promise,
            cancel: function () {
                cancelled = true;
                if (timer !== null) { clearTimeout(timer); timer = null; finish({ cancelled: true }); }
            }
        };
    }

    /**
     * Duplicate the selected elements, mirror the copies about the playable box, and re-point team_id fromTeam to toTeam.
     * The input is not changed. Returns {doc, ids} (the new ids), or null when a copy would leave the grid (transform_off_grid). Labels attached to copied elements are copied too.
     */
    function mirrorForTeam(doc, ids, axis, fromTeamId, toTeamId, roles) {
        var clip = copyElements(doc, ids);
        var d = clone(doc), map = {}, newIds = [], off = false;
        // Mirror the copies in isolation, then add them with fresh ids.
        clip.elements.forEach(function (c) {
            var one = { grid: doc.grid, layers: [{ id: c.layer, elements: [clone(c.el)] }], labels: [], annotations: [] };
            var m = transform(one, axis, roles);
            if (!m) { off = true; return; }
            var e = m.layers[0].elements[0];
            if (e.team_id === fromTeamId) e.team_id = toTeamId;
            var nid = nextId(d, c.layer === 'markers' ? 'm' : c.layer === 'structures' ? 's' : 'z');
            map[c.el.id] = nid;
            e.id = nid;
            layerOf(d, c.layer).elements.push(e);
            newIds.push(nid);
        });
        clip.labels.forEach(function (l0) {
            var one = { grid: doc.grid, layers: [], labels: [clone(l0)], annotations: [] };
            var ml = transform(one, axis, roles);
            if (!ml) { off = true; return; }
            var l = ml.labels[0];
            l.id = nextId(d, 'l');
            l.attach = map[l0.attach];
            if (l.leader && l.leader.to_element) { if (map[l.leader.to_element]) l.leader.to_element = map[l.leader.to_element]; else delete l.leader; }
            d.labels.push(l);
        });
        return off ? null : { doc: d, ids: newIds };
    }

    /**
     * Adjust a move of the given elements by at most one cell so a moved element's edge or centre lines up with another
     * element's edge or centre, per axis. Returns {dx, dy}. Pure; positions are in cell corner coordinates.
     */
    function snapToElements(doc, movingIds, dx, dy) {
        var want = {}, mov = [], fixed = [];
        movingIds.forEach(function (i) { want[i] = true; });
        doc.layers.forEach(function (l) {
            l.elements.forEach(function (e) { (want[e.id] ? mov : fixed).push(shapeBounds(e.shape)); });
        });
        var lines = function (b, axis) { return axis === 0 ? [b[0], (b[0] + b[2]) / 2, b[2]] : [b[1], (b[1] + b[3]) / 2, b[3]]; };
        var best = function (axis, d) {
            var pick = d, bestGap = Infinity, exact = false;
            mov.forEach(function (m) {
                lines(m, axis).forEach(function (ml) {
                    fixed.forEach(function (f) {
                        lines(f, axis).forEach(function (fl) {
                            var gap = Math.abs(ml + d - fl);
                            if (gap < 1e-9) exact = true;
                            else if (gap <= 1 && gap < bestGap) { bestGap = gap; pick = fl - ml; }
                        });
                    });
                });
            });
            return exact ? d : pick;
        };
        return { dx: best(0, dx), dy: best(1, dy) };
    }

    // ------------------------------------------------------------------ site rules (mirror BattleGameFit)

    var FIT_NOUN = { projectiles: 'archery', spell_balls: 'thrown spell balls', siege: 'siege weapons', anchored_props: 'staked props', 'props.structure': 'structures' };
    var FIT_HARD_SURFACES = ['pavement', 'indoor_floor', 'gravel']; // BattleGameFit::HARD_SURFACES
    /** The noun a message uses: projectiles are archery under no_projectiles and thrown weapons under no_thrown. */
    function fitNoun(rule, sw) { return sw === 'projectiles' && rule === 'no_thrown' ? 'thrown weapons' : FIT_NOUN[sw]; }
    var FIT_FORBIDS = { no_projectiles: 'projectiles', no_thrown: 'thrown items', no_siege: 'siege weapons', no_stakes: 'staking things in the ground', no_structures: 'structures' };

    function switchLevel(game, sw) {
        var v;
        if (sw === 'anchored_props') {
            v = game.anchored_props;
            return v === null || v === undefined ? 'unset' : (Number(v) === 1 ? 'required' : 'none');
        }
        if (sw === 'props.structure') {
            var any = false;
            for (var i = 0; i < (game.props || []).length; i++) {
                var p = game.props[i];
                if (p.kind !== 'structure') continue;
                if (Number(p.required) === 1) return 'required';
                any = true;
            }
            return any ? 'allowed' : 'none';
        }
        v = game[sw] === undefined || game[sw] === null ? 'unset' : String(game[sw]);
        return ['required', 'allowed', 'none'].indexOf(v) >= 0 ? v : 'unset';
    }

    /** Same list, order and wording as BattleGameFit::siteConflicts. The catalogue's site_rules gives the order and kinds. */
    function siteConflicts(game, rules, site) {
        site = site || {};
        var by = {}, out = [], checks = cat().site_rule_checks;
        rules.forEach(function (r) { by[r.rule] = r; });
        // A pavement, indoor floor or gravel surface is a hard surface even when the rule was not ticked.
        if (!has(by, 'hard_surface') && FIT_HARD_SURFACES.indexOf(site.surface) >= 0) by.hard_surface = { rule: 'hard_surface', value_int: null, value_text: '', note: '' };
        var name = site.name ? String(site.name) : null, it = name || 'this site', It = name || 'This site';
        var add = function (rule, level, field, message) { out.push({ rule: rule, level: level, field: field, message: message }); };
        var cap1 = function (s) { return s.charAt(0).toUpperCase() + s.slice(1); };
        Object.keys(cat().site_rules).forEach(function (key) {
            if (!has(by, key)) return;
            var r = by[key], def = cat().site_rules[key];
            if (has(FIT_FORBIDS, key)) {
                checks[key].forEach(function (sw) {
                    var noun = fitNoun(key, sw), v = switchLevel(game, sw);
                    if (v === 'required') add(key, 'conflict', sw, 'This game needs ' + noun + '. ' + It + ' does not allow ' + FIT_FORBIDS[key] + '.');
                    else if (v === 'allowed') add(key, 'adjust', sw, cap1(noun) + " is optional in this game and not allowed here. This map will be marked 'no " + noun + " at this site'.");
                    else if (v === 'none') add(key, 'fits', sw, 'No ' + noun + ' needed. Fits ' + it + "'s rule.");
                    else add(key, 'ask', sw, 'Does this game use ' + noun + '? ' + It + ' does not allow ' + FIT_FORBIDS[key] + '.');
                });
            } else if (key === 'max_players') {
                if (r.value_int === null || r.value_int === undefined) return;
                var cap = Number(r.value_int), mn = game.total_min, mx = game.total_max;
                if (mn !== null && mn !== undefined && Number(mn) > cap) add(key, 'conflict', 'total_min', 'Needs at least ' + Number(mn) + ' players. ' + It + ' holds ' + cap + '.');
                else if (mx === null || mx === undefined || Number(mx) > cap) add(key, 'adjust', 'total_max', 'Cap this map at ' + cap + ' players.');
                else add(key, 'fits', 'total_max', 'Fits the ' + cap + ' player limit.');
            } else if (def.level === 'soft') {
                var heavy = Number(game.running_heavy || 0) === 1;
                var hard = game.intensity !== null && game.intensity !== undefined && Number(game.intensity) >= 4;
                if (heavy || hard) {
                    var why = key === 'hard_surface' ? It + ' has a hard surface.' : It + ' is shared with the public.';
                    add(key, 'warn', heavy ? 'running_heavy' : 'intensity', 'This game has heavy running or high intensity. ' + why);
                }
            } else {
                var msg = def.label;
                if (r.value_text) msg += ': ' + r.value_text;
                else if (r.value_int !== null && r.value_int !== undefined) msg += ': ' + Number(r.value_int);
                add(key, 'info', '', msg);
            }
        });
        var fw = game.field_w_ft, fh = game.field_h_ft, box = site.playable_box;
        if (fw !== null && fw !== undefined && fh !== null && fh !== undefined && Array.isArray(box)) {
            var bw = Number(box[0]), bh = Number(box[1]);
            fw = Number(fw); fh = Number(fh);
            if (!((fw <= bw && fh <= bh) || (fw <= bh && fh <= bw))) add('drawing', 'warn', 'field_w_ft', 'This game wants a field of ' + fw + ' x ' + fh + ' ft. ' + It + ' has about ' + bw + ' x ' + bh + ' ft playable.');
        }
        if (game.battle_category === 'water_feature' && !site.has_water) add('drawing', 'warn', 'battle_category', 'This game is a water-feature battle and ' + it + ' has no water drawn.');
        return out;
    }

    /** "<value_int>|<value_text>" */
    function ruleSignature(rule) {
        var i = rule.value_int === null || rule.value_int === undefined ? '' : String(Math.trunc(Number(rule.value_int)));
        return i + '|' + (rule.value_text || '');
    }

    function validAcks(acks, rules) {
        var sig = {};
        rules.forEach(function (r) { sig[r.rule] = ruleSignature(r); });
        return acks.filter(function (a) { return has(sig, a.rule) && sig[a.rule] === a.sig; });
    }

    function unackedConflicts(conflicts, acks) {
        var ok = {};
        acks.forEach(function (a) { ok[a.rule] = true; });
        return conflicts.filter(function (c) { return c.level === 'conflict' && !ok[c.rule]; });
    }

    /** Byte sets of a (clean or well-formed) document: {w, h, playable, nogo}. */
    function cellRoles(doc) {
        if (doc.kind === 'layout') return layoutRoles(doc, LAYOUT_CTX.base);
        var w = doc.grid.w, h = doc.grid.h, nogo = makeSet(w, h);
        (doc.nogo || []).forEach(function (z) { nogo = setUnion(nogo, runsToSet(z.runs || [], w, h)); });
        return { w: w, h: h, playable: runsToSet(doc.playable || [], w, h), nogo: nogo };
    }

    /**
     * "code path" strings for the errors an edit added. Counts per code, not paths: deleting an early item
     * shifts the indices of later ones, and a second error of a kind already present must still count (review m6).
     */
    function newProblems(beforeDoc, afterDoc) {
        var before = {}, seen = {};
        var check = function (d) {
            return d && d.kind === 'layout' ? validateLayout(d, LAYOUT_CTX.base, LAYOUT_CTX.refs) : validateField(d);
        };
        check(beforeDoc).errors.forEach(function (e) { before[e.code] = (before[e.code] || 0) + 1; });
        return check(afterDoc).errors.filter(function (e) {
            seen[e.code] = (seen[e.code] || 0) + 1;
            return seen[e.code] > (before[e.code] || 0);
        }).map(function (e) { return (e.code + ' ' + e.path).trim(); });
    }

    // ------------------------------------------------------------------ editing (pure: returns new documents)

    function allIds(doc) {
        var out = {};
        (doc.nogo || []).forEach(function (z) { out[z.id] = true; });
        doc.layers.forEach(function (l) { l.elements.forEach(function (e) { out[e.id] = true; }); });
        (doc.labels || []).forEach(function (l) { out[l.id] = true; });
        (doc.annotations || []).forEach(function (a) { out[a.id] = true; });
        return out;
    }
    function nextId(doc, prefix) {
        var used = allIds(doc);
        for (var n = 1; ; n++) if (!used[prefix + n]) return prefix + n;
    }

    function layerOf(doc, name) {
        for (var i = 0; i < doc.layers.length; i++) if (doc.layers[i].id === name) return doc.layers[i];
        var l = { id: name, elements: [] };
        doc.layers.push(l);
        return l;
    }
    function findElement(doc, id) {
        for (var i = 0; i < doc.layers.length; i++) {
            for (var j = 0; j < doc.layers[i].elements.length; j++) {
                if (doc.layers[i].elements[j].id === id) return { layer: doc.layers[i], index: j, el: doc.layers[i].elements[j] };
            }
        }
        return null;
    }
    function findLabel(doc, id) {
        for (var i = 0; i < doc.labels.length; i++) if (doc.labels[i].id === id) return doc.labels[i];
        return null;
    }
    function findNogo(doc, id) {
        for (var i = 0; i < doc.nogo.length; i++) if (doc.nogo[i].id === id) return doc.nogo[i];
        return null;
    }

    /** Accepts a Uint8Array(w*h) or a list of [x, y] / {x, y}; returns a Uint8Array clipped to the grid. */
    function asSet(cells, w, h) {
        if (cells instanceof Uint8Array) return cells;
        var s = makeSet(w, h);
        (cells || []).forEach(function (c) {
            var x = Array.isArray(c) ? c[0] : c.x, y = Array.isArray(c) ? c[1] : c.y;
            if (x >= 0 && y >= 0 && x < w && y < h) s[y * w + x] = 1;
        });
        return s;
    }

    /** A fresh field. start: 'rect' | 'l' | 'blank' (blank gets a 2 x 2 starter so the document is valid). */
    function newField(wFt, hFt, start) {
        var cft = cat().cell_ft, gmin = lim('grid_min'), gmax = lim('grid_max'), margin = 6;
        var iw = Math.max(1, Math.ceil(wFt / cft)), ih = Math.max(1, Math.ceil(hFt / cft));
        var w = Math.min(gmax, Math.max(gmin, iw + 2 * margin)), h = Math.min(gmax, Math.max(gmin, ih + 2 * margin));
        iw = Math.min(iw, w - 2 * margin > 0 ? w - 2 * margin : w);
        ih = Math.min(ih, h - 2 * margin > 0 ? h - 2 * margin : h);
        var x0 = Math.floor((w - iw) / 2), y0 = Math.floor((h - ih) / 2);
        var set = makeSet(w, h), x, y;
        if (start === 'blank') {
            var cx = Math.floor(w / 2) - 1, cy = Math.floor(h / 2) - 1;
            for (y = cy; y < cy + 2; y++) for (x = cx; x < cx + 2; x++) set[y * w + x] = 1;
        } else {
            for (y = y0; y < y0 + ih; y++) {
                for (x = x0; x < x0 + iw; x++) {
                    if (start === 'l' && x >= x0 + Math.ceil(iw / 2) && y < y0 + Math.floor(ih / 2)) continue;
                    set[y * w + x] = 1;
                }
            }
        }
        return {
            schema: 1, kind: 'field', cell_ft: cft, grid: { w: w, h: h }, north: 0,
            playable: toRuns(set, w, h), nogo: [],
            layers: [{ id: 'terrain', elements: [] }, { id: 'features', elements: [] }], labels: []
        };
    }

    /**
     * Paint or erase cells. target: 'playable' | {nogo: id} | {element: id} (a cells element).
     * Cells under a no-go zone are never made playable; painting a no-go zone removes its cells from playable.
     * A no-go zone or cells element left empty is removed.
     */
    function paintCells(doc, target, cells, mode) {
        var d = clone(doc), w = d.grid.w, h = d.grid.h;
        var set = asSet(cells, w, h);
        var roles = cellRoles(d);
        var add = mode !== 'erase';
        var rest = null;
        if (target === 'playable') {
            var next = add ? setUnion(roles.playable, setSubtract(set, roles.nogo)) : setSubtract(roles.playable, set);
            d.playable = toRuns(next, w, h);
        } else if (target && target.nogo) {
            var z = findNogo(d, target.nogo);
            if (!z) return d;
            var cur = runsToSet(z.runs, w, h);
            cur = add ? setUnion(cur, set) : setSubtract(cur, set);
            if (setCount(cur) === 0) d.nogo = d.nogo.filter(function (q) { return q.id !== z.id; });
            else z.runs = toRuns(cur, w, h);
            if (add) d.playable = toRuns(setSubtract(roles.playable, set), w, h);
        } else if (target && target.element) {
            var f = findElement(d, target.element);
            if (!f || f.el.shape.kind !== 'cells') return d;
            var ec = runsToSet(f.el.shape.runs, w, h);
            ec = add ? setUnion(ec, set) : setSubtract(ec, set);
            if (setCount(ec) === 0) rest = removeElements(d, [target.element]);
            else f.el.shape.runs = toRuns(ec, w, h);
        }
        return rest || d;
    }

    function addElement(doc, layer, el) {
        var d = clone(doc), e = clone(el);
        if (!e.id) e.id = nextId(d, 'e');
        if (e.name === undefined) e.name = '';
        if (e.note === undefined) e.note = '';
        layerOf(d, layer).elements.push(e);
        return { doc: d, id: e.id };
    }
    /**
     * Both teams' starts and respawns at the two ends of the longer side of the open ground, on the centre line. teamIds is two ids,
     * roles is cellRoles(doc). A new document, or null when there are not two teams or under 10 open squares along that side.
     */
    function placeStarts(doc, teamIds, roles) {
        if (!teamIds || teamIds.length !== 2) return null;
        var w = roles.w, h = roles.h, cells = [], x, y, i;
        var x0 = w, x1 = -1, y0 = h, y1 = -1;
        for (y = 0; y < h; y++) for (x = 0; x < w; x++) {
            i = y * w + x;
            if (!roles.playable[i] || roles.nogo[i]) continue;
            cells.push({ x: x, y: y });
            x0 = Math.min(x0, x); x1 = Math.max(x1, x); y0 = Math.min(y0, y); y1 = Math.max(y1, y);
        }
        if (!cells.length) return null;
        var wide = x1 - x0 >= y1 - y0;
        var lo = wide ? x0 : y0, hi = wide ? x1 : y1, mid = wide ? (y0 + y1) / 2 : (x0 + x1) / 2;
        if (hi - lo + 1 < 10) return null;
        var step = Math.max(2, Math.round((hi - lo) * 0.15));
        var used = {};
        (doc.layers || []).forEach(function (l) {
            if (l.id !== 'markers') return;
            l.elements.forEach(function (e) { if (e.shape && e.shape.kind === 'point') used[e.shape.x + ',' + e.shape.y] = true; });
        });
        var targets = [['team_start', 0, lo + 1 + step], ['team_start', 1, hi - 1 - step], ['respawn', 0, lo + 1], ['respawn', 1, hi - 1]];
        var out = doc;
        for (var t = 0; t < targets.length; t++) {
            var tx = wide ? targets[t][2] : mid, ty = wide ? mid : targets[t][2], best = null, bestD = Infinity;
            for (var c = 0; c < cells.length; c++) {
                if (used[cells[c].x + ',' + cells[c].y]) continue;
                var d = (cells[c].x - tx) * (cells[c].x - tx) + (cells[c].y - ty) * (cells[c].y - ty);
                if (d < bestD) { bestD = d; best = cells[c]; }
            }
            if (!best) return null;
            used[best.x + ',' + best.y] = true;
            out = addElement(out, 'markers', { type: targets[t][0], shape: { kind: 'point', x: best.x, y: best.y }, team_id: teamIds[targets[t][1]] }).doc;
        }
        return out;
    }
    function updateElement(doc, id, patch) {
        var d = clone(doc), f = findElement(d, id);
        if (!f) return d;
        Object.keys(patch).forEach(function (k) { if (k !== 'id') f.el[k] = clone(patch[k]); });
        return d;
    }
    function removeElements(doc, ids) {
        var d = clone(doc), gone = {};
        ids.forEach(function (i) { gone[i] = true; });
        d.layers.forEach(function (l) { l.elements = l.elements.filter(function (e) { return !gone[e.id]; }); });
        d.labels = d.labels.filter(function (l) { return !(l.attach && gone[l.attach]); });
        d.labels.forEach(function (l) { if (l.leader && l.leader.to_element && gone[l.leader.to_element]) delete l.leader; });
        return d;
    }

    function addNogo(doc, name, note, cells) {
        var d = clone(doc), w = d.grid.w, h = d.grid.h;
        var id = nextId(d, 'n'), set = asSet(cells, w, h);
        d.playable = toRuns(setSubtract(runsToSet(d.playable, w, h), set), w, h);
        d.nogo.push({ id: id, name: name, note: note || '', runs: toRuns(set, w, h) });
        return { doc: d, id: id };
    }
    function updateNogo(doc, id, patch) {
        var d = clone(doc), z = findNogo(d, id);
        if (z) ['name', 'note'].forEach(function (k) { if (has(patch, k)) z[k] = patch[k]; });
        return d;
    }
    function removeNogo(doc, id) {
        var d = clone(doc);
        d.nogo = d.nogo.filter(function (z) { return z.id !== id; });
        return d;
    }

    function addLabel(doc, label) {
        var d = clone(doc), l = clone(label);
        if (!l.id) l.id = nextId(d, 'l');
        if (!l.size) l.size = 'm';
        if (l.rot === undefined) l.rot = 0;
        d.labels.push(l);
        return { doc: d, id: l.id };
    }
    function updateLabel(doc, id, patch) {
        var d = clone(doc), l = findLabel(d, id);
        if (!l) return d;
        Object.keys(patch).forEach(function (k) {
            if (k === 'id') return;
            if (patch[k] === null || patch[k] === undefined) delete l[k]; else l[k] = clone(patch[k]);
        });
        // A label has `at` or `attach`, never both.
        if (has(patch, 'at') && patch.at) { delete l.attach; delete l.offset; }
        if (has(patch, 'attach') && patch.attach) delete l.at;
        return d;
    }
    function removeLabels(doc, ids) {
        var d = clone(doc), gone = {};
        ids.forEach(function (i) { gone[i] = true; });
        d.labels = d.labels.filter(function (l) { return !gone[l.id]; });
        return d;
    }

    // ---- bounds of things, in corner coordinates (x 0..w, y 0..h) ----

    function shapeBounds(shape) {
        var k = shape.kind, i;
        if (k === 'point') return [shape.x, shape.y, shape.x + 1, shape.y + 1];
        if (k === 'rect') return [shape.x, shape.y, shape.x + shape.w, shape.y + shape.h];
        if (k === 'line' || k === 'polygon') {
            var b = [Infinity, Infinity, -Infinity, -Infinity];
            for (i = 0; i < shape.points.length; i++) {
                b = [Math.min(b[0], shape.points[i][0]), Math.min(b[1], shape.points[i][1]), Math.max(b[2], shape.points[i][0]), Math.max(b[3], shape.points[i][1])];
            }
            return b;
        }
        var c = [Infinity, Infinity, -Infinity, -Infinity];
        (shape.runs || []).forEach(function (r) {
            c = [Math.min(c[0], r[1]), Math.min(c[1], r[0]), Math.max(c[2], r[2] + 1), Math.max(c[3], r[0] + 1)];
        });
        return c;
    }

    function translateShape(shape, dx, dy) {
        var s = clone(shape);
        if (s.kind === 'point' || s.kind === 'rect') { s.x += dx; s.y += dy; }
        else if (s.kind === 'line' || s.kind === 'polygon') s.points = s.points.map(function (p) { return [p[0] + dx, p[1] + dy]; });
        else if (s.kind === 'cells') s.runs = s.runs.map(function (r) { return [r[0] + dy, r[1] + dx, r[2] + dx]; });
        return s;
    }

    function round1(v) { return Math.round(v * 10) / 10; }

    /**
     * Move elements, labels placed by position (`at`) and no-go zones by whole cells. The group's offset is
     * reduced so nothing leaves the grid (labels may sit in the margin); `clamped` is true when it was.
     * A moved no-go zone cuts the playable cells it lands on (the same rule as painting it).
     */
    function moveElements(doc, ids, dx, dy) {
        var d = clone(doc), w = d.grid.w, h = d.grid.h, margin = lim('label_margin');
        var want = {};
        ids.forEach(function (i) { want[i] = true; });
        var loX = -Infinity, hiX = Infinity, loY = -Infinity, hiY = Infinity;
        var narrow = function (b, minX, minY, maxX, maxY) {
            loX = Math.max(loX, minX - b[0]); hiX = Math.min(hiX, maxX - b[2]);
            loY = Math.max(loY, minY - b[1]); hiY = Math.min(hiY, maxY - b[3]);
        };
        d.layers.forEach(function (l) { l.elements.forEach(function (e) { if (want[e.id]) narrow(shapeBounds(e.shape), 0, 0, w, h); }); });
        d.nogo.forEach(function (z) { if (want[z.id]) narrow(shapeBounds({ kind: 'cells', runs: z.runs }), 0, 0, w, h); });
        d.labels.forEach(function (l) {
            if (want[l.id] && l.at) narrow([l.at[0], l.at[1], l.at[0], l.at[1]], -margin, -margin, w + margin, h + margin);
            if (want[l.id] && l.leader && l.leader.to) narrow([l.leader.to[0], l.leader.to[1], l.leader.to[0], l.leader.to[1]], -margin, -margin, w + margin, h + margin);
        });
        var ox = Math.min(Math.max(dx, loX), hiX), oy = Math.min(Math.max(dy, loY), hiY);
        if (!isFinite(ox)) ox = 0;
        if (!isFinite(oy)) oy = 0;
        var clamped = ox !== dx || oy !== dy;
        d.layers.forEach(function (l) { l.elements.forEach(function (e) { if (want[e.id]) e.shape = translateShape(e.shape, ox, oy); }); });
        var cut = null;
        d.nogo.forEach(function (z) {
            if (!want[z.id]) return;
            z.runs = z.runs.map(function (r) { return [r[0] + oy, r[1] + ox, r[2] + ox]; });
            cut = setUnion(cut || makeSet(w, h), runsToSet(z.runs, w, h));
        });
        if (cut) d.playable = toRuns(setSubtract(runsToSet(d.playable, w, h), cut), w, h);
        d.labels.forEach(function (l) {
            if (!want[l.id]) return;
            if (l.at) l.at = [round1(l.at[0] + ox), round1(l.at[1] + oy)];
            if (l.leader && l.leader.to) l.leader.to = [round1(l.leader.to[0] + ox), round1(l.leader.to[1] + oy)];
        });
        return { doc: d, clamped: clamped };
    }

    /** Add (positive) or trim (negative) cells on each side. Returns {doc, dropped: [ids]}. Throws RangeError('grid'). */
    function resizeCanvas(doc, sides) {
        var d = clone(doc), top = sides.top || 0, right = sides.right || 0, bottom = sides.bottom || 0, left = sides.left || 0;
        var w = d.grid.w + left + right, h = d.grid.h + top + bottom;
        if (w < lim('grid_min') || w > lim('grid_max') || h < lim('grid_min') || h > lim('grid_max')) throw new RangeError('grid');
        var dropped = [], margin = lim('label_margin');
        var clipRuns = function (runs) {
            var out = [];
            runs.forEach(function (r) {
                var y = r[0] + top, x0 = Math.max(0, r[1] + left), x1 = Math.min(w - 1, r[2] + left);
                if (y >= 0 && y < h && x0 <= x1) out.push([y, x0, x1]);
            });
            return out;
        };
        d.playable = clipRuns(d.playable);
        d.nogo = d.nogo.filter(function (z) {
            z.runs = clipRuns(z.runs);
            if (!z.runs.length) { dropped.push(z.id); return false; }
            return true;
        });
        var goneEls = [];
        d.layers.forEach(function (l) {
            l.elements = l.elements.filter(function (e) {
                var s = e.shape;
                if (s.kind === 'cells') {
                    s.runs = clipRuns(s.runs);
                    if (!s.runs.length) { dropped.push(e.id); goneEls.push(e.id); return false; }
                    return true;
                }
                var moved = translateShape(s, left, top), b = shapeBounds(moved);
                var pts = moved.kind === 'point' ? [[moved.x, moved.y]] : null;
                var fits = b[0] >= 0 && b[1] >= 0 && b[2] <= w && b[3] <= h;
                if (pts) fits = moved.x >= 0 && moved.y >= 0 && moved.x < w && moved.y < h;
                if (!fits) { dropped.push(e.id); goneEls.push(e.id); return false; }
                e.shape = moved;
                return true;
            });
        });
        d.grid = { w: w, h: h };
        if (!d.playable.length) throw new RangeError('playable');   // review m5: a crop may not leave nothing to play on
        var keep = [];
        d.labels.forEach(function (l) {
            if (l.attach && goneEls.indexOf(l.attach) >= 0) { dropped.push(l.id); return; }
            if (l.at) {
                l.at = [round1(l.at[0] + left), round1(l.at[1] + top)];
                if (l.at[0] < -margin || l.at[0] > w + margin || l.at[1] < -margin || l.at[1] > h + margin) { dropped.push(l.id); return; }
            }
            if (l.leader && l.leader.to) {
                l.leader.to = [round1(l.leader.to[0] + left), round1(l.leader.to[1] + top)];
                if (l.leader.to[0] < -margin || l.leader.to[0] > w + margin || l.leader.to[1] < -margin || l.leader.to[1] > h + margin) { delete l.leader; }
            }
            if (l.leader && l.leader.to_element && goneEls.indexOf(l.leader.to_element) >= 0) delete l.leader;
            keep.push(l);
        });
        d.labels = keep;
        return { doc: d, dropped: dropped };
    }

    /** Deep copy of elements (and the labels attached to them) for paste. */
    function copyElements(doc, ids) {
        var want = {}, els = [], labels = [];
        ids.forEach(function (i) { want[i] = true; });
        doc.layers.forEach(function (l) {
            l.elements.forEach(function (e) { if (want[e.id]) els.push({ layer: l.id, el: clone(e) }); });
        });
        doc.labels.forEach(function (l) { if (l.attach && want[l.attach]) labels.push(clone(l)); });
        return { elements: els, labels: labels };
    }

    /** Paste a clip offset by (dx, dy), with fresh ids; attached labels are re-pointed. Returns {doc, ids}. */
    function pasteElements(doc, clip, dx, dy) {
        var d = clone(doc), map = {}, ids = [];
        // Keep the pasted group on the canvas: the offset is reduced until it fits.
        var minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
        clip.elements.forEach(function (c) {
            var b = shapeBounds(c.el.shape);
            minX = Math.min(minX, b[0]); minY = Math.min(minY, b[1]); maxX = Math.max(maxX, b[2]); maxY = Math.max(maxY, b[3]);
        });
        if (isFinite(minX)) {
            dx = Math.min(Math.max(dx, -minX), d.grid.w - maxX);
            dy = Math.min(Math.max(dy, -minY), d.grid.h - maxY);
        }
        clip.elements.forEach(function (c) {
            var e = clone(c.el);
            var nid = nextId(d, 'e');
            map[e.id] = nid;
            e.id = nid;
            e.shape = translateShape(e.shape, dx, dy);
            layerOf(d, c.layer).elements.push(e);
            ids.push(nid);
        });
        clip.labels.forEach(function (l0) {
            if (!map[l0.attach]) return;
            var l = clone(l0);
            l.id = nextId(d, 'l');
            l.attach = map[l0.attach];
            if (l.leader && l.leader.to_element) {
                if (map[l.leader.to_element]) l.leader.to_element = map[l.leader.to_element];
                else delete l.leader;   // review n3: the target was not copied, so the copy must not point at the original
            }
            d.labels.push(l);
        });
        return { doc: d, ids: ids };
    }

    // ------------------------------------------------------------------ hit testing and selection (cell units)

    function labelBox(l, doc) {
        var base = { s: 0.8, m: 1.2, l: 1.8 }[l.size || 'm'];
        var pos = labelPosition(doc, l);
        var wid = Math.max(1, Array.from(l.text || '').length * base * 0.6), hei = base * 1.1;
        return [pos[0] - wid / 2, pos[1] - hei / 2, pos[0] + wid / 2, pos[1] + hei / 2];
    }

    /** Where a label is drawn: its `at`, or the centre of the element it is attached to plus `offset`. */
    function labelPosition(doc, l) {
        if (l.at) return [l.at[0], l.at[1]];
        var f = l.attach ? findElement(doc, l.attach) : null;
        var off = l.offset || [0, 0];
        if (!f) return [off[0], off[1]];
        var b = shapeBounds(f.el.shape);
        return [(b[0] + b[2]) / 2 + off[0], (b[1] + b[3]) / 2 + off[1]];
    }

    function distToSegment(px, py, a, b) {
        var dx = b[0] - a[0], dy = b[1] - a[1], len2 = dx * dx + dy * dy;
        var t = len2 === 0 ? 0 : Math.max(0, Math.min(1, ((px - a[0]) * dx + (py - a[1]) * dy) / len2));
        var cx = a[0] + t * dx, cy = a[1] + t * dy;
        return Math.sqrt((px - cx) * (px - cx) + (py - cy) * (py - cy));
    }

    function elementHit(e, px, py, w, h, tol) {
        var s = e.shape, cx = Math.floor(px), cy = Math.floor(py), i;
        if (s.kind === 'point') return cx === s.x && cy === s.y;
        if (s.kind === 'rect') return px >= s.x && px <= s.x + s.w && py >= s.y && py <= s.y + s.h;
        if (s.kind === 'cells') return cx >= 0 && cy >= 0 && cx < w && cy < h && runsToSet(s.runs, w, h)[cy * w + cx] === 1;
        if (s.kind === 'line') {
            for (i = 0; i + 1 < s.points.length; i++) if (distToSegment(px, py, s.points[i], s.points[i + 1]) <= tol) return true;
            return false;
        }
        if (s.kind === 'polygon') {
            if (s.fill !== false) return pointInPolygon2(Math.round(px * 2), Math.round(py * 2), s.points.map(function (p) { return [2 * p[0], 2 * p[1]]; }));
            for (i = 0; i < s.points.length; i++) if (distToSegment(px, py, s.points[i], s.points[(i + 1) % s.points.length]) <= tol) return true;
        }
        return false;
    }

    /**
     * The topmost thing at a point (cell units, fractional): labels, then features, no-go zones, terrain.
     * opts.locked = {labels, features, terrain, nogo, playable} booleans skip those layers.
     * Returns {kind: 'label'|'element'|'nogo', id} or null.
     */
    function hitTest(doc, px, py, opts) {
        opts = opts || {};
        var locked = opts.locked || {}, tol = opts.tolerance || 0.45, w = doc.grid.w, h = doc.grid.h, i, j;
        if (!locked.labels) {
            for (i = doc.labels.length - 1; i >= 0; i--) {
                var b = labelBox(doc.labels[i], doc);
                if (px >= b[0] && px <= b[2] && py >= b[1] && py <= b[3]) return { kind: 'label', id: doc.labels[i].id };
            }
        }
        var order = MODE === 'layout' ? ['markers', 'structures', 'zones'] : ['features', 'nogo', 'terrain'];
        for (var o = 0; o < order.length; o++) {
            var name = order[o];
            if (locked[name]) continue;
            if (name === 'nogo') {
                var cx = Math.floor(px), cy = Math.floor(py);
                if (cx < 0 || cy < 0 || cx >= w || cy >= h) continue;
                for (i = doc.nogo.length - 1; i >= 0; i--) {
                    var z = doc.nogo[i];
                    for (j = 0; j < z.runs.length; j++) {
                        if (z.runs[j][0] === cy && cx >= z.runs[j][1] && cx <= z.runs[j][2]) return { kind: 'nogo', id: z.id };
                    }
                }
                continue;
            }
            var layer = doc.layers.filter(function (l) { return l.id === name; })[0];
            if (!layer) continue;
            for (i = layer.elements.length - 1; i >= 0; i--) {
                if (elementHit(layer.elements[i], px, py, w, h, tol)) return { kind: 'element', id: layer.elements[i].id };
            }
        }
        return null;
    }

    /** Ids of everything whose bounds meet the rectangle [x0, y0, x1, y1] (cell units). */
    function idsInRect(doc, rect, opts) {
        opts = opts || {};
        var locked = opts.locked || {}, out = [];
        var meets = function (b) { return b[0] < rect[2] && b[2] > rect[0] && b[1] < rect[3] && b[3] > rect[1]; };
        doc.layers.forEach(function (l) {
            if (locked[l.id]) return;
            l.elements.forEach(function (e) { if (meets(shapeBounds(e.shape))) out.push(e.id); });
        });
        if (!locked.nogo) doc.nogo.forEach(function (z) { if (meets(shapeBounds({ kind: 'cells', runs: z.runs }))) out.push(z.id); });
        if (!locked.labels) doc.labels.forEach(function (l) { if (meets(labelBox(l, doc))) out.push(l.id); });
        return out;
    }

    function playableSqFt(doc) {
        return setCount(runsToSet(doc.playable || [], doc.grid.w, doc.grid.h)) * cat().cell_ft * cat().cell_ft;
    }

    /** "240 x 160 ft" style size text of a grid. */
    function sizeText(doc) { return doc.grid.w * cat().cell_ft + ' × ' + doc.grid.h * cat().cell_ft + ' ft'; }

    // ------------------------------------------------------------------ view maths (the editor's pan and zoom)

    /** Pixels per cell for an svg of the given size showing viewBox vb (preserveAspectRatio meet). */
    function scaleOf(rect, vb) { return Math.min(rect.width / vb[2], rect.height / vb[3]); }

    /** Screen point (client px) to document coordinates in cell units (fractional), for an svg at `rect` showing `vb`. */
    function screenToDoc(rect, vb, clientX, clientY) {
        var s = scaleOf(rect, vb);
        var offX = (rect.width - vb[2] * s) / 2, offY = (rect.height - vb[3] * s) / 2;
        return [vb[0] + (clientX - rect.left - offX) / s, vb[1] + (clientY - rect.top - offY) / s];
    }

    /** What a pointer is over: fractional position, the cell, the nearest grid corner, in cell units. */
    /** Where a cone sits in its square, in cells from the square's top-left: the centre or 0.22 in from a corner. */
    var CONE_AT = { c: [0.5, 0.5], nw: [0.22, 0.22], ne: [0.78, 0.22], sw: [0.22, 0.78], se: [0.78, 0.78] };
    /** The spot a cone would snap to for a pointer at document point (px, py): the nearest of the centre and four corners of its square. */
    function coneSnap(px, py) {
        var cx = Math.floor(px), cy = Math.floor(py), fx = px - cx, fy = py - cy, best = 'c', bd = Infinity;
        Object.keys(CONE_AT).forEach(function (k) {
            var dx = fx - CONE_AT[k][0], dy = fy - CONE_AT[k][1], dd = dx * dx + dy * dy;
            if (dd < bd) { bd = dd; best = k; }
        });
        return { cx: cx, cy: cy, anchor: best, x: cx + CONE_AT[best][0], y: cy + CONE_AT[best][1] };
    }

    function pointerCell(rect, vb, clientX, clientY) {
        var d = screenToDoc(rect, vb, clientX, clientY);
        return { x: d[0], y: d[1], cx: Math.floor(d[0]), cy: Math.floor(d[1]), kx: Math.round(d[0]), ky: Math.round(d[1]) };
    }

    /** Zoom the view by `factor` (> 1 zooms in) keeping the document point under the pointer fixed. */
    function zoomView(rect, vb, factor, clientX, clientY, minScale, maxScale) {
        var s = scaleOf(rect, vb);
        var ns = Math.min(maxScale, Math.max(minScale, s * factor));
        if (ns === s) return vb.slice();
        var anchor = screenToDoc(rect, vb, clientX, clientY);
        var nw = rect.width / ns, nh = rect.height / ns;
        // Keep the anchor at the same screen position inside the (letterboxed) frame.
        var fx = (clientX - rect.left) / rect.width, fy = (clientY - rect.top) / rect.height;
        return [anchor[0] - fx * nw, anchor[1] - fy * nh, nw, nh];
    }

    /** Pan the view by a screen delta in px. */
    function panView(rect, vb, dxPx, dyPx) {
        var s = scaleOf(rect, vb);
        return [vb[0] - dxPx / s, vb[1] - dyPx / s, vb[2], vb[3]];
    }

    /** A viewBox that frames the box [x0, y0, x1, y1] in an svg of this size, with `pad` cells around it. */
    function fitView(rect, box, pad) {
        var w = box[2] - box[0] + 2 * pad, h = box[3] - box[1] + 2 * pad;
        var s = Math.min(rect.width / w, rect.height / h);
        var vw = rect.width / s, vh = rect.height / s;
        return [(box[0] + box[2]) / 2 - vw / 2, (box[1] + box[3]) / 2 - vh / 2, vw, vh];
    }

    /** Cells along a line from (x0, y0) to (x1, y1), inclusive (Bresenham), so a fast stroke leaves no gaps. */
    function cellsOnLine(x0, y0, x1, y1) {
        var out = [], dx = Math.abs(x1 - x0), dy = -Math.abs(y1 - y0), sx = x0 < x1 ? 1 : -1, sy = y0 < y1 ? 1 : -1, err = dx + dy;
        for (;;) {
            out.push([x0, y0]);
            if (x0 === x1 && y0 === y1) break;
            var e2 = 2 * err;
            if (e2 >= dy) { err += dy; x0 += sx; }
            if (e2 <= dx) { err += dx; y0 += sy; }
        }
        return out;
    }

    // ------------------------------------------------------------------ undo history

    /** A bounded undo/redo stack of document JSON strings. */
    function createHistory(limitSteps, limitBytes) {
        var maxSteps = limitSteps || 100, maxBytes = limitBytes || 20e6;
        var steps = [], at = 0, bytes = 0;
        function size(s) { return s.before.length + s.after.length; }
        return {
            push: function (before, after, label) {
                if (before === after) return false;
                steps.length = at; // drop the redo branch
                bytes = steps.reduce(function (n, s) { return n + size(s); }, 0);
                steps.push({ before: before, after: after, label: label || '' });
                bytes += before.length + after.length;
                while (steps.length > maxSteps || (bytes > maxBytes && steps.length > 1)) bytes -= size(steps.shift());
                at = steps.length;
                return true;
            },
            undo: function () { if (at === 0) return null; at--; return steps[at].before; },
            redo: function () { if (at >= steps.length) return null; var s = steps[at]; at++; return s.after; },
            canUndo: function () { return at > 0; },
            canRedo: function () { return at < steps.length; },
            undoLabel: function () { return at > 0 ? steps[at - 1].label : ''; },
            redoLabel: function () { return at < steps.length ? steps[at].label : ''; },
            size: function () { return steps.length; },
            clear: function () { steps = []; at = 0; bytes = 0; }
        };
    }

    // The palette entries shown outside "More" (armed keys, without a team or objective suffix).
    var PALETTE_BASIC = {
        field: ['role:playable', 'role:nogo', 'type:features:tree', 'type:terrain:water', 'type:features:structure', 'type:features:path'],
        layout: ['type:markers:team_start', 'type:markers:respawn', 'type:structures:wall', 'type:structures:cone', 'type:zones:out_of_bounds']
    };

    return {
        configure: configure, catalog: cat,
        PALETTE_BASIC: PALETTE_BASIC, placeStarts: placeStarts,
        // sets
        makeSet: makeSet, runsToSet: runsToSet, toRuns: toRuns, setCount: setCount, setUnion: setUnion,
        setSubtract: setSubtract, setIntersects: setIntersects, components: components,
        // geometry
        rasterizeArea: rasterizeArea, edgeSamples: edgeSamples, isSimplePolygon: isSimplePolygon,
        distanceFt: distanceFt, ringCells: ringCells, shapeBounds: shapeBounds, translateShape: translateShape,
        // validation
        setMode: setMode, setLayoutContext: setLayoutContext, layoutContext: layoutContext, typesOf: typesOf,
        decode: decode, capErrors: capErrors, validateField: validateField, validateLayout: validateLayout, layoutRoles: layoutRoles,
        layoutWarnings: layoutWarnings, clearRefs: clearRefs, remapRefs: remapRefs, transform: transform,
        NON_SPATIAL_OBJECTIVES: NON_SPATIAL_OBJECTIVES, footprintBox: footprintBox, place: place, fitCheck: fitCheck, fitCheckSteps: fitCheckSteps, runFitCheck: runFitCheck, ruleDiff: ruleDiff, placer: placer, containmentProblem: containmentProblem,
        siteConflicts: siteConflicts, ruleSignature: ruleSignature, validAcks: validAcks, unackedConflicts: unackedConflicts,
        mirrorForTeam: mirrorForTeam, snapToElements: snapToElements, cellRoles: cellRoles, stripText: stripText, newProblems: newProblems,
        // editing
        CONE_AT: CONE_AT, coneSnap: coneSnap, newField: newField, paintCells: paintCells, addElement: addElement, updateElement: updateElement,
        removeElements: removeElements, addNogo: addNogo, updateNogo: updateNogo, removeNogo: removeNogo,
        addLabel: addLabel, updateLabel: updateLabel, removeLabels: removeLabels, moveElements: moveElements,
        resizeCanvas: resizeCanvas, nextId: nextId, copyElements: copyElements, pasteElements: pasteElements,
        findElement: findElement, findLabel: findLabel, findNogo: findNogo,
        // queries
        hitTest: hitTest, idsInRect: idsInRect, labelPosition: labelPosition, labelBox: labelBox,
        playableSqFt: playableSqFt, sizeText: sizeText,
        // view maths
        scaleOf: scaleOf, screenToDoc: screenToDoc, pointerCell: pointerCell, zoomView: zoomView, panView: panView, fitView: fitView, cellsOnLine: cellsOnLine,
        // history
        createHistory: createHistory
    };
});
