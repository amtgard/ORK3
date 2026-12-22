/*
 * BglCore (window.BglCore): pure-logic helpers for the battle game form. No DOM access.
 *
 * deriveTotals, summaryLine and applyModeDefaults mirror BattleGameCatalog in PHP, and the two are
 * held to the same fixtures (tests/fixtures/battlegames/*.json). Change one, change the other.
 * Every function takes the catalogue (BglConfig.catalog, the PHP constants as JSON) as an argument.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.BglCore = factory();
})(this, function () {
    'use strict';

    var UNSET = 'unset';

    function has(o, k) { return o != null && Object.prototype.hasOwnProperty.call(o, k); }
    function isNum(v) { return v !== null && v !== undefined && v !== '' && !isNaN(Number(v)); }

    // PHP intOrNull: positive integers only, everything else null.
    function intOrNull(v) {
        if (v === null || v === undefined || v === '') return null;
        var n = parseInt(v, 10);
        return n > 0 ? n : null;
    }

    function lcfirst(s) {
        s = String(s == null ? '' : s);
        return s === '' ? '' : s.charAt(0).toLowerCase() + s.slice(1);
    }

    function constLabel(catalog, name, key) {
        var map = catalog[name] || {};
        if (key == null || !has(map, key)) return '';
        var v = map[key];
        return typeof v === 'object' && v !== null ? String(v.label || '') : String(v);
    }

    // ------------------------------------------------------------------ owners (phase 11)

    // "park:12", "kingdom:3", "player:0": the one string an owner select, a link and a form field carry.
    function ownerKey(type, id) {
        type = String(type == null ? '' : type);
        if (type === 'park' || type === 'kingdom') return type + ':' + (intOrNull(id) || 0);
        return 'player:0';
    }

    // The inverse. Anything else (a typo, a negative id, a made-up type) is the player's own: never an org.
    function parseOwnerKey(key) {
        var m = /^(park|kingdom):([1-9][0-9]{0,9})$/.exec(String(key == null ? '' : key));
        return m ? { type: m[1], id: parseInt(m[2], 10) } : { type: 'player', id: 0 };
    }

    // Text for the owner badge: who keeps the game. A park's or kingdom's game says so; a player's names the player.
    function ownerBadge(owner) {
        if (!owner) return '';
        var label = String(owner.label || owner.persona || '');
        if (owner.type === 'park') return (label || 'A park') + ' (park)';
        if (owner.type === 'kingdom') return (label || 'A kingdom') + ' (kingdom)';
        return label;
    }

    // One history row's words. A move names where the game went; everything else keeps its stored action.
    function historyWords(row) {
        row = row || {};
        if (row.action === 'transfer') {
            return 'Moved to ' + (row.to_label ? String(row.to_label) : 'a new keeper');
        }
        return String(row.action || '');
    }

    // ------------------------------------------------------------------ totals

    function deriveTotals(core, teams, roles, catalog) {
        core = core || {}; teams = teams || []; roles = roles || [];
        var pm = intOrNull(core.players_min), px = intOrNull(core.players_max);
        var tcMin = intOrNull(core.team_count_min), tcMax = intOrNull(core.team_count_max);
        var struct = core.team_structure || UNSET;
        var tmin = tcMin !== null ? tcMin : (teams.length || (struct === 'two_team' ? 2 : null));
        var tmax = tcMax !== null ? tcMax : (tcMin === null ? tmin : null);
        var basis = core.count_basis || 'total';
        var min = pm, max = px;
        if (basis === 'per_team') {
            min = pm !== null && tmin !== null ? pm * tmin : null;
            max = px !== null && tmax !== null ? px * tmax : null;
        } else if (basis === 'per_role' && roles.length > 0) {
            var sumMin = 0, sumMax = 0, maxOpen = false;
            roles.forEach(function (r) {
                if ((r.filled_by || 'player') !== 'player') return;
                var c = intOrNull(r.count_value);
                var mode = r.count_mode || 'per_team';
                if (c === null) maxOpen = true;
                else if (mode === 'total') { sumMin += c; sumMax += c; }
                else if (mode === 'per_team') {
                    if (tmin !== null) sumMin += c * tmin;
                    if (tmax !== null) sumMax += c * tmax; else maxOpen = true;
                } else maxOpen = true;
            });
            min = sumMin > 0 ? sumMin : null;
            max = maxOpen || sumMax <= 0 ? null : sumMax;
        }
        var cap = (catalog.LIMITS || {}).players_max || 2000;
        min = min === null ? null : Math.max(1, Math.min(cap, min));
        max = max === null ? null : Math.max(1, Math.min(cap, max));
        if (min !== null && max !== null && max < min) max = min;
        return [min, max];
    }

    // ------------------------------------------------------------ summary line

    function playersPart(min, max) {
        if (min !== null && max !== null) {
            if (min === max) return min + (min === 1 ? ' player' : ' players');
            return min + ' to ' + max + ' players';
        }
        if (min !== null) return min + ' or more players';
        if (max !== null) return 'up to ' + max + ' players';
        return '';
    }

    function teamsPart(core, teams, catalog) {
        var struct = core.team_structure || UNSET;
        if (struct === UNSET || !has(catalog.TEAM_STRUCTURES, struct)) return '';
        if (struct === 'two_team') {
            var even = teams.every(function (t) { return (t.size_mode || 'even') === 'even'; });
            return even ? '2 even teams' : '2 teams';
        }
        if (struct === 'multi_team') {
            var a = intOrNull(core.team_count_min), b = intOrNull(core.team_count_max);
            if (a !== null) return (b !== null && b !== a) ? a + ' to ' + b + ' teams' : a + ' teams';
            return teams.length > 0 ? teams.length + ' teams' : 'three or more teams';
        }
        if (struct === 'many_small_teams') {
            var k = intOrNull(core.team_size_fixed);
            if (k !== null) return 'teams of ' + k;
        }
        if (struct === 'free_for_all') return 'free for all';
        return lcfirst(constLabel(catalog, 'TEAM_STRUCTURES', struct));
    }

    function modeKeyOf(m) { return m !== null && typeof m === 'object' ? m.mode : m; }

    function modesPart(modes, catalog) {
        var designed = {}, works = {};
        (modes || []).forEach(function (m) {
            var key = modeKeyOf(m);
            if (typeof key !== 'string' || !has(catalog.MODES, key)) return;
            if (m !== null && typeof m === 'object' && (m.fit || 'works') === 'designed') designed[key] = true;
            else works[key] = true;
        });
        var all = Object.keys(designed);
        Object.keys(works).forEach(function (k) { if (all.indexOf(k) < 0) all.push(k); });
        if (all.length === 0) return '';
        var allModes = catalog.MODE_ALL;
        if (all.length === allModes.length && all.every(function (k) { return allModes.indexOf(k) >= 0; })) return 'any mode';
        var labels = {}, order = [];
        [designed, works].forEach(function (set) {
            Object.keys(catalog.MODES).forEach(function (k) {
                if (set[k] && !has(labels, k)) { labels[k] = lcfirst(catalog.MODES[k]); order.push(k); }
            });
        });
        return order.map(function (k) { return labels[k]; }).join(' / ');
    }

    function livesRespawnPart(core, catalog) {
        var parts = [];
        var mode = core.lives_mode || UNSET;
        var n = intOrNull(core.lives_count);
        var lives = '';
        switch (mode) {
            case 'fixed_per_player':
                lives = n !== null ? n + (n === 1 ? ' life' : ' lives') : lcfirst(constLabel(catalog, 'LIVES_MODES', mode));
                break;
            case 'single': lives = 'one life'; break;
            case 'single_per_round': lives = 'one life a round'; break;
            case 'unlimited': lives = 'unlimited lives'; break;
            case 'team_pool': lives = n !== null ? 'team pool of ' + n + ' lives' : 'team life pool'; break;
            case UNSET: break;
            default: lives = lcfirst(constLabel(catalog, 'LIVES_MODES', mode));
        }
        if (lives !== '') parts.push(lives);
        var trigger = core.respawn_trigger || UNSET;
        var secs = intOrNull(core.respawn_seconds);
        var loc = core.respawn_location || UNSET;
        var locLabel = (loc !== UNSET && has(catalog.RESPAWN_LOCATIONS, loc)) ? lcfirst(catalog.RESPAWN_LOCATIONS[loc]) : '';
        if (trigger === 'count' && secs !== null) {
            parts.push('respawn ' + (locLabel !== '' ? locLabel + ' ' : '') + 'on a ' + secs + ' count');
        } else if (trigger === 'instant') {
            parts.push('instant respawn');
        } else if (trigger !== 'none' && trigger !== UNSET && has(catalog.RESPAWN_TRIGGERS, trigger)) {
            parts.push('respawn: ' + lcfirst(catalog.RESPAWN_TRIGGERS[trigger]));
        }
        return parts.join(', ');
    }

    function objectivePart(objectives, catalog) {
        if (!objectives || objectives.length === 0) return '';
        var pick = null;
        for (var i = 0; i < objectives.length; i++) {
            if ((objectives[i].role || 'win') === 'win') { pick = objectives[i]; break; }
        }
        if (pick === null) pick = objectives[0];
        var type = String(pick.type || '');
        if (!has(catalog.OBJECTIVE_TYPES, type)) return '';
        var def = catalog.OBJECTIVE_TYPES[type];
        var label = String(pick.label == null ? '' : pick.label).trim();
        var text = label !== '' ? label : lcfirst(def.label);
        if (def.summary) {
            var params = pick.params;
            if (typeof params === 'string') { try { params = JSON.parse(params); } catch (e) { params = {}; } }
            params = params || {};
            var val = params[def.summary[0]];
            if (val !== null && val !== undefined && val !== '' && parseInt(val, 10) >= def.summary[2]) {
                text += ' ' + def.summary[1].replace('{n}', String(parseInt(val, 10)));
            }
        }
        return text;
    }

    function summaryLine(core, modes, teams, objectives, catalog) {
        core = core || {}; teams = teams || [];
        var min, max;
        if (has(core, 'total_min') || has(core, 'total_max')) {
            min = intOrNull(core.total_min); max = intOrNull(core.total_max);
        } else {
            var t = deriveTotals(core, teams, [], catalog);
            min = t[0]; max = t[1];
        }
        return [
            playersPart(min, max),
            teamsPart(core, teams, catalog),
            modesPart(modes, catalog),
            livesRespawnPart(core, catalog),
            objectivePart(objectives, catalog)
        ].filter(function (p) { return p !== ''; }).join(' · ');
    }

    // ------------------------------------------------------------ mode defaults

    function applyModeDefaults(core, modeKeys, catalog) {
        var result = { set: {}, mixed: [] };
        var keys = [];
        (modeKeys || []).forEach(function (m) {
            var k = modeKeyOf(m);
            if (typeof k === 'string' && k !== '' && keys.indexOf(k) < 0) keys.push(k);
        });
        if (keys.length === 0) return result;
        for (var i = 0; i < keys.length; i++) if (!has(catalog.MODE_DEFAULTS, keys[i])) return result;
        var fields = [];
        keys.forEach(function (k) {
            Object.keys(catalog.MODE_DEFAULTS[k]).forEach(function (f) { if (fields.indexOf(f) < 0) fields.push(f); });
        });
        fields.forEach(function (f) {
            var values = [];
            for (var j = 0; j < keys.length; j++) {
                if (!has(catalog.MODE_DEFAULTS[keys[j]], f)) return;
                values.push(catalog.MODE_DEFAULTS[keys[j]][f]);
            }
            var distinct = values.filter(function (v, idx) { return values.indexOf(v) === idx; });
            var value, disagree;
            if (has(catalog.TRISTATE_FIELDS, f)) {
                distinct.sort(function (a, b) { return catalog.TRISTATE_ORDER[b] - catalog.TRISTATE_ORDER[a]; });
                value = distinct[0];
                disagree = distinct.length > 1;
            } else {
                if (distinct.length > 1) return;
                value = distinct[0];
                disagree = false;
            }
            var cur = has(core, f) && core[f] != null ? core[f] : UNSET;
            if (cur !== UNSET) return;
            result.set[f] = value;
            if (disagree) result.mixed.push(f);
        });
        return result;
    }

    // ------------------------------------------------------------- visibility

    var TEAM_COUNT_STRUCTS = ['two_team', 'multi_team', 'many_small_teams', 'asymmetric_attack_defense', 'vip'];

    function notNone(v) { return v != null && v !== '' && v !== 'none'; }
    function inList(v, list) { return list.indexOf(v) >= 0; }

    function fieldVisible(field, core, catalog) {
        core = core || {};
        switch (field) {
            case 'team_count_min': case 'team_count_max': return inList(core.team_structure, TEAM_COUNT_STRUCTS);
            case 'team_size_fixed': return core.team_structure === 'many_small_teams';
            case 'team_switching':
                return core.team_structure === 'predator_prey' || core.team_structure === 'dynamic_switching' || notNone(core.team_switching);
            case 'role_rotation':
                return core.team_structure === 'asymmetric_attack_defense' || core.round_structure === 'role_rotation' || notNone(core.role_rotation);
            case 'lives_count': return inList(core.lives_mode, ['fixed_per_player', 'team_pool']);
            case 'lives_formula': return core.lives_mode === 'team_pool';
            case 'respawn_seconds': case 'respawn_seconds_max': case 'respawn_start':
                return inList(core.respawn_trigger, ['count', 'timed_wave', 'count_by_hit_severity']);
            case 'respawn_group': return core.respawn_trigger === 'group_size';
            case 'refresh_value': return has(catalog.REFRESH_VALUE_UNITS, core.refresh_trigger);
            case 'refresh_scope': return core.refresh_trigger != null && core.refresh_trigger !== 'none';
            case 'win_score_target': case 'win_margin': return inList(core.win_metric, catalog.WIN_TARGET_METRICS);
            case 'tie_breaker': return core.win_metric != null && core.win_metric !== 'none';
            case 'rounds_count':
                return inList(core.round_structure, ['best_of_n', 'rounds_until_elimination', 'timed_rounds', 'halves', 'role_rotation',
                    'repeat_as_necessary', 'campaign', 'winner_stays', 'round_robin']);
            case 'round_minutes_min': case 'round_minutes_max':
                return inList(core.round_structure, ['timed_rounds', 'halves', 'role_rotation', 'best_of_n']);
            case 'armor_cap': return core.armor === 'capped';
            default: return true;
        }
    }

    // ------------------------------------------------------- share checklist

    function isFlagOn(v) { return v === 1 || v === true || v === '1'; }
    function hasPositive(v) { return v !== null && v !== undefined && v !== '' && parseInt(v, 10) > 0; }

    // What a game needs before it can leave "private". Mirrors BattleGame::shareProblems; [{field, message}].
    function shareProblems(doc) {
        doc = doc || {};
        var core = doc.core || {}, out = [];
        function unset(v) { return v === null || v === undefined || v === '' || v === UNSET; }
        function add(field, message) { out.push({ field: field, message: message }); }
        if (String(core.title == null ? '' : core.title).trim() === '') add('core.title', 'Add a title.');
        if (String(core.summary == null ? '' : core.summary).trim() === '') add('core.summary', 'Add the objective in one line.');
        if (!Array.isArray(doc.modes) || doc.modes.length === 0) add('modes', 'Pick at least one mode.');
        // A modifier changes a base game: title, summary and one mode are enough.
        if (isFlagOn(core.is_modifier)) return out;
        if (core.players_min === null || core.players_min === undefined || core.players_min === '') add('core.players_min', 'Say the minimum number of players.');
        if (unset(core.team_structure)) add('core.team_structure', 'Say how the teams work.');
        if (unset(core.lives_mode)) add('core.lives_mode', 'Say how many lives players have.');
        if (unset(core.respawn_trigger)) add('core.respawn_trigger', "Say how players come back (or that they don't).");
        if (!Array.isArray(doc.objectives) || doc.objectives.length === 0) add('objectives', 'Add at least one objective.');
        var lives = String(core.lives_mode || '');
        if (lives === 'fixed_per_player' && !hasPositive(core.lives_count)) add('core.lives_count', 'Say how many lives.');
        if (lives === 'team_pool' && !hasPositive(core.lives_count) && String(core.lives_formula == null ? '' : core.lives_formula).trim() === '') add('core.lives_count', 'Say how big the pool is.');
        var trigger = String(core.respawn_trigger || '');
        if (['count', 'count_by_hit_severity', 'timed_wave'].indexOf(trigger) >= 0 && (core.respawn_seconds === null || core.respawn_seconds === undefined || core.respawn_seconds === '')) add('core.respawn_seconds', 'Say how long the count is.');
        if (trigger === 'group_size' && !hasPositive(core.respawn_group)) add('core.respawn_group', 'Say how many dead gather.');
        return out;
    }

    // What a game needs before a share link can be made. Mirrors BattleGame::linkProblems; [{field, message}].
    function linkProblems(doc) {
        var core = (doc || {}).core || {};
        return [['title', 'Add a title.'], ['summary', 'Add the objective in one line.'], ['rules_md', 'Write the rules text.']]
            .filter(function (p) { return String(core[p[0]] == null ? '' : core[p[0]]).trim() === ''; })
            .map(function (p) { return { field: 'core.' + p[0], message: p[1] }; });
    }

    // Save-blocking contradictions (BattleGameCatalog::consistencyErrors). modes: keys or {mode} rows.
    function consistencyErrors(core, modes) {
        core = core || {};
        var keys = [];
        (modes || []).forEach(function (m) { var k = modeKeyOf(m); if (typeof k === 'string' && k !== '' && keys.indexOf(k) < 0) keys.push(k); });
        var errors = {};
        if (keys.length === 0) return errors;
        function only(list) { return keys.every(function (k) { return list.indexOf(k) >= 0; }); }
        var classless = only(['ditch', 'militia']);
        if (core.magic === 'required' && classless) errors['core.magic'] = "Spellcasting can't be required in Ditch or Militia only.";
        if (core.projectiles === 'required' && keys.length === 1 && keys[0] === 'ditch') errors['core.projectiles'] = 'Ditch has no archery or thrown weapons.';
        var cm = core.classes_mode == null ? UNSET : core.classes_mode;
        if (cm !== 'none' && cm !== UNSET && classless) errors['core.classes_mode'] = 'Ditch and Militia have no classes.';
        if (!classless && core.magic === 'required' && only(['ditch', 'militia', 'full_class_no_magic'])) {
            errors['core.magic'] = "Spellcasting can't be required when every mode is Ditch, Militia or Full class, no magic.";
        }
        return errors;
    }

    function paramsOf(o) {
        var p = o && o.params;
        if (typeof p === 'string') { try { p = JSON.parse(p); } catch (e) { p = {}; } }
        return p && typeof p === 'object' && !Array.isArray(p) ? p : {};
    }

    // The number a win objective states for itself (captures to win, strikes to win, ...), or null.
    function objectiveTarget(objectives, catalog) {
        var list = objectives || [];
        for (var i = 0; i < list.length; i++) {
            var o = list[i];
            if (!o || (o.role || 'win') !== 'win') continue;
            var def = (catalog.OBJECTIVE_TYPES || {})[o.type];
            if (!def || !def.summary) continue;
            var n = intOrNull(paramsOf(o)[def.summary[0]]);
            if (n !== null) return n;
        }
        return null;
    }

    // Non-blocking cross-checks (BattleGameCatalog::consistencyWarnings): [{field, message}], keyed like the server's.
    function consistencyWarnings(doc, catalog) {
        doc = doc || {};
        var core = doc.core || {}, out = {};
        var modes = [];
        (doc.modes || []).forEach(function (m) { var k = modeKeyOf(m); if (typeof k === 'string' && k !== '' && modes.indexOf(k) < 0) modes.push(k); });
        if (modes.length === 1 && modes[0] === 'full_class' && core.magic === 'none') {
            out['core.magic'] = 'Full class allows spellcasting, but this says none. Choose Full class, no magic if that is the intent.';
        }
        var target = intOrNull(core.win_score_target);
        if (target !== null) {
            var n = objectiveTarget(doc.objectives, catalog);
            if (n !== null && n !== target) out['core.win_score_target'] = 'The win target is ' + target + ' but the objective says ' + n + '. Make them match.';
        }
        var names = {}, nameCount = 0;
        (doc.roles || []).forEach(function (r) {
            var nm = String(r && r.name != null ? r.name : '').trim().toLowerCase();
            if (nm !== '') { names[nm] = true; nameCount++; }
        });
        (doc.objectives || []).forEach(function (o, i) {
            if (!o || o.type !== 'vip_assassination' || nameCount === 0) return;
            var raw = String(paramsOf(o).vip_role == null ? '' : paramsOf(o).vip_role).trim();
            if (raw !== '' && !has(names, raw.toLowerCase())) out['objectives.' + i + '.params.vip_role'] = 'No role is named "' + raw + '". Pick one of the roles.';
        });
        var dead = core.dead_zone == null ? UNSET : core.dead_zone;
        var kinds = {}, kindCount = 0;
        (doc.zones || []).forEach(function (z) {
            var k = z && z.kind;
            if (k === 'nirvana' || k === 'jail') { if (!kinds[k]) kindCount++; kinds[k] = true; }
        });
        if ((dead === 'nirvana' || dead === 'jail') && !kinds[dead]) {
            out['core.dead_zone'] = 'The dead go to ' + lcfirst(constLabel(catalog, 'DEAD_ZONES', dead)) + ' but no zone of that kind is listed. Add one under Field and zones.';
        } else if (dead === 'in_place' && kindCount > 0) {
            out['core.dead_zone'] = 'A Nirvana or jail zone is listed, but the dead stay where they fell. Make them agree.';
        }
        if (core.round_structure === 'role_rotation' && (core.role_rotation == null ? 'none' : core.role_rotation) === 'none') {
            out['core.role_rotation'] = 'Rounds rotate roles, but role rotation is set to none. Choose when roles rotate.';
        }
        return Object.keys(out).map(function (k) { return { field: k, message: out[k] }; });
    }

    // ----------------------------------------------------------- form drafts

    function draftKey(id) { return 'bgl-draft-' + (id || 'new'); }

    // Remember the form's document (a JSON string) so an expired session, a stale save or a discarded tab loses nothing.
    function draftWrite(storage, id, docJson, now) {
        try {
            if (!storage || typeof docJson !== 'string') return false;
            storage.setItem(draftKey(id), JSON.stringify({ t: now || 0, doc: docJson }));
            return true;
        } catch (e) { return false; }
    }

    function draftRead(storage, id) {
        try {
            var raw = storage && storage.getItem(draftKey(id));
            if (!raw) return null;
            var d = JSON.parse(raw);
            if (!d || typeof d !== 'object' || typeof d.doc !== 'string') return null;
            return { t: Number(d.t) || 0, doc: d.doc };
        } catch (e) { return null; }
    }

    function draftClear(storage, id) {
        try { if (storage) storage.removeItem(draftKey(id)); } catch (e) { /* storage may be blocked */ }
    }

    // The draft worth offering: one that differs from the copy the server just gave us, else null.
    function draftOffer(draft, serverDocJson) {
        return draft && draft.doc !== serverDocJson ? draft : null;
    }

    // A save refused for its CSRF token carries a fresh one for a signed-in user: that token, or null.
    function csrfToken(r) {
        return r && r.csrf && typeof r.csrf_token === 'string' && r.csrf_token !== '' ? r.csrf_token : null;
    }

    // "#bgl-sec-lives" -> "lives" when that section exists, else null.
    function sectionFromHash(hash) {
        var m = /^#?bgl-sec-([a-z0-9_-]+)$/.exec(String(hash == null ? '' : hash));
        if (!m) return null;
        for (var i = 0; i < FORM_SECTIONS.length; i++) if (FORM_SECTIONS[i].id === m[1]) return m[1];
        return null;
    }

    // ------------------------------------------------------------- objectives

    function defaultParams(type, catalog) {
        var def = catalog.OBJECTIVE_TYPES[type], out = {};
        if (!def) return out;
        Object.keys(def.params || {}).forEach(function (k) {
            var d = def.params[k].default;
            if (d !== undefined && d !== null && d !== '') out[k] = d;
        });
        return out;
    }

    function blank(v) { return v === null || v === undefined || v === ''; }

    function retypeParams(oldType, newType, params, catalog) {
        var oldDef = (catalog.OBJECTIVE_TYPES[oldType] || {}).params || {};
        var newDef = (catalog.OBJECTIVE_TYPES[newType] || {}).params || {};
        var src = (params && !Array.isArray(params)) ? params : {};
        var kept = {}, cleared = 0;
        Object.keys(src).forEach(function (k) {
            if (blank(src[k]) || !has(oldDef, k)) return;
            var o = oldDef[k], n = newDef[k];
            var ok = n && n.type === o.type && (n.type !== 'enum' || has(n.options, src[k]));
            if (ok) kept[k] = src[k]; else cleared++;
        });
        return { params: kept, cleared: cleared };
    }

    // ------------------------------------------------------------------- keys

    function newKey(existing) {
        var max = 0;
        (existing || []).forEach(function (k) {
            var m = /^n(\d+)$/.exec(String(k));
            if (m) max = Math.max(max, parseInt(m[1], 10));
        });
        return ('n' + (max + 1)).slice(0, 12);
    }

    function seedTeams(structure) {
        var teams = [], roles = [], keys = [];
        function k() { var key = newKey(keys); keys.push(key); return key; }
        function team(name, color, side) {
            var t = { key: k(), name: name, color: color, side: side || 'team', size_mode: 'even' };
            teams.push(t);
            return t;
        }
        function role(name, teamKey, filledBy) {
            roles.push({ key: k(), name: name, team_id: teamKey || null, filled_by: filledBy || 'player', count_mode: 'per_team' });
        }
        switch (structure) {
            case 'two_team':
                team('Team 1', 'red'); team('Team 2', 'blue');
                break;
            case 'multi_team':
                team('Team 1', 'red'); team('Team 2', 'blue'); team('Team 3', 'green');
                break;
            case 'asymmetric_attack_defense':
                team('Attackers', 'red', 'attackers'); team('Defenders', 'blue', 'defenders');
                break;
            case 'vip':
                var a = team('Team 1', 'red'), b = team('Team 2', 'blue');
                role('Captain', a.key); role('Captain', b.key);
                break;
            case 'predator_prey':
                role('Predator'); role('Prey');
                break;
            case 'dynamic_switching':
                role('Side A'); role('Side B');
                break;
            case 'pve_roles': case 'cooperative':
                team('Players', 'blue');
                var npc = team('NPCs', 'red', 'npc');
                role('NPCs', npc.key, 'reeve');
                break;
        }
        var seeded = { teams: teams, roles: roles };
        // Three or more teams: the fewest-teams field starts at 3 (the caller fills it only while it is empty).
        if (structure === 'multi_team') seeded.team_count_min = 3;
        return seeded;
    }

    // ------------------------------------------------------------------- form

    var FORM_SECTIONS = [
        { id: 'basics', title: 'Basics', fields: ['title', 'summary', 'aliases', 'is_modifier'], lists: ['modes', 'purposes', 'tags'] },
        { id: 'players', title: 'Players and staff', fields: ['players_min', 'players_max', 'players_ideal_min', 'players_ideal_max', 'count_basis', 'alternates', 'players_note', 'reeves_min', 'reeves_ideal'], lists: ['staff'] },
        { id: 'teams', title: 'Teams and roles', fields: ['team_structure', 'team_count_min', 'team_count_max', 'team_size_fixed', 'team_formation', 'team_switching', 'role_rotation', 'uneven_ok', 'teams_note'], lists: ['teams', 'roles'] },
        { id: 'lives', title: 'Lives, respawn, refresh', fields: ['lives_mode', 'lives_count', 'lives_formula', 'out_term', 'out_fallback', 'lives_note', 'respawn_trigger', 'respawn_location', 'respawn_seconds', 'respawn_seconds_max', 'respawn_start', 'respawn_group', 'respawn_delay_ok', 'alive_call', 'dead_zone', 'respawn_note', 'refresh_trigger', 'refresh_value', 'refresh_scope', 'refresh_note', 'healing'], lists: [] },
        { id: 'objectives', title: 'Objectives and winning', fields: ['win_metric', 'win_score_target', 'win_margin', 'tie_breaker'], lists: ['objectives'] },
        { id: 'rounds', title: 'Rounds and time', fields: ['round_structure', 'rounds_count', 'round_minutes_min', 'round_minutes_max', 'round_reset', 'time_limit', 'time_limit_max', 'duration_min', 'duration_max', 'setup_minutes', 'setup_effort', 'briefing_minutes', 'secret_timing', 'timing_note'], lists: [] },
        { id: 'classes', title: 'Classes and equipment', fields: ['classes_mode', 'magic', 'projectiles', 'spell_balls', 'siege', 'monsters', 'magic_items', 'armor', 'armor_cap', 'shields', 'weapon_rule', 'weapon_note'], lists: [] },
        { id: 'restrictions', title: 'Restrictions', fields: [], lists: ['restrictions'] },
        { id: 'props', title: 'Props and objects', fields: [], lists: ['props', 'objects'] },
        { id: 'field', title: 'Field and zones', fields: ['battle_category', 'field_w_ft', 'field_h_ft', 'field_needs'], lists: ['zones'] },
        { id: 'text', title: 'Rules text', fields: ['flavor_md', 'description_md', 'setup_md', 'rules_md', 'win_md'], lists: [] },
        { id: 'feel', title: 'Notes and feel', fields: ['reeve_md', 'safety_md', 'balance_md', 'complexity', 'intensity', 'running_heavy', 'roleplay', 'newcomer_ok', 'youth_ok'], lists: [] },
        { id: 'variants', title: 'Variants', fields: [], lists: ['variants'] },
        { id: 'credits', title: 'Credits and origin', fields: ['origin_kind', 'origin_text', 'rules_version', 'rules_url', 'rules_maintainer'], lists: ['credits'] }
    ];

    // A catalogue field spec, normalised: PHP encodes ['text', 120, 'required' => true] as an object.
    function specOf(spec) {
        var type = spec[0], out = { type: type, required: !!spec.required };
        if (type === 'text' || type === 'md') out.max = spec[1];
        else if (type === 'url') out.max = spec[1];
        else if (type === 'int') { out.min = spec[1]; out.max = spec[2]; }
        else if (type === 'enum') { out.options = spec[1]; out.nullable = spec[2] === true; }
        if (has(spec, 'default')) out.default = spec.default;
        return out;
    }

    // ------------------------------------------------------------ form helpers

    /** Fields an Undo may revert: those the mode defaults set (applied) that still hold that value. */
    function undoableFields(core, applied) {
        var out = [];
        if (!applied || !core) return out;
        Object.keys(applied).forEach(function (f) { if (core[f] === applied[f]) out.push(f); });
        return out;
    }

    /** Counts edits so a save can tell whether the user typed while it was in flight. */
    function editTracker() {
        var seq = 0;
        return {
            touch: function () { seq++; },
            mark: function () { return seq; },
            settled: function (marked) { return seq === marked; }
        };
    }

    /** How the form should treat an Ajax save response: saved | stale | csrf | errors | error. */
    function saveOutcome(r) {
        if (!r || typeof r !== 'object') return 'error';
        if (r.status === 0) return 'saved';
        if (r.stale) return 'stale';
        if (r.csrf) return 'csrf';
        if (r.errors) return 'errors';
        return 'error';
    }

    /** Split error paths by whether their control is on screen (isHidden(path) is the caller's test). */
    function partitionErrors(errors, isHidden) {
        var out = { visible: [], hidden: [] };
        Object.keys(errors || {}).forEach(function (path) { (isHidden(path) ? out.hidden : out.visible).push(path); });
        return out;
    }

    // ------------------------------------------------------------ library filters

    /** The eight "My constraints" switches (README: BattleGame::normalizeFilters), in form order. */
    var CONSTRAINT_SWITCHES = ['no_archery', 'nothing_thrown', 'no_siege', 'no_casters', 'wants_archery', 'nothing_staked', 'youth', 'newcomer'];
    var STORE_KEY = 'bgl-constraints';

    function isOn(v) { return v === true || v === 1 || v === '1' || v === 'on' || v === 'true'; }

    /** A query string from filter values: keys sorted, empties dropped, lists comma-joined, true as 1. */
    function filtersToQuery(obj) {
        if (!obj || typeof obj !== 'object') return '';
        var parts = [];
        Object.keys(obj).sort().forEach(function (k) {
            var v = obj[k];
            if (v === null || v === undefined || v === false || v === '') return;
            if (Array.isArray(v)) {
                if (!v.length) return;
                v = v.join(',');
            } else if (v === true) {
                v = '1';
            }
            parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(String(v)));
        });
        return parts.join('&');
    }

    /** The constraint switches that are on in a query string ('?a=1&b=on'), as {name: true}. */
    function constraintsFromQuery(search) {
        var out = {};
        if (typeof search !== 'string') return out;
        // A hand-edited or shared link may hold a bad escape; a throw here would stop the whole index script.
        function dec(t) {
            try { return decodeURIComponent(t.replace(/\+/g, ' ')); } catch (e) { return ''; }
        }
        search.replace(/^\?/, '').split('&').forEach(function (pair) {
            if (!pair) return;
            var i = pair.indexOf('=');
            var k = dec(i < 0 ? pair : pair.slice(0, i));
            var v = i < 0 ? '' : dec(pair.slice(i + 1));
            if (CONSTRAINT_SWITCHES.indexOf(k) >= 0 && isOn(v)) out[k] = true;
        });
        return out;
    }

    /** The remembered switch names (known names only, in form order). Never throws. */
    function storedConstraints(storage) {
        try {
            var raw = storage && storage.getItem(STORE_KEY);
            if (!raw) return [];
            var list = JSON.parse(raw);
            if (!Array.isArray(list)) return [];
            return CONSTRAINT_SWITCHES.filter(function (n) { return list.indexOf(n) >= 0; });
        } catch (e) { return []; }
    }

    function storeConstraints(storage, list) {
        try {
            if (!storage) return;
            var clean = CONSTRAINT_SWITCHES.filter(function (n) { return (list || []).indexOf(n) >= 0; });
            if (clean.length) storage.setItem(STORE_KEY, JSON.stringify(clean));
            else storage.removeItem(STORE_KEY);
        } catch (e) { /* storage may be blocked */ }
    }

    // The form section that holds a server error path ('core.summary', 'objectives.0.label'), or null.
    function sectionOfField(path) {
        if (typeof path !== 'string' || !path) return null;
        var parts = path.split('.');
        var secs = FORM_SECTIONS, i;
        if (parts[0] === 'core') {
            for (i = 0; i < secs.length; i++) if (secs[i].fields.indexOf(parts[1]) >= 0) return secs[i].id;
            return null;
        }
        for (i = 0; i < secs.length; i++) if (secs[i].lists.indexOf(parts[0]) >= 0) return secs[i].id;
        return null;
    }

    /** The form sections that still hold something sharing needs, in form order. */
    function sectionsNeeded(doc) {
        var want = {};
        shareProblems(doc).forEach(function (p) { want[sectionOfField(p.field)] = true; });
        return FORM_SECTIONS.filter(function (s) { return want[s.id]; }).map(function (s) { return s.id; });
    }

    var LIST_NOUNS = {
        teams: 'Team', roles: 'Role', objectives: 'Objective', restrictions: 'Restriction', props: 'Prop', variants: 'Variant',
        credits: 'Credit', objects: 'Object', zones: 'Zone', staff: 'Staff', tags: 'Tag', modes: 'Mode', purposes: 'Purpose'
    };

    // A short human name for a server error path: 'core.title' is 'Title', 'tags.1' 'Tag 2', 'teams.0.name' 'Team 1 name'.
    function fieldLabel(path) {
        if (typeof path !== 'string' || !path) return '';
        var parts = path.split('.');
        function words(w) { return String(w).replace(/_md$/, '').replace(/_/g, ' '); }
        if (parts[0] === 'core') {
            var t = words(parts[1] || '');
            return t ? t.charAt(0).toUpperCase() + t.slice(1) : 'Game';
        }
        var noun = LIST_NOUNS[parts[0]] || words(parts[0]);
        var out = noun;
        if (parts.length > 1 && /^\d+$/.test(parts[1])) out += ' ' + (parseInt(parts[1], 10) + 1);
        // An objective's own setting ('objectives.0.params.vip_role') is named by the setting, not by 'params'.
        if (parts.length > 3 && parts[2] === 'params') out += ' ' + words(parts[3]);
        else if (parts.length > 2) out += ' ' + words(parts[2]);
        return out;
    }

    return {
        UNSET: UNSET,
        shareProblems: shareProblems,
        linkProblems: linkProblems,
        consistencyErrors: consistencyErrors,
        consistencyWarnings: consistencyWarnings,
        objectiveTarget: objectiveTarget,
        draftKey: draftKey,
        draftWrite: draftWrite,
        draftRead: draftRead,
        draftClear: draftClear,
        draftOffer: draftOffer,
        csrfToken: csrfToken,
        sectionFromHash: sectionFromHash,
        fieldLabel: fieldLabel,
        undoableFields: undoableFields,
        editTracker: editTracker,
        saveOutcome: saveOutcome,
        partitionErrors: partitionErrors,
        deriveTotals: deriveTotals,
        summaryLine: summaryLine,
        applyModeDefaults: applyModeDefaults,
        fieldVisible: fieldVisible,
        retypeParams: retypeParams,
        defaultParams: defaultParams,
        seedTeams: seedTeams,
        newKey: newKey,
        specOf: specOf,
        intOrNull: intOrNull,
        FORM_SECTIONS: FORM_SECTIONS,
        CONSTRAINT_SWITCHES: CONSTRAINT_SWITCHES,
        filtersToQuery: filtersToQuery,
        constraintsFromQuery: constraintsFromQuery,
        storedConstraints: storedConstraints,
        storeConstraints: storeConstraints,
        sectionOfField: sectionOfField,
        sectionsNeeded: sectionsNeeded,
        ownerKey: ownerKey,
        parseOwnerKey: parseOwnerKey,
        ownerBadge: ownerBadge,
        historyWords: historyWords
    };
});
