// Regression tests for the phase 5 review (m2 to m6, n1 to n3). Written before the fixes.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
C.configure(JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', 'catalog-map.json'), 'utf8')));

const clone = (v) => JSON.parse(JSON.stringify(v));
const fx = (n) => JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', n + '.json'), 'utf8'));

test('m2: errors are cut at 50 and one too_many_errors is added', () => {
  const doc = clone(fx('field-valid-rect').doc);
  doc.labels = Array.from({ length: 90 }, (_, i) => ({ id: 'l' + (i + 1), text: '', at: [1, 1] }));
  const r = C.validateField(doc);
  assert.equal(r.errors.length, 51);
  assert.deepEqual(r.errors[50], { code: 'too_many_errors', path: '' });
  assert.equal(r.clean, null);
  assert.deepEqual(C.capErrors([{ code: 'a', path: '' }]), [{ code: 'a', path: '' }]);
});

test('m4: a lone surrogate is bad_text, in decode and in a direct edit; a real pair is fine', () => {
  const lone = C.decode('{"a":"\\ud800"}');
  assert.deepEqual([lone.ok, lone.errors], [false, [{ code: 'bad_text', path: '' }]]);
  assert.equal(C.decode('{"a":"\\udc00x"}').ok, false);
  assert.equal(C.decode('{"a":"\\ud83d\\ude00"}').ok, true, 'a proper pair');
  const doc = clone(fx('field-valid-rect').doc);
  doc.labels = [{ id: 'l1', text: 'x\ud800', at: [1, 1] }];
  assert.deepEqual(C.validateField(doc).errors, [{ code: 'bad_text', path: 'labels[0].text' }]);
  doc.labels[0].text = 'ok 😀';
  assert.deepEqual(C.validateField(doc).errors, []);
});

test('m6: an edit that adds a second error of a kind already present is a new problem', () => {
  const d = C.newField(100, 100, 'rect');
  const broken = clone(d);
  broken.labels = [{ id: 'l1', text: '', at: [1, 1] }];
  const worse = clone(broken);
  worse.labels.push({ id: 'l2', text: '', at: [2, 2] });
  assert.equal(C.newProblems(d, broken).length, 1, 'the first one is new');
  assert.deepEqual(C.newProblems(broken, broken), [], 'nothing new when nothing changed');
  assert.equal(C.newProblems(broken, worse).length, 1, 'the second label_empty is reported');
  const fewer = clone(worse);
  fewer.labels.shift();
  assert.deepEqual(C.newProblems(worse, fewer), [], 'a path shift from deleting an earlier item is not a new problem');
});

test('m5: a crop that removes every playable cell is refused by resizeCanvas', () => {
  const d = C.newField(100, 100, 'rect');           // 32 x 32, playable 6..25
  assert.throws(() => C.resizeCanvas(d, { left: -26 }), (e) => e instanceof RangeError && e.message === 'playable');
  assert.doesNotThrow(() => C.resizeCanvas(d, { left: -10 }));
});

test('n1: a deeply nested document is too_deep, not a stack overflow', () => {
  const raw = '{"a":' + '['.repeat(130000) + ']'.repeat(130000) + '}';
  const r = C.decode(raw);
  assert.deepEqual([r.ok, r.errors.map((e) => e.code)], [false, ['too_deep']]);
});

test('n2: moving a label also stops at the edge for its leader end', () => {
  const d = C.newField(100, 100, 'rect');
  const lab = C.addLabel(d, { text: 'Gate', at: [5, 5], leader: { to: [d.grid.w + 8, 5], arrow: false } });
  const r = C.moveElements(lab.doc, [lab.id], 6, 0);
  assert.equal(r.clamped, true, 'the leader end would pass the label margin');
  assert.deepEqual(C.validateField(r.doc).errors, [], 'so the result is still valid');
  assert.deepEqual(r.doc.labels[0].leader.to, [d.grid.w + 10, 5]);
});

test('n3: a pasted label whose leader points outside the clipboard drops the leader', () => {
  let d = C.newField(100, 100, 'rect');
  const a = C.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 8, y: 8 } });
  const b = C.addElement(a.doc, 'features', { type: 'tree', shape: { kind: 'point', x: 12, y: 12 } });
  const lab = C.addLabel(b.doc, { text: 'Oak', attach: a.id, offset: [0, 1], leader: { to_element: b.id, arrow: true } });
  const clip = C.copyElements(lab.doc, [a.id]);
  const p = C.pasteElements(lab.doc, clip, 2, 2);
  const pasted = p.doc.labels.find((l) => l.attach === p.ids[0]);
  assert.ok(pasted, 'the attached label came along');
  assert.equal(pasted.leader, undefined, 'its leader pointed at an element that was not copied');
  assert.deepEqual(C.validateField(p.doc).errors, []);
  // When the target is in the clipboard too, it is remapped.
  const both = C.pasteElements(lab.doc, C.copyElements(lab.doc, [a.id, b.id]), 2, 2);
  const l2 = both.doc.labels.find((l) => l.attach === both.ids[0]);
  assert.equal(l2.leader.to_element, both.ids[1]);
});
