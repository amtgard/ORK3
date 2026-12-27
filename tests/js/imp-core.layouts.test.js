const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

// Deterministic fakes: every glyph is half the font size wide, or 0.62 em (a wide display face).
const narrow = (t, px) => t.length * px * 0.5;
const wide = (t, px) => t.length * px * 0.62;

const SIZES = Object.keys(C.SIZES);
const LAYOUTS = C.LAYOUTS.map(l => l.key);
const BAND = new Set(C.LAYOUTS.filter(l => l.band).map(l => l.key));
const CREDIT = 'Photo: ' + 'Jenna Photographs the Valkyrie Tournament and Every Ditch Battle | Instagram @jennaphotos.amtgard.fighters '.repeat(2).slice(0, 120);
const TITLE = 'Kingdom Midreign Coronation Feast and Tournament at the Old Mill Fairground Park';
const BADGES = [{ w: 1075, h: 1075 }, { w: 400, h: 120 }, { w: 120, h: 400 }, null];
const WORDMARKS = [
  null,
  { rank: '', name: 'AMTGARD' },
  { rank: 'Barony of', name: 'Ambient Forest' },
  { rank: 'Principality of the', name: 'Northern Lights of the Ever-Frozen Shimmering Tundra Wastes' },
  { rank: 'Barony of', name: 'The Exceedingly Long Name Of A Park That Goes On And On Forever More' }
];
const SHIELD_SIZES = ['S', 'M', 'L'];
const PLACEMENTS = ['band', 'break', 'corner'];
const BACKINGS = ['none', 'plate', 'ring', 'disc'];

const EPS = 1e-6;
function insideBox(b, B) { return b.x >= B.x - EPS && b.y >= B.y - EPS && b.x + b.w <= B.x + B.w + EPS && b.y + b.h <= B.y + B.h + EPS; }
function corners(b) { return [[b.x, b.y], [b.x + b.w, b.y], [b.x, b.y + b.h], [b.x + b.w, b.y + b.h]]; }
function inCircle(p, W, H) { const r = Math.min(W, H) / 2; return Math.hypot(p[0] - W / 2, p[1] - H / 2) <= r + EPS; }
function overlaps(a, b) { return a.x < b.x + b.w - EPS && b.x < a.x + a.w - EPS && a.y < b.y + b.h - EPS && b.y < a.y + a.h - EPS; }
function nonEmpty(b) { return b && b.w > EPS && b.h > EPS; }

// The shield settings each layout is checked with: every size x placement for
// the band layouts, every size for the rest; backings cycle through all four.
function shieldSettings(layout) {
  const out = [];
  let i = 0;
  for (const size of SHIELD_SIZES) {
    for (const placement of BAND.has(layout) ? PLACEMENTS : ['band']) {
      out.push({ size, placement, backing: BACKINGS[i++ % BACKINGS.length] });
    }
  }
  return out;
}

