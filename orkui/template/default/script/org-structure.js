/* ============================================================
   Org Structure admin tool (Admin/orgstructure)

   Loaded only by revised-frontend/Admin_orgstructure.tpl, which sets
   window.OsConfig first; without it this file does nothing.

   Writes: POST, form-encoded, to Admin/ajax/org_* with the page's CSRF
   token in X-CSRF-Token. Responses are {ok, error?, ...}; errors are shown
   inline (no native alert/confirm/prompt). After every successful write the
   forest is re-read from Admin/ajax/org_forest and the page re-rendered.

   The server is the gate (OrgManage); this file only hides controls the
   actor cannot use. Admin-only fields are not even in the DOM for delegates.
   ============================================================ */
(function () {
    'use strict';

    var C = window.OsConfig;
    if (!C) return;

    var $ = window.jQuery;
    var state = {
        forest: C.forest || [],
        bodies: C.bodies || [],
        index: {},          // seat id -> {node, parentId, depth}
        order: [],          // seat ids in tree order
        collapsed: {},
        selected: 0,        // seat shown in the holders dock (0 = dock closed)
        dockMin: false,
        view: 'current'
    };
    var dt = null;
    var DEBOUNCE = (typeof AUTOCOMPLETE_DEBOUNCE_MS === 'number') ? AUTOCOMPLETE_DEBOUNCE_MS : 250;

    function gid(id) { return document.getElementById(id); }

    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    function fmtDate(iso) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
        if (!m) return '';
        return MONTHS[parseInt(m[2], 10) - 1] + ' ' + parseInt(m[3], 10) + ', ' + m[1];
    }
    /* The server's org date (OrgStore::Today()), never the browser clock: the
       server decides who is current, so badges and defaults must agree. */
    function todayIso() {
        return C.today || '';
    }

    /* ---------------- tooltips ----------------
       One fixed-position tip for every [data-tip] in the tool: above the
       trigger, flipped below when there is no room, and clamped to the
       viewport so it never clips at the screen edges or inside the grid. */
    var tip = document.createElement('div');
    tip.className = 'os-tip';
    tip.id = 'os-tip';
    tip.setAttribute('role', 'tooltip');
    document.body.appendChild(tip);
    var tipFor = null;
    function tipShow(el) {
        var text = el.getAttribute('data-tip');
        if (!text) return;
        tipFor = el;
        tip.textContent = text;
        tip.style.left = '0px'; tip.style.top = '0px';
        tip.classList.add('os-tip-show');
        var r = el.getBoundingClientRect(), t = tip.getBoundingClientRect();
        var vw = document.documentElement.clientWidth, vh = document.documentElement.clientHeight, m = 8, gap = 6;
        var left = r.left + r.width / 2 - t.width / 2;
        left = Math.max(m, Math.min(left, vw - t.width - m));
        var top = r.top - t.height - gap;
        if (top < m) top = r.bottom + gap;                     // no room above: go below
        if (top + t.height > vh - m) top = Math.max(m, vh - t.height - m);
        tip.style.left = Math.round(left) + 'px';
        tip.style.top = Math.round(top) + 'px';
        el.setAttribute('aria-describedby', 'os-tip');
    }
    function tipHide() {
        if (tipFor) tipFor.removeAttribute('aria-describedby');
        tipFor = null;
        tip.classList.remove('os-tip-show');
    }
    function tipTarget(e) {
        var el = e.target && e.target.closest ? e.target.closest('[data-tip]') : null;
        return el && gid('os-root').contains(el) ? el : null;
    }
    document.addEventListener('mouseover', function (e) {
        var el = tipTarget(e);
        if (el === tipFor) return;
        if (el) tipShow(el); else tipHide();
    });
    document.addEventListener('focusin', function (e) { var el = tipTarget(e); if (el) tipShow(el); else tipHide(); });
    document.addEventListener('focusout', tipHide);
    document.addEventListener('mousedown', tipHide, true);
    window.addEventListener('scroll', tipHide, true);
    window.addEventListener('resize', tipHide);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && tipFor) tipHide(); });

    /* ---------------- messages ---------------- */

    function showMsg(el, text, ok) {
        if (!el) return;
        el.textContent = text || '';
        el.classList.toggle('os-msg-error', !ok);
        el.classList.toggle('os-msg-ok', !!ok);
        el.classList.toggle('os-show', !!text);
    }
    function pageMsg(text, ok) {
        var el = gid('os-page-msg');
        showMsg(el, text, ok);
        if (text && el.scrollIntoView) el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    /* ---------------- transport ---------------- */

    function withScope(data) {
        var out = {};
        Object.keys(data || {}).forEach(function (k) { out[k] = data[k]; });
        out.scope_type = C.scope.type;
        out.scope_id = String(C.scope.id);
        return out;
    }

    function post(action, data) {
        var body = new URLSearchParams();
        var d = withScope(data);
        Object.keys(d).forEach(function (k) {
            if (d[k] !== undefined && d[k] !== null) body.append(k, String(d[k]));
        });
        return fetch(C.uir + 'Admin/ajax/' + action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-CSRF-Token': C.csrf
            },
            body: body.toString()
        }).then(function (r) { return r.json(); })
          .catch(function () { return { ok: false, error: 'The request failed. Check your connection and try again.' }; })
          .then(function (r) {
              if (!r || typeof r !== 'object') return { ok: false, error: 'Unexpected response from the server.' };
              if (r.ok === undefined && r.error) r.ok = false;   // e.g. {status:5, error:'Not logged in'}
              return r;
          });
    }

    function refresh() {
        var url = C.uir + 'Admin/ajax/org_forest&scope_type=' + encodeURIComponent(C.scope.type) + '&scope_id=' + encodeURIComponent(C.scope.id);
        return fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (r) {
                if (!r || !r.ok) { pageMsg((r && r.error) || 'Could not reload the org structure.', false); return; }
                state.forest = r.forest || [];
                state.bodies = r.bodies || [];
                renderAll();
            })
            .catch(function () { pageMsg('Could not reload the org structure. Reload the page.', false); });
    }

    /* ---------------- index / lookups ---------------- */

    function reindex() {
        state.index = {};
        state.order = [];
        (function walk(list, parentId, depth) {
            (list || []).forEach(function (n) {
                state.index[n.id] = { node: n, parentId: parentId, depth: depth };
                state.order.push(n.id);
                walk(n.children, n.id, depth + 1);
            });
        })(state.forest, 0, 0);
    }
    function seat(id) { var e = state.index[id]; return e ? e.node : null; }
    function bodyName(id) {
        for (var i = 0; i < state.bodies.length; i++) {
            if (state.bodies[i].body_id === id) return state.bodies[i].name;
        }
        return '';
    }
    /* Each body gets a hue from a fixed palette, by body_id order, so a body
       keeps its colour when others are added or re-sorted. */
    var BODY_HUES = [215, 160, 270, 28, 335, 95, 190, 48, 0, 245];
    // Pill lightness per hue, so white pill text clears 4.5:1 on every hue.
    var BODY_PILL_L = { 160: 27, 95: 27, 190: 30, 48: 29 };
    function bodyVars(id) {
        var h = bodyHue(id);
        return h === null ? '' : '--os-bh:' + h + ';--os-bl:' + (BODY_PILL_L[h] || 34) + '%';
    }
    function bodyHue(id) {
        var ids = state.bodies.map(function (b) { return b.body_id; }).sort(function (a, b) { return a - b; });
        var i = ids.indexOf(id);
        return i < 0 ? null : BODY_HUES[i % BODY_HUES.length];
    }
    function isDescendant(rootId, id) {
        var e = state.index[id];
        while (e && e.parentId) {
            if (e.parentId === rootId) return true;
            e = state.index[e.parentId];
        }
        return false;
    }
    function holdsMonarchSeat(n) {
        return (n.children || []).some(function (c) { return c.holder_mode === 'officer' || holdsMonarchSeat(c); });
    }
    /* Seats whose holders are managed in the dock: not derived (Monarch) seats,
       not top-level seats. */
    function hasHolderDock(n) {
        var e = n && state.index[n.id];
        return !!(e && e.parentId && n.holder_mode !== 'officer');
    }
    function currentHolders(n) { return (n.holders || []).filter(function (h) { return !h.scheduled; }); }
    function scheduledHolders(n) { return (n.holders || []).filter(function (h) { return h.scheduled; }); }

    /* ---------------- tree ---------------- */

    /* Holders column: every current holder by name, scheduled ones marked with
       a clock; derived seats show the kingdom's current Monarch. */
    var HOLDER_LIMIT = 4;
    /* Small out-tab link to a player's ORK profile (opens a new tab). */
    function profileLink(mundaneId, persona) {
        var id = parseInt(mundaneId, 10) || 0;
        if (!id) return '';
        var label = 'Open ' + persona + '\'s ORK profile in a new tab';
        return '<a class="os-plink" href="' + esc(C.uir + 'Player/profile/' + id) + '" target="_blank" rel="noopener"'
            + ' data-tip="' + esc(label) + '" aria-label="' + esc(label) + '">'
            + '<i class="fas fa-external-link-alt" aria-hidden="true"></i></a>';
    }
    function holdersCellHtml(n, topLevel) {
        if (n.holder_mode === 'officer') {
            return '<span class="os-holder"><span class="os-hname os-hname-derived" data-tip="From ORK officers: the kingdom\'s current Monarch">'
                + '<i class="fas fa-crown" aria-hidden="true"></i> '
                + (n.monarch ? esc(n.monarch.persona) + '</span>' + profileLink(n.monarch.mundane_id, n.monarch.persona)
                             : '<span class="os-vacant">Vacant</span></span>') + '</span>';
        }
        var list = currentHolders(n).map(function (h) {
                return '<span class="os-holder"><span class="os-hname">' + esc(h.persona) + '</span>' + profileLink(h.mundane_id, h.persona) + '</span>';
            })
            .concat(scheduledHolders(n).map(function (h) {
                return '<span class="os-holder"><span class="os-hname os-hname-sched" data-tip="Scheduled: starts ' + esc(fmtDate(h.start_date)) + '">'
                    + '<i class="far fa-clock" aria-hidden="true"></i> ' + esc(h.persona) + '</span>' + profileLink(h.mundane_id, h.persona) + '</span>';
            }));
        if (!list.length) return topLevel ? '' : '<span class="os-vacant">Vacant</span>';
        var more = list.length - HOLDER_LIMIT;
        if (more > 1) list = list.slice(0, HOLDER_LIMIT).concat('<span class="os-hmore">+' + more + ' more</span>');
        return list.join('');
    }

    function flagCell(on, icon, tip) {
        return on ? '<span class="os-flag" data-tip="' + tip + '"><i class="fas fa-' + icon + '" aria-hidden="true"></i><span class="os-sr">' + tip + '</span></span>' : '';
    }

    function nodeHtml(n) {
        var hasKids = n.children && n.children.length;
        var collapsed = !!state.collapsed[n.id];
        var derived = n.holder_mode === 'officer';
        var depth = state.index[n.id] ? state.index[n.id].depth : 0;
        var topLevel = depth === 0;
        var cls = 'os-node' + (topLevel ? ' os-node-top' : '') + (n.editable ? '' : ' os-readonly') + (state.selected === n.id ? ' os-selected' : '');
        var h = '<li role="treeitem" aria-level="' + (depth + 1) + '"' + (hasKids ? ' aria-expanded="' + (collapsed ? 'false' : 'true') + '"' : '') + '>';
        var bv = bodyVars(n.body_id);
        if (bv) cls += ' os-tinted';
        h += '<div class="' + cls + '" data-id="' + n.id + '" tabindex="0" style="--os-depth:' + depth + (bv ? ';' + bv : '') + '">';

        // Seat
        h += '<div class="os-cell os-c-seat">';
        if (hasKids) {
            h += '<button type="button" class="os-toggle" data-act="toggle" aria-label="' + (collapsed ? 'Expand' : 'Collapse') + ' ' + esc(n.title) + '">'
               + '<i class="fas fa-chevron-' + (collapsed ? 'right' : 'down') + '"></i></button>';
        } else {
            h += '<span class="os-toggle-spacer"></span>';
        }
        h += '<span class="os-node-title">' + esc(n.title) + '</span>';
        if (!n.editable) h += '<span class="os-ro" data-tip="Read-only for you"><i class="fas fa-lock" aria-hidden="true"></i><span class="os-sr">Read-only</span></span>';
        h += '</div>';

        // Body, holders, flags
        var bn = bodyName(n.body_id);
        h += '<div class="os-cell os-c-body"' + (bn ? ' data-tip="' + esc(bn) + '"' : '') + '>'
            + (bn ? '<span class="os-body-pill">' + esc(bn) + '</span>' : '') + '</div>';
        h += '<div class="os-cell os-c-holders">' + holdersCellHtml(n, topLevel) + '</div>';
        h += '<div class="os-cell os-c-flag">' + flagCell(n.public_office, 'landmark', 'Public office') + '</div>';
        h += '<div class="os-cell os-c-flag">' + flagCell(n.can_edit_subtree, 'user-shield', 'Delegates subtree') + '</div>';

        // Actions
        h += '<div class="os-cell os-node-actions">';
        if (hasHolderDock(n)) {
            var hl = n.editable ? 'Manage holders' : 'View holders';
            h += '<button type="button" class="os-icon-btn os-holders-btn' + (state.selected === n.id ? ' os-active' : '') + '" data-act="holders" data-tip="' + hl + '" aria-label="' + hl + ' of ' + esc(n.title) + '"'
               + (state.selected === n.id ? ' aria-pressed="true"' : '') + '><i class="fas fa-user-plus"></i></button>';
        }
        if (n.can_add_children) h += '<button type="button" class="os-icon-btn" data-act="add" data-tip="Add a seat beneath" aria-label="Add a seat beneath ' + esc(n.title) + '"><i class="fas fa-plus"></i></button>';
        if (n.editable) {
            h += '<button type="button" class="os-icon-btn" data-act="edit" data-tip="Edit seat" aria-label="Edit ' + esc(n.title) + '"><i class="fas fa-pen"></i></button>';
            if (!derived) h += '<button type="button" class="os-icon-btn" data-act="move" data-tip="Move under another seat" aria-label="Move ' + esc(n.title) + '"><i class="fas fa-arrows-alt"></i></button>';
            if (derived) {
                // Monarch seats mirror ORK officer data: never deleted here.
            } else if (holdsMonarchSeat(n)) {
                h += '<span class="os-icon-btn os-danger os-disabled" data-tip="A Monarch seat sits beneath this one, and Monarch seats cannot be deleted or moved." aria-disabled="true"><i class="fas fa-trash-alt"></i></span>';
            } else {
                h += '<button type="button" class="os-icon-btn os-danger" data-act="delete" data-tip="Delete seat" aria-label="Delete ' + esc(n.title) + '"><i class="fas fa-trash-alt"></i></button>';
            }
        }
        h += '</div></div>';
        if (hasKids && !collapsed) {
            h += '<ul role="group">' + n.children.map(nodeHtml).join('') + '</ul>';
        }
        return h + '</li>';
    }

    function renderTree() {
        var el = gid('os-tree');
        if (!state.forest.length) {
            el.innerHTML = '<li class="os-empty">' + (C.isAdmin
                ? 'No seats yet. Create a body, then add a top-level seat.'
                : 'There are no seats you can manage yet.') + '</li>';
            return;
        }
        el.innerHTML = state.forest.map(nodeHtml).join('');
    }

    function renderBodies() {
        var el = gid('os-body-list');
        if (!el) return;
        if (!state.bodies.length) { el.innerHTML = '<li><span class="os-card-sub">No bodies yet.</span></li>'; return; }
        el.innerHTML = state.bodies.map(function (b) {
            return '<li style="' + bodyVars(b.body_id) + '"><span class="os-body-swatch" aria-hidden="true"></span><span class="os-body-label">' + esc(b.name) + '<span class="os-body-slug">' + esc(b.slug) + '</span></span>'
                + '<button type="button" class="os-icon-btn" data-body="' + b.body_id + '" data-tip="Edit body" aria-label="Edit body ' + esc(b.name) + '"><i class="fas fa-pen"></i></button></li>';
        }).join('');
    }

    /* ---------------- holders panel ---------------- */

    var CONTACT = { none: 'None', seat: 'Seat address', personal: 'Own email' };

    function ensureTable() {
        if (dt || !$ || !$.fn || !$.fn.dataTable) return dt;
        dt = $('#os-holders-table').DataTable({
            data: [],
            // A seat has a handful of holders: no filter or sort chrome; rows
            // arrive pre-sorted (newest term first) from renderHolders().
            paging: false,
            info: false,
            searching: false,
            ordering: false,
            autoWidth: false,
            dom: 't',
            language: { emptyTable: 'No holders.' },
            columns: [
                { data: 'persona', render: function (d, type, h) {
                    if (type !== 'display') return d;
                    return '<a class="os-holder-name" href="' + esc(C.uir + 'Player/profile/' + h.mundane_id) + '">' + esc(d) + '</a>'
                        + profileLink(h.mundane_id, d)
                        + (h.bio ? '<span class="os-holder-sub">' + esc(h.bio.length > 80 ? h.bio.slice(0, 80) + '…' : h.bio) + '</span>' : '');
                } },
                { data: 'start_date', render: function (d, type) { return type === 'display' ? esc(fmtDate(d)) : d; } },
                { data: 'end_date', render: function (d, type) {
                    if (type !== 'display') return d || '9999-12-31';
                    return d ? esc(fmtDate(d)) : '<span class="os-card-sub">Open</span>';
                } },
                { data: 'contact_mode', render: function (d) { return esc(CONTACT[d] || d); } },
                { data: null, render: function (d, type, h) {
                    var s = statusOf(h);
                    if (type !== 'display') return s;
                    if (s === 'scheduled') return '<span class="os-badge os-badge-scheduled"><i class="far fa-clock"></i> Scheduled</span>';
                    if (s === 'ended') return '<span class="os-badge os-badge-ended">Ended</span>';
                    return '<span class="os-badge os-badge-current">Current</span>';
                } },
                { data: null, render: function (d, type, h) {
                    if (type !== 'display') return '';
                    var n = seat(state.selected);
                    if (!n || !n.editable) return '';
                    var b = '<div class="os-row-actions">'
                        + '<button type="button" class="os-icon-btn" data-hact="edit" data-hid="' + h.holder_id + '" data-tip="Edit term, contact, photo or bio" aria-label="Edit holder"><i class="fas fa-pen"></i></button>';
                    if (statusOf(h) !== 'ended') {
                        b += '<button type="button" class="os-icon-btn os-danger" data-hact="vacate" data-hid="' + h.holder_id + '" data-tip="End this term (history is kept)" aria-label="End term"><i class="fas fa-user-minus"></i></button>';
                    }
                    return b + '</div>';
                } }
            ],
            columnDefs: [
                { targets: 'os-col-actions', className: 'dt-right' }
            ]
        });
        return dt;
    }

    function statusOf(h) {
        if (h.scheduled) return 'scheduled';
        if (h.end_date && h.end_date < todayIso()) return 'ended';
        return 'current';
    }

    function findHolder(id) {
        var n = seat(state.selected);
        if (!n) return null;
        var all = (n.holders || []).concat(n.history || []);
        for (var i = 0; i < all.length; i++) if (all[i].holder_id === id) return all[i];
        return null;
    }

    function renderHolders() {
        var n = seat(state.selected);
        var dock = gid('os-dock');
        gid('os-root').classList.toggle('os-has-dock', !!(n && hasHolderDock(n)) && !state.dockMin);
        if (!n || !hasHolderDock(n)) {
            state.selected = 0;
            dock.hidden = true;
            dock.classList.remove('os-dock-open');
            return;
        }
        var wasHidden = dock.hidden;
        dock.hidden = false;
        dock.classList.toggle('os-dock-min', state.dockMin);
        gid('os-dock-body').hidden = state.dockMin;
        var minBtn = gid('os-dock-min');
        minBtn.setAttribute('aria-expanded', state.dockMin ? 'false' : 'true');
        minBtn.setAttribute('aria-label', state.dockMin ? 'Expand' : 'Minimise');
        minBtn.innerHTML = '<i class="fas fa-' + (state.dockMin ? 'chevron-up' : 'minus') + '"></i>';
        if (wasHidden) {
            // next frame so the slide-up transition runs
            requestAnimationFrame(function () { dock.classList.add('os-dock-open'); });
        }

        var title = gid('os-holders-title'), sub = gid('os-holders-sub');
        var toggle = gid('os-view-toggle'), assign = gid('os-assign');
        var note = gid('os-history-note');
        var truncated = !!(state.view === 'history' && n.history_truncated);
        note.style.display = truncated ? '' : 'none';
        note.textContent = truncated
            ? 'Showing the ' + (n.history || []).length + ' most recently ended terms. Older terms are kept but not listed here.'
            : '';
        title.textContent = n.title;
        var bn = bodyName(n.body_id);
        sub.textContent = (bn ? bn + ' · ' : '') + (n.editable ? 'You can edit this seat.' : 'Read-only for you.');
        assign.style.display = n.editable ? '' : 'none';
        Array.prototype.forEach.call(toggle.querySelectorAll('[data-view]'), function (b) {
            b.classList.toggle('rp-view-btn-active', b.getAttribute('data-view') === state.view);
        });
        var hist = state.view === 'history';
        var key = hist ? 'end_date' : 'start_date';
        var rows = (hist ? (n.history || []) : (n.holders || [])).slice().sort(function (a, b) {
            return String(b[key] || '9999-12-31') < String(a[key] || '9999-12-31') ? -1 : 1;
        });
        var empty = !rows.length;
        gid('os-holders-area').hidden = empty;
        gid('os-dock-empty').hidden = !empty;
        gid('os-dock-empty-text').textContent = hist ? 'No past holders.'
            : (n.editable ? 'Nobody holds this seat yet. Use Assign holder to add someone.' : 'Nobody holds this seat.');
        var t = ensureTable();
        if (t) t.clear().rows.add(rows).draw();
    }

    var dockReturn = null;   // element to refocus when the dock closes
    function openDock(id, trigger) {
        var same = state.selected === id;
        state.selected = id;
        state.dockMin = false;
        if (!same) state.view = 'current';
        dockReturn = trigger || null;
        renderTree();
        renderHolders();
        setTimeout(function () { var c = gid('os-dock-close'); if (c) c.focus(); }, 30);
    }
    function closeDock() {
        var id = state.selected;
        state.selected = 0;
        renderTree();
        renderHolders();
        var back = dockReturn && document.body.contains(dockReturn) ? dockReturn
            : document.querySelector('.os-node[data-id="' + id + '"] [data-act="holders"]');
        dockReturn = null;
        if (back && back.focus) back.focus();
    }

    function renderAll() {
        reindex();
        if (state.selected && !hasHolderDock(seat(state.selected))) state.selected = 0;
        renderTree();
        renderBodies();
        renderHolders();
    }

    /* ---------------- modals ---------------- */

    var openStack = [];
    function openModal(id, focusId) {
        var o = gid(id);
        o.classList.add('os-open');
        openStack.push(o);
        Array.prototype.forEach.call(o.querySelectorAll('.os-msg'), function (m) { showMsg(m, ''); });
        setTimeout(function () {
            var f = focusId ? gid(focusId) : o.querySelector('input:not([type=hidden]), select, textarea, button.os-btn-primary');
            if (f && f.focus) f.focus();
        }, 30);
    }
    function closeModal(o) {
        o = o || openStack[openStack.length - 1];
        if (!o) return;
        o.classList.remove('os-open');
        openStack = openStack.filter(function (x) { return x !== o; });
        var ac = o.querySelector('.kn-ac-results');
        if (ac) ac.classList.remove('kn-ac-open');
    }
    Array.prototype.forEach.call(document.querySelectorAll('.os-overlay'), function (o) {
        o.addEventListener('click', function (e) {
            if (e.target === o || (e.target.closest && e.target.closest('[data-os-close]'))) closeModal(o);
        });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (!openStack.length) {
            var dk = gid('os-dock');
            if (!dk.hidden && dk.contains(document.activeElement)) closeDock();
            return;
        }
        var ac = document.querySelector('.os-overlay.os-open .kn-ac-results.kn-ac-open');
        if (ac) { ac.classList.remove('kn-ac-open'); return; }
        closeModal();
    });

    function busy(btn, on) { if (btn) btn.disabled = !!on; }

    /* Run a write; on success close the modal, refresh, and say so. */
    function submit(btn, msgEl, action, data, okText, overlay) {
        busy(btn, true);
        return post(action, data).then(function (r) {
            busy(btn, false);
            if (!r.ok) { showMsg(msgEl, r.error || 'That could not be saved.', false); return null; }
            if (overlay) closeModal(overlay);
            if (okText) pageMsg(okText, true);
            return refresh().then(function () { return r; });
        });
    }

    /* ---- confirm (in-page; never window.confirm) ---- */
    var confirmFn = null;
    // Destructive confirms arm for ARM_SECONDS before the button can be pressed.
    var ARM_SECONDS = 3, armTimer = null;
    function askConfirm(title, html, okLabel, fn, arm) {
        var ok = gid('os-confirm-ok'), label = okLabel || 'Delete';
        gid('os-confirm-title').textContent = title;
        gid('os-confirm-text').innerHTML = html;
        confirmFn = fn;
        if (armTimer) { clearInterval(armTimer); armTimer = null; }
        if (arm) {
            var left = ARM_SECONDS;
            ok.disabled = true;
            ok.setAttribute('aria-disabled', 'true');
            ok.textContent = label + ' (' + left + ')';
            armTimer = setInterval(function () {
                left -= 1;
                if (left > 0) { ok.textContent = label + ' (' + left + ')'; return; }
                clearInterval(armTimer); armTimer = null;
                ok.disabled = false;
                ok.removeAttribute('aria-disabled');
                ok.textContent = label;
            }, 1000);
        } else {
            ok.disabled = false;
            ok.removeAttribute('aria-disabled');
            ok.textContent = label;
        }
        openModal('os-confirm-overlay', arm ? null : 'os-confirm-ok');
    }
    gid('os-confirm-ok').addEventListener('click', function () { if (confirmFn) confirmFn(this); });

    /* ---- seat add / edit ---- */
    var seatForm = gid('os-seat-form');
    var seatEditing = null;   // node when editing, null when adding

    function fillBodySelect(selected) {
        var sel = gid('os-seat-body');
        if (!sel) return;
        sel.innerHTML = state.bodies.map(function (b) {
            return '<option value="' + b.body_id + '"' + (b.body_id === selected ? ' selected' : '') + '>' + esc(b.name) + '</option>';
        }).join('');
    }
    function fillKingdomSelect(selected) {
        var sel = gid('os-seat-kingdom');
        if (!sel) return;
        sel.innerHTML = '<option value="">Choose a kingdom</option>' + (C.kingdoms || []).map(function (k) {
            return '<option value="' + k.kingdom_id + '"' + (k.kingdom_id === selected ? ' selected' : '') + '>' + esc(k.name) + '</option>';
        }).join('');
    }
    function syncModeFields() {
        var mode = gid('os-seat-mode');
        if (!mode) return;
        var officer = mode.value === 'officer';
        gid('os-seat-kingdom-row').style.display = officer ? '' : 'none';
        var flag = gid('os-seat-flag');
        flag.disabled = officer;
        if (officer) flag.checked = false;
    }
    if (gid('os-seat-mode')) gid('os-seat-mode').addEventListener('change', syncModeFields);

    function openSeat(parentId, editNode) {
        seatEditing = editNode || null;
        var n = editNode;
        seatForm.reset();
        seatForm.elements.seat_id.value = n ? n.id : '';
        var pid = n ? (state.index[n.id] ? state.index[n.id].parentId : 0) : parentId;
        seatForm.elements.parent_seat_id.value = pid || '';
        var parent = seat(pid);
        gid('os-seat-parent-row').style.display = n ? 'none' : '';
        gid('os-seat-parent-label').textContent = parent ? parent.title : 'Nobody (top-level seat)';
        gid('os-seat-title').textContent = n ? 'Edit seat' : 'Add seat';
        seatForm.elements.title.value = n ? n.title : '';
        seatForm.elements.sort.value = n ? n.sort : 0;
        seatForm.elements.contact_email.value = n && n.contact_email ? n.contact_email : '';
        if (C.isAdmin) {
            var bodyId = n ? n.body_id : (parent ? parent.body_id : (state.bodies[0] ? state.bodies[0].body_id : 0));
            fillBodySelect(bodyId);
            gid('os-seat-mode').value = n ? n.holder_mode : 'manual';
            fillKingdomSelect(n ? n.officer_kingdom_id : null);
            // A Monarch seat keeps its link to ORK officer data (the server refuses changes too).
            var locked = !!(n && n.holder_mode === 'officer');
            gid('os-seat-mode').disabled = locked;
            if (gid('os-seat-kingdom')) gid('os-seat-kingdom').disabled = locked;
            gid('os-seat-flag').checked = !!(n && n.can_edit_subtree);
            gid('os-seat-public').checked = !!(n && n.public_office);
            syncModeFields();
        }
        openModal('os-seat-overlay', 'os-seat-title-input');
    }

    gid('os-seat-save').addEventListener('click', function () {
        var f = seatForm.elements, n = seatEditing;
        var d = { title: f.title.value.trim(), sort: f.sort.value || '0', contact_email: f.contact_email.value.trim() };
        if (!d.title) { showMsg(gid('os-seat-msg'), 'A seat needs a title.', false); return; }
        if (n) d.seat_id = n.id; else if (f.parent_seat_id.value) d.parent_seat_id = f.parent_seat_id.value;
        if (C.isAdmin) {
            var mode = gid('os-seat-mode').value;
            var admin = {
                body_id: parseInt(gid('os-seat-body').value, 10) || 0,
                holder_mode: mode,
                officer_role: mode === 'officer' ? 'Monarch' : '',
                officer_kingdom_id: mode === 'officer' ? (parseInt(gid('os-seat-kingdom').value, 10) || '') : '',
                can_edit_subtree: gid('os-seat-flag').checked ? 1 : 0,
                public_office: gid('os-seat-public').checked ? 1 : 0
            };
            if (!admin.body_id) { showMsg(gid('os-seat-msg'), 'Create a body first, then choose it here.', false); return; }
            if (mode === 'officer' && !admin.officer_kingdom_id) { showMsg(gid('os-seat-msg'), 'Choose the kingdom whose Monarch holds this seat.', false); return; }
            // On edit send only what changed, so an unchanged body on a seat
            // with children is not mistaken for a body change.
            var cur = n ? {
                body_id: n.body_id, holder_mode: n.holder_mode, officer_role: n.officer_role || '',
                officer_kingdom_id: n.officer_kingdom_id || '', can_edit_subtree: n.can_edit_subtree ? 1 : 0,
                public_office: n.public_office ? 1 : 0
            } : null;
            Object.keys(admin).forEach(function (k) {
                if (!cur || String(cur[k]) !== String(admin[k])) d[k] = admin[k];
            });
        }
        submit(this, gid('os-seat-msg'), 'org_saveseat', d, n ? 'Seat saved.' : 'Seat added.', gid('os-seat-overlay'))
            .then(function (r) { if (r && r.id && !n) state.selected = r.id; });
    });

    /* ---- move ---- */
    var moveSeatId = 0;
    function openMove(n) {
        moveSeatId = n.id;
        gid('os-move-name').textContent = n.title;
        var curParent = state.index[n.id].parentId;
        var opts = [];
        if (C.isAdmin) opts.push('<option value="0"' + (curParent === 0 ? ' selected' : '') + '>(Top level: reports to nobody)</option>');
        state.order.forEach(function (id) {
            var s = seat(id);
            if (id === n.id || isDescendant(n.id, id) || !s.can_add_children) return;
            var pad = new Array(state.index[id].depth + 1).join('— ');
            opts.push('<option value="' + id + '"' + (id === curParent ? ' selected' : '') + '>' + esc(pad + s.title) + '</option>');
        });
        gid('os-move-parent').innerHTML = opts.join('');
        openModal('os-move-overlay', 'os-move-parent');
    }
    gid('os-move-save').addEventListener('click', function () {
        var pid = parseInt(gid('os-move-parent').value, 10) || 0;
        submit(this, gid('os-move-msg'), 'org_moveseat', { seat_id: moveSeatId, parent_seat_id: pid }, 'Seat moved.', gid('os-move-overlay'));
    });

    /* ---- delete ---- */
    function askDelete(n) {
        function names(list) {
            var seen = {}, out = [];
            list.forEach(function (h) { if (!seen[h.mundane_id]) { seen[h.mundane_id] = 1; out.push(h.persona); } });
            return out;
        }
        function list(xs) {
            xs = xs.map(function (x) { return '<strong>' + esc(x) + '</strong>'; });
            return xs.length < 3 ? xs.join(' and ') : xs.slice(0, -1).join(', ') + ' and ' + xs[xs.length - 1];
        }
        var below = [], belowHolders = [];
        (function walk(kids) {
            (kids || []).forEach(function (c) { below.push(c); belowHolders = belowHolders.concat(currentHolders(c)); walk(c.children); });
        })(n.children);
        var own = names(currentHolders(n)), mine = {};
        currentHolders(n).forEach(function (h) { mine[h.mundane_id] = 1; });
        var others = names(belowHolders.filter(function (h) { return !mine[h.mundane_id]; }));
        var p = ['<p>Delete <strong>' + esc(n.title) + '</strong>? This cannot be undone.</p>'];
        if (own.length) {
            p.push('<p>This seat is occupied by ' + list(own) + '. Deleting it removes '
                + (own.length === 1 ? 'them' : 'them all') + ' from the seat and deletes the seat.</p>');
        }
        if (below.length) {
            p.push('<p>It has seats beneath it. This will also delete <strong>' + below.length + '</strong> '
                + (below.length === 1 ? 'seat' : 'seats') + ' and unseat <strong>' + others.length + '</strong> '
                + (others.length === 1 ? 'person' : 'people') + (others.length ? ' (' + list(others) + ')' : '') + '.</p>');
        }
        askConfirm('Delete seat', p.join(''), 'Delete seat', function (btn) {
            submit(btn, gid('os-confirm-msg'), 'org_deleteseat', { seat_id: n.id }, 'Seat deleted.', gid('os-confirm-overlay'));
        }, true);
    }

    /* ---- holders: assign / edit / vacate ---- */
    var hForm = gid('os-holder-form');
    var hEditing = null;
    var fpOpts = { altInput: true, altFormat: 'F j, Y', dateFormat: 'Y-m-d', allowInput: false };
    var fpStart = null, fpEnd = null, fpVacate = null;
    if (typeof flatpickr === 'function') {
        fpStart = flatpickr('#os-holder-start', fpOpts);
        fpEnd = flatpickr('#os-holder-end', fpOpts);
        fpVacate = flatpickr('#os-vacate-date', fpOpts);
    }
    function setDate(fp, input, v) {
        if (fp) { if (v) fp.setDate(v, false); else fp.clear(); } else { gid(input).value = v || ''; }
    }
    function getDate(input) { return (gid(input).value || '').trim(); }
    gid('os-holder-end-clear').addEventListener('click', function () { setDate(fpEnd, 'os-holder-end', ''); });

    function openHolder(h) {
        hEditing = h || null;
        hForm.reset();
        gid('os-holder-title').textContent = h ? 'Edit holder' : 'Assign holder';
        gid('os-holder-player-row').style.display = h ? 'none' : '';
        gid('os-holder-player-static').style.display = h ? '' : 'none';
        gid('os-holder-player-name').textContent = h ? h.persona : '';
        gid('os-holder-player').value = '';
        gid('os-holder-player-id').value = '';
        setDate(fpStart, 'os-holder-start', h ? h.start_date : todayIso());
        setDate(fpEnd, 'os-holder-end', h ? h.end_date : '');
        gid('os-holder-contact').value = h ? h.contact_mode : 'none';
        gid('os-holder-photo').value = h && h.photo_url ? h.photo_url : '';
        gid('os-holder-bio').value = h && h.bio ? h.bio : '';
        openModal('os-holder-overlay', h ? 'os-holder-contact' : 'os-holder-player');
    }

    gid('os-holder-save').addEventListener('click', function () {
        var btn = this, msg = gid('os-holder-msg');
        var start = getDate('os-holder-start'), end = getDate('os-holder-end');
        var opts = { contact_mode: gid('os-holder-contact').value, photo_url: gid('os-holder-photo').value.trim(), bio: gid('os-holder-bio').value.trim() };
        if (!start) { showMsg(msg, 'Choose a start date.', false); return; }
        if (end && end < start) { showMsg(msg, 'The end date cannot be before the start date.', false); return; }
        if (hEditing) {
            opts.holder_id = hEditing.holder_id;
            opts.start_date = start;
            opts.end_date = end;   // '' clears it
            submit(btn, msg, 'org_updateholder', opts, 'Holder updated.', gid('os-holder-overlay'));
            return;
        }
        var mid = parseInt(gid('os-holder-player-id').value, 10) || 0;
        if (!mid) { showMsg(msg, 'Search for the player and pick them from the list.', false); return; }
        opts.seat_id = state.selected;
        opts.mundane_id = mid;
        opts.start_date = start;
        if (end) opts.end_date = end;   // one request: the server validates both dates
        submit(btn, msg, 'org_assign', opts, 'Holder assigned.', gid('os-holder-overlay'));
    });

    var vacateId = 0;
    function openVacate(h) {
        vacateId = h.holder_id;
        gid('os-vacate-name').textContent = h.persona;
        var t = todayIso();
        setDate(fpVacate, 'os-vacate-date', h.start_date > t ? h.start_date : t);
        openModal('os-vacate-overlay', 'os-vacate-save');
    }
    gid('os-vacate-save').addEventListener('click', function () {
        var d = getDate('os-vacate-date');
        if (!d) { showMsg(gid('os-vacate-msg'), 'Choose the last day in the seat.', false); return; }
        submit(this, gid('os-vacate-msg'), 'org_vacate', { holder_id: vacateId, end_date: d }, 'Term ended.', gid('os-vacate-overlay'));
    });

    /* ---- player search: global (seats are org-wide), custom kn-ac-results ---- */
    (function () {
        var input = gid('os-holder-player'), hidden = gid('os-holder-player-id'), results = gid('os-holder-player-results');
        var timer = null, ctrl = null;
        function close() { results.classList.remove('kn-ac-open'); }
        function open() { tnPositionAcFixed(input, results); results.classList.add('kn-ac-open'); }
        function items() { return Array.prototype.slice.call(results.querySelectorAll('.kn-ac-item')); }
        function pick(item) {
            input.value = item.getAttribute('data-name');
            hidden.value = item.getAttribute('data-id');
            close();
        }
        input.addEventListener('input', function () {
            hidden.value = '';
            var term = input.value.trim();
            clearTimeout(timer);
            if (ctrl) { ctrl.abort(); ctrl = null; }
            if (term.length < 2) { close(); results.innerHTML = ''; return; }
            timer = setTimeout(function () {
                ctrl = (typeof AbortController === 'function') ? new AbortController() : null;
                var url = C.uir + 'KingdomAjax/playersearch/0&scope=all&include_inactive=1&q=' + encodeURIComponent(term);
                fetch(url, { credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        ctrl = null;
                        if (!Array.isArray(data) || !data.length) {
                            results.innerHTML = '<div class="os-ac-none">No players found</div>';
                        } else {
                            results.innerHTML = data.map(function (p) {
                                return '<div class="kn-ac-item' + (p.Suspended ? ' kn-ac-suspended' : '') + '" tabindex="-1" data-id="' + (parseInt(p.MundaneId, 10) || 0)
                                    + '" data-name="' + esc(p.Persona || '') + '">' + esc(p.Persona || '')
                                    + ' <span class="os-ac-abbr">(' + esc(p.KAbbr || '') + ':' + esc(p.PAbbr || '') + ')</span></div>';
                            }).join('');
                        }
                        open();
                    })
                    .catch(function (e) { if (!e || e.name !== 'AbortError') close(); });
            }, DEBOUNCE);
        });
        results.addEventListener('mousedown', function (e) { e.preventDefault(); });
        results.addEventListener('click', function (e) {
            var item = e.target.closest ? e.target.closest('.kn-ac-item') : null;
            if (item) pick(item);
        });
        input.addEventListener('keydown', function (e) {
            if (!results.classList.contains('kn-ac-open')) return;
            var list = items();
            if (!list.length) return;
            var cur = list.findIndex(function (n) { return n.classList.contains('kn-ac-focused'); });
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                var next = cur < 0 ? (e.key === 'ArrowDown' ? 0 : list.length - 1) : (cur + (e.key === 'ArrowDown' ? 1 : -1) + list.length) % list.length;
                list.forEach(function (n) { n.classList.remove('kn-ac-focused'); });
                list[next].classList.add('kn-ac-focused');
                if (list[next].scrollIntoView) list[next].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter' && cur >= 0) {
                e.preventDefault();
                pick(list[cur]);
            }
        });
        document.addEventListener('click', function (e) {
            if (!input.contains(e.target) && !results.contains(e.target)) close();
        });
        var body = gid('os-holder-overlay');
        body.addEventListener('scroll', function () { if (results.classList.contains('kn-ac-open')) tnPositionAcFixed(input, results); }, true);
    })();

    /* ---- bodies (admin) ---- */
    var bodyForm = gid('os-body-form');
    function openBody(b) {
        bodyForm.reset();
        gid('os-body-title').textContent = b ? 'Edit body' : 'New body';
        bodyForm.elements.body_id.value = b ? b.body_id : '';
        bodyForm.elements.name.value = b ? b.name : '';
        bodyForm.elements.slug.value = b ? b.slug : '';
        bodyForm.elements.sort.value = b ? b.sort : 0;
        openModal('os-body-overlay', 'os-body-name');
    }
    if (bodyForm) {
        bodyForm.elements.name.addEventListener('input', function () {
            // Suggest a slug for a new body until the admin edits it.
            if (bodyForm.elements.body_id.value || bodyForm.elements.slug.getAttribute('data-touched')) return;
            bodyForm.elements.slug.value = this.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 160);
        });
        bodyForm.elements.slug.addEventListener('input', function () { this.setAttribute('data-touched', '1'); });
        gid('os-body-save').addEventListener('click', function () {
            var f = bodyForm.elements;
            var d = { name: f.name.value.trim(), slug: f.slug.value.trim(), sort: f.sort.value || '0' };
            if (f.body_id.value) d.body_id = f.body_id.value;
            if (!d.name || !d.slug) { showMsg(gid('os-body-msg'), 'A body needs a name and a slug.', false); return; }
            f.slug.removeAttribute('data-touched');
            submit(this, gid('os-body-msg'), 'org_savebody', d, f.body_id.value ? 'Body saved.' : 'Body created.', gid('os-body-overlay'));
        });
        gid('os-add-body').addEventListener('click', function () { bodyForm.elements.slug.removeAttribute('data-touched'); openBody(null); });
        gid('os-body-list').addEventListener('click', function (e) {
            var b = e.target.closest ? e.target.closest('[data-body]') : null;
            if (!b) return;
            var id = parseInt(b.getAttribute('data-body'), 10);
            for (var i = 0; i < state.bodies.length; i++) if (state.bodies[i].body_id === id) openBody(state.bodies[i]);
        });
    }

    /* ---- sync kingdoms (admin) ---- */
    if (gid('os-sync')) {
        gid('os-sync').addEventListener('click', function () {
            var btn = this;
            busy(btn, true);
            pageMsg('Syncing kingdom Monarch seats…', true);
            post('org_sync', {}).then(function (r) {
                busy(btn, false);
                var created = (r.created || []).length, orphaned = r.orphaned || [];
                if (!r.ok && !created && r.existing === undefined) { pageMsg(r.error || 'Sync failed.', false); return; }
                var text = 'Sync complete: ' + created + ' seat' + (created === 1 ? '' : 's') + ' created, '
                    + (r.existing || 0) + ' already present, ' + orphaned.length + ' orphaned'
                    + (orphaned.length ? ' (' + orphaned.map(function (o) { return o.title; }).join(', ') + ' — kingdom no longer active; review or delete).' : '.');
                if (r.error) text += ' ' + r.error;
                pageMsg(text, !!r.ok);
                return refresh();
            });
        });
    }
    if (gid('os-add-root')) gid('os-add-root').addEventListener('click', function () { openSeat(0, null); });

    /* ---------------- tree + table events ---------------- */

    gid('os-tree').addEventListener('click', function (e) {
        var row = e.target.closest ? e.target.closest('.os-node') : null;
        if (!row || e.target.closest('a[href]')) return;   // profile links open their own tab
        var id = parseInt(row.getAttribute('data-id'), 10), n = seat(id);
        if (!n) return;
        var btn = e.target.closest('[data-act]');
        var act = btn ? btn.getAttribute('data-act') : '';
        if (act === 'toggle') { state.collapsed[id] = !state.collapsed[id]; renderTree(); return; }
        if (act === 'holders') {
            if (state.selected === id && !state.dockMin) closeDock(); else openDock(id, btn);
            return;
        }
        if (act === 'add') { openSeat(id, null); return; }
        if (act === 'edit') { openSeat(0, n); return; }
        if (act === 'move') { openMove(n); return; }
        if (act === 'delete') { askDelete(n); return; }
        // A plain row click opens the dock for seats that have one.
        if (!btn && hasHolderDock(n) && state.selected !== id) openDock(id, row);
    });
    gid('os-tree').addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.classList && e.target.classList.contains('os-node')) {
            e.preventDefault();
            e.target.click();
        }
    });
    gid('os-expand-all').addEventListener('click', function () { state.collapsed = {}; renderTree(); });
    gid('os-collapse-all').addEventListener('click', function () {
        state.order.forEach(function (id) { var n = seat(id); if (n.children && n.children.length) state.collapsed[id] = true; });
        renderTree();
    });
    gid('os-view-toggle').addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-view]') : null;
        if (!b) return;
        state.view = b.getAttribute('data-view');
        renderHolders();
    });
    gid('os-assign').addEventListener('click', function () { openHolder(null); });
    gid('os-dock-close').addEventListener('click', closeDock);
    gid('os-dock-min').addEventListener('click', function () { state.dockMin = !state.dockMin; renderHolders(); });
    gid('os-dock-head').addEventListener('click', function (e) {
        // Gmail-style: clicking the title bar of a minimised dock restores it.
        if (state.dockMin && !(e.target.closest && e.target.closest('button'))) { state.dockMin = false; renderHolders(); }
    });
    gid('os-holders-table').addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-hact]') : null;
        if (!b) return;
        var h = findHolder(parseInt(b.getAttribute('data-hid'), 10));
        if (!h) return;
        if (b.getAttribute('data-hact') === 'edit') openHolder(h); else openVacate(h);
    });

    renderAll();
})();
