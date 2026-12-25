const test = require('node:test');
const assert = require('node:assert/strict');
const B = require('../../orkui/template/revised-frontend/script/imp/imp-brand-core.js');
const F = require('../../orkui/template/revised-frontend/script/imp/imp-fonts.js');

function file(w, h, transparent, ext) {
  return { url: '/f/' + w + 'x' + h, master: '/m/' + w + 'x' + h, thumb: '/t/' + w, w, h, transparent, ext: ext || (transparent ? 'png' : 'jpg') };
}
const brand = {
  v: 1,
  scope: { token: 'p123', level: 'park', name: 'Ambient Forest', rank: 'Barony of', fullName: 'Barony of Ambient Forest', shortName: 'Ambient Forest' },
  palette: [
    { key: 'c1', name: 'Royal Purple', hex: '#5e2d79', role: 'primary', from: 'p123' },
    { key: 'c2', name: 'Gold', hex: '#c9a227', role: 'secondary', from: 'p123' },
    { key: 'c3', name: 'Purple again', hex: '#5E2D79', role: 'accent', from: 'p123' }
  ],
  fill: { mode: 'custom', c1: '#5e2d79', c2: '#c9a227', dir: 'diagonal', stops: ['#5e2d79', '#c9a227'], angle: 135, from: 'p123' },
  fonts: { title: { key: 'cinzel', label: 'Cinzel', from: 'p123' }, body: { key: 'eb-garamond', label: 'EB Garamond', from: 'k12' }, note: 'Titles in Cinzel.', noteFrom: 'p123' },
  marks: [
    { id: 41, kind: 'logo', name: 'Royal Device', primary: true, clearSpace: 0.2, minPx: 64, minIn: 0.75, from: 'p123',
      versions: { full: file(1200, 1200, true), dark: file(1200, 1200, true), mono: null } },
    { id: 'orkh-k12', kind: 'heraldry', name: 'Heraldry (from the ORK)', primary: false, clearSpace: 0.1, minPx: 32, minIn: 0.5, from: 'k12',
      versions: { full: file(600, 700, false), dark: null, mono: file(600, 700, true) } }
  ],
  words: {
    taglines: [{ text: 'Foam and friendship', from: 'p123' }],
    hashtags: [
      { tag: 'AmbientForest', required: false, from: 'p123' },
      { tag: 'Amtgard', required: true, from: 'a' },
      { tag: 'CelestialKingdom', required: true, from: 'k12' }
    ],
    handles: [{ platform: 'instagram', label: 'Instagram', handle: 'ambientforest', url: 'https://www.instagram.com/ambientforest' }],
    alsoTag: [
      { platform: 'instagram', label: 'Instagram', handle: 'celestialkingdom', url: '', from: 'k12' },
      { platform: 'facebook', label: 'Facebook', handle: 'celestial', url: '', from: 'k12' },
      { platform: 'instagram', label: 'Instagram', handle: 'amtgard', url: '', from: 'a' },
      { platform: 'website', label: 'Website', handle: '', url: 'https://amtgard.com', from: 'a' }
    ],
    website: '', websiteFrom: '',
    about: [
      { one: 'A park.', short: 'Ambient Forest fights on Saturdays.', long: 'Long park text.', from: 'p123' },
      { one: 'A kingdom.', short: '', long: 'Long kingdom text.', from: 'k12' },
      { one: '', short: 'Amtgard is a game.', long: '', from: 'a' }
    ],
    requiredLines: []
  },
  sources: { p123: 'Barony of Ambient Forest', k12: 'Celestial Kingdom', a: 'Amtgard', default: 'ORK default' }
};
const noDarkBrand = Object.assign({}, brand, { marks: [Object.assign({}, brand.marks[0], { versions: { full: file(800, 800, true), dark: null, mono: null } })] });

