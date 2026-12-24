/*
 * Named button clicks for the public website's Tag Manager container.
 * Buttons carry data-cta="<block>"; each click pushes
 *   { event: 'cta_click', cta_block, cta_label, cta_url }
 * to the dataLayer. Loaded only where the website container is (default.theme).
 * Email addresses and phone numbers are never sent: Analytics forbids them.
 */
(function () {
    'use strict';

    var EMAIL = /[^\s@]+@[^\s@]+\.[^\s@]+/;

    function ctaEvent(el) {
        var block = el.getAttribute('data-cta');
        if (!block) { return null; }
        var label = (el.getAttribute('data-cta-label') || el.textContent || '').replace(/\s+/g, ' ').trim();
        if (EMAIL.test(label)) { label = '(email)'; }
        var url = String(el.href || '');
        var contact = url.match(/^(mailto|tel):/i);
        if (contact) { url = contact[0].toLowerCase(); }
        return { event: 'cta_click', cta_block: block, cta_label: label.slice(0, 100), cta_url: url.slice(0, 100) };
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { ctaEvent: ctaEvent };
        return;
    }

    // Capture phase, so a block script that stops propagation cannot hide a click.
    document.addEventListener('click', function (e) {
        var el = e.target && e.target.closest ? e.target.closest('a[data-cta]') : null;
        var payload = el ? ctaEvent(el) : null;
        if (payload) {
            window.dataLayer = window.dataLayer || [];
            window.dataLayer.push(payload);
        }
    }, true);
}());
