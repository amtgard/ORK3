'use strict';
const test = require('node:test');
const assert = require('node:assert');
const H = require('../../orkui/template/default/script/battlegame-x-hints.js');

function reader(ids, radios, rows) {
    return { byId: (id) => ids[id], radio: (n) => radios[n], rows: (l, f) => (rows[l] && rows[l][f]) || [] };
}

test('collect reads core controls, a radio group and list rows', () => {
    const doc = H.collect(reader(
        { 'bgl-f-respawn_trigger': 'count', 'bgl-f-respawn_seconds': '60', 'bgl-f-lives_mode': '', 'bgl-f-rules_md': 'Be nice' },
        { 'bgl-f-running_heavy-r': '1' },
        { objectives: { type: ['capture_flag', ''] }, zones: { effect: ['100 count'] } }
    ));
    assert.strictEqual(doc.core.respawn_trigger, 'count');
    assert.strictEqual(doc.core.respawn_seconds, '60');
    assert.strictEqual(doc.core.lives_mode, null, 'blank is null');
    assert.strictEqual(doc.core.running_heavy, '1');
    assert.strictEqual(doc.core.players_max, null, 'a control that is not there is null');
    assert.deepStrictEqual(doc.objectives, [{ type: 'capture_flag' }, { type: null }]);
    assert.deepStrictEqual(doc.zones, [{ effect: '100 count' }]);
    assert.deepStrictEqual(doc.restrictions, []);
});

test('collect names only the fields the hints need', () => {
    const doc = H.collect(reader({}, {}, {}));
    assert.deepStrictEqual(Object.keys(doc).sort(), ['core', 'objectives', 'restrictions', 'roles', 'zones']);
    assert.ok(!('title' in doc.core));
});

test('domReader sees checkboxes as 1 and 0 and finds sparse rows', () => {
    const els = { a: { type: 'checkbox', checked: true }, b: { type: 'text', value: 'x' }, 'bgl-zones0-effect': { value: 'e0' }, 'bgl-zones2-effect': { value: 'e2' } };
    const r = H.domReader({ getElementById: (id) => els[id] || null, getElementsByName: () => [] });
    assert.strictEqual(r.byId('a'), 1);
    assert.strictEqual(r.byId('b'), 'x');
    assert.strictEqual(r.byId('nope'), undefined);
    assert.strictEqual(r.radio('x'), undefined);
    assert.deepStrictEqual(r.rows('zones', 'effect'), ['e0', undefined, 'e2']);
});

test('collect sends the count basis, the team counts and the role rows deriveTotals needs', () => {
    const doc = H.collect(reader(
        { 'bgl-f-count_basis': 'per_team', 'bgl-f-players_max': '10', 'bgl-f-team_count_min': '2', 'bgl-f-team_count_max': '2', 'bgl-f-duration_max': '30' },
        {},
        { roles: { count_mode: ['per_team', 'total'], count_value: ['5', ''], filled_by: ['player', 'reeve'] } }
    ));
    assert.strictEqual(doc.core.count_basis, 'per_team');
    assert.strictEqual(doc.core.team_count_min, '2');
    assert.strictEqual(doc.core.team_count_max, '2');
    assert.strictEqual(doc.core.duration_max, '30');
    assert.deepStrictEqual(doc.roles, [
        { count_mode: 'per_team', count_value: '5', filled_by: 'player' },
        { count_mode: 'total', count_value: null, filled_by: 'reeve' },
    ]);
});
