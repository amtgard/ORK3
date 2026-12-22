'use strict';
const test = require('node:test');
const assert = require('node:assert');
const C = require('../../orkui/template/default/script/battlegame-x-collections.js');

test('moveItem swaps neighbours, ignores the ends and does not mutate', () => {
    const a = [{ id: 1 }, { id: 2 }, { id: 3 }];
    assert.deepStrictEqual(C.moveItem(a, 0, 1).map((x) => x.id), [2, 1, 3]);
    assert.strictEqual(C.moveItem(a, 0, -1), a);
    assert.deepStrictEqual(a.map((x) => x.id), [1, 2, 3]);
});

test('itemsPayload sends ids and notes only', () => {
    assert.deepStrictEqual(C.itemsPayload([{ id: 4, title: 'x', note: 'n' }, { id: 5 }]), [{ game_id: 4, note: 'n' }, { game_id: 5, note: '' }]);
});

test('addGame refuses a duplicate and a 101st', () => {
    const one = C.addGame([], { id: 1, title: 'A' });
    assert.ok(one.added);
    assert.strictEqual(C.addGame(one.items, { id: 1, title: 'A' }).added, false);
    const full = Array.from({ length: 100 }, (_, i) => ({ id: i + 1 }));
    assert.strictEqual(C.addGame(full, { id: 999, title: 'Z' }).added, false);
});

test('shareUrl encodes the slug and countLabel pluralises', () => {
    assert.strictEqual(C.shareUrl('/ork/', 'https://x.test', 'abc123'), 'https://x.test/ork/BattleGameX/c/abc123');
    assert.strictEqual(C.countLabel(1), '1 game');
    assert.strictEqual(C.countLabel(0), '0 games');
});
