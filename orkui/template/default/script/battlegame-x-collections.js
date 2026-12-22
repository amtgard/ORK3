/*
 * CA-06 collections. Three small jobs in one file:
 *   1. the list page (#bgx-col-list): tabs Mine / My park / My kingdom / Public, and a form to start one;
 *   2. the collection page (#bgx-col): the members you may see; the owner renames, reorders, notes, removes, searches to add, picks who
 *      sees it and turns the share link on or off; an ORK admin may remove the collection;
 *   3. "Add to collection" on a game page (#bgx-col-add): a small picker of your collections.
 * Every server string goes in with textContent or .value. Pure helpers are exported for node tests.
 */
(function (root, factory) {
    var api = factory(root);
    if (typeof module === 'object' && module.exports) module.exports = api;
    else if (root.document) api.start(root);
}(typeof window !== 'undefined' ? window : globalThis, function (root) {
    'use strict';

    var MAX_ITEMS = 100;
    var TABS = [['mine', 'Mine'], ['park', 'My park'], ['kingdom', 'My kingdom'], ['public', 'Public']];
    var VIS = [['private', 'Only me'], ['park', 'My park'], ['kingdom', 'My kingdom'], ['public', 'Everyone']];

    // ------------------------------------------------------------------ pure helpers

    function moveItem(items, i, dir) {
        var j = i + dir;
        if (i < 0 || i >= items.length || j < 0 || j >= items.length) return items;
        var out = items.slice();
        var t = out[i]; out[i] = out[j]; out[j] = t;
        return out;
    }
    function itemsPayload(items) {
        return items.map(function (it) { return { game_id: it.id, note: it.note || '' }; });
    }
    function addGame(items, game) {
        if (items.some(function (r) { return r.id === game.id; })) return { items: items, added: false, reason: 'It is already in this collection.' };
        if (items.length >= MAX_ITEMS) return { items: items, added: false, reason: 'A collection holds at most ' + MAX_ITEMS + ' games.' };
        return { items: items.concat([{ id: game.id, title: game.title, summary: game.summary || '', note: '' }]), added: true, reason: '' };
    }
    /** The address a share link opens. */
    function shareUrl(base, origin, slug) { return (origin || '') + base + 'BattleGameX/c/' + encodeURIComponent(slug); }
    function countLabel(n) { return n + (n === 1 ? ' game' : ' games'); }

    // ------------------------------------------------------------------ plumbing

    function el(doc, tag, cls, text) {
        var n = doc.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    function call(win, cfg, action, fields, core) {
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
    function say(node, text, bad) { node.textContent = text; node.className = bad ? 'bgx-col-msg bgx-col-bad' : 'bgx-col-msg'; }
    function failText(r, fallback) { return r.csrf ? 'Your session expired. Reload the page and try again.' : (r.error || fallback); }

    // ------------------------------------------------------------------ the list page

    function listPage(win, cfg, box) {
        var doc = win.document;
        var tab = cfg.tab;
        var tabs = el(doc, 'div', 'rp-filter-pills bgl-scopes'); tabs.setAttribute('role', 'group'); tabs.setAttribute('aria-label', 'Collections');
        var out = el(doc, 'div', '');
        var msg = el(doc, 'p', 'bgx-col-msg'); msg.setAttribute('role', 'status');
        var layout = el(doc, 'div', 'rp-body');
        box.textContent = '';
        if (cfg.signedIn) {
            var start = win.BglShell.card(doc, 'fa-plus', 'Start a collection', 'no-print');
            var create = el(doc, 'form');
            var title = el(doc, 'input', 'bgx-col-input'); title.type = 'text'; title.maxLength = 120;
            var go = el(doc, 'button', 'bgl-btn bgl-btn-primary bgx-col-big', 'Create collection'); go.type = 'submit';
            [win.BglShell.field(doc, 'Collection name', title), go].forEach(function (n) { create.appendChild(n); });
            create.addEventListener('submit', function (e) {
                e.preventDefault();
                go.disabled = true;
                call(win, cfg, 'collection_create', { title: title.value }).then(function (r) {
                    go.disabled = false;
                    if (r.status === 0) { win.location.href = cfg.uir + 'BattleGameX/collection/' + encodeURIComponent(String(r.collection_id)); return; }
                    say(msg, failText(r, 'Could not create the collection.'), true);
                });
            });
            start.body.appendChild(create);
            var side = el(doc, 'div', 'rp-sidebar'); side.appendChild(start.card); layout.appendChild(side);
        }
        var main = el(doc, 'div', 'rp-table-area');
        [tabs, out, msg].forEach(function (n) { main.appendChild(n); });
        layout.appendChild(main); box.appendChild(layout);

        function paint(list, more) {
            out.textContent = '';
            if (list.length) {
                var t = win.BglShell.table(['Name', 'Games', 'Shared with', 'Kept by'], list.map(function (c) {
                    return [{ text: c.title, href: cfg.uir + 'BattleGameX/collection/' + encodeURIComponent(String(c.id)), note: c.description, sort: c.title },
                        { text: String(c.item_count), sort: c.item_count }, c.scope_label, c.mine ? 'You' : (c.owner || '')];
                }));
                out.appendChild(t);
                win.BglShell.sortable(t);
            }
            if (!list.length) out.appendChild(win.BglShell.empty(doc, 'fa-layer-group', tab === 'mine' ? 'You have no collections yet.' : 'No collections here yet.', tab === 'mine' ? 'Name one under "Start a collection", then add games to it.' : 'Collections show here when their keeper shares them this widely.'));
            if (more) out.appendChild(el(doc, 'p', 'bgx-col-muted', 'Only the newest are shown.'));
        }
        function drawTabs() {
            tabs.textContent = '';
            TABS.forEach(function (t) {
                if (!cfg.signedIn && t[0] !== 'public') return;
                var b = el(doc, 'button', 'rp-filter-pill' + (t[0] === tab ? ' active' : ''), t[1]); b.type = 'button';
                b.setAttribute('aria-pressed', t[0] === tab ? 'true' : 'false');
                b.addEventListener('click', function () {
                    tab = t[0]; drawTabs(); out.textContent = ''; say(msg, 'Loading...');
                    call(win, cfg, 'collection_list', { tab: tab }).then(function (r) {
                        if (r.status !== 0) { say(msg, r.error || 'Could not load.', true); return; }
                        say(msg, ''); paint(r.collections || [], r.has_more);
                    });
                });
                tabs.appendChild(b);
            });
        }
        drawTabs();
        paint(cfg.initial.collections || [], cfg.initial.has_more);
    }

    // ------------------------------------------------------------------ the collection page

    function collectionPage(win, cfg, box) {
        var doc = win.document;
        var st = { c: cfg.initial.collection, items: cfg.initial.items.slice(), dirty: false };

        function reload() {
            return call(win, cfg, 'collection_get', { id: st.c.id }).then(function (r) {
                if (r.status !== 0) return;
                st.c = r.collection; st.items = r.items; st.dirty = false; draw();
            });
        }
        function draw() {
            box.textContent = '';
            var status = el(doc, 'p', 'bgx-col-msg'); status.setAttribute('role', 'status');
            win.BglShell.setTitle(doc, st.c.title);
            var meta = doc.getElementById('bgx-col-meta');
            if (meta) meta.textContent = [st.c.scope_label, countLabel(st.items.length), st.c.owner ? 'by ' + st.c.owner : ''].filter(Boolean).join(' · ');
            var layout = el(doc, 'div', 'rp-body');
            var side = el(doc, 'div', 'rp-sidebar rp-sidebar-wide no-print');
            var main = el(doc, 'div', 'rp-table-area');
            if (st.c.description) main.appendChild(el(doc, 'p', '', st.c.description));
            main.appendChild(drawMembers(status));
            main.appendChild(status);
            if (cfg.isAdmin) {
                var rm = el(doc, 'button', 'bgl-btn bgx-col-big', 'Remove (admin)'); rm.type = 'button';
                rm.addEventListener('click', function () {
                    if (!win.orkConfirm) return;
                    win.orkConfirm({ title: 'Remove this collection?', body: 'It disappears for everyone, its owner included.', confirmLabel: 'Remove' }).then(function (ok) {
                        if (!ok) return;
                        call(win, cfg, 'collection_remove', { id: st.c.id }).then(function (r) {
                            if (r.status === 0) win.location.href = cfg.uir + 'BattleGameX/collections'; else say(status, failText(r, 'Could not remove it.'), true);
                        });
                    });
                });
                var adm = el(doc, 'div', 'bgx-col-actions no-print'); adm.appendChild(rm); main.appendChild(adm);
            }
            if (st.c.can_edit) { [drawAdd(status), drawShare(status), drawEdit(status)].forEach(function (n) { side.appendChild(n); }); layout.appendChild(side); }
            layout.appendChild(main);
            box.appendChild(layout);
        }

        var pr = doc.getElementById('bgx-col-print');
        if (pr) pr.addEventListener('click', function () { win.print(); });

        function drawMembers(status) {
            var s = el(doc, 'section', 'bgl-section');
            s.appendChild(el(doc, 'h2', '', 'Games'));
            var ul = el(doc, 'ul', 'bgx-col-members');
            st.items.forEach(function (it, i) {
                var li = el(doc, 'li', 'bgx-col-member');
                var h = el(doc, 'div', 'bgx-col-member-head');
                var a = el(doc, 'a', '', it.title); a.href = cfg.uir + 'BattleGame/game/' + encodeURIComponent(String(it.id));
                h.appendChild(a);
                var bits = [];
                if (it.total_min) bits.push(it.total_min + (it.total_max && it.total_max !== it.total_min ? ' to ' + it.total_max : '') + ' players');
                if (it.duration_min) bits.push(it.duration_min + ' min');
                if (bits.length) h.appendChild(el(doc, 'span', 'bgx-col-muted', bits.join(' · ')));
                li.appendChild(h);
                if (st.c.can_edit) {
                    var n = el(doc, 'input', 'bgx-col-input no-print'); n.type = 'text'; n.maxLength = 200; n.value = it.note || ''; n.placeholder = 'Note'; n.setAttribute('aria-label', 'Note for ' + it.title);
                    n.addEventListener('input', function () { it.note = n.value; st.dirty = true; });
                    var line = el(doc, 'div', 'bgx-col-line');
                    line.appendChild(n);
                    li.appendChild(line);
                    var act = el(doc, 'div', 'bgx-col-actions no-print');
                    [['Up', -1], ['Down', 1]].forEach(function (d) {
                        var b = el(doc, 'button', 'bgl-btn bgx-col-big', d[0]); b.type = 'button';
                        b.setAttribute('aria-label', 'Move ' + it.title + ' ' + d[0].toLowerCase());
                        b.setAttribute('data-move', it.id + ':' + d[1]);
                        b.disabled = (d[1] < 0 && i === 0) || (d[1] > 0 && i === st.items.length - 1);
                        b.addEventListener('click', function () {
                            st.items = moveItem(st.items, i, d[1]); st.dirty = true; draw();
                            // The list is redrawn: keep the focus on the same game's button (or its other one at the end of the list).
                            var again = box.querySelector('[data-move="' + it.id + ':' + d[1] + '"]');
                            if (again && again.disabled) again = box.querySelector('[data-move="' + it.id + ':' + (-d[1]) + '"]');
                            if (again) again.focus();
                        });
                        act.appendChild(b);
                    });
                    var x = el(doc, 'button', 'bgl-btn bgx-col-big', 'Remove'); x.type = 'button';
                    x.setAttribute('aria-label', 'Remove ' + it.title);
                    x.addEventListener('click', function () { st.items.splice(i, 1); st.dirty = true; draw(); });
                    act.appendChild(x);
                    line.appendChild(act);
                } else if (it.note) {
                    li.appendChild(el(doc, 'p', 'bgx-col-muted', it.note));
                }
                ul.appendChild(li);
            });
            s.appendChild(ul);
            if (!st.items.length) s.appendChild(win.BglShell.empty(doc, 'fa-chess-knight', 'No games to show yet.', st.c.can_edit ? 'Search the library under "Add a game", then save the list.' : ''));
            if (st.c.can_edit) {
                var save = el(doc, 'button', 'bgl-btn bgl-btn-primary bgx-col-big no-print', 'Save the list'); save.type = 'button';
                save.addEventListener('click', function () {
                    save.disabled = true;
                    call(win, cfg, 'collection_items_save', { id: st.c.id, items: itemsPayload(st.items) }).then(function (r) {
                        save.disabled = false;
                        if (r.status === 0) reload().then(function () { say(status, 'Saved.'); }); else say(status, failText(r, 'Could not save.'), true);
                    });
                });
                s.appendChild(save);
                if (st.dirty) s.appendChild(el(doc, 'p', 'bgx-col-muted no-print', 'Unsaved changes.'));
            }
            return s;
        }

        function drawEdit(status) {
            var k = win.BglShell.card(doc, 'fa-pen', 'Name and who can see it'), s = k.body;
            var t = el(doc, 'input', 'bgx-col-input'); t.type = 'text'; t.maxLength = 120; t.value = st.c.title;
            var d = el(doc, 'textarea', 'bgx-col-input'); d.maxLength = 1000; d.rows = 3; d.value = st.c.description;
            var save = el(doc, 'button', 'bgl-btn bgx-col-big', 'Save details'); save.type = 'button';
            save.addEventListener('click', function () {
                save.disabled = true;
                call(win, cfg, 'collection_update', { id: st.c.id, title: t.value, description: d.value }).then(function (r) {
                    save.disabled = false;
                    if (r.status === 0) reload().then(function () { say(status, 'Saved.'); }); else say(status, failText(r, 'Could not save.'), true);
                });
            });
            var vis = el(doc, 'select', 'bgx-col-input');
            VIS.forEach(function (v) { var o = el(doc, 'option', '', v[1]); o.value = v[0]; if (v[0] === st.c.visibility) o.selected = true; vis.appendChild(o); });
            var vb = el(doc, 'button', 'bgl-btn bgx-col-big', 'Change who can see it'); vb.type = 'button';
            vb.addEventListener('click', function () {
                vb.disabled = true;
                call(win, cfg, 'collection_visibility', { id: st.c.id, visibility: vis.value }).then(function (r) {
                    vb.disabled = false;
                    if (r.status === 0) reload().then(function () { say(status, 'Saved.'); }); else say(status, failText(r, 'Could not change it.'), true);
                });
            });
            var del = el(doc, 'button', 'bgl-btn bgx-col-big bgx-col-danger', 'Delete collection'); del.type = 'button';
            del.addEventListener('click', function () {
                if (!win.orkConfirm) return;
                win.orkConfirm({ title: 'Delete this collection?', body: 'The collection is removed. The games stay in the library.', confirmLabel: 'Delete' }).then(function (ok) {
                    if (!ok) return;
                    call(win, cfg, 'collection_delete', { id: st.c.id }).then(function (r) {
                        if (r.status === 0) { st.dirty = false; win.location.href = cfg.uir + 'BattleGameX/collections'; } else say(status, failText(r, 'Could not delete.'), true);
                    });
                });
            });
            var who = win.BglShell.row(doc, 'bgl-form-split', [win.BglShell.field(doc, 'Who can see it', vis), win.BglShell.row(doc, 'bgl-form-end', [vb])]);
            var end = win.BglShell.row(doc, 'bgl-form-split', [del]);
            [win.BglShell.field(doc, 'Collection name', t), win.BglShell.field(doc, 'Description', d), save, who, end].forEach(function (n) { s.appendChild(n); });
            return k.card;
        }

        function drawShare(status) {
            var k = win.BglShell.card(doc, 'fa-link', 'Share link'), s = k.body;
            if (st.c.share_slug) {
                var u = el(doc, 'p', 'bgx-col-share', shareUrl(cfg.uir, win.location.origin, st.c.share_slug));
                s.appendChild(u);
                s.appendChild(el(doc, 'p', 'bgx-col-muted', 'Anyone with the link sees this collection, but only the games they could already see.'));
            } else {
                s.appendChild(el(doc, 'p', 'bgx-col-muted', 'The link is off.'));
            }
            var row = el(doc, 'div', 'bgx-col-actions');
            [st.c.share_slug ? [['off', 'Turn the link off'], ['regenerate', 'Make a new link']] : [['on', 'Turn the link on']]][0].forEach(function (m) {
                var b = el(doc, 'button', 'bgl-btn bgx-col-big', m[1]); b.type = 'button';
                b.addEventListener('click', function () {
                    b.disabled = true;
                    call(win, cfg, 'collection_share_link', { id: st.c.id, mode: m[0] }).then(function (r) {
                        b.disabled = false;
                        if (r.status === 0) reload(); else say(status, failText(r, 'Could not change the link.'), true);
                    });
                });
                row.appendChild(b);
            });
            s.appendChild(row);
            return k.card;
        }

        function drawAdd(status) {
            var k = win.BglShell.card(doc, 'fa-plus', 'Add a game'), s = k.body;
            var q = el(doc, 'input', 'bgx-col-input'); q.type = 'search'; q.placeholder = 'Search the library'; q.setAttribute('aria-label', 'Search the library');
            var go = el(doc, 'button', 'bgl-btn bgx-col-big', 'Search'); go.type = 'button';
            var out = el(doc, 'ul', 'bgx-col-rows');
            q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); go.click(); } });   // the box is not in a form
            go.addEventListener('click', function () {
                out.textContent = '';
                call(win, cfg, 'search', { q: q.value, per_page: 10 }, true).then(function (r) {
                    if (r.status !== 0) { say(status, r.error || 'Search failed.', true); return; }
                    (r.rows || []).forEach(function (g) {
                        var li = el(doc, 'li', 'bgx-col-row');
                        li.appendChild(el(doc, 'span', '', g.title));
                        var b = el(doc, 'button', 'bgl-btn', 'Add'); b.type = 'button';
                        b.addEventListener('click', function () {
                            var res = addGame(st.items, g);
                            if (!res.added) { say(status, res.reason, true); return; }
                            st.items = res.items; st.dirty = true; draw();
                        });
                        li.appendChild(b);
                        out.appendChild(li);
                    });
                    if (!(r.rows || []).length) out.appendChild(el(doc, 'li', 'bgx-col-muted', 'No games found.'));
                });
            });
            [win.BglShell.row(doc, 'bgl-inline', [q, go]), out].forEach(function (n) { s.appendChild(n); });
            return k.card;
        }

        // Reordering, notes and added games are held until "Save the list": ask before leaving with that unsaved.
        win.addEventListener('beforeunload', function (e) { if (st.dirty) { e.preventDefault(); e.returnValue = ''; } });
        draw();
    }

    // ------------------------------------------------------------------ "Add to collection" on the game page

    function pick(win, cfg, gameId, anchor) {
        var doc = win.document;
        var box = anchor.nextSibling && anchor.nextSibling.className === 'bgx-col-pick' ? anchor.nextSibling : null;
        if (box) { box.remove(); return; }
        box = el(doc, 'div', 'bgx-col-pick');
        box.setAttribute('role', 'status');
        anchor.parentNode.insertBefore(box, anchor.nextSibling);
        box.appendChild(el(doc, 'p', 'bgx-col-muted', 'Loading your collections...'));
        call(win, cfg, 'collection_list', { tab: 'mine' }).then(function (r) {
            box.textContent = '';
            if (r.status !== 0) { box.appendChild(el(doc, 'p', 'bgx-col-bad', r.error || 'Could not load your collections.')); return; }
            if (!(r.collections || []).length) {
                var a = el(doc, 'a', 'bgl-btn', 'Make a collection first');
                a.href = cfg.uir + 'BattleGameX/collections';
                box.appendChild(a);
                return;
            }
            box.appendChild(el(doc, 'p', '', 'Add to which collection?'));
            r.collections.forEach(function (c) {
                var b = el(doc, 'button', 'bgl-btn bgx-col-big', c.title); b.type = 'button';
                b.addEventListener('click', function () {
                    b.disabled = true;
                    call(win, cfg, 'collection_add', { id: c.id, game_id: gameId }).then(function (s) {
                        b.disabled = false;
                        box.textContent = '';
                        var ok = s.status === 0;
                        box.appendChild(el(doc, 'p', ok ? '' : 'bgx-col-bad', ok ? (s.existing ? 'It is already in ' + c.title + '.' : 'Added to ' + c.title + '.') : failText(s, 'Could not add it.')));
                        if (ok) { var o = el(doc, 'a', 'bgl-btn', 'Open the collection'); o.href = cfg.uir + 'BattleGameX/collection/' + encodeURIComponent(String(c.id)); box.appendChild(o); }
                    });
                });
                box.appendChild(b);
            });
        });
    }

    function start(win) {
        var doc = win.document;
        var cc = win.BglCol;
        if (cc) {
            var a = doc.getElementById('bgx-col-list'), b = doc.getElementById('bgx-col');
            if (a) listPage(win, cc, a);
            if (b) collectionPage(win, cc, b);
        }
        var cfg = win.BglConfig || {};
        var addBtn = doc.getElementById('bgx-col-add');
        if (addBtn && cfg.uir) {
            var gid = parseInt(addBtn.getAttribute('data-game'), 10);
            addBtn.addEventListener('click', function () { pick(win, cfg, gid, addBtn); });
        }
    }

    return { moveItem: moveItem, itemsPayload: itemsPayload, addGame: addGame, shareUrl: shareUrl, countLabel: countLabel, start: start, MAX_ITEMS: MAX_ITEMS };
}));
