const test = require('node:test');
const assert = require('node:assert/strict');
const SB = require('../../orkui/template/revised-frontend/script/imp/imp-studio-brand.js');

function file(w, h, transparent, tag) {
  return { url: '/f/' + tag, master: '/m/' + tag, thumb: '/t/' + tag, w, h, transparent, ext: transparent ? 'png' : 'jpg' };
}
const brand = {
  v: 1,
  scope: { token: 'p123', level: 'park', name: 'Ambient Forest', rank: 'Barony of', fullName: 'Barony of Ambient Forest', shortName: 'Ambient Forest' },
  palette: [
    { key: 'c1', name: 'Royal Purple', hex: '#5e2d79', role: 'primary', from: 'p123' },
    { key: 'c2', name: 'Gold', hex: '#c9a227', role: 'secondary', from: 'p123' }
  ],
  fill: { mode: 'solid', c1: '#5e2d79', c2: '', dir: 'across', stops: ['#5e2d79'], angle: 90, from: 'p123' },
  fonts: { title: { key: 'cinzel', label: 'Cinzel', from: 'p123' }, body: { key: 'eb-garamond', label: 'EB Garamond', from: 'k12' }, note: '', noteFrom: '' },
  marks: [
    { id: 41, kind: 'logo', name: 'Royal Device', primary: true, internal: false, clearSpace: 0.2, from: 'p123',
      versions: { full: file(1200, 1200, true, 'full41'), dark: file(1200, 1200, true, 'dark41'), mono: null } },
    { id: 'orkh-k12', kind: 'heraldry', name: 'Heraldry (from the ORK)', primary: false, internal: false, clearSpace: 0.1, from: 'k12',
      versions: { full: file(600, 700, false, 'fullk12'), dark: null, mono: null } },
    { id: 52, kind: 'icon', name: 'Secret sketch', primary: false, internal: true, clearSpace: 0.1, from: 'p123',
      versions: { full: file(300, 300, true, 'full52'), dark: null, mono: null } }
  ],
  words: {
    hashtags: [{ tag: 'AmbientForest', required: false, from: 'p123' }, { tag: 'Amtgard', required: true, from: 'a' }],
    alsoTag: []
  },
  sources: { p123: 'Barony of Ambient Forest', k12: 'Celestial Kingdom', a: 'Amtgard', default: 'ORK default' }
};
// Nothing saved anywhere: the resolve's floor (navy, Open Sans, the heraldry chain).
const floor = {
  v: 1,
  scope: { token: 'p7' },
  palette: [{ key: 'c1', name: 'Navy', hex: '#14285a', role: 'primary', from: 'default' }],
  fill: { mode: 'solid', c1: '#14285a', c2: '', dir: 'across', from: 'default' },
  fonts: { title: { key: 'open-sans', from: 'default' }, body: { key: 'open-sans', from: 'default' } },
  marks: [{ id: 'orkh-p7', kind: 'heraldry', name: 'Heraldry', clearSpace: 0.1, from: 'p7',
    versions: { full: file(400, 400, false, 'park7'), dark: null, mono: null } }],
  words: { hashtags: [], alsoTag: [] },
  sources: { p7: 'Barony', default: 'ORK default' }
};

// ---- start ----
test('no brand anywhere: today\'s studio exactly', () => {
  assert.deepEqual(SB.start(null, '/park.png'), { fill: { mode: 'solid', c1: '#14285a', c2: '#3a6db5', dir: 'across' }, fontKey: 'grenze', markUrl: '/park.png', resetLabel: 'Back to navy', showBrandRow: false });   // today's badge chain, not the phoenix
});
test('a branded scope opens on its fill, font and primary mark', () => {
  const s = SB.start(brand, '/park.png');
  assert.equal(s.fill.c1, '#5e2d79'); assert.equal(s.fontKey, 'cinzel'); assert.equal(s.markUrl, brand.marks[0].versions.dark.url);
  assert.equal(s.resetLabel, 'Back to brand color'); assert.equal(s.showBrandRow, true);
});
test('the floor brand opens as today: navy, Open Sans, its heraldry, no brand row, "Back to navy"', () => {
  const s = SB.start(floor, '/park.png');
  assert.deepEqual(s.fill, { mode: 'solid', c1: '#14285a', c2: '#3a6db5', dir: 'across' });
  assert.equal(s.fontKey, 'grenze');
  assert.equal(s.markUrl, '/f/park7');
  assert.equal(s.resetLabel, 'Back to navy');
  assert.equal(s.showBrandRow, false);
});
test('a brand whose marks carry no file falls back to the badge chain', () => {
  const b = Object.assign({}, brand, { marks: [] });
  assert.equal(SB.start(b, '/park.png').markUrl, '/park.png');
});

