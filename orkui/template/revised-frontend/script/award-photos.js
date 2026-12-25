/* ===========================================================
 * Award photos: ALL of the client code for scroll / award photos.
 *
 * Loaded by revised-frontend/_award_info_modal.tpl before award-info-modal.js, and
 * consumed by that script, revised.js (the recommend modals), the player profile's
 * Recommendations tab and the Recommendations Manager. The base URL, CSRF token and
 * per-item cap come from the modal overlay's data attributes (an anonymous viewer
 * has an empty token, so no upload/delete control is drawn).
 *
 * No jQuery. Image lightbox: award-photo-lightbox.js. Styles: style/award-info.css.
 * The server emits the same thumbnail markup as thumbs() in _rec_photos.tpl.
 * =========================================================== */
(function() {
    if (window.ornAwardPhotos) return;   // guard a double include
    function gid(id) { return document.getElementById(id); }
    var ov = gid('pn-award-info-overlay');
    if (!ov) return;
    var uir = ov.getAttribute('data-uir') || '/orkui/';
    var csrf = ov.getAttribute('data-csrf') || '';
    var rmShell = ov.classList.contains('rm-modal-overlay');
    // nginx caps request bodies near 1 MB, so anything bigger is shrunk first.
    var UPLOAD_LIMIT = 950 * 1024;
    var TYPES = ['image/jpeg', 'image/png'];

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    // The shell's own button: .rm-btn on the Recommendations Manager (which does not
    // load revised.css), .pn-btn everywhere else.
    function btnClass(primary) {
        if (rmShell) return 'rm-btn ' + (primary ? 'rm-btn-primary' : 'rm-btn-ghost');
        return 'pn-btn ' + (primary ? 'pn-btn-primary' : 'pn-btn-secondary');
    }

    // Every user string is esc()'d; URLs come from the server payload but are still
    // attribute-escaped. group ties the thumbnails the lightbox steps through.
    function thumbs(photos, group) {
        if (!photos || !photos.length) return '';
        var h = '<div class="pn-ai-photos">';
        photos.forEach(function(p, i) {
            var cap = p.Caption || '';
            var name = 'Photo ' + (i + 1) + ' of ' + photos.length;
            h += '<figure class="pn-ai-photo">'
                + '<a class="pn-ai-photo-thumb" href="' + esc(p.Url) + '" data-full="' + esc(p.Url) + '" data-caption="' + esc(cap) + '" data-group="' + esc(group) + '"'
                + (cap ? '' : ' aria-label="' + name + '"') + ' target="_blank" rel="noopener">'
                + '<img src="' + esc(p.SmallUrl || p.Url) + '" alt="' + esc(cap || name) + '" loading="lazy"></a>'
                + (csrf && p.ViewerCanDelete
                    ? '<button type="button" class="pn-ai-photo-del" data-photo-id="' + (+p.PhotoId) + '" aria-label="Delete photo" title="Delete photo">&times;</button>' : '')
                + (cap ? '<figcaption class="pn-ai-photo-cap">' + esc(cap) + '</figcaption>' : '')
                + '</figure>';
        });
        return h + '</div>';
    }

    function typeError(file) {
        return TYPES.indexOf(file.type) === -1 ? 'That file is not a JPEG or PNG image. Please choose a JPEG or PNG.' : '';
    }
    // Make a chosen file uploadable. ok(blob) gets the file untouched when it is
    // already small enough; err(message) otherwise.
    function prepare(file, ok, err) {
        var bad = typeError(file);
        if (bad) { err(bad); return; }
        if (file.size <= UPLOAD_LIMIT) { ok(file); return; }
        if (typeof window.resizeImageToLimit !== 'function') { err('That image is too large (limit about 1 MB).'); return; }
        window.resizeImageToLimit(file, UPLOAD_LIMIT, ok, function(m) { err(m || 'Could not resize image.'); });
    }

    function post(action, fields, cb) {
        var fd = new FormData();
        fields.forEach(function(f) { fd.append.apply(fd, f); });
        fetch(uir + 'PlayerAjax/' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } })
            .then(function(r) { return r.json().catch(function() { return null; }); })
            .then(function(d) {
                if (!d || d.status !== 0) { cb((d && d.error) || 'The request failed. Please try again.'); return; }
                cb(null, d);
            }, function() { cb('The request failed. Please check your connection and try again.'); });
    }
    function upload(kind, id, blob, caption, cb) {
        post('award_photo_upload', [
            ['Kind', kind], ['Id', id], ['Caption', (caption || '').substring(0, 140)],
            ['Photo', blob, blob.type === 'image/png' ? 'photo.png' : 'photo.jpg']
        ], cb);
    }
    function remove(id, cb) {
        post('award_photo_delete', [['PhotoId', id]], cb);
    }

    // An inline, announced error at the end of host.
    function showError(host, msg) {
        var el = host.querySelector('.pn-ai-photo-error');
        if (!el) {
            el = document.createElement('p');
            el.className = 'pn-ai-empty pn-ai-error pn-ai-photo-error';
            el.setAttribute('role', 'alert');
            host.appendChild(el);
        }
        el.textContent = msg;
    }
    // The click on a thumbnail's delete button: confirm, delete, then onDone().
    function confirmDelete(btn, onDone) {
        if (!window.confirm('Delete this photo?')) return;
        var host = btn.closest('.pn-ai-photos').parentNode;
        btn.disabled = true;
        remove(btn.getAttribute('data-photo-id'), function(err) {
            if (err) { btn.disabled = false; showError(host, err); return; }
            onDone();
        });
    }

    function focusables(root) {
        return Array.prototype.filter.call(
            root.querySelectorAll('button, input:not([type="file"]), [href]'),
            function(el) { return !el.disabled && el.offsetParent !== null; });
    }
    // Keep Tab inside root (used by the dialog here and by the lightbox).
    function trapTab(e, root) {
        var f = focusables(root);
        e.preventDefault();
        if (!f.length) return;
        var i = f.indexOf(document.activeElement);
        var next = i === -1 ? (e.shiftKey ? f.length - 1 : 0) : (i + (e.shiftKey ? -1 : 1) + f.length) % f.length;
        f[next].focus();
    }

    // ---- Upload dialog ------------------------------------------------------
    var dlg = null;
    function dialog(kind, id, onDone) {
        if (dlg) return;
        var trigger = document.activeElement;
        var overflow = document.body.style.overflow;
        var busy = false, file = null, previewUrl = '';
        var title = '<span id="pn-ai-upload-title">Add photo</span>';
        var body = '<input type="file" accept="image/jpeg,image/png" data-role="file" hidden>'
            + '<div><button type="button" class="' + btnClass(false) + '" data-role="pick"><i class="fas fa-image"></i> Choose photo</button></div>'
            + '<p class="pn-ai-note" data-role="hint">JPEG or PNG. Large images are shrunk automatically.</p>'
            + '<img class="pn-ai-upload-preview" data-role="preview" alt="Selected photo preview" hidden>'
            + '<div class="pn-rec-field"><label for="pn-ai-upload-caption">Caption (optional)</label>'
            + '<input type="text" id="pn-ai-upload-caption" data-role="caption" maxlength="140"' + (rmShell ? ' class="rm-input"' : '') + '></div>'
            + '<p class="pn-ai-empty pn-ai-error" data-role="error" role="alert" hidden></p>';
        var actions = '<button type="button" class="' + btnClass(false) + '" data-role="cancel">Cancel</button>'
            + '<button type="button" class="' + btnClass(true) + '" data-role="upload" disabled>Upload</button>';

        dlg = document.createElement('div');
        dlg.className = (rmShell ? 'rm-modal-overlay' : 'pn-overlay') + ' pn-ai-upload';
        dlg.setAttribute('role', 'dialog');
        dlg.setAttribute('aria-modal', 'true');
        dlg.setAttribute('aria-labelledby', 'pn-ai-upload-title');
        dlg.innerHTML = rmShell
            ? '<div class="rm-modal pn-ai-box"><h2 class="rm-modal-title">' + title + '</h2>'
                + '<div class="rm-ai-body">' + body + '</div><div class="rm-modal-actions">' + actions + '</div></div>'
            : '<div class="pn-modal-box pn-ai-box"><div class="pn-modal-header"><h3 class="pn-modal-title">' + title + '</h3>'
                + '<button type="button" class="pn-modal-close-btn" data-role="cancel" aria-label="Close">&times;</button></div>'
                + '<div class="pn-modal-body">' + body + '</div><div class="pn-modal-footer">' + actions + '</div></div>';
        document.body.appendChild(dlg);

        function role(r) { return dlg.querySelector('[data-role="' + r + '"]'); }
        function error(msg) { var el = role('error'); el.textContent = msg; el.hidden = !msg; }
        function setBusy(on) {
            busy = on;
            Array.prototype.forEach.call(dlg.querySelectorAll('button, input'), function(el) { el.disabled = on; });
            role('upload').disabled = on || !file;
            role('upload').textContent = on ? 'Uploading…' : 'Upload';
        }
        function close() {
            document.removeEventListener('keydown', onKey, true);
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            dlg.remove();
            dlg = null;
            document.body.style.overflow = overflow;
            if (trigger && document.body.contains(trigger)) trigger.focus();
        }
        // Capture phase + stopPropagation: Esc closes only this dialog, not the
        // award modal (or anything else) underneath it.
        function onKey(e) {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); if (!busy) close(); }
            else if (e.key === 'Tab') { e.stopPropagation(); trapTab(e, dlg); }
        }
        document.addEventListener('keydown', onKey, true);
        dlg.addEventListener('click', function(e) {
            if (busy) return;
            if (e.target === dlg || e.target.closest('[data-role="cancel"]')) { close(); return; }
            if (e.target.closest('[data-role="pick"]')) { role('file').click(); return; }
            if (e.target.closest('[data-role="upload"]') && file) {
                setBusy(true);
                error('');
                var fail = function(m) { setBusy(false); error(m); role('upload').focus(); };
                prepare(file, function(blob) {
                    upload(kind, id, blob, role('caption').value.trim(), function(err) {
                        if (err) { fail(err); return; }
                        close();
                        if (onDone) onDone();
                    });
                }, fail);
            }
        });
        role('file').addEventListener('change', function() {
            var f = this.files && this.files[0];
            if (!f) return;   // picker cancelled: keep what was chosen
            var bad = typeError(f);
            file = bad ? null : f;
            if (previewUrl) URL.revokeObjectURL(previewUrl);
            previewUrl = bad ? '' : URL.createObjectURL(f);
            var img = role('preview');
            img.hidden = !previewUrl;
            if (previewUrl) img.src = previewUrl;
            error(bad);
            role('upload').disabled = !file;
        });

        document.body.style.overflow = 'hidden';
        dlg.offsetWidth;   // reflow so .pn-overlay's fade-in runs
        dlg.classList.add('pn-open');
        role('pick').focus();
    }

    // ---- The recommend modals' optional photo field (_rec_photo_field.tpl) ----
    function clearPreview(wrap) {
        var img = wrap.querySelector('.pn-photo-preview img');
        if (img.src) URL.revokeObjectURL(img.src);
        img.removeAttribute('src');
        wrap.querySelector('.pn-photo-preview').hidden = true;
    }
    function fieldError(wrap, msg) {
        var el = wrap.querySelector('.pn-photo-field-error');
        el.textContent = msg;
        el.hidden = !msg;
    }
    function resetField(prefix) {
        var input = gid(prefix + '-photo');
        if (!input) return;
        var wrap = input.closest('.pn-photo-field');
        input.value = '';
        gid(prefix + '-photo-caption').value = '';
        clearPreview(wrap);
        fieldError(wrap, '');
    }
    // { file, caption } for the chosen photo, or null.
    function field(prefix) {
        var input = gid(prefix + '-photo');
        var f = input && input.files && input.files[0];
        return f ? { file: f, caption: gid(prefix + '-photo-caption').value.trim() } : null;
    }
    document.addEventListener('change', function(e) {
        var input = e.target;
        if (!input.matches || !input.matches('.pn-photo-field input[type="file"]')) return;
        var wrap = input.closest('.pn-photo-field');
        var f = input.files && input.files[0];
        clearPreview(wrap);
        var bad = f ? typeError(f) : '';
        fieldError(wrap, bad);
        if (bad) input.value = '';
        if (!f || bad) return;
        wrap.querySelector('.pn-photo-preview img').src = URL.createObjectURL(f);
        wrap.querySelector('.pn-photo-preview').hidden = false;
    });
    document.addEventListener('click', function(e) {
        var b = e.target.closest ? e.target.closest('.pn-photo-field-remove') : null;
        if (!b) return;
        var input = b.closest('.pn-photo-field').querySelector('input[type="file"]');
        input.value = '';
        clearPreview(b.closest('.pn-photo-field'));
        input.focus();
    });

    window.ornAwardPhotos = {
        max: parseInt(ov.getAttribute('data-max-photos'), 10) || 0,
        canWrite: !!csrf,
        esc: esc,
        thumbs: thumbs,
        prepare: prepare,
        upload: upload,
        remove: remove,
        confirmDelete: confirmDelete,
        dialog: dialog,
        showError: showError,
        trapTab: trapTab,
        field: field,
        resetField: resetField
    };
})();
