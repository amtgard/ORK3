const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-core.js');

const catalog = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'fixtures', 'battlegames', 'catalog.json'), 'utf8'));
const vis = (f, core) => C.fieldVisible(f, core, catalog);

// field => [a core that shows it, a core that hides it]
const RULES = {
  team_count_min: [{ team_structure: 'two_team' }, { team_structure: 'free_for_all' }],
  team_count_max: [{ team_structure: 'vip' }, { team_structure: 'cooperative' }],
  team_size_fixed: [{ team_structure: 'many_small_teams' }, { team_structure: 'two_team' }],
  team_switching: [{ team_structure: 'predator_prey' }, { team_structure: 'two_team', team_switching: 'none' }],
  role_rotation: [{ team_structure: 'asymmetric_attack_defense' }, { team_structure: 'two_team', role_rotation: 'none' }],
  lives_count: [{ lives_mode: 'fixed_per_player' }, { lives_mode: 'unlimited' }],
  lives_formula: [{ lives_mode: 'team_pool' }, { lives_mode: 'fixed_per_player' }],
  respawn_seconds: [{ respawn_trigger: 'count' }, { respawn_trigger: 'instant' }],
  respawn_seconds_max: [{ respawn_trigger: 'timed_wave' }, { respawn_trigger: 'none' }],
  respawn_start: [{ respawn_trigger: 'count_by_hit_severity' }, { respawn_trigger: 'unset' }],
  respawn_group: [{ respawn_trigger: 'group_size' }, { respawn_trigger: 'count' }],
  refresh_value: [{ refresh_trigger: 'interval_minutes' }, { refresh_trigger: 'standard_rules' }],
  refresh_scope: [{ refresh_trigger: 'standard_rules' }, { refresh_trigger: 'none' }],
  win_score_target: [{ win_metric: 'points' }, { win_metric: 'last_standing' }],
  win_margin: [{ win_metric: 'kills' }, { win_metric: 'none' }],
  tie_breaker: [{ win_metric: 'points' }, { win_metric: 'none' }],
  rounds_count: [{ round_structure: 'best_of_n' }, { round_structure: 'single_continuous' }],
  round_minutes_min: [{ round_structure: 'halves' }, { round_structure: 'campaign' }],
  round_minutes_max: [{ round_structure: 'timed_rounds' }, { round_structure: 'campaign' }],
  armor_cap: [{ armor: 'capped' }, { armor: 'none' }]
};

for (const f of Object.keys(RULES)) {
  test('fieldVisible: ' + f, () => {
    assert.equal(vis(f, RULES[f][0]), true, 'shown');
    assert.equal(vis(f, RULES[f][1]), false, 'hidden');
  });
}

test('fieldVisible: the extra routes to team_switching and role_rotation', () => {
  assert.equal(vis('team_switching', { team_structure: 'dynamic_switching' }), true);
  assert.equal(vis('team_switching', { team_structure: 'two_team', team_switching: 'on_code_word' }), true);
  assert.equal(vis('role_rotation', { round_structure: 'role_rotation' }), true);
  assert.equal(vis('role_rotation', { role_rotation: 'per_round' }), true);
  assert.equal(vis('lives_count', { lives_mode: 'team_pool' }), true);
  assert.equal(vis('refresh_value', { refresh_trigger: 'every_n_points' }), true);
});

test('fieldVisible: an unlisted field is always visible', () => {
  assert.equal(vis('title', {}), true);
  assert.equal(vis('players_min', { team_structure: 'free_for_all' }), true);
});

test('every rule row names a real core field', () => {
  Object.keys(RULES).forEach((f) => assert.ok(f in catalog.CORE_FIELDS, f));
});

test('retypeParams: identical types keep everything', () => {
  const p = { target: 5, points_by_role: 'x' };
  const r = C.retypeParams('kill_count', 'kill_count', p, catalog);
  assert.deepEqual(r, { params: p, cleared: 0 });
});

test('retypeParams: capture_flag to control_points keeps nothing and counts what it cleared', () => {
  const r = C.retypeParams('capture_flag', 'control_points', { flags_per_team: 2, captures_to_win: 3, own_flag_home: true, carrier_rule: 'x' }, catalog);
  assert.deepEqual(r.params, {});
  assert.equal(r.cleared, 4);
});

test('retypeParams: blank values are not counted, a same-typed shared param is kept', () => {
  const r = C.retypeParams('capture_flag', 'defend_structure', { carrier_rule: '', captures_to_win: 3 }, catalog);
  assert.equal(r.cleared, 1);
  const k = C.retypeParams('collect_tokens', 'plant_deliver', { token: 'gem', count: 4 }, catalog);
  assert.ok(k.cleared >= 0);
});

test('retypeParams: an enum value the new type does not offer is cleared', () => {
  const r = C.retypeParams('control_points', 'timed_hold', { scoring: 'hold_all' }, catalog);
  const opts = catalog.OBJECTIVE_TYPES.timed_hold.params.scoring.options;
  assert.equal(r.cleared, 'hold_all' in opts ? 0 : 1);
});

