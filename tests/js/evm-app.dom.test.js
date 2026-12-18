const test = require('node:test');
const assert = require('node:assert/strict');
const { _pure: P } = require('../../orkui/template/revised-frontend/script/event-mode/evm-app.js');

test('parseHash: tabs, items, sub-state, aliases, junk', () => {
  assert.deepEqual(P.parseHash('#agenda/item-12'), { tab: 'agenda', item: 12 });
  assert.deepEqual(P.parseHash('#people/staff'), { tab: 'people', sub: 'staff' });
  assert.deepEqual(P.parseHash('#feast'), { tab: 'feast' });
  assert.deepEqual(P.parseHash('#me'), { tab: 'today' });
  assert.deepEqual(P.parseHash(''), { tab: 'today' });
  assert.deepEqual(P.parseHash('#nonsense/item-3'), { tab: 'today' });
  assert.deepEqual(P.parseHash('#agenda/item-x'), { tab: 'agenda' });
  assert.deepEqual(P.parseHash(null), { tab: 'today' });
});
test('pollDelay: live backs off 60 -> 120 -> 300s; upcoming 300s; ended none', () => {
  assert.equal(P.pollDelay('live', 0), 60000);
  assert.equal(P.pollDelay('live', 1), 120000);
  assert.equal(P.pollDelay('live', 2), 300000);
  assert.equal(P.pollDelay('live', 9), 300000);
  assert.equal(P.pollDelay('upcoming', 0), 300000);
  assert.equal(P.pollDelay('upcoming', 3), 300000);
  assert.equal(P.pollDelay('ended', 0), null);
});
test('shouldPoll: only live/upcoming and visible', () => {
  assert.equal(P.shouldPoll('live', true), true);
  assert.equal(P.shouldPoll('upcoming', true), true);
  assert.equal(P.shouldPoll('live', false), false);
  assert.equal(P.shouldPoll('ended', true), false);
});
