const test = require('node:test');
const assert = require('node:assert/strict');
const zlib = require('node:zlib');
const S = require('../../orkui/template/revised-frontend/script/imp/imp-brand-sheet.js');
const K = require('../../orkui/template/revised-frontend/script/imp/imp-brand-kit.js');
const BC = require('../../orkui/template/revised-frontend/script/imp/imp-brand-core.js');

// A fake measure: every glyph is half the point size wide, whatever the face.
const measure = (text, face, pt) => text.length * pt * 0.5;
const texts = (r) => r.ops.filter((o) => o.type === 'text').map((o) => o.text);
const allText = (r) => r.ops.filter((o) => o.type === 'text' || o.type === 'sample').map((o) => o.text).join('\n');

function file(w, h, transparent, ext, tag) {
  const t = tag || (w + 'x' + h);
  return { url: '/f/' + t, master: '/m/' + t, thumb: '/t/' + t, w, h, transparent, ext: ext || (transparent ? 'png' : 'jpg') };
}
function mark(id, name, extra) {
  return Object.assign({
    id, kind: 'logo', name, primary: false, linked: false, internal: false, clearSpace: 0.1, minPx: 64, minIn: 0.75, blazon: '', from: 'p123',
    versions: { full: file(800, 600, true, 'png', id + '-full'), dark: file(800, 600, true, 'png', id + '-dark'), mono: null }
  }, extra || {});
}
function rule(kind, text, internal) { return { kind, text, internal: !!internal, from: 'p123' }; }

const fullBrand = {
  v: 1,
  scope: { token: 'p123', level: 'park', name: 'Ambient Forest', rank: 'Barony of', fullName: 'Barony of Ambient Forest', shortName: 'Ambient Forest' },
  etag: 'b-1', updated: '2026-12-07',
  palette: [
    { key: 'c1', name: 'Royal Purple', hex: '#5e2d79', rgb: [94, 45, 121], role: 'primary', print: 'Pantone 268 C', from: 'p123' },
    { key: 'c2', name: 'Gold', hex: '#c9a227', rgb: [201, 162, 39], role: 'secondary', print: 'Pantone 7555 C', from: 'p123' },
    { key: 'c3', name: 'Field Green', hex: '#2e6b3a', rgb: [46, 107, 58], role: 'accent', print: '', from: 'p123' }
  ],
  fill: { mode: 'solid', c1: '#5e2d79', c2: '', dir: 'across', stops: ['#5e2d79'], angle: 90, from: 'p123' },
  fonts: { title: { key: 'cinzel', label: 'Cinzel', from: 'p123' }, body: { key: 'eb-garamond', label: 'EB Garamond', from: 'k12' }, note: '', noteFrom: '' },
  marks: [
    mark(41, 'Royal Device', { primary: true, kind: 'heraldry', blazon: 'Purpure, a tree Or' }),
    mark(42, 'Wordmark', { kind: 'wordmark', versions: { full: file(1200, 300, true, 'png', '42-full'), dark: null, mono: file(1200, 300, true, 'png', '42-mono') } })
  ],
  words: {
    taglines: [{ text: 'Fight. Craft. Belong.', from: 'p123' }, { text: 'Since 1995.', from: 'p123' }],
    hashtags: [{ tag: 'AmbientForest', required: false, from: 'p123' }, { tag: 'Amtgard', required: true, from: 'a' }],
    handles: [{ platform: 'instagram', label: 'Instagram', handle: 'ambientforest', url: 'https://instagram.com/ambientforest' }],
    alsoTag: [],
    website: 'https://ambientforest.example', websiteFrom: 'own',
    about: [{ short: 'We meet on Sundays at Riverside Park for battle games and crafts.', long: '', one: '', from: 'p123' }],
    requiredLines: [{ text: 'Amtgard is a registered trademark.', from: 'a' }]
  },
  voice: {
    words: [], notes: [],
    rules: [rule('do', 'Use the device on a light ground.'), rule('dont', 'Stretch or recolor the device.')]
  },
  sources: { p123: 'Barony of Ambient Forest', k12: 'Kingdom of the Celestial Kingdom', a: 'Amtgard', default: 'Standard ORK look' },
  public: { on: true, listed: false, url: 'https://ork.amtgard.com/x' },
  lastChange: null
};

