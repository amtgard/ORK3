const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');

const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const load = (n) => JSON.parse(fs.readFileSync(path.join(dir, n + '.json'), 'utf8'));
const rectBase = C.validateField(load('field-valid-rect').doc).clean;
const REFS = { team: [], objective: [], zone: [] };

function symmetric() {
  const doc = {
    schema: 1, kind: 'layout', cell_ft: 5, grid: { w: 20, h: 14 }, base: { field_id: 1, version: 1 }, playable: null,
    layers: [
      { id: 'zones', elements: [
        { id: 'z1', type: 'game_zone', shape: { kind: 'rect', x: 2, y: 2, w: 3, h: 2 } },
        { id: 'z2', type: 'woods', shape: { kind: 'cells', runs: [[5, 3, 6], [6, 3, 3]] } }] },
      { id: 'structures', elements: [{ id: 's1', type: 'wall', shape: { kind: 'line', points: [[4, 4], [9, 4], [9, 8]] } }] },
      { id: 'markers', elements: [{ id: 'm1', type: 'reeve', shape: { kind: 'point', x: 3, y: 3 } }] }],
    labels: [{ id: 'l1', text: 'Hi', at: [3.5, 2.5], size: 'm', rot: 30 }],
    annotations: [{ id: 'a1', type: 'range_ring', at: [3, 3], radius_ft: 20 }, { id: 'a2', type: 'measure', from: [2.5, 2.5], to: [6, 9.5] }]
  };
  return C.validateLayout(doc, rectBase, REFS).clean;
}

test('transform twice is the identity and one step stays valid (matches the PHP expectations)', () => {
  const clean = symmetric();
  assert.ok(clean);
  const roles = C.layoutRoles(clean, rectBase);
  for (const op of ['mirror_x', 'mirror_y', 'rot180']) {
    const once = C.transform(clean, op, roles);
    assert.notDeepEqual(once, clean, op);
    assert.deepEqual(C.validateLayout(JSON.parse(JSON.stringify(once)), rectBase, REFS).errors, [], op);
    assert.deepEqual(C.transform(once, op, roles), clean, op);
  }
  const mx = C.transform(clean, 'mirror_x', roles);
  assert.deepEqual(mx.layers[2].elements[0].shape, { kind: 'point', x: 16, y: 3 });
  assert.deepEqual(mx.layers[0].elements[0].shape, { kind: 'rect', x: 15, y: 2, w: 3, h: 2 });
  assert.equal(mx.labels[0].rot, 330);
});

test('clearRefs and remapRefs', () => {
  const fx = load('layout-valid-ctf-on-base');
  const base = C.validateField(load(fx.base).doc).clean;
  const doc = C.validateLayout(fx.doc, base, fx.refs).clean;
  const c = C.clearRefs(doc, { team: [2], objective: [], zone: [5] });
  assert.equal(c.cleared, 3);
  assert.doesNotMatch(JSON.stringify(c.doc), /"zone_id"|"team_id":2/);
  const m = C.remapRefs(doc, { team: { 1: 11, 2: 12 }, objective: { 10: 30 }, zone: {} });
  assert.equal(m.dropped, 1);
  assert.deepEqual(C.validateLayout(m.doc, base, { team: [11, 12], objective: [30], zone: [] }).errors, []);
  assert.equal(JSON.stringify(doc).includes('"team_id":11'), false, 'input unchanged');
});

test('mirrorForTeam copies the selection, mirrors it and re-points the team', () => {
  const fx = load('layout-valid-ctf-on-base');
  const base = C.validateField(load(fx.base).doc).clean;
  const doc = C.validateLayout(fx.doc, base, fx.refs).clean;
  const before = JSON.stringify(doc);
  const roles = C.layoutRoles(doc, base);
  const r = C.mirrorForTeam(doc, ['m1', 'm4'], 'mirror_x', 1, 2, roles);
  assert.equal(JSON.stringify(doc), before, 'input unchanged');
  assert.equal(r.ids.length, 2);
  const marks = r.doc.layers[2].elements;
  assert.equal(marks.length, 7);
  const added = marks.filter((e) => r.ids.includes(e.id));
  assert.deepEqual(added.map((e) => e.team_id), [2, 2]);
  assert.equal(added[0].shape.x, 2 + 21 - 3, 'mirrored about the playable box (x 2..21)');
  assert.equal(added[0].type, 'team_start');
});

