/*
 * ImpPressCore: the pure Press Kit helpers (presskit-design §8.4). No DOM and
 * no dependency on ImpCore at load: creditOverlay takes the credit fitter
 * (ImpCore.fitCredit) as an argument, so node tests and the browser share it.
 *
 * - wordCount / slug follow ImpPressText::wordCount / ::slug.
 * - precheckFile is a courtesy check by file name and size before upload;
 *   ImpPressMedia::sniff on the server is the gate. Its messages match the
 *   server's. Documents (PDF, DOCX, ODT) are capped at 8 MB, graphics (PNG,
 *   JPEG, WebP) at 5 MB (spec Ruling R27).
 * - highlightRanges finds the ORK-derived words in an editor field, for the
 *   highlight layer behind it (longest match first, no overlaps).
 * - creditOverlay lays out the "With credit on the image" press download:
 *   a right-aligned credit at the bottom-right margin on a dark plate,
 *   wrapped, never cut, never below the credit floor.
 *
 * UMD: module.exports in node, root.ImpPressCore in the browser; loading the
 * script twice keeps the first instance.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else if (!root.ImpPressCore) root.ImpPressCore = factory();
})(this, function () {
    'use strict';

    var DOC_MAX_BYTES = 8388608;     // ImpPressMedia::MAX_BYTES
    var IMAGE_MAX_BYTES = 5242880;   // ImpPressMedia::MAX_IMAGE_BYTES
    // Same value as ImpCore.CREDIT_FLOOR (parity-tested); a local copy keeps this module standalone.
    var CREDIT_FLOOR = 26;
    var PLATE_FILL = 'rgba(0,0,0,0.55)';
    var TEXT_FILL = '#ffffff';

    var EXT_FAMILY = {
        pdf: 'document', docx: 'document', odt: 'document',
        png: 'graphic', jpg: 'graphic', jpeg: 'graphic', webp: 'graphic'
    };

    var MSG = {
        unreadable: "That file couldn't be read.",
        pdfSize: "8 MB is the limit. Export the PDF at 'smallest file size' or 'standard'.",
        docSize: '8 MB is the limit. Save a smaller copy and try again.',
        imageSize: '5 MB is the limit for images. Save a smaller copy and try again.',
        zip: "That's a .zip. Upload the files inside it one at a time.",
        svg: "SVG files can't be uploaded here. Export a PNG instead.",
        macros: 'That document contains macros. Save it as a plain .docx or .odt (no macros) and try again.',
        unknown: "That file type can't be uploaded. Use PDF, DOCX, ODT, PNG, JPEG or WebP."
    };

    // Same rule as ImpPressText::wordCount: split the trimmed text on runs of whitespace.
    function wordCount(text) {
        var t = String(text == null ? '' : text).trim();
        if (!t) return 0;
        return t.split(/\s+/u).filter(Boolean).length;
    }

    /** The first sentence of $text on one line, cut at a word when it runs past $max characters. */
    function firstSentence(text, max) {
        var t = String(text == null ? '' : text).trim().split(/\n[ \t]*\n/)[0].replace(/\s+/g, ' ').trim();
        var ends = /[.!?]["'”’)]*(?=\s+["'“‘(]?[A-Z0-9]|$)/g, m, s = t;
        while ((m = ends.exec(t))) {
            var upTo = t.slice(0, m.index + m[0].length);
            // Not the stop in "St. Louis" or "7 p.m. Saturday", and not a one-word cry.
            if (upTo.length < 20 || /(^|[\s(])(St|Mt|Ft|Dr|Mr|Mrs|Ms|Jr|Sr|No|vs|[A-Z]|[ap]\.m)\.$/.test(upTo)) continue;
            s = upTo;
            break;
        }
        if (s.length <= max) return s;
        s = s.slice(0, max - 1);
        return s.slice(0, Math.max(s.lastIndexOf(' '), 1)).replace(/[\s,;:–—-]+$/, '') + '…';
    }

    function limitState(count, soft) {
        count = count | 0; soft = soft | 0;
        var over = count > soft;
        return {
            over: over,
            text: over ? count + ' words — aim for ' + soft + ' or fewer' : count + ' of ' + soft + ' words'
        };
    }

    function extOf(name) {
        var n = String(name == null ? '' : name);
        var i = n.lastIndexOf('.');
        return i < 0 ? '' : n.slice(i + 1).toLowerCase();
    }

    function precheckFile(name, size) {
        var ext = extOf(name);
        var fail = function (msg) { return { ok: false, error: msg, family: EXT_FAMILY[ext] || '' }; };
        if (ext === 'zip') return fail(MSG.zip);
        if (ext === 'svg' || ext === 'svgz') return fail(MSG.svg);
        if (ext === 'docm' || ext === 'dotm') return fail(MSG.macros);
        var family = EXT_FAMILY[ext];
        if (!family) return fail(MSG.unknown);
        size = Number(size);
        if (!(size > 0)) return fail(MSG.unreadable);
        if (family === 'graphic' && size > IMAGE_MAX_BYTES) return fail(MSG.imageSize);
        if (family === 'document' && size > DOC_MAX_BYTES) return fail(ext === 'pdf' ? MSG.pdfSize : MSG.docSize);
        return { ok: true, error: '', family: family };
    }

    function trimNum(v) {
        var s = v.toFixed(1);
        return s.slice(-2) === '.0' ? s.slice(0, -2) : s;
    }

    // 1024-based, matching the 8 MB = 8388608 ceiling: "812 KB", "2.4 MB".
    function formatBytes(n) {
        n = Math.max(0, Number(n) || 0);
        if (n < 1024) return Math.round(n) + (Math.round(n) === 1 ? ' byte' : ' bytes');
        if (n < 1048576) return Math.round(n / 1024) + ' KB';
        if (n < 1073741824) return trimNum(n / 1048576) + ' MB';
        return trimNum(n / 1073741824) + ' GB';
    }

    // The long edge scaled down to `edge` (never up), whole pixels.
    function fitDims(w, h, edge) {
        w = Math.max(0, Number(w) || 0); h = Math.max(0, Number(h) || 0);
        var long = Math.max(w, h);
        if (!(edge > 0) || long <= edge) return { w: Math.round(w), h: Math.round(h) };
        var k = edge / long;
        return w >= h ? { w: edge, h: Math.floor(h * k) } : { w: Math.floor(w * k), h: edge };
    }

    // The credit layout for the "With credit on the image" download, in image pixels.
    // y is the top of the text block; baselines follow ImpCore's text blocks.
    function creditOverlay(w, h, text, measure, fitCredit) {
        var s = Math.min(w, h) / 1080;
        var m = 32 * s;
        var pad = 12 * s;
        var minPx = CREDIT_FLOOR * s;
        var startPx = Math.max(minPx, Math.round(26 * s));
        var maxW = w - 2 * m - 24 * s;
        var fit = fitCredit(measure, String(text == null ? '' : text), maxW, startPx, minPx);
        var px = fit.px, lines = fit.lines || [];
        var lineH = px * 1.2;
        var tw = 0;
        for (var i = 0; i < lines.length; i++) tw = Math.max(tw, measure(lines[i], px));
        var th = lines.length ? (lines.length - 1) * lineH + px * 1.2 : 0;
        var x = w - m;
        var y = h - m - th;
        var plate = { x: x - tw - pad, y: y - pad, w: tw + 2 * pad, h: th + 2 * pad };
        // A credit taller than the image (absurd lengths) still gets a plate that stays inside.
        if (plate.y < 0) { plate.h += plate.y; plate.y = 0; }
        if (plate.x < 0) { plate.w += plate.x; plate.x = 0; }
        return {
            px: px, lines: lines, lineH: lineH, x: x, y: y, align: 'right', plate: plate,
            plateFill: PLATE_FILL, textFill: TEXT_FILL
        };
    }

    // The spans of `text` that came from the ORK (the fact strings), for the
    // editor's highlight layer: longest string first, each occurrence claimed
    // only when it overlaps nothing already claimed, case-sensitive; empty and
    // non-string entries are ignored. Sorted by start: [{start, end}].
    function highlightRanges(text, factStrings) {
        var t = typeof text === 'string' ? text : '';
        if (!t || !Array.isArray(factStrings)) return [];
        var seen = {};
        var needles = factStrings.filter(function (f) {
            if (typeof f !== 'string' || f === '' || seen.hasOwnProperty(f)) return false;
            seen[f] = true;
            return true;
        }).sort(function (a, b) { return b.length - a.length || (a < b ? -1 : a > b ? 1 : 0); });
        var taken = [];
        var free = function (s, e) {
            for (var i = 0; i < taken.length; i++) {
                if (s < taken[i].end && taken[i].start < e) return false;
            }
            return true;
        };
        needles.forEach(function (f) {
            var at = t.indexOf(f);
            while (at >= 0) {
                if (free(at, at + f.length)) taken.push({ start: at, end: at + f.length });
                at = t.indexOf(f, at + 1);
            }
        });
        return taken.sort(function (a, b) { return a.start - b.start; });
    }

    // Same rule as ImpPressText::slug: ASCII lower, [a-z0-9-], collapsed, trimmed; '' -> 'file'.
    var FOLD = { 'ß': 'ss', 'æ': 'ae', 'Æ': 'ae', 'ø': 'o', 'Ø': 'o', 'œ': 'oe', 'Œ': 'oe', 'đ': 'd', 'Đ': 'd', 'ł': 'l', 'Ł': 'l', 'þ': 'th', 'Þ': 'th', 'ð': 'd', 'Ð': 'd' };
    function slug(s, max) {
        max = max > 0 ? max | 0 : 60;
        var t = String(s == null ? '' : s).replace(/[ßæÆøØœŒđĐłŁþÞðÐ]/g, function (c) { return FOLD[c]; });
        t = t.normalize('NFKD').replace(/[̀-ͯ]/g, '').toLowerCase();
        t = t.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
        t = t.slice(0, max).replace(/-+$/g, '');
        return t || 'file';
    }

    return {
        DOC_MAX_BYTES: DOC_MAX_BYTES,
        IMAGE_MAX_BYTES: IMAGE_MAX_BYTES,
        CREDIT_FLOOR: CREDIT_FLOOR,
        PLATE_FILL: PLATE_FILL,
        TEXT_FILL: TEXT_FILL,
        wordCount: wordCount,
        firstSentence: firstSentence,
        limitState: limitState,
        precheckFile: precheckFile,
        formatBytes: formatBytes,
        fitDims: fitDims,
        creditOverlay: creditOverlay,
        highlightRanges: highlightRanges,
        slug: slug
    };
});
