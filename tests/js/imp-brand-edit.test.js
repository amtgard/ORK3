const test = require('node:test');
const assert = require('node:assert/strict');
const mod = require('../../orkui/template/revised-frontend/script/imp/imp-brand-edit.js');
const E = mod.ImpBrandEditCore;

/** A resolved brand (brand-design §5) for park p7 under kingdom k3, inheriting the kingdom's colors. */
function brand(over) {
  return Object.assign({
    v: 1,
    scope: { token: 'p7', level: 'park', name: 'Ambient Forest', rank: 'Barony of', fullName: 'Barony of Ambient Forest', shortName: '' },
    own: { any: false, palette: false, fonts: false, marks: false, words: false, voice: false },
    palette: [
      { key: 'c1', name: 'Royal Purple', hex: '#5e2d79', role: 'primary', from: 'k3' },
      { key: 'c2', name: 'Gold', hex: '#c9a227', role: 'secondary', from: 'k3' }
    ],
    fonts: { title: { key: 'cinzel', label: 'Cinzel', from: 'k3' }, body: { key: 'open-sans', label: 'Open Sans', from: 'default' } },
    marks: [],
    words: { hashtags: [] },
    sources: { p7: 'Barony of Ambient Forest', k3: 'Kingdom of the Celestial Kingdom', a: 'Amtgard', default: 'ORK default' }
  }, over || {});
}

test('the node export is ImpBrandEditCore, and the module itself is the same object', () => {
  assert.equal(typeof E, 'object');
  assert.equal(mod, E);
  ['paletteFromSwatches', 'setupDefaults', 'dirty'].forEach((f) => assert.equal(typeof E[f], 'function', f));
});

// ---- paletteFromSwatches ----------------------------------------------------

test('paletteFromSwatches: first color is Primary, at most 6, names from the nearest tincture', () => {
  const p = E.paletteFromSwatches(['#5e2d79', '#f2d24b', '#ffffff', '#111111', '#aa0000', '#0033aa', '#00aa33']);
  assert.equal(p.length, 6);
  assert.equal(p[0].role, 'primary');
  assert.equal(p.filter((c) => c.role === 'primary').length, 1);
  assert.equal(p[1].role, 'secondary');
  assert.deepEqual(p.slice(2).map((c) => c.role), ['accent', 'accent', 'accent', 'accent']);
  assert.deepEqual(p.map((c) => c.name), ['Purple', 'Gold', 'Silver', 'Black', 'Red', 'Blue']);
  assert.equal(p[0].hex, '#5e2d79');
});

test('paletteFromSwatches: drops invalid and duplicate codes, lower-cases, numbers repeated names', () => {
  const p = E.paletteFromSwatches(['#5E2D79', 'nope', '#5e2d79', '#5a2a70', '', null, '#123']);
  assert.deepEqual(p.map((c) => c.hex), ['#5e2d79', '#5a2a70']);
  assert.deepEqual(p.map((c) => c.name), ['Purple', 'Purple 2']);
  assert.deepEqual(E.paletteFromSwatches([]), []);
  assert.deepEqual(E.paletteFromSwatches(null), []);
});

test('paletteFromSwatches accepts swatch objects as heraldrySwatches returns them', () => {
  const p = E.paletteFromSwatches([{ hex: '#9e1b1e', raw: '#a01010' }, { hex: '#ecebe6' }]);
  assert.deepEqual(p.map((c) => [c.name, c.hex, c.role]), [['Red', '#9e1b1e', 'primary'], ['Silver', '#ecebe6', 'secondary']]);
});

// ---- setupDefaults -----------------------------------------------------------

test('setupDefaults starts from what the group shows today, with a hashtag from the name', () => {
  const d = E.setupDefaults(brand(), { rank: 'Barony of', name: 'Ambient Forest' });
  assert.deepEqual(d.palette, [
    { name: 'Royal Purple', hex: '#5e2d79', role: 'primary' },
    { name: 'Gold', hex: '#c9a227', role: 'secondary' }
  ]);
  assert.equal(d.fontTitle, 'cinzel');
  assert.deepEqual(d.hashtags, [{ tag: 'AmbientForest', required: false, below: true }]);
});

test('setupDefaults prefers the short name for the hashtag and falls back to the brand scope', () => {
  const b = brand({ scope: { token: 'p7', level: 'park', name: 'Ambient Forest', rank: 'Barony of', shortName: 'Ambient' } });
  assert.equal(E.setupDefaults(b, null).hashtags[0].tag, 'Ambient');
  assert.equal(E.setupDefaults(brand(), null).hashtags[0].tag, 'AmbientForest');
});

