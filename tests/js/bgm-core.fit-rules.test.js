// The JS site-conflict rules must give the same answers as PHP's BattleGameFit on the shared cases.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-map/bgm-core.js');

const dir = path.join(__dirname, '..', 'fixtures', 'battlegame-maps');
C.configure(JSON.parse(fs.readFileSync(path.join(dir, 'catalog-map.json'), 'utf8')));
const data = JSON.parse(fs.readFileSync(path.join(dir, 'site-conflicts.json'), 'utf8'));

for (const c of data.cases) {
  test('site conflicts: ' + c.name, () => {
    const got = C.siteConflicts(c.game, c.rules, c.site).map((e) => ({ rule: e.rule, level: e.level }));
    assert.deepEqual(got, c.expect);
    if (c.messages) assert.deepEqual(C.siteConflicts(c.game, c.rules, c.site).map((e) => e.message), c.messages);
  });
}
for (const c of data.ack_cases) {
  test('acks: ' + c.name, () => {
    assert.deepEqual(C.validAcks(c.acks, c.rules).map((a) => a.rule), c.expectValid);
  });
}
test('messages use the site name', () => {
  const c = data.cases[0];
  assert.equal(C.siteConflicts(c.game, c.rules, { name: 'City Park, Field 3' })[0].message, 'This game needs archery. City Park, Field 3 does not allow projectiles.');
  assert.equal(C.siteConflicts(c.game, c.rules)[0].message, 'This game needs archery. This site does not allow projectiles.');
});
test('unackedConflicts keeps only conflicts without an ack', () => {
  const conf = [{ rule: 'no_siege', level: 'conflict' }, { rule: 'max_players', level: 'conflict' }, { rule: 'no_stakes', level: 'adjust' }];
  assert.deepEqual(C.unackedConflicts(conf, [{ rule: 'no_siege', sig: '|' }]).map((c) => c.rule), ['max_players']);
});
test('ruleSignature', () => {
  assert.equal(C.ruleSignature({ value_int: 16, value_text: null }), '16|');
  assert.equal(C.ruleSignature({ value_int: null, value_text: 'after 9' }), '|after 9');
});
