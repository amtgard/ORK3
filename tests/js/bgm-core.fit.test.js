const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');

const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const fit = (name) => JSON.parse(fs.readFileSync(path.join(dir, name + '.json'), 'utf8'));
const NAMES = fs.readdirSync(dir).filter((f) => /^fit-.*\.json$/.test(f)).map((f) => f.replace(/\.json$/, ''));

function input(fx) {
  return { layout: fx.layout, source_base: fx.source_base, target: fx.target, target_rules: fx.target_rules, source_rules: fx.source_rules, game: fx.game };
}

/** Recompute with the placement maths: no element the report accepts touches a no-go cell, and every point marker is on a usable cell. */
function assertNoGoClean(fx, rep) {
  if (!rep.doc) return;
  const roles = C.cellRoles(fx.target), w = roles.w, bad = {};
  rep.misfits.forEach((m) => { bad[m.id] = true; });
  rep.doc.layers.forEach((l) => l.elements.forEach((e) => {
    if (bad[e.id]) return;
    if (e.shape.kind === 'point') {
      const k = e.shape.y * w + e.shape.x;
      assert.equal(roles.nogo[k], 0, 'an accepted marker is in no-go');
      assert.equal(roles.playable[k], 1, 'an accepted marker is off the playable area');
    }
    assert.equal(C.containmentProblem(e.shape, l.id, w, roles.h, roles.playable, roles.nogo), null);
  }));
}

test('the fixture set is the one the plan names', () => {
  assert.deepEqual(NAMES.sort(), ['fit-as-drawn', 'fit-cut-keeps-orientation-best', 'fit-early-stop-zone', 'fit-marker-in-structure', 'fit-nogo-blocks-centre', 'fit-objective-lost', 'fit-only-mirrored', 'fit-only-rotated', 'fit-team-start-out', 'fit-too-large', 'fit-two-out']);
});

NAMES.forEach((name) => {
  test('fit fixture ' + name, () => {
    const fx = fit(name), rep = C.fitCheck(input(fx)), ex = fx.expect;
    assert.equal(rep.verdict, ex.verdict);
    if (ex.transform !== undefined) assert.deepEqual(rep.transform, ex.transform);
    if (ex.not_transform) assert.notDeepEqual(rep.transform, ex.not_transform);
    if (ex.misfit_ids) assert.deepEqual(rep.misfits.map((m) => m.id).sort(), ex.misfit_ids);
    if (ex.inside !== undefined) assert.equal(rep.inside, ex.inside);
    if (ex.terrain) assert.deepEqual(rep.terrain.map((t) => ({ id: t.id, type: t.terrain.type, name: t.terrain.name })), ex.terrain);
    if (ex.unplaced_objectives) assert.deepEqual(rep.unplaced_objectives, ex.unplaced_objectives);
    if (ex.needs) { assert.deepEqual(rep.needs, ex.needs); assert.deepEqual(rep.have, ex.have); }
    assert.equal(rep.distances_preserved, true);
    assertNoGoClean(fx, rep);
  });
});

test('distances are preserved for rect markers under a turn (review M2)', () => {
  const fx = fit('fit-only-rotated');
  const m3 = fx.layout.layers.find((l) => l.id === 'markers').elements.find((e) => e.id === 'm3');
  m3.shape = { kind: 'rect', x: 18, y: 12, w: 5, h: 2 };
  const rep = C.fitCheck(input(fx));
  assert.equal(rep.transform.rot % 180, 90, 'the layout still has to be turned');
  assert.equal(rep.distances_preserved, true);
});

test('terrain under a rect marker is found on any of its cells (review M2)', () => {
  const fx = fit('fit-as-drawn');
  const markers = fx.layout.layers.find((l) => l.id === 'markers').elements;
  const cp = markers.find((e) => e.type === 'capture_point');
  cp.shape = { kind: 'rect', x: cp.shape.x, y: cp.shape.y, w: 3, h: 3 };
  const cx = cp.shape.x + 2, cy = cp.shape.y + 2; // the rect's far corner cell, not its top-left
  fx.target.layers.find((l) => l.id === 'terrain').elements.push({ id: 'twater', type: 'water', name: 'Pond', note: '', shape: { kind: 'rect', x: cx, y: cy, w: 1, h: 1 } });
  const rep = C.fitCheck(input(fx));
  assert.equal(rep.verdict, 'fits');
  assert.ok(rep.terrain.some((t) => t.terrain.id === 'twater' && t.id === String(cp.id)), JSON.stringify(rep.terrain));
});

