/*
 * ImpCore: pure-logic helpers for the IMP post studio and upload page.
 *
 * Crop math, pixel looks, text fitting, credit rules, tag normalization, the
 * downsize step plan and a store-only zip writer; colour (tone-on-tone,
 * tinctures, the heraldry palette), photo fit and orientation, undo history,
 * layout issues and alt text. No DOM, no canvas, no
 * network: callers pass in pixel arrays, a measure function and byte arrays.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.ImpCore = factory();
})(this, function () {
    'use strict';

    // Output sizes, in display order. group: 'posts' | 'covers' | 'profile'.
    // safe: the centred area every device shows (preview guide only; the frame
    // is laid out inside it): YouTube's TV-to-phone safe area, and the
    // Facebook covers' centre (a phone crops about 265 px off each side).
    // avoid: the rect (fractions of the canvas) the platform draws over:
    // kind 'avatar' is the page's own profile picture (X and LinkedIn:
    // bottom-left), kind 'rail' the Story/Reels action buttons (right edge,
    // lower half). No text or badge goes there, while bands and panels keep
    // their full-canvas shape. circle: the platform crops to a circle
    // (preview guide only; the frame is laid out inside the circle's
    // inscribed square). frame: the size's own default frame, when it is not
    // the studio's.
    var SIZES = {
        ig_square: { w: 1080, h: 1080, label: 'Instagram square', group: 'posts' },
        ig_portrait: { w: 1080, h: 1350, label: 'Instagram portrait', group: 'posts' },
        story: { w: 1080, h: 1920, label: 'Story / Reel', group: 'posts', avoid: { x: 0.85, y: 0.45, w: 0.15, h: 0.55, kind: 'rail' } },
        landscape: { w: 1200, h: 630, label: 'Facebook / X landscape', group: 'posts' },
        ig_landscape: { w: 1080, h: 566, label: 'Instagram landscape', group: 'posts' },
        pinterest: { w: 1000, h: 1500, label: 'Pinterest pin', group: 'posts' },
        fb_cover: { w: 1640, h: 624, label: 'Facebook page cover', group: 'covers', safe: { w: 1110, h: 624 } },
        fb_event: { w: 1920, h: 1005, label: 'Facebook event cover', group: 'covers' },
        fb_group: { w: 1640, h: 856, label: 'Facebook group cover', group: 'covers', safe: { w: 1110, h: 856 } },
        x_header: { w: 1500, h: 500, label: 'X / Twitter header', group: 'covers', avoid: { x: 0, y: 0.7, w: 0.22, h: 0.3, kind: 'avatar' } },
        linkedin_banner: { w: 1584, h: 396, label: 'LinkedIn banner', group: 'covers', avoid: { x: 0, y: 0.45, w: 0.25, h: 0.55, kind: 'avatar' } },
        yt_banner: { w: 2560, h: 1440, label: 'YouTube channel banner', group: 'covers', safe: { w: 1546, h: 423 } },
        discord_banner: { w: 960, h: 540, label: 'Discord server banner', group: 'covers' },
        profile: { w: 1080, h: 1080, label: 'Profile picture', group: 'profile', circle: true, frame: 'none' }
    };
    var SIZE_GROUPS = [
        { key: 'posts', label: 'Posts' },
        { key: 'covers', label: 'Covers & banners' },
        { key: 'profile', label: 'Profile pictures' }
    ];

    // The box the frame is laid out in: the safe area, the circle's inscribed
    // square, or the whole canvas.
    function contentBox(sizeKey) {
        var z = SIZES[sizeKey] || SIZES.ig_square;
        if (z.safe) return { x: (z.w - z.safe.w) / 2, y: (z.h - z.safe.h) / 2, w: z.safe.w, h: z.safe.h };
        if (z.circle) {
            var side = Math.min(z.w, z.h) / Math.SQRT2;
            return { x: (z.w - side) / 2, y: (z.h - side) / 2, w: side, h: side };
        }
        return { x: 0, y: 0, w: z.w, h: z.h };
    }

    // The canvas rect a platform draws over (its profile picture, or the
    // Story's action rail), or null. {x, y, w, h, kind}
    function avoidRect(sizeKey) {
        var z = SIZES[sizeKey];
        if (!z || !z.avoid) return null;
        return {
            x: Math.round(z.avoid.x * z.w), y: Math.round(z.avoid.y * z.h),
            w: Math.round(z.avoid.w * z.w), h: Math.round(z.avoid.h * z.h), kind: z.avoid.kind || 'avatar'
        };
    }

    function rectsOverlap(a, b) { return !!a && !!b && a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h; }

    // The largest part of R clear of A (with a gap g): R cut above A, or to
    // the left or the right of it, whichever keeps the most area. R when they
    // don't meet; null when nothing is left.
    function clearOf(R, A, g) {
        if (!rectsOverlap(R, A)) return R;
        g = g || 0;
        var cands = [
            { x: R.x, y: R.y, w: R.w, h: A.y - g - R.y },                          // above
            { x: R.x, y: R.y, w: A.x - g - R.x, h: R.h },                          // to its left
            { x: A.x + A.w + g, y: R.y, w: R.x + R.w - (A.x + A.w + g), h: R.h }  // to its right
        ].filter(function (c) { return c.w > 0 && c.h > 0; });
        if (!cands.length) return null;
        cands.sort(function (a, b) { return b.w * b.h - a.w * a.h; });
        return cands[0];
    }

    var ELLIPSIS = '…';

    function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }

    // ---- crop ----

    // The largest width/height with the output's aspect ratio that fits the image.
    function maxCropSize(imgW, imgH, outW, outH) {
        var r = outW / outH;
        if (imgW / imgH > r) return { w: imgH * r, h: imgH };
        return { w: imgW, h: imgW / r };
    }

    function placeCrop(x, y, w, h, imgW, imgH) {
        return {
            x: clamp(x, 0, Math.max(0, imgW - w)),
            y: clamp(y, 0, Math.max(0, imgH - h)),
            w: w,
            h: h
        };
    }

    // Largest output-ratio rectangle with the focal point (fx, fy in 0..1) at
    // its middle, or at the point `at` ({x, y} in 0..1), as near as the photo allows.
    function initialCrop(imgW, imgH, outW, outH, fx, fy, at) {
        var s = maxCropSize(imgW, imgH, outW, outH);
        fx = isFinite(fx) ? clamp(fx, 0, 1) : 0.5;
        fy = isFinite(fy) ? clamp(fy, 0, 1) : 0.5;
        return placeCrop(fx * imgW - s.w * (at ? at.x : 0.5), fy * imgH - s.h * (at ? at.y : 0.5), s.w, s.h, imgW, imgH);
    }

    // A crop made for one shape of frame, for another (outW x outH): the same
    // middle and the same zoom, inside the photo. Itself when the shape is the same.
    function fitCrop(crop, imgW, imgH, outW, outH) {
        if (Math.abs(crop.w / crop.h - outW / outH) < 0.005 * outW / outH) return crop;
        var zoom = crop.w / maxCropSize(imgW, imgH, crop.w, crop.h).w, max = maxCropSize(imgW, imgH, outW, outH);
        return placeCrop(crop.x + crop.w / 2 - max.w * zoom / 2, crop.y + crop.h / 2 - max.h * zoom / 2, max.w * zoom, max.h * zoom, imgW, imgH);
    }

    function panCrop(crop, dx, dy, imgW, imgH) {
        return placeCrop(crop.x + (dx || 0), crop.y + (dy || 0), crop.w, crop.h, imgW, imgH);
    }

    // factor > 1 zooms in (the crop shrinks); the source point (cx, cy) stays put.
    // Zoom-out stops at the full image; zoom-in stops at crop.w = outW / 4. When
    // the image is too small for even that, the full-image limit wins.
    function zoomCrop(crop, factor, cx, cy, imgW, imgH, outW, outH) {
        var max = maxCropSize(imgW, imgH, outW, outH);
        var minW = Math.min(outW / 4, max.w);
        var w = clamp(crop.w / (factor > 0 ? factor : 1), minW, max.w);
        var h = w * outH / outW;
        var k = w / crop.w;
        return placeCrop(cx - (cx - crop.x) * k, cy - (cy - crop.y) * k, w, h, imgW, imgH);
    }

    // ---- looks ----

    function parseHex(hex) {
        var m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        var n = m ? parseInt(m[1], 16) : 0x14285a;
        return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
    }

    function num(v, lo, hi, dflt) {
        v = +v;
        return isFinite(v) ? clamp(v, lo, hi) : dflt;
    }

    // Warm split-tone sepia: shadows to a warm umber, mid-tones to a tan,
    // highlights to cream (a three-stop luminance ramp; the old matrix
    // muddied the mid-tones). Duotone: shadows to the chosen dark (the banner
    // colour, darkened to 28% L at most), highlights to a warm off-white.
    var SEPIA_RAMP = [[46, 31, 20], [160, 118, 74], [247, 234, 208]];
    var DUO_LIGHT = '#f3ecdf';

    function ramp3(stops, t) {
        var a, b, u;
        if (t <= 0.5) { a = stops[0]; b = stops[1]; u = t / 0.5; } else { a = stops[1]; b = stops[2]; u = (t - 0.5) / 0.5; }
        return [a[0] + (b[0] - a[0]) * u, a[1] + (b[1] - a[1]) * u, a[2] + (b[2] - a[2]) * u];
    }

    // The duotone's dark end: the colour with its HSL lightness held to 22% at
    // most, so a light pick (or, argent) still gives a two-tone with depth.
    function duotoneDark(hex) {
        var h = hexToHsl(hex);
        return hslToHex(h[0], h[1], Math.min(h[2], 0.22));
    }

    // Mutates RGBA data in place; alpha is never touched. The look (kind) is
    // mixed in by strength (default 1); then saturation (-1..1), warmth
    // (-1..1), brightness then contrast. kinds: none | sepia (warm split tone)
    // | bw | tint (black -> tint -> white) | duotone (look.dark -> warm
    // off-white). Writes go straight into the Uint8ClampedArray, which clamps
    // and rounds.
    function applyLook(data, look) {
        look = look || {};
        var kind = look.kind || 'none';
        var s = num(look.strength, 0, 1, 1);
        var b = num(look.brightness, -1, 1, 0) * 255;
        var c = num(look.contrast, -1, 1, 0) * 255;
        var sat = num(look.saturation, -1, 1, 0);
        var warm = num(look.warmth, -1, 1, 0);
        var f = (259 * (c + 255)) / (255 * (259 - c));
        var tc = parseHex(look.tint);
        var dd = parseHex(duotoneDark(look.dark || '#14285a')), dl = parseHex(DUO_LIGHT);
        var hasLook = kind !== 'none' && s > 0;
        if (!hasLook && b === 0 && c === 0 && sat === 0 && warm === 0) return data;

        for (var i = 0; i + 3 < data.length; i += 4) {
            var r = data[i], g = data[i + 1], bl = data[i + 2];
            if (hasLook) {
                var nr, ng, nb, L, q;
                if (kind === 'sepia') {
                    q = ramp3(SEPIA_RAMP, (0.2126 * r + 0.7152 * g + 0.0722 * bl) / 255);
                    nr = q[0]; ng = q[1]; nb = q[2];
                } else if (kind === 'duotone') {
                    L = (0.2126 * r + 0.7152 * g + 0.0722 * bl) / 255;
                    nr = dd[0] + (dl[0] - dd[0]) * L;
                    ng = dd[1] + (dl[1] - dd[1]) * L;
                    nb = dd[2] + (dl[2] - dd[2]) * L;
                } else if (kind === 'bw') {
                    nr = ng = nb = 0.2126 * r + 0.7152 * g + 0.0722 * bl;
                } else if (kind === 'tint') {
                    L = 0.2126 * r + 0.7152 * g + 0.0722 * bl;
                    if (L <= 127.5) {
                        var t = L / 127.5;
                        nr = tc[0] * t; ng = tc[1] * t; nb = tc[2] * t;
                    } else {
                        var u = (L - 127.5) / 127.5;
                        nr = tc[0] + (255 - tc[0]) * u;
                        ng = tc[1] + (255 - tc[1]) * u;
                        nb = tc[2] + (255 - tc[2]) * u;
                    }
                } else {
                    nr = r; ng = g; nb = bl;
                }
                if (nr > 255) nr = 255;
                if (ng > 255) ng = 255;
                if (nb > 255) nb = 255;
                r = r + (nr - r) * s;
                g = g + (ng - g) * s;
                bl = bl + (nb - bl) * s;
            }
            if (sat !== 0) {
                var Y = 0.2126 * r + 0.7152 * g + 0.0722 * bl;
                r = Y + (r - Y) * (1 + sat);
                g = Y + (g - Y) * (1 + sat);
                bl = Y + (bl - Y) * (1 + sat);
            }
            if (warm !== 0) { r += 40 * warm; g += 8 * warm; bl -= 40 * warm; }
            if (b !== 0) { r += b; g += b; bl += b; }
            if (c !== 0) {
                r = clamp(r, 0, 255); g = clamp(g, 0, 255); bl = clamp(bl, 0, 255);
                r = f * (r - 128) + 128;
                g = f * (g - 128) + 128;
                bl = f * (bl - 128) + 128;
            }
            data[i] = r;
            data[i + 1] = g;
            data[i + 2] = bl;
        }
        return data;
    }

    // Is the look a no-op (the preview can then draw the photo as it is)?
    function lookIsNeutral(l) {
        l = l || {};
        return (!l.kind || l.kind === 'none' || !(l.strength > 0)) && !+l.brightness && !+l.contrast && !+l.saturation && !+l.warmth;
    }

    // The legibility scrim over the photo region R: a black gradient rising
    // from the bottom (or falling from the top) over 60% of the region, or a
    // flat wash ('full'). amount 0..0.8. -> {x0,y0,x1,y1, rect, stops:[[t, alpha]]} | null
    function scrimSpec(mode, amount, R) {
        var a = num(amount, 0, 0.8, 0);
        if (!R || !(a > 0) || (mode !== 'bottom' && mode !== 'top' && mode !== 'full')) return null;
        if (mode === 'full') {
            return { rect: { x: R.x, y: R.y, w: R.w, h: R.h }, x0: R.x, y0: R.y, x1: R.x, y1: R.y + R.h, stops: [[0, a], [1, a]] };
        }
        var h = R.h * 0.6;
        var stops = [[0, a], [0.4, a * 0.62], [1, 0]];
        if (mode === 'bottom') {
            return { rect: { x: R.x, y: R.y + R.h - h, w: R.w, h: h }, x0: R.x, y0: R.y + R.h, x1: R.x, y1: R.y + R.h - h, stops: stops };
        }
        return { rect: { x: R.x, y: R.y, w: R.w, h: h }, x0: R.x, y0: R.y, x1: R.x, y1: R.y + h, stops: stops };
    }

    // The vignette over R: a radial darkening from 45% of the half-diagonal
    // out to the corners. amount 0..1 -> {cx, cy, r0, r1, rect, stops} | null
    function vignetteSpec(amount, R) {
        var a = num(amount, 0, 1, 0);
        if (!R || !(a > 0)) return null;
        var r1 = Math.hypot(R.w, R.h) / 2;
        return { cx: R.x + R.w / 2, cy: R.y + R.h / 2, r0: r1 * 0.45, r1: r1, rect: { x: R.x, y: R.y, w: R.w, h: R.h }, stops: [[0, 0], [1, 0.7 * a]] };
    }

    // ---- text ----

    // A string's user-perceived characters (grapheme clusters): an emoji, a
    // flag or a letter with its combining marks is one. Every break, clamp
    // and glyph-by-glyph draw goes by these, never by UTF-16 code units, so
    // no line ever ends in half a surrogate pair. Intl.Segmenter where the
    // engine has it; else code points (Array.from keeps pairs whole).
    var segmenter = null;
    try {
        if (typeof Intl === 'object' && Intl.Segmenter) segmenter = new Intl.Segmenter('und', { granularity: 'grapheme' });
    } catch (e) { segmenter = null; }
    function graphemes(text) {
        var s = String(text == null ? '' : text);
        if (!s) return [];
        // Plain ASCII never combines, so skip the (slow) segmenter for it.
        if (/^[\x20-\x7e]*$/.test(s)) return s.split('');
        if (segmenter) {
            var out = [];
            var it = segmenter.segment(s)[Symbol.iterator]();
            for (var r = it.next(); !r.done; r = it.next()) out.push(r.value.segment);
            return out;
        }
        return Array.from(s);
    }
    // The first n graphemes of a string (a length clamp that never splits one).
    function clampText(text, n) {
        var g = graphemes(text);
        return g.length > n ? g.slice(0, n).join('') : String(text == null ? '' : text);
    }

    // Greedy word wrap; a word wider than maxW is hard-broken between graphemes.
    function wrapWords(measure, words, maxW, px) {
        var lines = [];
        var line = '';
        for (var i = 0; i < words.length; i++) {
            var w = words[i];
            var cand = line ? line + ' ' + w : w;
            if (measure(cand, px) <= maxW) { line = cand; continue; }
            if (line) lines.push(line);
            line = '';
            if (measure(w, px) > maxW) {
                var g = graphemes(w);
                while (g.length > 1 && measure(g.join(''), px) > maxW) {
                    var n = 1;
                    while (n < g.length && measure(g.slice(0, n + 1).join(''), px) <= maxW) n++;
                    lines.push(g.slice(0, n).join(''));
                    g = g.slice(n);
                }
                w = g.join('');
            }
            line = w;
        }
        if (line) lines.push(line);
        return lines;
    }

    function ellipsize(measure, text, maxW, px) {
        // The longest prefix that fits (a longer prefix is never narrower).
        var g = graphemes(text), lo = 0, hi = g.length;
        while (lo < hi) {
            var mid = (lo + hi + 1) >> 1;
            if (measure(g.slice(0, mid).join('') + ELLIPSIS, px) <= maxW) lo = mid; else hi = mid - 1;
        }
        g = g.slice(0, lo);
        return g.join('').replace(/\s+$/, '') + ELLIPSIS;
    }

    // Steps the size down 2px at a time (ending exactly at minPx) until the text
    // wraps into maxLines; at minPx the last line is ellipsized if it still won't.
    function fitText(measure, text, maxW, maxLines, startPx, minPx) {
        var words = String(text == null ? '' : text).split(/\s+/).filter(Boolean);
        if (!words.length) return { px: startPx, lines: [] };
        maxLines = Math.max(1, maxLines | 0);
        if (minPx > startPx) minPx = startPx;
        var px = startPx;
        for (;;) {
            var lines = wrapWords(measure, words, maxW, px);
            if (lines.length <= maxLines) return { px: px, lines: lines };
            if (px <= minPx) {
                var keep = lines.slice(0, maxLines - 1);
                keep.push(ellipsize(measure, lines.slice(maxLines - 1).join(' '), maxW, px));
                return { px: px, lines: keep };
            }
            px = Math.max(minPx, px - 2);
        }
    }

    // ---- layouts (output pixels; pure, shared by preview and export) ----

    // The studio's layouts, in picker order. fields: the text fields a layout
    // sets (the sidebar shows only these); title is the on-canvas editable one
    // (the award card's title is the name). band: a full-width band whose shield
    // placement can be on it, breaking out of it, or in the corner. poster: the
    // headline layouts (posterLayout), the studio's defaults. retired: no longer
    // offered in the picker, still drawn for a post that was saved with it.
    var LAYOUTS = [
        { key: 'poster_event', label: 'Event', poster: true, fields: ['title', 'when', 'place'] },
        { key: 'poster_headline', label: 'Headline', poster: true, fields: ['title', 'subtitle'] },
        { key: 'poster_award', label: 'Award', poster: true, fields: ['eyebrow', 'title', 'award'] },
        { key: 'lower_third', label: 'Banner along the bottom', band: true, fields: ['title'] },
        { key: 'top_banner', label: 'Top banner', band: true, retired: true, fields: ['title'] },
        { key: 'side_panel', label: 'Side panel', retired: true, fields: ['title', 'subtitle'] },
        { key: 'crest_card', label: 'Crest title card', retired: true, fields: ['title', 'subtitle'] },
        { key: 'event_card', label: 'Event card', band: true, retired: true, fields: ['title', 'date', 'place'] },
        { key: 'award_card', label: 'Award card', retired: true, fields: ['rank', 'title', 'award'] },
        { key: 'corner_tag', label: 'Corner tag', retired: true, fields: [] },
        { key: 'split', label: 'Photo beside color', fields: ['title', 'subtitle'] },
        { key: 'shape', label: 'Photo in a shape', art: true, shape: true },
        { key: 'bleed', label: 'Big shape off the edge', art: true, shape: true },
        { key: 'spotlight', label: 'Shape spotlight', art: true, shape: true },
        { key: 'banners', label: 'Three banners', art: true },
        { key: 'edge', label: 'Photo with a cut edge', art: true, edge: true },
        { key: 'notch', label: 'Notched frame', art: true },
        { key: 'block', label: 'Color block', art: true },
        { key: 'prints', label: 'Tilted print', art: true },
        { key: 'letters', label: 'Photo in the letters', art: true },
        { key: 'plaque', label: 'Paper plaque', art: true },
        { key: 'watermark', label: 'Small logo in the corner', retired: true, fields: [] },
        { key: 'none', label: 'Just the photo', fields: [] }
    ];
    var LAYOUT_BY_KEY = {};
    // The art layouts take any of these sets of words, so changing the picture
    // never loses what was typed: the fields of the headline layout each is named for.
    var WORDS = { event: ['title', 'when', 'place'], headline: ['title', 'subtitle'], award: ['eyebrow', 'title', 'award'] };
    LAYOUTS.forEach(function (l) {
        LAYOUT_BY_KEY[l.key] = l;
        if (l.art) l.fields = WORDS.headline;
    });
    function fieldsOf(layout, words) {
        var l = LAYOUT_BY_KEY[layout];
        return !l ? [] : l.art ? WORDS[words] || WORDS.headline : l.fields;
    }
    // The shapes a photo can be cut to: their proportions (ImpPostArt.PATHS has
    // the drawing), the point the photo's subject goes to, and how much may run
    // off the picture (a tenth unless it says), as fractions.
    var SHAPES = [
        { key: 'shield', label: 'Shield', w: 100, h: 118, fx: 0.5, fy: 0.44 },
        { key: 'round', label: 'Round shield', w: 100, h: 100, fx: 0.5, fy: 0.5 },
        { key: 'fireball', label: 'Fireball', w: 110, h: 112, fx: 0.42, fy: 0.55, cutX: 0.05, cutY: 0.03 },
        { key: 'flame', label: 'Flame', w: 100, h: 124, fx: 0.5, fy: 0.6, cutX: 0.1, cutY: 0.03 },
        { key: 'phoenix', label: 'Phoenix', w: 1000, h: 1039, fx: 0.52, fy: 0.42, cutX: 0.03, cutY: 0.03 },
        { key: 'gate', label: 'Castle gate', w: 100, h: 128, fx: 0.5, fy: 0.5 },
        { key: 'tower', label: 'Tower', w: 100, h: 128, fx: 0.5, fy: 0.5, cutX: 0.1, cutY: 0.02 },
        { key: 'banner', label: 'Banner', w: 100, h: 128, fx: 0.5, fy: 0.45 }
    ];
    var EDGES = [
        { key: 'flames', label: 'Flames' }, { key: 'battlements', label: 'Castle wall' }, { key: 'waves', label: 'Wave' },
        { key: 'torn', label: 'Torn paper' }, { key: 'points', label: 'Points' }
    ];
    var PATTERNS = [
        { key: 'none', label: 'None' }, { key: 'dots', label: 'Dots' }, { key: 'rings', label: 'Rings' }, { key: 'rays', label: 'Rays' },
        { key: 'waves', label: 'Lines' }, { key: 'embers', label: 'Embers' }, { key: 'diamonds', label: 'Diamonds' }, { key: 'phoenix', label: 'Phoenix' }
    ];
    function shapeOf(key) {
        for (var i = 0; i < SHAPES.length; i++) if (SHAPES[i].key === key) return SHAPES[i];
        return SHAPES[0];
    }
    // The round-1 frames are the lower third's two badge placements.
    var LEGACY_FRAMES = {
        banner_left: { layout: 'lower_third', placement: 'band' },
        banner_crest_right: { layout: 'lower_third', placement: 'break' }
    };

    var CAP = 0.7;            // cap height per em, for the cap-height rules
    var RANK_TRACK = 0.12;    // rank-line tracking in em (+120)
    var BAND_H = { S: 130, M: 160, L: 200 };        // fixed band heights at s = 1
    var EVENT_BAND_H = { S: 170, M: 200, L: 240 };  // the event card's band holds a date tile and a place line
    var SHIELD_K = { S: 0.8, M: 1, L: 1.22 };
    var BREAK_K = { S: 1.6, M: 1.7, L: 1.8 };  // breaking out: x band height
    var TITLE_LEAD = 1.4;     // the title is always at least 1.4x any group-name text
    var CREDIT_FLOOR = 26;    // the credit's smallest size at s = 1 (2.4% of 1080)

    // Legibility floors at 1080 (scaled by s): any text 16, tracked caps 20,
    // a band's kicker rank 22 and name 30; lockup names 22.
    function floors(s) {
        return {
            text: Math.max(11, Math.round(16 * s)),
            caps: Math.max(11, Math.round(20 * s)),
            kickRank: Math.max(11, Math.round(22 * s)),
            kickName: Math.max(12, Math.round(30 * s)),
            name: Math.max(12, Math.round(22 * s))
        };
    }

    // Does a fitText result hold every non-space character of the text?
    function fitsWhole(fit, text) {
        return fit.lines.join('').replace(/\s/g, '') === String(text).replace(/\s/g, '');
    }

    function blockH(n, px, lineK) { return n ? (n - 1) * px * lineK + px * 1.2 : 0; }

    // fitText with a height limit too: steps down to minPx; if it still won't fit,
    // keeps as many lines at minPx as the height holds (cut: true when text is lost).
    function fitBox(measure, text, maxW, maxH, maxLines, startPx, minPx, lineK) {
        lineK = lineK || 1.14;
        var words = String(text == null ? '' : text).split(/\s+/).filter(Boolean);
        if (!words.length) return { px: startPx, lines: [], cut: false };
        if (minPx > startPx) minPx = startPx;
        for (var px = startPx; ; px = Math.max(minPx, px - 2)) {
            var lines = wrapWords(measure, words, maxW, px);
            if (lines.length <= maxLines && blockH(lines.length, px, lineK) <= maxH + 0.01) return { px: px, lines: lines, cut: false };
            if (px <= minPx) break;
        }
        var n = Math.min(maxLines, Math.floor((maxH - minPx * 1.2) / (minPx * lineK) + 1e-9) + 1);
        if (n < 1) return { px: minPx, lines: [], cut: true };
        var f = fitText(measure, text, maxW, n, minPx, minPx);
        f.cut = !fitsWhole(f, text);
        return f;
    }

    // Credit fitting: shrink to the floor on one line, then wrap to more
    // lines at the largest size that fits. Never ellipsized, never dropped.
    function fitCredit(measure, text, maxW, startPx, minPx) {
        var fit = fitText(measure, text, maxW, 1, startPx, minPx);
        for (var n = 2; !fitsWhole(fit, text) && n <= 40; n++) fit = fitText(measure, text, maxW, n, startPx, minPx);
        return fit;
    }

    function badgeBox(badge, targetH, maxW) {
        if (!badge || !(badge.w > 0) || !(badge.h > 0)) return null;
        var a = badge.w / badge.h;
        var h = targetH, w = h * a;
        if (w > maxW) { w = maxW; h = w / a; }
        return { w: w, h: h };
    }

    function widest(measure, lines, px) {
        var m = 0;
        for (var i = 0; i < lines.length; i++) m = Math.max(m, measure(lines[i], px));
        return m;
    }

    // A text block: lines from `top`; baselines at top + 0.92px + i*lineH; the
    // box covers ascenders to descenders. anchorX is the aligned edge (or the
    // centre). ink: what it sits on ('fill' | 'photo' | 'tint' | 'tile').
    // track: tracked caps (rank lines, the date's month, the crest card's
    // name line); face 'display' sets tracked caps in the chosen face.
    function textBlock(measure, fit, lineH, align, anchorX, top, role, ink, face) {
        var w = widest(measure, fit.lines, fit.px);
        var h = fit.lines.length ? (fit.lines.length - 1) * lineH + fit.px * 1.2 : 0;
        var x0 = align === 'right' ? anchorX - w : (align === 'center' ? anchorX - w / 2 : anchorX);
        var tracked = role === 'rank' || role === 'mon' || role === 'awardRank' || role === 'when' || role === 'eyebrow' || face === 'display';
        return {
            role: role || '', ink: ink || 'fill', px: fit.px, lineH: lineH, lines: fit.lines, align: align, x: anchorX, top: top,
            track: tracked ? RANK_TRACK : 0, face: face || (tracked ? 'text' : ''),
            cut: !!fit.cut,
            box: { x: x0, y: top, w: w, h: h }
        };
    }

    function shiftBlock(b, dx, dy) {
        b.x += dx; b.top += dy; b.box.x += dx; b.box.y += dy;
        return b;
    }

    // The badge art at height artH (width capped at maxW), with its backing:
    // ring/disc = a circle 1.12x the art's longer side; plate = a rounded
    // rectangle with an 8% pad. w/h are the outer size (what nothing may touch).
    function shieldGeom(badge, artH, maxW, backing) {
        var a = badgeBox(badge, artH, maxW);
        if (!a) return null;
        backing = backing || 'none';
        // In a circle the art's longer side is the target, so wide art doesn't balloon it.
        if ((backing === 'ring' || backing === 'disc') && a.w > a.h) a = { w: artH, h: artH * a.h / a.w };
        var w = a.w, h = a.h;
        if (backing === 'ring' || backing === 'disc') {
            var d = Math.max(a.w, a.h) * 1.12;
            w = Math.max(d, a.w); h = Math.max(d, a.h);
        } else if (backing === 'plate') {
            var p = Math.max(a.w, a.h) * 0.08;
            w = a.w + 2 * p; h = a.h + 2 * p;
        } else {
            backing = 'none';
        }
        return { w: w, h: h, backing: backing, art: { dx: (w - a.w) / 2, dy: (h - a.h) / 2, w: a.w, h: a.h } };
    }
    function scaleGeom(badge, g, k, backing) {
        return g ? shieldGeom(badge, g.art.h * k, g.art.w * k * 1.0001 + 0.0001, backing) : null;
    }
    function placeShield(g, x, y, alpha) {
        return { x: x, y: y, w: g.w, h: g.h, backing: g.backing, alpha: alpha || 1, art: { x: x + g.art.dx, y: y + g.art.dy, w: g.art.w, h: g.art.h } };
    }

    // The rank line: uppercase (set as small caps), tracked, at half the name's
    // cap height, never under the caps floor (and never over the name); wraps
    // rather than lose text.
    function rankFit(ms, rank, maxW, namePx, s) {
        var t = String(rank || '').trim().toUpperCase();
        if (!t) return null;
        var F = floors(s);
        var px = Math.min(namePx, Math.max(Math.round(namePx * 0.5), F.caps));
        var f = fitCredit(ms.rank, t, maxW, px, Math.min(px, F.caps));
        f.text = t;
        return f;
    }

    /*
     * The group lockup (shield + rank line + name line), laid out at (0,0).
     *   A horizontal: name cap height 0.30x the shield's height (never under
     *     0.22x), at most 4x the shield's width a line and 2 lines, gap 0.25x
     *     the shield's width, the text centred on the shield's top 55%. null
     *     when it can't hold the name: the caller switches to B.
     *   B stacked: the shield over the rank and name lines (centred, or flush
     *     left in a left-aligned column); the name about 2.2x the shield's
     *     width; gap 0.2x the shield's height.
     * opt.nameCap: the largest name size allowed (the title must lead by 1.4x);
     *   a shield too big for it is shrunk so the 0.22x rule still holds.
     * wm null = the shield alone. No badge: the text alone (B, no gap).
     * Returns {arr, w, h, shield|null, texts[], namePx}.
     */
    function lockup(ms, badge, artH, wm, arr, maxW, backing, s, ink, opt) {
        opt = opt || {};
        var F = floors(s);
        var cap = opt.nameCap > 0 ? opt.nameCap : Infinity;
        if (wm && cap < F.name) wm = null;   // no room for a legible name under the title: shield alone
        if (wm && isFinite(cap)) artH = Math.min(artH, Math.max(cap, F.name) * CAP / 0.22);
        var g = shieldGeom(badge, artH, artH * 1.6, backing);
        if (!wm) {
            if (!g) return null;
            return { arr: arr, w: g.w, h: g.h, shield: placeShield(g, 0, 0), texts: [], namePx: 0 };
        }
        var ghost = !g;
        var sw = ghost ? artH * 0.85 : g.w, ah = ghost ? artH : g.art.h;
        var nameMin = Math.max(F.name, Math.round(0.22 * ah / CAP));
        var nameMax = Math.min(cap, Math.max(nameMin, Math.round(0.32 * ah / CAP)));
        if (nameMax < nameMin) nameMin = nameMax;
        var rk, nf, rankH, between, nameH, top, texts;
        if (arr === 'A' && !ghost) {
            var gap = 0.25 * sw;
            var tw = Math.min(4 * sw, maxW - sw - gap);
            if (tw < sw * 0.8) return null;
            nf = fitText(ms.name, wm.name, tw, 2, Math.min(nameMax, Math.max(nameMin, Math.round(0.30 * ah / CAP))), nameMin);
            if (!fitsWhole(nf, wm.name)) return null;
            rk = rankFit(ms, wm.rank, tw, nf.px, s);
            rankH = rk ? blockH(rk.lines.length, rk.px, 1.2) : 0;
            between = rk ? rk.px * 0.35 : 0;
            nameH = blockH(nf.lines.length, nf.px, 1.08);
            var th = rankH + between + nameH;
            top = g.art.dy + 0.275 * ah - th / 2;
            var dy = Math.max(0, -top);
            var tx = sw + gap;
            texts = [];
            if (rk) texts.push(textBlock(ms.rank, rk, rk.px * 1.2, 'left', tx, top + dy, 'rank', ink));
            texts.push(textBlock(ms.name, nf, nf.px * 1.08, 'left', tx, top + dy + rankH + between, 'name', ink));
            var tw2 = 0;
            texts.forEach(function (b) { tw2 = Math.max(tw2, b.box.w); });
            return {
                arr: 'A', w: tx + tw2, h: Math.max(g.h + dy, top + dy + th),
                shield: placeShield(g, 0, dy), texts: texts, namePx: nf.px
            };
        }
        // B: stacked
        var probe = ms.name(wm.name, 100);
        var px = probe > 0 ? Math.round(100 * 2.2 * sw / probe) : nameMax;
        px = clamp(px, nameMin, nameMax);
        nf = fitText(ms.name, wm.name, maxW, 2, px, nameMin);
        if (!fitsWhole(nf, wm.name)) nf = fitCredit(ms.name, wm.name, maxW, px, nameMin);
        rk = rankFit(ms, wm.rank, maxW, nf.px, s);
        rankH = rk ? blockH(rk.lines.length, rk.px, 1.2) : 0;
        between = rk ? rk.px * 0.35 : 0;
        nameH = blockH(nf.lines.length, nf.px, 1.08);
        var nameW = widest(ms.name, nf.lines, nf.px);
        var rankW = rk ? widest(ms.rank, rk.lines, rk.px) : 0;
        var w = Math.max(ghost ? 0 : sw, nameW, rankW);
        var left = opt.align === 'left';
        var ax = left ? 0 : w / 2, al = left ? 'left' : 'center';
        top = ghost ? 0 : g.h + 0.2 * ah;
        texts = [];
        if (rk) texts.push(textBlock(ms.rank, rk, rk.px * 1.2, al, ax, top, 'rank', ink));
        texts.push(textBlock(ms.name, nf, nf.px * 1.08, al, ax, top + rankH + between, 'name', ink));
        return {
            arr: 'B', w: w, h: top + rankH + between + nameH,
            shield: ghost ? null : placeShield(g, left ? 0 : w / 2 - sw / 2, 0), texts: texts, namePx: nf.px
        };
    }
    // A preferred, B when A can't hold the name; B stays B.
    function bestLockup(ms, badge, artH, wm, prefer, maxW, backing, s, ink, opt) {
        var lk = prefer === 'A' ? lockup(ms, badge, artH, wm, 'A', maxW, backing, s, ink, opt) : null;
        if (!lk) lk = lockup(ms, badge, artH, wm, 'B', maxW, backing, s, ink, opt);
        // Too wide even stacked (a long one-word name): shrink until it fits.
        for (var k = 0.85; lk && lk.w > maxW + 0.01 && k > 0.3; k -= 0.15) lk = lockup(ms, badge, artH * k, wm, 'B', maxW, backing, s, ink, opt);
        if (lk && lk.w > maxW + 0.01) lk = lockup(ms, badge, artH * 0.3, null, 'B', maxW, backing, s, ink, opt);
        return lk;
    }
    function moveLockup(lk, x, y) {
        if (!lk) return lk;
        if (lk.shield) {
            lk.shield.x += x; lk.shield.y += y; lk.shield.art.x += x; lk.shield.art.y += y;
        }
        lk.texts.forEach(function (b) { shiftBlock(b, x, y); });
        lk.x = x; lk.y = y;
        return lk;
    }
    // moveLockup() places one laid out at 0, 0; this moves one already placed.
    function nudgeLockup(lk, dx, dy) {
        var x = lk.x + dx, y = lk.y + dy;
        moveLockup(lk, dx, dy);
        lk.x = x; lk.y = y;
    }

    // C: the rank and name as one line of the band's grid (two faces on one
    // baseline), or two lines when one won't fit. Name 30-36 px at 1080
    // (never over nameCap), rank 22+. null when nameCap is under the floor.
    // place(top) returns the blocks.
    function kicker(ms, wm, maxW, s, align, anchorX, nameCap) {
        var F = floors(s);
        var rankT = String(wm.rank || '').trim().toUpperCase();
        var nmin = F.kickName;
        var start = Math.min(Math.round(36 * s), nameCap > 0 ? Math.floor(nameCap) : Infinity);
        if (start < nmin) return null;
        for (var px = start; px >= nmin; px = px - 2 < nmin && px > nmin ? nmin : px - 2) {
            var rp = Math.min(px, Math.max(Math.round(px * 0.55), F.kickRank));
            var sp = rankT ? px * 0.45 : 0;
            var rw = rankT ? ms.rank(rankT, rp) : 0;
            var nw = ms.name(wm.name, px);
            if (rw + sp + nw <= maxW) {
                return {
                    h: px * 1.2, namePx: px,
                    place: (function (px, rp, rw, nw, sp) {
                        return function (top) {
                            var out = [];
                            // Centred: the whole line is centred; its two runs are set left to right.
                            var a = align === 'center' ? 'left' : align;
                            var x0 = align === 'center' ? anchorX - (rw + sp + nw) / 2 : anchorX;
                            var nameX = a === 'right' ? x0 : x0 + rw + sp;
                            if (rankT) out.push(textBlock(ms.rank, { px: rp, lines: [rankT] }, rp * 1.2, a, a === 'right' ? x0 - nw - sp : x0, top + (px - rp) * 0.92, 'rank'));
                            out.push(textBlock(ms.name, { px: px, lines: [wm.name] }, px * 1.2, a, nameX, top, 'name'));
                            return out;
                        };
                    })(px, rp, rw, nw, sp)
                };
            }
        }
        var rk = rankT ? fitCredit(ms.rank, rankT, maxW, F.kickRank, F.kickRank) : null;
        var nf = fitCredit(ms.name, wm.name, maxW, nmin, nmin);
        var rH = rk ? blockH(rk.lines.length, rk.px, 1.2) + 4 * s : 0;
        return {
            h: rH + blockH(nf.lines.length, nf.px, 1.1), namePx: nf.px,
            place: function (top) {
                var out = [];
                if (rk) out.push(textBlock(ms.rank, rk, rk.px * 1.2, align, anchorX, top, 'rank'));
                out.push(textBlock(ms.name, nf, nf.px * 1.1, align, anchorX, top + rH, 'name'));
                return out;
            }
        };
    }

    // The crest card's group line: rank and name as one line of tracked caps
    // (the name in the chosen face at namePx, the rank at 0.55x it), or two
    // lines when one won't fit. place(top) returns the blocks.
    function capsLine(ms, wm, maxW, namePx, s, align, anchorX, ink) {
        var F = floors(s);
        var rankT = String(wm.rank || '').trim().toUpperCase();
        var nameT = String(wm.name).toUpperCase();
        var np = Math.max(namePx, F.caps);
        var rp = Math.min(np, Math.max(Math.round(np * 0.55), F.caps));
        var sp = rankT ? np * 0.5 : 0;
        var rw = rankT ? ms.rank(rankT, rp) : 0;
        var nw = ms.capsName(nameT, np);
        if (rw + sp + nw <= maxW) {
            return {
                h: np * 1.2, namePx: np,
                place: function (top) {
                    var out = [];
                    var x0 = align === 'center' ? anchorX - (rw + sp + nw) / 2 : anchorX;
                    if (rankT) out.push(textBlock(ms.rank, { px: rp, lines: [rankT] }, rp * 1.2, 'left', x0, top + (np - rp) * 0.92, 'rank', ink));
                    out.push(textBlock(ms.capsName, { px: np, lines: [nameT] }, np * 1.2, 'left', x0 + rw + sp, top, 'name', ink, 'display'));
                    return out;
                }
            };
        }
        var rk = rankT ? fitCredit(ms.rank, rankT, maxW, rp, F.caps) : null;
        var nf = fitCredit(ms.capsName, nameT, maxW, np, F.caps);
        var rH = rk ? blockH(rk.lines.length, rk.px, 1.2) + 4 * s : 0;
        return {
            h: rH + blockH(nf.lines.length, nf.px, 1.15), namePx: nf.px,
            place: function (top) {
                var out = [];
                if (rk) out.push(textBlock(ms.rank, rk, rk.px * 1.2, align, anchorX, top, 'rank', ink));
                out.push(textBlock(ms.capsName, nf, nf.px * 1.15, align, anchorX, top + rH, 'name', ink, 'display'));
                return out;
            }
        };
    }

    // Where a photo region (beside a panel) shows the size's crop: at the
    // crop's scale, and at the focal point's relative place in the crop (the
    // crop's centre without one), so the subject stays in view and panning
    // still moves it. Always inside the crop. focus: {x, y} source pixels.
    function regionCrop(crop, outW, region, focus) {
        var k = crop.w / outW;
        var w = region.w * k, h = region.h * k;
        var rx = focus && isFinite(focus.x) ? clamp((focus.x - crop.x) / crop.w, 0, 1) : 0.5;
        var ry = focus && isFinite(focus.y) ? clamp((focus.y - crop.y) / crop.h, 0, 1) : 0.5;
        return { x: crop.x + rx * (crop.w - w), y: crop.y + ry * (crop.h - h), w: w, h: h };
    }

    // The badge goes on the side away from the photo's focal point (as it
    // falls inside this size's crop); near the middle it keeps the left.
    function autoSide(crop, fx, imgW) {
        if (!crop || !(crop.w > 0)) return 'left';
        var x = ((isFinite(fx) ? fx : 0.5) * imgW - crop.x) / crop.w;
        return x < 0.45 ? 'right' : 'left';
    }

    // Is the badge flat art (few colours, like vector heraldry) rather than
    // shaded or photographic? Flat art gets a soft shadow by default. RGBA in.
    function isFlatArt(data) {
        var bins = {}, n = 0;
        for (var i = 0; i + 3 < data.length; i += 4) {
            if (data[i + 3] < 200) continue;
            var key = ((data[i] >> 4) << 8) | ((data[i + 1] >> 4) << 4) | (data[i + 2] >> 4);
            bins[key] = (bins[key] || 0) + 1;
            n++;
        }
        if (n < 16) return false;
        var counts = Object.keys(bins).map(function (k) { return bins[k]; }).sort(function (a, b) { return b - a; });
        var top = 0;
        for (var j = 0; j < Math.min(8, counts.length); j++) top += counts[j];
        return top / n >= 0.6;
    }

    /*
     * frameLayout(sizeKey, layout, opts, measure) -> L
     *   layout: a LAYOUTS key (or a round-1 frame: banner_left, banner_crest_right).
     *   opts: {title, subtitle, place, date {day, mon}, rank, award,
     *          when, eyebrow (the poster layouts' date pill and top line),
     *          words (event|headline|award: which of those an art layout sets),
     *          shape, edge (SHAPES and EDGES keys, for the art layouts that use one),
     *          noPhoto (a words-only post on the colour),
     *          credit ('' = none; the full "Photo: …" line),
     *          side ('left'|'right': the badge's / panel's side),
     *          badge ({w,h} natural size, or null),
     *          shield {size S|M|L, placement band|break|corner, backing none|ring|disc|plate},
     *          wordmark ({rank, name} or null = hidden), band (S|M|L),
     *          border (none|keyline|mat|double), titleScale, creditScale}
     *   measure(text, px, role) -> width in output pixels; role is 'title',
     *     'credit', 'name' (the display face), 'capsname' (the display face,
     *     glyph by glyph, untracked), 'rank' (Open Sans caps, glyph by glyph,
     *     untracked: the tracking is added here) or 'sub' (subtitle, place, award).
     * L: {W, H, s, m (grid margin), cm (content margin), layout, frame, side,
     *     box, photo {x,y,w,h}, blur, fills[], border, badge {x,y,w,h,art,
     *     backing,alpha}|null, texts[], title, credit, banner {y0,y1,h}|null,
     *     tile, rules[], veils[] (posterLayout), solid, wordmark, creditMinPx, floors, cut}
     * The credit is never dropped or cut; every text box stays inside the
     * content box, inside the border, clear of the badge and of every other
     * text; the title is at least 1.4x any group-name text.
     */
    function frameLayout(sizeKey, layout, opts, measure) {
        var size = SIZES[sizeKey] || SIZES.ig_square;
        var W = size.w, H = size.h;
        var box = contentBox(sizeKey);
        opts = opts || {};
        var sh = opts.shield || {};
        var shield = {
            size: SHIELD_K[sh.size] ? sh.size : 'M',
            placement: sh.placement === 'break' || sh.placement === 'corner' ? sh.placement : 'band',
            backing: sh.backing || 'none'
        };
        var leg = LEGACY_FRAMES[layout];
        if (leg) { layout = leg.layout; shield.placement = leg.placement; }
        if (!LAYOUT_BY_KEY[layout]) layout = 'lower_third';
        // The words set: a headline layout's own, or the ones an art layout is given.
        var words = LAYOUT_BY_KEY[layout].poster ? layout.slice(7) : (WORDS[opts.words] ? opts.words : 'headline');
        var side = opts.side === 'left' ? 'left' : 'right';
        var tScale = opts.titleScale > 0 ? opts.titleScale : 1;
        var cScale = opts.creditScale > 0 ? opts.creditScale : 1;
        // Posts scale from the width (up to 1.6x the height, so a landscape post
        // reads on a phone); wide covers (2.2:1 and wider, as a box or as the
        // whole canvas: a Facebook page cover's centre is a narrower box of a
        // wide cover) from their height.
        var ratio = box.w / box.h;
        var wide = ratio >= 2.2 || W / H >= 2.2;
        var s = Math.min(box.w, box.h * (size.group !== 'covers' ? 1.6 : (wide ? 2.1 : 1.25))) / 1080;
        var short = Math.min(box.w, box.h);
        var story = sizeKey === 'story';
        var mTitle = function (t, px) { return measure(t, px, 'title'); };
        var mCredit = function (t, px) { return measure(t, px, 'credit'); };
        var ms = {
            title: mTitle,
            credit: mCredit,
            name: function (t, px) { return measure(t, px, 'name'); },
            sub: function (t, px) { return measure(t, px, 'sub'); },
            pill: function (t, px) { var n = graphemes(t).length; return measure(t, px, 'rank') + (n > 1 ? PILL_TRACK * (words === 'award' ? 3 : 1) * px * (n - 1) : 0); },
            // Tracking is added between graphemes, as drawn (one gap fewer than glyphs).
            rank: function (t, px) { var n = graphemes(t).length; return measure(t, px, 'rank') + (n > 1 ? RANK_TRACK * px * (n - 1) : 0); },
            capsName: function (t, px) { var n = graphemes(t).length; return measure(t, px, 'capsname') + (n > 1 ? RANK_TRACK * px * (n - 1) : 0); }
        };
        var m = 0.05 * short;
        // The border: half a grid margin in. Content keeps clear of its inner edge.
        var bs = opts.border, border = null, bi = 0;
        if (bs === 'keyline' || bs === 'mat' || bs === 'double') {
            var inset = m * 0.5;
            border = {
                style: bs, circle: !!size.circle,
                inset: inset,
                lw: bs === 'mat' ? inset : Math.max(2, (bs === 'double' ? 2 : 3) * s),
                gap: Math.max(3, 5 * s)
            };
            bi = bs === 'mat' ? inset : (bs === 'double' ? inset + 2 * border.lw + border.gap : inset + border.lw);
            border.inner = bi;
        }
        var cm = border && !border.circle ? Math.max(m, bi + 8 * s) : m;
        var wmRaw = opts.wordmark;
        var o = {
            sizeKey: sizeKey, layout: layout, words: words, shape: shapeOf(opts.shape), edge: opts.edge, side: side, shield: shield,
            title: String(opts.title || ''),
            subtitle: String(opts.subtitle || '').trim(),
            place: String(opts.place || '').trim(),
            date: opts.date && (String(opts.date.day || '').trim() || String(opts.date.mon || '').trim())
                ? { day: String(opts.date.day || '').trim(), mon: String(opts.date.mon || '').trim().toUpperCase() } : null,
            rank: String(opts.rank || '').trim(),
            award: String(opts.award || '').trim(),
            when: String(opts.when || '').trim(),
            eyebrow: String(opts.eyebrow || '').trim(),
            noPhoto: !!opts.noPhoto,
            credit: String(opts.credit || '').trim(),
            badge: opts.badge && opts.badge.w > 0 && opts.badge.h > 0 ? opts.badge : null,
            wordmark: wmRaw && String(wmRaw.name || '').trim()
                ? { rank: String(wmRaw.rank || '').trim(), name: String(wmRaw.name).trim() } : null,
            band: BAND_H[opts.band] ? opts.band : 'M',
            k: SHIELD_K[shield.size],
            tScale: tScale, cScale: cScale,
            ms: ms,
            // Story: keep clear of the app's own top bar and bottom reply bar.
            reserveTop: story ? 0.1 * box.h : 0,
            reserveBottom: story ? 0.2 * box.h : 0
        };
        // The credit's floor: 2.4% of the 1080 grid (26 px on a square post,
        // about 9 CSS px at phone-feed width), raised for small-x-height faces.
        var creditMinPx = Math.round(CREDIT_FLOOR * s * cScale);
        // Only when a long credit in a large face can't fit the layout at that
        // floor does it go down to the old hard floor (16 at 1080): never dropped.
        var creditHardPx = Math.min(creditMinPx, Math.round(16 * s * cScale));
        o.creditMin = creditMinPx;
        o.creditFit = function (maxW, start) {
            if (!o.credit) return null;
            var st = Math.max(o.creditMin, Math.round((start || 28) * s * cScale));
            return fitCredit(mCredit, o.credit, maxW, st, o.creditMin);
        };
        o.geoBox = box;
        function build(lbox) {
            var L = {
                W: W, H: H, s: s, m: m, cm: cm, layout: layout, frame: layout, side: side, box: lbox,
                photo: { x: 0, y: 0, w: W, h: H }, blur: false, fills: [], border: border,
                banner: null, title: null, credit: null, badge: null, tile: null,
                texts: [], rules: [], veils: [], fields: fieldsOf(layout, words), solid: o.noPhoto, wordmark: null,
                creditMinPx: o.creditMin, floors: floors(s), cut: false, retryC: false
            };
            if (LAYOUT_BY_KEY[layout].poster) posterLayout(L, o);
            else if (LAYOUT_BY_KEY[layout].art) artLayout(L, o);
            else if (LAYOUT_BY_KEY[layout].band) bandLayout(L, o);
            else if (layout === 'side_panel') panelLayout(L, o, false);
            else if (layout === 'split') panelLayout(L, o, true);
            else if (layout === 'crest_card') crestLayout(L, o);
            else if (layout === 'award_card') awardLayout(L, o);
            else if (layout === 'corner_tag') cornerLayout(L, o);
            else markLayout(L, o);
            return L;
        }
        // A group name too long for the wide band's lockup: the kicker instead.
        function buildFor(b) {
            var R = build(b);
            if (R.retryC && !o.forceC) { o.forceC = true; R = build(b); }
            return R;
        }
        // Something under what the platform draws over the post (its profile
        // picture, the Story's action rail): lay the text and badge out in
        // the largest part of the box clear of it (bands and panels keep
        // their full-canvas proportions).
        var A = avoidRect(sizeKey);
        function place() {
            var R = buildFor(box);
            if (A && (rectsOverlap(R.badge, A) || R.texts.some(function (t) { return rectsOverlap(t.box, A); }))) {
                o.avoid = A;
                var cb = clearOf(box, A, 0);
                if (cb) R = buildFor(cb);
            }
            return R;
        }
        var L = place();
        // The credit comes before the group name: when a long credit in a
        // large face can't fit beside or under it, the name goes.
        if (L.credit && o.wordmark && !creditInside(L, bi, box, A)) {
            o.wordmark = null;
            o.forceC = false;
            o.avoid = null;
            L = place();
        }
        // Still too big: the credit may go down to the hard floor.
        if (L.credit && o.creditMin > creditHardPx && !creditInside(L, bi, box, A)) {
            o.creditMin = creditHardPx;
            o.forceC = false;
            o.avoid = null;
            L = place();
        }
        // Still no room beside what the platform draws over the post (a side
        // panel under a LinkedIn avatar): the other side.
        if (L.credit && A && !creditInside(L, bi, box, A)) {
            side = o.side = side === 'left' ? 'right' : 'left';
            o.forceC = false;
            o.avoid = null;
            L = place();
        }

        // With a border, bands and panels stop at its inner edge (as in the
        // user's examples), so the rule frames them.
        if (border && !border.circle) {
            L.fills.forEach(function (f) {
                if (f.kind !== 'band' && f.kind !== 'panel') return;
                var x0 = Math.max(f.x, bi), y0 = Math.max(f.y, bi);
                var x1 = Math.min(f.x + f.w, W - bi), y1 = Math.min(f.y + f.h, H - bi);
                f.x = x0; f.y = y0; f.w = Math.max(0, x1 - x0); f.h = Math.max(0, y1 - y0);
            });
        }
        L.texts.forEach(function (t) { if (t.cut) L.cut = true; });
        return L;
    }

    function addText(L, b) { if (b && b.lines.length) L.texts.push(b); return b; }

    // Is the credit inside the content box B (and the border's inner edge,
    // the band when there is one, and the fill it is set on), clear of what
    // the platform draws over the post (A), the badge and every other text?
    function within(b, x0, y0, x1, y1) { var e = 1e-6; return b.x >= x0 - e && b.y >= y0 - e && b.x + b.w <= x1 + e && b.y + b.h <= y1 + e; }
    function creditInside(L, bi, B, A) {
        var b = L.credit.box;
        if (rectsOverlap(b, A)) return false;
        var x0 = B.x, y0 = B.y, x1 = B.x + B.w, y1 = B.y + B.h;
        if (L.border && !L.border.circle) {
            x0 = Math.max(x0, bi); y0 = Math.max(y0, bi); x1 = Math.min(x1, L.W - bi); y1 = Math.min(y1, L.H - bi);
        }
        if (L.banner) { y0 = Math.max(y0, L.banner.y0); y1 = Math.min(y1, L.banner.y1); }
        if (!within(b, x0, y0, x1, y1)) return false;
        // Clear of the badge and every other text.
        if (rectsOverlap(b, L.badge) || L.texts.some(function (t) { return t !== L.credit && t.lines.length && rectsOverlap(b, t.box); })) return false;
        return L.credit.ink !== 'fill' || L.fills.some(function (f) { return f.kind !== 'tint' && within(b, f.x, f.y, f.x + f.w, f.y + f.h); });
    }

    // ---- posters: event, headline, award ----
    // One composition for every size. The words are the picture: a headline as
    // large as it can be, set over the photo where the brand colour rises to
    // meet it (veils, whose strength the painter measures off the photo so the
    // words read on any picture). Tall and square sizes: the group at the top,
    // the words at the foot. Wide sizes: one column on the side away from the
    // photo's subject. Everything is sized from s, so nothing here names a size.
    var PILL_TRACK = 0.04;

    // The largest size at which every word fits a line and the lines fit the
    // room; the lines are then evened out. Only text that can't fit at the
    // floor is shortened.
    // One line fewer wins when it costs little size.
    function posterFit(measure, text, maxW, maxH, maxLines, startPx, minPx, lineK) {
        var best = posterFitOnce(measure, text, maxW, maxH, maxLines, startPx, minPx, lineK);
        if (best.cut || best.lines.length < 2) return best;
        var fewer = posterFitOnce(measure, text, maxW, maxH, best.lines.length - 1, best.px, Math.max(minPx, Math.ceil(best.px * 0.82)), lineK, true);
        return fewer || best;
    }
    function posterFitOnce(measure, text, maxW, maxH, maxLines, startPx, minPx, lineK, orNull) {
        var words = String(text || '').split(/\s+/).filter(Boolean);
        if (!words.length) return { px: startPx, lines: [], cut: false };
        minPx = Math.min(minPx, startPx);
        for (var px = startPx; ; px = Math.max(minPx, Math.min(px - 1, Math.floor(px * 0.96)))) {
            var longest = 0;
            for (var i = 0; i < words.length; i++) longest = Math.max(longest, measure(words[i], px));
            if (longest <= maxW) {
                var lines = wrapWords(measure, words, maxW, px);
                if (lines.length <= maxLines && blockH(lines.length, px, lineK) <= maxH + 0.01) {
                    if (lines.length > 1) {
                        var lo = longest, hi = maxW;
                        for (var n = 0; n < 8; n++) {
                            var mid = (lo + hi) / 2, even = wrapWords(measure, words, mid, px);
                            if (even.length <= lines.length) { hi = mid; lines = even; } else lo = mid;
                        }
                    }
                    return { px: px, lines: lines, cut: false };
                }
            }
            if (px <= minPx) break;
        }
        return orNull ? null : fitBox(measure, text, maxW, maxH, maxLines, minPx, minPx, lineK);
    }

    /*
     * The words of a post as one column in R: the group's mark, the pill or top
     * line, the headline as large as it can be, the line under it and the
     * credit, set from the foot of R up. Shared by the headline and the art
     * layouts. q: {centre, across, start, min (headline px at most and at
     * least), most (the headline's largest share of R's height, or 0), mark
     * (its height), arr (lockup A or B), with (the mark sits on the words, not
     * at the top of R), ink}. -> {top (of the words), lk, move(dx, dy)}
     */
    function wordsColumn(L, o, R, q) {
        var s = L.s, ms = o.ms, F = L.floors, U = 1080 * s, LK = 0.88;
        var event = o.words === 'event', award = o.words === 'award', centre = q.centre;
        var ink = q.ink || 'veil';
        var tall = Math.sqrt(clamp(L.box.h / L.box.w, 1, 1.8));
        var pillText = event ? o.when.toUpperCase() : (award ? o.eyebrow.toUpperCase() : '');
        var lineText = event ? o.place : (award ? o.award : o.subtitle);
        var lineRole = event ? 'place' : (award ? 'award' : 'subtitle');
        var align = centre ? 'center' : 'left', ax = centre ? R.x + R.w / 2 : R.x;
        var pillFit = function (t, px) { return ms.pill(t, px); };
        var cfit = o.creditFit(R.w, 22);
        var cH = cfit ? blockH(cfit.lines.length, cfit.px, 1.2) : 0;
        var gap = 10 * s, gapC = cH ? 22 * s : 0;
        var hasTitle = !!o.title.trim();
        // What gives way, in order, when the words need the room: the mark's
        // size, the group's name, the mark, then the line under the headline.
        var tries = [
            { k: 1, name: true, line: true, pill: true }, { k: 0.75, name: true, line: true, pill: true },
            { k: 0.75, name: false, line: true, pill: true }, { k: 0, name: false, line: true, pill: true },
            { k: 0, name: false, line: false, pill: true }, { k: 0, name: false, line: false, pill: false }
        ];
        function markFor(t, cap) {
            return t.k > 0 ? bestLockup(ms, o.badge, q.mark * o.k * t.k, t.name ? o.wordmark : null, q.arr || 'A', R.w, o.shield.backing, s, ink,
                { nameCap: cap, align: centre ? 'center' : 'left' }) : null;
        }
        var pick = null, whole = null, c = null;
        // Last, the photo's share: a headline is never cut to leave it room.
        for (var i = 0; i < 2 * tries.length && !pick && (i < tries.length || !whole); i++) {
            var t = tries[i % tries.length];
            c = { t: t };
            c.lk = markFor(t, Math.floor(q.start / TITLE_LEAD));
            c.pf = t.pill && pillText ? fitCredit(pillFit, pillText, R.w - 0.05 * U, Math.round((award ? 0.032 : 0.04) * U), Math.max(F.caps, Math.round(0.024 * U))) : null;
            c.lf = t.line && lineText ? fitText(ms.sub, lineText, R.w, q.across ? 2 : 3, Math.round(0.045 * U * Math.sqrt(tall)), Math.max(F.text, Math.round(0.026 * U))) : null;
            c.pad = c.pf && !award ? { x: c.pf.px * 0.5, y: c.pf.px * 0.26 } : { x: 0, y: 0 };
            c.pH = c.pf ? blockH(c.pf.lines.length, c.pf.px, 1.25) + 2 * c.pad.y : 0;
            c.lH = c.lf ? blockH(c.lf.lines.length, c.lf.px, 1.2) : 0;
            var fixed = cH + gapC + (c.pH ? c.pH + gap : 0) + (c.lH ? c.lH + gap : 0);
            var room = R.h - fixed - (c.lk ? c.lk.h + 24 * s : 0);
            // Leave the photo something to show.
            if (q.most && i < tries.length) room = Math.min(room, R.h * q.most);
            c.tf = posterFit(ms.title, o.title, R.w, Math.max(0, room), 5, q.start, q.min, LK);
            var okay = !c.tf.cut && (!hasTitle || c.tf.lines.length > 0) && room >= 0 && !(c.lf && c.lf.cut);
            if (okay && (!hasTitle || c.tf.px >= Math.min(q.start, 0.07 * U * o.tScale))) pick = c;
            else if (okay && !whole) whole = c;
        }
        c = pick || whole || c;
        var tH = c.tf.lines.length ? blockH(c.tf.lines.length, c.tf.px, LK) : (hasTitle ? 0 : blockH(1, q.min, LK));
        if (c.lk && c.lk.namePx * TITLE_LEAD > c.tf.px && hasTitle) c.lk = markFor(c.t, Math.floor(c.tf.px / TITLE_LEAD));

        // From the foot up: credit, line, headline, pill.
        var y = R.y + R.h - cH;
        if (cfit) L.credit = textBlock(ms.credit, cfit, cfit.px * 1.2, align, ax, y, 'credit', ink);
        y -= gapC;
        var line = null, pill = null, box = null;
        if (c.lf) { y -= c.lH; line = textBlock(ms.sub, c.lf, c.lf.px * 1.2, align, ax, y, lineRole, ink); y -= gap; }
        y -= tH;
        L.title = textBlock(ms.title, c.tf, c.tf.px * LK, align, ax, y, 'title', ink);
        L.title.hit = L.title.edit = { x: R.x, y: y, w: R.w, h: Math.max(tH, 1) };
        if (c.pf) {
            y -= gap + c.pH;
            pill = textBlock(pillFit, c.pf, c.pf.px * 1.25, align, ax + (centre ? 0 : c.pad.x), y + c.pad.y, award ? 'eyebrow' : 'when', award ? (ink === 'paper' ? ink : 'accent') : 'pill');
            pill.track = PILL_TRACK * (award ? 3 : 1);
            if (!award) L.fills.push(box = { kind: 'pill', x: pill.box.x - c.pad.x, y: y, w: pill.box.w + 2 * c.pad.x, h: c.pH, r: c.pf.px * 0.2 });
        }
        if (c.lk) {
            if (q.with) y -= c.lk.h + 24 * s;
            moveLockup(c.lk, centre ? R.x + (R.w - c.lk.w) / 2 : R.x, q.with ? y : R.y);
            L.badge = c.lk.shield;
            if (c.lk.texts.length) L.wordmark = c.lk;
            c.lk.texts.forEach(function (b) { addText(L, b); });
        }
        var blocks = [pill, L.title, line, L.credit];
        blocks.forEach(function (b) { addText(L, b); });
        return {
            top: y, lk: c.lk,
            move: function (dx, dy) {
                blocks.forEach(function (b) { if (b) shiftBlock(b, dx, dy); });
                L.title.hit = L.title.edit = { x: R.x + dx, y: L.title.hit.y + dy, w: R.w, h: L.title.hit.h };
                if (box) { box.x += dx; box.y += dy; }
                if (c.lk) nudgeLockup(c.lk, dx, dy);
            }
        };
    }

    function posterLayout(L, o) {
        var box = L.box, s = L.s, m = Math.max(L.cm, L.m * 1.25), U = 1080 * s;
        var geo = o.geoBox || box;
        var across = geo.w / geo.h >= 1.5;            // wide: a column beside the subject
        var centre = o.words === 'award' && !across;
        var colW = (across ? box.w * (o.noPhoto ? 0.8 : 0.58) : box.w) - 2 * m;
        var R = {
            x: across && o.side === 'right' ? box.x + box.w - m - colW : box.x + m,
            y: box.y + m + o.reserveTop, w: colW, h: box.h - 2 * m - o.reserveTop - o.reserveBottom
        };
        if (centre) {
            var rail = box.x + box.w < geo.x + geo.w ? m * 0.7 : 0;   // the box already stops short of the rail
            // Centred on the picture, even when the box gives way to a rail on one side.
            var half = Math.min(L.W / 2 - R.x, R.x + R.w + rail - L.W / 2);
            if (half > R.w * 0.3) { R.x = L.W / 2 - half; R.w = 2 * half; }
        }
        // Taller sizes earn a taller headline.
        var tall = Math.sqrt(clamp(box.h / box.w, 1, 1.8));
        var col = wordsColumn(L, o, R, {
            centre: centre, across: across, most: across ? 0 : (o.noPhoto ? 0.7 : 0.48),
            start: Math.round((o.noPhoto ? 0.2 : 0.175) * U * tall * o.tScale), min: Math.round((across ? 0.043 : 0.052) * U * o.tScale),
            mark: U * (centre && o.noPhoto ? 0.2 : 0.1), arr: centre && o.noPhoto ? 'B' : 'A'
        });

        // Where the colour rises. Each veil: full strength from `full` to its
        // edge, at least `need` contrast from `text` on, gone at `clear`.
        if (o.noPhoto) return;
        var top = col.top, lk = col.lk;
        if (across) {
            var right = o.side === 'right';
            var edge = right ? R.x : R.x + R.w;
            var far = right ? -1 : 1;
            L.veils.push({
                axis: 'x', edge: right ? L.W : 0, full: edge - far * R.w * 0.45, text: edge, clear: clamp(edge + far * L.W * 0.3, 0, L.W),
                over: { x: R.x, y: box.y, w: R.w, h: box.h }
            });
        } else {
            var H = L.H, foot = R.y + R.h;
            L.veils.push({
                axis: 'y', edge: H, full: top + (foot - top) * 0.62, text: top, clear: Math.max(lk ? lk.y + lk.h : 0, top - 0.24 * H),
                over: { x: 0, y: top, w: L.W, h: foot - top }
            });
            if (lk) {
                var lb = lk.y + lk.h;
                L.veils.push({
                    axis: 'y', edge: 0, full: 0, text: lb, clear: Math.min(top, lb * 2.1), light: true,
                    over: { x: 0, y: 0, w: L.W, h: lb }
                });
            }
        }
    }

    // ---- art layouts: the photo cut to a shape, a frame or the letters ----
    // The colour is the picture's other half: words sit on it, never on the
    // photo. L.region says L.photo is the photo's own rect (not a window on a
    // full-canvas crop); L.art is what ImpPostArt and the studio draw:
    //   mask {kind: 'shape', shape, x, y, w, h} | {kind: 'banners', list[]} |
    //        {kind: 'poly', pts[], r} | {kind: 'print', x, y, w, h, deg} |
    //        {kind: 'letters'} | null (the whole region)
    //   edge {axis, at, amp, W, H, right} the colour's edge over the photo
    //   dim: the photo shows on, dimmed by the colour, outside the mask
    //   slab {x, y, w, h, deg}: a card of the accent colour behind the photo
    //   cx, cy: where rays and rings start.
    // Tall and square sizes stack the photo over the words; wide sizes set them
    // side by side.
    function artLayout(L, o) {
        var B = L.box, G = o.geoBox || B, W = L.W, H = L.H, s = L.s, U = 1080 * s;
        var m = Math.max(L.cm, L.m * 1.25), kind = o.layout;
        var across = G.w / G.h >= 1.5;
        // A platform's own picture covers the bottom left: the words go right.
        var av = avoidRect(o.sizeKey), right = av && av.kind === 'avatar' ? true : o.side === 'right';
        var tall = Math.sqrt(clamp(B.h / B.w, 1, 1.8));
        // A square has less height to share: smaller words, so the photo keeps its half.
        var low = across ? 1 : clamp(0.7 + (B.h / B.w - 1) * 1.2, 0.7, 1);
        var art = L.art = { mask: null, edge: null, dim: false, slab: null, cx: W / 2, cy: H * 0.4 };
        L.region = true;
        var full = { x: B.x + m, y: B.y + m + o.reserveTop, w: B.w - 2 * m, h: B.h - 2 * m - o.reserveTop - o.reserveBottom };
        // A part of the full column on the words' side.
        function part(k) {
            var w = Math.min(full.w, G.w * k - m);
            return { x: right ? full.x + full.w - w : full.x, y: full.y, w: w, h: full.h };
        }
        function words(R, q) {
            return wordsColumn(L, o, R, {
                centre: q.centre, across: across, most: (q.most || 0) * low, start: Math.round(q.start * U * (across ? 1 : tall * low) * o.tScale),
                min: Math.round((across ? 0.043 : 0.05) * U * o.tScale), mark: U * (q.mark || 0.09), arr: q.arr, 'with': q['with'], ink: q.ink || 'ground'
            });
        }
        // The other side of the picture from a column R (wide sizes).
        function beside(R, g) { return right ? { x: G.x, y: G.y, w: R.x - g - G.x, h: G.h } : { x: R.x + R.w + g, y: G.y, w: G.x + G.w - R.x - R.w - g, h: G.h }; }
        function centreOn(x, y) { art.cx = x; art.cy = y; }
        // A photo filling the canvas, its subject as near (x, y) as the photo allows.
        function coverAbout(x, y) {
            L.at = { x: clamp(x / W, 0, 1), y: clamp(y / H, 0, 1) };
            return { x: 0, y: 0, w: W, h: H };
        }
        function putShape(x, y, w) {
            var S = o.shape, h = w * S.h / S.w;
            art.mask = { kind: 'shape', shape: S.key, x: x, y: y, w: w, h: h };
            centreOn(x + w * S.fx, y + h * S.fy);
            L.photo = { x: x, y: y, w: w, h: h };
            L.at = { x: S.fx, y: S.fy };
        }
        function contain(z, aspect) {
            var w = Math.max(1, Math.min(z.w, z.h * aspect));
            return { x: z.x + (z.w - w) / 2, y: z.y + (z.h - w / aspect) / 2, w: w, h: w / aspect };
        }
        var pad = m * 0.7, col, R, z, i;

        if (kind === 'shape' || kind === 'spotlight') {
            R = across ? part(0.52) : full;
            col = words(R, { centre: !across, most: across ? 0 : 0.26, start: 0.12, mark: 0.08 });
            z = across ? beside(R, pad) : { x: full.x, w: full.w, y: col.lk ? col.lk.y + col.lk.h + pad : full.y, h: 0 };
            if (across) { z.y += pad; z.h -= 2 * pad; z.x += right ? pad : 0; z.w -= pad; } else z.h = Math.max(1, col.top - pad - z.y);
            var c = contain(z, o.shape.w / o.shape.h);
            putShape(c.x, c.y, c.w);
            art.dim = kind === 'spotlight';
        } else if (kind === 'bleed') {
            R = across ? part(0.5) : full;
            col = words(R, { most: across ? 0 : 0.38, start: 0.155 });
            var A = o.shape.w / o.shape.h, cutX = o.shape.cutX || 0.1, cutY = o.shape.cutY || 0.1, w;
            if (across) {
                w = Math.min(H * (1 + 2 * cutY) * A, W * 0.62);
                putShape(right ? Math.min(-w * cutX, R.x - pad - w) : Math.max(W - w * (1 - cutX), R.x + R.w + pad), (H - w / A) / 2, w);
            } else {
                // From the top corner down to the words, clear of the mark in the other corner.
                var from = col.lk ? (right ? W - R.x - R.w + col.lk.w : col.lk.x + col.lk.w) + pad : 0;
                if (right && col.lk) nudgeLockup(col.lk, R.x + R.w - col.lk.w - col.lk.x, 0);
                w = Math.min((col.top - pad) / (1 - cutY) * A, (W - from) / (1 - cutX));
                // Its foot stops at the words: only its top may run off the picture.
                var spare = col.top - pad - w / A;
                putShape(right ? -w * cutX : W - w * (1 - cutX), spare > 0 ? spare / 2 : spare, w);
            }
        } else if (kind === 'banners') {
            R = across ? part(0.5) : full;
            col = words(R, { 'with': !across, most: across ? 0 : 0.36, start: 0.15 });
            z = across ? beside(R, pad) : { x: G.x + m, w: G.w - 2 * m };
            if (across) { z.x += right ? m : 0; z.w -= m; }
            var foot = across ? G.y + G.h - m : col.top - pad, g = z.w * 0.045, bw = (z.w - 2 * g) / 3, list = [];
            for (i = 0; i < 3; i++) list.push({ x: z.x + i * (bw + g), y: 0, w: bw, h: foot * (i === 1 ? 1 : 0.87) });
            art.mask = { kind: 'banners', list: list };
            L.photo = { x: z.x, y: 0, w: z.w, h: foot };
            centreOn(z.x + z.w / 2, foot * 0.45);
        } else if (kind === 'edge') {
            R = across ? part(0.5) : full;
            col = words(R, { 'with': !across, most: across ? 0 : 0.4, start: 0.16 });
            var amp = Math.min(W, H) * (across ? 0.13 : 0.1);
            if (across) {
                var at = right ? R.x - pad : R.x + R.w + pad;
                art.edge = { axis: 'x', at: at, amp: amp, W: W, H: H, right: right };
                L.photo = right ? { x: 0, y: 0, w: at + 1, h: H } : { x: at - 1, y: 0, w: W - at + 1, h: H };
            } else {
                art.edge = { axis: 'y', at: col.top - pad, amp: amp, W: W, H: H };
                L.photo = { x: 0, y: 0, w: W, h: Math.max(1, col.top - pad + amp * 0.4) };
            }
            centreOn(L.photo.x + L.photo.w / 2, L.photo.y + L.photo.h);
        } else if (kind === 'notch') {
            // A framed photo with two corners given up: the mark's and the words'.
            var e = Math.max(L.border ? L.border.inner + 8 * s : 0, m * 0.55), rad = m * 0.55, n = pad * 0.8;
            var X0 = G.x + e, Y0 = G.y + e + o.reserveTop * 0.4, X1 = G.x + G.w - e, Y1 = G.y + G.h - e - o.reserveBottom * 0.7;
            var inner = { x: B.x + e, y: B.y + e + o.reserveTop, w: B.w - 2 * e, h: B.y + B.h - e - o.reserveBottom - (B.y + e + o.reserveTop) };
            var nw = inner.w * (across ? 0.5 : 0.8);
            col = words({ x: right ? inner.x + inner.w - nw : inner.x, y: inner.y, w: nw, h: inner.h }, { 'with': across, most: across ? 0.5 : 0.34, start: 0.125, mark: 0.08 });
            var wide = 0;
            L.texts.forEach(function (b) { if (!col.lk || col.lk.texts.indexOf(b) < 0) wide = Math.max(wide, b.box.x + b.box.w - inner.x); });
            L.fills.forEach(function (f) { wide = Math.max(wide, f.x + f.w - inner.x); });
            var out = inner.x - X0, lk = col.lk, lw = 0, lh = 0;
            // On a wide picture the mark sits with the words: one corner, not two.
            if (across && lk) wide = Math.max(wide, lk.w);
            else if (lk) {
                if (right) nudgeLockup(lk, inner.x + inner.w - lk.w - lk.x, 0);
                lw = (right ? X1 - lk.x : lk.w + out) + n;
                lh = lk.y + lk.h + n - Y0;
            }
            var ww = (right ? X1 - inner.x - inner.w + nw : wide + out) + n, wh = Y1 - col.top + n;
            if (Y1 - wh - Y0 < H * 0.14) wh = Y1 - Y0;   // no sliver of photo over the words
            var sideOnly = wh >= Y1 - Y0;
            // Clockwise from the top left, words at the bottom left; mirrored for the right.
            var P = sideOnly ? [[X0 + ww, Y0]] : [[X0 + lw, Y0]];
            P.push([X1, Y0], [X1, Y1], [X0 + ww, Y1]);
            if (!sideOnly) P.push([X0 + ww, Y1 - wh], [X0, Y1 - wh]);
            if (!sideOnly && lw) P.push([X0, Y0 + lh], [X0 + lw, Y0 + lh]);
            if (right) P = P.map(function (p) { return [X0 + X1 - p[0], p[1]]; });
            art.mask = { kind: 'poly', pts: P, r: rad };
            // The subject in the open part, clear of both corners.
            var vy = across ? (Y0 + Y1) / 2 : (Y0 + Y1 - wh) / 2, vx = across ? (right ? (X0 + X1 - ww) / 2 : (X0 + ww + X1) / 2) : (X0 + X1) / 2;
            L.photo = sideOnly ? { x: right ? X0 : X0 + ww, y: Y0, w: X1 - X0 - ww, h: Y1 - Y0 } : coverAbout(vx, vy);
            centreOn(vx, vy);
        } else if (kind === 'block') {
            var bk = across ? 0.47 : 0.8, bp = m;
            R = { x: 0, y: full.y, w: Math.min(full.w, G.w * bk - bp * 2 + (m - bp)), h: full.h };
            R.x = right ? full.x + full.w - R.w : full.x;
            col = words(R, { 'with': true, most: across ? 0.62 : 0.32, start: 0.13, ink: 'ground' });
            // At the foot, so it covers feet rather than faces; the full height when it is nearly that.
            var by = across && col.top - bp < H * 0.3 ? 0 : col.top - bp, bx = right ? R.x - bp : 0, bw2 = right ? W - bx : R.x + R.w + bp, st = 14 * s;
            // The accent shows as a stripe along the block's open sides.
            L.fills.unshift({ kind: 'accent', x: right ? bx - st : 0, y: Math.max(0, by - st), w: bw2 + st, h: H - Math.max(0, by - st) }, { kind: 'ground', x: bx, y: by, w: bw2, h: H - by });
            if (by) L.photo = coverAbout(W / 2, by / 2); else L.photo = right ? { x: 0, y: 0, w: bx, h: H } : { x: bw2, y: 0, w: W - bw2, h: H };
            centreOn(right ? W : 0, H);
        } else if (kind === 'prints') {
            R = across ? part(0.5) : full;
            col = words(R, { most: across ? 0 : 0.32, start: 0.14 });
            z = across ? beside(R, pad) : { x: full.x, w: full.w, y: col.lk ? col.lk.y + col.lk.h + pad : full.y };
            if (across) { z.x += right ? pad : 0; z.w -= pad; z.y += pad; z.h -= 2 * pad; } else z.h = Math.max(1, col.top - pad - z.y);
            // Room for the tilt: a print turned 4 degrees is about 7% wider and taller.
            var pr = contain({ x: z.x + z.w * 0.05, y: z.y + z.h * 0.05, w: z.w * 0.9, h: z.h * 0.9 }, clamp(z.w / z.h, 0.8, 1.35));
            art.slab = { x: pr.x, y: pr.y, w: pr.w, h: pr.h, deg: 4 };
            art.mask = { kind: 'print', x: pr.x, y: pr.y, w: pr.w, h: pr.h, deg: -3, edge: Math.min(pr.w, pr.h) * 0.035 };
            L.photo = { x: pr.x, y: pr.y, w: pr.w, h: pr.h };
            centreOn(pr.x + pr.w / 2, pr.y + pr.h / 2);
        } else if (kind === 'letters') {
            R = full;
            words(R, { most: 0.8, start: 0.4, mark: 0.1 });
            L.title.ink = 'letters';
            art.mask = { kind: 'letters' };
            var tb = L.title.lines.length ? L.title.box : L.title.hit;
            L.photo = { x: tb.x - 4 * s, y: tb.y - 4 * s, w: tb.w + 8 * s, h: tb.h + 8 * s + L.title.px * 0.12 };
            centreOn(across ? W : W / 2, 0);
        } else {
            // plaque: a card with scooped corners at the foot of the photo, or beside its subject.
            var cw = Math.min(B.w - 2 * m, G.w * (across ? 0.46 : 0.84)), ip = m * 0.95;
            var px = across ? (right ? B.x + B.w - m - cw : B.x + m) : B.x + (B.w - cw) / 2;
            R = { x: px + ip, y: full.y + ip, w: cw - 2 * ip, h: full.h - 2 * ip };
            col = words(R, { centre: true, 'with': true, most: across ? 0.6 : 0.3, start: 0.12, ink: 'paper', arr: 'A' });
            var ph = R.y + R.h - col.top + 2 * ip;
            if (across) col.move(0, -Math.max(0, (full.h - ph) / 2));
            var py = across ? full.y + Math.max(0, (full.h - ph) / 2) : full.y + full.h - ph;
            L.fills.unshift({ kind: 'paper', x: px, y: py, w: cw, h: ph, scoop: ip * 0.75 });
            // On a wide picture the photo is centred on the open side, behind the card too.
            var ox = right ? px / 2 : (px + cw + W) / 2;
            L.photo = across ? { x: right ? 2 * ox - W : 0, y: 0, w: right ? 2 * (W - ox) : 2 * ox, h: H } : coverAbout(W / 2, Math.max(H * 0.25, (py + o.reserveTop) / 2));
        }
    }

    // How strongly the ground colour must cover a photo whose brightest parts
    // have relative luminance `bright` (0..1) for white text to reach `need`:1.
    function veilAlpha(ground, bright, need) {
        var g = luminance(ground), most = 1.05 / need - 0.05;
        if (bright <= most) return 0;
        if (g >= most) return 1;
        // Canvas mixes sRGB values, so solve on those (grey stand-ins).
        var enc = function (v) { return v <= 0.0031308 ? v * 12.92 : 1.055 * Math.pow(v, 1 / 2.4) - 0.055; };
        var b = enc(bright), w = enc(most), d = enc(g);
        return clamp((b - w) / (b - d), 0, 1);
    }

    // The relative luminance of the bright parts of a rect of RGBA pixels (its
    // 95th percentile, so one glint doesn't darken the whole post). 0..1
    function brightest(data, w, h, r) {
        var out = [];
        var x0 = clamp(Math.floor(r.x), 0, w - 1), x1 = clamp(Math.ceil(r.x + r.w), x0 + 1, w);
        var y0 = clamp(Math.floor(r.y), 0, h - 1), y1 = clamp(Math.ceil(r.y + r.h), y0 + 1, h);
        for (var y = y0; y < y1; y++) {
            for (var x = x0; x < x1; x++) {
                var i = (y * w + x) * 4;
                out.push(luminance(hexOf([data[i], data[i + 1], data[i + 2]])));
            }
        }
        out.sort(function (a, b) { return a - b; });
        return out.length ? out[Math.min(out.length - 1, Math.floor(out.length * 0.95))] : 1;
    }

    // The relative luminance of the dark parts of w x h RGBA pixels (the 10th percentile). 0..1
    function darkest(data, w, h) {
        var out = [];
        for (var i = 0; i < w * h * 4; i += 4) out.push(luminance(hexOf([data[i], data[i + 1], data[i + 2]])));
        out.sort(function (a, b) { return a - b; });
        return out[Math.floor(out.length * 0.1)] || 0;
    }
    // How to brighten a photo whose dark parts have luminance `dark` for them to
    // stand at `need`:1 off the ground colour (a photo cut to letters): first by
    // scaling its colours up (dodge), then white over it. Both alphas, 0..1.
    function liftAlpha(ground, dark, need) {
        var enc = function (v) { return v <= 0.0031308 ? v * 12.92 : 1.055 * Math.pow(v, 1 / 2.4) - 0.055; };
        var least = enc(Math.min(1, need * (luminance(ground) + 0.05) - 0.05)), at = enc(dark);
        if (at >= least) return { dodge: 0, white: 0 };
        var dodge = Math.min(0.5, 1 - at / least), up = at / (1 - dodge);
        return { dodge: dodge, white: clamp((least - up) / (1 - up), 0, 1) };
    }

    // A veil's gradient: [[t, alpha]] with t 0 at the edge and 1 where it is
    // gone, eased so no line shows. least: the alpha its words need.
    function veilStops(v, least) {
        var span = Math.abs(v.clear - v.edge) || 1;
        var tf = clamp(Math.abs(v.full - v.edge) / span, 0, 1), tt = clamp(Math.abs(v.text - v.edge) / span, tf, 0.98);
        var hi = Math.max(least, v.light ? least : 0.94), at = Math.max(least, v.light ? least : 0.55);
        var out = [[0, hi], [tf, hi], [tt, at]];
        for (var i = 1; i <= 8; i++) {
            var u = i / 8;
            out.push([tt + (1 - tt) * u, at * (1 - u * u * (3 - 2 * u))]);
        }
        return out;
    }

    // The posters' colours from the banner colour and the brand's accent:
    // ground (dark enough that white always reads on it), accent (the pill and
    // the award's top line) and the ink on the accent.
    function posterColors(fill, accent) {
        var h = hexToHsl(fill), ground = fill, l = h[2];
        var deep = function (hex) { return !!hex && contrastRatio('#ffffff', hex) >= 5.5; };
        if (!deep(fill) && isMetal(fill)) {
            // A light banner colour becomes the accent, on the brand's own dark
            // colour, else on a near-black of its hue (darkened gold is just mud).
            ground = deep(accent) ? accent : hslToHex(h[0], Math.min(h[1], 0.3), 0.11);
            accent = fill;
        }
        while (!deep(ground) && l > 0.02) { l -= 0.02; ground = hslToHex(h[0], Math.min(h[1], 0.8), l); }
        var picks = [accent, '#f2b632', '#ffffff'];
        var a = '#ffffff';
        for (var i = 0; i < picks.length; i++) {
            if (picks[i] && contrastRatio(picks[i], ground) >= 4) { a = picks[i]; break; }
        }
        return { ground: ground, accent: a, ink: contrastRatio(ground, a) >= 4.5 ? ground : readableText([a]).color };
    }

    // ---- band layouts: lower third, top banner, event card ----
    // The group name: on wide sizes (1.5:1 and wider) a horizontal lockup (A)
    // beside the shield in the band, the title and credit on the far side; on
    // squarer sizes a kicker line (C) above the title; with the corner
    // placement a lockup on the photo. The event card's band holds the date
    // tile and place, so it carries no group text in the band.
    function bandLayout(L, o) {
        var s = L.s, m = L.cm, ms = o.ms, F = L.floors;
        // Vertically the band lives inside the border's inner edge too.
        var box = L.box;
        if (L.border && !L.border.circle) {
            var vb0 = Math.max(box.y, L.border.inner), vb1 = Math.min(box.y + box.h, L.H - L.border.inner);
            box = { x: box.x, y: vb0, w: box.w, h: vb1 - vb0 };
        }
        var top = o.layout === 'top_banner';
        var event = o.layout === 'event_card';
        var place = o.shield.placement;
        var sideL = o.side === 'left';
        var bandH = Math.min((event ? EVENT_BAND_H : BAND_H)[o.band] * s, box.h * 0.6);
        var short = Math.min(box.w, box.h);
        var artH = place === 'corner' ? short * 0.15 * o.k
            : (place === 'break' ? bandH * BREAK_K[o.shield.size] : bandH * 1.3 * o.k);
        var g = shieldGeom(o.badge, Math.min(artH, box.h - 16 * s), Math.min(artH * 1.5, box.w * 0.28), o.shield.backing);
        if (g && g.h > box.h - 16 * s) g = scaleGeom(o.badge, g, (box.h - 16 * s) / g.h, o.shield.backing);
        var inBand = !!g && place !== 'corner';
        var gap = inBand ? Math.max(24 * s, 0.12 * g.w) : 0;
        var x0 = box.x + m + (inBand && sideL ? g.w + gap : 0);
        var x1 = box.x + box.w - m - (inBand && !sideL ? g.w + gap : 0);
        var align = sideL ? 'right' : 'left';
        var padV = Math.max(14 * s, bandH * 0.1);
        var wideBand = box.w / box.h >= 1.5;
        // The event card's band holds the date and place: its group name shows
        // only with the corner placement.
        var mode = !o.wordmark ? 'none' : (place === 'corner' ? 'corner' : (event ? 'none' : (wideBand && !o.forceC ? 'A' : 'C')));
        // A: the name block takes up to a third of the column on the shield's side.
        var nameW = 0, nameGap = 0;
        if (mode === 'A') {
            nameW = Math.round((x1 - x0) * 0.34);
            nameGap = Math.max(24 * s, g ? 0.25 * g.w : 0);
            // Only when the title keeps a real column; else the kicker (C).
            if (x1 - x0 - nameW - nameGap < Math.max(360 * s, (x1 - x0) * 0.5)) { mode = 'C'; nameW = 0; nameGap = 0; }
            if (sideL) x0 += nameW + nameGap; else x1 -= nameW + nameGap;
        }
        var tileW = 0;
        var placeText = o.place;
        if (event && o.date) {
            tileW = Math.min(bandH - 2 * padV, 170 * s, (x1 - x0) * 0.3);
            // Too narrow for a tile beside the text: the date leads the place line instead.
            if (x1 - x0 - tileW - 20 * s < 320 * s) {
                tileW = 0;
                placeText = [o.date.day + ' ' + o.date.mon, o.place].filter(Boolean).join(' \u00b7 ');
            }
            if (align === 'left') x0 += tileW + (tileW ? 20 * s : 0); else x1 -= tileW + (tileW ? 20 * s : 0);
        }
        var maxW = Math.max(80 * s, x1 - x0);
        var anchorX = align === 'right' ? x1 : x0;
        var between = 6 * s;
        var tStart = Math.round(50 * s * o.tScale), tMin = Math.round((event ? 40 : 30) * s * o.tScale);

        var cfit = o.creditFit(maxW);
        var pfit = event && placeText ? fitText(ms.sub, placeText, maxW, 1, Math.round(26 * s), Math.max(F.text, Math.round(18 * s))) : null;
        var kick = mode === 'C' ? kicker(ms, o.wordmark, maxW, s, align, anchorX, o.title.trim() ? tStart / TITLE_LEAD : Infinity) : null;
        // The title leads the kicker's name by 1.4x: that is its floor here. A
        // group name beside the shield or in the corner needs room for its own floor.
        if (kick && o.title.trim()) tMin = Math.max(tMin, Math.ceil(TITLE_LEAD * kick.namePx));
        if ((mode === 'A' || mode === 'corner') && o.title.trim()) tMin = Math.max(tMin, Math.ceil(TITLE_LEAD * F.name));
        var parts = [];
        if (kick) parts.push(kick.h);
        if (pfit) parts.push(blockH(1, pfit.px, 1.2));
        if (cfit) parts.push(blockH(cfit.lines.length, cfit.px, 1.2));
        var fixedH = parts.reduce(function (a, b) { return a + b; }, 0) + parts.length * between;
        var room = bandH - 2 * padV - fixedH;
        var tfit = fitBox(ms.title, o.title, maxW, Math.max(0, room), 2, tStart, tMin);
        // Fixed bands; one grows only when the title (or the credit) would
        // otherwise be cut. A credit is never shrunk below its floor or dropped.
        var need = tfit.lines.length ? blockH(tfit.lines.length, tfit.px, 1.14) : blockH(1, tMin, 1.14);
        if (tfit.cut || room < need) {
            var t2 = fitText(ms.title, o.title, maxW, 2, tMin, tMin);
            need = blockH(Math.max(1, t2.lines.length), tMin, 1.14);
            bandH = Math.min(box.h, fixedH + need + 2 * padV);
            room = bandH - 2 * padV - fixedH;
            tfit = fitBox(ms.title, o.title, maxW, Math.max(0, room), 2, tStart, tMin);
        }
        var titleH = tfit.lines.length ? blockH(tfit.lines.length, tfit.px, 1.14) : blockH(1, tfit.px, 1.14);
        var contentH = fixedH + titleH;

        var y0, y1;
        if (top) {
            // Flush with the top of the content box (a story keeps clear of its top bar).
            y0 = Math.max(box.y + (o.sizeKey === 'story' ? box.h * 0.12 : 0), L.border && !L.border.circle ? L.border.inner : 0);
            y1 = y0 + bandH;
            if (y1 > box.y + box.h - 8 * s) { y1 = box.y + box.h - 8 * s; y0 = Math.max(box.y, y1 - bandH); }
        } else {
            var gapFrac = o.sizeKey === 'story' ? 0.2 : (o.sizeKey === 'landscape' ? 0.07 : 0.085);
            y1 = box.y + box.h - box.h * gapFrac;
            if (y1 - bandH < box.y + 8 * s) y1 = Math.min(box.y + box.h, box.y + 8 * s + bandH);
            y0 = Math.max(box.y, y1 - bandH);
        }
        bandH = y1 - y0;
        L.banner = { y0: y0, y1: y1, h: bandH };
        L.fills.push({ kind: 'band', x: 0, y: y0, w: L.W, h: bandH });

        var y = y0 + (bandH - contentH) / 2;
        if (kick) { kick.place(y).forEach(function (b) { addText(L, b); }); y += kick.h + between; }
        L.title = textBlock(ms.title, tfit, tfit.px * 1.14, align, anchorX, y, 'title');
        L.title.hit = { x: x0, y: y0, w: maxW, h: bandH };
        L.title.edit = { x: x0, y: y, w: maxW, h: titleH };
        addText(L, L.title);
        y += titleH + between;
        if (pfit) { addText(L, textBlock(ms.sub, pfit, pfit.px * 1.2, align, anchorX, y, 'place')); y += blockH(1, pfit.px, 1.2) + between; }
        if (cfit) L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, align, anchorX, y, 'credit'));

        if (tileW > 0) {
            var tx = align === 'left' ? x0 - tileW - 20 * s : x1 + 20 * s;
            var ty = y0 + (bandH - tileW) / 2;
            L.tile = { x: tx, y: ty, w: tileW, h: tileW };
            var dfit = o.date.day ? fitText(ms.title, o.date.day, tileW * 0.8, 1, Math.round(tileW * 0.5), Math.max(F.text, Math.round(tileW * 0.2))) : null;
            var mfit = o.date.mon ? fitText(ms.rank, o.date.mon, tileW * 0.84, 1, Math.max(F.caps, Math.round(tileW * 0.19)), F.caps) : null;
            var dh = dfit ? dfit.px * 1.05 : 0, mh = mfit ? mfit.px * 1.2 : 0;
            var ty0 = ty + (tileW - dh - mh) / 2;
            if (dfit) addText(L, textBlock(ms.title, dfit, dfit.px, 'center', tx + tileW / 2, ty0 - dfit.px * 0.08, 'day', 'tile'));
            if (mfit) addText(L, textBlock(ms.rank, mfit, mfit.px * 1.2, 'center', tx + tileW / 2, ty0 + dh, 'mon', 'tile'));
        }

        var nameCap = o.title.trim() ? Math.floor(tfit.px / TITLE_LEAD) : Infinity;
        var bx = g ? (sideL ? box.x + m : box.x + box.w - m - g.w) : 0;
        if (mode === 'A') {
            // The name block beside the shield, centred on the band, sized to its grid.
            var na = g ? g.art.h : bandH;
            var npx = Math.min(nameCap, Math.round(0.30 * Math.min(na, bandH) / CAP), Math.round(40 * s));
            var nf = npx >= F.name ? fitText(ms.name, o.wordmark.name, nameW, 2, npx, F.name) : null;
            if (nf && fitsWhole(nf, o.wordmark.name)) {
                var rk = rankFit(ms, o.wordmark.rank, nameW, nf.px, s);
                var rH = rk ? blockH(rk.lines.length, rk.px, 1.2) + rk.px * 0.35 : 0;
                var nH = blockH(nf.lines.length, nf.px, 1.08);
                if (rH + nH <= bandH - 2 * padV + 0.01) {
                    var nx = sideL ? (g ? bx + g.w + gap : box.x + m) : (g ? bx - gap : box.x + box.w - m);
                    var nal = sideL ? 'left' : 'right';
                    var ny = y0 + (bandH - rH - nH) / 2;
                    var blocks = [];
                    if (rk) blocks.push(addText(L, textBlock(ms.rank, rk, rk.px * 1.2, nal, nx, ny, 'rank')));
                    blocks.push(addText(L, textBlock(ms.name, nf, nf.px * 1.08, nal, nx, ny + rH, 'name')));
                    // A on the band's grid: sized to the band and the title, not the shield.
                    L.wordmark = { arr: 'A-band', shield: null, texts: blocks };
                }
            }
            // The name didn't fit beside the shield: lay out again with the kicker.
            if (!L.wordmark) { L.retryC = true; return; }
        }

        if (!g) return;
        if (place === 'corner') {
            // The corner lockup sits in the photo, clear of the band (it shrinks to fit).
            var avail = top ? box.y + box.h - m - o.reserveBottom - (y1 + m * 0.5) : y0 - m * 0.5 - (box.y + m + o.reserveTop);
            var wmC = mode === 'corner' ? o.wordmark : null;
            var opt = { nameCap: nameCap };
            var lk = bestLockup(ms, o.badge, g.art.h, wmC, 'A', box.w - 2 * m, o.shield.backing, s, 'photo', opt);
            for (var kk = 0.85; lk && lk.h > avail && kk > 0.25; kk -= 0.15) lk = bestLockup(ms, o.badge, g.art.h * kk, wmC, 'A', box.w - 2 * m, o.shield.backing, s, 'photo', opt);
            if (lk && lk.h > avail) lk = bestLockup(ms, o.badge, Math.max(1, avail) / 1.2, null, 'A', box.w - 2 * m, o.shield.backing, s, 'photo', opt);
            if (!lk) return;
            var cy = top ? box.y + box.h - m - o.reserveBottom - lk.h : box.y + m + o.reserveTop;
            if (top) cy = Math.max(cy, y1 + m * 0.5); else cy = Math.min(cy, y0 - m * 0.5 - lk.h);
            cy = clamp(cy, box.y, box.y + box.h - lk.h);
            moveLockup(lk, sideL ? box.x + m : box.x + box.w - m - lk.w, cy);
            L.badge = lk.shield;
            if (lk.texts.length) L.wordmark = lk;
            lk.texts.forEach(function (b) { addText(L, b); });
            return;
        }
        var by;
        // Breaking out: up out of a lower band; down out of a top band.
        if (place === 'break') by = top ? y0 + bandH * 0.08 : y1 + bandH * 0.18 - g.h;
        else by = y0 + (bandH - g.h) / 2;
        by = clamp(by, box.y + Math.min(8 * s, box.h - g.h), box.y + Math.max(0, box.h - g.h - 8 * s));
        L.badge = placeShield(g, bx, by);
        if (L.wordmark) L.wordmark.shield = L.badge;
    }

    // ---- side panel (a full-height colour column) and split (half and half) ----
    // Side panel: a 38% column (42% on portrait sizes), lockup at its top,
    // title, subtitle and credit at its foot. Split: side by side when wider
    // than 1.15:1, else the photo on top (55%) over the colour field (45%),
    // everything centred.
    function panelLayout(L, o, split) {
        // Panels keep their proportions of the whole content box, even when the
        // text has to keep clear of a platform's profile picture.
        var box = o.geoBox || L.box, s = L.s, m = L.cm, W = L.W, H = L.H;
        var ratio = box.w / box.h;
        var sideL = o.side === 'left';
        var across = split ? ratio > 1.15 : true;
        var panel, fill;
        if (across) {
            var pw = Math.round(box.w * (split ? 0.5 : (ratio >= 0.95 ? 0.38 : 0.42)));
            var px0 = sideL ? box.x : box.x + box.w - pw;
            panel = { x: px0, y: box.y, w: pw, h: box.h };
            fill = sideL ? { x: 0, y: 0, w: px0 + pw, h: H } : { x: px0, y: 0, w: W - px0, h: H };
            L.photo = sideL ? { x: fill.w, y: 0, w: W - fill.w, h: H } : { x: 0, y: 0, w: px0, h: H };
        } else {
            var ph = Math.round(box.h * 0.45);
            panel = { x: box.x, y: box.y + box.h - ph, w: box.w, h: ph };
            fill = { x: 0, y: panel.y, w: W, h: H - panel.y };
            L.photo = { x: 0, y: 0, w: W, h: panel.y };
        }
        L.fills.push({ kind: 'panel', x: fill.x, y: fill.y, w: fill.w, h: fill.h });
        var R = {
            x: panel.x + m, y: panel.y + m + (across ? o.reserveTop : 0),
            w: panel.w - 2 * m, h: panel.h - 2 * m - o.reserveBottom - (across ? o.reserveTop : 0)
        };
        // The panel's text keeps clear of what the platform draws over it
        // (stopping above a profile picture, or short of the Story's rail).
        if (o.avoid) R = clearOf(R, o.avoid, m) || { x: R.x, y: R.y, w: R.w, h: 0 };
        var short = Math.min(box.w, box.h);
        stack(L, o, R, {
            align: split ? 'center' : 'left',
            prefer: split ? 'B' : 'A',
            artH: (split ? Math.min(R.w, R.h) * 0.22 : short * 0.10) * o.k,
            centerV: split, foot: !split,
            tStart: split ? 60 : 56, tMin: 28, lines: split ? 3 : 4,
            ink: 'fill'
        });
    }

    // In R: lockup, title, subtitle, credit (pinned to R's foot). centerV
    // centres the group; foot sets title/subtitle at the foot (half a margin
    // above the credit) under a lockup at the top. The credit is fitted first
    // and always kept. The lockup shrinks (to 45%), then loses its name, before
    // the title shrinks below 85% of its start; the title always leads the
    // group name by 1.4x.
    function stack(L, o, R, cfg) {
        var s = L.s, ms = o.ms;
        var align = cfg.align;
        var ax = align === 'center' ? R.x + R.w / 2 : R.x;
        var gapC = cfg.foot ? L.cm * 0.5 : 14 * s, gapT = 10 * s;
        var cfit = o.creditFit(R.w);
        var cH = cfit ? blockH(cfit.lines.length, cfit.px, 1.2) : 0;
        var sfit = o.subtitle ? fitText(ms.sub, o.subtitle, R.w, 2, Math.round(30 * s), Math.max(L.floors.text, Math.round(18 * s))) : null;
        var sH = sfit ? blockH(sfit.lines.length, sfit.px, 1.2) : 0;
        var tStart = Math.round(cfg.tStart * s * o.tScale), tMin = Math.round(cfg.tMin * s * o.tScale);
        var need = blockH(1, tMin, 1.14);
        // A short column: the subtitle goes before the title loses its line.
        if (sfit && R.h - (cH ? cH + gapC : 0) - sH - gapT < need) { sfit = null; sH = 0; }
        var hasTitle = !!o.title.trim();
        var scales = [1, 0.85, 0.7, 0.55, 0.45];
        var tries = scales.map(function (k) { return [k, o.wordmark]; }).concat([[0.45, null], [0.3, null], [0, null]]);
        var pick = null, fallback = null;
        for (var i = 0; i < tries.length && !pick; i++) {
            var lk = tries[i][0] > 0 ? bestLockup(ms, o.badge, cfg.artH * tries[i][0], tries[i][1], cfg.prefer, R.w, o.shield.backing, s, cfg.ink,
                { nameCap: hasTitle ? Math.floor(tStart / TITLE_LEAD) : Infinity, align: align }) : null;
            // Clear space under the lockup: half the shield's width.
            var lkGap = lk ? (lk.shield ? lk.shield.w * 0.5 : 20 * s) : 0;
            var room = R.h - (lk ? lk.h + lkGap : 0) - (cH ? cH + gapC : 0) - (sH ? sH + gapT : 0);
            if (room < need && i < tries.length - 1) continue;
            var tfit = fitBox(ms.title, o.title, R.w, Math.max(0, room), cfg.lines, tStart, tMin);
            var nPx = lk ? lk.namePx || 0 : 0;
            var c = { lk: lk, lkGap: lkGap, room: room, tfit: tfit };
            var leads = !hasTitle || !tfit.lines.length || tfit.px >= TITLE_LEAD * nPx - 0.01;
            if (leads && !fallback) fallback = c;
            if (leads && (!hasTitle || tfit.px >= tStart * 0.85)) pick = c;
            if (i === tries.length - 1 && !fallback) fallback = c;
        }
        pick = pick || fallback;
        var lk2 = pick.lk, tf = pick.tfit;
        var tH = tf.lines.length ? blockH(tf.lines.length, tf.px, 1.14) : Math.min(need, Math.max(0, pick.room));
        var restH = tH + (sH ? sH + gapT : 0);
        var total = (lk2 ? lk2.h + pick.lkGap : 0) + restH;
        var y = R.y;
        if (cfg.centerV) y = R.y + Math.max(0, (R.h - (cH ? cH + gapC : 0) - total) / 2);
        if (lk2) {
            moveLockup(lk2, align === 'center' ? R.x + (R.w - lk2.w) / 2 : R.x, y);
            L.badge = lk2.shield;
            if (lk2.texts.length) L.wordmark = lk2;
            lk2.texts.forEach(function (b) { addText(L, b); });
            y += lk2.h + pick.lkGap;
        }
        if (cfg.foot) y = Math.max(y, R.y + R.h - (cH ? cH + gapC : 0) - restH);
        L.title = textBlock(ms.title, tf, tf.px * 1.14, align, ax, y, 'title', cfg.ink);
        L.title.hit = { x: R.x, y: y, w: R.w, h: Math.max(tH, 1) };
        L.title.edit = { x: R.x, y: y, w: R.w, h: tH };
        addText(L, L.title);
        y += tH;
        if (sfit) { y += gapT; addText(L, textBlock(ms.sub, sfit, sfit.px * 1.2, align, ax, y, 'subtitle', cfg.ink)); }
        if (cfit) L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, align, ax, R.y + R.h - cH, 'credit', cfg.ink));
    }

    // ---- crest title card: big shield over a tinted, blurred photo ----
    // The shield is the identity; under it the group as one line of tracked
    // caps at 0.42x the title, then the title (the headline) and subtitle.
    // Portrait and square: centred column. Wide (1.5:1+): the shield beside
    // the text column, the pair centred. The credit at the foot.
    function crestLayout(L, o) {
        var box = L.box, s = L.s, m = L.cm, ms = o.ms;
        L.blur = true;
        L.fills.push({ kind: 'tint', x: 0, y: 0, w: L.W, h: L.H, alpha: 0.58 });
        var R = { x: box.x + m, y: box.y + m + o.reserveTop, w: box.w - 2 * m, h: box.h - 2 * m - o.reserveTop - o.reserveBottom };
        var wideC = box.w / box.h >= 1.5;
        var cfit = o.creditFit(R.w);
        var cH = cfit ? blockH(cfit.lines.length, cfit.px, 1.2) : 0;
        var availH = R.h - (cH ? cH + 14 * s : 0);
        var tStart = Math.round((wideC ? 80 : 88) * s * o.tScale), tMin = Math.round(30 * s * o.tScale);
        var minT = blockH(1, tMin, 1.14);
        var F = L.floors;
        var gapT = 10 * s, gapN = 14 * s;
        var hasTitle = !!o.title.trim();
        var tries = [];
        [1, 0.8, 0.6, 0.45].forEach(function (k) { tries.push([k, true, true]); });
        tries.push([0.45, true, false], [0.45, false, false], [0.3, false, false], [0, false, false]);
        var best = null;
        for (var i = 0; i < tries.length && !best; i++) {
            var k = tries[i][0], withName = tries[i][1] && o.wordmark, withSub = tries[i][2] && o.subtitle;
            var artH = (wideC ? Math.min(availH * 0.62, box.h * 0.4) : Math.min(box.w, box.h) * 0.26) * o.k * k;
            var g = k > 0 ? shieldGeom(o.badge, artH, artH * 1.5, o.shield.backing) : null;
            if (g && g.h > availH) g = scaleGeom(o.badge, g, availH / g.h, o.shield.backing);
            var gap = g ? (wideC ? 0.25 * g.w : 0.2 * g.art.h) : 0;
            var tw = wideC ? Math.min(R.w - (g ? g.w + gap : 0), R.w * 0.62) : R.w;
            var shieldH = wideC ? 0 : (g ? g.h + gap : 0);
            var sf = withSub ? fitText(ms.sub, o.subtitle, tw, 2, Math.round(30 * s), Math.max(F.text, Math.round(18 * s))) : null;
            var sH = sf ? blockH(sf.lines.length, sf.px, 1.2) + gapT : 0;
            // The caps line is sized from the title, so estimate it from the start size first.
            var est = withName ? capsLine(ms, o.wordmark, tw, Math.max(Math.round(0.42 * tStart), Math.round(24 * s)), s, 'center', 0, 'tint') : null;
            var room = availH - shieldH - (est ? est.h + gapN : 0) - sH;
            if (room < minT && i < tries.length - 1) continue;
            var tf = fitBox(ms.title, o.title, tw, Math.max(0, room), 3, tStart, tMin);
            var tH = tf.lines.length ? blockH(tf.lines.length, tf.px, 1.14) : Math.min(minT, Math.max(0, room));
            var cl = withName ? capsLine(ms, o.wordmark, tw, Math.max(Math.round(0.42 * (hasTitle ? tf.px : tStart)), Math.round(24 * s)), s, wideC ? 'left' : 'center', 0, 'tint') : null;
            if (cl && hasTitle && tf.px < TITLE_LEAD * cl.namePx) continue;
            if (wideC && g && Math.max(g.h, (cl ? cl.h + gapN : 0) + tH + sH) > availH + 0.01 && i < tries.length - 1) continue;
            best = { g: g, gap: gap, tw: tw, cl: cl, tf: tf, tH: tH, sf: sf, sH: sH, shieldH: shieldH };
        }
        var b = best;
        var nameH = b.cl ? b.cl.h + gapN : 0;
        var textH = nameH + b.tH + b.sH;
        if (!wideC) {
            var total = b.shieldH + textH;
            var y = R.y + Math.max(0, (availH - total) / 2);
            var cx = R.x + R.w / 2;
            if (b.g) { L.badge = placeShield(b.g, cx - b.g.w / 2, y); y += b.shieldH; }
            if (b.cl) {
                var cb = b.cl.place(y);
                cb.forEach(function (t) { addText(L, shiftBlock(t, cx, 0)); });
                L.wordmark = { arr: 'caps', shield: L.badge, texts: cb };
                y += nameH;
            }
            L.title = textBlock(ms.title, b.tf, b.tf.px * 1.14, 'center', cx, y, 'title', 'tint');
            L.title.hit = { x: R.x, y: y, w: R.w, h: Math.max(b.tH, 1) };
            L.title.edit = L.title.hit;
            addText(L, L.title);
            y += b.tH;
            if (b.sf) addText(L, textBlock(ms.sub, b.sf, b.sf.px * 1.2, 'center', cx, y + gapT, 'subtitle', 'tint'));
            if (cfit) L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, 'center', cx, R.y + R.h - cH, 'credit', 'tint'));
            return;
        }
        var colW = 0;
        if (b.cl) b.cl.place(0).forEach(function (t) { colW = Math.max(colW, t.box.x + t.box.w); });
        colW = Math.min(b.tw, Math.max(colW, widest(ms.title, b.tf.lines, b.tf.px), b.sf ? widest(ms.sub, b.sf.lines, b.sf.px) : 0, Math.min(b.tw, 200 * s)));
        var groupW = (b.g ? b.g.w + b.gap : 0) + colW;
        var gx = R.x + (R.w - groupW) / 2;
        var gh = Math.max(b.g ? b.g.h : 0, textH);
        var gy = R.y + Math.max(0, (availH - gh) / 2);
        if (b.g) L.badge = placeShield(b.g, gx, gy + (gh - b.g.h) / 2);
        var tx = gx + (b.g ? b.g.w + b.gap : 0);
        var y2 = gy + (gh - textH) / 2;
        if (b.cl) {
            var wb = b.cl.place(y2);
            wb.forEach(function (t) { addText(L, shiftBlock(t, tx, 0)); });
            L.wordmark = { arr: 'caps', shield: L.badge, texts: wb };
            y2 += nameH;
        }
        L.title = textBlock(ms.title, b.tf, b.tf.px * 1.14, 'left', tx, y2, 'title', 'tint');
        L.title.hit = { x: tx, y: y2, w: b.tw, h: Math.max(b.tH, 1) };
        L.title.edit = L.title.hit;
        addText(L, L.title);
        y2 += b.tH;
        if (b.sf) addText(L, textBlock(ms.sub, b.sf, b.sf.px * 1.2, 'left', tx, y2 + gapT, 'subtitle', 'tint'));
        if (cfit) L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, 'right', R.x + R.w, R.y + R.h - cH, 'credit', 'tint'));
    }

    // ---- award card: rank line, name, award inside a thin rule, on a plate ----
    // Portrait sizes: a centred plate at the foot with the shield breaking over
    // its top edge. Wide sizes: a full-height plate on one side, shield inside.
    // The person is the subject: the group is a small kicker line under the
    // award, never over 1/1.4 of the name. When the contents won't fit, the
    // shield shrinks, then the group line, the award's second line, the shield
    // and the rank line go, in that order.
    function awardLayout(L, o) {
        var box = L.box, s = L.s, m = L.cm, ms = o.ms, F = L.floors;
        var wide = box.w / box.h >= 1.3;
        var sideL = o.side === 'left';
        var R = { x: box.x + m, y: box.y + m + o.reserveTop, w: box.w - 2 * m, h: box.h - 2 * m - o.reserveTop - o.reserveBottom };
        var pw = wide ? Math.round(box.w * 0.44) : Math.min(R.w, box.w * 0.86);
        var pad = Math.max(L.m * 0.8, pw * 0.07);
        var tw = pw - 2 * pad;
        var short = Math.min(box.w, box.h);
        var gap = 10 * s;
        var tStart = Math.round(64 * s * o.tScale), tMin = Math.round(30 * s * o.tScale);
        var minT = blockH(1, tMin, 1.14);
        var hasTitle = !!o.title.trim();
        var cfit = o.creditFit(tw, 20);
        var cH = cfit ? blockH(cfit.lines.length, cfit.px, 1.2) : 0;
        var tries = [
            { k: 1, kick: true, aw: 2, rank: true }, { k: 0.75, kick: true, aw: 2, rank: true },
            { k: 0.75, kick: false, aw: 2, rank: true }, { k: 0.5, kick: false, aw: 1, rank: true },
            { k: 0, kick: false, aw: 1, rank: true }, { k: 0, kick: false, aw: 1, rank: false },
            { k: 0, kick: false, aw: 0, rank: false }
        ];
        var c, tf;
        for (var i = 0; i < tries.length; i++) {
            var t = tries[i];
            c = { t: t };
            var artH = short * (wide ? 0.2 : 0.17) * o.k * t.k;
            c.g = t.k > 0 ? shieldGeom(o.badge, artH, artH * 1.5, o.shield.backing) : null;
            c.rf = t.rank && o.rank ? fitText(ms.rank, o.rank.toUpperCase(), tw, 1, Math.round(26 * s), F.caps) : null;
            c.af = t.aw && o.award ? fitText(ms.sub, o.award, tw, t.aw, Math.round(32 * s), Math.max(F.text, Math.round(18 * s))) : null;
            c.kick = t.kick && o.wordmark ? kicker(ms, o.wordmark, tw, s, 'center', 0, hasTitle ? Math.floor(tStart / TITLE_LEAD) : Infinity) : null;
            var parts = [];
            if (c.rf) parts.push(blockH(1, c.rf.px, 1.2));
            if (c.af) parts.push(blockH(c.af.lines.length, c.af.px, 1.2));
            if (c.kick) parts.push(c.kick.h);
            if (cfit) parts.push(cH);
            c.fixedH = parts.reduce(function (a, b) { return a + b; }, 0) + parts.length * gap;
            c.shieldIn = c.g ? (wide ? c.g.h + gap : c.g.h * 0.55 + gap) : 0;
            c.maxPlateH = wide ? R.h : R.h - (c.g ? c.g.h * 0.45 : 0);
            c.room = c.maxPlateH - 2 * pad - c.shieldIn - c.fixedH;
            if (c.room < minT && i < tries.length - 1) continue;
            tf = fitBox(ms.title, o.title, tw, Math.max(0, c.room), 2, tStart, tMin);
            if (c.kick && hasTitle && tf.px < TITLE_LEAD * c.kick.namePx && i < tries.length - 1) continue;
            break;
        }
        var tH = tf.lines.length ? blockH(tf.lines.length, tf.px, 1.14) : Math.min(minT, Math.max(0, c.room));
        var contentH = c.shieldIn + c.fixedH + tH;
        var ph = wide ? R.h : Math.min(c.maxPlateH, contentH + 2 * pad);
        var px0 = wide ? (sideL ? R.x : R.x + R.w - pw) : box.x + (box.w - pw) / 2;
        var py0 = wide ? R.y : R.y + R.h - ph;
        L.fills.push({ kind: 'plate', x: px0, y: py0, w: pw, h: ph, r: Math.min(pw, ph) * 0.03 });
        var ri = pad * 0.45;
        L.rules.push({ x: px0 + ri, y: py0 + ri, w: pw - 2 * ri, h: ph - 2 * ri });
        var cx = px0 + pw / 2;
        var y0 = wide ? py0 + pad + Math.max(0, (ph - 2 * pad - contentH) / 2) : py0 + pad;
        if (c.g) L.badge = placeShield(c.g, cx - c.g.w / 2, wide ? y0 : py0 - c.g.h * 0.45);
        var y = y0 + c.shieldIn;
        if (c.rf) { addText(L, textBlock(ms.rank, c.rf, c.rf.px * 1.2, 'center', cx, y, 'awardRank')); y += blockH(1, c.rf.px, 1.2) + gap; }
        L.title = textBlock(ms.title, tf, tf.px * 1.14, 'center', cx, y, 'title');
        L.title.hit = { x: px0 + pad, y: y, w: tw, h: Math.max(tH, 1) };
        L.title.edit = L.title.hit;
        addText(L, L.title);
        y += tH + gap;
        if (c.af) { addText(L, textBlock(ms.sub, c.af, c.af.px * 1.2, 'center', cx, y, 'award')); y += blockH(c.af.lines.length, c.af.px, 1.2) + gap; }
        if (c.kick) {
            var kb = c.kick.place(y);
            // kicker() was laid out about x = 0; move it to the plate's centre.
            kb.forEach(function (b) { addText(L, shiftBlock(b, cx, 0)); });
            L.wordmark = { arr: 'C', shield: L.badge, texts: kb };
        }
        if (cfit) L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, 'center', cx, py0 + ph - pad - cH, 'credit'));
    }

    // ---- corner tag: a small lockup on a plate; the credit in a bottom corner ----
    function cornerLayout(L, o) {
        var box = L.box, s = L.s, m = L.cm, ms = o.ms;
        var sideL = o.side === 'left';
        var short = Math.min(box.w, box.h);
        var artH = short * 0.13 * o.k;
        var g0 = shieldGeom(o.badge, artH, artH * 1.5, 'none');
        var pad = Math.max(10 * s, (g0 ? g0.w : artH) * 0.22);
        var maxW = Math.min(box.w * 0.72, box.w - 2 * m) - 2 * pad;
        var lk = bestLockup(ms, o.badge, artH, o.wordmark, 'A', maxW, o.shield.backing, s, 'fill');
        var cfit = o.creditFit(box.w - 2 * m);
        var cH = cfit ? blockH(cfit.lines.length, cfit.px, 1.2) : 0;
        if (lk) {
            var pw = lk.w + 2 * pad, ph = lk.h + 2 * pad;
            // Keep the plate clear of the credit's corner on short sizes.
            var maxPH = box.h - 2 * m - o.reserveTop - o.reserveBottom - cH - m * 0.5;
            if (ph > maxPH && maxPH > 0) {
                lk = bestLockup(ms, o.badge, artH * Math.max(0.3, (maxPH - 2 * pad) / lk.h), o.wordmark, 'A', maxW, o.shield.backing, s, 'fill');
                pw = lk.w + 2 * pad; ph = lk.h + 2 * pad;
            }
            var x = sideL ? box.x + m : box.x + box.w - m - pw;
            var y = box.y + m + o.reserveTop;
            L.fills.push({ kind: 'plate', x: x, y: y, w: pw, h: ph, r: Math.min(pw, ph) * 0.12 });
            moveLockup(lk, x + pad, y + pad);
            L.badge = lk.shield;
            if (lk.texts.length) L.wordmark = lk;
            lk.texts.forEach(function (b) { addText(L, b); });
        }
        if (cfit) {
            var corner = sideL ? 'right' : 'left';
            var ax = corner === 'right' ? box.x + box.w - m : box.x + m;
            L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, corner, ax, box.y + box.h - m - o.reserveBottom - cH, 'credit', 'photo'));
        }
    }

    // ---- badge watermark and no frame ----
    function markLayout(L, o) {
        var box = L.box, s = L.s, m = L.cm, ms = o.ms;
        var wm = o.layout === 'watermark';
        var g = wm ? shieldGeom(o.badge, Math.min(150 * s * o.k, box.h - 2 * m), 200 * s * o.k, o.shield.backing) : null;
        if (g && g.h > box.h - 2 * m) g = scaleGeom(o.badge, g, (box.h - 2 * m) / g.h, o.shield.backing);
        var bottom = box.y + box.h - m - o.reserveBottom;
        if (g) L.badge = placeShield(g, o.side === 'left' ? box.x + m : box.x + box.w - m - g.w, Math.max(box.y, bottom - g.h), 0.9);
        if (o.credit) {
            // The credit takes the corner away from the badge and only the width beside it.
            var corner = wm ? (o.side === 'left' ? 'right' : 'left') : 'right';
            var room = box.w - 2 * m - (g ? g.w + 24 * s : 0);
            var start = Math.max(L.creditMinPx, Math.round((wm ? 30 : 26) * s * o.cScale));
            var f = fitCredit(ms.credit, o.credit, room, start, L.creditMinPx);
            var h = blockH(f.lines.length, f.px, 1.2);
            var ax = corner === 'right' ? box.x + box.w - m : box.x + m;
            L.credit = addText(L, textBlock(ms.credit, f, f.px * 1.2, corner, ax, Math.max(box.y, bottom - h), 'credit', 'photo'));
        }
    }

    // ---- readable text on a fill ----

    function luminance(hex) {
        var c = parseHex(hex).map(function (v) {
            v /= 255;
            return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
        });
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    }

    function contrastRatio(a, b) {
        var la = luminance(a), lb = luminance(b);
        return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
    }

    var TEXT_LIGHT = '#ffffff';
    var TEXT_DARK = '#111111';

    // The text colour that reads best against every stop of a fill (its
    // worst stop decides). shadow: true when even that falls under 4.5:1.
    function readableText(stops) {
        stops = stops && stops.length ? stops : ['#14285a'];
        function worst(text) {
            var w = Infinity;
            for (var i = 0; i < stops.length; i++) w = Math.min(w, contrastRatio(text, stops[i]));
            return w;
        }
        var wl = worst(TEXT_LIGHT), wd = worst(TEXT_DARK);
        var light = wl >= wd;
        return { color: light ? TEXT_LIGHT : TEXT_DARK, shadow: (light ? wl : wd) < 4.5, contrast: light ? wl : wd };
    }

    // ---- colour: HSL, tone-on-tone, tinctures, heraldry palette ----

    function hexOf(rgb) {
        return '#' + rgb.map(function (v) { var h = Math.round(clamp(v, 0, 255)).toString(16); return h.length < 2 ? '0' + h : h; }).join('');
    }

    /** '#rrggbb' -> [h 0..360, s 0..1, l 0..1] */
    function hexToHsl(hex) {
        var c = parseHex(hex), r = c[0] / 255, g = c[1] / 255, b = c[2] / 255;
        var mx = Math.max(r, g, b), mn = Math.min(r, g, b), l = (mx + mn) / 2, d = mx - mn, h = 0, s = 0;
        if (d > 0) {
            s = d / (1 - Math.abs(2 * l - 1));
            if (mx === r) h = 60 * (((g - b) / d) % 6);
            else if (mx === g) h = 60 * ((b - r) / d + 2);
            else h = 60 * ((r - g) / d + 4);
            if (h < 0) h += 360;
        }
        return [h, s, l];
    }

    function hslToHex(h, s, l) {
        s = clamp(s, 0, 1); l = clamp(l, 0, 1);
        var c = (1 - Math.abs(2 * l - 1)) * s, hp = ((h % 360) + 360) % 360 / 60, x = c * (1 - Math.abs((hp % 2) - 1)), m = l - c / 2;
        var rgb = hp < 1 ? [c, x, 0] : hp < 2 ? [x, c, 0] : hp < 3 ? [0, c, x] : hp < 4 ? [0, x, c] : hp < 5 ? [x, 0, c] : [c, 0, x];
        return hexOf(rgb.map(function (v) { return (v + m) * 255; }));
    }

    // Tone-on-tone: one hue, darker -> lighter, `spread` of HSL lightness
    // apart (0.08..0.12, default 0.10), centred on the colour and kept inside
    // 2..98%. -> [darker, lighter]
    function toneStops(hex, spread) {
        var sp = num(spread, 0.08, 0.12, 0.1);
        var h = hexToHsl(hex);
        var lo = h[2] - sp / 2, hi = h[2] + sp / 2;
        if (lo < 0.02) { hi += 0.02 - lo; lo = 0.02; }
        if (hi > 0.98) { lo -= hi - 0.98; hi = 0.98; }
        return [hslToHex(h[0], h[1], lo), hslToHex(h[0], h[1], hi)];
    }

    // The heraldic tinctures, tuned for screens and for text on them. The
    // metals (or, argent) take dark text; the colours take light text.
    var TINCTURES = [
        { key: 'or', label: 'Or', hint: 'gold', hex: '#c9a227', metal: true },
        { key: 'argent', label: 'Argent', hint: 'silver', hex: '#ecebe6', metal: true },
        { key: 'gules', label: 'Gules', hint: 'red', hex: '#9e1b1e', metal: false },
        { key: 'azure', label: 'Azure', hint: 'blue', hex: '#1f3f7a', metal: false },
        { key: 'vert', label: 'Vert', hint: 'green', hex: '#1e6b3a', metal: false },
        { key: 'purpure', label: 'Purpure', hint: 'purple', hex: '#5e2d79', metal: false },
        { key: 'sable', label: 'Sable', hint: 'black', hex: '#1b1b1b', metal: false }
    ];

    // A colour reads as a metal when it is light (relative luminance >= 0.3:
    // or, argent and their tints); everything darker is a colour.
    function isMetal(hex) { return luminance(hex) >= 0.3; }

    function nearestTincture(hex) {
        var c = parseHex(hex), best = TINCTURES[0], bd = Infinity;
        TINCTURES.forEach(function (t) {
            var q = parseHex(t.hex), d = Math.pow(c[0] - q[0], 2) + Math.pow(c[1] - q[1], 2) + Math.pow(c[2] - q[2], 2);
            if (d < bd) { bd = d; best = t; }
        });
        return best;
    }

    // The rule of tincture for text on the fill: light text (argent) on a
    // metal, or dark text (sable) on a colour, is a clash. The text colour is
    // the one readableText picks, so a clash means a mid-tone (or a gradient
    // that spans a metal and a colour) where neither reads cleanly. A warning,
    // never a block. -> {clash, text, textMetal, on: [{hex, metal, name}]}
    function tinctureClash(stops) {
        stops = stops && stops.length ? stops : ['#14285a'];
        var rt = readableText(stops);
        var textMetal = rt.color === TEXT_LIGHT;
        var on = stops.map(function (h) { return { hex: h, metal: isMetal(h), name: nearestTincture(h).label }; });
        var bad = on.filter(function (o) { return o.metal === textMetal; });
        return { clash: bad.length > 0, text: rt.color, textMetal: textMetal, on: on, bad: bad };
    }

    // Up to `max` (3..5) colours of a heraldry badge, most used first: RGBA
    // in; transparent, near-transparent and near-white pixels (the ground) are
    // ignored. Pixels are binned at 5 bits a channel; each pick is its bin's
    // mean, and later bins within a short RGB distance of a pick fold into it.
    // Colours under 3% of the device are dropped. -> ['#rrggbb', ...]
    function extractPalette(data, max) {
        max = Math.max(1, Math.min(5, max | 0 || 5));
        var bins = {}, n = 0;
        for (var i = 0; i + 3 < data.length; i += 4) {
            if (data[i + 3] < 200) continue;
            var r = data[i], g = data[i + 1], b = data[i + 2];
            if (Math.min(r, g, b) >= 232) continue;
            var key = ((r >> 3) << 10) | ((g >> 3) << 5) | (b >> 3);
            var e = bins[key] || (bins[key] = { n: 0, r: 0, g: 0, b: 0 });
            e.n++; e.r += r; e.g += g; e.b += b;
            n++;
        }
        if (!n) return [];
        var list = Object.keys(bins).map(function (k) { var e = bins[k]; return { n: e.n, c: [e.r / e.n, e.g / e.n, e.b / e.n] }; })
            .sort(function (a, b) { return b.n - a.n; });
        var picks = [];
        list.forEach(function (e) {
            for (var j = 0; j < picks.length; j++) {
                var p = picks[j].c;
                if (Math.hypot(p[0] - e.c[0], p[1] - e.c[1], p[2] - e.c[2]) < 56) { picks[j].n += e.n; return; }
            }
            picks.push({ n: e.n, c: e.c });
        });
        return picks.filter(function (p) { return p.n / n >= 0.03; })
            .sort(function (a, b) { return b.n - a.n; })
            .slice(0, max)
            .map(function (p) { return hexOf(p.c); });
    }

    // The "fade into the photo" fill. A band or panel feathers out only
    // toward the main photo area (the larger side past it), over at least 20%
    // of the canvas's short side (never more than the room there), with eased
    // stops (FADE_STOPS). On the other side, a strip of photo under 15% of
    // the canvas (a sliver that would read as a smudge) is filled solid to
    // the edge instead; a larger one is left as photo. The fill itself, and
    // so every text on it, is unchanged. inner: the border's inner edge (0
    // without one). -> {fades: [{x, y, w, h, x0, y0, x1, y1}] (opaque at
    // (x0,y0), clear at (x1,y1)), solids: [{x, y, w, h}]}
    var FADE_STOPS = [[0, 1], [0.25, 0.8], [0.5, 0.45], [0.8, 0.15], [1, 0]];
    function fadeRects(f, W, H, inner) {
        inner = inner || 0;
        var tol = inner + 1;
        var out = { fades: [], solids: [] };
        var len = 0.2 * Math.min(W, H);
        var band = f.w >= W - 2 * tol - 1, col = !band && f.h >= H - 2 * tol - 1;
        if (!band && !col) return out;
        // a = the room before the fill (above / left), b = after it (below / right).
        var full = band ? H : W, p0 = band ? f.y : f.x, p1 = p0 + (band ? f.h : f.w);
        var a = Math.max(0, p0 - inner), b = Math.max(0, full - inner - p1);
        var mainAfter = b > a;
        var sides = [{ after: false, room: a }, { after: true, room: b }];
        sides.forEach(function (sd) {
            if (sd.room <= 0.5) return;
            var isMain = sd.after === mainAfter;
            var r;
            if (sd.room < 0.15 * full) {
                r = sd.after ? { s: p1, e: full - inner } : { s: inner, e: p0 };
                out.solids.push(band ? { x: f.x, y: r.s, w: f.w, h: r.e - r.s } : { x: r.s, y: f.y, w: r.e - r.s, h: f.h });
                return;
            }
            if (!isMain) return;
            var l = Math.min(len, sd.room);
            var from = sd.after ? p1 : p0, to = sd.after ? p1 + l : p0 - l;
            var lo = Math.min(from, to);
            out.fades.push(band
                ? { x: f.x, y: lo, w: f.w, h: l, x0: 0, y0: from, x1: 0, y1: to }
                : { x: lo, y: f.y, w: l, h: f.h, x0: from, y0: 0, x1: to, y1: 0 });
        });
        return out;
    }

    // Tuned heraldry swatches: the badge's raw colours brought into a
    // banner-usable range. Hue kept, saturation capped at 0.75; colours sit
    // at 22-42% lightness, metals (light, saturated: or) at 45-62%; near
    // greys become argent (light) or a deep sable (dark). Near-duplicates
    // after tuning are dropped; the first swatch is the one that contrasts
    // most with the badge's dominant colour (so a band in it sets the badge
    // off). palette: raw hexes, most used first. -> [{hex, raw}]
    function tuneColor(hex) {
        var h = hexToHsl(hex);
        if (h[1] < 0.15) {
            if (h[2] > 0.6) return '#ecebe6';
            return hslToHex(h[0], h[1], clamp(h[2], 0.08, 0.2));
        }
        var s = Math.min(h[1], 0.75);
        if (isMetal(hex) && h[0] >= 35 && h[0] <= 65) return hslToHex(h[0], s, clamp(h[2], 0.45, 0.62));
        return hslToHex(h[0], s, clamp(h[2], 0.22, 0.42));
    }
    function heraldrySwatches(palette) {
        var out = [];
        (palette || []).forEach(function (raw) {
            var t = tuneColor(raw), c = parseHex(t);
            for (var i = 0; i < out.length; i++) {
                var q = parseHex(out[i].hex);
                if (Math.hypot(c[0] - q[0], c[1] - q[1], c[2] - q[2]) < 24) return;
            }
            out.push({ hex: t, raw: raw.toLowerCase() });
        });
        if (out.length > 1) {
            var dom = palette[0], bi = 0, best = -1;
            out.forEach(function (o, i) {
                var d = deltaE(o.hex, dom) + 10 * contrastRatio(o.hex, dom);
                if (d > best) { best = d; bi = i; }
            });
            out.unshift(out.splice(bi, 1)[0]);
        }
        return out;
    }

    // CIE76 colour difference (sRGB -> Lab, D65).
    function toLab(hex) {
        var c = parseHex(hex).map(function (v) { v /= 255; return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
        var x = (0.4124 * c[0] + 0.3576 * c[1] + 0.1805 * c[2]) / 0.95047;
        var y = 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
        var z = (0.0193 * c[0] + 0.1192 * c[1] + 0.9505 * c[2]) / 1.08883;
        var fn = function (t) { return t > 0.008856 ? Math.cbrt(t) : 7.787 * t + 16 / 116; };
        var fx = fn(x), fy = fn(y), fz = fn(z);
        return [116 * fy - 16, 500 * (fx - fy), 200 * (fy - fz)];
    }
    function deltaE(a, b) {
        var p = toLab(a), q = toLab(b);
        return Math.hypot(p[0] - q[0], p[1] - q[1], p[2] - q[2]);
    }

    // The badge's rim colour: the mean of its opaque pixels (alpha >= 200)
    // within r px of transparency (alpha < 128, or the image edge). RGBA in.
    // -> '#rrggbb' | null (no transparent edge: an opaque badge on its plate)
    function rimColor(data, w, h, r) {
        r = r || 2;
        var n = 0, R = 0, G = 0, B = 0;
        var clear = function (x, y) { return x < 0 || y < 0 || x >= w || y >= h || data[(y * w + x) * 4 + 3] < 128; };
        var sawClear = false;
        for (var y = 0; y < h; y++) {
            for (var x = 0; x < w; x++) {
                var i = (y * w + x) * 4;
                if (data[i + 3] < 128) { sawClear = true; continue; }
                if (data[i + 3] < 200) continue;
                var near = false;
                for (var dy = -r; dy <= r && !near; dy++) for (var dx = -r; dx <= r; dx++) if (clear(x + dx, y + dy)) { near = true; break; }
                if (!near) continue;
                n++; R += data[i]; G += data[i + 1]; B += data[i + 2];
            }
        }
        return n && sawClear ? hexOf([R / n, G / n, B / n]) : null;
    }

    // Does the badge stand off the fill under it? rim: the mean colour of
    // the badge's outer edge (its opaque pixels next to transparency). It
    // fails against any stop closer than ΔE 20 or under 1.6:1 contrast, or
    // in the same hue family (hues within 30°, both saturated over 0.35)
    // under 2.5:1 (an orange-red phoenix on gules: ΔE 34, 1.96:1, and it
    // still sinks in). The fix is a thin fimbriation (edge) in argent on a
    // dark fill, sable on a light one.
    // -> {ok, edge, dE, contrast, sameHue} (ok when rim is unknown)
    function badgeSeparation(rim, stops) {
        stops = stops && stops.length ? stops : ['#14285a'];
        var edge = readableText(stops).color === TEXT_LIGHT ? '#ecebe6' : '#1b1b1b';
        if (!rim) return { ok: true, edge: edge, dE: Infinity, contrast: Infinity, sameHue: false };
        var dE = Infinity, cr = Infinity, same = false, rh = hexToHsl(rim);
        stops.forEach(function (st) {
            var e = deltaE(rim, st), c = contrastRatio(rim, st), sh = hexToHsl(st);
            var dh = Math.abs(rh[0] - sh[0]);
            dh = Math.min(dh, 360 - dh);
            if (dh < 30 && rh[1] > 0.35 && sh[1] > 0.35 && c < 2.5) same = true;
            dE = Math.min(dE, e); cr = Math.min(cr, c);
        });
        return { ok: !(dE < 20 || cr < 1.6 || same), edge: edge, dE: dE, contrast: cr, sameHue: same };
    }

    // Ink for text set on the photo when the photo may not be under it: with
    // the colour-edged "whole" fit, a text box not wholly inside the fitted
    // photo sits (partly) on the banner colour, so it takes that colour's
    // readable ink, with a halo for the part over the photo. fit: the fitted
    // photo rect, or null (fill / blurred fits: always photo).
    // -> {color, halo, on: 'photo' | 'fill'}
    function photoTextInk(box, fit, stops) {
        var E = 0.5;
        if (!fit || (box.x >= fit.x - E && box.y >= fit.y - E && box.x + box.w <= fit.x + fit.w + E && box.y + box.h <= fit.y + fit.h + E)) {
            return { color: TEXT_LIGHT, halo: 'rgba(0,0,0,0.7)', on: 'photo' };
        }
        var r = readableText(stops);
        return { color: r.color, halo: r.color === TEXT_LIGHT ? 'rgba(0,0,0,0.6)' : 'rgba(255,255,255,0.7)', on: 'fill' };
    }

    // ---- photo fit and orientation (per size) ----

    // The image's size once rotated by rot (0 | 90 | 180 | 270, clockwise).
    function orientDims(w, h, rot) {
        return rot === 90 || rot === 270 ? { w: h, h: w } : { w: w, h: h };
    }

    // The focal point (fractions) after a clockwise rotation, then a
    // horizontal flip (in the rotated image).
    function orientFocal(fx, fy, rot, flip) {
        fx = isFinite(fx) ? clamp(fx, 0, 1) : 0.5;
        fy = isFinite(fy) ? clamp(fy, 0, 1) : 0.5;
        var x = fx, y = fy;
        if (rot === 90) { x = 1 - fy; y = fx; } else if (rot === 180) { x = 1 - fx; y = 1 - fy; } else if (rot === 270) { x = fy; y = 1 - fx; }
        if (flip) x = 1 - x;
        return { x: x, y: y };
    }

    // The same view, mirrored: a crop of the image flipped horizontally.
    function flipCrop(crop, imgW) {
        return { x: clamp(imgW - crop.x - crop.w, 0, Math.max(0, imgW - crop.w)), y: crop.y, w: crop.w, h: crop.h };
    }

    // The whole image scaled to fit inside R (letterboxed), centred.
    function fitRect(imgW, imgH, R) {
        var k = Math.min(R.w / imgW, R.h / imgH);
        var w = imgW * k, h = imgH * k;
        return { x: R.x + (R.w - w) / 2, y: R.y + (R.h - h) / 2, w: w, h: h };
    }

    // The centred source rect of the image with R's shape (the blurred
    // extension behind a fitted photo covers R with it).
    function coverCrop(imgW, imgH, R) {
        var s = maxCropSize(imgW, imgH, R.w, R.h);
        return { x: (imgW - s.w) / 2, y: (imgH - s.h) / 2, w: s.w, h: s.h };
    }

    // The source rect (in the unturned photo) behind a rect of the photo as
    // a size sees it, turned rot (clockwise) then flipped. W, H: the unturned
    // photo. Drawn under the inverse transform, this avoids ever building a
    // turned copy of the master (a full-size canvas).
    function unorientRect(r, W, H, rot, flip) {
        var d = orientDims(W, H, rot);
        var x = flip ? d.w - r.x - r.w : r.x, y = r.y, w = r.w, h = r.h;
        if (rot === 90) return { x: y, y: H - x - w, w: h, h: w };
        if (rot === 180) return { x: W - x - w, y: H - y - h, w: w, h: h };
        if (rot === 270) return { x: W - y - h, y: x, w: h, h: w };
        return { x: x, y: y, w: w, h: h };
    }

    // Where a "whole" fit places the photo: the region, less a full-width
    // band in it (the larger side of the band), so the band never covers it.
    function fitArea(R, fills) {
        var out = { x: R.x, y: R.y, w: R.w, h: R.h };
        (fills || []).forEach(function (f) {
            if (f.kind !== 'band' || f.w < R.w * 0.9) return;
            var above = Math.max(0, f.y - out.y), below = Math.max(0, out.y + out.h - (f.y + f.h));
            if (above <= 0 && below <= 0) return;
            if (above >= below) out = { x: out.x, y: out.y, w: out.w, h: above };
            else out = { x: out.x, y: f.y + f.h, w: out.w, h: below };
        });
        return out;
    }

    // ---- "Surprise me" ----

    /*
     * The doc of a post in a new style: layout, shape, edge, pattern, font,
     * logo settings, border style and the photo's look. Never what it says or a
     * colour, and never the photo or its crops. o: {rand() 0..1, fields (those
     * now holding words: only the layouts that set the most of them are used), fonts (keys),
     * photo (is there one), words, avoid (layout keys lately seen)}.
     */
    function shuffleLook(doc, o) {
        var d = JSON.parse(JSON.stringify(doc)), rand = o.rand || Math.random;
        var pick = function (list) { return list[Math.min(list.length - 1, Math.floor(rand() * list.length))]; };
        var pickKey = function (list) { return pick(list).key; };
        var noPhoto = { block: 1, notch: 1, prints: 1, spotlight: 1, plaque: 1, split: 1, lower_third: 1 };   // these need one to frame
        var holds = function (set) { return (o.fields || []).filter(function (f) { return set.indexOf(f) >= 0; }).length; };
        // The set of words the art layouts take: the post's own, unless another holds more of what is typed.
        var words = o.words;
        Object.keys(WORDS).forEach(function (w) { if (holds(WORDS[w]) > holds(WORDS[words])) words = w; });
        var usable = LAYOUTS.filter(function (l) {
            return !l.retired && l.key !== 'none' && (o.photo || !noPhoto[l.key]) && (!l.poster || l.key.slice(7) === words);
        });
        var most = Math.max.apply(null, usable.map(function (l) { return holds(fieldsOf(l.key, words)); }));
        var fits = usable.filter(function (l) { return holds(fieldsOf(l.key, words)) === most; });
        var fresh = fits.filter(function (l) { return (o.avoid || []).indexOf(l.key) < 0; });
        var lay = pick(fresh.length ? fresh : fits), sh = d.shield;
        d.layouts = {};
        d.lastLayout = lay.key;
        d.words = words;
        d.sides[lay.key] = pick(['left', 'right']);
        d.band = pick(['S', 'M', 'L']);
        d.shape = pickKey(SHAPES);
        d.edge = pickKey(EDGES);
        d.pattern = pick([PATTERNS[0].key, pickKey(PATTERNS), pickKey(PATTERNS)]);
        if (o.fonts && o.fonts.length) d.font = pick(o.fonts);
        sh.size = pick(['S', 'M', 'M', 'L']);
        sh.placement = pick(['band', 'break', 'corner']);
        sh.backing = pick(['none', 'none', 'none', 'ring', 'disc', 'plate']);
        sh.shadow = pick(['off', 'soft']);
        d.border.style = lay.art ? 'none' : pick(['none', 'none', 'keyline', 'double', 'mat']);
        // A wash, sepia or two-colour photo is a choice of colour: it stays.
        if (d.look.kind === 'none' || d.look.kind === 'bw') d.look.kind = pick(['none', 'none', 'none', 'bw']);
        d.look.vignette = pick([0, 0, 0.3]);
        return d;
    }

    // ---- undo / redo ----

    // A history of snapshots (strings, e.g. JSON of the studio's doc). After
    // each change the caller records (before, after, key, time): a change
    // with the same key as the last one within `window` ms (a drag, a slider,
    // typing) folds into that step; seal() ends the fold (pointer up).
    function createHistory(opt) {
        opt = opt || {};
        var limit = opt.limit > 0 ? opt.limit : 100;
        var win = opt.window > 0 ? opt.window : 1000;
        var undo = [], redo = [], lastKey = null, lastT = -Infinity;
        return {
            record: function (before, after, key, t) {
                if (before === after) return false;
                t = +t || 0;
                if (key && key === lastKey && t - lastT <= win) { lastT = t; redo.length = 0; return false; }
                undo.push(before);
                if (undo.length > limit) undo.shift();
                redo.length = 0;
                lastKey = key || null;
                lastT = t;
                return true;
            },
            undo: function (current) {
                if (!undo.length) return null;
                redo.push(current);
                lastKey = null;
                return undo.pop();
            },
            redo: function (current) {
                if (!redo.length) return null;
                undo.push(current);
                lastKey = null;
                return redo.pop();
            },
            seal: function () { lastKey = null; },
            clear: function () { undo.length = 0; redo.length = 0; lastKey = null; },
            canUndo: function () { return undo.length > 0; },
            canRedo: function () { return redo.length > 0; }
        };
    }

    // ---- what a layout lost, and the words on the image ----

    function squash(t) { return String(t == null ? '' : t).replace(/\s+/g, '').toLowerCase(); }

    // The texts a layout was asked to set but shortened (ellipsized or cut)
    // or left out. want: {title, subtitle, place, rank, award}.
    // -> [{role, kind: 'shortened'|'dropped'}]
    function layoutIssues(L, want) {
        want = want || {};
        var fields = L.fields || (LAYOUT_BY_KEY[L.layout] || {}).fields || [];
        var roles = { title: 'title', subtitle: 'subtitle', place: 'place', rank: 'awardRank', award: 'award', when: 'when', eyebrow: 'eyebrow' };
        var out = [];
        Object.keys(roles).forEach(function (field) {
            var text = String(want[field] || '').trim();
            if (!text || fields.indexOf(field) < 0) return;
            var role = roles[field];
            var b = null;
            for (var i = 0; i < L.texts.length; i++) if (L.texts[i].role === role) { b = L.texts[i]; break; }
            if (!b || !b.lines.length) out.push({ role: field, kind: 'dropped' });
            else if (b.cut || squash(b.lines.join(' ')) !== squash(text)) out.push({ role: field, kind: 'shortened' });
        });
        return out;
    }

    // The words set on the image, in reading order: title, subtitle, award
    // rank and award, date, place, group name (rank + name), credit.
    // full: {role: text} the whole source text for a role that is on the
    // image (so a title shortened to fit, or caps set from "Kingdom of", is
    // read out as written).
    function imageWords(L, full) {
        var by = {};
        full = full || {};
        (L.texts || []).forEach(function (b) {
            if (!b.lines.length) return;
            if (by[b.role] && full[b.role]) return;
            var t = full[b.role] ? String(full[b.role]) : b.lines.join(' ');
            (by[b.role] = by[b.role] || []).push(t.replace(/\s+/g, ' ').trim());
        });
        var one = function (r) { return (by[r] || []).join(' '); };
        var out = [];
        ['eyebrow', 'title', 'subtitle', 'awardRank', 'award', 'when'].forEach(function (r) { if (one(r)) out.push(one(r)); });
        var date = [one('day'), one('mon')].filter(Boolean).join(' ');
        if (date) out.push(date);
        if (one('place')) out.push(one('place'));
        var group = [one('rank'), one('name')].filter(Boolean).join(' ');
        if (group) out.push(group);
        if (one('credit')) out.push(one('credit'));
        return out;
    }

    // Alt text for a post: what the photo shows (its description, else its
    // title, cut at a word near 220 characters), a few of its tags, then the
    // words on the image, quoted. o: {description, photoTitle, tags[], words[]}
    function altText(o) {
        o = o || {};
        var base = String(o.description || '').replace(/\s+/g, ' ').trim() || String(o.photoTitle || '').replace(/\s+/g, ' ').trim();
        if (base.length > 220) base = base.slice(0, 220).replace(/\s+\S*$/, '') + ELLIPSIS;
        if (o.noPhoto) base = 'A graphic with words';
        if (!base) base = 'A photo';
        if (!/[.!?…]$/.test(base)) base += '.';
        var parts = [base];
        var tags = (o.tags || []).map(function (t) { return String(t && t.name != null ? t.name : t).replace(/-/g, ' ').trim(); })
            .filter(Boolean).slice(0, 6);
        if (tags.length) parts.push('Shows: ' + tags.join(', ') + '.');
        var seen = {};
        var words = (o.words || []).map(function (w) { return String(w || '').replace(/\s+/g, ' ').trim(); })
            .filter(function (w) { var k = w.toLowerCase(); if (!w || seen[k]) return false; seen[k] = 1; return true; });
        if (words.length) parts.push('Text on the image: ' + words.map(function (w) { return '“' + w + '”'; }).join(', ') + '.');
        return parts.join(' ');
    }

    // ---- credit ----

    function creditRequired(photo) {
        if (!photo) return false;
        var v = photo.credit_required;
        return v === true || v === 1 || v === '1';
    }

    function creditLine(credit) { return 'Photo: ' + credit; }

    function captionText(credit) { return 'Photo: ' + credit; }

    // ---- tags ----

    var TAG_MAX = 40;

    // Port of PHP ImpTag::normalize: byte-for-byte on ASCII. PHP's trim set,
    // strtolower (ASCII only) and PCRE \s without /u (ASCII whitespace only).
    function normalizeTag(raw) {
        var s = String(raw == null ? '' : raw);
        s = s.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
        s = s.replace(/[A-Z]/g, function (ch) { return ch.toLowerCase(); });
        s = s.replace(/[ \t\n\x0B\f\r_]+/g, '-');
        s = s.replace(/[^a-z0-9-]/g, '');
        s = s.replace(/-{2,}/g, '-').replace(/^-+|-+$/g, '');
        return s.slice(0, TAG_MAX).replace(/-+$/, '');
    }

    // ---- downsize ----

    var QUALITY_STEPS = [0.9, 0.85, 0.8, 0.75, 0.7];

    // attempt 0..4 lowers JPEG quality; later attempts hold 0.7 and scale by 0.85 each.
    function downsizePlan(attempt) {
        var a = Math.max(0, Math.floor(+attempt) || 0);
        if (a < QUALITY_STEPS.length) return { quality: QUALITY_STEPS[a], scale: 1 };
        return { quality: 0.7, scale: Math.pow(0.85, a - (QUALITY_STEPS.length - 1)) };
    }

    // ---- zip ----

    var CRC_TABLE = (function () {
        var t = new Array(256);
        for (var n = 0; n < 256; n++) {
            var c = n;
            for (var k = 0; k < 8; k++) c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1);
            t[n] = c >>> 0;
        }
        return t;
    })();

    function crc32(bytes) {
        var c = 0xFFFFFFFF;
        for (var i = 0; i < bytes.length; i++) c = CRC_TABLE[(c ^ bytes[i]) & 255] ^ (c >>> 8);
        return (c ^ 0xFFFFFFFF) >>> 0;
    }

    function utf8(str) {
        if (typeof TextEncoder !== 'undefined') return new TextEncoder().encode(str);
        var bin = unescape(encodeURIComponent(str));
        var out = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
        return out;
    }

    // Default DOS timestamp (2026-01-01 00:00:00), so output without a date is deterministic.
    var DOS_TIME = 0;
    var DOS_DATE = ((2026 - 1980) << 9) | (1 << 5) | 1;
    var UTF8_FLAG = 0x0800;

    // A Date -> {time, date} in DOS format (local time, 2-second resolution).
    // Invalid dates use the default stamp; years outside 1980..2107 clamp.
    function dosStamp(d) {
        if (!(d instanceof Date) || !isFinite(d.getTime())) return { time: DOS_TIME, date: DOS_DATE };
        var y = d.getFullYear();
        if (y < 1980) return { time: 0, date: (1 << 5) | 1 };
        if (y > 2107) return { time: (23 << 11) | (59 << 5) | 29, date: (127 << 9) | (12 << 5) | 31 };
        return {
            time: (d.getHours() << 11) | (d.getMinutes() << 5) | (d.getSeconds() >> 1),
            date: ((y - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate()
        };
    }

    // Store-only (method 0) zip of [{name, data:Uint8Array}] with UTF-8 names.
    // date (optional Date) stamps every entry; without it the fixed default is used.
    function zipStore(files, date) {
        files = files || [];
        var stamp = dosStamp(date);
        var entries = [];
        var size = 22;
        for (var i = 0; i < files.length; i++) {
            var name = utf8(String(files[i].name));
            var data = files[i].data || new Uint8Array(0);
            entries.push({ name: name, data: data, crc: crc32(data), offset: 0 });
            size += 30 + name.length + data.length + 46 + name.length;
        }
        var out = new Uint8Array(size);
        var v = new DataView(out.buffer);
        var p = 0;
        function header(e, central) {
            v.setUint32(p, central ? 0x02014b50 : 0x04034b50, true); p += 4;
            if (central) { v.setUint16(p, 20, true); p += 2; } // version made by
            v.setUint16(p, 20, true); p += 2;                   // version needed
            v.setUint16(p, UTF8_FLAG, true); p += 2;
            v.setUint16(p, 0, true); p += 2;                    // method: store
            v.setUint16(p, stamp.time, true); p += 2;
            v.setUint16(p, stamp.date, true); p += 2;
            v.setUint32(p, e.crc, true); p += 4;
            v.setUint32(p, e.data.length, true); p += 4;
            v.setUint32(p, e.data.length, true); p += 4;
            v.setUint16(p, e.name.length, true); p += 2;
            v.setUint16(p, 0, true); p += 2;                    // extra length
            if (central) {
                v.setUint16(p, 0, true); p += 2;                // comment length
                v.setUint16(p, 0, true); p += 2;                // disk number
                v.setUint16(p, 0, true); p += 2;                // internal attrs
                v.setUint32(p, 0, true); p += 4;                // external attrs
                v.setUint32(p, e.offset, true); p += 4;
            }
            out.set(e.name, p); p += e.name.length;
        }
        for (i = 0; i < entries.length; i++) {
            entries[i].offset = p;
            header(entries[i], false);
            out.set(entries[i].data, p); p += entries[i].data.length;
        }
        var cdStart = p;
        for (i = 0; i < entries.length; i++) header(entries[i], true);
        var cdSize = p - cdStart;
        v.setUint32(p, 0x06054b50, true); p += 4;
        v.setUint16(p, 0, true); p += 2;
        v.setUint16(p, 0, true); p += 2;
        v.setUint16(p, entries.length, true); p += 2;
        v.setUint16(p, entries.length, true); p += 2;
        v.setUint32(p, cdSize, true); p += 4;
        v.setUint32(p, cdStart, true); p += 4;
        v.setUint16(p, 0, true);
        return out;
    }

    return {
        SIZES: SIZES,
        SIZE_GROUPS: SIZE_GROUPS,
        contentBox: contentBox,
        avoidRect: avoidRect,
        clearOf: clearOf,
        CREDIT_FLOOR: CREDIT_FLOOR,
        initialCrop: initialCrop,
        fitCrop: fitCrop,
        panCrop: panCrop,
        zoomCrop: zoomCrop,
        applyLook: applyLook,
        lookIsNeutral: lookIsNeutral,
        scrimSpec: scrimSpec,
        vignetteSpec: vignetteSpec,
        duotoneDark: duotoneDark,
        DUO_LIGHT: DUO_LIGHT,
        hexToHsl: hexToHsl,
        hslToHex: hslToHex,
        toneStops: toneStops,
        TINCTURES: TINCTURES,
        isMetal: isMetal,
        nearestTincture: nearestTincture,
        tinctureClash: tinctureClash,
        extractPalette: extractPalette,
        fadeRects: fadeRects,
        FADE_STOPS: FADE_STOPS,
        tuneColor: tuneColor,
        heraldrySwatches: heraldrySwatches,
        deltaE: deltaE,
        badgeSeparation: badgeSeparation,
        rimColor: rimColor,
        photoTextInk: photoTextInk,
        unorientRect: unorientRect,
        fitArea: fitArea,
        orientDims: orientDims,
        orientFocal: orientFocal,
        flipCrop: flipCrop,
        fitRect: fitRect,
        coverCrop: coverCrop,
        createHistory: createHistory,
        layoutIssues: layoutIssues,
        imageWords: imageWords,
        altText: altText,
        fitText: fitText,
        fitCredit: fitCredit,
        fitBox: fitBox,
        graphemes: graphemes,
        clampText: clampText,
        darkest: darkest,
        liftAlpha: liftAlpha,
        shuffleLook: shuffleLook,
        LAYOUTS: LAYOUTS,
        SHAPES: SHAPES,
        EDGES: EDGES,
        PATTERNS: PATTERNS,
        WORDS: WORDS,
        fieldsOf: fieldsOf,
        frameLayout: frameLayout,
        posterColors: posterColors,
        veilAlpha: veilAlpha,
        veilStops: veilStops,
        brightest: brightest,
        regionCrop: regionCrop,
        autoSide: autoSide,
        isFlatArt: isFlatArt,
        contrastRatio: contrastRatio,
        readableText: readableText,
        creditRequired: creditRequired,
        creditLine: creditLine,
        captionText: captionText,
        normalizeTag: normalizeTag,
        downsizePlan: downsizePlan,
        crc32: crc32,
        zipStore: zipStore
    };
});
