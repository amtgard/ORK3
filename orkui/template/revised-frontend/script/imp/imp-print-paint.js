/*
 * ImpPrintPaint: one painter for any Print Studio display list
 * (print-design §8.6, §9.3). The preview, the design thumbnails and every
 * export (PDF strips, PNG, screens) draw ImpPrintCore.layout()'s `L` through
 * paint(), so what the studio shows is what prints.
 *
 *   measurer(ctx2d, style) -> measure(text, px, role)
 *       roles: 'title' (style.font), 'body' (style.bodyFont), 'credit' (the
 *       body face at ImpFonts.creditWeight), 'caps' (Open Sans 700, glyph by
 *       glyph, with the CAPS_TRACK tracking the painter sets between glyphs,
 *       so a tracked line measures exactly as it is drawn).
 *
 *   paint(ctx2d, L, assets, opts)
 *       assets: {photo: CanvasImageSource|null, or a list of them, one for
 *                each of doc.photos (null while one loads); the crop is taken
 *                on the source's own size), badge: CanvasImageSource|null, photos: doc.photos (the refs a photo
 *                item's `ref` indexes: focus and zoom) or ref: one ref,
 *                look: the doc's look (style.look) for opts.look === true}
 *       REQUIRED for WYSIWYG: L carries no focus/zoom, look or fonts, so every
 *       caller (studio preview, PDF and PNG export) must pass
 *       assets.photos = doc.photos, assets.look = doc.style.look and
 *       opts.style = doc.style; forDoc(doc, assets, opts) fills them in.
 *       (fx/fy/zoom on the photo item itself win over assets.photos.)
 *       opts:   {scale (canvas px per layout px), view: {x, y, w, h} (layout
 *                px drawn at the canvas origin; x and y default to 0),
 *                clip: {y, h}|null (a strip in layout px: the canvas is
 *                clipped to it and items that don't meet it are skipped;
 *                text counts 0.6 px of ink past its box on each side),
 *                qr: 'draw'|'plate', look: true|false|lookObject,
 *                guides: false, style: {font, bodyFont} (the doc's style;
 *                defaults to Open Sans), trace: fn(item, i) (called before
 *                each item is painted; tests and debugging), photocopy:
 *                true ("See it photocopied", PS-22: after the items, the
 *                drawn area (the strip, when clipped) is turned into the
 *                stepped gray of a black-and-white copier, through
 *                ImpPrintCore.copyTone; guides stay in colour)}
 *
 *   photocopyData(rgba)  the same copier pass on raw RGBA bytes, in place;
 *       COPY_LEVELS: the gray bytes it can write (#111111 toner to paper).
 *
 *   forDoc(doc, assets, opts) -> {assets, opts}  copies of assets and opts
 *       with photos, look and style taken from the normalized doc wherever
 *       the caller didn't set them.
 *   thumb(canvas, doc, ctx, assets) -> L   a small preview fitted and centred
 *       in the canvas, clipped to the trim, the QR drawn as a plate.
 *   hit(L, x, y) -> item|null              the topmost editable item at a
 *       layout point (text with an edit path, the photo, the badge, the QR
 *       code, the sign arrow), or null on paper and fills. A sheet covers the
 *       prints under it.
 *
 * Rules: QR modules are fillRect runs at integer canvas pixels, never a
 * scaled bitmap, and adjacent modules share their pixel edge (no seams);
 * qr: 'plate' paints only the white plate (the PDF adds vector modules on
 * top). The photo is drawn from ImpPrintCore.photoCrop(); with a look it is
 * applied with ImpCore.applyLook to the photo's rectangle only (the preview
 * passes a pre-looked rendition and look: false); with L.mono the photo is
 * always set black and white. Tracked caps are set grapheme by grapheme, as
 * imp-studio.js drawBlock does.
 *
 * Every coordinate is mapped by hand (no canvas transform), so a recording
 * context sees canvas pixels and the QR snaps to whole pixels.
 * UMD: module.exports in node, root.ImpPrintPaint in the browser.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        var fonts = null;
        try { fonts = require('./imp-fonts.js'); } catch (e) { fonts = null; }
        module.exports = factory(require('./imp-core.js'), require('./imp-print-core.js'), fonts, require('./imp-post-art.js'), root);
    } else {
        root.ImpPrintPaint = factory(root.ImpCore, root.ImpPrintCore, null, root.ImpPostArt, root);
    }
})(this, function (ImpCore, PrintCore, nodeFonts, Art, root) {
    'use strict';

    var CAPS_TRACK = 0.12;            // the tracking ImpPrintCore gives tracked caps (rank, month), per px
    var INK = '#111111', PAPER = '#ffffff';
    var PLACEHOLDER = '#c9ced6';      // a photo that hasn't decoded yet
    var GUIDE_TRIM = 'rgba(17,17,17,0.45)', GUIDE_SAFE = '#1f8fd6';
    var BASELINE = 0.92;              // first baseline below the line top, per px (as imp-studio.js)
    var LINE_BOX = 1.2;               // a line's own height, per px (ImpPrintCore's blockH)
    // Ink past a text box, per px, on each side: script and blackletter faces
    // (line factors 1.6 to 1.9 in ImpFonts) send swashes above the line top and
    // descenders ~0.92 + 0.5 px below it. Strip culling widens text by this so
    // a strip edge in that band still draws the glyphs; the canvas clip is the real bound.
    var INK_OVERFLOW = 0.6;

    var COPY_INK = 17;                // #111111: the darkest a copy prints (the house ink)

    function core() { return ImpCore || (root && root.ImpCore) || null; }
    function pcore() { return PrintCore || (root && root.ImpPrintCore) || null; }
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function num(v, def) { return typeof v === 'number' && isFinite(v) ? v : def; }

    // ---- fonts ----

    function fontsLib() { return nodeFonts || (root && root.ImpFonts) || null; }
    function faceFor(key) { return fontsLib().byKey(key); }
    function css(face, px, weight) { return fontsLib().css(face, px, weight); }
    function creditWeight(face) { return fontsLib().creditWeight(face); }
    function capsCss(px) { return '700 ' + px + 'px "Open Sans", Helvetica, Arial, sans-serif'; }
    function graphemes(text) { return core().graphemes(text); }
    function glyphsWidth(c, g) {
        var w = 0;
        for (var i = 0; i < g.length; i++) w += c.measureText(g[i]).width;
        return w;
    }
    // The font a text role is set in, at px.
    function roleFont(role, px, style) {
        style = isObj(style) ? style : {};
        if (role === 'caps') return capsCss(px);
        if (role === 'title') return css(faceFor(style.font), px);
        var bf = faceFor(style.bodyFont);
        return role === 'credit' ? css(bf, px, creditWeight(bf)) : css(bf, px);
    }

    /** measure(text, px, role) in layout px; see the header for the roles. */
    function measurer(c, style) {
        return function (text, px, role) {
            text = text === null || text === undefined ? '' : String(text);
            if (!text) return 0;
            c.font = roleFont(role, px, style);
            if (role === 'caps') {
                var g = graphemes(text);
                return glyphsWidth(c, g) + CAPS_TRACK * px * Math.max(0, g.length - 1);
            }
            return c.measureText(text).width;
        };
    }

    // ---- geometry ----

    // The vertical extent of an item in layout px, or null when it always paints
    // (borders). Text reaches INK_OVERFLOW px past its box on both sides.
    function extentY(it) {
        switch (it.kind) {
            case 'text': {
                if (!it.box) return null;
                var m = INK_OVERFLOW * num(it.px, 0);
                return { y0: it.box.y - m, y1: it.box.y + it.box.h + m };
            }
            case 'qr': return { y0: it.y, y1: it.y + it.size };
            case 'rule': {
                var hw = num(it.w, 0) / 2;
                return { y0: Math.min(it.y1, it.y2) - hw, y1: Math.max(it.y1, it.y2) + hw };
            }
            case 'border': return null;
            case 'sheet': return tiltedY(it.x + it.w / 2, it.y + it.h / 2, it.w, it.h, it.angle, it.u);
            case 'pattern': return it.edge ? extentY(it.edge) : { y0: it.y, y1: it.y + it.h };
            case 'plaque': return { y0: it.y - 5 * it.u, y1: it.y + it.h + 5 * it.u };
            case 'photo':
            case 'shape':
                if (it.mask) return { y0: it.y - it.rim, y1: it.y + it.h + it.rim };
                if (it.print) return tiltedY(it.print.cx, it.print.cy, it.print.w, it.print.h, it.print.angle, it.print.u);
                return { y0: it.y, y1: it.y + it.h };
            default: return { y0: it.y, y1: it.y + it.h };
        }
    }
    // A tilted piece of paper, with room for its shadow, pin or tape.
    function tiltedY(cx, cy, w, h, angle, u) {
        var a = Math.abs(angle) * Math.PI / 180, half = (w * Math.sin(a) + h * Math.cos(a)) / 2 + 5 * u;
        return { y0: cy - half, y1: cy + half };
    }
    // (x, y) turned back about a print's centre, where its photo's box is upright.
    function untilt(p, x, y) {
        var a = -p.angle * Math.PI / 180, c = Math.cos(a), s = Math.sin(a), dx = x - p.cx, dy = y - p.cy;
        return { x: p.cx + dx * c - dy * s, y: p.cy + dx * s + dy * c };
    }
    function meetsStrip(y0, y1, clip) { return !clip || (y0 < clip.y + clip.h && y1 > clip.y); }

    // The box hit() tests for an editable item, or null when the item isn't editable.
    function hitBox(it) {
        if (!isObj(it)) return null;
        if (it.kind === 'text') return it.edit && it.box ? it.box : null;
        if (it.kind === 'qr') return { x: it.x, y: it.y, w: it.size, h: it.size };
        if (it.kind === 'photo' || it.kind === 'badge' || it.kind === 'arrow' || isPaper(it)) return { x: it.x, y: it.y, w: it.w, h: it.h };
        return null;
    }

    function isPaper(it) { return it.kind === 'sheet' || it.kind === 'plaque'; }

    /** The topmost editable item at layout point (x, y), or null. */
    function hit(L, x, y) {
        if (!isObj(L) || !Array.isArray(L.items)) return null;
        for (var i = L.items.length - 1; i >= 0; i--) {
            var it = L.items[i], b = hitBox(it), q = it && it.print ? untilt(it.print, x, y) : { x: x, y: y };
            if (b && q.x >= b.x && q.x <= b.x + b.w && q.y >= b.y && q.y <= b.y + b.h) return isPaper(it) ? null : it;
        }
        return null;
    }

    // ---- painting ----

    // A CSS-angle linear gradient across rect r (canvas px): 0deg runs bottom
    // to top, 90deg left to right; stops spread evenly (tone: dark foot, light head).
    function fillStyleFor(c, stops, angle, r) {
        if (!Array.isArray(stops) || !stops.length) return PAPER;
        if (stops.length === 1 || typeof c.createLinearGradient !== 'function') return stops[0];
        var a = num(angle, 0) * Math.PI / 180;
        var dx = Math.sin(a), dy = -Math.cos(a);
        var half = (Math.abs(r.w * dx) + Math.abs(r.h * dy)) / 2;
        var cx = r.x + r.w / 2, cy = r.y + r.h / 2;
        var g = c.createLinearGradient(cx - dx * half, cy - dy * half, cx + dx * half, cy + dy * half);
        for (var i = 0; i < stops.length; i++) g.addColorStop(i / (stops.length - 1), stops[i]);
        return g;
    }

    function paintFill(c, it, M) {
        var r = M.rect(it.x, it.y, it.w, it.h);
        c.fillStyle = fillStyleFor(c, it.stops, it.angle, r);
        c.fillRect(r.x, r.y, r.w, r.h);
        if (it.stroke) {
            var lw = M.pt1;
            c.strokeStyle = it.stroke;
            c.lineWidth = lw;
            c.strokeRect(r.x + lw / 2, r.y + lw / 2, Math.max(0, r.w - lw), Math.max(0, r.h - lw));
        }
    }

    function sourceSize(img) {
        if (!img) return null;
        var w = num(img.naturalWidth, 0) || num(img.videoWidth, 0) || num(img.width, 0);
        var h = num(img.naturalHeight, 0) || num(img.videoHeight, 0) || num(img.height, 0);
        return w > 0 && h > 0 ? { w: w, h: h } : null;
    }
    // The photo's focus and zoom: on the item itself when the layout carries
    // them, else doc.photos[it.ref] (assets.photos), else assets.ref, else centred at zoom 1.
    function refFor(it, assets) {
        if (typeof it.fx === 'number' || typeof it.fy === 'number' || typeof it.zoom === 'number') {
            return { fx: num(it.fx, 0.5), fy: num(it.fy, 0.5), zoom: num(it.zoom, 1) };
        }
        if (Array.isArray(assets.photos) && isObj(assets.photos[it.ref])) return assets.photos[it.ref];
        if (isObj(assets.ref)) return assets.ref;
        return { fx: 0.5, fy: 0.5, zoom: 1 };
    }

    // ---- loose prints: the surface, the paper, what holds it ----

    // The same numbers every time, so each strip of a page draws the same grain.
    function dice(seed) {
        return function () {
            seed = (seed * 1103515245 + 12345) % 2147483648;
            return seed / 2147483648;
        };
    }
    function mix(a, b, k) {
        function ch(h, i) { return parseInt(h.substr(i, 2), 16); }
        return 'rgb(' + [1, 3, 5].map(function (i) { return Math.round(ch(a, i) + (ch(b, i) - ch(a, i)) * k); }).join(',') + ')';
    }
    var SURFACES = {
        board: function (c, it, M) {
            var rnd = dice(7), n = Math.round(it.w * it.h / (it.u * it.u) * 1.1), tones = ['#a87440', '#8f5f30', '#dcb27a', '#e6c391', '#b98149'];
            fill(c, it, M, '#c8965a');
            for (var i = 0; i < n; i++) {
                var x = it.x + rnd() * it.w, y = it.y + rnd() * it.h, a = (0.12 + rnd() * rnd() * 0.75) * it.u, b = a * (0.4 + rnd() * 0.6), t = tones[Math.floor(rnd() * tones.length)];
                if (a * M.s < 0.35 || !meetsStrip(y - a, y + a, M.clip)) continue;
                c.fillStyle = t;
                c.beginPath();
                c.moveTo(M.X(x - a), M.Y(y));
                c.lineTo(M.X(x - a * 0.2), M.Y(y - b));
                c.lineTo(M.X(x + a), M.Y(y - b * 0.3));
                c.lineTo(M.X(x + a * 0.3), M.Y(y + b));
                c.fill();
            }
        },
        table: function (c, it, M) {
            var rnd = dice(23), ph = 15 * it.u, y = it.y - 6 * it.u;
            fill(c, it, M, '#7a5233');
            for (; y < it.y + it.h; y += ph) {
                var shade = rnd(), lines = 16, seen = meetsStrip(y - it.u, y + ph + it.u, M.clip);
                if (seen) { c.fillStyle = mix('#6d4729', '#94683f', shade); c.fillRect(M.X(it.x), M.Y(y), it.w * M.s, ph * M.s); }
                for (var i = 0; i < lines; i++) {
                    var gy = y + ph * (i + rnd()) / lines, bend = (rnd() - 0.5) * 2.4 * it.u, a = 0.1 + rnd() * 0.22, dark = rnd() < 0.72, lw = (0.08 + rnd() * 0.3) * it.u;
                    if (!seen || lw * M.s < 0.12) continue;
                    c.strokeStyle = dark ? 'rgba(48,26,10,' + a + ')' : 'rgba(214,168,118,' + a * 0.8 + ')';
                    c.lineWidth = lw * M.s;
                    c.beginPath();
                    c.moveTo(M.X(it.x), M.Y(gy));
                    c.bezierCurveTo(M.X(it.x + it.w * 0.3), M.Y(gy + bend), M.X(it.x + it.w * 0.7), M.Y(gy - bend), M.X(it.x + it.w), M.Y(gy + bend * 0.3));
                    c.stroke();
                }
                if (seen) { c.fillStyle = '#38200f'; c.fillRect(M.X(it.x), M.Y(y), it.w * M.s, Math.max(1, 0.35 * it.u * M.s)); }
            }
        },
        wall: function (c, it, M) {
            var rnd = dice(41), rh = 11 * it.u, y = it.y - 4 * it.u, gap = 0.7 * it.u;
            fill(c, it, M, '#6d6a64');
            for (; y < it.y + it.h; y += rh) {
                for (var x = it.x - rnd() * 18 * it.u; x < it.x + it.w;) {
                    var w = (15 + rnd() * 13) * it.u, tone = rnd(), specks = 26;
                    if (meetsStrip(y, y + rh, M.clip)) {
                        var r = M.rect(x + gap / 2, y + gap / 2, w - gap, rh - gap), e = Math.max(1, 0.35 * it.u * M.s);
                        c.fillStyle = 'rgba(255,255,255,0.28)';
                        roundRectPath(c, r.x, r.y, r.w, r.h, it.u * M.s);
                        c.fill();
                        c.fillStyle = 'rgba(30,28,25,0.35)';
                        roundRectPath(c, r.x + e, r.y + e, r.w - e, r.h - e, it.u * M.s);
                        c.fill();
                        c.fillStyle = mix('#8f8b84', '#aeaaa1', tone);
                        roundRectPath(c, r.x + e, r.y + e, r.w - 2 * e, r.h - 2 * e, it.u * M.s);
                        c.fill();
                    }
                    for (var i = 0; i < specks; i++) {
                        var sx = x + gap + rnd() * (w - 3 * gap), sy = y + gap + rnd() * (rh - 3 * gap), a = (0.15 + rnd() * 0.5) * it.u, lit = rnd() < 0.4;
                        if (a * M.s < 0.35 || !meetsStrip(sy, sy + a, M.clip)) continue;
                        c.fillStyle = lit ? 'rgba(255,255,255,0.14)' : 'rgba(40,36,30,0.16)';
                        c.fillRect(M.X(sx), M.Y(sy), a * M.s, a * 0.7 * M.s);
                    }
                    x += w;
                }
            }
        }
    };
    function fill(c, it, M, color) {
        var r = M.rect(it.x, it.y, it.w, it.h);
        c.fillStyle = color;
        c.fillRect(r.x, r.y, r.w, r.h);
    }
    // A w x h paper about the origin, already turned: its shadow, the paper, an outline when line is set.
    function paper(c, w, h, color, line, us) {
        if (!line) { c.shadowColor = 'rgba(0,0,0,0.42)'; c.shadowBlur = 1.8 * us; c.shadowOffsetX = 0.35 * us; c.shadowOffsetY = 0.8 * us; }
        c.fillStyle = color;
        c.fillRect(-w / 2, -h / 2, w, h);
        c.shadowColor = 'rgba(0,0,0,0)';
        if (line) { c.strokeStyle = line; c.lineWidth = Math.max(1, 0.25 * us); c.strokeRect(-w / 2, -h / 2, w, h); }
    }
    function dot(c, x, y, r, color) {
        c.fillStyle = color;
        c.beginPath();
        c.arc(x, y, r, 0, Math.PI * 2);
        c.fill();
    }
    // What holds a paper up, at (x, y): a push pin, or a strip of tape.
    function holder(c, hold, x, y, pin, us, plain) {
        if (hold === 'pin') {
            if (!plain) dot(c, x + 0.5 * us, y + 0.8 * us, 1.15 * us, 'rgba(0,0,0,0.35)');
            dot(c, x, y, 1.25 * us, pin);
            if (plain) return;
            dot(c, x, y, 0.75 * us, 'rgba(0,0,0,0.2)');
            dot(c, x - 0.15 * us, y - 0.2 * us, 0.7 * us, pin);
            dot(c, x - 0.35 * us, y - 0.45 * us, 0.25 * us, 'rgba(255,255,255,0.75)');
        } else if (hold === 'tape') {
            c.save();
            c.translate(x, y);
            c.rotate(-0.06);
            c.fillStyle = plain ? '#ffffff' : 'rgba(240,226,176,0.82)';
            c.fillRect(-5 * us, -1.5 * us, 10 * us, 3 * us);
            if (plain) { c.strokeStyle = pin; c.lineWidth = Math.max(1, 0.25 * us); c.strokeRect(-5 * us, -1.5 * us, 10 * us, 3 * us); }
            c.restore();
        }
    }
    function paintSheet(c, it, M) {
        var us = it.u * M.s, w = it.w * M.s, h = it.h * M.s;
        c.translate(M.X(it.x + it.w / 2), M.Y(it.y + it.h / 2));
        c.rotate(it.angle * Math.PI / 180);
        paper(c, w, h, it.color, it.line, us);
        if (it.hold) [-1, 1].forEach(function (side) { holder(c, it.hold, side * (w / 2 - (it.hold === 'tape' ? 6 : 2) * us), -h / 2 + (it.hold === 'tape' ? 0 : 1.6) * us, it.pin, us, !!it.line); });
    }
    // The photo into (x, y, w, h), pw x ph on the page. A look is applied on a canvas
    // of its own, so what lies round a tilted or cut-out photo keeps its colors.
    function drawLooked(c, img, crop, x, y, w, h, pw, ph, look) {
        if (!crop) { c.fillStyle = PLACEHOLDER; c.fillRect(x, y, w, h); return; }
        if (!look || !root || !root.document) { c.drawImage(img, crop.x, crop.y, crop.w, crop.h, x, y, w, h); return; }
        var cv = root.document.createElement('canvas');
        cv.width = Math.max(1, Math.ceil(pw));
        cv.height = Math.max(1, Math.ceil(ph));
        var g = cv.getContext('2d');
        g.drawImage(img, crop.x, crop.y, crop.w, crop.h, 0, 0, cv.width, cv.height);
        applyLookTo(g, { x: 0, y: 0, w: cv.width, h: cv.height }, { clipPx: null }, look);
        c.drawImage(cv, x, y, w, h);
    }
    // it's shape as the path of its own w x h box: -> {p, w, h}, with the canvas set to draw in that box.
    function intoShape(c, it, M) {
        var S = core().SHAPES.filter(function (x) { return x.key === it.mask; })[0];
        c.translate(M.X(it.x), M.Y(it.y));
        c.lineJoin = 'round';
        if (it.tail) {   // a banner of any length keeps the cut of its foot
            var w = it.w * M.s, h = it.h * M.s, t = h - it.tail * M.s;
            return { p: new Path2D('M0 0H' + w + 'V' + h + 'L' + w * 0.75 + ' ' + t + 'L' + w / 2 + ' ' + h + 'L' + w / 4 + ' ' + t + 'L0 ' + h + 'Z'), w: w, h: h };
        }
        c.scale(it.w * M.s / S.w, it.h * M.s / S.h);
        return { p: Art.path(it.mask), w: S.w, h: S.h };
    }
    // The outline is stroked first, so only its outer half shows round the artwork.
    function rimShape(c, it, S) {
        if (!it.rim) return;
        c.strokeStyle = it.rimColor;
        c.lineWidth = 2 * it.rim * S.w / it.w;
        c.stroke(S.p);
    }
    function paintShape(c, it, M) {
        var S = intoShape(c, it, M);
        rimShape(c, it, S);
        c.fillStyle = it.color;
        c.fill(S.p, 'evenodd');
    }
    function paintCutout(c, it, img, crop, M, look) {
        var S = intoShape(c, it, M);
        rimShape(c, it, S);
        c.clip(S.p, 'evenodd');
        drawLooked(c, img, crop, 0, 0, S.w, S.h, it.w * M.s, it.h * M.s, look);
    }
    // The path of an edge item's colored side, clipped to the item.
    function edgeSide(c, it, M, out) {
        var y = it.side === 'top', b = it.box;
        c.translate(M.X(b.x), M.Y(b.y));
        Art.edgePath(c, it.look, { axis: y ? 'y' : 'x', at: (it.at - (y ? b.y : b.x)) * M.s, amp: it.amp * M.s, W: b.w * M.s, H: b.h * M.s, right: true }, out * M.s);
        c.translate(-M.X(b.x), -M.Y(b.y));
    }
    function clipTo(c, it, M) {
        var r = M.rect(it.x, it.y, it.w, it.h);
        c.beginPath();
        c.rect(r.x, r.y, r.w, r.h);
        c.clip();
    }
    function paintEdge(c, it, M) {
        clipTo(c, it, M);
        edgeSide(c, it, M, it.rim);
        c.fillStyle = it.rimColor;
        c.fill();
        edgeSide(c, it, M, 0);
        c.fillStyle = fillStyleFor(c, it.stops, it.angle, M.rect(it.box.x, it.box.y, it.box.w, it.box.h));
        c.fill();
    }
    function paintPattern(c, it, M) {
        var s = M.s;
        clipTo(c, it.edge || it, M);
        if (it.edge) { edgeSide(c, it.edge, M, 0); c.clip(); }
        c.translate(M.X(it.x), M.Y(it.y));
        Art.pattern(c, it.look, {
            W: it.w * s, H: it.h * s, u: it.u * s, x: it.px * s, y: it.py * s, accent: it.accent, light: it.light,
            busy: it.busy.map(function (b) { return { x: b.x * s, y: b.y * s, w: b.w * s, h: b.h * s }; })
        });
    }
    // White paper with scooped corners and a line inside its edge.
    function paintPlaque(c, it, M) {
        var us = it.u * M.s;
        function outline(d) {
            var r = M.rect(it.x + d, it.y + d, it.w - 2 * d, it.h - 2 * d), q = it.r * M.s, P = Math.PI;
            c.beginPath();
            c.arc(r.x, r.y, q, P / 2, 0, true);
            c.arc(r.x + r.w, r.y, q, P, P / 2, true);
            c.arc(r.x + r.w, r.y + r.h, q, -P / 2, P, true);
            c.arc(r.x, r.y + r.h, q, 0, -P / 2, true);
            c.closePath();
        }
        if (!it.flat) { c.shadowColor = 'rgba(0,0,0,0.35)'; c.shadowBlur = 2 * us; c.shadowOffsetY = 0.6 * us; }
        c.fillStyle = it.color;
        outline(0);
        c.fill();
        c.shadowColor = 'rgba(0,0,0,0)';
        c.strokeStyle = it.line;
        c.lineWidth = Math.max(1, 0.35 * us);
        if (it.flat) c.stroke();
        outline(1.4 * it.u);
        c.stroke();
    }
    // A tilted print.
    function paintPrint(c, it, img, crop, M, look) {
        var p = it.print, s = M.s, us = p.u * s;
        var x = (it.x - p.cx) * s, y = (it.y - p.cy) * s, w = it.w * s, h = it.h * s;
        c.translate(M.X(p.cx), M.Y(p.cy));
        c.rotate(p.angle * Math.PI / 180);
        paper(c, p.w * s, p.h * s, PAPER, p.line, us);
        drawLooked(c, img, crop, x, y, w, h, w, h, look);
        holder(c, p.hold, 0, -p.h * s / 2 + (p.hold === 'pin' ? 1.3 : 0) * us, p.pin, us, !!p.line);
    }

    function paintPhoto(c, it, assets, M, look) {
        var r = M.rect(it.x, it.y, it.w, it.h);
        var img = Array.isArray(assets.photo) ? assets.photo[num(it.ref, 0)] : assets.photo;
        var sz = it.empty ? null : sourceSize(img);
        var P = pcore();
        var crop = sz && P ? P.photoCrop({ Width: sz.w, Height: sz.h }, refFor(it, assets), it) : null;
        if (it.print) { paintPrint(c, it, img, crop, M, look); return; }
        if (it.mask) { paintCutout(c, it, img, crop, M, look); return; }
        if (!crop) {
            c.fillStyle = PLACEHOLDER;
            c.fillRect(r.x, r.y, r.w, r.h);
            return;
        }
        c.drawImage(img, crop.x, crop.y, crop.w, crop.h, r.x, r.y, r.w, r.h);
        if (look) applyLookTo(c, r, M, look);
    }

    // The look on the photo's rectangle only (whole canvas pixels, inside the canvas and the strip).
    function applyLookTo(c, r, M, look) {
        if (typeof c.getImageData !== 'function' || typeof c.putImageData !== 'function') return;
        var x0 = Math.max(0, Math.round(r.x)), y0 = Math.max(0, Math.round(r.y));
        var x1 = Math.round(r.x + r.w), y1 = Math.round(r.y + r.h);
        if (c.canvas) { x1 = Math.min(x1, c.canvas.width); y1 = Math.min(y1, c.canvas.height); }
        if (M.clipPx) { y0 = Math.max(y0, Math.round(M.clipPx.y0)); y1 = Math.min(y1, Math.round(M.clipPx.y1)); }
        if (x1 <= x0 || y1 <= y0) return;
        try {
            var data = c.getImageData(x0, y0, x1 - x0, y1 - y0);
            core().applyLook(data.data, look);
            c.putImageData(data, x0, y0);
        } catch (e) { /* a tainted canvas: leave the photo as drawn */ }
    }

    // Heraldry saved without transparency is a hard-edged box on a coloured
    // band. Its corner colour when all four corners are opaque and alike, else
    // ''; read once per image.
    var cornerOf = typeof WeakMap === 'function' ? new WeakMap() : null;
    function boxColor(img) {
        if (!cornerOf || !root || !root.document || !img || typeof img !== 'object') return '';
        if (cornerOf.has(img)) return cornerOf.get(img);
        var out = '';
        try {
            var cv = root.document.createElement('canvas'), n = 24;
            cv.width = cv.height = n;
            var x = cv.getContext('2d');
            x.drawImage(img, 0, 0, n, n);
            var d = x.getImageData(0, 0, n, n).data;
            var at = [0, n - 1, n * (n - 1), n * n - 1].map(function (i) { return [d[i * 4], d[i * 4 + 1], d[i * 4 + 2], d[i * 4 + 3]]; });
            var same = at.every(function (p) {
                return p[3] > 250 && Math.abs(p[0] - at[0][0]) + Math.abs(p[1] - at[0][1]) + Math.abs(p[2] - at[0][2]) < 40;
            });
            if (same) out = 'rgb(' + at[0].slice(0, 3).join(',') + ')';
        } catch (e) { out = ''; }
        cornerOf.set(img, out);
        return out;
    }

    function paintBadge(c, it, assets, M) {
        var r = M.rect(it.x, it.y, it.w, it.h);
        var box = it.backing === 'plate' ? '' : boxColor(assets.badge);
        if (box) {
            // A rounded plate in the art's own ground, with a little air round it.
            var edge = Math.min(r.w, r.h);
            c.fillStyle = box;
            roundRectPath(c, r.x, r.y, r.w, r.h, edge * 0.14);
            c.fill();
            r = { x: r.x + edge * 0.06, y: r.y + edge * 0.06, w: r.w - edge * 0.12, h: r.h - edge * 0.12 };
        }
        if (it.backing === 'plate') {
            c.fillStyle = PAPER;
            c.fillRect(r.x, r.y, r.w, r.h);
            var pad = Math.min(r.w, r.h) * 0.06;
            r = { x: r.x + pad, y: r.y + pad, w: r.w - 2 * pad, h: r.h - 2 * pad };
        }
        var sz = sourceSize(assets.badge);
        if (!sz || r.w <= 0 || r.h <= 0) return;
        var k = Math.min(r.w / sz.w, r.h / sz.h);
        var w = sz.w * k, h = sz.h * k;
        c.drawImage(assets.badge, r.x + (r.w - w) / 2, r.y + (r.h - h) / 2, w, h);
    }

    function paintText(c, it, M, style) {
        var lines = Array.isArray(it.lines) ? it.lines : [];
        if (!lines.length) return;
        var px = num(it.px, 0), lineH = num(it.lineH, px * 1.14), s = M.s;
        if (!(px > 0)) return;
        var role = it.face === 'caps' ? 'caps' : (it.role === 'credit' ? 'credit' : (it.face === 'title' ? 'title' : 'body'));
        c.fillStyle = it.ink || INK;
        c.textBaseline = 'alphabetic';
        c.font = roleFont(role, px * s, style);
        var boxW = it.box ? it.box.w * s : 0;
        var over = INK_OVERFLOW * px;
        for (var i = 0; i < lines.length; i++) {
            var top = it.top + i * lineH;
            if (!meetsStrip(top - over, top + px * LINE_BOX + over, M.clip)) continue;
            var by = M.Y(top + px * BASELINE);
            if (it.track) {
                // Tracked caps, glyph by glyph; the tracking gives way before the box does.
                var g = graphemes(lines[i]);
                var gw = glyphsWidth(c, g), tr = it.track * px * s;
                if (g.length > 1 && boxW > 0 && gw + tr * (g.length - 1) > boxW) tr = Math.max(0, (boxW - gw) / (g.length - 1));
                var w = gw + tr * Math.max(0, g.length - 1);
                var ax = M.X(it.x);
                var x = it.align === 'right' ? ax - w : (it.align === 'center' ? ax - w / 2 : ax);
                c.textAlign = 'left';
                for (var j = 0; j < g.length; j++) {
                    c.fillText(g[j], x, by);
                    x += c.measureText(g[j]).width + tr;
                }
            } else {
                c.textAlign = it.align === 'center' || it.align === 'right' ? it.align : 'left';
                if (boxW > 0) c.fillText(lines[i], M.X(it.x), by, boxW);
                else c.fillText(lines[i], M.X(it.x), by);
            }
        }
    }

    // A rounded rectangle path (arcTo: every canvas has it).
    function roundRectPath(c, x, y, w, h, r) {
        r = Math.max(0, Math.min(r, w / 2, h / 2));
        c.beginPath();
        c.moveTo(x + r, y);
        c.lineTo(x + w - r, y);
        c.arcTo(x + w, y, x + w, y + r, r);
        c.lineTo(x + w, y + h - r);
        c.arcTo(x + w, y + h, x + w - r, y + h, r);
        c.lineTo(x + r, y + h);
        c.arcTo(x, y + h, x, y + h - r, r);
        c.lineTo(x, y + r);
        c.arcTo(x, y, x + r, y, r);
        c.closePath();
    }

    function paintChip(c, it, M) {
        var r = M.rect(it.x, it.y, it.w, it.h), lw = M.pt1;
        c.strokeStyle = it.stroke || INK;
        c.lineWidth = lw;
        roundRectPath(c, r.x + lw / 2, r.y + lw / 2, r.w - lw, r.h - lw, num(it.r, 0) * M.s - lw / 2);
        c.stroke();
    }

    // The solid label behind the date.
    function paintPill(c, it, M) {
        var r = M.rect(it.x, it.y, it.w, it.h);
        c.fillStyle = it.color || INK;
        roundRectPath(c, r.x, r.y, r.w, r.h, num(it.r, 0) * M.s);
        c.fill();
    }

    function paintPoly(c, it, M) {
        c.fillStyle = it.color || INK;
        c.beginPath();
        (it.points || []).forEach(function (q, i) { if (i) c.lineTo(M.X(q[0]), M.Y(q[1])); else c.moveTo(M.X(q[0]), M.Y(q[1])); });
        c.closePath();
        c.fill();
    }

    // One colour over the photo, top to bottom: stops [[position, alpha], …].
    function paintFade(c, it, M) {
        var r = M.rect(it.x, it.y, it.w, it.h), n = parseInt(String(it.color).slice(1), 16) || 0;
        var rgb = (n >> 16 & 255) + ',' + (n >> 8 & 255) + ',' + (n & 255) + ',';
        var g = c.createLinearGradient(0, r.y, 0, r.y + r.h);
        it.stops.forEach(function (s) { g.addColorStop(s[0], 'rgba(' + rgb + s[1] + ')'); });
        c.fillStyle = g;
        c.fillRect(r.x, r.y, r.w, r.h);
    }

    function paintRule(c, it, M) {
        c.strokeStyle = it.color || INK;
        c.lineWidth = num(it.w, 1) * M.s;
        c.lineCap = 'butt';
        c.beginPath();
        c.moveTo(M.X(it.x1), M.Y(it.y1));
        c.lineTo(M.X(it.x2), M.Y(it.y2));
        c.stroke();
    }

    // A block arrow in the unit square pointing right; turned about the centre.
    var ARROW = [[0, 0.38], [0.55, 0.38], [0.55, 0.12], [1, 0.5], [0.55, 0.88], [0.55, 0.62], [0, 0.62]];
    var ARROW_TURN = { right: 0, down: 90, left: 180, up: 270, up_right: 315, up_left: 225 };
    function paintArrow(c, it, M) {
        var turn = ARROW_TURN[it.dir];
        if (turn === undefined) return;
        var r = M.rect(it.x, it.y, it.w, it.h);
        var side = Math.min(r.w, r.h), cx = r.x + r.w / 2, cy = r.y + r.h / 2;
        var a = turn * Math.PI / 180, cos = Math.cos(a), sin = Math.sin(a);
        c.fillStyle = it.color || INK;
        c.beginPath();
        for (var i = 0; i < ARROW.length; i++) {
            var px = (ARROW[i][0] - 0.5) * side, py = (ARROW[i][1] - 0.5) * side;
            var x = cx + px * cos - py * sin, y = cy + px * sin + py * cos;
            if (i === 0) c.moveTo(x, y); else c.lineTo(x, y);
        }
        c.closePath();
        c.fill();
    }

    // Integer canvas pixels: each module edge is rounded once, so neighbours share it.
    function paintQr(c, it, M, mode) {
        var x0 = Math.round(M.X(it.x)), y0 = Math.round(M.Y(it.y));
        var x1 = Math.round(M.X(it.x + it.size)), y1 = Math.round(M.Y(it.y + it.size));
        c.fillStyle = it.plate || PAPER;
        c.fillRect(x0, y0, x1 - x0, y1 - y0);
        if (mode === 'plate' || !Array.isArray(it.runs) || !it.runs.length || !(it.module > 0)) return;
        var m = it.module, ox = it.x + num(it.quiet, 0), oy = it.y + num(it.quiet, 0);
        c.fillStyle = it.dark || INK;
        for (var i = 0; i < it.runs.length; i++) {
            var run = it.runs[i];
            var a = Math.round(M.X(ox + run.x * m)), b = Math.round(M.X(ox + (run.x + run.w) * m));
            var t = Math.round(M.Y(oy + run.y * m)), u = Math.round(M.Y(oy + (run.y + 1) * m));
            if (b > a && u > t) c.fillRect(a, t, b - a, u - t);
        }
    }

    function paintBorder(c, it, L, M) {
        var T = L.trim, ins = num(it.inset, 0);
        if (it.style === 'keyline') {
            c.strokeStyle = it.color || INK;
            c.lineWidth = num(it.lw, 1) * M.s;
            var r = M.rect(ins, ins, T.w - 2 * ins, T.h - 2 * ins);
            c.strokeRect(r.x, r.y, r.w, r.h);
        } else if (it.style === 'mat') {
            // Paper everywhere outside the safe box, out to the bleed.
            var B = num(L.bleed, 0), W = T.w + 2 * B;
            var S = L.safe || { x: ins, y: ins, w: T.w - 2 * ins, h: T.h - 2 * ins };
            c.fillStyle = it.color || PAPER;
            [
                [-B, -B, W, S.y + B],
                [-B, S.y + S.h, W, T.h + B - (S.y + S.h)],
                [-B, S.y, S.x + B, S.h],
                [S.x + S.w, S.y, T.w + B - (S.x + S.w), S.h]
            ].forEach(function (q) {
                var r = M.rect(q[0], q[1], q[2], q[3]);
                if (r.w > 0 && r.h > 0) c.fillRect(r.x, r.y, r.w, r.h);
            });
        }
    }

    function paintGuides(c, L, M) {
        c.save();
        c.lineWidth = 1;
        if (typeof c.setLineDash === 'function') c.setLineDash([]);
        c.strokeStyle = GUIDE_TRIM;
        var t = M.rect(0, 0, L.trim.w, L.trim.h);
        c.strokeRect(t.x, t.y, t.w, t.h);
        if (L.safe) {
            if (typeof c.setLineDash === 'function') c.setLineDash([6, 4]);
            c.strokeStyle = GUIDE_SAFE;
            var s = M.rect(L.safe.x, L.safe.y, L.safe.w, L.safe.h);
            c.strokeRect(s.x, s.y, s.w, s.h);
        }
        c.restore();
    }

    // The look to apply to the photo: black and white in mono; else the
    // requested look (opts.look an object, or true with assets.look), unless neutral.
    function lookFor(L, assets, opts) {
        if (L.mono) return { kind: 'bw', tint: '', strength: 1, brightness: 0, contrast: 0, saturation: 0, warmth: 0, dark: '' };
        var lk = opts.look === true ? assets.look : opts.look;
        if (!isObj(lk)) return null;
        if (core().lookIsNeutral(lk)) return null;
        if (lk.kind === 'duotone' && !lk.dark) {
            // The duotone's dark end is the design's fill, as in Image Studio.
            var band = (L.items || []).filter(function (i) { return i.kind === 'fill' && (i.role === 'band' || i.role === 'panel'); })[0];
            var copy = {};
            Object.keys(lk).forEach(function (k) { copy[k] = lk[k]; });
            copy.dark = band && band.stops ? band.stops[0] : '';
            // White paper behind the words (or no band at all) is not the design's color.
            var fill = isObj(opts.style) && isObj(opts.style.fill) ? opts.style.fill.stops : null;
            if ((!copy.dark || copy.dark === PAPER) && Array.isArray(fill)) copy.dark = fill[0];
            lk = copy;
        }
        return lk;
    }

    // ---- "See it photocopied" ----

    // The copier curve as a table: luma byte -> gray byte (built on first use from ImpPrintCore.copyTone).
    var copyLut = null;
    function copyTable() {
        if (copyLut) return copyLut;
        var P = pcore();
        var t = new Uint8Array(256);
        for (var y = 0; y < 256; y++) {
            var tone = P.copyTone(y / 255);
            t[y] = Math.round(COPY_INK + tone * (255 - COPY_INK));
        }
        copyLut = t;
        return t;
    }
    /** The gray bytes a copy can print, darkest first. */
    function copyLevels() {
        var t = copyTable(), seen = [];
        for (var i = 0; i < 256; i++) if (seen.indexOf(t[i]) < 0) seen.push(t[i]);
        return seen.sort(function (a, b) { return a - b; });
    }
    /** RGBA bytes -> the copier's stepped gray, in place (alpha kept). */
    function photocopyData(d) {
        var t = copyTable();
        for (var i = 0; i + 3 < d.length; i += 4) {
            var v = t[(299 * d[i] + 587 * d[i + 1] + 114 * d[i + 2] + 500) / 1000 | 0];
            d[i] = d[i + 1] = d[i + 2] = v;
        }
        return d;
    }
    // The copier pass over what paint() drew: the view (or the canvas), the strip rows when clipped.
    function photocopyCanvas(c, view, M) {
        if (typeof c.getImageData !== 'function' || typeof c.putImageData !== 'function') return;
        var cw = c.canvas ? c.canvas.width : Infinity, ch = c.canvas ? c.canvas.height : Infinity;
        var x1 = num(view.w, 0) > 0 ? Math.round(view.w * M.s) : cw;
        var y0 = 0, y1 = num(view.h, 0) > 0 ? Math.round(view.h * M.s) : ch;
        if (M.clipPx) { y0 = Math.max(0, Math.round(M.clipPx.y0)); y1 = Math.round(M.clipPx.y1); }
        x1 = Math.min(x1, cw);
        y1 = Math.min(y1, ch);
        if (!(x1 > 0) || !(y1 > y0) || !isFinite(x1) || !isFinite(y1)) return;
        try {
            var img = c.getImageData(0, y0, x1, y1 - y0);
            photocopyData(img.data);
            c.putImageData(img, 0, y0);
        } catch (e) { /* a tainted canvas: the preview stays in colour */ }
    }

    /** Paints display list L on ctx2d; see the header for assets and opts. */
    function paint(c, L, assets, opts) {
        if (!c || !isObj(L) || !Array.isArray(L.items)) return;
        assets = isObj(assets) ? assets : {};
        opts = isObj(opts) ? opts : {};
        var s = num(opts.scale, 1) > 0 ? num(opts.scale, 1) : 1;
        var view = isObj(opts.view) ? opts.view : {};
        var vx = num(view.x, 0), vy = num(view.y, 0);
        var clip = isObj(opts.clip) && num(opts.clip.h, 0) > 0 ? { y: num(opts.clip.y, 0), h: opts.clip.h } : null;
        var P = pcore();
        var M = {
            s: s,
            X: function (x) { return (x - vx) * s; },
            Y: function (y) { return (y - vy) * s; },
            rect: function (x, y, w, h) { return { x: (x - vx) * s, y: (y - vy) * s, w: w * s, h: h * s }; },
            pt1: P.pt(1) * s,
            clip: clip,
            clipPx: clip ? { y0: (clip.y - vy) * s, y1: (clip.y + clip.h - vy) * s } : null
        };
        var style = isObj(opts.style) ? opts.style : {};
        var qrMode = opts.qr === 'plate' ? 'plate' : 'draw';
        var look = lookFor(L, assets, opts);

        c.save();
        if (clip) {
            var cw = num(view.w, 0) > 0 ? view.w * s : (c.canvas ? c.canvas.width : (L.trim.w + 2 * num(L.bleed, 0)) * s);
            c.beginPath();
            c.rect(num(view.w, 0) > 0 ? 0 : M.X(-num(L.bleed, 0)), M.clipPx.y0, cw, clip.h * s);
            c.clip();
        }
        for (var i = 0; i < L.items.length; i++) {
            var it = L.items[i];
            if (!isObj(it)) continue;
            var e = extentY(it);
            if (e && !meetsStrip(e.y0, e.y1, clip)) continue;
            if (typeof opts.trace === 'function') opts.trace(it, i);
            c.save();
            switch (it.kind) {
                case 'fill': paintFill(c, it, M); break;
                case 'surface': (SURFACES[it.look] || SURFACES.board)(c, it, M); break;
                case 'sheet': paintSheet(c, it, M); break;
                case 'photo': paintPhoto(c, it, assets, M, look); break;
                case 'shape': paintShape(c, it, M); break;
                case 'edge': paintEdge(c, it, M); break;
                case 'pattern': paintPattern(c, it, M); break;
                case 'plaque': paintPlaque(c, it, M); break;
                case 'badge': paintBadge(c, it, assets, M); break;
                case 'text': paintText(c, it, M, style); break;
                case 'qr': paintQr(c, it, M, qrMode); break;
                case 'rule': paintRule(c, it, M); break;
                case 'arrow': paintArrow(c, it, M); break;
                case 'chip': paintChip(c, it, M); break;
                case 'pill': paintPill(c, it, M); break;
                case 'poly': paintPoly(c, it, M); break;
                case 'fade': paintFade(c, it, M); break;
                case 'border': paintBorder(c, it, L, M); break;
                default: break;
            }
            c.restore();
        }
        if (opts.photocopy === true) photocopyCanvas(c, view, M);
        if (opts.guides) paintGuides(c, L, M);
        c.restore();
    }

    /** {assets, opts} with doc.photos, doc.style.look and doc.style filled in where unset. */
    function forDoc(doc, assets, opts) {
        var d = isObj(doc) ? doc : {};
        var st = isObj(d.style) ? d.style : {};
        var a = {}, o = {};
        Object.keys(isObj(assets) ? assets : {}).forEach(function (k) { a[k] = assets[k]; });
        Object.keys(isObj(opts) ? opts : {}).forEach(function (k) { o[k] = opts[k]; });
        if (!Array.isArray(a.photos) && Array.isArray(d.photos)) a.photos = d.photos;
        if (a.look === undefined && isObj(st.look)) a.look = st.look;
        if (!isObj(o.style)) o.style = st;
        return { assets: a, opts: o };
    }

    /** A small preview of doc fitted and centred in canvas (QR as a plate); -> L. */
    function thumb(canvas, doc, ctx, assets) {
        var P = pcore();
        if (!canvas || typeof canvas.getContext !== 'function' || !P) return null;
        var c = canvas.getContext('2d');
        if (!c) return null;
        var d = P.normalizeDoc(doc);
        var L = P.layout(d, ctx, measurer(c, d.style));
        var W = canvas.width, H = canvas.height;
        var s = Math.min(W / L.trim.w, H / L.trim.h);
        if (!(s > 0)) return L;
        var vw = W / s, vh = H / s;
        var view = { x: -(vw - L.trim.w) / 2, y: -(vh - L.trim.h) / 2, w: vw, h: vh };
        assets = isObj(assets) ? assets : {};
        var a = {
            photo: assets.photo || null, badge: assets.badge || null,
            photos: d.photos, look: assets.look === undefined ? d.style.look : assets.look
        };
        c.clearRect(0, 0, W, H);
        c.save();
        c.beginPath();
        c.rect(-view.x * s, -view.y * s, L.trim.w * s, L.trim.h * s);
        c.clip();
        paint(c, L, a, { scale: s, view: view, qr: assets.qr === 'draw' ? 'draw' : 'plate', look: assets.looked ? false : true, style: d.style });
        c.restore();
        return L;
    }

    return {
        CAPS_TRACK: CAPS_TRACK,
        measurer: measurer,
        paint: paint,
        thumb: thumb,
        hit: hit,
        untilt: untilt,
        forDoc: forDoc,
        INK_OVERFLOW: INK_OVERFLOW,
        photocopyData: photocopyData,
        COPY_LEVELS: copyLevels()
    };
});
