/**
 * Scrollery — flatten each certificate's artwork to one small picture before it is printed.
 *
 * WHY. A certificate is 5 to 13 full-page plates blended over each other. A browser
 * writes every one of them into the PDF (or print spool) separately: a JPEG goes in as
 * the file it is, but a WebP or PNG is unpacked and stored losslessly at its full 300
 * dpi. That came to 1 to 16 MB a page, and the print rasteriser had to blend it all.
 *
 * WHAT. Everything under the lettering is drawn once, by the browser itself (an SVG
 * image holding the same markup and the same stylesheet, so every blend, mask and
 * filter is the engine's own), and saved small. That stands in for the plates. The
 * lettering is not touched: it stays live vector text on top. Certificates with the
 * same artwork share one copy, and the browser stores a shared picture once however
 * many pages use it.
 *
 * HOW IT IS SAVED depends on what the browser's PDF writer does with a picture:
 *   - Chromium (Chrome, Edge, Opera) stores a JPEG as the file it is, so: one JPEG.
 *   - Firefox unpacks everything and stores the pixels losslessly, so a JPEG is no
 *     smaller than anything else (25 MB a page as plates, 10 MB as one 300 dpi JPEG).
 *     It gets two PNGs that pack well: the whole sheet at 75 dpi, and over it a 300 dpi
 *     layer holding only the pixels the soft one gets wrong (see layers()). WebKit gets
 *     the same two, because they stay small whichever of the two ways it stores them.
 *
 * WHEN IT DOES NOT. Trim mode (&trim=1) goes to a print shop that wants the plates and
 * a bleed. And anything that fails or takes too long leaves that certificate's plates
 * as they were: a heavier print, never a wrong one.
 *
 * window.ScrolleryPrintArt.prepare(onProgress) -> Promise, never rejects. Safe to call
 * again: a certificate whose artwork has not changed is skipped.
 */
