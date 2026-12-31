const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const dir = path.join(__dirname, '../../orkui/template/revised-frontend/script');
const { _pure: P } = require(path.join(dir, 'event-mode/evm-app.js'));
const EB = require(path.join(dir, 'event-board/evb-core.js'));
const SRC = fs.readFileSync(path.join(dir, 'event-mode/evm-app.js'), 'utf8').replace(/\r\n/g, '\n');

function slice(from, to) {
  const a = SRC.indexOf(from);
  const b = SRC.indexOf(to, a);
  assert.ok(a >= 0 && b > a, 'source markers not found: ' + from);
  return SRC.slice(a, b);
}

test('menuPreview: two lines joined, no stray space from CRLF line breaks', () => {
  assert.equal(P.menuPreview('Chilli\r\n\r\nTopping Bar\r\nBread'), 'Chilli, Topping Bar');
  assert.equal(P.menuPreview(null), '');
});

test('rangeShort: a multi-day event shows both days', () => {
  const ctx = vm.createContext({ EB });
  vm.runInContext(slice('function dateShort', 'function dateRange'), ctx);
  const one = ctx.rangeShort('2026-12-30 10:00', '2026-12-30 18:00');
  assert.equal(one, 'Wed 30 Dec');
  assert.equal(ctx.rangeShort('2026-12-30 10:00', ''), one);
  assert.equal(ctx.rangeShort('2026-12-30 10:00', '2026-12-31 18:00'), 'Wed 30 Dec – Thu 31 Dec');
  assert.equal(ctx.rangeShort('', ''), '');
});

test('Clear saved event data redraws the open agenda detail, which showed the old pin', () => {
  const S = { uir: '', pins: [4], agSig: '4|{}' };
  let redrawn = null;
  const ctx = vm.createContext({
    S, FormData: class {}, fetch: () => Promise.resolve(),
    purgeStorage() {}, resetFilters() {}, toast() {}, render() { redrawn = S.agSig; }
  });
  vm.runInContext(slice('function clearSavedData', 'function nowN'), ctx);
  ctx.clearSavedData();
  assert.equal(redrawn, '');
});
