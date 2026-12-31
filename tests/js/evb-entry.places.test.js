'use strict';
// Places in the quick line's suggestion lists (evb-entry.js locationOptions, placeLeadOptions).
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const dir = path.join(__dirname, '../../orkui/template/revised-frontend/script/event-board');
const Core = require(path.join(dir, 'evb-core.js'));
const ctx = vm.createContext({ EvBoardCore: Core });
vm.runInContext(fs.readFileSync(path.join(dir, 'evb-entry.js'), 'utf8'), ctx);
const raw = ctx.EvBoardEntry;
// The module runs in its own realm; copy results out so deepEqual compares like with like.
const plain = (v) => JSON.parse(JSON.stringify(v));
const Entry = {
  locationOptions: (...a) => plain(raw.locationOptions(...a)),
  placeLeadOptions: (...a) => plain(raw.placeLeadOptions(...a)),
  labelSpelling: (...a) => raw.labelSpelling(...a)
};

const places = Core.placesFromPois([
  { id: 1, label: 'Main Fighting Field', aliases: ['Battlefield'], icon: 'site-field', color: 'red' },
  { id: 2, label: 'Feast Hall', aliases: [], icon: 'site-feast', color: '' },
  { id: 3, label: 'Archery Range', aliases: ['The Butts'], icon: 'site-archery', color: '' }
]);

test('map places come first, as places carrying their icon', () => {
  const o = Entry.locationOptions('', ['Pavilion'], places);
  assert.deepEqual(o.map((x) => x.label), ['Main Fighting Field', 'Feast Hall', 'Archery Range', 'Pavilion']);
  assert.deepEqual(o.map((x) => !!x.place), [true, true, true, false]);
  assert.equal(o[0].icon, 'site-field');
  assert.equal(o[0].color, 'red');
  assert.equal(o[0].insert, 'Main Fighting Field');
});

test('an alias matches, and inserts the place name', () => {
  const o = Entry.locationOptions('battle', [], places);
  assert.deepEqual(o.map((x) => [x.label, x.insert, x.place]), [['Main Fighting Field', 'Main Fighting Field', true]]);
});

test('a name matches by prefix before it matches by contains, by place key', () => {
  const o = Entry.locationOptions('field', [], places);
  assert.deepEqual(o.map((x) => x.label), ['Main Fighting Field']);
  const p = Entry.locationOptions('hall', [], places);
  assert.deepEqual(p.map((x) => x.label), ['Feast Hall']);
  const q = Entry.locationOptions('the butts', [], places);
  assert.deepEqual(q.map((x) => x.label), ['Archery Range']);
});

test('a schedule location whose key is a place or alias is not listed twice', () => {
  const o = Entry.locationOptions('', ['feast hall', 'BATTLEFIELD', 'Pavilion'], places);
  assert.deepEqual(o.map((x) => x.label), ['Main Fighting Field', 'Feast Hall', 'Archery Range', 'Pavilion']);
});

test('exact is set for the place name, not for an alias', () => {
  assert.equal(Entry.locationOptions('Feast Hall', [], places)[0].exact, true);
  assert.equal(Entry.locationOptions('Battlefield', [], places)[0].exact, false);
});

test('without places it is the old list of locations', () => {
  const o = Entry.locationOptions('pa', ['Pavilion', 'Main Field', 'Spa'], undefined);
  assert.deepEqual(o.map((x) => x.label), ['Pavilion', 'Spa']);
  assert.ok(o.every((x) => !x.place));
});

test('an @ query offers the places whose name key begins with it', () => {
  assert.deepEqual(Entry.placeLeadOptions('Main', places).map((o) => o.place.name), ['Main Fighting Field']);
  assert.deepEqual(Entry.placeLeadOptions('main f', places).map((o) => o.place.name), ['Main Fighting Field']);
  assert.deepEqual(Entry.placeLeadOptions('', places), []);
  assert.deepEqual(Entry.placeLeadOptions('zzz', places), []);
});

test('save: a variant of a place name takes the place spelling; an alias stays as typed', () => {
  assert.equal(Entry.labelSpelling('main fighting  field', places), 'Main Fighting Field');
  assert.equal(Entry.labelSpelling("FEAST hall!", places), 'Feast Hall');
  assert.equal(Entry.labelSpelling('Battlefield', places), 'Battlefield');   // an alias is not rewritten
  assert.equal(Entry.labelSpelling('the butts', places), 'the butts');
  assert.equal(Entry.labelSpelling('Pavilion', places), 'Pavilion');
  assert.equal(Entry.labelSpelling('', places), '');
  assert.equal(Entry.labelSpelling('Feast Hall', []), 'Feast Hall');
});

test('an @ query matches as the at list does: aliases and inside a name, prefixes first', () => {
  const list = Core.placesFromPois([
    { id: 1, label: 'Tournament Barn', aliases: [], icon: 'shape-pin', color: '' },
    { id: 2, label: 'Main Field', aliases: ['Battlefield'], icon: 'shape-pin', color: '' }
  ]);
  const o = Entry.placeLeadOptions('Ba', list);
  assert.deepEqual(o.map((x) => [x.place.name, x.inside]), [['Main Field', false], ['Tournament Barn', true]]);
  assert.deepEqual(o.map((x) => x.place.name), Entry.locationOptions('Ba', [], list).map((x) => x.label));
});
