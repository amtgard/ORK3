// Regression tests for the phase 1 review fixes that live in the form's pure helpers.
const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/default/script/battlegame-core.js');

// M8: the browser global is the README's window.BglCore.
test('core registers itself as BglCore on the global object', () => {
  const src = require('node:fs').readFileSync(require.resolve('../../orkui/template/default/script/battlegame-core.js'), 'utf8');
  assert.match(src, /root\.BglCore\s*=/);
  assert.doesNotMatch(src, /BattleGameCore\s*=/);
});

// N4: Undo reverts only the fields the mode defaults set and the user has not changed since.
test('undoableFields keeps fields the user changed after the auto-fill', () => {
  const applied = { magic: 'none', projectiles: 'allowed', siege: 'none' };
  const core = { magic: 'none', projectiles: 'required', siege: 'none' };
  assert.deepEqual(C.undoableFields(core, applied).sort(), ['magic', 'siege']);
  assert.deepEqual(C.undoableFields({}, applied), []);
  assert.deepEqual(C.undoableFields(core, null), []);
});

// M5: edits made while a save is in flight must keep the form dirty.
test('edit tracker: an edit during a save leaves the form unsettled', () => {
  const t = C.editTracker();
  t.touch();
  const seq = t.mark();
  assert.equal(t.settled(seq), true);
  t.touch();
  assert.equal(t.settled(seq), false);
  assert.equal(t.settled(t.mark()), true);
});

// M4: a failed CSRF check is its own outcome; the token is never overwritten by the boolean flag.
test('saveOutcome classifies responses', () => {
  assert.equal(C.saveOutcome({ status: 0 }), 'saved');
  assert.equal(C.saveOutcome({ status: 1, stale: true }), 'stale');
  assert.equal(C.saveOutcome({ status: 3, csrf: true, error: 'x' }), 'csrf');
  assert.equal(C.saveOutcome({ status: 1, errors: { 'core.title': 'x' } }), 'errors');
  assert.equal(C.saveOutcome({ status: 1, error: 'x' }), 'error');
  assert.equal(C.saveOutcome({ status: 5, error: 'Not logged in.' }), 'error');
  assert.equal(C.saveOutcome(null), 'error');
});

// M3: errors on hidden fields must be reported in the status line, not swallowed.
test('partitionErrors splits visible from hidden targets', () => {
  const errors = { 'core.title': 'Title is required.', 'core.respawn_seconds_max': 'Must be at least the minimum.' };
  const p = C.partitionErrors(errors, (path) => path === 'core.respawn_seconds_max');
  assert.deepEqual(p.visible, ['core.title']);
  assert.deepEqual(p.hidden, ['core.respawn_seconds_max']);
  assert.deepEqual(C.partitionErrors({}, () => false), { visible: [], hidden: [] });
});

// Phase 2 review N8: a refusal names the field it is about.
test('fieldLabel turns server error paths into short names', () => {
  assert.equal(C.fieldLabel('core.title'), 'Title');
  assert.equal(C.fieldLabel('core.rules_md'), 'Rules');
  assert.equal(C.fieldLabel('tags.1'), 'Tag 2');
  assert.equal(C.fieldLabel('teams.0.name'), 'Team 1 name');
  assert.equal(C.fieldLabel('credits.2.person_name'), 'Credit 3 person name');
  assert.equal(C.fieldLabel(''), '');
});