function clone(b) { return JSON.parse(JSON.stringify(b)); }

// Twelve rules (six Do, six Don't), each long enough to overflow the page.
const crowdedBrand = clone(fullBrand);
crowdedBrand.words.taglines.push({ text: 'Adventure awaits every Sunday.', from: 'p123' });
crowdedBrand.voice.rules = [];
for (let i = 1; i <= 6; i++) {
  crowdedBrand.voice.rules.push(rule('do', 'Do rule number ' + i + ' says a great deal about how the device and the colors are used on every flyer, post and banner.'));
  crowdedBrand.voice.rules.push(rule('dont', 'Never break rule number ' + i + ' which goes on at length about stretching, recoloring and crowding the device.'));
}
crowdedBrand.palette = [];
for (let i = 1; i <= 6; i++) crowdedBrand.palette.push({ key: 'c' + i, name: 'Color ' + i, hex: '#1' + i + '2' + i + '3' + i, role: 'accent', print: 'Pantone ' + i, from: 'p123' });

// So much About text that everything droppable goes and the About is cut.
const monsterBrand = clone(crowdedBrand);
monsterBrand.words.about = [{ short: Array(700).fill('word').join(' '), long: '', one: '', from: 'p123' }];

const brandWithInternal = clone(fullBrand);
brandWithInternal.voice.rules.push(rule('dont', 'Secret internal rule about the herald.', true));

function inside(r) {
  for (const o of r.ops) {
    assert.ok(o.x >= 36 && o.y >= 36 && o.x + o.w <= 576 + 1e-9 && o.y + o.h <= 756 + 1e-9, o.type + ' ' + JSON.stringify(o));
    if (o.type === 'text' || o.type === 'sample') assert.ok(o.pt >= 8, 'text at ' + o.pt + ' pt');
  }
}

// ---- layout ----

test('everything sits inside the 36 pt margins on one Letter page and no text is under 8 pt', () => {
  const r = S.layout(fullBrand, { includeInternal: false, hasQr: true, measure });
  assert.deepEqual(r.page, { w: 612, h: 792 });
  inside(r);
  assert.deepEqual(r.dropped, []);
});

test('crowded and overflowing brands still sit inside the margins with no text under 8 pt', () => {
  inside(S.layout(crowdedBrand, { hasQr: true, measure }));
  inside(S.layout(monsterBrand, { hasQr: true, includeInternal: true, measure }));
});

test('overflow drops rules from the last, then the third tagline, then RGB lines, then cuts the About', () => {
  assert.deepEqual(S.layout(crowdedBrand, { measure }).dropped.slice(0, 2), ['rule:12', 'rule:11']);
  const m = S.layout(monsterBrand, { hasQr: true, measure });
  const rules = [];
  for (let i = 12; i >= 1; i--) rules.push('rule:' + i);
  assert.deepEqual(m.dropped, rules.concat(['tagline:3', 'rgb', 'about']));
  const t = texts(m);
  assert.ok(!t.some((s) => /^RGB /.test(s)), 'no RGB line');
  assert.ok(!t.includes('Adventure awaits every Sunday.'), 'third tagline gone');
  assert.ok(t.includes('Fight. Craft. Belong.'));
  assert.ok(t.some((s) => /…$/.test(s)), 'the About ends with an ellipsis');
});

// A full required-lines ladder: three lines from each of the four rungs
// (park, principality, kingdom, Amtgard), each a long sentence.
function withLadder(base, words) {
  const b = clone(base);
  b.words.requiredLines = [];
  ['p123', 'pr9', 'k12', 'a'].forEach((from) => {
    for (let i = 1; i <= 3; i++) {
      const filler = 'this line must appear on every flyer, post, banner and sheet the group puts out'.split(' ');
      b.words.requiredLines.push({ text: 'Rung ' + from + ' line ' + i + ': ' + filler.slice(0, words).join(' ') + '.', from });
    }
  });
  return b;
}
const flat = (r) => r.ops.filter((o) => o.type === 'text').map((o) => o.text).join(' ');

