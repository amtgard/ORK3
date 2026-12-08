const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const px = (...rgba) => new Uint8ClampedArray(rgba);
const look = (o) => Object.assign({ kind: 'none', tint: '#14285a', strength: 1, brightness: 0, contrast: 0 }, o);

test('sepia is a warm split tone: white to cream, black to umber, alpha untouched', () => {
  const d = px(255, 255, 255, 200, 0, 0, 0, 255);
  C.applyLook(d, look({ kind: 'sepia' }));
  assert.deepEqual(Array.from(d), [247, 234, 208, 200, 46, 31, 20, 255]);
});

test('sepia mid-grey is warm (red over blue) and not muddy (well above black)', () => {
  const d = px(128, 128, 128, 255);
  C.applyLook(d, look({ kind: 'sepia' }));
  assert.ok(d[0] > d[1] && d[1] > d[2], 'warm: ' + Array.from(d));
  assert.ok(d[0] >= 150 && d[2] >= 70, 'mid-tone keeps its weight: ' + Array.from(d));
});

test('bw of pure red is luminance 54 on every channel', () => {
  const d = px(255, 0, 0, 255);
  C.applyLook(d, look({ kind: 'bw' }));
  assert.deepEqual(Array.from(d), [54, 54, 54, 255]);
});

test('none with brightness 0 and contrast 0 leaves pixels unchanged', () => {
  const src = [0, 0, 0, 255, 12, 130, 250, 128, 255, 255, 255, 0, 77, 1, 199, 255];
  const d = px(...src);
  C.applyLook(d, look({ kind: 'none' }));
  assert.deepEqual(Array.from(d), src);
});

test('strength 0 leaves a look without effect', () => {
  const d = px(255, 0, 0, 255);
  C.applyLook(d, look({ kind: 'bw', strength: 0 }));
  assert.deepEqual(Array.from(d), [255, 0, 0, 255]);
});

test('tint at full strength maps a mid-grey to the tint colour, black to black, white to white', () => {
  const g = 128; // just above the 127.5 midpoint
  const d = px(0, 0, 0, 255, 255, 255, 255, 255);
  C.applyLook(d, look({ kind: 'tint', tint: '#ff0000' }));
  assert.deepEqual(Array.from(d), [0, 0, 0, 255, 255, 255, 255, 255]);
  const exact = px(g, g, g, 255);
  C.applyLook(exact, look({ kind: 'tint', tint: '#ff0000' }));
  assert.equal(exact[0], 255);
  assert.ok(exact[1] <= 2 && exact[2] <= 2, 'green and blue stay near zero: ' + Array.from(exact));
});

test('brightness raises and lowers every colour channel after the look', () => {
  const up = px(100, 100, 100, 255);
  C.applyLook(up, look({ brightness: 0.2 }));
  assert.deepEqual(Array.from(up), [151, 151, 151, 255]);
  const down = px(100, 100, 100, 255);
  C.applyLook(down, look({ brightness: -1 }));
  assert.deepEqual(Array.from(down), [0, 0, 0, 255]);
});

test('contrast pushes values away from mid-grey', () => {
  const d = px(100, 128, 200, 255);
  C.applyLook(d, look({ contrast: 0.5 }));
  assert.ok(d[0] < 100, 'dark gets darker');
  assert.equal(d[1], 128, 'mid stays');
  assert.ok(d[2] > 200, 'light gets lighter');
  const flat = px(0, 255, 60, 255);
  C.applyLook(flat, look({ contrast: -1 }));
  assert.deepEqual(Array.from(flat), [128, 128, 128, 255]);
});
