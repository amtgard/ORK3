const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
C.configure(JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', 'catalog-map.json'), 'utf8')));

const rect = { left: 100, top: 50, width: 800, height: 400 };
const close = (a, b, eps = 1e-9) => assert.ok(Math.abs(a - b) < eps, a + ' vs ' + b);

test('screenToDoc maps the svg frame to the viewBox, letterboxing like preserveAspectRatio meet', () => {
  const vb = [0, 0, 40, 40];                       // square view in a wide frame: 400 x 400 centred
  assert.equal(C.scaleOf(rect, vb), 10);
  const mid = C.screenToDoc(rect, vb, 500, 250);   // the centre of the frame
  close(mid[0], 20); close(mid[1], 20);
  const corner = C.screenToDoc(rect, vb, 300, 50); // the top-left of the letterboxed square
  close(corner[0], 0); close(corner[1], 0);
  const margin = C.screenToDoc(rect, vb, 100, 50); // in the side bar: outside the viewBox
  assert.ok(margin[0] < 0);
});

test('pointerCell reports the cell, the nearest corner and the fraction', () => {
  const p = C.pointerCell(rect, [0, 0, 40, 40], 300 + 34, 50 + 59);   // 3.4, 5.9 cells in
  assert.deepEqual([p.cx, p.cy, p.kx, p.ky], [3, 5, 3, 6]);
  close(p.x, 3.4); close(p.y, 5.9);
});

test('zoomView keeps the point under the pointer still and respects the limits', () => {
  const vb = [-10, -10, 80, 40];
  const px = 420, py = 200;
  const before = C.screenToDoc(rect, vb, px, py);
  const z = C.zoomView(rect, vb, 2, px, py, 1, 200);
  const after = C.screenToDoc(rect, z, px, py);
  close(before[0], after[0], 1e-6); close(before[1], after[1], 1e-6);
  close(C.scaleOf(rect, z), 2 * C.scaleOf(rect, vb), 1e-9);
  const capped = C.zoomView(rect, vb, 1000, px, py, 1, 40);
  close(C.scaleOf(rect, capped), 40);
  assert.deepEqual(C.zoomView(rect, capped, 2, px, py, 1, 40), capped, 'at the cap nothing changes');
  const out = C.zoomView(rect, vb, 0.001, px, py, 4, 200);
  close(C.scaleOf(rect, out), 4);
});

test('panView moves the view opposite to the drag; fitView frames a box with padding', () => {
  const vb = [0, 0, 80, 40];
  const p = C.panView(rect, vb, 20, -10);                 // scale 10: drag right 20px, up 10px
  assert.deepEqual(p, [-2, 1, 80, 40]);
  const f = C.fitView(rect, [0, 0, 20, 10], 2);           // 24 x 14 cells in 800 x 400
  close(C.scaleOf(rect, f), Math.min(800 / 24, 400 / 14));
  const centre = [f[0] + f[2] / 2, f[1] + f[3] / 2];
  close(centre[0], 10); close(centre[1], 5);
  assert.ok(f[2] >= 24 - 1e-9 && f[3] >= 14 - 1e-9);
});

test('cellsOnLine is gap-free in every direction and includes both ends', () => {
  const key = (l) => l.map((c) => c.join(',')).join(' ');
  assert.equal(key(C.cellsOnLine(0, 0, 3, 0)), '0,0 1,0 2,0 3,0');
  assert.equal(key(C.cellsOnLine(3, 0, 0, 0)), '3,0 2,0 1,0 0,0');
  assert.equal(key(C.cellsOnLine(0, 0, 2, 2)), '0,0 1,1 2,2');
  assert.equal(C.cellsOnLine(2, 2, 2, 2).length, 1);
  [[0, 0, 9, 4], [9, 4, 0, 0], [0, 7, 5, 0], [3, 3, 3, -4]].forEach(([a, b, c, d]) => {
    const line = C.cellsOnLine(a, b, c, d);
    assert.deepEqual(line[0], [a, b]);
    assert.deepEqual(line[line.length - 1], [c, d]);
    for (let i = 1; i < line.length; i++) assert.ok(Math.abs(line[i][0] - line[i - 1][0]) <= 1 && Math.abs(line[i][1] - line[i - 1][1]) <= 1);
  });
});
