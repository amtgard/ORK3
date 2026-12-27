const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');

const narrow = (t, px) => String(t).length * px * 0.5;
const wide = (t, px) => String(t).length * px * 0.62;
const measure = (t, px, role) => (role === 'title' ? wide : narrow)(t, px);

function fakeMatrix(n) {
  const rows = [];
  for (let y = 0; y < n; y++) { let r = ''; for (let x = 0; x < n; x++) r += (x + y) % 2 ? '1' : '0'; rows.push(r); }
  return { n, rows };
}
const QR = { kind: 'url', payload: 'https://example.org/', opens: 'https://example.org/', matrix: { q: fakeMatrix(25), m: fakeMatrix(21) }, warnings: [] };

function goodDoc(o) {
  return P.normalizeDoc(Object.assign({
    job: 'event_poster', product: 'letter', orient: 'portrait', layout: 'photo_hero',
    photos: [{ id: 9, fx: 0.5, fy: 0.5, zoom: 1 }],
    text: { title: 'Spring War', cta: P.CTA.event },
    when: { mode: 'auto', start: '2027-06-11', end: '2027-06-13', startTime: '10:00' },
    place: { name: 'Old Mill Park', city: 'Rivermoor' },
    qr: { kind: 'url', url: 'https://example.org/', size: 'M', touched: true }
  }, o || {}));
}
function goodCtx(o) {
  return Object.assign({
    level: 'park', today: '2027-05-01',
    wordmark: { rank: 'Barony of', name: 'Rivermoor' },
    badge: { w: 1200, h: 1200 },
    photos: { 9: { Width: 6000, Height: 4500, Credit: 'Jo Smith', CreditRequired: 1 } },
    qr: QR, eventChanges: []
  }, o || {});
}
function run(doc, ctx, L) {
  L = L || P.layout(doc, ctx, measure);
  return P.preflight(doc, L, ctx);
}
const codes = list => Object.fromEntries(list.map(f => [f.code, f.level]));

test('a good design has no findings', () => {
  const doc = goodDoc(), ctx = goodCtx();
  assert.deepEqual(run(doc, ctx), []);
});

test('preflight: a hidden photo, a blocked credit and a QR under its floor are blocks; low contrast and low ppi are warnings', () => {
  const badDoc = goodDoc({ qr: { kind: 'url', url: 'https://example.org/', size: 'S', touched: true } });
  badDoc.style.fill = { mode: 'solid', stops: ['#777777'], angle: 0 };
  const badCtx = goodCtx({ photos: {} });
  const badL = P.layout(badDoc, goodCtx({ photos: { 9: { Width: 1200, Height: 900, Credit: 'Jo Smith', CreditRequired: 1 } } }), measure);
  badL.creditBlocked = true;
  badL.qr.module = 3;
  const c = codes(P.preflight(badDoc, badL, badCtx));
  assert.equal(c.credit_unfit, 'block');
  assert.equal(c.photo_gone, 'block');
  assert.equal(c.qr_module_tiny, 'block');
  assert.equal(c.contrast_low, 'warn');
  assert.equal(c.qr_below_floor, 'warn');
  // Blocks come before warnings.
  const list = P.preflight(badDoc, badL, badCtx);
  const firstWarn = list.findIndex(f => f.level === 'warn');
  assert.ok(list.slice(firstWarn).every(f => f.level === 'warn'));
});

test('credit_unfit copy', () => {
  const doc = goodDoc(), ctx = goodCtx();
  const L = P.layout(doc, ctx, measure);
  L.creditBlocked = true;
  const f = P.preflight(doc, L, ctx).find(x => x.code === 'credit_unfit');
  assert.equal(f.message, "This size is too small to carry the photographer's credit. Choose a larger size or a photo that doesn't require credit.");
  assert.equal(f.target, 'credit');
});

test('photo_gone fires only for a missing photo', () => {
  const doc = goodDoc();
  const f = run(doc, goodCtx({ photos: {} })).find(x => x.code === 'photo_gone');
  assert.equal(f.message, 'This photo is no longer available. Choose another photo.');
  assert.equal(run(doc, goodCtx()).some(x => x.code === 'photo_gone'), false);
});

