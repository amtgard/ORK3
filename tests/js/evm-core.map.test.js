const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');

const marker = (Id, Label, Place) => ({ Id, Label, Place, X: 1, Y: 2 });
const item = (EventScheduleId, StartTime, Place) => ({ EventScheduleId, StartTime, Place });

test('mapPlaces: one row per place, by name, with its markers and items soonest first', () => {
  const places = C.mapPlaces({
    SiteMap: { Markers: [marker(2, 'Parking', 'Parking'), marker(1, 'Main Field', 'Main Field'), marker(3, 'parking', 'Parking')] },
    Schedule: [item(10, '2026-12-29 14:00', 'Main Field'), item(11, '2026-12-29 09:00', 'Main Field'), item(12, '2026-12-29 10:00', '')],
  });
  assert.deepEqual(places.map((p) => p.name), ['Main Field', 'Parking']);
  assert.deepEqual(places[0].items.map((i) => i.EventScheduleId), [11, 10]);
  assert.deepEqual(places[1].markers.map((m) => m.Id), [2, 3]);
  assert.deepEqual(places[1].items, []);
});

test('mapPlaces: an event without a map has no places', () => {
  assert.deepEqual(C.mapPlaces({ SiteMap: null, Schedule: [item(1, 'x', 'Main Field')] }), []);
  assert.deepEqual(C.mapPlaces({}), []);
});

test('splitItems: live marks what is on now and sets finished items apart; otherwise everything is listed plainly', () => {
  const timed = (id, s, e) => ({ EventScheduleId: id, StartTime: s, EndTime: e });
  const items = [timed(1, '2026-12-29 09:00', '2026-12-29 10:00'), timed(2, '2026-12-29 11:00', '2026-12-29 13:00'), timed(3, '2026-12-29 14:00', '2026-12-29 15:00')];
  const live = C.splitItems(items, '2026-12-29 12:00', true);
  assert.deepEqual(live.current.map((x) => [x.item.EventScheduleId, x.now]), [[2, true], [3, false]]);
  assert.deepEqual(live.earlier.map((i) => i.EventScheduleId), [1]);
  const off = C.splitItems(items, '2026-12-29 12:00', false);
  assert.deepEqual(off.current.map((x) => [x.item.EventScheduleId, x.now]), [[1, false], [2, false], [3, false]]);
  assert.deepEqual(off.earlier, []);
});

test('zoomScroll: the middle of the view stays put, whatever the stage margins do', () => {
  // 900px box, 500px stage centred in it (200px margin): 2x is a 1000px stage.
  assert.equal(C.zoomScroll(0, 900, 500, 200, 1000, 0), 50);
  assert.equal(C.zoomScroll(0, 900, 500, 200, 1500, 0), 300);
  assert.equal(C.zoomScroll(50, 900, 1000, 0, 1500, 0), 300);
  // A stage as wide as its box has no margins.
  assert.equal(C.zoomScroll(0, 400, 400, 0, 800, 0), 200);
});

test('mapPicture: the small picture at zoom 1 when there is one, else the full one', () => {
  const sm = { Url: 'full.jpg', SmallUrl: 'small.jpg' };
  assert.equal(C.mapPicture(sm, 1), 'small.jpg');
  assert.equal(C.mapPicture(sm, 1.5), 'full.jpg');
  assert.equal(C.mapPicture({ Url: 'full.jpg', SmallUrl: null }, 1), 'full.jpg');
  assert.equal(C.mapPicture({ Url: 'full.jpg' }, 1), 'full.jpg');
});

const pin = (ax, ay, extra) => Object.assign({ ax, ay, iw: 28, ih: 28, lw: 80, lh: 18, anchor: 'center', at: { left: ax - 40, top: ay + 17 } }, extra);
const box = (m, r) => ({ l: r.left, t: r.top, r: r.left + m.lw, b: r.top + m.lh });
const hit = (a, b) => a.l < b.r && b.l < a.r && a.t < b.b && b.t < a.b;

test('placeLabels: a label with room keeps its usual spot', () => {
  const ms = [pin(100, 100), pin(300, 300)];
  assert.deepEqual(C.placeLabels(ms, 400, 400), [{ left: 60, top: 117, hidden: false }, { left: 260, top: 317, hidden: false }]);
});

test('placeLabels: a crowded label moves, or hides when no side is free; shown ones never overlap', () => {
  const two = [pin(100, 100), pin(140, 100)];
  const r2 = C.placeLabels(two, 400, 400);
  assert.ok(!r2[0].hidden && !r2[1].hidden, 'there is room to move');
  assert.ok(!hit(box(two[0], r2[0]), box(two[1], r2[1])));
  const many = [];
  for (let i = 0; i < 12; i++) many.push(pin(150 + (i % 4) * 20, 150 + Math.floor(i / 4) * 20));
  const rm = C.placeLabels(many, 390, 390);
  assert.ok(rm.some((r) => r.hidden) && rm.some((r) => !r.hidden));
  const shown = many.map((m, i) => (rm[i].hidden ? null : box(m, rm[i]))).filter(Boolean);
  shown.forEach((a, i) => shown.forEach((b, j) => { if (i < j) assert.ok(!hit(a, b)); }));
  // No shown label covers another marker's icon.
  many.forEach((m, i) => many.forEach((o, j) => {
    if (i !== j && !rm[i].hidden) assert.ok(!hit(box(m, rm[i]), { l: o.ax - 14, r: o.ax + 14, t: o.ay - 14, b: o.ay + 14 }));
  }));
});

test('placeLabels: the selected marker always shows its label, and the others make way', () => {
  const ms = [pin(100, 100), pin(100, 100, { selected: true }), pin(104, 100)];
  const r = C.placeLabels(ms, 400, 400);
  assert.equal(r[1].hidden, false);
  [0, 2].forEach((i) => { if (!r[i].hidden) assert.ok(!hit(box(ms[i], r[i]), box(ms[1], r[1]))); });
});

test('placeLabels: moved labels stay inside the picture; hidden ones reappear with more room', () => {
  const ms = [pin(20, 60, { at: { left: 2, top: 77 } }), pin(30, 60, { at: { left: 2, top: 77 } }), pin(380, 390, { at: { left: 318, top: 355 } })];
  C.placeLabels(ms, 400, 400).forEach((r, i) => {
    if (!r.hidden) assert.ok(r.left >= 0 && r.top >= 0 && r.left + ms[i].lw <= 400 && r.top + ms[i].lh <= 400);
  });
  const at = (z) => [[150, 150], [170, 150], [160, 165], [150, 172], [172, 172]].map((p) => pin(p[0] * z, p[1] * z));
  const hidden = (z) => C.placeLabels(at(z), 390 * z, 390 * z).filter((r) => r.hidden).length;
  assert.ok(hidden(1) > 0);
  assert.equal(hidden(4), 0);
});