function check(L, tag, opts, m) {
  const B = C.contentBox(L.layout === undefined ? 'ig_square' : opts.sizeKey);
  // The credit: shown, whole, never ellipsized, inside the canvas, the box and the circle.
  assert.ok(L.credit, tag + ': credit shown');
  assert.ok(L.credit.lines[0].startsWith('Photo:'), tag + ': keeps "Photo:"');
  assert.equal(L.credit.lines.join('').replace(/\s/g, ''), CREDIT.replace(/\s/g, ''), tag + ': no credit text lost');
  assert.ok(!L.credit.lines.some(l => l.endsWith('…')), tag + ': never ellipsized');
  L.credit.lines.forEach(l => assert.ok(m(l, L.credit.px) <= L.credit.box.w + 0.001, tag + ': credit line within its box'));
  assert.ok(L.credit.px >= L.creditMinPx || L.credit.px >= Math.round(16 * L.s), tag + ': credit at or above its floor');
  assert.ok(insideBox(L.credit.box, { x: 0, y: 0, w: L.W, h: L.H }), tag + ': credit inside the canvas');
  assert.ok(insideBox(L.credit.box, B), tag + ': credit inside the content box ' + JSON.stringify(L.credit.box));
  if (C.SIZES[opts.sizeKey].circle) {
    for (const c of corners(L.credit.box)) assert.ok(inCircle(c, L.W, L.H), tag + ': credit inside the circle');
  }
  // Every text: inside the box, clear of the badge (and its backing) and of every other text.
  if (L.badge) assert.ok(insideBox(L.badge, B), tag + ': badge inside the content box ' + JSON.stringify(L.badge));
  const texts = L.texts.filter(t => nonEmpty(t.box));
  assert.ok(texts.includes(L.credit), tag + ': credit is one of the texts');
  for (const t of texts) {
    assert.ok(insideBox(t.box, B), tag + ': ' + t.role + ' inside the content box ' + JSON.stringify(t.box));
    if (L.badge) assert.ok(!overlaps(t.box, L.badge), tag + ': ' + t.role + ' clear of the badge');
    if (L.tile && t.ink !== 'tile') assert.ok(!overlaps(t.box, L.tile), tag + ': ' + t.role + ' clear of the date tile');
    // Text set on the colour sits on a filled shape, so the readable-text rule holds.
    if (t.ink === 'fill') {
      assert.ok(L.fills.some(f => f.kind !== 'tint' && insideBox(t.box, f)), tag + ': ' + t.role + ' sits on its fill');
    }
  }
  for (let i = 0; i < texts.length; i++) {
    for (let j = i + 1; j < texts.length; j++) {
      if (texts[i].ink === 'tile' && texts[j].ink === 'tile') continue;
      assert.ok(!overlaps(texts[i].box, texts[j].box), tag + ': ' + texts[i].role + ' clear of ' + texts[j].role);
    }
  }
  // Nothing sits under the platform's profile picture (X header: bottom-left).
  const A = C.avoidRect(opts.sizeKey);
  if (A) {
    for (const t of texts) assert.ok(!overlaps(t.box, A), tag + ': ' + t.role + ' clear of the avatar');
    if (L.badge) assert.ok(!overlaps(L.badge, A), tag + ': badge clear of the avatar');
  }
  // "Show the group name" on: band layouts always set it (kicker, beside the
  // shield, or in the corner lockup) when the shield is in the band or the corner.
  if (opts.wordmark && (opts.layout === 'lower_third' || opts.layout === 'top_banner'
      || (opts.layout === 'event_card' && opts.shield.placement === 'corner')) && opts.badge && opts.creditScale === 1) {
    assert.ok(texts.some(t => t.role === 'name'), tag + ': group name shown');
  }
  // The title leads: at least 1.4x any group-name text (rank or name).
  if (L.title && L.title.lines.length) {
    for (const t of texts.filter(x => x.role === 'name' || x.role === 'rank')) {
      assert.ok(L.title.px >= 1.4 * t.px - 0.01, tag + ': title ' + L.title.px + ' leads ' + t.role + ' ' + t.px);
    }
  }
  // Legibility floors (px at 1080, scaled by s): any text 16, tracked caps 20.
  for (const t of texts) {
    const floor = t.track ? L.floors.caps : Math.min(L.floors.text, L.creditMinPx);
    assert.ok(t.px >= floor, tag + ': ' + t.role + ' ' + t.px + ' at or above its floor ' + floor);
  }
  // Inside the border: no text on or outside the rule (or mat).
  if (L.border && !L.border.circle) {
    for (const t of texts) {
      const b = t.box, d = Math.min(b.x, b.y, L.W - b.x - b.w, L.H - b.y - b.h);
      assert.ok(d >= L.border.inner - EPS, tag + ': ' + t.role + ' inside the border (' + d.toFixed(1) + ')');
    }
  }
  if (L.banner) {
    assert.ok(L.banner.y0 >= B.y - EPS && L.banner.y1 <= B.y + B.h + EPS, tag + ': band inside the content box');
    assert.ok(L.credit.box.y >= L.banner.y0 - EPS && L.credit.box.y + L.credit.box.h <= L.banner.y1 + EPS, tag + ': credit inside the band');
  }
  if (L.tile) assert.ok(insideBox(L.tile, B) && (!L.badge || !overlaps(L.tile, L.badge)), tag + ': date tile inside, clear of the badge');
  // The group name is never cut; in a lockup it never drops under 0.22x the shield's height.
  for (const t of L.texts.filter(x => x.role === 'name')) {
    assert.equal(t.lines.join(' ').replace(/\s/g, '').toUpperCase(), opts.wordmark.name.replace(/\s/g, '').toUpperCase(), tag + ': group name whole');
    assert.ok(!t.cut, tag + ': group name not cut');
    if (L.wordmark && (L.wordmark.arr === 'A' || L.wordmark.arr === 'B') && L.wordmark.shield) {
      assert.ok(t.px >= Math.floor(0.22 * L.wordmark.shield.art.h / 0.7) - 1, tag + ': name not under 0.22x the shield (' + t.px + ')');
    }
  }
}

