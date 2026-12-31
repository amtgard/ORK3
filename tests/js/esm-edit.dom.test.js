'use strict';
// The site map editor's wiring: conflicts and open fields, Esc, leaving, removing the map.
const test = require('node:test');
const assert = require('node:assert/strict');
const { boot, marker } = require('./esm-fake-dom.js');

const label = (b) => b.node('esm-ed-label');
const aliases = (b) => b.node('esm-ed-aliases');
const bar = (b) => b.node('esm-bar-status').textContent;
async function editing(pois, id, opts) {
    const b = boot(Object.assign({ pois }, opts));
    await b.edit();
    if (id) b.key(b.marker(id), 'Enter');
    return b;
}
const saves = (b) => b.sent.filter((s) => s.action === 'sitemap_poi_save').map((s) => s.fields);

test('a conflict refreshes the untouched field that has focus, and Done saves nothing over it', async () => {
    const b = await editing([marker(1, { label: 'Old', aliases: ['a'] })], 1);
    b.type(label(b), 'Mine');
    aliases(b).focus();                                                  // tabbing away commits the name
    assert.equal(b.sent[0].fields.Label, 'Mine');
    await b.reply(0, { status: 0, conflict: true, poi: marker(1, { label: 'Theirs', aliases: ['b', 'c'], version: 'v9' }) });
    assert.equal(label(b).value, 'Theirs');
    assert.equal(aliases(b).value, 'b, c');
    b.node('esm-ed-done').click();
    assert.equal(b.sent.length, 1);
    assert.equal(b.poi(1).label, 'Theirs');
});

test('a conflict replaces the focused name even when more was typed; Done does not revert theirs', async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), 'Mine');
    aliases(b).focus();
    b.type(label(b), 'Mine two');
    await b.reply(0, { status: 0, conflict: true, poi: marker(1, { label: 'Theirs', version: 'v9' }) });
    assert.equal(label(b).value, 'Theirs');
    b.node('esm-ed-done').click();
    assert.equal(b.sent.length, 1);
});

test('text being typed in a field the other person did not change is kept', async () => {
    const b = await editing([marker(1, { label: 'Old', aliases: ['a'] })], 1);
    b.type(label(b), 'Mine');
    b.type(aliases(b), 'a, mine');
    await b.reply(0, { status: 0, conflict: true, poi: marker(1, { label: 'Theirs', aliases: ['a'], version: 'v9' }) });
    assert.equal(aliases(b).value, 'a, mine');
    b.node('esm-ed-done').click();
    assert.deepEqual(b.sent[1].fields, { Aliases: '["a","mine"]', Id: '1', Seen: 'v9' });
});

test('a focus refresh that ends after the editor opened is put back, so a later save still conflicts', async () => {
    const b = await editing([marker(1, { label: 'Old' })]);
    let release;
    b.page.hold = new Promise((r) => { release = r; });
    b.server.pois = [marker(1, { label: 'Theirs', version: 'v9' })];
    b.win.dispatchEvent(b.event('focus'));
    b.key(b.marker(1), 'Enter');
    release();
    await b.settle();
    b.node('esm-ed-done').click();
    assert.equal(b.sent.length, 0, 'nothing typed, nothing saved');
    b.key(b.marker(1), 'Enter');
    b.type(label(b), 'Mine');
    b.node('esm-ed-done').click();
    assert.equal(b.sent[0].fields.Seen, 'v1');
});

test('a focus refresh that ends with nothing open is taken', async () => {
    const b = await editing([marker(1, { label: 'Old' })]);
    b.server.pois = [marker(1, { label: 'Theirs', version: 'v9' })];
    b.win.dispatchEvent(b.event('focus'));
    await b.settle();
    b.key(b.marker(1), 'Enter');
    assert.equal(label(b).value, 'Theirs');
});

test('Esc in the name discards the text, even when removing the input fires change', async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), 'Abandoned');
    b.key(label(b), 'Escape');
    await b.settle();
    assert.equal(b.sent.length, 0);
    assert.equal(b.poi(1).label, 'Old');
});

