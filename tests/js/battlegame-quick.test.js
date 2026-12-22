'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..', '..');
const C = require(path.join(root, 'orkui/template/default/script/battlegame-core.js'));
const Q = require(path.join(root, 'orkui/template/default/script/battlegame-quick.js'));
const cat = JSON.parse(fs.readFileSync(path.join(root, 'tests/fixtures/battlegames/catalog.json'), 'utf8'));
const fixture = JSON.parse(fs.readFileSync(path.join(root, 'tests/fixtures/battlegames/quick-docs.json'), 'utf8'));

const OTHER_KINDS = ['multi_team', 'many_small_teams', 'vip', 'predator_prey', 'pve_roles', 'dynamic_switching', 'cooperative'];
const TRIGGERS = ['instant', 'next_round', 'on_reset', 'killer_killed', 'leader_event', 'objective_event', 'prison_rescue', 'none'];
const WINS = ['last', 'flag', 'points', 'hold', 'other'];

function answers(extra) {
    return Object.assign({
        title: 'Flag run', summary: 'Take the other flag.', rules: 'Bring it home.', players: '10',
        teams: 'two', deaths: 'one', win: 'flag', mode: 'militia'
    }, extra);
}
function withWin(win) { return win === 'other' ? { win, win_other: 'Ring the bell.' } : { win }; }

function combos() {
    const out = [];
    const teams = [{ teams: 'two' }, { teams: 'ffa' }, { teams: 'attack' }, { teams: 'other', teams_kind: 'multi_team' }];
    const deaths = [{ deaths: 'one' }, { deaths: 'count', count: '30' }, { deaths: 'other', deaths_other: 'At the next round.', back: 'next_round' }];
    teams.forEach(t => deaths.forEach(d => WINS.forEach(w => out.push(answers(Object.assign({}, t, d, withWin(w)))))));
    OTHER_KINDS.forEach(kind => TRIGGERS.forEach(back => out.push(answers({
        teams: 'other', teams_kind: kind, deaths: 'other', deaths_other: 'As the reeve says.', back, win: 'last'
    }))));
    return out;
}

test('every combination can be shared', () => {
    const all = combos();
    assert.strictEqual(all.length, 116);
    all.forEach(a => {
        const doc = Q.toDoc(a, C, cat);
        const tag = JSON.stringify(a);
        assert.deepStrictEqual(C.shareProblems(doc), [], tag);
        assert.deepStrictEqual(C.consistencyErrors(doc.core, doc.modes), {}, tag);
        assert.deepStrictEqual(C.consistencyWarnings(doc, cat), [], tag);
        assert.deepStrictEqual(Q.missing(a, true), [], tag);
    });
});

const TEAMS = [
    { key: 'n1', name: 'Team 1', color: 'red', side: 'team', size_mode: 'unstated' },
    { key: 'n2', name: 'Team 2', color: 'blue', side: 'team', size_mode: 'unstated' }
];
function goal(type, params) { return [{ key: 'n3', type, role: 'win', team_id: null, label: '', params }]; }

test('a two team flag game, exactly', () => {
    assert.deepStrictEqual(Q.toDoc(answers({ title: '  Flag run  ' }), C, cat), {
        core: {
            title: 'Flag run', summary: 'Take the other flag.', rules_md: 'Bring it home.', players_min: 10, count_basis: 'total',
            team_structure: 'two_team', lives_mode: 'single', respawn_trigger: 'none'
        },
        modes: [{ mode: 'militia', fit: 'designed' }],
        objectives: goal('capture_flag', { flags_per_team: null, own_flag_home: null }),
        teams: TEAMS
    });
});

test('a free for all with a count and points, exactly: no score rule and no respawn place', () => {
    const doc = Q.toDoc(answers({ teams: 'ffa', deaths: 'count', count: '45', win: 'points', mode: 'other', mode_kind: 'scenario' }), C, cat);
    assert.deepStrictEqual(doc, {
        core: {
            title: 'Flag run', summary: 'Take the other flag.', rules_md: 'Bring it home.', players_min: 10, count_basis: 'total',
            team_structure: 'free_for_all', lives_mode: 'unlimited', respawn_trigger: 'count', respawn_seconds: 45
        },
        modes: [{ mode: 'scenario', fit: 'designed' }],
        objectives: goal('custom', { description: 'Score more points than the other side.' }),
        teams: []
    });
});

