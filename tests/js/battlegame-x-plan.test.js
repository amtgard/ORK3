'use strict';
const test = require('node:test');
const assert = require('node:assert');
const P = require('../../orkui/template/default/script/battlegame-x-plan.js');

test('moveItem swaps neighbours and ignores the ends', () => {
    const a = [{ game_id: 1 }, { game_id: 2 }, { game_id: 3 }];
    assert.deepStrictEqual(P.moveItem(a, 0, 1).map((x) => x.game_id), [2, 1, 3]);
    assert.deepStrictEqual(P.moveItem(a, 2, -1).map((x) => x.game_id), [1, 3, 2]);
    assert.strictEqual(P.moveItem(a, 0, -1), a);
    assert.strictEqual(P.moveItem(a, 2, 1), a);
    assert.deepStrictEqual(a.map((x) => x.game_id), [1, 2, 3], 'the input is not changed');
});

test('itemsPayload drops hidden rows, keeps minutes only when set', () => {
    const out = P.itemsPayload([
        { game_id: 4, minutes: 25, note: 'a' }, { game_id: null, hidden: true, minutes: 10 },
        { game_id: 5, minutes: null }, { game_id: 6, minutes: '' , note: undefined },
    ]);
    assert.deepStrictEqual(out, [{ game_id: 4, note: 'a', minutes: 25 }, { game_id: 5, note: '' }, { game_id: 6, note: '' }]);
});

test('addGame refuses a duplicate and a 21st game', () => {
    assert.strictEqual(P.addGame([{ game_id: 1 }], 1).added, false);
    const full = Array.from({ length: P.MAX_ITEMS }, (_, i) => ({ game_id: i + 1 }));
    assert.strictEqual(P.addGame(full, 99).added, false);
    const r = P.addGame([{ game_id: 1 }], 2);
    assert.strictEqual(r.added, true);
    assert.deepStrictEqual(r.items.map((x) => x.game_id), [1, 2]);
});

test('hours reads naturally', () => {
    assert.strictEqual(P.hours(0), '0 min');
    assert.strictEqual(P.hours(45), '45 min');
    assert.strictEqual(P.hours(120), '2 h');
    assert.strictEqual(P.hours(135), '2 h 15 min');
});
