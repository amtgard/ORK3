const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
const X = require('../../orkui/template/default/script/battlegame-map/bgm-export.js');
C.configure(JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', 'catalog-map.json'), 'utf8')));

test('a grid that fits one sheet is one tile', () => {
  assert.deepEqual(X.tiles(20, 14, 20), [{ col: 0, row: 0, x: 0, y: 0, w: 20, h: 14 }]);
});

test('48 x 32 cells at 1 in = 20 ft: a sheet shows 30 x 40 cells, tiles overlap by one cell', () => {
  // 240 x 160 ft = 12 x 8 in: two sheets across, one down.
  assert.deepEqual(X.tiles(48, 32, 20), [
    { col: 0, row: 0, x: 0, y: 0, w: 30, h: 32 },
    { col: 1, row: 0, x: 29, y: 0, w: 19, h: 32 }
  ]);
});

test('48 x 32 cells at 1 in = 10 ft: 15 x 20 cells a sheet, 0.5 cell overlap, 4 x 2 sheets covering every cell', () => {
  const t = X.tiles(48, 32, 10);
  assert.equal(t.length, 8);
  assert.deepEqual([t[0].x, t[0].w, t[1].x, t[2].x, t[3].x, t[3].w], [0, 15, 14.5, 29, 43.5, 4.5]);
  assert.deepEqual([t[0].y, t[0].h, t[4].y, t[4].h], [0, 20, 19.5, 12.5]);
});

test('every cell is covered, tiles never exceed a sheet, and the last tile ends at the grid edge', () => {
  for (const [w, h, f] of [[48, 32, 10], [120, 120, 40], [30, 41, 20], [7, 9, 5]]) {
    const t = X.tiles(w, h, f);
    const pw = 7.5 * f / 5, ph = 10 * f / 5;
    let maxX = 0, maxY = 0;
    t.forEach((q) => { assert.ok(q.w <= pw + 1e-9 && q.h <= ph + 1e-9); maxX = Math.max(maxX, q.x + q.w); maxY = Math.max(maxY, q.y + q.h); });
    assert.ok(Math.abs(maxX - w) < 1e-6 && Math.abs(maxY - h) < 1e-6, [w, h, f].join());
    for (let x = 0; x < w; x += 1) assert.ok(t.some((q) => q.x <= x + 1e-9 && x < q.x + q.w - 1e-9 + 1e-6), 'column ' + x);
  }
});

const walk = (v, f) => { f(v); (v.children || []).forEach((c) => walk(c, f)); };
const smallDoc = () => ({ schema: 1, kind: 'field', cell_ft: 5, grid: { w: 48, h: 32 }, north: 90, playable: [[2, 2, 40]], nogo: [{ id: 'n1', name: 'Creek', note: 'Steep bank, stay back', runs: [[10, 10, 12]] }], layers: [{ id: 'terrain', elements: [] }, { id: 'features', elements: [] }], labels: [] });

test('tile vnodes carry the page caption and a size in inches, then a legend sheet', () => {
  const v = X.tileVnodes({ field: smallDoc() }, 20);
  assert.equal(v.length, 3, 'two map tiles and the legend sheet');
  assert.equal(v[0].attrs['data-inches-w'], 7.5);
  assert.equal(v[1].attrs['data-inches-w'], 4.75);
  assert.match(X.toSvgString(v[1]), /Page 2, 1 of 2 x 1\. 1 in = 20 ft/);
  assert.equal(X.tileCount({ field: smallDoc() }, 20), 3);
  assert.equal(X.tileCount({ field: smallDoc() }, 5), X.tiles(48, 32, 5).length + 1);
  assert.equal(X.trueScaleLabel({ field: smallDoc() }, 20), 'Print true scale, 1 in = 20 ft (3 pages)');
});

test('every map tile has a 1-inch check bar, a north arrow turned by the field north, and no screen classes after stripClasses', () => {
  const v = X.tileVnodes({ field: smallDoc() }, 20);
  const cell = 5, inch = 20 / cell;
  v.slice(0, 2).forEach((t) => {
    const svg = X.toSvgString(t);
    assert.ok(svg.includes('1 in = 20 ft: measure this, should be 1 in'));
    let bar = null, arrow = null;
    walk(t, (n) => {
      if (n.tag === 'g' && /scale\(/.test(n.attrs.transform || '') && n.children.some((c) => c.tag === 'path' && c.attrs.d === 'M0 -0.25L0.1 0.12L0 0.06L-0.1 0.12Z')) arrow = n;
      if (n.tag === 'g' && /scale\(/.test(n.attrs.transform || '') && n.children.some((c) => c.tag === 'path' && /^M0 0H1/.test(c.attrs.d))) bar = n;
    });
    assert.ok(bar, 'a check bar');
    assert.match(bar.attrs.transform, new RegExp('scale\\(' + inch + '\\)'), 'scaled so the unit-long bar is exactly one inch');
    assert.ok(arrow && /rotate\(90\)/.test(arrow.attrs.transform), 'north arrow rotated by doc.north');
  });
});

test('the legend sheet lists the no-go zone with its safety note and tells the printer to use 100%', () => {
  const v = X.tileVnodes({ field: smallDoc() }, 20);
  const last = v[v.length - 1], svg = X.toSvgString(last);
  assert.ok(svg.includes('Creek') && svg.includes('Steep bank, stay back'));
  assert.ok(/Actual size/.test(svg));
  assert.equal(last.attrs['data-inches-w'], 7.5);
  assert.ok(last.attrs['data-inches-h'] <= 10);
});

test('printing: a second call while one is pending is ignored, stale sheets are removed, afterprint cleans up', () => {
  const made = [];
  const mk = (tag) => ({ tag, children: [], attrs: {}, parentNode: null, className: '', style: {},
    setAttribute(k, v) { this.attrs[k] = v; }, getAttribute(k) { return this.attrs[k] === undefined ? null : this.attrs[k]; }, removeAttribute(k) { delete this.attrs[k]; },
    appendChild(c) { c.parentNode = this; this.children.push(c); return c; }, removeChild(c) { this.children = this.children.filter((x) => x !== c); c.parentNode = null; },
    set textContent(t) { this.text = t; } });
  const body = mk('body'), listeners = {}, classes = new Set();
  const stale = mk('div'); stale.className = 'bgm-print-sheet'; body.appendChild(stale);
  let printed = 0;
  global.document = { createElement: mk, createElementNS: (ns, t) => mk(t), createTextNode: () => mk('#text'), body,
    documentElement: { classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c) } },
    querySelectorAll: () => body.children.filter((c) => /bgm-print-sheet/.test(c.className)) };
  global.window = { addEventListener: (e, f) => { listeners[e] = f; }, removeEventListener: (e) => { delete listeners[e]; }, print: () => { printed++; } };
  try {
    const input = { field: smallDoc() };
    X.print(input);
    X.print(input);
    assert.equal(printed, 1, 'the double tap printed once');
    assert.ok(!body.children.includes(stale), 'the stale sheet is gone');
    assert.equal(body.children.length, 1);
    assert.ok(classes.has('bgm-printing'));
    listeners.afterprint();
    assert.equal(body.children.length, 0);
    assert.ok(!classes.has('bgm-printing'));
    X.print(input);
    assert.equal(printed, 2, 'a new print is allowed after afterprint');
    listeners.afterprint();
  } finally { delete global.document; delete global.window; }
});

test('a long legend runs onto more sheets: no sheet is taller than a page and every no-go note is kept', () => {
  const doc = smallDoc();
  for (let i = 0; i < 60; i++) {
    const feat = doc.layers.filter((l) => l.id === 'features')[0];
    feat.elements.push({ id: 'h' + i, type: 'hazard', name: 'Hazard number ' + i, note: 'Keep well clear of hazard ' + i + ' because the ground is soft and uneven here.', shape: { kind: 'point', x: 1 + (i % 20), y: 1 } });
  }
  const input = { field: doc };
  const v = X.tileVnodes(input, 20), tilesOnly = X.tiles(doc.grid.w, doc.grid.h, 20).length;
  const sheets = v.slice(tilesOnly);
  assert.ok(sheets.length > 1, 'more than one legend sheet');
  assert.equal(X.tileCount(input, 20), v.length);
  sheets.forEach((s) => assert.ok(s.attrs['data-inches-h'] <= 10 + 1e-9, 'a sheet fits a page'));
  const all = sheets.map((s) => X.toSvgString(s)).join('');
  assert.ok(all.includes('Hazard number 0') && all.includes('Hazard number 59'));
  // A note wraps to its column, so read the lines back as one run of text.
  const words = [];
  sheets.forEach((s) => walk(s, (n) => { if (n.tag === 'text' && n.text) words.push(n.text); }));
  assert.ok(words.join(' ').includes('hazard 59 because the ground is soft and uneven here.'), 'the last note is present');
  sheets.forEach((s) => assert.ok(/Actual size/.test(X.toSvgString(s))));
});

test('a legend is set in columns, and a long name or note wraps inside its own column', () => {
  const doc = smallDoc();
  doc.nogo[0].name = 'The steep northern creek bank behind the old maintenance shed';
  doc.nogo[0].note = 'Loose stones and a six foot drop, so stay on the field side of the cones at all times.';
  const feat = doc.layers.find((l) => l.id === 'features');
  ['tree', 'bench', 'gate', 'other', 'hazard'].forEach((t, i) => feat.elements.push({ id: 'e' + (i + 1), type: t, name: '', note: '', shape: { kind: 'point', x: 4 + i, y: 4 } }));
  const v = X.exportVnode({ field: doc, id: 1, version: 1, name: 'Creek' });
  const legend = v.children.find((c) => c.attrs['class'] === 'bgm-legend');
  const texts = legend.children.filter((c) => c.tag === 'text');
  const lefts = [...new Set(texts.map((t) => t.attrs.x))].sort((a, b) => a - b);
  assert.ok(lefts.length >= 2, 'more than one column: ' + lefts);
  const vb = v.attrs.viewBox.split(' ').map(Number);
  texts.forEach((t) => {
    const next = lefts.find((x) => x > t.attrs.x) || vb[0] + vb[2] + 2.7;
    assert.ok(t.attrs.x + t.text.length * t.attrs['font-size'] * 0.54 <= next - 2, 'fits its column: ' + t.text);
    assert.ok(t.attrs.y < vb[1] + vb[3], 'inside the sheet: ' + t.text);
  });
});
