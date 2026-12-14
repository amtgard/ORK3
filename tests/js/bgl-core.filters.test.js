const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/default/script/battlegame-core.js');

function fakeStorage(initial) {
  const m = Object.assign({}, initial);
  return { getItem: (k) => (k in m ? m[k] : null), setItem: (k, v) => { m[k] = String(v); }, removeItem: (k) => { delete m[k]; }, dump: () => m };
}
const throwing = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); }, removeItem() { throw new Error('denied'); } };

test('filtersToQuery: stable order, drops empties, joins lists, booleans become 1', () => {
  const q = C.filtersToQuery({ q: 'bell', players: 8, mode: ['ditch', 'militia'], no_archery: true, youth: false, tag: [], credit: '', sort: null, page: 1 });
  assert.equal(q, 'mode=ditch%2Cmilitia&no_archery=1&page=1&players=8&q=bell');
  // key order does not matter
  assert.equal(C.filtersToQuery({ players: 8, q: 'bell' }), C.filtersToQuery({ q: 'bell', players: 8 }));
  assert.equal(C.filtersToQuery({}), '');
  assert.equal(C.filtersToQuery(null), '');
});

test('filtersToQuery encodes values', () => {
  assert.equal(C.filtersToQuery({ q: 'a b&c=d' }), 'q=a%20b%26c%3Dd');
});

test('constraintsFromQuery survives a malformed percent escape', () => {
  assert.deepEqual(C.constraintsFromQuery('?q=100%&no_siege=1'), { no_siege: true });
  assert.deepEqual(C.constraintsFromQuery('?no_siege=1&q=%E0%A4%A'), { no_siege: true });
  assert.deepEqual(C.constraintsFromQuery('?%E0%A4%A=1&youth=on'), { youth: true });
});

test('constraintsFromQuery reads only the constraint switches, with or without ?', () => {
  assert.deepEqual(C.constraintsFromQuery('?no_archery=1&q=x&youth=on&include_unset=1&players=8'), { no_archery: true, youth: true });
  assert.deepEqual(C.constraintsFromQuery('newcomer=true&no_siege=0'), { newcomer: true });
  assert.deepEqual(C.constraintsFromQuery(''), {});
  assert.deepEqual(C.constraintsFromQuery(null), {});
});

test('round trip: query -> constraints -> query keeps only the switches that were on', () => {
  const q = '?q=bell&no_archery=1&youth=on&sort=title';
  assert.equal(C.filtersToQuery(C.constraintsFromQuery(q)), 'no_archery=1&youth=1');
  assert.equal(C.filtersToQuery(C.constraintsFromQuery(C.filtersToQuery(C.constraintsFromQuery(q)))), 'no_archery=1&youth=1');
});

test('constraint switches are the eight from the spec', () => {
  assert.deepEqual(C.CONSTRAINT_SWITCHES, ['no_archery', 'nothing_thrown', 'no_siege', 'no_casters', 'wants_archery', 'nothing_staked', 'youth', 'newcomer']);
});

test('stored constraints round trip and drop unknown names', () => {
  const s = fakeStorage();
  assert.deepEqual(C.storedConstraints(s), []);
  C.storeConstraints(s, ['youth', 'bogus', 'no_archery', 'youth']);
  assert.deepEqual(C.storedConstraints(s), ['no_archery', 'youth']);
  C.storeConstraints(s, []);
  assert.deepEqual(C.storedConstraints(s), []);
});

test('stored constraints survive junk and a storage that throws', () => {
  assert.deepEqual(C.storedConstraints(fakeStorage({ 'bgl-constraints': 'not json' })), []);
  assert.deepEqual(C.storedConstraints(fakeStorage({ 'bgl-constraints': '{"a":1}' })), []);
  assert.deepEqual(C.storedConstraints(fakeStorage({ 'bgl-constraints': '["youth","evil","newcomer"]' })), ['youth', 'newcomer']);
  assert.deepEqual(C.storedConstraints(throwing), []);
  assert.doesNotThrow(() => C.storeConstraints(throwing, ['youth']));
  assert.deepEqual(C.storedConstraints(null), []);
  assert.doesNotThrow(() => C.storeConstraints(null, ['youth']));
});

test('sectionOfField maps error fields to the form section that holds them', () => {
  assert.equal(C.sectionOfField('core.summary'), 'basics');
  assert.equal(C.sectionOfField('core.players_min'), 'players');
  assert.equal(C.sectionOfField('core.team_structure'), 'teams');
  assert.equal(C.sectionOfField('core.lives_mode'), 'lives');
  assert.equal(C.sectionOfField('core.respawn_trigger'), 'lives');
  assert.equal(C.sectionOfField('modes'), 'basics');
  assert.equal(C.sectionOfField('objectives'), 'objectives');
  assert.equal(C.sectionOfField('objectives.0.label'), 'objectives');
  assert.equal(C.sectionOfField('roles.1.name'), 'teams');
  assert.equal(C.sectionOfField('tags.2'), 'basics');
  assert.equal(C.sectionOfField('core.no_such_field'), null);
  assert.equal(C.sectionOfField(''), null);
});
