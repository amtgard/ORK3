/**
 * Scrollery — flatten each certificate's artwork to one JPEG before it is printed.
 *
 * WHY. A certificate is 5 to 13 full-page plates blended over each other. A browser
 * writes every one of them into the PDF (or print spool) separately: a JPEG goes in as
 * the file it is, but a WebP or PNG is unpacked and stored losslessly at its full 300
 * dpi. That came to 1 to 16 MB a page, and the print rasteriser had to blend it all.
 *
 * WHAT. Everything under the lettering is drawn once, by the browser itself (an SVG
 * image holding the same markup and the same stylesheet, so every blend, mask and
 * filter is the engine's own), and saved as one JPEG no bigger than BUDGET_BYTES. That
 * picture stands in for the plates. The lettering is not touched: it stays live vector
 * text on top. Certificates with the same artwork share one picture, and the browser
 * stores a shared picture once however many pages use it.
 *
 * WHEN IT DOES NOT. Trim mode (&trim=1) goes to a print shop that wants the 300 dpi
 * plates and a bleed. Only Chromium (Chrome, Edge, Opera) is on: WebKit refuses to hand
 * back a picture drawn this way, and Firefox has not been checked against it. And
 * anything that fails or takes too long leaves that certificate's plates as they were:
 * a heavier print, never a wrong one.
 *
 * window.ScrolleryPrintArt.prepare(onProgress) -> Promise, never rejects. Safe to call
 * again: a certificate whose artwork has not changed is skipped.
 */
