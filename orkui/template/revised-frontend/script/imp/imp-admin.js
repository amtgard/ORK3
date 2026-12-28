/*
 * IMP manager screens: Queues, Access and the ORK-admin Tags page.
 *
 * One script for the three pages; window.ImpConfig.page picks the one to run.
 * Every table is a DataTable drawn from JS rows (ImpConfig carries the first
 * set, ImpAjax refreshes it after each change), so a decision never leaves a
 * stale row behind. Consequential actions confirm in an inline row or panel
 * that says what will happen; nothing uses native dialogs.
 *
 * The Marketing shell (ImpShell, from Imp_header.tpl) owns the waiting counts
 * in the nav; setWaiting() goes through it. Queues: ImpConfig.focusShare /
 * focusReport / focusDonation bring that row or card into view and focus it. Access: ImpConfig.staleIds
 * badge members added by a former officer or lead, and #imp-team-reviewed confirms
 * the list (ImpAjax/teamreviewed).
 *
 * Needs ImpApi (imp-api.js), jQuery + DataTables 1.13, and revised.js
 * (escHtml, AUTOCOMPLETE_DEBOUNCE_MS, acKeyNav, tnPositionAcFixed). The Tags
 * page also needs ImpCore and ImpTags.
 */
(function () {
    'use strict';

    var C = window.ImpConfig;
    if (!C || !window.ImpApi) return;
    window.ImpApi.configure(C);
    var Api = window.ImpApi;
    var jq = window.jQuery;
    var hasDT = !!(jq && jq.fn && jq.fn.DataTable);

    // [value, label] as the library's report form words them.
    var REASONS = {
        no_consent: "A person in it didn't agree to its use",
        photographer: "The photographer didn't give permission",
        minor: 'Someone in it is under 18',
        inappropriate: "It's inappropriate",
        other: 'Something else'
    };
    // Reasons that hide the photo while open; reinstating over them needs a note.
    var HIDE_REASONS = ['minor', 'no_consent', 'photographer'];
    var NO_TABLE = "The table couldn't load. Reload the page to try again.";

    // ---- helpers ------------------------------------------------------------

    function $(id) { return document.getElementById(id); }
    var Ui = window.ImpUi;
    var esc = Ui.esc, niceDate = Ui.niceDate, say = Ui.say;
    function stripTags(html) { return String(html).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim(); }
    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
    function quote(s) { return '“' + s + '”'; }
    function listNames(names) {
        var shown = names.slice(0, 5).map(quote);
        if (names.length > 5) shown.push(plural(names.length - 5, 'other', 'others'));
        if (shown.length < 2) return shown.join('');
        return shown.slice(0, -1).join(', ') + ' and ' + shown[shown.length - 1];
    }

    function busy(btn, on, label) {
        if (!btn) return;
        if (on) {
            btn.setAttribute('data-label', btn.innerHTML);
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner" aria-hidden="true"></i>' + esc(label);
        } else {
            btn.disabled = false;
            if (btn.hasAttribute('data-label')) btn.innerHTML = btn.getAttribute('data-label');
            btn.removeAttribute('data-label');
        }
    }

    function closest(el, sel) { return el && el.closest ? el.closest(sel) : null; }

    /**
     * A DataTable over JS rows.
     *   cols: [{cls, label, html(row), sort(row)?, text(row)?, sortable?:false}]
     *   opts: {rows, id(row), empty, order, pageLength, dom, filterLabel}
     * cls is the <th>'s class; columnDefs targets it as a bare class name.
     */
    function makeTable(el, cols, opts) {
        if (!hasDT) return null;
        var fixed = cols.filter(function (c) { return c.sortable === false; }).map(function (c) { return c.cls; });
        var dt = jq(el).DataTable({
            data: opts.rows || [],
            dom: opts.dom || 'frtip',
            autoWidth: false,
            pageLength: opts.pageLength || 25,
            lengthMenu: [[25, 50, 100, -1], [25, 50, 100, 'All']],
            order: opts.order || [],
            columns: cols.map(function (c) {
                return {
                    data: null,
                    className: c.cls,
                    render: function (d, type, row) {
                        if (type === 'sort' || type === 'type') return c.sort ? c.sort(row) : stripTags(c.html(row)).toLowerCase();
                        if (type === 'filter') return c.text ? c.text(row) : stripTags(c.html(row));
                        return c.html(row);
                    }
                };
            }),
            columnDefs: fixed.length ? [{ targets: fixed, orderable: false, searchable: false }] : [],
            createdRow: function (tr, row) {
                tr.setAttribute('data-id', String(opts.id(row)));
                Array.prototype.forEach.call(tr.cells, function (td, i) {
                    if (cols[i] && cols[i].label) td.setAttribute('data-label', cols[i].label);
                });
            },
            language: {
                search: '',
                searchPlaceholder: 'Filter…',
                lengthMenu: 'Show _MENU_',
                emptyTable: opts.empty,
                zeroRecords: 'Nothing matches that filter.',
                info: '_START_–_END_ of _TOTAL_',
                infoEmpty: '',
                infoFiltered: '(filtered from _MAX_)',
                paginate: { previous: 'Previous', next: 'Next' }
            }
        });
        jq(dt.table().container()).find('.dataTables_filter input').attr('aria-label', opts.filterLabel || 'Filter the table');
        return dt;
    }

    function replaceRows(dt, rows) {
        if (!dt) return;
        dt.clear();
        dt.rows.add(rows);
        dt.draw(false);
    }

    /** One open inline row (reject reason, confirm) per table. */
    function childRows(dt) {
        var open = null;
        return {
            open: function (tr, html) {
                this.close();
                var r = dt.row(tr);
                r.child(html, 'imp-child').show();
                tr.classList.add('imp-has-child');
                open = { tr: tr, row: r };
                var child = tr.nextElementSibling;
                return child && child.classList.contains('imp-child') ? child : null;
            },
            close: function () {
                if (!open) return null;
                var was = open;
                this.opener = open.tr.querySelector('[aria-expanded="true"]');
                open.row.child.remove();
                open.tr.classList.remove('imp-has-child');
                Array.prototype.forEach.call(open.tr.querySelectorAll('[aria-expanded="true"]'), function (b) {
                    b.setAttribute('aria-expanded', 'false');
                });
                open = null;
                return was.tr;
            },
            isOpenFor: function (tr) { return !!open && open.tr === tr; }
        };
    }

    /** Escape inside an open inline row closes it and returns focus to its opener. */
    function escapeCloses(tableEl, ctl, openerSel) {
        tableEl.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape' || !closest(e.target, 'tr.imp-child')) return;
            e.preventDefault();
            var tr = ctl.close();
            var opener = ctl.opener || (tr && tr.querySelector(openerSel));
            if (opener) opener.focus();
        });
    }

    /**
     * A change was saved (or refused) but the list couldn't be reloaded: put
     * every button left mid-action back, and say how to catch up.
     */
    function refreshFailed(errEl, roots, e) {
        roots.forEach(function (root) {
            if (!root) return;
            Array.prototype.forEach.call(root.querySelectorAll('button[data-label]'), function (b) { busy(b, false); });
        });
        say(errEl, "The list couldn't be updated: " + e.message + ' Reload the page to see the current state.');
        if (errEl && errEl.scrollIntoView) errEl.scrollIntoView({ block: 'nearest' });
    }

    function setCount(id, n) { var el = $(id); if (el) el.textContent = String(n); }

    /**
     * The Team & approvals counts in the Marketing nav (every
     * [data-imp-waiting="team"], the Approvals count #imp-tab-queues-n among
     * them); hidden at zero. n is this page's shares + takedowns; the donated
     * photos (C.donations, kept current by donationCards()) and the other modules'
     * items (ImpConfig.otherCount) are still waiting, so they count too.
     */
    function setWaiting(n) {
        window.ImpShell.setWaiting(n + Math.max(0, +C.otherCount || 0) + (C.donations || []).length);
    }

    /**
     * Brings the row whose id is `id` into view: turns the DataTable to its
     * page, marks it .imp-row-focus and focuses its first action. Returns
     * false when the row is not in the table (already decided).
     */
    function focusRow(dt, id) {
        if (!dt || !(id > 0)) return false;
        var order = dt.rows({ order: 'applied', search: 'applied' }).indexes().toArray();
        var pos = -1;
        for (var i = 0; i < order.length; i++) {
            var tr0 = dt.row(order[i]).node();
            if (tr0 && +tr0.getAttribute('data-id') === id) { pos = i; break; }
        }
        if (pos < 0) return false;
        var len = dt.page.len();
        if (len > 0) dt.page(Math.floor(pos / len)).draw(false);
        var tr = dt.row(order[pos]).node();
        if (!tr) return false;
        tr.classList.add('imp-row-focus');
        var btn = tr.querySelector('button');
        if (btn) btn.focus({ preventScroll: true });
        var reduce = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        tr.scrollIntoView({ block: 'center', behavior: reduce ? 'auto' : 'smooth' });
        return true;
    }

    /** A section's outcome line: green for done, red for refused. */
    function note(el, text, isError) {
        if (!el) return;
        el.classList.toggle('imp-msg-ok', !isError);
        el.classList.toggle('imp-msg-error', !!isError);
        say(el, text, isError ? 'fa-circle-exclamation' : 'fa-circle-check');
    }

    /** Where tr sits among the rows on the current page (-1 if gone). */
    function rowIndex(dt, tr) {
        return dt ? dt.rows({ page: 'current' }).nodes().toArray().indexOf(tr) : -1;
    }

    /**
     * After a decision redraws the table: put focus back on the same action in
     * the row now at the decided index (or the last row), or on the section
     * heading when the table is empty, and bring the section's outcome line
     * into view when it fits on screen with the focused control.
     */
    function settle(dt, idx, act, heading, msgEl) {
        var nodes = dt ? dt.rows({ page: 'current' }).nodes().toArray() : [];
        var target = null;
        if (nodes.length) {
            var tr = nodes[Math.min(Math.max(idx, 0), nodes.length - 1)];
            target = tr.querySelector('[data-act="' + act + '"]') || tr.querySelector('button');
        }
        if (!target && heading) {
            heading.setAttribute('tabindex', '-1');
            target = heading;
        }
        if (target) target.focus();
        if (!msgEl || msgEl.hidden) return;
        var m = msgEl.getBoundingClientRect();
        var t = target ? target.getBoundingClientRect() : m;
        if (m.top < 0 && t.bottom - m.top < window.innerHeight * 0.9) msgEl.scrollIntoView({ block: 'nearest' });
        else if (!target) msgEl.scrollIntoView({ block: 'nearest' });
    }

    // =========================================================================
    // Queues
    // =========================================================================

    /**
     * Donated photos: a card each, big enough to judge, opening full size in a
     * new tab. Accept or decline one, or tick several. rest() = this page's
     * shares + takedowns, for the nav's count.
     */
    function donationCards(rest) {
        var root = $('imp-donations');
        if (!root) return;
        var msg = $('imp-donations-msg');
        var heading = $('imp-donations-title');
        var picked = [];

        var copy = $('imp-donate-copy');
        copy.addEventListener('click', function () {
            var url = new URL(copy.getAttribute('data-url'), window.location.href).href;
            var said = function (text) { copy.textContent = text; };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(function () { window.ImpSave.copied(copy); }, function () { said(url); });
            } else { said(url); }
        });

        function card(d) {
            var id = d.PhotoId;
            return '<li class="imp-pcard" data-id="' + id + '">'
                + '<a class="imp-pcard-img" href="' + esc(d.DisplayUrl) + '" target="_blank" rel="noopener"><img loading="lazy" src="' + esc(d.ThumbUrl) + '" alt="' + esc(d.Title) + ' (opens larger)"></a>'
                + '<label class="imp-pcard-pick"><input type="checkbox" value="' + id + '" aria-label="Select ' + esc(quote(d.Title)) + '"></label>'
                + '<div class="imp-pcard-body"><strong class="imp-pcard-title">' + esc(d.Title) + '</strong>'
                + '<p class="imp-pcard-sub">From ' + esc(d.Donor || 'Unknown player') + ', ' + esc(niceDate(d.DonatedAt)) + (d.Event ? ' &middot; ' + esc(d.Event) : '') + '</p>'
                + '<p class="imp-pcard-sub">Photo: ' + esc(d.Credit) + (d.CreditRequired ? ' (credit required)' : '') + '</p>'
                + (d.Players.length ? '<p class="imp-pcard-sub"><i class="fas fa-user-tag" aria-hidden="true"></i> ' + esc(d.Players.join(', ')) + '</p>' : '')
                + (d.Description ? '<p class="imp-pcard-note">' + esc(d.Description) + '</p>' : '')
                + '<div class="imp-pcard-actions"><button type="button" class="imp-btn imp-btn-primary imp-btn-sm" data-act="accept"><i class="fas fa-check" aria-hidden="true"></i>Accept</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="decline" aria-expanded="false">Decline&hellip;</button></div>'
                + '<div class="imp-pcard-slot"></div></div></li>';
        }

        function draw() {
            var n = C.donations.length;
            setCount('imp-donations-n', n);
            root.innerHTML = !n ? '<p class="imp-muted imp-donations-none">No donated photos are waiting.</p>'
                : (n > 1 ? '<div class="imp-bulkbar"><label class="imp-check"><input type="checkbox" id="imp-don-all"><span>Select all ' + n + '</span></label>'
                    + '<button type="button" class="imp-btn imp-btn-primary" data-act="accept-many" disabled>Accept selected</button>'
                    + '<button type="button" class="imp-btn imp-btn-secondary" data-act="decline-many" aria-expanded="false" disabled>Decline selected&hellip;</button></div>'
                    + '<div class="imp-pcard-slot" id="imp-don-slot"></div>' : '')
                    + '<ul class="imp-pcards">' + C.donations.map(card).join('') + '</ul>';
            picked = [];
        }

        function sync() {
            picked = Array.prototype.filter.call(root.querySelectorAll('.imp-pcard-pick input'), function (b) { return b.checked; }).map(function (b) { return +b.value; });
            var all = $('imp-don-all');
            if (!all) return;
            all.checked = picked.length > 0 && picked.length === C.donations.length;
            all.indeterminate = picked.length > 0 && !all.checked;
            var yes = root.querySelector('[data-act="accept-many"]');
            var no = root.querySelector('[data-act="decline-many"]');
            yes.disabled = no.disabled = !picked.length;
            yes.textContent = picked.length ? 'Accept ' + picked.length : 'Accept selected';
            no.textContent = picked.length ? 'Decline ' + picked.length + '…' : 'Decline selected…';
        }

        function closeForms() {
            root.querySelectorAll('.imp-pcard-slot').forEach(function (s) { s.innerHTML = ''; });
            root.querySelectorAll('[aria-expanded]').forEach(function (b) { b.setAttribute('aria-expanded', 'false'); });
        }

        function decide(ids, fields) {
            fields.photo_ids = ids.slice(0, 100);   // the server's most per call
            var at = C.donations.findIndex(function (d) { return d.PhotoId === ids[0]; });
            root.querySelectorAll('button, input').forEach(function (b) { b.disabled = true; });
            return Api.post('donationdecide', fields).then(function (d) {
                C.donations = C.donations.filter(function (x) { return d.done.indexOf(x.PhotoId) === -1; });
                draw();
                setWaiting(rest());
                var bad = d.failed || [];
                note(msg, (d.done.length ? plural(d.done.length, 'photo ', 'photos ') + (fields.accept ? 'added to your library. Find ' + (d.done.length === 1 ? 'it' : 'them') + ' under Photos.' : 'declined and deleted.') + ' ' : '')
                    + (bad.length ? plural(bad.length, 'photo', 'photos') + ' couldn’t be decided: ' + bad[0].error : ''), !d.done.length);
                var next = root.querySelectorAll('.imp-pcard [data-act="accept"]')[Math.min(Math.max(at, 0), C.donations.length - 1)];
                if (next) next.focus(); else { heading.setAttribute('tabindex', '-1'); heading.focus(); }
            }, function (e) {
                root.querySelectorAll('button, input').forEach(function (b) { b.disabled = false; });
                sync();
                note(msg, e.message, true);
            });
        }

        function openDecline(btn, slot, ids) {
            closeForms();
            btn.setAttribute('aria-expanded', 'true');
            slot.innerHTML = '<form class="imp-pcard-form" novalidate><label class="imp-label">Why?<select class="imp-input" name="reason"><option value="">Choose a reason</option>'
                + Object.keys(C.declineReasons).map(function (k) { return '<option value="' + esc(k) + '">' + esc(C.declineReasons[k]) + '</option>'; }).join('')
                + '</select></label><label class="imp-label">Note to the donor <span class="imp-label-opt" data-opt>(optional)</span><textarea class="imp-textarea" name="note" maxlength="500" rows="2"></textarea></label>'
                + '<p class="imp-hint">The donor sees this. ' + (ids.length > 1 ? 'The photos are' : 'The photo is') + ' deleted.</p>'
                + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
                + '<div class="imp-form-actions"><button type="submit" class="imp-btn imp-btn-danger imp-btn-sm">Decline ' + (ids.length > 1 ? ids.length + ' photos' : 'photo') + '</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary imp-btn-sm" data-act="cancel">Cancel</button></div></form>';
            var form = slot.querySelector('form');
            var reason = form.elements.reason;
            reason.addEventListener('change', function () { form.querySelector('[data-opt]').textContent = reason.value === 'other' ? '(required)' : '(optional)'; });
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var text = form.elements.note.value.trim();
                if (!reason.value) {
                    say(form.querySelector('.imp-msg'), 'Choose a reason.');
                    reason.focus();
                    return;
                }
                if (reason.value === 'other' && !text) {
                    say(form.querySelector('.imp-msg'), 'Tell the donor why.');
                    form.elements.note.focus();
                    return;
                }
                decide(ids, { accept: false, reason: reason.value, note: text });
            });
            reason.focus();
        }

        root.addEventListener('change', function (e) {
            if (e.target.id === 'imp-don-all') {
                root.querySelectorAll('.imp-pcard-pick input').forEach(function (b) { b.checked = e.target.checked; });
            }
            if (e.target.type === 'checkbox') { closeForms(); sync(); }
        });
        function cancel() {
            var opener = root.querySelector('[aria-expanded="true"]');
            closeForms();
            if (opener) opener.focus();
        }
        root.addEventListener('keydown', function (e) { if (e.key === 'Escape' && closest(e.target, 'form')) cancel(); });
        root.addEventListener('click', function (e) {
            var b = closest(e.target, 'button[data-act]');
            if (!b) return;
            var act = b.getAttribute('data-act');
            var li = closest(b, '.imp-pcard');
            if (act === 'cancel' || b.getAttribute('aria-expanded') === 'true') cancel();
            else if (act === 'accept') decide([+li.getAttribute('data-id')], { accept: true });
            else if (act === 'accept-many') decide(picked, { accept: true });
            else if (act === 'decline') openDecline(b, li.querySelector('.imp-pcard-slot'), [+li.getAttribute('data-id')]);
            else if (act === 'decline-many') openDecline(b, $('imp-don-slot'), picked.slice());
        });

        draw();
        var focus = C.focusDonation > 0 && root.querySelector('.imp-pcard[data-id="' + C.focusDonation + '"]');
        if (focus) {
            focus.querySelector('[data-act="accept"]').focus({ preventScroll: true });
            root.scrollIntoView({ block: 'nearest' });
        }
        return draw;
    }

    function queuesPage() {
        C.donations = C.donations || [];
        var restCount = (C.shares || []).length + (C.takedowns || []).length;
        var drawDonations = donationCards(function () { return restCount; });
        var error = $('imp-q-error');
        var sharesEl = $('imp-shares');
        var reportsEl = $('imp-reports');
        var sharesMsg = $('imp-shares-msg');
        var reportsMsg = $('imp-reports-msg');
        /** The outcome goes in the decided section; the other section's line is cleared. */
        function outcome(el, text, isError) {
            [sharesMsg, reportsMsg].forEach(function (m) { if (m && m !== el) say(m, ''); });
            note(el, text, isError);
        }
        if (!hasDT) { say(error, NO_TABLE); return; }

        function photoCell(r, badge) {
            // An escalated report's photo lives in one of the kingdom's parks, not here: open it there.
            var base = r.Escalated && r.OwnerToken ? (C.uir || '') + 'Imp/index/' + r.OwnerToken : C.libraryUrl;
            var href = base + '&photo=' + r.PhotoId;
            return '<a class="imp-q-photo" href="' + esc(href) + '">'
                + '<img class="imp-q-thumb" src="' + esc(r.ThumbUrl) + '" alt="" loading="lazy" width="120" height="90">'
                + '<span class="imp-q-title">' + esc(r.Title) + '</span></a>'
                + (badge || '');
        }
        function who(name, when) {
            return '<span class="imp-q-who">' + esc(name || 'Unknown player') + '</span>'
                + '<span class="imp-sub">' + esc(niceDate(when)) + '</span>';
        }

        // ---- share requests ----
        var shares = null;
        var shareRows = null;
        if (sharesEl) {
            shares = makeTable(sharesEl, [
                {
                    cls: 'imp-col-pick', sortable: false,
                    html: function (r) { return '<label class="imp-pick"><input type="checkbox" value="' + r.ShareId + '" aria-label="Select ' + esc(quote(r.Title)) + '"></label>'; }
                },
                { cls: 'imp-col-photo', html: function (r) { return photoCell(r); }, sort: function (r) { return String(r.Title).toLowerCase(); } },
                { cls: 'imp-col-from', label: 'From', html: function (r) { return esc(r.From); } },
                { cls: 'imp-col-when', label: 'Requested', html: function (r) { return who(r.RequestedBy, r.RequestedAt); }, sort: function (r) { return r.RequestedAt; } },
                {
                    cls: 'imp-col-credit', label: 'Credit',
                    html: function (r) {
                        return (r.CreditRequired
                            ? '<span class="imp-badge imp-badge-req">Credit required</span>'
                            : '<span class="imp-badge imp-badge-opt">Credit not required</span>')
                            + (r.Credit ? '<span class="imp-sub">Photo: ' + esc(r.Credit) + '</span>' : '');
                    },
                    sort: function (r) { return r.CreditRequired ? 1 : 0; }
                },
                {
                    cls: 'imp-col-actions', sortable: false,
                    html: function () {
                        return '<div class="imp-row-actions">'
                            + '<button type="button" class="imp-btn imp-btn-primary" data-act="approve"><i class="fas fa-check" aria-hidden="true"></i>Approve</button>'
                            + '<button type="button" class="imp-btn imp-btn-secondary" data-act="reject" aria-expanded="false">Reject&hellip;</button>'
                            + '</div>';
                    }
                }
            ], {
                rows: C.shares || [],
                id: function (r) { return r.ShareId; },
                order: [[3, 'asc']],
                empty: 'No share requests are waiting.',
                filterLabel: 'Filter share requests'
            });
            shareRows = childRows(shares);
            escapeCloses(sharesEl, shareRows, '[data-act="reject"]');
        }

        // ---- approve several ----
        var bulk = { bar: $('imp-shares-bulk'), all: $('imp-shares-all'), go: $('imp-shares-approve') };
        /** The ticked boxes on the page in view: nobody approves a row they can't see. */
        function boxes(on) {
            return Array.prototype.filter.call(sharesEl.querySelectorAll('.imp-pick input'), function (b) { return !on || b.checked; });
        }
        function syncBulk() {
            if (!sharesEl || !bulk.bar) return;
            var all = boxes(false).length;
            var n = boxes(true).length;
            bulk.bar.hidden = all < 2;
            bulk.all.checked = n > 0 && n === all;
            bulk.all.indeterminate = n > 0 && n < all;
            bulk.go.disabled = n === 0;
            bulk.go.textContent = n ? 'Approve ' + n : 'Approve selected';
        }
        if (shares && bulk.bar) {
            sharesEl.addEventListener('change', function (e) { if (closest(e.target, '.imp-pick')) syncBulk(); });
            bulk.all.addEventListener('change', function () {
                boxes(false).forEach(function (b) { b.checked = bulk.all.checked; });
                syncBulk();
            });
            shares.on('draw', function () {
                boxes(false).forEach(function (b) { b.checked = false; });
                syncBulk();
            });
            bulk.go.addEventListener('click', function () {
                var ids = boxes(true).map(function (b) { return +b.value; });
                bulk.go.disabled = true;
                bulk.go.textContent = 'Approving…';
                Api.post('shareapprove', { share_ids: ids }).then(function (d) {
                    var bad = d.failed || [];
                    outcome(sharesMsg, (d.done.length ? plural(d.done.length, 'photo is', 'photos are') + ' approved. ' : '')
                        + (bad.length ? bad.length + ' couldn’t be approved: ' + bad[0].error : ''), !d.done.length);
                    return refresh({ dt: shares, idx: 0, act: 'approve', heading: $('imp-shares-title'), msg: sharesMsg });
                }, function (e) {
                    syncBulk();
                    outcome(sharesMsg, e.message, true);
                });
            });
            syncBulk();
        }

        // ---- takedown requests ----
        var reports = makeTable(reportsEl, [
            {
                cls: 'imp-col-photo',
                html: function (r) {
                    return photoCell(r, (r.PhotoStatus === 'hidden'
                        ? '<span class="imp-badge imp-badge-wait">Hidden while under review</span>'
                        : '<span class="imp-badge imp-badge-opt">Still visible</span>')
                        + (r.Escalated && r.OwnerName
                            ? '<span class="imp-badge imp-badge-req">From '
                                + esc(r.OwnerName) + '</span>'
                            : ''));
                },
                sort: function (r) { return String(r.Title).toLowerCase(); }
            },
            { cls: 'imp-col-reason', label: 'Reason', html: function (r) { return esc(REASONS[r.Reason] || r.Reason); } },
            {
                cls: 'imp-col-details', label: 'Details',
                html: function (r) { return r.Details ? '<span class="imp-q-details">' + esc(r.Details) + '</span>' : '<span class="imp-muted">No details given</span>'; }
            },
            {
                cls: 'imp-col-when', label: 'Reported',
                html: function (r) {
                    if (!r.FiledByHidden) return who(r.FiledBy, r.FiledAt);
                    return '<span class="imp-q-who imp-muted">Reporter hidden</span>'
                        + '<span class="imp-sub">You uploaded this photo</span>'
                        + '<span class="imp-sub">' + esc(niceDate(r.FiledAt)) + '</span>';
                },
                text: function (r) { return (r.FiledByHidden ? 'Reporter hidden' : (r.FiledBy || '')) + ' ' + niceDate(r.FiledAt); },
                sort: function (r) { return r.FiledAt; }
            },
            {
                cls: 'imp-col-actions', sortable: false,
                html: function (r) {
                    return '<div class="imp-row-actions">'
                        + (r.CanReinstate === false ? '<span class="imp-sub">Only an officer can put it back</span>'
                            : '<button type="button" class="imp-btn imp-btn-secondary" data-act="reinstate" aria-expanded="false"><i class="fas fa-rotate-left" aria-hidden="true"></i>Put it back</button>')
                        + '<button type="button" class="imp-btn imp-btn-danger-quiet" data-act="remove" aria-expanded="false"><i class="fas fa-trash-can" aria-hidden="true"></i>Remove</button>'
                        + '</div>';
                }
            }
        ], {
            rows: C.takedowns || [],
            id: function (r) { return r.TakedownId; },
            order: [[3, 'asc']],
            empty: C.isPark
                ? 'No reports are waiting. Reports on photos owned by your kingdom or by Amtgard go to their officers.'
                : 'No reports are waiting.',
            filterLabel: 'Search reported photos'
        });
        var reportRows = childRows(reports);
        escapeCloses(reportsEl, reportRows, '[data-act="remove"]');

        /**
         * Reload both tables. after (optional) = {dt, idx, act, heading, msg}:
         * where focus goes once the rows are redrawn.
         */
        function refresh(after) {
            return Api.post('queue', { scope: C.scope }).then(function (d) {
                if (shares) { shareRows.close(); replaceRows(shares, d.shares || []); setCount('imp-shares-n', (d.shares || []).length); }
                reportRows.close();
                replaceRows(reports, d.takedowns || []);
                setCount('imp-reports-n', (d.takedowns || []).length);
                restCount = (d.shares || []).length + (d.takedowns || []).length;
                if (d.donations && d.donations.length !== C.donations.length) { C.donations = d.donations; drawDonations(); }
                setWaiting(restCount);
                if (after) settle(after.dt, after.idx, after.act, after.heading, after.msg);
            }, function (e) { refreshFailed(error, [sharesEl, reportsEl], e); });
        }
        function afterShare(tr, act) {
            return { dt: shares, idx: rowIndex(shares, tr), act: act, heading: $('imp-shares-title'), msg: sharesMsg };
        }
        function afterReport(tr, act) {
            return { dt: reports, idx: rowIndex(reports, tr), act: act, heading: $('imp-reports-title'), msg: reportsMsg };
        }

        function rowData(dt, tr) { return dt.row(tr).data(); }

        // ---- share actions ----
        function openReject(tr, btn, r) {
            if (shareRows.isOpenFor(tr)) { shareRows.close(); btn.focus(); return; }
            var fid = 'imp-rej-' + r.ShareId;
            var child = shareRows.open(tr,
                '<form class="imp-inline-form imp-child-form" data-form="reject">'
                + '<label class="imp-label" for="' + fid + '">Why are you rejecting ' + esc(quote(r.Title)) + '? <span class="imp-label-opt">(required)</span></label>'
                + '<textarea class="imp-textarea" id="' + fid + '" maxlength="500" required></textarea>'
                + '<p class="imp-hint">The reason shows in the photo’s share history, where the uploader sees it.</p>'
                + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
                + '<div class="imp-form-actions">'
                + '<button type="submit" class="imp-btn imp-btn-danger" disabled>Reject request</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>'
                + '</div></form>');
            btn.setAttribute('aria-expanded', 'true');
            if (!child) return;
            var form = child.querySelector('form');
            var text = form.querySelector('textarea');
            var submit = form.querySelector('[type="submit"]');
            text.addEventListener('input', function () { submit.disabled = !text.value.trim(); });
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                if (!text.value.trim()) return;
                busy(submit, true, 'Rejecting…');
                var after = afterShare(tr, 'reject');
                Api.post('sharedecide', { share_id: r.ShareId, approve: false, reason: text.value.trim() }).then(function () {
                    outcome(sharesMsg, 'The share request for ' + quote(r.Title) + ' was rejected. The uploader can see your reason.');
                    say(error, '');
                    return refresh(after);
                }, function (e2) {
                    busy(submit, false);
                    say(form.querySelector('.imp-msg-error'), e2.message);
                    if (/already decided/i.test(e2.message)) refresh(after);
                });
            });
            text.focus();
        }

        function approve(tr, btn, r) {
            busy(btn, true, 'Approving…');
            var after = afterShare(tr, 'approve');
            Api.post('sharedecide', { share_id: r.ShareId, approve: true }).then(function () {
                outcome(sharesMsg, quote(r.Title) + ' is approved. '
                    + (C.isAmtgard ? 'Every kingdom and park can use it now.' : 'Every park in ' + C.scopeName + ' can use it now.'));
                say(error, '');
                return refresh(after);
            }, function (e) {
                busy(btn, false);
                outcome(sharesMsg, e.message, true);
                if (/already decided/i.test(e.message)) refresh(after);
                else btn.focus();
            });
        }

        if (sharesEl) {
            sharesEl.addEventListener('click', function (e) {
                var btn = closest(e.target, 'button');
                if (!btn || !sharesEl.contains(btn)) return;
                var act = btn.getAttribute('data-act');
                if (act === 'cancel') {
                    var tr0 = shareRows.close();
                    var opener = tr0 && tr0.querySelector('[data-act="reject"]');
                    if (opener) opener.focus();
                    return;
                }
                var tr = closest(btn, 'tr[data-id]');
                if (!tr) return;
                var r = rowData(shares, tr);
                if (!r) return;
                if (act === 'approve') approve(tr, btn, r);
                else if (act === 'reject') openReject(tr, btn, r);
            });
        }

        // ---- takedown actions ----
        function openDecision(tr, btn, r, act) {
            if (reportRows.isOpenFor(tr) && btn.getAttribute('aria-expanded') === 'true') {
                reportRows.close();
                btn.focus();
                return;
            }
            var remove = act === 'remove';
            // Reinstating over a reason that hides the photo needs a note (the server refuses without one).
            var needsNote = !remove && HIDE_REASONS.indexOf(r.Reason) !== -1;
            var fid = 'imp-note-' + r.TakedownId;
            var lead = remove
                ? 'Remove ' + quote(r.Title) + ' for every group? Downloads already made can’t be recalled, and this can’t be undone.'
                : 'Put ' + quote(r.Title) + ' back in the library and close this report?'
                    + (r.PhotoStatus === 'hidden' ? ' The photo becomes visible again, unless another report is still holding it.' : ' The photo stays in the library.');
            var child = reportRows.open(tr,
                '<form class="imp-inline-form imp-child-form" data-form="decide" novalidate>'
                + '<div class="imp-confirm' + (remove ? '' : ' imp-confirm-info') + '"><p>' + esc(lead) + '</p></div>'
                + '<label class="imp-label" for="' + fid + '">'
                + (needsNote ? 'Why can the photo come back?' : 'Note to the person who reported it')
                + ' <span class="imp-label-opt">(' + (needsNote ? 'required' : 'optional') + ')</span></label>'
                + '<textarea class="imp-textarea" id="' + fid + '" maxlength="500"' + (needsNote ? ' required aria-describedby="' + fid + '-hint"' : '') + '></textarea>'
                + '<p class="imp-hint"' + (needsNote ? ' id="' + fid + '-hint"' : '') + '>'
                + (needsNote
                    ? 'This report says ' + esc(String(REASONS[r.Reason] || r.Reason).toLowerCase()) + '. Say how you checked. The person who reported it sees your note under Photos I reported in the library.'
                    : 'They see it under Photos I reported in the library.')
                + '</p>'
                + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
                + '<div class="imp-form-actions">'
                + (remove
                    ? '<button type="submit" class="imp-btn imp-btn-danger">Remove the photo</button>'
                    : '<button type="submit" class="imp-btn imp-btn-primary">Put the photo back</button>')
                + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">Cancel</button>'
                + '</div></form>');
            btn.setAttribute('aria-expanded', 'true');
            if (!child) return;
            var form = child.querySelector('form');
            var noteEl = form.querySelector('textarea');
            var submit = form.querySelector('[type="submit"]');
            noteEl.addEventListener('input', function () {
                if (noteEl.value.trim()) { noteEl.removeAttribute('aria-invalid'); say(form.querySelector('.imp-msg-error'), ''); }
            });
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                if (needsNote && !noteEl.value.trim()) {
                    say(form.querySelector('.imp-msg-error'), 'Add a note saying why the photo can come back.');
                    noteEl.setAttribute('aria-invalid', 'true');
                    noteEl.focus();
                    return;
                }
                busy(submit, true, remove ? 'Removing…' : 'Reinstating…');
                var after = afterReport(tr, act);
                Api.post('takedowndecide', { takedown_id: r.TakedownId, outcome: act, note: noteEl.value.trim() }).then(function (d) {
                    var msg;
                    if (remove) msg = quote(r.Title) + ' was removed from every group’s library.';
                    else if (d.photo_status === 'hidden') msg = 'The report on ' + quote(r.Title) + ' is closed. The photo stays hidden while another report on it is open.';
                    else msg = 'The report on ' + quote(r.Title) + ' is closed and the photo is in the library.';
                    outcome(reportsMsg, msg);
                    say(error, '');
                    return refresh(after);
                }, function (e2) {
                    busy(submit, false);
                    say(form.querySelector('.imp-msg-error'), e2.message);
                    if (/already decided/i.test(e2.message)) refresh(after);
                });
            });
            if (needsNote) noteEl.focus();
            else submit.focus();
        }

        reportsEl.addEventListener('click', function (e) {
            var btn = closest(e.target, 'button');
            if (!btn || !reportsEl.contains(btn)) return;
            var act = btn.getAttribute('data-act');
            if (act === 'cancel') {
                var tr0 = reportRows.close();
                var opener = reportRows.opener || (tr0 && tr0.querySelector('[data-act="remove"]'));
                if (opener) opener.focus();
                return;
            }
            var tr = closest(btn, 'tr[data-id]');
            if (!tr) return;
            var r = rowData(reports, tr);
            if (!r) return;
            if (act === 'reinstate' || act === 'remove') openDecision(tr, btn, r, act);
        });

        // ---- &share= / &report=: the row a Needs-you link points at ----
        // A row that is gone was decided since the link was made: say so in its section.
        var wantReport = +C.focusReport > 0 ? +C.focusReport : 0;
        var wantShare = +C.focusShare > 0 ? +C.focusShare : 0;
        if (wantReport > 0 && !focusRow(reports, wantReport)) {
            say(reportsMsg, 'Someone already decided on that report.', 'fa-circle-info');
        } else if (wantReport === 0 && wantShare > 0 && !focusRow(shares, wantShare)) {
            say(sharesEl ? sharesMsg : reportsMsg, 'That share request has already been decided.', 'fa-circle-info');
        }
    }

    // =========================================================================
    // Access
    // =========================================================================

    function accessPage() {
        var status = $('imp-a-status');
        var error = $('imp-a-error');

        // ---- the on/off switch ----
        var sw = $('imp-switch');
        var confirmBox = $('imp-switch-confirm');
        if (sw && confirmBox) {
            var go = confirmBox.querySelector('[data-act="switch-go"]');
            var swErr = confirmBox.querySelector('[data-role="switch-error"]');
            sw.addEventListener('click', function () {
                var opening = confirmBox.hidden;
                confirmBox.hidden = !opening;
                if (opening) { say(swErr, ''); go.focus(); }
            });
            confirmBox.addEventListener('click', function (e) {
                var b = closest(e.target, '[data-act]');
                if (!b) return;
                if (b.getAttribute('data-act') === 'switch-cancel') {
                    confirmBox.hidden = true;
                    sw.focus();
                    return;
                }
                if (b.getAttribute('data-act') !== 'switch-go') return;
                var turnOn = !C.enabled;
                busy(b, true, turnOn ? 'Turning on…' : 'Turning off…');
                Api.post('setenabled', { scope: C.scope, enabled: turnOn }).then(function () {
                    // The page differs a lot between on and off (members, header tabs): load it fresh.
                    window.location.reload();
                }, function (e2) {
                    busy(b, false);
                    say(swErr, e2.message);
                });
            });
        }

        // ---- work left in closed tools (ORK admins, Marketing off) ----
        var leftOpen = $('imp-leftovers-open');
        var leftBox = $('imp-leftovers-confirm');
        if (leftOpen && leftBox) {
            var leftGo = $('imp-leftovers-go');
            var leftErr = $('imp-leftovers-error');
            var showLeft = function (on) {
                leftBox.hidden = !on;
                leftOpen.setAttribute('aria-expanded', on ? 'true' : 'false');
                say(leftErr, '');
                (on ? $('imp-leftovers-cancel') : leftOpen).focus();
            };
            leftOpen.addEventListener('click', function () { showLeft(leftBox.hidden); });
            $('imp-leftovers-cancel').addEventListener('click', function () { showLeft(false); });
            leftGo.addEventListener('click', function () {
                busy(leftGo, true, 'Deleting…');
                Api.post('clearpark', { scope: C.scope }).then(function () {
                    window.location.reload();
                }, function (e2) {
                    busy(leftGo, false);
                    say(leftErr, e2.message);
                });
            });
        }

        if (!C.enabled) return;

        // ---- review banner: "Access looks right" ----
        var reviewed = $('imp-team-reviewed');
        var reviewBox = $('imp-team-review');
        if (reviewed && reviewBox) {
            reviewed.addEventListener('click', function () {
                var rErr = $('imp-team-review-error');
                busy(reviewed, true, 'Saving…');
                Api.post('teamreviewed', { scope: C.scope }).then(function () {
                    var done = document.createElement('div');
                    done.className = 'imp-msg imp-msg-ok';
                    done.setAttribute('role', 'status');
                    done.setAttribute('tabindex', '-1');
                    done.innerHTML = '<i class="fas fa-circle-check" aria-hidden="true"></i><span>Marked as reviewed.</span>';
                    reviewBox.parentNode.replaceChild(done, reviewBox);
                    done.focus({ preventScroll: true });
                }, function (e2) {
                    busy(reviewed, false);
                    say(rErr, e2.message);
                });
            });
        }

        // ---- members ----
        var tableEl = $('imp-members');
        if (!hasDT) { say(error, NO_TABLE); return; }
        var members = C.members || [];
        var stale = (Array.isArray(C.staleIds) ? C.staleIds : []).map(Number);
        function isStale(id) { return stale.indexOf(+id) !== -1; }
        var dt = makeTable(tableEl, [
            {
                cls: 'imp-col-member',
                html: function (r) {
                    return '<a class="imp-member-link" href="' + esc(C.uir + 'Player/profile/' + r.mundane_id) + '">' + esc(r.persona) + '</a>'
                        + (isStale(r.mundane_id) ? ' <span class="imp-badge imp-badge-req">Added by a former officer or lead</span>' : '');
                },
                sort: function (r) { return String(r.persona).toLowerCase(); }
            },
            {
                cls: 'imp-col-role', label: 'Role',
                html: function (r) { return r.role === 'lead' ? '<span class="imp-badge imp-badge-lead">Marketing lead</span>' : 'Member'; },
                sort: function (r) { return r.role === 'lead' ? 0 : 1; }
            },
            { cls: 'imp-col-by', label: 'Added by', html: function (r) { return r.granted_by_persona ? esc(r.granted_by_persona) : '<span class="imp-muted">Unknown</span>'; } },
            { cls: 'imp-col-when', label: 'Added', html: function (r) { return esc(niceDate(r.granted_at)); }, sort: function (r) { return r.granted_at; } },
            {
                cls: 'imp-col-actions', sortable: false,
                html: function (r) {
                    if (!r.can_remove) return '<span class="imp-muted">Officers manage leads</span>';
                    return '<div class="imp-row-actions">'
                        + (C.isOfficer ? '<button type="button" class="imp-btn imp-btn-secondary" data-act="role" aria-expanded="false">'
                            + (r.role === 'lead' ? 'Change to member' : 'Make lead') + '</button>' : '')
                        + '<button type="button" class="imp-btn imp-btn-danger-quiet" data-act="revoke" aria-expanded="false">'
                        + '<i class="fas fa-user-minus" aria-hidden="true"></i>Remove access</button></div>';
                }
            }
        ], {
            rows: members,
            id: function (r) { return r.mundane_id; },
            order: [[0, 'asc']],
            empty: 'Nobody yet. Add players who help with posts, photos or flyers but don’t hold an office here.',
            filterLabel: 'Filter members'
        });
        var rows = childRows(dt);
        escapeCloses(tableEl, rows, '[data-act="revoke"]');

        function isMember(id) { return members.some(function (m) { return m.mundane_id === id; }); }

        /** Reload the members; after (optional) = where focus goes, as in the queues. */
        function refresh(after) {
            return Api.post('members', { scope: C.scope }).then(function (d) {
                members = d.members || [];
                rows.close();
                replaceRows(dt, members);
                setCount('imp-members-n', members.length);
                if (after) settle(after.dt, after.idx, after.act, after.heading, after.msg);
            }, function (e) { refreshFailed(error, [tableEl, form], e); });
        }

        tableEl.addEventListener('click', function (e) {
            var btn = closest(e.target, 'button');
            if (!btn || !tableEl.contains(btn)) return;
            var act = btn.getAttribute('data-act');
            if (act === 'cancel') {
                var tr0 = rows.close();
                var opener = rows.opener || (tr0 && tr0.querySelector('[data-act="revoke"]'));
                if (opener) opener.focus();
                return;
            }
            var tr = closest(btn, 'tr[data-id]');
            if (!tr || (act !== 'revoke' && act !== 'role')) return;
            var wasOpen = rows.isOpenFor(tr) && btn.getAttribute('aria-expanded') === 'true';
            rows.close();
            if (wasOpen) { btn.focus(); return; }
            var r = dt.row(tr).data();
            var toLead = r.role !== 'lead';
            var ask = act === 'revoke'
                ? { cls: 'imp-confirm', text: 'Remove ' + esc(r.persona) + '’s access to the Marketing tools for ' + esc(C.scopeName) + '? Photos and work they made stay.',
                    go: 'Remove access', goCls: 'imp-btn-danger', stay: 'Keep access', wait: 'Removing…',
                    done: r.persona + ' no longer has access to the Marketing tools for ' + C.scopeName + '.' }
                : { cls: 'imp-confirm imp-confirm-info', text: toLead
                        ? 'Make ' + esc(r.persona) + ' a Marketing lead for ' + esc(C.scopeName) + '? They can approve and take down photos, OK posts, publish to the public, change the brand and add members.'
                        : 'Change ' + esc(r.persona) + ' back to a member? They keep every Marketing tool, but can no longer approve, publish to the public or add members.',
                    go: toLead ? 'Make lead' : 'Change to member', goCls: 'imp-btn-primary', stay: 'Cancel', wait: 'Saving…',
                    done: toLead ? r.persona + ' is now a Marketing lead for ' + C.scopeName + '.' : r.persona + ' is a member again.' };
            var child = rows.open(tr,
                '<form class="imp-inline-form imp-child-form">'
                + '<div class="' + ask.cls + '"><p>' + ask.text + '</p>'
                + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
                + '<div class="imp-form-actions">'
                + '<button type="submit" class="imp-btn ' + ask.goCls + '">' + ask.go + '</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary" data-act="cancel">' + ask.stay + '</button>'
                + '</div></div></form>');
            btn.setAttribute('aria-expanded', 'true');
            if (!child) return;
            var form = child.querySelector('form');
            var submit = form.querySelector('[type="submit"]');
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                busy(submit, true, ask.wait);
                var after = { dt: dt, idx: rowIndex(dt, tr), act: act, heading: $('imp-members-title'), msg: status };
                var send = act === 'revoke' ? Api.post('revoke', { scope: C.scope, mundane_id: r.mundane_id })
                    : Api.post('memberrole', { scope: C.scope, mundane_id: r.mundane_id, role: toLead ? 'lead' : 'member' });
                send.then(function () {
                    note(status, ask.done);
                    say(error, '');
                    return refresh(after);
                }, function (e2) {
                    busy(submit, false);
                    say(form.querySelector('.imp-msg-error'), e2.message);
                });
            });
            submit.focus();
        });

        // ---- add member: scoped player search ----
        var form = $('imp-add-form');
        var input = $('imp-add-q');
        var addBtn = $('imp-add-btn');
        var roleEl = $('imp-add-role');   // officers only
        var addErr = $('imp-add-error');
        var list = document.createElement('div');
        list.className = 'kn-ac-results imp-ac';
        list.id = 'imp-add-results';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', 'Matching players');
        document.body.appendChild(list);
        if (typeof window.acKeyNav === 'function') window.acKeyNav(input, list, 'kn-ac-open', '.kn-ac-item');

        var picked = null;
        var timer = null;
        var seq = 0;
        var debounce = typeof window.AUTOCOMPLETE_DEBOUNCE_MS === 'number' ? window.AUTOCOMPLETE_DEBOUNCE_MS : 250;

        function openList() {
            list.classList.add('kn-ac-open');
            input.setAttribute('aria-expanded', 'true');
            if (typeof window.tnPositionAcFixed === 'function') window.tnPositionAcFixed(input, list);
        }
        function closeList() {
            list.classList.remove('kn-ac-open');
            input.setAttribute('aria-expanded', 'false');
        }
        function searchUrl(q, extra) {
            // UIR ends in "?Route=": extra parameters join with "&", never "?".
            var k = C.isAmtgard ? 0 : C.kingdomId;
            return C.uir + 'KingdomAjax/playersearch/' + k + '&q=' + encodeURIComponent(q) + (extra || '');
        }
        function getJson(url) {
            return fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (res) {
                var ct = String(res.headers.get('Content-Type') || '');
                if (ct.indexOf('application/json') === -1) throw new Error(Api.SIGNED_OUT);
                return res.json();
            }, function () { throw new Error("Couldn't reach the ORK. Check your connection and try again."); });
        }
        /** Kingdom: the kingdom's players. Park: the park's, then the rest of the kingdom. Amtgard: everyone. */
        function findPlayers(q) {
            if (C.isAmtgard) return getJson(searchUrl(q, '&scope=all'));
            if (!C.parkId) return getJson(searchUrl(q));
            return Promise.all([getJson(searchUrl(q, '&park_id=' + C.parkId)), getJson(searchUrl(q))]).then(function (both) {
                var seen = {};
                return [].concat(both[0] || [], both[1] || []).filter(function (p) {
                    if (seen[p.MundaneId]) return false;
                    seen[p.MundaneId] = true;
                    return true;
                });
            });
        }
        function render(players, q) {
            if (!players.length) {
                list.innerHTML = '<div class="imp-ac-empty">No players match ' + esc(quote(q)) + '.</div>';
                openList();
                return;
            }
            list.innerHTML = players.slice(0, 20).map(function (p) {
                var id = +p.MundaneId;
                var where = [p.KAbbr, p.PAbbr].filter(Boolean).join(':');
                var already = isMember(id);
                return '<div class="kn-ac-item' + (already ? ' imp-ac-disabled' : '') + '" role="option" tabindex="-1"'
                    + ' data-id="' + id + '" data-name="' + esc(p.Persona) + '"' + (already ? ' aria-disabled="true"' : '') + '>'
                    + '<span>' + esc(p.Persona) + '</span>'
                    + '<span class="imp-ac-uses">' + (already ? 'Already on the team' : esc(where)) + '</span></div>';
            }).join('');
            openList();
        }
        function search() {
            var q = input.value.trim();
            var mine = ++seq;
            if (q.length < 2) { closeList(); return; }
            findPlayers(q).then(function (players) {
                if (mine !== seq) return;
                render(Array.isArray(players) ? players : [], q);
            }, function (e) {
                if (mine !== seq) return;
                list.innerHTML = '<div class="imp-ac-empty">' + esc(e.message) + '</div>';
                openList();
            });
        }
        function pick(item) {
            if (!item || item.getAttribute('aria-disabled') === 'true') return;
            picked = { id: parseInt(item.getAttribute('data-id'), 10), name: item.getAttribute('data-name') };
            input.value = picked.name;
            addBtn.disabled = false;
            closeList();
            seq++;
            input.focus();
        }

        input.addEventListener('input', function () {
            picked = null;
            addBtn.disabled = true;
            say(addErr, '');
            clearTimeout(timer);
            timer = setTimeout(search, debounce);
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') input.setAttribute('aria-expanded', 'false');
        });
        list.addEventListener('mousedown', function (e) { e.preventDefault(); });
        list.addEventListener('click', function (e) { pick(closest(e.target, '.kn-ac-item')); });
        list.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { input.setAttribute('aria-expanded', 'false'); return; }
            if (e.key === 'Backspace' || (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey)) input.focus();
        });
        document.addEventListener('mousedown', function (e) {
            if (list.classList.contains('kn-ac-open') && e.target !== input && !list.contains(e.target)) closeList();
        });
        function reposition() { if (list.classList.contains('kn-ac-open')) openList(); }
        window.addEventListener('resize', reposition);
        window.addEventListener('scroll', reposition, true);

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!picked) { say(addErr, 'Pick a player from the list.'); return; }
            var who = picked;
            if (isMember(who.id)) { say(addErr, who.name + ' is already on the team.'); return; }
            busy(addBtn, true, 'Adding…');
            var asLead = !!roleEl && roleEl.value === 'lead';
            Api.post('grant', { scope: C.scope, mundane_id: who.id, role: asLead ? 'lead' : 'member' }).then(function () {
                if (roleEl) roleEl.value = 'member';
                busy(addBtn, false);
                addBtn.disabled = true;
                picked = null;
                input.value = '';
                say(addErr, '');
                note(status, asLead ? who.name + ' is now a Marketing lead for ' + C.scopeName + '.'
                    : who.name + ' can now use the Marketing tools for ' + C.scopeName + '.');
                say(error, '');
                // Focus stays in the add field for the next name.
                return refresh().then(function () { input.focus(); });
            }, function (e2) {
                busy(addBtn, false);
                say(addErr, e2.message);
            });
        });
    }

    // =========================================================================
    // Tags (ORK admins)
    // =========================================================================

    function tagsPage() {
        var status = $('imp-t-status');
        var error = $('imp-t-error');
        var tableEl = $('imp-tags');
        var unusedBox = $('imp-t-unused');
        var allBox = $('imp-t-all');
        var countEl = $('imp-t-n');
        var mergeBtn = $('imp-t-merge');
        var deleteBtn = $('imp-t-delete');
        var panel = $('imp-t-panel');
        if (!hasDT || !window.ImpTags || !window.ImpCore) { say(error, NO_TABLE); return; }
        var norm = window.ImpCore.normalizeTag;

        var tags = [];
        var byId = {};
        var byName = {};
        var selected = {};          // id -> true
        var panelMode = null;       // 'merge' | 'delete' | null
        var picker = null;          // ImpTags instance in the merge panel
        var renaming = null;        // {tr, id}

        function index(list) {
            tags = list.map(function (t) { return { id: +t.id, name: String(t.name), uses: +t.uses || 0, created_at: String(t.created_at || '') }; });
            byId = {};
            byName = {};
            tags.forEach(function (t) { byId[t.id] = t; byName[t.name] = t; });
        }
        index(C.tags || []);

        var dt = makeTable(tableEl, [
            {
                cls: 'imp-col-pick', sortable: false,
                html: function (t) {
                    return '<label class="imp-pick"><input type="checkbox" class="imp-pick-box" value="' + t.id + '"'
                        + (selected[t.id] ? ' checked' : '') + ' aria-label="Select ' + esc(t.name) + '"></label>';
                },
                text: function () { return ''; }
            },
            { cls: 'imp-col-name', html: function (t) { return '<span class="imp-tag-name">' + esc(t.name) + '</span>'; }, sort: function (t) { return t.name; }, text: function (t) { return t.name; } },
            {
                cls: 'imp-col-uses', label: 'Photos',
                html: function (t) { return t.uses ? String(t.uses) : '<span class="imp-muted">0 · unused</span>'; },
                sort: function (t) { return t.uses; }, text: function (t) { return String(t.uses); }
            },
            { cls: 'imp-col-when', label: 'Created', html: function (t) { return esc(niceDate(t.created_at)); }, sort: function (t) { return t.created_at; } },
            {
                cls: 'imp-col-actions', sortable: false,
                html: function () {
                    return '<div class="imp-row-actions"><button type="button" class="imp-btn imp-btn-secondary" data-act="rename">'
                        + '<i class="fas fa-pen" aria-hidden="true"></i>Rename</button></div>';
                }
            }
        ], {
            rows: tags,
            id: function (t) { return t.id; },
            order: [[1, 'asc']],
            pageLength: 50,
            dom: 'lfrtip',
            empty: 'No tags yet. Tags are created when someone tags a photo.',
            filterLabel: 'Filter tags'
        });

        // "Unused only": a row filter for this table alone.
        jq.fn.dataTable.ext.search.push(function (settings, data, i, row) {
            if (settings.nTable !== tableEl) return true;
            return !unusedBox.checked || !row || row.uses === 0;
        });
        unusedBox.addEventListener('change', function () { dt.draw(); });

        function shownIds() {
            return dt.rows({ search: 'applied' }).data().toArray().map(function (t) { return t.id; });
        }
        function selectedTags() {
            return Object.keys(selected).map(function (id) { return byId[id]; }).filter(Boolean)
                .sort(function (a, b) { return a.name < b.name ? -1 : 1; });
        }
        function sumUses(list) { return list.reduce(function (n, t) { return n + t.uses; }, 0); }
        /** "It is on 4 photos." / "They are on up to 9 photos." (a photo can carry several of them) */
        function photosLine(list, verbOne, verbMany) {
            var n = sumUses(list);
            if (n === 0) return list.length === 1 ? 'No photo carries it.' : 'No photo carries any of them.';
            if (list.length === 1) return verbOne.replace('{n}', plural(n, 'photo', 'photos'));
            return verbMany.replace('{n}', plural(n, 'photo', 'photos'));
        }

        function syncBoxes() {
            Array.prototype.forEach.call(tableEl.querySelectorAll('.imp-pick-box'), function (b) {
                b.checked = !!selected[b.value];
            });
        }
        function sync() {
            var n = Object.keys(selected).length;
            countEl.textContent = n ? plural(n, 'tag', 'tags') + ' selected' : 'None selected';
            mergeBtn.disabled = n === 0;
            deleteBtn.disabled = n === 0;
            var shown = shownIds();
            allBox.checked = shown.length > 0 && shown.every(function (id) { return selected[id]; });
            allBox.indeterminate = !allBox.checked && shown.some(function (id) { return selected[id]; });
            if (panelMode && n === 0) closePanel(false);
            else if (panelMode === 'delete') renderDelete();
            else if (panelMode === 'merge') renderMergeText();
        }

        // A filtered-out tag stays out of a bulk action: drop it from the selection.
        dt.on('draw', function () {
            var shown = {};
            shownIds().forEach(function (id) { shown[id] = true; });
            Object.keys(selected).forEach(function (id) { if (!shown[id]) delete selected[id]; });
            syncBoxes();
            sync();
        });

        tableEl.addEventListener('change', function (e) {
            var b = e.target;
            if (!b.classList || !b.classList.contains('imp-pick-box')) return;
            if (b.checked) selected[b.value] = true; else delete selected[b.value];
            sync();
        });
        allBox.addEventListener('change', function () {
            var on = allBox.checked;
            shownIds().forEach(function (id) { if (on) selected[id] = true; else delete selected[id]; });
            syncBoxes();
            sync();
        });

        function refresh(message) {
            return Api.post('taglist', {}).then(function (d) {
                cancelRename();
                selected = {};
                index(d.tags || []);
                replaceRows(dt, tags);
                setCount('imp-tags-n', tags.length);
                if (message) say(status, message);
                say(error, '');
            }, function (e) { refreshFailed(error, [tableEl, panel], e); });
        }

        // ---- bulk panel ----
        function closePanel(focusBack) {
            if (picker) { picker.destroy(); picker = null; }
            var was = panelMode;
            panelMode = null;
            panel.hidden = true;
            panel.innerHTML = '';
            mergeBtn.setAttribute('aria-expanded', 'false');
            deleteBtn.setAttribute('aria-expanded', 'false');
            if (focusBack) (was === 'merge' ? mergeBtn : deleteBtn).focus();
        }

        function renderDelete() {
            var list = selectedTags();
            var n = list.length;
            panel.innerHTML = '<div class="imp-confirm">'
                + '<p>Delete ' + plural(n, 'tag', 'tags') + ': ' + esc(listNames(list.map(function (t) { return t.name; }))) + '? '
                + esc(photosLine(list, 'It comes off {n}.', 'They come off up to {n}.')) + ' This can’t be undone.</p>'
                + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
                + '<div class="imp-form-actions">'
                + '<button type="button" class="imp-btn imp-btn-danger" data-act="delete-go">Delete ' + plural(n, 'tag', 'tags') + '</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary" data-act="panel-cancel">Cancel</button>'
                + '</div></div>';
        }

        function mergeTarget() {
            var names = picker ? picker.get() : [];
            return names.length ? names[0] : '';
        }

        /** What a merge into `name` does: {sources, target (tag|null), error}. */
        function mergePlan(name) {
            var list = selectedTags();
            var target = byName[name] || null;
            var sources = list.filter(function (t) { return !target || t.id !== target.id; });
            var plan = { sources: sources, target: target, all: list, error: '' };
            if (target && !sources.length) plan.error = 'That is the only tag selected. Pick a different tag to merge into, or select more tags.';
            return plan;
        }

        function renderMergeText() {
            var slot = panel.querySelector('[data-role="merge-text"]');
            var go = panel.querySelector('[data-act="merge-go"]');
            var label = panel.querySelector('[data-role="merge-label"]');
            if (!slot || !go) return;
            var n = Object.keys(selected).length;
            if (label) label.textContent = 'Merge ' + plural(n, 'tag', 'tags') + ' into';
            var name = mergeTarget();
            if (!name) { slot.hidden = true; go.disabled = true; return; }
            var plan = mergePlan(name);
            if (plan.error) {
                slot.className = 'imp-msg imp-msg-warning';
                slot.innerHTML = '<span>' + esc(plan.error) + '</span>';
                slot.hidden = false;
                go.disabled = true;
                return;
            }
            var names = plan.sources.map(function (t) { return t.name; });
            var text = 'Merge ' + listNames(names) + ' into ' + quote(name)
                + (plan.target ? '' : ' (a new tag)') + '? '
                + photosLine(plan.sources, 'It is on {n}; ', 'They are on up to {n}; ')
                    .replace(/; $/, '; those photos get ' + quote(name) + ' instead.')
                + ' ' + (names.length === 1 ? 'The merged tag is' : 'The merged tags are') + ' deleted. This can’t be undone.';
            slot.className = 'imp-confirm';
            slot.innerHTML = '<p>' + esc(text) + '</p>';
            slot.hidden = false;
            go.disabled = false;
        }

        function openMerge() {
            panelMode = 'merge';
            panel.innerHTML = '<div class="imp-inline-form imp-merge-form">'
                + '<label class="imp-label" for="imp-t-target" data-role="merge-label">Merge into</label>'
                + '<input type="text" id="imp-t-target" placeholder="Pick a tag or type a new name">'
                + '<p class="imp-hint">Pick an existing tag, or type a new name and press Enter to create it.</p>'
                + '<div data-role="merge-text" hidden></div>'
                + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
                + '<div class="imp-form-actions">'
                + '<button type="button" class="imp-btn imp-btn-danger" data-act="merge-go" disabled>Merge</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary" data-act="panel-cancel">Cancel</button>'
                + '</div></div>';
            panel.hidden = false;
            var input = $('imp-t-target');
            picker = window.ImpTags.attach(input, {
                allowCreate: true,
                onChange: function (list) {
                    // One target: a new pick replaces the old one.
                    if (list.length > 1) picker.set([list[list.length - 1]]);
                    renderMergeText();
                }
            });
            renderMergeText();
            input.focus();
        }

        function openDelete() {
            panelMode = 'delete';
            renderDelete();
            panel.hidden = false;
            var go = panel.querySelector('[data-act="delete-go"]');
            if (go) go.focus();
        }

        mergeBtn.addEventListener('click', function () {
            if (panelMode === 'merge') { closePanel(true); return; }
            closePanel(false);
            mergeBtn.setAttribute('aria-expanded', 'true');
            openMerge();
        });
        deleteBtn.addEventListener('click', function () {
            if (panelMode === 'delete') { closePanel(true); return; }
            closePanel(false);
            deleteBtn.setAttribute('aria-expanded', 'true');
            openDelete();
        });

        function runMerge(btn) {
            var name = mergeTarget();
            var plan = mergePlan(name);
            var err = panel.querySelector('.imp-msg-error');
            if (!name || plan.error) return;
            var ids = plan.sources.map(function (t) { return t.id; });
            var names = plan.sources.map(function (t) { return t.name; });
            busy(btn, true, 'Merging…');
            var work;
            if (plan.target) {
                work = Api.post('tagmerge', { source_ids: ids, target_id: plan.target.id });
            } else {
                // A new name: rename the first selected tag to it, then fold the rest in.
                var first = plan.sources[0];
                work = Api.post('tagrename', { tag_id: first.id, name: name }).then(function (d) {
                    var rest = ids.slice(1);
                    return rest.length ? Api.post('tagmerge', { source_ids: rest, target_id: d.id }) : d;
                });
            }
            work.then(function () {
                closePanel(false);
                refresh('Merged ' + listNames(names) + ' into ' + quote(name) + '.');
            }, function (e) {
                busy(btn, false);
                say(err, e.message);
                refresh();
            });
        }

        function runDelete(btn) {
            var list = selectedTags();
            var err = panel.querySelector('.imp-msg-error');
            busy(btn, true, 'Deleting…');
            Api.post('tagdelete', { tag_ids: list.map(function (t) { return t.id; }) }).then(function (d) {
                closePanel(false);
                refresh('Deleted ' + plural(d.deleted, 'tag', 'tags') + ': ' + listNames(list.map(function (t) { return t.name; })) + '.');
            }, function (e) {
                busy(btn, false);
                say(err, e.message);
            });
        }

        panel.addEventListener('click', function (e) {
            var b = closest(e.target, '[data-act]');
            if (!b) return;
            var act = b.getAttribute('data-act');
            if (act === 'panel-cancel') closePanel(true);
            else if (act === 'merge-go') runMerge(b);
            else if (act === 'delete-go') runDelete(b);
        });

        // ---- inline rename ----
        function nameCell(tr) { return tr.querySelector('td.imp-col-name'); }

        function cancelRename(focusBack) {
            if (!renaming) return;
            var r = renaming;
            renaming = null;
            var td = nameCell(r.tr);
            var t = byId[r.id];
            if (td && t) td.innerHTML = '<span class="imp-tag-name">' + esc(t.name) + '</span>';
            if (focusBack) {
                var b = r.tr.querySelector('[data-act="rename"]');
                if (b) b.focus();
            }
        }

        function startRename(tr) {
            cancelRename(false);
            var id = parseInt(tr.getAttribute('data-id'), 10);
            var t = byId[id];
            var td = nameCell(tr);
            if (!t || !td) return;
            renaming = { tr: tr, id: id };
            var fid = 'imp-rename-' + id;
            td.innerHTML = '<form class="imp-rename" novalidate>'
                + '<label class="rp-sr-only" for="' + fid + '">New name for ' + esc(t.name) + '</label>'
                + '<input type="text" class="imp-input" id="' + fid + '" value="' + esc(t.name) + '" maxlength="60" autocapitalize="none" spellcheck="false">'
                + '<p class="imp-hint" data-role="rename-hint" hidden></p>'
                + '<div data-role="rename-confirm" hidden></div>'
                + '<div class="imp-msg imp-msg-error" role="alert" hidden></div>'
                + '<div class="imp-form-actions">'
                + '<button type="submit" class="imp-btn imp-btn-save">Save</button>'
                + '<button type="button" class="imp-btn imp-btn-secondary" data-act="rename-cancel">Cancel</button>'
                + '</div></form>';
            var form = td.querySelector('form');
            var input = form.querySelector('input');
            var hint = form.querySelector('[data-role="rename-hint"]');
            var confirmSlot = form.querySelector('[data-role="rename-confirm"]');
            var err = form.querySelector('.imp-msg-error');
            var save = form.querySelector('[type="submit"]');
            var confirmed = '';

            function update() {
                var n = norm(input.value);
                confirmed = '';
                confirmSlot.hidden = true;
                save.textContent = 'Save';
                if (n && n !== input.value.trim()) {
                    hint.textContent = 'Saved as ' + quote(n) + '.';
                    hint.hidden = false;
                } else {
                    hint.hidden = true;
                }
                say(err, '');
            }
            input.addEventListener('input', update);
            window.ImpSave.watch(form, save, function () { return norm(input.value) !== t.name; });
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') { e.preventDefault(); cancelRename(true); }
            });
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var n = norm(input.value);
                if (!n) { say(err, 'Enter a tag name using letters, numbers or dashes.'); return; }
                if (n === t.name) { cancelRename(true); return; }
                var clash = byName[n];
                if (clash && confirmed !== n) {
                    // Renaming onto an existing tag merges into it: say so first.
                    confirmed = n;
                    confirmSlot.className = 'imp-confirm';
                    confirmSlot.innerHTML = '<p>' + esc(quote(n) + ' already exists. Saving merges ' + quote(t.name) + ' into it: '
                        + (t.uses ? plural(t.uses, 'photo gets', 'photos get') + ' ' + quote(n) + ' instead, and ' : '')
                        + quote(t.name) + ' is deleted. This can’t be undone.') + '</p>';
                    confirmSlot.hidden = false;
                    save.textContent = 'Merge into ' + quote(n);
                    save.focus();
                    return;
                }
                window.ImpSave.saving(save, true);
                Api.post('tagrename', { tag_id: t.id, name: n }).then(function (d) {
                    return window.ImpSave.done(save, false).then(function () {
                        renaming = null;
                        return refresh(d.merged
                            ? 'Merged ' + quote(t.name) + ' into ' + quote(d.name) + '.'
                            : 'Renamed ' + quote(t.name) + ' to ' + quote(d.name) + '.').then(function () {
                            // The rows are drawn again: focus goes to the saved tag's Rename.
                            var b = tableEl.querySelector('tr[data-id="' + ((byName[d.name] || {}).id || t.id) + '"] [data-act="rename"]');
                            if (b) b.focus({ preventScroll: true });
                        });
                    });
                }, function (e2) {
                    window.ImpSave.saving(save, false);
                    say(err, e2.message);
                });
            });
            input.focus();
            input.select();
        }

        tableEl.addEventListener('click', function (e) {
            var b = closest(e.target, 'button[data-act]');
            if (!b || !tableEl.contains(b)) return;
            var act = b.getAttribute('data-act');
            if (act === 'rename') startRename(closest(b, 'tr[data-id]'));
            else if (act === 'rename-cancel') cancelRename(true);
        });

        sync();
    }

    if (C.page === 'queues') queuesPage();
    else if (C.page === 'access') accessPage();
    else if (C.page === 'tags') tagsPage();
})();
