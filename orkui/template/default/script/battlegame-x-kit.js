/*
 * CA-09 park prop kit. Two jobs:
 *   1. the kit page (#bgx-kit): everyone signed in sees what a park has; officers who can sign players in add, change and remove rows;
 *   2. the suggestions panel: the client slot suggest_filters pre-ticks "Props we have" from the park's kit (once per park per page,
 *      and only while the panel has no props chosen), so games the park cannot stage are not offered.
 * Every server string goes in with textContent or .value. Pure helpers are exported for node tests.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    // ------------------------------------------------------------------ pure helpers

    /** The prop kinds a kit holds, in first-seen order, each once. */
    function kindsOf(items) {
        var out = [];
        (items || []).forEach(function (it) { if (it && it.kind && out.indexOf(it.kind) < 0) out.push(it.kind); });
        return out;
    }
    /** The panel's props list for a kit, unless the user has already chosen some. Returns the list to set, or null to leave it. */
    function preTick(current, items) {
        if (current && current.length) return null;
        var k = kindsOf(items);
        return k.length ? k : null;
    }
    /** The rows to send: drop blank rows, quantity digits only ('' = some). */
    function rowsPayload(rows) {
        return rows.filter(function (r) { return String(r.label || '').trim() !== ''; }).map(function (r) {
            return { kind: r.kind, label: String(r.label).trim(), quantity: String(r.quantity === null || r.quantity === undefined ? '' : r.quantity).replace(/[^0-9]/g, ''), note: String(r.note || '').trim() };
        });
    }
    /** What the suggestions panel says about the park's kit: {text, link}, or null to say nothing. An empty kit is only an officer's business. */
    function kitNote(kit, ticked) {
        if (kindsOf(kit.items).length) return { text: ticked ? 'Props we have are ticked from your park\'s kit. ' : 'Your park keeps a kit. ', link: 'See the kit' };
        return kit.canEdit ? { text: '', link: 'Tell us what props your park has' } : null;
    }
    function quantityLabel(q) { return q === null || q === undefined ? 'some' : String(q); }
    /** How a save answer should be treated: ok | stale (someone else saved first) | csrf | error. */
    function outcome(r) {
        if (!r) return 'error';
        if (r.status === 0) return 'ok';
        if (r.stale) return 'stale';
        return r.csrf ? 'csrf' : 'error';
    }
        var STALE_BODY = 'This kit was changed somewhere else. Reload to see the latest list, then make your change again.';

    // ------------------------------------------------------------------ plumbing

    function el(doc, tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    function call(win, cfg, action, fields) {
        var fd = new win.FormData();
        Object.keys(fields).forEach(function (k) {
            var v = fields[k];
            if (v === null || v === undefined || v === '') return;
            fd.append(k, typeof v === 'object' ? JSON.stringify(v) : v);
        });
        return win.fetch(cfg.uir + 'BattleGameXAjax/' + action, { method: 'POST', body: fd, headers: { 'X-CSRF-Token': cfg.csrf || '' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { status: 1, error: 'Could not reach the server.' }; });
    }


    // ------------------------------------------------------------------ the kit page

    function kitPage(win, cfg, box) {
        var doc = win.document;
        var kinds = cfg.kinds || [];
        var kindName = {};
        kinds.forEach(function (k) { kindName[k[0]] = k[1]; });
        var rows = (cfg.items || []).map(function (r) { return { kind: r.kind, label: r.label, quantity: r.quantity, note: r.note }; });
        var dirty = false;
        var token = cfg.token === undefined || cfg.token === null ? '' : String(cfg.token);
        var status = el(doc, 'p', 'bgx-kit-msg'); status.setAttribute('role', 'status');
        // The page may not carry the token: fetch the kit once so a save can be checked against what was loaded.
        if (token === '' && cfg.canEdit) {
            call(win, cfg, 'kit_get', { park_id: cfg.park.id }).then(function (r) {
                if (r && r.status === 0 && !dirty) {
                    token = String(r.token || '');
                    rows = (r.items || []).map(function (x) { return { kind: x.kind, label: x.label, quantity: x.quantity, note: x.note }; });
                    draw();
                }
            });
        }
        function stale() {
            dirty = false;
            if (win.orkAlert) { win.orkAlert({ title: 'Changed elsewhere', body: STALE_BODY, confirmLabel: 'Reload' }).then(function () { win.location.reload(); }); return; }
            status.textContent = STALE_BODY + ' Reload the page.'; status.className = 'bgx-kit-msg bgx-kit-bad';
        }

        function draw() {
            box.textContent = '';
            if (!cfg.canEdit) {
                if (!rows.length) { box.appendChild(win.BglShell.empty(doc, 'fa-box-open', 'No props listed yet.', 'The park\'s officers keep this list. When they add props, games that need them are offered first in the suggestions.')); return; }
                var t = win.BglShell.table(['Name', 'Kind', 'How many', 'Note'], rows.map(function (r) {
                    return [r.label, kindName[r.kind] || r.kind, { text: quantityLabel(r.quantity), sort: r.quantity === null || r.quantity === undefined ? 0 : r.quantity }, r.note || ''];
                }));
                box.appendChild(t);
                win.BglShell.sortable(t);
                return;
            }
            var ul = el(doc, 'ul', 'bgx-kit-rows');
            if (rows.length) {
                // Column headings for the eye; each box carries its own aria-label.
                var hd = el(doc, 'li', 'bgx-kit-row bgx-kit-head'); hd.setAttribute('aria-hidden', 'true');
                ['Kind', 'Name', 'How many', 'Note', ''].forEach(function (x) { hd.appendChild(el(doc, 'span', '', x)); });
                ul.appendChild(hd);
            }
            rows.forEach(function (r, i) {
                var li = el(doc, 'li', 'bgx-kit-row');
                var kind = el(doc, 'select', 'bgx-kit-input'); kind.setAttribute('aria-label', 'Prop ' + (i + 1) + ': kind');
                kinds.forEach(function (k) { var o = el(doc, 'option', '', k[1]); o.value = k[0]; if (k[0] === r.kind) o.selected = true; kind.appendChild(o); });
                kind.addEventListener('change', function () { r.kind = kind.value; dirty = true; });
                var label = el(doc, 'input', 'bgx-kit-input'); label.type = 'text'; label.maxLength = 60; label.value = r.label; label.placeholder = 'Name'; label.setAttribute('aria-label', 'Prop ' + (i + 1) + ': name');
                label.addEventListener('input', function () { r.label = label.value; dirty = true; });
                var qty = el(doc, 'input', 'bgx-kit-input bgx-kit-qty'); qty.type = 'text'; qty.inputMode = 'numeric'; qty.maxLength = 4; qty.value = r.quantity === null || r.quantity === undefined ? '' : String(r.quantity);
                qty.placeholder = 'How many (blank: some)'; qty.setAttribute('aria-label', 'Prop ' + (i + 1) + ': how many');
                qty.addEventListener('input', function () { r.quantity = qty.value; dirty = true; });
                var note = el(doc, 'input', 'bgx-kit-input'); note.type = 'text'; note.maxLength = 200; note.value = r.note || ''; note.placeholder = 'Note (where it lives)'; note.setAttribute('aria-label', 'Prop ' + (i + 1) + ': note');
                note.addEventListener('input', function () { r.note = note.value; dirty = true; });
                var rm = el(doc, 'button', 'bgl-btn', 'Remove'); rm.type = 'button'; rm.setAttribute('aria-label', 'Remove prop ' + (i + 1) + (r.label ? ' (' + r.label + ')' : ''));
                rm.addEventListener('click', function () { rows.splice(i, 1); dirty = true; draw(); });
                [kind, label, qty, note, rm].forEach(function (n) { li.appendChild(n); });
                ul.appendChild(li);
            });
            box.appendChild(ul);
            if (!rows.length) box.appendChild(win.BglShell.empty(doc, 'fa-box-open', 'No props listed yet.', 'Add what your park owns: flags, cones, walls, a horn. Then save the kit.'));
            if (cfg.canEdit) {
                var act = el(doc, 'div', 'bgx-kit-actions');
                var add = el(doc, 'button', 'bgl-btn', 'Add a prop'); add.type = 'button';
                add.addEventListener('click', function () {
                    if (rows.length >= cfg.max) { status.textContent = 'A kit holds at most ' + cfg.max + ' rows.'; status.className = 'bgx-kit-msg bgx-kit-bad'; return; }
                    rows.push({ kind: kinds.length ? kinds[0][0] : 'other', label: '', quantity: '', note: '' }); dirty = true; draw();
                });
                var save = el(doc, 'button', 'bgl-btn bgl-btn-primary', 'Save the kit'); save.type = 'button';
                save.addEventListener('click', function () {
                    save.disabled = true;
                    call(win, cfg, 'kit_save', { park_id: cfg.park.id, items: rowsPayload(rows), token: token }).then(function (r) {
                        save.disabled = false;
                        if (outcome(r) === 'stale') { stale(); return; }
                        if (r.status === 0) {
                            if (r.token) token = String(r.token); rows = rowsPayload(rows).map(function (x) { return { kind: x.kind, label: x.label, quantity: x.quantity === '' ? null : Number(x.quantity), note: x.note }; }); dirty = false; draw(); status.textContent = 'Saved.'; status.className = 'bgx-kit-msg'; return; }
                        status.textContent = r.csrf ? 'Your session expired. Reload the page and try again.' : (r.error || 'Could not save.'); status.className = 'bgx-kit-msg bgx-kit-bad';
                    });
                });
                act.appendChild(add); act.appendChild(save);
                box.appendChild(act);
                if (dirty) box.appendChild(el(doc, 'p', 'bgx-kit-muted', 'Unsaved changes.'));
            }
            box.appendChild(status);
        }
        // Edits are held until "Save the kit": ask before leaving with them unsaved.
        win.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
        draw();
    }

    // ------------------------------------------------------------------ the suggestions panel

    function panel(win) {
        if (!win.BglSlots || typeof win.BglSlots.register !== 'function') return;
        var doc = win.document;
        var kits = {};        // park id -> {state: 'loading'|'done', items}
        var applied = {};     // park id -> true once pre-ticked
        win.BglSlots.register('suggest_filters', function (ctx, host) {
            var park = ctx && ctx.park_id;
            if (!park || !ctx.state || !ctx.data || !ctx.data.csrf) return;   // signed out: no kit
            var panelEl = host.closest ? host.closest('[data-base]') : null;
            var cfg = { uir: panelEl ? panelEl.getAttribute('data-base') : '', csrf: ctx.data.csrf };
            function note(k) {
                var said = kitNote(k, applied[park]);
                if (!said) return;
                var p = el(doc, 'p', 'bgx-kit-note bgx-kit-muted', said.text);
                var a = el(doc, 'a', '', said.link); a.href = cfg.uir + 'BattleGameX/kit/' + encodeURIComponent(String(park));
                p.appendChild(a);
                host.appendChild(p);
            }
            var k = kits[park];
            if (k && k.state === 'done') { note(k); return; }
            if (k) { k.ctx = ctx; k.host = host; return; }   // loading: the answer goes to the newest draw
            var pending = kits[park] = { state: 'loading', items: [], canEdit: false, ctx: ctx, host: host };
            call(win, cfg, 'kit_get', { park_id: park }).then(function (r) {
                kits[park] = { state: 'done', items: r.status === 0 ? (r.items || []) : [], canEdit: r.status === 0 && !!r.can_edit };
                ctx = pending.ctx;
                host = pending.host;
                var set = preTick(ctx.state.props, kits[park].items);
                if (set && !applied[park]) {
                    applied[park] = true;
                    ctx.state.props.length = 0;
                    set.forEach(function (x) { ctx.state.props.push(x); });
                    if (typeof ctx.refresh === 'function') ctx.refresh();
                } else if (host.isConnected) {
                    note(kits[park]);
                }
            });
        });
    }

    function start(win) {
        var doc = win.document;
        var box = doc.getElementById('bgx-kit');
        if (box && win.BglKit) kitPage(win, win.BglKit, box);
        panel(win);
    }

    return { kindsOf: kindsOf, preTick: preTick, kitNote: kitNote, rowsPayload: rowsPayload, quantityLabel: quantityLabel, outcome: outcome, start: start };
}));
