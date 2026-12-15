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

    // ------------------------------------------------------------------ the list page

    function listPage(win, cfg, box) {
        var doc = win.document;
        var data = cfg.initial || { plans: [] };
        box.textContent = '';
        var create = el(doc, 'form', 'bgx-box');
        create.appendChild(el(doc, 'h2', '', 'Start a plan'));
        var title = el(doc, 'input', 'bgx-input'); title.type = 'text'; title.maxLength = 120; title.placeholder = 'Plan name'; title.setAttribute('aria-label', 'Plan name');
        var date = el(doc, 'input', 'bgx-input'); date.type = 'date'; date.setAttribute('aria-label', 'Day'); date.value = cfg.today || '';
        var park = el(doc, 'select', 'bgx-input'); park.setAttribute('aria-label', 'Park');
        var none = el(doc, 'option', '', 'No park'); none.value = '0'; park.appendChild(none);
        (cfg.parks || []).forEach(function (p) { var o = el(doc, 'option', '', p.name); o.value = String(p.id); park.appendChild(o); });
        var go = el(doc, 'button', 'bgl-btn bgl-btn-primary bgx-big', 'Create plan'); go.type = 'submit';
        var msg = el(doc, 'p', 'bgx-msg'); msg.setAttribute('role', 'status');
        [title, date, park, go, msg].forEach(function (n) { create.appendChild(n); });
        create.addEventListener('submit', function (e) {
            e.preventDefault();
            go.disabled = true;
            call(win, cfg, 'plan_create', { title: title.value, plan_date: date.value, park_id: park.value }, true).then(function (r) {
                go.disabled = false;
                if (r.status === 0) { win.location.href = cfg.uir + 'BattleGameX/plan/' + encodeURIComponent(String(r.plan_id)); return; }
                say(msg, r.csrf ? 'Your session expired. Reload the page and try again.' : (r.error || 'Could not create the plan.'), true);
            });
        });
        box.appendChild(create);

        function section(heading, plans) {
            if (!plans.length) return;
            var s = el(doc, 'section', 'bgx-box');
            s.appendChild(el(doc, 'h2', '', heading));
            var ul = el(doc, 'ul', 'bgx-plans');
            plans.forEach(function (p) {
                var li = el(doc, 'li', 'bgx-plan-row');
                var a = el(doc, 'a', 'bgx-plan-title', p.title);
                a.href = cfg.uir + 'BattleGameX/plan/' + encodeURIComponent(String(p.id));
                li.appendChild(a);
                var bits = [];
                if (p.plan_date) bits.push(p.plan_date);
                if (p.park_name) bits.push(p.park_name);
                bits.push(p.item_count + (p.item_count === 1 ? ' game' : ' games'));
                if (p.shared_with_park) bits.push('shared with the park');
                if (!p.mine && p.owner) bits.push('by ' + p.owner);
                li.appendChild(el(doc, 'span', 'bgx-muted', bits.join(' · ')));
                ul.appendChild(li);
            });
            s.appendChild(ul);
            box.appendChild(s);
        }
        section('Your plans', data.plans.filter(function (p) { return p.mine; }));
        section('Shared with your park', data.plans.filter(function (p) { return !p.mine; }));
        if (!data.plans.length) box.appendChild(el(doc, 'p', 'bgx-muted', 'No plans yet.'));
    }

    // ------------------------------------------------------------------ the plan page

    function planPage(win, cfg, box) {
        var doc = win.document;
        var st = { plan: cfg.initial.plan, items: cfg.initial.items.slice(), analysis: cfg.initial.analysis, dirty: false, proposals: null };
        var canEdit = st.plan.can_edit;

        function rows() { return st.items.map(function (it) { return { game_id: it.game_id, minutes: it.minutes, note: it.note, hidden: it.hidden }; }); }

        function refresh() {
            return call(win, cfg, 'plan_get', { id: st.plan.id }, false).then(function (r) {
                if (r.status !== 0) return;
                st.plan = r.plan; st.items = r.items; st.analysis = r.analysis; st.dirty = false; draw();
            });
        }

        function draw() {
            box.textContent = '';
            var status = el(doc, 'p', 'bgx-msg'); status.setAttribute('role', 'status');
            box.appendChild(drawHead(status));
            box.appendChild(drawItems(status));
            if (canEdit) { box.appendChild(drawAdd(status)); box.appendChild(drawFill(status)); }
            box.appendChild(drawAnalysis());
            box.appendChild(status);
        }

        function drawHead(status) {
            var s = el(doc, 'section', 'bgx-box');
            s.appendChild(el(doc, 'h1', '', st.plan.title));
            var bits = [];
            if (st.plan.plan_date) bits.push(st.plan.plan_date);
            if (st.plan.park_name) bits.push(st.plan.park_name);
            if (st.plan.shared_with_park) bits.push('shared with the park');
            if (!st.plan.mine && st.plan.owner) bits.push('by ' + st.plan.owner + ' (read only)');
            s.appendChild(el(doc, 'p', 'bgx-muted', bits.join(' · ')));
            var row = el(doc, 'div', 'bgx-row no-print');
            var pr = el(doc, 'button', 'bgl-btn bgx-big', 'Print the run sheet'); pr.type = 'button';
            pr.addEventListener('click', function () { win.print(); });
            row.appendChild(pr);
            if (canEdit) {
                var ed = el(doc, 'details', 'bgx-edit');
                ed.appendChild(el(doc, 'summary', 'bgx-sum', 'Rename, date and sharing'));
                var t = el(doc, 'input', 'bgx-input'); t.type = 'text'; t.maxLength = 120; t.value = st.plan.title; t.setAttribute('aria-label', 'Plan name');
                var d = el(doc, 'input', 'bgx-input'); d.type = 'date'; d.value = st.plan.plan_date || ''; d.setAttribute('aria-label', 'Day');
                var pk = el(doc, 'select', 'bgx-input'); pk.setAttribute('aria-label', 'Park');
                var none = el(doc, 'option', '', 'No park'); none.value = '0'; pk.appendChild(none);
                (cfg.parks || []).forEach(function (p) { var o = el(doc, 'option', '', p.name); o.value = String(p.id); if (p.id === st.plan.park_id) o.selected = true; pk.appendChild(o); });
                var shLab = el(doc, 'label', 'bgx-check');
                var sh = el(doc, 'input'); sh.type = 'checkbox'; sh.checked = !!st.plan.shared_with_park;
                shLab.appendChild(sh); shLab.appendChild(doc.createTextNode(' Let officers of this park read it'));
                var save = el(doc, 'button', 'bgl-btn bgx-big', 'Save details'); save.type = 'button';
                save.addEventListener('click', function () {
                    save.disabled = true;
                    call(win, cfg, 'plan_update', { id: st.plan.id, title: t.value, plan_date: d.value, park_id: pk.value, shared_with_park: sh.checked ? '1' : '' }, true).then(function (r) {
                        save.disabled = false;
                        if (r.status === 0) { refresh().then(function () { say(status, 'Saved.'); }); } else say(status, r.error || 'Could not save.', true);
                    });
                });
                [t, d, pk, shLab, save].forEach(function (n) { ed.appendChild(n); });
                row.appendChild(ed);
                var del = el(doc, 'button', 'bgl-btn bgx-big bgx-danger', 'Delete plan'); del.type = 'button';
                del.addEventListener('click', function () {
                    if (!win.orkConfirm) return;
                    win.orkConfirm({ title: 'Delete this plan?', body: 'The plan and its list of games are removed. The games stay in the library.', confirmLabel: 'Delete' }).then(function (ok) {
                        if (!ok) return;
                        call(win, cfg, 'plan_delete', { id: st.plan.id }, true).then(function (r) {
                            if (r.status === 0) win.location.href = cfg.uir + 'BattleGameX/plans'; else say(status, r.error || 'Could not delete.', true);
                        });
                    });
                });
                row.appendChild(del);
            }
            s.appendChild(row);
            return s;
        }

        function drawItems(status) {
            var s = el(doc, 'section', 'bgx-box');
            s.appendChild(el(doc, 'h2', '', 'Games'));
            if (!st.items.length) s.appendChild(el(doc, 'p', 'bgx-muted', 'Nothing here yet.'));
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
                }
                li.appendChild(head);
                var lab = el(doc, 'label', 'bgx-minutes');
                lab.appendChild(doc.createTextNode('Minutes '));
                var m = el(doc, 'input', 'bgx-input bgx-num'); m.type = 'number'; m.min = '1'; m.max = '600'; m.inputMode = 'numeric';
                m.value = it.minutes === null || it.minutes === undefined ? '' : String(it.minutes);
                m.placeholder = it.default_minutes ? String(it.default_minutes) : '';
                m.disabled = !canEdit;
                m.addEventListener('change', function () { it.minutes = m.value === '' ? null : Number(m.value); st.dirty = true; });
                lab.appendChild(m);
                li.appendChild(lab);
                var n = el(doc, 'input', 'bgx-input'); n.type = 'text'; n.maxLength = 200; n.value = it.note || ''; n.placeholder = 'Note'; n.setAttribute('aria-label', 'Note for ' + it.title);
                n.disabled = !canEdit;
                n.addEventListener('change', function () { it.note = n.value; st.dirty = true; });
                li.appendChild(n);
                var co = st.analysis.changeovers.filter(function (c) { return c.after_sort === i - 1; })[0];
                if (co && co.props_needed.length) li.appendChild(el(doc, 'p', 'bgx-carry', 'Bring out: ' + co.props_needed.join(', ')));
                if (canEdit) {
                    var row = el(doc, 'div', 'bgx-row no-print');
                    [['Up', -1], ['Down', 1]].forEach(function (d) {
                        var b = el(doc, 'button', 'bgl-btn bgx-big', d[0]); b.type = 'button';
                        b.disabled = (d[1] < 0 && i === 0) || (d[1] > 0 && i === st.items.length - 1);
                        b.addEventListener('click', function () { st.items = moveItem(st.items, i, d[1]); st.dirty = true; draw(); });
                        row.appendChild(b);
                    });
                    var rm = el(doc, 'button', 'bgl-btn bgx-big', 'Remove'); rm.type = 'button';
                    rm.addEventListener('click', function () { st.items.splice(i, 1); st.dirty = true; draw(); });
                    row.appendChild(rm);
                    li.appendChild(row);
                }
                ol.appendChild(li);
            });
            s.appendChild(ol);
            if (canEdit) {
                var save = el(doc, 'button', 'bgl-btn bgl-btn-primary bgx-big no-print', 'Save the plan'); save.type = 'button';
                save.addEventListener('click', function () {
                    save.disabled = true;
                    call(win, cfg, 'plan_items_save', { id: st.plan.id, items: itemsPayload(rows()) }, true).then(function (r) {
                        save.disabled = false;
                        if (r.status === 0) refresh().then(function () { say(status, 'Saved.'); });
                        else say(status, r.csrf ? 'Your session expired. Reload the page and try again.' : (r.error || 'Could not save.'), true);
                    });
                });
                s.appendChild(save);
            }
            return s;
        }

        function drawAdd(status) {
            var s = el(doc, 'section', 'bgx-box no-print');
            s.appendChild(el(doc, 'h2', '', 'Add a game'));
            var q = el(doc, 'input', 'bgx-input'); q.type = 'search'; q.placeholder = 'Search the library'; q.setAttribute('aria-label', 'Search the library');
            var go = el(doc, 'button', 'bgl-btn bgx-big', 'Search'); go.type = 'button';
            var out = el(doc, 'ul', 'bgx-results');
            function add(game) {
                var res = addGame(rows(), game.id);
                if (!res.added) { say(status, res.reason, true); return; }
                st.items.push({ id: 0, game_id: game.id, hidden: false, title: game.title, minutes: null, default_minutes: null, note: '' });
                st.dirty = true; draw();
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
            [q, go, out].forEach(function (n) { s.appendChild(n); });
            return s;
        }

        function drawFill(status) {
            var s = el(doc, 'section', 'bgx-box no-print');
            s.appendChild(el(doc, 'h2', '', 'Fill it for me'));
            var n = el(doc, 'input', 'bgx-input'); n.type = 'number'; n.min = '1'; n.max = '2000'; n.inputMode = 'numeric'; n.placeholder = 'How many players?'; n.setAttribute('aria-label', 'Players');
            var go = el(doc, 'button', 'bgl-btn bgx-big', 'Suggest a day'); go.type = 'button';
            var out = el(doc, 'ul', 'bgx-results');
            go.addEventListener('click', function () {
                out.textContent = '';
                call(win, cfg, 'plan_fill', { plan_id: st.plan.id, n: n.value, park_id: st.plan.park_id || '', date: st.plan.plan_date || '' }, false).then(function (r) {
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
                            st.dirty = true; draw();
                        });
                        li.appendChild(b);
                        out.appendChild(li);
                    });
                    if (!(r.proposals || []).length) out.appendChild(el(doc, 'li', 'bgx-muted', 'Nothing fits that headcount yet.'));
                });
            });
            [n, go, out].forEach(function (x) { s.appendChild(x); });
            return s;
        }

        function drawAnalysis() {
            var a = st.analysis;
            var s = el(doc, 'section', 'bgx-box');
            s.appendChild(el(doc, 'h2', '', 'The day'));
            s.appendChild(el(doc, 'p', 'bgx-total', 'About ' + hours(a.total_minutes)));
            if (st.dirty) s.appendChild(el(doc, 'p', 'bgx-muted no-print', 'Unsaved changes: the figures update when you save.'));
            a.warnings.forEach(function (w) { s.appendChild(el(doc, 'p', 'bgx-warn', w)); });
            return s;
        }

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
                var b = el(doc, 'button', 'bgl-btn bgx-big', p.title + (p.plan_date ? ' (' + p.plan_date + ')' : ''));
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

    return { moveItem: moveItem, itemsPayload: itemsPayload, addGame: addGame, hours: hours, start: start, MAX_ITEMS: MAX_ITEMS };
}));
