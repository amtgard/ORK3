const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Core = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
const R = require('../../orkui/template/default/script/battlegame-map/bgm-render.js');
const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
Core.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const fx = (name) => JSON.parse(fs.readFileSync(path.join(dir, name + '.json'), 'utf8')).doc;
const nodes = (v) => { const out = []; R.walk(v, (x) => out.push(x)); return out; };

test('the L-shaped field draws one playable path whose outline has six corners', () => {
  const v = R.render({ field: fx('field-valid-l-shape') });
  const play = nodes(v).filter((x) => x.tag === 'path' && /\bbgm-playable\b/.test(x.attrs['class']));
  assert.equal(play.length, 1);
  assert.equal((play[0].attrs.d.match(/[HV]/g) || []).length + 1, 6, play[0].attrs.d);
  assert.equal(play[0].attrs.d, 'M2 2H22V6H10V14H2Z');
});

test('outlinePath: a block, an L, a ring with a hole, and two blocks touching at a corner', () => {
  const set = (runs, w, h) => Core.runsToSet(runs, w, h);
  assert.equal(R.outlinePath(set([[0, 0, 1], [1, 0, 1]], 4, 4), 4, 4), 'M0 0H2V2H0Z');
  assert.equal(R.outlinePath(set([[0, 0, 2], [1, 0, 0], [2, 0, 0]], 4, 4), 4, 4), 'M0 0H3V1H1V3H0Z');
  const ring = R.outlinePath(set([[0, 0, 2], [1, 0, 0], [1, 2, 2], [2, 0, 2]], 3, 3), 3, 3);
  assert.equal((ring.match(/M/g) || []).length, 2, 'outer loop and the hole');
  assert.equal(R.outlinePath(Core.makeSet(3, 3), 3, 3), '');
  const corner = R.outlinePath(set([[0, 0, 0], [1, 1, 1]], 3, 3), 3, 3);
  assert.equal((corner.match(/M/g) || []).length, 2, 'blocks that only touch at a corner stay separate loops');
});

test('legend lists exactly what is on the map', () => {
  const l = R.legend({ field: fx('field-valid-l-shape') });
  assert.deepEqual(l.map((e) => e.label), ['Playable area', 'Parking lot', 'Tree', 'Fence']);
  assert.equal(l[1].note, 'Cars. Stay out.');
  assert.deepEqual(R.legend({ field: fx('field-valid-rect') }).map((e) => e.label), ['Playable area']);
});

function assertSafe(v, needles, skipAttrs) {
  skipAttrs = skipAttrs || [];
  const attrOk = new Set(R.ATTRS);
  const tagOk = new Set(R.TAGS);
  const texts = [];
  R.walk(v, (x) => {
    assert.ok(tagOk.has(x.tag), 'tag ' + x.tag);
    for (const [k, val] of Object.entries(x.attrs || {})) {
      if (val === undefined) continue;
      assert.ok(attrOk.has(k), 'attribute ' + k);
      if (skipAttrs.includes(k)) continue;
      for (const nd of needles) assert.ok(!String(val).includes(nd), 'attribute ' + k + ' carries ' + nd);
    }
    if (x.text !== null) texts.push(x.text);
  });
  return texts;
}

test('hostile label and no-go text appears only as text', () => {
  const doc = fx('field-label-script-text');
  const texts = assertSafe(R.render({ field: doc }), ['<script>', '<svg', 'onload', 'onerror', '"><']);
  assert.ok(texts.includes('<script>alert(1)</script>'));
  assert.ok(texts.includes('"><svg onload=alert(1)>'));
  // The same through the print palette and the edit mode.
  assertSafe(R.render({ field: doc }, { palette: 'print' }), ['<script>']);
  assertSafe(R.render({ field: doc }, { mode: 'edit', selection: new Set(['n1', 'l1']) }), ['<script>']);
});

