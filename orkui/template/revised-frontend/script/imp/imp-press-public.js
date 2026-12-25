/*
 * imp-press-public.js: the Press Kit's public pages (presskit-design §8.3):
 * the press page (ImpPress_kit.tpl), the read page (ImpPress_read.tpl) and
 * Players downloads (ImpPress_downloads.tpl). A plain script: no ImpApi, no
 * CSRF, nothing sent anywhere but GETs of the page's own files.
 *
 *  - [data-impp-copy="#id"] copies the text of the hidden <textarea> it names
 *    (server-rendered plain text) with navigator.clipboard, falling back to a
 *    selected temporary textarea; the label reads "Copied" for 2 s and the
 *    #impp-status live region announces it.
 *  - [data-impp-credit-src] ("With credit on the image", Ruling R26): fetch
 *    the full-size (hires) file, decode it at no more than 16 megapixels
 *    (createImageBitmap with resizeWidth when the master is larger: the bound
 *    iOS canvases hold), draw ImpPressCore.creditOverlay (fitted with
 *    ImpCore.fitCredit) in Open Sans 600, save as JPEG 0.92 under the
 *    full-size file's name with "-credited" before ".jpg".
 *  - #impp-brand-sheet / #impp-brand-logos: ImpBrandKit.sheetPdf /
 *    logoZip of window.ImpPressBrand with includeInternal: false (the sheet
 *    takes window.ImpPressBrandQr).
 *  - #impp-downloads becomes a DataTable when jQuery DataTables is loaded.
 */
