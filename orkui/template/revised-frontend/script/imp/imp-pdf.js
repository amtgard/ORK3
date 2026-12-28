/*
 * ImpPdf: the IMP suite's PDF writer (Print Studio, the brand sheet, Press Kit).
 *
 * Pure and DOM-free. Writes PDF 1.4 with a classic cross-reference table:
 * JPEG (DCTDecode) and lossless (FlateDecode with the PNG Up predictor)
 * images, filled rectangles and lines, MediaBox / TrimBox / BleedBox, and the
 * document Info dictionary. Text is never written as text: callers rasterize
 * it. Every coordinate passed in is in points with the origin at the page's
 * TOP-LEFT; the writer flips to PDF's bottom-left origin. Output is
 * deterministic for a fixed date (the trailer /ID is a CRC of the body).
 *
 * Also: predictRows() (canvas RGBA to Up-filtered RGB rows for a flate
 * image), pngSetDpi() (a PNG's pHYs chunk) and textString() (PDF strings).
 *
 * Depends on ImpCore.crc32 (imp-core.js loads first in the browser).
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory(require('./imp-core.js'));
    else root.ImpPdf = factory(root.ImpCore);
})(this, function (Core) {
    'use strict';

    var PRODUCER = 'ORK ImpPdf 1';

    function crc32(bytes) {
        var c = Core || (typeof window !== 'undefined' ? window.ImpCore : null);
        if (!c || typeof c.crc32 !== 'function') throw new Error('ImpPdf needs ImpCore (load imp-core.js first).');
        return c.crc32(bytes);
    }

    // ---- numbers, strings, bytes -------------------------------------------

    // A PDF number: at most 3 decimals, no exponent, no "-0".
    function num(n) {
        if (typeof n !== 'number' || !isFinite(n)) throw new TypeError('ImpPdf: expected a finite number, got ' + n);
        var r = Math.round(n * 1000) / 1000;
        if (r === 0) return '0';
        var neg = r < 0;
        var a = Math.abs(r);
        var whole = Math.floor(a);
        var frac = Math.round((a - whole) * 1000);
        if (frac === 1000) { whole += 1; frac = 0; }
        var s = String(whole);
        if (frac) s += '.' + ('00' + frac).slice(-3).replace(/0+$/, '');
        return (neg ? '-' : '') + s;
    }

    function hex2(n) { return ('0' + (n & 255).toString(16).toUpperCase()).slice(-2); }
    function hex8(n) { return ('0000000' + (n >>> 0).toString(16).toUpperCase()).slice(-8); }

    // A PDF text string: a literal for printable ASCII (control characters as
    // octal escapes), UTF-16BE hex with a BOM for anything else.
    function textString(s) {
        s = (s === null || s === undefined) ? '' : String(s);
        var ascii = true;
        for (var i = 0; i < s.length; i++) if (s.charCodeAt(i) > 0x7E) { ascii = false; break; }
        if (ascii) {
            var out = '(';
            for (var j = 0; j < s.length; j++) {
                var ch = s.charAt(j), code = s.charCodeAt(j);
                if (ch === '\\' || ch === '(' || ch === ')') out += '\\' + ch;
                else if (code < 0x20 || code === 0x7F) out += '\\' + ('00' + code.toString(8)).slice(-3);
                else out += ch;
            }
            return out + ')';
        }
        var h = '<FEFF';
        for (var k = 0; k < s.length; k++) {
            var u = s.charCodeAt(k); // UTF-16 code units: astral characters arrive as surrogate pairs
            h += hex2(u >> 8) + hex2(u);
        }
        return h + '>';
    }

    // An ASCII string to bytes (everything this writer emits as text is ASCII).
    function ascii(s) {
        var b = new Uint8Array(s.length);
        for (var i = 0; i < s.length; i++) b[i] = s.charCodeAt(i) & 255;
        return b;
    }

    function pdfDate(d) {
        var p = function (n, w) { return ('000' + n).slice(-w); };
        return 'D:' + p(d.getUTCFullYear(), 4) + p(d.getUTCMonth() + 1, 2) + p(d.getUTCDate(), 2) +
            p(d.getUTCHours(), 2) + p(d.getUTCMinutes(), 2) + p(d.getUTCSeconds(), 2) + 'Z';
    }

    function isBytes(b) { return b instanceof Uint8Array || b instanceof Uint8ClampedArray; }

    function posInt(n) { return typeof n === 'number' && isFinite(n) && n > 0 && Math.floor(n) === n; }

    // '#rrggbb', '#rgb' or [r, g, b] 0..1 -> [r, g, b] 0..1.
    function color(c) {
        if (Array.isArray(c) && c.length === 3) {
            return c.map(function (v) {
                if (typeof v !== 'number' || !isFinite(v)) throw new TypeError('ImpPdf: bad colour ' + c);
                return Math.min(1, Math.max(0, v));
            });
        }
        if (typeof c === 'string') {
            var m = /^#([0-9a-f]{6}|[0-9a-f]{3})$/i.exec(c);
            if (m) {
                var h = m[1].length === 3 ? m[1].replace(/./g, '$&$&') : m[1];
                return [0, 2, 4].map(function (i) { return parseInt(h.substr(i, 2), 16) / 255; });
            }
        }
        throw new TypeError('ImpPdf: bad colour ' + c + ' (use #rrggbb or [r, g, b] 0..1)');
    }

    // ---- the document ------------------------------------------------------

    function create(opts) {
        opts = opts || {};
        var date = opts.date instanceof Date && !isNaN(opts.date.getTime()) ? opts.date : new Date();
        var info = {
            Title: opts.title, Author: opts.author, Subject: opts.subject,
            Keywords: Array.isArray(opts.keywords) ? opts.keywords.join(', ') : opts.keywords,
            Creator: opts.creator
        };
        var images = [];   // {name, kind, bytes, w, h}
        var pages = [];    // {w, h, trim, bleed, ops: [string], uses: {index: true}}

        // A top-left box [x0, y0, x1, y1] to PDF's bottom-left [llx lly urx ury].
        function flipBox(box, h) {
            if (box === null || box === undefined) return null;
            if (!Array.isArray(box) || box.length !== 4) throw new TypeError('ImpPdf: a box is [x0, y0, x1, y1]');
            var x0 = Math.min(box[0], box[2]), x1 = Math.max(box[0], box[2]);
            var y0 = Math.min(box[1], box[3]), y1 = Math.max(box[1], box[3]);
            return [x0, h - y1, x1, h - y0].map(num).join(' ');
        }

        var pdf = {
            image: function (o) {
                o = o || {};
                if (o.kind !== 'jpeg' && o.kind !== 'flate') throw new TypeError('ImpPdf: image kind must be jpeg or flate');
                if (!isBytes(o.bytes) || !o.bytes.length) throw new TypeError('ImpPdf: image bytes must be a Uint8Array');
                if (!posInt(o.w) || !posInt(o.h)) throw new TypeError('ImpPdf: image size must be whole pixels');
                if (o.kind === 'jpeg' && !(o.bytes[0] === 0xFF && o.bytes[1] === 0xD8)) throw new TypeError('ImpPdf: not JPEG data');
                var img = { name: 'Im' + (images.length + 1), kind: o.kind, bytes: o.bytes, w: o.w, h: o.h };
                images.push(img);
                return { name: img.name, w: img.w, h: img.h, _index: images.length - 1, _owner: pdf };
            },

            page: function (o) {
                o = o || {};
                var w = o.w, h = o.h;
                if (typeof w !== 'number' || typeof h !== 'number' || !(w > 0) || !(h > 0) || !isFinite(w) || !isFinite(h)) {
                    throw new TypeError('ImpPdf: page size must be positive points');
                }
                var pg = { w: w, h: h, trim: flipBox(o.trimBox, h), bleed: flipBox(o.bleedBox, h), ops: [], uses: [] };
                pages.push(pg);
                return {
                    // Place an image: (x, y) is its top-left corner, w x h its size, in points.
                    draw: function (img, x, y, dw, dh) {
                        if (!img || img._owner !== pdf || !images[img._index]) throw new TypeError('ImpPdf: draw() needs an image from this document');
                        pg.ops.push('q ' + num(dw) + ' 0 0 ' + num(dh) + ' ' + num(x) + ' ' + num(h - y - dh) + ' cm /' + img.name + ' Do Q');
                        if (pg.uses.indexOf(img._index) < 0) pg.uses.push(img._index);
                    },
                    // Filled rectangles in one path, one colour (0..1 RGB or '#rrggbb').
                    rects: function (list, rgb) {
                        if (!list || !list.length) return;
                        var c = color(rgb);
                        var parts = [num(c[0]) + ' ' + num(c[1]) + ' ' + num(c[2]) + ' rg'];
                        for (var i = 0; i < list.length; i++) {
                            var r = list[i];
                            parts.push(num(r.x) + ' ' + num(h - r.y - r.h) + ' ' + num(r.w) + ' ' + num(r.h) + ' re');
                        }
                        pg.ops.push(parts.join(' ') + ' f');
                    },
                    // A stroked line; width in points (default 0.5), gray 0 (black) .. 1 (white).
                    line: function (x1, y1, x2, y2, st) {
                        st = st || {};
                        var lw = st.width === undefined ? 0.5 : st.width;
                        var g = st.gray === undefined ? 0 : Math.min(1, Math.max(0, st.gray));
                        pg.ops.push(num(lw) + ' w ' + num(g) + ' G ' + num(x1) + ' ' + num(h - y1) + ' m ' +
                            num(x2) + ' ' + num(h - y2) + ' l S');
                    }
                };
            },

            bytes: function () { return serialize(images, pages, info, date); }
        };
        return pdf;
    }

    // Object numbers: 1 Catalog, 2 Pages, then Page + Contents per page, then
    // the images, then Info. Objects are written in number order.
    function serialize(images, pages, info, date) {
        var chunks = [];
        var len = 0;
        var offsets = [0];
        function put(b) { chunks.push(b); len += b.length; }
        function puts(s) { put(ascii(s)); }
        function begin(n) { offsets[n] = len; puts(n + ' 0 obj\n'); }

        var pageNo = function (i) { return 3 + i * 2; };
        var imgNo = function (i) { return 3 + pages.length * 2 + i; };
        var infoNo = 3 + pages.length * 2 + images.length;
        var size = infoNo + 1;

        puts('%PDF-1.4\n');
        put(new Uint8Array([0x25, 0xE2, 0xE3, 0xCF, 0xD3, 0x0A]));

        begin(1);
        puts('<< /Type /Catalog /Pages 2 0 R >>\nendobj\n');

        begin(2);
        var kids = pages.map(function (_, i) { return pageNo(i) + ' 0 R'; }).join(' ');
        puts('<< /Type /Pages /Kids [' + kids + '] /Count ' + pages.length + ' >>\nendobj\n');

        pages.forEach(function (pg, i) {
            begin(pageNo(i));
            var d = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + num(pg.w) + ' ' + num(pg.h) + ']';
            if (pg.trim) d += ' /TrimBox [' + pg.trim + ']';
            if (pg.bleed) d += ' /BleedBox [' + pg.bleed + ']';
            var used = pg.uses.slice().sort(function (a, b) { return a - b; });
            var xo = used.map(function (k) { return '/' + images[k].name + ' ' + imgNo(k) + ' 0 R'; }).join(' ');
            d += ' /Resources << ' + (xo ? '/XObject << ' + xo + ' >> ' : '') + '>>';
            d += ' /Contents ' + (pageNo(i) + 1) + ' 0 R >>\nendobj\n';
            puts(d);

            var content = ascii(pg.ops.join('\n') + (pg.ops.length ? '\n' : ''));
            begin(pageNo(i) + 1);
            puts('<< /Length ' + content.length + ' >>\nstream\n');
            put(content);
            puts('\nendstream\nendobj\n');
        });

        images.forEach(function (img, i) {
            begin(imgNo(i));
            var d = '<< /Type /XObject /Subtype /Image /Width ' + img.w + ' /Height ' + img.h +
                ' /ColorSpace /DeviceRGB /BitsPerComponent 8';
            if (img.kind === 'jpeg') d += ' /Filter /DCTDecode';
            else d += ' /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 3 /BitsPerComponent 8 /Columns ' + img.w + ' >>';
            puts(d + ' /Length ' + img.bytes.length + ' >>\nstream\n');
            put(img.bytes instanceof Uint8Array ? img.bytes : new Uint8Array(img.bytes.buffer, img.bytes.byteOffset, img.bytes.length));
            puts('\nendstream\nendobj\n');
        });

        begin(infoNo);
        var fields = ['Title', 'Author', 'Subject', 'Keywords', 'Creator'];
        var id = '<<';
        fields.forEach(function (k) {
            var v = info[k];
            if (v !== undefined && v !== null && String(v) !== '') id += ' /' + k + ' ' + textString(v);
        });
        id += ' /Producer ' + textString(PRODUCER) + ' /CreationDate ' + textString(pdfDate(date)) + ' >>\nendobj\n';
        puts(id);

        // The body is complete: assemble it, then derive /ID from it.
        var bodyLen = len;
        var xref = 'xref\n0 ' + size + '\n0000000000 65535 f \n';
        for (var n = 1; n < size; n++) xref += ('000000000' + offsets[n]).slice(-10) + ' 00000 n \n';
        var body = new Uint8Array(bodyLen);
        var p = 0;
        for (var c = 0; c < chunks.length; c++) { body.set(chunks[c], p); p += chunks[c].length; }
        // 16 bytes: CRC of the whole body, of each half, and the body length.
        var half = bodyLen >> 1;
        var fileId = hex8(crc32(body)) + hex8(crc32(body.subarray(0, half))) + hex8(crc32(body.subarray(half))) + hex8(bodyLen);
        var tail = ascii(xref + 'trailer\n<< /Size ' + size + ' /Root 1 0 R /Info ' + infoNo + ' 0 R /ID [<' + fileId + '> <' + fileId + '>] >>\n' +
            'startxref\n' + bodyLen + '\n%%EOF\n');
        var out = new Uint8Array(bodyLen + tail.length);
        out.set(body, 0);
        out.set(tail, bodyLen);
        return out;
    }

    // The one-call form: points, top-left origin; colour '#rrggbb' or [r, g, b] 0..1.
    // The same data array placed more than once becomes one image object.
    function build(spec) {
        spec = spec || {};
        var info = spec.info || {};
        var pdf = create({ title: info.Title, author: info.Author, subject: info.Subject, keywords: info.Keywords, creator: info.Creator, date: spec.date });
        var seen = [];   // [{data, w, h, kind, img}]
        function imageFor(it) {
            for (var i = 0; i < seen.length; i++) {
                var s = seen[i];
                if (s.data === it.data && s.w === it.pxWidth && s.h === it.pxHeight && s.kind === it.type) return s.img;
            }
            var img = pdf.image({ kind: it.type, bytes: it.data, w: it.pxWidth, h: it.pxHeight });
            seen.push({ data: it.data, w: it.pxWidth, h: it.pxHeight, kind: it.type, img: img });
            return img;
        }
        (spec.pages || []).forEach(function (pg) {
            var page = pdf.page({ w: pg.width, h: pg.height, trimBox: pg.trimBox, bleedBox: pg.bleedBox });
            (pg.items || []).forEach(function (it) {
                var t = it && it.type;
                if (t === 'jpeg' || t === 'flate') page.draw(imageFor(it), it.x, it.y, it.width, it.height);
                else if (t === 'rect') page.rects([{ x: it.x, y: it.y, w: it.width, h: it.height }], it.color);
                else if (t === 'line') page.line(it.x1, it.y1, it.x2, it.y2, { width: it.lineWidth, gray: it.gray });
                else throw new TypeError('ImpPdf: unknown item type ' + t);
            });
        });
        return pdf.bytes();
    }

    // ---- image helpers -----------------------------------------------------

    // Canvas RGBA -> h rows of [filter byte, w*3 RGB bytes] for a flate image
    // (/Predictor 15). Rows use Up (2); the first row of each call uses None
    // (0), whose bytes equal Up against a zero row, so strips predicted
    // separately concatenate into one correct image.
    function predictRows(rgba, w, h) {
        if (!isBytes(rgba) || !posInt(w) || !posInt(h) || rgba.length !== w * h * 4) {
            throw new TypeError('ImpPdf: predictRows needs w*h RGBA bytes');
        }
        var stride = 1 + w * 3;
        var out = new Uint8Array(stride * h);
        for (var y = 0; y < h; y++) {
            var o = y * stride, s = y * w * 4, a = s - w * 4;
            out[o] = y === 0 ? 0 : 2;
            for (var x = 0; x < w; x++) {
                var si = s + x * 4, oi = o + 1 + x * 3;
                if (y === 0) {
                    out[oi] = rgba[si]; out[oi + 1] = rgba[si + 1]; out[oi + 2] = rgba[si + 2];
                } else {
                    var ai = a + x * 4;
                    out[oi] = (rgba[si] - rgba[ai]) & 255;
                    out[oi + 1] = (rgba[si + 1] - rgba[ai + 1]) & 255;
                    out[oi + 2] = (rgba[si + 2] - rgba[ai + 2]) & 255;
                }
            }
        }
        return out;
    }

    var PNG_SIG = [0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A];

    // The PNG with one pHYs chunk (pixels per metre, both axes) right after
    // IHDR; any existing pHYs is dropped. The input is not modified.
    function pngSetDpi(png, dpi) {
        if (!isBytes(png) || png.length < 33) throw new TypeError('ImpPdf: not PNG data');
        for (var i = 0; i < 8; i++) if (png[i] !== PNG_SIG[i]) throw new TypeError('ImpPdf: not PNG data');
        if (typeof dpi !== 'number' || !isFinite(dpi) || dpi <= 0) throw new TypeError('ImpPdf: dpi must be positive');
        var ppm = Math.round(dpi / 0.0254);

        var be32 = function (b, at) { return ((b[at] << 24) | (b[at + 1] << 16) | (b[at + 2] << 8) | b[at + 3]) >>> 0; };
        var put32 = function (b, at, v) { b[at] = v >>> 24; b[at + 1] = (v >>> 16) & 255; b[at + 2] = (v >>> 8) & 255; b[at + 3] = v & 255; };

        // Walk the chunks.
        var parts = [];
        var p = 8;
        while (p + 12 <= png.length) {
            var clen = be32(png, p);
            var end = p + 12 + clen;
            if (end > png.length) throw new TypeError('ImpPdf: not PNG data (truncated chunk)');
            var type = String.fromCharCode(png[p + 4], png[p + 5], png[p + 6], png[p + 7]);
            parts.push({ type: type, start: p, end: end });
            p = end;
        }
        if (!parts.length || parts[0].type !== 'IHDR') throw new TypeError('ImpPdf: not PNG data (no IHDR)');

        var phys = new Uint8Array(21);
        put32(phys, 0, 9);
        phys.set([0x70, 0x48, 0x59, 0x73], 4); // 'pHYs'
        put32(phys, 8, ppm);
        put32(phys, 12, ppm);
        phys[16] = 1; // unit: metre
        put32(phys, 17, crc32(phys.subarray(4, 17)));

        var keep = parts.filter(function (c) { return c.type !== 'pHYs'; });
        var total = 8 + phys.length + (png.length - p);
        keep.forEach(function (c) { total += c.end - c.start; });
        var out = new Uint8Array(total);
        out.set(png.subarray(0, 8), 0);
        var q = 8;
        keep.forEach(function (c, k) {
            out.set(png.subarray(c.start, c.end), q);
            q += c.end - c.start;
            if (k === 0) { out.set(phys, q); q += phys.length; }
        });
        out.set(png.subarray(p), q); // any trailing bytes after the last whole chunk
        return out;
    }

    return {
        PRODUCER: PRODUCER,
        create: create,
        build: build,
        predictRows: predictRows,
        pngSetDpi: pngSetDpi,
        textString: textString,
        num: num
    };
});
