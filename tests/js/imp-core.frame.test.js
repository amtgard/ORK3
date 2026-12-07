const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

// Deterministic fake: every glyph is half the font size wide (like the text tests).
const measure = (t, px) => t.length * px * 0.5;
// A wide fake: every glyph is 0.62 em, closer to a bold display face.
const wide = (t, px) => t.length * px * 0.62;

const SIZES = ['ig_square', 'ig_portrait', 'story', 'landscape'];
const FRAMES = ['banner_left', 'banner_crest_right', 'watermark', 'none'];
const CREDIT = 'Photo: ' + 'Jenna Photographs the Valkyrie Tournament and Every Ditch Battle | Instagram @jennaphotos.amtgard.fighters '.repeat(2).slice(0, 120);
const TITLE = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park';
const BADGES = [{ w: 1075, h: 1075 }, { w: 400, h: 120 }, { w: 120, h: 400 }];

function inside(b, W, H) { return b.x >= 0 && b.y >= 0 && b.x + b.w <= W && b.y + b.h <= H; }
function overlaps(a, b) { return a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h; }

test('frameLayout: a 120-character credit stays on the canvas and clear of the badge, every size x frame x side', () => {
  assert.equal(CREDIT.length, 127); // "Photo: " + 120
  for (const m of [measure, wide]) {
    for (const size of SIZES) {
      for (const frame of FRAMES) {
        for (const side of ['left', 'right']) {
          for (const badge of BADGES) {
            const L = C.frameLayout(size, frame, { title: TITLE, credit: CREDIT, side, badge }, m);
            const tag = [size, frame, side, badge.w + 'x' + badge.h].join(' ');
            assert.ok(L.credit, tag + ': credit shown');
            assert.ok(L.credit.lines[0].startsWith('Photo:'), tag + ': keeps "Photo:"');
            assert.equal(L.credit.lines.join('').replace(/\s/g, ''), CREDIT.replace(/\s/g, ''), tag + ': no credit text lost');
            assert.ok(!L.credit.lines.some(l => l.endsWith('…')), tag + ': never ellipsized');
            L.credit.lines.forEach(l => assert.ok(m(l, L.credit.px) <= L.credit.box.w + 0.001, tag + ': line within its box'));
            assert.ok(inside(L.credit.box, L.W, L.H), tag + ': credit box inside the canvas ' + JSON.stringify(L.credit.box));
            if (L.badge) assert.ok(!overlaps(L.credit.box, L.badge), tag + ': credit clear of the badge');
            if (L.title) {
              assert.ok(inside(L.title.box, L.W, L.H), tag + ': title box inside the canvas');
              if (L.badge) assert.ok(!overlaps(L.title.box, L.badge), tag + ': title clear of the badge');
            }
            if (L.banner) {
              assert.ok(L.banner.y0 >= 0 && L.banner.y1 <= L.H, tag + ': banner on the canvas');
              assert.ok(L.credit.box.y >= L.banner.y0 && L.credit.box.y + L.credit.box.h <= L.banner.y1, tag + ': credit inside the banner');
            }
            assert.ok(inside(L.badge || { x: 0, y: 0, w: 0, h: 0 }, L.W, L.H), tag + ': badge on the canvas');
          }
        }
      }
    }
  }
});

test('frameLayout: a short credit stays on one line at its start size; a long one shrinks before it wraps', () => {
  const short = C.frameLayout('ig_square', 'banner_left', { title: 'Ditch Battle', credit: 'Photo: Sparrow', side: 'left', badge: { w: 100, h: 100 } }, measure);
  assert.equal(short.credit.lines.length, 1);
  const long = C.frameLayout('ig_square', 'banner_left', { title: 'Ditch Battle', credit: CREDIT, side: 'left', badge: { w: 100, h: 100 } }, measure);
  assert.ok(long.credit.px < short.credit.px, 'shrinks');
  assert.ok(long.credit.px >= long.creditMinPx, 'not below the floor');
  assert.ok(long.credit.lines.length >= 2, 'wraps once at the floor');
});

test('frameLayout: no credit, no badge, no title', () => {
  const L = C.frameLayout('landscape', 'none', { title: '', credit: '', side: 'right', badge: null }, measure);
  assert.equal(L.credit, null);
  assert.equal(L.badge, null);
  assert.equal(L.banner, null);
  const B = C.frameLayout('ig_square', 'banner_left', { title: '', credit: '', side: 'left', badge: null }, measure);
  assert.ok(B.banner && B.title && B.title.lines.length === 0);
});

test('frameLayout: the banner grows to hold a two-line title and a wrapped credit', () => {
  const a = C.frameLayout('ig_square', 'banner_left', { title: 'Ditch', credit: 'Photo: X', side: 'left', badge: null }, measure);
  const b = C.frameLayout('ig_square', 'banner_left', { title: TITLE, credit: CREDIT, side: 'left', badge: null }, measure);
  assert.ok(b.banner.h > a.banner.h);
});

test('contrastRatio and readableText: light fills get dark text, dark fills white', () => {
  assert.equal(Math.round(C.contrastRatio('#ffffff', '#000000')), 21);
  assert.equal(C.contrastRatio('#14285a', '#14285a'), 1);
  assert.equal(C.readableText(['#14285a']).color, '#ffffff');
  assert.equal(C.readableText(['#ffffff']).color, '#111111');
  assert.equal(C.readableText(['#f2c230']).color, '#111111'); // gold
  assert.equal(C.readableText(['#14285a']).shadow, false);
  // A gradient is judged at its worst stop: navy to white reads poorly either way, so it gets a shadow.
  const g = C.readableText(['#14285a', '#ffffff']);
  assert.ok(g.color === '#ffffff' || g.color === '#111111');
  assert.equal(g.shadow, true);
  // A bad hex falls back to navy.
  assert.equal(C.readableText(['nope']).color, '#ffffff');
});
