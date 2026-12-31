const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

const R = P.Roster;
test('modes', () => {
  assert.ok(C.rosterFilter(R, { mode: 'staff' }).every(r => r.IsStaff));
  assert.equal(C.rosterFilter(R, { mode: 'today', today: '2026-11-20' }).length, R.filter(r => r.LastDate === '2026-11-20' && !r.Online).length);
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
  assert.equal(C.hereToday(R, '2026-11-20'), R.filter(r => r.LastDate === '2026-11-20' && !r.Online).length);
});
test('online-only rows are not here today', () => {
  const rows = [
    { MundaneId: 1, Persona: 'A', LastDate: '2026-11-21', Online: false },
    { MundaneId: 2, Persona: 'B', LastDate: '2026-11-21', Online: true },
    { MundaneId: 3, Persona: 'C', LastDate: '2026-11-20', Online: false }
  ];
  assert.equal(C.hereToday(rows, '2026-11-21'), 1);
  assert.deepEqual(C.rosterFilter(rows, { mode: 'today', today: '2026-11-21' }).map(r => r.Persona), ['A']);
  assert.equal(C.rosterFilter(rows, { mode: 'all' }).length, 3);
});
test('search finds a park by name or abbreviation, and a kingdom by abbreviation', () => {
  const rows = [
    { Persona: 'Aldric', ParkName: 'Crystal Groves', ParkAbbr: 'CG', KingdomAbbr: 'EH' },
    { Persona: 'Bran', ParkName: 'Stonegate', ParkAbbr: 'SG', KingdomAbbr: 'BL' },
    { Persona: 'Cass' }
  ];
  const find = (q) => C.rosterFilter(rows, { q }).map((r) => r.Persona);
  assert.deepEqual(find('stonegate'), ['Bran']);
  assert.deepEqual(find('cg'), ['Aldric']);
  assert.deepEqual(find('bl'), ['Bran']);
  assert.deepEqual(find('cas'), ['Cass']);
  assert.deepEqual(find('nowhere'), []);
});
test('peopleEmptyTitle: quotes a search, otherwise explains the chip', () => {
  assert.equal(C.peopleEmptyTitle('zed', 'park', 'live'), 'No one matches \u201Czed\u201D.');
  assert.equal(C.peopleEmptyTitle('', 'park', 'live'), 'No one from your park is signed in yet.');
  assert.equal(C.peopleEmptyTitle('  ', 'park', 'ended'), 'No one from your park signed in.');
  assert.equal(C.peopleEmptyTitle('', 'today', 'live'), 'No one has signed in today yet.');
  assert.equal(C.peopleEmptyTitle('', 'staff', 'live'), 'No staff are signed in yet.');
  ['today', 'park', 'staff', 'all'].forEach((m) => ['live', 'ended'].forEach((s) => assert.ok(!/\u201C/.test(C.peopleEmptyTitle('', m, s)))));
});
