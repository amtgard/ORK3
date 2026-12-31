'use strict';
// The editor's pure logic: field building, alias parsing, messages and the save queue.
const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../orkui/template/revised-frontend/script/event-site-map/esm-core.js');
const L = require('../../orkui/template/revised-frontend/script/event-site-map/esm-edit.js');

const tick = () => new Promise((r) => setImmediate(r));
const poi = (id, extra) => Object.assign({ id, label: 'P' + id, aliases: [], icon: 'shape-pin', color: '', x: 10, y: 10, version: 'v' + id }, extra);

// A queue whose server replies are scripted: each post() takes the next deferred reply.
function rig(seen) {
    const sent = [], waiting = [], ev = [];
    const q = L.createQueue({
        core,
        post: (action, fields) => new Promise((resolve, reject) => { sent.push({ action, fields }); waiting.push({ resolve, reject }); }),
        seen: seen || (() => ''),
        on: {
            state: (s) => ev.push('state:' + s),
            mapped: (k, id) => ev.push('mapped:' + k + '>' + id),
            applied: (id, p, i) => ev.push('applied:' + id + (i.stale ? ':stale' : '') + (i.added ? ':added' : '')),
            conflict: (id, p, i) => ev.push('conflict:' + id + (i.stale ? ':stale' : '')),
            gone: (id) => ev.push('gone:' + id),
            deleted: (id, n) => ev.push('deleted:' + id + ':' + n),
            rejected: (kind, id, err) => ev.push('rejected:' + kind + ':' + id + ':' + err),
            relabeled: (n, l) => ev.push('relabeled:' + n + ':' + l),
            stopped: () => ev.push('stopped')
        }
    });
    return { q, sent, ev, reply: (i, r) => waiting[i].resolve(r), fail: (i, e) => waiting[i].reject(e) };
}

test('buildFields sends aliases as a JSON array string, "[]" to clear', () => {
    assert.deepEqual(L.buildFields({ aliases: [] }), { Aliases: '[]' });
    assert.deepEqual(L.buildFields({ aliases: ['a', 'b'] }), { Aliases: '["a","b"]' });
    assert.deepEqual(L.buildFields({ label: 'X', icon: 'i', color: '', x: 1.5, y: 2 }), { Label: 'X', Icon: 'i', Color: '', X: '1.5', Y: '2' });
    assert.deepEqual(L.buildFields({}), {});
});

test('parseAliases trims, dedupes, drops empties and honours the limits', () => {
    assert.deepEqual(L.parseAliases(' Fighting Field ,, fighting  field, Tavern ', {}), ['Fighting Field', 'Tavern']);
    assert.deepEqual(L.parseAliases('a,b,c,d,e,f,g', { aliases: 5, alias: 40 }), ['a', 'b', 'c', 'd', 'e']);
    assert.deepEqual(L.parseAliases('abcdefghij', { alias: 4 }), ['abcd']);
    assert.deepEqual(L.parseAliases('', {}), []);
});

test('messages match the brief', () => {
    assert.equal(L.deleteMessage('Main Field', 0, true), "Delete 'Main Field'?");
    assert.equal(L.deleteMessage('Main Field', 6, false), "Delete 'Main Field'?");
    assert.equal(L.deleteMessage('Main Field', 6, true),
        "Delete 'Main Field'? 6 schedule items use this location. They keep the words 'Main Field' but will no longer link to the map.");
    assert.equal(L.renamedMessage(6, 'Main Fighting Field'), "Renamed. 6 schedule items now say 'Main Fighting Field'.");
    assert.equal(L.renamedMessage(1, 'X'), "Renamed. 1 schedule item now says 'X'.");
});