test('every layout x size x side x badge x shield setting x wordmark keeps the credit and clear space', () => {
  let n = 0;
  for (const [m, cs] of [[narrow, 1], [wide, 1], [wide, 1.9]]) {
    for (const sizeKey of SIZES) {
      for (const layout of LAYOUTS) {
        for (const side of ['left', 'right']) {
          for (const badge of BADGES) {
            for (const shield of shieldSettings(layout)) {
              for (const wordmark of WORDMARKS) {
                const opts = {
                  sizeKey, layout, title: TITLE, subtitle: 'Saturday 14 June, all day, bring a chair', credit: CREDIT, side, badge, shield, wordmark,
                  place: 'Leviathan Keep, Hampton, Virginia', date: { day: '14', mon: 'Jun' }, rank: 'Sir', award: 'Knight of the Flame',
                  when: 'Sat, Jun 14 – Sun, Jun 15 · 11 AM', eyebrow: 'Congratulations', noPhoto: n % 5 === 0,
                  band: ['S', 'M', 'L'][n % 3], border: ['keyline', 'mat', 'double', 'none'][n % 4], creditScale: cs, titleScale: cs
                };
                const L = C.frameLayout(sizeKey, layout, opts, m);
                const tag = [opts.border, sizeKey, layout, side, badge ? badge.w + 'x' + badge.h : 'nobadge', shield.size, shield.placement, shield.backing, wordmark ? wordmark.name.slice(0, 12) : 'nowm', 'cs' + cs].join(' ');
                check(L, tag, opts, m);
                n++;
              }
            }
          }
        }
      }
    }
  }
  assert.ok(n > 40000, 'cases run: ' + n);
});

test('layout list: the picker order and the fields each layout asks for', () => {
  assert.deepEqual(LAYOUTS, ['poster_event', 'poster_headline', 'poster_award', 'lower_third', 'top_banner', 'side_panel', 'crest_card', 'event_card', 'award_card', 'corner_tag', 'split', 'shape', 'bleed', 'spotlight', 'banners', 'edge', 'notch', 'block', 'prints', 'letters', 'plaque', 'watermark', 'none']);
  const f = Object.fromEntries(C.LAYOUTS.map(l => [l.key, l.fields]));
  assert.deepEqual(f.event_card, ['title', 'date', 'place']);
  assert.deepEqual(f.award_card, ['rank', 'title', 'award']);
  assert.deepEqual(f.corner_tag, []);
  assert.deepEqual(f.poster_event, ['title', 'when', 'place']);
  assert.deepEqual(f.poster_headline, ['title', 'subtitle']);
  assert.deepEqual(f.poster_award, ['eyebrow', 'title', 'award']);
  // Retired layouts leave the picker but stay in the list: a saved post still opens on them.
  assert.deepEqual(C.LAYOUTS.filter(l => !l.retired).map(l => l.key), ['poster_event', 'poster_headline', 'poster_award', 'lower_third', 'split', 'shape', 'bleed', 'spotlight', 'banners', 'edge', 'notch', 'block', 'prints', 'letters', 'plaque', 'none']);
});

