const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-press-core.js');

test('wordCount: empty, spaces, newlines, Unicode', () => {
  assert.equal(P.wordCount(''), 0);
  assert.equal(P.wordCount('   '), 0);
  assert.equal(P.wordCount(null), 0);
  assert.equal(P.wordCount('one'), 1);
  assert.equal(P.wordCount('a   b    c'), 3);
  assert.equal(P.wordCount('  two\n words '), 2);
  assert.equal(P.wordCount('line one\n\nline\ttwo\r\nend'), 5);
  assert.equal(P.wordCount('Zoë Ångström ünd café'), 4);
  assert.equal(P.wordCount('Amtgard — since 1983'), 4);
});

test('limitState wording', () => {
  assert.equal(P.limitState(28, 25).text, '28 words — aim for 25 or fewer');
  assert.equal(P.limitState(28, 25).over, true);
  assert.equal(P.limitState(21, 25).text, '21 of 25 words');
  assert.equal(P.limitState(21, 25).over, false);
  assert.equal(P.limitState(25, 25).over, false);
  assert.equal(P.limitState(25, 25).text, '25 of 25 words');
  assert.equal(P.limitState(0, 60).text, '0 of 60 words');
});

test('wordCount and slug agree with the PHP rules', () => {
  assert.equal(P.wordCount('  two\n words '), 2);
  assert.equal(P.slug('!!!'), 'file');
  assert.equal(P.slug(''), 'file');
  assert.equal(P.slug(null), 'file');
});

test('slug: accents, symbols, collapsing, length cap', () => {
  assert.equal(P.slug('Kingdom of the Celestial Kingdom'), 'kingdom-of-the-celestial-kingdom');
  assert.equal(P.slug('Zoë Ångström'), 'zoe-angstrom');
  assert.equal(P.slug('  Fact Sheet: 2026 (Final!) '), 'fact-sheet-2026-final');
  assert.equal(P.slug('a---b___c'), 'a-b-c');
  assert.equal(P.slug('Straße'), 'strasse');
  const long = P.slug('word '.repeat(40));
  assert.ok(long.length <= 60, long);
  assert.ok(!long.endsWith('-'), long);
  assert.equal(P.slug('abcdef', 3), 'abc');
  assert.equal(P.slug('ab cdef', 3), 'ab');
});

test('the module does not export the pieces built elsewhere', () => {
  assert.equal(P.logoPackFiles, undefined);
  assert.equal(P.highlightRanges, undefined);
});
