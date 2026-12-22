const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

/* A canvas that draws nothing but rejects what a browser would choke on: NaN, negative radii, unbalanced save/restore. */
function context() {
  const state = { depth: 0, calls: 0 };
  const gradient = { addColorStop(o, c) { assert.ok(o >= 0 && o <= 1, `stop ${o}`); assert.ok(!/NaN|undefined/.test(c), c); } };
  const g = new Proxy({ globalAlpha: 1 }, {
    get(o, k) {
      if (k in o) return o[k];
      return (...a) => {
        state.calls++;
        for (const v of a) if (typeof v === 'number') assert.ok(Number.isFinite(v), `${String(k)}(${a})`);
        if (k === 'arc') assert.ok(a[2] >= 0, `arc radius ${a[2]}`);
        if (k === 'ellipse') assert.ok(a[2] >= 0 && a[3] >= 0, `ellipse radii ${a[2]},${a[3]}`);
        if (k === 'createRadialGradient') assert.ok(a[2] >= 0 && a[5] >= 0, `gradient radii ${a}`);
        if (k === 'save') state.depth++;
        if (k === 'restore') assert.ok(--state.depth >= 0, 'restore without save');
        if (/^create.*Gradient$/.test(String(k))) return gradient;
      };
    },
    set(o, k, v) { assert.ok(!/NaN|undefined/.test(String(v)), `${String(k)} = ${v}`); o[k] = v; return true; },
  });
  return { g, state };
}
const canvases = [];
function element() {
  const ctx = context();
  const el = { style: {}, removed: false, setAttribute() {}, getContext: () => ctx.g, state: ctx.state, remove() { el.removed = true; } };
  canvases.push(el);
  return el;
}
const box = (left, top, width, height) => ({ left, top, width, height, right: left + width, bottom: top + height });
function hero(w, h) {
  const actions = () => (w > 700 ? box(w - 190, 40, 160, 80) : box(120, 90, 160, 60));
  const parts = {
    '.pn-avatar': { getBoundingClientRect: () => box(30, h / 2 - 40, 80, 80) },
    '.pn-hero-info': { right: Math.min(w - 10, 330) },
    '.pn-hero-actions': { children: [{ getBoundingClientRect: actions }], getBoundingClientRect: actions },
  };
  return { style: {}, clientWidth: w, clientHeight: h, getBoundingClientRect: () => box(0, 0, w, h), querySelector: s => parts[s] || null, appendChild() {}, insertBefore() {} };
}
global.document = {
  createElement: element,
  createTreeWalker: info => { let n = 0; return { nextNode: () => (n++ ? null : { nodeValue: 'Name', right: info.right }) }; },
  createRange: () => { let node; return { selectNodeContents(n) { node = n; }, getClientRects: () => [box(120, 20, node.right - 120, 30)] }; },
};
const FX = require('../../orkui/template/revised-frontend/script/paragon-fx.js');

for (const slug of FX.scenes) {
  test(`${slug} plays through at every width and cleans up`, () => {
    for (const [w, h] of [[300, 210], [768, 170], [1210, 168], [2400, 190]]) {
      canvases.length = 0;
      const el = hero(w, h);
      const m = FX.mount(el, slug, w);
      const [back, front] = canvases;
      for (let t = 0; t <= m.dur; t += 1 / 20) {
        m.seek(t);
        assert.equal(back.state.depth, 0, `unbalanced save at ${t}`);
        assert.equal(front.state.depth, 0, `unbalanced save at ${t}`);
      }
      assert.ok(back.state.calls > 1000);
      m.remove();
      assert.ok(back.removed && front.removed);
      assert.equal(el.style.transform, '');
    }
  });
}

test('every class the profile page can ask for has a scene, and none is left over', () => {
  const tpl = fs.readFileSync(path.join(__dirname, '../../orkui/template/revised-frontend/Playernew_index.tpl'), 'utf8');
  const block = tpl.match(/\$_pnAnimSupported = \[([\s\S]*?)\];/)[1];
  assert.deepEqual([...block.matchAll(/=> '(\w+)'/g)].map(m => m[1]).sort(), [...FX.scenes].sort());
});

test('a visit plays one scene at random and ignores unknown classes', () => {
  const held = ['nonsense', 'bard', 'color', 'wizard'];
  assert.deepEqual([0, 0.5, 0.999].map(r => FX.choose(held, () => r)), ['bard', 'color', 'wizard']);
  assert.equal(FX.choose(['nonsense'], Math.random), null);
  assert.equal(FX.choose([], Math.random), null);
});

test('nothing plays for people who ask for reduced motion', () => {
  global.matchMedia = () => ({ matches: true });
  canvases.length = 0;
  FX.play(hero(1210, 168), ['bard'], { delay: 0 });
  assert.equal(canvases.length, 0);
});
