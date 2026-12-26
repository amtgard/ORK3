const test = require('node:test');
const assert = require('node:assert/strict');
const O = require('../../orkui/template/default/script/corpora-outline.js');

const LEVEL = { article: 0, section: 1 };
/** ['article One', 'section A', 'item2 First', 'para3 Text'] as blocks. */
const make = lines => lines.map(l => {
  const [, kind, depth, text] = /^([a-z]+)(\d*) ?(.*)$/.exec(l);
  return O.block({ kind, depth: depth ? +depth : LEVEL[kind], text });
});
const show = blocks => O.number(blocks).map(n => `${n.cite} ${n.text}`.trim());
const base = () => make(['article One', 'section A', 'item2 First', 'item3 Sub', 'item3 Sub two', 'item2 Second', 'section B', 'item2 Third']);

test('numbers articles, sections and lists at any depth', () => {
  assert.deepEqual(show(base()), ['I One', 'I.1 A', 'I.1.1 First', 'I.1.1.a Sub', 'I.1.1.b Sub two', 'I.1.2 Second', 'I.2 B', 'I.2.1 Third']);
  assert.deepEqual([4, 9, 27, 49].map(n => O.marker(n, 'roman') + O.marker(n, 'alpha')), ['ivd', 'ixi', 'xxviiaa', 'xlixaw']);
  for (let n = 1; n < 120; n++) { for (const s of ['num', 'roman', 'alpha']) { assert.equal(O.value(O.marker(n, s), s), n); } }
  assert.equal(O.value('iiii', 'roman'), 0);
});

test('numbers as the server does; CorporaOutlineTest runs the same cases', () => {
  const cases = require('../fixtures/corpora-numbering.json');
  const got = O.number(cases.map(c => O.block(c.block))).map(({ cite, marker, style, depth }) => ({ cite, marker, style, depth }));
  assert.deepEqual(got, cases.map(c => c.expect));
});

test('Enter continues, goes in after a colon, and steps out on an empty line', () => {
  let [b, at] = O.enter(base(), 5, 'Second', '');
  assert.equal(show(b)[at], 'I.1.3');
  [b, at] = O.enter(base(), 5, 'Members must:', '');
  assert.equal(show(b)[at], 'I.1.2.a');
  [b, at] = O.enter(b, at, 'x', '');
  assert.equal(show(b)[at], 'I.1.2.b');
  [b, at] = O.enter(b, at, '', '');
  assert.equal(show(b)[at], 'I.1.3');
  [b, at] = O.enter(b, at, '', '');
  assert.equal(show(b)[at], 'I.2', 'an empty top item becomes the next section');
  [b, at] = O.enter(base(), 1, 'A', '');
  assert.equal(show(b)[at], 'I.1.1', 'a title is followed by its first item');
  [b, at] = O.enter(base(), 2, 'First', '');
  assert.equal(show(b)[at], 'I.1.1.a', 'a line with items under it gains one at the top');
  [b, at] = O.enter(base(), 5, 'Sec', 'ond');
  assert.deepEqual(show(b).slice(5, 7), ['I.1.2 Sec', 'I.1.3 ond']);
  [b, at] = O.enter(base(), 5, '', 'Second');
  assert.deepEqual([show(b)[5], show(b)[6], at], ['I.1.2', 'I.1.3 Second', 6]);
});

test('Backspace takes the number off, then joins the line above', () => {
  let [b, at] = O.backspace(base(), 5);
  assert.equal(show(b)[5], 'I.1.1.b ¶1 Second');
  let caret;
  [b, at, caret] = O.backspace(b, at);
  assert.deepEqual([show(b)[4], at, caret], ['I.1.1.b Sub two Second', 4, 8]);
});

test('Tab carries what is under a line and takes on the list it joins', () => {
  let b = O.shift(base(), 5, 5, 1);
  assert.equal(show(b)[5], 'I.1.1.c Second');
  b = O.shift(b, 5, 5, -1);
  assert.deepEqual(show(b), show(base()));
  b = O.shift(base(), 6, 6, 1);
  assert.deepEqual(show(b).slice(5), ['I.1.2 Second', 'I.1.3 B', 'I.1.3.a Third'], 'a section becomes an item and its items go with it');
  assert.deepEqual(show(O.shift(base(), 2, 2, 1)), show(base()), 'a first item has nothing to go under');
  b = O.shift(base(), 2, 2, -1);
  assert.deepEqual(show(b).slice(1, 6), ['I.1 A', 'I.2 First', 'I.2.1 Sub', 'I.2.2 Sub two', 'I.2.3 Second']);
});

