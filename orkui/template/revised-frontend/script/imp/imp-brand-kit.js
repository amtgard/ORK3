/*
 * ImpBrandKit: the brand sheet PDF and the logo-pack zip, made in the browser
 * from a brand object in the v:1 shape (brand-design §7.4, marketing M10).
 * Used by the Brand page and by the Press Kit (its public page passes
 * window.ImpPressBrand, whose mark URLs are ImpPress/logo/…): nothing here
 * assumes an ImpBrand/file/ URL; every mark is read from file.master, which
 * the brand contract keeps same-origin.
 *
 *   sheetPdf(brand, {includeInternal, qr, fontsUrl}) -> Promise<Uint8Array>
 *     qr is {size, rows} or null (no QR block then). Draws ImpBrandSheet's
 *     ops at 2550 x 3300 px in strips of at most 4 megapixels and encodes each
 *     strip losslessly (flate, through CompressionStream), JPEG 0.95 only
 *     where the browser has no CompressionStream. The QR code is vector
 *     rectangles.
 *   logoZip(brand, {includeInternal}) -> Promise<Uint8Array>   store-only zip
 *   save(kind, brand, opts) -> Promise<string>   makes the 'sheet' or the 'logos' with
 *     the options above and downloads it; resolves to the file's name
 *   fileNames(brand) -> {sheet:'{slug}-brand-sheet.pdf', logos:'{slug}-logos.zip'}
 *
 * The pure tails, node-tested:
 *   buildSheet({strips:[{rgba, w, h, yPt, hPt, jpeg?}], qrRects, info}, {deflate}) -> Promise<Uint8Array>
 *     With deflate (bytes -> bytes or a Promise of bytes) every strip is a
 *     /FlateDecode image of ImpPdf.predictRows; without it each strip's
 *     `jpeg` bytes are placed.
 *   packFiles(manifest, {fetch(url), square(entry), date}) -> Promise<Uint8Array>
 *     The zip of an ImpBrandSheet.packManifest; a file that cannot be had
 *     rejects with an Error naming it.
 *
 * Depends on ImpBrandSheet, ImpBrandCore, ImpPdf, ImpCore (zipStore) and
 * ImpFonts: node requires them; the browser reads the globals at call time.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(root, {
            ImpBrandSheet: require('./imp-brand-sheet.js'),
            ImpBrandCore: require('./imp-brand-core.js'),
            ImpPdf: require('./imp-pdf.js'),
            ImpCore: require('./imp-core.js'),
            ImpFonts: require('./imp-fonts.js')
        });
    } else if (!root.ImpBrandKit) {
        root.ImpBrandKit = factory(root, null);
    }
})(this, function (root, nodeLibs) {
    'use strict';

    var G = typeof window !== 'undefined' ? window : (root || {});

    function lib(name) {
        var l = (nodeLibs && nodeLibs[name]) || G[name] || null;
        if (!l) throw new Error('ImpBrandKit needs ' + name + ' (load its script first).');
        return l;
    }

    var PAGE_W = 612, PAGE_H = 792;
    var PX_W = 2550, PX_H = 3300;     // 300 dpi on US Letter
    var SCALE = PX_W / PAGE_W;
    var MAX_STRIP_PX = 4000000;
    var JPEG_FALLBACK_Q = 0.95;

    function list(v) { return Array.isArray(v) ? v : []; }

    function toU8(b) {
        if (b instanceof Uint8Array && b.constructor === Uint8Array) return b;
        if (b && b.buffer) return new Uint8Array(b.buffer, b.byteOffset || 0, b.length);
        if (b instanceof ArrayBuffer) return new Uint8Array(b);
        return new Uint8Array(0);
    }

    function scopeShort(brand) {
        var s = (brand && brand.scope) || {};
        return String(s.shortName || s.name || s.fullName || '');
    }

    function fileNames(brand) {
        var slug = lib('ImpBrandCore').slug(scopeShort(brand));
        return { sheet: slug + '-brand-sheet.pdf', logos: slug + '-logos.zip' };
    }

    // ---- the pure tails ----

    function buildSheet(spec, opts) {
        var s = spec || {};
        var deflate = opts && typeof opts.deflate === 'function' ? opts.deflate : null;
        var P = lib('ImpPdf');
        return list(s.strips).reduce(function (p, st) {
            return p.then(function (items) {
                var place = { pxWidth: st.w, pxHeight: st.h, x: 0, y: st.yPt, width: PAGE_W, height: st.hPt };
                if (deflate) {
                    return Promise.resolve(deflate(P.predictRows(st.rgba, st.w, st.h))).then(function (b) {
                        items.push(Object.assign({ type: 'flate', data: toU8(b) }, place));
                        return items;
                    });
                }
                if (!st.jpeg || !st.jpeg.length) throw new Error('ImpBrandKit: a strip has no JPEG bytes and there is no deflate.');
                items.push(Object.assign({ type: 'jpeg', data: toU8(st.jpeg) }, place));
                return items;
            });
        }, Promise.resolve([])).then(function (items) {
            list(s.qrRects).forEach(function (r) {
                items.push({ type: 'rect', x: r.x, y: r.y, width: r.w, height: r.h, color: '#000000' });
            });
            return P.build({ pages: [{ width: PAGE_W, height: PAGE_H, items: items }], info: s.info || {}, date: s.date });
        });
    }

    function utf8(text) { return new TextEncoder().encode(String(text == null ? '' : text)); }

    function packFiles(manifest, io) {
        var files = [];
        return list(manifest).reduce(function (p, e) {
            return p.then(function () {
                var got;
                try {
                    if (e.kind === 'text') got = utf8(e.text);
                    else if (e.kind === 'square' || e.kind === 'cut') got = io.square(e);
                    else got = io.fetch(e.url);
                } catch (err) {
                    got = Promise.reject(err);
                }
                return Promise.resolve(got).then(function (b) {
                    var bytes = toU8(b);
                    if (!bytes.length && e.kind !== 'text') throw new Error('empty');
                    files.push({ name: e.name, data: bytes });
                }).catch(function () {
                    throw new Error('Couldn\'t get ' + e.name + ' for the logo pack.');
                });
            });
        }, Promise.resolve()).then(function () {
            return lib('ImpCore').zipStore(files, (io && io.date) || new Date());
        });
    }

    // ---- the browser side ----

    function makeCanvas(w, h) {
        var c = G.document.createElement('canvas');
        c.width = w;
        c.height = h;
        return c;
    }

    function loadImage(url) {
        return new Promise(function (resolve, reject) {
            var img = new G.Image();
            img.onload = function () { resolve(img); };
            img.onerror = function () { reject(new Error('Couldn\'t load a logo image.')); };
            img.src = url;
        });
    }

    function blobBytes(canvas, type, quality) {
        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (blob) {
                if (!blob) { reject(new Error('Couldn\'t encode the image.')); return; }
                blob.arrayBuffer().then(function (b) { resolve(new Uint8Array(b)); }, reject);
            }, type, quality);
        });
    }

    /**
     * An opaque mark image without its white box, for a dark ground: a canvas,
     * or null to use the image as it is (ImpBrandCore.cutForDark was in doubt,
     * or the pixels can't be read).
     */
    function cutImage(img, groundHex) {
        try {
            var k = Math.min(1, CUT_EDGE / Math.max(img.naturalWidth, img.naturalHeight, 1));
            var c = makeCanvas(Math.max(1, Math.round(img.naturalWidth * k)), Math.max(1, Math.round(img.naturalHeight * k)));
            var ctx = c.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(img, 0, 0, c.width, c.height);
            var d = ctx.getImageData(0, 0, c.width, c.height);
            if (!lib('ImpBrandCore').cutForDark(d.data, c.width, c.height, groundHex)) return null;
            ctx.putImageData(d, 0, 0);
            return c;
        } catch (e) {
            return null;
        }
    }

    function browserDeflate() {
        if (typeof G.CompressionStream !== 'function' || typeof G.Response !== 'function' || typeof G.Blob !== 'function') return null;
        return function (bytes) {
            var stream = new G.Blob([bytes]).stream().pipeThrough(new G.CompressionStream('deflate'));
            return new G.Response(stream).arrayBuffer().then(function (b) { return new Uint8Array(b); });
        };
    }

    function containIn(box, nw, nh) {
        if (!(nw > 0 && nh > 0)) return box;
        var s = Math.min(box.w / nw, box.h / nh);
        var w = nw * s, h = nh * s;
        return { x: box.x + (box.w - w) / 2, y: box.y + (box.h - h) / 2, w: w, h: h };
    }

    var CUT_EDGE = 2000;   // the longest side a mark is cut at (the upload's own size limit)
    var CUT_GROUND = '#111111';

    var SANS_STACK = '"Open Sans", Helvetica, Arial, sans-serif';

    function fontCss(face, px, bold) {
        if (!face || face === 'open-sans') return (bold ? '700 ' : '400 ') + px + 'px ' + SANS_STACK;
        var F = lib('ImpFonts');
        var f = F.byKey(face);
        if (f.key === 'open-sans') return '400 ' + px + 'px ' + SANS_STACK;
        return F.css(f, px);
    }

    function loadFonts(brand, fontsUrl) {
        var F = lib('ImpFonts');
        var url = fontsUrl || (G.ImpBrandPage && G.ImpBrandPage.fontsUrl) || '';
        if (url && typeof F.configure === 'function') F.configure({ fontsUrl: String(url) });
        var fonts = lib('ImpBrandCore').brandFonts(brand);
        var waits = [F.load(fonts.title.key), F.load(fonts.body.key)];
        var docFonts = G.document && G.document.fonts;
        if (docFonts && docFonts.load) {
            waits.push(docFonts.load('400 40px ' + SANS_STACK).catch(function () {}));
            waits.push(docFonts.load('700 40px ' + SANS_STACK).catch(function () {}));
        }
        return Promise.all(waits).then(function () {}, function () {});
    }

    function drawOps(ctx, ops, images, y0, h) {
        ops.forEach(function (op) {
            var X = op.x * SCALE, Y = op.y * SCALE - y0, W = op.w * SCALE, H = op.h * SCALE;
            if (Y > h || Y + H < 0) return;
            if (op.type === 'rect') {
                ctx.fillStyle = op.color;
                ctx.fillRect(X, Y, W, H);
            } else if (op.type === 'text' || op.type === 'sample') {
                ctx.fillStyle = op.color || '#111111';
                ctx.font = fontCss(op.face, op.pt * SCALE, op.type === 'text' && op.bold);
                ctx.textBaseline = 'middle';
                ctx.textAlign = 'left';
                ctx.fillText(op.text, X, Y + H / 2);
            } else if (op.type === 'mark') {
                var img = (op.cut && images['cut ' + op.url]) || images[op.url];
                if (!img) return;
                var b = containIn({ x: X, y: Y, w: W, h: H }, img.naturalWidth || img.width, img.naturalHeight || img.height);
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = 'high';
                ctx.drawImage(img, b.x, b.y, b.w, b.h);
            }
            // qr: vector rectangles in the PDF, never rastered.
        });
    }

    function sheetPdf(brand, opts) {
        var o = opts || {};
        var S;
        try { S = lib('ImpBrandSheet'); } catch (e) { return Promise.reject(e); }
        var qr = o.qr && o.qr.size > 0 && Array.isArray(o.qr.rows) && o.qr.rows.length ? o.qr : null;
        var deflate = browserDeflate();
        var names = (brand && brand.scope) || {};
        var full = String(names.fullName || names.name || '');
        return Promise.resolve().then(function () {
            return loadFonts(brand, o.fontsUrl);
        }).then(function () {
            var mctx = makeCanvas(8, 8).getContext('2d');
            var measure = function (text, face, pt, bold) {
                mctx.font = fontCss(face, 100, bold);
                return mctx.measureText(text).width * pt / 100;
            };
            var lay = S.layout(brand, { includeInternal: !!o.includeInternal, hasQr: !!qr, measure: measure });
            var urls = [];
            lay.ops.forEach(function (op) { if (op.type === 'mark' && urls.indexOf(op.url) < 0) urls.push(op.url); });
            return Promise.all(urls.map(loadImage)).then(function (imgs) {
                var images = {};
                urls.forEach(function (u, i) { images[u] = imgs[i]; });
                lay.ops.forEach(function (op) { if (op.cut) images['cut ' + op.url] = cutImage(images[op.url], op.ground); });
                var n = Math.ceil(PX_W * PX_H / MAX_STRIP_PX);
                var stripH = Math.ceil(PX_H / n);
                var strips = [];
                var chain = Promise.resolve();
                for (var i = 0; i < n; i++) {
                    (function (y0) {
                        chain = chain.then(function () {
                            var h = Math.min(stripH, PX_H - y0);
                            var canvas = makeCanvas(PX_W, h);
                            var ctx = canvas.getContext('2d');
                            ctx.fillStyle = '#ffffff';
                            ctx.fillRect(0, 0, PX_W, h);
                            drawOps(ctx, lay.ops, images, y0, h);
                            var strip = { w: PX_W, h: h, yPt: y0 / SCALE, hPt: h / SCALE };
                            if (deflate) {
                                strip.rgba = ctx.getImageData(0, 0, PX_W, h).data;
                                strips.push(strip);
                                return null;
                            }
                            return blobBytes(canvas, 'image/jpeg', JPEG_FALLBACK_Q).then(function (b) { strip.jpeg = b; strips.push(strip); });
                        });
                    })(i * stripH);
                }
                return chain.then(function () {
                    var qrOp = null;
                    lay.ops.forEach(function (op) { if (op.type === 'qr') qrOp = op; });
                    var rects = qrOp ? S.qrRects(qrOp, qr) : [];
                    return buildSheet({ strips: strips, qrRects: rects, info: { Title: (full ? full + ' ' : '') + 'brand sheet', Author: full } },
                        { deflate: deflate });
                });
            });
        });
    }

    function fetchBytes(url) {
        return G.fetch(url, { credentials: 'same-origin' }).then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.arrayBuffer();
        }).then(function (b) { return new Uint8Array(b); });
    }

    function renderSquare(entry, cuts) {
        var cut = entry.cut && cuts[entry.url];
        if (entry.kind === 'cut') return cut ? blobBytes(cut, 'image/png') : Promise.reject(new Error('no cut'));
        return (cut ? Promise.resolve(cut) : loadImage(entry.url)).then(function (img) {
            var side = entry.size || 1080;
            var canvas = makeCanvas(side, side);
            var ctx = canvas.getContext('2d');
            ctx.clearRect(0, 0, side, side);
            var b = containIn(entry.box || { x: 0, y: 0, w: side, h: side }, img.naturalWidth || img.width, img.naturalHeight || img.height);
            ctx.imageSmoothingEnabled = true;
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(img, b.x, b.y, b.w, b.h);
            return blobBytes(canvas, 'image/png');
        });
    }

    function logoZip(brand, opts) {
        var o = opts || {};
        var S, C, cuts = {};
        try {
            S = lib('ImpBrandSheet');
            C = lib('ImpBrandCore');
        } catch (e) {
            return Promise.reject(e);
        }
        // An opaque mark also gets a copy without its white box, when that is safe to make.
        return Promise.all(list(brand && brand.marks).map(function (mk) {
            var f = mk && (!mk.internal || o.includeInternal) ? C.downloadFile(mk) : null;
            if (!f || !f.master || f.transparent) return null;
            return loadImage(f.master).then(function (img) {
                var c = cutImage(img, CUT_GROUND);
                if (c) cuts[f.master] = c;
            }, function () {});   // the pack itself reports a file it can't get
        })).then(function () {
            var manifest = S.packManifest(brand, { includeInternal: !!o.includeInternal, cuts: cuts });
            return packFiles(manifest, { fetch: fetchBytes, square: function (e) { return renderSquare(e, cuts); } });
        });
    }

    function save(kind, brand, opts) {
        var sheet = kind === 'sheet';
        return (sheet ? sheetPdf : logoZip)(brand, opts).then(function (bytes) {
            var name = fileNames(brand)[sheet ? 'sheet' : 'logos'];
            var url = G.URL.createObjectURL(new G.Blob([bytes], { type: sheet ? 'application/pdf' : 'application/zip' }));
            var a = G.document.createElement('a');
            a.href = url;
            a.download = name;
            a.className = 'rp-sr-only';
            G.document.body.appendChild(a);
            a.click();
            G.document.body.removeChild(a);
            setTimeout(function () { G.URL.revokeObjectURL(url); }, 30000);
            return name;
        });
    }

    return {
        save: save,
        fileNames: fileNames,
        sheetPdf: sheetPdf,
        logoZip: logoZip,
        cutImage: cutImage,
        buildSheet: buildSheet,
        packFiles: packFiles
    };
});
