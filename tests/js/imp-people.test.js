'use strict';
const test = require('node:test');
const assert = require('node:assert');
const People = require('../../orkui/template/revised-frontend/script/imp/imp-people.js');

test('merge keeps order, drops repeats and rows without an account', () => {
    const out = People.merge([{ Id: 3, Name: 'Ann' }, { Id: 0, Name: 'x' }], [{ Id: '3', Name: 'Again' }, { Id: 5 }, null], 0);
    assert.deepStrictEqual(out, [{ Id: 3, Name: 'Ann' }, { Id: 5, Name: 'Player 5' }]);
});

test('merge stops at max', () => {
    const many = Array.from({ length: 40 }, (_, i) => ({ Id: i + 1, Name: 'P' + i }));
    assert.strictEqual(People.merge(many, [], People.MAX_PER_PHOTO).length, 30);
});
