const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-core.js');

const catalog = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegames', 'catalog.json'), 'utf8'));
const fields = (list) => list.map((p) => p.field);

// A game with everything the share gate asks for.
function full(over) {
  const core = Object.assign({
    title: 'Ring the Bell', summary: 'Hit the bell.', players_min: 6, team_structure: 'two_team', lives_mode: 'unlimited', respawn_trigger: 'instant',
    is_modifier: 0
  }, (over && over.core) || {});
  return Object.assign({ core, modes: [{ mode: 'ditch' }], objectives: [{ type: 'elimination', role: 'win', params: {} }], roles: [], zones: [] }, over && over.rest);
}

// ---------------------------------------------------------- share problems

test('shareProblems: a complete game has none', () => {
  assert.deepEqual(C.shareProblems(full()), []);
});

test('shareProblems: the numbers a reeve asks first (lives, pool, count, group)', () => {
  assert.deepEqual(fields(C.shareProblems(full({ core: { lives_mode: 'fixed_per_player', lives_count: null } }))), ['core.lives_count']);
  assert.deepEqual(C.shareProblems(full({ core: { lives_mode: 'fixed_per_player', lives_count: 3 } })), []);
  assert.deepEqual(fields(C.shareProblems(full({ core: { lives_mode: 'team_pool' } }))), ['core.lives_count']);
  assert.deepEqual(C.shareProblems(full({ core: { lives_mode: 'team_pool', lives_formula: '2 x players' } })), []);
  assert.deepEqual(C.shareProblems(full({ core: { lives_mode: 'team_pool', lives_count: 20 } })), []);
  for (const t of ['count', 'count_by_hit_severity', 'timed_wave']) {
    assert.deepEqual(fields(C.shareProblems(full({ core: { respawn_trigger: t } }))), ['core.respawn_seconds'], t);
    assert.deepEqual(C.shareProblems(full({ core: { respawn_trigger: t, respawn_seconds: 30 } })), [], t);
  }
  assert.deepEqual(fields(C.shareProblems(full({ core: { respawn_trigger: 'group_size' } }))), ['core.respawn_group']);
  assert.deepEqual(C.shareProblems(full({ core: { respawn_trigger: 'group_size', respawn_group: 5 } })), []);
});

test('shareProblems: a modifier needs only a title, a summary and one mode', () => {
  const bare = { core: { title: 'Blood and Steel', summary: 'Hits count double.', is_modifier: 1, lives_mode: 'unset', team_structure: 'unset', respawn_trigger: 'unset' }, modes: [{ mode: 'militia' }] };
  assert.deepEqual(C.shareProblems(bare), []);
  assert.deepEqual(fields(C.shareProblems({ core: { title: '', summary: '', is_modifier: 1 } })), ['core.title', 'core.summary', 'modes']);
  assert.ok(C.shareProblems({ core: { title: 'x', summary: 'y', is_modifier: 0 }, modes: [{ mode: 'ditch' }] }).length > 0);
});

test('linkProblems: a link needs a title, a summary and the rules text', () => {
  assert.deepEqual(C.linkProblems({}), [
    { field: 'core.title', message: 'Add a title.' },
    { field: 'core.summary', message: 'Add the objective in one line.' },
    { field: 'core.rules_md', message: 'Write the rules text.' }
  ]);
  const core = { title: 'Ring the Bell', summary: 'Hit the bell.', rules_md: 'Strike it.' };
  assert.deepEqual(C.linkProblems({ core }), []);
  assert.deepEqual(fields(C.linkProblems({ core: Object.assign({}, core, { rules_md: '  \n ' }) })), ['core.rules_md']);
  assert.deepEqual(fields(C.linkProblems({ core: { is_modifier: 1, title: 'x', summary: 'y' } })), ['core.rules_md']);
  assert.deepEqual(fields(C.shareProblems({ core })), ['modes', 'core.players_min', 'core.team_structure', 'core.lives_mode', 'core.respawn_trigger', 'objectives']);
});

// ------------------------------------------------- consistency (errors, warnings)

