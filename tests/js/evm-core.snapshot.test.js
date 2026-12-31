const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

const clone = (x) => JSON.parse(JSON.stringify(x));
const withRrev = (rrev, extra) => Object.assign({}, P, { RosterRev: rrev, RosterHidden: false }, extra || {});

test('Full replaces the payload', () => {
  const full = { Rev: 'n', Event: {}, Roster: [{ MundaneId: 1 }], RosterRev: 'r1' };
  const m = C.mergeSnapshot(P, { Full: true, Payload: full });
  assert.equal(m.Rev, 'n');
  assert.equal(m.Event, full.Event);
  assert.equal(m.Roster, full.Roster);
  assert.equal(m.RosterRev, 'r1');
  assert.equal(m.RosterHidden, false);
});
test('Full without RosterRev (older server) reads RosterRev as empty', () => {
  const m = C.mergeSnapshot(P, { Full: true, Payload: { Rev: 'n', Event: {}, Roster: [] } });
  assert.equal(m.RosterRev, '');
  assert.equal(m.RosterHidden, false);
});
test('Full takes top-level Rev/RosterRev when the Payload lacks them', () => {
  const m = C.mergeSnapshot(P, { Full: true, Rev: 'top', RosterRev: 'rr', Payload: { Event: {}, Roster: [] } });
  assert.equal(m.Rev, 'top');
  assert.equal(m.RosterRev, 'rr');
});
test('Full with RosterHidden drops any rows sent with it', () => {
  const m = C.mergeSnapshot(P, { Full: true, Payload: { Rev: 'n', Event: {}, Roster: [{ MundaneId: 1 }], RosterRev: 'x', RosterHidden: true } });
  assert.deepEqual(m.Roster, []);
  assert.equal(m.RosterRev, '');
  assert.equal(m.RosterHidden, true);
});
test('partial merges Counts, Me, Others only', () => {
  const m = C.mergeSnapshot(P, { Full: false, Counts: { Going: 1, Interested: 2, Here: 3 }, Me: null, Others: [] });
  assert.deepEqual(m.Counts, { Going: 1, Interested: 2, Here: 3 });
  assert.equal(m.Me, null);
  assert.deepEqual(m.Others, []);
  assert.equal(m.Schedule, P.Schedule);
  assert.equal(m.Roster, P.Roster);
  assert.equal(m.RosterRev, '');
  assert.notEqual(m, P);
  assert.equal(P.Counts.Going, 210);
});

