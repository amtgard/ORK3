const test = require('node:test');
const assert = require('node:assert/strict');
const H = require('../../orkui/template/revised-frontend/script/imp/imp-handoff.js');

function fakeStorage(init) {
  const m = Object.assign({}, init || {});
  return {
    getItem: (k) => (Object.prototype.hasOwnProperty.call(m, k) ? m[k] : null),
    setItem: (k, v) => { m[k] = String(v); },
    removeItem: (k) => { delete m[k]; }
  };
}

const NOW = 1796600000000;
const cases = [
  ['fresh, same scope and photo', {from: 'studio', at: NOW - 1000, scope: 'p12', photoId: 9}, true],
  ['exactly ten minutes old',     {from: 'studio', at: NOW - 600000, scope: 'p12', photoId: 9}, true],
  ['older than ten minutes',      {from: 'studio', at: NOW - 600001, scope: 'p12', photoId: 9}, false],
  ['another scope',               {from: 'studio', at: NOW, scope: 'k3', photoId: 9}, false],
  ['another photo',               {from: 'studio', at: NOW, scope: 'p12', photoId: 10}, false],
  ['one without a photo, a page with one', {from: 'studio', at: NOW, scope: 'p12', photoId: 0}, false],
  ['wrong direction',             {from: 'print', at: NOW, scope: 'p12', photoId: 9}, false],
];
for (const [name, obj, ok] of cases) test(name, () => {
  assert.equal(H.accept(JSON.stringify({v: 1, ...obj}), {now: NOW, scope: 'p12', photoId: 9, want: 'studio'}) !== null, ok);
});
test('an unknown version and garbage are ignored', () => {
  assert.equal(H.accept(JSON.stringify({v: 2, from: 'studio', at: NOW, scope: 'p12', photoId: 9}), {now: NOW, scope: 'p12', photoId: 9, want: 'studio'}), null);
  assert.equal(H.accept('{not json', {now: NOW, scope: 'p12', photoId: 9, want: 'studio'}), null);
});
test('missing, null and non-object payloads are ignored', () => {
  const o = {now: NOW, scope: 'p12', photoId: 9, want: 'studio'};
  assert.equal(H.accept(null, o), null);
  assert.equal(H.accept(undefined, o), null);
  assert.equal(H.accept('', o), null);
  assert.equal(H.accept('null', o), null);
  assert.equal(H.accept('[1,2]', o), null);
  assert.equal(H.accept('"x"', o), null);
});
test('a time in the future, or no time at all, is ignored', () => {
  const o = {now: NOW, scope: 'p12', photoId: 9, want: 'studio'};
  assert.equal(H.accept(JSON.stringify({v: 1, from: 'studio', scope: 'p12', photoId: 9}), o), null);
  assert.equal(H.accept(JSON.stringify({v: 1, from: 'studio', at: NOW + 60000, scope: 'p12', photoId: 9}), o), null);
});
test('take always removes the key, accepted or not', () => {
  const store = fakeStorage({[H.KEY]: '{not json'});  assert.equal(H.take(store, {now: NOW, scope: 'p12', photoId: 9, want: 'studio'}), null);  assert.equal(store.getItem(H.KEY), null);
});
test('take returns an accepted handoff once', () => {
  const store = fakeStorage();
  H.write(store, {from: 'studio', scope: 'p12', photoId: 9, title: 'Spring War'}, NOW);
  const got = H.take(store, {now: NOW + 10, scope: 'p12', photoId: 9, want: 'studio'});
  assert.equal(got.title, 'Spring War');
  assert.equal(store.getItem(H.KEY), null);
  assert.equal(H.take(store, {now: NOW + 10, scope: 'p12', photoId: 9, want: 'studio'}), null);
});
test('take and write survive a storage that throws', () => {
  const bad = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('full'); }, removeItem() { throw new Error('denied'); } };
  assert.equal(H.take(bad, {now: NOW, scope: 'p12', photoId: 9, want: 'studio'}), null);
  assert.equal(H.write(bad, {from: 'studio'}, NOW), false);
  assert.equal(H.take(null, {now: NOW, scope: 'p12', photoId: 9, want: 'studio'}), null);
  assert.equal(H.write(null, {from: 'studio'}, NOW), false);
});
test('pack then accept round-trips the payload', () => {
  const got = H.accept(H.pack({from: 'studio', scope: 'p12', photoId: 9, title: 'Spring War', fill: {c1: '#5e2d79'}}, NOW), {now: NOW + 5, scope: 'p12', photoId: 9, want: 'studio'});
  assert.equal(got.title, 'Spring War');  assert.equal(got.fill.c1, '#5e2d79');
});
test('pack stamps v and at over whatever the caller passed', () => {
  const o = JSON.parse(H.pack({v: 7, at: 1, from: 'print'}, NOW));
  assert.equal(o.v, 1);
  assert.equal(o.at, NOW);
  assert.equal(o.from, 'print');
});
test('the constants', () => {
  assert.equal(H.KEY, 'imp.handoff.v1');
  assert.equal(H.MAX_AGE_MS, 600000);
});

test('a design without a photo is handed over as photo 0', () => {
  const o = {v: 1, from: 'print', at: NOW, scope: 'p12', photoId: 0};
  assert.notEqual(H.accept(JSON.stringify(o), {now: NOW, scope: 'p12', photoId: 0, want: 'print'}), null);
});
