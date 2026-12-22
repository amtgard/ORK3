const test = require('node:test');
const assert = require('node:assert/strict');
const S = require('../../orkui/template/default/script/battlegame-suggest.js');
const catalog = require('../fixtures/battlegames/catalog.json');

test('storageKey is per park and day and never trusts its input', () => {
  assert.equal(S.storageKey(41, '2026-12-15'), 'bgl-suggest:41:2026-12-15');
  assert.equal(S.storageKey('41abc', '2026-12-15'), 'bgl-suggest:41:2026-12-15');
  assert.notEqual(S.storageKey(41, '2026-12-15'), S.storageKey(42, '2026-12-15'));
  assert.notEqual(S.storageKey(41, '2026-12-15'), S.storageKey(41, '2026-12-16'));
});

test('mergeOverride: the override wins, bad stored values are ignored', () => {
  assert.deepEqual(S.mergeOverride(null, 7), { n: null, reeves: false, used: 7, overridden: false });
  assert.deepEqual(S.mergeOverride('{"n":12,"reeves":true}', 7), { n: 12, reeves: true, used: 12, overridden: true });
  for (const bad of ['not json', '{"n":0}', '{"n":-3}', '{"n":2.5}', '{"n":"9"}', '{"n":2001}', '[]', '{}']) {
    const m = S.mergeOverride(bad, 5);
    assert.equal(m.n, null, bad);
    assert.equal(m.used, 5, bad);
  }
});

test('chipsFor merges server chips, the note and the map chip without duplicates', () => {
  assert.deepEqual(S.chipsFor({ why: ['Ideal for 8'], note: null, on_park_field: false }), ['Ideal for 8']);
  assert.deepEqual(S.chipsFor({ why: ['Played here today', 'Played here today'], note: 'Odd number: one side will be short.' }),
    ['Played here today', 'Odd number: one side will be short.']);
  assert.deepEqual(S.chipsFor({ why: ["Has a map for this park's field"], on_park_field: true }), ["Has a map for this park's field"]);
  assert.deepEqual(S.chipsFor({}), []);
});

test('shouldRefetch: never while busy, at most every ten seconds', () => {
  assert.equal(S.shouldRefetch(0, 1000, false), true);
  assert.equal(S.shouldRefetch(1000, 5000, false), false);
  assert.equal(S.shouldRefetch(1000, 11000, false), true);
  assert.equal(S.shouldRefetch(1000, 90000, true), false);
});

test('buildRequest sends only what differs from the defaults', () => {
  const base = { park: 5, date: '2026-12-15', n: null, reeves: false, minutes: null, youth: false, includeUnset: false, fieldId: null, rulesTouched: false, rules: [], modeGroups: [], props: [], purpose: [] };
  assert.deepEqual(S.buildRequest(base), [['park_id', 5], ['date', '2026-12-15']]);
  const f = S.buildRequest(Object.assign({}, base, { n: 9, reeves: true, youth: true, rulesTouched: true, rules: ['no_stakes'], modeGroups: ['classless'], props: ['bell'] }));
  assert.deepEqual(f, [['park_id', 5], ['date', '2026-12-15'], ['n', 9], ['reeves_in_count', 1], ['youth', 1], ['rules_touched', 1], ['rules[]', 'no_stakes'], ['mode_groups[]', 'classless'], ['props[]', 'bell']]);
  // rules_touched with nothing ticked sends the flag alone: "no rules" is a choice, not a default.
  assert.deepEqual(S.buildRequest(Object.assign({}, base, { rulesTouched: true })).slice(2), [['rules_touched', 1]]);
});

