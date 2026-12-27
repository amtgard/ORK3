const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');
const ImpCore = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

// Deterministic fake measurers (as tests/js/imp-core.layouts.test.js): every
// glyph is half the font size wide, or 0.62 em for the display (title) face.
const narrow = (t, px) => String(t).length * px * 0.5;
const wide = (t, px) => String(t).length * px * 0.62;
const measure = (t, px, role) => (role === 'title' ? wide : narrow)(t, px);
const allWide = (t, px) => wide(t, px);

const EPS = 1e-6;
const PAYLOAD = 'https://ork.amtgard.com/orkui/index.php?Route=Event/detail/12345';
const TITLE_80 = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park';
const LONG_CREDIT = 'A'.repeat(120);

// A fake QR matrix: n rows of n '0'/'1' characters.
function fakeMatrix(n, seed) {
  const rows = [];
  for (let y = 0; y < n; y++) {
    let r = '';
    for (let x = 0; x < n; x++) r += ((x * 7 + y * 13 + seed) % 3 === 0) ? '1' : '0';
    rows.push(r);
  }
  return { n, rows };
}
const MAT_Q = fakeMatrix(41, 1);
const MAT_M = fakeMatrix(37, 2);

function inside(b, B) { return b.x >= B.x - EPS && b.y >= B.y - EPS && b.x + b.w <= B.x + B.w + EPS && b.y + b.h <= B.y + B.h + EPS; }
function meets(a, b) { return a.x < b.x + b.w - EPS && b.x < a.x + a.w - EPS && a.y < b.y + b.h - EPS && b.y < a.y + a.h - EPS; }
function overlaps(boxes) {
  let n = 0;
  for (let i = 0; i < boxes.length; i++) for (let j = i + 1; j < boxes.length; j++) if (meets(boxes[i], boxes[j])) n++;
  return n;
}
function qrBox(q) { return { x: q.x, y: q.y, w: q.size, h: q.size }; }
const noWs = s => s.replace(/\s/g, '');

function jobFor(layout, extras) {
  if (layout === 'table_sign' || layout === 'site_sign') return layout;
  return extras ? 'recruit' : 'event_poster';
}
function floorPx(product, job, role) {
  const F = P.FLOORS[P.floorKey(product, job)];
  if (role === 'title' || role === 'sign') return P.pt(F.title);
  if (role === 'credit') return P.pt(F.credit);
  if (role === 'rank' || role === 'mon') return P.pt(F.caps);
  return P.pt(F.body);
}
function orientsFor(product) { return P.PRODUCTS[product].orients; }
function layoutsFor(product, orient) { return P.layoutsFor(product, orient); }

const SCHEDULE = [
  { id: 1, on: true, recurrence: 'weekly', weekDay: 'Saturday', time: '13:00', purpose: 'park-day' },
  { id: 2, on: true, recurrence: 'weekly', weekDay: 'Wednesday', time: '18:00', purpose: 'fighter-practice' },
  { id: 3, on: true, recurrence: 'week-of-month', weekDay: 'Sunday', weekOfMonth: 2, time: '12:00', purpose: 'arts-day' }
];

