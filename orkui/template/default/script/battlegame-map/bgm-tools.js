/*
 * BgmTools (window.BgmTools): the map editor's tools and its pointer plumbing.
 *
 * createHandlers(ctx) returns one handler per tool: {down(p), move(p), up(p), key(e), cancel(), finish(), hint(), keyboardMode()}.
 * A handler never touches the DOM: it reads and writes through `ctx` (the store, the armed palette item,
 * the selection, the ghost overlay, the status line), so node --test drives it with a fake ctx.
 * A gesture builds a ghost and commits exactly ONE store.apply() on release; Escape cancels; a gesture that
 * changes nothing commits nothing. Every commit is checked against the document rules: an edit that would
 * make the drawing invalid (a limit, a bad polygon) is refused with a message instead of being saved.
 *
 * `p` is {x, y, cx, cy, kx, ky, shift, ctrl, alt}: the fractional position, the cell under it and the nearest
 * grid corner, all in cell units.
 *
 * attach(svg, opts) wires Pointer Events (mouse, pen and touch) to the active handler: setPointerCapture, a
 * two-finger gesture pans and pinches instead of drawing, and the page never scrolls under the canvas.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(require('./bgm-core.js'));
    else root.BgmTools = factory(root.BgmCore);
})(this, function (Core) {
    'use strict';

    var BRUSHES = [1, 2, 4];

    var LAYER_KEYS = ['playable', 'nogo', 'terrain', 'features', 'labels', 'zones', 'structures', 'markers'];

    /** The lock/hide key an id lives under: its element layer id, 'nogo' or 'labels'; null when the id is not in the document. */
    function layerKeyOf(d, id) {
        var f = Core.findElement(d, id);
        if (f) return f.layer.id;
        if (Core.findNogo(d, id)) return 'nogo';
        if (Core.findLabel(d, id)) return 'labels';
        return null;
    }
    /** Lock and hide merged into one map over every layer key, as the select tool's hit tests want it. */
    function blockedMap(locked, hidden) {
        var b = {}, l = locked || {}, h = hidden || {};
        LAYER_KEYS.forEach(function (k) { b[k] = !!(l[k] || h[k]); });
        return b;
    }
    /** Split ids into those whose layer is neither locked nor hidden and those that are not: {ids, skipped}. */
    function editableIds(d, ids, locked, hidden) {
        var b = blockedMap(locked, hidden), out = [], skipped = [];
        ids.forEach(function (id) {
            var k = layerKeyOf(d, id);
            if (k !== null && !b[k]) out.push(id); else skipped.push(id);
        });
        return { ids: out, skipped: skipped };
    }

    function createHandlers(ctx) {
        var tools = {};

        // ---------------------------------------------------------------- shared helpers

        function doc() { return ctx.store.doc(); }
        function W() { return doc().grid.w; }
        function H() { return doc().grid.h; }
        function shapesOf(armed) {
            if (!armed || armed.kind !== 'type') return [];
            var t = Core.typesOf(armed.layer)[armed.type];
            return t ? t.shapes : [];
        }
        function typeLabel(armed) { return Core.typesOf(armed.layer)[armed.type].label; }
        function extra(armed, el) { var x = armed.extra || {}; Object.keys(x).forEach(function (k) { if (x[k] !== null && x[k] !== undefined) el[k] = x[k]; }); return el; }
        function inGrid(cx, cy) { return cx >= 0 && cy >= 0 && cx < W() && cy < H(); }
        function blocked() {
            return blockedMap(ctx.locked ? ctx.locked() : {}, ctx.hidden ? ctx.hidden() : {});
        }
        function layerKey(armed) { return armed.kind === 'role' ? armed.role : armed.layer; }
        function layerName(k) { return { playable: 'Playable', nogo: 'No-go', terrain: 'Terrain', features: 'Features', labels: 'Labels', zones: 'Zones', structures: 'Structures', markers: 'Markers' }[k]; }

        /** Apply `next` as one undo step unless it breaks a rule the drawing did not already break. */
        function commit(next, label) {
            var problems = Core.newProblems(doc(), next);
            if (problems.length) {
                ctx.status('Not done: ' + friendly(problems[0]));
                return false;
            }
            var changed = ctx.store.apply(next, label);
            if (changed) ctx.status(label);
            return changed;
        }
        function friendly(p) {
            var code = String(p).split(' ')[0];
            return {
                too_many_elements: 'a field can hold ' + Core.catalog().limits.map_elements + ' shapes.',
                too_many_labels: 'a field can hold ' + Core.catalog().limits.map_labels + ' labels.',
                too_many_nogo: 'a field can hold ' + Core.catalog().limits.map_nogo + ' no-go zones.',
                too_many_runs: 'the drawing has too many separate stretches of cells. Use simpler shapes.',
                bad_polygon: 'a polygon\'s edges can\'t cross or touch.',
                out_of_grid: 'that goes past the edge of the canvas.'
            }[code] || p;
        }

        function brushCells(cx, cy) {
            var b = ctx.brush ? ctx.brush() : 1, off = Math.floor((b - 1) / 2), out = [];
            for (var y = 0; y < b; y++) for (var x = 0; x < b; x++) if (inGrid(cx - off + x, cy - off + y)) out.push([cx - off + x, cy - off + y]);
            return out;
        }

        function cellSet(cells) {
            var s = Core.makeSet(W(), H());
            cells.forEach(function (c) { if (inGrid(c[0], c[1])) s[c[1] * W() + c[0]] = 1; });
            return s;
        }
        function cellList(set) {
            var out = [], w = W();
            for (var i = 0; i < set.length; i++) if (set[i]) out.push([i % w, (i - (i % w)) / w]);
            return out;
        }

        function cellsElementsOfType(d, armed) {
            var out = [];
            d.layers.forEach(function (l) {
                if (l.id !== armed.layer) return;
                l.elements.forEach(function (e) { if (e.type === armed.type && e.shape.kind === 'cells') out.push(e); });
            });
            return out;
        }

        function nextZoneName(d) {
            var used = {};
            d.nogo.forEach(function (z) { used[z.name] = true; });
            for (var n = d.nogo.length + 1; ; n++) if (!used['No-go zone ' + n]) return 'No-go zone ' + n;
        }

        /**
         * Paint (or erase) a set of cells into whatever is armed. Returns true when something was committed.
         * Roles: playable; nogo (the selected zone, else a new one). Types: a cells element of that type.
         */
        function paintInto(armed, set, erase) {
            if (!armed) { ctx.status('Pick what to draw in the palette first.'); return false; }
            var key = layerKey(armed), bl = blocked();
            if (bl[key]) { ctx.status(layerName(key) + ' is locked or hidden. Unlock or show it first.'); return false; }
            var d = doc(), label, next, count = Core.setCount(set);
            if (count === 0) return false;
            if (armed.kind === 'role' && armed.role === 'playable') {
                next = Core.paintCells(d, 'playable', set, erase ? 'erase' : 'add');
                label = (erase ? 'Erase' : 'Paint') + ' playable cells';
                return commit(next, label);
            }
            if (armed.kind === 'role') {
                if (erase) {
                    next = d;
                    d.nogo.forEach(function (z) { next = Core.paintCells(next, { nogo: z.id }, set, 'erase'); });
                    return commit(next, 'Erase no-go cells');
                }
                var sel = ctx.selection(), zoneId = null;
                sel.forEach(function (id) { if (!zoneId && Core.findNogo(d, id)) zoneId = id; });
                if (!zoneId) {
                    var made = Core.addNogo(d, nextZoneName(d), '', set);
                    if (!commit(made.doc, 'Paint a no-go zone')) return false;
                    ctx.setSelection([made.id]);
                    ctx.status('New no-go zone. Give it a name and a safety note in the panel.');
                    if (ctx.focusSelection) ctx.focusSelection();
                    return true;
                }
                return commit(Core.paintCells(d, { nogo: zoneId }, set, 'add'), 'Paint no-go cells');
            }
            // A type from the palette.
            var shapes = shapesOf(armed);
            if (shapes.indexOf('cells') < 0) {
                ctx.status(shapes.indexOf('point') >= 0 ? 'Click to place a ' + typeLabel(armed).toLowerCase() + '.' : 'Use the Line tool for a ' + typeLabel(armed).toLowerCase() + '.');
                return false;
            }
            if (erase) {
                next = d;
                cellsElementsOfType(d, armed).forEach(function (e) { next = Core.paintCells(next, { element: e.id }, set, 'erase'); });
                return commit(next, 'Erase ' + typeLabel(armed).toLowerCase());
            }
            var target = null;
            ctx.selection().forEach(function (id) {
                var f = Core.findElement(d, id);
                if (!target && f && f.layer.id === armed.layer && f.el.type === armed.type && f.el.shape.kind === 'cells') target = id;
            });
            if (target) return commit(Core.paintCells(d, { element: target }, set, 'add'), 'Paint ' + typeLabel(armed).toLowerCase());
            var runs = Core.toRuns(set, W(), H());
            var added = Core.addElement(d, armed.layer, extra(armed, { type: armed.type, shape: { kind: 'cells', runs: runs } }));
            if (!commit(added.doc, 'Paint ' + typeLabel(armed).toLowerCase())) return false;
            ctx.setSelection([added.id]);
            return true;
        }

        // Where in its cell a cone lands: the nearest of the centre and four corners to the click (the editor's hover dot shows the same spot).
        function anchorAt(pt) { return pt ? Core.coneSnap(pt.x, pt.y).anchor : 'c'; }
        function placePoints(armed, cells, pt) {
            var d = doc(), next = d, n = 0;
            var seen = {}, isCone = armed.type === 'cone';
            var anchor = isCone && cells.length === 1 ? anchorAt(pt) : 'c';
            var keyOf = function (x, y, a) { return x + ',' + y + (isCone ? '/' + (a || 'c') : ''); };
            d.layers.forEach(function (l) {
                l.elements.forEach(function (e) { if (e.shape.kind === 'point' && e.type === armed.type && (e.team_id || null) === ((armed.extra && armed.extra.team_id) || null)) seen[keyOf(e.shape.x, e.shape.y, e.anchor)] = true; });
            });
            var lastId = null;
            cells.forEach(function (c) {
                if (seen[keyOf(c[0], c[1], anchor)]) return;
                seen[keyOf(c[0], c[1], anchor)] = true;
                var shapeEl = { type: armed.type, shape: { kind: 'point', x: c[0], y: c[1] } };
                if (isCone && anchor !== 'c') shapeEl.anchor = anchor;
                var r = Core.addElement(next, armed.layer, extra(armed, shapeEl));
                next = r.doc; lastId = r.id; n++;
            });
            if (!n) { ctx.status('There is already one there.'); return false; }
            if (!commit(next, n === 1 ? 'Place a ' + typeLabel(armed).toLowerCase() : 'Place ' + n + ' ' + typeLabel(armed).toLowerCase() + 's')) return false;
            ctx.setSelection([lastId]);
            return true;
        }

        function removePoints(armed, cells) {
            var d = doc(), want = {}, ids = [];
            cells.forEach(function (c) { want[c[0] + ',' + c[1]] = true; });
            d.layers.forEach(function (l) {
                l.elements.forEach(function (e) { if (e.shape.kind === 'point' && e.type === armed.type && want[e.shape.x + ',' + e.shape.y]) ids.push(e.id); });
            });
            if (!ids.length) return false;
            return commit(Core.removeElements(d, ids), 'Remove ' + typeLabel(armed).toLowerCase());
        }

        // ---------------------------------------------------------------- paint and erase (also places points)

        function makePaint(forceErase) {
            var stroke = null; // {cells: Map "x,y" -> [x,y], last: [cx, cy]}
            function erasing() { return forceErase || (ctx.erase && ctx.erase()); }
            function ghost() {
                if (!stroke) { ctx.ghost(null); return; }
                var cells = []; stroke.cells.forEach(function (c) { cells.push(c); });
                ctx.ghost([{ type: 'cells', cells: cells, erase: !!erasing() }]);
            }
            function add(cx, cy) {
                brushCells(cx, cy).forEach(function (c) { stroke.cells.set(c[0] + ',' + c[1], c); });
                stroke.last = [cx, cy];
            }
            return {
                keyboardMode: function () { var a = ctx.armed(); return a && a.kind === 'type' && shapesOf(a).indexOf('cells') < 0 && shapesOf(a).indexOf('point') >= 0 ? 'click' : 'drag'; },
                hint: function () {
                    var a = ctx.armed();
                    if (!a) return 'Pick something in the palette, then drag on the grid.';
                    if (a.kind === 'type' && shapesOf(a).indexOf('cells') < 0) return shapesOf(a).indexOf('point') >= 0 ? 'Click to place a ' + typeLabel(a).toLowerCase() + (a.type === 'cone' ? ' (click near a corner of a square to sit in that corner, or the middle for the centre)' : '') + '. Drag to place a row.' : 'This needs the Line tool.';
                    return (erasing() ? 'Drag to erase cells.' : 'Drag to paint cells.') + ' Brush ' + (ctx.brush ? ctx.brush() : 1) + '.';
                },
                down: function (p) {
                    if (!ctx.armed()) { ctx.status('Pick what to draw in the palette first.'); return; }
                    if (!inGrid(p.cx, p.cy)) return;
                    stroke = { cells: new Map(), last: null, pt: { x: p.x, y: p.y } };
                    add(p.cx, p.cy);
                    ghost();
                },
                move: function (p) {
                    if (!stroke) return;
                    var cx = Math.max(0, Math.min(W() - 1, p.cx)), cy = Math.max(0, Math.min(H() - 1, p.cy));
                    Core.cellsOnLine(stroke.last[0], stroke.last[1], cx, cy).forEach(function (c) { add(c[0], c[1]); });
                    ghost();
                },
                up: function () {
                    if (!stroke) return;
                    var s = stroke; stroke = null; ctx.ghost(null);
                    var armed = ctx.armed(), cells = []; s.cells.forEach(function (c) { cells.push(c); });
                    if (!armed || !cells.length) return;
                    var shapes = shapesOf(armed);
                    // An Other Object is a marker with an icon, so painting places points; its areas and lines come from the rectangle, polygon and line tools.
                    if (armed.kind === 'type' && shapes.indexOf('point') >= 0 && (shapes.indexOf('cells') < 0 || (armed.layer === 'features' && armed.type === 'other'))) {
                        var bl = blocked();
                        if (bl[armed.layer]) { ctx.status(layerName(armed.layer) + ' is locked or hidden.'); return; }
                        if (erasing()) removePoints(armed, cells); else placePoints(armed, cells, s.pt);
                        return;
                    }
                    paintInto(armed, cellSet(cells), erasing());
                },
                key: function () { return false; },
                cancel: function () { stroke = null; ctx.ghost(null); },
                finish: function () { return false; }
            };
        }
        tools.paint = makePaint(false);
        tools.erase = makePaint(true);

        // ---------------------------------------------------------------- rectangle

        tools.rect = (function () {
            var anchor = null, cur = null;
            function box() {
                var x0 = Math.min(anchor[0], cur[0]), y0 = Math.min(anchor[1], cur[1]);
                return { x: x0, y: y0, w: Math.abs(anchor[0] - cur[0]) + 1, h: Math.abs(anchor[1] - cur[1]) + 1 };
            }
            function ghost() {
                if (!anchor) { ctx.ghost(null); return; }
                var b = box();
                ctx.ghost([{ type: 'rect', x: b.x, y: b.y, w: b.w, h: b.h, erase: !!(ctx.erase && ctx.erase()) }]);
            }
            function clampCell(p) { return [Math.max(0, Math.min(W() - 1, p.cx)), Math.max(0, Math.min(H() - 1, p.cy))]; }
            return {
                keyboardMode: function () { return 'drag'; },
                hint: function () { return 'Drag a rectangle of cells. Use Subtract to take cells away.'; },
                down: function (p) {
                    if (!ctx.armed()) { ctx.status('Pick what to draw in the palette first.'); return; }
                    if (!inGrid(p.cx, p.cy)) return;
                    anchor = [p.cx, p.cy]; cur = anchor.slice(); ghost();
                },
                move: function (p) { if (anchor) { cur = clampCell(p); ghost(); } },
                up: function (p) {
                    if (!anchor) return;
                    cur = clampCell(p);
                    var b = box(), armed = ctx.armed(), erase = !!(ctx.erase && ctx.erase());
                    anchor = null; ctx.ghost(null);
                    if (!armed) return;
                    var shapes = shapesOf(armed), bl = blocked();
                    if (bl[layerKey(armed)]) { ctx.status(layerName(layerKey(armed)) + ' is locked or hidden. Unlock or show it first.'); return; }
                    if (armed.kind === 'type' && !erase && shapes.indexOf('rect') >= 0) {
                        var r = Core.addElement(doc(), armed.layer, extra(armed, { type: armed.type, shape: { kind: 'rect', x: b.x, y: b.y, w: b.w, h: b.h } }));
                        if (commit(r.doc, 'Draw a ' + typeLabel(armed).toLowerCase())) ctx.setSelection([r.id]);
                        return;
                    }
                    if (armed.kind === 'type' && shapes.indexOf('cells') < 0 && shapes.indexOf('rect') < 0) {
                        ctx.status(shapes.indexOf('point') >= 0 ? 'Use the Paint tool to place a ' + typeLabel(armed).toLowerCase() + '.' : 'Use the Line tool for a ' + typeLabel(armed).toLowerCase() + '.');
                        return;
                    }
                    var cells = [];
                    for (var y = b.y; y < b.y + b.h; y++) for (var x = b.x; x < b.x + b.w; x++) cells.push([x, y]);
                    paintInto(armed, cellSet(cells), erase);
                },
                key: function () { return false; },
                cancel: function () { anchor = null; ctx.ghost(null); },
                finish: function () { return false; }
            };
        })();

        // ---------------------------------------------------------------- polygon

        tools.polygon = (function () {
            var pts = [], hover = null;
            function ghost() {
                if (!pts.length) { ctx.ghost(null); return; }
                var shown = pts.slice();
                if (hover) shown.push(hover);
                ctx.ghost([{ type: 'polyline', points: shown, closed: false }]);
            }
            function clampK(p) { return [Math.max(0, Math.min(W(), p.kx)), Math.max(0, Math.min(H(), p.ky))]; }
            function close() {
                var points = pts.slice();
                pts = []; hover = null; ctx.ghost(null);
                if (points.length < 3) { ctx.status('A polygon needs at least 3 corners.'); return false; }
                if (!Core.isSimplePolygon(points)) { ctx.status('Not done: a polygon\'s edges can\'t cross or touch.'); return false; }
                var armed = ctx.armed(), erase = !!(ctx.erase && ctx.erase());
                if (!armed) { ctx.status('Pick what to draw in the palette first.'); return false; }
                var shapes = shapesOf(armed), bl = blocked();
                if (bl[layerKey(armed)]) { ctx.status(layerName(layerKey(armed)) + ' is locked or hidden. Unlock or show it first.'); return false; }
                if (armed.kind === 'type' && !erase && shapes.indexOf('polygon') >= 0) {
                    var r = Core.addElement(doc(), armed.layer, extra(armed, { type: armed.type, shape: { kind: 'polygon', points: points, fill: true } }));
                    if (commit(r.doc, 'Draw a ' + typeLabel(armed).toLowerCase())) ctx.setSelection([r.id]);
                    return true;
                }
                if (armed.kind === 'type' && shapes.indexOf('cells') < 0) {
                    ctx.status('A ' + typeLabel(armed).toLowerCase() + ' is not drawn as a polygon.');
                    return false;
                }
                var set = Core.rasterizeArea({ kind: 'polygon', points: points }, W(), H());
                if (!Core.setCount(set)) { ctx.status('That polygon covers no whole cell.'); return false; }
                return paintInto(armed, set, erase);
            }
            return {
                keyboardMode: function () { return 'click'; },
                hint: function () { return pts.length ? 'Click the next corner. Enter or click the first corner to close. Backspace removes a corner.' : 'Click corners to outline a shape. Subtract takes cells away.'; },
                down: function () {},
                move: function (p) { if (pts.length) { hover = clampK(p); ghost(); } },
                up: function (p) {
                    if (!ctx.armed()) { ctx.status('Pick what to draw in the palette first.'); return; }
                    var k = clampK(p);
                    if (pts.length >= 3) {
                        var d = Math.hypot(k[0] - pts[0][0], k[1] - pts[0][1]);
                        if (d <= Math.max(0.6, 12 / Math.max(1, ctx.pxPerCell()))) { close(); return; }
                    }
                    var last = pts[pts.length - 1];
                    if (last && last[0] === k[0] && last[1] === k[1]) return;
                    if (pts.length >= Core.catalog().limits.map_points) { ctx.status('A shape can have at most ' + Core.catalog().limits.map_points + ' corners.'); return; }
                    pts.push(k); hover = null; ghost();
                },
                key: function (e) {
                    if (e.key === 'Enter') { if (pts.length) { close(); return true; } }
                    if (e.key === 'Backspace' && pts.length) { pts.pop(); ghost(); return true; }
                    return false;
                },
                cancel: function () { pts = []; hover = null; ctx.ghost(null); },
                // A pinch or a lifted finger must not throw the corners away: a polygon's down() records nothing, so there is nothing to abort.
                abortPress: function () {},
                pending: function () { return pts.length; },
                undoPoint: function () { if (pts.length) { pts.pop(); ghost(); return true; } return false; },
                // Unlike Enter, finishing from a button keeps the corners when the shape is not valid yet, so nothing is lost silently.
                finish: function () {
                    if (!pts.length) return false;
                    if (pts.length < 3) { ctx.status('A polygon needs at least 3 corners.'); return false; }
                    if (!Core.isSimplePolygon(pts)) { ctx.status('Not done: a polygon\'s edges can\'t cross or touch.'); return false; }
                    return close();
                }
            };
        })();

        // ---------------------------------------------------------------- line

        tools.line = (function () {
            var pts = [], hover = null, down = null, lastUp = null;
            function clampK(p) { return [Math.max(0, Math.min(W(), p.kx)), Math.max(0, Math.min(H(), p.ky))]; }
            function ghost() {
                if (!pts.length && !down) { ctx.ghost(null); return; }
                var shown = pts.slice();
                if (down && !pts.length) shown = [down];
                if (hover) shown.push(hover);
                ctx.ghost([{ type: 'polyline', points: shown, closed: false }]);
            }
            function done() {
                var points = pts.slice();
                pts = []; hover = null; down = null; lastUp = null; ctx.ghost(null);
                var armed = ctx.armed();
                if (!armed) { ctx.status('Pick what to draw in the palette first.'); return false; }
                if (points.length < 2) return false;
                if (armed.kind !== 'type' || shapesOf(armed).indexOf('line') < 0) {
                    ctx.status('Pick a wall, fence, path, road, bench or gate in the palette to draw a line.');
                    return false;
                }
                var bl = blocked();
                if (bl[armed.layer]) { ctx.status(layerName(armed.layer) + ' is locked or hidden. Unlock or show it first.'); return false; }
                var r = Core.addElement(doc(), armed.layer, extra(armed, { type: armed.type, shape: { kind: 'line', points: points } }));
                if (commit(r.doc, 'Draw a ' + typeLabel(armed).toLowerCase())) ctx.setSelection([r.id]);
                return true;
            }
            return {
                keyboardMode: function () { return 'click'; },
                hint: function () { return pts.length ? 'Click the next point. Double-click or press Enter to finish.' : 'Drag for a straight line, or click points for a bent one.'; },
                down: function (p) {
                    if (!ctx.armed()) { ctx.status('Pick what to draw in the palette first.'); return; }
                    down = clampK(p);
                },
                move: function (p) {
                    if (down || pts.length) { hover = clampK(p); ghost(); }
                },
                up: function (p, ev) {
                    var k = clampK(p), now = ctx.now ? ctx.now() : 0;
                    if (!down && !pts.length) return;
                    var moved = down && (down[0] !== k[0] || down[1] !== k[1]);
                    if (!pts.length && moved) { pts = [down, k]; down = null; hover = null; done(); return; }   // a drag: one straight line
                    down = null;
                    var last = pts[pts.length - 1];
                    if (last && last[0] === k[0] && last[1] === k[1]) {
                        // Same corner twice in a row: a double click finishes.
                        if (lastUp !== null && now - lastUp < 450) { done(); return; }
                    } else {
                        if (pts.length >= Core.catalog().limits.map_points) { ctx.status('A line can have at most ' + Core.catalog().limits.map_points + ' points.'); return; }
                        pts.push(k);
                    }
                    lastUp = now; hover = null; ghost();
                },
                key: function (e) {
                    if (e.key === 'Enter' && pts.length) { done(); return true; }
                    if (e.key === 'Backspace' && pts.length) { pts.pop(); ghost(); return true; }
                    return false;
                },
                cancel: function () { pts = []; hover = null; down = null; lastUp = null; ctx.ghost(null); },
                // Only the press in progress is dropped; the points already placed stay (a pinch while tracing a line).
                abortPress: function () { down = null; hover = null; ghost(); },
                pending: function () { return pts.length; },
                undoPoint: function () { if (pts.length) { pts.pop(); ghost(); return true; } return false; },
                finish: function () {
                    if (!pts.length) return false;
                    if (pts.length < 2) { ctx.status('A line needs at least 2 points.'); return false; }
                    return done();
                }
            };
        })();

        // ---------------------------------------------------------------- label

        tools.label = {
            keyboardMode: function () { return 'click'; },
            hint: function () { return 'Click to place a label. Click a shape to attach one to it.'; },
            down: function () {},
            move: function () {},
            up: function (p) {
                var d = doc(), b = blocked();
                if (b.labels) { ctx.status('Labels are locked or hidden. Unlock or show them first.'); return; }
                var hit = Core.hitTest(d, p.x, p.y, { locked: Object.assign({}, b, { labels: true }), tolerance: 0.5 });
                var margin = Core.catalog().limits.label_margin;
                var at = [Math.round(Math.max(-margin, Math.min(W() + margin, p.x)) * 2) / 2, Math.round(Math.max(-margin, Math.min(H() + margin, p.y)) * 2) / 2];
                var attachId = hit && hit.kind === 'element' ? hit.id : null;
                Promise.resolve(ctx.ask({ title: attachId ? 'Label this shape' : 'New label', label: 'Label text', value: '', max: Core.catalog().limits.text_label })).then(function (text) {
                    if (text === null || text === undefined) return;
                    text = Core.stripText(text);
                    if (!text) return;
                    var label = { text: text, size: 'm', rot: 0 };
                    if (attachId) { label.attach = attachId; label.offset = [0, -1]; } else label.at = at;
                    var r = Core.addLabel(doc(), label);
                    if (commit(r.doc, 'Add a label')) ctx.setSelection([r.id]);
                });
            },
            key: function () { return false; },
            cancel: function () {},
            finish: function () { return false; }
        };

        // ---------------------------------------------------------------- measure (never edits the drawing)

        tools.measure = (function () {
            var a = null, b = null, rings = [], ringNext = false;
            function draw() {
                var g = [];
                if (a && b) g.push({ type: 'measure', a: [a.cx + 0.5, a.cy + 0.5], b: [b.cx + 0.5, b.cy + 0.5], text: Math.round(Core.distanceFt({ x: a.cx, y: a.cy }, { x: b.cx, y: b.cy })) + ' ft' });
                else if (a) g.push({ type: 'cursor', x: a.cx, y: a.cy });
                rings.forEach(function (r) { g.push({ type: 'ring', cx: r.cx + 0.5, cy: r.cy + 0.5, r: r.ft / Core.catalog().cell_ft, text: r.ft + ' ft' }); });
                ctx.ghost(g.length ? g : null);
            }
            return {
                keyboardMode: function () { return 'click'; },
                hint: function () { return 'Click two cells to measure. ' + (ringNext ? 'Tap a cell for a ' : 'Shift-click a cell, or use Ring, for a ') + (ctx.ring ? ctx.ring() : 20) + ' ft ring.'; },
                // The Ring chip: the next tap acts as a shift-click (a touch screen has no Shift).
                armRing: function (on) { ringNext = on === undefined ? !ringNext : !!on; return ringNext; },
                ringArmed: function () { return ringNext; },
                down: function () {},
                move: function () {},
                up: function (p) {
                    var cell = { cx: Math.max(0, Math.min(W() - 1, p.cx)), cy: Math.max(0, Math.min(H() - 1, p.cy)) };
                    if (ringNext) { p = Object.assign({}, p, { shift: true }); ringNext = false; if (ctx.ringDone) ctx.ringDone(); }
                    if (p.shift) {
                        var ft = ctx.ring ? ctx.ring() : 20, i = -1;
                        rings.forEach(function (r, j) { if (r.cx === cell.cx && r.cy === cell.cy && r.ft === ft) i = j; });
                        if (i >= 0) rings.splice(i, 1); else rings.push({ cx: cell.cx, cy: cell.cy, ft: ft });
                        draw();
                        return;
                    }
                    if (!a || b) { a = cell; b = null; } else {
                        b = cell;
                        ctx.status('Distance ' + Math.round(Core.distanceFt({ x: a.cx, y: a.cy }, { x: b.cx, y: b.cy })) + ' ft');
                    }
                    draw();
                },
                key: function () { return false; },
                cancel: function () { a = null; b = null; rings = []; ringNext = false; ctx.ghost(null); },
                finish: function () { return false; }
            };
        })();

        // ---------------------------------------------------------------- select

        tools.select = (function () {
            var mode = null, start = null, base = null, handle = null, moved = false;
            function lockedForHit() {
                var b = blocked();
                return { labels: b.labels, features: b.features, terrain: b.terrain, nogo: b.nogo, markers: b.markers, structures: b.structures, zones: b.zones };
            }
            function movable(ids) {
                var d = doc(), b = blocked(), out = [];
                ids.forEach(function (id) {
                    var f = Core.findElement(d, id);
                    if (f) { if (!b[f.layer.id]) out.push(id); return; }
                    if (Core.findNogo(d, id)) { if (!b.nogo) out.push(id); return; }
                    if (Core.findLabel(d, id) && !b.labels) out.push(id);
                });
                return out;
            }
            function handleAt(p) {
                var sel = ctx.selection();
                if (sel.size !== 1) return null;
                var id = sel.values().next().value, f = Core.findElement(doc(), id);
                if (!f || movable([id]).length === 0) return null;
                var tol = 14 / Math.max(1, ctx.pxPerCell()), s = f.el.shape, pts = null;
                if (s.kind === 'line' || s.kind === 'polygon') pts = s.points;
                else if (s.kind === 'rect') pts = [[s.x, s.y], [s.x + s.w, s.y], [s.x + s.w, s.y + s.h], [s.x, s.y + s.h]];
                if (!pts) return null;
                for (var i = 0; i < pts.length; i++) {
                    if (Math.hypot(p.x - pts[i][0], p.y - pts[i][1]) <= tol) return { id: id, index: i, kind: s.kind, shape: s };
                }
                return null;
            }
            function newShape(h, k) {
                var s = JSON.parse(JSON.stringify(h.shape));
                if (h.kind === 'rect') {
                    // Opposite corner stays; the dragged corner follows.
                    var corners = [[s.x, s.y], [s.x + s.w, s.y], [s.x + s.w, s.y + s.h], [s.x, s.y + s.h]];
                    var opp = corners[(h.index + 2) % 4];
                    var x0 = Math.min(opp[0], k[0]), x1 = Math.max(opp[0], k[0]), y0 = Math.min(opp[1], k[1]), y1 = Math.max(opp[1], k[1]);
                    if (x1 - x0 < 1 || y1 - y0 < 1) return null;
                    return { kind: 'rect', x: x0, y: y0, w: x1 - x0, h: y1 - y0 };
                }
                s.points[h.index] = k;
                return s;
            }
            function clampK(p) { return [Math.max(0, Math.min(W(), p.kx)), Math.max(0, Math.min(H(), p.ky))]; }
            function selectionFrames(dx, dy) {
                var d = doc(), out = [];
                ctx.selection().forEach(function (id) {
                    var b = null, f = Core.findElement(d, id);
                    if (f) b = Core.shapeBounds(f.el.shape);
                    else if (Core.findNogo(d, id)) b = Core.shapeBounds({ kind: 'cells', runs: Core.findNogo(d, id).runs });
                    else if (Core.findLabel(d, id)) b = Core.labelBox(Core.findLabel(d, id), d);
                    if (b) out.push({ type: 'rect', x: b[0] + dx, y: b[1] + dy, w: b[2] - b[0], h: b[3] - b[1], erase: false });
                });
                return out;
            }
            return {
                keyboardMode: function () { return 'drag'; },
                hint: function () { return 'Click to select, drag to move, drag a corner to reshape. Shift adds to the selection.'; },
                down: function (p) {
                    start = p; moved = false; handle = handleAt(p);
                    if (handle) { mode = 'handle'; return; }
                    var hit = Core.hitTest(doc(), p.x, p.y, { locked: lockedForHit(), tolerance: 10 / Math.max(1, ctx.pxPerCell()) });
                    var sel = ctx.selection();
                    if (hit) {
                        if (p.shift) {
                            var next = new Set(sel);
                            if (next.has(hit.id)) next.delete(hit.id); else next.add(hit.id);
                            ctx.setSelection(next);
                            mode = null;
                            return;
                        }
                        if (!sel.has(hit.id)) ctx.setSelection([hit.id]);
                        mode = 'move';
                        return;
                    }
                    base = p.shift ? new Set(sel) : new Set();
                    if (!p.shift) ctx.setSelection([]);
                    mode = 'marquee';
                },
                move: function (p) {
                    if (!mode) return;
                    moved = moved || Math.hypot(p.x - start.x, p.y - start.y) > 0.15;
                    if (mode === 'marquee') {
                        ctx.ghost([{ type: 'marquee', x0: start.x, y0: start.y, x1: p.x, y1: p.y }]);
                    } else if (mode === 'move') {
                        var dx = Math.round(p.x - start.x), dy = Math.round(p.y - start.y);
                        ctx.ghost(moved ? selectionFrames(dx, dy) : null);
                    } else if (mode === 'handle') {
                        var s = newShape(handle, clampK(p));
                        if (s) ctx.ghost([s.kind === 'rect' ? { type: 'rect', x: s.x, y: s.y, w: s.w, h: s.h, erase: false } : { type: 'polyline', points: s.points, closed: s.kind === 'polygon' }]);
                    }
                },
                up: function (p) {
                    var m = mode; mode = null; ctx.ghost(null);
                    if (!m) return;
                    if (m === 'marquee') {
                        if (!moved) { if (!p.shift) ctx.setSelection([]); return; }
                        var x0 = Math.min(start.x, p.x), x1 = Math.max(start.x, p.x), y0 = Math.min(start.y, p.y), y1 = Math.max(start.y, p.y);
                        var ids = Core.idsInRect(doc(), [x0, y0, x1, y1], { locked: lockedForHit() });
                        var out = new Set(base); ids.forEach(function (i) { out.add(i); });
                        ctx.setSelection(out);
                        return;
                    }
                    if (!moved) return;
                    if (m === 'move') {
                        var dx = Math.round(p.x - start.x), dy = Math.round(p.y - start.y);
                        if (!dx && !dy) return;
                        var ids2 = movable(Array.from(ctx.selection()));
                        if (!ids2.length) { ctx.status('That layer is locked or hidden.'); return; }
                        var r = Core.moveElements(doc(), ids2, dx, dy);
                        if (commit(r.doc, 'Move') && r.clamped) ctx.status('Stopped at the edge of the canvas.');
                        return;
                    }
                    if (m === 'handle') {
                        var s = newShape(handle, clampK(p));
                        if (!s) { ctx.status('A shape needs some size.'); return; }
                        if (s.kind === 'polygon' && !Core.isSimplePolygon(s.points)) { ctx.status('Not done: a polygon\'s edges can\'t cross or touch.'); return; }
                        commit(Core.updateElement(doc(), handle.id, { shape: s }), 'Reshape');
                    }
                },
                key: function () { return false; },
                cancel: function () { mode = null; ctx.ghost(null); },
                finish: function () { return false; }
            };
        })();

        return tools;
    }

    // ------------------------------------------------------------------ pointer plumbing

    /**
     * Wire Pointer Events on `svg`. opts: {getTool() -> handler, toPoint(clientX, clientY) -> p (without modifiers),
     * panBy(dxPx, dyPx), zoomAt(factor, clientX, clientY), isPanKey() -> bool (space held), onMove(p)}.
     * Returns {detach()}.
     */
    function attach(svg, opts) {
        var pointers = new Map();     // pointerId -> {x, y}
        var drawing = null;           // pointerId that owns the current tool gesture
        var nav = null;               // {panning: bool, lastCentroid, lastDist}

        function point(e) {
            var p = opts.toPoint(e.clientX, e.clientY);
            p.shift = e.shiftKey; p.ctrl = e.ctrlKey || e.metaKey; p.alt = e.altKey;
            return p;
        }
        function centroid() {
            var xs = 0, ys = 0;
            pointers.forEach(function (v) { xs += v.x; ys += v.y; });
            return [xs / pointers.size, ys / pointers.size];
        }
        function spread() {
            var arr = [];
            pointers.forEach(function (v) { arr.push(v); });
            return arr.length >= 2 ? Math.hypot(arr[0].x - arr[1].x, arr[0].y - arr[1].y) : 0;
        }

        /** Drop only the press in progress: a tool that builds a shape over many taps (line, polygon) keeps its points. */
        function abortPress() {
            var t = opts.getTool();
            if (typeof t.abortPress === 'function') t.abortPress(); else t.cancel();
        }
        function grab(on) { if (svg.classList) svg.classList[on ? 'add' : 'remove']('bgm-grabbing'); }

        function down(e) {
            if (e.pointerType === 'mouse' && e.button !== 0 && e.button !== 1 && e.button !== 2) return;
            // A right-click grabs the canvas to pan it; one landing in the middle of a drawing gesture must not cancel that gesture.
            if (e.pointerType === 'mouse' && e.button === 2 && (drawing !== null || pointers.size)) { e.preventDefault(); return; }
            pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
            try { svg.setPointerCapture(e.pointerId); } catch (err) { /* synthetic events */ }
            e.preventDefault();
            if (pointers.size >= 2) {
                // A second finger: stop drawing, pan and pinch instead.
                if (drawing !== null) { abortPress(); drawing = null; }
                var c = centroid();
                nav = { panning: true, last: c, dist: spread() };
                return;
            }
            if (e.button === 1 || (e.pointerType === 'mouse' && e.button === 2) || (opts.isPanKey && opts.isPanKey())) {
                nav = { panning: true, last: [e.clientX, e.clientY], dist: 0 };
                grab(true);
                return;
            }
            drawing = e.pointerId;
            opts.getTool().down(point(e));
        }
        function move(e) {
            if (pointers.has(e.pointerId)) pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
            if (nav) {
                var c = centroid();
                opts.panBy(c[0] - nav.last[0], c[1] - nav.last[1]);
                if (pointers.size >= 2) {
                    var d = spread();
                    if (nav.dist > 0 && d > 0) opts.zoomAt(d / nav.dist, c[0], c[1]);
                    nav.dist = d;
                }
                nav.last = c;
                return;
            }
            var p = point(e);
            if (opts.onMove) opts.onMove(p);
            if (drawing === e.pointerId || drawing === null) opts.getTool().move(p);
        }
        function up(e) {
            var had = pointers.delete(e.pointerId);
            try { svg.releasePointerCapture(e.pointerId); } catch (err) { /* ignore */ }
            if (nav) {
                if (pointers.size === 0) { nav = null; grab(false); }
                else nav.last = centroid();
                return;
            }
            if (had && drawing === e.pointerId) {
                drawing = null;
                opts.getTool().up(point(e));
            }
        }
        function cancel(e) {
            pointers.delete(e.pointerId);
            if (drawing === e.pointerId) { drawing = null; abortPress(); }
            if (nav && pointers.size === 0) { nav = null; grab(false); }
        }
        /**
         * A mouse wheel zooms; so does a trackpad pinch (browsers send it as ctrl + wheel). A two-finger trackpad scroll pans: it arrives as
         * many small pixel deltas, often with a sideways part, where a wheel notch is one big step or a line-mode delta.
         */
        function wheel(e) {
            e.preventDefault();
            var dx = e.deltaX || 0, dy = e.deltaY || 0;
            var trackpadScroll = !e.ctrlKey && e.deltaMode === 0 && (dx !== 0 || Math.abs(dy) < 50);
            if (trackpadScroll) { opts.panBy(0 - dx, 0 - dy); return; }
            var f = Math.exp(-e.deltaY * (e.deltaMode === 1 ? 0.05 : (e.ctrlKey ? 0.01 : 0.0015)));
            opts.zoomAt(f, e.clientX, e.clientY);
        }
        function hoverMove(e) {
            if (e.pointerType === 'mouse' && !pointers.size && opts.onMove) opts.onMove(point(e));
            if (e.pointerType === 'mouse' && !pointers.size && !nav) opts.getTool().move(point(e));
        }

        svg.addEventListener('pointerdown', down);
        svg.addEventListener('pointermove', function (e) { if (pointers.size) move(e); else hoverMove(e); });
        svg.addEventListener('pointerup', up);
        svg.addEventListener('pointercancel', cancel);
        svg.addEventListener('lostpointercapture', cancel);   // review n4: capture lost without a pointerup
        svg.addEventListener('wheel', wheel, { passive: false });
        svg.addEventListener('contextmenu', function (e) { e.preventDefault(); });
        return { detach: function () { /* the page owns the svg; listeners go with it */ } };
    }

    return { createHandlers: createHandlers, attach: attach, BRUSHES: BRUSHES, layerKeyOf: layerKeyOf, blockedMap: blockedMap, editableIds: editableIds };
});
