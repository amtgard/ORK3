/*
 * Form section 15, "Maps", and the map notes on the game form (phase 6, spec 7.5, 12.3).
 * The list lives outside the game document: every action here is its own request (layout_create, layout_rename, layout_reorder,
 * layout_delete), so it works on a game that has unsaved edits. Text from the server goes in with textContent only.
 * On a new game the section waits for the first save (bgl:saved) to give it the game id.
 */
(function () {
    'use strict';
    var cfg = window.BglConfig || {};
    var game = cfg.game;
    var gameId = game && game.id;
    var form = document.getElementById('bgl-form');
    if (!form) return;

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    function post(action, data) {
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch(cfg.uir + 'BattleGameAjax/' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' } })
            .then(function (r) { return r.json(); }).catch(function () { return { status: 1, error: 'Network problem. Try again.' }; });
    }

    // Drawn like the other form sections (a card), but never collapsed: its Add button and list are the whole section.
    var card = el('section', 'bgl-form-section is-open');
    card.id = 'bgl-sec-layouts';
    var head = el('h2', 'bgl-sec-static', 'Maps');
    card.appendChild(head);
    var section = el('div', 'bgl-sec-body');
    card.appendChild(section);
    var intro = el('p', 'bgl-hint', 'Save the game first, then draw a map.');
    section.appendChild(intro);
    var list = el('ul', 'bgl-layout-list');
    var msg = el('p', 'bgl-status');
    msg.setAttribute('role', 'status');
    msg.setAttribute('aria-live', 'polite');
    section.appendChild(list);
    section.appendChild(msg);
    form.appendChild(card);

    var nav = document.querySelector('.bgl-sections');
    if (nav) {
        var a = el('a', '', 'Maps');
        a.href = '#bgl-sec-layouts';
        nav.appendChild(a);
    }

    var layouts = [];
    function say(text, err) { msg.textContent = text || ''; msg.classList.toggle('bgl-status-err', !!err); }

    function refresh() {
        return post('layout_list', { game_id: gameId }).then(function (r) {
            if (r.status !== 0) { say(r.error || 'Could not load the maps.', true); return; }
            layouts = r.layouts || [];
            draw();
        });
    }

    function draw() {
        list.textContent = '';
        if (!layouts.length) list.appendChild(el('li', 'bgl-muted', 'No maps yet.'));
        layouts.forEach(function (l, i) {
            var li = el('li', 'bgl-layout-row');
            li.appendChild(el('strong', '', l.name));
            // A map with no field says so in its badge; only a map on a field names that field.
            if (l.base) li.appendChild(el('span', 'bgl-muted', l.base.name || 'A field'));
            if (l.kind === 'generic') li.appendChild(el('span', 'bgl-badge', 'No field'));
            if (l.needs_review) li.appendChild(el('span', 'bgl-badge bgl-badge-warn', 'Needs review'));
            var open = el('a', 'bgl-btn bgl-layout-open', 'Open in the map editor');
            open.href = cfg.uir + 'BattleGame/layout/' + l.id;
            li.appendChild(open);
            var btn = function (text, fn, disabled) {
                var b = el('button', 'bgl-btn', text);
                b.type = 'button';
                b.disabled = !!disabled;
                b.addEventListener('click', fn);
                li.appendChild(b);
            };
            btn('Rename', function () { rename(l); });
            btn('Move up', function () { move(i, -1); }, i === 0);
            btn('Move down', function () { move(i, 1); }, i === layouts.length - 1);
            btn('Delete', function () { remove(l); });
            list.appendChild(li);
        });
        addBtn.disabled = layouts.length >= (cfg.catalog && cfg.catalog.LIMITS ? cfg.catalog.LIMITS.layouts_per_game : 6);
    }

    function rename(l) {
        var input = el('input', 'bgl-input');
        input.type = 'text';
        input.value = l.name;
        input.maxLength = 80;
        input.setAttribute('aria-label', 'Map name');
        var ok = el('button', 'bgl-btn bgl-btn-primary', 'Save name');
        ok.type = 'button';
        var cancel = el('button', 'bgl-btn', 'Cancel');
        cancel.type = 'button';
        var row = el('li', 'bgl-layout-row');
        row.appendChild(input); row.appendChild(ok); row.appendChild(cancel);
        list.insertBefore(row, list.children[layouts.indexOf(l)]);
        list.removeChild(row.nextSibling);
        input.focus();
        cancel.addEventListener('click', function () { draw(); });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); ok.click(); }
            else if (e.key === 'Escape') { e.preventDefault(); draw(); }
        });
        ok.addEventListener('click', function () {
            post('layout_rename', { id: l.id, name: input.value }).then(function (r) {
                if (r.status !== 0) { say(r.error || 'Could not rename.', true); return; }
                say('Renamed.');
                refresh();
            });
        });
    }
    function move(i, d) {
        var ids = layouts.map(function (l) { return l.id; });
        var t = ids[i]; ids[i] = ids[i + d]; ids[i + d] = t;
        post('layout_reorder', { game_id: gameId, ids: JSON.stringify(ids) }).then(function (r) { if (r.status !== 0) say(r.error || 'Could not reorder.', true); refresh(); });
    }
    function remove(l) {
        var go = function () { post('layout_delete', { id: l.id }).then(function (r) { if (r.status !== 0) say(r.error || 'Could not delete.', true); else say('Deleted.'); refresh(); }); };
        if (window.orkConfirm) window.orkConfirm({ title: 'Delete this map?', body: l.name + ' will be deleted. The game and your field stay as they are.', confirmLabel: 'Delete', danger: true }).then(function (ok) { if (ok) go(); });
        else go();
    }

    // Add a map: an inline form (name, kind, field or free grid size in feet).
    var addBtn, box;
    function mount() {
        intro.textContent = 'Draw this game on one of your fields, or on no field as a suggestion anyone can follow. Walls, cones, teams and starts go here. Up to 6 maps, one of them with no field.';
        addBtn = el('button', 'bgl-btn bgl-btn-primary', 'Add a map');
        addBtn.type = 'button';
        section.appendChild(addBtn);
        box = el('div', 'bgl-layout-add');
        box.hidden = true;
        section.appendChild(box);
        addBtn.addEventListener('click', function () {
            box.hidden = !box.hidden;
            if (!box.hidden && !box.firstChild) buildAdd();
        });
        refresh();
    }
    function field(label, input) {
        var w = el('label', 'bgl-field');
        w.appendChild(el('span', 'bgl-label', label));
        w.appendChild(input);
        return w;
    }
    // Sizes offered for a map with no field, in feet.
    var PLAYFIELDS = [[40, 40], [40, 60], [60, 60], [40, 80], [60, 80], [80, 80], [60, 100], [80, 100], [100, 100], [100, 150], [150, 150], [150, 200], [200, 200], [300, 200]];
    function buildAdd() {
        var hasGeneric = layouts.some(function (l) { return l.kind === 'generic'; });
        var name = el('input', 'bgl-input'); name.type = 'text'; name.maxLength = 80; name.value = 'Map ' + (layouts.length + 1);
        var kind = el('select', 'bgl-input');
        [['generic', 'No field, just a suggested map'], ['site', 'One of our fields']].forEach(function (o) {
            var op = el('option', '', o[1] + (o[0] === 'generic' && hasGeneric ? ' (this game already has one)' : '')); op.value = o[0];
            if (o[0] === 'generic' && hasGeneric) op.disabled = true;
            kind.appendChild(op);
        });
        kind.value = hasGeneric ? 'site' : 'generic';
        var base = el('select', 'bgl-input');
        var pick = el('option', '', 'Choose a field'); pick.value = ''; base.appendChild(pick);
        var size = el('select', 'bgl-input');
        PLAYFIELDS.forEach(function (p) { var o = el('option', '', p[0] + ' \u00d7 ' + p[1] + ' ft'); o.value = p[0] + 'x' + p[1]; size.appendChild(o); });
        var custom = el('option', '', 'Another size\u2026'); custom.value = 'custom'; size.appendChild(custom);
        size.value = '60x60';
        var w = el('input', 'bgl-input'); w.type = 'number'; w.min = 20; w.max = 600; w.value = 100;
        var h = el('input', 'bgl-input'); h.type = 'number'; h.min = 20; h.max = 600; h.value = 100;
        var sizeRow = el('div', 'bgl-layout-grid');
        sizeRow.appendChild(field('Width (ft)', w)); sizeRow.appendChild(field('Height (ft)', h));
        var baseField = field('Field', base), sizeField = field('Map size', size);
        var go = el('button', 'bgl-btn bgl-btn-primary', 'Create map'); go.type = 'button';
        var sync = function () {
            var generic = kind.value === 'generic';
            baseField.hidden = generic; sizeField.hidden = !generic;
            sizeRow.hidden = !generic || size.value !== 'custom';
        };
        kind.addEventListener('change', sync); size.addEventListener('change', sync);
        box.appendChild(el('p', 'bgl-hint', 'A field is what your site looks like every day. This map is how the game is set up on it: walls, cones, teams, spawns.'));
        box.appendChild(field('Name', name)); box.appendChild(field('Draw it on', kind)); box.appendChild(baseField); box.appendChild(sizeField); box.appendChild(sizeRow); box.appendChild(go);
        post('field_list', { scope: 'all' }).then(function (r) {
            if (r.status !== 0) return;
            (r.rows || []).forEach(function (f) { var o = el('option', '', f.name); o.value = f.id; base.appendChild(o); });
            if (hasGeneric && !(r.rows || []).length) box.appendChild(el('p', 'bgl-hint', 'This game already has its one map with no field, and you have no field yet. Draw one under Fields to add another map.'));
        });
        go.addEventListener('click', function () {
            var data = { game_id: gameId, name: name.value, kind: kind.value };
            if (kind.value === 'site') {
                if (!base.value) { say('Choose a field, or switch to "No field, just a suggested map".', true); return; }
                data.base_field_id = base.value;
            } else {
                var wf = size.value === 'custom' ? Number(w.value) : Number(size.value.split('x')[0]);
                var hf = size.value === 'custom' ? Number(h.value) : Number(size.value.split('x')[1]);
                data.grid = JSON.stringify({ w: Math.ceil(wf / 5), h: Math.ceil(hf / 5) });
            }
            post('layout_create', data).then(function (r) {
                if (r.status !== 0) { say(r.error || 'Could not create the map.', true); return; }
                window.location.href = cfg.uir + 'BattleGame/layout/' + r.id;
            });
        });
        sync();
    }

    // Section 7 side notes: "2 of your maps are on no-archery sites."
    var PHRASE = { projectiles: 'no-archery sites', spell_balls: 'sites where nothing is thrown', siege: 'sites with no siege weapons', anchored_props: 'sites where nothing is staked',
        'props.structure': 'sites with no structures', total_min: 'sites with a player limit', total_max: 'sites with a player limit', running_heavy: 'hard or shared sites', intensity: 'hard or shared sites' };
    function siteNotes(notes) {
        var host = document.getElementById('bgl-sec-classes');
        if (!host) return;
        var old = document.getElementById('bgl-site-notes');
        if (old) old.parentNode.removeChild(old);
        var keys = Object.keys(notes || {}).filter(function (k) { return PHRASE[k]; });
        if (!keys.length) return;
        var ul = el('ul', 'bgl-hint bgl-site-notes');
        ul.id = 'bgl-site-notes';
        var seen = {};
        keys.forEach(function (k) {
            var text = notes[k] + ' of your maps ' + (notes[k] === 1 ? 'is' : 'are') + ' on ' + PHRASE[k] + '.';
            if (seen[text]) return;
            seen[text] = true;
            ul.appendChild(el('li', '', text));
        });
        host.insertBefore(ul, host.children[1] || null);
    }
    siteNotes(game && game.site_notes);

    // After a save: the first one of a new game starts the section; later ones say what happened to the maps.
    document.addEventListener('bgl:saved', function (e) {
        var r = e.detail || {};
        if (!gameId) {
            if (r.id) { gameId = r.id; mount(); }
            return;
        }
        var parts = [];
        if (r.layout_refs_cleared > 0) parts.push(r.layout_refs_cleared + ' map marker' + (r.layout_refs_cleared === 1 ? '' : 's') + ' lost their team or objective; their maps are marked for review.');
        if ((r.layouts_needing_review || []).length) parts.push('Check these maps against their sites: ' + r.layouts_needing_review.map(function (l) { return l.name; }).join(', ') + '.');
        if (parts.length) say(parts.join(' '), false);
        refresh();
    });

    if (gameId) mount();
})();
