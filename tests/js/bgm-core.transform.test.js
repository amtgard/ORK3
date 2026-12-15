const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');

const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const fx = JSON.parse(fs.readFileSync(path.join(dir, 'transforms.json'), 'utf8'));

test('footprintBox of the fixture layout', () => {
  assert.deepEqual(C.footprintBox(fx.layout), fx.box);
});

test('place matches the hand-computed cases (same file the PHP suite reads)', () => {
  for (const c of fx.cases) {
    const r = C.place(fx.layout, c.t, fx.target_grid, fx.target_base);
    if (c.expect_doc === null) { assert.equal(r, null, c.name); continue; }
    assert.ok(r, c.name);
    assert.deepEqual(r.doc, c.expect_doc, c.name);
    assert.deepEqual(r.dropped, c.expect_dropped, c.name);
    assert.deepEqual(r.box, c.expect_box, c.name);
  }
});

test('four quarter turns and two mirrors are the identity', () => {
  const doc = JSON.parse(JSON.stringify(fx.layout));
  doc.labels = [doc.labels[0], doc.labels[2]];
  doc.annotations = doc.annotations.slice(0, 2);
  let cur = doc;
  for (let i = 0; i < 4; i++) {
    const r = C.place(cur, { rot: 90, mirror: false, dx: 3, dy: 2 }, fx.target_grid, null);
    assert.ok(r); assert.deepEqual(r.dropped, []);
    cur = r.doc;
  }
  const flat = C.place(doc, { rot: 0, mirror: false, dx: 3, dy: 2 }, fx.target_grid, null).doc;
  assert.deepEqual(cur, flat);
  const once = C.place(doc, { rot: 0, mirror: true, dx: 3, dy: 2 }, fx.target_grid, null).doc;
  const twice = C.place(once, { rot: 0, mirror: true, dx: 3, dy: 2 }, fx.target_grid, null).doc;
  assert.deepEqual(twice, flat);
});
