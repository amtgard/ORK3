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
        selected: 0,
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
    function currentHolders(n) { return (n.holders || []).filter(function (h) { return !h.scheduled; }); }
    function scheduledHolders(n) { return (n.holders || []).filter(function (h) { return h.scheduled; }); }

    /* ---------------- tree ---------------- */

    function nodeHtml(n) {
        var hasKids = n.children && n.children.length;
        var collapsed = !!state.collapsed[n.id];
        var derived = n.holder_mode === 'officer';
        var cls = 'os-node' + (n.editable ? '' : ' os-readonly') + (state.selected === n.id ? ' os-selected' : '');
        var h = '<li role="treeitem"' + (hasKids ? ' aria-expanded="' + (collapsed ? 'false' : 'true') + '"' : '') + '>';
        h += '<div class="' + cls + '" data-id="' + n.id + '" tabindex="0">';
        if (hasKids) {
            h += '<button type="button" class="os-toggle" data-act="toggle" aria-label="' + (collapsed ? 'Expand' : 'Collapse') + '">'
               + '<i class="fas fa-chevron-' + (collapsed ? 'right' : 'down') + '"></i></button>';
        } else {
            h += '<span class="os-toggle-spacer"></span>';
        }
        h += '<div class="os-node-main"><span class="os-node-title">' + esc(n.title) + '</span>';
        var bn = bodyName(n.body_id);
        if (bn) h += '<span class="os-badge os-badge-body">' + esc(bn) + '</span>';
        if (derived) {
            h += '<span class="os-badge os-badge-derived"><i class="fas fa-crown"></i> From ORK officers</span>';
            h += '<span class="os-node-count">' + (n.monarch ? esc(n.monarch.persona) : 'Vacant') + '</span>';
        } else {
            var cur = currentHolders(n).length, sch = scheduledHolders(n).length;
            h += '<span class="os-node-count">' + cur + (cur === 1 ? ' holder' : ' holders')
               + (sch ? ' &middot; ' + sch + ' scheduled' : '') + '</span>';
        }
        if (n.can_edit_subtree) h += '<span class="os-badge os-badge-flag"><i class="fas fa-user-shield"></i> Delegates subtree</span>';
        if (n.public_office) h += '<span class="os-badge os-badge-public"><i class="fas fa-landmark"></i> Public office</span>';
        if (!n.editable) h += '<span class="os-badge os-badge-ro"><i class="fas fa-lock"></i> Read-only</span>';
        h += '</div><div class="os-node-actions">';
        if (n.can_add_children) h += '<button type="button" class="os-icon-btn" data-act="add" data-tip="Add a seat beneath" aria-label="Add a seat beneath"><i class="fas fa-plus"></i></button>';
        if (n.editable) {
            h += '<button type="button" class="os-icon-btn" data-act="edit" data-tip="Edit seat" aria-label="Edit seat"><i class="fas fa-pen"></i></button>';
            if (!derived) h += '<button type="button" class="os-icon-btn" data-act="move" data-tip="Move under another seat" aria-label="Move seat"><i class="fas fa-arrows-alt"></i></button>';
            if (derived) {
                // Monarch seats mirror ORK officer data: never deleted here.
            } else if (holdsMonarchSeat(n)) {
                h += '<span class="os-icon-btn os-danger os-disabled" data-tip="A Monarch seat sits beneath this one, and Monarch seats cannot be deleted or moved." aria-disabled="true"><i class="fas fa-trash-alt"></i></span>';
            } else {
                h += '<button type="button" class="os-icon-btn os-danger" data-act="delete" data-tip="Delete seat" aria-label="Delete seat"><i class="fas fa-trash-alt"></i></button>';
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
            return '<li><span>' + esc(b.name) + '<span class="os-body-slug">' + esc(b.slug) + '</span></span>'
                + '<button type="button" class="os-icon-btn" data-body="' + b.body_id + '" data-tip="Edit body" aria-label="Edit body ' + esc(b.name) + '"><i class="fas fa-pen"></i></button></li>';
        }).join('');
    }

    /* ---------------- holders panel ---------------- */

    var CONTACT = { none: 'None', seat: 'Seat address', personal: 'Own email' };

    function ensureTable() {
        if (dt || !$ || !$.fn || !$.fn.dataTable) return dt;
        dt = $('#os-holders-table').DataTable({
            data: [],
            paging: false,
            info: false,
            searching: true,
            order: [[1, 'desc']],
            autoWidth: false,
            language: { emptyTable: 'No holders.', zeroRecords: 'No matching holders.', search: 'Filter:' },
            columns: [
                { data: 'persona', render: function (d, type, h) {
                    if (type !== 'display') return d;
                    return '<a class="os-holder-name" href="' + esc(C.uir + 'Player/profile/' + h.mundane_id) + '">' + esc(d) + '</a>'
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
                { targets: 'os-col-actions', orderable: false, searchable: false, className: 'dt-right' },
                { targets: 'os-col-contact', searchable: false }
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
        var title = gid('os-holders-title'), sub = gid('os-holders-sub');
        var toggle = gid('os-view-toggle'), assign = gid('os-assign');
        var area = gid('os-holders-area'), mon = gid('os-monarch');
        var note = gid('os-history-note');
        var truncated = !!(n && n.holder_mode !== 'officer' && state.view === 'history' && n.history_truncated);
        if (note) {
            note.style.display = truncated ? '' : 'none';
            note.textContent = truncated
                ? 'Showing the ' + (n.history || []).length + ' most recently ended terms. Older terms are kept but not listed here.'
                : '';
        }
        if (!n) {
            state.selected = 0;
            title.textContent = 'Holders';
            sub.textContent = 'Select a seat to see its holders.';
            toggle.style.display = 'none'; assign.style.display = 'none';
            area.style.display = 'none'; mon.style.display = 'none';
            return;
        }
        title.textContent = n.title;
        var bn = bodyName(n.body_id);
        sub.textContent = (bn ? bn + ' · ' : '') + (n.editable ? 'You can edit this seat.' : 'Read-only for you.');
        if (n.holder_mode === 'officer') {
            toggle.style.display = 'none'; assign.style.display = 'none'; area.style.display = 'none';
            mon.style.display = '';
            mon.innerHTML = '<div class="os-monarch"><i class="fas fa-crown"></i><div>'
                + (n.monarch
                    ? '<a class="os-holder-name" href="' + esc(C.uir + 'Player/profile/' + n.monarch.mundane_id) + '">' + esc(n.monarch.persona) + '</a>'
                      + '<span class="os-holder-sub">Monarch of ' + esc(n.monarch.kingdom_name) + '</span>'
                    : '<span class="os-holder-name">No current Monarch on record</span>')
                + '</div><span class="os-badge os-badge-derived" style="margin-left:auto"><i class="fas fa-crown"></i> From ORK officers</span></div>'
                + '<p class="os-card-sub" style="margin:8px 0 0">This seat is derived: its holder comes from ORK officer data and cannot be assigned here.</p>';
            return;
        }
        mon.style.display = 'none';
        toggle.style.display = '';
        area.style.display = '';
        assign.style.display = n.editable ? '' : 'none';
        Array.prototype.forEach.call(toggle.querySelectorAll('[data-view]'), function (b) {
            b.classList.toggle('rp-view-btn-active', b.getAttribute('data-view') === state.view);
        });
        var rows = state.view === 'history' ? (n.history || []) : (n.holders || []);
        var t = ensureTable();
        if (t) {
            t.settings()[0].oLanguage.sEmptyTable = state.view === 'history' ? 'No past holders.' : 'Nobody holds this seat.';
            t.clear().rows.add(rows).draw();
        }
    }

    function renderAll() {
        reindex();
        if (state.selected && !seat(state.selected)) state.selected = 0;
        if (!state.selected && state.order.length) {
            // Start on the first seat the actor can edit, else the first seat.
            for (var i = 0; i < state.order.length; i++) {
                if (seat(state.order[i]).editable) { state.selected = state.order[i]; break; }
            }
            if (!state.selected) state.selected = state.order[0];
        }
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
        if (e.key !== 'Escape' || !openStack.length) return;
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
        if (!row) return;
        var id = parseInt(row.getAttribute('data-id'), 10), n = seat(id);
        if (!n) return;
        var btn = e.target.closest('[data-act]');
        var act = btn ? btn.getAttribute('data-act') : '';
        if (act === 'toggle') { state.collapsed[id] = !state.collapsed[id]; renderTree(); return; }
        if (act === 'add') { openSeat(id, null); return; }
        if (act === 'edit') { openSeat(0, n); return; }
        if (act === 'move') { openMove(n); return; }
        if (act === 'delete') { askDelete(n); return; }
        if (state.selected !== id) {
            state.selected = id; state.view = 'current'; renderTree(); renderHolders();
            // Stacked layout: the holders panel sits below the whole tree.
            if (window.matchMedia && window.matchMedia('(max-width: 900px)').matches) {
                gid('os-holders-card').scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
        }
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
    gid('os-holders-table').addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-hact]') : null;
        if (!b) return;
        var h = findHolder(parseInt(b.getAttribute('data-hid'), 10));
        if (!h) return;
        if (b.getAttribute('data-hact') === 'edit') openHolder(h); else openVacate(h);
    });

    renderAll();
})();
