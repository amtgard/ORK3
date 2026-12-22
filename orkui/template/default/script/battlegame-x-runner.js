/*
 * CA-04 game runner, the phone UI. Draws the state of BglRunnerCore (battlegame-x-runner-core.js) and feeds it taps and ticks.
 *
 * The run lives in this browser only: localStorage['bgl-run:<game id>:<mode>'], saved when something changes (an action, a phase change, an alert), not on idle ticks. Nothing is sent to the server
 * unless the person presses "Log this play" at the end (the library's own play_log). Every string from the server goes in with
 * textContent. Big targets (56px), a 300 ms guard on every button so a double tap counts once, the screen is kept awake while a game
 * runs, alerts are shown, beeped (Web Audio) and buzzed (vibrate).
 */
(function () {
    'use strict';
    var Core = window.BglRunnerCore;
    var cfg = window.BglRun || {};
    var host = document.getElementById('bgx-run');
    if (!Core || !host || !cfg.game) return;

    var config = Core.configFrom(cfg.game, cfg.mode || '');
    var GID = String(cfg.gameId);
    var KEY = 'bgl-run:' + GID + ':' + (cfg.mode || 'any');   // the mode is in the key: another mode is another run, never an overwrite
    var KEY_PREFIX = 'bgl-run:' + GID + ':';
    var LAST_KEY = 'bgl-run-last:' + GID;
    var OWNER_KEY = 'bgl-run-owner:' + GID;
    var tabId = Math.random().toString(36).slice(2);
    var state = null, alerts = [], wake = null, wakeFailed = false, audio = null, timer = null, lastSaved = '';
    var conflict = null;     // another mode of this game is mid-run: nothing is saved until the reeve chooses
    var owner = true;        // this tab sounds the alerts (one tab per run)
    var refOpen = false;

    function h(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    // The last tap of each button, by key: the screen is redrawn after every tap, so the guard cannot live on the button itself.
    var lastTap = {};
    function btn(cls, text, fn, key) {
        var b = h('button', 'bgl-btn bgx-big ' + (cls || ''), text);
        b.type = 'button';
        var id = key || text;
        b.setAttribute('data-key', id);
        b.addEventListener('click', function (e) {
            var t = Date.now();
            if (lastTap[id] !== undefined && t - lastTap[id] < 300) { e.preventDefault(); return; }   // a double tap counts once
            lastTap[id] = t;
            unlockAudio();
            checkOwner(true);   // the tab that is being used is the one that sounds the alerts
            fn(e);
        });
        return b;
    }
    function now() { return Date.now(); }
    function plural(n, word) { return n === 1 ? 'a ' + word : n + ' ' + word + 's'; }

    // ------------------------------------------------------------------ storage

    function modeName(mode) { return mode && cfg.modes && cfg.modes[mode] ? cfg.modes[mode] : (mode ? mode : 'any mode'); }

    function load() {
        try {
            var raw = window.localStorage.getItem(KEY);
            var s = raw ? Core.restore(raw, config) : null;
            if (s) return s;
            // Not this mode's run: is another mode of this game mid-run? Then ask before starting a second one.
            for (var i = 0; i < window.localStorage.length; i++) {
                var k = window.localStorage.key(i);
                if (!k || k === KEY || k.indexOf(KEY_PREFIX) !== 0) continue;
                var p = Core.peek(window.localStorage.getItem(k));
                if (p && p.started && !p.finished) { conflict = { mode: p.mode }; break; }
            }
        } catch (e) { /* unreadable storage: start fresh */ }
        return Core.initialState(config, now());
    }
    function save() {
        if (conflict) return;
        var out;
        try { out = Core.serialize(state); } catch (e) { return; }
        if (out === lastSaved) return;
        lastSaved = out;
        try { window.localStorage.setItem(KEY, out); } catch (e) { /* private mode: the run still works, it just is not kept */ }
    }
    function forgetRun() {
        try { window.localStorage.removeItem(KEY); } catch (e) { /* ignore */ }
        lastSaved = '';
    }
    function lastResult() {
        try { return Core.cleanResult(JSON.parse(window.localStorage.getItem(LAST_KEY))); } catch (e) { return null; }
    }
    function keepResult() {
        try { window.localStorage.setItem(LAST_KEY, JSON.stringify(Core.resultOf(state, now()))); } catch (e) { /* ignore */ }
    }

    // One tab sounds the alerts: the visible or last acting one holds a claim with a heartbeat, the others only draw.
    function checkOwner(force) {
        try {
            var entry = null;
            try { entry = JSON.parse(window.localStorage.getItem(OWNER_KEY)); } catch (e) { entry = null; }
            var vis = document.visibilityState === 'visible';
            var el = Core.electOwner(entry, tabId, now(), vis);
            if (el.claim || force) window.localStorage.setItem(OWNER_KEY, JSON.stringify({ id: tabId, t: now(), vis: vis }));
            owner = force ? true : el.own;
        } catch (e) { owner = true; }
    }

    // ------------------------------------------------------------------ actions, alerts, sound

    function dispatch(action) {
        var next = Core.reduce(state, action, now(), Math.random);
        if (next === state) return;
        state = next;
        if (action.type === 'start' || action.type === 'resume') keepAwake();
        if (action.type === 'finish') { releaseWake(); keepResult(); }
        afterChange();
    }
    function undo() {
        // Counters only: the clocks, the running flag and the alerts that already fired stay as they are (review I3).
        var next = Core.undoLast(state, now());
        if (next === state) return;
        state = next;
        afterChange();
    }
    function afterChange() { save(); render(); }

    function unlockAudio() {
        if (!(window.AudioContext || window.webkitAudioContext)) return;
        if (!audio) { try { audio = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { audio = null; } }
        if (audio && audio.state === 'suspended') { try { audio.resume(); } catch (e) { /* ignore */ } }
        renderNotices();
    }
    function beep(kind) {
        if (!audio) return;
        try {
            if (audio.state === 'suspended') audio.resume();
            var long = kind === 'time_up' || kind === 'secret' || kind === 'target';
            [0, 0.22, 0.44].slice(0, long ? 3 : 2).forEach(function (d) {
                var o = audio.createOscillator(), g = audio.createGain();
                o.type = 'square'; o.frequency.value = kind === 'secret' ? 520 : (kind === 'wave' ? 660 : 880);
                g.gain.setValueAtTime(0.0001, audio.currentTime + d);
                g.gain.exponentialRampToValueAtTime(0.25, audio.currentTime + d + 0.02);
                g.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + d + 0.18);
                o.connect(g); g.connect(audio.destination);
                o.start(audio.currentTime + d); o.stop(audio.currentTime + d + 0.2);
            });
        } catch (e) { /* no sound is not an error */ }
    }
    function raise(list) {
        list.forEach(function (a) {
            // An alert that comes late (a locked screen, a background tab) says how late, so a missed refresh is not mistaken for a called one.
            alerts.push({ id: a.id, kind: a.kind, text: a.text + Core.lateNote(a, now()) });
            beep(a.kind);
            if (window.navigator && navigator.vibrate) { try { navigator.vibrate(a.kind === 'secret' ? [400, 150, 400] : [250, 120, 250]); } catch (e) { /* ignore */ } }
        });
        if (list.length) renderAlerts();
    }

    function keepAwake() {
        if (!(navigator.wakeLock && navigator.wakeLock.request)) { wakeFailed = true; renderNotices(); return; }
        if (wake) return;
        navigator.wakeLock.request('screen').then(function (l) {
            wake = l; wakeFailed = false;
            l.addEventListener('release', function () { wake = null; });
            renderNotices();
        }).catch(function () { wake = null; wakeFailed = true; renderNotices(); });
    }
    // The screen is kept on through a hold too (a long safety hold is when the phone must not lock); only a finished run lets it go.
    function releaseWake() { if (wake) { try { wake.release(); } catch (e) { /* ignore */ } wake = null; } }
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible' && state && state.started && !state.finished) { keepAwake(); step(); }
    });

    // ------------------------------------------------------------------ drawing

    var alertBox = h('div', 'bgx-alerts');
    alertBox.setAttribute('role', 'alert');
    var noticeBox = h('div', 'bgx-notices');
    var body = h('div', 'bgx-body');
    var clockNodes = {};
    var noticeKey = '';

    function renderAlerts() {
        alertBox.textContent = '';
        alerts.slice(-4).forEach(function (a) {
            var box = h('div', 'bgx-alert bgx-alert-' + a.kind);
            box.appendChild(h('p', 'bgx-alert-text', a.text));
            box.appendChild(btn('bgl-btn-primary', 'OK', function () {
                alerts = alerts.filter(function (x) { return x !== a; });
                renderAlerts();
            }));
            alertBox.appendChild(box);
        });
    }

    // Two warnings for a run that is going: the sound is off until a tap (the browser requires one), and the screen may lock.
    function renderNotices() {
        var running = state && state.started && !state.finished;
        var needSound = !!running && (!audio || audio.state === 'suspended') && !!(window.AudioContext || window.webkitAudioContext);
        var needWake = !!running && (wakeFailed || !(navigator.wakeLock && navigator.wakeLock.request));
        var key = (needSound ? 's' : '-') + (needWake ? 'w' : '-');
        if (key === noticeKey) return;
        noticeKey = key;
        noticeBox.textContent = '';
        if (needSound) {
            var b = h('button', 'bgl-btn bgl-btn-primary bgx-sound', 'Tap to turn sound on');
            b.type = 'button';
            b.addEventListener('click', unlockAudio);
            noticeBox.appendChild(b);
        }
        if (needWake) noticeBox.appendChild(h('p', 'bgx-muted bgx-wake', 'Keep this screen on: alerts cannot sound while the phone is locked.'));
    }

    // The mode form changes the run's mode: not while a game is on (it would be another run).
    function lockModeForm() {
        var f = document.getElementById('bgx-modeform');
        if (!f || !state) return;
        var lock = state.started && !state.finished;
        Array.prototype.forEach.call(f.querySelectorAll('select,button'), function (el) { el.disabled = lock; });
        var n = document.getElementById('bgx-modelock');
        if (n) n.hidden = !lock;
    }

    function teamChip(t) {
        var c = h('span', 'bgx-team-name', t.name);
        if (t.color) c.setAttribute('data-color', t.color);
        return c;
    }

    function numberInput(id, value, max, onChange, label) {
        var inp = document.createElement('input');
        inp.type = 'number'; inp.id = id; inp.min = '0'; inp.max = String(max); inp.inputMode = 'numeric'; inp.className = 'bgx-input';
        inp.value = value ? String(value) : '';
        if (label) inp.setAttribute('aria-label', label);
        inp.addEventListener('change', function () { onChange(inp.value); });
        return inp;
    }

    function drawConflict(root) {
        var box = h('section', 'bgx-box bgx-conflict');
        box.appendChild(h('h2', '', 'A game is already running'));
        box.appendChild(h('p', '', 'A game is already running as ' + modeName(conflict.mode) + '. Open it to carry on, or start a new run in this mode.'));
        var row = h('div', 'bgx-row');
        row.appendChild(btn('bgl-btn-primary', 'Open it', function () {
            try {
                var u = new URL(window.location.href);
                if (conflict.mode) u.searchParams.set('mode', conflict.mode); else u.searchParams.delete('mode');
                window.location.href = u.toString();
            } catch (e) { /* ignore */ }
        }));
        row.appendChild(btn('', 'Start a new run', function () { conflict = null; render(); }));
        box.appendChild(row);
        root.appendChild(box);
    }

    function respawnFact() {
        var r = config.respawn, bits = [];
        if (r.kind === 'wave') r.waves.forEach(function (w) { bits.push((w.label ? w.label + ': ' : '') + 'everyone back in a wave every ' + w.seconds + ' seconds'); });
        else if (r.seconds !== null) bits.push('Respawn ' + r.seconds + (r.max ? ' to ' + r.max : '') + ' count');
        r.byTeam.forEach(function (t) { bits.push(t.name + ' ' + t.seconds + ' count'); });
        return bits;
    }
    function refreshFact() {
        var f = config.refresh;
        if (!f) return null;
        var who = f.scope === 'scoring_team' ? ' (the scoring team)' : f.scope === 'losing_team' ? ' (the losing team)' : f.scope === 'per_team_threshold' ? ' (each team at its own count)' : '';
        if (f.kind === 'interval') return 'Refresh every ' + plural(f.minutes, 'minute');
        if (f.kind === 'points') return f.each ? 'Refresh after each point' + who : 'Refresh every ' + plural(f.points, 'point') + who;
        return 'Refresh at half time';
    }

    function drawSetup(root) {
        if (conflict) { drawConflict(root); return; }
        var box = h('section', 'bgx-box');
        box.appendChild(h('h2', '', 'Ready to run'));
        var last = lastResult();
        if (last) {
            var lb = h('div', 'bgx-last');
            lb.appendChild(h('p', 'bgx-last-title', 'Last result'));
            lb.appendChild(h('p', 'bgx-muted', last.teams.map(function (t) { return t.name + ' ' + t.score; }).join(', ') + ' \u00b7 played ' + Core.formatClock(last.playedMs) + ' \u00b7 ' + new Date(last.at).toLocaleString()));
            box.appendChild(lb);
        }
        if (config.needsPlayers) {
            var n = config.teams.length;
            var lab = h('label', 'bgx-label', n > 1 ? 'Total players (split across ' + n + ' teams)' : 'How many players?');
            lab.setAttribute('for', 'bgx-players');
            box.appendChild(lab);
            box.appendChild(numberInput('bgx-players', state.players, 2000, function (v) { dispatch({ type: 'players', n: v }); }));
            if (n > 1) {
                var d = h('details', 'bgx-uneven');
                d.appendChild(h('summary', 'bgx-sum', 'Teams uneven? Set the players on each team'));
                config.teams.forEach(function (t) {
                    var l2 = h('label', 'bgx-label', 'Players on ' + t.name);
                    l2.setAttribute('for', 'bgx-players-' + t.id);
                    d.appendChild(l2);
                    var cur = state.playersBy[t.id] || '';
                    d.appendChild(numberInput('bgx-players-' + t.id, cur, 2000, function (v) { dispatch({ type: 'players', team: t.id, n: v }); }));
                });
                if (Object.keys(state.playersBy).length) d.open = true;
                box.appendChild(d);
            }
        }
        if (config.phases.some(function (p) { return p.brk; })) {
            var bl = h('label', 'bgx-label', 'Break length in minutes (0 to 15)');
            bl.setAttribute('for', 'bgx-break');
            box.appendChild(bl);
            var bi = numberInput('bgx-break', state.breakSec / 60, 15, function (v) { dispatch({ type: 'break_len', sec: Math.round((parseFloat(v) || 0) * 60) }); }, 'Break length in minutes');
            bi.value = String(Math.round(state.breakSec / 60 * 10) / 10);
            bi.step = '0.5';
            box.appendChild(bi);
        }
        if (config.phases.length > 1 || config.phases.some(function (p) { return p.open; })) {
            var al = h('label', 'bgx-check');
            var cb = document.createElement('input'); cb.type = 'checkbox'; cb.checked = state.auto;
            cb.addEventListener('change', function () { dispatch({ type: 'auto', on: cb.checked }); });
            al.appendChild(cb);
            al.appendChild(h('span', '', 'Auto-continue rounds (do not stop between rounds)'));
            box.appendChild(al);
        }
        var facts = [];
        var cl = state.config.phases;
        if (cl.length === 1 && cl[0].open) facts.push('Rounds with a "Next round" button' + (cl[0].sec ? ', ' + Math.round(cl[0].sec / 60) + (cl[0].sec === 60 ? ' minute' : ' minutes') + ' each' : ''));
        else if (cl.length === 1 && cl[0].sec) facts.push('Time limit ' + Math.round(cl[0].sec / 60) + ' minutes');
        else if (cl.length > 1) facts.push(cl.filter(function (p) { return !p.brk; }).length + ' ' + (cl.some(function (p) { return p.brk; }) ? 'halves with a break' : 'rounds' + (cl[0].sec ? ' of ' + Math.round(cl[0].sec / 60) + (cl[0].sec === 60 ? ' minute' : ' minutes') : '')));
        respawnFact().forEach(function (f) { facts.push(f); });
        var rf = refreshFact(); if (rf) facts.push(rf);
        if (config.target !== null) facts.push('First to ' + config.target + (config.margin ? ', win by ' + config.margin : ''));
        if (config.secret) facts.push('Secret holds every ' + config.secret.min + ' to ' + config.secret.max + ' minutes (shown only here)');
        var ul = h('ul', 'bgx-facts');
        facts.forEach(function (f) { ul.appendChild(h('li', '', f)); });
        box.appendChild(ul);
        if (config.secretNote) box.appendChild(h('p', 'bgx-muted', 'Timing: ' + config.secretNote));
        if (config.timingNote) box.appendChild(h('p', 'bgx-muted', config.timingNote));
        box.appendChild(btn('bgl-btn-primary bgx-start', 'Start the game', function () { dispatch({ type: 'start' }); }));
        root.appendChild(box);
    }

    function drawClock(root) {
        var box = h('section', 'bgx-box bgx-clock');
        var c = Core.clocks(state, now());
        var cur = state.config.phases[state.phase], nextPh = state.config.phases[state.phase + 1];
        var timeUp = !state.running && !c.ready && c.leftMs === 0 && !nextPh && !cur.open;
        var held = !state.running && state.started && !state.finished && !c.ready && !timeUp;
        if (held) {
            var hb = h('p', 'bgx-holdbanner', 'HOLD');
            hb.setAttribute('role', 'status');
            box.appendChild(hb);
        }
        clockNodes.phase = h('p', 'bgx-phase');
        clockNodes.time = h('p', 'bgx-time');
        clockNodes.time.setAttribute('aria-live', 'off');
        clockNodes.played = h('p', 'bgx-muted');
        box.appendChild(clockNodes.phase); box.appendChild(clockNodes.time); box.appendChild(clockNodes.played);
        clockNodes.waves = [];
        config.respawn.waves.forEach(function (w) {
            var p = h('p', 'bgx-wave');
            clockNodes.waves.push({ key: w.key, label: w.label, node: p });
            box.appendChild(p);
        });
        if (config.stages) {
            var st = h('div', 'bgx-stage');
            st.appendChild(h('p', 'bgx-stage-title', 'Stage ' + state.stage + ' of ' + config.stages));
            var labels = config.stageLabels[state.stage];
            if (labels && labels.length) st.appendChild(h('p', 'bgx-muted', labels.join(', ')));
            var sr = h('div', 'bgx-row');
            if (state.stage > 1) sr.appendChild(btn('', 'Back a stage', function () { dispatch({ type: 'stage', delta: -1 }); }));
            if (state.stage < config.stages) sr.appendChild(btn('bgl-btn-primary', 'Next stage', function () { dispatch({ type: 'stage', delta: 1 }); }));
            st.appendChild(sr);
            box.appendChild(st);
        }
        var row = h('div', 'bgx-row');
        if (state.running) row.appendChild(btn('bgx-holdbtn', 'Hold', function () { dispatch({ type: 'pause' }); }));
        else if (c.ready) row.appendChild(btn('bgl-btn-primary bgx-layon', c.phaseName + ' ready: Lay on', function () { dispatch({ type: 'resume' }); }, 'layon'));
        else if (held) row.appendChild(btn('bgl-btn-primary bgx-layon', 'Lay on', function () { dispatch({ type: 'resume' }); }, 'layon'));
        else if (timeUp) row.appendChild(h('p', 'bgx-target', 'Time is up.'));
        if (state.started && !state.finished && !c.ready && (nextPh || cur.open)) {
            var nl = cur.brk ? 'Start ' + nextPh.name + ' now' : (nextPh && nextPh.brk ? 'End the half' : 'Next round');
            row.appendChild(btn('', nl, function () { dispatch({ type: 'round_next' }); }, 'next'));
        }
        if (state.started && !state.finished && cur.brk) row.appendChild(btn('', '+1 min', function () { dispatch({ type: 'break_extend', sec: 60 }); }, 'breakplus'));
        box.appendChild(row);
        root.appendChild(box);
        updateClocks();
    }

    function updateClocks() {
        if (!clockNodes.time || !state) return;
        var c = Core.clocks(state, now());
        clockNodes.phase.textContent = c.phaseName + (c.phaseCount > 1 ? ' (' + (c.phaseIndex + 1) + ' of ' + c.phaseCount + ')' : '') + (!state.running && state.started && !state.finished && !c.ready ? ' (held)' : '');
        clockNodes.time.textContent = c.leftMs === null ? Core.formatClock(c.playedMs) : Core.formatClock(c.leftMs);
        clockNodes.played.textContent = c.leftMs === null ? 'Played so far' : 'Played ' + Core.formatClock(c.playedMs);
        if (clockNodes.waves && clockNodes.waves.length) {
            var wl = Core.waveLeft(state, now());
            clockNodes.waves.forEach(function (w, i) {
                if (wl[i]) w.node.textContent = (w.label ? w.label + ': wave' : 'Wave') + ' in ' + Core.formatClock(wl[i].leftMs);
            });
        }
        var counts = Core.countsLeft(state, now());
        counts.forEach(function (k) {
            var n = document.getElementById('bgx-count-' + k.id);
            if (n) n.textContent = Core.formatClock(k.leftMs);
        });
    }

    // The card's front as plain text (from the server): objective, teams, lives, respawn, refresh, win, restrictions, places, chants.
    var REF_LABELS = { objective: 'Objective', teams: 'Teams', lives: 'Lives', respawn: 'Respawn', refresh: 'Refresh', win: 'Winning', restrictions: 'Restrictions', ends: 'Ends when', safety: 'Safety', zones: 'Places', chants: 'Chants' };
    function refLines(v) {
        if (v === null || v === undefined || v === '') return [];
        if (typeof v === 'string' || typeof v === 'number') return [String(v)];
        if (Array.isArray(v)) {
            var out = [];
            v.forEach(function (x) { refLines(x).forEach(function (l) { out.push(l); }); });
            return out;
        }
        if (typeof v === 'object') {
            var nm = v.name ? String(v.name) + (v.color_label ? ' (' + v.color_label + ')' : '') : '';
            var rest = v.note ? String(v.note) : (v.text ? String(v.text) : '');
            if (nm || rest) return [nm && rest ? nm + ': ' + rest : (nm || rest)];
        }
        return [];
    }
    function drawRef(root) {
        var ref = cfg.ref;
        if (!ref || typeof ref !== 'object') return;
        var rows = [];
        Object.keys(ref).forEach(function (k) {
            if (k === 'title') return;
            var lines = refLines(ref[k]);
            if (lines.length) rows.push([REF_LABELS[k] || (k.charAt(0).toUpperCase() + k.slice(1).replace(/_/g, ' ')), lines]);
        });
        if (!rows.length) return;
        var d = h('details', 'bgx-box bgx-ref');
        d.open = refOpen;
        d.addEventListener('toggle', function () { refOpen = d.open; });
        d.appendChild(h('summary', 'bgx-sum', 'Quick reference'));
        var dl = h('dl', 'bgx-ref-list');
        rows.forEach(function (r) {
            dl.appendChild(h('dt', '', r[0]));
            var dd = h('dd');
            r[1].forEach(function (l) { dd.appendChild(h('p', 'bgx-ref-line', l)); });
            dl.appendChild(dd);
        });
        d.appendChild(dl);
        root.appendChild(d);
    }

    function drawScores(root) {
        var box = h('section', 'bgx-box');
        box.appendChild(h('h2', '', 'Score'));
        var grid = h('div', 'bgx-teams');
        config.teams.forEach(function (t) {
            var col = h('div', 'bgx-team');
            col.appendChild(teamChip(t));
            var sc = h('p', 'bgx-score', String(state.scores[t.id]));
            if (state.winner !== null && String(state.winner) === String(t.id)) sc.classList.add('bgx-winning');
            col.appendChild(sc);
            col.appendChild(btn('bgl-btn-primary', '+1', function () { dispatch({ type: 'score', team: t.id, delta: 1 }); }, 'score:' + t.id + ':1'));
            config.extraButtons.forEach(function (x) {
                col.appendChild(btn('', (x.delta > 0 ? '+' : '') + x.delta + ' ' + x.label, function () { dispatch({ type: 'score', team: t.id, delta: x.delta }); }, 'score:' + t.id + ':' + x.delta + x.label));
            });
            col.appendChild(btn('bgx-minus', '\u22121', function () { dispatch({ type: 'score', team: t.id, delta: -1 }); }, 'score:' + t.id + ':-1'));
            grid.appendChild(col);
        });
        box.appendChild(grid);
        if (state.winner !== null) {
            var t = config.teams.filter(function (x) { return String(x.id) === String(state.winner); })[0];
            box.appendChild(h('p', 'bgx-target', (t ? t.name : 'A team') + ' has reached the target.'));
        }
        root.appendChild(box);
    }

    function drawRoundsWon(root) {
        if (!config.showRoundsWon) return;
        var box = h('section', 'bgx-box');
        box.appendChild(h('h2', '', 'Rounds won'));
        config.teams.forEach(function (t) {
            var row = h('div', 'bgx-pool');
            row.appendChild(teamChip(t));
            row.appendChild(h('span', 'bgx-pool-n', String(state.roundsWon[t.id])));
            var b = h('div', 'bgx-row');
            b.appendChild(btn('bgx-minus', '\u22121', function () { dispatch({ type: 'rounds_won', team: t.id, delta: -1 }); }, 'rw:' + t.id + ':-1'));
            b.appendChild(btn('bgl-btn-primary', '+1', function () { dispatch({ type: 'rounds_won', team: t.id, delta: 1 }); }, 'rw:' + t.id + ':1'));
            row.appendChild(b);
            box.appendChild(row);
        });
        root.appendChild(box);
    }

    function drawCounts(root) {
        var box = h('section', 'bgx-box');
        box.appendChild(h('h2', '', 'Counts'));
        var row = h('div', 'bgx-row');
        var used = {};
        var r = config.respawn;
        if (r.kind === 'count' && r.seconds !== null) {
            row.appendChild(btn('bgl-btn-primary', 'Start a ' + r.seconds + ' count', function () { dispatch({ type: 'count_start' }); }));
            used[r.seconds] = true;
            if (r.max) {
                row.appendChild(btn('bgl-btn-primary', 'Start a ' + r.max + ' count', function () { dispatch({ type: 'count_start', seconds: r.max }); }));
                used[r.max] = true;
            }
        }
        r.byTeam.forEach(function (t) {
            row.appendChild(btn('', t.name + ': ' + t.seconds + ' count', function () { dispatch({ type: 'count_start', seconds: t.seconds, label: t.name }); }, 'count:team:' + t.id));
            used[t.seconds] = true;
        });
        r.byRole.forEach(function (ro) {
            row.appendChild(btn('', ro.name + ': ' + ro.seconds + ' count', function () { dispatch({ type: 'count_start', seconds: ro.seconds, label: ro.name }); }));
            used[ro.seconds] = true;
        });
        [30, 60].forEach(function (sec) {
            if (!used[sec]) row.appendChild(btn('', sec + ' count', function () { dispatch({ type: 'count_start', seconds: sec }); }));
        });
        if (r.kind === 'wave') box.appendChild(h('p', 'bgx-muted', 'This game respawns in waves: the dead come back together at each wave alert. The buttons below are for a count of your own.'));
        box.appendChild(row);
        var list = h('ul', 'bgx-counts');
        Core.countsLeft(state, now()).forEach(function (k) {
            var li = h('li', 'bgx-count');
            li.appendChild(h('span', 'bgx-count-time', Core.formatClock(k.leftMs)));
            li.lastChild.id = 'bgx-count-' + k.id;
            li.appendChild(h('span', 'bgx-muted', (k.label || (k.sec + ' count')) + (k.frozen && state.started ? ' (held)' : '')));
            li.appendChild(btn('bgx-minus', 'Cancel', function () { dispatch({ type: 'count_cancel', id: k.id }); }));
            list.appendChild(li);
        });
        box.appendChild(list);
        root.appendChild(box);
    }

    function drawPools(root) {
        if (!config.pools.length) return;
        var box = h('section', 'bgx-box');
        box.appendChild(h('h2', '', 'Lives'));
        config.pools.forEach(function (p) {
            var row = h('div', 'bgx-pool');
            row.appendChild(h('span', 'bgx-pool-label', p.label));
            row.appendChild(h('span', 'bgx-pool-n', String(state.pools[p.key])));
            var b = h('div', 'bgx-row');
            [[-1, '\u22121'], [1, '+1'], [-4, '\u22124']].forEach(function (d) {
                b.appendChild(btn(d[0] < 0 ? 'bgx-minus' : '', d[1], function () { dispatch({ type: 'pool', key: p.key, delta: d[0] }); }, 'pool:' + p.key + ':' + d[0]));
            });
            row.appendChild(b);
            box.appendChild(row);
        });
        root.appendChild(box);
    }

    function drawVouchers(root) {
        var d = h('details', 'bgx-box');
        d.appendChild(h('summary', 'bgx-sum', 'Vouchers'));
        config.teams.forEach(function (t) {
            var row = h('div', 'bgx-pool');
            row.appendChild(teamChip(t));
            row.appendChild(h('span', 'bgx-pool-n', String(state.vouchers[t.id])));
            var b = h('div', 'bgx-row');
            b.appendChild(btn('bgx-minus', '\u22121', function () { dispatch({ type: 'voucher', team: t.id, delta: -1 }); }, 'voucher:' + t.id + ':-1'));
            b.appendChild(btn('', '+1', function () { dispatch({ type: 'voucher', team: t.id, delta: 1 }); }, 'voucher:' + t.id + ':1'));
            row.appendChild(b);
            d.appendChild(row);
        });
        root.appendChild(d);
    }

    function drawFooter(root) {
        var row = h('div', 'bgx-row bgx-footer');
        var label = Core.undoLabel(state);
        var u = btn('', label ? 'Undo: ' + label : 'Undo last', undo, 'undo');
        u.disabled = !label;
        row.appendChild(u);
        row.appendChild(btn('bgx-danger', 'Finish', function () {
            if (!window.orkConfirm) { dispatch({ type: 'finish' }); return; }
            window.orkConfirm({ title: 'Finish the game?', body: 'The clocks stop and the result is shown.', confirmLabel: 'Finish' }).then(function (ok) { if (ok) dispatch({ type: 'finish' }); });
        }));
        root.appendChild(row);
    }

    function startOver() {
        forgetRun();
        alerts = [];
        state = Core.initialState(config, now());
        afterChange();
        renderAlerts();
    }

    function drawFinished(root) {
        var box = h('section', 'bgx-box');
        box.appendChild(h('h2', '', 'Final'));
        var best = -1, tie = false, name = '';
        config.teams.forEach(function (t) {
            var sc = state.scores[t.id];
            var line = h('p', 'bgx-final-line');
            line.appendChild(teamChip(t));
            line.appendChild(h('span', 'bgx-score', String(sc)));
            box.appendChild(line);
            if (sc > best) { best = sc; tie = false; name = t.name; } else if (sc === best) tie = true;
        });
        if (config.teams.length > 1) box.appendChild(h('p', 'bgx-target', tie ? 'A tie.' : name + ' leads.'));
        if (config.showRoundsWon) box.appendChild(h('p', 'bgx-muted', 'Rounds won: ' + config.teams.map(function (t) { return t.name + ' ' + state.roundsWon[t.id]; }).join(', ')));
        var c = Core.clocks(state, now());
        box.appendChild(h('p', 'bgx-muted', 'Played ' + Core.formatClock(c.playedMs)));
        root.appendChild(box);
        drawLog(root, c.playedMs);
        var row = h('div', 'bgx-row bgx-footer');
        row.appendChild(btn('', 'Run it again', function () {
            if (!window.orkConfirm) { startOver(); return; }
            window.orkConfirm({ title: 'Start a new run?', body: 'This result will be cleared.', confirmLabel: 'Start a new run' }).then(function (ok) { if (ok) startOver(); });
        }));
        root.appendChild(row);
    }

    // "Log this play": the library's own play_log, only for someone who may log at a park (play_parks answers that).
    function drawLog(root, playedMs) {
        if (!cfg.csrf) return;
        var box = h('section', 'bgx-box bgx-log');
        box.hidden = true;
        root.appendChild(box);
        function post(action, fields) {
            var fd = new FormData();
            Object.keys(fields).forEach(function (k) { if (fields[k] !== '' && fields[k] !== null && fields[k] !== undefined) fd.append(k, fields[k]); });
            return fetch(cfg.uir + 'BattleGameAjax/' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf } }).then(function (r) { return r.json(); });
        }
        post('play_parks', {}).then(function (r) {
            if (!r || r.status !== 0 || !(r.parks || []).length) return;
            box.hidden = false;
            box.appendChild(h('h2', '', 'Log this play'));
            var sel = document.createElement('select'); sel.className = 'bgx-input'; sel.setAttribute('aria-label', 'Park');
            r.parks.forEach(function (p) { var o = document.createElement('option'); o.value = String(p.id); o.textContent = p.name; sel.appendChild(o); });
            var day = document.createElement('input'); day.type = 'date'; day.className = 'bgx-input'; day.setAttribute('aria-label', 'Day');
            day.value = cfg.today || ''; day.max = cfg.today || '';
            var cnt = document.createElement('input'); cnt.type = 'number'; cnt.min = '1'; cnt.max = '2000'; cnt.inputMode = 'numeric'; cnt.className = 'bgx-input';
            cnt.setAttribute('aria-label', 'Players'); cnt.placeholder = 'Players (optional)'; if (state.players) cnt.value = String(state.players);
            var msg = h('p', 'bgx-muted'); msg.setAttribute('role', 'status');
            var after = h('div', 'bgx-after');
            var undoBtn = null;
            var go = btn('bgl-btn-primary', 'We played this', function () {
                go.disabled = true;
                var f = { id: cfg.gameId, park_id: sel.value, date: day.value, count: cnt.value };
                if (cfg.slug) f.slug = cfg.slug;
                if (cfg.layoutId > 0) f.layout_id = cfg.layoutId;
                post('play_log', f).then(function (res) {
                    if (res.status !== 0) {
                        go.disabled = false;
                        msg.textContent = res.csrf ? 'Your session expired. Reload the page and try again.' : (res.error || 'Could not log it. Try again.');
                        return;
                    }
                    go.disabled = !!res.play_id;   // one run is one play: the button is spent (a new run of the same game logs again)
                    msg.textContent = res.existing ? 'Already logged a moment ago.' : 'Logged.';
                    if (!res.play_id) return;
                    // Feedback with the minutes filled in (the runner knows how long it ran), and a way to take the log back.
                    var mins = Math.round(playedMs / 60000);
                    after.textContent = '';
                    if (window.BglSlots && cfg.feedback) {
                        try { window.BglSlots.render('play_logged', { play_id: res.play_id, uir: cfg.uir, csrf: cfg.csrf, minutes: mins > 0 ? mins : null }, after); } catch (e) { /* feedback is optional */ }
                    }
                    if (!res.existing && !undoBtn) {
                        undoBtn = btn('', 'Undo this log', function () {
                            undoBtn.disabled = true;
                            post('play_undo', { play_id: res.play_id }).then(function (u) {
                                if (u.status === 0) {
                                    after.textContent = ''; msg.textContent = 'Taken back.';
                                    undoBtn.remove(); undoBtn = null; go.disabled = false;
                                } else { undoBtn.disabled = false; msg.textContent = u.error || 'Could not take it back.'; }
                            }).catch(function () { undoBtn.disabled = false; msg.textContent = 'Could not take it back.'; });
                        }, 'play-undo');
                        box.appendChild(undoBtn);
                    }
                }).catch(function () { go.disabled = false; msg.textContent = 'Could not log it. Try again.'; });
            });
            [sel, day, cnt, go, msg, after].forEach(function (n) { box.appendChild(n); });
        }).catch(function () { /* not signed in or offline: no log box */ });
    }

    function render() {
        // Every tap redraws the screen: put the keyboard focus back on the same button so keyboard and switch users keep their place.
        var active = document.activeElement;
        var focusKey = active && body.contains(active) ? active.getAttribute('data-key') : null;
        drawBody();
        lockModeForm();
        renderNotices();
        if (focusKey === null) return;
        var again = body.querySelectorAll('button[data-key]');
        for (var i = 0; i < again.length; i++) {
            if (again[i].getAttribute('data-key') === focusKey && !again[i].disabled) { again[i].focus(); return; }
        }
    }
    function drawBody() {
        body.textContent = '';
        clockNodes = {};
        if (!state.started) drawSetup(body);
        else {
            if (state.finished) drawFinished(body);
            else {
                drawClock(body);
                drawRef(body);
                drawScores(body);
                drawRoundsWon(body);
                drawCounts(body);
                drawPools(body);
                drawVouchers(body);
                drawFooter(body);
            }
        }
    }

    // ------------------------------------------------------------------ the loop

    function step() {
        if (!state) return;
        checkOwner(false);
        if (!owner) { updateClocks(); return; }   // another tab of this run sounds the alerts; this one only draws
        var r = Core.tick(state, now(), Math.random);
        var phaseChanged = r.state.phase !== state.phase || r.state.running !== state.running || r.state.counts.length !== state.counts.length || r.state.round !== state.round;
        state = r.state;
        if (r.alerts.length) raise(r.alerts);
        // An idle tick changes nothing that needs keeping: the saved lastAt and phase time still give the same clock on reload.
        if (r.alerts.length || phaseChanged) { save(); render(); } else { updateClocks(); renderNotices(); }
    }

    var note = h('p', 'bgx-muted bgx-note');
    note.setAttribute('role', 'status');

    state = load();
    host.textContent = '';
    host.appendChild(note);
    host.appendChild(noticeBox);
    host.appendChild(alertBox);
    host.appendChild(body);
    try {
        render();
    } catch (e) {
        // A stored run that cannot be drawn must not brick the page on every reload (review I4): forget it and start fresh.
        forgetRun();
        state = Core.initialState(config, now());
        note.textContent = 'The saved run could not be read, so a new run was started.';
        render();
    }
    // Another tab of this run wrote it: take its state instead of overwriting it on our next save (review M7).
    window.addEventListener('storage', function (e) {
        if (e.storageArea !== window.localStorage || (e.key !== null && e.key !== KEY)) return;
        var s = null;
        try { s = e.newValue ? Core.restore(e.newValue, config) : null; } catch (err) { s = null; }
        if (!s) return;
        state = s; lastSaved = e.newValue;
        note.textContent = 'This run was changed in another tab. Showing that one.';
        render();
    });
    if (state.started && !state.finished) keepAwake();
    timer = window.setInterval(step, 250);
    window.addEventListener('pagehide', save);
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') save(); });
    window.BglRunner = { state: function () { return state; } };
})();
