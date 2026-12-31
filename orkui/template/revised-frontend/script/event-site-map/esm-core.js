/*
 * EvSiteMapCore: pure-logic helpers for the Event Site Map.
 *
 * Percent math, drag and keyboard steps, label placement, zoom arithmetic,
 * the aspect-ratio test and the save-queue rules. Positions are percentages
 * of the image box (0..100, three decimals). No DOM access.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.EvSiteMapCore = factory();
})(this, function () {
    'use strict';

    var ZOOM_STEPS = [1, 1.5, 2, 3, 4];
    var KEY_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-';

    // lo wins when the range is inverted (a label wider than its box)
    function clamp(v, lo, hi) {
        if (hi < lo) return lo;
        return v < lo ? lo : (v > hi ? hi : v);
    }

    function round3(v) { return Math.round(v * 1000) / 1000; }

    function percentFromPoint(clientX, clientY, rect) {
        return {
            x: round3(clamp((clientX - rect.left) / rect.width * 100, 0, 100)),
            y: round3(clamp((clientY - rect.top) / rect.height * 100, 0, 100))
        };
    }

    function grabOffset(clientX, clientY, rect, x, y) {
        return {
            gx: clientX - (rect.left + x / 100 * rect.width),
            gy: clientY - (rect.top + y / 100 * rect.height)
        };
    }

    function dragPercent(clientX, clientY, rect, grab) {
        return percentFromPoint(clientX - grab.gx, clientY - grab.gy, rect);
    }

    function pointFromPercent(x, y, W, H) {
        return { ax: x / 100 * W, ay: y / 100 * H };
    }

    function stepPercent(v, delta) { return round3(clamp(v + delta, 0, 100)); }

    function keyStep(key, shift) {
        var s = shift ? 0.1 : 1;
        if (key === 'ArrowLeft') return { dx: -s, dy: 0 };
        if (key === 'ArrowRight') return { dx: s, dy: 0 };
        if (key === 'ArrowUp') return { dx: 0, dy: -s };
        if (key === 'ArrowDown') return { dx: 0, dy: s };
        return null;
    }

    // Spec 6.8. Returns the label's top-left in the image box and which side it sits on.
    function placeLabel(o) {
        var gap = o.gap == null ? 3 : o.gap;
        var m = o.m == null ? 2 : o.m;
        var W = o.W, H = o.H, ax = o.ax, ay = o.ay, iw = o.iw, ih = o.ih, lw = o.lw, lh = o.lh;
        var iconTop = o.anchor === 'bottom' ? ay - ih : ay - ih / 2;
        var iconBottom = iconTop + ih;
        var iconLeft = ax - iw / 2;
        var iconRight = ax + iw / 2;
        var iconMidY = iconTop + ih / 2;

        var left = clamp(ax - lw / 2, m, W - m - lw);
        var top = iconBottom + gap;
        if (top + lh <= H - m) return { left: left, top: top, side: 'below' };

        top = iconTop - gap - lh;
        if (top >= m) return { left: left, top: top, side: 'above' };

        top = clamp(iconMidY - lh / 2, m, H - m - lh);
        if (W - m - (iconRight + gap) >= lw) return { left: iconRight + gap, top: top, side: 'right' };
        if ((iconLeft - gap) - m >= lw) return { left: iconLeft - gap - lw, top: top, side: 'left' };

        return { left: left, top: clamp(iconBottom + gap, m, H - m - lh), side: 'below' };
    }

    // The stage width is rounded to whole pixels, so a measured zoom drifts a hair off a step:
    // treat anything within 1% of a step as being on it.
    var ZOOM_TOL = 0.01;

    // The status bar's state: a queued-but-not-yet-sent arrow-key move counts as pending, never idle.
    function barState(queueState, keyPending) {
        return queueState === 'idle' && keyPending ? 'pending' : queueState;
    }

    function nextZoom(z, dir) {
        var i, s;
        if (dir > 0) {
            for (i = 0; i < ZOOM_STEPS.length; i++) {
                s = ZOOM_STEPS[i];
                if (s > z * (1 + ZOOM_TOL)) return s;
            }
            return 4;
        }
        for (i = ZOOM_STEPS.length - 1; i >= 0; i--) {
            s = ZOOM_STEPS[i];
            if (s < z * (1 - ZOOM_TOL)) return s;
        }
        return z;
    }

    // Whether a zoom button would still change the zoom, given the smallest zoom allowed (the largest is 4).
    function canStep(z, dir, lo) {
        return Math.abs(clamp(nextZoom(z, dir), lo, 4) - z) / z > ZOOM_TOL;
    }

    // The popover's top inside the map box: beside its pin, but within the box and the window (below winTop, the
    // site's top bar). All in window coordinates except the result.
    function popoverTop(o) {
        var boxMax = o.rootH - o.h - 4;
        var top = Math.min(o.pinTop - o.rootTop, boxMax, o.winH - 8 - o.h - o.rootTop);
        return Math.max(4, top, Math.min(o.winTop + 8 - o.rootTop, boxMax));
    }

    function fitZoom(vw, vh, iw, ih, pad) {
        if (pad == null) pad = 16;
        return Math.min(1, ((vh - 2 * pad) * iw / ih + 2 * pad) / vw);
    }

    // Scroll offset that keeps the content point under focus f still across a zoom change.
    function zoomScroll(scroll, f, z, z2, pad) {
        if (pad == null) pad = 16;
        return (scroll + f - pad) * z2 / z + pad - f;
    }

    function aspectDiffers(w1, h1, w2, h2, tol) {
        if (tol == null) tol = 0.02;
        var a = w1 / h1;
        return Math.abs(a - w2 / h2) / a > tol;
    }

    function fitEdge(w, h, maxEdge) {
        var longest = Math.max(w, h);
        if (longest <= maxEdge) return { w: Math.round(w), h: Math.round(h) };
        var k = maxEdge / longest;
        return { w: Math.round(w * k), h: Math.round(h * k) };
    }

    function tabOrder(pois) {
        return pois.slice().sort(function (a, b) {
            return (a.y - b.y) || (a.x - b.x) || (a.id - b.id);
        }).map(function (p) { return p.id; });
    }

    function fixed(v, d) {
        var k = Math.pow(10, d);
        return (Math.round(v * k) / k).toFixed(d);
    }

    function formatPosition(x, y) {
        return fixed(x, 2) + '% from left · ' + fixed(y, 2) + '% from top';
    }

    function announcePosition(label, x, y) {
        return label + ', ' + fixed(x, 1) + '% from left, ' + fixed(y, 1) + '% from top';
    }

    function mergeChange(pending, change) {
        var out = {}, k;
        for (k in pending) if (Object.prototype.hasOwnProperty.call(pending, k)) out[k] = pending[k];
        for (k in change) if (Object.prototype.hasOwnProperty.call(change, k)) out[k] = change[k];
        return out;
    }

    function isStaleReply(sentSeq, latestSeq) { return sentSeq < latestSeq; }

    function newClientKey() {
        var out = '', i, n = KEY_CHARS.length;
        var c = typeof crypto !== 'undefined' && crypto && typeof crypto.getRandomValues === 'function' ? crypto : null;
        if (c) {
            var buf = new Uint8Array(24);
            c.getRandomValues(buf);
            for (i = 0; i < 24; i++) out += KEY_CHARS.charAt(buf[i] & 63);
        } else {
            for (i = 0; i < 24; i++) out += KEY_CHARS.charAt(Math.floor(Math.random() * n));
        }
        return out;
    }

    return {
        clamp: clamp, round3: round3,
        percentFromPoint: percentFromPoint, grabOffset: grabOffset, dragPercent: dragPercent,
        pointFromPercent: pointFromPercent, stepPercent: stepPercent, keyStep: keyStep,
        placeLabel: placeLabel,
        ZOOM_STEPS: ZOOM_STEPS, nextZoom: nextZoom, canStep: canStep, popoverTop: popoverTop, barState: barState, fitZoom: fitZoom, zoomScroll: zoomScroll,
        aspectDiffers: aspectDiffers, fitEdge: fitEdge, tabOrder: tabOrder,
        formatPosition: formatPosition, announcePosition: announcePosition,
        mergeChange: mergeChange, isStaleReply: isStaleReply, newClientKey: newClientKey
    };
});