test('the Other answers, exactly; roles are not sent', () => {
    const doc = Q.toDoc(answers({
        teams: 'other', teams_kind: 'vip', deaths: 'other', deaths_other: ' When the bell rings. ', back: 'leader_event',
        win: 'other', win_other: ' Hold the bell. '
    }), C, cat);
    assert.strictEqual(doc.core.team_structure, 'vip');
    assert.strictEqual(doc.core.lives_mode, 'custom');
    assert.strictEqual(doc.core.lives_note, 'When the bell rings.');
    assert.strictEqual(doc.core.respawn_trigger, 'leader_event');
    assert.strictEqual(doc.core.win_metric, undefined);
    assert.deepStrictEqual(doc.objectives, goal('custom', { description: 'Hold the bell.' }));
    assert.deepStrictEqual(doc.teams, []);
    assert.strictEqual(doc.roles, undefined);
});

test('last standing and hold a place claim no scope, zone count or scoring', () => {
    const last = Q.toDoc(answers({ win: 'last' }), C, cat);
    assert.strictEqual(last.core.win_metric, 'last_standing');
    assert.deepStrictEqual(last.objectives, goal('elimination', { scope: null }));
    assert.strictEqual(Q.toDoc(answers({ win: 'last', teams: 'ffa' }), C, cat).objectives[0].type, 'last_player_standing');
    const hold = Q.toDoc(answers({ win: 'hold' }), C, cat);
    assert.strictEqual(hold.core.win_metric, undefined);
    assert.deepStrictEqual(hold.objectives, goal('timed_hold', { zones: null, scoring: null }));
});

test('Attack and defend makes its two sides; the other kinds make none', () => {
    assert.deepStrictEqual(Q.toDoc(answers({ teams: 'attack' }), C, cat).teams.map(t => [t.name, t.color, t.side, t.size_mode]),
        [['Attackers', 'red', 'attackers', 'unstated'], ['Defenders', 'blue', 'defenders', 'unstated']]);
    OTHER_KINDS.forEach(k => assert.deepStrictEqual(Q.toDoc(answers({ teams: 'other', teams_kind: k }), C, cat).teams, [], k));
});

test('two teams never claim an even split nobody chose; a team row without a split still reads as even', () => {
    const d = Q.toDoc(answers(), C, cat);
    assert.match(C.summaryLine(d.core, d.modes, d.teams, d.objectives, cat), /· 2 teams ·/);
    assert.match(C.summaryLine(d.core, d.modes, [{}, {}], d.objectives, cat), /· 2 even teams ·/);
});

test('Ditch says no archery, as the catalogue does; the other modes say nothing unless ticked', () => {
    assert.strictEqual(cat.MODE_DEFAULTS.ditch.projectiles, 'none');
    Object.keys(cat.MODES).forEach(m => {
        const a = ['ditch', 'militia', 'full_class_no_magic', 'full_class'].includes(m) ? { mode: m } : { mode: 'other', mode_kind: m };
        assert.strictEqual(Q.toDoc(answers(a), C, cat).core.projectiles, m === 'ditch' ? 'none' : undefined, m);
    });
    assert.strictEqual(Q.toDoc(answers({ no_archery: true }), C, cat).core.projectiles, 'none');
});

test('the optional answers are stored only when given', () => {
    const c = Q.toDoc(answers({ minutes: '20', newcomers: true, youth: true }), C, cat).core;
    assert.deepStrictEqual([c.duration_min, c.duration_max, c.newcomer_ok, c.youth_ok], [20, 20, 1, 1]);
    const none = Q.toDoc(answers({ minutes: '', newcomers: false, youth: false }), C, cat).core;
    ['duration_min', 'duration_max', 'newcomer_ok', 'youth_ok', 'projectiles'].forEach(k => assert.ok(!(k in none), k));
});

