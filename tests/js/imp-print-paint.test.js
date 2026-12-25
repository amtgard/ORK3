const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/revised-frontend/script/imp/imp-print-core.js');
const Paint = require('../../orkui/template/revised-frontend/script/imp/imp-print-paint.js');

// ---- fixtures (as tests/js/imp-print-core.layout.test.js) ----

const narrow = (t, px) => String(t).length * px * 0.5;
const wide = (t, px) => String(t).length * px * 0.62;
const measure = (t, px, role) => (role === 'title' ? wide : narrow)(t, px);
const PAYLOAD = 'https://ork.amtgard.com/orkui/index.php?Route=Event/detail/12345';
const EPS = 1e-6;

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
  const job = o.job || (o.layout === 'table_sign' || o.layout === 'site_sign' ? o.layout : 'event_poster');
  return P.normalizeDoc({
    v: 1, job, product: o.product || 'letter', orient: o.orient || 'portrait', layout: o.layout || 'photo_hero',
    photos: o.photo ? [{ slot: 'hero', id: 9, fx: 0.5, fy: 0.4, zoom: 1 }] : [],
    text: {
      title: o.title || 'Spring War', cta: P.CTA.event,
      sign: { word: 'Registration', arrow: o.arrow || 'left' },
      claims: o.claims ? Object.keys(P.CLAIMS) : [],
      fee: { amount: 15, label: 'Site fee', symbol: '$' }
    },
    when: { mode: 'auto', start: '2027-06-11', end: '2027-06-13', startTime: '10:00', endTime: '17:00' },
    place: { name: 'Old Mill Park', address: '12 Mill Rd', city: 'Rivermoor', province: 'TX' },
    qr: { kind: o.qr ? 'url' : 'none', url: o.qr ? PAYLOAD : '', size: 'M', touched: true },
    style: Object.assign({ mono: !!o.mono, border: o.border || 'none' }, o.style || {})
  });
}
function ctxFor(o) {
  return {
    level: 'park',
    wordmark: { rank: 'Barony of', name: 'Rivermoor' },
    badge: { w: 600, h: 700 },
    photos: o.photo ? { 9: { Width: 4000, Height: 3000, Credit: o.credit || '', CreditRequired: o.credit ? 1 : 0 } } : {},
    qr: o.qr ? { q: fakeMatrix(41, 1), m: fakeMatrix(37, 2), payload: PAYLOAD } : null
  };
}
function layoutFor(o) {
  const doc = docFor(o);
  return { doc, L: P.layout(doc, ctxFor(o), measure) };
}

// A recording 2D context. Every call is {op, args, tag, fillStyle, font}; `tag`
// is the kind of the display-list item being painted (set by opts.trace).
function fakeCtx(o) {
  o = o || {};
  const calls = [];
  const items = [];
  const ctx = {
    calls, items, tag: null,
    fillStyle: '#000', strokeStyle: '#000', font: '10px sans-serif', textAlign: 'left', textBaseline: 'alphabetic',
    lineWidth: 1, lineCap: 'butt', lineJoin: 'miter', globalAlpha: 1,
    canvas: { width: o.width || 3000, height: o.height || 4000 },
    kinds() { return items.map(i => i.kind); }
  };
  const rec = op => function (...args) {
    calls.push({ op, args, tag: ctx.tag, fillStyle: ctx.fillStyle, strokeStyle: ctx.strokeStyle, font: ctx.font, lineWidth: ctx.lineWidth });
  };
  for (const op of ['fillRect', 'strokeRect', 'clearRect', 'drawImage', 'fillText', 'save', 'restore', 'clip', 'rect',
    'beginPath', 'closePath', 'moveTo', 'lineTo', 'arcTo', 'fill', 'stroke', 'setLineDash']) ctx[op] = rec(op);
  // Every glyph is half the font size wide; the size is read from the font string.
  ctx.measureText = function (t) {
    const m = /(\d+(?:\.\d+)?)px/.exec(ctx.font);
    return { width: String(t).length * (m ? +m[1] : 10) * 0.5 };
  };
  ctx.createLinearGradient = function (...args) {
    const g = { args, stops: [], addColorStop(at, c) { this.stops.push([at, c]); } };
    calls.push({ op: 'createLinearGradient', args, tag: ctx.tag });
    return g;
  };
  if (o.pixels) {
    ctx.getImageData = function (x, y, w, h) {
      calls.push({ op: 'getImageData', args: [x, y, w, h], tag: ctx.tag });
      const data = new Uint8ClampedArray(Math.max(0, w * h * 4));
      for (let i = 0; i < data.length; i += 4) { data[i] = 200; data[i + 1] = 40; data[i + 2] = 40; data[i + 3] = 255; }
      return { data, width: w, height: h };
    };
    ctx.putImageData = function (img, x, y) { calls.push({ op: 'putImageData', args: [img, x, y], tag: ctx.tag }); };
  }
  ctx.trace = function (item) { ctx.tag = item.kind; items.push(item); };
  return ctx;
}
function paintOpts(ctx, extra) { return Object.assign({ trace: ctx.trace }, extra || {}); }
const fakeImage = (w, h) => ({ naturalWidth: w, naturalHeight: h, width: w, height: h });
const isInt = v => v === Math.round(v);