test('photo_soft and photo_small follow the ppi bands', () => {
  const doc = goodDoc();
  const ctxFor = w => goodCtx({ photos: { 9: { Width: w, Height: w * 0.75, Credit: 'Jo', CreditRequired: 1 } } });
  const L = P.layout(doc, ctxFor(6000), measure);
  const slotW = L.photoRects[0].w;
  // Width that gives 120 ppi at zoom 1 (soft on a sheet) and 80 ppi (small).
  const soft = run(doc, ctxFor(Math.round(slotW * 120 / 300)));
  assert.equal(codes(soft).photo_soft, 'warn');
  assert.match(soft.find(f => f.code === 'photo_soft').message, /^The photo will print soft up close \(\d+ ppi\)\. Zoom out or pick a sharper photo\.$/);
  const small = run(doc, ctxFor(Math.round(slotW * 80 / 300)));
  assert.equal(codes(small).photo_small, 'warn');
  assert.match(small.find(f => f.code === 'photo_small').message, /^The photo is too small for this size \(\d+ ppi\) and will look blurry\.$/);
  assert.equal(codes(small).photo_soft, undefined);
  const fine = run(doc, ctxFor(Math.round(slotW * 170 / 300)));
  assert.equal(codes(fine).photo_soft, undefined);
  assert.equal(codes(fine).photo_small, undefined);
});

test('badge_soft warns with the size it prints sharp up to', () => {
  const doc = goodDoc();
  const ctx = goodCtx({ badge: { w: 90, h: 90 } });
  const f = run(doc, ctx).find(x => x.code === 'badge_soft');
  assert.equal(f.level, 'warn');
  assert.equal(f.message, 'Your heraldry is small. It prints sharp up to 0.6 in.');
  assert.equal(run(doc, goodCtx()).some(x => x.code === 'badge_soft'), false);
});

test('qr_wait blocks until the matrix arrives', () => {
  const doc = goodDoc();
  const c = codes(run(doc, goodCtx({ qr: null })));
  assert.equal(c.qr_wait, 'block');
  assert.equal(codes(run(goodDoc({ qr: { kind: 'none' } }), goodCtx({ qr: null }))).qr_wait, undefined);
});

test('qr_target blocks an event code with no event, not a false "still loading"', () => {
  const doc = goodDoc({ qr: { kind: 'event', eventId: 0, size: 'M', touched: false } });
  const list = run(doc, goodCtx({ qr: null }));
  const f = list.find(x => x.code === 'qr_target');
  assert.equal(f.level, 'block');
  assert.equal(f.message, 'Choose what the QR code opens, or turn the code off.');
  assert.equal(f.target, 'qr');
  assert.equal(list.some(x => x.code === 'qr_wait'), false);
  // An empty web address and a card with no way to reach anyone are incomplete too.
  assert.equal(codes(run(goodDoc({ qr: { kind: 'url', url: '  ', touched: true } }), goodCtx({ qr: null }))).qr_target, 'block');
  assert.equal(codes(run(goodDoc({ qr: { kind: 'vcard', touched: true, vcard: { org: 'Rivermoor' } } }), goodCtx({ qr: null }))).qr_target, 'block');
  // A complete event target whose matrix is pending still waits.
  const waits = codes(run(goodDoc({ qr: { kind: 'event', eventId: 55, touched: true } }), goodCtx({ qr: null })));
  assert.equal(waits.qr_wait, 'block');
  assert.equal(waits.qr_target, undefined);
});

test('qrTargetComplete: what each QR kind needs before a code can be made', () => {
  assert.equal(P.qrTargetComplete({ kind: 'event', eventId: 0 }), false);
  assert.equal(P.qrTargetComplete({ kind: 'event', eventId: 55 }), true);
  assert.equal(P.qrTargetComplete({ kind: 'scope' }), true);
  assert.equal(P.qrTargetComplete({ kind: 'website' }), true);
  assert.equal(P.qrTargetComplete({ kind: 'url', url: '' }), false);
  assert.equal(P.qrTargetComplete({ kind: 'url', url: 'https://x.org' }), true);
  assert.equal(P.qrTargetComplete({ kind: 'vcard', vcard: { org: 'A', email: '' } }), false);
  assert.equal(P.qrTargetComplete({ kind: 'vcard', vcard: { org: '', phone: '555' } }), false);
  assert.equal(P.qrTargetComplete({ kind: 'vcard', vcard: { org: 'A', phone: '555' } }), true);
  assert.equal(P.qrTargetComplete({ kind: 'none' }), false);
  assert.equal(P.qrTargetComplete(null), false);
});

