/*
 * BglQuick (window.BglQuick): quick add, the one-screen way to write a game down (BattleGame/create).
 *
 * toDoc and missing are pure. start(window) wires the server-rendered page (BattleGame_new.tpl) and saves through the same
 * BattleGameAjax actions as the full form. Needs battlegame-core.js (BglCore) first.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
        return;
    }
    root.BglQuick = factory();
    if (root.document && root.document.getElementById('bglq-form')) root.BglQuick.start(root);
})(this, function () {
    'use strict';

    var STRUCTURES = { two: 'two_team', ffa: 'free_for_all', attack: 'asymmetric_attack_defense' };
    var CHOICES = {
        teams: ['two', 'ffa', 'attack', 'other'],
        deaths: ['one', 'count', 'other'],
        win: ['last', 'flag', 'points', 'hold', 'other'],
        mode: ['ditch', 'militia', 'full_class_no_magic', 'full_class', 'other']
    };
    // Typed answers and selects: answer key -> control id.
    var BOXES = {
        title: 'bglq-title', summary: 'bglq-summary', rules: 'bglq-rules', players: 'bglq-players', teams_kind: 'bglq-teams-kind',
        count: 'bglq-count', deaths_other: 'bglq-deaths-other', back: 'bglq-back', win_other: 'bglq-win-other', mode_kind: 'bglq-mode-kind',
        minutes: 'bglq-minutes'
    };
    // Optional ticks: a tick says yes, no tick says nothing.
    var TICKS = { newcomers: 'bglq-newcomers', youth: 'bglq-youth', no_archery: 'bglq-no-archery' };
    var QUESTIONS = ['title', 'summary', 'rules', 'players', 'teams', 'deaths', 'win', 'mode'];
    var LABELS = {
        title: 'Name', summary: 'In one line', rules: 'How do you play?', players: 'Fewest players', teams: 'Teams', teams_kind: 'Which teams?',
        deaths: 'When you die', count: 'Count to', deaths_other: 'Say how you come back', back: 'How do they come back?',
        win: 'How do you win?', win_other: 'Say how you win', mode: 'What do you play it as?', mode_kind: 'Which kind?', minutes: 'About how many minutes?'
    };

    function text(v) { return String(v == null ? '' : v).trim(); }

    // The "Other" boxes an answer opens, in page order under their question.
    function opened(a, question) {
        if (question === 'teams') return a.teams === 'other' ? ['teams_kind'] : [];
        if (question === 'deaths') return a.deaths === 'count' ? ['count'] : (a.deaths === 'other' ? ['deaths_other', 'back'] : []);
        if (question === 'win') return a.win === 'other' ? ['win_other'] : [];
        return a.mode === 'other' ? ['mode_kind'] : [];
    }

    /** The unanswered questions, in page order. Saving needs only a name; `toShare` asks for everything sharing needs. */
    function missing(answers, toShare) {
        var a = answers || {}, out = [];
        function need(k) { if (text(a[k]) === '') out.push(k); }
        need('title');
        if (!toShare) return out;
        ['summary', 'rules', 'players'].forEach(need);
        ['teams', 'deaths', 'win', 'mode'].forEach(function (q) {
            need(q);
            opened(a, q).forEach(need);
        });
        return out;
    }

    /** The answers as a game document. An unanswered question leaves its fields out. */
    function toDoc(answers, C, catalog) {
        var a = answers || {}, core = {}, modes = [], objectives = [], teams = [];
        function put(k, v) { if (v !== '') core[k] = v; }
        // A tap stores only what it says: a setting the catalogue would fill with a default is posted as null (not answered).
        function objective(type, own) {
            var params = {};
            Object.keys(C.defaultParams(type, catalog)).forEach(function (k) { params[k] = null; });
            Object.keys(own || {}).forEach(function (k) { params[k] = own[k]; });
            objectives.push({ key: 'n3', type: type, role: 'win', team_id: null, label: '', params: params });
        }

        put('title', text(a.title));
        put('summary', text(a.summary));
        put('rules_md', text(a.rules));
        if (text(a.players) !== '') core.players_min = Number(a.players);
        core.count_basis = 'total';

        var structure = a.teams === 'other' ? text(a.teams_kind) : (STRUCTURES[a.teams] || '');
        if (structure !== '') {
            core.team_structure = structure;
            // Team rows where the choice says which two sides there are. How players are split between them was not asked.
            if (structure === 'two_team' || structure === 'asymmetric_attack_defense') {
                teams = C.seedTeams(structure).teams;
                teams.forEach(function (t) { t.size_mode = 'unstated'; });
            }
        }

        if (a.deaths === 'one') {
            core.lives_mode = 'single';
            core.respawn_trigger = 'none';
        } else if (a.deaths === 'count') {
            core.lives_mode = 'unlimited';
            core.respawn_trigger = 'count';
            if (text(a.count) !== '') core.respawn_seconds = Number(a.count);
        } else if (a.deaths === 'other') {
            core.lives_mode = 'custom';
            put('lives_note', text(a.deaths_other));
            put('respawn_trigger', text(a.back));
        }

        if (a.win === 'last') {
            core.win_metric = 'last_standing';
            objective(structure === 'free_for_all' ? 'last_player_standing' : 'elimination');
        } else if (a.win === 'flag') {
            objective('capture_flag');
        } else if (a.win === 'points') {
            objective('custom', { description: 'Score more points than the other side.' });
        } else if (a.win === 'hold') {
            objective('timed_hold');
        } else if (a.win === 'other' && text(a.win_other) !== '') {
            objective('custom', { description: text(a.win_other) });
        }

        var mode = a.mode === 'other' ? text(a.mode_kind) : text(a.mode);
        if (mode !== '') modes.push({ mode: mode, fit: 'designed' });

        if (text(a.minutes) !== '') core.duration_min = core.duration_max = Number(a.minutes);
        if (a.newcomers) core.newcomer_ok = 1;
        if (a.youth) core.youth_ok = 1;
        // Ditch has no archery (BattleGameCatalog::MODE_DEFAULTS); the full form can say otherwise later.
        if (a.no_archery || mode === 'ditch') core.projectiles = 'none';

        return { core: core, modes: modes, objectives: objectives, teams: teams };
    }

    // ------------------------------------------------------------------ the page

    function start(win) {
        var doc = win.document, C = win.BglCore, cfg = win.BglConfig || {};
        function byId(id) { return doc.getElementById(id); }
        function mk(tag, props) {
            var n = doc.createElement(tag);
            Object.keys(props || {}).forEach(function (k) {
                if (k === 'text') n.textContent = props[k];
                else if (k === 'cls') n.className = props[k];
                else n[k] = props[k];
            });
            return n;
        }

        var form = byId('bglq-form'), questions = byId('bglq-questions'), status = byId('bglq-status'), box = byId('bglq-missing');
        var shareBtn = byId('bglq-share'), saveBtn = byId('bglq-save'), moreBtn = byId('bglq-more');
        var ownerSel = byId('bglq-owner'), startSel = byId('bglq-start'), copyBtn = byId('bglq-copy');
        var busy = false, dirty = false, savedId = null;
        var DRAFT = 'quick';   // this page's own device draft (the answers); the full form's is the 'new' one (a document)
        var store = null;
        try { store = win.localStorage || null; } catch (e) { store = null; }

        function page(path) { win.location.assign(cfg.uir + path); }
        function leave(path) { dirty = false; page(path); }

        function ownerKey() {
            if (ownerSel) return ownerSel.value;
            var o = (cfg.owners || [])[0];
            return o ? C.ownerKey(o.type, o.id) : C.ownerKey('player', 0);
        }
        function owner() { return C.parseOwnerKey(ownerKey()); }

        // Who "Save and share" would share with: the player's home park, or the park that keeps the game. Null: no such button.
        function shareLabel() {
            var o = owner();
            if (o.type === 'player') return cfg.home_park ? 'Save and share with my park' : null;
            if (o.type !== 'park') return null;
            var row = (cfg.owners || []).filter(function (x) { return x.type === 'park' && Number(x.id) === o.id; })[0];
            return row ? 'Save and share with ' + row.label : null;
        }

        // A question's control: its box, or its first radio (bglq-r-: a box may be named like a choice).
        function controlOf(key) { return byId(BOXES[key] || ('bglq-r-' + key + '-' + CHOICES[key][0])); }

        function read() {
            var a = {};
            Object.keys(BOXES).forEach(function (k) { var n = byId(BOXES[k]); a[k] = n ? n.value : ''; });
            Object.keys(CHOICES).forEach(function (q) {
                CHOICES[q].forEach(function (v) { var r = byId('bglq-r-' + q + '-' + v); if (r && r.checked) a[q] = v; });
            });
            Object.keys(TICKS).forEach(function (k) { var n = byId(TICKS[k]); a[k] = !!(n && n.checked); });
            return a;
        }

        // Show the boxes the choices open, and the buttons the owner allows.
        function sync() {
            var a = read(), on = [];
            Object.keys(CHOICES).forEach(function (q) { on = on.concat(opened(a, q)); });
            ['teams_kind', 'count', 'deaths_other', 'back', 'win_other', 'mode_kind'].forEach(function (k) {
                var wrap = byId(BOXES[k] + '-wrap');
                if (wrap) wrap.hidden = on.indexOf(k) < 0;
            });
            var label = shareLabel();
            if (shareBtn) {
                shareBtn.hidden = label === null;
                if (label !== null) shareBtn.textContent = label;
            }
            saveBtn.classList.toggle('bgl-btn-primary', !shareBtn || label === null);
            var archery = byId(TICKS.no_archery + '-wrap');
            if (archery) archery.hidden = a.mode === 'ditch';   // Ditch already says so
            preview(a);
        }

        // The side column: the game as its library card will show it, and what sharing still needs.
        function preview(a) {
            var title = byId('bglq-p-title');
            if (!title) return;
            var d = toDoc(a, C, cfg.catalog), summary = byId('bglq-p-summary'), gaps = missing(a, true), left = 0;
            var line = C.summaryLine(d.core, d.modes, d.teams, d.objectives, cfg.catalog);
            title.textContent = d.core.title || 'Your game';
            title.classList.toggle('is-empty', !d.core.title);
            summary.textContent = d.core.summary || '';
            summary.hidden = !d.core.summary;
            byId('bglq-p-line').textContent = line || 'Fills in as you answer.';
            QUESTIONS.forEach(function (q) {
                var open = gaps.indexOf(q) >= 0 || (CHOICES[q] ? opened(a, q) : []).some(function (k) { return gaps.indexOf(k) >= 0; });
                if (open) left++;
                byId('bglq-ck-' + q).classList.toggle('is-done', !open);
                byId('bglq-ck-' + q + '-done').textContent = open ? '' : ' (answered)';
            });
            var say = left === 0 ? 'Everything sharing needs is here.'
                : left + (left === 1 ? ' answer' : ' answers') + ' to go. Until then you can save it for yourself.';
            var box = byId('bglq-left');
            if (box.textContent !== say) box.textContent = say;
        }

        // While a request runs nothing can be changed; once the game exists the questions stay closed (nothing here updates it).
        function setBusy(on) {
            busy = on;
            [shareBtn, saveBtn, moreBtn, copyBtn].forEach(function (b) { if (b) b.disabled = on; });
            [questions, ownerSel, startSel].forEach(function (n) { if (n) n.disabled = on || savedId !== null; });
        }

        // ------------------------------------------------------------ device drafts

        var kept = false;   // the last write of this page's draft worked

        function writeDraft() {
            if (dirty && savedId === null) kept = C.draftWrite(store, DRAFT, JSON.stringify({ answers: read(), owner: ownerKey() }), Date.now());
        }

        function restore(answers, key) {
            Object.keys(BOXES).forEach(function (k) { var n = byId(BOXES[k]); if (n && typeof answers[k] === 'string') n.value = answers[k]; });
            Object.keys(CHOICES).forEach(function (q) {
                if (CHOICES[q].indexOf(answers[q]) >= 0) byId('bglq-r-' + q + '-' + answers[q]).checked = true;
            });
            Object.keys(TICKS).forEach(function (k) { var n = byId(TICKS[k]); if (n) n.checked = answers[k] === true; });
            var mine = (cfg.owners || []).some(function (o) { return C.ownerKey(o.type, o.id) === key; });
            if (ownerSel && mine) ownerSel.value = key;
            dirty = true;
            kept = true;
            sync();
        }

        function offerDraft() {
            var banner = byId('bglq-restore'), draft = C.draftRead(store, DRAFT), data = null;
            if (!banner || !draft) return;
            try { data = JSON.parse(draft.doc); } catch (e) { data = null; }
            if (!data || !data.answers) { C.draftClear(store, DRAFT); return; }
            byId('bglq-restore-text').textContent = 'You have unsaved answers from '
                + (draft.t ? new Date(draft.t).toLocaleString() : 'an earlier visit') + '. ';
            banner.hidden = false;
            byId('bglq-restore-yes').addEventListener('click', function () {
                if (busy || savedId !== null) return;
                restore(data.answers, data.owner);
                banner.hidden = true;
            });
            byId('bglq-restore-no').addEventListener('click', function () {
                C.draftClear(store, DRAFT);
                banner.hidden = true;
            });
        }

        function say(message, isError) {
            status.textContent = message;
            status.classList.toggle('bgl-status-err', !!isError);
        }

        // ------------------------------------------------------------ messages beside the questions

        function clearMessages() {
            Object.keys(LABELS).forEach(function (k) { var e = byId('bglq-err-' + k); if (e) { e.textContent = ''; e.hidden = true; } });
            box.textContent = '';
            box.hidden = true;
            say('', false);
        }

        function listMissing(keys) {
            box.textContent = '';
            box.appendChild(mk('p', { text: 'Answer these to share it:' }));
            var list = box.appendChild(mk('ul', {}));
            keys.forEach(function (k) {
                var link = mk('a', { href: '#' + controlOf(k).id, text: LABELS[k] });
                link.addEventListener('click', function (e) { e.preventDefault(); controlOf(k).focus(); });
                list.appendChild(mk('li', {})).appendChild(link);
            });
            box.appendChild(mk('p', { text: 'Or save it for now and share later.' }));
            box.hidden = false;
            // The list sits just above the first open question, so on a phone both are on screen.
            var first = controlOf(keys[0]);
            var wrap = first.closest ? first.closest('.bgl-field, .bglq-choices') : null;
            if (wrap) wrap.parentNode.insertBefore(box, wrap);
            first.focus({ preventScroll: true });
            if (box.scrollIntoView) box.scrollIntoView({ block: 'start' });
        }

        // The question a server error path belongs to, or null.
        function keyOfPath(path) {
            var a = read(), parts = String(path).split('.'), name = parts[0] === 'core' ? parts[1] : parts[0];
            var map = {
                title: 'title', summary: 'summary', rules_md: 'rules', players_min: 'players', team_structure: 'teams', teams: 'teams',
                lives_mode: 'deaths', lives_note: 'deaths_other', respawn_trigger: a.deaths === 'other' ? 'back' : 'deaths',
                respawn_seconds: 'count', duration_min: 'minutes', duration_max: 'minutes', win_metric: 'win', objectives: a.win === 'other' ? 'win_other' : 'win', modes: 'mode'
            };
            return Object.prototype.hasOwnProperty.call(map, name) ? map[name] : null;
        }

        function showErrors(errors) {
            var rest = [], first = null;
            Object.keys(errors).forEach(function (path) {
                var k = keyOfPath(path), e = k ? byId('bglq-err-' + k) : null;
                if (!e) { rest.push(errors[path]); return; }
                e.textContent = errors[path];
                e.hidden = false;
                if (!first) first = controlOf(k);
            });
            if (first) first.focus();
            say(rest.length ? rest.join(' ') : 'Please fix the highlighted answers.', true);
        }

        // A link in the status line. The answers are kept on the device when `safe`, so following it needs no warning.
        function statusLink(label, path, safe) {
            var link = mk('a', { href: cfg.uir + path, text: label });
            if (safe) link.addEventListener('click', function () { dirty = false; });
            status.appendChild(link);
        }

        // A create or copy that failed. `asked` says the request may have reached the server.
        function failure(r, asked) {
            if (r.errors) { showErrors(r.errors); return; }
            var safe = dirty && kept, note = safe ? ' Your answers are kept on this device.' : '';
            if (r.status === 5) {
                say('Your sign-in has ended. Sign in again, then come back to this page.' + note + ' ', true);
                statusLink('Sign in', 'Login/login', safe);
            } else if (r.network && asked) {
                say('Network problem. It may already be saved: check My games before you try again, so you do not make it twice.' + note + ' ', true);
                statusLink('My games', 'BattleGame/index&scope=mine', safe);
            } else {
                say((r.error || 'Could not save.') + (r.csrf ? note : ''), true);
            }
        }

        // ------------------------------------------------------------ requests

        function post(action, data, retried) {
            var fd = new win.FormData();
            Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
            return win.fetch(cfg.uir + 'BattleGameAjax/' + action, {
                method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': cfg.csrf || '' }
            }).then(function (r) { return r.json(); }).catch(function () { return { status: 1, network: true, error: 'Network problem. Try again.' }; })
                .then(function (r) {
                    var token = C.csrfToken(r);
                    if (token && !retried) { cfg.csrf = token; return post(action, data, true); }
                    return r || { status: 1 };
                });
        }

        // The game exists. Anything typed from here on would not be saved by these buttons, so the questions close.
        function keep(id) {
            savedId = id;
            dirty = false;
            C.draftClear(store, DRAFT);
            setBusy(busy);
        }

        function share() {
            post('set_visibility', { id: savedId, visibility: 'park' }).then(function (r) {
                if (r.status === 0) { leave('BattleGame/game/' + savedId); return; }
                var why = r.status === 5 ? 'Your sign-in has ended. Sign in again.'
                    : (r.problems || []).map(function (p) { return p.message; }).join(' ') || r.error || 'Try again.';
                if (r.errors) {   // a language refusal: each message beside its question, the rest in the status line
                    showErrors(r.errors);
                    why = 'Some of the words are not allowed in a shared game.';   // the filter's own message says "cannot be saved", but it was
                }
                say('Saved, but not shared yet: ' + why + ' ', true);
                statusLink('Open the game', 'BattleGame/game/' + savedId, true);
                if (r.errors) {
                    status.appendChild(mk('span', { text: ' ' }));
                    statusLink('Change the words', 'BattleGame/edit/' + savedId, true);
                }
                setBusy(false);
            });
        }

        // then: 'view' the game, 'share' it with the park, or 'edit' it in the full form.
        function save(then) {
            if (busy) return;
            var a = read();
            clearMessages();
            var gaps = missing(a, then === 'share');
            if (then === 'share' && gaps.length) { listMissing(gaps); return; }
            if (savedId !== null) {
                setBusy(true);
                if (then === 'share') share();
                else leave('BattleGame/' + (then === 'edit' ? 'edit/' : 'game/') + savedId);
                return;
            }
            if (gaps.length) {
                showErrors({ 'core.title': 'Give it a name.' });
                return;
            }
            var o = owner();
            setBusy(true);
            say('Saving...', false);
            post('create', { game: JSON.stringify(toDoc(a, C, cfg.catalog)), owner_type: o.type, owner_id: o.id }).then(function (r) {
                if (r.status !== 0) { setBusy(false); failure(r, true); return; }
                keep(r.id);
                if (then === 'share') share();
                else leave('BattleGame/' + (then === 'edit' ? 'edit/' : 'game/') + r.id);
            });
        }

        // "Add more detail" keeps what was typed: a named game is saved and opened; an unnamed one goes to the full form as
        // its device draft, which offers it back. When that cannot be done, the page's unsaved-changes warning is left on.
        function more() {
            if (busy) return;
            if (savedId !== null || text(read().title) !== '') { save('edit'); return; }
            var o = owner();
            if (dirty && !C.draftRead(store, null) && C.draftWrite(store, null, JSON.stringify(toDoc(read(), C, cfg.catalog)), Date.now())) {
                C.draftClear(store, DRAFT);
                dirty = false;
            }
            page('BattleGame/create/full' + (o.type === 'player' ? '' : '&owner=' + C.ownerKey(o.type, o.id)));
        }

        // ------------------------------------------------------------ start from

        function starter() {
            var id = startSel ? Number(startSel.value) : 0;
            return (cfg.starters || []).filter(function (s) { return s.id === id; })[0] || null;
        }

        function pickStart() {
            var s = starter();
            clearMessages();
            byId('bglq-like').hidden = !s;
            byId('bglq-like-summary').textContent = s ? s.summary : '';
            questions.hidden = !!s;
            byId('bglq-actions').hidden = !!s;
            if (byId('bglq-side')) byId('bglq-side').hidden = !!s;
        }

        var confirmed = false, asking = false;

        function copy() {
            var s = starter();
            if (busy || asking || !s) return;
            if (dirty && !confirmed) {   // the copy leaves this page without what was typed
                var warning = 'What you typed is not part of the copy.';
                if (!win.orkConfirm) {
                    confirmed = true;
                    say(warning + ' Press Make my copy again to drop it.', true);
                    return;
                }
                asking = true;
                win.orkConfirm({ title: 'Drop your answers?', body: warning, confirmLabel: 'Make my copy', cancelLabel: 'Cancel' })
                    .then(function (ok) {
                        asking = false;
                        if (ok) { confirmed = true; copy(); }
                    });
                return;
            }
            var o = owner();
            clearMessages();
            setBusy(true);
            post('copy', { id: s.id, owner_type: o.type, owner_id: o.id }).then(function (r) {
                if (r.status !== 0 || !r.url) { setBusy(false); failure(r, true); return; }
                if (dirty) C.draftClear(store, DRAFT);
                dirty = false;
                win.location.assign(r.url);
            });
        }

        // ------------------------------------------------------------ wiring

        form.addEventListener('submit', function (e) { e.preventDefault(); });
        form.addEventListener('input', function (e) {
            if (e.target !== ownerSel && e.target !== startSel && savedId === null) { dirty = true; confirmed = false; }
            sync();
            writeDraft();
        });
        form.addEventListener('change', function () { sync(); writeDraft(); });
        if (shareBtn) shareBtn.addEventListener('click', function () { save('share'); });
        saveBtn.addEventListener('click', function () { save('view'); });
        moreBtn.addEventListener('click', more);
        if (startSel) {
            startSel.addEventListener('change', pickStart);
            copyBtn.addEventListener('click', copy);
        }
        win.addEventListener('beforeunload', function (e) {
            if (dirty && !busy) { e.preventDefault(); e.returnValue = ''; }
        });
        // Back from the next page: the browser may restore this one with its buttons still off.
        win.addEventListener('pageshow', function (e) { if (e.persisted) setBusy(false); });

        QUESTIONS.forEach(function (q) {
            var row = byId('bglq-ck-' + q), link = row && row.querySelector('a');
            if (link) link.addEventListener('click', function (e) { e.preventDefault(); if (savedId === null) controlOf(q).focus(); });
        });
        var draft = byId('bglq-draft');
        if (draft) draft.hidden = !C.draftRead(store, null);
        offerDraft();
        sync();
        if (startSel) pickStart();
    }

    return { toDoc: toDoc, missing: missing, start: start };
});
