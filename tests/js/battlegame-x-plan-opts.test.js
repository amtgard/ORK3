const test = require('node:test');
const assert = require('node:assert/strict');
const P = require('../../orkui/template/default/script/battlegame-x-plan.js');

const item = (o) => Object.assign({ game_id: 1, title: 'G', minutes: null, default_minutes: 20, default_minutes_max: 35, players: { min: null, max: null }, reeves_min: null, hidden: false }, o);

test('cleanOpts keeps only sane values and defaults the changeover to 5', () => {
  assert.deepEqual(P.cleanOpts(null), { headcount: null, changeover: 5, backups: {} });
  assert.deepEqual(P.cleanOpts('{"headcount":"14","changeover":"8","backups":{"3":true,"x":true,"4":false}}'), { headcount: 14, changeover: 8, backups: { 3: true } });
  assert.equal(P.cleanOpts({ headcount: 0 }).headcount, null);
  assert.equal(P.cleanOpts({ headcount: 5000 }).headcount, null);
  assert.equal(P.cleanOpts({ changeover: 999 }).changeover, 60);
  assert.equal(P.cleanOpts({ changeover: -1 }).changeover, 5);
  assert.equal(P.cleanOpts({ changeover: 0 }).changeover, 0);
  assert.equal(P.cleanOpts('not json').changeover, 5);
});

test('figures: range, default changeover, backup left out, reeves', () => {
  const items = [item({ game_id: 1, reeves_min: 2 }), item({ game_id: 2, reeves_min: 5 }), item({ game_id: 3, minutes: 10, reeves_min: 9 })];
  const f = P.figures(items, {});
  assert.deepEqual([f.low, f.high, f.changeoverMinutes, f.reeves], [20 + 20 + 10 + 10, 35 + 35 + 10 + 10, 10, 9]);
  const g = P.figures(items, { backups: { 3: true }, changeover: 0 });
  assert.deepEqual([g.low, g.high, g.reeves], [40, 70, 5]);
});

test('figures: headcount notes match the server wording, backups are not checked', () => {
  const items = [item({ title: 'Big', players: { min: 20, max: null } }), item({ game_id: 2, title: 'Small', players: { min: 4, max: 10 } }), item({ game_id: 3, title: 'Spare', players: { min: 99, max: null } })];
  const f = P.figures(items, { headcount: 14, backups: { 3: true } });
  assert.deepEqual(f.warnings, ['Big needs 20 or more players; you expect 14', 'Small holds 10 players at most; you expect 14']);
  assert.deepEqual(Object.keys(f.notes), ['0', '1']);
  assert.deepEqual(P.figures(items, {}).warnings, []);
});

test('figures: the four hour warning uses the high end', () => {
  assert.equal(P.figures([item({ default_minutes: 100, default_minutes_max: 241 })], { changeover: 0 }).long, true);
  assert.equal(P.figures([item({ default_minutes: 100, default_minutes_max: 240 })], { changeover: 0 }).long, false);
});

test('rangeText', () => {
  assert.equal(P.rangeText(75, 125), 'About 75 to 125 minutes');
  assert.equal(P.rangeText(75, 75), 'About 1 h 15 min');
});
