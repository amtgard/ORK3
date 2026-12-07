/*
 * ImpCore: pure-logic helpers for the IMP post studio and upload page.
 *
 * Crop math, pixel looks, text fitting, credit rules, tag normalization, the
 * downsize step plan and a store-only zip writer. No DOM, no canvas, no
 * network: callers pass in pixel arrays, a measure function and byte arrays.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.ImpCore = factory();
})(this, function () {
    'use strict';

    // Output sizes, in display order. group: 'posts' | 'covers' | 'profile'.
    // safe: the centred area every device shows (preview guide only; the frame
    // is laid out inside it). circle: the platform crops to a circle (preview
    // guide only; the frame is laid out inside the circle's inscribed square).
    // frame: the size's own default frame, when it is not the studio's.
    var SIZES = {
        ig_square: { w: 1080, h: 1080, label: 'Instagram square', group: 'posts' },
        ig_portrait: { w: 1080, h: 1350, label: 'Instagram portrait', group: 'posts' },
        story: { w: 1080, h: 1920, label: 'Story / Reel', group: 'posts' },
        landscape: { w: 1200, h: 630, label: 'Facebook / X landscape', group: 'posts' },
        ig_landscape: { w: 1080, h: 566, label: 'Instagram landscape', group: 'posts' },
        pinterest: { w: 1000, h: 1500, label: 'Pinterest pin', group: 'posts' },
        fb_cover: { w: 1640, h: 624, label: 'Facebook page cover', group: 'covers' },
        fb_event: { w: 1920, h: 1005, label: 'Facebook event cover', group: 'covers' },
        fb_group: { w: 1640, h: 856, label: 'Facebook group cover', group: 'covers' },
        x_header: { w: 1500, h: 500, label: 'X / Twitter header', group: 'covers' },
        linkedin_banner: { w: 1584, h: 396, label: 'LinkedIn banner', group: 'covers' },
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

    // Largest output-ratio rectangle centred on the focal point (fx, fy in 0..1).
    function initialCrop(imgW, imgH, outW, outH, fx, fy) {
        var s = maxCropSize(imgW, imgH, outW, outH);
        fx = isFinite(fx) ? clamp(fx, 0, 1) : 0.5;
        fy = isFinite(fy) ? clamp(fy, 0, 1) : 0.5;
        return placeCrop(fx * imgW - s.w / 2, fy * imgH - s.h / 2, s.w, s.h, imgW, imgH);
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

    // Mutates RGBA data in place; alpha is never touched. The look is mixed in
    // by strength (default 1); brightness then contrast are applied after it.
    // Tint maps luminance onto black -> tint colour -> white.
    // Writes go straight into the Uint8ClampedArray, which clamps and rounds.
    function applyLook(data, look) {
        look = look || {};
        var kind = look.kind || 'none';
        var s = num(look.strength, 0, 1, 1);
        var b = num(look.brightness, -1, 1, 0) * 255;
        var c = num(look.contrast, -1, 1, 0) * 255;
        var f = (259 * (c + 255)) / (255 * (259 - c));
        var tc = parseHex(look.tint);
        var hasLook = kind !== 'none' && s > 0;
        if (!hasLook && b === 0 && c === 0) return data;

        for (var i = 0; i + 3 < data.length; i += 4) {
            var r = data[i], g = data[i + 1], bl = data[i + 2];
            if (hasLook) {
                var nr, ng, nb, L;
                if (kind === 'sepia') {
                    nr = 0.393 * r + 0.769 * g + 0.189 * bl;
                    ng = 0.349 * r + 0.686 * g + 0.168 * bl;
                    nb = 0.272 * r + 0.534 * g + 0.131 * bl;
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

    // ---- text ----

    // Greedy word wrap; a word wider than maxW is hard-broken by characters.
    function wrapWords(measure, words, maxW, px) {
        var lines = [];
        var line = '';
        for (var i = 0; i < words.length; i++) {
            var w = words[i];
            var cand = line ? line + ' ' + w : w;
            if (measure(cand, px) <= maxW) { line = cand; continue; }
            if (line) lines.push(line);
            line = '';
            while (measure(w, px) > maxW && w.length > 1) {
                var n = 1;
                while (n < w.length && measure(w.slice(0, n + 1), px) <= maxW) n++;
                lines.push(w.slice(0, n));
                w = w.slice(n);
            }
            line = w;
        }
        if (line) lines.push(line);
        return lines;
    }

    function ellipsize(measure, text, maxW, px) {
        var s = text;
        while (s && measure(s + ELLIPSIS, px) > maxW) s = s.slice(0, -1);
        s = s.replace(/\s+$/, '');
        return s + ELLIPSIS;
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
    // placement can be on it, breaking out of it, or in the corner.
    var LAYOUTS = [
        { key: 'lower_third', label: 'Lower-third banner', band: true, fields: ['title'] },
        { key: 'top_banner', label: 'Top banner', band: true, fields: ['title'] },
        { key: 'side_panel', label: 'Side panel', fields: ['title', 'subtitle'] },
        { key: 'crest_card', label: 'Crest title card', fields: ['title', 'subtitle'] },
        { key: 'event_card', label: 'Event card', band: true, fields: ['title', 'date', 'place'] },
        { key: 'award_card', label: 'Award card', fields: ['rank', 'title', 'award'] },
        { key: 'corner_tag', label: 'Corner tag', fields: [] },
        { key: 'split', label: 'Split photo / color', fields: ['title', 'subtitle'] },
        { key: 'watermark', label: 'Badge watermark', fields: [] },
        { key: 'none', label: 'No frame', fields: [] }
    ];
    var LAYOUT_BY_KEY = {};
    LAYOUTS.forEach(function (l) { LAYOUT_BY_KEY[l.key] = l; });
    // The round-1 frames are the lower third's two badge placements.
    var LEGACY_FRAMES = {
        banner_left: { layout: 'lower_third', placement: 'band' },
        banner_crest_right: { layout: 'lower_third', placement: 'break' }
    };

    var CAP = 0.7;            // cap height per em, for the cap-height rules
    var RANK_TRACK = 0.12;    // rank-line tracking in em (+120)
    var BAND_H = { S: 150, M: 190, L: 240 };   // fixed band heights at s = 1
    var SHIELD_K = { S: 0.8, M: 1, L: 1.22 };
    var BREAK_K = { S: 1.6, M: 1.7, L: 1.8 };  // breaking out: x band height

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
        for (var n = 2; !fitsWhole(fit, text) && n <= 12; n++) fit = fitText(measure, text, maxW, n, startPx, minPx);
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
    function textBlock(measure, fit, lineH, align, anchorX, top, role, ink) {
        var w = widest(measure, fit.lines, fit.px);
        var h = fit.lines.length ? (fit.lines.length - 1) * lineH + fit.px * 1.2 : 0;
        var x0 = align === 'right' ? anchorX - w : (align === 'center' ? anchorX - w / 2 : anchorX);
        return {
            role: role || '', ink: ink || 'fill', px: fit.px, lineH: lineH, lines: fit.lines, align: align, x: anchorX, top: top,
            track: role === 'rank' || role === 'mon' || role === 'awardRank' ? RANK_TRACK : 0,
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
    // cap height (never under 12 px at 1080); wraps rather than lose text.
    function rankFit(ms, rank, maxW, namePx, s) {
        var t = String(rank || '').trim().toUpperCase();
        if (!t) return null;
        // Legibility first: never under 15 px at 1080 (11 px absolute).
        var px = Math.max(Math.round(namePx * 0.5), Math.round(15 * s), 11);
        var f = fitCredit(ms.rank, t, maxW, px, Math.min(px, Math.max(11, Math.round(12 * s))));
        f.text = t;
        return f;
    }

    /*
     * The group lockup (shield + rank line + name line), laid out at (0,0).
     *   A horizontal: name cap height 0.30x the shield's height (never under
     *     0.22x), at most 4x the shield's width a line and 2 lines, gap 0.25x
     *     the shield's width, the text centred on the shield's top 55%. null
     *     when it can't hold the name: the caller switches to B.
     *   B stacked: the shield centred over the rank and name lines; the name
     *     about 2.2x the shield's width; gap 0.2x the shield's height.
     * wm null = the shield alone. No badge: the text alone (B, no gap).
     * ink: what the text sits on. Returns {arr, w, h, shield|null, texts[]}.
     */
    function lockup(ms, badge, artH, wm, arr, maxW, backing, s, ink) {
        var g = shieldGeom(badge, artH, artH * 1.6, backing);
        if (!wm) {
            if (!g) return null;
            return { arr: arr, w: g.w, h: g.h, shield: placeShield(g, 0, 0), texts: [] };
        }
        var ghost = !g;
        var sw = ghost ? artH * 0.85 : g.w, ah = ghost ? artH : g.art.h;
        var nameMin = Math.max(1, Math.round(0.22 * ah / CAP));
        var nameMax = Math.max(nameMin, Math.round(0.32 * ah / CAP));
        var rk, nf, rankH, between, nameH, top, texts;
        if (arr === 'A' && !ghost) {
            var gap = 0.25 * sw;
            var tw = Math.min(4 * sw, maxW - sw - gap);
            if (tw < sw * 0.8) return null;
            nf = fitText(ms.name, wm.name, tw, 2, Math.round(0.30 * ah / CAP), nameMin);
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
                shield: placeShield(g, 0, dy), texts: texts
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
        var cx = w / 2;
        top = ghost ? 0 : g.h + 0.2 * ah;
        texts = [];
        if (rk) texts.push(textBlock(ms.rank, rk, rk.px * 1.2, 'center', cx, top, 'rank', ink));
        texts.push(textBlock(ms.name, nf, nf.px * 1.08, 'center', cx, top + rankH + between, 'name', ink));
        return {
            arr: 'B', w: w, h: top + rankH + between + nameH,
            shield: ghost ? null : placeShield(g, cx - sw / 2, 0), texts: texts
        };
    }
    // A preferred, B when A can't hold the name; B stays B.
    function bestLockup(ms, badge, artH, wm, prefer, maxW, backing, s, ink) {
        var lk = prefer === 'A' ? lockup(ms, badge, artH, wm, 'A', maxW, backing, s, ink) : null;
        if (!lk) lk = lockup(ms, badge, artH, wm, 'B', maxW, backing, s, ink);
        // Too wide even stacked (a long one-word name): shrink until it fits.
        for (var k = 0.85; lk && lk.w > maxW + 0.01 && k > 0.3; k -= 0.15) lk = lockup(ms, badge, artH * k, wm, 'B', maxW, backing, s, ink);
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

    // C: the rank and name as one line of the band's grid (two faces on one
    // baseline), or two lines when one won't fit. place(top) returns blocks.
    function kicker(ms, wm, maxW, s, align, anchorX) {
        var rankT = String(wm.rank || '').trim().toUpperCase();
        var nmin = Math.round(18 * s);
        for (var px = Math.round(30 * s); px >= nmin; px = px - 2 < nmin && px > nmin ? nmin : px - 2) {
            var rp = Math.max(Math.round(px * 0.55), Math.round(15 * s), 11);
            var sp = rankT ? px * 0.45 : 0;
            var rw = rankT ? ms.rank(rankT, rp) : 0;
            var nw = ms.name(wm.name, px);
            if (rw + sp + nw <= maxW) {
                return {
                    h: px * 1.2,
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
        var rk = rankT ? fitCredit(ms.rank, rankT, maxW, Math.max(11, Math.round(15 * s)), Math.max(11, Math.round(12 * s))) : null;
        var nf = fitCredit(ms.name, wm.name, maxW, nmin, Math.round(14 * s));
        var rH = rk ? blockH(rk.lines.length, rk.px, 1.2) + 4 * s : 0;
        return {
            h: rH + blockH(nf.lines.length, nf.px, 1.1),
            place: function (top) {
                var out = [];
                if (rk) out.push(textBlock(ms.rank, rk, rk.px * 1.2, align, anchorX, top, 'rank'));
                out.push(textBlock(ms.name, nf, nf.px * 1.1, align, anchorX, top + rH, 'name'));
                return out;
            }
        };
    }

    // Where a photo region (beside a panel) shows the size's crop: at the
    // crop's scale, and at the focal point's relative place in the crop (the
    // crop's centre without one), so the subject stays in view and panning
    // still moves it. Always inside the crop. focus: {x, y} source pixels.
    function regionCrop(crop, outW, outH, region, focus) {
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
     *          credit ('' = none; the full "Photo: …" line),
     *          side ('left'|'right': the badge's / panel's side),
     *          badge ({w,h} natural size, or null),
     *          shield {size S|M|L, placement band|break|corner, backing none|ring|disc|plate},
     *          wordmark ({rank, name} or null = hidden), band (S|M|L),
     *          border (none|keyline|mat|double), titleScale, creditScale}
     *   measure(text, px, role) -> width in output pixels; role is 'title',
     *     'credit', 'name' (the display face), 'rank' (untracked caps: the
     *     tracking is added here), or 'sub' (subtitle, place, award).
     * L: {W, H, s, m, layout, frame, side, box, photo {x,y,w,h}, blur, fills[],
     *     border, badge {x,y,w,h,art,backing,alpha}|null, texts[], title, credit,
     *     banner {y0,y1,h}|null, tile, rules[], wordmark, creditMinPx, cut}
     * The credit is never dropped or cut; every text box stays inside the
     * content box and clear of the badge and of every other text.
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
        var side = opts.side === 'left' ? 'left' : 'right';
        var tScale = opts.titleScale > 0 ? opts.titleScale : 1;
        var cScale = opts.creditScale > 0 ? opts.creditScale : 1;
        var wide = box.w / box.h >= 2.4;
        var s = Math.min(box.w, box.h * (wide ? 2.1 : 1.25)) / 1080;
        var short = Math.min(box.w, box.h);
        var story = sizeKey === 'story';
        var mTitle = function (t, px) { return measure(t, px, 'title'); };
        var mCredit = function (t, px) { return measure(t, px, 'credit'); };
        var ms = {
            title: mTitle,
            credit: mCredit,
            name: function (t, px) { return measure(t, px, 'name'); },
            sub: function (t, px) { return measure(t, px, 'sub'); },
            rank: function (t, px) { return measure(t, px, 'rank') + (t.length > 1 ? RANK_TRACK * px * (t.length - 1) : 0); }
        };
        var wmRaw = opts.wordmark;
        var o = {
            sizeKey: sizeKey, layout: layout, side: side, shield: shield,
            title: String(opts.title || ''),
            subtitle: String(opts.subtitle || '').trim(),
            place: String(opts.place || '').trim(),
            date: opts.date && (String(opts.date.day || '').trim() || String(opts.date.mon || '').trim())
                ? { day: String(opts.date.day || '').trim(), mon: String(opts.date.mon || '').trim().toUpperCase() } : null,
            rank: String(opts.rank || '').trim(),
            award: String(opts.award || '').trim(),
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
        var L = {
            W: W, H: H, s: s, m: 0.05 * short, layout: layout, frame: layout, side: side, box: box,
            photo: { x: 0, y: 0, w: W, h: H }, blur: false, fills: [], border: null,
            banner: null, title: null, credit: null, badge: null, tile: null,
            texts: [], rules: [], wordmark: null,
            creditMinPx: Math.round(16 * s * cScale), cut: false
        };
        o.creditFit = function (maxW, start) {
            if (!o.credit) return null;
            var st = Math.max(L.creditMinPx, Math.round((start || 22) * s * cScale));
            return fitCredit(mCredit, o.credit, maxW, st, L.creditMinPx);
        };

        if (LAYOUT_BY_KEY[layout].band) bandLayout(L, o);
        else if (layout === 'side_panel') panelLayout(L, o, false);
        else if (layout === 'split') panelLayout(L, o, true);
        else if (layout === 'crest_card') crestLayout(L, o);
        else if (layout === 'award_card') awardLayout(L, o);
        else if (layout === 'corner_tag') cornerLayout(L, o);
        else markLayout(L, o);

        var bs = opts.border;
        if (bs === 'keyline' || bs === 'mat' || bs === 'double') {
            var inset = L.m * 0.5;
            L.border = {
                style: bs, circle: !!size.circle,
                inset: inset,
                lw: bs === 'mat' ? inset : Math.max(2, (bs === 'double' ? 2 : 3) * s),
                gap: Math.max(3, 5 * s)
            };
        }
        L.texts.forEach(function (t) { if (t.cut) L.cut = true; });
        return L;
    }

    function addText(L, b) { if (b && b.lines.length) L.texts.push(b); return b; }

    // ---- band layouts: lower third, top banner, event card ----
    function bandLayout(L, o) {
        var box = L.box, s = L.s, m = L.m, ms = o.ms;
        var top = o.layout === 'top_banner';
        var event = o.layout === 'event_card';
        var place = o.shield.placement;
        var sideL = o.side === 'left';
        var bandH = Math.min(BAND_H[o.band] * s, box.h * 0.6);
        var short = Math.min(box.w, box.h);
        var artH = place === 'corner' ? short * 0.15 * o.k
            : (place === 'break' ? bandH * BREAK_K[o.shield.size] : bandH * 1.3 * o.k);
        var g = shieldGeom(o.badge, Math.min(artH, box.h - 16 * s), Math.min(artH * 1.5, box.w * 0.4), o.shield.backing);
        if (g && g.h > box.h - 16 * s) g = scaleGeom(o.badge, g, (box.h - 16 * s) / g.h, o.shield.backing);
        var inBand = !!g && place !== 'corner';
        var gap = inBand ? Math.max(24 * s, 0.12 * g.w) : 0;
        var x0 = box.x + m + (inBand && sideL ? g.w + gap : 0);
        var x1 = box.x + box.w - m - (inBand && !sideL ? g.w + gap : 0);
        var align = sideL ? 'right' : 'left';
        var padV = Math.max(14 * s, bandH * 0.1);
        var tileW = 0;
        if (event && o.date) {
            tileW = Math.min(bandH - 2 * padV, 170 * s, (x1 - x0) * 0.3);
            if (align === 'left') x0 += tileW + 20 * s; else x1 -= tileW + 20 * s;
        }
        var maxW = Math.max(80 * s, x1 - x0);
        var anchorX = align === 'right' ? x1 : x0;
        var between = 6 * s;

        var cfit = o.creditFit(maxW);
        var kick = o.wordmark && place !== 'corner' ? kicker(ms, o.wordmark, maxW, s, align, anchorX) : null;
        var pfit = event && o.place ? fitText(ms.sub, o.place, maxW, 1, Math.round(26 * s), Math.round(18 * s)) : null;
        var parts = [];
        if (kick) parts.push(kick.h);
        if (pfit) parts.push(blockH(1, pfit.px, 1.2));
        if (cfit) parts.push(blockH(cfit.lines.length, cfit.px, 1.2));
        var fixedH = parts.reduce(function (a, b) { return a + b; }, 0) + parts.length * between;
        var tStart = Math.round(50 * s * o.tScale), tMin = Math.round(30 * s * o.tScale);
        var room = bandH - 2 * padV - fixedH;
        var tfit = fitBox(ms.title, o.title, maxW, Math.max(0, room), 2, tStart, tMin);
        // Fixed bands; one grows only when the title (or the credit) would
        // otherwise be cut. A credit is never shrunk below its floor or dropped.
        var need = Math.max(tfit.lines.length ? blockH(tfit.lines.length, tfit.px, 1.14) : blockH(1, tMin, 1.14), 0);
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
            y0 = box.y + box.h * (o.sizeKey === 'story' ? 0.12 : 0.085);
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
        if (cfit) L.credit = addText(L, textBlock(mCreditOf(o), cfit, cfit.px * 1.2, align, anchorX, y, 'credit'));

        if (tileW > 0) {
            var tx = align === 'left' ? x0 - tileW - 20 * s : x1 + 20 * s;
            var ty = y0 + (bandH - tileW) / 2;
            L.tile = { x: tx, y: ty, w: tileW, h: tileW };
            var dfit = o.date.day ? fitText(ms.title, o.date.day, tileW * 0.8, 1, Math.round(tileW * 0.5), Math.round(tileW * 0.2)) : null;
            var mfit = o.date.mon ? fitText(ms.rank, o.date.mon, tileW * 0.8, 1, Math.round(tileW * 0.19), Math.round(tileW * 0.1)) : null;
            var dh = dfit ? dfit.px * 1.05 : 0, mh = mfit ? mfit.px * 1.2 : 0;
            var ty0 = ty + (tileW - dh - mh) / 2;
            if (dfit) addText(L, textBlock(ms.title, dfit, dfit.px, 'center', tx + tileW / 2, ty0 - dfit.px * 0.08, 'day', 'tile'));
            if (mfit) addText(L, textBlock(ms.rank, mfit, mfit.px * 1.2, 'center', tx + tileW / 2, ty0 + dh, 'mon', 'tile'));
        }

        if (!g) return;
        var bx = sideL ? box.x + m : box.x + box.w - m - g.w;
        if (place === 'corner') {
            // The corner lockup sits in the photo, clear of the band (it shrinks to fit).
            var avail = top ? box.y + box.h - m - o.reserveBottom - (y1 + m * 0.5) : y0 - m * 0.5 - (box.y + m + o.reserveTop);
            var lk = bestLockup(ms, o.badge, g.art.h, o.wordmark, 'A', box.w - 2 * m, o.shield.backing, s, 'photo');
            for (var kk = 0.85; lk && lk.h > avail && kk > 0.25; kk -= 0.15) lk = bestLockup(ms, o.badge, g.art.h * kk, o.wordmark, 'A', box.w - 2 * m, o.shield.backing, s, 'photo');
            if (lk && lk.h > avail) lk = bestLockup(ms, o.badge, Math.max(1, avail) / 1.2, null, 'A', box.w - 2 * m, o.shield.backing, s, 'photo');
            if (!lk) return;
            var cy = top ? box.y + box.h - m - o.reserveBottom - lk.h : box.y + m + o.reserveTop;
            // The corner lockup stays clear of the band.
            if (top) cy = Math.max(cy, y1 + m * 0.5); else cy = Math.min(cy, y0 - m * 0.5 - lk.h);
            cy = clamp(cy, box.y, box.y + box.h - lk.h);
            moveLockup(lk, sideL ? box.x + m : box.x + box.w - m - lk.w, cy);
            L.badge = lk.shield;
            L.wordmark = lk;
            lk.texts.forEach(function (b) { addText(L, b); });
            return;
        }
        var by;
        if (place === 'break') by = top ? y0 - bandH * 0.18 : y1 + bandH * 0.18 - g.h;
        else by = y0 + (bandH - g.h) / 2;
        by = clamp(by, box.y + Math.min(8 * s, box.h - g.h), box.y + Math.max(0, box.h - g.h - 8 * s));
        L.badge = placeShield(g, bx, by);
    }
    function mCreditOf(o) { return o.ms.credit; }

    // ---- side panel (38% colour column / bottom block) and split (half) ----
    function panelLayout(L, o, split) {
        var box = L.box, s = L.s, m = L.m, W = L.W, H = L.H;
        var ratio = box.w / box.h;
        var sideL = o.side === 'left';
        var across = split ? ratio >= 1.0 : ratio >= 0.95;
        var panel, fill;
        if (across) {
            var pw = Math.round(box.w * (split ? 0.5 : 0.38));
            var px0 = sideL ? box.x : box.x + box.w - pw;
            panel = { x: px0, y: box.y, w: pw, h: box.h };
            fill = sideL ? { x: 0, y: 0, w: px0 + pw, h: H } : { x: px0, y: 0, w: W - px0, h: H };
            L.photo = sideL ? { x: fill.w, y: 0, w: W - fill.w, h: H } : { x: 0, y: 0, w: px0, h: H };
        } else {
            var ph = Math.round(box.h * (o.sizeKey === 'story' ? (split ? 0.52 : 0.46) : (split ? 0.45 : 0.38)));
            panel = { x: box.x, y: box.y + box.h - ph, w: box.w, h: ph };
            fill = { x: 0, y: panel.y, w: W, h: H - panel.y };
            L.photo = { x: 0, y: 0, w: W, h: panel.y };
        }
        L.fills.push({ kind: 'panel', x: fill.x, y: fill.y, w: fill.w, h: fill.h });
        var R = {
            x: panel.x + m, y: panel.y + m + (across ? o.reserveTop : 0),
            w: panel.w - 2 * m, h: panel.h - 2 * m - o.reserveBottom - (across ? o.reserveTop : 0)
        };
        var short = Math.min(box.w, box.h);
        stack(L, o, R, {
            align: split ? 'center' : 'left',
            prefer: split ? 'B' : 'A',
            artH: (split ? Math.min(R.w, R.h) * 0.3 : short * 0.13) * o.k,
            centerV: split,
            tStart: split ? 60 : 56, tMin: 28, lines: split ? 3 : 4,
            ink: 'fill'
        });
    }

    // Top-down in R: lockup, title, subtitle; the credit pinned to R's foot.
    // The credit is fitted first and always kept; the lockup shrinks (to 45%),
    // then loses its name, before the title gives up its last line.
    function stack(L, o, R, cfg) {
        var s = L.s, ms = o.ms;
        var align = cfg.align;
        var ax = align === 'center' ? R.x + R.w / 2 : R.x;
        var gapC = 14 * s, gapT = 10 * s;
        var cfit = o.creditFit(R.w);
        var cH = cfit ? blockH(cfit.lines.length, cfit.px, 1.2) : 0;
        var sfit = o.subtitle ? fitText(ms.sub, o.subtitle, R.w, 2, Math.round(30 * s), Math.round(18 * s)) : null;
        var sH = sfit ? blockH(sfit.lines.length, sfit.px, 1.2) : 0;
        var tStart = Math.round(cfg.tStart * s * o.tScale), tMin = Math.round(cfg.tMin * s * o.tScale);
        var hasTitle = cfg.title !== false;
        var need = hasTitle ? blockH(1, tMin, 1.14) : 0;
        var lk = null, lkGap = 0, room = 0;
        var tries = [[1, o.wordmark], [0.85, o.wordmark], [0.7, o.wordmark], [0.55, o.wordmark], [0.45, o.wordmark], [0.45, null], [0.3, null], [0, null]];
        for (var i = 0; i < tries.length; i++) {
            lk = tries[i][0] > 0 ? bestLockup(ms, o.badge, cfg.artH * tries[i][0], tries[i][1], cfg.prefer, R.w, o.shield.backing, s, cfg.ink) : null;
            // Clear space under the lockup: half the shield's width (capped).
            lkGap = lk ? Math.min(lk.shield ? lk.shield.w * 0.5 : 20 * s, 48 * s) : 0;
            room = R.h - (lk ? lk.h + lkGap : 0) - (cH ? cH + gapC : 0) - (sH ? sH + gapT : 0);
            if (room >= need) break;
        }
        var tfit = hasTitle ? fitBox(ms.title, o.title, R.w, Math.max(0, room), cfg.lines, tStart, tMin) : null;
        var tH = tfit ? (tfit.lines.length ? blockH(tfit.lines.length, tfit.px, 1.14) : Math.min(need, Math.max(0, room))) : 0;
        var total = (lk ? lk.h + lkGap : 0) + tH + (sH ? sH + gapT : 0);
        var y = R.y;
        if (cfg.centerV) y = R.y + Math.max(0, (R.h - (cH ? cH + gapC : 0) - total) / 2);
        if (lk) {
            moveLockup(lk, align === 'center' ? R.x + (R.w - lk.w) / 2 : R.x, y);
            L.badge = lk.shield;
            L.wordmark = lk;
            lk.texts.forEach(function (b) { addText(L, b); });
            y += lk.h + lkGap;
        }
        if (tfit) {
            L.title = textBlock(ms.title, tfit, tfit.px * 1.14, align, ax, y, 'title', cfg.ink);
            L.title.hit = { x: R.x, y: y, w: R.w, h: Math.max(tH, 1) };
            L.title.edit = { x: R.x, y: y, w: R.w, h: tH };
            addText(L, L.title);
            y += tH;
        }
        if (sfit) { y += gapT; addText(L, textBlock(ms.sub, sfit, sfit.px * 1.2, align, ax, y, 'subtitle', cfg.ink)); }
        if (cfit) L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, align, ax, R.y + R.h - cH, 'credit', cfg.ink));
    }

    // ---- crest title card: big shield over a tinted, blurred photo ----
    function crestLayout(L, o) {
        var box = L.box, s = L.s, m = L.m, ms = o.ms;
        L.blur = true;
        L.fills.push({ kind: 'tint', x: 0, y: 0, w: L.W, h: L.H, alpha: 0.58 });
        var R = { x: box.x + m, y: box.y + m + o.reserveTop, w: box.w - 2 * m, h: box.h - 2 * m - o.reserveTop - o.reserveBottom };
        if (box.w / box.h < 1.5) {
            stack(L, o, R, {
                align: 'center', prefer: 'B', artH: Math.min(box.w, box.h) * 0.26 * o.k,
                centerV: true, tStart: 76, tMin: 30, lines: 3, ink: 'tint'
            });
            return;
        }
        // Wide: the shield beside a text column (rank, name, title, subtitle),
        // the pair centred; the credit at the foot, right-aligned. When the
        // group won't fit, the shield shrinks, then the subtitle and the group
        // name go, before the title gives up lines.
        var cfit = o.creditFit(R.w);
        var cH = cfit ? blockH(cfit.lines.length, cfit.px, 1.2) : 0;
        var availH = R.h - (cH ? cH + 14 * s : 0);
        var tStart = Math.round(72 * s * o.tScale), tMin = Math.round(28 * s * o.tScale);
        var minT = blockH(1, tMin, 1.14);
        var tries = [];
        [1, 0.8, 0.6, 0.45].forEach(function (k) { tries.push([k, true, true]); });
        tries.push([0.45, true, false], [0.45, false, false], [0.3, false, false], [0, false, false]);
        var best = null;
        for (var i = 0; i < tries.length && !best; i++) {
            var k = tries[i][0], withName = tries[i][1] && o.wordmark, withSub = tries[i][2] && o.subtitle;
            // The name scales with the shield (0.22x its height at least), so a
            // modest shield keeps the title the headline.
            var artH = Math.min(availH * 0.62, box.h * 0.34) * o.k * k;
            var g = k > 0 ? shieldGeom(o.badge, artH, artH * 1.5, o.shield.backing) : null;
            if (g && g.h > availH) g = scaleGeom(o.badge, g, availH / g.h, o.shield.backing);
            var gap = g ? 0.25 * g.w : 0;
            var tw = Math.min(R.w - (g ? g.w + gap : 0), R.w * 0.62);
            var col = [];
            var colH = 0;
            if (withName) {
                var ah = g ? g.art.h : Math.max(artH, 60 * s);
                var nmin = Math.round(0.22 * ah / CAP);
                var nf = fitText(ms.name, o.wordmark.name, tw, 1, Math.max(nmin, Math.round(0.26 * ah / CAP)), nmin);
                if (!fitsWhole(nf, o.wordmark.name)) nf = fitText(ms.name, o.wordmark.name, tw, 2, nmin, nmin);
                if (!fitsWhole(nf, o.wordmark.name)) nf = fitCredit(ms.name, o.wordmark.name, tw, nmin, nmin);
                var rk = rankFit(ms, o.wordmark.rank, tw, nf.px, s);
                if (rk) col.push(['rank', ms.rank, rk, rk.px * 1.2, rk.px * 0.35]);
                col.push(['name', ms.name, nf, nf.px * 1.08, 14 * s]);
                col.forEach(function (c) { colH += blockH(c[2].lines.length, c[2].px, c[3] / c[2].px) + c[4]; });
            }
            var sf = withSub ? fitText(ms.sub, o.subtitle, tw, 2, Math.round(28 * s), Math.round(18 * s)) : null;
            var sH = sf ? blockH(sf.lines.length, sf.px, 1.2) + 10 * s : 0;
            var room = availH - colH - sH;
            if (room < minT && i < tries.length - 1) continue;
            var tf = fitBox(ms.title, o.title, tw, Math.max(0, room), 3, tStart, tMin);
            var tH = tf.lines.length ? blockH(tf.lines.length, tf.px, 1.14) : Math.min(minT, Math.max(0, room));
            best = { g: g, gap: gap, tw: tw, col: col, colH: colH, tf: tf, tH: tH, sf: sf, sH: sH };
        }
        var b = best;
        var textH = b.colH + b.tH + b.sH;
        var colW = 0;
        b.col.forEach(function (c) { colW = Math.max(colW, widest(c[1], c[2].lines, c[2].px)); });
        colW = Math.min(b.tw, Math.max(colW, widest(ms.title, b.tf.lines, b.tf.px), b.sf ? widest(ms.sub, b.sf.lines, b.sf.px) : 0, Math.min(b.tw, 200 * s)));
        var groupW = (b.g ? b.g.w + b.gap : 0) + colW;
        var gx = R.x + (R.w - groupW) / 2;
        var gh = Math.max(b.g ? b.g.h : 0, textH);
        var gy = R.y + Math.max(0, (availH - gh) / 2);
        if (b.g) L.badge = placeShield(b.g, gx, gy + (gh - b.g.h) / 2);
        var tx = gx + (b.g ? b.g.w + b.gap : 0);
        var y = gy + (gh - textH) / 2;
        var wmTexts = [];
        b.col.forEach(function (c) {
            var blk = addText(L, textBlock(c[1], c[2], c[3], 'left', tx, y, c[0], 'tint'));
            wmTexts.push(blk);
            y += blockH(c[2].lines.length, c[2].px, c[3] / c[2].px) + c[4];
        });
        if (b.col.length) L.wordmark = { arr: 'A', shield: L.badge, texts: wmTexts };
        L.title = textBlock(ms.title, b.tf, b.tf.px * 1.14, 'left', tx, y, 'title', 'tint');
        L.title.hit = { x: tx, y: y, w: b.tw, h: Math.max(b.tH, 1) };
        L.title.edit = L.title.hit;
        addText(L, L.title);
        y += b.tH;
        if (b.sf) addText(L, textBlock(ms.sub, b.sf, b.sf.px * 1.2, 'left', tx, y + 10 * s, 'subtitle', 'tint'));
        if (cfit) L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, 'right', R.x + R.w, R.y + R.h - cH, 'credit', 'tint'));
    }

    // ---- award card: rank line, name, award inside a thin rule, on a plate ----
    // Portrait sizes: a centred plate at the foot with the shield breaking over
    // its top edge. Wide sizes: a full-height plate on one side, shield inside.
    // When the contents won't fit, the shield shrinks, then the group line,
    // the award's second line, the shield and the rank line go, in that order.
    function awardLayout(L, o) {
        var box = L.box, s = L.s, m = L.m, ms = o.ms;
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
        var cfit = o.creditFit(tw, 20);
        var cH = cfit ? blockH(cfit.lines.length, cfit.px, 1.2) : 0;
        var tries = [
            { k: 1, kick: true, aw: 2, rank: true }, { k: 0.75, kick: true, aw: 2, rank: true },
            { k: 0.75, kick: false, aw: 2, rank: true }, { k: 0.5, kick: false, aw: 1, rank: true },
            { k: 0, kick: false, aw: 1, rank: true }, { k: 0, kick: false, aw: 1, rank: false },
            { k: 0, kick: false, aw: 0, rank: false }
        ];
        var c;
        for (var i = 0; i < tries.length; i++) {
            var t = tries[i];
            c = { t: t };
            var artH = short * (wide ? 0.2 : 0.17) * o.k * t.k;
            c.g = t.k > 0 ? shieldGeom(o.badge, artH, artH * 1.5, o.shield.backing) : null;
            c.rf = t.rank && o.rank ? fitText(ms.rank, o.rank.toUpperCase(), tw, 1, Math.round(24 * s), Math.round(14 * s)) : null;
            c.af = t.aw && o.award ? fitText(ms.sub, o.award, tw, t.aw, Math.round(32 * s), Math.round(18 * s)) : null;
            c.kick = t.kick && o.wordmark ? kicker(ms, o.wordmark, tw, s * 0.8, 'center', 0) : null;
            var parts = [];
            if (c.rf) parts.push(blockH(1, c.rf.px, 1.2));
            if (c.af) parts.push(blockH(c.af.lines.length, c.af.px, 1.2));
            if (c.kick) parts.push(c.kick.h);
            if (cfit) parts.push(cH);
            c.fixedH = parts.reduce(function (a, b) { return a + b; }, 0) + parts.length * gap;
            c.shieldIn = c.g ? (wide ? c.g.h + gap : c.g.h * 0.55 + gap) : 0;
            c.maxPlateH = wide ? R.h : R.h - (c.g ? c.g.h * 0.45 : 0);
            c.room = c.maxPlateH - 2 * pad - c.shieldIn - c.fixedH;
            if (c.room >= minT) break;
        }
        var tf = fitBox(ms.title, o.title, tw, Math.max(0, c.room), 2, tStart, tMin);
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
        var box = L.box, s = L.s, m = L.m, ms = o.ms;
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
            L.wordmark = lk;
            lk.texts.forEach(function (b) { addText(L, b); });
        }
        if (cfit) {
            var corner = sideL ? 'right' : 'left';
            var ax = corner === 'right' ? box.x + box.w - m : box.x + m;
            L.credit = addText(L, textBlock(ms.credit, cfit, cfit.px * 1.2, corner, ax, box.y + box.h - m - o.reserveBottom + cfit.px * 0.28 - cH, 'credit', 'photo'));
        }
    }

    // ---- badge watermark and no frame ----
    function markLayout(L, o) {
        var box = L.box, s = L.s, m = L.m, ms = o.ms;
        var wm = o.layout === 'watermark';
        var g = wm ? shieldGeom(o.badge, Math.min(150 * s * o.k, box.h - 2 * m), 200 * s * o.k, o.shield.backing) : null;
        if (g && g.h > box.h - 2 * m) g = scaleGeom(o.badge, g, (box.h - 2 * m) / g.h, o.shield.backing);
        var bottom = box.y + box.h - m - o.reserveBottom;
        if (g) L.badge = placeShield(g, o.side === 'left' ? box.x + m : box.x + box.w - m - g.w, Math.max(box.y, bottom - g.h), 0.9);
        if (o.credit) {
            // The credit takes the corner away from the badge and only the width beside it.
            var corner = wm ? (o.side === 'left' ? 'right' : 'left') : 'right';
            var room = box.w - 2 * m - (g ? g.w + 24 * s : 0);
            var start = Math.round((wm ? 26 : 22) * s * o.cScale);
            var f = fitCredit(ms.credit, o.credit, room, start, Math.min(start, L.creditMinPx));
            var h = blockH(f.lines.length, f.px, 1.2);
            var ax = corner === 'right' ? box.x + box.w - m : box.x + m;
            L.credit = addText(L, textBlock(ms.credit, f, f.px * 1.2, corner, ax, Math.max(box.y, bottom + f.px * 0.28 - h), 'credit', 'photo'));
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
        initialCrop: initialCrop,
        panCrop: panCrop,
        zoomCrop: zoomCrop,
        applyLook: applyLook,
        fitText: fitText,
        fitBox: fitBox,
        LAYOUTS: LAYOUTS,
        frameLayout: frameLayout,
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
