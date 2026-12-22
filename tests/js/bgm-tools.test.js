const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Core = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
const Store = require('../../orkui/template/default/script/battlegame-map/bgm-store.js');
const Tools = require('../../orkui/template/default/script/battlegame-map/bgm-tools.js');
Core.configure(JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', 'catalog-map.json'), 'utf8')));

const ROLE_PLAYABLE = { kind: 'role', role: 'playable' };
const ROLE_NOGO = { kind: 'role', role: 'nogo' };
const T = (layer, type) => ({ kind: 'type', layer, type });

function setup(over) {
  over = over || {};
  const store = Store.create({ doc: over.doc || Core.newField(100, 100, 'rect'), version: 1, send: async () => ({ status: 0, version: 1 }), core: Core, debounceMs: 1 });
  const state = { armed: null, erase: false, brush: 1, locked: {}, hidden: {}, selection: new Set(), ghost: null, status: [], asked: [], answer: 'Hello', now: 1000, ring: 20, ppc: 16 };
  const ctx = {
    store, armed: () => state.armed, erase: () => state.erase, brush: () => state.brush, locked: () => state.locked, hidden: () => state.hidden,
    selection: () => state.selection, setSelection: (ids) => { state.selection = new Set(ids); },
    ghost: (g) => { state.ghost = g; }, status: (m) => state.status.push(m), pxPerCell: () => state.ppc, ring: () => state.ring,
    now: () => state.now, ask: (o) => { state.asked.push(o); return Promise.resolve(state.answer); }
  };
  const tools = Tools.createHandlers(ctx);
  const P = (x, y, extra) => Object.assign({ x: x + 0.5, y: y + 0.5, cx: x, cy: y, kx: Math.round(x + 0.5), ky: Math.round(y + 0.5), shift: false }, extra || {});
  const K = (x, y, extra) => Object.assign({ x, y, cx: Math.floor(x), cy: Math.floor(y), kx: Math.round(x), ky: Math.round(y), shift: false }, extra || {});
  const drag = (tool, a, b) => { tool.down(a); tool.move(b); tool.up(b); };
  return { store, state, tools, P, K, drag, playable: () => Core.setCount(Core.cellRoles(store.doc()).playable) };
}

test('painting playable is one undo step; erase takes cells away', () => {
  const s = setup();
  const before = s.playable();            // 20 x 20 on a 32 x 32 canvas: x, y in 6..25
  s.state.armed = ROLE_PLAYABLE;
  s.tools.paint.down(s.P(2, 2)); s.tools.paint.move(s.P(4, 2)); s.tools.paint.move(s.P(4, 3));
  assert.ok(s.state.ghost[0].cells.length >= 4, 'a ghost follows the stroke');
  s.tools.paint.up(s.P(4, 3));
  assert.equal(s.state.ghost, null);
  assert.equal(s.playable(), before + 4);
  assert.equal(s.store.canUndo(), true);
  s.store.undo();
  assert.equal(s.playable(), before);
  assert.equal(s.store.canUndo(), false, 'exactly one step');
  s.store.redo();
  s.state.armed = ROLE_PLAYABLE;
  s.drag(s.tools.erase, s.P(2, 2), s.P(3, 2));
  assert.equal(s.playable(), before + 2);
  assert.deepEqual(Core.validateField(s.store.doc()).errors, []);
});

test('a fast stroke leaves no gaps and a brush paints a square', () => {
  const s = setup();
  s.state.armed = ROLE_PLAYABLE; s.state.brush = 2;
  const before = s.playable();
  s.drag(s.tools.paint, s.P(1, 1), s.P(1, 5));
  assert.equal(s.playable(), before + 2 * 6, 'a 2-wide column, the brush reaching one row past the last cell');
  s.state.brush = 4;
  s.drag(s.tools.paint, s.P(10, 28), s.P(10, 28));
  assert.equal(s.playable(), before + 12 + 16);
});

test('a gesture that changes nothing commits nothing; escape cancels', () => {
  const s = setup();
  s.state.armed = ROLE_PLAYABLE;
  s.drag(s.tools.paint, s.P(10, 10), s.P(12, 12));        // already playable
  assert.equal(s.store.canUndo(), false);
  s.tools.paint.down(s.P(0, 0)); s.tools.paint.move(s.P(1, 0));
  s.tools.paint.cancel();
  assert.equal(s.state.ghost, null);
  s.tools.paint.up(s.P(1, 0));
  assert.equal(s.store.canUndo(), false);
  s.state.armed = null;
  s.tools.paint.down(s.P(0, 0)); s.tools.paint.up(s.P(0, 0));
  assert.match(s.state.status.pop(), /Pick what to draw/);
});

test('painting a no-go zone makes a named zone, selects it and cuts playable; more strokes extend the selected zone', () => {
  const s = setup();
  s.state.armed = ROLE_NOGO;
  const before = s.playable();
  s.drag(s.tools.paint, s.P(10, 10), s.P(11, 10));
  const d = s.store.doc();
  assert.equal(d.nogo.length, 1);
  assert.equal(d.nogo[0].name, 'No-go zone 1');
  assert.deepEqual(Array.from(s.state.selection), [d.nogo[0].id]);
  assert.equal(s.playable(), before - 2);
  s.drag(s.tools.paint, s.P(12, 10), s.P(12, 11));
  assert.equal(s.store.doc().nogo.length, 1, 'the selected zone grows');
  assert.equal(Core.setCount(Core.cellRoles(s.store.doc()).nogo), 4);
  s.state.selection = new Set();
  s.drag(s.tools.paint, s.P(20, 20), s.P(20, 20));
  assert.equal(s.store.doc().nogo.length, 2);
  assert.equal(s.store.doc().nogo[1].name, 'No-go zone 2');
  s.drag(s.tools.erase, s.P(10, 10), s.P(11, 10));
  assert.equal(Core.setCount(Core.cellRoles(s.store.doc()).nogo), 3);
  assert.deepEqual(Core.validateField(s.store.doc()).errors, []);
});

test('terrain: paint makes a cells element and merges into the selected one; erase removes from every element of the type', () => {
  const s = setup();
  s.state.armed = T('terrain', 'water');
  s.drag(s.tools.paint, s.P(8, 8), s.P(10, 8));
  let d = s.store.doc();
  assert.equal(d.layers[0].elements.length, 1);
  assert.equal(d.layers[0].elements[0].type, 'water');
  assert.equal(d.layers[0].elements[0].shape.kind, 'cells');
  s.drag(s.tools.paint, s.P(8, 9), s.P(9, 9));
  assert.equal(s.store.doc().layers[0].elements.length, 1);
  assert.equal(Core.setCount(Core.rasterizeArea(s.store.doc().layers[0].elements[0].shape, 32, 32)), 5);
  s.state.selection = new Set();
  s.drag(s.tools.paint, s.P(15, 15), s.P(15, 15));
  assert.equal(s.store.doc().layers[0].elements.length, 2, 'unselected: a new element');
  s.drag(s.tools.erase, s.P(15, 15), s.P(15, 15));
  assert.equal(s.store.doc().layers[0].elements.length, 1, 'an emptied element disappears');
  assert.deepEqual(Core.validateField(s.store.doc()).errors, []);
});

test('points: click places, drag places a row, duplicates are skipped, erase removes', () => {
  const s = setup();
  s.state.armed = T('features', 'tree');
  s.drag(s.tools.paint, s.P(10, 10), s.P(10, 10));
  assert.equal(s.store.doc().layers[1].elements.length, 1);
  assert.deepEqual(Array.from(s.state.selection), ['e1']);
  s.drag(s.tools.paint, s.P(8, 10), s.P(12, 10));
  assert.equal(s.store.doc().layers[1].elements.length, 5, 'one already stood at (10, 10)');
  s.drag(s.tools.paint, s.P(8, 10), s.P(8, 10));
  assert.match(s.state.status.pop(), /already one there/);
  s.drag(s.tools.erase, s.P(9, 10), s.P(10, 10));
  assert.equal(s.store.doc().layers[1].elements.length, 3);
  assert.equal(s.tools.paint.keyboardMode(), 'click');
  assert.match(s.tools.paint.hint(), /place a tree/);
});

test('a type that is only a line says so instead of painting', () => {
  const s = setup();
  s.state.armed = T('features', 'fence');
  s.drag(s.tools.paint, s.P(10, 10), s.P(12, 10));
  assert.match(s.state.status.pop(), /Line tool/);
  assert.equal(s.store.canUndo(), false);
});

test('locked or hidden layers refuse edits with a message', () => {
  const s = setup();
  s.state.armed = ROLE_PLAYABLE; s.state.locked = { playable: true };
  s.drag(s.tools.paint, s.P(2, 2), s.P(3, 2));
  assert.match(s.state.status.pop(), /Playable is locked or hidden/);
  s.state.locked = {}; s.state.hidden = { features: true }; s.state.armed = T('features', 'tree');
  s.drag(s.tools.paint, s.P(10, 10), s.P(10, 10));
  assert.match(s.state.status.pop(), /Features is locked or hidden/);
  s.state.armed = T('features', 'wall');
  s.drag(s.tools.line, s.K(3, 3), s.K(6, 3));
  assert.match(s.state.status.pop(), /locked or hidden/);
  assert.equal(s.store.canUndo(), false);
});

test('rect: playable cells, a water rect element, cells for a type without rect, a hint for a tree', () => {
  const s = setup();
  s.state.armed = ROLE_PLAYABLE;
  const before = s.playable();
  s.drag(s.tools.rect, s.P(0, 0), s.P(2, 1));
  assert.equal(s.playable(), before + 6);
  s.state.armed = T('terrain', 'water');
  s.drag(s.tools.rect, s.P(8, 8), s.P(11, 9));
  const el = s.store.doc().layers[0].elements[0];
  assert.deepEqual(el.shape, { kind: 'rect', x: 8, y: 8, w: 4, h: 2 });
  s.state.armed = T('features', 'bench');
  s.drag(s.tools.rect, s.P(14, 14), s.P(15, 15));
  assert.match(s.state.status.pop(), /Paint tool/);
  s.state.armed = ROLE_PLAYABLE; s.state.erase = true;
  s.drag(s.tools.rect, s.P(0, 0), s.P(2, 1));
  assert.equal(s.playable(), before);
  s.state.erase = false;
  s.tools.rect.down(s.P(3, 3)); s.tools.rect.move(s.P(6, 6));
  assert.deepEqual(s.state.ghost[0], { type: 'rect', x: 3, y: 3, w: 4, h: 4, erase: false });
  s.tools.rect.cancel();
  assert.equal(s.state.ghost, null);
});

test('polygon: L-shaped playable area, a polygon of woods, refusal of a bow-tie, Enter and first-corner close', () => {
  const s = setup();
  s.state.armed = ROLE_PLAYABLE;
  const before = s.playable();
  [[0, 0], [4, 0], [4, 2], [2, 2], [2, 4], [0, 4]].forEach(([x, y]) => { s.tools.polygon.move(s.K(x, y)); s.tools.polygon.up(s.K(x, y)); });
  assert.match(s.tools.polygon.hint(), /Enter/);
  s.tools.polygon.up(s.K(0, 0));         // back on the first corner closes
  assert.equal(s.playable(), before + 12);
  s.state.armed = T('terrain', 'woods');
  [[8, 8], [14, 8], [14, 14], [8, 14]].forEach(([x, y]) => s.tools.polygon.up(s.K(x, y)));
  assert.equal(s.tools.polygon.key({ key: 'Enter' }), true);
  const el = s.store.doc().layers[0].elements[0];
  assert.equal(el.shape.kind, 'polygon');
  assert.equal(el.shape.points.length, 4);
  [[16, 8], [20, 14], [20, 8], [16, 14]].forEach(([x, y]) => s.tools.polygon.up(s.K(x, y)));
  s.tools.polygon.key({ key: 'Enter' });
  assert.match(s.state.status.pop(), /can't cross/);
  assert.equal(s.store.doc().layers[0].elements.length, 1);
  [[1, 1], [3, 1]].forEach(([x, y]) => s.tools.polygon.up(s.K(x, y)));
  s.tools.polygon.finish();
  assert.match(s.state.status.pop(), /at least 3/);
  s.tools.polygon.up(s.K(1, 1)); s.tools.polygon.up(s.K(2, 1)); s.tools.polygon.key({ key: 'Backspace' });
  s.tools.polygon.cancel();
  assert.equal(s.state.ghost, null);
  // A polygon of a type without polygons becomes cells when it has cells, is refused when it has neither.
  s.state.armed = T('features', 'tree');
  [[2, 20], [5, 20], [5, 24]].forEach(([x, y]) => s.tools.polygon.up(s.K(x, y)));
  s.tools.polygon.finish();
  assert.match(s.state.status.pop(), /not drawn as a polygon/);
  s.state.armed = T('features', 'road');
  [[2, 20], [8, 20], [8, 24], [2, 24]].forEach(([x, y]) => s.tools.polygon.up(s.K(x, y)));
  s.tools.polygon.finish();
  const road = s.store.doc().layers[1].elements.find((e) => e.type === 'road');
  assert.equal(road.shape.kind, 'cells');
});

test('line: a drag makes a straight fence, clicks and a double click make a bent one, other types are refused', () => {
  const s = setup();
  s.state.armed = T('features', 'fence');
  s.drag(s.tools.line, s.K(3, 3), s.K(9, 3));
  let el = s.store.doc().layers[1].elements[0];
  assert.deepEqual(el.shape, { kind: 'line', points: [[3, 3], [9, 3]] });
  [[3, 6], [6, 6], [6, 9]].forEach(([x, y]) => { s.tools.line.down(s.K(x, y)); s.tools.line.up(s.K(x, y)); });
  assert.equal(s.store.doc().layers[1].elements.length, 1, 'still drawing');
  s.state.now += 100;
  s.tools.line.down(s.K(6, 9)); s.tools.line.up(s.K(6, 9));           // the double click
  el = s.store.doc().layers[1].elements[1];
  assert.deepEqual(el.shape.points, [[3, 6], [6, 6], [6, 9]]);
  s.tools.line.down(s.K(1, 1)); s.tools.line.up(s.K(1, 1));
  assert.equal(s.tools.line.key({ key: 'Enter' }), true, 'one point is not a line, nothing is added');
  assert.equal(s.store.doc().layers[1].elements.length, 2);
  s.state.armed = T('features', 'tree');
  s.drag(s.tools.line, s.K(3, 12), s.K(9, 12));
  assert.match(s.state.status.pop(), /wall, fence/);
  s.state.armed = null;
  s.tools.line.down(s.K(3, 12));
  assert.match(s.state.status.pop(), /Pick what to draw/);
});

test('the element limit stops an edit with a message instead of an invalid save', () => {
  const s = setup();
  let d = s.store.doc();
  for (let i = 0; i < 400; i++) d = Core.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: i % 30, y: Math.floor(i / 30) } }).doc;
  s.store.apply(d, 'fill');
  s.state.armed = T('features', 'tree');
  s.drag(s.tools.paint, s.P(31, 31), s.P(31, 31));
  assert.match(s.state.status.pop(), /a field can hold 400 shapes/);
  assert.equal(s.store.doc().layers[1].elements.length, 400);
});

