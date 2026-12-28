const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const px = (...rgba) => new Uint8ClampedArray(rgba);
const look = (o) => Object.assign({ kind: 'none', tint: '#14285a', strength: 1, brightness: 0, contrast: 0, saturation: 0, warmth: 0 }, o);
const narrow = (t, p) => t.length * p * 0.5;

// ---- looks ----

test('duotone: black to the dark colour (held to 22% L), white to the warm off-white', () => {
  const d = px(0, 0, 0, 255, 255, 255, 255, 255);
  C.applyLook(d, look({ kind: 'duotone', dark: '#14285a' }));
  assert.deepEqual(Array.from(d.slice(0, 3)), [0x14, 0x28, 0x5a], 'navy is already dark');
  assert.deepEqual(Array.from(d.slice(4, 7)), [0xf3, 0xec, 0xdf]);
  const or = C.hexToHsl(C.duotoneDark('#c9a227'));
  assert.ok(or[2] <= 0.225, 'a light pick is darkened to ~22% L: ' + or[2]);
});

test('saturation -1 is greyscale, +1 pushes channels apart', () => {
  const g = px(200, 100, 50, 255);
  C.applyLook(g, look({ saturation: -1 }));
  assert.ok(Math.abs(g[0] - g[1]) <= 1 && Math.abs(g[1] - g[2]) <= 1, Array.from(g));
  const s = px(150, 100, 80, 255);
  C.applyLook(s, look({ saturation: 1 }));
  assert.ok(s[0] > 150 && s[2] < 80, Array.from(s));
});

test('warmth raises red and lowers blue (and the reverse when cool)', () => {
  const w = px(100, 100, 100, 255);
  C.applyLook(w, look({ warmth: 0.5 }));
  assert.deepEqual(Array.from(w), [120, 104, 80, 255]);
  const c = px(100, 100, 100, 255);
  C.applyLook(c, look({ warmth: -0.5 }));
  assert.deepEqual(Array.from(c), [80, 96, 120, 255]);
});

test('lookIsNeutral covers every pixel adjustment', () => {
  assert.equal(C.lookIsNeutral(look({})), true);
  assert.equal(C.lookIsNeutral(look({ kind: 'sepia', strength: 0 })), true);
  for (const k of ['saturation', 'warmth', 'brightness', 'contrast']) assert.equal(C.lookIsNeutral(look({ [k]: 0.1 })), false, k);
  assert.equal(C.lookIsNeutral(look({ kind: 'duotone' })), false);
});

test('scrim: bottom rises over 60% of the region, top falls, full is flat, capped at 80%', () => {
  const R = { x: 0, y: 0, w: 1000, h: 500 };
  const b = C.scrimSpec('bottom', 0.5, R);
  assert.deepEqual(b.rect, { x: 0, y: 200, w: 1000, h: 300 });
  assert.equal(b.y0, 500); assert.equal(b.y1, 200);
  assert.equal(b.stops[0][1], 0.5); assert.equal(b.stops[b.stops.length - 1][1], 0);
  const t = C.scrimSpec('top', 0.5, R);
  assert.deepEqual(t.rect, { x: 0, y: 0, w: 1000, h: 300 });
  assert.ok(t.y0 < t.y1);
  const f = C.scrimSpec('full', 2, R);
  assert.equal(f.stops[0][1], 0.8, 'capped');
  assert.equal(C.scrimSpec('off', 0.5, R), null);
  assert.equal(C.scrimSpec('bottom', 0, R), null);
});

test('vignette darkens from 45% of the half-diagonal to the corners', () => {
  const v = C.vignetteSpec(1, { x: 10, y: 20, w: 300, h: 400 });
  assert.equal(v.cx, 160); assert.equal(v.cy, 220);
  assert.equal(v.r1, 250); assert.equal(v.r0, 112.5);
  assert.equal(v.stops[1][1], 0.7);
  assert.equal(C.vignetteSpec(0, { x: 0, y: 0, w: 1, h: 1 }), null);
});

// ---- colour ----

