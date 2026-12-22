const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Core = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
const R = require('../../orkui/template/default/script/battlegame-map/bgm-render.js');
const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
Core.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const fx = (name) => JSON.parse(fs.readFileSync(path.join(dir, name + '.json'), 'utf8')).doc;
const nodes = (v) => { const out = []; R.walk(v, (x) => out.push(x)); return out; };

test('the L-shaped field draws one playable path whose outline has six corners', () => {
  const v = R.render({ field: fx('field-valid-l-shape') });
  const play = nodes(v).filter((x) => x.tag === 'path' && /\bbgm-playable\b/.test(x.attrs['class']));
  assert.equal(play.length, 1);
  assert.equal((play[0].attrs.d.match(/[HV]/g) || []).length + 1, 6, play[0].attrs.d);
  assert.equal(play[0].attrs.d, 'M2 2H22V6H10V14H2Z');
});

test('outlinePath: a block, an L, a ring with a hole, and two blocks touching at a corner', () => {
  const set = (runs, w, h) => Core.runsToSet(runs, w, h);
  assert.equal(R.outlinePath(set([[0, 0, 1], [1, 0, 1]], 4, 4), 4, 4), 'M0 0H2V2H0Z');
  assert.equal(R.outlinePath(set([[0, 0, 2], [1, 0, 0], [2, 0, 0]], 4, 4), 4, 4), 'M0 0H3V1H1V3H0Z');
  const ring = R.outlinePath(set([[0, 0, 2], [1, 0, 0], [1, 2, 2], [2, 0, 2]], 3, 3), 3, 3);
  assert.equal((ring.match(/M/g) || []).length, 2, 'outer loop and the hole');
  assert.equal(R.outlinePath(Core.makeSet(3, 3), 3, 3), '');
  const corner = R.outlinePath(set([[0, 0, 0], [1, 1, 1]], 3, 3), 3, 3);
  assert.equal((corner.match(/M/g) || []).length, 2, 'blocks that only touch at a corner stay separate loops');
});

test('legend lists exactly what is on the map', () => {
  const l = R.legend({ field: fx('field-valid-l-shape') });
  assert.deepEqual(l.map((e) => e.label), ['Playable area', 'Parking lot', 'Tree', 'Fence or wall']);
  assert.equal(l[1].note, 'Cars. Stay out.');
  assert.deepEqual(R.legend({ field: fx('field-valid-rect') }).map((e) => e.label), ['Playable area']);
});

function assertSafe(v, needles, skipAttrs) {
  skipAttrs = skipAttrs || [];
  const attrOk = new Set(R.ATTRS);
  const tagOk = new Set(R.TAGS);
  const texts = [];
  R.walk(v, (x) => {
    assert.ok(tagOk.has(x.tag), 'tag ' + x.tag);
    for (const [k, val] of Object.entries(x.attrs || {})) {
      if (val === undefined) continue;
      assert.ok(attrOk.has(k), 'attribute ' + k);
      if (skipAttrs.includes(k)) continue;
      for (const nd of needles) assert.ok(!String(val).includes(nd), 'attribute ' + k + ' carries ' + nd);
    }
    if (x.text !== null) texts.push(x.text);
  });
  return texts;
}

test('hostile label and no-go text appears only as text', () => {
  const doc = fx('field-label-script-text');
  const texts = assertSafe(R.render({ field: doc }), ['<script>', '<svg', 'onload', 'onerror', '"><']);
  assert.ok(texts.includes('<script>alert(1)</script>'));
  assert.ok(texts.includes('"><svg onload=alert(1)>'));
  // The same through the print palette and the edit mode.
  assertSafe(R.render({ field: doc }, { palette: 'print' }), ['<script>']);
  assertSafe(R.render({ field: doc }, { mode: 'edit', selection: new Set(['n1', 'l1']) }), ['<script>']);
});

test('a hostile document cannot smuggle markup through ids, types or sizes', () => {
  const doc = JSON.parse(JSON.stringify(fx('field-valid-l-shape')));
  doc.layers[1].elements[0].type = '" onload="x';
  doc.layers[1].elements[0].id = '"><script>';
  doc.layers[1].elements[1].name = '"><img src=x onerror=alert(1)>';
  doc.labels[0].size = '"><script>';
  doc.labels[0].id = 'l1" onclick="x';
  doc.nogo[0].id = 'n1"><b>';
  doc.layers[1].elements[0].shape = { kind: 'point', x: '1"><b>', y: 2 };
  const v = R.render({ field: doc });
  // aria-label is a value set through setAttribute (never parsed as markup), so it may carry a name verbatim.
  assertSafe(v, ['<script', '<b>', '"', '<img'], ['aria-label']);
  const classes = [];
  R.walk(v, (x) => { if (x.attrs && x.attrs['class']) classes.push(x.attrs['class']); });
  classes.forEach((c) => assert.match(c, /^[a-z0-9_ -]+$/, c));
});

test('grid off removes the grid; hidden layers remove their nodes', () => {
  const doc = fx('field-valid-l-shape');
  const withGrid = nodes(R.render({ field: doc }));
  assert.ok(withGrid.some((x) => /bgm-gridgroup/.test(x.attrs['class'] || '')));
  const noGrid = nodes(R.render({ field: doc }, { showGrid: false }));
  assert.ok(!noGrid.some((x) => /bgm-grid/.test(x.attrs['class'] || '')));
  const mud = fx('field-valid-cells-and-rect');
  assert.ok(nodes(R.render({ field: mud })).some((x) => /bgm-t-mud/.test(x.attrs['class'] || '')));
  const hidden = nodes(R.render({ field: mud }, { layersHidden: new Set(['terrain']) }));
  assert.ok(!hidden.some((x) => /bgm-t-mud|bgm-t-water/.test(x.attrs['class'] || '')));
  assert.ok(hidden.some((x) => /bgm-t-road/.test(x.attrs['class'] || '')));
  const noLabels = nodes(R.render({ field: doc }, { showLabels: false }));
  assert.ok(!noLabels.some((x) => x.tag === 'text' && /bgm-label/.test(x.attrs['class'] || '')));
});

