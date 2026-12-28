const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

// Review-fix wave: grapheme-safe text (DR4), cover safe zones and avoid
// rects (DR13), the legible credit floor (DR14).

const narrow = (t, px) => t.length * px * 0.5;   // counts UTF-16 code units, like a naive measure
const wide = (t, px) => t.length * px * 0.62;
const LONE = /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?:^|[^\uD800-\uDBFF])[\uDC00-\uDFFF]/;
const EMOJI_CREDIT = 'Photo: 📸🐉⚔️🛡️ Jenna 👩🏽‍🎨 Photographs 🇺🇸🏳️‍🌈 every 🏰 ditch battle ✨✨✨ @jenna.photos 🎭🎭🎭';
const EPS = 1e-6;
function insideBox(b, B) { return b.x >= B.x - EPS && b.y >= B.y - EPS && b.x + b.w <= B.x + B.w + EPS && b.y + b.h <= B.y + B.h + EPS; }
function overlaps(a, b) { return a.x < b.x + b.w - EPS && b.x < a.x + a.w - EPS && a.y < b.y + b.h - EPS && b.y < a.y + a.h - EPS; }

test('graphemes: emoji, flags, ZWJ sequences and combining marks are one each', () => {
  assert.deepEqual(C.graphemes(''), []);
  assert.deepEqual(C.graphemes(null), []);
  assert.deepEqual(C.graphemes('abc'), ['a', 'b', 'c']);
  assert.equal(C.graphemes('📸').length, 1);
  assert.equal(C.graphemes('🇺🇸').length, 1);
  assert.equal(C.graphemes('👩🏽‍🎨').length, 1);
  assert.equal(C.graphemes('é').length, 1);
  assert.equal(C.graphemes('A📸B').join(''), 'A📸B');
});

test('clampText: never splits a grapheme, leaves short text alone', () => {
  assert.equal(C.clampText('Ditch', 120), 'Ditch');
  const t = '📸'.repeat(130);
  const c = C.clampText(t, 120);
  assert.equal(C.graphemes(c).length, 120);
  assert.ok(!LONE.test(c));
  assert.equal(C.clampText('ab📸cd', 3), 'ab📸');
});

test('fitText: hard breaks and the ellipsis never leave a lone surrogate', () => {
  const word = '📸🐉🛡️🏰'.repeat(12);
  for (const maxW of [37, 61, 90, 150]) {
    const r = C.fitText(narrow, word, maxW, 3, 20, 20);
    for (const l of r.lines) assert.ok(!LONE.test(l), maxW + ': ' + JSON.stringify(l));
  }
  const long = ('Spring 📸 Coronation 🐉 at the 🏰 Old Mill ').repeat(6);
  const r = C.fitText(narrow, long, 200, 2, 30, 30);
  assert.ok(r.lines[1].endsWith('…'));
  for (const l of r.lines) assert.ok(!LONE.test(l), JSON.stringify(l));
});

test('frameLayout: an emoji-laden credit is drawn whole with no lone surrogate on any line, every size and layout', () => {
  for (const size of Object.keys(C.SIZES)) {
    for (const lay of C.LAYOUTS.map(l => l.key)) {
      for (const cs of [1, 1.9]) {
        const L = C.frameLayout(size, lay, { title: 'Spring 🐉 Coronation', credit: EMOJI_CREDIT, side: 'left', badge: { w: 100, h: 120 }, creditScale: cs, titleScale: cs }, narrow);
        const tag = size + ' ' + lay + ' cs' + cs;
        assert.ok(L.credit, tag);
        assert.equal(L.credit.lines.join('').replace(/\s/g, ''), EMOJI_CREDIT.replace(/\s/g, ''), tag + ': whole');
        for (const t of L.texts) for (const l of t.lines) assert.ok(!LONE.test(l), tag + ' ' + t.role + ': ' + JSON.stringify(l));
      }
    }
  }
});

test('safe boxes: the Facebook covers lay out in their phone-visible centre; YouTube keeps its own', () => {
  assert.deepEqual(C.contentBox('fb_cover'), { x: 265, y: 0, w: 1110, h: 624 });
  assert.deepEqual(C.contentBox('fb_group'), { x: 265, y: 0, w: 1110, h: 856 });
  assert.deepEqual(C.contentBox('yt_banner'), { x: 507, y: 508.5, w: 1546, h: 423 });
});

test('avoid rects: X and LinkedIn avatars bottom-left, the Story action rail on the right', () => {
  assert.deepEqual(C.avoidRect('linkedin_banner'), { x: 0, y: 178, w: 396, h: 218, kind: 'avatar' });
  assert.deepEqual(C.avoidRect('story'), { x: 918, y: 864, w: 162, h: 1056, kind: 'rail' });
  assert.equal(C.avoidRect('ig_square'), null);
});