test('HSL round-trips the tinctures', () => {
  for (const t of C.TINCTURES) assert.equal(C.hslToHex(...C.hexToHsl(t.hex)), t.hex, t.key);
});

test('tone-on-tone: one hue, 8-12% L apart, darker first, kept in range', () => {
  for (const hex of ['#14285a', '#9e1b1e', '#c9a227', '#000000', '#ffffff', '#1e6b3a']) {
    const [lo, hi] = C.toneStops(hex);
    const a = C.hexToHsl(lo), b = C.hexToHsl(hi), o = C.hexToHsl(hex);
    const dl = b[2] - a[2];
    assert.ok(dl >= 0.075 && dl <= 0.125, hex + ' spread ' + dl);
    if (o[1] > 0.05) assert.ok(Math.abs(a[0] - o[0]) < 4 && Math.abs(b[0] - o[0]) < 4, hex + ' keeps its hue');
    assert.ok(a[2] >= 0.015 && b[2] <= 0.985, hex + ' in range');
  }
});

test('tinctures: the seven, metals are or and argent, gules and azure as specified', () => {
  assert.deepEqual(C.TINCTURES.map(t => t.key), ['or', 'argent', 'gules', 'azure', 'vert', 'purpure', 'sable']);
  assert.equal(C.TINCTURES.find(t => t.key === 'gules').hex, '#9e1b1e');
  assert.equal(C.TINCTURES.find(t => t.key === 'azure').hex, '#1f3f7a');
  for (const t of C.TINCTURES) assert.equal(C.isMetal(t.hex), t.metal, t.key);
});

test('tincture clash: never on a pure tincture, warns on a mid-tone and on a metal-to-colour gradient', () => {
  for (const t of C.TINCTURES) assert.equal(C.tinctureClash([t.hex]).clash, false, t.key);
  for (const t of C.TINCTURES) assert.equal(C.tinctureClash(C.toneStops(t.hex)).clash, false, t.key + ' tone-on-tone');
  assert.equal(C.tinctureClash(['#14285a']).clash, false, 'navy');
  const mid = C.tinctureClash(['#c08040']);
  assert.equal(mid.clash, true, 'dark text on a mid brown');
  assert.equal(mid.textMetal, false);
  assert.equal(C.tinctureClash(['#c9a227', '#9e1b1e']).clash, true, 'or to gules');
  assert.equal(C.nearestTincture('#a01010').key, 'gules');
});

function paint(w, h, fn) {
  const d = new Uint8ClampedArray(w * h * 4);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    const c = fn(x, y), i = (y * w + x) * 4;
    d[i] = c[0]; d[i + 1] = c[1]; d[i + 2] = c[2]; d[i + 3] = c[3] == null ? 255 : c[3];
  }
  return d;
}

test('heraldry palette: colours by area, ignoring transparent and white ground, near shades folded', () => {
  // 64x64: white ground (top rows), transparent corner, a big blue field with
  // JPEG-ish noise, a red bend, a small gold charge, a speck of green (<3%).
  const d = paint(64, 64, (x, y) => {
    if (y < 8) return [255, 255, 255];
    if (x < 6 && y > 56) return [0, 0, 0, 0];
    if (x === 63 && y === 63) return [0, 200, 0];
    if (x >= 40 && x < 52 && y >= 40 && y < 52) return [201, 162, 39];
    if (Math.abs(x - y) < 6) return [158, 27, 30];
    return [31 + ((x * 7 + y) % 9), 63, 122 - ((x + y) % 7)];
  });
  const p = C.extractPalette(d, 5);
  assert.equal(p.length, 3, JSON.stringify(p));
  const near = (hex, ref) => { const a = parseInt(hex.slice(1), 16), b = parseInt(ref.slice(1), 16); return Math.abs((a >> 16) - (b >> 16)) < 12 && Math.abs(((a >> 8) & 255) - ((b >> 8) & 255)) < 12 && Math.abs((a & 255) - (b & 255)) < 12; };
  assert.ok(near(p[0], '#233f78'), 'blue first: ' + p[0]);
  assert.ok(near(p[1], '#9e1b1e'), 'red second: ' + p[1]);
  assert.ok(near(p[2], '#c9a227'), 'gold third: ' + p[2]);
  assert.deepEqual(C.extractPalette(paint(8, 8, () => [255, 255, 255]), 5), [], 'all ground');
  assert.deepEqual(C.extractPalette(paint(8, 8, () => [0, 0, 0, 0]), 5), [], 'all transparent');
  assert.ok(C.extractPalette(paint(40, 40, (x) => [x * 6, 255 - x * 6, (x * 37) % 255]), 5).length <= 5, 'at most five');
});

