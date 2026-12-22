const test = require('node:test');
const assert = require('node:assert/strict');
const R = require('../../orkui/template/default/script/battlegame-x-runner-core.js');

const MIN = 60000;
const T0 = 1700000000000;
const seq = (...v) => { let i = 0; return () => v[i++ % v.length]; };

function game(core, extra) {
  return Object.assign({
    core: Object.assign({ title: 'G', team_structure: 'two_team' }, core),
    teams: [{ id: 1, name: 'Reds', color: 'red' }, { id: 2, name: 'Blues', color: 'blue' }],
    roles: [], objectives: [], modes: []
  }, extra || {});
}
function run(g, mode) { const cfg = R.configFrom(g, mode || ''); return { cfg, s: R.initialState(cfg, T0) }; }
function act(s, a, now, rand) { return R.reduce(s, a, now, rand); }
function kinds(r) { return r.alerts.map((a) => a.kind); }

test('halves: an alert at 20:00, a three minute break, then the second half after 3:00', () => {
  const { s: s0 } = run(game({ round_structure: 'halves', time_limit: 40 }));
  let s = act(s0, { type: 'start' }, T0);
  let r = R.tick(s, T0 + 19 * MIN + 59000); assert.deepEqual(kinds(r), []); s = r.state;
  r = R.tick(s, T0 + 20 * MIN + 1000); assert.deepEqual(kinds(r), ['half_time']); s = r.state;
  assert.equal(R.clocks(s, T0 + 20 * MIN + 1000).isBreak, true);
  r = R.tick(s, T0 + 22 * MIN + 59000); assert.deepEqual(kinds(r), []); s = r.state;
  r = R.tick(s, T0 + 23 * MIN + 1000); assert.deepEqual(kinds(r), ['break_over']); s = r.state;
  const c = R.clocks(s, T0 + 23 * MIN + 1000);
  assert.equal(c.phaseName, 'Second half'); assert.equal(c.isBreak, false);
  assert.equal(s.running, false, 'the clock stops for lay on');
  assert.equal(c.ready, true);
  assert.equal(R.formatClock(c.leftMs), '20:00');
  s = act(s, { type: 'resume' }, T0 + 24 * MIN);
  assert.equal(R.formatClock(R.clocks(s, T0 + 24 * MIN + 1000).leftMs), '19:59');
  r = R.tick(s, T0 + 44 * MIN + 1000); assert.deepEqual(kinds(r), ['time_up']);
  assert.equal(r.state.running, false);
  assert.equal(R.tick(r.state, T0 + 50 * MIN).alerts.length, 0, 'each alert fires once');
});

test('one tick after a long sleep walks through every phase end it passed', () => {
  const { s: s0 } = run(game({ round_structure: 'halves', time_limit: 40 }));
  const s = act(s0, { type: 'start' }, T0);
  const r = R.tick(s, T0 + 30 * MIN);
  assert.deepEqual(kinds(r), ['half_time', 'break_over']);
  assert.equal(r.state.phase, 2);
  assert.equal(r.state.running, false, 'it stopped at the second half, ready to lay on');
});

test('a 60 count completes at +60 seconds and two counts run at once', () => {
  let { s } = run(game({ respawn_trigger: 'count', respawn_seconds: 60 }));
  s = act(s, { type: 'start' }, T0);
  s = act(s, { type: 'count_start' }, T0 + 1000);
  s = act(s, { type: 'count_start', seconds: 30, label: 'Ann' }, T0 + 5000);
  assert.equal(R.countsLeft(s, T0 + 5000).length, 2);
  let r = R.tick(s, T0 + 34 * 1000); assert.deepEqual(kinds(r), []);
  r = R.tick(s, T0 + 36 * 1000); assert.deepEqual(kinds(r), ['count']); assert.match(r.alerts[0].text, /Ann/); s = r.state;
  r = R.tick(s, T0 + 60 * 1000); assert.deepEqual(kinds(r), []);
  r = R.tick(s, T0 + 61 * 1000); assert.deepEqual(kinds(r), ['count']); assert.equal(r.state.counts.length, 0);
  assert.equal(act(s, { type: 'count_start', seconds: 0 }, T0), s, 'a zero count is refused');
});

test('a count can be cancelled and the same id cannot start twice', () => {
  let { s } = run(game({ respawn_seconds: 60 }));
  s = act(s, { type: 'count_start', id: 'x' }, T0);
  assert.equal(act(s, { type: 'count_start', id: 'x' }, T0), s);
  s = act(s, { type: 'count_cancel', id: 'x' }, T0 + 1);
  assert.equal(s.counts.length, 0);
});

test('a target of 3 with a margin of 2 does not end at 3-2 and ends at 4-2', () => {
  let { s } = run(game({ win_score_target: 3, win_margin: 2 }));
  s = act(s, { type: 'start' }, T0);
  for (const [t, n] of [[2, 2], [1, 3]]) for (let i = 0; i < n; i++) s = act(s, { type: 'score', team: t, delta: 1 }, T0);
  assert.deepEqual([s.scores[1], s.scores[2]], [3, 2]);
  assert.equal(R.tick(s, T0).alerts.length, 0); assert.equal(s.winner, null);
  s = act(s, { type: 'score', team: 1, delta: 1 }, T0);
  assert.equal(s.winner, '1');
  const r = R.tick(s, T0); assert.deepEqual(kinds(r), ['target']); assert.match(r.alerts[0].text, /Reds/);
  s = act(s, { type: 'score', team: 1, delta: -1 }, T0);
  assert.equal(s.winner, null, 'a correction takes the win back');
});

test('first to a target with no margin ends at the target and scores never go below zero', () => {
  let { s } = run(game({ win_score_target: 3 }));
  s = act(s, { type: 'score', team: 2, delta: -1 }, T0);
  assert.equal(s.scores[2], 0);
  for (let i = 0; i < 3; i++) s = act(s, { type: 'score', team: 2, delta: 1 }, T0);
  assert.equal(s.winner, '2');
});