test('elements carry their id, a role and an accessible name', () => {
  const doc = fx('field-valid-l-shape');
  const el = nodes(R.render({ field: doc })).filter((x) => /\bbgm-el\b/.test(x.attrs['class'] || ''));
  assert.equal(el.length, 2);
  el.forEach((x) => { assert.equal(x.attrs.role, 'img'); assert.ok(x.attrs['aria-label']); assert.match(x.attrs['data-id'], /^e[0-9]+$/); });
  assert.equal(el.find((x) => x.attrs['data-id'] === 'e2').attrs['aria-label'], 'Chain fence');
  assert.equal(el.find((x) => x.attrs['data-id'] === 'e1').attrs['aria-label'], 'Tree', 'unnamed elements use the type name');
});

test('the print palette writes explicit colours and every pattern it uses exists', () => {
  const v = R.render({ field: fx('field-valid-cells-and-rect') }, { palette: 'print' });
  const all = nodes(v);
  const ids = new Set(all.filter((x) => x.attrs.id).map((x) => x.attrs.id));
  all.forEach((x) => {
    const m = /^url\(#(.+)\)$/.exec(String(x.attrs.fill || ''));
    if (m) assert.ok(ids.has(m[1]), 'pattern ' + m[1]);
    const mk = /^url\(#(.+)\)$/.exec(String(x.attrs['marker-end'] || ''));
    if (mk) assert.ok(ids.has(mk[1]));
    if (x.tag === 'use') assert.ok(ids.has(x.attrs.href.slice(1)), x.attrs.href);
  });
  const play = all.find((x) => /bgm-playable/.test(x.attrs['class'] || ''));
  assert.equal(play.attrs.fill, '#f8fbf2');
  assert.ok(/bgm-print/.test(v.attrs['class']));
  const screen = R.render({ field: fx('field-valid-cells-and-rect') });
  assert.equal(nodes(screen).find((x) => /bgm-playable/.test(x.attrs['class'] || '')).attrs.fill, undefined, 'screen colours come from the stylesheet');
});

test('viewBox covers the canvas plus the label margin, or just the content when cropped', () => {
  const doc = fx('field-valid-rect');
  assert.equal(R.render({ field: doc }).attrs.viewBox, '-10 -10 40 34');
  const crop = R.viewBoxFor(doc, { crop: true });
  assert.ok(crop[2] < 40 && crop[2] >= 16);
  assert.equal(R.render({ field: doc }, { crop: true }).attrs.viewBox.split(' ').length, 4);
});

test('a polygon is drawn as it was drawn on every surface; a rect keeps its handles in edit mode', () => {
  const doc = fx('field-valid-polygon-terrain');
  assert.ok(nodes(R.render({ field: doc }, { mode: 'edit' })).some((x) => x.tag === 'polygon'));
  const pts = (o) => nodes(R.render({ field: doc }, o)).filter((x) => x.tag === 'polygon').map((x) => x.attrs.points);
  assert.deepEqual(pts({ mode: 'view' }), pts({ mode: 'edit' }), 'the published map is not a stair-stepped copy');
  assert.deepEqual(pts({ mode: 'export', palette: 'print' }), pts({ mode: 'edit' }));
  const rect = fx('field-valid-cells-and-rect');
  assert.ok(nodes(R.render({ field: rect }, { mode: 'edit' })).some((x) => x.tag === 'rect' && /bgm-t-water/.test(x.attrs['class'])));
});

test('ghosts and selection draw overlays in edit mode', () => {
  const doc = fx('field-valid-l-shape');
  const v = R.render({ field: doc }, { mode: 'edit', selection: new Set(['e2']), ui: { ghost: [{ type: 'cells', cells: [[3, 3], [4, 3]] }, { type: 'measure', a: [1, 1], b: [4, 5], text: '25 ft' }, { type: 'ring', cx: 5, cy: 5, r: 4, text: '20 ft' }] } });
  const ui = nodes(v).filter((x) => x.attrs && /bgm-ui/.test(x.attrs['class'] || ''));
  assert.equal(ui.length, 1);
  const kinds = nodes(ui[0]).map((x) => x.attrs['class'] || '');
  assert.ok(kinds.some((c) => /bgm-selframe/.test(c)));
  assert.ok(kinds.some((c) => /bgm-handle/.test(c)), 'a line shows its vertex handles');
  assert.ok(kinds.some((c) => /bgm-ghost/.test(c)));
  assert.ok(kinds.some((c) => /bgm-measure/.test(c)));
  assert.ok(kinds.some((c) => /bgm-ring/.test(c)));
  assertSafe(v, ['<script']);
});

// A tiny DOM, enough to check mount(): the whitelist is enforced when real nodes are made.
function fakeDocument() {
  const mk = (tag) => ({ tag, attrs: {}, kids: [], text: null,
    setAttribute(k, v) { this.attrs[k] = v; }, appendChild(c) { this.kids.push(c); }, set textContent(t) { this.text = t; }, get textContent() { return this.text; } });
  return { createElementNS: (ns, tag) => Object.assign(mk(tag), { ns }), createTextNode: () => mk('#text') };
}

test('mount builds only whitelisted tags and attributes and uses textContent for text', () => {
  const v = R.render({ field: fx('field-label-script-text') });
  // Slip in things a hostile tree might carry.
  v.children.push({ tag: 'script', attrs: { src: 'x' }, children: [], text: 'alert(1)' });
  v.children.push({ tag: 'g', attrs: { onclick: 'x', 'class': 'ok', href: 'javascript:alert(1)' }, children: [{ tag: 'use', attrs: { href: 'https://evil/x.svg#a' }, children: [], text: null }], text: null });
  const svg = R.mount(v, fakeDocument());
  let sawScript = false, sawOnclick = false, sawBadHref = false, sawText = false;
  (function walk(e) {
    if (e.tag === 'script') sawScript = true;
    if ('onclick' in e.attrs) sawOnclick = true;
    if (e.attrs.href && !R.HREF_RE.test(e.attrs.href)) sawBadHref = true;
    if (e.text === '<script>alert(1)</script>') sawText = true;
    e.kids.forEach(walk);
  })(svg);
  assert.deepEqual([sawScript, sawOnclick, sawBadHref, sawText], [false, false, false, true]);
  assert.equal(svg.ns, R.SVG_NS);
});

// ---- Parking lot (dynamic stall lines) and per-area terrain labels

function lotDoc(shape, extra) {
  const d = Core.newField(200, 100, 'rect');
  d.layers[0].elements.push(Object.assign({ id: 'e1', type: 'parking_lot', shape: shape, name: '', note: '' }, extra || {}));
  return d;
}
const lotLines = (v) => nodes(v).filter((x) => x.tag === 'path' && /\bbgm-lot-line\b/.test(x.attrs['class']));

test('a wide parking lot gets stall lines across it with a drive aisle between two stall rows', () => {
  const v = R.render({ field: lotDoc({ kind: 'rect', x: 4, y: 4, w: 20, h: 10 }) });
  const lines = lotLines(v);
  assert.equal(lines.length, 1);
  const d = lines[0].attrs.d;
  // 9 interior lines (every 2 cells), each in two runs (3 cells at each long edge) around the aisle
  assert.equal((d.match(/M/g) || []).length, 18, d);
  assert.ok(d.includes('M6 4.2V6.8'), d);
  assert.ok(d.includes('M6 11.2V13.8'), d);
  assert.ok(!/M6 7[^.]/.test(d) && !/M6 6\.[9]/.test(d), 'no line through the aisle');
});

test('a tall parking lot turns its stall lines the other way, and a shallow one is one row of stalls and a lane', () => {
  const tall = lotLines(R.render({ field: lotDoc({ kind: 'rect', x: 4, y: 4, w: 10, h: 20 }) }))[0].attrs.d;
  assert.ok(tall.includes('M4.2 6H6.8'), tall);
  const shallow = lotLines(R.render({ field: lotDoc({ kind: 'rect', x: 4, y: 4, w: 20, h: 6 }) }))[0].attrs.d;
  assert.ok(shallow.includes('M6 4.2V6.8'), shallow);
  assert.ok(!/V9/.test(shallow), 'one row of stalls and a drive lane, not stripes across the whole depth: ' + shallow);
});

test('stall lines are cut to the lot\'s own cells and the lot keeps its element identity', () => {
  const v = R.render({ field: lotDoc({ kind: 'cells', runs: [[4, 4, 8], [5, 4, 8]] }) });
  const g = nodes(v).filter((x) => x.tag === 'g' && x.attrs['data-id'] === 'e1');
  assert.equal(g.length, 1);
  assert.ok(/\bbgm-t-parking_lot\b/.test(g[0].attrs['class']));
  assert.equal(nodes(g[0]).filter((x) => x.attrs && x.attrs['data-id']).length, 1, 'only the group is selectable');
});

test('a lot too small for a stall line draws asphalt only', () => {
  assert.equal(lotLines(R.render({ field: lotDoc({ kind: 'rect', x: 4, y: 4, w: 2, h: 2 }) })).length, 0);
});

test('terrain labels are drawn only for areas that ask, with the type name standing in for no name', () => {
  const off = R.render({ field: lotDoc({ kind: 'rect', x: 4, y: 4, w: 20, h: 10 }) });
  assert.equal(nodes(off).filter((x) => /\bbgm-terrain-label\b/.test((x.attrs || {})['class'] || '')).length, 0);
  const on = R.render({ field: lotDoc({ kind: 'rect', x: 4, y: 4, w: 20, h: 10 }, { show_label: true }) });
  const t = nodes(on).filter((x) => x.tag === 'text' && /\bbgm-terrain-label\b/.test(x.attrs['class']));
  assert.equal(t.length, 1);
  assert.equal(t[0].text, 'Parking lot');
  const named = R.render({ field: lotDoc({ kind: 'rect', x: 4, y: 4, w: 20, h: 10 }, { show_label: true, name: 'Main lot' }) });
  assert.equal(nodes(named).filter((x) => x.tag === 'text' && /bgm-terrain-label/.test(x.attrs['class']))[0].text, 'Main lot');
  const hid = R.render({ field: lotDoc({ kind: 'rect', x: 4, y: 4, w: 20, h: 10 }, { show_label: true }) }, { showLabels: false });
  assert.equal(nodes(hid).filter((x) => /\bbgm-terrain-label\b/.test((x.attrs || {})['class'] || '')).length, 0);
});

test('show_label survives validation on terrain only, and a non-boolean is rejected', () => {
  const ok = Core.validateField(lotDoc({ kind: 'rect', x: 4, y: 4, w: 6, h: 6 }, { show_label: true }));
  assert.equal(ok.errors.length, 0, JSON.stringify(ok.errors));
  assert.equal(ok.clean.layers[0].elements[0].show_label, true);
  const bad = Core.validateField(lotDoc({ kind: 'rect', x: 4, y: 4, w: 6, h: 6 }, { show_label: 'yes' }));
  assert.ok(bad.errors.some((e) => e.code === 'bad_value'));
});

// ---- Coloured walls and cones

function featDoc(el) {
  const d = Core.newField(200, 100, 'rect');
  d.layers[1].elements.push(Object.assign({ id: 'e1', name: '', note: '' }, el));
  return d;
}

test('a coloured wall sits on a casing inside a group that keeps its identity; an uncoloured one is unchanged', () => {
  const plain = R.render({ field: featDoc({ type: 'wall', shape: { kind: 'line', points: [[4, 4], [12, 4]] } }) });
  assert.equal(nodes(plain).filter((x) => x.tag === 'path' && x.attrs['data-id'] === 'e1').length, 1);
  const col = R.render({ field: featDoc({ type: 'wall', color: 'white', shape: { kind: 'line', points: [[4, 4], [12, 4]] } }) });
  const g = nodes(col).filter((x) => x.tag === 'g' && x.attrs['data-id'] === 'e1');
  assert.equal(g.length, 1);
  assert.ok(/\bbgm-c-white\b/.test(g[0].attrs['class']));
  assert.deepEqual(g[0].children.map((c) => c.attrs['class']), ['bgm-wall-case bgm-c-white', 'bgm-wall-line']);
  const pr = R.render({ field: featDoc({ type: 'wall', color: 'red', shape: { kind: 'line', points: [[4, 4], [12, 4]] } }) }, { palette: 'print' });
  assert.equal(nodes(pr).filter((x) => x.attrs && x.attrs['class'] === 'bgm-wall-line')[0].attrs.stroke, '#d93025');
});

test('a cone sits in the centre or a corner of its square, and is orange with no colour chosen', () => {
  const at = (extra) => {
    const v = R.render({ field: featDoc(Object.assign({ type: 'cone', shape: { kind: 'point', x: 10, y: 6 } }, extra)) });
    return nodes(v).filter((x) => x.tag === 'g' && x.attrs['data-id'] === 'e1')[0];
  };
  assert.equal(at({}).attrs.transform, 'translate(10.5 6.5)');
  assert.equal(at({ anchor: 'nw' }).attrs.transform, 'translate(10.22 6.22)');
  assert.equal(at({ anchor: 'se' }).attrs.transform, 'translate(10.78 6.78)');
  assert.ok(/\bbgm-c-orange\b/.test(at({}).attrs['class']));
  assert.ok(/\bbgm-c-violet\b/.test(at({ color: 'violet' }).attrs['class']));
  const pr = R.render({ field: featDoc({ type: 'cone', color: 'pink', shape: { kind: 'point', x: 3, y: 3 } }) }, { palette: 'print' });
  assert.equal(nodes(pr).filter((x) => x.attrs && x.attrs['class'] === 'bgm-cone-part')[0].attrs.fill, '#f48fb1');
});

test('colour and anchor validate: eleven colours, cones only for anchors, bad values refused, centre not stored', () => {
  const ok = Core.validateField(featDoc({ type: 'cone', color: 'brown', anchor: 'ne', shape: { kind: 'point', x: 5, y: 5 } }));
  assert.equal(ok.errors.length, 0, JSON.stringify(ok.errors));
  assert.deepEqual([ok.clean.layers[1].elements[0].color, ok.clean.layers[1].elements[0].anchor], ['brown', 'ne']);
  const centre = Core.validateField(featDoc({ type: 'cone', anchor: 'c', shape: { kind: 'point', x: 5, y: 5 } }));
  assert.ok(!('anchor' in centre.clean.layers[1].elements[0]));
  assert.ok(Core.validateField(featDoc({ type: 'wall', color: 'chartreuse', shape: { kind: 'line', points: [[4, 4], [9, 4]] } })).errors.some((e) => e.code === 'bad_value'));
  assert.ok(Core.validateField(featDoc({ type: 'cone', anchor: 'middle', shape: { kind: 'point', x: 5, y: 5 } })).errors.some((e) => e.code === 'bad_value'));
  const tree = Core.validateField(featDoc({ type: 'tree', color: 'red', shape: { kind: 'point', x: 5, y: 5 } }));
  assert.ok(!('color' in tree.clean.layers[1].elements[0]), 'only walls and cones take a colour');
  assert.equal(Object.keys(Core.catalog().map_colors).length, 11);
});

test('stallRows fills the depth: a row on each long edge, back-to-back pairs between, aisles widening with spare depth', () => {
  const rows = (d) => R.stallRows(0, d);
  assert.deepEqual(rows(2), []);
  assert.deepEqual(rows(6), [[0, 3]]);
  assert.deepEqual(rows(8), [[0, 3]]);
  assert.deepEqual(rows(9), [[0, 3], [6, 9]]);
  assert.deepEqual(rows(10), [[0, 3], [7, 10]]);
  assert.deepEqual(rows(12), [[0, 3], [9, 12]]);
  assert.deepEqual(rows(14), [[0, 3], [8, 11], [11, 14]]);
  assert.deepEqual(rows(16), [[0, 3], [10, 13], [13, 16]]);
  assert.deepEqual(rows(20), [[0, 3], [7, 10], [10, 13], [17, 20]]);
  assert.deepEqual(rows(30), [[0, 3], [7, 10], [10, 13], [17, 20], [20, 23], [27, 30]]);
});

test('coneSnap picks the nearest of the centre and four corners, and the hover ghost draws all five with the chosen one on', () => {
  assert.deepEqual(Core.coneSnap(10.5, 6.5), { cx: 10, cy: 6, anchor: 'c', x: 10.5, y: 6.5 });
  assert.equal(Core.coneSnap(10.1, 6.1).anchor, 'nw');
  assert.equal(Core.coneSnap(10.9, 6.1).anchor, 'ne');
  assert.equal(Core.coneSnap(10.1, 6.9).anchor, 'sw');
  assert.equal(Core.coneSnap(10.95, 6.95).anchor, 'se');
  assert.equal(Core.coneSnap(10.35, 6.6).anchor, 'c');
  const g = R.renderUi({ field: Core.newField(200, 100, 'rect') }, { mode: 'edit', ui: { ghost: [{ type: 'snapdot', cx: 4, cy: 4, anchor: 'ne' }] } });
  const dots = nodes(g).filter((x) => x.tag === 'circle');
  assert.equal(dots.length, 5);
  assert.deepEqual(dots.filter((d) => /is-on/.test(d.attrs['class'])).map((d) => [d.attrs.cx, d.attrs.cy]), [[4.78, 4.22]]);
});

// ---- Other Space (translucent, label on by default, colour) and Other Object (icon, colour)

test('an Other Space is drawn in its colour and shows its label unless it is switched off', () => {
  const sp = (extra) => featDoc(Object.assign({ type: 'context_area', shape: { kind: 'rect', x: 4, y: 4, w: 8, h: 6 } }, extra));
  const labels = (d) => nodes(R.render({ field: d })).filter((x) => x.tag === 'text' && /bgm-terrain-label/.test(x.attrs['class']));
  assert.equal(labels(sp({})).length, 1);
  assert.equal(labels(sp({})) [0].text, 'Other Space');
  assert.equal(labels(sp({ name: 'Quad' }))[0].text, 'Quad');
  assert.equal(labels(sp({ show_label: false })).length, 0);
  const g = nodes(R.render({ field: sp({ color: 'gray' }) })).filter((x) => x.attrs && x.attrs['data-id'] === 'e1')[0];
  assert.ok(/\bbgm-c-gray\b/.test(g.attrs['class']));
  assert.equal(Core.validateField(sp({ color: 'gray', show_label: true })).clean.layers[1].elements[0].show_label, undefined);
  assert.equal(Core.validateField(sp({ show_label: false })).clean.layers[1].elements[0].show_label, false);
});

test('an Other Object with an icon draws the icon path at its square in its colour; a bad icon is refused', () => {
  const ob = (extra) => featDoc(Object.assign({ type: 'other', shape: { kind: 'point', x: 6, y: 7 } }, extra));
  const g = nodes(R.render({ field: ob({ icon: 'restroom', color: 'yellow' }) })).filter((x) => x.tag === 'g' && x.attrs['data-id'] === 'e1')[0];
  assert.ok(g, 'a group');
  assert.ok(/\bbgm-c-yellow\b/.test(g.attrs['class']));
  const [badge, icon] = g.children;
  assert.equal(badge.attrs['class'], 'bgm-obj-badge');
  assert.equal(badge.attrs.fill, Core.catalog().map_colors.yellow.hex);
  assert.equal(icon.attrs['class'], 'bgm-obj-icon');
  assert.equal(icon.attrs.d, R.icons.get('restroom').d);
  assert.equal(icon.attrs.fill, '#1a1a1a', 'dark on yellow');
  const blue = nodes(R.render({ field: ob({ icon: 'restroom', color: 'blue' }) })).filter((x) => x.attrs && x.attrs['class'] === 'bgm-obj-icon')[0];
  assert.equal(blue.attrs.fill, '#ffffff', 'white on blue');
  assert.ok(/^translate\(6\.5 7\.5\) scale\(/.test(g.attrs.transform), g.attrs.transform);
  const plain = nodes(R.render({ field: ob({}) })).filter((x) => x.attrs && x.attrs['data-id'] === 'e1')[0];
  assert.equal(plain.tag, 'g');
  assert.equal(plain.children[0].tag, 'use', 'no icon: the plain diamond glyph');
  assert.ok(Core.validateField(ob({ icon: 'skull' })).errors.some((e) => e.code === 'bad_value'));
});

test('the icon file and the catalogue name the same 29 icons', () => {
  const keys = R.icons.list.map((i) => i.key).sort();
  assert.equal(keys.length, 29);
  assert.deepEqual(Object.keys(Core.catalog().map_icons).sort(), keys);
  R.icons.list.forEach((i) => assert.ok(i.d.length > 40 && i.w > 0 && i.h > 0, i.key));
});

test('the new icons are in the file and the retired ones are gone', () => {
  ['children', 'person-shelter', 'plug', 'car', 'warehouse'].forEach((k) => assert.ok(R.icons.get(k), k));
  ['stopwatch', 'trophy', 'flag', 'dumbbell', 'football', 'volleyball'].forEach((k) => assert.equal(R.icons.get(k), null, k));
});

test('a print render does not change the shared cone shapes: a screen render after it has no fill on the cone parts', () => {
  const doc = featDoc({ type: 'cone', shape: { kind: 'point', x: 4, y: 4 } });
  R.render({ field: doc }, { palette: 'print' });
  const v = R.render({ field: doc }, { palette: 'screen' });
  const glyph = nodes(v).filter((x) => x.attrs && x.attrs.id === 'bgm-g-cone')[0];
  assert.ok(glyph && glyph.children.length === 2);
  glyph.children.forEach((c) => { assert.equal(c.attrs.fill, undefined); assert.equal(c.attrs.stroke, undefined); });
  nodes(v).filter((x) => x.attrs && x.attrs['class'] === 'bgm-cone-part').forEach((c) => assert.equal(c.attrs.fill, undefined));
});

test('idPrefix puts every defs id and every reference under the prefix, so two maps never share ids', () => {
  const doc = fx('field-valid-l-shape');
  const p1 = R.nextPrefix(), p2 = R.nextPrefix();
  assert.match(p1, /^bgm-p\d+-$/);
  assert.notEqual(p1, p2);
  const ids = (v) => { const d = new Set(), u = new Set(); nodes(v).forEach((x) => {
    if (x.attrs.id) d.add(x.attrs.id);
    Object.values(x.attrs).forEach((val) => { String(val).replace(/url\(#([^)]+)\)/g, (_, i) => { u.add(i); return ''; }); });
    if (x.attrs.href) u.add(String(x.attrs.href).slice(1));
  }); return { d, u }; };
  const a = ids(R.render({ field: doc }, { idPrefix: p1 })), b = ids(R.render({ field: doc }, { idPrefix: p2 }));
  a.d.forEach((i) => assert.ok(i.startsWith(p1), i));
  a.u.forEach((i) => { assert.ok(i.startsWith(p1), i); assert.ok(a.d.has(i), 'defined: ' + i); });
  a.d.forEach((i) => assert.ok(!b.d.has(i)));
  assert.ok(R.HREF_RE.test('#' + p1 + 'g-tree'));
  const def = ids(R.render({ field: doc }));
  def.d.forEach((i) => assert.ok(i.startsWith('bgm-') && !/^bgm-p\d/.test(i), i));
  const bad = ids(R.render({ field: doc }, { idPrefix: 'evil"><x' }));
  bad.d.forEach((i) => assert.ok(i.startsWith('bgm-') && !/[^a-z0-9_-]/.test(i), 'a bad prefix falls back: ' + i));
});

test('the map root can point at its legend with aria-describedby', () => {
  const doc = fx('field-valid-l-shape');
  assert.equal(R.render({ field: doc }, { describedBy: 'bgm-legend' }).attrs['aria-describedby'], 'bgm-legend');
  assert.equal(R.render({ field: doc }, { describedBy: 'x" onload="y' }).attrs['aria-describedby'], undefined);
  assert.equal(R.render({ field: doc }).attrs['aria-describedby'], undefined);
});

test('legend: Other Objects are one row per icon, Other Spaces one per colour and name, hazards one each', () => {
  const doc = JSON.parse(JSON.stringify(fx('field-valid-l-shape')));
  const feat = doc.layers.filter((l) => l.id === 'features')[0];
  feat.elements.push({ id: 'e91', type: 'other', icon: 'restroom', color: 'blue', shape: { kind: 'point', x: 3, y: 3 } },
    { id: 'e92', type: 'other', icon: 'kit-medical', color: 'red', shape: { kind: 'point', x: 4, y: 3 } },
    { id: 'e93', type: 'other', icon: 'restroom', color: 'blue', shape: { kind: 'point', x: 5, y: 3 } },
    { id: 'e94', type: 'context_area', name: 'Picnic lawn', color: 'green', shape: { kind: 'rect', x: 3, y: 8, w: 3, h: 2 } },
    { id: 'e95', type: 'context_area', name: 'Picnic lawn', color: 'green', shape: { kind: 'rect', x: 8, y: 8, w: 3, h: 2 } },
    { id: 'e96', type: 'context_area', name: 'Quad', color: 'orange', shape: { kind: 'rect', x: 12, y: 8, w: 3, h: 2 } },
    { id: 'e97', type: 'hazard', name: 'Creek bank', note: '6 ft drop', shape: { kind: 'point', x: 6, y: 3 } },
    { id: 'e98', type: 'hazard', shape: { kind: 'point', x: 7, y: 3 } });
  const clean = Core.validateField(doc).clean;
  assert.ok(clean, 'the doc is valid');
  const lg = R.legend({ field: clean });
  const rows = (re) => lg.filter((e) => re.test(e.key));
  const icons = rows(/^icon:/);
  assert.deepEqual(icons.map((e) => e.label).sort(), ['First aid', 'Restrooms']);
  assert.equal(icons.filter((e) => e.swatch.key === 'restroom')[0].swatch.hex, Core.catalog().map_colors.blue.hex);
  assert.equal(icons[0].swatch.shape, 'icon');
  assert.deepEqual(rows(/^space:/).map((e) => e.label).sort(), ['Picnic lawn', 'Quad']);
  const hz = rows(/^hazard:/);
  assert.deepEqual(hz.map((e) => e.label), ['Creek bank', 'Hazard']);
  assert.equal(hz[0].note, '6 ft drop');
  assert.ok(!lg.some((e) => e.label === 'Other Object'), 'no merged Other Object row');
});

test('layoutLegend: a base adds its no-go notes first, then hazards and terrain; walls and cones are keyed by colour', () => {
  const base = JSON.parse(JSON.stringify(Core.validateField(fx('field-valid-l-shape')).clean));
  base.layers.filter((l) => l.id === 'terrain')[0].elements.push({ id: 'e90', type: 'water', shape: { kind: 'rect', x: 3, y: 9, w: 4, h: 3 } });
  base.layers.filter((l) => l.id === 'features')[0].elements.push({ id: 'e91', type: 'hazard', name: 'Creek bank', note: '6 ft drop', shape: { kind: 'point', x: 3, y: 3 } });
  const L = { schema: 1, kind: 'layout', cell_ft: 5, grid: base.grid, base: 7, playable: null, labels: [], annotations: [], layers: [
    { id: 'zones', elements: [] }, { id: 'markers', elements: [] },
    { id: 'structures', elements: [
      { id: 's1', type: 'wall', color: 'red', name: 'Red wall: no crossing', shape: { kind: 'line', points: [[2, 2], [8, 2]] } },
      { id: 's2', type: 'wall', color: 'blue', shape: { kind: 'line', points: [[2, 4], [8, 4]] } },
      { id: 's3', type: 'wall', color: 'blue', shape: { kind: 'line', points: [[2, 5], [8, 5]] } },
      { id: 's4', type: 'cone', color: 'red', shape: { kind: 'point', x: 5, y: 5 } },
      { id: 's5', type: 'wall', shape: { kind: 'line', points: [[2, 7], [8, 7]] } }] }] };
  const lg = R.layoutLegend({ layout: L, base, game: {} });
  assert.equal(lg[0].swatch.type, 'nogo');
  assert.equal(lg[0].label, 'Parking lot');
  assert.equal(lg[0].note, 'Cars. Stay out.');
  assert.ok(lg.some((e) => e.label === 'Creek bank' && e.note === '6 ft drop'));
  assert.ok(lg.some((e) => e.swatch.type === 'terrain'), 'a terrain row');
  const walls = lg.filter((e) => e.swatch.shape === 'line');
  assert.deepEqual(walls.map((e) => e.label), ['Red wall: no crossing', 'Wall (blue)', 'Wall']);
  assert.equal(walls[0].swatch.stroke, Core.catalog().map_colors.red.hex);
  assert.equal(walls[1].swatch.stroke, Core.catalog().map_colors.blue.hex);
  const cone = lg.filter((e) => e.swatch.shape === 'cone')[0];
  assert.ok(cone && cone.label === 'Cone (red)' && cone.swatch.fill === Core.catalog().map_colors.red.hex);
  assert.ok(!lg.some((e) => e.swatch.shape === 'line' && e.label.indexOf('Cone') === 0), 'no cone drawn as a dark line');
});

test('summary: area, counts, and where a team starts', () => {
  const doc = fx('field-valid-l-shape');
  const s = R.summary({ field: Core.validateField(doc).clean });
  assert.match(s, /^Playable area [\d,]+ sq ft; \d+ trees?, \d+ buildings?, \d+ no-go zones?$/);
  const fxl = JSON.parse(fs.readFileSync(path.join(dir, 'layout-valid-ctf-on-base.json'), 'utf8'));
  const base = Core.validateField(JSON.parse(fs.readFileSync(path.join(dir, fxl.base + '.json'), 'utf8')).doc).clean;
  const L = Core.validateLayout(fxl.doc, base, fxl.refs).clean;
  const t = R.summary({ layout: L, base, game: { teams: { 1: { name: 'Red' }, 2: { name: 'Blue' } } } });
  assert.match(t, /Red starts (north|south|east|west|the middle)/);
  assert.match(t, /Blue starts /);
});

test('field legend: walls and cones of different colours are separate rows, with the colour as the swatch', () => {
  const doc = JSON.parse(JSON.stringify(fx('field-valid-l-shape')));
  const feat = doc.layers.filter((l) => l.id === 'features')[0];
  feat.elements.push({ id: 'e81', type: 'wall', color: 'red', shape: { kind: 'line', points: [[3, 3], [6, 3]] } },
    { id: 'e82', type: 'wall', color: 'blue', shape: { kind: 'line', points: [[3, 5], [6, 5]] } },
    { id: 'e83', type: 'cone', color: 'red', shape: { kind: 'point', x: 8, y: 3 } },
    { id: 'e84', type: 'cone', color: 'blue', shape: { kind: 'point', x: 9, y: 3 } },
    { id: 'e85', type: 'cone', color: 'blue', shape: { kind: 'point', x: 10, y: 3 } });
  const clean = Core.validateField(doc).clean;
  assert.ok(clean);
  const lg = R.legend({ field: clean });
  const walls = lg.filter((e) => e.swatch.key === 'wall'), cones = lg.filter((e) => e.swatch.key === 'cone');
  assert.equal(walls.length, 2);
  assert.equal(cones.length, 2);
  assert.deepEqual(walls.map((e) => e.swatch.hex).sort(), [Core.catalog().map_colors.blue.hex, Core.catalog().map_colors.red.hex].sort());
  assert.notEqual(walls[0].label, walls[1].label);
});

// ---- What the map review changed
test('print dashes and widths are pixels, not cells: no line has a dash or a gap under a tenth of a pixel, or a hairline stroke', () => {
  Object.keys(R.PRINT.line).forEach((k) => {
    const l = R.PRINT.line[k];
    assert.ok(l.w >= 1.5, k + ' is ' + l.w + ' px');
    if (l.dash) assert.ok(Math.max(...l.dash.split(' ').map(Number)) >= 3, k + ' has gaps that show: ' + l.dash);
  });
  const doc = featDoc({ type: 'gate', shape: { kind: 'line', points: [[1, 1], [6, 1]] } });
  const gate = nodes(R.render({ field: doc }, { palette: 'print' })).find((x) => x.attrs && x.attrs['data-id'] === 'e1');
  assert.equal(gate.attrs['stroke-linecap'], 'butt', 'a round cap would close the gaps');
});

test('a road is an open line: every stroke says fill none, so a bend never fills in', () => {
  const doc = featDoc({ type: 'road', shape: { kind: 'line', points: [[1, 1], [6, 1], [6, 8]] } });
  const g = nodes(R.render({ field: doc })).find((x) => x.attrs && x.attrs['data-id'] === 'e1');
  assert.equal(g.tag, 'g');
  assert.equal(g.children.length, 3);
  g.children.forEach((c) => assert.equal(c.attrs.fill, 'none'));
});

test('an area name is centred on its cells, shrinks to fit, and turns on its side in a tall strip', () => {
  const terr = (shape, name) => { const d = featDoc({ type: 'tree', shape: { kind: 'point', x: 0, y: 0 } }); d.layers.find((l) => l.id === 'terrain').elements.push({ id: 'e9', type: 'woods', name, note: '', show_label: true, shape }); return d; };
  const label = (d) => nodes(R.render({ field: d })).find((x) => x.attrs && x.attrs['class'] === 'bgm-terrain-label');
  const wide = label(terr({ kind: 'rect', x: 2, y: 2, w: 10, h: 4 }, 'Woods'));
  assert.deepEqual([wide.attrs.x, wide.attrs.y, wide.attrs['font-size'], wide.attrs.transform], [7, 4, 1.2, undefined]);
  const strip = label(terr({ kind: 'rect', x: 2, y: 2, w: 2, h: 10 }, 'Northern woods'));
  assert.match(strip.attrs.transform, /^rotate\(-90 3 7\)$/);
  assert.ok(strip.attrs['font-size'] >= 0.6);
});

test('the compass stays off the map: beside the grid, or on the strip under a cropped map; its N is never upside down', () => {
  const doc = fx('field-valid-rect');
  [0, 90, 180].forEach((north) => {
    doc.north = north;
    [false, true].forEach((crop) => {
      const v = R.render({ field: doc }, { crop }), vb = v.attrs.viewBox.split(' ').map(Number);
      const g = nodes(v).find((x) => x.attrs && x.attrs['class'] === 'bgm-north'), [, x, y] = /translate\((\S+) (\S+)\)/.exec(g.attrs.transform).map(Number);
      const b = R.contentBounds(doc, 0, null, true);
      if (crop) assert.ok(y - 2.35 >= b[3] - 5 - 1e-9, 'below everything drawn'); else assert.ok(x - 1.3 >= doc.grid.w, 'right of the grid');
      assert.ok(x + 2.35 <= vb[0] + vb[2] && y + 2.35 <= vb[1] + vb[3], 'inside the picture');
      assert.equal(g.children.find((c) => c.tag === 'text').attrs.transform, undefined);
    });
  });
});

test('a legend swatch is drawn with the map pieces: every id it points at is one the renderer defines', () => {
  const ids = new Set(nodes(R.render({ field: fx('field-valid-rect') }, { palette: 'print' })).filter((x) => x.attrs && x.attrs.id).map((x) => x.attrs.id));
  const rows = Object.keys(Core.catalog().field_types.terrain).map((key) => ({ type: 'terrain', key, shape: 'rect' }))
    .concat(['tree', 'bench', 'gate', 'hazard', 'other', 'cone'].map((key) => ({ type: 'feature', key, shape: 'point' })), [{ type: 'nogo' }, { type: 'color', shape: 'area', fill: 'url(#bgm-pat-dead)', stroke: '#555555' }]);
  rows.forEach((sw) => {
    const refs = nodes(R.swatchNode(sw, 0, 0, 'bgm-')).map((x) => (x.attrs.href || (/^url\((#.+)\)$/.exec(x.attrs.fill || '') || [])[1] || '')).filter(Boolean);
    assert.ok(refs.length, JSON.stringify(sw));
    refs.forEach((r) => assert.ok(ids.has(r.slice(1)), r));
  });
});

const SHAPES = { point: { kind: 'point', x: 3, y: 3 }, line: { kind: 'line', points: [[2, 2], [7, 2], [7, 6]] }, rect: { kind: 'rect', x: 2, y: 2, w: 4, h: 3 }, cells: { kind: 'cells', runs: [[2, 2, 5], [3, 2, 4]] }, polygon: { kind: 'polygon', points: [[2, 2], [8, 2], [5, 7]] } };

test('every type in every shape it allows draws something, with its own colours in print and a fill rule on screen for its areas', () => {
  const css = fs.readFileSync(path.join(__dirname, '..', '..', 'orkui', 'template', 'default', 'style', 'battlegame-map.css'), 'utf8');
  const types = Core.catalog().field_types;
  const fresh = () => featDoc({ type: 'tree', shape: SHAPES.point });
  Object.keys(types).forEach((layer) => Object.keys(types[layer]).forEach((type) => types[layer][type].shapes.forEach((shape) => {
    const doc = fresh(), what = layer + ' ' + type + ' ' + shape;
    doc.layers.forEach((l) => { l.elements = l.id === layer ? [{ id: 'e7', type, name: '', note: '', shape: SHAPES[shape] }] : []; });
    const el = nodes(R.render({ field: doc }, { palette: 'print' })).find((x) => x.attrs && x.attrs['data-id'] === 'e7');
    assert.ok(el, what);
    const drawn = nodes(el).filter((x) => x.tag !== 'g');
    assert.ok(drawn.length, what);
    drawn.filter((x) => x.tag !== 'use').forEach((x) => assert.ok(x.attrs.fill && (x.attrs.fill !== 'none' || x.attrs.stroke) && x.attrs.d !== '', what + ' has its colours'));
    // An SVG area with no fill at all is painted black.
    if (layer === 'features' && ['rect', 'cells', 'polygon'].includes(shape)) assert.match(css, new RegExp('^\\.bgm-t-' + type + ' \\{ fill: ', 'm'), what);
  })));
});

test('a layout gate placed as a point draws the gate glyph', () => {
  const doc = { schema: 1, kind: 'layout', grid: { w: 20, h: 14 }, playable: null, layers: [{ id: 'zones', elements: [] }, { id: 'structures', elements: [{ id: 's1', type: 'gate', name: '', note: '', shape: SHAPES.point }] }, { id: 'markers', elements: [] }], labels: [], annotations: [] };
  const el = nodes(R.render({ layout: doc, base: null, game: {} })).find((x) => x.attrs && x.attrs['data-id'] === 's1');
  assert.equal(el.children[0].attrs.href, '#bgm-g-gate');
});
