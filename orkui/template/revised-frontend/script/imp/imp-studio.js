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
    var FRAMES = {
        banner_left: 'Banner, badge left',
        banner_crest_right: 'Banner, crest right',
        watermark: 'Watermark',
        none: 'No frame'
    };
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

    var S = {
        photo: null,           // {PhotoId, Title, Credit, CreditRequired, FocalX, FocalY, Width, Height, Status}
        display: null,         // HTMLImageElement (display rendition)
        looked: null,          // canvas: display with the look applied (preview source)
        master: null,          // ImageBitmap|HTMLImageElement, loaded on the first export
        masterFor: 0,          // photo id the master belongs to
        badge: null,           // {img, opaque}
        size: 'ig_square',
        crops: {},             // size key -> crop in master pixels
        look: { kind: 'none', tint: '#3a6db5', strength: 1, brightness: 0, contrast: 0 },
        frame: 'banner_left',  // the current size's frame (see frameFor)
        frames: {},            // size key -> frame chosen on that size
        lastFrame: 'banner_left',
        side: { banner_left: 'left', banner_crest_right: 'right', watermark: 'right', none: 'right' },
        font: 'open-sans',
        fill: { mode: 'solid', c1: NAVY, c2: '#3a6db5', dir: 'across' },
        credit: true,
        title: '',
        titleTouched: false,
        editing: false,
        busy: false,
        lastLayout: null
    };

    function size() { return Core.SIZES[S.size]; }
    function creditText() {
        var c = S.photo ? String(S.photo.Credit || '').trim() : '';
        return c ? Core.creditLine(c) : '';
    }
    function creditRequired() {
        return !!S.photo && Core.creditRequired({ credit_required: S.photo.CreditRequired ? 1 : 0 });
    }
    function showCredit() { return !!creditText() && (creditRequired() || S.credit); }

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
        if (!lookIsNeutral(S.look)) {
            var data = x.getImageData(0, 0, w, h);
            Core.applyLook(data.data, S.look);
            x.putImageData(data, 0, 0);
        }
        S.looked = c;
    }

    // ---- layout (output pixels; the same for preview and export) ----

    function measureWith(c) {
        var f = fontByKey(S.font);
        return function (text, px, role) {
            c.font = fontCss(f, px, role === 'credit' ? creditWeight(f) : null);
            return c.measureText(text).width;
        };
    }

    // Each size keeps its own frame once one is chosen on it; until then it
    // takes its own default (the profile picture: no frame) or the last frame
    // chosen anywhere.
    function frameFor(key) {
        if (key === S.size) return S.frame;
        return S.frames[key] || Core.SIZES[key].frame || S.lastFrame;
    }
    function setFrame(v) {
        S.frame = v;
        S.lastFrame = v;
        S.frames[S.size] = v;
    }

    function layout(c, key) {
        var im = S.badge && S.badge.img;
        var frame = frameFor(key);
        return Core.frameLayout(key, frame, {
            title: S.title,
            credit: showCredit() ? creditText() : '',
            side: S.side[frame] || 'right',
            badge: im ? { w: im.naturalWidth || im.width, h: im.naturalHeight || im.height } : null,
            titleScale: fontByKey(S.font).scale,
            creditScale: fontByKey(S.font).creditScale || fontByKey(S.font).scale
        }, measureWith(c));
    }

    function fillStops() {
        var f = S.fill;
        return f.mode === 'gradient' ? [hexOk(f.c1, NAVY), hexOk(f.c2, NAVY)] : [hexOk(f.c1, NAVY)];
    }

    // ---- drawing ----

    function bannerFill(c, L) {
        var f = S.fill;
        if (f.mode !== 'gradient') return hexOk(f.c1, NAVY);
        var g;
        if (f.dir === 'diagonal') {
            var t = (L.W + L.banner.h) / 2;
            g = c.createLinearGradient(0, L.banner.y0, t, L.banner.y0 + t);
        } else {
            g = c.createLinearGradient(0, 0, L.W, 0);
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

    // k = device pixels per output pixel: canvas shadows ignore the transform.
    function drawBadge(c, L, k) {
        var b = L.badge;
        if (!b || !S.badge) return;
        c.save();
        c.globalAlpha = b.alpha || 1;
        c.shadowColor = 'rgba(0,0,0,0.38)';
        c.shadowBlur = 14 * L.s * k;
        c.shadowOffsetY = 4 * L.s * k;
        if (S.badge.opaque) {
            var r = Math.min(b.w, b.h) * 0.14;
            roundRect(c, b.x, b.y, b.w, b.h, r);
            c.fillStyle = '#fff';
            c.fill();
            c.shadowColor = 'transparent';
            c.save();
            roundRect(c, b.x, b.y, b.w, b.h, r);
            c.clip();
            c.drawImage(S.badge.img, b.x, b.y, b.w, b.h);
            c.restore();
            roundRect(c, b.x, b.y, b.w, b.h, r);
            c.lineWidth = 4 * L.s;
            c.strokeStyle = '#fff';
            c.stroke();
        } else {
            c.drawImage(S.badge.img, b.x, b.y, b.w, b.h);
        }
        c.restore();
    }

    function drawLines(c, block, f, weight) {
        c.font = fontCss(f, block.px, weight);
        c.textAlign = block.align;
        for (var i = 0; i < block.lines.length; i++) {
            c.fillText(block.lines[i], block.x, block.top + block.px * 0.92 + i * block.lineH);
        }
    }

    // Banner text takes white or near-black from the fill's luminance (the
    // worst gradient stop decides), with a soft halo when neither reads well.
    // Corner credits on the photo are white with a dark shadow.
    function drawText(c, L, k, preview) {
        var f = fontByKey(S.font);
        var ink = L.banner ? Core.readableText(fillStops()) : { color: '#ffffff', shadow: true };
        c.save();
        c.fillStyle = ink.color;
        c.textBaseline = 'alphabetic';
        if (ink.shadow) {
            c.shadowColor = ink.color === '#ffffff' ? 'rgba(0,0,0,0.7)' : 'rgba(255,255,255,0.7)';
            c.shadowBlur = 6 * L.s * k;
            c.shadowOffsetY = 1 * L.s * k;
        }
        if (L.title && !(preview && S.editing)) {
            if (L.title.lines.length) {
                drawLines(c, L.title, f);
            } else if (preview) {
                c.globalAlpha = 0.65;
                drawLines(c, { px: L.title.px, lineH: L.title.lineH, lines: ['Tap to add a title'], align: L.title.align, x: L.title.x, top: L.title.top }, f);
                c.globalAlpha = 1;
            }
        }
        if (L.credit) drawLines(c, L.credit, f, creditWeight(f));
        c.restore();
    }

    // Preview-only guides, drawn after the frame and never in an export: the
    // YouTube safe area, and the circle a profile picture is cropped to.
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

    // Draws the frame (banner, badge, text) over a photo already on the canvas.
    function drawFrame(c, L, k, preview) {
        if (L.banner) {
            c.fillStyle = bannerFill(c, L);
            c.fillRect(0, L.banner.y0, L.W, L.banner.h);
        }
        drawText(c, L, k, preview);
        drawBadge(c, L, k);
    }

    // ---- preview ----

    var view = { cssW: 0, cssH: 0, k: 1 };
    var rafId = 0;

    function cropFor(key) {
        if (!S.crops[key]) {
            var z = Core.SIZES[key];
            S.crops[key] = Core.initialCrop(S.photo.Width, S.photo.Height, z.w, z.h, S.photo.FocalX, S.photo.FocalY);
        }
        return S.crops[key];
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
        var crop = cropFor(S.size);
        var r = S.display.naturalWidth / S.photo.Width;
        ctx.setTransform(1, 0, 0, 1, 0, 0);
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.setTransform(view.k, 0, 0, view.k, 0, 0);
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(S.looked || S.display, crop.x * r, crop.y * r, crop.w * r, crop.h * r, 0, 0, z.w, z.h);
        var L = layout(ctx, S.size);
        drawFrame(ctx, L, view.k, true);
        drawGuides(ctx, S.size, view.k);
        S.lastLayout = L;
        canvas.setAttribute('aria-label', 'Post preview, ' + z.label + ': ' + (S.title || S.photo.Title || 'untitled')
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
        // The whole banner beside the badge opens the title, not just the glyphs.
        if (L.banner && inBox(p, { x: L.title.box.x, y: L.banner.y0, w: L.title.box.w, h: L.banner.h }, 12 * L.s)) return 'title';
        return null;
    }

    function panBy(dxCss, dyCss) {
        var crop = cropFor(S.size);
        S.crops[S.size] = Core.panCrop(crop, -dxCss * crop.w / view.cssW, -dyCss * crop.h / view.cssH, S.photo.Width, S.photo.Height);
        redraw();
    }
    function zoomAt(factor, clientX, clientY) {
        var crop = cropFor(S.size);
        var z = size();
        var rect = canvas.getBoundingClientRect();
        var fx = clientX == null ? 0.5 : clamp((clientX - rect.left) / rect.width, 0, 1);
        var fy = clientY == null ? 0.5 : clamp((clientY - rect.top) / rect.height, 0, 1);
        S.crops[S.size] = Core.zoomCrop(crop, factor, crop.x + fx * crop.w, crop.y + fy * crop.h, S.photo.Width, S.photo.Height, z.w, z.h);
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
        else if (k === 'Enter' && isBannerFrame()) openEditor();
        else return;
        ev.preventDefault();
    });

    // ---- title editor (contenteditable over the canvas text box) ----

    var editBefore = '';
    var editBeforeTouched = false;

    function isBannerFrame() { return S.frame === 'banner_left' || S.frame === 'banner_crest_right'; }

    function placeEditor() {
        var L = S.lastLayout;
        if (!L || !L.title) return;
        var f = fontByKey(S.font);
        var sc = view.cssW / L.W;
        var b = L.title.box;
        var st = els.edit.style;
        st.left = (b.x * sc) + 'px';
        st.top = (L.title.top * sc) + 'px';
        st.width = (b.w * sc) + 'px';
        st.minHeight = (L.title.px * sc * 1.1) + 'px';
        st.font = fontCss(f, L.title.px * sc);
        st.lineHeight = (L.title.lineH * sc) + 'px';
        st.textAlign = L.title.align;
        st.color = Core.readableText(fillStops()).color;
        st.caretColor = st.color;
    }

    function openEditor() {
        if (!S.photo) return;
        if (!isBannerFrame()) {
            setFrame('banner_left');
            syncFrameRadios();
            updateToolValues();
            draw();
        }
        if (isSheet()) closeAllPops();   // the sheet would cover the canvas; the sidebar does not
        editBefore = S.title;
        editBeforeTouched = S.titleTouched;
        S.editing = true;
        els.edit.textContent = S.title;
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
            S.title = editBefore;
            S.titleTouched = editBeforeTouched;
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
        S.title = t.trim();
        S.titleTouched = true;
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
        S.side[S.frame] = S.side[S.frame] === 'left' ? 'right' : 'left';
        say('Badge moved to the ' + S.side[S.frame] + '.');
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

    var tools = ['size', 'look', 'frame', 'font', 'color', 'event'];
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
        $('imp-v-look').textContent = LOOKS[S.look.kind] + (S.look.brightness || S.look.contrast ? ', adjusted' : '');
        $('imp-v-frame').textContent = FRAMES[S.frame];
        $('imp-v-font').textContent = fontByKey(S.font).label;
        $('imp-v-color').textContent = S.fill.mode === 'gradient' ? 'Gradient' : 'Solid';
        var g = groupOf(S.size), n = SIZE_KEYS.filter(function (k) { return groupOf(k) === g; }).length;
        $('imp-dl-all-hint').textContent = n > 1 ? 'Zips the ' + n + ' ' + groupLabel(g).toLowerCase() + ' sizes.' : 'Zips the ' + groupLabel(g).toLowerCase().replace(/s$/, '') + '.';
        var sw = $('imp-v-swatch');
        sw.style.background = S.fill.mode === 'gradient'
            ? 'linear-gradient(' + (S.fill.dir === 'diagonal' ? '135deg' : '90deg') + ', ' + S.fill.c1 + ', ' + S.fill.c2 + ')'
            : S.fill.c1;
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
                        + (k === S.size ? ' checked' : '') + '><span class="imp-size-thumb" aria-hidden="true"><span class="imp-size-shape'
                        + (z.circle ? ' is-circle' : '') + '" style="' + thumb(z) + '"></span></span><span><strong>'
                        + esc(z.label) + '</strong><span class="imp-size-px">' + z.w + ' &times; ' + z.h + note + '</span></span></label>';
                }).join('') + '</div>';
        }).join('');
        list.addEventListener('change', function (ev) {
            if (ev.target.name !== 'imp-size') return;
            S.size = ev.target.value;
            S.frame = S.frames[S.size] || Core.SIZES[S.size].frame || S.lastFrame;
            syncFrameRadios();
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
            show($('imp-tint-row'), S.look.kind === 'tint');
            show($('imp-strength-row'), S.look.kind !== 'none');
        }
        pop('look').addEventListener('change', function (ev) {
            if (ev.target.name === 'imp-look') {
                S.look.kind = ev.target.value;
                // One click gives the full look; the slider softens it.
                S.look.strength = 1;
                strength.value = 100;
            }
            outputs();
            lookChanged();
        });
        pop('look').addEventListener('input', function (ev) {
            if (ev.target === tint) S.look.tint = hexOk(tint.value, NAVY);
            else if (ev.target === strength) S.look.strength = strength.value / 100;
            else if (ev.target === bright) S.look.brightness = bright.value / 100;
            else if (ev.target === contrast) S.look.contrast = contrast.value / 100;
            else return;
            outputs();
            lookChanged();
        });
        $('imp-look-reset').addEventListener('click', function () {
            S.look = { kind: 'none', tint: hexOk(tint.value, NAVY), strength: 1, brightness: 0, contrast: 0 };
            strength.value = 100; bright.value = 0; contrast.value = 0;
            var r = pop('look').querySelector('input[name="imp-look"][value="none"]');
            if (r) r.checked = true;
            outputs();
            lookChanged();
        });
        outputs();
    })();

    // Frame + credit
    function syncFrameRadios() {
        var r = pop('frame').querySelector('input[name="imp-frame"][value="' + S.frame + '"]');
        if (r) r.checked = true;
        $('imp-edit-title').disabled = false;
        $('imp-flip-badge').disabled = S.frame === 'none';
    }
    pop('frame').addEventListener('change', function (ev) {
        if (ev.target.name === 'imp-frame') {
            setFrame(ev.target.value);
            syncFrameRadios();
        } else if (ev.target.id === 'imp-credit-on') {
            S.credit = ev.target.checked;
        } else {
            return;
        }
        updateToolValues();
        draw();
    });
    $('imp-edit-title').addEventListener('click', function () { openEditor(); });
    $('imp-flip-badge').addEventListener('click', flipBadge);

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
        el.innerHTML = '<label class="imp-check"><input type="checkbox" id="imp-credit-on"' + (S.credit ? ' checked' : '')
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
                        + (f.key === S.font ? ' checked' : '') + '><span class="imp-font-sample" data-font="' + f.key + '">'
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
            S.font = ev.target.value;
            updateToolValues();
            var f = fontByKey(S.font);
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
            var grad = S.fill.mode === 'gradient';
            show($('imp-c2-row'), grad);
            show($('imp-dir-row'), grad);
            $('imp-c1-label').textContent = grad ? 'From' : 'Color';
        }
        pop('color').addEventListener('change', function (ev) {
            if (ev.target.name === 'imp-fill') S.fill.mode = ev.target.value;
            else if (ev.target.name === 'imp-dir') S.fill.dir = ev.target.value;
            else return;
            sync();
            updateToolValues();
            redraw();
        });
        pop('color').addEventListener('input', function (ev) {
            if (ev.target === c1) S.fill.c1 = hexOk(c1.value, NAVY);
            else if (ev.target === c2) S.fill.c2 = hexOk(c2.value, NAVY);
            else return;
            updateToolValues();
            redraw();
        });
        $('imp-color-reset').addEventListener('click', function () {
            S.fill = { mode: 'solid', c1: NAVY, c2: S.fill.c2, dir: S.fill.dir };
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
            S.title = eventTitle(evs[+b.getAttribute('data-i')]);
            S.titleTouched = true;
            if (!isBannerFrame()) { setFrame('banner_left'); syncFrameRadios(); }
            closeAllPops(true);
            updateToolValues();
            draw();
            say('Title set to ' + S.title + '.');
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
            S.crops = {};
            S.credit = true;
            if (!S.titleTouched || S.title === prevTitle) {
                S.title = photo.Title;
                S.titleTouched = false;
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
    function baseName() { return slug(S.title || (S.photo && S.photo.Title)); }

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
            return loadFont(S.font).then(function () { return m; });
        });
    }

    function renderSize(key) {
        var z = Core.SIZES[key];
        var c = document.createElement('canvas');
        c.width = z.w;
        c.height = z.h;
        var x = c.getContext('2d', { willReadFrequently: true });
        var crop = cropFor(key);
        var m = S.master;
        var mw = m.naturalWidth || m.width;
        var r = mw / S.photo.Width;
        x.imageSmoothingQuality = 'high';
        x.drawImage(m, crop.x * r, crop.y * r, crop.w * r, crop.h * r, 0, 0, z.w, z.h);
        if (!lookIsNeutral(S.look)) {
            var data = x.getImageData(0, 0, z.w, z.h);
            Core.applyLook(data.data, S.look);
            x.putImageData(data, 0, 0);
        }
        drawFrame(x, layout(x, key), 1, false);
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
            return renderSize(S.size).then(function (b) {
                save(b, baseName() + '-' + S.size + '.jpg');
                afterExport('Downloaded ' + size().label + '.');
            });
        });
    });

    els.dlAll.addEventListener('click', function () {
        run(function () {
            var files = [];
            var name = baseName();
            // With 14 sizes, "Download all sizes" zips the current size's group.
            var group = groupOf(S.size);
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
            return renderSize(S.size).then(function (b) {
                var file = new File([b], baseName() + '-' + S.size + '.jpg', { type: 'image/jpeg' });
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
            if (S.photo) { fitCanvas(); draw(); }
        }, 80);
    }
    if (window.ResizeObserver) new ResizeObserver(onResize).observe(els.area);
    window.addEventListener('resize', onResize);

    // ---- start ----

    setToolsEnabled(false);
    syncFrameRadios();
    updateToolValues();
    sheetHeight();
    sideHeight();
    if (Array.isArray(C.events) && C.eventId) {
        for (var i = 0; i < C.events.length; i++) {
            if (+C.events[i].id === +C.eventId) {
                S.title = eventTitle(C.events[i]);
                S.titleTouched = true;
                break;
            }
        }
    }
    var starting = [loadBadge(), loadFont(S.font)];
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