test('a full required-lines ladder keeps every required line; hashtags, accounts and taglines go first, whole', () => {
  const b = withLadder(monsterBrand, 15);
  const r = S.layout(b, { hasQr: true, includeInternal: true, measure });
  inside(r);
  const after = r.dropped.filter((d) => !/^rule:/.test(d));
  assert.deepEqual(after, ['tagline:3', 'rgb', 'about', 'hashtags', 'accounts', 'taglines', 'wide']);
  const t = texts(r);
  b.words.requiredLines.forEach((l) => assert.ok(flat(r).indexOf(l.text) >= 0, 'required line kept whole: ' + l.text));
  assert.ok(t.includes('Words every post must carry'));
  // Whole sections went, not single lines of them.
  assert.ok(!t.some((s) => /^(Hashtags|Accounts|Taglines)$/.test(s) || /^Always use:|^Also:|^Instagram:|^Website:/.test(s)));
  assert.ok(!t.includes('Fight. Craft. Belong.'));
  // The About keeps one line, ended with an ellipsis; the QR stays.
  const about = r.ops.filter((o) => o.type === 'text' && /^word/.test(o.text));
  assert.equal(about.length, 1);
  assert.ok(/…$/.test(about[0].text));
  assert.equal(r.ops.filter((o) => o.type === 'qr').length, 1);
});

// The most the editor saves: three lines per rung, four rungs, 160
// characters each (ImpBrand::MAX_REQUIRED and its mb_strlen check).
const SENTENCE = ('Members must follow the published rules of play, respect the park, its neighbours and its landowners, and carry this notice on every page of the website and in print without change').split(' ');
function maxLadder(base) {
  const b = clone(base);
  b.words.requiredLines = [];
  ['p123', 'pr9', 'k12', 'a'].forEach((from) => {
    for (let i = 1; i <= 3; i++) {
      let text = 'R' + (b.words.requiredLines.length + 1) + ' ' + from + ':';
      let k = 0;
      while (text.length + 1 + SENTENCE[k % SENTENCE.length].length + 1 <= 160) text += ' ' + SENTENCE[k++ % SENTENCE.length];
      text += '.';
      b.words.requiredLines.push({ text, from });
    }
  });
  return b;
}
// The required-line ops, in order: everything between the heading and the
// QR caption or the footer rule.
function requiredOps(r) {
  const i = r.ops.findIndex((o) => o.type === 'text' && o.text === 'Required lines');
  return i < 0 ? [] : r.ops.slice(i + 1).filter((o) => o.type === 'text' && o.color === '#111111');
}

for (const includeInternal of [false, true]) {
  test('the saveable maximum (12 required lines of 160 characters, QR on' + (includeInternal ? ', internal' : '') + ') keeps every required line whole', () => {
    for (const base of [fullBrand, monsterBrand]) {
      const b = maxLadder(base);
      b.words.requiredLines.forEach((l) => assert.ok(l.text.length >= 150 && l.text.length <= 160, l.text.length));
      const r = S.layout(b, { hasQr: true, includeInternal, measure });
      inside(r);
      assert.ok(!r.dropped.includes('clip'), 'no clip: ' + r.dropped.join(','));
      assert.ok(!r.dropped.some((d) => /^required:/.test(d)), 'no required line dropped: ' + r.dropped.join(','));
      const all = flat(r);
      b.words.requiredLines.forEach((l) => assert.ok(all.indexOf(l.text) >= 0, 'required line kept whole: ' + l.text));
      assert.ok(!requiredOps(r).some((o) => /…$/.test(o.text)), 'no required line ends in an ellipsis');
    }
  });
}

test('optional items go before required lines; past them required lines go whole, from the last', () => {
  // A measure twice as wide as the test one: no page holds all twelve.
  const wide = (text, face, pt) => text.length * pt;
  const b = maxLadder(monsterBrand);
  const r = S.layout(b, { hasQr: true, includeInternal: true, measure: wide });
  inside(r);
  const after = r.dropped.slice(r.dropped.indexOf('wide'));
  assert.deepEqual(after.slice(0, 5), ['wide', 'qr', 'about:none', 'usage', 'font-samples']);
  const gone = after.slice(5);
  assert.ok(gone.length > 0 && !gone.includes('clip'), r.dropped.join(','));
  gone.forEach((d, i) => assert.equal(d, 'required:' + (12 - i)));
  assert.equal(r.ops.filter((o) => o.type === 'qr').length, 0);
  const all = flat(r);
  const kept = 12 - gone.length;
  b.words.requiredLines.forEach((l, i) => {
    if (i < kept) assert.ok(all.indexOf(l.text) >= 0, 'kept whole: ' + l.text);
    else assert.ok(all.indexOf(l.text.slice(0, 12)) < 0, 'dropped whole: ' + l.text);
  });
  assert.ok(!requiredOps(r).some((o) => /…$/.test(o.text)), 'no required line ends in an ellipsis');
});