function docFor({ product, orient, layout, photo, title, qr, extras, mono, border, size }) {
  const job = jobFor(layout, extras);
  return P.normalizeDoc({
    v: 1, job, product, orient, layout,
    photos: [9, 10, 11, 12, 13, 14].slice(0, +photo).map(id => ({ id, fx: 0.5, fy: 0.4, zoom: 1 })),   // photo: how many (true is one)
    text: {
      title, tagline: extras ? P.TAGLINES[0] : '',
      claims: extras ? Object.keys(P.CLAIMS) : [],
      host: extras ? 'Hosted by the Barony of Rivermoor, Kingdom of the Wetlands' : '',
      extra: extras ? 'Bring water, a lunch and a folding chair.' : '',
      cta: P.CTA.event,
      footer: extras ? 'Amtgard is a registered trademark of Amtgard International.' : '',
      fee: { amount: 15, label: 'Site fee', symbol: '$' },
      sign: { word: 'Registration', arrow: extras ? 'down' : 'left' }
    },
    when: { mode: 'auto', start: '2027-06-11', end: '2027-06-13', startTime: '10:00', endTime: '17:00' },
    schedule: extras ? SCHEDULE : [],
    place: { name: 'Old Mill Park', address: '12 Mill Rd', city: 'Rivermoor', province: 'TX' },
    qr: { kind: qr ? 'url' : 'none', url: qr ? PAYLOAD : '', size: size || 'M', touched: true },
    style: { mono: !!mono, border: border || 'none' }
  });
}
function ctxFor(photo, credit, qr, extra) {
  return Object.assign({
    level: 'park',
    wordmark: { rank: 'Barony of', name: 'Rivermoor' },
    badge: { w: 600, h: 700 },
    photos: Object.fromEntries([9, 10, 11, 12, 13, 14].slice(0, +photo).map((id, i) => {
      const c = credit && i ? 'Artist ' + i : credit;
      return [id, { Width: 4000, Height: 3000, Credit: c, CreditRequired: c ? 1 : 0 }];
    })),
    qr: qr ? { q: MAT_Q, m: MAT_M, payload: PAYLOAD } : null
  }, extra || {});
}

// The lowest contrast of a text over a white or a black photo, through the fades painted on it.
function worstOnPhoto(L, t, ph) {
  const plate = L.items.find(i => i.kind === 'pill');
  if (plate && inside(t.box, plate)) return 21;
  const rgb = h => [1, 3, 5].map(i => parseInt(h.substr(i, 2), 16));
  const hex = c => '#' + c.map(v => Math.round(v).toString(16).padStart(2, '0')).join('');
  let worst = 21;
  for (let k = 0; k <= 10; k++) {
    const y = t.box.y + t.box.h * k / 10;
    if (y > ph.y + ph.h) continue;
    for (const g of [255, 0]) {
      let c = [g, g, g];
      for (const f of L.items.filter(i => i.kind === 'fade' && y >= i.y && y <= i.y + i.h)) {
        const p = (y - f.y) / f.h, n = f.stops.findIndex(s => s[0] >= p), b = f.stops[Math.max(0, n)], a = f.stops[Math.max(0, n - 1)];
        const al = b[0] > a[0] ? a[1] + (b[1] - a[1]) * (p - a[0]) / (b[0] - a[0]) : b[1];
        c = c.map((v, i) => v * (1 - al) + rgb(f.color)[i] * al);
      }
      worst = Math.min(worst, ImpCore.contrastRatio(t.ink, hex(c)));
    }
  }
  return worst;
}