test('fade into the photo: only toward the main photo area, at least 20% of the short side, eased', () => {
  const W = 1080, H = 1080;
  // A lower third with a 100px (9%) sliver of photo under it: fade up, fill the sliver.
  const low = C.fadeRects({ x: 0, y: 820, w: W, h: 160 }, W, H, 0);
  assert.equal(low.fades.length, 1);
  assert.equal(low.fades[0].y0, 820); assert.equal(low.fades[0].y1, 820 - 216, 'fades up 20% of the short side');
  assert.deepEqual(low.solids, [{ x: 0, y: 980, w: W, h: 100 }], 'the sliver under the band runs solid to the edge');
  // Story band clear of the bottom 20% (384px): fade only up (the main area); the large strip below stays photo.
  const mid = C.fadeRects({ x: 0, y: 1360, w: 1080, h: 170 }, 1080, 1920, 0);
  assert.equal(mid.fades.length, 1); assert.ok(mid.fades[0].y1 < mid.fades[0].y0, 'up');
  assert.equal(mid.solids.length, 0);
  // Columns fade toward the photo.
  const col = C.fadeRects({ x: 0, y: 0, w: 410, h: H }, W, H, 0);
  assert.equal(col.fades.length, 1); assert.equal(col.fades[0].x, 410); assert.ok(col.fades[0].x1 > col.fades[0].x0);
  const rcol = C.fadeRects({ x: 670, y: 0, w: 410, h: H }, W, H, 0);
  assert.ok(rcol.fades[0].x1 < rcol.fades[0].x0);
  // Inside a border the fill stops at its inner edge and still counts as touching it.
  const bi = 27;
  const inb = C.fadeRects({ x: bi, y: 880, w: W - 2 * bi, h: 173 }, W, H, bi);
  assert.equal(inb.fades.length, 1);
  assert.equal(C.fadeRects({ x: 300, y: 300, w: 200, h: 200 }, W, H, 0).fades.length, 0, 'a plate never fades');
  // Eased stops: 1, .8@.25, .45@.5, .15@.8, 0.
  assert.deepEqual(C.FADE_STOPS, [[0, 1], [0.25, 0.8], [0.5, 0.45], [0.8, 0.15], [1, 0]]);
});

test('fade: a lone side of 15% or more is the main area and fades; a band at the very edge never fades outward', () => {
  // Top banner on a 1500x500 header: 100px below = 20% of H -> main side, fades down, capped by the room.
  const r = C.fadeRects({ x: 0, y: 0, w: 1500, h: 400 }, 1500, 500, 0);
  assert.equal(r.fades.length, 1);
  assert.equal(r.fades[0].h, 100, 'capped at the room left');
  assert.equal(r.solids.length, 0);
  // 60px below (12%): a sliver, filled solid; no fade at all.
  const s = C.fadeRects({ x: 0, y: 0, w: 1500, h: 440 }, 1500, 500, 0);
  assert.equal(s.fades.length, 0);
  assert.deepEqual(s.solids, [{ x: 0, y: 440, w: 1500, h: 60 }]);
});

// ---- fit and orientation ----

