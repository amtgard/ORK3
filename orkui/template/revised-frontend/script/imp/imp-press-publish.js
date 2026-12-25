/*
 * ImpPressPublish: Print Studio's "Publish to Downloads" sheet (spec §7.6,
 * presskit-design §7.2 publishdesign / designitems; S-SHOULD-6).
 *
 *   ImpPressPublish.open({scope, designId, rev, title, photoIds, getPdf, onDone})
 *
 * scope      'a' | 'k{id}' | 'p{id}', the design's scope.
 * designId   the saved design; rev its saved revision (the server refuses a
 *            PDF drawn from any other revision: "Save the design first.").
 * title      the design's name, the new item's default title.
 * photoIds   the library photos the design places (the server adds the
 *            design's own stored photos to them).
 * getPdf()   -> Blob | Promise<Blob>, the PDF to publish; called only when
 *            the person taps Publish.
 * onDone(r)  called after a publish with {item_id, version, url, edit_url,
 *            audience, notice}.
 *
 * The sheet is in-page (the shell's .imp-help frame: role="dialog",
 * aria-modal, focus kept inside, Escape closes, <html> overflow clamped,
 * focus returned to the opener). It first asks designitems whether this
 * design was published before: then the PDF is a new version of that item
 * ("What changed?"); otherwise a new document with a title, a one-line
 * description and who can download it (a member's Public reads "Public (an
 * officer will need to approve)" and the server keeps it with the team until
 * an officer does). The PDF goes up multipart through ImpApi.upload to
 * ImpPressAjax/publishdesign. No native dialogs.
 *
 * Needs imp-api.js and window.ImpConfig {uir, csrf, role}; loads
 * imp-press.css itself when the page has not.
 */