(function (root) {
    'use strict';

    var doc = root.document;
    if (!doc || root.ImpPressPublicReady) return;
    root.ImpPressPublicReady = true;

    var MAX_PIXELS = 16777216;   // 4096 x 4096: what iOS canvases hold
    var JPEG_Q = 0.92;
    var CREDIT_FONT = '"Open Sans", Helvetica, Arial, sans-serif';

    function status(text) {
        var el = doc.getElementById('impp-status');
        if (!el) return;
        el.textContent = '';
        setTimeout(function () { el.textContent = text; }, 30);
    }

    function inlineError(near, text) {
        var box = near && near.parentNode;
        if (!box) return;
        var err = box.querySelector('.impp-error');
        if (!err) {
            err = doc.createElement('p');
            err.className = 'impp-error';
            err.setAttribute('role', 'alert');
            box.appendChild(err);
        }
        err.textContent = text;
    }

    function clearError(near) {
        var err = near && near.parentNode ? near.parentNode.querySelector('.impp-error') : null;
        if (err) err.parentNode.removeChild(err);
    }

    function labelOf(btn) {
        return btn.querySelector('span') || btn;
    }

    function saveBlob(blob, name) {
        var url = root.URL.createObjectURL(blob);
        var a = doc.createElement('a');
        a.href = url;
        a.download = name;
        a.className = 'rp-sr-only';
        doc.body.appendChild(a);
        a.click();
        doc.body.removeChild(a);
        setTimeout(function () { root.URL.revokeObjectURL(url); }, 30000);
    }

    function busy(btn, on) {
        btn.disabled = !!on;
        if (on) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }

    // ---- Copy text --------------------------------------------------------

    function copyText(text) {
        if (root.navigator && root.navigator.clipboard && typeof root.navigator.clipboard.writeText === 'function' && root.isSecureContext !== false) {
            return root.navigator.clipboard.writeText(text).catch(function () { return legacyCopy(text); });
        }
        return legacyCopy(text);
    }

    function legacyCopy(text) {
        return new Promise(function (resolve, reject) {
            var ta = doc.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.position = 'fixed';
            ta.style.top = '-1000px';
            ta.style.opacity = '0';
            doc.body.appendChild(ta);
            ta.select();
            var ok = false;
            try { ok = doc.execCommand('copy'); } catch (e) { ok = false; }
            doc.body.removeChild(ta);
            if (ok) resolve(); else reject(new Error('copy'));
        });
    }

    function wireCopy(btn) {
        btn.addEventListener('click', function () {
            var src = null;
            try { src = doc.querySelector(btn.getAttribute('data-impp-copy') || ''); } catch (e) { src = null; }
            if (!src) return;
            var text = 'value' in src ? src.value : src.textContent;
            var label = labelOf(btn);
            var was = btn.getAttribute('data-impp-label') || label.textContent;
            btn.setAttribute('data-impp-label', was);
            copyText(String(text || '')).then(function () {
                label.textContent = 'Copied';
                status('Copied to the clipboard.');
                setTimeout(function () { label.textContent = was; }, 2000);
            }, function () {
                status('Copying didn’t work here. Select the text and copy it yourself.');
            });
        });
    }

    // ---- With credit on the image -----------------------------------------

    function intAttr(el, name) {
        var n = parseInt(el.getAttribute(name) || '', 10);
        return n > 0 ? n : 0;
    }

    function fileNameFrom(res, fallback) {
        var cd = res.headers && res.headers.get ? (res.headers.get('Content-Disposition') || '') : '';
        var m = /filename="([^"]+)"/i.exec(cd) || /filename=([^;]+)/i.exec(cd);
        var name = m ? m[1].trim() : '';
        if (!name) return fallback;
        return name.replace(/\.[A-Za-z0-9]{1,5}$/, '') + '-credited.jpg';
    }

    // A decoded image no larger than MAX_PIXELS: {img, w, h}.
    function decode(blob, outW, outH, fullW) {
        var wantResize = outW > 0 && fullW > 0 && outW < fullW;
        if (typeof root.createImageBitmap === 'function') {
            var opts = wantResize ? { resizeWidth: outW, resizeHeight: outH, resizeQuality: 'high' } : undefined;
            return (opts ? root.createImageBitmap(blob, opts) : root.createImageBitmap(blob)).then(function (bmp) {
                return { img: bmp, w: bmp.width, h: bmp.height };
            });
        }
        return new Promise(function (resolve, reject) {
            var url = root.URL.createObjectURL(blob);
            var im = new root.Image();
            im.onload = function () {
                root.URL.revokeObjectURL(url);
                resolve({ img: im, w: im.naturalWidth, h: im.naturalHeight });
            };
            im.onerror = function () {
                root.URL.revokeObjectURL(url);
                reject(new Error('decode'));
            };
            im.src = url;
        });
    }

    function fitPixels(w, h) {
        if (!(w > 0) || !(h > 0) || w * h <= MAX_PIXELS) return { w: w, h: h };
        var s = Math.sqrt(MAX_PIXELS / (w * h));
        return { w: Math.max(1, Math.floor(w * s)), h: Math.max(1, Math.floor(h * s)) };
    }

    function creditedJpeg(decoded, credit) {
        var P = root.ImpPressCore, C = root.ImpCore;
        if (!P || !C || typeof P.creditOverlay !== 'function' || typeof C.fitCredit !== 'function') {
            return Promise.reject(new Error('libs'));
        }
        var size = fitPixels(decoded.w, decoded.h);
        var canvas = doc.createElement('canvas');
        canvas.width = size.w;
        canvas.height = size.h;
        var ctx = canvas.getContext('2d');
        if (!ctx) return Promise.reject(new Error('canvas'));
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(decoded.img, 0, 0, size.w, size.h);
        if (decoded.img && typeof decoded.img.close === 'function') decoded.img.close();

        var measure = function (text, px) {
            ctx.font = '600 ' + px + 'px ' + CREDIT_FONT;
            return ctx.measureText(String(text)).width;
        };
        var o = P.creditOverlay(size.w, size.h, credit, measure, C.fitCredit);
        ctx.fillStyle = o.plateFill;
        ctx.fillRect(o.plate.x, o.plate.y, o.plate.w, o.plate.h);
        ctx.fillStyle = o.textFill;
        ctx.font = '600 ' + o.px + 'px ' + CREDIT_FONT;
        ctx.textAlign = 'right';
        ctx.textBaseline = 'alphabetic';
        for (var i = 0; i < o.lines.length; i++) {
            ctx.fillText(o.lines[i], o.x, o.y + 0.92 * o.px + i * o.lineH);
        }
        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (b) {
                canvas.width = 1;   // let the big backing store go
                canvas.height = 1;
                if (b) resolve(b); else reject(new Error('encode'));
            }, 'image/jpeg', JPEG_Q);
        });
    }

    function fontReady() {
        var f = doc.fonts;
        if (!f || typeof f.load !== 'function') return Promise.resolve();
        return f.load('600 40px ' + CREDIT_FONT).then(function () {}, function () {});
    }

    function wireCredit(btn) {
        btn.addEventListener('click', function () {
            if (btn.getAttribute('aria-busy') === 'true') return;
            var src = btn.getAttribute('data-impp-credit-src') || '';
            var credit = btn.getAttribute('data-impp-credit') || '';
            if (!src || !credit) return;
            var outW = intAttr(btn, 'data-impp-out-w');
            var outH = intAttr(btn, 'data-impp-out-h');
            var fullW = intAttr(btn, 'data-impp-full-w');
            var P = root.ImpPressCore;
            var fallback = (P && typeof P.slug === 'function' ? P.slug(btn.getAttribute('data-impp-name') || 'photo') : 'photo') + '-credited.jpg';
            var name = fallback;
            busy(btn, true);
            clearError(btn);
            status('Making the credited copy…');
            fontReady().then(function () {
                return root.fetch(src, { credentials: 'same-origin' });
            }).then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                name = fileNameFrom(res, fallback);
                return res.blob();
            }).then(function (blob) {
                return decode(blob, outW, outH, fullW);
            }).then(function (decoded) {
                return creditedJpeg(decoded, credit);
            }).then(function (jpeg) {
                saveBlob(jpeg, name);
                status('Downloaded ' + name + '.');
                busy(btn, false);
            }).catch(function () {
                busy(btn, false);
                var msg = 'The credited copy couldn’t be made on this device. Download the full-size file and print the credit with it: ' + credit;
                inlineError(btn, msg);
                status(msg);
            });
        });
    }

    // ---- Brand sheet and logo pack ----------------------------------------

    function wireBrand(btn, kind) {
        btn.addEventListener('click', function () {
            if (btn.getAttribute('aria-busy') === 'true') return;
            var K = root.ImpBrandKit;
            var brand = root.ImpPressBrand;
            var fn = K && (kind === 'sheet' ? K.sheetPdf : K.logoZip);
            if (!brand || typeof fn !== 'function') {
                inlineError(btn, 'Downloads aren’t ready. Reload the page and try again.');
                return;
            }
            var kit = doc.getElementById('impp-kit');
            var opts = kind === 'sheet'
                ? { includeInternal: false, qr: root.ImpPressBrandQr || null, fontsUrl: kit ? kit.getAttribute('data-impp-fonts') || undefined : undefined }
                : { includeInternal: false };
            var names = typeof K.fileNames === 'function' ? K.fileNames(brand) : { sheet: 'brand-sheet.pdf', logos: 'logos.zip' };
            var name = kind === 'sheet' ? names.sheet : names.logos;
            busy(btn, true);
            clearError(btn);
            status(kind === 'sheet' ? 'Making the brand sheet…' : 'Gathering the logos…');
            Promise.resolve().then(function () { return fn.call(K, brand, opts); }).then(function (bytes) {
                saveBlob(new root.Blob([bytes], { type: kind === 'sheet' ? 'application/pdf' : 'application/zip' }), name);
                status('Downloaded ' + name + '.');
                busy(btn, false);
            }, function () {
                busy(btn, false);
                var msg = kind === 'sheet' ? 'The brand sheet couldn’t be made. Please try again.' : 'The logos couldn’t be gathered. Please try again.';
                inlineError(btn, msg);
                status(msg);
            });
        });
    }

    // ---- Players downloads table ------------------------------------------

    function wireTable() {
        var table = doc.getElementById('impp-downloads');
        var $ = root.jQuery;
        if (!table || !$ || !$.fn || typeof $.fn.DataTable !== 'function') return;
        // Ten files or fewer: the table alone, no length menu, filter, count
        // or pager. More: the filter and pager come back.
        var many = !!(table.tBodies[0] && table.tBodies[0].rows.length > 10);
        $(table).DataTable({
            order: [[2, 'desc']],
            dom: many ? 'frtip' : 't',
            paging: many,
            info: many,
            searching: many,
            pageLength: 25,
            autoWidth: false,
            columnDefs: [{ targets: 'impp-dl-act', orderable: false, searchable: false }],
            language: { emptyTable: 'Nothing to download yet.', search: '', searchPlaceholder: 'Filter\u2026' }
        });
    }

    function init() {
        Array.prototype.forEach.call(doc.querySelectorAll('[data-impp-copy]'), wireCopy);
        Array.prototype.forEach.call(doc.querySelectorAll('[data-impp-credit-src]'), wireCredit);
        var sheet = doc.getElementById('impp-brand-sheet');
        if (sheet) wireBrand(sheet, 'sheet');
        var logos = doc.getElementById('impp-brand-logos');
        if (logos) wireBrand(logos, 'logos');
        wireTable();
    }

    if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', init);
    else init();
})(typeof window !== 'undefined' ? window : this);