// ---- marks ----
test('brandMarkFor: dark version on a color ground, full on a metal ground, mono on request', () => {
  assert.equal(B.brandMarkFor(brand, '#5e2d79').version, 'dark');
  assert.equal(B.brandMarkFor(brand, '#f2d24b').version, 'full');
  assert.equal(B.brandMarkFor(brand, '#5e2d79', { mono: true }).version, 'full');   // primary has no mono: falls back
  assert.equal(B.brandMarkFor(noDarkBrand, '#5e2d79').version, 'full');          // falls back
});
test('brandMarkFor: mono when the mark has one; markId picks the mark; file is the version', () => {
  const r = B.brandMarkFor(brand, '#5e2d79', { mono: true, markId: 'orkh-k12' });
  assert.equal(r.version, 'mono');
  assert.equal(r.mark.id, 'orkh-k12');
  assert.equal(r.file, brand.marks[1].versions.mono);
  assert.equal(B.brandMarkFor(brand, '#5e2d79', { markId: 41 }).mark.id, 41);
  assert.equal(B.brandMarkFor(brand, '#5e2d79', { markId: '41' }).mark.id, 41);
  assert.equal(B.brandMarkFor(brand, '#5e2d79', { markId: 999 }).mark.id, 41);  // unknown id: the primary
  assert.equal(B.brandMarkFor(brand, '#5e2d79', { markId: 'orkh-k12' }).version, 'full');   // no dark file
  assert.equal(B.brandMarkFor(brand, '#ffffff', { print: true }).file, brand.marks[0].versions.full);
});
test('downloadFile: full if transparent, else a transparent dark, else full', () => {
  assert.equal(B.downloadFile(brand.marks[0]), brand.marks[0].versions.full);
  const m = { versions: { full: file(10, 10, false), dark: file(10, 10, true), mono: null } };
  assert.equal(B.downloadFile(m), m.versions.dark);
  const o = { versions: { full: file(10, 10, false), dark: file(10, 10, false), mono: null } };
  assert.equal(B.downloadFile(o), o.versions.full);
  assert.equal(B.downloadFile(null), null);
});