// ---- QR ----

test('QR modules are fillRect runs at integer pixel positions, never a scaled bitmap', () => {
  const { L } = layoutFor({ qr: true });
  assert.ok(L.qr && L.qr.runs.length > 0, 'the layout placed a QR code with runs');
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 0.37, view: L.geom.trim, qr: 'draw' }));
  const inQr = ctx.calls.filter(c => c.op === 'fillRect' && c.tag === 'qr');
  const modules = inQr.filter(c => c.fillStyle === L.qr.dark);
  assert.ok(modules.length > 0, 'modules drawn');
  assert.ok(modules.length <= L.qr.runs.length);
  for (const c of inQr) for (const v of c.args) assert.equal(v, Math.round(v), 'integer pixel ' + v);
  assert.equal(ctx.calls.filter(c => c.op === 'drawImage').length, 0);
});

test('QR modules tile with no gaps: adjacent runs share their pixel edge', () => {
  const { L } = layoutFor({ qr: true });
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 0.37, view: L.geom.trim, qr: 'draw' }));
  const modules = ctx.calls.filter(c => c.op === 'fillRect' && c.tag === 'qr' && c.fillStyle === L.qr.dark);
  // Rows are consecutive: every module row's bottom is the next row's top.
  const tops = [...new Set(modules.map(c => c.args[1]))].sort((a, b) => a - b);
  const bottoms = new Set(modules.map(c => c.args[1] + c.args[3]));
  assert.ok(tops.length > 1);
  for (let i = 1; i < tops.length; i++) assert.ok(bottoms.has(tops[i]), 'row ' + i + ' starts where a row ends');
  // A module is never zero or negative in size.
  for (const c of modules) { assert.ok(c.args[2] > 0); assert.ok(c.args[3] > 0); }
});

test('qr: plate draws only the plate', () => {
  const { L } = layoutFor({ qr: true });
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 0.37, view: L.geom.trim, qr: 'plate' }));
  const inQr = ctx.calls.filter(c => c.op === 'fillRect' && c.tag === 'qr');
  assert.equal(inQr.length, 1, 'one fillRect: the plate');
  assert.equal(inQr[0].fillStyle, L.qr.plate);
  assert.equal(inQr.filter(c => c.fillStyle === L.qr.dark).length, 0, 'no modules');
});

test('a pending QR (no matrix yet) draws an empty plate', () => {
  const doc = docFor({ qr: true });
  const L = P.layout(doc, Object.assign(ctxFor({}), { qr: null }), measure);
  assert.ok(L.qr && L.qr.pending);
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 0.5, qr: 'draw' }));
  assert.equal(ctx.calls.filter(c => c.op === 'fillRect' && c.tag === 'qr').length, 1);
});

// ---- order, strips, view ----

test('items are painted in display-list order', () => {
  const { L } = layoutFor({ photo: true, credit: 'Jo Smith', qr: true, claims: true, border: 'keyline' });
  const ctx = fakeCtx();
  Paint.paint(ctx, L, { photo: fakeImage(1600, 1200), photoScale: 0.4, badge: fakeImage(300, 350) }, paintOpts(ctx, { scale: 0.25, qr: 'draw' }));
  assert.deepEqual(ctx.kinds(), L.items.map(i => i.kind));
  for (const k of ['fill', 'photo', 'badge', 'text', 'qr', 'border']) assert.ok(ctx.kinds().includes(k), k);
});

