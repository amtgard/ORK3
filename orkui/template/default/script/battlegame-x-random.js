/*
 * CA-03 "Surprise me". Library page: the server prints #bgx-random (filters as JSON in data-filters); suggestion panel: this file adds a
 * button through the suggest_filters slot. Both post to BattleGameXAjax/random with the ids already shown this session (sessionStorage),
 * so "Another" never repeats. Every server string goes in with textContent.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    var KEY = 'bgx-random-shown';
    var MAX = 50;

    function readShown(storage) {
        var out = [];
        try {
            var v = JSON.parse(storage.getItem(KEY) || '[]');
            (Array.isArray(v) ? v : []).forEach(function (n) { if (typeof n === 'number' && n > 0 && n % 1 === 0 && out.indexOf(n) < 0) out.push(n); });
        } catch (e) { /* unreadable: start over */ }
        return out.slice(-MAX);
    }
    function remember(storage, id) {
        var l = readShown(storage);
        if (l.indexOf(id) < 0) l.push(id);
        try { storage.setItem(KEY, JSON.stringify(l.slice(-MAX))); } catch (e) { /* private mode */ }
        return l.slice(-MAX);
    }
    function forget(storage) { try { storage.removeItem(KEY); } catch (e) { /* ignore */ } }

    /** The form fields of a request: [name, value] pairs. */
    function libraryFields(filtersJson, shown) {
        var f = [['mode', 'library'], ['filters', filtersJson || '{}']];
        shown.forEach(function (id) { f.push(['exclude[]', id]); });
        return f;
    }
    function suggestFields(pairs, shown) {
        var f = [['mode', 'suggest']].concat(pairs || []);
        shown.forEach(function (id) { f.push(['exclude[]', id]); });
        return f;
    }

    function post(win, base, fields) {
        var fd = new win.FormData();
        fields.forEach(function (p) { fd.append(p[0], p[1]); });
        return win.fetch(base + 'BattleGameXAjax/random', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { status: 1, error: 'Could not reach the server.' }; });
    }

    function el(doc, tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    }

    /** Show one answer in $host. $again re-rolls; $reset clears the seen list. */
    function show(doc, host, base, r, again, reset) {
        host.textContent = '';
        host.hidden = false;
        if (!r || r.status !== 0) {
            host.appendChild(el(doc, 'p', 'bgl-error', (r && r.error) || 'Could not pick a game right now.'));
            return;
        }
        if (!r.game) {
            host.appendChild(el(doc, 'p', '', r.seen ? 'You have seen every game here. Start over?' : 'Nothing matches. Try fewer filters.'));
            if (r.seen) {
                var b = el(doc, 'button', 'bgl-btn', 'Start over');
                b.type = 'button';
                b.addEventListener('click', function () { reset(); again(); });
                host.appendChild(b);
            }
            return;
        }
        var g = r.game;
        var h = el(doc, 'h3', 'bgx-random-title');
        var a = el(doc, 'a', '', g.title);
        a.href = base + 'BattleGame/game/' + encodeURIComponent(String(g.id));
        h.appendChild(a);
        host.appendChild(h);
        if (g.summary_line) host.appendChild(el(doc, 'p', 'bgl-muted', g.summary_line));
        (g.why || []).slice(0, 3).forEach(function (w) { host.appendChild(el(doc, 'span', 'bgl-chip', w)); });
        var row = el(doc, 'div', 'bgx-random-actions');
        var open = el(doc, 'a', 'bgl-btn bgl-btn-primary', 'Open it');
        open.href = a.href;
        row.appendChild(open);
        if (r.remaining > 0) {
            var more = el(doc, 'button', 'bgl-btn', 'Another');
            more.type = 'button';
            more.addEventListener('click', again);
            row.appendChild(more);
        }
        host.appendChild(row);
    }

    function wire(win, button, host, base, makeFields) {
        var doc = win.document, storage = win.sessionStorage;
        var busy = false;
        function go() {
            if (busy) return;
            busy = true; button.disabled = true;
            post(win, base, makeFields(readShown(storage))).then(function (r) {
                busy = false; button.disabled = false;
                if (r && r.status === 0 && r.game) remember(storage, r.game.id);
                show(doc, host, base, r, go, function () { forget(storage); });
                if (host.scrollIntoView) host.scrollIntoView({ block: 'nearest' });
            });
        }
        button.addEventListener('click', go);
    }

    function start(win) {
        var doc = win.document;
        var lib = doc.getElementById('bgx-random');
        var cfg = win.BglConfig || {};
        if (lib && cfg.uir) {
            var host = doc.getElementById('bgx-random-result');
            wire(win, lib, host, cfg.uir, function (shown) { return libraryFields(lib.getAttribute('data-filters'), shown); });
        }
        if (win.BglSlots && typeof win.BglSlots.register === 'function') {
            win.BglSlots.register('suggest_filters', function (ctx, slotHost) {
                var panel = slotHost.closest ? slotHost.closest('[data-base]') : null;
                var base = panel ? panel.getAttribute('data-base') : '';
                if (!win.BglSuggest || !ctx.state) return;
                var b = el(doc, 'button', 'bgl-btn', 'Surprise me');
                b.type = 'button';
                var out = el(doc, 'div', 'bgx-random-result');
                out.hidden = true;
                out.setAttribute('role', 'status');
                slotHost.appendChild(b);
                slotHost.appendChild(out);
                wire(win, b, out, base, function (shown) { return suggestFields(win.BglSuggest.buildRequest(ctx.state), shown); });
            });
        }
    }

    return { readShown: readShown, remember: remember, forget: forget, libraryFields: libraryFields, suggestFields: suggestFields, show: show, start: start, KEY: KEY, MAX: MAX };
}));
