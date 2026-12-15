'use strict';
const test = require('node:test');
const assert = require('node:assert');
const K = require('../../orkui/template/default/script/battlegame-x-kit.js');

test('kindsOf lists each kind once in order', () => {
    assert.deepStrictEqual(K.kindsOf([{ kind: 'flag' }, { kind: 'bell' }, { kind: 'flag' }, null, {}]), ['flag', 'bell']);
    assert.deepStrictEqual(K.kindsOf(undefined), []);
});

test('preTick leaves a panel that already has props alone and ticks an empty one', () => {
    assert.strictEqual(K.preTick(['bell'], [{ kind: 'flag' }]), null);
    assert.deepStrictEqual(K.preTick([], [{ kind: 'flag' }, { kind: 'ball' }]), ['flag', 'ball']);
    assert.strictEqual(K.preTick([], []), null, 'an empty kit ticks nothing');
    assert.deepStrictEqual(K.preTick(undefined, [{ kind: 'flag' }]), ['flag']);
});

test('rowsPayload drops blank rows and keeps quantity digits', () => {
    const out = K.rowsPayload([
        { kind: 'flag', label: ' Red flag ', quantity: '4x', note: ' shed ' }, { kind: 'ball', label: '  ', quantity: 3 },
        { kind: 'bell', label: 'Bell', quantity: null }, { kind: 'cone', label: 'Cones', quantity: 12 },
    ]);
    assert.deepStrictEqual(out, [
        { kind: 'flag', label: 'Red flag', quantity: '4', note: 'shed' }, { kind: 'bell', label: 'Bell', quantity: '', note: '' }, { kind: 'cone', label: 'Cones', quantity: '12', note: '' },
    ]);
});

test('quantityLabel says some for no quantity', () => {
    assert.strictEqual(K.quantityLabel(null), 'some');
    assert.strictEqual(K.quantityLabel(7), '7');
});
