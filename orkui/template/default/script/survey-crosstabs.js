/* ============================================================
   ORK3 Survey — Crosstabs explorer  (survey-crosstabs.js)

   Survey/crosstabs/{id}: every change to the controls asks
   SurveyAjax/crosstab for the table and redraws it. The page address
   carries the whole request (#x=<json>), so a table can be reloaded,
   linked, or opened from the results page with its filters and split.

   Hidden columns arrive with no numbers at all; nothing here works one out.
   ============================================================ */
(function () {
    'use strict';

    var CFG = window.SvxConfig;
    if (!CFG || !window.SvSplit) { return; }

    function $(id) { return document.getElementById(id); }
    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function all(sel) { return Array.prototype.slice.call(document.querySelectorAll(sel)); }

    var by1 = window.SvSplit.control('svx-by1', 'svx-s1');
    var by2 = window.SvSplit.control('svx-by2', 'svx-s2');
    /* spec: the request last sent; tableSpec: the one behind the table on screen. */
    var state = { show: 'pct', table: null, spec: null, tableSpec: null, seq: 0, abort: null, pickers: {}, sets: CFG.sets || [] };

    /* ---- Controls <-> request ---- */

    function readFilters() {
        return {
            kingdom_ids : all('.svx-kingdom:checked').map(function (c) { return parseInt(c.value, 10); }),
            consent     : $('svx-consent').value,
            date_from   : $('svx-from').value || null,
            date_to     : $('svx-to').value || null,
            include_test: $('svx-test').checked
        };
    }

    function readSpec() {
        return {
            question_id: parseInt($('svx-question').value, 10),
            splits     : [by1.read(), by2.read()].filter(Boolean),
            filters    : readFilters()
        };
    }

    function setDate(id, v) {
        if (state.pickers[id]) {
            if (v) { state.pickers[id].setDate(v, false, 'Y-m-d'); } else { state.pickers[id].clear(false); }
        } else { $(id).value = v || ''; }
    }

    function writeFilters(f) {
        f = f || {};
        var ids = (Array.isArray(f.kingdom_ids) ? f.kingdom_ids : []).map(Number);
        all('.svx-kingdom').forEach(function (c) { c.checked = ids.indexOf(parseInt(c.value, 10)) !== -1; });
        $('svx-consent').value = ['full', 'partial', 'anonymous'].indexOf(f.consent) !== -1 ? f.consent : 'any';
        setDate('svx-from', f.date_from);
        setDate('svx-to', f.date_to);
        $('svx-test').checked = !!f.include_test;
    }

    function writeSplits(splits) {
        by1.write(splits[0]);
        by2.write(splits[1]);
        syncControls();
    }

    /* A question cannot split itself, and a second split needs a first. */
    function syncControls() {
        var q = $('svx-question').value;
        ['svx-by1', 'svx-by2'].forEach(function (id) {
            var sel = $(id);
            all('#' + id + ' option').forEach(function (o) { o.disabled = o.value === q; });
            if (sel.value === q) { sel.value = ''; }
        });
        $('svx-by2').disabled = !$('svx-by1').value;
        if ($('svx-by2').disabled) { $('svx-by2').value = ''; }
        by1.sync();
        by2.sync();

        var f = readFilters();
        var n = (f.kingdom_ids.length ? 1 : 0) + (f.consent !== 'any' ? 1 : 0) +
            (f.date_from ? 1 : 0) + (f.date_to ? 1 : 0) + (f.include_test ? 1 : 0);
        $('svx-filter-count').textContent = n ? '(' + n + ' on)' : '';
        if ($('svx-prev')) {
            var sel = $('svx-question');
            $('svx-prev').disabled = stepTo(-1) < 0;
            $('svx-next').disabled = stepTo(1) < 0;
        }
    }

    /* The next question in that direction that is not one of the splits, or -1. */
    function stepTo(d) {
        var sel = $('svx-question');
        for (var i = sel.selectedIndex + d; i >= 0 && i < sel.options.length; i += d) {
            if ([$('svx-by1').value, $('svx-by2').value].indexOf(sel.options[i].value) === -1) { return i; }
        }
        return -1;
    }

    function specFromHash() {
        var m = /^#x=(.*)$/.exec(location.hash);
        if (!m) { return null; }
        try {
            var x = JSON.parse(decodeURIComponent(m[1]));
            return x && typeof x === 'object' ? x : null;
        } catch (e) { return null; }
    }

    function syncLinks(spec) {
        var json = encodeURIComponent(JSON.stringify(spec));
        $('svx-csv').href = CFG.uir + 'Survey/export/' + CFG.surveyId + '&format=crosstab&spec=' + json;
        var x = { question_id: spec.question_id, splits: spec.splits, filters: spec.filters, show: state.show };
        try {
            history.replaceState(null, '', location.pathname + location.search + '#x=' + encodeURIComponent(JSON.stringify(x)));
        } catch (e) { /* the table still works without an address */ }
        /* Back to the results with the same responses and the first split. */
        var f = {};
        Object.keys(spec.filters).forEach(function (k) { f[k] = spec.filters[k]; });
        var s = spec.splits[0];
        if (s && s.by === 'question') { f.crosstab_question_id = s.question_id; } else if (s) { f.player_split = s; }
        $('svx-back').href = CFG.uir + 'Survey/results/' + CFG.surveyId + '#filters=' + encodeURIComponent(JSON.stringify(f));
    }

    /* ---- Transport ---- */

    function post(action, fields, signal) {
        var fd = new FormData();
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        return fetch(CFG.uir + 'SurveyAjax/' + action, {
            method: 'POST', body: fd, credentials: 'same-origin', signal: signal, headers: { 'X-CSRF-Token': CFG.csrf }
        }).then(function (r) { return r.json(); });
    }

    function errorText(r) {
        return r.status === 5 ? 'Your session expired. Log in again to see this table.'
            : (r.error || 'Something went wrong. Try again.');
    }

    function notice(msg) {
        $('svx-notice').hidden = !msg;
        $('svx-notice').textContent = msg || '';
    }

    /* `note` stays above the table once it has loaded. */
    function load(note) {
        syncControls();
        var seq = ++state.seq;
        if (state.abort) { state.abort.abort(); }
        /* "An award…" with none chosen yet: keep the table until there is one. */
        if (by1.incomplete() || by2.incomplete()) {
            $('svx-card').setAttribute('aria-busy', 'false');
            notice('Choose an award to update the table.');
            /* The links describe the table that stays, not a request just called off. */
            if (state.table) { state.spec = state.tableSpec; syncLinks(state.spec); } else { render(); }
            return;
        }
        var spec = state.spec = readSpec();
        state.abort = window.AbortController ? new AbortController() : null;
        syncLinks(spec);
        $('svx-card').setAttribute('aria-busy', 'true');
        post('crosstab', { SurveyId: CFG.surveyId, Spec: JSON.stringify(spec) }, state.abort && state.abort.signal)
            .then(function (r) {
                if (seq !== state.seq) { return; }
                state.table = r.status === 0 ? r.table : null;
                state.tableSpec = spec;
                notice(r.status === 0 ? note : errorText(r));
                render();
            })
            .catch(function (e) {
                if (seq !== state.seq || (e && e.name === 'AbortError')) { return; }
                state.table = null;
                notice('The table could not be loaded. Check your connection and try again.');
                render();
            })
            .then(function () {
                if (seq === state.seq) { $('svx-card').setAttribute('aria-busy', 'false'); }
            });
    }

    /* ---- Table ---- */

    /* Averages line up when a whole row shows the same number of decimals. */
    function decimals(cells) {
        return Math.max.apply(null, cells.map(function (v) {
            return v && typeof v.v === 'number' ? (String(Math.round(v.v * 100) / 100).split('.')[1] || '').length : 0;
        }));
    }

    function cellHtml(row, col, i, start, dp) {
        var cls = start ? ' svx-start' : '';
        if (col.hidden) { return '<td class="svx-hidden' + cls + '"><span class="sv-visually-hidden">Hidden</span></td>'; }
        var v = col.cells[i];
        if (v && v.hidden) { return '<td class="svx-hidden' + cls + '"><span class="svx-tag">Hidden</span></td>'; }
        if (row.kind === 'stat') {
            var none = !v || v.v === null || v.v === undefined;
            return '<td class="svx-stat' + cls + '">' + (none ? '—' : v.v.toFixed(dp) + esc(row.unit)) + '</td>';
        }
        if (!v || v.p === null) { return '<td class="svx-none' + cls + '">—</td>'; }
        var pct = v.p.toFixed(1) + '%';
        var text = state.show === 'count' ? v.c
            : pct + (state.show === 'both' ? ' <span class="svx-count">' + v.c + '</span>' : '');
        return '<td class="svx-share' + cls + '" style="--p:' + v.p + '">' + text + '</td>';
    }

    function render() {
        var t = state.table;
        /* The table's own question: the control may already be on another one. */
        var qid = String(t ? t.question.question_id : $('svx-question').value);
        $('svx-title').textContent = all('#svx-question option').filter(function (o) { return o.value === qid; })[0].text;
        if (!t) {
            $('svx-scroll').innerHTML = '';
            $('svx-notes').innerHTML = '';
            $('svx-sub').textContent = '';
            return;
        }

        var two = t.groups.length > 0;
        var sub = [t.splits.length ? 'By ' + t.splits.join(', then ') : 'Everyone together'];
        sub.push(t.n + ' of ' + t.responses + ' responses answered');
        $('svx-sub').textContent = sub.concat(t.filters).join(' · ');

        /* The first column of each group gets the rule between groups. */
        var starts = t.columns.map(function (c, i) {
            return i > 0 && (two ? c.group !== t.columns[i - 1].group : i === 1);
        });
        var head = '<tr><th scope="col" class="svx-side"' + (two ? ' rowspan="2"' : '') + '>Answer</th>';
        if (two) {
            head += '<th scope="col" rowspan="2">Everyone</th>' + t.groups.map(function (g) {
                return '<th scope="colgroup" class="svx-start svx-group" colspan="' + g.span + '"><span>' + esc(g.label) + '</span></th>';
            }).join('') + '</tr><tr>';
        }
        t.columns.forEach(function (c, i) {
            if (two && i === 0) { return; }
            head += '<th scope="col" class="' + (starts[i] ? 'svx-start' : '') + '">' + esc(c.label) + '</th>';
        });
        head += '</tr>';

        var body = '<tr class="svx-base"><th scope="row" class="svx-side">People who answered</th>' + t.columns.map(function (c, i) {
            return '<td class="' + (starts[i] ? 'svx-start' : '') + '">' + (c.hidden ? '<span class="svx-tag">Hidden</span>' : c.n) + '</td>';
        }).join('') + '</tr>';
        var section = '';
        t.rows.forEach(function (r, i) {
            if (r.section && r.section !== section) {
                body += '<tr class="svx-section"><th scope="rowgroup" colspan="' + (t.columns.length + 1) + '"><span>' + esc(r.section) + '</span></th></tr>';
            }
            section = r.section;
            var dp = decimals(t.columns.map(function (c) { return c.cells[i]; }));
            body += '<tr><th scope="row" class="svx-side">' + esc(r.label) + '</th>' +
                t.columns.map(function (c, k) { return cellHtml(r, c, i, starts[k], dp); }).join('') + '</tr>';
        });

        var left = $('svx-scroll').scrollLeft;
        $('svx-scroll').innerHTML = t.n ? '<table class="svx-table"><thead>' + head + '</thead><tbody>' + body + '</tbody></table>'
            : '<p class="svr-empty">Nobody has answered this question yet.</p>';
        $('svx-scroll').scrollLeft = left;
        $('svx-notes').innerHTML = t.notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('');
        $('svx-live').textContent = 'Table updated: ' + (t.columns.length - 1) + ' groups.';
    }

    function setShow(show) {
        state.show = ['count', 'both'].indexOf(show) !== -1 ? show : 'pct';
        all('[data-show]').forEach(function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-show') === state.show ? 'true' : 'false');
        });
    }

    /* ---- Saved group sets ---- */

    function renderSets() {
        if (!$('svx-set-list')) { return; }
        $('svx-set-empty').hidden = state.sets.length > 0;
        $('svx-set-list').innerHTML = state.sets.map(function (s) {
            var ok = s.splits.every(by1.offers);
            return '<li><button type="button" class="svx-set-use" data-use="' + s.id + '"' + (ok ? '' : ' disabled') + '>' + esc(s.name) +
                (ok ? '' : ' <span class="svr-count">(uses an award this survey can’t)</span>') + '</button>' +
                '<button type="button" class="svx-set-del" data-del="' + s.id + '" aria-label="Delete ' + esc(s.name) + '"><i class="fas fa-trash-can" aria-hidden="true"></i></button></li>';
        }).join('');
    }

    function setForm(open) {
        $('svx-set-form').hidden = !open;
        $('svx-set-new').hidden = open;
        $('svx-set-new').setAttribute('aria-expanded', open ? 'true' : 'false');
        $('svx-set-msg').textContent = '';
        if (open) { $('svx-set-name').value = ''; $('svx-set-name').focus(); } else { $('svx-set-new').focus(); }
    }

    function sendSets(action, fields, done) {
        post(action, fields).then(function (r) {
            if (r.status !== 0) { $('svx-set-msg').textContent = errorText(r); return; }
            state.sets = r.sets;
            renderSets();
            done();
        }).catch(function () { $('svx-set-msg').textContent = 'That did not reach the server. Try again.'; });
    }

    function saveSet() {
        var splits = readSpec().splits;
        var name = $('svx-set-name').value.trim();
        if (by1.incomplete() || by2.incomplete()) { $('svx-set-msg').textContent = 'Choose an award first.'; return; }
        var dropped = splits.some(function (s) { return s.by === 'question'; });
        sendSets('group_set_save', { Name: name, Splits: JSON.stringify(splits) }, function () {
            setForm(false);
            $('svx-set-msg').textContent = 'Saved.' + (dropped ? ' The split by a question was left out, because it only works on this survey.' : '');
        });
    }

    function initSets() {
        if (!$('svx-set-list')) { return; }
        renderSets();
        $('svx-set-new').addEventListener('click', function () { setForm(true); });
        $('svx-set-cancel').addEventListener('click', function () { setForm(false); });
        $('svx-set-save').addEventListener('click', saveSet);
        $('svx-set-name').addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); saveSet(); }
            if (e.key === 'Escape') { setForm(false); }
        });
        $('svx-set-list').addEventListener('click', function (e) {
            var use = e.target.closest('[data-use]');
            var del = e.target.closest('[data-del]');
            if (use) {
                var set = state.sets.filter(function (s) { return String(s.id) === use.getAttribute('data-use'); })[0];
                writeSplits(set.splits);
                load();
            } else if (del && !del.classList.contains('svx-sure')) {
                /* A second click deletes; leaving the button calls it off. */
                del.classList.add('svx-sure');
                del.textContent = 'Delete?';
            } else if (del) {
                sendSets('group_set_delete', { GroupSetId: del.getAttribute('data-del') }, function () {
                    $('svx-set-msg').textContent = 'Deleted.';
                    $('svx-set-new').focus();
                });
            }
        });
        $('svx-set-list').addEventListener('focusout', function (e) {
            if (e.target.classList.contains('svx-sure') && !e.relatedTarget) { renderSets(); }
        });
    }

    /* ---- Boot ---- */

    function initDates() {
        if (typeof window.flatpickr !== 'function') {   /* CDN blocked: the native control */
            $('svx-from').type = $('svx-to').type = 'date';
            return;
        }
        ['svx-from', 'svx-to'].forEach(function (id) {
            var fp = state.pickers[id] = window.flatpickr($(id), {
                disableMobile: true, dateFormat: 'Y-m-d', altInput: true, altFormat: 'F j, Y', altInputClass: 'sv-input svr-date svr-date-alt'
            });
            fp.altInput.placeholder = 'Any date';
            fp.altInput.id = id + '-alt';
            document.querySelector('label[for="' + id + '"]').setAttribute('for', id + '-alt');
        });
    }

    function step(d) {
        var i = stepTo(d);
        if (i < 0) { return; }
        $('svx-question').selectedIndex = i;
        load();
    }

    var typing = null;
    initDates();
    initSets();

    /* Set the page up from its address and draw. */
    function restore() {
        var x = specFromHash();
        var sel = $('svx-question');
        /* Opened bare, start with a table worth looking at. */
        var asked = (x && Array.isArray(x.splits) ? x.splits : (CFG.initial ? [CFG.initial] : [])).slice(0, 2);
        if (x && all('#svx-question option').some(function (o) { return o.value === String(x.question_id); })) {
            sel.value = String(x.question_id);
        } else {
            /* No question asked for: the first that is not itself a split. */
            var by = asked.map(function (s) { return String(s && s.question_id); });
            var first = all('#svx-question option').filter(function (o) { return by.indexOf(o.value) === -1; })[0];
            if (first) { sel.value = first.value; }
        }
        /* Offer the splits this question allows, not the ones the last question did. */
        syncControls();
        var splits = asked.filter(by1.offers);
        writeFilters(x && x.filters);
        setShow(x && x.show);
        writeSplits(splits);
        load(splits.length < asked.length ? 'This link splits by something this survey doesn’t offer, so that split was left out.' : '');
    }
    restore();
    /* A link pasted into this tab only changes the part after the #. */
    window.addEventListener('hashchange', function () { clearTimeout(typing); restore(); });

    /* The rank box redraws when typing stops; everything else at once. */
    document.querySelector('.svx-root .rp-filter-card').addEventListener('change', function (e) {
        if (e.target.id === 'svx-set-name') { return; }
        clearTimeout(typing);
        load();
    });
    ['svx-s1-cuts', 'svx-s2-cuts'].forEach(function (id) {
        if ($(id)) {
            $(id).addEventListener('input', function () { clearTimeout(typing); typing = setTimeout(load, 500); });
        }
    });
    $('svx-clear').addEventListener('click', function () { writeFilters(null); load(); });
    $('svx-print').addEventListener('click', function () { window.print(); });
    if ($('svx-prev')) {
        $('svx-prev').addEventListener('click', function () { step(-1); });
        $('svx-next').addEventListener('click', function () { step(1); });
    }
    all('[data-show]').forEach(function (b) {
        b.addEventListener('click', function () {
            setShow(b.getAttribute('data-show'));
            if (state.spec) { syncLinks(state.spec); }
            if (state.table) { render(); }
        });
    });
})();
