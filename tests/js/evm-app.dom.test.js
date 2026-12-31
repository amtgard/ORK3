const test = require('node:test');
const assert = require('node:assert/strict');
const { _pure: P } = require('../../orkui/template/revised-frontend/script/event-mode/evm-app.js');

test('parseHash: tabs, items, sub-state, aliases, junk', () => {
  assert.deepEqual(P.parseHash('#agenda/item-12'), { tab: 'agenda', item: 12 });
  assert.deepEqual(P.parseHash('#people/staff'), { tab: 'people', sub: 'staff' });
  assert.deepEqual(P.parseHash('#feast'), { tab: 'feast' });
  assert.deepEqual(P.parseHash('#map'), { tab: 'map' });
  assert.deepEqual(P.parseHash('#me'), { tab: 'today' });
  assert.deepEqual(P.parseHash(''), { tab: 'today' });
  assert.deepEqual(P.parseHash('#nonsense/item-3'), { tab: 'today' });
  assert.deepEqual(P.parseHash('#agenda/item-x'), { tab: 'agenda' });
  // Long form of the item deep link (wide Agenda selection writes the canonical item-N form).
  assert.deepEqual(P.parseHash('#agenda/item/12'), { tab: 'agenda', item: 12 });
  assert.deepEqual(P.parseHash('#agenda/item/x'), { tab: 'agenda' });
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
test('jitter: +/-20% around the delay; null stays null', () => {
  assert.equal(P.jitter(60000, 0), 48000);
  assert.equal(P.jitter(60000, 0.5), 60000);
  assert.ok(P.jitter(60000, 0.999999) <= 72000 && P.jitter(60000, 0.999999) > 71990);
  assert.equal(P.jitter(null, 0.3), null);
});
test('shouldPoll: only live/upcoming and visible', () => {
  assert.equal(P.shouldPoll('live', true), true);
  assert.equal(P.shouldPoll('upcoming', true), true);
  assert.equal(P.shouldPoll('live', false), false);
  assert.equal(P.shouldPoll('ended', true), false);
});
test('jumpDir: rule above the visible band points up, otherwise down', () => {
  assert.equal(P.jumpDir(-40, 256), 'up');
  assert.equal(P.jumpDir(900, 256), 'down');
});
test('dragOutcome: dismiss past 25% of the height or on a downward flick; else spring back', () => {
  assert.equal(P.dragOutcome(101, 400, 0), 'dismiss');
  assert.equal(P.dragOutcome(99, 400, 0.1), 'stay');
  assert.equal(P.dragOutcome(30, 400, 0.8), 'dismiss');
  assert.equal(P.dragOutcome(8, 400, 2), 'stay');
  assert.equal(P.dragOutcome(-20, 400, 0), 'stay');
  assert.equal(P.dragOutcome(50, 0, 1), 'stay');
});
test('menuModel: two groups; destructive and exit in the second; switch only with other events', () => {
  const [g1, g2] = P.menuModel(false);
  assert.deepEqual(g1.map((m) => m.key), ['share', 'ics', 'refresh']);
  assert.deepEqual(g2.map((m) => m.key), ['clear', 'exit']);
  assert.equal(g2[0].tone, 'danger');
  assert.ok(g2[0].sub && g2[0].sub.length < 70, 'one-line explanation under Clear');
  assert.equal(g2[1].nav, true);
  assert.deepEqual(P.menuModel(true)[0].map((m) => m.key), ['share', 'ics', 'switch', 'refresh']);
  assert.equal(P.menuModel(true)[0][2].nav, true);
});
test('readReply: only the server saying so means logged out; a proxy or portal page is a failed request', () => {
  assert.equal(P.readReply(true, '{"status":5}').kind, 'auth');
  assert.equal(P.readReply(true, '{"status":3}').kind, 'gone');
  assert.deepEqual(P.readReply(true, '{"status":0,"Rev":"a"}'), { kind: 'ok', data: { status: 0, Rev: 'a' } });
  assert.equal(P.readReply(true, '<html>Accept the Wi-Fi terms</html>').kind, 'fail');
  assert.equal(P.readReply(false, '<html>502</html>').kind, 'fail');
  assert.equal(P.readReply(false, '{"status":0}').kind, 'fail');
  assert.equal(P.readReply(true, 'null').kind, 'fail');
  assert.equal(P.readReply(true, '{"status":1}').kind, 'fail');
});
test('rsvpPressed: nothing is pressed without an answer; Not going is never shown as chosen', () => {
  assert.equal(P.rsvpPressed('going', 'going'), true);
  assert.equal(P.rsvpPressed('going', 'interested'), false);
  ['', null, undefined].forEach((r) => ['going', 'interested', ''].forEach((o) => assert.equal(P.rsvpPressed(r, o), false)));
});
test('focusSelector: tells apart controls that share an action', () => {
  const sel = (attrs) => P.focusSelector((k) => (k in attrs ? attrs[k] : null));
  assert.equal(sel({ 'data-act': 'map-zoom', 'data-dir': '1' }), '[data-act="map-zoom"][data-dir="1"]');
  assert.equal(sel({ 'data-act': 'map-place', 'data-id': '7', 'data-place': 'Bob "the" Hall' }), '[data-act="map-place"][data-id="7"][data-place="Bob \\"the\\" Hall"]');
  assert.notEqual(sel({ 'data-act': 'map-select', 'data-place': 'A', 'data-src': 'list' }), sel({ 'data-act': 'map-select', 'data-place': 'A', 'data-id': '3' }));
  assert.equal(sel({}), null);
});
