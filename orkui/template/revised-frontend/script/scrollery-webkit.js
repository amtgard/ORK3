/**
 * Scrollery — mark WebKit so scrollery.css can scale a certificate a different way.
 *
 * A certificate is HTML laid out at print size (2550 x 3300) inside an SVG
 * <foreignObject>, and the SVG's viewBox scales it down to the page. WebKit does not
 * apply that scale to this content, so Safari, and every browser on an iPhone or iPad
 * (they all use WebKit), drew the top-left corner of the scroll at full print size.
 *
 * The cure is in scrollery.css ("WebKit: scale with CSS, not the viewBox"): under
 * html.sc-webkit the SVG is drawn 1:1 and its wrapper shrinks it with a CSS transform,
 * which WebKit does honour. This file only sets that class. It is a user-agent check
 * because nothing on the page can be measured to detect the fault before first paint,
 * and it must run in <head>, before the certificate is drawn.
 *
 * Every other engine is left on the viewBox path it was verified against.
 */
(function () {
    'use strict';

    var ua = navigator.userAgent || '';
    // Chrome, Edge and Firefox on iOS are WebKit too (CriOS, EdgiOS, FxiOS); none of
    // them carries a Chrome/ or Edg/ token, so they are caught here with Safari.
    var webkit = /AppleWebKit\//.test(ua) && !/Chrome\/|Chromium\/|Edg\/|OPR\/|Android/.test(ua);
    if (webkit) { document.documentElement.classList.add('sc-webkit'); }
}());
