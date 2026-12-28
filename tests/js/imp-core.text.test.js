const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const measure = (t, px) => t.length * px * 0.5;
const TITLE = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park';

test('fitText: an 80-character title fits two lines at maxW 760', () => {
  assert.equal(TITLE.length, 80);
  const r = C.fitText(measure, TITLE, 760, 2, 64, 28);
  assert.equal(r.lines.length, 2);
  const longest = Math.max(...r.lines.map(l => l.length));
  assert.ok(r.px * 0.5 * longest <= 760, 'px ' + r.px + ' longest ' + longest);
  assert.ok(r.px <= 64 && r.px >= 28);
  assert.equal(r.lines.join(' '), TITLE, 'no words lost');
});

test('fitText: short text stays at the start size on one line', () => {
  assert.deepEqual(C.fitText(measure, 'Ditch Battle', 760, 2, 64, 28), { px: 64, lines: ['Ditch Battle'] });
});

test('fitText: steps down 2px at a time and returns the largest size that fits', () => {
  const r = C.fitText(measure, TITLE, 760, 2, 64, 28);
  assert.equal((64 - r.px) % 2, 0);
  const bigger = C.fitText(measure, TITLE, 760, 2, r.px + 2, r.px + 2);
  assert.ok(bigger.lines[bigger.lines.length - 1].endsWith('…'), 'one step larger does not fit');
});

test('fitText: text that will not fit at minPx is ellipsized on the last line', () => {
  const long = (TITLE + ' ').repeat(4).trim();
  const r = C.fitText(measure, long, 760, 2, 64, 28);
  assert.equal(r.px, 28);
  assert.equal(r.lines.length, 2);
  assert.ok(r.lines[1].endsWith('…'));
  r.lines.forEach(l => assert.ok(measure(l, 28) <= 760, l));
});

test('fitText: a word wider than the box is hard-broken so every line fits', () => {
  const r = C.fitText(measure, 'x'.repeat(100), 200, 3, 20, 20);
  r.lines.forEach(l => assert.ok(measure(l, 20) <= 200, l));
});

test('fitText: empty text gives no lines', () => {
  assert.deepEqual(C.fitText(measure, '   ', 760, 2, 64, 28), { px: 64, lines: [] });
});

test('creditRequired reads credit_required as 0/1', () => {
  assert.equal(C.creditRequired({ credit_required: 1 }), true);
  assert.equal(C.creditRequired({ credit_required: '1' }), true);
  assert.equal(C.creditRequired({ credit_required: true }), true);
  assert.equal(C.creditRequired({ credit_required: 0 }), false);
  assert.equal(C.creditRequired({ credit_required: '0' }), false);
  assert.equal(C.creditRequired({}), false);
  assert.equal(C.creditRequired(null), false);
});

test('creditLine and captionText are "Photo: {credit}"', () => {
  assert.equal(C.creditLine('@JennaPhotos'), 'Photo: @JennaPhotos');
  assert.equal(C.captionText('@JennaPhotos'), 'Photo: @JennaPhotos');
});

test('normalizeTag matches ImpTag::normalize (the PHP unit cases)', () => {
  assert.equal(C.normalizeTag('  Ditch Battle '), 'ditch-battle');
  assert.equal(C.normalizeTag('Arts_&_Sciences'), 'arts-sciences');
  assert.equal(C.normalizeTag('--'), '');
  assert.equal(C.normalizeTag('  !!  '), '');
  assert.equal(C.normalizeTag('a'.repeat(60)).length, 40);
});

test('normalizeTag: ASCII-only like PHP; the cut never leaves a trailing dash', () => {
  assert.equal(C.normalizeTag('Café Night'), 'caf-night');
  assert.equal(C.normalizeTag('King'), 'ing', 'Kelvin sign is not lowercased to k');
  assert.equal(C.normalizeTag('a'.repeat(39) + ' b'), 'a'.repeat(39));
  assert.equal(C.normalizeTag('a b'), 'ab', 'PCRE \\s without /u does not match a no-break space');
  assert.equal(C.normalizeTag(null), '');
});
