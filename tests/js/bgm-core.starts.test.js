const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');

const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
C.setMode('layout');
const load = (n) => JSON.parse(fs.readFileSync(path.join(dir, n + '.json'), 'utf8'));
const REFS = { team: [1, 2], objective: [], zone: [] };

function blank(w, h, markers) {
  return {
    schema: 1, kind: 'layout', cell_ft: 5, grid: { w: w, h: h }, base: null, playable: null,
    layers: [{ id: 'zones', elements: [] }, { id: 'structures', elements: [] }, { id: 'markers', elements: markers || [] }],
    labels: [], annotations: []
  };
}
const rows = (doc) => doc.layers.filter((l) => l.id === 'markers')[0].elements
  .map((e) => [e.type, e.team_id, e.shape.x, e.shape.y]);
function place(doc, teams) {
  C.setLayoutContext(null, REFS);
  return C.placeStarts(doc, teams || [1, 2], C.cellRoles(doc));
}

test('a long field: starts inside the ends, respawns at the ends, on the centre line', () => {
  assert.deepEqual(rows(place(blank(30, 16))), [
    ['team_start', 1, 5, 7], ['team_start', 2, 24, 7], ['respawn', 1, 1, 7], ['respawn', 2, 28, 7]]);
});

test('a tall field runs top to bottom', () => {
  assert.deepEqual(rows(place(blank(8, 20))), [
    ['team_start', 1, 3, 4], ['team_start', 2, 3, 15], ['respawn', 1, 3, 1], ['respawn', 2, 3, 18]]);
});

test('on an L-shaped field each marker takes the nearest open square and adds no problem', () => {
  const fx = load('field-valid-l-shape');
  C.setMode('field');
  const base = C.validateField(fx.doc).clean;
  C.setMode('layout');
  const doc = blank(base.grid.w, base.grid.h);
  doc.base = { field_id: 1, version: 1 };
  C.setLayoutContext(base, REFS);
  const out = C.placeStarts(doc, [1, 2], C.cellRoles(doc));
  assert.deepEqual(rows(out).map((r) => [r[2], r[3]]), [[6, 7], [17, 5], [3, 7], [20, 5]]);
  assert.deepEqual(C.newProblems(doc, out), []);
});

test('the placed starts are far enough apart', () => {
  const out = place(blank(30, 16));
  const clean = C.validateLayout(out, null, REFS).clean;
  assert.ok(clean);
  const warns = C.layoutWarnings(clean, C.cellRoles(clean), { teams: [{ id: 1 }, { id: 2 }], objective_ids: [], players_max: null }, null);
  assert.deepEqual(warns.filter((w) => w.code === 'spawns_close'), []);
});

test('null when it cannot be done', () => {
  assert.equal(place(blank(9, 9)), null);
  assert.equal(place(blank(4, 4)), null);
  assert.equal(place(blank(30, 16), [1]), null);
  assert.equal(place(blank(30, 16), [1, 2, 3]), null);
  const none = blank(30, 16);
  none.playable = [];
  assert.equal(place(none), null);
});

test('a square that already has a marker is left alone', () => {
  const out = place(blank(30, 16, [{ id: 'm1', type: 'reeve', shape: { kind: 'point', x: 5, y: 7 }, name: '', note: '' }]));
  const start = rows(out).filter((r) => r[0] === 'team_start' && r[1] === 1)[0];
  assert.notDeepEqual([start[2], start[3]], [5, 7]);
});

test('the input document is unchanged', () => {
  const doc = blank(30, 16);
  const before = JSON.parse(JSON.stringify(doc));
  const out = place(doc);
  assert.notEqual(out, doc);
  assert.deepEqual(doc, before);
});