test('select: click, shift-click, marquee, move by whole cells, clamp, handles reshape', () => {
  const s = setup();
  let d = s.store.doc();
  const a = Core.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 10, y: 10 } });
  const b = Core.addElement(a.doc, 'features', { type: 'tree', shape: { kind: 'point', x: 14, y: 10 } });
  const pg = Core.addElement(b.doc, 'terrain', { type: 'woods', shape: { kind: 'polygon', points: [[16, 16], [22, 16], [22, 22], [16, 22]], fill: true } });
  s.store.apply(pg.doc, 'setup');
  s.tools.select.down(s.P(10, 10)); s.tools.select.up(s.P(10, 10));
  assert.deepEqual(Array.from(s.state.selection), [a.id]);
  s.tools.select.down(s.P(14, 10, { shift: true })); s.tools.select.up(s.P(14, 10, { shift: true }));
  assert.deepEqual(Array.from(s.state.selection).sort(), [a.id, b.id]);
  s.tools.select.down(s.P(14, 10, { shift: true })); s.tools.select.up(s.P(14, 10, { shift: true }));
  assert.deepEqual(Array.from(s.state.selection), [a.id], 'shift toggles off');
  s.tools.select.down(s.P(2, 2)); s.tools.select.up(s.P(2, 2));
  assert.equal(s.state.selection.size, 0, 'a click on nothing clears');
  // Marquee.
  s.tools.select.down(s.K(8, 8)); s.tools.select.move(s.K(16, 12));
  assert.equal(s.state.ghost[0].type, 'marquee');
  s.tools.select.up(s.K(16, 12));
  assert.deepEqual(Array.from(s.state.selection).sort(), [a.id, b.id]);
  // Move the pair by (2, 3): both trees.
  s.tools.select.down(s.P(10, 10)); s.tools.select.move(s.P(12, 13));
  assert.equal(s.state.ghost.length, 2, 'a frame per selected thing');
  s.tools.select.up(s.P(12, 13));
  assert.deepEqual(Core.findElement(s.store.doc(), a.id).el.shape, { kind: 'point', x: 12, y: 13 });
  assert.deepEqual(Core.findElement(s.store.doc(), b.id).el.shape, { kind: 'point', x: 16, y: 13 });
  assert.equal(s.store.canUndo(), true);
  // A click without dragging moves nothing.
  const undoBefore = s.store.undoLabel();
  s.tools.select.down(s.P(12, 13)); s.tools.select.up(s.P(12, 13));
  assert.equal(s.store.undoLabel(), undoBefore);
  // Drag a polygon corner.
  s.state.selection = new Set([pg.id]);
  s.tools.select.down(s.K(22, 22)); s.tools.select.move(s.K(24, 25)); s.tools.select.up(s.K(24, 25));
  assert.deepEqual(Core.findElement(s.store.doc(), pg.id).el.shape.points[2], [24, 25]);
  // A corner dragged across another edge is refused.
  s.tools.select.down(s.K(24, 25)); s.tools.select.move(s.K(10, 18)); s.tools.select.up(s.K(10, 18));
  assert.match(s.state.status.pop(), /can't cross/);
  assert.deepEqual(Core.findElement(s.store.doc(), pg.id).el.shape.points[2], [24, 25], 'the refused move changed nothing');
});

