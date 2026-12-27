const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');
const A = require('../../orkui/template/revised-frontend/script/imp/imp-post-art.js');

const m = (t, px) => t.length * px * 0.45;
const ART = C.LAYOUTS.filter(l => l.art).map(l => l.key);
// Profile circles always show the photo alone (the studio's layoutFor).
const SIZES = Object.keys(C.SIZES).filter(k => !C.SIZES[k].circle);
const opts = o => Object.assign({
  title: 'Rift War XII', when: 'Sat, Jan 16 · 11 AM', place: 'Catonsville, Maryland', subtitle: 'Come play', eyebrow: 'Congratulations', award: 'Order of the Warrior',
  credit: 'Photo: Sparrow', side: 'left', badge: { w: 100, h: 100 }, wordmark: { rank: 'Barony of', name: "Angler's Rift" }
}, o);
const over = (a, b) => a.x < b.x + b.w - 0.5 && b.x < a.x + a.w - 0.5 && a.y < b.y + b.h - 0.5 && b.y < a.y + a.h - 0.5;
const cases = function* () {
  for (const size of SIZES) for (const lay of ART) for (const words of Object.keys(C.WORDS)) for (const side of ['left', 'right']) {
    for (const shape of C.LAYOUTS.find(l => l.key === lay).shape ? C.SHAPES.map(s => s.key) : ['shield']) yield { size, lay, words, side, shape, id: [size, lay, words, side, shape].join(' ') };
  }
};

test('every shape, edge and pattern on offer has its drawing', () => {
  for (const s of C.SHAPES) assert.match(A.PATHS[s.key], /^M[-\d. a-zA-Z]+$/i, s.key);
  assert.deepEqual(C.EDGES.map(e => e.key).sort(), A.EDGE_KEYS.slice().sort());
  assert.deepEqual(C.PATTERNS.map(e => e.key).filter(k => k !== 'none').sort(), A.PATTERN_KEYS.slice().sort());
});

test('art layouts: words, mark and credit are whole, inside the picture and apart, at every size', () => {
  for (const c of cases()) {
    const L = C.frameLayout(c.size, c.lay, opts({ words: c.words, side: c.side, shape: c.shape }), m);
    const parts = L.texts.map(t => ({ role: t.role, box: t.box })).concat(L.badge ? [{ role: 'badge', box: L.badge }] : []);
    assert.equal(L.credit.lines.join(' '), 'Photo: Sparrow', c.id);
    for (const p of parts) {
      assert.ok(p.box.x >= L.box.x - 0.5 && p.box.x + p.box.w <= L.box.x + L.box.w + 0.5 && p.box.y >= L.box.y - 0.5 && p.box.y + p.box.h <= L.box.y + L.box.h + 0.5, c.id + ' ' + p.role);
    }
    parts.forEach((p, i) => parts.slice(i + 1).forEach(q => assert.ok(!over(p.box, q.box), c.id + ': ' + p.role + ' on ' + q.role)));
    const R = L.photo;
    assert.ok(R.w > 20 && R.h > 20 && Object.values(R).every(isFinite), c.id + ' photo ' + JSON.stringify(R));
  }
});

test('art layouts: the words stay on the colour, off the cut-out photo', () => {
  for (const c of cases()) {
    if (['notch', 'block', 'plaque', 'letters'].includes(c.lay)) continue;
    const L = C.frameLayout(c.size, c.lay, opts({ words: c.words, side: c.side, shape: c.shape }), m), M = L.art.mask;
    // The straight edge stands in for the edge's peaks, which rise away from the words.
    const shown = M && M.kind === 'banners' ? M.list : [M || Object.assign({}, L.photo, L.art.edge.axis === 'y' ? { h: L.art.edge.at } : {})];
    for (const r of shown) for (const t of L.texts) assert.ok(!over(r, t.box), c.id + ': ' + t.role + ' on the photo');
  }
});

