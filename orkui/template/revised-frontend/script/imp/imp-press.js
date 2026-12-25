/*
 * Press Kit team view (ImpPress_index.tpl; spec §5.6, presskit-design §8.1).
 *
 * Reads window.ImpConfig = {uir, csrf, scope, fontsUrl, attest, press:{kit,
 * checklist, items, assets, publicUrl, downloadsUrl, pressUseVersion,
 * isManager}, plan} and window.ImpBrand (the member brand the header emits).
 *
 * - Copy link: copies the read-only address field next to the button.
 * - Media contact (managers): Edit opens the form in place; Save posts
 *   ImpPressAjax/savecontact; "Still right" posts confirmcontact.
 * - Brand item: Download brand sheet / Download logos are ImpBrandKit's
 *   sheetPdf / logoZip on window.ImpBrand with includeInternal: false.
 * - Add menu: Fact sheet, Press release and Statement are links to the
 *   editor; Document or graphic and Press photo open inline panels.
 *   Uploads are pre-checked with ImpPressCore.precheckFile and sent with
 *   ImpApi.upload('ImpPressAjax/upload', …). The photo panel searches the
 *   Photo Library (photopick); with Public chosen, a photo without Press Use
 *   consent is greyed and says so. A member's "Ask an officer to make this
 *   public" sends audience 'public': the server keeps it at the team and
 *   asks an officer.
 * - Make public (managers, on requested items): an inline row under the
 *   item, then ImpPressAjax/publish at 'public'.
 * - ORK admins: Change limit (setquota).
 * - Item tables are DataTables (columnDefs target bare class names).
 * - "Press release for an event" (Add menu; ImpConfig.hasCalendar) opens
 *   #imppk-events and lists ImpPressAjax/events, each a link to the editor
 *   at editBase + '&new=release&event={id}'.
 * - From {scope} tables (managers, where CanHideHere): "Hide from our
 *   public page" / "Show on our public page" post ImpPressAjax/hide.
 *
 * After a change the page reloads and shows one line saying what happened
 * (sessionStorage 'imppk.flash'). Unsaved panel input is registered with
 * ImpShell.registerDirty('press item', fn). No native dialogs.
 */
