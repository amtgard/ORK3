/*
 * "Use at my field" (phase 7, spec 13). Pick one of the game's maps, pick one of my fields, run the fit search (BgmCore.runFitCheck,
 * time-sliced so the page stays responsive), read the report in words, then adopt the map onto my field, adopt and adjust the game, or
 * continue without a map. Every string from the server goes in with textContent. Dark mode comes from the --ork-* tokens in CSS.
 */
(function () {
    'use strict';
    var cfg = window.BglConfig || {};
    var root = document.getElementById('bgf-root');
    if (!root || !cfg.game || !window.BgmCore || !window.BgmRender) return;
    var Core = window.BgmCore, R = window.BgmRender;
    Core.configure(cfg.catalog);
    var game = cfg.game;

    // ------------------------------------------------------------------ helpers

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); return n; }
    function btn(label, cls, onclick) {
        var b = el('button', 'bgl-btn' + (cls ? ' ' + cls : ''), label);
        b.type = 'button';
        if (onclick) b.addEventListener('click', onclick);
        return b;
    }
    function post(action, data) {
        var fd = new FormData();
        Object.keys(data || {}).forEach(function (k) { if (data[k] !== undefined && data[k] !== null) fd.append(k, data[k]); });
        return fetch(cfg.uir + 'BattleGameAjax/' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' } })
            .then(function (r) { return r.json(); }).catch(function () { return { status: 1, error: 'Could not reach the server. Try again.' }; });
    }
    function alertOr(title, body) {
        if (window.orkAlert) window.orkAlert({ title: title, body: body });
        else if (window.console) window.console.error(title + ': ' + body);
    }
    function byId(list, id) { return (list || []).filter(function (x) { return x.id === id; })[0] || null; }

    // ------------------------------------------------------------------ words

    function typeLabel(layer, type) {
        var t = cfg.catalog.layout_types && cfg.catalog.layout_types[layer] && cfg.catalog.layout_types[layer][type];
        return t ? t.label : String(type).replace(/_/g, ' ');
    }
    /** "Blue team start", "Capture point (Hill)", "Wall". Names come from the game; they are text, never markup. */
    function describe(item) {
        var s = typeLabel(item.layer, item.type);
        var team = item.team_id !== undefined ? byId(game.teams, item.team_id) : null;
        var obj = item.objective_id !== undefined ? byId(game.objectives, item.objective_id) : null;
        if (team) s = team.name + ' ' + s.toLowerCase();
        if (obj) s += ' (' + obj.name + ')';
        return s;
    }
    var REASON = {
        outside_playable: function () { return 'is outside the playable area of your field'; },
        in_nogo: function (m) { return m.zone && m.zone.name ? 'falls in the no-go zone ' + m.zone.name : 'falls in a no-go zone of your field'; },
        too_large: function () { return 'is on a map larger than your field'; }
    };
    function misfitText(m) {
        var f = REASON[m.reason];
        return describe(m) + ' ' + (f ? f(m) : 'does not fit');
    }
    function terrainText(t) {
        var ft = cfg.catalog.field_types || {};
        var tt = (ft.terrain && ft.terrain[t.terrain.type]) || (ft.features && ft.features[t.terrain.type]);
        var what = tt ? tt.label.toLowerCase() : String(t.terrain.type).replace(/_/g, ' ');
        return describe({ layer: 'markers', type: t.type, team_id: t.team_id, objective_id: t.objective_id }) + ' lands in ' + what + (t.terrain.name ? ' (' + t.terrain.name + ')' : '');
    }
    var GROUND_WORD = { water: 'water', structure: 'a structure', hazard: 'a hazard', road: 'a road', mud: 'mud' };
    function teamName(id) { var t = byId(game.teams, id); return t ? t.name : 'A team'; }
    function objectiveName(id) { var o = byId(game.objectives, id); return o ? o.name : 'An objective'; }
    /** The placed element a warning path ("layers[2].elements[0]") points at, with its layer id, or null. */
    function elementAt(rep, path) {
        var m = /^layers\[(\d+)\]\.elements\[(\d+)\]$/.exec(String(path || ''));
        var layer = m && rep.doc && rep.doc.layers[Number(m[1])];
        var e = layer && layer.elements[Number(m[2])];
        return e ? { layer: layer.id, el: e } : null;
    }
    function describeAt(rep, path) {
        var at = elementAt(rep, path);
        return at ? describe({ layer: at.layer, type: at.el.type, team_id: at.el.team_id, objective_id: at.el.objective_id }) : 'A marker';
    }
    /** Each is (warning, report) => sentence. The numbers come from BgmCore.layoutWarnings. */
    var WARN = {
        spawns_close: function (w) {
            if (w.ft === undefined) return 'Spawn points of different teams are very close together.';
            return teamName(w.team) + ' and ' + teamName(w.other) + ' spawns are ' + w.ft + ' ft apart (at least ' + w.min_ft + ' ft is safer).';
        },
        spawn_near_enemy_start: function (w) {
            if (w.ft === undefined) return 'A spawn is right beside an enemy start.';
            return 'A ' + teamName(w.team) + ' spawn is ' + w.ft + ' ft from the ' + teamName(w.other) + ' start (at least ' + w.min_ft + ' ft is safer).';
        },
        start_imbalance: function () { return 'An objective is much nearer one team start than another.'; },
        owned_imbalance: function (w) {
            return objectiveName(w.objective) + ' is ' + w.ft_min + ' ft from the nearest enemy start on one side and ' + w.ft_max + ' ft on the other. Move one for a fairer game.';
        },
        team_missing_start: function (w) {
            var m = /^teams\.(\d+)$/.exec(String(w.path)), t = m ? byId(game.teams, Number(m[1])) : null;
            return (t ? t.name : 'A team') + ' has no start, respawn, spawn or base point.';
        },
        objective_missing: function (w) {
            var m = /^objectives\.(\d+)$/.exec(String(w.path)), o = m ? byId(game.objectives, Number(m[1])) : null;
            return (o ? o.name : 'An objective') + ' is not on the map.';
        },
        marker_unassigned: function () { return 'A marker has no team or objective chosen.'; },
        markers_stacked: function () { return 'Two markers sit on the same square.'; },
        density_low: function (w) {
            if (w.sqft === undefined) return 'Very little room per player.';
            return 'About ' + w.sqft + ' sq ft per player at ' + w.players + ' players.';
        },
        marker_on_ground: function (w, rep) {
            var at = elementAt(rep, w.path), word = GROUND_WORD[w.ground] || String(w.ground);
            return describeAt(rep, w.path) + (at && at.layer === 'structures' ? ' runs through ' : ' is on ') + word + ' on your field.';
        },
        spawn_near_nogo: function (w, rep) {
            return describeAt(rep, w.path) + ' is ' + w.ft + ' ft from ' + (w.near === 'hazard' ? 'a hazard' : 'a no-go zone') + ' (keep at least ' + w.min_ft + ' ft clear).';
        }
    };
    /** Warnings worth showing: a marker on water, a structure, a hazard or mud is already a terrain note, so it is not said twice. */
    function shownWarnings(rep) {
        return rep.warnings.filter(function (w) {
            if (w.code !== 'marker_on_ground') return true;
            var at = elementAt(rep, w.path);
            if (!at || at.layer !== 'markers') return true;
            return !rep.terrain.some(function (t) { return t.id === String(at.el.id) && t.terrain.type === w.ground; });
        });
    }
    function ruleLabel(key) { var r = cfg.catalog.site_rules[key]; return r ? r.label : String(key); }
    function ruleDiffText(d, srcName, dstName) {
        var lab = ruleLabel(d.rule).toLowerCase();
        var from = srcName || 'the site this map was drawn for';
        if (d.kind === 'only_target') return 'Your field has a rule the original site did not: ' + lab + '.';
        if (d.kind === 'only_source') return 'The original site (' + from + ') has a rule your field does not: ' + lab + '.';
        return 'The rule "' + lab + '" is different at your field.';
    }
    function verdictText(rep) {
        var cf = Core.catalog().cell_ft;
        if (rep.verdict === 'fits') return 'Fits. All ' + rep.total + ' items land on your field' + (rep.transform && (rep.transform.rot || rep.transform.mirror) ? ' (turned' + (rep.transform.mirror ? ' and flipped' : '') + ')' : '') + '.';
        if (rep.verdict === 'fits_with_changes') return 'Fits with changes: ' + (rep.total - rep.inside) + ' of ' + rep.total + ' items need placing by hand.';
        if (rep.needs && rep.have && rep.skipped && rep.skipped.length === 8) {
            return 'Does not fit: needs about ' + rep.needs.w_ft + ' x ' + rep.needs.h_ft + ' ft; the map of your field is ' + rep.have.w_ft + ' x ' + rep.have.h_ft + ' ft.';
        }
        var lost = (rep.unplaced_objectives || []).map(function (id) { return objectiveName(id); });
        if (lost.length) return 'Does not fit: ' + lost.join(' and ') + ' could not be placed on your field (' + rep.inside + ' of ' + rep.total + ' items land).';
        return 'Does not fit well: only ' + rep.inside + ' of ' + rep.total + ' items land on your field.' + (cf ? '' : '');
    }

    // ------------------------------------------------------------------ state

    var S = {
        layout: null, fieldRow: null, fieldData: null, report: null, run: null, busy: false, ticks: {}, fieldsLoaded: false, groups: [], query: ''
    };
    var ui = {};

    function pickLayout(id) {
        var ls = cfg.layouts, i;
        for (i = 0; i < ls.length; i++) if (ls[i].id === id) return ls[i];
        // The generic map first, then site maps in their order.
        for (i = 0; i < ls.length; i++) if (ls[i].kind === 'generic') return ls[i];
        return ls[0];
    }
    function orderedLayouts() {
        var g = cfg.layouts.filter(function (l) { return l.kind === 'generic'; });
        var s = cfg.layouts.filter(function (l) { return l.kind !== 'generic'; });
        return g.concat(s);
    }

    // ------------------------------------------------------------------ the page

    function build() {
        clear(root);
        ui.s1 = el('section', 'rp-chart-card bgf-section');
        ui.s1.appendChild(el('h2', 'rp-chart-card-title', '1. The original map'));
        ui.tabs = el('div', 'bgl-layout-tabs');
        ui.tabs.setAttribute('role', 'tablist');
        ui.tabs.setAttribute('aria-label', 'Maps of this game');
        ui.s1.appendChild(ui.tabs);
        var src = el('div', 'bgf-src');
        src.id = 'bgf-src';
        src.setAttribute('role', 'tabpanel');
        ui.srcNote = el('p', 'bgl-muted bgf-note');
        src.appendChild(ui.srcNote);
        ui.srcMap = el('div', 'bgf-map');
        src.appendChild(ui.srcMap);
        ui.s1.appendChild(src);
        root.appendChild(ui.s1);

        ui.s2 = el('section', 'rp-chart-card bgf-section');
        ui.s2.appendChild(el('h2', 'rp-chart-card-title', '2. Pick one of my fields'));
        var search = el('input', 'bgf-search');
        search.type = 'search';
        search.placeholder = 'Search my fields';
        search.setAttribute('aria-label', 'Search my fields');
        search.maxLength = 100;
        var timer = null;
        search.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(function () { S.query = search.value; loadFields(); }, 250);
        });
        ui.s2.appendChild(search);
        ui.fieldList = el('div', 'bgf-fields');
        ui.fieldList.setAttribute('role', 'radiogroup');
        ui.fieldList.setAttribute('aria-label', 'My fields');
        ui.s2.appendChild(ui.fieldList);
        root.appendChild(ui.s2);

        ui.s3 = el('section', 'rp-chart-card bgf-section');
        ui.s3.appendChild(el('h2', 'rp-chart-card-title', '3. Does it fit?'));
        ui.report = el('div', 'bgf-report');
        ui.report.setAttribute('aria-live', 'polite');
        ui.report.appendChild(el('p', 'bgl-muted', 'Pick a field to check the map against it.'));
        ui.s3.appendChild(ui.report);
        root.appendChild(ui.s3);

        ui.s4 = el('section', 'rp-chart-card bgf-section bgf-actions');
        root.appendChild(ui.s4);
        paintActions();
        paintTabs();
        paintSource();
    }

    function paintTabs() {
        clear(ui.tabs);
        var all = orderedLayouts();
        var choose = function (l, focus) {
            S.layout = l; paintTabs(); paintSource(); startFit();
            if (focus) { var t = document.getElementById('bgf-tab-' + l.id); if (t) t.focus(); }
        };
        all.forEach(function (l, i) {
            var on = !!(S.layout && S.layout.id === l.id);
            var b = el('button', 'bgl-btn bgl-layout-tab', l.name + (l.kind === 'generic' ? ' (no field)' : ''));
            b.type = 'button';
            b.id = 'bgf-tab-' + l.id;
            b.setAttribute('role', 'tab');
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            b.setAttribute('aria-controls', 'bgf-src');
            b.tabIndex = on ? 0 : -1;
            b.addEventListener('click', function () { choose(l, false); });
            b.addEventListener('keydown', function (e) {
                var d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
                if (!d) return;
                e.preventDefault();
                choose(all[(i + d + all.length) % all.length], true);
            });
            ui.tabs.appendChild(b);
        });
    }

    function sourceBaseName() {
        var b = S.layout.base;
        if (!b) return null;
        return b.name ? b.name : null;
    }

    function paintSource() {
        var l = S.layout;
        clear(ui.srcMap);
        if (l.kind === 'generic' || !l.base) ui.srcNote.textContent = 'A map with no field: not drawn for one site.';
        else if (l.base.name) ui.srcNote.textContent = 'Drawn for ' + l.base.name + '.';
        else ui.srcNote.textContent = 'Drawn for a site you cannot view.';
        var base = l.base && l.base.doc ? l.base.doc : null;
        mountMap(ui.srcMap, { layout: l.doc, base: base, game: lookup() }, [], 'The original map');
    }

    function lookup() {
        var teams = {};
        game.teams.forEach(function (t) { teams[t.id] = t; });
        return { teams: teams, objectives: {} };
    }

    function mountMap(host, input, misfitBoxes, label) {
        clear(host);
        var vnode = R.render(input, { mode: 'view', showGrid: true, showLabels: true, showRings: true, scaleBar: true, crop: false, omitUi: true, idPrefix: (R.nextPrefix ? R.nextPrefix() : undefined) });
        var svg = R.mount(vnode, document);
        svg.setAttribute('aria-label', label);
        (misfitBoxes || []).forEach(function (b) {
            var r = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
            r.setAttribute('x', String(b[0] - 0.25)); r.setAttribute('y', String(b[1] - 0.25));
            r.setAttribute('width', String(b[2] - b[0] + 0.5)); r.setAttribute('height', String(b[3] - b[1] + 0.5));
            r.setAttribute('class', 'bgf-misfit-box');
            r.setAttribute('fill', 'none');
            r.setAttribute('vector-effect', 'non-scaling-stroke');
            svg.appendChild(r);
        });
        host.appendChild(svg);
    }

    // ------------------------------------------------------------------ fields

    function paintFields() {
        clear(ui.fieldList);
        var any = false;
        S.groups.forEach(function (g) {
            if (!g.rows.length) return;
            any = true;
            ui.fieldList.appendChild(el('h3', 'bgf-group', g.title));
            g.rows.forEach(function (row) {
                var lab = el('label', 'bgf-field');
                var r = el('input');
                r.type = 'radio';
                r.name = 'bgf-field';
                r.value = String(row.id);
                r.checked = S.fieldRow && S.fieldRow.id === row.id;
                r.addEventListener('change', function () { selectField(row); });
                lab.appendChild(r);
                var txt = el('span', 'bgf-field-text');
                txt.appendChild(el('strong', '', row.name));
                txt.appendChild(el('span', 'bgl-muted', ' ' + (row.grid.w * cellFt()) + ' x ' + (row.grid.h * cellFt()) + ' ft' + (row.owner_label ? ', ' + row.owner_label : '')));
                lab.appendChild(txt);
                ui.fieldList.appendChild(lab);
            });
        });
        if (!any) {
            var p = el('p', 'bgl-muted', S.fieldsLoaded ? 'You have no fields to check against yet.' : 'Loading your fields...');
            ui.fieldList.appendChild(p);
            if (S.fieldsLoaded && !S.query) {
                var a = el('a', 'bgl-btn', 'Draw a field');
                a.href = cfg.uir + 'BattleGame/fieldedit/new';
                ui.fieldList.appendChild(a);
            }
        }
    }

    function cellFt() {
        var c = Core.catalog && Core.catalog();
        return c && c.cell_ft ? c.cell_ft : 5;
    }

    function loadFields() {
        var seen = {}, groups = [], todo = [];
        var add = function (title, scope, extra) {
            todo.push(post('field_list', Object.assign({ scope: scope, q: S.query }, extra || {})).then(function (r) {
                var rows = [];
                if (r.status === 0) (r.rows || []).forEach(function (row) { if (!seen[row.id]) { seen[row.id] = true; rows.push(row); } });
                return { title: title, rows: rows };
            }));
        };
        if (cfg.park_id > 0) add("My park's fields", 'park', { park_id: cfg.park_id });
        add('My fields', 'mine');
        add('Other fields you can see', 'all');   // the park's fields come first, then mine, then the rest; a field is listed once
        Promise.all(todo).then(function (gs) {
            S.groups = gs;
            S.fieldsLoaded = true;
            paintFields();
            var pre = cfg.preselect && cfg.preselect.field_id;
            if (pre && !S.fieldRow) {
                gs.forEach(function (g) { g.rows.forEach(function (row) { if (row.id === pre && !S.fieldRow) selectField(row); }); });
                if (S.fieldRow || !(pre > 0)) { paintFields(); return; }
                // A link from elsewhere (another park's panel, a club field) can name any field the viewer may see: ask for it directly.
                post('field_get', { id: pre }).then(function (r) {
                    if (r.status !== 0 || !r.field || S.fieldRow) return;
                    var f = r.field, row = { id: f.id, name: f.meta && f.meta.name ? f.meta.name : 'Linked field', grid: f.doc.grid, owner_label: '' };
                    S.groups.unshift({ title: 'Linked field', rows: [row] });
                    selectField(row);
                    paintFields();
                });
            }
        });
    }

    function selectField(row) {
        S.fieldRow = row;
        S.fieldData = null;
        cancelRun();
        paintReportMessage('Loading the field...');
        post('field_get', { id: row.id }).then(function (r) {
            if (!S.fieldRow || S.fieldRow.id !== row.id) return;
            if (r.status !== 0) { paintReportMessage(r.error || 'Could not load that field.'); return; }
            S.fieldData = r.field;
            startFit();
        });
        paintActions();
    }

    // ------------------------------------------------------------------ the search

    function cancelRun() {
        if (S.run) { S.run.cancel(); S.run = null; }
        S.report = null;
    }

    function paintReportMessage(text) {
        clear(ui.report);
        ui.report.appendChild(el('p', 'bgl-muted', text));
    }

    function startFit() {
        cancelRun();
        paintActions();
        if (!S.layout || !S.fieldData) return;
        clear(ui.report);
        var prog = el('div', 'bgf-progress');
        var bar = el('progress', 'bgf-bar');
        bar.max = 1; bar.value = 0;
        bar.setAttribute('aria-label', 'Checking the map against your field');
        var lbl = el('span', 'bgl-muted', 'Checking... ');
        var cancel = btn('Cancel', '', function () { cancelRun(); paintReportMessage('Check cancelled. Pick a field to start again.'); paintActions(); });
        prog.appendChild(lbl); prog.appendChild(bar); prog.appendChild(cancel);
        ui.report.appendChild(prog);
        var fd = S.fieldData, l = S.layout;
        var input = {
            layout: l.doc, source_base: l.base && l.base.doc ? l.base.doc : null, target: fd.doc, target_rules: fd.rules || [],
            source_rules: l.base_rules || null, game: game.fit, target_site: { name: fd.meta && fd.meta.name ? fd.meta.name : null, surface: fd.meta && fd.meta.surface ? fd.meta.surface : null },
            target_field_id: fd.id, target_version: fd.current_version
        };
        var mine = S.run = Core.runFitCheck(input, { onProgress: function (p) { bar.max = p.total || 1; bar.value = p.done; } });
        mine.promise.then(function (rep) {
            if (S.run !== mine || rep.cancelled) return;
            S.run = null;
            S.report = rep;
            S.ticks = {};
            paintReport();
            paintActions();
        });
    }

    function droppedNote(n) {
        return n + (n === 1 ? ' label or measurement' : ' labels or measurements') + ' did not fit on your field and ' + (n === 1 ? 'was' : 'were') + ' left out.';
    }

    function paintReport() {
        var rep = S.report;
        clear(ui.report);
        var v = el('p', 'bgf-verdict bgf-verdict-' + rep.verdict, verdictText(rep));
        v.setAttribute('role', 'status');
        ui.report.appendChild(v);
        var list = function (title, items) {
            if (!items.length) return;
            ui.report.appendChild(el('h3', 'bgf-h3', title));
            var ul = el('ul', 'bgf-list');
            items.forEach(function (t) { ul.appendChild(el('li', '', t)); });
            ui.report.appendChild(ul);
        };
        // When the map is bigger than the field in every turn the verdict line says so; listing every item would only repeat it.
        if (!(rep.skipped && rep.skipped.length === 8)) list('What does not fit', rep.misfits.map(misfitText));
        list('Terrain notes', rep.terrain.map(terrainText));
        var srcName = sourceBaseName();
        list('Site rules', rep.conflicts.filter(function (c) { return c.level === 'conflict' || c.level === 'adjust' || c.level === 'warn'; }).map(function (c) { return c.message; })
            .concat(rep.rule_diff.map(function (d) { return ruleDiffText(d, srcName); })));
        list('Worth a look', shownWarnings(rep).map(function (w) { return WARN[w.code] ? WARN[w.code](w, rep) : 'Something on the map needs a look.'; }));
        if (rep.dropped && rep.dropped.length) ui.report.appendChild(el('p', 'bgl-muted', droppedNote(rep.dropped.length)));
        if (rep.distances_preserved && rep.transform) ui.report.appendChild(el('p', 'bgl-muted', 'Distances between items are unchanged. Nothing is scaled.'));
        if (rep.skipped && rep.skipped.length && rep.skipped.length < 8) ui.report.appendChild(el('p', 'bgl-muted', 'Some turns of the map are bigger than your field and were not tried.'));
        // Preview of the target with the placed map on top and the items that do not fit outlined in red.
        if (rep.doc && S.fieldData) {
            var host = el('div', 'bgf-map bgf-preview');
            ui.report.appendChild(el('h3', 'bgf-h3', 'On your field'));
            ui.report.appendChild(host);
            var bad = {};
            rep.misfits.forEach(function (m) { bad[m.id] = true; });
            var boxes = [];
            rep.doc.layers.forEach(function (layer) {
                layer.elements.forEach(function (e) { if (bad[e.id]) boxes.push(Core.shapeBounds(e.shape)); });
            });
            mountMap(host, { layout: rep.doc, base: S.fieldData.doc, game: lookup() }, boxes, 'The map placed on your field');
        }
    }

    // ------------------------------------------------------------------ the choices

    function conflictsToAsk() {
        return S.report ? S.report.conflicts.filter(function (c) { return c.level === 'conflict'; }) : [];
    }

    function paintActions() {
        clear(ui.s4);
        var rep = S.report, canAdopt = !!(rep && rep.transform && S.fieldRow);
        var mineGame = !!game.can_edit;
        var primaryAdopt = canAdopt && rep.verdict !== 'does_not_fit';
        var row = el('div', 'bgf-buttons');
        if (canAdopt) {
            var label = rep.verdict === 'does_not_fit' ? 'Adopt anyway' : 'Adopt onto my field';
            row.appendChild(btn(label, primaryAdopt ? 'bgl-btn-primary' : '', function () { adopt(false); }));
            if (conflictsToAsk().length) row.appendChild(btn('Adopt and adjust the game', '', function () { askConflicts(); }));
        }
        var cont = btn('Continue without a map', canAdopt && !primaryAdopt || (rep && rep.verdict === 'does_not_fit') ? 'bgl-btn-primary' : '', continueWithout);
        cont.id = 'bgf-continue';
        row.appendChild(cont);
        var cancel = el('a', 'bgl-btn', 'Cancel');
        cancel.href = game.slug ? cfg.uir + 'BattleGame/s/' + encodeURIComponent(game.slug) : cfg.uir + 'BattleGame/game/' + game.id;
        row.appendChild(cancel);
        ui.s4.appendChild(row);
        if (!mineGame) ui.s4.appendChild(el('p', 'bgl-muted', 'This is not your game, so a private copy of it is made for you either way. Nothing is changed on the original.'));
        ui.ask = el('div', 'bgf-ask');
        ui.ask.hidden = true;
        ui.s4.appendChild(ui.ask);
    }

    function askConflicts() {
        var list = conflictsToAsk();
        clear(ui.ask);
        ui.ask.hidden = false;
        ui.ask.appendChild(el('h3', 'bgf-h3', 'This game conflicts with the rules at your field'));
        ui.ask.appendChild(el('p', 'bgl-muted', 'Tick "I have permission" for each one you have cleared with the site, then adopt. Anything you leave unticked is flagged on the map for you to fix.'));
        list.forEach(function (c) {
            var lab = el('label', 'bgf-conflict');
            var cb = el('input');
            cb.type = 'checkbox';
            cb.checked = !!S.ticks[c.rule];
            cb.addEventListener('change', function () { S.ticks[c.rule] = cb.checked; });
            lab.appendChild(cb);
            lab.appendChild(el('span', '', ' ' + c.message + ' '));
            lab.appendChild(el('em', '', '(I have permission)'));
            ui.ask.appendChild(lab);
        });
        ui.ask.appendChild(btn('Adopt and open the game form', 'bgl-btn-primary', function () { adopt(true); }));
    }

    function adopt(adjust) {
        var rep = S.report;
        if (!rep || !rep.transform || !S.fieldRow || S.busy) return;
        S.busy = true;
        var tray = rep.misfits.map(function (m) { return m.id; });
        var acks = adjust ? Object.keys(S.ticks).filter(function (k) { return S.ticks[k]; }) : [];
        paintReportBusy(true);
        post('layout_adopt', {
            game_id: game.id, layout_id: S.layout.id, slug: game.slug || '', field_id: S.fieldRow.id,
            transform: JSON.stringify(rep.transform), tray: JSON.stringify(tray), acks: JSON.stringify(acks)
        }).then(function (r) {
            S.busy = false;
            paintReportBusy(false);
            if (r.status !== 0) {
                if (r.csrf && window.orkAlert) window.orkAlert({ title: 'Session expired', body: r.error || 'Reload the page and try again.', confirmLabel: 'Reload' }).then(function () { window.location.reload(); });
                else alertOr('Could not adopt this map', r.error || 'Try again.');
                return;
            }
            // What the server left out beyond what this page already sent to the tray (the field changed since the check, or the two containment
            // checks differ) goes to the tray too, and labels or annotations that did not stand are counted in a note for the editor.
            var elIds = {}, trayHas = {}, extra = [], lost = 0;
            rep.doc.layers.forEach(function (layer) { layer.elements.forEach(function (e) { elIds[String(e.id)] = true; }); });
            tray.forEach(function (id) { trayHas[String(id)] = true; });
            (r.dropped || []).forEach(function (id) {
                id = String(id);
                if (elIds[id]) { if (!trayHas[id]) { trayHas[id] = true; extra.push(id); } } else { lost++; }
            });
            storeTray(r, rep, tray.concat(extra), lost > 0 ? [droppedNote(lost)] : []);
            if (adjust) window.location.href = cfg.uir + 'BattleGame/edit/' + r.game_id + '#bgl-sec-classes';
            else window.location.href = cfg.uir + 'BattleGame/layout/' + r.layout_id;
        });
    }

    function paintReportBusy(on) {
        ui.s4.classList.toggle('is-busy', !!on);
        Array.prototype.forEach.call(ui.s4.querySelectorAll('button'), function (b) { b.disabled = !!on; });
    }

    /** The misfits wait in this browser tab for the editor: elements as placed, references pointed at the copy's own rows. */
    function storeTray(r, rep, ids, notes) {
        notes = notes || [];
        if (!ids.length && !notes.length) return;
        var maps = r.maps || {}, want = {};
        ids.forEach(function (id) { want[id] = true; });
        var items = [];
        rep.doc.layers.forEach(function (layer) {
            layer.elements.forEach(function (e) {
                if (!want[e.id]) return;
                var c = JSON.parse(JSON.stringify(e));
                [['team_id', 'team'], ['objective_id', 'objective'], ['zone_id', 'zone']].forEach(function (p) {
                    if (c[p[0]] === undefined || c[p[0]] === null) return;
                    var m = maps[p[1]] || {}, to = m[String(c[p[0]])];
                    if (to === undefined) delete c[p[0]]; else c[p[0]] = to;
                });
                var labels = rep.doc.labels.filter(function (l) { return l.attach === e.id; }).map(function (l) { return JSON.parse(JSON.stringify(l)); });
                items.push({ layer: layer.id, el: c, labels: labels });
            });
        });
        try { window.sessionStorage.setItem('bgm-tray-' + r.layout_id, JSON.stringify({ v: 1, items: items, notes: notes })); } catch (e) { /* storage may be off: the layout is valid without the tray */ }
    }

    function continueWithout() {
        if (S.busy) return;
        if (game.can_edit) { window.location.href = cfg.uir + 'BattleGame/game/' + game.id; return; }
        if (!game.can_copy) { alertOr('Cannot copy', 'This game cannot be copied by you.'); return; }
        S.busy = true;
        paintReportBusy(true);
        post('copy', game.slug ? { id: game.id, slug: game.slug, no_layouts: 1 } : { id: game.id, no_layouts: 1 }).then(function (r) {
            S.busy = false;
            paintReportBusy(false);
            if (r.status === 0 && r.url) { window.location.href = r.url; return; }
            if (r.csrf && window.orkAlert) window.orkAlert({ title: 'Session expired', body: r.error || 'Reload the page and try again.', confirmLabel: 'Reload' }).then(function () { window.location.reload(); });
            else alertOr('Could not copy', r.error || 'Try again.');
        });
    }

    // ------------------------------------------------------------------ go

    S.layout = pickLayout(cfg.preselect && cfg.preselect.layout_id);
    build();
    loadFields();
})();