test('a team life pool counts down and a wipe button takes four at once', () => {
  let { cfg, s } = run(game({ lives_mode: 'team_pool', lives_count: 12 }));
  assert.deepEqual(cfg.pools.map((p) => p.key), ['team:1', 'team:2']);
  assert.equal(s.pools['team:1'], 12);
  s = act(s, { type: 'pool', key: 'team:1', delta: -4 }, T0);
  assert.equal(s.pools['team:1'], 8); assert.equal(s.pools['team:2'], 12);
  s = act(s, { type: 'pool', key: 'team:1', delta: -99 }, T0);
  assert.equal(s.pools['team:1'], 0);
  assert.equal(act(s, { type: 'pool', key: 'team:9', delta: -1 }, T0), s, 'an unknown pool is ignored');
});

test('"3 x players" is per team: the total headcount is split across the teams', () => {
  let { cfg, s } = run(game({ lives_mode: 'team_pool', lives_formula: '3 x players' }));
  assert.equal(cfg.needsPlayers, true);
  s = act(s, { type: 'players', n: 20 }, T0);
  assert.equal(s.pools['team:1'], 30, '10 a side times 3');
  assert.equal(s.pools['team:2'], 30);
  s = act(s, { type: 'players', n: 21 }, T0);
  assert.equal(s.pools['team:1'], 33, 'rounded up per side');
  s = act(s, { type: 'players', team: 1, n: 8 }, T0);
  s = act(s, { type: 'players', team: 2, n: 12 }, T0);
  assert.deepEqual([s.pools['team:1'], s.pools['team:2']], [24, 36], 'uneven sides are set one by one');
  assert.equal(R.parseLivesFormula('2 * Players'), 2); assert.equal(R.parseLivesFormula('lots'), null);
});

test('role lives make a pool per role', () => {
  const { cfg, s } = run(game({}, { roles: [{ id: 7, name: 'Captain', lives_count: 5 }, { id: 8, name: 'Archer' }] }));
  assert.deepEqual(cfg.pools, [{ key: 'role:7', label: 'Captain lives', per: null, initial: 5 }]);
  assert.equal(s.pools['role:7'], 5);
});

test('refresh every 15 minutes alerts at 15:00 and 30:00 of play, and not during a pause', () => {
  let { s } = run(game({ refresh_trigger: 'interval_minutes', refresh_value: 15, time_limit: 60 }));
  s = act(s, { type: 'start' }, T0);
  let r = R.tick(s, T0 + 14 * MIN); assert.deepEqual(kinds(r), []); s = r.state;
  s = act(s, { type: 'pause' }, T0 + 14 * MIN);
  r = R.tick(s, T0 + 40 * MIN); assert.deepEqual(kinds(r), [], 'a paused clock does not run'); s = r.state;
  s = act(s, { type: 'resume' }, T0 + 40 * MIN);
  r = R.tick(s, T0 + 41 * MIN); assert.deepEqual(kinds(r), ['refresh']); assert.match(r.alerts[0].text, /15 minutes/); s = r.state;
  r = R.tick(s, T0 + 56 * MIN + 1000); assert.deepEqual(kinds(r), ['refresh']); assert.match(r.alerts[0].text, /30 minutes/);
});

test('refresh every N points and at half time', () => {
  let { s } = run(game({ refresh_trigger: 'every_n_points', refresh_value: 5 }));
  s = act(s, { type: 'start' }, T0);
  for (let i = 0; i < 5; i++) s = act(s, { type: 'score', team: 1, delta: 1 }, T0);
  assert.deepEqual(kinds(R.tick(s, T0)), ['refresh']);
  const h = run(game({ refresh_trigger: 'half_time', round_structure: 'halves', time_limit: 20 }));
  let hs = act(h.s, { type: 'start' }, T0);
  assert.deepEqual(kinds(R.tick(hs, T0 + 11 * MIN)).sort(), ['half_time', 'refresh']);
});

test('secret holds fall inside [9, 11] minutes of play, every time', () => {
  const { cfg, s: s0 } = run(game({ secret_timing: 'Reeve calls a hold every 9 to 11 min' }));
  assert.deepEqual(cfg.secret, { min: 9, max: 11 });
  const rolls = [0, 0.5, 0.999, 0.25, 1, 0.75];
  const rand = seq(...rolls);
  let s = act(s0, { type: 'start' }, T0, rand);
  const at = [];
  for (let t = 0; t <= 80 * 60; t += 1) {
    const r = R.tick(s, T0 + t * 1000, rand); s = r.state;
    r.alerts.filter((a) => a.kind === 'secret').forEach(() => at.push(t));
  }
  assert.ok(at.length >= 7, 'holds: ' + at.length);
  assert.ok(at[0] >= 9 * 60 && at[0] <= 11 * 60 + 1, 'first hold at ' + at[0]);
  for (let i = 1; i < at.length; i++) {
    const gap = at[i] - at[i - 1];
    assert.ok(gap >= 9 * 60 - 1 && gap <= 11 * 60 + 1, 'gap ' + gap);
  }
});

test('timing text that is not "every A to B min" is shown as a note and draws nothing', () => {
  const { cfg } = run(game({ secret_timing: 'whenever the reeve feels like it' }));
  assert.equal(cfg.secret, null);
  assert.equal(cfg.secretNote, 'whenever the reeve feels like it');
  assert.equal(R.parseSecretTiming('every 12 to 9 min'), null);
  assert.deepEqual(R.parseSecretTiming('every 10-12 minutes'), [10, 12]);
});

