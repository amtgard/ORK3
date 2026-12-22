const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const script = path.join(__dirname, '..', '..', 'orkui', 'template', 'default', 'script', 'battlegame-map');
const fixtures = path.join(__dirname, '..', 'fixtures');
const read = (p) => JSON.parse(fs.readFileSync(path.join(fixtures, p), 'utf8'));
const mapCatalog = read('battlegame-maps/catalog-map.json');

// Just enough DOM for BgmEditor.mount: a tree of elements with attributes, listeners and one-part selectors.
class Node {
  constructor(tag) {
    this.tagName = String(tag).toUpperCase(); this.attrs = {}; this.childNodes = []; this.listeners = {}; this.parentNode = null;
    this.style = {}; this.text = ''; this.className = ''; this.value = ''; this.checked = false; this.hidden = false; this.disabled = false;
    this.classList = {
      add: (...c) => c.forEach((x) => this.classList.toggle(x, true)),
      remove: (...c) => c.forEach((x) => this.classList.toggle(x, false)),
      contains: (c) => this.classes().includes(c),
      toggle: (c, force) => {
        const set = new Set(this.classes());
        const on = force === undefined ? !set.has(c) : force;
        if (on) set.add(c); else set.delete(c);
        this.className = [...set].join(' ');
        return on;
      }
    };
  }
  classes() { return String(this.className || this.attrs.class || '').split(/\s+/).filter(Boolean); }
  get children() { return this.childNodes; }
  get firstChild() { return this.childNodes[0] || null; }
  get nextSibling() { const s = this.parentNode ? this.parentNode.childNodes : []; return s[s.indexOf(this) + 1] || null; }
  get textContent() { return this.text + this.childNodes.map((c) => c.textContent).join(''); }
  set textContent(v) { this.childNodes = []; this.text = String(v); }
  setAttribute(k, v) { this.attrs[k] = String(v); if (k === 'class') this.className = String(v); if (k === 'checked') this.checked = true; }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  hasAttribute(k) { return k in this.attrs; }
  removeAttribute(k) { delete this.attrs[k]; }
  appendChild(c) { return this.insertBefore(c, null); }
  insertBefore(c, ref) {
    if (c.parentNode) c.parentNode.removeChild(c);
    const i = ref ? this.childNodes.indexOf(ref) : -1;
    this.childNodes.splice(i < 0 ? this.childNodes.length : i, 0, c);
    c.parentNode = this;
    return c;
  }
  removeChild(c) { this.childNodes.splice(this.childNodes.indexOf(c), 1); c.parentNode = null; return c; }
  addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
  removeEventListener() {}
  fire(type) { (this.listeners[type] || []).forEach((fn) => fn({ target: this, preventDefault() {} })); }
  matches(sel) {
    if (sel[0] === '#') return this.attrs.id === sel.slice(1);
    if (sel[0] === '.') return this.classes().includes(sel.slice(1));
    const m = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(sel);
    return m ? m[1] in this.attrs && (m[2] === undefined || this.attrs[m[1]] === m[2]) : this.tagName === sel.toUpperCase();
  }
  querySelectorAll(sel) {
    const out = [];
    const walk = (n) => n.childNodes.forEach((c) => { if (c.matches && c.matches(sel)) out.push(c); if (c.childNodes) walk(c); });
    walk(this);
    return out;
  }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  getBoundingClientRect() { return { left: 0, top: 0, width: 800, height: 600 }; }
  focus() {}
}

