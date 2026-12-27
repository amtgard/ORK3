/*
 * The artwork of a post (Imp/studio) and a flyer (ImpPrint/index): the shapes
 * a photo can be cut to, the edges between a photo and the colour, and the
 * patterns on the colour. Everything is drawn from paths, so it is sharp at
 * any size and takes the design's own colours. The geometry of a layout is
 * ImpCore's and ImpPrintCore's; this file only draws. Pure data plus canvas calls: Node loads it for the tests.
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (!root.ImpPostArt) root.ImpPostArt = api;
})(this, function () {
    'use strict';

    // SVG path data. Each shape fills its own w x h box (ImpCore.SHAPES holds
    // the same sizes for the layout). The phoenix is traced from the Amtgard
    // phoenix, assets/images/clippy_large.png.
    var PATHS = {
        shield: 'M0 7C18 11 36 8 50 0C64 8 82 11 100 7V54C100 84 78 105 50 118C22 105 0 84 0 54Z',
        round: 'M50 0A50 50 0 1 1 50 100A50 50 0 1 1 50 0Z',
        fireball: 'M4 74C1 57 8 43 20 34C31 25 40 17 43 5C48 12 49 19 47 27C59 21 69 12 75 0C78 10 76 19 71 28C83 24 95 15 104 5C104 19 97 31 87 39'
            + 'C95 40 103 38 110 33C107 47 97 57 85 62C88 67 93 69 99 69C93 78 86 82 79 83C73 101 58 112 41 112C21 112 7 96 4 74Z',
        flame: 'M50 0C54 18 70 28 80 44C83 38 83 32 81 25C94 39 100 56 100 74C100 104 78 124 50 124C22 124 0 104 0 75C0 58 8 44 19 32C19 41 22 47 27 51C28 31 38 14 50 0Z',
        phoenix: 'M651 486l-43-7-3 4-3 9-1 10 1 9 6 11 10 11 1 3-4 1-37 7-23 7-17 9-12 10-3 6-1 10 0 8 1 9 3 6 4 7 9 8 8 4 6 0 14-6 3-4 2-6 5-4 3-4 1-8-3-9 4-5 7-1 34 1'
            + ' 19-14 19-12 28-15 1-4-1-9-12-8-10-9-7-9zM494 286l-3 0-9 2-9 1-4 3-16 18 0 7 6 9 0 3-3 1-7 0-12-3-13-7-11-9-4-7-4-9-1-15 3-11-8-9-5-10 0-15 1-10-2-1-4'
            + '-1-40 7-45 11-19 6-18 8-2 4 1 11-2 23-6 22-8 22-18 33-15 22-16 20-22 22-26 22-26 19-25 14-21 10-43 17 2 1 11 1 34-1 28-5 20-6 3 0-14 20-24 25-20 18-27'
            + ' 19-1 2 1 1 39-5 32-7 15-5 23-11 28-17 4-2-4 8-15 24-33 44-35 36-21 18-2 4 9-3 34-13 45-22 22-13-2 6-8 15-9 12-14 16 1 1 24-6 17-8 30-18 17-14 15-15 0'
            + ' 3-17 29 0 3 2 3 6-1 14-7 36-25 21-17 21-21 1 1 0 5-3 21-6 14-11 21 1 4 4 1 41-36 22-26 15-15 28-37 1 1 0 4-4 16-6 15-11 19 0 4 1 3 4 1 27-25 21-21 17'
            + '-19 26-39 4-8 9-23 8-32-1-3-9-11-10-17-10-24-4-14-5-23-2-17zM933 159l-27-20-22-13-23 2-21 0-35-4-39-8-47-15-25-11-23-12-35-20-43-30-33-27-5-1 0 6 6 13'
            + ' 14 23 12 17 16 20 34 33 0 2-11 4-19 3-27 0-29-6-2 1 0 1 2 3 17 11 15 8 18 7 30 9 24 5 2 2-10 7-20 8-37 12-31 7-42 3 7 4 38 14 46 8-1 3-10 5-28 13-18 '
            + '5-28 4-1 0 1 3 21 10 33 12 16 2 12 0 20-4 6 1-5 6-19 21-16 15-26 19-18 9-1 2 10 2 25-2 16-4 24-7 20-9 13-8 17-11 14-12 1 0-1 3-5 10-17 25-15 17-10 10-'
            + '14 10-2 0 1-2 20-18 15-16 5-9-1-1-6 1-18 9-17 6-26 6-31 5-17 0-11-3-1-1 1-3 28-14 28-21 19-20 2-5-19-1-22-3-34-12-14-8-11-8-2-3 1-2 21-3 26-7 17-7 4-2'
            + ' 0-2-5-2-27-9-23-10-19-11-2-5 4-2 21 1 27-2 17-3 30-10 17-10 2-3-2-2-14-5-7-1-20 8-7 4-9 1-1-1 8-14 0-2-28 10-12 1-13-1-5-4-1-3 0-4 4-7 7-10-8 2-10 6-'
            + '8 6-8 7-2 1-3-3 0-5 5-10 4-5 0-2-7 2-14 10-31 32-1-1 0-6 6-17 0-4-5 1-14 16-9 16-11 31-5 28 0 8 3 6 11 15 0 4-4 10 1 10 5 10 9 11 10 5 4 2 4 0 2-2-1-1'
            + '0 2-7 12-10 8-11 20-4 9-3 4-3 4 0 1 2-2 20 1 25 3 21 3 15 5 16 9 20 11 17 10 12 14 14 14 10 16 10 29 11 35 8 8 14 15 20 8 8 16 12 1 3 0 12-3 7-7 5-40 '
            + '18-16 13-11 13-5 10-1 10 3 12 4 7 8 4 5 1 3-2 5-6 8-1 4-4 4-9 6-6 5-13 5-4 9-5 25-8 13-3 12 0 19 2 2-2 4-21 10 7 2 0 1-3 0-20 2 0 3 4 2 1 2-2 0-4-5-21'
            + '-11-22 15-9 19-15 10-11 16-23 2-2 0 5-4 14-11 22-12 18-12 11 2 25-2 16-3 12-2 2-3-1-2 2-3 13-3 4-1 0-4-6-2 1-3 16-2 2-9-5-8-2-21-1-7 1-14 4-19 9-5 4-3'
            + ' 12-3 3-5 3-1 4-6 10-5 3-6 0-6 6-4 2-5 1-7-2-3 1-20 20-22 15-20 7-20 6-31 4-17 0-6 1 1 2 9 6 15 5 17 5 29 4 14 0 14-3 3 1-2 2-15 9-17 7-15 5-32 7-45 4'
            + '-19 0-22-3-3 0 0 2 7 6 20 11 20 8 26 7 21 3 43 1 14-1 18-3 3 1-2 4-26 19-16 10-17 8-29 10 1 3 11 4 23 4 21 2 39-2-4 5-17 15-24 17-3 0-27-11-30-16-38-2'
            + '5-27-22-2-4-2-13-3-17-6-18-8-12-18-16-15-17-6-10-4-18 0-10 3-20-4 2-11 16-5 10-2 5-4 7-11 8-11 3-7-3-7-4-5-4-6-8-5-12-1-10 1-11 3-13-2 0-5 5-10 15-7 1'
            + '5-3 15 0 14 2 13 6 14-2 12 2 14 8 16 8 10-6 1-13-5-8-6-1 2 2 5 5 10 6 8 14 12 7 4 13 6 18 3 7 0 17-6 7 1 6 2 4 6-1 5-6 4-11 1-1 2 9 7 14 6 5 1 10 0 5-'
            + '1 10-4 19-11 3-1 26 22 26 17 29 15 21 9-1 2-7 3-40 16-14-1-27-5-48-14-40-17-43-23-11-22-32-43-9-15-10-22-14-38-1-2-2 1-3 14-8 14-3 3-7 0-7-4-7-8-6-11-'
            + '4-22-2 2-2 13-3 8-4 5-5 0-5-6-7-21-5-10-10-10-7-4-3 0-1 1 4 12-1 8-4 14-10 19-3 15 1 14 4 10 5 6-3 1-8-3-8-5-14-13-1 1 3 18 5 16 11 18 9 8 12 9 21 8 1'
            + '5 3 17 0 11 12 10 7 16 8 15 4 17 3 19 0 15-2 10-5 3 0 29 19 25 15 34 16 39 13 2 2-18 5-39 6-61 6-67 1-26-3-18-3-18-5-14-5-12-6-15-12-8-13-2-8 0-11 6-1'
            + '6 0-2-7 2-12 11-11 13-12 25-4 2-2 0-6-4-3-5-6-17-3-13 0-20-3 2-5 13-4 6-7 5-7-1-7-5-4-6-4-11-3-15-2-1-4 6-5 16-1 13 0 17 2 11 4 14 6 11 7 11-6 1-9-4-8'
            + '-6-6-6-3 0-1 3 0 5 5 10 6 12 10 14 17 16 15 10 14 7 14 5 23 4-1 2-5 5-13 6-1 3 2 1 8 1 21-2 27-5 20-5 21-7 32-15 23-16 10-10 11-14 49 0 63-5 49-8 41-9'
            + ' 36 3 21 0 31-4 25-7 20-7 16-8 32-1 19-3 17-4 23-10 15-11 7-7 8-10 7-12 4-14 3-11 28-24 20-23 1 2 0 5-4 25 1 1 3 0 7-8 24-34 17-29 11-24 1 0 1 3-2 20 '
            + '2 1 8-9 15-22 9-15 12-24 12-41 5-20 3-28 0-32-1-15-4-32-6-25-8-23-8-20-17-33-6-9-4-3-21-1-18-3-16 12-16 9-17 5-13 2-7-1-8-4 0-2 18-18 4-6-1-2-25 10-18'
            + ' 4-39 1-12-2 0-3 8-8 12-14 7-14 0-3-1-2-5 2-12 7-17 8-15 4-28 4-9 0-4-3 3-4 5-2 1 1 1 3 5 0 17-3 14-4 17-6 11-5 22-15 2-1 1 7-7 20-8 17-6 7 0 2 4 2 20'
            + ' 0 17-3 9-2 28-12 10-6 7-7 2 0-1 5-8 17-10 13-11 12 2 1 4 0 19-3 11-4 12-7 9-8 15-17 1 0 0 6 6 2 7 2 23-2 20-4 16-6 4-2 14-14 1 6-3 9-5 9-8 9 0 2 3 0 '
            + '27-8 30-13 11-11 6-7 11-21 5-15 2-15 0-18-1-10-7-27-6-16-10-20-20-32zM574 916l-8 3-22 4-15 2-10-1 31-15zM718 854l-8 13-10 10-14 10-19 8-19 4-6 0 20-20'
            + ' 25-10zM654 831l0 5-11 19-16 18-11 10-15 9 3 1 17-2-1 3-8 5-4 1-16-2-13-4 38-31 24-26 10-6zM475 239l0 4-3 6-14 11-3 1-1-5 4-8 7-5z',
        gate: 'M0 128V54C0 30 20 11 50 0C80 11 100 30 100 54V128Z',
        tower: 'M0 0H20V14H40V0H60V14H80V0H100V34L89 46V128H11V46L0 34Z',
        banner: 'M0 0H100V128L75 112L50 128L25 112L0 128Z'
    };

    // ---- edges ----

    /*
     * An edge from (0, 0) to (len, 0) in the tile's units, repeated: each fn
     * adds its points to c from x to x + w, rising to -amp. The colour is on
     * the +y side.
     */
    var EDGES = {
        flames: { ratio: 1.5, draw: function (c, x, w, a, i) {
            var t = [1, 0.62, 0.86, 0.5][i % 4] * a;
            c.bezierCurveTo(x + w * 0.02, -t * 0.42, x + w * 0.42, -t * 0.5, x + w * 0.3, -t);
            c.bezierCurveTo(x + w * 0.72, -t * 0.74, x + w * 0.5, -t * 0.36, x + w * 0.66, -t * 0.22);
            c.bezierCurveTo(x + w * 0.8, -t * 0.3, x + w * 0.82, -t * 0.42, x + w * 0.79, -t * 0.55);
            c.bezierCurveTo(x + w * 0.98, -t * 0.4, x + w * 0.96, -t * 0.14, x + w, 0);
        } },
        battlements: { ratio: 2, draw: function (c, x, w, a) {
            c.lineTo(x + w * 0.25, 0); c.lineTo(x + w * 0.25, -a * 0.72);
            c.lineTo(x + w * 0.75, -a * 0.72); c.lineTo(x + w * 0.75, 0); c.lineTo(x + w, 0);
        } },
        waves: { ratio: 7, draw: function (c, x, w, a) {
            c.bezierCurveTo(x + w * 0.2, -a * 1.1, x + w * 0.36, -a * 1.1, x + w * 0.52, -a * 0.45);
            c.bezierCurveTo(x + w * 0.68, a * 0.2, x + w * 0.84, a * 0.35, x + w, 0);
        } },
        torn: { ratio: 3, draw: function (c, x, w, a, i) {
            var r = dice(i + 3);
            for (var n = 1; n <= 14; n++) c.lineTo(x + w * (n - (n < 14 ? r() * 0.7 : 0)) / 14, n < 14 ? -a * (0.12 + r() * 0.42) : -a * 0.2);
        } },
        points: { ratio: 1.3, draw: function (c, x, w, a) { c.lineTo(x + w / 2, -a * 0.8); c.lineTo(x + w, 0); } }
    };

    /*
     * The path of the colour's side of an edge. e: {axis: 'y' (the colour is
     * below y = e.at) or 'x' (the colour is left of e.at, or right with
     * e.right), at, amp, W, H}. shift moves the edge out over the photo.
     */
    function edgePath(c, kind, e, shift) {
        var E = EDGES[kind] || EDGES.flames;
        var len = e.axis === 'x' ? e.H : e.W, deep = (e.axis === 'x' ? e.W : e.H) * 2;
        var n = Math.max(1, Math.round(len / (e.amp * E.ratio))), w = len / n;
        c.save();
        if (e.axis === 'x') {
            c.translate(e.at, 0);
            c.rotate(Math.PI / 2);
            if (e.right) c.scale(1, -1);
        } else c.translate(0, e.at);
        c.translate(0, -(shift || 0));
        c.beginPath();
        c.moveTo(-w, deep);
        c.lineTo(-w, 0);
        for (var i = -1; i <= n; i++) E.draw(c, i * w, w, e.amp, i + 4);
        c.lineTo(len + w, deep);
        c.closePath();
        c.restore();
    }

    // ---- patterns on the colour ----

    // The same numbers every time: the preview, the size strip and the export match.
    function dice(seed) {
        seed = (seed * 7919 + 17) % 2147483647;
        return function () { seed = seed * 48271 % 2147483647; return seed / 2147483647; };
    }

    // d: {W, H, u (1% of the shorter side), x, y (the point rays and rings start
    // from), accent, light, busy [{x, y, w, h}] (words and the mark: no specks behind them)}
    function free(d, x, y) {
        return !(d.busy || []).some(function (b) { return x > b.x - 2 * d.u && x < b.x + b.w + 2 * d.u && y > b.y - 2 * d.u && y < b.y + b.h + 2 * d.u; });
    }
    var PATTERNS = {
        dots: function (c, d) {
            var g = 3.4 * d.u, r = 0.55 * d.u;
            c.fillStyle = d.accent;
            c.globalAlpha = 0.75;
            [[d.W - 7.5 * g, 1.2 * g], [1.2 * g, d.H - 5.5 * g]].forEach(function (p) {
                var at = [];
                for (var i = 0; i < 7; i++) for (var j = 0; j < 5; j++) if (free(d, p[0] + i * g, p[1] + j * g)) at.push([p[0] + i * g, p[1] + j * g]);
                if (at.length < 18) return;   // half a block of dots reads as a mistake
                c.beginPath();
                at.forEach(function (q) { c.moveTo(q[0] + r, q[1]); c.arc(q[0], q[1], r, 0, Math.PI * 2); });
                c.fill();
            });
        },
        rings: function (c, d) {
            c.strokeStyle = d.light;
            c.lineWidth = 0.35 * d.u;
            for (var i = 1, R = Math.hypot(d.W, d.H); i * 7 * d.u < R; i++) {
                c.globalAlpha = 0.2;
                c.beginPath();
                c.arc(d.x, d.y, i * 7 * d.u, 0, Math.PI * 2);
                c.stroke();
            }
        },
        rays: function (c, d) {
            var R = Math.hypot(d.W, d.H), n = 18;
            c.fillStyle = d.light;
            c.globalAlpha = 0.08;
            c.beginPath();
            for (var i = 0; i < n; i++) {
                var a = i * 2 * Math.PI / n;
                c.moveTo(d.x, d.y);
                c.lineTo(d.x + R * Math.cos(a), d.y + R * Math.sin(a));
                c.lineTo(d.x + R * Math.cos(a + Math.PI / n), d.y + R * Math.sin(a + Math.PI / n));
                c.closePath();
            }
            c.fill();
        },
        waves: function (c, d) {
            var step = 4.2 * d.u;
            c.strokeStyle = d.light;
            c.lineWidth = 0.4 * d.u;
            c.globalAlpha = 0.17;
            for (var y = -20 * d.u, i = 0; y < d.H + 20 * d.u; y += step, i++) {
                c.beginPath();
                for (var x = 0; x <= d.W + d.u; x += d.u) {
                    var t = x / d.u, v = y + d.u * (6 * Math.sin(t / 17 + i * 0.21) + 4 * Math.sin(t / 9.5 - i * 0.33));
                    if (x) c.lineTo(x, v); else c.moveTo(x, v);
                }
                c.stroke();
            }
        },
        embers: function (c, d) {
            var r = dice(11), n = Math.round(d.W * d.H / (d.u * d.u) / 130);
            for (var i = 0; i < n; i++) {
                var x = r() * d.W, y = d.H * Math.pow(r(), 0.8), s = (0.35 + 1.1 * r() * r()) * d.u, lean = (r() - 0.5) * s, a = 0.25 + 0.5 * r(), hue = r() < 0.75 ? d.accent : d.light;
                if (!free(d, x, y)) continue;
                c.globalAlpha = a;
                c.fillStyle = hue;
                c.beginPath();
                c.moveTo(x + lean, y - 1.7 * s);
                c.quadraticCurveTo(x + s, y - 0.2 * s, x, y + s);
                c.quadraticCurveTo(x - s, y - 0.2 * s, x + lean, y - 1.7 * s);
                c.fill();
            }
        },
        diamonds: function (c, d) {
            var w = 9 * d.u, h = 14 * d.u;
            c.fillStyle = d.light;
            c.globalAlpha = 0.07;
            c.beginPath();
            for (var y = 0, j = 0; y < d.H + h; y += h / 2, j++) {
                for (var x = j % 2 ? w / 2 : 0; x < d.W + w; x += w) {
                    if (j % 2) continue;
                    c.moveTo(x, y - h / 2); c.lineTo(x + w / 2, y); c.lineTo(x, y + h / 2); c.lineTo(x - w / 2, y); c.closePath();
                }
            }
            c.fill();
        },
        phoenix: function (c, d) {
            var k = 1.15 * Math.min(d.W, d.H) / 1039;
            c.fillStyle = d.accent;
            c.globalAlpha = 0.12;
            c.translate(d.W - 780 * k, d.H - 1000 * k + 6 * d.u);
            c.scale(k, k);
            c.fill(path('phoenix'), 'evenodd');
        }
    };

    var cache = {};
    function path(key) {
        if (!cache[key]) cache[key] = new Path2D(PATHS[key] || PATHS.shield);
        return cache[key];
    }

    function pattern(c, key, d) {
        if (!PATTERNS[key]) return;
        c.save();
        PATTERNS[key](c, d);
        c.restore();
    }

    // The picture on a choice, on a 160 x 112 canvas: a shape or an edge in `ink`,
    // a pattern on cols.ground. size: the shape's own box.
    function picture(cv, kind, key, ink, cols, size) {
        var c = cv.getContext('2d');
        c.setTransform(1, 0, 0, 1, 0, 0);
        c.clearRect(0, 0, 160, 112);
        c.setTransform(2, 0, 0, 2, 0, 0);
        c.fillStyle = ink;
        if (kind === 'shape') {
            var k = 52 / size.h;
            c.setTransform(2 * k, 0, 0, 2 * k, 80 - size.w * k, 4);
            c.fill(path(key), 'evenodd');
        } else if (kind === 'edge') {
            if (EDGES[key]) { edgePath(c, key, { axis: 'y', at: 36, amp: 17, W: 80, H: 56 }); c.fill(); } else c.fillRect(0, 28, 80, 28);
        } else {
            c.fillStyle = cols.ground;
            c.fillRect(0, 0, 80, 56);
            pattern(c, key, { W: 80, H: 56, u: 1.1, x: 40, y: 28, accent: cols.accent, light: cols.light || '#ffffff' });
        }
    }

    return {
        PATHS: PATHS, EDGE_KEYS: Object.keys(EDGES), PATTERN_KEYS: Object.keys(PATTERNS),
        path: path, edgePath: edgePath, pattern: pattern, picture: picture
    };
});
