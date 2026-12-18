const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

test('meals include secondary category, sorted', () => {
  assert.deepEqual(C.meals(P.Schedule).map(i => i.Title),
    ['Friday Feast', 'Heraldry Workshop', 'Saturday Feast', 'Sunday Breakfast']);
});
test('nextMeal', () => {
  assert.equal(C.nextMeal(P.Schedule, '2026-11-20 10:00').Title, 'Friday Feast');
  assert.equal(C.nextMeal(P.Schedule, '2026-11-20 19:00').Title, 'Friday Feast');
  assert.equal(C.nextMeal(P.Schedule, '2026-11-20 20:00').Title, 'Heraldry Workshop');
  assert.equal(C.nextMeal(P.Schedule, '2026-11-22 09:00'), null);
});
test('money', () => {
  assert.equal(C.money(10), '$10');
  assert.equal(C.money('10.50'), '$10.50');
  assert.equal(C.money(0), 'Free');
  assert.equal(C.money(null), '');
  assert.equal(C.money(''), '');
});
test('duties and pinned', () => {
  assert.deepEqual(C.myDuties(P.Schedule, 77).map(i => i.EventScheduleId), [503, 508, 512]);
  assert.deepEqual(C.pinned(P.Schedule, [508, 501]).map(i => i.EventScheduleId), [501, 508]);
});