test('a clip strip paints only items that meet it', () => {
  const { L } = layoutFor({ photo: true, credit: 'Jo Smith', qr: true });
  const scale = 0.5;
  const ctx = fakeCtx();
  Paint.paint(ctx, L, { photo: fakeImage(1600, 1200) }, paintOpts(ctx, { scale, view: L.geom.trim, clip: { y: 0, h: 100 }, qr: 'draw' }));
  // The canvas is clipped to the strip.
  const r = ctx.calls.find(c => c.op === 'rect');
  assert.ok(r, 'a clip rect');
  assert.equal(r.args[1], 0);
  assert.equal(r.args[3], 100 * scale);
  assert.ok(ctx.calls.some(c => c.op === 'clip'));
  // Only items that meet the strip are painted: the photo is at the top, the band's text is not.
  assert.ok(ctx.kinds().includes('photo'));
  assert.ok(ctx.items.length < L.items.length, 'items below the strip are skipped');
  for (const it of ctx.items) {
    // Text counts INK_OVERFLOW px of ink past its box on each side.
    const m = it.kind === 'text' ? Paint.INK_OVERFLOW * it.px : 0;
    const y0 = it.kind === 'text' ? it.box.y : it.y, h = it.kind === 'text' ? it.box.h : (it.kind === 'qr' ? it.size : it.h);
    if (it.kind === 'border' || it.kind === 'rule') continue;
    assert.ok(y0 - m < 100 && y0 + h + m > 0, it.kind + ' meets the strip');
  }
  // A text line is drawn only when its glyphs could reach the strip: its top
  // is less than INK_OVERFLOW px below the strip's foot.
  for (const c of ctx.calls.filter(c => c.op === 'fillText')) {
    const px = +/(\d+(?:\.\d+)?)px/.exec(c.font)[1] / scale;
    const top = c.args[2] / scale - 0.92 * px;
    assert.ok(top < 100 + Paint.INK_OVERFLOW * px + 1e-6, 'no text wholly below the strip');
  }
});

// One 100px line of a script face at top 200 (box 200..320), anchored at x 0.
function oneLine(o) {
  o = o || {};
  const px = 100;
  return {
    trim: { w: 1000, h: 1000 }, bleed: 0,
    items: [{ kind: 'text', lines: ['Spring'], px, lineH: o.lineH || px * 1.14, top: 200, x: 0, align: 'left', face: 'title',
      box: { x: 0, y: 200, w: 800, h: o.boxH || 120 } }]
  };
}
const texts = ctx => ctx.calls.filter(c => c.op === 'fillText');

test('a strip that starts in a line\'s descender band still paints that line', () => {
  // The strip starts 1.25 px below the line top: past the 1.2 px line box and
  // the item's box, but a script face's descenders reach that far.
  const L = oneLine();
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1, clip: { y: 200 + 125, h: 100 } }));
  assert.deepEqual(ctx.kinds(), ['text'], 'the item is not culled');
  assert.equal(texts(ctx).length, 1, 'the line is drawn (the canvas clip cuts it)');
});

test('a strip that ends just above a line top still paints the line\'s swash ascenders', () => {
  const L = oneLine();
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1, clip: { y: 50, h: 100 } })); // ends 0.5 px above the top
  assert.equal(texts(ctx).length, 1);
});

test('a strip well clear of a line still skips it', () => {
  const below = fakeCtx();
  Paint.paint(below, oneLine(), {}, paintOpts(below, { scale: 1, clip: { y: 200 + 120 + 60 + 1, h: 100 } }));
  assert.equal(texts(below).length, 0, 'beyond the ink below');
  const above = fakeCtx();
  Paint.paint(above, oneLine(), {}, paintOpts(above, { scale: 1, clip: { y: 0, h: 200 - 60 - 1 } }));
  assert.equal(texts(above).length, 0, 'beyond the ink above');
});

test('per-line culling widens each line, not only the item', () => {
  // Two lines in one tall box: a strip in the first line's descender band
  // paints it (and not the second line, whose top is further down).
  const L = oneLine({ lineH: 300, boxH: 420 });
  L.items[0].lines = ['Spring', 'War'];
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1, clip: { y: 200 + 125, h: 100 } }));
  assert.deepEqual(texts(ctx).map(c => c.args[0]), ['Spring']);
});

// ---- photo refs and forDoc ----

test('forDoc fills photos, look and style from the doc and keeps what the caller set', () => {
  const doc = docFor({ photo: true, style: { look: { kind: 'bw', strength: 1 } } });
  const img = fakeImage(10, 10);
  const r = Paint.forDoc(doc, { photo: img }, { scale: 2 });
  assert.equal(r.assets.photo, img);
  assert.equal(r.assets.photos, doc.photos);
  assert.equal(r.assets.look, doc.style.look);
  assert.equal(r.opts.style, doc.style);
  assert.equal(r.opts.scale, 2);
  const mine = { font: 'x' }, own = [{ fx: 0.1 }];
  const k = Paint.forDoc(doc, { photos: own, look: null }, { style: mine });
  assert.equal(k.assets.photos, own);
  assert.equal(k.assets.look, null);
  assert.equal(k.opts.style, mine);
});

