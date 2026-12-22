const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
C.configure(JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', 'catalog-map.json'), 'utf8')));

const clone = (v) => JSON.parse(JSON.stringify(v));
const roles = (d) => C.cellRoles(d);
const cellsOf = (d, x0, y0, x1, y1) => { const out = []; for (let y = y0; y <= y1; y++) for (let x = x0; x <= x1; x++) out.push([x, y]); return out; };

test('newField(200, 150, rect) is 52 x 42 with 40 x 30 playable cells and validates clean', () => {
  const d = C.newField(200, 150, 'rect');
  assert.deepEqual(d.grid, { w: 52, h: 42 });
  assert.equal(C.setCount(roles(d).playable), 1200);
  const r = C.validateField(d);
  assert.deepEqual(r.errors, []);
  assert.deepEqual(r.warnings, []);
});

test('newField l-shape removes the top-right quarter, blank has a valid starter, big fields clamp to 120', () => {
  const l = C.newField(200, 150, 'l');
  assert.equal(C.setCount(roles(l).playable), 1200 - 20 * 15);
  assert.deepEqual(C.validateField(l).errors, []);
  assert.equal(C.components(roles(l).playable, 52, 42), 1);
  const b = C.newField(100, 100, 'blank');
  assert.equal(C.setCount(roles(b).playable), 4);
  assert.deepEqual(C.validateField(b).errors, []);
  const big = C.newField(5000, 5000, 'rect');
  assert.deepEqual(big.grid, { w: 120, h: 120 });
  assert.deepEqual(C.validateField(big).errors, []);
  const tiny = C.newField(5, 5, 'rect');
  assert.ok(tiny.grid.w >= 4 && tiny.grid.h >= 4);
  assert.deepEqual(C.validateField(tiny).errors, []);
});

test('painting playable over a no-go zone skips those cells; painting no-go removes playable cells', () => {
  let d = C.newField(100, 100, 'rect');                  // 32 x 32 canvas, playable x,y 6..25
  const ng = C.addNogo(d, 'Pit', 'Deep', cellsOf(d, 10, 10, 12, 12));
  d = ng.doc;
  assert.equal(roles(d).playable[10 * 32 + 11], 0, 'cut out of playable');
  const painted = C.paintCells(d, 'playable', cellsOf(d, 8, 8, 14, 14), 'add');
  assert.equal(roles(painted).playable[11 * 32 + 11], 0, 'still not playable under the zone');
  assert.equal(roles(painted).playable[8 * 32 + 8], 1);
  assert.deepEqual(C.validateField(painted).errors, []);
  const more = C.paintCells(painted, { nogo: ng.id }, cellsOf(d, 13, 10, 13, 12), 'add');
  assert.equal(roles(more).playable[11 * 32 + 13], 0);
  assert.equal(C.setCount(roles(more).nogo), 12);
  assert.deepEqual(C.validateField(more).errors, []);
});

test('erasing a no-go zone or a cells element to nothing removes it', () => {
  let d = C.newField(100, 100, 'rect');
  const ng = C.addNogo(d, 'Pit', '', cellsOf(d, 10, 10, 11, 10));
  d = ng.doc;
  assert.equal(C.paintCells(d, { nogo: ng.id }, cellsOf(d, 10, 10, 11, 10), 'erase').nogo.length, 0);
  const el = C.addElement(d, 'terrain', { type: 'mud', shape: { kind: 'cells', runs: [[8, 8, 9]] } });
  assert.equal(el.id, 'e1');
  const lab = C.addLabel(el.doc, { text: 'Bog', attach: el.id, offset: [0, 0] });
  const gone = C.paintCells(lab.doc, { element: el.id }, [[8, 8], [9, 8]], 'erase');
  assert.equal(gone.layers[0].elements.length, 0);
  assert.equal(gone.labels.length, 0, 'its attached label goes too');
  assert.deepEqual(C.validateField(gone).errors, []);
});

test('moveElements clamps at the grid edge and reports it', () => {
  let d = C.newField(100, 100, 'rect');            // 32 x 32
  const a = C.addElement(d, 'features', { type: 'structure', shape: { kind: 'rect', x: 26, y: 5, w: 5, h: 3 } });
  const r = C.moveElements(a.doc, [a.id], 5, 0);
  assert.equal(r.clamped, true);
  assert.equal(C.findElement(r.doc, a.id).el.shape.x, 27, 'moved only as far as the edge');
  assert.deepEqual(C.validateField(r.doc).errors, []);
  const free = C.moveElements(a.doc, [a.id], -3, 2);
  assert.equal(free.clamped, false);
  assert.deepEqual([C.findElement(free.doc, a.id).el.shape.x, C.findElement(free.doc, a.id).el.shape.y], [23, 7]);
  // Input is untouched.
  assert.equal(C.findElement(a.doc, a.id).el.shape.x, 26);
});

test('moveElements moves a group, cell shapes, labels placed by position, and a no-go zone cuts playable', () => {
  let d = C.newField(100, 100, 'rect');
  const t = C.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 10, y: 10 } });
  const f = C.addElement(t.doc, 'features', { type: 'fence', shape: { kind: 'line', points: [[8, 8], [12, 8]] } });
  const m = C.addElement(f.doc, 'terrain', { type: 'mud', shape: { kind: 'cells', runs: [[12, 10, 11]] } });
  const p = C.addElement(m.doc, 'terrain', { type: 'woods', shape: { kind: 'polygon', points: [[14, 14], [18, 14], [16, 18]], fill: true } });
  const l = C.addLabel(p.doc, { text: 'Free', at: [20.0, 20.0] });
  const att = C.addLabel(l.doc, { text: 'Tree', attach: t.id, offset: [0, -1] });
  const ng = C.addNogo(att.doc, 'Zone', '', cellsOf(att.doc, 20, 8, 21, 9));
  const moved = C.moveElements(ng.doc, [t.id, f.id, m.id, p.id, l.id, ng.id], 1, 2).doc;
  assert.deepEqual(C.findElement(moved, t.id).el.shape, { kind: 'point', x: 11, y: 12 });
  assert.deepEqual(C.findElement(moved, f.id).el.shape.points, [[9, 10], [13, 10]]);
  assert.deepEqual(C.findElement(moved, m.id).el.shape.runs, [[14, 11, 12]]);
  assert.deepEqual(C.findElement(moved, p.id).el.shape.points, [[15, 16], [19, 16], [17, 20]]);
  assert.deepEqual(C.findLabel(moved, l.id).at, [21, 22]);
  assert.deepEqual(C.findLabel(moved, att.id).attach, t.id, 'attached labels follow their element by reference');
  assert.deepEqual(C.findNogo(moved, ng.id).runs, [[10, 21, 22], [11, 21, 22]]);
  assert.deepEqual(C.validateField(moved).errors, []);
});