test('select: a rect resizes by a corner, locked layers do not move, the edge clamps the move', () => {
  const s = setup();
  const r = Core.addElement(s.store.doc(), 'features', { type: 'structure', shape: { kind: 'rect', x: 20, y: 5, w: 4, h: 3 } });
  s.store.apply(r.doc, 'setup');
  s.state.selection = new Set([r.id]);
  s.tools.select.down(s.K(24, 8)); s.tools.select.move(s.K(26, 10)); s.tools.select.up(s.K(26, 10));
  assert.deepEqual(Core.findElement(s.store.doc(), r.id).el.shape, { kind: 'rect', x: 20, y: 5, w: 6, h: 5 });
  s.tools.select.down(s.K(20, 5)); s.tools.select.move(s.K(26, 5)); s.tools.select.up(s.K(26, 5));
  assert.match(s.state.status.pop(), /needs some size/);
  s.tools.select.down(s.P(22, 7)); s.tools.select.move(s.P(60, 7)); s.tools.select.up(s.P(60, 7));
  assert.equal(Core.findElement(s.store.doc(), r.id).el.shape.x + Core.findElement(s.store.doc(), r.id).el.shape.w, 32, 'stopped at the edge');
  assert.match(s.state.status.pop(), /edge of the canvas/);
  s.state.locked = { features: true };
  const x = Core.findElement(s.store.doc(), r.id).el.shape.x;
  s.state.selection = new Set([r.id]);
  s.tools.select.down(s.P(x + 1, 7)); s.tools.select.move(s.P(x - 4, 7)); s.tools.select.up(s.P(x - 4, 7));
  assert.equal(Core.findElement(s.store.doc(), r.id).el.shape.x, x);
});

