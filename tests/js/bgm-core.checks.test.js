// Layout and field checks added with the map-check package: numbers on warnings, reeves on context, hazards, fit verdict.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');

const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const load = (n) => JSON.parse(fs.readFileSync(path.join(dir, n + '.json'), 'utf8'));
const baseOf = (n) => C.validateField(load(n).doc).clean;
const warnsOf = (name) => {
  const fx = load(name), base = fx.base ? baseOf(fx.base) : null;
  const r = C.validateLayout(fx.doc, base, fx.refs);
  assert.deepEqual(r.errors, []);
  return C.layoutWarnings(r.clean, C.layoutRoles(r.clean, base), fx.game, base);
};

test('spawn warnings carry the measured and the threshold feet', () => {
  const w = warnsOf('layout-warn-spawns-close').find((e) => e.code === 'spawns_close');
  assert.equal(typeof w.ft, 'number');
  assert.ok(Number.isInteger(w.ft) && w.ft < 50, JSON.stringify(w));
  assert.equal(w.min_ft, 50);
  const e = warnsOf('layout-warn-spawn-near-enemy-start').find((x) => x.code === 'spawn_near_enemy_start');
  assert.ok(Number.isInteger(e.ft) && e.ft < 20);
  assert.equal(e.min_ft, 20);
});

test('the room warning carries square feet per player and the player count', () => {
  const w = warnsOf('layout-warn-density').find((e) => e.code === 'density_low');
  assert.ok(Number.isInteger(w.sqft) && w.sqft < 100, JSON.stringify(w));
  assert.ok(w.players > 0);
});

test('marker_on_ground names the ground; near-no-go names the distance', () => {
  const g = warnsOf('layout-warn-marker-on-water').filter((e) => e.code === 'marker_on_ground').map((e) => e.ground).sort();
  assert.deepEqual(g, ['hazard', 'mud', 'structure', 'structure', 'water']);
  const n = warnsOf('layout-warn-spawn-near-nogo').filter((e) => e.code === 'spawn_near_nogo').map((e) => [e.ft, e.near]).sort();
  assert.deepEqual(n, [[10, 'nogo'], [5, 'hazard']].sort());
});

test('without a base there are no ground checks', () => {
  const fx = load('layout-warn-marker-on-water');
  const base = baseOf(fx.base), r = C.validateLayout(fx.doc, base, fx.refs);
  const w = C.layoutWarnings(r.clean, C.layoutRoles(r.clean, base), fx.game);
  assert.ok(!w.some((e) => e.code === 'marker_on_ground'));
});

test('owned_imbalance reports the most exposed marker once per objective, with both distances', () => {
  const w = warnsOf('layout-warn-owned-imbalance').filter((e) => e.code === 'owned_imbalance');
  assert.equal(w.length, 1);
  assert.equal(w[0].objective, 10);
  assert.ok(w[0].ft_min < w[0].ft_max);
});

test('a reeve may stand on context but never in no-go', () => {
  const fx = load('layout-ok-reeve-on-sideline'), base = baseOf(fx.base), roles = C.cellRoles(base), w = base.grid.w;
  const shape = { kind: 'point', x: 15, y: 10 };
  assert.equal(C.containmentProblem(shape, 'markers', w, base.grid.h, roles.playable, roles.nogo), 'outside_playable');
  assert.equal(C.containmentProblem(shape, 'markers', w, base.grid.h, roles.playable, roles.nogo, 'reeve'), null);
  assert.equal(C.containmentProblem(shape, 'markers', w, base.grid.h, roles.playable, roles.nogo, 'monster_start'), null);
  assert.equal(C.containmentProblem(shape, 'markers', w, base.grid.h, roles.playable, roles.nogo, 'flag'), 'outside_playable');
  const inNogo = { kind: 'point', x: 1, y: 14 };
  assert.equal(C.containmentProblem(inNogo, 'markers', w, base.grid.h, roles.playable, roles.nogo, 'reeve'), 'in_nogo');
});

test('show_label is kept on hazards, areas and points, and dropped on a tree', () => {
  const doc = load('field-valid-element-styles').doc, r = C.validateField(doc);
  const f = r.clean.layers[1].elements;
  assert.equal(f[5].show_label, true);
  assert.ok(!('show_label' in f[6]));
});

test('the coloured types come from the catalogue when it names them', () => {
  const cat = JSON.parse(JSON.stringify(C.catalog()));
  const doc = JSON.parse(JSON.stringify(load('field-valid-element-styles').doc));
  doc.layers[1].elements.push({ id: 'e9', type: 'fence', shape: { kind: 'line', points: [[2, 9], [9, 9]] }, color: 'red' });
  assert.ok(!('color' in C.validateField(doc).clean.layers[1].elements[7]));
  cat.colored_types = ['wall', 'cone', 'context_area', 'other', 'fence'];
  C.configure(cat);
  try { assert.equal(C.validateField(doc).clean.layers[1].elements[7].color, 'red'); } finally { C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8'))); }
});

test('a fit that loses only cones still fits with changes; one that loses an objective does not', () => {
  const fx = load('fit-objective-lost');
  const run = (f) => C.fitCheck({ layout: f.layout, target: f.target, game: f.game, target_rules: [], source_rules: null });
  assert.equal(run(fx).verdict, 'does_not_fit');
  // Lose two cones instead of the flags: keep the flags where they fit, push two cones off the playable area.
  const f2 = JSON.parse(JSON.stringify(fx));
  const mk = f2.layout.layers[2].elements;
  mk[2].shape.x = 10; mk[3].shape.x = 11;
  f2.layout.layers[1].elements[16].shape.x = 25; f2.layout.layers[1].elements[17].shape.x = 26;
  const rep = run(f2);
  assert.equal(rep.verdict, 'fits_with_changes', JSON.stringify(rep.misfits));
  assert.deepEqual(rep.unplaced_objectives, []);
});

test('a reeve on the sideline of the target is not a misfit', () => {
  const fx = load('fit-as-drawn');
  fx.layout.layers[2].elements.push({ id: 'm9', type: 'reeve', shape: { kind: 'point', x: 14, y: 17 } });
  fx.target.playable = fx.target.playable.filter((r) => r[0] < 16);
  const rep = C.fitCheck({ layout: fx.layout, target: fx.target, game: fx.game, target_rules: [], source_rules: null });
  assert.ok(!rep.misfits.some((m) => m.type === 'reeve'), JSON.stringify(rep.misfits));
});

test('a hard surface raises the soft warning without the rule, once', () => {
  const game = { running_heavy: 1, intensity: 2, props: [] };
  const site = { name: 'Lot 4', surface: 'pavement' };
  const got = C.siteConflicts(game, [], site);
  assert.deepEqual(got.map((e) => [e.rule, e.level]), [['hard_surface', 'warn']]);
  assert.equal(C.siteConflicts(game, [], { surface: 'grass' }).length, 0);
  assert.equal(C.siteConflicts(game, [{ rule: 'hard_surface', value_int: null, value_text: '' }], site).length, 1);
});
