// The artwork of a flyer: shapes, cut edges, patterns, white paper and "Surprise
// me", over every size, layout and choice.
const test = require('node:test');
const assert = require('node:assert/strict');
const DIR = '../../orkui/template/revised-frontend/script/imp/';
const C = require(DIR + 'imp-core.js');
const P = require(DIR + 'imp-print-core.js');
const Paint = require(DIR + 'imp-print-paint.js');

const measure = (t, px, role) => String(t).length * px * (role === 'title' ? 0.62 : 0.5);
const PHOTOS = {};
for (let i = 1; i <= 6; i++) PHOTOS[i] = { Width: 6000, Height: 4000, Credit: 'Ann', CreditRequired: 1 };
const CTX = { photos: PHOTOS, badge: { w: 100, h: 100 }, wordmark: { rank: 'Barony of', name: "Angler's Rift" } };
const mk = (layout, n, style, more) => P.normalizeDoc(Object.assign({
  job: 'event_poster', product: 'letter', orient: 'portrait', layout, photos: Array.from({ length: n }, (_, i) => ({ id: i + 1 })), style,
  text: { title: 'Spring War', tagline: 'Three days of battle' }, when: { start: '2027-06-11' }, place: { name: 'Old Mill Park' }, qr: { kind: 'none', touched: true }
}, more || {}));
const lay = d => P.layout(d, CTX, measure);
const of = (L, kind) => L.items.filter(i => i.kind === kind);
const inside = (a, b) => a.x >= b.x - 1 && a.y >= b.y - 1 && a.x + a.w <= b.x + b.w + 1 && a.y + a.h <= b.y + b.h + 1;
const meets = (a, b) => a.x < b.x + b.w - 1 && b.x < a.x + a.w - 1 && a.y < b.y + b.h - 1 && b.y < a.y + a.h - 1;

test('a saved flyer without the new choices looks as it did', () => {
  const d = mk('poster', 1, {});
  assert.deepEqual([d.style.shape, d.style.edge, d.style.pattern, d.style.ground], ['shield', '', 'none', 'color']);
  assert.equal(P.artFor(d).edge, 'battlements');
  assert.ok(of(lay(d), 'fill').some(i => i.role === 'merlon'));
  assert.equal(P.artFor(mk('photo_hero', 1, {})).edge, 'straight');
  assert.equal(of(lay(mk('photo_hero', 1, {})), 'edge').length, 0);
  const odd = mk('photo_hero', 1, { shape: 'star', edge: 'zigzag', pattern: 'x', ground: 'red' }).style;
  assert.deepEqual([odd.shape, odd.edge, odd.pattern, odd.ground], ['shield', '', 'none', 'color']);
});

test('every shape keeps its proportions, off the words and inside the cut, on every paper', () => {
  for (const product of ['letter', 'a3', 'quarter_letter', 'a6']) for (const orient of P.PRODUCTS[product].orients) for (const s of C.SHAPES) for (const n of [0, 1]) {
    const id = [product, orient, s.key, n].join(' '), L = lay(mk('photo_shape', n, { shape: s.key }, { product, orient }));
    const art = of(L, n ? 'photo' : 'shape')[0];
    assert.ok(Math.abs(art.w / art.h - s.w / s.h) < 0.01, id);
    assert.ok(inside(art, L.safe), id + ' in the safe area');
    of(L, 'text').forEach(t => assert.ok(!meets(t.box, art), id + ': ' + t.role + ' on the shape'));
    assert.ok(of(L, 'text').some(t => t.role === 'name'), id + ' names the group');
    assert.equal(of(L, 'badge').length, 1, id);
  }
});

test('a cut edge stays between the photo and the words, both ways round', () => {
  for (const layout of ['photo_hero', 'event_card', 'photo_grid', 'poster']) for (const orient of ['portrait', 'landscape']) for (const { key } of P.EDGES) {
    const L = lay(mk(layout, layout === 'photo_grid' ? 3 : 1, { edge: key }, { orient })), e = of(L, 'edge')[0], id = [layout, orient, key].join(' ');
    if (key === 'straight' || (layout === 'poster' && key === 'battlements')) { assert.equal(e, undefined, id); continue; }
    of(L, 'text').forEach(t => assert.ok(inside(t.box, e.box) || !meets(t.box, e), id + ': ' + t.role + ' on the edge'));
  }
});

