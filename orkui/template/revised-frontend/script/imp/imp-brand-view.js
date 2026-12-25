/*
 * ImpBrandView: the brand guide itself (B-M1, B-M4 to B-M8), drawn from a
 * resolved brand object (brand-design §5). One renderer for the member page
 * (ImpBrand_index.tpl) and the public page:
 *
 *   ImpBrandView.render(root, brand, opts) -> root
 *     opts {audience:'member'|'public', canEdit:false, onEdit(element, button),
 *           page: window.ImpBrandPage, status: element}
 *
 * Sections, in order: Colors, Marks, Fonts, Words, Voice, Share, then the
 * footer ("Last updated by {persona} on {date}"; the public page shows only
 * "Updated {date}"). When root already holds a frame for a section
 * ([data-brand-sec="colors"] with a .imp-brand-sec-body), the body is filled;
 * a missing frame is created. Rendering again replaces every body, so the
 * editors re-render from a save's reply.
 *
 * Each element of ImpBrand::ELEMENTS sits in a container carrying
 * data-brand-el="<element>" and an empty .imp-brand-edit-slot for the
 * managers' editors. With canEdit and onEdit, each container also gets one
 * edit button ("Change for {short name}" on an inherited identity element).
 *
 * Every inherited value carries ImpBrandCore.sourceChip. Guidance (hashtags,
 * required lines, About, voice, rules) is grouped by source in ladder order
 * (the order of brand.sources: this scope, then up the ladder). Inherited
 * entries have no edit or delete control here.
 *
 * The downloads call ImpBrandKit (sheetPdf, logoZip, fileNames) only from
 * their buttons; "Include internal notes" (#imp-brand-internal) is passed as
 * includeInternal. Copies go through ImpBrandUi.copy (its own polite live
 * region); download progress goes to the page's status region.
 *
 * Builds every node with textContent: no brand value is ever parsed as HTML.
 * A colour reaches a style only after a #rrggbb check. Tooltips are data-tip.
 * Depends on ImpBrandCore and ImpBrandUi (read at call time); ImpCore is
 * optional (tone fills, heraldry advice).
 *
 * UMD: the pure helpers are exported under node as well; the browser global
 * is window.ImpBrandView, which boots itself on a page with window.ImpBrandPage
 * and #imp-brand-root.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(root);
    else if (!root.ImpBrandView) root.ImpBrandView = factory(root);
})(typeof window !== 'undefined' ? window : this, function (root) {
    'use strict';

    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var IDENTITY = { palette: 1, fill: 1, font_title: 1, font_body: 1, taglines: 1, primary_mark: 1 };
    var VERSION_LABELS = { full: 'Full color', dark: 'For dark grounds', mono: 'One color' };
    var KIND_LABELS = { heraldry: 'Heraldry', logo: 'Logo', wordmark: 'Wordmark', icon: 'Icon' };
    var ROLE_LABELS = { primary: 'Primary', secondary: 'Secondary', accent: 'Accent' };
    var CLEAR_LABELS = [[0, 'None'], [0.10, 'Small'], [0.20, 'Medium'], [0.33, 'Large']];
    var INTERNAL_TIP = 'Internal: hidden from the public page and the brand sheet';
    var HARD = 'Hard to read text on this color. Use it for accents, not banners.';
    var GROUND_LIGHT = '#ffffff';
    var GROUND_DARK = '#111111';
    var SECTIONS = [
        ['colors', 'Colors', 'fa-droplet'],
        ['marks', 'Logos and heraldry', 'fa-shield-halved'],
        ['fonts', 'Fonts', 'fa-font'],
        ['words', 'Words', 'fa-quote-left'],
        ['voice', 'Voice', 'fa-comment-dots'],
        ['share', 'Share', 'fa-share-nodes']
    ];

    // =====================================================================
    // Pure helpers (node-testable)
    // =====================================================================

    function list(v) { return Array.isArray(v) ? v : []; }
    function str(v) { return v === null || v === undefined ? '' : String(v); }

    function hexOk(h) {
        var s = str(h).trim().toLowerCase();
        return /^#[0-9a-f]{6}$/.test(s) ? s : '';
    }

    /** 'YYYY-MM-DD' or 'YYYY-MM-DD HH:MM:SS' -> 'December 1, 2026'; '' when unreadable. */
    function humanDate(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(str(s));
        if (!m) return '';
        var mo = +m[2], d = +m[3];
        if (mo < 1 || mo > 12 || d < 1 || d > 31) return '';
        return MONTHS[mo - 1] + ' ' + d + ', ' + m[1];
    }

    /** The footer line: member "Last updated by {persona} on {date}"; public "Updated {date}"; '' when nothing is known. */
    function footerText(brand, audience) {
        var b = brand || {};
        if (audience !== 'public' && b.lastChange && humanDate(b.lastChange.at)) {
            var who = str(b.lastChange.persona).trim();
            return who ? 'Last updated by ' + who + ' on ' + humanDate(b.lastChange.at)
                : 'Last updated on ' + humanDate(b.lastChange.at);
        }
        var d = humanDate(b.updated);
        if (!d) return '';
        return audience === 'public' ? 'Updated ' + d : 'Last updated on ' + d;
    }

    /**
     * Guidance entries grouped by source in ladder order (the key order of
     * brand.sources). -> [{from, own, items}]; empty groups are left out and
     * entries from an unknown source follow, in their own order.
     */
    function groupBySource(brand, items) {
        var sources = (brand && brand.sources) || {};
        var token = brand && brand.scope ? brand.scope.token : '';
        var order = Object.keys(sources);
        var by = {}, extra = [];
        list(items).forEach(function (it) {
            if (!it) return;
            var f = str(it.from);
            if (!Object.prototype.hasOwnProperty.call(sources, f)) {
                if (extra.indexOf(f) === -1) extra.push(f);
            }
            (by[f] = by[f] || []).push(it);
        });
        return order.concat(extra).filter(function (f) { return by[f]; }).map(function (f) {
            return { from: f, own: f === token, items: by[f] };
        });
    }

    /** 0.10 -> 'Small (10% of the mark's height)'; 0 -> 'None'. */
    function clearSpaceText(cs) {
        var v = +cs || 0, best = CLEAR_LABELS[0];
        CLEAR_LABELS.forEach(function (c) { if (Math.abs(c[0] - v) < Math.abs(best[0] - v)) best = c; });
        return best[0] === 0 ? 'None' : best[1] + ' (' + Math.round(best[0] * 100) + '% of the mark’s height)';
    }

    function minSizeText(mark) {
        var px = +(mark && mark.minPx) || 0, inch = +(mark && mark.minIn) || 0;
        var parts = [];
        if (px > 0) parts.push(px + ' px on screen');
        if (inch > 0) parts.push(inch + ' in in print');
        return parts.length ? 'Smallest size: ' + parts.join(', ') + '.' : '';
    }

    /** A FONTS entry's download note (M6 AC2). */
    function fontSourceNote(face) {
        return face && face.source === 'ork' ? 'Ships with the ORK only' : 'Free to download';
    }

    /** The CSS background of a resolved fill (true colours; null when no valid colour). */
    function fillBackground(fill, core) {
        var f = fill || {};
        var c1 = hexOk(f.c1);
        if (!c1) return null;
        var stops = list(f.stops).map(hexOk).filter(Boolean);
        if (f.mode === 'tone' && core && typeof core.toneStops === 'function') stops = core.toneStops(c1).map(hexOk).filter(Boolean);
        if (stops.length < 2) return { css: c1, stops: [c1] };
        var angle = +f.angle || (f.dir === 'diagonal' ? 135 : 90);
        return { css: 'linear-gradient(' + angle + 'deg, ' + stops.join(', ') + ')', stops: stops };
    }

    function firstSentence(text) {
        var t = str(text).trim();
        var m = /^(.+?[.!?])(\s|$)/.exec(t);
        return m ? m[1] : t;
    }

    // =====================================================================
    // DOM
    // =====================================================================

    var doc = root && root.document;

    function C() { return root.ImpBrandCore || null; }
    function U() { return root.ImpBrandUi || null; }

    function el(tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null && text !== '') n.textContent = String(text);
        return n;
    }

    function icon(cls) {
        var i = el('i', cls);
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function chipText(brand, from) {
        var c = C();
        if (c) return c.sourceChip(brand, from);
        return from === 'default' ? 'ORK default' : '';
    }

    /** The source chip for an inherited value; null for the scope's own. */
    function chip(brand, from) {
        var t = chipText(brand, from);
        if (!t) return null;
        var s = el('span', 'imp-brand-src' + (from === 'default' ? ' is-default' : ''), t);
        return s;
    }

    function badge(text, cls, tip) {
        var b = el('span', 'imp-brand-badge' + (cls ? ' ' + cls : ''), text);
        if (tip) {
            b.setAttribute('data-tip', tip);
            b.setAttribute('tabindex', '0');
        }
        return b;
    }

    function internalBadge() { return badge('Internal', 'is-internal', INTERNAL_TIP); }

    function copyBtn(text, label, spoken, cls, aria) {
        var b = el('button', 'imp-btn imp-btn-secondary imp-brand-copy' + (cls ? ' ' + cls : ''));
        b.type = 'button';
        if (aria) b.setAttribute('aria-label', aria);
        b.appendChild(icon('fas fa-copy'));
        b.appendChild(el('span', '', label));
        b.addEventListener('click', function () {
            var u = U();
            if (!u) return;
            u.copy(text, spoken).then(function (ok) { if (ok && root.ImpSave) root.ImpSave.copied(b); }).catch(function () { /* ImpBrandUi said so */ });
        });
        return b;
    }

    function empty(text) { return el('p', 'imp-brand-empty', text); }

    /** The group heading of a guidance group: the scope's own name, or the inherited chip. */
    function groupHead(brand, g) {
        var h = el('p', 'imp-brand-group-h');
        if (g.own) {
            h.appendChild(el('span', 'imp-brand-src is-own', str((brand.sources || {})[g.from]) || 'Ours'));
        } else {
            var c = chip(brand, g.from);
            if (c) h.appendChild(c);
        }
        return h;
    }

    // ---- element containers --------------------------------------------

    function element(ctx, key, title, from) {
        var box = el('div', 'imp-brand-el');
        box.setAttribute('data-brand-el', key);
        var head = el('div', 'imp-brand-el-head');
        head.appendChild(el('h3', 'imp-brand-el-title', title));
        if (from !== undefined && from !== null) {
            var c = chip(ctx.brand, from);
            if (c) head.appendChild(c);
        }
        if (ctx.canEdit) {
            var inherited = IDENTITY[key] && from !== undefined && from !== null && from !== ctx.token;
            var b = el('button', 'imp-btn imp-btn-link imp-brand-edit-btn');
            b.type = 'button';
            b.setAttribute('data-brand-edit', key);
            b.appendChild(icon('fas fa-pen'));
            var word = el('span', 'imp-brand-edit-word', inherited ? 'Change' : 'Edit');
            if (inherited) word.appendChild(el('span', 'imp-brand-edit-for', ' for ' + ctx.shortName));
            b.appendChild(word);
            b.addEventListener('click', function () { ctx.onEdit(key, b); });
            head.appendChild(b);
        }
        var body = el('div', 'imp-brand-el-body');
        box.appendChild(head);
        box.appendChild(body);
        box.appendChild(el('div', 'imp-brand-edit-slot'));
        return { box: box, body: body };
    }

    /** Leave an empty element out of a read-only view (the container stays for editors). */
    function hideIfEmpty(ctx, e, isEmpty, text) {
        if (!isEmpty) return;
        if (!ctx.canEdit) { e.box.hidden = true; return; }
        e.body.appendChild(empty(text));
        // Nothing here yet: the button adds, and on a phone the whole element is one line.
        e.box.classList.add('is-empty');
        var w = e.box.querySelector('.imp-brand-edit-word');
        if (w && w.textContent === 'Edit') w.textContent = 'Add';
    }

    // ---- Colors ----------------------------------------------------------

    function colorCard(ctx, c) {
        var core = C(), u = U();
        var hex = hexOk(c.hex);
        var HEX = hex.toUpperCase();
        var facts = (c.text && c.contrast) ? c : (core && hex ? core.colorFacts(hex) : {});
        var li = el('li', 'imp-brand-color');
        if (u) {
            var sw = u.swatch({ hex: hex, label: str(c.name) || HEX });
            sw.classList.add('imp-bsw-lg');
            li.appendChild(sw);
        }
        var info = el('div', 'imp-brand-color-info');
        var name = el('p', 'imp-brand-color-name', str(c.name) || HEX);
        if (ROLE_LABELS[c.role]) name.appendChild(badge(ROLE_LABELS[c.role], 'is-role'));
        info.appendChild(name);

        var dl = el('dl', 'imp-brand-facts');
        function fact(label, value) {
            if (!value) return;
            dl.appendChild(el('dt', '', label));
            dl.appendChild(el('dd', '', value));
        }
        fact('HEX', HEX);
        var rgb = list(c.rgb).length === 3 ? c.rgb : (facts.rgb || []);
        fact('RGB', list(rgb).length === 3 ? rgb.join(', ') : '');
        fact('Print', str(c.print));
        info.appendChild(dl);

        var textHex = hexOk(facts.text);
        if (hex && textHex) {
            var on = el('p', 'imp-brand-texton');
            var sample = el('span', 'imp-brand-texton-sample', 'Aa');
            sample.style.backgroundColor = hex;
            sample.style.color = textHex;
            sample.setAttribute('aria-hidden', 'true');
            on.appendChild(sample);
            var ratio = +facts.contrast;
            on.appendChild(el('span', '', 'Text on it: ' + (textHex === '#ffffff' ? 'white' : 'black')
                + (ratio > 0 ? ' (' + ratio.toFixed(1) + ':1)' : '')));
            info.appendChild(on);
        }
        if (facts.hard) {
            var w = el('p', 'imp-brand-warn');
            w.appendChild(icon('fas fa-triangle-exclamation'));
            w.appendChild(el('span', '', HARD));
            info.appendChild(w);
        }
        li.appendChild(info);
        return li;
    }

    var heraldryAdvice = false;

    function renderColors(ctx, body) {
        var b = ctx.brand;
        var palette = list(b.palette);
        var pe = element(ctx, 'palette', 'Palette', palette[0] ? palette[0].from : 'default');
        var ul = el('ul', 'imp-brand-colors');
        palette.forEach(function (c) { if (c) ul.appendChild(colorCard(ctx, c)); });
        pe.body.appendChild(ul);
        if (!palette.length) pe.body.appendChild(empty('No colors yet.'));
        body.appendChild(pe.box);

        var fill = b.fill || {};
        var fe = element(ctx, 'fill', 'Default fill', fill.from || 'default');
        var bg = fillBackground(fill, root.ImpCore);
        if (bg) {
            var row = el('div', 'imp-brand-fill');
            var prev = el('div', 'imp-brand-fill-preview');
            prev.style.background = bg.css;
            prev.setAttribute('aria-hidden', 'true');
            row.appendChild(prev);
            var names = {};
            palette.forEach(function (c) { if (c) names[hexOk(c.hex)] = str(c.name); });
            var c1 = names[hexOk(fill.c1)] || hexOk(fill.c1).toUpperCase();
            var c2 = names[hexOk(fill.c2)] || hexOk(fill.c2).toUpperCase();
            var what = fill.mode === 'tone' ? 'Tones of ' + c1
                : (fill.mode === 'custom' && c2 ? c1 + ' to ' + c2 + (fill.dir === 'diagonal' ? ', diagonal' : ', across') : 'Solid ' + c1);
            var txt = el('div', 'imp-brand-fill-text');
            txt.appendChild(el('p', 'imp-brand-fill-what', what));
            txt.appendChild(el('p', 'imp-brand-hint', 'Banners and posts start from this fill.'));
            row.appendChild(txt);
            fe.body.appendChild(row);

            var core = root.ImpCore;
            if (core && typeof core.tinctureClash === 'function') {
                var adv = el('button', 'imp-btn imp-btn-link imp-brand-advice-btn');
                adv.type = 'button';
                adv.setAttribute('aria-pressed', heraldryAdvice ? 'true' : 'false');
                adv.appendChild(icon('fas fa-shield-halved'));
                adv.appendChild(el('span', '', heraldryAdvice ? 'Hide heraldry advice' : 'Show heraldry advice'));
                var note = el('p', 'imp-brand-advice');
                note.hidden = !heraldryAdvice;
                var clash = core.tinctureClash(bg.stops);
                note.textContent = clash && clash.clash
                    ? (clash.textMetal ? 'Metal on metal' : 'Color on color') + ': heralds avoid this. Text on this fill breaks the rule of tincture.'
                    : 'Text on this fill keeps the rule of tincture: metal on color, or color on metal.';
                adv.addEventListener('click', function () {
                    heraldryAdvice = !heraldryAdvice;
                    adv.setAttribute('aria-pressed', heraldryAdvice ? 'true' : 'false');
                    adv.lastChild.textContent = heraldryAdvice ? 'Hide heraldry advice' : 'Show heraldry advice';
                    note.hidden = !heraldryAdvice;
                });
                fe.body.appendChild(adv);
                fe.body.appendChild(note);
            }
        }
        body.appendChild(fe.box);
    }

    // ---- Marks -----------------------------------------------------------

    function ground(file, bgHex, label) {
        var g = el('div', 'imp-brand-ground');
        if (bgHex === GROUND_LIGHT) g.classList.add('is-light');
        else if (bgHex === GROUND_DARK) g.classList.add('is-dark');
        else g.style.backgroundColor = bgHex;
        var img = el('img', '');
        img.src = str(file.url || file.thumb || file.master);
        img.alt = '';
        img.loading = 'lazy';
        img.decoding = 'async';
        // An opaque file shows its white box on a dark ground; take it off where that is safe.
        var core = root.ImpBrandCore, kit = root.ImpBrandKit;
        if (file.transparent === false && core && !core.isMetal(bgHex)) {
            img.addEventListener('load', function () {
                kit = kit || root.ImpBrandKit;
                var c = kit && kit.cutImage ? kit.cutImage(img, bgHex) : null;
                if (c) img.src = c.toDataURL('image/png');
            }, { once: true });
        }
        g.appendChild(img);
        g.appendChild(el('span', 'imp-bsr', label));
        return g;
    }

    function markTile(ctx, m, primaryHex) {
        var b = ctx.brand;
        var tile = el('article', 'imp-brand-mark' + (m.primary ? ' is-primary' : ''));
        tile.setAttribute('data-brand-mark', str(m.id));
        var head = el('div', 'imp-brand-mark-head');
        head.appendChild(el('h4', 'imp-brand-mark-name', str(m.name) || 'Mark'));
        var tags = el('div', 'imp-brand-mark-tags');
        if (m.primary) tags.appendChild(badge('Primary', 'is-primary'));
        if (KIND_LABELS[m.kind]) tags.appendChild(badge(KIND_LABELS[m.kind], 'is-kind'));
        if (m.internal) tags.appendChild(internalBadge());
        var c = chip(b, m.from);
        if (c) tags.appendChild(c);
        head.appendChild(tags);
        tile.appendChild(head);

        var versions = m.versions || {};
        var primaryName = (list(b.palette)[0] && str(b.palette[0].name)) || 'the primary color';
        // The version rows and the facts that follow them are two columns of the tile (B5).
        var vers = el('div', 'imp-brand-mark-vers');
        var meta = el('div', 'imp-brand-mark-meta');
        ['full', 'dark', 'mono'].forEach(function (v) {
            var f = versions[v];
            if (!f || !(f.url || f.thumb || f.master)) return;
            var row = el('div', 'imp-brand-ver');
            row.appendChild(el('p', 'imp-brand-ver-label', VERSION_LABELS[v]));
            var grounds = el('div', 'imp-brand-grounds');
            grounds.setAttribute('role', 'group');
            grounds.setAttribute('aria-label', VERSION_LABELS[v] + ' version, previewed on light, dark and ' + primaryName);
            grounds.appendChild(ground(f, GROUND_LIGHT, 'On light'));
            grounds.appendChild(ground(f, GROUND_DARK, 'On dark'));
            if (primaryHex) grounds.appendChild(ground(f, primaryHex, 'On ' + primaryName));
            row.appendChild(grounds);
            vers.appendChild(row);
        });
        tile.appendChild(vers);

        // The clear-space diagram: the mark inside a dashed zone padded by clearSpace x its height.
        var full = versions.full || versions.dark || versions.mono;
        if (full && (full.url || full.thumb)) {
            var fig = el('figure', 'imp-brand-cs');
            var zone = el('div', 'imp-brand-cs-zone');
            var H = 56;
            zone.style.padding = Math.round((+m.clearSpace || 0) * H) + 'px';
            var img = el('img', '');
            img.src = str(full.thumb || full.url);
            img.alt = '';
            img.loading = 'lazy';
            img.style.height = H + 'px';
            zone.appendChild(img);
            fig.appendChild(zone);
            fig.appendChild(el('figcaption', '', 'Clear space: ' + clearSpaceText(m.clearSpace)));
            meta.appendChild(fig);
        }
        var min = minSizeText(m);
        if (min) meta.appendChild(el('p', 'imp-brand-hint', min));
        if (m.kind === 'heraldry' && str(m.blazon).trim()) {
            meta.appendChild(el('p', 'imp-brand-blazon', str(m.blazon).trim()));
        }
        var profile = ctx.page ? safeHrefOrRoute(ctx.page.profileUrl) : '';
        if (m.linked && m.from === ctx.token && ctx.audience !== 'public' && profile) {
            var note = el('p', 'imp-brand-hint');
            var a = el('a', 'imp-brand-link', 'Change it on the ' + (b.scope && b.scope.level === 'kingdom' ? 'kingdom' : 'park') + ' profile');
            a.href = profile;
            a.setAttribute('data-imp-guard', '');
            note.appendChild(a);
            meta.appendChild(note);
        }
        var core = C();
        var dl = core ? core.downloadFile(m) : (versions.full || null);
        var dlHref = dl ? safeHrefOrRoute(dl.master) : '';
        if (dlHref) {
            var link = el('a', 'imp-btn imp-btn-secondary imp-brand-dl');
            link.href = dlHref;
            link.setAttribute('download', '');
            link.appendChild(icon('fas fa-download'));
            link.appendChild(el('span', '', 'Download ' + (str(dl.ext).toUpperCase() || 'file')));
            meta.appendChild(link);
        }
        tile.appendChild(meta);
        return tile;
    }

    function renderMarks(ctx, body) {
        var b = ctx.brand;
        var marks = list(b.marks).filter(Boolean);
        var e = element(ctx, 'primary_mark', 'Marks', marks[0] ? marks[0].from : 'default');
        e.body.appendChild(el('p', 'imp-brand-hint', 'The first is the primary mark: use it unless a layout needs another.'));
        var grid = el('div', 'imp-brand-marks');
        var primaryHex = hexOk(list(b.palette)[0] && b.palette[0].hex);
        marks.forEach(function (m) { grid.appendChild(markTile(ctx, m, primaryHex)); });
        e.body.appendChild(grid);
        if (!marks.length) e.body.appendChild(empty('No marks yet.'));
        body.appendChild(e.box);
    }

    // ---- Fonts -----------------------------------------------------------

    function fontsUrl(ctx) { return (ctx.page && ctx.page.fontsUrl) || ''; }

    function applyFont(ctx, node, key) {
        var u = U();
        if (!u) return;
        u.loadFont(key, fontsUrl(ctx)).then(function (family) {
            node.style.fontFamily = '"' + String(family).replace(/"/g, '') + '", "Open Sans", sans-serif';
        });
    }

    function fontElement(ctx, key, title, slot, face, sample) {
        var e = element(ctx, key, title, slot && slot.from ? slot.from : 'default');
        var spec = el('div', 'imp-brand-font');
        spec.appendChild(sample);
        var meta = el('p', 'imp-brand-font-meta');
        meta.appendChild(el('span', 'imp-brand-font-name', face.label || 'Open Sans'));
        meta.appendChild(el('span', 'imp-brand-hint', fontSourceNote(face)));
        spec.appendChild(meta);
        e.body.appendChild(spec);
        applyFont(ctx, sample, face.key || 'open-sans');
        return e;
    }

    function renderFonts(ctx, body) {
        var b = ctx.brand, core = C();
        var fonts = b.fonts || {};
        var bf = core ? core.brandFonts(b) : { title: { key: 'open-sans', label: 'Open Sans' }, body: { key: 'open-sans', label: 'Open Sans' }, missing: false };
        var scope = b.scope || {};

        var word = el('div', 'imp-brand-font-sample is-title');
        if (str(scope.rank)) word.appendChild(el('span', 'imp-brand-wm-rank', scope.rank));
        word.appendChild(el('span', 'imp-brand-wm-name', str(scope.name) || str(scope.fullName)));
        body.appendChild(fontElement(ctx, 'font_title', 'Title font', fonts.title, bf.title, word).box);

        var about = core ? core.aboutStack(b, 'short') : [];
        var sentence = about.length ? firstSentence(about[0].text)
            : (str(scope.fullName) || 'Our group') + ' is part of Amtgard: foam fighting, crafts and community, every week.';
        var para = el('p', 'imp-brand-font-sample is-body', sentence);
        body.appendChild(fontElement(ctx, 'font_body', 'Body font', fonts.body, bf.body, para).box);

        if (bf.missing) body.appendChild(el('p', 'imp-brand-hint', 'A font set for this brand is not available here, so Open Sans is shown in its place.'));

        var note = str(fonts.note).trim();
        var ne = element(ctx, 'font_note', 'Font note', note ? fonts.noteFrom || null : null);
        if (note) ne.body.appendChild(el('p', 'imp-brand-text', note));
        hideIfEmpty(ctx, ne, !note, 'No font note.');
        body.appendChild(ne.box);
    }

    // ---- Words -----------------------------------------------------------

    function platformIcon(key) {
        var core = C();
        var row = core ? list(core.PLATFORMS).filter(function (p) { return p.key === key; })[0] : null;
        var ic = row ? row.icon : 'fa-link';
        return key === 'website' || !row ? 'fas ' + ic : 'fab ' + ic;
    }

    function safeHref(u) {
        var s = str(u).trim();
        return /^https?:\/\//i.test(s) ? s : '';
    }

    function renderWords(ctx, body) {
        var b = ctx.brand, core = C();
        var words = b.words || {};
        var scope = b.scope || {};

        // Name
        var ne = element(ctx, 'short_name', 'Name');
        var dl = el('dl', 'imp-brand-facts');
        dl.appendChild(el('dt', '', 'Official name'));
        dl.appendChild(el('dd', '', str(scope.fullName)));
        dl.appendChild(el('dt', '', 'Short name'));
        dl.appendChild(el('dd', '', str(scope.shortName) || str(scope.name)));
        ne.body.appendChild(dl);

        // Taglines (identity: one unit, nearest wins)
        var tags = list(words.taglines).filter(function (t) { return t && str(t.text).trim(); });
        var te = element(ctx, 'taglines', 'Taglines', tags[0] ? tags[0].from : null);
        if (tags.length) {
            var ul = el('ul', 'imp-brand-lines');
            tags.forEach(function (t) {
                var li = el('li', 'imp-brand-line');
                li.appendChild(el('span', 'imp-brand-line-text', t.text));
                li.appendChild(copyBtn(t.text, 'Copy', 'Copied the tagline', 'is-small', 'Copy the tagline ' + t.text));
                ul.appendChild(li);
            });
            te.body.appendChild(ul);
        }
        hideIfEmpty(ctx, te, !tags.length, 'No taglines yet.');

        // Hashtags (guidance)
        var hashtags = list(words.hashtags).filter(function (h) { return h && h.tag; });
        var he = element(ctx, 'hashtags', 'Hashtags');
        if (hashtags.length) {
            var all = core ? core.hashtagLine(b) : hashtags.map(function (h) { return '#' + h.tag; }).join(' ');
            he.body.appendChild(copyBtn(all, 'Copy all hashtags', 'Copied all hashtags', 'is-wide'));
            groupBySource(b, hashtags).forEach(function (g) {
                var grp = el('div', 'imp-brand-group');
                grp.appendChild(groupHead(b, g));
                var ul = el('ul', 'imp-brand-tags');
                g.items.forEach(function (h) {
                    var li = el('li', 'imp-brand-tag' + (h.required ? ' is-required' : ''));
                    li.appendChild(el('span', 'imp-brand-tag-text', '#' + h.tag));
                    li.appendChild(el('span', 'imp-brand-tag-kind', h.required ? 'Required' : 'Suggested'));
                    ul.appendChild(li);
                });
                grp.appendChild(ul);
                he.body.appendChild(grp);
            });
        }
        hideIfEmpty(ctx, he, !hashtags.length, 'No hashtags yet.');

        // Accounts (own only) and "Also tag" (ancestors')
        var handles = list(words.handles).filter(function (h) { return h && (h.handle || h.url); });
        var also = list(words.alsoTag).filter(function (h) { return h && (h.handle || h.url); });
        var ae = element(ctx, 'handles', 'Accounts');
        if (handles.length) {
            var acc = el('ul', 'imp-brand-accounts');
            handles.forEach(function (h) {
                var li = el('li', 'imp-brand-account');
                li.appendChild(icon(platformIcon(h.platform)));
                li.appendChild(el('span', 'imp-brand-account-pl', h.label || h.platform));
                var shown = h.handle ? '@' + h.handle : str(h.url);
                var href = safeHref(h.url);
                if (href) {
                    var a = el('a', 'imp-brand-link', shown);
                    a.href = href;
                    a.rel = 'noopener';
                    a.target = '_blank';
                    li.appendChild(a);
                } else {
                    li.appendChild(el('span', '', shown));
                }
                acc.appendChild(li);
            });
            ae.body.appendChild(acc);
        }
        if (also.length) {
            var ab = el('div', 'imp-brand-also');
            ab.appendChild(el('p', 'imp-brand-sub', 'Also tag'));
            groupBySource(b, also).forEach(function (g) {
                var grp = el('div', 'imp-brand-group');
                grp.appendChild(groupHead(b, g));
                var ul = el('ul', 'imp-brand-accounts');
                g.items.forEach(function (h) {
                    var li = el('li', 'imp-brand-account');
                    li.appendChild(icon(platformIcon(h.platform)));
                    li.appendChild(el('span', 'imp-brand-account-pl', h.label || h.platform));
                    li.appendChild(el('span', '', h.handle ? '@' + h.handle : str(h.url)));
                    ul.appendChild(li);
                });
                grp.appendChild(ul);
                ab.appendChild(grp);
            });
            ae.body.appendChild(ab);
        }
        hideIfEmpty(ctx, ae, !handles.length && !also.length, 'No accounts yet.');

        // Website (own, else the ORK profile's)
        var site = safeHref(words.website);
        var we = element(ctx, 'website', 'Website');
        if (site) {
            var p = el('p', 'imp-brand-website');
            var a = el('a', 'imp-brand-link', site);
            a.href = site;
            a.rel = 'noopener';
            a.target = '_blank';
            p.appendChild(a);
            if (words.websiteFrom === 'ork') p.appendChild(el('span', 'imp-brand-src', 'From the ORK profile'));
            we.body.appendChild(p);
        }
        hideIfEmpty(ctx, we, !site, 'No website yet.');

        // About (guidance: a stack, own first)
        var about = list(words.about).filter(function (r) { return r && (str(r.one).trim() || str(r.short).trim() || str(r.long).trim()); });
        var be = element(ctx, 'about', 'About');
        if (about.length) {
            var whole = (core ? core.aboutStack(b, 'short') : []).map(function (r) { return r.text; });
            if (!whole.length && core) whole = core.aboutStack(b, 'long').map(function (r) { return r.text; });
            if (whole.length) be.body.appendChild(copyBtn(whole.join('\n\n'), 'Copy the whole About section', 'Copied the About section', 'is-wide'));
            groupBySource(b, about).forEach(function (g) {
                g.items.forEach(function (r) {
                    var card = el('div', 'imp-brand-about');
                    var h = el('div', 'imp-brand-about-head');
                    h.appendChild(el('h4', '', 'About ' + str((b.sources || {})[r.from])));
                    var c = chip(b, r.from);
                    if (c) h.appendChild(c);
                    card.appendChild(h);
                    var one = str(r.one).trim(), short = str(r.short).trim(), long = str(r.long).trim();
                    if (one) card.appendChild(el('p', 'imp-brand-about-one', one));
                    if (short) card.appendChild(el('p', 'imp-brand-text', short));
                    if (long) {
                        var det = el('details', 'imp-brand-about-long');
                        det.appendChild(el('summary', '', 'The longer version'));
                        det.appendChild(el('p', 'imp-brand-text', long));
                        card.appendChild(det);
                    }
                    var actions = el('div', 'imp-brand-actions');
                    var main = short || long || one;
                    actions.appendChild(copyBtn(main, 'Copy', 'Copied the About text', 'is-small', 'Copy About ' + str((b.sources || {})[r.from])));
                    if (long && short) actions.appendChild(copyBtn(long, 'Copy the longer version', 'Copied the longer About text', 'is-small'));
                    card.appendChild(actions);
                    be.body.appendChild(card);
                });
            });
        }
        hideIfEmpty(ctx, be, !about.length, 'No About text yet.');

        // Required lines (guidance)
        var lines = list(words.requiredLines).filter(function (l) { return l && str(l.text).trim(); });
        var re = element(ctx, 'required_lines', 'Required lines');
        if (lines.length) {
            re.body.appendChild(el('p', 'imp-brand-hint', 'Lines to carry where they fit, such as on flyers and event posts.'));
            groupBySource(b, lines).forEach(function (g) {
                var grp = el('div', 'imp-brand-group');
                grp.appendChild(groupHead(b, g));
                var ul = el('ul', 'imp-brand-lines');
                g.items.forEach(function (l) {
                    var li = el('li', 'imp-brand-line');
                    li.appendChild(el('span', 'imp-brand-line-text', l.text));
                    li.appendChild(copyBtn(l.text, 'Copy', 'Copied the line', 'is-small', 'Copy the line ' + l.text));
                    ul.appendChild(li);
                });
                grp.appendChild(ul);
                re.body.appendChild(grp);
            });
        }
        hideIfEmpty(ctx, re, !lines.length, 'No required lines yet.');

        // DOM order is reading order and tab order: the short facts first, the About text last (B7).
        [ne, we, te, he, ae, re, be].forEach(function (e) { body.appendChild(e.box); });
    }

    // ---- Voice -----------------------------------------------------------

    function renderVoice(ctx, body) {
        var b = ctx.brand;
        var voice = b.voice || {};
        var vw = list(voice.words).filter(function (w) { return w && str(w.text).trim(); });
        var notes = list(voice.notes).filter(function (n) { return n && str(n.text).trim(); });
        var ve = element(ctx, 'voice', 'How we sound');
        groupBySource(b, vw.concat(notes)).forEach(function (g) {
            var grp = el('div', 'imp-brand-group');
            grp.appendChild(groupHead(b, g));
            var chips = g.items.filter(function (i) { return vw.indexOf(i) !== -1; });
            if (chips.length) {
                var ul = el('ul', 'imp-brand-voice-words');
                chips.forEach(function (w) { ul.appendChild(el('li', 'imp-brand-voice-word', w.text)); });
                grp.appendChild(ul);
            }
            g.items.filter(function (i) { return notes.indexOf(i) !== -1; }).forEach(function (n) {
                var p = el('p', 'imp-brand-text imp-brand-voice-note', n.text);
                if (n.internal) p.appendChild(internalBadge());
                grp.appendChild(p);
            });
            ve.body.appendChild(grp);
        });
        hideIfEmpty(ctx, ve, !vw.length && !notes.length, 'No voice words yet.');
        body.appendChild(ve.box);

        var rules = list(voice.rules).filter(function (r) { return r && str(r.text).trim(); });
        var re = element(ctx, 'rules', 'Do and don’t');
        if (rules.length) {
            var cols = el('div', 'imp-brand-rules');
            [['do', 'Do', 'fas fa-check'], ['dont', 'Don’t', 'fas fa-xmark']].forEach(function (k) {
                var col = el('div', 'imp-brand-rules-col is-' + k[0]);
                var h = el('h4', 'imp-brand-rules-h');
                h.appendChild(icon(k[2]));
                h.appendChild(el('span', '', k[1]));
                col.appendChild(h);
                var mine = rules.filter(function (r) { return (r.kind === 'dont' ? 'dont' : 'do') === k[0]; });
                var ul = el('ul', 'imp-brand-rules-list');
                groupBySource(b, mine).forEach(function (g) {
                    g.items.forEach(function (r) {
                        var li = el('li', 'imp-brand-rule');
                        li.appendChild(icon(k[2] + ' imp-brand-rule-icon'));
                        var t = el('span', 'imp-brand-rule-text', r.text);
                        li.appendChild(t);
                        var tagsWrap = el('span', 'imp-brand-rule-tags');
                        if (r.internal) tagsWrap.appendChild(internalBadge());
                        var c = chip(b, r.from);
                        if (c) tagsWrap.appendChild(c);
                        if (tagsWrap.firstChild) li.appendChild(tagsWrap);
                        ul.appendChild(li);
                    });
                });
                if (!mine.length) ul.appendChild(el('li', 'imp-brand-empty', 'None.'));
                col.appendChild(ul);
                cols.appendChild(col);
            });
            re.body.appendChild(cols);
        }
        hideIfEmpty(ctx, re, !rules.length, 'No rules yet.');
        body.appendChild(re.box);
    }

    // ---- Share -----------------------------------------------------------

    function say(ctx, text) {
        var s = ctx.status || doc.getElementById('imp-brand-status');
        if (s) {
            s.textContent = '';
            setTimeout(function () { s.textContent = String(text || ''); }, 30);
            return;
        }
        var u = U();
        if (u && typeof u.say === 'function') u.say(text);
    }

    function saveBytes(bytes, name, type) {
        var blob = new root.Blob([bytes], { type: type });
        var url = root.URL.createObjectURL(blob);
        var a = el('a', 'imp-bsr');
        a.href = url;
        a.download = name;
        doc.body.appendChild(a);
        a.click();
        doc.body.removeChild(a);
        setTimeout(function () { root.URL.revokeObjectURL(url); }, 30000);
    }

    function fileNames(brand) {
        var K = root.ImpBrandKit, core = C();
        if (K && typeof K.fileNames === 'function') return K.fileNames(brand);
        var s = core ? core.slug(brand && brand.scope ? brand.scope.shortName : '') : 'brand';
        return { sheet: s + '-brand-sheet.pdf', logos: s + '-logos.zip' };
    }

    function wireDownload(rootEl, btn, kind) {
        if (!btn || btn.getAttribute('data-brand-wired') === '1') return;
        btn.setAttribute('data-brand-wired', '1');
        btn.addEventListener('click', function () {
            var st = rootEl.impBrandState;
            if (!st || btn.getAttribute('aria-busy') === 'true') return;
            var ctx = st.ctx;
            var K = root.ImpBrandKit;
            var fn = K && (kind === 'sheet' ? K.sheetPdf : K.logoZip);
            if (typeof fn !== 'function') {
                say(ctx, 'Downloads aren’t ready. Reload the page and try again.');
                return;
            }
            var sw = rootEl.querySelector('#imp-brand-internal');
            var inc = ctx.audience !== 'public' && !!(sw && sw.checked);
            var name = fileNames(ctx.brand)[kind === 'sheet' ? 'sheet' : 'logos'];
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
            say(ctx, kind === 'sheet' ? 'Making your brand sheet…' : 'Gathering your logos…');
            var opts = kind === 'sheet' ? { includeInternal: inc, qr: (ctx.page && ctx.page.qr) || null } : { includeInternal: inc };
            var done = function () { btn.disabled = false; btn.removeAttribute('aria-busy'); };
            Promise.resolve().then(function () { return fn.call(K, ctx.brand, opts); }).then(function (bytes) {
                saveBytes(bytes, name, kind === 'sheet' ? 'application/pdf' : 'application/zip');
                say(ctx, 'Downloaded ' + name + '.');
                done();
            }, function () {
                say(ctx, kind === 'sheet' ? 'The brand sheet couldn’t be made. Please try again.'
                    : 'The logos couldn’t be gathered. Please try again.');
                done();
            });
        });
    }

    function renderShare(ctx, sec, body) {
        var b = ctx.brand;
        var tools = sec.querySelector('.imp-brand-share-tools');
        if (!tools) {
            tools = el('div', 'imp-brand-share-tools');
            var dls = el('div', 'imp-brand-downloads');
            var sheet = el('button', 'imp-btn imp-btn-primary');
            sheet.type = 'button';
            sheet.id = 'imp-brand-sheet-btn';
            sheet.appendChild(icon('fas fa-file-pdf'));
            sheet.appendChild(el('span', '', 'Download brand sheet (PDF)'));
            var logos = el('button', 'imp-btn imp-btn-secondary');
            logos.type = 'button';
            logos.id = 'imp-brand-logos-btn';
            logos.appendChild(icon('fas fa-file-zipper'));
            logos.appendChild(el('span', '', 'Download logos (zip)'));
            dls.appendChild(sheet);
            dls.appendChild(logos);
            tools.appendChild(dls);
            sec.insertBefore(tools, body);
        }
        wireDownload(ctx.root, tools.querySelector('#imp-brand-sheet-btn'), 'sheet');
        wireDownload(ctx.root, tools.querySelector('#imp-brand-logos-btn'), 'logos');

        var pub = b.public || {};
        var url = safeHref(pub.url);
        if (ctx.audience !== 'public' && pub.on && url) {
            var row = el('div', 'imp-brand-actions');
            var a = el('a', 'imp-brand-link', 'Open the public page');
            a.href = url;
            a.rel = 'noopener';
            a.target = '_blank';
            row.appendChild(a);
            row.appendChild(copyBtn(url, 'Copy link', 'Copied the link', 'is-small'));
            body.appendChild(row);
        }
        var press = ctx.page && safeHrefOrRoute(ctx.page.pressUrl);
        if (press) {
            var pp = el('p', 'imp-brand-hint');
            var pa = el('a', 'imp-brand-link', 'Press kit');
            pa.href = press;
            pa.setAttribute('data-imp-guard', '');
            pp.appendChild(el('span', '', 'Letters, photos and documents for the press are in the '));
            pp.appendChild(pa);
            pp.appendChild(el('span', '', '.'));
            body.appendChild(pp);
        }
    }

    /** A same-site route or an http(s) URL; '' for anything else (javascript:, data:). */
    function safeHrefOrRoute(u) {
        var s = str(u).trim();
        if (!s) return '';
        if (/^https?:\/\//i.test(s)) return s;
        return /^[a-z][a-z0-9+.\-]*:/i.test(s) || /^\/\//.test(s) ? '' : s;
    }

    // ---- render ----------------------------------------------------------

    function frame(rootEl, key, title, iconCls) {
        var sec = rootEl.querySelector('[data-brand-sec="' + key + '"]');
        if (!sec) {
            sec = el('section', 'imp-brand-sec');
            sec.setAttribute('data-brand-sec', key);
            var id = 'imp-brand-h-' + key;
            sec.setAttribute('aria-labelledby', id);
            var head = el('div', 'imp-brand-sec-head');
            var h2 = el('h2', '');
            h2.id = id;
            h2.appendChild(icon('fas ' + iconCls));
            h2.appendChild(doc.createTextNode(title));
            head.appendChild(h2);
            sec.appendChild(head);
            var foot = rootEl.querySelector('[data-brand-sec="foot"]');
            if (foot) rootEl.insertBefore(sec, foot);
            else rootEl.appendChild(sec);
        }
        var body = sec.querySelector('.imp-brand-sec-body');
        if (!body) {
            body = el('div', 'imp-brand-sec-body');
            sec.appendChild(body);
        }
        body.textContent = '';
        return { sec: sec, body: body };
    }

    function render(rootEl, brand, opts) {
        if (!rootEl || !doc) return rootEl;
        var o = opts || {};
        var b = brand && typeof brand === 'object' ? brand : {};
        var page = o.page || root.ImpBrandPage || {};
        var scope = b.scope || {};
        var ctx = {
            root: rootEl,
            brand: b,
            page: page,
            audience: o.audience === 'public' ? 'public' : 'member',
            canEdit: !!o.canEdit && typeof o.onEdit === 'function' && o.audience !== 'public',
            onEdit: o.onEdit,
            status: o.status || null,
            token: str(scope.token),
            shortName: str(scope.shortName) || str(scope.name) || 'this group'
        };
        rootEl.impBrandState = { ctx: ctx };
        rootEl.setAttribute('data-audience', ctx.audience);

        var draw = { colors: renderColors, marks: renderMarks, fonts: renderFonts, words: renderWords, voice: renderVoice };
        SECTIONS.forEach(function (s) {
            var f = frame(rootEl, s[0], s[1], s[2]);
            if (s[0] === 'share') renderShare(ctx, f.sec, f.body);
            else draw[s[0]](ctx, f.body);
        });

        var foot = rootEl.querySelector('[data-brand-sec="foot"]');
        if (!foot) {
            foot = el('footer', 'imp-brand-foot');
            foot.setAttribute('data-brand-sec', 'foot');
            rootEl.appendChild(foot);
        }
        foot.textContent = footerText(b, ctx.audience);
        foot.hidden = foot.textContent === '';
        return rootEl;
    }

    var api = {
        render: render,
        humanDate: humanDate,
        footerText: footerText,
        groupBySource: groupBySource,
        clearSpaceText: clearSpaceText,
        minSizeText: minSizeText,
        fontSourceNote: fontSourceNote,
        fillBackground: fillBackground,
        safeHrefOrRoute: safeHrefOrRoute,
        firstSentence: firstSentence
    };

    // Boot on a brand page: the page's config is the guard.
    if (doc && root.ImpBrandPage && typeof root.ImpBrandPage === 'object' && !root.ImpBrandPage.manualBoot) {
        var boot = function () {
            var r = doc.getElementById('imp-brand-root');
            if (r && !r.impBrandState) {
                render(r, root.ImpBrand, { audience: root.ImpBrandPage.audience, page: root.ImpBrandPage });
            }
        };
        if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', boot);
        else boot();
    }

    return api;
});
