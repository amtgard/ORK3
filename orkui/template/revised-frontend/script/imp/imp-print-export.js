/*
 * ImpPrintExport: Print Studio's print-ready files (print-design §8.7, §9.10;
 * spec PS-25, PS-27 to PS-29, PS-33).
 *
 *   prepare(doc, ctx) -> Promise<job>
 *       Re-reads every placed photo (ImpAjax/photo): a photo that is not
 *       active, or that the scope may no longer post, rejects with PHOTO_GONE
 *       (error.gone = [ids]). The credit comes from this reply, so a
 *       correction reaches an open studio. Fetches the master (no-store) and
 *       decodes it bounded, loads both faces and Open Sans, makes sure the
 *       badge and the QR matrix are in hand, lays the doc out and runs the
 *       preflight: any `block` rejects with its message. There is no way to
 *       a file that does not pass through here.
 *       ctx: {scope, api (ImpApi), fileUrl(id, size), level, wordmark,
 *             badgeImg, badgeFile, qr (the reply), fetchQr() -> Promise<reply>,
 *             eventChanges, today, group, title, designId, fonts (ImpFonts)}
 *   pdf(job, {mode: 'home'|'shop', nup, cropMarks, maxBytes: 25e6}, onProgress) -> Promise<file>
 *       cropMarks (Print shop only): the page grows 18 pt a side past the
 *       bleed for eight 0.25 pt marks (ImpPrintCore.cropMarks).
 *   png(job, {mode: 'home'}, onProgress) -> Promise<file>
 *   screens(job, onProgress) -> Promise<file>   "For screens": one JPEG
 *       1080 px wide (quality 0.92), laid out again with the credit floor
 *       raised to Image Studio's (opts.creditFloorPx), so the credit reads in
 *       a feed; a required credit that can't reach it rejects.
 *       file = {blob, name, mime, kind: 'pdf'|'png'|'jpeg', bytes, product, mode,
 *               nup, dpi, alt, credit, photoIds, title}
 *       onProgress({done, total, text}): strips done over strips total.
 *   exported(file, extra)   ImpShell.emit('export', {module: 'print', ...})
 *       for a file the person received (downloaded or shared).
 *   release(job)            frees the decoded master.
 *
 * Pure (node-tested in tests/js/imp-print-export.test.js):
 *   planPdf(L, {mode, nup, cropMarks}) -> {mode, nup, cropMarks, marks,
 *       product, viewport, pages: [{wPt, hPt, trimBox, bleedBox, cells:
 *       [{x, y, w, h}], cutLines, cut, marks, markLw}], regions, strips,
 *       qr: {color, rects}}
 *       Points, origin at the page's top-left. Regions and strips are in
 *       whole output pixels of the viewport (ImpPrintCore.regions and
 *       stripPlan, at most 4 megapixels a strip); the QR runs are rectangles
 *       in output pixels, drawn as vectors on every copy.
 *   assemble(plan, parts, info, date) -> Uint8Array   the PDF (ImpPdf): every
 *       part once as an image object, drawn in every cell, then the QR
 *       rectangles per cell, then the cut lines and the crop marks.
 *   canExport(findings, photos) -> {ok, reason}; goneIds(photos) -> [id]
 *   canShareFiles(nav) -> bool    navigator.canShare({files}) answers true.
 *   pickQuality({bpp, jpegPx, otherBytes, budget}), nextQuality(q),
 *   pngScale(pxW, pxH), pdfInfo(job), fileNameFor(job, ext, mode, nup)
 *   pdfInfo: Subject = the credit line(s) then the words of the piece;
 *       Keywords = "Photo: {credit}" for every placed credit-required photo
 *       (joined with "; "), or "Amtgard; {job label}" when there is none.
 *       Both lower-case (ImpPdf.create) and Info-dictionary keys.
 *   screensFloorPx(trimW, creditScale), screensLayout(job, measure) ->
 *       {L, floorPx, W, H, scale}
 *
 * Every photo strip is a JPEG (0.95, stepped down only to stay under the
 * size budget); everything else is lossless (flate with the PNG Up
 * predictor through CompressionStream), or JPEG 0.95 where the browser has
 * no CompressionStream. The credit is part of the raster, so every copy on
 * an n-up sheet carries it.
 *
 * UMD: module.exports in node; root.ImpPrintExport in the browser (after
 * imp-core.js, imp-pdf.js, imp-print-core.js and imp-print-paint.js).
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(require('./imp-core.js'), require('./imp-print-core.js'), require('./imp-pdf.js'), null, root);
    } else {
        root.ImpPrintExport = factory(root.ImpCore, root.ImpPrintCore, root.ImpPdf, root.ImpPrintPaint, root);
    }
})(this, function (ImpCore, PrintCore, ImpPdf, PrintPaint, root) {
    'use strict';

    var MAX_STRIP_PX = 4e6;
    var QUALITIES = [0.95, 0.9, 0.85, 0.8, 0.72];
    // Rough JPEG size at each step relative to 0.95, for the first estimate only.
    var REL_SIZE = { 0.95: 1, 0.9: 0.72, 0.85: 0.58, 0.8: 0.5, 0.72: 0.41 };
    var TARGET_BYTES = 22e6, MAX_BYTES = 25e6, PNG_MAX_PX = 16e6;
    var MASTER_EDGE = 6000;
    var PT_PER_PX = 72 / 300;
    var CREATOR = 'ORK Print Studio';
    var SCREENS_WIDTH = 1080, SCREENS_QUALITY = 0.92;

    var PHOTO_GONE = 'A photo in this design was taken down. Remove it to continue.';
    var RETRY = "Couldn't load the photo. Check your connection and try again.";
    var TOO_LARGE = "This device couldn't make a file this large. Try again on a computer, or choose a smaller size.";
    var BROKEN = "Print Studio couldn't make the file. Reload the page and try again.";
    var SCREENS_CREDIT = "The photographer's credit doesn't fit large enough to read on a screen. Choose a photo with a shorter credit, or share the PDF instead.";

    function core() { return ImpCore || (root && root.ImpCore) || null; }
    function pc() { return PrintCore || (root && root.ImpPrintCore) || null; }
    function pdfLib() { return ImpPdf || (root && root.ImpPdf) || null; }
    function painter() { return PrintPaint || (root && root.ImpPrintPaint) || null; }
    function isObj(v) { return !!v && typeof v === 'object' && !Array.isArray(v); }
    function str(v) { return v === null || v === undefined ? '' : String(v); }
    function userError(msg, extra) {
        var e = new Error(msg);
        e.user = true;
        if (extra) Object.keys(extra).forEach(function (k) { e[k] = extra[k]; });
        return e;
    }

    // ---- the plan (pure) ----

    function geomOf(L) {
        var P = pc();
        if (isObj(L.geom) && isObj(L.geom.trim)) {
            var g = L.geom;
            if (!isObj(g.trimPt)) {
                g = Object.assign({}, g, { trimPt: { w: g.trim.w * PT_PER_PX, h: g.trim.h * PT_PER_PX }, bleedPt: (g.bleed || 0) * PT_PER_PX });
            }
            return g;
        }
        return P.pageGeom(L.product, L.orient);
    }

    /** The QR runs as rectangles in output px of the viewport, and their colour. */
    function qrPlan(L, vp) {
        var it = isObj(L.qr) ? L.qr : (L.items || []).filter(function (i) { return isObj(i) && i.kind === 'qr'; })[0];
        var color = it && /^#[0-9a-f]{6}$/i.test(str(it.dark)) ? str(it.dark).toLowerCase() : '#111111';
        if (!it || it.pending || !(it.module > 0) || !Array.isArray(it.runs)) return { color: color, rects: [] };
        var sx = vp.pxW / vp.w, sy = vp.pxH / vp.h, m = it.module;
        var ox = it.x + (+it.quiet || 0), oy = it.y + (+it.quiet || 0);
        return {
            color: color,
            rects: it.runs.map(function (r) {
                return { x: (ox + r.x * m - vp.x) * sx, y: (oy + r.y * m - vp.y) * sy, w: r.w * m * sx, h: m * sy };
            })
        };
    }

    function planPdf(L, out) {
        out = isObj(out) ? out : {};
        var P = pc();
        var g = geomOf(L);
        var mode = out.mode === 'shop' ? 'shop' : 'home';
        var vp = P.viewport(g, mode);
        var tw = g.trimPt.w, th = g.trimPt.h, b = g.bleedPt || 0;
        var sheet = mode === 'home' && out.nup ? P.sheetGeom(L.product) : null;
        // A sheet's cells are the product's own trim: only a design that matches uses it.
        if (sheet && !(Math.abs(sheet.cells[0].w - tw) < 0.5 && Math.abs(sheet.cells[0].h - th) < 0.5)) sheet = null;
        // Crop marks are a Print-shop option (one piece at trim plus bleed, Ruling P11).
        var cm = mode === 'shop' && out.cropMarks ? P.cropMarks(g) : null;
        var page;
        if (sheet) {
            page = {
                wPt: sheet.sheetPt.w, hPt: sheet.sheetPt.h, trimBox: null, bleedBox: null,
                cells: sheet.cells.map(function (c) { return { x: c.x, y: c.y, w: c.w, h: c.h }; }),
                cutLines: sheet.cutLines.map(function (l) { return { x1: l.x1, y1: l.y1, x2: l.x2, y2: l.y2 }; }),
                cut: { w: sheet.cut.w, gray: sheet.cut.gray, extend: sheet.cut.extend }
            };
        } else if (cm) {
            var bb = cm.bleedBox;
            page = {
                wPt: cm.pagePt.w, hPt: cm.pagePt.h, trimBox: cm.trimBox.slice(), bleedBox: bb.slice(),
                cells: [{ x: bb[0], y: bb[1], w: bb[2] - bb[0], h: bb[3] - bb[1] }], cutLines: [], cut: null,
                marks: cm.marks.map(function (l) { return { x1: l.x1, y1: l.y1, x2: l.x2, y2: l.y2 }; }), markLw: cm.lw
            };
        } else if (mode === 'shop') {
            var pw = tw + 2 * b, ph = th + 2 * b;
            page = { wPt: pw, hPt: ph, trimBox: [b, b, b + tw, b + th], bleedBox: [0, 0, pw, ph], cells: [{ x: 0, y: 0, w: pw, h: ph }], cutLines: [], cut: null };
        } else {
            page = { wPt: tw, hPt: th, trimBox: null, bleedBox: null, cells: [{ x: 0, y: 0, w: tw, h: th }], cutLines: [], cut: null };
        }
        if (!page.marks) page.marks = [];
        var regions = P.regions(L, vp);
        var strips = [];
        regions.forEach(function (r, i) {
            P.stripPlan(r, MAX_STRIP_PX).forEach(function (s) {
                strips.push({ region: i, kind: r.kind, x: r.x, y: s.y, w: r.w, h: s.h, overlap: s.overlap });
            });
        });
        return {
            mode: mode, nup: !!sheet, cropMarks: !!cm, marks: page.marks, product: L.product, viewport: vp,
            pages: [page], regions: regions, strips: strips, qr: qrPlan(L, vp)
        };
    }

    /**
     * The PDF: parts are [{kind: 'jpeg'|'flate', bytes, pxW, pxH, x, y, w, h}]
     * with x, y, w, h in output px of the viewport. info: {title, author,
     * subject, keywords, creator}.
     */
    function assemble(plan, parts, info, date) {
        var Pdf = pdfLib();
        info = isObj(info) ? info : {};
        var doc = Pdf.create({ title: info.title, author: info.author, subject: info.subject, keywords: info.keywords, creator: info.creator, date: date });
        var imgs = (parts || []).map(function (p) {
            return { img: doc.image({ kind: p.kind, bytes: p.bytes, w: p.pxW, h: p.pxH }), x: p.x, y: p.y, w: p.w, h: p.h };
        });
        var vp = plan.viewport;
        plan.pages.forEach(function (pg) {
            var page = doc.page({ w: pg.wPt, h: pg.hPt, trimBox: pg.trimBox, bleedBox: pg.bleedBox });
            pg.cells.forEach(function (cell) {
                var kx = cell.w / vp.pxW, ky = cell.h / vp.pxH;
                imgs.forEach(function (im) { page.draw(im.img, cell.x + im.x * kx, cell.y + im.y * ky, im.w * kx, im.h * ky); });
                if (plan.qr && plan.qr.rects.length) {
                    page.rects(plan.qr.rects.map(function (r) {
                        return { x: cell.x + r.x * kx, y: cell.y + r.y * ky, w: r.w * kx, h: r.h * ky };
                    }), plan.qr.color);
                }
            });
            var cut = pg.cut || { w: 0.5, gray: 0.6 };
            pg.cutLines.forEach(function (l) { page.line(l.x1, l.y1, l.x2, l.y2, { width: cut.w, gray: cut.gray }); });
            (pg.marks || []).forEach(function (l) { page.line(l.x1, l.y1, l.x2, l.y2, { width: pg.markLw || 0.25, gray: 0 }); });
        });
        return doc.bytes();
    }

    // ---- rules (pure) ----

    function placeable(p) {
        if (!isObj(p)) return false;
        var st = p.Status !== undefined ? p.Status : p.status;
        return st === 'active' && p.CanPost !== false;
    }
    /** The photo ids in a re-read map that can no longer be placed. */
    function goneIds(photos) {
        return Object.keys(isObj(photos) ? photos : {}).filter(function (k) { return !placeable(photos[k]); })
            .map(Number).filter(function (n) { return n > 0; });
    }
    function canExport(findings, photos) {
        if (goneIds(photos).length) return { ok: false, reason: PHOTO_GONE };
        var block = (Array.isArray(findings) ? findings : []).filter(function (f) { return isObj(f) && f.level === 'block'; })[0];
        if (block) return { ok: false, reason: str(block.message) || 'This design is not ready to print.' };
        return { ok: true, reason: '' };
    }

    function probeFile() {
        var bytes = new Uint8Array([0x25, 0x50, 0x44, 0x46]);
        try {
            if (typeof File === 'function') return new File([bytes], 'flyer.pdf', { type: 'application/pdf' });
        } catch (e) { /* fall through */ }
        return { name: 'flyer.pdf', type: 'application/pdf', size: bytes.length };
    }
    function canShareFiles(nav) {
        if (!nav || typeof nav.share !== 'function' || typeof nav.canShare !== 'function') return false;
        try { return nav.canShare({ files: [probeFile()] }) === true; } catch (e) { return false; }
    }

    /** The highest quality step whose estimated file stays within budget (the lowest when none does). */
    function pickQuality(o) {
        o = isObj(o) ? o : {};
        var bpp = +o.bpp || 0, px = +o.jpegPx || 0, other = +o.otherBytes || 0, budget = +o.budget || TARGET_BYTES;
        for (var i = 0; i < QUALITIES.length; i++) {
            if (other + bpp * px * REL_SIZE[QUALITIES[i]] <= budget) return QUALITIES[i];
        }
        return QUALITIES[QUALITIES.length - 1];
    }
    /** The next step down, or 0 at the bottom. */
    function nextQuality(q) {
        var i = QUALITIES.indexOf(q);
        return i >= 0 && i < QUALITIES.length - 1 ? QUALITIES[i + 1] : 0;
    }
    function pngScale(pxW, pxH) {
        var a = pxW * pxH;
        return a > PNG_MAX_PX ? Math.sqrt(PNG_MAX_PX / a) : 1;
    }

    // The photos the layout placed (photo items' refs into doc.photos), or
    // every photo in the doc when there is no layout yet.
    function placedRefs(job) {
        var d = isObj(job.doc) ? job.doc : {};
        var refs = Array.isArray(d.photos) ? d.photos : [];
        if (!isObj(job.L) || !Array.isArray(job.L.items)) return refs.filter(isObj);
        var out = [];
        job.L.items.forEach(function (it) {
            if (!isObj(it) || it.kind !== 'photo') return;
            var r = refs[+it.ref || 0];
            if (isObj(r) && out.indexOf(r) < 0) out.push(r);
        });
        return out;
    }
    function photoMapOf(job) {
        if (isObj(job.photos)) return job.photos;
        return isObj(job.layoutCtx) && isObj(job.layoutCtx.photos) ? job.layoutCtx.photos : {};
    }
    /** "Photo: {credit}" for every placed credit-required photo, once each, in doc order. */
    function requiredCredits(job) {
        var P = pc(), map = photoMapOf(job), out = [];
        placedRefs(job).forEach(function (r) {
            // creditFor with the switch off answers only for a credit-required photo.
            var c = P.creditFor(map[r.id], { credit: { show: false } });
            if (c && out.indexOf(c) < 0) out.push(c);
        });
        return out;
    }

    /**
     * Info for the PDF: Title (the design's title), Author (the group),
     * Subject (the credit line(s) then the words of the piece), Keywords
     * (every placed required credit, PS-26; else Amtgard and the job label),
     * Creator. Lower-case keys feed ImpPdf.create; the Info-dictionary keys
     * are the same values.
     */
    function pdfInfo(job) {
        job = isObj(job) ? job : {};
        var P = pc();
        var d = isObj(job.doc) ? job.doc : {};
        var J = P.JOBS[d.job];
        var words = job.L ? P.words(job.L) : [];
        var credits = Array.isArray(job.credits) ? job.credits.filter(Boolean)
            : placedRefs(job).map(function (r) { return P.creditFor(photoMapOf(job)[r.id], d); }).filter(function (c, i, a) { return c && a.indexOf(c) === i; });
        // The credit is first; the words on the piece repeat it, so it is not listed twice.
        words = words.filter(function (w) { return credits.indexOf(w) < 0; });
        var required = requiredCredits(job);
        var info = {
            title: str(job.title).trim() || (J ? J.label : 'Flyer'),
            author: str(job.group).trim(),
            subject: credits.concat(words).join(' · '),
            keywords: required.length ? required.join('; ') : ['Amtgard'].concat(J ? [J.label] : []).join('; '),
            creator: CREATOR
        };
        info.Title = info.title;
        info.Author = info.author;
        info.Subject = info.subject;
        info.Keywords = info.keywords;
        info.Creator = info.creator;
        return info;
    }

    /** "For screens": Image Studio's credit floor (CREDIT_FLOOR at 1080 wide) in layout px of a trim trimW wide. */
    function screensFloorPx(trimW, creditScale) {
        var C = core();
        var floor = C && C.CREDIT_FLOOR > 0 ? C.CREDIT_FLOOR : 26;
        return floor * (+trimW || 0) / SCREENS_WIDTH * (creditScale > 0 ? creditScale : 1);
    }
    function creditScaleOf(style, fonts) {
        var F = fonts || (root && root.ImpFonts) || null;
        if (!F || typeof F.byKey !== 'function') return 1;
        var face = F.byKey(isObj(style) ? style.bodyFont : '');
        return face && face.creditScale > 0 ? face.creditScale : 1;
    }
    /**
     * The doc laid out again for one 1080 px wide image of the Home viewport
     * (the trim), with the credit floor raised so it reads in a feed (the
     * print floor still holds where it is larger). -> {L, floorPx, W, H, scale}
     */
    function screensLayout(job, measure) {
        job = isObj(job) ? job : {};
        var P = pc();
        var d = P.normalizeDoc(job.doc);
        var g = P.pageGeom(d.product, d.orient);
        var floorPx = screensFloorPx(g.trim.w, creditScaleOf(d.style, job.fonts));
        var L = P.layout(d, job.layoutCtx || {}, measure, { creditFloorPx: floorPx });
        var scale = SCREENS_WIDTH / L.trim.w;
        return { L: L, floorPx: floorPx, W: SCREENS_WIDTH, H: Math.max(1, Math.round(L.trim.h * scale)), scale: scale };
    }

    function fileNameFor(job, ext, mode, nup) {
        var d = isObj(job.doc) ? job.doc : {};
        return pc().fileName(str(job.group), str(job.title), d.product, mode || '', ext, nup ? true : 0, d.job);
    }

    // ---- the browser half ----

    function todayIso() {
        var d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    function yieldUi() { return new Promise(function (r) { setTimeout(r, 0); }); }
    function loadImage(url) {
        return new Promise(function (resolve, reject) {
            var img = new Image();
            img.decoding = 'async';
            img.onload = function () { resolve(img); };
            img.onerror = function () { reject(new Error('image')); };
            img.src = url;
        });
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
    function toBlob(canvas, type, q) {
        return new Promise(function (resolve, reject) {
            try {
                canvas.toBlob(function (b) { if (b) resolve(b); else reject(userError(TOO_LARGE)); }, type, q);
            } catch (e) { reject(userError(TOO_LARGE)); }
        });
    }

    // The same image record every caller reads (ImpPhoto::get's shape).
    function photoRec(row) {
        var cr = row.CreditRequired !== undefined ? row.CreditRequired : row.credit_required;
        return {
            PhotoId: +(row.PhotoId || row.id) || 0,
            Title: str(row.Title), Description: str(row.Description),
            Tags: Array.isArray(row.Tags) ? row.Tags : [],
            Credit: str(row.Credit).trim(),
            CreditRequired: cr === true || cr === 1 || cr === '1',
            Width: +row.Width || 0, Height: +row.Height || 0
        };
    }

    // The master, decoded at a bounded size (as imp-studio.js decodeMaster).
    function decodeMaster(blob, rec) {
        if (!/^image\//i.test(blob.type || 'image/')) return Promise.reject(userError(PHOTO_GONE));
        if (!root.createImageBitmap) {
            var url = URL.createObjectURL(blob);
            return loadImage(url).then(function (img) { URL.revokeObjectURL(url); return img; }, function () {
                URL.revokeObjectURL(url);
                throw userError(TOO_LARGE);
            });
        }
        var long = Math.max(rec.Width, rec.Height);
        var k = long > 0 ? Math.min(1, MASTER_EDGE / long) : 1;
        var opts = k < 1 ? { resizeWidth: Math.max(1, Math.round(rec.Width * k)), resizeHeight: Math.max(1, Math.round(rec.Height * k)), resizeQuality: 'high' } : undefined;
        var p;
        try { p = opts ? root.createImageBitmap(blob, opts) : root.createImageBitmap(blob); } catch (e) { p = Promise.reject(e); }
        return p.catch(function () {
            return opts ? root.createImageBitmap(blob) : Promise.reject(new Error('decode'));
        }).catch(function () { throw userError(TOO_LARGE); });
    }
    function loadMaster(ctx, id, rec) {
        var url = typeof ctx.fileUrl === 'function' ? ctx.fileUrl(id, 'master') : str(ctx.uir) + 'Imp/file/' + id + '.master';
        return fetch(url, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) {
            if (!r.ok) throw userError(PHOTO_GONE, { gone: [id] });
            return r.blob();
        }, function () {
            throw userError(RETRY);
        }).then(function (blob) { return decodeMaster(blob, rec); });
    }
    function loadFonts(d, ctx) {
        var F = ctx.fonts || (root && root.ImpFonts) || null;
        if (!F || typeof F.load !== 'function') return Promise.resolve();
        var keys = [d.style.font, d.style.bodyFont, 'open-sans'].filter(function (k, i, a) { return k && a.indexOf(k) === i; });
        return Promise.all(keys.map(function (k) { return Promise.resolve(F.load(k)).catch(function () { return null; }); }));
    }
    function loadBadge(ctx) {
        if (ctx.badgeImg) return Promise.resolve(ctx.badgeImg);
        if (!ctx.badgeUrl) return Promise.resolve(null);
        return loadImage(ctx.badgeUrl).catch(function () { return null; });
    }
    function loadQr(d, ctx) {
        if (d.qr.kind === 'none') return Promise.resolve(null);
        if (ctx.qr) return Promise.resolve(ctx.qr);
        if (typeof ctx.fetchQr !== 'function') return Promise.resolve(null);
        return Promise.resolve(ctx.fetchQr()).catch(function () { return null; });
    }

    function release(job) {
        if (job && job.master && typeof job.master.close === 'function') { try { job.master.close(); } catch (e) { /* already closed */ } }
        if (job) job.master = null;
    }

    function prepare(doc, ctx) {
        ctx = isObj(ctx) ? ctx : {};
        var P = pc(), Pt = painter(), C = core();
        if (!P || !Pt || !pdfLib() || !C) return Promise.reject(userError(BROKEN));
        var api = ctx.api || (root && root.ImpApi);
        var d;
        try { d = P.normalizeDoc(JSON.parse(JSON.stringify(doc))); } catch (e) { return Promise.reject(userError(BROKEN)); }
        var ids = [];
        d.photos.forEach(function (p) { if (p && p.id > 0 && ids.indexOf(p.id) < 0) ids.push(p.id); });

        // 1. Every photo, read again now.
        return Promise.all(ids.map(function (id) {
            return api.post('photo', { scope: ctx.scope, photo_id: id }).then(function (r) {
                return r && isObj(r.photo) ? r.photo : null;
            }, function (e) {
                // Status 1 is "not visible from here"; signed-out, IMP-off and offline keep ImpApi's words.
                if (e && e.status === 1) return null;
                throw userError(e && e.message ? e.message : RETRY);
            });
        })).then(function (rows) {
            var fresh = {};
            ids.forEach(function (id, i) { fresh[id] = rows[i]; });
            var gone = goneIds(fresh);
            if (gone.length) throw userError(PHOTO_GONE, { gone: gone, code: 'photo_gone' });
            var photos = {};
            ids.forEach(function (id) { photos[id] = photoRec(fresh[id]); photos[id].PhotoId = id; });
            var first = d.photos.length ? d.photos[0].id : 0;

            // 2. The master, the faces, the badge and the QR matrix.
            return Promise.all([
                first ? loadMaster(ctx, first, photos[first]) : Promise.resolve(null),
                loadFonts(d, ctx),
                loadBadge(ctx),
                loadQr(d, ctx)
            ]).then(function (got) {
                var master = got[0], badge = got[2], qr = got[3];
                var job = {
                    doc: d, json: JSON.stringify(d), photos: photos, fresh: fresh, photoIds: ids,
                    master: master, masterFor: first,
                    badge: badge,
                    qr: qr,
                    group: str(ctx.group), designId: +ctx.designId || 0
                };
                try {
                    var mctx = document.createElement('canvas').getContext('2d');
                    var bdims = badge ? { w: badge.naturalWidth || badge.width, h: badge.naturalHeight || badge.height } : null;
                    job.layoutCtx = { level: ctx.level, wordmark: ctx.wordmark, badge: bdims, photos: photos, qr: qr };
                    job.L = P.layout(d, job.layoutCtx, Pt.measurer(mctx, d.style));
                    // 3. "Ready to print?": a block stops here.
                    job.findings = P.preflight(d, job.L, {
                        today: ctx.today || todayIso(), photos: photos, qr: qr,
                        badge: ctx.badgeFile || bdims, eventChanges: ctx.eventChanges || []
                    });
                } catch (e) {
                    release(job);
                    throw userError(BROKEN);
                }
                var gate = canExport(job.findings, fresh);
                if (!gate.ok) {
                    release(job);
                    var blk = job.findings.filter(function (f) { return f.level === 'block'; })[0];
                    throw userError(gate.reason, { code: blk ? blk.code : 'blocked', target: blk ? blk.target : '' });
                }
                var placed = d.photos.map(function (p) { return photos[p.id]; }).filter(Boolean);
                job.credits = placed.map(function (r) { return P.creditFor(r, d); }).filter(Boolean)
                    .filter(function (c, i, a) { return a.indexOf(c) === i; });
                var lead = placed.filter(function (r) { return P.creditFor(r, d); })[0];
                job.credit = lead ? lead.Credit : '';
                job.title = str(ctx.title).trim() || d.text.title.trim() || str(ctx.name).trim();
                job.words = P.words(job.L);
                var p0 = placed[0] || {};
                job.alt = C.altText({ description: p0.Description, photoTitle: p0.Title, tags: p0.Tags || [], words: job.words });
                return job;
            });
        });
    }

    // ---- rendering ----

    function makeCanvas() {
        var cv = document.createElement('canvas');
        cv.width = 1;
        cv.height = 1;
        return { cv: cv, c: cv.getContext('2d', { willReadFrequently: true }) };
    }
    function paintOpts(job, vp, view, clip, qrMode) {
        var Pt = painter();
        var s = vp.pxW / vp.w;
        var m = job.master;
        var mw = m ? (m.naturalWidth || m.width) : 0;
        var rec = job.photos[job.masterFor];
        return Pt.forDoc(job.doc,
            { photo: m, photoScale: m && rec && rec.Width ? mw / rec.Width : 1, badge: job.badge },
            { scale: s, view: view, clip: clip, qr: qrMode, look: true, guides: false });
    }
    // One strip of a region, painted on the shared canvas (white paper first).
    function paintStrip(job, plan, K, region, strip) {
        var vp = plan.viewport, s = vp.pxW / vp.w;
        if (K.cv.width !== region.w || K.cv.height !== strip.h) {
            K.cv.width = region.w;
            K.cv.height = strip.h;
        }
        var c = K.c;
        c.setTransform(1, 0, 0, 1, 0, 0);
        c.fillStyle = '#ffffff';
        c.fillRect(0, 0, region.w, strip.h);
        var view = { x: vp.x + region.x / s, y: vp.y + strip.y / s, w: region.w / s, h: strip.h / s };
        var fd = paintOpts(job, vp, view, { y: view.y, h: view.h }, 'plate');
        painter().paint(c, job.L, fd.assets, fd.opts);
    }

    function pdf(job, out, onProgress) {
        out = isObj(out) ? out : {};
        if (!job || !job.L) return Promise.reject(userError(BROKEN));
        var mode = out.mode === 'shop' ? 'shop' : 'home';
        var maxBytes = out.maxBytes > 0 ? out.maxBytes : MAX_BYTES;
        var budget = Math.min(TARGET_BYTES, maxBytes * 0.88);
        var plan = planPdf(job.L, { mode: mode, nup: !!out.nup, cropMarks: !!out.cropMarks });
        var K = makeCanvas();
        var hasDeflate = typeof root.CompressionStream === 'function' && typeof root.Response === 'function';
        var total = plan.strips.length + 1, done = 0;
        function tick(text) {
            if (typeof onProgress === 'function') { try { onProgress({ done: done, total: total, text: text || '' }); } catch (e) { /* progress is a nicety */ } }
        }
        var info = pdfInfo(job);
        var flatParts = [], flatBytes = 0;

        function encodeJpeg(q) { return toBlob(K.cv, 'image/jpeg', q).then(blobBytes); }
        function stripsOf(i) { return plan.strips.filter(function (s) { return s.region === i; }); }

        function renderFlat(region, i) {
            var strips = stripsOf(i);
            if (!hasDeflate) {
                // No CompressionStream: the flat parts go as JPEG 0.95.
                var parts = [];
                return strips.reduce(function (p, st) {
                    return p.then(function () {
                        paintStrip(job, plan, K, region, st);
                        return encodeJpeg(0.95);
                    }).then(function (bytes) {
                        parts.push({ kind: 'jpeg', bytes: bytes, pxW: region.w, pxH: st.h, x: region.x, y: st.y, w: region.w, h: st.h });
                        flatBytes += bytes.length;
                        done++;
                        tick('Drawing the page…');
                        return yieldUi();
                    });
                }, Promise.resolve()).then(function () { return parts; });
            }
            var cs = new root.CompressionStream('deflate');
            var w = cs.writable.getWriter();
            var outP = new root.Response(cs.readable).arrayBuffer();
            return strips.reduce(function (p, st) {
                return p.then(function () {
                    paintStrip(job, plan, K, region, st);
                    var rows = st.h - st.overlap;
                    var img = K.c.getImageData(0, 0, region.w, rows);
                    var b = pdfLib().predictRows(img.data, region.w, rows);
                    done++;
                    tick('Drawing the page…');
                    return w.write(b);
                }).then(yieldUi);
            }, Promise.resolve()).then(function () {
                return w.close();
            }).then(function () { return outP; }).then(function (buf) {
                var bytes = new Uint8Array(buf);
                flatBytes += bytes.length;
                return [{ kind: 'flate', bytes: bytes, pxW: region.w, pxH: region.h, x: region.x, y: region.y, w: region.w, h: region.h }];
            }, function (e) {
                try { w.abort(e); } catch (x) { /* already closed */ }
                throw e;
            });
        }

        // The photo region at quality q; q 0 = pick it from the first strip.
        function renderPhoto(region, i, q, counting) {
            var strips = stripsOf(i);
            var jpegPx = strips.reduce(function (a, s) { return a + s.w * s.h; }, 0);
            var parts = [];
            var chosen = q;
            return strips.reduce(function (p, st, k) {
                return p.then(function () {
                    paintStrip(job, plan, K, region, st);
                    if (k === 0 && !chosen) {
                        return encodeJpeg(QUALITIES[0]).then(function (first) {
                            chosen = pickQuality({ bpp: first.length / (st.w * st.h), jpegPx: jpegPx, otherBytes: flatBytes, budget: budget });
                            return chosen === QUALITIES[0] ? first : encodeJpeg(chosen);
                        });
                    }
                    return encodeJpeg(chosen);
                }).then(function (bytes) {
                    parts.push({ kind: 'jpeg', bytes: bytes, pxW: region.w, pxH: st.h, x: region.x, y: st.y, w: region.w, h: st.h });
                    if (counting) { done++; tick('Drawing the photo…'); }
                    return yieldUi();
                });
            }, Promise.resolve()).then(function () { return { parts: parts, q: chosen }; });
        }

        tick('Getting the page ready…');
        var flat = [], photo = null, photoIndex = -1, q = 0;
        return plan.regions.reduce(function (p, r, i) {
            if (r.kind !== 'flat') { photoIndex = i; return p; }
            return p.then(function () { return renderFlat(r, i); }).then(function (parts) { flat = flat.concat(parts); });
        }, Promise.resolve()).then(function () {
            if (photoIndex < 0) return null;
            return renderPhoto(plan.regions[photoIndex], photoIndex, 0, true).then(function (res) { photo = res.parts; q = res.q; });
        }).then(function build() {
            tick('Putting the PDF together…');
            var bytes = assemble(plan, flat.concat(photo || []), info, new Date());
            if (bytes.length > maxBytes && photoIndex >= 0 && nextQuality(q)) {
                q = nextQuality(q);
                return renderPhoto(plan.regions[photoIndex], photoIndex, q, false).then(function (res) { photo = res.parts; return build(); });
            }
            if (bytes.length > maxBytes) {
                throw userError('This PDF would be ' + Math.ceil(bytes.length / 1e6) + ' MB, more than the ' + Math.round(maxBytes / 1e6) + ' MB this download allows. Choose a smaller size and try again.');
            }
            done = total;
            tick('Done.');
            var blob = new Blob([bytes], { type: 'application/pdf' });
            return {
                blob: blob, name: fileNameFor(job, 'pdf', mode, plan.nup), mime: 'application/pdf', kind: 'pdf',
                bytes: bytes.length, product: job.doc.product, mode: mode, nup: plan.nup, cropMarks: plan.cropMarks, dpi: 300,
                alt: job.alt, credit: job.credit, photoIds: job.photoIds.slice(), title: info.title, quality: q || 0
            };
        }).then(function (file) {
            K.cv.width = K.cv.height = 1;   // let the strip canvas go
            return file;
        }, function (e) {
            K.cv.width = K.cv.height = 1;
            throw e && e.user ? e : userError(TOO_LARGE);
        });
    }

    function png(job, out, onProgress) {
        if (!job || !job.L) return Promise.reject(userError(BROKEN));
        var P = pc();
        var vp = P.viewport(geomOf(job.L), 'home');
        var s = pngScale(vp.pxW, vp.pxH);
        var W = Math.max(1, Math.round(vp.pxW * s)), H = Math.max(1, Math.round(vp.pxH * s));
        function tick(done, text) {
            if (typeof onProgress === 'function') { try { onProgress({ done: done, total: 2, text: text }); } catch (e) { /* nicety */ } }
        }
        tick(0, 'Drawing the page…');
        return yieldUi().then(function () {
            var cv = document.createElement('canvas');
            cv.width = W;
            cv.height = H;
            var c = cv.getContext('2d');
            if (!c) throw userError(TOO_LARGE);
            c.fillStyle = '#ffffff';
            c.fillRect(0, 0, W, H);
            var fd = paintOpts(job, vp, { x: vp.x, y: vp.y, w: vp.w, h: vp.h }, null, 'draw');
            fd.opts.scale = W / vp.w;
            painter().paint(c, job.L, fd.assets, fd.opts);
            tick(1, 'Saving the PNG…');
            return toBlob(cv, 'image/png').then(function (b) {
                cv.width = cv.height = 1;
                return blobBytes(b);
            });
        }).then(function (bytes) {
            var dpi = 300 * s;
            var outBytes = pdfLib().pngSetDpi(bytes, dpi);
            tick(2, 'Done.');
            var info = pdfInfo(job);
            return {
                blob: new Blob([outBytes], { type: 'image/png' }), name: fileNameFor(job, 'png', '', false), mime: 'image/png', kind: 'png',
                bytes: outBytes.length, product: job.doc.product, mode: 'home', nup: false, dpi: Math.round(dpi),
                alt: job.alt, credit: job.credit, photoIds: job.photoIds.slice(), title: info.title
            };
        }, function (e) { throw e && e.user ? e : userError(TOO_LARGE); });
    }

    /** "For screens": one JPEG 1080 px wide at 0.92, the credit at the screen floor; -> Promise<file>. */
    function screens(job, onProgress) {
        if (!job || !job.doc || !job.layoutCtx) return Promise.reject(userError(BROKEN));
        var P = pc(), C = core(), Pt = painter();
        function tick(done, text) {
            if (typeof onProgress === 'function') { try { onProgress({ done: done, total: 2, text: text }); } catch (e) { /* nicety */ } }
        }
        tick(0, 'Drawing the image…');
        var sc = null;
        return yieldUi().then(function () {
            var cv = document.createElement('canvas');
            var c = cv.getContext('2d');
            if (!c) throw userError(TOO_LARGE);
            sc = screensLayout(job, Pt.measurer(c, job.doc.style));
            if (sc.L.creditBlocked) throw userError(SCREENS_CREDIT, { code: 'credit_unfit', target: 'credit' });
            cv.width = sc.W;
            cv.height = sc.H;
            c.fillStyle = '#ffffff';
            c.fillRect(0, 0, sc.W, sc.H);
            var m = job.master, rec = job.photos ? job.photos[job.masterFor] : null;
            var mw = m ? (m.naturalWidth || m.width) : 0;
            var fd = Pt.forDoc(job.doc,
                { photo: m, photoScale: m && rec && rec.Width ? mw / rec.Width : 1, badge: job.badge },
                { scale: sc.scale, view: { x: 0, y: 0, w: sc.L.trim.w, h: sc.L.trim.h }, clip: null, qr: 'draw', look: true, guides: false });
            Pt.paint(c, sc.L, fd.assets, fd.opts);
            tick(1, 'Saving the image…');
            return toBlob(cv, 'image/jpeg', SCREENS_QUALITY).then(function (b) {
                cv.width = cv.height = 1;
                return blobBytes(b);
            });
        }).then(function (bytes) {
            tick(2, 'Done.');
            var info = pdfInfo(job);
            var placed = placedRefs({ doc: job.doc, L: sc.L }).map(function (r) { return job.photos ? job.photos[r.id] : null; }).filter(Boolean);
            var p0 = placed[0] || {};
            var alt = C.altText({ description: p0.Description, photoTitle: p0.Title, tags: p0.Tags || [], words: P.words(sc.L) });
            return {
                blob: new Blob([bytes], { type: 'image/jpeg' }), name: fileNameFor(job, 'jpg', 'screens', false), mime: 'image/jpeg', kind: 'jpeg',
                bytes: bytes.length, product: job.doc.product, mode: 'screens', nup: false, dpi: 0, width: sc.W, height: sc.H,
                alt: alt, credit: job.credit || '', photoIds: (job.photoIds || []).slice(), title: info.title
            };
        }, function (e) { throw e && e.user ? e : userError(TOO_LARGE); });
    }

    /** Tells the shell bus a file reached the person (downloaded or shared). */
    function exported(file, extra) {
        var Shell = root && root.ImpShell;
        if (!file || !Shell || typeof Shell.emit !== 'function') return;
        extra = isObj(extra) ? extra : {};
        Shell.emit('export', {
            module: 'print',
            kind: file.kind,
            sizes: [file.product],
            photoIds: (file.photoIds || []).slice(),
            credit: file.credit || '',
            alt: file.alt || '',
            files: [{ name: file.name, blob: file.blob }],
            designId: +extra.designId || 0,
            mode: file.mode,
            nup: !!file.nup
        });
    }

    return {
        PHOTO_GONE: PHOTO_GONE,
        QUALITIES: QUALITIES,
        MAX_STRIP_PX: MAX_STRIP_PX,
        MAX_BYTES: MAX_BYTES,
        SCREENS_WIDTH: SCREENS_WIDTH,
        SCREENS_QUALITY: SCREENS_QUALITY,
        SCREENS_CREDIT: SCREENS_CREDIT,
        // pure
        planPdf: planPdf,
        assemble: assemble,
        canExport: canExport,
        goneIds: goneIds,
        canShareFiles: canShareFiles,
        pickQuality: pickQuality,
        nextQuality: nextQuality,
        pngScale: pngScale,
        pdfInfo: pdfInfo,
        fileNameFor: fileNameFor,
        screensFloorPx: screensFloorPx,
        screensLayout: screensLayout,
        // browser
        prepare: prepare,
        pdf: pdf,
        png: png,
        screens: screens,
        exported: exported,
        release: release
    };
});