test('a big shape stops above the words when the mark in the corner is small or missing', () => {
  for (const size of SIZES) for (const words of Object.keys(C.WORDS)) for (const side of ['left', 'right']) for (const { key: shape } of C.SHAPES) for (const badge of [null, { w: 100, h: 100 }]) for (const title of ['War', 'Rift War XII']) {
    const L = C.frameLayout(size, 'bleed', opts({ title, words, side, shape, badge, wordmark: null, shield: { size: 'S' } }), m);
    for (const t of L.texts) assert.ok(!over(L.art.mask, t.box), [size, words, side, shape, !!badge, title, t.role].join(' '));
  }
});

test('the mark stays when the headline is long: it is made smaller, not left out with its room empty', () => {
  const title = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park, with quests';
  for (const [size, lay] of [['ig_square', 'bleed'], ['ig_square', 'shape'], ['ig_square', 'prints'], ['landscape', 'poster_headline']]) {
    const L = C.frameLayout(size, lay, opts({ title, words: 'event', shield: { size: 'M' } }), (t, px) => t.length * px * 0.5);
    assert.ok(L.badge, size + ' ' + lay);
  }
});

test('art layouts: words on a card or a block are inside it', () => {
  for (const c of cases()) {
    if (c.lay !== 'block' && c.lay !== 'plaque') continue;
    const L = C.frameLayout(c.size, c.lay, opts({ words: c.words, side: c.side }), m), f = L.fills.find(x => x.kind === (c.lay === 'block' ? 'ground' : 'paper'));
    for (const t of L.texts) assert.ok(t.box.x >= f.x && t.box.x + t.box.w <= f.x + f.w && t.box.y >= f.y && t.box.y + t.box.h <= f.y + f.h, c.id + ' ' + t.role);
  }
});

test('art layouts: a very long headline is never cut on a post, with or without a photo', () => {
  const title = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park, with quests for all ages';
  for (const c of cases()) {
    if (C.SIZES[c.size].group !== 'posts' || c.shape !== 'shield') continue;
    for (const noPhoto of [false, true]) {
      const L = C.frameLayout(c.size, c.lay, opts({ title, noPhoto, words: c.words, side: c.side, wordmark: { rank: 'Principality of the', name: 'Northern Lights of the Ever-Frozen Shimmering Tundra Wastes' } }), m);
      assert.equal(L.title.lines.join(' '), title, c.id + ' ' + noPhoto);
    }
  }
});

test('an art layout sets the words it is given, and reports one it had to leave out', () => {
  assert.deepEqual(C.fieldsOf('shape', 'event'), ['title', 'when', 'place']);
  assert.deepEqual(C.fieldsOf('shape', 'award'), ['eyebrow', 'title', 'award']);
  assert.deepEqual(C.fieldsOf('poster_event', 'award'), ['title', 'when', 'place']);
  const L = C.frameLayout('ig_portrait', 'shape', opts({ words: 'event' }), m);
  assert.deepEqual(L.texts.map(t => t.role).filter(r => ['when', 'place', 'subtitle', 'award'].includes(r)).sort(), ['place', 'when']);
  assert.deepEqual(C.layoutIssues(L, { title: 'Rift War XII', when: 'Sat, Jan 16 · 11 AM', place: 'Catonsville, Maryland', subtitle: 'Come play' }), []);
  L.texts = L.texts.filter(t => t.role !== 'when');
  assert.deepEqual(C.layoutIssues(L, { when: 'Sat' }).map(i => i.role + ' ' + i.kind), ['when dropped']);
});

test('a crop follows the photo to a frame of another shape, and the subject to its place in it', () => {
  const wide = { x: 200, y: 100, w: 800, h: 400 };
  assert.equal(C.fitCrop(wide, 2000, 1000, 1200, 600), wide);
  const sq = C.fitCrop(wide, 2000, 1000, 500, 500);
  assert.ok(Math.abs(sq.w - sq.h) < 1e-6);
  assert.ok(Math.abs(sq.x + sq.w / 2 - 600) < 1e-6 && Math.abs(sq.y + sq.h / 2 - 300) < 1e-6);
  const at = C.initialCrop(2000, 1000, 500, 1000, 0.5, 0.5, { x: 0.25, y: 0.5 });
  assert.equal((1000 - at.x) / at.w, 0.25);
  const edge = C.initialCrop(2000, 1000, 500, 1000, 0.02, 0.5, { x: 0.5, y: 0.5 });
  assert.equal(edge.x, 0);
});