test('orientation: dims swap on quarter turns; the focal point turns and flips with the image', () => {
  assert.deepEqual(C.orientDims(4000, 3000, 90), { w: 3000, h: 4000 });
  assert.deepEqual(C.orientDims(4000, 3000, 180), { w: 4000, h: 3000 });
  assert.deepEqual(C.orientFocal(0.2, 0.3, 0, false), { x: 0.2, y: 0.3 });
  assert.deepEqual(C.orientFocal(0.2, 0.3, 90, false), { x: 0.7, y: 0.2 });
  assert.deepEqual(C.orientFocal(0.2, 0.3, 180, false), { x: 0.8, y: 0.7 });
  const f270 = C.orientFocal(0.2, 0.3, 270, false);
  assert.ok(Math.abs(f270.x - 0.3) < 1e-9 && Math.abs(f270.y - 0.8) < 1e-9);
  assert.ok(Math.abs(C.orientFocal(0.2, 0.3, 0, true).x - 0.8) < 1e-9);
  // Four quarter turns come back.
  let p = { x: 0.13, y: 0.71 };
  for (let i = 0; i < 4; i++) p = C.orientFocal(p.x, p.y, 90, false);
  assert.ok(Math.abs(p.x - 0.13) < 1e-9 && Math.abs(p.y - 0.71) < 1e-9);
});

test('flipCrop mirrors the view; twice is the same crop', () => {
  const c = { x: 100, y: 50, w: 800, h: 800 };
  const f = C.flipCrop(c, 3000);
  assert.deepEqual(f, { x: 2100, y: 50, w: 800, h: 800 });
  assert.deepEqual(C.flipCrop(f, 3000), c);
});

test('fit: a portrait photo sits whole on the 1500x500 X header, centred; cover fills the region', () => {
  const R = { x: 0, y: 0, w: 1500, h: 500 };
  const P = C.fitRect(3000, 4000, R);
  assert.equal(P.h, 500); assert.equal(P.w, 375);
  assert.equal(P.x, (1500 - 375) / 2); assert.equal(P.y, 0);
  const cv = C.coverCrop(3000, 4000, R);
  assert.equal(cv.w, 3000); assert.equal(cv.h, 1000); assert.equal(cv.y, 1500);
  const L = C.fitRect(4000, 2000, { x: 10, y: 0, w: 1080, h: 1080 });
  assert.equal(L.w, 1080); assert.equal(L.h, 540); assert.equal(L.y, 270);
});

// ---- history ----

test('history: steps undo and redo in order; a new change clears redo', () => {
  const h = C.createHistory({ window: 1000 });
  assert.equal(h.record('a', 'b', null, 0), true);
  assert.equal(h.record('b', 'c', null, 10), true);
  assert.equal(h.canUndo(), true);
  assert.equal(h.undo('c'), 'b');
  assert.equal(h.undo('b'), 'a');
  assert.equal(h.undo('a'), null);
  assert.equal(h.redo('a'), 'b');
  assert.equal(h.canRedo(), true);
  h.record('b', 'x', null, 20);
  assert.equal(h.canRedo(), false, 'a new change drops the redo branch');
  assert.equal(h.record('x', 'x', null, 30), false, 'no change, no step');
});

test('history: a drag or slider coalesces into one step until sealed or paused', () => {
  const h = C.createHistory({ window: 1000 });
  h.record('s0', 's1', 'crop:ig_square', 0);
  h.record('s1', 's2', 'crop:ig_square', 300);
  h.record('s2', 's3', 'crop:ig_square', 1200);   // within 1s of the last move: still one step
  assert.equal(h.undo('s3'), 's0');
  assert.equal(h.canUndo(), false);
  const g = C.createHistory({ window: 1000 });
  g.record('a', 'b', 'look:bright', 0);
  g.seal();                                         // pointer up
  g.record('b', 'c', 'look:bright', 100);
  g.record('c', 'd', 'look:bright', 3000);          // a pause
  g.record('d', 'e', 'look:contrast', 3100);        // another control
  assert.equal(g.undo('e'), 'd');
  assert.equal(g.undo('d'), 'c');
  assert.equal(g.undo('c'), 'b');
  assert.equal(g.undo('b'), 'a');
});