test('a serialized mid-game state continues the clocks from its stored timestamps', () => {
  const g = game({ round_structure: 'halves', time_limit: 40, respawn_seconds: 60, refresh_trigger: 'interval_minutes', refresh_value: 15 });
  const { cfg, s: s0 } = run(g);
  let s = act(s0, { type: 'start' }, T0);
  s = act(s, { type: 'score', team: 2, delta: 1 }, T0 + 1000);
  s = act(s, { type: 'count_start' }, T0 + 9 * MIN);
  s = R.tick(s, T0 + 9 * MIN + 30000).state;
  const stored = R.serialize(s);
  assert.ok(!stored.includes('"config"'), 'the config is not stored');
  const back = R.restore(stored, cfg);
  assert.deepEqual([back.scores[2], back.running, back.counts.length], [1, true, 1]);
  const r = R.tick(back, T0 + 21 * MIN);
  assert.deepEqual(kinds(r).sort(), ['count', 'half_time', 'refresh']);
  assert.equal(R.clocks(r.state, T0 + 21 * MIN).phaseName, 'Half time');
});

test('restore ignores another version, another game, junk and non-numbers', () => {
  const { cfg, s } = run(game({}));
  const stored = JSON.parse(R.serialize(s));
  assert.equal(R.restore('{nope', cfg), null);
  assert.equal(R.restore(JSON.stringify(Object.assign({}, stored, { v: 99 })), cfg), null);
  const other = R.configFrom(game({}), 'ditch');
  assert.equal(R.restore(JSON.stringify(stored), other), null, 'another mode is another run');
  assert.ok(R.restore(JSON.stringify(stored), R.configFrom(game({ title: 'Renamed' }), '')), 'a rename does not lose the run');
  const odd = R.restore(JSON.stringify(Object.assign({}, stored, { scores: { 1: '<b>', 2: 4.5, 9: 3 }, fired: { 'x y': true, 'refresh:1': true } })), cfg);
  assert.deepEqual(odd.scores, { 1: 0, 2: 0 });
  assert.deepEqual(odd.fired, { 'refresh:1': true });
});

test('the chosen mode sets the count and a role can carry its own', () => {
  const g = game({ respawn_trigger: 'count', respawn_seconds: 30 }, { modes: [{ mode: 'ditch', respawn_seconds: 15 }, { mode: 'full_class', respawn_seconds: 60 }], roles: [{ id: 1, name: 'Healer', respawn_seconds: 120 }] });
  assert.equal(R.configFrom(g, '').respawn.seconds, 30);
  assert.equal(R.configFrom(g, 'ditch').respawn.seconds, 15);
  assert.equal(R.configFrom(g, 'full_class').respawn.mode, 'full_class');
  assert.deepEqual(R.configFrom(g, '').respawn.byRole, [{ name: 'Healer', seconds: 120 }]);
});

test('score buttons come from objectives and roles that carry points, de-duplicated', () => {
  const g = game({}, { objectives: [{ type: 'capture_flag', label: 'Flag', points: 3 }, { type: 'x', label: 'Flag', points: 3 }, { type: 'y', label: 'Free', points: null }], roles: [{ id: 1, name: 'Captain', point_value: 5 }, { id: 2, name: 'Scout', point_value: -2 }] });
  assert.deepEqual(R.configFrom(g, '').extraButtons, [{ label: 'Flag', delta: 3 }, { label: 'Captain', delta: 5 }, { label: 'Scout', delta: -2 }]);
});

test('a game with no teams gets one score column and one with no clock is open-ended', () => {
  const cfg = R.configFrom({ core: { title: 'T', team_structure: 'free_for_all' }, teams: [] }, '');
  assert.deepEqual(cfg.teams, [{ id: 0, name: 'Players', color: '' }]);
  const s = act(R.initialState(cfg, T0), { type: 'start' }, T0);
  assert.equal(R.clocks(R.tick(s, T0 + 999 * MIN).state, T0 + 999 * MIN).leftMs, null);
});

test('rounds: round_next moves on, and finish stops everything and drops the counts', () => {
  let { s } = run(game({ round_structure: 'timed_rounds', rounds_count: 3, round_minutes_min: 5, respawn_seconds: 30 }));
  s = act(s, { type: 'start' }, T0);
  assert.equal(s.config.phases.length, 3);
  s = act(s, { type: 'round_next' }, T0 + MIN);
  assert.equal(R.clocks(s, T0 + MIN).phaseName, 'Round 2');
  s = act(s, { type: 'count_start' }, T0 + MIN);
  s = act(s, { type: 'finish' }, T0 + 2 * MIN);
  assert.deepEqual([s.finished, s.running, s.counts.length], [true, false, 0]);
  assert.equal(act(s, { type: 'score', team: 1, delta: 1 }, T0 + 3 * MIN), s, 'a finished run takes no more scores');
  assert.equal(act(s, { type: 'start' }, T0), s);
});

test('start twice, pause when paused and unknown actions change nothing', () => {
  let { s } = run(game({ time_limit: 10 }));
  s = act(s, { type: 'start' }, T0);
  assert.equal(act(s, { type: 'start' }, T0 + 1), s);
  assert.equal(act(s, { type: 'resume' }, T0 + 1), s);
  assert.equal(act(s, { type: 'nope' }, T0 + 1), s);
  assert.equal(act(s, null, T0 + 1), s);
  const p = act(s, { type: 'pause' }, T0 + MIN);
  assert.equal(act(p, { type: 'pause' }, T0 + 2 * MIN), p);
  assert.equal(R.clocks(p, T0 + 9 * MIN).leftMs, 9 * MIN);
});

test('a run that timed out cannot be resumed', () => {
  let { s } = run(game({ time_limit: 1 }));
  s = act(s, { type: 'start' }, T0);
  s = R.tick(s, T0 + 2 * MIN).state;
  assert.equal(s.running, false);
  assert.equal(act(s, { type: 'resume' }, T0 + 3 * MIN), s);
});