test('the About is not cut when a taller words column beside it sets the height; it is never removed whole', () => {
  const b = withLadder(fullBrand, 10);
  const r = S.layout(b, { hasQr: true, measure });
  inside(r);
  // Past the RGB lines with no About cut (it was never the tallest column):
  // hashtags, then accounts, whole; the taglines stay once the rest fits.
  assert.deepEqual(r.dropped.filter((d) => !/^rule:/.test(d)), ['rgb', 'hashtags', 'accounts']);
  assert.ok(texts(r).includes('Fight. Craft. Belong.') && texts(r).includes('Since 1995.'));
  const all = flat(r);
  assert.ok(all.indexOf('We meet on Sundays at Riverside Park for battle games and crafts.') >= 0, 'the About whole');
  b.words.requiredLines.forEach((l) => assert.ok(all.indexOf(l.text) >= 0, 'required line kept: ' + l.text));
});

test('the full brand keeps every RGB line, tagline and rule', () => {
  const t = texts(S.layout(fullBrand, { measure }));
  assert.ok(t.includes('RGB 94, 45, 121'));
  assert.ok(t.includes('HEX #5E2D79'));
  assert.ok(t.includes('Print: Pantone 268 C'));
  assert.ok(t.includes('Fight. Craft. Belong.') && t.includes('Since 1995.'));
  assert.ok(t.some((s) => s.indexOf('Use the device on a light ground.') >= 0));
  assert.ok(t.some((s) => s.indexOf('Stretch or recolor the device.') >= 0));
});

test('internal items appear only with includeInternal, under the internal heading', () => {
  const plain = S.layout(brandWithInternal, { measure });
  assert.ok(!texts(plain).includes('Internal: not for distribution'));
  assert.ok(allText(plain).indexOf('Secret internal rule') < 0);
  const inner = S.layout(brandWithInternal, { includeInternal: true, measure });
  const t = texts(inner);
  assert.ok(t.includes('Internal: not for distribution'));
  assert.ok(allText(inner).indexOf('Secret internal rule') >= 0);
  const head = inner.ops.find((o) => o.text === 'Internal: not for distribution');
  const secret = inner.ops.find((o) => o.text && o.text.indexOf('Secret internal rule') >= 0);
  assert.ok(head.y < secret.y, 'the internal heading heads the page');
  assert.ok(inner.ops.filter((o) => o.type !== 'rect').every((o) => o.y >= head.y));
});

test('no qr op without hasQr; with it one square qr op and its caption', () => {
  assert.ok(!S.layout(fullBrand, { measure }).ops.some((o) => o.type === 'qr'));
  const r = S.layout(fullBrand, { hasQr: true, measure });
  const q = r.ops.filter((o) => o.type === 'qr');
  assert.equal(q.length, 1);
  assert.equal(q[0].w, q[0].h);
  assert.ok(texts(r).includes('Scan for our brand guide'));
  const off = clone(fullBrand); off.public = { on: false, listed: false, url: '' };
  assert.ok(texts(S.layout(off, { hasQr: true, measure })).includes('Scan to find us'));
});

test('the primary mark shows on light and on dark, with the version brandMarkFor picks', () => {
  const marks = S.layout(fullBrand, { measure }).ops.filter((o) => o.type === 'mark');
  assert.equal(marks.length, 2);
  assert.equal(marks[0].version, 'full');
  assert.equal(marks[0].url, '/m/41-full');
  assert.equal(marks[1].version, 'dark');
  assert.equal(marks[1].url, '/m/41-dark');
  // Fitted inside its tile at the file's aspect ratio (800 x 600).
  assert.ok(Math.abs(marks[0].w / marks[0].h - 800 / 600) < 1e-6);
});

