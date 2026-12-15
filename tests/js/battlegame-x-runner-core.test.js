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
  assert.equal(R.formatClock(c.leftMs), '19:59');
  r = R.tick(s, T0 + 43 * MIN + 1000); assert.deepEqual(kinds(r), ['time_up']);
  assert.equal(r.state.running, false);
  assert.equal(R.tick(r.state, T0 + 50 * MIN).alerts.length, 0, 'each alert fires once');
});

test('one tick after a long sleep walks through every phase end it passed', () => {
  const { s: s0 } = run(game({ round_structure: 'halves', time_limit: 40 }));
  const s = act(s0, { type: 'start' }, T0);
  const r = R.tick(s, T0 + 30 * MIN);
  assert.deepEqual(kinds(r), ['half_time', 'break_over']);
  assert.equal(r.state.phase, 2);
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

test('"3 x players" follows the headcount before the game starts', () => {
  let { cfg, s } = run(game({ lives_mode: 'team_pool', lives_formula: '3 x players' }));
  assert.equal(cfg.needsPlayers, true);
  s = act(s, { type: 'players', n: 10 }, T0);
  assert.equal(s.pools['team:1'], 30);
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
  const other = R.configFrom(game({ title: 'Other' }), '');
  assert.equal(R.restore(JSON.stringify(stored), other), null);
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
