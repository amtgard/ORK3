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
  walk(v, (n) => { if (n.attrs && n.attrs['class'] === 'bgm-mark-body') fills.push(n.attrs.fill); });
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

test('a layout takes coloured walls and cones (boundaries); the colour and corner survive validation and draw', () => {
  const doc = JSON.parse(JSON.stringify(layout));
  const structs = doc.layers.find((l) => l.id === 'structures');
  structs.elements.push({ id: 's90', type: 'wall', name: '', note: '', color: 'violet', shape: { kind: 'line', points: [[6, 6], [12, 6]] } });
  structs.elements.push({ id: 's91', type: 'cone', name: '', note: '', color: 'pink', anchor: 'sw', shape: { kind: 'point', x: 8, y: 8 } });
  const r = C.validateLayout(doc, base, fx.refs);
  assert.equal(r.errors.length, 0, JSON.stringify(r.errors));
  const els = r.clean.layers.find((l) => l.id === 'structures').elements;
  assert.equal(els.find((e) => e.id === 's90').color, 'violet');
  assert.deepEqual([els.find((e) => e.id === 's91').color, els.find((e) => e.id === 's91').anchor], ['pink', 'sw']);
  const v = R.render({ layout: r.clean, base, game }, { mode: 'view' });
  const gs = [];
  walk(v, (n) => { if (n.tag === 'g' && n.attrs && ['s90', 's91'].indexOf(n.attrs['data-id']) >= 0) gs.push(n); });
  assert.equal(gs.length, 2);
  assert.ok(/bgm-c-violet/.test(gs[0].attrs['class']) && /bgm-c-pink/.test(gs[1].attrs['class']));
  assert.equal(gs[1].attrs.transform, 'translate(8.22 8.78)');
  const bad = JSON.parse(JSON.stringify(doc));
  bad.layers.find((l) => l.id === 'structures').elements[bad.layers.find((l) => l.id === 'structures').elements.length - 1].color = 'chartreuse';
  assert.ok(C.validateLayout(bad, base, fx.refs).errors.some((e) => e.code === 'bad_value'));
});

test('a cropped layout keeps its own markers, labels and rings that sit outside the base content', () => {
  const doc = JSON.parse(JSON.stringify(layout));
  const vbOf = (d) => R.render({ layout: d, base, game }, { mode: 'export', crop: true, palette: 'print', omitUi: true }).attrs.viewBox.split(' ').map(Number);
  const before = vbOf(doc);
  const markers = doc.layers.filter((l) => l.id === 'markers')[0];
  markers.elements.push({ id: 'm90', type: 'reeve', shape: { kind: 'point', x: 23, y: 15 } });
  doc.labels.push({ id: 'l90', text: 'Reeve post', at: [-4, -4], size: 'm' });
  const after = vbOf(doc);
  assert.ok(after[0] < before[0] || after[2] > before[2], 'wider than before: ' + before + ' -> ' + after);
  assert.ok(after[0] <= -4 - 1 && after[1] <= -4 - 1, 'the label at -4,-4 is inside: ' + after);
  assert.ok(after[0] + after[2] >= 24 && after[1] + after[3] >= 16, 'the marker at 23,15 is inside: ' + after);
});

test('in the print palette a range ring and a measure line carry their own stroke, so a stand-alone SVG still shows them', () => {
  const svgV = X.exportVnode({ layout, base, game, id: 1, name: 'CTF' });
  const rings = [], measures = [], texts = [];
  walk(svgV, (n) => {
    if (n.tag === 'circle' && n.attrs['class'] === 'bgm-ring') rings.push(n);
    if (n.tag === 'path' && n.attrs['class'] === 'bgm-measure') measures.push(n);
    if (n.tag === 'text' && /bgm-ring-text|bgm-measure-text/.test(n.attrs['class'] || '')) texts.push(n);
  });
  assert.ok(rings.length >= 1 && measures.length >= 1);
  rings.forEach((r) => { assert.equal(r.attrs.stroke, '#1f5fa8'); assert.equal(r.attrs['stroke-width'], 1.5); assert.equal(r.attrs['stroke-dasharray'], '6 4', 'dashes are in pixels: a non-scaling stroke measures them on the screen, and 0.6 of a pixel prints as a solid line'); });
  measures.forEach((m) => assert.ok(m.attrs.stroke && m.attrs['stroke-width']));
  texts.forEach((t) => { assert.ok(t.attrs.fill && t.attrs.stroke && t.attrs['paint-order'] === 'stroke'); });
  const screen = R.render({ layout, base, game }, { mode: 'view' });
  walk(screen, (n) => { if (n.attrs && n.attrs['class'] === 'bgm-ring') assert.equal(n.attrs.stroke, undefined, 'the screen palette leaves it to the stylesheet'); });
});

