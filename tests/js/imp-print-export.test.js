// ImpPrintExport (print-design §8.7, §9.10): the pure parts of the print
// export, run in node. The browser half (prepare, pdf, png) draws on a
// canvas and is checked by hand; everything it decides is here.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const zlib = require('node:zlib');

const DIR = path.join(__dirname, '../../orkui/template/revised-frontend/script/imp');
const P = require(path.join(DIR, 'imp-print-core.js'));
const X = require(path.join(DIR, 'imp-print-export.js'));

// ---- fixtures (as tests/js/imp-print-paint.test.js) ----

const measure = (t, px, role) => String(t).length * px * (role === 'title' ? 0.62 : 0.5);
const PAYLOAD = 'https://ork.amtgard.com/orkui/index.php?Route=Event/detail/12345';

function fakeMatrix(n, seed) {
  const rows = [];
  for (let y = 0; y < n; y++) {
    let r = '';
    for (let x = 0; x < n; x++) r += ((x * 7 + y * 13 + seed) % 3 === 0) ? '1' : '0';
    rows.push(r);
  }
  return { n, rows };
}

function docFor(o) {
  return P.normalizeDoc({
    v: 1, job: o.job || 'event_poster', product: o.product || 'letter', orient: 'portrait', layout: o.layout || 'photo_hero',
    photos: o.photo === false ? [] : [{ slot: 'hero', id: 9, fx: 0.5, fy: 0.4, zoom: 1 }],
    text: { title: o.title || 'Spring War', cta: P.CTA.event },
    when: { mode: 'auto', start: '2027-06-11', end: '2027-06-13', startTime: '10:00', endTime: '17:00' },
    place: { name: 'Old Mill Park', address: '12 Mill Rd', city: 'Rivermoor', province: 'TX' },
    qr: { kind: o.qr === false ? 'none' : 'url', url: o.qr === false ? '' : PAYLOAD, size: 'M', touched: true }
  });
}
function ctxFor(o) {
  return {
    level: 'park',
    wordmark: { rank: 'Barony of', name: 'Rivermoor' },
    badge: { w: 600, h: 700 },
    photos: o.photo === false ? {} : { 9: { Width: 6000, Height: 4000, Credit: 'Jo Smith', CreditRequired: 1 } },
    qr: o.qr === false ? null : { q: fakeMatrix(41, 1), m: fakeMatrix(37, 2), payload: PAYLOAD }
  };
}
function layoutFor(o) { return P.layout(docFor(o), ctxFor(o), measure); }

const L = layoutFor({ product: 'letter' });
const quarterL = layoutFor({ job: 'event_handbill', product: 'quarter_letter', layout: 'event_card' });
const tabloidL = layoutFor({ product: 'tabloid' });

// ---- the plan's cases ----

test('home mode is one page at the trim size; shop mode adds bleed and both boxes', () => {
  const h = X.planPdf(L, { mode: 'home', nup: false }).pages[0]; assert.deepEqual([h.wPt, h.hPt], [612, 792]); assert.equal(h.bleedBox, null);
  const s = X.planPdf(L, { mode: 'shop', nup: false }).pages[0]; assert.ok(s.wPt > 612); assert.equal(s.trimBox[2] - s.trimBox[0], 612);
});
test('an n-up sheet repeats the piece in every cell, credit included', () => {
  const p = X.planPdf(quarterL, { mode: 'home', nup: true }).pages[0]; assert.equal(p.cells.length, 4); assert.ok(p.cutLines.length > 0);
});
test('no strip is over 4 megapixels', () => { for (const s of X.planPdf(tabloidL, { mode: 'shop', nup: false }).strips) assert.ok(s.w * s.h <= 4e6); });
test('export is refused while a block remains or a photo is not active', () => {
  assert.deepEqual(X.canExport([{ code: 'credit_blocked', level: 'block', message: 'The photo credit does not fit.' }], {}), { ok: false, reason: 'The photo credit does not fit.' });
  assert.equal(X.canExport([], { 9: { Status: 'hidden' } }).ok, false);
  assert.equal(X.canExport([{ code: 'contrast_low', level: 'warn', message: 'x' }], { 9: { Status: 'active' } }).ok, true);
});

// ---- the plan, in more detail ----

