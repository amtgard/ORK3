/*
 * Smoke test for the game form (battlegame-edit.js) on a tiny fake DOM: it builds the whole form from the catalogue, then drives
 * team seeding, row removal with Undo, focus after a move, the share checklist, the draft banner, hash deep links and the CSRF retry.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');
const catalog = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegames', 'catalog.json'), 'utf8'));
const CORE = path.join(ROOT, 'orkui/template/default/script/battlegame-core.js');
const EDIT = path.join(ROOT, 'orkui/template/default/script/battlegame-edit.js');

class El {
  constructor(tag) { this.tagName = tag.toUpperCase(); this.children = []; this.attrs = {}; this.parentNode = null; this.listeners = {}; this._text = ''; this.hidden = false; this.disabled = false; this.value = ''; this.checked = false; this.style = {}; this.className = ''; }
  get classList() { const s = this; return { add: (c) => { s.className = (s.className + ' ' + c).trim(); }, remove: (c) => { s.className = s.className.split(/\s+/).filter((x) => x && x !== c).join(' '); }, toggle: (c, f) => { const has = s.className.split(/\s+/).includes(c); const want = f === undefined ? !has : !!f; if (want && !has) s.className = (s.className + ' ' + c).trim(); if (!want && has) s.className = s.className.split(/\s+/).filter((x) => x !== c).join(' '); }, contains: (c) => s.className.split(/\s+/).includes(c) }; }
  setAttribute(k, v) { this.attrs[k] = String(v); if (k === 'class') this.className = String(v); if (k === 'value') this.value = String(v); if (k === 'hidden') this.hidden = true; if (k === 'checked') this.checked = true; if (k === 'disabled') this.disabled = true; }
  getAttribute(k) { if (k === 'class') return this.className; return k in this.attrs ? this.attrs[k] : null; }
  removeAttribute(k) { delete this.attrs[k]; }
  get type() { return this.attrs.type || (this.tagName === 'INPUT' ? 'text' : ''); }
  set type(v) { this.attrs.type = v; }
  appendChild(c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.children.push(c); return c; }
  removeChild(c) { const i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); c.parentNode = null; return c; }
  remove() { if (this.parentNode) this.parentNode.removeChild(this); }
  insertBefore(c, ref) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; const i = ref ? this.children.indexOf(ref) : -1; if (i < 0) this.children.push(c); else this.children.splice(i, 0, c); return c; }
  get nextSibling() { if (!this.parentNode) return null; const s = this.parentNode.children; return s[s.indexOf(this) + 1] || null; }
  get lastElementChild() { return this.children[this.children.length - 1] || null; }
  get firstChild() { return this.children[0] || null; }
  set textContent(v) { this.children.forEach((c) => { c.parentNode = null; }); this.children = []; this._text = String(v); }
  get textContent() { return this._text + this.children.map((c) => c.textContent).join(''); }
  addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); }
  dispatch(t, ev) { (this.listeners[t] || []).forEach((f) => f(ev || { preventDefault() {}, target: this })); }
  click() { this.dispatch('click'); }
  focus() { global.document.activeElement = this; }
  scrollIntoView() {}
  contains(n) { for (let x = n; x; x = x.parentNode) if (x === this) return true; return false; }
  closest(sel) { for (let x = this; x && x.matches; x = x.parentNode) if (x.matches(sel)) return x; return null; }
  matches(sel) { return sel.split(',').some((s) => matchCompound(this, s.trim())); }
  querySelectorAll(sel) { const out = []; const sels = sel.split(',').map((s) => s.trim()); const walk = (n) => { n.children.forEach((c) => { if (sels.some((s) => matchChain(c, s, this))) out.push(c); walk(c); }); }; walk(this); return out; }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  set options(v) {}
  forEach() {}
}
function parseCompound(s) { const tag = (/^[a-z0-9]+/i.exec(s) || [null])[0]; const classes = [...s.matchAll(/\.([\w-]+)/g)].map((m) => m[1]); const id = (/#([\w-]+)/.exec(s) || [])[1]; const attrs = [...s.matchAll(/\[([\w-]+)(?:="([^"]*)")?\]/g)].map((m) => [m[1], m[2]]); return { tag, classes, id, attrs }; }
function matchCompound(el, s) { if (!el.tagName) return false; const c = parseCompound(s); if (c.tag && el.tagName !== c.tag.toUpperCase()) return false; if (c.id && el.attrs.id !== c.id) return false; if (!c.classes.every((k) => el.classList.contains(k))) return false; return c.attrs.every(([k, v]) => { const a = el.getAttribute(k); return v === undefined ? a !== null : a === v; }); }
function matchChain(el, chain, scope) { const parts = chain.split(/\s+/); if (!matchCompound(el, parts[parts.length - 1])) return false; let node = el.parentNode; for (let i = parts.length - 2; i >= 0; i--) { while (node && node !== scope.parentNode && !matchCompound(node, parts[i])) node = node.parentNode; if (!node) return false; node = node.parentNode; } return true; }

function boot(opts) {
  opts = opts || {};
  const doc = new El('document');
  doc.activeElement = null;
  const body = new El('body');
  const head = new El('head');
  doc.appendChild(head); doc.appendChild(body);
  doc.body = body; doc.head = head;
  doc.createElement = (t) => new El(t);
  doc.createTextNode = (t) => { const e = new El('#text'); e._text = t; e.tagName = '#TEXT'; return e; };
  doc.getElementById = (id) => { let f = null; const w = (n) => { n.children.forEach((c) => { if (c.attrs && c.attrs.id === id && !f) f = c; w(c); }); }; w(doc); return f; };
  doc.currentScript = { src: 'http://x/orkui/template/default/script/battlegame-edit.js?v=1' };
  doc.addEventListener = () => {};
  doc.querySelectorAll = (s) => El.prototype.querySelectorAll.call(doc, s);
  doc.querySelector = (s) => doc.querySelectorAll(s)[0] || null;
  doc.visibilityState = 'visible';
  const add = (parent, tag, attrs) => { const e = doc.createElement(tag); Object.entries(attrs || {}).forEach(([k, v]) => e.setAttribute(k, v)); parent.appendChild(e); return e; };
  const layout = add(body, 'div', { class: 'bgl-edit-layout' });
  const header = add(body, 'header', { class: 'rp-header' });
  add(header, 'h1', { class: 'bgl-title' }).textContent = 'New battle game';
  add(body, 'div', { id: 'bgl-owner-slot' });
  add(body, 'div', { id: 'bgl-summary-strip' });
  const nav = add(layout, 'nav', { class: 'bgl-sections' });
  ['basics', 'players', 'teams', 'lives', 'objectives'].forEach((id) => add(nav, 'a', { href: '#bgl-sec-' + id }));
  add(add(layout, 'form', { id: 'bgl-form' }), 'div', { id: 'bgl-form-body' });
  add(body, 'button', { id: 'bgl-save' });
  add(body, 'a', { id: 'bgl-view-share', hidden: '' }).textContent = 'View and share';
  const cancel = add(body, 'a', { id: 'bgl-cancel' });
  cancel.textContent = 'Cancel'; cancel.href = '/BattleGame/index';
  add(body, 'span', { id: 'bgl-status' });
  add(body, 'button', { id: 'bgl-toggle-all' });
  const store = {};
  if (opts.draft) store['bgl-draft-new'] = opts.draft;
  const posts = [];
  const g = global;
  g.window = g; g.document = doc;
  g.location = { hash: opts.hash || '', reload() {} };
  g.localStorage = { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); }, removeItem: (k) => { delete store[k]; } };
  g.CustomEvent = function () {};
  g.fetch = (u, o) => { posts.push({ u, o }); return Promise.resolve({ json: () => Promise.resolve(opts.reply || { status: 1, error: 'x' }) }); };
  g.addEventListener = () => {};
  g.orkConfirm = () => Promise.resolve(true);
  g.history = { replaceState() {} };
  g.BglConfig = { uir: '/', csrf: 'tok', catalog, game: opts.game || null, classes: [], persona: 'Tester', uid: 5, owners: [] };
  delete require.cache[require.resolve(CORE)]; delete require.cache[require.resolve(EDIT)];
  g.BglCore = require(CORE);
  require(EDIT);
  return { doc, store, posts };
}

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const teamBox = (doc) => doc.querySelectorAll('.bgl-list').find((b) => b.attrs['data-list'] === 'teams');
const rowBtn = (box, act, re) => box.querySelectorAll('button').find((b) => b.getAttribute('data-act') === act && re.test(b.getAttribute('aria-label')));

test('form: three or more teams seed three teams and a fewest-teams of 3; rows say which row a button is for', () => {
  const { doc } = boot();
  assert.ok(doc.getElementById('bgl-checklist'), 'the share checklist is built');
  const ts = doc.getElementById('bgl-f-team_structure');
  ts.value = 'multi_team'; ts.dispatch('change');
  const rows = teamBox(doc).querySelectorAll('.bgl-row');
  assert.equal(rows.length, 3);
  assert.equal(String(doc.getElementById('bgl-f-team_count_min').value), '3');
  assert.ok(rowBtn(teamBox(doc), 'remove', /^Remove Team 2$/));
  assert.ok(rowBtn(teamBox(doc), 'up', /^Move up: Team 3$/));
});

test('form: removing a row announces it with an Undo that puts it back; moving keeps focus on the moved row', () => {
  const { doc } = boot();
  const ts = doc.getElementById('bgl-f-team_structure');
  ts.value = 'multi_team'; ts.dispatch('change');
  rowBtn(teamBox(doc), 'remove', /Team 2/).click();
  const status = doc.getElementById('bgl-status');
  assert.match(status.textContent, /^Removed Team 2\./);
  assert.equal(teamBox(doc).querySelectorAll('.bgl-row').length, 2);
  assert.match(doc.activeElement.getAttribute('aria-label'), /^Remove Team/, 'focus lands on a Remove button of a neighbouring row');
  status.children.find((c) => c.tagName === 'BUTTON').click();
  assert.equal(teamBox(doc).querySelectorAll('.bgl-row').length, 3);
  rowBtn(teamBox(doc), 'up', /Team 3/).click();
  assert.match(status.textContent, /Team 3 moved to position 2 of 3/);
  assert.equal(doc.activeElement.getAttribute('aria-label'), 'Move up: Team 3');
});

test('form: the checklist follows the form and a draft is written after a pause', async () => {
  const { doc, store } = boot();
  const lm = doc.getElementById('bgl-f-lives_mode');
  lm.value = 'fixed_per_player'; lm.dispatch('change');
  await wait(300);
  const cl = doc.getElementById('bgl-checklist');
  assert.match(cl.children[0].textContent, /to add before sharing/);
  assert.match(cl.children[1].textContent, /Say how many lives/);
  await wait(1500);
  assert.ok(store['bgl-draft-new'], 'the draft is on this device');
  assert.equal(JSON.parse(JSON.parse(store['bgl-draft-new']).doc).core.lives_mode, 'fixed_per_player');
});

test('form: a stored draft is offered, restored on request, and a #bgl-sec link opens its section', () => {
  const draft = JSON.stringify({ t: 1700000000000, doc: JSON.stringify({ core: { title: 'Restored title' }, modes: [], purposes: [], tags: [] }) });
  const { doc } = boot({ draft, hash: '#bgl-sec-lives' });
  assert.equal(doc.getElementById('bgl-secbody-lives').hidden, false, 'the linked section is open');
  assert.equal(doc.getElementById('bgl-secbody-rounds').hidden, true, 'the others stay closed');
  const banner = doc.getElementById('bgl-draft-banner');
  assert.ok(banner);
  assert.match(banner.textContent, /You have unsaved changes from/);
  banner.children.find((c) => c.tagName === 'BUTTON' && /Restore/.test(c.textContent)).click();
  assert.equal(doc.getElementById('bgl-f-title').value, 'Restored title');
  assert.equal(doc.getElementById('bgl-draft-banner'), null);
});

test('form: a save refused for its CSRF token retries once with the fresh token', async () => {
  const { doc, posts } = boot({ reply: { status: 3, csrf: true, csrf_token: 'fresh', error: 'x' } });
  doc.getElementById('bgl-save').click();
  await wait(200);
  assert.equal(posts.length, 2);
  assert.equal(posts[0].o.headers['X-CSRF-Token'], 'tok');
  assert.equal(posts[1].o.headers['X-CSRF-Token'], 'fresh');
});

const secStatus = (doc, id) => doc.getElementById('bgl-sec-' + id).querySelector('.bgl-sec-status');

test('form: sections that sharing needs say so until they are filled in', async () => {
  const { doc } = boot();
  ['basics', 'players', 'teams', 'lives', 'objectives'].forEach((id) => {
    assert.equal(secStatus(doc, id).textContent, 'Needed to share', id);
    assert.ok(secStatus(doc, id).classList.contains('is-needed'), id);
  });
  assert.equal(secStatus(doc, 'rounds').textContent, 'Optional');
  assert.equal(secStatus(doc, 'rounds').classList.contains('is-needed'), false);
  const min = doc.getElementById('bgl-f-players_min');
  min.value = '6'; min.dispatch('input'); min.dispatch('change');
  await wait(300);
  assert.equal(secStatus(doc, 'players').textContent, '1 filled in');
  assert.equal(secStatus(doc, 'players').classList.contains('is-needed'), false);
});

test('form: a new game has no View and share; the first save shows it and turns Cancel into Close', async () => {
  const { doc } = boot({ reply: { status: 0, id: 9, rev: 1, ids: {} } });
  const share = doc.getElementById('bgl-view-share'), cancel = doc.getElementById('bgl-cancel');
  assert.equal(share.hidden, true);
  assert.equal(cancel.textContent, 'Cancel');
  assert.match(cancel.href, /BattleGame\/index$/);
  doc.getElementById('bgl-save').click();
  await wait(100);
  assert.equal(share.hidden, false);
  assert.match(share.href, /BattleGame\/game\/9#bgl-share$/);
  assert.equal(cancel.textContent, 'Close');
  assert.match(cancel.href, /BattleGame\/game\/9$/);
  assert.equal(doc.getElementById('bgl-status').textContent, 'Saved');
});

test('form: editing a game shows View and share at once, and Close goes back to it', () => {
  const game = { id: 5, rev: 2, core: { title: 'Old' }, modes: [], purposes: [], tags: [] };
  const { doc } = boot({ game });
  const share = doc.getElementById('bgl-view-share'), cancel = doc.getElementById('bgl-cancel');
  assert.equal(share.hidden, false);
  assert.match(share.href, /BattleGame\/game\/5#bgl-share$/);
  assert.equal(cancel.textContent, 'Close');
  assert.match(cancel.href, /BattleGame\/game\/5$/);
});

test('form: a cleared objective setting is saved as no answer, not as a missing key the server fills with its default', async () => {
  const { doc, posts } = boot();
  doc.querySelectorAll('.bgl-list').find((b) => b.attrs['data-list'] === 'objectives').querySelectorAll('.bgl-add')[0].click();
  const type = doc.getElementById('bgl-objectives0-type');
  type.value = 'capture_flag'; type.dispatch('change');
  const flags = doc.getElementById('bgl-o0-flags_per_team');
  assert.equal(String(flags.value), '1');
  flags.value = ''; flags.dispatch('input');
  const title = doc.getElementById('bgl-f-title');
  title.value = 'Flags'; title.dispatch('input');
  doc.getElementById('bgl-save').click();
  await wait(20);
  const params = JSON.parse(posts[0].o.body.get('game')).objectives[0].params;
  assert.ok('flags_per_team' in params);
  assert.equal(params.flags_per_team, null);
  assert.equal(params.own_flag_home, true);
});
