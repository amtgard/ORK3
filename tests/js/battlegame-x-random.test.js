const test = require('node:test');
const assert = require('node:assert/strict');
const X = require('../../orkui/template/default/script/battlegame-x-random.js');

function store(initial) {
  const m = { ...initial };
  return { getItem: (k) => (k in m ? m[k] : null), setItem: (k, v) => { m[k] = String(v); }, removeItem: (k) => { delete m[k]; }, m };
}

test('the shown list keeps only positive integers, no duplicates, newest 50', () => {
  const s = store({ [X.KEY]: JSON.stringify([3, 3, -1, 'x', 1.5, 7, null]) });
  assert.deepEqual(X.readShown(s), [3, 7]);
  for (let i = 100; i < 170; i++) X.remember(s, i);
  const l = X.readShown(s);
  assert.equal(l.length, 50);
  assert.equal(l[l.length - 1], 169);
  X.forget(s);
  assert.deepEqual(X.readShown(s), []);
});

test('unreadable storage starts over and a storage that throws does not break remember', () => {
  assert.deepEqual(X.readShown(store({ [X.KEY]: '{bad' })), []);
  const bad = { getItem: () => '[1]', setItem: () => { throw new Error('quota'); } };
  assert.deepEqual(X.remember(bad, 2), [1, 2]);
});

test('requests carry the mode, the filters or the panel fields, and every shown id', () => {
  assert.deepEqual(X.libraryFields('{"q":"x"}', [4, 5]), [['mode', 'library'], ['filters', '{"q":"x"}'], ['exclude[]', 4], ['exclude[]', 5]]);
  assert.deepEqual(X.libraryFields('', []), [['mode', 'library'], ['filters', '{}']]);
  assert.deepEqual(X.suggestFields([['park_id', 3], ['n', 12]], [9]), [['mode', 'suggest'], ['park_id', 3], ['n', 12], ['exclude[]', 9]]);
});

function fakeDoc() {
  const mk = (tag) => ({ tag, children: [], className: '', textContent: '', attrs: {}, hidden: false, appendChild(c) { this.children.push(c); }, addEventListener() {}, setAttribute(k, v) { this.attrs[k] = v; } });
  Object.defineProperty(mk('x'), 'x', {});
  return { createElement: mk };
}
function texts(n) { return [n.textContent, ...n.children.flatMap(texts)].filter(Boolean); }

test('show puts every server string in as text and builds the link from the id only', () => {
  const doc = fakeDoc();
  const host = doc.createElement('div');
  X.show(doc, host, '/u/', { status: 0, remaining: 2, game: { id: 12, title: '<img onerror=x>', summary_line: '<b>s</b>', why: ['a'] } }, () => {}, () => {});
  assert.ok(texts(host).includes('<img onerror=x>'));
  const link = host.children[0].children[0];
  assert.equal(link.href, '/u/BattleGame/game/12');
  assert.ok(texts(host).includes('Another'));
});

test('no game says nothing matches, or offers to start over once everything was seen', () => {
  const doc = fakeDoc();
  let h = doc.createElement('div');
  X.show(doc, h, '/u/', { status: 0, game: null, seen: false }, () => {}, () => {});
  assert.deepEqual(texts(h), ['Nothing matches. Try fewer filters.']);
  h = doc.createElement('div');
  X.show(doc, h, '/u/', { status: 0, game: null, seen: true }, () => {}, () => {});
  assert.ok(texts(h).includes('Start over'));
  h = doc.createElement('div');
  X.show(doc, h, '/u/', { status: 1, error: 'Not available.' }, () => {}, () => {});
  assert.deepEqual(texts(h), ['Not available.']);
});