test('requests go one at a time, in order', async () => {
    const r = rig();
    r.q.enqueueUpdate(1, { x: 5 });
    r.q.enqueueUpdate(2, { x: 6 });
    assert.equal(r.sent.length, 1);
    assert.equal(r.sent[0].fields.Id, '1');
    r.reply(0, { status: 0, poi: poi(1, { x: 5 }) });
    await tick();
    assert.equal(r.sent.length, 2);
    assert.equal(r.sent[1].fields.Id, '2');
    r.reply(1, { status: 0, poi: poi(2, { x: 6 }) });
    await tick();
    assert.equal(r.q.state(), 'idle');
});

test('waiting changes to one marker merge into one request', async () => {
    const r = rig((id) => 'ver' + id);
    r.q.enqueueUpdate(1, { x: 1 });                  // in flight
    r.q.enqueueUpdate(2, { x: 2 });
    r.q.enqueueUpdate(2, { y: 3 });
    r.q.enqueueUpdate(2, { x: 9 });
    r.reply(0, { status: 0, poi: poi(1) });
    await tick();
    assert.equal(r.sent.length, 2);
    assert.deepEqual(r.sent[1].fields, { X: '9', Y: '3', Id: '2', Seen: 'ver2' });
});

test('stale replies are ignored: a slow reply to an older drag does not move the marker back', async () => {
    const r = rig();
    r.q.enqueueUpdate(1, { x: 10 });                 // seq 1, in flight
    r.q.enqueueUpdate(1, { x: 20 });                 // seq 2, waiting
    r.reply(0, { status: 0, poi: poi(1, { x: 10 }) });
    await tick();
    assert.ok(r.ev.includes('applied:1:stale'));
    r.reply(1, { status: 0, poi: poi(1, { x: 20 }) });
    await tick();
    assert.ok(r.ev.includes('applied:1'));
});

test('a server refusal reverts that marker and the queue carries on', async () => {
    const r = rig();
    r.q.enqueueUpdate(1, { label: 'Bad' });
    r.q.enqueueUpdate(1, { x: 4 });                  // depends on the refused change: dropped
    r.q.enqueueUpdate(2, { x: 7 });
    r.reply(0, { status: 1, error: 'That name is not allowed.' });
    await tick();
    assert.ok(r.ev.includes('rejected:update:1:That name is not allowed.'));
    assert.equal(r.sent.length, 2);
    assert.equal(r.sent[1].fields.Id, '2');
    r.reply(1, { status: 0, poi: poi(2) });
    await tick();
    assert.equal(r.q.state(), 'idle');
});

test('not allowed (3) is a refusal too', async () => {
    const r = rig();
    r.q.enqueueUpdate(1, { x: 1 });
    r.reply(0, { status: 3, error: 'No.' });
    await tick();
    assert.ok(r.ev.includes('rejected:update:1:No.'));
    assert.equal(r.q.state(), 'idle');
});

test('a network error stops the queue and Retry resends an add with the same ClientKey', async () => {
    const r = rig();
    r.q.enqueueAdd(-1, { label: 'Tavern', aliases: [], icon: 'shape-pin', color: '', x: 1, y: 2 });
    const key = r.sent[0].fields.ClientKey;
    assert.match(key, /^[A-Za-z0-9_-]{24}$/);
    r.q.enqueueUpdate(-1, { color: 'red' });         // typed while the add is in flight
    r.fail(0, { status: -1, error: 'network' });
    await tick();
    assert.equal(r.q.state(), 'failed');
    assert.equal(r.sent.length, 1);                  // stopped: nothing else is sent
    r.q.retry();
    assert.equal(r.sent.length, 2);
    assert.equal(r.sent[1].fields.ClientKey, key);   // no duplicate
    // The server answers a resend it already has with the stored marker, so the edit goes on its own, after it.
    assert.deepEqual(r.sent[1].fields, r.sent[0].fields);
    r.reply(1, { status: 0, poi: poi(77, { label: 'Tavern' }), relabeled: 0 });
    await tick();
    assert.ok(r.ev.includes('mapped:-1>77'));
    assert.ok(r.ev.includes('applied:77:stale:added'));       // the local edit is not overwritten meanwhile
    assert.deepEqual(r.sent[2].fields, { Color: 'red', Id: '77' });
    r.reply(2, { status: 0, poi: poi(77, { label: 'Tavern', color: 'red' }) });
    await tick();
    assert.equal(r.q.state(), 'idle');
});

