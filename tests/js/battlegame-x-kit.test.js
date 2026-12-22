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

test('kitNote says what the kit did and links to it', () => {
    assert.deepStrictEqual(K.kitNote({ items: [{ kind: 'flag' }], canEdit: false }, true), { text: "Props we have are ticked from your park's kit. ", link: 'See the kit' });
    assert.deepStrictEqual(K.kitNote({ items: [{ kind: 'flag' }], canEdit: false }, false), { text: 'Your park keeps a kit. ', link: 'See the kit' });
});

test('kitNote asks only an officer to fill an empty kit', () => {
    assert.deepStrictEqual(K.kitNote({ items: [], canEdit: true }, false), { text: '', link: 'Tell us what props your park has' });
    assert.strictEqual(K.kitNote({ items: [], canEdit: false }, false), null);
});

// panel() driven through its slot: the request is held open so the test decides when the server answers.
function panelRig() {
    let slot, answer;
    const node = () => ({ children: [], appendChild(c) { this.children.push(c); }, textContent: '' });
    const win = {
        BglSlots: { register: (name, fn) => { slot = fn; } },
        document: { getElementById: () => null, createElement: node },
        FormData: class { append() {} },
        fetch: () => new Promise((res) => { answer = (body) => res({ json: () => body }); }),
    };
    K.start(win);
    const ctx = { park_id: 7, state: { props: [] }, data: { csrf: 'x' } };
    const draw = () => { const host = Object.assign(node(), { isConnected: true, closest: () => null }); slot(ctx, host); return host; };
    return { draw, answer: async (body) => { answer(body); await new Promise((r) => setImmediate(r)); } };
}
const linkOf = (host) => host.children.map((p) => p.children[0].textContent);

test('panel passes canEdit on, so only an officer is asked to fill an empty kit', async () => {
    for (const canEdit of [true, false]) {
        const rig = panelRig();
        const host = rig.draw();
        await rig.answer({ status: 0, items: [], can_edit: canEdit });
        assert.deepStrictEqual(linkOf(host), canEdit ? ['Tell us what props your park has'] : []);
        assert.deepStrictEqual(linkOf(rig.draw()), canEdit ? ['Tell us what props your park has'] : [], 'a later draw says the same');
    }
});

test('panel redrawn while the kit is loading puts the note on the newest draw', async () => {
    const rig = panelRig();
    const first = rig.draw();
    first.isConnected = false;
    const second = rig.draw();
    await rig.answer({ status: 0, items: [], can_edit: true });
    assert.deepStrictEqual(linkOf(second), ['Tell us what props your park has']);
    assert.deepStrictEqual(linkOf(first), []);
});