test('unanswered questions leave their fields out', () => {
    assert.deepStrictEqual(Q.toDoc({ title: 'Only a name' }, C, cat),
        { core: { title: 'Only a name', count_basis: 'total' }, modes: [], objectives: [], teams: [] });
    const partial = Q.toDoc({ title: 'x', teams: 'other', deaths: 'other', win: 'other', mode: 'other' }, C, cat);
    assert.deepStrictEqual(partial, { core: { title: 'x', count_basis: 'total', lives_mode: 'custom' }, modes: [], objectives: [], teams: [] });
});

test('saving needs only a name', () => {
    assert.deepStrictEqual(Q.missing({ title: '' }), ['title']);
    assert.deepStrictEqual(Q.missing({ title: '  ' }), ['title']);
    assert.deepStrictEqual(Q.missing({ title: 'x' }), []);
    assert.deepStrictEqual(Q.missing(answers()), []);
});

test('sharing lists every unanswered question in page order', () => {
    assert.deepStrictEqual(Q.missing({}, true), ['title', 'summary', 'rules', 'players', 'teams', 'deaths', 'win', 'mode']);
    assert.deepStrictEqual(Q.missing(answers(), true), []);
    assert.deepStrictEqual(Q.missing({ title: 'x', teams: 'other', deaths: 'other', win: 'other', mode: 'other' }, true),
        ['summary', 'rules', 'players', 'teams_kind', 'deaths_other', 'back', 'win_other', 'mode_kind']);
    assert.deepStrictEqual(Q.missing(answers({ deaths: 'count', count: '' }), true), ['count']);
});

test('quick-docs.json is what toDoc makes', () => {
    assert.ok(fixture.length >= 116);
    fixture.forEach(row => assert.deepStrictEqual(Q.toDoc(row.answers, C, cat), row.doc, JSON.stringify(row.answers)));
});

// ------------------------------------------------------------------ the page, with a small fake DOM and a stub fetch

function el(id, extra) {
    const listeners = {};
    return Object.assign({
        id, value: '', checked: false, hidden: false, disabled: false, children: [], attrs: {}, _text: '',
        get textContent() { return this._text + this.children.map(c => c.textContent).join(''); },
        set textContent(v) { this._text = String(v); this.children = []; },
        classList: { set: new Set(), toggle(n, on) { if (on) this.set.add(n); else this.set.delete(n); }, add(n) { this.set.add(n); }, contains(n) { return this.set.has(n); } },
        appendChild(c) { this.children.push(c); return c; },
        setAttribute(k, v) { this.attrs[k] = String(v); },
        getAttribute(k) { return this.attrs[k]; },
        removeAttribute(k) { delete this.attrs[k]; },
        addEventListener(t, f) { (listeners[t] = listeners[t] || []).push(f); },
        fire(t, ev) { (listeners[t] || []).forEach(f => f(Object.assign({ target: this, preventDefault() {} }, ev || {}))); },
        focus() { this.focused = true; },
        querySelector() { return null; }
    }, extra || {});
}

function storage(seed) {
    const data = Object.assign({}, seed);
    return { data, getItem: k => (k in data ? data[k] : null), setItem(k, v) { data[k] = String(v); }, removeItem(k) { delete data[k]; } };
}