test('a misfit names its team and objective and the reason', () => {
  const fx = fit('fit-two-out'), rep = C.fitCheck(input(fx));
  rep.misfits.forEach((m) => { assert.equal(m.reason, 'outside_playable'); assert.equal(m.type, 'capture_point'); assert.ok(m.objective_id >= 1); });
});

test('a no-go hit names the zone', () => {
  const fx = fit('fit-as-drawn');
  // Put a no-go block over the capture point and a smaller playable area so the best placement still has to touch it.
  fx.target.nogo = [{ id: 'n1', name: 'Creek', note: '', runs: [[16, 13, 15]] }];
  fx.target.playable = C.toRuns((() => { const s = C.makeSet(30, 20); s.fill(1); return s; })(), 30, 20);
  const rep = C.fitCheck(input(fx));
  assert.notEqual(rep.verdict, 'does_not_fit');
  const hit = rep.misfits.find((m) => m.reason === 'in_nogo');
  if (hit) assert.deepEqual(hit.zone, { id: 'n1', name: 'Creek' });
  assertNoGoClean(fx, rep);
});

test('site conflicts and rule differences come from the rules given', () => {
  const fx = fit('fit-as-drawn');
  const game = Object.assign({}, fx.game, { props: [], no_projectiles: 'required' });
  const rep = C.fitCheck({ layout: fx.layout, target: fx.target, game, target_site: { name: 'Mill Park' },
    target_rules: [{ rule: 'no_projectiles', value_int: null, value_text: '' }], source_rules: [] });
  assert.ok(rep.conflicts.some((c) => c.rule === 'no_projectiles'));
  assert.deepEqual(rep.rule_diff.map((d) => [d.rule, d.kind]), [['no_projectiles', 'only_target']]);
  const none = C.fitCheck({ layout: fx.layout, target: fx.target, game, target_rules: [], source_rules: null });
  assert.deepEqual(none.rule_diff, []);
});

// ---- property test: seeded random layouts never put an accepted marker into no-go

function prng(seed) { let s = seed >>> 0; return () => { s = (Math.imul(s, 1664525) + 1013904223) >>> 0; return s / 4294967296; }; }

test('200 random layouts: no accepted element touches no-go, for any orientation or offset chosen', () => {
  const rnd = prng(20261214), int = (a, b) => a + Math.floor(rnd() * (b - a + 1));
  for (let n = 0; n < 200; n++) {
    const w = int(10, 30), h = int(10, 30), markers = [], cnt = int(1, 8);
    for (let i = 0; i < cnt; i++) markers.push({ id: 'm' + (i + 1), type: 'flag', shape: { kind: 'point', x: int(0, w - 1), y: int(0, h - 1) } });
    const layout = { schema: 1, kind: 'layout', cell_ft: 5, grid: { w, h }, base: { field_id: 1, version: 1 }, playable: null,
      layers: [{ id: 'zones', elements: [] }, { id: 'structures', elements: [] }, { id: 'markers', elements: markers }], labels: [], annotations: [] };
    const tw = int(10, 30), th = int(10, 30), play = C.makeSet(tw, th), nogo = C.makeSet(tw, th);
    for (let i = 0; i < play.length; i++) play[i] = rnd() < 0.9 ? 1 : 0;
    const runs = [];
    for (let k = 0; k < 3; k++) { const y = int(0, th - 1), x0 = int(0, tw - 1), x1 = Math.min(tw - 1, x0 + int(0, 5)); runs.push([y, x0, x1]); for (let x = x0; x <= x1; x++) nogo[y * tw + x] = 1; }
    const target = { schema: 1, kind: 'field', cell_ft: 5, grid: { w: tw, h: th }, north: 0, playable: C.toRuns(play, tw, th), nogo: [{ id: 'n1', name: 'X', note: '', runs }], layers: [{ id: 'terrain', elements: [] }, { id: 'features', elements: [] }], labels: [], annotations: [] };
    const fx = { target };
    const rep = C.fitCheck({ layout, target, game: { teams: [], objective_ids: [], players_max: null }, target_rules: [], source_rules: null });
    assertNoGoClean(fx, rep);
    if (rep.transform) assert.equal(rep.distances_preserved, true);
  }
});

