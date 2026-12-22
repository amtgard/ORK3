/*
 * CA-01 game cards on the Attendance suggestion panel (head-reeve-16): a "Card" link on each suggestion row, through the
 * suggest_row_actions slot. Loaded by BattleGameFeatures::clientAddons('suggest') only while the card addition is on, so cutting
 * CA-01 removes the link with it. The link is built from the row's numeric id only. Pure helpers are exported for node tests.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    /** The card page of a game: base + BattleGameX/card/{id}; null for anything but a positive integer id. */
    function cardHref(base, id) {
        var n = Number(id);
        if (!Number.isInteger(n) || n <= 0) return null;
        return String(base || '') + 'BattleGameX/card/' + n;
    }

    /** The slot callback: one quiet link button on the row. */
    function rowAction(doc) {
        return function (ctx, slotHost) {
            if (!ctx || !ctx.game || !slotHost) return;
            var panel = slotHost.closest ? slotHost.closest('[data-base]') : null;
            var href = cardHref(panel ? panel.getAttribute('data-base') : '', ctx.game.id);
            if (!href) return;
            var a = doc.createElement('a');
            a.className = 'bgl-btn bgl-btn-quiet bgx-card-row';
            a.href = href;
            a.setAttribute('data-tip', 'The one-page game card: rules, teams and the map, ready to print');
            var i = doc.createElement('i');
            i.className = 'fas fa-id-card';
            i.setAttribute('aria-hidden', 'true');
            a.appendChild(i);
            a.appendChild(doc.createTextNode(' Card'));
            slotHost.appendChild(a);
        };
    }

    function start(win) {
        if (win.BglSlots && typeof win.BglSlots.register === 'function') win.BglSlots.register('suggest_row_actions', rowAction(win.document));
    }

    return { cardHref: cardHref, rowAction: rowAction, start: start };
}));