test('the panel lists only filter keys the catalogue knows (the server drops the rest)', () => {
  const src = require('node:fs').readFileSync(require.resolve('../../orkui/template/default/script/battlegame-suggest.js'), 'utf8');
  const keys = (name) => [...src.match(new RegExp(name + ' = \\[(.*?)\\];', 's'))[1].matchAll(/\['([a-z_]+)',/g)].map((m) => m[1]);
  for (const k of keys('var PROPS')) assert.ok(k in catalog.PROP_KINDS, 'prop ' + k);
  for (const k of keys('var MODE_GROUPS')) assert.ok(k in catalog.MODE_GROUPS, 'group ' + k);
  for (const k of keys('var PURPOSES')) assert.ok(k in catalog.PURPOSES, 'purpose ' + k);
});

test('BglSlots: a broken add-on never stops the others; render(name, ctx, el) hands fn(ctx, el)', () => {
  S.BglSlots._reset();
  const seen = [];
  S.BglSlots.register('x', () => { throw new Error('boom'); });
  S.BglSlots.register('x', (ctx, el) => seen.push([el, ctx.v]));
  S.BglSlots.render('x', { v: 1 }, 'EL');
  assert.deepEqual(seen, [['EL', 1]]);
  S.BglSlots.render('nothing', {}, 'EL');
  S.BglSlots.render('nothing');
});

test('remembered filters: round trip, sanitising, and the all-defaults state stores nothing', () => {
  assert.equal(S.filterKey('41x'), 'bgl-suggest-f:41');
  const st = { rulesTouched: true, rules: ['no_thrown'], modeGroups: ['classless'], props: ['bell'], purpose: [], youth: true, includeUnset: false };
  const back = S.mergeFilters(S.packFilters(st));
  assert.deepEqual(back, { rulesTouched: true, rules: ['no_thrown'], modeGroups: ['classless'], props: ['bell'], purpose: [], youth: true, includeUnset: false });
  // An untick of every default-on rule survives: touched with an empty list.
  assert.equal(S.mergeFilters(S.packFilters({ rulesTouched: true, rules: [], modeGroups: [], props: [], purpose: [], youth: false, includeUnset: false })).rulesTouched, true);
  assert.equal(S.packFilters({ rulesTouched: false, rules: [], modeGroups: [], props: [], purpose: [], youth: false, includeUnset: false }), null);
  for (const bad of ['not json', '[]', '{"props":"bell"}', '{"props":[1,"<b>","Bell x"],"youth":"yes"}']) {
    const m = S.mergeFilters(bad);
    assert.deepEqual(m.props, [], bad);
    assert.equal(m.youth, false, bad);
  }
  // rules are ignored unless touched
  assert.deepEqual(S.mergeFilters('{"rules":["no_thrown"]}').rules, []);
});

test('safeAddonSrc refuses schemes, protocol-relative addresses and odd characters', () => {
  assert.equal(S.safeAddonSrc('/orkui/template/default/script/battlegame-x-random.js?v=1'), true);
  assert.equal(S.safeAddonSrc('orkui/x.js'), true);
  assert.equal(S.safeAddonSrc('http://ork.test/orkui/template/default/script/x.js?v=1', 'http://ork.test'), true, 'absolute on our own origin');
  assert.equal(S.safeAddonSrc('http://ork.test.evil.example/x.js', 'http://ork.test'), false);
  assert.equal(S.safeAddonSrc('http://ork.test/x.js', undefined), false);
  for (const bad of ['javascript:alert(1)', 'data:text/javascript,1', 'https://evil.example/x.js', '//evil.example/x.js', '/a b.js', '/a"b.js', '', null, 5]) {
    assert.equal(S.safeAddonSrc(bad), false, String(bad));
  }
});

// A just-enough fake DOM to drive init() without a browser.
function fakeDom() {
  class El {
    constructor(tag) { this.tagName = tag; this.children = []; this.attrs = {}; this.listeners = {}; this._text = ''; this.className = ''; this.hidden = false; }
    appendChild(c) { this.children.push(c); c.parent = this; return c; }
    setAttribute(k, v) { this.attrs[k] = String(v); }
    getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
    addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); }
    set textContent(v) { this._text = String(v); this.children = []; }
    get textContent() { return this._text + this.children.map((c) => c.textContent).join(''); }
  }
  const byId = {};
  const doc = {
    visibilityState: 'visible', activeElement: null, head: new El('head'), documentElement: new El('html'),
    createElement: (t) => new El(t), createTextNode: (t) => { const e = new El('#text'); e._text = t; return e; },
    getElementById: (id) => byId[id] || null, querySelector: () => null, addEventListener() {},
  };
  const details = new El('details');
  details.ownerDocument = doc;
  details.attrs = { 'data-park': '5', 'data-date': '2026-12-15', 'data-base': 'index.php?Route=' };
  details.open = true;
  const body = new El('div'); byId['bgl-suggest-body'] = body;
  return { doc, details, body, El };
}

function walk(e, fn) { fn(e); (e.children || []).forEach((c) => walk(c, fn)); }