test('clearOf: the largest part of R clear of A', () => {
  const R = { x: 0, y: 0, w: 100, h: 100 };
  assert.equal(C.clearOf(R, { x: 200, y: 0, w: 10, h: 10 }, 0), R);
  // A bottom-left corner: the part to its right keeps more than the part above.
  assert.deepEqual(C.clearOf(R, { x: 0, y: 70, w: 20, h: 30 }, 0), { x: 20, y: 0, w: 80, h: 100 });
  // A wide strip along the foot: the part above.
  assert.deepEqual(C.clearOf(R, { x: 0, y: 80, w: 100, h: 20 }, 5), { x: 0, y: 0, w: 100, h: 75 });
  // A right-hand rail: the part to its left.
  assert.deepEqual(C.clearOf(R, { x: 85, y: 40, w: 15, h: 60 }, 0), { x: 0, y: 0, w: 85, h: 100 });
  assert.equal(C.clearOf(R, { x: -1, y: -1, w: 102, h: 102 }, 0), null);
});

test('every size x layout x side x credit scale: the credit lies inside the content box and clear of the avoid rect', () => {
  const CREDIT = 'Photo: Jenna Photographs the Valkyrie Tournament and Every Ditch Battle @jennaphotos';
  for (const size of Object.keys(C.SIZES)) {
    const B = C.contentBox(size), A = C.avoidRect(size);
    for (const lay of C.LAYOUTS.map(l => l.key)) {
      for (const side of ['left', 'right']) {
        for (const [m, cs] of [[narrow, 1], [wide, 1], [wide, 1.6]]) {
          for (const wordmark of [null, { rank: 'Barony of', name: 'Ambient Forest' }]) {
            const L = C.frameLayout(size, lay, { title: 'Spring Coronation at the Old Mill', credit: CREDIT, side, badge: { w: 500, h: 600 }, wordmark, creditScale: cs, titleScale: cs }, m);
            const tag = [size, lay, side, cs, wordmark ? 'wm' : 'nowm'].join(' ');
            assert.ok(L.credit, tag);
            assert.ok(insideBox(L.credit.box, B), tag + ': credit inside the content box ' + JSON.stringify(L.credit.box));
            if (A) assert.ok(!overlaps(L.credit.box, A), tag + ': credit clear of the ' + A.kind);
            if (A && L.badge) assert.ok(!overlaps(L.badge, A), tag + ': badge clear of the ' + A.kind);
          }
        }
      }
    }
  }
});

test('credit floor: 2.4% of the 1080 grid (26 px on a square post), scaled with the layout and face', () => {
  assert.equal(C.CREDIT_FLOOR, 26);
  const sq = C.frameLayout('ig_square', 'lower_third', { title: 'T', credit: 'Photo: Jenna Smith', side: 'left', badge: null }, narrow);
  assert.equal(sq.creditMinPx, 26);
  assert.ok(sq.credit.px >= 26);
  for (const size of ['ig_portrait', 'story', 'pinterest']) {
    const L = C.frameLayout(size, 'none', { title: '', credit: 'Photo: Jenna Smith', side: 'left', badge: null }, narrow);
    assert.ok(L.credit.px >= Math.round(26 * L.s) && L.credit.px >= 24, size + ' ' + L.credit.px);
  }
  // The watermark and no-frame credits honour the floor too (they used to start under it).
  for (const lay of ['watermark', 'none']) {
    const L = C.frameLayout('ig_square', lay, { title: '', credit: 'Photo: Jenna Smith', side: 'left', badge: { w: 100, h: 100 } }, narrow);
    assert.ok(L.credit.px >= L.creditMinPx, lay);
  }
});

test('a credit too long for the floor drops the group name first, then goes to the hard floor; never dropped', () => {
  const CREDIT = 'Photo: ' + 'Jenna Photographs the Valkyrie Tournament and Every Ditch Battle | Instagram @jennaphotos.amtgard.fighters '.repeat(2).slice(0, 120);
  const L = C.frameLayout('x_header', 'corner_tag', {
    credit: CREDIT, side: 'left', badge: { w: 1075, h: 1075 }, creditScale: 1.9, titleScale: 1.9, border: 'mat',
    shield: { size: 'M', placement: 'band', backing: 'plate' }, wordmark: { rank: 'Barony of', name: 'The Exceedingly Long Name Of A Park That Goes On And On Forever More' }
  }, wide);
  assert.equal(L.credit.lines.join('').replace(/\s/g, ''), CREDIT.replace(/\s/g, ''));
  for (const t of L.texts) if (t !== L.credit) assert.ok(!overlaps(t.box, L.credit.box), t.role + ' clear of the credit');
  if (L.badge) assert.ok(!overlaps(L.badge, L.credit.box));
  assert.ok(L.credit.px >= Math.round(16 * L.s * 1.9), 'not under the hard floor');
});