function checkInvariants(L, o) {
  const { product, photo, credit, qr } = o;
  const job = jobFor(o.layout, o.extras);
  const texts = L.items.filter(i => i.kind === 'text');
  for (const t of texts) {
    assert.ok(inside(t.box, L.geom.safe), t.role + ' inside safe ' + JSON.stringify(t.box));
    assert.ok(t.px >= floorPx(product, job, t.role) - EPS, t.role + ' under its floor');
    assert.ok(t.lines.length > 0, t.role + ' has lines');
  }
  assert.equal(overlaps(texts.map(t => t.box)), 0, 'text boxes overlap');
  const phs = L.items.filter(i => i.kind === 'photo').sort((a, b) => a.ref - b.ref), ph = phs[0];
  const loose = P.LAYOUTS[o.layout].scatter;
  if (!loose) assert.equal(overlaps(phs), 0, 'photos overlap');
  if (P.isMulti(o.layout)) {
    assert.deepEqual(phs.map(i => i.ref), [0, 1, 2, 3, 4, 5].slice(0, Math.max(2, +photo)), 'every photo placed once, in order');
    assert.deepEqual(phs.map(i => !!i.empty), phs.map(i => i.ref >= +photo), 'only the missing ones are empty');
    assert.ok(phs.every(i => i.w > 200 && i.h > 200), 'no sliver of a photo');
  }
  // Words on a photo (the poster) always have the ground faded in under them.
  // On loose prints and a plaque they lie on paper over the photos.
  if (loose || (o.layout === 'photo_plaque' && ph)) {
    const paper = L.items.filter(i => i.kind === 'sheet' || i.kind === 'plaque').pop();
    for (const t of texts) assert.ok(inside(t.box, paper), t.role + ' is on the paper');
    assert.ok(L.items.indexOf(paper) > Math.max(...phs.map(p => L.items.indexOf(p))), 'the paper lies over the prints');
  } else for (const p of phs) for (const t of texts) if (meets(t.box, p)) {
    assert.ok(/^poster/.test(o.layout), t.role + ' on the photo');
    assert.ok(worstOnPhoto(L, t, p) >= 3, t.role + ' unreadable on the photo: ' + worstOnPhoto(L, t, p).toFixed(2));
  }
  if (L.badge) for (const t of texts) assert.equal(meets(t.box, L.badge), false, t.role + ' on the badge');
  if (L.qr) for (const t of texts) assert.equal(meets(t.box, qrBox(L.qr)), false, t.role + ' on the QR code');
  // Backgrounds cover the Shop viewport.
  const vp = P.viewport(P.pageGeom(product, o.orient), 'shop');
  const bgs = L.items.filter(i => i.kind === 'fill' || i.kind === 'photo' || i.kind === 'surface');
  for (let a = 0; a <= 8; a++) for (let b = 0; b <= 8; b++) {
    const x = vp.x + vp.w * a / 8, y = vp.y + vp.h * b / 8;
    assert.ok(bgs.some(f => x >= f.x - EPS && x <= f.x + f.w + EPS && y >= f.y - EPS && y <= f.y + f.h + EPS), 'viewport covered at ' + x + ',' + y);
  }
  // A required credit: present, whole, at or above 7 pt; or blocked.
  if (ph && credit) {
    const c = texts.filter(t => t.role === 'credit');
    if (!L.creditBlocked) {
      assert.equal(noWs(c.map(t => t.lines.join(' ')).join(' ')), noWs(photo > 1 ? 'Photos: ' + [credit, 'Artist 1', 'Artist 2', 'Artist 3', 'Artist 4', 'Artist 5'].slice(0, photo).join(', ') : 'Photo: ' + credit));
      assert.ok(c.every(t => t.px >= P.pt(7) - EPS));
      assert.ok(c.every(t => !t.lines.some(l => l.endsWith('…'))), 'credit never ellipsized');
    }
  }
  if (!ph) assert.equal(texts.filter(t => t.role === 'credit').length, 0, 'no credit without a placed photo');
  // QR: at least the product's floor at size M, inside safe; the address whole or absent.
  const urls = texts.filter(t => t.role === 'qrurl');
  if (qr) {
    assert.ok(L.qr, 'QR placed');
    assert.ok(L.qr.size >= P.qrBoxPx(product, job, 'M') - 1, 'QR at or above its floor');
    assert.ok(inside(qrBox(L.qr), L.geom.safe), 'QR inside safe');
    if (urls.length) for (const u of urls) { assert.equal(u.lines.join(''), P.shortUrl(PAYLOAD)); assert.equal(u.cut, false); }
    else assert.ok(L.dropped.includes('qrurl'), 'a missing address is recorded as dropped');
  } else {
    assert.equal(L.qr, null);
    assert.equal(urls.length, 0);
    assert.equal(L.dropped.includes('qrurl'), false);
  }
  // Drops keep the stated order.
  const ORDER = ['wordmark', 'claims', 'tagline', 'host'];
  const idx = L.dropped.filter(k => ORDER.includes(k)).map(k => ORDER.indexOf(k));
  for (let i = 1; i < idx.length; i++) assert.ok(idx[i] > idx[i - 1], 'drop order ' + L.dropped.join(','));
}