test('a photo cut to letters is brightened only as far as it must be', () => {
  assert.deepEqual(C.liftAlpha('#14285a', 0.9, 4.5), { dodge: 0, white: 0 });
  const enc = v => (v <= 0.0031308 ? v * 12.92 : 1.055 * Math.pow(v, 1 / 2.4) - 0.055), dec = v => (v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4));
  for (const dark of [0, 0.02, 0.1, 0.2]) for (const ground of ['#14285a', '#5a1420', '#1d4a2c']) {
    const up = C.liftAlpha(ground, dark, 4.5), v = Math.min(1, enc(dark) / (1 - up.dodge)), out = dec(v + (1 - v) * up.white);
    const grey = '#' + Math.ceil(enc(out) * 255).toString(16).padStart(2, '0').repeat(3);
    assert.ok(C.contrastRatio(grey, ground) >= 4.49, ground + ' ' + dark);
  }
});

test('Surprise me: everything but the words, the colours and the photo, and nothing typed is lost', () => {
  const doc = {
    size: 'ig_portrait', crops: { ig_portrait: { x: 1, y: 2, w: 3, h: 4 } }, fits: { story: { mode: 'blur' } }, layouts: { story: 'split' }, lastLayout: 'poster_event', words: 'event', sides: {}, band: 'M',
    shape: 'shield', edge: 'flames', pattern: 'none', font: 'open-sans', title: 'T', fields: { when: 'Sat', place: 'Here' }, facts: {}, caption: 'C', alt: 'A', purpose: 'event', eventId: 4, credit: true, showName: true,
    look: { kind: 'none', tint: '#112233', strength: 1, vignette: 0 }, fill: { mode: 'custom', c1: '#111111', c2: '#222222', dir: 'across' },
    border: { style: 'none', color: 'white' }, shield: { size: 'M', placement: 'band', backing: 'none', color: '#abcdef', shadow: 'soft', mark: '7' }
  };
  const before = JSON.stringify(doc), keep = d => JSON.stringify([d.size, d.crops, d.fits, d.title, d.fields, d.facts, d.caption, d.alt, d.purpose, d.eventId, d.credit, d.showName, d.look.tint, d.look.strength, d.fill, d.border.color, d.shield.color, d.shield.mark]);
  let s = 7;
  const rand = () => { s = s * 48271 % 2147483647; return s / 2147483647; };
  const o = { rand, photo: true, words: 'event', fields: ['title', 'when', 'place'], fonts: ['alegreya'], avoid: ['shape'] };
  const seen = {};
  for (let i = 0; i < 400; i++) {
    const d = C.shuffleLook(doc, o);
    assert.equal(keep(d), keep(doc));
    seen[d.lastLayout] = (seen[d.lastLayout] || 0) + 1;
    assert.deepEqual(d.layouts, {});
    for (const f of o.fields) assert.ok(C.fieldsOf(d.lastLayout, d.words).includes(f), d.lastLayout);
  }
  assert.equal(JSON.stringify(doc), before);
  assert.deepEqual(Object.keys(seen).sort(), ART.filter(k => k !== 'shape').concat('poster_event').sort());
  // Without a photo, only the layouts that need none.
  for (let i = 0; i < 100; i++) assert.ok(!['notch', 'prints', 'spotlight', 'plaque', 'block', 'split'].includes(C.shuffleLook(doc, Object.assign({}, o, { photo: false })).lastLayout));
  // Words of another kind than the post's purpose: the set that holds them.
  for (let i = 0; i < 50; i++) {
    const d = C.shuffleLook(doc, Object.assign({}, o, { fields: ['title', 'subtitle'] }));
    assert.ok(C.fieldsOf(d.lastLayout, d.words).includes('subtitle'), d.lastLayout);
  }
  // A chosen wash or two-colour photo is a colour.
  const tinted = Object.assign({}, doc, { look: { kind: 'duotone', tint: '#112233', strength: 1, vignette: 0 } });
  for (let i = 0; i < 30; i++) assert.equal(C.shuffleLook(tinted, o).look.kind, 'duotone');
});