test('shop mode: the trim box sits one bleed in on every side and the bleed box is the page', () => {
  const s = X.planPdf(L, { mode: 'shop', nup: false }).pages[0];
  assert.deepEqual([s.wPt, s.hPt], [630, 810]);
  assert.deepEqual(s.trimBox, [9, 9, 621, 801]);
  assert.deepEqual(s.bleedBox, [0, 0, 630, 810]);
  assert.deepEqual(s.cells, [{ x: 0, y: 0, w: 630, h: 810 }]);
  assert.equal(s.cutLines.length, 0);
});
test('home mode, single: no boxes and one cell filling the page', () => {
  const plan = X.planPdf(L, { mode: 'home', nup: false });
  const h = plan.pages[0];
  assert.equal(h.trimBox, null);
  assert.deepEqual(h.cells, [{ x: 0, y: 0, w: 612, h: 792 }]);
  assert.equal(plan.nup, false);
  assert.deepEqual([plan.viewport.pxW, plan.viewport.pxH], [2550, 3300]);
});
test('n-up cells are the trim size on the sheet, and shop mode or a one-up product ignores nup', () => {
  const plan = X.planPdf(quarterL, { mode: 'home', nup: true });
  const p = plan.pages[0];
  assert.equal(plan.nup, true);
  assert.deepEqual([p.wPt, p.hPt], [612, 792]);
  p.cells.forEach((c) => { assert.ok(Math.abs(c.w - 306) < 1e-9); assert.ok(Math.abs(c.h - 396) < 1e-9); });
  assert.deepEqual(p.cut, { w: 0.5, gray: 0.6, extend: 18 });
  assert.equal(X.planPdf(quarterL, { mode: 'shop', nup: true }).pages[0].cells.length, 1);
  assert.equal(X.planPdf(L, { mode: 'home', nup: true }).pages[0].cells.length, 1);
  assert.equal(X.planPdf(L, { mode: 'home', nup: true }).nup, false);
});
test('the regions cover the viewport, the photo is the one jpeg region, and the strips rebuild each region', () => {
  for (const mode of ['home', 'shop']) {
    const plan = X.planPdf(tabloidL, { mode, nup: false });
    const area = plan.regions.reduce((a, r) => a + r.w * r.h, 0);
    assert.equal(area, plan.viewport.pxW * plan.viewport.pxH);
    assert.equal(plan.regions.filter((r) => r.kind === 'jpeg').length, 1);
    plan.regions.forEach((r, i) => {
      const mine = plan.strips.filter((s) => s.region === i);
      assert.ok(mine.length >= 1);
      assert.equal(mine.reduce((a, s) => a + s.h - s.overlap, 0), r.h, 'strips minus overlaps = the region height');
      assert.equal(mine[0].y, r.y);
      mine.forEach((s) => { assert.equal(s.kind, r.kind); assert.equal(s.x, r.x); assert.equal(s.w, r.w); });
    });
  }
});
test('the QR code is vector rectangles: one per run, inside the code box, in the viewport', () => {
  const qr = L.items.find((i) => i.kind === 'qr');
  const plan = X.planPdf(L, { mode: 'home', nup: false });
  assert.equal(plan.qr.rects.length, qr.runs.length);
  assert.match(plan.qr.color, /^#[0-9a-f]{6}$/);
  plan.qr.rects.forEach((r) => {
    assert.ok(r.x >= qr.x - 1e-6 && r.x + r.w <= qr.x + qr.size + 1e-6);
    assert.ok(r.y >= qr.y - 1e-6 && r.y + r.h <= qr.y + qr.size + 1e-6);
  });
  // Shop mode shifts the code by the bleed (viewport px).
  const shop = X.planPdf(L, { mode: 'shop', nup: false });
  assert.ok(Math.abs(shop.qr.rects[0].x - plan.qr.rects[0].x - L.bleed) < 1e-6);
  assert.equal(X.planPdf(layoutFor({ qr: false }), { mode: 'home' }).qr.rects.length, 0);
});

// ---- canExport, canShareFiles ----

test('canExport: a gone photo comes first, with the taken-down sentence; a removed or unpostable photo is refused', () => {
  const gone = X.canExport([{ code: 'credit_unfit', level: 'block', message: 'b' }], { 9: null });
  assert.deepEqual(gone, { ok: false, reason: X.PHOTO_GONE });
  assert.equal(X.PHOTO_GONE, 'A photo in this design was taken down. Remove it to continue.');
  assert.equal(X.canExport([], { 9: { Status: 'removed' } }).ok, false);
  assert.equal(X.canExport([], { 9: { status: 'active' } }).ok, true);
  assert.equal(X.canExport([], { 9: { Status: 'active', CanPost: false } }).ok, false);
  assert.deepEqual(X.canExport(null, null), { ok: true, reason: '' });
  assert.deepEqual(X.goneIds({ 9: { Status: 'hidden' }, 12: { Status: 'active' }, 14: null }), [9, 14]);
});
test('canShareFiles: true only when canShare({files}) answers true', () => {
  assert.equal(X.canShareFiles({ share() {}, canShare: (d) => Array.isArray(d.files) && d.files.length === 1 }), true);
  assert.equal(X.canShareFiles({ share() {}, canShare: () => false }), false);
  assert.equal(X.canShareFiles({ canShare: () => true }), false, 'no share()');
  assert.equal(X.canShareFiles({ share() {} }), false, 'no canShare()');
  assert.equal(X.canShareFiles({ share() {}, canShare: () => { throw new Error('nope'); } }), false);
  assert.equal(X.canShareFiles({ share() {}, canShare: () => 1 }), false, 'only a real true counts');
  assert.equal(X.canShareFiles(null), false);
});
test('Share now calls navigator.share from its own click: no await and no fetch( before it', () => {
  const src = fs.readFileSync(path.join(DIR, 'imp-print-studio.js'), 'utf8');
  const at = src.indexOf("els.dlShareNow.addEventListener('click'");
  assert.ok(at > 0, 'the Share now handler is wired');
  const call = src.indexOf('navigator.share(', at);
  assert.ok(call > at, 'it calls navigator.share');
  const before = src.slice(at, call);
  assert.doesNotMatch(before, /\bawait\b/);
  assert.doesNotMatch(before, /fetch\(/);
  assert.doesNotMatch(before, /\.then\(|prepare\(|toBlob\(/, 'nothing asynchronous comes first');
});

// ---- quality, PNG size, metadata ----

test('pickQuality keeps the estimate under the budget, highest step first', () => {
  assert.equal(X.pickQuality({ bpp: 0.5, jpegPx: 10e6, otherBytes: 1e6, budget: 22e6 }), 0.95);
  const q = X.pickQuality({ bpp: 2, jpegPx: 15e6, otherBytes: 1e6, budget: 22e6 });
  assert.ok(X.QUALITIES.indexOf(q) > 0 && q < 0.95);
  assert.equal(X.pickQuality({ bpp: 20, jpegPx: 15e6, otherBytes: 0, budget: 22e6 }), 0.72, 'the lowest step when nothing fits');
  assert.equal(X.nextQuality(0.95), 0.9);
  assert.equal(X.nextQuality(0.72), 0);
});
test('pngScale: whole size up to 16 megapixels, scaled down above', () => {
  assert.equal(X.pngScale(2550, 3300), 1);
  const s = X.pngScale(3300, 5100);
  assert.ok(s < 1 && Math.round(3300 * s) * Math.round(5100 * s) <= 16e6 + 10000);
});
test('pdfInfo: title, group, credit then the words; with no required credit the keywords are Amtgard and the job label', () => {
  const info = X.pdfInfo({ doc: docFor({}), L, title: 'Spring War', group: 'Barony of Rivermoor', credits: ['Photo: Jo Smith'] });
  assert.equal(info.title, 'Spring War');
  assert.equal(info.author, 'Barony of Rivermoor');
  assert.equal(info.creator, 'ORK Print Studio');
  assert.equal(info.keywords, 'Amtgard; Event poster', 'no photo map: no placed credit-required photo is known');
  assert.ok(info.subject.startsWith('Photo: Jo Smith · '));
  assert.ok(info.subject.indexOf('Spring War') > 0);
  assert.equal(info.Subject, info.subject);
  assert.equal(info.Title, 'Spring War');
});
test('the file names follow ImpPrintCore.fileName', () => {
  assert.equal(X.fileNameFor({ group: 'Barony of Rivermoor', title: 'Spring War', doc: docFor({ job: 'event_handbill', product: 'quarter_letter', layout: 'event_card' }) }, 'pdf', 'home', true),
    'barony-of-rivermoor-spring-war-quarter-letter-4up-home.pdf');
  assert.equal(X.fileNameFor({ group: '', title: '', doc: docFor({}) }, 'png', '', false), 'event-poster-letter.png');
});

// ---- assembly: the plan and the rendered parts become one PDF ----

const JPEG = new Uint8Array([0xFF, 0xD8, 0xFF, 0xE0, 1, 2, 3, 0xFF, 0xD9]);
function partsFor(plan) {
  // A fake render: each jpeg strip a tiny JPEG, each flat region one flate image.
  const out = [];
  plan.regions.forEach((r, i) => {
    if (r.kind === 'jpeg') {
      plan.strips.filter((s) => s.region === i).forEach((s) => out.push({ kind: 'jpeg', bytes: JPEG, pxW: s.w, pxH: s.h, x: s.x, y: s.y, w: s.w, h: s.h }));
    } else {
      const rows = new Uint8Array((1 + r.w * 3) * r.h);
      out.push({ kind: 'flate', bytes: new Uint8Array(zlib.deflateSync(rows)), pxW: r.w, pxH: r.h, x: r.x, y: r.y, w: r.w, h: r.h });
    }
  });
  return out;
}
const latin = (b) => Buffer.from(b).toString('latin1');

test('assemble: home n-up draws every image once per cell, the QR on every copy, then the cut lines', () => {
  const plan = X.planPdf(quarterL, { mode: 'home', nup: true });
  const parts = partsFor(plan);
  const s = latin(X.assemble(plan, parts, { title: 'Spring War', author: 'Rivermoor', subject: 'Photo: Jo Smith', keywords: ['Amtgard'], creator: 'ORK Print Studio' }, new Date(Date.UTC(2027, 0, 2))));
  assert.match(s, /^%PDF-1\.4/);
  assert.equal((s.match(/\/Type \/Page /g) || []).length, 1);
  assert.match(s, /\/MediaBox \[0 0 612 792\]/);
  assert.doesNotMatch(s, /\/TrimBox/);
  assert.equal((s.match(/\/Subtype \/Image/g) || []).length, parts.length, 'each image object is written once');
  assert.equal((s.match(/ Do Q/g) || []).length, parts.length * 4, 'and drawn in all four cells');
  const qrPaths = (s.match(/ rg [^\n]* re f/g) || []).length;
  assert.equal(qrPaths, 4, 'one QR path per copy');
  assert.equal((s.match(/ G [\d. ]+ m [\d. ]+ l S/g) || []).length, plan.pages[0].cutLines.length);
  assert.match(s, /\/Subject \(Photo: Jo Smith\)/);
});
test('assemble: shop mode writes the trim and bleed boxes', () => {
  const plan = X.planPdf(L, { mode: 'shop', nup: false });
  const s = latin(X.assemble(plan, partsFor(plan), { title: 'x' }, new Date(0)));
  assert.match(s, /\/MediaBox \[0 0 630 810\] \/TrimBox \[9 9 621 801\] \/BleedBox \[0 0 630 810\]/);
});
test('assemble: the images tile the cell exactly (no gap between regions)', () => {
  const plan = X.planPdf(L, { mode: 'home', nup: false });
  const s = latin(X.assemble(plan, partsFor(plan), {}, new Date(0)));
  // q w 0 0 h x y cm: the widths of the full-width images are the page width.
  const draws = [...s.matchAll(/q ([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm/g)].map((m) => m.slice(1).map(Number));
  const area = draws.reduce((a, d) => a + d[0] * d[1], 0);
  // JPEG strips overlap by a few rows, so the drawn area is the page or a hair more.
  assert.ok(area >= 612 * 792 - 1 && area < 612 * 792 * 1.01, String(area));
});

// ---- Task 73: crop marks, credit in the PDF properties, "For screens" ----

const C = require(path.join(DIR, 'imp-core.js'));
const cardL = P.layout(P.normalizeDoc(Object.assign(docFor({ job: 'event_handbill', layout: 'event_card' }), { product: 'card_us', orient: 'landscape' })), ctxFor({}), measure);

test('crop marks nest: media contains bleed contains trim, and marks sit outside the bleed', () => {
  for (const lay of [L, tabloidL, quarterL, cardL]) {
    const plan = X.planPdf(lay, { mode: 'shop', nup: false, cropMarks: true });
    const p = plan.pages[0];
    const [tx0, ty0, tx1, ty1] = p.trimBox, [bx0, by0, bx1, by1] = p.bleedBox;
    assert.ok(0 < bx0 && bx0 < tx0 && tx1 < bx1 && bx1 < p.wPt, lay.product);
    assert.ok(0 < by0 && by0 < ty0 && ty1 < by1 && by1 < p.hPt, lay.product);
    assert.equal(plan.cropMarks, true);
    assert.equal(p.marks.length, 8);
    assert.deepEqual(plan.marks, p.marks);
    for (const m of p.marks) {
      for (const [x, y] of [[m.x1, m.y1], [m.x2, m.y2]]) {
        assert.equal(x > bx0 + 1e-9 && x < bx1 - 1e-9 && y > by0 + 1e-9 && y < by1 - 1e-9, false, 'a mark inside the bleed');
        assert.ok(x >= 0 && x <= p.wPt && y >= 0 && y <= p.hPt, 'a mark off the page');
      }
    }
    // The piece (trim plus bleed) is drawn once, filling the bleed box.
    assert.deepEqual(p.cells, [{ x: bx0, y: by0, w: bx1 - bx0, h: by1 - by0 }]);
    assert.equal(p.cutLines.length, 0);
  }
});
test('crop marks grow the Letter page by 18 pt a side past the bleed', () => {
  const p = X.planPdf(L, { mode: 'shop', nup: false, cropMarks: true }).pages[0];
  assert.deepEqual([p.wPt, p.hPt], [666, 846]);
  assert.deepEqual(p.trimBox, [27, 27, 639, 819]);
  assert.deepEqual(p.bleedBox, [18, 18, 648, 828]);
});
test('crop marks are a Print-shop option: Home mode and plans without the option have none', () => {
  const home = X.planPdf(L, { mode: 'home', nup: false, cropMarks: true });
  assert.equal(home.cropMarks, false);
  assert.deepEqual(home.pages[0].marks, []);
  assert.deepEqual([home.pages[0].wPt, home.pages[0].hPt], [612, 792]);
  const sheet = X.planPdf(quarterL, { mode: 'home', nup: true, cropMarks: true });
  assert.equal(sheet.pages[0].marks.length, 0);
  const shop = X.planPdf(L, { mode: 'shop', nup: false });
  assert.equal(shop.cropMarks, false);
  assert.deepEqual([shop.pages[0].wPt, shop.pages[0].hPt], [630, 810]);
});
test('assemble: the crop-mark page writes its boxes and eight 0.25 pt black marks', () => {
  const plan = X.planPdf(L, { mode: 'shop', nup: false, cropMarks: true });
  const parts = partsFor(plan);
  const s = latin(X.assemble(plan, parts, { title: 'x' }, new Date(0)));
  assert.match(s, /\/MediaBox \[0 0 666 846\] \/TrimBox \[27 27 639 819\] \/BleedBox \[18 18 648 828\]/);
  const marks = s.match(/0\.25 w 0 G [\d. ]+ m [\d. ]+ l S/g) || [];
  assert.equal(marks.length, 8, s.slice(0, 0));
  assert.equal((s.match(/ Do Q/g) || []).length, parts.length, 'the piece once');
});
test('a pocket card sheet in Home mode: ten copies of the card with cut lines on every grid edge', () => {
  const plan = X.planPdf(cardL, { mode: 'home', nup: true });
  const p = plan.pages[0];
  assert.equal(plan.nup, true);
  assert.equal(p.cells.length, 10);
  assert.equal(p.cutLines.length, 9);
  p.cells.forEach((c) => { assert.ok(Math.abs(c.w - 252) < 1e-9 && Math.abs(c.h - 144) < 1e-9); });
  assert.equal(X.fileNameFor({ group: 'Rivermoor', title: 'Spring War', doc: { product: 'card_us', job: 'event_handbill' } }, 'pdf', 'home', true), 'rivermoor-spring-war-card-us-10up-home.pdf');
});

function jobFor(o) {
  const doc = docFor(o);
  const ctx = ctxFor(o);
  return { doc, L: P.layout(doc, ctx, measure), layoutCtx: ctx, photos: ctx.photos, title: 'Spring War', group: 'Barony of Rivermoor' };
}
test('the PDF properties carry every required credit', () => {
  const job = jobFor({});
  assert.equal(X.pdfInfo(job).Keywords, 'Photo: Jo Smith');
  assert.equal(X.pdfInfo(job).keywords, 'Photo: Jo Smith', 'the same string goes to the writer');
  // Subject: the words of the piece, the credit first.
  const info = X.pdfInfo(job);
  assert.equal(info.Subject, P.words(job.L).filter((w) => w !== 'Photo: Jo Smith').reduce((a, w) => a + ' · ' + w, 'Photo: Jo Smith'));
  // Every placed credit-required photo, once each; a photo whose credit is optional is not a keyword even
  // when shown, and a photo the doc lists but the layout didn't place carries nothing.
  const two = jobFor({});
  two.doc.photos.push({ slot: 'extra', id: 12, fx: 0.5, fy: 0.5, zoom: 1 }, { slot: 'extra', id: 14, fx: 0.5, fy: 0.5, zoom: 1 }, { slot: 'extra', id: 9, fx: 0.5, fy: 0.5, zoom: 1 }, { slot: 'extra', id: 15, fx: 0.5, fy: 0.5, zoom: 1 });
  two.photos = Object.assign({}, two.photos, { 12: { Credit: 'Ana Ruiz', CreditRequired: true }, 14: { Credit: 'Optional Olaf', CreditRequired: false }, 15: { Credit: 'Not Placed', CreditRequired: true } });
  two.doc.credit = { show: true };
  two.L = Object.assign({}, two.L, { items: two.L.items.concat([1, 2, 3].map((ref) => ({ kind: 'photo', x: 0, y: 0, w: 10, h: 10, ref }))) });
  assert.equal(X.pdfInfo(two).Keywords, 'Photo: Jo Smith; Photo: Ana Ruiz');
  // No photo: the keywords fall back to Amtgard and the job label.
  assert.equal(X.pdfInfo(jobFor({ photo: false })).Keywords, 'Amtgard; Event poster');
});
test('assemble writes the credit into the PDF Info dictionary', () => {
  const job = jobFor({});
  const plan = X.planPdf(job.L, { mode: 'home', nup: false });
  const s = latin(X.assemble(plan, partsFor(plan), X.pdfInfo(job), new Date(0)));
  assert.match(s, /\/Keywords \(Photo: Jo Smith\)/);
  assert.match(s, /\/Subject \(Photo: Jo Smith · |\/Subject <FEFF/);
});

test('the screens JPEG keeps a required credit at or above the screen floor', () => {
  for (const o of [{}, { product: 'tabloid' }, { job: 'event_handbill', product: 'quarter_letter', layout: 'event_card' }]) {
    const job = jobFor(o);
    const sc = X.screensLayout(job, measure);
    assert.equal(sc.W, 1080);
    assert.equal(sc.H, Math.round(1080 * sc.L.trim.h / sc.L.trim.w));
    assert.ok(Math.abs(sc.scale - 1080 / sc.L.trim.w) < 1e-12);
    assert.ok(sc.floorPx >= C.CREDIT_FLOOR * sc.L.trim.w / 1080 - 1e-9);
    assert.equal(sc.L.creditBlocked, false);
    assert.equal(sc.L.credit.lines.join(' '), 'Photo: Jo Smith');
    assert.ok(sc.L.credit.px * sc.scale >= C.CREDIT_FLOOR - 1e-9, 'credit px on screen ' + sc.L.credit.px * sc.scale);
    // The print layout's credit can be smaller than that on a Letter page seen at 1080 wide.
    if (!o.product) assert.ok(job.L.credit.px * sc.scale < C.CREDIT_FLOOR);
  }
});
test('screens: the floor never goes under the print floor, and a credit that cannot reach it blocks', () => {
  assert.ok(Math.abs(X.screensFloorPx(2550) - 26 * 2550 / 1080) < 1e-9);
  assert.ok(Math.abs(X.screensFloorPx(1050, 1.2) - 26 * 1050 / 1080 * 1.2) < 1e-9);
  assert.equal(X.SCREENS_WIDTH, 1080);
  assert.equal(X.SCREENS_QUALITY, 0.92);
  const card = jobFor({ job: 'event_handbill', layout: 'event_card' });
  card.doc = P.normalizeDoc(Object.assign({}, card.doc, { product: 'card_us', orient: 'landscape' }));
  const sc = X.screensLayout(card, measure);
  assert.ok(sc.L.credit.px >= P.pt(7) - 1e-9, 'a card keeps its print floor (larger than the screen one)');
  // A credit long enough to fit at the print floor but not at the screen floor: the screen copy blocks.
  const long = jobFor({});
  long.photos = { 9: { Width: 6000, Height: 4000, Credit: 'Bo '.repeat(300).trim(), CreditRequired: 1 } };
  long.layoutCtx = Object.assign({}, long.layoutCtx, { photos: long.photos });
  long.doc = P.normalizeDoc(Object.assign({}, long.doc, { orient: 'landscape' }));
  assert.equal(P.layout(long.doc, long.layoutCtx, measure).creditBlocked, false, 'it prints');
  assert.equal(X.screensLayout(long, measure).L.creditBlocked, true, 'but not for screens');
  assert.match(X.SCREENS_CREDIT, /^The photographer's credit doesn't fit large enough to read on a screen\./);
});