// The invariant sweep: every product x orientation x layout x photo x credit
// x title x QR x extras (schedule, claims, tagline, host, extra, footer).
for (const product of P.PRODUCT_KEYS) for (const orient of orientsFor(product)) for (const layout of layoutsFor(product, orient)) {
  test(`sweep ${product} ${orient} ${layout}`, () => {
    let n = 0;
    const counts = [0, 1, 2, 3, 4, 5, 6].slice(0, P.LAYOUTS[layout].max + 1 || 2);
    for (const photo of counts) for (const credit of (photo ? ['', 'Jo Smith', LONG_CREDIT] : [''])) for (const title of ['Spring War', TITLE_80])
    for (const qr of [false, true]) for (const extras of [false, true]) {
      const o = { product, orient, layout, photo, credit, title, qr, extras };
      const m = (n++ % 2) ? measure : allWide;
      const L = P.layout(docFor(o), ctxFor(photo, credit, qr), m);
      try { checkInvariants(L, o); } catch (e) { e.message = JSON.stringify(o) + ': ' + e.message; throw e; }
    }
  });
}

const TINY = {
  product: 'tiny', orient: 'landscape', cls: 'card', floors: 'card',
  trim: { w: 450, h: 300 }, bleed: 37.5, safe: { x: 37.5, y: 37.5, w: 375, h: 225 }
};

test('a 1.5 x 1 in synthetic product blocks a required credit instead of shrinking it', () => {
  const doc = docFor({ product: 'letter', orient: 'landscape', layout: 'photo_hero', photo: true, title: 'Spring War', qr: false });
  const ctx = ctxFor(true, LONG_CREDIT, false);
  const L = P.layout(doc, ctx, measure, { geom: TINY });
  assert.equal(L.creditBlocked, true);
  assert.equal(L.items.filter(i => i.kind === 'text' && i.role === 'credit').length, 0);
  const f = P.preflight(doc, L, ctx).find(x => x.code === 'credit_unfit');
  assert.equal(f.level, 'block');
});

test('an optional credit that does not fit is dropped, not blocked', () => {
  const doc = docFor({ product: 'letter', orient: 'landscape', layout: 'photo_hero', photo: true, title: 'Spring War', qr: false });
  doc.credit.show = true;
  const ctx = ctxFor(true, LONG_CREDIT, false);
  ctx.photos[9].CreditRequired = 0;
  const L = P.layout(doc, ctx, measure, { geom: TINY });
  assert.equal(L.creditBlocked, false);
  assert.ok(L.dropped.includes('credit'));
});

test('a credit-not-required photo prints its credit only when the switch is on', () => {
  const base = { product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: 'Spring War', qr: false };
  const ctx = ctxFor(true, 'Jo Smith', false);
  ctx.photos[9].CreditRequired = 0;
  const off = P.layout(docFor(base), ctx, measure);
  assert.equal(off.credit, null);
  const d = docFor(base); d.credit.show = true;
  const on = P.layout(d, ctx, measure);
  assert.equal(on.credit.lines.join(' '), 'Photo: Jo Smith');
});

test('the credit sits in the band under the photo, right-aligned, and the photo rect includes the bleed', () => {
  const L = P.layout(docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: 'Spring War', qr: true }), ctxFor(true, 'Jo Smith', true), measure);
  const ph = L.items.find(i => i.kind === 'photo');
  assert.equal(ph.ref, 0);
  assert.deepEqual(L.photoRects[0], { x: ph.x, y: ph.y, w: ph.w, h: ph.h });
  assert.equal(ph.x, -L.bleed); assert.equal(ph.y, -L.bleed);
  assert.equal(L.credit.align, 'right');
  assert.ok(L.credit.box.y >= ph.y + ph.h);
  assert.ok(L.credit.px >= P.pt(7));
});

test('opts.creditFloorPx raises the credit floor (For screens)', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: 'Spring War', qr: false });
  const L = P.layout(doc, ctxFor(true, 'Jo Smith', false), measure, { creditFloorPx: 80 });
  assert.ok(L.credit.px >= 80);
  assert.equal(L.floors.creditPx, 80);
});