test('label: free labels snap to half cells, a click on a shape attaches, cancelling adds nothing', async () => {
  const s = setup();
  s.tools.label.up(s.K(10.3, 12.8));
  await Promise.resolve(); await Promise.resolve();
  let d = s.store.doc();
  assert.equal(d.labels.length, 1);
  assert.deepEqual(d.labels[0].at, [10.5, 13]);
  assert.equal(s.state.asked[0].title, 'New label');
  const tree = Core.addElement(d, 'features', { type: 'tree', shape: { kind: 'point', x: 5, y: 5 } });
  s.store.apply(tree.doc, 'setup');
  s.tools.label.up(s.P(5, 5));
  await Promise.resolve(); await Promise.resolve();
  const att = s.store.doc().labels[1];
  assert.equal(att.attach, tree.id);
  assert.deepEqual(att.offset, [0, -1]);
  assert.equal(s.state.asked[1].title, 'Label this shape');
  s.state.answer = null;
  s.tools.label.up(s.K(20, 20));
  await Promise.resolve(); await Promise.resolve();
  assert.equal(s.store.doc().labels.length, 2);
  s.state.answer = '   \u0007  ';
  s.tools.label.up(s.K(20, 20));
  await Promise.resolve(); await Promise.resolve();
  assert.equal(s.store.doc().labels.length, 2, 'empty text adds nothing');
  assert.deepEqual(Core.validateField(s.store.doc()).errors, []);
});

