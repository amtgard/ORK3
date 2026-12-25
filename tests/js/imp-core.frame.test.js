const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

// Deterministic fake: every glyph is half the font size wide (like the text tests).
const measure = (t, px) => t.length * px * 0.5;
// A wide fake: every glyph is 0.62 em, closer to a bold display face.
const wide = (t, px) => t.length * px * 0.62;

const SIZES = Object.keys(C.SIZES);
const FRAMES = ['banner_left', 'banner_crest_right', 'watermark', 'none'];
const CREDIT = 'Photo: ' + 'Jenna Photographs the Valkyrie Tournament and Every Ditch Battle | Instagram @jennaphotos.amtgard.fighters '.repeat(2).slice(0, 120);
const TITLE = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park';
const BADGES = [{ w: 1075, h: 1075 }, { w: 400, h: 120 }, { w: 120, h: 400 }];

const EPS = 1e-6;
function insideBox(b, B) { return b.x >= B.x - EPS && b.y >= B.y - EPS && b.x + b.w <= B.x + B.w + EPS && b.y + b.h <= B.y + B.h + EPS; }
function textBox(t, m) { return t.box; }
function corners(b) { return [[b.x, b.y], [b.x + b.w, b.y], [b.x, b.y + b.h], [b.x + b.w, b.y + b.h]]; }
function inCircle(p, W, H) { const r = Math.min(W, H) / 2; return Math.hypot(p[0] - W / 2, p[1] - H / 2) <= r + EPS; }
function inside(b, W, H) { return b.x >= 0 && b.y >= 0 && b.x + b.w <= W && b.y + b.h <= H; }
function overlaps(a, b) { return a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h; }

