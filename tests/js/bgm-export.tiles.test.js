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

test('tile vnodes carry the page caption and a size in inches', () => {
  const doc = { schema: 1, kind: 'field', cell_ft: 5, grid: { w: 48, h: 32 }, north: 0, playable: [[2, 2, 40]], nogo: [], layers: [], labels: [] };
  const v = X.tileVnodes({ field: doc }, 20);
  assert.equal(v.length, 2);
  assert.equal(v[0].attrs['data-inches-w'], 7.5);
  assert.equal(v[1].attrs['data-inches-w'], 4.75);
  assert.match(X.toSvgString(v[1]), /Page 2, 1 of 2 x 1\. 1 in = 20 ft/);
});