(function (root) {
    'use strict';

    var doc = root.document;
    if (!doc || root.ImpPressPublish) return;

    var PDF_MAX = 8388608;   // ImpPressMedia::MAX_BYTES
    var PDF_TOO_BIG = "8 MB is the limit. Export the PDF at 'smallest file size' or 'standard'.";
    var FAILED = 'Something went wrong. Please try again.';
    var SCRIPT_SRC = doc.currentScript && doc.currentScript.src ? String(doc.currentScript.src) : '';

    var cur = null;   // the open sheet: {el, box, form, opener, opts, busy, items}

    function el(tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }

    function icon(name) {
        var i = el('i', 'fas ' + name);
        i.setAttribute('aria-hidden', 'true');
        return i;
    }

    function button(cls, label, iconName) {
        var b = el('button', 'imp-btn ' + cls);
        b.type = 'button';
        if (iconName) b.appendChild(icon(iconName));
        b.appendChild(el('span', '', label));
        return b;
    }

    /** imp-press.css beside this script, once, when the page did not load it. */
    function ensureCss() {
        if (doc.querySelector('link[href*="imp-press.css"]') || !SCRIPT_SRC) return;
        var href = SCRIPT_SRC.replace(/script\/imp\/imp-press-publish\.js(\?.*)?$/, 'style/imp-press.css');
        if (href === SCRIPT_SRC) return;
        var link = doc.createElement('link');
        link.rel = 'stylesheet';
        link.href = href;
        doc.head.appendChild(link);
    }

    function api() {
        var Api = root.ImpApi;
        var C = root.ImpConfig || {};
        if (Api && C.csrf && typeof Api.configure === 'function') Api.configure({ uir: C.uir || '', csrf: C.csrf });
        return Api;
    }

    function isManager() {
        return String((root.ImpConfig || {}).role || '') === 'manager';
    }

    // -------------------------------------------------------------------
    // Open / close
    // -------------------------------------------------------------------

    function focusables(box) {
        return Array.prototype.slice.call(box.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter(function (n) { return n.offsetParent !== null || n === doc.activeElement; });
    }

    function onKey(ev) {
        if (!cur) return;
        if (ev.key === 'Escape') {
            if (!cur.busy) { ev.preventDefault(); close(); }
            return;
        }
        if (ev.key !== 'Tab') return;
        var f = focusables(cur.box);
        if (!f.length) return;
        var first = f[0], last = f[f.length - 1];
        if (ev.shiftKey && doc.activeElement === first) { ev.preventDefault(); last.focus(); }
        else if (!ev.shiftKey && doc.activeElement === last) { ev.preventDefault(); first.focus(); }
        else if (!cur.box.contains(doc.activeElement)) { ev.preventDefault(); first.focus(); }
    }

    function close() {
        if (!cur) return;
        var c = cur;
        cur = null;
        doc.removeEventListener('keydown', onKey, true);
        if (c.el.parentNode) c.el.parentNode.removeChild(c.el);
        doc.documentElement.style.overflow = c.overflow;   // clamp <html>, never body (house rule)
        if (c.opener && typeof c.opener.focus === 'function') c.opener.focus();
    }

    function open(opts) {
        opts = opts || {};
        if (cur) close();
        ensureCss();

        var wrap = el('div', 'imp-root imp-help imppk-sheet');
        wrap.setAttribute('role', 'dialog');
        wrap.setAttribute('aria-modal', 'true');
        wrap.setAttribute('aria-labelledby', 'imppk-pub-title');
        var box = el('div', 'imp-help-box');
        var head = el('div', 'imp-help-head');
        var h = el('h2', '', 'Publish to Downloads');
        h.id = 'imppk-pub-title';
        var x = el('button', 'imp-help-close');
        x.type = 'button';
        x.setAttribute('aria-label', 'Close');
        x.appendChild(icon('fa-xmark'));
        head.appendChild(h);
        head.appendChild(x);
        var body = el('div', 'imp-help-body');
        box.appendChild(head);
        box.appendChild(body);
        wrap.appendChild(box);

        cur = {
            el: wrap, box: box, body: body, opts: opts, busy: false, items: [],
            opener: doc.activeElement, overflow: doc.documentElement.style.overflow
        };
        x.addEventListener('click', function () { if (cur && !cur.busy) close(); });
        wrap.addEventListener('mousedown', function (ev) { if (ev.target === wrap && cur && !cur.busy) close(); });
        doc.body.appendChild(wrap);
        doc.documentElement.style.overflow = 'hidden';
        doc.addEventListener('keydown', onKey, true);

        var wait = el('p', 'imp-hint', 'Checking whether this design is in your Press Kit already…');
        wait.setAttribute('role', 'status');
        body.appendChild(wait);
        x.focus();

        var Api = api();
        if (!Api) { renderError('This page cannot publish to the Press Kit. Reload it and try again.'); return; }
        var mine = cur;
        Api.post('ImpPressAjax/designitems', { scope: String(opts.scope || ''), design_id: Number(opts.designId) || 0 }).then(function (r) {
            if (cur !== mine) return;
            mine.items = Array.isArray(r.items) ? r.items : [];
            renderForm();
        }, function (e) {
            if (cur !== mine) return;
            renderError((e && e.message) || FAILED);
        });
    }

    // -------------------------------------------------------------------
    // The sheet's body
    // -------------------------------------------------------------------

    function renderError(text) {
        if (!cur) return;
        cur.body.textContent = '';
        var msg = el('div', 'imp-msg imp-msg-error', text);
        msg.setAttribute('role', 'alert');
        cur.body.appendChild(msg);
        var actions = el('div', 'imp-form-actions');
        var shut = button('imp-btn-secondary', 'Close');
        shut.addEventListener('click', close);
        actions.appendChild(shut);
        cur.body.appendChild(actions);
        shut.focus();
    }

    var uid = 0;
    function field(form, label, input, opt) {
        uid++;
        input.id = 'imppk-pub-f' + uid;
        var l = el('label', 'imp-label', label);
        l.htmlFor = input.id;
        if (opt) {
            l.appendChild(doc.createTextNode(' '));
            l.appendChild(el('span', 'imp-label-opt', opt));
        }
        form.appendChild(l);
        form.appendChild(input);
        return input;
    }

    function textInput(name, max, value, placeholder) {
        var i = el('input', 'imp-input');
        i.type = 'text';
        i.name = name;
        i.maxLength = max;
        i.value = value || '';
        if (placeholder) i.placeholder = placeholder;
        return i;
    }

    function radio(fs, name, value, label, checked) {
        var l = el('label', 'imp-check');
        var r = el('input');
        r.type = 'radio';
        r.name = name;
        r.value = String(value);
        r.checked = !!checked;
        l.appendChild(r);
        l.appendChild(el('span', '', label));
        fs.appendChild(l);
        return r;
    }

    function renderForm() {
        var c = cur;
        if (!c) return;
        var o = c.opts;
        var title = String(o.title || '').trim();
        c.body.textContent = '';
        var form = el('form', 'imppk-sheet-form');
        form.noValidate = true;
        c.form = form;

        var update = c.items.length > 0;
        if (update) {
            form.appendChild(el('p', 'imppk-sheet-lede',
                'This design is in your Press Kit already. Publishing adds a new version: its download link stays the same and serves the new PDF.'));
            var fs = el('fieldset', 'imp-fieldset');
            var lg = el('legend', 'imp-label', 'Update');
            fs.appendChild(lg);
            c.items.forEach(function (it, i) {
                radio(fs, 'item_id', Number(it.item_id) || 0,
                    '“' + String(it.title || '') + '” — version ' + ((Number(it.version) || 0) + 1), i === 0);
            });
            if (c.items.length > 1) form.appendChild(fs);
            field(form, 'What changed?', textInput('note', 200, '', 'Updated from Print Studio'), '(optional)');
        } else {
            form.appendChild(el('p', 'imppk-sheet-lede',
                'Saves a PDF of this design in your Press Kit, where your team, players or the press can download it.'));
            field(form, 'Title', textInput('title', 160, title, ''));
            field(form, 'One-line description', textInput('summary', 240, '', 'Our spring recruiting flyer, ready to print'));
            var aud = el('fieldset', 'imp-fieldset');
            aud.appendChild(el('legend', 'imp-label', 'Who can download it'));
            radio(aud, 'audience', 'team', 'IMP team — only your Marketing team', true);
            radio(aud, 'audience', 'players', 'Players — anyone signed in to the ORK', false);
            radio(aud, 'audience', 'public', isManager()
                ? 'Public — on your press page, for anyone'
                : 'Public (an officer will need to approve)', false);
            form.appendChild(aud);
        }

        var err = el('div', 'imp-msg imp-msg-error');
        err.setAttribute('role', 'alert');
        err.hidden = true;
        form.appendChild(err);
        var prog = el('div', 'imp-progress');
        prog.hidden = true;
        var bar = el('span');
        prog.appendChild(bar);
        form.appendChild(prog);

        var actions = el('div', 'imp-form-actions');
        var go = button('imp-btn-primary', update ? 'Publish new version' : 'Publish', 'fa-file-arrow-up');
        go.type = 'submit';
        var cancel = button('imp-btn-secondary', 'Cancel');
        actions.appendChild(go);
        actions.appendChild(cancel);
        form.appendChild(actions);
        c.body.appendChild(form);

        cancel.addEventListener('click', function () { if (!c.busy) close(); });
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            submit(c, form, go, err, prog, bar, update);
        });
        var firstInput = form.querySelector('input[name="title"], input[name="note"]');
        if (firstInput) firstInput.focus();
    }

    function val(form, name) {
        var n = form.elements.namedItem(name);
        return n && typeof n.value === 'string' ? n.value.trim() : '';
    }

    function showErr(err, text) {
        err.textContent = text || '';
        err.hidden = !text;
    }

    function setBusy(c, btn, on) {
        c.busy = !!on;
        btn.disabled = !!on;
        if (on) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }

    function submit(c, form, go, err, prog, bar, update) {
        if (c.busy || cur !== c) return;
        var o = c.opts;
        showErr(err, '');
        var fields = {
            scope: String(o.scope || ''),
            design_id: Number(o.designId) || 0,
            design_rev: Number(o.rev) || 0,
            photo_ids: JSON.stringify((Array.isArray(o.photoIds) ? o.photoIds : []).map(Number).filter(function (n) { return n > 0; })),
            item_id: 0
        };
        if (update) {
            var picked = form.querySelector('input[name="item_id"]:checked');
            fields.item_id = Number(picked ? picked.value : (c.items[0] && c.items[0].item_id)) || 0;
            fields.note = val(form, 'note');
        } else {
            fields.title = val(form, 'title');
            fields.summary = val(form, 'summary');
            var aud = form.querySelector('input[name="audience"]:checked');
            fields.audience = aud ? aud.value : 'team';
            if (!fields.title) { showErr(err, 'Add a title.'); form.elements.namedItem('title').focus(); return; }
            if (!fields.summary) { showErr(err, 'Add a one-line description.'); form.elements.namedItem('summary').focus(); return; }
        }
        if (!fields.design_id || !fields.design_rev) { showErr(err, 'Save the design first.'); return; }
        var Api = api();
        if (!Api) { showErr(err, FAILED); return; }

        setBusy(c, go, true);
        Promise.resolve().then(function () {
            return typeof o.getPdf === 'function' ? o.getPdf() : null;
        }).then(function (pdf) {
            if (!pdf || typeof pdf.size !== 'number' || pdf.size <= 0) throw new Error("The PDF couldn't be made. Please try again.");
            if (pdf.size > PDF_MAX) throw new Error(PDF_TOO_BIG);
            var fd = new root.FormData();
            fd.append('file', pdf, 'design.pdf');
            Object.keys(fields).forEach(function (k) { fd.append(k, String(fields[k])); });
            prog.hidden = false;
            return Api.upload('ImpPressAjax/publishdesign', fd, function (frac) {
                bar.style.width = Math.round(Math.max(0, Math.min(1, frac)) * 100) + '%';
            });
        }).then(function (r) {
            if (cur !== c) return;
            setBusy(c, go, false);
            renderDone(c, r, update);
            if (typeof o.onDone === 'function') {
                try { o.onDone(r); } catch (e) { /* the host's callback never breaks the sheet */ }
            }
        }, function (e) {
            if (cur !== c) return;
            setBusy(c, go, false);
            prog.hidden = true;
            showErr(err, (e && e.message) || FAILED);
        });
    }

    function renderDone(c, r, update) {
        c.body.textContent = '';
        var box = el('div', 'imppk-sheet-done');
        box.setAttribute('role', 'status');
        var v = Number(r && r.version) || 1;
        box.appendChild(el('p', 'imp-msg imp-msg-ok', update || v > 1
            ? 'Published as version ' + v + '. The download link now serves it.'
            : 'Published to your Press Kit.'));
        if (r && r.notice) box.appendChild(el('p', 'imp-hint', String(r.notice)));
        var actions = el('div', 'imp-form-actions');
        if (r && r.edit_url) {
            var openKit = el('a', 'imp-btn imp-btn-secondary');
            openKit.href = String(r.edit_url);
            openKit.appendChild(icon('fa-newspaper'));
            openKit.appendChild(el('span', '', 'Open in the Press Kit'));
            actions.appendChild(openKit);
        }
        var done = button('imp-btn-primary', 'Done');
        done.addEventListener('click', close);
        actions.appendChild(done);
        box.appendChild(actions);
        c.body.appendChild(box);
        done.focus();
    }

    root.ImpPressPublish = { open: open, close: close };
})(typeof window !== 'undefined' ? window : this);
