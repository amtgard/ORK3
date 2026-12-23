const test = require('node:test');
const assert = require('node:assert');
const { sortLines, fullOrder } = require('../../orkui/template/default/script/court-sort.js');

const ctx = { groupOf: l => l.AwardGroup, grantorOf: l => l.giver || null };
const line = (id, extra) => Object.assign(
    { id, MundaneId: id, Persona: 'P' + id, ParkName: '', AwardGroup: 'Ladder Awards', Rank: 0, TitleClass: 0 }, extra);
const ids = (lines, levels, group) => sortLines(lines, levels, group, ctx).map(l => l.id);
const by = (field, dir, order) => ({ field, dir: dir || 'asc', order: order || [] });

test('persona both ways', () => {
    const lines = [line(1, { Persona: 'bel' }), line(2, { Persona: 'Ash' })];
    assert.deepStrictEqual(ids(lines, [by('persona')]), [2, 1]);
    assert.deepStrictEqual(ids(lines, [by('persona', 'desc')]), [1, 2]);
});

test('a second level settles ties, and a blank park stays last both ways', () => {
    const lines = [
        line(1, { ParkName: '', Persona: 'A' }),
        line(2, { ParkName: 'Yew', Persona: 'C' }),
        line(3, { ParkName: 'Yew', Persona: 'B' }),
        line(4, { ParkName: 'Ash', Persona: 'D' })
    ];
    assert.deepStrictEqual(ids(lines, [by('park'), by('persona')]), [4, 3, 2, 1]);
    assert.deepStrictEqual(ids(lines, [by('park', 'desc'), by('persona')]), [3, 2, 4, 1]);
});

test('precedence follows the clicked order, and dir turns only ladder rank', () => {
    const lines = [
        line(1, { AwardGroup: 'Knighthoods' }),
        line(2, { Rank: 5 }),
        line(3, { Rank: 2 }),
        line(4, { AwardGroup: 'Noble Titles' }),
        line(5, { AwardGroup: 'Masterhoods' }),
        line(6, { AwardGroup: 'Paragons' })
    ];
    assert.deepStrictEqual(ids(lines, [by('precedence')]), [3, 2, 6, 5, 4, 1]);
    assert.deepStrictEqual(ids(lines, [by('precedence', 'asc', ['Knight', 'Noble'])]), [1, 4, 3, 2, 6, 5]);
    assert.deepStrictEqual(ids(lines, [by('precedence', 'desc')]), [2, 3, 6, 5, 4, 1]);
});

test('grantor follows the clicked order, no office last both ways', () => {
    const g = (title, scope) => ({ title, scope: scope || 'kingdom', persona: title });
    const lines = [
        line(1, {}),
        line(2, { giver: g('Champion') }),
        line(3, { giver: g('Monarch', 'park') }),
        line(4, { giver: g('Monarch') })
    ];
    assert.deepStrictEqual(ids(lines, [by('grantor')]), [4, 3, 2, 1]);
    assert.deepStrictEqual(ids(lines, [by('grantor', 'asc', ['Champion'])]), [2, 4, 3, 1]);
    assert.deepStrictEqual(ids(lines, [by('grantor', 'desc')]), [2, 3, 4, 1]);
});

test('group by recipient keeps a person together, placed by highest honor', () => {
    const lines = [
        line(1, { MundaneId: 7, AwardGroup: 'Knighthoods' }),
        line(2, { MundaneId: 8, AwardGroup: 'Masterhoods' }),
        line(3, { MundaneId: 7, Rank: 1 })
    ];
    assert.deepStrictEqual(ids(lines, [by('precedence')], false), [3, 2, 1]);
    assert.deepStrictEqual(ids(lines, [by('precedence')], true), [2, 3, 1]);
    assert.deepStrictEqual(ids(lines, [by('precedence', 'desc')], true), [2, 3, 1]);
    assert.deepStrictEqual(ids(lines, [], true), [1, 3, 2]);
});

test('clicked keys lead, the rest keep their default order', () => {
    assert.deepStrictEqual(fullOrder('precedence', ['Noble', 'Bogus', 'Noble']), ['Noble', 'Ladder', 'Paragon', 'Master', 'Knight']);
});
