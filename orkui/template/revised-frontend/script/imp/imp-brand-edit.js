/*
 * IMP Brand: the managers' editors on the brand page (B-M2, B-M3, B-M5,
 * B-M11, S1). Loaded by ImpBrand_index.tpl for managers only, after
 * imp-brand-view.js. Members never get this file.
 *
 * Two parts:
 *
 * 1. ImpBrandEditCore (pure, node-tested in tests/js/imp-brand-edit.test.js;
 *    in node it is module.exports, also reachable as .ImpBrandEditCore):
 *      paletteFromSwatches(hexes) -> [{name, hex, role}]   first is primary
 *      setupDefaults(brand, wordmark) -> {palette, fontTitle, hashtags}
 *      dirty(original, current) -> bool                     values, not identity
 *      logRows(entries) -> [{when, who, what, before, after, at}]  (S8)
 *      logValue(json) -> plain words; humanWhen(at) -> 'Dec 7, 2026, 2:05 PM'
 *      monoCut(detail), inkShare(data), monoSource(mark), canMakeMono(mark)  (S4)
 *      starterPending(starters, ownRules), rulesWithStarter(ownRules, starter)  (S7)
 *    plus the copy and limit helpers the editors use (setupHeadline,
 *    sourceName, parentSource, resetText, markRemoveText, finishMessage,
 *    markFileCheck, shrinkScale, printWarning, startValue, isText).
 *
 * 2. The page (browser only). ImpBrandView.render() is called again with
 *    canEdit, so every element's container (data-brand-el) gets an edit
 *    button; its editor opens in that container's .imp-brand-edit-slot, one
 *    at a time. Saving posts ImpBrandAjax/save, re-renders the page from the
 *    reply ({brand, own}), says "Saved." in the page's status region and
 *    returns focus to the edit button. Errors show inside the editor.
 *    Resettable elements the group has set offer "Use {source}'s again"
 *    behind an inline confirm row (ImpBrandAjax/reset).
 *    The Marks editor: Make primary, mark settings, uploads (the
 *    #imp-brand-markup-tpl frame: attestation first, then type and size
 *    checks, over 5 MB re-encoded smaller in 0.85 steps for at most 8
 *    tries, "Remove the white background" through ImpBrandCore.keyWhite,
 *    the print-size warning), and removal behind an inline confirm row.
 *    The guided setup (#imp-brand-setup) shows until the group has
 *    something setup would write (setupDone): Colors, Font, Hashtags & accounts; each step saves as the
 *    manager moves on and can be skipped; "Not now" hides it for the
 *    session. The Share switches post ImpBrandAjax/public.
 *    S4: a mark with a full-color picture and no one-color version offers
 *    "Make a one-color version" (ImpBrandCore.monoThreshold behind a
 *    "Detail" slider with a live preview, uploaded as `mono`).
 *    S7: Amtgard managers get the starter rules (#imp-brand-starter-tpl)
 *    as hint rows under "Do and don't", each with "Add this rule", which
 *    saves `rules` with that entry appended.
 *    S8: the Changes section (#imp-brand-changes) fills its DataTable from
 *    ImpBrandAjax/log when it is opened, and again after any save.
 *    Unsaved editor work is registered with ImpShell.registerDirty.
 *
 * No native dialogs; tooltips are data-tip; every node is built with
 * textContent. A colour reaches a style only after a #rrggbb check.
 */
