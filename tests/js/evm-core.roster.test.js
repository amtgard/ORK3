const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

const R = P.Roster;
test('modes', () => {
  assert.ok(C.rosterFilter(R, { mode: 'staff' }).every(r => r.IsStaff));
  assert.equal(C.rosterFilter(R, { mode: 'today', today: '2026-11-20' }).length, R.filter(r => r.LastDate === '2026-11-20').length);
  const park = C.rosterFilter(R, { mode: 'park', park: { ParkAbbr: 'MV', KingdomAbbr: 'CG' } });
  assert.ok(park.length && park.every(r => r.ParkAbbr === 'MV'));
  assert.deepEqual(C.rosterFilter(R, { q: 'MARY' }).map(r => r.Persona), ['Cook Mary']);
  const all = C.rosterFilter(R, { mode: 'all' }).map(r => r.Persona);
  assert.deepEqual(all, all.slice().sort((a, b) => C.fold(a) < C.fold(b) ? -1 : 1));
});
test('letterOf, initials, hereToday', () => {
  assert.equal(C.letterOf('Édith'), 'E');
  assert.equal(C.letterOf('7th Son'), '#');
  assert.equal(C.letterOf(''), '#');
  assert.equal(C.initials('Aldric the Red'), 'AR');
  assert.equal(C.initials('cook'), 'CO');
  assert.equal(C.hereToday(R, '2026-11-20'), R.filter(r => r.LastDate === '2026-11-20').length);
});