test('round-1 frames are the lower third with the band or break placement', () => {
  const a = C.frameLayout('ig_square', 'banner_left', { title: 'T', credit: 'Photo: X', side: 'left', badge: { w: 100, h: 100 } }, narrow);
  const b = C.frameLayout('ig_square', 'banner_crest_right', { title: 'T', credit: 'Photo: X', side: 'right', badge: { w: 100, h: 100 } }, narrow);
  assert.equal(a.layout, 'lower_third');
  assert.equal(b.layout, 'lower_third');
  // band: centred on the band; break: rises out of it, bottom just under the band.
  assert.ok(Math.abs((a.badge.y + a.badge.h / 2) - (a.banner.y0 + a.banner.h / 2)) < 1);
  assert.ok(b.badge.y < b.banner.y0 && b.badge.y + b.badge.h > b.banner.y1);
  assert.ok(b.badge.h >= b.banner.h * 1.6 - 1 && b.badge.h <= b.banner.h * 1.8 + 1, 'break-out 1.6-1.8x band');
});

test('band heights are fixed (S < M < L) and the same whatever the title', () => {
  const o = t => ({ title: t, credit: 'Photo: Sparrow', side: 'left', badge: { w: 100, h: 100 } });
  const h = (band, t) => C.frameLayout('ig_square', 'lower_third', { ...o(t), band }, narrow).banner.h;
  assert.ok(h('S', 'Ditch') < h('M', 'Ditch') && h('M', 'Ditch') < h('L', 'Ditch'));
  assert.equal(h('M', 'Ditch'), h('M', 'Ditch Battle at the Old Mill'));
  // The top banner shares the grid.
  assert.equal(C.frameLayout('ig_square', 'top_banner', { ...o('Ditch'), band: 'M' }, narrow).banner.h, h('M', 'Ditch'));
});

test('a band grows only when the title would otherwise be cut', () => {
  const base = C.frameLayout('ig_square', 'lower_third', { title: 'Ditch', credit: 'Photo: X', side: 'left', badge: null }, narrow);
  const long = C.frameLayout('ig_square', 'lower_third', { title: TITLE, credit: CREDIT, side: 'left', badge: null, wordmark: WORDMARKS[2] }, wide);
  assert.ok(long.banner.h >= base.banner.h);
  assert.ok(!long.title.cut || long.title.lines.length === 2, 'a two-line title, ellipsized only past two lines');
});

test('the margin is 5% of the short side; the border rule sits half a margin in', () => {
  const L = C.frameLayout('landscape', 'lower_third', { title: 'T', credit: 'Photo: X', badge: null, border: 'keyline' }, narrow);
  assert.equal(L.m, 630 * 0.05);
  assert.equal(L.border.style, 'keyline');
  assert.equal(L.border.inset, L.m / 2);
  assert.equal(C.frameLayout('profile', 'none', { border: 'double' }, narrow).border.circle, true);
  assert.equal(C.frameLayout('landscape', 'none', { border: 'none' }, narrow).border, null);
});

test('side panel: always a full-height column (38%, 42% on portrait), lockup at the top, title at the foot', () => {
  const o = { title: 'Ditch Battle', credit: 'Photo: X', side: 'left', badge: { w: 100, h: 100 }, wordmark: WORDMARKS[2] };
  const land = C.frameLayout('landscape', 'side_panel', o, narrow);
  assert.equal(land.fills[0].x, 0);
  assert.equal(land.fills[0].w, Math.round(1200 * 0.38));
  assert.equal(land.photo.x, land.fills[0].w);
  const st = C.frameLayout('story', 'side_panel', o, narrow);
  assert.equal(st.fills[0].w, Math.round(1080 * 0.42));
  assert.equal(st.fills[0].h, 1920);
  const sq = C.frameLayout('ig_square', 'side_panel', o, narrow);
  assert.ok(sq.badge.y < 1080 * 0.2);
  assert.ok(Math.abs(sq.credit.box.y - (sq.title.box.y + sq.title.box.h) - sq.cm * 0.5) < 1, 'title at the foot');
  assert.equal(land.wordmark.arr, 'A');
  // Clear space under the lockup: half the shield's width (no cap).
  const lk = sq.wordmark;
  assert.ok(sq.title.box.y - (lk.y + lk.h) >= lk.shield.w * 0.5 - EPS);
});

