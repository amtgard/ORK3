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

test('isPlayLog matches only the library play_log call', () => {
    assert.ok(F.isPlayLog('/ork/BattleGameAjax/play_log'));
    assert.ok(F.isPlayLog('/ork/index.php?Route=BattleGameAjax/play_log'));
    assert.strictEqual(F.isPlayLog('/ork/BattleGameAjax/play_undo'), false);
    assert.strictEqual(F.isPlayLog('/ork/BattleGameXAjax/play_log'), false);
    assert.strictEqual(F.isPlayLog(undefined), false);
});