test('a low-contrast band gives the credit its own paper plate and #111111 ink', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: 'Spring War', qr: false });
  doc.style.fill = { mode: 'solid', stops: ['#777777'], angle: 0 };
  const L = P.layout(doc, ctxFor(true, 'Jo Smith', false), measure);
  assert.equal(L.credit.ink, '#111111');
  assert.equal(L.credit.on, '#ffffff');
  const plate = L.items.find(i => i.kind === 'fill' && i.role === 'plate');
  assert.ok(plate && inside(L.credit.box, plate));
});

test('mono yields only #111111 ink on paper', () => {
  for (const layout of ['photo_hero', 'event_card', 'type_only', 'table_sign', 'site_sign']) {
    const doc = docFor({ product: 'letter', orient: 'landscape', layout, photo: true, title: 'Spring War', qr: true, extras: true, mono: true });
    doc.style.fill = { mode: 'custom', stops: ['#aa0000', '#0000aa'], angle: 90 };
    doc.style.accent = '#ffcc00';
    const L = P.layout(doc, ctxFor(true, 'Jo Smith', true), measure);
    for (const i of L.items) {
      if (i.kind === 'fill') assert.deepEqual(i.stops, ['#ffffff'], layout + ' fill ' + i.role);
      if (i.kind === 'text') assert.equal(i.ink, '#111111', layout + ' ' + i.role);
      if (i.kind === 'rule' || i.kind === 'arrow') assert.equal(i.color, '#111111');
      if (i.kind === 'chip') assert.equal(i.stroke, '#111111');
      if (i.kind === 'qr') assert.equal(i.dark, '#111111');
      if (i.kind === 'fill' && (i.role === 'band' || i.role === 'panel' || i.role === 'tile')) assert.equal(i.stroke, '#111111');
    }
  }
});

test('the QR code takes the fill color when it reads 7:1 on white, else #111111; the plate is white', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: 'Spring War', qr: true });
  let L = P.layout(doc, ctxFor(true, 'Jo Smith', true), measure);
  assert.equal(L.qr.dark, '#14285a');
  assert.equal(L.qr.plate, '#ffffff');
  doc.style.fill = { mode: 'solid', stops: ['#3a6db5'], angle: 0 };
  L = P.layout(doc, ctxFor(true, 'Jo Smith', true), measure);
  assert.equal(L.qr.dark, '#111111');
  assert.equal(L.qr.level, 'Q');
  assert.ok(L.qr.runs.length > 0);
  assert.ok(Number.isInteger(L.qr.x) && Number.isInteger(L.qr.y) && Number.isInteger(L.qr.module));
});

test('a QR target with no matrix yet draws an empty plate and waits', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: false, title: 'Spring War', qr: true });
  const ctx = ctxFor(false, '', false);
  const L = P.layout(doc, ctx, measure);
  assert.equal(L.qr.pending, true);
  assert.deepEqual(L.qr.runs, []);
  assert.equal(L.dropped.includes('qrurl'), false);
  assert.equal(P.preflight(doc, L, ctx).find(f => f.code === 'qr_wait').level, 'block');
});

test('the QR reply from ImpPrintAjax/qr is read as is (matrix, opens, warnings)', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'type_only', photo: false, title: 'Spring War', qr: true });
  const reply = { kind: 'url', payload: 'https://example.org/join', opens: 'https://example.org/join', display: 'example.org/join', matrix: { q: MAT_Q, m: MAT_M }, warnings: [{ code: 'qr_http', message: 'x' }] };
  const L = P.layout(doc, ctxFor(false, '', false, { qr: reply }), measure);
  assert.equal(L.items.find(i => i.role === 'qrurl').lines.join(''), 'example.org/join');
  const vc = Object.assign({}, reply, { kind: 'vcard', opens: '' });
  const L2 = P.layout(doc, ctxFor(false, '', false, { qr: vc }), measure);
  assert.equal(L2.items.filter(i => i.role === 'qrurl').length, 0);
  assert.equal(L2.dropped.includes('qrurl'), false);
});

