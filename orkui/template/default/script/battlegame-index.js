/*
 * Battle game library page: progressive enhancement of the server-rendered filter form.
 * The form works without this file. Here: submit shortly after typing stops in the search box, and when one of the two quick
 * switches is ticked (everything in the Filters drawer waits for Apply, which counts what changed; WCAG 3.2.2), remember the "My constraints" switches and offer them next time (never apply them silently),
 * and suggest tags from BattleGameAjax/tags. Pure helpers live in battlegame-core.js (BglCore).
 */
(function () {
    'use strict';
    var cfg = window.BglConfig || {};
    var C = window.BglCore;
    var form = document.getElementById('bgl-filter-form');
    if (!C || !form) return;

    var timer = null;
    function submit() {
        clearTimeout(timer);
        if (form.requestSubmit) form.requestSubmit(); else form.submit();
    }

    function storage() {
        try { return window.localStorage; } catch (e) { return null; }
    }

    function checkedConstraints() {
        return C.CONSTRAINT_SWITCHES.filter(function (name) {
            var cb = form.elements[name];
            return cb && cb.checked;
        });
    }

    var q = document.getElementById('bgl-q');
    var REFOCUS = 'bgl-refocus';
    if (q) q.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () {
            // The submit reloads the page; remember to put the caret back in the search box afterwards.
            try { window.sessionStorage.setItem(REFOCUS, '1'); } catch (e) { /* storage may be blocked */ }
            submit();
        }, 700);
    });
    try {
        if (q && window.sessionStorage.getItem(REFOCUS)) {
            window.sessionStorage.removeItem(REFOCUS);
            q.focus();
            q.setSelectionRange(q.value.length, q.value.length);
        }
    } catch (e) { /* storage may be blocked */ }
    // The tag box submits when you leave it, and only if its text changed since you entered it (Enter submits natively).
    var tagAtFocus = null;
    form.addEventListener('focusin', function (e) {
        if (e.target && e.target.getAttribute && e.target.getAttribute('list')) tagAtFocus = e.target.value;
    });
    form.addEventListener('focusout', function (e) {
        var t = e.target;
        if (!t || !t.getAttribute || !t.getAttribute('list') || tagAtFocus === null) return;
        var changed = t.value !== tagAtFocus;
        tagAtFocus = null;
        if (changed) submit();
    });
    var drawer = document.getElementById('bgl-filters');
    // The two quick switches beside the search row apply at once.
    ['no_archery', 'youth'].forEach(function (name) {
        var cb = form.elements[name];
        if (cb) cb.addEventListener('change', submit);
    });
    // In the drawer, checkboxes, radios and selects never submit on change: a keyboard or screen-reader user would be thrown back to the top of
    // the page after every tick, and arrow keys on a closed select would reload on the first press. The Apply button says how
    // many controls differ from what the page loaded with.
    var applyBtn = form.querySelector('.bgl-filter-buttons button[type="submit"]');
    var applyLabel = applyBtn ? applyBtn.textContent : 'Apply';
    var status = document.createElement('span');
    status.className = 'bgl-apply-status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    if (applyBtn && applyBtn.parentNode) applyBtn.parentNode.appendChild(status);
    function controlState(el) { return el.type === 'checkbox' || el.type === 'radio' ? (el.checked ? '1' : '0') : el.value; }
    var initial = [];
    Array.prototype.forEach.call(form.elements, function (el) {
        if (drawer && drawer.contains(el) && el.name && el.type !== 'submit' && el.type !== 'button' && el.type !== 'hidden') initial.push([el, controlState(el)]);
    });
    function changedCount() {
        return initial.filter(function (p) { return controlState(p[0]) !== p[1]; }).length;
    }
    function refreshApply() {
        if (!applyBtn) return;
        var n = changedCount();
        applyBtn.textContent = n ? applyLabel + ' (' + n + ' changed)' : applyLabel;
        status.textContent = n ? n + (n === 1 ? ' filter changed. Apply to update the list.' : ' filters changed. Apply to update the list.') : '';
        form.classList.toggle('bgl-has-changes', n > 0);
    }
    form.addEventListener('change', function (e) {
        if (e.target && e.target.getAttribute('list')) return; // a tag being typed; leaving the box submits (focusout above)
        if (e.target && e.target.id === 'bgl-match-select') return; // Match my field submits itself once the field's rules are read
        refreshApply();
    });
    // After a reload, put focus back on the control that was last used (the search box has its own REFOCUS above).
    var REFOCUS_CTL = 'bgl-refocus-control';
    form.addEventListener('submit', function () {
        var a = document.activeElement;
        if (a && a !== document.body && form.contains(a) && a.id && a.id !== 'bgl-q') {
            try { window.sessionStorage.setItem(REFOCUS_CTL, a.id); } catch (e) { /* storage may be blocked */ }
        }
    });
    try {
        var ctlId = window.sessionStorage.getItem(REFOCUS_CTL);
        if (ctlId) {
            window.sessionStorage.removeItem(REFOCUS_CTL);
            var back = document.getElementById(ctlId);
            if (back && form.contains(back)) {
                // A control inside the drawer cannot take focus while the drawer is closed.
                for (var up = back.parentNode; up && up !== form; up = up.parentNode) {
                    if (up.tagName === 'DETAILS') up.open = true;
                }
                back.focus();
            }
        }
    } catch (e) { /* storage may be blocked */ }

    // Remember the constraints that were on when the form went out (never wipe them by unticking all).
    form.addEventListener('submit', function () {
        var on = checkedConstraints();
        if (on.length) C.storeConstraints(storage(), on);
    });

    // Offer, never apply: shown only when the URL carries no constraint and some are remembered.
    var offer = document.getElementById('bgl-use-constraints');
    var remembered = C.storedConstraints(storage()).filter(function (name) { return !!form.elements[name]; });
    var inUrl = Object.keys(C.constraintsFromQuery(window.location.search));
    if (offer && remembered.length && !inUrl.length) {
        var names = [];
        remembered.forEach(function (name) {
            var cb = form.elements[name];
            var label = cb.parentNode ? cb.parentNode.textContent.replace(/\s+/g, ' ').trim() : name;
            names.push(label);
        });
        var listEl = document.getElementById('bgl-use-constraints-list');
        if (listEl) listEl.textContent = names.join(', ');
        offer.hidden = false;
        document.getElementById('bgl-use-constraints-btn').addEventListener('click', function () {
            remembered.forEach(function (name) { var cb = form.elements[name]; if (cb) cb.checked = true; });
            submit();
        });
        var forget = document.getElementById('bgl-forget-constraints');
        if (forget) forget.addEventListener('click', function () {
            C.storeConstraints(storage(), []);
            offer.hidden = true;
        });
    }

    // Tag suggestions for the last comma-separated word.
    var tagInput = document.getElementById('bgl-tag');
    var tagList = document.getElementById('bgl-tag-list');
    var tagTimer = null;
    if (tagInput && tagList) {
        tagInput.addEventListener('input', function () {
            clearTimeout(tagTimer);
            tagTimer = setTimeout(function () {
                var parts = tagInput.value.split(',');
                var last = parts.pop().trim();
                if (last.length < 2) { tagList.textContent = ''; return; }
                var before = parts.map(function (s) { return s.trim(); }).filter(Boolean);
                var fd = new FormData();
                fd.append('prefix', last);
                fetch(cfg.uir + 'BattleGameAjax/tags', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' } })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        tagList.textContent = '';
                        if (!j || j.status !== 0) return;
                        j.tags.forEach(function (t) {
                            var o = document.createElement('option');
                            o.value = before.concat([t.tag]).join(', ');
                            o.label = t.tag + ' (' + t.count + ')';
                            tagList.appendChild(o);
                        });
                    }).catch(function () { /* suggestions are optional */ });
            }, 250);
        });
    }

    // ---------------------------------------------------------------- Match my field (phase 6)
    // Picking a field switches on the "My constraints" its hard site rules imply, says which, and applies them. Nothing else changes.
    // The drawer is opened (again after the reload) so the person sees what was set.
    (function matchMyField() {
        var wrap = document.getElementById('bgl-match-field');
        var select = document.getElementById('bgl-match-select');
        var note = document.getElementById('bgl-match-note');
        if (!wrap || !select) return;
        var OPEN = 'bgl-open-filters';
        try {
            if (drawer && window.sessionStorage.getItem(OPEN)) {
                window.sessionStorage.removeItem(OPEN);
                drawer.open = true;
            }
        } catch (e) { /* storage may be blocked */ }
        var MAP = { no_projectiles: 'no_archery', no_thrown: 'nothing_thrown', no_siege: 'no_siege', no_stakes: 'nothing_staked' };
        var LABEL = { no_archery: 'No archery or thrown weapons', nothing_thrown: 'Nothing thrown', no_siege: 'No siege weapons', nothing_staked: 'Nothing staked in the ground' };
        function post(action, data) {
            var fd = new FormData();
            Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
            return fetch(cfg.uir + 'BattleGameAjax/' + action, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).catch(function () { return { status: 1 }; });
        }
        post('field_list', { scope: 'all' }).then(function (r) {
            if (r.status !== 0 || !(r.rows || []).length) return;
            r.rows.forEach(function (f) {
                var o = document.createElement('option');
                o.value = f.id;
                o.textContent = f.name;
                select.appendChild(o);
            });
            wrap.hidden = false;
        });
        select.addEventListener('change', function () {
            if (!select.value) { note.textContent = ''; return; }
            post('field_get', { id: select.value }).then(function (r) {
                if (r.status !== 0) { note.textContent = 'Could not read that field.'; return; }
                var on = [];
                (r.field.rules || []).forEach(function (rule) {
                    var name = MAP[rule.rule], cb = name && form.elements[name];
                    if (cb) { cb.checked = true; on.push(LABEL[name]); }
                    if (rule.rule === 'max_players' && rule.value_int && form.elements.players) { form.elements.players.value = rule.value_int; on.push('Fits ' + rule.value_int + ' players'); }
                });
                note.textContent = on.length ? 'Switched on: ' + on.join(', ') + '.' : 'This field has no rules that limit a game, so nothing was switched on.';
                if (!on.length) return;
                if (drawer) drawer.open = true;
                try { window.sessionStorage.setItem(OPEN, '1'); } catch (e) { /* storage may be blocked */ }
                submit();
            });
        });
    })();
    function creditPost(action, data) {
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch(cfg.uir + 'BattleGameAjax/' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' } })
            .then(function (r) { return r.json(); }).catch(function () { return { status: 1, error: 'Network problem. Try again.' }; });
    }

    // ---------------------------------------------------------------- credits that name the viewer (review gatekeeper-18)

    document.querySelectorAll('.bgl-my-credit[data-credit-id]').forEach(function (box) {
        var creditId = box.getAttribute('data-credit-id');
        var statusEl = box.querySelector('.bgl-status');
        box.querySelectorAll('.bgl-credit-act').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var act = btn.getAttribute('data-act') === 'confirm' ? 'confirm' : 'remove';
                var run = function () {
                    btn.disabled = true;
                    if (statusEl) statusEl.textContent = act === 'confirm' ? 'Confirming...' : 'Removing...';
                    creditPost('credit_' + act, { credit_id: creditId }).then(function (r) {
                        if (r && r.status === 0) { window.location.reload(); return; }
                        btn.disabled = false;
                        if (statusEl) statusEl.textContent = r && r.csrf ? 'Your session expired. Reload the page and try again.' : ((r && r.error) || 'Could not save. Try again.');
                    });
                };
                if (act === 'confirm' || !window.orkConfirm) { run(); return; }
                window.orkConfirm({ title: 'Remove your credit?', body: "Your name comes off this game. Its keepers can see in the game's history that you removed it.", confirmLabel: 'Remove', danger: true }).then(function (ok) {
                    if (ok) run();
                });
            });
        });
    });
})();