test('measure shows a distance in feet and toggles rings; it never edits the drawing', () => {
  const s = setup();
  s.tools.measure.up(s.P(2, 2));
  s.tools.measure.up(s.P(5, 6));
  assert.equal(s.state.status.pop(), 'Distance 25 ft');
  assert.equal(s.state.ghost[0].text, '25 ft');
  s.tools.measure.up(s.P(8, 8, { shift: true }));
  assert.equal(s.state.ghost.filter((g) => g.type === 'ring').length, 1);
  assert.equal(s.state.ghost.find((g) => g.type === 'ring').r, 4);
  s.tools.measure.up(s.P(8, 8, { shift: true }));
  assert.equal(s.state.ghost.filter((g) => g.type === 'ring').length, 0);
  s.state.ring = 50;
  s.tools.measure.up(s.P(9, 9, { shift: true }));
  assert.equal(s.state.ghost.find((g) => g.type === 'ring').r, 10);
  s.tools.measure.cancel();
  assert.equal(s.state.ghost, null);
  assert.equal(s.store.canUndo(), false);
});

test('every tool has a hint and a keyboard mode', () => {
  const s = setup();
  s.state.armed = ROLE_PLAYABLE;
  Object.keys(s.tools).forEach((k) => {
    assert.equal(typeof s.tools[k].hint(), 'string', k);
    assert.ok(['drag', 'click'].includes(s.tools[k].keyboardMode()), k);
    ['down', 'move', 'up', 'key', 'cancel', 'finish'].forEach((m) => assert.equal(typeof s.tools[k][m], 'function', k + '.' + m));
  });
  assert.deepEqual(Object.keys(s.tools).sort(), ['erase', 'label', 'line', 'measure', 'paint', 'polygon', 'rect', 'select']);
});