test('focus and zoom on the photo item win over assets.photos', () => {
  const { doc, L } = layoutFor({ photo: true });
  const ph = L.items.find(i => i.kind === 'photo');
  const img = fakeImage(1600, 1200);
  const want = P.photoCrop({ Width: 1600, Height: 1200 }, { fx: 0.1, fy: 0.9, zoom: 2 }, { w: ph.w, h: ph.h });
  const L2 = Object.assign({}, L, { items: L.items.map(i => i === ph ? Object.assign({}, i, { fx: 0.1, fy: 0.9, zoom: 2 }) : i) });
  const ctx = fakeCtx();
  Paint.paint(ctx, L2, { photo: img, photos: doc.photos }, paintOpts(ctx, { scale: 1 }));
  const di = ctx.calls.find(c => c.op === 'drawImage');
  assert.deepEqual(di.args.slice(1, 5), [want.x, want.y, want.w, want.h]);
});

test('a strip of a lower region maps layout y through the view', () => {
  const { L } = layoutFor({ photo: true, credit: 'Jo Smith', qr: true });
  const ctx = fakeCtx();
  const strip = { y: L.qr.y, h: L.qr.size };
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1, view: { x: 0, y: strip.y, w: L.trim.w, h: strip.h }, clip: strip, qr: 'draw' }));
  assert.ok(ctx.kinds().includes('qr'));
  const plate = ctx.calls.find(c => c.op === 'fillRect' && c.tag === 'qr');
  assert.equal(plate.args[1], 0, 'the plate starts at the strip top');
  assert.equal(plate.args[0], L.qr.x);
});

// ---- photo, look, mono ----

test('the photo is drawn from photoCrop() into its rectangle', () => {
  const { doc, L } = layoutFor({ photo: true, credit: 'Jo Smith' });
  const ph = L.items.find(i => i.kind === 'photo');
  const img = fakeImage(1600, 1200);
  const ctx = fakeCtx();
  const scale = 0.3;
  Paint.paint(ctx, L, { photo: img, photoScale: 0.4, photos: doc.photos }, paintOpts(ctx, { scale, qr: 'draw' }));
  const di = ctx.calls.filter(c => c.op === 'drawImage');
  assert.equal(di.length, 1);
  const crop = P.photoCrop({ Width: 1600, Height: 1200 }, doc.photos[0], ph);
  const a = di[0].args;
  assert.equal(a[0], img);
  for (const [i, v] of [crop.x, crop.y, crop.w, crop.h].entries()) assert.ok(Math.abs(a[1 + i] - v) < 1e-6, 'source ' + i);
  for (const [i, v] of [ph.x * scale, ph.y * scale, ph.w * scale, ph.h * scale].entries()) assert.ok(Math.abs(a[5 + i] - v) < 1e-6, 'dest ' + i);
});

test('a photo that has not loaded paints a placeholder, not an image', () => {
  const { L } = layoutFor({ photo: true });
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 0.3 }));
  assert.equal(ctx.calls.filter(c => c.op === 'drawImage').length, 0);
  assert.equal(ctx.calls.filter(c => c.op === 'fillRect' && c.tag === 'photo').length, 1);
});

test('look: true applies the look to the photo rectangle only', () => {
  const { doc, L } = layoutFor({ photo: true });
  const ph = L.items.find(i => i.kind === 'photo');
  const ctx = fakeCtx({ pixels: true });
  const scale = 0.1;
  Paint.paint(ctx, L, { photo: fakeImage(1600, 1200), photos: doc.photos, look: { kind: 'bw', strength: 1 } }, paintOpts(ctx, { scale, look: true }));
  const g = ctx.calls.filter(c => c.op === 'getImageData');
  assert.equal(g.length, 1);
  assert.equal(g[0].tag, 'photo');
  const [x, y, w, h] = g[0].args;
  // Inside the canvas and within a pixel of the photo rectangle.
  assert.ok(x >= 0 && y >= 0);
  assert.ok(Math.abs(y + h - (ph.y + ph.h) * scale) <= 1, 'bottom edge');
  assert.ok(w <= ctx.canvas.width && h > 0);
  assert.equal(ctx.calls.filter(c => c.op === 'putImageData').length, 1);
});

test('look: false never reads pixels; a neutral look is skipped too', () => {
  const { doc, L } = layoutFor({ photo: true });
  for (const opts of [{ look: false }, { look: true }]) {
    const ctx = fakeCtx({ pixels: true });
    Paint.paint(ctx, L, { photo: fakeImage(1600, 1200), photos: doc.photos, look: { kind: 'none', strength: 1 } }, paintOpts(ctx, Object.assign({ scale: 0.1 }, opts)));
    assert.equal(ctx.calls.filter(c => c.op === 'getImageData').length, 0);
  }
});

