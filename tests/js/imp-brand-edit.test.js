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
    sources: { p7: 'Barony of Ambient Forest', k3: 'Kingdom of the Celestial Kingdom', a: 'Amtgard', default: 'Standard ORK look' }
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
  assert.equal(E.setupHeadline(floor), 'Your park uses the standard ORK look. Make it your own in three steps.');
  const k = brand({ scope: { token: 'k3', level: 'kingdom', name: 'Celestial Kingdom' }, palette: [{ hex: '#14285a', from: 'a' }] });
  assert.equal(E.setupHeadline(k), "Your kingdom uses Amtgard's brand. Make it your own in three steps.");
});

test('parentSource is the next rung up the ladder', () => {
  assert.equal(E.parentSource(brand()), 'k3');
  assert.equal(E.parentSource({ scope: { token: 'a' }, sources: { a: 'Amtgard', default: 'Standard ORK look' } }), 'default');
  assert.equal(E.sourceName(brand(), 'k3'), 'the Kingdom of the Celestial Kingdom');
  assert.equal(E.sourceName(brand(), 'a'), 'Amtgard');
  assert.equal(E.sourceName(brand(), 'default'), 'the standard ORK look');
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
  assert.equal(E.resetText('primary_mark', own, b).text, 'Your choice of main logo will be removed, and one will be picked automatically.');
  const top = { scope: { token: 'a' }, sources: { a: 'Amtgard', default: 'Standard ORK look' } };
  assert.equal(E.resetText('palette', { palette: [{}] }, top).button, 'Use the standard ORK look again');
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

// ---- S8: the change list ------------------------------------------------------

test('logRows formats the date for people and keeps before and after as text', () => {
  const r = E.logRows([{ at: '2026-12-07 14:05:00', persona: 'Sir Example', element: 'palette', summary: 'Colors changed', before: '[]', after: '[{"hex":"#5e2d79"}]' }])[0];
  assert.equal(r.when, 'Dec 7, 2026, 2:05 PM');
  assert.equal(r.what, 'Colors changed');
  assert.equal(r.who, 'Sir Example');
  assert.equal(typeof r.before, 'string');
  assert.equal(typeof r.after, 'string');
  assert.equal(r.before, 'None');
  assert.equal(r.after, '#5E2D79');
  assert.equal(r.at, '2026-12-07 14:05:00', 'the raw time stays for sorting');
});

test('logRows: midnight and noon, unknown people, a missing summary names the element', () => {
  const rows = E.logRows([
    { at: '2026-01-02 00:00:00', persona: '', element: 'font_title', summary: '', before: 'null', after: '"cinzel"' },
    { at: '2026-06-30 12:30:59', persona: 'Lady Y', element: 'rules', summary: 'Rules changed', before: '', after: '' }
  ]);
  assert.equal(rows[0].when, 'Jan 2, 2026, 12:00 AM');
  assert.equal(rows[0].who, 'Someone');
  assert.equal(rows[0].what, 'Title font');
  assert.equal(rows[0].before, '');
  assert.equal(rows[0].after, 'cinzel');
  assert.equal(rows[1].when, 'Jun 30, 2026, 12:30 PM');
  assert.equal(rows[1].after, '');
  assert.deepEqual(E.logRows(null), []);
  assert.equal(E.logRows([{ at: 'yesterday' }])[0].when, 'yesterday');
});

test('logValue reads the logged JSON as plain words', () => {
  assert.equal(E.logValue('[{"name":"Royal Purple","hex":"#5e2d79","role":"primary"},{"name":"Gold","hex":"#c9a227"}]'),
    'Royal Purple #5E2D79; Gold #C9A227');
  assert.equal(E.logValue('[{"tag":"Amtgard","required":true}]'), '#Amtgard');
  assert.equal(E.logValue('[{"platform":"instagram","handle":"ambient","url":""}]'), 'instagram @ambient');
  assert.equal(E.logValue('[{"kind":"dont","text":"No boffers."},{"kind":"do","text":"Say when."}]'), 'Don’t: No boffers.; Do: Say when.');
  assert.equal(E.logValue('{"one":"A park.","short":"","long":""}'), 'one: A park.');
  assert.equal(E.logValue('{"mode":"solid","c1":"c1","c2":"","dir":"across"}'), 'mode: solid, c1: c1, dir: across');
  assert.equal(E.logValue('{"words":["bold","warm"],"notes":[]}'), 'words: bold, warm');
  assert.equal(E.logValue('true'), 'Yes');
  assert.equal(E.logValue('not json'), 'not json');
  assert.equal(E.logValue('"' + 'x'.repeat(400) + '"').length, 300);
  assert.ok(E.logValue('"' + 'x'.repeat(400) + '"').endsWith('…'));
});

// ---- S4: the one-color maker --------------------------------------------------

test('monoCut: more detail keeps more of the mark, within the byte range', () => {
  assert.equal(E.MONO_DETAIL, 50);
  const lo = E.monoCut(1), mid = E.monoCut(50), hi = E.monoCut(100);
  assert.ok(lo < mid && mid < hi);
  assert.ok(lo >= 1 && hi <= 255);
  assert.equal(E.monoCut(0), lo, 'clamped to 1');
  assert.equal(E.monoCut(500), hi, 'clamped to 100');
  assert.equal(E.monoCut('nope'), mid, 'not a number: the default detail');
});

test('inkShare is the share of opaque pixels; zero means nothing would print', () => {
  const data = new Uint8ClampedArray([0, 0, 0, 255, 0, 0, 0, 0, 0, 0, 0, 255, 0, 0, 0, 0]);
  assert.equal(E.inkShare(data), 0.5);
  assert.equal(E.inkShare(new Uint8ClampedArray(8)), 0);
  assert.equal(E.inkShare([]), 0);
});

test('canMakeMono: a mark with a full-color picture and no one-color version', () => {
  assert.equal(E.canMakeMono({ versions: { full: { url: '/f.png' }, mono: null } }), true);
  assert.equal(E.canMakeMono({ versions: { full: { master: '/f.png' } } }), true);
  assert.equal(E.canMakeMono({ versions: { full: { url: '/f.png' }, mono: { url: '/m.png' } } }), false);
  assert.equal(E.canMakeMono({ versions: { full: null } }), false);
  assert.equal(E.canMakeMono(null), false);
  assert.equal(E.monoSource({ versions: { full: { url: '/d.png', master: '/m.png' } } }), '/m.png');
  assert.equal(E.monoSource({ versions: { full: { url: '/d.png' } } }), '/d.png');
});

// ---- S7: starter rules ------------------------------------------------------

const STARTERS = [
  { kind: 'do', text: 'Write for newcomers: say "fighting practice", not "park day".' },
  { kind: 'dont', text: "Don't use rank or award abbreviations without spelling them out once." }
];

test('starterPending hides the starter rules the group already has (case and spaces ignored)', () => {
  const own = [{ kind: 'do', text: '  write for newcomers: say "fighting practice", not "park day". ' }];
  assert.deepEqual(E.starterPending(STARTERS, own), [false, true]);
  assert.deepEqual(E.starterPending(STARTERS, []), [true, true]);
  assert.deepEqual(E.starterPending(null, null), []);
});

test('rulesWithStarter appends the hint as an Amtgard-wide rule and keeps the own rules as they were', () => {
  const own = [{ kind: 'do', text: 'Say when.', below: false, internal: true }];
  const r = E.rulesWithStarter(own, STARTERS[1]);
  assert.equal(r.ok, true);
  assert.deepEqual(r.rules, [
    { kind: 'do', text: 'Say when.', below: false, internal: true },
    { kind: 'dont', text: STARTERS[1].text, below: true, internal: false }
  ]);
  assert.equal(own.length, 1, 'the input is not changed');
});

test('rulesWithStarter refuses a repeat and a thirteenth rule', () => {
  assert.equal(E.rulesWithStarter([{ kind: 'do', text: STARTERS[0].text }], STARTERS[0]).ok, false);
  const twelve = Array.from({ length: 12 }, (_, i) => ({ kind: 'do', text: 'Rule ' + i }));
  const full = E.rulesWithStarter(twelve, STARTERS[0]);
  assert.equal(full.ok, false);
  assert.equal(full.error, 'A group can have up to 12 rules. Remove one to add this one.');
  assert.equal(E.rulesWithStarter([], { kind: 'do', text: '' }).ok, false);
});

// ---- setup colors -----------------------------------------------------------

test('setupOrder puts the most used real color first and black or gray last', () => {
  const pal = ['#0a0a0a', '#e0b01e', '#5b2a7a', '#8a8a8a', '#c1272d'];
  const sw = ['#0a0a0a', '#5b2a7a', '#c1272d', '#e0b01e', '#8a8a8a'].map((h) => ({ hex: h, raw: h }));
  assert.deepEqual(E.setupOrder(sw, pal), ['#e0b01e', '#5b2a7a', '#c1272d', '#0a0a0a', '#8a8a8a']);
  assert.deepEqual(E.setupOrder([{ hex: '#000000', raw: '#000000' }], ['#000000']), ['#000000'], 'black heraldry still has a color');
  assert.deepEqual(E.setupOrder([], []), []);
});

test('setupDone: an About on its own leaves setup on offer; a palette or an own hashtag ends it', () => {
  assert.equal(E.setupDone(brand()), false);
  assert.equal(E.setupDone(brand({ own: { any: true, words: true } })), false);
  assert.equal(E.setupDone(brand({ own: { any: true, palette: true } })), true);
  assert.equal(E.setupDone(brand({ words: { hashtags: [{ tag: 'Amtgard', from: 'a' }] } })), false);
  assert.equal(E.setupDone(brand({ words: { hashtags: [{ tag: 'Forest', from: 'p7' }] } })), true);
});
