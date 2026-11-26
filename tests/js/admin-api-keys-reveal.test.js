const test = require('node:test');
const assert = require('node:assert/strict');
const R = require('../../orkui/template/revised-frontend/script/admin-api-keys-reveal.js');

const SECRET = 'ork_sk_live_ABCDEFGHIJKL_0123456789abcdefSECRETSECRET';

function fixture() {
  // Stand-ins for the page's DOM nodes; a "document" is the list of every node.
  const nodes = {
    key: { textContent: '' },
    stored: { checked: false },
    close: { disabled: true },
    copy: { disabled: true },
    dialog: { hidden: true },
  };
  const writes = [];
  const store = { setItem: (k, v) => writes.push([k, v]), getItem: () => null };
  global.localStorage = store;
  global.sessionStorage = store;
  const copied = [];
  let closed = 0;
  const mod = R.create(nodes, {
    copy: (t) => { copied.push(t); return true; },
    onClosed: () => { closed++; },
  });
  return { nodes, mod, writes, copied, closed: () => closed };
}
const domHolds = (nodes, s) => JSON.stringify(nodes).includes(s);
// Every own/prototype property value reachable from the module object, recursively.
function reachable(o, seen = new Set(), out = []) {
  if (o === null || (typeof o !== 'object' && typeof o !== 'function') || seen.has(o)) return out;
  seen.add(o);
  for (const k of Reflect.ownKeys(o)) {
    let v; try { v = o[k]; } catch (e) { continue; }
    out.push(typeof v === 'string' ? v : '');
    reachable(v, seen, out);
  }
  return out;
}

test('opening shows the key once and the dialog cannot close until it is confirmed', () => {
  const f = fixture();
  f.mod.open(SECRET);
  assert.equal(f.nodes.key.textContent, SECRET);
  assert.equal(f.nodes.dialog.hidden, false);
  assert.equal(f.nodes.close.disabled, true);
  assert.equal(f.mod.close(), false);
  assert.equal(f.nodes.key.textContent, SECRET);
  f.nodes.stored.checked = true;
  f.mod.storedChanged();
  assert.equal(f.nodes.close.disabled, false);
});

test('copy hands the key to the clipboard callback', async () => {
  const f = fixture();
  f.mod.open(SECRET);
  assert.equal(await f.mod.copy(), true);
  assert.deepEqual(f.copied, [SECRET]);
});

test('after "I have stored this key" the key is in no DOM node and no reachable variable, and storage was never written', async () => {
  const f = fixture();
  f.mod.open(SECRET);
  await f.mod.copy();
  f.nodes.stored.checked = true;
  f.mod.storedChanged();
  assert.equal(f.mod.close(), true);
  assert.equal(f.closed(), 1);
  assert.equal(domHolds(f.nodes, SECRET), false, 'a DOM node still holds the key');
  assert.equal(f.nodes.dialog.hidden, true);
  assert.equal(reachable(f.mod).some((s) => s.includes(SECRET)), false, 'module exposes the key');
  assert.equal(f.mod.isOpen(), false);
  assert.equal(await f.mod.copy(), false, 'nothing left to copy');
  assert.equal(f.copied.length, 1);
  assert.deepEqual(f.writes, [], 'storage was written');
});

test('the module never writes to storage or the console while open', () => {
  const f = fixture();
  const logged = [];
  const orig = { log: console.log, warn: console.warn, error: console.error, info: console.info, debug: console.debug };
  for (const k of Object.keys(orig)) console[k] = (...a) => logged.push(a);
  try { f.mod.open(SECRET); f.nodes.stored.checked = true; f.mod.storedChanged(); f.mod.close(); }
  finally { Object.assign(console, orig); }
  assert.deepEqual(f.writes, []);
  assert.deepEqual(logged, []);
});

test('a second key replaces the first and the first is gone', () => {
  const f = fixture();
  f.mod.open(SECRET);
  f.mod.open('ork_sk_live_ZZZZZZZZZZZZ_other');
  assert.equal(domHolds(f.nodes, SECRET), false);
  assert.equal(f.nodes.stored.checked, false);
});