test('mono turns the photo black and white even when the preview passes look: false', () => {
  const { doc, L } = layoutFor({ photo: true, mono: true });
  assert.equal(L.mono, true);
  const ctx = fakeCtx({ pixels: true });
  let painted = null;
  ctx.putImageData = function (img) { painted = img; };
  Paint.paint(ctx, L, { photo: fakeImage(1600, 1200), photos: doc.photos }, paintOpts(ctx, { scale: 0.1, look: false }));
  assert.ok(painted, 'pixels written back');
  const d = painted.data;
  assert.equal(d[0], d[1]);
  assert.equal(d[1], d[2]);
});

// ---- text ----

test('text is drawn line by line at the item anchor, in canvas pixels', () => {
  const { L } = layoutFor({ photo: false, layout: 'type_only', job: 'recruit' });
  const title = L.items.find(i => i.kind === 'text' && i.role === 'title');
  const ctx = fakeCtx();
  const scale = 0.5;
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale }));
  const ft = ctx.calls.filter(c => c.op === 'fillText' && c.args[0] === title.lines[0]);
  assert.equal(ft.length, 1);
  assert.ok(Math.abs(ft[0].args[1] - title.x * scale) < 1e-6);
  assert.ok(ft[0].args[2] > title.box.y * scale && ft[0].args[2] < (title.box.y + title.box.h) * scale, 'baseline inside the box');
  assert.equal(ft[0].fillStyle, title.ink);
  assert.ok(ft[0].font.includes((title.px * scale) + 'px'), ft[0].font);
});

test('tracked caps are set glyph by glyph and stay inside their box', () => {
  const { L } = layoutFor({ photo: false, layout: 'type_only', job: 'recruit' });
  const rank = L.items.find(i => i.kind === 'text' && i.role === 'rank');
  assert.ok(rank && rank.track > 0, 'a tracked rank line');
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1 }));
  const glyphs = ctx.calls.filter(c => c.op === 'fillText' && c.tag === 'text' && /700 /.test(c.font) && c.args[0].length === 1);
  const want = rank.lines.join('').length;
  assert.ok(glyphs.length >= want, 'one fillText per glyph');
  const xs = glyphs.slice(0, want).map(c => c.args[1]);
  assert.ok(xs[0] >= rank.box.x - EPS);
  assert.ok(xs[xs.length - 1] <= rank.box.x + rank.box.w + EPS);
});

test('the credit is set in the body face at its credit weight', () => {
  const { L } = layoutFor({ photo: true, credit: 'Jo Smith' });
  const cr = L.items.find(i => i.kind === 'text' && i.role === 'credit');
  assert.ok(cr);
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1, style: { font: 'cinzel', bodyFont: 'open-sans' } }));
  const ft = ctx.calls.find(c => c.op === 'fillText' && c.args[0] === cr.lines[0]);
  assert.ok(/^600 /.test(ft.font), ft.font);
  const title = L.items.find(i => i.kind === 'text' && i.role === 'title');
  const tt = ctx.calls.find(c => c.op === 'fillText' && c.args[0] === title.lines[0]);
  assert.ok(tt.font.includes('Imp Cinzel'), tt.font);
});

// ---- the other kinds ----

test('fills: one stop is a flat color; two stops a gradient along the CSS angle', () => {
  const { L } = layoutFor({ photo: true, style: { fill: { mode: 'custom', stops: ['#14285a', '#8a1c1c'], angle: 90 } } });
  const band = L.items.find(i => i.kind === 'fill' && i.role === 'band');
  assert.equal(band.stops.length, 2);
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1 }));
  const g = ctx.calls.find(c => c.op === 'createLinearGradient');
  assert.ok(g, 'a gradient');
  const [x0, y0, x1, y1] = g.args;
  assert.ok(Math.abs(y0 - y1) < 1e-6, '90deg runs left to right');
  assert.ok(x1 > x0);
  const paper = ctx.calls.find(c => c.op === 'fillRect' && c.fillStyle === '#ffffff');
  assert.ok(paper, 'paper is a flat fill');
});

test('site sign: the arrow is a filled vector path', () => {
  const { L } = layoutFor({ layout: 'site_sign', orient: 'landscape', arrow: 'up_right' });
  const ar = L.items.find(i => i.kind === 'arrow');
  assert.ok(ar);
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 0.5 }));
  const mine = ctx.calls.filter(c => c.tag === 'arrow');
  assert.ok(mine.some(c => c.op === 'fill'));
  const pts = mine.filter(c => c.op === 'moveTo' || c.op === 'lineTo');
  assert.ok(pts.length >= 7);
  for (const p of pts) {
    assert.ok(p.args[0] >= ar.x * 0.5 - EPS && p.args[0] <= (ar.x + ar.w) * 0.5 + EPS, 'x inside the arrow box');
    assert.ok(p.args[1] >= ar.y * 0.5 - EPS && p.args[1] <= (ar.y + ar.h) * 0.5 + EPS, 'y inside the arrow box');
  }
  assert.equal(mine.find(c => c.op === 'fill').fillStyle, ar.color);
});