// ---- reapply ----
test('reapply changes only what the user has not touched', () => {
  const d = SB.reapply({ fill: { c1: '#000000' }, font: 'rye', shield: { mark: '' } }, { fill: true, font: false, mark: false }, brand);
  assert.equal(d.fill.c1, '#000000'); assert.equal(d.font, 'cinzel');
});
test('reapply sets an untouched fill and mark back to automatic, and keeps a touched mark', () => {
  const doc = { fill: { mode: 'tone', c1: '#000000', c2: '#111111', dir: 'across' }, font: 'rye', shield: { size: 'L', mark: 'orkh-k12' }, title: 'Hi' };
  const a = SB.reapply(doc, { fill: false, font: true, mark: false }, brand);
  assert.deepEqual(a.fill, { mode: 'solid', c1: '#5e2d79', c2: '#3a6db5', dir: 'across' });
  assert.equal(a.font, 'rye');
  assert.equal(a.shield.mark, '');
  assert.equal(a.shield.size, 'L');
  assert.equal(a.title, 'Hi');
  const b = SB.reapply(doc, { fill: true, font: true, mark: true }, brand);
  assert.equal(b.shield.mark, 'orkh-k12');
  assert.equal(doc.fill.c1, '#000000', 'the input doc is not changed');
});
test('reapply: a picked mark the new brand no longer has goes back to automatic', () => {
  const d = SB.reapply({ fill: {}, font: 'rye', shield: { mark: 99 } }, { fill: true, font: true, mark: true }, brand);
  assert.equal(d.shield.mark, '');
});

// ---- mark, reset, fonts ----
test('markUrl follows the ground and the picked mark; no brand gives the fallback', () => {
  assert.equal(SB.markUrl(brand, '#5e2d79', '', '/x.png'), '/f/dark41');
  assert.equal(SB.markUrl(brand, '#f2d24b', '', '/x.png'), '/f/full41');
  assert.equal(SB.markUrl(brand, '#5e2d79', 'orkh-k12', '/x.png'), '/f/fullk12');
  assert.equal(SB.markUrl(null, '#5e2d79', '', '/x.png'), '/x.png');
});
test('resetFill: brand fill with a brand; today\'s navy (keeping the second color) without one or on the floor', () => {
  const cur = { mode: 'custom', c1: '#123456', c2: '#abcdef', dir: 'diagonal' };
  assert.deepEqual(SB.resetFill(brand, cur), { mode: 'solid', c1: '#5e2d79', c2: '#3a6db5', dir: 'across' });
  assert.deepEqual(SB.resetFill(null, cur), { mode: 'solid', c1: '#14285a', c2: '#abcdef', dir: 'diagonal' });
  assert.deepEqual(SB.resetFill(floor, cur), { mode: 'solid', c1: '#14285a', c2: '#abcdef', dir: 'diagonal' });
});
test('fontGroup: the brand title and body faces, once each; none on the floor or with no brand', () => {
  assert.deepEqual(SB.fontGroup(brand).map((f) => f.key), ['cinzel', 'eb-garamond']);
  const same = Object.assign({}, brand, { fonts: { title: { key: 'cinzel', from: 'p123' }, body: { key: 'cinzel', from: 'p123' } } });
  assert.deepEqual(SB.fontGroup(same).map((f) => f.key), ['cinzel']);
  assert.deepEqual(SB.fontGroup(floor), []);
  assert.deepEqual(SB.fontGroup(null), []);
});
test('accent: the accent color, else the secondary, else none', () => {
  const sw = SB.swatches(brand);
  const want = (sw.find(s => s.role === 'accent') || sw.find(s => s.role === 'secondary') || { hex: '' }).hex;
  assert.equal(SB.accent(brand), want);
  assert.equal(SB.accent(null), '');
  assert.equal(SB.accent(floor), '');
});
test('fontNote: says so when the brand font is not in the studio', () => {
  const odd = Object.assign({}, brand, { fonts: { title: { key: 'comic-papyrus', from: 'p123' }, body: { key: 'open-sans', from: 'default' } } });
  assert.equal(SB.fontNote(odd), "Your brand font isn't available here; using Open Sans.");
  assert.equal(SB.start(odd, '/p.png').fontKey, 'open-sans');
  assert.equal(SB.fontNote(brand), '');
  assert.equal(SB.fontNote(null), '');
});
test('markOptions: only with more than one public mark; the primary is automatic', () => {
  assert.deepEqual(SB.markOptions(brand), [
    { value: '', label: 'Royal Device (primary)' },
    { value: 'orkh-k12', label: 'Heraldry (from the ORK)' }
  ]);
  assert.deepEqual(SB.markOptions(floor), []);
  assert.deepEqual(SB.markOptions(null), []);
});

