const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Independent oracle: standard seeding (seed s meets slots+1-s; 1 and 2 meet only in the final).
function standardOrder(slots) {
  let order = [1, 2];
  while (order.length < slots) {
    const n = order.length * 2;
    order = order.flatMap((s) => [s, n + 1 - s]);
  }
  return order;
}

function loadQuickBracket(canManage = true) {
  const seedOrders = {};
  for (let s = 2; s <= 1024; s *= 2) seedOrders[s] = standardOrder(s);
  const window = { TnConfig: { seedOrders, canManage } };
  const sandbox = {
    window,
    TnConfig: window.TnConfig,
    document: { addEventListener() {}, getElementById() { return null; }, querySelector() { return null; } },
    sessionStorage: { getItem() { return null; }, removeItem() {} },
    localStorage: { getItem() { return null; }, setItem() {} },
    console,
  };
  const src = fs.readFileSync(path.join(__dirname, '../../orkui/template/revised-frontend/script/tournament-quickbracket.js'), 'utf8');
  vm.runInNewContext(src, sandbox);
  const T = window.TnQuickBracket._test;
  // Plain copies: objects made inside the vm context have another realm's prototypes.
  return { defaultHighlight: T.defaultHighlight, enteredItem: T.enteredItem, draftLayout: (b, p) => JSON.parse(JSON.stringify(T.draftLayout(b, p))) };
}

const parts = (n) => Array.from({ length: n }, (_, i) => ({ ParticipantId: 100 + i, DraftSeat: i + 1, Alias: 'F' + (i + 1) }));
const pairsOf = (slots) => {
  const o = standardOrder(slots), out = [];
  for (let i = 0; i < o.length; i += 2) out.push([o[i], o[i + 1]]);
  return out;
};

for (const size of [4, 8, 16, 32]) {
  test(`a full draw of ${size} keeps its real size and standard pairings; one more seat is offered`, () => {
    const QB = loadQuickBracket();
    const lay = QB.draftLayout({ DrawSize: size }, parts(size));
    assert.equal(lay.slots, size, 'the tree is not resized');
    assert.equal(lay.eff, size);
    assert.deepEqual(lay.round1, pairsOf(size), 'first-round pairings are the standard seeding');
    for (const [a, b] of lay.round1) assert.equal(a + b, size + 1);
    assert.equal(lay.full, true);
    assert.equal(lay.extra, size + 1, 'the seat after the last is offered');
  });
}

for (const [size, n] of [[4, 2], [8, 5], [8, 7], [16, 9], [32, 20]]) {
  test(`a partial draw (${n} of ${size}) offers no extra seat and keeps the standard pairings`, () => {
    const QB = loadQuickBracket();
    const lay = QB.draftLayout({ DrawSize: size }, parts(n));
    assert.equal(lay.slots, size);
    assert.deepEqual(lay.round1, pairsOf(size));
    assert.equal(lay.full, false);
    assert.equal(lay.extra, 0);
  });
}

test('a spectator never gets the extra seat', () => {
  const QB = loadQuickBracket(false);
  const lay = QB.draftLayout({ DrawSize: 8 }, parts(8));
  assert.equal(lay.slots, 8);
  assert.equal(lay.extra, 0);
});

test('once the extra seat is filled the draw is the size it now needs', () => {
  const QB = loadQuickBracket();
  const lay = QB.draftLayout({ DrawSize: 8 }, parts(9));
  assert.equal(lay.eff, 9);
  assert.equal(lay.slots, 16);
  assert.deepEqual(lay.round1, pairsOf(16));
});

test('Enter takes a name that starts as typed, never one that only contains it', () => {
  const { defaultHighlight } = loadQuickBracket();
  const pick = (term, ...names) => {
    const items = names.map((label) => ({ kind: 'player', label })).concat({ kind: 'alias', label: term });
    const it = items[defaultHighlight(items, term)];
    return it.kind === 'alias' ? 'as typed' : it.label;
  };
  assert.equal(pick('Jem', 'Andrios Intehjem'), 'as typed');
  assert.equal(pick('Yon', 'Altair'), 'as typed', 'found by something the list does not show');
  assert.equal(pick('Jem', 'Andrios Intehjem', 'Jem Peppercorn', 'jem'), 'jem', 'the exact name wins');
  assert.equal(pick('andri', 'Andrios Intehjem'), 'Andrios Intehjem');
  assert.equal(pick('jace', 'Menjace', 'Saint Jace Lanes'), 'Saint Jace Lanes', 'any word of the name');
  assert.equal(pick('óg', 'Tomás Róg', 'Ógma'), 'Ógma', 'accented letters are letters');
  assert.equal(defaultHighlight([{ kind: 'roster', label: 'Ash' }], ''), 0, 'nothing typed: the first on the roster');
});

test('Enter before the search answers takes only the very name typed', () => {
  const { enteredItem } = loadQuickBracket();
  const items = ['Eire Larkspur', 'Lark'].map((label) => ({ kind: 'player', label })).concat({ kind: 'alias', label: 'lark' });
  assert.equal(enteredItem(items, 'lark').label, 'Lark', 'the exact name, linked to its player');
  assert.equal(enteredItem([items[0], items[2]], 'lark').kind, 'alias', 'never someone who was not on screen yet');
});