test('keyline border strokes the safe box; chips are stroked outlines', () => {
  const { L } = layoutFor({ layout: 'type_only', job: 'recruit', border: 'keyline', claims: true });
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1 }));
  const b = L.items.find(i => i.kind === 'border');
  const sr = ctx.calls.find(c => c.op === 'strokeRect' && c.tag === 'border');
  assert.deepEqual(sr.args, [b.inset, b.inset, L.trim.w - 2 * b.inset, L.trim.h - 2 * b.inset]);
  assert.ok(L.items.some(i => i.kind === 'chip'), 'the layout has claim chips');
  assert.ok(ctx.calls.some(c => c.tag === 'chip' && c.op === 'stroke'));
});

test('mat border covers everything outside the safe box with paper', () => {
  const { L } = layoutFor({ photo: true, border: 'mat' });
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1 }));
  const mats = ctx.calls.filter(c => c.op === 'fillRect' && c.tag === 'border');
  assert.equal(mats.length, 4);
  const area = mats.reduce((s, c) => s + c.args[2] * c.args[3], 0);
  const B = L.bleed, S = L.safe;
  assert.ok(Math.abs(area - ((L.trim.w + 2 * B) * (L.trim.h + 2 * B) - S.w * S.h)) < 1e-3);
});

test('a badge keeps its aspect inside its box; nothing is drawn without the image', () => {
  const { L } = layoutFor({ photo: true });
  const bi = L.items.find(i => i.kind === 'badge');
  assert.ok(bi);
  const ctx = fakeCtx();
  Paint.paint(ctx, L, { badge: fakeImage(300, 600) }, paintOpts(ctx, { scale: 1 }));
  const d = ctx.calls.find(c => c.op === 'drawImage' && c.tag === 'badge');
  const [, x, y, w, h] = d.args;
  assert.ok(Math.abs(w / h - 0.5) < 1e-6, 'aspect kept');
  assert.ok(x >= bi.x - EPS && y >= bi.y - EPS && x + w <= bi.x + bi.w + EPS && y + h <= bi.y + bi.h + EPS);
  const ctx2 = fakeCtx();
  Paint.paint(ctx2, L, {}, paintOpts(ctx2, { scale: 1 }));
  assert.equal(ctx2.calls.filter(c => c.tag === 'badge' && c.op === 'drawImage').length, 0);
});

test('guides draw the trim and safe boxes after everything else', () => {
  const { L } = layoutFor({ photo: true });
  const ctx = fakeCtx();
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1, guides: true }));
  const last = ctx.calls.filter(c => c.op === 'strokeRect').slice(-2).map(c => c.args);
  assert.deepEqual(last[0], [0, 0, L.trim.w, L.trim.h]);
  assert.deepEqual(last[1], [L.safe.x, L.safe.y, L.safe.w, L.safe.h]);
});

// ---- measurer ----

test('measurer: title, body, credit and tracked caps', () => {
  const ctx = fakeCtx();
  const m = Paint.measurer(ctx, { font: 'cinzel', bodyFont: 'open-sans' });
  assert.equal(m('abcd', 20, 'title'), 4 * 20 * 0.5);
  assert.ok(ctx.font.includes('Imp Cinzel'));
  m('abcd', 20, 'credit');
  assert.ok(/^600 20px "Open Sans"/.test(ctx.font), ctx.font);
  m('abcd', 20, 'body');
  assert.ok(/^700 20px "Open Sans"/.test(ctx.font), ctx.font);
  // Caps: glyph widths plus the tracking the painter sets between glyphs.
  const w = m('ABCD', 20, 'caps');
  assert.ok(Math.abs(w - (4 * 10 + 3 * Paint.CAPS_TRACK * 20)) < 1e-9);
  assert.equal(m('', 20, 'caps'), 0);
});

test('a layout measured by measurer() keeps tracked caps inside their box when painted', () => {
  const ctx = fakeCtx();
  const doc = docFor({ layout: 'type_only', job: 'recruit' });
  const L = P.layout(doc, ctxFor({}), Paint.measurer(ctx, doc.style));
  const rank = L.items.find(i => i.role === 'rank');
  Paint.paint(ctx, L, {}, paintOpts(ctx, { scale: 1, style: doc.style }));
  const glyphs = ctx.calls.filter(c => c.op === 'fillText' && /^700 /.test(c.font) && c.args[0].length === 1).slice(0, rank.lines[0].length);
  const last = glyphs[glyphs.length - 1];
  assert.ok(last.args[1] + ctx.measureText(last.args[0]).width <= rank.box.x + rank.box.w + 1e-6);
});

