const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');

test('avatarTone: 0..7, stable, case-insensitive, spread across the palette', () => {
  assert.equal(C.avatarTone('Buggi'), C.avatarTone('buggi'));
  const n = [0, 0, 0, 0, 0, 0, 0, 0];
  for (let i = 0; i < 800; i++) { const t = C.avatarTone('Persona ' + i); assert.ok(t >= 0 && t < 8); n[t]++; }
  n.forEach((c) => assert.ok(c > 60, 'every tone is used'));
});
test('shortHost: strips a leading Kingdom/Principality of, keeps anything else', () => {
  assert.equal(C.shortHost('The Kingdom of Crystal Groves'), 'Crystal Groves');
  assert.equal(C.shortHost('Principality of the Nine Blades'), 'Nine Blades');
  assert.equal(C.shortHost('Port Union'), 'Port Union');
  assert.equal(C.shortHost(''), '');
});
test('venueLine: the address once when it already carries the city', () => {
  assert.equal(C.venueLine({ Address: '167 Fairground Rd, Clear Brook, VA 22624, USA', City: 'Clear Brook', Province: 'Virginia', PostalCode: '22624' }), '167 Fairground Rd, Clear Brook, VA 22624, USA');
  assert.equal(C.venueLine({ Address: '1 Main St', City: 'Springfield', Province: 'IL', PostalCode: '62701' }), '1 Main St, Springfield, IL 62701');
  assert.equal(C.venueLine({ City: 'Springfield' }), 'Springfield');
  assert.equal(C.venueLine(null), '');
});
test('namesShort: two names shown; more collapse to the first + N', () => {
  assert.deepEqual(C.namesShort(['A', 'B'], 2), { shown: ['A', 'B'], more: 0 });
  assert.deepEqual(C.namesShort(['A', 'B', 'C'], 2), { shown: ['A'], more: 2 });
});
test('dietGlyphs: FA 7 Free glyphs for known diets; all=true only when every part is recognised', () => {
  const a = C.dietGlyphs('Vegetarian, Gluten-free');
  assert.deepEqual(a.tags.map((t) => t.icon), ['fa-leaf', 'fa-wheat-awn-circle-exclamation']);
  assert.equal(a.all, true);
  const b = C.dietGlyphs('Vegan option on request');
  assert.deepEqual(b.tags.map((t) => t.key), ['vegan']);
  assert.equal(b.all, false);
  assert.deepEqual(C.dietGlyphs('dairy free').tags.map((t) => t.icon), ['fa-cheese']);
  assert.deepEqual(C.dietGlyphs('Contains nuts').tags, []);
  assert.deepEqual(C.dietGlyphs(''), { tags: [], all: false });
});
test('leadLabel: the viewer is "You" and is dropped when leading alone', () => {
  const me = { MundaneId: 7, Persona: 'Tobias of Heraldsbridge' };
  const a = { MundaneId: 1, Persona: 'Art' }, b = { MundaneId: 2, Persona: 'Buggi' }, c = { MundaneId: 3, Persona: 'Cass' };
  assert.equal(C.leadLabel([me], 7, 2), '');
  assert.equal(C.leadLabel([me, a], 7, 2), 'You, Art');
  assert.equal(C.leadLabel([a, me, b, c], 7, 2), 'You, Art +2');
  assert.equal(C.leadLabel([a, b, c], 7, 2), 'Art, Buggi +1');
  assert.equal(C.leadLabel([a, b], 0, 2), 'Art, Buggi');
  assert.equal(C.leadLabel([], 7, 2), '');
});
test('dayTime: board-day weekday + span ("Sat 11:30a-12:30p"); after midnight keeps the board day', () => {
  assert.equal(C.dayTime('2026-12-19', '11:30a\u201312:30p'), 'Sat 11:30a\u201312:30p');
  // A 1am Sunday item belongs to Saturday's board day (5am rule): segments() gives day 2026-12-19.
  const EB = require('../../orkui/template/revised-frontend/script/event-board/evb-core.js');
  const sg = EB.segments({ StartTime: '2026-12-20 01:00', EndTime: '2026-12-20 02:00' })[0];
  assert.equal(C.dayTime(sg.day, 'x'), 'Sat x');
});