test('typing a name and pressing Done saves it once', async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), '  New   name ');
    b.node('esm-ed-done').click();
    await b.reply(0, { status: 0, poi: marker(1, { label: 'New name', version: 'v2' }) });
    assert.deepEqual(saves(b), [{ Label: 'New name', Id: '1', Seen: 'v1' }]);
    assert.equal(bar(b), 'All changes saved');
});

test('an empty name is refused and the field gets the saved name back', async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), '');
    aliases(b).focus();
    assert.equal(label(b).value, 'Old');
    assert.equal(bar(b), 'A marker needs a name.');
    b.node('esm-ed-done').click();
    assert.equal(b.sent.length, 0);
});

test('a rename lost to a conflict is reported even when a newer change was waiting', async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), 'Mine');
    b.node('esm-ed-done').click();
    b.win.setTimeout = (fn) => { b.debounce = fn; return 1; };
    b.win.clearTimeout = () => {};
    b.key(b.marker(1), 'ArrowRight');
    await b.reply(0, { status: 0, conflict: true, poi: marker(1, { label: 'Theirs', version: 'v9' }) });
    b.debounce();
    assert.equal(b.sent[1].fields.X, '11');
    await b.reply(1, { status: 0, poi: marker(1, { label: 'Theirs', x: 11, version: 'v10' }) });
    assert.match(bar(b), /Someone else changed 'Theirs'/);
    assert.equal(b.poi(1).label, 'Theirs');
});

test('Remove map with unsaved changes keeps them on the map and sends no remove', async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), 'Mine');
    b.node('esm-ed-done').click();
    await b.fail(0);
    b.node('esm-remove-btn').click();
    b.confirm.ok();
    await b.settle();
    assert.equal(b.poi(1).label, 'Mine');
    assert.equal(b.sent.length, 1);
    assert.match(bar(b), /Couldn't save/);
});

test('a cancelled removal that had already finished is reported as removed and leaves Edit mode', async () => {
    const b = await editing([marker(1)]);
    b.node('esm-remove-btn').click();
    b.confirm.ok();
    await b.settle();
    assert.equal(b.sent[0].action, 'sitemap_remove');
    b.server.map = null; b.server.pois = [];
    b.doc.querySelector('.esm-up-cancel').click();
    await b.settle();
    assert.equal(b.node('esm-root').classList.contains('esm-editing'), false);
    assert.equal(b.node('esm-editbar').hidden, true);
    assert.equal(b.node('esm-empty').hidden, false);
    assert.doesNotMatch(b.node('esm-empty').textContent, /cancelled/i);
});

test('a cancelled removal that did not happen says so', async () => {
    const b = await editing([marker(1)]);
    b.node('esm-remove-btn').click();
    b.confirm.ok();
    await b.settle();
    b.doc.querySelector('.esm-up-cancel').click();
    await b.settle();
    assert.equal(bar(b), 'Remove cancelled.');
    assert.equal(b.poi(1).label, 'P1');
});

test('the remove confirm names its action, takes focus, keeps Tab inside and gives focus back', async () => {
    const b = await editing([marker(1)]);
    b.node('esm-remove-btn').click();
    assert.equal(b.confirm.okLabel, 'Remove map');
    assert.equal(b.doc.activeElement.id, 'kn-confirm-cancel-btn');
    const e = b.key(b.doc.activeElement, 'Tab');
    assert.equal(e.defaultPrevented, true);
    assert.equal(b.doc.activeElement.id, 'kn-confirm-ok-btn');
    b.key(b.doc.activeElement, 'Tab');
    assert.equal(b.doc.activeElement.id, 'kn-confirm-close-btn');
    b.key(b.doc.activeElement, 'Escape');
    assert.equal(b.doc.activeElement.id, 'esm-remove-btn');
});

test('while Done waits for a save the map takes no input; afterwards the editor is closed', async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), 'Mine');
    b.node('esm-done-btn').click();
    const img = b.node('esm-img');
    const at = { pointerId: 1, pointerType: 'mouse', button: 0, clientX: 50, clientY: 50 };
    img.dispatchEvent(b.event('pointerdown', at));
    img.dispatchEvent(b.event('pointerup', at));
    b.key(b.marker(1), 'Enter');
    assert.equal(b.win.EvConfig.siteMap.pois.length, 1);
    await b.reply(0, { status: 0, poi: marker(1, { label: 'Mine', version: 'v2' }) });
    assert.equal(b.node('esm-root').classList.contains('esm-editing'), false);
    assert.equal(b.node('esm-poi-editor').hidden, true);
});

