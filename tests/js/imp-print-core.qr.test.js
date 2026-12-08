const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');

function fakeMatrix(n, seed) {
  const rows = [];
  for (let y = 0; y < n; y++) {
    let r = '';
    for (let x = 0; x < n; x++) r += ((x * 5 + y * 11 + seed) % 4 < 2) ? '1' : '0';
    rows.push(r);
  }
  return { n, rows };
}

test('qrPick: module = floor(box / (n + 8)), the remainder split into the quiet zone', () => {
  const q = fakeMatrix(25, 1);
  const r = P.qrPick({ q, m: fakeMatrix(21, 2) }, 600);
  assert.equal(r.level, 'Q');
  assert.equal(r.n, 25);
  assert.equal(r.module, 18);              // floor(600 / 33)
  assert.equal(r.quiet, 75);               // (600 - 25 * 18) / 2
  assert.equal(r.size, 600);
  assert.equal(r.rows, q.rows);
});

test('qrPick switches from Q to M when a Q module would be under 0.5 mm, and keeps a 4-module quiet zone', () => {
  const q = fakeMatrix(57, 1), m = fakeMatrix(49, 2);
  // 300 px box: Q module floor(300/65) = 4 px (0.34 mm) < 0.5 mm; M gives floor(300/57) = 5 px.
  let r = P.qrPick({ q, m }, 300);
  assert.equal(r.level, 'M');
  assert.equal(r.module, 5);
  assert.ok(r.quiet >= 4 * r.module);
  // 600 px box: Q module 9 px (0.76 mm) is fine, so Q stays.
  r = P.qrPick({ q, m }, 600);
  assert.equal(r.level, 'Q');
  assert.equal(r.module, 9);
  // M is no larger: Q stays even under 0.5 mm.
  r = P.qrPick({ q: fakeMatrix(25, 1), m: fakeMatrix(25, 2) }, 150);
  assert.equal(r.level, 'Q');
  // The quiet zone is at least 4 modules at every size.
  for (let box = 120; box <= 1200; box += 37) {
    for (const n of [21, 25, 29, 33, 41, 57]) {
      const p = P.qrPick({ q: fakeMatrix(n, 0), m: fakeMatrix(Math.max(21, n - 4), 0) }, box);
      assert.ok(p.quiet >= 4 * p.module, box + '/' + n);
      assert.ok(p.n * p.module + 2 * p.quiet <= box, 'fits the box');
    }
  }
});

test('qrPick reads the server shapes and refuses junk', () => {
  const q = fakeMatrix(21, 1);
  assert.equal(P.qrPick({ Q: { Size: 21, Rows: q.rows } }, 300).n, 21);
  assert.equal(P.qrPick({ matrix: { q, m: q } }, 300).level, 'Q');
  assert.equal(P.qrPick(null, 300), null);
  assert.equal(P.qrPick({ q: { n: 5, rows: ['1'] } }, 300), null);
  assert.equal(P.qrPick({ m: q }, 300).level, 'M');
});

test('qrRuns reproduces the matrix', () => {
  for (const seed of [0, 1, 2, 3]) {
    const { n, rows } = fakeMatrix(29, seed);
    const runs = P.qrRuns(rows);
    const grid = Array.from({ length: n }, () => Array(n).fill('0'));
    for (const r of runs) {
      assert.ok(r.w >= 1);
      for (let x = r.x; x < r.x + r.w; x++) { assert.equal(grid[r.y][x], '0', 'runs never overlap'); grid[r.y][x] = '1'; }
    }
    assert.deepEqual(grid.map(r => r.join('')), rows);
  }
  // Arrays of numbers or booleans work too; runs are maximal.
  assert.deepEqual(P.qrRuns([[1, 1, 0, 1], [false, true, true, true]]), [{ x: 0, y: 0, w: 2 }, { x: 3, y: 0, w: 1 }, { x: 1, y: 1, w: 3 }]);
  assert.deepEqual(P.qrRuns([]), []);
});

test('QR floors per product and job', () => {
  const want = { quarter_letter: 1, a6: 1, half_letter: 1.5, a5: 1.5, letter: 2, a4: 2, tabloid: 3, a3: 3, card_us: 1, card_iso: 1 };
  for (const [p, inch] of Object.entries(want)) assert.equal(P.qrFloorIn(p, 'event_poster'), inch, p);
  for (const p of ['letter', 'a4', 'tabloid', 'a3']) assert.equal(P.qrFloorIn(p, 'table_sign'), 3, p);
  assert.equal(P.qrFloorIn('letter', 'site_sign'), 2);
});

test('qrBoxPx: M is the floor, L 1.3 x, S 0.8 x', () => {
  assert.equal(P.qrBoxPx('letter', 'recruit', 'M'), 600);
  assert.equal(P.qrBoxPx('letter', 'recruit', 'L'), 780);
  assert.equal(P.qrBoxPx('letter', 'recruit', 'S'), 480);
  assert.equal(P.qrBoxPx('quarter_letter', 'event_handbill', 'M'), 300);
  assert.equal(P.qrBoxPx('letter', 'table_sign', 'M'), 900);
  assert.equal(P.qrBoxPx('a5', 'event_poster', 'L'), 585);
  assert.equal(P.qrBoxPx('letter', 'recruit', 'junk'), 600);
});
