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

    // ---- frame layout (output pixels; pure, shared by preview and export) ----

    // Does a fitText result hold every non-space character of the text?
    function fitsWhole(fit, text) {
        return fit.lines.join('').replace(/\s/g, '') === String(text).replace(/\s/g, '');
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
    // box covers ascenders to descenders. anchorX is the aligned edge.
    function textBlock(measure, fit, lineH, align, anchorX, top) {
        var w = widest(measure, fit.lines, fit.px);
        var h = fit.lines.length ? (fit.lines.length - 1) * lineH + fit.px * 1.2 : 0;
        return {
            px: fit.px, lineH: lineH, lines: fit.lines, align: align, x: anchorX, top: top,
            box: { x: align === 'right' ? anchorX - w : anchorX, y: top, w: w, h: h }
        };
    }

    /*
     * frameLayout(sizeKey, frame, opts, measure) -> L
     *   opts: {title, credit ('' = none; the full "Photo: …" line), side
     *          ('left'|'right' = the badge's side), badge ({w,h} natural size
     *          of the badge image, or null)}
     *   measure(text, px) -> width in output pixels.
     * L: {W, H, s, frame, side, banner {y0,y1,h}|null, title {...}|null,
     *     credit {px, lineH, lines, align, x, top, box, shadow}|null,
     *     badge {x,y,w,h,alpha}|null, creditMinPx}
     * The credit is fitted like the title (shrink to a floor, then wrap) and
     * its box always lies inside the canvas and clear of the badge rect.
     */
    function frameLayout(sizeKey, frame, opts, measure) {
        var size = SIZES[sizeKey] || SIZES.ig_square;
        var W = size.w, H = size.h;
        var box = contentBox(sizeKey);
        opts = opts || {};
        var side = opts.side === 'left' ? 'left' : 'right';
        var credit = String(opts.credit || '').trim();
        var title = String(opts.title || '');
        var tScale = opts.titleScale > 0 ? opts.titleScale : 1;
        // A face with a small x-height (scripts) sets its credit larger, floor included.
        var cScale = opts.creditScale > 0 ? opts.creditScale : 1;
        // Titles and credits can be set in different faces: measure says which.
        var mTitle = function (t, px) { return measure(t, px, 'title'); };
        var mCredit = function (t, px) { return measure(t, px, 'credit'); };
        // Wide banners (2.4:1 and wider) scale from their height, so the band
        // stays a quarter of it instead of a sliver.
        var wide = box.w / box.h >= 2.4;
        var s = Math.min(box.w, box.h * (wide ? 2.1 : 1.25)) / 1080;
        var pad = 40 * s;
        var L = {
            W: W, H: H, s: s, frame: frame, side: side, box: box,
            banner: null, title: null, credit: null, badge: null,
            creditMinPx: Math.round(16 * s * cScale)
        };

        if (frame === 'banner_left' || frame === 'banner_crest_right') {
            var crest = frame === 'banner_crest_right';
            var b = badgeBox(opts.badge, Math.min((crest ? 270 : 260) * s, box.h - 16 * s), 320 * s);
            var edge = 26 * s;
            var gap = b ? 26 * s : 0;
            var bw = b ? b.w : 0;
            var textX0 = box.x + (side === 'left' ? edge + bw + gap : pad);
            var textX1 = box.x + box.w - (side === 'left' ? pad : edge + bw + gap);
            var maxW = Math.max(80 * s, textX1 - textX0);
            var align = side === 'left' ? 'right' : 'left';
            var anchorX = align === 'right' ? textX1 : textX0;

            var tfit = fitText(mTitle, title, maxW, 2, Math.round(50 * s * tScale), Math.round(30 * s * tScale));
            var tLineH = tfit.px * 1.14;
            var cfit = credit ? fitCredit(mCredit, credit, maxW, Math.round(22 * s * cScale), L.creditMinPx) : null;
            var cLineH = cfit ? cfit.px * 1.2 : 0;
            var padV = 20 * s;
            var titleH = tfit.lines.length ? (tfit.lines.length - 1) * tLineH + tfit.px * 1.2 : 0;
            var creditH = cfit ? (cfit.lines.length - 1) * cLineH + cfit.px * 1.2 : 0;
            var between = titleH && creditH ? 6 * s : 0;
            var contentH = titleH + between + creditH;
            var bannerH = Math.min(box.h, Math.max(130 * s, padV * 2 + contentH));
            // A story keeps the banner clear of the app's own bottom controls.
            var gapFrac = sizeKey === 'story' ? 0.2 : (sizeKey === 'landscape' ? 0.07 : 0.085);
            var y1 = box.y + box.h - box.h * gapFrac;
            if (y1 - bannerH < box.y + 8 * s) y1 = Math.min(box.y + box.h, box.y + 8 * s + bannerH);
            var y0 = Math.max(box.y, y1 - bannerH);
            bannerH = y1 - y0;
            var top = y0 + (bannerH - contentH) / 2;
            L.banner = { y0: y0, y1: y1, h: bannerH };
            L.title = textBlock(mTitle, tfit, tLineH, align, anchorX, top);
            // The title's hit/edit box spans the whole text column.
            L.title.box = { x: textX0, y: top, w: maxW, h: Math.max(titleH, tfit.px * 1.2) };
            if (cfit) L.credit = textBlock(mCredit, cfit, cLineH, align, anchorX, top + titleH + between);
            if (b) {
                var by = crest ? y1 + bannerH * 0.18 - b.h : y0 + (bannerH - b.h) / 2;
                by = clamp(by, box.y + Math.min(8 * s, box.h - b.h), box.y + Math.max(0, box.h - b.h - 8 * s));
                L.badge = { x: side === 'left' ? box.x + edge : box.x + box.w - edge - b.w, y: by, w: b.w, h: b.h };
            }
        } else if (frame === 'watermark' || frame === 'none') {
            var m = 32 * s;
            var wm = frame === 'watermark';
            var wb = wm ? badgeBox(opts.badge, Math.min(150 * s, box.h - 2 * m), 200 * s) : null;
            if (wb) {
                L.badge = { x: side === 'left' ? box.x + m : box.x + box.w - m - wb.w, y: box.y + box.h - m - wb.h, w: wb.w, h: wb.h, alpha: 0.9 };
            }
            if (credit) {
                // The credit takes the corner away from the badge and only the width beside it.
                var corner = wm ? (side === 'left' ? 'right' : 'left') : 'right';
                var room = box.w - 2 * m - (wb ? wb.w + 24 * s : 0);
                var start = Math.round((wm ? 26 : 22) * s * cScale);
                var f = fitCredit(mCredit, credit, room, start, Math.min(start, L.creditMinPx));
                var lh = f.px * 1.2;
                var h = (f.lines.length - 1) * lh + f.px * 1.2;
                var ax = corner === 'right' ? box.x + box.w - m : box.x + m;
                L.credit = textBlock(mCredit, f, lh, corner, ax, box.y + box.h - m + f.px * 0.28 - h);
                L.credit.shadow = true;
            }
        }
        return L;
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
        frameLayout: frameLayout,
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
