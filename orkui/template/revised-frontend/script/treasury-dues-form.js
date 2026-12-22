/* =====================================================================
   Treasury — "Record dues" dialog: one player or up to 50, saved together.
   Opens on the document event `tr:record-dues`, detail
   {opener, rows: [{MundaneId, Persona, LinkEntryId, Amount, PaidOn, Method}]}.
   Uses the shared layer in Treasury_index.tpl (window.TrPage).
   ===================================================================== */
(function () {
    'use strict';

    var page = window.TrPage;
    if (!page || !window.RpModal) { return; }
    var cfg = page.cfg;
    var money = window.RpFmt.money, fmtDate = window.RpFmt.date, esc = window.RpFmt.escape;

    var MAX_ROWS = 50, MAX_MONTHS = 520;
    var DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
    var AMOUNT_RE = /^(\d+\.?\d{0,2}|\.\d{1,2})$/;
    var NO_PLAYERS = 'No players found here. For someone from another park, use Add entry and type their name.';

    var CSS = [
        '.tr-rd .rp-modal { max-width: 760px; display: flex; flex-direction: column; max-height: calc(100vh - 80px); max-height: calc(100dvh - 80px); box-sizing: border-box; }',
        '.tr-rd form { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }',
        '.tr-rd .rp-modal-head, .tr-rd .rp-modal-foot { flex: 0 0 auto; }',
        '.tr-rd .rp-modal-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; overscroll-behavior: contain; }',
        '.tr-rd fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }',
        '.tr-rd-check { min-height: 36px; margin: 0; }',
        '.tr-rd-rows { list-style: none; margin: 0 0 10px; padding: 0; }',
        '.tr-rd-row { display: grid; grid-template-columns: minmax(0, 1fr) 160px 110px 44px; gap: 4px 10px; align-items: start; padding: 10px 0; border-top: 1px solid var(--ork-border); }',
        '.tr-rd-row .rp-field { margin: 0; min-width: 0; }',
        '.tr-rd-who { min-width: 0; overflow-wrap: anywhere; font-size: 0.9rem; }',
        '.tr-rd-who strong { display: block; }',
        '.tr-rd-note { display: block; font-size: 0.78rem; color: var(--rp-wr-muted); }',
        '.tr-rd-remove { grid-column: 4; grid-row: 1; justify-self: end; width: 44px; height: 44px; padding: 0; border: 0; border-radius: 6px; background: transparent; color: var(--rp-wr-muted); font-size: 1.3rem; cursor: pointer; }',
        '.tr-rd-remove:hover { background: var(--ork-bg-secondary); color: var(--ork-text); }',
        '.tr-rd-link-btn { display: inline-block; margin-top: 4px; padding: 4px 0; border: 0; background: none; font: inherit; font-size: 0.8rem; font-weight: 600; color: var(--ork-link); cursor: pointer; text-align: left; }',
        '.tr-rd-msg { grid-column: 1 / -1; font-size: 0.82rem; }',
        '.tr-rd-msg:empty { display: none; }',
        '.tr-rd-msg .tr-rd-err { margin: 4px 0 0; color: var(--rp-danger-text); }',
        '.tr-rd-ask { margin-top: 6px; padding: 8px 10px; border: 1px solid var(--ork-border-dark); border-radius: 8px; background: var(--ork-bg-secondary); color: var(--ork-text); }',
        '.tr-rd-ask p, .tr-rd-err, .tr-rd-total { text-align: left; }',
        '.tr-rd-row .rp-input[name$="_amount"][readonly] { opacity: .6; cursor: not-allowed; }',
        '.tr-rd-ask p { margin: 0 0 6px; }',
        '.tr-rd-ask .rp-btn { margin: 0 6px 4px 0; }',
        '.tr-rd-total { margin: 0 0 8px; font-weight: 700; font-variant-numeric: tabular-nums; }',
        '.tr-rd-total span { display: block; font-weight: 400; font-size: 0.85rem; color: var(--rp-wr-muted); }',
        '@media (max-width: 640px) {',
        '  .tr-rd .rp-modal { max-height: calc(100vh - 24px); max-height: calc(100dvh - 24px); }',
        '  .tr-rd-row { display: flex; flex-wrap: wrap; position: relative; margin-bottom: 10px; padding: 10px 12px; border: 1px solid var(--ork-border); border-radius: 8px; }',
        '  .tr-rd-who { flex: 1 1 100%; padding-right: 40px; }',
        '  .tr-rd-row .rp-field { flex: 1 1 120px; }',
        '  .tr-rd-remove { position: absolute; top: 4px; right: 4px; }',
        '  .tr-rd-msg { flex: 1 1 100%; }',
        '}',
        '@media (pointer: coarse), (max-width: 640px) {',
        '  .tr-rd-check, .tr-rd-link-btn { min-height: var(--rp-wr-touch); }',
        '  .tr-rd .rp-input, .tr-rd .rp-select { font-size: 16px; min-height: var(--rp-wr-touch); }',
        '}'
    ].join('\n');

    var context = null;       // the ledger's dues settings, loaded on the first open
    var overlay, modal, els, sharedErrs, fpPaid, search;
    var rows = [];
    var nextUid = 0, session = 0;
    var requestKey = '', sent = false, saving = false, confirmKey = '';
    var answers = {};         // NeedsConfirm items the officer has answered
    var paymentTouched = false;
    var pending = null;       // rows to add once the settings have loaded

    function serverToday() { return new Date(Date.now() + cfg.utcOffset * 1000).toISOString().slice(0, 10); }
    function newKey() {
        return (window.crypto && window.crypto.randomUUID) ? window.crypto.randomUUID()
            : 'tr-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
    }
    function players(n) { return n + (n === 1 ? ' player' : ' players'); }
    function setPicker(fp, input, iso) { if (fp) { fp.setDate(iso || null, false); } else { input.value = iso || ''; } }
    function round2(n) { return Math.round(n * 100) / 100; }

    function build() {
        var style = document.createElement('style');
        style.textContent = CSS;
        document.head.appendChild(style);

        overlay = document.createElement('div');
        overlay.className = 'rp-modal-overlay tr-rd';
        overlay.id = 'tr-rd-overlay';
        overlay.setAttribute('aria-hidden', 'true');
        var methods = Object.keys(cfg.methods || {}).map(function (k) {
            return '<option value="' + esc(k) + '">' + esc(cfg.methods[k]) + '</option>';
        }).join('');
        overlay.innerHTML =
            '<div class="rp-modal" role="dialog" aria-modal="true" aria-labelledby="tr-rd-title">' +
            '<div class="rp-modal-head"><h2 id="tr-rd-title">Record dues</h2>' +
            '<button class="rp-modal-close" type="button" data-rp-modal-close aria-label="Close">&times;</button></div>' +
            '<form id="tr-rd-form" autocomplete="off" novalidate>' +
            '<div class="rp-modal-body">' +
            '<div class="tr-state" id="tr-rd-state" role="status" hidden></div>' +
            '<fieldset id="tr-rd-fields" hidden>' +
            '<div class="rp-field-row">' +
            '<div class="rp-field"><label class="rp-label" for="tr-rd-paid">Paid on</label>' +
            '<input class="rp-input" type="text" id="tr-rd-paid" name="paid_on" placeholder="Select date">' +
            '<div class="rp-field-err" id="tr-rd-err-paid" data-err="paid_on"></div></div>' +
            '<div class="rp-field"><span class="rp-label" id="tr-rd-pay-label">Payment</span>' +
            '<div class="rp-seg" id="tr-rd-pay" role="group" aria-labelledby="tr-rd-pay-label">' +
            '<button type="button" data-pay="received" aria-pressed="false">Received</button>' +
            '<button type="button" data-pay="none" aria-pressed="false">No payment</button></div>' +
            '<input type="hidden" name="payment" id="tr-rd-payment" value=""></div>' +
            '</div>' +
            '<div class="rp-field-row">' +
            '<div class="rp-field" id="tr-rd-method-field"><label class="rp-label" for="tr-rd-method">Method</label>' +
            '<select class="rp-select" id="tr-rd-method" name="method"><option value="">Select\u2026</option>' + methods + '</select>' +
            '<div class="rp-field-err" id="tr-rd-err-method" data-err="method"></div></div>' +
            '<div class="rp-field"><label class="rp-label" for="tr-rd-months" id="tr-rd-months-label">Months</label>' +
            '<input class="rp-input" type="text" inputmode="numeric" id="tr-rd-months" name="months" maxlength="3">' +
            '<div class="rp-field-err" id="tr-rd-err-months" data-err="months"></div>' +
            '<label class="tr-check tr-rd-check"><input type="checkbox" id="tr-rd-life" name="life"> Lifetime</label></div>' +
            '</div>' +
            '<div class="rp-field"><label class="rp-label" for="tr-rd-search">Add a player</label>' +
            '<input class="rp-input" type="text" id="tr-rd-search" placeholder="Search players&hellip;">' +
            '<div class="kn-ac-results" id="tr-rd-results"></div>' +
            '<span class="tr-rd-note" id="tr-rd-search-note" role="status"></span></div>' +
            '<ul class="tr-rd-rows" id="tr-rd-rows"></ul>' +
            '<p class="tr-rd-total" id="tr-rd-total" aria-live="polite"></p>' +
            '</fieldset>' +
            '<div class="rp-field-err rp-field-err-form" data-err="_form" role="alert"></div>' +
            '</div>' +
            '<div class="rp-modal-foot">' +
            '<button class="rp-btn" type="button" data-rp-modal-close>Cancel</button>' +
            '<button class="rp-btn rp-btn-primary" type="submit" id="tr-rd-save">Record dues</button>' +
            '</div></form></div>';
        document.body.appendChild(overlay);

        els = {};
        ['form', 'state', 'fields', 'paid', 'pay', 'payment', 'method', 'methodField', 'months', 'monthsLabel', 'life',
            'search', 'results', 'searchNote', 'rows', 'total', 'save'].forEach(function (k) {
            els[k] = overlay.querySelector('#tr-rd-' + k.replace(/[A-Z]/g, function (c) { return '-' + c.toLowerCase(); }));
        });

        fpPaid = page.datePicker(els.paid);
        modal = window.RpModal.attach(overlay, {
            initialFocus: '#tr-rd-search', backdrop: false, guardDirty: true,
            onClose: function () {
                session++;
                search.close();
                clearRows();
                fitViewport(false);
            }
        });
        sharedErrs = page.formErrors(els.form, {
            paid_on: function () {
                var v = els.paid.value;
                if (!DATE_RE.test(v)) { return 'Choose the date it was paid.'; }
                if (v < context.OpeningDate) { return 'This is before your opening balance (' + fmtDate(context.OpeningDate) + ').'; }
                return v > serverToday() ? 'The date can\u2019t be in the future.' : '';
            },
            method: function () {
                var needed = els.payment.value === 'received' && rows.some(function (r) { return !r.linkEntryId; });
                return needed && !els.method.value ? 'Choose a payment method.' : '';
            },
            months: function () {
                if (els.life.checked) { return ''; }
                return months() >= 1 && months() <= MAX_MONTHS ? '' : 'Enter a whole number from 1 to ' + MAX_MONTHS + '.';
            }
        });
        search = page.bindPlayerSearch(els.search, els.results, {
            // UIR already ends in '?Route=', so query params use '&'.
            url: function (term) {
                var route = cfg.ownerType === 'park'
                    ? 'ParkAjax/park/' + cfg.ownerId + '/playersearch'
                    : 'KingdomAjax/playersearch/' + cfg.kingdomId;
                return cfg.uir + route + '&scope=own&include_inactive=1&q=' + encodeURIComponent(term);
            },
            onPick: pick,
            onClear: function () { els.searchNote.textContent = ''; },
            emptyText: NO_PLAYERS
        });
        // Enter in the search box picks a player; it never saves the sheet.
        els.search.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });

        els.pay.addEventListener('click', function (e) {
            var b = e.target.closest('button[data-pay]');
            if (!b) { return; }
            paymentTouched = true;
            setPayment(b.getAttribute('data-pay'));
            edited(null);
        });
        els.form.addEventListener('input', onInput);
        els.form.addEventListener('change', onInput);
        els.form.addEventListener('submit', function (e) { e.preventDefault(); save(); });
        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', function () { fitViewport(modal.isOpen()); });
            window.visualViewport.addEventListener('scroll', function () { fitViewport(modal.isOpen()); });
        }
    }

    /* Phones: keep the dialog, and so its footer, above the on-screen keyboard. */
    function fitViewport(on) {
        var vv = window.visualViewport, box = overlay.querySelector('.rp-modal');
        if (on && vv && window.RpToolpage.phone.matches && vv.height < window.innerHeight - 80) {
            overlay.style.top = vv.offsetTop + 'px';
            overlay.style.bottom = 'auto';
            overlay.style.height = vv.height + 'px';
            box.style.maxHeight = (vv.height - 24) + 'px';
        } else {
            overlay.style.top = overlay.style.bottom = overlay.style.height = box.style.maxHeight = '';
        }
    }

    /* ---- shared fields ---- */
    function months() {
        var v = els.months.value.trim();
        return /^\d+$/.test(v) ? Number(v) : 0;
    }
    function setPayment(value) {
        els.payment.value = value;
        Array.prototype.forEach.call(els.pay.querySelectorAll('button'), function (b) {
            var on = b.getAttribute('data-pay') === value;
            b.classList.toggle('rp-seg-on', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }
    // DuesAmount x months / Period, or null when the kingdom has no figure (or for lifetime dues).
    function suggestion() {
        if (!context.DuesAmount || els.life.checked || months() < 1) { return null; }
        return round2(context.DuesAmount * months() / context.Period);
    }
    function rowAmount(r) {
        if (r.linkEntryId) { return r.linkAmount; }
        return parseFloat(r.amount.value) || 0;
    }
    // Each payment's share is rounded on its own, in whole numbers so the cent matches the server's.
    function rowShare(r) {
        if (cfg.ownerType !== 'park' || !(context.SharePercent > 0)) { return 0; }
        return Math.round(Math.round(rowAmount(r) * 100) * Math.round(context.SharePercent * 100) / 10000) / 100;
    }

    /* Everything that follows from the fields: defaults not yet typed over, what shows, the total. */
    function sync() {
        if (!context) { return; }
        var suggested = suggestion(), life = els.life.checked;
        if (!paymentTouched) {
            var linked = rows.some(function (r) { return r.linkEntryId; });
            setPayment(linked || suggested !== null ? 'received' : 'none');
        }
        var received = els.payment.value === 'received';
        els.months.disabled = life;
        els.methodField.hidden = !received;

        rows.forEach(function (r) {
            if (!r.fromTouched) { setPicker(r.fp, r.from, els.paid.value); }
            var until = String(r.duesUntil || '').slice(0, 10);
            var later = !life && !r.duesForLife && until > (r.from.value || '') && until > els.paid.value;
            r.startFrom.hidden = !later;
            if (later) { r.startFrom.textContent = 'Start from ' + fmtDate(until); }
            r.amountField.hidden = !received;
            r.amount.readOnly = !!r.linkEntryId;
            if (r.linkEntryId) { r.amount.value = r.linkAmount.toFixed(2); }
            else if (!r.amountTouched) { r.amount.value = suggested === null ? '' : suggested.toFixed(2); }
            r.linkNote.hidden = !(received && r.linkEntryId);
            r.linkNote.textContent = r.linkEntryId
                ? 'Uses the ' + money(r.linkAmount) + ' Dues entry' + (r.linkDate ? ' of ' + fmtDate(r.linkDate) : '') + '; no new money is added.' : '';
        });

        var sum = 0, share = 0;
        if (received) {
            rows.forEach(function (r) { sum += rowAmount(r); share += rowShare(r); });
        }
        els.total.innerHTML = rows.length
            ? esc(players(rows.length) + ', ' + (received ? money(sum) : 'no payment')) +
                (share > 0.004 ? '<span>' + esc(money(share)) + ' of this is owed to the kingdom.</span>' : '')
            : '';

        var full = rows.length >= MAX_ROWS;
        els.search.disabled = full;
        if (full) { els.searchNote.textContent = 'That is ' + MAX_ROWS + ' players, the most one save can hold.'; }
    }

    /* ---- edits ---- */
    function onInput(e) {
        var t = e.target;
        if (t === els.search || !context) { return; }
        var row = rowOf(t);
        if (row && t === row.amount) {
            var cleaned = t.value.replace(/[^0-9.]/g, '');
            if (cleaned !== t.value) { t.value = cleaned; }
            row.amountTouched = paymentTouched = true;
        } else if (row && (t === row.from || (row.fp && t === row.fp.altInput))) {
            row.fromTouched = true;
        } else if (t === els.months) {
            var digits = t.value.replace(/\D/g, '');
            if (digits !== t.value) { t.value = digits; }
        }
        edited(row);
    }

    /* A changed sheet is a new request, and earlier questions no longer apply to it. */
    function edited(row) {
        if (sent) { requestKey = newKey(); sent = false; }
        confirmKey = '';
        answers = {};
        rows.forEach(function (r) {
            if (r.linkConfirmed) {
                r.linkEntryId = 0;
                r.linkConfirmed = false;
                r.amountTouched = r.typed !== null;
                if (r.amountTouched) { r.amount.value = r.typed; }
            }
            r.asks = [];
            if (!row || r === row) { r.error = ''; }
            drawMessage(r);
        });
        sharedErrs.mark('_form', '');
        sync();
    }

    /* ---- rows ---- */
    function rowOf(el) {
        var li = el.closest && el.closest('.tr-rd-row');
        if (!li) { return null; }
        return rows.filter(function (r) { return r.li === li; })[0] || null;
    }
    function hasPlayer(id) { return rows.some(function (r) { return r.mundaneId === id; }); }

    function addRow(data) {
        var id = Number(data.MundaneId) || 0;
        if (!id || rows.length >= MAX_ROWS || hasPlayer(id)) { return null; }
        var uid = ++nextUid;
        var name = data.Persona || 'Player #' + id;
        var li = document.createElement('li');
        li.className = 'tr-rd-row';
        li.tabIndex = -1;
        li.innerHTML =
            '<div class="tr-rd-who"><strong>' + esc(name) + '</strong><span class="tr-rd-note tr-rd-cur" role="status"></span>' +
            '<span class="tr-rd-note tr-rd-linked" hidden></span>' +
            '<input type="hidden" name="r' + uid + '_player" value="' + id + '"></div>' +
            '<div class="rp-field"><label class="rp-label" for="tr-rd-from-' + uid + '">Dues start</label>' +
            '<input class="rp-input" type="text" id="tr-rd-from-' + uid + '" name="r' + uid + '_from" placeholder="Select date">' +
            '<button type="button" class="tr-rd-link-btn" hidden></button></div>' +
            '<div class="rp-field"><label class="rp-label" for="tr-rd-amount-' + uid + '">Amount</label>' +
            '<input class="rp-input" type="text" inputmode="decimal" id="tr-rd-amount-' + uid + '" name="r' + uid + '_amount" placeholder="0.00"></div>' +
            '<button type="button" class="tr-rd-remove" aria-label="Remove ' + esc(name) + '" data-tip="Remove">&times;</button>' +
            '<div class="tr-rd-msg" role="alert"></div>';
        els.rows.appendChild(li);
        var linkId = Number(data.LinkEntryId) || 0;
        var paid = String(data.PaidOn || '').slice(0, 10);
        var r = {
            uid: uid, li: li, mundaneId: id, persona: name,
            from: li.querySelector('#tr-rd-from-' + uid), amount: li.querySelector('#tr-rd-amount-' + uid),
            startFrom: li.querySelector('.tr-rd-link-btn'), cur: li.querySelector('.tr-rd-cur'),
            linkNote: li.querySelector('.tr-rd-linked'), msg: li.querySelector('.tr-rd-msg'),
            linkEntryId: linkId, linkAmount: linkId ? Number(data.Amount) || 0 : 0, linkDate: linkId ? paid : '',
            linkConfirmed: false, amountTouched: false, typed: null, fromTouched: false,
            duesUntil: '', duesForLife: 0, asks: [], error: ''
        };
        r.amountField = r.amount.closest('.rp-field');
        r.fp = page.datePicker(r.from);   // null when flatpickr did not load
        rows.push(r);
        r.amount.addEventListener('input', function () { r.typed = r.amount.value.replace(/[^0-9.]/g, ''); });
        r.startFrom.addEventListener('click', function () {
            setPicker(r.fp, r.from, String(r.duesUntil).slice(0, 10));
            r.fromTouched = true;
            edited(r);
            (r.fp && r.fp.altInput || r.from).focus();
        });
        li.querySelector('.tr-rd-remove').addEventListener('click', function () { removeRow(r); });
        loadCurrent(r);
        return r;
    }

    function loadCurrent(r) {
        r.cur.textContent = 'Checking current dues\u2026';
        page.request(cfg.uir + 'DuesPaymentAjax/player/' + r.mundaneId + '/context', null, 'Current dues could not be loaded.')
            .then(function (d) {
                if (rows.indexOf(r) < 0) { return; }
                r.duesUntil = d.DuesUntil || '';
                r.duesForLife = Number(d.DuesForLife) || 0;
                var until = String(r.duesUntil).slice(0, 10);
                r.cur.textContent = r.duesForLife ? 'Dues paid for life'
                    : (!until ? 'No dues on record'
                        : (until < serverToday() ? 'Dues ran out ' : 'Dues paid through ') + fmtDate(until));
                sync();
            })
            .catch(function (e) {
                if (rows.indexOf(r) < 0) { return; }
                r.cur.textContent = e.message + ' ';
                var again = document.createElement('button');
                again.type = 'button';
                again.className = 'tr-rd-link-btn';
                again.textContent = 'Try again';
                again.addEventListener('click', function () { loadCurrent(r); });
                r.cur.appendChild(again);
            });
    }

    function destroyRow(r) {
        if (r.fp) { r.fp.destroy(); }
        r.li.remove();
    }
    function clearRows() {
        rows.forEach(destroyRow);
        rows = [];
    }
    function removeRow(r) {
        var i = rows.indexOf(r);
        if (i < 0) { return; }
        rows.splice(i, 1);
        destroyRow(r);
        els.searchNote.textContent = '';
        edited(null);
        var next = rows[Math.min(i, rows.length - 1)];
        (next ? next.li.querySelector('.tr-rd-remove') : els.search).focus();
    }

    function pick(p) {
        var id = Number(p.id) || 0;
        els.search.value = '';
        if (hasPlayer(id)) {
            els.searchNote.textContent = p.name + ' is already in the list.';
            return;
        }
        var r = addRow({ MundaneId: id, Persona: p.name });
        if (!r) { return; }
        els.searchNote.textContent = p.name + ' added.';
        edited(r);
        r.li.scrollIntoView && r.li.scrollIntoView({ block: 'nearest' });
    }

    /* ---- row errors and the "already recorded?" questions ---- */
    function answerKey(r, item) { return [r.mundaneId, item.Kind, item.EntryId, item.DuesId].join(':'); }

    function drawMessage(r) {
        r.msg.textContent = '';
        if (r.error) {
            var p = document.createElement('p');
            p.className = 'tr-rd-err';
            p.textContent = r.error;
            r.msg.appendChild(p);
        }
        r.asks.forEach(function (item) {
            var box = document.createElement('div');
            box.className = 'tr-rd-ask';
            var text = document.createElement('p');
            text.textContent = item.Kind === 'entry_exists'
                ? 'A Dues entry of ' + money(item.Amount) + ' on ' + fmtDate(item.Date) + ' isn\u2019t linked to any dues yet.'
                : 'Dues starting ' + fmtDate(item.Date) + ' were already recorded today.';
            box.appendChild(text);
            function button(label, fn) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'rp-btn';
                b.textContent = label;
                b.addEventListener('click', fn);
                box.appendChild(b);
            }
            if (item.Kind === 'entry_exists') {
                button('Use that entry', function () { useEntry(r, item); });
            }
            button('Record anyway', function () {
                answers[answerKey(r, item)] = true;
                r.asks.splice(r.asks.indexOf(item), 1);
                drawMessage(r);
                answered();
            });
            r.msg.appendChild(box);
        });
    }

    function useEntry(r, item) {
        r.linkEntryId = item.EntryId;
        r.linkAmount = Number(item.Amount) || 0;
        r.linkDate = String(item.Date).slice(0, 10);
        r.linkConfirmed = true;
        // One entry answers every "there is an entry" question on this row.
        r.asks = r.asks.filter(function (a) { return a.Kind !== 'entry_exists'; });
        drawMessage(r);
        sync();
        answered();
    }

    function firstAsking() { return rows.filter(function (r) { return r.asks.length; })[0] || null; }

    /* After an answer: move to the next question, or save once there is none left. */
    function answered() {
        var next = firstAsking();
        if (next) { next.msg.querySelector('button').focus(); return; }
        els.save.focus();
        save();
    }

    function focusRow(r) {
        var input = !r.amountField.hidden && !r.amount.readOnly ? r.amount : (r.fp && r.fp.altInput || r.from);
        input.focus();
        r.li.scrollIntoView && r.li.scrollIntoView({ block: 'nearest' });
    }

    /* ---- save ---- */
    function setSaving(on) {
        saving = on;
        els.fields.disabled = on;
        els.save.disabled = on || !context;
        els.save.textContent = on ? 'Saving\u2026' : 'Record dues';
    }

    function validate() {
        if (!sharedErrs.validate()) { return false; }
        if (!rows.length) {
            sharedErrs.mark('_form', 'Add at least one player.');
            els.search.focus();
            return false;
        }
        var bad = null;
        rows.forEach(function (r) {
            var v = r.amount.value.trim();
            r.error = !DATE_RE.test(r.from.value) ? 'Choose the date the dues start.'
                : (els.payment.value === 'received' && !r.linkEntryId && !(AMOUNT_RE.test(v) && parseFloat(v) > 0)
                    ? 'Enter an amount greater than zero.' : '');
            drawMessage(r);
            if (r.error && !bad) { bad = r; }
        });
        if (bad) { focusRow(bad); }
        return !bad;
    }

    function rowData(r) {
        var life = els.life.checked, received = els.payment.value === 'received';
        var data = {
            mundane_id: r.mundaneId, dues_from: r.from.value, dues_for_life: life ? 1 : 0,
            months: life ? '' : String(months()), payment: els.payment.value
        };
        if (received) {
            data.paid_on = els.paid.value;
            if (r.linkEntryId) {
                data.link_entry_id = r.linkEntryId;
            } else {
                data.amount = r.amount.value.trim();
                data.method = els.method.value;
            }
        }
        return data;
    }

    function save() {
        if (saving || !context) { return; }
        var asking = firstAsking();
        if (asking) {
            sharedErrs.mark('_form', 'Answer the questions on the highlighted rows first.');
            asking.msg.querySelector('button').focus();
            return;
        }
        if (!validate()) { return; }
        var mine = session, snapshot = rows.slice(), count = snapshot.length;
        var data = { rows: JSON.stringify(snapshot.map(rowData)), request_key: requestKey };
        if (confirmKey) { data.confirm = confirmKey; }
        var sentConfirm = confirmKey;
        sent = true;
        setSaving(true);
        page.request(cfg.duesAjax + 'record', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(data).toString()
        }, 'The dues could not be saved.').then(function () {
            if (mine === session) {
                setSaving(false);
                requestKey = newKey();
                sent = false;
                modal.close();
            }
            page.toast('Recorded dues for ' + players(count) + '.');
            page.refreshAll(true);
        }, function (e) {
            if (mine !== session) { page.toast(e.message, { warn: true }); return; }
            setSaving(false);
            var d = e.detail;
            if (d && d.NeedsConfirm) {
                ask(snapshot, d, sentConfirm);
                return;
            }
            if (d && d.Rows) {
                var first = null;
                Object.keys(d.Rows).forEach(function (i) {
                    var r = snapshot[Number(i)];
                    if (!r) { return; }
                    r.error = String(d.Rows[i]);
                    drawMessage(r);
                    if (!first) { first = r; }
                });
                if (first) {
                    sharedErrs.mark('_form', 'Nothing was saved. Fix the highlighted rows.');
                    focusRow(first);
                    return;
                }
            }
            sharedErrs.mark('_form', e.message);
        });
    }

    function ask(snapshot, detail, sentConfirm) {
        confirmKey = detail.ConfirmKey;
        rows.forEach(function (r) { r.asks = []; r.error = ''; });
        (detail.Items || []).forEach(function (item) {
            var r = snapshot[Number(item.Row)];
            if (r && !answers[answerKey(r, item)]) { r.asks.push(item); }
        });
        rows.forEach(drawMessage);
        var first = firstAsking();
        if (first) {
            first.msg.querySelector('button').focus();
            first.li.scrollIntoView && first.li.scrollIntoView({ block: 'nearest' });
        } else if (sentConfirm !== confirmKey) {
            save();   // the list changed, but everything on it has been answered already
        } else {
            sharedErrs.mark('_form', 'The dues could not be saved. Close this and try again.');
        }
    }

    /* ---- open ---- */
    function start() {
        setSaving(false);
        els.state.hidden = true;
        els.fields.hidden = false;
        els.monthsLabel.textContent = context.PeriodType === 'week' ? 'Weeks' : 'Months';
        els.months.value = String(context.Period);
        if (fpPaid) {
            fpPaid.set('minDate', context.OpeningDate);
            fpPaid.set('maxDate', serverToday());
        }
        var today = serverToday();
        var prefill = pending || [];
        var given = prefill[0] || {};
        var paidOn = String(given.PaidOn || '').slice(0, 10);
        setPicker(fpPaid, els.paid, paidOn >= context.OpeningDate && paidOn <= today ? paidOn : today);
        els.method.value = given.Method && cfg.methods[given.Method] ? given.Method : '';
        prefill.forEach(addRow);
        sync();
        modal.snapshot();
        els.search.focus();
    }

    function showState(message, retry) {
        // showState moves focus to the page behind when its button goes away, so take it off that button first.
        var again = function () { overlay.querySelector('.rp-modal-close').focus(); retry(); };
        page.showState('tr-rd-state', 'tr-rd-fields', message, retry ? { error: true, action: { label: 'Try again', onClick: again } } : null);
    }

    function load() {
        var mine = session;
        showState('Loading\u2026');
        els.save.disabled = true;
        page.request(cfg.duesAjax + 'context', null, 'The dues settings could not be loaded.').then(function (d) {
            if (mine !== session) { return; }
            if (!d.InUse) {
                showState('Set an opening balance to record dues here.');
                return;
            }
            d.OpeningDate = String(d.OpeningDate).slice(0, 10);
            context = d;
            start();
        }).catch(function (e) {
            if (mine === session) { showState(e.message, load); }
        });
    }

    function open(detail) {
        if (!overlay) { build(); }
        if (modal.isOpen()) { return; }
        requestKey = newKey();
        sent = false;
        confirmKey = '';
        answers = {};
        paymentTouched = false;
        pending = (detail && detail.rows) || [];
        els.form.reset();
        sharedErrs.clear();
        setPayment('');
        els.total.textContent = '';
        els.searchNote.textContent = '';
        els.search.disabled = false;
        modal.open(detail && detail.opener);
        // The opening date can be edited on this page, so the settings are cached only while it matches.
        if (context && context.OpeningDate === String(cfg.openingDate || '').slice(0, 10)) { start(); } else { context = null; load(); }
        modal.snapshot();
    }

    document.addEventListener('tr:record-dues', function (e) { open(e.detail || {}); });
})();
