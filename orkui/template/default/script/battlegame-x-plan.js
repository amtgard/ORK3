/*
 * CA-05 game-day plans. Three small jobs in one file:
 *   1. the plan list page (#bgx-plans): your plans, plans shared with your park, a form to start one;
 *   2. the plan page (#bgx-plan): an ordered list of games with minutes and notes, the analysis (total time, what to carry between games,
 *      warnings), "Fill it for me" proposals, search to add a game, save, print;
 *   3. "Add to plan" on a game page (#bgx-plan-add) and on the suggestion rows (suggest_row_actions slot).
 * Every server string goes in with textContent or .value. Pure helpers are exported for node tests.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    var MAX_ITEMS = 20;

    // ------------------------------------------------------------------ pure helpers

    /** Move item $i by $dir (-1 up, +1 down); a new array, the same one when it cannot move. */
    function moveItem(items, i, dir) {
        var j = i + dir;
        if (i < 0 || i >= items.length || j < 0 || j >= items.length) return items;
        var out = items.slice();
        var t = out[i]; out[i] = out[j]; out[j] = t;
        return out;
    }
    /** The plan_items_save rows from the editor's items (hidden games keep their place only through their id, which we never hold). */
    function itemsPayload(items) {
        return items.filter(function (it) { return it.game_id; }).map(function (it) {
            var o = { game_id: it.game_id, note: it.note || '' };
            if (it.minutes !== null && it.minutes !== undefined && it.minutes !== '') o.minutes = Number(it.minutes);
            return o;
        });
    }
    function hours(min) {
        var h = Math.floor(min / 60), m = min % 60;
        return h ? h + ' h' + (m ? ' ' + m + ' min' : '') : m + ' min';
    }
    /** Append a game to a plan's rows unless it is there or the plan is full. Returns {items, added, reason}. */
    function addGame(rows, gameId) {
        if (rows.some(function (r) { return r.game_id === gameId; })) return { items: rows, added: false, reason: 'It is already in this plan.' };
        if (rows.length >= MAX_ITEMS) return { items: rows, added: false, reason: 'A plan holds at most ' + MAX_ITEMS + ' games.' };
        return { items: rows.concat([{ game_id: gameId, note: '' }]), added: true, reason: '' };
    }

    /** The park a new plan starts on: the home park when it is one of the offered ones, else "No park" (0). */
    function defaultPark(parks, homePark) {
        return (parks || []).some(function (p) { return p.id === homePark; }) ? homePark : 0;
    }
    /** The details form as it starts: what is saved. */
    function formOf(plan) {
        return { title: plan.title || '', plan_date: plan.plan_date || '', park_id: plan.park_id || 0, shared_with_park: !!plan.shared_with_park };
    }
    /** True when the form holds a name, day, park or sharing choice the saved plan does not. */
    function detailsChanged(plan, form) {
        var a = formOf(plan), b = formOf(form);
        return a.title !== b.title || a.plan_date !== b.plan_date || Number(a.park_id) !== Number(b.park_id) || a.shared_with_park !== b.shared_with_park;
    }
    /**
     * The calls "Save the plan" makes, in order; only what changed. Details go first, but games go first when the plan is to be shared:
     * the server checks the notes of a shared plan, so a new list is in place (and cleaned) before anything is shared with it.
     */
    function saveSteps(changed) {
        var out = [];
        if (changed.details) out.push('plan_update');
        if (changed.items) out[changed.shared ? 'unshift' : 'push']('plan_items_save');
        return out;
    }
    /**
     * Make the calls one after another, stopping at the first that fails. The editors stay locked from before the first call until
     * finish() (which redraws the page) is done, so nothing typed meanwhile is lost. finish gets {done: [calls that worked], failed}.
     */
    function runSave(steps, send, finish, lock) {
        var done = [];
        function next(i) {
            if (i >= steps.length) return Promise.resolve(null);
            return send(steps[i]).catch(function () { return { status: 1, error: 'Could not reach the server.' }; }).then(function (r) {
                if (r.status !== 0) return r;
                done.push(steps[i]);
                return next(i + 1);
            });
        }
        function unlock() { lock(false); }
        lock(true);
        return next(0).then(function (failed) { return finish({ done: done, failed: failed }); }).then(unlock, function (e) { unlock(); throw e; });
    }
    /** The status line after a save. $sharingOff: this save was to stop sharing. */
    function saveMessage(result, sharingOff) {
        var f = result.failed;
        if (!f) return 'Saved.';
        var why = f.csrf ? 'Your session expired. Reload the page and try again.' : (f.error || 'Could not save.');
        if (!result.done.length) return why;
        if (result.done[0] === 'plan_items_save') return 'The list of games was saved, the name, day and sharing were not: ' + why;
        return 'The name' + (sharingOff ? ', day and sharing' : ' and day') + ' were saved, the list of games was not: ' + why;
    }

    // ------------------------------------------------------------------ plan options (kept in this browser; the plan table has no column for them)

    var DEFAULT_CHANGEOVER = 5, MAX_CHANGEOVER = 60, LONG_MINUTES = 240;

    function optsKey(planId) { return 'bgx-plan-opts:' + parseInt(planId, 10); }
    /** The stored options: headcount (whole number 1..2000 or null), changeover (0..60, default 5) and backups ({gameId: true}). Bad data is ignored. */
    function cleanOpts(raw) {
        var o = null;
        try { o = typeof raw === 'string' ? JSON.parse(raw) : raw; } catch (e) { o = null; }
        if (!o || typeof o !== 'object') o = {};
        var h = parseInt(o.headcount, 10);
        var c = o.changeover === undefined || o.changeover === null || o.changeover === '' ? NaN : Number(o.changeover);
        var backups = {};
        if (o.backups && typeof o.backups === 'object' && !Array.isArray(o.backups)) {
            Object.keys(o.backups).forEach(function (k) { if (/^\d+$/.test(k) && parseInt(k, 10) > 0 && o.backups[k] === true) backups[k] = true; });
        }
        return {
            headcount: isFinite(h) && h >= 1 && h <= 2000 ? h : null,
            changeover: isFinite(c) && Math.floor(c) === c && c >= 0 ? Math.min(MAX_CHANGEOVER, c) : DEFAULT_CHANGEOVER,
            backups: backups
        };
    }
    /**
     * The numbers of the plan with the browser-side options applied; the same rules as BattleGamePlanCheck on the server.
     * $items carry minutes, default_minutes, default_minutes_max, players {min, max}, reeves_min, game_id, title, hidden.
     * Returns {low, high, changeoverMinutes, reeves, notes: {index: text}, warnings: [text], long}.
     */
    function figures(items, opts) {
        var o = cleanOpts(opts);
        var low = 0, high = 0, active = 0, reeves = null, notes = {}, warnings = [];
        items.forEach(function (it, i) {
            if (it.game_id && o.backups[String(it.game_id)]) return;
            var lo, hi;
            if (it.minutes !== null && it.minutes !== undefined && it.minutes !== '') { lo = hi = Math.max(0, Number(it.minutes) || 0); }
            else { lo = Math.max(0, Number(it.default_minutes) || 0); hi = Math.max(lo, Number(it.default_minutes_max) || 0); }
            low += lo; high += hi; active++;
            var r = Number(it.reeves_min) || 0;
            if (r > 0 && (reeves === null || r > reeves)) reeves = r;
            if (o.headcount !== null && !it.hidden && it.players) {
                var pmin = Number(it.players.min) || 0, pmax = Number(it.players.max) || 0;
                if (pmin > 0 && o.headcount < pmin) {
                    notes[i] = 'Needs ' + pmin + ' or more; you expect ' + o.headcount;
                    warnings.push(it.title + ' needs ' + pmin + ' or more players; you expect ' + o.headcount);
                } else if (pmax > 0 && o.headcount > pmax) {
                    notes[i] = 'Holds ' + pmax + ' at most; you expect ' + o.headcount;
                    warnings.push(it.title + ' holds ' + pmax + ' players at most; you expect ' + o.headcount);
                }
            }
        });
        var gap = Math.max(0, active - 1) * o.changeover;
        return { low: low + gap, high: high + gap, changeoverMinutes: gap, reeves: reeves, notes: notes, warnings: warnings, long: high + gap > LONG_MINUTES };
    }
    /** "About 75 to 125 minutes", or "About 1 h 15 min" when low and high are the same. */
    function rangeText(low, high) {
        return low === high ? 'About ' + hours(low) : 'About ' + low + ' to ' + high + ' minutes';
    }

    // ------------------------------------------------------------------ plumbing

    function el(doc, tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    function call(win, cfg, action, fields, write, core) {
        var fd = new win.FormData();
        Object.keys(fields).forEach(function (k) {
            var v = fields[k];
            if (v === null || v === undefined || v === '') return;
            if (Array.isArray(v)) v = JSON.stringify(v);
            fd.append(k, v);
        });
        var headers = {};
        if (cfg.csrf) headers['X-CSRF-Token'] = cfg.csrf;
        return win.fetch(cfg.uir + (core ? 'BattleGameAjax/' : 'BattleGameXAjax/') + action, { method: 'POST', body: fd, headers: headers, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { status: 1, error: 'Could not reach the server.' }; });
    }
    function say(node, text, bad) { node.textContent = text; node.className = bad ? 'bgx-msg bgx-bad' : 'bgx-msg'; }
    /** "2026-12-20" -> "Sun, Dec 20, 2026" for reading; anything that is not a plain date comes back as it was. */
    function niceDate(iso) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(iso || ''));
        if (!m) return String(iso || '');
        var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
        try { return d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' }); } catch (e) { return String(iso); }
    }
    /** Enter in a search box presses its Search button (the box is not in a form). */
    function enterPresses(input, button) {
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); button.click(); } });
    }

    // ------------------------------------------------------------------ the list page

    function listPage(win, cfg, box) {
        var doc = win.document;
        var data = cfg.initial || { plans: [] };
        box.textContent = '';
        var layout = el(doc, 'div', 'rp-body');
        var startCard = win.BglShell.card(doc, 'fa-plus', 'Start a plan', 'no-print');
        var create = el(doc, 'form');
        var title = el(doc, 'input', 'bgx-input'); title.type = 'text'; title.maxLength = 120;
        var date = el(doc, 'input', 'bgx-input'); date.type = 'date'; date.value = cfg.today || '';
        var park = el(doc, 'select', 'bgx-input');
        var none = el(doc, 'option', '', 'No park'); none.value = '0'; park.appendChild(none);
        (cfg.parks || []).forEach(function (p) { var o = el(doc, 'option', '', p.name); o.value = String(p.id); park.appendChild(o); });
        park.value = String(defaultPark(cfg.parks, cfg.homePark));
        var go = el(doc, 'button', 'bgl-btn bgl-btn-primary bgx-big', 'Create plan'); go.type = 'submit';
        var msg = el(doc, 'p', 'bgx-msg'); msg.setAttribute('role', 'status');
        [win.BglShell.field(doc, 'Plan name', title), win.BglShell.field(doc, 'Day', date), win.BglShell.field(doc, 'Park', park), go, msg].forEach(function (n) { create.appendChild(n); });
        create.addEventListener('submit', function (e) {
            e.preventDefault();
            go.disabled = true;
            call(win, cfg, 'plan_create', { title: title.value, plan_date: date.value, park_id: park.value }, true).then(function (r) {
                go.disabled = false;
                if (r.status === 0) { win.location.href = cfg.uir + 'BattleGameX/plan/' + encodeURIComponent(String(r.plan_id)); return; }
                say(msg, r.csrf ? 'Your session expired. Reload the page and try again.' : (r.error || 'Could not create the plan.'), true);
            });
        });
        startCard.body.appendChild(create);
        var side = el(doc, 'div', 'rp-sidebar'); side.appendChild(startCard.card); layout.appendChild(side);
        var main = el(doc, 'div', 'rp-table-area');
        layout.appendChild(main); box.appendChild(layout);
        if (!data.plans.length) { main.appendChild(win.BglShell.empty(doc, 'fa-calendar-day', 'No plans yet.', 'Name one under "Start a plan", then add games to it. Plans shared with your park show here too.')); return; }
        // Your own plans first, then the ones other people shared with your park.
        var plans = data.plans.filter(function (p) { return p.mine; }).concat(data.plans.filter(function (p) { return !p.mine; }));
        var t = win.BglShell.table(['Plan', 'Day', 'Park', 'Games', 'Kept by', 'Shared'], plans.map(function (p) {
            return [{ text: p.title, href: cfg.uir + 'BattleGameX/plan/' + encodeURIComponent(String(p.id)), sort: p.title }, { text: p.plan_date ? niceDate(p.plan_date) : '', sort: p.plan_date || '' },
                p.park_name || '', { text: String(p.item_count), sort: p.item_count }, p.mine ? 'You' : (p.owner || ''), p.shared_with_park ? 'With the park' : ''];
        }));
        main.appendChild(t);
        win.BglShell.sortable(t);
    }

    // ------------------------------------------------------------------ the plan page

    function planPage(win, cfg, box) {
        var doc = win.document;
        // form: the details as typed, kept here so a redraw of the list does not lose them.
        var st = { plan: cfg.initial.plan, form: formOf(cfg.initial.plan), items: cfg.initial.items.slice(), analysis: cfg.initial.analysis, itemsDirty: false };
        function dirty() { return st.itemsDirty || detailsChanged(st.plan, st.form); }
        // One status line for the whole page: it survives redraws, so a message after a save is still there to read.
        var status = el(doc, 'p', 'bgx-msg'); status.setAttribute('role', 'status');
        var store = null;
        try { store = win.localStorage; } catch (e) { store = null; }
        var popts = (function () { var raw = null; try { raw = store ? store.getItem(optsKey(cfg.initial.plan.id)) : null; } catch (e) { raw = null; } return cleanOpts(raw); }());
        function saveOpts() {
            try { if (store) store.setItem(optsKey(st.plan.id), JSON.stringify(popts)); } catch (e) { /* storage may be blocked */ }
        }
        var analysisBox = null, noteNodes = [], headInput = null, saveBtn = null, layoutNode = null, saving = false;
        /** While a save is in flight nothing on the page can be edited. */
        function lock(on) {
            if (on !== undefined) saving = on;
            if (layoutNode) layoutNode.inert = saving;
            if (saveBtn) saveBtn.disabled = saving;
        }
        var canEdit = st.plan.can_edit;

        function rows() { return st.items.map(function (it) { return { game_id: it.game_id, minutes: it.minutes, note: it.note, hidden: it.hidden }; }); }

        function refresh() {
            return call(win, cfg, 'plan_get', { id: st.plan.id }, false).then(function (r) {
                if (r.status !== 0) return;
                st.plan = r.plan; st.form = formOf(r.plan); st.items = r.items; st.analysis = r.analysis; st.itemsDirty = false; draw();
            });
        }

        function draw() {
            box.textContent = '';
            drawMeta();
            var layout = el(doc, 'div', 'rp-body');
            var side = el(doc, 'div', 'rp-sidebar rp-sidebar-wide');
            var main = el(doc, 'div', 'rp-table-area');
            main.appendChild(drawHeadcount());
            main.appendChild(drawItems());
            var day = win.BglShell.card(doc, 'fa-clock', 'The day');
            analysisBox = day.body;
            side.appendChild(day.card);
            side.appendChild(drawNumbers());
            if (canEdit) [drawAdd(), drawFill(), drawEdit()].forEach(function (n) { side.appendChild(n); });
            layout.appendChild(side); layout.appendChild(main);
            box.appendChild(layout);
            if (canEdit) box.appendChild(drawSave());
            layoutNode = layout;
            lock();
            drawAnalysis();
        }
        var pr = doc.getElementById('bgx-plan-print');
        if (pr) pr.addEventListener('click', function () { win.print(); });

        function drawMeta() {
            win.BglShell.setTitle(doc, st.plan.title);
            var meta = doc.getElementById('bgx-plan-meta');
            if (!meta) return;
            var bits = [];
            if (st.plan.plan_date) bits.push(niceDate(st.plan.plan_date));
            if (st.plan.park_name) bits.push(st.plan.park_name);
            if (st.plan.shared_with_park) bits.push('shared with the park');
            if (!st.plan.mine && st.plan.owner) bits.push('by ' + st.plan.owner + ' (read only)');
            meta.textContent = bits.length ? bits.join(' · ') : 'No day or park set yet.';
        }

        function drawEdit() {
            var k = win.BglShell.card(doc, 'fa-pen', 'Name, day and sharing', 'no-print'), ed = k.body;
            var t = el(doc, 'input', 'bgx-input'); t.type = 'text'; t.maxLength = 120; t.value = st.form.title;
            var d = el(doc, 'input', 'bgx-input'); d.type = 'date'; d.value = st.form.plan_date;
            var pk = el(doc, 'select', 'bgx-input');
            var none = el(doc, 'option', '', 'No park'); none.value = '0'; pk.appendChild(none);
            var parks = (cfg.parks || []).slice();
            // The plan's park may be one the viewer can no longer pick: still show it, not "No park".
            if (st.plan.park_id && !defaultPark(parks, st.plan.park_id)) parks.push({ id: st.plan.park_id, name: st.plan.park_name || 'This park' });
            parks.forEach(function (p) { var o = el(doc, 'option', '', p.name); o.value = String(p.id); pk.appendChild(o); });
            pk.value = String(st.form.park_id);
            var shLab = el(doc, 'label', 'bgx-check');
            var sh = el(doc, 'input'); sh.type = 'checkbox'; sh.checked = st.form.shared_with_park;
            shLab.appendChild(sh); shLab.appendChild(doc.createTextNode(' Let officers of this park read it'));
            function typed() {
                st.form = { title: t.value, plan_date: d.value, park_id: Number(pk.value), shared_with_park: sh.checked };
                drawAnalysis();
            }
            [t, d, pk, sh].forEach(function (n) { n.addEventListener('input', typed); n.addEventListener('change', typed); });
            [win.BglShell.field(doc, 'Plan name', t), win.BglShell.field(doc, 'Day', d), win.BglShell.field(doc, 'Park', pk), shLab].forEach(function (n) { ed.appendChild(n); });
            var del = el(doc, 'button', 'bgl-btn bgx-big bgx-danger', 'Delete plan'); del.type = 'button';
            del.addEventListener('click', function () {
                if (!win.orkConfirm) return;
                win.orkConfirm({ title: 'Delete this plan?', body: 'The plan and its list of games are removed. The games stay in the library.', confirmLabel: 'Delete' }).then(function (ok) {
                    if (!ok) return;
                    call(win, cfg, 'plan_delete', { id: st.plan.id }, true).then(function (r) {
                        if (r.status === 0) { st.itemsDirty = false; st.form = formOf(st.plan); win.location.href = cfg.uir + 'BattleGameX/plans'; } else say(status, r.error || 'Could not delete.', true);
                    });
                });
            });
            ed.appendChild(win.BglShell.row(doc, 'bgl-form-end', [del]));
            return k.card;
        }

        function drawItems() {
            noteNodes = [];
            var s = el(doc, 'section', 'bgl-section');
            s.appendChild(el(doc, 'h2', '', 'Games'));
            if (!st.items.length) s.appendChild(win.BglShell.empty(doc, 'fa-chess-knight', 'No games in this plan yet.', canEdit ? 'Search the library under "Add a game", or let "Fill it for me" suggest a day.' : ''));
            var ol = el(doc, 'ol', 'bgx-items');
            st.items.forEach(function (it, i) {
                var li = el(doc, 'li', 'bgx-item');
                var head = el(doc, 'div', 'bgx-item-head');
                if (it.hidden) head.appendChild(el(doc, 'strong', 'bgx-muted', it.title));
                else {
                    var a = el(doc, 'a', '', it.title);
                    a.href = cfg.uir + 'BattleGame/game/' + encodeURIComponent(String(it.game_id));
                    var strong = el(doc, 'strong'); strong.appendChild(a); head.appendChild(strong);
                    if (cfg.cards) {
                        var c = el(doc, 'a', 'bgx-muted no-print', ' Card');
                        c.href = cfg.uir + 'BattleGameX/card/' + encodeURIComponent(String(it.game_id));
                        head.appendChild(c);
                    }
                    if (cfg.runner) {
                        var rn = el(doc, 'a', 'bgx-muted no-print', ' Run');
                        rn.href = cfg.uir + 'BattleGameX/run/' + encodeURIComponent(String(it.game_id));
                        head.appendChild(rn);
                    }
                }
                var isBackup = !!(it.game_id && popts.backups[String(it.game_id)]);
                if (isBackup) head.appendChild(el(doc, 'span', 'bgx-backup', ' Backup'));
                // The title line, then one row with the game's numbers, its note and its buttons.
                li.appendChild(head);
                noteNodes.push(li.appendChild(el(doc, 'p', 'bgx-warn')));
                var fields = el(doc, 'div', 'bgx-item-fields');
                li.appendChild(fields);
                var bl = null;
                if (it.game_id) {
                    bl = el(doc, 'label', 'bgx-check bgx-backup-tick no-print');
                    var bc = el(doc, 'input'); bc.type = 'checkbox'; bc.checked = isBackup;
                    bc.setAttribute('aria-label', 'Backup game: ' + it.title);
                    bc.addEventListener('change', function () {
                        if (bc.checked) popts.backups[String(it.game_id)] = true; else delete popts.backups[String(it.game_id)];
                        saveOpts(); draw();
                    });
                    bl.appendChild(bc); bl.appendChild(doc.createTextNode(' Backup (left out of the total)'));
                }
                var lab = el(doc, 'label', 'bgx-minutes');
                lab.appendChild(doc.createTextNode('Minutes '));
                var m = el(doc, 'input', 'bgx-input bgx-num'); m.type = 'number'; m.min = '1'; m.max = '600'; m.inputMode = 'numeric';
                m.value = it.minutes === null || it.minutes === undefined ? '' : String(it.minutes);
                m.placeholder = it.default_minutes ? String(it.default_minutes) : '';
                m.disabled = !canEdit;
                m.addEventListener('change', function () { it.minutes = m.value === '' ? null : Number(m.value); st.itemsDirty = true; drawAnalysis(); });
                lab.appendChild(m);
                fields.appendChild(lab);
                var n = el(doc, 'input', 'bgx-input'); n.type = 'text'; n.maxLength = 200; n.value = it.note || ''; n.placeholder = 'Note'; n.setAttribute('aria-label', 'Note for ' + it.title);
                n.disabled = !canEdit;
                n.addEventListener('change', function () { it.note = n.value; st.itemsDirty = true; });
                fields.appendChild(n);
                if (bl) fields.appendChild(bl);
                var co = st.analysis.changeovers.filter(function (c) { return c.after_sort === i - 1; })[0];
                if (co && co.props_needed.length) li.appendChild(el(doc, 'p', 'bgx-carry', 'Bring out: ' + co.props_needed.join(', ')));
                if (canEdit) {
                    var row = el(doc, 'div', 'bgx-row no-print');
                    [['Up', -1], ['Down', 1]].forEach(function (d) {
                        var b = el(doc, 'button', 'bgl-btn bgx-big', d[0]); b.type = 'button';
                        b.setAttribute('aria-label', 'Move ' + it.title + ' ' + d[0].toLowerCase());
                        b.setAttribute('data-move', it.game_id + ':' + d[1]);
                        b.disabled = (d[1] < 0 && i === 0) || (d[1] > 0 && i === st.items.length - 1);
                        b.addEventListener('click', function () {
                            st.items = moveItem(st.items, i, d[1]); st.itemsDirty = true; draw();
                            // The list is redrawn: keep the focus on the same game's button (or its other one at the end of the list).
                            var again = box.querySelector('[data-move="' + it.game_id + ':' + d[1] + '"]');
                            if (again && again.disabled) again = box.querySelector('[data-move="' + it.game_id + ':' + (-d[1]) + '"]');
                            if (again) again.focus();
                        });
                        row.appendChild(b);
                    });
                    var rm = el(doc, 'button', 'bgl-btn bgx-big', 'Remove'); rm.type = 'button';
                    rm.setAttribute('aria-label', 'Remove ' + it.title);
                    rm.addEventListener('click', function () { st.items.splice(i, 1); st.itemsDirty = true; draw(); });
                    row.appendChild(rm);
                    fields.appendChild(row);
                }
                ol.appendChild(li);
            });
            s.appendChild(ol);
            drawNotes();
            return s;
        }

        /** The headcount line under each game; updated in place, so typing a number never redraws the page. */
        function drawNotes() {
            var notes = figures(st.items, popts).notes;
            noteNodes.forEach(function (n, i) { n.textContent = notes[i] || ''; n.hidden = !notes[i]; });
        }

        /** The one player count of the page: the figures, the notes and "Fill it for me" all use it. Kept in this browser. */
        function drawHeadcount() {
            var hl = el(doc, 'label', 'bgx-minutes bgx-headcount no-print');
            hl.appendChild(doc.createTextNode('Players expected '));
            headInput = el(doc, 'input', 'bgx-input bgx-num'); headInput.type = 'number'; headInput.min = '1'; headInput.max = '2000'; headInput.inputMode = 'numeric';
            headInput.value = popts.headcount === null ? '' : String(popts.headcount);
            headInput.addEventListener('input', function () { popts.headcount = cleanOpts({ headcount: headInput.value }).headcount; saveOpts(); drawNotes(); drawAnalysis(); });
            hl.appendChild(headInput);
            return hl;
        }

        /** The one Save of the page: the status line and the button, stuck to the bottom of the screen on a phone. */
        function drawSave() {
            var bar = el(doc, 'div', 'bgx-savebar no-print');
            saveBtn = el(doc, 'button', 'bgl-btn bgl-btn-primary bgx-big', 'Save the plan'); saveBtn.type = 'button';
            saveBtn.addEventListener('click', save);
            bar.appendChild(status); bar.appendChild(saveBtn);
            return bar;
        }

        function save() {
            var changed = { details: detailsChanged(st.plan, st.form), items: st.itemsDirty, shared: st.form.shared_with_park };
            var form = formOf(st.form), items = itemsPayload(rows()), sharingOff = !!st.plan.shared_with_park && !form.shared_with_park;
            say(status, '');
            runSave(saveSteps(changed), function (step) {
                var fields = step === 'plan_update'
                    ? { id: st.plan.id, title: form.title, plan_date: form.plan_date, park_id: form.park_id, shared_with_park: form.shared_with_park ? '1' : '' }
                    : { id: st.plan.id, items: items };
                return call(win, cfg, step, fields, true);
            }, function (result) {
                var message = saveMessage(result, sharingOff), bad = !!result.failed;
                if (bad && !result.done.length) { say(status, message, true); return; }
                var detailsKept = !bad || result.done.indexOf('plan_update') >= 0;
                var itemsKept = !bad || result.done.indexOf('plan_items_save') >= 0;
                return call(win, cfg, 'plan_get', { id: st.plan.id }, false).then(function (g) {
                    if (g.status === 0) { st.plan = g.plan; st.analysis = g.analysis; }
                    else if (detailsKept) st.plan = Object.assign({}, st.plan, form);
                    // Take the server's copy of what was saved; what was not saved stays as it was typed.
                    if (detailsKept) st.form = formOf(st.plan);
                    if (itemsKept) { st.itemsDirty = false; if (g.status === 0) st.items = g.items; }
                    draw();
                    say(status, message, bad);
                });
            }, lock);
        }

        function drawAdd() {
            var k = win.BglShell.card(doc, 'fa-plus', 'Add a game', 'no-print'), s = k.body;
            var q = el(doc, 'input', 'bgx-input'); q.type = 'search'; q.placeholder = 'Search the library'; q.setAttribute('aria-label', 'Search the library');
            var go = el(doc, 'button', 'bgl-btn bgx-big', 'Search'); go.type = 'button';
            var out = el(doc, 'ul', 'bgx-results');
            enterPresses(q, go);
            function add(game) {
                var res = addGame(rows(), game.id);
                if (!res.added) { say(status, res.reason, true); return; }
                st.items.push({ id: 0, game_id: game.id, hidden: false, title: game.title, minutes: null, default_minutes: null, note: '' });
                st.itemsDirty = true; draw();
            }
            go.addEventListener('click', function () {
                out.textContent = '';
                call(win, cfg, 'search', { q: q.value, per_page: 10 }, false, true).then(function (r) {
                    if (r.status !== 0) { say(status, r.error || 'Search failed.', true); return; }
                    (r.rows || []).forEach(function (g) {
                        var li = el(doc, 'li', 'bgx-result');
                        li.appendChild(el(doc, 'span', '', g.title));
                        var b = el(doc, 'button', 'bgl-btn', 'Add'); b.type = 'button';
                        b.addEventListener('click', function () { add(g); });
                        li.appendChild(b);
                        out.appendChild(li);
                    });
                    if (!(r.rows || []).length) out.appendChild(el(doc, 'li', 'bgx-muted', 'No games found.'));
                });
            });
            [win.BglShell.row(doc, 'bgl-inline', [q, go]), out].forEach(function (n) { s.appendChild(n); });
            return k.card;
        }

        function drawFill() {
            var k = win.BglShell.card(doc, 'fa-wand-magic-sparkles', 'Fill it for me', 'no-print'), s = k.body;
            var go = el(doc, 'button', 'bgl-btn bgx-big', 'Suggest a day'); go.type = 'button';
            var out = el(doc, 'ul', 'bgx-results');
            go.addEventListener('click', function () {
                out.textContent = '';
                say(status, '');
                if (popts.headcount === null) { say(status, 'Say how many players you expect first.', true); headInput.focus(); return; }
                call(win, cfg, 'plan_fill', { plan_id: st.plan.id, n: popts.headcount, park_id: st.plan.park_id || '', date: st.plan.plan_date || '' }, false).then(function (r) {
                    if (r.status !== 0) { say(status, r.error || 'Could not suggest games.', true); return; }
                    var names = { warm_up: 'Warm-up', main: 'Main game', filler: 'Filler' };
                    (r.proposals || []).forEach(function (p) {
                        var li = el(doc, 'li', 'bgx-result');
                        li.appendChild(el(doc, 'span', '', (names[p.slot] || p.slot) + ': ' + p.game.title));
                        var b = el(doc, 'button', 'bgl-btn', 'Add'); b.type = 'button';
                        b.addEventListener('click', function () {
                            var res = addGame(rows(), p.game.id);
                            if (!res.added) { say(status, res.reason, true); return; }
                            st.items.push({ id: 0, game_id: p.game.id, hidden: false, title: p.game.title, minutes: null, default_minutes: null, note: '' });
                            st.itemsDirty = true; draw();
                        });
                        li.appendChild(b);
                        out.appendChild(li);
                    });
                    if (!(r.proposals || []).length) out.appendChild(el(doc, 'li', 'bgx-muted', 'Nothing fits that headcount yet.'));
                });
            });
            [go, out].forEach(function (x) { s.appendChild(x); });
            return k.card;
        }

        function drawNumbers() {
            var k = win.BglShell.card(doc, 'fa-stopwatch', 'Time between games', 'no-print'), s = k.body;
            var cl = el(doc, 'label', 'bgx-minutes');
            cl.appendChild(doc.createTextNode('Minutes between games '));
            var c = el(doc, 'input', 'bgx-input bgx-num'); c.type = 'number'; c.min = '0'; c.max = String(MAX_CHANGEOVER); c.inputMode = 'numeric';
            c.value = String(popts.changeover);
            c.addEventListener('change', function () { popts.changeover = cleanOpts({ changeover: c.value }).changeover; c.value = String(popts.changeover); saveOpts(); drawAnalysis(); });
            cl.appendChild(c);
            s.appendChild(cl);
            s.appendChild(el(doc, 'p', 'bgx-muted', 'Kept in this browser. Tick Backup on a game to leave it out of the total.'));
            return k.card;
        }

        function drawAnalysis() {
            var a = st.analysis;
            var f = figures(st.items, popts);
            analysisBox.textContent = '';
            analysisBox.appendChild(el(doc, 'p', 'bgx-total', rangeText(f.low, f.high)));
            if (f.changeoverMinutes > 0) analysisBox.appendChild(el(doc, 'p', 'bgx-muted', 'Includes ' + f.changeoverMinutes + ' minutes between games.'));
            if (popts.headcount !== null) analysisBox.appendChild(el(doc, 'p', 'bgx-muted', 'For ' + popts.headcount + ' players.'));
            if (f.reeves !== null) analysisBox.appendChild(el(doc, 'p', 'bgx-reeves', 'Most reeves needed: ' + f.reeves));
            if (dirty()) analysisBox.appendChild(el(doc, 'p', 'bgx-muted no-print', 'Unsaved changes: the figures update when you save.'));
            // The server's warnings, except the two this page works out itself (four hours, headcount).
            var shown = (a.warnings || []).filter(function (w) { return w !== 'This plan runs over four hours' && w.indexOf('you expect') < 0; });
            if (f.long) shown.push('This plan runs over four hours');
            shown.concat(f.warnings).forEach(function (w) { analysisBox.appendChild(el(doc, 'p', 'bgx-warn', w)); });
        }

        // Every change is held until "Save the plan": ask before leaving with that unsaved.
        win.addEventListener('beforeunload', function (e) { if (dirty()) { e.preventDefault(); e.returnValue = ''; } });
        draw();
    }

    // ------------------------------------------------------------------ "Add to plan"

    /** A small picker under $anchor: your plans, one tap adds the game (read the plan, append, save the whole list). */
    function pickPlan(win, cfg, gameId, anchor) {
        var doc = win.document;
        var box = anchor.nextSibling && anchor.nextSibling.className === 'bgx-addbox' ? anchor.nextSibling : null;
        if (box) { box.remove(); return; }
        box = el(doc, 'div', 'bgx-addbox');
        box.setAttribute('role', 'status');
        anchor.parentNode.insertBefore(box, anchor.nextSibling);
        box.appendChild(el(doc, 'p', 'bgx-muted', 'Loading your plans...'));
        call(win, cfg, 'plan_list', {}, false).then(function (r) {
            box.textContent = '';
            if (r.status !== 0) { box.appendChild(el(doc, 'p', 'bgx-bad', r.error || 'Could not load your plans.')); return; }
            var mine = (r.plans || []).filter(function (p) { return p.mine; });
            if (!mine.length) {
                var a = el(doc, 'a', 'bgl-btn', 'Make a plan first');
                a.href = cfg.uir + 'BattleGameX/plans';
                box.appendChild(a);
                return;
            }
            box.appendChild(el(doc, 'p', '', 'Add to which plan?'));
            mine.forEach(function (p) {
                var b = el(doc, 'button', 'bgl-btn bgx-big', p.title + (p.plan_date ? ' (' + niceDate(p.plan_date) + ')' : ''));
                b.type = 'button';
                b.addEventListener('click', function () {
                    b.disabled = true;
                    call(win, cfg, 'plan_get', { id: p.id }, false).then(function (g) {
                        if (g.status !== 0) { b.disabled = false; box.appendChild(el(doc, 'p', 'bgx-bad', g.error || 'Could not read the plan.')); return; }
                        var res = addGame(itemsPayload(g.items), gameId);
                        if (!res.added) { b.disabled = false; box.appendChild(el(doc, 'p', 'bgx-bad', res.reason)); return; }
                        call(win, cfg, 'plan_items_save', { id: p.id, items: res.items }, true).then(function (s) {
                            b.disabled = false;
                            box.textContent = '';
                            var line = el(doc, 'p', s.status === 0 ? '' : 'bgx-bad', s.status === 0 ? 'Added to ' + p.title + '.' : (s.csrf ? 'Your session expired. Reload the page and try again.' : (s.error || 'Could not add it.')));
                            box.appendChild(line);
                            if (s.status === 0) { var open = el(doc, 'a', 'bgl-btn', 'Open the plan'); open.href = cfg.uir + 'BattleGameX/plan/' + encodeURIComponent(String(p.id)); box.appendChild(open); }
                        });
                    });
                });
                box.appendChild(b);
            });
        });
    }

    function start(win) {
        var doc = win.document;
        var pc = win.BglPlan;
        if (pc) {
            var a = doc.getElementById('bgx-plans'), b = doc.getElementById('bgx-plan');
            if (a) listPage(win, pc, a);
            if (b) planPage(win, pc, b);
        }
        var cfg = win.BglConfig || {};
        var addBtn = doc.getElementById('bgx-plan-add');
        if (addBtn && cfg.uir) {
            var gid = parseInt(addBtn.getAttribute('data-game'), 10);
            addBtn.addEventListener('click', function () { pickPlan(win, cfg, gid, addBtn); });
        }
        if (win.BglSlots && typeof win.BglSlots.register === 'function') {
            win.BglSlots.register('suggest_row_actions', function (ctx, slotHost) {
                if (!ctx.data || !ctx.data.csrf || !ctx.game) return;
                var panel = slotHost.closest ? slotHost.closest('[data-base]') : null;
                var base = panel ? panel.getAttribute('data-base') : '';
                var btn = el(doc, 'button', 'bgl-btn bgl-btn-quiet', 'Add to plan');
                btn.type = 'button';
                btn.addEventListener('click', function () { pickPlan(win, { uir: base, csrf: ctx.data.csrf }, ctx.game.id, btn); });
                slotHost.appendChild(btn);
            });
        }
    }

    return { cleanOpts: cleanOpts, figures: figures, rangeText: rangeText, optsKey: optsKey, DEFAULT_CHANGEOVER: DEFAULT_CHANGEOVER, moveItem: moveItem, itemsPayload: itemsPayload, addGame: addGame, hours: hours, defaultPark: defaultPark, detailsChanged: detailsChanged, saveSteps: saveSteps, runSave: runSave, saveMessage: saveMessage, start: start, MAX_ITEMS: MAX_ITEMS };
}));