// ---- fill, swatches, fonts ----
test('brandFill: custom, solid, tone and the floor', () => {
  assert.deepEqual(B.brandFill(brand), { mode: 'custom', c1: '#5e2d79', c2: '#c9a227', dir: 'diagonal' });
  assert.deepEqual(B.brandFill({ fill: { mode: 'solid', c1: '#9e1b1e', c2: '', dir: 'across' } }), { mode: 'solid', c1: '#9e1b1e', c2: '#3a6db5', dir: 'across' });
  assert.deepEqual(B.brandFill({ fill: { mode: 'tone', c1: '#1e6b3a', c2: '' } }), { mode: 'tone', c1: '#1e6b3a', c2: '#3a6db5', dir: 'across' });
  assert.deepEqual(B.brandFill({}), { mode: 'solid', c1: '#14285a', c2: '#3a6db5', dir: 'across' });
});
test('brandFill returns a fresh object each time', () => {
  const a = B.brandFill(null); a.c1 = '#000000';
  assert.equal(B.brandFill(null).c1, '#14285a');
});
test('brandSwatches: palette order, exact duplicates removed, label with HEX', () => {
  assert.deepEqual(B.brandSwatches(brand), [
    { hex: '#5e2d79', label: 'Royal Purple (#5E2D79)', role: 'primary' },
    { hex: '#c9a227', label: 'Gold (#C9A227)', role: 'secondary' }
  ]);
});
test('dropNear: drops hexes within RGB distance 24 of any brand hex', () => {
  assert.deepEqual(B.dropNear(['#5f2e7a', '#ffffff', '#c9a227', '#e0b840'], ['#5e2d79', '#c9a227']), ['#ffffff', '#e0b840']);
  assert.deepEqual(B.dropNear(['#101010'], []), ['#101010']);
  assert.deepEqual(B.dropNear(['#000000'], ['#0d0d0d']), []);   // distance 22.5
  assert.deepEqual(B.dropNear(['#000000'], ['#0e0e0e']), ['#000000']);           // distance 24.2
});
test('brandFonts: the brand keys, unknown -> Open Sans with missing', () => {
  const f = B.brandFonts(brand);
  assert.equal(f.title.key, 'cinzel'); assert.equal(f.body.key, 'eb-garamond');
  assert.equal(f.missing, false); assert.equal(f.note, 'Titles in Cinzel.');
  const g = B.brandFonts({ fonts: { title: { key: 'gone-face' }, body: { key: 'cinzel' }, note: '' } });
  assert.equal(g.title.key, 'open-sans'); assert.equal(g.body.key, 'cinzel'); assert.equal(g.missing, true);
});
test('FONTS, FONT_GROUPS and fontByKey read ImpFonts', () => {
  assert.equal(B.FONTS, F.FONTS); assert.equal(B.FONT_GROUPS, F.GROUPS);
  assert.equal(B.fontByKey('cinzel'), F.byKey('cinzel'));
  assert.equal(B.fontByKey('nope').key, 'open-sans');
});
test('SETUP_FONTS and PLATFORMS', () => {
  assert.deepEqual(B.SETUP_FONTS, ['open-sans', 'cinzel', 'marcellus-sc', 'eb-garamond', 'im-fell', 'grenze-gotisch', 'uncial-antiqua', 'metamorphous']);
  assert.deepEqual(B.PLATFORMS[0], { key: 'facebook', label: 'Facebook', icon: 'fa-facebook' });
  assert.deepEqual(B.PLATFORMS[B.PLATFORMS.length - 1], { key: 'website', label: 'Website', icon: 'fa-globe' });
});
test('brandIsFloor', () => {
  assert.equal(B.brandIsFloor(brand), false);
  assert.equal(B.brandIsFloor({ palette: [{ key: 'default', hex: '#14285a', role: 'primary', from: 'default' }] }), true);
  assert.equal(B.brandIsFloor({}), true);
});