test('setupDefaults on an empty brand: navy, Open Sans, no hashtag', () => {
  const d = E.setupDefaults(null, null);
  assert.deepEqual(d.palette, [{ name: 'Navy', hex: '#14285a', role: 'primary' }]);
  assert.equal(d.fontTitle, 'open-sans');
  assert.deepEqual(d.hashtags, []);
});

// ---- dirty -------------------------------------------------------------------

test('dirty compares values, not object identity', () => {
  assert.equal(E.dirty({ a: [1] }, { a: [1] }), false);
  assert.equal(E.dirty({ a: [1] }, { a: [2] }), true);
});

test('dirty ignores key order but not list order, and treats a missing value as a change', () => {
  assert.equal(E.dirty({ a: 1, b: { c: 2, d: 3 } }, { b: { d: 3, c: 2 }, a: 1 }), false);
  assert.equal(E.dirty([1, 2], [2, 1]), true);
  assert.equal(E.dirty({ a: '' }, {}), true);
  assert.equal(E.dirty('x', 'x'), false);
  assert.equal(E.dirty(null, null), false);
});

// ---- copy helpers ------------------------------------------------------------

test('setupHeadline names the level and where the brand comes from today', () => {
  assert.equal(E.setupHeadline(brand()), "Your park uses the Kingdom of the Celestial Kingdom's brand. Make it your own in three steps.");
  const floor = brand({ palette: [{ key: 'default', name: 'Navy', hex: '#14285a', role: 'primary', from: 'default' }] });
  assert.equal(E.setupHeadline(floor), 'Your park uses the ORK default brand. Make it your own in three steps.');
  const k = brand({ scope: { token: 'k3', level: 'kingdom', name: 'Celestial Kingdom' }, palette: [{ hex: '#14285a', from: 'a' }] });
  assert.equal(E.setupHeadline(k), "Your kingdom uses Amtgard's brand. Make it your own in three steps.");
});

test('parentSource is the next rung up the ladder', () => {
  assert.equal(E.parentSource(brand()), 'k3');
  assert.equal(E.parentSource({ scope: { token: 'a' }, sources: { a: 'Amtgard', default: 'ORK default' } }), 'default');
  assert.equal(E.sourceName(brand(), 'k3'), 'the Kingdom of the Celestial Kingdom');
  assert.equal(E.sourceName(brand(), 'a'), 'Amtgard');
  assert.equal(E.sourceName(brand(), 'default'), 'the ORK default');
});

test('resetText says what is lost and what shows instead', () => {
  const b = brand();
  const own = { palette: [{}, {}, {}, {}], taglines: ['One'], fontTitle: 'cinzel' };
  assert.deepEqual(E.resetText('palette', own, b), {
    button: "Use the Kingdom of the Celestial Kingdom's again",
    text: "Your 4 colors will be removed and the Kingdom of the Celestial Kingdom's colors will show here.",
    yes: 'Use theirs', no: 'Keep mine'
  });
  assert.equal(E.resetText('taglines', own, b).text, "Your 1 tagline will be removed and the Kingdom of the Celestial Kingdom's taglines will show here.");
  assert.equal(E.resetText('font_title', own, b).text, "Your title font will be removed and the Kingdom of the Celestial Kingdom's title font will show here.");
  assert.equal(E.resetText('primary_mark', own, b).text, 'Your choice of primary mark will be removed and the primary mark will be picked automatically.');
  const top = { scope: { token: 'a' }, sources: { a: 'Amtgard', default: 'ORK default' } };
  assert.equal(E.resetText('palette', { palette: [{}] }, top).button, 'Use the ORK default again');
  assert.equal(E.resetText('voice', own, b), null);
});

test('markRemoveText names the mark and every file that stops being served', () => {
  const m = { name: 'Royal Device', versions: { full: { w: 1 }, dark: { w: 1 }, mono: null } };
  assert.equal(E.markRemoveText(m, ''),
    'Remove Royal Device? Its 2 files stop being served and it leaves the brand sheet and the logo pack. The change list keeps a record.');
  assert.equal(E.markRemoveText(m, 'dark'),
    'Remove the "For dark grounds" version of Royal Device? That file stops being served. The full-color version stays.');
});

