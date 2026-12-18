// Phase 11: the owner helpers of the battle game form and page (pure; no DOM).
const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/default/script/battlegame-core.js');

test('ownerKey names a park or kingdom and falls back to the player', () => {
  assert.equal(C.ownerKey('park', 12), 'park:12');
  assert.equal(C.ownerKey('kingdom', '3'), 'kingdom:3');
  assert.equal(C.ownerKey('player', 99), 'player:0');
  assert.equal(C.ownerKey('park', 0), 'park:0');
  assert.equal(C.ownerKey(null, null), 'player:0');
});

test('parseOwnerKey takes only a well-formed park or kingdom', () => {
  assert.deepEqual(C.parseOwnerKey('park:12'), { type: 'park', id: 12 });
  assert.deepEqual(C.parseOwnerKey('kingdom:3'), { type: 'kingdom', id: 3 });
  for (const bad of ['', null, undefined, 'park:0', 'park:-1', 'park:01', 'planet:4', 'player:5', 'park:1;DROP', 'park:12345678901', 'PARK:1', ' park:1']) {
    assert.deepEqual(C.parseOwnerKey(bad), { type: 'player', id: 0 }, String(bad));
  }
});

test('ownerKey and parseOwnerKey round-trip', () => {
  for (const [t, i] of [['park', 1], ['park', 4000000000], ['kingdom', 7]]) {
    assert.deepEqual(C.parseOwnerKey(C.ownerKey(t, i)), { type: t, id: i });
  }
});

test('ownerBadge says who keeps the game', () => {
  assert.equal(C.ownerBadge({ type: 'park', label: 'Mill Park' }), 'Mill Park (park)');
  assert.equal(C.ownerBadge({ type: 'kingdom', label: 'Crystal Groves' }), 'Crystal Groves (kingdom)');
  assert.equal(C.ownerBadge({ type: 'player', label: 'Sir Bob' }), 'Sir Bob');
  assert.equal(C.ownerBadge({ type: 'player', persona: 'Old Persona' }), 'Old Persona');
  assert.equal(C.ownerBadge({ type: 'park', label: '' }), 'A park (park)');
  assert.equal(C.ownerBadge(null), '');
});

test('historyWords names where a game was moved', () => {
  assert.equal(C.historyWords({ action: 'transfer', to_label: 'Mill Park' }), 'Moved to Mill Park');
  assert.equal(C.historyWords({ action: 'transfer' }), 'Moved to a new keeper');
  assert.equal(C.historyWords({ action: 'create' }), 'create');
  assert.equal(C.historyWords(null), '');
});
