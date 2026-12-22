const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Core = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');

const cat = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegame-maps', 'catalog-map.json'), 'utf8'));

test('the short palette of each editor', () => {
  assert.deepEqual(Core.PALETTE_BASIC.field, ['role:playable', 'role:nogo', 'type:features:tree', 'type:terrain:water', 'type:features:structure', 'type:features:path']);
  assert.deepEqual(Core.PALETTE_BASIC.layout, ['type:markers:team_start', 'type:markers:respawn', 'type:structures:wall', 'type:structures:cone', 'type:zones:out_of_bounds']);
});

test('every short palette entry names a type in the catalogue', () => {
  [['field', cat.field_types], ['layout', cat.layout_types]].forEach(([mode, types]) => {
    Core.PALETTE_BASIC[mode].filter((k) => k.indexOf('type:') === 0).forEach((k) => {
      const [, layer, type] = k.split(':');
      assert.ok(types[layer] && types[layer][type], mode + ' ' + k);
    });
  });
});