test('formatClock rounds up so a clock never shows 0:00 early', () => {
  assert.equal(R.formatClock(59001), '1:00'); assert.equal(R.formatClock(0), '0:00'); assert.equal(R.formatClock(600000), '10:00');
});

// ---- final pass: review I3 (undo reverses counters only) and I4 (restore checks types) ----

test('undo reverses the counters and keeps the clocks and every alert that already fired (review I3)', () => {
  const g = game({ round_structure: 'halves', time_limit: 40, refresh_trigger: 'interval_minutes', refresh_value: 5 });
  const { s: s0 } = run(g);
  let s = act(s0, { type: 'start' }, T0);
  s = R.tick(s, T0 + 4 * MIN).state;
  s = act(s, { type: 'score', team: 1, delta: 1 }, T0 + 4 * MIN);
  const before = R.countersOf(s);
  s = act(s, { type: 'score', team: 2, delta: 3 }, T0 + 4 * MIN + 1000);
  let r = R.tick(s, T0 + 6 * MIN); s = r.state;
  assert.deepEqual(kinds(r), ['refresh']);
  const undone = R.undoTo(s, before);
  assert.deepEqual([undone.scores[1], undone.scores[2]], [1, 0], 'the score is back');
  r = R.tick(undone, T0 + 6 * MIN + 1000);
  assert.deepEqual(kinds(r), [], 'the alert that fired does not fire again');
  assert.equal(undone.running, true);
  assert.equal(undone.refreshN, s.refreshN);
});

test('undoing a score does not bring a paused clock back to running (review I3)', () => {
  const { s: s0 } = run(game({ time_limit: 30 }));
  let s = act(s0, { type: 'start' }, T0);
  s = act(s, { type: 'pause' }, T0 + MIN);
  const before = R.countersOf(s);
  s = act(s, { type: 'score', team: 1, delta: 2 }, T0 + MIN + 1000);
  const undone = R.undoTo(s, before);
  assert.equal(undone.running, false);
  assert.equal(undone.scores[1], 0);
  assert.equal(R.clocks(undone, T0 + 6 * MIN).playedMs, MIN, 'the five paused minutes are not played');
});

test('only counter changes are history: a pause or a phase change leaves the counters key alone (review I3)', () => {
  const { s: s0 } = run(game({ round_structure: 'halves', time_limit: 40 }));
  let s = act(s0, { type: 'start' }, T0);
  const k = R.countersOf(s);
  assert.equal(R.countersOf(act(s, { type: 'pause' }, T0 + 1000)), k);
  assert.equal(R.countersOf(act(s, { type: 'round_next' }, T0 + 1000)), k);
  assert.notEqual(R.countersOf(act(s, { type: 'score', team: 1, delta: 1 }, T0 + 1000)), k);
});

test('undoing a count that already finished does not bring it back, nor into a finished game (review I3)', () => {
  const { s: s0 } = run(game({ respawn_trigger: 'count', respawn_seconds: 30 }));
  let s = act(s0, { type: 'start' }, T0);
  const empty = R.countersOf(s);
  s = act(s, { type: 'count_start' }, T0 + 1000);
  const withCount = R.countersOf(s);
  s = R.tick(s, T0 + 40000).state;
  assert.equal(s.counts.length, 0);
  assert.equal(R.undoTo(s, withCount).counts.length, 0, 'a count that has fired is not revived');
  s = act(s, { type: 'finish' }, T0 + 50000);
  assert.equal(R.undoTo(s, empty).finished, true);
});

test('restore checks the type of every field and falls back per field (review I4)', () => {
  const { cfg, s } = run(game({ round_structure: 'halves', time_limit: 40 }));
  const stored = JSON.parse(R.serialize(act(s, { type: 'start' }, T0)));
  const bad = Object.assign({}, stored, { phase: 0.5, phaseMs: -4, totalMs: 'x', lastAt: 'now', started: 'yes', running: 1, finished: {}, players: 2.5, winner: 99,
    secretNext: 'a', refreshN: 1.5, pointsFired: -1, secretN: null, nextCount: 'z', createdAt: 'q',
    counts: [{ id: { a: 1 }, at: 5, sec: 30, label: { x: 1 } }, { id: 7, at: 5, sec: 30, label: 'ok' }] });
  const r = R.restore(JSON.stringify(bad), cfg);
  assert.ok(r, 'a record with bad fields is still read');
  assert.equal(r.phase, 0); assert.equal(r.phaseMs, 0); assert.equal(r.totalMs, 0); assert.equal(r.lastAt, null);
  assert.equal(r.started, false); assert.equal(r.running, false); assert.equal(r.finished, false);
  assert.equal(r.players, 0); assert.equal(r.winner, null); assert.equal(r.refreshN, 0); assert.equal(r.pointsFired, 0); assert.equal(r.nextCount, 1);
  r.counts.forEach((c) => { assert.equal(typeof c.id, 'string'); assert.equal(typeof c.label, 'string'); });
  assert.doesNotThrow(() => R.clocks(r, T0 + 1000));
  assert.doesNotThrow(() => R.tick(r, T0 + 1000));
  const win = R.restore(JSON.stringify(Object.assign({}, stored, { winner: 2 })), cfg);
  assert.equal(win.winner, 2, 'a real team id is kept');
});

// ---- P4 package: team rules, waves, rounds, hold, history ----

const siege = () => game({ lives_mode: 'single', respawn_trigger: 'none', respawn_seconds: 30 }, {
  teams: [
    { id: 1, name: 'Defenders', color: 'blue', lives_mode: 'team_pool', lives_count: 1, lives_formula: null, respawn_trigger: 'none', respawn_seconds: null },
    { id: 2, name: 'Attackers', color: 'red', lives_mode: null, lives_count: null, lives_formula: null, respawn_trigger: 'count', respawn_seconds: 30 }
  ]
});

