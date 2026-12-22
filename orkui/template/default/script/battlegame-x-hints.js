/*
 * CA-08 design hints on the edit page. The core form keeps its state private, so this reads the form's own controls (ids bgl-f-<field>
 * for the core fields, bgl-<list><n>-<field> for list rows), waits 800 ms after the last change and asks BattleGameXAjax/hints, which
 * only reads: nothing is stored and a save is never blocked. Every hint goes in with textContent. Pure helpers are exported for node tests.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    var CORE = ['respawn_trigger', 'respawn_seconds', 'lives_mode', 'lives_count', 'players_max', 'round_structure', 'team_count_min', 'team_count_max',
        'running_heavy', 'briefing_minutes', 'rules_md', 'win_md', 'count_basis', 'players_min', 'duration_max', 'time_limit', 'round_minutes_max'];
    var ROWS = { objectives: ['type'], restrictions: ['note'], zones: ['effect'], roles: ['count_mode', 'count_value', 'filled_by'] };
    var DELAY = 800;

    // ------------------------------------------------------------------ pure helpers

    /** '' and missing are null; digit strings stay strings (the server reads them as numbers). */
    function clean(v) { return v === undefined || v === null || v === '' ? null : v; }

    /**
     * The document the server wants, from a reader: byId(id) -> the control's value (a checkbox as 1 or 0) or undefined;
     * radio(name) -> the checked radio's value or undefined; rows(list, field) -> array of values in row order.
     */
    function collect(read) {
        var core = {};
        CORE.forEach(function (name) {
            var v = read.byId('bgl-f-' + name);
            if (v === undefined) v = read.radio('bgl-f-' + name + '-r');
            core[name] = clean(v);
        });
        var doc = { core: core };
        Object.keys(ROWS).forEach(function (list) {
            doc[list] = [];
            var cols = ROWS[list];
            var n = 0;
            cols.forEach(function (f) { n = Math.max(n, read.rows(list, f).length); });
            for (var i = 0; i < n; i++) {
                var row = {};
                cols.forEach(function (f) { row[f] = clean(read.rows(list, f)[i]); });
                doc[list].push(row);
            }
        });
        return doc;
    }

    /** A reader over a real document. */
    function domReader(doc) {
        return {
            byId: function (id) {
                var e = doc.getElementById(id);
                if (!e) return undefined;
                if (e.type === 'checkbox') return e.checked ? 1 : 0;
                return e.value;
            },
            radio: function (name) {
                var all = doc.getElementsByName(name);
                if (!all || !all.length) return undefined;
                for (var i = 0; i < all.length; i++) if (all[i].checked) return all[i].value;
                return '';
            },
            rows: function (list, field) {
                var out = [];
                for (var i = 0; i < 60; i++) {
                    var e = doc.getElementById('bgl-' + list + i + '-' + field);
                    if (!e) { if (i > 0 && !doc.getElementById('bgl-' + list + (i + 1) + '-' + field)) break; out.push(undefined); continue; }
                    out.push(e.value);
                }
                return out;
            }
        };
    }

    // ------------------------------------------------------------------ wiring

    function start(win) {
        var doc = win.document;
        var list = doc.getElementById('bgx-hints-list');
        var note = doc.getElementById('bgx-hints-note');
        var form = doc.getElementById('bgl-form');
        var cfg = win.BglConfig || {};
        if (!list || !form || !cfg.uir) return;
        var timer = null, seq = 0, lastKey = '';

        function paint(hints) {
            list.textContent = '';
            hints.forEach(function (h) {
                var li = doc.createElement('li');
                li.setAttribute('data-code', h.code);
                li.textContent = h.text;
                list.appendChild(li);
            });
            if (note) note.hidden = hints.length > 0;
        }
        function refresh() {
            var body = JSON.stringify(collect(domReader(doc)));
            if (body === lastKey) return;
            lastKey = body;
            var mine = ++seq;
            var fd = new win.FormData();
            fd.append('game', body);
            win.fetch(cfg.uir + 'BattleGameXAjax/hints', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': cfg.csrf || '' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (r) { if (mine === seq && r && r.status === 0 && Array.isArray(r.hints)) paint(r.hints); })
                .catch(function () { /* the hints are optional */ });
        }
        function later() { win.clearTimeout(timer); timer = win.setTimeout(refresh, DELAY); }
        form.addEventListener('input', later);
        form.addEventListener('change', later);
        doc.addEventListener('bgl:saved', later);
        win.setTimeout(refresh, 400);
    }

    return { collect: collect, domReader: domReader, start: start, DELAY: DELAY };
}));
