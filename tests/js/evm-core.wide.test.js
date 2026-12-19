const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const C = require('../../orkui/template/revised-frontend/script/event-mode/evm-core.js');

const CSS = fs.readFileSync(path.join(__dirname, '../../orkui/template/revised-frontend/style/event-mode.css'), 'utf8');

test('WIDE_MQ: the one wide trigger, and event-mode.css uses exactly the same query', () => {
  assert.equal(C.WIDE_MQ, '(min-width: 720px) and (min-height: 480px)');
  assert.ok(CSS.includes('@media ' + C.WIDE_MQ + ' {'), 'the wide block is keyed on WIDE_MQ');
  // Every wide-ish media query in the file is the shared trigger (optionally narrowed by hover or motion).
  const qs = CSS.match(/@media[^{]*min-width:\s*\d+px[^{]*\{/g) || [];
  qs.forEach((q) => assert.ok(q.includes(C.WIDE_MQ), 'unexpected min-width query: ' + q));
  assert.ok(qs.length >= 3);
});

test('tabInkBox: phone = a rule across the tab; wide = the pill behind the icon', () => {
  const tab = { left: 78, top: 0, width: 78 };
  assert.deepEqual(C.tabInkBox(false, tab, { left: 11, top: 6, width: 56, height: 32 }), { x: 78, y: 0, w: 78, h: null });
  const rail = { left: 0, top: 80, width: 84 };
  assert.deepEqual(C.tabInkBox(true, rail, { left: 14, top: 6, width: 56, height: 32 }), { x: 14, y: 86, w: 56, h: 32 });
  // No icon box (markup changed): fall back to the phone rule rather than a zero-size pill.
  assert.deepEqual(C.tabInkBox(true, rail, null), { x: 0, y: 0, w: 84, h: null });
  assert.equal(C.tabInkBox(true, null, null), null);
});