test('a hostile document cannot smuggle markup through ids, types or sizes', () => {
  const doc = JSON.parse(JSON.stringify(fx('field-valid-l-shape')));
  doc.layers[1].elements[0].type = '" onload="x';
  doc.layers[1].elements[0].id = '"><script>';
  doc.layers[1].elements[1].name = '"><img src=x onerror=alert(1)>';
  doc.labels[0].size = '"><script>';
  doc.labels[0].id = 'l1" onclick="x';
  doc.nogo[0].id = 'n1"><b>';
  doc.layers[1].elements[0].shape = { kind: 'point', x: '1"><b>', y: 2 };
  const v = R.render({ field: doc });
  // aria-label is a value set through setAttribute (never parsed as markup), so it may carry a name verbatim.
  assertSafe(v, ['<script', '<b>', '"', '<img'], ['aria-label']);
  const classes = [];
  R.walk(v, (x) => { if (x.attrs && x.attrs['class']) classes.push(x.attrs['class']); });
  classes.forEach((c) => assert.match(c, /^[a-z0-9_ -]+$/, c));
});

test('grid off removes the grid; hidden layers remove their nodes', () => {
  const doc = fx('field-valid-l-shape');
  const withGrid = nodes(R.render({ field: doc }));
  assert.ok(withGrid.some((x) => /bgm-gridgroup/.test(x.attrs['class'] || '')));
  const noGrid = nodes(R.render({ field: doc }, { showGrid: false }));
  assert.ok(!noGrid.some((x) => /bgm-grid/.test(x.attrs['class'] || '')));
  const mud = fx('field-valid-cells-and-rect');
  assert.ok(nodes(R.render({ field: mud })).some((x) => /bgm-t-mud/.test(x.attrs['class'] || '')));
  const hidden = nodes(R.render({ field: mud }, { layersHidden: new Set(['terrain']) }));
  assert.ok(!hidden.some((x) => /bgm-t-mud|bgm-t-water/.test(x.attrs['class'] || '')));
  assert.ok(hidden.some((x) => /bgm-t-road/.test(x.attrs['class'] || '')));
  const noLabels = nodes(R.render({ field: doc }, { showLabels: false }));
  assert.ok(!noLabels.some((x) => x.tag === 'text' && /bgm-label/.test(x.attrs['class'] || '')));
});

test('elements carry their id, a role and an accessible name', () => {
  const doc = fx('field-valid-l-shape');
  const el = nodes(R.render({ field: doc })).filter((x) => /\bbgm-el\b/.test(x.attrs['class'] || ''));
  assert.equal(el.length, 2);
  el.forEach((x) => { assert.equal(x.attrs.role, 'img'); assert.ok(x.attrs['aria-label']); assert.match(x.attrs['data-id'], /^e[0-9]+$/); });
  assert.equal(el.find((x) => x.attrs['data-id'] === 'e2').attrs['aria-label'], 'Chain fence');
  assert.equal(el.find((x) => x.attrs['data-id'] === 'e1').attrs['aria-label'], 'Tree', 'unnamed elements use the type name');
});

