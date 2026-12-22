'use strict';
const test = require('node:test');
const assert = require('node:assert');
const Kit = require('../../orkui/template/default/script/battlegame-x-kit.js');
const Narrate = require('../../orkui/template/default/script/battlegame-x-narrate.js');

for (const [name, mod] of [['kit', Kit], ['narrate', Narrate]]) {
    test(name + ' save answers are read as ok, stale, csrf or error', () => {
        assert.strictEqual(mod.outcome({ status: 0 }), 'ok');
        assert.strictEqual(mod.outcome({ status: 1, stale: true, error: 'changed' }), 'stale');
        assert.strictEqual(mod.outcome({ status: 1, csrf: true }), 'csrf');
        assert.strictEqual(mod.outcome({ status: 1, error: 'no' }), 'error');
        assert.strictEqual(mod.outcome(null), 'error');
    });
}
