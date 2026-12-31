const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// The page Login/logout sends: it clears Event Mode's offline copy, then moves on.
const page = fs.readFileSync(path.join(__dirname, '../../orkui/template/revised-frontend/Login_logout.tpl'), 'utf8');
const script = /<script>([\s\S]*?)<\/script>/.exec(page)[1];

function fakeStorage(init) {
  const m = new Map(Object.entries(init));
  return { get length() { return m.size; }, key: (i) => [...m.keys()][i] ?? null, removeItem: (k) => m.delete(k), keys: () => [...m.keys()] };
}
function run(win) {
  const went = [];
  win.location = { replace: (u) => went.push(u) };
  vm.runInNewContext(script, { window: win, document: { getElementById: () => ({ href: 'https://ork.example/home' }) } });
  return went;
}

test('logout removes every evm:* key from both stores and nothing else, then continues', () => {
  const l = fakeStorage({ 'evm:snap:9:1': 'x', ork_theme: 'dark', 'evm:pins:9:1': '[1]', 'evm:snap:9:2': 'y' });
  const s = fakeStorage({ 'evm:filters:9:1': '{}', other: '1' });
  assert.deepEqual(run({ localStorage: l, sessionStorage: s }), ['https://ork.example/home']);
  assert.deepEqual(l.keys(), ['ork_theme']);
  assert.deepEqual(s.keys(), ['other']);
});
test('blocked storage never stops the logout', () => {
  const win = {};
  ['localStorage', 'sessionStorage'].forEach((k) => Object.defineProperty(win, k, { get() { throw new Error('blocked'); } }));
  assert.deepEqual(run(win), ['https://ork.example/home']);
});