test('fonts: samples are set in the brand title and body faces; labels name them', () => {
  const r = S.layout(fullBrand, { measure });
  const samples = r.ops.filter((o) => o.type === 'sample');
  assert.ok(samples.some((o) => o.face === 'cinzel' && o.text === 'Ambient Forest'));
  assert.ok(samples.some((o) => o.face === 'eb-garamond'));
  assert.ok(texts(r).includes('Titles: Cinzel'));
  assert.ok(texts(r).includes('Body: EB Garamond'));
  assert.ok(r.ops.filter((o) => o.type === 'text').every((o) => o.face === 'open-sans'));
});

test('hashtags mark the required ones; accounts, website, About, required lines and the footer date', () => {
  const t = texts(S.layout(fullBrand, { measure }));
  assert.ok(t.includes('Always use: #Amtgard'));
  assert.ok(t.includes('Also: #AmbientForest'));
  assert.ok(t.includes('Instagram: @ambientforest'));
  assert.ok(t.includes('Website: https://ambientforest.example'));
  assert.ok(t.includes('About Barony of Ambient Forest'));
  assert.ok(t.includes('Amtgard is a registered trademark.'));
  assert.ok(t.includes('Updated December 7, 2026'));
  const none = clone(fullBrand); none.updated = '';
  assert.ok(!texts(S.layout(none, { measure })).some((s) => /^Updated/.test(s)));
});

test('swatches carry the exact palette colors', () => {
  const rects = S.layout(fullBrand, { measure }).ops.filter((o) => o.type === 'rect').map((o) => o.color);
  assert.ok(rects.includes('#5e2d79') && rects.includes('#c9a227') && rects.includes('#2e6b3a'));
});

test('a null brand lays out as the floor without throwing', () => {
  const r = S.layout(null, { measure });
  inside(r);
});

// ---- qrRects ----

test('qrRects: vector modules inside a 4-module quiet zone, runs merged per row', () => {
  const rows = ['1110111', '0000000', '1010101'];
  const op = { type: 'qr', x: 100, y: 200, w: 75, h: 75 };
  const rects = S.qrRects(op, { size: 3, rows: ['110', '000', '101'] });
  const m = 75 / (3 + 8);
  assert.equal(rects.length, 3);
  assert.deepEqual(rects[0], { x: 100 + 4 * m, y: 200 + 4 * m, w: 2 * m, h: m });
  assert.ok(rects.every((r) => r.x >= 100 + 4 * m - 1e-9 && r.x + r.w <= 175 - 4 * m + 1e-9));
  assert.equal(S.qrRects(op, { size: 7, rows }).length, 2 + 4);
  assert.deepEqual(S.qrRects(op, null), []);
});

// ---- packManifest ----

const twoMarksSameName = clone(fullBrand);
twoMarksSameName.marks = [
  mark(41, 'Royal Device', { primary: true }),
  mark(43, 'Royal Device', { versions: { full: file(500, 500, false, 'png', '43-full'), dark: file(500, 500, false, 'jpg', '43-dark'), mono: file(500, 500, true, 'png', '43-mono') } }),
  mark(44, 'Herald Seal', { internal: true })
];
twoMarksSameName.voice.rules = [rule('dont', 'Never stretch the device.'), rule('dont', 'Never share the herald seal.', true), rule('do', 'Leave space around it.')];

test('packManifest: names, de-duplication, internal marks excluded, colors.txt and USAGE.txt', () => {
  const names = S.packManifest(twoMarksSameName, {}).map((f) => f.name);
  assert.ok(names.includes('royal-device-full.png') && names.includes('royal-device-2-full.png'));
  assert.ok(names.includes('colors.txt') && names.includes('USAGE.txt'));
  assert.deepEqual(names, [
    'royal-device-full.png', 'royal-device-dark.png', 'royal-device-square-1080.png',
    'royal-device-2-full.png', 'royal-device-2-dark.jpg', 'royal-device-2-mono.png', 'royal-device-2-square-1080.png',
    'colors.txt', 'USAGE.txt'
  ]);
  assert.equal(new Set(names).size, names.length);
  assert.ok(!names.some((n) => n.indexOf('herald-seal') === 0), 'internal mark excluded by default');
  const inner = S.packManifest(twoMarksSameName, { includeInternal: true }).map((f) => f.name);
  assert.ok(inner.includes('herald-seal-full.png') && inner.includes('herald-seal-square-1080.png'));
});