// ---- the pointer plumbing, with a fake element

function fakeSvg() {
  const listeners = {};
  return { listeners, captured: [], addEventListener(t, f) { listeners[t] = f; }, setPointerCapture(id) { this.captured.push(id); }, releasePointerCapture() {} };
}
function ev(extra) { return Object.assign({ pointerType: 'touch', button: 0, pointerId: 1, clientX: 0, clientY: 0, shiftKey: false, ctrlKey: false, altKey: false, preventDefault() {} }, extra); }

test('attach: one finger drives the tool, two fingers pan and pinch, a lifted finger ends the gesture', () => {
  const svg = fakeSvg();
  const log = [];
  const tool = { down: () => log.push('down'), move: () => log.push('move'), up: () => log.push('up'), cancel: () => log.push('cancel') };
  const pans = [], zooms = [];
  Tools.attach(svg, { getTool: () => tool, toPoint: (x, y) => ({ x, y, cx: x, cy: y, kx: x, ky: y }), panBy: (dx, dy) => pans.push([dx, dy]), zoomAt: (f) => zooms.push(f), isPanKey: () => false });
  svg.listeners.pointerdown(ev({ pointerId: 1, clientX: 100, clientY: 100 }));
  svg.listeners.pointermove(ev({ pointerId: 1, clientX: 110, clientY: 100 }));
  svg.listeners.pointerup(ev({ pointerId: 1, clientX: 110, clientY: 100 }));
  assert.deepEqual(log, ['down', 'move', 'up']);
  assert.deepEqual(svg.captured, [1]);
  log.length = 0;
  svg.listeners.pointerdown(ev({ pointerId: 1, clientX: 100, clientY: 100 }));
  svg.listeners.pointerdown(ev({ pointerId: 2, clientX: 200, clientY: 100 }));
  assert.deepEqual(log, ['down', 'cancel'], 'the second finger cancels the stroke');
  svg.listeners.pointermove(ev({ pointerId: 2, clientX: 300, clientY: 100 }));
  assert.ok(zooms.length === 1 && zooms[0] > 1, 'fingers moved apart: zoom in');
  assert.ok(pans.length === 1);
  svg.listeners.pointerup(ev({ pointerId: 2 }));
  svg.listeners.pointerup(ev({ pointerId: 1 }));
  assert.equal(log.filter((x) => x === 'up').length, 0, 'ending a pinch is not a tool release');
  // Space held: mouse drag pans instead of drawing.
  let space = true;
  Tools.attach(fakeSvg(), { getTool: () => tool, toPoint: () => ({}), panBy: () => {}, zoomAt: () => {}, isPanKey: () => space });
  const mouse = fakeSvg();
  Tools.attach(mouse, { getTool: () => tool, toPoint: (x, y) => ({ x, y }), panBy: (dx, dy) => pans.push([dx, dy]), zoomAt: () => {}, isPanKey: () => space });
  log.length = 0;
  mouse.listeners.pointerdown(ev({ pointerType: 'mouse', clientX: 5, clientY: 5 }));
  mouse.listeners.pointermove(ev({ pointerType: 'mouse', clientX: 15, clientY: 9 }));
  mouse.listeners.pointerup(ev({ pointerType: 'mouse', clientX: 15, clientY: 9 }));
  assert.deepEqual(log, []);
  assert.deepEqual(pans[pans.length - 1], [10, 4]);
});

test('attach: a pointer that is lost without pointerup ends its gesture and leaves no ghost finger (review n4)', () => {
  const svg = fakeSvg();
  const log = [];
  const tool = { down: () => log.push('down'), move: () => log.push('move'), up: () => log.push('up'), cancel: () => log.push('cancel') };
  const pans = [];
  Tools.attach(svg, { getTool: () => tool, toPoint: (x, y) => ({ x, y }), panBy: (dx, dy) => pans.push([dx, dy]), zoomAt() {}, isPanKey: () => false });
  assert.equal(typeof svg.listeners.lostpointercapture, 'function');
  svg.listeners.pointerdown(ev({ pointerId: 1, clientX: 10, clientY: 10 }));
  svg.listeners.lostpointercapture(ev({ pointerId: 1 }));
  assert.deepEqual(log, ['down', 'cancel']);
  log.length = 0;
  svg.listeners.pointerdown(ev({ pointerId: 2, clientX: 50, clientY: 50 }));
  assert.deepEqual(log, ['down'], 'the next single touch draws; it is not read as a two-finger pan');
  svg.listeners.pointerup(ev({ pointerId: 2 }));
  svg.listeners.lostpointercapture(ev({ pointerId: 2 }));   // the browser fires this after every normal release too
  assert.deepEqual(log, ['down', 'up'], 'and a normal release followed by its lostpointercapture does nothing extra');
});