test('a siege: defenders have a one life pool and no count, attackers a 30 count of their own', () => {
  const { cfg, s } = run(siege());
  assert.deepEqual(cfg.pools.map((p) => [p.key, p.initial]), [['team:1', 1]]);
  assert.equal(s.pools['team:1'], 1);
  assert.deepEqual(cfg.respawn.byTeam, [{ id: 2, name: 'Attackers', seconds: 30 }]);
  const g = siege(); g.core.respawn_seconds = null;
  assert.equal(R.configFrom(g, '').respawn.seconds, null);
});

test('a team that states its own pool and formula overrides the game', () => {
  const g = game({ lives_mode: 'team_pool', lives_count: 12 }, { teams: [{ id: 1, name: 'A', lives_mode: null, lives_count: 5 }, { id: 2, name: 'B', lives_formula: '2 x players' }] });
  const { cfg, s } = run(g);
  assert.equal(s.pools['team:1'], 5);
  assert.equal(cfg.pools[1].per, 2);
  assert.equal(cfg.needsPlayers, true);
});

test('role lives counted per team make a pool for each team', () => {
  const { cfg, s } = run(game({}, { roles: [{ id: 7, name: 'Captain', lives_count: 5, count_mode: 'per_team' }, { id: 8, name: 'King', lives_count: 1, count_mode: 'total' }] }));
  assert.deepEqual(cfg.pools.map((p) => p.label), ['Reds Captain lives', 'Blues Captain lives', 'King lives']);
  assert.deepEqual([s.pools['role:7:1'], s.pools['role:7:2'], s.pools['role:8']], [5, 5, 1]);
});

test('timed waves: a wave alert each period of game time, none during a hold', () => {
  const { cfg, s: s0 } = run(game({ respawn_trigger: 'timed_wave', respawn_seconds: 60, time_limit: 30 }));
  assert.equal(cfg.respawn.kind, 'wave');
  assert.equal(cfg.respawn.seconds, null);
  assert.deepEqual(cfg.respawn.waves, [{ key: 'all', label: '', seconds: 60 }]);
  let s = act(s0, { type: 'start' }, T0);
  assert.equal(R.waveLeft(s, T0 + 18000)[0].leftMs, 42000, 'Wave in 0:42');
  let r = R.tick(s, T0 + 59000); assert.deepEqual(kinds(r), []); s = r.state;
  r = R.tick(s, T0 + 61000); assert.deepEqual(kinds(r), ['wave']); s = r.state;
  s = act(s, { type: 'pause' }, T0 + 62000);
  r = R.tick(s, T0 + 10 * MIN); assert.deepEqual(kinds(r), [], 'the held clock makes no waves'); s = r.state;
  s = act(s, { type: 'resume' }, T0 + 10 * MIN);
  r = R.tick(s, T0 + 10 * MIN + 59000); assert.deepEqual(kinds(r), ['wave']);
  assert.equal(R.restore(R.serialize(r.state), cfg).waves.all, 2);
});

test('a team can run its own wave and a count with a larger maximum gets both numbers', () => {
  const g = game({ respawn_trigger: 'count_by_hit_severity', respawn_seconds: 30, respawn_seconds_max: 60 }, { teams: [{ id: 1, name: 'A', respawn_trigger: 'timed_wave', respawn_seconds: 45 }, { id: 2, name: 'B' }] });
  const cfg = R.configFrom(g, '');
  assert.equal(cfg.respawn.kind, 'count');
  assert.deepEqual([cfg.respawn.seconds, cfg.respawn.max], [30, 60]);
  assert.deepEqual(cfg.respawn.waves, [{ key: 'team:1', label: 'A', seconds: 45 }]);
  assert.equal(R.configFrom(game({ respawn_seconds: 30, respawn_seconds_max: 30 }), '').respawn.max, null);
});

test('the win target falls back to the first win objective number', () => {
  const g = game({}, { objectives: [{ label: 'Flag', points: null, win_target: 3 }, { label: 'x', win_target: 9 }] });
  const { cfg, s: s0 } = run(g);
  assert.equal(cfg.target, 3);
  let s = s0;
  for (let i = 0; i < 3; i++) s = act(s, { type: 'score', team: 2, delta: 1 }, T0);
  assert.equal(s.winner, '2');
  assert.equal(R.configFrom(game({ win_score_target: 5 }, { objectives: [{ win_target: 3 }] }), '').target, 5, 'the game own target wins');
});

test('refresh after each point names the scoring team, and counts each team on its own', () => {
  let { cfg, s } = run(game({ refresh_trigger: 'per_point_scored', refresh_scope: 'scoring_team' }));
  assert.deepEqual(cfg.refresh, { kind: 'points', points: 1, scope: 'scoring_team', each: true });
  s = act(s, { type: 'start' }, T0);
  s = act(s, { type: 'score', team: 2, delta: 1 }, T0 + 1000);
  let r = R.tick(s, T0 + 1000); assert.deepEqual(kinds(r), ['refresh']); assert.match(r.alerts[0].text, /Refresh Blues/); s = r.state;
  s = act(s, { type: 'score', team: 1, delta: 1 }, T0 + 2000);
  r = R.tick(s, T0 + 2000); assert.match(r.alerts[0].text, /Refresh Reds/);
  const t = run(game({ refresh_trigger: 'every_n_points', refresh_value: 3, refresh_scope: 'per_team_threshold' }));
  let ts = act(t.s, { type: 'start' }, T0);
  for (const [tm, n] of [[1, 2], [2, 2]]) for (let i = 0; i < n; i++) ts = act(ts, { type: 'score', team: tm, delta: 1 }, T0);
  assert.deepEqual(kinds(R.tick(ts, T0)), [], '4 points in all but neither team is at 3');
  ts = act(ts, { type: 'score', team: 2, delta: 1 }, T0);
  const tr = R.tick(ts, T0); assert.deepEqual(kinds(tr), ['refresh']); assert.match(tr.alerts[0].text, /Refresh Blues \(3 points\)/);
  const l = run(game({ refresh_trigger: 'every_n_points', refresh_value: 2, refresh_scope: 'losing_team' }));
  let ls = act(l.s, { type: 'start' }, T0);
  ls = act(ls, { type: 'score', team: 1, delta: 2 }, T0);
  assert.match(R.tick(ls, T0).alerts[0].text, /losing side/);
});