test('split: side by side only wider than 1.15:1, else photo over a 45% colour field; stacked lockup (B)', () => {
  const o = { title: 'Ditch Battle', credit: 'Photo: X', side: 'right', badge: { w: 100, h: 120 }, wordmark: WORDMARKS[2] };
  const land = C.frameLayout('landscape', 'split', o, narrow);
  assert.equal(land.fills[0].w, 600);
  assert.equal(land.photo.w, 600);
  for (const size of ['ig_square', 'profile', 'ig_portrait', 'story']) {
    const L = C.frameLayout(size, 'split', o, narrow);
    assert.equal(L.photo.w, L.W, size + ' stacked');
  }
  assert.equal(land.wordmark.arr, 'B');
  // Side panel and split never share a shape.
  for (const size of ['ig_square', 'profile', 'story', 'ig_portrait']) {
    const a = C.frameLayout(size, 'side_panel', o, narrow).fills[0], b = C.frameLayout(size, 'split', o, narrow).fills[0];
    assert.ok(a.w !== b.w || a.h !== b.h, size);
  }
});

test('lockup: horizontal (A) switches to stacked (B) when the name needs more than two lines', () => {
  const short = C.frameLayout('landscape', 'corner_tag', { credit: 'Photo: X', side: 'left', badge: { w: 100, h: 120 }, wordmark: WORDMARKS[2] }, narrow);
  assert.equal(short.wordmark.arr, 'A');
  const name = short.texts.find(t => t.role === 'name');
  const rank = short.texts.find(t => t.role === 'rank');
  const art = short.wordmark.shield.art;
  // Name cap height 0.28-0.32x the shield; rank at half of it; gap 0.25x the shield's width.
  assert.ok(name.px * 0.7 >= 0.22 * art.h - 1 && name.px * 0.7 <= 0.32 * art.h + 1, 'name cap ' + name.px);
  // Rank at half the name's cap height, or at the caps floor when that is larger.
  assert.ok(rank.px <= name.px * 0.5 + 1 || rank.px === short.floors.caps);
  assert.ok(Math.abs(name.box.x - (short.wordmark.shield.x + short.wordmark.shield.w * 1.25)) < 1);
  assert.equal(rank.lines[0], 'BARONY OF');
  const longName = { rank: 'Barony of', name: 'The Exceedingly Long Name Of A Park That Goes On And On Forever More' };
  const long = C.frameLayout('landscape', 'corner_tag', { credit: 'Photo: X', side: 'left', badge: { w: 100, h: 120 }, wordmark: longName }, narrow);
  assert.equal(long.wordmark.arr, 'B');
  // Amtgard: no rank line.
  const am = C.frameLayout('ig_square', 'corner_tag', { credit: 'Photo: X', side: 'left', badge: { w: 100, h: 100 }, wordmark: WORDMARKS[1] }, narrow);
  assert.ok(!am.texts.some(t => t.role === 'rank'));
});

