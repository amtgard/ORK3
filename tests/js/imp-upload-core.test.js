const test = require('node:test');
const assert = require('node:assert/strict');
const U = require('../../orkui/template/revised-frontend/script/imp/imp-upload-core.js');

test('one photo keeps the title typed; a batch is numbered; a photo\'s own title wins', () => {
  assert.deepEqual(U.titles([''], 'Feast', '', 1), ['Feast']);
  assert.deepEqual(U.titles(['', 'The queen', ''], 'Feast', '', 1), ['Feast 1', 'The queen', 'Feast 3']);
});

test('an album names its photos and goes on from the last number', () => {
  assert.deepEqual(U.titles(['', ''], '', 'Rift War', 7), ['Rift War 7', 'Rift War 8']);
  assert.deepEqual(U.titles(['', ''], 'Rift War', 'Rift War', 7), ['Rift War 7', 'Rift War 8']);
  assert.deepEqual(U.titles(['', 'x'], '', '', 1), ['', 'x']);
});

test('numbering never cuts the number', () => {
  const t = U.numbered('a'.repeat(200), 12);
  assert.equal(t.length, U.TITLE_MAX);
  assert.ok(t.endsWith(' 12'));
});

test('the queue keeps to its limit, survives a failure and stops when told', async () => {
  let live = 0, most = 0; const seen = [];
  await U.runQueue([1, 2, 3, 4, 5], 2, async (n) => {
    live++; most = Math.max(most, live);
    await new Promise((r) => setTimeout(r, 2));
    live--; seen.push(n);
    if (n === 2) throw new Error('no');
  });
  assert.equal(most, 2);
  assert.deepEqual(seen.sort(), [1, 2, 3, 4, 5]);
  const some = [];
  await U.runQueue([1, 2, 3], 1, async (n) => { some.push(n); }, () => some.length >= 2);
  assert.deepEqual(some, [1, 2]);
});
