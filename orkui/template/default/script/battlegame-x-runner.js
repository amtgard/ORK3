/*
 * CA-04 game runner, the phone UI. Draws the state of BglRunnerCore (battlegame-x-runner-core.js) and feeds it taps and ticks.
 *
 * The run lives in this browser only: localStorage['bgl-run:<game id>'], saved when something changes (an action, a phase change, an alert), not on idle ticks. Nothing is sent to the server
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
    var KEY = 'bgl-run:' + String(cfg.gameId);
    var state = null, history = [], alerts = [], wake = null, audio = null, timer = null, lastSaved = '';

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
        b.addEventListener('click', function (e) {
            var t = Date.now();
            if (lastTap[id] !== undefined && t - lastTap[id] < 300) { e.preventDefault(); return; }   // a double tap counts once
            lastTap[id] = t;
            unlockAudio();
            fn(e);
        });
        return b;
    }
    function now() { return Date.now(); }
    function plural(n, word) { return n === 1 ? 'a ' + word : n + ' ' + word + 's'; }

    // ------------------------------------------------------------------ storage

    function load() {
        try {
            var raw = window.localStorage.getItem(KEY);
            var s = raw ? Core.restore(raw, config) : null;
            if (s) return s;
        } catch (e) { /* unreadable storage: start fresh */ }
        return Core.initialState(config, now());
    }
    function save() {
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

    // ------------------------------------------------------------------ actions, alerts, sound

    function dispatch(action) {
        var next = Core.reduce(state, action, now(), Math.random);
        if (next === state) return;
        // "Undo last" reverses what people typed in (counters), so only a counter change is history; a pause or a phase change is not.
        var counters = Core.countersOf(state);
        if (counters !== Core.countersOf(next)) {
            history.push(counters);
            if (history.length > 30) history.shift();
        }
        state = next;
        if (action.type === 'start' || action.type === 'resume') keepAwake();
        if (action.type === 'pause' || action.type === 'finish') releaseWake();
        afterChange();
    }
    function undo() {
        var prev = history.pop();
        if (!prev) return;
        // Counters only: the clocks, the running flag and the alerts that already fired stay as they are (review I3).
        state = Core.undoTo(state, prev);
        afterChange();
    }
    function afterChange() { save(); render(); }

    function unlockAudio() {
        if (audio || !(window.AudioContext || window.webkitAudioContext)) return;
        try { audio = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { audio = null; }
    }
    function beep(kind) {
        if (!audio) return;
        try {
            if (audio.state === 'suspended') audio.resume();
            var long = kind === 'time_up' || kind === 'secret' || kind === 'target';
            [0, 0.22, 0.44].slice(0, long ? 3 : 2).forEach(function (d) {
                var o = audio.createOscillator(), g = audio.createGain();
                o.type = 'square'; o.frequency.value = kind === 'secret' ? 520 : 880;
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
            alerts.push({ id: a.id, kind: a.kind, text: a.text });
            beep(a.kind);
            if (window.navigator && navigator.vibrate) { try { navigator.vibrate(a.kind === 'secret' ? [400, 150, 400] : [250, 120, 250]); } catch (e) { /* ignore */ } }
        });
        if (list.length) renderAlerts();
    }

    function keepAwake() {
        if (!(navigator.wakeLock && navigator.wakeLock.request) || wake) return;
        navigator.wakeLock.request('screen').then(function (l) {
            wake = l;
            l.addEventListener('release', function () { wake = null; });
        }).catch(function () { wake = null; });
    }
    function releaseWake() { if (wake) { try { wake.release(); } catch (e) { /* ignore */ } wake = null; } }
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible' && state && state.running) { keepAwake(); step(); }
    });

    // ------------------------------------------------------------------ drawing

    var alertBox = h('div', 'bgx-alerts');
    alertBox.setAttribute('role', 'alert');
    var body = h('div', 'bgx-body');
    var clockNodes = {};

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

    function teamChip(t) {
        var c = h('span', 'bgx-team-name', t.name);
        if (t.color) c.setAttribute('data-color', t.color);
        return c;
    }

    function drawSetup(root) {
        var box = h('section', 'bgx-box');
        box.appendChild(h('h2', '', 'Ready to run'));
        if (config.needsPlayers) {
            var lab = h('label', 'bgx-label', 'How many players?');
            lab.setAttribute('for', 'bgx-players');
            var inp = document.createElement('input');
            inp.type = 'number'; inp.id = 'bgx-players'; inp.min = '0'; inp.max = '2000'; inp.inputMode = 'numeric'; inp.className = 'bgx-input';
            inp.value = state.players ? String(state.players) : '';
            inp.addEventListener('change', function () { dispatch({ type: 'players', n: inp.value }); });
            box.appendChild(lab); box.appendChild(inp);
        }
        var facts = [];
        var cl = state.config.phases;
        if (cl.length === 1 && cl[0].sec) facts.push('Time limit ' + Math.round(cl[0].sec / 60) + ' minutes');
        else if (cl.length > 1) facts.push(cl.filter(function (p) { return !p.brk; }).length + ' ' + (cl.some(function (p) { return p.brk; }) ? 'halves with a break' : 'rounds'));
        if (config.respawn.seconds !== null) facts.push('Respawn ' + config.respawn.seconds + ' count');
        if (config.refresh) facts.push(config.refresh.kind === 'interval' ? 'Refresh every ' + plural(config.refresh.minutes, 'minute') : config.refresh.kind === 'points' ? 'Refresh every ' + plural(config.refresh.points, 'point') : 'Refresh at half time');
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
        clockNodes.phase = h('p', 'bgx-phase');
        clockNodes.time = h('p', 'bgx-time');
        clockNodes.time.setAttribute('aria-live', 'off');
        clockNodes.played = h('p', 'bgx-muted');
        box.appendChild(clockNodes.phase); box.appendChild(clockNodes.time); box.appendChild(clockNodes.played);
        var row = h('div', 'bgx-row');
        if (state.running) row.appendChild(btn('', 'Pause', function () { dispatch({ type: 'pause' }); }));
        else if (state.started && !state.finished) row.appendChild(btn('bgl-btn-primary', 'Resume', function () { dispatch({ type: 'resume' }); }));
        if (state.started && !state.finished && state.config.phases[state.phase + 1] && !state.config.phases[state.phase].brk) {
            row.appendChild(btn('', 'Next round', function () { dispatch({ type: 'round_next' }); }));
        }
        box.appendChild(row);
        root.appendChild(box);
        updateClocks();
    }

    function updateClocks() {
        if (!clockNodes.time || !state) return;
        var c = Core.clocks(state, now());
        clockNodes.phase.textContent = c.phaseName + (c.phaseCount > 1 ? ' (' + (c.phaseIndex + 1) + ' of ' + c.phaseCount + ')' : '') + (!state.running && state.started && !state.finished ? ' (paused)' : '');
        clockNodes.time.textContent = c.leftMs === null ? Core.formatClock(c.playedMs) : Core.formatClock(c.leftMs);
        clockNodes.played.textContent = c.leftMs === null ? 'Played so far' : 'Played ' + Core.formatClock(c.playedMs);
        var counts = Core.countsLeft(state, now());
        counts.forEach(function (k) {
            var n = document.getElementById('bgx-count-' + k.id);
            if (n) n.textContent = Core.formatClock(k.leftMs);
        });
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

    function drawCounts(root) {
        var box = h('section', 'bgx-box');
        box.appendChild(h('h2', '', 'Counts'));
        var row = h('div', 'bgx-row');
        if (config.respawn.seconds !== null) row.appendChild(btn('bgl-btn-primary', 'Start a ' + config.respawn.seconds + ' count', function () { dispatch({ type: 'count_start' }); }));
        config.respawn.byRole.forEach(function (r) {
            row.appendChild(btn('', r.name + ': ' + r.seconds + ' count', function () { dispatch({ type: 'count_start', seconds: r.seconds, label: r.name }); }));
        });
        [30, 60].forEach(function (s) {
            if (s !== config.respawn.seconds) row.appendChild(btn('', s + ' count', function () { dispatch({ type: 'count_start', seconds: s }); }));
        });
        box.appendChild(row);
        var list = h('ul', 'bgx-counts');
        Core.countsLeft(state, now()).forEach(function (k) {
            var li = h('li', 'bgx-count');
            li.appendChild(h('span', 'bgx-count-time', Core.formatClock(k.leftMs)));
            li.lastChild.id = 'bgx-count-' + k.id;
            li.appendChild(h('span', 'bgx-muted', k.label || (k.sec + ' count')));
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
        var u = btn('', 'Undo last', undo);
        u.disabled = history.length === 0;
        row.appendChild(u);
        row.appendChild(btn('bgx-danger', 'Finish', function () {
            if (!window.orkConfirm) { dispatch({ type: 'finish' }); return; }
            window.orkConfirm({ title: 'Finish the game?', body: 'The clocks stop and the result is shown.', confirmLabel: 'Finish' }).then(function (ok) { if (ok) dispatch({ type: 'finish' }); });
        }));
        root.appendChild(row);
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
        var c = Core.clocks(state, now());
        box.appendChild(h('p', 'bgx-muted', 'Played ' + Core.formatClock(c.playedMs)));
        root.appendChild(box);
        drawLog(root);
        var row = h('div', 'bgx-row bgx-footer');
        row.appendChild(btn('', 'Run it again', function () { history = []; forgetRun(); state = Core.initialState(config, now()); afterChange(); }));
        root.appendChild(row);
    }

    // "Log this play": the library's own play_log, only for someone who may log at a park (play_parks answers that).
    function drawLog(root) {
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
            var go = btn('bgl-btn-primary', 'We played this', function () {
                go.disabled = true;
                var f = { id: cfg.gameId, park_id: sel.value, date: day.value, count: cnt.value };
                if (cfg.slug) f.slug = cfg.slug;
                post('play_log', f).then(function (res) {
                    go.disabled = false;
                    msg.textContent = res.status === 0 ? (res.existing ? 'Already logged for that day.' : 'Logged.') : (res.csrf ? 'Your session expired. Reload the page and try again.' : (res.error || 'Could not log it. Try again.'));
                }).catch(function () { go.disabled = false; msg.textContent = 'Could not log it. Try again.'; });
            });
            [sel, day, cnt, go, msg].forEach(function (n) { box.appendChild(n); });
        }).catch(function () { /* not signed in or offline: no log box */ });
    }

    function render() {
        body.textContent = '';
        clockNodes = {};
        if (!state.started) drawSetup(body);
        else {
            if (state.finished) drawFinished(body);
            else {
                drawClock(body);
                drawScores(body);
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
        var r = Core.tick(state, now(), Math.random);
        var phaseChanged = r.state.phase !== state.phase || r.state.running !== state.running || r.state.counts.length !== state.counts.length;
        state = r.state;
        if (r.alerts.length) raise(r.alerts);
        // An idle tick changes nothing that needs keeping: the saved lastAt and phase time still give the same clock on reload.
        if (r.alerts.length || phaseChanged) { save(); render(); } else { updateClocks(); }
    }

    var note = h('p', 'bgx-muted bgx-note');
    note.setAttribute('role', 'status');

    state = load();
    host.textContent = '';
    host.appendChild(note);
    host.appendChild(alertBox);
    host.appendChild(body);
    try {
        render();
    } catch (e) {
        // A stored run that cannot be drawn must not brick the page on every reload (review I4): forget it and start fresh.
        forgetRun();
        history = [];
        state = Core.initialState(config, now());
        note.textContent = 'The saved run could not be read, so a new run was started.';
        render();
    }
    // Another tab of this game wrote the run: take its state instead of overwriting it on our next save (review M7).
    window.addEventListener('storage', function (e) {
        if (e.storageArea !== window.localStorage || (e.key !== null && e.key !== KEY)) return;
        var s = null;
        try { s = e.newValue ? Core.restore(e.newValue, config) : null; } catch (err) { s = null; }
        if (!s) return;
        state = s; lastSaved = e.newValue; history = [];
        note.textContent = 'This run was changed in another tab. Showing that one.';
        render();
    });
    if (state.running) keepAwake();
    timer = window.setInterval(step, 250);
    window.addEventListener('pagehide', save);
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') save(); });
    window.BglRunner = { state: function () { return state; } };
})();
