const test = require('node:test');
const assert = require('node:assert/strict');
const F = require('../../orkui/template/revised-frontend/script/imp/imp-fonts.js');

test('registry: unknown key falls back to Open Sans', () => { assert.equal(F.byKey('nope').key, 'open-sans'); });
test('registry: brandable is exactly the locally hosted faces', () => {
  for (const f of F.FONTS) assert.equal(f.brandable, !f.google, f.key);
  assert.equal(F.FONTS.filter(f => f.brandable).length, 35);
  assert.deepEqual(F.FONTS.filter(f => f.source === 'ork').map(f => f.key), ['black-chancery']);
  for (const f of F.FONTS) if (f.key !== 'black-chancery') assert.equal(f.source, 'google', f.key);
});
test('creditWeight: Open Sans credits are 600', () => { assert.equal(F.creditWeight(F.byKey('open-sans')), '600'); });
test('creditWeight: other faces keep their own weight', () => { assert.equal(F.creditWeight(F.byKey('cinzel')), '400'); });
test('STATE is the live map load() writes and state() reads', () => {
  F.STATE['open-sans'] = 'ready'; assert.equal(F.state('open-sans'), 'ready');
  delete F.STATE['open-sans']; assert.notEqual(F.state('open-sans'), 'ready');
});
test('every face names a group in GROUPS', () => { const g = F.GROUPS.map(x => x.key); for (const f of F.FONTS) assert.ok(g.includes(f.group), f.key); });
test('css: weight, px, family and the fallback stack', () => {
  const f = F.byKey('cinzel');
  assert.equal(F.css(f, 40), '400 40px "Imp Cinzel", "Open Sans", Helvetica, Arial, sans-serif');
  assert.equal(F.css(f, 12, '600'), '600 12px "Imp Cinzel", "Open Sans", Helvetica, Arial, sans-serif');
});
test('load: never rejects without a DOM, and marks the key ready', async () => {
  F.configure({ fontsUrl: '/fonts/' });
  await F.load('cinzel');
  assert.equal(F.state('cinzel'), 'ready');
});