test('history: the limit drops the oldest steps', () => {
  const h = C.createHistory({ limit: 3 });
  ['a', 'b', 'c', 'd', 'e'].reduce((p, n, i) => { h.record(p, n, null, i); return n; });
  assert.equal(h.undo('e'), 'd');
  assert.equal(h.undo('d'), 'c');
  assert.equal(h.undo('c'), 'b');
  assert.equal(h.undo('b'), null);
});

// ---- issues and alt text ----

const base = { credit: 'Photo: Jenna', side: 'left', badge: { w: 400, h: 400 }, wordmark: { rank: 'Barony of', name: 'Ambient Forest' } };

test('layoutIssues: a title that fits is clean; a long one on a small size is flagged shortened', () => {
  const ok = C.frameLayout('ig_square', 'lower_third', Object.assign({ title: 'Preparing for Battle' }, base), narrow);
  assert.deepEqual(C.layoutIssues(ok, { title: 'Preparing for Battle' }), []);
  const long = 'An Exceedingly Long Title '.repeat(12).trim();
  const L = C.frameLayout('linkedin_banner', 'lower_third', Object.assign({ title: long }, base), narrow);
  const iss = C.layoutIssues(L, { title: long });
  assert.equal(iss.length, 1);
  assert.equal(iss[0].role, 'title');
  assert.equal(iss[0].kind, 'shortened');
});

test('layoutIssues: fields the layout does not use are never flagged', () => {
  const L = C.frameLayout('ig_square', 'lower_third', Object.assign({ title: 'Hi', subtitle: 'Not on this layout' }, base), narrow);
  assert.deepEqual(C.layoutIssues(L, { title: 'Hi', subtitle: 'Not on this layout' }), []);
});

test('imageWords + altText: description, tags, then the words on the image in reading order', () => {
  const L = C.frameLayout('ig_square', 'event_card', Object.assign({ title: 'Winter Feast', place: "Angler's Rift", date: { day: '14', mon: 'JUN' } }, base), narrow);
  const words = C.imageWords(L);
  assert.equal(words[0], 'Winter Feast');
  assert.ok(words.includes('14 JUN'));
  assert.ok(words.includes("Angler's Rift"));
  assert.equal(words[words.length - 1], 'Photo: Jenna');
  const alt = C.altText({ description: 'Fighters lace armor before a field battle', photoTitle: 'Preparing for Battle', tags: ['armor', 'field-battle'], words });
  assert.ok(alt.startsWith('Fighters lace armor before a field battle.'), alt);
  assert.ok(alt.includes('Shows: armor, field battle.'), alt);
  assert.ok(alt.includes('Text on the image: “Winter Feast”'), alt);
  assert.ok(alt.endsWith('“Photo: Jenna”.'), alt);
});

test('altText: falls back to the title, trims a long description, drops repeated words', () => {
  assert.equal(C.altText({ photoTitle: 'Preparing for Battle', words: ['Preparing for Battle', 'preparing for battle', 'Photo: J'] }),
    'Preparing for Battle. Text on the image: “Preparing for Battle”, “Photo: J”.');
  const long = C.altText({ description: 'word '.repeat(100) });
  assert.ok(long.length < 240 && long.includes('…'), long);
  assert.equal(C.altText({}), 'A photo.');
  assert.equal(C.altText({ photoTitle: 'X', tags: [{ name: 'tag-one' }] }), 'X. Shows: tag one.');
});

test('imageWords reads a shortened title and the cased group name in full', () => {
  const long = 'An Exceedingly Long Title '.repeat(12).trim();
  const L = C.frameLayout('linkedin_banner', 'lower_third', Object.assign({ title: long }, base), narrow);
  assert.ok(L.title.lines.join(' ').endsWith('…'));
  const w = C.imageWords(L, { title: long, rank: 'Barony of', name: 'Ambient Forest' });
  assert.equal(w[0], long);
  assert.ok(!w.some(x => x.includes('…')), JSON.stringify(w));
});

// ---- fix round 1 ----