function page(respond, opts) {
    opts = opts || {};
    const byId = {};
    const add = (id, extra) => (byId[id] = el(id, extra));
    ['bglq-form', 'bglq-questions', 'bglq-title', 'bglq-summary', 'bglq-rules', 'bglq-players', 'bglq-teams-kind', 'bglq-count',
        'bglq-deaths-other', 'bglq-back', 'bglq-win-other', 'bglq-mode-kind', 'bglq-share', 'bglq-save', 'bglq-more', 'bglq-status',
        'bglq-missing', 'bglq-actions', 'bglq-restore', 'bglq-restore-text', 'bglq-restore-yes', 'bglq-restore-no'].forEach(id => add(id));
    add('bglq-questions');
    const radios = {
        teams: ['two', 'ffa', 'attack', 'other'], deaths: ['one', 'count', 'other'],
        win: WINS, mode: ['ditch', 'militia', 'full_class_no_magic', 'full_class', 'other']
    };
    Object.keys(radios).forEach(n => radios[n].forEach(v => add('bglq-r-' + n + '-' + v, { value: v })));
    const calls = [];
    const win = {
        BglCore: C,
        BglConfig: { uir: 'index.php?Route=', csrf: 'tok', catalog: cat, owners: opts.owners || [{ type: 'player', id: 7, label: 'Me' }], home_park: { id: 3, name: 'Park' }, starters: opts.starters || [], preset_owner: opts.preset || null },
        document: { getElementById: id => byId[id] || null, createElement: tag => el('', { tag }) },
        localStorage: opts.store || storage(),
        location: { href: '', assign(u) { this.href = u; } },
        addEventListener(t, f) { if (t === 'beforeunload') this.unload = f; },
        orkConfirm: opts.orkConfirm,
        FormData: class { constructor() { this.f = {}; } append(k, v) { this.f[k] = v; } },
        fetch(url, opts) {
            const action = url.split('/').pop();
            calls.push({ action, data: opts.body.f });
            return Promise.resolve(respond(action, calls.length)).then(body => ({ json: () => body }));
        }
    };
    const fill = () => {
        byId['bglq-title'].value = 'Flag run';
        byId['bglq-summary'].value = 'Take the other flag.';
        byId['bglq-rules'].value = 'Bring it home.';
        byId['bglq-players'].value = '10';
        ['bglq-r-teams-two', 'bglq-r-deaths-one', 'bglq-r-win-flag', 'bglq-r-mode-militia'].forEach(id => { byId[id].checked = true; });
        byId['bglq-form'].fire('input');
    };
    if (opts.owners) add('bglq-owner', { value: opts.owner });
    if (opts.starters) ['bglq-start', 'bglq-copy', 'bglq-like', 'bglq-like-summary'].forEach(id => add(id));
    Q.start(win);
    const warns = () => { let stopped = false; win.unload({ preventDefault() { stopped = true; } }); return stopped; };
    return { win, byId, calls, fill, warns, store: win.localStorage };
}
const settle = () => new Promise(r => setTimeout(r, 10));

test('two clicks on Save and share before the first answer make one create', async () => {
    const p = page(a => (a === 'create' ? { status: 0, id: 41, rev: 1 } : { status: 0 }));
    p.fill();
    p.byId['bglq-share'].fire('click');
    p.byId['bglq-share'].fire('click');
    p.byId['bglq-save'].fire('click');
    assert.strictEqual(p.byId['bglq-share'].disabled, true);
    await settle();
    assert.deepStrictEqual(p.calls.map(c => c.action), ['create', 'set_visibility']);
    assert.strictEqual(p.calls[0].data.owner_type, 'player');
    assert.strictEqual(JSON.parse(p.calls[0].data.game).core.title, 'Flag run');
    assert.deepStrictEqual([p.calls[1].data.id, p.calls[1].data.visibility], [41, 'park']);
    assert.strictEqual(p.win.location.href, 'index.php?Route=BattleGame/game/41');
});

test('saved but not shared: no second create, a way to the game, and retry only shares', async () => {
    let fail = true;
    const p = page(a => {
        if (a === 'create') return { status: 0, id: 41, rev: 1 };
        return fail ? { status: 1, error: 'Network problem.' } : { status: 0 };
    });
    p.fill();
    p.byId['bglq-share'].fire('click');
    await settle();
    const status = p.byId['bglq-status'];
    assert.ok(status.textContent.startsWith('Saved, but not shared yet: Network problem.'), status.textContent);
    const link = status.children.find(c => c.textContent === 'Open the game');
    assert.ok(link);
    assert.strictEqual(link.href, 'index.php?Route=BattleGame/game/41');
    assert.strictEqual(p.byId['bglq-share'].disabled, false);
    assert.strictEqual(p.byId['bglq-questions'].disabled, true, 'typing now would be lost, so the questions are closed');
    fail = false;
    p.byId['bglq-share'].fire('click');
    await settle();
    assert.deepStrictEqual(p.calls.map(c => c.action), ['create', 'set_visibility', 'set_visibility']);
    assert.strictEqual(p.win.location.href, 'index.php?Route=BattleGame/game/41');
});

