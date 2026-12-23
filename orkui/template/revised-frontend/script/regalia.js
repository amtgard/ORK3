/* ============================================================
   What the regalia pages share, as window.Regalia: posting, messages, player
   search and in-row confirmation. It also runs
   - the read-only sheet's jobs panel and print button (Regalia_sheet.tpl);
   - the maker's work list (Regalia_work.tpl, #rg-work): Started, Done, Ask,
     hand back;
   - the Regalia Desk (Regalia_desk.tpl, #rg-desk): Send, Stop sharing and
     the group reminder;
   - the kingdom's Regalia Coordinators panel in the Kingdom Admin modal
     (Kingdomnew_index.tpl, #kn-rgc).
   The player's own page is regalia-sizes.js, loaded after this file.
   Writes go to RegaliaAjax. Job changes then reload, so what is shown comes
   from the server; the coordinator panel updates in place, since a reload
   would close the Admin modal.

   Everything a user typed (names, values) reaches the DOM through
   textContent or escaped markup, never raw HTML.
   ============================================================ */
(function () {
    'use strict';

    var page = document.getElementById('rg-page') || document.getElementById('rg-work') || document.getElementById('rg-desk') || document.getElementById('kn-rgc');
    if (!page) return;

    var UIR = page.getAttribute('data-uir') || '';
    var PID = page.getAttribute('data-player') || '0';
    var KID = page.getAttribute('data-kingdom') || '0';
    var DEBOUNCE = typeof AUTOCOMPLETE_DEBOUNCE_MS === 'number' ? AUTOCOMPLETE_DEBOUNCE_MS : 250;

    function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

    /* ---------- Talking to RegaliaAjax ---------- */

    var SESSION_MSG = 'Your session has ended, so nothing was saved. Sign in again, then make the change once more.';
    var FAIL_MSG = 'That did not work. Please try again.';

    /**
     * POST form fields; resolves to the JSON envelope. {status: -1, session:
     * true} only when the session has ended: a redirect, a login page served
     * in place of JSON, or status 5. Any other reply that is not JSON is a
     * plain failure.
     */
    function post(route, fields) {
        var body = new URLSearchParams();
        Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
        return fetch(UIR + 'RegaliaAjax/' + route, {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'manual',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
            body: body.toString()
        }).then(function (res) {
            if (res.type === 'opaqueredirect' || (res.status >= 300 && res.status < 400)) return { status: -1, session: true };
            if (res.status >= 500) return { status: -1, error: FAIL_MSG };
            return res.text().then(function (text) {
                var j = null;
                try { j = JSON.parse(text); } catch (e) { j = null; }
                if (!j || typeof j.status !== 'number') {
                    var login = res.ok && /Login\/login|name=["']?password/i.test(text);
                    return login ? { status: -1, session: true } : { status: -1, error: FAIL_MSG };
                }
                if (j.status === 5) return { status: 5, session: true };
                return j;
            });
        }, function () {
            return { status: -1, error: 'The ORK could not be reached. Check your connection and try again.' };
        });
    }

    function errorOf(r) {
        if (r.session) return SESSION_MSG;
        return r.error || FAIL_MSG;
    }

    /** Writes a message into el; a session message gets a sign-in link. */
    function say(el, r, isError) {
        if (!el) return;
        el.textContent = typeof r === 'string' ? r : errorOf(r);
        el.classList.toggle('is-error', !!isError);
        if (r && r.session) {
            var a = document.createElement('a');
            a.href = UIR + 'Login/login';
            a.textContent = 'Sign in';
            el.appendChild(document.createTextNode(' '));
            el.appendChild(a);
        }
    }

    var toastTimer = null;
    function toast(msg, isError) {
        var t = document.getElementById('rg-toast');
        if (!t) return;
        t.textContent = msg;
        t.classList.toggle('is-error', !!isError);
        t.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { t.hidden = true; }, 4000);
    }

    /*
     * Unsaved edits: a page that has any replaces this through
     * Regalia.guard(fn). While it answers true, leaving the page asks first.
     */
    var pendingEdits = function () { return false; };
    var leaving = false;

    window.addEventListener('beforeunload', function (e) {
        if (leaving || !pendingEdits()) return;
        e.preventDefault();
        e.returnValue = '';
    });

    /** The page's own reload after a write: never asks about leaving. */
    function reloadWith(msg) {
        try { sessionStorage.setItem('rg-flash', msg); } catch (e) { /* storage blocked */ }
        leaving = true;
        location.reload();
    }
    try {
        // Only a page that can show the toast takes the message.
        var flash = document.getElementById('rg-toast') ? sessionStorage.getItem('rg-flash') : null;
        if (flash) { sessionStorage.removeItem('rg-flash'); setTimeout(function () { toast(flash); }, 50); }
    } catch (e) { /* storage blocked */ }

    var printBtn = document.getElementById('rg-print');
    if (printBtn) printBtn.addEventListener('click', function () { window.print(); });

    /* ---------- Player search (global), shared by makers and assignments ---------- */

    /*
     * opts.scope: 'all' (default) searches every kingdom, ranking this one
     * first; 'kingdom' searches only KID and its principalities.
     * opts.place(input, results): positions the dropdown before it opens (a
     * dropdown inside a modal must be position:fixed or the modal clips it).
     */
    function playerSearch(input, hidden, results, onChange, opts) {
        if (!input || !hidden || !results) return;
        opts = opts || {};
        var scopeParam = opts.scope === 'kingdom' ? '' : '&scope=all';
        function open() {
            if (opts.place) opts.place(input, results);
            results.classList.add('kn-ac-open');
        }
        var timer = null;
        var seq = 0;
        var focused = -1;

        // Closing also drops any search still on its way, so it cannot reopen the list.
        function close() { clearTimeout(timer); seq++; results.classList.remove('kn-ac-open'); results.innerHTML = ''; focused = -1; }
        function items() { return $all('.kn-ac-item', results); }
        function setFocus(i) {
            var list = items();
            list.forEach(function (el, j) { el.classList.toggle('kn-ac-focused', j === i); });
            focused = i;
            if (list[i]) list[i].scrollIntoView({ block: 'nearest' });
        }
        function pick(el) {
            input.value = el.getAttribute('data-name');
            hidden.value = el.getAttribute('data-id');
            close();
            onChange(hidden.value);
        }
        function render(list) {
            results.innerHTML = '';
            if (!list.length) {
                var none = document.createElement('div');
                none.className = 'kn-ac-empty';
                none.textContent = 'No players found.';
                results.appendChild(none);
            }
            list.forEach(function (p) {
                var el = document.createElement('div');
                el.className = 'kn-ac-item';
                el.setAttribute('role', 'option');
                el.setAttribute('data-id', String(parseInt(p.MundaneId, 10) || 0));
                el.setAttribute('data-name', String(p.Persona || ''));
                el.appendChild(document.createTextNode(String(p.Persona || '')));
                if (p.KAbbr || p.PAbbr) {
                    var abbr = document.createElement('small');
                    abbr.textContent = '(' + String(p.KAbbr || '') + ':' + String(p.PAbbr || '') + ')';
                    el.appendChild(document.createTextNode(' '));
                    el.appendChild(abbr);
                }
                el.addEventListener('mousedown', function (e) { e.preventDefault(); pick(el); });
                results.appendChild(el);
            });
            open();
        }

        input.addEventListener('input', function () {
            hidden.value = '';
            onChange('');
            clearTimeout(timer);
            var q = input.value.trim();
            if (q.length < 2) { close(); return; }
            timer = setTimeout(function () {
                var mine = ++seq;
                fetch(UIR + 'KingdomAjax/playersearch/' + encodeURIComponent(KID) + scopeParam + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (list) { if (mine === seq) render(Array.isArray(list) ? list : []); })
                    .catch(function () { if (mine === seq) close(); });
            }, DEBOUNCE);
        });
        input.addEventListener('keydown', function (e) {
            var list = items();
            if (!results.classList.contains('kn-ac-open')) return;
            // Escape closes only the list, never the modal around it (the
            // modal's own Escape handler listens on the document).
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); return; }
            if (!list.length) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); setFocus(Math.min(list.length - 1, focused + 1)); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); setFocus(Math.max(0, focused - 1)); }
            else if (e.key === 'Enter' && focused >= 0) { e.preventDefault(); pick(list[focused]); }
        });
        document.addEventListener('click', function (e) {
            if (!results.contains(e.target) && e.target !== input) close();
        });
    }

    /**
     * Swaps a row's buttons for "Sure? [Yes] [Cancel]"; Yes runs onYes(restore).
     * noText replaces "Cancel"; plain is for a Yes that takes nothing away.
     */
    function confirmInRow(holder, question, yesText, onYes, noText, plain) {
        if (!holder || holder.querySelector('.rg-confirm')) return;
        var saved = Array.prototype.slice.call(holder.childNodes);
        saved.forEach(function (n) { holder.removeChild(n); });
        var box = document.createElement('span');
        box.className = 'rg-confirm';
        box.setAttribute('role', 'group');
        var q = document.createElement('span');
        q.textContent = question;
        var yes = document.createElement('button');
        yes.type = 'button';
        yes.className = 'rg-btn rg-btn-small ' + (plain ? 'rg-btn-primary' : 'rg-btn-danger') + ' rg-confirm-yes';
        yes.textContent = yesText;
        var no = document.createElement('button');
        no.type = 'button';
        no.className = 'rg-btn rg-btn-small rg-btn-ghost rg-confirm-no';
        no.textContent = noText || 'Cancel';
        box.appendChild(q);
        box.appendChild(yes);
        box.appendChild(no);
        holder.appendChild(box);
        no.focus();
        no.addEventListener('click', function () {
            holder.removeChild(box);
            saved.forEach(function (n) { holder.appendChild(n); });
            var back = holder.querySelector('button');
            if (back) back.focus();
        });
        yes.addEventListener('click', function () {
            yes.disabled = true;
            no.disabled = true;
            onYes(function restore() {
                if (box.parentNode) holder.removeChild(box);
                saved.forEach(function (n) { holder.appendChild(n); });
            });
        });
    }

    window.Regalia = {
        post: post,
        toast: toast,
        say: say,
        playerSearch: playerSearch,
        confirmInRow: confirmInRow,
        reloadWith: reloadWith,
        guard: function (fn) { pendingEdits = fn; }
    };

    if (page.id === 'rg-work') { initWork(); return; }
    if (page.id === 'rg-desk') { initDesk(); return; }
    if (page.id === 'kn-rgc') { initCoordinators(); return; }

    /* ---------- The Regalia Desk ---------- */

    function initDesk() {
        var msg = document.getElementById('rg-desk-msg');
        var table = document.getElementById('rg-desk-table');
        if (table && window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable) {
            var rows = table.querySelectorAll('tbody tr').length;
            window.jQuery(table).DataTable({
                paging: rows > 25,
                pageLength: 25,
                searching: rows > 10,
                info: rows > 25,
                lengthChange: false,
                autoWidth: false,
                order: [],
                columnDefs: [{ targets: 'rg-col-actions', orderable: false }],
                dom: "<'ork-dt-top'lf>rt<'ork-dt-bot'ip>"
            });
        }
        if (table) table.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('button') : null;
            var row = btn ? btn.closest('tr') : null;
            if (!row || btn.closest('.rg-confirm')) return;
            var id = encodeURIComponent(row.getAttribute('data-item-id'));
            var what = row.getAttribute('data-for') + '\u2019s ' + row.getAttribute('data-name');
            var maker = row.getAttribute('data-maker');
            var mine = row.getAttribute('data-mine') === '1';
            function act(route, fields, restore, done) {
                post(route, fields).then(function (r) {
                    if (r.status === 0) { reloadWith(done || r.message); return; }
                    restore();
                    say(msg, r, true);
                });
            }
            if (btn.classList.contains('rg-desk-send')) {
                confirmInRow(btn.parentNode, mine ? 'Add ' + what + ' to your work list?' : 'Send ' + what + ' to ' + maker + '?', mine ? 'Add' : 'Send', function (restore) {
                    act('send/' + id, { MakerId: row.getAttribute('data-maker-id'), Piece: row.getAttribute('data-piece') }, restore);
                }, 'Not yet', true);
            } else if (btn.classList.contains('rg-desk-stop')) {
                confirmInRow(btn.parentNode, mine ? 'Take ' + what + ' off your work list?' : 'Stop sharing these sizes with ' + maker + '?', mine ? 'Take it off' : 'Stop sharing', function (restore) {
                    act('stopsharing/' + id, {}, restore, mine ? 'Taken off your work list.' : 'Sharing stopped.');
                });
            }
        });

        var remind = document.getElementById('rg-desk-remind');
        var note = document.getElementById('rg-remind-msg');
        if (remind) remind.addEventListener('click', function () {
            var route = 'remind/' + encodeURIComponent(remind.getAttribute('data-scope')) + '/' + encodeURIComponent(remind.getAttribute('data-id'));
            confirmInRow(remind.parentNode, 'Send this to ' + remind.getAttribute('data-count') + ' players?', 'Send', function (restore) {
                post(route, { Preview: 0 }).then(function (r) {
                    if (r.status === 0) { reloadWith('Reminder sent to ' + r.recipients + ' players.'); return; }
                    restore();
                    say(note, r, true);
                });
            }, 'Not yet', true);
        });
    }

    /* ---------- The maker's work list ---------- */

    function initWork() {
        var msg = document.getElementById('rg-work-msg');
        // Server order (court date, undated last, then sent) stands until a header is pressed.
        ['rg-work-table', 'rg-work-picked-table'].forEach(function (id) {
            var table = document.getElementById(id);
            if (!table || !(window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable)) return;
            var rows = table.querySelectorAll('tbody tr').length;
            window.jQuery(table).DataTable({
                paging: rows > 25,
                pageLength: 25,
                searching: rows > 10,
                info: rows > 25,
                lengthChange: false,
                autoWidth: false,
                order: [],
                columnDefs: [{ targets: 'rg-col-actions', orderable: false }],
                dom: "<'ork-dt-top'lf>rt<'ork-dt-bot'ip>"
            });
        });
        var table = document.getElementById('rg-work-table');
        if (!table) return;

        var LOSE = ' You will no longer see these sizes.';
        function act(route, done, restore, button) {
            post(route, {}).then(function (r) {
                if (r.status === 0) { reloadWith(done); return; }
                if (restore) restore();
                if (button) button.disabled = false;
                say(msg, r, true);
            });
        }
        table.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('button') : null;
            var row = btn ? btn.closest('tr') : null;
            if (!row || btn.closest('.rg-confirm')) return;
            var id = encodeURIComponent(row.getAttribute('data-assignment-id'));
            // A self job, a player who picked them or their office: the sizes stay.
            var lose = row.getAttribute('data-keeps') === '1' ? '' : LOSE;
            if (btn.classList.contains('rg-work-started')) {
                btn.disabled = true;
                act('started/' + id, 'Marked as started.', null, btn);
            } else if (btn.classList.contains('rg-work-ask')) {
                btn.disabled = true;
                act('ask/' + id, 'The officer has been asked for the sizes.', null, btn);
            } else if (btn.classList.contains('rg-work-done')) {
                confirmInRow(btn.parentNode, 'Finished?' + lose, 'Mark done', function (restore) {
                    act('done/' + id, 'Marked done. Thank you!', restore);
                }, 'Not yet', true);
            } else if (btn.classList.contains('rg-work-decline')) {
                confirmInRow(btn.parentNode, 'Tell the officer and hand this back?' + lose, 'Hand it back', function (restore) {
                    act('decline/' + id, 'Handed back. The officer has been told.', restore);
                });
            }
        });
    }

    /* ---------- Kingdom Admin: Regalia Coordinators ---------- */

    function initCoordinators() {
        var list = document.getElementById('kn-rgc-list');
        var empty = document.getElementById('kn-rgc-empty');
        var msg = document.getElementById('kn-rgc-msg');
        var addBtn = document.getElementById('kn-rgc-add');
        var search = document.getElementById('kn-rgc-search');
        var hidden = document.getElementById('kn-rgc-id');
        var picked = '';
        if (!list || !addBtn || !search || !hidden) return;

        // Officers with kingdom edit authority only: the panel sits in its own modal.
        var overlay = document.getElementById('kn-rgc-overlay');
        var opener = document.getElementById('kn-rgc-open');
        if (overlay && opener) {
            var closeOverlay = function () {
                if (overlay.hidden) return;
                overlay.hidden = true;
                document.body.style.overflow = '';
                opener.focus();
            };
            opener.addEventListener('click', function () {
                overlay.hidden = false;
                document.body.style.overflow = 'hidden';
                search.focus();
            });
            // Tab stays inside the open modal.
            overlay.addEventListener('keydown', function (e) {
                if (e.key !== 'Tab' || overlay.hidden) return;
                var stops = $all('a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])', overlay)
                    .filter(function (el) { return el.getClientRects().length > 0; });
                if (!stops.length) return;
                var first = stops[0];
                var last = stops[stops.length - 1];
                if (e.shiftKey && (document.activeElement === first || !overlay.contains(document.activeElement))) {
                    e.preventDefault();
                    last.focus();
                } else if (!e.shiftKey && document.activeElement === last) {
                    e.preventDefault();
                    first.focus();
                }
            });
            document.getElementById('kn-rgc-close').addEventListener('click', closeOverlay);
            var downOnSelf = false;
            overlay.addEventListener('mousedown', function (e) { downOnSelf = e.target === overlay; });
            overlay.addEventListener('click', function (e) { if (downOnSelf && e.target === overlay) closeOverlay(); });
            document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeOverlay(); });
        }

        // The panel opens and closes like the Admin modal's other panels.
        var hdr = document.getElementById('kn-rgc-hdr');
        var body = document.getElementById('kn-rgc-body');
        var chev = document.getElementById('kn-rgc-chev');

        // The Regalia Desk's link opens whichever modal holds the panel.
        if (location.hash === '#regalia-coordinators') {
            window.addEventListener('load', function () {
                if (opener) { opener.click(); return; }
                if (typeof window.knOpenAdminModal !== 'function') return;
                window.knOpenAdminModal();
                if (hdr && body && body.hidden) hdr.click();
                if (hdr) hdr.scrollIntoView({ block: 'center' });
            });
        }
        if (hdr && body) {
            hdr.addEventListener('click', function () {
                var opening = body.hidden;
                body.hidden = !opening;
                hdr.setAttribute('aria-expanded', opening ? 'true' : 'false');
                if (chev) chev.classList.toggle('kn-admin-chevron-open', opening);
            });
        }

        function refreshEmpty() { if (empty) empty.hidden = list.children.length > 0; }

        var why = {};
        try { why = JSON.parse(list.getAttribute('data-why') || '{}') || {}; } catch (e) { why = {}; }

        /** One coordinator row, built from text only; inactive is '' when it grants today. */
        function rowFor(id, persona, inactive) {
            var li = document.createElement('li');
            li.className = 'kn-rgc-row';
            li.setAttribute('data-mundane-id', String(parseInt(id, 10) || 0));
            var name = document.createElement('a');
            name.className = 'kn-rgc-name';
            name.href = UIR + 'Player/profile/' + (parseInt(id, 10) || 0);
            name.textContent = persona;
            var actions = document.createElement('span');
            actions.className = 'rg-row-actions';
            var rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'rg-btn rg-btn-small rg-btn-ghost kn-rgc-remove';
            rm.textContent = 'Remove';
            actions.appendChild(rm);
            var who = document.createElement('span');
            who.className = 'kn-rgc-who';
            who.appendChild(name);
            if (inactive) {
                li.classList.add('is-inactive');
                var pill = document.createElement('span');
                pill.className = 'kn-rgc-inactive';
                pill.textContent = 'Inactive';
                var reason = document.createElement('span');
                reason.className = 'kn-rgc-why';
                reason.textContent = why[inactive] || 'This grants nothing for now.';
                who.appendChild(document.createTextNode(' '));
                who.appendChild(pill);
                who.appendChild(document.createTextNode(' '));
                who.appendChild(reason);
            }
            li.appendChild(who);
            li.appendChild(actions);
            return li;
        }

        playerSearch(search, hidden, document.getElementById('kn-rgc-results'), function (id) {
            addBtn.disabled = !id;
            picked = id ? search.value : '';
        }, {
            scope: 'kingdom',
            place: function (input, results) {
                if (typeof window.tnPositionAcFixed === 'function') window.tnPositionAcFixed(input, results);
            }
        });

        addBtn.addEventListener('click', function () {
            var id = hidden.value;
            if (!id) return;
            if (list.querySelector('[data-mundane-id="' + (parseInt(id, 10) || 0) + '"]')) {
                say(msg, 'Already a regalia coordinator.', false);
                return;
            }
            addBtn.disabled = true;
            say(msg, '', false);
            post('addcoordinator/' + encodeURIComponent(KID), { MundaneId: id }).then(function (r) {
                if (r.status === 0) {
                    list.appendChild(rowFor(id, picked, r.active === false ? String(r.inactive || 'standing') : ''));
                    refreshEmpty();
                    search.value = '';
                    hidden.value = '';
                    picked = '';
                    // active is null when their standing could not be read just now.
                    say(msg, r.active === false ? 'Coordinator added, but inactive for now.'
                        : (r.active === true ? 'Coordinator added.' : 'Coordinator added. Reload the page to see whether they are active.'), false);
                    return;
                }
                addBtn.disabled = false;
                say(msg, r, true);
            });
        });

        list.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.kn-rgc-remove') : null;
            if (!btn) return;
            var row = btn.closest('.kn-rgc-row');
            var id = row ? row.getAttribute('data-mundane-id') : '';
            confirmInRow(btn.parentNode, 'Remove this coordinator?', 'Remove', function (restore) {
                post('removecoordinator/' + encodeURIComponent(KID), { MundaneId: id }).then(function (r) {
                    if (r.status === 0) {
                        row.parentNode.removeChild(row);
                        refreshEmpty();
                        say(msg, 'Coordinator removed.', false);
                        return;
                    }
                    restore();
                    say(msg, r, true);
                });
            });
        });
        refreshEmpty();
    }

    /* ---------- Assignments (officers and coordinators) ---------- */

    var asgTable = document.getElementById('rg-asg-table');
    if (asgTable) {
        var rows = asgTable.querySelectorAll('tbody tr').length;
        if (window.jQuery && window.jQuery.fn && window.jQuery.fn.DataTable) {
            window.jQuery(asgTable).DataTable({
                paging: rows > 10,
                searching: rows > 10,
                info: rows > 10,
                lengthChange: false,
                autoWidth: false,
                order: [[2, 'asc']],
                columnDefs: [{ targets: 'rg-col-actions', orderable: false }],
                language: { emptyTable: 'No open jobs.' },
                dom: "<'ork-dt-top'lf>rt<'ork-dt-bot'ip>"
            });
        }
        var asgMsg = document.getElementById('rg-assign-msg');
        var asgBtn = document.getElementById('rg-assign-btn');
        var asgMaker = document.getElementById('rg-assign-maker');
        playerSearch(document.getElementById('rg-assign-search'), asgMaker, document.getElementById('rg-assign-results'), asgReady);
        var asgPiece = document.getElementById('rg-assign-piece');
        var asgLabel = document.getElementById('rg-assign-label');
        function asgReady() { asgBtn.disabled = !asgMaker.value || !asgPiece.value; }
        asgPiece.addEventListener('change', function () {
            asgLabel.hidden = asgPiece.value !== 'other';
            asgReady();
        });
        asgBtn.addEventListener('click', function () {
            if (!asgMaker.value || !asgPiece.value) return;
            asgBtn.disabled = true;
            post('assign/' + encodeURIComponent(PID), {
                MakerId: asgMaker.value,
                Piece: document.getElementById('rg-assign-piece').value,
                Label: document.getElementById('rg-assign-label').hidden ? '' : document.getElementById('rg-assign-label').value,
                Note: document.getElementById('rg-assign-note').value
            }).then(function (r) {
                if (r.status === 0) { reloadWith('Job given. The maker has been told.'); return; }
                say(asgMsg, r, true);
                asgBtn.disabled = false;
            });
        });
        asgTable.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('.rg-asg-renew, .rg-asg-remove') : null;
            if (!btn) return;
            var row = btn.closest('tr');
            var id = row ? row.getAttribute('data-assignment-id') : '';
            if (btn.classList.contains('rg-asg-renew')) {
                btn.disabled = true;
                post('renew/' + encodeURIComponent(id), {}).then(function (r) {
                    if (r.status === 0) { reloadWith('Access renewed for six months from today.'); return; }
                    btn.disabled = false;
                    say(asgMsg, r, true);
                });
                return;
            }
            confirmInRow(btn.parentNode, 'End this maker’s access?', 'Remove', function (restore) {
                post('remove/' + encodeURIComponent(id), {}).then(function (r) {
                    if (r.status === 0) { reloadWith('Job removed.'); return; }
                    restore();
                    say(asgMsg, r, true);
                });
            });
        });
    }
})();