test('band layouts: kicker (C) on squarer sizes, A beside the shield on wide sizes, a lockup on the photo for the corner', () => {
  const o = { title: 'Ditch Battle', credit: 'Photo: X', side: 'left', badge: { w: 100, h: 100 }, wordmark: WORDMARKS[2] };
  const c = C.frameLayout('ig_square', 'lower_third', o, narrow);
  const name = c.texts.find(t => t.role === 'name');
  assert.ok(name && name.box.y >= c.banner.y0 && name.box.y + name.box.h <= c.banner.y1, 'in the band');
  assert.ok(name.box.y + name.box.h <= c.title.box.y + EPS, 'above the title');
  assert.ok(name.px >= Math.round(30 * c.s) && c.texts.find(t => t.role === 'rank').px >= Math.round(22 * c.s), 'kicker floors');
  for (const size of ['landscape', 'x_header', 'fb_cover']) {
    const a = C.frameLayout(size, 'lower_third', o, narrow);
    assert.equal(a.wordmark.arr, 'A-band', size);
    const n = a.texts.find(t => t.role === 'name');
    assert.ok(n.box.x < a.title.box.x, size + ': name on the shield side, title on the other');
  }
  const corner = C.frameLayout('ig_square', 'lower_third', { ...o, shield: { placement: 'corner' } }, narrow);
  const cn = corner.texts.find(t => t.role === 'name');
  assert.equal(cn.ink, 'photo');
  assert.ok(cn.box.y + cn.box.h <= corner.banner.y0);
  const off = C.frameLayout('ig_square', 'lower_third', { ...o, wordmark: null }, narrow);
  assert.ok(!off.texts.some(t => t.role === 'name' || t.role === 'rank'));
  const ev = C.frameLayout('ig_square', 'event_card', { ...o, date: { day: '14', mon: 'Jun' }, place: 'Leviathan Keep' }, narrow);
  assert.ok(!ev.texts.some(t => t.role === 'name'));
  assert.ok(ev.title.px >= Math.round(40 * ev.s));
});

test('the top banner sits flush with the top (12% down on a story); its rising shield hangs below', () => {
  const o = { title: 'T', credit: 'Photo: X', side: 'left', badge: { w: 100, h: 120 } };
  assert.equal(C.frameLayout('ig_square', 'top_banner', o, narrow).banner.y0, 0);
  assert.equal(C.frameLayout('story', 'top_banner', o, narrow).banner.y0, 1920 * 0.12);
  const br = C.frameLayout('ig_square', 'top_banner', { ...o, shield: { placement: 'break' } }, narrow);
  assert.ok(br.badge.y >= br.banner.y0 && br.badge.y + br.badge.h > br.banner.y1);
  const bd = C.frameLayout('ig_square', 'top_banner', { ...o, border: 'double' }, narrow);
  assert.equal(bd.banner.y0, bd.border.inner);
});

test('crest card: the group is one tracked caps line at 0.42x the title; the title leads', () => {
  for (const size of ['ig_square', 'landscape', 'x_header', 'story']) {
    const L = C.frameLayout(size, 'crest_card', { title: 'Preparing for Battle', credit: 'Photo: X', badge: { w: 900, h: 1000 }, wordmark: { rank: 'Kingdom of', name: 'Crystal Groves' } }, (t, px) => t.length * px * 0.55);
    const n = L.texts.find(t => t.role === 'name');
    assert.equal(n.lines[0], 'CRYSTAL GROVES', size);
    assert.ok(n.track > 0 && n.face === 'display', size + ' tracked caps in the display face');
    assert.ok(Math.abs(n.px - Math.max(Math.round(0.42 * L.title.px), Math.round(24 * L.s))) <= 1, size + ' name ' + n.px + ' title ' + L.title.px);
    assert.ok(L.title.px >= 1.4 * n.px, size);
  }
});

test('event card: a date tile and a place line; award card: rank, name, award inside a rule', () => {
  const ev = C.frameLayout('ig_square', 'event_card', { title: 'Winter Midreign', place: 'Leviathan Keep', date: { day: '14', mon: 'jun' }, credit: 'Photo: X', side: 'right', badge: { w: 100, h: 100 } }, narrow);
  assert.ok(ev.tile);
  assert.deepEqual(ev.texts.filter(t => t.ink === 'tile').map(t => t.lines[0]), ['14', 'JUN']);
  assert.ok(ev.texts.find(t => t.role === 'place').lines[0] === 'Leviathan Keep');
  const noDate = C.frameLayout('ig_square', 'event_card', { title: 'X', credit: 'Photo: X', badge: null }, narrow);
  assert.equal(noDate.tile, null);
  const aw = C.frameLayout('ig_portrait', 'award_card', { title: 'Jane Doe', rank: 'Sir', award: 'Knight of the Flame', credit: 'Photo: X', side: 'right', badge: { w: 100, h: 120 } }, narrow);
  const plate = aw.fills[0];
  assert.equal(plate.kind, 'plate');
  assert.ok(insideBox(aw.rules[0], plate));
  for (const t of aw.texts) assert.ok(insideBox(t.box, aw.rules[0]), t.role + ' inside the rule');
  assert.deepEqual(aw.texts.map(t => t.role).slice(0, 3), ['awardRank', 'title', 'award']);
  // The shield breaks over the plate's top edge.
  assert.ok(aw.badge.y < plate.y && aw.badge.y + aw.badge.h > plate.y);
});

