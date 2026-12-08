const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const B = require('../../orkui/template/revised-frontend/script/imp/imp-brand-core.js');
const Core = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const root = path.join(__dirname, '..', '..');
const rows = JSON.parse(fs.readFileSync(path.join(root, 'tests', 'fixtures', 'imp-brand-colors.json'), 'utf8'));
const php = fs.readFileSync(path.join(root, 'system', 'lib', 'ork3', 'class.ImpBrand.php'), 'utf8');

function phpList(name) {
  const m = new RegExp('const\\s+' + name + '\\s*=\\s*\\[([^\\]]*)\\]').exec(php);
  assert.ok(m, 'ImpBrand::' + name + ' not found');
  return Array.from(m[1].matchAll(/'([^']+)'/g), x => x[1]);
}
function phpFontKeys() { return phpList('FONT_KEYS'); }
function pick(r) { return { text: r.text, contrast: r.contrast, metal: r.metal, hard: r.hard }; }

test('brandable font keys equal ImpBrand::FONT_KEYS', () => {
  assert.equal(phpFontKeys().length, 34);
  assert.deepEqual(B.FONTS.filter(f => f.brandable).map(f => f.key).sort(), phpFontKeys().sort());
});
test('every SETUP_FONTS key is brandable', () => {
  for (const k of B.SETUP_FONTS) assert.equal(B.fontByKey(k).key, k, k), assert.equal(B.fontByKey(k).brandable, true, k);
});
test('PLATFORMS are ImpBrand::PLATFORMS plus website', () => {
  assert.deepEqual(B.PLATFORMS.map(p => p.key), phpList('PLATFORMS').concat(['website']));
});
test('colorFacts matches the fixture PHPUnit reads', () => {
  assert.ok(rows.length >= 12);
  for (const r of rows) assert.deepEqual(pick(B.colorFacts(r.hex)), pick(r), r.hex);
});
test('colorFacts: rgb, upper-case input, and a malformed hex reads as the floor navy', () => {
  assert.deepEqual(B.colorFacts('#5E2D79').rgb, [94, 45, 121]);
  assert.deepEqual(B.colorFacts('nonsense'), B.colorFacts('#14285a'));
});
test('isMetal, contrastRatio and deltaE equal ImpCore over the fixture colors', () => {
  const hexes = rows.map(r => r.hex).concat(Core.TINCTURES.map(t => t.hex));
  for (const a of hexes) {
    assert.equal(B.isMetal(a), Core.isMetal(a), a);
    for (const b of hexes) {
      assert.equal(B.contrastRatio(a, b), Core.contrastRatio(a, b), a + ' ' + b);
      assert.equal(B.deltaE(a, b), Core.deltaE(a, b), a + ' ' + b);
    }
  }
});
test('the fixture metal column agrees with ImpCore.isMetal', () => {
  for (const r of rows) assert.equal(Core.isMetal(r.hex), r.metal, r.hex);
});
