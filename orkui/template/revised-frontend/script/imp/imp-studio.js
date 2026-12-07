/*
 * IMP post studio (Imp_studio.tpl).
 *
 * One canvas, edited in place: drag to pan the crop, wheel or pinch to zoom,
 * tap the banner title to type over it, tap the badge to move it. Each size
 * keeps its own crop. The preview draws the display rendition; exports draw
 * the master (fetched on the first export) through the same render code, so
 * the downloaded JPEG matches what was on screen.
 *
 * Reads window.ImpConfig {uir, csrf, scope, scopeName, photo, badge, phoenix,
 * events, eventId, fontsUrl, uploadUrl, studioUrl}. Needs ImpCore and ImpApi.
 */
(function () {
    'use strict';

    var C = window.ImpConfig;
    var Core = window.ImpCore;
    var Api = window.ImpApi;
    var canvas = document.getElementById('imp-canvas');
    if (!C || !Core || !Api || !canvas) return;
    Api.configure(C);

    var NAVY = '#14285a';
    var GONE = 'This photo is no longer available.';
    var CREDIT_TIP = "This photo's release requires credit on every post";
    var JPEG_Q = 0.92;
    var SIZE_KEYS = Object.keys(Core.SIZES);
    function groupOf(key) { return Core.SIZES[key].group; }
    function groupLabel(g) {
        for (var i = 0; i < Core.SIZE_GROUPS.length; i++) if (Core.SIZE_GROUPS[i].key === g) return Core.SIZE_GROUPS[i].label;
        return g;
    }
    var LOOKS = { none: 'Original', sepia: 'Sepia', bw: 'Black & white', tint: 'Tint' };
    // The union of the Scrollery's hands and signature hands
    // (system/lib/ork3/data/scroll-recipes.php) and the player-profile name
    // fonts (Playernew_index.tpl), plus the page's Open Sans.
    //   family: the name a local face is registered under here ('Imp …', so it
    //     can't clash with another stylesheet's @font-face); for Google faces
    //     the Google family itself.
    //   file: a woff2 under style/fonts/ (same-origin FontFace); google: loaded
    //     from the Google Fonts stylesheet the player page uses; neither: the
    //     page's own face.
    //   scale: scripts have small x-heights, so their title starts larger.
    // Faces load lazily: the one in use, and every sample when the Font
    // section is opened.
    var FONT_GROUPS = [
        { key: 'plain', label: 'Plain' },
        { key: 'roman', label: 'Roman & book' },
        { key: 'black', label: 'Blackletter & pen' },
        { key: 'script', label: 'Script' },
        { key: 'display', label: 'Display' }
    ];
    // cscale: the credit's own size factor. The credit is set in the chosen
    // face, so faces that are hard to read small (blackletter, condensed,
    // fine scripts) raise its start and floor; checked by eye at the 10px
    // floor of the Instagram landscape size.
    function face(key, label, file, group, scale, cscale) {
        return { key: key, label: label, family: 'Imp ' + label, file: file, google: false, weight: '400', group: group, scale: scale || 1, creditScale: cscale || scale || 1 };
    }
    function gface(key, label, group, scale, cscale) {
        return { key: key, label: label, family: label, file: null, google: true, weight: '400', group: group, scale: scale || 1, creditScale: cscale || scale || 1 };
    }
    var FONTS = [
        { key: 'open-sans', label: 'Open Sans', family: 'Open Sans', file: null, google: false, weight: '700', group: 'plain', scale: 1 },
        face('cinzel', 'Cinzel', 'Cinzel-Regular.woff2', 'roman'),
        face('cinzel-decorative', 'Cinzel Decorative', 'CinzelDecorative-Regular.woff2', 'roman'),
        face('marcellus-sc', 'Marcellus SC', 'MarcellusSC-Regular.woff2', 'roman'),
        face('cormorant-unicase', 'Cormorant Unicase', 'CormorantUnicase-Regular.woff2', 'roman'),
        face('eb-garamond', 'EB Garamond', 'EBGaramond-Regular.woff2', 'roman', 1.1),
        face('im-fell', 'IM Fell English', 'IMFellEnglish-Regular.woff2', 'roman'),
        face('luxurious-roman', 'Luxurious Roman', 'LuxuriousRoman-Regular.woff2', 'roman', 1, 1.1),
        gface('almendra', 'Almendra', 'roman'),
        face('grenze-gotisch', 'Grenze Gotisch', 'GrenzeGotisch-Regular.woff2', 'black', 1, 1.3),
        face('pirata-one', 'Pirata One', 'PirataOne-Regular.woff2', 'black', 1, 1.3),
        gface('unifraktur-maguntia', 'UnifrakturMaguntia', 'black', 1, 1.4),
        face('texturina', 'Texturina', 'Texturina-Regular.woff2', 'black', 1, 1.1),
        face('black-chancery', 'Black Chancery', 'BlackChancery.woff2', 'black', 1, 1.4),
        face('medieval-sharp', 'MedievalSharp', 'MedievalSharp-Regular.woff2', 'black', 1, 1.1),
        face('uncial-antiqua', 'Uncial Antiqua', 'UncialAntiqua-Regular.woff2', 'black', 1, 1.1),
        face('fondamento', 'Fondamento', 'Fondamento-Regular.woff2', 'black', 1, 1.1),
        face('eagle-lake', 'Eagle Lake', 'EagleLake-Regular.woff2', 'black', 1, 1.1),
        face('kings', 'Kings', 'Kings-Regular.woff2', 'black', 1, 1.3),
        face('new-rocker', 'New Rocker', 'NewRocker-Regular.woff2', 'black', 1, 1.2),
        face('great-vibes', 'Great Vibes', 'GreatVibes-Regular.woff2', 'script', 1.35, 1.6),
        face('pinyon-script', 'Pinyon Script', 'PinyonScript-Regular.woff2', 'script', 1.3, 1.6),
        face('alex-brush', 'Alex Brush', 'AlexBrush-Regular.woff2', 'script', 1.35, 1.6),
        face('allura', 'Allura', 'Allura-Regular.woff2', 'script', 1.4, 1.6),
        face('mrs-saint-delafield', 'Mrs Saint Delafield', 'MrsSaintDelafield-Regular.woff2', 'script', 1.45, 1.9),
        face('herr-von-muellerhoff', 'Herr Von Muellerhoff', 'HerrVonMuellerhoff-Regular.woff2', 'script', 1.5, 1.9),
        face('monsieur-la-doulaise', 'Monsieur La Doulaise', 'MonsieurLaDoulaise-Regular.woff2', 'script', 1.45, 1.9),
        face('cedarville-cursive', 'Cedarville Cursive', 'CedarvilleCursive-Regular.woff2', 'script', 1.2, 1.4),
        face('metamorphous', 'Metamorphous', 'Metamorphous-Regular.woff2', 'display'),
        face('amarante', 'Amarante', 'Amarante-Regular.woff2', 'display'),
        face('berkshire-swash', 'Berkshire Swash', 'BerkshireSwash-Regular.woff2', 'display'),
        face('macondo', 'Macondo', 'Macondo-Regular.woff2', 'display'),
        face('emilys-candy', 'Emilys Candy', 'EmilysCandy-Regular.woff2', 'display', 1, 1.1),
        face('mystery-quest', 'Mystery Quest', 'MysteryQuest-Regular.woff2', 'display', 1, 1.2),
        face('rye', 'Rye', 'Rye-Regular.woff2', 'display', 1, 1.1),
        face('creepster', 'Creepster', 'Creepster-Regular.woff2', 'display', 1, 1.3)
    ];
    // The credit is set in the chosen face too (the user's call), a little
    // heavier in Open Sans. Its size follows the face's scale, so a script or
    // blackletter credit never sits at a floor too small to read.
    function creditWeight(f) { return f.key === 'open-sans' ? '600' : f.weight; }
    // The same Google Fonts stylesheet the player profile uses for these two.
    var GOOGLE_CSS = 'https://fonts.googleapis.com/css2?family=UnifrakturMaguntia&family=Almendra&display=swap';

    function $(id) { return document.getElementById(id); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }
    function fontByKey(k) {
        for (var i = 0; i < FONTS.length; i++) if (FONTS[i].key === k) return FONTS[i];
        return FONTS[0];
    }
    function hexOk(v, dflt) { return /^#[0-9a-f]{6}$/i.test(String(v || '')) ? v : dflt; }

    var els = {
        studio: $('imp-studio'),
        q: $('imp-strip-q'),
        strip: $('imp-strip-list'),
        stripNote: $('imp-strip-note'),
        toolbar: $('imp-toolbar'),
        error: $('imp-studio-error'),
        box: $('imp-canvas-box'),
        area: $('imp-canvas-area'),
        empty: $('imp-stage-empty'),
        hint: $('imp-canvas-hint'),
        busy: $('imp-canvas-busy'),
        edit: $('imp-title-edit'),
        caption: $('imp-caption'),
        captionText: $('imp-caption-text'),
        captionCopy: $('imp-caption-copy'),
        status: $('imp-studio-status'),
        dl: $('imp-dl'),
        dlAll: $('imp-dl-all'),
        share: $('imp-share'),
        creditCtl: $('imp-credit-ctl')
    };
    var ctx = canvas.getContext('2d');

    // ---- state ----

    // Runtime state (images, busy flags) lives on S; everything the user
    // edits lives in S.doc, plain JSON-safe data, so it can be snapshotted
    // and restored whole (docSnapshot / docRestore: the hook for undo/redo).
    var S = {
        photo: null,           // {PhotoId, Title, Credit, CreditRequired, FocalX, FocalY, Width, Height, Status}
        display: null,         // HTMLImageElement (display rendition)
        looked: null,          // canvas: display with the look applied (preview source)
        master: null,          // ImageBitmap|HTMLImageElement, loaded on the first export
        masterFor: 0,          // photo id the master belongs to
        badge: null,           // {img, opaque, flat}
        editing: false,
        busy: false,
        lastLayout: null,      // the last frameLayout result drawn in the preview
        doc: newDoc()
    };
    function newDoc() {
        return {
            size: 'ig_square',
            crops: {},             // size key -> crop in master pixels
            look: { kind: 'none', tint: '#3a6db5', strength: 1, brightness: 0, contrast: 0 },
            layouts: {},           // size key -> the layout chosen on that size
            lastLayout: 'lower_third',
            sides: {},             // layout -> 'left'|'right' once moved; until then automatic
            shield: { size: 'M', placement: 'band', backing: 'none', color: '#ffffff', shadow: 'auto' },
            showName: true,
            band: 'M',
            border: { style: 'none', color: 'banner' },
            font: 'open-sans',
            fill: { mode: 'solid', c1: NAVY, c2: '#3a6db5', dir: 'across' },
            credit: true,
            title: '',
            titleTouched: false,
            fields: { subtitle: '', place: '', date: '', rank: '', award: '' }
        };
    }
    function docSnapshot() { return JSON.parse(JSON.stringify(S.doc)); }
    function docRestore(d) {
        S.doc = JSON.parse(JSON.stringify(d));
        syncControls();
        rebuildLooked();
        if (S.photo) { fitCanvas(); draw(); }
    }

    function size() { return Core.SIZES[S.doc.size]; }
    function creditText() {
        var c = S.photo ? String(S.photo.Credit || '').trim() : '';
        return c ? Core.creditLine(c) : '';
    }
    function creditRequired() {
        return !!S.photo && Core.creditRequired({ credit_required: S.photo.CreditRequired ? 1 : 0 });
    }
    function showCredit() { return !!creditText() && (creditRequired() || S.doc.credit); }

    function show(el, on) { if (el) el.hidden = !on; }
    function say(text) { if (els.status) els.status.textContent = text || ''; }
    function setError(text) {
        if (!els.error) return;
        if (text) {
            els.error.innerHTML = '<i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>' + esc(text) + '</span>';
            els.error.hidden = false;
        } else {
            els.error.innerHTML = '';
            els.error.hidden = true;
        }
    }

    // ---- fonts ----

    var fontState = {};   // key -> 'loading' | 'ready' | 'failed'
    var fontWaiters = {};

    function fontCss(f, px, weight) {
        return (weight || f.weight) + ' ' + px + 'px "' + f.family + '", "Open Sans", Helvetica, Arial, sans-serif';
    }

    var googleCss = null;
    function googleStylesheet() {
        if (googleCss) return googleCss;
        googleCss = new Promise(function (resolve) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = GOOGLE_CSS;
            link.onload = resolve;
            link.onerror = resolve;   // the face then fails to load and falls back to Open Sans
            document.head.appendChild(link);
        });
        return googleCss;
    }

    function loadFont(key) {
        var f = fontByKey(key);
        if (fontState[key] === 'ready' || fontState[key] === 'failed') return Promise.resolve();
        if (fontWaiters[key]) return fontWaiters[key];
        fontState[key] = 'loading';
        var p;
        if (f.file && window.FontFace && document.fonts) {
            var ff = new FontFace(f.family, 'url("' + C.fontsUrl + f.file + '") format("woff2")', { weight: f.weight, style: 'normal' });
            document.fonts.add(ff);
            p = ff.load().then(function () { return document.fonts.load(fontCss(f, 40)); });
        } else if (f.google && document.fonts && document.fonts.load) {
            p = googleStylesheet().then(function () { return document.fonts.load(fontCss(f, 40)); }).then(function (list) {
                if (!list || !list.length) throw new Error('font');
            });
        } else if (document.fonts && document.fonts.load) {
            p = document.fonts.load(fontCss(f, 40));
        } else {
            p = Promise.resolve();
        }
        fontWaiters[key] = p.then(function () { fontState[key] = 'ready'; }, function () { fontState[key] = 'failed'; });
        return fontWaiters[key];
    }

    // ---- images ----

    function loadImage(url) {
        return new Promise(function (resolve, reject) {
            var img = new Image();
            img.decoding = 'async';
            img.onload = function () { resolve(img); };
            img.onerror = function () { reject(new Error('image')); };
            img.src = url;
        });
    }

    // A badge whose corners are solid (a JPEG device on a white ground) is
    // drawn on a rounded plate; a transparent one is drawn free-standing.
    function isOpaque(img) {
        try {
            var c = document.createElement('canvas');
            c.width = 32; c.height = 32;
            var x = c.getContext('2d');
            x.drawImage(img, 0, 0, 32, 32);
            var d = x.getImageData(0, 0, 32, 32).data;
            var idx = [0, 31, 31 * 32, 32 * 32 - 1];
            for (var i = 0; i < idx.length; i++) if (d[idx[i] * 4 + 3] < 250) return false;
            return true;
        } catch (e) {
            return true;
        }
    }

    // Most kingdom and park heraldry is a JPEG device on a white ground. When
    // all four corners are near-white, the white connected to the edges is
    // keyed out (white inside the device is not touched), with a soft rim, so
    // the device stands free on the banner. Returns a canvas, or null.
    function keyWhiteGround(img) {
        try {
            var w = img.naturalWidth, h = img.naturalHeight;
            var sc = Math.min(1, 900 / Math.max(w, h));
            w = Math.max(1, Math.round(w * sc));
            h = Math.max(1, Math.round(h * sc));
            var c = document.createElement('canvas');
            c.width = w; c.height = h;
            var x = c.getContext('2d', { willReadFrequently: true });
            x.drawImage(img, 0, 0, w, h);
            var id = x.getImageData(0, 0, w, h), d = id.data;
            var minc = function (i) { return Math.min(d[i * 4], d[i * 4 + 1], d[i * 4 + 2]); };
            var corners = [0, w - 1, (h - 1) * w, h * w - 1];
            for (var k = 0; k < 4; k++) if (minc(corners[k]) < 230) return null;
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
            x.putImageData(id, 0, 0);
            return c;
        } catch (e) {
            return null;
        }
    }

    function loadBadge() {
        return loadImage(C.badge).catch(function () {
            return C.phoenix && C.phoenix !== C.badge ? loadImage(C.phoenix) : null;
        }).then(function (img) {
            if (!img) { S.badge = null; return; }
            var opaque = isOpaque(img);
            var keyed = opaque ? keyWhiteGround(img) : null;
            S.badge = keyed ? { img: keyed, opaque: false } : { img: img, opaque: opaque };
        }, function () { S.badge = null; });
    }

    // Root-relative, like the badge: a www/apex, http(s) or proxy origin
    // mismatch in C.uir can then never taint the canvas or fail CORS.
    var UIR_PATH = (function () {
        try { var u = new URL(C.uir, window.location.href); return u.pathname + u.search; } catch (e) { return C.uir; }
    })();
    function fileUrl(id, variant) { return UIR_PATH + 'Imp/file/' + id + '.' + variant; }

    // An Error whose message is written for the user (failExport shows only these).
    function userError(msg) { var e = new Error(msg); e.user = true; return e; }
    var RETRY = "Couldn't load the photo. Check your connection and try again.";

    // ---- looks ----

    function lookIsNeutral(l) {
        return (l.kind === 'none' || !(l.strength > 0)) && !l.brightness && !l.contrast;
    }

    function rebuildLooked() {
        if (!S.display) { S.looked = null; return; }
        var w = S.display.naturalWidth, h = S.display.naturalHeight;
        var c = S.looked && S.looked.width === w && S.looked.height === h ? S.looked : document.createElement('canvas');
        c.width = w; c.height = h;
        var x = c.getContext('2d', { willReadFrequently: true });
        x.drawImage(S.display, 0, 0);
        if (!lookIsNeutral(S.doc.look)) {
            var data = x.getImageData(0, 0, w, h);
            Core.applyLook(data.data, S.doc.look);
            x.putImageData(data, 0, 0);
        }
        S.looked = c;
    }

    // ---- layout (output pixels; the same for preview and export) ----

    // Roles (ImpCore.frameLayout): title, name, capsname, day in the chosen face; credit
    // and sub (subtitle, place, award) in it a little heavier for Open Sans;
    // rank (and the date's month) in Open Sans caps, tracked, measured glyph by
    // glyph exactly as drawText sets it (ImpCore adds the tracking).
    function roleWeight(f, role) { return role === 'credit' || role === 'sub' ? creditWeight(f) : null; }
    function rankCss(px) { return '700 ' + px + 'px "Open Sans", Helvetica, Arial, sans-serif'; }
    function glyphsWidth(c, text) {
        var w = 0;
        for (var i = 0; i < text.length; i++) w += c.measureText(text.charAt(i)).width;
        return w;
    }
    function measureWith(c) {
        var f = fontByKey(S.doc.font);
        return function (text, px, role) {
            if (role === 'rank') { c.font = rankCss(px); return glyphsWidth(c, text); }
            // The crest card's name line: tracked caps in the chosen face.
            if (role === 'capsname') { c.font = fontCss(f, px); return glyphsWidth(c, text); }
            c.font = fontCss(f, px, roleWeight(f, role));
            return c.measureText(text).width;
        };
    }

    function layoutInfo(key) {
        for (var i = 0; i < Core.LAYOUTS.length; i++) if (Core.LAYOUTS[i].key === key) return Core.LAYOUTS[i];
        return Core.LAYOUTS[0];
    }
    function hasTitle(lay) { return layoutInfo(lay).fields.indexOf('title') >= 0; }

    // Each size keeps its own layout once one is chosen on it; until then it
    // takes its own default (the profile picture: no frame) or the last
    // layout chosen anywhere.
    function layoutFor(key) {
        var d = S.doc;
        return d.layouts[key] || Core.SIZES[key].frame || d.lastLayout;
    }
    function curLayout() { return layoutFor(S.doc.size); }
    function setLayout(v) {
        S.doc.lastLayout = v;
        S.doc.layouts[S.doc.size] = v;
    }
    // The badge (or panel) side: where it was moved to for this layout, else
    // away from the photo's focal point as it falls in this size's crop.
    function sideFor(lay, key) {
        var s = S.doc.sides[lay];
        if (s === 'left' || s === 'right') return s;
        return S.photo ? Core.autoSide(cropFor(key), S.photo.FocalX, S.photo.Width) : 'left';
    }

    function wordmark() {
        var w = C.wordmark || {};
        var name = String(w.name || C.scopeName || '').trim();
        return name ? { rank: String(w.rank || ''), name: name } : null;
    }

    var MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
    /** 'YYYY-MM-DD' -> {day: '14', mon: 'JUN'}, or null */
    function dateParts(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || '');
        return m ? { day: String(+m[3]), mon: MONTHS[+m[2] - 1] || '' } : null;
    }

    function layout(c, key) {
        var im = S.badge && S.badge.img;
        var lay = layoutFor(key);
        var d = S.doc, f = fontByKey(d.font);
        return Core.frameLayout(key, lay, {
            title: d.title,
            subtitle: d.fields.subtitle,
            place: d.fields.place,
            date: dateParts(d.fields.date),
            rank: d.fields.rank,
            award: d.fields.award,
            credit: showCredit() ? creditText() : '',
            side: sideFor(lay, key),
            badge: im ? { w: im.naturalWidth || im.width, h: im.naturalHeight || im.height } : null,
            shield: d.shield,
            wordmark: d.showName ? wordmark() : null,
            band: d.band,
            border: d.border.style,
            titleScale: f.scale,
            creditScale: f.creditScale || f.scale
        }, measureWith(c));
    }

    function fillStops() {
        var f = S.doc.fill;
        return f.mode === 'gradient' ? [hexOk(f.c1, NAVY), hexOk(f.c2, NAVY)] : [hexOk(f.c1, NAVY)];
    }

    // ---- drawing ----

    // The banner colour over a rect (band, panel, plate or the crest card's tint).
    function fillFor(c, r) {
        var f = S.doc.fill;
        if (f.mode !== 'gradient') return hexOk(f.c1, NAVY);
        var g;
        if (f.dir === 'diagonal') {
            var t = (r.w + r.h) / 2;
            g = c.createLinearGradient(r.x, r.y, r.x + t, r.y + t);
        } else {
            g = c.createLinearGradient(r.x, 0, r.x + r.w, 0);
        }
        g.addColorStop(0, hexOk(f.c1, NAVY));
        g.addColorStop(1, hexOk(f.c2, NAVY));
        return g;
    }

    function roundRect(c, x, y, w, h, r) {
        c.beginPath();
        c.moveTo(x + r, y);
        c.arcTo(x + w, y, x + w, y + h, r);
        c.arcTo(x + w, y + h, x, y + h, r);
        c.arcTo(x, y + h, x, y, r);
        c.arcTo(x, y, x + w, y, r);
        c.closePath();
    }

    // The photo in its region (the whole canvas, or beside a panel), at the
    // size crop's scale and centred on it. The crest card draws it soft: small,
    // then scaled back up. src: the preview's display canvas or the master;
    // scale: source pixels per photo pixel.
    var blurCanvas = null;
    function drawPhoto(c, key, L, src, scale) {
        var R = L.photo;
        var sc = Core.regionCrop(cropFor(key), L.W, L.H, R, { x: S.photo.FocalX * S.photo.Width, y: S.photo.FocalY * S.photo.Height });
        c.imageSmoothingEnabled = true;
        c.imageSmoothingQuality = 'high';
        if (!L.blur) {
            c.drawImage(src, sc.x * scale, sc.y * scale, sc.w * scale, sc.h * scale, R.x, R.y, R.w, R.h);
            return;
        }
        var tw = Math.max(8, Math.round(R.w / 28)), th = Math.max(8, Math.round(R.h / 28));
        if (!blurCanvas) blurCanvas = document.createElement('canvas');
        blurCanvas.width = tw * 4; blurCanvas.height = th * 4;
        var b = blurCanvas.getContext('2d');
        b.imageSmoothingQuality = 'high';
        b.drawImage(src, sc.x * scale, sc.y * scale, sc.w * scale, sc.h * scale, 0, 0, tw, th);
        b.drawImage(blurCanvas, 0, 0, tw, th, 0, 0, tw * 4, th * 4);
        c.drawImage(blurCanvas, 0, 0, tw * 4, th * 4, R.x, R.y, R.w, R.h);
    }

    // Text colour by what it sits on: the banner colour (white or near-black,
    // the worst gradient stop decides, a halo when neither reads well), the
    // photo (white, dark shadow), the crest card's tint (readable on the colour,
    // always with a halo) or the date tile (the banner colour on the ink).
    function inkFor(kind) {
        var r;
        if (kind === 'photo') return { color: '#ffffff', halo: 'rgba(0,0,0,0.7)' };
        if (kind === 'tile') return { color: hexOk(S.doc.fill.c1, NAVY), halo: null };
        r = Core.readableText(kind === 'tint' ? [hexOk(S.doc.fill.c1, NAVY)] : fillStops());
        var halo = r.color === '#ffffff' ? 'rgba(0,0,0,0.6)' : 'rgba(255,255,255,0.7)';
        return { color: r.color, halo: kind === 'tint' || r.shadow ? halo : null };
    }

    function drawBlock(c, b, L, k, lines) {
        var f = fontByKey(S.doc.font);
        var ink = inkFor(b.ink);
        lines = lines || b.lines;
        c.save();
        c.fillStyle = ink.color;
        c.textBaseline = 'alphabetic';
        if (ink.halo) {
            c.shadowColor = ink.halo;
            c.shadowBlur = 6 * L.s * k;
            c.shadowOffsetY = 1 * L.s * k;
        }
        var i, y;
        if (b.track) {
            // Tracked caps: set glyph by glyph, as measured (Open Sans, or the
            // chosen face for the crest card's name line).
            c.font = b.face === 'display' ? fontCss(f, b.px) : rankCss(b.px);
            c.textAlign = 'left';
            var tr = b.track * b.px;
            for (i = 0; i < lines.length; i++) {
                var t = lines[i];
                var w = glyphsWidth(c, t) + tr * Math.max(0, t.length - 1);
                var x = b.align === 'right' ? b.x - w : (b.align === 'center' ? b.x - w / 2 : b.x);
                y = b.top + b.px * 0.92 + i * b.lineH;
                for (var j = 0; j < t.length; j++) {
                    c.fillText(t.charAt(j), x, y);
                    x += c.measureText(t.charAt(j)).width + tr;
                }
            }
        } else {
            var role = b.role === 'credit' ? 'credit' : (b.role === 'subtitle' || b.role === 'place' || b.role === 'award' ? 'sub' : 'title');
            c.font = fontCss(f, b.px, roleWeight(f, role));
            c.textAlign = b.align;
            for (i = 0; i < lines.length; i++) c.fillText(lines[i], b.x, b.top + b.px * 0.92 + i * b.lineH);
        }
        c.restore();
    }

    // k = device pixels per output pixel: canvas shadows ignore the transform.
    function badgeShadow(c, L, k, on) {
        if (on) {
            c.shadowColor = 'rgba(0,0,0,0.2)';
            c.shadowBlur = 12 * L.s * k;
            c.shadowOffsetY = 3 * L.s * k;
        } else {
            c.shadowColor = 'transparent';
        }
    }
    function shadowOn() {
        var sh = S.doc.shield.shadow;
        return sh === 'soft' || (sh !== 'off' && !!(S.badge && S.badge.flat));
    }
    function drawBadge(c, L, k) {
        var b = L.badge;
        if (!b || !S.badge) return;
        var soft = shadowOn();
        var col = hexOk(S.doc.shield.color, '#ffffff');
        c.save();
        c.globalAlpha = b.alpha || 1;
        if (b.backing === 'disc' || b.backing === 'ring') {
            var r = Math.min(b.w, b.h) / 2, cx = b.x + b.w / 2, cy = b.y + b.h / 2;
            c.beginPath();
            if (b.backing === 'disc') {
                c.arc(cx, cy, r, 0, Math.PI * 2);
                c.fillStyle = col;
                badgeShadow(c, L, k, soft);
                c.fill();
            } else {
                var lw = Math.max(2, 2.5 * L.s);
                c.arc(cx, cy, r - lw / 2, 0, Math.PI * 2);
                c.lineWidth = lw;
                c.strokeStyle = col;
                c.stroke();
            }
        } else if (b.backing === 'plate') {
            roundRect(c, b.x, b.y, b.w, b.h, Math.min(b.w, b.h) * 0.14);
            c.fillStyle = col;
            badgeShadow(c, L, k, soft);
            c.fill();
        }
        // On a disc or plate the shadow belongs to the backing.
        badgeShadow(c, L, k, soft && b.backing !== 'disc' && b.backing !== 'plate');
        var a = b.art;
        if (S.badge.opaque) {
            var rr = Math.min(a.w, a.h) * 0.14;
            roundRect(c, a.x, a.y, a.w, a.h, rr);
            c.fillStyle = '#fff';
            c.fill();
            c.shadowColor = 'transparent';
            c.save();
            roundRect(c, a.x, a.y, a.w, a.h, rr);
            c.clip();
            c.drawImage(S.badge.img, a.x, a.y, a.w, a.h);
            c.restore();
            roundRect(c, a.x, a.y, a.w, a.h, rr);
            c.lineWidth = 4 * L.s;
            c.strokeStyle = '#fff';
            c.stroke();
        } else {
            c.drawImage(S.badge.img, a.x, a.y, a.w, a.h);
        }
        c.restore();
    }

    function borderColor() {
        var v = S.doc.border.color;
        return v === 'white' ? '#ffffff' : (v === 'black' ? '#111111' : hexOk(S.doc.fill.c1, NAVY));
    }
    // The inset rule (thin, double) or mat, half a grid margin in; a circle on
    // the profile picture. Drawn under the text and the badge, so the crest
    // can break over it.
    function drawBorder(c, L) {
        var B = L.border;
        if (!B) return;
        c.save();
        c.strokeStyle = c.fillStyle = borderColor();
        if (B.style === 'mat') {
            c.beginPath();
            c.rect(0, 0, L.W, L.H);
            if (B.circle) c.arc(L.W / 2, L.H / 2, Math.min(L.W, L.H) / 2 - B.inset, 0, Math.PI * 2, true);
            else c.rect(B.inset, B.inset, L.W - 2 * B.inset, L.H - 2 * B.inset);
            c.fill('evenodd');
        } else {
            var lines = B.style === 'double' ? [B.inset, B.inset + B.lw + B.gap] : [B.inset];
            c.lineWidth = B.lw;
            lines.forEach(function (d) {
                var o = d + B.lw / 2;
                c.beginPath();
                if (B.circle) c.arc(L.W / 2, L.H / 2, Math.min(L.W, L.H) / 2 - o, 0, Math.PI * 2);
                else c.rect(o, o, L.W - 2 * o, L.H - 2 * o);
                c.stroke();
            });
        }
        c.restore();
    }

    // Draws the frame over a photo already on the canvas: fills, the award
    // card's rule, the border, the date tile, the text, then the badge.
    function drawFrame(c, L, k, preview) {
        L.fills.forEach(function (f) {
            c.save();
            if (f.kind === 'tint') c.globalAlpha = f.alpha;
            c.fillStyle = fillFor(c, f);
            if (f.r) { roundRect(c, f.x, f.y, f.w, f.h, f.r); c.fill(); } else c.fillRect(f.x, f.y, f.w, f.h);
            c.restore();
        });
        L.rules.forEach(function (r) {
            c.save();
            c.strokeStyle = inkFor('fill').color;
            c.globalAlpha = 0.55;
            c.lineWidth = Math.max(1.5, 2 * L.s);
            c.strokeRect(r.x, r.y, r.w, r.h);
            c.restore();
        });
        drawBorder(c, L);
        if (L.tile) {
            c.save();
            c.fillStyle = inkFor('fill').color;
            roundRect(c, L.tile.x, L.tile.y, L.tile.w, L.tile.h, L.tile.w * 0.08);
            c.fill();
            c.restore();
        }
        L.texts.forEach(function (b) {
            if (b === L.title && preview && S.editing) return;
            drawBlock(c, b, L, k);
        });
        // An empty title shows where to tap, in the preview only.
        if (preview && L.title && !L.title.lines.length && !S.editing) {
            c.save();
            c.globalAlpha = 0.65;
            drawBlock(c, L.title, L, k, ['Tap to add a title']);
            c.restore();
        }
        drawBadge(c, L, k);
    }

    // Preview-only guides, drawn after the frame and never in an export: the
    // YouTube safe area, the X header's profile picture, and the circle a
    // profile picture is cropped to.
    function drawGuides(c, key, k) {
        var z = Core.SIZES[key];
        if (z.safe) {
            var b = Core.contentBox(key);
            c.save();
            c.fillStyle = 'rgba(0,0,0,0.35)';
            c.fillRect(0, 0, z.w, b.y);
            c.fillRect(0, b.y + b.h, z.w, z.h - b.y - b.h);
            c.fillRect(0, b.y, b.x, b.h);
            c.fillRect(b.x + b.w, b.y, z.w - b.x - b.w, b.h);
            c.setLineDash([12, 8]);
            c.lineWidth = 2 / k;
            c.strokeStyle = 'rgba(255,255,255,0.9)';
            c.strokeRect(b.x, b.y, b.w, b.h);
            c.restore();
        }
        var A = Core.avoidRect(key);
        if (A) {
            // X shows the profile picture over the header's bottom-left
            // (ImpCore.avoidRect keeps text and the badge out of it).
            var ar = Math.min(A.w, A.h * 2) / 2;
            c.save();
            c.beginPath();
            c.arc(A.x + A.w / 2, A.y + A.h, ar, 0, Math.PI * 2);
            c.fillStyle = 'rgba(0,0,0,0.45)';
            c.fill();
            c.setLineDash([12, 8]);
            c.lineWidth = 2 / k;
            c.strokeStyle = 'rgba(255,255,255,0.9)';
            c.stroke();
            c.restore();
        }
        if (z.circle) {
            var r = Math.min(z.w, z.h) / 2;
            c.save();
            c.beginPath();
            c.rect(0, 0, z.w, z.h);
            c.arc(z.w / 2, z.h / 2, r, 0, Math.PI * 2, true);
            c.fillStyle = 'rgba(0,0,0,0.55)';
            c.fill('evenodd');
            c.beginPath();
            c.arc(z.w / 2, z.h / 2, r, 0, Math.PI * 2);
            c.setLineDash([12, 8]);
            c.lineWidth = 2 / k;
            c.strokeStyle = 'rgba(255,255,255,0.9)';
            c.stroke();
            c.restore();
        }
    }

    // ---- preview ----

    var view = { cssW: 0, cssH: 0, k: 1 };
    var rafId = 0;

    function cropFor(key) {
        if (!S.doc.crops[key]) {
            var z = Core.SIZES[key];
            S.doc.crops[key] = Core.initialCrop(S.photo.Width, S.photo.Height, z.w, z.h, S.photo.FocalX, S.photo.FocalY);
        }
        return S.doc.crops[key];
    }

    function fitCanvas() {
        if (!S.photo || els.box.hidden) return;
        var z = size();
        var areaW = els.area.clientWidth - (parseFloat(getComputedStyle(els.area).paddingLeft) || 0) * 2;
        // The canvas takes the centre column: as wide as the column, and as tall as
        // the first screen leaves under the page header (the tools live in the
        // sticky right sidebar, so nothing sits above it). 360px floor.
        var areaCs = getComputedStyle(els.area);
        var areaTop = els.area.getBoundingClientRect().top + window.pageYOffset;
        var below = (parseFloat(areaCs.paddingTop) || 0) + (parseFloat(areaCs.paddingBottom) || 0)
            + (els.hint && !els.hint.hidden ? els.hint.offsetHeight + 12 : 0) + 16;
        // 10% over the first-screen fit: a short scroll shows the rest while the
        // sticky sidebar (edit tools + exports) stays in view beside it.
        var maxH = Math.max(360, Math.min((window.innerHeight - areaTop - below) * 1.1, 1400));
        if (isSheet()) maxH = Math.max(260, window.innerHeight * 0.62);
        var w = Math.max(160, Math.min(areaW, 1600));
        var h = w * z.h / z.w;
        if (h > maxH) { h = maxH; w = h * z.w / z.h; }
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        view.cssW = Math.round(w);
        view.cssH = Math.round(h);
        canvas.style.width = view.cssW + 'px';
        canvas.style.height = view.cssH + 'px';
        canvas.width = Math.round(view.cssW * dpr);
        canvas.height = Math.round(view.cssH * dpr);
        view.k = canvas.width / z.w;
    }

    function draw() {
        rafId = 0;
        if (!S.photo || !S.display) return;
        var z = size();
        var r = S.display.naturalWidth / S.photo.Width;
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.setTransform(view.k, 0, 0, view.k, 0, 0);
        var L = layout(ctx, S.doc.size);
        drawPhoto(ctx, S.doc.size, L, S.looked || S.display, r);
        drawFrame(ctx, L, view.k, true);
        drawGuides(ctx, S.doc.size, view.k);
        S.lastLayout = L;
        canvas.setAttribute('aria-label', 'Post preview, ' + z.label + ': ' + (S.doc.title || S.photo.Title || 'untitled')
            + (L.credit ? '. ' + L.credit.lines.join(' ') : ''));
        if (S.editing) placeEditor();
    }

    function redraw() { if (!rafId) rafId = window.requestAnimationFrame(draw); }

    var lookTimer = 0;
    function lookChanged() {
        updateToolValues();
        if (lookTimer) return;
        lookTimer = window.requestAnimationFrame(function () {
            lookTimer = 0;
            rebuildLooked();
            redraw();
        });
    }

    // ---- canvas gestures ----

    var pointers = {};
    var gesture = null;

    function toOutput(ev) {
        var rect = canvas.getBoundingClientRect();
        var z = size();
        return { x: (ev.clientX - rect.left) * z.w / rect.width, y: (ev.clientY - rect.top) * z.h / rect.height };
    }
    function inBox(p, b, slop) {
        slop = slop || 0;
        return !!b && p.x >= b.x - slop && p.x <= b.x + b.w + slop && p.y >= b.y - slop && p.y <= b.y + b.h + slop;
    }
    function hit(p) {
        var L = S.lastLayout;
        if (!L) return null;
        if (L.badge && inBox(p, L.badge, 0)) return 'badge';
        // The title's whole column (in a band: the band beside the badge) opens it, not just the glyphs.
        if (L.title && L.title.hit && inBox(p, L.title.hit, 12 * L.s)) return 'title';
        return null;
    }

    function panBy(dxCss, dyCss) {
        var crop = cropFor(S.doc.size);
        S.doc.crops[S.doc.size] = Core.panCrop(crop, -dxCss * crop.w / view.cssW, -dyCss * crop.h / view.cssH, S.photo.Width, S.photo.Height);
        redraw();
    }
    function zoomAt(factor, clientX, clientY) {
        var crop = cropFor(S.doc.size);
        var z = size();
        var rect = canvas.getBoundingClientRect();
        var fx = clientX == null ? 0.5 : clamp((clientX - rect.left) / rect.width, 0, 1);
        var fy = clientY == null ? 0.5 : clamp((clientY - rect.top) / rect.height, 0, 1);
        S.doc.crops[S.doc.size] = Core.zoomCrop(crop, factor, crop.x + fx * crop.w, crop.y + fy * crop.h, S.photo.Width, S.photo.Height, z.w, z.h);
        redraw();
    }

    canvas.addEventListener('pointerdown', function (ev) {
        if (!S.photo || S.editing) return;
        if (ev.pointerType === 'mouse' && ev.button !== 0) return;
        canvas.setPointerCapture(ev.pointerId);
        canvas.style.cursor = '';
        pointers[ev.pointerId] = { x: ev.clientX, y: ev.clientY };
        var ids = Object.keys(pointers);
        if (ids.length === 1) {
            gesture = { kind: 'pan', sx: ev.clientX, sy: ev.clientY, lx: ev.clientX, ly: ev.clientY, t: Date.now(), moved: false };
            canvas.classList.add('is-dragging');
        } else if (ids.length === 2) {
            var a = pointers[ids[0]], b = pointers[ids[1]];
            gesture = { kind: 'pinch', d: Math.hypot(a.x - b.x, a.y - b.y) || 1, moved: true };
        }
    });
    canvas.addEventListener('pointermove', function (ev) {
        if (!S.photo) return;
        if (!pointers[ev.pointerId]) {
            if (ev.pointerType === 'mouse' && !S.editing) {
                var h = hit(toOutput(ev));
                canvas.style.cursor = h === 'title' ? 'text' : (h === 'badge' ? 'pointer' : '');
            }
            return;
        }
        pointers[ev.pointerId] = { x: ev.clientX, y: ev.clientY };
        if (!gesture) return;
        if (gesture.kind === 'pan') {
            if (Math.abs(ev.clientX - gesture.sx) > 5 || Math.abs(ev.clientY - gesture.sy) > 5) gesture.moved = true;
            if (gesture.moved) panBy(ev.clientX - gesture.lx, ev.clientY - gesture.ly);
            gesture.lx = ev.clientX;
            gesture.ly = ev.clientY;
        } else if (gesture.kind === 'pinch') {
            var ids = Object.keys(pointers);
            if (ids.length < 2) return;
            var a = pointers[ids[0]], b = pointers[ids[1]];
            var d = Math.hypot(a.x - b.x, a.y - b.y) || 1;
            zoomAt(d / gesture.d, (a.x + b.x) / 2, (a.y + b.y) / 2);
            gesture.d = d;
        }
    });
    function endPointer(ev) {
        if (!pointers[ev.pointerId]) return;
        delete pointers[ev.pointerId];
        var g = gesture;
        if (!Object.keys(pointers).length) {
            gesture = null;
            canvas.classList.remove('is-dragging');
            if (g && g.kind === 'pan' && !g.moved && ev.type === 'pointerup' && Date.now() - g.t < 600) {
                var h = hit(toOutput(ev));
                if (h === 'badge') flipBadge();
                else if (h === 'title') openEditor();
            }
        } else if (g && g.kind === 'pinch') {
            // One finger left: carry on panning from where it is.
            var id = Object.keys(pointers)[0];
            gesture = { kind: 'pan', sx: 0, sy: 0, lx: pointers[id].x, ly: pointers[id].y, t: 0, moved: true };
        }
    }
    canvas.addEventListener('pointerup', endPointer);
    canvas.addEventListener('pointercancel', endPointer);
    canvas.addEventListener('wheel', function (ev) {
        if (!S.photo) return;
        ev.preventDefault();
        var dy = ev.deltaMode === 1 ? ev.deltaY * 16 : ev.deltaY;
        zoomAt(Math.exp(-dy * 0.0015), ev.clientX, ev.clientY);
    }, { passive: false });
    canvas.addEventListener('keydown', function (ev) {
        if (!S.photo) return;
        var step = ev.shiftKey ? 60 : 15;
        var k = ev.key;
        if (k === 'ArrowLeft') panBy(step, 0);
        else if (k === 'ArrowRight') panBy(-step, 0);
        else if (k === 'ArrowUp') panBy(0, step);
        else if (k === 'ArrowDown') panBy(0, -step);
        else if (k === '+' || k === '=') zoomAt(1.1);
        else if (k === '-' || k === '_') zoomAt(1 / 1.1);
        else if (k === 'Enter' && hasTitle(curLayout())) openEditor();
        else return;
        ev.preventDefault();
    });

    // ---- title editor (contenteditable over the canvas text box) ----

    var editBefore = '';
    var editBeforeTouched = false;

    function placeEditor() {
        var L = S.lastLayout;
        if (!L || !L.title) return;
        var f = fontByKey(S.doc.font);
        var sc = view.cssW / L.W;
        var b = L.title.edit || L.title.box;
        var st = els.edit.style;
        st.left = (b.x * sc) + 'px';
        st.top = (L.title.top * sc) + 'px';
        st.width = (b.w * sc) + 'px';
        st.minHeight = (L.title.px * sc * 1.1) + 'px';
        st.font = fontCss(f, L.title.px * sc);
        st.lineHeight = (L.title.lineH * sc) + 'px';
        st.textAlign = L.title.align;
        st.color = inkFor(L.title.ink).color;
        st.caretColor = st.color;
    }

    function openEditor() {
        if (!S.photo) return;
        // Layouts without a title (corner tag, watermark, no frame) switch to the lower third.
        if (!hasTitle(curLayout())) {
            setLayout('lower_third');
            syncLayoutControls();
            updateToolValues();
            draw();
        }
        if (isSheet()) closeAllPops();   // the sheet would cover the canvas; the sidebar does not
        editBefore = S.doc.title;
        editBeforeTouched = S.doc.titleTouched;
        S.editing = true;
        els.edit.textContent = S.doc.title;
        els.edit.hidden = false;
        draw();
        els.edit.focus();
        var range = document.createRange();
        range.selectNodeContents(els.edit);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
    }

    function closeEditor(keep) {
        if (!S.editing) return;
        if (!keep) {
            S.doc.title = editBefore;
            S.doc.titleTouched = editBeforeTouched;
        }
        S.editing = false;
        els.edit.hidden = true;
        draw();
        canvas.focus({ preventScroll: true });
    }

    els.edit.addEventListener('input', function () {
        var t = els.edit.textContent.replace(/\s+/g, ' ');
        if (t.length > 120) {
            t = t.slice(0, 120);
            els.edit.textContent = t;
            // Rewriting the text resets the caret: put it back at the end.
            var r = document.createRange();
            r.selectNodeContents(els.edit);
            r.collapse(false);
            var sel = window.getSelection();
            sel.removeAllRanges();
            sel.addRange(r);
        }
        S.doc.title = t.trim();
        S.doc.titleTouched = true;
        syncFieldInputs();
        redraw();
    });
    els.edit.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); closeEditor(true); } else if (ev.key === 'Escape') { ev.preventDefault(); closeEditor(false); }
    });
    els.edit.addEventListener('paste', function (ev) {
        ev.preventDefault();
        var text = ((ev.clipboardData || window.clipboardData).getData('text') || '').replace(/\s+/g, ' ');
        if (document.execCommand) document.execCommand('insertText', false, text);
    });
    els.edit.addEventListener('blur', function () { closeEditor(true); });

    function flipBadge() {
        if (!S.photo) return;
        var lay = curLayout();
        if (lay === 'crest_card') { say('The shield is centred in this layout.'); return; }
        var to = sideFor(lay, S.doc.size) === 'left' ? 'right' : 'left';
        S.doc.sides[lay] = to;
        say((lay === 'side_panel' || lay === 'split' ? 'Panel' : 'Shield') + ' moved to the ' + to + '.');
        draw();
    }

    // A long list scrolling inside its section gets a fading bottom edge with a
    // down caret while more options are below it. Decorative (aria-hidden);
    // clicking it scrolls the list down most of a page.
    function moreCaret(list) {
        if (!list) return function () {};
        var caret = document.createElement('div');
        caret.className = 'imp-more-caret';
        caret.setAttribute('aria-hidden', 'true');
        caret.innerHTML = '<i class="fas fa-chevron-down"></i>';
        list.appendChild(caret);
        function update() {
            var more = list.scrollHeight - list.scrollTop - list.clientHeight > 4;
            caret.classList.toggle('is-shown', more);
        }
        list.addEventListener('scroll', update, { passive: true });
        caret.addEventListener('click', function () {
            list.scrollBy({ top: list.clientHeight * 0.8, behavior: 'smooth' });
        });
        return update;
    }
    var caretUpdates = [];

    // ---- toolbar ----

    var tools = ['size', 'layout', 'shield', 'look', 'font', 'color', 'border', 'event'];
    var openTool = null;

    function pop(name) { return $('imp-p-' + name); }
    function toolBtn(name) { return $('imp-t-' + name); }

    function closeAllPops(returnFocus) {
        if (!openTool) return;
        var name = openTool;
        openTool = null;
        var p = pop(name), b = toolBtn(name);
        if (p) p.hidden = true;
        if (b) b.setAttribute('aria-expanded', 'false');
        if (returnFocus && b) b.focus();
    }

    function openPop(name) {
        closeAllPops();
        var p = pop(name), b = toolBtn(name);
        if (!p || !b) return;
        openTool = name;
        p.hidden = false;
        b.setAttribute('aria-expanded', 'true');
        // In the sidebar the section opens in place under its row. Scroll the
        // sidebar's tool list to show as much of it as fits, never hiding the row.
        if (!isSheet()) {
            var list = b.closest('.imp-tools'), tool = b.parentNode;
            var top = tool.offsetTop - list.offsetTop, bottom = top + tool.offsetHeight;
            list.scrollTop = Math.min(top, Math.max(list.scrollTop, bottom - list.clientHeight));
        }
        // A long choice list (sizes, fonts) scrolls to the current choice.
        var inner = p.querySelector('#imp-size-list, #imp-font-list');
        var cur = inner && inner.querySelector('input:checked');
        if (cur) inner.scrollTop = Math.max(0, cur.closest('label').offsetTop - inner.offsetTop - inner.clientHeight / 2);
        caretUpdates.forEach(function (u) { u(); });
        var first = p.querySelector('input:checked, input, button');
        if (first) first.focus({ preventScroll: true });
    }

    function isSheet() { return window.matchMedia('(max-width: 700px)').matches; }

    tools.forEach(function (name) {
        var b = toolBtn(name);
        if (!b) return;
        b.addEventListener('click', function () {
            if (openTool === name) closeAllPops(); else openPop(name);
        });
        var p = pop(name);
        [p, b].forEach(function (el) {
            if (!el) return;
            el.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape' && openTool === name) { ev.preventDefault(); closeAllPops(true); }
            });
        });
    });
    // The phone sheet closes on a tap outside it; the sidebar's sections stay
    // open while the canvas is dragged or edited.
    document.addEventListener('pointerdown', function (ev) {
        if (!openTool || !isSheet()) return;
        var p = pop(openTool), b = toolBtn(openTool);
        if ((p && p.contains(ev.target)) || (b && b.contains(ev.target))) return;
        closeAllPops();
    });

    function setToolsEnabled(on) {
        tools.forEach(function (name) { var b = toolBtn(name); if (b) b.disabled = !on; });
        [els.dl, els.dlAll, els.share].forEach(function (b) { if (b) b.disabled = !on || S.busy; });
    }

    function updateToolValues() {
        var z = size();
        $('imp-v-size').textContent = z.label;
        $('imp-v-look').textContent = LOOKS[S.doc.look.kind] + (S.doc.look.brightness || S.doc.look.contrast ? ', adjusted' : '');
        $('imp-v-layout').textContent = layoutInfo(curLayout()).label;
        var sh = S.doc.shield;
        $('imp-v-shield').textContent = SH_SIZES[sh.size] + (layoutInfo(curLayout()).band ? ', ' + SH_PLACES[sh.placement] : '');
        $('imp-v-border').textContent = BORDERS[S.doc.border.style];
        $('imp-v-font').textContent = fontByKey(S.doc.font).label;
        $('imp-v-color').textContent = S.doc.fill.mode === 'gradient' ? 'Gradient' : 'Solid';
        var g = groupOf(S.doc.size), n = SIZE_KEYS.filter(function (k) { return groupOf(k) === g; }).length;
        $('imp-dl-all-hint').textContent = n > 1 ? 'Zips the ' + n + ' ' + groupLabel(g).toLowerCase() + ' sizes.' : 'Zips the ' + groupLabel(g).toLowerCase().replace(/s$/, '') + '.';
        var sw = $('imp-v-swatch');
        sw.style.background = S.doc.fill.mode === 'gradient'
            ? 'linear-gradient(' + (S.doc.fill.dir === 'diagonal' ? '135deg' : '90deg') + ', ' + S.doc.fill.c1 + ', ' + S.doc.fill.c2 + ')'
            : S.doc.fill.c1;
    }

    // Size: grouped; each size restores its own crop and frame.
    // The size's shape, fitted in a 44 x 28 box.
    function thumb(z) {
        var r = z.w / z.h, w = 44, h = 28;
        if (r > w / h) h = w / r; else w = h * r;
        return 'width:' + Math.round(w) + 'px;height:' + Math.round(h) + 'px';
    }
    (function () {
        var list = $('imp-size-list');
        list.innerHTML = Core.SIZE_GROUPS.map(function (g) {
            var keys = SIZE_KEYS.filter(function (k) { return groupOf(k) === g.key; });
            return '<p class="imp-pop-group" id="imp-size-g-' + g.key + '">' + esc(g.label) + '</p>'
                + '<div role="group" aria-labelledby="imp-size-g-' + g.key + '">' + keys.map(function (k) {
                    var z = Core.SIZES[k];
                    var note = z.safe ? ' · safe area ' + z.safe.w + ' &times; ' + z.safe.h : (z.circle ? ' · shown as a circle' : '');
                    return '<label class="imp-check imp-size-opt"><input type="radio" name="imp-size" value="' + k + '"'
                        + (k === S.doc.size ? ' checked' : '') + '><span class="imp-size-thumb" aria-hidden="true"><span class="imp-size-shape'
                        + (z.circle ? ' is-circle' : '') + '" style="' + thumb(z) + '"></span></span><span><strong>'
                        + esc(z.label) + '</strong><span class="imp-size-px">' + z.w + ' &times; ' + z.h + note + '</span></span></label>';
                }).join('') + '</div>';
        }).join('');
        list.addEventListener('change', function (ev) {
            if (ev.target.name !== 'imp-size') return;
            S.doc.size = ev.target.value;
            syncLayoutControls();
            updateToolValues();
            fitCanvas();
            draw();
        });
    })();

    caretUpdates.push(moreCaret($('imp-size-list')));

    // Look
    (function () {
        var tint = $('imp-tint'), strength = $('imp-strength'), bright = $('imp-bright'), contrast = $('imp-contrast');
        function outputs() {
            $('imp-strength-out').textContent = strength.value + '%';
            $('imp-bright-out').textContent = (bright.value > 0 ? '+' : '') + bright.value;
            $('imp-contrast-out').textContent = (contrast.value > 0 ? '+' : '') + contrast.value;
            show($('imp-tint-row'), S.doc.look.kind === 'tint');
            show($('imp-strength-row'), S.doc.look.kind !== 'none');
        }
        pop('look').addEventListener('change', function (ev) {
            if (ev.target.name === 'imp-look') {
                S.doc.look.kind = ev.target.value;
                // One click gives the full look; the slider softens it.
                S.doc.look.strength = 1;
                strength.value = 100;
            }
            outputs();
            lookChanged();
        });
        pop('look').addEventListener('input', function (ev) {
            if (ev.target === tint) S.doc.look.tint = hexOk(tint.value, NAVY);
            else if (ev.target === strength) S.doc.look.strength = strength.value / 100;
            else if (ev.target === bright) S.doc.look.brightness = bright.value / 100;
            else if (ev.target === contrast) S.doc.look.contrast = contrast.value / 100;
            else return;
            outputs();
            lookChanged();
        });
        $('imp-look-reset').addEventListener('click', function () {
            S.doc.look = { kind: 'none', tint: hexOk(tint.value, NAVY), strength: 1, brightness: 0, contrast: 0 };
            strength.value = 100; bright.value = 0; contrast.value = 0;
            var r = pop('look').querySelector('input[name="imp-look"][value="none"]');
            if (r) r.checked = true;
            outputs();
            lookChanged();
        });
        outputs();
    })();

    // Layout: a picker of mini diagrams, the text fields the layout uses, the
    // band height, and the credit.
    // Each icon is a 40 x 28 sketch: the photo is the outline, the colour is
    // currentColor, the shield a small pointed shape.
    function shieldPath(x, y, w) {
        var h = w * 1.15;
        return '<path d="M' + x + ' ' + y + 'h' + w + 'v' + (h * 0.55) + 'q0 ' + (h * 0.3) + ' -' + (w / 2) + ' ' + (h * 0.45)
            + 'q-' + (w / 2) + ' -' + (h * 0.15) + ' -' + (w / 2) + ' -' + (h * 0.45) + 'z" class="imp-li-shield"/>';
    }
    var LAYOUT_ICONS = {
        lower_third: '<rect x="0" y="17" width="40" height="6" class="imp-li-fill"/>' + shieldPath(4, 14, 7),
        top_banner: '<rect x="0" y="4" width="40" height="6" class="imp-li-fill"/>' + shieldPath(4, 2, 7),
        side_panel: '<rect x="0" y="0" width="15" height="28" class="imp-li-fill"/>' + shieldPath(3, 4, 5) + '<rect x="3" y="14" width="9" height="2" class="imp-li-ink"/><rect x="3" y="18" width="7" height="2" class="imp-li-ink"/>',
        crest_card: '<rect x="0" y="0" width="40" height="28" class="imp-li-tint"/>' + shieldPath(16, 4, 8) + '<rect x="12" y="19" width="16" height="2" class="imp-li-ink"/>',
        event_card: '<rect x="0" y="16" width="40" height="8" class="imp-li-fill"/><rect x="4" y="17" width="6" height="6" class="imp-li-ink"/><rect x="13" y="18" width="14" height="2" class="imp-li-ink"/>',
        award_card: '<rect x="9" y="12" width="22" height="13" rx="1" class="imp-li-fill"/><rect x="11" y="14" width="18" height="9" class="imp-li-rule"/>' + shieldPath(17, 6, 6),
        corner_tag: '<rect x="3" y="3" width="17" height="8" rx="1.5" class="imp-li-fill"/>' + shieldPath(5, 4.5, 4) + '<rect x="11" y="6" width="7" height="2" class="imp-li-ink"/>',
        split: '<rect x="20" y="0" width="20" height="28" class="imp-li-fill"/>' + shieldPath(27, 6, 6) + '<rect x="24" y="17" width="12" height="2" class="imp-li-ink"/>',
        watermark: shieldPath(31, 17, 6),
        none: ''
    };
    function layoutIcon(key) {
        return '<svg class="imp-layout-icon" viewBox="0 0 40 28" width="40" height="28" aria-hidden="true" focusable="false">'
            + '<rect x="0.5" y="0.5" width="39" height="27" rx="2" class="imp-li-photo"/>' + (LAYOUT_ICONS[key] || '') + '</svg>';
    }
    (function () {
        var grid = $('imp-layout-grid');
        grid.innerHTML = Core.LAYOUTS.map(function (l) {
            return '<label class="imp-layout-opt"><input type="radio" name="imp-layout" value="' + l.key + '">'
                + '<span class="imp-layout-card">' + layoutIcon(l.key) + '<span class="imp-layout-name">' + esc(l.label) + '</span></span></label>';
        }).join('');
    })();

    // The sidebar shows only the fields the layout sets. The award card's
    // "Name" is the title (also editable on the canvas).
    function syncFieldInputs() {
        var d = S.doc;
        var map = { rank: d.fields.rank, name: d.title, award: d.fields.award, subtitle: d.fields.subtitle, date: d.fields.date, place: d.fields.place };
        Object.keys(map).forEach(function (k) {
            var el = $('imp-f-' + k);
            if (el && document.activeElement !== el && el.value !== map[k]) el.value = map[k];
        });
    }
    function syncLayoutControls() {
        var lay = curLayout(), info = layoutInfo(lay);
        var r = pop('layout').querySelector('input[name="imp-layout"][value="' + lay + '"]');
        if (r) r.checked = true;
        var fields = info.fields.slice();
        if (lay === 'award_card') fields.push('name');
        var any = false;
        Array.prototype.forEach.call(document.querySelectorAll('#imp-fields .imp-field'), function (el) {
            var on = fields.indexOf(el.getAttribute('data-field')) >= 0;
            el.hidden = !on;
            any = any || on;
        });
        $('imp-fields').hidden = !any;
        show($('imp-band-row'), !!info.band);
        var br = pop('layout').querySelector('input[name="imp-band"][value="' + S.doc.band + '"]');
        if (br) br.checked = true;
        $('imp-edit-title').disabled = false;
        $('imp-flip-badge').disabled = lay === 'none' || lay === 'crest_card';
        show($('imp-sh-place-row'), !!info.band);
        syncFieldInputs();
    }
    pop('layout').addEventListener('change', function (ev) {
        if (ev.target.name === 'imp-layout') {
            setLayout(ev.target.value);
            syncLayoutControls();
            say('Layout: ' + layoutInfo(ev.target.value).label + '.');
        } else if (ev.target.name === 'imp-band') {
            S.doc.band = ev.target.value;
        } else if (ev.target.id === 'imp-credit-on') {
            S.doc.credit = ev.target.checked;
        } else {
            return;
        }
        updateToolValues();
        draw();
    });
    pop('layout').addEventListener('input', function (ev) {
        var id = ev.target.id;
        if (id === 'imp-f-name') {
            S.doc.title = ev.target.value.replace(/\s+/g, ' ').trim();
            S.doc.titleTouched = true;
        } else if (/^imp-f-(rank|award|subtitle|date|place)$/.test(id)) {
            S.doc.fields[id.slice(6)] = ev.target.value.replace(/\s+/g, ' ').trim();
        } else {
            return;
        }
        redraw();
    });
    $('imp-edit-title').addEventListener('click', function () { openEditor(); });

    // Shield: size, placement (band layouts), backing and its colour, shadow,
    // the group name, and moving it.
    var SH_SIZES = { S: 'Small', M: 'Medium', L: 'Large' };
    var SH_PLACES = { band: 'on the band', 'break': 'rising', corner: 'in the corner' };
    function syncShieldControls() {
        var sh = S.doc.shield, p = pop('shield');
        var pick = function (name, v) { var r = p.querySelector('input[name="' + name + '"][value="' + v + '"]'); if (r) r.checked = true; };
        pick('imp-sh-size', sh.size);
        pick('imp-sh-place', sh.placement);
        pick('imp-sh-back', sh.backing);
        pick('imp-sh-shadow', shadowOn() ? 'soft' : 'off');
        $('imp-sh-color').value = hexOk(sh.color, '#ffffff');
        show($('imp-sh-color-row'), sh.backing !== 'none');
        $('imp-show-name').checked = !!S.doc.showName;
        var w = wordmark();
        $('imp-wordmark-preview').textContent = w ? ': ' + (w.rank ? w.rank + ' ' : '') + w.name : '';
    }
    pop('shield').addEventListener('change', function (ev) {
        var t = ev.target, sh = S.doc.shield;
        if (t.name === 'imp-sh-size') sh.size = t.value;
        else if (t.name === 'imp-sh-place') sh.placement = t.value;
        else if (t.name === 'imp-sh-back') sh.backing = t.value;
        else if (t.name === 'imp-sh-shadow') sh.shadow = t.value;
        else if (t.id === 'imp-show-name') S.doc.showName = t.checked;
        else return;
        syncShieldControls();
        updateToolValues();
        draw();
    });
    pop('shield').addEventListener('input', function (ev) {
        if (ev.target.id !== 'imp-sh-color') return;
        S.doc.shield.color = hexOk(ev.target.value, '#ffffff');
        redraw();
    });
    $('imp-flip-badge').addEventListener('click', flipBadge);

    // Border: none, thin or double rule, or a mat; banner colour, white or black.
    var BORDERS = { none: 'None', keyline: 'Thin line', 'double': 'Double line', mat: 'Mat' };
    function syncBorderControls() {
        var b = S.doc.border, p = pop('border');
        var r = p.querySelector('input[name="imp-border"][value="' + b.style + '"]');
        if (r) r.checked = true;
        r = p.querySelector('input[name="imp-border-color"][value="' + b.color + '"]');
        if (r) r.checked = true;
        show($('imp-border-color-row'), b.style !== 'none');
    }
    pop('border').addEventListener('change', function (ev) {
        if (ev.target.name === 'imp-border') S.doc.border.style = ev.target.value;
        else if (ev.target.name === 'imp-border-color') S.doc.border.color = ev.target.value;
        else return;
        syncBorderControls();
        updateToolValues();
        draw();
    });

    function renderCreditControl() {
        var el = els.creditCtl;
        if (!S.photo || !creditText()) {
            el.innerHTML = S.photo ? '<p class="imp-hint">This photo has no photographer credit to show.</p>' : '';
            return;
        }
        if (creditRequired()) {
            el.innerHTML = '<p class="imp-credit-lock" tabindex="0" data-tip="' + esc(CREDIT_TIP) + '">'
                + '<i class="fas fa-lock" aria-hidden="true"></i><span>Credit shown: <strong>' + esc(creditText()) + '</strong></span>'
                + '<span class="imp-sr">. ' + esc(CREDIT_TIP) + '.</span></p>';
            return;
        }
        el.innerHTML = '<label class="imp-check"><input type="checkbox" id="imp-credit-on"' + (S.doc.credit ? ' checked' : '')
            + '><span>Show the credit, <strong>' + esc(creditText()) + '</strong></span></label>';
    }

    // Font: grouped, each name set in its own face. The samples load the
    // first time the section opens; the face in use loads when it is picked.
    (function () {
        var list = $('imp-font-list');
        list.innerHTML = FONT_GROUPS.map(function (g) {
            var fs = FONTS.filter(function (f) { return f.group === g.key; });
            return '<p class="imp-pop-group" id="imp-font-g-' + g.key + '">' + esc(g.label) + '</p>'
                + '<div role="group" aria-labelledby="imp-font-g-' + g.key + '">' + fs.map(function (f) {
                    return '<label class="imp-check imp-font-opt"><input type="radio" name="imp-font" value="' + f.key + '"'
                        + (f.key === S.doc.font ? ' checked' : '') + '><span class="imp-font-sample" data-font="' + f.key + '">'
                        + esc(f.label) + '</span></label>';
                }).join('') + '</div>';
        }).join('');
        function sample(f) {
            return loadFont(f.key).then(function () {
                var el = list.querySelector('[data-font="' + f.key + '"]');
                if (!el) return;
                if (fontState[f.key] === 'ready') {
                    el.style.fontFamily = '"' + f.family + '", "Open Sans", sans-serif';
                    el.style.fontWeight = f.weight;
                    if (f.scale > 1) el.style.fontSize = Math.round(16 * Math.min(f.scale, 1.3)) + 'px';
                } else {
                    el.classList.add('is-unavailable');
                }
            });
        }
        var sampled = false;
        $('imp-t-font').addEventListener('click', function () {
            if (sampled) return;
            sampled = true;
            FONTS.forEach(sample);
        });
        list.addEventListener('change', function (ev) {
            if (ev.target.name !== 'imp-font') return;
            S.doc.font = ev.target.value;
            updateToolValues();
            var f = fontByKey(S.doc.font);
            var first = fontState[f.key] !== 'ready';
            if (first) setBusy(true, 'font');
            sample(f).then(function () {
                if (first) setBusy(false, 'font');
                if (fontState[f.key] === 'failed') say(f.label + " couldn't load, so the title shows in Open Sans.");
                draw();
            });
        });
    })();

    caretUpdates.push(moreCaret($('imp-font-list')));

    // Banner color
    (function () {
        var c1 = $('imp-c1'), c2 = $('imp-c2');
        function sync() {
            var grad = S.doc.fill.mode === 'gradient';
            show($('imp-c2-row'), grad);
            show($('imp-dir-row'), grad);
            $('imp-c1-label').textContent = grad ? 'From' : 'Color';
        }
        pop('color').addEventListener('change', function (ev) {
            if (ev.target.name === 'imp-fill') S.doc.fill.mode = ev.target.value;
            else if (ev.target.name === 'imp-dir') S.doc.fill.dir = ev.target.value;
            else return;
            sync();
            updateToolValues();
            redraw();
        });
        pop('color').addEventListener('input', function (ev) {
            if (ev.target === c1) S.doc.fill.c1 = hexOk(c1.value, NAVY);
            else if (ev.target === c2) S.doc.fill.c2 = hexOk(c2.value, NAVY);
            else return;
            updateToolValues();
            redraw();
        });
        $('imp-color-reset').addEventListener('click', function () {
            S.doc.fill = { mode: 'solid', c1: NAVY, c2: S.doc.fill.c2, dir: S.doc.fill.dir };
            c1.value = NAVY;
            var r = pop('color').querySelector('input[name="imp-fill"][value="solid"]');
            if (r) r.checked = true;
            sync();
            updateToolValues();
            redraw();
        });
        sync();
    })();

    // Make a post for…
    /** 'YYYY-MM-DD' -> 'Dec 7' */
    function shortDate(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || '');
        return m ? new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) : '';
    }
    function eventTitle(ev) {
        var when = shortDate(ev.date);
        return ev.name + (when ? ' \u00b7 ' + when : '');
    }
    // Fills the date and place fields from the event. The Event card sets the
    // date on its tile, so its title is the name alone; other titled layouts
    // keep "Name · Mon D". A layout without a title switches to the Event card.
    function applyEvent(ev) {
        S.doc.fields.date = ev.date || '';
        S.doc.fields.place = String(ev.place || '');
        if (!hasTitle(curLayout())) setLayout('event_card');
        S.doc.title = curLayout() === 'event_card' ? ev.name : eventTitle(ev);
        S.doc.titleTouched = true;
        syncLayoutControls();
    }
    (function () {
        var list = $('imp-event-list');
        if (!list) return;
        var evs = Array.isArray(C.events) ? C.events : [];
        if (!evs.length) {
            list.innerHTML = '<p class="imp-muted">No upcoming events on the calendar for ' + esc(C.scopeName) + '.</p>';
            return;
        }
        list.innerHTML = evs.map(function (e, i) {
            return '<button type="button" class="imp-event-opt" data-i="' + i + '"><span class="imp-event-name">'
                + esc(e.name) + '</span><span class="imp-event-date">' + esc(shortDate(e.date)) + '</span></button>';
        }).join('');
        list.addEventListener('click', function (ev) {
            var b = ev.target.closest('.imp-event-opt');
            if (!b) return;
            applyEvent(evs[+b.getAttribute('data-i')]);
            closeAllPops(true);
            updateToolValues();
            draw();
            say('Title set to ' + S.doc.title + '.');
        });
    })();

    // ---- filmstrip ----

    var stripSeq = 0;
    var stripTimer = 0;

    function stripSearch() {
        var mine = ++stripSeq;
        Api.post('search', { scope: C.scope, q: els.q.value.trim(), page: 1, per: 60 }).then(function (d) {
            if (mine !== stripSeq) return;
            var photos = d.photos || [];
            els.strip.innerHTML = photos.map(function (p) {
                var on = S.photo && +S.photo.PhotoId === +p.id;
                return '<div role="listitem"><button type="button" class="imp-strip-item" data-id="' + (+p.id) + '" aria-pressed="'
                    + (on ? 'true' : 'false') + '"><img src="' + esc(p.thumb) + '" alt="" loading="lazy" decoding="async">'
                    + '<span class="imp-sr">' + esc(p.title) + (p.credit ? ', Photo: ' + esc(p.credit) : '') + '</span></button></div>';
            }).join('');
            var note = '';
            if (!photos.length) {
                note = els.q.value.trim() ? 'No photos match.' : 'No photos in this library yet.';
            } else if (d.total > photos.length) {
                note = 'Showing ' + photos.length + ' of ' + d.total + '. Search to find others.';
            }
            els.stripNote.innerHTML = esc(note) + (!photos.length && !els.q.value.trim()
                ? ' <a href="' + esc(C.uploadUrl) + '">Upload a photo</a>' : '');
            els.stripNote.hidden = !note;
        }, function (e) {
            if (mine !== stripSeq) return;
            els.stripNote.textContent = e.message;
            els.stripNote.hidden = false;
        });
    }
    els.q.addEventListener('input', function () {
        clearTimeout(stripTimer);
        stripTimer = setTimeout(stripSearch, 300);
    });
    els.q.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); clearTimeout(stripTimer); stripSearch(); }
    });
    els.strip.addEventListener('click', function (ev) {
        var b = ev.target.closest('.imp-strip-item');
        if (!b) return;
        var id = +b.getAttribute('data-id');
        if (S.photo && +S.photo.PhotoId === id) return;
        pickPhoto(id);
    });

    function markStrip() {
        var items = els.strip.querySelectorAll('.imp-strip-item');
        for (var i = 0; i < items.length; i++) {
            items[i].setAttribute('aria-pressed', S.photo && +items[i].getAttribute('data-id') === +S.photo.PhotoId ? 'true' : 'false');
        }
    }

    function pickPhoto(id) {
        setError('');
        setBusy(true, 'photo');
        Api.post('photo', { scope: C.scope, photo_id: id }).then(function (d) {
            var p = d.photo;
            if (!p || p.Status !== 'active') throw new Error(GONE);
            return setPhoto(p).then(function () {
                if (window.history && history.replaceState) {
                    history.replaceState(null, '', C.studioUrl + '&photo=' + p.PhotoId + (C.eventId ? '&event=' + C.eventId : ''));
                }
            });
        }).catch(function (e) {
            setError(e.message || GONE);
        }).then(function () { setBusy(false, 'photo'); });
    }

    function setPhoto(p) {
        var photo = {
            PhotoId: +p.PhotoId,
            Title: String(p.Title || ''),
            Credit: String(p.Credit || ''),
            CreditRequired: !!p.CreditRequired,
            FocalX: +p.FocalX,
            FocalY: +p.FocalY,
            Width: +p.Width,
            Height: +p.Height,
            Status: String(p.Status || 'active')
        };
        return loadImage(fileUrl(photo.PhotoId, 'display')).then(function (img) {
            if (!(photo.Width > 0 && photo.Height > 0)) {
                photo.Width = img.naturalWidth;
                photo.Height = img.naturalHeight;
            }
            var prevTitle = S.photo ? S.photo.Title : '';
            S.photo = photo;
            S.display = img;
            S.master = null;
            S.masterFor = 0;
            S.doc.crops = {};
            S.doc.credit = true;
            if (!S.doc.titleTouched || S.doc.title === prevTitle) {
                S.doc.title = photo.Title;
                S.doc.titleTouched = false;
            }
            rebuildLooked();
            renderCreditControl();
            els.empty.hidden = true;
            els.box.hidden = false;
            els.hint.hidden = false;
            els.caption.hidden = true;
            setToolsEnabled(true);
            markStrip();
            updateToolValues();
            fitCanvas();
            draw();
        }, function () {
            throw new Error(GONE);
        });
    }

    // ---- export ----

    function slug(t) {
        var s = String(t || '');
        if (s.normalize) s = s.normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
        s = s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60).replace(/-+$/, '');
        return s || 'amtgard-post';
    }
    function baseName() { return slug(S.doc.title || (S.photo && S.photo.Title)); }

    function setBusy(on, why) {
        S.busy = !!on;
        els.busy.hidden = !(on && (why === 'photo' || why === 'font'));
        [els.dl, els.dlAll, els.share].forEach(function (b) {
            if (!b) return;
            b.disabled = on || !S.photo;
            var icon = b.querySelector('i');
            if (on && why === 'export') {
                if (icon) icon.className = 'fas fa-spinner';
            } else if (icon) {
                icon.className = 'fas ' + ({ 'imp-dl': 'fa-download', 'imp-dl-all': 'fa-file-zipper', 'imp-share': 'fa-share-nodes' })[b.id];
            }
        });
    }

    // Is the photo still ours to post, and is the master loaded? Every export
    // asks the server first, so a photo taken down in another tab stops here.
    function ready() {
        var id = S.photo.PhotoId;
        return Api.post('photo', { scope: C.scope, photo_id: id }).then(function (d) {
            if (!d.photo || d.photo.Status !== 'active') throw userError(GONE);
            if (S.master && S.masterFor === id) return S.master;
            return fetch(fileUrl(id, 'master'), { credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
                if (!r.ok) throw userError(GONE);
                return r.blob();
            }, function () {
                throw userError(RETRY);   // network failure (TypeError)
            }).then(function (blob) {
                if (window.createImageBitmap) return createImageBitmap(blob);
                var url = URL.createObjectURL(blob);
                return loadImage(url).then(function (img) { URL.revokeObjectURL(url); return img; });
            }).then(function (img) {
                S.master = img;
                S.masterFor = id;
                return img;
            }, function (e) {
                // A body that won't decode (an HTML error page, a truncated file) is not a photo we can post.
                throw e && e.user ? e : userError(GONE);
            });
        }, function (e) {
            // status 1 is "not visible from here"; signed-out, IMP-off and offline keep ImpApi's words.
            throw e && e.status !== 1 && e.message ? userError(e.message) : userError(GONE);
        }).then(function (m) {
            // The rank line is always Open Sans.
            return Promise.all([loadFont(S.doc.font), loadFont('open-sans')]).then(function () { return m; });
        });
    }

    function renderSize(key) {
        var z = Core.SIZES[key];
        var c = document.createElement('canvas');
        c.width = z.w;
        c.height = z.h;
        var x = c.getContext('2d', { willReadFrequently: true });
        var m = S.master;
        var mw = m.naturalWidth || m.width;
        var L = layout(x, key);
        drawPhoto(x, key, L, m, mw / S.photo.Width);
        if (!lookIsNeutral(S.doc.look)) {
            var data = x.getImageData(0, 0, z.w, z.h);
            Core.applyLook(data.data, S.doc.look);
            x.putImageData(data, 0, 0);
        }
        drawFrame(x, L, 1, false);
        return new Promise(function (resolve, reject) {
            c.toBlob(function (b) { if (b) resolve(b); else reject(new Error('blob')); }, 'image/jpeg', JPEG_Q);
        });
    }

    function save(blob, name) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = name;
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
    }

    function blobBytes(b) {
        if (b.arrayBuffer) return b.arrayBuffer().then(function (buf) { return new Uint8Array(buf); });
        return new Promise(function (resolve, reject) {
            var fr = new FileReader();
            fr.onload = function () { resolve(new Uint8Array(fr.result)); };
            fr.onerror = reject;
            fr.readAsArrayBuffer(b);
        });
    }

    function afterExport(what) {
        var credit = S.photo && String(S.photo.Credit || '').trim();
        if (credit) {
            els.captionText.value = Core.captionText(credit);
            els.caption.hidden = false;
            els.captionCopy.querySelector('span').textContent = 'Copy';
        }
        say(what);
    }

    function failExport(e) {
        if (e && e.name === 'AbortError') return;
        // Only messages written for people are shown; never raw exception text.
        var msg = e && e.user ? e.message : "The image couldn't be made. Please try again.";
        setError(msg);
    }

    function run(task) {
        if (!S.photo || S.busy) return;
        if (S.editing) closeEditor(true);
        if (isSheet()) closeAllPops();
        setError('');
        setBusy(true, 'export');
        ready().then(task).catch(failExport).then(function () { setBusy(false, 'export'); });
    }

    els.dl.addEventListener('click', function () {
        run(function () {
            return renderSize(S.doc.size).then(function (b) {
                save(b, baseName() + '-' + S.doc.size + '.jpg');
                afterExport('Downloaded ' + size().label + '.');
            });
        });
    });

    els.dlAll.addEventListener('click', function () {
        run(function () {
            var files = [];
            var name = baseName();
            // With 14 sizes, "Download all sizes" zips the current size's group.
            var group = groupOf(S.doc.size);
            var keys = SIZE_KEYS.filter(function (k) { return groupOf(k) === group; });
            return keys.reduce(function (p, key) {
                return p.then(function () { return renderSize(key); }).then(blobBytes).then(function (bytes) {
                    files.push({ name: name + '-' + key + '.jpg', data: bytes });
                });
            }, Promise.resolve()).then(function () {
                var zip = Core.zipStore(files, new Date());
                save(new Blob([zip], { type: 'application/zip' }), name + '-' + group + '.zip');
                afterExport('Downloaded every ' + groupLabel(group).toLowerCase() + ' size (' + keys.length + ').');
            });
        });
    });

    var canShareFiles = false;
    try {
        canShareFiles = !!(navigator.canShare && navigator.share
            && navigator.canShare({ files: [new File([new Uint8Array([255, 216, 255])], 'post.jpg', { type: 'image/jpeg' })] }));
    } catch (e) {
        canShareFiles = false;
    }
    els.share.hidden = !canShareFiles;
    els.share.addEventListener('click', function () {
        run(function () {
            return renderSize(S.doc.size).then(function (b) {
                var file = new File([b], baseName() + '-' + S.doc.size + '.jpg', { type: 'image/jpeg' });
                if (!navigator.canShare({ files: [file] })) throw userError("This browser can't share this image. Use Download instead.");
                var credit = S.photo && String(S.photo.Credit || '').trim();
                var data = { files: [file] };
                if (credit) data.text = Core.captionText(credit);
                return navigator.share(data).then(function () { afterExport('Shared ' + size().label + '.'); }, function (e) {
                    if (e && e.name === 'AbortError') { afterExport(''); return; }
                    if (e && e.name === 'NotAllowedError') throw userError('Your browser stopped the share. Try Share again, or use Download.');
                    throw e;
                });
            });
        });
    });

    els.captionCopy.addEventListener('click', function () {
        var text = els.captionText.value;
        var done = function () {
            els.captionCopy.querySelector('span').textContent = 'Copied';
            say('Caption copied.');
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () {
                els.captionText.select();
                say('Select the caption and copy it.');
            });
        } else {
            els.captionText.select();
            try { document.execCommand('copy'); done(); } catch (e) { say('Select the caption and copy it.'); }
        }
    });

    // ---- phone bottom sheet height ----

    // On a phone the tool row scrolls sideways: fade its right edge while
    // more tools are past it.
    var toolRow = document.querySelector('.imp-tools');
    function toolRowHint() {
        if (!toolRow) return;
        var more = isSheet() && toolRow.scrollWidth - toolRow.scrollLeft - toolRow.clientWidth > 4;
        toolRow.classList.toggle('has-more', more);
    }
    if (toolRow) toolRow.addEventListener('scroll', toolRowHint, { passive: true });

    function sheetHeight() {
        var h = isSheet() ? els.toolbar.offsetHeight : 0;
        els.studio.style.setProperty('--imp-sheet-h', h + 'px');
    }

    // The sidebar is sticky at top:8px, but on load it starts below the page
    // header. Its height follows the room actually left under it on screen, so
    // the exports pinned at its foot are always visible and the tools scroll.
    var sideRaf = 0;
    function sideHeight() {
        sideRaf = 0;
        if (isSheet()) { els.toolbar.style.maxHeight = ''; return; }
        var top = Math.max(8, els.toolbar.getBoundingClientRect().top);
        els.toolbar.style.maxHeight = Math.max(280, window.innerHeight - top - 8) + 'px';
    }
    window.addEventListener('scroll', function () {
        if (!sideRaf) sideRaf = window.requestAnimationFrame(sideHeight);
    }, { passive: true });

    var resizeTimer = 0;
    function onResize() {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () {
            sheetHeight();
            sideHeight();
            toolRowHint();
            if (S.photo) { fitCanvas(); draw(); }
        }, 80);
    }
    if (window.ResizeObserver) new ResizeObserver(onResize).observe(els.area);
    window.addEventListener('resize', onResize);

    // Every control from S.doc (on load, and when a snapshot is restored).
    function syncControls() {
        var d = S.doc;
        var pick = function (root, name, v) {
            var r = root && root.querySelector('input[name="' + name + '"][value="' + v + '"]');
            if (r) r.checked = true;
        };
        pick($('imp-size-list'), 'imp-size', d.size);
        pick(pop('look'), 'imp-look', d.look.kind);
        $('imp-tint').value = hexOk(d.look.tint, '#3a6db5');
        $('imp-strength').value = Math.round(d.look.strength * 100);
        $('imp-bright').value = Math.round(d.look.brightness * 100);
        $('imp-contrast').value = Math.round(d.look.contrast * 100);
        pick($('imp-font-list'), 'imp-font', d.font);
        pick(pop('color'), 'imp-fill', d.fill.mode);
        pick(pop('color'), 'imp-dir', d.fill.dir);
        $('imp-c1').value = hexOk(d.fill.c1, NAVY);
        $('imp-c2').value = hexOk(d.fill.c2, NAVY);
        syncLayoutControls();
        syncShieldControls();
        syncBorderControls();
        renderCreditControl();
        updateToolValues();
    }

    // ---- start ----

    setToolsEnabled(false);
    syncControls();
    updateToolValues();
    sheetHeight();
    sideHeight();
    toolRowHint();
    if (Array.isArray(C.events) && C.eventId) {
        for (var i = 0; i < C.events.length; i++) {
            if (+C.events[i].id === +C.eventId) {
                applyEvent(C.events[i]);
                break;
            }
        }
    }
    var starting = [loadBadge(), loadFont(S.doc.font)];
    stripSearch();
    if (C.photo) {
        setBusy(true, 'photo');
        Promise.all(starting).then(function () {
            return setPhoto(C.photo);
        }).catch(function (e) {
            setError(e.message || GONE);
        }).then(function () { setBusy(false, 'photo'); });
    } else {
        Promise.all(starting).then(function () { if (S.photo) draw(); });
    }
})();
