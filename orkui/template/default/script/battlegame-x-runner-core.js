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
    var MAX_ALERTS = 40;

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

    function respawnFor(core, modes, roles, mode) {
        var base = posInt(core.respawn_seconds);
        var r = { seconds: base, max: posInt(core.respawn_seconds_max), byRole: [], mode: null };
        (modes || []).forEach(function (m) {
            if (mode && m.mode === mode && posInt(m.respawn_seconds) !== null) { r.seconds = posInt(m.respawn_seconds); r.mode = mode; }
        });
        (roles || []).forEach(function (ro) {
            var s = posInt(ro.respawn_seconds);
            if (s !== null && ro.name) r.byRole.push({ name: String(ro.name), seconds: s });
        });
        return r;
    }

    function phasesFor(core) {
        var limit = posInt(core.time_limit);
        var structure = core.round_structure;
        var roundMin = posInt(core.round_minutes_min);
        var rounds = posInt(core.rounds_count);
        if (structure === 'halves') {
            var half = roundMin ? roundMin * 60 : (limit ? Math.floor(limit * 60 / 2) : null);
            if (half) return [{ name: 'First half', sec: half }, { name: 'Half time', sec: BREAK_SEC, brk: true }, { name: 'Second half', sec: half }];
        }
        if (structure && structure !== 'single_continuous' && structure !== 'halves' && roundMin && rounds && rounds > 1) {
            var ph = [];
            for (var i = 1; i <= Math.min(rounds, 20); i++) ph.push({ name: 'Round ' + i, sec: roundMin * 60 });
            return ph;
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
        var teams = (game.teams || []).filter(function (t) { return t && t.id; }).map(function (t) { return { id: t.id, name: String(t.name || 'Team'), color: String(t.color || '') }; });
        if (!teams.length) teams = [{ id: 0, name: core.team_structure === 'free_for_all' ? 'Players' : 'Score', color: '' }];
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
        // Pools of lives.
        var pools = [];
        var formula = parseLivesFormula(core.lives_formula);
        if (core.lives_mode === 'team_pool') {
            teams.forEach(function (t) {
                if (formula !== null) pools.push({ key: 'team:' + t.id, label: t.name + ' lives', per: formula, initial: null });
                else if (posInt(core.lives_count)) pools.push({ key: 'team:' + t.id, label: t.name + ' lives', per: null, initial: posInt(core.lives_count) });
            });
        }
        roles.forEach(function (r) {
            if (posInt(r.lives_count)) pools.push({ key: 'role:' + r.id, label: r.name + ' lives', per: null, initial: posInt(r.lives_count) });
        });
        var refresh = null, rt = core.refresh_trigger, rv = posInt(core.refresh_value);
        if (rt === 'interval_minutes' && rv) refresh = { kind: 'interval', minutes: rv };
        else if (rt === 'every_n_points' && rv) refresh = { kind: 'points', points: rv };
        else if (rt === 'half_time') refresh = { kind: 'half_time' };
        var secretRange = parseSecretTiming(core.secret_timing);
        return {
            title: String(core.title || 'Game'),
            mode: mode || '',
            phases: phasesFor(core),
            respawn: respawnFor(core, game.modes, roles, mode || ''),
            teams: teams,
            extraButtons: extra,
            pools: pools,
            needsPlayers: formula !== null && core.lives_mode === 'team_pool',
            refresh: refresh,
            secret: secretRange ? { min: secretRange[0], max: secretRange[1] } : null,
            secretNote: core.secret_timing && !secretRange ? String(core.secret_timing) : '',
            timingNote: String(core.timing_note || ''),
            target: posInt(core.win_score_target),
            margin: posInt(core.win_margin),
            hasVouchers: true
        };
    }

    function poolInitial(pool, players) {
        if (pool.initial !== null) return pool.initial;
        return pool.per !== null && players > 0 ? pool.per * players : 0;
    }

    function initialState(config, now) {
        var scores = {}, vouchers = {};
        config.teams.forEach(function (t) { scores[t.id] = 0; vouchers[t.id] = 0; });
        var pools = {};
        config.pools.forEach(function (p) { pools[p.key] = poolInitial(p, 0); });
        return {
            v: VERSION,
            config: config,
            createdAt: now,
            started: false, running: false, finished: false,
            phase: 0, phaseMs: 0, lastAt: null, totalMs: 0,
            scores: scores, vouchers: vouchers, pools: pools, players: 0,
            counts: [], nextCount: 1,
            fired: {}, refreshN: 0, pointsFired: 0,
            secretNext: null, secretN: 0,
            winner: null
        };
    }

    function playedSoFar(state, now) {
        if (!state.running || state.lastAt === null) return state.totalMs;
        return state.totalMs + Math.max(0, now - state.lastAt);
    }

    /** Bring the clocks up to `now`: add the elapsed time, walking through phase ends (a break, then the next half). Returns the events passed. */
    function advance(state, now) {
        var events = [];
        if (!state.running || state.lastAt === null) return events;
        var cfg = state.config;
        var remaining = Math.max(0, now - state.lastAt);
        var at = state.lastAt;
        for (var guard = 0; guard < 64 && remaining > 0; guard++) {
            var ph = cfg.phases[state.phase];
            var left = ph.sec === null ? Infinity : ph.sec * 1000 - state.phaseMs;
            if (remaining < left) {
                state.phaseMs += remaining; if (!ph.brk) state.totalMs += remaining;
                at += remaining; remaining = 0;
                break;
            }
            // The phase ends inside this stretch.
            remaining -= left; at += left;
            state.phaseMs = ph.sec * 1000;
            if (!ph.brk) state.totalMs += left;
            var next = cfg.phases[state.phase + 1];
            if (next) {
                events.push({ kind: ph.brk ? 'break_over' : (next.brk ? 'half_time' : 'round_over'), phase: state.phase, at: at });
                state.phase += 1; state.phaseMs = 0;
            } else {
                events.push({ kind: 'time_up', phase: state.phase, at: at });
                state.running = false; state.lastAt = null;
                return events;
            }
        }
        state.lastAt = now;
        return events;
    }

    function activeCountDue(c, now) { return now >= c.at + c.sec * 1000; }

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

    function pushAlert(alerts, state, id, kind, text) {
        if (state.fired[id]) return;
        state.fired[id] = true;
        alerts.push({ id: id, kind: kind, text: text });
    }

    function drawGap(cfg, rand) {
        var span = cfg.secret.max - cfg.secret.min;
        return (cfg.secret.min + (typeof rand === 'function' ? rand() : Math.random()) * span) * 60000;
    }

    /**
     * Pure step of the run. Actions: start, pause, resume, score{team, delta}, pool{key, delta}, players{n}, count_start{id?, seconds?, label?},
     * count_cancel{id}, voucher{team, delta}, round_next, finish. Unknown or invalid actions return the state unchanged. `rand` is used by
     * `start` to draw the first secret hold.
     */
    function reduce(state, action, now, rand) {
        var s = copyState(state);
        if (!action || typeof action.type !== 'string') return state;
        var cfg = s.config;
        switch (action.type) {
            case 'start':
                if (s.started || s.finished) return state;
                s.started = true; s.running = true; s.lastAt = now;
                if (cfg.secret) s.secretNext = drawGap(cfg, rand);
                return s;
            case 'pause':
                if (!s.running) return state;
                advance(s, now);
                s.running = false; s.lastAt = null;
                return s;
            case 'resume':
                if (s.running || !s.started || s.finished) return state;
                var last = cfg.phases[s.phase];
                if (last.sec !== null && s.phaseMs >= last.sec * 1000 && !cfg.phases[s.phase + 1]) return state;   // time is up: nothing to resume
                s.running = true; s.lastAt = now;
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
                s.players = n;
                // The pools that depend on a headcount follow it until the first change is made to them.
                cfg.pools.forEach(function (p) { if (p.per !== null && !s.started) s.pools[p.key] = poolInitial(p, n); });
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
                s.counts.push({ id: id, at: now, sec: sec, label: String(action.label || '').slice(0, 40) });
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
            case 'round_next': {
                if (!s.started || s.finished || !cfg.phases[s.phase + 1]) return state;
                if (s.running) advance(s, now);
                s.phase += 1; s.phaseMs = 0;
                if (s.running) s.lastAt = now;
                return s;
            }
            case 'finish':
                if (s.finished) return state;
                if (s.running) advance(s, now);
                s.running = false; s.lastAt = null; s.finished = true; s.counts = [];
                return s;
        }
        return state;
    }

    /** Advance to `now`: the new state and the alerts that came due (each alert fires once; the state remembers it). */
    function tick(state, now, rand) {
        var s = copyState(state);
        var cfg = s.config;
        var alerts = [];
        var ev = advance(s, now);
        ev.forEach(function (e) {
            var name = cfg.phases[e.phase].name;
            if (e.kind === 'half_time') pushAlert(alerts, s, 'half_time:' + e.phase, 'half_time', 'Half time. Break is ' + Math.round(cfg.phases[e.phase + 1].sec / 60) + ' minutes.');
            else if (e.kind === 'break_over') pushAlert(alerts, s, 'break_over:' + e.phase, 'break_over', 'Break is over. ' + cfg.phases[e.phase + 1].name + ' starts now.');
            else if (e.kind === 'round_over') pushAlert(alerts, s, 'round_over:' + e.phase, 'round_over', name + ' is over.');
            else pushAlert(alerts, s, 'time_up', 'time_up', 'Time is up.');
            if (cfg.refresh && cfg.refresh.kind === 'half_time' && e.kind === 'half_time') pushAlert(alerts, s, 'refresh:half', 'refresh', 'Refresh everyone.');
        });
        // Counts.
        var keep = [];
        s.counts.forEach(function (c) {
            if (activeCountDue(c, now)) pushAlert(alerts, s, 'count:' + c.id, 'count', (c.label ? c.label + ': ' : '') + c.sec + ' count is done.');
            else keep.push(c);
        });
        s.counts = keep;
        // Refresh on the clock.
        var played = playedSoFar(s, now);
        if (cfg.refresh && cfg.refresh.kind === 'interval') {
            var due = Math.floor(played / (cfg.refresh.minutes * 60000));
            while (s.refreshN < due && s.refreshN < 100) {
                s.refreshN += 1;
                pushAlert(alerts, s, 'refresh:' + s.refreshN, 'refresh', 'Refresh everyone (' + (s.refreshN * cfg.refresh.minutes) + (s.refreshN * cfg.refresh.minutes === 1 ? ' minute' : ' minutes') + ').');
            }
        }
        if (cfg.refresh && cfg.refresh.kind === 'points') {
            var total = Object.keys(s.scores).reduce(function (a, k) { return a + s.scores[k]; }, 0);
            var duep = Math.floor(total / cfg.refresh.points);
            while (s.pointsFired < duep && s.pointsFired < 100) {
                s.pointsFired += 1;
                pushAlert(alerts, s, 'refresh_pts:' + s.pointsFired, 'refresh', 'Refresh everyone (' + (s.pointsFired * cfg.refresh.points) + ' points).');
            }
        }
        // Secret holds: drawn once at the start and again after each, uniformly inside the stated range, on game time.
        if (cfg.secret && s.running && s.secretNext !== null) {
            var guard = 0;
            while (played >= s.secretNext && guard++ < 50) {
                s.secretN += 1;
                pushAlert(alerts, s, 'secret:' + s.secretN, 'secret', 'Hold!');
                s.secretNext += drawGap(cfg, rand);
            }
        }
        if (s.winner !== null) pushAlert(alerts, s, 'target:' + s.winner, 'target', (cfg.teams.filter(function (t) { return String(t.id) === String(s.winner); })[0] || { name: 'A team' }).name + ' reached the target.');
        if (alerts.length > MAX_ALERTS) alerts.length = MAX_ALERTS;
        return { state: s, alerts: alerts };
    }

    /** Milliseconds left in the current phase, or null for an open-ended game; and the elapsed time of the game. */
    function clocks(state, now) {
        var ph = state.config.phases[state.phase];
        var ms = state.running && state.lastAt !== null ? Math.max(0, now - state.lastAt) : 0;
        // Display only: stop at the phase end (tick moves on).
        var inPhase = state.phaseMs + ms;
        var left = ph.sec === null ? null : Math.max(0, ph.sec * 1000 - inPhase);
        return { phaseName: ph.name, isBreak: !!ph.brk, leftMs: left, playedMs: playedSoFar(state, now), phaseIndex: state.phase, phaseCount: state.config.phases.length };
    }

    function countsLeft(state, now) {
        return state.counts.map(function (c) { return { id: c.id, label: c.label, sec: c.sec, leftMs: Math.max(0, c.at + c.sec * 1000 - now) }; });
    }

    function serialize(state) {
        var o = clone(Object.assign({}, state, { config: null }));
        delete o.config;
        o.gameKey = state.config.title + '|' + state.config.mode;
        return JSON.stringify(o);
    }

    /** The stored run, or null when it is unreadable, from another version, or from another game or mode. */
    function restore(json, config) {
        var o;
        try { o = JSON.parse(json); } catch (e) { return null; }
        if (!o || typeof o !== 'object' || o.v !== VERSION || o.gameKey !== config.title + '|' + config.mode) return null;
        var created = num(o.createdAt);
        var base = initialState(config, created !== null && created >= 0 ? created : 0);
        // Every field is checked for its type; one bad value must not make the page throw on every reload (review I4).
        ['started', 'running', 'finished'].forEach(function (k) { if (o[k] === true) base[k] = true; });
        ['phaseMs', 'totalMs'].forEach(function (k) { var n = num(o[k]); if (n !== null && n >= 0) base[k] = n; });
        var la = num(o.lastAt); if (la !== null) base.lastAt = la;
        var sn = num(o.secretNext); if (sn !== null) base.secretNext = sn;
        ['refreshN', 'pointsFired', 'secretN', 'players'].forEach(function (k) { var n = posInt(o[k]); if (n !== null) base[k] = n; });
        var nc = posInt(o.nextCount); if (nc !== null && nc >= 1) base.nextCount = nc;
        if (base.running && (!base.started || base.lastAt === null)) base.running = false;
        if (!base.running) base.lastAt = null;
        // Counters only for the teams and pools this config has, and only whole numbers.
        ['scores', 'vouchers', 'pools'].forEach(function (k) {
            if (o[k] && typeof o[k] === 'object') Object.keys(base[k]).forEach(function (id) { var n = posInt(o[k][id]); if (n !== null) base[k][id] = n; });
        });
        base.winner = winnerOf(config, o.winner);
        if (o.fired && typeof o.fired === 'object') Object.keys(o.fired).slice(0, 400).forEach(function (id) { if (o.fired[id] === true && /^[a-z_]+:?[0-9a-z]*$/.test(id)) base.fired[id] = true; });
        base.counts = cleanCounts(o.counts);
        if (!(Number.isInteger(o.phase) && o.phase >= 0 && o.phase < config.phases.length)) base.phase = 0; else base.phase = o.phase;
        return base;
    }

    /** The team id (as the config has it) a stored winner names, or null. */
    function winnerOf(config, v) {
        if (v === null || v === undefined || (typeof v !== 'string' && typeof v !== 'number')) return null;
        var t = config.teams.filter(function (x) { return String(x.id) === String(v); })[0];
        return t ? t.id : null;
    }

    /** Stored countdowns, each with a string id and label; an entry of the wrong shape is dropped. */
    function cleanCounts(list) {
        var out = [];
        (Array.isArray(list) ? list : []).slice(0, 20).forEach(function (c) {
            if (!c || typeof c !== 'object' || num(c.at) === null || posInt(c.sec) === null || (typeof c.id !== 'string' && typeof c.id !== 'number')) return;
            out.push({ id: String(c.id), at: c.at, sec: c.sec, label: typeof c.label === 'string' ? c.label.slice(0, 40) : '' });
        });
        return out;
    }

    var COUNTER_KEYS = ['scores', 'vouchers', 'pools', 'players', 'winner', 'counts', 'nextCount'];

    /** The part of the state "Undo" reverses (what people typed in), as a string; the clocks and the alerts that fired are not in it. */
    function countersOf(state) {
        var o = {};
        COUNTER_KEYS.forEach(function (k) { o[k] = state[k]; });
        return JSON.stringify(o);
    }

    /**
     * The state with its counters put back from a `countersOf` string. Clocks, phase, running, fired alerts and their counters are the
     * current ones: undoing a score must not re-fire a refresh alert or turn a pause into played time (review I3). A countdown that has
     * already fired is not revived, and a finished game keeps its (cleared) countdowns.
     */
    function undoTo(state, json) {
        var o;
        try { o = JSON.parse(json); } catch (e) { return state; }
        if (!o || typeof o !== 'object') return state;
        var s = copyState(state);
        ['scores', 'vouchers', 'pools'].forEach(function (k) {
            if (o[k] && typeof o[k] === 'object') Object.keys(s[k]).forEach(function (id) { var n = posInt(o[k][id]); if (n !== null) s[k][id] = n; });
        });
        var pl = posInt(o.players); if (pl !== null) s.players = pl;
        s.winner = winnerOf(s.config, o.winner);
        var nc = posInt(o.nextCount); if (nc !== null && nc > s.nextCount) s.nextCount = nc;
        if (!s.finished) s.counts = cleanCounts(o.counts).filter(function (c) { return !s.fired['count:' + c.id]; });
        return s;
    }

    function formatClock(ms) {
        var s = Math.max(0, Math.ceil(ms / 1000));
        var m = Math.floor(s / 60), r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    return {
        VERSION: VERSION, configFrom: configFrom, initialState: initialState, reduce: reduce, tick: tick, clocks: clocks, countsLeft: countsLeft,
        serialize: serialize, restore: restore, countersOf: countersOf, undoTo: undoTo, formatClock: formatClock, parseSecretTiming: parseSecretTiming, parseLivesFormula: parseLivesFormula,
        poolInitial: poolInitial
    };
}));
