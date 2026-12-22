/*
 * CA-04 game runner, the pure part (UMD): turns a battle game into a run config and keeps the state of one run with a reducer.
 * No DOM, no storage, no network, no clock of its own: every function takes `now` (ms since the epoch) and, where it needs chance,
 * `rand` (a function returning 0 <= n < 1). The UI (battlegame-x-runner.js) draws the state and stores serialize(state).
 *
 * Timekeeping rule: nothing counts ticks. A clock is "milliseconds played so far" kept as phaseMs + the time since lastAt, so a
 * page that was asleep for ten minutes, or a run restored from storage, comes out right on the next tick.
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.BglRunnerCore = api;
}(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    var VERSION = 1;
    var BREAK_SEC = 180;
    var BREAK_MAX_SETUP = 900;
    var BREAK_MAX = 1800;
    var MAX_ALERTS = 40;
    var MAX_HISTORY = 10;
    var LATE_MS = 10000;
    // Round structures that run as "Round N" on an open clock when no round count is stated.
    var OPEN_ROUNDS = { rounds_until_elimination: 1, repeat_as_necessary: 1, winner_stays: 1, best_of_n: 1, campaign: 1 };

    function num(v) { return typeof v === 'number' && isFinite(v) ? v : null; }
    function posInt(v) { var n = num(v); return n !== null && n >= 0 && n % 1 === 0 ? n : null; }
    function clone(o) { return JSON.parse(JSON.stringify(o)); }
    function clampInt(n, lo, hi) { return Math.max(lo, Math.min(hi, n)); }
    /** A deep copy of a state that shares (does not copy) its config. */
    function copyState(state) {
        var cfg = state.config;
        var o = clone(Object.assign({}, state, { config: null }));
        o.config = cfg;
        return o;
    }

    /** "every 9 to 11 min" / "every 10-12 minutes" -> [9, 11]; anything else null (it is then shown as a note). */
    function parseSecretTiming(text) {
        var m = /every\s+(\d{1,3})\s*(?:to|-|\u2013)\s*(\d{1,3})\s*min/i.exec(String(text || ''));
        if (!m) return null;
        var a = parseInt(m[1], 10), b = parseInt(m[2], 10);
        if (a < 1 || b < a || b > 240) return null;
        return [a, b];
    }

    /** "3 x players" / "2*players" -> 3 (the multiplier); anything else null. */
    function parseLivesFormula(text) {
        var m = /^\s*(\d{1,3})\s*(?:x|\u00d7|\*)\s*players\s*$/i.exec(String(text || ''));
        return m ? parseInt(m[1], 10) : null;
    }

    /**
     * The respawn rules: `kind` is 'count' (a count per death), 'wave' (everyone back together every `seconds`) or 'none'. A mode may change the
     * seconds, a role has its own count (byRole) and a team its own rule (byTeam for counts, an extra entry in `waves` for waves).
     */
    function respawnFor(core, modes, roles, mode, teams, rules) {
        var base = posInt(core.respawn_seconds);
        var trig = core.respawn_trigger;
        var r = { kind: trig === 'timed_wave' ? 'wave' : 'count', seconds: base, max: posInt(core.respawn_seconds_max), byRole: [], byTeam: [], waves: [], mode: null };
        (modes || []).forEach(function (m) {
            if (mode && m.mode === mode && posInt(m.respawn_seconds) !== null) { r.seconds = posInt(m.respawn_seconds); r.mode = mode; }
        });
        if (r.kind === 'wave') {
            if (r.seconds !== null && r.seconds >= 1) r.waves.push({ key: 'all', label: '', seconds: r.seconds });
            r.seconds = null;
            r.max = null;
        } else if (r.max !== null && (r.seconds === null || r.max <= r.seconds)) {
            r.max = null;
        }
        (roles || []).forEach(function (ro) {
            var s = posInt(ro.respawn_seconds);
            if (s !== null && ro.name) r.byRole.push({ name: String(ro.name), seconds: s });
        });
        (teams || []).forEach(function (t) {
            var tru = (rules || {})[t.id] || {};
            var s = tru.respawnSeconds === undefined ? null : tru.respawnSeconds, tr = tru.respawnTrigger;
            if (!tr || s === null || s < 1) return;
            if (tr === 'timed_wave') r.waves.push({ key: 'team:' + t.id, label: t.name, seconds: s });
            else if (tr === 'count' || tr === 'count_by_hit_severity') r.byTeam.push({ id: t.id, name: t.name, seconds: s });
        });
        return r;
    }

    /** "Round 1 (sides as set)" ... for a game whose sides swap each round. */
    function rotationName(i) { return 'Round ' + i + (i % 2 === 1 ? ' (sides as set)' : ' (swap sides)'); }

    /** Every pair of teams, in order: A v B, A v C, B v C. */
    function pairLabels(teams) {
        var out = [];
        for (var i = 0; i < teams.length; i++) for (var j = i + 1; j < teams.length; j++) out.push(teams[i].name + ' v ' + teams[j].name);
        return out;
    }

    /** Winner stays on: A v B, then the winner meets each team in turn (Winner v C, Winner v D). Three teams or more, else none. */
    function winnerStaysLabels(teams) {
        if (teams.length < 3) return [];
        var out = [teams[0].name + ' v ' + teams[1].name];
        for (var i = 2; i < teams.length; i++) out.push('Winner v ' + teams[i].name);
        return out;
    }

    /**
     * The phases of a run. Halves are two timed halves with a break between; timed rounds are one phase each (a stated count, or the time limit
     * divided by the round length); a count with no round length is that many untimed rounds; "until a side is out" and the like, with no count, are
     * one open phase that the reeve moves on with Next round (`open`).
     */
    function phasesFor(core, teams) {
        var limit = posInt(core.time_limit);
        var structure = core.round_structure;
        var roundMin = posInt(core.round_minutes_min);
        var rounds = posInt(core.rounds_count);
        if (structure === 'halves') {
            var half = roundMin ? roundMin * 60 : (limit ? Math.floor(limit * 60 / 2) : null);
            if (half) return [{ name: 'First half', sec: half }, { name: 'Half time', sec: BREAK_SEC, brk: true }, { name: 'Second half', sec: half }];
        }
        if (structure && structure !== 'single_continuous' && structure !== 'halves') {
            var secs = roundMin ? roundMin * 60 : null;
            var pairs = structure === 'round_robin' ? pairLabels(teams || []) : [];
            var stays = structure === 'winner_stays' ? winnerStaysLabels(teams || []) : [];
            var n = rounds && rounds > 1 ? rounds : (secs && limit ? Math.floor(limit / roundMin) : 0);
            if (pairs.length > 1 && !(rounds && rounds > 1)) n = pairs.length;
            if (n > 1) {
                var ph = [];
                for (var i = 1; i <= Math.min(n, 20); i++) {
                    var nm = structure === 'role_rotation' ? rotationName(i)
                        : (pairs.length > 1 ? pairs[(i - 1) % pairs.length] : (stays[i - 1] || 'Round ' + i));
                    ph.push({ name: nm, sec: secs });
                }
                return ph;
            }
            // An open winner-stays phase names each round for its match while there are teams left to meet (phaseLabel).
            if (OPEN_ROUNDS[structure]) return [stays.length ? { name: 'Round', sec: secs, open: true, labels: stays } : { name: 'Round', sec: secs, open: true }];
        }
        if (limit) return [{ name: 'Game', sec: limit * 60 }];
        if (roundMin) return [{ name: 'Round', sec: roundMin * 60 }];
        return [{ name: 'Game', sec: null }];
    }

    /**
     * The run config of a game: `game` is the trimmed game payload ({core, teams, roles, objectives, modes}); `mode` a mode key or ''.
     * Everything here is data for the UI; nothing is invented that the game does not state.
     */
    function configFrom(game, mode) {
        game = game || {};
        var core = game.core || {};
        // A team's own lives and respawn rule is kept apart from its name and colour: teamRules[id].
        var rules = {};
        var teams = (game.teams || []).filter(function (t) { return t && t.id; }).map(function (t) {
            rules[t.id] = {
                livesMode: typeof t.lives_mode === 'string' && t.lives_mode ? t.lives_mode : null, livesCount: posInt(t.lives_count),
                livesFormula: typeof t.lives_formula === 'string' && t.lives_formula ? t.lives_formula : null,
                respawnTrigger: typeof t.respawn_trigger === 'string' && t.respawn_trigger ? t.respawn_trigger : null, respawnSeconds: posInt(t.respawn_seconds)
            };
            return { id: t.id, name: String(t.name || 'Team'), color: String(t.color || '') };
        });
        var fallbackTeam = !teams.length;
        if (fallbackTeam) teams = [{ id: 0, name: core.team_structure === 'free_for_all' ? 'Players' : 'Score', color: '' }];
        var roles = (game.roles || []).filter(function (r) { return r && r.id; });
        // Score buttons beyond +1 / -1: one per objective that is worth points and per role with a point value, de-duplicated by label and amount.
        var extra = [], seen = {};
        function addButton(label, delta) {
            var key = label + '|' + delta;
            if (!label || !delta || seen[key] || extra.length >= 8) return;
            seen[key] = true;
            extra.push({ label: String(label), delta: delta });
        }
        (game.objectives || []).forEach(function (o) { if (posInt(o.points)) addButton(o.label || o.type_label || 'Objective', o.points); });
        roles.forEach(function (r) { var p = num(r.point_value); if (p) addButton(r.name, p); });
        // Pools of lives: one per team (the team's own rule, else the game's), and one per role (per team when the role is counted per team).
        var pools = [];
        teams.forEach(function (t) {
            var tr = rules[t.id] || {};
            var lm = tr.livesMode || core.lives_mode;
            if (lm !== 'team_pool') return;
            var f = parseLivesFormula(tr.livesFormula || core.lives_formula);
            var cnt = tr.livesCount !== null && tr.livesCount > 0 ? tr.livesCount : posInt(core.lives_count);
            if (f !== null && (tr.livesFormula || tr.livesCount === null)) pools.push({ key: 'team:' + t.id, label: t.name + ' lives', per: f, initial: null, team: t.id });
            else if (cnt) pools.push({ key: 'team:' + t.id, label: t.name + ' lives', per: null, initial: cnt, team: t.id });
        });
        roles.forEach(function (r) {
            var n = posInt(r.lives_count);
            if (!n) return;
            if (r.count_mode === 'per_team' && !fallbackTeam && teams.length > 1) {
                teams.forEach(function (t) { pools.push({ key: 'role:' + r.id + ':' + t.id, label: t.name + ' ' + r.name + ' lives', per: null, initial: n }); });
            } else {
                pools.push({ key: 'role:' + r.id, label: r.name + ' lives', per: null, initial: n });
            }
        });
        var refresh = null, rt = core.refresh_trigger, rv = posInt(core.refresh_value);
        var scope = typeof core.refresh_scope === 'string' ? core.refresh_scope : 'all';
        if (rt === 'interval_minutes' && rv) refresh = { kind: 'interval', minutes: rv };
        else if (rt === 'every_n_points' && rv) refresh = { kind: 'points', points: rv, scope: scope };
        else if (rt === 'per_point_scored') refresh = { kind: 'points', points: 1, scope: scope, each: true };
        else if (rt === 'half_time') refresh = { kind: 'half_time' };
        var secretRange = parseSecretTiming(core.secret_timing);
        // The win target: the game's own, else the first win objective's number (captures, strikes, deliveries, kills, points to win).
        var target = posInt(core.win_score_target);
        if (target === null) (game.objectives || []).forEach(function (o) { if (target === null && o && (!o.role || o.role === 'win' || o.role === 'end') && posInt(o.win_target)) target = posInt(o.win_target); });
        // Stages: objectives that carry a stage number are played in order (the reeve moves the game along).
        var stages = 0, stageLabels = {};
        (game.objectives || []).forEach(function (o) {
            var st = posInt(o && o.stage);
            if (!st) return;
            if (st > stages) stages = Math.min(st, 12);
            (stageLabels[st] = stageLabels[st] || []).push(String(o.label || 'Objective'));
        });
        var structure = core.round_structure || '';
        return {
            title: String(core.title || 'Game'),
            mode: mode || '',
            phases: phasesFor(core, fallbackTeam ? [] : teams),
            respawn: respawnFor(core, game.modes, roles, mode || '', fallbackTeam ? [] : teams, rules),
            teams: teams,
            teamRules: rules,
            extraButtons: extra,
            pools: pools,
            needsPlayers: pools.some(function (p) { return p.per !== null; }),
            refresh: refresh,
            secret: secretRange ? { min: secretRange[0], max: secretRange[1] } : null,
            secretNote: core.secret_timing && !secretRange ? String(core.secret_timing) : '',
            timingNote: String(core.timing_note || ''),
            target: target,
            margin: posInt(core.win_margin),
            structure: structure,
            swapSides: structure === 'role_rotation' && core.role_rotation === 'per_round',
            showRoundsWon: structure === 'best_of_n',
            stages: stages >= 2 ? stages : 0,
            stageLabels: stageLabels,
            hasVouchers: true
        };
    }

    /** What a team's pool starts at: its share of the headcount (the team's own number, else the total split across the teams, rounded up). */
    function teamPlayers(state, teamId) {
        var by = state.playersBy && state.playersBy[teamId];
        if (typeof by === 'number' && by > 0) return by;
        return Math.ceil(state.players / Math.max(1, state.config.teams.length));
    }

    function poolInitial(pool, players) {
        if (pool.initial !== null) return pool.initial;
        return pool.per !== null && players > 0 ? pool.per * players : 0;
    }

    function initialState(config, now) {
        var scores = {}, vouchers = {}, roundsWon = {};
        config.teams.forEach(function (t) { scores[t.id] = 0; vouchers[t.id] = 0; roundsWon[t.id] = 0; });
        var pools = {};
        config.pools.forEach(function (p) { pools[p.key] = poolInitial(p, 0); });
        return {
            v: VERSION,
            config: config,
            createdAt: now,
            started: false, running: false, finished: false,
            phase: 0, phaseMs: 0, lastAt: null, totalMs: 0,
            round: 1, stage: 1, breakSec: BREAK_SEC, auto: false,
            scores: scores, vouchers: vouchers, roundsWon: roundsWon, pools: pools, players: 0, playersBy: {},
            counts: [], nextCount: 1,
            fired: {}, refreshN: 0, pointsFired: 0, pointsBy: {}, waves: {},
            secretNext: null, secretN: 0,
            history: [],
            winner: null
        };
    }

    function phaseSec(state, i) {
        var ph = state.config.phases[i];
        return ph.brk ? state.breakSec : ph.sec;
    }

    /** The name of phase i as the screen shows it (an open "Round" carries the round number, or its winner-stays match). */
    function phaseLabel(state, i) {
        var ph = state.config.phases[i];
        if (!ph.open) return ph.name;
        return ph.labels && ph.labels[state.round - 1] ? ph.labels[state.round - 1] : ph.name + ' ' + state.round;
    }

    function playedSoFar(state, now) {
        if (!state.running || state.lastAt === null) return state.totalMs;
        return state.totalMs + Math.max(0, now - state.lastAt);
    }

    // ---- countdowns: a count that runs has `at` (when it started); a frozen one (a hold, a stop between rounds) has `at` null and `leftMs`.

    function freezeCounts(state, now) {
        state.counts.forEach(function (c) {
            if (c.at === null) return;
            c.leftMs = Math.max(0, c.at + c.sec * 1000 - now);
            c.at = null;
        });
    }
    function thawCounts(state, now) {
        state.counts.forEach(function (c) {
            if (c.at !== null) return;
            c.at = now - (c.sec * 1000 - (typeof c.leftMs === 'number' ? c.leftMs : c.sec * 1000));
            delete c.leftMs;
        });
    }
    function countLeftMs(c, now) {
        return c.at === null ? Math.max(0, typeof c.leftMs === 'number' ? c.leftMs : c.sec * 1000) : Math.max(0, c.at + c.sec * 1000 - now);
    }

    /**
     * Bring the clocks up to `now`: add the elapsed time, walking through phase ends. A round or half that ends stops the clock at the start of
     * the next one (the reeve resets the field and calls "Lay on"), unless the run is set to auto-continue; the break after a first half runs on
     * its own, and the break's end stops. Returns the events passed.
     */
    function advance(state, now) {
        var events = [];
        if (!state.running || state.lastAt === null) return events;
        var cfg = state.config;
        var remaining = Math.max(0, now - state.lastAt);
        var at = state.lastAt;
        for (var guard = 0; guard < 64 && remaining > 0; guard++) {
            var ph = cfg.phases[state.phase];
            var psec = phaseSec(state, state.phase);
            var left = psec === null ? Infinity : psec * 1000 - state.phaseMs;
            if (remaining < left) {
                state.phaseMs += remaining; if (!ph.brk) state.totalMs += remaining;
                at += remaining; remaining = 0;
                break;
            }
            // The phase ends inside this stretch.
            remaining -= left; at += left;
            state.phaseMs = psec * 1000;
            if (!ph.brk) state.totalMs += left;
            var next = cfg.phases[state.phase + 1];
            var name = phaseLabel(state, state.phase);
            if (next || ph.open) {
                var ev = { kind: ph.brk ? 'break_over' : (next && next.brk ? 'half_time' : 'round_over'), phase: state.phase, round: state.round, at: at, name: name };
                if (next) state.phase += 1; else state.round += 1;
                state.phaseMs = 0;
                ev.next = phaseLabel(state, state.phase);
                events.push(ev);
                if (!state.auto && (ph.brk || !(next && next.brk))) {
                    ev.stopped = true;
                    state.running = false; state.lastAt = null;
                    freezeCounts(state, at);
                    return events;
                }
            } else {
                events.push({ kind: 'time_up', phase: state.phase, round: state.round, at: at, name: name });
                state.running = false; state.lastAt = null;
                freezeCounts(state, at);
                return events;
            }
        }
        state.lastAt = now;
        return events;
    }

    function leader(state) {
        var cfg = state.config;
        if (cfg.target === null) return null;
        var ids = Object.keys(state.scores);
        var best = null, bestScore = -Infinity, second = -Infinity;
        ids.forEach(function (id) {
            var s = state.scores[id];
            if (s > bestScore) { second = bestScore; bestScore = s; best = id; }
            else if (s > second) second = s;
        });
        if (best === null) return null;
        var lead = ids.length > 1 ? bestScore - second : bestScore;
        var needLead = cfg.margin !== null && cfg.margin > 0 ? cfg.margin : 1;
        return bestScore >= cfg.target && lead >= needLead ? best : null;
    }

    function pushAlert(alerts, state, id, kind, text, due) {
        if (state.fired[id]) return;
        state.fired[id] = true;
        alerts.push({ id: id, kind: kind, text: text, due: typeof due === 'number' ? due : null });
    }

    function drawGap(cfg, rand) {
        var span = cfg.secret.max - cfg.secret.min;
        return (cfg.secret.min + (typeof rand === 'function' ? rand() : Math.random()) * span) * 60000;
    }

    function teamName(cfg, id) {
        var t = cfg.teams.filter(function (x) { return String(x.id) === String(id); })[0];
        return t ? t.name : 'A team';
    }

    var COUNTER_ACTIONS = { score: 1, pool: 1, voucher: 1, players: 1, count_start: 1, count_cancel: 1, rounds_won: 1 };

    function signed(n) { return (n > 0 ? '+' : n < 0 ? '-' : '') + Math.abs(n); }

    /** What the Undo button says it will reverse: '+1 Red', 'Blue lives -1', 'Started a 60 count'. */
    function actionLabel(state, action, next) {
        var cfg = state.config;
        var d = clampInt(parseInt(action.delta, 10) || 0, -99, 99);
        switch (action.type) {
            case 'score': return signed(d) + ' ' + teamName(cfg, action.team);
            case 'voucher': return teamName(cfg, action.team) + ' voucher ' + signed(d);
            case 'rounds_won': return teamName(cfg, action.team) + ' rounds won ' + signed(d);
            case 'pool': {
                var p = cfg.pools.filter(function (x) { return x.key === String(action.key); })[0];
                return (p ? p.label : 'Lives') + ' ' + signed(d);
            }
            case 'players': return action.team !== undefined ? teamName(cfg, action.team) + ' players set' : 'Players set';
            case 'count_start': {
                var c = next.counts[next.counts.length - 1];
                return 'Started a ' + (c ? c.sec : '') + ' count' + (c && c.label ? ' (' + c.label + ')' : '');
            }
            case 'count_cancel': return 'Cancelled a count';
        }
        return 'Last change';
    }

    /**
     * Pure step of the run. Actions: start, pause, resume, score{team, delta}, pool{key, delta}, players{n, team?}, count_start{id?, seconds?, label?},
     * count_cancel{id}, voucher{team, delta}, rounds_won{team, delta}, round_next, stage{delta}, break_len{sec}, break_extend{sec}, auto{on}, finish.
     * Unknown or invalid actions return the state unchanged. `rand` is used by `start` to draw the first secret hold. A change to the counters
     * is kept in `history` (the last 10) with a label, for Undo.
     */
    function reduce(state, action, now, rand) {
        if (!action || typeof action.type !== 'string') return state;
        var out = step(state, action, now, rand);
        if (out !== state && COUNTER_ACTIONS[action.type]) {
            var before = countersOf(state);
            if (before !== countersOf(out)) out.history = (state.history || []).concat([{ c: before, label: actionLabel(state, action, out) }]).slice(-MAX_HISTORY);
        }
        return out;
    }

    function step(state, action, now, rand) {
        var s = copyState(state);
        var cfg = s.config;
        switch (action.type) {
            case 'start':
                if (s.started || s.finished) return state;
                s.started = true; s.running = true; s.lastAt = now;
                thawCounts(s, now);
                if (cfg.secret) s.secretNext = drawGap(cfg, rand);
                return s;
            case 'pause':
                if (!s.running) return state;
                advance(s, now);
                if (s.running) { s.running = false; s.lastAt = null; freezeCounts(s, now); }
                return s;
            case 'resume':
                if (s.running || !s.started || s.finished) return state;
                var psec = phaseSec(s, s.phase);
                if (psec !== null && s.phaseMs >= psec * 1000 && !cfg.phases[s.phase + 1] && !cfg.phases[s.phase].open) return state;   // time is up: nothing to resume
                s.running = true; s.lastAt = now;
                thawCounts(s, now);
                return s;
            case 'score': {
                var t = String(action.team), d = clampInt(parseInt(action.delta, 10) || 0, -99, 99);
                if (!(t in s.scores) || d === 0 || s.finished) return state;
                s.scores[t] = Math.max(0, s.scores[t] + d);
                var w = leader(s);
                if (w !== null && s.winner === null) s.winner = w;
                if (w === null && s.winner !== null && leader(s) === null) s.winner = null;   // a correction can take the lead away
                return s;
            }
            case 'pool': {
                var k = String(action.key), pd = clampInt(parseInt(action.delta, 10) || 0, -99, 99);
                if (!(k in s.pools) || pd === 0 || s.finished) return state;
                s.pools[k] = Math.max(0, s.pools[k] + pd);
                return s;
            }
            case 'players': {
                var n = clampInt(parseInt(action.n, 10) || 0, 0, 2000);
                if (action.team !== undefined) {
                    var tk = String(action.team);
                    if (!(tk in s.scores)) return state;
                    s.playersBy[tk] = n;
                } else {
                    s.players = n; s.playersBy = {};
                }
                // The pools that depend on a headcount follow it until the first change is made to them.
                cfg.pools.forEach(function (p) { if (p.per !== null && !s.started) s.pools[p.key] = poolInitial(p, teamPlayers(s, p.team)); });
                return s;
            }
            case 'count_start': {
                if (s.finished) return state;
                var sec = posInt(action.seconds);
                if (sec === null) sec = cfg.respawn.seconds;
                if (sec === null || sec < 1 || sec > 3600) return state;
                if (s.counts.length >= 20) return state;
                var id = action.id !== undefined ? String(action.id) : 'c' + s.nextCount;
                if (s.counts.some(function (c) { return c.id === id; })) return state;
                s.nextCount += 1;
                var c0 = { id: id, at: now, sec: sec, label: String(action.label || '').slice(0, 40) };
                if (!s.running) { c0.at = null; c0.leftMs = sec * 1000; }   // a hold or a stop between rounds: the count waits with everyone else
                s.counts.push(c0);
                return s;
            }
            case 'count_cancel':
                s.counts = s.counts.filter(function (c) { return c.id !== String(action.id); });
                return s.counts.length === state.counts.length ? state : s;
            case 'voucher': {
                var vt = String(action.team), vd = clampInt(parseInt(action.delta, 10) || 0, -99, 99);
                if (!(vt in s.vouchers) || vd === 0) return state;
                s.vouchers[vt] = Math.max(0, s.vouchers[vt] + vd);
                return s;
            }
            case 'rounds_won': {
                var rt = String(action.team), rd = clampInt(parseInt(action.delta, 10) || 0, -99, 99);
                if (!(rt in s.roundsWon) || rd === 0 || s.finished) return state;
                s.roundsWon[rt] = Math.max(0, s.roundsWon[rt] + rd);
                return s;
            }
            case 'round_next': {
                if (!s.started || s.finished) return state;
                var openNow = cfg.phases[s.phase].open;
                if (!cfg.phases[s.phase + 1] && !openNow) return state;
                if (s.running) {
                    // The clock may already have carried the run past this phase's end; that is the step the reeve asked for.
                    if (advance(s, now).length) return s;
                }
                if (cfg.phases[s.phase + 1]) s.phase += 1;
                else if (cfg.phases[s.phase].open) s.round += 1;
                else return s;
                s.phaseMs = 0;
                if (s.running) s.lastAt = now;
                return s;
            }
            case 'stage': {
                if (!cfg.stages || s.finished) return state;
                var ns = clampInt(s.stage + (parseInt(action.delta, 10) || 0), 1, cfg.stages);
                if (ns === s.stage) return state;
                s.stage = ns;
                return s;
            }
            case 'break_len': {
                if (s.started) return state;
                s.breakSec = clampInt(parseInt(action.sec, 10) || 0, 0, BREAK_MAX_SETUP);
                return s;
            }
            case 'break_extend': {
                if (!s.started || s.finished || !cfg.phases[s.phase].brk) return state;
                s.breakSec = clampInt(s.breakSec + (clampInt(parseInt(action.sec, 10) || 0, 0, 600)), 0, BREAK_MAX);
                return s;
            }
            case 'auto':
                s.auto = !!action.on;
                return s.auto === state.auto ? state : s;
            case 'finish':
                if (s.finished) return state;
                if (s.running) advance(s, now);
                s.running = false; s.lastAt = null; s.finished = true; s.counts = [];
                return s;
        }
        return state;
    }

    /** The wall time at which a point `playedAt` ms into the played time was reached: "now" less how long ago it was (never in the future). */
    function dueFor(state, now, playedAt) {
        return Math.min(now, now - (playedSoFar(state, now) - playedAt));
    }

    /** Advance to `now`: the new state and the alerts that came due (each alert fires once; the state remembers it). */
    function tick(state, now, rand) {
        var s = copyState(state);
        var cfg = s.config;
        var alerts = [];
        var ev = advance(s, now);
        ev.forEach(function (e) {
            var rid = e.phase + ':' + e.round;
            if (e.kind === 'half_time') pushAlert(alerts, s, 'half_time:' + rid, 'half_time', 'Half time. Break is ' + Math.round(s.breakSec / 60 * 10) / 10 + ' minutes.', e.at);
            else if (e.kind === 'break_over') pushAlert(alerts, s, 'break_over:' + rid, 'break_over', 'Break is over. ' + e.next + (e.stopped ? ' ready: lay on.' : ' starts now.'), e.at);
            else if (e.kind === 'round_over') {
                pushAlert(alerts, s, 'round_over:' + rid, 'round_over', e.name + ' is over.' + (e.stopped ? ' ' + e.next + ' ready: lay on.' : ''), e.at);
                if (cfg.swapSides) pushAlert(alerts, s, 'swap:' + rid, 'swap_sides', 'Swap sides.', e.at);
            } else pushAlert(alerts, s, 'time_up', 'time_up', 'Time is up.', e.at);
            if (cfg.refresh && cfg.refresh.kind === 'half_time' && e.kind === 'half_time') pushAlert(alerts, s, 'refresh:half', 'refresh', 'Refresh everyone.', e.at);
        });
        // Counts. A count that is frozen (a hold, a stop between rounds) only finishes if it had already run out.
        var keep = [];
        s.counts.forEach(function (c) {
            var done = c.at === null ? countLeftMs(c, now) <= 0 : now >= c.at + c.sec * 1000;
            if (done) pushAlert(alerts, s, 'count:' + c.id, 'count', (c.label ? c.label + ': ' : '') + c.sec + ' count is done.', c.at === null ? now : c.at + c.sec * 1000);
            else keep.push(c);
        });
        s.counts = keep;
        // Refresh on the clock.
        var played = playedSoFar(s, now);
        if (cfg.refresh && cfg.refresh.kind === 'interval') {
            var due = Math.floor(played / (cfg.refresh.minutes * 60000));
            while (s.refreshN < due && s.refreshN < 100) {
                s.refreshN += 1;
                pushAlert(alerts, s, 'refresh:' + s.refreshN, 'refresh', 'Refresh everyone (' + (s.refreshN * cfg.refresh.minutes) + (s.refreshN * cfg.refresh.minutes === 1 ? ' minute' : ' minutes') + ').', dueFor(s, now, s.refreshN * cfg.refresh.minutes * 60000));
            }
        }
        if (cfg.refresh && cfg.refresh.kind === 'points') {
            var N = cfg.refresh.points, sc = cfg.refresh.scope;
            if (sc === 'scoring_team' || sc === 'per_team_threshold') {
                // Each team's own points: 'Refresh Blue' when Blue passes a multiple of N.
                Object.keys(s.scores).forEach(function (tid) {
                    var dueT = Math.floor(s.scores[tid] / N), fired = s.pointsBy[tid] || 0;
                    while (fired < dueT && fired < 100) {
                        fired += 1;
                        pushAlert(alerts, s, 'refresh_pts:' + tid + ':' + fired, 'refresh', 'Refresh ' + teamName(cfg, tid) + (cfg.refresh.each ? '.' : ' (' + (fired * N) + ' points).'), now);
                    }
                    s.pointsBy[tid] = fired;
                });
            } else {
                var total = Object.keys(s.scores).reduce(function (a, k) { return a + s.scores[k]; }, 0);
                var duep = Math.floor(total / N);
                while (s.pointsFired < duep && s.pointsFired < 100) {
                    s.pointsFired += 1;
                    var who = sc === 'losing_team' ? 'the losing side' : 'everyone';
                    pushAlert(alerts, s, 'refresh_pts:' + s.pointsFired, 'refresh', 'Refresh ' + who + (cfg.refresh.each ? '.' : ' (' + (s.pointsFired * N) + ' points).'), now);
                }
            }
        }
        // Timed waves: everyone who is dead comes back together, every period of game time.
        if (s.running) {
            cfg.respawn.waves.forEach(function (w) {
                var per = w.seconds * 1000;
                var dueW = Math.floor(played / per), nW = s.waves[w.key] || 0;
                while (nW < dueW && nW < 200) {
                    nW += 1;
                    pushAlert(alerts, s, 'wave:' + (w.key === 'all' ? 'all' : w.key.replace(':', '')) + ':' + nW, 'wave', (w.label ? w.label + ' wave' : 'Wave') + ': the dead come back in.', dueFor(s, now, nW * per));
                }
                s.waves[w.key] = nW;
            });
        }
        // Secret holds: drawn once at the start and again after each, uniformly inside the stated range, on game time.
        if (cfg.secret && s.running && s.secretNext !== null) {
            var guard = 0;
            while (played >= s.secretNext && guard++ < 50) {
                s.secretN += 1;
                pushAlert(alerts, s, 'secret:' + s.secretN, 'secret', 'Hold!', dueFor(s, now, s.secretNext));
                s.secretNext += drawGap(cfg, rand);
            }
        }
        if (s.winner !== null) pushAlert(alerts, s, 'target:' + s.winner, 'target', teamName(cfg, s.winner) + ' reached the target.', now);
        if (alerts.length > MAX_ALERTS) alerts.length = MAX_ALERTS;
        return { state: s, alerts: alerts };
    }

    /** " (3 min late)" when an alert is raised more than 10 seconds after it was due (a locked screen, a background tab), else ''. */
    function lateNote(alert, now) {
        if (!alert || typeof alert.due !== 'number') return '';
        var late = now - alert.due;
        if (late <= LATE_MS) return '';
        return late < 60000 ? ' (' + Math.round(late / 1000) + ' s late)' : ' (' + Math.round(late / 60000) + ' min late)';
    }

    /** Milliseconds left in the current phase, or null for an open-ended game; and the elapsed time of the game. */
    function clocks(state, now) {
        var ph = state.config.phases[state.phase];
        var psec = phaseSec(state, state.phase);
        var ms = state.running && state.lastAt !== null ? Math.max(0, now - state.lastAt) : 0;
        // Display only: stop at the phase end (tick moves on).
        var inPhase = state.phaseMs + ms;
        var left = psec === null ? null : Math.max(0, psec * 1000 - inPhase);
        var name = phaseLabel(state, state.phase);
        // Ready: stopped at the start of a later round or half (or the second break), waiting for "Lay on".
        var ready = state.started && !state.finished && !state.running && state.phaseMs === 0 && (state.phase > 0 || state.round > 1);
        return { phaseName: name, isBreak: !!ph.brk, leftMs: left, playedMs: playedSoFar(state, now), phaseIndex: state.phase, phaseCount: state.config.phases.length, ready: ready };
    }

    /** Milliseconds to the next timed wave of each wave clock, while a game with waves is on. */
    function waveLeft(state, now) {
        var played = playedSoFar(state, now);
        return state.config.respawn.waves.map(function (w) {
            var per = w.seconds * 1000;
            return { key: w.key, label: w.label, seconds: w.seconds, leftMs: per - (played % per) };
        });
    }

    function countsLeft(state, now) {
        return state.counts.map(function (c) { return { id: c.id, label: c.label, sec: c.sec, frozen: c.at === null, leftMs: countLeftMs(c, now) }; });
    }

    function serialize(state) {
        var o = clone(Object.assign({}, state, { config: null }));
        delete o.config;
        o.gameKey = state.config.mode;
        o.mode = state.config.mode;
        return JSON.stringify(o);
    }

    /** A light look at a stored run (any mode of this game): {mode, started, finished}, or null when it is not one. */
    function peek(json) {
        var o;
        try { o = JSON.parse(json); } catch (e) { return null; }
        if (!o || typeof o !== 'object' || o.v !== VERSION || typeof o.gameKey !== 'string') return null;
        return { mode: o.gameKey, started: o.started === true, finished: o.finished === true };
    }

    /** The stored run, or null when it is unreadable, from another version, or from another mode (the game id is in the storage key). */
    function restore(json, config) {
        var o;
        try { o = JSON.parse(json); } catch (e) { return null; }
        if (!o || typeof o !== 'object' || o.v !== VERSION || o.gameKey !== config.mode) return null;
        var created = num(o.createdAt);
        var base = initialState(config, created !== null && created >= 0 ? created : 0);
        // Every field is checked for its type; one bad value must not make the page throw on every reload (review I4).
        ['started', 'running', 'finished', 'auto'].forEach(function (k) { if (o[k] === true) base[k] = true; });
        ['phaseMs', 'totalMs'].forEach(function (k) { var n = num(o[k]); if (n !== null && n >= 0) base[k] = n; });
        var la = num(o.lastAt); if (la !== null) base.lastAt = la;
        var sn = num(o.secretNext); if (sn !== null) base.secretNext = sn;
        ['refreshN', 'pointsFired', 'secretN', 'players'].forEach(function (k) { var n = posInt(o[k]); if (n !== null) base[k] = n; });
        var nc = posInt(o.nextCount); if (nc !== null && nc >= 1) base.nextCount = nc;
        var rn = posInt(o.round); if (rn !== null && rn >= 1 && rn <= 999) base.round = rn;
        var sg = posInt(o.stage); if (sg !== null && sg >= 1 && sg <= Math.max(1, config.stages)) base.stage = sg;
        var bs = posInt(o.breakSec); if (bs !== null && bs <= BREAK_MAX) base.breakSec = bs;
        if (base.running && (!base.started || base.lastAt === null)) base.running = false;
        if (!base.running) base.lastAt = null;
        // Counters only for the teams and pools this config has, and only whole numbers.
        ['scores', 'vouchers', 'pools', 'roundsWon'].forEach(function (k) {
            if (o[k] && typeof o[k] === 'object') Object.keys(base[k]).forEach(function (id) { var n = posInt(o[k][id]); if (n !== null) base[k][id] = n; });
        });
        ['playersBy', 'pointsBy'].forEach(function (k) {
            if (o[k] && typeof o[k] === 'object') config.teams.forEach(function (t) { var n = posInt(o[k][t.id]); if (n !== null && n <= 2000) base[k][t.id] = n; });
        });
        if (o.waves && typeof o.waves === 'object') config.respawn.waves.forEach(function (w) { var n = posInt(o.waves[w.key]); if (n !== null && n <= 200) base.waves[w.key] = n; });
        base.winner = winnerOf(config, o.winner);
        if (o.fired && typeof o.fired === 'object') Object.keys(o.fired).slice(0, 400).forEach(function (id) { if (o.fired[id] === true && /^[a-z_]+(?::[0-9a-z_]+){0,3}$/.test(id)) base.fired[id] = true; });
        base.counts = cleanCounts(o.counts);
        if (!base.running) base.counts.forEach(function (c) { if (c.at !== null) { c.leftMs = Math.max(0, c.at + c.sec * 1000 - (base.lastAt !== null ? base.lastAt : c.at)); c.at = null; } });
        base.history = cleanHistory(o.history);
        if (!(Number.isInteger(o.phase) && o.phase >= 0 && o.phase < config.phases.length)) base.phase = 0; else base.phase = o.phase;
        return base;
    }

    /** The team id (as the config has it) a stored winner names, or null. */
    function winnerOf(config, v) {
        if (v === null || v === undefined || (typeof v !== 'string' && typeof v !== 'number')) return null;
        var t = config.teams.filter(function (x) { return String(x.id) === String(v); })[0];
        return t ? t.id : null;
    }

    /** Stored countdowns, each with a string id and label; a running one has `at`, a frozen one `leftMs`; an entry of the wrong shape is dropped. */
    function cleanCounts(list) {
        var out = [];
        (Array.isArray(list) ? list : []).slice(0, 20).forEach(function (c) {
            if (!c || typeof c !== 'object' || posInt(c.sec) === null || (typeof c.id !== 'string' && typeof c.id !== 'number')) return;
            var e = { id: String(c.id), sec: c.sec, label: typeof c.label === 'string' ? c.label.slice(0, 40) : '' };
            if (num(c.at) !== null) e.at = c.at;
            else if (c.at === null && num(c.leftMs) !== null && c.leftMs >= 0) { e.at = null; e.leftMs = c.leftMs; }
            else return;
            out.push(e);
        });
        return out;
    }

    /** Stored undo steps: {c: counters json, label}; anything else is dropped, and only the last 10 are kept. */
    function cleanHistory(list) {
        var out = [];
        (Array.isArray(list) ? list : []).forEach(function (h) {
            if (!h || typeof h !== 'object' || typeof h.c !== 'string' || h.c.length > 6000 || typeof h.label !== 'string') return;
            try { var o = JSON.parse(h.c); if (!o || typeof o !== 'object') return; } catch (e) { return; }
            out.push({ c: h.c, label: h.label.slice(0, 60) });
        });
        return out.slice(-MAX_HISTORY);
    }

    var COUNTER_KEYS = ['scores', 'vouchers', 'roundsWon', 'pools', 'players', 'playersBy', 'winner', 'counts', 'nextCount'];

    /** The part of the state "Undo" reverses (what people typed in), as a string; the clocks and the alerts that fired are not in it. */
    function countersOf(state) {
        var o = {};
        COUNTER_KEYS.forEach(function (k) { o[k] = state[k]; });
        return JSON.stringify(o);
    }

    /**
     * The state with its counters put back from a `countersOf` string. Clocks, phase, running, fired alerts and their counters are the
     * current ones: undoing a score must not re-fire a refresh alert or turn a pause into played time (review I3). A countdown that has
     * already fired is not revived, and a finished game keeps its (cleared) countdowns. With `now`, a restored countdown is brought in line
     * with whether the clock is running (frozen while it is not).
     */
    function undoTo(state, json, now) {
        var o;
        try { o = JSON.parse(json); } catch (e) { return state; }
        if (!o || typeof o !== 'object') return state;
        var s = copyState(state);
        ['scores', 'vouchers', 'pools', 'roundsWon'].forEach(function (k) {
            if (o[k] && typeof o[k] === 'object') Object.keys(s[k]).forEach(function (id) { var n = posInt(o[k][id]); if (n !== null) s[k][id] = n; });
        });
        var pl = posInt(o.players); if (pl !== null) s.players = pl;
        if (o.playersBy && typeof o.playersBy === 'object') {
            s.playersBy = {};
            s.config.teams.forEach(function (t) { var n = posInt(o.playersBy[t.id]); if (n !== null) s.playersBy[t.id] = n; });
        }
        s.winner = winnerOf(s.config, o.winner);
        var nc = posInt(o.nextCount); if (nc !== null && nc > s.nextCount) s.nextCount = nc;
        if (!s.finished) {
            s.counts = cleanCounts(o.counts).filter(function (c) { return !s.fired['count:' + c.id]; });
            if (typeof now === 'number') {
                if (s.running) thawCounts(s, now); else freezeCounts(s, now);
            }
        }
        return s;
    }

    /** The label of what Undo would reverse, or '' when there is nothing to undo. */
    function undoLabel(state) {
        var h = state.history || [];
        return h.length ? h[h.length - 1].label : '';
    }

    /** The state after the last counter change is reversed (its history entry is used up). */
    function undoLast(state, now) {
        var h = state.history || [];
        if (!h.length) return state;
        var s = undoTo(state, h[h.length - 1].c, now);
        if (s === state) return state;
        s.history = h.slice(0, -1);
        return s;
    }

    /** The result of a finished run as a small object to keep: when, mode, minutes played, and each team's score. */
    function resultOf(state, now) {
        return {
            at: now, mode: state.config.mode, playedMs: playedSoFar(state, now),
            teams: state.config.teams.map(function (t) { return { name: t.name, score: state.scores[t.id] }; })
        };
    }

    /** A stored result checked for shape; null when it is not one. */
    function cleanResult(o) {
        if (!o || typeof o !== 'object' || num(o.at) === null || num(o.playedMs) === null || !Array.isArray(o.teams)) return null;
        var teams = o.teams.slice(0, 12).filter(function (t) { return t && typeof t.name === 'string' && posInt(t.score) !== null; })
            .map(function (t) { return { name: t.name.slice(0, 60), score: t.score }; });
        return { at: o.at, mode: typeof o.mode === 'string' ? o.mode : '', playedMs: Math.max(0, o.playedMs), teams: teams };
    }

    /**
     * Which tab sounds the alerts when a run is open in more than one. `entry` is the stored claim {id, t, vis} or null; `me` this tab's id;
     * `visible` whether this tab is showing. Returns {own, claim}: whether this tab sounds alerts, and whether it should write its claim now.
     * The claim is renewed as a heartbeat; a silent owner (closed tab) is replaced after 4 seconds, a hidden owner by a visible tab.
     */
    function electOwner(entry, me, now, visible) {
        var good = entry && typeof entry === 'object' && typeof entry.id === 'string' && num(entry.t) !== null;
        if (!good || now - entry.t > 4000) return { own: true, claim: true };
        if (entry.id === me) return { own: true, claim: now - entry.t > 1000 || !!entry.vis !== !!visible };
        if (visible && !entry.vis) return { own: true, claim: true };
        return { own: false, claim: false };
    }

    function formatClock(ms) {
        var s = Math.max(0, Math.ceil(ms / 1000));
        var m = Math.floor(s / 60), r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    return {
        VERSION: VERSION, BREAK_SEC: BREAK_SEC, configFrom: configFrom, initialState: initialState, reduce: reduce, tick: tick, clocks: clocks, countsLeft: countsLeft, waveLeft: waveLeft,
        serialize: serialize, restore: restore, peek: peek, countersOf: countersOf, undoTo: undoTo, undoLast: undoLast, undoLabel: undoLabel, formatClock: formatClock,
        parseSecretTiming: parseSecretTiming, parseLivesFormula: parseLivesFormula, poolInitial: poolInitial, teamPlayers: teamPlayers, lateNote: lateNote,
        resultOf: resultOf, cleanResult: cleanResult, electOwner: electOwner
    };
}));
