const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Core = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
const Store = require('../../orkui/template/default/script/battlegame-map/bgm-store.js');
Core.configure(JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', 'catalog-map.json'), 'utf8')));

const settle = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); };

function setup(sendImpl, extra) {
  const doc = Core.newField(100, 100, 'rect');
  const calls = [];
  const send = (json, rev) => { calls.push({ json, rev }); return sendImpl(calls.length, json, rev); };
  const store = Store.create(Object.assign({ doc, rev: 1, send, core: Core, debounceMs: 800 }, extra || {}));
  const edit = (x) => Core.addElement(store.doc(), 'features', { type: 'tree', shape: { kind: 'point', x, y: 10 } }).doc;
  return { store, calls, edit, doc };
}

test('three applies inside the debounce window make one save', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { store, calls, edit } = setup(async () => ({ status: 0, rev: 1, warnings: [] }));
  store.apply(edit(10), 'a');
  t.mock.timers.tick(300);
  store.apply(edit(11), 'b');
  t.mock.timers.tick(300);
  store.apply(edit(12), 'c');
  assert.equal(store.status().state, 'dirty');
  assert.equal(calls.length, 0);
  t.mock.timers.tick(799);
  assert.equal(calls.length, 0);
  t.mock.timers.tick(1);
  assert.equal(calls.length, 1);
  assert.equal(store.status().state, 'saving');
  await settle();
  assert.equal(store.status().state, 'saved');
  assert.equal(store.hasUnsaved(), false);
  assert.equal(JSON.parse(calls[0].json).layers[1].elements.length, 3);
});

test('an apply during an in-flight save is sent next with the version the save returned', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  let release;
  const { store, calls, edit } = setup((n) => (n === 1 ? new Promise((r) => { release = r; }) : Promise.resolve({ status: 0, rev: 3, created: true })));
  store.apply(edit(10), 'a');
  t.mock.timers.tick(800);
  assert.equal(calls.length, 1);
  store.apply(edit(11), 'b');            // while the first request is out
  t.mock.timers.tick(5000);
  assert.equal(calls.length, 1, 'only one request in flight');
  release({ status: 0, rev: 2, created: true });
  await settle();
  assert.equal(calls.length, 2);
  assert.deepEqual(calls.map((c) => c.rev), [1, 2], 'the second goes out with the revision the first returned');
  assert.equal(JSON.parse(calls[1].json).layers[1].elements.length, 2);
  await settle();
  assert.equal(store.status().state, 'saved');
  assert.equal(store.rev(), 3);
});

test('a refused save keeps the document, shows the server message and does not retry by itself', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { store, calls, edit } = setup(async (n) => (n === 1 ? { status: 1, error: 'This drawing has a problem: out_of_grid.', errors: ['out_of_grid layers[1].elements[0].shape'] } : { status: 0, rev: 1 }));
  store.apply(edit(10), 'a');
  t.mock.timers.tick(800);
  await settle();
  assert.equal(store.status().state, 'error');
  assert.match(store.status().message, /out_of_grid/);
  assert.equal(store.doc().layers[1].elements.length, 1, 'the local drawing is kept');
  t.mock.timers.tick(60000);
  assert.equal(calls.length, 1, 'no automatic retry');
  assert.equal(store.hasUnsaved(), true);
  store.apply(edit(11), 'b');            // the next edit tries again
  t.mock.timers.tick(800);
  await settle();
  assert.equal(calls.length, 2);
  assert.equal(store.status().state, 'saved');
});

test('stale stops every further save', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { store, calls, edit } = setup(async () => ({ status: 1, stale: true, error: 'This field was changed elsewhere. Reload to see it.' }));
  store.apply(edit(10), 'a');
  t.mock.timers.tick(800);
  await settle();
  assert.equal(store.status().state, 'stale');
  store.apply(edit(11), 'b');
  t.mock.timers.tick(60000);
  await store.retry();
  await store.flush();
  assert.equal(calls.length, 1);
  assert.equal(store.status().state, 'stale');
  assert.equal(store.hasUnsaved(), true, 'unsaved work is still reported (the page warns before leaving)');
});