test('rotating sides: two timed rounds, each named, with a swap sides alert at the end of round one', () => {
  const g = game({ round_structure: 'role_rotation', role_rotation: 'per_round', rounds_count: 2, round_minutes_min: 10 });
  const { cfg, s: s0 } = run(g);
  assert.deepEqual(cfg.phases.map((p) => p.name), ['Round 1 (sides as set)', 'Round 2 (swap sides)']);
  assert.deepEqual(cfg.phases.map((p) => p.sec), [600, 600]);
  let s = act(s0, { type: 'start' }, T0);
  const r = R.tick(s, T0 + 10 * MIN + 1000);
  assert.deepEqual(kinds(r), ['round_over', 'swap_sides']);
  assert.match(r.alerts[0].text, /Round 2 \(swap sides\) ready/);
  const none = R.configFrom(game({ round_structure: 'role_rotation', role_rotation: 'none', rounds_count: 2, round_minutes_min: 10 }), '');
  assert.equal(none.swapSides, false);
});

test('rounds from a time limit, untimed rounds from a count, and an open "Round N" counter', () => {
  const a = R.configFrom(game({ round_structure: 'timed_rounds', round_minutes_min: 5, time_limit: 30 }), '');
  assert.equal(a.phases.length, 6); assert.equal(a.phases[0].sec, 300);
  const b = R.configFrom(game({ round_structure: 'best_of_n', rounds_count: 3 }), '');
  assert.deepEqual(b.phases.map((p) => [p.name, p.sec]), [['Round 1', null], ['Round 2', null], ['Round 3', null]]);
  assert.equal(b.showRoundsWon, true);
  const c = R.configFrom(game({ round_structure: 'rounds_until_elimination', time_limit: 40 }), '');
  assert.deepEqual(c.phases, [{ name: 'Round', sec: null, open: true }]);
  let s = act(R.initialState(c, T0), { type: 'start' }, T0);
  assert.equal(R.clocks(s, T0).phaseName, 'Round 1');
  s = act(s, { type: 'round_next' }, T0 + MIN);
  assert.equal(R.clocks(s, T0 + MIN).phaseName, 'Round 2');
  assert.equal(s.running, true);
  s = act(s, { type: 'rounds_won', team: 1, delta: 1 }, T0 + MIN);
  assert.equal(s.roundsWon[1], 1);
  assert.equal(R.undoLabel(s), 'Reds rounds won +1');
});

test('timed open rounds stop at the end of each round', () => {
  const cfg = R.configFrom(game({ round_structure: 'repeat_as_necessary', round_minutes_min: 5 }), '');
  let s = act(R.initialState(cfg, T0), { type: 'start' }, T0);
  const r = R.tick(s, T0 + 5 * MIN + 1000);
  assert.deepEqual(kinds(r), ['round_over']);
  assert.equal(r.state.running, false); assert.equal(r.state.round, 2);
  assert.match(r.alerts[0].text, /Round 2 ready/);
  assert.equal(R.clocks(r.state, T0 + 6 * MIN).ready, true);
  assert.equal(act(r.state, { type: 'resume' }, T0 + 6 * MIN).running, true);
});

test('round robin rounds are named for the pairings', () => {
  const g = game({ round_structure: 'round_robin', round_minutes_min: 8 }, { teams: [{ id: 1, name: 'A' }, { id: 2, name: 'B' }, { id: 3, name: 'C' }] });
  assert.deepEqual(R.configFrom(g, '').phases.map((p) => p.name), ['A v B', 'A v C', 'B v C']);
});

test('winner stays rounds are named for the match: A v B, then the winner meets each team (game-wright-23)', () => {
  const teams = { teams: [{ id: 1, name: 'A' }, { id: 2, name: 'B' }, { id: 3, name: 'C' }, { id: 4, name: 'D' }] };
  const fixed = R.configFrom(game({ round_structure: 'winner_stays', rounds_count: 4, round_minutes_min: 5 }, teams), '');
  assert.deepEqual(fixed.phases.map((p) => p.name), ['A v B', 'Winner v C', 'Winner v D', 'Round 4']);
  const open = R.configFrom(game({ round_structure: 'winner_stays' }, teams), '');
  assert.equal(open.phases.length, 1);
  assert.equal(open.phases[0].open, true);
  let s = act(R.initialState(open, T0), { type: 'start' }, T0);
  assert.equal(R.clocks(s, T0).phaseName, 'A v B');
  s = act(s, { type: 'round_next' }, T0 + MIN);
  assert.equal(R.clocks(s, T0 + MIN).phaseName, 'Winner v C');
  s = act(act(s, { type: 'round_next' }, T0 + 2 * MIN), { type: 'round_next' }, T0 + 3 * MIN);
  assert.equal(R.clocks(s, T0 + 3 * MIN).phaseName, 'Round 4', 'every team met: plain round numbers');
  const two = R.configFrom(game({ round_structure: 'winner_stays' }, { teams: [{ id: 1, name: 'A' }, { id: 2, name: 'B' }] }), '');
  assert.equal(R.clocks(R.initialState(two, T0), T0).phaseName, 'Round 1', 'two teams: nothing to name');
});