test('crest card: blurred and tinted photo, the shield centred above the title', () => {
  const L = C.frameLayout('ig_square', 'crest_card', { title: 'Midreign', credit: 'Photo: X', badge: { w: 100, h: 120 }, wordmark: WORDMARKS[2] }, narrow);
  assert.equal(L.blur, true);
  assert.equal(L.fills[0].kind, 'tint');
  assert.ok(Math.abs(L.badge.x + L.badge.w / 2 - 540) < 1);
  assert.ok(L.title.box.y > L.badge.y + L.badge.h);
  const wideL = C.frameLayout('x_header', 'crest_card', { title: 'Midreign', credit: 'Photo: X', badge: { w: 100, h: 120 }, wordmark: WORDMARKS[2] }, narrow);
  assert.ok(wideL.title.box.x > wideL.badge.x + wideL.badge.w, 'wide: title beside the shield');
});

test('shield size S < M < L and backings enlarge the outer box', () => {
  const h = (size, backing) => C.frameLayout('ig_square', 'watermark', { credit: 'Photo: X', badge: { w: 100, h: 120 }, shield: { size, backing } }, narrow).badge;
  assert.ok(h('S').h < h('M').h && h('M').h < h('L').h);
  const ring = h('M', 'ring');
  assert.ok(ring.w > ring.art.w && ring.h > ring.art.h && ring.backing === 'ring');
  assert.equal(h('M', 'none').w, h('M', 'none').art.w);
});

test('regionCrop shows the crop at the same scale, centred, inside the crop', () => {
  const crop = { x: 100, y: 50, w: 1200, h: 630 };
  const r = C.regionCrop(crop, 1200, { x: 456, y: 0, w: 744, h: 630 });
  assert.equal(r.w, 744);
  assert.equal(r.h, 630);
  assert.equal(r.x + r.w / 2, 700);
  assert.ok(r.x >= crop.x && r.x + r.w <= crop.x + crop.w);
  // With a focal point: at its relative place in the crop, still inside it.
  const f = C.regionCrop({ x: 0, y: 0, w: 1080, h: 1920 }, 1080, { x: 0, y: 0, w: 1080, h: 1000 }, { x: 540, y: 480 });
  assert.equal(f.y, 0.25 * (1920 - 1000));
  const edge = C.regionCrop(crop, 1200, { x: 0, y: 0, w: 600, h: 630 }, { x: 99999, y: 0 });
  assert.equal(edge.x + edge.w, crop.x + crop.w);
});

test('autoSide puts the badge away from the focal point', () => {
  const crop = { x: 0, y: 0, w: 1000, h: 1000 };
  assert.equal(C.autoSide(crop, 0.2, 1000), 'right');
  assert.equal(C.autoSide(crop, 0.8, 1000), 'left');
  assert.equal(C.autoSide(crop, 0.5, 1000), 'left');
  // Within the crop, not the whole image.
  assert.equal(C.autoSide({ x: 500, y: 0, w: 500, h: 500 }, 0.6, 1000), 'right');
});