test('a qrurl that cannot fit is dropped with a warning, never cut', () => {
  const longUrl = 'https://ork.amtgard.com/orkui/index.php?Route=Event/detail/12345&utm_source=flyer&utm_medium=print&utm_campaign=spring';
  for (const product of ['quarter_letter', 'a6']) {
    const doc = docFor({ product, orient: 'portrait', layout: 'event_card', photo: true, title: 'Spring War', qr: true });
    const ctx = ctxFor(true, 'Jo Smith', false, { qr: { q: MAT_Q, m: MAT_M, payload: longUrl } });
    const L = P.layout(doc, ctx, allWide);
    assert.equal(L.items.filter(i => i.role === 'qrurl').length, 0, product);
    assert.ok(L.dropped.includes('qrurl'), product);
    const f = P.preflight(doc, L, ctx).find(x => x.code === 'qrurl_dropped');
    assert.equal(f.level, 'warn');
    assert.equal(f.message, "The web address didn't fit under the code at this size. People without a camera can't reach it.");
  }
});

test('a qrurl wraps only after / ? = & .', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: false, title: 'Spring War', qr: true });
  const L = P.layout(doc, ctxFor(false, '', true), measure);
  const u = L.items.find(i => i.role === 'qrurl');
  assert.ok(u, 'address present on Letter');
  assert.ok(u.lines.length >= 2);
  for (const line of u.lines.slice(0, -1)) assert.match(line, /[\/?=&.]$/);
});

test('dropping follows the order: group name, claims, tagline, host', () => {
  const doc = docFor({ product: 'quarter_letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: TITLE_80, qr: true, extras: true });
  doc.text.extra = 'Bring water, a lunch, a folding chair, sunscreen, a hat, and a friend who wants to try.';
  const L = P.layout(doc, ctxFor(true, 'Jo Smith', true, { badge: null }), allWide);
  const ORDER = ['wordmark', 'claims', 'tagline', 'host'];
  const got = L.dropped.filter(k => ORDER.includes(k));
  assert.ok(got.length >= 2, 'something was dropped: ' + L.dropped.join(','));
  assert.deepEqual(got, ORDER.slice(0, got.length));
  if (got.includes('claims')) assert.equal(L.items.filter(i => i.role === 'claim').length, 0);
  if (got.includes('wordmark')) assert.equal(L.items.filter(i => i.role === 'name').length, 0);
});

test('nothing is dropped when there is room', () => {
  const doc = docFor({ product: 'tabloid', orient: 'portrait', layout: 'type_only', photo: false, title: 'Spring War', qr: true, extras: true });
  const L = P.layout(doc, ctxFor(false, '', true), measure);
  assert.deepEqual(L.dropped.filter(k => k !== 'qrurl'), []);
  assert.equal(L.items.filter(i => i.role === 'claim').length, 4);
  assert.equal(L.items.filter(i => i.kind === 'chip').length, 4);
  assert.ok(L.items.some(i => i.kind === 'rule'));
});

test('table and site signs are refused in portrait', () => {
  for (const p of ['letter', 'a4', 'tabloid', 'a3']) {
    assert.equal(P.layoutsFor(p, 'portrait').includes('table_sign'), false);
    assert.equal(P.layoutsFor(p, 'portrait').includes('site_sign'), false);
  }
  const L = P.layout({ job: 'table_sign', layout: 'table_sign', product: 'letter', orient: 'portrait' }, ctxFor(false, '', false), measure);
  assert.equal(L.orient, 'landscape');
  assert.equal(L.layout, 'table_sign');
});

test('the table sign QR code is 3 in or more with the call to action to its left', () => {
  const doc = docFor({ product: 'letter', orient: 'landscape', layout: 'table_sign', photo: false, title: 'Ask us about Amtgard', qr: true });
  const L = P.layout(doc, ctxFor(false, '', true), measure);
  assert.ok(L.qr.size >= P.inch(3) - 1);
  const cta = L.items.find(i => i.role === 'cta');
  assert.ok(cta.box.x + cta.box.w <= L.qr.x + EPS);
});

test('the site sign arrow sits on the side it points to', () => {
  const at = arrow => {
    const doc = docFor({ product: 'letter', orient: 'landscape', layout: 'site_sign', photo: false, title: '', qr: false });
    doc.text.sign.arrow = arrow;
    const L = P.layout(doc, ctxFor(false, '', false), measure);
    return { a: L.items.find(i => i.kind === 'arrow'), w: L.items.find(i => i.role === 'sign') };
  };
  let r = at('left'); assert.ok(r.a.x + r.a.w <= r.w.box.x + EPS); assert.equal(r.a.dir, 'left');
  r = at('right'); assert.ok(r.a.x >= r.w.box.x + r.w.box.w - EPS);
  r = at('up'); assert.ok(r.a.y + r.a.h <= r.w.box.y + EPS);
  r = at('down'); assert.ok(r.a.y >= r.w.box.y + r.w.box.h - EPS);
  r = at(''); assert.equal(r.a, undefined); assert.equal(r.w.lines.join(' '), 'Registration');
});

test('event_card puts a paper date tile with day and month in the band', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'event_card', photo: true, title: 'Spring War', qr: true });
  const L = P.layout(doc, ctxFor(true, 'Jo Smith', true), measure);
  const tile = L.items.find(i => i.kind === 'fill' && i.role === 'tile');
  assert.ok(tile);
  assert.equal(L.items.find(i => i.role === 'day').lines.join(''), '11–13');
  assert.equal(L.items.find(i => i.role === 'mon').lines.join(''), 'JUN');
  const title = L.items.find(i => i.role === 'title');
  assert.ok(title.box.x >= tile.x + tile.w - EPS, 'title to the tile\'s right');
});