test('round robin with a stated count cycles the pairings (game-wright-23)', () => {
  const g = game({ round_structure: 'round_robin', rounds_count: 4, round_minutes_min: 8 }, { teams: [{ id: 1, name: 'A' }, { id: 2, name: 'B' }, { id: 3, name: 'C' }] });
  assert.deepEqual(R.configFrom(g, '').phases.map((p) => p.name), ['A v B', 'A v C', 'B v C', 'A v B']);
});

test('a round that ends stops and waits for lay on; auto-continue keeps the old behaviour', () => {
  const g = game({ round_structure: 'timed_rounds', rounds_count: 3, round_minutes_min: 5 });
  let { s } = run(g);
  s = act(s, { type: 'start' }, T0);
  let r = R.tick(s, T0 + 6 * MIN);
  assert.deepEqual(kinds(r), ['round_over']);
  assert.deepEqual([r.state.phase, r.state.phaseMs, r.state.running, r.state.lastAt], [1, 0, false, null]);
  assert.equal(R.clocks(r.state, T0 + 6 * MIN).ready, true);
  assert.equal(R.formatClock(R.clocks(r.state, T0 + 9 * MIN).leftMs), '5:00', 'the stopped clock does not run');
  const go = act(r.state, { type: 'resume' }, T0 + 8 * MIN);
  assert.equal(R.formatClock(R.clocks(go, T0 + 9 * MIN).leftMs), '4:00');
  assert.equal(R.tick(go, T0 + 8 * MIN + 5 * MIN + 1000).state.phase, 2);
  const auto = act(act(R.initialState(R.configFrom(g, ''), T0), { type: 'auto', on: true }, T0), { type: 'start' }, T0);
  r = R.tick(auto, T0 + 6 * MIN);
  assert.deepEqual([r.state.phase, r.state.running], [1, true]);
});

test('the break can be set before the start, extended during it and cut short', () => {
  const g = game({ round_structure: 'halves', time_limit: 40 });
  let { s } = run(g);
  s = act(s, { type: 'break_len', sec: 5 * 60 }, T0);
  assert.equal(s.breakSec, 300);
  assert.equal(act(s, { type: 'break_len', sec: 99999 }, T0).breakSec, 900, 'clamped to 15 minutes');
  s = act(s, { type: 'start' }, T0);
  assert.equal(act(s, { type: 'break_extend', sec: 60 }, T0), s, 'only during a break');
  let r = R.tick(s, T0 + 21 * MIN); s = r.state;
  assert.match(r.alerts[0].text, /Break is 5 minutes/);
  s = act(s, { type: 'break_extend', sec: 60 }, T0 + 21 * MIN);
  assert.equal(R.formatClock(R.clocks(s, T0 + 21 * MIN).leftMs), '5:00', '4 minutes left plus 1');
  assert.equal(act(s, { type: 'break_len', sec: 60 }, T0 + 21 * MIN), s, 'not once the game has started');
  s = act(s, { type: 'round_next' }, T0 + 21 * MIN);
  assert.equal(R.clocks(s, T0 + 21 * MIN).phaseName, 'Second half');
  assert.equal(s.running, true);
});

test('a hold freezes the counts: nothing finishes and nothing is lost, and they carry on when play resumes', () => {
  let { s } = run(game({ respawn_trigger: 'count', respawn_seconds: 60 }));
  s = act(s, { type: 'start' }, T0);
  s = act(s, { type: 'count_start' }, T0 + 10000);
  s = act(s, { type: 'pause' }, T0 + 30000);
  assert.equal(R.countsLeft(s, T0 + 30000)[0].leftMs, 40000);
  assert.equal(R.countsLeft(s, T0 + 10 * MIN)[0].leftMs, 40000, 'frozen');
  let r = R.tick(s, T0 + 10 * MIN); assert.deepEqual(kinds(r), []); s = r.state;
  s = act(s, { type: 'count_start', seconds: 30 }, T0 + 11 * MIN);
  assert.equal(R.countsLeft(s, T0 + 12 * MIN)[1].leftMs, 30000, 'a count started during a hold waits too');
  s = act(s, { type: 'resume' }, T0 + 20 * MIN);
  assert.equal(R.countsLeft(s, T0 + 20 * MIN + 10000)[0].leftMs, 30000);
  r = R.tick(s, T0 + 20 * MIN + 41000); assert.deepEqual(kinds(r), ['count', 'count']);
});

test('frozen counts survive a save and a restore', () => {
  const { cfg, s: s0 } = run(game({ respawn_seconds: 60 }));
  let s = act(s0, { type: 'start' }, T0);
  s = act(s, { type: 'count_start' }, T0);
  s = act(s, { type: 'pause' }, T0 + 20000);
  const back = R.restore(R.serialize(s), cfg);
  assert.equal(R.countsLeft(back, T0 + MIN)[0].leftMs, 40000);
});

test('undo says what it reverses, keeps ten steps and survives a reload', () => {
  const { cfg, s: s0 } = run(game({ respawn_seconds: 30, lives_mode: 'team_pool', lives_count: 6 }));
  let s = act(s0, { type: 'start' }, T0);
  assert.equal(R.undoLabel(s), '');
  s = act(s, { type: 'score', team: 1, delta: 1 }, T0);
  assert.equal(R.undoLabel(s), '+1 Reds');
  s = act(s, { type: 'pool', key: 'team:2', delta: -1 }, T0);
  assert.equal(R.undoLabel(s), 'Blues lives -1');
  s = act(s, { type: 'count_start' }, T0);
  assert.equal(R.undoLabel(s), 'Started a 30 count');
  s = act(s, { type: 'pause' }, T0 + 1000);
  assert.equal(R.undoLabel(s), 'Started a 30 count', 'a hold is not a step');
  const back = R.restore(R.serialize(s), cfg);
  assert.equal(R.undoLabel(back), 'Started a 30 count');
  let u = R.undoLast(back, T0 + 2000);
  assert.equal(u.counts.length, 0);
  u = R.undoLast(u, T0 + 2000); assert.equal(u.pools['team:2'], 6);
  u = R.undoLast(u, T0 + 2000); assert.equal(u.scores[1], 0);
  assert.equal(R.undoLast(u, T0 + 2000), u, 'nothing left');
  let m = s0;
  for (let i = 0; i < 14; i++) m = act(m, { type: 'score', team: 1, delta: 1 }, T0);
  assert.equal(m.history.length, 10);
  const junk = JSON.parse(R.serialize(s)); junk.history = [{ c: 'not json', label: 'x' }, { c: '{}', label: 4 }, { c: '{"scores":{}}', label: 'ok' }, 7];
  assert.deepEqual(R.restore(JSON.stringify(junk), cfg).history, [{ c: '{"scores":{}}', label: 'ok' }]);
});

