/*
 * CA-10 export menu: the menu itself is a plain <details> with download links, so it works with no script. This only closes it when
 * the visitor taps elsewhere or presses Escape. Pure helper exported for node tests.
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function () {
    'use strict';

    /** Whether a click on `target` is outside `menu` (contains(node) tells). */
    function outside(menu, target) {
        return !!menu && !!target && !menu.contains(target);
    }

    function start(win) {
        var doc = win.document;
        var menu = doc.getElementById('bgx-export');
        if (!menu) return;
        doc.addEventListener('click', function (e) {
            if (menu.open && outside(menu, e.target)) menu.open = false;
        });
        doc.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && menu.open) { menu.open = false; var s = menu.querySelector('summary'); if (s && s.focus) s.focus(); }
        });
    }

    return { outside: outside, start: start };
}));
