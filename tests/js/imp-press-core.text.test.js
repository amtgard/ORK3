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
});

test('highlightRanges: longest match first, no overlaps, empty strings ignored', () => {
  assert.deepEqual(P.highlightRanges('more than 40 parks and 40 events', ['40', 'more than 40', '']), [{start: 0, end: 12}, {start: 23, end: 25}]);
});

test('highlightRanges: every occurrence, sorted by start, case-sensitive', () => {
  assert.deepEqual(P.highlightRanges('12 parks. 12 parks. Parks.', ['12 parks']), [{start: 0, end: 8}, {start: 10, end: 18}]);
  assert.deepEqual(P.highlightRanges('Parks and parks', ['parks']), [{start: 10, end: 15}]);
  assert.deepEqual(P.highlightRanges('b a b', ['a', 'b']), [{start: 0, end: 1}, {start: 2, end: 3}, {start: 4, end: 5}]);
});

test('highlightRanges: a shorter string inside a longer match is not marked twice', () => {
  assert.deepEqual(P.highlightRanges('founded in 1983', ['1983', 'founded in 1983', 'in']), [{start: 0, end: 15}]);
  // Overlapping but not nested: the longer one wins, the shorter one is dropped where it would cross it.
  assert.deepEqual(P.highlightRanges('abcde', ['abc', 'cde']), [{start: 0, end: 3}]);
});

test('highlightRanges: bad input is no ranges', () => {
  assert.deepEqual(P.highlightRanges('', ['a']), []);
  assert.deepEqual(P.highlightRanges(null, ['a']), []);
  assert.deepEqual(P.highlightRanges('text', null), []);
  assert.deepEqual(P.highlightRanges('text', [null, undefined, 42, '']), []);
  assert.deepEqual(P.highlightRanges('aaaa', ['aa']), [{start: 0, end: 2}, {start: 2, end: 4}]);
});

test('firstSentence: one line, real sentence ends, cut at a word', () => {
  assert.equal(P.firstSentence('', 240), '');
  assert.equal(P.firstSentence('Winter War comes to town on Saturday. Come and watch!', 240), 'Winter War comes to town on Saturday.');
  assert.equal(P.firstSentence('Fighters gather in St. Louis at 7 p.m. Saturday. Bring water.', 240), 'Fighters gather in St. Louis at 7 p.m. Saturday.');
  assert.equal(P.firstSentence('Oyez! The war comes to City Park this May. Join us.', 240), 'Oyez! The war comes to City Park this May.');
  assert.equal(P.firstSentence('No stop here\nbut a new line\n\nSecond paragraph.', 240), 'No stop here but a new line');
  const cut = P.firstSentence('word '.repeat(100), 50);
  assert.ok(cut.length <= 50 && cut.endsWith('word…'), cut);
});