test('photoTextInk: white on the photo; on the colour edge it takes the fill readable ink', () => {
  const fit = { x: 390, y: 0, w: 300, h: 1920 };   // a portrait photo fitted whole on a story, argent edges
  const inPhoto = C.photoTextInk({ x: 420, y: 1700, w: 200, h: 30 }, fit, ['#ecebe6']);
  assert.equal(inPhoto.color, '#ffffff'); assert.equal(inPhoto.on, 'photo');
  const onEdge = C.photoTextInk({ x: 700, y: 1800, w: 300, h: 30 }, fit, ['#ecebe6']);
  assert.equal(onEdge.on, 'fill');
  assert.equal(onEdge.color, '#111111', 'dark credit on argent, not white on white');
  assert.match(onEdge.halo, /255,255,255/);
  const straddle = C.photoTextInk({ x: 600, y: 1800, w: 300, h: 30 }, fit, ['#14285a']);
  assert.equal(straddle.on, 'fill'); assert.equal(straddle.color, '#ffffff');
  assert.equal(C.photoTextInk({ x: 0, y: 0, w: 10, h: 10 }, null, ['#ecebe6']).color, '#ffffff', 'no fitted rect (fill/blur): photo ink');
});

test('unorientRect inverts every turn and flip (corners map back through orientFocal)', () => {
  const W = 4000, H = 3000;
  for (const rot of [0, 90, 180, 270]) for (const flip of [false, true]) {
    const d = C.orientDims(W, H, rot);
    const r = { x: 0.13 * d.w, y: 0.21 * d.h, w: 0.4 * d.w, h: 0.3 * d.h };
    const o = C.unorientRect(r, W, H, rot, flip);
    assert.ok(o.x >= -1e-6 && o.y >= -1e-6 && o.x + o.w <= W + 1e-6 && o.y + o.h <= H + 1e-6, 'inside the source ' + rot + flip);
    const pts = [[o.x, o.y], [o.x + o.w, o.y], [o.x, o.y + o.h], [o.x + o.w, o.y + o.h]]
      .map(([x, y]) => C.orientFocal(x / W, y / H, rot, flip)).map(p => [p.x * d.w, p.y * d.h]);
    const xs = pts.map(p => p[0]), ys = pts.map(p => p[1]);
    const near = (a, b) => Math.abs(a - b) < 1e-6;
    assert.ok(near(Math.min(...xs), r.x) && near(Math.max(...xs), r.x + r.w), 'x ' + rot + ' ' + flip);
    assert.ok(near(Math.min(...ys), r.y) && near(Math.max(...ys), r.y + r.h), 'y ' + rot + ' ' + flip);
  }
  assert.deepEqual(C.unorientRect({ x: 0, y: 0, w: 3000, h: 1000 }, 4000, 3000, 90, false), { x: 0, y: 0, w: 1000, h: 3000 });
});

test('rimColor: the mean of the opaque pixels next to transparency; null for a badge with no clear edge', () => {
  // 20x20: transparent ground, a 12x12 red square (rim) with a gold centre.
  const d = paint(20, 20, (x, y) => {
    if (x < 4 || y < 4 || x >= 16 || y >= 16) return [0, 0, 0, 0];
    if (x >= 7 && x < 13 && y >= 7 && y < 13) return [201, 162, 39];
    return [216, 40, 26];
  });
  assert.equal(C.rimColor(d, 20, 20, 2), '#d8281a');
  assert.equal(C.rimColor(paint(8, 8, () => [10, 20, 30]), 8, 8, 2), null, 'opaque all over');
});