test('attach: wheel zooms about the pointer, and the right mouse button never reaches the tool', () => {
  const svg = fakeSvg();
  const zooms = [];
  Tools.attach(svg, { getTool: () => ({ down() { throw new Error('no'); }, move() {}, up() {}, cancel() {} }), toPoint: () => ({}), panBy() {}, zoomAt: (f, x, y) => zooms.push([f, x, y]) });
  let prevented = false;
  svg.listeners.wheel({ deltaY: -100, deltaMode: 0, clientX: 40, clientY: 50, preventDefault() { prevented = true; } });
  assert.ok(prevented);
  assert.ok(zooms[0][0] > 1);
  assert.deepEqual(zooms[0].slice(1), [40, 50]);
  svg.listeners.pointerdown(ev({ pointerType: 'mouse', button: 2 }));
});

test('attach: a right-click drag grabs the canvas and pans it, without drawing or cancelling a stroke in progress', () => {
  const svg = fakeSvg();
  const log = [];
  const tool = { down: () => log.push('down'), move: () => log.push('move'), up: () => log.push('up'), cancel: () => log.push('cancel') };
  const pans = [];
  Tools.attach(svg, { getTool: () => tool, toPoint: (x, y) => ({ x, y }), panBy: (dx, dy) => pans.push([dx, dy]), zoomAt() {}, isPanKey: () => false });
  svg.listeners.pointerdown(ev({ pointerType: 'mouse', button: 2, clientX: 50, clientY: 50 }));
  svg.listeners.pointermove(ev({ pointerType: 'mouse', button: 2, clientX: 80, clientY: 40 }));
  svg.listeners.pointerup(ev({ pointerType: 'mouse', button: 2, clientX: 80, clientY: 40 }));
  assert.deepEqual(log, [], 'the tool saw nothing');
  assert.deepEqual(pans, [[30, -10]], 'the canvas follows the hand');
  // A stroke already under way is left alone by a right-click.
  svg.listeners.pointerdown(ev({ pointerType: 'mouse', button: 0, pointerId: 1, clientX: 5, clientY: 5 }));
  svg.listeners.pointerdown(ev({ pointerType: 'mouse', button: 2, pointerId: 2, clientX: 9, clientY: 9 }));
  assert.deepEqual(log, ['down']);
  svg.listeners.pointerup(ev({ pointerType: 'mouse', button: 0, pointerId: 1 }));
  assert.deepEqual(log, ['down', 'up']);
});

test('attach: a trackpad two-finger scroll pans, a pinch (ctrl + wheel) and a mouse wheel notch zoom', () => {
  const svg = fakeSvg();
  const pans = [], zooms = [];
  Tools.attach(svg, { getTool: () => ({ down() {}, move() {}, up() {}, cancel() {} }), toPoint: () => ({}), panBy: (dx, dy) => pans.push([dx, dy]), zoomAt: (f) => zooms.push(f), isPanKey: () => false });
  const wheel = (extra) => svg.listeners.wheel(Object.assign({ deltaX: 0, deltaY: 0, deltaMode: 0, ctrlKey: false, clientX: 0, clientY: 0, preventDefault() {} }, extra));
  wheel({ deltaX: 12, deltaY: 4 });
  wheel({ deltaX: 0, deltaY: -9 });
  assert.deepEqual(pans, [[-12, -4], [0, 9]], 'content follows the fingers');
  assert.equal(zooms.length, 0);
  wheel({ deltaY: -120 });
  wheel({ deltaY: 3, ctrlKey: true });
  wheel({ deltaY: 3, deltaMode: 1 });
  assert.equal(zooms.length, 3);
  assert.ok(zooms[0] > 1 && zooms[1] < 1);
  assert.equal(pans.length, 2, 'none of those panned');
});

// ---- review additions: a pinch keeps the corners, pending/finish/undo chips, ring chip, locked layers

test('attach: a second finger while tracing a polygon keeps every corner placed so far', () => {
  const s = setup();
  s.state.armed = T('terrain', 'water');
  [[10, 10], [20, 10], [20, 20]].forEach(([x, y]) => { s.tools.polygon.down(s.K(x, y)); s.tools.polygon.up(s.K(x, y)); });
  assert.equal(s.tools.polygon.pending(), 3);
  const svg = fakeSvg();
  Tools.attach(svg, { getTool: () => s.tools.polygon, toPoint: (x, y) => s.K(x, y), panBy() {}, zoomAt() {}, isPanKey: () => false });
  svg.listeners.pointerdown(ev({ pointerId: 1, clientX: 30, clientY: 30 }));
  svg.listeners.pointerdown(ev({ pointerId: 2, clientX: 40, clientY: 30 }));
  assert.equal(s.tools.polygon.pending(), 3, 'the pinch must not throw the outline away');
  svg.listeners.pointercancel(ev({ pointerId: 2 }));
  assert.equal(s.tools.polygon.pending(), 3);
  s.tools.polygon.cancel();
  assert.equal(s.tools.polygon.pending(), 0, 'Escape still cancels the whole shape');
});

