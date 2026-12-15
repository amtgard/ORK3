const test = require('node:test');
const assert = require('node:assert/strict');
const X = require('../../orkui/template/default/script/battlegame-x-slots.js');

test('render(name, ctx, el) hands fn(ctx, el); a broken add-on never stops the others', () => {
  const s = X.makeSlots();
  const seen = [];
  s.register('a', () => { throw new Error('boom'); });
  s.register('a', (ctx, el) => seen.push([ctx.v, el]));
  s.render('a', { v: 1 }, 'EL');
  s.render('none', {}, 'EL');
  assert.deepEqual(seen, [[1, 'EL']]);
});

test('safeSrc accepts paths and same-origin addresses only', () => {
  assert.equal(X.safeSrc('/orkui/x.js?v=1', undefined), true);
  assert.equal(X.safeSrc('http://ork.test/orkui/x.js', 'http://ork.test'), true);
  for (const bad of ['http://evil.test/x.js', '//evil.test/x.js', 'javascript:1', 'data:text/javascript,1', '/a b', '', null]) {
    assert.equal(X.safeSrc(bad, 'http://ork.test'), false, String(bad));
  }
});

function fakeWin(list, existing) {
  const made = [];
  const doc = { head: { appendChild(e) { made.push(e); } }, createElement: (t) => ({ tag: t }) };
  const win = { document: doc, location: { origin: 'http://ork.test' }, BglAddons: list };
  if (existing) win.BglSlots = existing;
  return { win, made };
}

test('start publishes the registry once and loads each addon once', () => {
  const { win, made } = fakeWin([{ name: 'a', src: 'http://ork.test/a.js?v=1', css: 'http://ork.test/a.css' }, { name: 'dup', src: 'http://ork.test/a.js?v=1' }, { name: 'bad', src: 'http://evil.test/b.js' }]);
  X.start(win);
  assert.equal(typeof win.BglSlots.register, 'function');
  assert.equal(made.filter((e) => e.tag === 'script').length, 1);
  assert.equal(made.filter((e) => e.tag === 'link').length, 1);
  X.start(win);
  assert.equal(made.length, 2, 'a second start loads nothing again');
});

test('start keeps a registry another script already published (one registry, never two)', () => {
  const mine = { register() {}, render() {} };
  const { win } = fakeWin([], mine);
  X.start(win);
  assert.equal(win.BglSlots, mine);
});