test('patterns: on color only, never on a copy, a card or white paper, and clear of the words', () => {
  const has = (d) => of(lay(d), 'pattern').length === 1;
  for (const { key } of C.PATTERNS.slice(1)) {
    const L = lay(mk('photo_shape', 1, { pattern: key })), p = of(L, 'pattern')[0];
    assert.equal(p.look, key);
    of(L, 'text').forEach(t => assert.ok(p.busy.some(b => Math.abs(b.x + p.x - t.box.x) < 1 && Math.abs(b.y + p.y - t.box.y) < 1), key + ' ' + t.role));
    assert.ok(L.items.indexOf(p) < L.items.indexOf(of(L, 'text')[0]), 'under the words');
  }
  for (const [layout, n, style, more, want] of [
    ['photo_hero', 1, {}, {}, true], ['poster', 0, {}, {}, true], ['poster', 1, {}, {}, false], ['photo_hero', 1, { mono: true }, {}, false],
    ['photo_shape', 1, { ground: 'paper' }, {}, false], ['photo_hero', 1, {}, { product: 'card_us', orient: 'landscape' }, false]
  ]) {
    const d = mk(layout, n, Object.assign({ pattern: 'rays' }, style), more);
    assert.equal(has(d), want, layout + JSON.stringify([n, style, more]));
    assert.equal(P.artFor(d).pattern, want, 'offered only where it shows');
  }
});

test('white paper takes the color away from behind the words', () => {
  for (const layout of ['photo_hero', 'event_card', 'photo_ends', 'photo_shape', 'photo_banners']) {
    const n = P.isMulti(layout) ? 3 : 1, L = lay(mk(layout, n, { ground: 'paper' }));
    of(L, 'text').forEach(t => assert.equal(t.on, '#ffffff', layout + ' ' + t.role));
    const color = of(L, 'fill').filter(i => i.stops[0] !== '#ffffff' && i.role !== 'gutter');
    assert.deepEqual(color, [], layout);
  }
});

test('banners hang from the cut edge, two or three, the first of three in the middle', () => {
  const three = of(lay(mk('photo_banners', 3, {})), 'photo').sort((a, b) => a.x - b.x);
  assert.deepEqual(three.map(i => i.ref), [1, 0, 2]);
  assert.ok(three.every(i => i.y < 0) && three[1].h > three[0].h);
  const one = lay(mk('photo_banners', 1, {}));
  assert.deepEqual(of(one, 'photo').map(i => !!i.empty), [false, true]);
});

test('the PDF keeps every word sharp: none lies in a part made as a photo', () => {
  for (const layout of ['photo_shape', 'photo_plaque', 'photo_banners', 'photo_hero']) for (const orient of ['portrait', 'landscape']) for (const border of ['none', 'mat']) {
    const L = lay(mk(layout, P.isMulti(layout) ? 3 : 1, { edge: 'flames', shape: 'fireball', border }, { orient }));
    const photo = L.photoRects;
    photo.forEach((a, i) => photo.slice(i + 1).forEach(b => assert.ok(!meets(a, b), layout + ' photo parts overlap')));
    of(L, 'text').forEach(t => assert.ok(!photo.some(r => meets(r, t.box)), [layout, orient, t.role].join(' ')));
  }
});

test('the subject of the photo goes to the middle of the shape, not of its box', () => {
  const rec = { Width: 6000, Height: 4000 }, ref = { fx: 0.5, fy: 0.5, zoom: 2 };
  const c = P.photoCrop(rec, ref, { w: 100, h: 100, ax: 0.42, ay: 0.55 });
  assert.ok(Math.abs((3000 - c.x) / c.w - 0.42) < 1e-9 && Math.abs((2000 - c.y) / c.h - 0.55) < 1e-9);
});

test('"Surprise me" changes the look and nothing else', () => {
  let seed = 7;
  const rand = () => { seed = seed * 48271 % 2147483647; return seed / 2147483647; };
  const seen = {};
  for (const n of [0, 1, 2, 4, 6]) for (const [product, orient] of [['letter', 'portrait'], ['quarter_letter', 'portrait'], ['card_us', 'landscape']]) {
    const start = n > 4 ? 'photo_board' : n > 1 ? 'photo_grid' : 'poster';
    const d = mk(start, n, { accent: '#f2b233', ground: 'paper', border: 'mat', look: { kind: 'sepia' }, badge: { mark: 'event' } }, { product, orient });
    for (let i = 0; i < 60; i++) {
      const r = P.shuffleLook(d, { rand, fonts: ['cinzel'], avoid: ['poster'] });
      for (const k of ['job', 'product', 'orient', 'photos', 'credit', 'text', 'when', 'schedule', 'place', 'qr', 'fill']) assert.deepEqual(r[k], d[k], k);
      for (const k of ['fill', 'accent', 'ground', 'border', 'mono', 'look', 'bodyFont', 'titleScale', 'wordmark']) assert.deepEqual(r.style[k], d.style[k], k);
      assert.equal(r.style.badge.mark, d.style.badge.mark);
      assert.deepEqual(P.normalizeDoc(r), r);
      assert.equal(r.style.font, 'cinzel');
      if (n) assert.ok(P.LAYOUTS[r.layout].photo, 'a photo stays on the flyer');
      seen[r.layout] = 1;
      if (product === 'letter') assert.notEqual(r.layout, 'poster');
    }
  }
  assert.ok(['photo_shape', 'photo_plaque', 'photo_banners', 'photo_grid', 'photo_board', 'type_only'].every(k => seen[k]), Object.keys(seen).join());
});

