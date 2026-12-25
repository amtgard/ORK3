/*
 * IMP upload page (Imp_upload.tpl).
 *
 * Pick or drop a photo; if it is over 5 MB or has a long edge over 4000px it
 * is redrawn on a canvas (long edge <= 4000px) and re-encoded as JPEG, stepping
 * through ImpCore.downsizePlan(attempt) until it fits. A click, tap or arrow
 * key on the preview sets the focal point. The submit button stays enabled
 * (a disabled button leaves the tab order); a line under it lists what is
 * still needed, and submitting early says so and focuses the first missing
 * control. Once the photo, title, photographer, credit choice and all four
 * statements are in, the form posts multipart to ImpAjax/upload and goes to
 * the library with the new photo's panel open.
 *
 * The optional Press Use checkbox (#imp-press-use) is sent as PressUse; a
 * press_error in the reply (the photo is uploaded either way) is shown with a
 * link to the photo instead of the automatic redirect.
 *
 * Reads window.ImpConfig {uir, csrf, scope, persona, libraryUrl, attestKeys}.
 */
(function () {
    'use strict';

    var C = window.ImpConfig;
    var form = document.getElementById('imp-upload-form');
    if (!C || !form || !window.ImpApi || !window.ImpCore || !window.ImpTags) return;
    var Api = window.ImpApi;
    var Core = window.ImpCore;
    Api.configure(C);

    var MAX_BYTES = 5 * 1024 * 1024;   // ImpMedia::MAX_BYTES
    var MAX_EDGE = 4000;               // ImpMedia::MAX_EDGE
    var MAX_ATTEMPTS = 40;
    var TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    function $(id) { return document.getElementById(id); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function mb(bytes) { return (bytes / 1048576).toFixed(1) + ' MB'; }
    function say(el, icon, text) {
        if (!el) return;
        if (text) {
            el.innerHTML = '<i class="fas ' + icon + '" aria-hidden="true"></i><span>' + esc(text) + '</span>';
            el.hidden = false;
        } else {
            el.innerHTML = '';
            el.hidden = true;
        }
    }

    var els = {
        file: $('imp-file'),
        drop: $('imp-drop'),
        wrap: $('imp-preview-wrap'),
        preview: $('imp-preview'),
        img: $('imp-preview-img'),
        focal: $('imp-focal'),
        readout: $('imp-focal-readout'),
        change: $('imp-change'),
        note: $('imp-file-note'),
        fileError: $('imp-file-error'),
        title: $('imp-title'),
        desc: $('imp-desc'),
        creditField: $('imp-credit-field'),
        credit: $('imp-credit'),
        creditLabel: $('imp-credit-label'),
        creditOpt: $('imp-credit-opt'),
        creditHint: $('imp-credit-hint'),
        submit: $('imp-submit'),
        missing: $('imp-missing'),
        progress: $('imp-progress'),
        submitError: $('imp-submit-error'),
        pressUse: $('imp-press-use')
    };

    var state = {
        blob: null,       // what will upload (the original file, or the downsized JPEG)
        name: '',
        fx: 0.5,
        fy: 0.5,
        preparing: false,
        uploading: false,
        objectUrl: null,
        pickSeq: 0
    };

    var tags = window.ImpTags.attach($('imp-tags'), { allowCreate: true, max: window.ImpTags.MAX_PER_PHOTO });

    // -------------------------------------------------------------------
    // Photo: pick, decode, downsize, preview
    // -------------------------------------------------------------------

    /** An ImageBitmap-like source {width, height, draw(ctx,w,h), close()} for the file. */
    function decode(file) {
        if (typeof window.createImageBitmap === 'function') {
            return window.createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bmp) {
                return {
                    width: bmp.width,
                    height: bmp.height,
                    draw: function (ctx, w, h) { ctx.drawImage(bmp, 0, 0, w, h); },
                    close: function () { if (bmp.close) bmp.close(); }
                };
            }, function () { return decodeWithImg(file); });
        }
        return decodeWithImg(file);
    }

    function decodeWithImg(file) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                resolve({
                    width: img.naturalWidth,
                    height: img.naturalHeight,
                    draw: function (ctx, w, h) { ctx.drawImage(img, 0, 0, w, h); },
                    close: function () { URL.revokeObjectURL(url); }
                });
            };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('decode')); };
            img.src = url;
        });
    }

    function toBlob(canvas, quality) {
        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (b) { if (b) resolve(b); else reject(new Error('encode')); }, 'image/jpeg', quality);
        });
    }

    /** Redraw at a long edge <= MAX_EDGE and step quality, then scale, down until it fits. */
    function shrink(src) {
        var longEdge = Math.max(src.width, src.height);
        var base = Math.min(1, MAX_EDGE / longEdge);
        var canvas = document.createElement('canvas');
        var ctx = canvas.getContext('2d');
        var drawnScale = -1;

        function attempt(n) {
            if (n >= MAX_ATTEMPTS) return Promise.reject(new Error('fit'));
            var plan = Core.downsizePlan(n);
            var s = base * plan.scale;
            if (s !== drawnScale) {
                canvas.width = Math.max(1, Math.round(src.width * s));
                canvas.height = Math.max(1, Math.round(src.height * s));
                // JPEG has no transparency: put PNG/WebP alpha on white, not black.
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = 'high';
                src.draw(ctx, canvas.width, canvas.height);
                drawnScale = s;
            }
            return toBlob(canvas, plan.quality).then(function (blob) {
                return blob.size <= MAX_BYTES ? blob : attempt(n + 1);
            });
        }
        return attempt(0).then(function (blob) {
            canvas.width = canvas.height = 0;   // release the backing store
            return blob;
        });
    }

    function jpgName(name) {
        var base = String(name || 'photo').replace(/\.[^.]+$/, '');
        return (base || 'photo') + '.jpg';
    }

    function prepare(file) {
        return decode(file).then(function (src) {
            var longEdge = Math.max(src.width, src.height);
            if (file.size <= MAX_BYTES && longEdge <= MAX_EDGE) {
                src.close();
                return { blob: file, name: file.name, note: '' };
            }
            return shrink(src).then(function (blob) {
                src.close();
                var note = file.size > MAX_BYTES
                    ? 'We downsized this photo to fit the 5 MB limit (now ' + mb(blob.size) + ').'
                    : 'We downsized this photo to ' + MAX_EDGE + ' pixels on its long edge (now ' + mb(blob.size) + ').';
                return { blob: blob, name: jpgName(file.name), note: note };
            }, function (e) {
                src.close();
                throw e;
            });
        });
    }

    function resetPhoto() {
        state.blob = null;
        state.name = '';
        if (state.objectUrl) { URL.revokeObjectURL(state.objectUrl); state.objectUrl = null; }
        els.img.removeAttribute('src');
        els.wrap.hidden = true;
        els.drop.hidden = false;
    }

    function handle(file) {
        say(els.fileError, '', '');
        say(els.note, '', '');
        if (!file) return;
        if (TYPES.indexOf(file.type) === -1) {
            say(els.fileError, 'fa-circle-exclamation', 'Use a JPEG, PNG or WebP photo.');
            return;
        }
        var mine = ++state.pickSeq;
        resetPhoto();
        state.preparing = true;
        say(els.note, 'fa-spinner', file.size > MAX_BYTES ? 'Making the photo smaller…' : 'Preparing the photo…');
        sync();
        prepare(file).then(function (res) {
            if (mine !== state.pickSeq) return;
            state.blob = res.blob;
            state.name = res.name;
            state.fx = 0.5;
            state.fy = 0.5;
            state.objectUrl = URL.createObjectURL(res.blob);
            els.img.src = state.objectUrl;
            els.drop.hidden = true;
            els.wrap.hidden = false;
            drawFocal();
            say(els.note, 'fa-circle-info', res.note);
        }, function () {
            if (mine !== state.pickSeq) return;
            say(els.note, '', '');
            say(els.fileError, 'fa-circle-exclamation', "We couldn't read this photo. Try a different file.");
        }).then(function () {
            if (mine !== state.pickSeq) return;
            state.preparing = false;
            sync();
        });
    }

    els.file.addEventListener('change', function () {
        handle(els.file.files && els.file.files[0]);
        els.file.value = '';   // picking the same file again still fires change
    });
    els.change.addEventListener('click', function () { els.file.click(); });

    ['dragenter', 'dragover'].forEach(function (t) {
        els.drop.addEventListener(t, function (e) { e.preventDefault(); els.drop.classList.add('is-over'); });
    });
    ['dragleave', 'dragend'].forEach(function (t) {
        els.drop.addEventListener(t, function () { els.drop.classList.remove('is-over'); });
    });
    els.drop.addEventListener('drop', function (e) {
        e.preventDefault();
        els.drop.classList.remove('is-over');
        handle(e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0]);
    });
    // A photo dropped just beside the zone shouldn't navigate away from the form.
    function carriesFiles(e) {
        var t = e.dataTransfer && e.dataTransfer.types;
        return !!t && Array.prototype.indexOf.call(t, 'Files') !== -1;
    }
    window.addEventListener('dragover', function (e) { if (carriesFiles(e)) e.preventDefault(); });
    window.addEventListener('drop', function (e) { if (carriesFiles(e)) e.preventDefault(); });

    // ---- focal point ----
    function drawFocal() {
        els.focal.style.left = (state.fx * 100) + '%';
        els.focal.style.top = (state.fy * 100) + '%';
        els.readout.textContent = 'Focal point ' + Math.round(state.fx * 100) + '% across, ' + Math.round(state.fy * 100) + '% down.';
    }
    function clamp01(v) { return v < 0 ? 0 : (v > 1 ? 1 : v); }

    els.preview.addEventListener('click', function (e) {
        var r = els.img.getBoundingClientRect();
        if (!r.width || !r.height) return;
        state.fx = clamp01((e.clientX - r.left) / r.width);
        state.fy = clamp01((e.clientY - r.top) / r.height);
        drawFocal();
    });
    els.preview.addEventListener('keydown', function (e) {
        var step = e.shiftKey ? 0.1 : 0.02;
        var dx = 0, dy = 0;
        if (e.key === 'ArrowLeft') dx = -step;
        else if (e.key === 'ArrowRight') dx = step;
        else if (e.key === 'ArrowUp') dy = -step;
        else if (e.key === 'ArrowDown') dy = step;
        else return;
        e.preventDefault();
        state.fx = clamp01(state.fx + dx);
        state.fy = clamp01(state.fy + dy);
        drawFocal();
    });

    // -------------------------------------------------------------------
    // Photographer and credit
    // -------------------------------------------------------------------

    function radio(name) {
        var r = form.querySelector('input[name="' + name + '"]:checked');
        return r ? r.value : '';
    }

    function creditHint() {
        var v = els.credit.value.trim();
        if (v) {
            els.creditHint.textContent = 'Posts show it as “Photo: ' + v + '”.';
        } else if (radio('imp-who') === '1') {
            // The server fills a blank credit from the uploader's ORK persona: say so before they submit.
            els.creditHint.textContent = C.persona
                ? 'Left blank, posts show your ORK persona: “Photo: ' + C.persona + '”. Type another name or handle to use that instead.'
                : 'Left blank, posts show the name on your ORK account. Type a name or handle to use that instead.';
        } else {
            els.creditHint.textContent = '';
        }
    }

    function onWho() {
        var who = radio('imp-who');
        if (!who) return;
        els.creditField.hidden = false;
        if (who === '1') {
            els.creditLabel.textContent = 'Credit';
            els.creditOpt.textContent = '(optional)';
            els.credit.required = false;
            els.credit.placeholder = C.persona || 'Your name or social handle';
            if (!els.credit.value.trim()) els.credit.value = C.persona || '';
        } else {
            els.creditLabel.textContent = "Photographer's name or handle";
            els.creditOpt.textContent = '(required)';
            els.credit.required = true;
            els.credit.placeholder = 'For example, their persona or @handle';
            if (els.credit.value.trim() === (C.persona || '')) els.credit.value = '';
        }
        creditHint();
    }

    form.querySelectorAll('input[name="imp-who"]').forEach(function (r) { r.addEventListener('change', onWho); });
    els.credit.addEventListener('input', creditHint);

    // -------------------------------------------------------------------
    // Required fields -> submit button
    // -------------------------------------------------------------------

    function attestBoxes() { return form.querySelectorAll('input[name="imp-attest"]'); }

    /** What is still needed, in form order, as labels (see firstMissing for the control). */
    function missing() {
        return missingItems().map(function (m) { return m.label; });
    }

    function missingItems() {
        var out = [];
        if (!state.blob) {
            out.push({ label: state.preparing ? 'the photo to finish preparing' : 'a photo', el: state.preparing ? null : els.file });
        }
        if (!els.title.value.trim()) out.push({ label: 'a title', el: els.title });
        var who = radio('imp-who');
        if (!who) out.push({ label: 'who took it', el: form.querySelector('input[name="imp-who"]') });
        else if (who === '0' && !els.credit.value.trim()) out.push({ label: "the photographer's name", el: els.credit });
        if (!radio('imp-creq')) out.push({ label: 'the credit choice', el: form.querySelector('input[name="imp-creq"]') });
        var open = [];
        attestBoxes().forEach(function (b) { if (!b.checked) open.push(b); });
        if (open.length) out.push({ label: open.length === 1 ? '1 statement to confirm' : open.length + ' statements to confirm', el: open[0] });
        return out;
    }

    function listText(items) {
        if (items.length < 2) return items.join('');
        return items.slice(0, -1).join(', ') + ' and ' + items[items.length - 1];
    }

    function sync() {
        if (state.uploading) return;
        var m = missing();
        els.submit.disabled = false;
        els.submit.setAttribute('aria-disabled', m.length ? 'true' : 'false');
        els.missing.textContent = m.length ? 'Still needed: ' + listText(m) + '.' : '';
        // The early-submit message goes once everything is in.
        if (!m.length && els.submitError.getAttribute('data-kind') === 'missing') {
            say(els.submitError, '', '');
            els.submitError.removeAttribute('data-kind');
        }
    }

    form.addEventListener('input', sync);
    form.addEventListener('change', sync);

    // -------------------------------------------------------------------
    // Submit
    // -------------------------------------------------------------------

    function setProgress(f) {
        els.progress.hidden = false;
        els.progress.firstElementChild.style.width = Math.round(f * 100) + '%';
        // Screen readers hear it in 10% steps, not every byte event.
        var step = Math.min(100, Math.floor(f * 10) * 10);
        if (els.progress.getAttribute('aria-valuenow') !== String(step)) {
            els.progress.setAttribute('aria-valuenow', String(step));
            els.progress.setAttribute('aria-valuetext', f < 1 ? step + '% uploaded' : 'Saving');
        }
        els.submit.innerHTML = f < 1
            ? '<i class="fas fa-spinner" aria-hidden="true"></i>Uploading ' + Math.round(f * 100) + '%'
            : '<i class="fas fa-spinner" aria-hidden="true"></i>Saving…';
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (state.uploading) return;
        var need = missingItems();
        if (need.length) {
            sync();
            say(els.submitError, 'fa-circle-exclamation', 'Before uploading, add ' + listText(need.map(function (m) { return m.label; })) + '.');
            els.submitError.setAttribute('data-kind', 'missing');
            // The file input sits inside the drop zone, which shows the focus ring.
            if (need[0].el) need[0].el.focus();
            return;
        }
        say(els.submitError, '', '');
        els.submitError.removeAttribute('data-kind');
        var attest = {};
        (C.attestKeys || []).forEach(function (k) { attest[k] = false; });
        attestBoxes().forEach(function (b) { attest[b.value] = b.checked; });

        var fd = new FormData();
        fd.append('photo', state.blob, state.name);
        Api.appendAll(fd, {
            scope: C.scope,
            Title: els.title.value.trim(),
            Description: els.desc.value,
            Tags: tags.get(),
            CreditRequired: radio('imp-creq'),
            PhotographerIsUploader: radio('imp-who'),
            PhotographerCredit: els.credit.value.trim(),
            Attest: attest,
            FocalX: state.fx.toFixed(4),
            FocalY: state.fy.toFixed(4),
            // Optional Press Use (presskit-design §8.6): '1' or '0', never an attestation.
            PressUse: !!(els.pressUse && els.pressUse.checked)
        });

        state.uploading = true;
        els.submit.disabled = true;
        els.missing.textContent = '';
        setProgress(0);
        Api.upload('upload', fd, setProgress).then(function (d) {
            els.submit.innerHTML = '<i class="fas fa-circle-check" aria-hidden="true"></i>Uploaded';
            var photoUrl = C.libraryUrl + '&photo=' + encodeURIComponent(d.photo_id);
            if (d.press_error) {
                // The photo is in; only the optional Press Use failed. Say so before leaving.
                els.progress.hidden = true;
                els.submitError.innerHTML = '<i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>'
                    + esc('Your photo was uploaded, but press use was not saved: ' + d.press_error
                        + ' You can allow press use from the photo later.')
                    + ' <a class="imp-link" href="' + esc(photoUrl) + '">Open the photo</a></span>';
                els.submitError.hidden = false;
                return;
            }
            window.location.href = photoUrl;
        }, function (err) {
            state.uploading = false;
            els.progress.hidden = true;
            els.submit.innerHTML = '<i class="fas fa-upload" aria-hidden="true"></i>Upload photo';
            say(els.submitError, 'fa-circle-exclamation', err.message);
            sync();
        });
    });

    window.addEventListener('pagehide', function () {
        if (state.objectUrl) URL.revokeObjectURL(state.objectUrl);
    });

    sync();
})();