// ---- worst case and the sliced runner

test('worst case: a 120 x 120 target with a 30 x 30 footprint of 400 markers', () => {
  const markers = [];
  for (let i = 0; i < 400; i++) markers.push({ id: 'm' + (i + 1), type: 'flag', shape: { kind: 'point', x: 5 + ((i * 7) % 30), y: 5 + Math.floor(i / 20) + ((i * 3) % 10) } });
  markers.push({ id: 'm401', type: 'flag', shape: { kind: 'point', x: 34, y: 34 } });
  const layout = { schema: 1, kind: 'layout', cell_ft: 5, grid: { w: 120, h: 120 }, base: { field_id: 1, version: 1 }, playable: null,
    layers: [{ id: 'zones', elements: [] }, { id: 'structures', elements: [] }, { id: 'markers', elements: markers.slice(0, 400) }], labels: [], annotations: [] };
  const play = C.makeSet(120, 120), nogo = C.makeSet(120, 120);
  for (let y = 0; y < 120; y++) for (let x = 0; x < 120; x++) { play[y * 120 + x] = 1; if (((x >> 3) + (y >> 3)) % 5 === 0) { play[y * 120 + x] = 1; nogo[y * 120 + x] = 1; } }
  const target = { schema: 1, kind: 'field', cell_ft: 5, grid: { w: 120, h: 120 }, north: 0, playable: C.toRuns(play, 120, 120), nogo: [{ id: 'n1', name: 'Grid', note: '', runs: C.toRuns(nogo, 120, 120) }], layers: [{ id: 'terrain', elements: [] }, { id: 'features', elements: [] }], labels: [], annotations: [] };
  const t0 = Date.now(), rep = C.fitCheck({ layout, target, game: { teams: [], objective_ids: [], players_max: null }, target_rules: [], source_rules: null });
  const ms = Date.now() - t0;
  console.log('worst case fitCheck ms:', ms);
  assert.ok(ms < 3000, 'took ' + ms + ' ms');
  assert.ok(rep.verdict);
  assertNoGoClean({ target }, rep);
});

test('the generator yields at least once per orientation', () => {
  const fx = fit('fit-two-out'), g = C.fitCheckSteps(input(fx));
  let yields = 0, r = g.next();
  while (!r.done) { yields++; assert.ok(r.value.done <= r.value.total); r = g.next(); }
  assert.ok(yields >= 8, 'yields: ' + yields);
  assert.equal(r.value.verdict, 'does_not_fit');
});

test('runFitCheck gives the same report in slices, and cancel stops further slices', async (t) => {
  const fx = fit('fit-two-out');
  const direct = C.fitCheck(input(fx));
  const prog = [];
  const run = C.runFitCheck(input(fx), { sliceMs: 0, onProgress: (p) => prog.push(p) });
  const rep = await run.promise;
  assert.deepEqual(rep, direct);
  assert.ok(prog.length >= 8);

  t.mock.timers.enable({ apis: ['setTimeout'] });
  const seen = [];
  let r2;
  r2 = C.runFitCheck(input(fx), { sliceMs: 0, onProgress: (p) => { seen.push(p); if (seen.length === 3) r2.cancel(); } });
  t.mock.timers.tick(1000);
  assert.equal(seen.length, 3, 'no step ran after cancel');
  t.mock.timers.tick(1000);
  assert.equal(seen.length, 3);
  t.mock.timers.reset();
  assert.deepEqual(await r2.promise, { cancelled: true });
});