test('frameLayout: a 120-character credit stays on the canvas and clear of the badge, every size x frame x side', () => {
  assert.equal(CREDIT.length, 127); // "Photo: " + 120
  // A wide display face (0.62em) and the largest credit scales the studio uses
  // (1.5, and 1.9 for the finest scripts) must hold to the same rules.
  for (const [m, cs] of [[measure, 1], [wide, 1], [wide, 1.5], [wide, 1.9]]) {
    for (const size of SIZES) {
      for (const frame of FRAMES) {
        for (const side of ['left', 'right']) {
          for (const badge of BADGES) {
            const L = C.frameLayout(size, frame, { title: TITLE, credit: CREDIT, side, badge, creditScale: cs, titleScale: cs }, m);
            const tag = [size, frame, side, badge.w + 'x' + badge.h, 'cs' + cs].join(' ');
            assert.ok(L.credit, tag + ': credit shown');
            assert.ok(L.credit.lines[0].startsWith('Photo:'), tag + ': keeps "Photo:"');
            assert.equal(L.credit.lines.join('').replace(/\s/g, ''), CREDIT.replace(/\s/g, ''), tag + ': no credit text lost');
            assert.ok(!L.credit.lines.some(l => l.endsWith('…')), tag + ': never ellipsized');
            L.credit.lines.forEach(l => assert.ok(m(l, L.credit.px) <= L.credit.box.w + 0.001, tag + ': line within its box'));
            assert.ok(inside(L.credit.box, L.W, L.H), tag + ': credit box inside the canvas ' + JSON.stringify(L.credit.box));
            const B = C.contentBox(size);
            assert.ok(insideBox(L.credit.box, B), tag + ': credit inside the safe area ' + JSON.stringify(L.credit.box));
            if (L.title && L.title.lines.length) assert.ok(insideBox(textBox(L.title, m), B), tag + ': title inside the safe area');
            if (L.badge) assert.ok(insideBox(L.badge, B), tag + ': badge inside the safe area');
            if (C.SIZES[size].circle) {
              for (const c of corners(L.credit.box)) assert.ok(inCircle(c, L.W, L.H), tag + ': credit inside the circle');
            }
            if (L.badge) assert.ok(!overlaps(L.credit.box, L.badge), tag + ': credit clear of the badge');
            if (L.title) {
              assert.ok(inside(L.title.box, L.W, L.H), tag + ': title box inside the canvas');
              if (L.badge) assert.ok(!overlaps(L.title.box, L.badge), tag + ': title clear of the badge');
            }
            if (L.banner) {
              assert.ok(L.banner.y0 >= B.y - EPS && L.banner.y1 <= B.y + B.h + EPS, tag + ': banner inside the safe area');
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
  // 54 characters: too wide at the start size, fits one line a little smaller.
  const mid = C.frameLayout('ig_square', 'banner_left', { title: 'Ditch Battle', credit: CREDIT.slice(0, 54), side: 'left', badge: { w: 100, h: 100 } }, measure);
  assert.ok(mid.credit.px < short.credit.px, 'shrinks');
  assert.equal(mid.credit.lines.length, 1, 'before it wraps');
  // 127 characters: would need to go under the floor on one line, so it wraps instead.
  const long = C.frameLayout('ig_square', 'banner_left', { title: 'Ditch Battle', credit: CREDIT, side: 'left', badge: { w: 100, h: 100 } }, measure);
  assert.ok(long.credit.px >= long.creditMinPx, 'not below the floor');
  assert.ok(long.credit.lines.length >= 2, 'wraps');
});

test('frameLayout: no credit, no badge, no title', () => {
  const L = C.frameLayout('landscape', 'none', { title: '', credit: '', side: 'right', badge: null }, measure);
  assert.equal(L.credit, null);
  assert.equal(L.badge, null);
  assert.equal(L.banner, null);
  const B = C.frameLayout('ig_square', 'banner_left', { title: '', credit: '', side: 'left', badge: null }, measure);
  assert.ok(B.banner && B.title && B.title.lines.length === 0);
});

test('frameLayout: the band holds a two-line title and a wrapped credit (fixed height, grown only past it)', () => {
  const a = C.frameLayout('ig_square', 'banner_left', { title: 'Ditch', credit: 'Photo: X', side: 'left', badge: null }, measure);
  const b = C.frameLayout('ig_square', 'banner_left', { title: TITLE, credit: CREDIT, side: 'left', badge: null }, measure);
  assert.ok(b.banner.h >= a.banner.h);
  assert.equal(b.title.lines.length, 2);
  assert.ok(b.credit.box.y + b.credit.box.h <= b.banner.y1 && b.title.box.y >= b.banner.y0);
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

test('frameLayout: credit-required credit is never dropped, on every size and frame, even with a long title and a tall badge', () => {
  const LONG = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park and Lakeside Campground';
  for (const size of SIZES) for (const frame of FRAMES) {
    const L = C.frameLayout(size, frame, { title: LONG, credit: CREDIT, side: 'right', badge: { w: 100, h: 400 }, titleScale: 1.35 }, wide);
    assert.ok(L.credit && L.credit.lines.length >= 1, size + ' ' + frame);
    assert.equal(L.credit.lines.join('').replace(/\s/g, ''), CREDIT.replace(/\s/g, ''));
  }
});

test('frameLayout: wide banners keep a band about a quarter of the height and a fitting title', () => {
  for (const size of ['x_header', 'linkedin_banner', 'yt_banner', 'fb_cover']) {
    const L = C.frameLayout(size, 'banner_left', { title: 'Ditch Battle', credit: 'Photo: X', side: 'left', badge: { w: 100, h: 100 } }, measure);
    const B = C.contentBox(size);
    assert.ok(L.banner.h >= B.h * 0.18 && L.banner.h <= B.h * 0.6, size + ' band ' + L.banner.h + ' of ' + B.h);
    assert.equal(L.title.lines.length, 1, size);
  }
});

test('frameLayout: the credit is measured as the credit, the title as the title', () => {
  const seen = new Set();
  C.frameLayout('ig_square', 'banner_left', { title: 'T', credit: 'Photo: X', side: 'left', badge: null }, (t, px, role) => { seen.add(role); return t.length * px * 0.5; });
  assert.deepEqual([...seen].sort(), ['credit', 'title']);
});

test('frameLayout: creditScale raises the credit floor and start for small-x-height faces', () => {
  const a = C.frameLayout('ig_square', 'banner_left', { title: 'T', credit: CREDIT, side: 'left', badge: null }, wide);
  const b = C.frameLayout('ig_square', 'banner_left', { title: 'T', credit: CREDIT, side: 'left', badge: null, creditScale: 1.5 }, wide);
  assert.ok(b.creditMinPx > a.creditMinPx);
  assert.ok(b.credit.px >= b.creditMinPx && b.credit.px > a.credit.px);
});
