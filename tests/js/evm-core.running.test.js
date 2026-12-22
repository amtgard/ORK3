const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

const cases = require('./fixtures/evm-running-cases.json');

cases.forEach(c => test(`running ${c.start} → ${c.end} @ ${c.now}`, () => {
  assert.equal(C.isRunning(c.start, c.end, c.now), c.running);
  assert.equal(C.eventState(c.start, c.end, c.now), c.state);
}));

test('nowNaive formats device clock', () => {
  assert.equal(C.nowNaive(new Date(2026, 10, 5, 7, 4)), '2026-11-05 07:04');
});

test('boardToday uses the 5am rule', () => {
  assert.equal(C.boardToday('2026-11-21 04:59'), '2026-11-20');
  assert.equal(C.boardToday('2026-11-21 05:00'), '2026-11-21');
});

test('dayIndex and upcomingLabel', () => {
  const s = '2026-11-20 09:00', e = '2026-11-22 16:00';
  assert.deepEqual(C.dayIndex(s, e, '2026-11-21 12:00'), { n: 2, of: 3 });
  assert.deepEqual(C.dayIndex(s, e, '2026-11-23 03:00'), { n: 3, of: 3 });
  assert.equal(C.dayIndex(s, e, '2026-11-10 12:00'), null);
  assert.equal(C.upcomingLabel(s, '2026-11-20 01:00'), 'TODAY');
  assert.equal(C.upcomingLabel(s, '2026-11-19 20:00'), 'TOMORROW');
  assert.equal(C.upcomingLabel(s, '2026-11-17 20:00'), 'STARTS FRI');
  assert.equal(C.upcomingLabel(s, '2026-11-11 20:00'), 'IN 9 DAYS');
  assert.deepEqual(C.days(P), ['2026-11-20', '2026-11-21', '2026-11-22']);
});
