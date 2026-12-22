/*
 * CA-04 game runner on the Attendance suggestion panel (head-reeve-16): a "Run" link on each suggestion row, through the
 * suggest_row_actions slot. Loaded by BattleGameFeatures::clientAddons('suggest') only while the runner addition is on, so cutting
 * CA-04 removes the link with it. The link is built from the row's numeric id only. Pure helpers are exported for node tests.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    /** The runner page of a game: base + BattleGameX/run/{id}; null for anything but a positive integer id. */
    function runHref(base, id) {
        var n = Number(id);
        if (!Number.isInteger(n) || n <= 0) return null;
        return String(base || '') + 'BattleGameX/run/' + n;
    }

    /** The slot callback: one quiet link button on the row. */
    function rowAction(doc) {
        return function (ctx, slotHost) {
            if (!ctx || !ctx.game || !slotHost) return;
            var panel = slotHost.closest ? slotHost.closest('[data-base]') : null;
            var href = runHref(panel ? panel.getAttribute('data-base') : '', ctx.game.id);
            if (!href) return;
            var a = doc.createElement('a');
            a.className = 'bgl-btn bgl-btn-quiet bgx-run-row';
            a.href = href;
            a.setAttribute('data-tip', 'Run this game on your phone: timers, respawn counts and alerts');
            var i = doc.createElement('i');
            i.className = 'fas fa-stopwatch';
            i.setAttribute('aria-hidden', 'true');
            a.appendChild(i);
            a.appendChild(doc.createTextNode(' Run'));
            slotHost.appendChild(a);
        };
    }

    function start(win) {
        if (win.BglSlots && typeof win.BglSlots.register === 'function') win.BglSlots.register('suggest_row_actions', rowAction(win.document));
    }

    return { runHref: runHref, rowAction: rowAction, start: start };
}));