test('status 5 (signed out) stops the queue and keeps the request', async () => {
    const r = rig();
    r.q.enqueueUpdate(3, { x: 1 });
    r.reply(0, { status: 5, error: 'Sign in' });
    await tick();
    assert.equal(r.q.state(), 'failed');
    assert.equal(r.q.lastReply().status, 5);
    r.q.retry();
    assert.equal(r.sent.length, 2);
    assert.equal(r.sent[1].fields.Id, '3');
});

test('a non-object reply stops the queue', async () => {
    const r = rig();
    r.q.enqueueUpdate(3, { x: 1 });
    r.reply(0, null);
    await tick();
    assert.equal(r.q.state(), 'failed');
});

test('changes to a marker still being added follow it to its real id', async () => {
    const r = rig((id) => (id === 50 ? 'v50' : ''));
    r.q.enqueueAdd(-2, { label: 'Gate', aliases: [], icon: 'shape-pin', color: '', x: 3, y: 4 });
    r.q.enqueueUpdate(-2, { x: 8 });
    r.reply(0, { status: 0, poi: poi(50, { label: 'Gate', x: 3 }) });
    await tick();
    assert.equal(r.sent.length, 2);
    assert.deepEqual(r.sent[1].fields, { X: '8', Id: '50', Seen: 'v50' });
    assert.ok(r.ev.some((e) => e.startsWith('applied:50') && e.endsWith(':stale:added')));   // the newer change is still waiting
    assert.equal(r.q.canon(-2), 50);
});

test('an add that has not been sent is dropped by a delete; nothing goes out', async () => {
    const r = rig();
    r.q.enqueueUpdate(1, { x: 1 });                  // occupies the wire
    r.q.enqueueAdd(-3, { label: 'Temp', x: 1, y: 1 });
    assert.equal(r.q.enqueueDelete(-3), 'dropped');
    r.reply(0, { status: 0, poi: poi(1) });
    await tick();
    assert.equal(r.sent.length, 1);
    assert.equal(r.q.state(), 'idle');
});

test('deleting a marker whose add lost its reply resends the add, then deletes it on the server', async () => {
    const r = rig();
    r.q.enqueueAdd(-3, { label: 'Parking', x: 1, y: 1 });
    r.fail(0, { status: -1, error: 'network' });
    await tick();
    assert.equal(r.q.enqueueDelete(-3), 'queued');
    r.q.retry();
    assert.equal(r.sent[1].fields.ClientKey, r.sent[0].fields.ClientKey);
    r.reply(1, { status: 0, poi: poi(80, { label: 'Parking' }) });
    await tick();
    assert.deepEqual(r.sent[2], { action: 'sitemap_poi_delete', fields: { Id: '80' } });
    r.reply(2, { status: 0, inUse: 0 });
    await tick();
    assert.equal(r.q.state(), 'idle');
});

test('edits made after an add lost its reply are merged with each other and sent after the resend', async () => {
    const r = rig();
    r.q.enqueueAdd(-3, { label: 'Parking', x: 1, y: 1 });
    r.fail(0, { status: -1, error: 'network' });
    await tick();
    r.q.enqueueUpdate(-3, { x: 9 });
    r.q.enqueueUpdate(-3, { label: 'Car park' });
    r.q.retry();
    r.fail(1, { status: -1, error: 'network' });              // lost again: the order must hold
    await tick();
    r.q.retry();
    assert.deepEqual(r.sent[2].fields, r.sent[0].fields);
    r.reply(2, { status: 0, poi: poi(80, { label: 'Parking' }) });
    await tick();
    assert.deepEqual(r.sent[3].fields, { Label: 'Car park', X: '9', Id: '80' });
    r.reply(3, { status: 0, poi: poi(80, { label: 'Car park' }) });
    await tick();
    assert.equal(r.sent.length, 4);
    assert.equal(r.q.state(), 'idle');
});