test('qr_below_floor names the distance: 1 m, or 2 m for posters', () => {
  const small = goodDoc({ qr: { kind: 'url', url: 'https://example.org/', size: 'S', touched: true } });
  const f = run(small, goodCtx()).find(x => x.code === 'qr_below_floor');
  assert.equal(f.message, "The QR code is small for this size. It may not scan from 1 m away.");
  const poster = goodDoc({ product: 'tabloid', qr: { kind: 'url', url: 'https://example.org/', size: 'S', touched: true } });
  assert.match(run(poster, goodCtx()).find(x => x.code === 'qr_below_floor').message, /from 2 m away/);
  assert.equal(run(goodDoc(), goodCtx()).some(x => x.code === 'qr_below_floor'), false);
});

test('qr_module_tiny copy', () => {
  const doc = goodDoc(), ctx = goodCtx();
  const L = P.layout(doc, ctx, measure);
  L.qr.module = 3;   // 0.25 mm
  const f = P.preflight(doc, L, ctx).find(x => x.code === 'qr_module_tiny');
  assert.equal(f.message, 'The QR code is too dense to print at this size. Make it larger or use a shorter address.');
  assert.equal(f.target, 'qr');
});

test('server QR warnings pass through as warnings with the server message', () => {
  const qr = Object.assign({}, QR, { warnings: [{ code: 'qr_http', message: "This address isn't secure (http)." }, { Code: 'qr_login_route', Message: 'Needs sign-in.' }] });
  const list = run(goodDoc(), goodCtx({ qr }));
  assert.equal(list.find(f => f.code === 'qr_http').message, "This address isn't secure (http).");
  assert.equal(list.find(f => f.code === 'qr_login_route').level, 'warn');
  assert.equal(list.find(f => f.code === 'qr_login_route').message, 'Needs sign-in.');
});

test('red on blue triggers contrast_low; the title uses 3:1', () => {
  const doc = goodDoc(), ctx = goodCtx();
  const L = P.layout(doc, ctx, measure);
  const t = L.items.find(i => i.role === 'tagline') || L.items.find(i => i.kind === 'text' && i.role === 'date');
  t.ink = '#ff0000'; t.on = '#0000ff';
  const f = P.preflight(doc, L, ctx).find(x => x.code === 'contrast_low');
  assert.equal(f.level, 'warn');
  assert.equal(f.target, t.role);
  assert.match(f.message, /^The .+ is hard to read on this color, and harder on a black-and-white copy\.$/);
  // A title at 3.5:1 passes; body text at 3.5:1 does not.
  const L2 = P.layout(doc, ctx, measure);
  const title = L2.items.find(i => i.role === 'title');
  title.ink = '#ffffff'; title.on = '#808080';   // about 3.9:1
  assert.equal(P.preflight(doc, L2, ctx).some(x => x.code === 'contrast_low'), false);
  const date = L2.items.find(i => i.role === 'date');
  date.ink = '#ffffff'; date.on = '#808080';
  assert.equal(P.preflight(doc, L2, ctx).find(x => x.code === 'contrast_low').target, 'date');
});

test('text_cut and text_dropped', () => {
  const doc = goodDoc(), ctx = goodCtx();
  const L = P.layout(doc, ctx, measure);
  L.items.find(i => i.role === 'title').cut = true;
  L.dropped = ['claims', 'tagline'];
  const list = P.preflight(doc, L, ctx);
  assert.equal(list.find(f => f.code === 'text_cut').message, "Some of the title didn't fit. Shorten it or choose a larger size.");
  assert.equal(list.find(f => f.code === 'text_dropped').message, "There wasn't room for the claims and the tagline at this size.");
});