test('attach: a second finger drops a line press but keeps its points', () => {
  const s = setup();
  s.state.armed = T('features', 'fence');
  s.tools.line.down(s.K(10, 10)); s.tools.line.up(s.K(10, 10));
  s.tools.line.down(s.K(20, 10)); s.tools.line.up(s.K(20, 12));
  const before = s.tools.line.pending();
  assert.ok(before >= 1);
  s.tools.line.down(s.K(30, 10));
  s.tools.line.abortPress();
  assert.equal(s.tools.line.pending(), before, 'the points placed so far stay; only the press is dropped');
});

test('pending, undoPoint and finish: a short or crossing shape stays so nothing is lost', () => {
  const s = setup();
  s.state.armed = T('terrain', 'water');
  s.tools.polygon.up(s.K(10, 10)); s.tools.polygon.up(s.K(20, 10));
  assert.equal(s.tools.polygon.pending(), 2);
  assert.equal(s.tools.polygon.finish(), false);
  assert.equal(s.tools.polygon.pending(), 2, 'two corners are not a polygon yet: they stay');
  assert.ok(s.state.status.some((m) => /at least 3/.test(m)));
  s.tools.polygon.up(s.K(20, 20));
  assert.equal(s.tools.polygon.undoPoint(), true);
  assert.equal(s.tools.polygon.pending(), 2);
  s.tools.polygon.up(s.K(20, 20)); s.tools.polygon.up(s.K(10, 20));
  assert.equal(s.tools.polygon.finish(), true);
  assert.equal(s.tools.polygon.pending(), 0);
  assert.equal(s.store.canUndo(), true);
  // A bow-tie keeps its corners too.
  s.tools.polygon.up(s.K(22, 22)); s.tools.polygon.up(s.K(30, 30)); s.tools.polygon.up(s.K(30, 22)); s.tools.polygon.up(s.K(22, 30));
  assert.equal(s.tools.polygon.finish(), false);
  assert.equal(s.tools.polygon.pending(), 4);
  assert.equal(s.tools.line.pending(), 0);
});

test('measure: the Ring chip makes the next tap a ring, once', () => {
  const s = setup();
  const m = s.tools.measure;
  assert.equal(m.ringArmed(), false);
  m.armRing();
  assert.equal(m.ringArmed(), true);
  m.up(s.P(10, 10));
  assert.equal(m.ringArmed(), false, 'one tap only');
  assert.equal(s.state.ghost.filter((g) => g.type === 'ring').length, 1);
  assert.equal(s.state.ghost.find((g) => g.type === 'ring').text, '20 ft');
  s.state.ring = 35;
  m.armRing(); m.up(s.P(12, 10));
  assert.deepEqual(s.state.ghost.filter((g) => g.type === 'ring').map((g) => g.text), ['20 ft', '35 ft'], 'the size follows ctx.ring()');
  m.armRing(); m.cancel();
  assert.equal(m.ringArmed(), false);
});

test('editableIds: locked and hidden layers are skipped for every kind of thing', () => {
  const s = setup();
  s.state.armed = T('features', 'tree');
  s.tools.paint.down(s.P(12, 12)); s.tools.paint.up(s.P(12, 12));
  const d0 = s.store.doc();
  const treeId = d0.layers.find((l) => l.id === 'features').elements[0].id;
  const terrain = Core.addElement(d0, 'terrain', { type: 'water', shape: { kind: 'rect', x: 1, y: 1, w: 3, h: 3 } });
  const nogo = Core.addNogo(terrain.doc, { name: 'Road', runs: [[2, 2, 3]] });
  const all = [treeId, terrain.id, nogo.id];
  let r = Tools.editableIds(nogo.doc, all, {}, {});
  assert.deepEqual(r.ids, all);
  r = Tools.editableIds(nogo.doc, all, { features: true }, { nogo: true });
  assert.deepEqual(r.ids, [terrain.id]);
  assert.deepEqual(r.skipped.sort(), [treeId, nogo.id].sort());
  assert.deepEqual(Tools.editableIds(nogo.doc, ['nope'], {}, {}).ids, [], 'an unknown id is never editable');
  const b = Tools.blockedMap({ markers: true }, { zones: true });
  assert.deepEqual(Object.keys(b).sort(), ['features', 'labels', 'markers', 'nogo', 'playable', 'structures', 'terrain', 'zones']);
  assert.equal(b.markers, true); assert.equal(b.zones, true); assert.equal(b.terrain, false);
});
