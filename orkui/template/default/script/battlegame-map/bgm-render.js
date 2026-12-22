/*
 * BgmRender (window.BgmRender): the one renderer of a field document. The viewer, the editor and the
 * exports all call render() and show the result.
 *
 * render() is pure: it returns a vnode tree {tag, attrs, children, text} and never touches the DOM.
 * mount() turns a tree into real SVG nodes with createElementNS, setAttribute for WHITELISTED attribute
 * names only, and textContent for text. No document value is ever concatenated into markup, an attribute
 * name, a style string, a URL or a CSS class: numbers are coerced, class and pattern names come from
 * the catalogue keys (anything else is flattened to [a-z0-9_-]), ids are checked against the id pattern.
 * That keeps a label of "<script>alert(1)</script>" harmless, and lets node --test check the tree.
 *
 * The viewBox is in cell units; strokes use vector-effect="non-scaling-stroke".
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(require('./bgm-core.js'), require('./bgm-icons.js'));
    else root.BgmRender = factory(root.BgmCore, root.BgmIcons);
})(this, function (Core, Icons) {
    'use strict';
    Icons = Icons || { list: [], get: function () { return null; } };

    var SVG_NS = 'http://www.w3.org/2000/svg';
    var TAGS = ['svg', 'g', 'defs', 'pattern', 'path', 'rect', 'line', 'circle', 'polygon', 'polyline', 'text', 'tspan', 'use', 'marker', 'title', 'desc'];
    var ATTRS = ['x', 'y', 'width', 'height', 'd', 'points', 'cx', 'cy', 'r', 'x1', 'y1', 'x2', 'y2', 'transform', 'class', 'id', 'viewBox',
        'preserveAspectRatio', 'fill', 'stroke', 'stroke-width', 'stroke-dasharray', 'opacity', 'patternUnits', 'text-anchor', 'dominant-baseline',
        'font-size', 'marker-end', 'vector-effect', 'role', 'aria-label', 'aria-labelledby', 'tabindex', 'data-id', 'data-kind', 'href', 'aria-describedby',
        'fill-rule', 'paint-order', 'stroke-linecap', 'stroke-linejoin', 'font-family', 'font-weight', 'markerWidth', 'markerHeight', 'refX', 'refY', 'orient', 'markerUnits'];
    var ID_RE = /^[a-z][0-9]{1,5}$/;
    var HREF_RE = /^#bgm-[a-z0-9-]+$/;
    // Every id this renderer defines, and every url(#...) or href that points at one, starts with PFX: 'bgm-' for the editor canvas, and a
    // unique 'bgm-p<N>-' (nextPrefix) for each other map on a page so two maps never resolve to each other's patterns.
    var PFX = 'bgm-', prefixCount = 0;
    function nextPrefix() { prefixCount += 1; return 'bgm-p' + prefixCount + '-'; }
    function validPrefix(p) { return typeof p === 'string' && /^bgm-[a-z0-9-]{0,24}$/.test(p) ? p : 'bgm-'; }

    // ------------------------------------------------------------------ colours for exports (light theme)

    var PRINT = {
        bg: '#ffffff', context: '#efede6', playable: '#f8fbf2', playableStroke: '#2f5d1c', gridMinor: '#d6ddd0', gridMajor: '#a6b59a',
        nogoStroke: '#b3261e', nogoInk: '#b3261e', label: '#1a1a1a', halo: '#ffffff', scale: '#1a1a1a',
        terrain: {
            rough:    { bg: '#e6e3bd', ink: '#6f7a2e' }, water: { bg: '#cfe6f5', ink: '#2a74a8' }, woods: { bg: '#cfe3c0', ink: '#2f6b2a', mid: '#a5cb93' },
            hill:     { bg: '#eadcb4', ink: '#8a6a2c' }, mud: { bg: '#dcc7ad', ink: '#6e4a24' }, sand: { bg: '#f5e9c6', ink: '#a8842a' },
            pavement: { bg: '#e0e0e0', ink: '#9a9a9a' }, parking_lot: { bg: '#8a8d93', ink: '#6f7278', line: '#ffffff' }
        },
        // Widths and dashes are in screen pixels: every line is drawn with vector-effect="non-scaling-stroke", which measures both that way.
        line: {
            wall: { stroke: '#333333', w: 4 }, fence: { stroke: '#4a4a4a', w: 1.6 }, path: { stroke: '#8a6a3a', w: 3, dash: '0.1 6' },
            road: { stroke: '#a9a9a9', w: 7, casing: '#5f5f5f', mid: '#ffffff' }, bench: { stroke: '#6b4a2a', w: 4 }, gate: { stroke: '#1f5fa8', w: 3, dash: '5 3' }, other: { stroke: '#444444', w: 2 }
        },
        area: {
            structure: { fill: '#c9b8a6', stroke: '#4a3a2a' }, road: { fill: '#a9a9a9', stroke: '#5f5f5f' }, hazard: { fill: '#f5d6d0', stroke: '#b3261e' },
            context_area: { fill: '#e2e2e2', stroke: '#888888' }, other: { fill: '#e3dff0', stroke: '#6a5aa0' }
        },
        glyph: { tree: '#2f6b2a', bench: '#6b4a2a', gate: '#1f5fa8', hazard: '#b3261e', other: '#444444', cone: '#f57c00' },
        glyphFill: { tree: '#8fc07d', bench: '#dcc3a3', gate: '#ffffff', hazard: '#f5d6d0', other: '#e3dff0', cone: '#f57c00' },
        ring: '#1f5fa8', dark: '#1a1a1a', light: '#ffffff'
    };

    // ------------------------------------------------------------------ vnode helpers

    function n(tag, attrs, children, text) {
        return { tag: tag, attrs: attrs || {}, children: children || [], text: text === undefined ? null : text };
    }
    function num(v) { v = Number(v); return isFinite(v) ? v : 0; }
    function r3(v) { return Math.round(num(v) * 1000) / 1000; }
    function safeKey(s) { return String(s).toLowerCase().replace(/[^a-z0-9_-]/g, '_').slice(0, 24); }
    function safeId(id) { return ID_RE.test(String(id)) ? String(id) : null; }
    function typeLabel(layer, type) {
        var cat = Core.catalog();
        var t = (cat.layout_types && cat.layout_types[layer] && cat.layout_types[layer][type]) || (cat.field_types && cat.field_types[layer] && cat.field_types[layer][type]);
        return t ? t.label : String(type);
    }

    /** Merged outline of a cell set, as an SVG path in cell units. Loops are chained from the unit edges. */
    function outlinePath(set, w, h) {
        return outlineLoops(set, w, h).map(function (c) {
            var s = 'M' + c[0][0] + ' ' + c[0][1];
            for (var k = 1; k < c.length; k++) s += c[k][1] === c[k - 1][1] ? 'H' + c[k][0] : 'V' + c[k][1];
            return s + 'Z';
        }).join('');
    }

    /** The corner points of each loop round a cell set; the filled side is on the right of the direction of travel. */
    function outlineLoops(set, w, h) {
        var at = function (x, y) { return x >= 0 && y >= 0 && x < w && y < h && set[y * w + x] ? 1 : 0; };
        var out = {}; // "x,y" -> list of [x2, y2] (directed, filled side on the right: clockwise on screen)
        var add = function (x1, y1, x2, y2) { var k = x1 + ',' + y1; (out[k] = out[k] || []).push([x2, y2]); };
        var x, y;
        for (y = 0; y < h; y++) {
            for (x = 0; x < w; x++) {
                if (!set[y * w + x]) continue;
                if (!at(x, y - 1)) add(x, y, x + 1, y);
                if (!at(x + 1, y)) add(x + 1, y, x + 1, y + 1);
                if (!at(x, y + 1)) add(x + 1, y + 1, x, y + 1);
                if (!at(x - 1, y)) add(x, y + 1, x, y);
            }
        }
        var keys = Object.keys(out).sort(function (a, b) {
            var pa = a.split(',').map(Number), pb = b.split(',').map(Number);
            return pa[1] - pb[1] || pa[0] - pb[0];
        });
        var d = [];
        keys.forEach(function (start) {
            while (out[start] && out[start].length) {
                var pts = [], cur = start.split(',').map(Number), prevDir = null, guard = 0;
                var first = cur.slice();
                do {
                    pts.push(cur);
                    var list = out[cur[0] + ',' + cur[1]];
                    if (!list || !list.length) break;
                    var pick = 0;
                    if (list.length > 1 && prevDir) {
                        // Two loops touch at a corner: turn right, so touching blocks stay separate loops.
                        var best = -9;
                        list.forEach(function (e, i) {
                            var dir = [e[0] - cur[0], e[1] - cur[1]];
                            var cross = prevDir[0] * dir[1] - prevDir[1] * dir[0]; // > 0: right turn on a y-down screen
                            if (cross > best) { best = cross; pick = i; }
                        });
                    }
                    var e2 = list.splice(pick, 1)[0];
                    prevDir = [e2[0] - cur[0], e2[1] - cur[1]];
                    cur = [e2[0], e2[1]];
                } while ((cur[0] !== first[0] || cur[1] !== first[1]) && ++guard < 200000);
                // Drop the collinear points, then emit M x y with H / V runs.
                var corners = [];
                for (var i = 0; i < pts.length; i++) {
                    var p0 = pts[(i + pts.length - 1) % pts.length], p1 = pts[i], p2 = pts[(i + 1) % pts.length];
                    if ((p1[0] - p0[0]) * (p2[1] - p1[1]) - (p1[1] - p0[1]) * (p2[0] - p1[0]) !== 0) corners.push(p1);
                }
                if (corners.length < 3) continue;
                // Start at the top-left corner for a stable form.
                var si = 0;
                corners.forEach(function (c, j) {
                    if (c[1] < corners[si][1] || (c[1] === corners[si][1] && c[0] < corners[si][0])) si = j;
                });
                d.push(corners.slice(si).concat(corners.slice(0, si)));
            }
        });
        return d;
    }

    /** Short strokes square to a line: one every `step` cells, reaching `back` cells to its left and `fwd` cells to its right. */
    function ticksAlong(points, closed, step, lens) {
        var pts = closed ? points.concat([points[0]]) : points, d = '', i = 0, at = step / 2;
        for (var k = 0; k + 1 < pts.length; k++) {
            var ax = num(pts[k][0]), ay = num(pts[k][1]), dx = num(pts[k + 1][0]) - ax, dy = num(pts[k + 1][1]) - ay, len = Math.sqrt(dx * dx + dy * dy);
            if (!len) continue;
            var ux = dx / len, uy = dy / len;
            for (; at < len; at += step) {
                var px = ax + ux * at, py = ay + uy * at, l = lens[i++ % lens.length];
                d += 'M' + r3(px + uy * l[0]) + ' ' + r3(py - ux * l[0]) + 'L' + r3(px - uy * l[1]) + ' ' + r3(py + ux * l[1]);
            }
            at -= len;
        }
        return d;
    }

    /** The slope marks of a hill: long and short strokes running in from its edge, as on a survey map. `loops` have their inside on the right. */
    function hachurePath(loops) {
        return loops.map(function (l) { return ticksAlong(l, true, 0.5, [[0, 0.7], [0, 0.35]]); }).join('');
    }
    /** A polygon's points turned so its inside is on the right of travel (as outlineLoops gives them). */
    function insideRight(points) {
        var a = 0;
        points.forEach(function (p, i) { var q = points[(i + 1) % points.length]; a += num(p[0]) * num(q[1]) - num(q[0]) * num(p[1]); });
        return a < 0 ? points.slice().reverse() : points;
    }

    function linePath(points) {
        return points.map(function (p, i) { return (i ? 'L' : 'M') + r3(p[0]) + ' ' + r3(p[1]); }).join('');
    }

    // ------------------------------------------------------------------ defs

    function patternDefs(palette) {
        var print = palette === 'print';
        var defs = [];
        // A mark is stroked in the ink, unless it asks to be filled with it (fillInk) or with the middle tone behind an ink edge (mid).
        var pat = function (id, w, h, bg, ink, body, mid) {
            var kids = [];
            var rectAttrs = { x: 0, y: 0, width: w, height: h, 'class': 'bgm-pat-bg bgm-pb-' + id };
            if (print) rectAttrs.fill = bg;
            kids.push(n('rect', rectAttrs));
            body.forEach(function (b) {
                var a = { 'class': (b.fillInk ? 'bgm-pat-dot' : b.mid ? 'bgm-pat-mid' : 'bgm-pat-ink') + ' bgm-pi-' + id };
                for (var k in b.attrs) a[k] = b.attrs[k];
                if (print) { a.fill = b.fillInk ? ink : b.mid ? mid : 'none'; a.stroke = b.fillInk ? 'none' : ink; if (!b.fillInk) a['stroke-width'] = PAT_STROKE; }
                kids.push(n(b.tag, a));
            });
            defs.push(n('pattern', { id: PFX + 'pat-' + id, patternUnits: 'userSpaceOnUse', width: w, height: h }, kids));
        };
        var T = PRINT.terrain;
        var line = function (d) { return { tag: 'path', attrs: { d: d, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' } }; };
        var dots = function (list) { return list.map(function (c) { return { tag: 'circle', attrs: { cx: c[0], cy: c[1], r: c[2] }, fillInk: true }; }); };
        // Each terrain has its own mark, so two never differ by colour alone: tussocks, waves, tree crowns, slopes, wet dashes, stipple, slabs.
        // The marks sit off the 5 ft grid and out of step with their neighbours, so none of them reads as the grid.
        pat('rough', 2, 2, T.rough.bg, T.rough.ink, [line('M0.32 0.72L0.2 0.4M0.5 0.72V0.28M0.68 0.72L0.8 0.4M1.32 1.72L1.2 1.4M1.5 1.72V1.28M1.68 1.72L1.8 1.4')]);
        pat('water', 2, 2, T.water.bg, T.water.ink, [line('M0.1 0.5Q0.3 0.25 0.5 0.5T0.9 0.5M1.1 1.5Q1.3 1.25 1.5 1.5T1.9 1.5')]);
        pat('woods', 3, 3, T.woods.bg, T.woods.ink, [[0.72, 0.74, 0.56], [2.12, 0.6, 0.44], [1.62, 1.82, 0.62], [0.52, 2.3, 0.4], [2.58, 2.5, 0.36]]
            .map(function (c) { return { tag: 'circle', attrs: { cx: c[0], cy: c[1], r: c[2] }, mid: true }; }).concat(dots([[0.72, 0.74, 0.07], [2.12, 0.6, 0.06], [1.62, 1.82, 0.08], [0.52, 2.3, 0.06], [2.58, 2.5, 0.05]])), T.woods.mid);
        pat('hill', 3, 3, T.hill.bg, T.hill.ink, [line('M0.3 1Q0.75 0.35 1.2 1M0.75 0.95V0.88M0.97 1L0.9 0.86M1.8 2.5Q2.25 1.85 2.7 2.5M2.25 2.45V2.38M2.47 2.5L2.4 2.36')]);
        pat('mud', 2, 2, T.mud.bg, T.mud.ink, [line('M0.15 0.4H0.85M0.32 0.62H0.68M1.15 1.4H1.85M1.32 1.62H1.68')]);
        pat('sand', 2, 2, T.sand.bg, T.sand.ink, dots([[0.2, 0.25, 0.045], [0.75, 0.15, 0.035], [1.3, 0.4, 0.045], [1.8, 0.2, 0.035], [0.5, 0.7, 0.035], [1.05, 0.9, 0.045], [1.65, 0.8, 0.035], [0.15, 1.2, 0.045], [0.7, 1.35, 0.035], [1.35, 1.4, 0.045], [1.85, 1.3, 0.035], [0.4, 1.8, 0.045], [1.05, 1.8, 0.035], [1.6, 1.85, 0.045]]));
        pat('pavement', 2, 2, T.pavement.bg, T.pavement.ink, [line('M0 0.5H2M0 1.5H2M0.5 0.5V1.5M1.5 0V0.5M1.5 1.5V2')]);
        // Asphalt: a fine speckle. The white stall lines are not part of the pattern; stallPath() draws them to fit each lot.
        pat('parking_lot', 1, 1, T.parking_lot.bg, T.parking_lot.ink, dots([[0.2, 0.25, 0.035], [0.7, 0.6, 0.035], [0.4, 0.85, 0.035]]));
        pat('nogo', 0.6, 0.6, '#fbe3e0', '#e08a83', [{ tag: 'path', attrs: { d: 'M-0.1 0.7L0.7 -0.1M-0.1 0.1L0.1 -0.1M0.5 0.7L0.7 0.5' } }]);
        pat('oob', 0.5, 0.5, '#e9e9e9', '#aaaaaa', [{ tag: 'path', attrs: { d: 'M0 0L0.5 0.5M0.5 0L0 0.5' } }]);
        pat('dead', 0.8, 0.8, '#d2d2d2', '#8a8a8a', [{ tag: 'path', attrs: { d: 'M-0.1 0.1L0.1 -0.1M-0.1 0.9L0.9 -0.1M0.7 0.9L0.9 0.7' } }]);
        // Point glyphs, centred on (0, 0), one cell wide. Colours come from --bgm-g-* variables on screen: a rule keyed on the page's theme
        // cannot reach inside the copy a <use> makes, but a variable is inherited by it.
        var gl = function (id, kids) {
            var ink = print ? PRINT.glyph[id] : null, body = print ? PRINT.glyphFill[id] : null;
            defs.push(n('g', { id: PFX + 'g-' + id, 'class': 'bgm-glyph bgm-gl-' + id }, kids.map(function (k) {
                var a = {};
                for (var x in k.attrs) a[x] = k.attrs[x];
                a['vector-effect'] = 'non-scaling-stroke';
                a['stroke-linejoin'] = 'round';
                if (k.solid) a['class'] = 'bgm-gl-solid';
                if (k.bare) a.fill = 'none';
                if (print) { a.fill = k.bare ? 'none' : k.solid ? ink : body; a.stroke = id === 'cone' ? '#333333' : ink; a['stroke-width'] = k.solid ? 0.5 : 1.2; }
                return n(k.tag, a);
            })));
        };
        // A tree from above: a scalloped crown and its trunk.
        gl('tree', [{ tag: 'path', attrs: { d: 'M-0.2 -0.36A0.22 0.22 0 0 1 0.2 -0.36A0.22 0.22 0 0 1 0.42 -0.04A0.22 0.22 0 0 1 0.26 0.33A0.24 0.24 0 0 1 -0.18 0.38A0.22 0.22 0 0 1 -0.43 0.03A0.23 0.23 0 0 1 -0.2 -0.36Z' } }, { tag: 'circle', attrs: { cx: 0, cy: 0, r: 0.08 }, solid: true }]);
        gl('bench', [{ tag: 'rect', attrs: { x: -0.44, y: -0.2, width: 0.88, height: 0.36 } }, { tag: 'path', attrs: { d: 'M-0.44 -0.02H0.44M-0.3 0.16V0.3M0.3 0.16V0.3' }, bare: true }]);
        gl('gate', [{ tag: 'path', attrs: { d: 'M-0.34 -0.12H0.34M-0.34 0.12H0.34M-0.34 0.12L0.34 -0.12' }, bare: true }, { tag: 'rect', attrs: { x: -0.48, y: -0.32, width: 0.15, height: 0.64 }, solid: true }, { tag: 'rect', attrs: { x: 0.33, y: -0.32, width: 0.15, height: 0.64 }, solid: true }]);
        gl('hazard', [{ tag: 'path', attrs: { d: 'M0 -0.46L0.5 0.38H-0.5Z' } }, { tag: 'path', attrs: { d: 'M-0.055 -0.2H0.055L0.035 0.1H-0.035Z' }, solid: true }, { tag: 'circle', attrs: { cx: 0, cy: 0.22, r: 0.055 }, solid: true }]);
        gl('other', [{ tag: 'path', attrs: { d: 'M0 -0.42L0.42 0L0 0.42L-0.42 0Z' } }]);
        gl('cone', CONE_SHAPES);
        // The marker lives in cell units (userSpaceOnUse): a 0.7 cell head.
        defs.push(n('marker', { id: PFX + 'arrow', markerWidth: 1, markerHeight: 1, refX: 0.68, refY: 0.3, orient: 'auto', markerUnits: 'userSpaceOnUse' },
            [n('path', { d: 'M0 0L0.7 0.3L0 0.6Z', 'class': 'bgm-arrow-head', fill: print ? PRINT.label : 'currentColor', stroke: 'none' })]));
        return n('defs', {}, defs);
    }

    // ------------------------------------------------------------------ drawing a field

    // Texture strokes are in cells and scale with the map: at a fixed pixel width they clot into a dark mass on a phone-sized map.
    var PAT_STROKE = 0.055;
    var TERRAIN = ['rough', 'water', 'woods', 'hill', 'mud', 'sand', 'pavement', 'parking_lot'];
    var GLYPHS = ['tree', 'bench', 'gate', 'hazard', 'other'];
    // A cone: a flat base and a body narrowing to the top, about three quarters of a cell tall. Used for the palette glyph and for each placed cone.
    var CONE_SHAPES = Object.freeze([Object.freeze({ tag: 'path', attrs: Object.freeze({ d: 'M0 -0.42L0.24 0.2H-0.24Z' }) }), Object.freeze({ tag: 'rect', attrs: Object.freeze({ x: -0.36, y: 0.2, width: 0.72, height: 0.14 }) })]);
    var CONE_AT = Core.CONE_AT; // where a cone sits in its grid space: the centre, or in from one corner
    /** The palette colour {key, hex} of an element (walls and cones), or null when it has none or the key is unknown. */
    function colorOf(el) {
        var m = (Core.catalog() || {}).map_colors || {}, k = el && typeof el.color === 'string' ? el.color : null;
        return k && Object.prototype.hasOwnProperty.call(m, k) && /^#[0-9a-f]{6}$/i.test(m[k].hex) ? { key: safeKey(k), hex: m[k].hex } : null;
    }
    function luminance(hex) {
        var c = [1, 3, 5].map(function (i) { var v = parseInt(String(hex).slice(i, i + 2), 16) / 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    }
    /** Near-black or white: whichever reads better on this fill. */
    function inkOn(hex) { var l = luminance(hex); return 1.05 / (l + 0.05) >= (l + 0.05) / (luminance(PRINT.dark) + 0.05) ? PRINT.light : PRINT.dark; }
    var LABEL_SIZE = { s: 0.8, m: 1.2, l: 1.8 };

    function bounds(shape) { return Core.shapeBounds(shape); }

    /** Where to draw the label of an element or the end of a leader: the centre of its bounds. */
    function elementCentre(doc, id) {
        var f = Core.findElement(doc, id);
        if (!f) return null;
        var b = bounds(f.el.shape);
        return [(b[0] + b[2]) / 2, (b[1] + b[3]) / 2];
    }

    var STALL_W = 2, STALL_DEPTH = 3, AISLE_W = 4, STALL_GAP = 0.2; // cells: a 10 ft stall, 15 ft deep, off a 20 ft aisle

    /**
     * The rows of stalls that fill a lot's depth, as [from, to) in cells along the depth axis: a row against each long edge, and between
     * them as many back-to-back pairs as fit, each side of a pair opening onto a drive aisle at least AISLE_W wide. Extra depth widens the
     * aisles. A lot under 9 cells deep is one row of stalls and a lane; a deep one with a single wide aisle doubles its far row.
     */
    function stallRows(d0, d1) {
        var S = STALL_DEPTH, A = AISLE_W, D = d1 - d0, rows = [];
        if (D < S) return rows;
        rows.push([d0, d0 + S]);
        if (D < 2 * S + 3) return rows;
        var M = D - 2 * S, k = M >= 14 ? Math.floor((M - A) / (2 * S + A)) : 0;
        if (k === 0 && M > 7 && D - 3 * S >= A) { // one wide aisle: double the far row instead
            rows.push([d1 - 2 * S, d1 - S], [d1 - S, d1]);
            return rows;
        }
        var aisles = k + 1, base = Math.floor((M - 2 * S * k) / aisles), extra = (M - 2 * S * k) - base * aisles, pos = d0 + S;
        for (var i = 0; i <= k; i++) {
            pos += base + (i < extra ? 1 : 0);
            if (i < k) { rows.push([pos, pos + S], [pos + S, pos + 2 * S]); pos += 2 * S; }
        }
        rows.push([d1 - S, d1]);
        return rows;
    }

    /**
     * The white stall lines of a parking lot as one path, repeated to fill the lot: a line every STALL_W cells across the longer side,
     * over each row from stallRows() along the shorter side, cut to the lot's own cells (rectangles, polygons and painted cells all work)
     * and stopping STALL_GAP (one foot) short at both ends so each reads as the side of a space for a car. '' when too small.
     */
    function stallPath(shape, w, h) {
        var set = Core.rasterizeArea(shape, w, h), b = bounds(shape);
        var x0 = b[0], y0 = b[1], x1 = b[2], y1 = b[3];
        var across = (x1 - x0) >= (y1 - y0); // stall lines run across the lot's short side
        var lo = across ? x0 : y0, hi = across ? x1 : y1, d0 = across ? y0 : x0, d1 = across ? y1 : x1;
        var inLot = function (u, v) { var x = across ? u : v, y = across ? v : u; return x >= 0 && y >= 0 && x < w && y < h && set[y * w + x] === 1; };
        var d = '';
        stallRows(d0, d1).forEach(function (row) {
            for (var u = lo + STALL_W; u < hi; u += STALL_W) {
                var runStart = null;
                for (var v = row[0]; v <= row[1]; v++) {
                    var onLine = v < row[1] && (inLot(u - 1, v) || inLot(u, v));
                    if (onLine && runStart === null) runStart = v;
                    if (!onLine && runStart !== null) {
                        var a = r3(runStart + STALL_GAP), z = r3(v - STALL_GAP);
                        d += across ? 'M' + u + ' ' + a + 'V' + z : 'M' + a + ' ' + u + 'H' + z;
                        runStart = null;
                    }
                }
            }
        });
        return d;
    }

    /**
     * Where the name of an area goes: {x, y, w, h}, the middle of the open run of cells through its centre of mass and that run's reach
     * each way. An L or a ring is labelled on its own cells, not in the gap; null when the set is empty.
     */
    function labelSpot(set, w, h) {
        var sx = 0, sy = 0, c = 0, i, x, y, best = -1, bd = Infinity;
        for (i = 0; i < set.length; i++) if (set[i] === 1) { sx += i % w + 0.5; sy += Math.floor(i / w) + 0.5; c++; }
        if (!c) return null;
        sx /= c; sy /= c;
        for (i = 0; i < set.length; i++) {
            if (set[i] !== 1) continue;
            var dx = i % w + 0.5 - sx, dy = Math.floor(i / w) + 0.5 - sy, dd = dx * dx + dy * dy;
            if (dd < bd - 1e-9) { bd = dd; best = i; }
        }
        var on = function (a, b) { return a >= 0 && b >= 0 && a < w && b < h && set[b * w + a] === 1; };
        x = best % w; y = Math.floor(best / w);
        var t = y, b = y;
        while (on(x, t - 1)) t--;
        while (on(x, b + 1)) b++;
        y = Math.floor((t + b) / 2);
        var l = x, r = x;
        while (on(l - 1, y)) l--;
        while (on(r + 1, y)) r++;
        return { x: (l + r + 1) / 2, y: (t + b + 1) / 2, w: r - l + 1, h: b - t + 1 };
    }

    /** The size and turn that fit a name in its spot: as large as fits up to `max`, on its side when the area is a tall strip too narrow for it. */
    function fitText(text, spot, max) {
        var per = Math.max(1, Array.from(text).length) * 0.6, across = spot.w / per, up = spot.h / per;
        var turn = across < Math.min(0.8, max) && up > across * 1.3;
        return { size: r3(Math.max(0.6, Math.min(max, turn ? up : across))), rot: turn ? -90 : 0 };
    }

    /** A name drawn on an area. */
    function areaText(text, spot, max, cls, ink, print) {
        var f = fitText(text, spot, max), a = { x: r3(spot.x), y: r3(spot.y), 'font-size': f.size, 'text-anchor': 'middle', 'dominant-baseline': 'central', 'class': cls };
        if (f.rot) a.transform = 'rotate(' + f.rot + ' ' + a.x + ' ' + a.y + ')';
        if (print) haloed(a, ink);
        return n('text', a, [], text);
    }
    /** Print and export: the explicit colours of text that sits on the map. */
    function haloed(a, ink) {
        a.fill = ink; a.stroke = PRINT.halo; a['stroke-width'] = r3(a['font-size'] * 0.24); a['paint-order'] = 'stroke'; a['stroke-linejoin'] = 'round'; a['font-weight'] = 600;
        return a;
    }

    /** The names of the terrain areas that asked to show one (el.show_label), drawn above the layer; a type name stands in for no name. */
    function terrainLabelNodes(doc, layer, print) {
        if (layer.id !== 'terrain' && layer.id !== 'features') return [];
        var out = [], w = doc.grid.w, h = doc.grid.h;
        layer.elements.forEach(function (e) {
            // Terrain and hazard labels are opt-in; an Other Space shows its label unless it has been switched off.
            var wanted = layer.id === 'terrain' ? e.show_label === true : (e.type === 'context_area' ? e.show_label !== false : (e.type === 'hazard' && e.show_label === true));
            if (!wanted || !e.shape || e.shape.kind === 'point' || e.shape.kind === 'line') return;
            var text = (e.name && String(e.name)) || typeLabel(layer.id, e.type), b = bounds(e.shape);
            var spot = labelSpot(Core.rasterizeArea(e.shape, w, h), w, h) || { x: (b[0] + b[2]) / 2, y: (b[1] + b[3]) / 2, w: b[2] - b[0], h: b[3] - b[1] };
            out.push(areaText(text, spot, 1.2, 'bgm-terrain-label', PRINT.label, print));
        });
        return out;
    }

    /** A placed cone: a group at its spot in the square (centre or a corner), filled with its palette colour (orange by default). */
    function coneNode(el, s, common, explicit) {
        var cc = colorOf(el) || { key: 'orange', hex: PRINT.glyph.cone };
        var at = CONE_AT[el.anchor] || CONE_AT.c;
        var ca = {};
        for (var k in common) ca[k] = common[k];
        ca['class'] = common['class'] + ' bgm-c-' + cc.key;
        ca.transform = 'translate(' + r3(num(s.x) + at[0]) + ' ' + r3(num(s.y) + at[1]) + ')';
        return n('g', ca, coneParts(cc.hex, explicit));
    }
    function coneParts(hex, explicit) {
        return CONE_SHAPES.map(function (sh) {
            var a = { 'class': 'bgm-cone-part', 'vector-effect': 'non-scaling-stroke' };
            for (var k in sh.attrs) a[k] = sh.attrs[k];
            if (explicit) { a.fill = hex; a.stroke = '#333333'; a['stroke-width'] = 1; }
            return n(sh.tag, a);
        });
    }

    var BADGE = 1.16;   // cells across: a badge fills its square and a little over, so a 14 px square still holds a readable icon
    /**
     * An Other Object with an icon, drawn like a map sign: a rounded badge in its colour (dark grey by default) with the Font Awesome path
     * on it in white or near-black, whichever reads better. The group is scaled to icon units.
     */
    function iconNode(el, s, common, tint) {
        var ic = Icons.get(el.icon), hex = tint ? tint.hex : '#444444', side = Math.max(ic.w, ic.h) * 1.5, k = BADGE / side;
        var ga = {};
        for (var key in common) ga[key] = common[key];
        ga.transform = 'translate(' + r3(num(s.x) + 0.5) + ' ' + r3(num(s.y) + 0.5) + ') scale(' + Math.round(k * 1000000) / 1000000 + ') translate(' + r3(-ic.w / 2) + ' ' + r3(-ic.h / 2) + ')';
        return n('g', ga, badgeKids(ic, hex, side));
    }
    function badgeKids(ic, hex, side) {
        var c = side * 0.18, x0 = (ic.w - side) / 2, y0 = (ic.h - side) / 2, run = side - 2 * c, arc = 'a' + r3(c) + ' ' + r3(c) + ' 0 0 1 ';
        var box = { d: 'M' + r3(x0 + c) + ' ' + r3(y0) + 'h' + r3(run) + arc + r3(c) + ' ' + r3(c) + 'v' + r3(run) + arc + r3(-c) + ' ' + r3(c) + 'h' + r3(-run) + arc + r3(-c) + ' ' + r3(-c) + 'v' + r3(-run) + arc + r3(c) + ' ' + r3(-c) + 'z',
            'class': 'bgm-obj-badge', 'vector-effect': 'non-scaling-stroke' };
        var pa = { d: ic.d, 'class': 'bgm-obj-icon' };
        // A sign keeps its own colours in both themes and on paper, so they are written out rather than left to the stylesheet.
        box.fill = hex; box.stroke = inkOn(hex); box['stroke-width'] = 1; pa.fill = inkOn(hex); pa.stroke = 'none';
        return [n('path', box), n('path', pa)];
    }

    /**
     * The strokes of a drawn line: one for a wall, path, bench, gate or plain line; two for a coloured wall (casing and colour) and a fence
     * (rail and posts); three for a road (kerbs, surface and centre line). Dashed lines end square: a round cap would fill the gaps.
     */
    function lineStrokes(type, points, color, print) {
        var d = linePath(points), ls = PRINT.line[type] || PRINT.line.other;
        var stroke = function (cls, path, hex, w, dash) {
            var a = { d: path, fill: 'none', 'vector-effect': 'non-scaling-stroke', 'stroke-linecap': dash && type !== 'path' ? 'butt' : 'round', 'stroke-linejoin': 'round' };
            if (cls) a['class'] = cls;
            if (print) { a.stroke = hex; a['stroke-width'] = w; if (dash) a['stroke-dasharray'] = dash; }
            return n('path', a);
        };
        // The casing keeps a white wall visible on pale ground and a black one on dark.
        if (color) return [stroke('bgm-wall-case bgm-c-' + color.key, d, color.key === 'black' ? '#ffffff' : '#222222', ls.w + 2), stroke('bgm-wall-line', d, color.hex, ls.w)];
        if (type === 'road') return [stroke('bgm-road-case', d, ls.casing, ls.w + 2), stroke('bgm-road-line', d, ls.stroke, ls.w), stroke('bgm-road-mid', d, ls.mid, 1.2, '7 6')];
        if (type === 'fence') return [stroke('bgm-fence-rail', d, ls.stroke, ls.w), stroke('bgm-fence-post', ticksAlong(points, false, 1, [[0.2, 0.2]]), ls.stroke, ls.w)];
        return [stroke('', d, ls.stroke, ls.w, ls.dash)];
    }
    /** A drawn line of a field: its one stroke, or a group of them. Whichever it is carries the identity (id, class, label). */
    function lineNode(type, points, common, color, print) {
        var kids = lineStrokes(type, points, color, print), k;
        if (kids.length === 1) { for (k in common) kids[0].attrs[k] = common[k]; return kids[0]; }
        var a = {};
        for (k in common) a[k] = common[k];
        if (color) a['class'] += ' bgm-c-' + color.key;
        return n('g', a, kids);
    }

    function elementNodes(doc, layerId, el, opts, print) {
        var id = safeId(el.id);
        var s = el.shape, type = safeKey(el.type), w = doc.grid.w, h = doc.grid.h;
        var sel = opts.selection && opts.selection.has && opts.selection.has(el.id);
        var cls = 'bgm-el bgm-t-' + type + (sel ? ' is-selected' : '');
        // Other Spaces and Other Objects take a colour: the class carries it to the CSS (--bgm-c).
        var tint = (type === 'context_area' || type === 'other') && layerId === 'features' ? colorOf(el) : null;
        if (tint) cls += ' bgm-c-' + tint.key;
        var common = { 'class': cls, role: 'img', 'aria-label': (el.name && String(el.name)) || typeLabel(layerId, el.type), 'data-kind': 'element' };
        if (id) common['data-id'] = id;
        var edit = opts.mode === 'edit';
        var P = PRINT;
        if (s.kind === 'point' && type === 'cone') return coneNode(el, s, common, print);
        if (s.kind === 'point' && type === 'other' && layerId === 'features' && Icons.get(el.icon)) return iconNode(el, s, common, tint);
        if (s.kind === 'point') {
            var g = GLYPHS.indexOf(type) >= 0 ? type : 'other';
            var attrs = { 'class': cls, role: 'img', 'aria-label': common['aria-label'], 'data-kind': 'element', transform: 'translate(' + r3(num(s.x) + 0.5) + ' ' + r3(num(s.y) + 0.5) + ')' };
            if (id) attrs['data-id'] = id;
            return n('g', attrs, [n('use', { href: '#' + PFX + 'g-' + g })]);
        }
        if (s.kind === 'line') return lineNode(type, s.points, common, type === 'wall' ? colorOf(el) : null, print);
        // Areas.
        var pattern = TERRAIN.indexOf(type) >= 0 && layerId === 'terrain' ? 'url(#' + PFX + 'pat-' + type + ')' : null;
        var base = { 'vector-effect': 'non-scaling-stroke', 'fill-rule': 'evenodd' };
        var ar = P.area[type] || P.area.other;
        if (layerId === 'terrain') {
            base.fill = pattern || '#dddddd';
            if (print) { base.stroke = (P.terrain[type] || P.terrain.rough).ink; base['stroke-width'] = 1; }
        } else if (print) {
            base.fill = tint ? tint.hex : ar.fill; base.stroke = ar.stroke; base['stroke-width'] = 1.5;
            if (tint && type === 'context_area') base.opacity = 0.55;
        }
        // An unfilled polygon is an outline in its type's ink.
        var hollow = s.kind === 'polygon' && s.fill === false;
        if (hollow) {
            base.fill = 'none';
            common['class'] += ' bgm-hollow';
            if (print) { base.stroke = layerId === 'terrain' ? (P.terrain[type] || P.terrain.rough).ink : tint ? tint.hex : ar.stroke; base['stroke-width'] = 2.5; delete base.opacity; }
        }
        // A parking lot is a group: the asphalt shape plus its stall lines; a hill is one with its slope marks. The group carries the
        // identity (id, class, label).
        var isLot = layerId === 'terrain' && type === 'parking_lot' && !hollow, isHill = layerId === 'terrain' && type === 'hill' && !hollow;
        if (isLot) base['class'] = 'bgm-lot-asphalt';
        else if (isHill) base['class'] = 'bgm-hill-ground';
        else for (var c in common) base[c] = common[c];
        var lotWrap = function (shapeNode, loops) {
            if (!isLot && !isHill) return shapeNode;
            var sp = isLot ? stallPath(s, w, h) : hachurePath(loops), kids = [shapeNode];
            if (sp) {
                var la = { d: sp, fill: 'none', 'class': isLot ? 'bgm-lot-line' : 'bgm-hill-slope' };
                if (isLot) la['vector-effect'] = 'non-scaling-stroke';
                if (print) { la.stroke = isLot ? P.terrain.parking_lot.line : P.terrain.hill.ink; la['stroke-width'] = isLot ? 1.5 : PAT_STROKE; }
                kids.push(n('path', la));
            }
            var ga = {};
            for (var k2 in common) ga[k2] = common[k2];
            return n('g', ga, kids);
        };
        if (edit && s.kind === 'rect') {
            base.x = num(s.x); base.y = num(s.y); base.width = num(s.w); base.height = num(s.h);
            return lotWrap(n('rect', base), [[[s.x, s.y], [s.x + s.w, s.y], [s.x + s.w, s.y + s.h], [s.x, s.y + s.h]]]);
        }
        // A polygon is drawn as it was drawn, on every surface: the published map and the printout match the editor.
        if (s.kind === 'polygon') {
            base.points = s.points.map(function (p) { return num(p[0]) + ',' + num(p[1]); }).join(' ');
            return lotWrap(n('polygon', base), [insideRight(s.points)]);
        }
        var set = Core.rasterizeArea(s, w, h);
        base.d = outlinePath(set, w, h);
        return lotWrap(n('path', base), isHill ? outlineLoops(set, w, h) : []);
    }

    function labelNode(doc, l, opts, print) {
        var pos = Core.labelPosition(doc, l);
        var size = LABEL_SIZE[l.size] || LABEL_SIZE.m;
        var id = safeId(l.id);
        var sel = opts.selection && opts.selection.has && opts.selection.has(l.id);
        var attrs = {
            x: r3(pos[0]), y: r3(pos[1]), 'font-size': size, 'text-anchor': 'middle', 'dominant-baseline': 'central',
            'class': 'bgm-label bgm-ls-' + safeKey(l.size || 'm') + (sel ? ' is-selected' : ''), 'data-kind': 'label'
        };
        if (id) attrs['data-id'] = id;
        var rot = num(l.rot);
        if (rot) attrs.transform = 'rotate(' + rot + ' ' + r3(pos[0]) + ' ' + r3(pos[1]) + ')';
        if (print) haloed(attrs, PRINT.label);
        return n('text', attrs, [], String(l.text));
    }

    /** Where a leader leaves its label: the edge of the label's box (turned by `rot`) on the way to `to`, or null when `to` is inside it. */
    function leaveBox(c, to, box, rot) {
        var a = rot * Math.PI / 180, dx = to[0] - c[0], dy = to[1] - c[1];
        var u = Math.abs(dx * Math.cos(a) + dy * Math.sin(a)), v = Math.abs(dy * Math.cos(a) - dx * Math.sin(a));
        var hw = (box[2] - box[0]) / 2 + 0.15, hh = (box[3] - box[1]) / 2 + 0.1, t = Math.min(u ? hw / u : Infinity, v ? hh / v : Infinity);
        return t < 1 ? [c[0] + dx * t, c[1] + dy * t] : null;
    }

    function leaderNode(doc, l, print) {
        if (!l.leader) return null;
        var from = Core.labelPosition(doc, l), to = l.leader.to ? l.leader.to : (l.leader.to_element ? elementCentre(doc, l.leader.to_element) : null);
        if (!to) return null;
        from = leaveBox(from, to, Core.labelBox(l, doc), num(l.rot));
        if (!from) return null;
        var attrs = { d: 'M' + r3(from[0]) + ' ' + r3(from[1]) + 'L' + r3(to[0]) + ' ' + r3(to[1]), fill: 'none', 'vector-effect': 'non-scaling-stroke', 'class': 'bgm-leader' };
        if (l.leader.arrow) attrs['marker-end'] = 'url(#' + PFX + 'arrow)';
        if (print) { attrs.stroke = PRINT.label; attrs['stroke-width'] = 1.5; }
        return n('path', attrs);
    }

    function gridNodes(w, h, print) {
        var minor = '', major = '', i;
        for (i = 0; i <= w; i++) { if (i % 4 === 0) major += 'M' + i + ' 0V' + h; else minor += 'M' + i + ' 0V' + h; }
        for (i = 0; i <= h; i++) { if (i % 4 === 0) major += 'M0 ' + i + 'H' + w; else minor += 'M0 ' + i + 'H' + w; }
        var a = { fill: 'none', 'vector-effect': 'non-scaling-stroke' };
        var minorAttrs = { d: minor, 'class': 'bgm-grid bgm-grid-minor' }, majorAttrs = { d: major, 'class': 'bgm-grid bgm-grid-major' };
        for (var k in a) { minorAttrs[k] = a[k]; majorAttrs[k] = a[k]; }
        if (print) { minorAttrs.stroke = PRINT.gridMinor; minorAttrs['stroke-width'] = 0.5; majorAttrs.stroke = PRINT.gridMajor; majorAttrs['stroke-width'] = 0.8; }
        return n('g', { 'class': 'bgm-gridgroup' }, [n('path', minorAttrs), n('path', majorAttrs)]);
    }

    /** 50 ft in black and white bars (0 to 10, 10 to 20, 20 to 50 ft), `y` its middle line. */
    function scaleBar(x0, y, print) {
        var bar = function (from, to, on) {
            var a = { x: r3(x0 + from), y: r3(y - 0.2), width: to - from, height: 0.4, 'class': on ? 'bgm-scale-on' : 'bgm-scale-off', 'vector-effect': 'non-scaling-stroke' };
            if (print) { a.fill = on ? PRINT.scale : PRINT.bg; a.stroke = PRINT.scale; a['stroke-width'] = 1; }
            return n('rect', a);
        };
        var txt = function (x, t) { var a = { x: r3(x0 + x), y: r3(y + 1.3), 'font-size': 0.9, 'text-anchor': 'middle', 'class': 'bgm-scale-text' }; if (print) a.fill = PRINT.scale; return n('text', a, [], t); };
        return n('g', { 'class': 'bgm-scalebar', role: 'img', 'aria-label': 'Scale bar: 20 feet and 50 feet' }, [bar(0, 2, true), bar(2, 4, false), bar(4, 10, true), txt(0, '0'), txt(4, '20'), txt(10, '50 ft')]);
    }

    /** A compass centred on (x, y), 2.4 cells each way at most: the needle turns with the map's north and the N stays upright at its tip. */
    function northArrow(x, y, north, print) {
        var a = num(north) * Math.PI / 180;
        var ring = { cx: 0, cy: 0, r: 1.3, 'class': 'bgm-north-ring', 'vector-effect': 'non-scaling-stroke' };
        var half = function (d, on) {
            var p = { d: d, 'class': on ? 'bgm-north-arrow' : 'bgm-north-half', 'vector-effect': 'non-scaling-stroke', 'stroke-linejoin': 'round' };
            if (print) { p.fill = on ? PRINT.scale : PRINT.bg; p.stroke = PRINT.scale; p['stroke-width'] = 1; }
            return n('path', p);
        };
        var letter = { x: r3(1.85 * Math.sin(a)), y: r3(-1.85 * Math.cos(a)), 'font-size': 1, 'text-anchor': 'middle', 'dominant-baseline': 'central', 'class': 'bgm-north-text' };
        if (print) { ring.fill = PRINT.bg; ring.stroke = PRINT.scale; ring['stroke-width'] = 1; letter.fill = PRINT.scale; letter['font-weight'] = 700; }
        return n('g', { 'class': 'bgm-north', role: 'img', 'aria-label': 'North arrow', transform: 'translate(' + r3(x) + ' ' + r3(y) + ')' }, [n('circle', ring),
            n('g', { transform: 'rotate(' + num(north) + ')' }, [half('M0 -1.15L0.5 0.8L0 0.45Z', false), half('M0 -1.15L-0.5 0.8L0 0.45Z', true)]), n('text', letter, [], 'N')]);
    }

    /** The scale bar and compass. The whole canvas: under and beside the grid. Cropped: on the strip contentBounds() keeps clear below the map. */
    function furniture(vb, crop, w, h, north, print) {
        return crop ? [scaleBar(vb[0] + 1, vb[1] + vb[3] - 2.4, print), northArrow(vb[0] + vb[2] - 2.6, vb[1] + vb[3] - 2.5, north, print)]
            : [scaleBar(0.5, h + 1.4, print), northArrow(w + 2.9, 2.2, north, print)];
    }

    /** The playable outline once more, over the ground: a hill or a pond across the boundary must not hide where the field ends. */
    function playableEdge(d, print) {
        var a = { d: d, fill: 'none', 'class': 'bgm-playedge', 'vector-effect': 'non-scaling-stroke' };
        if (print) { a.stroke = PRINT.playableStroke; a['stroke-width'] = 2; }
        return n('path', a);
    }

    function nogoNodes(doc, z, opts, print) {
        var id = safeId(z.id), w = doc.grid.w, h = doc.grid.h;
        var set = Core.runsToSet(z.runs, w, h);
        var sel = opts.selection && opts.selection.has && opts.selection.has(z.id);
        var d = outlinePath(set, w, h);
        var spot = labelSpot(set, w, h) || { x: 0, y: 0, w: 1, h: 1 };
        var attrs = { 'class': 'bgm-nogo-zone' + (sel ? ' is-selected' : ''), role: 'img', 'data-kind': 'nogo' };
        if (id) { attrs['data-id'] = id; attrs['aria-labelledby'] = PFX + 'nogo-name-' + id; }
        var area = { d: d, 'class': 'bgm-nogo-area', fill: 'url(#' + PFX + 'pat-nogo)', 'fill-rule': 'evenodd', 'vector-effect': 'non-scaling-stroke' };
        if (print) { area.stroke = PRINT.nogoStroke; area['stroke-width'] = 2; }
        var text = areaText(String(z.name), spot, 0.95, 'bgm-nogo-name', PRINT.nogoInk, print);
        if (print) text.attrs['font-weight'] = 700;
        if (id) text.attrs.id = PFX + 'nogo-name-' + id;
        return n('g', attrs, [n('path', area), text]);
    }

    /** The editor's overlays: selection frames, handles, and the ghost of a gesture in progress. */
    function uiNodes(doc, opts) {
        var ui = opts.ui || {}, out = [];
        var w = doc.grid.w, h = doc.grid.h;
        if (opts.selection && opts.selection.size && opts.mode === 'edit') {
            opts.selection.forEach(function (id) {
                var b = null, f = Core.findElement(doc, id);
                if (f) b = bounds(f.el.shape);
                else if (Core.findNogo(doc, id)) b = bounds({ kind: 'cells', runs: Core.findNogo(doc, id).runs });
                else if (Core.findLabel(doc, id)) b = Core.labelBox(Core.findLabel(doc, id), doc);
                if (!b) return;
                out.push(n('rect', { x: r3(b[0]), y: r3(b[1]), width: r3(b[2] - b[0]), height: r3(b[3] - b[1]), fill: 'none', 'class': 'bgm-selframe', 'vector-effect': 'non-scaling-stroke' }));
                if (f && (f.el.shape.kind === 'line' || f.el.shape.kind === 'polygon') && opts.selection.size === 1) {
                    f.el.shape.points.forEach(function (p) {
                        out.push(n('circle', { cx: p[0], cy: p[1], r: 0.28, 'class': 'bgm-handle', 'data-kind': 'handle', 'vector-effect': 'non-scaling-stroke' }));
                    });
                }
                if (f && f.el.shape.kind === 'rect' && opts.selection.size === 1) {
                    var rs = f.el.shape;
                    [[rs.x, rs.y], [rs.x + rs.w, rs.y], [rs.x + rs.w, rs.y + rs.h], [rs.x, rs.y + rs.h]].forEach(function (p) {
                        out.push(n('circle', { cx: p[0], cy: p[1], r: 0.28, 'class': 'bgm-handle', 'data-kind': 'handle', 'vector-effect': 'non-scaling-stroke' }));
                    });
                }
            });
        }
        (ui.ghost || []).forEach(function (g) {
            if (g.type === 'cells') {
                var set = Core.makeSet(w, h);
                g.cells.forEach(function (c) { if (c[0] >= 0 && c[1] >= 0 && c[0] < w && c[1] < h) set[c[1] * w + c[0]] = 1; });
                out.push(n('path', { d: outlinePath(set, w, h), 'class': 'bgm-ghost bgm-ghost-' + (g.erase ? 'erase' : 'add') + (g.blocked ? ' is-blocked' : ''), 'fill-rule': 'evenodd', 'vector-effect': 'non-scaling-stroke' }));
            } else if (g.type === 'snapdot') {
                // A cone's landing spot: the five places it can sit in this square, faint, and the one it will take, bold.
                Object.keys(CONE_AT).forEach(function (k) {
                    var on = k === g.anchor;
                    out.push(n('circle', { cx: r3(num(g.cx) + CONE_AT[k][0]), cy: r3(num(g.cy) + CONE_AT[k][1]), r: on ? 0.17 : 0.07, 'class': on ? 'bgm-snapdot is-on' : 'bgm-snapdot', 'vector-effect': 'non-scaling-stroke' }));
                });
            } else if (g.type === 'rect') {
                out.push(n('rect', { x: num(g.x), y: num(g.y), width: num(g.w), height: num(g.h), 'class': 'bgm-ghost bgm-ghost-' + (g.erase ? 'erase' : 'add'), 'vector-effect': 'non-scaling-stroke' }));
            } else if (g.type === 'polyline') {
                out.push(n('path', { d: linePath(g.points) + (g.closed ? 'Z' : ''), fill: 'none', 'class': 'bgm-ghost bgm-ghost-line', 'vector-effect': 'non-scaling-stroke' }));
                (g.points || []).forEach(function (p) { out.push(n('circle', { cx: num(p[0]), cy: num(p[1]), r: 0.22, 'class': 'bgm-handle bgm-handle-draft', 'vector-effect': 'non-scaling-stroke' })); });
            } else if (g.type === 'ring') {
                out.push(n('circle', { cx: num(g.cx), cy: num(g.cy), r: num(g.r), fill: 'none', 'class': 'bgm-ring', 'vector-effect': 'non-scaling-stroke' }));
                if (g.text) out.push(n('text', { x: num(g.cx), y: num(g.cy) - num(g.r) - 0.3, 'font-size': 0.9, 'text-anchor': 'middle', 'class': 'bgm-ring-text' }, [], String(g.text)));
            } else if (g.type === 'measure') {
                out.push(n('path', { d: 'M' + num(g.a[0]) + ' ' + num(g.a[1]) + 'L' + num(g.b[0]) + ' ' + num(g.b[1]), fill: 'none', 'class': 'bgm-measure', 'vector-effect': 'non-scaling-stroke' }));
                out.push(n('text', { x: (num(g.a[0]) + num(g.b[0])) / 2, y: (num(g.a[1]) + num(g.b[1])) / 2 - 0.4, 'font-size': 1, 'text-anchor': 'middle', 'class': 'bgm-measure-text' }, [], String(g.text || '')));
            } else if (g.type === 'marquee') {
                out.push(n('rect', { x: Math.min(num(g.x0), num(g.x1)), y: Math.min(num(g.y0), num(g.y1)), width: Math.abs(num(g.x1) - num(g.x0)), height: Math.abs(num(g.y1) - num(g.y0)), 'class': 'bgm-marquee', 'vector-effect': 'non-scaling-stroke' }));
            } else if (g.type === 'cursor') {
                out.push(n('rect', { x: num(g.x), y: num(g.y), width: num(g.w || 1), height: num(g.h || 1), fill: 'none', 'class': 'bgm-cursor', 'vector-effect': 'non-scaling-stroke' }));
            }
        });
        return out;
    }

    /** The viewBox rectangle [x, y, w, h] in cell units: the whole canvas plus the label margin, or just the content. */
    function viewBoxFor(doc, opts) {
        opts = opts || {};
        var m = Core.catalog().limits.label_margin || 10;
        if (opts.crop) {
            var b = contentBounds(doc, 2, opts.extraBounds, true);
            return [b[0], b[1], b[2] - b[0], b[3] - b[1]];
        }
        return [-m, -m, doc.grid.w + 2 * m, doc.grid.h + 2 * m];
    }

    /**
     * Bounds [minX, minY, maxX, maxY] of everything drawn (playable, no-go, elements, labels, and any `extra` boxes) plus `pad` cells, with
     * room for the scale bar and compass: on a strip of their own below a cropped map, or where they sit round the whole canvas.
     */
    function contentBounds(doc, pad, extra, crop) {
        var b = [Infinity, Infinity, -Infinity, -Infinity];
        var take = function (q) { b = [Math.min(b[0], q[0]), Math.min(b[1], q[1]), Math.max(b[2], q[2]), Math.max(b[3], q[3])]; };
        if (doc.playable.length) take(bounds({ kind: 'cells', runs: doc.playable }));
        doc.nogo.forEach(function (z) { take(bounds({ kind: 'cells', runs: z.runs })); });
        doc.layers.forEach(function (l) { l.elements.forEach(function (e) { take(bounds(e.shape)); }); });
        doc.labels.forEach(function (l) { take(Core.labelBox(l, doc)); });
        (extra || []).forEach(function (q) { take(q); });
        if (!isFinite(b[0])) b = [0, 0, doc.grid.w, doc.grid.h];
        pad = pad || 0;
        var w = doc.grid.w, h = doc.grid.h, x0 = Math.max(-10, b[0] - pad), y0 = Math.max(-10, b[1] - pad), x1 = Math.min(w + 10, b[2] + pad), y1 = Math.min(h + 10, b[3] + pad);
        if (crop) return [x0, y0, Math.max(x1, x0 + 18), y1 + 5];
        return [Math.min(x0, -0.5), Math.min(y0, -0.6), Math.max(x1, w + 5.5, 12), Math.max(y1, h + 3.2)];
    }

    // ------------------------------------------------------------------ drawing a layout (phase 6)

    var HEX_RE = /^#[0-9a-fA-F]{3,8}$/;
    var ZONE_FILL = { safe_zone: '#9fd8a2', dead_zone: 'url(#bgm-pat-dead)', game_zone: '#a9c8ee', out_of_bounds: 'url(#bgm-pat-oob)', rough: 'url(#bgm-pat-rough)', water: 'url(#bgm-pat-water)', woods: 'url(#bgm-pat-woods)', hill: 'url(#bgm-pat-hill)' };
    /** The fill of a zone type: a pattern reference takes the current id prefix. The legend keeps the plain 'bgm-' form (see prefixed()). */
    function zoneFill(type) { var z = ZONE_FILL[type]; return z ? (z.indexOf('url(#bgm-') === 0 ? 'url(#' + PFX + z.slice(9) : z) : '#dddddd'; }
    /** Re-point a legend fill written with the default prefix at another prefix. */
    function prefixed(fill, prefix) { return typeof fill === 'string' && fill.indexOf('url(#bgm-') === 0 ? 'url(#' + prefix + fill.slice(9) : fill; }
    var STRUCT_STROKE = { wall: ['#333333', 4, null], boundary: ['#b3261e', 2.2, '8 5'], gate: ['#1f5fa8', 4, '6 3'], barricade: ['#6b4a2a', 6, '3 2'] };
    var MARK_LETTER = { team_start: 'S', spawn: '+', respawn: 'R', base: 'B', flag: 'F', capture_point: 'C', objective: 'O', item: 'I', reeve: 'V', monster_start: 'M' };
    // Marker outlines round (0, 0), by the team's shape in the catalogue: the shapes the game page's team list uses, sized to look equal.
    var MARK_SHAPE = {
        circle: 'M-0.6 0A0.6 0.6 0 1 1 0.6 0A0.6 0.6 0 1 1 -0.6 0Z', square: 'M-0.54 -0.54H0.54V0.54H-0.54Z', triangle: 'M0 -0.86L0.8 0.5H-0.8Z', diamond: 'M0 -0.78L0.78 0L0 0.78L-0.78 0Z',
        pentagon: 'M0 -0.7L0.67 -0.2L0.42 0.58H-0.42L-0.67 -0.2Z', hexagon: 'M-0.34 -0.6H0.34L0.68 0L0.34 0.6H-0.34L-0.68 0Z',
        star: 'M0 -0.9L0.26 -0.36L0.86 -0.28L0.42 0.14L0.53 0.73L0 0.44L-0.53 0.73L-0.42 0.14L-0.86 -0.28L-0.26 -0.36Z', cross: 'M-0.27 -0.7H0.27V-0.27H0.7V0.27H0.27V0.7H-0.27V0.27H-0.7V-0.27H-0.27Z'
    };
    function markShape(key) { return typeof key === 'string' && Object.prototype.hasOwnProperty.call(MARK_SHAPE, key) ? key : 'circle'; }
    /** A marker: its team's shape in its team's colour, a white edge outside the dark one so it stands off any ground, and its letter in whichever ink reads. */
    function markNodes(cx, cy, shape, fill, stroke, txt) {
        var at = 'translate(' + r3(cx) + ' ' + r3(cy) + ')', d = MARK_SHAPE[markShape(shape)];
        return [n('path', { d: d, transform: at, fill: '#ffffff', stroke: '#ffffff', 'stroke-width': 5, 'stroke-linejoin': 'round', 'vector-effect': 'non-scaling-stroke', 'class': 'bgm-mark-edge' }),
            n('path', { d: d, transform: at, fill: fill, stroke: stroke, 'stroke-width': 1.5, 'stroke-linejoin': 'round', 'vector-effect': 'non-scaling-stroke', 'class': 'bgm-mark-body' }),
            n('text', { x: r3(cx), y: r3(cy + 0.02), 'font-size': txt.length > 2 ? 0.48 : txt.length > 1 ? 0.62 : 0.8, 'text-anchor': 'middle', 'dominant-baseline': 'central', fill: inkOn(fill), 'font-weight': 'bold', stroke: 'none', 'class': 'bgm-mark-text' }, [], txt)];
    }

    /** The colour pair a game team draws in: from the catalogue by key, else a neutral grey. Never from the layout document. */
    function teamColors(opts, teamId) {
        var t = opts.game && opts.game.teams && opts.game.teams[teamId];
        var c = t && Core.catalog().team_colors && Core.catalog().team_colors[t.color];
        // The catalogue's light / dark are the colours for a light / dark page; a map sits on a light sheet, so fill with `light` and outline in ink.
        var light = c && HEX_RE.test(c.light) ? c.light : '#e0e0e0', dark = '#222222';
        return { light: light, dark: dark, name: t ? String(t.name) : '', shape: markShape(c && c.shape) };
    }

    function layoutElementNodes(doc, layerId, el, opts) {
        var id = safeId(el.id), s = el.shape, type = safeKey(el.type), sel = opts.selection && opts.selection.has && opts.selection.has(el.id);
        var label = (el.name && String(el.name)) || typeLabel(layerId, el.type);
        var cls = 'bgm-el bgm-lt-' + type + (sel ? ' is-selected' : '');
        var common = { 'class': cls, role: 'img', 'aria-label': label, 'data-kind': 'element' };
        if (id) common['data-id'] = id;
        var w = doc.grid.w, h = doc.grid.h, k, tc = el.team_id !== undefined && el.team_id !== null ? teamColors(opts, el.team_id) : null;
        if (layerId === 'markers') {
            var cx = s.kind === 'point' ? num(s.x) + 0.5 : num(s.x) + num(s.w) / 2, cy = s.kind === 'point' ? num(s.y) + 0.5 : num(s.y) + num(s.h) / 2;
            var kids = [];
            if (s.kind === 'rect') kids.push(n('rect', { x: num(s.x), y: num(s.y), width: num(s.w), height: num(s.h), fill: tc ? tc.light : '#ffffff', 'fill-rule': 'evenodd', stroke: tc ? tc.dark : '#333333', 'stroke-width': 2, 'vector-effect': 'non-scaling-stroke', opacity: tc ? 0.55 : 0.3 }));
            // The letter is the legend's; a numbered marker adds its number (F1, F2).
            kids = kids.concat(markNodes(cx, cy, tc ? tc.shape : 'circle', tc ? tc.light : '#ffffff', tc ? tc.dark : '#333333', (MARK_LETTER[type] || '?') + (el.seq ? String(num(el.seq)) : '')));
            return n('g', common, kids);
        }
        if (layerId === 'structures' && type === 'cone' && s.kind === 'point') return coneNode(el, s, common, true);
        if (s.kind === 'point') {
            // A gate placed as one square: the field's gate glyph.
            common.transform = 'translate(' + r3(num(s.x) + 0.5) + ' ' + r3(num(s.y) + 0.5) + ')';
            return n('g', common, [n('use', { href: '#' + PFX + 'g-' + (GLYPHS.indexOf(type) >= 0 ? type : 'other') })]);
        }
        if (s.kind === 'line') {
            var st = STRUCT_STROKE[type] || STRUCT_STROKE.wall;
            var la = { d: linePath(s.points), fill: 'none', stroke: st[0], 'stroke-width': st[1], 'vector-effect': 'non-scaling-stroke', 'stroke-linecap': st[2] ? 'butt' : 'round', 'stroke-linejoin': 'round' };
            if (st[2]) la['stroke-dasharray'] = st[2];
            var wc = type === 'wall' ? colorOf(el) : null;
            if (wc) {
                // A coloured wall sits on a thin casing (white shows on pale ground, black on dark); the group carries the identity.
                la.stroke = wc.hex; la['class'] = 'bgm-wall-line';
                var cs = { d: la.d, fill: 'none', stroke: wc.key === 'black' ? '#ffffff' : '#222222', 'stroke-width': st[1] + 2, 'class': 'bgm-wall-case bgm-c-' + wc.key, 'vector-effect': 'non-scaling-stroke', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' };
                var wg = {};
                for (k in common) wg[k] = common[k];
                wg['class'] = common['class'] + ' bgm-c-' + wc.key;
                return n('g', wg, [n('path', cs), n('path', la)]);
            }
            for (k in common) la[k] = common[k];
            return n('path', la);
        }
        var base = { 'vector-effect': 'non-scaling-stroke', 'fill-rule': 'evenodd', 'stroke-width': 1.5 };
        if (layerId === 'structures') { base.fill = 'none'; base.stroke = (STRUCT_STROKE[type] || STRUCT_STROKE.boundary)[0]; if ((STRUCT_STROKE[type] || [])[2]) base['stroke-dasharray'] = STRUCT_STROKE[type][2]; }
        else {
            base.fill = zoneFill(type);
            base.stroke = tc ? tc.dark : '#555555';
            base.opacity = 0.6;
        }
        for (k in common) base[k] = common[k];
        if (s.kind === 'rect') { base.x = num(s.x); base.y = num(s.y); base.width = num(s.w); base.height = num(s.h); return n('rect', base); }
        if (s.kind === 'polygon') { base.points = s.points.map(function (p) { return num(p[0]) + ',' + num(p[1]); }).join(' '); return n('polygon', base); }
        base.d = outlinePath(Core.rasterizeArea(s, w, h), w, h);
        return n('path', base);
    }

    /** The id of the element that describes this map (the legend list), when it is a plain id. */
    function describedBy(opts) { return typeof opts.describedBy === 'string' && /^[A-Za-z][A-Za-z0-9_-]{0,63}$/.test(opts.describedBy) ? opts.describedBy : ''; }

    /** Range rings and measure lines. In the print palette every colour is explicit, so a stand-alone SVG or PNG (no stylesheet) still shows them. */
    function annotationNodes(doc, opts, print) {
        var out = [], cf = Core.catalog().cell_ft;
        var caption = function (a) { return print ? haloed(a, PRINT.label) : a; };
        (doc.annotations || []).forEach(function (a) {
            var id = safeId(a.id), at = { 'data-kind': 'annotation' };
            if (id) at['data-id'] = id;
            if (a.type === 'range_ring') {
                var ra = { cx: num(a.at[0]) + 0.5, cy: num(a.at[1]) + 0.5, r: num(a.radius_ft) / cf, fill: 'none', 'class': 'bgm-ring', 'vector-effect': 'non-scaling-stroke', 'data-kind': 'annotation' };
                if (print) { ra.stroke = PRINT.ring; ra['stroke-width'] = 1.5; ra['stroke-dasharray'] = '6 4'; }
                out.push(n('circle', ra));
                out.push(n('text', caption({ x: num(a.at[0]) + 0.5, y: num(a.at[1]) + 0.5 - num(a.radius_ft) / cf - 0.3, 'font-size': 0.9, 'text-anchor': 'middle', 'class': 'bgm-ring-text' }), [], num(a.radius_ft) + ' ft'));
            } else if (a.type === 'measure') {
                var dx = num(a.to[0]) - num(a.from[0]), dy = num(a.to[1]) - num(a.from[1]);
                var ma = { d: 'M' + num(a.from[0]) + ' ' + num(a.from[1]) + 'L' + num(a.to[0]) + ' ' + num(a.to[1]), fill: 'none', 'class': 'bgm-measure', 'vector-effect': 'non-scaling-stroke', 'data-kind': 'annotation' };
                if (print) { ma.stroke = PRINT.ring; ma['stroke-width'] = 1.5; }
                out.push(n('path', ma));
                out.push(n('text', caption({ x: (num(a.from[0]) + num(a.to[0])) / 2, y: (num(a.from[1]) + num(a.to[1])) / 2 - 0.4, 'font-size': 1, 'text-anchor': 'middle', 'class': 'bgm-measure-text' }), [], Math.round(Math.sqrt(dx * dx + dy * dy) * cf) + ' ft'));
            }
        });
        return out;
    }

    /** The boxes a layout draws itself (elements, labels, range rings and measure lines): a crop must keep these as well as the base's content. */
    function layoutOwnBounds(L) {
        var out = [], cf = Core.catalog().cell_ft;
        L.layers.forEach(function (layer) { layer.elements.forEach(function (e) { out.push(bounds(e.shape)); }); });
        L.labels.forEach(function (l) { out.push(Core.labelBox(l, L)); });
        (L.annotations || []).forEach(function (a) {
            if (a.type === 'range_ring') {
                var r = num(a.radius_ft) / cf, cx = num(a.at[0]) + 0.5, cy = num(a.at[1]) + 0.5;
                out.push([cx - r, cy - r - 1.3, cx + r, cy + r]);
            } else if (a.type === 'measure') {
                out.push([Math.min(num(a.from[0]), num(a.to[0])) - 0.5, Math.min(num(a.from[1]), num(a.to[1])) - 1.5, Math.max(num(a.from[0]), num(a.to[0])) + 0.5, Math.max(num(a.from[1]), num(a.to[1])) + 0.5]);
            }
        });
        return out;
    }

    /**
     * A layout: the pinned base drawn dimmed first (never given ids, so nothing in it can be hit), the base's no-go zones at full
     * strength, then the layout's zones, structures, markers, labels and annotations. input = {layout, base|null, game}.
     */
    function renderLayout(input, opts) {
        var L = input.layout, base = input.base || null;
        var w = L.grid.w, h = L.grid.h;
        var shim = Core.layoutRoles(L, base);
        var field = base || { schema: 1, kind: 'field', grid: L.grid, north: 0, playable: L.playable === null || L.playable === undefined ? [[0, 0, w - 1]].concat([]) : L.playable, nogo: [], layers: [], labels: [] };
        if (!base && (L.playable === null || L.playable === undefined)) {
            var rows = [];
            for (var y = 0; y < h; y++) rows.push([y, 0, w - 1]);
            field = { schema: 1, kind: 'field', grid: L.grid, north: 0, playable: rows, nogo: [], layers: [], labels: [] };
        }
        void shim;
        var o = {
            mode: opts.mode || 'view', layersHidden: opts.layersHidden || new Set(), selection: opts.selection || new Set(), showGrid: opts.showGrid !== false,
            showLabels: opts.showLabels !== false, showRings: opts.showRings !== false, palette: opts.palette === 'print' ? 'print' : 'screen', ui: opts.ui || {},
            crop: !!opts.crop, scaleBar: opts.scaleBar !== false, omitUi: !!opts.omitUi, game: opts.game || input.game || {}
        };
        if (o.crop) o.extraBounds = layoutOwnBounds(L);
        var print = o.palette === 'print';
        var hidden = function (k) { return o.layersHidden && o.layersHidden.has && o.layersHidden.has(k); };
        var vb = viewBoxFor(field, o);
        var kids = [patternDefs(o.palette)];
        var bg = { x: r3(vb[0]), y: r3(vb[1]), width: r3(vb[2]), height: r3(vb[3]), 'class': 'bgm-context' };
        if (print) bg.fill = PRINT.context;
        kids.push(n('rect', bg));
        var pa = { d: outlinePath(Core.runsToSet(field.playable, w, h), w, h), 'class': 'bgm-playable', 'fill-rule': 'evenodd', 'vector-effect': 'non-scaling-stroke' };
        if (print) { pa.fill = PRINT.playable; pa.stroke = PRINT.playableStroke; pa['stroke-width'] = 2; }
        kids.push(n('path', pa));
        if (o.showGrid) kids.push(gridNodes(w, h, print));
        if (base) {
            var dim = [];
            base.layers.forEach(function (layer) {
                dim.push(n('g', { 'class': 'bgm-layer bgm-layer-' + safeKey(layer.id) }, layer.elements.map(function (e) {
                    var node = elementNodes(base, layer.id, e, { mode: 'view', selection: new Set() }, print);
                    delete node.attrs['data-id']; delete node.attrs['data-kind'];
                    return node;
                })));
                var tln = terrainLabelNodes(base, layer, print);
                if (tln.length) dim.push(n('g', { 'class': 'bgm-terrain-labels' }, tln));
            });
            base.labels.forEach(function (l) { var ln = labelNode(base, l, { selection: new Set() }, print); delete ln.attrs['data-id']; delete ln.attrs['data-kind']; dim.push(ln); });
            kids.push(n('g', { 'class': 'bgm-base-dim', opacity: 0.45 }, dim));
            kids.push(playableEdge(pa.d, print));
            kids.push(n('g', { 'class': 'bgm-nogo' }, base.nogo.map(function (z) { var nn = nogoNodes(base, z, { mode: 'view', selection: new Set() }, print); if (nn.attrs) { delete nn.attrs['data-id']; delete nn.attrs['data-kind']; } return nn; })));
        }
        L.layers.forEach(function (layer) {
            if (hidden(layer.id)) return;
            kids.push(n('g', { 'class': 'bgm-layer bgm-layer-' + safeKey(layer.id), 'data-kind': 'layer' }, layer.elements.map(function (e) { return layoutElementNodes(L, layer.id, e, o); })));
        });
        if (o.showLabels && !hidden('labels')) {
            var leaders = [], labels = [];
            L.labels.forEach(function (l) {
                var ln = leaderNode(L, l, print);
                if (ln) leaders.push(ln);
                labels.push(labelNode(L, l, o, print));
            });
            kids.push(n('g', { 'class': 'bgm-leaders' }, leaders));
            kids.push(n('g', { 'class': 'bgm-labels', 'data-kind': 'layer' }, labels));
        }
        if (o.showRings && !hidden('annotations')) kids.push(n('g', { 'class': 'bgm-annotations' }, annotationNodes(L, o, print)));
        if (o.scaleBar) kids = kids.concat(furniture(vb, o.crop, w, h, field.north || 0, print));
        if (!o.omitUi) {
            var ui = uiNodes(L, o);
            if (ui.length) kids.push(n('g', { 'class': 'bgm-ui' }, ui));
        }
        var root = n('svg', {
            viewBox: r3(vb[0]) + ' ' + r3(vb[1]) + ' ' + r3(vb[2]) + ' ' + r3(vb[3]), preserveAspectRatio: 'xMidYMid meet',
            'class': 'bgm-svg bgm-layout bgm-mode-' + o.mode + (print ? ' bgm-print' : ''), role: 'img', 'aria-label': 'Game map, ' + w * 5 + ' by ' + h * 5 + ' feet'
        }, kids);
        if (describedBy(opts)) root.attrs['aria-describedby'] = describedBy(opts);
        return root;
    }

    /**
     * render({field}, opts) -> vnode. opts: {mode: 'view'|'edit'|'export', layersHidden: Set, selection: Set,
     * showGrid, showLabels, showRings, palette: 'screen'|'print', dimBase, crop, ui: {ghost: [...]}}
     */
    function render(input, opts) {
        opts = opts || {};
        var prev = PFX;
        PFX = validPrefix(opts.idPrefix);
        try { return input.layout ? renderLayout(input, opts) : renderField(input, opts); } finally { PFX = prev; }
    }

    function renderField(input, opts) {
        var doc = input.field;
        var w = doc.grid.w, h = doc.grid.h;
        var o = {
            mode: opts.mode || 'view', layersHidden: opts.layersHidden || new Set(), selection: opts.selection || new Set(),
            showGrid: opts.showGrid !== false, showLabels: opts.showLabels !== false, palette: opts.palette === 'print' ? 'print' : 'screen',
            ui: opts.ui || {}, crop: !!opts.crop, scaleBar: opts.scaleBar !== false, omitUi: !!opts.omitUi
        };
        var print = o.palette === 'print';
        var hidden = function (k) { return o.layersHidden && o.layersHidden.has && o.layersHidden.has(k); };
        var vb = viewBoxFor(doc, o);
        var kids = [patternDefs(o.palette)];

        var bgAttrs = { x: r3(vb[0]), y: r3(vb[1]), width: r3(vb[2]), height: r3(vb[3]), 'class': 'bgm-context' };
        if (print) bgAttrs.fill = PRINT.context;
        kids.push(n('rect', bgAttrs));

        if (!hidden('playable')) {
            var pset = Core.runsToSet(doc.playable, w, h);
            var pa = { d: outlinePath(pset, w, h), 'class': 'bgm-playable', 'fill-rule': 'evenodd', 'vector-effect': 'non-scaling-stroke' };
            if (print) { pa.fill = PRINT.playable; pa.stroke = PRINT.playableStroke; pa['stroke-width'] = 2; }
            kids.push(n('path', pa));
        }
        if (o.showGrid) kids.push(gridNodes(w, h, print));

        var edge = hidden('playable') ? null : playableEdge(outlinePath(pset, w, h), print);
        doc.layers.forEach(function (layer) {
            // The outline goes over the ground and under the features: a wall or gate on the boundary stays on top of it.
            if (layer.id === 'features' && edge) { kids.push(edge); edge = null; }
            if (hidden(layer.id)) return;
            var nodes = layer.elements.map(function (e) { return elementNodes(doc, layer.id, e, o, print); });
            kids.push(n('g', { 'class': 'bgm-layer bgm-layer-' + safeKey(layer.id), 'data-kind': 'layer' }, nodes));
            if (o.showLabels) { var tl = terrainLabelNodes(doc, layer, print); if (tl.length) kids.push(n('g', { 'class': 'bgm-terrain-labels' }, tl)); }
        });
        if (edge) kids.push(edge);
        if (!hidden('nogo')) kids.push(n('g', { 'class': 'bgm-nogo', 'data-kind': 'layer' }, doc.nogo.map(function (z) { return nogoNodes(doc, z, o, print); })));
        if (o.showLabels && !hidden('labels')) {
            var leaders = [], labels = [];
            doc.labels.forEach(function (l) {
                var ln = leaderNode(doc, l, print);
                if (ln) leaders.push(ln);
                labels.push(labelNode(doc, l, o, print));
            });
            kids.push(n('g', { 'class': 'bgm-leaders' }, leaders));
            kids.push(n('g', { 'class': 'bgm-labels', 'data-kind': 'layer' }, labels));
        }
        if (o.scaleBar) kids = kids.concat(furniture(vb, o.crop, w, h, doc.north || 0, print));
        if (!o.omitUi) {
            var ui = uiNodes(doc, o);
            if (ui.length) kids.push(n('g', { 'class': 'bgm-ui' }, ui));
        }

        var rootAttrs = {
            viewBox: r3(vb[0]) + ' ' + r3(vb[1]) + ' ' + r3(vb[2]) + ' ' + r3(vb[3]), preserveAspectRatio: 'xMidYMid meet',
            'class': 'bgm-svg bgm-mode-' + o.mode + (print ? ' bgm-print' : ''), role: 'img',
            'aria-label': 'Field map, ' + w * 5 + ' by ' + h * 5 + ' feet'
        };
        if (describedBy(opts)) rootAttrs['aria-describedby'] = describedBy(opts);
        return n('svg', rootAttrs, kids);
    }

    /** Only the editor overlay (selection frames, handles, ghosts) as a <g>, so a pointer move does not redraw the map. */
    function renderUi(input, opts) {
        opts = opts || {};
        var o = { mode: opts.mode || 'edit', selection: opts.selection || new Set(), ui: opts.ui || {} };
        return n('g', { 'class': 'bgm-ui' }, uiNodes(input.field, o));
    }

    // ------------------------------------------------------------------ legend

    function iconLabel(key) {
        var m = (Core.catalog() || {}).map_icons || {}, ic = Icons.get(key);
        return Object.prototype.hasOwnProperty.call(m, key) ? String(m[key]) : (ic ? ic.label : 'Other Object');
    }
    function colorLabel(c) {
        var m = (Core.catalog() || {}).map_colors || {}, k = c && c.key;
        return k && m[k] && m[k].label ? String(m[k].label) : k || '';
    }

    /**
     * What the map shows, built only from what is on it: [{key, label, swatch, note?}]. Rows are one per no-go zone and per named hazard,
     * per icon for Other Objects, per colour and name for Other Spaces, and one per type for everything else.
     */
    function legend(input) {
        var doc = input.field, out = [];
        if (doc.playable.length) out.push({ key: 'playable', label: 'Playable area', swatch: { type: 'playable' } });
        doc.nogo.forEach(function (z) {
            out.push({ key: 'nogo:' + z.id, label: String(z.name), swatch: { type: 'nogo' }, note: z.note ? String(z.note) : '' });
        });
        var seen = {}, iconColors = {};
        // An icon used in more than one colour gets one row per colour, named with the colour so the rows can be told apart in black and white.
        doc.layers.forEach(function (layer) {
            if (layer.id !== 'features') return;
            layer.elements.forEach(function (e) {
                if (e.type !== 'other' || !e.icon) return;
                var c = colorOf(e);
                (iconColors[e.icon] = iconColors[e.icon] || {})[c ? c.key : ''] = true;
            });
        });
        doc.layers.forEach(function (layer) {
            layer.elements.forEach(function (e) {
                var k = layer.id + ':' + e.type, tint = layer.id === 'features' ? colorOf(e) : null;
                if (layer.id === 'features' && e.type === 'hazard') {
                    out.push({ key: 'hazard:' + e.id, label: (e.name && String(e.name)) || typeLabel(layer.id, e.type), note: e.note ? String(e.note) : '', swatch: { type: 'feature', key: 'hazard', shape: e.shape.kind } });
                    return;
                }
                if (layer.id === 'features' && e.type === 'other' && e.shape.kind === 'point' && e.icon && Icons.get(e.icon)) {
                    k = 'icon:' + e.icon + ':' + (tint ? tint.key : '');
                    if (seen[k]) return;
                    seen[k] = true;
                    var many = Object.keys(iconColors[e.icon] || {}).length > 1;
                    out.push({ key: k, label: iconLabel(e.icon) + (many && tint ? ' (' + colorLabel(tint).toLowerCase() + ')' : ''), swatch: { type: 'feature', shape: 'icon', key: String(e.icon), hex: tint ? tint.hex : '#444444' } });
                    return;
                }
                if (layer.id === 'features' && e.type === 'context_area') {
                    k = 'space:' + (tint ? tint.hex : '') + ':' + (e.name || '');
                    if (seen[k]) return;
                    seen[k] = true;
                    out.push({ key: k, label: (e.name && String(e.name)) || typeLabel(layer.id, e.type), swatch: { type: 'feature', key: 'context_area', shape: e.shape.kind, hex: tint ? tint.hex : '' } });
                    return;
                }
                if (layer.id === 'features' && (e.type === 'wall' || e.type === 'cone') && tint) {
                    // A coloured wall or cone is its own row (a red wall and a blue wall mean different things), named by the element or by its colour.
                    k = 'features:' + e.type + ':' + tint.key + ':' + (e.name || '');
                    if (seen[k]) return;
                    seen[k] = true;
                    out.push({ key: k, label: (e.name && String(e.name)) || typeLabel(layer.id, e.type) + ' (' + colorLabel(tint).toLowerCase() + ')', swatch: { type: 'feature', key: safeKey(e.type), shape: e.shape.kind, hex: tint.hex } });
                    return;
                }
                if (seen[k]) return;
                seen[k] = true;
                var sw = { type: layer.id === 'terrain' ? 'terrain' : 'feature', key: safeKey(e.type), shape: e.shape.kind };
                if (layer.id === 'features' && e.type === 'cone') sw.hex = (colorOf(e) || { hex: PRINT.glyph.cone }).hex;
                out.push({ key: 'type:' + e.type, label: typeLabel(layer.id, e.type), swatch: sw });
            });
        });
        return out;
    }

    /**
     * Legend of a layout: one row per marker (by team), zone and structure type in use, with literal colours for the export. Walls and cones
     * are keyed by colour, named by the element's own name when it has one. With input.base, the base field's no-go zones (with their safety
     * notes) come first, then its named hazards, then one row per terrain type it uses.
     */
    function layoutLegend(input) {
        var L = input.layout, opts = { game: input.game || {} }, out = [], seen = {}, base = input.base || null;
        if (base) {
            (base.nogo || []).forEach(function (z) {
                out.push({ key: 'basenogo:' + z.id, label: String(z.name), swatch: { type: 'nogo' }, note: z.note ? String(z.note) : '' });
            });
            base.layers.forEach(function (layer) {
                if (layer.id !== 'features') return;
                layer.elements.forEach(function (e) {
                    if (e.type !== 'hazard') return;
                    out.push({ key: 'basehazard:' + e.id, label: (e.name && String(e.name)) || typeLabel(layer.id, e.type), note: e.note ? String(e.note) : '', swatch: { type: 'feature', key: 'hazard', shape: e.shape.kind } });
                });
            });
            base.layers.forEach(function (layer) {
                if (layer.id !== 'terrain') return;
                layer.elements.forEach(function (e) {
                    var k = 'baseterrain:' + e.type;
                    if (seen[k]) return;
                    seen[k] = true;
                    out.push({ key: k, label: typeLabel(layer.id, e.type), swatch: { type: 'terrain', key: safeKey(e.type), shape: e.shape.kind } });
                });
            });
        }
        L.layers.forEach(function (layer) {
            layer.elements.forEach(function (e) {
                var tc = e.team_id !== undefined && e.team_id !== null ? teamColors(opts, e.team_id) : null;
                var t = safeKey(e.type);
                var wc = layer.id === 'structures' && (t === 'wall' || t === 'cone') ? colorOf(e) : null;
                var key = layer.id + ':' + e.type + ':' + (e.team_id || '') + (wc ? ':' + wc.key + ':' + (e.name || '') : '');
                if (seen[key]) return;
                seen[key] = true;
                var label = typeLabel(layer.id, e.type);
                if (wc) label = (e.name && String(e.name)) || label + ' (' + colorLabel(wc).toLowerCase() + ')';
                if (tc && tc.name) label = tc.name + ': ' + label;
                if (layer.id === 'markers') out.push({ key: key, label: label, swatch: { type: 'color', shape: 'marker', mark: tc ? tc.shape : 'circle', fill: tc ? tc.light : '#ffffff', stroke: tc ? tc.dark : '#333333', text: MARK_LETTER[t] || '?' } });
                else if (layer.id === 'structures' && t === 'cone') out.push({ key: key, label: label, swatch: { type: 'color', shape: 'cone', fill: wc ? wc.hex : PRINT.glyph.cone, stroke: '#333333' } });
                else if (layer.id === 'structures') { var st = STRUCT_STROKE[t] || STRUCT_STROKE.wall; out.push({ key: key, label: label, swatch: { type: 'color', shape: 'line', key: wc ? wc.key : '', stroke: wc ? wc.hex : st[0], width: st[1], dash: st[2] } }); }
                else out.push({ key: key, label: label, swatch: { type: 'color', shape: 'area', fill: ZONE_FILL[t] || '#dddddd', stroke: tc ? tc.dark : '#555555' } });
            });
        });
        return out;
    }

    var SWATCH_W = 2;
    /**
     * The drawing for one legend row, print colours, 2 cells wide with its left edge at sx and its middle at cy. It is made with the map's own
     * pieces, so a swatch cannot drift from what it stands for; ids and url() references take the given prefix.
     */
    function swatchNode(sw, sx, cy, prefix) {
        var P = PRINT, mx = sx + SWATCH_W / 2, hex = HEX_RE.test(sw.hex || '') ? sw.hex : '';
        var box = function (fill, stroke, w, opacity) {
            var a = { x: r3(sx), y: r3(cy - 0.65), width: SWATCH_W, height: 1.3, fill: fill, stroke: stroke, 'stroke-width': w, 'vector-effect': 'non-scaling-stroke' };
            if (opacity) a.opacity = opacity;
            return n('rect', a);
        };
        // A pattern starts at the swatch's own corner, a little reduced, so its mark is always whole inside the box.
        var patterned = function (fill, stroke) {
            var k = 0.7;
            return n('g', { transform: 'translate(' + r3(sx) + ' ' + r3(cy - 0.65) + ') scale(' + k + ')' }, [n('rect', { x: 0, y: 0, width: r3(SWATCH_W / k), height: r3(1.3 / k), fill: fill, stroke: stroke, 'stroke-width': 1, 'vector-effect': 'non-scaling-stroke' })]);
        };
        var scaled = function (k, kids) { return n('g', { transform: 'translate(' + r3(mx) + ' ' + r3(cy) + ') scale(' + k + ')' }, kids); };
        var ends = [[sx, cy], [sx + SWATCH_W, cy]];
        var cone = function (fill) { return scaled(1.4, coneParts(fill, true)); };
        if (sw.shape === 'cone') return cone(sw.fill);
        if (sw.type === 'color') {
            if (sw.shape === 'marker') return n('g', {}, markNodes(mx, cy, sw.mark, sw.fill, sw.stroke, String(sw.text || '')));
            if (sw.shape !== 'line') return String(sw.fill).indexOf('url(') === 0 ? patterned(prefixed(sw.fill, prefix), sw.stroke) : box(sw.fill, sw.stroke, 1);
            var stroke = function (c, w) {
                var a = { d: linePath(ends), fill: 'none', stroke: c, 'stroke-width': w, 'stroke-linecap': sw.dash ? 'butt' : 'round', 'vector-effect': 'non-scaling-stroke' };
                if (sw.dash) a['stroke-dasharray'] = sw.dash;
                return n('path', a);
            };
            return n('g', {}, (sw.key ? [stroke(sw.key === 'black' ? '#ffffff' : '#222222', sw.width + 2)] : []).concat([stroke(sw.stroke, sw.width)]));
        }
        if (sw.type === 'playable') return box(P.playable, P.playableStroke, 2);
        if (sw.type === 'nogo') return box('url(#' + prefix + 'pat-nogo)', P.nogoStroke, 2);
        if (sw.type === 'terrain') return patterned('url(#' + prefix + 'pat-' + sw.key + ')', (P.terrain[sw.key] || P.terrain.rough).ink);
        if (sw.shape === 'icon' && Icons.get(sw.key)) return scaled(1.1, [iconNode({ icon: sw.key }, { x: -0.5, y: -0.5 }, {}, hex ? { hex: hex } : null)]);
        if (sw.key === 'cone' && hex) return cone(hex);
        if (sw.shape === 'point') return scaled(1.4, [n('use', { href: '#' + prefix + 'g-' + (GLYPHS.indexOf(sw.key) >= 0 || sw.key === 'cone' ? sw.key : 'other') })]);
        if (sw.shape === 'line') return n('g', {}, lineStrokes(sw.key, ends, hex ? { key: hex === '#1a1a1a' ? 'black' : 'other', hex: hex } : null, true));
        var ar = P.area[sw.key] || P.area.other;
        return box(hex || ar.fill, ar.stroke, 1, hex ? 0.55 : 0);
    }

    // ------------------------------------------------------------------ text summary (the map is an image to a screen reader)

    var COMPASS = ['north', 'north-east', 'east', 'south-east', 'south', 'south-west', 'west', 'north-west'];
    /** A coarse compass word for a cell on the grid, allowing for the map's north arrow; 'the middle' near the centre. */
    function compassOf(x, y, w, h, north) {
        var dx = x - w / 2, dy = y - h / 2;
        if (Math.abs(dx) < w * 0.15 && Math.abs(dy) < h * 0.15) return 'the middle';
        var ang = Math.atan2(dx, -dy) * 180 / Math.PI - num(north);
        ang = ((ang % 360) + 360) % 360;
        return COMPASS[Math.round(ang / 45) % 8];
    }
    function plural(c, one, many) { return c + ' ' + (c === 1 ? one : many); }

    /**
     * One line of text for a map: playable area, counts of trees, buildings and no-go zones, and (for a layout) where each team starts.
     * input is {field} or {layout, base, game}.
     */
    function summary(input) {
        var cf = Core.catalog().cell_ft, parts = [], field, cells = 0, i;
        var count = function (doc, type) { var c = 0; doc.layers.forEach(function (l) { if (l.id === 'features') l.elements.forEach(function (e) { if (e.type === type) c++; }); }); return c; };
        var site = function (doc) {
            parts.push(plural(count(doc, 'tree'), 'tree', 'trees'));
            parts.push(plural(count(doc, 'structure'), 'building', 'buildings'));
            parts.push(plural(doc.nogo.length, 'no-go zone', 'no-go zones'));
        };
        if (input.layout) {
            var L = input.layout, base = input.base || null, roles = Core.layoutRoles(L, base);
            for (i = 0; i < roles.playable.length; i++) if (roles.playable[i] === 1) cells++;
            var head = 'Playable area ' + Math.round(cells * cf * cf).toLocaleString('en-US') + ' sq ft';
            if (base) { parts = []; site(base); head += '; ' + parts.join(', '); }
            var out = [head], starts = {}, names = [];
            var game = input.game || {};
            L.layers.forEach(function (layer) {
                if (layer.id !== 'markers') return;
                layer.elements.forEach(function (e) {
                    if ((e.type !== 'team_start' && e.type !== 'spawn') || e.team_id === undefined || e.team_id === null) return;
                    if (starts[e.team_id] === undefined) { starts[e.team_id] = [num(e.shape.x), num(e.shape.y)]; names.push(e.team_id); }
                });
            });
            var ts = names.map(function (id) {
                var t = game.teams && game.teams[id];
                return (t && t.name ? String(t.name) : 'A team') + ' ' + 'starts ' + compassOf(starts[id][0], starts[id][1], L.grid.w, L.grid.h, base ? base.north : 0);
            });
            if (ts.length) out.push(ts.join(', '));
            return out.join('; ');
        }
        field = input.field;
        var pc = Core.runsToSet(field.playable, field.grid.w, field.grid.h);
        for (i = 0; i < pc.length; i++) if (pc[i] === 1) cells++;
        site(field);
        return 'Playable area ' + Math.round(cells * cf * cf).toLocaleString('en-US') + ' sq ft; ' + parts.join(', ');
    }
    // ------------------------------------------------------------------ mounting

    /** Turn a vnode tree into SVG nodes in `doc` (a Document). Only whitelisted tags and attributes get through. */
    function mount(vnode, document) {
        var el = build(vnode, document);
        return el;
    }

    function build(v, document) {
        if (TAGS.indexOf(v.tag) < 0) return document.createTextNode('');
        var el = document.createElementNS(SVG_NS, v.tag);
        var attrs = v.attrs || {};
        for (var k in attrs) {
            if (ATTRS.indexOf(k) < 0 || attrs[k] === undefined || attrs[k] === null) continue;
            if (k === 'href' && !HREF_RE.test(String(attrs[k]))) continue;
            el.setAttribute(k, String(attrs[k]));
        }
        if (v.text !== null && v.text !== undefined) el.textContent = String(v.text);
        (v.children || []).forEach(function (c) { el.appendChild(build(c, document)); });
        return el;
    }

    /** Replace the children (and root attributes) of an mounted svg with a new tree. */
    function patch(svgEl, vnode) {
        var doc = svgEl.ownerDocument;
        while (svgEl.firstChild) svgEl.removeChild(svgEl.firstChild);
        var attrs = vnode.attrs || {};
        for (var k in attrs) if (ATTRS.indexOf(k) >= 0 && attrs[k] !== undefined) svgEl.setAttribute(k, String(attrs[k]));
        (vnode.children || []).forEach(function (c) { svgEl.appendChild(build(c, doc)); });
        return svgEl;
    }

    /** Depth-first walk of a vnode tree (used by tests and the exporter). */
    function walk(v, fn) { fn(v); (v.children || []).forEach(function (c) { walk(c, fn); }); }

    return {
        render: render, renderUi: renderUi, summary: summary, nextPrefix: nextPrefix, prefixed: prefixed, mount: mount, patch: patch, legend: legend, layoutLegend: layoutLegend, swatchNode: swatchNode, SWATCH_W: SWATCH_W, markNodes: markNodes, lineStrokes: lineStrokes, teamColors: teamColors, zoneFill: zoneFill, MARK_LETTER: MARK_LETTER, outlinePath: outlinePath, walk: walk,
        viewBoxFor: viewBoxFor, contentBounds: contentBounds, stallRows: stallRows, icons: Icons,
        ATTRS: ATTRS, TAGS: TAGS, PRINT: PRINT, SVG_NS: SVG_NS, HREF_RE: HREF_RE
    };
});