test('resizeCanvas shifts contents, clips runs and drops what no longer fits', () => {
  let d = C.newField(100, 100, 'rect');            // 32 x 32, playable 6..25
  const tree = C.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 5, y: 5 } });
  const top = C.addElement(tree.doc, 'features', { type: 'tree', shape: { kind: 'point', x: 9, y: 0 } });
  const r = C.resizeCanvas(top.doc, { left: 2, top: -1 });
  assert.deepEqual(C.findElement(r.doc, tree.id).el.shape, { kind: 'point', x: 7, y: 4 });
  assert.deepEqual(r.dropped, [top.id]);
  assert.deepEqual(r.doc.grid, { w: 34, h: 31 });
  assert.equal(C.setCount(roles(r.doc).playable), 400, 'row 0 was not playable, so nothing playable is lost');
  assert.deepEqual(C.validateField(r.doc).errors, []);
});

test('resizeCanvas keeps attached labels with a surviving element, drops them with a dropped one, and throws past the limits', () => {
  let d = C.newField(100, 100, 'rect');
  const t = C.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 0, y: 0 } });
  const l = C.addLabel(t.doc, { text: 'Edge tree', attach: t.id, offset: [0, 1] });
  const far = C.addLabel(l.doc, { text: 'Far', at: [-9.5, 3.0] });
  const r = C.resizeCanvas(far.doc, { left: -1 });
  assert.deepEqual(r.dropped.sort(), [t.id, l.id, far.id].sort());
  assert.throws(() => C.resizeCanvas(d, { right: 200 }), RangeError);
  assert.throws(() => C.resizeCanvas(d, { top: -30 }), RangeError);
  const grown = C.resizeCanvas(d, { top: 3, right: 1, bottom: 2, left: 4 });
  assert.deepEqual(grown.doc.grid, { w: 37, h: 37 });
  assert.deepEqual(grown.dropped, []);
});

