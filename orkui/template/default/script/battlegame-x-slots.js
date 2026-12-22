/*
 * Battle game library creative additions: the client slot registry and the addon loader (phase 9 Task 0).
 *
 * Printed by a core page only when an addition is on for it (BattleGameFeatures::addonsHtml): the page sets window.BglAddons to
 * [{name, src, css?}], then loads this file. It does two things:
 *   1. defines window.BglSlots when no script has (the suggestions panel, battlegame-suggest.js, defines the same registry and
 *      uses an existing one: there is never a second registry). register(name, fn); render(name, ctx, el) calls fn(ctx, el).
 *   2. loads each BglAddons entry once, as a script tag, same-origin addresses only.
 * Pure helpers are exported for node tests (tests/js/battlegame-x-slots.test.js).
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else { root.BglXSlots = api; api.start(root); }
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    function makeSlots() {
        var slots = {};
        return {
            register: function (name, fn) { (slots[name] = slots[name] || []).push(fn); },
            render: function (name, ctx, el) {
                (slots[name] || []).forEach(function (fn) { try { fn(ctx || {}, el); } catch (e) { /* a broken add-on must not break the page */ } });
            },
            _reset: function () { slots = {}; }
        };
    }

    /** A path, a relative address, or an absolute address on this origin; never another origin, `//x`, or a javascript:/data: scheme. */
    function safeSrc(src, origin) {
        if (typeof src !== 'string' || src.length === 0 || src.length > 300 || /[\s"'<>\\]/.test(src) || src.indexOf('//') === 0) return false;
        if (/^[a-z][a-z0-9+.-]*:/i.test(src)) return typeof origin === 'string' && /^https?:\/\//i.test(origin) && src.indexOf(origin + '/') === 0;
        return true;
    }

    /** Load each entry once. Returns the number of scripts started. */
    function loadAll(doc, list, origin, loaded) {
        var n = 0;
        (Array.isArray(list) ? list : []).forEach(function (a) {
            if (!a || !safeSrc(a.src, origin) || loaded[a.src]) return;
            loaded[a.src] = true;
            var s = doc.createElement('script');
            s.src = a.src; s.async = true;
            (doc.head || doc.documentElement).appendChild(s);
            if (a.css && safeSrc(a.css, origin) && !loaded[a.css]) {
                loaded[a.css] = true;
                var l = doc.createElement('link'); l.rel = 'stylesheet'; l.href = a.css;
                (doc.head || doc.documentElement).appendChild(l);
            }
            n++;
        });
        return n;
    }

    /** Publish the registry (unless one exists) and load the page's addons. */
    function start(win) {
        if (!win.BglSlots || typeof win.BglSlots.register !== 'function' || typeof win.BglSlots.render !== 'function') win.BglSlots = makeSlots();
        win.BglAddonsLoaded = win.BglAddonsLoaded || {};
        loadAll(win.document, win.BglAddons, win.location && win.location.origin, win.BglAddonsLoaded);
    }

    return { makeSlots: makeSlots, safeSrc: safeSrc, loadAll: loadAll, start: start };
}));
