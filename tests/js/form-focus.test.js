const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const { findFieldFocusRules, findForcedOutlines } = require('./lib/focus-rules.js');

const UI = path.join(__dirname, '../../orkui');
const read = (p) => fs.readFileSync(path.join(UI, p), 'utf8');

test('no module draws its own field focus highlight (set --ork-focus-color instead)', () => {
    const rules = findFieldFocusRules(UI).map((r) => `${path.relative(UI, r.file)}:${r.line} ${r.selector.replace(/\s+/g, ' ')}`);
    assert.deepEqual(rules, []);
});

test('no field forces its outline over the shared stroke', () => {
    const rules = findForcedOutlines(UI).map((r) => `${path.relative(UI, r.file)}:${r.line} ${r.selector.replace(/\s+/g, ' ')}`);
    assert.deepEqual(rules, []);
});

test('the shared focus stylesheet is linked and defines both properties', () => {
    assert.match(read('template/default/default.theme'), /default\/style\/form-focus\.css/);
    const css = read('template/default/style/form-focus.css');
    assert.match(css, /:root\s*\{[^}]*--ork-focus-color:\s*#2b6cb0;[^}]*--ork-focus-width:\s*2px;/);
    assert.match(css, /html\[data-theme="dark"\]\s*\{[^}]*--ork-focus-color:\s*#63b3ed;/);
});