test('removeElements removes attached labels and clears leaders pointing at them', () => {
  let d = C.newField(100, 100, 'rect');
  const a = C.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 10, y: 10 } });
  const b = C.addElement(a.doc, 'features', { type: 'bench', shape: { kind: 'point', x: 12, y: 10 } });
  const l1 = C.addLabel(b.doc, { text: 'on a', attach: a.id });
  const l2 = C.addLabel(l1.doc, { text: 'to a', at: [5.0, 5.0], leader: { to_element: a.id, arrow: true } });
  const r = C.removeElements(l2.doc, [a.id]);
  assert.equal(C.findLabel(r, l1.id), null);
  assert.equal(C.findLabel(r, l2.id).leader, undefined);
  assert.deepEqual(C.validateField(r).errors, []);
  assert.equal(C.findElement(r, b.id).el.id, b.id);
});

test('ids are the smallest unused', () => {
  let d = C.newField(100, 100, 'rect');
  const a = C.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 10, y: 10 } });
  const b = C.addElement(a.doc, 'features', { type: 'tree', shape: { kind: 'point', x: 11, y: 10 } });
  const c = C.removeElements(b.doc, [a.id]);
  assert.equal(C.nextId(c, 'e'), 'e1');
  assert.equal(C.nextId(c, 'n'), 'n1');
});

test('history: undo, redo, branch drop, no-op pushes, step limit', () => {
  const h = C.createHistory();
  h.push('a', 'b', 'one'); h.push('b', 'c', 'two'); h.push('c', 'd', 'three');
  assert.equal(h.undo(), 'c'); assert.equal(h.undo(), 'b');
  assert.ok(h.canRedo());
  h.push('b', 'x', 'four');
  assert.equal(h.canRedo(), false);
  assert.equal(h.undo(), 'b');
  assert.equal(h.redo(), 'x');
  assert.equal(h.push('x', 'x', 'nothing'), false);
  assert.equal(h.size(), 2);
  const lim = C.createHistory();
  for (let i = 0; i < 101; i++) lim.push('s' + i, 's' + (i + 1), 'n');
  assert.equal(lim.size(), 100);
  let n = 0; while (lim.undo() !== null) n++;
  assert.equal(n, 100);
  const small = C.createHistory(100, 100);
  for (let i = 0; i < 10; i++) small.push('x'.repeat(30) + i, 'y'.repeat(30) + i, 'n');
  assert.ok(small.size() <= 2, 'the byte limit drops the oldest');
  assert.equal(small.canUndo(), true);
  h.clear();
  assert.equal(h.canUndo() || h.canRedo(), false);
});