test('Done that cannot save stays in Edit mode and Retry works', async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), 'Mine');
    b.node('esm-done-btn').click();
    await b.fail(0);
    assert.equal(b.node('esm-root').classList.contains('esm-editing'), true);
    b.node('esm-retry-btn').click();
    assert.equal(b.sent.length, 2);
});

test('leaving Edit mode re-reads the schedule List only when a place changed', async () => {
    let reads = 0;
    const win = { evRefreshSchedulePage: () => { reads++; return Promise.resolve(); } };
    const b = await editing([marker(1), marker(2)], null, { win });
    await b.win.EvSiteMapEdit.exit();
    assert.equal(reads, 0);
    await b.edit();
    b.key(b.marker(1), 'Delete');
    b.confirm.ok();
    await b.reply(0, { status: 0, inUse: 0 });
    b.server.pois = [marker(2)];
    await b.win.EvSiteMapEdit.exit();
    assert.equal(reads, 1);
    await b.edit();
    await b.win.EvSiteMapEdit.exit();
    assert.equal(reads, 1);
});

// ---- Uploading over a map that changed meanwhile ----

const PNG = Uint8Array.from([0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A, 0, 0, 0, 13, 0x49, 0x48, 0x44, 0x52, 0, 0, 0, 1, 0, 0, 0, 1, 8, 2, 0, 0, 0, 0, 0, 0]);
// A page whose picked picture decodes to w x h (the map in place is 1000 x 500).
const picking = (w, h) => ({ win: { createImageBitmap: () => Promise.resolve({ width: w, height: h }) } });
async function pick(b, button) {
    b.node(button).click();
    const input = b.node('esm-file-input');
    input.files = [{ size: 100, type: 'image/png', slice: () => ({ arrayBuffer: () => Promise.resolve(PNG.buffer) }) }];
    input.onchange();
    await b.settle();
}
const newMap = { version: 'm2', url: 'theirs.jpg', width: 800, height: 800 };

test('a replace says which map it replaces; marker ids go only with Remove all markers', async () => {
    const b = await editing([marker(1), marker(2)], null, picking(1000, 500));
    await pick(b, 'esm-replace-btn');
    assert.equal(b.sent[0].fields.Markers, 'keep');
    assert.equal(b.sent[0].fields.Seen, 'm1');
    assert.equal('SeenMarkers' in b.sent[0].fields, false);

    const c = await editing([marker(1), marker(2)], null, picking(500, 500));
    await pick(c, 'esm-replace-btn');
    c.doc.querySelector('.esm-dlg-danger').click();
    await c.settle();
    assert.equal(c.sent[0].fields.Markers, 'clear');
    assert.equal(c.sent[0].fields.Seen, 'm1');
    assert.equal(c.sent[0].fields.SeenMarkers, '[1,2]');
});

test('a replace refused as stale shows the map as it is now and says nothing was saved', async () => {
    const b = await editing([marker(1)], null, picking(1000, 500));
    await pick(b, 'esm-replace-btn');
    await b.reply(0, { status: 0, conflict: true, siteMap: { map: newMap, pois: [marker(1), marker(5, { label: 'Theirs' })] } });
    assert.equal(b.win.EvConfig.siteMap.map.version, 'm2');
    assert.equal(b.poi(5).label, 'Theirs');
    assert.match(bar(b), /changed.*your picture was not saved/i);
    assert.equal(b.node('esm-replace-btn').disabled, false);
    await pick(b, 'esm-replace-btn');                                   // the next try is made against what is shown now
    b.doc.querySelector('.esm-dlg-primary').click();
    await b.settle();
    assert.equal(b.sent[1].fields.Seen, 'm2');
});

