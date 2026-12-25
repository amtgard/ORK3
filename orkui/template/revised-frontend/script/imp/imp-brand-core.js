/*
 * ImpBrandCore: the pure brand functions every IMP module uses to read the
 * resolved brand object (brand-design §5, `window.ImpBrand`). No DOM, no
 * dependency on ImpCore: the small colour math (luminance, contrast, metal,
 * delta-E) is a local copy, parity-tested against ImpCore and against
 * ImpBrand::colorFacts (tests/js/imp-brand-parity.test.js).
 *
 * Every brand* function accepts a null or partial brand and answers as the
 * floor (navy solid fill, Open Sans, no swatches, no mark) — Plan Ruling P5.
 *
 * FONTS, FONT_GROUPS and fontByKey are aliases that read ImpFonts (node:
 * require('./imp-fonts.js'); browser: root.ImpFonts, read at call time so the
 * load order of the two scripts does not matter).
 * UMD: module.exports in node, root.ImpBrandCore in the browser; loading the
 * script twice keeps the first instance.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(root, require('./imp-fonts.js'));
    else if (!root.ImpBrandCore) root.ImpBrandCore = factory(root, null);
})(this, function (root, nodeFonts) {
    'use strict';

    var FLOOR_HEX = '#14285a';
    var FLOOR_C2 = '#3a6db5';
    var NEAR = 24;   // the studio's RGB distance rule (ImpCore.heraldrySwatches)

    // ---- fonts (aliases reading ImpFonts) ----

    var OPEN_SANS = { key: 'open-sans', label: 'Open Sans', family: 'Open Sans', file: null, google: false, weight: '700', group: 'plain', scale: 1, brandable: true, source: 'google' };
    function fontsLib() {
        return nodeFonts || (root && root.ImpFonts) || (typeof window !== 'undefined' && window.ImpFonts) || null;
    }
    function fontByKey(key) {
        var F = fontsLib();
        return F ? F.byKey(key) : OPEN_SANS;
    }
    function hasFont(key) {
        var F = fontsLib();
        if (!F) return key === 'open-sans';
        for (var i = 0; i < F.FONTS.length; i++) if (F.FONTS[i].key === key) return true;
        return false;
    }

    var SETUP_FONTS = ['open-sans', 'cinzel', 'marcellus-sc', 'eb-garamond', 'im-fell', 'grenze-gotisch', 'uncial-antiqua', 'metamorphous'];

    // ImpBrand::PLATFORMS in the same order, plus the website row alsoTag uses.
    var PLATFORMS = [
        { key: 'facebook', label: 'Facebook', icon: 'fa-facebook' },
        { key: 'instagram', label: 'Instagram', icon: 'fa-instagram' },
        { key: 'tiktok', label: 'TikTok', icon: 'fa-tiktok' },
        { key: 'x', label: 'X', icon: 'fa-x-twitter' },
        { key: 'youtube', label: 'YouTube', icon: 'fa-youtube' },
        { key: 'discord', label: 'Discord', icon: 'fa-discord' },
        { key: 'bluesky', label: 'Bluesky', icon: 'fa-bluesky' },
        { key: 'threads', label: 'Threads', icon: 'fa-threads' },
        { key: 'website', label: 'Website', icon: 'fa-globe' }
    ];

    // ---- colour math (local copies of ImpCore's; parity-tested) ----

    function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }

    function parseHex(hex) {
        var m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
        var n = m ? parseInt(m[1], 16) : 0x14285a;
        return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
    }

    function lumRgb(rgb) {
        var c = rgb.map(function (v) {
            v /= 255;
            return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
        });
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    }
    function luminance(hex) { return lumRgb(parseHex(hex)); }

    function contrastRatio(a, b) {
        var la = luminance(a), lb = luminance(b);
        return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
    }

    function isMetal(hex) { return luminance(hex) >= 0.3; }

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

    /**
     * The JS twin of ImpBrand::colorFacts: text #ffffff or #111111 (whichever
     * contrasts more; ties go to white), contrast rounded to 1 decimal, metal
     * = luminance >= 0.3, hard = the unrounded contrast < 4.5. A malformed hex
     * (PHP's rule: '#' and six hex digits) reads as the floor navy.
     */
    function colorFacts(hex) {
        var h = String(hex == null ? '' : hex).trim().toLowerCase();
        var rgb = parseHex(/^#[0-9a-f]{6}$/.test(h) ? h : FLOOR_HEX);
        var l = lumRgb(rgb);
        var white = 1.05 / (l + 0.05);
        var ld = lumRgb([17, 17, 17]);
        var dark = (Math.max(l, ld) + 0.05) / (Math.min(l, ld) + 0.05);
        var useWhite = white >= dark;
        var c = useWhite ? white : dark;
        return { text: useWhite ? '#ffffff' : '#111111', contrast: Math.round(c * 10) / 10, metal: l >= 0.3, hard: c < 4.5, rgb: rgb };
    }

    function rgbDist(a, b) {
        var p = parseHex(a), q = parseHex(b);
        return Math.hypot(p[0] - q[0], p[1] - q[1], p[2] - q[2]);
    }

    // ---- identity ----

    function list(v) { return Array.isArray(v) ? v : []; }

    /** -> {mode, c1, c2, dir}: the studio's S.doc.fill shape. */
    function brandFill(brand) {
        var f = brand && brand.fill;
        if (!f || !f.c1) return { mode: 'solid', c1: FLOOR_HEX, c2: FLOOR_C2, dir: 'across' };
        return {
            mode: f.mode === 'tone' || f.mode === 'custom' ? f.mode : 'solid',
            c1: f.c1,
            c2: f.c2 || FLOOR_C2,
            dir: f.dir === 'diagonal' ? 'diagonal' : 'across'
        };
    }

    function brandIsFloor(brand) {
        var p = brand && list(brand.palette)[0];
        return !p || p.from === 'default';
    }

    /** -> [{hex, label, role}] in palette order, exact duplicates removed. */
    function brandSwatches(brand) {
        var out = [], seen = {};
        list(brand && brand.palette).forEach(function (c) {
            var hex = String(c && c.hex || '').toLowerCase();
            if (!/^#[0-9a-f]{6}$/.test(hex) || seen[hex]) return;
            seen[hex] = 1;
            out.push({ hex: hex, label: (c.name || '') + ' (' + hex.toUpperCase() + ')', role: c.role || 'accent' });
        });
        return out;
    }

    /** -> the hexes that are not within RGB distance 24 of any `against` hex. */
    function dropNear(hexes, against) {
        var a = list(against);
        return list(hexes).filter(function (h) {
            for (var i = 0; i < a.length; i++) if (rgbDist(h, a[i]) < NEAR) return false;
            return true;
        });
    }

    /** -> {title: FONT, body: FONT, missing, note}; a key not in FONTS reads as Open Sans with missing true. */
    function brandFonts(brand) {
        var f = brand && brand.fonts;
        var missing = false;
        function pick(slot) {
            var key = slot && slot.key;
            if (!key) return fontByKey('open-sans');
            if (!hasFont(key)) { missing = true; return fontByKey('open-sans'); }
            return fontByKey(key);
        }
        var title = pick(f && f.title), body = pick(f && f.body);
        return { title: title, body: body, missing: missing, note: (f && f.note) || '' };
    }

    // ---- marks ----

    function findMark(brand, markId) {
        var marks = list(brand && brand.marks);
        if (markId !== null && markId !== undefined && markId !== '') {
            for (var i = 0; i < marks.length; i++) if (marks[i] && String(marks[i].id) === String(markId)) return marks[i];
        }
        return marks[0] || null;
    }

    /**
     * opts {mono:false, print:false, markId:null}. mark = the one with id
     * markId, else marks[0]. mono -> mono; a colour ground -> dark; a metal
     * ground -> full; a missing version falls back to full. `print` is for
     * callers that then pick file.master; the choice of version is the same.
     */
    function brandMarkFor(brand, groundHex, opts) {
        var o = opts || {};
        var mark = findMark(brand, o.markId);
        if (!mark || !mark.versions) return { version: 'full', mark: null, file: null };
        var v = mark.versions;
        var version = 'full';
        if (o.mono) version = v.mono ? 'mono' : 'full';
        else if (!isMetal(groundHex)) version = v.dark ? 'dark' : 'full';
        return { version: version, mark: mark, file: v[version] || v.full || null };
    }

    /** The file a "Download PNG" gives: full if transparent, else dark if transparent, else full. */
    function downloadFile(mark) {
        var v = mark && mark.versions;
        if (!v) return null;
        if (v.full && v.full.transparent) return v.full;
        if (v.dark && v.dark.transparent) return v.dark;
        return v.full || null;
    }

    // ---- words ----

    function sourceChip(brand, from) {
        if (from === 'default') return 'ORK default';
        if (brand && brand.scope && from === brand.scope.token) return '';
        if (from === 'a') return 'From Amtgard';
        var name = brand && brand.sources && brand.sources[from];
        if (!name) return '';
        return /^the /i.test(name) ? 'From ' + name : 'From the ' + name;
    }

    var HASHTAG_ERROR = 'Hashtags use letters, numbers and underscores only, with no spaces.';

    /** The JS twin of ImpBrand::cleanHashtag. -> {ok, tag, error} */
    function hashtagClean(raw) {
        var t = String(raw == null ? '' : raw).trim();
        if (t.charAt(0) === '#') t = t.slice(1);
        return /^[A-Za-z0-9_]{1,60}$/.test(t) ? { ok: true, tag: t, error: '' } : { ok: false, tag: '', error: HASHTAG_ERROR };
    }

    function deaccent(s) {
        return String(s == null ? '' : s).normalize('NFD').replace(/[̀-ͯ]/g, '');
    }

    /** 'Ambient Forest' -> 'AmbientForest': words capitalized and joined, anything outside [A-Za-z0-9_] dropped, max 60. */
    function hashtagSuggest(name) {
        return deaccent(name).split(/[\s\-]+/).map(function (w) {
            w = w.replace(/[^A-Za-z0-9_]/g, '');
            return w.charAt(0).toUpperCase() + w.slice(1);
        }).join('').slice(0, 60);
    }

    function orderedTags(brand) {
        var tags = list(brand && brand.words && brand.words.hashtags).filter(function (t) { return t && t.tag; });
        return tags.filter(function (t) { return t.required; }).concat(tags.filter(function (t) { return !t.required; }));
    }

    /** -> '#Amtgard #CelestialKingdom #AmbientForest' (required first). opts {requiredOnly:false, limit:0} */
    function hashtagLine(brand, opts) {
        var o = opts || {};
        var tags = orderedTags(brand);
        if (o.requiredOnly) tags = tags.filter(function (t) { return t.required; });
        if (o.limit > 0) tags = tags.slice(0, o.limit);
        return tags.map(function (t) { return '#' + t.tag; }).join(' ');
    }

    /** -> the required tags (no '#') that `text` does not carry as #tag (case-insensitive). */
    function missingRequired(brand, text) {
        var s = String(text == null ? '' : text);
        return orderedTags(brand).filter(function (t) {
            return t.required && !new RegExp('#' + t.tag + '(?![A-Za-z0-9_])', 'i').test(s);
        }).map(function (t) { return t.tag; });
    }

    /** -> '@kingdomhandle @amtgard': ancestors' handles on that platform, nearest first (websites by URL). */
    function alsoTagLine(brand, platform) {
        var out = [], seen = {};
        list(brand && brand.words && brand.words.alsoTag).forEach(function (r) {
            if (!r || r.platform !== platform) return;
            var v = platform === 'website' ? (r.url || '') : (r.handle ? '@' + r.handle : '');
            if (!v || seen[v.toLowerCase()]) return;
            seen[v.toLowerCase()] = 1;
            out.push(v);
        });
        return out.join(' ');
    }

    /** -> [{title:'About {source name}', text, from}] per rung, own first; rungs with no text of that length skipped. */
    function aboutStack(brand, length) {
        var len = length === 'one' || length === 'long' ? length : 'short';
        var sources = (brand && brand.sources) || {};
        var out = [];
        list(brand && brand.words && brand.words.about).forEach(function (r) {
            var text = r && typeof r[len] === 'string' ? r[len].trim() : '';
            if (!text) return;
            out.push({ title: 'About ' + (sources[r.from] || ''), text: text, from: r.from });
        });
        return out;
    }

    // ---- print size and clear space ----

    function longEdge(file) { return file ? Math.max(+file.w || 0, +file.h || 0) : 0; }

    /** The largest print at 150 dpi, in inches, 1 decimal (M5 AC4). */
    function markPrintInches(file) { return Math.round(longEdge(file) / 150 * 10) / 10; }

    /** -> {dpi, level}: under 150 'warn', under 100 'strong', else 'ok' (S3). */
    function markDpi(file, placedLongEdgeInches) {
        var inches = +placedLongEdgeInches;
        if (!(inches > 0)) return { dpi: 0, level: 'ok' };
        var dpi = Math.round(longEdge(file) / inches);
        return { dpi: dpi, level: dpi < 100 ? 'strong' : (dpi < 150 ? 'warn' : 'ok') };
    }

    /** size {px} or {inches}; true when under the mark's minPx / minIn. */
    function markTooSmall(mark, size) {
        var s = size || {};
        if (!mark) return false;
        if (s.px !== undefined && s.px !== null) return +mark.minPx > 0 && +s.px < +mark.minPx;
        if (s.inches !== undefined && s.inches !== null) return +mark.minIn > 0 && +s.inches < +mark.minIn;
        return false;
    }

    function boxGap(a, b) {
        var dx = Math.max(b.x - (a.x + a.w), a.x - (b.x + b.w), 0);
        var dy = Math.max(b.y - (a.y + a.h), a.y - (b.y + b.h), 0);
        return Math.hypot(dx, dy);
    }

    /** true when any other box, or the canvas edge, is nearer than clearSpace x markBox.h. */
    function clearSpaceIssue(markBox, otherBoxes, canvasBox, clearSpace) {
        var m = markBox, need = (+clearSpace || 0) * (m ? m.h : 0);
        if (!m || !(need > 0)) return false;
        var others = list(otherBoxes);
        for (var i = 0; i < others.length; i++) {
            var b = others[i];
            if (b && b.w > 0 && b.h > 0 && boxGap(m, b) < need) return true;
        }
        var c = canvasBox;
        if (c) {
            if (m.x - c.x < need || m.y - c.y < need) return true;
            if (c.x + c.w - (m.x + m.w) < need || c.y + c.h - (m.y + m.h) < need) return true;
        }
        return false;
    }

    /** -> {x, y, w, h}: a w x h mark centred in a side x side square, scaled so its clear space (x its height) fits on every side. */
    function squareBox(w, h, clearSpace, side) {
        var pad = 2 * (+clearSpace || 0) * h;
        var s = Math.min(side / (w + pad), side / (h + pad));
        var mw = w * s, mh = h * s;
        return { x: (side - mw) / 2, y: (side - mh) / 2, w: mw, h: mh };
    }

    // ---- pixels ----

    /**
     * The pixel pass of imp-studio.js keyWhiteGround, moved here unchanged.
     * RGBA `data` (w x h) is keyed in place: when all four corners are
     * near-white, the white connected to the edges becomes transparent (white
     * inside the device is not touched) and light pixels touching it fade with
     * their lightness (JPEG fringe). -> true when keyed; false (data
     * untouched) when a corner is not near-white.
     */
    function keyWhite(data, w, h) {
        var d = data;
        var minc = function (i) { return Math.min(d[i * 4], d[i * 4 + 1], d[i * 4 + 2]); };
        var corners = [0, w - 1, (h - 1) * w, h * w - 1];
        for (var k = 0; k < 4; k++) if (minc(corners[k]) < 230) return false;
        var seen = new Uint8Array(w * h);
        var stack = [];
        var push = function (i) { if (!seen[i] && minc(i) >= 222) { seen[i] = 1; stack.push(i); } };
        for (var px = 0; px < w; px++) { push(px); push((h - 1) * w + px); }
        for (var py = 0; py < h; py++) { push(py * w); push(py * w + w - 1); }
        while (stack.length) {
            var i = stack.pop(), ix = i % w;
            if (ix > 0) push(i - 1);
            if (ix < w - 1) push(i + 1);
            if (i >= w) push(i - w);
            if (i < w * (h - 1)) push(i + w);
        }
        for (var j = 0; j < w * h; j++) {
            if (seen[j]) { d[j * 4 + 3] = 0; continue; }
            // A light pixel touching the keyed ground fades with its lightness (JPEG fringe).
            var jx = j % w;
            var edge = (jx > 0 && seen[j - 1]) || (jx < w - 1 && seen[j + 1]) || (j >= w && seen[j - w]) || (j < w * (h - 1) && seen[j + w]);
            if (edge) d[j * 4 + 3] = Math.round(255 * clamp((255 - minc(j)) / 90, 0, 1));
        }
        return true;
    }

    /**
     * The white box off an opaque mark that sits on a dark `groundHex`, in
     * place. Conservative: only white joined to the border goes (keyWhite),
     * and only when what is left is sure to be the whole mark and to read on
     * the ground. -> true when cut; false, with data as it was, when in doubt:
     *  - no white ground on all four corners, or next to nothing of it;
     *  - too little left (a white or very thin mark);
     *  - the cut ran inside the outline (a white field open to the border);
     *  - what is left is mostly too dark for the ground (black lettering).
     */
    function cutForDark(data, w, h, groundHex) {
        var n = w * h, before = new Uint8ClampedArray(data);
        function keep() { data.set(before); return false; }
        for (var a = 3; a < data.length; a += 4) if (data[a] < 250) return false;   // already has a cut-out of its own
        if (!keyWhite(data, w, h)) return keep();
        var x0 = new Int32Array(h).fill(w), x1 = new Int32Array(h).fill(-1);
        var y0 = new Int32Array(w).fill(h), y1 = new Int32Array(w).fill(-1);
        var left = 0, reads = 0, i, x, y, tones = {};
        for (i = 0; i < n; i++) {
            if (data[i * 4 + 3] < 128) continue;
            x = i % w; y = (i - x) / w;
            left++;
            if (x < x0[y]) x0[y] = x;
            if (x > x1[y]) x1[y] = x;
            if (y < y0[x]) y0[x] = y;
            if (y > y1[x]) y1[x] = y;
            var r = data[i * 4] >> 4, g = data[i * 4 + 1] >> 4, b = data[i * 4 + 2] >> 4, t = (r << 8) | (g << 4) | b;
            if (tones[t] === undefined) {
                tones[t] = contrastRatio('#' + [r, g, b].map(function (v) { return v.toString(16) + v.toString(16); }).join(''), groundHex) >= 1.4;
            }
            if (tones[t]) reads++;
        }
        if (left < 0.1 * n || left > 0.98 * n || reads < 0.6 * left) return keep();
        var inside = 0;
        for (i = 0; i < n; i++) {
            if (data[i * 4 + 3] >= 128) continue;
            x = i % w; y = (i - x) / w;
            if (x > x0[y] && x < x1[y] && y > y0[x] && y < y1[x]) inside++;
        }
        return inside > 0.12 * (left + inside) ? keep() : true;
    }

    /**
     * S4 one-colour version, in place: opaque pixels (alpha >= 128) whose luma
     * (0.299 R + 0.587 G + 0.114 B) is under `cut` become opaque black;
     * everything else becomes fully transparent. -> data
     */
    function monoThreshold(data, cut) {
        var c = +cut;
        for (var i = 0; i < data.length; i += 4) {
            var on = data[i + 3] >= 128 && (0.299 * data[i] + 0.587 * data[i + 1] + 0.114 * data[i + 2]) < c;
            data[i] = 0; data[i + 1] = 0; data[i + 2] = 0;
            data[i + 3] = on ? 255 : 0;
        }
        return data;
    }

    /** 'Royal Device' -> 'royal-device'; '' -> 'brand'. */
    function slug(name) {
        var s = deaccent(name).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60).replace(/-+$/, '');
        return s || 'brand';
    }

    var api = {
        SETUP_FONTS: SETUP_FONTS,
        PLATFORMS: PLATFORMS,
        fontByKey: fontByKey,
        brandFonts: brandFonts,
        brandFill: brandFill,
        brandIsFloor: brandIsFloor,
        brandSwatches: brandSwatches,
        dropNear: dropNear,
        brandMarkFor: brandMarkFor,
        downloadFile: downloadFile,
        colorFacts: colorFacts,
        isMetal: isMetal,
        contrastRatio: contrastRatio,
        deltaE: deltaE,
        sourceChip: sourceChip,
        hashtagClean: hashtagClean,
        hashtagSuggest: hashtagSuggest,
        hashtagLine: hashtagLine,
        missingRequired: missingRequired,
        alsoTagLine: alsoTagLine,
        aboutStack: aboutStack,
        markPrintInches: markPrintInches,
        markDpi: markDpi,
        markTooSmall: markTooSmall,
        clearSpaceIssue: clearSpaceIssue,
        squareBox: squareBox,
        keyWhite: keyWhite,
        cutForDark: cutForDark,
        monoThreshold: monoThreshold,
        slug: slug
    };
    // Aliases read at access time, so the browser can load imp-fonts.js after this file.
    Object.defineProperty(api, 'FONTS', { enumerable: true, get: function () { var F = fontsLib(); return F ? F.FONTS : [OPEN_SANS]; } });
    Object.defineProperty(api, 'FONT_GROUPS', { enumerable: true, get: function () { var F = fontsLib(); return F ? F.GROUPS : [{ key: 'plain', label: 'Plain' }]; } });
    return api;
});
