const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');
const P = require('./fixtures/evm-payload.json');

test('Full replaces the payload', () => {
  const full = { Rev: 'n', Event: {} };
  assert.equal(C.mergeSnapshot(P, { Full: true, Payload: full }), full);
});
test('partial merges Counts, Me, Others only', () => {
  const m = C.mergeSnapshot(P, { Full: false, Counts: { Going: 1, Interested: 2, Here: 3 }, Me: null, Others: [] });
  assert.deepEqual(m.Counts, { Going: 1, Interested: 2, Here: 3 });
  assert.equal(m.Me, null);
  assert.deepEqual(m.Others, []);
  assert.equal(m.Schedule, P.Schedule);
  assert.notEqual(m, P);
  assert.equal(P.Counts.Going, 210);
});