test('copy and paste assign fresh ids, bring attached labels, and leave the input alone', () => {
  let d = C.newField(100, 100, 'rect');
  const a = C.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 10, y: 10 } });
  const l = C.addLabel(a.doc, { text: 'Oak', attach: a.id, offset: [0, 1] });
  const before = clone(l.doc);
  const clip = C.copyElements(l.doc, [a.id]);
  const p = C.pasteElements(l.doc, clip, 2, 1);
  assert.deepEqual(l.doc, before, 'input unchanged');
  assert.deepEqual(p.ids, ['e2']);
  assert.deepEqual(C.findElement(p.doc, 'e2').el.shape, { kind: 'point', x: 12, y: 11 });
  assert.equal(p.doc.labels.length, 2);
  assert.equal(p.doc.labels[1].attach, 'e2');
  assert.notEqual(p.doc.labels[1].id, p.doc.labels[0].id);
  assert.deepEqual(C.validateField(p.doc).errors, []);
});

test('hit testing prefers labels, then features, no-go zones and terrain; locked layers are skipped', () => {
  let d = C.newField(100, 100, 'rect');
  const terr = C.addElement(d, 'terrain', { type: 'water', shape: { kind: 'rect', x: 8, y: 8, w: 6, h: 6 } });
  const tree = C.addElement(terr.doc, 'features', { type: 'tree', shape: { kind: 'point', x: 10, y: 10 } });
  const fence = C.addElement(tree.doc, 'features', { type: 'fence', shape: { kind: 'line', points: [[8, 13], [14, 13]] } });
  const ng = C.addNogo(fence.doc, 'Pit', '', cellsOf(fence.doc, 12, 9, 13, 10));
  const lab = C.addLabel(ng.doc, { text: 'Hello', at: [20.0, 20.0] });
  const doc = lab.doc;
  assert.deepEqual(C.hitTest(doc, 10.5, 10.5), { kind: 'element', id: tree.id });
  assert.deepEqual(C.hitTest(doc, 11, 13.2), { kind: 'element', id: fence.id });
  assert.deepEqual(C.hitTest(doc, 12.5, 9.5), { kind: 'nogo', id: ng.id });
  assert.deepEqual(C.hitTest(doc, 9.5, 9.5), { kind: 'element', id: terr.id });
  assert.deepEqual(C.hitTest(doc, 20, 20), { kind: 'label', id: lab.id });
  assert.equal(C.hitTest(doc, 30, 30), null);
  assert.deepEqual(C.hitTest(doc, 10.5, 10.5, { locked: { features: true } }), { kind: 'element', id: terr.id });
  assert.deepEqual(C.idsInRect(doc, [9, 9, 11, 11]).sort(), [terr.id, tree.id].sort());
  assert.deepEqual(C.idsInRect(doc, [0, 0, 40, 40], { locked: { labels: true, terrain: true } }).sort(), [fence.id, ng.id, tree.id].sort());
});

test('newProblems reports only what an edit introduced', () => {
  const d = C.newField(100, 100, 'rect');
  const bad = C.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 99, y: 99 } });
  assert.deepEqual(C.newProblems(d, bad.doc), ['out_of_grid layers[1].elements[0].shape']);
  assert.deepEqual(C.newProblems(bad.doc, bad.doc), []);
});

test('size helpers', () => {
  const d = C.newField(200, 150, 'rect');
  assert.equal(C.playableSqFt(d), 1200 * 25);
  assert.equal(C.sizeText(d), '260 × 210 ft');
});

test('paste keeps the group on the canvas by reducing the offset', () => {
  let d = C.newField(100, 100, 'rect');           // 32 x 32
  const a = C.addElement(d, 'features', { type: 'structure', shape: { kind: 'rect', x: 28, y: 28, w: 3, h: 3 } });
  const clip = C.copyElements(a.doc, [a.id]);
  const p = C.pasteElements(a.doc, clip, 5, 5);
  const shape = C.findElement(p.doc, p.ids[0]).el.shape;
  assert.deepEqual([shape.x, shape.y], [29, 29], 'moved only as far as the edge allows');
  assert.deepEqual(C.validateField(p.doc).errors, []);
  const q = C.pasteElements(a.doc, clip, -50, 0);
  assert.equal(C.findElement(q.doc, q.ids[0]).el.shape.x, 0);
});
