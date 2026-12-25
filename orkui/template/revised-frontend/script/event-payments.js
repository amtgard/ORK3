/*
 * Payments on the event page's RSVP tab: the same log Gate Mode keeps (EventGateAjax), for
 * tickets paid for ahead of the event. Nothing is shown as recorded until the server says so.
 */
(function () {
    'use strict';
    var C = window.EvPayConfig, modal = document.getElementById('ev-pay-modal');
    if (!C || !modal) return;
    var METHODS = [['cash', 'Cash'], ['card', 'Card'], ['online', 'Online'], ['other', 'Other']];
    var body = document.getElementById('ev-pay-body'), save = document.getElementById('ev-pay-save');
    var st = null, method = 'online', reload = false, opener = null, searchTimer = null;

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function money(n) { return '$' + Number(n).toFixed(2); }
    function token() {
        var b = new Uint8Array(16);
        crypto.getRandomValues(b);
        return Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
    }
    function send(action, data) {
        var abort = new AbortController(), limit = setTimeout(function () { abort.abort(); }, 15000);
        return fetch(C.uir + 'EventGateAjax/' + action + '/' + C.path, {
            method: 'POST', body: new URLSearchParams(data), credentials: 'same-origin', signal: abort.signal
        }).then(function (r) { return r.json(); }).catch(function () {
            return { status: -1, error: 'No connection. Nothing was confirmed; try again.' };
        }).then(function (r) { clearTimeout(limit); return r; });
    }

    function open(id, persona, from) {
        opener = from;
        reload = false;
        modal.classList.add('ev-modal-open');
        document.body.style.overflow = 'hidden';
        if (id) choose(id, persona);
        else { st = null; drawSearch(); }
    }

    function close() {
        if (st && st.busy) return;
        modal.classList.remove('ev-modal-open');
        document.body.style.overflow = '';
        st = null;
        // The change moved someone into or out of a table this page drew on the server.
        if (reload) { location.hash = 'ev-tab-rsvp'; location.reload(); return; }
        if (opener) opener.focus();
    }

    function choose(id, persona) {
        st = { id: id, name: persona, p: null, pays: [], qty: {}, each: {}, otherType: '', otherAmount: '', busy: true, error: '', done: '', request: token() };
        draw();
        load(st);
    }

    function load(s) {
        return send('card', { MundaneId: s.id }).then(function (r) {
            s.busy = false;
            if (r.status !== 0) s.error = r.error;
            else { s.p = r.Person; s.pays = r.Payments; updateTables(s); }
            if (st === s) draw();
        });
    }

    function updateTables(s) {
        document.querySelectorAll('[data-paid="' + s.id + '"]').forEach(function (cell) {
            cell.querySelector('.ev-pay-for').textContent = s.p.Tickets.join(', ');
            cell.querySelector('.ev-pay-btn').textContent = s.p.Tickets.length ? 'Edit' : 'Mark paid';
        });
        var listed = !!document.querySelector('#ev-paid-table [data-paid="' + s.id + '"]');
        reload = listed !== (s.p.Tickets.length > 0 && !s.p.Rsvp);
    }

    function chosen() {
        var out = [];
        C.ticketTypes.forEach(function (t, i) {
            for (var n = 0; n < (st.qty[i] || 0); n++) out.push({ Type: t.Type, Amount: st.each[i] !== undefined ? st.each[i] : t.Cost });
        });
        if (st.otherType.trim() || String(st.otherAmount).trim()) out.push({ Type: st.otherType.trim(), Amount: st.otherAmount });
        return out;
    }

    function drawSave() {
        var list = st && st.p && !st.p.IsLegend ? chosen() : [];
        save.disabled = !list.length || st.busy;
        save.textContent = st && st.busy === 'pay' ? 'Recording…'
            : list.length ? 'Record ' + money(list.reduce(function (n, t) { return n + (parseFloat(t.Amount) || 0); }, 0)) + ' paid' : 'Record payment';
    }

    function drawSearch() {
        document.getElementById('ev-pay-title').textContent = 'Add a paid ticket';
        body.innerHTML = '<div class="ev-modal-field"><label for="ev-pay-q">Who paid?</label>'
            + '<input type="search" id="ev-pay-q" placeholder="Find anyone by name" autocomplete="off" spellcheck="false"></div>'
            + '<div id="ev-pay-found" aria-live="polite"></div>'
            + '<p class="ev-paid-note">Someone who has not RSVP\'d is shown to officers and event staff only, and is asked to join the RSVP list.</p>';
        drawSave();
        document.getElementById('ev-pay-q').focus();
    }

    function search(q) {
        clearTimeout(searchTimer);
        var found = document.getElementById('ev-pay-found');
        if (q.length < 2) { found.innerHTML = ''; return; }
        searchTimer = setTimeout(function () {
            send('search', { Query: q }).then(function (r) {
                var box = document.getElementById('ev-pay-q');
                if (!box || box.value.trim() !== q) return;
                found.innerHTML = r.status !== 0 ? '<p class="ev-pay-err">' + esc(r.error) + '</p>' : r.Groups.map(function (g) {
                    return '<div class="ev-pay-group">' + esc(g.Label) + '</div>' + g.Players.map(function (p) {
                        return '<button type="button" class="ev-pay-hit' + (p.Banned ? ' is-banned' : '') + '" data-choose="' + p.MundaneId + '" data-persona="' + esc(p.Persona) + '">'
                            + esc(p.Persona) + ' <small>' + esc(p.Abbr) + '</small>' + (p.Banned ? ' <span class="ev-off-pill">BANNED</span>' : '') + '</button>';
                    }).join('');
                }).join('') || '<p class="ev-paid-note">No players match.</p>';
            });
        }, 250);
    }

    function draw() {
        var s = st, p = s.p, off = s.busy ? ' disabled' : '';
        document.getElementById('ev-pay-title').textContent = 'Payments: ' + s.name;
        var h = s.error ? '<p class="ev-pay-err" role="alert">' + esc(s.error) + '</p>' : s.done ? '<p class="ev-pay-ok" role="status">' + esc(s.done) + '</p>' : '';
        if (!p) {
            body.innerHTML = h || '<p class="ev-paid-note">Loading…</p>';
            drawSave();
            return;
        }
        if (p.Banned) h += '<p class="ev-pay-err"><b>Contact a member of the monarchy immediately.</b> This player is banned' + (p.BannedUntil ? ' until ' + esc(p.BannedUntil) : '') + '.</p>';
        h += s.pays.map(function (x) {
            return '<div class="ev-pay-row"><span' + (x.Voided ? ' class="is-void"' : '') + '><b>' + esc(x.Type) + '</b>, ' + money(x.Amount) + ' ' + esc(x.Method)
                + '<small>' + esc(x.AtLabel) + ', by ' + esc(x.By) + (x.Voided ? '. Voided by ' + esc(x.VoidedBy) : '') + '</small></span>'
                + '<button type="button" class="ev-pay-link" data-void="' + x.PaymentId + '" data-restore="' + (x.Voided ? 1 : '') + '"' + off + '>' + (x.Voided ? 'Restore' : 'Void') + '</button></div>';
        }).join('');
        if (p.IsLegend) {
            body.innerHTML = h + '<p class="ev-paid-note">Payments cannot be recorded for a Legend.</p>';
            drawSave();
            return;
        }
        h += '<div class="ev-pay-group">What did they pay for?</div>' + C.ticketTypes.map(function (t, i) {
            var n = s.qty[i] || 0;
            return '<div class="ev-pay-type"><span>' + esc(t.Type) + ' <small>' + money(t.Cost) + '</small></span>'
                + '<button type="button" data-step="-1" data-type="' + i + '" aria-label="One less ' + esc(t.Type) + '"' + (n && !s.busy ? '' : ' disabled') + '>&minus;</button><output>' + n + '</output>'
                + '<button type="button" data-step="1" data-type="' + i + '" aria-label="One more ' + esc(t.Type) + '"' + off + '>+</button>'
                + '<input type="number" inputmode="decimal" min="0" step="0.01" data-each="' + i + '" aria-label="Amount paid for each ' + esc(t.Type) + '" value="'
                + esc(s.each[i] !== undefined ? s.each[i] : Number(t.Cost).toFixed(2)) + '"' + (n && !s.busy ? '' : ' disabled') + '></div>';
        }).join('')
            + '<div class="ev-pay-type"><input type="text" maxlength="100" data-field="otherType" placeholder="Something else" aria-label="Something else" value="' + esc(s.otherType) + '"' + off + '>'
            + '<input type="number" inputmode="decimal" min="0" step="0.01" data-field="otherAmount" placeholder="0.00" aria-label="Amount for something else" value="' + esc(s.otherAmount) + '"' + off + '></div>'
            + '<div class="ev-modal-field"><label for="ev-pay-method">How did they pay?</label><select id="ev-pay-method"' + off + '>' + METHODS.map(function (m) {
                return '<option value="' + m[0] + '"' + (m[0] === method ? ' selected' : '') + '>' + m[1] + '</option>';
            }).join('') + '</select></div>';
        body.innerHTML = h;
        drawSave();
    }

    // One action at a time; then the server's own account of this player.
    function act(name, action, data, done) {
        var s = st;
        if (!s || s.busy) return;
        s.busy = name;
        s.error = s.done = '';
        draw();
        send(action, data).then(function (r) {
            if (r.status !== 0) {
                s.busy = false;
                s.error = r.error;
                draw();
                return;
            }
            done(s);
            load(s);
        });
    }

    save.addEventListener('click', function () {
        act('pay', 'pay', { MundaneId: st.id, Tickets: JSON.stringify(chosen()), Method: method, RequestToken: st.request }, function (s) {
            s.qty = {}; s.each = {}; s.otherType = s.otherAmount = '';
            s.request = token();
            s.done = 'Payment recorded.';
        });
    });

    modal.addEventListener('click', function (e) {
        if (e.target === modal) { close(); return; }
        var b = e.target.closest('button'), d = b ? b.dataset : {};
        if (d.close !== undefined) close();
        else if (d.choose) choose(Number(d.choose), d.persona);
        else if (d.step) {
            var i = d.type;
            st.qty[i] = Math.min(20, Math.max(0, (st.qty[i] || 0) + Number(d.step)));
            st.done = '';
            draw();
            var again = body.querySelector('[data-type="' + i + '"][data-step="' + d.step + '"]');
            (again.disabled ? body.querySelector('[data-type="' + i + '"][data-step="1"]') : again).focus();
        } else if (d.void) {
            act('void', 'void_payment', { PaymentIds: d.void, Restore: d.restore }, function (s) { s.done = d.restore ? 'Payment restored.' : 'Payment voided.'; });
        }
    });
    modal.addEventListener('input', function (e) {
        var d = e.target.dataset;
        if (e.target.id === 'ev-pay-q') { search(e.target.value.trim()); return; }
        if (e.target.id === 'ev-pay-method') method = e.target.value;
        else if (d.each) st.each[d.each] = e.target.value;
        else if (d.field) st[d.field] = e.target.value;
        drawSave();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('ev-modal-open')) close();
    });
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-pay]');
        if (b) open(Number(b.dataset.pay), b.dataset.persona, b);
    });
})();
