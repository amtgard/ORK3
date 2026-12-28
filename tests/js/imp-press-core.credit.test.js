const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-press-core.js');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const measure = (t, px) => t.length * px * 0.5;
const LONG = 'Photo: ' + 'Alexandria '.repeat(8).trim();

function inside(o, w, h, m) {
  assert.ok(o.plate.x >= 0 && o.plate.y >= 0 && o.plate.x + o.plate.w <= w && o.plate.y + o.plate.h <= h, JSON.stringify(o.plate));
  const tw = Math.max(...o.lines.map((l) => measure(l, o.px)));
  const th = (o.lines.length - 1) * o.lineH + o.px * 1.2;
  // Text sits inside the margin and inside the plate.
  assert.ok(o.x - tw >= m - 1e-9 && o.x <= w - m + 1e-9);
  assert.ok(o.y >= 0 && o.y + th <= h - m + 1e-9);
  assert.ok(o.plate.x <= o.x - tw && o.plate.x + o.plate.w >= o.x);
  assert.ok(o.plate.y <= o.y && o.plate.y + o.plate.h >= o.y + th);
}

test('creditOverlay keeps a long credit whole, inside the image, at or above the floor', () => {
  const o = P.creditOverlay(600, 900, LONG, measure, C.fitCredit);
  assert.ok(o.lines.length > 1);  assert.equal(o.lines.join(' '), LONG);
  assert.ok(o.plate.x >= 0 && o.plate.y >= 0 && o.plate.x + o.plate.w <= 600 && o.plate.y + o.plate.h <= 900);
  assert.ok(o.px >= C.CREDIT_FLOOR * (600 / 1080));
  inside(o, 600, 900, 32 * 600 / 1080);
});

test('creditOverlay on a large image: one line, right-aligned at the margin, bottom at the margin', () => {
  const s = 3000 / 1080, m = 32 * s;
  const o = P.creditOverlay(4000, 3000, 'Photo: Sir Bob', measure, C.fitCredit);
  assert.equal(o.align, 'right');
  assert.equal(o.lines.length, 1);
  assert.equal(o.px, Math.max(C.CREDIT_FLOOR * s, Math.round(26 * s)));
  assert.ok(Math.abs(o.x - (4000 - m)) < 1e-9);
  assert.ok(Math.abs(o.y + o.px * 1.2 - (3000 - m)) < 1e-9);
  assert.equal(o.lineH, o.px * 1.2);
  const pad = 12 * s;
  assert.ok(Math.abs(o.plate.x + o.plate.w - (o.x + pad)) < 1e-9);
  assert.ok(Math.abs(o.plate.y - (o.y - pad)) < 1e-9);
  inside(o, 4000, 3000, m);
});

test('creditOverlay with a long credit on 4000x3000 stays whole and inside', () => {
  const t = 'Photo: ' + 'Bartholomew Featherstonehaugh '.repeat(10).trim();
  const o = P.creditOverlay(4000, 3000, t, measure, C.fitCredit);
  assert.equal(o.lines.join(' '), t);
  assert.ok(o.px >= C.CREDIT_FLOOR * (3000 / 1080) - 1e-9);
  inside(o, 4000, 3000, 32 * 3000 / 1080);
});

test('creditOverlay uses the injected fitter with the spec arguments', () => {
  const calls = [];
  const fake = (ms, text, maxW, startPx, minPx) => { calls.push({ text, maxW, startPx, minPx }); return { px: startPx, lines: [text] }; };
  P.creditOverlay(1080, 1080, 'Photo: X', measure, fake);
  assert.equal(calls.length, 1);
  assert.equal(calls[0].maxW, 1080 - 64 - 24);
  assert.equal(calls[0].startPx, 26);
  assert.equal(calls[0].minPx, 26);
  assert.equal(P.CREDIT_FLOOR, C.CREDIT_FLOOR);
});
