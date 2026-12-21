'use strict';
// Upload logic: type sniffing, the shrink ladder, replace decisions, messages. Canvas/FileReader parts are faked.
const test = require('node:test');
const assert = require('node:assert/strict');
const core = require('../../orkui/template/revised-frontend/script/event-site-map/esm-core.js');
const L = require('../../orkui/template/revised-frontend/script/event-site-map/esm-edit.js');

const bytes = (...a) => Uint8Array.from(a);
const pad = (a, n) => { const o = new Uint8Array(n); o.set(a); return o; };
const JPEG = pad([0xFF, 0xD8, 0xFF, 0xE0], 32);
const png = (colorType) => { const o = pad([0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A, 0, 0, 0, 13, 0x49, 0x48, 0x44, 0x52], 33); o[25] = colorType; return o; };
const WEBP = pad([0x52, 0x49, 0x46, 0x46, 1, 2, 3, 4, 0x57, 0x45, 0x42, 0x50], 32);
const SVG = Uint8Array.from(Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="10"></svg>'));
const PDF = Uint8Array.from(Buffer.from('%PDF-1.7\n1 0 obj\n<<>>\nendobj\n'));

test('sniffType reads magic bytes, not names', () => {
    assert.equal(L.sniffType(JPEG), 'jpeg');
    assert.equal(L.sniffType(png(2)), 'png');
    assert.equal(L.sniffType(WEBP), 'webp');
    assert.equal(L.sniffType(SVG), null);
    assert.equal(L.sniffType(PDF), null);
    assert.equal(L.sniffType(bytes(1, 2, 3)), null);
    assert.equal(L.sniffType(null), null);
});

test('pngHasAlpha: colour types 4 and 6 only', () => {
    assert.equal(L.pngHasAlpha(png(6)), true);
    assert.equal(L.pngHasAlpha(png(4)), true);
    assert.equal(L.pngHasAlpha(png(2)), false);
    assert.equal(L.pngHasAlpha(png(3)), false);
    assert.equal(L.pngHasAlpha(JPEG), false);
    assert.equal(L.pngHasAlpha(bytes(1, 2)), false);
});

test('jpegPlan: 0.86, 0.8, 0.72, then 0.85 steps at 0.72, six rounds', () => {
    const p = L.jpegPlan();
    assert.deepEqual(p.map((s) => s.q), [0.86, 0.8, 0.72, 0.72, 0.72, 0.72]);
    assert.deepEqual(p.map((s) => +s.scale.toFixed(4)), [1, 1, 1, 0.85, 0.7225, 0.6141]);
});

// A rig: the decoded size, and the size each encode returns (by call index), recording every call.
function rig(head, w, h, sizes, opts) {
    const calls = [];
    let released = 0, n = 0;
    const deps = {
        head: async () => head,
        decode: async () => {
            if (opts && opts.decodeFails) throw new Error('nope');
            return { width: w, height: h, release: () => { released++; } };
        },
        encode: async (src, tw, th, mime, q, fill) => {
            calls.push({ tw, th, mime, q, fill });
            const s = sizes[Math.min(n++, sizes.length - 1)];
            return s == null ? null : { size: s };
        }
    };
    return { deps, calls, released: () => released };
}
const file = (size) => ({ size });

test('a small PNG within 2400 px goes untouched (the very same file)', async () => {
    const f = file(500000), r = rig(png(2), 1200, 800, [1]);
    const out = await L.prepareWith(f, r.deps, core);
    assert.equal(out.blob, f);
    assert.deepEqual([out.width, out.height, out.type], [1200, 800, 'image/png']);
    assert.equal(r.calls.length, 0);
    assert.equal(r.released(), 1);
});

test('a PNG exactly at the byte budget and edge limit is untouched; one byte over is re-encoded', async () => {
    const a = await L.prepareWith(file(921600), rig(png(2), 2400, 1000, [1]).deps, core);
    assert.equal(a.type, 'image/png');
    const r = rig(png(2), 2400, 1000, [800000]);
    const b = await L.prepareWith(file(921601), r.deps, core);
    assert.equal(b.type, 'image/jpeg');
    assert.equal(r.calls[0].fill, true);
});

test('a phone JPEG is fitted to 2400 on its long edge and encoded at 0.86 first', async () => {
    const r = rig(JPEG, 4032, 3024, [700000]);
    const out = await L.prepareWith(file(12e6), r.deps, core);
    assert.deepEqual([out.width, out.height], [2400, 1800]);
    assert.equal(out.type, 'image/jpeg');
    assert.deepEqual(r.calls.map((c) => [c.tw, c.th, c.q, c.mime]), [[2400, 1800, 0.86, 'image/jpeg']]);
});

test('a picture already within 2400 is never enlarged', async () => {
    const r = rig(JPEG, 1000, 500, [100]);
    const out = await L.prepareWith(file(300), r.deps, core);
    assert.deepEqual([out.width, out.height], [1000, 500]);
});

test('over budget lowers quality, then scales by 0.85, and stops at the first fit', async () => {
    const r = rig(JPEG, 4000, 3000, [2e6, 1.5e6, 1.2e6, 1.0e6, 900000]);
    const out = await L.prepareWith(file(9e6), r.deps, core);
    assert.deepEqual(r.calls.map((c) => c.q), [0.86, 0.8, 0.72, 0.72, 0.72]);
    assert.deepEqual(r.calls.map((c) => c.tw), [2400, 2400, 2400, 2040, 1734]);
    assert.equal(out.width, 1734);
    assert.equal(out.blob.size, 900000);
});

test('never fitting in six rounds rejects with the too-large message', async () => {
    const r = rig(JPEG, 4000, 3000, [5e6]);
    await assert.rejects(L.prepareWith(file(9e6), r.deps, core), { message: L.MSG_BIG });
    assert.equal(r.calls.length, 6);
    assert.equal(r.released(), 1);
});

test('a null blob from the canvas counts as a miss', async () => {
    const r = rig(JPEG, 3000, 2000, [null, null, 500000]);
    const out = await L.prepareWith(file(5e6), r.deps, core);
    assert.equal(r.calls.length, 3);
    assert.equal(out.blob.size, 500000);
});

test('a big PNG with transparency tries PNG first, then falls back to JPEG on white', async () => {
    const r = rig(png(6), 3000, 2000, [2e6, 600000]);
    const out = await L.prepareWith(file(4e6), r.deps, core);
    assert.deepEqual(r.calls.map((c) => [c.mime, c.fill]), [['image/png', false], ['image/jpeg', true]]);
    assert.equal(out.type, 'image/jpeg');
    const r2 = rig(png(6), 3000, 2000, [800000]);
    const out2 = await L.prepareWith(file(4e6), r2.deps, core);
    assert.equal(out2.type, 'image/png');
    assert.equal(r2.calls.length, 1);
});

test('a big opaque PNG goes straight to JPEG', async () => {
    const r = rig(png(2), 3000, 2000, [600000]);
    await L.prepareWith(file(4e6), r.deps, core);
    assert.equal(r.calls[0].mime, 'image/jpeg');
});

test('SVG, PDF and unreadable files get the exact type message and nothing is decoded or sent', async () => {
    for (const head of [SVG, PDF, bytes(1, 2, 3)]) {
        let decoded = false;
        const r = rig(head, 10, 10, [1]);
        const deps = Object.assign({}, r.deps, { decode: async () => { decoded = true; return { width: 10, height: 10 }; } });
        await assert.rejects(L.prepareWith(file(100), deps, core), { message: "That file isn't a picture this page can read. Save your map as a JPEG or PNG and try again." });
        assert.equal(decoded, false);
    }
});

test('a JPEG the browser cannot decode gets the type message', async () => {
    await assert.rejects(L.prepareWith(file(100), rig(JPEG, 1, 1, [1], { decodeFails: true }).deps, core), { message: L.MSG_TYPE });
});

test('a zero-size decode and a huge file are refused', async () => {
    await assert.rejects(L.prepareWith(file(100), rig(JPEG, 0, 0, [1]).deps, core), { message: L.MSG_TYPE });
    await assert.rejects(L.prepareWith(file(70 * 1024 * 1024), rig(JPEG, 10, 10, [1]).deps, core), { message: L.MSG_BIG });
});

test('an encode that throws is reported as a picture it cannot read, and still releases', async () => {
    const r = rig(JPEG, 3000, 2000, [1]);
    r.deps.encode = async () => { throw new Error('canvas'); };
    await assert.rejects(L.prepareWith(file(5e6), r.deps, core), { message: L.MSG_TYPE });
    assert.equal(r.released(), 1);
});

test('replacePlan: no markers -> no question; same shape -> keep with a notice; different -> ask', () => {
    const old = { width: 2000, height: 1000 };
    assert.deepEqual(L.replacePlan(0, old, 500, 500, core), { ask: false, notice: false });
    assert.deepEqual(L.replacePlan(3, old, 1000, 500, core), { ask: false, notice: true });
    assert.deepEqual(L.replacePlan(3, old, 1010, 500, core), { ask: false, notice: true });   // 2.02 vs 2.0 is 1%: within the 2% tolerance
    assert.deepEqual(L.replacePlan(3, old, 1050, 500, core), { ask: true, notice: false });    // 2.1 vs 2.0 is 5%
    assert.deepEqual(L.replacePlan(3, old, 1000, 1000, core), { ask: true, notice: false });
    assert.deepEqual(L.replacePlan(3, null, 1000, 1000, core), { ask: false, notice: false });
});

test('messages', () => {
    assert.equal(L.replaceMessage(4), 'The new picture is a different shape, so your 4 markers may not line up.');
    assert.equal(L.replaceMessage(1), 'The new picture is a different shape, so your marker may not line up.');
    assert.equal(L.removeMessage(3), 'Remove the site map and its 3 markers? Schedule items keep their location text.');
    assert.equal(L.removeMessage(1), 'Remove the site map and its 1 marker? Schedule items keep their location text.');
    assert.equal(L.removeMessage(0), 'Remove the site map? Schedule items keep their location text.');
    assert.match(L.replaceDetail(2), /Keep markers.*Remove all markers.*Schedule items keep their location text/);
});

test('uploadFailure shows server text verbatim and offers retry only where it can help', () => {
    assert.deepEqual(L.uploadFailure({ status: 1, error: 'Only JPEG and PNG images are supported.' }), { text: 'Only JPEG and PNG images are supported.', retry: false });
    assert.equal(L.uploadFailure({ status: -1, error: 'network' }).retry, true);
    assert.match(L.uploadFailure({ status: -1, error: 'network' }).text, /Couldn't reach the server/);
    assert.deepEqual(L.uploadFailure({ status: -1, error: 'That picture is too large to upload.' }), { text: 'That picture is too large to upload.', retry: false });
    assert.match(L.uploadFailure({ status: 5 }).text, /signed out/);
    assert.equal(L.uploadFailure({ status: 2 }).retry, true);
});

test('trapIndex wraps both ways', () => {
    assert.equal(L.trapIndex(2, 3, false), 0);
    assert.equal(L.trapIndex(0, 3, true), 2);
    assert.equal(L.trapIndex(-1, 3, false), 0);
    assert.equal(L.trapIndex(-1, 3, true), 2);
    assert.equal(L.trapIndex(0, 0, false), -1);
});

test('editButtonVisible: editors only, with a map, not while editing', () => {
    assert.equal(L.editButtonVisible({ canEdit: true, hasMap: true, editing: false }), true);
    assert.equal(L.editButtonVisible({ canEdit: true, hasMap: false, editing: false }), false);
    assert.equal(L.editButtonVisible({ canEdit: true, hasMap: true, editing: true }), false);
    assert.equal(L.editButtonVisible({ canEdit: false, hasMap: true, editing: false }), false);
    assert.equal(L.editButtonVisible(null), false);
});

test('uploadLanded: a different map version after a failure means it went through', () => {
    assert.equal(L.uploadLanded('a', { version: 'b' }), true);
    assert.equal(L.uploadLanded('a', { version: 'a' }), false);
    assert.equal(L.uploadLanded(null, { version: 'a' }), true);     // first upload: there was no map
    assert.equal(L.uploadLanded('a', null), false);
    assert.equal(L.uploadLanded(null, null), false);
});

test('cancel: nothing is encoded after the cancel flag is set, before or between rounds', async () => {
    let cancelled = false;
    const r = rig(JPEG, 4000, 3000, [5e6]);
    r.deps.cancelled = () => cancelled;
    r.deps.decode = async () => { cancelled = true; return { width: 4000, height: 3000, release: () => {} }; };
    await assert.rejects(L.prepareWith(file(9e6), r.deps, core), { cancelled: true });
    assert.equal(r.calls.length, 0);

    cancelled = false;
    const r2 = rig(JPEG, 4000, 3000, [5e6]);
    r2.deps.cancelled = () => cancelled;
    const enc = r2.deps.encode;
    r2.deps.encode = async (...a) => { const b = await enc(...a); if (r2.calls.length === 2) cancelled = true; return b; };
    await assert.rejects(L.prepareWith(file(9e6), r2.deps, core), { cancelled: true });
    assert.equal(r2.calls.length, 2);
});
