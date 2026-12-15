/*
 * BgmEditor (window.BgmEditor): the field map editor screen (phase 5, base mode).
 *
 * mount(rootEl, BglConfig) builds the screen: toolbar, palette, canvas, side panel, status bar. All the logic
 * that can be tested without a browser lives in bgm-core.js (geometry, validation, editing), bgm-tools.js
 * (the tools) and bgm-store.js (undo and save queue); this file is DOM and wiring. Text from the document
 * only ever reaches the page through textContent and value, never markup.
 *
 * After mount, window.BgmEditor.store is the live store (the tests read store.doc()).
 */
(function (root, factory) {
    var api = factory(root.BgmCore, root.BgmRender, root.BgmStore, root.BgmTools, root.BgmExport, root.BgmDialog);
    root.BgmEditor = api;
})(this, function (Core, R, Store, Tools, Exporter, Dialog) {
    'use strict';

    var api = { store: null, state: null, mount: mount };

    var TOOL_KEYS = { v: 'select', b: 'paint', e: 'erase', r: 'rect', l: 'line', p: 'polygon', t: 'label', m: 'measure' };
    var TOOL_LABELS = [
        ['select', 'Select', 'V', 'fa-mouse-pointer'], ['paint', 'Paint', 'B', 'fa-paint-brush'], ['erase', 'Erase', 'E', 'fa-eraser'],
        ['rect', 'Rectangle', 'R', 'fa-vector-square'], ['line', 'Line', 'L', 'fa-minus'], ['polygon', 'Polygon', 'P', 'fa-draw-polygon'],
        ['label', 'Label', 'T', 'fa-font'], ['measure', 'Measure', 'M', 'fa-ruler']
    ];
    var LAYOUT_LAYER_ROWS = [['labels', 'Labels'], ['markers', 'Markers'], ['structures', 'Walls and boundaries'], ['zones', 'Zones'], ['annotations', 'Rings and measures']];
    var LAYER_ROWS = [['labels', 'Labels'], ['features', 'Features'], ['terrain', 'Terrain'], ['nogo', 'No-go zones'], ['playable', 'Playable area']];
    var CHECK_TEXT = {
        playable_empty: 'Paint the playable area. A field needs at least one playable cell.',
        playable_disconnected: 'The playable area is in more than one piece. That is allowed, but check it is what you meant.',
        playable_on_edge: 'Playable cells touch the edge of the canvas. Add some room around the field (Canvas size).',
        nogo_overlap: 'A no-go zone sits on playable cells.',
        nogo_name_required: 'Give every no-go zone a name.',
        too_many_elements: 'Too many shapes on this field.', too_many_labels: 'Too many labels on this field.',
        too_many_nogo: 'Too many no-go zones on this field.', too_many_runs: 'The drawing is too detailed. Use simpler shapes.',
        text_too_long: 'A name or note is too long.', label_empty: 'A label has no text.', bad_polygon: 'A polygon crosses itself.',
        out_of_grid: 'Something sits outside the canvas.', bad_attach: 'A label points at a shape that is gone.',
        in_nogo: 'This sits in a no-go zone of the field.', outside_playable: 'This sits outside the playable area.',
        bad_team_ref: 'A team on this layout is gone.', bad_objective_ref: 'An objective on this layout is gone.', bad_zone_ref: 'A zone on this layout is gone.',
        spawns_close: 'Spawn points of different teams are very close together.', spawn_near_enemy_start: 'A spawn is right beside an enemy start.',
        start_imbalance: 'This objective is much nearer one team start than another.', team_missing_start: 'A team has no start or respawn point.',
        objective_missing: 'An objective is not on the map.', marker_unassigned: 'A marker has no team or objective chosen.',
        markers_stacked: 'Two markers sit on the same square.', density_low: 'Very little room per player.',
        transform_off_grid: 'Mirroring would push something off the canvas. Move it closer to the playable area first.'
    };
    var ROT_STEPS = [];
    for (var rr = 0; rr < 360; rr += 15) ROT_STEPS.push(rr);

    // ------------------------------------------------------------------ small DOM helpers (textContent only)

    function el(tag, attrs, kids) {
        var e = document.createElement(tag);
        if (attrs) Object.keys(attrs).forEach(function (k) {
            var v = attrs[k];
            if (v === null || v === undefined || v === false) return;
            if (k === 'text') e.textContent = v;
            else if (k === 'class') e.className = v;
            else if (k === 'value') e.value = v;
            else if (k.slice(0, 2) === 'on' && typeof v === 'function') e.addEventListener(k.slice(2), v);
            else e.setAttribute(k, v === true ? '' : String(v));
        });
        (kids || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
        return e;
    }
    function icon(name) { return el('i', { 'class': 'fas ' + name, 'aria-hidden': 'true' }); }
    function clear(node) { while (node.firstChild) node.removeChild(node.firstChild); }
    function typing(target) {
        var t = target && target.tagName;
        return t === 'INPUT' || t === 'TEXTAREA' || t === 'SELECT' || (target && target.isContentEditable);
    }

    // Dialogs (a small focus trap, no native prompts) live in bgm-dialog.js, shared with the field page.
    var modal = function (o) { return Dialog.modal(o); };
    var confirmDialog = function (o) { return Dialog.confirm(o); };
    var askText = function (o) { return Dialog.askText(o); };

    // ------------------------------------------------------------------ the mount

    function mount(rootEl, cfg) {
        var cat = cfg.catalog.map;
        Core.configure(cat);
        var LAYOUT = cfg.mode === 'layout';
        if (LAYOUT) Core.setMode('layout');
        var GAME = cfg.game || null, BASE = LAYOUT && cfg.layout && cfg.layout.base ? cfg.layout.base.doc : null;
        var CONFLICTS = LAYOUT ? (cfg.conflicts || []) : [];
        var ACKS = LAYOUT ? (cfg.layout.acks || []).map(function (a) { return a.rule; }) : [];
        var S = {
            tool: 'select', armed: null, erase: false, brush: 1, ring: 20,
            locked: { labels: false, features: false, terrain: false, nogo: false, playable: false, markers: false, structures: false, zones: false },
            hidden: { labels: false, features: false, terrain: false, nogo: false, playable: false, markers: false, structures: false, zones: false, annotations: false },
            showGrid: true, selection: new Set(), vb: [0, 0, 10, 10], toolGhost: null, hover: null, cursor: null, cursorDown: false,
            spaceDown: false, clip: null, tray: [], trayNotes: [], trayArmed: null, field: LAYOUT ? { id: cfg.layout.id, version: 1, meta: { name: cfg.layout.name }, rules: [] } : cfg.field, rules: (cfg.field && cfg.field.rules) || [], status: '', problems: []
        };
        api.state = S;
        var store = null;
        var tools = null;
        var svg = null, svgWrap = null, overlayNode = null;
        var ui = {};           // named DOM nodes
        var pendingRedraw = 0, pendingChecks = 0;

        // ---- network ----
        function post(action, data) {
            var body = new URLSearchParams();
            Object.keys(data).forEach(function (k) { body.set(k, String(data[k])); });
            return fetch(cfg.uir + 'BattleGameAjax/' + action, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'X-CSRF-Token': cfg.csrf, 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString()
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (j.status === 3 && j.csrf) { flash('Your session expired. Reload the page.'); }
                if (j.status === 5) { flash('You are signed out. Sign in again, then reload.'); }
                return j;
            });
        }
        function send(json, rev) {
            if (LAYOUT) {
                return post('layout_save', { id: cfg.layout.id, rev: rev, doc: json }).then(function (j) {
                    if (j.status === 1 && j.conflicts) { CONFLICTS = j.conflicts; renderChecks(); flash('Tick "I have permission" for each site conflict to save.'); }
                    else if (j.status === 0 && j.conflicts) { CONFLICTS = j.conflicts; }
                    S.serverWarnings = j.warnings || [];
                    return { status: j.status, rev: j.rev, warnings: j.warnings, stale: j.stale, error: j.error, errors: j.errors };
                });
            }
            return post('field_save', { id: S.field.id, rev: rev, doc: json, note: '' }).then(function (j) {
                if (j.status === 0 && typeof j.version === 'number') S.field.version = j.version;   // shown in exports
                return { status: j.status, rev: j.rev, version: j.version, created: j.created, warnings: j.warnings, stale: j.stale, error: j.error, errors: j.errors };
            });
        }

        // ---- start: a new field asks a few questions first ----
        if (LAYOUT) {
            var ld = JSON.parse(JSON.stringify(cfg.layout.doc));
            ld.nogo = [];   // the editing functions expect the list; the server drops it again
            var refs = { team: GAME.teams.map(function (t) { return t.id; }), objective: GAME.objectives.map(function (o) { return o.id; }), zone: GAME.zones.map(function (z) { return z.id; }) };
            Core.setLayoutContext(BASE, refs);
            S.tray = readTray(cfg.layout.id, refs);
            begin(ld, cfg.layout.rev);
        } else if (!cfg.field) { startNew(); } else { begin(cfg.field.doc, cfg.field.rev); }

        function startNew() {
            var owners = cfg.owners || [{ type: 'player', id: cfg.uid, label: 'Me' }];
            var name = el('input', { type: 'text', 'class': 'bgm-input', maxlength: cfg.catalog.LIMITS.field_name, 'aria-label': 'Field name' });
            var owner = el('select', { 'class': 'bgm-input', 'aria-label': 'Owner' }, owners.map(function (o, i) {
                return el('option', { value: String(i), text: o.type === 'player' ? 'Me (' + (cfg.persona || 'my own fields') + ')' : o.label + (o.type === 'kingdom' ? ' (kingdom)' : ' (park)') });
            }));
            var w = el('input', { type: 'number', 'class': 'bgm-input', min: 20, max: 600, step: 5, value: 200, 'aria-label': 'Width in feet' });
            var h = el('input', { type: 'number', 'class': 'bgm-input', min: 20, max: 600, step: 5, value: 150, 'aria-label': 'Height in feet' });
            var starts = [['rect', 'Rectangle'], ['l', 'L-shape'], ['blank', 'Blank (a small square to start from)']];
            var radios = starts.map(function (s, i) {
                return el('label', { 'class': 'bgm-radio' }, [el('input', { type: 'radio', name: 'bgm-start', value: s[0], checked: i === 0 }), ' ' + s[1]]);
            });
            var form = el('div', { 'class': 'bgm-newform' }, [
                el('label', { 'class': 'bgm-field' }, [el('span', { text: 'Name' }), name]),
                el('label', { 'class': 'bgm-field' }, [el('span', { text: 'Owner' }), owner]),
                el('div', { 'class': 'bgm-row' }, [
                    el('label', { 'class': 'bgm-field' }, [el('span', { text: 'Width (ft)' }), w]),
                    el('label', { 'class': 'bgm-field' }, [el('span', { text: 'Height (ft)' }), h])]),
                el('fieldset', { 'class': 'bgm-fieldset' }, [el('legend', { text: 'Start with' })].concat(radios)),
                el('p', { 'class': 'bgm-muted', text: 'One square is 5 ft. You can change the size later.' })
            ]);
            modal({
                title: 'New field', body: form, cancelValue: null,
                buttons: [{ label: 'Cancel', value: null }, {
                    label: 'Start drawing', primary: true, value: true,
                    validate: function () {
                        if (!name.value.trim()) return 'Give the field a name.';
                        var wv = Number(w.value), hv = Number(h.value);
                        if (!(wv >= 20 && wv <= 600 && hv >= 20 && hv <= 600)) return 'Width and height must be from 20 to 600 ft.';
                        return '';
                    }
                }]
            }).then(function (ok) {
                if (!ok) { window.location.href = cfg.uir + 'BattleGame/fields'; return; }
                var o = owners[Number(owner.value)] || owners[0];
                var start = (form.querySelector('input[name="bgm-start"]:checked') || {}).value || 'rect';
                var doc = Core.newField(Number(w.value), Number(h.value), start);
                post('field_create', { owner_type: o.type, owner_id: o.id, meta: JSON.stringify({ name: name.value.trim(), surface: 'unset', environment: 'outdoor' }), doc: JSON.stringify(doc) }).then(function (j) {
                    if (j.status !== 0) {
                        var msg = j.error || 'Could not create the field.';
                        if (j.errors && !Array.isArray(j.errors)) msg = Object.keys(j.errors).map(function (k) { return j.errors[k]; }).join(' ');
                        confirmDialog({ title: 'Could not create the field', body: msg, confirmLabel: 'Try again' }).then(function () { startNew(); });
                        return;
                    }
                    S.field = { id: j.id, version: 1, meta: { name: name.value.trim() }, rules: [] };
                    try { window.history.replaceState(null, '', cfg.uir + 'BattleGame/fieldedit/' + j.id); } catch (e) { /* ignore */ }
                    begin(doc, 1);
                });
            });
        }

        // ---- build the screen ----
        function begin(doc, rev) {
            store = Store.create({ doc: doc, rev: rev, send: send, core: Core });
            api.store = store;
            if (S.field && !S.field.id && cfg.field) S.field = cfg.field;
            tools = Tools.createHandlers(toolCtx());
            build();
            store.on('change', onDocChange);
            store.on('status', renderSaveState);
            fit();
            redraw();
            renderPanel();
            renderChecks();
            renderSaveState(store.status());
            selectTool('select');
            if (window.location.hash === '#rules') openPanel('rules');
            window.addEventListener('beforeunload', function (e) {
                if (store.hasUnsaved()) { e.preventDefault(); e.returnValue = ''; return ''; }
                return undefined;
            });
        }

        function toolCtx() {
            return {
                store: store,
                armed: function () { return S.armed; }, erase: function () { return S.erase; }, brush: function () { return S.brush; },
                ring: function () { return S.ring; }, locked: function () { return S.locked; }, hidden: function () { return S.hidden; },
                selection: function () { return S.selection; },
                setSelection: function (ids) { S.selection = new Set(ids); onSelection(); },
                ghost: function (g) { S.toolGhost = g; drawOverlay(); },
                status: flash, pxPerCell: pxPerCell, now: function () { return Date.now(); }, ask: askText,
                focusSelection: function () { var f = ui.panel && ui.panel.querySelector('[data-focus-name]'); if (f) { openPanel('selection'); f.focus(); f.select && f.select(); } }
            };
        }

        function build() {
            clear(rootEl);
            ui.app = el('div', { 'class': 'bgm-app' });
            // top bar
            ui.saveState = el('span', { 'class': 'bgm-savestate', role: 'status', 'aria-live': 'polite' });
            ui.retry = el('button', { type: 'button', 'class': 'bgl-btn bgm-retry', text: 'Retry', hidden: true, onclick: function () { store.retry(); } });
            ui.title = el('h1', { 'class': 'bgm-title', text: LAYOUT ? (cfg.layout.name + ' (' + GAME.title + ')') : ((S.field && S.field.meta && S.field.meta.name) || 'Field') });
            var done = el('button', { type: 'button', 'class': 'bgl-btn bgl-btn-primary', text: 'Done', onclick: finish });
            var top = el('div', { 'class': 'bgm-topbar' }, [
                el('a', { 'class': 'bgl-btn', href: LAYOUT ? cfg.uir + 'BattleGame/edit/' + GAME.id : cfg.uir + 'BattleGame/fields' }, [icon('fa-arrow-left'), LAYOUT ? ' Game' : ' Fields']),
                ui.title, ui.saveState, ui.retry, done]);
            // toolbar
            ui.toolbar = el('div', { 'class': 'bgm-toolbar', role: 'toolbar', 'aria-label': 'Drawing tools' });
            ui.toolButtons = {};
            TOOL_LABELS.forEach(function (t) {
                var b = el('button', { type: 'button', 'class': 'bgm-tool', 'data-tool': t[0], 'data-tip': t[1] + ' (' + t[2] + ')', 'aria-pressed': 'false', 'aria-label': t[1] + ', shortcut ' + t[2], onclick: function () { selectTool(t[0]); } },
                    [icon(t[3]), el('span', { 'class': 'bgm-tool-text', text: t[1] })]);
                ui.toolButtons[t[0]] = b;
                ui.toolbar.appendChild(b);
            });
            ui.toolbar.appendChild(el('span', { 'class': 'bgm-sep' }));
            ui.undo = el('button', { type: 'button', 'class': 'bgm-tool', 'data-tip': 'Undo (Ctrl+Z)', 'aria-label': 'Undo', onclick: function () { store.undo(); flash('Undid ' + (store.redoLabel() || 'the last change').toLowerCase()); } }, [icon('fa-undo')]);
            ui.redo = el('button', { type: 'button', 'class': 'bgm-tool', 'data-tip': 'Redo (Ctrl+Shift+Z)', 'aria-label': 'Redo', onclick: function () { store.redo(); flash('Redid ' + (store.undoLabel() || 'the change').toLowerCase()); } }, [icon('fa-redo')]);
            ui.toolbar.appendChild(ui.undo); ui.toolbar.appendChild(ui.redo);
            ui.toolbar.appendChild(el('span', { 'class': 'bgm-sep' }));
            ui.zoomOut = el('button', { type: 'button', 'class': 'bgm-tool', 'data-tip': 'Zoom out (-)', 'aria-label': 'Zoom out', onclick: function () { zoomBy(1 / 1.25); } }, [icon('fa-search-minus')]);
            ui.zoomText = el('span', { 'class': 'bgm-zoomtext', 'aria-live': 'off' });
            ui.zoomIn = el('button', { type: 'button', 'class': 'bgm-tool', 'data-tip': 'Zoom in (+)', 'aria-label': 'Zoom in', onclick: function () { zoomBy(1.25); } }, [icon('fa-search-plus')]);
            ui.fit = el('button', { type: 'button', 'class': 'bgm-tool', 'data-tip': 'Fit the field (0)', 'aria-label': 'Fit to screen', onclick: function () { fit(); } }, [icon('fa-expand'), el('span', { 'class': 'bgm-tool-text', text: 'Fit' })]);
            [ui.zoomOut, ui.zoomText, ui.zoomIn, ui.fit].forEach(function (n) { ui.toolbar.appendChild(n); });
            ui.toolbar.appendChild(el('span', { 'class': 'bgm-sep' }));
            ui.gridBtn = el('button', { type: 'button', 'class': 'bgm-tool', 'data-tip': 'Show or hide the grid (G)', 'aria-label': 'Grid', 'aria-pressed': 'true', onclick: function () { S.showGrid = !S.showGrid; redraw(); syncToolbar(); } }, [icon('fa-border-all')]);
            ui.toolbar.appendChild(ui.gridBtn);
            ui.toolbar.appendChild(el('button', { type: 'button', 'class': 'bgm-tool', 'data-tip': 'Export as SVG, PNG or print', 'aria-label': 'Export', onclick: exportMenu }, [icon('fa-download'), el('span', { 'class': 'bgm-tool-text', text: 'Export' })]));
            ui.toolbar.appendChild(el('button', { type: 'button', 'class': 'bgm-tool', 'data-tip': 'Keyboard shortcuts (?)', 'aria-label': 'Keyboard shortcuts', onclick: shortcuts }, [icon('fa-keyboard')]));
            ui.sheetButtons = el('span', { 'class': 'bgm-sheetbuttons' }, [
                el('button', { type: 'button', 'class': 'bgm-tool', 'aria-label': 'Palette', onclick: function () { toggleSheet('palette'); } }, [icon('fa-th-large'), el('span', { 'class': 'bgm-tool-text', text: 'Palette' })]),
                el('button', { type: 'button', 'class': 'bgm-tool', 'aria-label': 'Panel', onclick: function () { toggleSheet('panel'); } }, [icon('fa-sliders-h'), el('span', { 'class': 'bgm-tool-text', text: 'Panel' })])
            ]);
            ui.toolbar.appendChild(ui.sheetButtons);

            // options bar
            ui.options = el('div', { 'class': 'bgm-options', 'aria-label': 'Tool options' });
            ui.siteStrip = el('div', { 'class': 'bgm-sitestrip', 'aria-label': 'Site rules', hidden: true });
            ui.rebase = el('div', { 'class': 'bgm-rebasenotice', role: 'status', hidden: true });

            // palette
            ui.palette = el('aside', { 'class': 'bgm-palette', 'aria-label': 'What to draw' });
            buildPalette();

            // canvas
            svgWrap = el('div', { 'class': 'bgm-canvas', tabindex: '0', role: 'application',
                'aria-label': 'Map canvas. Arrow keys move the cursor, Space or Enter draws with the current tool, Tab leaves the canvas.' });
            ui.hint = el('div', { 'class': 'bgm-hint', 'aria-hidden': 'true' });
            ui.empty = el('div', { 'class': 'bgm-emptyhint', hidden: true, text: 'Paint the playable area' });
            svgWrap.appendChild(ui.hint);
            svgWrap.appendChild(ui.empty);

            // panel
            ui.panel = el('aside', { 'class': 'bgm-panel', 'aria-label': 'Field details' });
            buildPanelShell();

            // status bar
            ui.statusPlay = el('span', { 'class': 'bgm-status-play' });
            ui.statusPos = el('span', { 'class': 'bgm-status-pos' });
            ui.statusMsg = el('span', { 'class': 'bgm-status-msg', role: 'status', 'aria-live': 'polite' });
            var statusbar = el('div', { 'class': 'bgm-statusbar' }, [ui.statusPlay, ui.statusPos, ui.statusMsg]);

            ui.main = el('div', { 'class': 'bgm-main' }, [ui.palette, svgWrap, ui.panel]);
            ui.app.appendChild(top); ui.app.appendChild(ui.toolbar); ui.app.appendChild(ui.options);
            if (LAYOUT) { ui.app.appendChild(ui.siteStrip); ui.app.appendChild(ui.rebase); renderSiteStrip(); renderRebaseNotice(); }
            ui.app.appendChild(ui.main); ui.app.appendChild(statusbar);
            rootEl.appendChild(ui.app);

            // the drawing
            var rendered = R.render(renderInput(), renderOpts());
            svg = R.mount(rendered, document);
            svg.setAttribute('tabindex', '-1');
            svgWrap.insertBefore(svg, ui.hint);
            Tools.attach(svg, {
                getTool: function () { return tools[S.tool]; },
                toPoint: function (cx, cy) { return Core.pointerCell(svg.getBoundingClientRect(), S.vb, cx, cy); },
                panBy: function (dx, dy) { setView(Core.panView(svg.getBoundingClientRect(), S.vb, dx, dy)); },
                zoomAt: function (f, cx, cy) { setView(Core.zoomView(svg.getBoundingClientRect(), S.vb, f, cx, cy, MIN_SCALE, MAX_SCALE)); },
                isPanKey: function () { return S.spaceDown; },
                onMove: onHover
            });
            svg.addEventListener('pointerleave', function () { S.hover = null; drawOverlay(); });
            wireTray();
            svgWrap.addEventListener('keydown', onCanvasKey);
            svgWrap.addEventListener('keyup', onCanvasKeyUp);
            svgWrap.addEventListener('focus', function () { if (!S.cursor) S.cursor = { x: Math.floor(store.doc().grid.w / 2), y: Math.floor(store.doc().grid.h / 2) }; drawOverlay(); });
            svgWrap.addEventListener('blur', function () { S.cursor = null; S.cursorDown = false; drawOverlay(); });
            document.addEventListener('keydown', onGlobalKey);
            document.addEventListener('keyup', function (e) { if (e.key === ' ') S.spaceDown = false; });
            window.addEventListener('resize', function () { setView(S.vb); });
            if (window.ResizeObserver) new ResizeObserver(function () { setView(S.vb); }).observe(svgWrap);
            syncToolbar();
        }

        var MIN_SCALE = 2, MAX_SCALE = 90, BASE_SCALE = 16;

        function pxPerCell() { return svg ? Core.scaleOf(svg.getBoundingClientRect(), S.vb) : 16; }

        // ---- view ----
        function setView(vb) {
            S.vb = vb;
            if (svg) {
                svg.setAttribute('viewBox', vb.map(function (v) { return Math.round(v * 1000) / 1000; }).join(' '));
                if (ui.zoomText) ui.zoomText.textContent = Math.round(pxPerCell() / BASE_SCALE * 100) + '%';
            }
        }
        function zoomBy(f) {
            var r = svg.getBoundingClientRect();
            setView(Core.zoomView(r, S.vb, f, r.left + r.width / 2, r.top + r.height / 2, MIN_SCALE, MAX_SCALE));
        }
        function fit() {
            var d = store.doc(), r = svg.getBoundingClientRect();
            if (!r.width || !r.height) { S.vb = [-3, -3, d.grid.w + 6, d.grid.h + 6]; setView(S.vb); return; }
            // The grid plus the north arrow above its right corner and the scale bar below it.
            setView(Core.fitView(r, [-1, -5.5, d.grid.w + 6, d.grid.h + 5.5], 0.5));
        }

        // ---- rendering ----
        function gameLookup() {
            var teams = {}, objectives = {};
            GAME.teams.forEach(function (t) { teams[t.id] = t; });
            GAME.objectives.forEach(function (o) { objectives[o.id] = o; });
            return { teams: teams, objectives: objectives };
        }
        function renderInput() {
            return LAYOUT ? { layout: store.doc(), base: BASE, game: gameLookup() } : { field: store.doc() };
        }
        function renderOpts() {
            var lh = new Set();
            Object.keys(S.hidden).forEach(function (k) { if (S.hidden[k]) lh.add(k); });
            return { mode: 'edit', layersHidden: lh, showGrid: S.showGrid, omitUi: true, selection: S.selection, showRings: !S.hidden.annotations };
        }
        function redraw() {
            if (pendingRedraw) return;
            pendingRedraw = requestAnimationFrame(function () {
                pendingRedraw = 0;
                var v = R.render(renderInput(), renderOpts());
                var vbAttr = svg.getAttribute('viewBox');
                R.patch(svg, v);
                if (vbAttr) svg.setAttribute('viewBox', vbAttr);
                overlayNode = null;
                drawOverlay();
                updateStatusBar();
            });
        }
        function drawOverlay() {
            if (!svg) return;
            var ghosts = [];
            if (S.hover && S.hover.length && (S.tool === 'paint' || S.tool === 'erase' || S.tool === 'rect')) ghosts = ghosts.concat(S.hover);
            if (S.toolGhost) ghosts = ghosts.concat(S.toolGhost);
            if (S.cursor && document.activeElement === svgWrap) ghosts.push(cursorGhost());
            var v = R.renderUi({ field: store.doc() }, { mode: 'edit', selection: S.selection, ui: { ghost: ghosts } });
            var node = R.mount(v, document);
            if (overlayNode && overlayNode.parentNode === svg) svg.replaceChild(node, overlayNode); else svg.appendChild(node);
            overlayNode = node;
        }
        function cursorGhost() {
            var d = store.doc(), c = S.cursor;
            if (S.tool === 'polygon' || S.tool === 'line') return { type: 'cursor', x: c.x - 0.18, y: c.y - 0.18, w: 0.36, h: 0.36 };
            return { type: 'cursor', x: Math.min(c.x, d.grid.w - 1), y: Math.min(c.y, d.grid.h - 1), w: 1, h: 1 };
        }
        function onHover(p) {
            S.pointerCell = p;
            var d = store.doc();
            ui.statusPos.textContent = p.cx >= 0 && p.cy >= 0 && p.cx < d.grid.w && p.cy < d.grid.h ? (p.cx * 5) + ', ' + (p.cy * 5) + ' ft' : '';
            if (S.tool === 'paint' || S.tool === 'erase') {
                var b = S.brush, off = Math.floor((b - 1) / 2), cells = [];
                for (var y = 0; y < b; y++) for (var x = 0; x < b; x++) {
                    var cx = p.cx - off + x, cy = p.cy - off + y;
                    if (cx >= 0 && cy >= 0 && cx < d.grid.w && cy < d.grid.h) cells.push([cx, cy]);
                }
                S.hover = cells.length ? [{ type: 'cells', cells: cells, erase: S.tool === 'erase' }] : null;
            } else if (S.tool === 'rect') {
                S.hover = [{ type: 'cursor', x: p.cx, y: p.cy, w: 1, h: 1 }];
            } else S.hover = null;
            drawOverlay();
        }

        function onDocChange() {
            // Keep only selected ids that still exist.
            var d = store.doc(), keep = new Set();
            S.selection.forEach(function (id) { if (Core.findElement(d, id) || Core.findNogo(d, id) || Core.findLabel(d, id)) keep.add(id); });
            S.selection = keep;
            redraw();
            if (!S.skipPanel) renderPanel();
            scheduleChecks();
            syncToolbar();
        }
        function onSelection() { drawOverlay(); renderPanel(); redraw(); }

        function updateStatusBar() {
            var d = store.doc();
            var cells = Core.setCount(Core.cellRoles(d).playable);
            ui.statusPlay.textContent = 'Playable ' + (cells * 25).toLocaleString() + ' sq ft (' + Core.sizeText(d) + ' canvas)';
            if (LAYOUT && GAME.players_max) ui.statusPlay.textContent = 'Playable ' + (cells * 25).toLocaleString() + ' sq ft · ' + GAME.players_max + ' players = ' + Math.round(cells * 25 / GAME.players_max).toLocaleString() + ' sq ft each';
            ui.empty.hidden = cells > 0;
        }
        function flash(msg) {
            S.status = msg;
            if (ui.statusMsg) ui.statusMsg.textContent = msg;
        }

        // ---- tools ----
        /** An armed tray item must not outlive a change of mind: Escape, a palette choice or a tool button drops it. */
        function disarmTray() {
            if (S.trayArmed === null || S.trayArmed === undefined) return;
            S.trayArmed = null;
            renderTray();
        }
        function selectTool(name) {
            disarmTray();
            if (tools[S.tool] && S.tool !== name) tools[S.tool].cancel();
            S.tool = name;
            S.toolGhost = null; S.hover = null;
            syncToolbar();
            drawOverlay();
        }
        function syncToolbar() {
            if (!ui.toolButtons) return;
            Object.keys(ui.toolButtons).forEach(function (k) { ui.toolButtons[k].setAttribute('aria-pressed', k === S.tool ? 'true' : 'false'); });
            ui.undo.disabled = !store.canUndo(); ui.redo.disabled = !store.canRedo();
            ui.gridBtn.setAttribute('aria-pressed', S.showGrid ? 'true' : 'false');
            // palette highlight
            ui.palette.querySelectorAll('[data-armed]').forEach(function (b) { b.setAttribute('aria-pressed', S.armed && b.getAttribute('data-armed') === armedKey(S.armed) ? 'true' : 'false'); });
            // options
            clear(ui.options);
            var t = S.tool;
            if (t === 'paint' || t === 'erase') {
                ui.options.appendChild(el('span', { 'class': 'bgm-optlabel', text: 'Brush' }));
                [1, 2, 4].forEach(function (b) {
                    ui.options.appendChild(el('button', { type: 'button', 'class': 'bgm-chip', 'aria-pressed': S.brush === b ? 'true' : 'false', text: (b * 5) + ' ft', 'aria-label': 'Brush ' + b + ' cell' + (b > 1 ? 's' : ''), onclick: function () { S.brush = b; syncToolbar(); } }));
                });
            }
            if (t === 'rect' || t === 'polygon') {
                [['Add', false], ['Subtract', true]].forEach(function (m) {
                    ui.options.appendChild(el('button', { type: 'button', 'class': 'bgm-chip', 'aria-pressed': S.erase === m[1] ? 'true' : 'false', text: m[0], onclick: function () { S.erase = m[1]; syncToolbar(); } }));
                });
            }
            if (t === 'measure') {
                ui.options.appendChild(el('span', { 'class': 'bgm-optlabel', text: 'Shift-click ring' }));
                [20, 50].forEach(function (f) {
                    ui.options.appendChild(el('button', { type: 'button', 'class': 'bgm-chip', 'aria-pressed': S.ring === f ? 'true' : 'false', text: f + ' ft', onclick: function () { S.ring = f; syncToolbar(); } }));
                });
            }
            ui.options.appendChild(el('span', { 'class': 'bgm-hinttext', text: tools[t].hint() }));
            ui.hint.textContent = tools[t].hint();
        }

        // ---- the tray: items from "Use at my field" that did not fit, waiting to be placed by hand (phase 7) ----
        // Kept in sessionStorage by the fit page; read and removed once, here. Nothing is stored on the server until placed.
        function readTray(layoutId, refs) {
            var key = 'bgm-tray-' + layoutId, raw = null, out = [];
            try { raw = window.sessionStorage.getItem(key); window.sessionStorage.removeItem(key); } catch (e) { return out; }
            if (!raw) return out;
            var data = null;
            try { data = JSON.parse(raw); } catch (e2) { return out; }
            if (!data || data.v !== 1 || !Array.isArray(data.items)) return out;
            S.trayNotes = Array.isArray(data.notes) ? data.notes.filter(function (n) { return typeof n === 'string' && n; }).map(function (n) { return n.slice(0, 200); }).slice(0, 5) : [];
            var ok = { team_id: refs.team, objective_id: refs.objective, zone_id: refs.zone };
            data.items.forEach(function (it) {
                if (!it || !it.el || !it.el.shape || ['zones', 'structures', 'markers'].indexOf(it.layer) < 0) return;
                var t = Core.typesOf(it.layer)[it.el.type];
                if (!t) return;
                Object.keys(ok).forEach(function (k) { if (it.el[k] !== undefined && ok[k].indexOf(it.el[k]) < 0) delete it.el[k]; });
                out.push({ layer: it.layer, el: it.el, labels: Array.isArray(it.labels) ? it.labels.filter(function (l) { return l && typeof l === 'object'; }) : [] });
            });
            return out;
        }
        function trayName(it) {
            var t = Core.typesOf(it.layer)[it.el.type], s = t ? t.label : it.el.type;
            var team = it.el.team_id !== undefined ? GAME.teams.filter(function (x) { return x.id === it.el.team_id; })[0] : null;
            var obj = it.el.objective_id !== undefined ? GAME.objectives.filter(function (x) { return x.id === it.el.objective_id; })[0] : null;
            if (team) s = team.name + ' ' + s.toLowerCase();
            if (obj) s += ' (' + objectiveName(obj.id) + ')';
            return s;
        }
        function placeFromTray(index, cell) {
            var it = S.tray[index];
            if (!it) return false;
            var b = Core.shapeBounds(it.el.shape);
            var clip = { elements: [{ layer: it.layer, el: it.el }], labels: it.labels };
            var r = Core.pasteElements(store.doc(), clip, Math.floor(cell.cx) - Math.floor(b[0]), Math.floor(cell.cy) - Math.floor(b[1]));
            var probs = Core.newProblems(store.doc(), r.doc);
            if (probs.length) {
                var code = probs[0].split(' ')[0];
                flash('Not placed: ' + (CHECK_TEXT[code] || 'that spot does not work.') + ' Try another spot.');
                return false;
            }
            var moved = Core.moveElements(r.doc, r.ids, 0, 0);
            store.apply(moved.doc, 'Place from tray');
            S.selection = new Set(r.ids);
            S.tray.splice(index, 1);
            S.trayArmed = null;
            onSelection();
            renderTray();
            flash(S.tray.length ? 'Placed. ' + S.tray.length + ' left in the tray.' : 'Placed. The tray is empty.');
            return true;
        }
        function renderTray() {
            if (!LAYOUT || !ui.palette) return;
            if (ui.tray && ui.tray.parentNode) ui.tray.parentNode.removeChild(ui.tray);
            ui.tray = null;
            var hasTray = !!(S.tray && S.tray.length), notes = S.trayNotes || [];
            if (!hasTray && !notes.length) { if (svgWrap) svgWrap.classList.remove('bgm-tray-armed'); return; }
            var box = el('div', { 'class': 'bgm-palgroup bgm-tray', role: 'group', 'aria-label': hasTray ? 'To place' : 'Left out' });
            box.appendChild(el('h2', { 'class': 'bgm-palhead', text: hasTray ? 'To place (' + S.tray.length + ')' : 'Left out' }));
            if (hasTray) box.appendChild(el('p', { 'class': 'bgm-hinttext', text: 'These did not fit your field. Click one, then click the map, or drag it onto the map. The tray is temporary: it is gone if you leave this page.' }));
            notes.forEach(function (n) { box.appendChild(el('p', { 'class': 'bgm-hinttext bgm-traynote', text: n })); });
            if (!hasTray) { ui.palette.insertBefore(box, ui.palette.firstChild); ui.tray = box; return; }
            S.tray.forEach(function (it, i) {
                var b = el('button', { type: 'button', 'class': 'bgm-palitem bgm-trayitem', draggable: 'true', 'aria-pressed': S.trayArmed === i ? 'true' : 'false', 'data-tray': String(i),
                    'aria-label': 'Place ' + trayName(it), text: trayName(it),
                    onclick: function () { S.trayArmed = S.trayArmed === i ? null : i; svgWrap.classList.toggle('bgm-tray-armed', S.trayArmed !== null); flash(S.trayArmed === null ? '' : 'Click the map where "' + trayName(it) + '" goes.'); renderTray(); } });
                b.addEventListener('dragstart', function (e) { if (e.dataTransfer) { e.dataTransfer.setData('text/plain', 'bgm-tray:' + i); e.dataTransfer.effectAllowed = 'copy'; } });
                box.appendChild(b);
            });
            box.appendChild(el('button', { type: 'button', 'class': 'bgm-chip bgm-tray-discard', text: 'Discard the rest', onclick: function () {
                var go = function () { S.tray = []; S.trayArmed = null; renderTray(); flash('Tray emptied.'); };
                if (window.orkConfirm) window.orkConfirm({ title: 'Discard the rest?', body: 'These items will not be placed. You can still add them from the palette.', confirmLabel: 'Discard' }).then(function (ok) { if (ok) go(); });
                else go();
            } }));
            ui.palette.insertBefore(box, ui.palette.firstChild);
            ui.tray = box;
            if (svgWrap) svgWrap.classList.toggle('bgm-tray-armed', S.trayArmed !== null && S.trayArmed !== undefined);
        }
        function wireTray() {
            if (!LAYOUT) return;
            // A click on the map while an item is armed places it instead of running the current tool.
            svgWrap.addEventListener('pointerdown', function (e) {
                if (S.trayArmed === null || S.trayArmed === undefined) return;
                if (S.spaceDown || e.button !== 0) return;   // pan gestures pass through
                e.stopPropagation(); e.preventDefault();
                placeFromTray(S.trayArmed, Core.pointerCell(svg.getBoundingClientRect(), S.vb, e.clientX, e.clientY));
            }, true);
            svgWrap.addEventListener('dragover', function (e) { if (S.tray && S.tray.length) { e.preventDefault(); if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy'; } });
            svgWrap.addEventListener('drop', function (e) {
                var t = e.dataTransfer ? e.dataTransfer.getData('text/plain') : '';
                var m = /^bgm-tray:(\d+)$/.exec(t);
                if (!m) return;
                e.preventDefault();
                placeFromTray(Number(m[1]), Core.pointerCell(svg.getBoundingClientRect(), S.vb, e.clientX, e.clientY));
            });
            renderTray();
        }

        // ---- palette ----
        function armedKey(a) { return a.kind === 'role' ? 'role:' + a.role : 'type:' + a.layer + ':' + a.type + (a.extra ? ':' + ['team_id', 'objective_id', 'zone_id'].map(function (k) { return a.extra[k] || ''; }).join('-') : ''); }
        function buildPalette() {
            if (LAYOUT) { buildLayoutPalette(); renderTray(); return; }
            clear(ui.palette);
            var group = function (title, items) {
                var g = el('div', { 'class': 'bgm-palgroup', role: 'group', 'aria-label': title }, [el('h2', { 'class': 'bgm-palhead', text: title })]);
                items.forEach(function (it) { g.appendChild(it); });
                ui.palette.appendChild(g);
            };
            var item = function (armed, label, swatch) {
                return el('button', { type: 'button', 'class': 'bgm-palitem', 'data-armed': armedKey(armed), 'aria-pressed': 'false', onclick: function () { arm(armed); } }, [swatch, el('span', { text: label })]);
            };
            var swatchSvg = function (inner) { var s = document.createElementNS(R.SVG_NS, 'svg'); s.setAttribute('viewBox', '0 0 4 4'); s.setAttribute('class', 'bgm-sw'); s.setAttribute('aria-hidden', 'true'); inner(s); return s; };
            var mk = function (tag, attrs) { var n = document.createElementNS(R.SVG_NS, tag); Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); }); return n; };
            group('Areas', [
                item({ kind: 'role', role: 'playable' }, 'Playable', swatchSvg(function (s) { s.appendChild(mk('rect', { x: 0, y: 0, width: 4, height: 4, 'class': 'bgm-sw-playable' })); })),
                item({ kind: 'role', role: 'nogo' }, 'No-go', swatchSvg(function (s) { s.appendChild(mk('rect', { x: 0, y: 0, width: 4, height: 4, fill: 'url(#bgm-pat-nogo)', 'class': 'bgm-sw-nogo' })); }))
            ]);
            ['terrain', 'features'].forEach(function (layer) {
                var items = [];
                Object.keys(cat.field_types[layer]).forEach(function (type) {
                    var info = cat.field_types[layer][type];
                    var sw = swatchSvg(function (s) {
                        if (layer === 'terrain') s.appendChild(mk('rect', { x: 0, y: 0, width: 4, height: 4, fill: 'url(#bgm-pat-' + type + ')', 'class': 'bgm-sw-terrain' }));
                        else if (info.shapes.indexOf('point') >= 0 && ['tree', 'bench', 'gate', 'hazard', 'other'].indexOf(type) >= 0) {
                            var u = mk('use', { href: '#bgm-g-' + type, transform: 'translate(2 2) scale(3)', 'class': 'bgm-glyph bgm-gl-' + type });
                            s.appendChild(u);
                        } else if (info.shapes.indexOf('line') >= 0) s.appendChild(mk('path', { d: 'M0.3 3.5L3.7 0.5', fill: 'none', 'class': 'bgm-el bgm-t-' + type, 'stroke-width': 0.6 }));
                        else s.appendChild(mk('rect', { x: 0.4, y: 0.4, width: 3.2, height: 3.2, 'class': 'bgm-el bgm-t-' + type }));
                    });
                    items.push(item({ kind: 'type', layer: layer, type: type }, info.label, sw));
                });
                group(layer === 'terrain' ? 'Terrain' : 'Features', items);
            });
        }
        function arm(a) {
            disarmTray();
            S.armed = a;
            if (a.kind === 'type') {
                var shapes = Core.typesOf(a.layer)[a.type].shapes;
                var onlyLine = shapes.indexOf('line') >= 0 && shapes.indexOf('cells') < 0 && shapes.indexOf('point') < 0;
                if (onlyLine) selectTool('line');
                else if (['select', 'label', 'measure', 'line'].indexOf(S.tool) >= 0) selectTool('paint');
            } else if (['select', 'label', 'measure', 'line'].indexOf(S.tool) >= 0) selectTool('paint');
            syncToolbar();
            var name = a.kind === 'role' ? (a.role === 'nogo' ? 'No-go zone' : 'Playable area') : (a.label || Core.typesOf(a.layer)[a.type].label);
            flash('Drawing: ' + name + '. ' + tools[S.tool].hint());
        }

        // ---- the side panel ----
        function buildPanelShell() {
            clear(ui.panel);
            ui.sections = {};
            [['selection', 'Selection'], ['layers', 'Layers'], ['checks', 'Checks'], ['rules', 'Site rules'], ['canvas', 'Canvas size'], ['details', 'Field details']].filter(function (s) { return !LAYOUT || ['selection', 'layers', 'checks'].indexOf(s[0]) >= 0; }).forEach(function (s) {
                var d = el('details', { 'class': 'bgm-section', 'data-section': s[0] }, [el('summary', { text: s[1] })]);
                var body = el('div', { 'class': 'bgm-sectionbody' });
                d.appendChild(body);
                if (s[0] === 'selection' || s[0] === 'layers' || s[0] === 'checks') d.setAttribute('open', '');
                ui.sections[s[0]] = { details: d, body: body, summary: d.querySelector('summary') };
                ui.panel.appendChild(d);
            });
            buildLayers();
            if (LAYOUT) return;
            buildRules();
            buildCanvasPanel();
            buildDetails();
        }
        function openPanel(name) { var s = ui.sections[name]; if (s) s.details.setAttribute('open', ''); if (document.body.classList.contains('bgm-narrow')) toggleSheet('panel', true); }

        function buildLayers() {
            var b = ui.sections.layers.body;
            clear(b);
            (LAYOUT ? LAYOUT_LAYER_ROWS : LAYER_ROWS).forEach(function (r) {
                var show = el('input', { type: 'checkbox', checked: !S.hidden[r[0]], 'aria-label': 'Show ' + r[1], onchange: function (e) { S.hidden[r[0]] = !e.target.checked; redraw(); } });
                var lock = el('input', { type: 'checkbox', checked: S.locked[r[0]], 'aria-label': 'Lock ' + r[1], onchange: function (e) { S.locked[r[0]] = e.target.checked; flash(r[1] + (S.locked[r[0]] ? ' locked' : ' unlocked')); } });
                b.appendChild(el('div', { 'class': 'bgm-layerrow' }, [el('span', { 'class': 'bgm-layername', text: r[1] }), el('label', { 'class': 'bgm-mini' }, [show, ' Show']), el('label', { 'class': 'bgm-mini' }, [lock, ' Lock'])]));
            });
        }

        function renderPanel() {
            if (!ui.sections) return;
            var b = ui.sections.selection.body, d = store.doc(), sel = Array.from(S.selection);
            clear(b);
            ui.sections.selection.summary.textContent = sel.length ? 'Selection (' + sel.length + ')' : 'Selection';
            if (!sel.length) {
                b.appendChild(el('p', { 'class': 'bgm-muted', text: 'Nothing selected. Click a shape, or drag a box around several.' }));
                if (LAYOUT) layoutWholeTools(b);
                return;
            }
            // An edit made in this panel must not rebuild the panel (that would drop the keyboard focus mid-typing).
            var commit = function (next, label) {
                var problems = Core.newProblems(store.doc(), next);
                if (problems.length) { flash('Not done: ' + problems[0]); renderPanel(); return; }
                S.skipPanel = true;
                try { store.apply(next, label); } finally { S.skipPanel = false; }
            };
            var field = function (label, input) { return el('label', { 'class': 'bgm-field' }, [el('span', { text: label }), input]); };
            if (sel.length > 1) {
                b.appendChild(el('p', { text: sel.length + ' things selected. Drag to move them together.' }));
                b.appendChild(el('div', { 'class': 'bgm-row' }, [
                    el('button', { type: 'button', 'class': 'bgl-btn', text: 'Duplicate', onclick: duplicate }),
                    el('button', { type: 'button', 'class': 'bgl-btn bgl-btn-danger', text: 'Delete', onclick: deleteSelection })]));
                return;
            }
            var id = sel[0], f = Core.findElement(d, id), z = Core.findNogo(d, id), l = Core.findLabel(d, id);
            if (f) {
                var types = Core.typesOf(f.layer.id);
                var typeSel = el('select', { 'class': 'bgm-input', 'aria-label': 'Type' }, Object.keys(types).filter(function (k) { return types[k].shapes.indexOf(f.el.shape.kind) >= 0; }).map(function (k) { return el('option', { value: k, text: types[k].label, selected: k === f.el.type }); }));
                typeSel.addEventListener('change', function () { commit(Core.updateElement(store.doc(), id, { type: typeSel.value }), 'Change the type'); });
                var name = el('input', { type: 'text', 'class': 'bgm-input', maxlength: cat.limits.text_name, value: f.el.name || '', 'data-focus-name': '1' });
                name.addEventListener('change', function () { commit(Core.updateElement(store.doc(), id, { name: Core.stripText(name.value) }), 'Rename'); });
                var note = el('textarea', { 'class': 'bgm-input', maxlength: cat.limits.text_note, rows: 2, text: f.el.note || '' });
                note.addEventListener('change', function () { commit(Core.updateElement(store.doc(), id, { note: Core.stripText(note.value) }), 'Edit the note'); });
                b.appendChild(el('p', { 'class': 'bgm-muted', text: shapeSummary(f.el.shape) }));
                b.appendChild(field('Type', typeSel)); b.appendChild(field('Name', name)); b.appendChild(field('Note', note));
                if (LAYOUT) layoutRefFields(b, f, id, commit, field);
                if (f.el.shape.kind === 'polygon') {
                    var fill = el('input', { type: 'checkbox', checked: f.el.shape.fill !== false });
                    fill.addEventListener('change', function () { var sh = JSON.parse(JSON.stringify(f.el.shape)); sh.fill = fill.checked; commit(Core.updateElement(store.doc(), id, { shape: sh }), 'Change the fill'); });
                    b.appendChild(el('label', { 'class': 'bgm-mini' }, [fill, ' Filled']));
                }
                b.appendChild(el('div', { 'class': 'bgm-row' }, [
                    el('button', { type: 'button', 'class': 'bgl-btn', text: 'Duplicate', onclick: duplicate }),
                    el('button', { type: 'button', 'class': 'bgl-btn bgl-btn-danger', text: 'Delete', onclick: deleteSelection })]));
            } else if (z) {
                var zn = el('input', { type: 'text', 'class': 'bgm-input', maxlength: cat.limits.text_name, value: z.name, required: true, 'data-focus-name': '1' });
                zn.addEventListener('change', function () { var v = Core.stripText(zn.value); if (!v) { flash('A no-go zone needs a name.'); zn.value = z.name; return; } commit(Core.updateNogo(store.doc(), id, { name: v }), 'Rename the zone'); });
                var zt = el('textarea', { 'class': 'bgm-input', maxlength: cat.limits.text_note, rows: 3, text: z.note || '', placeholder: 'Safety note, for example: cars, stay out' });
                zt.addEventListener('change', function () { commit(Core.updateNogo(store.doc(), id, { note: Core.stripText(zt.value) }), 'Edit the safety note'); });
                var cells = Core.setCount(Core.runsToSet(z.runs, d.grid.w, d.grid.h));
                b.appendChild(el('p', { 'class': 'bgm-muted', text: 'No-go zone, ' + (cells * 25).toLocaleString() + ' sq ft' }));
                b.appendChild(field('Name (required)', zn)); b.appendChild(field('Safety note', zt));
                b.appendChild(el('div', { 'class': 'bgm-row' }, [el('button', { type: 'button', 'class': 'bgl-btn bgl-btn-danger', text: 'Delete', onclick: deleteSelection })]));
            } else if (l) {
                var lt = el('input', { type: 'text', 'class': 'bgm-input', maxlength: cat.limits.text_label, value: l.text, 'data-focus-name': '1' });
                lt.addEventListener('change', function () { var v = Core.stripText(lt.value); if (!v) { flash('A label needs some text.'); lt.value = l.text; return; } commit(Core.updateLabel(store.doc(), id, { text: v }), 'Edit the label'); });
                var sz = el('select', { 'class': 'bgm-input', 'aria-label': 'Size' }, [['s', 'Small'], ['m', 'Medium'], ['l', 'Large']].map(function (o) { return el('option', { value: o[0], text: o[1], selected: o[0] === (l.size || 'm') }); }));
                sz.addEventListener('change', function () { commit(Core.updateLabel(store.doc(), id, { size: sz.value }), 'Resize the label'); });
                var rot = el('select', { 'class': 'bgm-input', 'aria-label': 'Rotation' }, ROT_STEPS.map(function (r) { return el('option', { value: String(r), text: r + ' degrees', selected: r === (l.rot || 0) }); }));
                rot.addEventListener('change', function () { commit(Core.updateLabel(store.doc(), id, { rot: Number(rot.value) }), 'Rotate the label'); });
                b.appendChild(el('p', { 'class': 'bgm-muted', text: l.attach ? 'Attached to a shape; it moves with it.' : 'Placed on the map.' }));
                b.appendChild(field('Text', lt)); b.appendChild(field('Size', sz)); b.appendChild(field('Rotation', rot));
                b.appendChild(el('div', { 'class': 'bgm-row' }, [el('button', { type: 'button', 'class': 'bgl-btn bgl-btn-danger', text: 'Delete', onclick: deleteSelection })]));
            }
        }
        function shapeSummary(s) {
            if (s.kind === 'point') return 'A single square at ' + s.x * 5 + ', ' + s.y * 5 + ' ft.';
            if (s.kind === 'rect') return 'Rectangle ' + s.w * 5 + ' by ' + s.h * 5 + ' ft.';
            if (s.kind === 'line') return 'Line of ' + s.points.length + ' points.';
            if (s.kind === 'polygon') return 'Polygon with ' + s.points.length + ' corners.';
            return 'Painted squares.';
        }

        // ---- selection commands ----
        /** True (after saying why) when `next` would add a problem the current document does not have. */
        function refuse(next) {
            var problems = Core.newProblems(store.doc(), next);
            if (!problems.length) return false;
            flash('Not done: ' + (CHECK_TEXT[problems[0].split(' ')[0]] || problems[0]));
            return true;
        }
        function deleteSelection() {
            var d = store.doc(), ids = Array.from(S.selection);
            if (!ids.length) return;
            var els = ids.filter(function (i) { return !!Core.findElement(d, i); });
            var next = Core.removeElements(d, els);
            ids.forEach(function (i) { if (Core.findNogo(next, i)) next = Core.removeNogo(next, i); });
            next = Core.removeLabels(next, ids.filter(function (i) { return !!Core.findLabel(d, i); }));
            if (refuse(next)) return;   // review m5: the same guard as every other commit
            store.apply(next, 'Delete');
            S.selection = new Set();
            onSelection();
            flash('Deleted ' + ids.length + (ids.length === 1 ? ' thing' : ' things') + '. Ctrl+Z brings it back.');
        }
        function copySel() {
            var ids = Array.from(S.selection);
            S.clip = Core.copyElements(store.doc(), ids);
            flash(S.clip.elements.length ? 'Copied ' + S.clip.elements.length + '.' : 'Only shapes can be copied.');
        }
        function pasteClip(offset) {
            if (!S.clip || !S.clip.elements.length) { flash('Nothing copied.'); return; }
            var r = Core.pasteElements(store.doc(), S.clip, offset, offset);
            var next = r.doc;
            if (Core.newProblems(store.doc(), next).length) { flash('Not done: that would go past a limit.'); return; }
            var moved = Core.moveElements(next, r.ids, 0, 0);
            store.apply(moved.doc, 'Paste');
            S.selection = new Set(r.ids);
            onSelection();
            S.clip = Core.copyElements(store.doc(), r.ids);   // the next paste steps further along
        }
        function duplicate() { copySel(); pasteClip(2); }
        function nudge(dx, dy) {
            var ids = Array.from(S.selection);
            if (!ids.length) return;
            var r = Core.moveElements(store.doc(), ids, dx, dy);
            if (Core.newProblems(store.doc(), r.doc).length) return;
            store.apply(r.doc, 'Nudge');
            if (r.clamped) flash('Stopped at the edge of the canvas.');
        }

        // ---- checks ----
        function scheduleChecks() {
            if (pendingChecks) return;
            pendingChecks = setTimeout(function () { pendingChecks = 0; renderChecks(); }, 120);
        }
        function targetOf(path, d) {
            var m = /^nogo\[(\d+)\]/.exec(path);
            if (m && d.nogo[+m[1]]) return d.nogo[+m[1]].id;
            m = /^layers\[(\d+)\]\.elements\[(\d+)\]/.exec(path);
            if (m && d.layers[+m[1]] && d.layers[+m[1]].elements[+m[2]]) return d.layers[+m[1]].elements[+m[2]].id;
            m = /^labels\[(\d+)\]/.exec(path);
            if (m && d.labels[+m[1]]) return d.labels[+m[1]].id;
            return null;
        }
        function renderChecks() {
            if (!ui.sections) return;
            if (LAYOUT) { renderLayoutChecks(); return; }
            var b = ui.sections.checks.body, d = store.doc(), r = Core.validateField(d);
            clear(b);
            var items = [];
            r.errors.forEach(function (e) { items.push({ kind: 'error', e: e }); });
            r.warnings.forEach(function (e) { items.push({ kind: 'warning', e: e }); });
            S.problems = items;
            ui.sections.checks.summary.textContent = items.length ? 'Checks (' + items.length + ')' : 'Checks';
            if (!items.length) { b.appendChild(el('p', { 'class': 'bgm-ok', text: 'No problems found.' })); return; }
            var ul = el('ul', { 'class': 'bgm-checks' });
            items.forEach(function (it) {
                var target = targetOf(it.e.path, d);
                var text = (it.kind === 'error' ? 'Problem: ' : 'Note: ') + (CHECK_TEXT[it.e.code] || (it.e.code + ' ' + it.e.path));
                var li = el('li', { 'class': 'bgm-check bgm-check-' + it.kind });
                if (target) li.appendChild(el('button', { type: 'button', 'class': 'bgm-linkbtn', text: text, onclick: function () { S.selection = new Set([target]); onSelection(); openPanel('selection'); } }));
                else li.appendChild(document.createTextNode(text));
                ul.appendChild(li);
            });
            b.appendChild(ul);
        }

        // ---- layout mode (phase 6) ----
        function teamName(id) { var t = GAME.teams.filter(function (x) { return x.id === id; })[0]; return t ? t.name : 'Team ' + id; }
        function objectiveName(id) {
            var o = GAME.objectives.filter(function (x) { return x.id === id; })[0];
            return o ? (GAME.objectives.indexOf(o) + 1) + '. ' + (o.label || (cat.objective_types && cat.objective_types[o.type]) || o.type) : 'Objective ' + id;
        }
        function paletteSwatch(fill, stroke, text) {
            var sv = document.createElementNS(R.SVG_NS, 'svg');
            sv.setAttribute('viewBox', '0 0 4 4'); sv.setAttribute('class', 'bgm-sw'); sv.setAttribute('aria-hidden', 'true');
            var c = document.createElementNS(R.SVG_NS, 'circle');
            [['cx', 2], ['cy', 2], ['r', 1.7], ['fill', fill], ['stroke', stroke], ['stroke-width', 0.3]].forEach(function (kv) { c.setAttribute(kv[0], kv[1]); });
            sv.appendChild(c);
            var t = document.createElementNS(R.SVG_NS, 'text');
            [['x', 2], ['y', 2], ['font-size', 2], ['text-anchor', 'middle'], ['dominant-baseline', 'central'], ['font-weight', 'bold'], ['fill', '#111']].forEach(function (kv) { t.setAttribute(kv[0], kv[1]); });
            t.textContent = text;
            sv.appendChild(t);
            return sv;
        }
        function buildLayoutPalette() {
            clear(ui.palette);
            var group = function (title, items) {
                var g = el('div', { 'class': 'bgm-palgroup', role: 'group', 'aria-label': title }, [el('h2', { 'class': 'bgm-palhead', text: title })]);
                items.forEach(function (it) { g.appendChild(it); });
                if (items.length) ui.palette.appendChild(g);
            };
            var item = function (armed, label, swatch) {
                return el('button', { type: 'button', 'class': 'bgm-palitem', 'data-armed': armedKey(armed), 'aria-pressed': 'false', onclick: function () { arm(armed); } }, [swatch, el('span', { text: label })]);
            };
            var MARK = { team_start: 'S', spawn: '+', respawn: 'R', base: 'B', flag: 'F', capture_point: 'C', objective: 'O', item: 'I', reeve: 'V', monster_start: 'M' };
            var colorsOf = function (key) { var c = cat.team_colors && cat.team_colors[key]; return c ? [c.light, '#222222'] : ['#e0e0e0', '#222222']; };
            GAME.teams.slice().sort(function (a, b) { return a.sort - b.sort; }).forEach(function (t) {
                var col = colorsOf(t.color), initial = String(t.name || '?').charAt(0).toUpperCase();
                group(t.name, [['team_start', 'start'], ['spawn', 'spawn'], ['respawn', 'respawn'], ['base', 'base']].map(function (m) {
                    return item({ kind: 'type', layer: 'markers', type: m[0], extra: { team_id: t.id }, label: t.name + ' ' + m[1] }, t.name + ' ' + m[1], paletteSwatch(col[0], col[1], m[0] === 'team_start' ? initial : MARK[m[0]]));
                }));
            });
            group('Objectives', GAME.objectives.slice().sort(function (a, b) { return a.sort - b.sort; }).map(function (o, i) {
                var type = cat.objective_marker[o.type] || 'objective';
                var col = o.team_id ? colorsOf((GAME.teams.filter(function (t) { return t.id === o.team_id; })[0] || {}).color) : ['#ffffff', '#333333'];
                return item({ kind: 'type', layer: 'markers', type: type, extra: { objective_id: o.id, team_id: o.team_id || null }, label: objectiveName(o.id) }, objectiveName(o.id), paletteSwatch(col[0], col[1], String(i + 1)));
            }));
            var zitems = [];
            GAME.zones.forEach(function (z) {
                var type = cat.zone_layout_type[z.kind] || 'game_zone';
                zitems.push(item({ kind: 'type', layer: 'zones', type: type, extra: { zone_id: z.id, team_id: z.team_id || null }, label: z.name }, z.name, paletteSwatch('#cfe3fa', '#555555', 'Z')));
                if (z.kind === 'base') zitems.push(item({ kind: 'type', layer: 'markers', type: 'base', extra: { zone_id: z.id, team_id: z.team_id || null }, label: z.name + ' (marker)' }, z.name + ' marker', paletteSwatch('#ffffff', '#333333', 'B')));
            });
            group('Zones', zitems);
            var generic = function (layer, types) {
                return types.map(function (t) { return item({ kind: 'type', layer: layer, type: t }, cat.layout_types[layer][t].label, paletteSwatch('#ffffff', '#333333', MARK[t] || t.charAt(0).toUpperCase())); });
            };
            group('Walls and boundaries', generic('structures', ['wall', 'boundary', 'gate', 'barricade']));
            group('Other markers', generic('markers', ['item', 'reeve', 'monster_start']));
            group('Areas', generic('zones', ['out_of_bounds', 'safe_zone', 'dead_zone', 'rough', 'water', 'woods', 'hill']));
        }

        function layoutRefFields(b, f, id, commit, field) {
            var refs = cat.layout_types[f.layer.id][f.el.type].refs;
            var pick = function (label, key, list, nameOf) {
                var sel = el('select', { 'class': 'bgm-input', 'aria-label': label }, [el('option', { value: '', text: 'None' })].concat(list.map(function (x) {
                    return el('option', { value: String(x.id), text: nameOf(x), selected: f.el[key] === x.id });
                })));
                sel.addEventListener('change', function () { var patch = {}; patch[key] = sel.value === '' ? null : Number(sel.value); commit(Core.updateElement(store.doc(), id, patch), 'Change the ' + label.toLowerCase()); });
                b.appendChild(field(label, sel));
            };
            if (refs.indexOf('team') >= 0) pick('Team', 'team_id', GAME.teams, function (t) { return t.name; });
            if (refs.indexOf('objective') >= 0) pick('Objective', 'objective_id', GAME.objectives, function (o) { return objectiveName(o.id); });
            if (refs.indexOf('zone') >= 0) pick('Zone', 'zone_id', GAME.zones, function (z) { return z.name; });
            if (refs.indexOf('seq') >= 0) {
                var seq = el('input', { type: 'number', 'class': 'bgm-input bgm-small', min: 1, max: cat.limits.seq_max, value: f.el.seq || '', 'aria-label': 'Number' });
                seq.addEventListener('change', function () { commit(Core.updateElement(store.doc(), id, { seq: seq.value === '' ? null : parseInt(seq.value, 10) }), 'Number the marker'); });
                b.appendChild(field('Number', seq));
            }
            if (f.layer.id === 'markers') {
                var ring = function (ft) {
                    return el('button', { type: 'button', 'class': 'bgl-btn', text: ft + ' ft ring', onclick: function () {
                        var d = JSON.parse(JSON.stringify(store.doc())), s = f.el.shape, aid = Core.nextId(d, 'a');
                        d.annotations = d.annotations || [];
                        d.annotations.push({ id: aid, type: 'range_ring', at: [s.x, s.y], radius_ft: ft });
                        commit(d, 'Add a ' + ft + ' ft ring');
                    } });
                };
                b.appendChild(el('div', { 'class': 'bgm-row' }, [ring(20), ring(50)]));
            }
            if (GAME.teams.length > 1) {
                var from = f.el.team_id || GAME.teams[0].id;
                var other = el('select', { 'class': 'bgm-input', 'aria-label': 'Mirror for team' }, GAME.teams.filter(function (t) { return t.id !== from; }).map(function (t) { return el('option', { value: String(t.id), text: t.name }); }));
                var mirrorBtn = function (op, text) {
                    return el('button', { type: 'button', 'class': 'bgl-btn', 'data-mirror': op, text: text, onclick: function () {
                        var r = Core.mirrorForTeam(store.doc(), [id], op, from, Number(other.value), Core.cellRoles(store.doc()));
                        if (!r) { flash('Not done: ' + CHECK_TEXT.transform_off_grid); return; }
                        if (refuse(r.doc)) return;
                        store.apply(r.doc, 'Mirror for the other team');
                        S.selection = new Set(r.ids);
                        onSelection();
                    } });
                };
                b.appendChild(field('Mirror for the other team', other));
                b.appendChild(el('div', { 'class': 'bgm-row' }, [mirrorBtn('mirror_x', 'Mirror ↔'), mirrorBtn('mirror_y', 'Mirror ↕'), mirrorBtn('rot180', 'Turn 180°')]));
            }
        }

        function layoutWholeTools(b) {
            var op = function (name, text) {
                return el('button', { type: 'button', 'class': 'bgl-btn', 'data-transform': name, text: text, onclick: function () {
                    var next = Core.transform(store.doc(), name, Core.cellRoles(store.doc()));
                    if (!next) { flash('Not done: ' + CHECK_TEXT.transform_off_grid); return; }
                    if (refuse(next)) return;
                    store.apply(next, 'Mirror the layout');
                } });
            };
            b.appendChild(el('p', { 'class': 'bgm-muted', text: 'Mirror the whole layout about the playable area:' }));
            b.appendChild(el('div', { 'class': 'bgm-row' }, [op('mirror_x', 'Mirror ↔'), op('mirror_y', 'Mirror ↕'), op('rot180', 'Turn 180°')]));
        }

        function layoutGameCtx() { return { teams: GAME.teams.map(function (t) { return { id: t.id }; }), objective_ids: GAME.objectives.map(function (o) { return o.id; }), players_max: GAME.players_max }; }

        function checkText(code, path) {
            var m = /^teams\.(\d+)$/.exec(path), o = /^objectives\.(\d+)$/.exec(path);
            if (code === 'team_missing_start' && m) return teamName(Number(m[1])) + ' has no start or respawn point.';
            if (code === 'objective_missing' && o) return objectiveName(Number(o[1])) + ' is not on the map.';
            return CHECK_TEXT[code] || (code + ' ' + path);
        }

        function renderSiteStrip() {
            if (!ui.siteStrip) return;
            clear(ui.siteStrip);
            var base = cfg.layout.base;
            if (!base) { ui.siteStrip.hidden = true; return; }
            ui.siteStrip.hidden = false;
            var rules = (cfg.site && cfg.site.rules) || [];
            ui.siteStrip.appendChild(el('strong', { text: (cfg.site && cfg.site.name ? cfg.site.name : 'Field base') + ': ' }));
            if (!rules.length) ui.siteStrip.appendChild(document.createTextNode('no site rules'));
            rules.forEach(function (r) {
                var info = cat.site_rules[r.rule];
                ui.siteStrip.appendChild(el('span', { 'class': 'bgm-badge bgm-badge-' + info.level, text: info.label + (r.value_int ? ' ' + r.value_int : '') + (r.value_text ? ': ' + r.value_text : '') }));
            });
        }

        function renderLayoutChecks() {
            var b = ui.sections.checks.body, d = store.doc();
            clear(b);
            var items = [], roles = Core.cellRoles(d);
            var r = Core.validateLayout(d, BASE, Core.layoutContext().refs);
            r.errors.forEach(function (e) { items.push({ kind: 'error', e: e }); });
            if (!r.errors.length) Core.layoutWarnings(r.clean, roles, layoutGameCtx()).forEach(function (e) { items.push({ kind: 'warning', e: e }); });
            S.problems = items;
            var conflicts = CONFLICTS.filter(function (c) { return c.level === 'conflict'; });
            var open = conflicts.filter(function (c) { return ACKS.indexOf(c.rule) < 0; }).length;
            ui.sections.checks.summary.textContent = (items.length + open) ? 'Checks (' + (items.length + open) + ')' : 'Checks';
            if (CONFLICTS.length) {
                var ul0 = el('ul', { 'class': 'bgm-checks bgm-siteconflicts' });
                CONFLICTS.forEach(function (c) {
                    var li = el('li', { 'class': 'bgm-check bgm-check-' + (c.level === 'conflict' ? 'error' : 'warning'), 'data-conflict': c.rule }, [el('span', { text: (c.level === 'conflict' ? 'Site conflict: ' : c.level === 'adjust' ? 'Adjust: ' : c.level === 'ask' ? 'Check: ' : c.level === 'warn' ? 'Note: ' : '') + c.message })]);
                    if (c.level === 'conflict') {
                        var cb = el('input', { type: 'checkbox', checked: ACKS.indexOf(c.rule) >= 0, 'aria-label': 'I have permission for this at this site' });
                        cb.addEventListener('change', function () {
                            post('layout_ack', { id: cfg.layout.id, rule: c.rule, ack: cb.checked ? 1 : 0 }).then(function (j) {
                                if (j.status !== 0) { flash(j.error || 'Could not save that.'); cb.checked = !cb.checked; return; }
                                ACKS = (j.acks || []).map(function (a) { return a.rule; });
                                renderChecks();
                                if (store.status().state === 'error') store.retry();
                            });
                        });
                        li.appendChild(el('label', { 'class': 'bgm-mini' }, [cb, ' I have permission for this at this site']));
                    }
                    ul0.appendChild(li);
                });
                b.appendChild(ul0);
            }
            if (!items.length) { if (!CONFLICTS.length) b.appendChild(el('p', { 'class': 'bgm-ok', text: 'No problems found.' })); return; }
            var ul = el('ul', { 'class': 'bgm-checks' });
            items.forEach(function (it) {
                var target = targetOf(it.e.path, d);
                var text = (it.kind === 'error' ? 'Problem: ' : 'Note: ') + checkText(it.e.code, it.e.path);
                var li = el('li', { 'class': 'bgm-check bgm-check-' + it.kind });
                if (target) li.appendChild(el('button', { type: 'button', 'class': 'bgm-linkbtn', text: text, onclick: function () { S.selection = new Set([target]); onSelection(); openPanel('selection'); } }));
                else li.appendChild(document.createTextNode(text));
                ul.appendChild(li);
            });
            b.appendChild(ul);
        }

        function renderRebaseNotice() {
            if (!ui.rebase) return;
            clear(ui.rebase);
            var l = cfg.layout;
            if (!l.base_newer || !l.base) { ui.rebase.hidden = true; return; }
            ui.rebase.hidden = false;
            ui.rebase.appendChild(el('span', { text: 'This field has changed (v' + l.base.version + ' to v' + l.base.current_version + '). ' }));
            ui.rebase.appendChild(el('button', { type: 'button', 'class': 'bgl-btn', 'data-rebase': 'review', text: 'Review', onclick: reviewRebase }));
            ui.rebase.appendChild(el('button', { type: 'button', 'class': 'bgl-btn', 'data-rebase': 'keep', text: 'Keep as is', onclick: function () {
                post('layout_dismiss_rebase', { id: l.id }).then(function (j) { if (j.status === 0) { l.base_newer = false; renderRebaseNotice(); } else flash(j.error || 'Could not save that.'); });
            } }));
        }
        /** Counts of cells that changed between two versions of the base: [no-go now, not playable now, playable now]. */
        function baseChange(oldBase, newBase) {
            var a = Core.cellRoles(oldBase), b = Core.cellRoles(newBase), nogo = 0, lost = 0, gained = 0;
            for (var i = 0; i < a.w * a.h; i++) {
                if (b.nogo[i] && !a.nogo[i]) nogo++;
                if (a.playable[i] && !b.playable[i]) lost++;
                if (!a.playable[i] && b.playable[i]) gained++;
            }
            return [nogo, lost, gained];
        }
        /** Ids of the layout elements that a preview error ("code layers[1].elements[0].shape") points at. */
        function problemIds(errors) {
            var d = store.doc(), out = new Set();
            (errors || []).forEach(function (x) {
                var m = /layers\[(\d+)\]\.elements\[(\d+)\]/.exec(String(x));
                var layer = m && d.layers[Number(m[1])], e = layer && layer.elements[Number(m[2])];
                if (e) out.add(e.id);
            });
            return out;
        }
        /** The layout drawn over the base it sits on now and over the new one, one at a time, with the elements that break shown in red. */
        function rebaseCompare(j, bad) {
            var l = cfg.layout, wrap = el('div', { 'class': 'bgm-rebase-compare' });
            var host = el('div', { 'class': 'bgm-rebase-map', 'data-rebase-map': 'new' });
            var show = function (which) {
                clear(host);
                var base = which === 'new' ? j.new_base : BASE;
                var v = R.render({ layout: store.doc(), base: base, game: gameLookup() }, { mode: 'view', selection: which === 'new' ? bad : new Set(), showRings: true });
                var node = R.mount(v, document);
                node.setAttribute('class', (node.getAttribute('class') || '') + ' bgm-rebase-svg');
                host.setAttribute('data-rebase-map', which);
                host.appendChild(node);
                Array.prototype.forEach.call(tabs.children, function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-which') === which ? 'true' : 'false'); });
            };
            var tabs = el('div', { 'class': 'bgm-row' }, [
                el('button', { type: 'button', 'class': 'bgl-btn', 'data-which': 'old', 'aria-pressed': 'false', text: 'Now (v' + l.base.version + ')', onclick: function () { show('old'); } }),
                el('button', { type: 'button', 'class': 'bgl-btn', 'data-which': 'new', 'aria-pressed': 'true', text: 'New (v' + l.base.current_version + ')', onclick: function () { show('new'); } })
            ]);
            wrap.appendChild(tabs);
            wrap.appendChild(host);
            var ch = baseChange(BASE, j.new_base), parts = [];
            if (ch[0]) parts.push(ch[0] + ' squares are now no-go');
            if (ch[1]) parts.push(ch[1] + ' squares are no longer playable');
            if (ch[2]) parts.push(ch[2] + ' squares are newly playable');
            wrap.appendChild(el('p', { 'class': 'bgm-muted', text: parts.length ? 'What changed: ' + parts.join(', ') + '. Items that no longer fit are outlined in red on the new version.' : 'The playable area and the no-go zones are the same; only other details of the field changed.' }));
            show('new');
            return wrap;
        }
        function reviewRebase() {
            var l = cfg.layout, to = l.base.current_version;
            post('layout_rebase_preview', { id: l.id, version: to }).then(function (j) {
                if (j.status !== 0) { flash(j.error || 'Could not check the new version.'); return; }
                var body = el('div', {}, []);
                if (j.new_base && BASE) body.appendChild(rebaseCompare(j, problemIds(j.errors)));
                var list = function (title, arr) {
                    if (!arr || !arr.length) return;
                    body.appendChild(el('h3', { text: title }));
                    body.appendChild(el('ul', {}, arr.map(function (x) { return el('li', { text: typeof x === 'string' ? (CHECK_TEXT[x.split(' ')[0]] ? CHECK_TEXT[x.split(' ')[0]] + ' (' + x + ')' : x) : x.message }); })));
                };
                list('Problems to fix first', j.errors);
                list('Notes', j.warnings);
                list('Site rules', (j.conflicts || []).filter(function (c) { return c.level === 'conflict'; }));
                if (!(j.errors || []).length && !(j.warnings || []).length) body.appendChild(el('p', { text: 'Everything on this layout fits the new version.' }));
                modal({ title: 'The field changed', body: body, cancelValue: null, buttons: (j.errors || []).length ? [{ label: 'Close', value: null }] : [{ label: 'Use the new version', value: 'use' }, { label: 'Close', value: null }] }).then(function (v) {
                    if (v !== 'use') return;
                    store.flush().then(function () {
                        var d = JSON.parse(JSON.stringify(store.doc()));
                        d.base = { field_id: l.base.field_id, version: to };
                        post('layout_rebase', { id: l.id, version: to, rev: store.rev(), doc: JSON.stringify(d) }).then(function (r) {
                            if (r.status === 0) { store.adopt(store.doc(), r.rev); window.location.reload(); }
                            else flash((r.errors && r.errors[0]) || r.error || 'Could not use the new version.');
                        });
                    });
                });
            });
        }

        // ---- site rules ----
        function buildRules() {
            var b = ui.sections.rules.body;
            clear(b);
            var byKey = {};
            S.rules.forEach(function (r) { byKey[r.rule] = r; });
            var rows = {};
            Object.keys(cat.site_rules).forEach(function (key) {
                var info = cat.site_rules[key], cur = byKey[key];
                var cb = el('input', { type: 'checkbox', checked: !!cur, 'aria-label': info.label });
                var val = null;
                if (info.value === 'int') val = el('input', { type: 'number', 'class': 'bgm-input bgm-small', min: 1, max: cfg.catalog.LIMITS.max_players_cap, value: cur && cur.value_int ? cur.value_int : '', 'aria-label': info.label + ' number', placeholder: 'Number' });
                if (info.value === 'text') val = el('input', { type: 'text', 'class': 'bgm-input bgm-small', maxlength: cfg.catalog.LIMITS.rule_value_text, value: cur ? cur.value_text : '', 'aria-label': info.label + ' detail', placeholder: 'Details' });
                var note = el('input', { type: 'text', 'class': 'bgm-input bgm-small', maxlength: cfg.catalog.LIMITS.rule_note, value: cur ? cur.note : '', 'aria-label': info.label + ' note', placeholder: 'Note (optional)' });
                rows[key] = { cb: cb, val: val, note: note, info: info };
                b.appendChild(el('div', { 'class': 'bgm-rulerow' }, [
                    el('label', { 'class': 'bgm-mini' }, [cb, ' ' + info.label, el('span', { 'class': 'bgm-badge bgm-badge-' + info.level, text: info.level === 'hard' ? 'Hard rule' : info.level === 'soft' ? 'Caution' : 'Info' })]),
                    val, note]));
            });
            ui.ruleMsg = el('p', { 'class': 'bgm-muted', role: 'status' });
            var save = el('button', { type: 'button', 'class': 'bgl-btn bgl-btn-primary', text: 'Save site rules', onclick: function () {
                var list = [];
                Object.keys(rows).forEach(function (k) {
                    var r = rows[k];
                    if (!r.cb.checked) return;
                    var o = { rule: k, note: r.note.value };
                    if (r.info.value === 'int') o.value_int = r.val.value; else if (r.info.value === 'text') o.value_text = r.val.value;
                    list.push(o);
                });
                post('field_rules', { id: S.field.id, rules: JSON.stringify(list) }).then(function (j) {
                    if (j.status !== 0) {
                        var msg = j.error || 'Could not save the rules.';
                        if (j.errors) msg = Object.keys(j.errors).map(function (k) { return j.errors[k]; }).join(' ');
                        ui.ruleMsg.textContent = msg; return;
                    }
                    S.rules = j.rules || [];
                    ui.ruleMsg.textContent = 'Site rules saved.' + (j.layouts_affected ? ' This affects ' + j.layouts_affected + ' layouts.' : '');
                });
            } });
            b.appendChild(save); b.appendChild(ui.ruleMsg);
        }

        // ---- canvas size ----
        function buildCanvasPanel() {
            var b = ui.sections.canvas.body;
            clear(b);
            ui.canvasInfo = el('p', { 'class': 'bgm-muted' });
            var inputs = {};
            var grid = el('div', { 'class': 'bgm-sidegrid' });
            [['top', 'Top'], ['left', 'Left'], ['right', 'Right'], ['bottom', 'Bottom']].forEach(function (s) {
                inputs[s[0]] = el('input', { type: 'number', 'class': 'bgm-input bgm-small', value: 0, step: 1, 'aria-label': s[1] + ': cells to add (negative trims)' });
                grid.appendChild(el('label', { 'class': 'bgm-field bgm-side-' + s[0] }, [el('span', { text: s[1] }), inputs[s[0]]]));
            });
            b.appendChild(ui.canvasInfo);
            b.appendChild(el('p', { 'class': 'bgm-muted', text: 'Add squares on a side with a positive number; trim with a negative one. A square is 5 ft.' }));
            b.appendChild(grid);
            b.appendChild(el('button', { type: 'button', 'class': 'bgl-btn', text: 'Apply', onclick: function () {
                var sides = {};
                Object.keys(inputs).forEach(function (k) { sides[k] = parseInt(inputs[k].value, 10) || 0; });
                if (!sides.top && !sides.left && !sides.right && !sides.bottom) { flash('Enter how many squares to add or trim.'); return; }
                var res;
                try { res = Core.resizeCanvas(store.doc(), sides); } catch (e) {
                    flash(e && e.message === 'playable' ? 'Not done: that would leave no playable ground.' : 'The canvas must stay between ' + cat.limits.grid_min + ' and ' + cat.limits.grid_max + ' squares each way.');
                    return;
                }
                if (refuse(res.doc)) return;
                var go = function () {
                    store.apply(res.doc, 'Resize the canvas');
                    Object.keys(inputs).forEach(function (k) { inputs[k].value = 0; });
                    fit();
                    flash('Canvas is now ' + Core.sizeText(res.doc) + '.');
                };
                if (!res.dropped.length) { go(); return; }
                var d = store.doc();
                var names = res.dropped.map(function (id) {
                    var f = Core.findElement(d, id), z = Core.findNogo(d, id), l = Core.findLabel(d, id);
                    return f ? (f.el.name || Core.typesOf(f.layer.id)[f.el.type].label) : z ? 'No-go: ' + z.name : l ? 'Label: ' + l.text : id;
                });
                confirmDialog({ title: 'Trim the canvas?', body: 'This removes ' + names.length + ' thing' + (names.length === 1 ? '' : 's') + ' that no longer fit: ' + names.join(', ') + '. You can undo it.', confirmLabel: 'Trim', danger: true }).then(function (ok) { if (ok) go(); });
            } }));
            updateCanvasInfo();
        }
        function updateCanvasInfo() { if (ui.canvasInfo) ui.canvasInfo.textContent = 'Canvas: ' + Core.sizeText(store.doc()) + ' (' + store.doc().grid.w + ' by ' + store.doc().grid.h + ' squares).'; }

        // ---- details ----
        function buildDetails() {
            var b = ui.sections.details.body, m = (S.field && S.field.meta) || {};
            clear(b);
            var name = el('input', { type: 'text', 'class': 'bgm-input', maxlength: cfg.catalog.LIMITS.field_name, value: m.name || '', 'aria-label': 'Name' });
            var addr = el('input', { type: 'text', 'class': 'bgm-input', maxlength: cfg.catalog.LIMITS.field_address, value: m.address || '', 'aria-label': 'Address' });
            var notes = el('textarea', { 'class': 'bgm-input', maxlength: cfg.catalog.LIMITS.field_notes, rows: 3, text: m.notes || '', 'aria-label': 'Notes' });
            var surface = el('select', { 'class': 'bgm-input', 'aria-label': 'Surface' }, [el('option', { value: 'unset', text: 'Not stated' })].concat(Object.keys(cfg.catalog.FIELD_SURFACES).map(function (k) { return el('option', { value: k, text: cfg.catalog.FIELD_SURFACES[k], selected: m.surface === k }); })));
            var env = el('select', { 'class': 'bgm-input', 'aria-label': 'Indoor or outdoor' }, Object.keys(cfg.catalog.FIELD_ENVIRONMENTS).map(function (k) { return el('option', { value: k, text: cfg.catalog.FIELD_ENVIRONMENTS[k], selected: (m.environment || 'outdoor') === k }); }));
            var msg = el('p', { 'class': 'bgm-muted', role: 'status' });
            var fld = function (l, i) { return el('label', { 'class': 'bgm-field' }, [el('span', { text: l }), i]); };
            [fld('Name', name), fld('Address', addr), fld('Notes', notes), fld('Surface', surface), fld('Indoor or outdoor', env)].forEach(function (n) { b.appendChild(n); });
            b.appendChild(el('button', { type: 'button', 'class': 'bgl-btn', text: 'Save details', onclick: function () {
                var meta = { name: name.value, address: addr.value, notes: notes.value, surface: surface.value, environment: env.value, park_id: m.park_id || 0 };
                post('field_meta', { id: S.field.id, meta: JSON.stringify(meta) }).then(function (j) {
                    if (j.status !== 0) { msg.textContent = (j.errors ? Object.keys(j.errors).map(function (k) { return j.errors[k]; }).join(' ') : j.error) || 'Could not save.'; return; }
                    S.field.meta = Object.assign({}, m, meta);
                    ui.title.textContent = meta.name.trim() || 'Field';
                    msg.textContent = 'Details saved.';
                });
            } }));
            b.appendChild(msg);
        }

        // ---- save state ----
        function renderSaveState(st) {
            if (!ui.saveState) return;
            var text = { saved: 'Saved', dirty: 'Unsaved changes', saving: 'Saving...', error: st.message || 'Could not save.', stale: st.message || 'Changed elsewhere. Reload.' }[st.state] || '';
            ui.saveState.textContent = text;
            ui.saveState.setAttribute('data-state', st.state);
            ui.retry.hidden = !(st.state === 'error');
            updateCanvasInfo();
            if (st.warnings && st.warnings.length && st.state === 'saved') flash('Saved. Note: ' + (CHECK_TEXT[String(st.warnings[0]).split(' ')[0]] || st.warnings[0]));
        }
        function finish() {
            store.flush().then(function () {
                var st = store.status();
                if (st.state === 'saved') { window.location.href = LAYOUT ? cfg.uir + 'BattleGame/game/' + GAME.id : cfg.uir + 'BattleGame/field/' + S.field.id; return; }
                confirmDialog({ title: 'Not saved yet', body: (st.message || 'The field could not be saved.') + ' Leave anyway? Your latest changes would be lost.', confirmLabel: 'Leave', danger: true }).then(function (ok) {
                    if (ok) { store.adopt(store.doc(), store.rev()); window.location.href = LAYOUT ? cfg.uir + 'BattleGame/game/' + GAME.id : cfg.uir + 'BattleGame/field/' + S.field.id; }
                });
            });
        }

        // ---- export ----
        function exportMenu() {
            if (!Exporter) { flash('Export is not available.'); return; }
            var d = store.doc();
            var input = LAYOUT ? { layout: d, base: BASE, game: gameLookup(), id: cfg.layout.id, name: cfg.layout.name + ' (' + GAME.title + ')' }
                : { field: d, id: S.field.id, version: S.field.version, name: (S.field.meta && S.field.meta.name) || 'field' };
            var body = el('div', { 'class': 'bgm-exportlist' }, [
                el('button', { type: 'button', 'class': 'bgl-btn', text: 'Download SVG', onclick: function () { Exporter.downloadSvg(input); } }),
                el('button', { type: 'button', 'class': 'bgl-btn', text: 'Download PNG', onclick: function () { Exporter.downloadPng(input).catch(function () { flash('Could not make the PNG.'); }); } }),
                el('button', { type: 'button', 'class': 'bgl-btn', text: 'Print, fit to one page', onclick: function () { Exporter.print(input); } })]
                .concat([10, 20, 40].map(function (f) { return el('button', { type: 'button', 'class': 'bgl-btn', 'data-truescale': f, text: 'Print true scale, 1 in = ' + f + ' ft', onclick: function () { Exporter.printTrueScale(input, f); } }); })));
            modal({ title: 'Export the field', body: body, cancelValue: null, buttons: [{ label: 'Close', value: null }] });
        }

        // ---- sheets (narrow screens) ----
        function toggleSheet(which, force) {
            var cls = 'bgm-sheet-' + which;
            var on = force !== undefined ? force : !ui.main.classList.contains(cls);
            ui.main.classList.remove('bgm-sheet-palette', 'bgm-sheet-panel');
            if (on) ui.main.classList.add(cls);
        }
        var mq = window.matchMedia ? window.matchMedia('(max-width: 767px)') : null;
        function syncNarrow() { document.body.classList.toggle('bgm-narrow', !!(mq && mq.matches)); }
        syncNarrow();
        if (mq && mq.addEventListener) mq.addEventListener('change', syncNarrow);

        // ---- shortcuts ----
        function shortcuts() {
            var rows = [['V B E R L P T M', 'Select, Paint, Erase, Rectangle, Line, Polygon, Label, Measure'], ['Ctrl+Z, Ctrl+Shift+Z', 'Undo, redo'], ['Ctrl+C, Ctrl+V, Ctrl+D', 'Copy, paste, duplicate shapes'],
                ['Delete', 'Delete the selection'], ['Arrow keys', 'Nudge the selection one square; on the canvas with nothing selected they move the keyboard cursor'],
                ['[ and ] (on the canvas)', 'Select the previous or next shape, zone or label'],
                ['Space or Enter (on the canvas)', 'Draw with the current tool at the cursor. For drag tools, press once to start and again to finish'],
                ['Enter, Backspace, Esc', 'Finish a line or polygon, remove its last point, cancel'], ['+ and -', 'Zoom'], ['0', 'Fit the field'], ['G', 'Grid on or off'],
                ['Hold Space and drag', 'Pan'], ['Two fingers', 'Pan and pinch to zoom'], ['?', 'This list']];
            var table = el('dl', { 'class': 'bgm-shortcuts' });
            rows.forEach(function (r) { table.appendChild(el('dt', { text: r[0] })); table.appendChild(el('dd', { text: r[1] })); });
            modal({ title: 'Keyboard shortcuts', body: table, cancelValue: null, buttons: [{ label: 'Close', value: null, primary: true }] });
        }

        // ---- keyboard ----
        function onGlobalKey(e) {
            if (typing(e.target) || document.querySelector('.bgm-modal-overlay')) return;
            var k = e.key, low = k.length === 1 ? k.toLowerCase() : k;
            if ((e.ctrlKey || e.metaKey) && !e.altKey) {
                if (low === 'z') { e.preventDefault(); if (e.shiftKey) { store.redo(); } else { store.undo(); } return; }
                if (low === 'y') { e.preventDefault(); store.redo(); return; }
                if (low === 'c') { e.preventDefault(); copySel(); return; }
                if (low === 'v') { e.preventDefault(); pasteClip(2); return; }
                if (low === 'd') { e.preventDefault(); duplicate(); return; }
                if (low === 'a') { e.preventDefault(); S.selection = new Set(Core.idsInRect(store.doc(), [-100, -100, 1000, 1000], { locked: lockedForHit() })); onSelection(); return; }
                return;
            }
            if (e.altKey) return;
            if (TOOL_KEYS[low] && !e.shiftKey) { e.preventDefault(); selectTool(TOOL_KEYS[low]); return; }
            if (k === ' ') { S.spaceDown = true; if (document.activeElement === svgWrap) return; }
            if (k === '+' || k === '=') { e.preventDefault(); zoomBy(1.25); return; }
            if (k === '-' || k === '_') { e.preventDefault(); zoomBy(1 / 1.25); return; }
            if (k === '0') { e.preventDefault(); fit(); return; }
            if (low === 'g') { S.showGrid = !S.showGrid; redraw(); syncToolbar(); return; }
            if (k === '?') { e.preventDefault(); shortcuts(); return; }
            if (k === 'Delete' || (k === 'Backspace' && S.selection.size && !tools[S.tool].key({ key: k }))) { e.preventDefault(); deleteSelection(); return; }
            if (k === 'Escape') { disarmTray(); tools[S.tool].cancel(); S.cursorDown = false; if (S.selection.size) { S.selection = new Set(); onSelection(); } return; }
            if (k === 'Enter' && tools[S.tool].key({ key: 'Enter' })) { e.preventDefault(); return; }
            if (k.indexOf('Arrow') === 0 && S.selection.size && document.activeElement !== svgWrap) {
                e.preventDefault();
                var step = e.shiftKey ? 4 : 1;
                nudge(k === 'ArrowLeft' ? -step : k === 'ArrowRight' ? step : 0, k === 'ArrowUp' ? -step : k === 'ArrowDown' ? step : 0);
            }
        }
        function lockedForHit() { return { labels: S.locked.labels || S.hidden.labels, features: S.locked.features || S.hidden.features, terrain: S.locked.terrain || S.hidden.terrain, nogo: S.locked.nogo || S.hidden.nogo }; }

        // Keyboard drawing on the canvas: a cursor on the grid, Space or Enter acts like a pointer.
        function cursorPoint(extra) {
            var d = store.doc(), c = S.cursor, cx = Math.min(c.x, d.grid.w - 1), cy = Math.min(c.y, d.grid.h - 1);
            return Object.assign({ x: cx + 0.5, y: cy + 0.5, cx: cx, cy: cy, kx: c.x, ky: c.y, shift: false }, extra || {});
        }
        function onCanvasKey(e) {
            var d = store.doc(), k = e.key;
            if (!S.cursor) S.cursor = { x: Math.floor(d.grid.w / 2), y: Math.floor(d.grid.h / 2) };
            var tool = tools[S.tool];
            if (k.indexOf('Arrow') === 0) {
                if (S.tool === 'select' && S.selection.size && !S.cursorDown) {
                    e.preventDefault();
                    var step = e.shiftKey ? 4 : 1;
                    nudge(k === 'ArrowLeft' ? -step : k === 'ArrowRight' ? step : 0, k === 'ArrowUp' ? -step : k === 'ArrowDown' ? step : 0);
                    return;
                }
                e.preventDefault();
                var step2 = e.shiftKey ? 4 : 1;
                S.cursor = { x: Math.max(0, Math.min(d.grid.w, S.cursor.x + (k === 'ArrowLeft' ? -step2 : k === 'ArrowRight' ? step2 : 0))), y: Math.max(0, Math.min(d.grid.h, S.cursor.y + (k === 'ArrowUp' ? -step2 : k === 'ArrowDown' ? step2 : 0))) };
                if (S.cursorDown || S.spaceDown) tool.move(cursorPoint());
                ui.statusPos.textContent = (S.cursor.x * 5) + ', ' + (S.cursor.y * 5) + ' ft';
                keepCursorVisible();
                drawOverlay();
                return;
            }
            if (k === '[' || k === ']') {
                // Walk through the shapes, zones and labels without a pointer.
                e.preventDefault();
                var ids = [];
                d.nogo.forEach(function (z) { ids.push(z.id); });
                d.layers.forEach(function (l) { l.elements.forEach(function (x) { ids.push(x.id); }); });
                d.labels.forEach(function (l) { ids.push(l.id); });
                if (!ids.length) { flash('There is nothing to select yet.'); return; }
                var cur = S.selection.size === 1 ? ids.indexOf(S.selection.values().next().value) : -1;
                var next = ids[(cur + (k === ']' ? 1 : ids.length - 1) + (cur < 0 && k === '[' ? 1 : 0)) % ids.length];
                S.selection = new Set([next]);
                onSelection();
                var f = Core.findElement(d, next), z2 = Core.findNogo(d, next), l2 = Core.findLabel(d, next);
                flash('Selected ' + (f ? (f.el.name || Core.typesOf(f.layer.id)[f.el.type].label) : z2 ? 'no-go zone ' + z2.name : 'label ' + l2.text) + '.');
                return;
            }
            if (k === ' ' || k === 'Enter') {
                if (k === 'Enter' && tool.key({ key: 'Enter' })) { e.preventDefault(); return; }
                e.preventDefault();
                if (e.repeat) return;
                var mode = tool.keyboardMode();
                if (mode === 'click') { tool.down(cursorPoint()); tool.up(cursorPoint()); }
                else if (!S.cursorDown) { S.cursorDown = true; tool.down(cursorPoint()); flash('Drawing started. Move with the arrow keys, press again to finish.'); }
                else { S.cursorDown = false; tool.up(cursorPoint()); }
                return;
            }
            if (k === 'Escape') { disarmTray(); tool.cancel(); S.cursorDown = false; }
        }
        function onCanvasKeyUp() {}
        function keepCursorVisible() {
            var c = S.cursor, vb = S.vb;
            if (c.x < vb[0] + 1 || c.x > vb[0] + vb[2] - 1 || c.y < vb[1] + 1 || c.y > vb[1] + vb[3] - 1) {
                setView([c.x - vb[2] / 2, c.y - vb[3] / 2, vb[2], vb[3]]);
            }
        }

        api.fit = fit; api.setView = setView; api.flash = flash; api.selectTool = selectTool; api.arm = arm;
        return api;
    }

    return api;
});
