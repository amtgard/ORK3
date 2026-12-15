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
    if (typeof module === 'object' && module.exports) module.exports = factory(require('./bgm-core.js'));
    else root.BgmRender = factory(root.BgmCore);
})(this, function (Core) {
    'use strict';

    var SVG_NS = 'http://www.w3.org/2000/svg';
    var TAGS = ['svg', 'g', 'defs', 'pattern', 'path', 'rect', 'line', 'circle', 'polygon', 'polyline', 'text', 'tspan', 'use', 'marker', 'title', 'desc'];
    var ATTRS = ['x', 'y', 'width', 'height', 'd', 'points', 'cx', 'cy', 'r', 'x1', 'y1', 'x2', 'y2', 'transform', 'class', 'id', 'viewBox',
        'preserveAspectRatio', 'fill', 'stroke', 'stroke-width', 'stroke-dasharray', 'opacity', 'patternUnits', 'text-anchor', 'dominant-baseline',
        'font-size', 'marker-end', 'vector-effect', 'role', 'aria-label', 'aria-labelledby', 'tabindex', 'data-id', 'data-kind', 'href',
        'fill-rule', 'paint-order', 'stroke-linecap', 'stroke-linejoin', 'font-family', 'font-weight', 'markerWidth', 'markerHeight', 'refX', 'refY', 'orient', 'markerUnits'];
    var ID_RE = /^[a-z][0-9]{1,5}$/;
    var HREF_RE = /^#bgm-[a-z0-9-]+$/;

    // ------------------------------------------------------------------ colours for exports (light theme)

    var PRINT = {
        bg: '#ffffff', context: '#efede6', playable: '#f8fbf2', playableStroke: '#2f5d1c', gridMinor: '#d6ddd0', gridMajor: '#a6b59a',
        nogoStroke: '#b3261e', nogoInk: '#b3261e', label: '#1a1a1a', halo: '#ffffff', scale: '#1a1a1a',
        terrain: {
            rough:    { bg: '#e7dcc4', ink: '#8a6f3c' }, water: { bg: '#cfe6f5', ink: '#2a74a8' }, woods: { bg: '#d4e8c8', ink: '#2f6b2a' },
            hill:     { bg: '#e8dfb8', ink: '#8a7a2c' }, mud: { bg: '#e0cdb4', ink: '#6e4a24' }, sand: { bg: '#f3e6bf', ink: '#b08a2a' },
            pavement: { bg: '#dcdcdc', ink: '#6b6b6b' }
        },
        line: {
            wall: { stroke: '#333333', w: 0.28 }, fence: { stroke: '#4a4a4a', w: 0.12, dash: '0.5 0.3' }, path: { stroke: '#8a6a3a', w: 0.14, dash: '0.2 0.3' },
            road: { stroke: '#777777', w: 0.5 }, bench: { stroke: '#6b4a2a', w: 0.2 }, gate: { stroke: '#1f5fa8', w: 0.22, dash: '0.3 0.15' }, other: { stroke: '#444444', w: 0.14 }
        },
        area: {
            structure: { fill: '#c9b8a6', stroke: '#4a3a2a' }, road: { fill: '#c4c4c4', stroke: '#666666' }, hazard: { fill: '#f5d6d0', stroke: '#b3261e' },
            context_area: { fill: '#e2e2e2', stroke: '#888888' }, other: { fill: '#e3dff0', stroke: '#6a5aa0' }
        },
        glyph: { tree: '#2f6b2a', bench: '#6b4a2a', gate: '#1f5fa8', hazard: '#b3261e', other: '#444444' }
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
                var s = 'M' + corners[si][0] + ' ' + corners[si][1];
                for (var k = 1; k < corners.length; k++) {
                    var a = corners[(si + k) % corners.length], b = corners[(si + k - 1) % corners.length];
                    s += a[1] === b[1] ? 'H' + a[0] : 'V' + a[1];
                }
                d.push(s + 'Z');
            }
        });
        return d.join('');
    }

    function linePath(points) {
        return points.map(function (p, i) { return (i ? 'L' : 'M') + r3(p[0]) + ' ' + r3(p[1]); }).join('');
    }

    // ------------------------------------------------------------------ defs

    function patternDefs(palette) {
        var print = palette === 'print';
        var defs = [];
        var pat = function (id, w, h, bg, ink, body) {
            var kids = [];
            var rectAttrs = { x: 0, y: 0, width: w, height: h, 'class': 'bgm-pat-bg bgm-pb-' + id };
            if (print) rectAttrs.fill = bg;
            kids.push(n('rect', rectAttrs));
            body.forEach(function (b) {
                var a = { 'class': 'bgm-pat-ink bgm-pi-' + id, 'vector-effect': 'non-scaling-stroke' };
                for (var k in b.attrs) a[k] = b.attrs[k];
                if (print) { if (b.fillInk) { a.fill = ink; a.stroke = 'none'; } else { a.fill = 'none'; a.stroke = ink; a['stroke-width'] = 1; } }
                kids.push(n(b.tag, a));
            });
            defs.push(n('pattern', { id: 'bgm-pat-' + id, patternUnits: 'userSpaceOnUse', width: w, height: h }, kids));
        };
        var T = PRINT.terrain;
        pat('rough', 1, 1, T.rough.bg, T.rough.ink, [{ tag: 'circle', attrs: { cx: 0.25, cy: 0.3, r: 0.06 }, fillInk: true }, { tag: 'circle', attrs: { cx: 0.72, cy: 0.7, r: 0.06 }, fillInk: true }]);
        pat('water', 2, 1, T.water.bg, T.water.ink, [{ tag: 'path', attrs: { d: 'M0 0.5Q0.25 0.2 0.5 0.5T1 0.5T1.5 0.5T2 0.5' } }]);
        pat('woods', 1, 1, T.woods.bg, T.woods.ink, [{ tag: 'circle', attrs: { cx: 0.5, cy: 0.5, r: 0.32 } }, { tag: 'circle', attrs: { cx: 0.5, cy: 0.5, r: 0.06 }, fillInk: true }]);
        pat('hill', 1, 1, T.hill.bg, T.hill.ink, [{ tag: 'path', attrs: { d: 'M0.1 0.8Q0.5 0.05 0.9 0.8' } }]);
        pat('mud', 1, 1, T.mud.bg, T.mud.ink, [{ tag: 'path', attrs: { d: 'M0.2 0.2L0.8 0.8M0.8 0.2L0.2 0.8' } }]);
        pat('sand', 1, 1, T.sand.bg, T.sand.ink, [{ tag: 'circle', attrs: { cx: 0.2, cy: 0.2, r: 0.04 }, fillInk: true }, { tag: 'circle', attrs: { cx: 0.7, cy: 0.45, r: 0.04 }, fillInk: true }, { tag: 'circle', attrs: { cx: 0.35, cy: 0.8, r: 0.04 }, fillInk: true }]);
        pat('pavement', 1, 1, T.pavement.bg, T.pavement.ink, [{ tag: 'path', attrs: { d: 'M0 0H1V1' } }]);
        pat('nogo', 0.6, 0.6, '#fbe3e0', PRINT.nogoInk, [{ tag: 'path', attrs: { d: 'M-0.1 0.7L0.7 -0.1M-0.1 0.1L0.1 -0.1M0.5 0.7L0.7 0.5' } }]);
        pat('oob', 0.5, 0.5, '#e9e9e9', '#aaaaaa', [{ tag: 'path', attrs: { d: 'M0 0L0.5 0.5M0.5 0L0 0.5' } }]);
        // Point glyphs, centred on (0, 0), one cell wide.
        var gl = function (id, kids) {
            var ink = print ? PRINT.glyph[id] : null;
            defs.push(n('g', { id: 'bgm-g-' + id, 'class': 'bgm-glyph bgm-gl-' + id }, kids.map(function (k) {
                var a = k.attrs;
                a['vector-effect'] = 'non-scaling-stroke';
                if (print) { if (k.solid) { a.fill = ink; a.stroke = ink; } else { a.fill = '#ffffff'; a.stroke = ink; } }
                return n(k.tag, a);
            })));
        };
        gl('tree', [{ tag: 'circle', attrs: { cx: 0, cy: -0.05, r: 0.36 } }, { tag: 'rect', attrs: { x: -0.05, y: 0.28, width: 0.1, height: 0.2 }, solid: true }]);
        gl('bench', [{ tag: 'rect', attrs: { x: -0.4, y: -0.14, width: 0.8, height: 0.28 } }]);
        gl('gate', [{ tag: 'path', attrs: { d: 'M-0.4 0.4V-0.4M0.4 0.4V-0.4M-0.4 0H0.4' } }]);
        gl('hazard', [{ tag: 'path', attrs: { d: 'M0 -0.42L0.42 0.34H-0.42Z' } }, { tag: 'path', attrs: { d: 'M0 -0.12V0.12M0 0.2V0.22' }, solid: true }]);
        gl('other', [{ tag: 'path', attrs: { d: 'M0 -0.4L0.4 0L0 0.4L-0.4 0Z' } }]);
        // The marker lives in cell units (userSpaceOnUse): a 0.9 cell head.
        defs.push(n('marker', { id: 'bgm-arrow', markerWidth: 1, markerHeight: 1, refX: 0.85, refY: 0.45, orient: 'auto', markerUnits: 'userSpaceOnUse' },
            [n('path', { d: 'M0 0L0.9 0.45L0 0.9Z', 'class': 'bgm-arrow-head', fill: print ? PRINT.label : 'currentColor', stroke: 'none' })]));
        return n('defs', {}, defs);
    }

    // ------------------------------------------------------------------ drawing a field

    var TERRAIN = ['rough', 'water', 'woods', 'hill', 'mud', 'sand', 'pavement'];
    var GLYPHS = ['tree', 'bench', 'gate', 'hazard', 'other'];
    var LABEL_SIZE = { s: 0.8, m: 1.2, l: 1.8 };

    function bounds(shape) { return Core.shapeBounds(shape); }

    /** Where to draw the label of an element or the end of a leader: the centre of its bounds. */
    function elementCentre(doc, id) {
        var f = Core.findElement(doc, id);
        if (!f) return null;
        var b = bounds(f.el.shape);
        return [(b[0] + b[2]) / 2, (b[1] + b[3]) / 2];
    }

    function elementNodes(doc, layerId, el, opts, print) {
        var id = safeId(el.id);
        var s = el.shape, type = safeKey(el.type), w = doc.grid.w, h = doc.grid.h;
        var sel = opts.selection && opts.selection.has && opts.selection.has(el.id);
        var cls = 'bgm-el bgm-t-' + type + (sel ? ' is-selected' : '');
        var common = { 'class': cls, role: 'img', 'aria-label': (el.name && String(el.name)) || typeLabel(layerId, el.type), 'data-kind': 'element' };
        if (id) common['data-id'] = id;
        var edit = opts.mode === 'edit';
        var P = PRINT;
        var node;
        if (s.kind === 'point') {
            var g = GLYPHS.indexOf(type) >= 0 ? type : 'other';
            var attrs = { 'class': cls, role: 'img', 'aria-label': common['aria-label'], 'data-kind': 'element', transform: 'translate(' + r3(num(s.x) + 0.5) + ' ' + r3(num(s.y) + 0.5) + ')' };
            if (id) attrs['data-id'] = id;
            return n('g', attrs, [n('use', { href: '#bgm-g-' + g })]);
        }
        if (s.kind === 'line') {
            var la = { d: linePath(s.points), fill: 'none', 'vector-effect': 'non-scaling-stroke', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' };
            var ls = P.line[type] || P.line.other;
            if (print) { la.stroke = ls.stroke; la['stroke-width'] = Math.max(1, ls.w * 6); if (ls.dash) la['stroke-dasharray'] = ls.dash; }
            for (var k in common) la[k] = common[k];
            return n('path', la);
        }
        // Areas.
        var pattern = TERRAIN.indexOf(type) >= 0 && layerId === 'terrain' ? 'url(#bgm-pat-' + type + ')' : null;
        var base = { 'vector-effect': 'non-scaling-stroke', 'fill-rule': 'evenodd' };
        var ar = P.area[type] || P.area.other;
        if (layerId === 'terrain') {
            base.fill = pattern || '#dddddd';
            if (print) { base.stroke = (P.terrain[type] || P.terrain.rough).ink; base['stroke-width'] = 1; }
        } else if (print) {
            base.fill = ar.fill; base.stroke = ar.stroke; base['stroke-width'] = 1.5;
        }
        for (var c in common) base[c] = common[c];
        if (edit && s.kind === 'rect') {
            base.x = num(s.x); base.y = num(s.y); base.width = num(s.w); base.height = num(s.h);
            return n('rect', base);
        }
        if (edit && s.kind === 'polygon') {
            base.points = s.points.map(function (p) { return num(p[0]) + ',' + num(p[1]); }).join(' ');
            return n('polygon', base);
        }
        var set = Core.rasterizeArea(s, w, h);
        base.d = outlinePath(set, w, h);
        node = n('path', base);
        return node;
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
        if (print) { attrs.fill = PRINT.label; attrs.stroke = PRINT.halo; attrs['stroke-width'] = size * 0.22; attrs['paint-order'] = 'stroke'; attrs['stroke-linejoin'] = 'round'; }
        return n('text', attrs, [], String(l.text));
    }

    function leaderNode(doc, l, print) {
        if (!l.leader) return null;
        var from = Core.labelPosition(doc, l), to = l.leader.to ? l.leader.to : (l.leader.to_element ? elementCentre(doc, l.leader.to_element) : null);
        if (!to) return null;
        var attrs = { d: 'M' + r3(from[0]) + ' ' + r3(from[1]) + 'L' + r3(to[0]) + ' ' + r3(to[1]), fill: 'none', 'vector-effect': 'non-scaling-stroke', 'class': 'bgm-leader' };
        if (l.leader.arrow) attrs['marker-end'] = 'url(#bgm-arrow)';
        if (print) { attrs.stroke = PRINT.label; attrs['stroke-width'] = 1; }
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

    function scaleBar(x0, y, print) {
        var ink = print ? { stroke: PRINT.scale, fill: PRINT.scale } : {};
        var line = function (d) { var a = { d: d, fill: 'none', 'vector-effect': 'non-scaling-stroke', 'class': 'bgm-scale-line' }; if (print) { a.stroke = ink.stroke; a['stroke-width'] = 1.5; } return n('path', a); };
        var txt = function (x, t) { var a = { x: x, y: y + 1.3, 'font-size': 0.9, 'text-anchor': 'middle', 'class': 'bgm-scale-text' }; if (print) a.fill = ink.fill; return n('text', a, [], t); };
        return n('g', { 'class': 'bgm-scalebar', role: 'img', 'aria-label': 'Scale bar: 20 feet and 50 feet' }, [
            line('M' + x0 + ' ' + y + 'H' + (x0 + 10) + 'M' + x0 + ' ' + (y - 0.4) + 'V' + (y + 0.4) + 'M' + (x0 + 4) + ' ' + (y - 0.4) + 'V' + (y + 0.4) + 'M' + (x0 + 10) + ' ' + (y - 0.4) + 'V' + (y + 0.4)),
            txt(x0 + 4, '20 ft'), txt(x0 + 10, '50 ft')
        ]);
    }

    function northArrow(x, y, north, print) {
        var attrs = { 'class': 'bgm-north', role: 'img', 'aria-label': 'North arrow', transform: 'translate(' + r3(x) + ' ' + r3(y) + ') rotate(' + num(north) + ')' };
        var arrow = { d: 'M0 -1.6L0.9 1.1L0 0.6L-0.9 1.1Z', 'class': 'bgm-north-arrow', 'vector-effect': 'non-scaling-stroke' };
        var letter = { x: 0, y: 3, 'font-size': 1.2, 'text-anchor': 'middle', 'class': 'bgm-north-text' };
        if (print) { arrow.fill = PRINT.scale; arrow.stroke = PRINT.scale; letter.fill = PRINT.scale; }
        return n('g', attrs, [n('path', arrow), n('text', letter, [], 'N')]);
    }

    function nogoNodes(doc, z, opts, print) {
        var id = safeId(z.id), w = doc.grid.w, h = doc.grid.h;
        var set = Core.runsToSet(z.runs, w, h);
        var sel = opts.selection && opts.selection.has && opts.selection.has(z.id);
        var d = outlinePath(set, w, h);
        var b = Core.shapeBounds({ kind: 'cells', runs: z.runs });
        var attrs = { 'class': 'bgm-nogo-zone' + (sel ? ' is-selected' : ''), role: 'img', 'data-kind': 'nogo' };
        if (id) { attrs['data-id'] = id; attrs['aria-labelledby'] = 'bgm-nogo-name-' + id; }
        var area = { d: d, 'class': 'bgm-nogo-area', fill: 'url(#bgm-pat-nogo)', 'fill-rule': 'evenodd', 'vector-effect': 'non-scaling-stroke' };
        if (print) { area.stroke = PRINT.nogoStroke; area['stroke-width'] = 2; }
        var text = { x: r3((b[0] + b[2]) / 2), y: r3((b[1] + b[3]) / 2), 'font-size': 0.9, 'text-anchor': 'middle', 'dominant-baseline': 'central', 'class': 'bgm-nogo-name' };
        if (id) text.id = 'bgm-nogo-name-' + id;
        if (print) { text.fill = PRINT.nogoInk; text.stroke = PRINT.halo; text['stroke-width'] = 0.2; text['paint-order'] = 'stroke'; }
        return n('g', attrs, [n('path', area), n('text', text, [], String(z.name))]);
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
            var b = contentBounds(doc, 2);
            return [b[0], b[1], b[2] - b[0], b[3] - b[1]];
        }
        return [-m, -m, doc.grid.w + 2 * m, doc.grid.h + 2 * m];
    }

    /** Bounds [minX, minY, maxX, maxY] of everything drawn (playable, no-go, elements, labels) plus `pad` cells. */
    function contentBounds(doc, pad) {
        var b = [Infinity, Infinity, -Infinity, -Infinity];
        var take = function (q) { b = [Math.min(b[0], q[0]), Math.min(b[1], q[1]), Math.max(b[2], q[2]), Math.max(b[3], q[3])]; };
        if (doc.playable.length) take(bounds({ kind: 'cells', runs: doc.playable }));
        doc.nogo.forEach(function (z) { take(bounds({ kind: 'cells', runs: z.runs })); });
        doc.layers.forEach(function (l) { l.elements.forEach(function (e) { take(bounds(e.shape)); }); });
        doc.labels.forEach(function (l) { take(Core.labelBox(l, doc)); });
        if (!isFinite(b[0])) b = [0, 0, doc.grid.w, doc.grid.h];
        pad = pad || 0;
        // Room for the scale bar below and the north arrow beside it.
        return [Math.max(-10, b[0] - pad), Math.max(-10, b[1] - pad), Math.min(doc.grid.w + 10, Math.max(b[2] + pad, 12)), Math.min(doc.grid.h + 10, Math.max(b[3] + pad, 0) + 3.5)];
    }

    // ------------------------------------------------------------------ drawing a layout (phase 6)

    var HEX_RE = /^#[0-9a-fA-F]{3,8}$/;
    var ZONE_FILL = { safe_zone: '#9fd8a2', dead_zone: '#b9b9b9', game_zone: '#a9c8ee', out_of_bounds: 'url(#bgm-pat-oob)', rough: 'url(#bgm-pat-rough)', water: 'url(#bgm-pat-water)', woods: 'url(#bgm-pat-woods)', hill: 'url(#bgm-pat-hill)' };
    var STRUCT_STROKE = { wall: ['#333333', 3.5, null], boundary: ['#b3261e', 2.2, '8 5'], gate: ['#1f5fa8', 3, '5 3'], barricade: ['#6b4a2a', 3, '2 3'] };
    var MARK_LETTER = { team_start: 'S', spawn: '+', respawn: 'R', base: 'B', flag: 'F', capture_point: 'C', objective: 'O', item: 'I', reeve: 'V', monster_start: 'M' };

    /** The colour pair a game team draws in: from the catalogue by key, else a neutral grey. Never from the layout document. */
    function teamColors(opts, teamId) {
        var t = opts.game && opts.game.teams && opts.game.teams[teamId];
        var c = t && Core.catalog().team_colors && Core.catalog().team_colors[t.color];
        // The catalogue's light / dark are the colours for a light / dark page; a map sits on a light sheet, so fill with `light` and outline in ink.
        var light = c && HEX_RE.test(c.light) ? c.light : '#e0e0e0', dark = '#222222';
        return { light: light, dark: dark, name: t ? String(t.name) : '' };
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
            if (s.kind === 'rect') kids.push(n('rect', { x: num(s.x), y: num(s.y), width: num(s.w), height: num(s.h), fill: tc ? tc.light : '#ffffff', 'fill-rule': 'evenodd', stroke: tc ? tc.dark : '#333333', 'stroke-width': 2, 'vector-effect': 'non-scaling-stroke', opacity: 0.55 }));
            kids.push(n('circle', { cx: r3(cx), cy: r3(cy), r: 0.42, fill: tc ? tc.light : '#ffffff', stroke: tc ? tc.dark : '#333333', 'stroke-width': 2, 'vector-effect': 'non-scaling-stroke' }));
            var txt = el.seq ? String(el.seq) : (tc && tc.name && el.type === 'team_start' ? tc.name.charAt(0).toUpperCase() : (MARK_LETTER[type] || '?'));
            kids.push(n('text', { x: r3(cx), y: r3(cy), 'font-size': 0.6, 'text-anchor': 'middle', 'dominant-baseline': 'central', fill: '#111111', 'font-weight': 'bold', stroke: 'none', 'class': 'bgm-mark-text' }, [], txt));
            for (k in common) common[k] = common[k];
            return n('g', common, kids);
        }
        if (s.kind === 'line') {
            var st = STRUCT_STROKE[type] || STRUCT_STROKE.wall;
            var la = { d: linePath(s.points), fill: 'none', stroke: st[0], 'stroke-width': st[1], 'vector-effect': 'non-scaling-stroke', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' };
            if (st[2]) la['stroke-dasharray'] = st[2];
            for (k in common) la[k] = common[k];
            return n('path', la);
        }
        var base = { 'vector-effect': 'non-scaling-stroke', 'fill-rule': 'evenodd', 'stroke-width': 1.5 };
        if (layerId === 'structures') { base.fill = 'none'; base.stroke = (STRUCT_STROKE[type] || STRUCT_STROKE.boundary)[0]; if ((STRUCT_STROKE[type] || [])[2]) base['stroke-dasharray'] = STRUCT_STROKE[type][2]; }
        else {
            base.fill = ZONE_FILL[type] || '#dddddd';
            base.stroke = tc ? tc.dark : '#555555';
            base.opacity = 0.6;
        }
        for (k in common) base[k] = common[k];
        if (s.kind === 'rect') { base.x = num(s.x); base.y = num(s.y); base.width = num(s.w); base.height = num(s.h); return n('rect', base); }
        if (s.kind === 'polygon') { base.points = s.points.map(function (p) { return num(p[0]) + ',' + num(p[1]); }).join(' '); return n('polygon', base); }
        base.d = outlinePath(Core.rasterizeArea(s, w, h), w, h);
        return n('path', base);
    }

    function annotationNodes(doc, opts) {
        var out = [], cf = Core.catalog().cell_ft;
        (doc.annotations || []).forEach(function (a) {
            var id = safeId(a.id), at = { 'data-kind': 'annotation' };
            if (id) at['data-id'] = id;
            if (a.type === 'range_ring') {
                out.push(n('circle', { cx: num(a.at[0]) + 0.5, cy: num(a.at[1]) + 0.5, r: num(a.radius_ft) / cf, fill: 'none', 'class': 'bgm-ring', 'vector-effect': 'non-scaling-stroke', 'data-kind': 'annotation' }));
                out.push(n('text', { x: num(a.at[0]) + 0.5, y: num(a.at[1]) + 0.5 - num(a.radius_ft) / cf - 0.3, 'font-size': 0.9, 'text-anchor': 'middle', 'class': 'bgm-ring-text' }, [], num(a.radius_ft) + ' ft'));
            } else if (a.type === 'measure') {
                var dx = num(a.to[0]) - num(a.from[0]), dy = num(a.to[1]) - num(a.from[1]);
                out.push(n('path', { d: 'M' + num(a.from[0]) + ' ' + num(a.from[1]) + 'L' + num(a.to[0]) + ' ' + num(a.to[1]), fill: 'none', 'class': 'bgm-measure', 'vector-effect': 'non-scaling-stroke', 'data-kind': 'annotation' }));
                out.push(n('text', { x: (num(a.from[0]) + num(a.to[0])) / 2, y: (num(a.from[1]) + num(a.to[1])) / 2 - 0.4, 'font-size': 1, 'text-anchor': 'middle', 'class': 'bgm-measure-text' }, [], Math.round(Math.sqrt(dx * dx + dy * dy) * cf) + ' ft'));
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
            });
            base.labels.forEach(function (l) { var ln = labelNode(base, l, { selection: new Set() }, print); delete ln.attrs['data-id']; delete ln.attrs['data-kind']; dim.push(ln); });
            kids.push(n('g', { 'class': 'bgm-base-dim', opacity: 0.45 }, dim));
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
        if (o.showRings && !hidden('annotations')) kids.push(n('g', { 'class': 'bgm-annotations' }, annotationNodes(L, o)));
        if (o.scaleBar) {
            if (o.crop) { kids.push(scaleBar(vb[0] + 1, vb[1] + vb[3] - 1.6, print)); kids.push(northArrow(vb[0] + vb[2] - 2.5, vb[1] + 2.5, field.north || 0, print)); }
            else { kids.push(scaleBar(0, h + 3, print)); kids.push(northArrow(w + 4, -4, field.north || 0, print)); }
        }
        if (!o.omitUi) {
            var ui = uiNodes(L, o);
            if (ui.length) kids.push(n('g', { 'class': 'bgm-ui' }, ui));
        }
        return n('svg', {
            viewBox: r3(vb[0]) + ' ' + r3(vb[1]) + ' ' + r3(vb[2]) + ' ' + r3(vb[3]), preserveAspectRatio: 'xMidYMid meet',
            'class': 'bgm-svg bgm-layout bgm-mode-' + o.mode + (print ? ' bgm-print' : ''), role: 'img', 'aria-label': 'Layout map, ' + w * 5 + ' by ' + h * 5 + ' feet'
        }, kids);
    }

    /**
     * render({field}, opts) -> vnode. opts: {mode: 'view'|'edit'|'export', layersHidden: Set, selection: Set,
     * showGrid, showLabels, showRings, palette: 'screen'|'print', dimBase, crop, ui: {ghost: [...]}}
     */
    function render(input, opts) {
        opts = opts || {};
        if (input.layout) return renderLayout(input, opts);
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

        doc.layers.forEach(function (layer) {
            if (hidden(layer.id)) return;
            var nodes = layer.elements.map(function (e) { return elementNodes(doc, layer.id, e, o, print); });
            kids.push(n('g', { 'class': 'bgm-layer bgm-layer-' + safeKey(layer.id), 'data-kind': 'layer' }, nodes));
        });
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
        if (o.scaleBar) {
            // The whole canvas: the bar sits under it and the arrow beside it. Cropped: both sit inside the frame's corners.
            if (o.crop) {
                kids.push(scaleBar(vb[0] + 1, vb[1] + vb[3] - 1.6, print));
                kids.push(northArrow(vb[0] + vb[2] - 2.5, vb[1] + 2.5, doc.north || 0, print));
            } else {
                kids.push(scaleBar(0, h + 3, print));
                kids.push(northArrow(w + 4, -4, doc.north || 0, print));
            }
        }
        if (!o.omitUi) {
            var ui = uiNodes(doc, o);
            if (ui.length) kids.push(n('g', { 'class': 'bgm-ui' }, ui));
        }

        var rootAttrs = {
            viewBox: r3(vb[0]) + ' ' + r3(vb[1]) + ' ' + r3(vb[2]) + ' ' + r3(vb[3]), preserveAspectRatio: 'xMidYMid meet',
            'class': 'bgm-svg bgm-mode-' + o.mode + (print ? ' bgm-print' : ''), role: 'img',
            'aria-label': 'Field map, ' + w * 5 + ' by ' + h * 5 + ' feet'
        };
        return n('svg', rootAttrs, kids);
    }

    /** Only the editor overlay (selection frames, handles, ghosts) as a <g>, so a pointer move does not redraw the map. */
    function renderUi(input, opts) {
        opts = opts || {};
        var o = { mode: opts.mode || 'edit', selection: opts.selection || new Set(), ui: opts.ui || {} };
        return n('g', { 'class': 'bgm-ui' }, uiNodes(input.field, o));
    }

    // ------------------------------------------------------------------ legend

    /** What the map shows, built only from what is on it: [{key, label, swatch, note?}]. */
    function legend(input) {
        var doc = input.field, out = [];
        if (doc.playable.length) out.push({ key: 'playable', label: 'Playable area', swatch: { type: 'playable' } });
        doc.nogo.forEach(function (z) {
            out.push({ key: 'nogo:' + z.id, label: String(z.name), swatch: { type: 'nogo' }, note: z.note ? String(z.note) : '' });
        });
        var seen = {};
        doc.layers.forEach(function (layer) {
            layer.elements.forEach(function (e) {
                var k = layer.id + ':' + e.type;
                if (seen[k]) return;
                seen[k] = true;
                out.push({ key: 'type:' + e.type, label: typeLabel(layer.id, e.type), swatch: { type: layer.id === 'terrain' ? 'terrain' : 'feature', key: safeKey(e.type), shape: e.shape.kind } });
            });
        });
        return out;
    }

    /** Legend of a layout: one row per marker (by team), zone and structure type in use, with literal colours for the export. */
    function layoutLegend(input) {
        var L = input.layout, opts = { game: input.game || {} }, out = [], seen = {};
        var cat = Core.catalog();
        L.layers.forEach(function (layer) {
            layer.elements.forEach(function (e) {
                var tc = e.team_id !== undefined && e.team_id !== null ? teamColors(opts, e.team_id) : null;
                var key = layer.id + ':' + e.type + ':' + (e.team_id || '');
                if (seen[key]) return;
                seen[key] = true;
                var label = typeLabel(layer.id, e.type);
                if (tc && tc.name) label = tc.name + ': ' + label;
                var t = safeKey(e.type);
                if (layer.id === 'markers') out.push({ key: key, label: label, swatch: { type: 'color', shape: 'marker', fill: tc ? tc.light : '#ffffff', stroke: tc ? tc.dark : '#333333', text: MARK_LETTER[t] || '?' } });
                else if (layer.id === 'structures') { var st = STRUCT_STROKE[t] || STRUCT_STROKE.wall; out.push({ key: key, label: label, swatch: { type: 'color', shape: 'line', stroke: st[0], width: st[1], dash: st[2] } }); }
                else out.push({ key: key, label: label, swatch: { type: 'color', shape: 'area', fill: ZONE_FILL[t] || '#dddddd', stroke: tc ? tc.dark : '#555555' } });
            });
        });
        void cat;
        return out;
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
        render: render, renderUi: renderUi, mount: mount, patch: patch, legend: legend, layoutLegend: layoutLegend, outlinePath: outlinePath, walk: walk,
        viewBoxFor: viewBoxFor, contentBounds: contentBounds,
        ATTRS: ATTRS, TAGS: TAGS, PRINT: PRINT, SVG_NS: SVG_NS, HREF_RE: HREF_RE
    };
});
