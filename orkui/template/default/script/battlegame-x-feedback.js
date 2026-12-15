/*
 * CA-07 after-game feedback: four optional taps right after "We played this" (worked well / fine / not again, balanced / one-sided,
 * about how many minutes, a private note). Two places:
 *   - the suggestions panel: the client slot play_logged (ctx.play_id), with the csrf token the panel already holds;
 *   - the game page, which has no such slot: this script notices a successful BattleGameAjax/play_log answer on the page's own fetch
 *     and draws the taps under the "We played this" bar (the wire answer carries play_id).
 * Every tap saves the whole entry to BattleGameXAjax/feedback_save; the note is private (only its writer ever reads it back).
 * Every server string goes in with textContent. Pure helpers are exported for node tests.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    var VERDICTS = [['worked', 'Worked well'], ['fine', 'Fine'], ['not_again', 'Not again']];
    var BALANCED = [['yes', 'Balanced'], ['one_sided', 'One-sided']];

    // ------------------------------------------------------------------ pure helpers

    function blank() { return { verdict: '', balanced: '', minutes: '', note: '' }; }
    /** A tap on a choice sets it; a second tap on the same choice clears it. */
    function toggle(state, key, value) {
        var out = Object.assign({}, state);
        out[key] = state[key] === value ? '' : value;
        return out;
    }
    function fromServer(fb) {
        var s = blank();
        if (fb) {
            s.verdict = fb.verdict || ''; s.balanced = fb.balanced || '';
            s.minutes = fb.minutes ? String(fb.minutes) : ''; s.note = fb.note || '';
        }
        return s;
    }
    /** What feedback_save takes; minutes are digits only (the server refuses anything else). */
    function payload(playId, state) {
        var m = String(state.minutes || '').replace(/[^0-9]/g, '');
        return { play_id: playId, verdict: state.verdict, balanced: state.balanced, minutes: m, note: String(state.note || '').slice(0, 200) };
    }
    /** True when a fetch URL is the library's play_log call. */
    function isPlayLog(url) { return typeof url === 'string' && /BattleGameAjax\/play_log(\?|$)/.test(url); }

    // ------------------------------------------------------------------ plumbing

    function el(doc, tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    function call(win, cfg, action, fields) {
        var fd = new win.FormData();
        Object.keys(fields).forEach(function (k) { if (fields[k] !== null && fields[k] !== undefined) fd.append(k, fields[k]); });
        return win.fetch(cfg.uir + 'BattleGameXAjax/' + action, { method: 'POST', body: fd, headers: { 'X-CSRF-Token': cfg.csrf || '' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { status: 1, error: 'Could not reach the server.' }; });
    }

    /** Draw the taps for one play inside $host (replacing an earlier set). */
    function renderTaps(win, cfg, playId, host) {
        var doc = win.document;
        var old = host.querySelector ? host.querySelector('.bgx-fb') : null;
        if (old) old.remove();
        var box = el(doc, 'div', 'bgx-fb');
        box.setAttribute('role', 'group'); box.setAttribute('aria-label', 'How did it go?');
        host.appendChild(box);
        var state = blank();
        var status = el(doc, 'span', 'bgx-fb-msg'); status.setAttribute('role', 'status');
        var timer = null;

        function save() {
            status.textContent = 'Saving...'; status.className = 'bgx-fb-msg';
            call(win, cfg, 'feedback_save', payload(playId, state)).then(function (r) {
                if (r.status === 0) { status.textContent = 'Saved. Thank you.'; return; }
                status.textContent = r.csrf ? 'Your session expired. Reload the page.' : (r.error || 'Could not save that.');
                status.className = 'bgx-fb-msg bgx-fb-bad';
            });
        }
        function group(label, choices, key) {
            var g = el(doc, 'div', 'bgx-fb-group');
            g.appendChild(el(doc, 'span', 'bgx-fb-label', label));
            choices.forEach(function (c) {
                var b = el(doc, 'button', 'bgl-btn bgx-fb-btn', c[1]); b.type = 'button';
                b.setAttribute('aria-pressed', state[key] === c[0] ? 'true' : 'false');
                b.addEventListener('click', function () { state = toggle(state, key, c[0]); draw(); save(); });
                g.appendChild(b);
            });
            return g;
        }
        function draw() {
            box.textContent = '';
            box.appendChild(el(doc, 'p', 'bgx-fb-title', 'How did it go? (optional)'));
            box.appendChild(group('How was it?', VERDICTS, 'verdict'));
            box.appendChild(group('Were the sides even?', BALANCED, 'balanced'));
            var m = el(doc, 'input', 'bgx-fb-input'); m.type = 'text'; m.inputMode = 'numeric'; m.maxLength = 3; m.placeholder = 'About how many minutes?'; m.setAttribute('aria-label', 'About how many minutes');
            m.value = state.minutes;
            m.addEventListener('change', function () { state.minutes = m.value; save(); });
            var n = el(doc, 'input', 'bgx-fb-input'); n.type = 'text'; n.maxLength = 200; n.placeholder = 'A note only you can see'; n.setAttribute('aria-label', 'A note only you can see');
            n.value = state.note;
            n.addEventListener('change', function () { state.note = n.value; save(); });
            box.appendChild(m); box.appendChild(n); box.appendChild(status);
        }
        draw();
        call(win, cfg, 'feedback_mine', { play_id: playId }).then(function (r) {
            if (r.status === 0 && r.feedback) { state = fromServer(r.feedback); draw(); }
        });
        return box;
    }

    // ------------------------------------------------------------------ wiring

    function start(win) {
        var doc = win.document;
        // The suggestions panel: the slot, with the token the panel last held.
        var csrf = '';
        if (win.BglSlots && typeof win.BglSlots.register === 'function') {
            var keep = function (ctx) { if (ctx && ctx.data && ctx.data.csrf) csrf = ctx.data.csrf; };
            win.BglSlots.register('suggest_filters', keep);
            win.BglSlots.register('suggest_row_actions', keep);
            win.BglSlots.register('play_logged', function (ctx, host) {
                if (!ctx || !ctx.play_id || !csrf) return;
                var panel = host.closest ? host.closest('[data-base]') : null;
                renderTaps(win, { uir: panel ? panel.getAttribute('data-base') : '', csrf: csrf }, ctx.play_id, host);
            });
        }
        // The game page: watch the page's own play_log call.
        var cfg = win.BglConfig || {};
        var bar = doc.getElementById('bgl-play');
        if (bar && cfg.uir && typeof win.fetch === 'function') {
            var orig = win.fetch;
            win.fetch = function (input) {
                var url = typeof input === 'string' ? input : (input && input.url);
                var p = orig.apply(this, arguments);
                if (isPlayLog(url)) {
                    p.then(function (resp) {
                        return resp.clone().json().then(function (j) {
                            if (j && j.status === 0 && j.play_id) renderTaps(win, { uir: cfg.uir, csrf: cfg.csrf }, j.play_id, bar);
                        });
                    }).catch(function () { /* the page's own handler deals with a failure */ });
                }
                return p;
            };
        }
    }

    return { blank: blank, toggle: toggle, fromServer: fromServer, payload: payload, isPlayLog: isPlayLog, start: start };
}));