test('the panel renders slots on the one shared registry, with the planned context keys', async () => {
  const saved = { BglSlots: globalThis.BglSlots, fetch: globalThis.fetch, addEventListener: globalThis.addEventListener };
  try {
    const path = require.resolve('../../orkui/template/default/script/battlegame-suggest.js');
    delete require.cache[path];
    // Another script defined the registry first.
    const calls = [];
    const pre = { register(n, f) { (calls[n] = calls[n] || []).push(f); }, render(n, ctx, el) { (calls[n] || []).forEach((f) => f(ctx, el)); } };
    globalThis.BglSlots = pre;
    globalThis.addEventListener = () => {};
    const row = { id: 9, title: 'Ring', url: 'u', why: [], layout_count: 0 };
    globalThis.fetch = async () => ({ json: async () => ({
      status: 0, csrf: 't', count: { signed_in: 7, used: 7 }, park_rules: [], fields: [], class_hint: null, class_tallies: [{ name: 'Wizard', n: 1 }],
      tiers: { great: [Object.assign({ tier: 'great' }, row)], fits: [], stretch: [], unknown_count: 0, totals: { great: 1, fits: 0, stretch: 0 } },
      addons: [], can_log: true,
    }) });
    const P = require(path);
    assert.equal(P.BglSlots, pre, 'the panel uses the registry that already exists');
    const seen = {};
    ['suggest_filters', 'suggest_row_actions', 'suggest_row_notes', 'play_logged'].forEach((n) => pre.register(n, (ctx, el) => { seen[n] = ctx; seen[n + ':el'] = el; }));
    const { details, body } = fakeDom();
    const h = P.init(details);
    assert.ok(h);
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(seen.suggest_filters.park_id, 5);
    assert.equal(seen.suggest_filters.date, '2026-12-15');
    assert.equal(seen.suggest_filters.n, 7);
    assert.ok(seen.suggest_filters.state && seen.suggest_filters.data);
    assert.equal(seen.suggest_row_actions.game.id, 9);
    assert.equal(seen.suggest_row_actions.park_id, 5);
    assert.equal(seen.suggest_row_actions.n, 7);
    assert.equal(seen.suggest_row_actions.tier, 'great');
    assert.equal(seen.suggest_row_notes.game.id, 9);
    assert.deepEqual(seen.suggest_row_notes.class_tallies, [{ name: 'Wizard', n: 1 }]);
    assert.ok(seen['suggest_row_actions:el'], 'the host element is the third argument');
    // "We played this" fires play_logged with the planned keys.
    let btn = null;
    walk(body, (e) => { if (e.tagName === 'button' && e.textContent === 'We played this') btn = e; });
    assert.ok(btn, 'the log button is there for a signed-in officer');
    globalThis.fetch = async () => ({ json: async () => ({ status: 0, play_id: 44 }) });
    btn.listeners.click[0]();
    await new Promise((r) => setTimeout(r, 20));
    assert.deepEqual(Object.assign({}, seen.play_logged, { game: undefined }), { play_id: 44, game: undefined, park_id: 5, date: '2026-12-15' });
    assert.equal(seen.play_logged.game.id, 9);
    // head-reeve-10: a game can be played again the same day; Undo takes back only the latest play.
    const find = (label) => { let f = null; walk(body, (e) => { if (e.tagName === 'button' && e.textContent === label) f = e; }); return f; };
    const posts = [];
    globalThis.fetch = async (url, o) => { posts.push([url.split('/').pop(), o.body]); return { json: async () => ({ status: 0, play_id: 45 }) }; };
    find('Played it again').listeners.click[0]();
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(posts[0][0], 'play_log');
    assert.equal(seen.play_logged.play_id, 45, 'the feedback slot follows the newest play');
    let done = ''; walk(body, (e) => { if (e.className === 'bgl-suggest-done') done = e.textContent; });
    assert.equal(done, 'Logged 2 times for 15 Dec 2026.');
    globalThis.fetch = async (url, o) => { posts.push([url.split('/').pop(), o.body]); return { json: async () => ({ status: 0 }) }; };
    find('Undo').listeners.click[0]();
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(posts[1][0], 'play_undo');
    assert.equal(seen.play_logged.play_id, 44, 'after Undo the earlier play is still logged');
    walk(body, (e) => { if (e.className === 'bgl-suggest-done') done = e.textContent; });
    assert.equal(done, 'Logged for 15 Dec 2026.');
  } finally {
    globalThis.BglSlots = saved.BglSlots; globalThis.fetch = saved.fetch; globalThis.addEventListener = saved.addEventListener;
    delete require.cache[require.resolve('../../orkui/template/default/script/battlegame-suggest.js')];
  }
});

test('parseLogged keeps a list of plays per game and reads the older single-play entries', () => {
  assert.deepEqual(S.parseLogged('{"9":[44,45],"3":12}'), { 9: [44, 45], 3: [12] });
  assert.deepEqual(S.parseLogged('{"9":[44,44,0,-1,2.5,"7"],"x":[1],"0":[2],"4":[]}'), { 9: [44] });
  for (const bad of [null, '', 'not json', '[]', '5']) assert.deepEqual(S.parseLogged(bad), {}, String(bad));
});

test('loadAddons loads each address once and calls back when the new ones are done', () => {
  const made = [];
  const doc = { head: { appendChild(s) { made.push(s); setTimeout(() => s.onload(), 0); } }, createElement: (t) => ({ tag: t }) };
  let done = 0;
  const n = S.loadAddons(doc, [{ name: 'a', src: '/a.js' }, { name: 'bad', src: 'javascript:1' }, { name: 'a2', src: '/a.js' }], () => done++);
  assert.equal(n, 1);
  assert.equal(S.loadAddons(doc, [{ src: '/a.js' }], () => done++), 0, 'already loaded');
  return new Promise((r) => setTimeout(r, 10)).then(() => { assert.equal(done, 1); assert.equal(made.length, 1); });
});