test('a doc photo missing from the photo map is not placed', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: 'Spring War', qr: false });
  const L = P.layout(doc, ctxFor(false, '', false), measure);
  assert.equal(L.items.filter(i => i.kind === 'photo').length, 0);
  assert.deepEqual(L.photoRects, []);
});

test('keyline and mat borders', () => {
  const k = P.layout(docFor({ product: 'letter', orient: 'portrait', layout: 'type_only', title: 'Spring War', border: 'keyline' }), ctxFor(false, '', false), measure);
  const kb = k.items.find(i => i.kind === 'border');
  assert.equal(kb.style, 'keyline'); assert.equal(kb.lw, P.pt(1)); assert.equal(kb.inset, P.inch(0.25));
  const m = P.layout(docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: 'Spring War', border: 'mat' }), ctxFor(true, 'Jo Smith', false), measure);
  assert.equal(m.items.find(i => i.kind === 'border').style, 'mat');
  assert.ok(inside(m.photoRects[0], m.safe), 'the photo stays inside the mat');
});

test('words(L) lists the texts in reading order', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'photo_hero', photo: true, title: 'Spring War', qr: true });
  const L = P.layout(doc, ctxFor(true, 'Jo Smith', true), measure);
  const w = P.words(L);
  assert.ok(w.indexOf('Barony of') < w.indexOf('Spring War'));
  assert.ok(w.indexOf('Spring War') < w.indexOf('Site fee: $15'));
  assert.equal(w[w.length - 1], 'Photo: Jo Smith');
  assert.ok(w.includes(P.shortUrl(PAYLOAD)));
});

test('every text item carries the display-list fields', () => {
  const doc = docFor({ product: 'letter', orient: 'portrait', layout: 'event_card', photo: true, title: 'Spring War', qr: true, extras: true });
  const L = P.layout(doc, ctxFor(true, 'Jo Smith', true), measure);
  for (const t of L.items.filter(i => i.kind === 'text')) {
    for (const k of ['role', 'lines', 'px', 'lineH', 'align', 'x', 'top', 'box', 'ink', 'on', 'face', 'track', 'cut', 'edit']) assert.ok(k in t, t.role + ' ' + k);
    assert.ok(['title', 'body', 'caps'].includes(t.face));
  }
  assert.ok(L.floors.bodyPx > 0 && L.floors.titlePx > 0 && L.floors.creditPx > 0);
});

