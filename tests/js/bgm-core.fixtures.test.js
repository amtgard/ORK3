// The JS validator must reach the same verdict as PHP's BattleGameMap on every shared fixture.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');

const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));

function raw(fx) {
  if (fx.raw === '@oversize') return '{"schema":1,"pad":"' + 'x'.repeat(262200) + '"}';
  return fx.raw !== undefined && fx.raw !== null ? fx.raw : JSON.stringify(fx.doc);
}
/** expect.clean: [{layer, el, key, value | absent}] checked against the clean document. */
function assertCleanKeeps(clean, fx) {
  for (const c of fx.expect.clean || []) {
    const el = clean.layers[c.layer].elements[c.el];
    if (c.absent) assert.ok(!Object.prototype.hasOwnProperty.call(el, c.key), fx.name + ' ' + c.key);
    else assert.deepEqual(el[c.key], c.value, fx.name + ' ' + c.key);
  }
}
const fmt = (list) => list.map((e) => (e.code + ' ' + e.path).trim()).sort();

const files = fs.readdirSync(dir).filter((f) => f.endsWith('.json') && f !== 'catalog-map.json');
let used = 0;
for (const f of files) {
  const fx = JSON.parse(fs.readFileSync(path.join(dir, f), 'utf8'));
  if (fx.kind !== 'field') continue;
  used++;
  test('fixture ' + f.replace('.json', ''), () => {
    const want = fx.expect.errors.slice().sort();
    const d = C.decode(raw(fx));
    if (!d.ok) { assert.deepEqual(fmt(d.errors), want, fx.name); return; }
    const r = C.validateField(d.doc);
    assert.deepEqual(fmt(r.errors), want, fx.name);
    assert.deepEqual(fmt(r.warnings), fx.expect.warnings.slice().sort(), fx.name);
    if (!r.errors.length) {
      for (const [k, v] of Object.entries(fx.expect.summary || {})) assert.equal(r.summary[k], v, k + ' in ' + fx.name);
      assert.ok(r.clean);
      assertCleanKeeps(r.clean, fx);
    } else {
      assert.equal(r.clean, null);
    }
  });
}

let usedLayouts = 0;
const baseOf = (name) => (name ? C.validateField(JSON.parse(fs.readFileSync(path.join(dir, name + '.json'), 'utf8')).doc).clean : null);
for (const f of files) {
  const fx = JSON.parse(fs.readFileSync(path.join(dir, f), 'utf8'));
  if (fx.kind !== 'layout') continue;
  usedLayouts++;
  test('layout fixture ' + f.replace('.json', ''), () => {
    const want = fx.expect.errors.slice().sort();
    const d = C.decode(raw(fx));
    assert.ok(d.ok, fx.name);
    const base = baseOf(fx.base);
    const r = C.validateLayout(d.doc, base, fx.refs);
    assert.deepEqual(fmt(r.errors), want, fx.name);
    if (r.errors.length) { assert.equal(r.clean, null); return; }
    for (const [k, v] of Object.entries(fx.expect.summary || {})) assert.equal(r.summary[k], v, k + ' in ' + fx.name);
    assertCleanKeeps(r.clean, fx);
    const again = C.validateLayout(JSON.parse(JSON.stringify(r.clean)), base, fx.refs);
    assert.deepEqual(again.errors, []);
    assert.deepEqual(again.clean, r.clean);
    if (fx.game) {
      const roles = C.layoutRoles(r.clean, base);
      assert.deepEqual(fmt(C.layoutWarnings(r.clean, roles, fx.game, base)), fx.expect.warnings.slice().sort(), fx.name);
    }
  });
}
test('there are at least 30 layout fixtures', () => assert.ok(usedLayouts >= 30, 'found ' + usedLayouts));

test('there are at least 24 field fixtures', () => assert.ok(used >= 24, 'found ' + used));

test('clean drops unknown keys and is idempotent', () => {
  const fx = JSON.parse(fs.readFileSync(path.join(dir, 'field-clean-drops-unknown.json'), 'utf8'));
  const r = C.validateField(fx.doc);
  assert.equal(r.errors.length, 0);
  assert.doesNotMatch(JSON.stringify(r.clean), /zzz_/);
  const again = C.validateField(JSON.parse(JSON.stringify(r.clean)));
  assert.deepEqual(again.errors, []);
  assert.deepEqual(again.clean, r.clean);
});

test('text is stripped of control characters and trimmed', () => {
  const fx = JSON.parse(fs.readFileSync(path.join(dir, 'field-valid-rect.json'), 'utf8'));
  const doc = JSON.parse(JSON.stringify(fx.doc));
  doc.labels = [{ id: 'l1', text: ' \u0007 Hello\u0000 world  ', at: [1, 1] }];
  const r = C.validateField(doc);
  assert.deepEqual(r.errors, []);
  assert.equal(r.clean.labels[0].text, 'Hello world');
});

test('a document that is not an object is bad_json', () => {
  assert.deepEqual(C.validateField([]).errors.map((e) => e.code), ['bad_json']);
  assert.equal(C.decode('[1]').ok, false);
  assert.equal(C.decode('  {"a":1}').ok, true);
});