(function (root, factory) {
    var isNode = typeof module === 'object' && module.exports;
    var core = factory(root, isNode ? require('./imp-core.js') : null, isNode ? require('./imp-brand-core.js') : null);
    Object.defineProperty(core, 'ImpBrandEditCore', { value: core, enumerable: false });
    if (isNode) module.exports = core;
    else if (!root.ImpBrandEditCore) root.ImpBrandEditCore = core;
})(this, function (root, nodeImpCore, nodeBrandCore) {
    'use strict';

    var MAX_BYTES = 5 * 1024 * 1024;   // ImpBrandMedia::MAX_BYTES
    var MAX_SHRINK_TRIES = 8;
    var SHRINK_STEP = 0.85;
    var MAX_COLORS = 6;
    var FLOOR = { name: 'Navy', hex: '#14285a', role: 'primary' };
    var TEXT_ELEMENTS = ['short_name', 'font_title', 'font_body', 'font_note', 'website'];
    var RESETTABLE = ['palette', 'fill', 'font_title', 'font_body', 'taglines', 'primary_mark'];
    var TYPES = ['image/png', 'image/jpeg', 'image/jpg', 'image/pjpeg', 'image/webp'];
    var E_TYPE = 'Upload a PNG, JPEG or WebP image. SVG files are not accepted.';
    var E_SIZE = 'Logos must be 5 MB or smaller.';
    var VERSION_NAMES = { full: 'Full color', dark: 'For dark grounds', mono: 'One color' };

    function IC() { return nodeImpCore || (root && root.ImpCore) || null; }
    function BC() { return nodeBrandCore || (root && root.ImpBrandCore) || null; }

    function list(v) { return Array.isArray(v) ? v : []; }
    function str(v) { return v === null || v === undefined ? '' : String(v); }
    function hexOk(h) {
        var s = str(h && typeof h === 'object' ? h.hex : h).trim().toLowerCase();
        return /^#[0-9a-f]{6}$/.test(s) ? s : '';
    }
    function cap(s) { s = str(s); return s ? s.charAt(0).toUpperCase() + s.slice(1) : s; }
    function clone(v) { return v === undefined ? undefined : JSON.parse(JSON.stringify(v)); }
    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }

    /** "a, b and c". */
    function joinAnd(items) {
        var a = list(items).filter(Boolean);
        if (a.length < 2) return a.join('');
        return a.slice(0, -1).join(', ') + ' and ' + a[a.length - 1];
    }

    /** The plain name of a colour: the nearest tincture's hint ("Purple"), else its code. */
    function tinctureName(hex) {
        var c = IC();
        if (c && typeof c.nearestTincture === 'function') {
            var t = c.nearestTincture(hex);
            if (t && (t.hint || t.label)) return cap(t.hint || t.label);
        }
        return hex.toUpperCase();
    }

    /**
     * Swatches (codes, or {hex} as heraldrySwatches returns them) -> a palette
     * the save accepts: at most 6, invalid and repeated codes dropped, first
     * Primary, second Secondary, the rest Accent; names from the nearest
     * tincture, numbered when they repeat ("Purple 2").
     */
    function paletteFromSwatches(hexes) {
        var seen = {}, out = [], names = {};
        list(hexes).forEach(function (h) {
            var hex = hexOk(h);
            if (!hex || seen[hex] || out.length >= MAX_COLORS) return;
            seen[hex] = true;
            var base = tinctureName(hex);
            names[base] = (names[base] || 0) + 1;
            out.push({
                name: (names[base] > 1 ? base + ' ' + names[base] : base).slice(0, 30),
                hex: hex,
                role: out.length === 0 ? 'primary' : (out.length === 1 ? 'secondary' : 'accent')
            });
        });
        return out;
    }

    /** Setup is over once the group has its own look or hashtags. An About alone (the Press page saves one) isn't it. */
    function setupDone(brand) {
        var own = (brand && brand.own) || {};
        var token = scopeOf(brand).token;
        return !!(own.palette || own.fonts || own.marks || own.voice)
            || list(brand && brand.words && brand.words.hashtags).some(function (h) { return h && h.from === token; });
    }

    /** Heraldry colors for setup, most used first; black and gray (outlines, shading) after every real color. */
    function setupOrder(swatches, palette) {
        function at(s) { var i = list(palette).indexOf(s.raw); return i < 0 ? 99 : i; }
        function neutral(s) {
            var n = parseInt(s.hex.slice(1), 16), r = n >> 16, g = (n >> 8) & 255, b = n & 255;
            return Math.max(r, g, b) - Math.min(r, g, b) < 24 || Math.max(r, g, b) < 48 ? 1 : 0;
        }
        return list(swatches).slice().sort(function (a, b) { return neutral(a) - neutral(b) || at(a) - at(b); })
            .map(function (s) { return s.hex; });
    }

    /** JSON with object keys sorted, so two equal values always print the same. */
    function stable(v) {
        if (v === undefined) return 'undefined';
        if (v === null || typeof v !== 'object') return JSON.stringify(v);
        if (Array.isArray(v)) return '[' + v.map(stable).join(',') + ']';
        return '{' + Object.keys(v).filter(function (k) { return v[k] !== undefined; }).sort().map(function (k) {
            return JSON.stringify(k) + ':' + stable(v[k]);
        }).join(',') + '}';
    }

    /** True when current differs from original by value (key order ignored, list order kept). */
    function dirty(original, current) { return stable(original) !== stable(current); }

    function scopeOf(brand) { return (brand && brand.scope) || {}; }

    /**
     * The guided setup's starting values: the colours the group shows today
     * (navy when nothing is set), its title font, and one hashtag made from
     * the short name or the wordmark's name.
     */
    function setupDefaults(brand, wordmark) {
        var b = brand || {};
        var sc = scopeOf(b);
        var wm = wordmark || {};
        var palette = list(b.palette).filter(function (c) { return c && hexOk(c.hex); }).map(function (c, i) {
            return { name: str(c.name) || hexOk(c.hex).toUpperCase(), hex: hexOk(c.hex), role: i === 0 ? 'primary' : (c.role === 'secondary' ? 'secondary' : 'accent') };
        });
        if (!palette.length) palette = [clone(FLOOR)];
        var title = b.fonts && b.fonts.title && str(b.fonts.title.key);
        var name = str(sc.shortName).trim() || str(wm.name).trim() || str(sc.name).trim();
        var core = BC();
        var tag = name && core ? core.hashtagSuggest(name) : '';
        return {
            palette: palette,
            fontTitle: title || 'open-sans',
            hashtags: tag ? [{ tag: tag, required: false, below: true }] : []
        };
    }

    // ---- copy ----

    function levelWord(brand) {
        var lv = str(scopeOf(brand).level);
        return lv === 'park' || lv === 'kingdom' || lv === 'principality' ? lv : 'group';
    }

    /** 'the Kingdom of …' | 'Amtgard' | 'the ORK default' | 'the {name}'. */
    function sourceName(brand, from) {
        if (from === 'default' || !from) return 'the standard ORK look';
        var name = str(((brand && brand.sources) || {})[from]).trim();
        if (from === 'a') return name || 'Amtgard';
        if (!name) return 'the group above';
        return /^the\s/i.test(name) ? name : 'the ' + name;
    }

    function possessive(brand, from) {
        var n = sourceName(brand, from);
        return from === 'default' || !from ? n : n + "'s";
    }

    /** The rung above the scope on its ladder (the key after its own in brand.sources), else 'default'. */
    function parentSource(brand) {
        var keys = Object.keys((brand && brand.sources) || {});
        var i = keys.indexOf(str(scopeOf(brand).token));
        var next = i === -1 ? '' : keys[i + 1];
        return next || 'default';
    }

    function setupHeadline(brand) {
        var b = brand || {};
        var from = list(b.palette)[0] ? str(b.palette[0].from) : 'default';
        var lv = levelWord(b);
        var whose = from === 'default' || !from ? 'the standard ORK look' : sourceName(b, from) + "'s brand";
        return 'Your ' + lv + ' uses ' + whose + '. Make it your own in three steps.';
    }

    /**
     * The inline confirm for "Use {source}'s again": {button, text, yes, no};
     * null for an element that cannot be reset.
     */
    function resetText(element, own, brand) {
        if (RESETTABLE.indexOf(element) === -1) return null;
        var o = own || {};
        var src = parentSource(brand);
        var theirs = possessive(brand, src);
        var button = src === 'default' ? 'Use the standard ORK look again' : 'Use ' + theirs + ' again';
        var r = { button: button, text: '', yes: 'Use theirs', no: 'Keep mine' };
        switch (element) {
            case 'palette':
                r.text = 'Your ' + plural(list(o.palette).length, 'color', 'colors') + ' will be removed and ' + theirs + ' colors will show here.';
                break;
            case 'taglines':
                r.text = 'Your ' + plural(list(o.taglines).length, 'tagline', 'taglines') + ' will be removed and ' + theirs + ' taglines will show here.';
                break;
            case 'font_title':
                r.text = 'Your title font will be removed and ' + theirs + ' title font will show here.';
                break;
            case 'font_body':
                r.text = 'Your body font will be removed and ' + theirs + ' body font will show here.';
                break;
            case 'fill':
                r.button = 'Use the main color, solid';
                r.text = 'Your fill will be removed and banners will start from your main color, solid.';
                r.yes = 'Use the main color';
                r.no = 'Keep my fill';
                break;
            case 'primary_mark':
                r.button = 'Pick the main logo automatically';
                r.text = 'Your choice of main logo will be removed, and one will be picked automatically.';
                r.yes = 'Pick automatically';
                r.no = 'Keep my choice';
                break;
        }
        return r;
    }

    function markRemoveText(mark, version) {
        var m = mark || {};
        var name = str(m.name).trim() || 'this logo';
        if (version && version !== 'full') {
            return 'Remove the "' + (VERSION_NAMES[version] || version) + '" version of ' + name
                + '? That file stops being served. The full-color version stays.';
        }
        var n = 0;
        ['full', 'dark', 'mono'].forEach(function (v) { if (m.versions && m.versions[v]) n++; });
        return 'Remove ' + name + '? Its ' + plural(n, 'file stops', 'files stop') + ' being served and it leaves the brand sheet and the logo pack. The change list keeps a record.';
    }

    function finishMessage(parts) {
        var p = list(parts).filter(Boolean);
        if (!p.length) return 'Nothing was saved. You can set each part below whenever you like.';
        return 'Saved ' + joinAnd(p) + '. You can change any of it below.';
    }

    // ---- mark files ----

    /** {type, size, name} -> {ok, error, shrink}. Over 5 MB is not refused here: it is made smaller first. */
    function markFileCheck(file) {
        if (!file) return { ok: false, error: 'Choose an image to upload.', shrink: false };
        var type = str(file.type).toLowerCase();
        if (!type) {
            var ext = (/\.([a-z0-9]+)$/i.exec(str(file.name)) || [])[1];
            ext = str(ext).toLowerCase();
            type = ext === 'png' ? 'image/png' : (ext === 'jpg' || ext === 'jpeg' ? 'image/jpeg' : (ext === 'webp' ? 'image/webp' : ''));
        }
        if (TYPES.indexOf(type) === -1) return { ok: false, error: E_TYPE, shrink: false };
        return { ok: true, error: '', shrink: (+file.size || 0) > MAX_BYTES };
    }

    /** The scale of re-encode attempt n (1..8): 0.85^n; 1 for 0; 0 past the last try. */
    function shrinkScale(n) {
        n = n | 0;
        if (n <= 0) return 1;
        if (n > MAX_SHRINK_TRIES) return 0;
        return Math.pow(SHRINK_STEP, n);
    }

    /** M5 AC4: under 1000 px on the long edge, the largest print size at 150 dpi. */
    function printWarning(w, h) {
        var edge = Math.max(+w || 0, +h || 0);
        if (!(edge > 0) || edge >= 1000) return '';
        var n = Math.round(edge / 150 * 10) / 10;
        return 'Fine for posts. May print blurry larger than ' + n + ' inches.';
    }

    // ---- editor values ----

    function isText(element) { return TEXT_ELEMENTS.indexOf(element) !== -1; }

    /**
     * The value an element's editor opens with: the group's own value, or,
     * for the palette, the inherited colours as a place to start.
     */
    function startValue(element, own, brand) {
        var o = own || {}, b = brand || {};
        switch (element) {
            case 'short_name': return str(o.shortName);
            case 'website': return str(o.website);
            case 'font_note': return str(o.fontNote);
            case 'font_title': return str(o.fontTitle) || str(b.fonts && b.fonts.title && b.fonts.title.key) || 'open-sans';
            case 'font_body': return str(o.fontBody) || str(b.fonts && b.fonts.body && b.fonts.body.key) || 'open-sans';
            case 'palette':
                if (list(o.palette).length) {
                    return list(o.palette).map(function (c) {
                        return { key: str(c.key), name: str(c.name), hex: hexOk(c.hex), role: str(c.role) || 'accent', print: str(c.print) };
                    });
                }
                return list(b.palette).filter(function (c) { return c && hexOk(c.hex); }).map(function (c) {
                    return { name: str(c.name), hex: hexOk(c.hex), role: str(c.role) || 'accent', print: str(c.print) };
                });
            case 'fill':
                if (o.fill && typeof o.fill === 'object') {
                    return { mode: str(o.fill.mode) || 'solid', c1: str(o.fill.c1), c2: str(o.fill.c2), dir: o.fill.dir === 'diagonal' ? 'diagonal' : 'across' };
                }
                return { mode: 'solid', c1: list(o.palette)[0] ? str(o.palette[0].key) : '', c2: '', dir: 'across' };
            case 'primary_mark':
                return { kind: str(o.primary && o.primary.kind) || 'auto', id: +(o.primary && o.primary.id) || 0 };
            case 'taglines': return list(o.taglines).map(str);
            case 'hashtags':
                return list(o.hashtags).map(function (h) { return { tag: str(h.tag), required: !!h.required, below: h.below !== false }; });
            case 'handles':
                return list(o.handles).map(function (h) { return { platform: str(h.platform), handle: str(h.handle), url: str(h.url) }; });
            case 'about':
                var a = o.about || {};
                return { one: str(a.one), short: str(a.short), long: str(a.long) };
            case 'required_lines':
                return list(o.requiredLines).map(function (l) { return { text: str(l.text), below: l.below !== false }; });
            case 'voice':
                var v = o.voice || {};
                return { words: list(v.words).map(str), note: str(v.note), internal: !!v.internal, below: !!v.below };
            case 'rules':
                return list(o.rules).map(function (r) { return { kind: r.kind === 'dont' ? 'dont' : 'do', text: str(r.text), below: r.below !== false, internal: !!r.internal }; });
        }
        return null;
    }

    /** True when the group has its own value for a resettable element. */
    function hasOwn(element, own) {
        var o = own || {};
        switch (element) {
            case 'palette': return list(o.palette).length > 0;
            case 'fill': return !!(o.fill && typeof o.fill === 'object');
            case 'font_title': return str(o.fontTitle) !== '';
            case 'font_body': return str(o.fontBody) !== '';
            case 'taglines': return list(o.taglines).length > 0;
            case 'primary_mark': return !!(o.primary && o.primary.kind && o.primary.kind !== 'auto');
        }
        return false;
    }

    // ---- S8: the change list ---------------------------------------------------

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var ELEMENT_NAMES = {
        short_name: 'Short name', palette: 'Colors', fill: 'Background color', font_title: 'Title font', font_body: 'Body font',
        font_note: 'Note about our fonts', primary_mark: 'Main logo', taglines: 'Taglines', hashtags: 'Hashtags', handles: 'Accounts',
        website: 'Website', about: 'About', required_lines: 'Words every post must carry', voice: 'How we write', rules: 'Do and don’t',
        mark: 'Logos', public: 'Public page'
    };
    var LOG_TEXT_MAX = 300;

    /**
     * '2026-12-07 14:05:00' -> 'Dec 7, 2026, 2:05 PM'. Built by hand, not
     * through Intl, so every browser prints the same thing. The time is the
     * server's, as stored. Anything else comes back unchanged.
     */
    function humanWhen(at) {
        var s = str(at);
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s);
        if (!m || +m[2] < 1 || +m[2] > 12) return s;
        var h = +m[4];
        var ap = h < 12 ? 'AM' : 'PM';
        var h12 = h % 12 === 0 ? 12 : h % 12;
        return MONTHS[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] + ', ' + h12 + ':' + m[5] + ' ' + ap;
    }

    function clip(s) {
        s = str(s);
        return s.length > LOG_TEXT_MAX ? s.slice(0, LOG_TEXT_MAX - 1) + '…' : s;
    }

    /** One logged value (a list entry or a whole object) in words. */
    function itemText(v) {
        if (v === null || v === undefined) return '';
        if (typeof v === 'boolean') return v ? 'Yes' : 'No';
        if (typeof v !== 'object') return str(v);
        if (Array.isArray(v)) return v.map(itemText).filter(Boolean).join(', ');
        if (hexOk(v.hex)) return (str(v.name) ? str(v.name) + ' ' : '') + hexOk(v.hex).toUpperCase();
        if (str(v.tag)) return '#' + str(v.tag).replace(/^#/, '');
        if (str(v.handle) || (str(v.platform) && str(v.url))) {
            return (str(v.platform) ? str(v.platform) + ' ' : '') + (str(v.handle) ? '@' + str(v.handle).replace(/^@/, '') : str(v.url));
        }
        if (str(v.text)) {
            var kind = v.kind === 'dont' ? 'Don’t: ' : (v.kind === 'do' ? 'Do: ' : '');
            return kind + str(v.text);
        }
        return Object.keys(v).map(function (k) {
            var t = itemText(v[k]);
            return t === '' ? '' : k + ': ' + t;
        }).filter(Boolean).join(', ');
    }

    /**
     * A log entry's before or after (stored as JSON) as plain words: '' for
     * nothing, 'None' for an empty list, list entries joined with '; ',
     * colours as 'Name #HEX', hashtags with '#', rules with 'Do:' or 'Don’t:'.
     * Text that is not JSON is kept as it is. At most 300 characters.
     */
    function logValue(json) {
        var s = str(json).trim();
        if (s === '' || s === 'null') return '';
        var v;
        try { v = JSON.parse(s); } catch (e) { return clip(s); }
        if (Array.isArray(v)) return v.length ? clip(v.map(itemText).filter(Boolean).join('; ')) : 'None';
        return clip(itemText(v));
    }

    /**
     * ImpBrandAjax/log entries -> rows for the Changes table:
     * [{when, who, what, before, after, at}]; `when` is for people, `at`
     * (the stored time) is for sorting.
     */
    function logRows(entries) {
        return list(entries).filter(function (e) { return e && typeof e === 'object'; }).map(function (e) {
            return {
                when: humanWhen(e.at),
                who: str(e.persona).trim() || 'Someone',
                what: str(e.summary).trim() || ELEMENT_NAMES[str(e.element)] || str(e.element),
                before: logValue(e.before),
                after: logValue(e.after),
                at: str(e.at)
            };
        });
    }

    // ---- S4: the one-color maker -------------------------------------------------

    var MONO_DETAIL = 50;

    /** The "Detail" slider (1-100) -> ImpBrandCore.monoThreshold's cut (22-250): more detail keeps more of the mark. */
    function monoCut(detail) {
        var d = +detail;
        if (!isFinite(d)) d = MONO_DETAIL;
        d = Math.max(1, Math.min(100, Math.round(d)));
        return Math.round(20 + d * 2.3);
    }

    /** Share of pixels left opaque after the threshold (0 = nothing would print). */
    function inkShare(data) {
        var n = data ? Math.floor(data.length / 4) : 0;
        if (!n) return 0;
        var on = 0;
        for (var i = 3; i < data.length; i += 4) if (data[i] >= 128) on++;
        return on / n;
    }

    /** The picture the maker starts from: the full-color version, its master when there is one. */
    function monoSource(mark) {
        var f = mark && mark.versions && mark.versions.full;
        return f ? str(f.master || f.url) : '';
    }

    /** "Make a one-color version" shows on a mark with a full-color picture and no one-color version. */
    function canMakeMono(mark) {
        return !!(mark && mark.versions && !mark.versions.mono && monoSource(mark));
    }

    // ---- S7: starter rules ---------------------------------------------------------

    var MAX_RULES = 12;

    function ruleKey(text) { return str(text).trim().replace(/\s+/g, ' ').toLowerCase(); }

    /** For each starter rule: true while the group's own rules don't have it yet. */
    function starterPending(starters, ownRules) {
        var have = {};
        list(ownRules).forEach(function (r) { if (r) have[ruleKey(r.text)] = true; });
        return list(starters).map(function (s) { return !!(s && ruleKey(s.text) && !have[ruleKey(s.text)]); });
    }

    /**
     * The own rules with one starter rule appended (applies everywhere below,
     * not internal), ready for ImpBrandAjax/save 'rules'. {ok, rules, error}.
     */
    function rulesWithStarter(ownRules, starter) {
        var own = list(ownRules).filter(function (r) { return r && str(r.text).trim(); }).map(function (r) {
            return { kind: r.kind === 'dont' ? 'dont' : 'do', text: str(r.text), below: r.below !== false, internal: !!r.internal };
        });
        var text = str(starter && starter.text).trim();
        if (!text) return { ok: false, rules: own, error: 'That rule is empty.' };
        if (!starterPending([starter], own)[0]) return { ok: false, rules: own, error: 'You already have this rule.' };
        if (own.length >= MAX_RULES) {
            return { ok: false, rules: own, error: 'A group can have up to ' + MAX_RULES + ' rules. Remove one to add this one.' };
        }
        own.push({ kind: starter.kind === 'dont' ? 'dont' : 'do', text: text, below: true, internal: false });
        return { ok: true, rules: own, error: '' };
    }

    return {
        MAX_BYTES: MAX_BYTES,
        MONO_DETAIL: MONO_DETAIL,
        MAX_RULES: MAX_RULES,
        ELEMENT_NAMES: ELEMENT_NAMES,
        logRows: logRows,
        logValue: logValue,
        humanWhen: humanWhen,
        monoCut: monoCut,
        inkShare: inkShare,
        monoSource: monoSource,
        canMakeMono: canMakeMono,
        starterPending: starterPending,
        rulesWithStarter: rulesWithStarter,
        MAX_SHRINK_TRIES: MAX_SHRINK_TRIES,
        MAX_COLORS: MAX_COLORS,
        RESETTABLE: RESETTABLE,
        VERSION_NAMES: VERSION_NAMES,
        E_SIZE: E_SIZE,
        paletteFromSwatches: paletteFromSwatches,
        setupOrder: setupOrder,
        setupDone: setupDone,
        setupDefaults: setupDefaults,
        dirty: dirty,
        setupHeadline: setupHeadline,
        sourceName: sourceName,
        parentSource: parentSource,
        resetText: resetText,
        markRemoveText: markRemoveText,
        finishMessage: finishMessage,
        markFileCheck: markFileCheck,
        shrinkScale: shrinkScale,
        printWarning: printWarning,
        startValue: startValue,
        hasOwn: hasOwn,
        isText: isText,
        joinAnd: joinAnd,
        levelWord: levelWord
    };
});

