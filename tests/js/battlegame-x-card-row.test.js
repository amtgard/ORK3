const test = require('node:test');
const assert = require('node:assert/strict');
const X = require('../../orkui/template/default/script/battlegame-x-card-row.js');

function fakeDoc() {
  const mk = (tag) => ({
    tag, children: [], className: '', attrs: {}, href: '',
    appendChild(c) { this.children.push(c); return c; },
    setAttribute(k, v) { this.attrs[k] = String(v); },
    getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; },
  });
  return { createElement: mk, createTextNode: (t) => ({ text: t, children: [] }) };
}
function host(doc, base) {
  const panel = doc.createElement('details');
  panel.setAttribute('data-base', base);
  const h = doc.createElement('div');
  h.closest = (sel) => (sel === '[data-base]' ? panel : null);
  return h;
}

test('the card link is built from a positive integer id only', () => {
  assert.equal(X.cardHref('/orkui/index.php?Route=', 42), '/orkui/index.php?Route=BattleGameX/card/42');
  assert.equal(X.cardHref('', '7'), 'BattleGameX/card/7');
  for (const bad of [0, -3, 1.5, 'x', '1/../2', null, undefined, NaN]) assert.equal(X.cardHref('/b/', bad), null, String(bad));
});

test('each suggestion row gets one "Card" link with a data-tip and no title', () => {
  const doc = fakeDoc();
  const h = host(doc, '/orkui/index.php?Route=');
  X.rowAction(doc)({ game: { id: 9, title: '<b>x</b>' } }, h);
  assert.equal(h.children.length, 1);
  const a = h.children[0];
  assert.equal(a.tag, 'a');
  assert.equal(a.href, '/orkui/index.php?Route=BattleGameX/card/9');
  assert.match(a.className, /bgl-btn/);
  assert.ok(a.attrs['data-tip']);
  assert.equal(a.attrs.title, undefined);
  assert.equal(a.children[0].className, 'fas fa-id-card');
  assert.equal(a.children[1].text, ' Card');
});

test('a row without a usable game id gets nothing', () => {
  const doc = fakeDoc();
  const h = host(doc, '/b/');
  X.rowAction(doc)({ game: { id: 'nope' } }, h);
  X.rowAction(doc)({}, h);
  assert.equal(h.children.length, 0);
});

test('start registers on suggest_row_actions when a registry exists, and does nothing without one', () => {
  const seen = [];
  X.start({ document: fakeDoc(), BglSlots: { register: (name, fn) => seen.push([name, typeof fn]) } });
  assert.deepEqual(seen, [['suggest_row_actions', 'function']]);
  assert.doesNotThrow(() => X.start({ document: fakeDoc() }));
});