// ---- words ----
test('sourceChip', () => {
  assert.equal(B.sourceChip(brand, 'p123'), '');
  assert.equal(B.sourceChip(brand, 'default'), 'ORK default');
  assert.equal(B.sourceChip(brand, 'a'), 'From Amtgard');
  assert.equal(B.sourceChip(brand, 'k12'), 'From the Celestial Kingdom');
  const t = Object.assign({}, brand, { sources: { k9: 'The Burning Lands' } });
  assert.equal(B.sourceChip(t, 'k9'), 'From The Burning Lands');
});
test('hashtagClean', () => {
  assert.deepEqual(B.hashtagClean(' #Ambient_Forest1 '), { ok: true, tag: 'Ambient_Forest1', error: '' });
  const bad = 'Hashtags use letters, numbers and underscores only, with no spaces.';
  assert.deepEqual(B.hashtagClean('Ambient Forest'), { ok: false, tag: '', error: bad });
  assert.equal(B.hashtagClean('##x').ok, false);
  assert.equal(B.hashtagClean('a'.repeat(60)).ok, true);
  assert.equal(B.hashtagClean('a'.repeat(61)).ok, false);
  assert.equal(B.hashtagClean('Forêt').ok, false);
  assert.equal(B.hashtagClean('').ok, false);
});
test('hashtagSuggest', () => {
  assert.equal(B.hashtagSuggest('Ambient Forest'), 'AmbientForest');
  assert.equal(B.hashtagSuggest("dragon's keep-north"), 'DragonsKeepNorth');
  assert.equal(B.hashtagSuggest('Forêt Noire'), 'ForetNoire');
  assert.equal(B.hashtagSuggest('word '.repeat(30)).length, 60);
  assert.equal(B.hashtagSuggest(''), '');
});
test('hashtagLine puts required tags first and adds the #', () => { assert.equal(B.hashtagLine(brand), '#Amtgard #CelestialKingdom #AmbientForest'); });
test('hashtagLine: requiredOnly and limit', () => {
  assert.equal(B.hashtagLine(brand, { requiredOnly: true }), '#Amtgard #CelestialKingdom');
  assert.equal(B.hashtagLine(brand, { limit: 2 }), '#Amtgard #CelestialKingdom');
  assert.equal(B.hashtagLine(brand, { limit: 0 }), '#Amtgard #CelestialKingdom #AmbientForest');
});
test('missingRequired: required tags not in the text, case-insensitive', () => {
  assert.deepEqual(B.missingRequired(brand, 'Come fight! #amtgard'), ['CelestialKingdom']);
  assert.deepEqual(B.missingRequired(brand, '#AMTGARD #celestialkingdom'), []);
  assert.deepEqual(B.missingRequired(brand, '#AmtgardLife'), ['Amtgard', 'CelestialKingdom']);   // a longer tag is not the tag
  assert.deepEqual(B.missingRequired(null, 'x'), []);
});
test('alsoTagLine: ancestors on that platform, nearest first', () => {
  assert.equal(B.alsoTagLine(brand, 'instagram'), '@celestialkingdom @amtgard');
  assert.equal(B.alsoTagLine(brand, 'facebook'), '@celestial');
  assert.equal(B.alsoTagLine(brand, 'tiktok'), '');
  assert.equal(B.alsoTagLine(brand, 'website'), 'https://amtgard.com');
  assert.equal(B.alsoTagLine(null, 'instagram'), '');
});
test('aboutStack: one entry per rung with text of that length', () => {
  assert.deepEqual(B.aboutStack(brand, 'short'), [
    { title: 'About Barony of Ambient Forest', text: 'Ambient Forest fights on Saturdays.', from: 'p123' },
    { title: 'About Amtgard', text: 'Amtgard is a game.', from: 'a' }
  ]);
  assert.deepEqual(B.aboutStack(brand, 'long').map(r => r.from), ['p123', 'k12']);
  assert.deepEqual(B.aboutStack(brand, 'one').map(r => r.text), ['A park.', 'A kingdom.']);
  assert.deepEqual(B.aboutStack(brand).map(r => r.from), ['p123', 'a']);   // default: short
});

// ---- print sizes and clear space ----
test('markPrintInches: long edge / 150, 1 decimal', () => {
  assert.equal(B.markPrintInches({ w: 1500, h: 900 }), 10);
  assert.equal(B.markPrintInches({ w: 400, h: 620 }), 4.1);
  assert.equal(B.markPrintInches(null), 0);
});
test('markDpi thresholds', () => { assert.equal(B.markDpi({ w: 1500, h: 900 }, 5).level, 'ok'); assert.equal(B.markDpi({ w: 700, h: 400 }, 5).level, 'warn'); assert.equal(B.markDpi({ w: 400, h: 300 }, 5).level, 'strong'); });
test('markDpi edges', () => {
  assert.deepEqual(B.markDpi({ w: 750, h: 100 }, 5), { dpi: 150, level: 'ok' });
  assert.deepEqual(B.markDpi({ w: 500, h: 100 }, 5), { dpi: 100, level: 'warn' });
  assert.deepEqual(B.markDpi({ w: 495, h: 100 }, 5), { dpi: 99, level: 'strong' });
});
test('markTooSmall against minPx and minIn', () => {
  const m = brand.marks[0];
  assert.equal(B.markTooSmall(m, { px: 63 }), true);
  assert.equal(B.markTooSmall(m, { px: 64 }), false);
  assert.equal(B.markTooSmall(m, { inches: 0.5 }), true);
  assert.equal(B.markTooSmall(m, { inches: 0.75 }), false);
  assert.equal(B.markTooSmall({}, { px: 1 }), false);
});
test('clearSpaceIssue: anything nearer than clearSpace x mark height', () => {
  const canvas = { x: 0, y: 0, w: 1000, h: 1000 };
  const mark = { x: 400, y: 400, w: 200, h: 100 };   // clear space 0.2 -> 20 px
  assert.equal(B.clearSpaceIssue(mark, [{ x: 0, y: 0, w: 100, h: 100 }], canvas, 0.2), false);
  assert.equal(B.clearSpaceIssue(mark, [{ x: 610, y: 420, w: 50, h: 20 }], canvas, 0.2), true);    // 10 px away
  assert.equal(B.clearSpaceIssue(mark, [{ x: 620, y: 420, w: 50, h: 20 }], canvas, 0.2), false);   // exactly 20 px
  assert.equal(B.clearSpaceIssue(mark, [{ x: 450, y: 450, w: 10, h: 10 }], canvas, 0.2), true);    // overlapping
  assert.equal(B.clearSpaceIssue({ x: 10, y: 400, w: 200, h: 100 }, [], canvas, 0.2), true);       // canvas edge
  assert.equal(B.clearSpaceIssue({ x: 10, y: 400, w: 200, h: 100 }, [], canvas, 0), false);
  assert.equal(B.clearSpaceIssue(mark, [null], null, 0.2), false);
});
test('squareBox: the mark centred in the square with its clear space', () => {
  const b = B.squareBox(200, 100, 0.25, 1080);   // needs 200+50 wide, 100+50 tall -> scale 1080/250
  assert.ok(Math.abs(b.w - 864) < 1e-9 && Math.abs(b.h - 432) < 1e-9);
  assert.ok(Math.abs(b.x - 108) < 1e-9 && Math.abs(b.y - 324) < 1e-9);
  const s = B.squareBox(100, 100, 0, 500);
  assert.deepEqual(s, { x: 0, y: 0, w: 500, h: 500 });
});