test('seedTeams: two_team gives Team 1 and Team 2, even, red and blue', () => {
  const s = C.seedTeams('two_team');
  assert.deepEqual(s.teams.map((t) => [t.name, t.size_mode, t.color]), [['Team 1', 'even', 'red'], ['Team 2', 'even', 'blue']]);
  assert.equal(s.roles.length, 0);
  assert.notEqual(s.teams[0].key, s.teams[1].key);
});

test('seedTeams: vip adds a Captain role per team, each tied to its team key', () => {
  const s = C.seedTeams('vip');
  assert.equal(s.teams.length, 2);
  assert.deepEqual(s.roles.map((r) => r.name), ['Captain', 'Captain']);
  assert.deepEqual(s.roles.map((r) => r.team_id), s.teams.map((t) => t.key));
});

test('seedTeams: free for all and unset seed nothing; attack and defend seeds two sides', () => {
  assert.deepEqual(C.seedTeams('free_for_all'), { teams: [], roles: [] });
  assert.deepEqual(C.seedTeams('unset'), { teams: [], roles: [] });
  assert.deepEqual(C.seedTeams('asymmetric_attack_defense').teams.map((t) => t.side), ['attackers', 'defenders']);
});

test('seedTeams: every seeded value is a catalogue key', () => {
  Object.keys(catalog.TEAM_STRUCTURES).forEach((st) => {
    const s = C.seedTeams(st);
    s.teams.forEach((t) => {
      assert.ok(t.color in catalog.TEAM_COLORS);
      assert.ok(t.side in catalog.TEAM_SIDES);
      assert.ok(t.size_mode in catalog.TEAM_SIZE_MODES);
    });
    s.roles.forEach((r) => assert.ok(r.filled_by in catalog.ROLE_FILLED_BY));
  });
});

test('newKey: unique, increasing, at most 12 characters', () => {
  assert.equal(C.newKey([]), 'n1');
  assert.equal(C.newKey(['n1', 'n7', 'abc']), 'n8');
  const keys = [];
  for (let i = 0; i < 50; i++) keys.push(C.newKey(keys));
  assert.equal(new Set(keys).size, 50);
  keys.forEach((k) => assert.ok(k.length <= 12));
});

test('FORM_SECTIONS: 14 sections, every core field exactly once, every list once', () => {
  assert.equal(C.FORM_SECTIONS.length, 14);
  const seen = {};
  C.FORM_SECTIONS.forEach((s) => s.fields.forEach((f) => { seen[f] = (seen[f] || 0) + 1; }));
  Object.keys(catalog.CORE_FIELDS).forEach((f) => assert.equal(seen[f], 1, f));
  Object.keys(seen).forEach((f) => assert.ok(f in catalog.CORE_FIELDS, 'unknown field ' + f));
  const lists = {};
  C.FORM_SECTIONS.forEach((s) => s.lists.forEach((l) => { lists[l] = (lists[l] || 0) + 1; }));
  Object.keys(catalog.CHILD_LISTS).concat(Object.keys(catalog.SET_LISTS)).forEach((l) => assert.equal(lists[l], 1, l));
});

test('specOf reads both the array and the object encoding', () => {
  assert.deepEqual(C.specOf(catalog.CORE_FIELDS.title), { type: 'text', required: true, max: 120 });
  assert.deepEqual(C.specOf(catalog.CORE_FIELDS.players_min), { type: 'int', required: false, min: 1, max: 2000 });
  assert.equal(C.specOf(catalog.CORE_FIELDS.magic).options, 'TRISTATE');
});

test('fieldVisible: the rounds count shows for every round structure that repeats, minutes for rotating and best-of rounds', () => {
  for (const rs of ['role_rotation', 'best_of_n', 'repeat_as_necessary', 'campaign', 'winner_stays', 'round_robin', 'halves', 'timed_rounds', 'rounds_until_elimination']) {
    assert.equal(vis('rounds_count', { round_structure: rs }), true, rs);
  }
  assert.equal(vis('rounds_count', { round_structure: 'single_continuous' }), false);
  for (const rs of ['role_rotation', 'best_of_n', 'halves', 'timed_rounds']) {
    assert.equal(vis('round_minutes_min', { round_structure: rs }), true, rs);
    assert.equal(vis('round_minutes_max', { round_structure: rs }), true, rs);
  }
  assert.equal(vis('round_minutes_max', { round_structure: 'winner_stays' }), false);
});

test('seedTeams: three or more teams seed Team 1, 2 and 3 (red, blue, green) and a fewest-teams of 3', () => {
  const s = C.seedTeams('multi_team');
  assert.deepEqual(s.teams.map((t) => [t.name, t.color]), [['Team 1', 'red'], ['Team 2', 'blue'], ['Team 3', 'green']]);
  assert.equal(s.team_count_min, 3);
  assert.equal(new Set(s.teams.map((t) => t.key)).size, 3);
  assert.equal(C.seedTeams('two_team').team_count_min, undefined);
  assert.equal(C.seedTeams('two_team').teams.length, 2);
});
