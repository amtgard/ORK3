'use strict';
const test = require('node:test');
const assert = require('node:assert');
const F = require('../../orkui/template/default/script/battlegame-x-feedback.js');

test('a tap sets a choice and a second tap clears it', () => {
    let s = F.blank();
    s = F.toggle(s, 'verdict', 'worked');
    assert.strictEqual(s.verdict, 'worked');
    s = F.toggle(s, 'verdict', 'fine');
    assert.strictEqual(s.verdict, 'fine');
    s = F.toggle(s, 'verdict', 'fine');
    assert.strictEqual(s.verdict, '');
});

test('toggle does not change the state it is given', () => {
    const a = F.blank();
    F.toggle(a, 'balanced', 'yes');
    assert.strictEqual(a.balanced, '');
});

test('payload keeps digits of the minutes only and caps the note', () => {
    const p = F.payload(7, { verdict: 'worked', balanced: '', minutes: ' 2a5 min', note: 'x'.repeat(300) });
    assert.deepStrictEqual([p.play_id, p.verdict, p.balanced, p.minutes, p.note.length], [7, 'worked', '', '25', 200]);
});

test('fromServer fills a blank entry and tolerates null', () => {
    assert.deepStrictEqual(F.fromServer(null), F.blank());
    assert.deepStrictEqual(F.fromServer({ verdict: 'fine', balanced: null, minutes: 30, note: 'n' }), { verdict: 'fine', balanced: '', minutes: '30', note: 'n' });
});

test('the game page uses the play_logged slot and nothing wraps fetch (review M6)', () => {
    const handlers = {};
    const fetchBefore = () => 'original';
    const win = { document: {}, fetch: fetchBefore, BglConfig: { uir: '/ork/', csrf: 't' }, BglSlots: { register: (n, fn) => { handlers[n] = fn; } } };
    F.start(win);
    assert.strictEqual(win.fetch, fetchBefore, 'window.fetch is left alone');
    assert.strictEqual(typeof handlers.play_logged, 'function');
    assert.strictEqual(F.isPlayLog, undefined);
    let touched = 0;
    const host = { appendChild() { touched++; }, querySelector() { return null; } };
    handlers.play_logged({ play_id: 4 }, host);
    handlers.play_logged({ csrf: 't' }, host);
    assert.strictEqual(touched, 0, 'no token or no play id: nothing is drawn');
});


test('prefillMinutes offers the runner time as whole minutes from 1 to 600, else nothing', () => {
    assert.strictEqual(F.prefillMinutes(24), '24');
    assert.strictEqual(F.prefillMinutes(24.6), '25');
    assert.strictEqual(F.prefillMinutes(0), '');
    assert.strictEqual(F.prefillMinutes(601), '');
    assert.strictEqual(F.prefillMinutes(null), '');
    assert.strictEqual(F.prefillMinutes('abc'), '');
});