// ---- pixels ----
function img(w, h, fn) {
  const d = new Uint8ClampedArray(w * h * 4);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) { const c = fn(x, y); const i = (y * w + x) * 4; d[i] = c[0]; d[i + 1] = c[1]; d[i + 2] = c[2]; d[i + 3] = 255; }
  return d;
}
test('keyWhite keys an edge-connected white ground and leaves interior white', () => {
  // 9x9: white ground, a dark ring at 2..6, white inside at 4,4
  const w = 9, h = 9;
  const d = img(w, h, (x, y) => {
    const ring = x >= 2 && x <= 6 && y >= 2 && y <= 6 && !(x >= 3 && x <= 5 && y >= 3 && y <= 5);
    return ring ? [30, 30, 30] : [255, 255, 255];
  });
  assert.equal(B.keyWhite(d, w, h), true);
  assert.equal(d[(0 * w + 0) * 4 + 3], 0);          // ground keyed
  assert.equal(d[(4 * w + 4) * 4 + 3], 255);        // interior white kept
  assert.equal(d[(2 * w + 2) * 4 + 3], 255);        // the ring: dark, so fully opaque even at the edge
});
test('keyWhite fades a light fringe pixel and returns false on a dark corner', () => {
  const w = 5, h = 5;
  const d = img(w, h, (x, y) => (x === 2 && y === 2 ? [200, 200, 200] : [255, 255, 255]));
  assert.equal(B.keyWhite(d, w, h), true);
  assert.equal(d[(2 * w + 2) * 4 + 3], Math.round(255 * (55 / 90)));
  const e = img(w, h, (x, y) => (x === 0 && y === 0 ? [0, 0, 0] : [255, 255, 255]));
  const before = Array.from(e);
  assert.equal(B.keyWhite(e, w, h), false);
  assert.deepEqual(Array.from(e), before);            // untouched
});
test('monoThreshold: opaque pixels darker than cut -> black, the rest transparent', () => {
  const d = new Uint8ClampedArray([
    10, 10, 10, 255,      // dark, opaque -> black
    240, 240, 240, 255,   // light -> transparent
    10, 10, 10, 40,       // dark but transparent -> transparent
    100, 100, 100, 255    // exactly the cut -> transparent
  ]);
  const r = B.monoThreshold(d, 100);
  assert.equal(r, d);
  assert.deepEqual(Array.from(d), [0, 0, 0, 255, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
});
test('slug', () => {
  assert.equal(B.slug('Royal Device'), 'royal-device');
  assert.equal(B.slug('  Forêt -- Noire!! '), 'foret-noire');
  assert.equal(B.slug(''), 'brand');
});

// ---- the null brand (Plan Ruling P5) ----
test('a null brand answers as the floor', () => {
  assert.deepEqual(B.brandFill(null), { mode: 'solid', c1: '#14285a', c2: '#3a6db5', dir: 'across' });
  assert.equal(B.brandFonts(null).title.key, 'open-sans'); assert.deepEqual(B.brandSwatches(null), []); assert.equal(B.brandMarkFor(null, '#14285a').file, null);
});
test('a null brand: every other brand* answer', () => {
  assert.equal(B.brandFonts(null).body.key, 'open-sans');
  assert.equal(B.brandFonts(null).missing, false);
  assert.equal(B.brandIsFloor(null), true);
  assert.deepEqual(B.brandMarkFor(null, '#14285a'), { version: 'full', mark: null, file: null });
  assert.deepEqual(B.brandMarkFor(undefined, '#14285a', { mono: true }), { version: 'full', mark: null, file: null });
  assert.equal(B.hashtagLine(null), '');
  assert.deepEqual(B.aboutStack(null, 'short'), []);
  assert.deepEqual(B.aboutStack(null, 'long'), []);
  assert.equal(B.sourceChip(null, 'default'), 'ORK default');
});

// An opaque w x h image: white, then painted by at(x, y) -> [r, g, b] or null.
function whiteWith(w, h, at) {
  const d = new Uint8ClampedArray(w * h * 4).fill(255);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    const c = at(x, y);
    if (c) d.set([...c, 255], (y * w + x) * 4);
  }
  return d;
}
const inBox = (x, y, a, b) => x >= a && x < b && y >= a && y < b;

test('cutForDark takes the white box off a colored device and keeps the white inside it', () => {
  const d = whiteWith(40, 40, (x, y) => (inBox(x, y, 16, 24) ? null : inBox(x, y, 6, 34) ? [200, 30, 30] : null));
  assert.equal(B.cutForDark(d, 40, 40, '#111111'), true);
  assert.equal(d[3], 0, 'the corner is clear');
  assert.equal(d[(20 * 40 + 20) * 4 + 3], 255, 'a white charge stays');
});

test('cutForDark leaves the image alone when in doubt', () => {
  const doubts = {
    'black lettering would vanish': whiteWith(40, 40, (x, y) => (inBox(x, y, 6, 34) ? [0, 0, 0] : null)),
    'a white field open to the border would be lost': whiteWith(40, 40, (x, y) => (inBox(x, y, 6, 34) && !inBox(x, y, 8, 32) && !(y < 8 && x > 18 && x < 22) ? [200, 30, 30] : null)),
    'no white ground': whiteWith(40, 40, () => [200, 30, 30]),
    'a colored corner': whiteWith(40, 40, (x, y) => (x + y < 3 || inBox(x, y, 6, 34) ? [200, 30, 30] : null)),
    'hardly anything there': whiteWith(40, 40, (x, y) => (inBox(x, y, 19, 21) ? [200, 30, 30] : null)),
  };
  for (const [why, d] of Object.entries(doubts)) {
    const was = Array.from(d);
    assert.equal(B.cutForDark(d, 40, 40, '#111111'), false, why);
    assert.deepEqual(Array.from(d), was, why + ': pixels untouched');
  }
  const own = whiteWith(40, 40, (x, y) => (inBox(x, y, 6, 34) ? [200, 30, 30] : null));
  own[3] = 0;
  assert.equal(B.cutForDark(own, 40, 40, '#111111'), false, 'it already has its own cut-out');
});