test('event checks: past, no date, no place, changed, manual date', () => {
  let c = codes(run(goodDoc(), goodCtx({ today: '2027-06-14' })));
  assert.equal(c.event_past, 'warn');
  c = codes(run(goodDoc(), goodCtx({ today: '2027-06-13' })));
  assert.equal(c.event_past, undefined);
  c = codes(run(goodDoc({ when: { mode: 'auto', start: '' } }), goodCtx()));
  assert.equal(c.event_no_date, 'warn');
  c = codes(run(goodDoc({ place: {} }), goodCtx()));
  assert.equal(c.event_no_place, 'warn');
  c = codes(run(goodDoc({ job: 'custom', place: {} }), goodCtx()));
  assert.equal(c.event_no_place, undefined);
  const ch = run(goodDoc(), goodCtx({ eventChanges: [{ field: 'start', from: '2027-06-11', to: '2027-06-18' }] })).find(f => f.code === 'event_changed');
  assert.equal(ch.message, 'The event changed since this design was saved: Date moved from June 11 to June 18.');
  const man = run(goodDoc({ when: { mode: 'manual', manual: 'Saturday, June 12' } }), goodCtx());
  assert.equal(man.find(f => f.code === 'date_manual').message, "You wrote the date yourself, so the weekday isn't checked. Read it once more.");
  assert.equal(man.some(f => f.code === 'event_no_date'), false);
});

test('qrurl_dropped warns', () => {
  const doc = goodDoc(), ctx = goodCtx();
  const L = P.layout(doc, ctx, measure);
  L.dropped.push('qrurl');
  const f = P.preflight(doc, L, ctx).find(x => x.code === 'qrurl_dropped');
  assert.equal(f.level, 'warn');
  assert.equal(f.message, "The web address didn't fit under the code at this size. People without a camera can't reach it.");
  assert.equal(P.preflight(doc, L, ctx).find(x => x.code === 'text_dropped'), undefined);
});

test('ppiBand: thresholds for both classes', () => {
  const sheet = [[200, 'sharp'], [199.9, 'fine'], [150, 'fine'], [149, 'soft'], [100, 'soft'], [99, 'small'], [0, 'small']];
  for (const [ppi, band] of sheet) for (const cls of ['sheet', 'handbill', 'card']) assert.equal(P.ppiBand(ppi, cls), band, cls + ' ' + ppi);
  const poster = [[150, 'sharp'], [149, 'fine'], [100, 'fine'], [99, 'soft'], [75, 'soft'], [74.9, 'small']];
  for (const [ppi, band] of poster) assert.equal(P.ppiBand(ppi, 'poster'), band, 'poster ' + ppi);
  assert.equal(P.PPI_LABELS.fine, 'Fine from a step back');
});

test('photoCrop: the largest slot-ratio rect, divided by zoom, centred on the focus and clamped', () => {
  const photo = { Width: 4000, Height: 3000 };
  let c = P.photoCrop(photo, { fx: 0.5, fy: 0.5, zoom: 1 }, { w: 1000, h: 1000 });
  assert.deepEqual(c, { x: 500, y: 0, w: 3000, h: 3000 });
  c = P.photoCrop(photo, { fx: 0, fy: 0, zoom: 2 }, { w: 1000, h: 1000 });
  assert.deepEqual(c, { x: 0, y: 0, w: 1500, h: 1500 });
  c = P.photoCrop(photo, { fx: 1, fy: 1, zoom: 2 }, { w: 2000, h: 1000 });
  assert.deepEqual(c, { x: 2000, y: 2000, w: 2000, h: 1000 });
  c = P.photoCrop(photo, { fx: 0.5, fy: 0.5, zoom: 9 }, { w: 1000, h: 1000 });
  assert.equal(c.w, 750);   // zoom clamped to 4
  assert.equal(P.effectivePpi(photo, { fx: 0.5, fy: 0.5, zoom: 1 }, { w: 1000, h: 1000 }), 900);
  assert.equal(P.photoFitness({ Width: 600, Height: 600 }, { w: 1200, h: 1200 }, 'sheet'), 'fine');
  assert.equal(P.photoFitness({ Width: 600, Height: 600 }, { w: 1200, h: 1200 }, 'poster'), 'sharp');
});

