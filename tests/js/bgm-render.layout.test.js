const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');
const R = require('../../orkui/template/default/script/battlegame-map/bgm-render.js');
const X = require('../../orkui/template/default/script/battlegame-map/bgm-export.js');

const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const load = (n) => JSON.parse(fs.readFileSync(path.join(dir, n + '.json'), 'utf8'));
const fx = load('layout-valid-ctf-on-base');
const base = C.validateField(load(fx.base).doc).clean;
const layout = C.validateLayout(fx.doc, base, fx.refs).clean;
const game = { teams: { 1: { name: 'Red', color: 'red' }, 2: { name: 'Blue', color: 'blue' } }, objectives: {} };
const walk = (v, f) => { f(v); (v.children || []).forEach((c) => walk(c, f)); };

test('the base is dimmed and carries no ids, so nothing in it can be hit', () => {
  const v = R.render({ layout, base, game }, { mode: 'edit' });
  const dim = v.children.find((c) => c.attrs && c.attrs['class'] === 'bgm-base-dim');
  assert.ok(dim);
  assert.equal(dim.attrs.opacity, 0.45);
  walk(dim, (n) => { assert.equal(n.attrs && n.attrs['data-id'], undefined); });
});

test('team colours come from the catalogue by key, never from the document', () => {
  const doc = JSON.parse(JSON.stringify(layout));
  doc.layers[2].elements[0].fill = 'url(javascript:alert(1))';
  const v = R.render({ layout: doc, base, game: { teams: { 1: { name: 'Red', color: 'red; background:url(x)' }, 2: game.teams[2] } } }, { mode: 'view' });
  let fills = [];
  walk(v, (n) => { if (n.tag === 'circle' && n.attrs.fill && n.attrs.fill !== 'none') fills.push(n.attrs.fill); });
  assert.ok(fills.length >= 5);
  fills.forEach((f) => assert.match(f, /^#[0-9a-fA-F]{3,8}$/));
});

test('a hostile label and team name are text, not markup', () => {
  const doc = JSON.parse(JSON.stringify(layout));
  doc.labels[0].text = '<script>alert(1)</script>';
  const v = R.render({ layout: doc, base, game: { teams: { 1: { name: '<img src=x onerror=alert(1)>', color: 'red' } } } }, { mode: 'view' });
  const svg = X.toSvgString(v);
  assert.doesNotMatch(svg, /<script/);
  assert.doesNotMatch(svg, /<img/);
  assert.match(svg, /&lt;script&gt;/);
});

test('every marker, zone and wall draws and the export legend names the teams', () => {
  const legend = R.layoutLegend({ layout, game });
  const labels = legend.map((e) => e.label);
  assert.ok(labels.includes('Red: Team start'));
  assert.ok(labels.includes('Blue: Team start'));
  assert.ok(labels.includes('Wall'));
  const svg = X.toSvgString(X.exportVnode({ layout, base, game, id: 5, name: 'North field' }));
  assert.match(svg, /^<\?xml/);
  assert.match(svg, /North field/);
  assert.equal(X.fileName({ layout, id: 5 }, 'svg'), 'layout-5.svg');
});

test('a free-grid layout draws the whole grid (or its own mask) as playable', () => {
  const free = C.validateLayout(load('layout-valid-free-grid-whole').doc, null, REFS0()).clean;
  const v = R.render({ layout: free, base: null, game }, { mode: 'view' });
  assert.ok(v.children.some((c) => c.attrs && c.attrs['class'] === 'bgm-playable'));
});
function REFS0() { return { team: [], objective: [], zone: [] }; }