// The Crystal Groves phoenix, keyed off its white ground in the studio: its
// rim as the studio measured it (round2b-fix1 report).
const PHOENIX_RIM = '#e93d14';
test('badgeSeparation: the phoenix blends into #FE0000 and gules, stands off azure and navy; edge colour by the fill', () => {
  const red = C.badgeSeparation(PHOENIX_RIM, ['#fe0000']);
  assert.equal(red.ok, false); assert.equal(red.edge, '#1b1b1b', 'sable on the light red');
  const gules = C.badgeSeparation(PHOENIX_RIM, ['#9e1b1e']);
  assert.equal(gules.ok, false, JSON.stringify(gules)); assert.equal(gules.edge, '#ecebe6', 'argent on dark gules');
  assert.equal(C.badgeSeparation(PHOENIX_RIM, ['#1f3f7a']).ok, true);
  assert.equal(C.badgeSeparation(PHOENIX_RIM, ['#14285a']).ok, true);
  assert.equal(C.badgeSeparation(PHOENIX_RIM, C.toneStops('#9e1b1e')).ok, false, 'tone-on-tone gules too');
  assert.equal(C.badgeSeparation(null, ['#fe0000']).ok, true, 'unknown rim: no edge');
  // Red on green of equal luminance (1.6:1) is lost to red-green colour blindness: edged too.
  assert.equal(C.badgeSeparation(PHOENIX_RIM, ['#1e6b3a']).ok, false, 'vert: isoluminant');
  for (const t of C.TINCTURES.filter(t => !['gules', 'vert'].includes(t.key))) {
    assert.equal(C.badgeSeparation(PHOENIX_RIM, [t.hex]).ok, true, 'the phoenix stands off ' + t.key);
  }
  assert.equal(C.badgeSeparation('#1f3f7a', ['#1e3a70']).ok, false, 'blue on near-identical blue (ΔE)');
});

test('heraldry swatches: tuned (hue kept, saturation capped, banner lightness), deduped, the contrasting one first', () => {
  const sw = C.heraldrySwatches(['#fe0000', '#ff6400', '#c30000', '#ffa300']);
  assert.ok(sw.length >= 2 && sw.length <= 4);
  for (const s of sw) {
    const h = C.hexToHsl(s.hex);
    assert.ok(h[1] <= 0.751, s.hex + ' saturation ' + h[1]);
    assert.ok(h[2] >= 0.215 && h[2] <= 0.625, s.hex + ' lightness ' + h[2]);
    const raw = C.hexToHsl(s.raw);
    assert.ok(Math.abs(h[0] - raw[0]) < 3, s.hex + ' keeps the hue of ' + s.raw);
  }
  assert.equal(sw.filter(s => s.raw === '#c30000' || s.raw === '#fe0000').length, 1, 'the two reds tune to one swatch');
  assert.equal(sw[0].raw, '#ffa300', 'gold leads: it contrasts most with the red phoenix');
  assert.equal(C.tuneColor('#fafafa'), '#ecebe6', 'near white is argent');
  const dark = C.hexToHsl(C.tuneColor('#050505'));
  assert.ok(dark[2] >= 0.075 && dark[2] <= 0.205);
  for (const t of C.TINCTURES.filter(t => !t.metal && t.key !== 'sable')) {
    const h = C.hexToHsl(C.tuneColor(t.hex));
    assert.ok(h[2] >= 0.215 && h[2] <= 0.425, t.key);
  }
});

test('fitArea: a whole-photo fit sits clear of a band, on its larger side', () => {
  const R = { x: 0, y: 0, w: 1080, h: 1080 };
  assert.deepEqual(C.fitArea(R, [{ kind: 'band', x: 0, y: 860, w: 1080, h: 160 }]), { x: 0, y: 0, w: 1080, h: 860 });
  assert.deepEqual(C.fitArea(R, [{ kind: 'band', x: 0, y: 0, w: 1080, h: 160 }]), { x: 0, y: 160, w: 1080, h: 920 });
  assert.deepEqual(C.fitArea(R, [{ kind: 'panel', x: 0, y: 0, w: 400, h: 1080 }]), R, 'panels already narrow the region');
  assert.deepEqual(C.fitArea(R, []), R);
  // Through frameLayout: the lower third's band.
  const L = C.frameLayout('x_header', 'lower_third', Object.assign({ title: 'Hi' }, base), narrow);
  const A = C.fitArea(L.photo, L.fills), band = L.fills.find(f => f.kind === 'band');
  assert.ok(A.y + A.h <= band.y + 1e-6 || A.y >= band.y + band.h - 1e-6, 'clear of the band');
});