test('moves a provision with everything under it', () => {
  let [b, at] = O.move(base(), 5, 5, -1);
  assert.deepEqual([show(b).slice(2, 6), at], [['I.1.1 Second', 'I.1.2 First', 'I.1.2.a Sub', 'I.1.2.b Sub two'], 2]);
  [b, at] = O.move(b, at, at, 1);
  assert.deepEqual(show(b), show(base()));
  [b, at] = O.move(base(), 5, 5, 1);
  assert.deepEqual(show(b).slice(5), ['I.2 B', 'I.2.1 Second', 'I.2.2 Third'], 'past the end of a section it enters the next');
  assert.deepEqual(show(O.place(base(), 6, 6, 1)[0]).slice(1, 4), ['I.1 B', 'I.1.1 Third', 'I.2 A']);
});

test('a marker typed at the start of a line places it', () => {
  const add = (b, text) => { const n = b.concat(O.block({ kind: 'para', depth: 3 })); const r = O.typed(n, n.length - 1, text); return r && show(r).pop(); };
  const b = base().slice(0, 5);
  assert.equal(add(b, 'c.'), 'I.1.1.c');
  assert.equal(add(b, '2.'), 'I.1.2');
  assert.equal(add(b, 'i.'), 'I.1.1.b.i');
  assert.equal(add(b, '(1)'), 'I.1.1.b.1');
  assert.equal(add(b, '5.'), 'I.1.5', 'a gap is kept');
  assert.equal(add(b, 'Section 2:'), 'I.2');
  assert.equal(add(b, 'Article IV:'), 'IV');
  assert.equal(add(b, 'Appendix B:'), 'Appendix B');
  for (const word of ['The.', 'of.', 'to.', 'mild.']) { assert.equal(add(b, word), null); }
  const h = base().slice(0, 3).concat('abcdefgh'.split('').map(() => O.block({ depth: 3, text: 'x' })));
  assert.equal(add(h, 'i.'), 'I.1.1.i', 'after h, i is the letter');
});

test('list style, pinned numbers and renumbering', () => {
  assert.deepEqual(show(O.restyle(base(), 3, 'roman')).slice(3, 5), ['I.1.1.i Sub', 'I.1.1.ii Sub two']);
  let b = O.setNumber(base(), 5, '4');
  assert.equal(show(b)[5], 'I.1.4 Second');
  assert.equal(show(O.setNumber(b, 0, 'III'))[2], 'III.1.1 First');
  assert.equal(show(O.setNumber(b, 0, 'Appendix A'))[1], 'Appendix A.1 A');
  assert.equal(O.setNumber(b, 5, 'soon'), null);
  assert.deepEqual(show(O.renumber(b, null)), show(base()));
});

test('saved provisions load without pins and pack back', () => {
  const nodes = O.number(O.setNumber(base(), 5, '4'));
  const b = O.load(nodes);
  assert.deepEqual(b.map(x => x.num), [0, 0, 0, 0, 0, 4, 0, 0]);
  assert.deepEqual(show(b), show(nodes));
  assert.deepEqual(O.pack(b)[5], { kind: 'item', depth: 2, text: 'Second', style: 'num', num: 4, was: 'I.1.4' });
});

test('pasted items join the list they land in', () => {
  const f = O.number(make(['article x', 'section x', 'item2 P', 'item3 Q', 'item2 R'])).slice(2);
  assert.deepEqual(show(O.insert(base(), 5, f)[0]).slice(5, 9), ['I.1.2 Second', 'I.1.3 P', 'I.1.3.a Q', 'I.1.4 R']);
assert.deepEqual(show(O.insert(base(), 3, f)[0]).slice(3, 8), ['I.1.1.a Sub', 'I.1.1.b P', 'I.1.1.b.i Q', 'I.1.1.c R', 'I.1.1.d Sub two']);
  const whole = O.number(make(['article Two', 'section C', 'item2 S']));
  assert.deepEqual(show(O.insert(base(), 3, whole)[0]).slice(-3), ['II Two', 'II.1 C', 'II.1.1 S']);
});

test('inline marks and tables', () => {
  assert.equal(O.inline('**a *b*** <i> [x](https://e.org/?a=1&b=2) 5 * 3 * 2 [y](javascript:1)'), '<strong>a <em>b</em></strong> &lt;i&gt; <a href="https://e.org/?a=1&amp;b=2" rel="noopener nofollow">x</a> 5 * 3 * 2 [y](javascript:1)');
  const t = { head: ['a|b', 'c'], rows: [['', 'd']] };
  assert.deepEqual(O.table(O.tableText(t)), t);
  assert.equal(O.table('plain'), null);
});
