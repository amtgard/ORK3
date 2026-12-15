/*
 * Battle game library page: progressive enhancement of the server-rendered filter form.
 * The form works without this file. Here: submit shortly after typing stops or a control changes,
 * remember the "My constraints" switches and offer them next time (never apply them silently),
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
        }, 400);
    });
    try {
        if (q && window.sessionStorage.getItem(REFOCUS)) {
            window.sessionStorage.removeItem(REFOCUS);
            q.focus();
            q.setSelectionRange(q.value.length, q.value.length);
        }
    } catch (e) { /* storage may be blocked */ }
    form.addEventListener('change', function (e) {
        if (e.target && e.target.getAttribute('list')) return; // a tag being typed; the blur submits
        submit();
    });

    // Remember the constraints that were on when the form went out (never wipe them by unticking all).
    form.addEventListener('submit', function () {
        var on = checkedConstraints();
        if (on.length) C.storeConstraints(storage(), on);
    });

    // Offer, never apply: shown only when the URL carries no constraint and some are remembered.
    var offer = document.getElementById('bgl-use-constraints');
    var remembered = C.storedConstraints(storage());
    var inUrl = Object.keys(C.constraintsFromQuery(window.location.search));
    if (offer && remembered.length && !inUrl.length) {
        var names = [];
        remembered.forEach(function (name) {
            var cb = form.elements[name];
            var label = cb && cb.parentNode ? cb.parentNode.textContent.replace(/\s+/g, ' ').trim() : name;
            names.push(label);
        });
        var listEl = document.getElementById('bgl-use-constraints-list');
        if (listEl) listEl.textContent = names.join(', ');
        offer.hidden = false;
        var details = document.getElementById('bgl-constraints');
        if (details) details.open = true;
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
    (function matchMyField() {
        var wrap = document.getElementById('bgl-match-field');
        var select = document.getElementById('bgl-match-select');
        var note = document.getElementById('bgl-match-note');
        if (!wrap || !select) return;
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
                if (on.length) submit();
            });
        });
    })();
})();
