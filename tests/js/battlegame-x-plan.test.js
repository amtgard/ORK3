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

test('defaultPark is the home park only when it is in the list', () => {
    assert.strictEqual(P.defaultPark([{ id: 3 }, { id: 9 }], 9), 9);
    assert.strictEqual(P.defaultPark([{ id: 3 }], 9), 0);
    assert.strictEqual(P.defaultPark([], 0), 0);
});

test('detailsChanged looks at the name, day, park and sharing', () => {
    const plan = { title: 'Sat', plan_date: null, park_id: 3, shared_with_park: false };
    const same = { title: 'Sat', plan_date: '', park_id: '3', shared_with_park: false };
    assert.strictEqual(P.detailsChanged(plan, same), false, "'' equals null for the date");
    for (const change of [{ title: 'Sun' }, { plan_date: '2027-03-06' }, { park_id: '0' }, { shared_with_park: true }]) {
        assert.strictEqual(P.detailsChanged(plan, Object.assign({}, same, change)), true, JSON.stringify(change));
    }
});

test('saveSteps saves the details first, then the games, and only what changed', () => {
    assert.deepStrictEqual(P.saveSteps({ details: true, items: true }), ['plan_update', 'plan_items_save']);
    assert.deepStrictEqual(P.saveSteps({ details: false, items: true }), ['plan_items_save']);
    assert.deepStrictEqual(P.saveSteps({ details: true, items: false }), ['plan_update']);
    assert.deepStrictEqual(P.saveSteps({ details: false, items: false }), []);
});

test('saveSteps sends the games first when the plan is to be shared, so nothing is newly shared with the old list', () => {
    assert.deepStrictEqual(P.saveSteps({ details: true, items: true, shared: true }), ['plan_items_save', 'plan_update']);
    assert.deepStrictEqual(P.saveSteps({ details: true, items: false, shared: true }), ['plan_update']);
    assert.deepStrictEqual(P.saveSteps({ details: true, items: true, shared: false }), ['plan_update', 'plan_items_save']);
});

/** runSave with a log of locks, sends and the finish; answers[step] is the server's reply (an Error rejects). */
async function ran(steps, answers) {
    const log = [];
    let result = null;
    await P.runSave(steps,
        (s) => { log.push(s); const a = answers[s]; return a instanceof Error ? Promise.reject(a) : Promise.resolve(a || { status: 0 }); },
        (r) => { result = r; log.push('finish'); return new Promise((ok) => setImmediate(() => { log.push('finished'); ok(); })); },
        (on) => log.push(on ? 'lock' : 'unlock'));
    return { log, result };
}

test('runSave stays locked from before the first call until the page is redrawn', async () => {
    const r = await ran(['plan_update', 'plan_items_save'], {});
    assert.deepStrictEqual(r.log, ['lock', 'plan_update', 'plan_items_save', 'finish', 'finished', 'unlock']);
    assert.deepStrictEqual(r.result, { done: ['plan_update', 'plan_items_save'], failed: null });
});

test('runSave stops at the first failure, reports what was kept and unlocks, network errors too', async () => {
    const first = await ran(['plan_items_save', 'plan_update'], { plan_items_save: { status: 1, error: 'No.' } });
    assert.deepStrictEqual(first.log, ['lock', 'plan_items_save', 'finish', 'finished', 'unlock']);
    assert.deepStrictEqual(first.result.done, []);
    const second = await ran(['plan_update', 'plan_items_save'], { plan_items_save: new Error('offline') });
    assert.deepStrictEqual(second.log, ['lock', 'plan_update', 'plan_items_save', 'finish', 'finished', 'unlock']);
    assert.deepStrictEqual(second.result.done, ['plan_update']);
    assert.strictEqual(second.result.failed.error, 'Could not reach the server.');
});

test('saveMessage says what was saved and what was not', () => {
    const no = { status: 1, error: 'No.' };
    assert.strictEqual(P.saveMessage({ done: ['plan_update'], failed: null }, false), 'Saved.');
    assert.strictEqual(P.saveMessage({ done: [], failed: no }, false), 'No.');
    assert.strictEqual(P.saveMessage({ done: ['plan_update'], failed: no }, false), 'The name and day were saved, the list of games was not: No.');
    assert.strictEqual(P.saveMessage({ done: ['plan_update'], failed: no }, true), 'The name, day and sharing were saved, the list of games was not: No.');
    assert.strictEqual(P.saveMessage({ done: ['plan_items_save'], failed: no }, false), 'The list of games was saved, the name, day and sharing were not: No.');
});
