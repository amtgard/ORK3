/*
 * The Maps section of the game form (battlegame-edit-layouts.js) on a tiny fake DOM: on a new game it is drawn at once and waits
 * for the first save to give it a game id; with an id at load it works at once.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const SCRIPT = path.join(__dirname, '..', '..', 'orkui/template/default/script/battlegame-edit-layouts.js');

class El {
  constructor(tag) { this.tagName = tag.toUpperCase(); this.children = []; this.parentNode = null; this.listeners = {}; this._text = ''; this.className = ''; this.id = ''; this.hidden = false; this.disabled = false; this.value = ''; }
  get classList() { const s = this; return { toggle: (c, on) => { const rest = s.className.split(/\s+/).filter((x) => x && x !== c); s.className = (on ? rest.concat(c) : rest).join(' '); } }; }
  setAttribute() {}
  appendChild(c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.children.push(c); return c; }
  removeChild(c) { this.children.splice(this.children.indexOf(c), 1); c.parentNode = null; return c; }
  insertBefore(c, ref) { c.parentNode = this; const i = ref ? this.children.indexOf(ref) : -1; if (i < 0) this.children.push(c); else this.children.splice(i, 0, c); return c; }
  get firstChild() { return this.children[0] || null; }
  set textContent(v) { this.children = []; this._text = String(v); }
  get textContent() { return this._text + this.children.map((c) => c.textContent).join(''); }
  addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); }
  dispatch(t, ev) { (this.listeners[t] || []).forEach((f) => f(ev || { preventDefault() {} })); }
}

function boot(game, layouts) {
  const root = new El('body');
  const all = () => { const out = []; const walk = (n) => n.children.forEach((c) => { out.push(c); walk(c); }); walk(root); return out; };
  const form = root.appendChild(new El('form')); form.id = 'bgl-form';
  const nav = root.appendChild(new El('nav')); nav.className = 'bgl-sections';
  const doc = new El('document');
  doc.createElement = (t) => new El(t);
  doc.getElementById = (id) => all().find((n) => n.id === id) || null;
  doc.querySelector = (s) => (s === '.bgl-sections' ? nav : null);
  const posts = [];
  global.window = global; global.document = doc;
  global.FormData = class { constructor() { this.data = {}; } append(k, v) { this.data[k] = v; } };
  global.fetch = (u, o) => { posts.push({ u, data: o.body.data }); return Promise.resolve({ json: () => Promise.resolve({ status: 0, layouts: layouts || [] }) }); };
  global.BglConfig = { uir: '/', csrf: 'tok', game, catalog: { LIMITS: { layouts_per_game: 6 } } };
  const asked = [];
  global.orkConfirm = (opts) => { asked.push(opts); return Promise.resolve(false); };
  delete require.cache[require.resolve(SCRIPT)];
  require(SCRIPT);
  const byClass = (c) => all().filter((n) => n.className.split(/\s+/).includes(c));
  return { doc, nav, posts, asked, all, byClass, section: () => all().filter((n) => n.id === 'bgl-sec-layouts') };
}

const wait = () => new Promise((r) => setTimeout(r, 10));
const saved = (doc, detail) => doc.dispatch('bgl:saved', { detail });

test('maps: a new game shows the section and asks for a save first, with nothing fetched', () => {
  const { nav, posts, byClass, section } = boot(null);
  assert.equal(section().length, 1);
  assert.match(section()[0].textContent, /^Maps/);
  assert.match(section()[0].textContent, /Save the game first, then draw a map\./);
  assert.equal(nav.textContent, 'Maps');
  assert.equal(byClass('bgl-layout-add').length, 0);
  assert.equal(posts.length, 0);
});

test('maps: the first save mounts the list and Add, once', async () => {
  const { doc, posts, byClass, section } = boot(null);
  saved(doc, { id: 9 });
  await wait();
  assert.equal(posts.length, 1);
  assert.match(posts[0].u, /layout_list$/);
  assert.equal(posts[0].data.game_id, 9);
  assert.equal(byClass('bgl-layout-add').length, 1);
  assert.doesNotMatch(section()[0].textContent, /Save the game first/);
  assert.match(section()[0].textContent, /Add a map/);
  saved(doc, { id: 9 });
  await wait();
  assert.equal(section().length, 1);
  assert.equal(byClass('bgl-layout-add').length, 1);
});

test('maps: an existing game works at once', async () => {
  const { posts, byClass, section } = boot({ id: 5 });
  await wait();
  assert.equal(posts.length, 1);
  assert.equal(posts[0].data.game_id, 5);
  assert.equal(byClass('bgl-layout-add').length, 1);
  assert.match(section()[0].textContent, /No maps yet\./);
});

test('maps: the delete confirm names the map', async () => {
  const { asked, all, posts } = boot({ id: 5 }, [{ id: 3, name: 'North <b>meadow</b>', kind: 'generic' }]);
  await wait();
  all().find((n) => n.tagName === 'BUTTON' && n.textContent === 'Delete').dispatch('click');
  await wait();
  assert.equal(asked[0].title, 'Delete this map?');
  assert.equal(asked[0].body, 'North <b>meadow</b> will be deleted. The game and your field stay as they are.');
  assert.equal(posts.length, 1, 'declining deletes nothing');
});
