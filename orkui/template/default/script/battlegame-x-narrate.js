/*
 * CA-02 auto-written rules summary. Game page: if the author wrote a pitch or teaching tips, fetch them (pitch_get) and show them in
 * place of the automatic text; Markdown HTML goes in only after DOMPurify.sanitize. Edit page: the author's editor (pitch_get to
 * fill, pitch_save / reset to store). All server strings go in with textContent or .value.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    /** The wire body for a call: form-encoded, with the CSRF header only for writes. */
    function call(cfg, action, fields, write) {
        var fd = new FormData();
        Object.keys(fields).forEach(function (k) { if (fields[k] !== null && fields[k] !== undefined && fields[k] !== '') fd.append(k, fields[k]); });
        var headers = {};
        if (write && cfg.csrf) headers['X-CSRF-Token'] = cfg.csrf;
        return root.fetch(cfg.uir + 'BattleGameXAjax/' + action, { method: 'POST', body: fd, headers: headers, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { status: 1, error: 'Could not reach the server.' }; });
    }

    /** How a save answer should be treated: ok | stale (someone else saved first) | csrf | error. */
    function outcome(r) {
        if (!r) return 'error';
        if (r.status === 0) return 'ok';
        if (r.stale) return 'stale';
        return r.csrf ? 'csrf' : 'error';
    }

    function safeHtml(win, html) {
        if (!win.DOMPurify) return null;   // never insert unsanitised markup
        return win.DOMPurify.sanitize(html, { USE_PROFILES: { html: true } });
    }

    function view(win, cfg, box) {
        if (box.getAttribute('data-has') !== '1') return;
        call(cfg, 'pitch_get', { id: box.getAttribute('data-game'), slug: box.getAttribute('data-slug') }, false).then(function (r) {
            if (r.status !== 0) return;
            var pitch = box.querySelector('.bgx-pitch-md'), tips = box.querySelector('.bgx-teach');
            var p = r.html && r.html.pitch ? safeHtml(win, r.html.pitch) : null;
            if (p) {
                pitch.innerHTML = p;   // sanitised above
                pitch.hidden = false;
                var auto = box.querySelector('.bgx-pitch-text'), note = box.querySelector('.bgx-pitch-auto');
                if (auto) auto.hidden = true;
                if (note) note.hidden = true;
            }
            var t = r.html && r.html.teach ? safeHtml(win, r.html.teach) : null;
            if (t) {
                tips.querySelector('.bgx-teach-md').innerHTML = t;   // sanitised above
                tips.hidden = false;
            }
        });
    }

    function edit(win, cfg, box) {
        var id = box.getAttribute('data-game');
        var pitch = box.querySelector('#bgx-pitch-md'), teach = box.querySelector('#bgx-teach-md');
        var status = box.querySelector('#bgx-pitch-status'), preview = box.querySelector('#bgx-pitch-preview');
        var save = box.querySelector('#bgx-pitch-save'), reset = box.querySelector('#bgx-pitch-reset');
        var token = '';
        function say(msg) { status.textContent = msg; }
        function stale() {
            var body = 'This text was changed somewhere else. Reload to see the latest, then make your change again.';
            if (win.orkAlert) { win.orkAlert({ title: 'Changed elsewhere', body: body, confirmLabel: 'Reload' }).then(function () { win.location.reload(); }); return; }
            say(body + ' Reload the page.');
        }
        call(cfg, 'pitch_get', { id: id }, false).then(function (r) {
            if (r.status !== 0) { say('Could not load your summary.'); return; }
            token = r.token ? String(r.token) : '';
            pitch.value = r.pitch_md || '';
            teach.value = r.teach_md || '';
            preview.textContent = r.auto_pitch ? 'Automatic summary: ' + r.auto_pitch : '';
        });
        function send(doReset) {
            save.disabled = true; reset.disabled = true;
            say('Saving...');
            call(cfg, 'pitch_save', { id: id, pitch_md: pitch.value, teach_md: teach.value, reset: doReset ? '1' : '', token: token }, true).then(function (r) {
                save.disabled = false; reset.disabled = false;
                if (outcome(r) === 'stale') { say(''); stale(); return; }
                if (r.status === 0 && r.token) token = String(r.token);
                if (r.status !== 0) { say(r.error || 'Could not save.'); if (r.csrf) say('Your session expired. Reload the page.'); return; }
                if (doReset) { pitch.value = ''; teach.value = ''; }
                say(doReset ? 'Back to the automatic summary.' : 'Saved.');
            });
        }
        save.addEventListener('click', function () { send(false); });
        reset.addEventListener('click', function () {
            if (!win.orkConfirm) return;
            var ask = win.orkConfirm({ title: 'Reset to automatic?', body: 'Your own text is removed and the automatic summary comes back.', confirmLabel: 'Reset' });
            Promise.resolve(ask).then(function (yes) { if (yes) send(true); });
        });
    }

    function start(win) {
        var cfg = win.BglConfig || {};
        if (!cfg.uir) return;
        var v = win.document.getElementById('bgx-pitch');
        if (v) view(win, cfg, v);
        var e = win.document.getElementById('bgx-pitch-edit');
        if (e) edit(win, cfg, e);
    }

    return { call: call, outcome: outcome, safeHtml: safeHtml, start: start };
}));
