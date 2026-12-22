/*
 * The Layouts section of the game page and the share page (phase 6, spec 7.5 and 12.4). Loaded lazily with layout_list when the
 * section scrolls into view; draws each layout read-only through BgmRender (the same renderer as the editor and the exports).
 * Every string from the server goes in with textContent; the map is built from vnodes by BgmRender.mount.
 */
(function () {
    'use strict';
    var cfg = window.BglConfig || {};
    var host = document.getElementById('bgl-layouts');
    var game = cfg.game;
    if (!host || !game || !window.BgmCore || !window.BgmRender || !cfg.mapCatalog) return;
    var Core = window.BgmCore, R = window.BgmRender, X = window.BgmExport;
    Core.configure(cfg.mapCatalog);

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }

    var RULE_BADGE = {
        no_projectiles: 'Drawn for a no-archery site', no_thrown: 'Drawn for a site where nothing is thrown', no_siege: 'Drawn for a site with no siege weapons',
        no_stakes: 'Drawn for a site where nothing is staked', no_structures: 'Drawn for a site with no structures', hard_surface: 'Drawn for a hard surface',
        shared_space: 'Drawn for a shared public space'
    };
    function badgeText(rule, layout) {
        if (rule === 'max_players') return layout.base && layout.base.capacity ? 'Site capacity ' + layout.base.capacity : 'Site capacity noted';
        var info = cfg.mapCatalog.site_rules[rule];
        if (RULE_BADGE[rule]) return RULE_BADGE[rule];
        return info ? info.label : null;   // an unknown key from the server is skipped, never shown as an object (review N7)
    }

    function gameLookup() {
        var teams = {};
        (game.teams || []).forEach(function (t) { teams[t.id] = t; });
        return { teams: teams, objectives: {} };
    }
    function byId(list, id) { return (list || []).filter(function (x) { return x.id === id; })[0] || null; }

    function load() {
        var fd = new FormData();
        fd.append('game_id', game.id);
        if (game.slug) fd.append('slug', game.slug);
        return fetch(cfg.uir + 'BattleGameAjax/layout_list', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); }).catch(function () { return { status: 1 }; });
    }

    function show(layouts) {
        host.textContent = '';
        if (!layouts.length) return;
        var section = el('section', 'bgl-section');
        section.appendChild(el('h2', '', layouts.length === 1 ? 'Map' : 'Maps'));
        var tabs = el('div', 'bgl-layout-tabs');
        tabs.setAttribute('role', 'tablist');
        tabs.setAttribute('aria-label', 'Maps');
        var body = el('div', 'bgl-layout-body');
        body.id = 'bgl-layout-panel';
        var current = null;
        layouts.forEach(function (l, i) {
            var b = el('button', 'bgl-btn bgl-layout-tab', l.name);
            b.type = 'button';
            b.id = 'bgl-layout-tab-' + l.id;
            b.setAttribute('role', 'tab');
            b.setAttribute('aria-selected', 'false');
            b.setAttribute('aria-controls', body.id);
            b.setAttribute('data-layout', l.id);
            b.addEventListener('click', function () { pick(i); });
            // Arrow keys move between tabs (the tab pattern); Tab itself goes on into the panel.
            b.addEventListener('keydown', function (e) {
                var d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
                if (!d) return;
                e.preventDefault();
                var j = (i + d + layouts.length) % layouts.length;
                pick(j);
                tabs.children[j].focus();
            });
            tabs.appendChild(b);
        });
        function pick(i) {
            current = i;
            Array.prototype.forEach.call(tabs.children, function (b, k) {
                b.setAttribute('aria-selected', k === i ? 'true' : 'false');
                b.tabIndex = k === i ? 0 : -1;
            });
            if (layouts.length > 1) body.setAttribute('aria-labelledby', tabs.children[i].id);
            draw(body, layouts[i]);
        }
        if (layouts.length > 1) { section.appendChild(tabs); body.setAttribute('role', 'tabpanel'); }
        section.appendChild(body);
        host.appendChild(section);
        pick(0);
    }

    /** The details of the tapped element: label, type, team, objective, zone, note (all as text). */
    function showDetails(popup, doc, hit) {
        popup.textContent = '';
        if (!hit) { popup.hidden = true; return; }
        var title, kind, note = '', parts = [];
        if (hit.kind === 'label') {
            var lab = Core.findLabel(doc, hit.id);
            if (!lab) { popup.hidden = true; return; }
            title = lab.text; kind = 'Label';
        } else {
            var f = Core.findElement(doc, hit.id);
            if (!f) { popup.hidden = true; return; }
            var info = ((cfg.mapCatalog.layout_types || {})[f.layer.id] || {})[f.el.type];
            kind = info ? info.label : f.el.type;
            title = f.el.name || kind;
            note = f.el.note || '';
            var team = byId(game.teams, f.el.team_id), obj = byId(game.objectives, f.el.objective_id), zone = byId(game.zones, f.el.zone_id);
            if (team) parts.push('Team: ' + team.name);
            if (obj) parts.push('Objective: ' + (obj.name || obj.label));
            if (zone && zone.name) parts.push('Zone: ' + zone.name);
            if (f.el.seq) parts.push('Number ' + f.el.seq);
        }
        var strong = document.createElement('strong');
        strong.textContent = title;
        popup.appendChild(strong);
        var k = document.createElement('span');
        k.className = 'bgl-muted';
        k.textContent = ' (' + kind + ')';
        popup.appendChild(k);
        if (parts.length) { var pl = document.createElement('p'); pl.textContent = parts.join(' · '); popup.appendChild(pl); }
        if (note) { var pn = document.createElement('p'); pn.textContent = note; popup.appendChild(pn); }
        popup.hidden = false;
    }

    /** A legend swatch: a plain coloured box or line, or a small inline drawing for a cone or an icon. Colours come from the renderer's own tables. */
    function swatchEl(sw) {
        var span = el('span', 'bgl-swatch');
        var PR = R.PRINT;
        var drawn = function (kids) {
            span.style.background = 'transparent'; span.style.border = '0';
            span.appendChild(R.mount({ tag: 'svg', attrs: { viewBox: '-0.7 -0.7 1.4 1.4', width: 16, height: 16, 'aria-hidden': 'true' }, children: kids, text: null }, document));
        };
        if (sw.shape === 'cone' || (sw.shape === 'point' && sw.key === 'cone' && sw.hex)) {
            var fill = sw.fill || sw.hex;
            drawn([{ tag: 'path', attrs: { d: 'M0 -0.45L0.3 0.25H-0.3Z', fill: fill, stroke: '#333333', 'stroke-width': 0.06 }, children: [], text: null },
                { tag: 'rect', attrs: { x: -0.45, y: 0.25, width: 0.9, height: 0.18, fill: fill, stroke: '#333333', 'stroke-width': 0.06 }, children: [], text: null }]);
        } else if (sw.shape === 'icon' && R.icons.get(sw.key)) {
            var ic = R.icons.get(sw.key), k = 1.3 / Math.max(ic.w, ic.h);
            drawn([{ tag: 'path', attrs: { d: ic.d, fill: sw.hex || '#444444', transform: 'scale(' + k + ') translate(' + (-ic.w / 2) + ' ' + (-ic.h / 2) + ')' }, children: [], text: null }]);
        } else if (sw.shape === 'line') {
            if (sw.stroke || /^#[0-9a-fA-F]{6}$/.test(sw.hex || '')) { span.style.borderTop = '3px solid ' + (sw.stroke || sw.hex); span.style.height = '0'; }
            else { var lt = PR.line[sw.key] || PR.line.other; span.style.borderTop = '3px solid ' + lt.stroke; span.style.height = '0'; }
        } else if (sw.type === 'nogo') {
            span.style.background = '#fbe3e0'; span.style.borderColor = PR.nogoStroke;
        } else if (sw.type === 'terrain') {
            var tt = PR.terrain[sw.key] || PR.terrain.rough;
            span.style.background = tt.bg; span.style.borderColor = tt.ink;
        } else if (sw.type === 'feature') {
            var ar = PR.area[sw.key] || PR.area.other;
            span.style.background = sw.hex || ar.fill; span.style.borderColor = ar.stroke;
            if (sw.shape === 'point') span.style.borderRadius = '50%';
        } else {
            span.style.background = (sw.fill || '').indexOf('url(') === 0 ? '#ddd' : sw.fill;
            span.style.borderColor = sw.stroke;
            if (sw.shape === 'marker') span.style.borderRadius = '50%';
        }
        return span;
    }

    function draw(body, l) {
        body.textContent = '';
        var doc = l.doc, base = l.base && l.base.doc ? l.base.doc : null;
        var game2 = gameLookup();
        var head = el('div', 'bgl-layout-head');
        head.appendChild(el('h3', '', l.name));
        if (l.kind === 'generic') head.appendChild(el('span', 'bgl-badge', 'No field'));
        if (l.base && l.base.name) head.appendChild(el('span', 'bgl-muted', 'on ' + l.base.name));
        (l.site_rules || []).forEach(function (r) { var t = badgeText(r, l); if (t) head.appendChild(el('span', 'bgl-badge bgl-badge-site', t)); });
        body.appendChild(head);
        (l.acks || []).forEach(function (a) {
            var what = { no_projectiles: 'Archery', no_thrown: 'Thrown items', no_siege: 'Siege weapons', no_stakes: 'Staked props', no_structures: 'Structures', max_players: 'This many players' }[a.rule] || 'This';
            body.appendChild(el('p', 'bgl-ack-note', what + ' used here by permission.'));
        });
        if (cfg.layoutsOwner && l.base_newer) body.appendChild(el('p', 'bgl-notice', 'The field this map is drawn on has changed. Open the map to review it.'));
        if (cfg.layoutsOwner) {
            var edit = el('a', 'bgl-btn', 'Edit map');
            edit.href = cfg.uir + 'BattleGame/layout/' + l.id;
            body.appendChild(edit);
        }
        var view = el('div', 'bgl-layout-map');
        var state = { hidden: new Set(), rings: true };
        var svg = null, vb = null;   // vb is the current view as a number array [x, y, w, h]
        var legendId = 'bgl-layout-legend-' + l.id;
        var MIN_SCALE = 2, MAX_SCALE = 90;
        function setView(next) {
            vb = next;
            svg.setAttribute('viewBox', vb.map(function (q) { return Math.round(q * 1000) / 1000; }).join(' '));
        }
        // One finger or the mouse pans, two fingers pinch, the wheel zooms: the same viewer controls as the field page.
        function attachTools() {
            if (!window.BgmTools) return;
            var noop = { down: function () {}, move: function () {}, up: function () {}, cancel: function () {} };
            window.BgmTools.attach(svg, {
                getTool: function () { return noop; },
                toPoint: function () { return {}; },
                panBy: function (dx, dy) { setView(Core.panView(svg.getBoundingClientRect(), vb, dx, dy)); },
                zoomAt: function (f, cx, cy) { setView(Core.zoomView(svg.getBoundingClientRect(), vb, f, cx, cy, MIN_SCALE, MAX_SCALE)); },
                isPanKey: function () { return true; }
            });
        }
        // The map sits inside a long scrolling page: a plain wheel or trackpad scroll over it must scroll the page. Only ctrl / cmd + wheel
        // (and a trackpad pinch, which browsers send as ctrl + wheel) reaches the map's zoom handler; the +/- buttons and drag still work.
        view.addEventListener('wheel', function (e) { if (!(e.ctrlKey || e.metaKey)) e.stopPropagation(); }, true);
        function redraw() {
            var v = R.render({ layout: doc, base: base, game: game2 }, { mode: 'view', layersHidden: state.hidden, showRings: state.rings, idPrefix: R.nextPrefix(), describedBy: legendId });
            vb = vb || v.attrs.viewBox.split(' ').map(Number);
            var node = R.mount(v, document);
            node.setAttribute('viewBox', vb.join(' '));
            node.setAttribute('class', node.getAttribute('class') + ' bgl-layout-svg');
            if (svg) view.replaceChild(node, svg); else view.appendChild(node);
            svg = node;
            attachTools();
        }
        redraw();
        body.appendChild(view);
        body.appendChild(el('p', 'bgl-layout-summary bgl-muted', R.summary({ layout: doc, base: base, game: game2 })));

        // Tap an element for its name, note and what it is for (the notes were never visible before). A drag does not count.
        body.appendChild(el('p', 'bgl-hint', 'Tap anything on the map for its name and notes.'));
        var popup = el('div', 'bgl-layout-popup');
        popup.hidden = true;
        popup.setAttribute('role', 'status');
        var down = null;
        view.addEventListener('pointerdown', function (e) { down = { x: e.clientX, y: e.clientY, t: Date.now() }; });
        view.addEventListener('pointerup', function (e) {
            if (!down || !svg) return;
            var moved = Math.hypot(e.clientX - down.x, e.clientY - down.y), quick = Date.now() - down.t < 700;
            down = null;
            if (moved > 6 || !quick) return;
            var rect = svg.getBoundingClientRect(), p = Core.pointerCell(rect, vb, e.clientX, e.clientY);
            var locked = {};
            state.hidden.forEach(function (k) { locked[k] = true; });
            Core.setMode('layout');   // this page draws only layouts, so the editor's mode is the right one for hit tests
            showDetails(popup, doc, Core.hitTest(doc, p.x, p.y, { locked: locked, tolerance: 12 / Math.max(1, rect.width / (vb[2] || 1)) }));
        });
        body.appendChild(popup);

        var tools = el('div', 'bgl-layout-tools');
        var zoom = function (f) {
            var r = svg.getBoundingClientRect();
            setView(Core.zoomView(r, vb, f, r.left + r.width / 2, r.top + r.height / 2, MIN_SCALE, MAX_SCALE));
        };
        [['Zoom in', function () { zoom(1.25); }], ['Zoom out', function () { zoom(1 / 1.25); }], ['Fit', function () { vb = null; redraw(); }]].forEach(function (b) {
            var btn = el('button', 'bgl-btn', b[0]);
            btn.type = 'button';
            btn.addEventListener('click', b[1]);
            tools.appendChild(btn);
        });
        [['markers', 'Markers'], ['structures', 'Walls'], ['zones', 'Zones'], ['labels', 'Labels']].forEach(function (lr) {
            var lab = el('label', 'bgl-check');
            var cb = document.createElement('input');
            cb.type = 'checkbox'; cb.checked = true;
            cb.addEventListener('change', function () { if (cb.checked) state.hidden.delete(lr[0]); else state.hidden.add(lr[0]); redraw(); });
            lab.appendChild(cb); lab.appendChild(document.createTextNode(' ' + lr[1]));
            tools.appendChild(lab);
        });
        var rl = el('label', 'bgl-check');
        var rc = document.createElement('input');
        rc.type = 'checkbox'; rc.checked = true;
        rc.addEventListener('change', function () { state.rings = rc.checked; redraw(); });
        rl.appendChild(rc); rl.appendChild(document.createTextNode(' Rings'));
        tools.appendChild(rl);
        body.appendChild(tools);

        // Legend (the base field's no-go zones and their safety notes first, then terrain, then this layout's own markers, walls and zones).
        var legend = R.layoutLegend({ layout: doc, base: base, game: game2 });
        if (legend.length) {
            var ul = el('ul', 'bgl-layout-legend');
            ul.id = legendId;
            legend.forEach(function (e) {
                var li = el('li', '');
                li.appendChild(swatchEl(e.swatch));
                li.appendChild(document.createTextNode(' ' + e.label));
                if (e.note) li.appendChild(el('small', 'bgl-muted', ' ' + e.note));
                ul.appendChild(li);
            });
            body.appendChild(ul);
        }

        // The soft checklist (owner only: it names things the author still has to do).
        if (cfg.layoutsOwner && game.teams) {
            var roles = Core.layoutRoles(doc, base);
            var ctx = { teams: game.teams.map(function (t) { return { id: t.id }; }), objective_ids: (game.objectives || []).map(function (o) { return o.id; }), players_max: game.players_max };
            var warns = Core.layoutWarnings(doc, roles, ctx).filter(function (w) { return /^(teams|objectives)\./.test(w.path); });
            if (warns.length) {
                var wl = el('ul', 'bgl-layout-checks');
                warns.forEach(function (w) {
                    var m = /^(teams|objectives)\.(\d+)$/.exec(w.path), id = Number(m[2]);
                    var name = m[1] === 'teams' ? ((game.teams.filter(function (t) { return t.id === id; })[0] || {}).name || 'A team') : ((game.objectives || []).filter(function (o) { return o.id === id; })[0] || {}).label || 'An objective';
                    wl.appendChild(el('li', '', w.code === 'team_missing_start' ? name + ' has no start point.' : name + ' is not on the map.'));
                });
                body.appendChild(wl);
            }
        }

        if (X) {
            var ex = el('div', 'bgl-layout-export');
            var input = { layout: doc, base: base, game: game2, id: l.id, name: l.name };
            var flash = el('p', 'bgl-notice');
            flash.setAttribute('role', 'status');
            flash.hidden = true;
            var buttons = [['Download SVG', function () { X.downloadSvg(input); }],
                ['Download PNG', function () {
                    flash.hidden = true;
                    X.downloadPng(input).catch(function () { flash.textContent = 'Could not make the PNG. Try the SVG.'; flash.hidden = false; });
                }],
                ['Print, fit to one page', function () { X.print(input); }]];
            [10, 20, 40].forEach(function (ft) {
                buttons.push([X.trueScaleLabel ? X.trueScaleLabel(input, ft) : 'Print true scale, 1 in = ' + ft + ' ft', function () { X.printTrueScale(input, ft); }]);
            });
            buttons.forEach(function (b) {
                var btn = el('button', 'bgl-btn', b[0]);
                btn.type = 'button';
                btn.addEventListener('click', b[1]);
                ex.appendChild(btn);
            });
            ex.appendChild(flash);
            body.appendChild(ex);
        }
    }

    var started = false;
    function start() {
        if (started) return;
        started = true;
        load().then(function (r) { if (r.status === 0) show(r.layouts || []); }).catch(function (e) { if (window.console) console.error('layouts', e); });
    }
    if (!(game.layout_count > 0)) return;
    if ('IntersectionObserver' in window) {
        var io = new IntersectionObserver(function (es) { if (es.some(function (e) { return e.isIntersecting; })) { io.disconnect(); start(); } });
        // The empty container is display:none (it must not leave a gap), so watch a 1px sentinel inside it instead.
        var sentinel = el('span', 'bgl-layouts-sentinel');
        sentinel.style.display = 'block';
        sentinel.style.height = '1px';
        host.appendChild(sentinel);
        io.observe(sentinel);
    } else start();
})();