test('consistencyErrors: magic cannot be required when every mode is Ditch, Militia or Full class, no magic', () => {
  assert.ok(C.consistencyErrors({ magic: 'required' }, ['full_class_no_magic'])['core.magic']);
  assert.ok(C.consistencyErrors({ magic: 'required' }, ['ditch', 'full_class_no_magic'])['core.magic']);
  assert.ok(C.consistencyErrors({ magic: 'required' }, ['ditch', 'militia'])['core.magic']);
  assert.deepEqual(C.consistencyErrors({ magic: 'required' }, ['full_class_no_magic', 'full_class']), {});
  assert.deepEqual(C.consistencyErrors({ magic: 'required' }, []), {});
  assert.ok(C.consistencyErrors({ classes_mode: 'all' }, [{ mode: 'militia' }])['core.classes_mode']);
});

test('consistencyWarnings: a win target that differs from the objective number', () => {
  const doc = { core: { win_score_target: 5 }, objectives: [{ type: 'strike_target', role: 'win', params: { strikes_to_win: 3 } }] };
  assert.deepEqual(fields(C.consistencyWarnings(doc, catalog)), ['core.win_score_target']);
  doc.core.win_score_target = 3;
  assert.deepEqual(C.consistencyWarnings(doc, catalog), []);
  doc.core.win_score_target = null;
  assert.deepEqual(C.consistencyWarnings(doc, catalog), []);
  assert.equal(C.objectiveTarget(doc.objectives, catalog), 3);
  assert.equal(C.objectiveTarget([{ type: 'strike_target', role: 'secondary', params: { strikes_to_win: 3 } }], catalog), null);
  assert.equal(C.objectiveTarget([{ type: 'capture_flag', role: 'win', params: '{"captures_to_win":4}' }], catalog), 4);
});

test('consistencyWarnings: a VIP role that names no role', () => {
  const o = (r) => ({ core: {}, roles: [{ name: 'King' }], objectives: [{ type: 'vip_assassination', params: { vip_role: r } }] });
  assert.deepEqual(fields(C.consistencyWarnings(o('Captain'), catalog)), ['objectives.0.params.vip_role']);
  assert.deepEqual(C.consistencyWarnings(o('king'), catalog), []);
  assert.deepEqual(C.consistencyWarnings({ core: {}, roles: [], objectives: [{ type: 'vip_assassination', params: { vip_role: 'Captain' } }] }, catalog), []);
});

test('consistencyWarnings: where the dead wait against the zones listed', () => {
  assert.deepEqual(fields(C.consistencyWarnings({ core: { dead_zone: 'nirvana' }, zones: [] }, catalog)), ['core.dead_zone']);
  assert.deepEqual(fields(C.consistencyWarnings({ core: { dead_zone: 'jail' }, zones: [{ kind: 'nirvana' }] }, catalog)), ['core.dead_zone']);
  assert.deepEqual(C.consistencyWarnings({ core: { dead_zone: 'jail' }, zones: [{ kind: 'jail' }] }, catalog), []);
  assert.deepEqual(fields(C.consistencyWarnings({ core: { dead_zone: 'in_place' }, zones: [{ kind: 'nirvana' }] }, catalog)), ['core.dead_zone']);
  assert.deepEqual(C.consistencyWarnings({ core: { dead_zone: 'unset' }, zones: [{ kind: 'nirvana' }] }, catalog), []);
});

test('consistencyWarnings: rounds that rotate roles against role rotation none; Full class alone with no magic', () => {
  assert.deepEqual(fields(C.consistencyWarnings({ core: { round_structure: 'role_rotation', role_rotation: 'none' } }, catalog)), ['core.role_rotation']);
  assert.deepEqual(C.consistencyWarnings({ core: { round_structure: 'role_rotation', role_rotation: 'per_round' } }, catalog), []);
  assert.deepEqual(fields(C.consistencyWarnings({ core: { magic: 'none' }, modes: [{ mode: 'full_class' }] }, catalog)), ['core.magic']);
  assert.deepEqual(C.consistencyWarnings({ core: { magic: 'none' }, modes: [{ mode: 'full_class' }, { mode: 'ditch' }] }, catalog), []);
});

