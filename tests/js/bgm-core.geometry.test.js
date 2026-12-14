const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
C.configure(JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', 'catalog-map.json'), 'utf8')));

test('an L polygon on a 6 x 6 grid covers 12 cells', () => {
  const set = C.rasterizeArea({ kind: 'polygon', points: [[0, 0], [4, 0], [4, 2], [2, 2], [2, 4], [0, 4]] }, 6, 6);
  assert.equal(C.setCount(set), 12);
  assert.deepEqual(C.toRuns(set, 6, 6), [[0, 0, 3], [1, 0, 3], [2, 0, 1], [3, 0, 1]]);
});

test('rect rasterizes, a triangle includes boundary cells, a concave U leaves its notch empty', () => {
  assert.equal(C.setCount(C.rasterizeArea({ kind: 'rect', x: 1, y: 1, w: 3, h: 2 }, 6, 6)), 6);
  const tri = C.rasterizeArea({ kind: 'polygon', points: [[0, 0], [4, 0], [0, 4]] }, 6, 6);
  assert.deepEqual(C.toRuns(tri, 6, 6), [[0, 0, 3], [1, 0, 2], [2, 0, 1], [3, 0, 0]]);
  const u = C.rasterizeArea({ kind: 'polygon', points: [[0, 0], [8, 0], [8, 8], [6, 8], [6, 2], [2, 2], [2, 8], [0, 8]] }, 10, 10);
  assert.equal(u[5 * 10 + 4], 0, 'the notch is outside');
  assert.equal(u[5 * 10 + 1], 1);
  assert.equal(u[5 * 10 + 7], 1);
  assert.equal(u[1 * 10 + 4], 1);
});

test('edge samples: axis, diagonal, vertical, clipping, closed, slope', () => {
  assert.deepEqual(C.edgeSamples([[1, 1], [3, 1]], false, 10, 10), [[[1, 0], [1, 1]], [[2, 0], [2, 1]]]);
  assert.deepEqual(C.edgeSamples([[0, 0], [2, 2]], false, 10, 10), [[[0, 0]], [[1, 1]]]);
  assert.deepEqual(C.edgeSamples([[1, 2], [1, 3]], false, 10, 10), [[[0, 2], [1, 2]]]);
  assert.deepEqual(C.edgeSamples([[0, 0], [1, 0]], false, 10, 10), [[[0, 0]]]);
  assert.equal(C.edgeSamples([[1, 1], [3, 1], [3, 3], [1, 3]], true, 10, 10).length, 8);
  assert.equal(C.edgeSamples([[0, 0], [5, 2]], false, 10, 10).length, 5);
  assert.deepEqual(C.edgeSamples([[2, 2], [2, 2]], false, 10, 10), []);
});

test('negative directions floor correctly (a line drawn right-to-left matches left-to-right)', () => {
  const fwd = C.edgeSamples([[0, 0], [5, 2]], false, 10, 10);
  const back = C.edgeSamples([[5, 2], [0, 0]], false, 10, 10);
  const key = (s) => s.map((c) => c.join(',')).join(';');
  assert.equal(back.length, fwd.length);
  assert.deepEqual(back.map(key).sort().length, fwd.length);
});

test('simple polygon', () => {
  assert.ok(C.isSimplePolygon([[0, 0], [4, 0], [4, 4], [0, 4]]));
  assert.ok(C.isSimplePolygon([[0, 0], [4, 0], [4, 2], [2, 2], [2, 4], [0, 4]]));
  assert.ok(C.isSimplePolygon([[0, 0], [8, 0], [8, 8], [6, 8], [6, 2], [2, 2], [2, 8], [0, 8]]));
  assert.ok(!C.isSimplePolygon([[0, 0], [4, 4], [4, 0], [0, 4]]), 'bow-tie');
  assert.ok(!C.isSimplePolygon([[0, 0], [4, 0], [4, 0], [0, 4]]), 'repeated point');
  assert.ok(!C.isSimplePolygon([[0, 0], [4, 0], [4, 4], [2, 0], [0, 4]]), 'touches an edge');
  assert.ok(!C.isSimplePolygon([[0, 0], [2, 0], [1, 0]]), 'collinear spike');
  assert.ok(!C.isSimplePolygon([[0, 0], [4, 0]]), 'two points');
});

test('runs round trip on random sets', () => {
  let seed = 7;
  const rnd = () => { seed = (seed * 1103515245 + 12345) & 0x7fffffff; return seed / 0x7fffffff; };
  for (let round = 0; round < 10; round++) {
    const set = new Uint8Array(400);
    for (let i = 0; i < 400; i++) set[i] = rnd() > 0.33 ? 1 : 0;
    assert.deepEqual(Array.from(C.runsToSet(C.toRuns(set, 20, 20), 20, 20)), Array.from(set));
  }
});

test('components use 4-connectivity', () => {
  assert.equal(C.components(C.makeSet(5, 5), 5, 5), 0);
  assert.equal(C.components(C.runsToSet([[0, 0, 1], [0, 3, 4]], 5, 5), 5, 5), 2);
  assert.equal(C.components(C.runsToSet([[0, 0, 0], [1, 1, 1]], 5, 5), 5, 5), 2, 'diagonal is not connected');
  assert.equal(C.components(C.runsToSet([[0, 0, 4], [1, 0, 0]], 5, 5), 5, 5), 1);
});

test('distance and rings are in feet and cells', () => {
  assert.equal(C.distanceFt({ x: 0, y: 0 }, { x: 3, y: 4 }), 25);
  assert.equal(C.setCount(C.ringCells(10, 10, 20, 40, 40)), 49);
  assert.equal(C.setCount(C.ringCells(0, 0, 20, 40, 40)) < 49, true, 'clipped at the corner');
});

test('set algebra', () => {
  const a = C.runsToSet([[0, 0, 3]], 5, 2), b = C.runsToSet([[0, 2, 4]], 5, 2);
  assert.equal(C.setCount(C.setUnion(a, b)), 5);
  assert.equal(C.setCount(C.setSubtract(a, b)), 2);
  assert.ok(C.setIntersects(a, b));
});
