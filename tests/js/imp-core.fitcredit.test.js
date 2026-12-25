const test = require('node:test');
const assert = require('node:assert/strict');
const C = require('../../orkui/template/revised-frontend/script/imp/imp-core.js');

test('fitCredit is exported and keeps a short credit whole at the start size', () => {
  const r = C.fitCredit((t, px) => t.length * px * 0.5, 'Photo: A B', 1000, 26, 18);
  assert.equal(r.px, 26); assert.equal(r.lines.join(' '), 'Photo: A B');
});
