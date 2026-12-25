/*
 * ImpStudioBrand: Image Studio's brand choices, pure and node-tested
 * (brand-design §8, spec §9 "Image Studio behaviour", Ruling R44).
 *
 *   start(brand, fallbackBadgeUrl) -> {fill, fontKey, markUrl, resetLabel, showBrandRow}
 *       What the studio opens on. With no brand object (Brand's resolve failed
 *       or Brand is not shipped) it is today's studio exactly: navy, Open Sans,
 *       and the server's badge chain (park heraldry, kingdom heraldry, phoenix)
 *       passed in as fallbackBadgeUrl. A brand object, when present, wins.
 *   reapply(doc, touched, brand) -> doc
 *       "Apply" on the brand-changed bar: a copy of doc with the fill, font and
 *       mark re-read from the brand, each only where touched[k] is false.
 *   markUrl, resetFill, fontGroup, fontNote, markOptions, swatches,
 *   heraldryHexes, clearSpaceNote, hashtags, captionWithTags: the smaller
 *   choices the studio's panels make.
 *
 * Reads ImpBrandCore (node: require('./imp-brand-core.js'); browser:
 * window.ImpBrandCore at call time). No DOM. UMD; loading twice keeps the first.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(root, require('./imp-brand-core.js'));
    else if (!root.ImpStudioBrand) root.ImpStudioBrand = factory(root, null);
})(this, function (root, nodeCore) {
    'use strict';

    var NAVY = '#14285a';
    var FONT_NOTE = "Your brand font isn't available here; using Open Sans.";
    var CLEAR_NOTE = "The mark sits closer to other things than your brand's clear space.";

    function BC() {
        return nodeCore || (root && root.ImpBrandCore) || (typeof window !== 'undefined' && window.ImpBrandCore) || null;
    }
    function list(v) { return Array.isArray(v) ? v : []; }
    function isBrand(b) { return !!b && typeof b === 'object'; }
    function floor(b) { var c = BC(); return !isBrand(b) || !c || c.brandIsFloor(b); }

    function navyFill() { return { mode: 'solid', c1: NAVY, c2: '#3a6db5', dir: 'across' }; }

    function fillOf(brand) {
        var c = BC();
        return isBrand(brand) && c ? c.brandFill(brand) : navyFill();
    }

    // Posts open in the brand's title font. A brand that hasn't chosen one (or
    // no brand) opens in a display face, not the page's own text font.
    var POST_FONT = 'grenze';
    function fontKeyOf(brand) {
        var c = BC();
        var t = isBrand(brand) && brand.fonts ? brand.fonts.title : null;
        return c && t && t.key && t.from !== 'default' ? c.brandFonts(brand).title.key : POST_FONT;
    }

    /** The mark file for this ground: the brand's (picked or primary) mark, else the fallback badge chain. */
    function markUrl(brand, groundHex, markId, fallback) {
        var c = BC();
        if (!isBrand(brand) || !c) return fallback;
        var r = c.brandMarkFor(brand, groundHex, { markId: markId === '' || markId === undefined ? null : markId });
        return r && r.file && r.file.url ? String(r.file.url) : fallback;
    }

    function start(brand, fallbackBadgeUrl) {
        var fill = fillOf(brand);
        var isFloor = floor(brand);
        return {
            fill: fill,
            fontKey: fontKeyOf(brand),
            markUrl: markUrl(brand, fill.c1, '', fallbackBadgeUrl),
            resetLabel: isFloor ? 'Back to navy' : 'Back to brand color',
            showBrandRow: !isFloor
        };
    }

    function hasMark(brand, id) {
        var marks = list(brand && brand.marks);
        for (var i = 0; i < marks.length; i++) if (marks[i] && String(marks[i].id) === String(id)) return true;
        return false;
    }

    function reapply(doc, touched, brand) {
        var t = touched || {};
        var d = {};
        Object.keys(doc || {}).forEach(function (k) { d[k] = doc[k]; });
        var shield = {};
        Object.keys(d.shield || {}).forEach(function (k) { shield[k] = d.shield[k]; });
        if (!t.fill) d.fill = fillOf(brand);
        if (!t.font) d.font = fontKeyOf(brand);
        if (!t.mark || (shield.mark !== '' && shield.mark !== undefined && !hasMark(brand, shield.mark))) shield.mark = '';
        d.shield = shield;
        return d;
    }

    /** "Back to brand color" -> the brand fill; "Back to navy" (no brand, or the floor) -> today's reset. */
    function resetFill(brand, cur) {
        if (floor(brand)) {
            var f = cur || {};
            return { mode: 'solid', c1: NAVY, c2: f.c2 || '#3a6db5', dir: f.dir || 'across' };
        }
        return fillOf(brand);
    }

    /** The brand's accent for the headline layouts: its accent color, else its secondary, or ''. */
    function accent(brand) {
        var sw = swatches(brand);
        for (var r = 0; r < 2; r++) {
            for (var i = 0; i < sw.length; i++) if (sw[i].role === ['accent', 'secondary'][r]) return sw[i].hex;
        }
        return '';
    }

    /** The Font panel's "Your brand" group: the title and body faces (FONTS entries), once each; [] when the brand sets none. */
    function fontGroup(brand) {
        var c = BC();
        if (!isBrand(brand) || !c) return [];
        var f = brand.fonts || {};
        var own = function (slot) { return slot && slot.key && slot.from && slot.from !== 'default'; };
        if (!own(f.title) && !own(f.body)) return [];
        var bf = c.brandFonts(brand);
        var out = [bf.title];
        if (bf.body && bf.body.key !== bf.title.key) out.push(bf.body);
        return out;
    }

    function fontNote(brand) {
        var c = BC();
        return isBrand(brand) && c && c.brandFonts(brand).missing ? FONT_NOTE : '';
    }

    /** The Shield panel's "Which mark" list: [] unless the brand has more than one public mark. */
    function markOptions(brand) {
        var marks = list(brand && brand.marks).filter(function (m, i) { return m && (i === 0 || !m.internal) && m.versions && m.versions.full; });
        if (marks.length < 2) return [];
        return marks.map(function (m, i) {
            return i === 0 ? { value: '', label: String(m.name || 'Primary mark') + ' (primary)' } : { value: String(m.id), label: String(m.name || 'Mark') };
        });
    }

    /** The "Your brand" swatches (also Tint and Duotone); [] on the floor. */
    function swatches(brand) {
        var c = BC();
        return floor(brand) || !c ? [] : c.brandSwatches(brand);
    }

    /** The heraldry row's hexes with the ones that repeat a shown brand color dropped. */
    function heraldryHexes(brand, hexes) {
        var c = BC();
        var sw = swatches(brand);
        if (!sw.length || !c) return list(hexes);
        return c.dropNear(hexes, sw.map(function (s) { return s.hex; }));
    }

    function findMark(brand, markId) {
        var marks = list(brand && brand.marks);
        if (markId !== '' && markId !== null && markId !== undefined) {
            for (var i = 0; i < marks.length; i++) if (marks[i] && String(marks[i].id) === String(markId)) return marks[i];
        }
        return marks[0] || null;
    }

    /**
     * L is the studio's frame layout (badge, texts, wordmark, W, H). The group
     * name set beside the shield (the wordmark lockup) belongs with the mark and
     * is not counted. -> the note text, or '' (no brand, the floor, no badge, no hit).
     */
    function clearSpaceNote(brand, markId, L) {
        var c = BC();
        if (floor(brand) || !c || !L || !L.badge) return '';
        var mark = findMark(brand, markId);
        var cs = mark ? +mark.clearSpace : 0;
        if (!(cs > 0)) return '';
        var b = L.badge.art || L.badge;
        var lockup = list(L.wordmark && L.wordmark.texts);
        var boxes = list(L.texts).filter(function (t) { return t && t.box && lockup.indexOf(t) < 0; }).map(function (t) { return t.box; });
        var canvasBox = { x: 0, y: 0, w: +L.W || 0, h: +L.H || 0 };
        return c.clearSpaceIssue({ x: b.x, y: b.y, w: b.w, h: b.h }, boxes, canvasBox.w > 0 ? canvasBox : null, cs) ? CLEAR_NOTE : '';
    }

    function hashtags(brand) {
        var c = BC();
        return isBrand(brand) && c ? c.hashtagLine(brand) : '';
    }

    /** The credit caption first, the hashtags on the next line. */
    function captionWithTags(caption, tags) {
        return [String(caption || '').trim(), String(tags || '').trim()].filter(function (s) { return s; }).join('\n');
    }

    return {
        FONT_NOTE: FONT_NOTE,
        CLEAR_NOTE: CLEAR_NOTE,
        start: start,
        reapply: reapply,
        markUrl: markUrl,
        resetFill: resetFill,
        fontGroup: fontGroup,
        fontNote: fontNote,
        markOptions: markOptions,
        swatches: swatches,
        accent: accent,
        heraldryHexes: heraldryHexes,
        clearSpaceNote: clearSpaceNote,
        hashtags: hashtags,
        captionWithTags: captionWithTags
    };
});