// ------------------------------------------------------------------- drafts

function memoryStorage() {
  const m = new Map();
  return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => { m.set(k, String(v)); }, removeItem: (k) => { m.delete(k); }, keys: () => [...m.keys()] };
}

test('drafts: written under bgl-draft-<id>, read back, cleared', () => {
  const st = memoryStorage();
  assert.equal(C.draftKey(null), 'bgl-draft-new');
  assert.equal(C.draftKey(42), 'bgl-draft-42');
  assert.equal(C.draftWrite(st, 42, '{"core":{}}', 1000), true);
  assert.deepEqual(st.keys(), ['bgl-draft-42']);
  assert.deepEqual(C.draftRead(st, 42), { t: 1000, doc: '{"core":{}}' });
  assert.equal(C.draftRead(st, 7), null);
  C.draftClear(st, 42);
  assert.equal(C.draftRead(st, 42), null);
});

test('drafts: junk or blocked storage never throws', () => {
  const st = memoryStorage();
  st.setItem('bgl-draft-1', 'not json');
  assert.equal(C.draftRead(st, 1), null);
  st.setItem('bgl-draft-2', '{"t":1,"doc":5}');
  assert.equal(C.draftRead(st, 2), null);
  const blocked = { getItem() { throw new Error('no'); }, setItem() { throw new Error('no'); }, removeItem() { throw new Error('no'); } };
  assert.equal(C.draftWrite(blocked, 1, '{}', 1), false);
  assert.equal(C.draftRead(blocked, 1), null);
  C.draftClear(blocked, 1);
  assert.equal(C.draftWrite(null, 1, '{}', 1), false);
});

test('drafts: offered only when they differ from the server copy', () => {
  const d = { t: 5, doc: '{"a":1}' };
  assert.equal(C.draftOffer(d, '{"a":1}'), null);
  assert.equal(C.draftOffer(d, '{"a":2}'), d);
  assert.equal(C.draftOffer(null, '{}'), null);
});

test('csrfToken: only a csrf refusal that carries a token gives one', () => {
  assert.equal(C.csrfToken({ status: 3, csrf: true, csrf_token: 'abc' }), 'abc');
  assert.equal(C.csrfToken({ status: 3, csrf: true }), null);
  assert.equal(C.csrfToken({ status: 3, csrf_token: 'abc' }), null);
  assert.equal(C.csrfToken({ status: 3, csrf: true, csrf_token: '' }), null);
  assert.equal(C.csrfToken(null), null);
  assert.equal(C.saveOutcome({ status: 3, csrf: true, csrf_token: 'abc' }), 'csrf');
});

// -------------------------------------------------------------- section hash

test('sectionFromHash: a known #bgl-sec-<id> gives the section, anything else null', () => {
  assert.equal(C.sectionFromHash('#bgl-sec-classes'), 'classes');
  assert.equal(C.sectionFromHash('bgl-sec-lives'), 'lives');
  assert.equal(C.sectionFromHash('#bgl-sec-layouts'), null, 'the layouts card is not a form section');
  assert.equal(C.sectionFromHash('#bgl-sec-nope'), null);
  assert.equal(C.sectionFromHash('#other'), null);
  assert.equal(C.sectionFromHash(''), null);
  assert.equal(C.sectionFromHash(undefined), null);
  for (const s of C.FORM_SECTIONS) assert.equal(C.sectionFromHash('#bgl-sec-' + s.id), s.id);
});

test('fieldLabel: an objective setting is named by the setting', () => {
  assert.equal(C.fieldLabel('objectives.0.params.vip_role'), 'Objective 1 vip role');
  assert.equal(C.fieldLabel('teams.0.name'), 'Team 1 name');
});

test('sectionsNeeded: the sections sharing still needs, in form order', () => {
  assert.deepEqual(C.sectionsNeeded({}), ['basics', 'players', 'teams', 'lives', 'objectives']);
  assert.deepEqual(C.sectionsNeeded(full()), []);
  assert.deepEqual(C.sectionsNeeded({ core: { title: 'T', summary: 'S', is_modifier: 1 }, modes: [{ mode: 'ditch' }] }), []);
});
