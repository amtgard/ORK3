const test = require('node:test');
const assert = require('node:assert/strict');
const S = require('../../orkui/template/revised-frontend/script/imp/imp-shell-core.js');

test('exports exactly the eight helpers', () => {
  assert.deepEqual(Object.keys(S).sort(),
    ['buildUrl', 'createBus', 'createDirty', 'isPlainClick', 'leaveText', 'shouldGuard', 'toCamel', 'waitingText']);
});

test('buildUrl never adds ? and skips empties', () => {
  assert.equal(S.buildUrl('/orkui/index.php?Route=Imp/studio/p12', {plan: 5, photo: '', event: null, size: 'ig_square'}),
               '/orkui/index.php?Route=Imp/studio/p12&plan=5&size=ig_square');
  assert.equal(S.buildUrl('/x', {a: undefined}), '/x');
  assert.equal(S.buildUrl('/x'), '/x');
  assert.equal(S.buildUrl('/x', null), '/x');
  assert.ok(!S.buildUrl('/x', {a: 1}).includes('?'));
});

test('buildUrl encodes names and values, keeps 0 and false', () => {
  assert.equal(S.buildUrl('/x', {q: 'a b&c=d', 'n m': 'é', zero: 0, no: false}),
               '/x&q=a%20b%26c%3Dd&n%20m=%C3%A9&zero=0&no=false');
});

test('leaveText is the exact bar copy', () => {
  assert.equal(S.leaveText('Image Studio', 'post'), 'Leave Image Studio? Your unsaved post will be lost.');
  assert.equal(S.leaveText('Marketing Planner', 'plan item'), 'Leave Marketing Planner? Your unsaved plan item will be lost.');
});

test('dirty: any true probe wins; a throwing probe counts as clean', () => {
  const d = S.createDirty(); d.register('post', () => { throw new Error('x'); }); assert.equal(d.isDirty(), false);
  d.register('flyer', () => true); assert.equal(d.isDirty(), true); assert.equal(d.thing(), 'flyer');
});

test('dirty: empty is clean, thing() is the first dirty label, truthy counts', () => {
  const d = S.createDirty();
  assert.equal(d.isDirty(), false);
  assert.equal(d.thing(), '');
  let a = false;
  d.register('post', () => a);
  d.register('flyer', () => 1);
  assert.equal(d.thing(), 'flyer');
  a = true;
  assert.equal(d.isDirty(), true);
  assert.equal(d.thing(), 'post');
});

test('dirty: register returns an unregister function; non-function probes are ignored', () => {
  const d = S.createDirty();
  const off = d.register('post', () => true);
  d.register('bad', 'not a function');
  assert.equal(d.isDirty(), true);
  off();
  assert.equal(d.isDirty(), false);
});

test('isPlainClick: primary button with no modifier only', () => {
  assert.equal(S.isPlainClick({button: 0}), true);
  assert.equal(S.isPlainClick({button: 0, metaKey: false, ctrlKey: false, shiftKey: false, altKey: false}), true);
  assert.equal(S.isPlainClick({button: 1}), false);
  assert.equal(S.isPlainClick({button: 2}), false);
  for (const k of ['metaKey', 'ctrlKey', 'shiftKey', 'altKey']) assert.equal(S.isPlainClick({button: 0, [k]: true}), false, k);
  assert.equal(S.isPlainClick(null), false);
});

test('shouldGuard: hash, blank target, download and current page are not guarded', () => {
  for (const l of [{href: ''}, {href: '#x'}, {href: '/a', target: '_blank'}, {href: '/a', download: true}, {href: '/a', current: true}]) assert.equal(S.shouldGuard(l), false);
  assert.equal(S.shouldGuard({href: '/a'}), true);
});

test('shouldGuard: edge cases', () => {
  assert.equal(S.shouldGuard({href: '#'}), false);
  assert.equal(S.shouldGuard({}), false);
  assert.equal(S.shouldGuard(null), false);
  assert.equal(S.shouldGuard({href: '/a', download: ''}), false, 'present download attribute with empty value');
  assert.equal(S.shouldGuard({href: '/a', download: null}), true);
  assert.equal(S.shouldGuard({href: '/a', download: false}), true);
  assert.equal(S.shouldGuard({href: '/a', target: ''}), true);
  assert.equal(S.shouldGuard({href: '/a', target: '_self'}), true);
  assert.equal(S.shouldGuard({href: '/a', target: 'other'}), false, 'a named target opens another window');
  assert.equal(S.shouldGuard({href: '/a', current: false}), true);
  assert.equal(S.shouldGuard({href: 'javascript:void(0)'}), false);
});

test('bus: listeners run in order with the detail', () => {
  const b = S.createBus(); const got = [];
  b.on('export', d => got.push(['a', d]));
  b.on('export', d => got.push(['b', d]));
  b.on('other', () => got.push(['x']));
  b.emit('export', {kind: 'image'});
  assert.deepEqual(got, [['a', {kind: 'image'}], ['b', {kind: 'image'}]]);
});

test('bus: a throwing listener does not stop the others', () => {
  const errors = [];
  const b = S.createBus(e => errors.push(e.message));
  let called = 0;
  b.on('export', () => { throw new Error('boom'); });
  b.on('export', () => { called++; });
  assert.doesNotThrow(() => b.emit('export', {}));
  assert.equal(called, 1);
  assert.deepEqual(errors, ['boom']);
});

test('bus: off removes a listener; emit with no listeners is a no-op', () => {
  const b = S.createBus(); let n = 0;
  const fn = () => { n++; };
  b.on('designsaved', fn);
  b.emit('designsaved');
  b.off('designsaved', fn);
  b.emit('designsaved');
  assert.equal(n, 1);
  assert.doesNotThrow(() => b.emit('nothing', 1));
  assert.doesNotThrow(() => b.off('nothing', fn));
});

test('bus: off during emit does not skip the next listener', () => {
  const b = S.createBus(); const got = [];
  const first = () => { got.push(1); b.off('e', first); };
  b.on('e', first);
  b.on('e', () => got.push(2));
  b.emit('e');
  b.emit('e');
  assert.deepEqual(got, [1, 2, 2]);
});

test('waitingText is the screen-reader suffix', () => {
  assert.equal(S.waitingText(3), ', 3 waiting');
  assert.equal(S.waitingText(0), ', 0 waiting');
});

test('toCamel lowercases the first letter of each key', () => {
  assert.deepEqual(S.toCamel({BackRoute: 'x', CanAttach: true}), {backRoute: 'x', canAttach: true});
});

test('toCamel is shallow and does not mutate its input', () => {
  const inner = {Deep: 1};
  const src = {Nested: inner, already: 2, '': 3};
  const out = S.toCamel(src);
  assert.deepEqual(out, {nested: {Deep: 1}, already: 2, '': 3});
  assert.equal(out.nested, inner);
  assert.deepEqual(src, {Nested: inner, already: 2, '': 3});
  assert.deepEqual(S.toCamel(null), {});
});