// =========================================================================
// The page (browser only)
// =========================================================================
(function (root) {
    'use strict';
    if (typeof window === 'undefined' || !root || !root.document) return;
    var doc = root.document;
    var P = root.ImpBrandPage;
    if (!P || typeof P !== 'object' || P.role !== 'manager' || P.audience === 'public') return;
    var E = root.ImpBrandEditCore;
    if (!E) return;

    var KEY_EDGE = 2000;          // "Remove the white background" works on a canvas up to 2000 px
    var MAX_MARKS = 6;
    var SETUP_LATER = 'imp.brand.setup.later.';
    var PLATFORM_KEYS = ['facebook', 'instagram', 'tiktok', 'x', 'youtube', 'discord', 'bluesky', 'threads'];
    var ROLE_NAMES = { primary: 'Primary', secondary: 'Secondary', accent: 'Accent' };
    var KIND_NAMES = { logo: 'Logo', wordmark: 'Name only (no picture)', icon: 'Icon', heraldry: 'Heraldry' };
    var CLEAR_SPACE = [['none', 'None'], ['small', 'Small (10% of the logo’s height)'], ['medium', 'Medium (20%)'], ['large', 'Large (33%)']];
    var MIN_PX = [32, 48, 64, 96, 128];
    var MIN_IN = [0.5, 0.75, 1, 1.5, 2];
    var TITLES = {
        short_name: 'Short name', palette: 'Colors', fill: 'Background color', font_title: 'Title font', font_body: 'Body font',
        font_note: 'Note about our fonts', primary_mark: 'Logos', taglines: 'Taglines', hashtags: 'Hashtags', handles: 'Accounts',
        website: 'Website', about: 'About', required_lines: 'Words every post must carry', voice: 'How we write', rules: 'Do and don’t'
    };

    var S = { brand: root.ImpBrand || null, own: P.own || {}, open: null, rootEl: null, status: null, seq: 0, starter: null, starterErr: null };

    // ---- small DOM helpers -------------------------------------------------

    function str(v) { return v === null || v === undefined ? '' : String(v); }
    function list(v) { return Array.isArray(v) ? v : []; }
    function hexOk(h) { var s = str(h).trim().toLowerCase(); return /^#[0-9a-f]{6}$/.test(s) ? s : ''; }
    function $(id) { return doc.getElementById(id); }
    function uid(p) { S.seq += 1; return 'imp-bed-' + p + '-' + S.seq; }

    function el(tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null && text !== '') n.textContent = String(text);
        return n;
    }
    function icon(cls) { var i = el('i', cls); i.setAttribute('aria-hidden', 'true'); return i; }
    function btn(label, cls, iconCls) {
        var b = el('button', 'imp-btn ' + (cls || 'imp-btn-secondary'));
        b.type = 'button';
        if (iconCls) b.appendChild(icon('fas ' + iconCls));
        b.appendChild(el('span', '', label));
        return b;
    }
    function field(labelText, control, hint) {
        var f = el('div', 'imp-field');
        if (!control.id) control.id = uid('f');
        var l = el('label', 'imp-label', labelText);
        l.htmlFor = control.id;
        f.appendChild(l);
        f.appendChild(control);
        if (hint) {
            var h = el('p', 'imp-hint', hint);
            h.id = control.id + '-hint';
            control.setAttribute('aria-describedby', h.id);
            f.appendChild(h);
        }
        return f;
    }
    function input(type, value, max, cls) {
        var i = el('input', cls || 'imp-input');
        i.type = type || 'text';
        i.value = str(value);
        if (max) i.maxLength = max;
        i.autocomplete = 'off';
        return i;
    }
    function textarea(value, max, rows) {
        var t = el('textarea', 'imp-textarea');
        t.value = str(value);
        if (max) t.maxLength = max;
        t.rows = rows || 3;
        return t;
    }
    function select(options, value) {
        var s = el('select', 'imp-input');
        options.forEach(function (o) {
            var op = el('option', '', o[1]);
            op.value = String(o[0]);
            s.appendChild(op);
        });
        s.value = String(value);
        return s;
    }
    function check(labelText, checked) {
        var l = el('label', 'imp-check');
        var c = el('input');
        c.type = 'checkbox';
        c.checked = !!checked;
        l.appendChild(c);
        l.appendChild(el('span', '', labelText));
        return { node: l, box: c };
    }

    function say(text) {
        var s = S.status || $('imp-brand-status');
        if (!s) return;
        s.textContent = '';
        setTimeout(function () { s.textContent = str(text); }, 30);
    }

    function api() { return root.ImpApi || null; }
    function post(action, fields) {
        var a = api();
        if (!a) return Promise.reject(new Error('Something went wrong. Please reload the page.'));
        var f = { scope: P.scope };
        Object.keys(fields || {}).forEach(function (k) { f[k] = fields[k]; });
        return a.post('ImpBrandAjax/' + action, f);
    }

    function shortName() {
        var sc = (S.brand && S.brand.scope) || {};
        return str(sc.shortName) || str(sc.name) || 'this group';
    }
    function isPark() { return E.levelWord(S.brand) === 'park'; }

    /** "Applies to" for guidance entries; parks have nothing below them, so they get no choice. */
    function appliesSelect(below) {
        return select([['0', shortName() + ' only'], ['1', shortName() + ' and everything below it']], below ? '1' : '0');
    }

    // ---- rendering -----------------------------------------------------------

    function draw() {
        var view = root.ImpBrandView;
        if (!view || !S.rootEl) return;
        var keep = S.open;
        if (keep && keep.node.parentNode) keep.node.parentNode.removeChild(keep.node);
        view.render(S.rootEl, S.brand, { audience: 'member', canEdit: true, onEdit: openEditor, page: P, status: S.status });
        if (keep) {
            var slot = slotFor(keep.element);
            var b = editBtn(keep.element);
            if (slot && b) {
                slot.appendChild(keep.node);
                keep.opener = b;
                b.setAttribute('aria-expanded', 'true');
            } else {
                S.open = null;
            }
        }
        placeStarters();
    }

    function slotFor(element) {
        var box = S.rootEl && S.rootEl.querySelector('[data-brand-el="' + element + '"]');
        return box ? box.querySelector('.imp-brand-edit-slot') : null;
    }
    function editBtn(element) {
        return S.rootEl ? S.rootEl.querySelector('[data-brand-edit="' + element + '"]') : null;
    }
    function focusEdit(element) {
        var b = editBtn(element);
        if (b) b.focus();
    }

    /** A write's reply -> the page's state, then one re-render. */
    function applyReply(reply, opts) {
        var o = opts || {};
        if (reply && reply.brand) { S.brand = reply.brand; root.ImpBrand = reply.brand; }
        if (reply && reply.own) S.own = reply.own;
        if (o.close !== false) closeEditor(true);
        draw();
        syncPublic();
        changes.stale();
        if (o.message) say(o.message);
        if (o.reopen) {
            var b = editBtn(o.reopen);
            if (b) openEditor(o.reopen, b);
        } else if (o.focus) {
            focusEdit(o.focus);
        }
    }

    // ---- editors ---------------------------------------------------------------

    function closeEditor(quiet) {
        var ed = S.open;
        if (!ed) return;
        S.open = null;
        if (typeof ed.destroy === 'function') ed.destroy();
        if (ed.node.parentNode) ed.node.parentNode.removeChild(ed.node);
        if (ed.opener) ed.opener.setAttribute('aria-expanded', 'false');
        if (!quiet && ed.opener && doc.body.contains(ed.opener)) ed.opener.focus();
    }

    function openEditor(element, opener) {
        if (S.open) {
            if (S.open.element === element) {
                if (!S.open.isDirty()) closeEditor(false);
                else { S.open.error('Save or cancel these changes first.'); S.open.focusFirst(); }
                return;
            }
            if (S.open.isDirty()) {
                S.open.error('Save or cancel these changes first.');
                S.open.focusFirst();
                return;
            }
            closeEditor(true);
        }
        var slot = slotFor(element);
        if (!slot) return;
        var ed = element === 'primary_mark' ? marksEditor() : valueEditor(element);
        if (!ed) return;
        ed.opener = opener || editBtn(element);
        if (ed.opener) {
            ed.opener.setAttribute('aria-expanded', 'true');
            if (!ed.node.id) ed.node.id = uid('ed');
            ed.opener.setAttribute('aria-controls', ed.node.id);
        }
        slot.appendChild(ed.node);
        S.open = ed;
        ed.focusFirst();
    }

    /**
     * The frame every value editor shares: a labelled form, its fields, an
     * error line, Save and Cancel, and the "Use {source}'s again" row.
     * spec {read(), focus(), validate?(v), canSave?: bool}
     */
    function frame(element, build) {
        var form = el('form', 'imp-brand-ed');
        form.noValidate = true;
        form.setAttribute('aria-label', 'Edit ' + (TITLES[element] || element).toLowerCase());
        var body = el('div', 'imp-brand-ed-body');
        var err = el('p', 'imp-brand-ed-error');
        err.setAttribute('role', 'alert');
        var actions = el('div', 'imp-brand-ed-actions');
        var save = btn('Save', 'imp-btn-save', 'fa-floppy-disk');
        save.type = 'submit';
        var cancel = btn('Cancel', 'imp-btn-secondary');
        var spec = build(body) || {};
        if (spec.canSave !== false) actions.appendChild(save);
        actions.appendChild(cancel);
        form.appendChild(body);
        form.appendChild(err);
        form.appendChild(actions);

        var ed = {
            element: element,
            node: form,
            opener: null,
            initial: null,
            read: spec.read || function () { return null; },
            error: function (m) { err.textContent = str(m); },
            focusFirst: function () {
                if (spec.focus) spec.focus();
                else {
                    var f = form.querySelector('input:not([disabled]), select, textarea, button');
                    if (f) f.focus();
                }
            },
            isDirty: function () { return spec.canSave !== false && E.dirty(ed.initial, ed.read()); }
        };
        ed.initial = clone(ed.read());
        if (spec.canSave !== false) root.ImpSave.watch(form, save, function () { return ed.isDirty(); });

        // "Use {source}'s again": only for a resettable element the group has set.
        var rt = E.hasOwn(element, S.own) ? E.resetText(element, S.own, S.brand) : null;
        if (rt) {
            var resetBtn = btn(rt.button, 'imp-btn-link imp-brand-ed-reset', 'fa-rotate-left');
            actions.appendChild(resetBtn);
            resetBtn.addEventListener('click', function () {
                confirmRow(form, actions, rt.text, rt.yes, rt.no, function (done) {
                    post('reset', { element: element }).then(function (r) {
                        applyReply(r, { message: 'Saved.', focus: element });
                    }, function (e) { done(); ed.error(e.message); });
                }, resetBtn);
            });
        }

        function busy(on) {
            root.ImpSave.saving(save, on);
            cancel.disabled = on;
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (save.disabled) return;
            ed.error('');
            var v = ed.read();
            var msg = spec.validate ? spec.validate(v) : '';
            if (msg) { ed.error(msg); return; }
            busy(true);
            var value = E.isText(element) ? str(v) : (v === null ? 'null' : v);
            post('save', { element: element, value: value }).then(function (r) {
                return root.ImpSave.done(save, (TITLES[element] || element) + ' saved').then(function () { applyReply(r, { focus: element }); });
            }, function (e2) {
                busy(false);
                ed.error(e2.message);
            });
        });
        cancel.addEventListener('click', function () { closeEditor(false); });
        form.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            e.preventDefault();
            if (ed.isDirty()) { ed.error('Save or cancel these changes first.'); cancel.focus(); }
            else closeEditor(false);
        });
        return ed;
    }

    function clone(v) { return v === undefined ? undefined : JSON.parse(JSON.stringify(v)); }

    /**
     * An in-page confirm row under `after`: the text, [yes] [no]. yes(done)
     * runs the action; done() puts the row back if it fails. No native dialog.
     */
    function confirmRow(host, after, text, yesLabel, noLabel, yes, returnFocus) {
        var old = host.querySelector(':scope > .imp-brand-confirm');
        if (old) old.parentNode.removeChild(old);
        var row = el('div', 'imp-brand-confirm');
        row.setAttribute('role', 'group');
        var p = el('p', 'imp-brand-confirm-text', text);
        p.id = uid('cf');
        row.setAttribute('aria-labelledby', p.id);
        var y = btn(yesLabel, 'imp-btn-danger');
        var n = btn(noLabel, 'imp-btn-secondary');
        var acts = el('div', 'imp-brand-ed-actions');
        acts.appendChild(y);
        acts.appendChild(n);
        row.appendChild(p);
        row.appendChild(acts);
        if (after && after.parentNode === host) host.insertBefore(row, after.nextSibling);
        else host.appendChild(row);
        y.addEventListener('click', function () {
            y.disabled = true;
            n.disabled = true;
            yes(function () { y.disabled = false; n.disabled = false; });
        });
        n.addEventListener('click', function () {
            if (row.parentNode) row.parentNode.removeChild(row);
            if (returnFocus) returnFocus.focus();
        });
        y.focus();
        return row;
    }

    /**
     * A list of editable rows: [{node, read(), focus()}] made by make(item),
     * an "Add" button up to max, and a remove button per row. Removing a row
     * only changes the editor; nothing is saved until Save.
     */
    function rowList(host, items, max, addLabel, make, blank) {
        var wrap = el('div', 'imp-brand-rows');
        var rows = [];
        var add = btn(addLabel, 'imp-btn-secondary imp-brand-add', 'fa-plus');
        function sync() {
            add.disabled = rows.length >= max;
            add.hidden = rows.length >= max;
        }
        function addRow(item, focus) {
            var r = make(item);
            var line = el('div', 'imp-brand-row');
            line.appendChild(r.node);
            var rm = el('button', 'imp-btn imp-btn-secondary imp-brand-row-rm');
            rm.type = 'button';
            rm.setAttribute('aria-label', 'Remove this row');
            rm.setAttribute('data-tip', 'Remove this row');
            rm.appendChild(icon('fas fa-xmark'));
            line.appendChild(rm);
            var entry = { line: line, r: r };
            rm.addEventListener('click', function () {
                var i = rows.indexOf(entry);
                rows.splice(i, 1);
                wrap.removeChild(line);
                sync();
                var next = rows[i] || rows[i - 1];
                if (next) next.r.focus(); else add.focus();
            });
            rows.push(entry);
            wrap.appendChild(line);
            sync();
            if (focus) r.focus();
        }
        list(items).forEach(function (it) { addRow(it, false); });
        add.addEventListener('click', function () { if (rows.length < max) addRow(blank(), true); });
        host.appendChild(wrap);
        host.appendChild(add);
        sync();
        return {
            read: function () { return rows.map(function (e) { return e.r.read(); }); },
            focus: function () { if (rows[0]) rows[0].r.focus(); else add.focus(); }
        };
    }

    // ---- one editor per element ------------------------------------------------

    function valueEditor(element) {
        var start = E.startValue(element, S.own, S.brand);
        switch (element) {
            case 'short_name':
                return frame(element, function (body) {
                    var i = input('text', start, 30);
                    body.appendChild(field('Short name', i, 'For tight spaces, like a nickname or initials. Up to 30 characters.'));
                    return { read: function () { return i.value.trim(); }, focus: function () { i.focus(); } };
                });
            case 'website':
                return frame(element, function (body) {
                    var i = input('url', start, 255);
                    i.placeholder = 'https://';
                    body.appendChild(field('Website', i, 'Your own site only. It must start with https://'));
                    return {
                        read: function () { return i.value.trim(); },
                        focus: function () { i.focus(); },
                        validate: function (v) { return v && !/^https:\/\/\S+$/i.test(v) ? 'Links must start with https://' : ''; }
                    };
                });
            case 'font_note':
                return frame(element, function (body) {
                    var t = textarea(start, 200, 2);
                    body.appendChild(field('Note about our fonts', t, 'For your real font when it isn’t listed, like “We use Trajan on banners; Cinzel is the closest here.”'));
                    return { read: function () { return t.value.trim(); }, focus: function () { t.focus(); } };
                });
            case 'font_title':
            case 'font_body':
                return frame(element, function (body) { return fontPicker(body, element, start); });
            case 'palette':
                return frame(element, function (body) { return paletteEditor(body, start); });
            case 'fill':
                return fillEditor(start);
            case 'taglines':
                return frame(element, function (body) {
                    body.appendChild(el('p', 'imp-hint', 'Up to 3 short lines, 80 characters each.'));
                    var rl = rowList(body, start, 3, 'Add a tagline', function (t) {
                        var i = input('text', t, 80);
                        i.setAttribute('aria-label', 'Tagline');
                        return { node: i, read: function () { return i.value.trim(); }, focus: function () { i.focus(); } };
                    }, function () { return ''; });
                    return { read: function () { return rl.read().filter(Boolean); }, focus: rl.focus };
                });
            case 'hashtags':
                return frame(element, function (body) { return hashtagEditor(body, start); });
            case 'handles':
                return frame(element, function (body) { return handlesEditor(body, start); });
            case 'about':
                return frame(element, function (body) { return aboutEditor(body, start); });
            case 'required_lines':
                return frame(element, function (body) {
                    body.appendChild(el('p', 'imp-hint', 'Lines every post or flyer must carry. Up to 3, 160 characters each.'));
                    var rl = rowList(body, start, 3, 'Add a required line', function (l) {
                        var box = el('div', 'imp-brand-row-fields');
                        var i = input('text', l.text, 160);
                        i.setAttribute('aria-label', 'Required line');
                        box.appendChild(i);
                        var ap = isPark() ? null : appliesSelect(l.below);
                        if (ap) { ap.setAttribute('aria-label', 'Applies to'); box.appendChild(ap); }
                        return {
                            node: box,
                            read: function () { return { text: i.value.trim(), below: ap ? ap.value === '1' : l.below !== false }; },
                            focus: function () { i.focus(); }
                        };
                    }, function () { return { text: '', below: true }; });
                    return { read: function () { return rl.read().filter(function (l) { return l.text; }); }, focus: rl.focus };
                });
            case 'voice':
                return frame(element, function (body) { return voiceEditor(body, start); });
            case 'rules':
                return frame(element, function (body) { return rulesEditor(body, start); });
        }
        return null;
    }

    // Colors -----------------------------------------------------------------

    function paletteEditor(body, start) {
        body.appendChild(el('p', 'imp-hint', 'One to 6 colors. Make one of them Primary, your main color; banners and posts start from it.'));
        var roleSelects = [];
        var rl = rowList(body, start.length ? start : [{ name: 'Navy', hex: '#14285a', role: 'primary', print: '' }], 6, 'Add color', function (c) {
            var box = el('div', 'imp-brand-row-fields imp-brand-color-row');
            var picker = el('input', 'imp-brand-color-pick');
            picker.type = 'color';
            picker.value = hexOk(c.hex) || '#14285a';
            picker.setAttribute('aria-label', 'Pick the color');
            var hex = input('text', (hexOk(c.hex) || '#14285a').toUpperCase(), 7);
            hex.setAttribute('aria-label', 'Color code');
            hex.spellcheck = false;
            var name = input('text', c.name, 30);
            name.setAttribute('aria-label', 'Color name');
            name.placeholder = 'Name';
            var role = select([['primary', 'Primary'], ['secondary', 'Secondary'], ['accent', 'Accent']], c.role || 'accent');
            role.setAttribute('aria-label', 'Role');
            var print = input('text', c.print, 60);
            print.setAttribute('aria-label', 'Pantone number, for a print shop (optional)');
            print.placeholder = 'Pantone (optional)';
            var facts = el('p', 'imp-brand-color-facts');
            function readout() {
                var h = hexOk(hex.value) || hexOk('#' + hex.value.replace(/^#/, ''));
                var core = root.ImpBrandCore;
                if (!h || !core) { facts.textContent = h ? '' : 'Use six letters or numbers, like #5E2D79.'; return; }
                var f = core.colorFacts(h);
                facts.textContent = 'Words on it: ' + (f.text === '#ffffff' ? 'white' : 'black') + '.'
                    + (f.hard ? ' Hard to read words on this color. Use it for accents, not banners.' : '');
            }
            picker.addEventListener('input', function () { hex.value = picker.value.toUpperCase(); readout(); });
            hex.addEventListener('input', function () {
                var h = hexOk(hex.value) || hexOk('#' + hex.value.replace(/^#/, ''));
                if (h) picker.value = h;
                readout();
            });
            role.addEventListener('change', function () {
                // One Primary and at most one Secondary: the colour that had the role becomes an Accent.
                if (role.value === 'primary' || role.value === 'secondary') {
                    roleSelects.forEach(function (s) { if (s !== role && s.value === role.value) s.value = 'accent'; });
                }
            });
            roleSelects.push(role);
            var top = el('div', 'imp-brand-color-top');
            top.appendChild(picker);
            top.appendChild(hex);
            top.appendChild(name);
            box.appendChild(top);
            var bottom = el('div', 'imp-brand-color-bottom');
            bottom.appendChild(role);
            bottom.appendChild(print);
            box.appendChild(bottom);
            box.appendChild(facts);
            readout();
            var key = str(c.key);
            return {
                node: box,
                read: function () {
                    var h = hexOk(hex.value) || hexOk('#' + hex.value.replace(/^#/, '')) || hex.value.trim();
                    var out = { name: name.value.trim(), hex: h, role: role.value, print: print.value.trim() };
                    if (key) out.key = key;
                    return out;
                },
                focus: function () { name.focus(); }
            };
        }, function () { return { name: '', hex: '#3a6db5', role: 'accent', print: '' }; });
        return {
            read: rl.read,
            focus: rl.focus,
            validate: function (v) {
                if (!v.length) return 'Add at least one color, or use the inherited colors again.';
                if (v.length > 6) return 'A palette can have up to 6 colors.';
                if (v.filter(function (c) { return c.role === 'primary'; }).length !== 1) return 'Choose one Primary (main) color.';
                if (v.filter(function (c) { return c.role === 'secondary'; }).length > 1) return 'Only one color can be Secondary.';
                for (var i = 0; i < v.length; i++) {
                    if (!hexOk(v[i].hex)) return 'That isn’t a color code. Use six letters or numbers, like #5E2D79.';
                    if (!v[i].name || v[i].name.length > 30) return 'Give each color a name (30 characters or fewer).';
                }
                return '';
            }
        };
    }

    function fillEditor(start) {
        var own = list(S.own.palette);
        return frame('fill', function (body) {
            if (!own.length) {
                body.appendChild(el('p', 'imp-brand-ed-note', 'Add your colors first. The fill uses your own colors.'));
                return { canSave: false, read: function () { return null; } };
            }
            var opts = own.map(function (c) { return [c.key, str(c.name) || str(c.hex).toUpperCase()]; });
            var hexBy = {};
            own.forEach(function (c) { hexBy[c.key] = hexOk(c.hex); });
            var mode = select([['solid', 'Solid'], ['tone', 'Tones of one color'], ['custom', 'Two colors']], start.mode || 'solid');
            var c1 = select(opts, start.c1 || own[0].key);
            var c2 = select(opts, start.c2 || (own[1] ? own[1].key : own[0].key));
            var dir = select([['across', 'Across'], ['diagonal', 'Diagonal']], start.dir || 'across');
            var prev = el('div', 'imp-brand-fill-preview imp-brand-ed-fill');
            prev.setAttribute('aria-hidden', 'true');
            body.appendChild(field('Fill', mode));
            body.appendChild(field('Color', c1));
            var f2 = field('Second color', c2);
            var f3 = field('Direction', dir);
            body.appendChild(f2);
            body.appendChild(f3);
            body.appendChild(prev);
            function update() {
                var two = mode.value === 'custom';
                f2.hidden = !two;
                f3.hidden = !two;
                var a = hexBy[c1.value], b = hexBy[c2.value];
                var core = root.ImpCore;
                if (mode.value === 'tone' && core && typeof core.toneStops === 'function' && a) {
                    var st = core.toneStops(a).map(hexOk).filter(Boolean);
                    prev.style.background = st.length > 1 ? 'linear-gradient(90deg, ' + st.join(', ') + ')' : a;
                } else if (two && a && b) {
                    prev.style.background = 'linear-gradient(' + (dir.value === 'diagonal' ? 135 : 90) + 'deg, ' + a + ', ' + b + ')';
                } else if (a) {
                    prev.style.background = a;
                }
            }
            [mode, c1, c2, dir].forEach(function (s) { s.addEventListener('change', update); });
            update();
            return {
                read: function () {
                    var two = mode.value === 'custom';
                    return { mode: mode.value, c1: c1.value, c2: two ? c2.value : '', dir: two ? dir.value : 'across' };
                },
                focus: function () { mode.focus(); },
                validate: function (v) { return v.mode === 'custom' && v.c1 === v.c2 ? 'Pick two different colors.' : ''; }
            };
        });
    }

    // Fonts --------------------------------------------------------------------

    function brandableFonts() {
        var core = root.ImpBrandCore;
        var fonts = core ? list(core.FONTS) : [];
        return fonts.filter(function (f) { return f && f.brandable !== false && !f.google; });
    }

    function applyFont(node, key) {
        var u = root.ImpBrandUi;
        if (!u || typeof u.loadFont !== 'function') return;
        u.loadFont(key, P.fontsUrl || '').then(function (family) {
            node.style.fontFamily = '"' + str(family).replace(/"/g, '') + '", "Open Sans", sans-serif';
        });
    }

    /** A radio list of faces with live samples. keys: the faces to list first; more: the rest behind "More fonts". */
    function fontOptions(host, name, value, sampleFor, keys) {
        var all = brandableFonts();
        var groups = (root.ImpBrandCore && list(root.ImpBrandCore.FONT_GROUPS)) || [];
        var radios = [];
        var fs = el('fieldset', 'imp-brand-fonts');
        var legend = el('legend', 'rp-sr-only', 'Choose a font');
        fs.appendChild(legend);
        function option(f, parent) {
            var l = el('label', 'imp-brand-font-opt');
            var r = el('input');
            r.type = 'radio';
            r.name = name;
            r.value = f.key;
            r.checked = f.key === value;
            radios.push(r);
            var s = el('span', 'imp-brand-font-opt-sample', sampleFor(f));
            s.setAttribute('aria-hidden', 'true');
            var meta = el('span', 'imp-brand-font-opt-meta');
            meta.appendChild(el('span', 'imp-brand-font-opt-name', f.label));
            meta.appendChild(el('span', 'imp-brand-font-opt-src', f.source === 'ork' ? 'Ships with the ORK only' : 'Free to download'));
            l.appendChild(r);
            l.appendChild(s);
            l.appendChild(meta);
            parent.appendChild(l);
            applyFont(s, f.key);
        }
        if (keys) {
            var first = el('div', 'imp-brand-font-list');
            keys.forEach(function (k) { var f = all.filter(function (x) { return x.key === k; })[0]; if (f) option(f, first); });
            fs.appendChild(first);
            var rest = all.filter(function (f) { return keys.indexOf(f.key) === -1; });
            if (rest.length) {
                var more = btn('More fonts', 'imp-btn-link imp-brand-more', 'fa-chevron-down');
                more.setAttribute('aria-expanded', 'false');
                var restBox = el('div', 'imp-brand-font-list');
                restBox.hidden = true;
                rest.forEach(function (f) { option(f, restBox); });
                more.addEventListener('click', function () {
                    restBox.hidden = !restBox.hidden;
                    more.setAttribute('aria-expanded', restBox.hidden ? 'false' : 'true');
                    more.lastChild.textContent = restBox.hidden ? 'More fonts' : 'Fewer fonts';
                });
                if (rest.some(function (f) { return f.key === value; })) {
                    restBox.hidden = false;
                    more.setAttribute('aria-expanded', 'true');
                    more.lastChild.textContent = 'Fewer fonts';
                }
                fs.appendChild(more);
                fs.appendChild(restBox);
            }
        } else {
            var any = false;
            groups.forEach(function (g) {
                var inG = all.filter(function (f) { return f.group === g.key; });
                if (!inG.length) return;
                any = true;
                fs.appendChild(el('p', 'imp-brand-font-group', g.label));
                var box = el('div', 'imp-brand-font-list');
                inG.forEach(function (f) { option(f, box); });
                fs.appendChild(box);
            });
            if (!any) {
                var box2 = el('div', 'imp-brand-font-list');
                all.forEach(function (f) { option(f, box2); });
                fs.appendChild(box2);
            }
        }
        if (!radios.some(function (r) { return r.checked; }) && radios[0]) radios[0].checked = true;
        host.appendChild(fs);
        return {
            read: function () { var r = radios.filter(function (x) { return x.checked; })[0]; return r ? r.value : ''; },
            focus: function () { var r = radios.filter(function (x) { return x.checked; })[0] || radios[0]; if (r) r.focus(); }
        };
    }

    function wordmarkText() {
        var sc = (S.brand && S.brand.scope) || {};
        return (str(sc.rank) ? sc.rank + ' ' : '') + (str(sc.name) || str(sc.fullName) || 'Our group');
    }

    function fontPicker(body, element, value) {
        var title = element === 'font_title';
        body.appendChild(el('p', 'imp-hint', title
            ? 'Titles, names and banners. Shown in your group’s name.'
            : 'Longer text: About text, captions and flyers.'));
        return fontOptions(body, uid('font'), value, function () {
            return title ? wordmarkText() : 'Foam fighting, crafts and community, every week.';
        }, null);
    }

    // Words --------------------------------------------------------------------

    function hashtagEditor(body, start) {
        body.appendChild(el('p', 'imp-hint', 'Up to 10. Letters, numbers and underscores only. Required ones go on every post.'));
        var rl = rowList(body, start, 10, 'Add a hashtag', function (h) {
            var box = el('div', 'imp-brand-row-fields');
            var wrap = el('div', 'imp-brand-hash');
            wrap.appendChild(el('span', 'imp-brand-hash-sign', '#'));
            var i = input('text', h.tag, 61);
            i.setAttribute('aria-label', 'Hashtag');
            i.spellcheck = false;
            wrap.appendChild(i);
            box.appendChild(wrap);
            var req = select([['1', 'Required'], ['0', 'Suggested']], h.required ? '1' : '0');
            req.setAttribute('aria-label', 'Required or suggested');
            box.appendChild(req);
            var ap = isPark() ? null : appliesSelect(h.below !== false);
            if (ap) { ap.setAttribute('aria-label', 'Applies to'); box.appendChild(ap); }
            return {
                node: box,
                read: function () {
                    return { tag: i.value.trim().replace(/^#/, ''), required: req.value === '1', below: ap ? ap.value === '1' : h.below !== false };
                },
                focus: function () { i.focus(); }
            };
        }, function () { return { tag: '', required: false, below: true }; });
        return {
            read: function () { return rl.read().filter(function (h) { return h.tag; }); },
            focus: rl.focus,
            validate: function (v) {
                var core = root.ImpBrandCore, seen = {};
                for (var i = 0; i < v.length; i++) {
                    var c = core ? core.hashtagClean(v[i].tag) : { ok: true, tag: v[i].tag };
                    if (!c.ok) return c.error || 'Hashtags use letters, numbers and underscores only, with no spaces.';
                    var k = c.tag.toLowerCase();
                    if (seen[k]) return 'You already have #' + c.tag + '.';
                    seen[k] = true;
                }
                return '';
            }
        };
    }

    function platformOptions() {
        var core = root.ImpBrandCore;
        var rows = core ? list(core.PLATFORMS) : [];
        return PLATFORM_KEYS.map(function (k) {
            var r = rows.filter(function (p) { return p.key === k; })[0];
            return [k, r ? r.label : k];
        });
    }

    function handlesEditor(body, start) {
        body.appendChild(el('p', 'imp-hint', 'One account for each site or app. Leave the link empty and the usual one is used.'));
        var rl = rowList(body, start, PLATFORM_KEYS.length, 'Add an account', function (h) {
            var box = el('div', 'imp-brand-row-fields');
            var pl = select(platformOptions(), h.platform || 'instagram');
            pl.setAttribute('aria-label', 'Platform');
            var hd = input('text', h.handle, 61);
            hd.setAttribute('aria-label', 'Handle');
            hd.placeholder = 'Handle, without @';
            hd.spellcheck = false;
            var url = input('url', h.url, 255);
            url.setAttribute('aria-label', 'Link (optional)');
            url.placeholder = 'https:// (optional)';
            box.appendChild(pl);
            box.appendChild(hd);
            box.appendChild(url);
            return {
                node: box,
                read: function () { return { platform: pl.value, handle: hd.value.trim().replace(/^@/, ''), url: url.value.trim() }; },
                focus: function () { hd.focus(); }
            };
        }, function () { return { platform: '', handle: '', url: '' }; });
        return {
            read: function () { return rl.read().filter(function (h) { return h.handle || h.url; }); },
            focus: rl.focus,
            validate: function (v) {
                var seen = {};
                for (var i = 0; i < v.length; i++) {
                    if (seen[v[i].platform]) return 'One account for each site or app.';
                    seen[v[i].platform] = true;
                    if (v[i].url && !/^https:\/\/\S+$/i.test(v[i].url)) return 'Links must start with https://';
                }
                return '';
            }
        };
    }

    function aboutEditor(body, start) {
        var one = input('text', start.one, 200);
        var sh = textarea(start.short, 300, 3);
        var lg = textarea(start.long, 1200, 6);
        var draft = P.aboutDraft;
        if (draft && str(draft.base) && !start.short && !start.long) {
            var box = el('div', 'imp-brand-draft');
            box.appendChild(el('p', 'imp-brand-draft-h', 'A draft from your park’s ORK details'));
            var txt = el('p', 'imp-brand-draft-text', draft.base);
            box.appendChild(txt);
            var loaner = check('Loaner gear is available', false);
            loaner.box.addEventListener('change', function () {
                txt.textContent = str(draft.base) + (loaner.box.checked ? str(draft.loaner) : '');
            });
            box.appendChild(loaner.node);
            var use = btn('Use this draft', 'imp-btn-secondary', 'fa-pen-to-square');
            use.addEventListener('click', function () {
                // Fills the editor only; nothing is saved until Save.
                sh.value = (str(draft.base) + (loaner.box.checked ? str(draft.loaner) : '')).slice(0, 300);
                sh.focus();
                say('The draft is in the short About. Edit it, then Save.');
            });
            box.appendChild(use);
            body.appendChild(box);
        }
        body.appendChild(field('One line', one, 'A single sentence, for bios and small print. Up to 200 characters.'));
        body.appendChild(field('Short', sh, 'Two or three sentences. Up to 300 characters.'));
        body.appendChild(field('Long', lg, 'For press and the web. Up to 1,200 characters.'));
        return {
            read: function () { return { one: one.value.trim(), short: sh.value.trim(), long: lg.value.trim() }; },
            focus: function () { one.focus(); }
        };
    }

    // Voice --------------------------------------------------------------------

    function voiceEditor(body, start) {
        var words = el('fieldset', 'imp-brand-voice-ed');
        words.appendChild(el('legend', 'imp-label', 'Words that describe it, like friendly or bold (up to 5)'));
        var inputs = [];
        for (var i = 0; i < 5; i++) {
            var w = input('text', start.words[i] || '', 20);
            w.setAttribute('aria-label', 'Voice word ' + (i + 1));
            inputs.push(w);
            words.appendChild(w);
        }
        body.appendChild(words);
        var note = textarea(start.note, 600, 4);
        body.appendChild(field('In a sentence or two', note, 'A short paragraph. Up to 600 characters.'));
        var internal = check('Internal: hidden from the public page and the brand sheet', start.internal);
        body.appendChild(internal.node);
        var ap = isPark() ? null : appliesSelect(start.below);
        if (ap) body.appendChild(field('Applies to', ap));
        return {
            read: function () {
                return {
                    words: inputs.map(function (x) { return x.value.trim(); }).filter(Boolean),
                    note: note.value.trim(),
                    internal: internal.box.checked,
                    below: ap ? ap.value === '1' : !!start.below
                };
            },
            focus: function () { inputs[0].focus(); }
        };
    }

    function rulesEditor(body, start) {
        body.appendChild(el('p', 'imp-hint', 'Up to 12 rules, 200 characters each.'));
        var rl = rowList(body, start, 12, 'Add a rule', function (r) {
            var box = el('div', 'imp-brand-row-fields');
            var kind = select([['do', 'Do'], ['dont', 'Don’t']], r.kind === 'dont' ? 'dont' : 'do');
            kind.setAttribute('aria-label', 'Do or don’t');
            var t = input('text', r.text, 200);
            t.setAttribute('aria-label', 'Rule');
            box.appendChild(kind);
            box.appendChild(t);
            var internal = check('Internal', r.internal);
            internal.node.setAttribute('data-tip', 'Internal: hidden from the public page and the brand sheet');
            box.appendChild(internal.node);
            var ap = isPark() ? null : appliesSelect(r.below !== false);
            if (ap) { ap.setAttribute('aria-label', 'Applies to'); box.appendChild(ap); }
            return {
                node: box,
                read: function () {
                    return { kind: kind.value, text: t.value.trim(), below: ap ? ap.value === '1' : r.below !== false, internal: internal.box.checked };
                },
                focus: function () { t.focus(); }
            };
        }, function () { return { kind: 'do', text: '', below: true, internal: false }; });
        return { read: function () { return rl.read().filter(function (r) { return r.text; }); }, focus: rl.focus };
    }

    // ---- marks (B-M5) ------------------------------------------------------------

    function ownMarks() { return list(S.own.marks); }
    function uploads() { return ownMarks().filter(function (m) { return m.source === 'upload'; }); }

    /** The linked ORK heraldry as the brand shows it (for its picture). */
    function orkBrandMark() {
        return list(S.brand && S.brand.marks).filter(function (m) { return m && m.linked && str(m.from) === str(P.scope); })[0] || null;
    }

    /** Rows for the marks editor: the ORK heraldry first (when on file), then uploads. */
    function markRows() {
        var rows = [];
        var orkRow = ownMarks().filter(function (m) { return m.source === 'ork'; })[0] || null;
        var orkView = orkBrandMark();
        if (S.own.hasOrkHeraldry || orkRow) {
            var v = (orkRow && orkRow.versions) || {};
            rows.push({
                id: -1, ork: true, name: (orkView && str(orkView.name)) || 'Our heraldry', kind: 'heraldry',
                clearSpace: orkRow ? orkRow.clearSpace : 'small', minPx: orkRow ? orkRow.minPx : 64, minIn: orkRow ? orkRow.minIn : 0.75,
                blazon: orkRow ? str(orkRow.blazon) : '', internal: false,
                versions: { full: orkView && orkView.versions ? orkView.versions.full : null, dark: v.dark || null, mono: v.mono || null }
            });
        }
        uploads().forEach(function (m) {
            rows.push({
                id: +m.id, ork: false, name: str(m.name), kind: str(m.kind) || 'logo', clearSpace: str(m.clearSpace) || 'small',
                minPx: +m.minPx || 64, minIn: +m.minIn || 0.75, blazon: str(m.blazon), internal: !!m.internal, versions: m.versions || {}
            });
        });
        return rows;
    }

    function isPrimary(row) {
        var p = (S.own && S.own.primary) || {};
        if (row.ork) return p.kind === 'ork';
        return p.kind === 'mark' && +p.id === row.id;
    }

    function marksEditor() {
        var node = el('div', 'imp-brand-ed imp-brand-marks-ed');
        node.setAttribute('role', 'group');
        node.setAttribute('aria-label', 'Edit logos');
        var err = el('p', 'imp-brand-ed-error');
        err.setAttribute('role', 'alert');
        var openPart = null;   // the settings form or upload frame that is open, with its own dirty probe

        var ed = {
            element: 'primary_mark',
            node: node,
            opener: null,
            error: function (m) { err.textContent = str(m); },
            focusFirst: function () { var f = node.querySelector('button, input, select'); if (f) f.focus(); },
            isDirty: function () { return !!(openPart && openPart.isDirty()); },
            destroy: function () { if (openPart && openPart.destroy) openPart.destroy(); }
        };

        var p = (S.own && S.own.primary) || {};
        var lead = el('p', 'imp-hint');
        if (p.kind === 'auto' || !p.kind) {
            var first = list(S.brand && S.brand.marks)[0];
            lead.textContent = 'The main logo is picked automatically' + (first ? ': ' + str(first.name) + ' is used now.' : '.')
                // The choice needs a logo of your own; the empty list below says to add one.
                + (list(S.own && S.own.marks).length ? ' To choose it yourself, tap “Make it the main logo”.' : '');
        } else {
            lead.textContent = 'Use the main logo unless a layout needs another.';
        }
        node.appendChild(lead);

        var rowsBox = el('div', 'imp-brand-mark-rows');
        node.appendChild(rowsBox);
        var rows = markRows();
        if (!rows.length) rowsBox.appendChild(el('p', 'imp-brand-ed-note', 'No logos of your own yet. Add your logo or heraldry below.'));

        function busyAll(on) {
            Array.prototype.forEach.call(node.querySelectorAll('button'), function (b) { b.disabled = on; });
        }

        function act(promise, msg) {
            busyAll(true);
            err.textContent = '';
            return promise.then(function (r) {
                openPart = null;
                applyReply(r, { message: msg, reopen: 'primary_mark' });
            }, function (e) {
                busyAll(false);
                err.textContent = e.message;
            });
        }

        rows.forEach(function (m) {
            var card = el('div', 'imp-brand-mark-ed' + (isPrimary(m) ? ' is-primary' : ''));
            var head = el('div', 'imp-brand-mark-ed-head');
            var thumb = el('div', 'imp-brand-mark-ed-thumb');
            var f = m.versions.full || m.versions.dark || m.versions.mono;
            if (f && (f.thumb || f.url)) {
                var img = el('img');
                img.src = str(f.thumb || f.url);
                img.alt = '';
                thumb.appendChild(img);
            }
            head.appendChild(thumb);
            var meta = el('div', 'imp-brand-mark-ed-meta');
            meta.appendChild(el('p', 'imp-brand-mark-ed-name', m.name || 'Mark'));
            var tags = [KIND_NAMES[m.kind] || 'Mark'];
            if (isPrimary(m)) tags.unshift('Main logo');
            if (m.internal) tags.push('Internal');
            meta.appendChild(el('p', 'imp-brand-mark-ed-tags', tags.join(' · ')));
            var vers = ['full', 'dark', 'mono'].filter(function (v) { return m.versions[v]; }).map(function (v) { return E.VERSION_NAMES[v]; });
            meta.appendChild(el('p', 'imp-hint', vers.length ? 'Versions: ' + vers.join(', ') : 'No image yet.'));
            head.appendChild(meta);
            card.appendChild(head);

            var acts = el('div', 'imp-brand-ed-actions');
            if (!isPrimary(m) && !m.internal) {
                var mk = btn('Make it the main logo', 'imp-btn-secondary', 'fa-star');
                mk.addEventListener('click', function () {
                    act(post('save', { element: 'primary_mark', value: m.ork ? { kind: 'ork', id: 0 } : { kind: 'mark', id: m.id } }),
                        m.name + ' is now the main logo.');
                });
                acts.appendChild(mk);
            }
            var set = btn('Settings', 'imp-btn-secondary', 'fa-sliders');
            set.setAttribute('aria-expanded', 'false');
            acts.appendChild(set);
            ['dark', 'mono'].forEach(function (v) {
                var has = !!m.versions[v];
                var up = btn((has ? 'Replace ' : 'Add ') + (v === 'dark' ? '“for dark grounds”' : '“one color”'), 'imp-btn-secondary', 'fa-upload');
                up.addEventListener('click', function () { openUpload(card, up, m.id, v, m.name); });
                acts.appendChild(up);
                if (v === 'mono' && !has && E.canMakeMono(m)) {
                    var mk1 = btn('Make a one-color version', 'imp-btn-secondary', 'fa-circle-half-stroke');
                    mk1.setAttribute('data-tip', 'Black only, for photocopies and one-ink printing');
                    mk1.setAttribute('aria-expanded', 'false');
                    mk1.addEventListener('click', function () { openMono(card, mk1, m); });
                    acts.appendChild(mk1);
                }
                if (has) {
                    var rmv = btn('Remove ' + (v === 'dark' ? '“for dark grounds”' : '“one color”'), 'imp-btn-danger-quiet', 'fa-trash');
                    rmv.addEventListener('click', function () {
                        confirmRow(card, acts, E.markRemoveText(m, v), 'Remove it', 'Keep it', function (done) {
                            act(post('markremove', { mark_id: m.id, version: v }), 'Removed the version.').then(null, done);
                        }, rmv);
                    });
                    acts.appendChild(rmv);
                }
            });
            if (!m.ork) {
                var rm = btn('Remove logo', 'imp-btn-danger-quiet', 'fa-trash');
                rm.addEventListener('click', function () {
                    confirmRow(card, acts, E.markRemoveText(m, ''), 'Remove ' + (m.name || 'mark'), 'Keep it', function (done) {
                        act(post('markremove', { mark_id: m.id }), 'Removed ' + (m.name || 'the logo') + '.').then(null, done);
                    }, rm);
                });
                acts.appendChild(rm);
            }
            card.appendChild(acts);
            set.addEventListener('click', function () { toggleSettings(card, set, m); });
            rowsBox.appendChild(card);
        });

        function closePart() {
            if (!openPart) return;
            if (openPart.destroy) openPart.destroy();
            if (openPart.node.parentNode) openPart.node.parentNode.removeChild(openPart.node);
            if (openPart.toggle) openPart.toggle.setAttribute('aria-expanded', 'false');
            openPart = null;
        }

        function guardPart() {
            if (openPart && openPart.isDirty()) {
                err.textContent = 'Finish or cancel the open form first.';
                var f = openPart.node.querySelector('input, select, button');
                if (f) f.focus();
                return false;
            }
            closePart();
            return true;
        }

        function toggleSettings(card, toggle, m) {
            if (openPart && openPart.toggle === toggle) { if (!openPart.isDirty()) { closePart(); toggle.focus(); } return; }
            if (!guardPart()) return;
            var form = el('form', 'imp-brand-mark-set');
            form.noValidate = true;
            var name = input('text', m.name, 40);
            var kind = select([['logo', 'Logo'], ['wordmark', 'Name only (no picture)'], ['icon', 'Icon'], ['heraldry', 'Heraldry']], m.kind);
            var cs = select(CLEAR_SPACE, m.clearSpace || 'small');
            var px = select(MIN_PX.map(function (v) { return [v, v + ' px']; }), m.minPx || 64);
            var inch = select(MIN_IN.map(function (v) { return [v, v + ' in']; }), m.minIn || 0.75);
            var blazon = textarea(m.blazon, 500, 3);
            var internal = check('Internal: hidden from the public page and the brand sheet', m.internal);
            if (!m.ork) {
                form.appendChild(field('Name', name));
                form.appendChild(field('Kind', kind));
            }
            form.appendChild(field('Empty space around it', cs, 'How much room to leave around the logo, so nothing crowds it.'));
            var sizes = el('div', 'imp-brand-mark-sizes');
            sizes.appendChild(field('Smallest on screen', px));
            sizes.appendChild(field('Smallest in print', inch));
            form.appendChild(sizes);
            var bf = field('Blazon', blazon, 'The heraldic description. Up to 500 characters.');
            form.appendChild(bf);
            function syncKind() { bf.hidden = !(m.ork || kind.value === 'heraldry'); }
            kind.addEventListener('change', syncKind);
            syncKind();
            if (!m.ork) form.appendChild(internal.node);
            var ferr = el('p', 'imp-brand-ed-error');
            ferr.setAttribute('role', 'alert');
            form.appendChild(ferr);
            var acts = el('div', 'imp-brand-ed-actions');
            var save = btn('Save settings', 'imp-btn-save', 'fa-floppy-disk');
            save.type = 'submit';
            var cancel = btn('Cancel', 'imp-btn-secondary');
            acts.appendChild(save);
            acts.appendChild(cancel);
            form.appendChild(acts);
            function read() {
                var out = { ClearSpace: cs.value, MinPx: +px.value, MinIn: +inch.value };
                if (m.ork || kind.value === 'heraldry') out.Blazon = blazon.value.trim();
                if (!m.ork) { out.Name = name.value.trim(); out.Kind = kind.value; out.Internal = internal.box.checked; }
                return out;
            }
            var initial = read();
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                ferr.textContent = '';
                var v = read();
                if (!m.ork && !v.Name) { ferr.textContent = 'Give the logo a name (40 characters or fewer).'; name.focus(); return; }
                root.ImpSave.saving(save, true);
                post('marksave', { mark_id: m.id, fields: v }).then(function (r) {
                    return root.ImpSave.done(save).then(function () {
                        openPart = null;
                        applyReply(r, { reopen: 'primary_mark' });
                    });
                }, function (e2) { root.ImpSave.saving(save, false); ferr.textContent = e2.message; });
            });
            cancel.addEventListener('click', function () { closePart(); toggle.focus(); });
            card.appendChild(form);
            toggle.setAttribute('aria-expanded', 'true');
            openPart = { node: form, toggle: toggle, isDirty: function () { return E.dirty(initial, read()); } };
            root.ImpSave.watch(form, save, function () { return E.dirty(initial, read()); });
            var f = form.querySelector('input, select');
            if (f) f.focus();
        }

        function openUpload(host, toggle, markId, version, markName) {
            if (openPart && openPart.toggle === toggle) return;
            if (!guardPart()) return;
            var up = uploadFrame(markId, version, markName, function (r, msg) {
                openPart = null;
                applyReply(r, { message: msg, reopen: 'primary_mark' });
            }, function () { closePart(); toggle.focus(); });
            if (!up) { err.textContent = 'Uploading isn’t available on this page. Please reload it.'; return; }
            host.appendChild(up.node);
            up.toggle = toggle;
            openPart = up;
            up.focus();
        }

        function openMono(host, toggle, m) {
            if (openPart && openPart.toggle === toggle) return;
            if (!guardPart()) return;
            var mono = monoFrame(m, function (r, msg) {
                openPart = null;
                applyReply(r, { message: msg, reopen: 'primary_mark' });
            }, function () { closePart(); toggle.focus(); });
            if (!mono) { err.textContent = 'The one-color maker isn’t available on this page. Please reload it.'; return; }
            host.appendChild(mono.node);
            mono.toggle = toggle;
            toggle.setAttribute('aria-expanded', 'true');
            openPart = mono;
            mono.focus();
        }

        // New mark
        var addBox = el('div', 'imp-brand-mark-add');
        if (uploads().length < MAX_MARKS) {
            var add = btn('Add a logo', 'imp-btn-primary', 'fa-plus');
            add.addEventListener('click', function () { openUpload(addBox, add, 0, 'full', ''); });
            addBox.appendChild(add);
        } else {
            addBox.appendChild(el('p', 'imp-brand-ed-note', 'A group can have up to 6 logos. Remove one to add another.'));
        }
        node.appendChild(addBox);
        node.appendChild(err);

        var foot = el('div', 'imp-brand-ed-actions');
        var close = btn('Done', 'imp-btn-secondary');
        close.addEventListener('click', function () {
            if (ed.isDirty()) { err.textContent = 'Finish or cancel the open form first.'; return; }
            closeEditor(false);
        });
        foot.appendChild(close);
        var rt = E.hasOwn('primary_mark', S.own) ? E.resetText('primary_mark', S.own, S.brand) : null;
        if (rt) {
            var reset = btn(rt.button, 'imp-btn-link imp-brand-ed-reset', 'fa-rotate-left');
            reset.addEventListener('click', function () {
                confirmRow(node, foot, rt.text, rt.yes, rt.no, function (done) {
                    act(post('reset', { element: 'primary_mark' }), 'Saved.').then(null, done);
                }, reset);
            });
            foot.appendChild(reset);
        }
        node.appendChild(foot);
        node.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !ed.isDirty()) { e.preventDefault(); closeEditor(false); }
        });
        return ed;
    }

    // ---- the upload frame --------------------------------------------------------

    function loadImage(blob) {
        return new Promise(function (resolve, reject) {
            var url = root.URL.createObjectURL(blob);
            var img = new root.Image();
            img.onload = function () { resolve({ img: img, url: url }); };
            img.onerror = function () { root.URL.revokeObjectURL(url); reject(new Error('That file couldn’t be read as an image.')); };
            img.src = url;
        });
    }

    function canvasOf(img, w, h) {
        var c = doc.createElement('canvas');
        c.width = Math.max(1, Math.round(w));
        c.height = Math.max(1, Math.round(h));
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
        return c;
    }

    function toBlob(canvas, type, q) {
        return new Promise(function (resolve) { canvas.toBlob(function (b) { resolve(b); }, type, q); });
    }

    /** Any pixel not fully opaque? Sampled every few pixels; enough to tell a transparent PNG from an opaque one. */
    function hasAlpha(data) {
        for (var i = 3; i < data.length; i += 16) if (data[i] < 250) return true;
        return false;
    }

    /**
     * Over 5 MB: redraw at 0.85, 0.85^2 … of the size, at most 8 tries
     * (PNG keeps transparency; anything else becomes JPEG at 0.92).
     */
    function shrink(img, w, h, png) {
        var n = 1;
        function attempt() {
            var k = E.shrinkScale(n);
            if (!(k > 0)) return Promise.reject(new Error(E.E_SIZE));
            var c = canvasOf(img, w * k, h * k);
            return toBlob(c, png ? 'image/png' : 'image/jpeg', 0.92).then(function (b) {
                if (b && b.size <= E.MAX_BYTES) return { blob: b, w: c.width, h: c.height };
                n += 1;
                return attempt();
            });
        }
        return attempt();
    }

    function uploadFrame(markId, version, markName, onDone, onCancel) {
        var tpl = $('imp-brand-markup-tpl');
        if (!tpl || !tpl.content) return null;
        var frag = doc.importNode(tpl.content, true);
        var node = frag.querySelector('[data-markup="root"]');
        if (!node) return null;
        function q(k) { return node.querySelector('[data-markup="' + k + '"]'); }
        var attest = q('attest'), file = q('file'), preview = q('preview'), keyRow = q('keyrow'), key = q('key');
        var warn = q('warn'), fields = q('fields'), name = q('name'), kind = q('kind'), internal = q('internal');
        var err = q('error'), upload = q('upload'), cancel = q('cancel');
        var isNew = markId === 0;
        fields.hidden = !isNew;
        var head = el('p', 'imp-brand-markup-h', isNew ? 'Add a logo'
            : 'Upload the “' + E.VERSION_NAMES[version] + '” version of ' + (markName || 'this logo'));
        node.insertBefore(head, node.firstChild);

        var prep = null;      // {blob, keyed, w, h, ext, keyable}
        var urls = [];
        var busy = false;

        function sync() {
            file.disabled = !attest.checked || busy;
            upload.disabled = busy || !attest.checked || !prep || (isNew && !name.value.trim());
        }
        function clearUrls() { urls.forEach(function (u) { root.URL.revokeObjectURL(u); }); urls = []; }
        function chosen() { return prep && key.checked && prep.keyed ? prep.keyed : (prep ? prep.blob : null); }

        function showPreview() {
            preview.textContent = '';
            var b = chosen();
            if (!b) { preview.hidden = true; return; }
            var u = root.URL.createObjectURL(b);
            urls.push(u);
            var primary = hexOk(list(S.brand && S.brand.palette)[0] && S.brand.palette[0].hex) || '#14285a';
            [[primary, 'On your main color'], ['#111111', 'On black'], ['#ffffff', 'On white']].forEach(function (g) {
                var fig = el('figure', 'imp-brand-markup-ground');
                var box = el('div', 'imp-brand-markup-tile');
                box.style.backgroundColor = g[0];
                var img = el('img');
                img.src = u;
                img.alt = '';
                box.appendChild(img);
                fig.appendChild(box);
                fig.appendChild(el('figcaption', '', g[1]));
                preview.appendChild(fig);
            });
            preview.hidden = false;
        }

        function handle(f) {
            err.textContent = '';
            warn.hidden = true;
            keyRow.hidden = true;
            key.checked = false;
            prep = null;
            clearUrls();
            showPreview();
            sync();
            var chk = E.markFileCheck(f);
            if (!chk.ok) { err.textContent = chk.error; return; }
            busy = true;
            sync();
            upload.setAttribute('aria-busy', 'true');
            var pngIn = /png|webp/i.test(str(f.type)) || /\.(png|webp)$/i.test(str(f.name));
            loadImage(f).then(function (li) {
                var w = li.img.naturalWidth, h = li.img.naturalHeight;
                var scale = Math.min(1, KEY_EDGE / Math.max(w, h, 1));
                var probe = canvasOf(li.img, w * scale, h * scale);
                var data = probe.getContext('2d').getImageData(0, 0, probe.width, probe.height);
                var alpha = hasAlpha(data.data);
                var base = chk.shrink ? shrink(li.img, w, h, pngIn && alpha) : Promise.resolve({ blob: f, w: w, h: h });
                return base.then(function (b) {
                    var out = { blob: b.blob, w: b.w, h: b.h, keyed: null };
                    // "Remove the white background": opaque images whose corners are near-white.
                    var core = root.ImpBrandCore;
                    if (!alpha && core && typeof core.keyWhite === 'function' && core.keyWhite(data.data, probe.width, probe.height)) {
                        probe.getContext('2d').putImageData(data, 0, 0);
                        return toBlob(probe, 'image/png').then(function (kb) {
                            if (kb && kb.size <= E.MAX_BYTES) out.keyed = kb;
                            return out;
                        });
                    }
                    return out;
                }).then(function (out) {
                    root.URL.revokeObjectURL(li.url);
                    return out;
                }, function (e) {
                    root.URL.revokeObjectURL(li.url);
                    throw e;
                });
            }).then(function (out) {
                busy = false;
                upload.removeAttribute('aria-busy');
                prep = out;
                if (out.keyed) keyRow.hidden = false;
                var pw = E.printWarning(out.w, out.h);
                if (pw) { warn.textContent = pw; warn.hidden = false; }
                if (isNew && !name.value.trim()) name.value = str(f.name).replace(/\.[a-z0-9]+$/i, '').replace(/[_-]+/g, ' ').trim().slice(0, 40);
                showPreview();
                sync();
            }, function (e) {
                busy = false;
                upload.removeAttribute('aria-busy');
                err.textContent = e.message || E.E_SIZE;
                sync();
            });
        }

        attest.addEventListener('change', sync);
        name.addEventListener('input', sync);
        key.addEventListener('change', function () {
            showPreview();
            // The keyed version is at most 2000 px; say so only when it shrinks the mark.
            if (key.checked && prep) {
                var pw = E.printWarning(Math.min(prep.w, KEY_EDGE), Math.min(prep.h, KEY_EDGE));
                warn.textContent = pw;
                warn.hidden = !pw;
            } else if (prep) {
                var pw2 = E.printWarning(prep.w, prep.h);
                warn.textContent = pw2;
                warn.hidden = !pw2;
            }
        });
        file.addEventListener('change', function () { handle(file.files && file.files[0]); });
        cancel.addEventListener('click', function () { clearUrls(); onCancel(); });
        upload.addEventListener('click', function () {
            var b = chosen();
            if (!b || !attest.checked) { sync(); return; }
            if (isNew && !name.value.trim()) { err.textContent = 'Give the logo a name (40 characters or fewer).'; name.focus(); return; }
            var ext = b.type === 'image/png' ? 'png' : (b.type === 'image/webp' ? 'webp' : 'jpg');
            var fd = new root.FormData();
            fd.append('scope', P.scope);
            fd.append('mark', b, 'mark.' + ext);
            fd.append('mark_id', String(markId));
            fd.append('version', version);
            fd.append('attest', '1');
            if (isNew) {
                fd.append('Name', name.value.trim());
                fd.append('Kind', kind.value);
                fd.append('Internal', internal.checked ? '1' : '0');
            }
            busy = true;
            sync();
            upload.setAttribute('aria-busy', 'true');
            err.textContent = '';
            var a = api();
            if (!a) { busy = false; sync(); err.textContent = 'Something went wrong. Please reload the page.'; return; }
            a.upload('ImpBrandAjax/markupload', fd).then(function (r) {
                clearUrls();
                onDone(r, isNew ? 'Added ' + name.value.trim() + '.' : 'Uploaded the “' + E.VERSION_NAMES[version] + '” version.');
            }, function (e) {
                busy = false;
                upload.removeAttribute('aria-busy');
                err.textContent = e.message;
                sync();
            });
        });
        sync();
        return {
            node: node,
            focus: function () { attest.focus(); },
            isDirty: function () { return !!prep || (isNew && !!name.value.trim()); },
            destroy: clearUrls
        };
    }

    // ---- the one-color maker (S4) -------------------------------------------------

    var MONO_PREVIEW_EDGE = 480;

    /**
     * "Make a one-color version": the mark's full-color picture through
     * ImpBrandCore.monoThreshold, with a "Detail" slider and a live preview
     * on paper white; saved as the mark's `mono` version through the same
     * upload as a hand-made file. The picture comes from the brand's own
     * files (same origin), so the canvas can be read. The attestation is
     * sent because the result is the group's own mark, already on the brand,
     * reduced to black.
     */
    function monoFrame(m, onDone, onCancel) {
        var core = root.ImpBrandCore;
        if (!core || typeof core.monoThreshold !== 'function' || !E.canMakeMono(m)) return null;
        var name = m.name || 'this logo';
        var node = el('div', 'imp-brand-markup imp-brand-mono');
        node.setAttribute('role', 'group');
        node.setAttribute('aria-label', 'Make a one-color version of ' + name);
        node.appendChild(el('p', 'imp-brand-markup-h', 'Make a one-color version of ' + name));
        node.appendChild(el('p', 'imp-hint', 'Black only, for photocopies and one-ink printing. Move the slider until the logo is easy to make out.'));

        var fig = el('figure', 'imp-brand-markup-ground imp-brand-mono-ground');
        var tile = el('div', 'imp-brand-markup-tile imp-brand-mono-tile');
        var cv = doc.createElement('canvas');
        cv.className = 'imp-brand-mono-canvas';
        cv.width = 1;
        cv.height = 1;
        cv.setAttribute('role', 'img');
        cv.setAttribute('aria-label', 'Preview of the one-color version');
        tile.appendChild(cv);
        fig.appendChild(tile);
        fig.appendChild(el('figcaption', '', 'On paper'));
        node.appendChild(fig);

        var range = el('input', 'imp-brand-mono-range');
        range.type = 'range';
        range.min = '1';
        range.max = '100';
        range.step = '1';
        range.value = String(E.MONO_DETAIL);
        range.disabled = true;
        node.appendChild(field('Detail', range, 'More detail keeps the lighter parts of the logo.'));

        var warn = el('p', 'imp-brand-ed-warn', 'Nothing would print at this detail. Move the slider to the right.');
        warn.hidden = true;
        node.appendChild(warn);
        var err = el('p', 'imp-brand-ed-error');
        err.setAttribute('role', 'alert');
        node.appendChild(err);
        var acts = el('div', 'imp-brand-ed-actions');
        var save = btn('Save one-color version', 'imp-btn-save', 'fa-floppy-disk');
        save.disabled = true;
        var cancel = btn('Cancel', 'imp-btn-secondary');
        acts.appendChild(save);
        acts.appendChild(cancel);
        node.appendChild(acts);

        var work = null, workSrc = null, small = null, smallSrc = null, raf = 0, busy = false, ink = 0, gone = false;

        function sync() {
            range.disabled = busy || !work;
            save.disabled = busy || !work || ink <= 0;
            root.ImpSave.dirty(save, !save.disabled);
            range.setAttribute('aria-valuetext', range.value + ' of 100');
        }
        function paint() {
            raf = 0;
            if (!small || gone) return;
            var px = small.getContext('2d').createImageData(small.width, small.height);
            px.data.set(smallSrc);
            core.monoThreshold(px.data, E.monoCut(range.value));
            ink = E.inkShare(px.data);
            cv.getContext('2d').putImageData(px, 0, 0);
            warn.hidden = ink > 0;
            sync();
        }
        function schedule() {
            if (raf) return;
            raf = root.requestAnimationFrame ? root.requestAnimationFrame(paint) : setTimeout(paint, 16);
        }

        save.setAttribute('aria-busy', 'true');
        var img = new root.Image();
        img.onload = function () {
            if (gone) return;
            save.removeAttribute('aria-busy');
            var w = img.naturalWidth || 1, h = img.naturalHeight || 1;
            try {
                var k = Math.min(1, KEY_EDGE / Math.max(w, h));
                work = canvasOf(img, w * k, h * k);
                workSrc = new root.Uint8ClampedArray(work.getContext('2d').getImageData(0, 0, work.width, work.height).data);
                var ks = Math.min(1, MONO_PREVIEW_EDGE / Math.max(w, h));
                small = canvasOf(img, w * ks, h * ks);
                smallSrc = new root.Uint8ClampedArray(small.getContext('2d').getImageData(0, 0, small.width, small.height).data);
            } catch (e) {
                work = null;
                err.textContent = 'This picture can’t be changed here. Upload a one-color version instead.';
                sync();
                return;
            }
            cv.width = small.width;
            cv.height = small.height;
            paint();
        };
        img.onerror = function () {
            if (gone) return;
            save.removeAttribute('aria-busy');
            err.textContent = 'The logo’s picture couldn’t be loaded. Please reload the page and try again.';
            sync();
        };
        img.src = E.monoSource(m);

        range.addEventListener('input', schedule);
        range.addEventListener('change', schedule);
        cancel.addEventListener('click', function () { if (!busy) onCancel(); });
        save.addEventListener('click', function () {
            if (busy || !work || ink <= 0) return;
            var a = api();
            if (!a) { err.textContent = 'Something went wrong. Please reload the page.'; return; }
            busy = true;
            err.textContent = '';
            root.ImpSave.saving(save, true);
            sync();
            var ctx = work.getContext('2d');
            var full = ctx.createImageData(work.width, work.height);
            full.data.set(workSrc);
            core.monoThreshold(full.data, E.monoCut(range.value));
            ctx.putImageData(full, 0, 0);
            toBlob(work, 'image/png').then(function (b) {
                if (!b) throw new Error('The one-color version couldn’t be made. Please try again.');
                if (b.size > E.MAX_BYTES) throw new Error(E.E_SIZE);
                var fd = new root.FormData();
                fd.append('scope', P.scope);
                fd.append('mark', b, 'mark-mono.png');
                fd.append('mark_id', String(m.id));
                fd.append('version', 'mono');
                fd.append('attest', '1');
                return a.upload('ImpBrandAjax/markupload', fd);
            }).then(function (r) {
                gone = true;
                return root.ImpSave.done(save, false).then(function () { onDone(r, 'Made the one-color version of ' + name + '.'); });
            }, function (e) {
                busy = false;
                root.ImpSave.saving(save, false);
                // The working canvas holds the thresholded picture now; start the next try from the original.
                var c2 = work.getContext('2d');
                var orig = c2.createImageData(work.width, work.height);
                orig.data.set(workSrc);
                c2.putImageData(orig, 0, 0);
                err.textContent = (e && e.message) || 'The one-color version couldn’t be saved. Please try again.';
                sync();
            });
        });
        sync();
        return {
            node: node,
            focus: function () { if (!range.disabled) range.focus(); else cancel.focus(); },
            isDirty: function () { return busy; },
            destroy: function () { gone = true; img.onload = null; img.onerror = null; }
        };
    }

    // ---- starter rules for Amtgard managers (S7) ------------------------------------

    /**
     * The hint rows of #imp-brand-starter-tpl under "Do and don't", each with
     * "Add this rule". Rules the group already has are hidden; adding saves
     * `rules` with that entry appended. Never applied by itself (Ruling 13).
     */
    function placeStarters() {
        var starters = list(P.starterRules);
        if (!starters.length || !S.rootEl) return;
        if (!S.starter) {
            var tpl = $('imp-brand-starter-tpl');
            if (!tpl || !tpl.content) return;
            var frag = doc.importNode(tpl.content, true);
            S.starter = frag.querySelector('[data-starter="root"]');
            if (!S.starter) return;
            S.starterErr = el('p', 'imp-brand-ed-error');
            S.starterErr.setAttribute('role', 'alert');
            S.starter.appendChild(S.starterErr);
            S.starter.addEventListener('click', onStarterClick);
        }
        var box = S.rootEl.querySelector('[data-brand-el="rules"]');
        if (!box) return;
        box.insertBefore(S.starter, box.querySelector('.imp-brand-edit-slot'));
        var pending = E.starterPending(starters, E.startValue('rules', S.own, S.brand));
        var any = false;
        Array.prototype.forEach.call(S.starter.querySelectorAll('[data-starter-row]'), function (row) {
            var on = !!pending[+row.getAttribute('data-starter-row')];
            row.hidden = !on;
            any = any || on;
        });
        S.starter.hidden = !any;
    }

    function onStarterClick(e) {
        var b = e.target && e.target.closest ? e.target.closest('[data-starter-add]') : null;
        if (!b || b.disabled) return;
        var i = +b.getAttribute('data-starter-add');
        var rule = list(P.starterRules)[i];
        S.starterErr.textContent = '';
        if (!rule) return;
        if (S.open && S.open.isDirty()) {
            S.starterErr.textContent = 'Save or cancel the open editor first.';
            return;
        }
        var res = E.rulesWithStarter(E.startValue('rules', S.own, S.brand), rule);
        if (!res.ok) { S.starterErr.textContent = res.error; return; }
        b.disabled = true;
        b.setAttribute('aria-busy', 'true');
        post('save', { element: 'rules', value: res.rules }).then(function (r) {
            b.disabled = false;
            b.removeAttribute('aria-busy');
            applyReply(r, { message: 'Added the rule. It shows for every group in Amtgard.' });
            var next = S.starter && !S.starter.hidden
                ? S.starter.querySelector('[data-starter-row]:not([hidden]) [data-starter-add]') : null;
            if (next) next.focus(); else focusEdit('rules');
        }, function (e2) {
            b.disabled = false;
            b.removeAttribute('aria-busy');
            S.starterErr.textContent = e2.message;
        });
    }

    // ---- the change list (S8) ---------------------------------------------------------

    /**
     * #imp-brand-changes: closed until the manager opens it; the first open
     * (and the first after any save) fetches ImpBrandAjax/log and draws the
     * DataTable (When, Who, What, Before, After), newest first.
     */
    var changes = (function () {
        var loaded = false, loading = false, dt = null, btnEl = null, panel = null, msg = null, table = null;

        function setMsg(t) { if (msg) msg.textContent = str(t); }

        function fill(rows) {
            var jq = root.jQuery;
            if (dt) { dt.destroy(); dt = null; }
            var tbody = table.tBodies[0] || table.appendChild(doc.createElement('tbody'));
            tbody.textContent = '';
            rows.forEach(function (r) {
                var tr = doc.createElement('tr');
                // data-label: the column name each cell shows when the table stacks into cards (imp.css, phones).
                [['When', 'imp-brand-log-when', r.when], ['Who', '', r.who], ['What', '', r.what],
                    ['Before', 'imp-brand-log-val', r.before || '—'], ['After', 'imp-brand-log-val', r.after || '—']].forEach(function (c) {
                    var td = el('td', c[1], c[2]);
                    td.setAttribute('data-label', c[0]);
                    if (c[0] === 'When') td.setAttribute('data-order', r.at);
                    tr.appendChild(td);
                });
                tbody.appendChild(tr);
            });
            if (jq && jq.fn && jq.fn.DataTable) {
                dt = jq(table).DataTable({
                    order: [[0, 'desc']],
                    pageLength: 10,
                    lengthChange: false,
                    autoWidth: false,
                    language: { emptyTable: 'No changes yet.', search: 'Search changes:' }
                });
            } else if (!rows.length) {
                var tr0 = doc.createElement('tr');
                var td0 = el('td', 'dataTables_empty', 'No changes yet.');
                td0.colSpan = 5;
                tr0.appendChild(td0);
                tbody.appendChild(tr0);
            }
        }

        function load() {
            if (loading) return;
            loading = true;
            setMsg('Loading changes…');
            post('log', { limit: 50 }).then(function (r) {
                loading = false;
                loaded = true;
                fill(E.logRows(r && r.entries));
                setMsg('');
            }, function (e) {
                loading = false;
                setMsg(e.message || 'The changes couldn’t be loaded. Close and open the list to try again.');
            });
        }

        function isOpen() { return !!(panel && !panel.hidden); }

        function init() {
            btnEl = $('imp-brand-changes-btn');
            panel = $('imp-brand-changes-panel');
            msg = $('imp-brand-changes-msg');
            table = $('imp-brand-log');
            if (!btnEl || !panel || !table) return;
            var label = btnEl.querySelector('span');
            var ic = btnEl.querySelector('i');
            btnEl.addEventListener('click', function () {
                var open = !isOpen();
                panel.hidden = !open;
                btnEl.setAttribute('aria-expanded', open ? 'true' : 'false');
                if (label) label.textContent = open ? 'Hide changes' : 'Show changes';
                if (ic) ic.className = 'fas ' + (open ? 'fa-chevron-up' : 'fa-chevron-down');
                if (open && !loaded) load();
            });
        }

        return {
            init: init,
            /** After a save: refetch now when the list is open, else on the next open. */
            stale: function () {
                loaded = false;
                if (isOpen()) load();
            }
        };
    })();

    // ---- guided setup (B-M2) ---------------------------------------------------

    var setup = (function () {
        var sec = null, body = null, state = null;

        function later() { try { return root.sessionStorage.getItem(SETUP_LATER + P.scope) === '1'; } catch (e) { return false; } }
        function setLater() { try { root.sessionStorage.setItem(SETUP_LATER + P.scope, '1'); } catch (e) { /* private mode */ } }

        function init() {
            sec = $('imp-brand-setup');
            if (!sec) return;
            body = sec.querySelector('.imp-brand-setup-body');
            if (!body || E.setupDone(S.brand) || later()) { sec.hidden = true; return; }
            intro();
            sec.hidden = false;
        }

        function intro() {
            state = null;
            body.textContent = '';
            body.appendChild(el('p', 'imp-brand-setup-lede', E.setupHeadline(S.brand)));
            body.appendChild(el('p', 'imp-hint', 'Colors, then a font, then hashtags and accounts. Skip any step; you can change everything later on this page.'));
            var acts = el('div', 'imp-brand-ed-actions');
            var go = btn('Start', 'imp-btn-primary', 'fa-arrow-right');
            var no = btn('Not now', 'imp-btn-secondary');
            go.addEventListener('click', function () { state = { saved: [], step: 0 }; step(1); });
            no.addEventListener('click', function () {
                setLater();
                sec.hidden = true;
                say('Setup is hidden for now. You can edit each part of the brand below.');
                focusEdit('palette');
            });
            acts.appendChild(go);
            acts.appendChild(no);
            body.appendChild(acts);
        }

        function finish() {
            var msg = E.finishMessage(state ? state.saved : []);
            state = null;
            sec.hidden = true;
            say(msg);
            focusEdit('palette');
        }

        function stepFrame(n, title) {
            body.textContent = '';
            var h = el('h3', 'imp-brand-setup-step', 'Step ' + n + ' of 3: ' + title);
            h.tabIndex = -1;
            body.appendChild(h);
            var content = el('div', 'imp-brand-setup-content');
            body.appendChild(content);
            var err = el('p', 'imp-brand-ed-error');
            err.setAttribute('role', 'alert');
            body.appendChild(err);
            var acts = el('div', 'imp-brand-ed-actions');
            var next = btn(n === 3 ? 'Save and finish' : 'Save and continue', 'imp-btn-primary', 'fa-check');
            var skip = btn(n === 3 ? 'Skip and finish' : 'Skip this step', 'imp-btn-secondary');
            acts.appendChild(next);
            acts.appendChild(skip);
            body.appendChild(acts);
            skip.addEventListener('click', function () { if (n === 3) finish(); else step(n + 1); });
            h.focus();
            return {
                content: content,
                next: next,
                error: function (m) { err.textContent = str(m); },
                busy: function (on) { next.disabled = on; skip.disabled = on; }
            };
        }

        function step(n) {
            state.step = n;
            if (n === 1) colorsStep();
            else if (n === 2) fontStep();
            else hashtagStep();
        }

        // Step 1: colors from the linked heraldry, else the tinctures.
        function heraldryHexes() {
            var core = root.ImpCore;
            var m = orkBrandMark();
            var f = m && m.versions && (m.versions.full || m.versions.dark);
            var url = f && str(f.thumb || f.url);
            if (!core || !url || /^[a-z][a-z0-9+.-]*:/i.test(url) && !/^https?:/i.test(url)) return Promise.resolve([]);
            return new Promise(function (resolve) {
                var img = new root.Image();
                img.onload = function () {
                    try {
                        var k = Math.min(1, 256 / Math.max(img.naturalWidth, img.naturalHeight, 1));
                        var c = canvasOf(img, img.naturalWidth * k, img.naturalHeight * k);
                        var d = c.getContext('2d').getImageData(0, 0, c.width, c.height).data;
                        var pal = core.extractPalette(d, 5);
                        resolve(E.setupOrder(core.heraldrySwatches(pal), pal));
                    } catch (e) { resolve([]); }
                };
                img.onerror = function () { resolve([]); };
                img.src = url;
            });
        }

        function colorsStep() {
            var fr = stepFrame(1, 'Colors');
            var core = root.ImpCore, bc = root.ImpBrandCore;
            fr.content.appendChild(el('p', 'imp-hint', 'Finding the colors in your heraldry…'));
            fr.busy(true);
            heraldryHexes().then(function (hexes) {
                fr.content.textContent = '';
                var fromHeraldry = hexes.length > 0;
                if (!fromHeraldry) hexes = core ? list(core.TINCTURES).map(function (t) { return t.hex; }) : ['#14285a'];
                fr.content.appendChild(el('p', 'imp-brand-setup-q', fromHeraldry
                    ? 'These are the main colors in your heraldry. The first one picked is your main color. Tap a color to remove or add it.'
                    : 'There is no heraldry on your ORK profile yet, so here are the heraldic colors. Tap your main color first; tap more to add them.'));
                var chosen = fromHeraldry ? hexes.slice(0, 3) : [hexes[0]];
                var grid = el('div', 'imp-brand-setup-sws');
                grid.setAttribute('role', 'group');
                grid.setAttribute('aria-label', 'Colors');
                var summary = el('p', 'imp-brand-setup-sum');
                summary.setAttribute('aria-live', 'polite');
                var metalBox = el('div', 'imp-brand-setup-metal');
                var fillPick = '';
                var buttons = [];
                hexes.forEach(function (h) {
                    var b = el('button', 'imp-brand-setup-sw');
                    b.type = 'button';
                    var sw = el('span', 'imp-brand-setup-sw-chip');
                    sw.style.backgroundColor = h;
                    b.appendChild(sw);
                    var nm = E.paletteFromSwatches([h])[0];
                    b.appendChild(el('span', 'imp-brand-setup-sw-name', nm ? nm.name : h.toUpperCase()));
                    b.appendChild(el('span', 'imp-brand-setup-sw-role'));
                    b.setAttribute('data-hex', h);
                    b.addEventListener('click', function () {
                        var i = chosen.indexOf(h);
                        if (i === -1) { if (chosen.length < 6) chosen.push(h); } else chosen.splice(i, 1);
                        render();
                    });
                    buttons.push(b);
                    grid.appendChild(b);
                });
                fr.content.appendChild(grid);
                fr.content.appendChild(summary);
                fr.content.appendChild(metalBox);
                function render() {
                    var pal = E.paletteFromSwatches(chosen);
                    buttons.forEach(function (b) {
                        var h = b.getAttribute('data-hex');
                        var e = pal.filter(function (c) { return c.hex === h; })[0];
                        b.setAttribute('aria-pressed', e ? 'true' : 'false');
                        b.lastChild.textContent = e ? ROLE_NAMES[e.role] : '';
                        b.setAttribute('aria-label', (b.children[1].textContent) + ' ' + h.toUpperCase() + (e ? ', ' + ROLE_NAMES[e.role] : ''));
                    });
                    summary.textContent = pal.length
                        ? pal.map(function (c) { return ROLE_NAMES[c.role] + ': ' + c.name; }).join(' · ')
                        : 'Pick at least one color, or skip this step.';
                    // A metal (light) Primary makes pale banners: ask for a darker fill.
                    metalBox.textContent = '';
                    fillPick = '';
                    var prim = pal[0];
                    if (prim && bc && bc.isMetal(prim.hex)) {
                        var darks = hexes.filter(function (h) { return !bc.isMetal(h); });
                        if (darks.length) {
                            metalBox.appendChild(el('p', 'imp-brand-setup-q', 'Light colors make pale banners. Pick a darker color for banners.'));
                            var row = el('div', 'imp-brand-setup-sws');
                            row.setAttribute('role', 'radiogroup');
                            row.setAttribute('aria-label', 'Banner color');
                            var opts = [];
                            fillPick = darks[0];
                            darks.concat(['']).forEach(function (h) {
                                var b = el('button', 'imp-brand-setup-sw');
                                b.type = 'button';
                                b.setAttribute('role', 'radio');
                                if (h) {
                                    var chip = el('span', 'imp-brand-setup-sw-chip');
                                    chip.style.backgroundColor = h;
                                    b.appendChild(chip);
                                    var n2 = E.paletteFromSwatches([h])[0];
                                    b.appendChild(el('span', 'imp-brand-setup-sw-name', (n2 ? n2.name : h.toUpperCase()) + (h === darks[0] ? ' (suggested)' : '')));
                                } else {
                                    b.appendChild(el('span', 'imp-brand-setup-sw-name', 'Skip: keep the light banner'));
                                }
                                b.addEventListener('click', function () {
                                    fillPick = h;
                                    opts.forEach(function (o) { o.setAttribute('aria-checked', o === b ? 'true' : 'false'); });
                                });
                                b.setAttribute('aria-checked', h === fillPick ? 'true' : 'false');
                                opts.push(b);
                                row.appendChild(b);
                            });
                            metalBox.appendChild(row);
                        }
                    }
                }
                render();
                fr.busy(false);
                fr.next.addEventListener('click', function () {
                    var pal = E.paletteFromSwatches(chosen);
                    if (!pal.length) { fr.error('Pick at least one color, or skip this step.'); return; }
                    if (fillPick && !pal.some(function (c) { return c.hex === fillPick; })) {
                        if (pal.length >= 6) pal.pop();
                        pal = E.paletteFromSwatches(pal.map(function (c) { return c.hex; }).concat([fillPick]));
                    }
                    fr.busy(true);
                    fr.error('');
                    post('save', { element: 'palette', value: pal }).then(function (r) {
                        applyReply(r, { close: false });
                        state.saved.push('your colors');
                        if (!fillPick) return null;
                        var k = list(S.own.palette).filter(function (c) { return hexOk(c.hex) === fillPick; })[0];
                        if (!k) return null;
                        return post('save', { element: 'fill', value: { mode: 'solid', c1: k.key, c2: '', dir: 'across' } }).then(function (r2) {
                            applyReply(r2, { close: false });
                            state.saved[state.saved.length - 1] = 'your colors and banner color';
                        });
                    }).then(function () { step(2); }, function (e) { fr.busy(false); fr.error(e.message); });
                });
            });
        }

        // Step 2: the title font, shown in the group's own wordmark.
        function fontStep() {
            var fr = stepFrame(2, 'Font');
            var bc = root.ImpBrandCore;
            fr.content.appendChild(el('p', 'imp-brand-setup-q', 'Pick the font for your name and titles. Your body text stays in Open Sans.'));
            var start = E.setupDefaults(S.brand, null).fontTitle;
            var keys = bc ? list(bc.SETUP_FONTS) : ['open-sans'];
            var pick = fontOptions(fr.content, uid('sfont'), keys.indexOf(start) !== -1 ? start : keys[0], function () { return wordmarkText(); }, keys);
            fr.next.addEventListener('click', function () {
                var v = pick.read();
                if (!v) { step(3); return; }
                fr.busy(true);
                fr.error('');
                post('save', { element: 'font_title', value: v }).then(function (r) {
                    applyReply(r, { close: false });
                    state.saved.push('your title font');
                    step(3);
                }, function (e) { fr.busy(false); fr.error(e.message); });
            });
        }

        // Step 3: one hashtag, Instagram and Facebook; "Add another" for the rest.
        function hashtagStep() {
            var fr = stepFrame(3, 'Hashtags & accounts');
            var d = E.setupDefaults(S.brand, null);
            var tag = input('text', d.hashtags[0] ? d.hashtags[0].tag : '', 61);
            tag.spellcheck = false;
            var hf = field('Your hashtag', tag, 'Letters, numbers and underscores only.');
            var hw = el('div', 'imp-brand-hash');
            hf.insertBefore(hw, tag);
            hw.appendChild(el('span', 'imp-brand-hash-sign', '#'));
            hw.appendChild(tag);
            fr.content.appendChild(hf);
            var handles = {};
            function handleField(key, label, host) {
                var i = input('text', '', 61);
                i.placeholder = 'Handle, without @';
                i.spellcheck = false;
                host.appendChild(field(label, i));
                handles[key] = i;
            }
            var labels = {};
            platformOptions().forEach(function (o) { labels[o[0]] = o[1]; });
            handleField('instagram', labels.instagram || 'Instagram', fr.content);
            handleField('facebook', labels.facebook || 'Facebook', fr.content);
            var more = el('div', 'imp-brand-setup-more');
            more.hidden = true;
            PLATFORM_KEYS.filter(function (k) { return k !== 'instagram' && k !== 'facebook'; }).forEach(function (k) { handleField(k, labels[k] || k, more); });
            var addAnother = btn('Add another', 'imp-btn-link imp-brand-more', 'fa-plus');
            addAnother.setAttribute('aria-expanded', 'false');
            addAnother.addEventListener('click', function () {
                more.hidden = false;
                addAnother.hidden = true;
                addAnother.setAttribute('aria-expanded', 'true');
                var f = more.querySelector('input');
                if (f) f.focus();
            });
            fr.content.appendChild(addAnother);
            fr.content.appendChild(more);
            fr.next.addEventListener('click', function () {
                fr.error('');
                var t = tag.value.trim().replace(/^#/, '');
                var bc = root.ImpBrandCore;
                if (t && bc) {
                    var c = bc.hashtagClean(t);
                    if (!c.ok) { fr.error(c.error); tag.focus(); return; }
                    t = c.tag;
                }
                var rows = PLATFORM_KEYS.filter(function (k) { return handles[k] && handles[k].value.trim(); }).map(function (k) {
                    return { platform: k, handle: handles[k].value.trim().replace(/^@/, ''), url: '' };
                });
                fr.busy(true);
                var chain = Promise.resolve();
                var did = false;
                if (t) {
                    chain = chain.then(function () {
                        var own = E.startValue('hashtags', S.own, S.brand);
                        if (!own.some(function (h) { return h.tag.toLowerCase() === t.toLowerCase(); })) own.unshift({ tag: t, required: false, below: true });
                        return post('save', { element: 'hashtags', value: own.slice(0, 10) }).then(function (r) { applyReply(r, { close: false }); did = true; });
                    });
                }
                if (rows.length) {
                    chain = chain.then(function () {
                        var own = E.startValue('handles', S.own, S.brand).filter(function (h) { return !rows.some(function (x) { return x.platform === h.platform; }); });
                        return post('save', { element: 'handles', value: own.concat(rows) }).then(function (r) { applyReply(r, { close: false }); did = true; });
                    });
                }
                chain.then(function () {
                    if (did) state.saved.push(t && rows.length ? 'your hashtag and accounts' : (t ? 'your hashtag' : 'your accounts'));
                    finish();
                }, function (e) { fr.busy(false); fr.error(e.message); });
            });
        }

        return {
            init: init,
            isDirty: function () { return !!(state && state.step > 0 && sec && !sec.hidden); }
        };
    })();

    // ---- Share: the public page switches (B-M11, S6) ----------------------------

    function syncPublic() {
        var on = $('imp-brand-public-on'), listed = $('imp-brand-public-listed');
        if (!on || !listed) return;
        var pub = (S.own && S.own.public) || (S.brand && S.brand.public) || {};
        on.checked = !!pub.on;
        listed.checked = !!pub.on && !!pub.listed;
        listed.disabled = !pub.on;
    }

    function wirePublic() {
        var on = $('imp-brand-public-on'), listed = $('imp-brand-public-listed');
        if (!on || !listed) return;
        var busy = false;
        function send(which) {
            if (busy) return;
            busy = true;
            var wantOn = on.checked, wantListed = wantOn && listed.checked;
            on.disabled = true;
            listed.disabled = true;
            post('public', { on: wantOn, listed: wantListed }).then(function (r) {
                busy = false;
                on.disabled = false;
                if (r && r.public && S.own) S.own.public = r.public;
                applyReply(r, { close: false });
                var pub = (r && r.public) || {};
                if (which === 'on') {
                    say(pub.on ? 'Your brand page is shared. Anyone with the link can see it.' : 'Your brand page is no longer shared.');
                } else {
                    say(pub.listed ? 'The Brand link shows on your profile.' : 'The Brand link is off your profile.');
                }
            }, function (e) {
                busy = false;
                on.disabled = false;
                syncPublic();
                say(e.message);
            });
        }
        on.addEventListener('change', function () { send('on'); });
        listed.addEventListener('change', function () { send('listed'); });
        syncPublic();
    }

    // ---- boot ----------------------------------------------------------------------

    function boot() {
        S.rootEl = $('imp-brand-root');
        S.status = $('imp-brand-status');
        if (!S.rootEl || !root.ImpBrandView) return;
        if (root.ImpApi && typeof root.ImpApi.configure === 'function') root.ImpApi.configure({ uir: P.uir, csrf: P.csrf });
        draw();
        wirePublic();
        changes.init();
        setup.init();
        var shell = root.ImpShell;
        if (shell && typeof shell.registerDirty === 'function') {
            shell.registerDirty('brand changes', function () {
                return !!(S.open && S.open.isDirty()) || setup.isDirty();
            });
        }
        // A link that names an editor (the Press page's checklist: #edit-about) opens it.
        var m = /^#edit-([a-z_]+)$/.exec(root.location.hash || '');
        var opener = m && editBtn(m[1]);
        if (opener) {
            openEditor(m[1], opener);
            opener.scrollIntoView({ block: 'start' });
        }
    }

    if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', boot);
    else boot();
})(typeof window !== 'undefined' ? window : this);
