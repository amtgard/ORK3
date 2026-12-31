// The schedule item form lives inline in revised.js and Eventnew_index.tpl, so
// these tests cut the pieces under test out of the source and run them.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '../../orkui/template/revised-frontend');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const REVISED = read('script/revised.js');
const TPL = read('Eventnew_index.tpl');

function slice(src, from, to) {
    const a = src.indexOf(from);
    const b = src.indexOf(to, a);
    assert.ok(a >= 0 && b > a, 'source markers not found: ' + from);
    return src.slice(a, b);
}

function fakeEl(props) {
    const listeners = {};
    const attrs = {};
    return Object.assign({
        value: '', innerHTML: '', textContent: '', disabled: false, style: {},
        addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); },
        fire(type) { (listeners[type] || []).forEach((fn) => fn({ target: this })); },
        setAttribute(k, v) { attrs[k] = String(v); },
        getAttribute(k) { return k in attrs ? attrs[k] : null; },
        removeAttribute(k) { delete attrs[k]; },
        focus() {},
        insertAdjacentHTML() {},
    }, props || {});
}

// The submit handler and the form's input/change listeners, over fake fields.
function form(values) {
    const els = {};
    const gid = (id) => els[id] || (els[id] = fakeEl());
    Object.keys(values || {}).forEach((id) => { gid(id).value = values[id]; });
    gid('ev-schedule-modal').style.display = 'flex';
    const opened = [];
    const ctx = {
        gid,
        window: {},
        document: { querySelectorAll: () => [] },
        EvConfig: { uir: '', eventId: 1, detailId: 2 },
        EV_CATEGORIES: { Other: { icon: '', color: '', bg: '', bgDark: '' } },
        EV_SCHED_CHANGED_ELSEWHERE: 'changed',
        evSchedLeads: [],
        evSchedCanonicalLocation: (v) => v,
        evSchedLocCellHtml: () => '',
        evSchedLeadsCell: () => '',
        evFmtTime: (v) => v,
        escHtmlSch: (v) => String(v),
        evBuildScheduleFilters() {},
        evCloseScheduleModal() { gid('ev-schedule-modal').style.display = 'none'; },
        FormData: class { append() {} },
        fetch: () => Promise.resolve({
            json: () => Promise.resolve({ status: 0, schedule: {
                EventScheduleId: 5, Title: 'T', StartTime: '2026-06-01 17:00:00', EndTime: '2026-06-01 18:00:00',
                Location: '', Description: '', Category: 'Other',
            } }),
        }),
    };
    ctx.window.evOpenScheduleModal = () => opened.push('add');
    ctx.window.evOpenScheduleEditModal = () => {};
    vm.createContext(ctx);
    vm.runInContext(slice(REVISED, '// Dirty-tracking so', 'function _evSchedDoClose'), ctx);
    // The wrappers above replace the opener; count what reaches the one underneath.
    vm.runInContext(slice(REVISED, 'window.evSubmitSchedule = function(postAction) {', 'window.evBuildScheduleFilters = function'), ctx);
    return { ctx, gid, opened };
}

const FILLED = {
    'ev-sched-title': 'Feast', 'ev-sched-start': '2026-06-01T17:00', 'ev-sched-end': '2026-06-01T18:00', 'ev-sched-mode': 'add',
};
const settle = () => new Promise((r) => setTimeout(r, 0));

test('Save and Create New opens a blank form after the save', async () => {
    const f = form(FILLED);
    f.ctx.window.evSubmitSchedule('new');
    await settle();
    assert.equal(f.opened.length, 1);
});

test('Save and Create Similar and Save and Close keep the fields', async () => {
    for (const action of ['similar', 'close']) {
        const f = form(FILLED);
        f.ctx.window.evSubmitSchedule(action);
        await settle();
        assert.equal(f.opened.length, 0, action);
    }
});

test('Save and Create New does not reopen a form closed while saving', async () => {
    const f = form(FILLED);
    f.ctx.window.evSubmitSchedule('new');
    f.gid('ev-schedule-modal').style.display = 'none';
    await settle();
    assert.equal(f.opened.length, 0);
});