// ---- hit ----

test('hit returns the topmost editable item at a point, or null on paper', () => {
  const { L } = layoutFor({ photo: true, qr: true });
  const title = L.items.find(i => i.kind === 'text' && i.role === 'title');
  assert.equal(Paint.hit(L, title.box.x + 5, title.box.y + 5).role, 'title');
  assert.equal(Paint.hit(L, -50, -50), null);
  assert.equal(Paint.hit(L, L.qr.x + 3, L.qr.y + 3), L.qr);
  const ph = L.items.find(i => i.kind === 'photo');
  assert.equal(Paint.hit(L, ph.x + ph.w / 2, ph.y + ph.h / 2).kind, 'photo');
  assert.equal(Paint.hit(null, 0, 0), null);
});

// ---- thumb ----

test('thumb fits the page in the canvas and draws the QR as a plate', () => {
  const doc = docFor({ photo: true, qr: true });
  const ctx = fakeCtx({ width: 200, height: 200 });
  const canvas = { width: 200, height: 200, getContext: () => ctx };
  const L = Paint.thumb(canvas, doc, ctxFor({ photo: true, qr: true }), { photo: fakeImage(400, 300) });
  assert.ok(L && L.items.length);
  assert.ok(ctx.calls.some(c => c.op === 'clearRect'));
  const s = Math.min(200 / L.trim.w, 200 / L.trim.h);
  const r = ctx.calls.find(c => c.op === 'rect');
  assert.ok(Math.abs(r.args[2] - L.trim.w * s) < 1e-6 && Math.abs(r.args[3] - L.trim.h * s) < 1e-6, 'clipped to the trim');
  assert.ok(Math.abs(r.args[0] + r.args[2] / 2 - 100) < 1e-6, 'centred');
  assert.ok(ctx.calls.some(c => c.op === 'drawImage'));
  // No QR modules: everything painted inside the QR plate is the plate itself.
  const qrMods = ctx.calls.filter(c => c.op === 'fillRect' && c.fillStyle === L.qr.dark && c.args[2] < 10);
  assert.equal(qrMods.length, 0);
});

// ---- "See it photocopied" (PS-22, Task 73) ----

const hexRgb = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
function pixelsOf(colors) {
  const d = new Uint8ClampedArray(colors.length * 4);
  colors.forEach((h, i) => { const [r, g, b] = hexRgb(h); d.set([r, g, b, 255], i * 4); });
  return d;
}

test('photocopy: the painted page turns into stepped gray, the way a black-and-white copier prints it', () => {
  const { doc, L } = layoutFor({ photo: true, qr: true });
  const ctx = fakeCtx({ pixels: true, width: 300, height: 400 });
  const written = [];
  ctx.putImageData = function (img, x, y) { written.push({ img, x, y }); ctx.calls.push({ op: 'putImageData', args: [img, x, y] }); };
  const scale = 0.1;
  Paint.paint(ctx, L, { photo: fakeImage(1600, 1200), photos: doc.photos }, paintOpts(ctx, { scale, view: { x: 0, y: 0, w: L.trim.w, h: L.trim.h }, look: false, photocopy: true }));
  const reads = ctx.calls.filter(c => c.op === 'getImageData');
  assert.equal(reads.length, 1, 'one read of the whole page, after every item');
  assert.deepEqual(reads[0].args, [0, 0, Math.round(L.trim.w * scale), Math.round(L.trim.h * scale)]);
  const last = ctx.calls.map(c => c.op).lastIndexOf('putImageData');
  assert.ok(last > ctx.calls.map(c => c.op).lastIndexOf('fillRect'), 'the copy pass runs after the items are painted');
  const d = written[written.length - 1].img.data;
  const levels = new Set(Paint.COPY_LEVELS);
  for (let i = 0; i < d.length; i += 4) {
    assert.ok(d[i] === d[i + 1] && d[i + 1] === d[i + 2], 'gray');
    assert.ok(levels.has(d[i]), 'one of the copier steps: ' + d[i]);
    assert.equal(d[i + 3], 255, 'alpha kept');
  }
});