test('an edit to an add that has not been sent yet still goes in the add', async () => {
    const r = rig();
    r.q.enqueueUpdate(1, { x: 1 });                  // occupies the wire
    r.q.enqueueAdd(-3, { label: 'Parking', x: 1, y: 1 });
    r.q.enqueueUpdate(-3, { x: 9 });
    r.reply(0, { status: 0, poi: poi(1) });
    await tick();
    assert.equal(r.sent[1].fields.X, '9');
    assert.ok(r.sent[1].fields.ClientKey);
});

test('deleting it also drops an edit waiting behind the lost add', async () => {
    const r = rig();
    r.q.enqueueAdd(-3, { label: 'Parking', x: 1, y: 1 });
    r.q.enqueueUpdate(-3, { x: 9 });
    r.fail(0, { status: -1, error: 'network' });
    await tick();
    assert.equal(r.q.enqueueDelete(-3), 'queued');
    r.q.retry();
    r.reply(1, { status: 0, poi: poi(80, { label: 'Parking' }) });
    await tick();
    assert.deepEqual(r.sent[2], { action: 'sitemap_poi_delete', fields: { Id: '80' } });
});

test('parseAliases: "|" separates names (the server refuses it), and built-in words are names', () => {
    assert.deepEqual(L.parseAliases('Hall | Tavern, constructor|', {}), ['Hall', 'Tavern', 'constructor']);
});

test('delete is sent with the real id and reports inUse', async () => {
    const r = rig();
    assert.equal(r.q.enqueueDelete(9), 'queued');
    assert.deepEqual(r.sent[0], { action: 'sitemap_poi_delete', fields: { Id: '9' } });
    r.reply(0, { status: 0, inUse: 4 });
    await tick();
    assert.ok(r.ev.includes('deleted:9:4'));
});

test('conflict, gone and relabeled are passed through', async () => {
    const r = rig();
    r.q.enqueueUpdate(1, { label: 'A' });
    r.reply(0, { status: 0, conflict: true, poi: poi(1, { label: 'Theirs' }) });
    await tick();
    assert.ok(r.ev.includes('conflict:1'));
    r.q.enqueueUpdate(2, { label: 'B' });
    r.reply(1, { status: 0, gone: true });
    await tick();
    assert.ok(r.ev.includes('gone:2'));
    r.q.enqueueUpdate(3, { label: 'C' });
    r.reply(2, { status: 0, poi: poi(3, { label: 'C' }), relabeled: 6 });
    await tick();
    assert.ok(r.ev.includes('relabeled:6:C'));
});

test('state goes saving then idle, failed on a stop', async () => {
    const r = rig();
    r.q.enqueueUpdate(1, { x: 1 });
    r.reply(0, { status: 0, poi: poi(1) });
    await tick();
    assert.deepEqual(r.ev.filter((e) => e.startsWith('state:')), ['state:saving', 'state:idle']);
});

test('a reply landing between a silent key step and its flush is stale and the flush sends the newest', async () => {
    const r = rig((id) => 'ver' + id);
    r.q.enqueueUpdate(1, { icon: 'tent' });          // in flight
    r.q.touch(1);                                    // arrow keys moved the marker locally, not queued yet
    r.reply(0, { status: 0, poi: poi(1, { x: 10, icon: 'tent', version: 'v-new' }) });
    await tick();
    assert.ok(r.ev.includes('applied:1:stale'));     // the DOM layer then keeps the local x/y
    r.q.enqueueUpdate(1, { x: 14, y: 10 });          // the debounce fires
    assert.equal(r.sent.length, 2);
    assert.deepEqual(r.sent[1].fields, { X: '14', Y: '10', Id: '1', Seen: 'ver1' });
});

