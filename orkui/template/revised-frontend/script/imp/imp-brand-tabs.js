/*
 * ImpBrandTabs: on a phone the brand guide is one part at a time.
 *
 * The page's jump links (.imp-brand-jump) become a strip of tabs that stays at the
 * top of the screen, and only the chosen part shows (imp-brand.css hides the rest
 * from .is-shown at 600px and under). On a wider screen the links jump, as before.
 * An editor that opens in another part (a #edit-... link, the guided setup) brings
 * its part with it.
 */
(function (root) {
    'use strict';
    var doc = root.document;
    var page = doc.getElementById('imp-brand-page'), nav = page && page.querySelector('.imp-brand-jump');
    if (!page || !nav || !root.matchMedia) return;
    var mq = root.matchMedia('(max-width: 600px)');
    var KEY = 'imp.brand.tab';

    function keyOf(a) { return a.hash.replace('#imp-brand-h-', ''); }
    function links() { return Array.prototype.slice.call(nav.querySelectorAll('a')); }

    function show(key) {
        links().forEach(function (a) {
            var on = keyOf(a) === key;
            if (on) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
            if (on && mq.matches) nav.scrollLeft = a.offsetLeft - (nav.clientWidth - a.offsetWidth) / 2;
        });
        page.setAttribute('data-tab', key);
        page.querySelectorAll('[data-brand-sec]').forEach(function (s) {
            var k = s.getAttribute('data-brand-sec');
            // The history of changes sits with sharing: both are about the brand as a whole.
            s.classList.toggle('is-shown', k === key || (k === 'changes' && key === 'share') || k === 'foot');
        });
        try { root.sessionStorage.setItem(KEY, key); } catch (e) { /* opens on the first part next time */ }
    }
    nav.addEventListener('click', function (ev) {
        var a = ev.target.closest('a');
        if (!a || !mq.matches) return;
        ev.preventDefault();
        show(keyOf(a));
        var y = nav.getBoundingClientRect().top + root.pageYOffset - 48;
        if (root.pageYOffset > y) root.scrollTo(0, y);
    });

    var was = '';
    try { was = root.sessionStorage.getItem(KEY) || ''; } catch (e) { /* the first part */ }
    var keys = links().map(keyOf);
    show(keys.indexOf(was) >= 0 ? was : keys[0]);

    function follow() {
        var m = /^#edit-([a-z_]+)$/.exec(root.location.hash);
        var el = m && page.querySelector('[data-brand-el="' + m[1] + '"]');
        var sec = el && el.closest('[data-brand-sec]');
        if (sec) show(sec.getAttribute('data-brand-sec'));
    }
    root.addEventListener('hashchange', follow);
    var guide = doc.getElementById('imp-brand-root');
    if (guide && root.MutationObserver) {
        var first = true;
        new root.MutationObserver(function (list) {
            // The page has just been drawn: a #edit- link can find its part.
            if (first) { first = false; follow(); }
            list.forEach(function (m) {
                var slot = m.addedNodes.length && m.target.classList && m.target.classList.contains('imp-brand-edit-slot') ? m.target : null;
                var sec = slot && slot.closest('[data-brand-sec]');
                if (sec && !sec.classList.contains('is-shown')) show(sec.getAttribute('data-brand-sec'));
            });
        }).observe(guide, { childList: true, subtree: true });
    }
})(window);
