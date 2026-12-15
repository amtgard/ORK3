/*
 * Form section 15, "Field layouts", and the layout notes on the game form (phase 6, spec 7.5, 12.3).
 * The list lives outside the game document: every action here is its own request (layout_create, layout_rename, layout_reorder,
 * layout_delete), so it works on a game that has unsaved edits. Text from the server goes in with textContent only.
 */
(function () {
    'use strict';
    var cfg = window.BglConfig || {};
    var game = cfg.game;
    var form = document.getElementById('bgl-form');
    if (!game || !game.id || !form) return;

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

    var section = el('section', 'bgl-form-section');
    section.id = 'bgl-sec-layouts';
    section.appendChild(el('h2', '', 'Field layouts'));
    section.appendChild(el('p', 'bgl-hint', 'Draw how this game sits on a field you have, or on an empty grid. Up to 6 layouts, one of them generic.'));
    var list = el('ul', 'bgl-layout-list');
    var msg = el('p', 'bgl-status');
    msg.setAttribute('role', 'status');
    msg.setAttribute('aria-live', 'polite');
    section.appendChild(list);
    section.appendChild(msg);
    form.appendChild(section);

    var nav = document.querySelector('.bgl-sections');
    if (nav) {
        var a = el('a', '', 'Field layouts');
        a.href = '#bgl-sec-layouts';
        nav.appendChild(a);
    }

    var layouts = [];
    function say(text, err) { msg.textContent = text || ''; msg.classList.toggle('bgl-status-err', !!err); }

    function refresh() {
        return post('layout_list', { game_id: game.id }).then(function (r) {
            if (r.status !== 0) { say(r.error || 'Could not load the layouts.', true); return; }
            layouts = r.layouts || [];
            draw();
        });
    }

    function draw() {
        list.textContent = '';
        if (!layouts.length) list.appendChild(el('li', 'bgl-muted', 'No layouts yet.'));
        layouts.forEach(function (l, i) {
            var li = el('li', 'bgl-layout-row');
            li.appendChild(el('strong', '', l.name));
            li.appendChild(el('span', 'bgl-muted', l.base ? (l.base.name || 'A field base') : 'Free grid'));
            if (l.kind === 'generic') li.appendChild(el('span', 'bgl-badge', 'Generic'));
            if (l.needs_review) li.appendChild(el('span', 'bgl-badge bgl-badge-warn', 'Needs review'));
            var open = el('a', 'bgl-btn', 'Open in editor');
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
            btn('Up', function () { move(i, -1); }, i === 0);
            btn('Down', function () { move(i, 1); }, i === layouts.length - 1);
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
        input.setAttribute('aria-label', 'Layout name');
        var ok = el('button', 'bgl-btn bgl-btn-primary', 'Save name');
        ok.type = 'button';
        var row = el('li', 'bgl-layout-row');
        row.appendChild(input); row.appendChild(ok);
        list.insertBefore(row, list.children[layouts.indexOf(l)]);
        list.removeChild(row.nextSibling);
        input.focus();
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
        post('layout_reorder', { game_id: game.id, ids: JSON.stringify(ids) }).then(function (r) { if (r.status !== 0) say(r.error || 'Could not reorder.', true); refresh(); });
    }
    function remove(l) {
        var go = function () { post('layout_delete', { id: l.id }).then(function (r) { if (r.status !== 0) say(r.error || 'Could not delete.', true); else say('Deleted.'); refresh(); }); };
        if (window.orkConfirm) window.orkConfirm({ title: 'Delete this layout?', body: l.name + ' will be deleted. A layout has no history.', confirmLabel: 'Delete', danger: true }).then(function (ok) { if (ok) go(); });
        else go();
    }

    // Add a layout: an inline form (name, kind, base or free grid size in feet).
    var addBtn = el('button', 'bgl-btn bgl-btn-primary', 'Add a layout');
    addBtn.type = 'button';
    section.appendChild(addBtn);
    var box = el('div', 'bgl-layout-add');
    box.hidden = true;
    section.appendChild(box);
    addBtn.addEventListener('click', function () {
        box.hidden = !box.hidden;
        if (!box.hidden && !box.firstChild) buildAdd();
    });
    function field(label, input) {
        var w = el('label', 'bgl-field');
        w.appendChild(el('span', 'bgl-label', label));
        w.appendChild(input);
        return w;
    }
    function buildAdd() {
        var name = el('input', 'bgl-input'); name.type = 'text'; name.maxLength = 80; name.value = 'Layout ' + (layouts.length + 1);
        var kind = el('select', 'bgl-input');
        [['site', 'For a site'], ['generic', 'Generic (no field)']].forEach(function (o) { var op = el('option', '', o[1]); op.value = o[0]; kind.appendChild(op); });
        var base = el('select', 'bgl-input');
        var free = el('option', '', 'A free grid (no field)'); free.value = ''; base.appendChild(free);
        var w = el('input', 'bgl-input'); w.type = 'number'; w.min = 20; w.max = 600; w.value = 300;
        var h = el('input', 'bgl-input'); h.type = 'number'; h.min = 20; h.max = 600; h.value = 200;
        var gridRow = el('div', 'bgl-layout-grid');
        gridRow.appendChild(field('Width (ft)', w)); gridRow.appendChild(field('Height (ft)', h));
        var go = el('button', 'bgl-btn bgl-btn-primary', 'Create layout'); go.type = 'button';
        var sync = function () { gridRow.hidden = base.value !== ''; base.disabled = kind.value === 'generic'; if (kind.value === 'generic') { base.value = ''; gridRow.hidden = false; } };
        base.addEventListener('change', sync); kind.addEventListener('change', sync);
        box.appendChild(field('Name', name)); box.appendChild(field('Kind', kind)); box.appendChild(field('Field base', base)); box.appendChild(gridRow); box.appendChild(go);
        post('field_list', { scope: 'all' }).then(function (r) {
            if (r.status !== 0) return;
            (r.rows || []).forEach(function (f) { var o = el('option', '', f.name); o.value = f.id; base.appendChild(o); });
        });
        go.addEventListener('click', function () {
            var data = { game_id: game.id, name: name.value, kind: kind.value };
            if (base.value) data.base_field_id = base.value;
            else data.grid = JSON.stringify({ w: Math.ceil(Number(w.value) / 5), h: Math.ceil(Number(h.value) / 5) });
            post('layout_create', data).then(function (r) {
                if (r.status !== 0) { say(r.error || 'Could not create the layout.', true); return; }
                window.location.href = cfg.uir + 'BattleGame/layout/' + r.id;
            });
        });
        sync();
    }

    // Section 7 side notes: "2 of your layouts are on no-archery sites."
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
            var text = notes[k] + ' of your layouts ' + (notes[k] === 1 ? 'is' : 'are') + ' on ' + PHRASE[k] + '.';
            if (seen[text]) return;
            seen[text] = true;
            ul.appendChild(el('li', '', text));
        });
        host.insertBefore(ul, host.children[1] || null);
    }
    siteNotes(game.site_notes);

    // After a save: say what happened to the layouts.
    document.addEventListener('bgl:saved', function (e) {
        var r = e.detail || {};
        var parts = [];
        if (r.layout_refs_cleared > 0) parts.push(r.layout_refs_cleared + ' map marker' + (r.layout_refs_cleared === 1 ? '' : 's') + ' lost their team or objective; their layouts are marked for review.');
        if ((r.layouts_needing_review || []).length) parts.push('Check these layouts against their sites: ' + r.layouts_needing_review.map(function (l) { return l.name; }).join(', ') + '.');
        if (parts.length) say(parts.join(' '), false);
        refresh();
    });

    refresh();
})();