(function (root) {
    'use strict';

    var doc = root.document;
    if (!doc) return;
    var rootEl = doc.getElementById('imppk-root');
    if (!rootEl) return;

    var C = root.ImpConfig || {};
    var P = C.press || {};
    var Api = root.ImpApi;
    var Core = root.ImpPressCore;
    var Shell = root.ImpShell;
    var jq = root.jQuery;
    var FLASH = 'imppk.flash';
    var CAPTION_MAX = 40;

    if (Api) Api.configure({ uir: C.uir || '', csrf: C.csrf || '' });

    function $(id) { return doc.getElementById(id); }
    function qa(sel, el) { return Array.prototype.slice.call((el || doc).querySelectorAll(sel)); }
    function closest(el, sel) { return el && el.closest ? el.closest(sel) : null; }
    /** A form's control by name (namedItem: never a clash with a collection property). */
    function fld(form, name) { return form.elements.namedItem(name); }

    // -------------------------------------------------------------------
    // Messages
    // -------------------------------------------------------------------

    var statusEl = $('imppk-status'), errorEl = $('imppk-error');
    function say(text) {
        if (errorEl) errorEl.hidden = true;
        if (!statusEl) return;
        statusEl.textContent = text;
        statusEl.hidden = !text;
    }
    function fail(text) {
        if (statusEl) statusEl.hidden = true;
        if (!errorEl) return;
        errorEl.textContent = text;
        errorEl.hidden = !text;
    }
    function formError(form, text) {
        var box = form && form.querySelector('.imp-msg-error');
        if (!box) { fail(text); return; }
        box.textContent = text || '';
        box.hidden = !text;
    }
    function errText(e) { return (e && e.message) || 'Something went wrong. Please try again.'; }

    function setFlash(text) {
        try { root.sessionStorage.setItem(FLASH, String(text || '')); } catch (e) { /* private mode: no flash */ }
    }
    function takeFlash() {
        try {
            var t = root.sessionStorage.getItem(FLASH);
            root.sessionStorage.removeItem(FLASH);
            return t || '';
        } catch (e) { return ''; }
    }
    var flash = takeFlash();
    if (flash) say(flash);

    // -------------------------------------------------------------------
    // Unsaved work
    // -------------------------------------------------------------------

    var dirty = { upload: false, photo: false, contact: false, setup: false };
    function isDirty() { return dirty.upload || dirty.photo || dirty.contact || dirty.setup; }
    if (Shell && typeof Shell.registerDirty === 'function') Shell.registerDirty('press item', isDirty);

    function reloadWith(text) {
        dirty.upload = dirty.photo = dirty.contact = dirty.setup = false;
        setFlash(text);
        root.location.reload();
    }

    function busy(btn, on) {
        if (!btn) return;
        btn.disabled = !!on;
        if (on) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }

    // -------------------------------------------------------------------
    // Copy link
    // -------------------------------------------------------------------

    function copyText(text, input) {
        if (root.navigator && root.navigator.clipboard && root.navigator.clipboard.writeText) {
            return root.navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            try {
                input.removeAttribute('readonly');
                input.select();
                var ok = doc.execCommand('copy');
                input.setAttribute('readonly', '');
                if (ok) resolve(); else reject(new Error('copy'));
            } catch (e) { reject(e); }
        });
    }

    function onCopy(btn) {
        var input = $(btn.getAttribute('data-copy-from'));
        if (!input) return;
        copyText(input.value, input).then(function () {
            say('Copied. Paste it wherever you need it.');
        }, function () {
            input.focus();
            input.select();
            say('Select the address and copy it.');
        });
    }

    // -------------------------------------------------------------------
    // Media contact (managers)
    // -------------------------------------------------------------------

    var EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    // Setup (managers, before the page is live): the contact and the About in one save.
    (function setup() {
        var form = $('imppk-setup-form');
        if (!form) return;
        form.addEventListener('input', function () { dirty.setup = true; });
        root.ImpSave.watch(form, form.querySelector('button[type="submit"]'));
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var name = fld(form, 'name'), email = fld(form, 'email'), about = fld(form, 'about');
            function refuse(text, el) { formError(form, text); el.focus(); }
            if (name && !name.value.trim()) return refuse("Add a name or title for the contact, like 'Communications Officer'.", name);
            if (email && !EMAIL.test(email.value.trim())) return refuse('Enter a valid email address.', email);
            var words = about ? about.value.replace(/\s+/g, ' ').trim() : '';
            if (about && !words) return refuse('Write a sentence or two about your group.', about);
            var btn = form.querySelector('button[type="submit"]');
            formError(form, '');
            root.ImpSave.saving(btn, true);
            // Another length Brand already holds for this group is kept.
            var had = (((root.ImpBrand || {}).words || {}).about || []).filter(function (a) { return a && a.from === C.scope; })[0] || {};
            var next = !about ? Promise.resolve() : Api.post('ImpBrandAjax/save', {
                scope: C.scope, element: 'about',
                value: { one: had.one || (Core ? Core.firstSentence(words, 200) : ''), short: words, long: had.long || '' }
            });
            next.then(function () {
                return name ? Api.post('ImpPressAjax/savecontact', { scope: C.scope, name: name.value.trim(), email: email.value.trim(), phone: '', reply: '' }) : null;
            }).then(function () {
                return Api.post('ImpPressAjax/summary', { scope: C.scope });
            }).then(function (r) {
                return root.ImpSave.done(btn, false).then(function () { reloadWith(r && r.checklist && r.checklist.Live ? 'Saved. Your press page is live.' : 'Saved.'); });
            }, function (e) {
                root.ImpSave.saving(btn, false);
                formError(form, errText(e));
            });
        });
    })();

    var contactForm = $('imppk-contact-form');
    var contactView = $('imppk-contact-view');

    function contactOpen(open) {
        if (!contactForm) return;
        contactForm.hidden = !open;
        var btn = rootEl.querySelector('[data-act="contact-edit"]');
        if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (contactView) contactView.hidden = !!open;
        if (open) {
            var first = contactForm.querySelector('input');
            if (first) first.focus();
        } else {
            dirty.contact = false;
            formError(contactForm, '');
            if (btn) btn.focus();
        }
    }

    if (contactForm) {
        contactForm.addEventListener('input', function () { dirty.contact = true; });
        root.ImpSave.watch(contactForm, contactForm.querySelector('button[type="submit"]'));
        contactForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var fName = fld(contactForm, 'name'), fEmail = fld(contactForm, 'email');
            var name = fName.value.trim(), email = fEmail.value.trim();
            if (!name) { formError(contactForm, "Add a name or title for the contact, like 'Kingdom Communications'."); fName.focus(); return; }
            if (!email || !EMAIL.test(email)) { formError(contactForm, 'Enter a valid email address.'); fEmail.focus(); return; }
            var btn = contactForm.querySelector('button[type="submit"]');
            root.ImpSave.saving(btn, true);
            Api.post('ImpPressAjax/savecontact', {
                scope: C.scope, name: name, email: email, phone: fld(contactForm, 'phone').value.trim(), reply: fld(contactForm, 'reply').value.trim()
            }).then(function () {
                return root.ImpSave.done(btn, false).then(function () { reloadWith('Media contact saved and confirmed.'); });
            }, function (e) {
                root.ImpSave.saving(btn, false);
                formError(contactForm, errText(e));
            });
        });
    }

    function onContactConfirm(btn) {
        busy(btn, true);
        Api.post('ImpPressAjax/confirmcontact', { scope: C.scope }).then(function () {
            reloadWith('Media contact confirmed.');
        }, function (e) {
            busy(btn, false);
            fail(errText(e));
        });
    }

    // -------------------------------------------------------------------
    // The Brand item: brand sheet and logos, made in the browser
    // -------------------------------------------------------------------

    var brandStatus = rootEl.querySelector('.imppk-brand-status');
    function brandSay(text) { if (brandStatus) brandStatus.textContent = text; }

    function saveBytes(bytes, name, type) {
        var blob = new root.Blob([bytes], { type: type });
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

    function onBrand(btn, kind) {
        var K = root.ImpBrandKit, brand = root.ImpBrand;
        var fn = K && (kind === 'sheet' ? K.sheetPdf : K.logoZip);
        if (!brand || typeof fn !== 'function') {
            brandSay('Downloads aren’t ready. Reload the page and try again.');
            return;
        }
        if (btn.getAttribute('aria-busy') === 'true') return;
        var names = typeof K.fileNames === 'function' ? K.fileNames(brand) : { sheet: 'brand-sheet.pdf', logos: 'logos.zip' };
        var name = kind === 'sheet' ? names.sheet : names.logos;
        var opts = kind === 'sheet'
            ? { includeInternal: false, qr: null, fontsUrl: C.fontsUrl || '' }
            : { includeInternal: false };
        busy(btn, true);
        brandSay(kind === 'sheet' ? 'Making your brand sheet…' : 'Gathering your logos…');
        Promise.resolve().then(function () { return fn.call(K, brand, opts); }).then(function (bytes) {
            saveBytes(bytes, name, kind === 'sheet' ? 'application/pdf' : 'application/zip');
            brandSay('Downloaded ' + name + '.');
            busy(btn, false);
        }, function () {
            brandSay(kind === 'sheet' ? 'The brand sheet couldn’t be made. Please try again.' : 'The logos couldn’t be gathered. Please try again.');
            busy(btn, false);
        });
    }

    // -------------------------------------------------------------------
    // Add menu and the inline panels
    // -------------------------------------------------------------------

    var addBtn = $('imppk-add-btn');
    var addMenu = $('imppk-add-menu');
    var uploadForm = $('imppk-upload-form');
    var photoForm = $('imppk-photo-form');

    function menuOpen(open) {
        if (!addMenu || !addBtn) return;
        addMenu.hidden = !open;
        addBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            var first = addMenu.querySelector('.imppk-add-item');
            if (first) first.focus();
        }
    }

    var eventsPanel = $('imppk-events');

    function panelOpen(form, open) {
        if (!form) return;
        [uploadForm, photoForm, eventsPanel].forEach(function (f) { if (f && f !== form) f.hidden = true; });
        form.hidden = !open;
        if (open) {
            menuOpen(false);
            var h = form.querySelector('h3');
            if (h) { h.setAttribute('tabindex', '-1'); h.focus(); }
            if (form === photoForm && !photoState.loaded) photoSearch(1);
            if (form === eventsPanel && !eventsState.loaded) loadEvents();
        } else {
            if (form === uploadForm) resetUpload();
            if (form === photoForm) dirty.photo = false;
            if (addBtn) addBtn.focus();
        }
    }

    function audienceOf(form) {
        var r = form.querySelector('input[name="audience"]:checked');
        var ask = form.querySelector('input[name="ask_public"]');
        if (ask && ask.checked) return 'public';
        return r ? r.value : 'team';
    }

    // ---- Dates (Flatpickr altInput; the real value is Y-m-d) ----

    qa('[data-date]', rootEl).forEach(function (el) {
        if (typeof root.flatpickr !== 'function') { el.type = 'date'; return; }
        root.flatpickr(el, { altInput: true, altFormat: 'F j, Y', dateFormat: 'Y-m-d', allowInput: false, disableMobile: true });
        root.ImpShell.labelPicker(el);
    });

    // ---- Upload a document or graphic ----

    var fileInput = $('imppk-file');
    var fileName = $('imppk-file-name');
    var drop = $('imppk-drop');
    var picked = null;

    function setFamily(family) {
        if (!uploadForm) return;
        qa('[data-attest]', uploadForm).forEach(function (s) {
            s.hidden = s.getAttribute('data-attest') !== (family === 'graphic' ? 'graphic' : 'document');
        });
    }

    function pick(file) {
        picked = null;
        formError(uploadForm, '');
        if (!file) return;
        var chk = Core ? Core.precheckFile(file.name, file.size) : { ok: true, family: '' };
        if (!chk.ok) {
            formError(uploadForm, chk.error);
            if (fileName) fileName.hidden = true;
            return;
        }
        picked = file;
        dirty.upload = true;
        setFamily(chk.family);
        if (fileName) {
            fileName.textContent = file.name + ' · ' + (Core ? Core.formatBytes(file.size) : file.size + ' bytes');
            fileName.hidden = false;
        }
    }

    function resetUpload() {
        picked = null;
        dirty.upload = false;
        if (!uploadForm) return;
        uploadForm.reset();
        qa('[data-date]', uploadForm).forEach(function (el) { if (el._flatpickr) el._flatpickr.clear(); });
        setFamily('document');
        formError(uploadForm, '');
        if (fileName) fileName.hidden = true;
        var prog = uploadForm.querySelector('.imppk-progress');
        if (prog) prog.hidden = true;
    }

    if (fileInput) fileInput.addEventListener('change', function () { pick(fileInput.files && fileInput.files[0]); });
    if (drop) {
        ['dragenter', 'dragover'].forEach(function (t) {
            drop.addEventListener(t, function (ev) { ev.preventDefault(); drop.classList.add('imppk-drop-over'); });
        });
        ['dragleave', 'drop'].forEach(function (t) {
            drop.addEventListener(t, function () { drop.classList.remove('imppk-drop-over'); });
        });
        drop.addEventListener('drop', function (ev) {
            ev.preventDefault();
            var f = ev.dataTransfer && ev.dataTransfer.files;
            if (f && f.length > 1) { formError(uploadForm, 'Upload one file at a time.'); return; }
            pick(f && f[0]);
        });
    }

    if (uploadForm) {
        uploadForm.addEventListener('input', function () { dirty.upload = true; });
        uploadForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var fTitle = fld(uploadForm, 'title'), fSummary = fld(uploadForm, 'summary'), fAttest = fld(uploadForm, 'attest');
            var title = fTitle.value.trim();
            if (!picked) { formError(uploadForm, 'Choose a file to upload.'); return; }
            if (!title) { formError(uploadForm, 'Add a title.'); fTitle.focus(); return; }
            if (!fSummary.value.trim()) { formError(uploadForm, 'Add a one-line description.'); fSummary.focus(); return; }
            if (!fAttest.checked) { formError(uploadForm, 'Confirm the statement to upload.'); fAttest.focus(); return; }
            var fd = new root.FormData();
            fd.append('file', picked, picked.name);
            fd.append('scope', C.scope || '');
            fd.append('title', title);
            fd.append('summary', fSummary.value.trim());
            fd.append('audience', audienceOf(uploadForm));
            fd.append('attest', '1');
            fd.append('show_until', fld(uploadForm, 'show_until').value || '');
            var btn = uploadForm.querySelector('button[type="submit"]');
            var prog = uploadForm.querySelector('.imppk-progress');
            var bar = prog && prog.querySelector('span');
            busy(btn, true);
            formError(uploadForm, '');
            if (prog) prog.hidden = false;
            Api.upload('ImpPressAjax/upload', fd, function (frac) {
                if (bar) bar.style.width = Math.round(Math.max(0, Math.min(1, frac)) * 100) + '%';
            }).then(function (r) {
                reloadWith(r && r.notice ? r.notice : 'Uploaded “' + title + '”.');
            }, function (e) {
                busy(btn, false);
                if (prog) prog.hidden = true;
                formError(uploadForm, errText(e));
            });
        });
    }

    // ---- Press photo picker ----

    var grid = $('imppk-photo-grid');
    var moreBtn = photoForm && photoForm.querySelector('[data-act="photo-more"]');
    var capField = $('imppk-p-caption');
    var capCount = $('imppk-p-wc');
    var photoState = { loaded: false, page: 1, per: 48, total: 0, q: '', selected: 0, photos: [] };

    function wantsPublic() { return photoForm ? audienceOf(photoForm) === 'public' : false; }

    function tile(ph) {
        var b = doc.createElement('button');
        b.type = 'button';
        b.className = 'imppk-photo-tile';
        b.setAttribute('role', 'option');
        b.setAttribute('data-photo', String(ph.id));
        b.setAttribute('data-press', ph.press ? '1' : '0');
        b.setAttribute('aria-selected', ph.id === photoState.selected ? 'true' : 'false');
        var img = doc.createElement('img');
        img.src = ph.thumb;
        img.alt = '';
        img.loading = 'lazy';
        b.appendChild(img);
        var t = doc.createElement('span');
        t.className = 'imppk-photo-cap';
        t.textContent = ph.title || 'Untitled photo';
        b.appendChild(t);
        if (ph.credit) {
            var c = doc.createElement('span');
            c.className = 'imppk-photo-credit';
            c.textContent = 'Photo: ' + ph.credit;
            b.appendChild(c);
        }
        var no = doc.createElement('span');
        no.className = 'imppk-photo-no';
        no.textContent = 'No press use consent. Ask the uploader.';
        b.appendChild(no);
        return b;
    }

    function refreshTiles() {
        var pub = wantsPublic();
        qa('.imppk-photo-tile', grid).forEach(function (b) {
            var blocked = pub && b.getAttribute('data-press') !== '1';
            b.disabled = blocked;
            b.classList.toggle('imppk-photo-blocked', blocked);
            if (blocked && Number(b.getAttribute('data-photo')) === photoState.selected) {
                photoState.selected = 0;
                b.setAttribute('aria-selected', 'false');
            }
        });
    }

    function photoSearch(page) {
        if (!grid) return;
        if (page === 1) {
            grid.innerHTML = '';
            photoState.photos = [];
        }
        grid.setAttribute('aria-busy', 'true');
        Api.post('ImpPressAjax/photopick', { scope: C.scope, q: photoState.q, page: page }).then(function (r) {
            photoState.loaded = true;
            photoState.page = r.page || page;
            photoState.per = r.per || 48;
            photoState.total = r.total || 0;
            (r.photos || []).forEach(function (ph) {
                photoState.photos.push(ph);
                grid.appendChild(tile(ph));
            });
            if (!photoState.photos.length) {
                var p = doc.createElement('p');
                p.className = 'imp-hint';
                p.textContent = photoState.q ? 'No photos match that search.' : 'No photos in the library here yet.';
                grid.appendChild(p);
            }
            if (moreBtn) moreBtn.hidden = photoState.page * photoState.per >= photoState.total;
            grid.removeAttribute('aria-busy');
            refreshTiles();
        }, function (e) {
            grid.removeAttribute('aria-busy');
            formError(photoForm, errText(e));
        });
    }

    function captionCount() {
        if (!capField || !capCount || !Core) return 0;
        var n = Core.wordCount(capField.value);
        capCount.textContent = n + ' of ' + CAPTION_MAX + ' words';
        capCount.classList.toggle('imppk-wc-over', n > CAPTION_MAX);
        return n;
    }

    if (photoForm) {
        photoForm.addEventListener('input', function (ev) {
            dirty.photo = true;
            if (ev.target === capField) captionCount();
        });
        photoForm.addEventListener('change', function (ev) {
            if (ev.target && (ev.target.name === 'audience' || ev.target.name === 'ask_public')) refreshTiles();
        });
        var qField = $('imppk-photo-q');
        if (qField) {
            qField.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') {
                    ev.preventDefault();
                    photoState.q = qField.value.trim();
                    photoSearch(1);
                }
            });
        }
        if (grid) {
            grid.addEventListener('click', function (ev) {
                var b = closest(ev.target, '.imppk-photo-tile');
                if (!b || b.disabled) return;
                photoState.selected = Number(b.getAttribute('data-photo')) || 0;
                qa('.imppk-photo-tile', grid).forEach(function (t) { t.setAttribute('aria-selected', t === b ? 'true' : 'false'); });
                dirty.photo = true;
            });
        }
        photoForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            if (!photoState.selected) { formError(photoForm, 'Choose a photo.'); return; }
            var caption = capField ? capField.value.trim() : '';
            if (!caption) { formError(photoForm, 'Write a caption for the photo.'); if (capField) capField.focus(); return; }
            if (captionCount() > CAPTION_MAX) { formError(photoForm, 'A press photo caption can be at most 40 words.'); return; }
            var btn = photoForm.querySelector('button[type="submit"]');
            busy(btn, true);
            Api.post('ImpPressAjax/addphoto', {
                scope: C.scope, photo_id: photoState.selected, caption: caption, audience: audienceOf(photoForm)
            }).then(function (r) {
                reloadWith(r && r.notice ? r.notice : 'Press photo added.');
            }, function (e) {
                busy(btn, false);
                formError(photoForm, errText(e));
            });
        });
    }

    // -------------------------------------------------------------------
    // Item tables and "Make public"
    // -------------------------------------------------------------------

    var tables = {};
    var hasDT = !!(jq && jq.fn && jq.fn.DataTable);
    qa('table.imppk-dt', rootEl).forEach(function (t) {
        if (!hasDT) return;
        var many = !!(t.tBodies[0] && t.tBodies[0].rows.length > 10);
        // A long table shows its own header (to sort by); a short one hides it and
        // the kit card's single column strip heads every group.
        if (many) t.classList.add('imppk-dt-many');
        tables[t.id] = jq(t).DataTable({
            dom: many ? 'frtip' : 't',
            paging: many,
            pageLength: 25,
            autoWidth: false,
            info: many,
            ordering: many,
            order: [],
            columnDefs: [
                { targets: 'imp-col-actions', orderable: false, searchable: false },
                { targets: 'imppk-col-dl', searchable: false }
            ],
            language: { search: '', searchPlaceholder: 'Filter\u2026', emptyTable: 'Nothing here yet.' }
        });
    });

    var openRow = null;
    function closeRow(focusBack) {
        if (!openRow) return;
        var o = openRow;
        openRow = null;
        if (o.dtRow) o.dtRow.child.hide();
        else if (o.node.parentNode) o.node.parentNode.removeChild(o.node);
        o.tr.classList.remove('imp-has-child');
        o.btn.setAttribute('aria-expanded', 'false');
        if (focusBack) o.btn.focus();
    }

    function onMakePublic(btn) {
        var tr = closest(btn, 'tr');
        var tpl = $('imppk-public-tpl');
        if (!tr || !tpl) return;
        if (openRow && openRow.tr === tr) { closeRow(true); return; }
        closeRow(false);
        var form = tpl.content.firstElementChild.cloneNode(true);
        var q = form.querySelector('[data-fill="question"]');
        if (q) q.textContent = q.textContent.replace('{title}', tr.getAttribute('data-title') || '');
        var table = closest(tr, 'table');
        var dt = table && tables[table.id];
        var node;
        var dtRow = null;
        if (dt) {
            dtRow = dt.row(tr);
            dtRow.child(form, 'imp-child').show();
            node = form;
        } else {
            node = doc.createElement('tr');
            node.className = 'imp-child';
            var td = doc.createElement('td');
            td.colSpan = tr.cells.length;
            td.appendChild(form);
            node.appendChild(td);
            tr.parentNode.insertBefore(node, tr.nextSibling);
        }
        tr.classList.add('imp-has-child');
        btn.setAttribute('aria-expanded', 'true');
        openRow = { tr: tr, btn: btn, node: node, dtRow: dtRow };
        var go = form.querySelector('button[type="submit"]');
        if (go) go.focus();
        form.addEventListener('click', function (ev) {
            if (closest(ev.target, '[data-act="cancel"]')) closeRow(true);
        });
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            busy(go, true);
            Api.post('ImpPressAjax/publish', { item_id: Number(tr.getAttribute('data-id')) || 0, audience: 'public' }).then(function () {
                reloadWith('“' + (tr.getAttribute('data-title') || 'The item') + '” is public now.');
            }, function (e) {
                busy(go, false);
                formError(form, errText(e));
            });
        });
    }

    // -------------------------------------------------------------------
    // Press release for an event
    // -------------------------------------------------------------------

    var eventsState = { loaded: false };
    function fmtDay(ymd) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || ''));
        if (!m) return '';
        var d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
        try { return d.toLocaleDateString(undefined, { month: 'long', day: 'numeric', year: 'numeric' }); } catch (e) { return ymd; }
    }
    function loadEvents() {
        var list = $('imppk-events-list');
        if (!list || !eventsPanel) return;
        eventsState.loaded = true;
        formError(eventsPanel, '');
        list.textContent = '';
        var wait = doc.createElement('li');
        wait.className = 'imp-hint';
        wait.textContent = 'Loading your events…';
        list.appendChild(wait);
        Api.post('ImpPressAjax/events', { scope: C.scope }).then(function (r) {
            list.textContent = '';
            var events = Array.isArray(r.events) ? r.events : [];
            if (!events.length) {
                var none = doc.createElement('li');
                none.className = 'imp-hint';
                none.textContent = 'No upcoming events on your calendar. Add one on your Kingdom or Park page first.';
                list.appendChild(none);
                return;
            }
            events.forEach(function (ev) {
                var li = doc.createElement('li');
                var a = doc.createElement('a');
                a.className = 'imppk-event-link';
                a.href = String(C.editBase || '') + '&new=release&event=' + (Number(ev.id) || 0);
                a.setAttribute('data-imp-guard', '');
                var name = doc.createElement('span');
                name.className = 'imppk-event-name';
                name.textContent = String(ev.name || '');
                var meta = doc.createElement('span');
                meta.className = 'imppk-sub';
                meta.textContent = [fmtDay(ev.date), String(ev.place || '')].filter(Boolean).join(' · ');
                var go = doc.createElement('i');
                go.className = 'fas fa-arrow-right';
                go.setAttribute('aria-hidden', 'true');
                a.appendChild(name);
                a.appendChild(meta);
                a.appendChild(go);
                li.appendChild(a);
                list.appendChild(li);
            });
        }, function (e) {
            eventsState.loaded = false;
            list.textContent = '';
            formError(eventsPanel, errText(e));
        });
    }

    // -------------------------------------------------------------------
    // From {scope}: hide or show an inherited item on our public page
    // -------------------------------------------------------------------

    function onHide(btn) {
        var tr = closest(btn, 'tr');
        if (!tr) return;
        var hide = btn.getAttribute('data-hidden') === '1';
        var title = tr.getAttribute('data-title') || 'The item';
        busy(btn, true);
        Api.post('ImpPressAjax/hide', { scope: C.scope, item_id: Number(tr.getAttribute('data-id')) || 0, hidden: hide }).then(function () {
            reloadWith(hide
                ? '“' + title + '” is hidden from your public press page. It stays where it came from.'
                : '“' + title + '” shows on your public press page again.');
        }, function (e) {
            busy(btn, false);
            fail(errText(e));
        });
    }

    // -------------------------------------------------------------------
    // Storage limit (ORK admins)
    // -------------------------------------------------------------------

    var quotaForm = $('imppk-quota-form');
    function quotaOpen(open) {
        if (!quotaForm) return;
        quotaForm.hidden = !open;
        var btn = rootEl.querySelector('[data-act="quota-edit"]');
        if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) { var i = $('imppk-quota-mb'); if (i) i.focus(); }
    }
    if (quotaForm) {
        root.ImpSave.watch(quotaForm, quotaForm.querySelector('button[type="submit"]'));
        quotaForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var mb = parseInt(($('imppk-quota-mb') || {}).value, 10) || 0;
            if (mb < 1) { formError(quotaForm, 'Enter a limit in MB, 1 or more.'); return; }
            var btn = quotaForm.querySelector('button[type="submit"]');
            root.ImpSave.saving(btn, true);
            Api.post('ImpPressAjax/setquota', { scope: C.scope, mb: mb }).then(function () {
                return root.ImpSave.done(btn, false).then(function () { reloadWith('Storage limit changed to ' + mb + ' MB.'); });
            }, function (e) {
                root.ImpSave.saving(btn, false);
                formError(quotaForm, errText(e));
            });
        });
    }

    // -------------------------------------------------------------------
    // One click handler for the page
    // -------------------------------------------------------------------

    rootEl.addEventListener('click', function (ev) {
        var btn = closest(ev.target, '[data-act]');
        if (!btn || !rootEl.contains(btn)) return;
        switch (btn.getAttribute('data-act')) {
            case 'copy': onCopy(btn); break;
            case 'contact-edit': contactOpen(true); break;
            case 'contact-cancel': contactOpen(false); break;
            case 'contact-confirm': onContactConfirm(btn); break;
            case 'brand-sheet': onBrand(btn, 'sheet'); break;
            case 'brand-logos': onBrand(btn, 'logos'); break;
            case 'open-upload': panelOpen(uploadForm, true); break;
            case 'open-photo': panelOpen(photoForm, true); break;
            case 'close-panel': panelOpen(closest(btn, 'form'), false); break;
            case 'photo-search':
                photoState.q = (($('imppk-photo-q') || {}).value || '').trim();
                photoSearch(1);
                break;
            case 'photo-more': photoSearch(photoState.page + 1); break;
            case 'makepublic': onMakePublic(btn); break;
            case 'open-events': panelOpen(eventsPanel, true); break;
            case 'close-events': panelOpen(eventsPanel, false); break;
            case 'hide': onHide(btn); break;
            case 'quota-edit': quotaOpen(quotaForm ? quotaForm.hidden : false); break;
            case 'quota-cancel': quotaOpen(false); break;
            default: return;
        }
    });

    if (addBtn) {
        addBtn.addEventListener('click', function () { menuOpen(addMenu ? addMenu.hidden : false); });
    }
    doc.addEventListener('click', function (ev) {
        if (addMenu && !addMenu.hidden && !closest(ev.target, '.imppk-add')) menuOpen(false);
    });
    doc.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape') return;
        if (addMenu && !addMenu.hidden) { menuOpen(false); if (addBtn) addBtn.focus(); return; }
        if (openRow) closeRow(true);
    });
    if (addMenu) {
        addMenu.addEventListener('keydown', function (ev) {
            if (ev.key !== 'ArrowDown' && ev.key !== 'ArrowUp') return;
            ev.preventDefault();
            var items = qa('.imppk-add-item', addMenu);
            var i = items.indexOf(doc.activeElement);
            var next = ev.key === 'ArrowDown' ? (i + 1) % items.length : (i - 1 + items.length) % items.length;
            if (items[next]) items[next].focus();
        });
    }
})(typeof window !== 'undefined' ? window : this);
