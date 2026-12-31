const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const EB = require('../../orkui/template/revised-frontend/script/event-board/evb-core.js');
const P = require('./fixtures/evm-payload.json');

const S = P.Schedule, ES = P.Event.Start, EE = P.Event.End;
const titles = rows => rows.map(r => r.item.Title);

// ---- items with no EndTime (#19)
const point = { EventScheduleId: 900, Title: 'Point', StartTime: '2026-11-21 10:00', EndTime: '' };

test('point item (EndTime "") is on for the grace window, then past', () => {
  assert.equal(C.itemOn(point, '2026-11-21 09:59'), false);
  assert.equal(C.itemOn(point, '2026-11-21 10:00'), true);
  assert.equal(C.itemOn(point, '2026-11-21 10:29'), true);
  assert.equal(C.itemOn(point, '2026-11-21 10:30'), false);
  assert.equal(C.itemPast(point, '2026-11-21 10:29'), false);
  assert.equal(C.itemPast(point, '2026-11-21 10:30'), true);
  assert.equal(C.isUpcomingOrOngoing(point, '2026-11-21 08:00'), true);
  assert.equal(C.isUpcomingOrOngoing(point, '2026-11-21 10:15'), true);
  assert.equal(C.isUpcomingOrOngoing(point, '2026-11-21 11:00'), false);
});

test('end before start is a point item too; normal items use EndTime', () => {
  const bad = { StartTime: '2026-11-21 10:00', EndTime: '2026-11-21 09:00' };
  assert.equal(C.itemPast(bad, '2026-11-21 10:31'), true);
  const it = S.find(x => x.EventScheduleId === 505);
  assert.equal(C.itemOn(it, '2026-11-21 15:59'), true);
  assert.equal(C.itemOn(it, '2026-11-21 16:00'), false);
  assert.equal(C.itemPast(it, '2026-11-21 16:00'), true);
  assert.equal(C.isUpcomingOrOngoing(it, '2026-11-21 15:59'), true);
});

// ---- overnight Up next (#14)
function upNext(now) {
  const nn = EB.nowNext(S, now, ES, EE);
  const next = nn ? nn.next.slice(0, 3) : [];
  const skip = (nn ? nn.now.concat(nn.next) : []).map(e => e.item.EventScheduleId);
  return { nn, next, later: next.length < 3 ? C.laterRows(S, now, ES, EE, 3 - next.length, skip) : [] };
}

test('Fri 23:50: night battlegame is on, Saturday morning fills Up next', () => {
  const u = upNext('2026-11-20 23:50');
  assert.deepEqual(u.nn.now.map(e => e.item.Title), ['Night Battlegame']);
  assert.equal(u.next.length, 0);
  assert.deepEqual(titles(u.later), ['Saturday Battlegames', 'A&S Display', 'Heraldry Workshop']);
  assert.ok(u.later.every(r => r.showDay && r.start.day === '2026-11-21'));
  assert.equal(u.later[0].span.indexOf('9'), 0);
});

test('Sat 04:00 (still Friday board day): Saturday 9a is up next', () => {
  assert.equal(C.boardToday('2026-11-21 04:00'), '2026-11-20');
  const u = upNext('2026-11-21 04:00');
  assert.equal(u.nn.now.length, 0);
  assert.equal(u.next.length, 0);
  assert.deepEqual(titles(u.later), ['Saturday Battlegames', 'A&S Display', 'Heraldry Workshop']);
});

test('Sat 07:00: nowNext already covers the day, no fallback needed', () => {
  const u = upNext('2026-11-21 07:00');
  assert.deepEqual(u.next.map(e => e.item.Title), ['Saturday Battlegames', 'A&S Display', 'Heraldry Workshop']);
  assert.equal(u.later.length, 0);
});

test('after the last Saturday item: Sunday breakfast; after the event: nothing left', () => {
  const u = upNext('2026-11-21 23:00');
  assert.equal(u.next.length, 0);
  assert.equal(titles(u.later)[0], 'Sunday Breakfast');
  assert.equal(C.anythingLeft(S, '2026-11-21 23:00'), true);
  assert.deepEqual(C.laterRows(S, '2026-11-22 15:00', ES, EE, 3, []), []);
  assert.equal(C.anythingLeft(S, '2026-11-22 15:00'), true); // teardown still on
  assert.equal(C.anythingLeft(S, '2026-11-22 16:30'), false);
});

// ---- offline snapshot record (#1, #2)
test('snapRecord strips Me.Dietary and can drop the roster; source untouched', () => {
  const r = C.snapRecord(P, 9001, 1000, false);
  assert.equal(r.v, C.SNAP_VER);
  assert.equal(r.uid, 9001);
  assert.equal('Dietary' in r.payload.Me, false);
  assert.ok(P.Me.Dietary);
  assert.equal(r.payload.Roster.length, P.Roster.length);
  const d = C.snapRecord(P, 9001, 1000, true);
  assert.deepEqual(d.payload.Roster, []);
  assert.equal(d.payload.RosterDropped, true);
  assert.ok(P.Roster.length > 0);
});

test('snapValid: user, version, Me match and TTL', () => {
  const r = C.snapRecord(P, 9001, 1000, false);
  assert.equal(C.snapValid(r, 9001, 2000), true);
  assert.equal(C.snapValid(r, 9002, 2000), false);
  assert.equal(C.snapValid(r, 0, 2000), false);
  assert.equal(C.snapValid(r, 9001, r.exp), false);
  assert.equal(C.snapValid(Object.assign({}, r, { v: 1 }), 9001, 2000), false);
  const other = C.snapRecord(Object.assign({}, P, { Me: Object.assign({}, P.Me, { MundaneId: 5 }) }), 9001, 1000, false);
  assert.equal(C.snapValid(other, 9001, 2000), false);
  assert.equal(C.snapValid({ at: 1, payload: P }, 9001, 2000), false); // legacy unversioned
  assert.equal(C.snapValid(null, 9001, 2000), false);
});