test('finishMessage lists what setup saved', () => {
  assert.equal(E.finishMessage(['your colors', 'your title font', 'your hashtags and accounts']),
    'Saved your colors, your title font and your hashtags and accounts. You can change any of it below.');
  assert.equal(E.finishMessage(['your colors']), 'Saved your colors. You can change any of it below.');
  assert.equal(E.finishMessage([]), 'Nothing was saved. You can set each part below whenever you like.');
});

// ---- mark files --------------------------------------------------------------

test('markFileCheck: PNG, JPEG and WebP only; over 5 MB is shrunk, not refused', () => {
  assert.deepEqual(E.markFileCheck({ type: 'image/png', size: 1000 }), { ok: true, error: '', shrink: false });
  assert.deepEqual(E.markFileCheck({ type: 'image/jpeg', size: 6 * 1048576 }), { ok: true, error: '', shrink: true });
  assert.equal(E.markFileCheck({ type: 'image/webp', size: 10 }).ok, true);
  assert.equal(E.markFileCheck({ type: 'image/jpg', size: 10 }).ok, true);
  assert.deepEqual(E.markFileCheck({ type: 'image/svg+xml', size: 10 }),
    { ok: false, error: 'Upload a PNG, JPEG or WebP image. SVG files are not accepted.', shrink: false });
  assert.equal(E.markFileCheck({ type: 'application/pdf', size: 10 }).ok, false);
  assert.equal(E.markFileCheck({ type: '', name: 'crest.PNG', size: 10 }).ok, true);
  assert.equal(E.markFileCheck(null).ok, false);
});

test('shrinkScale steps 0.85 at a time for at most 8 tries', () => {
  assert.equal(E.MAX_SHRINK_TRIES, 8);
  assert.equal(E.MAX_BYTES, 5 * 1024 * 1024);
  assert.equal(E.shrinkScale(1), 0.85);
  assert.ok(Math.abs(E.shrinkScale(2) - 0.7225) < 1e-9);
  assert.ok(Math.abs(E.shrinkScale(8) - Math.pow(0.85, 8)) < 1e-9);
  assert.equal(E.shrinkScale(9), 0);
  assert.equal(E.shrinkScale(0), 1);
});

test('printWarning: under 1000 px on the long edge, N = long edge / 150', () => {
  assert.equal(E.printWarning(600, 900), 'Fine for posts. May print blurry larger than 6 inches.');
  assert.equal(E.printWarning(500, 400), 'Fine for posts. May print blurry larger than 3.3 inches.');
  assert.equal(E.printWarning(1000, 200), '');
  assert.equal(E.printWarning(0, 0), '');
});

// ---- editor values -----------------------------------------------------------

test('startValue: own values when the group has them, else the inherited ones as a start', () => {
  const b = brand();
  assert.deepEqual(E.startValue('palette', { palette: [] }, b), [
    { name: 'Royal Purple', hex: '#5e2d79', role: 'primary', print: '' },
    { name: 'Gold', hex: '#c9a227', role: 'secondary', print: '' }
  ]);
  const own = { palette: [{ key: 'c1', name: 'Ours', hex: '#111111', role: 'primary', print: 'Black 6 C' }] };
  assert.deepEqual(E.startValue('palette', own, b), [{ key: 'c1', name: 'Ours', hex: '#111111', role: 'primary', print: 'Black 6 C' }]);
  assert.deepEqual(E.startValue('about', { about: { one: 'x' } }, b), { one: 'x', short: '', long: '' });
  assert.deepEqual(E.startValue('voice', {}, b), { words: [], note: '', internal: false, below: false });
  assert.equal(E.startValue('short_name', { shortName: 'AF' }, b), 'AF');
  assert.equal(E.startValue('font_title', { fontTitle: '' }, b), 'cinzel');
  assert.deepEqual(E.startValue('fill', { fill: null, palette: [{ key: 'c1' }] }, b), { mode: 'solid', c1: 'c1', c2: '', dir: 'across' });
  assert.deepEqual(E.startValue('taglines', {}, b), []);
});

test('isText marks the elements whose value posts as plain text', () => {
  ['short_name', 'font_title', 'font_body', 'font_note', 'website'].forEach((k) => assert.equal(E.isText(k), true, k));
  ['palette', 'fill', 'hashtags', 'about', 'voice', 'rules', 'primary_mark'].forEach((k) => assert.equal(E.isText(k), false, k));
});
