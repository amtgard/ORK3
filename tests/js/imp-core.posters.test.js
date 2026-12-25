const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const m = (t, px) => t.length * px * 0.45;
const POSTERS = ['poster_event', 'poster_headline', 'poster_award'];
const POSTS = Object.keys(C.SIZES).filter(k => C.SIZES[k].group === 'posts');
const opts = o => Object.assign({
  title: 'Rift War XII', when: 'Sat, Jan 16 · 11 AM', place: 'Catonsville, Maryland', subtitle: 'Come play', eyebrow: 'Congratulations', award: 'Order of the Warrior',
  credit: 'Photo: Sparrow', side: 'left', badge: { w: 100, h: 100 }, wordmark: { rank: 'Barony of', name: "Angler's Rift" }
}, o);

test('posters: the headline is the largest thing on every post size', () => {
  for (const key of POSTS) for (const lay of POSTERS) {
    const L = C.frameLayout(key, lay, opts(), m);
    const min = Math.min(L.W, L.H) * 0.1;
    assert.ok(L.title.px >= min, key + ' ' + lay + ' ' + L.title.px);
    for (const t of L.texts) assert.ok(t === L.title || t.px * 1.4 <= L.title.px, key + ' ' + lay + ': ' + t.role);
    assert.ok(!L.cut);
  }
});

test('posters: a very long headline and group name are never cut on a post', () => {
  const title = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park, with quests for all ages';
  for (const key of POSTS) for (const lay of POSTERS) for (const noPhoto of [false, true]) {
    const L = C.frameLayout(key, lay, opts({ title, noPhoto, wordmark: { rank: 'Principality of the', name: 'Northern Lights of the Ever-Frozen Shimmering Tundra Wastes' } }), m);
    assert.equal(L.title.lines.join(' '), title, key + ' ' + lay);
  }
});

test('posters: no word is ever broken while a smaller size would hold it', () => {
  const L = C.frameLayout('ig_portrait', 'poster_headline', opts({ title: 'Congratulations everyone' }), m);
  assert.deepEqual(L.title.lines, ['Congratulations', 'everyone']);
});

test('posters: the date sits in a filled pill, and the words-only post has no veils', () => {
  const L = C.frameLayout('ig_portrait', 'poster_event', opts(), m);
  const pill = L.fills.find(f => f.kind === 'pill'), when = L.texts.find(t => t.role === 'when');
  assert.equal(when.lines[0], 'SAT, JAN 16 · 11 AM');
  assert.ok(when.box.x >= pill.x && when.box.x + when.box.w <= pill.x + pill.w && when.box.y >= pill.y && when.box.y + when.box.h <= pill.y + pill.h + 1e-6);
  assert.equal(L.veils.length, 2);
  assert.equal(C.frameLayout('ig_portrait', 'poster_event', opts({ noPhoto: true }), m).veils.length, 0);
  assert.equal(C.frameLayout('landscape', 'poster_event', opts(), m).veils[0].axis, 'x');
});

test('veil strength: white text reads on any photo, and a dark photo needs none', () => {
  const mix = (hex, a, v) => '#' + [1, 3, 5].map(i => Math.round(parseInt(hex.slice(i, i + 2), 16) * a + v * (1 - a)).toString(16).padStart(2, '0')).join('');
  for (const ground of ['#14285a', '#1b1b1b', '#5e2d79', '#1e6b3a']) {
    for (const v of [255, 200, 140]) {
      const lum = Math.pow((v / 255 + 0.055) / 1.055, 2.4);
      const a = C.veilAlpha(ground, lum, 4.5);
      assert.ok(C.contrastRatio('#ffffff', mix(ground, a, v)) >= 4.2, ground + ' ' + v);
    }
    assert.equal(C.veilAlpha(ground, 0.05, 4.5), 0);
  }
  const L = C.frameLayout('ig_portrait', 'poster_event', opts(), m);
  for (const v of L.veils) {
    const st = C.veilStops(v, 0.7);
    st.forEach((s, i) => assert.ok(s[1] >= 0 && s[1] <= 1 && (!i || s[0] >= st[i - 1][0] - 1e-9)));
    assert.equal(st[st.length - 1][1], 0);
  }
});

test('poster colors: white reads on every ground, the accent on it, and the ink on the accent', () => {
  for (const fill of ['#14285a', '#c9a227', '#ecebe6', '#9e1b1e', '#3a6db5', '#00ff66', '#000000', '#ffffff']) {
    for (const accent of ['', '#f2b632', '#1e6b3a', '#14285a']) {
      const p = C.posterColors(fill, accent);
      assert.ok(C.contrastRatio('#ffffff', p.ground) >= 5.4, fill + accent);
      assert.ok(C.contrastRatio(p.accent, p.ground) >= 4, fill + accent);
      assert.ok(C.contrastRatio(p.ink, p.accent) >= 4, fill + accent);
    }
  }
  assert.equal(C.posterColors('#e8c22b', '#1e6b3a').ground, '#1e6b3a');
  assert.equal(C.posterColors('#e8c22b', '').accent, '#e8c22b');
});

test('the brightest parts of the photo decide, not one glint', () => {
  const w = 10, h = 10, d = new Uint8ClampedArray(w * h * 4).fill(0);
  d[0] = d[1] = d[2] = 255;
  assert.ok(C.brightest(d, w, h, { x: 0, y: 0, w, h }) < 0.01);
  for (let i = 0; i < 40; i++) d[i * 4] = d[i * 4 + 1] = d[i * 4 + 2] = 255;
  assert.ok(C.brightest(d, w, h, { x: 0, y: 0, w, h }) > 0.99);
});