test('a missing-field message goes away when a field is edited', () => {
    for (const type of ['input', 'change']) {
        const f = form({ 'ev-sched-mode': 'add' });
        f.ctx.window.evSubmitSchedule('close');
        assert.equal(f.gid('ev-sched-error').style.display, 'block');
        f.gid('ev-schedule-modal').fire(type);
        assert.equal(f.gid('ev-sched-error').style.display, 'none', type);
    }
});

test('a refusal from the server stays while the form is edited', async () => {
    const f = form(FILLED);
    f.ctx.fetch = () => Promise.resolve({ json: () => Promise.resolve({ status: 1, error: 'No.' }) });
    // An earlier missing-field message must not mark the server's one as removable.
    f.gid('ev-sched-title').value = '';
    f.ctx.window.evSubmitSchedule('close');
    f.gid('ev-sched-title').value = 'Feast';
    f.ctx.window.evSubmitSchedule('close');
    await settle();
    f.gid('ev-schedule-modal').fire('input');
    assert.equal(f.gid('ev-sched-error').style.display, 'block');
});

// The template's picker sync, over fake Flatpickr instances.
function sync(mode, start, end) {
    const picker = (value) => {
        const el = { value };
        el._flatpickr = {
            selectedDates: [],
            setDate(d) {
                const date = d ? new Date(d) : null;
                this.selectedDates = date ? [date] : [];
                if (date) {
                    const p = (n) => String(n).padStart(2, '0');
                    el.value = `${date.getFullYear()}-${p(date.getMonth() + 1)}-${p(date.getDate())}T${p(date.getHours())}:${p(date.getMinutes())}`;
                }
            },
        };
        return el;
    };
    const els = { 'ev-sched-start': picker(start), 'ev-sched-end': picker(end), 'ev-sched-mode': { value: mode } };
    const ctx = { document: { getElementById: (id) => els[id] } };
    vm.createContext(ctx);
    vm.runInContext(slice(TPL, 'function _snap5(', '// Expose for any other open paths'), ctx);
    ctx._schedFpSyncFromValue();
    return [els['ev-sched-start'].value, els['ev-sched-end'].value];
}

test('opening a saved item leaves its times as stored', () => {
    assert.deepEqual(sync('edit', '2026-06-01T17:04', '2026-06-01T21:19'), ['2026-06-01T17:04', '2026-06-01T21:19']);
});

test('a new item still starts on a 5-minute mark', () => {
    assert.deepEqual(sync('add', '2026-06-01T06:32', '2026-06-01T07:32'), ['2026-06-01T06:35', '2026-06-01T07:35']);
});

test('the location suggestions keep a name that is a word of the language itself', () => {
    const src = slice(REVISED, 'function distinctLocations()', 'function pick(value)');
    const EvConfig = { schedule: ['constructor', 'Tavern', 'constructor', ''].map((Location) => ({ Location })) };
    const out = vm.runInNewContext(src + '; distinctLocations();', { EvConfig });
    assert.deepEqual(Array.from(out), ['constructor', 'Tavern']);
});

test("closing right after a save does not ask to discard, unless something was typed meanwhile", async () => {
    for (const typedMeanwhile of [false, true]) {
        const f = form(FILLED);
        f.gid('ev-schedule-modal').fire('input');
        f.ctx.window.evSubmitSchedule('similar');
        if (typedMeanwhile) f.gid('ev-schedule-modal').fire('input');
        await settle();
        assert.equal(f.ctx._evSchedDirty, typedMeanwhile);
    }
});

test('the remove confirm names the schedule item, from the row and from the form', () => {
    const asked = [];
    const row = { getAttribute: (k) => (k === 'data-title' ? 'Archery Tourney' : null) };
    const del = { closest: (s) => (s === 'tr' ? row : null) };
    const ctx = {
        window: {},
        gid: () => ({ value: '5' }),
        document: { querySelector: (s) => (s === 'tr[data-schedule-id="5"]' ? row : null) },
        orkConfirm: (message) => asked.push(message),
    };
    vm.runInNewContext(slice(REVISED, 'function evScheduleRemoveQuestion', '// cb (optional): { onDone'), ctx);
    ctx.window.evRemoveSchedule(del, 5);
    ctx.window.evDeleteScheduleFromModal();
    assert.deepEqual(asked, ["Remove 'Archery Tourney' from the schedule?", "Remove 'Archery Tourney' from the schedule?"]);
    ctx.window.evRemoveSchedule(null, 5);
    assert.equal(asked[2], 'Remove this schedule item?');
});
