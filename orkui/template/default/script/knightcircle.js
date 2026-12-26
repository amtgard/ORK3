/* Circle of Knights Manager: Roster, Candidates, Settings.
 * Reads only window.KC_CFG (set by KnightCircle_index.tpl):
 *   {kingdomId, kingdomName, userId, tab, access{CanManage,CanAppoint,...}, config, orders[{id,short,name}],
 *    stages, boardStages, transitions, urls{ajax, playersearch, player, kingdom}}
 * Vanilla JS (DataTables via jQuery for the roster table only). No native alert/confirm/prompt.
 * Never inject server/user text with innerHTML unless it went through esc().
 */
(function () {
    'use strict';
    var C = window.KC_CFG;
    if (!C) { return; }

    var CAN_MANAGE = !!(C.access && C.access.CanManage);
    var CAN_APPOINT = !!(C.access && C.access.CanAppoint);
    /* May add deputies and remove deputy rows (monarchy, ORK admin or the GMoK). Anyone who may appoint may also deputize. */
    var CAN_DEPUTIZE = CAN_APPOINT || !!(C.access && C.access.CanDeputize);
    var STAGE_LABEL = {
        watchlist: 'Watchlist', masterhood: 'Masterhood', discussion: 'Under Discussion', voting: 'Voting',
        elect: 'Knight-Elect', knighted: 'Knighted', holding: 'Holding', dismissed: 'Dismissed'
    };
    var STAGE_HELP = {
        watchlist: 'Players being kept an eye on.',
        masterhood: 'Players who hold a Master of a ladder that leads to this knighthood.',
        discussion: 'The Circle is talking about them.',
        voting: 'A vote of the Circle is under way.',
        elect: 'Chosen, awaiting the knighting.',
        knighted: 'The knighthood has been granted. This happens by itself when the award is entered.',
        holding: 'Set aside for now, not rejected.',
        dismissed: 'Taken off the board. Kept on record, and not suggested again.'
    };
    var PATH = ['watchlist', 'masterhood', 'discussion', 'voting', 'elect', 'knighted'];
    var ORDER_BY_ID = {};
    (C.orders || []).forEach(function (o) { ORDER_BY_ID[o.id] = o; });

    /* ── helpers ─────────────────────────────────────────── */
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function $(id) { return document.getElementById(id); }
    function el(tag, cls, html) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (html != null) { e.innerHTML = html; }
        return e;
    }
    function pick(o, keys, def) {
        if (!o) { return def; }
        for (var i = 0; i < keys.length; i++) {
            if (o[keys[i]] !== undefined && o[keys[i]] !== null) { return o[keys[i]]; }
        }
        return def;
    }
    function orderShort(id) { var o = ORDER_BY_ID[id]; return o ? o.short : ''; }
    function orderChip(id) {
        var o = ORDER_BY_ID[id];
        if (!o) { return '<span class="kc-ochip kc-o-none">Order not set</span>'; }
        return '<span class="kc-ochip kc-o-' + esc(o.short.toLowerCase()) + '" data-tip="' + esc(o.name) + '">' + esc(o.short) + '</span>';
    }
    /** The profile's coloured belts, one per knighthood the player already holds. */
    function belts(p) {
        var imgs = (p.KnightOrders || []).map(function (id) {
            var o = ORDER_BY_ID[id];
            return o ? '<img class="kc-belt" draggable="false" src="' + esc(C.urls.images + 'belt-' + o.short.toLowerCase() + '.png') + '" alt="' + esc(o.name) + '" data-tip="' + esc(o.name) + '">' : '';
        }).join('');
        return imgs && ' <span class="kc-belts">' + imgs + '</span>';
    }
    function playerLink(id, name) {
        return '<a class="kc-link" href="' + esc(C.urls.player + id) + '">' + esc(name || ('Player ' + id)) + '</a>';
    }
    /** Floating UI mounts inside #kc-root so it inherits the --kc-* tokens (light and dark). */
    function mountPoint() { return document.getElementById('kc-root') || document.body; }
    function dateOnly(d) { return d ? String(d).slice(0, 10) : ''; }
    /** YYYY-MM-DD (or ''): the sortable form. Sorting and the CSV use this. */
    function isoDay(d) {
        var day = dateOnly(d);
        return day === '0000-00-00' ? '' : day;
    }
    /** What people read: "Mar 5, 2024". Built from the date parts so no time zone can shift the day. */
    function niceDate(d) {
        var day = isoDay(d);
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day);
        if (!m) { return day; }
        var dt = new Date(+m[1], +m[2] - 1, +m[3]);
        if (isNaN(dt.getTime())) { return day; }
        return dt.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
    }
    /** Eligibility reasons as sentences: each ends with one full stop, joined by a space. */
    function reasonsText(list) {
        return (list || []).map(function (r) { return String(r || '').trim(); }).filter(Boolean)
            .map(function (r) { return /[.!?]$/.test(r) ? r : r + '.'; }).join(' ');
    }
    /** Help text a screen reader can reach; the visible tip is the data-tip on the same element. */
    function srText(s) { return '<span class="kc-sr">' + esc(s) + '</span>'; }
    /** Makes a data-tip element reachable by keyboard and by tapping (focus shows the tip). */
    function helpTarget(node, tip) {
        node.setAttribute('data-tip', tip);
        node.classList.add('kc-help');
        node.tabIndex = 0;
        node.insertAdjacentHTML('beforeend', srText(tip));
        return node;
    }

    /* ── focus handling shared by the side panel and the modals ── */
    var FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
    function focusables(box) {
        return [].filter.call(box.querySelectorAll(FOCUSABLE), function (n) {
            return !n.hidden && (n.offsetWidth || n.offsetHeight || n.getClientRects().length);
        });
    }
    function trapTab(box, e) {
        var f = focusables(box);
        if (!f.length) { e.preventDefault(); box.focus(); return; }
        var first = f[0], last = f[f.length - 1];
        if (!box.contains(document.activeElement)) { e.preventDefault(); first.focus(); return; }
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
    function restoreFocus(node, fallbackSel) {
        var target = node && node.isConnected ? node : (fallbackSel ? document.querySelector(fallbackSel) : null);
        if (target && typeof target.focus === 'function') { try { target.focus(); } catch (x) { /* ignore */ } }
    }
    var uid = 0;
    function nextId(prefix) { uid += 1; return prefix + uid; }

    var toastTimer = null;
    function toast(msg, isErr) {
        var t = $('kc-toast');
        t.textContent = msg;
        t.className = 'kc-toast' + (isErr ? ' is-error' : '');
        t.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { t.hidden = true; }, isErr ? 6000 : 3000);
    }

    /* GET/POST against KnightCircleAjax. Resolves {status:0,...} or rejects with Error(message). */
    function api(action, params, post) {
        var url = C.urls.ajax + action + '/' + C.kingdomId;
        var opts = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
        var qs = new URLSearchParams();
        Object.keys(params || {}).forEach(function (k) { if (params[k] !== undefined && params[k] !== null) { qs.append(k, params[k]); } });
        if (post) {
            opts.method = 'POST';
            qs.append('KingdomId', C.kingdomId);
            opts.body = qs;
        } else {
            url += (url.indexOf('&') > -1 ? '&' : '&') + qs.toString();
        }
        return fetch(url, opts).then(function (r) { return r.json(); }).then(function (j) {
            if (!j || j.status !== 0) {
                var e = new Error((j && j.error) || 'Something went wrong.');
                e.status = j && j.status;
                throw e;
            }
            return j;
        }, function () { throw new Error('Could not reach the server. Check your connection and try again.'); });
    }

    /* ── in-page modal ───────────────────────────────────── */
    var modalEl = null, modalReturn = null;
    function closeModal() {
        if (!modalEl) { return; }
        modalEl.remove();
        modalEl = null;
        var back = modalReturn;
        modalReturn = null;
        restoreFocus(back);
    }
    /* opts: {title, body (node), okLabel, onOk(done(err)), cancelLabel, danger, returnTo (node focused on close)} */
    function openModal(opts) {
        var returnTo = modalEl ? modalReturn : document.activeElement;
        if (modalEl) { modalEl.remove(); modalEl = null; }
        modalReturn = opts.returnTo || returnTo;
        var ov = el('div', 'kc-modal-ov');
        var m = el('div', 'kc-modal');
        var tid = nextId('kc-modal-t');
        m.setAttribute('role', opts.danger ? 'alertdialog' : 'dialog');
        m.setAttribute('aria-modal', 'true');
        m.setAttribute('aria-labelledby', tid);
        m.tabIndex = -1;
        var title = el('h3', 'kc-modal-title', esc(opts.title));
        title.id = tid;
        m.appendChild(title);
        var body = el('div', 'kc-modal-body');
        body.appendChild(opts.body);
        m.appendChild(body);
        var err = el('div', 'kc-modal-err');
        err.hidden = true;
        m.appendChild(err);
        var foot = el('div', 'kc-modal-foot');
        var cancel = el('button', 'kc-btn', esc(opts.cancelLabel || 'Cancel'));
        cancel.type = 'button';
        cancel.addEventListener('click', closeModal);
        foot.appendChild(cancel);
        if (opts.onOk) {
            var ok = el('button', 'kc-btn ' + (opts.danger ? 'kc-btn-danger' : 'kc-btn-primary'), esc(opts.okLabel || 'Save'));
            ok.type = 'button';
            ok.addEventListener('click', function () {
                ok.disabled = true;
                err.hidden = true;
                opts.onOk(function (message) {
                    ok.disabled = false;
                    if (message) { err.textContent = message; err.hidden = false; }
                });
            });
            foot.appendChild(ok);
        }
        m.appendChild(foot);
        ov.appendChild(m);
        ov.addEventListener('mousedown', function (e) { if (e.target === ov) { closeModal(); } });
        mountPoint().appendChild(ov);
        modalEl = ov;
        // A form starts in its first field; a confirmation starts on Cancel, so Enter never confirms by accident.
        var first = m.querySelector('.kc-modal-body input, .kc-modal-body select, .kc-modal-body textarea') || cancel;
        first.focus();
    }
    function panelOpen() { var p = $('kc-panel'); return p && !p.hidden; }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            if (menuEl) { closeMenu(true); return; }
            if (modalEl) { closeModal(); return; }
            if (panelOpen()) { closePanel(); }
            return;
        }
        if (e.key === 'Tab') {
            if (modalEl) { trapTab(modalEl.querySelector('.kc-modal'), e); }
            else if (panelOpen()) { trapTab($('kc-panel'), e); }
        }
    });

    /** In-page confirmation. opts: {title, html (escaped by the caller), okLabel, danger, onOk(done(err)), returnTo} */
    function confirmDialog(opts) {
        var body = el('div', 'kc-confirm', opts.html);
        openModal({ title: opts.title, body: body, okLabel: opts.okLabel, danger: opts.danger !== false, onOk: opts.onOk, cancelLabel: opts.onOk ? 'Cancel' : 'Close', returnTo: opts.returnTo });
    }

    /* ── player picker (fetch-driven; KingdomAjax/playersearch) ─ */
    function picker(onPick, placeholder) {
        var wrap = el('div', 'kc-pick');
        var input = el('input', 'kc-input');
        input.type = 'text';
        input.placeholder = placeholder || 'Search players in this kingdom...';
        input.autocomplete = 'off';
        var list = el('div', 'kc-pick-list');
        list.hidden = true;
        wrap.appendChild(input);
        wrap.appendChild(list);
        var timer = null, seq = 0;
        input.addEventListener('input', function () {
            clearTimeout(timer);
            var q = input.value.trim();
            if (q.length < 2) { list.hidden = true; return; }
            timer = setTimeout(function () {
                var my = ++seq;
                fetch(C.urls.playersearch + '&scope=own&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (my !== seq) { return; }
                        list.innerHTML = '';
                        if (!data || !data.length) { list.appendChild(el('div', 'kc-pick-empty', 'No players found')); list.hidden = false; return; }
                        data.slice(0, 12).forEach(function (p) {
                            var row = el('button', 'kc-pick-item', esc(p.Persona) + ' <span class="kc-dim">' + esc((p.KAbbr || '') + (p.PAbbr ? ':' + p.PAbbr : '')) + '</span>');
                            row.type = 'button';
                            row.addEventListener('click', function () {
                                list.hidden = true;
                                input.value = p.Persona;
                                onPick(p);
                            });
                            list.appendChild(row);
                        });
                        list.hidden = false;
                    })
                    .catch(function () { list.hidden = true; });
            }, 250);
        });
        input.addEventListener('input', function () { onPick(null); });
        return wrap;
    }

    /* ── tabs ────────────────────────────────────────────── */
    var loaded = {};
    function showTab(name, push) {
        document.querySelectorAll('.kc-tab').forEach(function (t) {
            var on = t.getAttribute('data-tab') === name;
            t.classList.toggle('is-active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
        });
        document.querySelectorAll('.kc-pane').forEach(function (p) {
            p.classList.toggle('is-active', p.getAttribute('data-pane') === name);
        });
        if (push) {
            try { history.replaceState(null, '', location.pathname + location.search.replace(/([?&])tab=[^&]*&?/, '$1').replace(/[?&]$/, '') + (location.search.indexOf('?') < 0 ? '?' : '&') + 'tab=' + name); } catch (e) { /* ignore */ }
        }
        if (!loaded[name]) {
            loaded[name] = true;
            if (name === 'roster') { loadRoster(); }
            if (name === 'pipeline') { loadBoard(); }
            if (name === 'settings') { renderConfig(); loadOfficers(); }
        }
    }
    document.querySelectorAll('.kc-tab').forEach(function (t) {
        t.addEventListener('click', function () { showTab(t.getAttribute('data-tab'), true); });
    });
    // Arrow keys, Home and End move between tabs and open the one reached.
    var tabList = document.querySelector('.kc-tabs');
    if (tabList) {
        tabList.addEventListener('keydown', function (e) {
            var tabs = [].slice.call(tabList.querySelectorAll('.kc-tab'));
            var i = tabs.indexOf(document.activeElement);
            if (i < 0) { return; }
            var n = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
            if (n === undefined) { return; }
            e.preventDefault();
            var t = tabs[(n + tabs.length) % tabs.length];
            t.focus();
            showTab(t.getAttribute('data-tab'), true);
        });
    }

    /* ═══════════════ ROSTER ═══════════════ */
    var R = { knights: [], summary: null, config: null, windowStart: '', order: 0, eligibleOnly: false, residentOnly: false, dt: null };

    function loadingMsg(msg, text) {
        msg.className = 'kc-msg kc-loading';
        msg.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> ' + esc(text);
        msg.hidden = false;
    }
    function loadRoster() {
        var msg = $('kc-roster-msg');
        loadingMsg(msg, 'Loading the roster...');
        api('roster', {}, false).then(function (j) {
            msg.hidden = true;
            R.knights = j.knights || [];
            R.summary = j.summary || null;
            R.config = j.config || C.config;
            R.windowStart = j.windowStart || '';
            renderRosterShell();
            renderRoster();
        }).catch(function (e) {
            msg.textContent = e.message;
            msg.className = 'kc-msg is-error';
            msg.hidden = false;
        });
    }

    function rulesSentence(c) {
        var unit = { count: 'sign-ins', days: 'days of attendance', weeks: 'weeks of attendance' }[c.signin_mode] || 'sign-ins';
        var where = c.signin_scope === 'anywhere' ? 'anywhere' : 'in this kingdom';
        var bits = ['at least ' + (+c.min_signins) + ' ' + unit + ' ' + where + ' in the last ' + (+c.window_months) + ' month' + (+c.window_months === 1 ? '' : 's')];
        if (c.online_mode === 'include') { bits[0] += ', online sign-ins counted'; }
        else if (c.online_mode === 'exclude') { bits[0] += ', online sign-ins not counted'; }
        else { bits[0] += ', online sign-ins counted as the kingdom does'; }
        if (+c.require_dues) { bits.push('paid dues' + (c.dues_scope === 'anywhere' ? ' anywhere' : ' in this kingdom')); }
        if (+c.require_waiver) { bits.push('a signed waiver'); }
        if (+c.require_residence) { bits.push('living in this kingdom'); }
        if (+c.min_knight_months) { bits.push('knighted at least ' + (+c.min_knight_months) + ' months'); }
        if (+c.use_kingdom_voting_rules) { bits.push('meeting the kingdom\'s own voting rules'); }
        return 'A knight is eligible with ' + bits.join('; ') + '.';
    }

    function renderRosterShell() {
        var c = R.config || C.config;
        var rules = $('kc-rules');
        rules.innerHTML = '<i class="fas fa-info-circle"></i> <span>' + esc(rulesSentence(c)) + '</span>'
            + (R.windowStart ? ' <span class="kc-dim">Window starts ' + esc(niceDate(R.windowStart)) + '.</span>' : '')
            + (c.caveat ? '<div class="kc-caveat">' + esc(c.caveat) + '</div>' : '');
        var pills = $('kc-order-pills');
        pills.innerHTML = '';
        var setOrder = function (id) { R.order = id; renderRosterShell(); renderRoster(); };
        pills.appendChild(pill('All', 0, R.order === 0, setOrder));
        (C.orders || []).forEach(function (o) {
            pills.appendChild(pill(o.short, o.id, R.order === o.id, setOrder, o));
        });
        pills.appendChild(orderSelect(R.order, setOrder));
    }
    /** Phone stand-in for the order pills (CSS shows one or the other). */
    function orderSelect(current, fn) {
        var s = el('select', 'kc-input kc-msel');
        s.setAttribute('aria-label', 'Order');
        s.innerHTML = '<option value="0">All orders</option>' + (C.orders || []).map(function (o) {
            return '<option value="' + o.id + '"' + (current === o.id ? ' selected' : '') + '>' + esc(o.name) + '</option>';
        }).join('');
        s.addEventListener('change', function () {
            var box = s.parentNode;
            fn(+s.value);
            var again = box && box.querySelector('.kc-msel');   // the bar re-renders; keep focus on the select
            if (again) { again.focus(); }
        });
        return s;
    }
    function pill(label, id, active, fn, order) {
        var b = el('button', 'kc-pill' + (active ? ' is-active' : '') + (order ? ' kc-o-' + order.short.toLowerCase() : ''), esc(label));
        b.type = 'button';
        if (order) { b.setAttribute('data-tip', order.name); }
        b.addEventListener('click', function () { fn(id); });
        return b;
    }

    function visibleKnights() {
        return R.knights.filter(function (k) {
            if (R.order && !(k.Orders || []).some(function (o) { return o.AwardId === R.order; })) { return false; }
            if (R.eligibleOnly && !k.Eligible) { return false; }
            if (R.residentOnly && !k.Resident) { return false; }
            return true;
        });
    }

    function renderRoster() {
        var list = visibleKnights();
        var elig = list.filter(function (k) { return k.Eligible; }).length;
        var res = list.filter(function (k) { return k.Resident; }).length;
        var tiles = $('kc-tiles');
        tiles.innerHTML = '';
        [['Knights', list.length, 'Knights shown below.'],
         ['Eligible', elig, 'Meet every rule above.'],
         ['Not eligible', list.length - elig, 'Missing at least one rule. The Status column says which.'],
         ['Residents', res, 'Live in this kingdom. The rest hold a knighthood elsewhere but signed in here.']
        ].forEach(function (t) {
            var d = el('div', 'kc-tile', '<div class="kc-tile-n">' + esc(t[1]) + '</div><div class="kc-tile-l">' + esc(t[0]) + '</div>');
            tiles.appendChild(helpTarget(d, t[2]));
        });
        if (R.summary && R.summary.ByOrder && !R.order) {
            (C.orders || []).forEach(function (o) {
                var b = R.summary.ByOrder[o.id];
                if (!b) { return; }
                var d = el('div', 'kc-tile kc-o-' + o.short.toLowerCase(), '<div class="kc-tile-n">' + esc(b.Count) + '</div><div class="kc-tile-l">' + esc(o.short) + ' <span class="kc-dim kc-tile-x">(' + esc(b.Eligible) + ' eligible)</span></div>');
                tiles.appendChild(helpTarget(d, o.name));
            });
        }
        // Cells that read differently from how they sort carry {d: display html, s: sort key}.
        var rows = list.map(function (k) {
            var orders = (k.Orders || []).map(function (o) { return orderChip(o.AwardId); }).join(' ');
            var sign = '<span class="kc-num">' + esc(k.SignIns) + '</span>';
            var dated = k.DuesUntil && k.DuesUntil.indexOf('9999') !== 0;
            var dues = {
                d: k.DuesPaid ? '<span class="kc-yes">Yes</span>' + (dated ? ' <span class="kc-dim">to ' + esc(niceDate(k.DuesUntil)) + '</span>' : (k.DuesUntil ? ' <span class="kc-dim">life</span>' : '')) : '<span class="kc-no">No</span>',
                s: k.DuesPaid ? 'Y ' + (dated ? isoDay(k.DuesUntil) : (k.DuesUntil ? '9999' : '')) : 'N'
            };
            var waiver = k.Waivered ? '<span class="kc-yes">Yes</span>' : '<span class="kc-no">No</span>';
            var months = {
                d: k.KnightMonths == null ? '<span class="kc-dim">n/a</span>' : esc(k.KnightMonths >= 12 ? (Math.floor(k.KnightMonths / 12) + 'y ' + (k.KnightMonths % 12) + 'm') : (k.KnightMonths + 'm')),
                s: k.KnightMonths == null ? -1 : +k.KnightMonths
            };
            var why = reasonsText(k.Reasons);
            var status;
            if (k.Eligible) {
                status = '<span class="kc-badge kc-b-ok">Eligible</span>';
            } else {
                status = '<span class="kc-badge kc-b-no">Not eligible</span> <span class="kc-reasons">' + esc(why) + '</span>';
            }
            if (!k.Resident) { status += ' <span class="kc-badge kc-b-away kc-help" tabindex="0" data-tip="Lives in another kingdom, listed because of sign-ins here.">Visiting' + srText('Lives in another kingdom, listed because of sign-ins here.') + '</span>'; }
            // On a phone only the name and status columns show, so the name cell carries a short summary.
            var sub = '<div class="kc-m-sub">' + orders + (k.ParkName ? ' ' + esc(k.ParkName) : '') + ' &middot; ' + esc(k.SignIns) + (+k.SignIns === 1 ? ' sign-in' : ' sign-ins') + '</div>';
            return {
                0: { d: playerLink(k.MundaneId, k.Persona) + sub, s: String(k.Persona || '') },
                1: orders, 2: esc(k.ParkName || ''), 3: sign, 4: dues, 5: waiver, 6: months, 7: status
            };
        });
        var split = function (data, type) {
            if (data && typeof data === 'object') {
                if (type === 'sort' || type === 'type') { return data.s; }
                if (type === 'filter') { return String(data.d).replace(/<[^>]*>/g, ' '); }
                return data.d;
            }
            return data;
        };
        if (window.jQuery && jQuery.fn && jQuery.fn.DataTable) {
            if (R.dt) { R.dt.destroy(); jQuery('#kc-roster-table tbody').empty(); }
            R.dt = jQuery('#kc-roster-table').DataTable({
                data: rows, deferRender: true, pageLength: 50, lengthMenu: [[25, 50, 100, -1], [25, 50, 100, 'All']],
                order: [[0, 'asc']], autoWidth: false,
                columns: [0, 1, 2, 3, 4, 5, 6, 7].map(function (i) { return { data: String(i), render: split }; }),
                columnDefs: [
                    { targets: 7, orderable: false, className: 'kc-col-status' }, { targets: 0, className: 'kc-col-name' },
                    { targets: [1], type: 'html' }, { targets: 3, type: 'html-num' },
                    { targets: 6, type: 'num' }, { targets: [1, 2, 3, 4, 5, 6], className: 'kc-col-more' }
                ],
                language: { emptyTable: 'No knights match.', zeroRecords: 'No knights match.' }
            });
        } else {
            var tb = document.querySelector('#kc-roster-table tbody');
            tb.innerHTML = rows.map(function (r) {
                return '<tr>' + [0, 1, 2, 3, 4, 5, 6, 7].map(function (i) { return '<td>' + split(r[i], 'display') + '</td>'; }).join('') + '</tr>';
            }).join('');
        }
    }

    $('kc-f-eligible').addEventListener('change', function () { R.eligibleOnly = this.checked; renderRoster(); });
    $('kc-f-resident').addEventListener('change', function () { R.residentOnly = this.checked; renderRoster(); });

    function csvCell(v) {
        var s = String(v == null ? '' : v);
        if (/^[=+\-@\t\r]/.test(s)) { s = "'" + s; }   // spreadsheet formula guard
        return '"' + s.replace(/"/g, '""') + '"';
    }
    $('kc-csv').addEventListener('click', function () {
        var head = ['Persona', 'Orders', 'Park', 'Resident', 'Sign-ins', 'Dues paid', 'Dues until', 'Waiver', 'Months a knight', 'Eligible', 'Reasons'];
        var lines = [head.map(csvCell).join(',')];
        visibleKnights().forEach(function (k) {
            lines.push([k.Persona, (k.Orders || []).map(function (o) { return o.Name; }).join('; '), k.ParkName, k.Resident ? 'Yes' : 'No', k.SignIns,
                k.DuesPaid ? 'Yes' : 'No', k.DuesUntil && k.DuesUntil.indexOf('9999') !== 0 ? isoDay(k.DuesUntil) : (k.DuesUntil ? 'Life' : ''),
                k.Waivered ? 'Yes' : 'No', k.KnightMonths == null ? '' : k.KnightMonths,
                k.Eligible ? 'Yes' : 'No', reasonsText(k.Reasons)].map(csvCell).join(','));
        });
        var blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'circle-of-knights-' + C.kingdomId + '.csv';
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
    });

    /* ═══════════════ CANDIDATES ═══════════════ */
    var B = { stages: {}, suggestions: [], order: 0, showDismissed: false, drag: null, suggestOpen: false, showOlder: false, holdOpen: false, sort: '', loadedOnce: false, showAway: false, split: {} };
    try { B.holdOpen = localStorage.getItem('kc-hold-open') === '1'; } catch (x) { /* default: folded */ }
    try { B.sort = localStorage.getItem('kc-sort') || ''; } catch (x) { /* default: board order */ }
    try { B.suggestOpen = localStorage.getItem('kc-suggest-open') === '1'; } catch (x) { /* default: collapsed */ }
    var SORTS = [
        { k: 'date-asc', l: 'Oldest first' }, { k: 'date-desc', l: 'Newest first' },
        { k: 'name-asc', l: 'Name A to Z' }, { k: 'name-desc', l: 'Name Z to A' }
    ];
    if (!SORTS.some(function (o) { return o.k === B.sort; })) { B.sort = ''; }

    function loadBoard() {
        var msg = $('kc-board-msg');
        if (B.loadedOnce) { msg.hidden = true; } else { loadingMsg(msg, 'Loading candidates...'); }
        return api('board', {}, false).then(function (j) {
            B.loadedOnce = true;
            msg.hidden = true;
            B.stages = j.stages || {};
            B.suggestions = j.suggestions || [];
            renderBoard();
        }).catch(function (e) {
            msg.textContent = e.message;
            msg.className = 'kc-msg is-error';
            msg.hidden = false;
            $('kc-board').innerHTML = '';
            $('kc-suggest').hidden = true;
        });
    }

    function cardsFor(stage) {
        var list = (B.stages[stage] || []).filter(function (c) {
            return !B.order || +pick(c, ['OrderAwardId', 'AwardId'], 0) === B.order;
        });
        if (stage === 'masterhood' && !B.showAway) { list = list.filter(function (c) { return c.Recent; }); }
        return B.sort ? sortCards(list, stage) : list;
    }
    /** Masterhood candidacies of players with no sign-in for a year (most were added automatically). */
    function awayCount() {
        return (B.stages.masterhood || []).filter(function (c) { return !c.Recent && (!B.order || +c.OrderAwardId === B.order); }).length;
    }
    /** One entry per player, in the order their first card comes: [[card, ...], ...]. A revoked knighthood needs an officer's attention, so its card stands alone. */
    function byPlayer(cards) {
        var at = {}, out = [];
        cards.forEach(function (c) {
            var mid = c.KnightRevoked ? 'r' + cardId(c) : +c.MundaneId;
            if (at[mid] === undefined) { at[mid] = out.length; out.push([]); }
            out[at[mid]].push(c);
        });
        return out;
    }

    function cardName(c) { return String(pick(c, ['Persona'], '')); }
    /** Sorts one column by the chosen Sort; ties fall back to name, then the board order. */
    function sortCards(list, stage) {
        var dir = /-desc$/.test(B.sort) ? -1 : 1;
        var byDate = /^date/.test(B.sort);
        return list.map(function (c, i) { return { c: c, i: i, d: cardDate(c, stage), n: cardName(c) }; })
            .sort(function (a, b) {
                var r = 0;
                if (byDate) {
                    if (a.d !== b.d) {
                        if (!a.d) { return 1; } // undated cards last either way
                        if (!b.d) { return -1; }
                        r = a.d < b.d ? -1 : 1;
                    }
                } else {
                    r = a.n.localeCompare(b.n, undefined, { sensitivity: 'base' });
                }
                if (!r && byDate) { r = a.n.localeCompare(b.n, undefined, { sensitivity: 'base' }) * dir; }
                return (r * dir) || (a.i - b.i);
            })
            .map(function (x) { return x.c; });
    }

    (function buildSort() {
        var ms = $('kc-sort');
        ms.innerHTML = '<option value="">Board order</option>' + SORTS.map(function (o) {
            return '<option value="' + o.k + '"' + (B.sort === o.k ? ' selected' : '') + '>' + esc(o.l) + '</option>';
        }).join('');
        ms.addEventListener('change', function () {
            B.sort = ms.value;
            try { localStorage.setItem('kc-sort', B.sort); } catch (x) { /* per-viewer convenience only */ }
            renderBoard();
        });
    })();
    function cardId(c) { return +pick(c, ['CandidateId', 'candidate_id'], 0); }

    /** Where a card in $stage may go. A Knighted card only moves once its knighthood has been revoked. */
    function allowedFor(c, stage) {
        if (stage === 'knighted') { return c.KnightRevoked ? (C.revokedTransitions || []) : []; }
        return (C.transitions && C.transitions[stage]) || [];
    }
    /** Where every one of these cards may go together. */
    function allowedAll(cards, stage) {
        return cards.map(function (c) { return allowedFor(c, stage); })
            .reduce(function (a, b) { return a.filter(function (s) { return b.indexOf(s) > -1; }); });
    }

    function renderBoard() {
        var pills = $('kc-board-pills');
        pills.innerHTML = '';
        var setOrder = function (id) { B.order = id; renderBoard(); };
        pills.appendChild(pill('All', 0, B.order === 0, setOrder));
        (C.orders || []).forEach(function (o) {
            pills.appendChild(pill(o.short, o.id, B.order === o.id, setOrder, o));
        });
        pills.appendChild(orderSelect(B.order, setOrder));
        renderSuggest();
        var board = $('kc-board');
        board.innerHTML = '';
        // Holding sits at the far left, folded to a narrow strip unless opened.
        mountPoint().classList.toggle('kc-hold-open', B.holdOpen);
        var side = el('div', 'kc-side');
        side.appendChild(B.holdOpen ? lane('holding') : holdingStrip());
        board.appendChild(side);
        // One grid: the chevron path is the first row and each column's cards sit
        // directly under its chevron, so they line up and scroll together.
        var main = el('div', 'kc-lanes');
        var stages = PATH.concat(B.showDismissed ? ['dismissed'] : []);
        mountPoint().style.setProperty('--kc-lane-n', String(stages.length));
        stages.forEach(function (s, i) {
            var chev = el('div', 'kc-chev kc-chev-' + s + (i === 0 ? ' is-first' : '') + (i === stages.length - 1 ? ' is-last' : ''),
                '<span class="kc-chev-l">' + esc(STAGE_LABEL[s]) + '</span><span class="kc-chev-n">' + cardsFor(s).length + '</span>');
            helpTarget(chev, STAGE_HELP[s]);
            if (CAN_MANAGE && s !== 'knighted') { dropTarget(chev, s); }
            main.appendChild(chev);
        });
        stages.forEach(function (s) { main.appendChild(lane(s)); });
        board.appendChild(main);
    }

    function setHoldOpen(open) {
        B.holdOpen = open;
        try { localStorage.setItem('kc-hold-open', open ? '1' : '0'); } catch (x) { /* per-viewer convenience only */ }
        renderBoard();
    }

    /** Folded Holding: a vertical "HOLDING (n)" strip. Click to open; still a drop target. */
    function holdingStrip() {
        var n = cardsFor('holding').length;
        var strip = el('button', 'kc-hold-strip' + (n ? ' has-cards' : ''), '<i class="fas fa-chevron-right" aria-hidden="true"></i><span class="kc-hold-strip-t">Holding (' + n + ')</span>');
        strip.type = 'button';
        strip.setAttribute('aria-expanded', 'false');
        strip.setAttribute('aria-label', 'Show Holding, ' + n + ' candidate' + (n === 1 ? '' : 's'));
        strip.setAttribute('data-tip', STAGE_HELP.holding);
        strip.addEventListener('click', function () { setHoldOpen(true); });
        dropTarget(strip, 'holding');
        return strip;
    }

    function dropTarget(node, stage) {
        node.addEventListener('dragover', function (e) {
            if (!B.drag) { return; }
            if (B.drag.stage !== stage && allowedAll(B.drag.cards, B.drag.stage).indexOf(stage) > -1) { e.preventDefault(); node.classList.add('is-over'); }
        });
        node.addEventListener('dragleave', function (e) { if (!node.contains(e.relatedTarget)) { node.classList.remove('is-over'); } });
        node.addEventListener('drop', function (e) {
            e.preventDefault();
            node.classList.remove('is-over');
            var d = B.drag;
            B.drag = null;
            if (d && d.stage !== stage) { requestMove(d.cards, d.stage, stage); }
        });
    }

    function lane(stage) {
        var cards = cardsFor(stage);
        var ln = el('div', 'kc-lane kc-lane-' + stage);
        ln.setAttribute('data-stage', stage);
        // Path columns are labelled by their chevron; only the Holding side column keeps a header.
        if (stage === 'holding') {
            var head = el('div', 'kc-lane-head', '<span class="kc-lane-t">' + esc(STAGE_LABEL[stage]) + '</span><span class="kc-lane-n">' + cards.length + '</span>');
            helpTarget(head, STAGE_HELP[stage]);
            var fold = el('button', 'kc-lane-fold', '<i class="fas fa-chevron-left" aria-hidden="true"></i>');
            fold.type = 'button';
            fold.setAttribute('aria-label', 'Minimize Holding');
            fold.setAttribute('aria-expanded', 'true');
            fold.addEventListener('click', function () { setHoldOpen(false); });
            head.insertBefore(fold, head.firstChild);
            ln.appendChild(head);
        } else {
            ln.classList.add('kc-lane-attached');
        }
        var body = el('div', 'kc-lane-body');
        var away = stage === 'masterhood' ? awayCount() : 0;
        if (away) {
            var tg = el('button', 'kc-btn kc-btn-sm kc-away', (B.showAway ? 'Hide' : 'Show') + ' inactive <span class="kc-lane-n">' + away + '</span>');
            tg.type = 'button';
            tg.setAttribute('aria-pressed', B.showAway ? 'true' : 'false');
            tg.setAttribute('data-tip', 'Players with no sign-in in the past year.');
            tg.addEventListener('click', function () {
                B.showAway = !B.showAway;
                renderBoard();
                restoreFocus(null, '.kc-away');
            });
            body.appendChild(tg);
        }
        if (!cards.length) { body.appendChild(el('div', 'kc-lane-empty', away ? 'Nobody active here' : 'Nobody here')); }
        byPlayer(cards).forEach(function (own) {
            body.appendChild(own.length === 1 ? card(own[0], stage) : (B.split[splitKey(own, stage)] ? splitStack(own, stage) : stack(own, stage)));
        });
        ln.appendChild(body);
        if (CAN_MANAGE && stage !== 'knighted') { dropTarget(ln, stage); }
        return ln;
    }

    /* ── one player, several orders: a stack that splits ── */
    function splitKey(own, stage) { return stage + ':' + own[0].MundaneId; }
    function setSplit(own, stage, on) {
        var key = splitKey(own, stage);
        if (on) { B.split[key] = true; } else { delete B.split[key]; }
        renderBoard();
        var box = document.querySelector('[data-stack="' + key + '"]');
        if (!box) { return; }
        if (on) { box.classList.add('is-opening'); }
        restoreFocus(box.querySelector('.kc-restack'));
    }
    /** Makes a node drag these cards, and gives it a "Move to" button in foot. */
    function movable(node, foot, cards, stage) {
        if (!CAN_MANAGE || !allowedAll(cards, stage).length) { return; }
        node.draggable = true;
        node.addEventListener('dragstart', function (e) {
            e.stopPropagation();
            B.drag = { cards: cards, stage: stage };
            node.classList.add('is-drag');
            try { e.dataTransfer.setData('text/plain', cards.map(cardId).join(',')); e.dataTransfer.effectAllowed = 'move'; } catch (x) { /* ignore */ }
        });
        node.addEventListener('dragend', function () {
            node.classList.remove('is-drag');
            B.drag = null;
            document.querySelectorAll('.kc-root .is-over').forEach(function (l) { l.classList.remove('is-over'); });
        });
        var mv = el('button', 'kc-c-move', (cards.length > 1 ? 'Move all' : 'Move to') + ' <i class="fas fa-caret-down" aria-hidden="true"></i>');
        mv.type = 'button';
        mv.setAttribute('aria-haspopup', 'menu');
        mv.setAttribute('aria-expanded', 'false');
        mv.addEventListener('click', function (e) { e.stopPropagation(); moveMenu(mv, cards, stage); });
        foot.appendChild(mv);
    }
    /** The closed stack: one card on top, an edge in each other order's colour behind it. Click splits it; dragging moves them all. */
    function stack(own, stage) {
        var box = el('div', 'kc-stack');
        box.setAttribute('data-stack', splitKey(own, stage));
        box.style.setProperty('--kc-stack-n', String(own.length - 1));
        var name = pick(own[0], ['Persona'], 'Player ' + own[0].MundaneId);
        own.slice(1).forEach(function (c, i) {
            var under = el('span', 'kc-stack-under kc-o-edge-' + orderShort(+c.OrderAwardId).toLowerCase());
            under.style.setProperty('--i', String(i + 1));
            under.setAttribute('aria-hidden', 'true');
            box.appendChild(under);
        });
        var top = el('div', 'kc-card-c kc-stack-top kc-o-edge-' + orderShort(+own[0].OrderAwardId).toLowerCase(),
            '<div class="kc-c-top"><span class="kc-c-name">' + esc(name) + belts(own[0]) + '</span><span class="kc-stack-n"><i class="fas fa-layer-group" aria-hidden="true"></i> ' + own.length + '</span></div>'
            + '<div class="kc-c-sub">' + esc(pick(own[0], ['ParkName'], '')) + '</div>'
            + '<div class="kc-stack-chips">' + own.map(function (c) { return orderChip(+c.OrderAwardId); }).join('') + '</div>'
            + '<div class="kc-c-foot"></div>');
        box.appendChild(top);
        var open = el('button', 'kc-restack', '<i class="fas fa-up-right-and-down-left-from-center" aria-hidden="true"></i> Split');
        open.type = 'button';
        open.setAttribute('aria-label', 'Split ' + name + '\'s ' + own.length + ' cards apart');
        top.querySelector('.kc-c-foot').appendChild(open);
        box.addEventListener('click', function (e) { if (!e.target.closest('.kc-c-move')) { setSplit(own, stage, true); } });
        movable(box, top.querySelector('.kc-c-foot'), own, stage);
        return box;
    }
    /** The split stack: a header that restacks or drags them all, then the separate cards. */
    function splitStack(own, stage) {
        var box = el('div', 'kc-split');
        box.setAttribute('data-stack', splitKey(own, stage));
        box.setAttribute('role', 'group');
        var name = pick(own[0], ['Persona'], 'Player ' + own[0].MundaneId);
        box.setAttribute('aria-label', name + ', ' + own.length + ' orders');
        var head = el('div', 'kc-split-head');
        var re = el('button', 'kc-restack', '<i class="fas fa-layer-group" aria-hidden="true"></i> Stack ' + own.length);
        re.type = 'button';
        re.setAttribute('aria-label', 'Stack ' + name + '\'s ' + own.length + ' cards again');
        re.addEventListener('click', function () { setSplit(own, stage, false); });
        head.appendChild(re);
        movable(head, head, own, stage);
        box.appendChild(head);
        own.forEach(function (c, i) {
            var d = card(c, stage);
            d.style.setProperty('--i', String(i));
            box.appendChild(d);
        });
        return box;
    }

    var REVOKED_BADGE = '<div class="kc-c-rev"><span class="kc-badge kc-b-no" data-tip="The knighthood that closed this candidacy is no longer on record. Move the card to carry on, or dismiss it.">Knighthood revoked</span></div>';
    function card(c, stage) {
        var id = cardId(c);
        var mid = +pick(c, ['MundaneId'], 0);
        var oid = +pick(c, ['OrderAwardId', 'AwardId'], 0);
        var d = el('div', 'kc-card-c kc-o-edge-' + orderShort(oid).toLowerCase());
        d.setAttribute('data-id', id);
        d.tabIndex = 0;
        var src = pick(c, ['Source'], '');
        var srcBadge = src === 'master_auto' ? '<span class="kc-badge kc-b-auto" data-tip="Added automatically because they hold a Master of this order\'s ladder.">Auto</span>' : '';
        d.innerHTML = '<div class="kc-c-top"><span class="kc-c-name">' + esc(pick(c, ['Persona'], 'Player ' + mid)) + belts(c) + '</span>' + orderChip(oid) + '</div>'
            + '<div class="kc-c-sub">' + esc(pick(c, ['ParkName'], '')) + ' ' + srcBadge + '</div>'
            + qualifierLine(c, oid)
            + (c.KnightRevoked ? REVOKED_BADGE : '')
            + '<div class="kc-c-foot"><span class="kc-dim">' + footNote(c, stage) + '</span></div>';
        // A recent knight who never passed through the pipeline has no candidacy: open their profile instead.
        var open = id ? function () { openPanel(id, d); } : function () { window.location.href = C.urls.player + mid; };
        d.addEventListener('click', function (e) { if (!e.target.closest('.kc-c-move')) { open(); } });
        d.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target === d) { open(); } });
        movable(d, d.querySelector('.kc-c-foot'), [c], stage);
        return d;
    }

    /**
     * The card's date, YYYY-MM-DD. Watchlist: when they first reached the qualifying
     * ladder rank. Masterhood: their earliest qualifying Master. Knighted: the
     * knighting. Elsewhere (or when the record has no date): when the card last moved.
     */
    function cardDate(c, stage) {
        var on = { watchlist: c.QualifiedOn, masterhood: c.MasterOn, knighted: c.KnightedOn }[stage];
        return isoDay(on || '') || isoDay(pick(c, ['StageChangedAt', 'stage_changed_at'], ''));
    }
    function footNote(c, stage) {
        var min = esc((C.config || {}).watchlist_min_rank || 9);
        var own = isoDay({ watchlist: c.QualifiedOn, masterhood: c.MasterOn, knighted: c.KnightedOn }[stage] || '');
        var tip = own ? { watchlist: 'First reached rank ' + min + ' on a qualifying ladder.', masterhood: 'Earliest qualifying Master.', knighted: 'Knighted.' }[stage]
            : 'Moved to this column.';
        var day = cardDate(c, stage);
        if (!day) { return ''; }
        var lead = own ? { watchlist: 'Qualified ', masterhood: 'Master ', knighted: 'Knighted ' }[stage] : 'Moved ';
        return '<span data-tip="' + esc(tip) + '">' + lead + esc(niceDate(day)) + '</span>';
    }

    /** "Order of the Garber" -> "Garber", "Order of Battle" -> "Battle". */
    function ladderShort(name) { return String(name || '').replace(/^Order of (the )?/i, ''); }
    /**
     * What qualifies them for this order: the Master title(s) they hold for it,
     * else the order's qualifying ladders with their ranks, highest first ("Garber 10 · Owl 9").
     */
    function qualifierLine(c, oid) {
        var masters = (c.Masters || []).map(function (m) { return esc(m.Name); });
        var parts = masters;
        if (!parts.length) {
            var own = (c.Ladders || [])
                .filter(function (l) { return +l.OrderAwardId === oid && +l.Rank > 0; })
                .sort(function (a, b) { return +b.Rank - +a.Rank; });
            // Only the ladders at or above the Watchlist minimum qualify; someone added
            // by hand below it still shows their best ladder.
            var min = +((C.config || {}).watchlist_min_rank) || 0;
            var qual = own.filter(function (l) { return +l.Rank >= min; });
            parts = (qual.length ? qual : own.slice(0, 1))
                .map(function (l) { return esc(ladderShort(l.Name)) + ' ' + esc(l.Rank); });
        }
        if (!parts.length) { return ''; }
        return '<div class="kc-c-qual' + (masters.length ? ' is-master' : '') + '">'
            + (masters.length ? '<i class="fas fa-crown" aria-hidden="true"></i> ' : '')
            + parts.join(' &middot; ') + '</div>';
    }

    var menuEl = null, menuBtn = null;
    /** refocus: true when closed from the keyboard, so focus goes back to the "Move to" button. */
    function closeMenu(refocus) {
        if (!menuEl) { return; }
        menuEl.remove();
        menuEl = null;
        if (menuBtn) { menuBtn.setAttribute('aria-expanded', 'false'); if (refocus === true) { restoreFocus(menuBtn); } }
        menuBtn = null;
    }
    document.addEventListener('click', function () { closeMenu(); });
    window.addEventListener('scroll', function (e) { if (!menuEl || !menuEl.contains(e.target)) { closeMenu(); } }, true);
    window.addEventListener('resize', function () { closeMenu(); });
    /** Menu order follows the path; Holding comes after it and Dismissed sits apart at the end. */
    var MENU_ORDER = PATH.concat(['holding', 'dismissed']);
    function moveMenu(btn, cards, from) {
        closeMenu();
        var m = el('div', 'kc-menu');
        m.setAttribute('role', 'menu');
        m.setAttribute('aria-label', 'Move ' + whoText(cards) + ' to');
        var targets = allowedAll(cards, from).slice().sort(function (a, b) { return MENU_ORDER.indexOf(a) - MENU_ORDER.indexOf(b); });
        targets.forEach(function (to) {
            if (to === 'dismissed' && m.children.length) { var sep = el('div', 'kc-menu-sep'); sep.setAttribute('role', 'separator'); m.appendChild(sep); }
            var b = el('button', 'kc-menu-item' + (to === 'dismissed' ? ' kc-menu-danger' : ''), esc(STAGE_LABEL[to]));
            b.type = 'button';
            b.setAttribute('role', 'menuitem');
            // Focus goes back to "Move to" first, so a dialog opened by the move returns there when it closes.
            b.addEventListener('click', function (e) { e.stopPropagation(); closeMenu(true); requestMove(cards, from, to); });
            m.appendChild(b);
        });
        m.addEventListener('keydown', function (e) {
            var items = [].slice.call(m.querySelectorAll('.kc-menu-item'));
            var i = items.indexOf(document.activeElement);
            var n = { ArrowDown: i + 1, ArrowUp: i - 1, Home: 0, End: items.length - 1 }[e.key];
            if (e.key === 'Tab') { closeMenu(true); return; }
            if (n === undefined) { return; }
            e.preventDefault();
            items[(n + items.length) % items.length].focus();
        });
        btn.setAttribute('aria-expanded', 'true');
        menuBtn = btn;
        // Inside .kc-root so the --kc-* colour tokens resolve (on <body> the menu was transparent).
        mountPoint().appendChild(m);
        var r = btn.getBoundingClientRect();
        var mh = m.offsetHeight, mw = m.offsetWidth;
        var top = r.bottom + 2;
        if (top + mh > window.innerHeight - 8 && r.top - mh - 2 > 8) { top = r.top - mh - 2; }
        m.style.top = top + 'px';
        m.style.left = Math.max(8, Math.min(r.right - mw, window.innerWidth - mw - 8)) + 'px';
        menuEl = m;
        var firstItem = m.querySelector('.kc-menu-item');
        if (firstItem) { firstItem.focus(); }
        setTimeout(function () { document.addEventListener('click', function () { closeMenu(); }, { once: true }); }, 0);
    }

    /** "Persona" for one card, "Persona (Flame, Crown)" for a stack. */
    function whoText(cards) {
        var name = pick(cards[0], ['Persona'], 'candidate');
        return cards.length < 2 ? name : name + ' (' + cards.map(function (c) { return orderShort(+c.OrderAwardId); }).join(', ') + ')';
    }
    function requestMove(cards, from, to) {
        if (allowedAll(cards, from).indexOf(to) < 0) { toast('A candidate cannot move from ' + STAGE_LABEL[from] + ' to ' + STAGE_LABEL[to] + '.', true); return; }
        if (from === 'voting' || to === 'dismissed') { moveModal(cards, from, to); return; }
        doMove(cards, to, '', null).catch(function (e) { toast(e.message, true); });
    }
    /**
     * Moves the cards one after another, then reloads the board once. votes: one
     * {f, a, b} per card, or null. Rejects only when nothing moved; a stack that
     * moved in part says which cards stayed and why.
     */
    function doMove(cards, to, comment, votes) {
        var moved = 0, failed = [], why = '';
        return cards.reduce(function (chain, c, i) {
            return chain.then(function () {
                var p = { CandidateId: cardId(c), ToStage: to, Comment: comment || '' };
                if (votes) { p.VotesFor = votes[i].f; p.VotesAgainst = votes[i].a; p.VotesAbstain = votes[i].b; }
                return api('candidate_move', p, true).then(function () { moved += 1; }, function (e) { failed.push(c); why = e.message; });
            });
        }, Promise.resolve()).then(function () {
            if (!moved) { throw new Error(why); }
            if (failed.length) { toast(whoText(cards) + ': ' + moved + ' of ' + cards.length + ' moved. ' + failed.map(function (c) { return orderShort(+c.OrderAwardId); }).join(', ') + ' stayed. ' + why, true); }
            else { toast(whoText(cards) + ' moved to ' + STAGE_LABEL[to] + '.'); }
            return loadBoard();
        });
    }

    /** Said wherever a comment is typed: the history, comments included, is open to everyone who sees the board. */
    var COMMENT_HINT = 'Everyone who can see Candidates can read this, resident knights included. For something private, add a note to the card instead.';

    /* Leaving Voting records the outcome and the count (one count per order); dismissing asks for a reason. */
    function moveModal(cards, from, to) {
        var body = el('div');
        var fromVoting = from === 'voting';
        var html = '';
        if (fromVoting) {
            var can = allowedAll(cards, 'voting');
            var LAB = { elect: 'Elected (becomes Knight-Elect)', holding: 'Not now (Holding)', discussion: 'Back to discussion' };
            var main = ['elect', 'holding', 'discussion'].filter(function (s) { return can.indexOf(s) > -1; });
            var rest = can.filter(function (s) { return main.indexOf(s) < 0; });
            var radio = function (s) {
                return '<label class="kc-radio"><input type="radio" name="kc-outcome" value="' + esc(s) + '"' + (s === to ? ' checked' : '') + '> ' + esc(LAB[s] || STAGE_LABEL[s]) + '</label>';
            };
            html += '<fieldset class="kc-field kc-plain"><legend class="kc-label">Outcome</legend><div class="kc-radios">' + main.map(radio).join('') + '</div>'
                + '<details class="kc-more"' + (rest.indexOf(to) > -1 ? ' open' : '') + '><summary>Other outcomes</summary><div class="kc-radios">' + rest.map(radio).join('') + '</div></details></fieldset>';
            cards.forEach(function (c, i) {
                var num = function (k, l) { return '<label>' + l + ' <input class="kc-input kc-num-in" type="number" min="0" max="9999" step="1" inputmode="numeric" data-v="' + k + i + '"></label>'; };
                html += '<fieldset class="kc-field kc-plain"><legend class="kc-label">' + (cards.length > 1 ? 'Votes for ' + esc(orderShort(+c.OrderAwardId)) : 'Votes') + ' (optional)</legend><div class="kc-votes">'
                    + num('f', 'For') + num('a', 'Against') + num('b', 'Abstain') + '</div></fieldset>';
            });
            html += '<div class="kc-field-hint kc-field">Leave the counts blank if none was taken.</div>';
        } else {
            html += '<p>' + esc(whoText(cards)) + ' will be taken off the board. The record is kept, and they will not be suggested again. You can bring them back from Show dismissed.</p>';
        }
        html += '<div class="kc-field"><label class="kc-label" for="kc-m-comment">Comment (optional)</label><textarea class="kc-input" id="kc-m-comment" rows="3" maxlength="500" aria-describedby="kc-m-hint"></textarea>'
            + '<div class="kc-field-hint" id="kc-m-hint">' + esc(COMMENT_HINT) + '</div></div>';
        body.innerHTML = html;
        openModal({
            title: (fromVoting ? 'Close the vote for ' : 'Dismiss ') + whoText(cards),
            body: body, okLabel: fromVoting ? 'Record outcome' : 'Dismiss', danger: !fromVoting,
            onOk: function (done) {
                var dest = to, votes = null;
                if (fromVoting) {
                    var bad = [].filter.call(body.querySelectorAll('.kc-num-in'), function (n) { return !n.validity.valid; })[0];
                    if (bad) { bad.focus(); done('Votes must be whole numbers from 0 to 9999, or blank.'); return; }
                    var r = body.querySelector('input[name="kc-outcome"]:checked');
                    dest = r ? r.value : to;
                    votes = cards.map(function (c, i) {
                        var v = function (k) { return body.querySelector('[data-v="' + k + i + '"]').value; };
                        return { f: v('f'), a: v('a'), b: v('b') };
                    });
                }
                doMove(cards, dest, body.querySelector('#kc-m-comment').value, votes).then(function () { closeModal(); }, function (e) { done(e.message); });
            }
        });
    }

    /* Suggested drawer */
    function renderSuggest() {
        var box = $('kc-suggest');
        var all = (B.suggestions || []).filter(function (s) { return !B.order || +pick(s, ['OrderAwardId'], 0) === B.order || +pick(s, ['OrderAwardId'], 0) === 0; });
        if (!all.length) { box.hidden = true; return; }
        var recent = all.filter(function (s) { return !!s.Recent; });
        var olderN = all.length - recent.length;
        var items = B.showOlder ? all : recent;
        box.hidden = false;
        box.innerHTML = '';
        // Collapsed by default to one line; the viewer's choice is remembered.
        var head = el('button', 'kc-suggest-head', '<i class="fas fa-lightbulb" aria-hidden="true"></i> <span>Suggested players</span> <span class="kc-lane-n">' + items.length + '</span>'
            + '<span class="kc-suggest-act">' + (B.suggestOpen ? 'Hide' : 'Show') + ' <i class="fas fa-chevron-' + (B.suggestOpen ? 'up' : 'down') + '" aria-hidden="true"></i></span>');
        head.type = 'button';
        head.setAttribute('aria-expanded', B.suggestOpen ? 'true' : 'false');
        head.setAttribute('aria-controls', 'kc-suggest-body');
        head.addEventListener('click', function () {
            B.suggestOpen = !B.suggestOpen;
            try { localStorage.setItem('kc-suggest-open', B.suggestOpen ? '1' : '0'); } catch (x) { /* per-viewer convenience only */ }
            renderSuggest();
            var again = $('kc-suggest').querySelector('.kc-suggest-head');
            if (again) { again.focus(); }
        });
        box.appendChild(head);
        if (!B.suggestOpen) { return; }
        var bodyEl = el('div', 'kc-suggest-body');
        bodyEl.id = 'kc-suggest-body';
        bodyEl.appendChild(el('p', 'kc-suggest-desc', 'Players at or above ladder rank ' + esc(C.config.watchlist_min_rank) + ' who are not yet on the board' + (B.showOlder ? '' : ' and have signed in within the past year') + '.'));
        box.appendChild(bodyEl);
        box = bodyEl;   // the rest of the drawer goes inside the collapsible body
        if (olderN > 0) {
            var bar = el('div', 'kc-suggest-bar');
            var tg = el('button', 'kc-btn kc-btn-sm', B.showOlder
                ? '<i class="fas fa-eye-slash"></i> Hide older candidates'
                : '<i class="fas fa-clock-rotate-left"></i> Show older candidates <span class="kc-lane-n">' + olderN + '</span>');
            tg.type = 'button';
            tg.setAttribute('aria-pressed', B.showOlder ? 'true' : 'false');
            tg.setAttribute('data-tip', 'Players with no sign-in in the past year.');
            tg.addEventListener('click', function () { B.showOlder = !B.showOlder; renderSuggest(); });
            bar.appendChild(tg);
            box.appendChild(bar);
        }
        if (!items.length) {
            box.appendChild(el('p', 'kc-dim kc-suggest-empty', 'No suggested players have signed in within the past year.'));
            return;
        }
        var list = el('div', 'kc-suggest-list');
        items.forEach(function (s) {
            var mid = +pick(s, ['MundaneId'], 0);
            var oid = +pick(s, ['OrderAwardId'], 0);
            var row = el('div', 'kc-sg' + (s.Recent ? '' : ' kc-sg-older'));
            var rank = pick(s, ['Rank', 'LadderRank'], '');
            var lastIn = isoDay(pick(s, ['LastSignIn'], '') || '');
            var seen = s.Recent ? '' : '<div class="kc-c-sub">' + (lastIn ? 'Last signed in ' + esc(niceDate(lastIn)) : 'No sign-ins on record') + '</div>';
            var ladder = pick(s, ['LadderName', 'AwardName', 'Ladder'], '');
            row.innerHTML = '<div class="kc-sg-main"><span class="kc-c-name">' + playerLink(mid, pick(s, ['Persona'], '')) + belts(s) + '</span> ' + (oid ? orderChip(oid) : '')
                + '<div class="kc-c-sub">' + esc(pick(s, ['ParkName'], '')) + (ladder ? ' &middot; ' + esc(ladder) : '') + (rank !== '' ? ' <span class="kc-dim">rank ' + esc(rank) + '</span>' : '') + '</div>' + seen + '</div>';
            if (CAN_MANAGE) {
                var act = el('div', 'kc-sg-act');
                var sel = null, selErr = null;
                if (!oid) {
                    var who = pick(s, ['Persona'], 'this player');
                    sel = el('select', 'kc-input kc-sel');
                    sel.id = nextId('kc-sg-order');
                    sel.setAttribute('aria-label', 'Order to consider ' + who + ' for');
                    sel.innerHTML = '<option value="0">Choose order...</option>' + (C.orders || []).map(function (o) { return '<option value="' + o.id + '">' + esc(o.short) + '</option>'; }).join('');
                    selErr = el('span', 'kc-sg-err', '');
                    selErr.id = sel.id + '-err';
                    selErr.setAttribute('role', 'alert');
                    selErr.hidden = true;
                    sel.setAttribute('aria-describedby', selErr.id);
                    sel.addEventListener('change', function () { if (+sel.value) { selErr.hidden = true; sel.removeAttribute('aria-invalid'); } });
                    act.appendChild(sel);
                }
                /** The order to use, or 0 after showing "Choose which order first." beside the select. */
                var needOrder = function () {
                    var useOid = oid || (sel ? +sel.value : 0);
                    if (!useOid && selErr) {
                        selErr.textContent = 'Choose which order first.';
                        selErr.hidden = false;
                        sel.setAttribute('aria-invalid', 'true');
                        sel.focus();
                    }
                    return useOid;
                };
                var pr = el('button', 'kc-btn kc-btn-sm', 'Promote');
                pr.type = 'button';
                pr.setAttribute('data-tip', 'Put them on the Watchlist.');
                pr.addEventListener('click', function () {
                    var useOid = needOrder();
                    if (!useOid) { return; }
                    pr.disabled = true;
                    api('candidate_add', { MundaneId: mid, OrderAwardId: useOid, Stage: 'watchlist', Source: 'suggested' }, true)
                        .then(function () { toast('Added to the Watchlist.'); return loadBoard(); })
                        .catch(function (e) { pr.disabled = false; toast(e.message, true); });
                });
                var ds = el('button', 'kc-btn kc-btn-sm', 'Dismiss');
                ds.type = 'button';
                ds.setAttribute('data-tip', 'Stop suggesting this player for this order. Kept on record under Show dismissed.');
                ds.addEventListener('click', function () {
                    var useOid = needOrder();
                    if (!useOid) { return; }
                    ds.disabled = true;
                    api('candidate_add', { MundaneId: mid, OrderAwardId: useOid, Stage: 'dismissed', Source: 'suggested' }, true)
                        .then(function () { toast('Dismissed.'); return loadBoard(); })
                        .catch(function (e) { ds.disabled = false; toast(e.message, true); });
                });
                act.appendChild(pr);
                act.appendChild(ds);
                if (selErr) { act.appendChild(selErr); }
                row.appendChild(act);
            }
            list.appendChild(row);
        });
        box.appendChild(list);
    }

    $('kc-show-dismissed').addEventListener('change', function () { B.showDismissed = this.checked; renderBoard(); });
    $('kc-refresh').addEventListener('click', function () {
        var b = this;
        b.disabled = true;
        loadBoard().then(function () { toast('Board refreshed.'); }).then(function () { b.disabled = false; }, function () { b.disabled = false; });
    });

    var addBtn = $('kc-add-cand');
    if (addBtn) {
        addBtn.addEventListener('click', function () {
            var picked = null;
            var body = el('div');
            var pk = picker(function (p) { picked = p; });
            var f1 = el('div', 'kc-field');
            f1.appendChild(el('label', 'kc-label', 'Player'));
            f1.appendChild(pk);
            var f2 = el('div', 'kc-field');
            f2.innerHTML = '<label class="kc-label" for="kc-a-order">Order</label><select class="kc-input" id="kc-a-order"><option value="0">Choose order...</option>'
                + (C.orders || []).map(function (o) { return '<option value="' + o.id + '">' + esc(o.name) + '</option>'; }).join('') + '</select>';
            var f3 = el('div', 'kc-field');
            f3.innerHTML = '<label class="kc-label" for="kc-a-comment">Why (optional)</label><textarea class="kc-input" id="kc-a-comment" rows="2" maxlength="500" aria-describedby="kc-a-hint"></textarea><div class="kc-field-hint" id="kc-a-hint">' + esc(COMMENT_HINT) + '</div>';
            body.appendChild(f1); body.appendChild(f2); body.appendChild(f3);
            openModal({
                title: 'Add candidate', body: body, okLabel: 'Add to Watchlist',
                onOk: function (done) {
                    var oid = +body.querySelector('#kc-a-order').value;
                    if (!picked) { done('Search for a player and pick one from the list.'); return; }
                    if (!oid) { done('Choose which order they are being considered for.'); return; }
                    api('candidate_add', { MundaneId: picked.MundaneId, OrderAwardId: oid, Comment: body.querySelector('#kc-a-comment').value, Stage: 'watchlist', Source: 'manual' }, true)
                        .then(function () { closeModal(); toast('Added to the Watchlist.'); return loadBoard(); })
                        .catch(function (e) { done(e.message); });
                }
            });
        });
    }

    /* Side panel: facts, history, notes */
    var panelFor = 0, panelReturn = null;
    function closePanel() {
        var p = $('kc-panel');
        if (p.hidden) { return; }
        p.hidden = true;
        $('kc-overlay').hidden = true;
        var id = panelFor;
        panelFor = 0;
        var back = panelReturn;
        panelReturn = null;
        // The board may have re-rendered while the panel was open: fall back to the same card.
        restoreFocus(back, id ? '.kc-card-c[data-id="' + id + '"]' : null);
    }
    $('kc-overlay').addEventListener('click', closePanel);

    /** opener: the card that opened it, focused again on close. Reloads (after a note) keep the first opener. */
    function openPanel(id, opener) {
        var p = $('kc-panel');
        if (p.hidden) { panelReturn = opener || document.activeElement; }
        panelFor = id;
        p.hidden = false;
        $('kc-overlay').hidden = false;
        p.innerHTML = '';
        p.appendChild(panelHead('Candidate'));
        p.appendChild(el('div', 'kc-panel-loading', '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Loading the candidate...'));
        p.setAttribute('aria-busy', 'true');
        p.focus();
        api('candidate', { CandidateId: id }, false).then(function (j) {
            if (panelFor !== id) { return; }
            p.removeAttribute('aria-busy');
            renderPanel(j, id);
            var t = $('kc-panel-title');
            if (t && (!document.activeElement || !p.contains(document.activeElement) || document.activeElement === p)) { t.focus(); }
        }).catch(function (e) {
            if (panelFor !== id) { return; }
            p.removeAttribute('aria-busy');
            p.innerHTML = '';
            p.appendChild(panelHead('Candidate'));
            p.appendChild(el('div', 'kc-msg is-error', esc(e.message)));
            p.focus();
        });
    }
    function panelHead(title, after) {
        var h = el('div', 'kc-panel-head', '<h2 class="kc-panel-title" id="kc-panel-title" tabindex="-1">' + esc(title) + (after || '') + '</h2>');
        var x = el('button', 'kc-x', '<i class="fas fa-times" aria-hidden="true"></i>');
        x.type = 'button';
        x.setAttribute('aria-label', 'Close');
        x.addEventListener('click', closePanel);
        h.appendChild(x);
        return h;
    }
    function factRow(k, v) { return '<li class="kc-fact"><span class="kc-fact-k">' + esc(k) + '</span><span class="kc-fact-v">' + v + '</span></li>'; }
    function yesNo(v, yes, no) { return v ? '<span class="kc-yes">' + esc(yes) + '</span>' : '<span class="kc-no">' + esc(no) + '</span>'; }
    function plural(n, one, many) { return (+n === 1 ? one : many); }
    /**
     * facts: {SignIns, WindowMonths, SignInMode, SignInScope, MinSignIns, DuesPaid, DuesUntil,
     *         Waivered, Resident, Ladders[{Name, Rank, Master}]}. Any of it may be missing.
     */
    function factsHtml(f) {
        if (!f || typeof f !== 'object' || Array.isArray(f) || !Object.keys(f).length) { return ''; }
        var has = function (k) { return f[k] !== undefined && f[k] !== null && f[k] !== ''; };
        var rows = '';
        if (has('SignIns')) {
            var n = +f.SignIns || 0;
            var unit = { days: ['day of attendance', 'days of attendance'], weeks: ['week of attendance', 'weeks of attendance'] }[f.SignInMode] || ['sign-in', 'sign-ins'];
            var where = f.SignInScope === 'anywhere' ? 'anywhere' : 'in this kingdom';
            var span = has('WindowMonths') ? ' in the last ' + (+f.WindowMonths) + ' ' + plural(f.WindowMonths, 'month', 'months') : '';
            var v = '<span class="kc-num">' + n + '</span> ' + esc(plural(n, unit[0], unit[1]) + ' ' + where + span);
            if (has('MinSignIns') && +f.MinSignIns > 0) {
                v += ' <span class="' + (n >= +f.MinSignIns ? 'kc-yes' : 'kc-no') + '">(needs ' + (+f.MinSignIns) + ')</span>';
            }
            rows += factRow('Attendance', v);
        }
        if (has('DuesPaid')) {
            var until = isoDay(f.DuesUntil || '');
            var dv = !f.DuesPaid ? '<span class="kc-no">Not paid</span>'
                : '<span class="kc-yes">Paid</span>' + (until ? (until.indexOf('9999') === 0 ? ' for life' : ' until ' + esc(niceDate(until))) : '');
            rows += factRow('Dues', dv);
        }
        if (has('Waivered')) { rows += factRow('Waiver', yesNo(f.Waivered, 'Signed', 'Not signed')); }
        if (has('Resident')) { rows += factRow('Lives in this kingdom', yesNo(f.Resident, 'Yes', 'No')); }
        var ladders = Array.isArray(f.Ladders) ? f.Ladders.filter(function (l) { return l && (l.Name || l.Rank); }) : [];
        if (ladders.length) {
            var lv = '<ul class="kc-ladders">' + ladders.map(function (l) {
                var r = +l.Rank || 0;
                var lvl = Math.max(1, Math.min(10, r));
                return '<li>' + esc(ladderShort(l.Name)) + ' '
                    + (r > 0 ? '<span class="ladder-rank" data-lvl="' + lvl + '">Rank ' + r + '</span>' : '<span class="kc-dim">no rank</span>')
                    + (l.Master ? ' <span class="kc-master"><i class="fas fa-crown" aria-hidden="true"></i> Master</span>' : '') + '</li>';
            }).join('') + '</ul>';
            rows += factRow('Ladders', lv);
        }
        return rows ? '<ul class="kc-facts">' + rows + '</ul>' : '';
    }
    function renderPanel(j, id) {
        var p = $('kc-panel');
        var c = j.candidate || {};
        var mid = +pick(c, ['MundaneId'], 0);
        var oid = +pick(c, ['OrderAwardId', 'AwardId'], 0);
        var stage = pick(c, ['Stage'], '');
        p.innerHTML = '';
        p.appendChild(panelHead(pick(c, ['Persona'], 'Candidate'), belts(c)));
        var sum = el('div', 'kc-panel-sum', playerLink(mid, 'Open player record') + ' ' + orderChip(oid) + ' <span class="kc-badge kc-b-stage">' + esc(STAGE_LABEL[stage] || stage) + '</span>' + (c.KnightRevoked ? REVOKED_BADGE : ''));
        p.appendChild(sum);
        // facts
        p.appendChild(el('h3', 'kc-sec', 'Facts'));
        var fh = factsHtml(j.facts);
        p.appendChild(fh ? el('div', 'kc-facts-wrap', fh) : el('p', 'kc-dim kc-facts-empty', 'No facts on record.'));
        // history
        p.appendChild(el('h3', 'kc-sec', 'History'));
        var tl = el('ol', 'kc-timeline');
        (j.history || []).forEach(function (h) {
            var from = pick(h, ['FromStage'], null), to = pick(h, ['ToStage'], '');
            var votes = '';
            var vo = h.Votes && typeof h.Votes === 'object' ? h.Votes : null;
            if (vo) { votes = '<div class="kc-votes-line">Votes: ' + esc(vo.For || 0) + ' for, ' + esc(vo.Against || 0) + ' against, ' + esc(vo.Abstain || 0) + ' abstain</div>'; }
            var actor = pick(h, ['ActorPersona', 'Actor'], '') || (+pick(h, ['ActorId'], 0) === 0 ? 'System' : '');
            tl.appendChild(el('li', 'kc-tl-item', '<div class="kc-tl-top"><strong>' + esc(from ? (STAGE_LABEL[from] || from) + ' to ' : 'Added to ') + esc(STAGE_LABEL[to] || to) + '</strong> <span class="kc-dim">' + esc(niceDate(pick(h, ['CreatedAt'], ''))) + (actor ? ' by ' + esc(actor) : '') + '</span></div>'
                + votes + (pick(h, ['Comment'], '') ? '<div class="kc-tl-c">' + esc(pick(h, ['Comment'], '')) + '</div>' : '')));
        });
        if (!tl.children.length) { tl.appendChild(el('li', 'kc-dim', 'Nothing yet.')); }
        p.appendChild(tl);
        // notes
        p.appendChild(el('h3', 'kc-sec', 'Notes'));
        var nl = el('div', 'kc-notes');
        (j.notes || []).forEach(function (n) {
            var nid = +pick(n, ['NoteId'], 0);
            var mine = +pick(n, ['AuthorId'], 0) === C.userId;
            var d = el('div', 'kc-note', '<div class="kc-note-top"><strong>' + esc(pick(n, ['AuthorPersona', 'Author'], 'Someone')) + '</strong> <span class="kc-dim">' + esc(niceDate(pick(n, ['CreatedAt'], ''))) + '</span></div><div class="kc-note-b">' + esc(pick(n, ['Body'], '')) + '</div>');
            if (mine || CAN_MANAGE) {
                var del = el('button', 'kc-link-btn', 'Delete');
                del.type = 'button';
                del.addEventListener('click', function () {
                    if (del.getAttribute('data-armed') !== '1') { del.setAttribute('data-armed', '1'); del.textContent = 'Click again to delete'; return; }
                    api('note_delete', { NoteId: nid }, true).then(function () { openPanel(id); }).catch(function (e) { toast(e.message, true); });
                });
                d.appendChild(del);
            }
            nl.appendChild(d);
        });
        if (!nl.children.length) { nl.appendChild(el('div', 'kc-dim', CAN_MANAGE ? 'No notes.' : 'Notes are visible to the Circle\'s officers only.')); }
        p.appendChild(nl);
        if (CAN_MANAGE) {
            var ta = el('textarea', 'kc-input');
            ta.rows = 3; ta.maxLength = 4000; ta.placeholder = 'Add a note for the Circle...';
            ta.setAttribute('aria-label', 'New note');
            var add = el('button', 'kc-btn kc-btn-primary', 'Add note');
            add.type = 'button';
            add.addEventListener('click', function () {
                if (!ta.value.trim()) { return; }
                add.disabled = true;
                api('note_add', { CandidateId: id, Body: ta.value }, true).then(function () { openPanel(id); }).catch(function (e) { add.disabled = false; toast(e.message, true); });
            });
            p.appendChild(ta);
            p.appendChild(add);
        }
    }

    /* ═══════════════ SETTINGS ═══════════════ */
    /* g: group. Attendance and Standing decide who is eligible on the Roster; Candidates shapes the pipeline. */
    var CFG_GROUPS = [
        { g: 'attendance', l: 'Attendance', hint: 'How much a knight must have signed in to count as eligible.' },
        { g: 'standing', l: 'Standing', hint: 'What else a knight needs to count as eligible.' },
        { g: 'candidates', l: 'Candidates', hint: 'Who is suggested for the Watchlist, and who can see the pipeline.' }
    ];
    var CFG_FIELDS = [
        { g: 'attendance', k: 'min_signins', t: 'num', l: 'Minimum sign-ins', min: 0, max: 52, tip: 'How many a knight needs inside the window.' },
        { g: 'attendance', k: 'window_months', t: 'num', l: 'Window (months)', min: 1, max: 24, tip: 'How far back to count.' },
        { g: 'attendance', k: 'signin_mode', t: 'sel', l: 'Count', o: [['count', 'Every sign-in'], ['days', 'Distinct days'], ['weeks', 'Distinct weeks']], tip: 'What counts as one.' },
        { g: 'attendance', k: 'signin_scope', t: 'sel', l: 'Where sign-ins count', o: [['kingdom', 'In this kingdom'], ['anywhere', 'Anywhere']] },
        { g: 'attendance', k: 'online_mode', t: 'sel', l: 'Online sign-ins', o: [['kingdom_setting', 'As the kingdom counts them'], ['include', 'Count them'], ['exclude', 'Do not count them']] },
        { g: 'attendance', k: 'include_principalities', t: 'bool', l: 'Include principalities', tip: 'Count the kingdom\'s principalities as part of it.' },
        { g: 'standing', k: 'require_dues', t: 'bool', l: 'Require paid dues' },
        { g: 'standing', k: 'dues_scope', t: 'sel', l: 'Where dues count', o: [['kingdom', 'In this kingdom'], ['anywhere', 'Anywhere']], parent: 'require_dues' },
        { g: 'standing', k: 'require_waiver', t: 'bool', l: 'Require a signed waiver' },
        { g: 'standing', k: 'require_residence', t: 'bool', l: 'Require living in this kingdom', tip: 'Off lets visiting knights who sign in here count as eligible.' },
        { g: 'standing', k: 'min_knight_months', t: 'num', l: 'Minimum months as a knight', min: 0, max: 600 },
        { g: 'standing', k: 'use_kingdom_voting_rules', t: 'bool', l: 'Also apply the kingdom\'s voting rules', tip: 'Only has an effect if the kingdom has its own voting rules stored.' },
        { g: 'candidates', k: 'watchlist_min_rank', t: 'num', l: 'Suggest players from ladder rank', min: 1, max: 12, tip: 'Players at or above this rank on a knight ladder are suggested for the Watchlist.' },
        { g: 'candidates', k: 'officers_see_pipeline', t: 'bool', l: 'Kingdom officers can see Candidates', tip: 'Off hides it from officers who can only edit the kingdom. The monarchy, resident knights and the Circle\'s officers always see it.' }
    ];
    function cfgControl(fd, c) {
        var id = 'kc-cfg-' + fd.k;
        var dis = CAN_MANAGE ? '' : ' disabled';
        var hintId = fd.tip ? id + '-hint' : '';
        var desc = hintId ? ' aria-describedby="' + hintId + '"' : '';
        var hint = hintId ? '<div class="kc-field-hint" id="' + hintId + '">' + esc(fd.tip) + '</div>' : '';
        var lab = '<label class="kc-label" for="' + id + '">' + esc(fd.l) + '</label>';
        if (fd.t === 'num') {
            return lab + '<input class="kc-input" type="number" id="' + id + '" name="' + fd.k + '" min="' + fd.min + '" max="' + fd.max + '" value="' + esc(c[fd.k]) + '"' + desc + dis + '>' + hint;
        }
        if (fd.t === 'sel') {
            return lab + '<select class="kc-input" id="' + id + '" name="' + fd.k + '"' + desc + dis + '>' + fd.o.map(function (o) { return '<option value="' + o[0] + '"' + (String(c[fd.k]) === o[0] ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('') + '</select>' + hint;
        }
        return '<label class="kc-check"><input type="checkbox" id="' + id + '" name="' + fd.k + '"' + (+c[fd.k] ? ' checked' : '') + desc + dis + '> ' + esc(fd.l) + '</label>' + hint;
    }
    function renderConfig() {
        var f = $('kc-config-form');
        var c = C.config;
        f.innerHTML = '';
        CFG_GROUPS.forEach(function (grp) {
            var fs = el('fieldset', 'kc-group');
            fs.appendChild(el('legend', 'kc-group-title', esc(grp.l)));
            fs.appendChild(el('p', 'kc-hint kc-group-hint', esc(grp.hint)));
            var grid = el('div', 'kc-grid');
            CFG_FIELDS.forEach(function (fd) {
                if (fd.g !== grp.g || fd.parent) { return; }
                var row = el('div', 'kc-field' + (fd.t === 'bool' ? ' kc-field-bool' : ''), cfgControl(fd, c));
                // A setting that only matters when this box is ticked sits under it, disabled while unticked.
                CFG_FIELDS.forEach(function (child) {
                    if (child.parent === fd.k) { row.appendChild(el('div', 'kc-field kc-sub', cfgControl(child, c))); }
                });
                grid.appendChild(row);
            });
            fs.appendChild(grid);
            f.appendChild(fs);
        });
        CFG_FIELDS.forEach(function (child) {
            if (!child.parent || !CAN_MANAGE) { return; }
            var box = $('kc-cfg-' + child.parent), dep = $('kc-cfg-' + child.k);
            var sync = function () { dep.disabled = !box.checked; dep.closest('.kc-sub').classList.toggle('is-off', !box.checked); };
            box.addEventListener('change', sync);
            sync();
        });
        var cv = el('div', 'kc-field kc-field-caveat');
        cv.innerHTML = '<label class="kc-label" for="kc-cfg-caveat">Note shown with the roster</label><textarea class="kc-input" id="kc-cfg-caveat" name="caveat" rows="3" maxlength="1000" aria-describedby="kc-cfg-caveat-hint"' + (CAN_MANAGE ? '' : ' disabled') + '>' + esc(c.caveat || '') + '</textarea>'
            + '<div class="kc-field-hint" id="kc-cfg-caveat-hint">Shown above the roster. Use it for rules the numbers cannot capture.</div>';
        f.appendChild(cv);
        if (CAN_MANAGE) {
            var btn = el('button', 'kc-btn kc-btn-primary', 'Save settings');
            btn.type = 'submit';
            var st = el('span', 'kc-save-st');
            st.setAttribute('role', 'status');
            f.appendChild(btn);
            f.appendChild(st);
            f.onsubmit = function (e) {
                e.preventDefault();
                var p = {};
                // Read every control directly, disabled ones too, so a nested setting keeps its saved value.
                CFG_FIELDS.forEach(function (fd) {
                    var i = $('kc-cfg-' + fd.k);
                    p[fd.k] = fd.t === 'bool' ? (i.checked ? 1 : 0) : i.value;
                });
                p.caveat = $('kc-cfg-caveat').value;
                btn.disabled = true;
                st.textContent = '';
                api('config_save', p, true).then(function (j) {
                    btn.disabled = false;
                    if (j.config) { C.config = j.config; }
                    toast('Settings saved.');
                    // Both must be recomputed under the new rules; each reloads when its tab is next opened.
                    loaded.roster = loaded.pipeline = false;
                    if (document.querySelector('.kc-tab[data-tab="roster"]').classList.contains('is-active')) { loaded.roster = true; loadRoster(); }
                }).catch(function (er) { btn.disabled = false; st.textContent = er.message; st.className = 'kc-save-st is-error'; toast(er.message, true); });
            };
        }
    }

    function loadOfficers() {
        var box = $('kc-officers');
        box.innerHTML = '<div class="kc-dim">Loading...</div>';
        api('admins', {}, false).then(function (j) { renderOfficers(j.admins || []); })
            .catch(function (e) { box.innerHTML = ''; box.appendChild(el('div', 'kc-msg is-error', esc(e.message))); });
    }
    function renderOfficers(admins) {
        var box = $('kc-officers');
        box.innerHTML = '';
        var kingdom = C.kingdomName || 'this kingdom';
        var gmok = null;
        admins.forEach(function (a) { if (a.Role === 'gmok') { gmok = a; } });
        var list = el('div', 'kc-officer-list');
        admins.forEach(function (a) {
            var isG = a.Role === 'gmok';
            var row = el('div', 'kc-officer', '<span class="kc-badge ' + (isG ? 'kc-b-gmok' : 'kc-b-dep') + '">' + (isG ? 'Guildmaster of Knights' : 'Deputy') + '</span> ' + playerLink(a.MundaneId, a.Persona)
                + (a.Lapsed ? ' <span class="kc-badge kc-b-away">No access: ' + esc(a.Lapsed) + '</span>' : ''));
            if (isG ? CAN_APPOINT : CAN_DEPUTIZE) {
                var rm = el('button', 'kc-link-btn', 'Remove');
                rm.type = 'button';
                rm.setAttribute('aria-label', 'Remove ' + (a.Persona || 'this officer') + ' as ' + (isG ? 'Guildmaster of Knights' : 'deputy'));
                rm.addEventListener('click', function () {
                    var who = esc(a.Persona || 'This player');
                    confirmDialog({
                        title: isG ? 'Remove the Guildmaster of Knights?' : 'Remove this deputy?',
                        html: isG
                            ? '<p><strong>' + who + '</strong> will no longer be Guildmaster of Knights in ' + esc(kingdom) + '.</p><p>They lose the officer\'s view of the Candidates board and can no longer move candidates or change the rules, unless another office gives them that access. The Circle will have no Guildmaster until a new one is named.</p>'
                            : '<p><strong>' + who + '</strong> will no longer be a deputy of the Circle of Knights in ' + esc(kingdom) + '.</p><p>They lose the officer\'s view of the Candidates board and can no longer move candidates, unless another office gives them that access.</p>',
                        okLabel: isG ? 'Remove Guildmaster' : 'Remove deputy',
                        danger: true,
                        returnTo: rm,
                        onOk: function (done) {
                            api('admin_remove', { CircleAdminId: a.CircleAdminId }, true)
                                .then(function (j) { closeModal(); toast((a.Persona || 'Officer') + ' removed.'); renderOfficers(j.admins || []); })
                                .catch(function (e) { done(e.message); });
                        }
                    });
                });
                row.appendChild(rm);
            }
            list.appendChild(row);
        });
        if (!admins.length) { list.appendChild(el('div', 'kc-dim', 'No Guildmaster or deputies named yet.')); }
        box.appendChild(list);
        if (CAN_APPOINT || CAN_DEPUTIZE) {
            var picked = null;
            var add = el('div', 'kc-officer-add');
            var pk = picker(function (p) { picked = p; }, CAN_APPOINT ? 'Search players to appoint...' : 'Search players to add as deputy...');
            pk.querySelector('input').setAttribute('aria-label', CAN_APPOINT ? 'Player to appoint' : 'Player to add as deputy');
            var pickErr = el('div', 'kc-sg-err kc-officer-err', '');
            pickErr.setAttribute('role', 'alert');
            pickErr.hidden = true;
            var needPick = function () {
                if (picked) { pickErr.hidden = true; return true; }
                pickErr.textContent = 'Search for a player and pick one from the list.';
                pickErr.hidden = false;
                pk.querySelector('input').focus();
                return false;
            };
            add.appendChild(pk);
            if (CAN_APPOINT) {
                var g = el('button', 'kc-btn kc-btn-primary', 'Make Guildmaster (GMoK)');
                g.type = 'button';
                g.addEventListener('click', function () {
                    if (!needPick()) { return; }
                    var p = picked;
                    var who = '<strong>' + esc(p.Persona) + '</strong>';
                    var same = gmok && +gmok.MundaneId === +p.MundaneId;
                    var html = same
                        ? '<p>' + who + ' is already Guildmaster of Knights in ' + esc(kingdom) + '. Nothing will change.</p>'
                        : '<p>' + who + ' will become Guildmaster of Knights in ' + esc(kingdom) + '.</p>'
                          + (gmok
                              ? '<p>This replaces the current Guildmaster, <strong>' + esc(gmok.Persona) + '</strong>, who will no longer be a Circle officer: they lose the officer\'s view of the Candidates board unless another office gives it to them. You can add them back as a deputy afterwards.</p>'
                              : '<p>The Circle has no Guildmaster at the moment.</p>')
                          + '<p>The Guildmaster sees the whole Candidates board, moves candidates, changes these rules and can name deputies. They must already hold a knighthood. If they are a deputy now, they stop being one.</p>';
                    confirmDialog({
                        title: same ? 'Already Guildmaster' : 'Make ' + p.Persona + ' Guildmaster?',
                        html: html,
                        okLabel: same ? null : 'Make Guildmaster',
                        danger: false,
                        returnTo: g,
                        onOk: same ? null : function (done) {
                            api('gmok_set', { MundaneId: p.MundaneId }, true)
                                .then(function (j) { closeModal(); toast(p.Persona + ' is now Guildmaster of Knights.'); renderOfficers(j.admins || []); })
                                .catch(function (e) { done(e.message); });
                        }
                    });
                });
                add.appendChild(g);
            }
            if (CAN_DEPUTIZE) {
                var d = el('button', 'kc-btn', 'Add deputy');
                d.type = 'button';
                d.addEventListener('click', function () {
                    if (!needPick()) { return; }
                    d.disabled = true;
                    api('deputy_add', { MundaneId: picked.MundaneId }, true)
                        .then(function (j) { toast(picked.Persona + ' added as a deputy.'); renderOfficers(j.admins || []); })
                        .catch(function (e) { d.disabled = false; toast(e.message, true); });
                });
                add.appendChild(d);
            }
            add.appendChild(pickErr);
            box.appendChild(add);
            if (!CAN_APPOINT) {
                box.appendChild(el('p', 'kc-hint', 'You can add and remove deputies. Only the kingdom\'s monarchy (or an ORK admin) can name or replace the Guildmaster.'));
            }
        } else {
            box.appendChild(el('p', 'kc-hint', 'Only the kingdom\'s monarchy (or an ORK admin) can name the Guildmaster, and they or the Guildmaster can name deputies.'));
        }
    }

    /* ── boot ────────────────────────────────────────────── */
    if (!CAN_MANAGE) {
        var addb = $('kc-add-cand');
        if (addb) { addb.remove(); }
    }
    showTab(C.tab || 'roster', false);
})();