// ---- the poster and the filled page ----

test('the default table sign prints its whole title on every sheet, with a code and its address', () => {
  for (const product of ['letter', 'a4', 'tabloid', 'a3']) {
    const d = P.newDoc('table_sign', { level: 'park', product });
    d.qr = Object.assign(d.qr, { kind: 'url', url: PAYLOAD });
    const L = P.layout(d, ctxFor(false, '', true), allWide);
    const t = L.items.find(i => i.role === 'title');
    assert.equal(noWs(t.lines.join('')), 'AskusaboutAmtgard', product);
    assert.equal(L.cut.includes('title'), false);
  }
});

test('a cut title blocks the download', () => {
  const d = docFor({ product: 'letter', orient: 'landscape', layout: 'table_sign', title: TITLE_80 + ' ' + TITLE_80.slice(0, 38), qr: true });
  const ctx = ctxFor(false, '', true);
  const L = P.layout(d, ctx, allWide);
  assert.ok(L.cut.includes('title'));
  assert.equal(P.preflight(d, L, ctx).find(f => f.code === 'text_cut' && f.target === 'title').level, 'block');
});

test('the poster: the date is in the pill, not repeated below; a park day stands in for it', () => {
  const o = { product: 'letter', orient: 'portrait', layout: 'poster', title: 'Spring War', qr: true };
  const L = P.layout(docFor(o), ctxFor(false, '', true), measure);
  assert.match(L.items.find(i => i.role === 'pill').lines[0], /June 11–13, 2027/);
  assert.equal(L.items.filter(i => i.role === 'date').length, 0);
  const d = docFor(Object.assign({ extras: true }, o));
  d.when = { mode: 'auto', start: '', end: '' };
  const S = P.layout(d, ctxFor(false, '', true), measure);
  const on = d.schedule.filter(s => s.on);
  assert.equal(S.items.find(i => i.role === 'pill').lines[0], P.scheduleLine(on[0]));
  assert.equal(S.items.filter(i => i.role === 'schedule').length, on.length - 1);
});

test('the poster title is far larger than the old start size when there is room, and never breaks a word', () => {
  const L = P.layout(docFor({ product: 'letter', orient: 'portrait', layout: 'poster', title: 'Come fight with us', qr: true }), ctxFor(false, '', true), measure);
  const t = L.items.find(i => i.role === 'title');
  assert.ok(t.px > P.pt(80), String(t.px));
  assert.equal(t.lines.join(' '), 'Come fight with us');
});

test('beside a date tile the date line gives the weekdays only', () => {
  const L = P.layout(docFor({ product: 'letter', orient: 'portrait', layout: 'event_card', title: 'Spring War', qr: true }), ctxFor(false, '', true), measure);
  assert.equal(L.items.find(i => i.role === 'date').lines[0], 'Friday–Sunday');
  assert.ok(P.words(L).includes('11–13'), 'the alt text keeps the tile when the line has no date');
});

test('a pocket card prints the title, the days and the code only; without a code, the place too', () => {
  const o = { product: 'card_us', orient: 'landscape', layout: 'type_only', title: 'Spring War', extras: true };
  const roles = qr => new Set(P.layout(docFor(Object.assign({ qr }, o)), ctxFor(false, '', qr), measure).items.filter(i => i.kind === 'text').map(i => i.role));
  const withCode = roles(true), without = roles(false);
  for (const r of ['title', 'date']) assert.ok(withCode.has(r), r);
  for (const r of ['place', 'fee', 'claim', 'tagline', 'host', 'extra']) assert.ok(!withCode.has(r), r);
  assert.ok(without.has('place'));
});

test('a sign takes no photo, so it never carries one', () => {
  assert.equal(P.jobTakesPhoto('table_sign'), false);
  assert.equal(P.jobTakesPhoto('site_sign'), false);
  assert.equal(P.jobTakesPhoto('recruit'), true);
  assert.deepEqual(P.newDoc('table_sign', { level: 'park', photo: { PhotoId: 9 } }).photos, []);
});
