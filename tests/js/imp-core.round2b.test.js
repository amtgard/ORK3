const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

const px = (...rgba) => new Uint8ClampedArray(rgba);
const look = (o) => Object.assign({ kind: 'none', tint: '#14285a', strength: 1, brightness: 0, contrast: 0, saturation: 0, warmth: 0 }, o);
const narrow = (t, p) => t.length * p * 0.5;

// ---- looks ----

test('duotone: black to the dark colour (held to 28% L), white to the warm off-white', () => {
  const d = px(0, 0, 0, 255, 255, 255, 255, 255);
  C.applyLook(d, look({ kind: 'duotone', dark: '#14285a' }));
  assert.deepEqual(Array.from(d.slice(0, 3)), [0x14, 0x28, 0x5a], 'navy is already dark');
  assert.deepEqual(Array.from(d.slice(4, 7)), [0xf3, 0xec, 0xdf]);
  const or = C.hexToHsl(C.duotoneDark('#c9a227'));
  assert.ok(or[2] <= 0.283, 'a light pick is darkened: ' + or[2]);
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

test('fade into the photo: a lower band fades upward, a mid band both ways, a column toward the photo', () => {
  const W = 1080, H = 1080;
  const low = C.fadeRects({ x: 0, y: 900, w: W, h: 180 }, W, H, 0);
  assert.equal(low.length, 1);
  assert.equal(low[0].y0, 900); assert.ok(low[0].y1 < 900, 'fades up');
  assert.equal(low[0].h, Math.min(0.6 * 180, 0.12 * 1080));
  const mid = C.fadeRects({ x: 0, y: 1300, w: 1080, h: 170 }, 1080, 1920, 0);
  assert.equal(mid.length, 2, 'story band clear of the bottom fades both ways');
  const col = C.fadeRects({ x: 0, y: 0, w: 410, h: H }, W, H, 0);
  assert.equal(col.length, 1); assert.equal(col[0].x, 410); assert.ok(col[0].x1 > col[0].x0);
  const rcol = C.fadeRects({ x: 670, y: 0, w: 410, h: H }, W, H, 0);
  assert.equal(rcol[0].x1 < rcol[0].x0, true);
  // Inside a border the fill stops at its inner edge and still counts as touching it.
  const bi = 27;
  const inb = C.fadeRects({ x: bi, y: 880, w: W - 2 * bi, h: 173 }, W, H, bi);
  assert.equal(inb.length, 1);
  assert.equal(C.fadeRects({ x: 300, y: 300, w: 200, h: 200 }, W, H, 0).length, 0, 'a plate never fades');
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
