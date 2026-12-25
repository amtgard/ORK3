/*
 * Gate Mode (Event_gate.tpl). Several devices work the same gate, so the server is the only
 * record: every action goes to it, and every device asks every few seconds what changed.
 * Nothing is shown as done until the server has said so.
 */
(function () {
    'use strict';
    var C = window.GateConfig;
    if (!C) return;
    var POLL_MS = 4000;
    // Waivers, bans and names change without the version changing; ask for all of it now and then.
    var FULL_EVERY = 15;
    var METHODS = [['cash', 'Cash'], ['card', 'Card'], ['online', 'Online'], ['other', 'Other']];

    var people = [], payments = [], version = '', polls = 0, seq = 0, shown = 0, timer = null, stopped = false;
    var tab = 'arrivals', filter = 'due', others = [], othersFor = '', searchTimer = null;
    var card = null;       // the open arrival card: the person, and what is being entered for them
    var lastMethod = 'online';
    var knownNew = null;   // newcomers already announced on this device
    var link = null;       // the registration code on screen

    var MONARCHY = 'Contact a member of the monarchy immediately';

    function $(id) { return document.getElementById(id); }
    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function money(n) { return '$' + Number(n).toFixed(2); }
    function find(id) { return people.filter(function (p) { return p.MundaneId === id; })[0]; }
    function token() {
        var b = new Uint8Array(16);
        crypto.getRandomValues(b);
        return Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
    }
    function tag(kind, text) { return '<span class="gt-tag ' + kind + '">' + esc(text) + '</span>'; }

    // ---- Talking to the server ----------------------------------------------

    function send(action, data) {
        var body = new URLSearchParams();
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
        var abort = window.AbortController ? new AbortController() : null;
        var limit = setTimeout(function () { if (abort) abort.abort(); }, 15000);
        return fetch(C.uir + 'EventGateAjax/' + action + '/' + C.path, {
            method: 'POST', body: body, credentials: 'same-origin', signal: abort ? abort.signal : undefined
        }).then(function (r) { return r.json(); }).then(function (r) {
            clearTimeout(limit);
            return r;
        }, function () {
            clearTimeout(limit);
            return { status: -1, error: 'No connection. Nothing was confirmed; try again.' };
        });
    }

    function sync(state, text) {
        var el = $('gt-sync');
        el.className = 'rp-scope-chip gt-sync ' + state;
        el.textContent = text;
    }

    function poll(full) {
        clearTimeout(timer);
        if (stopped) return Promise.resolve();
        var mine = ++seq;
        if (++polls % FULL_EVERY === 0) full = true;
        return send('state', { Version: full ? '' : version }).then(function (r) {
            // An older answer must not undo what a newer one has shown.
            if (mine < shown) return;
            shown = mine;
            if (r.status === 5 || r.status === 3) {
                stopped = true;
                sync('is-off', 'Stopped');
                notice(r.status === 5 ? 'You have been signed out. Reload this page to sign in again.' : 'You may no longer take attendance for this event.');
                return;
            }
            if (r.status !== 0) {
                sync('is-off', 'No connection');
            } else {
                sync('is-live', 'Live');
                if (r.Changed) {
                    version = r.Version;
                    people = r.People;
                    payments = r.Payments;
                    if (r.OccurrenceStatus === 'cancelled') C.checkinOpen = false;
                    statusNotice(r.OccurrenceStatus);
                    refreshCard();
                    announceNew();
                    draw();
                }
            }
        }).then(function () {
            if (mine === seq && !stopped) timer = setTimeout(poll, POLL_MS);
        });
    }

    function notice(text) {
        $('gt-notice').textContent = text;
        $('gt-notice').hidden = !text;
        $('gt-hint').hidden = !!text;
        $('gt-context').classList.toggle('is-notice', !!text);
    }
    function statusNotice(status) {
        notice(status === 'cancelled' ? 'This event has been cancelled. Check-in is closed; payments can still be recorded or voided.'
            : !C.checkinOpen ? 'Check-in opens ' + C.checkinOpensLabel + '. You can already record payments.'
            : status === 'postponed' ? 'This event has been postponed.' : '');
    }

    // ---- The list -----------------------------------------------------------

    function tags(p) {
        var out = '';
        if (p.Banned) out += tag('bad', 'Banned');
        if (p.IsNew && !p.AttendanceId) out += tag('info', 'New player');
        if (!p.Waivered) out += tag('warn', 'No waiver');
        if (p.Tickets.length) out += tag('ok', 'Paid' + (p.Rsvp ? '' : ', no RSVP'));
        if (p.AttendanceId) out += tag('info', 'Here');
        else if (p.Rsvp === 'interested') out += tag('', 'Interested');
        return out;
    }

    function row(p, right) {
        return '<button type="button" class="gt-row' + (card && card.id === p.MundaneId ? ' is-open' : '') + (p.Banned ? ' is-banned' : '') + '" data-open="' + p.MundaneId + '">'
            + '<span class="gt-who"><b>' + esc(p.Persona) + '</b><small>' + esc(p.Abbr) + '</small>' + (p.Banned ? '<small class="gt-monarchy"><i class="fas fa-ban"></i> ' + MONARCHY + '</small>' : '') + '</span>'
            + '<span class="gt-tags">' + right + '</span></button>';
    }

    function draw() {
        var here = people.filter(function (p) { return p.AttendanceId; });
        var due = people.filter(function (p) { return !p.AttendanceId && (p.Rsvp === 'going' || p.Tickets.length || p.IsNew); });
        var live = payments.filter(function (p) { return !p.Voided; });
        var taken = live.reduce(function (n, p) { return n + p.Amount; }, 0);
        $('gt-n-here').textContent = here.length;
        $('gt-n-due').textContent = due.length;
        $('gt-n-paid').textContent = money(taken);

        $('gt-arrivals').hidden = tab !== 'arrivals';
        $('gt-payments').hidden = tab !== 'payments';
        document.querySelectorAll('.gt-tabs [role="tab"]').forEach(function (b) { b.setAttribute('aria-selected', String(b.dataset.tab === tab)); });
        document.querySelectorAll('#gt-filters button').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.filter === filter)); b.classList.toggle('active', b.dataset.filter === filter); });

        var q = $('gt-q').value.trim().toLowerCase();
        $('gt-filters').hidden = q !== '';
        var list = people.filter(function (p) {
            // The server also matches names that are not shown here.
            if (q) return (p.Persona + ' ' + p.Park + ' ' + p.Abbr).toLowerCase().indexOf(q) >= 0 || (othersFor === q && matched(p.MundaneId));
            return filter === 'all' || (filter === 'here' ? p.AttendanceId : !p.AttendanceId);
        });
        // Someone who has just registered is standing at the gate now.
        list.sort(function (a, b) { return (b.IsNew && !b.AttendanceId ? 1 : 0) - (a.IsNew && !a.AttendanceId ? 1 : 0); });
        $('gt-rows').innerHTML = list.map(function (p) { return row(p, tags(p)); }).join('')
            || (q ? '' : '<div class="gt-empty">' + (filter === 'here' ? 'Nobody has checked in yet.' : 'Nobody left to arrive. Search above to add someone who has not RSVP\'d.') + '</div>');

        var extra = q.length < 2 ? '' : others.map(function (g) {
            var rows = g.Players.filter(function (o) { return !find(o.MundaneId); }).map(function (o) {
                return row(o, (o.Banned ? tag('bad', 'Banned') : '') + (o.Active ? '' : tag('', 'Inactive')));
            }).join('');
            return rows && '<div class="gt-sub">' + esc(g.Label) + ' <span>not on this event\'s list</span></div>' + rows;
        }).join('');
        $('gt-others').innerHTML = extra || (q.length < 2 ? '' : '<div class="gt-empty">' + (othersFor === q ? 'No other players match.' : 'Searching…') + '</div>');
        if (tab === 'payments') drawPayments(live);
    }

    function matched(id) { return others.some(function (g) { return g.Players.some(function (o) { return o.MundaneId === id; }); }); }

    function search() {
        clearTimeout(searchTimer);
        var q = $('gt-q').value.trim();
        draw();
        if (q.length < 2) return;
        searchTimer = setTimeout(function () {
            send('search', { Query: q }).then(function (r) {
                if ($('gt-q').value.trim() !== q) return;
                if (r.status !== 0) { sync('is-off', 'No connection'); return; }
                others = r.Groups;
                othersFor = q.toLowerCase();
                draw();
            });
        }, 250);
    }

    // ---- The arrival card ---------------------------------------------------

    function open(id) {
        card = { id: id, p: find(id) || null, pays: [], qty: {}, amount: {}, otherType: '', otherAmount: '', method: lastMethod,
            classId: 0, credits: 1, error: '', busy: '', confirm: false, request: token() };
        drawCard();
        draw();
        loadCard();
    }

    function loadCard() {
        var c = card;
        return send('card', { MundaneId: c.id }).then(function (r) {
            if (card !== c) return;
            if (r.status !== 0) {
                c.error = r.error;
            } else {
                c.p = r.Person;
                c.pays = r.Payments;
                if (!c.classId) {
                    var color = C.classes.filter(function (k) { return k.name === 'Color'; })[0];
                    c.classId = r.Person.LastClassId || (r.Person.IsNew && color ? color.id : 0);
                }
            }
            drawCard();
        });
    }

    function refreshCard() {
        if (!card) return;
        var p = find(card.id);
        if (p) card.p = p;
        else if (card.p) card.p = Object.assign({}, card.p, { AttendanceId: 0, Tickets: [], Rsvp: '' });
        card.pays = payments.filter(function (x) { return x.MundaneId === card.id; });
        drawCard();
    }

    function close() {
        card = null;
        drawCard();
        draw();
    }

    function chosen() {
        var out = [];
        C.ticketTypes.forEach(function (t, i) {
            for (var n = 0; n < (card.qty[i] || 0); n++) out.push({ Type: t.Type, Amount: card.amount[i] !== undefined ? card.amount[i] : t.Cost });
        });
        if (card.otherType.trim() || String(card.otherAmount).trim()) out.push({ Type: card.otherType.trim(), Amount: card.otherAmount });
        return out;
    }

    function fact(kind, icon, html) { return '<li class="' + kind + '"><i class="fas fa-' + icon + '"></i><span>' + html + '</span></li>'; }

    function drawCard() {
        var el = $('gt-card');
        el.hidden = !card;
        if (!card) { el.innerHTML = ''; return; }
        // Redrawing would take the keyboard away mid-word; it is redrawn when the field is left.
        if (el.contains(document.activeElement) && /^(INPUT|SELECT)$/.test(document.activeElement.tagName)) { card.stale = true; return; }
        card.stale = false;
        var p = card.p, x = '<button type="button" data-do="close" aria-label="Close">&times;</button>';
        if (!p) {
            el.innerHTML = '<div class="gt-band here">' + (card.error ? 'Could not load' : 'Loading…') + x + '</div>'
                + (card.error ? '<div class="gt-in"><p class="gt-err">' + esc(card.error) + '</p></div>' : '');
            return;
        }
        var unpaid = C.ticketTypes.length && !p.Tickets.length;
        var band = p.Banned ? ['bad', p.AttendanceId ? 'Banned, and checked in' : 'Stop: banned'] : p.AttendanceId ? ['here', 'Already here'] : p.IsLegend ? ['bad', 'Legend: cannot be checked in']
            : !p.Waivered || unpaid ? ['warn', 'Check: ' + [p.Waivered ? '' : 'waiver', unpaid ? 'payment' : ''].filter(Boolean).join(' and ')]
            : ['ok', 'Good to go'];
        var h = '<div class="gt-band ' + band[0] + '">' + esc(band[1]) + x + '</div><div class="gt-in"><div class="gt-id">'
            + (p.Image ? '<img src="' + esc(p.Image) + '" alt="">' : '')
            + '<div><h2>' + esc(p.Persona) + '</h2><p>' + esc([p.Park, p.Kingdom].filter(Boolean).join(', ')) + '</p></div></div>'
            + (p.Banned ? '<p class="gt-err gt-alert" role="alert"><i class="fas fa-ban"></i> <b>' + MONARCHY + '.</b> This player is banned'
                + (p.BannedUntil ? ' until ' + esc(p.BannedUntil) : '') + '. Do not let them in without the monarchy\'s say.</p>' : '')
            + '<ul class="gt-facts">';
        if (p.AttendanceId) h += fact('ok', 'door-open', 'Checked in ' + esc(p.ArrivedLabel) + ' as ' + esc(p.ClassName) + ', ' + p.Credits + (p.Credits === 1 ? ' credit' : ' credits') + (p.ArrivedBy ? ' (' + esc(p.ArrivedBy) + ')' : ''));
        h += p.Waivered ? fact('ok', 'check-circle', 'Waiver on file') : fact('warn', 'exclamation-triangle', 'No waiver on file. Follow your event\'s waiver policy.');
        h += p.Rsvp === 'going' ? fact('ok', 'check-circle', 'RSVP: going') : p.Rsvp ? fact('', 'star', 'RSVP: interested') : fact('', 'minus', 'No RSVP');
        if (p.IsNew) h += fact('', 'user-plus', 'Registered at this gate');
        if (p.Active === false && !p.AttendanceId) h += fact('', 'moon', 'Inactive. Checking in makes them active again.');
        h += '</ul>';
        if (card.error) h += '<p class="gt-err" role="alert">' + esc(card.error) + '</p>';
        if (!p.IsLegend) h += paySection(p) + checkinSection(p);
        el.innerHTML = h + '</div>';
    }

    function paySection(p) {
        var h = '<div class="gt-sec"><h3>Payment</h3>';
        card.pays.forEach(function (x) {
            if (x.Voided) return;
            h += '<div class="gt-paid"><i class="fas fa-check-circle" style="color:#38a169"></i><span>' + esc(x.Type) + ', ' + money(x.Amount) + ' ' + esc(x.Method)
                + '</span><button type="button" class="gt-link" data-void="' + x.PaymentId + '"' + (card.busy ? ' disabled' : '') + '>Void</button></div>';
        });
        h += '<div class="gt-tickets">';
        C.ticketTypes.forEach(function (t, i) {
            var n = card.qty[i] || 0;
            h += '<div class="gt-tk' + (n ? ' is-on' : '') + '"><button type="button" data-add="' + i + '"><span>' + esc(t.Type) + '</span><span>' + (n ? '× ' + n : money(t.Cost)) + '</span></button>'
                + (n ? '<input type="number" inputmode="decimal" min="0" step="0.01" data-amount="' + i + '" aria-label="Amount for ' + esc(t.Type) + '" value="' + esc(card.amount[i] !== undefined ? card.amount[i] : t.Cost.toFixed(2)) + '">' : '<span></span>') + '</div>';
        });
        h += '</div><div class="gt-other"><input type="text" maxlength="100" data-field="otherType" placeholder="Something else" aria-label="Something else" value="' + esc(card.otherType) + '">'
            + '<input type="number" inputmode="decimal" min="0" step="0.01" data-field="otherAmount" placeholder="0.00" aria-label="Amount" value="' + esc(card.otherAmount) + '"></div>';
        h += '<div class="gt-pick">' + METHODS.map(function (m) {
            return '<button type="button" data-method="' + m[0] + '" aria-pressed="' + (card.method === m[0]) + '">' + m[1] + '</button>';
        }).join('') + '</div>';
        return h + '<button type="button" class="gt-wide' + (chosen().length ? ' gt-go' : '') + '" data-do="pay"' + (card.busy || !chosen().length ? ' disabled' : '') + '>' + payLabel() + '</button></div>';
    }

    function payLabel() {
        if (card.busy === 'pay') return 'Recording…';
        var sum = chosen().reduce(function (n, t) { return n + (parseFloat(t.Amount) || 0); }, 0);
        return chosen().length ? 'Record ' + money(sum) + ' paid' : 'Choose what they paid for';
    }

    function checkinSection(p) {
        if (p.AttendanceId) {
            return '<div class="gt-sec gt-act"><button type="button" class="gt-wide" data-do="undo"' + (card.busy ? ' disabled' : '') + '>Undo check-in</button></div>';
        }
        if (!C.checkinOpen) return '<div class="gt-act"></div>';
        var label = card.busy === 'checkin' ? 'Checking in…' : card.confirm ? 'Banned. Tap again if the monarchy agreed' : 'Check in';
        return '<div class="gt-sec gt-act"><div class="gt-line"><label>Class<select data-field="classId"><option value="0">Choose a class</option>'
            + C.classes.map(function (k) { return '<option value="' + k.id + '"' + (k.id === Number(card.classId) ? ' selected' : '') + '>' + esc(k.name) + '</option>'; }).join('')
            + '</select></label><label>Credits<input type="number" inputmode="decimal" min="0.25" max="10" step="0.25" data-field="credits" value="' + esc(card.credits) + '"></label></div>'
            + '<button type="button" class="gt-wide ' + (p.Banned ? 'gt-stop' : 'gt-go') + '" data-do="checkin"' + (card.busy ? ' disabled' : '') + '>' + label + '</button></div>';
    }

    // Every action: one at a time, say what went wrong on the card, then ask for the new state.
    function act(name, action, data, done) {
        var c = card;
        if (c) {
            if (c.busy) return;
            c.busy = name;
            c.error = '';
            if (document.activeElement) document.activeElement.blur();
            drawCard();
        }
        send(action, data).then(function (r) {
            if (c) c.busy = '';
            if (r.status !== 0) {
                if (c && card === c) c.error = r.error;
                else toast(r.error);
            } else {
                done(r, c);
            }
            if (card === c) drawCard();
            return poll(true);
        });
    }

    function checkIn() {
        var c = card, p = c.p;
        if (!Number(c.classId)) { c.error = 'Choose a class.'; drawCard(); return; }
        if (p.Banned && !c.confirm) { c.confirm = true; drawCard(); return; }
        act('checkin', 'checkin', { MundaneId: c.id, ClassId: c.classId, Credits: c.credits, ConfirmBanned: c.confirm ? 1 : '' }, function (r) {
            toast(p.Persona + ' is checked in', function () { undoCheckIn(r.AttendanceId, p.Persona); });
            if (card === c) { close(); clearSearch(); }
        });
    }

    function undoCheckIn(attendanceId, persona) {
        act('undo', 'undo_checkin', { AttendanceId: attendanceId }, function () { toast('Check-in undone for ' + persona); });
    }

    function pay() {
        var c = card, persona = c.p.Persona;
        act('pay', 'pay', { MundaneId: c.id, Tickets: JSON.stringify(chosen()), Method: c.method, RequestToken: c.request }, function (r) {
            lastMethod = c.method;
            c.qty = {}; c.amount = {}; c.otherType = ''; c.otherAmount = '';
            c.request = token();
            toast('Payment recorded for ' + persona, function () { voidPayment(r.PaymentIds, false); });
        });
    }

    function voidPayment(ids, restore) {
        act('void', 'void_payment', { PaymentIds: ids.join(','), Restore: restore ? 1 : '' }, function () {
            toast(restore ? 'Payment restored' : 'Payment voided', function () { voidPayment(ids, !restore); });
        });
    }

    // ---- Payments -----------------------------------------------------------

    function totals(live, key) {
        var sums = {};
        live.forEach(function (p) {
            sums[p[key]] = sums[p[key]] || { n: 0, sum: 0 };
            sums[p[key]].n++;
            sums[p[key]].sum += p.Amount;
        });
        return Object.keys(sums).map(function (k) { return '<div><small>' + esc(k) + ' × ' + sums[k].n + '</small><b>' + money(sums[k].sum) + '</b></div>'; }).join('');
    }

    function drawPayments(live) {
        $('gt-payments').innerHTML = !payments.length ? '<div class="gt-empty">No payments recorded yet. Open someone\'s card to record one.</div>'
            : (!live.length ? '' : '<div class="gt-sub">By ticket</div><div class="gt-totals">' + totals(live, 'Type') + '</div>'
            + '<div class="gt-sub">By method</div><div class="gt-totals">' + totals(live, 'Method') + '</div>')
            + '<button type="button" data-do="csv"><i class="fas fa-download"></i> Download the log (CSV)</button><div class="gt-sub">Log</div>'
            + payments.map(function (p) {
                return '<div class="gt-pay-row"><div class="' + (p.Voided ? 'gt-void' : '') + '"><b>' + esc(p.Persona) + '</b> ' + esc(p.Type) + '<small>' + esc(p.Method) + ', ' + esc(p.AtLabel) + ', by ' + esc(p.By)
                    + (p.Voided ? '. Voided by ' + esc(p.VoidedBy) : '') + '</small></div><span class="gt-amt' + (p.Voided ? ' gt-void' : '') + '">' + money(p.Amount) + '</span>'
                    + (p.Voided ? '<button type="button" class="gt-link" data-restore="' + p.PaymentId + '">Restore</button>' : '<button type="button" class="gt-link" data-void="' + p.PaymentId + '">Void</button>') + '</div>';
            }).join('');
    }

    function downloadCsv() {
        function cell(v) {
            v = String(v);
            // A name that starts like a formula must not run as one in a spreadsheet.
            if (/^[=+\-@\t\r]/.test(v)) v = "'" + v;
            return '"' + v.replace(/"/g, '""') + '"';
        }
        var rows = [['Player', 'Paid for', 'Amount', 'Method', 'Recorded', 'Recorded by', 'Voided by']].concat(payments.map(function (p) {
            return [p.Persona, p.Type, p.Amount.toFixed(2), p.Method, p.AtLabel, p.By, p.Voided ? p.VoidedBy || 'yes' : ''];
        }));
        var a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['\ufeff' + rows.map(function (r) { return r.map(cell).join(','); }).join('\r\n')], { type: 'text/csv' }));
        a.download = C.eventDate + '-payments.csv';
        a.click();
        URL.revokeObjectURL(a.href);
    }

    // ---- Newcomers ----------------------------------------------------------

    function announceNew() {
        var fresh = people.filter(function (p) { return p.IsNew; });
        if (knownNew) {
            fresh.filter(function (p) { return !knownNew[p.MundaneId]; }).forEach(function (p) {
                if (link) closeModal();
                toast(p.Persona + ' has just registered', function () { open(p.MundaneId); }, 'Open');
            });
        }
        knownNew = {};
        fresh.forEach(function (p) { knownNew[p.MundaneId] = true; });
    }

    function newcomer(parkId, error) {
        var m = $('gt-modal'), h = '<div class="gt-dialog"><h2 id="gt-modal-title">New player</h2>';
        clearInterval(link && link.timer);
        link = null;
        if (C.ended || !C.parks.length) {
            h += '<p>' + (C.ended ? 'This event has ended.' : 'This event has no kingdom or park for a new player to join, so an account cannot be made here.') + '</p>';
        } else {
            h += '<p>They scan a code with their own phone and make their ORK account. When they finish, they appear here for you to check in.</p>'
                + (error ? '<p class="gt-err">' + esc(error) + '</p>' : '')
                + '<label>Park they are joining<select id="gt-park">' + C.parks.map(function (k) {
                    return '<option value="' + k.ParkId + '"' + (k.ParkId === parkId ? ' selected' : '') + '>' + esc(k.Name) + '</option>';
                }).join('') + '</select></label><button type="button" class="gt-go" data-do="code">Show the code</button>';
        }
        m.innerHTML = h + '<button type="button" data-do="modal-close">Close</button></div>';
        m.hidden = false;
        (m.querySelector('.gt-go') || m.querySelector('button')).focus();
    }

    function showCode() {
        var parkId = Number($('gt-park').value), button = $('gt-modal').querySelector('[data-do="code"]');
        button.disabled = true;
        send('newcomer', { ParkId: parkId }).then(function (r) {
            if ($('gt-modal').hidden) return;
            if (r.status !== 0) { newcomer(parkId, r.error); return; }
            var url = C.uir + 'SelfReg/form/' + r.LinkToken, until = Date.now() + r.SecondsRemaining * 1000;
            $('gt-modal').innerHTML = '<div class="gt-dialog"><h2 id="gt-modal-title">Scan to register</h2><div class="gt-qr" id="gt-qr"></div>'
                + '<p>One person per code. <span id="gt-left"></span></p>'
                + '<button type="button" data-do="copy">Copy the link instead</button><button type="button" data-do="again">Another new player</button><button type="button" data-do="modal-close">Close</button></div>';
            if (window.QRCode) new window.QRCode($('gt-qr'), { text: url, width: 220, height: 220, correctLevel: window.QRCode.CorrectLevel.M });
            else $('gt-qr').innerHTML = '<span style="color:#1a202c;overflow-wrap:anywhere">' + esc(url) + '</span>';
            link = { url: url, parkId: parkId, timer: setInterval(left, 1000) };
            function left() {
                var s = Math.max(0, Math.round((until - Date.now()) / 1000));
                if (!$('gt-left')) return;
                $('gt-left').textContent = s ? 'It works for ' + Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2) + '.' : 'This code has expired.';
                if (!s) { clearInterval(link.timer); $('gt-qr').style.opacity = '.15'; }
            }
            left();
        });
    }

    function closeModal() {
        clearInterval(link && link.timer);
        link = null;
        $('gt-modal').hidden = true;
        $('gt-modal').innerHTML = '';
    }

    // ---- Page ---------------------------------------------------------------

    var toastTimer = null, toastDo = null;
    function toast(text, run, label) {
        clearTimeout(toastTimer);
        toastDo = run || null;
        $('gt-toast').innerHTML = '<span>' + esc(text) + '</span>' + (run ? '<button type="button" data-do="toast">' + (label || 'Undo') + '</button>' : '');
        $('gt-toast').hidden = false;
        toastTimer = setTimeout(function () { $('gt-toast').hidden = true; }, run ? 10000 : 4000);
    }

    function clearSearch() {
        $('gt-q').value = '';
        others = [];
        draw();
        // On a touch screen this would only bring the keyboard up over the list.
        if (window.matchMedia('(hover: hover)').matches) $('gt-q').focus();
    }

    $('gt').addEventListener('click', function (e) {
        if (e.target === $('gt-modal')) { closeModal(); return; }
        var b = e.target.closest('button');
        if (!b || b.disabled) return;
        var d = b.dataset;
        if (d.tab) { tab = d.tab; draw(); }
        else if (d.filter) { filter = d.filter; draw(); }
        else if (d.open) open(Number(d.open));
        else if (d.void) voidPayment([Number(d.void)], false);
        else if (d.restore) voidPayment([Number(d.restore)], true);
        else if (d.method) { card.method = d.method; card.request = token(); drawCard(); }
        else if (d.add) {
            // Tapping again adds another; past five it goes back to none.
            card.qty[d.add] = ((card.qty[d.add] || 0) + 1) % 6;
            card.request = token();
            drawCard();
        }
        else if (b.id === 'gt-newcomer') newcomer(0);
        else if (d.do === 'close') close();
        else if (d.do === 'pay') pay();
        else if (d.do === 'checkin') checkIn();
        else if (d.do === 'undo') undoCheckIn(card.p.AttendanceId, card.p.Persona);
        else if (d.do === 'csv') downloadCsv();
        else if (d.do === 'code') showCode();
        else if (d.do === 'again') newcomer(link ? link.parkId : 0);
        else if (d.do === 'modal-close') closeModal();
        else if (d.do === 'copy') navigator.clipboard.writeText(link.url).then(function () { toast('Link copied'); }, function () { toast(link.url); });
        else if (d.do === 'toast') { $('gt-toast').hidden = true; if (toastDo) toastDo(); }
    });
    $('gt-card').addEventListener('input', function (e) {
        var d = e.target.dataset;
        // The request's name stands for exactly these tickets: the same ones sent again are
        // recorded once, and changed ones are a new request.
        card.request = token();
        if (d.amount) card.amount[d.amount] = e.target.value;
        else if (d.field) card[d.field] = e.target.value;
        // The button follows what is typed without redrawing the field being typed in.
        var b = $('gt-card').querySelector('[data-do="pay"]');
        if (b && !card.busy) {
            b.disabled = !chosen().length;
            b.classList.toggle('gt-go', !b.disabled);
            b.textContent = payLabel();
        }
    });
    $('gt-card').addEventListener('focusout', function () {
        // After the click that took the focus away has landed on the button it was aimed at.
        setTimeout(function () { if (card && card.stale) drawCard(); }, 300);
    });
    $('gt-q').addEventListener('input', search);
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (!$('gt-modal').hidden) closeModal();
        else if (card) close();
    });
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) { clearTimeout(timer); seq++; } else poll(true);
    });

    $('gt-card').hidden = true;
    statusNotice('');
    poll(true);
})();