test('packManifest: file entries point at the master; the square is a transparent 1080 with squareBox', () => {
  const m = S.packManifest(twoMarksSameName, {});
  const full = m.find((f) => f.name === 'royal-device-full.png');
  assert.equal(full.kind, 'file');
  assert.equal(full.url, '/m/41-full');
  const sq = m.find((f) => f.name === 'royal-device-square-1080.png');
  assert.equal(sq.kind, 'square');
  assert.equal(sq.size, 1080);
  assert.equal(sq.url, '/m/41-full');
  assert.deepEqual(sq.box, BC.squareBox(800, 600, 0.1, 1080));
  // Opaque full and dark: the square uses downloadFile, which falls back to full.
  const sq2 = m.find((f) => f.name === 'royal-device-2-square-1080.png');
  assert.equal(sq2.url, '/m/43-full');
});

test('packManifest: colors.txt and USAGE.txt contents', () => {
  const m = S.packManifest(twoMarksSameName, {});
  const colors = m.find((f) => f.name === 'colors.txt');
  assert.equal(colors.kind, 'text');
  assert.ok(colors.text.indexOf('Royal Purple') >= 0);
  assert.ok(colors.text.indexOf('HEX #5E2D79') >= 0);
  assert.ok(colors.text.indexOf('RGB 94, 45, 121') >= 0);
  assert.ok(colors.text.indexOf('Print match: Pantone 268 C') >= 0);
  assert.ok(colors.text.indexOf('Field Green') >= 0);
  const usage = m.find((f) => f.name === 'USAGE.txt').text;
  assert.ok(usage.indexOf('Royal Device') >= 0);
  assert.ok(usage.indexOf('Leave empty space around the logo: 10% of its height on every side.') >= 0);
  assert.ok(usage.indexOf('Smallest size: 0.75 in in print, 64 px on screen.') >= 0);
  assert.ok(usage.indexOf('Never stretch the device.') >= 0);
  assert.ok(usage.indexOf('Never share the herald seal.') < 0, 'internal Don\'t rules stay out');
  assert.ok(usage.indexOf('Leave space around it.') < 0, 'only Don\'t rules');
  assert.ok(usage.indexOf('Herald Seal') < 0);
  assert.ok(usage.indexOf('Internal: not for distribution') < 0);
  const inner = S.packManifest(twoMarksSameName, { includeInternal: true }).find((f) => f.name === 'USAGE.txt').text;
  assert.ok(inner.indexOf('Internal: not for distribution') === 0);
  assert.ok(inner.indexOf('Herald Seal') >= 0);
  const blazon = clone(twoMarksSameName);
  blazon.marks[0].blazon = 'Purpure, a tree Or';
  assert.ok(S.packManifest(blazon, {}).find((f) => f.name === 'USAGE.txt').text.indexOf('Blazon: Purpure, a tree Or') >= 0);
});

// ---- ImpBrandKit (node-testable parts) ----

test('fileNames use the slug of the short name', () => {
  assert.deepEqual(K.fileNames(fullBrand), { sheet: 'ambient-forest-brand-sheet.pdf', logos: 'ambient-forest-logos.zip' });
  assert.deepEqual(K.fileNames(null), { sheet: 'brand-brand-sheet.pdf', logos: 'brand-logos.zip' });
});

const JPEG = new Uint8Array([0xFF, 0xD8, 0xFF, 0xE0, 0x00, 0x10, 0x4A, 0x46, 0x49, 0x46, 0x00, 0x80, 0xFE, 0xFF, 0xD9]);
function strip(w, h, yPt, hPt, v) {
  const rgba = new Uint8Array(w * h * 4);
  for (let i = 0; i < rgba.length; i += 4) { rgba[i] = v; rgba[i + 1] = 255 - v; rgba[i + 2] = 7; rgba[i + 3] = 255; }
  return { rgba, w, h, yPt, hPt, jpeg: JPEG };
}
function imageDicts(pdf) {
  const s = Buffer.from(pdf).toString('latin1');
  return s.split('/Subtype /Image').slice(1).map((x) => x.slice(0, x.indexOf('stream')));
}