test('isFlatArt: a few flat colours vs a smooth gradient', () => {
  const flat = new Uint8ClampedArray(64 * 4);
  for (let i = 0; i < 64; i++) flat.set(i < 40 ? [200, 30, 30, 255] : [250, 210, 60, 255], i * 4);
  assert.equal(C.isFlatArt(flat), true);
  const grad = new Uint8ClampedArray(4096 * 4);
  for (let i = 0; i < 4096; i++) grad.set([i % 256, (i * 7) % 256, (i * 13) % 256, 255], i * 4);
  assert.equal(C.isFlatArt(grad), false);
  // Transparent pixels are ignored.
  assert.equal(C.isFlatArt(new Uint8ClampedArray(64 * 4)), false);
});

test('fitBox: steps down to fit the height, then keeps the lines that fit', () => {
  const t = 'one two three four five six seven eight nine ten';
  const a = C.fitBox(narrow, t, 200, 1000, 3, 40, 20);
  assert.ok(!a.cut && a.lines.length <= 3);
  const b = C.fitBox(narrow, t, 200, 30, 3, 40, 20);
  assert.equal(b.lines.length, 1);
  assert.ok(b.cut);
  assert.deepEqual(C.fitBox(narrow, t, 200, 10, 3, 40, 20).lines, []);
});

test('X header: panels keep their proportions of the full canvas; only text and the badge clear the avatar', () => {
  assert.deepEqual(C.contentBox('x_header'), { x: 0, y: 0, w: 1500, h: 500 });
  const A = C.avoidRect('x_header');
  assert.deepEqual(A, { x: 0, y: 350, w: 330, h: 150, kind: 'avatar' });
  for (const side of ['left', 'right']) {
    const o = { title: 'Ditch Battle', subtitle: 'Saturday muster', credit: 'Photo: Jenna', side, badge: { w: 100, h: 100 }, wordmark: WORDMARKS[2] };
    const sp = C.frameLayout('x_header', 'side_panel', o, narrow);
    assert.ok(Math.abs(sp.fills[0].w - 1500 * 0.38) <= 1, side + ' side panel ' + sp.fills[0].w);
    const sl = C.frameLayout('x_header', 'split', o, narrow);
    assert.ok(Math.abs(sl.fills[0].w - 750) <= 1 && Math.abs(sl.photo.w - 750) <= 1, side + ' split ' + sl.fills[0].w + '/' + sl.photo.w);
    for (const lay of LAYOUTS) {
      const L = C.frameLayout('x_header', lay, o, narrow);
      for (const t of L.texts) assert.ok(!overlaps(t.box, A), side + ' ' + lay + ' ' + t.role);
      if (L.badge) assert.ok(!overlaps(L.badge, A), side + ' ' + lay + ' badge');
    }
  }
  // Top-left content (the corner tag) stays on the grid.
  const ct = C.frameLayout('x_header', 'corner_tag', { credit: 'Photo: X', side: 'left', badge: { w: 100, h: 100 }, wordmark: WORDMARKS[2] }, narrow);
  assert.ok(Math.abs(ct.fills[0].x - ct.cm) < 1);
});

test('a long group name on a wide band falls back to the kicker instead of vanishing', () => {
  const o = { title: 'Ditch Battle', credit: 'Photo: X', side: 'left', badge: { w: 100, h: 100 }, wordmark: WORDMARKS[4] };
  for (const size of ['landscape', 'fb_cover', 'x_header', 'linkedin_banner']) {
    const L = C.frameLayout(size, 'lower_third', o, narrow);
    const n = L.texts.find(t => t.role === 'name');
    assert.ok(n, size + ': name shown');
    assert.equal(n.lines.join(' ').replace(/\s/g, ''), WORDMARKS[4].name.replace(/\s/g, ''), size);
  }
});

test('event card: the group name shows with the corner placement', () => {
  const L = C.frameLayout('ig_square', 'event_card', { title: 'Midreign', date: { day: '14', mon: 'Jun' }, credit: 'Photo: X', side: 'left', badge: { w: 100, h: 100 }, wordmark: WORDMARKS[2], shield: { placement: 'corner' } }, narrow);
  const n = L.texts.find(t => t.role === 'name');
  assert.ok(n && n.ink === 'photo');
});
