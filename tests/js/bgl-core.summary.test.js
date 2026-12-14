const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/default/script/battlegame-core.js');

const FIX = path.join(__dirname, '..', 'fixtures', 'battlegames');
const read = (f) => JSON.parse(fs.readFileSync(path.join(FIX, f), 'utf8'));
const catalog = read('catalog.json');

// The same fixtures BattleGameCatalogTest reads: PHP and JS must give the same answers.
for (const c of read('summary-lines.json')) {
  test('summary-lines: ' + c.name, () => {
    assert.deepEqual(C.deriveTotals(c.core, c.teams, c.roles, catalog), c.totals);
    assert.equal(C.summaryLine(c.core, c.modes, c.teams, c.objectives, catalog), c.line);
  });
}

for (const c of read('research-examples.json')) {
  test('research example: ' + c.name, () => {
    const d = c.doc;
    const totals = C.deriveTotals(d.core, d.teams || [], d.roles || [], catalog);
    assert.deepEqual(totals, c.totals);
    const core = Object.assign({}, d.core, { total_min: totals[0], total_max: totals[1] });
    assert.equal(C.summaryLine(core, d.modes || [], d.teams || [], d.objectives || [], catalog), c.line);
  });
}

for (const c of read('mode-defaults.json')) {
  test('mode defaults: ' + c.name, () => {
    const r = C.applyModeDefaults(c.core, c.modes, catalog);
    assert.deepEqual(r.set, c.expected.set);
    assert.deepEqual(r.mixed, c.expected.mixed);
  });
}

test('there are at least 15 research examples', () => {
  assert.ok(read('research-examples.json').length >= 15);
});

test('summaryLine accepts modes as plain keys or as rows', () => {
  assert.equal(C.summaryLine({}, ['ditch', 'militia'], [], [], catalog), 'ditch / militia');
  assert.equal(C.summaryLine({}, [{ mode: 'ditch', fit: 'designed' }], [], [], catalog), 'ditch');
});

test('applyModeDefaults: no modes, or an unknown mode, sets nothing', () => {
  assert.deepEqual(C.applyModeDefaults({}, [], catalog), { set: {}, mixed: [] });
  assert.deepEqual(C.applyModeDefaults({}, ['nope'], catalog), { set: {}, mixed: [] });
});