test('buildSheet: with deflate every strip is a lossless FlateDecode image and the QR is vector', async () => {
  const strips = [strip(6, 4, 0, 396, 10), strip(6, 4, 396, 396, 200)];
  const qrRects = [{ x: 400, y: 600, w: 3, h: 3 }];
  const pdf = await K.buildSheet({ strips, qrRects, info: { Title: 'Ambient Forest brand sheet', Author: 'Barony of Ambient Forest' } },
    { deflate: (b) => zlib.deflateSync(b) });
  const s = Buffer.from(pdf).toString('latin1');
  assert.ok(s.startsWith('%PDF-1.4'));
  const dicts = imageDicts(pdf);
  assert.equal(dicts.length, 2);
  assert.ok(dicts.every((d) => d.indexOf('/FlateDecode') >= 0));
  assert.ok(s.indexOf('/DCTDecode') < 0);
  assert.ok(s.indexOf('/MediaBox [0 0 612 792]') >= 0);
  assert.ok(/400 189 3 3 re/.test(s), 'QR rect in points, flipped to bottom-left');
  assert.ok(s.indexOf('(Ambient Forest brand sheet)') >= 0);
  // The flate data inflates to Up-predicted RGB rows.
  const at = s.indexOf('/FlateDecode');
  const start = s.indexOf('stream\n', at) + 7;
  const len = Number(/\/Length (\d+)/.exec(s.slice(at))[1]);
  const raw = zlib.inflateSync(Buffer.from(pdf.slice(start, start + len)));
  assert.equal(raw.length, (1 + 6 * 3) * 4);
  assert.equal(raw[0], 0);
  assert.equal(raw[1], 10);
});

test('buildSheet: without a deflate function the strips are JPEG', async () => {
  const pdf = await K.buildSheet({ strips: [strip(6, 4, 0, 792, 10)], qrRects: [], info: { Title: 'T' } }, {});
  const dicts = imageDicts(pdf);
  assert.equal(dicts.length, 1);
  assert.ok(dicts[0].indexOf('/DCTDecode') >= 0);
  assert.ok(Buffer.from(pdf).toString('latin1').indexOf('/FlateDecode') < 0);
});

test('packFiles: builds a store zip from the manifest through the injected fetch and square makers', async () => {
  const manifest = S.packManifest(twoMarksSameName, {});
  const fetched = [];
  const zip = await K.packFiles(manifest, {
    fetch: (url) => { fetched.push(url); return Promise.resolve(new Uint8Array([1, 2, 3])); },
    square: (entry) => Promise.resolve(new Uint8Array([9, entry.size & 255]))
  });
  assert.ok(zip instanceof Uint8Array);
  const s = Buffer.from(zip).toString('latin1');
  for (const f of manifest) assert.ok(s.indexOf(f.name) >= 0, f.name);
  assert.deepEqual(fetched, ['/m/41-full', '/m/41-dark', '/m/43-full', '/m/43-dark', '/m/43-mono']);
  assert.ok(s.indexOf('Royal Purple') >= 0, 'colors.txt is stored as text');
});

test('packFiles: a file that cannot be fetched rejects with its name', async () => {
  const manifest = S.packManifest(fullBrand, {});
  await assert.rejects(K.packFiles(manifest, {
    fetch: () => Promise.reject(new Error('404')),
    square: () => Promise.resolve(new Uint8Array([1]))
  }), /royal-device-full\.png/);
});

test('packManifest: only a mark whose white box could be cut gets a no-background copy, and only it is called transparent', () => {
  const plain = S.packManifest(twoMarksSameName, {}).find((f) => f.name === 'USAGE.txt').text;
  assert.ok(plain.indexOf('royal-device-square-1080.png (profile picture, transparent ground)') >= 0);
  assert.ok(plain.indexOf('royal-device-2-square-1080.png (profile picture)') >= 0, 'an opaque file is not called transparent');
  const m = S.packManifest(twoMarksSameName, { cuts: { '/m/43-full': {} } });
  const cut = m.filter((f) => f.kind === 'cut');
  assert.deepEqual(cut.map((f) => f.name), ['royal-device-2-no-background.png']);
  assert.equal(m.find((f) => f.name === 'royal-device-2-square-1080.png').cut, true);
  assert.ok(m.find((f) => f.name === 'USAGE.txt').text.indexOf('royal-device-2-square-1080.png (profile picture, transparent ground)') >= 0);
  assert.ok(m.some((f) => f.name === 'royal-device-2-full.png' && f.kind === 'file'), 'the original stays in the pack');
});
