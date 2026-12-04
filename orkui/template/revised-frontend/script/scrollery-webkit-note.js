/**
 * Scrollery — "this browser cannot draw a scroll" notice.
 *
 * A certificate is HTML laid out at print size (2550 x 3300) inside an SVG
 * <foreignObject>, and the SVG's viewBox scales it down to the page. WebKit does not
 * apply that scale to this content, so Safari, and every browser on an iPhone or iPad
 * (they all use WebKit), shows the top-left corner of the scroll at full print size.
 *
 * Until the render scales a different way there, say so plainly instead of leaving the
 * visitor to conclude the feature is broken. This IS a user-agent check, unlike the
 * print advisory beside it: the fault is the engine's, not a setting, and nothing on
 * the page can be measured to detect it reliably. Delete this file and its two
 * <script> tags (Scrollery_render.tpl, Scrollery_create.tpl) when the render is fixed.
 */
(function () {
    'use strict';

    var ua = navigator.userAgent || '';
    var ios = /iPhone|iPad|iPod/.test(ua)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var safari = /AppleWebKit\//.test(ua) && /Safari\//.test(ua)
        && !/Chrome|Chromium|Edg\/|OPR\/|Android/.test(ua);
    if (!ios && !safari) { return; }

    var note = document.createElement('aside');
    // .sc-advisory gives it the print page's box and, more to the point, the
    // @media print rule that keeps it off the paper.
    note.className = 'sc-advisory sc-webkit-note';
    note.setAttribute('role', 'alert');
    note.style.cssText = 'background:#fff8e6;color:#5a3b00;border-color:#e0b252;'
        + 'border-left-color:#c27803;padding-right:16px;';

    var head = document.createElement('b');
    head.style.color = '#5a3b00';
    head.textContent = 'Scrolls do not display correctly in this browser';
    var body = document.createElement('div');
    body.textContent = 'Safari, and every browser on an iPhone or iPad, draws the scroll '
        + 'far too large and cuts it off. We are working on a fix. Until then, to view '
        + 'or print a scroll, open this page in Chrome or Edge on a computer.';
    note.appendChild(head);
    note.appendChild(body);

    var advisory = document.getElementById('sc-advisory');
    var header = document.querySelector('.sc-wrap > .rp-header');
    if (advisory && advisory.parentNode) {
        advisory.parentNode.insertBefore(note, advisory);
    } else if (header && header.parentNode) {
        note.style.maxWidth = 'none';
        note.style.margin = '16px 0';
        header.parentNode.insertBefore(note, header.nextSibling);
    } else {
        var page = document.querySelector('.scroll-page, .sc-preview');
        if (page && page.parentNode) { page.parentNode.insertBefore(note, page); }
    }
}());