test('touch on a marker that is still being added follows it to its real id', async () => {
    const r = rig();
    r.q.enqueueAdd(-4, { label: 'Hall', aliases: [], icon: 'shape-pin', color: '', x: 1, y: 1 });
    r.q.touch(-4);
    r.reply(0, { status: 0, poi: poi(60, { label: 'Hall' }) });
    await tick();
    assert.ok(r.ev.includes('applied:60:stale:added'));
});

test('parseAliasesEx reports what it cut and leaves out the marker\'s own name', () => {
    const own = (a) => a.toLowerCase() === 'main field';
    const ex = L.parseAliasesEx('Main Field, Lists, a, b, c, d, e, ' + 'x'.repeat(50), { aliases: 5, alias: 40 }, own);
    assert.deepEqual(ex.list, ['Lists', 'a', 'b', 'c', 'd']);
    assert.deepEqual(ex.self, ['Main Field']);
    assert.equal(ex.excess, 2);
    assert.equal(ex.long, 1);
    const msg = L.aliasNotice(ex, { aliases: 5, alias: 40 });
    assert.match(msg, /'Main Field' is this marker's own name/);
    assert.match(msg, /Only 5 other names fit/);
    assert.match(msg, /cut to 40 characters/);
    assert.equal(L.aliasNotice(L.parseAliasesEx('a, b', {}), {}), '');
});

test('a dismiss-only press is consumed: the next press drops', () => {
    const latch = L.createDismissLatch();
    assert.equal(latch.take(), false);        // nothing armed: drop
    latch.arm();                              // a press that only dismisses a panel
    assert.equal(latch.take(), true);         // that press does not drop
    assert.equal(latch.take(), false);        // the next press (same mouse pointerId) does
    latch.arm();
    assert.equal(latch.take(), true);
    assert.equal(latch.take(), false);
});

test('touch guard: one finger is a plain gesture', () => {
    const g = L.createTouchGuard();
    assert.equal(g.down({ pointerType: 'touch', pointerId: 1, isPrimary: true }), false);
    assert.equal(g.multi(), false);
    g.release({ pointerType: 'touch', pointerId: 1 });
    assert.equal(g.multi(), false);
});

test('touch guard: a second finger poisons the gesture until every touch is up', () => {
    const g = L.createTouchGuard();
    g.down({ pointerType: 'touch', pointerId: 1, isPrimary: true });
    assert.equal(g.down({ pointerType: 'touch', pointerId: 2, isPrimary: false }), true);
    g.release({ pointerType: 'touch', pointerId: 2 });          // the second finger lifts first
    assert.equal(g.multi(), true);                              // the still finger's lift must not place a marker
    g.release({ pointerType: 'touch', pointerId: 1 });
    assert.equal(g.multi(), false);                             // the next gesture starts clean
    assert.equal(g.down({ pointerType: 'touch', pointerId: 3, isPrimary: true }), false);
});

test('touch guard: mouse and pen are never counted', () => {
    const g = L.createTouchGuard();
    g.down({ pointerType: 'mouse', pointerId: 1, isPrimary: true });
    assert.equal(g.down({ pointerType: 'pen', pointerId: 2, isPrimary: true }), false);
    assert.equal(g.down({ pointerType: 'mouse', pointerId: 1, isPrimary: true }), false);
    assert.equal(g.multi(), false);
});

test('touch guard: a new primary touch heals a missed pointerup', () => {
    const g = L.createTouchGuard();
    g.down({ pointerType: 'touch', pointerId: 1, isPrimary: true });
    g.down({ pointerType: 'touch', pointerId: 2, isPrimary: false });
    // neither pointerup was heard; the next first finger starts over
    assert.equal(g.down({ pointerType: 'touch', pointerId: 7, isPrimary: true }), false);
    g.reset();
    assert.equal(g.multi(), false);
});