test('snapToElements pulls a move onto a nearby edge or centre, by at most one cell, and leaves aligned moves alone', () => {
  const doc = symmetric();
  // z2 spans x 3..7; moved by 0.3 its left edge (3.3) is 0.2 from the centre of z1 (3.5): the nearest line wins.
  const s = C.snapToElements(doc, ['z2'], 0.3, 0);
  assert.ok(Math.abs(s.dx - 0.5) < 1e-9, 'dx ' + s.dx);
  assert.equal(s.dy, 0);
  // Already aligned (m1's right edge 4 + 0.5 lines up with a centre): unchanged.
  assert.equal(C.snapToElements(doc, ['m1'], 0.5, 0).dx, 0.5);
  // Nothing within a cell: unchanged.
  assert.deepEqual(C.snapToElements(doc, ['z2'], 0, 0).dx <= 1, true);
});

test('transform refuses to push cells off the grid, as PHP does (shared fixture)', () => {
  const fx = load('transform-off-grid');
  const clean = C.validateLayout(fx.doc, null, fx.refs).clean;
  assert.ok(clean);
  const roles = C.layoutRoles(clean, null);
  for (const c of fx.cases) {
    const out = C.transform(clean, c.op, roles);
    if (c.off_grid) { assert.equal(out, null, c.op); continue; }
    assert.deepEqual(out.layers[0].elements[0].shape.runs, c.zone_runs, c.op);
    assert.deepEqual(out.layers[2].elements[0].shape, c.marker, c.op);
  }
  // mirrorForTeam refuses too, instead of placing copies on another row.
  assert.equal(C.mirrorForTeam(clean, ['z1'], 'mirror_x', 1, 2, roles), null);
});

test('a marker on a staged objective takes the stage as its seq (twin of BattleGameMapTest)', () => {
  const doc = {
    schema: 1, kind: 'layout', cell_ft: 5, grid: { w: 20, h: 14 }, base: null, playable: null,
    layers: [
      { id: 'zones', elements: [] },
      { id: 'structures', elements: [] },
      { id: 'markers', elements: [
        { id: 'm1', type: 'objective', objective_id: 30, shape: { kind: 'point', x: 3, y: 3 } },
        { id: 'm2', type: 'flag', objective_id: 31, seq: 5, shape: { kind: 'point', x: 5, y: 3 } },
        { id: 'm3', type: 'item', objective_id: 32, shape: { kind: 'point', x: 7, y: 3 } },
        { id: 'm4', type: 'reeve', shape: { kind: 'point', x: 9, y: 3 } }] }],
    labels: [], annotations: []
  };
  const refs = { team: [], objective: [30, 31, 32], zone: [], objective_stage: { 30: 2, 31: 1 } };
  const r = C.validateLayout(JSON.parse(JSON.stringify(doc)), null, refs);
  assert.deepEqual(r.errors, []);
  const m = Object.fromEntries(r.clean.layers[2].elements.map((e) => [e.id, e]));
  assert.equal(m.m1.seq, 2, 'stage 2 objective: seq 2');
  assert.equal(m.m2.seq, 5, 'its own seq is kept');
  assert.equal('seq' in m.m3, false, 'an unstaged objective sets no seq');
  assert.equal('seq' in m.m4, false);
  const plain = C.validateLayout(JSON.parse(JSON.stringify(doc)), null, { team: [], objective: [30, 31, 32], zone: [] }).clean;
  assert.equal('seq' in plain.layers[2].elements[0], false, 'no stages known: nothing defaulted');
  assert.deepEqual(C.validateLayout(JSON.parse(JSON.stringify(r.clean)), null, refs).clean, r.clean, 'clean is stable');
});
