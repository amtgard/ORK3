const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

const S = P.Schedule.concat([{ EventScheduleId: 900, Title: 'Élise Lecture', StartTime: '2026-11-21 11:00', EndTime: '2026-11-21 12:00',
  Location: 'Café Tent', Description: '', Category: 'Class', SecondaryCategory: '', Leads: [] }]);
const t = rows => rows.map(r => r.item.Title);

test('accent and case insensitive', () => {
  assert.deepEqual(t(C.search(S, 'elise')), ['Élise Lecture']);
  assert.deepEqual(t(C.search(S, 'CAFE')), ['Élise Lecture']);
});
test('location and lead persona', () => {
  assert.ok(t(C.search(S, 'great hall')).includes('Friday Feast'));
  assert.ok(t(C.search(S, 'warmaster ilsa')).includes('Opening Tournament'));
});
test('empty and no match', () => {
  assert.deepEqual(C.search(S, '  '), []);
  assert.deepEqual(C.search(S, 'zzzz'), []);
});
test('fold', () => assert.equal(C.fold('ÉlisÈ'), 'elise'));