test('the storage key carries the mode: a stored run names its mode and a rename does not lose it', () => {
  const { cfg, s } = run(game({ time_limit: 20 }), 'ditch');
  const raw = R.serialize(act(s, { type: 'start' }, T0));
  assert.deepEqual(R.peek(raw), { mode: 'ditch', started: true, finished: false });
  assert.equal(R.peek('junk'), null);
  assert.ok(R.restore(raw, cfg));
  assert.equal(R.restore(raw, R.configFrom(game({ time_limit: 20 }), 'full_class')), null);
});

test('a late alert says how late', () => {
  assert.equal(R.lateNote({ due: T0 }, T0 + 9000), '');
  assert.equal(R.lateNote({ due: T0 }, T0 + 30000), ' (30 s late)');
  assert.equal(R.lateNote({ due: T0 }, T0 + 3 * MIN), ' (3 min late)');
  assert.equal(R.lateNote({ due: null }, T0 + 3 * MIN), '');
  const { s: s0 } = run(game({ refresh_trigger: 'interval_minutes', refresh_value: 5 }));
  const s = act(s0, { type: 'start' }, T0);
  const r = R.tick(s, T0 + 12 * MIN);
  assert.deepEqual(r.alerts.map((a) => Math.round((T0 + 12 * MIN - a.due) / MIN)), [7, 2], 'each alert carries when it was due');
});

test('only one tab sounds the alerts: the visible or last acting one, replaced when it goes quiet', () => {
  assert.deepEqual(R.electOwner(null, 'a', T0, false), { own: true, claim: true });
  assert.deepEqual(R.electOwner({ id: 'a', t: T0, vis: true }, 'a', T0 + 500, true), { own: true, claim: false });
  assert.deepEqual(R.electOwner({ id: 'a', t: T0, vis: true }, 'a', T0 + 1500, true), { own: true, claim: true }, 'heartbeat');
  assert.deepEqual(R.electOwner({ id: 'a', t: T0, vis: true }, 'b', T0 + 500, true), { own: false, claim: false });
  assert.deepEqual(R.electOwner({ id: 'a', t: T0, vis: false }, 'b', T0 + 500, true), { own: true, claim: true }, 'a visible tab takes over from a hidden one');
  assert.deepEqual(R.electOwner({ id: 'a', t: T0, vis: true }, 'b', T0 + 5000, false), { own: true, claim: true }, 'a silent owner is replaced');
});

test('the last result is kept as a small record and checked on the way back', () => {
  const { s: s0 } = run(game({}), 'ditch');
  let s = act(s0, { type: 'start' }, T0);
  s = act(s, { type: 'score', team: 2, delta: 3 }, T0);
  s = act(s, { type: 'finish' }, T0 + 15 * MIN);
  const res = R.resultOf(s, T0 + 15 * MIN);
  assert.deepEqual([res.mode, res.playedMs, res.teams], ['ditch', 15 * MIN, [{ name: 'Reds', score: 0 }, { name: 'Blues', score: 3 }]]);
  assert.deepEqual(R.cleanResult(JSON.parse(JSON.stringify(res))), res);
  assert.equal(R.cleanResult({ at: 'x' }), null);
});

test('objective stages: the reeve moves the game from stage to stage', () => {
  const cfg = R.configFrom(game({}, { objectives: [{ label: 'Take the gate', stage: 1 }, { label: 'Take the keep', stage: 2 }, { label: 'Bell', stage: 3 }] }), '');
  assert.equal(cfg.stages, 3);
  assert.deepEqual(cfg.stageLabels[2], ['Take the keep']);
  let s = act(R.initialState(cfg, T0), { type: 'start' }, T0);
  s = act(s, { type: 'stage', delta: 1 }, T0);
  assert.equal(s.stage, 2);
  assert.equal(act(act(s, { type: 'stage', delta: 1 }, T0), { type: 'stage', delta: 1 }, T0).stage, 3, 'clamped at the last stage');
  assert.equal(R.restore(R.serialize(s), cfg).stage, 2);
  assert.equal(R.configFrom(game({}, { objectives: [{ label: 'a', stage: 1 }] }), '').stages, 0, 'one stage is no stages');
});

test('only a win objective number can become the win target', () => {
  const g = game({}, { objectives: [{ label: 'Bonus', role: 'secondary', win_target: 1 }, { label: 'Flag', role: 'win', win_target: 3 }] });
  assert.equal(R.configFrom(g, '').target, 3);
  assert.equal(R.configFrom(game({}, { objectives: [{ label: 'Bonus', role: 'bonus', win_target: 1 }] }), '').target, null);
});

test('round_next on a run already past a round end steps once, not twice', () => {
  let { s } = run(game({ round_structure: 'timed_rounds', rounds_count: 3, round_minutes_min: 5 }));
  s = act(s, { type: 'start' }, T0);
  s = act(s, { type: 'round_next' }, T0 + 6 * MIN);
  assert.equal(R.clocks(s, T0 + 6 * MIN).phaseName, 'Round 2');
});