test('photocopy in a strip only touches the strip, and is off unless asked for', () => {
  const { doc, L } = layoutFor({ photo: true });
  const ctx = fakeCtx({ pixels: true, width: 300, height: 400 });
  Paint.paint(ctx, L, { photo: fakeImage(1600, 1200), photos: doc.photos }, paintOpts(ctx, { scale: 0.1, view: { x: 0, y: 1000, w: L.trim.w, h: 500 }, clip: { y: 1000, h: 500 }, look: false, photocopy: true }));
  const r = ctx.calls.filter(c => c.op === 'getImageData');
  assert.deepEqual(r[r.length - 1].args, [0, 0, Math.round(L.trim.w * 0.1), 50]);
  const off = fakeCtx({ pixels: true });
  Paint.paint(off, L, { photo: fakeImage(1600, 1200), photos: doc.photos }, paintOpts(off, { scale: 0.1, look: false }));
  assert.equal(off.calls.filter(c => c.op === 'getImageData').length, 0);
});

test('photocopyData: paper stays white, ink stays black, light colours drop out and red on blue turns gray on gray', () => {
  const d = pixelsOf(['#ffffff', '#111111', '#ffff99', '#c00000', '#003399']);
  Paint.photocopyData(d);
  const g = [0, 4, 8, 12, 16].map(i => d[i]);
  assert.equal(g[0], 255);
  assert.equal(g[1], 17);
  assert.equal(g[2], 255, 'pale yellow drops out like paper');
  assert.equal(g[3], g[4], 'red and blue copy to the same gray');
  // A ramp copies to at most four steps.
  const ramp = new Uint8ClampedArray(256 * 4);
  for (let v = 0; v < 256; v++) ramp.set([v, v, v, 255], v * 4);
  Paint.photocopyData(ramp);
  const seen = new Set();
  for (let i = 0; i < ramp.length; i += 4) seen.add(ramp[i]);
  assert.deepEqual([...seen].sort((a, b) => a - b), Paint.COPY_LEVELS.slice().sort((a, b) => a - b));
});

test('the preview and the photocopy check agree on every colour', () => {
  for (const h of ['#ffffff', '#111111', '#14285a', '#f39c12', '#c0392b', '#808080', '#2e7d32', '#ffeb3b']) {
    const d = pixelsOf([h]);
    Paint.photocopyData(d);
    assert.equal(d[0], Math.round(17 + P.copyGray(h) * 238), h);
  }
  assert.equal(P.copyGray('#ffffff'), 1);
  assert.equal(P.copyGray('#111111'), 0);
  assert.equal(P.copyGray('not a colour'), null);
});

function textL(items, extra) {
  return Object.assign({ items: items.map((t) => Object.assign({ kind: 'text', lines: ['x'], box: { x: 0, y: 0, w: 10, h: 10 } }, t)), mono: false }, extra || {});
}
test('photocopyFindings: text that turns gray on gray on a copy, once per field', () => {
  const f = P.photocopyFindings(textL([
    { role: 'title', ink: '#ffffff', on: '#f39c12' },          // white on orange: a light gray on white
    { role: 'date', ink: '#c00000', on: '#003399' },           // red on blue: one gray
    { role: 'time', ink: '#c00000', on: '#003399' },           // the same pair: its own field
    { role: 'day', ink: '#c00000', on: '#003399' },            // 'date' again: listed once
    { role: 'place', ink: '#111111', on: '#ffffff' },          // fine
    { role: 'cta', ink: '#ffffff', on: '#14285a' }             // fine: navy copies black
  ]));
  assert.deepEqual(f.map(x => x.code), ['copy_text_faint', 'copy_text_faint', 'copy_text_faint']);
  assert.deepEqual(f.map(x => x.target), ['title', 'date', 'time']);
  assert.equal(f[0].message, 'On a black-and-white copy the title turns gray on gray. A darker or lighter color keeps it readable.');
  assert.deepEqual(Object.keys(f[0]).sort(), ['code', 'message', 'target']);
});

test('photocopyFindings: a real layout on navy copies cleanly; Photocopy-friendly always does', () => {
  const { L } = layoutFor({ photo: true, credit: 'Jo Smith', qr: true, claims: true });
  assert.deepEqual(P.photocopyFindings(L), []);
  const orange = layoutFor({ photo: true, credit: 'Jo Smith', qr: true, style: { fill: { mode: 'solid', stops: ['#f39c12'], angle: 0 } } }).L;
  const mono = layoutFor({ photo: true, credit: 'Jo Smith', qr: true, mono: true, style: { fill: { mode: 'solid', stops: ['#f39c12'], angle: 0 } } }).L;
  assert.deepEqual(P.photocopyFindings(mono), []);
  assert.deepEqual(P.photocopyFindings(null), []);
  assert.ok(Array.isArray(P.photocopyFindings(orange)));
});
