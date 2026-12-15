'use strict';
const test = require('node:test');
const assert = require('node:assert');
const E = require('../../orkui/template/default/script/battlegame-x-export.js');

test('outside is true only for a node the menu does not contain', () => {
    const inner = {};
    const menu = { contains: (n) => n === inner };
    assert.strictEqual(E.outside(menu, inner), false);
    assert.strictEqual(E.outside(menu, {}), true);
    assert.strictEqual(E.outside(null, {}), false);
    assert.strictEqual(E.outside(menu, null), false);
});

test('start with no menu on the page does nothing', () => {
    const doc = { getElementById: () => null, addEventListener() { throw new Error('no listeners without a menu'); } };
    E.start({ document: doc });
});
