const test = require('node:test');
const assert = require('node:assert/strict');
const S = require('../../orkui/template/default/script/battlegame-suggest.js');
const catalog = require('../fixtures/battlegames/catalog.json');

test('storageKey is per park and day and never trusts its input', () => {
  assert.equal(S.storageKey(41, '2026-12-15'), 'bgl-suggest:41:2026-12-15');
  assert.equal(S.storageKey('41abc', '2026-12-15'), 'bgl-suggest:41:2026-12-15');
  assert.notEqual(S.storageKey(41, '2026-12-15'), S.storageKey(42, '2026-12-15'));
  assert.notEqual(S.storageKey(41, '2026-12-15'), S.storageKey(41, '2026-12-16'));
});

test('mergeOverride: the override wins, bad stored values are ignored', () => {
  assert.deepEqual(S.mergeOverride(null, 7), { n: null, reeves: false, used: 7, overridden: false });
  assert.deepEqual(S.mergeOverride('{"n":12,"reeves":true}', 7), { n: 12, reeves: true, used: 12, overridden: true });
  for (const bad of ['not json', '{"n":0}', '{"n":-3}', '{"n":2.5}', '{"n":"9"}', '{"n":2001}', '[]', '{}']) {
    const m = S.mergeOverride(bad, 5);
    assert.equal(m.n, null, bad);
    assert.equal(m.used, 5, bad);
  }
});

test('chipsFor merges server chips, the note and the map chip without duplicates', () => {
  assert.deepEqual(S.chipsFor({ why: ['Ideal for 8'], note: null, on_park_field: false }), ['Ideal for 8']);
  assert.deepEqual(S.chipsFor({ why: ['Played here today', 'Played here today'], note: 'Odd number: one side will be short.' }),
    ['Played here today', 'Odd number: one side will be short.']);
  assert.deepEqual(S.chipsFor({ why: ["Has a map for this park's field"], on_park_field: true }), ["Has a map for this park's field"]);
  assert.deepEqual(S.chipsFor({}), []);
});

test('shouldRefetch: never while busy, at most every ten seconds', () => {
  assert.equal(S.shouldRefetch(0, 1000, false), true);
  assert.equal(S.shouldRefetch(1000, 5000, false), false);
  assert.equal(S.shouldRefetch(1000, 11000, false), true);
  assert.equal(S.shouldRefetch(1000, 90000, true), false);
});

test('buildRequest sends only what differs from the defaults', () => {
  const base = { park: 5, date: '2026-12-15', n: null, reeves: false, minutes: null, youth: false, includeUnset: false, fieldId: null, rulesTouched: false, rules: [], modeGroups: [], props: [], purpose: [] };
  assert.deepEqual(S.buildRequest(base), [['park_id', 5], ['date', '2026-12-15']]);
  const f = S.buildRequest(Object.assign({}, base, { n: 9, reeves: true, youth: true, rulesTouched: true, rules: ['no_stakes'], modeGroups: ['classless'], props: ['bell'] }));
  assert.deepEqual(f, [['park_id', 5], ['date', '2026-12-15'], ['n', 9], ['reeves_in_count', 1], ['youth', 1], ['rules_touched', 1], ['rules[]', 'no_stakes'], ['mode_groups[]', 'classless'], ['props[]', 'bell']]);
  // rules_touched with nothing ticked sends the flag alone: "no rules" is a choice, not a default.
  assert.deepEqual(S.buildRequest(Object.assign({}, base, { rulesTouched: true })).slice(2), [['rules_touched', 1]]);
});

test('the panel lists only filter keys the catalogue knows (the server drops the rest)', () => {
  const src = require('node:fs').readFileSync(require.resolve('../../orkui/template/default/script/battlegame-suggest.js'), 'utf8');
  const keys = (name) => [...src.match(new RegExp(name + ' = \\[(.*?)\\];', 's'))[1].matchAll(/\['([a-z_]+)',/g)].map((m) => m[1]);
  for (const k of keys('var PROPS')) assert.ok(k in catalog.PROP_KINDS, 'prop ' + k);
  for (const k of keys('var MODE_GROUPS')) assert.ok(k in catalog.MODE_GROUPS, 'group ' + k);
  for (const k of keys('var PURPOSES')) assert.ok(k in catalog.PURPOSES, 'purpose ' + k);
});

test('BglSlots: a broken add-on never stops the others', () => {
  S.BglSlots._reset();
  const seen = [];
  S.BglSlots.register('x', () => { throw new Error('boom'); });
  S.BglSlots.register('x', (host, ctx) => seen.push([host, ctx.v]));
  S.BglSlots.render('x', 'H', { v: 1 });
  assert.deepEqual(seen, [['H', 1]]);
  S.BglSlots.render('nothing', 'H');
});
