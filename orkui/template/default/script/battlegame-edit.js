/*
 * Battle game form. Reads window.BglConfig ({uir, csrf, catalog, game, classes, persona, uid, limits}),
 * draws every field from the catalogue, and saves through BattleGameAjax. All DOM is built with
 * createElement/textContent; the only innerHTML is the DOMPurify-sanitized Markdown preview (BglSafe rebuilds it from an allowlist when DOMPurify is missing).
 */
(function () {
    'use strict';
    var scriptEl = document.currentScript;
    var cfg = window.BglConfig || {};
    var C = window.BglCore;
    var cat = cfg.catalog;
    if (!cfg || !C || !cat) return;

    var body = document.getElementById('bgl-form-body');
    var strip = document.getElementById('bgl-summary-strip');
    var statusEl = document.getElementById('bgl-status');
    var saveBtn = document.getElementById('bgl-save');
    if (!body || !saveBtn) return;

    // ---------------------------------------------------------------- labels

    var LABELS = {
        title: 'Title', summary: 'One-line summary', aliases: 'Also called', is_modifier: 'This is a modifier to another game',
        origin_kind: 'Where it comes from', origin_text: 'Who or where', rules_version: 'Rules version', rules_url: 'Link to the rules',
        rules_maintainer: 'Rules maintained by', players_min: 'Fewest players', players_max: 'Most players',
        players_ideal_min: 'Ideal: fewest', players_ideal_max: 'Ideal: most', count_basis: 'Those counts are', alternates: 'Alternates',
        players_note: 'Player count note', reeves_min: 'Reeves needed', reeves_ideal: 'Ideal reeves',
        team_structure: 'Team structure', team_count_min: 'Fewest teams', team_count_max: 'Most teams', team_size_fixed: 'Players on each team',
        team_formation: 'How teams are formed', team_switching: 'Switching teams', role_rotation: 'Role rotation',
        uneven_ok: 'Uneven teams are fine', teams_note: 'Team note', lives_mode: 'Lives', lives_count: 'How many lives',
        lives_formula: 'Pool formula', out_term: 'What being out is called', out_fallback: 'If the term is not used', lives_note: 'Lives note',
        respawn_trigger: 'Respawn', respawn_location: 'Respawn at', respawn_seconds: 'Count (seconds)', respawn_seconds_max: 'Up to (seconds)',
        respawn_start: 'The count starts', respawn_group: 'Group size', respawn_delay_ok: 'Reeves may delay a respawn', alive_call: 'Call when alive',
        dead_zone: 'Where the dead wait', respawn_note: 'Respawn note', refresh_trigger: 'Refresh', refresh_value: 'Refresh value',
        refresh_scope: 'Refresh applies to', refresh_note: 'Refresh note', healing: 'Healing', win_metric: 'How the game is won',
        win_score_target: 'Score to reach', win_margin: 'Win by at least', tie_breaker: 'Tie breaker', round_structure: 'Round structure',
        rounds_count: 'Number of rounds', round_minutes_min: 'Round length: shortest (minutes)', round_minutes_max: 'Round length: longest (minutes)',
        round_reset: 'Between rounds', time_limit: 'Time limit (minutes)', time_limit_max: 'Time limit: up to (minutes)',
        duration_min: 'Typical length: shortest (minutes)', duration_max: 'Typical length: longest (minutes)', setup_minutes: 'Setup (minutes)',
        setup_effort: 'Setup effort', briefing_minutes: 'Briefing (minutes)', secret_timing: 'Secret timing', timing_note: 'Timing note',
        classes_mode: 'Classes', magic: 'Spellcasting', projectiles: 'Archery and thrown weapons', spell_balls: 'Thrown magic balls',
        siege: 'Siege weapons', monsters: 'Monsters', magic_items: 'Magic items', armor: 'Armor', armor_cap: 'Armor cap', shields: 'Shields',
        weapon_rule: 'Weapons', weapon_note: 'Weapon note', battle_category: 'Setting', field_w_ft: 'Field width (feet)', field_h_ft: 'Field length (feet)',
        field_needs: 'What the field needs', flavor_md: 'Flavor', description_md: 'Overview', setup_md: 'Setup', rules_md: 'Rules', win_md: 'Winning',
        reeve_md: 'Notes for the reeve', safety_md: 'Safety', balance_md: 'Balance notes', complexity: 'Complexity (1 to 5)',
        intensity: 'Intensity (1 to 5)', running_heavy: 'Heavy to run', roleplay: 'Roleplay', newcomer_ok: 'Suits newcomers', youth_ok: 'Suits youth'
    };
    var LIST_TITLES = {
        modes: 'Modes', purposes: 'Purposes', tags: 'Tags', staff: 'Staff', teams: 'Teams', roles: 'Roles', objectives: 'Objectives',
        restrictions: 'Restrictions', props: 'Props', objects: 'Game objects', zones: 'Zones', variants: 'Variants', credits: 'Credits'
    };
    var ROW_NOUN = {
        teams: 'team', roles: 'role', objectives: 'objective', restrictions: 'restriction', props: 'prop', objects: 'object',
        zones: 'zone', variants: 'variant', credits: 'credit', staff: 'staff role'
    };
    var FIELD_LABELS = {
        name: 'Name', color: 'Color', side: 'Side', size_mode: 'Team size', size_min: 'Fewest', size_max: 'Most', size_ratio: 'Ratio parts',
        lives_mode: 'Lives', lives_count: 'Lives', lives_formula: 'Pool formula', respawn_trigger: 'Respawn', respawn_seconds: 'Count (seconds)',
        respawn_group: 'Group size', note: 'Note', team_id: 'Applies to', filled_by: 'Filled by', count_mode: 'Count',
        count_value: 'How many', count_note: 'Count note', point_value: 'Points each', class_rule: 'Class rule', weapon_rule: 'Weapon rule',
        type: 'Type', role: 'Role', label: 'Label', points: 'Points', kind: 'Kind', class_id: 'Class', subject: 'What', rule: 'Rule',
        limit_count: 'Limit', limit_per: 'Per', max_level: 'Max level', holder: 'Held by', uses: 'Uses', anchored: 'Fixed in place',
        quantity: 'Quantity', quantity_per: 'Per', quantity_note: 'Quantity note', substitute: 'Substitute', required: 'Required',
        title: 'Title', credit: 'Credit', players_min: 'Fewest players', players_max: 'Most players', description_md: 'Description',
        person_name: 'Name', person_title: 'Title', group_text: 'Group', mundane_id: 'ORK player id', kingdom_id: 'Kingdom id', park_id: 'Park id',
        indestructible: 'Indestructible', heavy: 'Heavy', who_can_touch: 'Who can touch it', drop_rule: 'If dropped', effect: 'Effect',
        size_note: 'Size', rule_note: 'Rule note', fit: 'This game is', mode: 'Mode', stage: 'Stage (1 to 12, for quests in steps)'
    };
    // Per-row groups of fields behind a "Different for this ..." toggle (spec 8.3).
    var OVERRIDES = {
        teams: ['lives_mode', 'lives_count', 'lives_formula', 'respawn_trigger', 'respawn_seconds', 'respawn_group'],
        roles: ['lives_mode', 'lives_count', 'respawn_trigger', 'respawn_seconds']
    };
    var REF_LISTS = { roles: 1, objectives: 1, restrictions: 1, zones: 1 };

    // ----------------------------------------------------------------- state

    var game = cfg.game || null;
    var state = { id: game ? game.id : null, rev: game ? game.rev : 0, dirty: false, saving: false };
    var core = {};
    var lists = {};
    var coreCtl = {};       // core field -> {wrap, kept, set(v), get()}
    var pathCtl = {};       // error path -> element
    var refSelects = [];    // [{sel, list, row, field}]
    var sectionEls = {};
    var modeBox, modeNote, tagBox, undoApplied = null;
    var edits = C.editTracker();
    var summaryTimer = null;
    var draftTimer = null;
    var purposeBox = null, checklistBody = null, checklistSummary = null;
    var undoBuf = null;        // one step: the last row removed, and the team links that removal cleared
    var vipSelects = [];       // [{sel, row}] the VIP role selects, refilled when the roles change
    var vipHadRoles = null;

    // The extra styles of this script (draft banner, checklist) are carried here, so no separate stylesheet can be missed.
    if (document.head && !document.getElementById('bgl-edit-extras')) {
        var extras = document.createElement('style');
        extras.id = 'bgl-edit-extras';
        extras.textContent = ".bgl-draft-banner { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 8px 0; padding: 10px 12px; background: var(--ork-bg-secondary); color: var(--ork-text); border: 1px solid var(--ork-border-dark); border-radius: var(--ork-radius-md); } .bgl-checklist { margin: 8px 0; padding: 0 12px; background: var(--ork-card-bg); color: var(--ork-text); border: 1px solid var(--ork-border); border-radius: var(--ork-radius-md); } .bgl-checklist-summary { cursor: pointer; padding: 10px 0; font-weight: var(--ork-font-weight-semibold); min-height: 24px; } .bgl-checklist-summary:focus-visible { outline: 2px solid var(--ork-link); outline-offset: 2px; } .bgl-checklist-body { padding-bottom: 10px; } .bgl-checklist-group h3 { margin: 8px 0 4px; font-size: var(--ork-font-size-sm); color: var(--ork-text-secondary); } .bgl-checklist-list { margin: 0; padding-left: 20px; } .bgl-checklist-list li { margin: 2px 0; } .bgl-checklist-list a { color: var(--ork-link); } html[data-theme=\"dark\"] .bgl-draft-banner { background: var(--ork-bg-secondary); border-color: var(--ork-border-dark); } html[data-theme=\"dark\"] .bgl-checklist { background: var(--ork-card-bg); border-color: var(--ork-border); }";
        document.head.appendChild(extras);
    }

    function mk(tag, attrs, kids) {
        var e = document.createElement(tag);
        if (attrs) Object.keys(attrs).forEach(function (k) {
            var v = attrs[k];
            if (v === null || v === undefined || v === false) return;
            if (k === 'text') e.textContent = v;
            else if (k === 'class') e.className = v;
            else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), v);
            else e.setAttribute(k, v === true ? '' : v);
        });
        (kids || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
        return e;
    }

    // ----------------------------------------------------------------- owner (phase 11)

    // Who keeps a NEW game: me, or a park or kingdom I am an officer of. Only drawn when there is a choice. An existing game
    // shows who keeps it; moving it is the game page's "Move this game" (the form never changes the owner).
    var ownerKey = C.ownerKey('player', 0);
    function renderOwner() {
        var slot = document.getElementById('bgl-owner-slot');
        if (!slot) return;
        slot.textContent = '';
        if (game) {
            if (game.owner && game.owner.type !== 'player') {
                slot.appendChild(mk('p', { class: 'bgl-owner-line' }, [
                    mk('span', { class: 'bgl-owner-badge bgl-owner-' + game.owner.type, text: C.ownerBadge(game.owner) }),
                    ' keeps this game. Officers can edit it. To move it, open the game page.'
                ]));
            }
            return;
        }
        var owners = (cfg.owners || []).filter(function (o) { return o && o.type; });
        if (owners.length < 2) return;
        var pre = cfg.preset_owner;
        if (pre && pre.type) ownerKey = C.ownerKey(pre.type, pre.id);
        var sel = mk('select', { id: 'bgl-owner-select', 'aria-describedby': 'bgl-owner-hint' });
        owners.forEach(function (o) {
            var key = C.ownerKey(o.type, o.id);
            var opt = mk('option', { value: key, text: o.type === 'player' ? 'Me (a personal game)' : C.ownerBadge(o) });
            if (key === ownerKey) opt.selected = true;
            sel.appendChild(opt);
        });
        sel.addEventListener('change', function () {
            ownerKey = sel.value;
            hint.textContent = ownerHint();
            state.dirty = true;
        });
        var hint = mk('p', { class: 'bgl-hint', id: 'bgl-owner-hint', text: ownerHint() });
        slot.appendChild(mk('div', { class: 'bgl-field bgl-owner-field' }, [mk('label', { for: 'bgl-owner-select', text: 'Who keeps this game?' }), sel, hint]));
    }
    function ownerHint() {
        var o = C.parseOwnerKey(ownerKey);
        return o.type === 'player' ? 'Only you can edit it, and you can move it to a park or kingdom later.'
            : 'The officers of that ' + o.type + ' can all edit it. It starts private to them.';
    }

    function dirty() { state.dirty = true; edits.touch(); scheduleSummary(); }
    function setStatus(msg, isErr) {
        statusEl.textContent = msg || '';
        statusEl.classList.toggle('bgl-status-err', !!isErr);
    }

    // A status line that carries one button (Undo). Text goes in with textContent; the line is a polite live region.
    function setStatusUndo(msg, label, fn) {
        statusEl.textContent = '';
        statusEl.classList.remove('bgl-status-err');
        statusEl.appendChild(document.createTextNode(msg + ' '));
        statusEl.appendChild(mk('button', { type: 'button', class: 'bgl-linkbtn', text: label, onclick: fn }));
    }

    function store() {
        try { return window.localStorage || null; } catch (e) { return null; }
    }

    function enumMap(constName) {
        var m = cat[constName] || {}, out = [];
        Object.keys(m).forEach(function (k) {
            var v = m[k];
            out.push([k, typeof v === 'object' && v !== null && !Array.isArray(v) ? v.label : v]);
        });
        return out;
    }

    // ------------------------------------------------------------ controls

    function toInt(v) {
        v = String(v).trim();
        if (v === '') return null;
        return /^-?\d+$/.test(v) ? parseInt(v, 10) : v; // a non-number goes to the server to be refused
    }

    /**
     * One input for a catalogue spec. get/set talk to the owner's model; onChange fires after a user edit.
     * Returns {el, input, set(v), get()}.
     */
    function control(spec, id, value, onChange) {
        var s = C.specOf(spec), el, input, get, set;
        function fire() { state.dirty = true; edits.touch(); if (onChange) onChange(get()); scheduleSummary(); }
        if (s.type === 'text' || s.type === 'url') {
            input = el = mk('input', { type: s.type === 'url' ? 'url' : 'text', id: id, maxlength: s.max, oninput: fire });
            get = function () { return input.value; };
            set = function (v) { input.value = v == null ? '' : v; };
        } else if (s.type === 'md') {
            input = mk('textarea', { id: id, maxlength: s.max, rows: 6, oninput: fire });
            var pv = mk('div', { class: 'bgl-md bgl-preview', hidden: true });
            var tgl = mk('button', { type: 'button', class: 'bgl-btn', text: 'Preview', onclick: function () {
                if (!pv.hidden) { pv.hidden = true; input.hidden = false; tgl.textContent = 'Preview'; return; }
                tgl.disabled = true;
                post('preview_md', { md: input.value }).then(function (r) {
                    tgl.disabled = false;
                    if (r.status !== 0) { setStatus(r.error || 'Could not preview.', true); return; }
                    if (window.BglSafe) window.BglSafe.fill(pv, r.html || ''); else pv.textContent = input.value;
                    pv.hidden = false; input.hidden = true; tgl.textContent = 'Edit';
                });
            } });
            el = mk('div', null, [input, pv, mk('div', { class: 'bgl-row-actions' }, [tgl])]);
            get = function () { return input.value; };
            set = function (v) { input.value = v == null ? '' : v; };
        } else if (s.type === 'int') {
            input = el = mk('input', { type: 'number', inputmode: 'numeric', id: id, min: s.min, max: s.max, step: 1, oninput: fire });
            get = function () { return toInt(input.value); };
            set = function (v) { input.value = v == null ? '' : v; };
        } else if (s.type === 'flag') {
            input = el = mk('input', { type: 'checkbox', id: id, onchange: fire });
            get = function () { return input.checked ? 1 : 0; };
            set = function (v) { input.checked = v === 1 || v === true || v === '1'; };
        } else if (s.type === 'bool') {
            var name = id + '-r', radios = {};
            var opts = [['1', 'Yes'], ['0', 'No'], ['', 'Not stated']];
            el = mk('div', { class: 'bgl-radios', role: 'radiogroup' });
            opts.forEach(function (o) {
                var r = mk('input', { type: 'radio', name: name, value: o[0], onchange: fire });
                radios[o[0]] = r;
                el.appendChild(mk('label', { class: 'bgl-radio' }, [r, ' ' + o[1]]));
            });
            input = radios[''];
            get = function () { return radios['1'].checked ? 1 : (radios['0'].checked ? 0 : null); };
            set = function (v) { radios[v === 1 || v === true ? '1' : (v === 0 || v === false ? '0' : '')].checked = true; };
        } else if (s.type === 'enum') {
            input = el = mk('select', { id: id, onchange: fire });
            get = function () { return input.value; };
            set = function (v) { input.value = v == null ? '' : v; };
        }
        if (value !== undefined) set(value);
        return { el: el, input: input, get: get, set: set };
    }

    // An enum control needs its options; childUnset is the label of the blank option for child enums.
    function enumControl(constName, id, nullable, isCore, value, onChange, requiredBlank) {
        var spec = ['enum', constName, nullable];
        var c = control(spec, id, undefined, onChange);
        var sel = c.input;
        if (isCore && nullable) sel.appendChild(mk('option', { value: 'unset', text: cat.unset || 'Not stated' }));
        else if (!isCore && nullable) sel.appendChild(mk('option', { value: '', text: constName === 'TEAM_COLORS' ? 'No color' : 'Same as the game' }));
        else if (requiredBlank) sel.appendChild(mk('option', { value: '', text: 'Choose one' }));
        enumMap(constName).forEach(function (o) { sel.appendChild(mk('option', { value: o[0], text: o[1] })); });
        var rawGet = c.get;
        c.get = function () {
            var v = rawGet();
            if (v === '' && isCore) return nullable ? 'unset' : '';
            return v === '' ? null : v;
        };
        c.set = function (v) { sel.value = v == null ? (isCore && nullable ? 'unset' : '') : v; };
        c.set(value);
        return c;
    }

    function fieldWrap(labelText, ctl, hint, id) {
        var w = mk('div', { class: 'bgl-field' });
        var isGroup = ctl.input && (ctl.input.type === 'radio');
        if (ctl.input && ctl.input.type === 'checkbox' && ctl.el === ctl.input) w.className += ' bgl-field-flag';   // box beside its label
        w.appendChild(mk(isGroup ? 'span' : 'label', isGroup ? { class: 'bgl-label', text: labelText } : { for: id, text: labelText }));
        w.appendChild(ctl.el);
        if (hint) w.appendChild(mk('div', { class: 'bgl-hint', text: hint }));
        w.appendChild(mk('div', { class: 'bgl-err', role: 'alert', hidden: true }));
        return w;
    }

    function setErr(wrap, msg) {
        if (!wrap) return;
        var e = wrap.querySelector('.bgl-err');
        wrap.classList.toggle('bgl-field-error', !!msg);
        var inp = wrap.querySelector('input,select,textarea');
        if (inp) { if (msg) inp.setAttribute('aria-invalid', 'true'); else inp.removeAttribute('aria-invalid'); }
        if (e) { e.textContent = msg || ''; e.hidden = !msg; }
    }

    // ---------------------------------------------------------------- core

    function coreDefault(name, spec) {
        var s = C.specOf(spec);
        if (s.type === 'enum') {
            if (s.nullable) return 'unset';
            return { count_basis: 'total', team_switching: 'none', role_rotation: 'none' }[name] || '';
        }
        if (s.type === 'flag') return 0;
        if (s.type === 'text' || s.type === 'url') return '';
        return null;
    }

    var coreDefaults = {};
    function loadCore() {
        Object.keys(cat.CORE_FIELDS).forEach(function (k) {
            var v = game && game.core && game.core[k] !== undefined ? game.core[k] : coreDefault(k, cat.CORE_FIELDS[k]);
            core[k] = v;
            coreDefaults[k] = coreDefault(k, cat.CORE_FIELDS[k]);
        });
    }

    function hasValue(v) { return v !== null && v !== undefined && v !== '' && v !== 'unset' && v !== 0 && v !== 'none'; }

    function buildCoreField(name) {
        var spec = cat.CORE_FIELDS[name], s = C.specOf(spec), id = 'bgl-f-' + name, ctl;
        function onChange(v) { core[name] = v; afterCoreChange(name); }
        if (s.type === 'enum') {
            ctl = enumControl(s.options, id, s.nullable, true, core[name], onChange, false);
        } else {
            ctl = control(spec, id, core[name], onChange);
        }
        var wrap = fieldWrap(LABELS[name] || name, ctl, name === 'refresh_value' ? null : null, id);
        var kept = mk('p', { class: 'bgl-hint bgl-kept', hidden: true, text: (LABELS[name] || name) + ': hidden by your choice above; value kept.' });
        wrap.setAttribute('data-field', name);
        pathCtl['core.' + name] = wrap;
        coreCtl[name] = { wrap: wrap, kept: kept, set: ctl.set, get: ctl.get };
        return [wrap, kept];
    }

    function refreshVisibility() {
        Object.keys(coreCtl).forEach(function (name) {
            var c = coreCtl[name], vis = C.fieldVisible(name, core, cat);
            c.wrap.hidden = !vis;
            c.kept.hidden = vis || !hasValue(core[name]);
        });
        var rv = coreCtl.refresh_value;
        if (rv) {
            var unit = cat.REFRESH_VALUE_UNITS[core.refresh_trigger];
            var lab = rv.wrap.querySelector('label');
            if (lab) lab.textContent = unit ? 'Refresh every (' + unit + ')' : 'Refresh value';
        }
        var tot = document.getElementById('bgl-derived-total');
        if (tot) {
            var t = C.deriveTotals(core, lists.teams, lists.roles, cat);
            var txt = '';
            if (core.count_basis !== 'total' && (t[0] !== null || t[1] !== null)) {
                txt = 'Counted ' + (core.count_basis === 'per_team' ? 'per team' : 'per role') + ': ' +
                    (t[0] !== null && t[1] !== null && t[0] !== t[1] ? t[0] + ' to ' + t[1] : (t[0] !== null ? t[0] + (t[1] === null ? ' or more' : '') : 'up to ' + t[1])) + ' on the field.';
            }
            tot.textContent = txt;
        }
    }

    function setCore(name, v) {
        core[name] = v;
        if (coreCtl[name]) coreCtl[name].set(v);
    }

    // The page heading follows the title being typed; with no title it says what the page is.
    var headingEl = document.querySelector('.rp-header .bgl-title');
    var headingDefault = headingEl ? headingEl.textContent : '';
    function updateHeading() {
        if (!headingEl) return;
        var t = String(core.title || '').trim();
        headingEl.textContent = t || headingDefault;
    }

    function afterCoreChange(name) {
        if (name === 'title') updateHeading();
        if (name === 'team_structure') onStructureChange();
        if (name === 'lives_mode') {
            if (core.lives_mode === 'single' && core.respawn_trigger === 'unset') setCore('respawn_trigger', 'none');
            if (core.lives_mode === 'single_per_round' && core.respawn_trigger === 'unset') setCore('respawn_trigger', 'next_round');
        }
        if (name === 'win_metric' && core.win_metric === 'points' && (core.win_score_target === null || core.win_score_target === undefined || core.win_score_target === '')) {
            // A capture-the-flag or bell game already says how many it takes: carry that number over.
            var target = C.objectiveTarget(lists.objectives, cat);
            if (target !== null) setCore('win_score_target', target);
        }
        if (name === 'refresh_trigger' && core.refresh_trigger === 'catch_up_losing_team' && core.refresh_scope === 'unset') {
            setCore('refresh_scope', 'losing_team');
        }
        refreshVisibility();
    }

    // Fresh keys for seeded rows so they never collide with keys already used in the document.
    function rekey(seed) {
        var used = allKeys(), map = {};
        function next() { var k = C.newKey(used); used.push(k); return k; }
        seed.teams.forEach(function (t) { var k = next(); map[t.key] = k; t.key = k; });
        seed.roles.forEach(function (r) { r.key = next(); if (r.team_id && map[r.team_id]) r.team_id = map[r.team_id]; });
        return seed;
    }

    function dropDeadRefs() {
        var live = lists.teams.map(teamRef);
        REF_ARR.forEach(function (l) {
            lists[l].forEach(function (r) { if (r.team_id != null && live.indexOf(r.team_id) < 0) r.team_id = null; });
        });
    }

    // Three or more teams: the fewest-teams field starts at 3, but only while it is empty.
    function seedExtras(seed) {
        if (seed.team_count_min && (core.team_count_min === null || core.team_count_min === undefined || core.team_count_min === '')) setCore('team_count_min', seed.team_count_min);
    }

    function onStructureChange() {
        var seed = C.seedTeams(core.team_structure);
        if (seed.teams.length + seed.roles.length === 0) return;
        function apply() {
            seed = rekey(C.seedTeams(core.team_structure));
            seedExtras(seed);
            lists.teams = seed.teams;
            lists.roles = seed.roles;
            dropDeadRefs();
            REF_ARR.forEach(renderList); renderList('teams'); refreshVisibility(); dirty();
        }
        if (lists.teams.length === 0 && lists.roles.length === 0) { apply(); return; }
        if (lists.teams.length === 0) {
            if (seed.teams.length) { seedExtras(seed); lists.teams = rekey(C.seedTeams(core.team_structure)).teams; renderList('teams'); REF_ARR.forEach(renderList); dirty(); }
            return;
        }
        if (!window.orkConfirm) return;
        window.orkConfirm({
            title: 'Replace your teams?',
            body: 'Changing the team structure can replace the teams and roles you have entered with a starting set.',
            confirmLabel: 'Replace', cancelLabel: 'Keep mine', danger: true
        }).then(function (ok) { if (ok) apply(); });
    }

    // -------------------------------------------------------- modes and tags

    function modeRow(key) {
        for (var i = 0; i < lists.modes.length; i++) if (lists.modes[i].mode === key) return lists.modes[i];
        return null;
    }

    function renderModes() {
        modeBox.textContent = '';
        var chips = mk('div', { class: 'bgl-chipbar', role: 'group', 'aria-label': 'Modes' });
        enumMap('MODES').forEach(function (o) {
            var on = !!modeRow(o[0]);
            chips.appendChild(mk('button', { type: 'button', class: 'bgl-chipbtn' + (on ? ' is-on' : ''), 'aria-pressed': on ? 'true' : 'false', text: o[1],
                onclick: function () { toggleMode(o[0]); } }));
        });
        chips.appendChild(mk('button', { type: 'button', class: 'bgl-btn', text: 'All four', onclick: function () {
            cat.MODE_ALL.forEach(function (k) { if (!modeRow(k)) lists.modes.push({ mode: k, fit: 'works', rule_note: '', respawn_seconds: null }); });
            modesChanged();
        } }));
        modeBox.appendChild(chips);
        lists.modes.forEach(function (m, i) {
            var fit = mk('select', { 'aria-label': 'How the game relates to ' + cat.MODES[m.mode], onchange: function () { m.fit = fit.value; dirty(); } });
            enumMap('MODE_FITS').forEach(function (o) { fit.appendChild(mk('option', { value: o[0], text: o[1] })); });
            fit.value = m.fit || 'works';
            var secs = mk('input', { type: 'number', inputmode: 'numeric', min: 0, max: 3600, 'aria-label': 'Respawn count for ' + cat.MODES[m.mode], value: m.respawn_seconds == null ? '' : m.respawn_seconds,
                oninput: function () { m.respawn_seconds = toInt(secs.value); dirty(); } });
            var note = mk('input', { type: 'text', maxlength: 200, 'aria-label': 'Rule note for ' + cat.MODES[m.mode], value: m.rule_note || '',
                oninput: function () { m.rule_note = note.value; dirty(); } });
            var row = mk('div', { class: 'bgl-row' }, [
                mk('strong', { text: cat.MODES[m.mode] }),
                mk('div', { class: 'bgl-pair' }, [
                    mk('div', { class: 'bgl-field' }, [mk('span', { class: 'bgl-label', text: 'This game is' }), fit]),
                    mk('div', { class: 'bgl-field' }, [mk('span', { class: 'bgl-label', text: 'Respawn count in this mode (seconds)' }), secs])
                ]),
                mk('div', { class: 'bgl-field' }, [mk('span', { class: 'bgl-label', text: 'Rule note for this mode' }), note, mk('div', { class: 'bgl-err', role: 'alert', hidden: true })])
            ]);
            pathCtl['modes.' + i + '.mode'] = row;
            pathCtl['modes.' + i] = row;
            modeBox.appendChild(row);
        });
    }

    function toggleMode(key) {
        var r = modeRow(key);
        if (r) lists.modes.splice(lists.modes.indexOf(r), 1);
        else lists.modes.push({ mode: key, fit: 'works', rule_note: '', respawn_seconds: null });
        modesChanged();
    }

    function modesChanged() {
        lists.modes.sort(function (a, b) { return Object.keys(cat.MODES).indexOf(a.mode) - Object.keys(cat.MODES).indexOf(b.mode); });
        var res = C.applyModeDefaults(core, lists.modes, cat);
        var names = Object.keys(res.set);
        // Remember what the defaults set (across ticks) so Undo reverts only what is still untouched.
        if (names.length) {
            undoApplied = undoApplied || {};
            names.forEach(function (f) { undoApplied[f] = res.set[f]; });
        }
        names.forEach(function (f) { setCore(f, res.set[f]); });
        renderModes();
        modeNote.textContent = '';
        if (names.length) {
            modeNote.appendChild(document.createTextNode('Set by your modes: ' + names.map(function (f) { return LABELS[f] || f; }).join(', ') + '. '));
            modeNote.appendChild(mk('button', { type: 'button', class: 'bgl-linkbtn', text: 'Undo', onclick: function () {
                C.undoableFields(core, undoApplied).forEach(function (f) { setCore(f, 'unset'); });
                undoApplied = null; modeNote.textContent = ''; refreshVisibility(); dirty();
            } }));
            if (res.mixed.length) {
                modeNote.appendChild(document.createTextNode(' Allowed in some modes: ' + res.mixed.map(function (f) { return LABELS[f] || f; }).join(', ') + '.'));
            }
        }
        refreshVisibility(); dirty();
    }

    function renderPurposes(box) {
        box.textContent = '';
        enumMap('PURPOSES').forEach(function (o) {
            var cb = mk('input', { type: 'checkbox', checked: lists.purposes.indexOf(o[0]) >= 0, onchange: function () {
                var i = lists.purposes.indexOf(o[0]);
                if (cb.checked && i < 0) lists.purposes.push(o[0]);
                if (!cb.checked && i >= 0) lists.purposes.splice(i, 1);
                dirty();
            } });
            box.appendChild(mk('label', { class: 'bgl-check' }, [cb, ' ' + o[1]]));
        });
    }

    function renderTags(box) {
        box.textContent = '';
        var max = cat.SET_LISTS.tags.max;
        var chips = mk('div', { class: 'bgl-chipbar' });
        lists.tags.forEach(function (t, i) {
            chips.appendChild(mk('span', { class: 'bgl-chip bgl-chip-removable' }, ['#' + t + ' ', mk('button', { type: 'button', class: 'bgl-linkbtn bgl-chip-x', 'aria-label': 'Remove tag ' + t, onclick: function () {
                lists.tags.splice(i, 1); renderTags(box); dirty();
            } }, [mk('i', { class: 'fas fa-times', 'aria-hidden': 'true' })])]));
        });
        var input = mk('input', { type: 'text', maxlength: (cat.LIMITS.tag_chars || 30), 'aria-label': 'Add a tag', placeholder: 'Add a tag, press Enter' });
        var dl = mk('datalist', { id: 'bgl-tag-suggest' });
        input.setAttribute('list', 'bgl-tag-suggest');
        var tagTimer = null;
        input.addEventListener('input', function () {
            clearTimeout(tagTimer);
            tagTimer = setTimeout(function () {
                var prefix = input.value.trim();
                if (prefix.length < 2) { dl.textContent = ''; return; }
                post('tags', { prefix: prefix }).then(function (j) {
                    dl.textContent = '';
                    if (!j || j.status !== 0 || !j.tags) return;
                    j.tags.forEach(function (t) { dl.appendChild(mk('option', { value: t.tag, label: t.tag + ' (' + t.count + ')' })); });
                });
            }, 250);
        });
        function add() {
            var v = input.value.replace(/,/g, ' ').trim().toLowerCase();
            if (!v) return;
            if (lists.tags.indexOf(v) < 0 && lists.tags.length < max) lists.tags.push(v);
            renderTags(box); dirty();
            box.querySelector('input').focus();
        }
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); add(); } });
        box.appendChild(chips);
        box.appendChild(mk('div', { class: 'bgl-field' }, [input, dl, mk('div', { class: 'bgl-hint', text: 'Up to ' + max + ' tags.' }), mk('div', { class: 'bgl-err', role: 'alert', hidden: true })]));
        pathCtl['tags'] = box;
    }

    // ----------------------------------------------------------- child lists

    var listBoxes = {};

    function allKeys() {
        var ks = [];
        Object.keys(cat.CHILD_LISTS).forEach(function (l) { (lists[l] || []).forEach(function (r) { if (r.key) ks.push(r.key); }); });
        return ks;
    }

    function teamRef(t) { return t.id != null ? t.id : t.key; }

    function fillRefOptions(sel, value) {
        sel.textContent = '';
        sel.appendChild(mk('option', { value: '', text: 'Whole game' }));
        lists.teams.forEach(function (t, i) {
            sel.appendChild(mk('option', { value: String(teamRef(t)), text: t.name || ('Team ' + (i + 1)) }));
        });
        sel.value = value == null ? '' : String(value);
        if (sel.value !== (value == null ? '' : String(value))) sel.value = '';
    }

    function refreshRefs() {
        refSelects = refSelects.filter(function (r) { return document.body.contains(r.sel); });
        refSelects.forEach(function (r) { fillRefOptions(r.sel, r.row[r.field]); });
    }

    function rowTitle(list, row, i) {
        var noun = ROW_NOUN[list] || list;
        var name = row.name || row.title || row.label || '';
        if (list === 'objectives' && row.type && cat.OBJECTIVE_TYPES[row.type]) name = row.label || cat.OBJECTIVE_TYPES[row.type].label;
        return (noun.charAt(0).toUpperCase() + noun.slice(1)) + ' ' + (i + 1) + (name ? ': ' + name : '');
    }

    function rowLabel(list, row, i) {
        var name = row.name || row.title || row.label || '';
        if (list === 'objectives' && !name && row.type && cat.OBJECTIVE_TYPES[row.type]) name = cat.OBJECTIVE_TYPES[row.type].label;
        return name || ('row ' + (i + 1));
    }
    function rowKey(row) { return row.id != null ? 'id' + row.id : 'k' + row.key; }

    // The distinct role names, in order.
    function roleNames() {
        var seen = {}, out = [];
        lists.roles.forEach(function (r) {
            var n = String(r.name == null ? '' : r.name).trim();
            if (n !== '' && !seen[n.toLowerCase()]) { seen[n.toLowerCase()] = true; out.push(n); }
        });
        return out;
    }
    function fillVipOptions(sel, value) {
        var names = roleNames(), v = value == null ? '' : String(value);
        sel.textContent = '';
        sel.appendChild(mk('option', { value: '', text: 'Choose a role' }));
        names.forEach(function (n) { sel.appendChild(mk('option', { value: n, text: n })); });
        if (v !== '' && names.indexOf(v) < 0) sel.appendChild(mk('option', { value: v, text: v + ' (not a role)' }));
        sel.value = v;
    }
    // After the roles change: refill the VIP selects, or redraw the objectives when roles appear or all go (select versus text).
    function refreshVip() {
        var has = roleNames().length > 0;
        if (vipHadRoles !== null && vipHadRoles !== has && lists.objectives.some(function (o) { return o.type === 'vip_assassination'; })) {
            vipHadRoles = has;
            renderList('objectives');
            return;
        }
        vipHadRoles = has;
        vipSelects = vipSelects.filter(function (v) { return document.body.contains(v.sel); });
        vipSelects.forEach(function (v) { fillVipOptions(v.sel, v.row.params.vip_role); });
    }

    function paramControl(row, key, def, idBase) {
        var id = idBase + '-' + key;
        if (row.type === 'vip_assassination' && key === 'vip_role' && roleNames().length > 0) {
            // The VIP is one of the game's roles: pick it, so renaming a role cannot leave the objective naming a ghost.
            var vc = control(['enum', 'X', true], id, undefined, function (v) { setParam(row, key, v, def); });
            fillVipOptions(vc.input, row.params[key]);
            var vg = vc.get;
            vc.get = function () { var v = vg(); return v === '' ? null : v; };
            vc.set = function (v) { vc.input.value = v == null ? '' : v; };
            vipSelects.push({ sel: vc.input, row: row });
            return fieldWrap(def.label, vc, null, id);
        }
        var spec = def.type === 'int' ? ['int', def.min, def.max] : def.type === 'text' ? ['text', def.max || 120] : null;
        var ctl;
        function onChange(v) { setParam(row, key, v, def); }
        if (def.type === 'bool') {
            ctl = control(['bool'], id, row.params[key], onChange);
        } else if (def.type === 'enum') {
            ctl = control(['enum', 'X', true], id, undefined, onChange);
            ctl.input.appendChild(mk('option', { value: '', text: 'Not stated' }));
            Object.keys(def.options).forEach(function (k) { ctl.input.appendChild(mk('option', { value: k, text: def.options[k] })); });
            var g0 = ctl.get;
            ctl.get = function () { var v = g0(); return v === '' ? null : v; };
            ctl.set(row.params[key] == null ? '' : row.params[key]);
        } else {
            ctl = control(spec, id, row.params[key], onChange);
        }
        return fieldWrap(def.label, ctl, null, id);
    }

    function setParam(row, key, v, def) {
        // null, not a missing key: the server fills a missing key with the catalogue's default, so "Not stated" would come back as an answer.
        row.params[key] = v === '' || v === undefined ? null : v;
    }

    function renderParams(box, row, i) {
        box.textContent = '';
        var def = cat.OBJECTIVE_TYPES[row.type];
        if (!def) return;
        Object.keys(def.params || {}).forEach(function (k) {
            var wrap = paramControl(row, k, def.params[k], 'bgl-o' + i);
            pathCtl['objectives.' + i + '.params.' + k] = wrap;
            box.appendChild(wrap);
        });
        pathCtl['objectives.' + i + '.params'] = box;
    }

    function rowField(list, row, i, name, spec, container) {
        var s = C.specOf(spec), id = 'bgl-' + list + i + '-' + name, ctl, wrap;
        function onChange(v) {
            if (list === 'objectives' && name === 'type') return; // onTypeChange owns it (it needs the old value)
            row[name] = v;
            if (list === 'teams' && name === 'name') refreshRefs();
            if (list === 'roles' && name === 'name') refreshVip();
            if (list === 'teams' && (name === 'size_mode')) { updateTeamSize(row, i); }
            if (list === 'restrictions' && name === 'kind') { renderList('restrictions'); }
            refreshVisibility();
        }
        if (s.type === 'enum') {
            var nullable = s.nullable;
            var isType = name === 'type';
            ctl = enumControl(s.options, id, nullable, false, row[name], onChange, !nullable);
            if (isType) {
                ctl.input.addEventListener('change', function () { onTypeChange(row, i, ctl.input.value); });
            }
        } else if (s.type === 'ref') {
            var sel = mk('select', { id: id });
            fillRefOptions(sel, row[name]);
            sel.addEventListener('change', function () {
                var v = sel.value;
                row[name] = v === '' ? null : (/^\d+$/.test(v) ? parseInt(v, 10) : v);
                dirty();
            });
            refSelects.push({ sel: sel, list: list, row: row, field: name });
            ctl = { el: sel, input: sel };
        } else if (s.type === 'class') {
            var cs = mk('select', { id: id });
            cs.appendChild(mk('option', { value: '', text: 'Choose a class' }));
            (cfg.classes || []).forEach(function (c) { cs.appendChild(mk('option', { value: String(c.id), text: c.name })); });
            cs.value = row[name] == null ? '' : String(row[name]);
            cs.addEventListener('change', function () { row[name] = cs.value === '' ? null : parseInt(cs.value, 10); dirty(); });
            ctl = { el: cs, input: cs };
        } else if (s.type === 'player' || s.type === 'park' || s.type === 'kingdom') {
            ctl = control(['int', 1, 999999999], id, row[name], function (v) { row[name] = v; });
        } else {
            ctl = control(spec, id, row[name], onChange);
        }
        wrap = fieldWrap(FIELD_LABELS[name] || name, ctl, null, id);
        pathCtl[list + '.' + i + '.' + name] = wrap;
        wrap.setAttribute('data-field', name);
        container.appendChild(wrap);
        return wrap;
    }

    function updateTeamSize(row, i) {
        var card = listBoxes.teams && listBoxes.teams.querySelectorAll('.bgl-row')[i];
        if (!card) return;
        [['size_min', 'fixed'], ['size_max', 'fixed'], ['size_ratio', 'ratio']].forEach(function (p) {
            var w = card.querySelector('[data-field="' + p[0] + '"]');
            if (w) w.hidden = row.size_mode !== p[1];
        });
    }

    function onTypeChange(row, i, newType) {
        var old = row.type;
        row.type = newType || '';
        var res = C.retypeParams(old, newType, row.params, cat);
        var prev = row.params;
        var seeded = C.defaultParams(newType, cat);
        row.params = {};
        Object.keys(seeded).forEach(function (k) { row.params[k] = seeded[k]; });
        Object.keys(res.params).forEach(function (k) { row.params[k] = res.params[k]; });
        var card = listBoxes.objectives.querySelectorAll('.bgl-row')[i];
        var pbox = card.querySelector('.bgl-params-box');
        var note = card.querySelector('.bgl-retype');
        renderParams(pbox, row, i);
        note.textContent = '';
        if (res.cleared > 0) {
            note.appendChild(document.createTextNode('This clears ' + res.cleared + (res.cleared === 1 ? ' field. ' : ' fields. ')));
            note.appendChild(mk('button', { type: 'button', class: 'bgl-linkbtn', text: 'Undo', onclick: function () {
                row.type = old; row.params = prev; renderList('objectives'); dirty();
            } }));
        }
        card.querySelector('.bgl-row-title').textContent = rowTitle('objectives', row, i);
        dirty();
    }

    function renderRow(list, row, i) {
        var def = cat.CHILD_LISTS[list];
        var card = mk('div', { class: 'bgl-row', 'data-list': list });
        var title = mk('strong', { class: 'bgl-row-title', text: rowTitle(list, row, i) });
        card.appendChild(title);
        pathCtl[list + '.' + i] = card;
        var fields = Object.keys(def.fields);
        var override = OVERRIDES[list] || [];
        var grid = mk('div', { class: 'bgl-pair' });
        var rest = mk('div', { class: 'bgl-override', hidden: true });
        var hasOverride = override.some(function (f) { return row[f] != null && row[f] !== ''; });
        fields.forEach(function (name) {
            if (name === 'params') return;
            if (list === 'restrictions') {
                if (name === 'class_id' && row.kind !== 'class') return;
                if (name === 'subject' && row.kind === 'class') return;
            }
            if (list === 'credits' && ['mundane_id', 'kingdom_id', 'park_id'].indexOf(name) >= 0) return;
            rowField(list, row, i, name, def.fields[name], override.indexOf(name) >= 0 ? rest : grid);
        });
        card.appendChild(grid);
        if (override.length) {
            var tg = mk('input', { type: 'checkbox', checked: hasOverride, onchange: function () {
                rest.hidden = !tg.checked;
                if (!tg.checked) { override.forEach(function (f) { row[f] = null; }); renderList(list); dirty(); }
            } });
            rest.hidden = !hasOverride;
            card.appendChild(mk('label', { class: 'bgl-check' }, [tg, ' Different lives and respawn for this ' + ROW_NOUN[list]]));
            card.appendChild(rest);
        }
        if (list === 'objectives') {
            card.appendChild(mk('div', { class: 'bgl-hint bgl-retype', role: 'status' }));
            var pbox = mk('div', { class: 'bgl-params-box' });
            card.appendChild(pbox);
            renderParams(pbox, row, i);
        }
        if (list === 'teams') updateTeamSizeLater(row, i, card);
        // Each button names its row ("Move up: Team 3") and carries the row's key so focus can come back to it after a redraw.
        var label = rowLabel(list, row, i), rk = rowKey(row);
        card.setAttribute('data-row-key', rk);
        var acts = mk('div', { class: 'bgl-row-actions' }, [
            mk('button', { type: 'button', class: 'bgl-btn', text: 'Move up', 'aria-label': 'Move up: ' + label, 'data-row-key': rk, 'data-act': 'up', disabled: i === 0, onclick: function () { moveRow(list, i, -1); } }),
            mk('button', { type: 'button', class: 'bgl-btn', text: 'Move down', 'aria-label': 'Move down: ' + label, 'data-row-key': rk, 'data-act': 'down', disabled: i === lists[list].length - 1, onclick: function () { moveRow(list, i, 1); } }),
            mk('button', { type: 'button', class: 'bgl-btn bgl-btn-danger', text: 'Remove', 'aria-label': 'Remove ' + label, 'data-row-key': rk, 'data-act': 'remove', onclick: function () { removeRow(list, i); } })
        ]);
        card.appendChild(acts);
        return card;
    }

    function updateTeamSizeLater(row, i, card) {
        [['size_min', 'fixed'], ['size_max', 'fixed'], ['size_ratio', 'ratio']].forEach(function (p) {
            var w = card.querySelector('[data-field="' + p[0] + '"]');
            if (w) w.hidden = row.size_mode !== p[1];
        });
    }

    function newRow(list) {
        var def = cat.CHILD_LISTS[list], row = { key: C.newKey(allKeys()) };
        Object.keys(def.fields).forEach(function (name) {
            var spec = def.fields[name], s = C.specOf(spec);
            if (s.type === 'params') { row[name] = {}; return; }
            if (s.type === 'enum') {
                var d = { 'teams.side': 'team', 'teams.size_mode': 'even', 'roles.filled_by': 'player', 'roles.count_mode': 'per_team',
                    'objectives.role': 'win', 'props.quantity_per': 'game', 'staff.quantity': null }[list + '.' + name];
                row[name] = d !== undefined ? d : (s.required ? '' : null);
            } else if (s.type === 'flag') {
                row[name] = s.default === 1 ? 1 : 0;
            } else if (s.type === 'text' || s.type === 'md') {
                row[name] = '';
            } else {
                row[name] = s.default !== undefined ? s.default : null;
            }
        });
        if (list === 'staff') row.quantity = 1;
        if (list === 'teams') { row.name = 'Team ' + (lists.teams.length + 1); }
        return row;
    }

    function renderList(list) {
        var box = listBoxes[list];
        if (!box) return;
        // Forget stale controls for this list before drawing it again.
        Object.keys(pathCtl).forEach(function (p) { if (p === list || p.indexOf(list + '.') === 0) delete pathCtl[p]; });
        refSelects = refSelects.filter(function (r) { return r.list !== list; });
        var holder = box.querySelector('.bgl-rows-holder');
        holder.textContent = '';
        lists[list].forEach(function (row, i) { holder.appendChild(renderRow(list, row, i)); });
        var max = cat.CHILD_LISTS[list].max;
        var add = box.querySelector('.bgl-add');
        add.disabled = lists[list].length >= max;
        add.textContent = 'Add ' + (lists[list].length ? 'another ' : 'a ') + ROW_NOUN[list];
        box.querySelector('.bgl-count').textContent = lists[list].length + ' of ' + max;
        if (list === 'teams') refreshRefs();
        if (list === 'roles') refreshVip();
        refreshVisibility();
    }

    // Put focus on a row's button (or its partner when that one is now disabled) after the list was redrawn.
    function focusRowButton(list, key, act) {
        var box = listBoxes[list];
        if (!box) return;
        var order = act === 'up' ? ['up', 'down', 'remove'] : act === 'down' ? ['down', 'up', 'remove'] : ['remove'];
        for (var n = 0; n < order.length; n++) {
            var btn = box.querySelector('button[data-row-key="' + key + '"][data-act="' + order[n] + '"]');
            if (btn && !btn.disabled) { btn.focus(); return; }
        }
    }

    function moveRow(list, i, d) {
        var a = lists[list], j = i + d;
        if (j < 0 || j >= a.length) return;
        var row = a[i], t = a[j]; a[j] = row; a[i] = t;
        renderList(list); dirty();
        focusRowButton(list, rowKey(row), d < 0 ? 'up' : 'down');
        setStatus(rowLabel(list, row, j) + ' moved to position ' + (j + 1) + ' of ' + a.length + '.');
    }

    function removeRow(list, i) {
        var removed = lists[list].splice(i, 1)[0];
        var label = rowLabel(list, removed, i), cleared = [], ref = null;
        if (list === 'teams') {
            ref = teamRef(removed);
            REF_ARR.forEach(function (l) { lists[l].forEach(function (r) { if (r.team_id === ref) { r.team_id = null; cleared.push({ list: l, row: r }); } }); renderList(l); });
        }
        renderList(list); dirty();
        undoBuf = { list: list, index: i, row: removed, label: label, ref: ref, cleared: cleared };
        // Focus the row that moved up into this place, else the one before it, else the Add button.
        var rows = lists[list], next = rows[i] || rows[i - 1];
        if (next) focusRowButton(list, rowKey(next), 'remove');
        else { var add = listBoxes[list] && listBoxes[list].querySelector('.bgl-add'); if (add) add.focus(); }
        var msg = 'Removed ' + label + '.';
        if (cleared.length) {
            var counts = {}, total = 0;
            cleared.forEach(function (c) { counts[c.list] = (counts[c.list] || 0) + 1; total++; });
            var parts = Object.keys(counts).map(function (l) { return counts[l] + ' ' + (counts[l] === 1 ? ROW_NOUN[l] : ROW_NOUN[l] + 's'); });
            msg += ' ' + parts.join(' and ') + ' no longer name' + (total === 1 ? 's' : '') + ' a team.';
        }
        setStatusUndo(msg, 'Undo', undoRemove);
    }

    // Put the last removed row back where it was, with the team links its removal cleared.
    function undoRemove() {
        var u = undoBuf;
        if (!u) return;
        var arr = lists[u.list];
        if (arr.length >= cat.CHILD_LISTS[u.list].max) { setStatus('There is no room to put it back. Remove another row first.', true); return; }
        undoBuf = null;
        arr.splice(Math.min(u.index, arr.length), 0, u.row);
        u.cleared.forEach(function (c) { c.row.team_id = u.ref; });
        if (u.list === 'teams') REF_ARR.forEach(renderList);
        renderList(u.list); dirty();
        focusRowButton(u.list, rowKey(u.row), 'remove');
        setStatus('Put back ' + u.label + '.');
    }
    var REF_ARR = Object.keys(REF_LISTS);

    function buildListSection(list) {
        var box = mk('div', { class: 'bgl-list', 'data-list': list });
        box.appendChild(mk('h3', { text: LIST_TITLES[list] }));
        box.appendChild(mk('span', { class: 'bgl-hint bgl-count' }));
        box.appendChild(mk('div', { class: 'bgl-rows-holder' }));
        box.appendChild(mk('button', { type: 'button', class: 'bgl-btn bgl-add', onclick: function () {
            lists[list].push(newRow(list));
            if (list === 'teams') REF_ARR.forEach(renderList);
            renderList(list); dirty();
            // Land on the new row's first field, and say so.
            var holder = box.querySelector('.bgl-rows-holder'), card = holder && holder.lastElementChild;
            var first = card && card.querySelector('input,select,textarea');
            if (first) first.focus();
            setStatus('Added ' + rowTitle(list, lists[list][lists[list].length - 1], lists[list].length - 1) + '.');
        } }));
        listBoxes[list] = box;
        return box;
    }

    // --------------------------------------------------------------- summary

    function scheduleSummary() {
        clearTimeout(summaryTimer);
        summaryTimer = setTimeout(updateSummary, 150);
        scheduleDraft();
    }

    function updateSummary() {
        var t = C.deriveTotals(core, lists.teams, lists.roles, cat);
        var c = {};
        Object.keys(core).forEach(function (k) { c[k] = core[k]; });
        c.total_min = t[0]; c.total_max = t[1];
        var line = C.summaryLine(c, lists.modes, lists.teams, lists.objectives, cat);
        updateHeading();
        strip.textContent = line || '';
        strip.hidden = !line;
        refreshVisibility();
        var doc = buildDoc();
        refreshSectionStatus(doc);
        refreshChecklist(doc);
    }

    // ------------------------------------------------------- share checklist

    // "Before you share": what the game still needs, contradictions that block a save, and the softer "worth a look" notes.
    function buildChecklist() {
        var det = mk('details', { class: 'bgl-checklist', id: 'bgl-checklist' });
        checklistSummary = mk('summary', { class: 'bgl-checklist-summary' });
        checklistBody = mk('div', { class: 'bgl-checklist-body' });
        det.appendChild(checklistSummary);
        det.appendChild(checklistBody);
        strip.parentNode.insertBefore(det, strip.nextSibling);
    }

    function checklistGroup(title, items) {
        if (!items.length) return null;
        var ul = mk('ul', { class: 'bgl-checklist-list' });
        items.forEach(function (it) {
            var sec = C.sectionOfField(it.field), li = mk('li');
            var text = (C.fieldLabel(it.field) ? C.fieldLabel(it.field) + ': ' : '') + it.message;
            if (sec) {
                li.appendChild(mk('a', { href: '#bgl-sec-' + sec, text: text, onclick: function (e) { e.preventDefault(); goToField(it.field, sec); } }));
            } else {
                li.textContent = text;
            }
            ul.appendChild(li);
        });
        return mk('div', { class: 'bgl-checklist-group' }, [mk('h3', { text: title }), ul]);
    }

    function goToField(path, sec) {
        setSectionOpen(sec, true);
        var t = findTarget(path), el = t && t.el;
        var target = el && !el.closest('[hidden]') ? el : sectionEls[sec];
        if (target && target.scrollIntoView) target.scrollIntoView({ block: 'center' });
        var inp = el && el.querySelector ? el.querySelector('input,select,textarea') : null;
        if (inp && !inp.closest('[hidden]')) inp.focus();
    }

    function refreshChecklist(doc) {
        if (!checklistBody) return;
        var probs = C.shareProblems(doc);
        var errMap = C.consistencyErrors(doc.core, doc.modes);
        var errs = Object.keys(errMap).map(function (k) { return { field: k, message: errMap[k] }; });
        var warns = C.consistencyWarnings(doc, cat);
        var bits = [];
        if (probs.length) bits.push(probs.length + ' to add before sharing');
        if (errs.length) bits.push(errs.length + ' to fix before saving');
        if (warns.length) bits.push(warns.length + ' worth a look');
        checklistSummary.textContent = bits.length ? 'Before you share: ' + bits.join(', ') : 'Before you share: nothing missing';
        checklistBody.textContent = '';
        [checklistGroup('To add before sharing', probs), checklistGroup('To fix before saving', errs), checklistGroup('Worth a look', warns)].forEach(function (g) {
            if (g) checklistBody.appendChild(g);
        });
        if (!bits.length) checklistBody.appendChild(mk('p', { class: 'bgl-hint', text: 'Everything a shared game needs is filled in.' }));
    }

    // ------------------------------------------------------------- sections

    function isSectionOpen(id) { var t = sectionEls[id] && sectionEls[id].querySelector('.bgl-sec-toggle'); return !!t && t.getAttribute('aria-expanded') === 'true'; }
    function setSectionOpen(id, open) {
        var s = sectionEls[id];
        if (!s) return;
        s.querySelector('.bgl-sec-toggle').setAttribute('aria-expanded', open ? 'true' : 'false');
        s.querySelector('.bgl-sec-body').hidden = !open;
        s.classList.toggle('is-open', open);
        syncToggleAll();
    }
    function syncToggleAll() {
        var b = document.getElementById('bgl-toggle-all');
        if (!b) return;
        var ids = Object.keys(sectionEls), all = ids.length > 0 && ids.every(isSectionOpen);
        b.textContent = all ? 'Collapse all' : 'Expand all';
        b.setAttribute('aria-pressed', all ? 'true' : 'false');
    }
    // How much of a section is filled in: shown on its heading and in the side list so a closed section still says what it holds.
    function sectionCount(sec) {
        var n = 0;
        // A value counts once it differs from what the form starts with (a new game already carries catalogue defaults).
        sec.fields.forEach(function (f) { if (hasValue(core[f]) && core[f] !== coreDefaults[f] && !(coreCtl[f] && coreCtl[f].wrap.hidden)) n++; });
        sec.lists.forEach(function (l) { var a = lists[l]; if (Array.isArray(a)) n += a.length; });
        return n;
    }
    function refreshSectionStatus(doc) {
        var needed = C.sectionsNeeded(doc);
        C.FORM_SECTIONS.forEach(function (sec) {
            var n = sectionCount(sec), s = sectionEls[sec.id];
            if (!s) return;
            var st = s.querySelector('.bgl-sec-status');
            var need = needed.indexOf(sec.id) >= 0;
            st.textContent = need ? 'Needed to share' : (n ? n + ' filled in' : (sec.id === 'basics' ? '' : 'Optional'));
            st.classList.toggle('is-needed', need);
            st.classList.toggle('has-count', !need && n > 0);
            var link = document.querySelector('.bgl-sections a[href="#bgl-sec-' + sec.id + '"] .bgl-nav-count');
            if (link) { link.textContent = n ? String(n) : ''; link.hidden = !n; }
        });
    }

    // ------------------------------------------------------------------ build

    function buildForm() {
        loadCore();
        lists.modes = game ? game.modes.map(function (m) { return { mode: m.mode, fit: m.fit, rule_note: m.rule_note || '', respawn_seconds: m.respawn_seconds }; }) : [];
        lists.purposes = game ? game.purposes.slice() : [];
        lists.tags = game ? game.tags.slice() : [];
        Object.keys(cat.CHILD_LISTS).forEach(function (l) {
            lists[l] = game && game[l] ? game[l].map(function (r) {
                var o = {};
                Object.keys(r).forEach(function (k) { o[k] = r[k]; });
                if (Array.isArray(o.params)) o.params = {};
                return o;
            }) : [];
        });
        if (!game) {
            lists.credits.push({ key: C.newKey(allKeys()), role: 'original_author', person_name: cfg.persona || '', person_title: '', group_text: '', mundane_id: cfg.uid || null, kingdom_id: null, park_id: null });
        }

        C.FORM_SECTIONS.forEach(function (sec) {
            // Each section is a card whose heading opens and closes it; only Basics starts open, so the form is not one 10,000px scroll.
            var bodyId = 'bgl-secbody-' + sec.id;
            var status = mk('span', { class: 'bgl-sec-status' });
            var toggle = mk('button', { type: 'button', class: 'bgl-sec-toggle', 'aria-expanded': 'false', 'aria-controls': bodyId, onclick: function () { setSectionOpen(sec.id, !isSectionOpen(sec.id)); } },
                [mk('span', { class: 'bgl-sec-title', text: sec.title }), status, mk('i', { class: 'fas fa-chevron-down bgl-sec-chev', 'aria-hidden': 'true' })]);
            var wrapEl = mk('section', { class: 'bgl-form-section', id: 'bgl-sec-' + sec.id }, [mk('h2', {}, [toggle])]);
            var el = mk('div', { class: 'bgl-sec-body', id: bodyId, hidden: true });
            wrapEl.appendChild(el);
            sectionEls[sec.id] = wrapEl;
            sec.fields.forEach(function (name) {
                buildCoreField(name).forEach(function (n) { el.appendChild(n); });
            });
            if (sec.id === 'players') el.appendChild(mk('p', { class: 'bgl-hint', id: 'bgl-derived-total' }));
            sec.lists.forEach(function (l) {
                if (l === 'modes') {
                    var mb = mk('div', { class: 'bgl-field' }, [mk('span', { class: 'bgl-label', text: 'Modes this game suits' })]);
                    modeBox = mk('div'); modeNote = mk('p', { class: 'bgl-hint', role: 'status' });
                    mb.appendChild(modeBox); mb.appendChild(modeNote);
                    el.appendChild(mb);
                } else if (l === 'purposes') {
                    var pb = mk('div', { class: 'bgl-field' }, [mk('span', { class: 'bgl-label', text: 'What it is good for' })]);
                    var pc = mk('div', { class: 'bgl-checks' }); purposeBox = pc; pb.appendChild(pc);
                    el.appendChild(pb); renderPurposes(pc);
                } else if (l === 'tags') {
                    var tb = mk('div', { class: 'bgl-field' }, [mk('span', { class: 'bgl-label', text: 'Tags' })]);
                    var tc = mk('div'); tagBox = tc; tb.appendChild(tc); el.appendChild(tb); renderTags(tc);
                } else {
                    el.appendChild(buildListSection(l));
                }
            });
            body.appendChild(wrapEl);
        });
        setSectionOpen('basics', true);
        buildChecklist();
        renderModes();
        Object.keys(cat.CHILD_LISTS).forEach(renderList);
        // Show the saved modes without re-applying defaults to a loaded game.
        refreshVisibility();
        updateSummary();
        state.dirty = false;
    }

    // ------------------------------------------------------------ drafts

    // The form keeps a copy of its document on this device, so a stale save, an expired session or a tab the phone discarded loses nothing.
    function writeDraft() {
        var st = store();
        if (st) C.draftWrite(st, state.id, JSON.stringify(buildDoc()), Date.now());
    }
    function scheduleDraft() {
        clearTimeout(draftTimer);
        draftTimer = setTimeout(function () { if (state.dirty && !state.saving) writeDraft(); }, 1200);
    }
    function clearDrafts() {
        clearTimeout(draftTimer);
        var st = store();
        if (!st) return;
        C.draftClear(st, null);
        C.draftClear(st, state.id);
    }

    // Load a saved document back into the form (the lists, then every control).
    function applyDoc(doc) {
        doc = doc || {};
        var c = doc.core || {};
        Object.keys(cat.CORE_FIELDS).forEach(function (k) { if (Object.prototype.hasOwnProperty.call(c, k)) setCore(k, c[k]); });
        lists.modes = (doc.modes || []).map(function (m) { return { mode: m.mode, fit: m.fit, rule_note: m.rule_note || '', respawn_seconds: m.respawn_seconds == null ? null : m.respawn_seconds }; });
        lists.purposes = (doc.purposes || []).slice();
        lists.tags = (doc.tags || []).slice();
        Object.keys(cat.CHILD_LISTS).forEach(function (l) {
            lists[l] = (doc[l] || []).map(function (r) {
                var o = {};
                Object.keys(r).forEach(function (k) { o[k] = r[k]; });
                if (!o.params || Array.isArray(o.params)) o.params = {};
                return o;
            });
        });
        renderModes();
        if (purposeBox) renderPurposes(purposeBox);
        if (tagBox) renderTags(tagBox);
        Object.keys(cat.CHILD_LISTS).forEach(renderList);
        refreshVisibility();
        updateSummary();
        dirty();
    }

    function offerDraft() {
        var st = store();
        if (!st) return;
        var draft = C.draftRead(st, state.id);
        var offered = C.draftOffer(draft, JSON.stringify(buildDoc()));
        if (!offered) { if (draft) C.draftClear(st, state.id); return; }
        var when = offered.t ? new Date(offered.t).toLocaleString() : 'an earlier visit';
        var banner = mk('div', { class: 'bgl-draft-banner', id: 'bgl-draft-banner', role: 'status' }, [
            mk('span', { text: 'You have unsaved changes from ' + when + '. ' }),
            mk('button', { type: 'button', class: 'bgl-btn bgl-btn-primary', text: 'Restore them', onclick: function () {
                var doc = null;
                try { doc = JSON.parse(offered.doc); } catch (e) { doc = null; }
                if (!doc) { setStatus('That draft could not be read.', true); C.draftClear(st, state.id); banner.remove(); return; }
                applyDoc(doc);
                banner.remove();
                setStatus('Your unsaved changes are back. Save to keep them.');
            } }),
            mk('button', { type: 'button', class: 'bgl-btn', text: 'Discard', onclick: function () { C.draftClear(st, state.id); banner.remove(); } })
        ]);
        strip.parentNode.insertBefore(banner, strip);
    }

    // ----------------------------------------------------------------- saving

    function post(action, data) {
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch(cfg.uir + 'BattleGameAjax/' + action, {
            method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' }
        }).then(function (r) { return r.json(); }).catch(function () { return { status: 1, error: 'Network problem. Try again.' }; });
    }

    function rowOut(list, row) {
        var def = cat.CHILD_LISTS[list], out = {};
        if (row.id != null) out.id = row.id; else out.key = row.key;
        Object.keys(def.fields).forEach(function (name) {
            var v = row[name];
            if (name === 'params') { out.params = row.params || {}; return; }
            out[name] = v === undefined ? null : v;
        });
        return out;
    }

    function buildDoc() {
        var c = {};
        Object.keys(cat.CORE_FIELDS).forEach(function (k) { c[k] = core[k]; });
        var doc = { core: c, modes: lists.modes.map(function (m) { return { mode: m.mode, fit: m.fit, rule_note: m.rule_note || '', respawn_seconds: m.respawn_seconds }; }),
            purposes: lists.purposes.slice(), tags: lists.tags.slice() };
        Object.keys(cat.CHILD_LISTS).forEach(function (l) { doc[l] = lists[l].map(function (r) { return rowOut(l, r); }); });
        return doc;
    }

    function clearErrors() {
        document.querySelectorAll('.bgl-err').forEach(function (e) { e.textContent = ''; e.hidden = true; });
        document.querySelectorAll('.bgl-field-error').forEach(function (w) { w.classList.remove('bgl-field-error'); });
        document.querySelectorAll('[aria-invalid]').forEach(function (i) { i.removeAttribute('aria-invalid'); });
    }

    function findTarget(path) {
        var p = path;
        while (p) {
            if (pathCtl[p]) return { el: pathCtl[p], exact: p === path };
            var i = p.lastIndexOf('.');
            p = i < 0 ? '' : p.slice(0, i);
        }
        return null;
    }

    // Put a message on the control for an error path; false when there is no place for it.
    function placeError(t, msg) {
        if (!t.exact) return false;
        if (t.el.classList.contains('bgl-field')) { setErr(t.el, msg); return true; }
        var e = t.el.querySelector('.bgl-err');
        if (!e) return false;
        e.textContent = msg; e.hidden = false;
        return true;
    }

    function showErrors(errors) {
        clearErrors();
        var first = null, unplaced = [];
        // A control can be hidden by a choice above it (its value is kept): say so in the status line
        // and un-hide its "kept" note instead of pointing at nothing.
        var parts = C.partitionErrors(errors, function (path) {
            var t = findTarget(path);
            return !!(t && t.el.closest('[hidden]'));
        });
        parts.hidden.forEach(function (path) {
            var field = path.replace(/^core\./, '');
            unplaced.push((LABELS[field] || field) + ': ' + errors[path]);
            if (coreCtl[field]) coreCtl[field].kept.hidden = false;
        });
        parts.visible.forEach(function (path) {
            var t = findTarget(path);
            if (!t) { unplaced.push(errors[path]); return; }
            if (!placeError(t, errors[path])) unplaced.push(errors[path]);
            if (!first) first = t.el;
        });
        Object.keys(errors).forEach(function (path) { var sid = C.sectionOfField(path); if (sid) setSectionOpen(sid, true); });
        document.querySelectorAll('.bgl-field-error').forEach(function (w) { var s = w.closest('.bgl-form-section'); if (s) setSectionOpen(s.id.replace('bgl-sec-', ''), true); });
        if (first) {
            var sec = first.closest('.bgl-form-section');
            if (sec) sec.scrollIntoView({ block: 'start' });
            var inp = first.querySelector('input,select,textarea');
            if (inp) inp.focus();
        }
        setStatus('Please fix the highlighted fields.' + (unplaced.length ? ' ' + unplaced.join(' ') : ''), true);
    }

    function adoptIds(ids) {
        if (!ids) return;
        var map = {};
        Object.keys(ids).forEach(function (l) { map[l] = ids[l] || {}; });
        var teamIds = map.teams || {};
        Object.keys(cat.CHILD_LISTS).forEach(function (l) {
            lists[l].forEach(function (r) {
                if (r.key && map[l] && map[l][r.key] != null) { r.id = map[l][r.key]; delete r.key; }
            });
        });
        REF_ARR.forEach(function (l) {
            lists[l].forEach(function (r) {
                if (typeof r.team_id === 'string' && teamIds[r.team_id] != null) r.team_id = teamIds[r.team_id];
            });
        });
    }

    // Once the game exists: offer to share it, and let the way out lead back to it.
    function syncSaveLinks() {
        if (state.id == null) return;
        var share = document.getElementById('bgl-view-share'), cancel = document.getElementById('bgl-cancel');
        var href = cfg.uir + 'BattleGame/game/' + state.id;
        if (share) { share.href = href + '#bgl-share'; share.hidden = false; }
        if (cancel) { cancel.href = href; cancel.textContent = 'Close'; }
    }

    function save(retried) {
        if (state.saving) return;
        state.saving = true; saveBtn.disabled = true;
        setStatus('Saving...');
        var isNew = state.id == null;
        var data = { game: JSON.stringify(buildDoc()) };
        if (!isNew) { data.id = state.id; data.rev = state.rev; }
        else { var ow = C.parseOwnerKey(ownerKey); data.owner_type = ow.type; data.owner_id = ow.id; }
        var seq = edits.mark();
        post(isNew ? 'create' : 'update', data).then(function (r) {
            state.saving = false; saveBtn.disabled = false;
            var outcome = C.saveOutcome(r);
            if (outcome === 'saved') {
                clearErrors();
                if (isNew) { state.id = r.id; }
                state.rev = r.rev;
                syncSaveLinks();
                undoBuf = null;          // a removed row's id may be gone from the server now: Undo would post a row it no longer has
                adoptIds(r.ids);
                try { document.dispatchEvent(new CustomEvent('bgl:saved', { detail: r })); } catch (e) { /* old browsers: the map notes just do not appear */ }
                Object.keys(cat.CHILD_LISTS).forEach(renderList);
                // Edits made while the request was in flight were not sent: stay dirty for them.
                state.dirty = !edits.settled(seq);
                clearDrafts();
                setStatus(state.dirty ? 'Saved (you have newer changes)' : 'Saved');
                if (isNew && window.history && history.replaceState) history.replaceState(null, '', cfg.uir + 'BattleGame/edit/' + state.id);
                if (isNew) syncWithServer(seq);
                return;
            }
            if (outcome === 'stale') {
                setStatus('');
                writeDraft();
                staleDialog(r.error || 'This game was changed somewhere else.');
                return;
            }
            if (outcome === 'csrf') {
                // A signed-in user's refusal carries a fresh token: use it and send the save once more.
                var token = C.csrfToken(r);
                if (token && !retried) { cfg.csrf = token; save(true); return; }
                setStatus('');
                writeDraft();
                reloadAfter({ title: 'Session expired', body: 'Your session expired. Your changes are kept on this device as a draft. Reload the page, sign in again if asked, then choose Restore.' });
                return;
            }
            if (outcome === 'errors') { showErrors(r.errors); return; }
            setStatus(r.error || 'Could not save.', true);
        });
    }

    // Someone saved the game since this form loaded: reload and offer this form's edits back as a draft, or stay and keep working.
    function staleDialog(body) {
        function go() { state.dirty = false; location.reload(); }
        if (!window.orkConfirm) { go(); return; }
        window.orkConfirm({
            title: 'Changed elsewhere',
            body: body + ' Your edits are kept on this device; after the reload you can restore them.',
            confirmLabel: 'Reload and keep my changes as a draft', cancelLabel: 'Cancel'
        }).then(function (ok) { if (ok) go(); });
    }

    function reloadAfter(opts) {
        function go() { state.dirty = false; location.reload(); }
        if (window.orkAlert) {
            window.orkAlert({ title: opts.title, body: opts.body, confirmLabel: 'Reload' }).then(go);
        } else { go(); }
    }

    // After a create the server may hold rows the form never posted (the default credit) or a normalised
    // copy of the tags. Fetch the game and adopt those, unless the user has already typed more.
    function syncWithServer(seq) {
        post('get', { id: state.id }).then(function (r) {
            if (!r || r.status !== 0 || !r.game || !edits.settled(seq)) return;
            lists.credits = (r.game.credits || []).map(function (c) { var o = {}; Object.keys(c).forEach(function (k) { o[k] = c[k]; }); return o; });
            renderList('credits');
            lists.tags = (r.game.tags || []).slice();
            if (tagBox) renderTags(tagBox);
            state.rev = r.game.rev;
            state.dirty = false;
        });
    }

    saveBtn.addEventListener('click', function () { save(false); });
    syncSaveLinks();
    window.addEventListener('beforeunload', function (e) {
        if (state.dirty && !state.saving) { e.preventDefault(); e.returnValue = ''; }
    });
    // A phone may discard a background tab without a beforeunload: keep the draft current whenever the page is hidden.
    window.addEventListener('pagehide', function () { if (state.dirty) writeDraft(); });
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden' && state.dirty) writeDraft(); });
    document.getElementById('bgl-form').addEventListener('submit', function (e) { e.preventDefault(); });

    // Highlight the section being read in the side list.
    var navLinks = document.querySelectorAll('.bgl-sections a');
    // The side list marks the section being read (scrolled into view) or worked in (a field inside it has focus).
    var lastFocusAt = 0;
    function markActive(secId) {
        navLinks.forEach(function (a) {
            var on = a.getAttribute('href') === '#' + secId;
            a.classList.toggle('bgl-active', on);
            if (on) a.setAttribute('aria-current', 'location'); else a.removeAttribute('aria-current');
        });
    }
    document.getElementById('bgl-form').addEventListener('focusin', function (e) {
        var s = e.target.closest && e.target.closest('.bgl-form-section');
        if (s) { lastFocusAt = Date.now(); markActive(s.id); }
    });
    navLinks.forEach(function (a) {
        a.appendChild(mk('span', { class: 'bgl-nav-count', hidden: true }));
        // Opening a section from the side list: it must be open before the browser scrolls to it.
        a.addEventListener('click', function () { setSectionOpen((a.getAttribute('href') || '').replace('#bgl-sec-', ''), true); });
    });
    var toggleAll = document.getElementById('bgl-toggle-all');
    if (toggleAll) toggleAll.addEventListener('click', function () {
        var open = toggleAll.getAttribute('aria-pressed') !== 'true';
        Object.keys(sectionEls).forEach(function (id) { setSectionOpen(id, open); });
    });
    // A link to #bgl-sec-<id> (the share panel's "what is missing", Adopt and adjust) opens that section, which starts closed.
    function showSectionFromHash() {
        var id = C.sectionFromHash(location.hash);
        if (!id || !sectionEls[id]) return;
        setSectionOpen(id, true);
        sectionEls[id].scrollIntoView({ block: 'start' });
    }
    window.addEventListener('hashchange', showSectionFromHash);
    function afterBuild() { showSectionFromHash(); offerDraft(); }

    if ('IntersectionObserver' in window) {
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (!en.isIntersecting) return;
                // Focusing a field scrolls its section into view; that scroll must not hand the marker to a neighbour.
                if (Date.now() - lastFocusAt < 800) return;
                markActive(en.target.id);
            });
        }, { rootMargin: '-20% 0px -70% 0px' });
        buildForm();
        renderOwner();
        Object.keys(sectionEls).forEach(function (k) { io.observe(sectionEls[k]); });
    } else {
        buildForm();
        renderOwner();
    }
    afterBuild();
})();