(function () {
    'use strict';

    var PAGE_W = 2550, PAGE_H = 3300;     // the certificate's canvas, 300 px to the inch
    var BUDGET_BYTES = 265000;            // the artwork's share of a 0.3 MB page; the rest is type
    /* Tried in order until one fits. Quality stops at 0.5 and resolution gives way
       instead: below that the colour planes go blotchy, and a woven ground (garber's
       linen) prints with pink patches. The last step is only ever reached by the cloth
       grounds, garber and jovious, and is kept even when it is a little over. */
    var STEPS = [
        { dpi: 175, q: [0.5, 0.6, 0.7, 0.8] },
        { dpi: 150, q: [0.5, 0.6] },
        { dpi: 130, q: [0.5] }
    ];
    var LOOSE_DPI = 150;                  // arms, seals and ribbons drawn among the lettering
    var EACH_MS = 20000;                  // give up on one certificate after this
    var MAX_FAILURES = 2;                 // in a row: this browser cannot do it, stop trying

    var body = document.body;
    var supported = /Chrom(e|ium)\//.test(navigator.userAgent)
        && !document.documentElement.classList.contains('sc-webkit')
        && body.getAttribute('data-scroll-trim') !== '1'
        && !!(window.fetch && window.Promise && window.XMLSerializer && window.FileReader
            && window.URL && window.createImageBitmap && HTMLCanvasElement.prototype.toBlob);

    var flats = {};      // artwork key -> Promise<blob URL>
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

    /* A picture as a data: URL, cut to the pixels the flat can use (k: how many of its
       own it needs). A 300 dpi plate is 34 MB decoded and up to 3 MB
       as a file; cut down it is a fraction of either, and one copy serves every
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
                return k < 0.9 && /^image\/(png|jpeg|webp)/.test(blob.type) ? cutDown(blob, k) : blob;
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
            /* Well above the flat's own JPEG step, which is what limits the result. WebP
               because most plates are transparent, and JPEG cannot be. */
            return encode(canvas, blob.type === 'image/jpeg' ? 'image/jpeg' : 'image/webp', 0.85)
                .then(function (small) { release(canvas); return small; });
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

        return Promise.all(live.map(function (img, i) {
            var cs = getComputedStyle(img);
            var copy = copies[i];
            /* A stylesheet can swap the picture (plain paper, the full-sheet twins). Read
               the one actually drawn, and pin what the stylesheet keyed on the old URL. */
            var swap = /^url\("?(.*?)"?\)/.exec(cs.content || '');
            var url = swap ? swap[1] : (img.currentSrc || img.src);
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
            return inline(url, k * STEPS[0].dpi / 300).then(function (data) { copy.setAttribute('src', data); });
        })).then(function () {
            var root = document.createElement('div');
            Array.prototype.forEach.call(body.attributes, function (a) {
                if (/^(class|data-)/.test(a.name)) { root.setAttribute(a.name, a.value); }
            });
            root.style.cssText = 'margin:0;padding:0;background:none;width:' + PAGE_W + 'px;height:' + PAGE_H + 'px;';
            root.appendChild(art);
            addSharedDefs(root);
            var style = document.createElement('style');
            style.textContent = rulesFor(root);
            root.insertBefore(style, root.firstChild);

            return '<svg xmlns="http://www.w3.org/2000/svg" width="' + PAGE_W + '" height="' + PAGE_H + '"'
                + ' viewBox="0 0 ' + PAGE_W + ' ' + PAGE_H + '"><foreignObject x="0" y="0" width="100%" height="100%">'
                + new XMLSerializer().serializeToString(root) + '</foreignObject></svg>';
        });
    }

    /* data: and not blob: — a canvas is tainted by a <foreignObject> from a blob URL. */
    function picture(svg) {
        var img = new Image();
        img.src = 'data:image/svg+xml;charset=utf-8,' + svg.replace(/[%#\r\n\t]/g, encodeURIComponent);
        return img.decode().then(function () { return img; });
    }

    function encode(canvas, type, q) {
        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (b) { if (b) { resolve(b); } else { reject(new Error('no blob')); } }, type, q);
        });
    }

    function release(canvas) { canvas.width = canvas.height = 0; }

    function shrinkToBudget(img) {
        var best = null;
        function step(s) {
            var canvas = document.createElement('canvas');
            canvas.width  = Math.round(PAGE_W * STEPS[s].dpi / 300);
            canvas.height = Math.round(PAGE_H * STEPS[s].dpi / 300);
            var g = canvas.getContext('2d', { alpha: false, willReadFrequently: true });
            g.fillStyle = '#fff';
            g.fillRect(0, 0, canvas.width, canvas.height);
            g.imageSmoothingQuality = 'high';
            g.drawImage(img, 0, 0, canvas.width, canvas.height);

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
                return fits || s + 1 >= STEPS.length ? best : step(s + 1);
            }, function (e) { release(canvas); throw e; });
        }
        return step(0);
    }

    function flatFor(paper, key) {
        if (!flats[key]) {
            flats[key] = documentFor(paper).then(picture).then(function (img) {
                /* Let go of the picture and the plates inside it before the next one. */
                function drop(v) { img.removeAttribute('src'); return v; }
                return shrinkToBudget(img).then(drop, function (e) { drop(); throw e; });
            })
                .then(function (blob) { return URL.createObjectURL(blob); });
            flats[key].catch(function () { delete flats[key]; });
        }
        return flats[key];
    }

    function restore(paper) {
        if (paper.scFlatKey === undefined) { return; }
        delete paper.scFlatKey;
        paper.removeAttribute('data-sc-flat');
        paper.querySelectorAll('.sc-flat').forEach(function (n) { n.remove(); });
    }

    function flatten(paper) {
        var key = keyOf(paper);
        if (paper.scFlatKey === key) { return Promise.resolve(); }
        return flatFor(paper, key).then(function (url) {
            var img = new Image();
            img.className = 'sc-flat';
            img.alt = '';
            img.src = url;
            return img.decode().then(function () {
                /* The page moved on while this was being drawn; the next pass redoes it. */
                if (keyOf(paper) !== key) { again = true; return; }
                restore(paper);
                /* Inside the certificate, first: arms among the lettering are blended
                   onto whatever is beneath them in that same box. */
                var template = paper.querySelector('.award-template');
                if (!template) { return; }
                template.insertBefore(img, template.firstChild);
                paper.scFlatKey = key;
                paper.setAttribute('data-sc-flat', '1');
            });
        });
    }

    /* Pictures among the lettering (flank arms, seals, the stamp, jovious's ribbons, an
       uploaded signature) stay where they are, but each would be stored at full size, and
       a member's upload can be thousands of pixels across for a box an inch wide. */
    var loose = {};      // picture + drawn size -> Promise<srcset>, shared by every page
    function shrinkLoose(img) {
        var url = img.currentSrc || img.src;
        if (img.srcset || !url || /\.svg([?#]|$)|^data:image\/svg/i.test(url)
            || !img.complete || !img.naturalWidth || !img.offsetWidth) { return Promise.resolve(); }
        var k = Math.max(img.offsetWidth / img.naturalWidth, img.offsetHeight / img.naturalHeight) * LOOSE_DPI / 300;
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
        }
        return loose[key].then(function (srcset) {
            /* A signature replaced meanwhile is a new picture; leave it to the next pass. */
            if ((img.currentSrc || img.src) !== url) { return; }
            /* src has to go: beside a srcset it counts as the 1x picture and wins. */
            img.srcset = srcset;
            img.removeAttribute('src');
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
                return within(flatten(paper), EACH_MS).then(function () { failures = 0; }, function () {
                    failures++;
                    restore(paper);
                });
            }).then(function () {
                return Promise.all(Array.prototype.map.call(paper.querySelectorAll('.Award img'), function (img) {
                    return shrinkLoose(img).catch(function () { /* drawn as it was */ });
                }));
            }).then(function () {
                done++;
                listeners.forEach(function (fn) { fn(done, list.length); });
            });
        }, Promise.resolve()).then(function () {
            return again && failures < MAX_FAILURES ? pass() : undefined;
        });
    }

    function prepare(onProgress) {
        if (!supported || failures >= MAX_FAILURES) { return Promise.resolve(); }
        if (onProgress) { listeners.push(onProgress); }
        if (running) { again = true; return running; }
        running = pass().catch(function () { /* the plates are still there */ }).then(function () {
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
    var fit = window.ScrolleryAutofit;
    Promise.resolve(fit && fit.ready).then(function () { prepare(); });

    /* Plain paper changes every ground on the page. */
    new MutationObserver(function () { dropStale(); prepare(); })
        .observe(body, { attributes: true, attributeFilter: ['data-scroll-plain'] });
}());