test('the painter draws each new piece where it belongs', () => {
  const log = [];
  const c = new Proxy({}, { get: (o, k) => (k in o ? o[k] : (...a) => { log.push([k, ...a]); return { addColorStop() {} }; }), set: (o, k, v) => { o[k] = v; return true; } });
  const was = global.Path2D;
  global.Path2D = function (d) { this.d = d; };
  try {
    const img = { width: 600, height: 400 };
    for (const [layout, n, style] of [['photo_shape', 1, {}], ['photo_shape', 0, {}], ['photo_banners', 3, {}], ['photo_plaque', 1, {}], ['photo_hero', 1, { edge: 'waves' }], ['photo_hero', 1, { edge: 'flames', pattern: 'embers' }]]) {
      log.length = 0;
      const d = mk(layout, n, Object.assign({ pattern: 'rays' }, style)), L = lay(d), kinds = [];
      const f = Paint.forDoc(d, { photo: [img, img, img], badge: img }, { scale: 0.1, trace: i => kinds.push(i.kind) });
      Paint.paint(c, L, f.assets, f.opts);
      assert.equal(log.filter(e => e[0] === 'drawImage' && e[1] === img).length, n + (L.badge ? 1 : 0), layout);
      assert.equal(log.filter(e => e[0] === 'save').length, log.filter(e => e[0] === 'restore').length, layout + ' leaves the canvas as it was');
      assert.ok(kinds.includes('pattern'), layout);
    }
  } finally { global.Path2D = was; }
});

test('a pattern reaches up into a cut edge in every strip of a PDF', () => {
  const L = lay(mk('photo_hero', 1, { edge: 'flames', pattern: 'waves' })), e = of(L, 'edge')[0], kinds = [];
  Paint.paint(new Proxy({}, { get: (o, k) => (k in o ? o[k] : () => {}), set: (o, k, v) => { o[k] = v; return true; } }), Object.assign({}, L, { items: L.items.filter(i => i.kind !== 'photo') }), {},
    { clip: { y: e.box.y - 40, h: 20 }, trace: i => kinds.push(i.kind) });
  assert.ok(kinds.includes('pattern') && kinds.includes('edge'), kinds.join());
});

test('a tap on the plaque is not a tap on the photo under it', () => {
  const L = lay(mk('photo_plaque', 1, {})), p = of(L, 'plaque')[0];
  assert.equal(Paint.hit(L, p.x + 2, p.y + p.h / 40), null);
  assert.equal(Paint.hit(L, L.trim.w / 2, p.y - 40).kind, 'photo');
});

test('a two-color photo keeps the color of the flyer when the words are on white paper', () => {
  const dark = ground => {
    const d = mk('photo_hero', 1, { ground, fill: { mode: 'solid', stops: ['#7a1020'], angle: 90 }, look: { kind: 'duotone', strength: 1 } });
    let put = null;
    const c = new Proxy({ canvas: { width: 60, height: 80 } }, {
      get: (o, k) => k in o ? o[k] : k === 'getImageData' ? (x, y, w, h) => ({ width: w, height: h, data: new Uint8ClampedArray(w * h * 4) })
        : k === 'putImageData' ? i => { put = put || Array.from(i.data.slice(0, 3)); } : k === 'measureText' ? t => ({ width: t.length }) : () => ({ addColorStop() {} }),
      set: (o, k, v) => { o[k] = v; return true; }
    });
    const L = lay(d), fd = Paint.forDoc(d, { photo: [{ naturalWidth: 600, naturalHeight: 400, width: 600, height: 400 }] }, { scale: 60 / L.trim.w, view: { x: 0, y: 0, w: L.trim.w, h: L.trim.h }, look: true });
    Paint.paint(c, L, fd.assets, fd.opts);
    return put;
  };
  assert.ok(dark('color')[0] > dark('color')[2], 'red, not navy or gray');
  assert.deepEqual(dark('paper'), dark('color'));
});