// ---- #24 rrev delta
test('delta without a Roster key keeps the existing roster and takes the new Rev/RosterRev', () => {
  const base = withRrev('r1');
  const m = C.mergeSnapshot(base, { Full: false, Rev: 'rev2', RosterRev: 'r1', Counts: { Going: 9, Interested: 0, Here: 8 }, Me: P.Me, Others: [] });
  assert.equal(m.Roster, base.Roster);
  assert.equal(m.Rev, 'rev2');
  assert.equal(m.RosterRev, 'r1');
  assert.equal(m.RosterHidden, false);
  assert.equal(m.Counts.Here, 8);
});
test('delta with a Roster replaces the roster and RosterRev, and clears RosterDropped', () => {
  const base = withRrev('', { Roster: [], RosterDropped: true });
  const rows = [{ MundaneId: 5, Persona: 'New' }];
  const m = C.mergeSnapshot(base, { Full: false, Rev: P.Rev, RosterRev: 'r2', Roster: rows, Counts: P.Counts, Me: P.Me, Others: [] });
  assert.equal(m.Roster, rows);
  assert.equal(m.RosterRev, 'r2');
  assert.equal('RosterDropped' in m, false);
  assert.equal(base.RosterDropped, true);
});
test('delta: RosterHidden flips true -> roster cleared, never kept stale', () => {
  const m = C.mergeSnapshot(withRrev('r1'), { Full: false, Rev: P.Rev, RosterRev: '', RosterHidden: true, Counts: P.Counts, Me: P.Me, Others: [] });
  assert.deepEqual(m.Roster, []);
  assert.equal(m.RosterHidden, true);
  assert.ok(P.Roster.length > 0);
});
test('delta: RosterRev dropping to empty without a RosterHidden key is read as hidden', () => {
  const m = C.mergeSnapshot(withRrev('r1'), { Full: false, RosterRev: '', Counts: P.Counts, Me: P.Me, Others: [] });
  assert.equal(m.RosterHidden, true);
  assert.deepEqual(m.Roster, []);
});
test('delta: hidden -> entitled when a Roster arrives with a RosterRev', () => {
  const base = withRrev('', { Roster: [], RosterHidden: true });
  const m = C.mergeSnapshot(base, { Full: false, RosterRev: 'r3', Roster: P.Roster, Counts: P.Counts, Me: P.Me, Others: [] });
  assert.equal(m.RosterHidden, false);
  assert.equal(m.Roster, P.Roster);
  assert.equal(m.RosterRev, 'r3');
});
test('delta: a still-hidden roster stays hidden when no Roster key arrives', () => {
  const base = withRrev('', { Roster: [], RosterHidden: true });
  const m = C.mergeSnapshot(base, { Full: false, RosterRev: '', Counts: P.Counts, Me: P.Me, Others: [] });
  assert.equal(m.RosterHidden, true);
  assert.deepEqual(m.Roster, []);
});
test('delta from an older server (no RosterRev key) leaves roster state alone', () => {
  const base = withRrev('r1');
  const m = C.mergeSnapshot(base, { Full: false, Counts: P.Counts, Me: P.Me, Others: [] });
  assert.equal(m.RosterRev, 'r1');
  assert.equal(m.RosterHidden, false);
  assert.equal(m.Roster, base.Roster);
});
test('rosterRevOf: absent or null is empty', () => {
  assert.equal(C.rosterRevOf({}), '');
  assert.equal(C.rosterRevOf({ RosterRev: null }), '');
  assert.equal(C.rosterRevOf(null), '');
  assert.equal(C.rosterRevOf({ RosterRev: 'abc' }), 'abc');
});

// ---- #5 persistence of a hidden roster
test('snapRecord never persists a hidden roster', () => {
  const hidden = Object.assign(clone(P), { RosterHidden: true, RosterRev: 'stale' });
  const r = C.snapRecord(hidden, 9001, 1000, false);
  assert.deepEqual(r.payload.Roster, []);
  assert.equal(r.payload.RosterRev, '');
  assert.equal(r.payload.RosterHidden, true);
  assert.equal('RosterDropped' in r.payload, false);
});
test('snapRecord: a dropped roster also drops RosterRev so the next poll refetches it', () => {
  const r = C.snapRecord(withRrev('r1'), 9001, 1000, true);
  assert.deepEqual(r.payload.Roster, []);
  assert.equal(r.payload.RosterRev, '');
  assert.equal(r.payload.RosterDropped, true);
  const kept = C.snapRecord(withRrev('r1'), 9001, 1000, false);
  assert.equal(kept.payload.RosterRev, 'r1');
  assert.equal(kept.payload.Roster.length, P.Roster.length);
});
test('signedOut: nothing personal is left, the public event stays', () => {
  const before = { Event: { Name: 'E' }, Counts: { Here: 3 }, Schedule: [1], Me: { MundaneId: 9 }, Others: [1], Roster: [{ Persona: 'A' }], RosterRev: 'abc', RosterHidden: false };
  const out = C.signedOut(before);
  assert.equal(out.Me, null);
  assert.deepEqual([out.Others, out.Roster, out.RosterRev, out.RosterHidden], [[], [], '', true]);
  assert.deepEqual([out.Event.Name, out.Counts.Here, out.Schedule], ['E', 3, [1]]);
  assert.equal(before.Me.MundaneId, 9, 'input untouched');
});