test('a failed create keeps the answers and frees the buttons', async () => {
    const p = page(() => ({ status: 1, error: 'No.' }));
    p.fill();
    p.byId['bglq-share'].fire('click');
    await settle();
    assert.strictEqual(p.byId['bglq-title'].value, 'Flag run');
    assert.strictEqual(p.byId['bglq-r-win-flag'].checked, true);
    ['bglq-share', 'bglq-save', 'bglq-more'].forEach(id => assert.strictEqual(p.byId[id].disabled, false, id));
    assert.strictEqual(p.byId['bglq-status'].textContent, 'No.');
    assert.strictEqual(p.win.location.href, '');
});

test('a refused token is retried once with the fresh one', async () => {
    const p = page((a, n) => (n === 1 ? { status: 3, csrf: true, csrf_token: 'fresh' } : { status: 0, id: 5 }));
    p.fill();
    p.byId['bglq-save'].fire('click');
    await settle();
    assert.deepStrictEqual(p.calls.map(c => c.action), ['create', 'create']);
    assert.strictEqual(p.win.BglConfig.csrf, 'fresh');
    assert.strictEqual(p.win.location.href, 'index.php?Route=BattleGame/game/5');
});

test('Save and share with something missing lists it and posts nothing', async () => {
    const p = page(() => ({ status: 0, id: 1 }));
    p.byId['bglq-title'].value = 'Only a name';
    p.byId['bglq-share'].fire('click');
    await settle();
    assert.strictEqual(p.calls.length, 0);
    const box = p.byId['bglq-missing'];
    assert.strictEqual(box.hidden, false);
    assert.ok(box.textContent.includes('Answer these to share it:'));
    assert.ok(box.textContent.includes('Or save it for now and share later.'));
    assert.strictEqual(p.byId['bglq-summary'].focused, true);
});

test('Add more detail: a name saves and opens the form, none opens the full form', async () => {
    // nothing typed: nothing is kept
    const p = page(() => ({ status: 0, id: 9 }));
    p.byId['bglq-more'].fire('click');
    await settle();
    assert.strictEqual(p.win.location.href, 'index.php?Route=BattleGame/create/full');
    const q = page(() => ({ status: 0, id: 9 }));
    q.byId['bglq-title'].value = 'Named';
    q.byId['bglq-more'].fire('click');
    await settle();
    assert.strictEqual(q.win.location.href, 'index.php?Route=BattleGame/edit/9');
});

const PARKS = [{ type: 'player', id: 7, label: 'Me' }, { type: 'park', id: 3, label: 'Park' }];
const COPY = [{ id: 2, title: 'Flag', summary: 'S.' }];

test('typing keeps a device draft; it is offered and restored on return, and cleared by a create', async () => {
    const store = storage();
    const first = page(() => ({ status: 0, id: 1 }), { store, owners: PARKS, owner: 'park:3' });
    first.fill();
    assert.ok(store.data['bgl-draft-quick']);
    const back = page(() => ({ status: 0, id: 8 }), { store, owners: PARKS, owner: 'player:0' });
    assert.strictEqual(back.byId['bglq-restore'].hidden, false);
    assert.ok(back.byId['bglq-restore-text'].textContent.startsWith('You have unsaved answers from '));
    back.byId['bglq-restore-yes'].fire('click');
    assert.strictEqual(back.byId['bglq-title'].value, 'Flag run');
    assert.strictEqual(back.byId['bglq-r-win-flag'].checked, true);
    assert.strictEqual(back.byId['bglq-owner'].value, 'park:3');
    assert.strictEqual(back.warns(), true);
    back.byId['bglq-save'].fire('click');
    await settle();
    assert.strictEqual(store.data['bgl-draft-quick'], undefined);
});

test('the questions are closed while a create runs and open again when it fails', async () => {
    const p = page(() => ({ status: 1, error: 'No.' }), { owners: PARKS, owner: 'player:0' });
    p.fill();
    p.byId['bglq-save'].fire('click');
    assert.strictEqual(p.byId['bglq-questions'].disabled, true);
    assert.strictEqual(p.byId['bglq-owner'].disabled, true);
    await settle();
    assert.strictEqual(p.byId['bglq-questions'].disabled, false);
    assert.strictEqual(p.byId['bglq-owner'].disabled, false);
});