/** Mounts the game map editor on an empty two-team map, with the real core, renderer, store and tools. */
function mountMapEditor(objectives) {
  const body = new Node('body');
  const document = {
    body,
    createElement: (t) => new Node(t),
    createElementNS: (ns, t) => new Node(t),
    createTextNode: (t) => { const n = new Node('#text'); n.text = String(t); return n; },
    querySelector: (s) => body.querySelector(s),
    addEventListener() {}
  };
  const window = { document, addEventListener() {}, location: { hash: '' }, sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} } };
  const context = vm.createContext({ window, document, console, setTimeout: () => 0, clearTimeout() {}, requestAnimationFrame: () => 0, URLSearchParams,
    fetch: () => new Promise(() => {}) });
  context.self = context;
  ['core', 'icons', 'render', 'store', 'dialog', 'tools', 'export', 'editor'].forEach((n) => {
    vm.runInContext(fs.readFileSync(path.join(script, 'bgm-' + n + '.js'), 'utf8'), context, { filename: 'bgm-' + n + '.js' });
  });
  const root = new Node('div');
  body.appendChild(root);
  const cfg = {
    mode: 'layout', uir: '/', csrf: 't', conflicts: [], catalog: Object.assign({}, read('battlegames/catalog.json'), { map: mapCatalog }),
    game: { id: 1, title: 'CTF', players_max: 20, objectives: objectives || [], zones: [], teams: [{ id: 1, sort: 1, name: 'Red', color: 'red' }, { id: 2, sort: 2, name: 'Blue', color: 'blue' }] },
    layout: { id: 1, name: 'Map', rev: 1, acks: [], base: null, doc: { schema: 1, kind: 'layout', cell_ft: 5, grid: { w: 30, h: 16 }, base: null, playable: null,
      layers: [{ id: 'zones', elements: [] }, { id: 'structures', elements: [] }, { id: 'markers', elements: [] }], labels: [], annotations: [] } }
  };
  context.cfg = JSON.stringify(cfg);
  context.rootEl = root;
  vm.runInContext('var c = JSON.parse(cfg); BgmCore.configure(c.catalog.map); BgmEditor.mount(rootEl, c);', context);
  const editor = context.BgmEditor || window.BgmEditor;
  return {
    root,
    markers: () => editor.store.doc().layers.filter((l) => l.id === 'markers')[0].elements.length,
    status: () => root.querySelector('.bgm-status-msg').textContent,
    check: (label) => { const box = root.querySelector('[aria-label="' + label + '"]'); box.checked = !box.checked; box.fire('change'); },
    place: () => root.querySelector('#bgm-place-starts').fire('click')
  };
}

test('the button places two starts and two respawns', () => {
  const ed = mountMapEditor();
  ed.place();
  assert.equal(ed.markers(), 4);
});

test('an objective without a label of its own shows the name of its type', () => {
  const ed = mountMapEditor([{ id: 7, type: 'capture_flag', label: '', sort: 0, team_id: null, stage: null }, { id: 8, type: 'custom', label: 'The well', sort: 1, team_id: null, stage: null }]);
  const text = ed.root.querySelector('.bgm-palette').textContent;
  assert.match(text, /1\. Capture the flag/);
  assert.match(text, /2\. The well/);
  assert.doesNotMatch(ed.root.textContent, /capture_flag/);
});

test('a locked or hidden marker layer gets nothing placed on it', () => {
  ['Lock Markers', 'Show Markers'].forEach((label) => {
    const ed = mountMapEditor();
    ed.check(label);
    ed.place();
    assert.equal(ed.markers(), 0, label);
    assert.equal(ed.status(), 'Some items are on locked layers', label);
  });
});

test('every map type the catalogue has stays in the palette, under More unless it is in the short list', () => {
  const ed = mountMapEditor();
  const armed = (sel) => ed.root.querySelector(sel).querySelectorAll('[data-armed]').map((b) => b.getAttribute('data-armed').split(':').slice(0, 3).join(':'));
  const more = armed('[data-group="More"]');
  const all = armed('.bgm-palette');
  // Objective markers and the game zone come from the game's own objectives and zones, so this empty game has none.
  const fromGame = ['type:markers:flag', 'type:markers:capture_point', 'type:markers:objective', 'type:zones:game_zone'];
  Object.keys(mapCatalog.layout_types).forEach((layer) => {
    Object.keys(mapCatalog.layout_types[layer]).forEach((type) => {
      const key = 'type:' + layer + ':' + type;
      if (fromGame.includes(key)) return;
      assert.ok(all.includes(key), key + ' is missing from the palette');
      const short = ['type:markers:team_start', 'type:markers:respawn', 'type:structures:wall', 'type:structures:cone', 'type:zones:out_of_bounds'].includes(key);
      assert.equal(more.includes(key), !short, key);
    });
  });
});