(function () {
    'use strict';

    var PAGE_W = 2550, PAGE_H = 3300;     // the certificate's canvas, 300 px to the inch
    var BUDGET_BYTES = 1000000;           // what one page's artwork may take in the file
    /* The JPEG, tried in order until one fits. Quality stops at 0.5 and resolution gives
       way instead: below that the colour planes go blotchy, and a woven ground (garber's
       linen) prints with pink patches. Most orders fit at 300; the cloth grounds do not. */
    var STEPS = [
        { dpi: 300, q: [0.5, 0.6, 0.7, 0.8] },
        { dpi: 250, q: [0.5, 0.6, 0.7] },
        { dpi: 200, q: [0.5, 0.6, 0.7] }
    ];
    /* The two layers, tried in order until one fits. off: how far a pixel may be from the
       soft sheet, out of 255, before the sharp layer carries it. bits: masks off the low
       bits of its colours, which is what makes them pack. Resolution gives way before
       off does: past about 45 the outlines themselves fall to the soft sheet. The last
       step is kept even when it is over. */
    var LAYERS_BYTES = 1400000;
    var SOFT_DPI = 75;
    var RIM = [150, 45];                  // how solid the two pixels round a patch are, of 255
    var PATCH_MIN = 80;                   // pixels; anything smaller is left to the soft sheet
    var LAYER_STEPS = [
        { dpi: 300, off: 24, bits: 0xF8 }, { dpi: 300, off: 24, bits: 0xF0 },
        { dpi: 300, off: 34, bits: 0xF0 }, { dpi: 300, off: 45, bits: 0xF0 },
        { dpi: 225, off: 34, bits: 0xF0 }, { dpi: 225, off: 45, bits: 0xF0 }
    ];
    var BLANK = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
    var HEAVY = 300000;                   // a plate file bigger than this is recompressed first
    var LOOSE_DPI = 200;                  // arms, seals and ribbons drawn among the lettering
    var EACH_MS = 30000;                  // give up on one certificate after this
    var LOOSE_MS = 10000;                 // and on the pictures among one certificate's lettering
    var FIT_MS = 10000;                   // how long to wait for autofit before starting regardless
    var MAX_LOOKS = 25;                   // drawings of one sheet, waiting for it to be whole
    var MARK = 8;                         // px, see markFor()
    var MAX_FAILURES = 2;                 // in a row: this browser cannot do it, stop trying

    var body = document.body;
    var chromium = /Chrom(e|ium)\//.test(navigator.userAgent);
    var supported = body.getAttribute('data-scroll-trim') !== '1'
        && !!(window.fetch && window.Promise && window.XMLSerializer && window.FileReader
            && window.URL && window.createImageBitmap && HTMLCanvasElement.prototype.toBlob)
        && canvasIsHonest();

    /* A browser set to resist fingerprinting (Tor, some Firefox profiles) hands back a
       blank or scrambled canvas without an error. A stray low bit is fine. */
    function canvasIsHonest() {
        try {
            var c = document.createElement('canvas');
            c.width = c.height = 16;
            var g = c.getContext('2d');
            g.fillStyle = 'rgb(200,100,50)';
            g.fillRect(0, 0, 16, 16);
            var px = g.getImageData(0, 0, 16, 16).data;
            for (var i = 0; i < px.length; i += 4) {
                if (Math.abs(px[i] - 200) > 4 || Math.abs(px[i + 1] - 100) > 4 || Math.abs(px[i + 2] - 50) > 4) { return false; }
            }
            return true;
        } catch (e) { return false; }
    }

    var flats = {};      // artwork key -> Promise<[blob URL]>, bottom layer first
    var sources = {};    // image URL -> Promise<data URL>, dropped when a pass ends
    var failures = 0;
    var running = null, again = false;
    var listeners = [];

    function papers() {
        return Array.prototype.slice.call(document.querySelectorAll('.scroll-page .sc-paper'));
    }

    /* The artwork alone: the certificate without its lettering or an earlier flat. */
    function artOf(paper) {
        var art = paper.cloneNode(true);
        art.removeAttribute('data-sc-flat');
        art.querySelectorAll('.Award, .sc-flat').forEach(function (n) { n.remove(); });
        /* How far autofit raised the signature follows each citation's length and moves
           nothing here. Left in, scrolls with one and the same artwork would each be drawn
           and stored on their own. Writing the style back also evens out its spelling,
           which changes the first time a script touches it. */
        art.querySelectorAll('.award-template').forEach(function (n) {
            n.style.removeProperty('--sc-sign-lift');
            n.style.cssText = n.style.cssText;
        });
        return art;
    }

    /* What the artwork depends on: its markup, and the page's own switches (plain paper). */
    function keyOf(paper) {
        return (body.getAttribute('data-scroll-plain') || '') + '|' + artOf(paper).outerHTML;
    }

    function toDataUrl(blob) {
        return new Promise(function (resolve, reject) {
            var r = new FileReader();
            r.onload = function () { resolve(r.result); };
            r.onerror = reject;
            r.readAsDataURL(blob);
        });
    }

    /* A picture as a data: URL, no bigger than the flat can use (k: how many of its pixels
       that takes). A member's arms can be thousands of pixels across, and a plate up to
       2 MB as a file. The browser keeps the document these go into for minutes after it is
       done with, so every byte counts several times over; one copy serves every
       certificate that shares the plate. */
    function inline(url, k) {
        if (/^data:/.test(url)) { return Promise.resolve(url); }
        k = Math.min(1, Math.ceil(k * 50) / 50);
        var key = k + '|' + url;
        if (!sources[key]) {
            sources[key] = fetch(url, { credentials: 'same-origin' }).then(function (r) {
                if (!r.ok) { throw new Error('HTTP ' + r.status); }
                return r.blob();
            }).then(function (blob) {
                return (k < 0.9 || blob.size > HEAVY) && /^image\/(png|jpeg|webp)/.test(blob.type) ? cutDown(blob, k) : blob;
            }).then(toDataUrl);
        }
        return sources[key];
    }

    function cutDown(blob, k) {
        return createImageBitmap(blob).then(function (bmp) {
            var canvas = document.createElement('canvas');
            canvas.width  = Math.max(1, Math.round(bmp.width * k));
            canvas.height = Math.max(1, Math.round(bmp.height * k));
            var g = canvas.getContext('2d', { willReadFrequently: true });
            g.imageSmoothingQuality = 'high';
            g.drawImage(bmp, 0, 0, canvas.width, canvas.height);
            bmp.close();
            /* Well above the flat's own quality, which is what limits the result. WebP
               because most plates are transparent, which a JPEG cannot be. A browser that
               cannot write WebP hands back a PNG, which may be no smaller. */
            return encode(canvas, 'image/webp', 0.8).then(function (small) {
                release(canvas);
                return small.size < blob.size ? small : blob;
            });
        });
    }

    /*
     * The browser holds on to every SVG picture it has drawn for as long as the page is
     * open, whatever is done with it here. So each one carries only what its artwork
     * uses: whole, the stylesheet and the knotwork symbols added about 5 MB a
     * certificate to the tab, most of it for the toolbar and the options sheet.
     */
    var rules = null;
    function pageRules() {
        if (rules) { return rules; }
        rules = [];
        Array.prototype.forEach.call(document.styleSheets, function (sheet) {
            var list;
            try { list = sheet.cssRules; } catch (e) { return; }
            Array.prototype.forEach.call(list, function (rule) {
                if (rule.selectorText) { rules.push(rule); }   // no @font-face, @page or @media
            });
        });
        return rules;
    }

    function rulesFor(root) {
        return pageRules().filter(function (rule) {
            /* A selector this cannot test (a pseudo-element) is about lettering. */
            try { return root.matches(rule.selectorText) || root.querySelector(rule.selectorText); }
            catch (e) { return false; }
        }).map(function (rule) { return rule.cssText; }).join('\n');
    }

    /* The filters and knotwork symbols the page emits once, outside every certificate:
       the ones this artwork names, and any those name in turn. */
    function addSharedDefs(root) {
        var left = Array.prototype.slice.call(document.querySelectorAll('body > svg'));
        var css = pageRules().filter(function (rule) { return rule.cssText.indexOf('url("#') !== -1; });
        var found = true;
        while (found) {
            found = false;
            var used = root.outerHTML + css.filter(function (rule) {
                try { return root.querySelector(rule.selectorText); } catch (e) { return false; }
            }).map(function (rule) { return rule.cssText; }).join('');
            left = left.filter(function (svg) {
                var wanted = Array.prototype.some.call(svg.querySelectorAll('[id]'), function (n) {
                    return used.indexOf('#' + n.id) !== -1;
                });
                if (wanted) { root.insertBefore(svg.cloneNode(true), root.firstChild); found = true; }
                return !wanted;
            });
        }
    }

    /* One self-contained SVG document of the artwork. An SVG image may load nothing from
       outside itself, so every picture goes in as a data: URL. */
    function documentFor(paper) {
        var art = artOf(paper);
        var live = Array.prototype.slice.call(paper.querySelectorAll('img')).filter(function (img) {
            return !img.closest('.Award') && !img.classList.contains('sc-flat');
        });
        var copies = art.querySelectorAll('img');
        var shared = [];     // data: URLs, each written once
        var marks = [];      // see markFor(); not needed in Chromium

        /* Taken now, with the computed styles below. Read after the pictures arrive, the
           page may have been switched to plain paper and back, and the two would mix. */
        var root = document.createElement('div');
        Array.prototype.forEach.call(body.attributes, function (a) {
            if (/^(class|data-)/.test(a.name)) { root.setAttribute(a.name, a.value); }
        });

        return Promise.all(live.map(function (img, i) {
            var cs = getComputedStyle(img);
            var copy = copies[i];
            /* A stylesheet can swap the picture (plain paper, the full-sheet twins). Read
               the one actually drawn, and pin what the stylesheet keyed on the old URL. */
            var swap = /^url\("?(.*?)"?\)/.exec(cs.content || '');
            var url = swap ? swap[1] : (img.currentSrc || img.src);
            /* WebKit otherwise draws the sheet first and unpacks the pictures in it after. */
            copy.setAttribute('decoding', 'sync');
            copy.style.setProperty('content', 'normal', 'important');
            copy.style.setProperty('transform', cs.transform, 'important');
            /* Its box too: some plates are laid out at their own pixel size, and the
               picture going in is a smaller one. */
            copy.style.setProperty('width', cs.width, 'important');
            copy.style.setProperty('height', cs.height, 'important');
            var k = swap || !img.naturalWidth ? 1
                : Math.max(img.offsetWidth / img.naturalWidth, img.offsetHeight / img.naturalHeight);
            /* A broken picture draws nothing on the page, so it draws nothing here. */
            if (!swap && img.complete && !img.naturalWidth) { copy.removeAttribute('src'); return null; }
            var w = parseFloat(cs.width), h = parseFloat(cs.height);
            return inline(url, k).then(function (data) {
                /* Most plates are there twice, the sheet and its full-bleed copy. Chromium
                   can take both from one line of CSS; WebKit only draws a picture on time
                   (see decoding, above) from the element itself. */
                if (!chromium) {
                    copy.setAttribute('src', data);
                    return markFor(data, w, h).then(function (mark) { if (mark) { marks.push(mark); } });
                }
                if (shared.indexOf(data) === -1) { shared.push(data); }
                copy.style.removeProperty('content');
                copy.setAttribute('data-sc-plate', shared.indexOf(data));
                copy.setAttribute('src', BLANK);
            });
        })).then(function () {
            root.style.cssText = 'margin:0;padding:0;background:none;width:' + PAGE_W + 'px;height:' + PAGE_H + 'px;';
            root.appendChild(art);
            addSharedDefs(root);
            var style = document.createElement('style');
            /* A rule each and not a custom property: one over 2 MB is dropped without a word. */
            style.textContent = rulesFor(root) + shared.map(function (data, i) {
                return '\n[data-sc-plate="' + i + '"] { content: url("' + data.replace(/"/g, '%22') + '") !important; }';
            }).join('');
            root.insertBefore(style, root.firstChild);
            marks.forEach(function (mark, i) {
                mark.style.left = i * MARK + 'px';
                root.appendChild(mark);
            });

            var tall = PAGE_H + (chromium ? 0 : MARK);
            return {
                marks: marks.length,
                svg: '<svg xmlns="http://www.w3.org/2000/svg" width="' + PAGE_W + '" height="' + tall + '"'
                    + ' viewBox="0 0 ' + PAGE_W + ' ' + tall + '"><foreignObject x="0" y="0" width="100%" height="100%">'
                    + new XMLSerializer().serializeToString(root) + '</foreignObject></svg>'
            };
        });
    }

    /*
     * Proof that a picture was drawn, for wholeSheet(). WebKit can draw a sheet before the
     * pictures in it are unpacked, and nothing says so. So each picture is in the document
     * once more, at the same size, below the foot of the page: a MARK-square window onto a
     * solid part of it, over magenta. While the window shows magenta, the picture is not in.
     * null for a picture with nowhere solid enough to tell.
     */
    function markFor(data, w, h) {
        var img = new Image();
        img.src = data;
        return img.decode().then(function () {
            var n = 48, canvas = document.createElement('canvas');
            canvas.width = canvas.height = n;
            var g = canvas.getContext('2d', { willReadFrequently: true });
            g.drawImage(img, 0, 0, n, n);
            var px = g.getImageData(0, 0, n, n).data, best = 0, bx = 0, by = 0;
            release(canvas);
            for (var y = 1; y < n - 1; y++) {
                for (var x = 1; x < n - 1; x++) {
                    var least = 255;
                    for (var i = 0; i < 9; i++) {
                        least = Math.min(least, px[((y - 1 + (i / 3 | 0)) * n + x - 1 + i % 3) * 4 + 3]);
                    }
                    if (least > best) { best = least; bx = x; by = y; }
                }
            }
            if (best < 128 || !(w >= MARK) || !(h >= MARK)) { return null; }

            var mark = document.createElement('div'), copy = document.createElement('img');
            mark.style.cssText = 'position:absolute;top:' + PAGE_H + 'px;width:' + MARK + 'px;height:' + MARK
                + 'px;overflow:hidden;background:#f0f;';
            copy.setAttribute('decoding', 'sync');
            copy.setAttribute('src', data);
            copy.style.cssText = ['all:initial', 'display:block', 'position:absolute', 'width:' + w + 'px', 'height:' + h + 'px',
                'left:' + (MARK / 2 - (bx + 0.5) / n * w) + 'px', 'top:' + (MARK / 2 - (by + 0.5) / n * h) + 'px',
                ''].join('!important;');
            mark.appendChild(copy);
            return mark;
        }, function () { return null; });   // nothing to unpack: it draws nothing on the page either
    }

    /* A document keeps every picture it has loaded for as long as it lives, and one of
       these is a certificate's whole set of plates. So each is loaded by a frame of its
       own, which take() throws away with everything in it once it has been drawn.
       data: and not blob: — a canvas is tainted by a <foreignObject> from a blob URL. */
    function picture(doc, take, job) {
        alive(job);
        var frame = document.createElement('iframe');
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:absolute;width:0;height:0;border:0;visibility:hidden;';
        body.appendChild(frame);
        var img = frame.contentDocument.createElement('img');
        function drop() { img.removeAttribute('src'); frame.remove(); }
        job.drop = drop;
        img.src = 'data:image/svg+xml;charset=utf-8,' + doc.svg.replace(/[%#\r\n\t]/g, encodeURIComponent);
        return img.decode().then(function () { return take(img, job, doc.marks); })
            .then(function (v) { drop(); return v; }, function (e) { drop(); throw e; });
    }

    function encode(canvas, type, q) {
        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (b) { if (b) { resolve(b); } else { reject(new Error('no blob')); } }, type, q);
        });
    }

    function release(canvas) { canvas.width = canvas.height = 0; }

    function draw(source, dpi) {
        var canvas = document.createElement('canvas');
        canvas.width  = Math.round(PAGE_W * dpi / 300);
        canvas.height = Math.round(PAGE_H * dpi / 300);
        var g = canvas.getContext('2d', { alpha: false, willReadFrequently: true });
        g.fillStyle = '#fff';
        g.fillRect(0, 0, canvas.width, canvas.height);
        g.imageSmoothingQuality = 'high';
        g.drawImage(source, 0, 0, canvas.width, canvas.height);
        return canvas;
    }

    function pixels(canvas) {
        return canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height);
    }

    function jpeg(img, job) {
        var best = null;
        function step(s) {
            alive(job);
            var canvas = draw(img, STEPS[s].dpi);

            /* The lowest quality first: if even that is over, no better one will fit. */
            function quality(i) {
                return encode(canvas, 'image/jpeg', STEPS[s].q[i]).then(function (blob) {
                    var fits = blob.size <= BUDGET_BYTES;
                    if (fits || i === 0) { best = blob; }
                    return fits && i + 1 < STEPS[s].q.length ? quality(i + 1) : fits || i > 0;
                });
            }
            return quality(0).then(function (fits) {
                release(canvas);
                return fits || s + 1 >= STEPS.length ? [best] : step(s + 1);
            }, function (e) { release(canvas); throw e; });
        }
        return step(0);
    }

    /* Roughly what these pixels take in the file: every fourth band of rows, colours and
       then cover, deflated as the PDF writer will. */
    function packed(img) {
        var px = img.data, row = img.width * 4, rows = 48, rgb = [], alpha = [];
        for (var y = 0; y < img.height; y += rows * 4) {
            var band = px.subarray(y * row, (y + rows) * row), n = band.length / 4;
            var c = new Uint8Array(n * 3), a = new Uint8Array(n);
            for (var p = 0; p < n; p++) {
                c[p * 3] = band[p * 4]; c[p * 3 + 1] = band[p * 4 + 1]; c[p * 3 + 2] = band[p * 4 + 2];
                a[p] = band[p * 4 + 3];
            }
            rgb.push(c);
            alpha.push(a);
        }
        var stream = new Blob(rgb.concat(alpha)).stream().pipeThrough(new CompressionStream('deflate'));
        return new Response(stream).arrayBuffer().then(function (b) { return b.byteLength * 4; });
    }

    /* 1 where n of the 3 x 3 pixels round it are 1. */
    function nearby(src, w, h, n) {
        var out = new Uint8Array(src.length);
        for (var y = 1; y < h - 1; y++) {
            var i = y * w + 1, end = i + w - 2;
            /* Column sums: the one to the left, this one, the one to the right. */
            var a, b = src[i - 1 - w] + src[i - 1] + src[i - 1 + w], c = src[i - w] + src[i] + src[i + w];
            for (; i < end; i++) {
                a = b;
                b = c;
                c = src[i + 1 - w] + src[i + 1] + src[i + 1 + w];
                if (a + b + c >= n) { out[i] = 1; }
            }
        }
        return out;
    }

    /* A colour with its low bits off. White stays white: a hair under it, and a printer
       lays a faint tint of dots over the whole of a plain sheet. */
    function rounded(v, bits) {
        return v >= 250 ? 255 : Math.min(255, v + (256 - bits) / 2) & bits;
    }

    /* The sheet at SOFT_DPI, each pixel the average of the ones it covers. With a mask, of
       those it leaves free: a cell on the edge of the knotwork is then all paper, not half
       outline, and leaves no halo beside the sharp layer. */
    function soften(px, w, h, mask) {
        var sw = Math.round(PAGE_W * SOFT_DPI / 300), sh = Math.round(PAGE_H * SOFT_DPI / 300);
        var sum = new Float64Array(sw * sh * 3), all = new Float64Array(sw * sh * 3);
        var free = new Uint32Array(sw * sh), count = new Uint32Array(sw * sh);
        for (var y = 0, p = 0; y < h; y++) {
            var line = Math.floor(y * sh / h) * sw;
            for (var x = 0; x < w; x++, p++) {
                var c = line + Math.floor(x * sw / w), o = p * 4;
                all[c * 3] += px[o]; all[c * 3 + 1] += px[o + 1]; all[c * 3 + 2] += px[o + 2];
                count[c]++;
                if (mask && !mask[p]) {
                    sum[c * 3] += px[o]; sum[c * 3 + 1] += px[o + 1]; sum[c * 3 + 2] += px[o + 2];
                    free[c]++;
                }
            }
        }
        var out = new ImageData(sw, sh);
        for (var i = 0; i < count.length; i++) {
            var from = free[i] ? sum : all, n = free[i] || count[i];
            for (var k = 0; k < 3; k++) { out.data[i * 4 + k] = rounded(from[i * 3 + k] / n, 0xFC); }
            out.data[i * 4 + 3] = 255;
        }
        return out;
    }

    /* The soft sheet drawn back up to size, as a viewer will. */
    function enlarge(soft, w, h) {
        var canvas = canvasOf(soft), up = document.createElement('canvas');
        up.width = w;
        up.height = h;
        var g = up.getContext('2d', { willReadFrequently: true });
        g.drawImage(canvas, 0, 0, w, h);
        var px = g.getImageData(0, 0, w, h).data;
        release(canvas);
        release(up);
        return px;
    }

    /* 1 where the sharp layer has to carry the pixel: it is further than this from the
       soft sheet, and one of a patch of them. Small patches are weave and paper fibre. */
    function beyond(px, soft, limit, w, h) {
        var mask = new Uint8Array(w * h);
        for (var p = 0, o = 0; p < mask.length; p++, o += 4) {
            if (Math.abs(px[o] - soft[o]) > limit || Math.abs(px[o + 1] - soft[o + 1]) > limit
                || Math.abs(px[o + 2] - soft[o + 2]) > limit) { mask[p] = 1; }
        }
        mask = nearby(nearby(mask, w, h, 5), w, h, 1);

        var todo = new Int32Array(mask.length), seen = 0;
        for (var start = 0; start < mask.length; start++) {
            if (mask[start] !== 1) { continue; }
            var from = seen, to = seen;
            mask[start] = 2;
            todo[to++] = start;
            for (; seen < to; seen++) {
                var at = todo[seen];   // never on the border: nearby() leaves that 0
                for (var dy = -w; dy <= w; dy += w) {
                    for (var dx = -1; dx <= 1; dx++) {
                        if (mask[at + dy + dx] === 1) { mask[at + dy + dx] = 2; todo[to++] = at + dy + dx; }
                    }
                }
            }
            if (to - from < PATCH_MIN) { while (to > from) { mask[todo[--to]] = 0; } }
        }
        for (var m = 0; m < mask.length; m++) { if (mask[m]) { mask[m] = 1; } }
        return mask;
    }

    function canvasOf(data) {
        var canvas = document.createElement('canvas');
        canvas.width = data.width;
        canvas.height = data.height;
        canvas.getContext('2d', { willReadFrequently: true }).putImageData(data, 0, 0);
        return canvas;
    }

    function savePng(data) {
        var canvas = canvasOf(data);
        return encode(canvas, 'image/png').then(function (blob) { release(canvas); return blob; });
    }

    /* The sheet at 300 dpi, once every mark shows its picture (markFor) and two drawings of
       it agree. A sheet missing a plate must never be printed, so one that does not get
       there is given up, and prints from its plates. */
    function wholeSheet(img, job, marks) {
        var last = null, looks = 0;
        function look() {
            alive(job);
            if (++looks > MAX_LOOKS) { throw new Error('never settled'); }
            var canvas = document.createElement('canvas');
            canvas.width = PAGE_W;
            canvas.height = PAGE_H + MARK;
            var g = canvas.getContext('2d', { alpha: false, willReadFrequently: true });
            g.fillStyle = '#fff';
            g.fillRect(0, 0, canvas.width, canvas.height);
            g.drawImage(img, 0, 0);

            var whole = true;
            for (var m = 0; m < marks && whole; m++) {
                var c = g.getImageData(m * MARK + MARK / 2, PAGE_H + MARK / 2, 1, 1).data;
                whole = !(c[0] > 245 && c[1] < 10 && c[2] > 245);
            }
            var small = document.createElement('canvas');
            small.width = 212;
            small.height = 275;
            small.getContext('2d', { willReadFrequently: true })
                .drawImage(canvas, 0, 0, PAGE_W, PAGE_H, 0, 0, small.width, small.height);
            var now = pixels(small).data;
            release(small);
            var same = whole && !!last, blank = true;
            for (var i = 0; i < now.length; i++) {
                if (last && Math.abs(now[i] - last[i]) > 2) { same = false; }
                if (now[i] !== now[i & 3]) { blank = false; }
            }
            var px = same && !blank ? g.getImageData(0, 0, PAGE_W, PAGE_H).data : null;
            release(canvas);
            if (px) { return px; }
            if (same) { throw new Error('drew nothing'); }
            last = now;
            return new Promise(function (resolve) { setTimeout(resolve, 150); }).then(look);
        }
        return look();
    }

    /*
     * The sheet as two PNGs. Paper grain is what costs: it is different at every pixel, so
     * it does not pack, and nobody needs it at 300 dpi. A 75 dpi copy of the sheet draws
     * the grain and the washes well enough. What it gets wrong is edges, and those (the
     * knotwork, the arms, the beasts) are a few percent of the sheet, mostly flat colour,
     * so a 300 dpi layer that is empty everywhere else packs to very little.
     */
    function layers(img, job, marks) {
        return Promise.resolve(wholeSheet(img, job, marks)).then(function (sheet) {
            var w = PAGE_W, h = PAGE_H, dpi = 300, sharp = sheet;
            var soft = soften(sharp, w, h, null);
            soft = soften(sharp, w, h, beyond(sharp, enlarge(soft, w, h), LAYER_STEPS[0].off, w, h));
            var under = enlarge(soft, w, h);

            function step(s, room) {
                alive(job);
                var how = LAYER_STEPS[s], bits = how.bits;
                if (how.dpi !== dpi) {
                    dpi = how.dpi;
                    var whole = canvasOf(new ImageData(sheet, PAGE_W, PAGE_H)), less = draw(whole, dpi);
                    w = less.width;
                    h = less.height;
                    sharp = pixels(less).data;
                    under = enlarge(soft, w, h);
                    release(whole);
                    release(less);
                }
                /* Round each patch goes a rim of the soft sheet's own colour, fading out.
                   Viewers place the two layers up to half a pixel apart and blend a
                   patch's last pixel with the empty one beside it, which is black: a
                   patch that stopped dead showed as dashes and a hairline round it. */
                var core = beyond(sharp, under, how.off, w, h);
                var near = nearby(core, w, h, 1), far = nearby(near, w, h, 1);
                var out = new ImageData(w, h), d = out.data;
                for (var p = 0, o = 0; p < far.length; p++, o += 4) {
                    if (!far[p]) { continue; }
                    for (var k = o; k < o + 3; k++) {
                        d[k] = core[p] ? rounded(sharp[k], bits) : rounded(under[k], 0xF8);
                    }
                    d[o + 3] = core[p] ? 255 : near[p] ? RIM[0] : RIM[1];
                }
                if (s + 1 === LAYER_STEPS.length) { return out; }
                return packed(out).then(function (bytes) { return bytes <= room ? out : step(s + 1, room); });
            }

            return packed(soft).then(function (bytes) {
                return step(0, LAYERS_BYTES - bytes);
            }).then(function (detail) { return Promise.all([savePng(soft), savePng(detail)]); });
        });
    }

    /*
     * One certificate's go at it. A step that hangs or drags is given up from outside
     * (giveUp), and whatever is still running stops at its next alive(): left to itself it
     * would hold its plates in memory, and go on drawing, beside the next certificate.
     */
    function alive(job) { if (job.dead) { throw new Error('given up'); } }

    function giveUp(job) {
        job.dead = true;
        if (job.drop) { job.drop(); }
        if (job.making && flats[job.key] === job.making) { delete flats[job.key]; }
    }

    function flatFor(paper, job) {
        var key = job.key;
        if (!flats[key]) {
            var making = flats[key] = documentFor(paper).then(function (doc) {
                return picture(doc, chromium ? jpeg : layers, job);
            }).then(function (blobs) {
                alive(job);
                job.making = null;     // finished: good for every other certificate like it
                return blobs.map(function (blob) { return URL.createObjectURL(blob); });
            });
            job.making = making;
            making.catch(function () { if (flats[key] === making) { delete flats[key]; } });
        }
        return flats[key];
    }

    function restore(paper) {
        if (paper.scFlatKey === undefined) { return; }
        delete paper.scFlatKey;
        paper.removeAttribute('data-sc-flat');
        paper.querySelectorAll('.sc-flat').forEach(function (n) { n.remove(); });
    }

    function flatten(paper, job) {
        var key = job.key = keyOf(paper);
        if (paper.scFlatKey === key) { return Promise.resolve(); }
        return flatFor(paper, job).then(function (urls) {
            return Promise.all(urls.map(function (url) {
                /* Loaded, not decode()d: that unpacks it, 32 MB a sheet, and only the
                   printer will ever want it (scrollery.css). */
                return new Promise(function (resolve, reject) {
                    var img = new Image();
                    img.className = 'sc-flat';
                    img.alt = '';
                    img.onload = function () { resolve(img); };
                    img.onerror = reject;
                    img.src = url;
                });
            }));
        }).then(function (imgs) {
            alive(job);
            /* The page moved on while this was being drawn; the next pass redoes it. */
            if (keyOf(paper) !== key) { again = true; return; }
            restore(paper);
            /* Inside the certificate, first: arms among the lettering are blended
               onto whatever is beneath them in that same box. */
            var template = paper.querySelector('.award-template');
            if (!template) { return; }
            template.prepend.apply(template, imgs);
            paper.scFlatKey = key;
            paper.setAttribute('data-sc-flat', '1');
        });
    }

    /* Pictures among the lettering (flank arms, seals, the stamp, jovious's ribbons, an
       uploaded signature) stay where they are, but each would be stored at full size, and
       a member's upload can be thousands of pixels across for a box an inch wide. */
    var loose = {};      // picture + drawn size -> Promise<srcset>, shared by every page

    function looseNeed(img, w, h) {
        return Math.max(img.offsetWidth / w, img.offsetHeight / h) * LOOSE_DPI / 300;
    }

    /* Was shrunk for a smaller box than it has now. */
    function outgrown(img) {
        var was = img.scLoose;
        return !!was && img.srcset === was.srcset && looseNeed(img, was.w, was.h) > was.k * 1.05;
    }

    function unshrink(img) {
        img.src = img.scLoose.url;
        img.removeAttribute('srcset');
        delete img.scLoose;
    }

    /* A new hand or heading moves the lines, and a signature is refitted to the room it
       is left. One that grew goes back to the original at once, and is shrunk afresh. */
    var watcher = window.ResizeObserver ? new ResizeObserver(function (entries) {
        var any = false;
        entries.forEach(function (e) {
            if (!e.target.isConnected) { watcher.unobserve(e.target); return; }
            if (outgrown(e.target)) { unshrink(e.target); any = true; }
        });
        if (any) { prepare(); }
    }) : null;

    function shrinkLoose(img) {
        if (outgrown(img)) { unshrink(img); }
        if (!img.srcset && img.src && !img.complete) {
            return img.decode().then(function () { return shrinkLoose(img); });
        }
        var url = img.currentSrc || img.src;
        if (img.srcset || !url || /\.svg([?#]|$)|^data:image\/svg/i.test(url)
            || !img.naturalWidth || !img.offsetWidth) { return Promise.resolve(); }
        var full = { url: url, w: img.naturalWidth, h: img.naturalHeight };
        var k = looseNeed(img, full.w, full.h);
        if (k > 0.8) { return Promise.resolve(); }

        var w = Math.max(1, Math.round(img.naturalWidth * k)), h = Math.max(1, Math.round(img.naturalHeight * k));
        var key = w + 'x' + h + '|' + url;
        if (!loose[key]) {
            var canvas = document.createElement('canvas');
            canvas.width = w;
            canvas.height = h;
            var g = canvas.getContext('2d', { willReadFrequently: true });
            g.imageSmoothingQuality = 'high';
            g.drawImage(img, 0, 0, w, h);
            var px = g.getImageData(0, 0, w, h).data, opaque = true;
            for (var i = 3; i < px.length && opaque; i += 4) { opaque = px[i] === 255; }
            loose[key] = encode(canvas, opaque ? 'image/jpeg' : 'image/png', 0.85).then(function (blob) {
                release(canvas);
                var small = URL.createObjectURL(blob), probe = new Image();
                probe.src = small;
                /* The density says how big the picture was, so one that is laid out at
                   its own size keeps it. */
                return probe.decode().then(function () { return small + ' ' + k.toFixed(5) + 'x'; });
            });
            loose[key].catch(function () { delete loose[key]; });
        }
        return loose[key].then(function (srcset) {
            /* A signature replaced meanwhile is a new picture; leave it to the next pass. */
            if (img.srcset || (img.currentSrc || img.src) !== url) { return; }
            /* src has to go: beside a srcset it counts as the 1x picture and wins. */
            img.srcset = srcset;
            img.removeAttribute('src');
            full.k = k;
            full.srcset = img.srcset;
            img.scLoose = full;
            if (watcher) { watcher.observe(img); }
        });
    }

    function within(promise, ms) {
        return new Promise(function (resolve, reject) {
            var t = setTimeout(function () { reject(new Error('timed out')); }, ms);
            promise.then(function (v) { clearTimeout(t); resolve(v); }, function (e) { clearTimeout(t); reject(e); });
        });
    }

    /* One at a time: the point is to use less memory, so never two pages' plates at once. */
    function pass() {
        var list = papers(), done = 0;
        again = false;
        return list.reduce(function (chain, paper) {
            return chain.then(function () {
                if (failures >= MAX_FAILURES) { return; }
                var job = { dead: false };
                return within(flatten(paper, job), EACH_MS).then(function () { failures = 0; }, function () {
                    giveUp(job);
                    failures++;
                    restore(paper);
                });
            }).then(function () {
                return Promise.all(Array.prototype.map.call(paper.querySelectorAll('.Award img'), function (img) {
                    /* Inside a then(): a picture the canvas may not read throws at once. */
                    return within(Promise.resolve(img).then(shrinkLoose), LOOSE_MS)
                        .catch(function () { /* drawn as it was */ });
                }));
            }).then(function () {
                done++;
                listeners.forEach(function (fn) { fn(done, list.length); });
            });
        }, Promise.resolve()).then(function () {
            return again && failures < MAX_FAILURES ? pass() : undefined;
        });
    }

    /* Before autofit's first pass no box has its real size. It waits for the fonts, so not
       for ever: past this the page prints as it stands anyway. */
    var fit = window.ScrolleryAutofit;
    var laidOut = within(Promise.resolve(fit && fit.ready), FIT_MS).catch(function () {});

    function prepare(onProgress) {
        if (!supported || failures >= MAX_FAILURES) { return Promise.resolve(); }
        if (onProgress) { listeners.push(onProgress); }
        if (running) { again = true; return running; }
        running = laidOut.then(pass).catch(function () { /* the plates are still there */ }).then(function () {
            running = null;
            listeners = [];
            sources = {};
        });
        return running;
    }

    /* A certificate whose artwork changed since it was flattened goes back to its plates. */
    function dropStale() {
        papers().forEach(function (paper) {
            if (paper.scFlatKey !== undefined && paper.scFlatKey !== keyOf(paper)) { restore(paper); }
        });
    }

    window.ScrolleryPrintArt = { supported: supported, prepare: prepare };
    if (!supported) { return; }

    /* Ctrl+P prints whatever is ready: flattened pages light, the rest as plates. */
    window.addEventListener('beforeprint', dropStale);

    /* Started as soon as the page has settled, so a click on Print seldom waits. */
    prepare();

    /* Plain paper changes every ground on the page. */
    new MutationObserver(function () { dropStale(); prepare(); })
        .observe(body, { attributes: true, attributeFilter: ['data-scroll-plain'] });
}());