test('the print palette writes explicit colours and every pattern it uses exists', () => {
  const v = R.render({ field: fx('field-valid-cells-and-rect') }, { palette: 'print' });
  const all = nodes(v);
  const ids = new Set(all.filter((x) => x.attrs.id).map((x) => x.attrs.id));
  all.forEach((x) => {
    const m = /^url\(#(.+)\)$/.exec(String(x.attrs.fill || ''));
    if (m) assert.ok(ids.has(m[1]), 'pattern ' + m[1]);
    const mk = /^url\(#(.+)\)$/.exec(String(x.attrs['marker-end'] || ''));
    if (mk) assert.ok(ids.has(mk[1]));
    if (x.tag === 'use') assert.ok(ids.has(x.attrs.href.slice(1)), x.attrs.href);
  });
  const play = all.find((x) => /bgm-playable/.test(x.attrs['class'] || ''));
  assert.equal(play.attrs.fill, '#f8fbf2');
  assert.ok(/bgm-print/.test(v.attrs['class']));
  const screen = R.render({ field: fx('field-valid-cells-and-rect') });
  assert.equal(nodes(screen).find((x) => /bgm-playable/.test(x.attrs['class'] || '')).attrs.fill, undefined, 'screen colours come from the stylesheet');
});

test('viewBox covers the canvas plus the label margin, or just the content when cropped', () => {
  const doc = fx('field-valid-rect');
  assert.equal(R.render({ field: doc }).attrs.viewBox, '-10 -10 40 34');
  const crop = R.viewBoxFor(doc, { crop: true });
  assert.ok(crop[2] < 40 && crop[2] >= 16);
  assert.equal(R.render({ field: doc }, { crop: true }).attrs.viewBox.split(' ').length, 4);
});

test('edit mode keeps rects and polygons as drawn; view mode draws their cells', () => {
  const doc = fx('field-valid-polygon-terrain');
  assert.ok(nodes(R.render({ field: doc }, { mode: 'edit' })).some((x) => x.tag === 'polygon'));
  assert.ok(!nodes(R.render({ field: doc })).some((x) => x.tag === 'polygon'));
  const rect = fx('field-valid-cells-and-rect');
  assert.ok(nodes(R.render({ field: rect }, { mode: 'edit' })).some((x) => x.tag === 'rect' && /bgm-t-water/.test(x.attrs['class'])));
});

test('ghosts and selection draw overlays in edit mode', () => {
  const doc = fx('field-valid-l-shape');
  const v = R.render({ field: doc }, { mode: 'edit', selection: new Set(['e2']), ui: { ghost: [{ type: 'cells', cells: [[3, 3], [4, 3]] }, { type: 'measure', a: [1, 1], b: [4, 5], text: '25 ft' }, { type: 'ring', cx: 5, cy: 5, r: 4, text: '20 ft' }] } });
  const ui = nodes(v).filter((x) => x.attrs && /bgm-ui/.test(x.attrs['class'] || ''));
  assert.equal(ui.length, 1);
  const kinds = nodes(ui[0]).map((x) => x.attrs['class'] || '');
  assert.ok(kinds.some((c) => /bgm-selframe/.test(c)));
  assert.ok(kinds.some((c) => /bgm-handle/.test(c)), 'a line shows its vertex handles');
  assert.ok(kinds.some((c) => /bgm-ghost/.test(c)));
  assert.ok(kinds.some((c) => /bgm-measure/.test(c)));
  assert.ok(kinds.some((c) => /bgm-ring/.test(c)));
  assertSafe(v, ['<script']);
});

// A tiny DOM, enough to check mount(): the whitelist is enforced when real nodes are made.
function fakeDocument() {
  const mk = (tag) => ({ tag, attrs: {}, kids: [], text: null,
    setAttribute(k, v) { this.attrs[k] = v; }, appendChild(c) { this.kids.push(c); }, set textContent(t) { this.text = t; }, get textContent() { return this.text; } });
  return { createElementNS: (ns, tag) => Object.assign(mk(tag), { ns }), createTextNode: () => mk('#text') };
}

test('mount builds only whitelisted tags and attributes and uses textContent for text', () => {
  const v = R.render({ field: fx('field-label-script-text') });
  // Slip in things a hostile tree might carry.
  v.children.push({ tag: 'script', attrs: { src: 'x' }, children: [], text: 'alert(1)' });
  v.children.push({ tag: 'g', attrs: { onclick: 'x', 'class': 'ok', href: 'javascript:alert(1)' }, children: [{ tag: 'use', attrs: { href: 'https://evil/x.svg#a' }, children: [], text: null }], text: null });
  const svg = R.mount(v, fakeDocument());
  let sawScript = false, sawOnclick = false, sawBadHref = false, sawText = false;
  (function walk(e) {
    if (e.tag === 'script') sawScript = true;
    if ('onclick' in e.attrs) sawOnclick = true;
    if (e.attrs.href && !R.HREF_RE.test(e.attrs.href)) sawBadHref = true;
    if (e.text === '<script>alert(1)</script>') sawText = true;
    e.kids.forEach(walk);
  })(svg);
  assert.deepEqual([sawScript, sawOnclick, sawBadHref, sawText], [false, false, false, true]);
  assert.equal(svg.ns, R.SVG_NS);
});