test('a network failure on create says to check My games first; an ended sign-in says to sign in, answers kept', async () => {
    const net = page(() => Promise.reject(new Error('offline')));
    net.fill();
    net.byId['bglq-save'].fire('click');
    await settle();
    const said = net.byId['bglq-status'].textContent;
    assert.ok(said.includes('check My games before you try again'), said);
    assert.ok(said.includes('Your answers are kept on this device.'), said);
    const out = page(() => ({ status: 5, error: 'Not logged in.' }));
    out.fill();
    out.byId['bglq-save'].fire('click');
    await settle();
    assert.ok(out.byId['bglq-status'].textContent.includes('Sign in again'));
    assert.ok(out.byId['bglq-status'].textContent.includes('Your answers are kept on this device.'));
    assert.ok(out.store.data['bgl-draft-quick']);
});

test('a language refusal at sharing shows beside its question', async () => {
    const p = page(a => (a === 'create' ? { status: 0, id: 4 } : { status: 1, error: 'Watch the language.', errors: { 'core.summary': 'Watch the language.' } }));
    p.byId['bglq-err-summary'] = el('bglq-err-summary', { hidden: true });
    p.fill();
    p.byId['bglq-share'].fire('click');
    await settle();
    assert.strictEqual(p.byId['bglq-err-summary'].hidden, false);
    assert.strictEqual(p.byId['bglq-err-summary'].textContent, 'Watch the language.');
    const status = p.byId['bglq-status'];
    assert.ok(status.textContent.startsWith('Saved, but not shared yet: Some of the words are not allowed'), status.textContent);
    assert.strictEqual(status.children.find(c => c.textContent === 'Change the words').href, 'index.php?Route=BattleGame/edit/4');
});

test('Add more detail without a name hands the typed answers to the full form, with the chosen owner', async () => {
    const p = page(() => ({ status: 0 }), { owners: PARKS, owner: 'park:3' });
    p.byId['bglq-summary'].value = 'Take the other flag.';
    p.byId['bglq-form'].fire('input');
    p.byId['bglq-more'].fire('click');
    assert.strictEqual(p.win.location.href, 'index.php?Route=BattleGame/create/full&owner=park:3');
    assert.strictEqual(JSON.parse(C.draftRead(p.store, null).doc).core.summary, 'Take the other flag.');
    assert.strictEqual(p.store.data['bgl-draft-quick'], undefined);
    assert.strictEqual(p.warns(), false);
    // The owner chosen, not the one the link preset.
    const mine = page(() => ({ status: 0 }), { owners: PARKS, owner: 'player:0', preset: { type: 'park', id: 3 } });
    mine.byId['bglq-more'].fire('click');
    assert.strictEqual(mine.win.location.href, 'index.php?Route=BattleGame/create/full');
});

test('Add more detail never overwrites an older full-form draft: the warning stays on', () => {
    const store = storage();
    C.draftWrite(store, null, '{"core":{"title":"Older"}}', 1);
    const p = page(() => ({ status: 0 }), { store });
    p.byId['bglq-summary'].value = 'New words.';
    p.byId['bglq-form'].fire('input');
    p.byId['bglq-more'].fire('click');
    assert.strictEqual(C.draftRead(store, null).doc, '{"core":{"title":"Older"}}');
    assert.ok(store.data['bgl-draft-quick']);
    assert.strictEqual(p.warns(), true);
});

test('Make my copy after typing asks first; without typing it does not', async () => {
    const asked = [];
    let answer = false;
    const p = page(() => ({ status: 0, url: 'u' }), { starters: COPY, orkConfirm: o => { asked.push(o); return Promise.resolve(answer); } });
    p.byId['bglq-start'].value = '2';
    p.fill();
    p.byId['bglq-copy'].fire('click');
    await settle();
    assert.strictEqual(asked.length, 1);
    assert.strictEqual(p.calls.length, 0);
    answer = true;
    p.byId['bglq-copy'].fire('click');
    await settle();
    assert.deepStrictEqual(p.calls.map(c => c.action), ['copy']);
    const clean = page(() => ({ status: 0, url: 'u' }), { starters: COPY, orkConfirm: () => { throw new Error('asked'); } });
    clean.byId['bglq-start'].value = '2';
    clean.byId['bglq-copy'].fire('click');
    await settle();
    assert.strictEqual(clean.win.location.href, 'u');
});
