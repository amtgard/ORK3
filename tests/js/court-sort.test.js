const test = require('node:test');
const assert = require('node:assert');
const { sortLines, fullOrder, notesAfterBlocks } = require('../../orkui/template/default/script/court-sort.js');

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

const L = (id, who, AwardGroup, Rank, extra) => line(id, Object.assign({ MundaneId: who, Persona: who, AwardGroup, Rank }, extra));

test('grouped by precedence: ladder-only people, then masters, then knights, each in one block', () => {
    const lines = [
        L(1, 'John', 'Knighthoods', 0), L(2, 'Tom', 'Masterhoods', 0), L(3, 'Tom', 'Ladder Awards', 3),
        L(4, 'John', 'Ladder Awards', 1), L(5, 'Ann', 'Ladder Awards', 4), L(6, 'Tom', 'Ladder Awards', 1),
        L(7, 'Tom', 'Ladder Awards', 2)
    ];
    assert.deepStrictEqual(ids(lines, [by('precedence')], true), [5, 6, 7, 3, 2, 4, 1]);
    // Precedence as a second level places people the same way inside the first.
    assert.deepStrictEqual(ids(lines, [by('park'), by('precedence')], true), [5, 6, 7, 3, 2, 4, 1]);
});

test('grouped people who tie on their highest honor fall to the next level', () => {
    const lines = [
        L(1, 'Zed', 'Ladder Awards', 1), L(2, 'Zed', 'Ladder Awards', 5),
        L(3, 'Abe', 'Ladder Awards', 3), L(4, 'Abe', 'Ladder Awards', 5)
    ];
    assert.deepStrictEqual(ids(lines, [by('precedence'), by('persona')], true), [3, 4, 1, 2]);
});

test('any mix of levels keeps each person together and sorted inside', () => {
    let seed = 7;
    const pick = list => list[(seed = (seed * 48271) % 2147483647) % list.length];
    const groups = ['Ladder Awards', 'Paragons', 'Masterhoods', 'Noble Titles', 'Knighthoods'];
    const titles = ['Monarch', 'Regent', 'Champion', null];
    const fields = ['persona', 'park', 'precedence', 'grantor'];
    for (let run = 0; run < 500; run++) {
        const parks = ['Ash', 'Yew', 'Oak', 'Elm', 'Fir'];
        const lines = Array.from({ length: 12 }, (_, i) => {
            const who = pick([0, 1, 2, 3, 4]);
            const title = pick(titles);
            return line(i, {
                MundaneId: who, Persona: 'P' + who, ParkName: parks[who], AwardGroup: pick(groups),
                Rank: pick([1, 2, 3]), giver: title ? { title, scope: 'kingdom', persona: title } : null
            });
        });
        const levels = [pick(fields), pick(fields), pick(fields)]
            .filter((f, i, all) => all.indexOf(f) === i).map(f => by(f, pick(['asc', 'desc'])));
        const out = sortLines(lines, levels, true, ctx);
        const flat = sortLines(lines, levels, false, ctx);
        assert.strictEqual(out.length, lines.length);
        const seen = out.map(l => l.MundaneId).filter((m, i, all) => m !== all[i - 1]);
        assert.strictEqual(seen.length, new Set(seen).size, 'a person was split');
        seen.forEach(m => assert.deepStrictEqual(
            out.filter(l => l.MundaneId === m), flat.filter(l => l.MundaneId === m)));
    }
});

test('a note inside a person\'s block follows it, others stay put', () => {
    const personOf = r => r[0] === 'n' ? null : r[0];
    const run = rows => notesAfterBlocks(rows.split(' '), personOf).join(' ');
    assert.strictEqual(run('n0 T1 n1 T2 n2 T3 J1 n3 J2 n4'), 'n0 T1 T2 T3 n1 n2 J1 J2 n3 n4');
    assert.strictEqual(run('T1 T2 n1 J1'), 'T1 T2 n1 J1');
    assert.strictEqual(run('n1 n2'), 'n1 n2');
});

test('clicked keys lead, the rest keep their default order', () => {
    assert.deepStrictEqual(fullOrder('precedence', ['Noble', 'Bogus', 'Noble']), ['Noble', 'Ladder', 'Paragon', 'Master', 'Knight']);
});
