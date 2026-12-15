/*
 * battlegame-field-view.js: the read-only field page (phase 5). One IIFE, configured by window.BglConfig.
 * Draws the map with bgm-render.js (pan, zoom, layer toggles, tap a shape for its name and note), builds the
 * legend, and wires the page's actions (export, clone, share, transfer, delete, officer moderation, history).
 * All text goes through textContent; the document never becomes markup.
 */
(function () {
    'use strict';
    var cfg = window.BglConfig;
    if (!cfg || !cfg.field) return;
    var Core = window.BgmCore, R = window.BgmRender, Tools = window.BgmTools, Dialog = window.BgmDialog, Exporter = window.BgmExport;
    var field = cfg.field, doc = field.doc;
    Core.configure(cfg.catalog.map);
    var $ = function (id) { return document.getElementById(id); };
    var BASE_SCALE = 16, MIN_SCALE = 2, MAX_SCALE = 90;

    // ------------------------------------------------------------------ network

    function post(action, data) {
        var body = new URLSearchParams();
        Object.keys(data).forEach(function (k) { body.set(k, String(data[k])); });
        return fetch(cfg.uir + 'BattleGameAjax/' + action, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-Token': cfg.csrf, 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
        }).then(function (r) { return r.json(); });
    }
    function message(j, fallback) {
        if (j.errors && !Array.isArray(j.errors)) return Object.keys(j.errors).map(function (k) { return j.errors[k]; }).join(' ');
        if (j.problems && j.problems.length) return (j.error || '') + ' ' + j.problems.map(function (p) { return p.message; }).join(' ');
        return j.error || fallback;
    }
    function alertBox(title, body) { return Dialog.confirm({ title: title, body: body, confirmLabel: 'OK' }); }

    // ------------------------------------------------------------------ the map

    var host = $('bgm-view'), svg = null, popup = $('bgm-popup');
    var S = { vb: [0, 0, 10, 10], hidden: {}, showGrid: true, nav: false };

    function renderOpts() {
        var hid = new Set();
        Object.keys(S.hidden).forEach(function (k) { if (S.hidden[k]) hid.add(k); });
        return { mode: 'view', layersHidden: hid, showGrid: S.showGrid, showLabels: !S.hidden.labels, crop: false, scaleBar: true };
    }
    function draw() {
        var v = R.render({ field: doc }, renderOpts());
        if (!svg) {
            svg = R.mount(v, document);
            svg.setAttribute('class', svg.getAttribute('class') + ' bgm-view-svg');
            host.appendChild(svg);
        } else {
            var vb = svg.getAttribute('viewBox');
            R.patch(svg, v);
            svg.setAttribute('viewBox', vb);
        }
    }
    function pxPerCell() { return Core.scaleOf(svg.getBoundingClientRect(), S.vb); }
    function setView(vb) { S.vb = vb; svg.setAttribute('viewBox', vb.map(function (n) { return Math.round(n * 1000) / 1000; }).join(' ')); }
    function fit() {
        var r = svg.getBoundingClientRect();
        var b = R.contentBounds(doc, 2);
        if (!r.width || !r.height) { setView([b[0], b[1], b[2] - b[0], b[3] - b[1]]); return; }
        setView(Core.fitView(r, b, 0));
    }
    function zoomBy(f) {
        var r = svg.getBoundingClientRect();
        setView(Core.zoomView(r, S.vb, f, r.left + r.width / 2, r.top + r.height / 2, MIN_SCALE, MAX_SCALE));
    }

    draw();
    var noop = { down: function () {}, move: function () {}, up: function () {}, cancel: function () {} };
    Tools.attach(svg, {
        getTool: function () { return noop; },
        toPoint: function () { return {}; },
        panBy: function (dx, dy) { setView(Core.panView(svg.getBoundingClientRect(), S.vb, dx, dy)); },
        zoomAt: function (f, cx, cy) { setView(Core.zoomView(svg.getBoundingClientRect(), S.vb, f, cx, cy, MIN_SCALE, MAX_SCALE)); },
        isPanKey: function () { return true; }       // in the viewer one pointer pans
    });
    fit();
    if (window.ResizeObserver) new ResizeObserver(function () { setView(S.vb); }).observe(host);

    // Tap a shape: its name and note. A drag (pan) does not count as a tap.
    var down = null;
    svg.addEventListener('pointerdown', function (e) { down = { x: e.clientX, y: e.clientY, t: Date.now() }; });
    svg.addEventListener('pointerup', function (e) {
        if (!down) return;
        var moved = Math.hypot(e.clientX - down.x, e.clientY - down.y), quick = Date.now() - down.t < 700;
        down = null;
        if (moved > 6 || !quick) return;
        var p = Core.pointerCell(svg.getBoundingClientRect(), S.vb, e.clientX, e.clientY);
        var hit = Core.hitTest(doc, p.x, p.y, { locked: { terrain: S.hidden.terrain, features: S.hidden.features, nogo: S.hidden.nogo, labels: S.hidden.labels }, tolerance: 12 / Math.max(1, pxPerCell()) });
        showPopup(hit);
    });
    function showPopup(hit) {
        popup.textContent = '';
        if (!hit) { popup.hidden = true; return; }
        var title = '', note = '', kind = '';
        var cat = cfg.catalog.map.field_types;
        if (hit.kind === 'element') {
            var f = Core.findElement(doc, hit.id);
            if (!f) { popup.hidden = true; return; }
            title = f.el.name || cat[f.layer.id][f.el.type].label; note = f.el.note || ''; kind = cat[f.layer.id][f.el.type].label;
        } else if (hit.kind === 'nogo') {
            var z = Core.findNogo(doc, hit.id);
            title = z.name; note = z.note || ''; kind = 'No-go zone';
        } else {
            var l = Core.findLabel(doc, hit.id);
            title = l.text; kind = 'Label';
        }
        var strong = document.createElement('strong');
        strong.textContent = title;
        popup.appendChild(strong);
        var kindEl = document.createElement('span');
        kindEl.className = 'bgl-muted';
        kindEl.textContent = ' (' + kind + ')';
        popup.appendChild(kindEl);
        if (note) { var p = document.createElement('p'); p.textContent = note; popup.appendChild(p); }
        popup.hidden = false;
    }

    // Controls
    $('bgm-zoom-in').addEventListener('click', function () { zoomBy(1.25); });
    $('bgm-zoom-out').addEventListener('click', function () { zoomBy(1 / 1.25); });
    $('bgm-fit').addEventListener('click', fit);
    Array.prototype.forEach.call(document.querySelectorAll('[data-layer]'), function (cb) {
        cb.addEventListener('change', function () {
            var k = cb.getAttribute('data-layer');
            if (k === 'grid') S.showGrid = cb.checked; else S.hidden[k] = !cb.checked;
            draw();
        });
    });
    host.addEventListener('keydown', function (e) {
        var step = 40, k = e.key;
        if (k.indexOf('Arrow') === 0) {
            e.preventDefault();
            setView(Core.panView(svg.getBoundingClientRect(), S.vb, k === 'ArrowLeft' ? step : k === 'ArrowRight' ? -step : 0, k === 'ArrowUp' ? step : k === 'ArrowDown' ? -step : 0));
        } else if (k === '+' || k === '=') { e.preventDefault(); zoomBy(1.25); }
        else if (k === '-' || k === '_') { e.preventDefault(); zoomBy(1 / 1.25); }
        else if (k === '0') { e.preventDefault(); fit(); }
        else if (k === 'Escape') showPopup(null);
    });

    // Legend, with the no-go safety notes
    var legend = $('bgm-legend');
    R.legend({ field: doc }).forEach(function (e) {
        var li = document.createElement('li');
        li.className = 'bgm-legend-item';
        var sw = document.createElement('span');
        sw.className = 'bgm-legend-sw bgm-legend-' + String(e.swatch.type);
        if (e.swatch.key) sw.className += ' bgm-sw-' + String(e.swatch.key).replace(/[^a-z0-9_-]/g, '_');
        li.appendChild(sw);
        var t = document.createElement('span');
        t.textContent = e.label;
        li.appendChild(t);
        if (e.note) { var n = document.createElement('small'); n.className = 'bgm-legend-note'; n.textContent = ' ' + e.note; li.appendChild(n); }
        legend.appendChild(li);
    });

    // ------------------------------------------------------------------ actions

    var exportInput = { field: doc, id: field.id, version: field.version, name: field.meta.name };
    var exportBtn = $('bgm-export');
    if (exportBtn) exportBtn.addEventListener('click', function () {
        var body = document.createElement('div');
        body.className = 'bgm-exportlist';
        [['Download SVG', function () { Exporter.downloadSvg(exportInput); }], ['Download PNG', function () { Exporter.downloadPng(exportInput).catch(function () { alertBox('Export', 'Could not make the PNG.'); }); }], ['Print', function () { Exporter.print(exportInput); }]].forEach(function (b) {
            var btn = document.createElement('button');
            btn.type = 'button'; btn.className = 'bgl-btn'; btn.textContent = b[0];
            btn.addEventListener('click', b[1]);
            body.appendChild(btn);
        });
        Dialog.modal({ title: 'Export the field', body: body, cancelValue: null, buttons: [{ label: 'Close', value: null }] });
    });

    function ownerSelect(owners) {
        var sel = document.createElement('select');
        sel.className = 'bgm-input';
        sel.setAttribute('aria-label', 'Owner');
        owners.forEach(function (o, i) {
            var opt = document.createElement('option');
            opt.value = String(i);
            opt.textContent = o.type === 'player' ? 'Me (' + (cfg.persona || 'my own fields') + ')' : o.label + (o.type === 'kingdom' ? ' (kingdom)' : ' (park)');
            sel.appendChild(opt);
        });
        return sel;
    }

    var cloneBtn = $('bgm-clone');
    if (cloneBtn) cloneBtn.addEventListener('click', function () {
        var owners = cfg.owners && cfg.owners.length ? cfg.owners : [{ type: 'player', id: 0, label: 'Me' }];
        var sel = ownerSelect(owners);
        var wrap = document.createElement('label');
        wrap.className = 'bgm-field';
        var cap = document.createElement('span'); cap.textContent = 'Keep the copy under';
        wrap.appendChild(cap); wrap.appendChild(sel);
        Dialog.modal({ title: 'Clone this field', body: wrap, cancelValue: null, buttons: [{ label: 'Cancel', value: null }, { label: 'Clone', primary: true, value: true }] }).then(function (ok) {
            if (!ok) return;
            var o = owners[Number(sel.value)] || owners[0];
            var data = { id: field.id, owner_type: o.type, owner_id: o.type === 'player' ? (cfg.uid || o.id) : o.id };
            if (cfg.slug) data.slug = cfg.slug;
            post('field_clone', data).then(function (j) {
                if (j.status === 0) { window.location.href = j.url; return; }
                alertBox('Could not clone', message(j, 'Could not clone the field.'));
            });
        });
    });

    var delBtn = $('bgm-delete');
    if (delBtn) delBtn.addEventListener('click', function () {
        Dialog.confirm({ title: 'Delete this field?', body: 'It disappears from every list. Layouts built on it keep their copy of the drawing.', confirmLabel: 'Delete', danger: true }).then(function (ok) {
            if (!ok) return;
            post('field_delete', { id: field.id }).then(function (j) {
                if (j.status === 0) window.location.href = cfg.uir + 'BattleGame/fields';
                else alertBox('Could not delete', message(j, 'Could not delete the field.'));
            });
        });
    });

    // Officer and admin moderation (the phase 4 actions with subject=field)
    function moderate(btnId, action, o) {
        var btn = $(btnId);
        if (!btn) return;
        btn.addEventListener('click', function () {
            var run = function (extra) {
                var data = Object.assign({ id: field.id, subject: 'field' }, extra || {});
                btn.disabled = true;
                post(action, data).then(function (j) {
                    if (j.status === 0) { window.location.reload(); return; }
                    btn.disabled = false;
                    alertBox('Could not ' + o.verb, message(j, 'Could not ' + o.verb + '.'));
                });
            };
            if (o.reason) {
                Dialog.askText({ title: o.title, label: 'Reason (the owner will read this)', max: cfg.catalog.LIMITS.reason_chars, multiline: true, okLabel: o.okLabel, danger: !!o.danger, required: true, requiredMessage: 'Say why, so the owner understands.' }).then(function (r) { if (r !== null) run({ reason: r.trim() }); });
            } else {
                Dialog.confirm({ title: o.title, body: o.body, confirmLabel: o.okLabel }).then(function (ok) { if (ok) run(); });
            }
        });
    }
    moderate('bgm-unshare', 'unshare', { verb: 'unshare', title: 'Unshare this field', okLabel: 'Unshare', reason: true });
    moderate('bgm-remove', 'remove', { verb: 'remove', title: 'Remove this field', okLabel: 'Remove', reason: true, danger: true });
    moderate('bgm-release', 'release', { verb: 'release', title: 'Release this field?', body: 'The owner will be able to share it again.', okLabel: 'Release' });
    moderate('bgm-restore', 'restore', { verb: 'restore', title: 'Restore this field?', body: 'It returns to the library as it was.', okLabel: 'Restore' });

    // Sharing panel (managers)
    var vis = $('bgm-visibility');
    if (vis) {
        var statusEl = $('bgm-share-status'), link = $('bgm-link');
        var say = function (m) { statusEl.textContent = m; };
        vis.addEventListener('change', function () {
            post('field_visibility', { id: field.id, visibility: vis.value }).then(function (j) {
                if (j.status === 0) { $('bgm-visibility-note').textContent = j.scope_label || ''; say('Saved.'); return; }
                say(message(j, 'Could not change who can see this field.'));
                vis.value = field.visibility;
            });
        });
        var linkCall = function (mode) {
            post('field_share_link', { id: field.id, mode: mode }).then(function (j) {
                if (j.status === 0) { link.value = j.share_url || ''; say(j.share_url ? 'The link is on.' : 'The link is off.'); return; }
                say(message(j, 'Could not change the link.'));
            });
        };
        $('bgm-link-on').addEventListener('click', function () { linkCall('on'); });
        $('bgm-link-new').addEventListener('click', function () { linkCall('regenerate'); });
        $('bgm-link-off').addEventListener('click', function () { linkCall('off'); });
        $('bgm-link-copy').addEventListener('click', function () {
            if (!link.value) { say('Turn the link on first.'); return; }
            var done = function () { say('Link copied.'); };
            if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(link.value).then(done, function () { link.select(); say('Press Ctrl+C to copy.'); });
            else { link.select(); say('Press Ctrl+C to copy.'); }
        });
        var tsel = $('bgm-transfer-to'), tbtn = $('bgm-transfer');
        if (tsel && tbtn) {
            var orgs = (cfg.owners || []).filter(function (o) { return o.type !== 'player'; });
            if (!orgs.length) { $('bgm-transfer-wrap').hidden = true; }
            orgs.forEach(function (o, i) {
                var opt = document.createElement('option');
                opt.value = String(i);
                opt.textContent = o.label + (o.type === 'kingdom' ? ' (kingdom)' : ' (park)');
                tsel.appendChild(opt);
            });
            tbtn.addEventListener('click', function () {
                var o = orgs[Number(tsel.value)];
                if (!o) return;
                Dialog.confirm({ title: 'Move this field?', body: 'It will belong to ' + o.label + ' and its officers will manage it.', confirmLabel: 'Move' }).then(function (ok) {
                    if (!ok) return;
                    post('field_transfer', { id: field.id, owner_type: o.type, owner_id: o.id }).then(function (j) {
                        if (j.status === 0) window.location.reload(); else say(message(j, 'Could not move the field.'));
                    });
                });
            });
        }
    }

    // History (managers, moderators, admins)
    var hist = $('bgm-history');
    if (hist) {
        var WORDS = { create: 'Created', copy: 'Cloned', delete: 'Deleted', visibility: 'Changed who can see it', link_on: 'Turned on the share link', link_off: 'Turned off the share link', link_regen: 'Made a new share link', unshare: 'Unshared', release: 'Released the hold', remove: 'Removed', restore: 'Restored', transfer: 'Moved to a park or kingdom' };
        var VIS = { private: 'private', park: 'park', kingdom: 'kingdom', public: 'everyone' };
        hist.addEventListener('toggle', function () {
            var list = $('bgm-history-list');
            if (!hist.open || list.getAttribute('data-loaded')) return;
            list.setAttribute('data-loaded', '1');
            post('activity', { id: field.id, subject: 'field' }).then(function (j) {
                if (j.status !== 0) { list.textContent = ''; var li = document.createElement('li'); li.textContent = 'Could not load the history.'; list.appendChild(li); return; }
                (j.rows || []).forEach(function (row) {
                    var words = WORDS[row.action] || row.action, d = row.detail || '';
                    if (row.action === 'visibility' && /^(\w+) -> (\w+)$/.test(d)) words = 'Shared with ' + (VIS[d.split(' -> ')[0]] || '') + ' → ' + (VIS[d.split(' -> ')[1]] || '');
                    else if (row.action === 'copy' && d) words = 'Cloned ' + d;
                    else if (d && (row.action === 'unshare' || row.action === 'remove')) words += ': ' + d;
                    var when = row.at ? new Date(String(row.at).replace(' ', 'T')) : null;
                    var dateText = when && !isNaN(when) ? when.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '';
                    var li = document.createElement('li');
                    li.textContent = [dateText, row.by && row.by.persona ? row.by.persona : '', words].filter(Boolean).join(' · ');
                    list.appendChild(li);
                });
            });
        });
    }
})();
