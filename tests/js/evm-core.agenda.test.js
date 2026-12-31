const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

const S = P.Schedule;
const titles = rows => rows.map(r => r.item.Title);

test('day grouping: all-day vs timed groups with labels', () => {
  const a = C.agendaDay(S, '2026-11-21', {});
  assert.deepEqual(a.allDay, []);
  assert.ok(titles(a.groups.flatMap(g => g.rows)).includes('Saturday Battlegames'));
  assert.equal(a.groups[0].label, '9A');
  assert.equal(a.groups[0].rows[0].item.Title, 'Saturday Battlegames');
  assert.equal(a.groups[1].label, '10A');
  assert.ok(a.groups.some(g => g.label === '6P'));
  const mins = a.groups.map(g => g.min);
  assert.deepEqual(mins, mins.slice().sort((x, y) => x - y));
});

test('only 6h+ admin/feast items are all-day; 3h admin stays timed', () => {
  const a = C.agendaDay(S, '2026-11-20', {});
  assert.deepEqual(titles(a.allDay), []);
  assert.equal(a.groups[0].rows[0].item.Title, 'Gate Opens & Check-in');
});

test('crossing-midnight item sits on the previous board day with a span', () => {
  const a = C.agendaDay(S, '2026-11-20', {});
  const night = a.groups.flatMap(g => g.rows).find(r => r.item.Title === 'Night Battlegame');
  assert.ok(night);
  assert.equal(night.start.min, 1380);
  assert.equal(night.end.min, 1560);
  assert.equal(night.span, '11p–2a');
  const sat = C.agendaDay(S, '2026-11-21', {});
  assert.ok(!titles(sat.groups.flatMap(g => g.rows)).includes('Night Battlegame'));
});

test('category filter matches secondary category', () => {
  const a = C.agendaDay(S, '2026-11-21', { cats: ['Feast and Food'] });
  const t = titles(a.groups.flatMap(g => g.rows));
  assert.ok(t.includes('Heraldry Workshop'));
  assert.ok(t.includes('Saturday Feast'));
  assert.ok(!t.includes('Court'));
});

test('mine and pinned filters', () => {
  const m = C.agendaDay(S, '2026-11-21', { mine: true, meId: 80 });
  assert.deepEqual(titles(m.groups.flatMap(g => g.rows)), ['Court']);
  const p = C.agendaDay(S, '2026-11-21', { pinned: true, pins: [509, '506'] });
  assert.deepEqual(titles(p.groups.flatMap(g => g.rows)), ['A&S Display', 'Court']);
});

test('categoriesPresent keeps order and includes secondary', () => {
  const c = C.categoriesPresent(S, Object.keys(P.Categories));
  assert.ok(c.includes('Class'));
  assert.deepEqual(c, Object.keys(P.Categories).filter(k => c.includes(k)));
});

test('6h+ feast/admin item goes to allDay', () => {
  const long = [{ EventScheduleId: 1, Title: 'Merchant Row', Category: 'Administrative', SecondaryCategory: '', Leads: [],
    StartTime: '2026-11-21 09:00', EndTime: '2026-11-21 17:00' }];
  const a = C.agendaDay(long, '2026-11-21', {});
  assert.deepEqual(titles(a.allDay), ['Merchant Row']);
  assert.equal(a.allDay[0].ongoing, true);
  assert.deepEqual(a.groups, []);
});
test('firstDay: the first event day with something scheduled, else day 1', () => {
  const ev = { Start: '2026-11-20 09:00', End: '2026-11-22 16:00' };
  const at = (s, e) => ({ EventScheduleId: 1, Title: 't', StartTime: s, EndTime: e });
  assert.equal(C.firstDay({ Event: ev, Schedule: [at('2026-11-21 10:00', '2026-11-21 11:00')] }), '2026-11-21');
  assert.equal(C.firstDay({ Event: ev, Schedule: [at('2026-11-20 10:00', '2026-11-20 11:00')] }), '2026-11-20');
  assert.equal(C.firstDay({ Event: ev, Schedule: [] }), '2026-11-20');
  assert.equal(C.firstDay({}), '');
});