test('zoomPhoto clamps and returns a new ref', () => {
  const ref = { slot: 'hero', id: 9, fx: 0.5, fy: 0.5, zoom: 1 };
  assert.deepEqual(P.zoomPhoto(ref, 2), { slot: 'hero', id: 9, fx: 0.5, fy: 0.5, zoom: 2 });
  assert.equal(ref.zoom, 1);
  assert.equal(P.zoomPhoto(ref, 10).zoom, 4);
  assert.equal(P.zoomPhoto(ref, 0.1).zoom, 1);
  assert.equal(P.zoomPhoto({ fx: 0.5, fy: 0.5, zoom: 3 }, 0.5).zoom, 1.5);
});

test('badgeAdvice', () => {
  assert.deepEqual(P.badgeAdvice(600, 300, 'sheet'), { ppi: 600, band: 'sharp', maxIn: 4 });
  assert.deepEqual(P.badgeAdvice(300, 600, 'sheet'), { ppi: 150, band: 'fine', maxIn: 2 });
  assert.equal(P.badgeAdvice(90, 300, 'sheet').band, 'small');
  assert.equal(P.badgeAdvice(90, 300, 'sheet').maxIn, 0.6);
});

test('creditFor', () => {
  const doc = goodDoc();
  assert.equal(P.creditFor({ Credit: 'Jo Smith', CreditRequired: 1 }, doc), 'Photo: Jo Smith');
  assert.equal(P.creditFor({ Credit: 'Jo Smith', CreditRequired: 0 }, doc), '');
  doc.credit.show = true;
  assert.equal(P.creditFor({ Credit: 'Jo Smith', CreditRequired: '0' }, doc), 'Photo: Jo Smith');
  assert.equal(P.creditFor({ credit: 'Ann', credit_required: true }, null), 'Photo: Ann');
  assert.equal(P.creditFor(null, doc), '');
});

test('instructions: the confirmation lines in order', () => {
  const quarter = goodDoc({ product: 'quarter_letter', job: 'event_handbill', layout: 'event_card' });
  assert.deepEqual(P.instructions(quarter, { mode: 'home', nup: true }), [
    'Print at Actual size (100%), not Fit to page.',
    'Paper: Letter (8.5 x 11 in).',
    'Cut along the gray lines.',
    'Saves paper and ink: 4 flyers per sheet.',
    'Print one copy and scan it with your phone before you print the rest.',
    'Paper tip: regular copy paper is fine.'
  ]);
  const tab = goodDoc({ product: 'tabloid', qr: { kind: 'none' } });
  assert.deepEqual(P.instructions(tab, { mode: 'shop' }), [
    'Print at Actual size (100%), not Fit to page.',
    'Paper: Tabloid (11 x 17 in).',
    'Tell the shop: “Full bleed, trim to 11 x 17 in.” They will know what it means.',
    'Paper tip: matte 80 lb / 120 gsm cover; gloss glares under store lights.'
  ]);
  const a4 = goodDoc({ product: 'a4' });
  assert.deepEqual(P.instructions(a4, { mode: 'home' }), [
    'Print at Actual size (100%), not Fit to page.',
    'Paper: A4 (210 x 297 mm).',
    'Print one copy and scan it with your phone before you print the rest.'
  ]);
  // n-up is a Home choice only.
  assert.equal(P.instructions(quarter, { mode: 'shop', nup: true }).includes('Cut along the gray lines.'), false);
});

test('a logo that did not load blocks; the phoenix in its place warns; a logo that is off says nothing', () => {
  const doc = goodDoc();
  assert.equal(codes(run(doc, goodCtx({ badge: null, badgeState: 'missing' }))).badge_missing, 'block');
  assert.deepEqual(codes(run(doc, goodCtx({ badgeState: 'fallback' }))), { badge_fallback: 'warn' });
  assert.deepEqual(run(doc, goodCtx({ badgeState: 'ok' })), []);
  doc.style.badge.show = false;
  assert.deepEqual(run(doc, goodCtx({ badge: null, badgeState: 'missing' })), []);
});