// ---- swatches ----
test('swatches: the brand colors, none on the floor; heraldry swatches near a brand color drop out', () => {
  assert.deepEqual(SB.swatches(brand).map((s) => s.hex), ['#5e2d79', '#c9a227']);
  assert.deepEqual(SB.swatches(floor), []);
  assert.deepEqual(SB.swatches(null), []);
  assert.deepEqual(SB.heraldryHexes(brand, ['#5e2d7a', '#00ff00']), ['#00ff00']);
  assert.deepEqual(SB.heraldryHexes(floor, ['#14285a', '#00ff00']), ['#14285a', '#00ff00']);
});

// ---- clear space ----
test('clearSpaceNote: a text box inside the mark\'s clear space is a note; the group-name lockup is not', () => {
  const name = { box: { x: 212, y: 100, w: 300, h: 40 } };
  const title = { box: { x: 215, y: 300, w: 300, h: 60 } };
  const L = { W: 1080, H: 1080, badge: { x: 100, y: 100, w: 100, h: 100, art: { x: 100, y: 100, w: 100, h: 100 } },
    texts: [name, title], wordmark: { texts: [name] } };
  // clear space 0.2 x 100 = 20: the title is 115 px away, the name 12 px (lockup, ignored).
  assert.equal(SB.clearSpaceNote(brand, '', L), '');
  const close = { box: { x: 210, y: 150, w: 100, h: 30 } };
  const L2 = Object.assign({}, L, { texts: [name, title, close] });
  assert.equal(SB.clearSpaceNote(brand, '', L2), "The mark sits closer to other things than your brand's clear space.");
  assert.equal(SB.clearSpaceNote(brand, '', Object.assign({}, L, { badge: { x: 5, y: 500, w: 100, h: 100 } })), "The mark sits closer to other things than your brand's clear space.", 'the canvas edge counts');
  assert.equal(SB.clearSpaceNote(floor, '', L2), '', 'no note on the floor');
  assert.equal(SB.clearSpaceNote(null, '', L2), '');
  assert.equal(SB.clearSpaceNote(brand, '', Object.assign({}, L2, { badge: null })), '');
});

// ---- hashtags ----
test('hashtags and the caption with hashtags: credit line first', () => {
  assert.equal(SB.hashtags(brand), '#Amtgard #AmbientForest');
  assert.equal(SB.hashtags(null), '');
  assert.equal(SB.captionWithTags('Photo: Ann', '#Amtgard'), 'Photo: Ann\n#Amtgard');
  assert.equal(SB.captionWithTags('', '#Amtgard'), '#Amtgard');
  assert.equal(SB.captionWithTags('Photo: Ann', '  '), 'Photo: Ann');
});
