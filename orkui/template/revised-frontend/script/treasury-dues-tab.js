/* =====================================================================
   Treasury — Dues tab: what is owed, payments between park and kingdom,
   and the dues and money that are out of step. Markup is in
   Treasury_dues.tpl; the shared layer is window.TrPage (Treasury_index.tpl).
   ===================================================================== */
(function () {
    'use strict';

    var page = window.TrPage;
    if (!page || !document.getElementById('tr-d-main')) { return; }
    var cfg = page.cfg, $id = page.$id;
    var money = window.RpFmt.money, fmtDate = window.RpFmt.date, esc = window.RpFmt.escape;
    var isPark = cfg.ownerType === 'park';
    var AMOUNT_RE = /^(\d+\.?\d{0,2}|\.\d{1,2})$/;
    var DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

    var WRONG = {
        dues_unbooked: 'Active dues with no money recorded',
        entry_voided: 'Entry voided, dues still active',
        dues_revoked: 'Dues revoked, money still counted',
        entry_no_dues: 'A Dues entry with no dues record'
    };
    var REASONS = [['free', 'Free dues'], ['counted', 'Already counted'], ['other', 'Other']];

    function serverToday() { return new Date(Date.now() + cfg.utcOffset * 1000).toISOString().slice(0, 10); }
    function day(s) { return String(s || '').slice(0, 10); }
    function openingDate() { return day(cfg.openingDate); }
    function methodLabel(m) { return (cfg.methods && cfg.methods[m]) || m || ''; }
    function nameOf(item) { return item.Persona || 'Player #' + item.MundaneId; }
    function playerLink(item) {
        return item.MundaneId > 0
            ? '<a href="' + esc(cfg.uir + 'Player/profile/' + Number(item.MundaneId)) + '">' + esc(nameOf(item)) + '</a>'
            : esc(nameOf(item));
    }
    function postDues(action, data, fallback) {
        return page.request(cfg.duesAjax + action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(data).toString()
        }, fallback);
    }
    /* A change was made: say so and reload everything it can affect. */
    function done(message) {
        page.toast(message);
        return page.refreshAll();
    }
    function warn(e) { page.toast(e.message, { warn: true }); }
    function getDues(action) { return page.request(cfg.duesAjax + action, null, 'This could not be loaded.'); }

    /* ---- tables ---- */
    function hasTables() { return !!(window.jQuery && window.jQuery.fn.DataTable); }
    function byText(text, html) {
        return function (d, type, r) { return type === 'display' ? html(r) : String(text(r)).toLowerCase(); };
    }
    function amountCol(key, show) {
        return { data: null, type: 'num', className: 'rp-num', render: function (d, type, r) {
            return type === 'display' ? (show ? show(r) : money(r[key])) : Number(r[key]) || 0;
        } };
    }
    function dateCol(key, className) {
        return { data: null, className: className || '', render: function (d, type, r) {
            return type === 'display' ? esc(fmtDate(r[key])) : day(r[key]);
        } };
    }
    var tables = {};
    /* Draw rows into #id, or the empty message in its place. */
    function draw(id, rows, emptyText, options, labels) {
        var state = id + '-state', wrap = id + '-wrap';
        if (!rows.length) {
            if (tables[id]) { tables[id].clear().draw(); }
            page.showState(state, wrap, emptyText);
            return;
        }
        if (!hasTables()) {
            page.showState(state, wrap, 'The table could not load. Reload the page to try again.', { error: true });
            return;
        }
        page.showState(state, wrap, null);
        if (!tables[id]) {
            tables[id] = window.jQuery('#' + id).DataTable(Object.assign({}, page.DT_BASE, {
                language: Object.assign({ info: '_START_ to _END_ of _TOTAL_', infoEmpty: '' }, page.DT_LANG),
                createdRow: function (tr) { page.labelCells(tr, labels, true); }
            }, options));
        }
        tables[id].clear().rows.add(rows).draw(false);
    }

    /* =====================================================
       Needs attention
       ===================================================== */
    var items = [], entries = {}, selected = {}, attSeq = 0, attFailed = false;

    function duesText(r) {
        if (r.Kind === 'entry_no_dues') { return 'None'; }
        if (r.Lifetime) { return 'Lifetime from ' + fmtDate(r.DuesFrom); }
        return fmtDate(r.DuesFrom) + ' to ' + fmtDate(r.DuesUntil);
    }
    function attAmount(r) {
        if (r.Amount != null) { return money(r.Amount); }
        return r.SuggestedAmount != null ? '<span class="rp-wr-muted">' + money(r.SuggestedAmount) + ' suggested</span>' : '';
    }
    function playerCell(r) {
        var pick = r.Kind === 'dues_unbooked'
            ? '<label class="tr-d-pick"><input type="checkbox" data-dues="' + Number(r.DuesId) + '"' +
                (selected[r.DuesId] ? ' checked' : '') + ' aria-label="Select ' + esc(nameOf(r)) + ', ' + esc(duesText(r)) + '"></label>'
            : '';
        return pick ? '<span class="tr-d-who">' + pick + playerLink(r) + '</span>' : playerLink(r);
    }
    function menuCell(r) {
        return '<button class="rp-row-menu-btn" type="button" data-rp-row-menu data-key="' + r._key + '" aria-haspopup="menu" aria-expanded="false" ' +
            'aria-label="Actions for ' + esc(nameOf(r)) + '"><i class="fas fa-ellipsis-h" aria-hidden="true"></i></button>';
    }
    var ATT_OPTIONS = {
        order: [],   // the server's order: newest unrecorded dues first
        columns: [
            { data: null, className: 'rp-td-primary', render: byText(nameOf, playerCell) },
            { data: null, render: byText(function (r) { return WRONG[r.Kind] || ''; }, function (r) { return esc(WRONG[r.Kind] || r.Kind); }) },
            { data: null, render: function (d, type, r) { return type === 'display' ? esc(duesText(r)) : day(r.DuesFrom || r.EntryDate); } },
            { data: null, type: 'num', className: 'rp-num', render: function (d, type, r) {
                return type === 'display' ? attAmount(r) : Number(r.Amount != null ? r.Amount : r.SuggestedAmount) || 0;
            } },
            { data: null, className: 'rp-col-actions', render: function (d, type, r) { return type === 'display' ? menuCell(r) : ''; } }
        ],
        columnDefs: [{ targets: 'rp-col-actions', orderable: false }]
    };
    var ATT_LABELS = ['Player', 'What\u2019s wrong', 'Dues', 'Amount', ''];

    function unbooked() { return items.filter(function (r) { return r.Kind === 'dues_unbooked'; }); }
    function selectedIds() { return Object.keys(selected).filter(function (k) { return selected[k]; }); }
    function syncBulk() {
        var all = unbooked(), n = selectedIds().length;
        $id('tr-d-bulk').hidden = !all.length;
        $id('tr-d-all').checked = !!all.length && n === all.length;
        $id('tr-d-all').indeterminate = n > 0 && n < all.length;
        $id('tr-d-all-label').textContent = n ? n + ' selected' : 'Select all';
        $id('tr-d-mark').disabled = !n;
    }
    function setCount(n, more) {
        var badge = $id('tr-dues-count');
        badge.textContent = n ? n + (more ? '+' : '') : '';
        badge.hidden = !n;
    }

    function renderAttention(d) {
        $id('tr-d-none').hidden = d.InUse !== false;
        $id('tr-d-main').hidden = d.InUse === false;
        items = d.Items || [];
        items.forEach(function (r, i) { r._key = i; });
        var keep = {};
        unbooked().forEach(function (r) { if (selected[r.DuesId]) { keep[r.DuesId] = true; } });
        selected = keep;
        setCount(d.Count || 0, d.Truncated);
        $id('tr-d-truncated').hidden = !d.Truncated;
        $id('tr-d-truncated').textContent = d.Truncated ? 'Only the newest unrecorded dues are listed. More appear as you clear these.' : '';
        draw('tr-d-att', items, 'Nothing needs attention.', ATT_OPTIONS, ATT_LABELS);
        syncBulk();
    }

    function loadAttention() {
        var seq = ++attSeq;
        return getDues('attention').then(function (d) {
            if (seq !== attSeq) { return; }
            attFailed = false;
            renderAttention(d);
            loadEntries(d.Items || [], seq);
        }).catch(function (e) {
            if (seq !== attSeq) { return; }
            attFailed = true;
            $id('tr-d-none').hidden = true;
            $id('tr-d-main').hidden = false;
            $id('tr-d-bulk').hidden = true;
            $id('tr-d-truncated').hidden = true;
            setCount(0);
            page.showState('tr-d-att-state', 'tr-d-att-wrap', e.message, { error: true, action: { label: 'Try again', onClick: retryAttention } });
        });
    }
    function retryAttention() {
        page.showState('tr-d-att-state', 'tr-d-att-wrap', 'Loading\u2026');
        loadAttention();
    }

    /* The items name their entry by id only; the ledger has its date and method. */
    function loadEntries(list, seq) {
        entries = {};
        if (!list.some(function (r) { return r.MatchEntryId || r.Kind === 'entry_no_dues'; })) { return; }
        page.getJson('ledger', { category: 'dues', page: 1, per: 100000 }, 'The ledger could not be loaded.').then(function (d) {
            if (seq !== attSeq) { return; }
            (d.Rows || []).forEach(function (r) { entries[r.Id] = r; });
        }).catch(function () {});   // the menu then names the entry without its date
    }

    function rowActions(trigger) {
        var r = items[trigger.getAttribute('data-key')];
        if (!r) { return []; }
        if (r.Kind === 'dues_unbooked') {
            var match = r.MatchEntryId ? entries[r.MatchEntryId] : null;
            var list = [
                !r.MatchEntryId ? null : { label: match ? 'Link entry of ' + fmtDate(match.Date) : 'Link the matching entry', icon: 'fa-link',
                    onClick: function () { linkEntry(r); } },
                { label: 'Add entry', icon: 'fa-plus', onClick: function (t) { openBook(r, t); } },
                { divider: true }
            ];
            REASONS.forEach(function (x) {
                list.push({ label: 'Mark as ' + x[1].toLowerCase(), icon: 'fa-check', onClick: function () { settle([r.DuesId], x[0], nameOf(r)); } });
            });
            return list;
        }
        if (r.Kind === 'entry_voided') {
            return [
                { label: 'Restore entry', icon: 'fa-rotate-left', onClick: function () { restore(r); } },
                { label: 'Revoke dues', icon: 'fa-ban', danger: true, onClick: function () { revokeDues(r); } },
                { label: 'Keep as is', icon: 'fa-check', onClick: function () { keep(r); } }
            ];
        }
        if (r.Kind === 'dues_revoked') {
            return [
                { label: 'Void entry', icon: 'fa-ban', danger: true, onClick: function () { voidEntry(r); } },
                { label: 'Record refund', icon: 'fa-rotate-left', disabled: r.RefundVoided,
                    tip: r.RefundVoided ? 'An earlier refund was voided. Restore it in the ledger instead.' : '',
                    onClick: function (t) { openRefund(r, t); } },
                { label: 'Keep as is', icon: 'fa-check', onClick: function () { keep(r); } }
            ];
        }
        return [
            { label: 'Record the dues', icon: 'fa-receipt', onClick: function (t) { recordFor(r, t); } },
            { label: 'Edit the entry', icon: 'fa-pen', onClick: function (t) { page.openEdit(r.EntryId, t); } }
        ];
    }

    /* ---- fixes ---- */
    function linkEntry(r) {
        postDues('book', { dues_id: r.DuesId, link_entry_id: r.MatchEntryId }, 'The entry could not be linked.')
            .then(function () { return done('Linked the entry to ' + nameOf(r) + '\u2019s dues.'); })
            .catch(warn);
    }
    function confirmThen(title, bodyHtml, label, danger, run) {
        window.RpModal.confirm({ title: title, bodyHtml: bodyHtml, confirmLabel: label, danger: danger, onConfirm: run });
    }
    function about(r) {
        return '<p style="margin:0 0 10px"><strong>' + esc(nameOf(r)) + '</strong>, ' + esc(duesText(r)) +
            (r.Amount != null ? ', ' + esc(money(r.Amount)) : '') + '</p>';
    }
    function settle(ids, reason, who) {
        if (!ids.length) { return; }
        var label = REASONS.filter(function (x) { return x[0] === reason; })[0][1].toLowerCase();
        var what = who ? who + '\u2019s dues' : ids.length + ' dues record' + (ids.length === 1 ? '' : 's');
        confirmThen('Mark as ' + label + '?',
            '<p style="margin:0"><strong>' + esc(what) + '</strong> will be marked as needing no entry and leave this list. This can\u2019t be undone here.</p>',
            'Mark as ' + label, false, function () {
                postDues('settle', { dues_ids: ids.join(','), reason: reason }, 'The dues could not be marked.').then(function (d) {
                    selected = {};
                    var n = d && d.Settled != null ? d.Settled : ids.length;
                    var skipped = d && d.Skipped ? ' ' + d.Skipped + ' had already been dealt with.' : '';
                    return done('Marked ' + n + ' as ' + label + '.' + skipped);
                }).catch(warn);
            });
    }
    function restore(r) {
        postDues('restoreentry', { id: r.EntryId }, 'The entry could not be restored.')
            .then(function () { return done('Restored the entry for ' + nameOf(r) + '.'); })
            .catch(warn);
    }
    function revokeDues(r) {
        confirmThen('Revoke these dues?', about(r) + '<p style="margin:0">The entry is already voided, so the money doesn\u2019t change.</p>',
            'Revoke dues', true, function () {
                postDues('revoke', { dues_id: r.DuesId, money: '' }, 'The dues could not be revoked.')
                    .then(function () { return done('Revoked ' + nameOf(r) + '\u2019s dues.'); })
                    .catch(warn);
            });
    }
    function voidEntry(r) {
        confirmThen('Void this entry?', about(r) + '<p style="margin:0">It leaves the balance, but the entry and its history stay on record.</p>',
            'Void entry', true, function () {
                postDues('revoke', { dues_id: r.DuesId, money: 'void' }, 'The entry could not be voided.').then(function (d) {
                    return done(d && d.Money === 'void' ? 'Voided the entry for ' + nameOf(r) + '.' : 'The money was left as it is.');
                }).catch(warn);
            });
    }
    function keep(r) {
        confirmThen('Keep as is?', about(r) + '<p style="margin:0">Nothing changes, and this leaves the list.</p>',
            'Keep as is', false, function () {
                postDues('keep', { dues_id: r.DuesId }, 'This could not be saved.')
                    .then(function () { return done('Kept as is.'); })
                    .catch(warn);
            });
    }
    function recordFor(r, opener) {
        var entry = entries[r.EntryId] || {};
        document.dispatchEvent(new CustomEvent('tr:record-dues', { detail: { opener: opener, rows: [{
            MundaneId: r.MundaneId, Persona: nameOf(r), LinkEntryId: r.EntryId, Amount: r.Amount,
            PaidOn: day(r.EntryDate), Method: entry.PaymentMethod || ''
        }] } }));
    }

    /* =====================================================
       Small dialogs
       o: {title, intro, submit, opener, fields: [{name, label, type: 'amount'|'date'|'method'|'text', value, min, max}],
           send(values, extra) -> promise, success(detail), ask?(detail, resend)}
       ===================================================== */
    var dialogSeq = 0;
    function formDialog(o) {
        var id = 'tr-dd-' + (++dialogSeq);
        var ov = document.createElement('div');
        ov.className = 'rp-modal-overlay';
        ov.setAttribute('aria-hidden', 'true');
        var fields = o.fields.map(function (f) {
            var fid = id + '-' + f.name, control;
            if (f.type === 'method') {
                control = '<select class="rp-select" id="' + fid + '" name="' + f.name + '"><option value="">Select\u2026</option>' +
                    Object.keys(cfg.methods || {}).map(function (k) {
                        return '<option value="' + esc(k) + '"' + (k === f.value ? ' selected' : '') + '>' + esc(cfg.methods[k]) + '</option>';
                    }).join('') + '</select>';
            } else {
                control = '<input class="rp-input" type="text" id="' + fid + '" name="' + f.name + '" value="' + esc(f.value) + '"' +
                    (f.type === 'amount' ? ' inputmode="decimal" placeholder="0.00"' : '') +
                    (f.type === 'date' ? ' placeholder="Select date"' : '') +
                    (f.type === 'text' ? ' maxlength="64" placeholder="Check / receipt #"' : '') + '>';
            }
            return '<div class="rp-field"><label class="rp-label" for="' + fid + '">' + esc(f.label) + '</label>' + control +
                '<div class="rp-field-err" id="' + fid + '-err" data-err="' + f.name + '"></div></div>';
        }).join('');
        ov.innerHTML =
            '<div class="rp-modal" role="dialog" aria-modal="true" aria-labelledby="' + id + '-title">' +
            '<div class="rp-modal-head"><h2 id="' + id + '-title">' + esc(o.title) + '</h2>' +
            '<button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button></div>' +
            '<form autocomplete="off" novalidate><div class="rp-modal-body">' +
            (o.intro ? '<p class="tr-d-intro">' + esc(o.intro) + '</p>' : '') +
            '<div class="tr-d-ask" role="alert"></div>' + fields +
            (o.note ? '<p class="tr-d-note" data-note role="status" hidden></p>' : '') +
            '<div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div></div>' +
            '<div class="rp-modal-foot"><button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>' +
            '<button class="rp-btn rp-btn-primary" type="submit">' + esc(o.submit) + '</button></div></form></div>';
        document.body.appendChild(ov);

        var form = ov.querySelector('form'), save = form.querySelector('[type="submit"]'), ask = ov.querySelector('.tr-d-ask');
        var inputs = {}, pickers = [], validators = {}, closed = false, saving = false;
        o.fields.forEach(function (f) {
            var el = inputs[f.name] = form.elements[f.name];
            if (f.type === 'date') {
                var fp = page.datePicker(el, { minDate: f.min || null, maxDate: f.max || null });
                if (fp) { pickers.push(fp); }
                validators[f.name] = function () {
                    if (!DATE_RE.test(el.value)) { return 'Choose a date.'; }
                    if (f.min && el.value < f.min) { return 'Choose ' + fmtDate(f.min) + ' or later.'; }
                    return f.max && el.value > f.max ? 'The date can\u2019t be in the future.' : '';
                };
            } else if (f.type === 'amount') {
                el.addEventListener('input', function () {
                    var cleaned = el.value.replace(/[^0-9.]/g, '');
                    if (cleaned !== el.value) { el.value = cleaned; }
                });
                validators[f.name] = function () {
                    var v = el.value.trim();
                    return AMOUNT_RE.test(v) && parseFloat(v) > 0 ? '' : 'Enter an amount greater than zero.';
                };
            } else if (f.type === 'method') {
                validators[f.name] = function () { return el.value ? '' : 'Choose a payment method.'; };
            }
        });
        var errors = page.formErrors(form, validators);
        var note = form.querySelector('[data-note]');
        function drawNote() {
            if (!note) { return; }
            note.textContent = o.note(values());
            note.hidden = !note.textContent;
        }
        form.addEventListener('input', drawNote);
        var modal = window.RpModal.attach(ov, {
            backdrop: false, guardDirty: true,
            onClose: function () {
                closed = true;
                pickers.forEach(function (fp) { fp.destroy(); });
                ov.remove();
            }
        });

        function values() {
            var out = {};
            o.fields.forEach(function (f) { out[f.name] = inputs[f.name].value.trim(); });
            return out;
        }
        function submit(extra) {
            if (saving) { return; }
            // Linking an existing entry ignores the fields, so they needn't be filled in.
            if (!(extra && extra.link_entry_id) && !errors.validate()) { return; }
            errors.mark('_form', '');
            saving = true;
            save.disabled = true;
            Array.prototype.forEach.call(ask.querySelectorAll('button'), function (b) { b.disabled = true; });
            o.send(values(), extra || {}).then(function (d) {
                if (!closed) { modal.close(); }
                return o.success(d);
            }, function (e) {
                if (closed) { warn(e); return; }
                saving = false;
                save.disabled = false;
                if (o.ask && e.detail && e.detail.NeedsConfirm) {
                    o.ask(ask, e.detail, submit);
                    return;
                }
                ask.textContent = '';
                errors.mark('_form', e.message);
            });
        }
        form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });
        // An edit makes any earlier question out of date.
        form.addEventListener('input', function () { ask.textContent = ''; });
        form.addEventListener('change', function () { ask.textContent = ''; });
        drawNote();
        modal.open(o.opener);
    }

    /* "That money may already be there": use the entry, or record a new one anyway. */
    function askBook(box, detail, submit) {
        box.textContent = '';
        function button(parent, label, fn) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'rp-btn';
            b.textContent = label;
            b.addEventListener('click', fn);
            parent.appendChild(b);
        }
        (detail.Items || []).forEach(function (item) {
            var row = document.createElement('div');
            var text = document.createElement('p');
            text.textContent = 'A Dues entry of ' + money(item.Amount) + ' on ' + fmtDate(item.Date) + ' isn\u2019t linked to any dues yet.';
            row.appendChild(text);
            button(row, 'Use that entry', function () { submit({ link_entry_id: item.EntryId, confirm: detail.ConfirmKey }); });
            box.appendChild(row);
        });
        button(box, 'Record anyway', function () { submit({ confirm: detail.ConfirmKey }); });
        var first = box.querySelector('button');
        if (first) { first.focus(); }
    }

    function openBook(r, opener) {
        var today = serverToday(), min = openingDate();
        var paid = day(r.RecordedOn);
        if (!paid || paid > today || paid < min) { paid = today; }
        formDialog({
            title: 'Add entry for ' + nameOf(r), intro: 'Dues ' + duesText(r) + '.', submit: 'Save entry', opener: opener,
            fields: [
                { name: 'amount', label: 'Amount', type: 'amount', value: r.SuggestedAmount != null ? Number(r.SuggestedAmount).toFixed(2) : '' },
                { name: 'paid_on', label: 'Paid on', type: 'date', value: paid, min: min, max: today },
                { name: 'method', label: 'Method', type: 'method', value: '' },
                { name: 'reference_no', label: 'Reference #', type: 'text', value: '' }
            ],
            send: function (v, extra) {
                return postDues('book', Object.assign({ dues_id: r.DuesId }, v, extra), 'The entry could not be saved.');
            },
            ask: askBook,
            note: function (v) {
                var percent = owed ? Number(owed.SharePercent) || 0 : 0;
                var share = Math.round(Math.round((parseFloat(v.amount) || 0) * 100) * Math.round(percent * 100) / 10000) / 100;
                return share > 0 ? money(share) + ' of this is owed to the kingdom.' : '';
            },
            success: function () { return done('Recorded the money for ' + nameOf(r) + '\u2019s dues.'); }
        });
    }

    function openRefund(r, opener) {
        var today = serverToday();
        formDialog({
            title: 'Record refund', submit: 'Record refund', opener: opener,
            intro: 'A refund of ' + money(r.Amount) + ' to ' + nameOf(r) + ' is added as money out. The original entry stays.',
            fields: [
                { name: 'refund_date', label: 'Date refunded', type: 'date', value: today, min: day(r.EntryDate), max: today },
                { name: 'refund_method', label: 'Method', type: 'method', value: '' }
            ],
            send: function (v) {
                return postDues('revoke', Object.assign({ dues_id: r.DuesId, money: 'refund' }, v), 'The refund could not be recorded.');
            },
            success: function (d) {
                return done(d && d.Money === 'refund' ? 'Recorded the refund to ' + nameOf(r) + '.' : 'The money was left as it is.');
            }
        });
    }

    /* =====================================================
       Owed, and payments between park and kingdom
       ===================================================== */
    var owed = null, owedWanted = false, owedSeq = 0;

    function methodCol() {
        return { data: null, render: byText(function (r) { return r.MethodLabel || methodLabel(r.Method); },
            function (r) { return esc(r.MethodLabel || methodLabel(r.Method)); }) };
    }
    function statusText(r) {
        if (r.State !== 'received') { return 'Waiting'; }
        return Math.abs(Number(r.ReceivedAmount) - Number(r.Amount)) >= 0.005 ? 'Received ' + money(r.ReceivedAmount) : 'Received';
    }
    function owedText(n) {
        return Number(n) < -0.004 ? 'Ahead by ' + money(-n) : money(n);
    }

    /* With Dues Share off the panels stay until nothing is owed (or ahead) and no payment is waiting. */
    function hasShare(d, balances) {
        return d.ShareEnabled !== false || (d.Payments || []).some(function (p) { return p.State === 'waiting'; }) ||
            balances.some(function (b) { return Math.abs(Number(b.Owed) || 0) >= 0.005; });
    }

    function renderPark(d) {
        var org = d.KingdomName || 'the kingdom', n = Number(d.Owed) || 0;
        $id('tr-d-owed').textContent = n > 0.004 ? 'Owed to ' + org + ': ' + money(n) : (n < -0.004 ? 'Ahead by ' + money(-n) : 'Nothing owed');
        $id('tr-d-rate').textContent = (Number(d.SharePercent) > 0
            ? 'The kingdom\u2019s share is ' + Number(d.SharePercent) + '% of each dues payment recorded now.'
            : 'Dues recorded now add nothing to what is owed.') +
            ' Counted from your opening balance: ' + money(d.Share) + ' of shares, less ' + money(d.Sent) + ' sent.';
        var show = hasShare(d, [d]);
        $id('tr-d-owed-wrap').hidden = !show;
        $id('tr-d-payments').hidden = !show;
        $id('tr-d-unused').hidden = d.KingdomInUse !== false;
        draw('tr-d-sent', d.Payments || [], 'No payments to the kingdom yet.', {
            order: [[0, 'desc']],
            columns: [
                dateCol('Date', 'rp-td-primary'), amountCol('Amount'), methodCol(),
                { data: null, render: byText(statusText, function (r) { return esc(statusText(r)); }) }
            ]
        }, ['Date', 'Amount', 'Method', 'Status']);
    }

    function renderKingdom(d) {
        var show = hasShare(d, d.Parks || []);
        $id('tr-d-kingdom').hidden = !show;
        if (!show) { return; }
        var waiting = (d.Payments || []).filter(function (p) { return p.State === 'waiting'; });
        draw('tr-d-wait', waiting, 'No payments are waiting.', {
            order: [[1, 'desc']],
            columns: [
                { data: null, className: 'rp-td-primary', render: byText(function (r) { return r.ParkName; }, function (r) { return esc(r.ParkName); }) },
                dateCol('Date'), amountCol('Amount'), methodCol(),
                { data: null, className: 'tr-d-act', render: function (d2, type, r) {
                    return type === 'display' ? '<button type="button" class="rp-btn" data-confirm="' + Number(r.EntryId) + '" aria-label="' +
                        esc('Confirm ' + money(r.Amount) + ' from ' + r.ParkName) + '">Confirm</button>' : '';
                } }
            ],
            columnDefs: [{ targets: 'tr-d-act', orderable: false }]
        }, ['Park', 'Date', 'Amount', 'Method', '']);
        draw('tr-d-parks', d.Parks || [], 'No parks use Treasury yet.', {
            order: [[0, 'asc']],
            columns: [
                { data: null, className: 'rp-td-primary', render: byText(function (r) { return r.Name; }, function (r) { return esc(r.Name); }) },
                amountCol('Share'), amountCol('Sent'), amountCol('Owed', function (r) { return owedText(r.Owed); })
            ]
        }, ['Park', 'Kingdom share', 'Sent', 'Owed']);
    }

    function loadOwed() {
        var seq = ++owedSeq;
        return getDues('owed').then(function (d) {
            if (seq !== owedSeq) { return; }
            owed = d;
            page.showState('tr-d-owed-state', 'tr-d-owed-wrap', null);
            // A park with no opening balance: the tab's one message covers it.
            if (isPark) {
                if (d.InUse !== false) { renderPark(d); }
            } else {
                renderKingdom(d);
            }
        }).catch(function (e) {
            if (seq !== owedSeq) { return; }
            owed = null;
            var rest = $id(isPark ? 'tr-d-payments' : 'tr-d-kingdom');
            rest.hidden = true;
            page.showState('tr-d-owed-state', 'tr-d-owed-wrap', e.message, { error: true, action: { label: 'Try again', onClick: retryOwed } });
        });
    }
    function retryOwed() {
        page.showState('tr-d-owed-state', 'tr-d-owed-wrap', 'Loading\u2026');
        loadOwed();
    }

    function openConfirm(p, opener) {
        var today = serverToday(), min = day(p.Date) > openingDate() ? day(p.Date) : openingDate();
        formDialog({
            title: 'Confirm payment', submit: 'Confirm received', opener: opener,
            intro: p.ParkName + ' recorded ' + money(p.Amount) + ' on ' + fmtDate(p.Date) + '. Enter what you actually received.',
            fields: [
                { name: 'amount', label: 'Amount received', type: 'amount', value: Number(p.Amount).toFixed(2) },
                { name: 'received_on', label: 'Date received', type: 'date', value: today, min: min, max: today },
                { name: 'method', label: 'Method', type: 'method', value: p.Method },
                { name: 'reference_no', label: 'Reference #', type: 'text', value: p.ReferenceNo || '' }
            ],
            send: function (v) {
                return postDues('confirmreceipt', Object.assign({ entry_id: p.EntryId }, v), 'The payment could not be confirmed.')
                    .then(function (d) { return { d: d, amount: v.amount }; });
            },
            success: function (r) {
                var diff = Number(r.d && r.d.Difference) || 0;
                return done('Received ' + money(r.amount) + ' from ' + p.ParkName + '.' +
                    (Math.abs(diff) >= 0.005 ? ' That is ' + money(Math.abs(diff)) + (diff < 0 ? ' less' : ' more') + ' than the park recorded.' : ''));
            }
        });
    }

    /* =====================================================
       Wiring
       ===================================================== */
    window.RpRowMenu.bind($id('tr-d-att'), rowActions);
    $id('tr-d-att').addEventListener('change', function (e) {
        var id = e.target.getAttribute && e.target.getAttribute('data-dues');
        if (!id) { return; }
        selected[id] = e.target.checked;
        syncBulk();
    });
    $id('tr-d-all').addEventListener('change', function () {
        var on = this.checked;
        selected = {};
        if (on) { unbooked().forEach(function (r) { selected[r.DuesId] = true; }); }
        if (tables['tr-d-att']) { tables['tr-d-att'].rows().invalidate().draw(false); }
        syncBulk();
    });
    $id('tr-d-mark').addEventListener('click', function () {
        window.RpRowMenu.open(this, REASONS.map(function (x) {
            return { label: x[1], onClick: function () { settle(selectedIds(), x[0]); } };
        }));
    });
    $id('tr-d-record').addEventListener('click', function () {
        document.dispatchEvent(new CustomEvent('tr:record-dues', { detail: { opener: this, rows: [] } }));
    });
    if (isPark) {
        $id('tr-d-pay').addEventListener('click', function () {
            if (!owed) { return; }
            page.openAdd(this, {
                direction: 'debit', category: 'kingdom_dues', amount: owed.Owed > 0 ? owed.Owed : '',
                entry_date: serverToday(), description: 'Dues sent to kingdom', counterparty: owed.KingdomName
            });
        });
    } else {
        $id('tr-d-wait').addEventListener('click', function (e) {
            var b = e.target.closest('[data-confirm]');
            if (!b || !owed) { return; }
            var p = (owed.Payments || []).filter(function (x) { return x.EntryId === Number(b.getAttribute('data-confirm')); })[0];
            if (p) { openConfirm(p, b); }
        });
    }

    // Another org's changes don't move this ledger's revision, so read again each time the tab is shown.
    page.onTab('tr-panel-dues', function () {
        owedWanted = true;
        loadOwed();
        if (attFailed) { retryAttention(); } else { loadAttention(); }
    });
    page.onRefresh(function () {
        return Promise.all([loadAttention(), owedWanted ? loadOwed() : null]);
    });
    loadAttention();
})();