test('a layout export on a base carries the base no-go zone name and its safety note', () => {
  const svg = X.svgString({ layout, base, game, id: 1, name: 'CTF' });
  assert.ok(svg.includes('Parking lot'));
  assert.ok(svg.includes('Cars. Stay out.'));
});

test('a coloured wall and a cone get their own legend swatches in the export, and an icon draws its path', () => {
  const doc = JSON.parse(JSON.stringify(layout));
  const st = doc.layers.filter((l) => l.id === 'structures')[0];
  st.elements.push({ id: 's90', type: 'wall', color: 'red', name: 'Red wall: no crossing', shape: { kind: 'line', points: [[2, 2], [6, 2]] } },
    { id: 's91', type: 'cone', color: 'blue', shape: { kind: 'point', x: 8, y: 8 } });
  const svg = X.svgString({ layout: doc, base, game, id: 1 });
  assert.ok(svg.includes('Red wall: no crossing'));
  assert.ok(svg.includes('Cone (blue)'));
  assert.ok(svg.includes('stroke="' + C.catalog().map_colors.red.hex + '"'));
  const fld = JSON.parse(JSON.stringify(base));
  fld.layers.filter((l) => l.id === 'features')[0].elements.push({ id: 'e90', type: 'other', icon: 'plug', color: 'red', shape: { kind: 'point', x: 5, y: 5 } });
  const out = X.svgString({ field: fld, id: 1, version: 1 });
  assert.ok(out.includes('Power outlet'));
  assert.ok(out.includes('fill="' + C.catalog().map_colors.red.hex + '"'));
});

test('a print tree drops screen classes: only the root keeps bgm-svg bgm-print', () => {
  const v = X.exportVnode({ layout, base, game, id: 1, name: 'CTF' });
  X.stripClasses(v);
  assert.equal(v.attrs['class'], 'bgm-svg bgm-print');
  walk(v, (n) => { if (n !== v) assert.equal(n.attrs['class'], undefined, n.tag); });
  const s = X.toSvgString(v);
  assert.doesNotMatch(s, /bgm-pb-|bgm-label|bgm-context/);
});

const markOf = (v, id) => { let g = null; walk(v, (n) => { if (n.attrs && n.attrs['data-id'] === id) g = n; }); return g; };

test('a marker takes its team shape, the letter the legend gives it, and an ink that reads on its colour', () => {
  const doc = JSON.parse(JSON.stringify(layout));
  const markers = doc.layers.find((l) => l.id === 'markers');
  markers.elements = [{ id: 'm1', type: 'team_start', team_id: 1, shape: { kind: 'point', x: 5, y: 5 } }, { id: 'm2', type: 'respawn', team_id: 2, shape: { kind: 'point', x: 8, y: 5 } }, { id: 'm3', type: 'flag', seq: 2, shape: { kind: 'point', x: 11, y: 5 } }];
  const teams = { teams: { 1: { name: 'Red', color: 'red' }, 2: { name: 'Night', color: 'black' } } };
  const v = R.render({ layout: doc, base, game: teams }, { mode: 'view' });
  const part = (id, c) => markOf(v, id).children.find((k) => k.attrs['class'] === c);
  assert.notEqual(part('m1', 'bgm-mark-body').attrs.d, part('m2', 'bgm-mark-body').attrs.d, 'two teams differ by shape as well as colour');
  assert.equal(part('m1', 'bgm-mark-text').text, 'S', 'a start is S, as in the legend, not the R of Red (R is a respawn)');
  assert.equal(part('m3', 'bgm-mark-text').text, 'F2');
  assert.equal(part('m2', 'bgm-mark-text').attrs.fill, '#ffffff', 'white on the black team');
  const row = R.layoutLegend({ layout: doc, game: teams }).find((e) => e.label === 'Red: Team start');
  assert.equal(row.swatch.text, 'S');
  assert.equal(row.swatch.mark, C.catalog().team_colors.red.shape);
});

test('every team shape in the catalogue has an outline of its own', () => {
  const ds = Object.keys(C.catalog().team_colors).map((k) => R.markNodes(0, 0, C.catalog().team_colors[k].shape, '#ffffff', '#000000', 'S')[1].attrs.d);
  assert.equal(new Set(ds).size, ds.length);
  assert.equal(R.markNodes(0, 0, 'constructor', '#ffffff', '#000000', 'S')[1].attrs.d, R.markNodes(0, 0, 'circle', '#ffffff', '#000000', 'S')[1].attrs.d, 'an unknown shape is a circle');
});
