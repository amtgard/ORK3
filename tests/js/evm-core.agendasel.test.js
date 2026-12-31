// Wide Agenda master-detail: default selection, Previous/Next, selection survival.
const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');

const D = '2026-12-19';
let seq = 1;
function it(title, start, end, extra) {
  return Object.assign({ EventScheduleId: seq++, Title: title, StartTime: D + ' ' + start, EndTime: end ? D + ' ' + end : '', Leads: [] }, extra || {});
}
const row = (item) => ({ item });
const NOW = D + ' 13:40';

const tavern = it('Tavern', '09:00', '22:00');
const tourney = it('Tourney', '10:00', '15:00');
const court = it('Court', '13:00', '14:00');
const ledOne = it('Class I lead', '13:30', '15:30', { Leads: [{ MundaneId: 7, Persona: 'Me' }] });
const later = it('Feast', '18:00', '20:00');
const later2 = it('Bardic', '20:00', '22:00');
const rows = [tavern, tourney, court, ledOne, later, later2].map(row);

test('agendaDefaultSel: happening now, earliest-ending first', () => {
  assert.equal(C.agendaDefaultSel(rows, NOW, { isToday: true }), court.EventScheduleId);
});

test('agendaDefaultSel: an item the viewer leads, or pinned, wins over earlier-ending ones', () => {
  assert.equal(C.agendaDefaultSel(rows, NOW, { isToday: true, meId: 7 }), ledOne.EventScheduleId);
  assert.equal(C.agendaDefaultSel(rows, NOW, { isToday: true, pins: [tavern.EventScheduleId] }), tavern.EventScheduleId);
  // Both preferred: the earliest-ending of those.
  assert.equal(C.agendaDefaultSel(rows, NOW, { isToday: true, meId: 7, pins: [String(tavern.EventScheduleId)] }), ledOne.EventScheduleId);
});

test('agendaDefaultSel: nothing on now -> the next item to start today', () => {
  const evening = [tavern, later, later2].map(row).slice(1); // only later items
  assert.equal(C.agendaDefaultSel(evening, NOW, { isToday: true }), later.EventScheduleId);
  assert.equal(C.agendaDefaultSel([court, later].map(row), D + ' 16:00', { isToday: true }), later.EventScheduleId);
});

test('agendaDefaultSel: another day, or everything over -> the first row; empty -> null', () => {
  assert.equal(C.agendaDefaultSel(rows, NOW, { isToday: false }), tavern.EventScheduleId);
  assert.equal(C.agendaDefaultSel([court, later].map(row), D + ' 23:30', { isToday: true }), court.EventScheduleId);
  assert.equal(C.agendaDefaultSel([], NOW, { isToday: true }), null);
  assert.equal(C.agendaDefaultSel(null, NOW, {}), null);
});

const L = [{ id: 1, t: 540 }, { id: 2, t: 600 }, { id: 3, t: 780 }, { id: 4, t: 1080 }];

test('agendaNeighbour: steps through the shown list, null at the ends', () => {
  assert.deepEqual(C.agendaNeighbour(L, 2, 1), { id: 3, index: 2, total: 4 });
  assert.deepEqual(C.agendaNeighbour(L, 2, -1), { id: 1, index: 0, total: 4 });
  assert.equal(C.agendaNeighbour(L, 1, -1), null);
  assert.equal(C.agendaNeighbour(L, 4, 1), null);
  assert.deepEqual(C.agendaNeighbour(L, '3', 1), { id: 4, index: 3, total: 4 });
  assert.equal(C.agendaNeighbour([], 1, 1), null);
});

test('agendaNeighbour: a filtered-out selection steps by its time', () => {
  // Selected item 9 at 12:00 is hidden by a filter: Next = the first row after noon, Prev = the last before.
  assert.equal(C.agendaNeighbour(L, 9, 1, 720).id, 3);
  assert.equal(C.agendaNeighbour(L, 9, -1, 720).id, 2);
  assert.equal(C.agendaNeighbour(L, 9, 1, 1200), null);
  assert.equal(C.agendaNeighbour(L, 9, -1, 500), null);
  // No time known: Next starts at the top, Previous has nowhere to go.
  assert.equal(C.agendaNeighbour(L, 9, 1, null).id, 1);
  assert.equal(C.agendaNeighbour(L, 9, -1, null), null);
});

test('agendaSelResolve: an existing selection always survives, highlighted only when listed', () => {
  assert.deepEqual(C.agendaSelResolve(3, 780, L, true, 1), { id: 3, shown: true, removed: false });
  assert.deepEqual(C.agendaSelResolve(9, 720, L, true, 1), { id: 9, shown: false, removed: false });
  // Filters hide everything: still selected.
  assert.deepEqual(C.agendaSelResolve(3, 780, [], true, null), { id: 3, shown: false, removed: false });
});

test('agendaSelResolve: nothing selected -> the fallback (default rule)', () => {
  assert.deepEqual(C.agendaSelResolve(null, null, L, false, 2), { id: 2, shown: true, removed: false });
  assert.deepEqual(C.agendaSelResolve(null, null, [], false, null), { id: null, shown: false, removed: false });
});

test('agendaSelResolve: a deleted selection falls to the next row by time, else the previous', () => {
  assert.deepEqual(C.agendaSelResolve(9, 700, L, false, 1), { id: 3, shown: true, removed: true });
  assert.deepEqual(C.agendaSelResolve(9, 1200, L, false, 1), { id: 4, shown: true, removed: true });
  assert.deepEqual(C.agendaSelResolve(9, 700, [], false, null), { id: null, shown: false, removed: true });
});

test('itemStartAbs: absolute minutes, null without a start', () => {
  assert.equal(C.itemStartAbs(court) - C.itemStartAbs(tourney), 180);
  assert.equal(C.itemStartAbs({}), null);
});