test('a network error shows Retry and retry() resends the latest document once', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { store, calls, edit } = setup(async (n) => { if (n === 1) throw new Error('offline'); return { status: 0, rev: 1 }; });
  store.apply(edit(10), 'a');
  t.mock.timers.tick(800);
  await settle();
  assert.equal(store.status().state, 'error');
  assert.equal(store.status().message, 'Could not save. Retry?');
  await store.retry();
  assert.equal(calls.length, 2);
  assert.equal(calls[1].json, calls[0].json);
  assert.equal(store.status().state, 'saved');
});

test('undo after a save schedules a save of the undone document', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { store, calls, edit } = setup(async () => ({ status: 0, rev: 1 }));
  store.apply(edit(10), 'a');
  t.mock.timers.tick(800);
  await settle();
  assert.equal(store.status().state, 'saved');
  assert.equal(store.canUndo(), true);
  store.undo();
  assert.equal(store.doc().layers[1].elements.length, 0);
  assert.equal(store.status().state, 'dirty');
  t.mock.timers.tick(800);
  await settle();
  assert.equal(calls.length, 2);
  assert.equal(JSON.parse(calls[1].json).layers[1].elements.length, 0);
  assert.equal(store.canRedo(), true);
  store.redo();
  assert.equal(store.doc().layers[1].elements.length, 1);
});

test('an unchanged document is not an edit; flush saves now and settles; events fire', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { store, calls, edit, doc } = setup(async () => ({ status: 0, rev: 2, warnings: ['playable_on_edge playable'] }));
  const seen = [];
  const off = store.on('status', (s) => seen.push(s.state));
  let changes = 0;
  store.on('change', () => changes++);
  assert.equal(store.apply(JSON.parse(JSON.stringify(doc)), 'nothing'), false);
  assert.equal(store.canUndo(), false);
  store.apply(edit(10), 'a');
  const p = store.flush();
  await p;
  assert.equal(calls.length, 1, 'flush does not wait for the debounce');
  assert.deepEqual(seen, ['dirty', 'saving', 'saved']);
  assert.deepEqual(store.status().warnings, ['playable_on_edge playable']);
  assert.equal(changes, 1);
  off();
  store.apply(edit(11), 'b');
  assert.deepEqual(seen, ['dirty', 'saving', 'saved'], 'unsubscribed');
});

test('adopt replaces the document without making it dirty or undoable', () => {
  const { store, doc } = setup(async () => ({ status: 0, rev: 1 }));
  const other = Core.newField(50, 50, 'rect');
  store.adopt(other, 4);
  assert.equal(store.rev(), 4);
  assert.equal(store.hasUnsaved(), false);
  assert.equal(store.canUndo(), false);
  assert.deepEqual(store.doc(), other);
  assert.notDeepEqual(store.doc(), doc);
});

test('a read-only store (a stale save) refuses edits, undo and redo and keeps what it has', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { store, calls, edit } = setup(async () => ({ status: 0, rev: 1, warnings: [] }));
  assert.equal(store.apply(edit(10), 'a'), true);
  store.setReadOnly(true);
  assert.equal(store.isReadOnly(), true);
  const kept = JSON.stringify(store.doc());
  assert.equal(store.apply(edit(11), 'b'), false);
  assert.equal(store.undo(), false);
  assert.equal(store.redo(), false);
  assert.equal(JSON.stringify(store.doc()), kept);
  store.setReadOnly(false);
  assert.equal(store.undo(), true);
  assert.equal(calls.length, 0);
});

test('a stale answer stops saving and leaves the local document intact for a recovery copy', async (t) => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { store, calls, edit } = setup(async () => ({ status: 1, stale: true, error: 'Changed elsewhere.' }));
  store.apply(edit(10), 'a');
  t.mock.timers.tick(800);
  await settle();
  assert.equal(store.status().state, 'stale');
  const local = JSON.stringify(store.doc());
  assert.equal(JSON.parse(local).layers[1].elements.length, 1, 'the local version is still there to be saved to storage');
  assert.equal(store.hasUnsaved(), true);
  store.apply(edit(12), 'b');
  t.mock.timers.tick(5000);
  assert.equal(calls.length, 1, 'nothing more is sent');
});