test('a retry still says what was on screen when the picture was chosen', async () => {
    const b = await editing([marker(1)], null, picking(1000, 500));
    await pick(b, 'esm-replace-btn');
    await b.reply(0, { status: 6 });
    b.win.EvConfig.siteMap.map = newMap;
    b.doc.querySelector('.esm-bar-retry').click();
    assert.equal(b.sent[1].fields.Seen, 'm1');
});

test('a first upload that finds a map already there opens that map with the message', async () => {
    const b = boot(picking(1000, 500));
    b.win.EvConfig.siteMap.map = null;
    b.doc.dispatchEvent(b.event('esm:changed'));
    await pick(b, 'esm-upload-btn');
    assert.equal(b.sent[0].fields.Seen, '');
    b.server.map = newMap;
    await b.reply(0, { status: 0, conflict: true, siteMap: { map: newMap, pois: [] } });
    assert.equal(b.node('esm-root').classList.contains('esm-editing'), true);
    assert.match(bar(b), /your picture was not saved/i);
});

test('a replace of a map someone removed goes back to the empty card with the message', async () => {
    const b = await editing([marker(1)], null, picking(1000, 500));
    await pick(b, 'esm-replace-btn');
    await b.reply(0, { status: 0, conflict: true, siteMap: { map: null, pois: [] } });
    assert.equal(b.node('esm-root').classList.contains('esm-editing'), false);
    assert.equal(b.node('esm-editbar').hidden, true);
    assert.match(b.node('esm-empty').textContent, /removed.*your picture was not saved/i);
});

test('a retry after a lost reply does not claim the picture was not saved: it may be the one now there', async () => {
    const b = await editing([marker(1)], null, picking(1000, 500));
    await pick(b, 'esm-replace-btn');
    b.page.down = true;
    await b.fail(0);
    b.page.down = false;
    b.doc.querySelector('.esm-bar-retry').click();
    await b.reply(1, { status: 0, conflict: true, siteMap: { map: newMap, pois: [marker(1)] } });
    assert.equal(b.win.EvConfig.siteMap.map.version, 'm2');
    assert.doesNotMatch(bar(b), /not saved/);
    assert.match(bar(b), /If it isn't your picture, replace it again/);
});

// ---- The schedule List's place links, and notices that no longer apply ----

test('the schedule List is re-read when a save finishes, without waiting for Done', async () => {
    let reads = 0;
    const win = { evRefreshSchedulePage: () => { reads++; return Promise.resolve(); } };
    const b = await editing([marker(1), marker(2)], null, { win });
    b.key(b.marker(1), 'Delete');
    b.confirm.ok();
    await b.reply(0, { status: 0, inUse: 0 });
    assert.equal(reads, 1);
});

test('a save that renamed schedule locations re-reads the List once', async () => {
    let reads = 0;
    const win = { evRefreshSchedulePage: () => { reads++; return Promise.resolve(); } };
    const b = await editing([marker(1, { label: 'Old' })], 1, { win });
    b.type(label(b), 'New');
    b.node('esm-ed-done').click();
    await b.reply(0, { status: 0, poi: marker(1, { label: 'New', version: 'v2' }), relabeled: 2 });
    assert.equal(reads, 1);
});

test("'A marker needs a name' goes when the editor is closed or another marker is opened", async () => {
    for (const leave of [
        (b) => b.key(label(b), 'Escape'),
        (b) => b.key(b.marker(2), 'Enter')
    ]) {
        const b = await editing([marker(1, { label: 'Old' }), marker(2)], 1);
        b.type(label(b), '');
        aliases(b).focus();
        assert.match(bar(b), /needs a name/);
        leave(b);
        assert.doesNotMatch(bar(b), /needs a name/);
    }
});

test("the 'Someone else changed' notice goes when the editor is closed", async () => {
    const b = await editing([marker(1, { label: 'Old' })], 1);
    b.type(label(b), 'Mine');
    aliases(b).focus();
    await b.reply(0, { status: 0, conflict: true, poi: marker(1, { label: 'Theirs', version: 'v9' }) });
    assert.match(bar(b), /Someone else changed/);
    b.key(label(b), 'Escape');
    assert.doesNotMatch(bar(b), /Someone else changed/);
});
